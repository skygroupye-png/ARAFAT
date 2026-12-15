package com.example.engine

import android.content.Context
import android.content.SharedPreferences
import androidx.core.content.edit
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.preferences.AiSettingsState
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.Serializable
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import java.util.concurrent.ConcurrentHashMap
import javax.inject.Inject
import javax.inject.Singleton

@Serializable
internal data class StoredHandoffPauseEntry(
    val triggeredAtMs: Long,
    val handoffProduct: String = "",
    val clearedAtMs: Long = 0L
)

data class HandoffPauseCheckResult(
    val shouldSkip: Boolean,
    val remainingMinutes: Int = 0,
    val bypassedForNewProduct: Boolean = false,
    val handoffProduct: String = "",
    val reason: String = ""
)

@Singleton
class HumanHandoffPauseManager internal constructor(
    private val context: Context?,
    private val overridePrefs: SharedPreferences?,
    private val clockMs: () -> Long = { System.currentTimeMillis() }
) {
    @Inject
    constructor(@ApplicationContext context: Context) : this(context, null, { System.currentTimeMillis() })

    private val prefs: SharedPreferences by lazy {
        overridePrefs ?: run {
            val appContext = requireNotNull(context) { "Context required for HumanHandoffPauseManager" }
            appContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        }
    }

    private val lock = Any()
    private val entries = ConcurrentHashMap<String, StoredHandoffPauseEntry>()
    private val _activePauseCount = MutableStateFlow(0)
    val activePauseCount: StateFlow<Int> = _activePauseCount.asStateFlow()

    @Volatile
    private var loaded = false

    @Volatile
    private var globalClearedAtMs: Long = 0L

    fun recordOutgoingReplyIfHandoff(
        convKey: String,
        legacyConvKey: String? = null,
        replyText: String,
        handoffProduct: String = "",
        nowMs: Long = clockMs()
    ): Boolean {
        if (convKey.isBlank() || !containsHumanHandoffCue(replyText)) return false
        ensureLoaded()
        val cleanProduct = handoffProduct.trim().take(80)
        val entry = StoredHandoffPauseEntry(
            triggeredAtMs = nowMs,
            handoffProduct = cleanProduct,
            clearedAtMs = 0L
        )
        synchronized(lock) {
            entries[convKey] = entry
            if (!legacyConvKey.isNullOrBlank() && legacyConvKey != convKey) {
                entries[legacyConvKey] = entry
            }
            persistLocked()
            updateActiveCountLocked(AiSettingsState.DEFAULT_HUMAN_HANDOFF_PAUSE_MINUTES, nowMs)
        }
        return true
    }

    fun markHumanReplied(
        convKey: String,
        legacyConvKey: String? = null,
        nowMs: Long = clockMs()
    ): Boolean {
        if (convKey.isBlank()) return false
        ensureLoaded()
        var clearedAny = false
        synchronized(lock) {
            listOfNotNull(convKey, legacyConvKey?.takeIf { it.isNotBlank() && it != convKey })
                .forEach { key ->
                    val existing = entries[key]
                    if (existing != null) {
                        if (existing.clearedAtMs < existing.triggeredAtMs) {
                            clearedAny = true
                        }
                        entries[key] = existing.copy(clearedAtMs = nowMs)
                    } else {
                        entries[key] = StoredHandoffPauseEntry(
                            triggeredAtMs = 0L,
                            handoffProduct = "",
                            clearedAtMs = nowMs
                        )
                    }
                }
            persistLocked()
            updateActiveCountLocked(AiSettingsState.DEFAULT_HUMAN_HANDOFF_PAUSE_MINUTES, nowMs)
        }
        return clearedAny
    }

    fun clearAllPauses(nowMs: Long = clockMs()) {
        ensureLoaded()
        synchronized(lock) {
            globalClearedAtMs = nowMs
            entries.clear()
            prefs.edit(commit = true) {
                putString(KEY_ENTRIES_JSON, "{}")
                putLong(KEY_GLOBAL_CLEARED_AT, nowMs)
            }
            _activePauseCount.value = 0
        }
    }

    fun refreshActiveCount(pauseMinutes: Int, nowMs: Long = clockMs()): Int {
        ensureLoaded()
        synchronized(lock) {
            return updateActiveCountLocked(pauseMinutes, nowMs)
        }
    }

    suspend fun evaluateIncomingMessage(
        convKey: String,
        legacyConvKey: String? = null,
        incomingText: String,
        settings: AiSettingsState,
        nowMs: Long = clockMs(),
        fetchLatestFromDb: (suspend (String) -> ReplyLogEntity?)? = null
    ): HandoffPauseCheckResult {
        if (!settings.pauseOnHumanHandoffEnabled || convKey.isBlank()) {
            return HandoffPauseCheckResult(shouldSkip = false)
        }
        ensureLoaded()

        val pauseDurationMs = settings.humanHandoffPauseMinutes
            .coerceIn(AiSettingsState.MIN_HUMAN_HANDOFF_PAUSE_MINUTES, AiSettingsState.MAX_HUMAN_HANDOFF_PAUSE_MINUTES) * 60_000L

        var entry = synchronized(lock) {
            entries[convKey] ?: legacyConvKey?.let { entries[it] }
        }

        if (entry == null && fetchLatestFromDb != null) {
            val latest = runCatching {
                fetchLatestFromDb(convKey) ?: legacyConvKey?.let { fetchLatestFromDb(it) }
            }.getOrNull()
            if (latest != null &&
                latest.timestamp > globalClearedAtMs &&
                (nowMs - latest.timestamp) in 0L until pauseDurationMs &&
                containsHumanHandoffCue(latest.sentReply)
            ) {
                val hydrated = StoredHandoffPauseEntry(
                    triggeredAtMs = latest.timestamp,
                    handoffProduct = "",
                    clearedAtMs = 0L
                )
                synchronized(lock) {
                    val current = entries[convKey]
                    if (current == null || (current.clearedAtMs < latest.timestamp && current.triggeredAtMs < latest.timestamp)) {
                        entries[convKey] = hydrated
                        persistLocked()
                        updateActiveCountLocked(settings.humanHandoffPauseMinutes, nowMs)
                    }
                    entry = entries[convKey]
                }
            }
        }

        val activeEntry = entry ?: return HandoffPauseCheckResult(shouldSkip = false)
        if (activeEntry.triggeredAtMs <= 0L ||
            activeEntry.triggeredAtMs <= globalClearedAtMs ||
            activeEntry.clearedAtMs >= activeEntry.triggeredAtMs
        ) {
            return HandoffPauseCheckResult(shouldSkip = false)
        }

        val elapsed = nowMs - activeEntry.triggeredAtMs
        if (elapsed !in 0L until pauseDurationMs) {
            synchronized(lock) {
                entries.remove(convKey)
                if (!legacyConvKey.isNullOrBlank()) entries.remove(legacyConvKey)
                persistLocked()
                updateActiveCountLocked(settings.humanHandoffPauseMinutes, nowMs)
            }
            return HandoffPauseCheckResult(shouldSkip = false)
        }

        val remainingMinutes = (((pauseDurationMs - elapsed) + 59_999L) / 60_000L)
            .toInt()
            .coerceAtLeast(1)

        if (settings.humanHandoffAllowNewProductInquiry &&
            isClearNewProductInquiry(incomingText, activeEntry.handoffProduct)
        ) {
            return HandoffPauseCheckResult(
                shouldSkip = false,
                remainingMinutes = remainingMinutes,
                bypassedForNewProduct = true,
                handoffProduct = activeEntry.handoffProduct,
                reason = "استفسار واضح عن منتج جديد أثناء فترة انتظار الفريق"
            )
        }

        return HandoffPauseCheckResult(
            shouldSkip = true,
            remainingMinutes = remainingMinutes,
            bypassedForNewProduct = false,
            handoffProduct = activeEntry.handoffProduct,
            reason = "تخطي بانتظار الرد البشري (متبقي ${formatRemainingAr(remainingMinutes)})"
        )
    }

    private fun ensureLoaded() {
        if (loaded) return
        synchronized(lock) {
            if (loaded) return
            globalClearedAtMs = prefs.getLong(KEY_GLOBAL_CLEARED_AT, 0L)
            val raw = prefs.getString(KEY_ENTRIES_JSON, null)
            if (!raw.isNullOrBlank()) {
                runCatching {
                    val decoded = json.decodeFromString<Map<String, StoredHandoffPauseEntry>>(raw)
                    entries.clear()
                    entries.putAll(decoded)
                }
            }
            updateActiveCountLocked(AiSettingsState.DEFAULT_HUMAN_HANDOFF_PAUSE_MINUTES, clockMs())
            loaded = true
        }
    }

    private fun persistLocked() {
        val now = clockMs()
        // Prune stale entries older than max retention (24h) before serializing
        val retentionMs = AiSettingsState.MAX_HUMAN_HANDOFF_PAUSE_MINUTES * 60_000L
        val iterator = entries.entries.iterator()
        while (iterator.hasNext()) {
            val item = iterator.next().value
            val latestTs = maxOf(item.triggeredAtMs, item.clearedAtMs)
            if (latestTs > 0L && (now - latestTs) > retentionMs) {
                iterator.remove()
            }
        }
        prefs.edit(commit = true) {
            putString(KEY_ENTRIES_JSON, json.encodeToString(entries.toMap()))
        }
    }

    private fun updateActiveCountLocked(pauseMinutes: Int, nowMs: Long): Int {
        val durationMs = pauseMinutes
            .coerceIn(AiSettingsState.MIN_HUMAN_HANDOFF_PAUSE_MINUTES, AiSettingsState.MAX_HUMAN_HANDOFF_PAUSE_MINUTES) * 60_000L
        val count = entries.entries
            .asSequence()
            .filter { (_, entry) ->
                entry.triggeredAtMs > 0L &&
                    entry.triggeredAtMs > globalClearedAtMs &&
                    entry.clearedAtMs < entry.triggeredAtMs &&
                    (nowMs - entry.triggeredAtMs) in 0L until durationMs
            }
            .map { (_, entry) -> "${entry.triggeredAtMs}:${entry.handoffProduct}" }
            .distinct()
            .count()
        _activePauseCount.value = count
        return count
    }

    companion object {
        private const val PREFS_NAME = "automate_human_handoff_pause_prefs"
        private const val KEY_ENTRIES_JSON = "handoff_pause_entries_json"
        private const val KEY_GLOBAL_CLEARED_AT = "handoff_pause_global_cleared_at"
        private val json = Json { ignoreUnknownKeys = true }

        private val HUMAN_HANDOFF_CUES_NORMALIZED by lazy {
            listOf(
                "سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت",
                "سيتحقق فريق المتجر",
                "سيتواصل معك فريق المتجر",
                "تم تحويل المحادثة لفريق المتجر",
                "يتطلب تدخلاً بشرياً"
            ).map { ExternalReplyQualityGuard.normalizeArabic(it) }
        }

        private val WAITING_FOLLOWUP_TOKENS = setOf(
            "فريق", "انتظر", "انتظركم", "منتظر", "منتظره", "بانتظار",
            "تردون", "يردون", "يرد", "ردوا", "ردو", "توفرت", "وصلت", "وصل"
        )

        fun containsHumanHandoffCue(replyText: String): Boolean {
            if (replyText.isBlank()) return false
            val norm = ExternalReplyQualityGuard.normalizeArabic(replyText)
            if (norm.isEmpty()) return false
            return HUMAN_HANDOFF_CUES_NORMALIZED.any { cue -> norm.contains(cue) }
        }

        internal fun isClearNewProductInquiry(incomingText: String, handoffProduct: String): Boolean {
            val clean = incomingText.trim()
            if (clean.isEmpty()) return false
            val preEval = ExternalReplyQualityGuard.evaluatePreExternal(
                userMessage = clean,
                activeProduct = handoffProduct,
                hasActiveContext = handoffProduct.isNotBlank()
            )
            if (preEval.followUpKind != ExternalReplyQualityGuard.FollowUpKind.NONE) {
                return false
            }
            val norm = ExternalReplyQualityGuard.normalizeArabic(clean)
            if (norm.isEmpty()) return false
            val words = norm.split(' ')
            if (words.any { it in WAITING_FOLLOWUP_TOKENS }) {
                return false
            }
            val incomingTokens = ExternalReplyQualityGuard.extractMeaningfulProductTokens(clean)
            if (incomingTokens.isEmpty()) {
                return false
            }
            if (handoffProduct.isNotBlank()) {
                val handoffTokens = ExternalReplyQualityGuard.extractMeaningfulProductTokens(handoffProduct)
                if (handoffTokens.isNotEmpty() && incomingTokens.intersect(handoffTokens).isNotEmpty()) {
                    return false
                }
            }
            return true
        }

        fun formatRemainingAr(minutes: Int): String {
            return when {
                minutes < 60 -> "$minutes د"
                minutes % 60 == 0 -> "${minutes / 60} س"
                else -> "${minutes / 60} س و ${minutes % 60} د"
            }
        }
    }
}
