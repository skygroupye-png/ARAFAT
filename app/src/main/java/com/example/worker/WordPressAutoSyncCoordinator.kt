package com.example.worker

import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import com.example.BuildConfig
import com.example.data.repository.StatisticsRepository
import com.example.data.repository.StatsPeriod
import com.example.network.wordpress.WordPressRuleSyncDirection
import com.example.network.wordpress.WordPressRuleSyncResult
import com.example.network.wordpress.WordPressRuleSyncService
import com.example.network.wordpress.WordPressSyncAuthMode
import com.example.network.wordpress.WordPressSyncPrefs
import com.example.network.smartadvisor.SmartAdvisorClient
import kotlinx.coroutines.flow.firstOrNull
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class WordPressAutoSyncCoordinator(
    private val syncPrefs: WordPressSyncPrefs,
    private val ruleSyncService: WordPressRuleSyncService,
    private val smartAdvisorClient: SmartAdvisorClient,
    private val statisticsRepository: StatisticsRepository?,
    private val workManager: WorkManager?,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val appVersion: String = BuildConfig.VERSION_NAME
) {
    @Inject
    constructor(
        syncPrefs: WordPressSyncPrefs,
        ruleSyncService: WordPressRuleSyncService,
        smartAdvisorClient: SmartAdvisorClient,
        statisticsRepository: StatisticsRepository,
        workManager: WorkManager
    ) : this(
        syncPrefs = syncPrefs,
        ruleSyncService = ruleSyncService,
        smartAdvisorClient = smartAdvisorClient,
        statisticsRepository = statisticsRepository,
        workManager = workManager,
        clockMs = { System.currentTimeMillis() },
        appVersion = BuildConfig.VERSION_NAME
    )

    data class AutoSyncOutcome(
        val ok: Boolean,
        val skipped: Boolean = false,
        val shouldRetry: Boolean = false,
        val rulesResult: WordPressRuleSyncResult? = null,
        val telemetrySynced: Boolean = false,
        val statusMessage: String = ""
    )

    fun ensureScheduledIfEnabled() {
        if (syncPrefs.autoSyncEnabled) {
            enqueuePeriodicWork(syncPrefs.autoSyncIntervalHours)
        } else {
            workManager?.cancelUniqueWork(PERIODIC_WORK_NAME)
        }
    }

    fun configureAutoSync(
        enabled: Boolean,
        intervalHours: Int = syncPrefs.autoSyncIntervalHours
    ) {
        val clampedHours = intervalHours.coerceIn(
            WordPressSyncPrefs.MIN_AUTO_SYNC_INTERVAL_HOURS,
            WordPressSyncPrefs.MAX_AUTO_SYNC_INTERVAL_HOURS
        )
        syncPrefs.autoSyncEnabled = enabled
        syncPrefs.autoSyncIntervalHours = clampedHours
        if (enabled) {
            enqueuePeriodicWork(clampedHours)
        } else {
            workManager?.cancelUniqueWork(PERIODIC_WORK_NAME)
        }
    }

    fun triggerImmediateSyncNow() {
        val constraints = Constraints.Builder()
            .setRequiredNetworkType(NetworkType.CONNECTED)
            .build()
        val request = OneTimeWorkRequestBuilder<WordPressAutoSyncWorker>()
            .setConstraints(constraints)
            .build()
        workManager?.enqueueUniqueWork(
            IMMEDIATE_WORK_NAME,
            ExistingWorkPolicy.REPLACE,
            request
        )
    }

    suspend fun runScheduledSync(forceWhenDisabled: Boolean = false): AutoSyncOutcome {
        val now = clockMs()
        if (!forceWhenDisabled && !syncPrefs.autoSyncEnabled) {
            return AutoSyncOutcome(
                ok = true,
                skipped = true,
                statusMessage = "المزامنة التلقائية المجدولة متوقفة"
            )
        }

        val config = runCatching { ruleSyncService.currentConfig() }.getOrNull()
        val hasValidCredentials = config != null &&
            config.secretVaultRef.isNotBlank() &&
            (config.authMode != WordPressSyncAuthMode.WP_APPLICATION_PASSWORD || config.username.isNotBlank())
        if (config == null || !config.siteUrl.startsWith("https://", ignoreCase = true) || !hasValidCredentials) {
            val msg = "المزامنة التلقائية بانتظار ضبط رابط HTTPS وبيانات المصادقة"
            syncPrefs.recordAutoSyncOutcome(now, msg)
            return AutoSyncOutcome(
                ok = false,
                skipped = true,
                shouldRetry = false,
                statusMessage = msg
            )
        }

        val rulesResult = runCatching { ruleSyncService.syncBidirectional(config) }
            .getOrElse { ex ->
                WordPressRuleSyncResult(
                    ok = false,
                    direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
                    statusCode = -1,
                    error = ex.message ?: "خطأ في مزامنة القواعد",
                    syncedAtMs = now
                )
            }

        val summary = runCatching {
            statisticsRepository?.observeStatistics(StatsPeriod.ALL)?.firstOrNull()
        }.getOrNull()

        val telemetryPayload = SmartAdvisorClient.SaQualityTelemetryPayload(
            totalMessages = summary?.totalMessages ?: 0,
            totalReplies = summary?.totalReplies ?: 0,
            successRatePercent = summary?.successRatePercent ?: 0f,
            duplicatesPrevented = summary?.duplicatesOrCooldownPreventedCount ?: 0,
            ununderstoodSuppressed = summary?.suppressedUnknownIntentCount ?: 0,
            verifiedStoreReplies = summary?.verifiedStoreRepliesCount ?: 0,
            avgQualityScore = ((summary?.successRatePercent ?: 100f).toInt()).coerceIn(0, 100),
            period = "all",
            appVersion = appVersion
        )

        val telemetryRes = runCatching { smartAdvisorClient.pushQualityTelemetry(telemetryPayload) }.getOrNull()
        val telemetryOk = telemetryRes?.ok == true

        val transientRulesFailure = !rulesResult.ok &&
            (rulesResult.statusCode < 0 || rulesResult.statusCode == 429 || rulesResult.statusCode >= 500)
        val transientTelemetryFailure = !telemetryOk &&
            telemetryRes != null &&
            (telemetryRes.statusCode < 0 || telemetryRes.statusCode == 429 || telemetryRes.statusCode >= 500)

        val statusMsg = buildString {
            if (rulesResult.ok) {
                append("تمت مزامنة القواعد (النسخة ${rulesResult.revision})")
            } else {
                append("تعذرت مزامنة القواعد: ${rulesResult.error ?: "HTTP ${rulesResult.statusCode}"}")
            }
            append(if (telemetryOk) " + الجودة" else " (الجودة لاحقاً)")
        }

        syncPrefs.recordAutoSyncOutcome(now, statusMsg)
        return AutoSyncOutcome(
            ok = rulesResult.ok && telemetryOk,
            skipped = false,
            shouldRetry = transientRulesFailure || (!rulesResult.ok && transientTelemetryFailure),
            rulesResult = rulesResult,
            telemetrySynced = telemetryOk,
            statusMessage = statusMsg
        )
    }

    private fun enqueuePeriodicWork(intervalHours: Int) {
        val constraints = Constraints.Builder()
            .setRequiredNetworkType(NetworkType.CONNECTED)
            .build()
        val request = PeriodicWorkRequestBuilder<WordPressAutoSyncWorker>(
            intervalHours.toLong().coerceAtLeast(1L),
            TimeUnit.HOURS
        )
            .setConstraints(constraints)
            .build()
        workManager?.enqueueUniquePeriodicWork(
            PERIODIC_WORK_NAME,
            ExistingPeriodicWorkPolicy.UPDATE,
            request
        )
    }

    companion object {
        const val PERIODIC_WORK_NAME = "automate_wp_periodic_auto_sync"
        const val IMMEDIATE_WORK_NAME = "automate_wp_immediate_auto_sync"
    }
}
