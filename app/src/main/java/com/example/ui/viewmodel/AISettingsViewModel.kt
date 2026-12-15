package com.example.ui.viewmodel

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ReplyLanguage
import com.example.data.preferences.ResponseLength
import com.example.data.preferences.ResponseTone
import com.example.data.preferences.UnunderstoodFallbackMode
import com.example.engine.HumanHandoffPauseManager
import com.example.engine.HumanManualReplyPauseManager
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class AISettingsUiState(
    val enabled: Boolean = false,
    val provider: AIReplyEngine.Provider = AIReplyEngine.Provider.OPENAI,
    val model: String = "gpt-3.5-turbo",
    val apiKey: String = "",
    val primaryBaseUrl: String = "",
    val primaryModel: String = "",
    val newApiKey: String = "",
    val fallbackEnabled: Boolean = true,
    val fallbackUseNewApiGateway: Boolean = false,
    val ollamaBaseUrl: String = "",
    val ollamaModel: String = AiSettingsState.DEFAULT_QWEN_MODEL,
    val ollamaApiKey: String = "",
    val contextWindowPairs: Int = AiSettingsState.DEFAULT_CONTEXT_WINDOW_PAIRS,
    val saCollaborationEnabled: Boolean = true,
    val syncCustomerMemory: Boolean = false,
    val requireCustomerConsent: Boolean = true,
    val safeFallbackReply: String = "",
    val systemPrompt: String = "",
    val temperature: Float = 0.7f,
    val maxTokens: Int = 150,
    val responseTone: ResponseTone = ResponseTone.PROFESSIONAL,
    val customToneInstruction: String = "",
    val responseLength: ResponseLength = ResponseLength.SHORT,
    val maxReplyLengthChars: Int = AiSettingsState.DEFAULT_MAX_REPLY_LENGTH_CHARS,
    val replyLanguage: ReplyLanguage = ReplyLanguage.AUTO,
    val customReplyLanguage: String = "",
    val useConversationContext: Boolean = true,
    val useKeywordRules: Boolean = true,
    val webhookToolEnabled: Boolean = true,
    val suppressReplyWhenUnunderstood: Boolean = true,
    val ununderstoodFallbackMode: UnunderstoodFallbackMode = UnunderstoodFallbackMode.NO_REPLY,
    val ununderstoodCustomReply: String = AiSettingsState.DEFAULT_UNUNDERSTOOD_CUSTOM_REPLY,
    val qualityGateEnabled: Boolean = true,
    val qualityGateMinScore: Int = AiSettingsState.DEFAULT_QUALITY_GATE_MIN_SCORE,
    val replyTemplatesEnabled: Boolean = false,
    val selectedGreetingTemplate: String = "",
    val selectedClosingTemplate: String = "",
    val greetingTemplates: List<String> = AiSettingsState.DEFAULT_GREETING_TEMPLATES,
    val closingTemplates: List<String> = AiSettingsState.DEFAULT_CLOSING_TEMPLATES,
    val pauseOnHumanHandoffEnabled: Boolean = true,
    val humanHandoffPauseMinutes: Int = AiSettingsState.DEFAULT_HUMAN_HANDOFF_PAUSE_MINUTES,
    val humanHandoffAllowNewProductInquiry: Boolean = true,
    val activeHandoffPauseCount: Int = 0,
    val pauseOnManualReplyEnabled: Boolean = true,
    val manualReplyFreezeMinutes: Int = AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES,
    val activeManualFreezeCount: Int = 0,
    val isTesting: Boolean = false,
    val isTestingFallback: Boolean = false,
    val testResult: String? = null,
    val fallbackTestResult: String? = null,
    val lastPrimaryStatus: String = "غير مختبر",
    val lastFallbackStatus: String = "غير مختبر",
    val lastErrorRedacted: String = "",
    val statusMessage: String? = null
)

