package com.example.network.ai

import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ResponseLength
import com.example.engine.DiagnosticAnomaly
import com.example.engine.DiagnosticCategory
import com.example.engine.DiagnosticOutcome
import com.example.engine.DiagnosticSanitizer
import com.example.engine.DiagnosticStage
import com.example.engine.DiagnosticTraceContext
import com.example.engine.EngineFailureCategory
import com.example.engine.SafeDiagnosticLogger
import com.example.engine.UnunderstoodIntentPolicy
import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull
import java.io.InterruptedIOException
import java.net.SocketTimeoutException
import java.net.URI
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class AIReplyEngine @Inject constructor(
    private val transport: HttpTransport,
    private val vault: SecretVault,
    private val diagnosticLogger: SafeDiagnosticLogger? = null
) {
    constructor(
        transport: HttpTransport,
        vault: SecretVault
    ) : this(transport = transport, vault = vault, diagnosticLogger = null)
    enum class Provider(val labelAr: String, val defaultModels: List<String>) {
        NEW_API("New API (بوابة OpenAI)", listOf("gpt-4o-mini", "gpt-4o", "qwen2.5:7b")),
        OLLAMA("Ollama (Qwen احتياطي)", listOf("qwen2.5:1.5b", "qwen2.5:7b", "llama3")),
        OPENAI("OpenAI", listOf("gpt-3.5-turbo", "gpt-4", "gpt-4o")),
        GEMINI("Gemini", listOf("gemini-pro", "gemini-1.5-pro"))
    }

    data class AIConfig(
        val provider: Provider,
        val apiKey: String,
        val model: String,
        val systemPrompt: String,
        val temperature: Float = 0.7f,
        val maxTokens: Int = 150,
        val baseUrl: String = ""
    )

    data class ChatTurn(
        val role: String,
        val text: String,
        val timestampMs: Long = 0L
    )

    data class AiMemoryProposal(
        val summary: String = "",
        val preferences: List<String> = emptyList(),
        val interests: List<String> = emptyList(),
        val constraints: List<String> = emptyList(),
        val consentConfirmed: Boolean = false
    )

    data class AiToolRequest(
        val tool: String,
        val query: String = "",
        val intent: String = "general",
        val reason: String = ""
    )

    data class AiStructuredDecision(
        val reply: String = "",
        val intent: String = "general",
        val confidence: Double = 0.0,
        val needsStoreData: Boolean = false,
        val storeQuery: String = "",
        val storeIntent: String = "general",
        val needsWebhookData: Boolean = false,
        val webhookQuery: String = "",
        val webhookReason: String = "",
        val toolRequests: List<AiToolRequest> = emptyList(),
        val needsHuman: Boolean = false,
        val accountAction: String = "",
        val accountActionConfirmed: Boolean = false,
        val memoryUpdate: AiMemoryProposal? = null,
        val selectedProductId: Long? = null,
        val isStructuredJson: Boolean = false
    )

    sealed class UrlValidationResult {
        data class Valid(val resolvedUrl: String) : UrlValidationResult()
        data class Invalid(val errorAr: String) : UrlValidationResult()
    }

    data class CollaborationAiOutcome(
        val decision: AiStructuredDecision?,
        val primaryEngineLabel: String,
        val activeEngineLabel: String,
        val switchedToFallback: Boolean,
        val primaryLatencyMs: Long = 0L,
        val fallbackLatencyMs: Long = 0L,
        val redactedError: String? = null,
        val failureCategory: EngineFailureCategory = EngineFailureCategory.NONE
    )

    data class ConnectionTestOutcome(
        val success: Boolean,
        val engineLabel: String,
        val model: String,
        val statusCode: Int,
        val latencyMs: Long,
        val replyPreview: String = "",
        val redactedError: String? = null
    )

    data class OpenAiToolDefinition(
        val name: String,
        val description: String,
        val parametersSchema: JsonObject
    )

    data class OpenAiToolCall(
        val id: String,
        val name: String,
        val argumentsJson: String
    )

    data class NativeChatMessage(
        val role: String,
        val content: String? = null,
        val toolCalls: List<OpenAiToolCall> = emptyList(),
        val toolCallId: String? = null,
        val name: String? = null
    )

    data class NativeToolTurnOutcome(
        val assistantText: String?,
        val toolCalls: List<OpenAiToolCall> = emptyList(),
        val decision: AiStructuredDecision? = null,
        val primaryEngineLabel: String,
        val activeEngineLabel: String,
        val switchedToFallback: Boolean,
        val primaryLatencyMs: Long = 0L,
        val fallbackLatencyMs: Long = 0L,
        val redactedError: String? = null,
        val failureCategory: EngineFailureCategory = EngineFailureCategory.NONE
    )

    private val parserJson = Json { ignoreUnknownKeys = true }

    // -------------------------------------------------------------------------
    // Legacy API (Preserved 100% for backward compatibility & existing unit tests)
    // -------------------------------------------------------------------------

    suspend fun generateReply(
        message: String,
        config: AIConfig,
        context: String = ""
    ): String? {
        return when (config.provider) {
            Provider.OPENAI -> callOpenAiCompatible(
                endpointUrl = resolveOpenAiEndpoint(config.baseUrl, fallbackToDefaultOpenAi = true),
                apiKey = resolveApiKey(config),
                model = config.model.ifBlank { "gpt-3.5-turbo" },
                systemContent = buildLegacySystemContent(config.systemPrompt, context),
                turns = emptyList(),
                userMessage = message,
                temperature = config.temperature,
                maxTokens = config.maxTokens,
                requireApiKey = true
            ).text
            Provider.NEW_API -> {
                val validated = validateExternalUrl(config.baseUrl, "/v1/chat/completions")
                if (validated !is UrlValidationResult.Valid) return null
                callOpenAiCompatible(
                    endpointUrl = validated.resolvedUrl,
                    apiKey = resolveApiKey(config),
                    model = config.model.ifBlank { "gpt-4o-mini" },
                    systemContent = buildLegacySystemContent(config.systemPrompt, context),
                    turns = emptyList(),
                    userMessage = message,
                    temperature = config.temperature,
                    maxTokens = config.maxTokens,
                    requireApiKey = true
                ).text
            }
            Provider.GEMINI -> callGemini(message, config, context)
            Provider.OLLAMA -> {
                val base = config.baseUrl.trim()
                if (base.isEmpty()) return null // loopback / unconfigured Ollama not available
                val validated = validateOllamaEndpoint(base)
                if (validated !is UrlValidationResult.Valid) return null
                callOllamaEndpoint(
                    endpointUrl = validated.resolvedUrl,
                    apiKey = resolveApiKey(config),
                    model = config.model.ifBlank { AiSettingsState.DEFAULT_QWEN_MODEL },
                    systemContent = buildLegacySystemContent(config.systemPrompt, context),
                    turns = emptyList(),
                    userMessage = message,
                    temperature = config.temperature,
                    maxTokens = config.maxTokens
                ).text
            }
        }
    }

    suspend fun generateReplyWithFallback(
        message: String,
        primaryConfig: AIConfig,
        fallbackConfig: AIConfig? = null,
        context: String = ""
    ): String? {
        val primaryReply = generateReply(message, primaryConfig, context)
        if (!primaryReply.isNullOrBlank()) return primaryReply

        val secondary = fallbackConfig ?: resolveAutomaticFallback(primaryConfig) ?: return null
        return generateReply(message, secondary, context)?.takeIf { it.isNotBlank() }
    }

    // -------------------------------------------------------------------------
    // Smart Collaboration API (New API primary + Ollama/Qwen fallback + JSON)
    // -------------------------------------------------------------------------

    suspend fun runCollaborationTurn(
        settings: AiSettingsState,
        userMessage: String,
        systemInstruction: String,
        recentTurns: List<ChatTurn> = emptyList(),
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): CollaborationAiOutcome {
        val primaryLabel = resolvePrimaryEngineLabel(settings)
        diagnosticLogger?.logTrace(
            traceId = traceId,
            operationType = "ai_collaboration_turn",
            stage = DiagnosticStage.STAGE_06_ENGINE_SELECTED,
            outcome = DiagnosticOutcome.SUCCESS,
            category = DiagnosticCategory.AI_ENGINE,
            engineUsed = primaryLabel,
            description = "تم اختيار المحرك الأساسي: $primaryLabel",
            isVerboseStep = true
        )

        val startPrimaryNs = System.nanoTime()
        val primaryResult = executeEngineTurn(
            settings = settings,
            useFallbackEngine = false,
            systemInstruction = systemInstruction,
            recentTurns = recentTurns,
            userMessage = userMessage,
            traceId = traceId
        )
        val primaryLatencyMs = ((System.nanoTime() - startPrimaryNs) / 1_000_000L).coerceAtLeast(1L)

        var primaryFailureCategory = primaryResult.failureCategory
        var primaryErrorText = primaryResult.error
        var primaryInvalidOrEmpty = false
        if (!primaryResult.text.isNullOrBlank()) {
            val decision = parseStructuredDecision(primaryResult.text)
            if (decision != null && isUsableDecision(decision)) {
                diagnosticLogger?.logTrace(
                    traceId = traceId,
                    operationType = "ai_primary_turn",
                    stage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.AI_ENGINE,
                    httpMethod = "POST",
                    rawUrl = settings.primaryBaseUrl,
                    latencyMs = primaryLatencyMs,
                    httpStatusCode = primaryResult.statusCode,
                    engineUsed = primaryLabel,
                    description = "تم استلام استجابة صالحة من المحرك الأساسي",
                    isVerboseStep = true
                )
                return CollaborationAiOutcome(
                    decision = decision,
                    primaryEngineLabel = primaryLabel,
                    activeEngineLabel = primaryLabel,
                    switchedToFallback = false,
                    primaryLatencyMs = primaryLatencyMs,
                    failureCategory = EngineFailureCategory.NONE
                )
            }
            primaryFailureCategory = EngineFailureCategory.INVALID_RESPONSE
            primaryErrorText = "استجابة غير صالحة أو فارغة من المحرك الرئيسي"
            primaryInvalidOrEmpty = true
        } else {
            if (primaryFailureCategory == EngineFailureCategory.NONE) {
                primaryFailureCategory = EngineFailureCategory.SERVICE_ERROR
            }
            if (primaryFailureCategory == EngineFailureCategory.INVALID_RESPONSE) {
                primaryInvalidOrEmpty = true
            }
        }

        val primaryError = primaryErrorText ?: "فشل الحصول على استجابة من المحرك الرئيسي"
        val primaryAnomalies = mutableListOf(DiagnosticAnomaly.PRIMARY_ENGINE_FAILED)
        if (primaryInvalidOrEmpty) {
            primaryAnomalies += if (primaryResult.text.isNullOrBlank()) {
                DiagnosticAnomaly.EMPTY_REPLY
            } else {
                DiagnosticAnomaly.INVALID_REPLY
            }
        }
        if (!settings.fallbackEnabled) {
            primaryAnomalies += DiagnosticAnomaly.FALLBACK_NOT_TRIGGERED
        }

        diagnosticLogger?.logTrace(
            traceId = traceId,
            operationType = "ai_primary_turn",
            stage = if (primaryInvalidOrEmpty) DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED else DiagnosticStage.STAGE_07_NEWAPI_DISPATCHED,
            outcome = DiagnosticOutcome.FAILURE,
            category = DiagnosticCategory.AI_ENGINE,
            httpMethod = "POST",
            rawUrl = settings.primaryBaseUrl,
            latencyMs = primaryLatencyMs,
            httpStatusCode = primaryResult.statusCode,
            errorCode = primaryFailureCategory.name.lowercase(),
            engineUsed = primaryLabel,
            description = redactError(primaryError),
            anomalies = primaryAnomalies
        )

        if (!settings.fallbackEnabled) {
            return CollaborationAiOutcome(
                decision = null,
                primaryEngineLabel = primaryLabel,
                activeEngineLabel = primaryLabel,
                switchedToFallback = false,
                primaryLatencyMs = primaryLatencyMs,
                redactedError = redactError(primaryError),
                failureCategory = primaryFailureCategory
            )
        }

        val fallbackLabel = resolveFallbackEngineLabel(settings)
        val startFallbackNs = System.nanoTime()
        val fallbackResult = executeEngineTurn(
            settings = settings,
            useFallbackEngine = true,
            systemInstruction = systemInstruction,
            recentTurns = recentTurns,
            userMessage = userMessage,
            traceId = traceId
        )
        val fallbackLatencyMs = ((System.nanoTime() - startFallbackNs) / 1_000_000L).coerceAtLeast(1L)

        var fallbackFailureCategory = fallbackResult.failureCategory
        var fallbackErrorText = fallbackResult.error
        var fallbackInvalidOrEmpty = false
        if (!fallbackResult.text.isNullOrBlank()) {
            val decision = parseStructuredDecision(fallbackResult.text)
            if (decision != null && isUsableDecision(decision)) {
                diagnosticLogger?.logTrace(
                    traceId = traceId,
                    operationType = "ai_fallback_turn",
                    stage = DiagnosticStage.STAGE_08_QWEN_FALLBACK_DISPATCHED,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.AI_ENGINE,
                    httpMethod = "POST",
                    rawUrl = if (settings.fallbackUseNewApiGateway) settings.primaryBaseUrl else settings.ollamaBaseUrl,
                    latencyMs = fallbackLatencyMs,
                    httpStatusCode = fallbackResult.statusCode,
                    engineUsed = fallbackLabel,
                    fallbackTriggered = true,
                    description = "تم التحويل بنجاح إلى المحرك الاحتياطي: $fallbackLabel",
                    isVerboseStep = false
                )
                return CollaborationAiOutcome(
                    decision = decision,
                    primaryEngineLabel = primaryLabel,
                    activeEngineLabel = fallbackLabel,
                    switchedToFallback = true,
                    primaryLatencyMs = primaryLatencyMs,
                    fallbackLatencyMs = fallbackLatencyMs,
                    redactedError = redactError(primaryError),
                    failureCategory = EngineFailureCategory.NONE
                )
            }
            fallbackFailureCategory = EngineFailureCategory.INVALID_RESPONSE
            fallbackErrorText = "استجابة غير صالحة أو فارغة من المحرك الاحتياطي"
            fallbackInvalidOrEmpty = true
        } else {
            if (fallbackFailureCategory == EngineFailureCategory.NONE) {
                fallbackFailureCategory = EngineFailureCategory.SERVICE_ERROR
            }
            if (fallbackFailureCategory == EngineFailureCategory.INVALID_RESPONSE) {
                fallbackInvalidOrEmpty = true
            }
        }

        val effectiveFailureCategory = when {
            primaryFailureCategory == EngineFailureCategory.TIMEOUT &&
                fallbackFailureCategory == EngineFailureCategory.TIMEOUT -> EngineFailureCategory.TIMEOUT
            primaryFailureCategory == EngineFailureCategory.INVALID_RESPONSE &&
                fallbackFailureCategory == EngineFailureCategory.INVALID_RESPONSE -> EngineFailureCategory.INVALID_RESPONSE
            fallbackFailureCategory == EngineFailureCategory.TIMEOUT ||
                primaryFailureCategory == EngineFailureCategory.TIMEOUT -> EngineFailureCategory.TIMEOUT
            fallbackFailureCategory == EngineFailureCategory.INVALID_RESPONSE -> EngineFailureCategory.INVALID_RESPONSE
            else -> EngineFailureCategory.SERVICE_ERROR
        }

        val combinedError = buildString {
            append(primaryError)
            if (!fallbackErrorText.isNullOrBlank()) {
                append(" | الاحتياطي: ")
                append(fallbackErrorText)
            }
        }
        val fallbackAnomalies = mutableListOf(
            DiagnosticAnomaly.PRIMARY_ENGINE_FAILED,
            DiagnosticAnomaly.FALLBACK_ENGINE_FAILED
        )
        if (fallbackInvalidOrEmpty) {
            fallbackAnomalies += if (fallbackResult.text.isNullOrBlank()) {
                DiagnosticAnomaly.EMPTY_REPLY
            } else {
                DiagnosticAnomaly.INVALID_REPLY
            }
        }
        diagnosticLogger?.logTrace(
            traceId = traceId,
            operationType = "ai_fallback_turn",
            stage = DiagnosticStage.STAGE_08_QWEN_FALLBACK_DISPATCHED,
            outcome = DiagnosticOutcome.FAILURE,
            category = DiagnosticCategory.AI_ENGINE,
            httpMethod = "POST",
            rawUrl = if (settings.fallbackUseNewApiGateway) settings.primaryBaseUrl else settings.ollamaBaseUrl,
            latencyMs = fallbackLatencyMs,
            httpStatusCode = fallbackResult.statusCode,
            errorCode = effectiveFailureCategory.name.lowercase(),
            engineUsed = fallbackLabel,
            fallbackTriggered = true,
            description = redactError(combinedError),
            anomalies = fallbackAnomalies
        )
        return CollaborationAiOutcome(
            decision = null,
            primaryEngineLabel = primaryLabel,
            activeEngineLabel = fallbackLabel,
            switchedToFallback = true,
            primaryLatencyMs = primaryLatencyMs,
            fallbackLatencyMs = fallbackLatencyMs,
            redactedError = redactError(combinedError),
            failureCategory = effectiveFailureCategory
        )
    }

    suspend fun testPrimaryConnection(settings: AiSettingsState): ConnectionTestOutcome {
        val model = settings.effectivePrimaryModel()
        val label = resolvePrimaryEngineLabel(settings)
        val result = executeEngineTurn(
            settings = settings,
            useFallbackEngine = false,
            systemInstruction = "أنت مساعد اختبار اتصال مختصر. أجب بجملة عربية قصيرة.",
            recentTurns = emptyList(),
            userMessage = "اختبار اتصال قصير"
        )
        return ConnectionTestOutcome(
            success = !result.text.isNullOrBlank(),
            engineLabel = label,
            model = model,
            statusCode = result.statusCode,
            latencyMs = result.latencyMs,
            replyPreview = result.text.orEmpty(),
            redactedError = result.error?.let(::redactError)
        )
    }

    suspend fun testFallbackConnection(settings: AiSettingsState): ConnectionTestOutcome {
        val model = settings.effectiveOllamaModel()
        val label = resolveFallbackEngineLabel(settings)
        val result = executeEngineTurn(
            settings = settings,
            useFallbackEngine = true,
            systemInstruction = "أنت مساعد اختبار اتصال مختصر. أجب بجملة عربية قصيرة.",
            recentTurns = emptyList(),
            userMessage = "اختبار اتصال قصير"
        )
        return ConnectionTestOutcome(
            success = !result.text.isNullOrBlank(),
            engineLabel = label,
            model = model,
            statusCode = result.statusCode,
            latencyMs = result.latencyMs,
            replyPreview = result.text.orEmpty(),
            redactedError = result.error?.let(::redactError)
        )
    }

    private data class RawTurnCallResult(
        val text: String? = null,
        val toolCalls: List<OpenAiToolCall> = emptyList(),
        val statusCode: Int = -1,
        val latencyMs: Long = 0L,
        val error: String? = null,
        val failureCategory: EngineFailureCategory = EngineFailureCategory.NONE
    )

    /**
     * Executes one LLM turn using OpenAI Native Tool Calling (`tools`, `tool_choice: "auto"`,
     * `assistant.tool_calls`, `role: "tool"` with `tool_call_id`), with automatic failover:
     * NewAPI Primary -> Ollama/Qwen Fallback -> Gemini Direct (when Gemini key is configured).
     */
    suspend fun runNativeToolTurn(
        settings: AiSettingsState,
        systemInstruction: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition> = emptyList(),
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): NativeToolTurnOutcome {
        val primaryLabel = resolvePrimaryEngineLabel(settings)
        diagnosticLogger?.logTrace(
            traceId = traceId,
            operationType = "ai_native_tool_turn",
            stage = DiagnosticStage.STAGE_06_ENGINE_SELECTED,
            outcome = DiagnosticOutcome.SUCCESS,
            category = DiagnosticCategory.AI_ENGINE,
            engineUsed = primaryLabel,
            description = "تم اختيار المحرك الأساسي لدورة الأدوات: $primaryLabel",
            isVerboseStep = true
        )

        val startPrimaryNs = System.nanoTime()
        val primaryResult = executeNativeEngineTurn(
            settings = settings,
            useFallbackEngine = false,
            systemInstruction = systemInstruction,
            messages = messages,
            tools = tools,
            traceId = traceId
        )
        val primaryLatencyMs = ((System.nanoTime() - startPrimaryNs) / 1_000_000L).coerceAtLeast(1L)

        val primaryHasToolCalls = primaryResult.toolCalls.isNotEmpty()
        val primaryDecision = if (!primaryHasToolCalls && !primaryResult.text.isNullOrBlank()) {
            parseStructuredDecision(primaryResult.text)?.takeIf(::isUsableDecision)
        } else {
            null
        }
        if (primaryHasToolCalls || primaryDecision != null) {
            diagnosticLogger?.logTrace(
                traceId = traceId,
                operationType = "ai_primary_turn",
                stage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
                outcome = DiagnosticOutcome.SUCCESS,
                category = DiagnosticCategory.AI_ENGINE,
                httpMethod = "POST",
                rawUrl = settings.primaryBaseUrl,
                latencyMs = primaryLatencyMs,
                httpStatusCode = primaryResult.statusCode,
                engineUsed = primaryLabel,
                description = if (primaryHasToolCalls) {
                    "استلم المحرك الأساسي tool_calls (${primaryResult.toolCalls.joinToString { it.name }})"
                } else {
                    "تم استلام استجابة صالحة من المحرك الأساسي"
                },
                isVerboseStep = true
            )
            return NativeToolTurnOutcome(
                assistantText = primaryResult.text,
                toolCalls = primaryResult.toolCalls,
                decision = primaryDecision,
                primaryEngineLabel = primaryLabel,
                activeEngineLabel = primaryLabel,
                switchedToFallback = false,
                primaryLatencyMs = primaryLatencyMs,
                failureCategory = EngineFailureCategory.NONE
            )
        }

        val primaryFailureCategory = when {
            !primaryResult.text.isNullOrBlank() -> EngineFailureCategory.INVALID_RESPONSE
            primaryResult.failureCategory != EngineFailureCategory.NONE -> primaryResult.failureCategory
            else -> EngineFailureCategory.SERVICE_ERROR
        }
        val primaryError = if (!primaryResult.text.isNullOrBlank()) {
            "استجابة غير صالحة أو فارغة من المحرك الرئيسي"
        } else {
            primaryResult.error ?: "فشل الحصول على استجابة من المحرك الرئيسي"
        }

        if (!settings.fallbackEnabled) {
            return NativeToolTurnOutcome(
                assistantText = null,
                toolCalls = emptyList(),
                decision = null,
                primaryEngineLabel = primaryLabel,
                activeEngineLabel = primaryLabel,
                switchedToFallback = false,
                primaryLatencyMs = primaryLatencyMs,
                redactedError = redactError(primaryError),
                failureCategory = primaryFailureCategory
            )
        }

        val fallbackLabel = resolveFallbackEngineLabel(settings)
        val startFallbackNs = System.nanoTime()
        val fallbackResult = executeNativeEngineTurn(
            settings = settings,
            useFallbackEngine = true,
            systemInstruction = systemInstruction,
            messages = messages,
            tools = tools,
            traceId = traceId
        )
        val fallbackLatencyMs = ((System.nanoTime() - startFallbackNs) / 1_000_000L).coerceAtLeast(1L)

        val fallbackHasToolCalls = fallbackResult.toolCalls.isNotEmpty()
        val fallbackDecision = if (!fallbackHasToolCalls && !fallbackResult.text.isNullOrBlank()) {
            parseStructuredDecision(fallbackResult.text)?.takeIf(::isUsableDecision)
        } else {
            null
        }
        if (fallbackHasToolCalls || fallbackDecision != null) {
            diagnosticLogger?.logTrace(
                traceId = traceId,
                operationType = "ai_fallback_turn",
                stage = DiagnosticStage.STAGE_08_QWEN_FALLBACK_DISPATCHED,
                outcome = DiagnosticOutcome.SUCCESS,
                category = DiagnosticCategory.AI_ENGINE,
                httpMethod = "POST",
                rawUrl = if (settings.fallbackUseNewApiGateway) settings.primaryBaseUrl else settings.ollamaBaseUrl,
                latencyMs = fallbackLatencyMs,
                httpStatusCode = fallbackResult.statusCode,
                engineUsed = fallbackLabel,
                fallbackTriggered = true,
                description = "تم التحويل بنجاح إلى المحرك الاحتياطي: $fallbackLabel",
                isVerboseStep = false
            )
            return NativeToolTurnOutcome(
                assistantText = fallbackResult.text,
                toolCalls = fallbackResult.toolCalls,
                decision = fallbackDecision,
                primaryEngineLabel = primaryLabel,
                activeEngineLabel = fallbackLabel,
                switchedToFallback = true,
                primaryLatencyMs = primaryLatencyMs,
                fallbackLatencyMs = fallbackLatencyMs,
                redactedError = redactError(primaryError),
                failureCategory = EngineFailureCategory.NONE
            )
        }

        // Optional 3rd tier: Gemini Direct if explicitly provisioned in SecretVault and Primary wasn't already Gemini
        val geminiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.GEMINI)).trim()
        if (settings.provider != Provider.GEMINI && geminiKey.isNotBlank()) {
            val geminiModel = Provider.GEMINI.defaultModels.first()
            val geminiStartNs = System.nanoTime()
            val geminiResult = callGeminiNative(
                apiKey = geminiKey,
                model = geminiModel,
                systemInstruction = systemInstruction,
                messages = messages,
                tools = tools,
                temperature = settings.temperature,
                maxTokens = settings.maxTokens,
                traceId = traceId
            )
            val geminiLatencyMs = ((System.nanoTime() - geminiStartNs) / 1_000_000L).coerceAtLeast(1L)
            val geminiHasToolCalls = geminiResult.toolCalls.isNotEmpty()
            val geminiDecision = if (!geminiHasToolCalls && !geminiResult.text.isNullOrBlank()) {
                parseStructuredDecision(geminiResult.text)?.takeIf(::isUsableDecision)
            } else {
                null
            }
            if (geminiHasToolCalls || geminiDecision != null) {
                return NativeToolTurnOutcome(
                    assistantText = geminiResult.text,
                    toolCalls = geminiResult.toolCalls,
                    decision = geminiDecision,
                    primaryEngineLabel = primaryLabel,
                    activeEngineLabel = "Gemini ($geminiModel)",
                    switchedToFallback = true,
                    primaryLatencyMs = primaryLatencyMs,
                    fallbackLatencyMs = fallbackLatencyMs + geminiLatencyMs,
                    redactedError = redactError(primaryError),
                    failureCategory = EngineFailureCategory.NONE
                )
            }
        }

        val fallbackFailureCategory = when {
            !fallbackResult.text.isNullOrBlank() -> EngineFailureCategory.INVALID_RESPONSE
            fallbackResult.failureCategory != EngineFailureCategory.NONE -> fallbackResult.failureCategory
            else -> EngineFailureCategory.SERVICE_ERROR
        }
        val effectiveFailureCategory = when {
            primaryFailureCategory == EngineFailureCategory.TIMEOUT &&
                fallbackFailureCategory == EngineFailureCategory.TIMEOUT -> EngineFailureCategory.TIMEOUT
            primaryFailureCategory == EngineFailureCategory.INVALID_RESPONSE &&
                fallbackFailureCategory == EngineFailureCategory.INVALID_RESPONSE -> EngineFailureCategory.INVALID_RESPONSE
            fallbackFailureCategory == EngineFailureCategory.TIMEOUT ||
                primaryFailureCategory == EngineFailureCategory.TIMEOUT -> EngineFailureCategory.TIMEOUT
            fallbackFailureCategory == EngineFailureCategory.INVALID_RESPONSE -> EngineFailureCategory.INVALID_RESPONSE
            else -> EngineFailureCategory.SERVICE_ERROR
        }
        val combinedError = buildString {
            append(primaryError)
            if (!fallbackResult.error.isNullOrBlank()) {
                append(" | الاحتياطي: ")
                append(fallbackResult.error)
            }
        }
        return NativeToolTurnOutcome(
            assistantText = null,
            toolCalls = emptyList(),
            decision = null,
            primaryEngineLabel = primaryLabel,
            activeEngineLabel = fallbackLabel,
            switchedToFallback = true,
            primaryLatencyMs = primaryLatencyMs,
            fallbackLatencyMs = fallbackLatencyMs,
            redactedError = redactError(combinedError),
            failureCategory = effectiveFailureCategory
        )
    }

    private suspend fun executeNativeEngineTurn(
        settings: AiSettingsState,
        useFallbackEngine: Boolean,
        systemInstruction: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition>,
        traceId: String
    ): RawTurnCallResult {
        if (!useFallbackEngine) {
            return when (settings.provider) {
                Provider.NEW_API -> {
                    val urlCheck = validateExternalUrl(settings.primaryBaseUrl.trim(), "/v1/chat/completions")
                    if (urlCheck !is UrlValidationResult.Valid) {
                        return RawTurnCallResult(
                            error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    val apiKey = resolvePrimaryNewApiKey()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح New API غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    callOpenAiCompatibleNative(
                        endpointUrl = urlCheck.resolvedUrl,
                        apiKey = apiKey,
                        model = settings.effectivePrimaryModel(),
                        systemContent = systemInstruction,
                        messages = messages,
                        tools = tools,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens,
                        requireApiKey = true,
                        traceId = traceId
                    )
                }
                Provider.OPENAI -> {
                    val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.OPENAI)).trim()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح OpenAI غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    callOpenAiCompatibleNative(
                        endpointUrl = OPENAI_URL,
                        apiKey = apiKey,
                        model = settings.effectivePrimaryModel(),
                        systemContent = systemInstruction,
                        messages = messages,
                        tools = tools,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens,
                        requireApiKey = true,
                        traceId = traceId
                    )
                }
                Provider.GEMINI -> {
                    val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.GEMINI)).trim()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح Gemini غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    callGeminiNative(
                        apiKey = apiKey,
                        model = settings.effectivePrimaryModel(),
                        systemInstruction = systemInstruction,
                        messages = messages,
                        tools = tools,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens,
                        traceId = traceId
                    )
                }
                Provider.OLLAMA -> {
                    executeOllamaNativeCall(
                        settings = settings,
                        systemInstruction = systemInstruction,
                        messages = messages,
                        tools = tools,
                        traceId = traceId
                    )
                }
            }
        } else {
            if (settings.fallbackUseNewApiGateway) {
                val urlCheck = validateExternalUrl(settings.primaryBaseUrl.trim(), "/v1/chat/completions")
                if (urlCheck !is UrlValidationResult.Valid) {
                    return RawTurnCallResult(
                        error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                        failureCategory = EngineFailureCategory.SERVICE_ERROR
                    )
                }
                val apiKey = resolvePrimaryNewApiKey()
                if (apiKey.isBlank()) {
                    return RawTurnCallResult(
                        error = "مفتاح بوابة New API غير متوفر للاحتياطي",
                        failureCategory = EngineFailureCategory.SERVICE_ERROR
                    )
                }
                return callOpenAiCompatibleNative(
                    endpointUrl = urlCheck.resolvedUrl,
                    apiKey = apiKey,
                    model = settings.effectiveOllamaModel(),
                    systemContent = systemInstruction,
                    messages = messages,
                    tools = tools,
                    temperature = settings.temperature,
                    maxTokens = settings.maxTokens,
                    requireApiKey = true,
                    traceId = traceId
                )
            }
            return executeOllamaNativeCall(
                settings = settings,
                systemInstruction = systemInstruction,
                messages = messages,
                tools = tools,
                traceId = traceId
            )
        }
    }

    private suspend fun executeOllamaNativeCall(
        settings: AiSettingsState,
        systemInstruction: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition>,
        traceId: String
    ): RawTurnCallResult {
        val rawUrl = settings.ollamaBaseUrl.trim()
        val urlCheck = validateOllamaEndpoint(rawUrl)
        if (urlCheck !is UrlValidationResult.Valid) {
            return RawTurnCallResult(
                error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
        }
        val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.OLLAMA)).trim()
            .ifBlank { resolvePrimaryNewApiKey() }
        return callOllamaEndpointNative(
            endpointUrl = urlCheck.resolvedUrl,
            apiKey = apiKey,
            model = settings.effectiveOllamaModel(),
            systemContent = systemInstruction,
            messages = messages,
            tools = tools,
            temperature = settings.temperature,
            maxTokens = settings.maxTokens,
            traceId = traceId
        )
    }

    private suspend fun executeEngineTurn(
        settings: AiSettingsState,
        useFallbackEngine: Boolean,
        systemInstruction: String,
        recentTurns: List<ChatTurn>,
        userMessage: String,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        if (!useFallbackEngine) {
            return when (settings.provider) {
                Provider.NEW_API -> {
                    val baseUrl = settings.primaryBaseUrl.trim()
                    val urlCheck = validateExternalUrl(baseUrl, "/v1/chat/completions")
                    if (urlCheck !is UrlValidationResult.Valid) {
                        return RawTurnCallResult(
                            error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    val apiKey = resolvePrimaryNewApiKey()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح New API غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    callOpenAiCompatible(
                        endpointUrl = urlCheck.resolvedUrl,
                        apiKey = apiKey,
                        model = settings.effectivePrimaryModel(),
                        systemContent = systemInstruction,
                        turns = recentTurns,
                        userMessage = userMessage,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens,
                        requireApiKey = true,
                        traceId = traceId
                    )
                }
                Provider.OPENAI -> {
                    val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.OPENAI)).trim()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح OpenAI غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    callOpenAiCompatible(
                        endpointUrl = OPENAI_URL,
                        apiKey = apiKey,
                        model = settings.effectivePrimaryModel(),
                        systemContent = systemInstruction,
                        turns = recentTurns,
                        userMessage = userMessage,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens,
                        requireApiKey = true,
                        traceId = traceId
                    )
                }
                Provider.GEMINI -> {
                    val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.GEMINI)).trim()
                    if (apiKey.isBlank()) {
                        return RawTurnCallResult(
                            error = "مفتاح Gemini غير مهيأ في SecretVault",
                            failureCategory = EngineFailureCategory.SERVICE_ERROR
                        )
                    }
                    val contextSummary = recentTurns.joinToString("\n") { "${it.role}: ${it.text}" }
                    callGeminiDetailed(
                        msg = userMessage,
                        config = AIConfig(
                            provider = Provider.GEMINI,
                            apiKey = apiKey,
                            model = settings.effectivePrimaryModel(),
                            systemPrompt = systemInstruction,
                            temperature = settings.temperature,
                            maxTokens = settings.maxTokens
                        ),
                        ctx = contextSummary
                    )
                }
                Provider.OLLAMA -> {
                    executeOllamaCall(settings, systemInstruction, recentTurns, userMessage, traceId)
                }
            }
        } else {
            // Fallback engine: either Qwen via New API gateway OR direct HTTPS Ollama URL
            if (settings.fallbackUseNewApiGateway) {
                val baseUrl = settings.primaryBaseUrl.trim()
                val urlCheck = validateExternalUrl(baseUrl, "/v1/chat/completions")
                if (urlCheck !is UrlValidationResult.Valid) {
                    return RawTurnCallResult(
                        error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                        failureCategory = EngineFailureCategory.SERVICE_ERROR
                    )
                }
                val apiKey = resolvePrimaryNewApiKey()
                if (apiKey.isBlank()) {
                    return RawTurnCallResult(
                        error = "مفتاح بوابة New API غير متوفر للاحتياطي",
                        failureCategory = EngineFailureCategory.SERVICE_ERROR
                    )
                }
                return callOpenAiCompatible(
                    endpointUrl = urlCheck.resolvedUrl,
                    apiKey = apiKey,
                    model = settings.effectiveOllamaModel(),
                    systemContent = systemInstruction,
                    turns = recentTurns,
                    userMessage = userMessage,
                    temperature = settings.temperature,
                    maxTokens = settings.maxTokens,
                    requireApiKey = true,
                    traceId = traceId
                )
            }
            return executeOllamaCall(settings, systemInstruction, recentTurns, userMessage, traceId)
        }
    }

    private suspend fun executeOllamaCall(
        settings: AiSettingsState,
        systemInstruction: String,
        recentTurns: List<ChatTurn>,
        userMessage: String,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        val rawUrl = settings.ollamaBaseUrl.trim()
        val urlCheck = validateOllamaEndpoint(rawUrl)
        if (urlCheck !is UrlValidationResult.Valid) {
            // Secondary automatic fallback to Gemini if legacy OpenAI failed and Ollama URL wasn't set
            val gemKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.GEMINI)).trim()
            if (settings.primaryBaseUrl.isBlank() && settings.provider == Provider.OPENAI && gemKey.isNotBlank()) {
                val reply = callGemini(
                    msg = userMessage,
                    config = AIConfig(
                        provider = Provider.GEMINI,
                        apiKey = gemKey,
                        model = Provider.GEMINI.defaultModels.first(),
                        systemPrompt = systemInstruction,
                        temperature = settings.temperature,
                        maxTokens = settings.maxTokens
                    ),
                    ctx = recentTurns.joinToString("\n") { "${it.role}: ${it.text}" }
                )
                if (!reply.isNullOrBlank()) {
                    return RawTurnCallResult(text = reply, statusCode = 200)
                }
            }
            return RawTurnCallResult(
                error = (urlCheck as UrlValidationResult.Invalid).errorAr,
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
        }

        val apiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.OLLAMA)).trim()
            .ifBlank { resolvePrimaryNewApiKey() }
        return callOllamaEndpoint(
            endpointUrl = urlCheck.resolvedUrl,
            apiKey = apiKey,
            model = settings.effectiveOllamaModel(),
            systemContent = systemInstruction,
            turns = recentTurns,
            userMessage = userMessage,
            temperature = settings.temperature,
            maxTokens = settings.maxTokens,
            traceId = traceId
        )
    }

    private fun resolvePrimaryNewApiKey(): String {
        return vault.get(AiSettingsPrefs.KEY_REF_NEW_API).trim()
            .ifBlank { vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.OPENAI)).trim() }
    }

    private fun resolvePrimaryEngineLabel(settings: AiSettingsState): String {
        return when (settings.provider) {
            Provider.NEW_API -> "New API (${settings.effectivePrimaryModel()})"
            else -> "${settings.provider.labelAr} (${settings.effectivePrimaryModel()})"
        }
    }

    private fun resolveFallbackEngineLabel(settings: AiSettingsState): String {
        val qwenModel = settings.effectiveOllamaModel()
        return if (settings.fallbackUseNewApiGateway) {
            "Qwen via New API ($qwenModel)"
        } else {
            "Ollama ($qwenModel)"
        }
    }

    private fun resolveAutomaticFallback(primaryConfig: AIConfig): AIConfig? {
        val altProvider = when (primaryConfig.provider) {
            Provider.OPENAI, Provider.NEW_API -> Provider.GEMINI
            Provider.GEMINI -> Provider.OPENAI
            Provider.OLLAMA -> Provider.OPENAI
        }
        val altKey = vault.get(AiSettingsPrefs.apiKeyRefFor(altProvider))
        if (altKey.isBlank()) {
            if (primaryConfig.provider == Provider.OLLAMA) {
                val geminiKey = vault.get(AiSettingsPrefs.apiKeyRefFor(Provider.GEMINI))
                if (geminiKey.isNotBlank()) {
                    return AIConfig(
                        provider = Provider.GEMINI,
                        apiKey = geminiKey,
                        model = Provider.GEMINI.defaultModels.first(),
                        systemPrompt = primaryConfig.systemPrompt,
                        temperature = primaryConfig.temperature,
                        maxTokens = primaryConfig.maxTokens
                    )
                }
            }
            return null
        }
        return AIConfig(
            provider = altProvider,
            apiKey = altKey,
            model = altProvider.defaultModels.first(),
            systemPrompt = primaryConfig.systemPrompt,
            temperature = primaryConfig.temperature,
            maxTokens = primaryConfig.maxTokens
        )
    }

    private fun resolveApiKey(config: AIConfig): String {
        val direct = config.apiKey.trim()
        if (direct.isNotEmpty()) {
            val fromVault = vault.get(direct)
            return if (fromVault.isNotEmpty()) fromVault else direct
        }
        return vault.get(AiSettingsPrefs.apiKeyRefFor(config.provider)).trim()
    }

    private fun buildLegacySystemContent(systemPrompt: String, ctx: String): String {
        return buildString {
            if (systemPrompt.isNotBlank()) append(systemPrompt.trim())
            if (ctx.isNotBlank()) {
                if (isNotEmpty()) append("\n\n")
                append("سياق المحادثة:\n")
                append(ctx.trim())
            }
        }
    }

    private suspend fun callOpenAiCompatible(
        endpointUrl: String,
        apiKey: String,
        model: String,
        systemContent: String,
        turns: List<ChatTurn>,
        userMessage: String,
        temperature: Float,
        maxTokens: Int,
        requireApiKey: Boolean,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        val nativeMessages = buildList {
            turns.forEach { turn ->
                val normalizedRole = when (turn.role.lowercase()) {
                    "assistant" -> "assistant"
                    "system" -> "system"
                    else -> "user"
                }
                if (turn.text.isNotBlank()) {
                    add(NativeChatMessage(role = normalizedRole, content = turn.text))
                }
            }
            add(NativeChatMessage(role = "user", content = userMessage))
        }
        return callOpenAiCompatibleNative(
            endpointUrl = endpointUrl,
            apiKey = apiKey,
            model = model,
            systemContent = systemContent,
            messages = nativeMessages,
            tools = emptyList(),
            temperature = temperature,
            maxTokens = maxTokens,
            requireApiKey = requireApiKey,
            traceId = traceId
        )
    }

    private suspend fun callOpenAiCompatibleNative(
        endpointUrl: String,
        apiKey: String,
        model: String,
        systemContent: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition>,
        temperature: Float,
        maxTokens: Int,
        requireApiKey: Boolean,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        if (requireApiKey && apiKey.isBlank()) {
            return RawTurnCallResult(
                error = "مفتاح API مطلوب",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
        }

        val messagesArray = buildOpenAiMessagesJson(systemContent, messages)
        val payload = buildJsonObject {
            put("model", JsonPrimitive(model))
            put("messages", messagesArray)
            if (tools.isNotEmpty()) {
                put("tools", buildOpenAiToolsJson(tools))
                put("tool_choice", JsonPrimitive("auto"))
            }
            put("temperature", JsonPrimitive(temperature.coerceIn(0f, 1f)))
            put("max_tokens", JsonPrimitive(maxTokens.coerceIn(50, 1200)))
        }.toString()

        val headers = buildMap {
            if (apiKey.isNotBlank()) put("Authorization", "Bearer $apiKey")
            put(DiagnosticSanitizer.HEADER_TRACE_ID, traceId)
        }

        return when (
            val result = transport.execute(
                url = endpointUrl,
                method = "POST",
                headers = headers,
                body = payload,
                contentType = "JSON",
                maxAttempts = 1,
                timeoutSeconds = HttpTransport.DEFAULT_TIMEOUT_SECONDS
            )
        ) {
            is HttpTransport.Result.Success -> {
                val parsed = parseOpenAiDetailedResponse(result.body)
                if (parsed.text.isNullOrBlank() && parsed.toolCalls.isEmpty()) {
                    RawTurnCallResult(
                        statusCode = result.code,
                        latencyMs = result.ms,
                        error = "استجابة فارغة أو غير صالحة من الخادم",
                        failureCategory = EngineFailureCategory.INVALID_RESPONSE
                    )
                } else {
                    RawTurnCallResult(
                        text = parsed.text,
                        toolCalls = parsed.toolCalls,
                        statusCode = result.code,
                        latencyMs = result.ms
                    )
                }
            }
            is HttpTransport.Result.Conflict -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = "تعارض من الخادم (HTTP 409)",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
            is HttpTransport.Result.Failure -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = redactError(result.error),
                failureCategory = classifyFailure(result)
            )
        }
    }

    private suspend fun callOllamaEndpoint(
        endpointUrl: String,
        apiKey: String,
        model: String,
        systemContent: String,
        turns: List<ChatTurn>,
        userMessage: String,
        temperature: Float,
        maxTokens: Int,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        val nativeMessages = buildList {
            turns.forEach { turn ->
                if (turn.text.isNotBlank()) {
                    add(NativeChatMessage(role = if (turn.role == "assistant") "assistant" else "user", content = turn.text))
                }
            }
            add(NativeChatMessage(role = "user", content = userMessage))
        }
        return callOllamaEndpointNative(
            endpointUrl = endpointUrl,
            apiKey = apiKey,
            model = model,
            systemContent = systemContent,
            messages = nativeMessages,
            tools = emptyList(),
            temperature = temperature,
            maxTokens = maxTokens,
            traceId = traceId
        )
    }

    private suspend fun callOllamaEndpointNative(
        endpointUrl: String,
        apiKey: String,
        model: String,
        systemContent: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition>,
        temperature: Float,
        maxTokens: Int,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        // OpenAI-compatible gateway URL if it ends with /chat/completions
        if (endpointUrl.endsWith("/chat/completions", ignoreCase = true)) {
            return callOpenAiCompatibleNative(
                endpointUrl = endpointUrl,
                apiKey = apiKey,
                model = model,
                systemContent = systemContent,
                messages = messages,
                tools = tools,
                temperature = temperature,
                maxTokens = maxTokens,
                requireApiKey = false,
                traceId = traceId
            )
        }

        val ollamaMessages = buildJsonArray {
            if (systemContent.isNotBlank()) {
                add(buildJsonObject {
                    put("role", JsonPrimitive("system"))
                    put("content", JsonPrimitive(systemContent))
                })
            }
            messages.forEach { msg ->
                val role = msg.role.trim().lowercase()
                when (role) {
                    "assistant" -> {
                        add(buildJsonObject {
                            put("role", JsonPrimitive("assistant"))
                            put("content", JsonPrimitive(msg.content.orEmpty()))
                            if (msg.toolCalls.isNotEmpty()) {
                                put("tool_calls", buildJsonArray {
                                    msg.toolCalls.forEach { tc ->
                                        val argsObj = runCatching {
                                            parserJson.parseToJsonElement(tc.argumentsJson) as? JsonObject
                                        }.getOrNull() ?: buildJsonObject {
                                            put("raw", JsonPrimitive(tc.argumentsJson))
                                        }
                                        add(buildJsonObject {
                                            put("id", JsonPrimitive(tc.id))
                                            put("type", JsonPrimitive("function"))
                                            put("function", buildJsonObject {
                                                put("name", JsonPrimitive(tc.name))
                                                put("arguments", argsObj)
                                            })
                                        })
                                    }
                                })
                            }
                        })
                    }
                    "tool" -> {
                        add(buildJsonObject {
                            put("role", JsonPrimitive("tool"))
                            if (!msg.toolCallId.isNullOrBlank()) {
                                put("tool_call_id", JsonPrimitive(msg.toolCallId))
                            }
                            if (!msg.name.isNullOrBlank()) {
                                put("name", JsonPrimitive(msg.name))
                            }
                            put("content", JsonPrimitive(msg.content.orEmpty()))
                        })
                    }
                    else -> {
                        if (!msg.content.isNullOrBlank()) {
                            add(buildJsonObject {
                                put("role", JsonPrimitive(if (role == "system") "system" else "user"))
                                put("content", JsonPrimitive(msg.content))
                            })
                        }
                    }
                }
            }
        }

        val payload = buildJsonObject {
            put("model", JsonPrimitive(model))
            put("stream", JsonPrimitive(false))
            put("messages", ollamaMessages)
            if (tools.isNotEmpty()) {
                put("tools", buildOpenAiToolsJson(tools))
            }
            put("options", buildJsonObject {
                put("temperature", JsonPrimitive(temperature.coerceIn(0f, 1f)))
                put("num_predict", JsonPrimitive(maxTokens.coerceIn(50, 1200)))
            })
        }.toString()

        val headers = buildMap {
            if (apiKey.isNotBlank()) put("Authorization", "Bearer $apiKey")
            put(DiagnosticSanitizer.HEADER_TRACE_ID, traceId)
        }

        return when (
            val result = transport.execute(
                url = endpointUrl,
                method = "POST",
                headers = headers,
                body = payload,
                contentType = "JSON",
                maxAttempts = 1,
                timeoutSeconds = HttpTransport.DEFAULT_TIMEOUT_SECONDS
            )
        ) {
            is HttpTransport.Result.Success -> {
                val parsed = parseOllamaDetailedResponse(result.body).let { o ->
                    if (o.text.isNullOrBlank() && o.toolCalls.isEmpty()) {
                        parseOpenAiDetailedResponse(result.body)
                    } else {
                        o
                    }
                }
                if (parsed.text.isNullOrBlank() && parsed.toolCalls.isEmpty()) {
                    RawTurnCallResult(
                        statusCode = result.code,
                        latencyMs = result.ms,
                        error = "استجابة Ollama فارغة",
                        failureCategory = EngineFailureCategory.INVALID_RESPONSE
                    )
                } else {
                    RawTurnCallResult(
                        text = parsed.text,
                        toolCalls = parsed.toolCalls,
                        statusCode = result.code,
                        latencyMs = result.ms
                    )
                }
            }
            is HttpTransport.Result.Conflict -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = "تعارض من الخادم (HTTP 409)",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
            is HttpTransport.Result.Failure -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = redactError(result.error),
                failureCategory = classifyFailure(result)
            )
        }
    }

    private suspend fun callGemini(msg: String, config: AIConfig, ctx: String): String? {
        return callGeminiDetailed(msg, config, ctx).text
    }

    private suspend fun callGeminiDetailed(msg: String, config: AIConfig, ctx: String): RawTurnCallResult {
        val apiKey = resolveApiKey(config)
        if (apiKey.isBlank()) {
            return RawTurnCallResult(
                error = "مفتاح Gemini غير مهيأ",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
        }

        val model = config.model.ifBlank { "gemini-1.5-pro" }
        val combinedPrompt = buildString {
            if (config.systemPrompt.isNotBlank()) {
                append(config.systemPrompt.trim())
                append("\n\n")
            }
            if (ctx.isNotBlank()) {
                append("السياق: ")
                append(ctx.trim())
                append("\n\n")
            }
            append(msg)
        }

        val payload = buildJsonObject {
            put("contents", buildJsonArray {
                add(buildJsonObject {
                    put("parts", buildJsonArray {
                        add(buildJsonObject {
                            put("text", JsonPrimitive(combinedPrompt))
                        })
                    })
                })
            })
            put("generationConfig", buildJsonObject {
                put("temperature", JsonPrimitive(config.temperature.coerceIn(0f, 1f)))
                put("maxOutputTokens", JsonPrimitive(config.maxTokens.coerceIn(50, 1200)))
            })
        }.toString()

        val url = "https://generativelanguage.googleapis.com/v1beta/models/$model:generateContent?key=$apiKey"
        return when (
            val result = transport.execute(
                url = url,
                method = "POST",
                body = payload,
                contentType = "JSON",
                maxAttempts = 1,
                timeoutSeconds = HttpTransport.DEFAULT_TIMEOUT_SECONDS
            )
        ) {
            is HttpTransport.Result.Success -> {
                val parsed = parseGeminiResponse(result.body)
                if (parsed.isNullOrBlank()) {
                    RawTurnCallResult(
                        statusCode = result.code,
                        latencyMs = result.ms,
                        error = "استجابة Gemini فارغة",
                        failureCategory = EngineFailureCategory.INVALID_RESPONSE
                    )
                } else {
                    RawTurnCallResult(text = parsed, statusCode = result.code, latencyMs = result.ms)
                }
            }
            is HttpTransport.Result.Conflict -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = "تعارض من خادم Gemini (HTTP 409)",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
            is HttpTransport.Result.Failure -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = redactError(result.error),
                failureCategory = classifyFailure(result)
            )
        }
    }

    private suspend fun callGeminiNative(
        apiKey: String,
        model: String,
        systemInstruction: String,
        messages: List<NativeChatMessage>,
        tools: List<OpenAiToolDefinition>,
        temperature: Float,
        maxTokens: Int,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): RawTurnCallResult {
        if (apiKey.isBlank()) {
            return RawTurnCallResult(
                error = "مفتاح Gemini غير مهيأ",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
        }
        val effectiveModel = model.ifBlank { "gemini-1.5-pro" }
        val contents = buildJsonArray {
            messages.forEach { msg ->
                when (msg.role.trim().lowercase()) {
                    "assistant", "model" -> {
                        val parts = buildJsonArray {
                            if (!msg.content.isNullOrBlank()) {
                                add(buildJsonObject { put("text", JsonPrimitive(msg.content)) })
                            }
                            msg.toolCalls.forEach { tc ->
                                val argsEl = runCatching {
                                    parserJson.parseToJsonElement(tc.argumentsJson) as? JsonObject
                                }.getOrNull() ?: buildJsonObject {}
                                add(buildJsonObject {
                                    put("functionCall", buildJsonObject {
                                        put("name", JsonPrimitive(tc.name))
                                        put("args", argsEl)
                                    })
                                })
                            }
                        }
                        if (parts.isNotEmpty()) {
                            add(buildJsonObject {
                                put("role", JsonPrimitive("model"))
                                put("parts", parts)
                            })
                        }
                    }
                    "tool" -> {
                        val respObj = runCatching {
                            parserJson.parseToJsonElement(msg.content.orEmpty()) as? JsonObject
                        }.getOrNull() ?: buildJsonObject {
                            put("result", JsonPrimitive(msg.content.orEmpty()))
                        }
                        add(buildJsonObject {
                            put("role", JsonPrimitive("function"))
                            put("parts", buildJsonArray {
                                add(buildJsonObject {
                                    put("functionResponse", buildJsonObject {
                                        put("name", JsonPrimitive(msg.name ?: "tool"))
                                        put("response", respObj)
                                    })
                                })
                            })
                        })
                    }
                    else -> {
                        if (!msg.content.isNullOrBlank()) {
                            add(buildJsonObject {
                                put("role", JsonPrimitive("user"))
                                put("parts", buildJsonArray {
                                    add(buildJsonObject { put("text", JsonPrimitive(msg.content)) })
                                })
                            })
                        }
                    }
                }
            }
        }

        val payload = buildJsonObject {
            if (systemInstruction.isNotBlank()) {
                put("systemInstruction", buildJsonObject {
                    put("parts", buildJsonArray {
                        add(buildJsonObject { put("text", JsonPrimitive(systemInstruction)) })
                    })
                })
            }
            put("contents", contents)
            if (tools.isNotEmpty()) {
                put("tools", buildJsonArray {
                    add(buildJsonObject {
                        put("functionDeclarations", buildJsonArray {
                            tools.forEach { t ->
                                add(buildJsonObject {
                                    put("name", JsonPrimitive(t.name))
                                    put("description", JsonPrimitive(t.description))
                                    put("parameters", t.parametersSchema)
                                })
                            }
                        })
                    })
                })
            }
            put("generationConfig", buildJsonObject {
                put("temperature", JsonPrimitive(temperature.coerceIn(0f, 1f)))
                put("maxOutputTokens", JsonPrimitive(maxTokens.coerceIn(50, 1200)))
            })
        }.toString()

        val url = "https://generativelanguage.googleapis.com/v1beta/models/$effectiveModel:generateContent?key=$apiKey"
        return when (
            val result = transport.execute(
                url = url,
                method = "POST",
                headers = mapOf(DiagnosticSanitizer.HEADER_TRACE_ID to traceId),
                body = payload,
                contentType = "JSON",
                maxAttempts = 1,
                timeoutSeconds = HttpTransport.DEFAULT_TIMEOUT_SECONDS
            )
        ) {
            is HttpTransport.Result.Success -> {
                val parsed = parseGeminiDetailedResponse(result.body)
                if (parsed.text.isNullOrBlank() && parsed.toolCalls.isEmpty()) {
                    RawTurnCallResult(
                        statusCode = result.code,
                        latencyMs = result.ms,
                        error = "استجابة Gemini فارغة",
                        failureCategory = EngineFailureCategory.INVALID_RESPONSE
                    )
                } else {
                    RawTurnCallResult(
                        text = parsed.text,
                        toolCalls = parsed.toolCalls,
                        statusCode = result.code,
                        latencyMs = result.ms
                    )
                }
            }
            is HttpTransport.Result.Conflict -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = "تعارض من خادم Gemini (HTTP 409)",
                failureCategory = EngineFailureCategory.SERVICE_ERROR
            )
            is HttpTransport.Result.Failure -> RawTurnCallResult(
                statusCode = result.code,
                latencyMs = result.ms,
                error = redactError(result.error),
                failureCategory = classifyFailure(result)
            )
        }
    }

    private fun buildOpenAiToolsJson(tools: List<OpenAiToolDefinition>): JsonArray {
        return buildJsonArray {
            tools.forEach { t ->
                add(buildJsonObject {
                    put("type", JsonPrimitive("function"))
                    put("function", buildJsonObject {
                        put("name", JsonPrimitive(t.name))
                        put("description", JsonPrimitive(t.description))
                        put("parameters", t.parametersSchema)
                    })
                })
            }
        }
    }

    private fun buildOpenAiMessagesJson(
        systemContent: String,
        messages: List<NativeChatMessage>
    ): JsonArray {
        return buildJsonArray {
            if (systemContent.isNotBlank()) {
                add(buildJsonObject {
                    put("role", JsonPrimitive("system"))
                    put("content", JsonPrimitive(systemContent))
                })
            }
            messages.forEach { msg ->
                val normalizedRole = msg.role.trim().lowercase()
                when (normalizedRole) {
                    "assistant" -> {
                        if (!msg.content.isNullOrBlank() || msg.toolCalls.isNotEmpty()) {
                            add(buildJsonObject {
                                put("role", JsonPrimitive("assistant"))
                                if (msg.content.isNullOrBlank()) {
                                    put("content", kotlinx.serialization.json.JsonNull)
                                } else {
                                    put("content", JsonPrimitive(msg.content))
                                }
                                if (msg.toolCalls.isNotEmpty()) {
                                    put("tool_calls", buildJsonArray {
                                        msg.toolCalls.forEach { tc ->
                                            add(buildJsonObject {
                                                put("id", JsonPrimitive(tc.id))
                                                put("type", JsonPrimitive("function"))
                                                put("function", buildJsonObject {
                                                    put("name", JsonPrimitive(tc.name))
                                                    put("arguments", JsonPrimitive(tc.argumentsJson))
                                                })
                                            })
                                        }
                                    })
                                }
                            })
                        }
                    }
                    "tool" -> {
                        add(buildJsonObject {
                            put("role", JsonPrimitive("tool"))
                            if (!msg.toolCallId.isNullOrBlank()) {
                                put("tool_call_id", JsonPrimitive(msg.toolCallId))
                            }
                            if (!msg.name.isNullOrBlank()) {
                                put("name", JsonPrimitive(msg.name))
                            }
                            put("content", JsonPrimitive(msg.content.orEmpty()))
                        })
                    }
                    else -> {
                        val content = msg.content.orEmpty()
                        if (content.isNotBlank()) {
                            add(buildJsonObject {
                                put("role", JsonPrimitive(if (normalizedRole == "system") "system" else "user"))
                                put("content", JsonPrimitive(content))
                            })
                        }
                    }
                }
            }
        }
    }

    private fun isUsableDecision(decision: AiStructuredDecision): Boolean =
        decision.reply.isNotBlank() ||
            decision.needsStoreData ||
            decision.needsWebhookData ||
            decision.toolRequests.isNotEmpty() ||
            decision.accountAction.isNotBlank() ||
            (decision.isStructuredJson &&
                UnunderstoodIntentPolicy.isExplicitUnknownDecision(
                    intent = decision.intent,
                    confidence = decision.confidence,
                    isStructuredJson = decision.isStructuredJson,
                    hasToolRequest = false,
                    reply = decision.reply
                ))

    private fun classifyFailure(failure: HttpTransport.Result.Failure): EngineFailureCategory {
        if (failure.code == 408 || failure.code == 504) return EngineFailureCategory.TIMEOUT
        var t: Throwable? = failure.cause
        while (t != null) {
            if (t is SocketTimeoutException || t is InterruptedIOException) {
                return EngineFailureCategory.TIMEOUT
            }
            t = t.cause
        }
        val err = failure.error.lowercase()
        if (err.contains("timeout") || err.contains("timed out") || err.contains("مهلة")) {
            return EngineFailureCategory.TIMEOUT
        }
        return EngineFailureCategory.SERVICE_ERROR
    }

    fun parseStructuredDecision(rawText: String): AiStructuredDecision? {
        val trimmed = rawText.trim()
        if (trimmed.isEmpty()) return null

        val candidateJson = extractJsonObjectText(trimmed)
        if (candidateJson != null) {
            val parsedObj = runCatching {
                parserJson.parseToJsonElement(candidateJson).jsonObject
            }.getOrNull()

            if (parsedObj != null && (
                    parsedObj.containsKey("reply") ||
                        parsedObj.containsKey("needs_store_data") ||
                        parsedObj.containsKey("needs_webhook_data") ||
                        parsedObj.containsKey("tool_requests") ||
                        parsedObj.containsKey("tools") ||
                        parsedObj.containsKey("account_action") ||
                        parsedObj.containsKey("intent")
                    )
            ) {
                val memObj = (parsedObj["memory_update"] as? JsonObject)
                val memProposal = memObj?.let { m ->
                    AiMemoryProposal(
                        summary = m["summary"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                        preferences = parseStringArray(m["preferences"]),
                        interests = parseStringArray(m["interests"]),
                        constraints = parseStringArray(m["constraints"]),
                        consentConfirmed = m["consent_confirmed"]?.jsonPrimitive?.booleanOrNull == true
                    )
                }?.takeIf {
                    it.summary.isNotBlank() ||
                        it.preferences.isNotEmpty() ||
                        it.interests.isNotEmpty() ||
                        it.constraints.isNotEmpty()
                }

                val parsedTools = parseToolRequests(parsedObj["tool_requests"] ?: parsedObj["tools"])

                return AiStructuredDecision(
                    reply = parsedObj["reply"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    intent = parsedObj["intent"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                        .ifBlank { "general" },
                    confidence = parsedObj["confidence"]?.jsonPrimitive?.doubleOrNull ?: 0.8,
                    needsStoreData = parsedObj["needs_store_data"]?.jsonPrimitive?.booleanOrNull == true,
                    storeQuery = parsedObj["store_query"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    storeIntent = parsedObj["store_intent"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                        .ifBlank { "general" },
                    needsWebhookData = parsedObj["needs_webhook_data"]?.jsonPrimitive?.booleanOrNull == true,
                    webhookQuery = parsedObj["webhook_query"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    webhookReason = parsedObj["webhook_reason"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    toolRequests = parsedTools,
                    needsHuman = parsedObj["needs_human"]?.jsonPrimitive?.booleanOrNull == true,
                    accountAction = parsedObj["account_action"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    accountActionConfirmed = parsedObj["account_action_confirmed"]?.jsonPrimitive?.booleanOrNull == true,
                    memoryUpdate = memProposal,
                    selectedProductId = parsedObj["selected_product_id"]?.jsonPrimitive?.longOrNull,
                    isStructuredJson = true
                )
            }
        }

        // Plain-text fallback when the model answers cleanly without JSON wrapper
        return AiStructuredDecision(
            reply = trimmed,
            intent = "general",
            confidence = 0.75,
            needsStoreData = false,
            isStructuredJson = false
        )
    }

    private fun parseToolRequests(element: kotlinx.serialization.json.JsonElement?): List<AiToolRequest> {
        val arr = element as? JsonArray ?: return emptyList()
        return arr.mapNotNull { entry ->
            val obj = entry as? JsonObject ?: return@mapNotNull null
            val toolName = obj["tool"]?.jsonPrimitive?.contentOrNull?.trim()?.lowercase().orEmpty()
            if (toolName.isBlank()) return@mapNotNull null
            AiToolRequest(
                tool = toolName,
                query = obj["query"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                intent = obj["intent"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty().ifBlank { "general" },
                reason = obj["reason"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            )
        }
    }

    private fun extractJsonObjectText(text: String): String? {
        var cleaned = text.trim()
        if (cleaned.startsWith("```")) {
            cleaned = cleaned.removePrefix("```json")
                .removePrefix("```JSON")
                .removePrefix("```")
                .removeSuffix("```")
                .trim()
        }
        val start = cleaned.indexOf('{')
        val end = cleaned.lastIndexOf('}')
        if (start >= 0 && end > start) {
            return cleaned.substring(start, end + 1)
        }
        return null
    }

    private fun parseStringArray(element: kotlinx.serialization.json.JsonElement?): List<String> {
        val arr = element as? JsonArray ?: return emptyList()
        return arr.mapNotNull { it.jsonPrimitive.contentOrNull?.trim()?.takeIf(String::isNotEmpty) }
    }

    private data class ParsedLlmMessage(
        val text: String? = null,
        val toolCalls: List<OpenAiToolCall> = emptyList()
    )

    private fun parseOpenAiResponse(body: String): String? = parseOpenAiDetailedResponse(body).text

    private fun parseOpenAiDetailedResponse(body: String): ParsedLlmMessage {
        return runCatching {
            val root = parserJson.parseToJsonElement(body).jsonObject
            val choices = root["choices"]?.jsonArray ?: return ParsedLlmMessage()
            val firstChoice = choices.firstOrNull()?.jsonObject ?: return ParsedLlmMessage()
            val message = firstChoice["message"]?.jsonObject ?: return ParsedLlmMessage()
            val contentText = message["content"]?.let { el ->
                (el as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() }
            }
            val parsedToolCalls = parseToolCallsArray(message["tool_calls"] as? JsonArray)
            ParsedLlmMessage(text = contentText, toolCalls = parsedToolCalls)
        }.getOrElse { ParsedLlmMessage() }
    }

    private fun parseOllamaResponse(body: String): String? = parseOllamaDetailedResponse(body).text

    private fun parseOllamaDetailedResponse(body: String): ParsedLlmMessage {
        return runCatching {
            val root = parserJson.parseToJsonElement(body).jsonObject
            val msgObj = root["message"]?.jsonObject
            val msgContent = msgObj?.get("content")?.let { el ->
                (el as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() }
            }
            val respContent = root["response"]?.let { el ->
                (el as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() }
            }
            val toolCalls = parseToolCallsArray(msgObj?.get("tool_calls") as? JsonArray)
            ParsedLlmMessage(text = msgContent ?: respContent, toolCalls = toolCalls)
        }.getOrElse { ParsedLlmMessage() }
    }

    private fun parseGeminiResponse(body: String): String? = parseGeminiDetailedResponse(body).text

    private fun parseGeminiDetailedResponse(body: String): ParsedLlmMessage {
        return runCatching {
            val root = parserJson.parseToJsonElement(body).jsonObject
            val candidates = root["candidates"]?.jsonArray ?: return ParsedLlmMessage()
            val firstCandidate = candidates.firstOrNull()?.jsonObject ?: return ParsedLlmMessage()
            val content = firstCandidate["content"]?.jsonObject ?: return ParsedLlmMessage()
            val parts = content["parts"]?.jsonArray ?: return ParsedLlmMessage()
            val texts = mutableListOf<String>()
            val toolCalls = mutableListOf<OpenAiToolCall>()
            parts.forEachIndexed { idx, partEl ->
                val partObj = partEl as? JsonObject ?: return@forEachIndexed
                (partObj["text"] as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() }?.let {
                    texts += it
                }
                val fnCall = partObj["functionCall"] as? JsonObject
                if (fnCall != null) {
                    val fnName = fnCall["name"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                    if (fnName.isNotEmpty()) {
                        val argsStr = (fnCall["args"] as? JsonObject)?.toString() ?: "{}"
                        toolCalls += OpenAiToolCall(
                            id = "gem_call_${idx + 1}_${System.nanoTime()}",
                            name = fnName,
                            argumentsJson = argsStr
                        )
                    }
                }
            }
            ParsedLlmMessage(
                text = texts.joinToString("\n").takeIf { it.isNotEmpty() },
                toolCalls = toolCalls
            )
        }.getOrElse { ParsedLlmMessage() }
    }

    private fun parseToolCallsArray(arr: JsonArray?): List<OpenAiToolCall> {
        if (arr == null || arr.isEmpty()) return emptyList()
        return arr.mapIndexedNotNull { idx, entry ->
            val obj = entry as? JsonObject ?: return@mapIndexedNotNull null
            val fnObj = (obj["function"] as? JsonObject) ?: obj
            val name = fnObj["name"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            if (name.isEmpty()) return@mapIndexedNotNull null
            val id = obj["id"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                .ifBlank { "call_${idx + 1}" }
            val argsEl = fnObj["arguments"]
            val argsJson = when (argsEl) {
                is JsonObject -> argsEl.toString()
                is JsonPrimitive -> argsEl.contentOrNull?.trim().orEmpty().ifBlank { "{}" }
                else -> "{}"
            }
            OpenAiToolCall(
                id = id,
                name = name,
                argumentsJson = argsJson
            )
        }
    }

    private fun resolveOpenAiEndpoint(rawBaseUrl: String, fallbackToDefaultOpenAi: Boolean): String {
        val cleaned = rawBaseUrl.trim()
        if (cleaned.isEmpty()) {
            return if (fallbackToDefaultOpenAi) OPENAI_URL else ""
        }
        return when (val validated = validateExternalUrl(cleaned, "/v1/chat/completions")) {
            is UrlValidationResult.Valid -> validated.resolvedUrl
            is UrlValidationResult.Invalid -> ""
        }
    }

    private fun redactError(error: String): String =
        SensitiveDataRedactor.scrub(error, vault)

    companion object {
        private const val OPENAI_URL = "https://api.openai.com/v1/chat/completions"

        fun validateExternalUrl(rawUrl: String, defaultPathSuffix: String): UrlValidationResult {
            val trimmed = rawUrl.trim().trimEnd('/')
            if (trimmed.isEmpty()) {
                return UrlValidationResult.Invalid("الرابط غير مهيأ")
            }
            val uri = runCatching { URI(trimmed) }.getOrNull()
                ?: return UrlValidationResult.Invalid("صيغة الرابط غير صالحة")
            val scheme = uri.scheme?.lowercase().orEmpty()
            val host = uri.host?.lowercase().orEmpty()
            if (scheme != "https") {
                return UrlValidationResult.Invalid("يتطلب التطبيق رابط HTTPS آمن (تم رفض HTTP غير المشفر)")
            }
            if (host.isBlank()) {
                return UrlValidationResult.Invalid("اسم النطاق في الرابط غير صالح")
            }
            if (isLoopbackHost(host)) {
                return UrlValidationResult.Invalid(
                    "عنوان localhost غير قابل للوصول من الهاتف؛ أدخل رابط HTTPS خارجي أو استخدم بوابة New API."
                )
            }
            val path = uri.path.orEmpty().trimEnd('/')
            val resolved = when {
                path.endsWith("/chat/completions") -> trimmed
                path.endsWith("/v1") -> "$trimmed/chat/completions"
                else -> "$trimmed$defaultPathSuffix"
            }
            return UrlValidationResult.Valid(resolved)
        }

        fun validateOllamaEndpoint(rawUrl: String): UrlValidationResult {
            val trimmed = rawUrl.trim().trimEnd('/')
            if (trimmed.isEmpty()) {
                return UrlValidationResult.Invalid("رابط Ollama غير مهيأ")
            }
            val uri = runCatching { URI(trimmed) }.getOrNull()
                ?: return UrlValidationResult.Invalid("صيغة رابط Ollama غير صالحة")
            val scheme = uri.scheme?.lowercase().orEmpty()
            val host = uri.host?.lowercase().orEmpty()
            if (scheme != "https") {
                return UrlValidationResult.Invalid("يجب أن يكون رابط Ollama عبر HTTPS (سياسة الشبكة تمنع HTTP)")
            }
            if (host.isBlank()) {
                return UrlValidationResult.Invalid("اسم النطاق في رابط Ollama غير صالح")
            }
            if (isLoopbackHost(host)) {
                return UrlValidationResult.Invalid(
                    "عنوان localhost/127.0.0.1 يشير للهاتف نفسه وليس للخادم؛ استخدم نفق HTTPS أو بوابة New API."
                )
            }
            val path = uri.path.orEmpty().trimEnd('/')
            val resolved = when {
                path.endsWith("/api/chat") ||
                    path.endsWith("/api/generate") ||
                    path.endsWith("/chat/completions") -> trimmed
                path.endsWith("/v1") -> "$trimmed/chat/completions"
                else -> "$trimmed/api/chat"
            }
            return UrlValidationResult.Valid(resolved)
        }

        private fun isLoopbackHost(host: String): Boolean {
            return host == "localhost" ||
                host == "127.0.0.1" ||
                host == "0.0.0.0" ||
                host == "::1" ||
                host == "10.0.2.2"
        }

        fun enforceToneAndLength(rawReply: String, settings: AiSettingsState): String {
            val normalized = rawReply
                .replace(Regex("\n{3,}"), "\n\n")
                .trim()
            if (normalized.isEmpty()) return ""

            // Preserve ephemeral magic login / verification URLs intact without mid-URL slicing
            val hasUrl = normalized.contains("https://", ignoreCase = true) ||
                normalized.contains("http://", ignoreCase = true)

            val lengthCeiling = when (settings.responseLength) {
                ResponseLength.VERY_SHORT -> minOf(settings.effectiveMaxReplyChars(), ResponseLength.VERY_SHORT.defaultMaxChars)
                ResponseLength.SHORT -> minOf(settings.effectiveMaxReplyChars(), maxOf(settings.effectiveMaxReplyChars(), ResponseLength.SHORT.defaultMaxChars))
                ResponseLength.MEDIUM, ResponseLength.DETAILED -> settings.effectiveMaxReplyChars()
            }

            var candidate = normalized
            if (settings.responseLength == ResponseLength.VERY_SHORT && !hasUrl) {
                val sentences = splitSentencesPreservingContent(candidate)
                if (sentences.size > ResponseLength.VERY_SHORT.maxSentencesHint) {
                    candidate = sentences.take(ResponseLength.VERY_SHORT.maxSentencesHint).joinToString(" ").trim()
                }
            }

            if (candidate.length <= lengthCeiling) {
                return candidate
            }

            if (hasUrl) {
                // Keep all verified URLs intact (including multi-product replies with up to 3 links)
                val urlMatches = Regex("""https?://\S+""").findAll(candidate).toList()
                val lastUrlEnd = urlMatches.lastOrNull()?.range?.last ?: -1
                if (lastUrlEnd >= lengthCeiling || (urlMatches.size >= 2 && candidate.length <= maxOf(lengthCeiling, 1200))) {
                    return candidate
                }
            }

            val sentences = splitSentencesPreservingContent(candidate)
            if (sentences.size > 1) {
                val acc = StringBuilder()
                for (sentence in sentences) {
                    val next = if (acc.isEmpty()) sentence else "${acc} $sentence"
                    if (next.length <= lengthCeiling) {
                        acc.clear()
                        acc.append(next)
                    } else {
                        break
                    }
                }
                if (acc.isNotEmpty()) {
                    return acc.toString().trim()
                }
            }

            val hardSlice = candidate.take((lengthCeiling - 1).coerceAtLeast(20))
            val lastSpace = hardSlice.lastIndexOf(' ')
            val cleanSlice = if (lastSpace > lengthCeiling / 2) hardSlice.substring(0, lastSpace) else hardSlice
            return "${cleanSlice.trimEnd('.', '،', ',', ' ')}…"
        }

        private fun splitSentencesPreservingContent(text: String): List<String> {
            val parts = text.split(Regex("""(?<=[.!?؟])\s+|\n+"""))
                .map { it.trim() }
                .filter { it.isNotEmpty() }
            return if (parts.isEmpty()) listOf(text) else parts
        }
    }
}
