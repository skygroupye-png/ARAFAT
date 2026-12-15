package com.example.ui.viewmodel

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.BuildConfig
import com.example.data.repository.StatisticsRepository
import com.example.data.repository.StatsPeriod
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.DiagnosticNetworkRecorder
import com.example.engine.DiagnosticTraceContext
import com.example.engine.SafeDiagnosticLogger
import com.example.network.ResponseOutcomeAnalyzer
import com.example.network.ResponseOutcomeAnalyzer.ResponseStatus
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.wordpress.WordPressSyncPrefs
import com.example.ui.components.UnifiedTestResultCardModel
import com.example.worker.WordPressAutoSyncCoordinator
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class SaSettingsViewModel @Inject constructor(
    private val prefs: SmartAdvisorPrefs,
    private val client: SmartAdvisorClient,
    private val vault: SecretVault,
    private val diagnosticLogger: SafeDiagnosticLogger? = null,
    private val statisticsRepository: StatisticsRepository? = null,
    private val wordPressAutoSyncCoordinator: WordPressAutoSyncCoordinator? = null,
    private val wordPressSyncPrefs: WordPressSyncPrefs? = null
) : ViewModel() {
    constructor(
        prefs: SmartAdvisorPrefs,
        client: SmartAdvisorClient,
        vault: SecretVault,
        diagnosticLogger: SafeDiagnosticLogger?,
        statisticsRepository: StatisticsRepository?
    ) : this(
        prefs = prefs,
        client = client,
        vault = vault,
        diagnosticLogger = diagnosticLogger,
        statisticsRepository = statisticsRepository,
        wordPressAutoSyncCoordinator = null,
        wordPressSyncPrefs = null
    )

    constructor(
        prefs: SmartAdvisorPrefs,
        client: SmartAdvisorClient,
        vault: SecretVault,
        diagnosticLogger: SafeDiagnosticLogger?
    ) : this(
        prefs = prefs,
        client = client,
        vault = vault,
        diagnosticLogger = diagnosticLogger,
        statisticsRepository = null,
        wordPressAutoSyncCoordinator = null,
        wordPressSyncPrefs = null
    )

    constructor(
        prefs: SmartAdvisorPrefs,
        client: SmartAdvisorClient,
        vault: SecretVault
    ) : this(
        prefs = prefs,
        client = client,
        vault = vault,
        diagnosticLogger = null,
        statisticsRepository = null,
        wordPressAutoSyncCoordinator = null,
        wordPressSyncPrefs = null
    )

    private val _baseUrl = MutableStateFlow(prefs.baseUrl.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL })
    val baseUrl: StateFlow<String> = _baseUrl.asStateFlow()

    private val _apiKey = MutableStateFlow(
        SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, prefs.apiKeyRef)
    )
    val apiKey: StateFlow<String> = _apiKey.asStateFlow()

    private val _enabled = MutableStateFlow(prefs.enabled)
    val enabled: StateFlow<Boolean> = _enabled.asStateFlow()

    data class TestResult(
        val success: Boolean,
        val statusCode: Int,
        val body: String,
        val error: String?,
        val durationMs: Long,
        val outcomeStatus: ResponseStatus = if (success) ResponseStatus.SUCCESS else ResponseStatus.FAILURE,
        val title: String = if (success) "الاتصال ناجح" else "فشل الاتصال",
        val serverMessage: String = if (success) body else (error ?: "خطأ غير معروف"),
        val reasonSummary: String = "",
        val guidance: String = "",
        val rawSnippet: String = "",
        val truncated: Boolean = false
    ) {
        fun toUnifiedCardModel(): UnifiedTestResultCardModel = UnifiedTestResultCardModel(
            status = outcomeStatus,
            title = title,
            statusCode = statusCode,
            durationMs = durationMs,
            serverMessage = serverMessage,
            sourceLabel = "smart_advisor",
            trustLabel = "متجر Smart Advisor الموثوق (HTTPS)",
            reasonSummary = reasonSummary,
            guidance = guidance,
            rawSnippet = rawSnippet,
            truncated = truncated
        )
    }

    private val _testResult = MutableStateFlow<TestResult?>(null)
    val testResult: StateFlow<TestResult?> = _testResult.asStateFlow()

    private val _isTesting = MutableStateFlow(false)
    val isTesting: StateFlow<Boolean> = _isTesting.asStateFlow()

    private val _saveStatus = MutableStateFlow<String?>(null)
    val saveStatus: StateFlow<String?> = _saveStatus.asStateFlow()

    private val _capabilities = MutableStateFlow<SmartAdvisorClient.SaCapabilities?>(null)
    val capabilities: StateFlow<SmartAdvisorClient.SaCapabilities?> = _capabilities.asStateFlow()

    private val _isCheckingCapabilities = MutableStateFlow(false)
    val isCheckingCapabilities: StateFlow<Boolean> = _isCheckingCapabilities.asStateFlow()

    private val _isSyncingTelemetry = MutableStateFlow(false)
    val isSyncingTelemetry: StateFlow<Boolean> = _isSyncingTelemetry.asStateFlow()

    private val _telemetrySyncMessage = MutableStateFlow<String?>(null)
    val telemetrySyncMessage: StateFlow<String?> = _telemetrySyncMessage.asStateFlow()

    private val _remoteTelemetry = MutableStateFlow<SmartAdvisorClient.SaQualityTelemetrySnapshot?>(null)
    val remoteTelemetry: StateFlow<SmartAdvisorClient.SaQualityTelemetrySnapshot?> = _remoteTelemetry.asStateFlow()

    private val _autoSyncEnabled = MutableStateFlow(wordPressSyncPrefs?.autoSyncEnabled ?: false)
    val autoSyncEnabled: StateFlow<Boolean> = _autoSyncEnabled.asStateFlow()

    private val _autoSyncIntervalHours = MutableStateFlow(
        wordPressSyncPrefs?.autoSyncIntervalHours ?: WordPressSyncPrefs.DEFAULT_AUTO_SYNC_INTERVAL_HOURS
    )
    val autoSyncIntervalHours: StateFlow<Int> = _autoSyncIntervalHours.asStateFlow()

    private val _lastAutoSyncStatus = MutableStateFlow(wordPressSyncPrefs?.lastAutoSyncStatus)
    val lastAutoSyncStatus: StateFlow<String?> = _lastAutoSyncStatus.asStateFlow()

    private val _isRunningBackgroundSyncNow = MutableStateFlow(false)
    val isRunningBackgroundSyncNow: StateFlow<Boolean> = _isRunningBackgroundSyncNow.asStateFlow()

    fun updateBaseUrl(url: String) {
        _baseUrl.value = url
    }

    fun restoreDefaultUrl() {
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        _apiKey.value = effectiveKeyRef
        _baseUrl.value = SmartAdvisorPrefs.DEFAULT_BASE_URL
        prefs.saveCredentials(
            baseUrl = SmartAdvisorPrefs.DEFAULT_BASE_URL,
            apiKeyRef = effectiveKeyRef,
            enabled = _enabled.value
        )
        _saveStatus.value = "تمت استعادة الرابط الافتراضي لـ Smart Advisor"
    }

    fun updateApiKey(key: String) {
        val trimmed = key.trim()
        if (trimmed.isEmpty()) {
            vault.remove(SA_API_KEY_REF)
            _apiKey.value = ""
        } else {
            vault.put(SA_API_KEY_REF, trimmed)
            _apiKey.value = SA_API_KEY_REF
        }
    }

    fun clearApiKey() {
        vault.remove(SA_API_KEY_REF)
        if (_apiKey.value.isNotBlank() && _apiKey.value != SA_API_KEY_REF) {
            vault.remove(_apiKey.value)
        }
        _apiKey.value = ""
        prefs.saveCredentials(
            baseUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL },
            apiKeyRef = "",
            enabled = _enabled.value
        )
        _saveStatus.value = "تم مسح مفتاح API المحفوظ"
    }

    fun toggleEnabled(enabled: Boolean) {
        _enabled.value = enabled
    }

    fun setEnabledAndSave(enabled: Boolean) {
        _enabled.value = enabled
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        _baseUrl.value = effectiveUrl
        _apiKey.value = effectiveKeyRef
        prefs.saveCredentials(
            baseUrl = effectiveUrl,
            apiKeyRef = effectiveKeyRef,
            enabled = enabled
        )
        _saveStatus.value = if (enabled) {
            "تم تفعيل المحرك الرئيسي Smart Advisor"
        } else {
            "تم إيقاف المحرك الرئيسي Smart Advisor"
        }
    }

    fun hasStoredApiKey(): Boolean {
        val ref = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        return ref.isNotBlank() && vault.get(ref).isNotEmpty()
    }

    fun save() {
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        prefs.saveCredentials(
            baseUrl = effectiveUrl,
            apiKeyRef = effectiveKeyRef,
            enabled = _enabled.value
        )
        _baseUrl.value = prefs.baseUrl.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }
        _apiKey.value = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, prefs.apiKeyRef)
        _enabled.value = prefs.enabled
        _saveStatus.value = "تم حفظ إعدادات Smart Advisor بنجاح"
    }

    fun consumeSaveStatus() {
        _saveStatus.value = null
    }

    fun testConnection() {
        if (_isTesting.value) return
        _isTesting.value = true
        _testResult.value = null

        viewModelScope.launch {
            val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }.trim()
            val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
            _apiKey.value = effectiveKeyRef
            prefs.saveCredentials(
                baseUrl = effectiveUrl,
                apiKeyRef = effectiveKeyRef,
                enabled = _enabled.value
            )

            val traceId = DiagnosticTraceContext.newTraceId()

            // Preflight HTTPS validation
            if (!effectiveUrl.startsWith("https://", ignoreCase = true)) {
                DiagnosticNetworkRecorder.recordPreSendBlocked(
                    logger = diagnosticLogger,
                    traceId = traceId,
                    operationType = "sa_connection_test",
                    method = "POST",
                    rawUrl = effectiveUrl,
                    errorCode = "insecure_transport",
                    reasonAr = "يتطلب Smart Advisor استخدام رابط HTTPS مشفر لحماية مفتاح API."
                )
                val blocked = ResponseOutcomeAnalyzer.fromBlockedAuth(
                    errorCode = "insecure_transport",
                    reasonAr = "يتطلب Smart Advisor استخدام رابط HTTPS مشفر لحماية مفتاح API.",
                    guidanceAr = "غيّر الرابط ليبدأ بـ https:// بدلاً من http:// ثم أعد المحاولة.",
                    sourceLabel = "smart_advisor",
                    trustLabel = "غير آمن"
                )
                _testResult.value = TestResult(
                    success = false,
                    statusCode = blocked.statusCode,
                    body = "",
                    error = blocked.serverMessage,
                    durationMs = 0L,
                    outcomeStatus = blocked.status,
                    title = blocked.title,
                    serverMessage = blocked.serverMessage,
                    reasonSummary = blocked.reasonSummary,
                    guidance = blocked.guidance
                )
                _isTesting.value = false
                return@launch
            }

            // Preflight API Key check: prevent sending unauthenticated request that mimics completion
            if (!hasStoredApiKey()) {
                DiagnosticNetworkRecorder.recordPreSendBlocked(
                    logger = diagnosticLogger,
                    traceId = traceId,
                    operationType = "sa_connection_test",
                    method = "POST",
                    rawUrl = effectiveUrl,
                    errorCode = "sa_missing_key_client",
                    reasonAr = "مفتاح API غير مضبوط في التطبيق (X-SA-API-Key)."
                )
                val blocked = ResponseOutcomeAnalyzer.fromBlockedAuth(
                    errorCode = "sa_missing_key_client",
                    reasonAr = "مفتاح API غير مضبوط في التطبيق (X-SA-API-Key).",
                    guidanceAr = "أدخل مفتاح API السري المنسوخ من إعدادات WordPress في حقل المفتاح أعلاه ثم اضغط اختبار الاتصال.",
                    sourceLabel = "smart_advisor",
                    trustLabel = "بانتظار ضبط المصادقة"
                )
                _testResult.value = TestResult(
                    success = false,
                    statusCode = blocked.statusCode,
                    body = "",
                    error = blocked.serverMessage,
                    durationMs = 0L,
                    outcomeStatus = blocked.status,
                    title = blocked.title,
                    serverMessage = blocked.serverMessage,
                    reasonSummary = blocked.reasonSummary,
                    guidance = blocked.guidance
                )
                _isTesting.value = false
                return@launch
            }

            val result = client.test(traceId = traceId)
            val analyzed = ResponseOutcomeAnalyzer.analyze(
                result = result,
                vault = vault,
                replyKey = "reply",
                expectJson = true,
                maxExcerptChars = 1200,
                isToolPreview = false,
                sourceLabel = "smart_advisor",
                trustLabel = "متجر Smart Advisor الموثوق (HTTPS)"
            )

            _testResult.value = TestResult(
                success = analyzed.isSuccess,
                statusCode = analyzed.statusCode,
                body = analyzed.rawExcerpt.ifBlank { analyzed.serverMessage },
                error = if (analyzed.isSuccess) null else analyzed.serverMessage,
                durationMs = analyzed.latencyMs,
                outcomeStatus = analyzed.status,
                title = analyzed.title,
                serverMessage = analyzed.serverMessage,
                reasonSummary = analyzed.reasonSummary,
                guidance = analyzed.guidance,
                rawSnippet = analyzed.rawExcerpt,
                truncated = analyzed.truncated
            )
            _isTesting.value = false
        }
    }

    fun refreshCapabilities() {
        if (_isCheckingCapabilities.value) return
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }.trim()
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        if (!effectiveUrl.startsWith("https://", ignoreCase = true) || !hasStoredApiKey()) {
            _telemetrySyncMessage.value = "تأكد من ضبط رابط HTTPS ومفتاح API أولاً قبل فحص القدرات."
            return
        }
        prefs.saveCredentials(baseUrl = effectiveUrl, apiKeyRef = effectiveKeyRef, enabled = _enabled.value)
        _isCheckingCapabilities.value = true
        viewModelScope.launch {
            val caps = runCatching { client.fetchCapabilities(forceRefresh = true) }.getOrNull()
            _capabilities.value = caps
            if (caps != null && caps.integrationDisabled) {
                _remoteTelemetry.value = null
                _telemetrySyncMessage.value = "تكامل AutoMate AI معطّل حالياً في إعدادات Smart Advisor على ووردبريس."
            } else if (caps != null && caps.fetchedAtMs > 0L) {
                if (caps.qualityTelemetryEnabled) {
                    val tel = runCatching { client.fetchQualityTelemetry() }.getOrNull()
                    if (tel != null && tel.ok) {
                        _remoteTelemetry.value = tel
                    }
                }
                val verSuffix = if (caps.pluginVersion.isNotBlank()) " v${caps.pluginVersion}" else ""
                _telemetrySyncMessage.value =
                    "تم فحص قدرات إضافة ووردبريس بنجاح (${caps.storeName.ifBlank { "المتجر متصل" }}$verSuffix)"
            } else {
                _telemetrySyncMessage.value =
                    "تعذر جلب قدرات إضافة ووردبريس — تأكد من تحديث الإضافة واتصال HTTPS."
            }
            _isCheckingCapabilities.value = false
        }
    }

    fun fetchRemoteTelemetry() {
        if (_isSyncingTelemetry.value) return
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }.trim()
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        if (!effectiveUrl.startsWith("https://", ignoreCase = true) || !hasStoredApiKey()) {
            _telemetrySyncMessage.value = "تأكد من ضبط رابط HTTPS ومفتاح API أولاً."
            return
        }
        prefs.saveCredentials(baseUrl = effectiveUrl, apiKeyRef = effectiveKeyRef, enabled = _enabled.value)
        _isSyncingTelemetry.value = true
        viewModelScope.launch {
            val tel = client.fetchQualityTelemetry()
            if (tel.ok) {
                _remoteTelemetry.value = tel
                _telemetrySyncMessage.value = "تم تحديث ملخص الجودة المحفوظ على ووردبريس بنجاح"
            } else {
                _telemetrySyncMessage.value = tel.error ?: "تعذر جلب ملخص الجودة من ووردبريس (HTTP ${tel.statusCode})"
            }
            _isSyncingTelemetry.value = false
        }
    }

    fun syncQualityTelemetry() {
        if (_isSyncingTelemetry.value) return
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }.trim()
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        if (!effectiveUrl.startsWith("https://", ignoreCase = true) || !hasStoredApiKey()) {
            _telemetrySyncMessage.value = "تأكد من ضبط رابط HTTPS ومفتاح API أولاً قبل مزامنة الجودة."
            return
        }
        prefs.saveCredentials(baseUrl = effectiveUrl, apiKeyRef = effectiveKeyRef, enabled = _enabled.value)
        _isSyncingTelemetry.value = true
        viewModelScope.launch {
            val summary = runCatching {
                statisticsRepository?.observeStatistics(StatsPeriod.ALL)?.firstOrNull()
            }.getOrNull()
            val payload = SmartAdvisorClient.SaQualityTelemetryPayload(
                totalMessages = summary?.totalMessages ?: 0,
                totalReplies = summary?.totalReplies ?: 0,
                successRatePercent = summary?.successRatePercent ?: 0f,
                duplicatesPrevented = summary?.duplicatesOrCooldownPreventedCount ?: 0,
                ununderstoodSuppressed = summary?.suppressedUnknownIntentCount ?: 0,
                verifiedStoreReplies = summary?.verifiedStoreRepliesCount ?: 0,
                avgQualityScore = ((summary?.successRatePercent ?: 100f).toInt()).coerceIn(0, 100),
                period = "all",
                appVersion = BuildConfig.VERSION_NAME
            )
            val response = client.pushQualityTelemetry(payload)
            if (response.ok) {
                _remoteTelemetry.value = SmartAdvisorClient.SaQualityTelemetrySnapshot(
                    ok = true,
                    totalMessages = payload.totalMessages,
                    totalReplies = payload.totalReplies,
                    successRatePercent = payload.successRatePercent,
                    duplicatesPrevented = payload.duplicatesPrevented,
                    ununderstoodSuppressed = payload.ununderstoodSuppressed,
                    verifiedStoreReplies = payload.verifiedStoreReplies,
                    avgQualityScore = payload.avgQualityScore,
                    period = payload.period,
                    appVersion = payload.appVersion,
                    updatedAtMs = response.updatedAtMs
                )
            }
            _telemetrySyncMessage.value = if (response.ok) {
                "تمت مزامنة ملخص الجودة ومنع التكرار مع ووردبريس بنجاح"
            } else {
                response.error ?: "تعذر إرسال ملخص الجودة إلى ووردبريس (HTTP ${response.statusCode})"
            }
            _isSyncingTelemetry.value = false
        }
    }

    fun setAutoSyncEnabled(enabled: Boolean) {
        _autoSyncEnabled.value = enabled
        val interval = _autoSyncIntervalHours.value
        wordPressAutoSyncCoordinator?.configureAutoSync(enabled, interval)
            ?: run { wordPressSyncPrefs?.autoSyncEnabled = enabled }
        _saveStatus.value = if (enabled) {
            "تم تفعيل المزامنة التلقائية المجدولة كل $interval ساعة"
        } else {
            "تم إيقاف المزامنة التلقائية المجدولة"
        }
    }

    fun selectAutoSyncIntervalHours(hours: Int) {
        val clamped = hours.coerceIn(
            WordPressSyncPrefs.MIN_AUTO_SYNC_INTERVAL_HOURS,
            WordPressSyncPrefs.MAX_AUTO_SYNC_INTERVAL_HOURS
        )
        _autoSyncIntervalHours.value = clamped
        if (_autoSyncEnabled.value) {
            wordPressAutoSyncCoordinator?.configureAutoSync(true, clamped)
                ?: run { wordPressSyncPrefs?.autoSyncIntervalHours = clamped }
            _saveStatus.value = "تم تحديث فترة المزامنة المجدولة إلى $clamped ساعة"
        } else {
            wordPressSyncPrefs?.autoSyncIntervalHours = clamped
        }
    }

    fun runBackgroundSyncNow() {
        if (_isRunningBackgroundSyncNow.value) return
        val coordinator = wordPressAutoSyncCoordinator
        if (coordinator == null) {
            _telemetrySyncMessage.value = "منسّق المزامنة الخلفية غير متاح حالياً"
            return
        }
        val effectiveUrl = _baseUrl.value.ifBlank { SmartAdvisorPrefs.DEFAULT_BASE_URL }.trim()
        val effectiveKeyRef = SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, _apiKey.value)
        prefs.saveCredentials(baseUrl = effectiveUrl, apiKeyRef = effectiveKeyRef, enabled = _enabled.value)
        _isRunningBackgroundSyncNow.value = true
        viewModelScope.launch {
            val outcome = coordinator.runScheduledSync(forceWhenDisabled = true)
            _lastAutoSyncStatus.value = outcome.statusMessage
            _telemetrySyncMessage.value = outcome.statusMessage
            _isRunningBackgroundSyncNow.value = false
        }
    }

    companion object {
        const val SA_API_KEY_REF = SmartAdvisorAuthResolver.DEFAULT_API_KEY_REF
    }
}