@HiltViewModel
class AISettingsViewModel @Inject constructor(
    private val aiSettingsPrefs: AiSettingsPrefs,
    private val vault: SecretVault,
    private val aiReplyEngine: AIReplyEngine,
    private val humanHandoffPauseManager: HumanHandoffPauseManager? = null,
    private val humanManualReplyPauseManager: HumanManualReplyPauseManager? = null
) : ViewModel() {

    constructor(
        aiSettingsPrefs: AiSettingsPrefs,
        vault: SecretVault,
        aiReplyEngine: AIReplyEngine
    ) : this(aiSettingsPrefs, vault, aiReplyEngine, null, null)

    private val _uiState = MutableStateFlow(loadInitial())
    val uiState: StateFlow<AISettingsUiState> = _uiState.asStateFlow()

    init {
        humanHandoffPauseManager?.let { manager ->
            viewModelScope.launch {
                manager.activePauseCount.collect { count ->
                    _uiState.update { it.copy(activeHandoffPauseCount = count) }
                }
            }
        }
        humanManualReplyPauseManager?.let { manager ->
            viewModelScope.launch {
                manager.activeFreezeCount.collect { count ->
                    _uiState.update { it.copy(activeManualFreezeCount = count) }
                }
            }
        }
    }

    private fun loadInitial(): AISettingsUiState {
        val current = aiSettingsPrefs.current()
        val key = vault.get(AiSettingsPrefs.apiKeyRefFor(current.provider))
        val newApiKey = vault.get(AiSettingsPrefs.KEY_REF_NEW_API)
        val ollamaKey = vault.get(AiSettingsPrefs.KEY_REF_OLLAMA)
        return AISettingsUiState(
            enabled = current.enabled,
            provider = current.provider,
            model = current.model,
            apiKey = key,
            primaryBaseUrl = current.primaryBaseUrl,
            primaryModel = current.primaryModel,
            newApiKey = newApiKey,
            fallbackEnabled = current.fallbackEnabled,
            fallbackUseNewApiGateway = current.fallbackUseNewApiGateway,
            ollamaBaseUrl = current.ollamaBaseUrl,
            ollamaModel = current.ollamaModel,
            ollamaApiKey = ollamaKey,
            contextWindowPairs = current.contextWindowPairs,
            saCollaborationEnabled = current.saCollaborationEnabled,
            syncCustomerMemory = current.syncCustomerMemory,
            requireCustomerConsent = current.requireCustomerConsent,
            safeFallbackReply = current.safeFallbackReply,
            systemPrompt = current.systemPrompt,
            temperature = current.temperature,
            maxTokens = current.maxTokens,
            responseTone = current.responseTone,
            customToneInstruction = current.customToneInstruction,
            responseLength = current.responseLength,
            maxReplyLengthChars = current.maxReplyLengthChars,
            replyLanguage = current.replyLanguage,
            customReplyLanguage = current.customReplyLanguage,
            useConversationContext = current.useConversationContext,
            useKeywordRules = current.useKeywordRules,
            webhookToolEnabled = current.webhookToolEnabled,
            suppressReplyWhenUnunderstood = current.suppressReplyWhenUnunderstood,
            ununderstoodFallbackMode = current.ununderstoodFallbackMode,
            ununderstoodCustomReply = current.ununderstoodCustomReply,
            qualityGateEnabled = current.qualityGateEnabled,
            qualityGateMinScore = current.qualityGateMinScore,
            replyTemplatesEnabled = current.replyTemplatesEnabled,
            selectedGreetingTemplate = current.selectedGreetingTemplate,
            selectedClosingTemplate = current.selectedClosingTemplate,
            greetingTemplates = current.greetingTemplates,
            closingTemplates = current.closingTemplates,
            pauseOnHumanHandoffEnabled = current.pauseOnHumanHandoffEnabled,
            humanHandoffPauseMinutes = current.humanHandoffPauseMinutes,
            humanHandoffAllowNewProductInquiry = current.humanHandoffAllowNewProductInquiry,
            activeHandoffPauseCount = humanHandoffPauseManager?.refreshActiveCount(current.humanHandoffPauseMinutes) ?: 0,
            pauseOnManualReplyEnabled = current.pauseOnManualReplyEnabled,
            manualReplyFreezeMinutes = current.manualReplyFreezeMinutes,
            activeManualFreezeCount = humanManualReplyPauseManager?.refreshActiveCount(current.manualReplyFreezeMinutes) ?: 0,
            lastPrimaryStatus = current.lastPrimaryStatus,
            lastFallbackStatus = current.lastFallbackStatus,
            lastErrorRedacted = current.lastErrorRedacted
        )
    }

    fun setEnabled(enabled: Boolean) {
        _uiState.update { it.copy(enabled = enabled) }
    }

    fun selectProvider(provider: AIReplyEngine.Provider) {
        val savedKey = vault.get(AiSettingsPrefs.apiKeyRefFor(provider))
        val defaultModel = provider.defaultModels.first()
        _uiState.update {
            it.copy(
                provider = provider,
                model = defaultModel,
                apiKey = savedKey,
                testResult = null
            )
        }
    }

    fun selectModel(model: String) {
        _uiState.update { it.copy(model = model) }
    }

    fun updateApiKey(key: String) {
        _uiState.update { it.copy(apiKey = key) }
    }

    fun updatePrimaryBaseUrl(url: String) {
        _uiState.update { it.copy(primaryBaseUrl = url) }
    }

    fun updatePrimaryModel(model: String) {
        _uiState.update { it.copy(primaryModel = model) }
    }

    fun updateNewApiKey(key: String) {
        _uiState.update { it.copy(newApiKey = key) }
    }

    fun setFallbackEnabled(enabled: Boolean) {
        _uiState.update { it.copy(fallbackEnabled = enabled) }
    }

    fun setFallbackUseNewApiGateway(enabled: Boolean) {
        _uiState.update { it.copy(fallbackUseNewApiGateway = enabled) }
    }

    fun updateOllamaBaseUrl(url: String) {
        _uiState.update { it.copy(ollamaBaseUrl = url) }
    }

    fun updateOllamaModel(model: String) {
        _uiState.update { it.copy(ollamaModel = model) }
    }

    fun updateOllamaApiKey(key: String) {
        _uiState.update { it.copy(ollamaApiKey = key) }
    }

    fun updateContextWindowPairs(pairs: Int) {
        _uiState.update {
            it.copy(
                contextWindowPairs = pairs.coerceIn(
                    AiSettingsState.MIN_CONTEXT_WINDOW_PAIRS,
                    AiSettingsState.MAX_CONTEXT_WINDOW_PAIRS
                )
            )
        }
    }

    fun setSaCollaborationEnabled(enabled: Boolean) {
        _uiState.update { it.copy(saCollaborationEnabled = enabled) }
    }

    fun setSyncCustomerMemory(enabled: Boolean) {
        _uiState.update { it.copy(syncCustomerMemory = enabled) }
    }

    fun setRequireCustomerConsent(required: Boolean) {
        _uiState.update { it.copy(requireCustomerConsent = required) }
    }

    fun updateSafeFallbackReply(text: String) {
        _uiState.update { it.copy(safeFallbackReply = text) }
    }

    fun updateTemperature(temp: Float) {
        _uiState.update { it.copy(temperature = temp.coerceIn(0f, 1f)) }
    }

    fun updateMaxTokens(tokensText: String) {
        val parsed = tokensText.filter { it.isDigit() }.toIntOrNull()
        if (parsed != null) {
            _uiState.update { it.copy(maxTokens = parsed.coerceIn(50, 1200)) }
        }
    }

    fun updateSystemPrompt(prompt: String) {
        _uiState.update { it.copy(systemPrompt = prompt) }
    }

    fun selectResponseTone(tone: ResponseTone) {
        _uiState.update { it.copy(responseTone = tone) }
    }

    fun updateCustomToneInstruction(instruction: String) {
        _uiState.update { it.copy(customToneInstruction = instruction) }
    }

    fun selectResponseLength(length: ResponseLength) {
        _uiState.update {
            it.copy(
                responseLength = length,
                maxReplyLengthChars = length.defaultMaxChars
            )
        }
    }

    fun updateMaxReplyLengthChars(charsText: String) {
        val digits = charsText.filter { it.isDigit() }
        if (digits.isEmpty()) {
            _uiState.update { it.copy(maxReplyLengthChars = 0) }
            return
        }
        val parsed = digits.toIntOrNull() ?: return
        _uiState.update {
            it.copy(maxReplyLengthChars = parsed.coerceAtMost(AiSettingsState.MAX_REPLY_LENGTH_CHARS))
        }
    }

    fun selectReplyLanguage(language: ReplyLanguage) {
        _uiState.update { it.copy(replyLanguage = language) }
    }

    fun updateCustomReplyLanguage(language: String) {
        _uiState.update { it.copy(customReplyLanguage = language) }
    }

    fun setUseConversationContext(enabled: Boolean) {
        _uiState.update { it.copy(useConversationContext = enabled) }
    }

    fun setUseKeywordRules(enabled: Boolean) {
        _uiState.update { it.copy(useKeywordRules = enabled) }
    }

    fun setWebhookToolEnabled(enabled: Boolean) {
        _uiState.update { it.copy(webhookToolEnabled = enabled) }
    }

    fun setSuppressReplyWhenUnunderstood(enabled: Boolean) {
        _uiState.update { it.copy(suppressReplyWhenUnunderstood = enabled) }
        persistSettings(showStatus = false)
    }

    fun selectUnunderstoodFallbackMode(mode: UnunderstoodFallbackMode) {
        _uiState.update { it.copy(ununderstoodFallbackMode = mode) }
        persistSettings(showStatus = false)
    }

    fun updateUnunderstoodCustomReply(reply: String) {
        _uiState.update { it.copy(ununderstoodCustomReply = reply) }
    }

    fun setQualityGateEnabled(enabled: Boolean) {
        _uiState.update { it.copy(qualityGateEnabled = enabled) }
        persistSettings(showStatus = false)
    }

    fun selectQualityGateMinScore(minScore: Int) {
        val clamped = minScore.coerceIn(
            AiSettingsState.MIN_QUALITY_GATE_SCORE,
            AiSettingsState.MAX_QUALITY_GATE_SCORE
        )
        _uiState.update { it.copy(qualityGateMinScore = clamped) }
        persistSettings(showStatus = false)
    }

    fun setReplyTemplatesEnabled(enabled: Boolean) {
        _uiState.update { it.copy(replyTemplatesEnabled = enabled) }
        persistSettings(showStatus = false)
    }

    fun selectGreetingTemplate(template: String) {
        val clean = template.trim()
        _uiState.update { it.copy(selectedGreetingTemplate = clean) }
        persistSettings(showStatus = false)
    }

    fun selectClosingTemplate(template: String) {
        val clean = template.trim()
        _uiState.update { it.copy(selectedClosingTemplate = clean) }
        persistSettings(showStatus = false)
    }

    fun addCustomGreetingTemplate(template: String) {
        val clean = template.trim()
        if (clean.isEmpty()) return
        _uiState.update { state ->
            val updated = (state.greetingTemplates + clean).distinct()
            state.copy(
                greetingTemplates = updated,
                selectedGreetingTemplate = clean
            )
        }
        persistSettings(showStatus = true, statusText = "تم حفظ قالب الترحيب واختياره")
    }

    fun removeGreetingTemplate(template: String) {
        val clean = template.trim()
        _uiState.update { state ->
            val updated = state.greetingTemplates.filterNot { it == clean }
            val nextSelected = if (state.selectedGreetingTemplate == clean) "" else state.selectedGreetingTemplate
            state.copy(
                greetingTemplates = updated,
                selectedGreetingTemplate = nextSelected
            )
        }
        persistSettings(showStatus = false)
    }

    fun addCustomClosingTemplate(template: String) {
        val clean = template.trim()
        if (clean.isEmpty()) return
        _uiState.update { state ->
            val updated = (state.closingTemplates + clean).distinct()
            state.copy(
                closingTemplates = updated,
                selectedClosingTemplate = clean
            )
        }
        persistSettings(showStatus = true, statusText = "تم حفظ قالب الخاتمة واختياره")
    }

    fun removeClosingTemplate(template: String) {
        val clean = template.trim()
        _uiState.update { state ->
            val updated = state.closingTemplates.filterNot { it == clean }
            val nextSelected = if (state.selectedClosingTemplate == clean) "" else state.selectedClosingTemplate
            state.copy(
                closingTemplates = updated,
                selectedClosingTemplate = nextSelected
            )
        }
        persistSettings(showStatus = false)
    }

    fun setPauseOnHumanHandoffEnabled(enabled: Boolean) {
        _uiState.update { it.copy(pauseOnHumanHandoffEnabled = enabled) }
        persistSettings(showStatus = false)
    }

    fun selectHumanHandoffPauseMinutes(minutes: Int) {
        val clamped = minutes.coerceIn(
            AiSettingsState.MIN_HUMAN_HANDOFF_PAUSE_MINUTES,
            AiSettingsState.MAX_HUMAN_HANDOFF_PAUSE_MINUTES
        )
        val count = humanHandoffPauseManager?.refreshActiveCount(clamped) ?: _uiState.value.activeHandoffPauseCount
        _uiState.update {
            it.copy(
                humanHandoffPauseMinutes = clamped,
                activeHandoffPauseCount = count
            )
        }
        persistSettings(showStatus = false)
    }

    fun setHumanHandoffAllowNewProductInquiry(allowed: Boolean) {
        _uiState.update { it.copy(humanHandoffAllowNewProductInquiry = allowed) }
        persistSettings(showStatus = false)
    }

    fun clearAllHandoffPauses() {
        humanHandoffPauseManager?.clearAllPauses()
        _uiState.update {
            it.copy(
                activeHandoffPauseCount = 0,
                statusMessage = "تم استئناف الرد التلقائي لجميع المحادثات المنتظرة"
            )
        }
    }

    fun setPauseOnManualReplyEnabled(enabled: Boolean) {
        _uiState.update { it.copy(pauseOnManualReplyEnabled = enabled) }
        persistSettings(showStatus = false)
    }

    fun selectManualReplyFreezeMinutes(minutes: Int) {
        val clamped = minutes.coerceIn(
            AiSettingsState.MIN_MANUAL_REPLY_FREEZE_MINUTES,
            AiSettingsState.MAX_MANUAL_REPLY_FREEZE_MINUTES
        )
        val count = humanManualReplyPauseManager?.refreshActiveCount(clamped) ?: _uiState.value.activeManualFreezeCount
        _uiState.update {
            it.copy(
                manualReplyFreezeMinutes = clamped,
                activeManualFreezeCount = count
            )
        }
        persistSettings(showStatus = false)
    }

    fun clearAllManualFreezes() {
        humanManualReplyPauseManager?.clearAll()
        _uiState.update {
            it.copy(
                activeManualFreezeCount = 0,
                statusMessage = "تم فك التجميد اليدوي عن جميع المحادثات"
            )
        }
    }

    fun saveSettings() {
        persistSettings(showStatus = true, statusText = "تم حفظ إعدادات الذكاء الاصطناعي")
    }

    fun saveMemoryAndTools() {
        persistSettings(showStatus = true, statusText = "تم حفظ إعدادات الذاكرة والأدوات")
    }

    fun persistMemoryAndToolsSilently() {
        persistSettings(showStatus = false)
    }

    private fun persistSettings(
        showStatus: Boolean,
        statusText: String = "تم حفظ إعدادات الذكاء الاصطناعي والتعاون الذكي"
    ) {
        val state = _uiState.value
        val keyRef = AiSettingsPrefs.apiKeyRefFor(state.provider)
        if (state.apiKey.isNotBlank()) {
            vault.put(keyRef, state.apiKey.trim())
        } else {
            vault.remove(keyRef)
        }

        if (state.newApiKey.isNotBlank()) {
            vault.put(AiSettingsPrefs.KEY_REF_NEW_API, state.newApiKey.trim())
        } else if (state.provider == AIReplyEngine.Provider.NEW_API && state.apiKey.isNotBlank()) {
            vault.put(AiSettingsPrefs.KEY_REF_NEW_API, state.apiKey.trim())
        } else if (state.newApiKey.isBlank() && state.provider != AIReplyEngine.Provider.NEW_API) {
            vault.remove(AiSettingsPrefs.KEY_REF_NEW_API)
        }

        if (state.ollamaApiKey.isNotBlank()) {
            vault.put(AiSettingsPrefs.KEY_REF_OLLAMA, state.ollamaApiKey.trim())
        } else {
            vault.remove(AiSettingsPrefs.KEY_REF_OLLAMA)
        }

        val settingsState = buildSettingsState(state)
        aiSettingsPrefs.save(settingsState)
        _uiState.update {
            it.copy(
                maxReplyLengthChars = settingsState.maxReplyLengthChars,
                statusMessage = if (showStatus) statusText else it.statusMessage
            )
        }
    }

    fun testAiReply() {
        val state = _uiState.value
        saveSettings()
        val settingsState = aiSettingsPrefs.current()

        viewModelScope.launch {
            _uiState.update { it.copy(isTesting = true, testResult = null) }
            val outcome = aiReplyEngine.testPrimaryConnection(settingsState)
            val statusStr = if (outcome.success) {
                "متصل (${outcome.latencyMs}ms)"
            } else {
                "فشل (${outcome.statusCode})"
            }
            aiSettingsPrefs.updateHealthStatus(
                primaryStatus = statusStr,
                lastErrorRedacted = outcome.redactedError.orEmpty()
            )
            _uiState.update {
                it.copy(
                    isTesting = false,
                    lastPrimaryStatus = statusStr,
                    lastErrorRedacted = outcome.redactedError.orEmpty(),
                    testResult = if (outcome.success) {
                        "${outcome.engineLabel} (${outcome.latencyMs}ms): ${outcome.replyPreview}"
                    } else {
                        outcome.redactedError ?: "فشل اختبار المحرك الرئيسي"
                    }
                )
            }
        }
    }

    fun testFallbackQwen() {
        saveSettings()
        val settingsState = aiSettingsPrefs.current()
        viewModelScope.launch {
            _uiState.update { it.copy(isTestingFallback = true, fallbackTestResult = null) }
            val outcome = aiReplyEngine.testFallbackConnection(settingsState)
            val statusStr = if (outcome.success) {
                "متصل (${outcome.latencyMs}ms)"
            } else {
                "غير متصل (${outcome.statusCode})"
            }
            aiSettingsPrefs.updateHealthStatus(
                fallbackStatus = statusStr,
                lastErrorRedacted = outcome.redactedError.orEmpty()
            )
            _uiState.update {
                it.copy(
                    isTestingFallback = false,
                    lastFallbackStatus = statusStr,
                    lastErrorRedacted = outcome.redactedError.orEmpty(),
                    fallbackTestResult = if (outcome.success) {
                        "${outcome.engineLabel} (${outcome.latencyMs}ms): ${outcome.replyPreview}"
                    } else {
                        outcome.redactedError ?: "فشل اختبار المحرك الاحتياطي Ollama / Qwen"
                    }
                )
            }
        }
    }

    private fun buildSettingsState(state: AISettingsUiState): AiSettingsState {
        val normalizedChars = if (state.maxReplyLengthChars <= 0) {
            state.responseLength.defaultMaxChars
        } else {
            state.maxReplyLengthChars.coerceIn(
                AiSettingsState.MIN_REPLY_LENGTH_CHARS,
                AiSettingsState.MAX_REPLY_LENGTH_CHARS
            )
        }
        return AiSettingsState(
            enabled = state.enabled,
            provider = state.provider,
            model = state.model,
            systemPrompt = state.systemPrompt,
            temperature = state.temperature,
            maxTokens = state.maxTokens,
            primaryBaseUrl = state.primaryBaseUrl,
            primaryModel = state.primaryModel,
            fallbackEnabled = state.fallbackEnabled,
            fallbackUseNewApiGateway = state.fallbackUseNewApiGateway,
            ollamaBaseUrl = state.ollamaBaseUrl,
            ollamaModel = state.ollamaModel,
            contextWindowPairs = state.contextWindowPairs,
            syncCustomerMemory = state.syncCustomerMemory,
            requireCustomerConsent = state.requireCustomerConsent,
            saCollaborationEnabled = state.saCollaborationEnabled,
            safeFallbackReply = state.safeFallbackReply,
            lastPrimaryStatus = state.lastPrimaryStatus,
            lastFallbackStatus = state.lastFallbackStatus,
            lastErrorRedacted = state.lastErrorRedacted,
            responseTone = state.responseTone,
            customToneInstruction = state.customToneInstruction,
            responseLength = state.responseLength,
            maxReplyLengthChars = normalizedChars,
            replyLanguage = state.replyLanguage,
            customReplyLanguage = state.customReplyLanguage,
            useConversationContext = state.useConversationContext,
            useKeywordRules = state.useKeywordRules,
            webhookToolEnabled = state.webhookToolEnabled,
            suppressReplyWhenUnunderstood = state.suppressReplyWhenUnunderstood,
            ununderstoodFallbackMode = state.ununderstoodFallbackMode,
            ununderstoodCustomReply = state.ununderstoodCustomReply,
            qualityGateEnabled = state.qualityGateEnabled,
            qualityGateMinScore = state.qualityGateMinScore,
            replyTemplatesEnabled = state.replyTemplatesEnabled,
            selectedGreetingTemplate = state.selectedGreetingTemplate,
            selectedClosingTemplate = state.selectedClosingTemplate,
            greetingTemplates = state.greetingTemplates,
            closingTemplates = state.closingTemplates,
            pauseOnHumanHandoffEnabled = state.pauseOnHumanHandoffEnabled,
            humanHandoffPauseMinutes = state.humanHandoffPauseMinutes,
            humanHandoffAllowNewProductInquiry = state.humanHandoffAllowNewProductInquiry,
            pauseOnManualReplyEnabled = state.pauseOnManualReplyEnabled,
            manualReplyFreezeMinutes = state.manualReplyFreezeMinutes
        )
    }

    fun consumeStatusMessage() {
        _uiState.update { it.copy(statusMessage = null) }
    }
}
