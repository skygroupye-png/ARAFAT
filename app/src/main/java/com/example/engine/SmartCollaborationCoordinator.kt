package com.example.engine

import com.example.data.local.entity.ServerConfigEntity
import com.example.data.local.entity.WebhookMode
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.UnunderstoodFallbackMode
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.MemoryOutboxCoordinator
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class SmartCollaborationCoordinator(
    private val aiSettingsPrefs: AiSettingsPrefs,
    private val aiReplyEngine: AIReplyEngine,
    private val smartAdvisorClient: SmartAdvisorClient,
    private val smartAdvisorPrefs: SmartAdvisorPrefs,
    private val conversationMemoryManager: ConversationMemoryManager,
    private val memoryOutboxCoordinator: MemoryOutboxCoordinator?,
    private val secretVault: SecretVault,
    private val serverRepo: ServerConfigRepository? = null,
    private val webhookClient: WebhookClient? = null,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val diagnosticLogger: SafeDiagnosticLogger = SafeDiagnosticLogger(secretVault, clockMs)
) {
    @Inject
    constructor(
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        conversationMemoryManager: ConversationMemoryManager,
        memoryOutboxCoordinator: MemoryOutboxCoordinator,
        secretVault: SecretVault,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        diagnosticLogger: SafeDiagnosticLogger
    ) : this(
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = conversationMemoryManager,
        memoryOutboxCoordinator = memoryOutboxCoordinator,
        secretVault = secretVault,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        clockMs = { System.currentTimeMillis() },
        diagnosticLogger = diagnosticLogger
    )

    internal constructor(
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        conversationMemoryManager: ConversationMemoryManager,
        memoryOutboxCoordinator: MemoryOutboxCoordinator?,
        secretVault: SecretVault,
        clockMs: () -> Long
    ) : this(
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = conversationMemoryManager,
        memoryOutboxCoordinator = memoryOutboxCoordinator,
        secretVault = secretVault,
        serverRepo = null,
        webhookClient = null,
        clockMs = clockMs,
        diagnosticLogger = SafeDiagnosticLogger(secretVault, clockMs)
    )

    data class CollaborationInput(
        val packageName: String,
        val senderName: String,
        val rawTitle: String = senderName,
        val phone: String = "",
        val groupName: String? = null,
        val isGroup: Boolean = false,
        val messageText: String,
        val isSandbox: Boolean = false,
        val conversationKeyOverride: String? = null,
        val messageId: String = "",
        val keywordContextHint: String = ""
    )

    data class CollaborationOutcome(
        val replyText: String?,
        val conversationKey: String,
        val usedNewApi: Boolean = false,
        val usedPrimaryEngine: String = "",
        val activeEngine: String = "",
        val switchedToQwen: Boolean = false,
        val calledSmartAdvisor: Boolean = false,
        val calledWebhook: Boolean = false,
        val saIntent: String = "general",
        val saToolReason: String = "",
        val webhookToolReason: String = "",
        val webhookDataSnippet: String = "",
        val webhookStatusCode: Int? = null,
        val invokedTools: List<String> = emptyList(),
        val toolRoundsUsed: Int = 0,
        val verifiedStoreDataUsed: Boolean = false,
        val verifiedDataSnippet: String = "",
        val memoryLoaded: Boolean = false,
        val memoryUpdated: Boolean = false,
        val needsHuman: Boolean = false,
        val consentRequiredForMemory: Boolean = false,
        val safeFallbackUsed: Boolean = false,
        val redactedError: String? = null,
        val stageLatenciesMs: Map<String, Long> = emptyMap(),
        val currentTopic: String = "",
        val responseType: ResponseType = ResponseType.TEXT_MESSAGE,
        val productMessage: ProductMessage? = null,
        val products: List<ProductMessage> = emptyList(),
        val storeName: String = "",
        val fallbackTextReply: String = "",
        val processingClassification: MessageProcessingClassification? = null,
        val suppressedByUnknownIntent: Boolean = false,
        val engineFailureCategory: EngineFailureCategory = EngineFailureCategory.NONE,
        val traceId: String = "",
        val qualityReport: ReplyQualityReport? = null,
        val qualityGateRetried: Boolean = false,
        val qualityGateImproved: Boolean = false,
        val categoryId: Long? = null,
        val categoryName: String = "",
        val categoryUrl: String? = null,
        val parentCategoryName: String = "",
        val categoryPath: String = "",
        val clarificationNeeded: Boolean = false,
        val categoryCard: CategoryCardPayload? = null,
        val productNotFound: Boolean = false,
        val requestedProductName: String = "",
        val apiVersion: String = "",
        val structuredQuestion: SmartAdvisorClient.SaStructuredQuestion? = null,
        val cardTemplate: SmartAdvisorClient.SaCardTemplateConfig = SmartAdvisorClient.SaCardTemplateConfig()
    )

    private data class CollectedToolNote(
        val toolLabel: String,
        val trustLabel: String,
        val query: String,
        val reason: String,
        val content: String,
        val ok: Boolean
    )

    suspend fun collaborate(input: CollaborationInput): CollaborationOutcome {
        val traceId = DiagnosticTraceContext.newTraceId()
        val aiSettings = aiSettingsPrefs.current()
        val conversationKey = input.conversationKeyOverride?.takeIf { it.isNotBlank() }
            ?: ConversationKey.build(
                packageName = input.packageName,
                senderName = input.senderName,
                phone = input.phone,
                groupName = input.groupName,
                isGroup = input.isGroup
            )

        diagnosticLogger.logTrace(
            traceId = traceId,
            operationType = "smart_collaboration",
            stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
            outcome = DiagnosticOutcome.SUCCESS,
            category = DiagnosticCategory.STAGE_PIPELINE,
            description = "بدء معالجة رسالة جديدة في المحادثة",
            isVerboseStep = true
        )

        val latencies = linkedMapOf<String, Long>()
        val memoryStart = clockMs()
        val contextEntity = conversationMemoryManager.recordIncomingUserMessage(
            conversationKey = conversationKey,
            packageName = input.packageName,
            isGroup = input.isGroup,
            displayName = input.senderName,
            phone = input.phone,
            messageText = input.messageText,
            contextWindowPairs = aiSettings.contextWindowPairs,
            isSandbox = input.isSandbox
        )
        latencies["context"] = (clockMs() - memoryStart).coerceAtLeast(0L)

        val saAvailable = smartAdvisorPrefs.enabled &&
            aiSettings.saCollaborationEnabled &&
            smartAdvisorClient.assistantBaseUrl().isNotBlank()

        val serverConfig = serverRepo?.get()
        val webhookToolAvailable = aiSettings.webhookToolEnabled &&
            webhookClient != null &&
            serverConfig != null &&
            serverConfig.isEnabled &&
            serverConfig.effectiveWebhookMode() == WebhookMode.AI_TOOL &&
            serverConfig.url.isNotBlank()

        var memoryLoaded = false
        var serverMemoryText = ""
        var capabilities: SmartAdvisorClient.SaCapabilities? = null

        if (saAvailable) {
            val capStart = clockMs()
            capabilities = smartAdvisorClient.fetchCapabilities(traceId = traceId)
            latencies["sa_capabilities"] = (clockMs() - capStart).coerceAtLeast(0L)

            if (aiSettings.useConversationContext &&
                aiSettings.syncCustomerMemory &&
                capabilities.memoryEnabled &&
                !input.isGroup &&
                contextEntity.customerKey.isNotBlank() &&
                (!capabilities.consentRequired || contextEntity.consentGranted)
            ) {
                val memLoadStart = clockMs()
                val memRes = smartAdvisorClient.getCustomerMemory(
                    customerKey = contextEntity.customerKey,
                    phone = input.phone,
                    traceId = traceId
                )
                latencies["sa_memory_get"] = (clockMs() - memLoadStart).coerceAtLeast(0L)
                if (memRes.ok && memRes.memory != null) {
                    memoryLoaded = true
                    serverMemoryText = formatServerMemoryForPrompt(memRes.memory)
                    if (memRes.revision > contextEntity.lastMemoryRevision) {
                        conversationMemoryManager.updateMetadataAfterSync(
                            conversationKey = conversationKey,
                            revision = memRes.revision,
                            summary = memRes.memory.summary,
                            isSandbox = input.isSandbox
                        )
                    }
                    diagnosticLogger.logTrace(
                        traceId = traceId,
                        operationType = "smart_collaboration_memory",
                        stage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
                        outcome = DiagnosticOutcome.SUCCESS,
                        category = DiagnosticCategory.MEMORY_CONTEXT,
                        description = "تم استرجاع ذاكرة العميل من Smart Advisor",
                        isVerboseStep = true
                    )
                }
            }
        }

        val recentTurns = if (aiSettings.useConversationContext) {
            conversationMemoryManager.buildTurnsForAi(
                context = contextEntity,
                excludeLastUserMessage = true
            )
        } else {
            emptyList()
        }
        if (aiSettings.useConversationContext && recentTurns.isEmpty() && contextEntity.turnsJson != "[]" && contextEntity.turnsJson.length > 4) {
            diagnosticLogger.logTrace(
                traceId = traceId,
                operationType = "smart_collaboration_context",
                stage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
                outcome = DiagnosticOutcome.FAILURE,
                category = DiagnosticCategory.MEMORY_CONTEXT,
                errorCode = "context_lost",
                description = "تعذر تحميل أدوار السياق السابقة رغم وجود سجل محادثة",
                anomalies = listOf(DiagnosticAnomaly.CONTEXT_LOST)
            )
        }
        val activeSaContext = if (aiSettings.useConversationContext) {
            conversationMemoryManager.getActiveKnowledgeContext(conversationKey)
        } else {
            null
        }
        val baseContextBlock = if (aiSettings.useConversationContext) {
            conversationMemoryManager.buildContextSummaryBlock(contextEntity)
        } else {
            ""
        }
        val activeCategorySummaryLine = activeSaContext?.let { ctx ->
            val pathOrName = ctx.categoryPath.ifBlank { ctx.categoryName }
            when {
                ctx.clarificationNeeded && pathOrName.isBlank() -> "حالة المحادثة: بانتظار توضيح التصنيف من العميل"
                pathOrName.isNotBlank() -> buildString {
                    append("التصنيف النشط في المتجر: ").append(pathOrName)
                    if (ctx.categoryUrl != null) append(" (").append(ctx.categoryUrl).append(')')
                }
                else -> ""
            }
        }.orEmpty()
        val localContextBlock = listOf(baseContextBlock, activeCategorySummaryLine)
            .filter { it.isNotBlank() }
            .joinToString("\n")
        val pass1SystemPrompt = buildPass1SystemInstruction(
            aiSettings = aiSettings,
            senderName = input.rawTitle.ifBlank { input.senderName },
            isGroup = input.isGroup,
            localContextBlock = localContextBlock,
            serverMemoryBlock = serverMemoryText,
            saAvailable = saAvailable,
            capabilities = capabilities,
            webhookToolAvailable = webhookToolAvailable,
            webhookConfig = serverConfig,
            keywordContextHint = input.keywordContextHint
        )

        val availableOpenAiTools = buildAvailableOpenAiTools(
            saAvailable = saAvailable,
            capabilities = capabilities,
            webhookToolAvailable = webhookToolAvailable,
            webhookConfig = serverConfig,
            isGroup = input.isGroup
        )
        val nativeHistory = mutableListOf<AIReplyEngine.NativeChatMessage>().apply {
            recentTurns.forEach { turn ->
                val normRole = when (turn.role.trim().lowercase()) {
                    "assistant" -> "assistant"
                    "system" -> "system"
                    else -> "user"
                }
                if (turn.text.isNotBlank()) {
                    add(AIReplyEngine.NativeChatMessage(role = normRole, content = turn.text))
                }
            }
            add(AIReplyEngine.NativeChatMessage(role = "user", content = input.messageText))
        }

        val pass1Outcome = aiReplyEngine.runNativeToolTurn(
            settings = aiSettings,
            systemInstruction = pass1SystemPrompt,
            messages = nativeHistory,
            tools = availableOpenAiTools,
            traceId = traceId
        )
        latencies["ai_primary"] = pass1Outcome.primaryLatencyMs
        if (pass1Outcome.switchedToFallback && pass1Outcome.fallbackLatencyMs > 0L) {
            latencies["ai_fallback_qwen"] = pass1Outcome.fallbackLatencyMs
        }

        val usedNewApiFlag = aiSettings.provider == AIReplyEngine.Provider.NEW_API

        if (pass1Outcome.toolCalls.isEmpty() && pass1Outcome.decision == null) {
            val failureCat = if (pass1Outcome.failureCategory != EngineFailureCategory.NONE) {
                pass1Outcome.failureCategory
            } else {
                EngineFailureCategory.SERVICE_ERROR
            }
            val techStatus = failureCat.toProcessingStatus()
            val errorMsg = pass1Outcome.redactedError ?: "تعذر الاتصال بمحركات الذكاء الاصطناعي"
            aiSettingsPrefs.updateHealthStatus(
                primaryStatus = "فشل أو متعذر",
                fallbackStatus = if (pass1Outcome.switchedToFallback) "فشل الاحتياطي" else aiSettings.lastFallbackStatus,
                lastErrorRedacted = errorMsg
            )
            diagnosticLogger.log(
                tag = if (failureCat == EngineFailureCategory.TIMEOUT) {
                    DiagnosticEventTag.TIMEOUT
                } else {
                    DiagnosticEventTag.SERVICE_ERROR
                },
                conversationId = conversationKey,
                messageId = input.messageId,
                detectedStatus = techStatus.name,
                decision = "TECHNICAL_ERROR_NO_UNKNOWN_INTENT_CONTROL",
                errorSource = pass1Outcome.activeEngineLabel,
                detail = errorMsg
            )
            return CollaborationOutcome(
                replyText = null,
                conversationKey = conversationKey,
                usedNewApi = usedNewApiFlag,
                usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                activeEngine = pass1Outcome.activeEngineLabel,
                switchedToQwen = pass1Outcome.switchedToFallback,
                memoryLoaded = memoryLoaded,
                redactedError = pass1Outcome.redactedError,
                stageLatenciesMs = latencies,
                currentTopic = contextEntity.currentTopic,
                processingClassification = MessageProcessingClassification(
                    status = techStatus,
                    confidence = 0.0,
                    detectedIntent = "",
                    finalReply = null,
                    source = pass1Outcome.activeEngineLabel,
                    failureReason = errorMsg
                ),
                suppressedByUnknownIntent = false,
                engineFailureCategory = failureCat,
                traceId = traceId
            )
        }

        aiSettingsPrefs.updateHealthStatus(
            primaryStatus = if (!pass1Outcome.switchedToFallback) "متصل" else "متعطل (تم التحويل لـ Qwen)",
            fallbackStatus = if (pass1Outcome.switchedToFallback) "نشط (${aiSettings.effectiveOllamaModel()})" else aiSettings.lastFallbackStatus,
            lastErrorRedacted = pass1Outcome.redactedError ?: ""
        )

        val decision1 = pass1Outcome.decision ?: AIReplyEngine.AiStructuredDecision(
            reply = pass1Outcome.assistantText.orEmpty(),
            intent = "general",
            confidence = 0.9,
            isStructuredJson = false
        )

        val hasActiveContext = aiSettings.useConversationContext && (
            conversationMemoryManager.hasActiveContextualHistory(contextEntity, excludeLastUserMessage = true) ||
                activeSaContext != null
            )
        val ununderstoodStatus = if (pass1Outcome.toolCalls.isEmpty()) {
            detectUnunderstoodStatus(
                decision = decision1,
                userMessage = input.messageText,
                hasActiveContext = hasActiveContext
            )
        } else {
            null
        }
        if (ununderstoodStatus != null) {
            diagnosticLogger.log(
                tag = if (ununderstoodStatus == MessageProcessingStatus.LOW_CONFIDENCE) {
                    DiagnosticEventTag.LOW_CONFIDENCE
                } else {
                    DiagnosticEventTag.UNKNOWN_INTENT
                },
                conversationId = conversationKey,
                messageId = input.messageId,
                detectedStatus = ununderstoodStatus.name,
                decision = "EVALUATE_UNUNDERSTOOD_POLICY",
                errorSource = pass1Outcome.activeEngineLabel,
                detail = "intent=${decision1.intent} confidence=${decision1.confidence}"
            )
            val candidateMode = aiSettings.ununderstoodFallbackMode
            val suppressForLoop = !aiSettings.suppressReplyWhenUnunderstood &&
                conversationMemoryManager.shouldSuppressClarificationLoop(conversationKey, candidateMode)
            val (resolvedUnunderstoodReply, appliedMode) = UnunderstoodIntentPolicy.resolveUnunderstoodReply(
                aiSettings = aiSettings,
                status = ununderstoodStatus,
                suppressForLoop = suppressForLoop
            )
            val intentAnomalies = buildList {
                if (suppressForLoop) add(DiagnosticAnomaly.REPLY_LOOP_DETECTED)
                if (resolvedUnunderstoodReply.isNullOrBlank() && !aiSettings.suppressReplyWhenUnunderstood) {
                    add(DiagnosticAnomaly.EMPTY_REPLY)
                }
            }
            diagnosticLogger.logTrace(
                traceId = traceId,
                operationType = "intent_classification",
                stage = DiagnosticStage.STAGE_04_INTENT_ANALYZED,
                outcome = if (suppressForLoop) DiagnosticOutcome.FAILURE else DiagnosticOutcome.UNKNOWN,
                category = if (suppressForLoop) DiagnosticCategory.REPLY_ANOMALY else DiagnosticCategory.STAGE_PIPELINE,
                errorCode = if (suppressForLoop) "clarification_loop_suppressed" else ununderstoodStatus.name.lowercase(),
                description = "نية غير مؤكدة (${ununderstoodStatus.name})؛ القرار=${if (resolvedUnunderstoodReply.isNullOrBlank()) "كتم" else "توضيح"}",
                engineUsed = pass1Outcome.activeEngineLabel,
                fallbackTriggered = pass1Outcome.switchedToFallback,
                anomalies = intentAnomalies
            )
            if (resolvedUnunderstoodReply.isNullOrBlank()) {
                diagnosticLogger.log(
                    tag = DiagnosticEventTag.REPLY_SUPPRESSED,
                    conversationId = conversationKey,
                    messageId = input.messageId,
                    detectedStatus = ununderstoodStatus.name,
                    decision = if (suppressForLoop) "LOOP_PREVENTION_SUPPRESSED" else "SUPPRESS_SETTING_OR_NO_REPLY",
                    errorSource = pass1Outcome.activeEngineLabel
                )
                return CollaborationOutcome(
                    replyText = null,
                    conversationKey = conversationKey,
                    usedNewApi = usedNewApiFlag,
                    usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                    activeEngine = pass1Outcome.activeEngineLabel,
                    switchedToQwen = pass1Outcome.switchedToFallback,
                    saIntent = decision1.intent,
                    memoryLoaded = memoryLoaded,
                    needsHuman = false,
                    redactedError = pass1Outcome.redactedError,
                    stageLatenciesMs = latencies,
                    currentTopic = contextEntity.currentTopic,
                    processingClassification = MessageProcessingClassification(
                        status = ununderstoodStatus,
                        confidence = decision1.confidence,
                        detectedIntent = decision1.intent,
                        finalReply = null,
                        source = pass1Outcome.activeEngineLabel,
                        failureReason = if (suppressForLoop) "clarification_loop_prevented" else "",
                        suppressedBySetting = true,
                        fallbackModeApplied = appliedMode
                    ),
                    suppressedByUnknownIntent = true,
                    engineFailureCategory = EngineFailureCategory.NONE,
                    traceId = traceId
                )
            }

            if (appliedMode != null) {
                conversationMemoryManager.recordUnunderstoodFallbackSent(conversationKey, appliedMode)
            }
            diagnosticLogger.log(
                tag = DiagnosticEventTag.FALLBACK_USED,
                conversationId = conversationKey,
                messageId = input.messageId,
                detectedStatus = ununderstoodStatus.name,
                decision = appliedMode?.name ?: "UNUNDERSTOOD_FALLBACK",
                errorSource = pass1Outcome.activeEngineLabel
            )
            return CollaborationOutcome(
                replyText = resolvedUnunderstoodReply,
                conversationKey = conversationKey,
                usedNewApi = usedNewApiFlag,
                usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                activeEngine = pass1Outcome.activeEngineLabel,
                switchedToQwen = pass1Outcome.switchedToFallback,
                saIntent = decision1.intent,
                memoryLoaded = memoryLoaded,
                needsHuman = decision1.needsHuman,
                safeFallbackUsed = true,
                redactedError = pass1Outcome.redactedError,
                stageLatenciesMs = latencies,
                currentTopic = contextEntity.currentTopic,
                fallbackTextReply = resolvedUnunderstoodReply,
                processingClassification = MessageProcessingClassification(
                    status = ununderstoodStatus,
                    confidence = decision1.confidence,
                    detectedIntent = decision1.intent,
                    finalReply = resolvedUnunderstoodReply,
                    source = pass1Outcome.activeEngineLabel,
                    suppressedBySetting = false,
                    fallbackModeApplied = appliedMode
                ),
                suppressedByUnknownIntent = false,
                engineFailureCategory = EngineFailureCategory.NONE,
                traceId = traceId
            )
        }

        var currentDecision: AIReplyEngine.AiStructuredDecision = decision1
        var activeEngineLabel = pass1Outcome.activeEngineLabel
        var switchedToQwen = pass1Outcome.switchedToFallback
        var calledSmartAdvisor = false
        var calledWebhook = false
        var verifiedStoreDataUsed = false
        var verifiedDataSnippet = ""
        var saToolReason = ""
        var webhookToolReason = ""
        var webhookDataSnippet = ""
        var webhookStatusCode: Int? = null
        var saIntent = SmartAdvisorClient.normalizeKnowledgeIntent(
            decision1.storeIntent.ifBlank { decision1.intent }
        )
        var finalRedactedError = pass1Outcome.redactedError
        var deliveryContainsEphemeralLink = false
        var lastVerifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse? = null
        var lastFailedKnowledge: SmartAdvisorClient.SaKnowledgeResponse? = null

        val invokedTools = linkedSetOf<String>()
        val executedSignatures = mutableSetOf<String>()
        val collectedToolNotes = mutableListOf<CollectedToolNote>()
        val turnMemoKey = input.messageId.trim().takeIf { it.isNotEmpty() && !input.isSandbox }
        val memoForMessage = turnMemoKey?.let { getOrCreateTurnMemo(it) }
        var roundsUsed = 0

        // 0. OpenAI Native Tool Calling execution loop (tool_calls -> tool execution -> role: "tool" continuation)
        var pendingNativeToolCalls = pass1Outcome.toolCalls
        var pendingNativeAssistantText = pass1Outcome.assistantText
        while (pendingNativeToolCalls.isNotEmpty() && roundsUsed < MAX_TOOL_ROUNDS) {
            nativeHistory += AIReplyEngine.NativeChatMessage(
                role = "assistant",
                content = pendingNativeAssistantText,
                toolCalls = pendingNativeToolCalls
            )
            var nativeExecutedAny = false
            for (toolCall in pendingNativeToolCalls) {
                val toolArgs = parseToolArguments(toolCall.argumentsJson)
                val execOutcome = executeNativeToolCall(
                    toolCall = toolCall,
                    toolArgs = toolArgs,
                    input = input,
                    aiSettings = aiSettings,
                    contextEntity = contextEntity,
                    conversationKey = conversationKey,
                    saAvailable = saAvailable,
                    capabilities = capabilities,
                    webhookToolAvailable = webhookToolAvailable,
                    serverConfig = serverConfig,
                    memoForMessage = memoForMessage,
                    traceId = traceId,
                    latencies = latencies
                )
                if (execOutcome.needsHuman) {
                    currentDecision = currentDecision.copy(needsHuman = true)
                }
                if (execOutcome.groupBlockedReply != null) {
                    return CollaborationOutcome(
                        replyText = execOutcome.groupBlockedReply,
                        conversationKey = conversationKey,
                        usedNewApi = usedNewApiFlag,
                        usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                        activeEngine = activeEngineLabel,
                        switchedToQwen = switchedToQwen,
                        calledSmartAdvisor = calledSmartAdvisor,
                        calledWebhook = calledWebhook,
                        saIntent = "account_action_blocked_group",
                        invokedTools = invokedTools.toList(),
                        toolRoundsUsed = roundsUsed,
                        memoryLoaded = memoryLoaded,
                        needsHuman = false,
                        stageLatenciesMs = latencies,
                        currentTopic = contextEntity.currentTopic
                    )
                }
                execOutcome.toolLabel?.let { invokedTools += it }
                if (execOutcome.calledSa) calledSmartAdvisor = true
                if (execOutcome.calledWebhook) calledWebhook = true
                if (!execOutcome.saReason.isNullOrBlank()) saToolReason = execOutcome.saReason
                if (!execOutcome.whReason.isNullOrBlank()) webhookToolReason = execOutcome.whReason
                if (!execOutcome.resolvedIntent.isNullOrBlank()) saIntent = execOutcome.resolvedIntent
                if (execOutcome.webhookStatusCode != null) webhookStatusCode = execOutcome.webhookStatusCode
                if (!execOutcome.webhookSnippet.isNullOrBlank()) webhookDataSnippet = execOutcome.webhookSnippet
                if (!execOutcome.redactedError.isNullOrBlank()) finalRedactedError = execOutcome.redactedError
                if (execOutcome.ephemeralLink) deliveryContainsEphemeralLink = true
                execOutcome.verifiedKnowledge?.let { vk ->
                    val hasNewProducts = vk.toParsedPayload().products.isNotEmpty()
                    val prevHasProducts = lastVerifiedKnowledge?.toParsedPayload()?.products?.isNotEmpty() == true
                    if (lastVerifiedKnowledge == null || hasNewProducts || !prevHasProducts) {
                        lastVerifiedKnowledge = vk
                    }
                    verifiedStoreDataUsed = true
                    if (!execOutcome.snippet.isNullOrBlank()) {
                        verifiedDataSnippet = listOf(verifiedDataSnippet, execOutcome.snippet)
                            .filter { it.isNotBlank() }
                            .joinToString("\n")
                    }
                }
                execOutcome.failedKnowledge?.let { fk ->
                    lastFailedKnowledge = fk
                    if (verifiedDataSnippet.isBlank() && !execOutcome.snippet.isNullOrBlank()) {
                        verifiedDataSnippet = execOutcome.snippet
                    }
                }
                execOutcome.note?.let { collectedToolNotes += it }
                nativeExecutedAny = true

                nativeHistory += AIReplyEngine.NativeChatMessage(
                    role = "tool",
                    content = execOutcome.toolResultJson,
                    toolCallId = toolCall.id,
                    name = toolCall.name
                )
            }

            if (!nativeExecutedAny) break
            roundsUsed++

            val allowMoreNativeTools = roundsUsed < MAX_TOOL_ROUNDS
            val nextTurnStart = clockMs()
            val nextOutcome = aiReplyEngine.runNativeToolTurn(
                settings = aiSettings,
                systemInstruction = pass1SystemPrompt,
                messages = nativeHistory,
                tools = if (allowMoreNativeTools) availableOpenAiTools else emptyList(),
                traceId = traceId
            )
            latencies["ai_compose_final"] = (latencies["ai_compose_final"] ?: 0L) +
                (clockMs() - nextTurnStart).coerceAtLeast(0L)
            switchedToQwen = switchedToQwen || nextOutcome.switchedToFallback
            if (nextOutcome.activeEngineLabel.isNotBlank()) {
                activeEngineLabel = nextOutcome.activeEngineLabel
            }

            if (nextOutcome.toolCalls.isNotEmpty() && allowMoreNativeTools) {
                pendingNativeToolCalls = nextOutcome.toolCalls
                pendingNativeAssistantText = nextOutcome.assistantText
                continue
            }

            pendingNativeToolCalls = emptyList()
            val nextDecision = nextOutcome.decision
            if (nextDecision != null) {
                currentDecision = nextDecision.copy(
                    needsHuman = nextDecision.needsHuman || currentDecision.needsHuman,
                    memoryUpdate = nextDecision.memoryUpdate ?: currentDecision.memoryUpdate
                )
            } else if (!nextOutcome.assistantText.isNullOrBlank()) {
                currentDecision = currentDecision.copy(reply = nextOutcome.assistantText.trim())
            } else {
                val safeFallback = buildSafeToolFallbackReply(
                    lastVerifiedKnowledge = lastVerifiedKnowledge,
                    lastFailedKnowledge = lastFailedKnowledge,
                    webhookDataSnippet = webhookDataSnippet,
                    fallbackDraft = ""
                )
                if (safeFallback.isBlank()) {
                    val synFailureCat = if (nextOutcome.failureCategory != EngineFailureCategory.NONE) {
                        nextOutcome.failureCategory
                    } else {
                        EngineFailureCategory.SERVICE_ERROR
                    }
                    val synErr = nextOutcome.redactedError ?: finalRedactedError ?: "تعذر صياغة الرد النهائي"
                    return CollaborationOutcome(
                        replyText = null,
                        conversationKey = conversationKey,
                        usedNewApi = usedNewApiFlag,
                        usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                        activeEngine = activeEngineLabel,
                        switchedToQwen = switchedToQwen,
                        calledSmartAdvisor = calledSmartAdvisor,
                        calledWebhook = calledWebhook,
                        saIntent = saIntent,
                        saToolReason = saToolReason,
                        webhookToolReason = webhookToolReason,
                        webhookDataSnippet = SensitiveDataRedactor.scrub(webhookDataSnippet, secretVault),
                        webhookStatusCode = webhookStatusCode,
                        invokedTools = invokedTools.toList(),
                        toolRoundsUsed = roundsUsed,
                        verifiedStoreDataUsed = verifiedStoreDataUsed,
                        memoryLoaded = memoryLoaded,
                        redactedError = synErr,
                        stageLatenciesMs = latencies,
                        currentTopic = contextEntity.currentTopic,
                        processingClassification = MessageProcessingClassification(
                            status = synFailureCat.toProcessingStatus(),
                            confidence = currentDecision.confidence,
                            detectedIntent = currentDecision.intent,
                            finalReply = null,
                            source = activeEngineLabel,
                            failureReason = synErr
                        ),
                        engineFailureCategory = synFailureCat,
                        traceId = traceId
                    )
                }
                currentDecision = currentDecision.copy(reply = safeFallback)
            }
            break
        }

        // Bounded legacy multi-tool orchestration loop (backward compatible for JSON-mode models)
        while (roundsUsed < MAX_TOOL_ROUNDS) {
            var newToolExecuted = false

            // 1. Account action branch (DM-only + explicit confirmation + idempotency)
            if (currentDecision.accountAction.isNotBlank()) {
                val cleanAction = currentDecision.accountAction.trim().lowercase()
                val actionSig = "account:$cleanAction"
                if (actionSig !in executedSignatures) {
                    if (input.isGroup) {
                        val groupPrivateOnlyReply =
                            "لحماية خصوصية حسابك، لا يمكن تنفيذ طلبات التسجيل أو روابط الدخول داخل المجموعات. يرجى مراسلتي في محادثة خاصة."
                        return CollaborationOutcome(
                            replyText = groupPrivateOnlyReply,
                            conversationKey = conversationKey,
                            usedNewApi = usedNewApiFlag,
                            usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                            activeEngine = activeEngineLabel,
                            switchedToQwen = switchedToQwen,
                            calledSmartAdvisor = calledSmartAdvisor,
                            calledWebhook = calledWebhook,
                            saIntent = "account_action_blocked_group",
                            invokedTools = invokedTools.toList(),
                            toolRoundsUsed = roundsUsed,
                            memoryLoaded = memoryLoaded,
                            needsHuman = false,
                            stageLatenciesMs = latencies,
                            currentTopic = contextEntity.currentTopic
                        )
                    }

                    val confirmed = currentDecision.accountActionConfirmed ||
                        isExplicitAccountRequest(input.messageText, cleanAction)

                    if (!confirmed) {
                        executedSignatures += actionSig
                        currentDecision = currentDecision.copy(
                            reply = "لتأمين حسابك، هل تؤكد رغبتك في تنفيذ طلب الحساب الآن؟ يرجى الرد بـ «نعم أؤكد»."
                        )
                    } else if (saAvailable && isAccountActionAllowed(capabilities, cleanAction)) {
                        executedSignatures += actionSig
                        val cachedActionRes = memoForMessage?.accountActions?.get(cleanAction)
                        val actionRes = if (cachedActionRes != null) {
                            calledSmartAdvisor = true
                            invokedTools += TOOL_SMART_ADVISOR
                            saToolReason = "account_action:$cleanAction"
                            cachedActionRes
                        } else {
                            calledSmartAdvisor = true
                            invokedTools += TOOL_SMART_ADVISOR
                            saToolReason = "account_action:$cleanAction"
                            val actionStart = clockMs()
                            smartAdvisorClient.performAccountAction(
                                action = cleanAction,
                                customerKey = contextEntity.customerKey,
                                phone = input.phone,
                                name = input.senderName,
                                idempotencyKey = if (input.isSandbox) null else input.messageId.ifBlank { null },
                                traceId = traceId
                            ).also { res ->
                                latencies["sa_account_action"] = (clockMs() - actionStart).coerceAtLeast(0L)
                                if (res.ok) {
                                    memoForMessage?.accountActions?.put(cleanAction, res)
                                }
                            }
                        }

                        if (actionRes.ok) {
                            verifiedStoreDataUsed = true
                            deliveryContainsEphemeralLink =
                                actionRes.linkCreated && actionRes.ephemeralLoginUrl.isNotBlank()
                            val snippet = SensitiveDataRedactor.scrub(
                                actionRes.message.ifBlank { actionRes.status },
                                secretVault
                            )
                            verifiedDataSnippet = snippet

                            val hasAdditionalTools = requestsStoreKnowledge(currentDecision) ||
                                requestsWebhookTool(currentDecision)
                            if (!hasAdditionalTools) {
                                val composedReply = composeAccountActionReply(
                                    actionRes = actionRes,
                                    settings = aiSettings,
                                    recentTurns = recentTurns,
                                    userMessage = input.messageText
                                )
                                if (composedReply != null) {
                                    currentDecision = currentDecision.copy(reply = composedReply)
                                }
                                break
                            } else {
                                newToolExecuted = true
                                collectedToolNotes += CollectedToolNote(
                                    toolLabel = TOOL_SMART_ADVISOR,
                                    trustLabel = "إجراء حساب مؤكد من المتجر",
                                    query = cleanAction,
                                    reason = "account_action",
                                    content = if (deliveryContainsEphemeralLink) {
                                        "تم تجهيز رابط الدخول السريع للحساب: ${actionRes.ephemeralLoginUrl}"
                                    } else {
                                        snippet
                                    },
                                    ok = true
                                )
                            }
                        } else {
                            finalRedactedError = actionRes.error ?: finalRedactedError
                            collectedToolNotes += CollectedToolNote(
                                toolLabel = TOOL_SMART_ADVISOR,
                                trustLabel = "تعذر إجراء الحساب",
                                query = cleanAction,
                                reason = "account_action",
                                content = actionRes.error ?: "فشل تنفيذ إجراء الحساب",
                                ok = false
                            )
                            newToolExecuted = true
                        }
                    } else if (saAvailable && capabilities != null && capabilities.fetchedAtMs > 0L) {
                        executedSignatures += actionSig
                        collectedToolNotes += CollectedToolNote(
                            toolLabel = TOOL_SMART_ADVISOR,
                            trustLabel = "مهارة معطّلة في إعدادات الإضافة",
                            query = cleanAction,
                            reason = "account_action_disabled",
                            content = "إجراء الحساب ($cleanAction) غير مفعّل حالياً في إعدادات إضافة Smart Advisor على المتجر.",
                            ok = false
                        )
                        newToolExecuted = true
                    }
                }
            }

            // 2. Smart Advisor Knowledge Tool
            val requestedSaTool = currentDecision.toolRequests.firstOrNull {
                it.tool == "smart_advisor" || it.tool == "smartadvisor" || it.tool == "sa"
            }
            if (currentDecision.needsStoreData || requestedSaTool != null) {
                val rawSaQuery = (requestedSaTool?.query?.takeIf { it.isNotBlank() }
                    ?: currentDecision.storeQuery).trim()
                val resolvedIntent = SmartAdvisorClient.normalizeKnowledgeIntent(
                    requestedSaTool?.intent?.takeIf { it.isNotBlank() }
                        ?: currentDecision.storeIntent.ifBlank { currentDecision.intent }
                )
                val activeEntityHint = if (aiSettings.useConversationContext) {
                    conversationMemoryManager.resolveActiveEntityHint(contextEntity).trim()
                } else {
                    ""
                }
                val queryText = resolveContextualToolQuery(
                    modelQuery = rawSaQuery,
                    userMessage = input.messageText,
                    resolvedIntent = resolvedIntent,
                    activeEntityHint = activeEntityHint,
                    lastProductDiscussed = contextEntity.lastProductDiscussed
                )
                saIntent = resolvedIntent
                val normalizedQueryKey = normalizeToolKey(queryText)
                val saSig = "sa:$normalizedQueryKey:$resolvedIntent"

                if (saSig !in executedSignatures) {
                    executedSignatures += saSig
                    if (saAvailable && isKnowledgeSkillAllowed(capabilities, resolvedIntent)) {
                        calledSmartAdvisor = true
                        invokedTools += TOOL_SMART_ADVISOR
                        saToolReason = requestedSaTool?.reason?.ifBlank { queryText } ?: queryText
                        newToolExecuted = true

                        val cachedKnowledge = memoForMessage?.knowledge?.get(saSig)
                        val knowledge = if (cachedKnowledge != null) {
                            cachedKnowledge
                        } else {
                            val saStart = clockMs()
                            val shownIdsForConv = conversationMemoryManager.getShownProductIds(conversationKey)
                            val activeCtxForConv = conversationMemoryManager.getActiveKnowledgeContext(conversationKey)
                            smartAdvisorClient.queryKnowledge(
                                query = queryText,
                                intent = resolvedIntent,
                                customerKey = contextEntity.customerKey,
                                isGroup = input.isGroup,
                                excludeProductIds = shownIdsForConv,
                                traceId = traceId,
                                activeContext = activeCtxForConv
                            ).also { res ->
                                latencies["smart_advisor_knowledge"] =
                                    (latencies["smart_advisor_knowledge"] ?: 0L) +
                                        (clockMs() - saStart).coerceAtLeast(0L)
                                if (res.ok) {
                                    memoForMessage?.knowledge?.put(saSig, res)
                                    res.activeContext?.let { ctx ->
                                        conversationMemoryManager.recordActiveKnowledgeContext(conversationKey, ctx)
                                    }
                                }
                            }
                        }

                        if (knowledge.ok && knowledge.hasVerifiedData) {
                            lastVerifiedKnowledge = knowledge
                            verifiedStoreDataUsed = true
                            val capStoreName = capabilities?.storeName.orEmpty()
                            val effectiveKnowledge = if (knowledge.storeName.isBlank() && capStoreName.isNotBlank()) {
                                knowledge.copy(storeName = capStoreName)
                            } else {
                                knowledge
                            }
                            val parsedKnowledge = effectiveKnowledge.toParsedPayload()
                            val shownIds = parsedKnowledge.products.mapNotNull { it.productId }
                            if (shownIds.isNotEmpty()) {
                                conversationMemoryManager.recordShownProductIds(conversationKey, shownIds)
                            }
                            val snippet = buildVerifiedKnowledgeSnippet(effectiveKnowledge)
                            verifiedDataSnippet = listOf(verifiedDataSnippet, snippet)
                                .filter { it.isNotBlank() }
                                .joinToString("\n")
                            collectedToolNotes += CollectedToolNote(
                                toolLabel = TOOL_SMART_ADVISOR,
                                trustLabel = "بيانات متجر مؤكدة (WooCommerce)",
                                query = queryText,
                                reason = saToolReason,
                                content = snippet,
                                ok = true
                            )
                        } else {
                            lastFailedKnowledge = knowledge
                            verifiedStoreDataUsed = verifiedStoreDataUsed && false
                            val errMsg = knowledge.suggestedReply.takeIf { knowledge.ok && it.isNotBlank() }
                                ?: knowledge.error
                                ?: "لا توجد بيانات مؤكدة من المتجر"
                            if (verifiedDataSnippet.isBlank()) verifiedDataSnippet = errMsg
                            collectedToolNotes += CollectedToolNote(
                                toolLabel = TOOL_SMART_ADVISOR,
                                trustLabel = if (knowledge.ok) "عدم تطابق أو عدم توفر في المتجر" else "فشل/لا توجد بيانات مؤكدة",
                                query = queryText,
                                reason = saToolReason,
                                content = errMsg,
                                ok = false
                            )
                            currentDecision = currentDecision.copy(
                                needsHuman = !knowledge.ok || !knowledge.hasVerifiedData
                            )
                        }
                    } else {
                        saToolReason = "Smart Advisor معطّل أو غير مهيأ"
                        collectedToolNotes += CollectedToolNote(
                            toolLabel = TOOL_SMART_ADVISOR,
                            trustLabel = "أداة غير متاحة",
                            query = queryText,
                            reason = saToolReason,
                            content = "بيانات المتجر غير متوفرة حالياً عبر Smart Advisor",
                            ok = false
                        )
                        if (currentDecision.reply.isBlank()) {
                            currentDecision = currentDecision.copy(needsHuman = true)
                        }
                    }
                }
            }

            // 3. External Webhook AI Tool
            val requestedWebhookTool = currentDecision.toolRequests.firstOrNull {
                it.tool == "webhook" || it.tool == "server" || it.tool == "external_webhook"
            }
            if (currentDecision.needsWebhookData || requestedWebhookTool != null) {
                val rawWhQuery = (requestedWebhookTool?.query?.takeIf { it.isNotBlank() }
                    ?: currentDecision.webhookQuery).trim()
                val activeEntityHint = if (aiSettings.useConversationContext) {
                    conversationMemoryManager.resolveActiveEntityHint(contextEntity).trim()
                } else {
                    ""
                }
                val queryText = resolveContextualToolQuery(
                    modelQuery = rawWhQuery,
                    userMessage = input.messageText,
                    resolvedIntent = currentDecision.intent,
                    activeEntityHint = activeEntityHint,
                    lastProductDiscussed = contextEntity.lastProductDiscussed
                )
                val reasonText = (requestedWebhookTool?.reason?.takeIf { it.isNotBlank() }
                    ?: currentDecision.webhookReason.ifBlank { queryText }).trim()
                val whSig = "webhook:${normalizeToolKey(queryText)}"

                if (whSig !in executedSignatures) {
                    executedSignatures += whSig
                    if (webhookToolAvailable && serverConfig != null && webhookClient != null) {
                        calledWebhook = true
                        invokedTools += TOOL_WEBHOOK
                        webhookToolReason = reasonText
                        newToolExecuted = true

                        val cachedWh = memoForMessage?.webhooks?.get(whSig)
                        val whRes = if (cachedWh != null) {
                            cachedWh
                        } else {
                            val whStart = clockMs()
                            val msgForWebhook = IncomingMessage(
                                app = input.packageName,
                                sender = input.senderName,
                                senderName = input.senderName,
                                message = input.messageText,
                                phone = input.phone,
                                groupName = input.groupName.orEmpty(),
                                isGroup = input.isGroup,
                                notificationId = input.messageId.ifBlank { "ai-tool-${clockMs()}" },
                                timestamp = clockMs(),
                                aiQuery = queryText
                            )
                            webhookClient.invokeAsAiTool(
                                config = serverConfig,
                                msg = msgForWebhook,
                                aiQuery = queryText,
                                idempotencyKey = if (input.isSandbox) null else input.messageId.ifBlank { null },
                                reason = reasonText,
                                traceId = traceId
                            ).also { res ->
                                latencies["webhook_tool"] =
                                    (latencies["webhook_tool"] ?: 0L) +
                                        (clockMs() - whStart).coerceAtLeast(0L)
                                if (res.ok) {
                                    memoForMessage?.webhooks?.put(whSig, res)
                                }
                            }
                        }

                        webhookStatusCode = whRes.statusCode
                        val candidateSnippet = whRes.extractedText.ifBlank { whRes.rawExcerpt }
                        if (candidateSnippet.isNotBlank()) {
                            webhookDataSnippet = candidateSnippet
                        }

                        if (whRes.ok) {
                            collectedToolNotes += CollectedToolNote(
                                toolLabel = TOOL_WEBHOOK,
                                trustLabel = "مصدر خارجي غير متحقق منه (External Webhook)",
                                query = queryText,
                                reason = reasonText,
                                content = candidateSnippet,
                                ok = true
                            )
                        } else {
                            finalRedactedError = whRes.redactedError ?: finalRedactedError
                            collectedToolNotes += CollectedToolNote(
                                toolLabel = TOOL_WEBHOOK,
                                trustLabel = "تعذر الاستعلام من Webhook الخارجي",
                                query = queryText,
                                reason = reasonText,
                                content = whRes.redactedError ?: "فشل الاتصال بالخادم الخارجي",
                                ok = false
                            )
                        }
                    } else {
                        webhookToolReason = "Webhook غير مفعّل في وضع أداة AI"
                        collectedToolNotes += CollectedToolNote(
                            toolLabel = TOOL_WEBHOOK,
                            trustLabel = "أداة غير متاحة",
                            query = queryText,
                            reason = webhookToolReason,
                            content = "خادم Webhook غير مفعّل في وضع أداة AI حالياً",
                            ok = false
                        )
                    }
                }
            }

            if (!newToolExecuted) break

            roundsUsed++
            val allowMoreTools = roundsUsed < MAX_TOOL_ROUNDS
            val synthesisPrompt = buildToolSynthesisSystemInstruction(
                aiSettings = aiSettings,
                senderName = input.rawTitle.ifBlank { input.senderName },
                localContextBlock = localContextBlock,
                toolNotes = collectedToolNotes,
                allowMoreTools = allowMoreTools,
                saAvailable = saAvailable,
                webhookToolAvailable = webhookToolAvailable,
                webhookConfig = serverConfig
            )

            val synthesisOutcome = aiReplyEngine.runCollaborationTurn(
                settings = aiSettings,
                userMessage = input.messageText,
                systemInstruction = synthesisPrompt,
                recentTurns = recentTurns,
                traceId = traceId
            )
            latencies["ai_compose_final"] =
                (latencies["ai_compose_final"] ?: 0L) +
                    synthesisOutcome.primaryLatencyMs +
                    synthesisOutcome.fallbackLatencyMs
            switchedToQwen = switchedToQwen || synthesisOutcome.switchedToFallback
            if (synthesisOutcome.activeEngineLabel.isNotBlank()) {
                activeEngineLabel = synthesisOutcome.activeEngineLabel
            }

            val nextDecision = synthesisOutcome.decision
            if (nextDecision != null) {
                currentDecision = nextDecision.copy(
                    needsHuman = nextDecision.needsHuman || currentDecision.needsHuman,
                    memoryUpdate = nextDecision.memoryUpdate ?: currentDecision.memoryUpdate
                )
                // If AI synthesized a reply and requested no additional uncalled tools, we are done
                val hasMoreToolsRequested = allowMoreTools && (
                    requestsStoreKnowledge(currentDecision) || requestsWebhookTool(currentDecision)
                    )
                if (!hasMoreToolsRequested && currentDecision.reply.isNotBlank()) {
                    break
                }
                if (!allowMoreTools && currentDecision.reply.isBlank()) {
                    // Force safe text without fabricating if model omitted reply on final round
                    currentDecision = currentDecision.copy(
                        reply = buildSafeToolFallbackReply(
                            lastVerifiedKnowledge = lastVerifiedKnowledge,
                            lastFailedKnowledge = lastFailedKnowledge,
                            webhookDataSnippet = webhookDataSnippet,
                            fallbackDraft = ""
                        )
                    )
                    break
                }
            } else {
                // Synthesis call failed -> safe deterministic fallback only (never leak unverified Pass 1 guesses!)
                if (lastVerifiedKnowledge != null) {
                    val verifiedFallback = lastVerifiedKnowledge.summary.takeIf { it.isNotBlank() }
                        ?: lastVerifiedKnowledge.facts.joinToString("\n").takeIf { it.isNotBlank() }
                    if (!verifiedFallback.isNullOrBlank()) {
                        currentDecision = currentDecision.copy(reply = verifiedFallback)
                        break
                    }
                }
                if (lastFailedKnowledge != null) {
                    currentDecision = currentDecision.copy(
                        reply = buildNoVerifiedDataReply(lastFailedKnowledge, ""),
                        needsHuman = true
                    )
                    break
                }
                if (calledSmartAdvisor && !verifiedStoreDataUsed) {
                    val synFailureCat = if (synthesisOutcome.failureCategory != EngineFailureCategory.NONE) {
                        synthesisOutcome.failureCategory
                    } else {
                        EngineFailureCategory.SERVICE_ERROR
                    }
                    val synErr = synthesisOutcome.redactedError ?: "تعذر صياغة الرد النهائي"
                    diagnosticLogger.log(
                        tag = if (synFailureCat == EngineFailureCategory.TIMEOUT) DiagnosticEventTag.TIMEOUT else DiagnosticEventTag.SERVICE_ERROR,
                        conversationId = conversationKey,
                        messageId = input.messageId,
                        detectedStatus = synFailureCat.toProcessingStatus().name,
                        decision = "PASS2_SYNTHESIS_FAILED",
                        errorSource = activeEngineLabel,
                        detail = synErr
                    )
                    return CollaborationOutcome(
                        replyText = null,
                        conversationKey = conversationKey,
                        usedNewApi = usedNewApiFlag,
                        usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                        activeEngine = activeEngineLabel,
                        switchedToQwen = switchedToQwen,
                        calledSmartAdvisor = calledSmartAdvisor,
                        calledWebhook = calledWebhook,
                        saIntent = saIntent,
                        saToolReason = saToolReason,
                        webhookToolReason = webhookToolReason,
                        webhookDataSnippet = SensitiveDataRedactor.scrub(webhookDataSnippet, secretVault),
                        webhookStatusCode = webhookStatusCode,
                        invokedTools = invokedTools.toList(),
                        toolRoundsUsed = roundsUsed,
                        verifiedStoreDataUsed = false,
                        memoryLoaded = memoryLoaded,
                        redactedError = synErr,
                        stageLatenciesMs = latencies,
                        currentTopic = contextEntity.currentTopic,
                        processingClassification = MessageProcessingClassification(
                            status = synFailureCat.toProcessingStatus(),
                            confidence = currentDecision.confidence,
                            detectedIntent = currentDecision.intent,
                            finalReply = null,
                            source = activeEngineLabel,
                            failureReason = synErr
                        ),
                        engineFailureCategory = synFailureCat,
                        traceId = traceId
                    )
                }
                val safeFallback = buildSafeToolFallbackReply(
                    lastVerifiedKnowledge = lastVerifiedKnowledge,
                    lastFailedKnowledge = lastFailedKnowledge,
                    webhookDataSnippet = webhookDataSnippet,
                    fallbackDraft = ""
                )
                if (safeFallback.isBlank()) {
                    val synFailureCat = if (synthesisOutcome.failureCategory != EngineFailureCategory.NONE) {
                        synthesisOutcome.failureCategory
                    } else {
                        EngineFailureCategory.SERVICE_ERROR
                    }
                    val synErr = synthesisOutcome.redactedError ?: finalRedactedError ?: "تعذر صياغة الرد النهائي"
                    diagnosticLogger.log(
                        tag = if (synFailureCat == EngineFailureCategory.TIMEOUT) DiagnosticEventTag.TIMEOUT else DiagnosticEventTag.SERVICE_ERROR,
                        conversationId = conversationKey,
                        messageId = input.messageId,
                        detectedStatus = synFailureCat.toProcessingStatus().name,
                        decision = "PASS2_SYNTHESIS_FAILED",
                        errorSource = activeEngineLabel,
                        detail = synErr
                    )
                    return CollaborationOutcome(
                        replyText = null,
                        conversationKey = conversationKey,
                        usedNewApi = usedNewApiFlag,
                        usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
                        activeEngine = activeEngineLabel,
                        switchedToQwen = switchedToQwen,
                        calledSmartAdvisor = calledSmartAdvisor,
                        calledWebhook = calledWebhook,
                        saIntent = saIntent,
                        saToolReason = saToolReason,
                        webhookToolReason = webhookToolReason,
                        webhookDataSnippet = SensitiveDataRedactor.scrub(webhookDataSnippet, secretVault),
                        webhookStatusCode = webhookStatusCode,
                        invokedTools = invokedTools.toList(),
                        toolRoundsUsed = roundsUsed,
                        verifiedStoreDataUsed = verifiedStoreDataUsed,
                        memoryLoaded = memoryLoaded,
                        redactedError = synthesisOutcome.redactedError ?: finalRedactedError,
                        stageLatenciesMs = latencies,
                        currentTopic = contextEntity.currentTopic,
                        processingClassification = MessageProcessingClassification(
                            status = synFailureCat.toProcessingStatus(),
                            confidence = currentDecision.confidence,
                            detectedIntent = currentDecision.intent,
                            finalReply = null,
                            source = activeEngineLabel,
                            failureReason = synErr
                        ),
                        engineFailureCategory = synFailureCat,
                        traceId = traceId
                    )
                }
                currentDecision = currentDecision.copy(reply = safeFallback)
                break
            }
        }

        // Guard against SA returning 403 / has_verified_data=false even if synthesis repeated a guessed price or invented URL
        if (lastFailedKnowledge != null && !verifiedStoreDataUsed) {
            val sanitizedSafe = buildNoVerifiedDataReply(lastFailedKnowledge, currentDecision.reply)
            if (currentDecision.reply.isBlank() ||
                containsSpeculativePriceOrStock(currentDecision.reply) ||
                ReplyQualityGuard.collectUngroundedUrls(currentDecision.reply, emptySet(), rejectAnyWhenEmpty = true).isNotEmpty()
            ) {
                currentDecision = currentDecision.copy(
                    reply = sanitizedSafe,
                    needsHuman = !lastFailedKnowledge.ok || !lastFailedKnowledge.hasVerifiedData
                )
            }
        } else if (requestsStoreKnowledge(currentDecision) && !saAvailable && currentDecision.reply.isBlank()) {
            currentDecision = currentDecision.copy(
                reply = "لا تتوفر لديّ بيانات المتجر المؤكدة حالياً، يمكنك تأكيد سؤالك وسيتابع معك فريق خدمة العملاء.",
                needsHuman = true
            )
        } else if (currentDecision.reply.isBlank()) {
            val safe = buildSafeToolFallbackReply(
                lastVerifiedKnowledge = lastVerifiedKnowledge,
                lastFailedKnowledge = lastFailedKnowledge,
                webhookDataSnippet = webhookDataSnippet,
                fallbackDraft = ""
            )
            if (safe.isNotBlank()) {
                currentDecision = currentDecision.copy(reply = safe)
            }
        }

        // Durable Memory Update via Encrypted Outbox (consent-gated, DM-only, never in sandbox)
        var memoryUpdated = false
        var consentRequiredFlag = false
        val memProposal = currentDecision.memoryUpdate
        if (!input.isSandbox &&
            !input.isGroup &&
            aiSettings.syncCustomerMemory &&
            saAvailable &&
            memProposal != null &&
            memoryOutboxCoordinator != null
        ) {
            val effectiveConsent = if (aiSettings.requireCustomerConsent || (capabilities?.consentRequired != false)) {
                contextEntity.consentGranted
            } else {
                true
            }
            if (!effectiveConsent) {
                consentRequiredFlag = true
            } else if (capabilities?.memoryEnabled == true) {
                val enq = memoryOutboxCoordinator.enqueueDurableMemoryUpdate(
                    conversationKey = conversationKey,
                    customerKey = contextEntity.customerKey,
                    phone = input.phone,
                    summary = memProposal.summary,
                    preferences = memProposal.preferences,
                    interests = memProposal.interests,
                    constraints = memProposal.constraints,
                    consentGranted = true,
                    scheduleWorker = true
                )
                memoryUpdated = enq.enqueued
            }
        }

        val cleanedReply = currentDecision.reply
            .trim()
            .takeIf { it.isNotBlank() }
            ?.let { raw ->
                val scrubbed = if (!input.isSandbox && deliveryContainsEphemeralLink) {
                    secretVault.redact(raw)
                } else {
                    SensitiveDataRedactor.scrub(raw, secretVault)
                }
                val redacted = secretVault.redact(scrubbed)
                AIReplyEngine.enforceToneAndLength(redacted, aiSettings)
            }

        val effectiveVerified = lastVerifiedKnowledge?.let { lk ->
            val capStoreName = capabilities?.storeName.orEmpty()
            if (lk.storeName.isBlank() && capStoreName.isNotBlank()) {
                lk.copy(storeName = capStoreName)
            } else {
                lk
            }
        }
        val effectiveCardTemplate = if (effectiveVerified?.hasExplicitCardTemplate == true) {
            effectiveVerified.cardTemplate
        } else {
            capabilities?.cardTemplate ?: SmartAdvisorClient.SaCardTemplateConfig()
        }
        val parsedKnowledge = effectiveVerified?.toParsedPayload(
            selectedProductId = currentDecision.selectedProductId ?: effectiveVerified.selectedProductId,
            cardTemplateOverride = effectiveCardTemplate
        )
        val resolvedResponseType = parsedKnowledge?.responseType ?: ResponseType.TEXT_MESSAGE
        val resolvedProductMessage = if (resolvedResponseType == ResponseType.PRODUCT_IMAGE) {
            parsedKnowledge?.selectedProduct
        } else {
            null
        }
        val rawResolvedReplyText = if (resolvedResponseType == ResponseType.PRODUCT_IMAGE && resolvedProductMessage != null) {
            cleanedReply?.takeIf { it.isNotBlank() }
                ?: secretVault.redact(resolvedProductMessage.buildCaption()).takeIf { it.isNotBlank() }
        } else {
            cleanedReply
        }

        val composedAnomalies = detectComposedReplyAnomalies(
            userMessage = input.messageText,
            replyText = rawResolvedReplyText,
            saIntent = saIntent,
            verifiedKnowledge = effectiveVerified,
            recentTurns = recentTurns
        )

        val auditVerifiedKnowledge = effectiveVerified ?: lastFailedKnowledge
        val polishResult = rawResolvedReplyText?.let { raw ->
            val detailed = ReplyQualityGuard.polishAndGroundReplyDetailed(
                candidateReply = raw,
                saIntent = saIntent,
                verifiedStoreDataUsed = verifiedStoreDataUsed,
                verifiedKnowledge = auditVerifiedKnowledge,
                parsedPayload = parsedKnowledge,
                webhookDataSnippet = webhookDataSnippet,
                anomalies = composedAnomalies,
                containsEphemeralLink = deliveryContainsEphemeralLink,
                userMessage = input.messageText
            )
            detailed.copy(
                text = AIReplyEngine.enforceToneAndLength(detailed.text, aiSettings)
            )
        }
        val resolvedReplyText = polishResult?.text?.takeIf { it.isNotBlank() }

        val initialQualityReport = resolvedReplyText?.let { finalText ->
            val previousAssistantReplies = recentTurns
                .filter { it.role.equals("assistant", ignoreCase = true) }
                .map { it.text.trim() }
                .filter { it.isNotBlank() }
            ReplyQualityAuditor.audit(
                replyText = finalText,
                saIntent = saIntent,
                verifiedStoreDataUsed = verifiedStoreDataUsed,
                verifiedKnowledge = auditVerifiedKnowledge,
                parsedPayload = parsedKnowledge,
                webhookDataSnippet = webhookDataSnippet,
                recentAssistantReplies = previousAssistantReplies,
                anomalies = composedAnomalies,
                autoRepairsApplied = polishResult.appliedRepairs,
                containsEphemeralLink = deliveryContainsEphemeralLink,
                expectedVerifiedDataMissing = lastFailedKnowledge != null && !verifiedStoreDataUsed,
                hasMediaAttachment = resolvedProductMessage != null ||
                    (parsedKnowledge?.products?.any { it.canSendAsImage() } == true)
            )
        }

        val gateOutcome = ReplyQualityGateHelper.evaluateAndRefineIfNeeded(
            initialReplyText = resolvedReplyText,
            initialReport = initialQualityReport,
            aiSettings = aiSettings,
            userMessage = input.messageText,
            saIntent = saIntent,
            verifiedStoreDataUsed = verifiedStoreDataUsed,
            verifiedKnowledge = auditVerifiedKnowledge,
            parsedPayload = parsedKnowledge,
            webhookDataSnippet = webhookDataSnippet,
            verifiedDataSnippet = verifiedDataSnippet,
            recentTurns = recentTurns,
            initialAnomalies = composedAnomalies,
            containsEphemeralLink = deliveryContainsEphemeralLink,
            expectedVerifiedDataMissing = lastFailedKnowledge != null && !verifiedStoreDataUsed,
            hasMediaAttachment = resolvedProductMessage != null ||
                (parsedKnowledge?.products?.any { it.canSendAsImage() } == true),
            secretVault = secretVault,
            traceId = traceId,
            aiRefiner = { refinePrompt ->
                val refineStart = clockMs()
                aiReplyEngine.runCollaborationTurn(
                    settings = aiSettings,
                    userMessage = input.messageText,
                    systemInstruction = refinePrompt,
                    recentTurns = recentTurns,
                    traceId = traceId
                ).also { refineRes ->
                    latencies["ai_quality_gate_refine"] =
                        (latencies["ai_quality_gate_refine"] ?: 0L) + (clockMs() - refineStart).coerceAtLeast(0L)
                    switchedToQwen = switchedToQwen || refineRes.switchedToFallback
                    if (refineRes.activeEngineLabel.isNotBlank()) {
                        activeEngineLabel = refineRes.activeEngineLabel
                    }
                }
            }
        )
        val finalResolvedReplyText = gateOutcome.replyText
            ?.takeIf { it.isNotBlank() }
            ?.let { AiReplyTemplateFormatter.applyTemplates(it, aiSettings) }
        val qualityReport = gateOutcome.qualityReport

        val fallbackReply = when {
            resolvedProductMessage != null -> {
                finalResolvedReplyText?.takeIf { it.isNotBlank() } ?: AiReplyTemplateFormatter.applyTemplates(
                    resolvedProductMessage.buildTextFallbackReply(),
                    aiSettings
                )
            }
            else -> finalResolvedReplyText ?: cleanedReply.orEmpty()
        }

        if (!finalResolvedReplyText.isNullOrBlank()) {
            conversationMemoryManager.resetClarificationState(conversationKey)
        }

        diagnosticLogger.logTrace(
            traceId = traceId,
            operationType = "reply_composed",
            stage = DiagnosticStage.STAGE_10_REPLY_COMPOSED,
            outcome = when {
                finalResolvedReplyText.isNullOrBlank() -> DiagnosticOutcome.FAILURE
                composedAnomalies.isNotEmpty() -> DiagnosticOutcome.UNKNOWN
                else -> DiagnosticOutcome.SUCCESS
            },
            category = if (composedAnomalies.isNotEmpty()) DiagnosticCategory.REPLY_ANOMALY else DiagnosticCategory.STAGE_PIPELINE,
            errorCode = composedAnomalies.firstOrNull()?.name?.lowercase().orEmpty(),
            description = when {
                finalResolvedReplyText.isNullOrBlank() -> "تمت صياغة رد فارغ بعد استدعاء المحرك والأدوات"
                gateOutcome.improved -> "تمت صياغة الرد وتحسينه تلقائياً عبر بوابة الجودة (${initialQualityReport?.score ?: 0}% ← ${qualityReport?.score ?: 0}%)"
                composedAnomalies.isNotEmpty() -> "تم رصد شذوذ محتمل في الرد النهائي: ${composedAnomalies.joinToString { it.labelAr }}"
                else -> "تمت صياغة الرد النهائي بنجاح"
            },
            engineUsed = activeEngineLabel,
            fallbackTriggered = switchedToQwen,
            anomalies = composedAnomalies,
            isVerboseStep = composedAnomalies.isEmpty() && !finalResolvedReplyText.isNullOrBlank()
        )

        return CollaborationOutcome(
            replyText = finalResolvedReplyText,
            conversationKey = conversationKey,
            usedNewApi = usedNewApiFlag,
            usedPrimaryEngine = pass1Outcome.primaryEngineLabel,
            activeEngine = activeEngineLabel,
            switchedToQwen = switchedToQwen,
            calledSmartAdvisor = calledSmartAdvisor,
            calledWebhook = calledWebhook,
            saIntent = saIntent,
            saToolReason = saToolReason,
            webhookToolReason = webhookToolReason,
            webhookDataSnippet = SensitiveDataRedactor.scrub(webhookDataSnippet, secretVault),
            webhookStatusCode = webhookStatusCode,
            invokedTools = invokedTools.toList(),
            toolRoundsUsed = roundsUsed,
            verifiedStoreDataUsed = verifiedStoreDataUsed,
            verifiedDataSnippet = SensitiveDataRedactor.scrub(verifiedDataSnippet, secretVault),
            memoryLoaded = memoryLoaded,
            memoryUpdated = memoryUpdated,
            needsHuman = currentDecision.needsHuman,
            consentRequiredForMemory = consentRequiredFlag,
            redactedError = finalRedactedError,
            stageLatenciesMs = latencies,
            currentTopic = contextEntity.currentTopic,
            responseType = resolvedResponseType,
            productMessage = resolvedProductMessage,
            products = parsedKnowledge?.products.orEmpty().take(effectiveCardTemplate.maxProducts.coerceIn(1, 5)),
            storeName = parsedKnowledge?.storeName.orEmpty(),
            fallbackTextReply = fallbackReply,
            processingClassification = MessageProcessingClassification(
                status = MessageProcessingStatus.UNDERSTOOD,
                confidence = currentDecision.confidence,
                detectedIntent = currentDecision.intent,
                finalReply = finalResolvedReplyText,
                source = activeEngineLabel
            ),
            traceId = traceId,
            qualityReport = qualityReport,
            qualityGateRetried = gateOutcome.retried,
            qualityGateImproved = gateOutcome.improved,
            categoryId = effectiveVerified?.categoryId ?: parsedKnowledge?.categoryId,
            categoryName = (effectiveVerified?.categoryName?.ifBlank { parsedKnowledge?.categoryName.orEmpty() }).orEmpty(),
            categoryUrl = effectiveVerified?.categoryUrl ?: parsedKnowledge?.categoryUrl,
            parentCategoryName = (effectiveVerified?.parentCategoryName?.ifBlank { parsedKnowledge?.parentCategoryName.orEmpty() }).orEmpty(),
            categoryPath = (effectiveVerified?.categoryPath?.ifBlank { parsedKnowledge?.categoryPath.orEmpty() }).orEmpty(),
            clarificationNeeded = effectiveVerified?.clarificationNeeded ?: (parsedKnowledge?.clarificationNeeded == true),
            categoryCard = if (effectiveCardTemplate.showCategoryCard) {
                parsedKnowledge?.categoryCard ?: effectiveVerified?.categoryCard
            } else {
                null
            },
            productNotFound = effectiveVerified?.productNotFound ?: (parsedKnowledge?.productNotFound == true),
            requestedProductName = (effectiveVerified?.requestedProductName?.ifBlank { parsedKnowledge?.requestedProductName.orEmpty() }).orEmpty(),
            apiVersion = effectiveVerified?.apiVersion?.ifBlank { parsedKnowledge?.apiVersion.orEmpty() } ?: parsedKnowledge?.apiVersion.orEmpty(),
            structuredQuestion = effectiveVerified?.structuredQuestion ?: parsedKnowledge?.structuredQuestion,
            cardTemplate = effectiveCardTemplate
        )
    }

    private fun detectComposedReplyAnomalies(
        userMessage: String,
        replyText: String?,
        saIntent: String,
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        recentTurns: List<AIReplyEngine.ChatTurn>
    ): List<DiagnosticAnomaly> {
        val anomalies = mutableListOf<DiagnosticAnomaly>()
        val cleanReply = replyText.orEmpty().trim()
        if (cleanReply.isEmpty()) {
            anomalies += DiagnosticAnomaly.EMPTY_REPLY
            return anomalies
        }
        val cleanUser = userMessage.trim()
        val lowerUser = cleanUser.lowercase()
        val lowerReply = cleanReply.lowercase()
        val previousAssistantReplies = recentTurns
            .filter { it.role.equals("assistant", ignoreCase = true) }
            .map { it.text.trim() }
            .filter { it.isNotBlank() }

        if (previousAssistantReplies.isNotEmpty() && previousAssistantReplies.last() == cleanReply && cleanReply.length > 12) {
            anomalies += DiagnosticAnomaly.REPLY_LOOP_DETECTED
        }

        val userAsksShipping = lowerUser.contains("شحن") || lowerUser.contains("توصيل") || lowerUser.contains("shipping")
        val userAsksReturn = lowerUser.contains("استرجاع") || lowerUser.contains("ارجاع") || lowerUser.contains("استبدال")
        val userAsksLocation = lowerUser.contains("موقع") || lowerUser.contains("عنوان") || lowerUser.contains("فرع")
        val replyTalksShipping = lowerReply.contains("شحن") || lowerReply.contains("توصيل")
        val replyTalksReturn = lowerReply.contains("استرجاع") || lowerReply.contains("ارجاع") || lowerReply.contains("استبدال")
        val replyTalksLocation = lowerReply.contains("موقع") || lowerReply.contains("عنوان") || lowerReply.contains("فرع")

        if ((userAsksShipping && !replyTalksShipping && (replyTalksReturn || replyTalksLocation)) ||
            (userAsksReturn && !replyTalksReturn && replyTalksShipping) ||
            (userAsksLocation && !replyTalksLocation && replyTalksShipping) ||
            (verifiedKnowledge?.ok == true && verifiedKnowledge.hasVerifiedData && !verifiedKnowledge.productNotFound && saIntent == "product_search" &&
                (lowerReply.contains("لا تتوفر لدي") || lowerReply.contains("غير متوفرة حالياً") || lowerReply.contains("تواصل مع خدمة")))
        ) {
            anomalies += DiagnosticAnomaly.REPLY_QUESTION_MISMATCH
        }
        return anomalies.distinct()
    }

    private fun detectUnunderstoodStatus(
        decision: AIReplyEngine.AiStructuredDecision,
        userMessage: String,
        hasActiveContext: Boolean
    ): MessageProcessingStatus? {
        val statusFromIntent = UnunderstoodIntentPolicy.classifyIntentToken(decision.intent)
        if (statusFromIntent != null) return statusFromIntent

        val isNoiseInput = UnunderstoodIntentPolicy.isMeaninglessNoiseInput(userMessage, hasActiveContext)
        val hasToolRequest = requestsStoreKnowledge(decision) ||
            requestsWebhookTool(decision) ||
            decision.accountAction.isNotBlank()

        if (isNoiseInput && !hasActiveContext) {
            return MessageProcessingStatus.UNKNOWN_INTENT
        }

        if (decision.isStructuredJson &&
            decision.confidence < UnunderstoodIntentPolicy.MIN_CONFIDENCE_THRESHOLD &&
            !hasToolRequest &&
            (!hasActiveContext || decision.reply.isBlank())
        ) {
            return MessageProcessingStatus.LOW_CONFIDENCE
        }

        if (decision.isStructuredJson &&
            decision.confidence < UnunderstoodIntentPolicy.MIN_CONFIDENCE_THRESHOLD &&
            isNoiseInput
        ) {
            return MessageProcessingStatus.LOW_CONFIDENCE
        }

        return null
    }

    private fun requestsStoreKnowledge(d: AIReplyEngine.AiStructuredDecision): Boolean =
        d.needsStoreData || d.toolRequests.any {
            it.tool == "smart_advisor" || it.tool == "smartadvisor" || it.tool == "sa"
        }

    private fun requestsWebhookTool(d: AIReplyEngine.AiStructuredDecision): Boolean =
        d.needsWebhookData || d.toolRequests.any {
            it.tool == "webhook" || it.tool == "server" || it.tool == "external_webhook"
        }

    private fun isExplicitAccountRequest(messageText: String, action: String): Boolean {
        val norm = messageText.trim().lowercase()
        return when (action) {
            "magic_login" -> norm.contains("رابط") || norm.contains("دخول") || norm.contains("تسجيل الدخول") || norm.contains("login")
            "register" -> norm.contains("سجل") || norm.contains("تسجيل") || norm.contains("حساب") || norm.contains("register")
            else -> false
        }
    }

    private fun containsSpeculativePriceOrStock(text: String): Boolean {
        return text.contains("ريال") ||
            text.contains("ر.س") ||
            Regex("""(?<![\p{L}\p{N}])سعر(?:ه|ها)?(?![\p{L}\p{N}])""").containsMatchIn(text) ||
            Regex("""(?<![\p{L}\p{N}])متوفرة?(?![\p{L}\p{N}])""").containsMatchIn(text) ||
            text.contains("بالمخزون") ||
            Regex("""\b\d{2,5}\b""").containsMatchIn(text)
    }

    private fun buildSafeToolFallbackReply(
        lastVerifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        lastFailedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        webhookDataSnippet: String,
        fallbackDraft: String
    ): String {
        if (lastVerifiedKnowledge != null) {
            val verified = lastVerifiedKnowledge.summary.takeIf { it.isNotBlank() }
                ?: lastVerifiedKnowledge.facts.joinToString("\n").takeIf { it.isNotBlank() }
            if (!verified.isNullOrBlank()) return verified
        }
        if (lastFailedKnowledge != null) {
            return buildNoVerifiedDataReply(lastFailedKnowledge, fallbackDraft)
        }
        if (webhookDataSnippet.isNotBlank()) {
            return "تم التحقق من النظام الخارجي: $webhookDataSnippet"
        }
        return fallbackDraft
    }

    private suspend fun composeAccountActionReply(
        actionRes: SmartAdvisorClient.SaAccountActionResponse,
        settings: AiSettingsState,
        recentTurns: List<AIReplyEngine.ChatTurn>,
        userMessage: String
    ): String? {
        if (actionRes.linkCreated && actionRes.ephemeralLoginUrl.isNotBlank()) {
            return "تم تجهيز رابط الدخول السريع لحسابك: ${actionRes.ephemeralLoginUrl}"
        }
        val fact = actionRes.message.ifBlank {
            if (actionRes.accountCreated) "تم إنشاء حسابك بنجاح." else "تم تنفيذ طلب الحساب."
        }
        val pass2 = aiReplyEngine.runCollaborationTurn(
            settings = settings,
            userMessage = userMessage,
            systemInstruction = buildString {
                append("أعد صياغة هذه النتيجة بأسلوب مهذب دون أي إضافات غير مؤكدة:\n")
                append(fact).append("\n")
                append("- النبرة: ").append(settings.effectiveToneInstruction()).append('\n')
                append("- الطول: ").append(settings.effectiveLengthInstruction()).append('\n')
                append("- اللغة: ").append(settings.effectiveLanguageInstruction())
            },
            recentTurns = recentTurns,
            traceId = DiagnosticTraceContext.newTraceId()
        )
        val raw = pass2.decision?.reply?.takeIf { it.isNotBlank() } ?: fact
        return AIReplyEngine.enforceToneAndLength(raw, settings)
    }

    private fun buildNoVerifiedDataReply(
        knowledge: SmartAdvisorClient.SaKnowledgeResponse,
        fallbackFromPass1: String
    ): String {
        if (knowledge.skillDisabled) {
            return "عذراً، خدمة الاستعلام من المتجر معطلة حالياً. سيتواصل معك فريق المتجر لمساعدتك."
        }
        if (!knowledge.ok) {
            return "تعذر التحقق من بيانات المتجر حالياً، يرجى المحاولة لاحقاً أو انتظار رد خدمة العملاء."
        }
        val cleanSuggested = knowledge.suggestedReply.trim()
        if (cleanSuggested.isNotBlank() &&
            !containsSpeculativePriceOrStock(cleanSuggested) &&
            ReplyQualityGuard.collectUngroundedUrls(cleanSuggested, emptySet(), rejectAnyWhenEmpty = true).isEmpty()
        ) {
            return cleanSuggested
        }
        if (fallbackFromPass1.isNotBlank() &&
            !containsSpeculativePriceOrStock(fallbackFromPass1) &&
            ReplyQualityGuard.collectUngroundedUrls(fallbackFromPass1, emptySet(), rejectAnyWhenEmpty = true).isEmpty()
        ) {
            return fallbackFromPass1
        }
        return "لم أجد معلومات مؤكدة حول هذا الطلب في بيانات المتجر حالياً، ويمكنني تحويل استفسارك لفريق الخدمة لمراجعته."
    }

    internal fun buildVerifiedKnowledgeSnippet(k: SmartAdvisorClient.SaKnowledgeResponse): String =
        formatVerifiedKnowledgeSnippet(k)

    private fun formatServerMemoryForPrompt(memory: SmartAdvisorClient.SaMemoryPayload): String {
        return buildString {
            if (memory.summary.isNotBlank()) append("الملخص: ").append(memory.summary).append('\n')
            if (memory.preferences.isNotEmpty()) append("التفضيلات: ").append(memory.preferences.joinToString("، ")).append('\n')
            if (memory.interests.isNotEmpty()) append("الاهتمامات: ").append(memory.interests.joinToString("، ")).append('\n')
            if (memory.constraints.isNotEmpty()) append("القيود: ").append(memory.constraints.joinToString("، "))
        }.trim()
    }

    private fun buildPass1SystemInstruction(
        aiSettings: AiSettingsState,
        senderName: String,
        isGroup: Boolean,
        localContextBlock: String,
        serverMemoryBlock: String,
        saAvailable: Boolean,
        capabilities: SmartAdvisorClient.SaCapabilities?,
        webhookToolAvailable: Boolean,
        webhookConfig: ServerConfigEntity?,
        keywordContextHint: String = ""
    ): String {
        return buildString {
            if (aiSettings.systemPrompt.isNotBlank()) {
                append(aiSettings.systemPrompt.trim()).append("\n\n")
            }
            append("أنت المنسّق الوحيد للمحادثة (Single Conversation Orchestrator) في تطبيق AutoMate AI. ")
            append("العميل: ").append(senderName).append(" (")
                .append(if (isGroup) "محادثة جماعية" else "محادثة خاصة").append(").\n")
            append("\nضوابط الأسلوب والطول واللغة:\n")
            append("- النبرة: ").append(aiSettings.effectiveToneInstruction()).append('\n')
            append("- الطول: ").append(aiSettings.effectiveLengthInstruction()).append('\n')
            append("- اللغة: ").append(aiSettings.effectiveLanguageInstruction()).append('\n')
            if (keywordContextHint.isNotBlank()) {
                append("\nملاحظة من قاعدة كلمات مفتاحية مطابقة: ").append(keywordContextHint.trim()).append('\n')
            }
            if (localContextBlock.isNotBlank()) {
                append("\nسياق المحادثة الحالي:\n").append(localContextBlock).append('\n')
            }
            if (serverMemoryBlock.isNotBlank()) {
                append("\nذاكرة العميل الدائمة المؤكدة:\n").append(serverMemoryBlock).append('\n')
            }
            append("\nالأدوات المتاحة لك عند الحاجة:\n")
            if (saAvailable) {
                append("1. أداة Smart Advisor (بيانات المتجر المؤكدة WooCommerce: المنتجات، الأسعار، المخزون، السياسات، وإجراءات الحساب في الخاص فقط).\n")
            } else {
                append("1. أداة Smart Advisor غير مفعلة حالياً.\n")
            }
            if (webhookToolAvailable && webhookConfig != null) {
                append("2. أداة Webhook الخارجي: ").append(webhookConfig.effectiveToolDescription()).append('\n')
            } else {
                append("2. أداة Webhook الخارجي غير مفعلة حالياً.\n")
            }
            append("\nالتعليمات الصارمة:\n")
            append("- أجب بصيغة JSON صالحة بهذه الحقول: intent, confidence, needs_store_data, store_query, store_intent, needs_webhook_data, webhook_query, webhook_reason, tool_requests, needs_human, reply, account_action, account_action_confirmed, memory_update.\n")
            append("- قيم store_intent المسموحة: product_search, product_details, offers, store_info, store_location, shipping_policy, returns_policy, general.\n")
            append("- تحقق من سياق المحادثة الحالي أولاً قبل الحكم بعدم الفهم: إذا أرسل العميل رداً قصيراً مرتبطاً بالسؤال أو التصنيف أو المنتجات السابقة (مثل: مخدات، نعم، لا، أكثر، الثاني، طبية، المنعش) فافهمه ضمن السياق وأجب بثقة واضحة.\n")
            append("- إذا طلب العميل نوع منتج أو تصنيفاً فرعياً أو تصنيفاً رئيسياً، اجعل needs_store_data=true ليتم مطابقته مع شجرة تصنيفات WooCommerce الحقيقية (الرئيسية والفرعية والمتخصصة).\n")
            append("- إذا كانت الرسالة غير مفهومة أو عشوائية أو غامضة بلا دليل كافٍ حتى مع السياق: لا تخمّن نية العميل، ولا تطلب منتجات أو تصنيفات غير مرتبطة (اجعل needs_store_data=false و needs_webhook_data=false)، ولا تعِد إجابة قديمة غير مرتبطة؛ بل أعد intent=\"UNKNOWN_INTENT\" و confidence أقل من 0.45 و reply=\"\".\n")
            append("- يمكنك استدعاء Smart Advisor فقط أو Webhook فقط أو كليهما معاً أو عدم استدعاء أي أداة إذا كانت الرسالة محادثة عامة.\n")
            append("- لا تخترع أسعاراً أو توفر منتجات أو روابط تصنيفات أو حالات طلبات؛ إذا احتجت بيانات المتجر اجعل needs_store_data=true، وإذا احتجت النظام الخارجي اجعل needs_webhook_data=true.\n")
            append("- لا ترفض أبداً تقديم معلومات الأسعار أو العروض (ممنوع قول «لا يمكنني تقديم معلومات عن الأسعار»): إذا سأل العميل «بكم» أو «بكم العرض» أو عن الأسعار والخصومات، استدعِ Smart Advisor (store_intent=\"offers\" أو \"product_search\") وأجب بالأسعار المؤكدة أو اسأل عن اسم المنتج.\n")
            append("- لا تبحث في المتجر أو الويبهوك بكلمات تأكيد أو توقيت قصيرة مثل «تم» أو «ومتى» أو «كلموني» أو «ارسلي صورته» بمفردها؛ اربط أسئلة الصورة والسعر والتوفر بالمنتج النشط في السياق، وأجب على عبارات الشكر والتنبيه عند التوفر مباشرة بلباقة دون استدعاء البحث عن كلمات مثل «تم» أو «ومتى».\n")
            append("- لا تقترح أبداً تصنيفاً باسم «لا يوجد تصنيف» أو رابطاً غير مصنف (without-dashtabandi)، ولا تطابق طلبات الصابون والعناية بالبشرة مع «أطباق الصابون» أو الأدوات المنزلية.\n")
            if (!saAvailable || capabilities?.accountActionsEnabled != true) {
                append("- إجراءات الحساب غير متاحة حالياً.\n")
            } else if (capabilities.fetchedAtMs > 0L) {
                val disabledActions = buildList {
                    if (!capabilities.accountActionsDetail.registration) add("register")
                    if (!capabilities.accountActionsDetail.magicLogin) add("magic_login")
                }
                if (disabledActions.isNotEmpty()) {
                    append("- إجراءات الحساب غير المفعّلة في الإضافة: ").append(disabledActions.joinToString("، ")).append('\n')
                }
            }
            if (saAvailable && capabilities != null && capabilities.fetchedAtMs > 0L) {
                val disabledSkills = buildList {
                    if (!capabilities.skills.productSearch) add("البحث في المنتجات (product_search)")
                    if (!capabilities.skills.offersDiscounts) add("العروض والخصومات (offers)")
                    if (!capabilities.skills.storePolicies) add("سياسات الشحن والاسترجاع")
                    if (!capabilities.skills.storeLocation) add("عنوان وموقع المتجر")
                }
                if (disabledSkills.isNotEmpty()) {
                    append("- المهارات المعطلة حالياً في إضافة المتجر (لا تستعلم عنها): ")
                        .append(disabledSkills.joinToString("، "))
                        .append('\n')
                }
            }
        }.trim()
    }

    internal fun isKnowledgeSkillAllowed(
        capabilities: SmartAdvisorClient.SaCapabilities?,
        resolvedIntent: String
    ): Boolean = checkKnowledgeSkillAllowed(capabilities, resolvedIntent)

    internal fun isAccountActionAllowed(
        capabilities: SmartAdvisorClient.SaCapabilities?,
        action: String
    ): Boolean = checkAccountActionAllowed(capabilities, action)

    private fun buildToolSynthesisSystemInstruction(
        aiSettings: AiSettingsState,
        senderName: String,
        localContextBlock: String,
        toolNotes: List<CollectedToolNote>,
        allowMoreTools: Boolean,
        saAvailable: Boolean,
        webhookToolAvailable: Boolean,
        webhookConfig: ServerConfigEntity?
    ): String {
        return buildString {
            if (aiSettings.systemPrompt.isNotBlank()) {
                append(aiSettings.systemPrompt.trim()).append("\n\n")
            }
            append("أنت المنسّق الوحيد للمحادثة. العميل: ").append(senderName).append('\n')
            append("ضوابط الأسلوب والطول واللغة:\n")
            append("- النبرة: ").append(aiSettings.effectiveToneInstruction()).append('\n')
            append("- الطول: ").append(aiSettings.effectiveLengthInstruction()).append('\n')
            append("- اللغة: ").append(aiSettings.effectiveLanguageInstruction()).append('\n')
            if (localContextBlock.isNotBlank()) {
                append("سياق الجلسة:\n").append(localContextBlock).append('\n')
            }
            append("\nنتائج الأدوات المسترجعة (التزم بها حرفياً ولا تخترع أي معلومة إضافية):\n")
            toolNotes.forEachIndexed { idx, note ->
                append("${idx + 1}. [${note.toolLabel} | ${note.trustLabel}] (استعلام: ${note.query}):\n")
                append(note.content).append('\n')
            }
            append("\nتعليمات الصياغة النهائية:\n")
            append("- ميّز بوضوح بين بيانات Smart Advisor المؤكدة من المتجر وبيانات Webhook الخارجي (لا تنسب بيانات Webhook الخارجي كسياسة متجر مؤكدة إذا لم تُؤكد).\n")
            append("- عند عودة تصنيف أو تصنيف فرعي مؤكد، أرسل رابط التصنيف الموثوق المحدد نفسه واسأل سؤالاً واحداً مناسباً عند الحاجة، ولا تبتكر روابط من عندك أو تكرر صياغة رد سابق.\n")
            append("- إذا عادت منتجات مؤكدة (خاصة عند البحث بالمرادفات مثل الحماية من الشمس لطلب واقي شمس)، أدرج أسماء وروابط جميع المنتجات المعروضة (حتى 3 روابط منتجات) مع رابط التصنيف الموثوق إن وُجد دون حذف أي رابط.\n")
            append("- إذا ورد تنبيه بأن المنتج المحدد غير متوفر حالياً (product_not_found)، فاعتذر بلباقة واذكر عدم توفره، ثم أرسل رابط التصنيف الموثوق في سطر مستقل ليظهر كبطاقة، واقترح المنتجات البديلة المتوفرة (حتى 3 منتجات بأسمائها وروابطها) دون حذف أي رابط.\n")
            append("- إذا تعذر استرجاع معلومة مطلوبة أو لم يوجد التصنيف أو فشلت أداة، أخبر العميل بوضوح ولباقة دون اختلاق أي رابط أو رقم أو حالة أو سعر.\n")
            if (allowMoreTools && (saAvailable || webhookToolAvailable)) {
                append("- إذا كنت تحتاج لاستدعاء أداة أخرى مختلفة لم تُستدعَ بعد، يمكنك طلبها، وإلا اكتب الرد النهائي مباشرة.\n")
                if (webhookToolAvailable && webhookConfig != null) {
                    append("- وصف أداة Webhook المتاحة: ").append(webhookConfig.effectiveToolDescription()).append('\n')
                }
            } else {
                append("- اكتملت جولات الأدوات؛ أرسل الآن الرد النهائي الموحد للعميل.\n")
            }
            append("- أعد بصيغة JSON تحتوي الحقل reply وفق النبرة والطول واللغة المحددة أعلاه مع confidence و needs_human.")
        }.trim()
    }

    private data class TurnToolMemo(
        val createdAtMs: Long,
        val knowledge: MutableMap<String, SmartAdvisorClient.SaKnowledgeResponse> = mutableMapOf(),
        val accountActions: MutableMap<String, SmartAdvisorClient.SaAccountActionResponse> = mutableMapOf(),
        val webhooks: MutableMap<String, WebhookClient.WebhookToolResult> = mutableMapOf()
    )

    private val turnToolCache = java.util.concurrent.ConcurrentHashMap<String, TurnToolMemo>()

    private fun getOrCreateTurnMemo(messageId: String): TurnToolMemo {
        val now = clockMs()
        if (turnToolCache.size > 32) {
            turnToolCache.entries.removeIf { now - it.value.createdAtMs > 60_000L }
        }
        return turnToolCache.compute(messageId) { _, existing ->
            if (existing != null && (now - existing.createdAtMs) <= 60_000L) {
                existing
            } else {
                TurnToolMemo(createdAtMs = now)
            }
        }!!
    }

    private fun resolveContextualToolQuery(
        modelQuery: String,
        userMessage: String,
        resolvedIntent: String,
        activeEntityHint: String,
        lastProductDiscussed: String
    ): String {
        val cleanUser = userMessage.trim()
        val cleanModel = modelQuery.trim()
        val baseProduct = lastProductDiscussed.trim()
        val isPolicyOrOrderIntent = resolvedIntent.equals("policy", ignoreCase = true) ||
            resolvedIntent.equals("order_status", ignoreCase = true)

        if (cleanModel.isBlank()) {
            if (!isPolicyOrOrderIntent &&
                activeEntityHint.isNotBlank() &&
                baseProduct.isNotBlank() &&
                !cleanUser.contains(baseProduct, ignoreCase = true)
            ) {
                return "$activeEntityHint - $cleanUser".trim()
            }
            return cleanUser
        }

        if (!isPolicyOrOrderIntent &&
            activeEntityHint.isNotBlank() &&
            baseProduct.isNotBlank() &&
            !cleanModel.contains(baseProduct, ignoreCase = true) &&
            isVagueFollowUpQuery(cleanModel)
        ) {
            return "$activeEntityHint - $cleanModel".trim()
        }
        return cleanModel
    }

    private fun isVagueFollowUpQuery(query: String): Boolean {
        val clean = query.trim().lowercase()
        if (clean.length > 40) return false
        val tokens = listOf(
            "سعره", "كم سعره", "بكم", "لونه", "لون ", "مقاسه", "مقاس ",
            "متوفر", "موجود", "تفاصيله", "مواصفاته", "أبيض", "اسود", "أسود",
            "رجالي", "نسائي", "صورته", "صورة", "ومتي", "ومتى", "متي", "متى",
            "بيتوفر", "يتوفر", "توفروه", "كلموني", "طيب او لا", "طيب أو لا",
            "price", "color", "size", "available", "photo", "image"
        )
        return tokens.any { clean.contains(it) }
    }

    private fun normalizeToolKey(raw: String): String =
        raw.trim().lowercase().replace(Regex("""[\s؟?!.,،]+"""), " ").trim()

    private data class NativeToolExecutionOutcome(
        val toolResultJson: String,
        val toolLabel: String? = null,
        val calledSa: Boolean = false,
        val calledWebhook: Boolean = false,
        val resolvedIntent: String? = null,
        val saReason: String? = null,
        val whReason: String? = null,
        val verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse? = null,
        val failedKnowledge: SmartAdvisorClient.SaKnowledgeResponse? = null,
        val snippet: String? = null,
        val note: CollectedToolNote? = null,
        val webhookStatusCode: Int? = null,
        val webhookSnippet: String? = null,
        val redactedError: String? = null,
        val ephemeralLink: Boolean = false,
        val needsHuman: Boolean = false,
        val groupBlockedReply: String? = null
    )

    private fun buildAvailableOpenAiTools(
        saAvailable: Boolean,
        capabilities: SmartAdvisorClient.SaCapabilities?,
        webhookToolAvailable: Boolean,
        webhookConfig: ServerConfigEntity?,
        isGroup: Boolean
    ): List<AIReplyEngine.OpenAiToolDefinition> {
        val tools = mutableListOf<AIReplyEngine.OpenAiToolDefinition>()
        if (saAvailable && capabilities?.knowledgeEnabled != false) {
            val skills = capabilities?.skills ?: SmartAdvisorClient.SaCapabilitiesSkills()
            if (skills.productSearch) {
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "search_products",
                    description = "Search WooCommerce catalog products by keywords, scent, brand, type, or category. Returns verified products with prices, URLs, availability, and verified HTTPS images.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("query", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                                put("description", JsonPrimitive("Customer search keywords in Arabic or English"))
                            })
                            put("intent", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                                put("enum", buildJsonArray {
                                    add(JsonPrimitive("product_search"))
                                    add(JsonPrimitive("MORE_PRODUCTS"))
                                })
                            })
                            put("limit", buildJsonObject {
                                put("type", JsonPrimitive("integer"))
                                put("description", JsonPrimitive("Max products to retrieve (default 5)"))
                            })
                        })
                        put("required", buildJsonArray { add(JsonPrimitive("query")) })
                    }
                )
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "get_product_details",
                    description = "Fetch verified WooCommerce product details, price, stock status, description, and image URLs by product_id or exact product query.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("product_id", buildJsonObject {
                                put("type", JsonPrimitive("integer"))
                                put("description", JsonPrimitive("Exact WooCommerce product ID"))
                            })
                            put("query", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                                put("description", JsonPrimitive("Product name or question"))
                            })
                        })
                    }
                )
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "get_product_images",
                    description = "Retrieve verified WooCommerce featured and gallery image URLs for one or more product IDs or a product name.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("product_id", buildJsonObject {
                                put("type", JsonPrimitive("integer"))
                            })
                            put("product_ids", buildJsonObject {
                                put("type", JsonPrimitive("array"))
                                put("items", buildJsonObject { put("type", JsonPrimitive("integer")) })
                            })
                            put("query", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                            })
                        })
                    }
                )
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "compare_products",
                    description = "Retrieve structured WooCommerce specifications and prices to compare two or more products.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("product_ids", buildJsonObject {
                                put("type", JsonPrimitive("array"))
                                put("items", buildJsonObject { put("type", JsonPrimitive("integer")) })
                            })
                            put("query", buildJsonObject { put("type", JsonPrimitive("string")) })
                        })
                        put("required", buildJsonArray { add(JsonPrimitive("query")) })
                    }
                )
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "browse_categories",
                    description = "Browse WooCommerce product categories and subcategories and obtain verified category links.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("query", buildJsonObject { put("type", JsonPrimitive("string")) })
                            put("intent", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                                put("enum", buildJsonArray {
                                    add(JsonPrimitive("CATEGORY_BROWSE"))
                                    add(JsonPrimitive("CATEGORY_LINK"))
                                })
                            })
                        })
                        put("required", buildJsonArray { add(JsonPrimitive("query")) })
                    }
                )
            }
            if (skills.offersDiscounts) {
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "get_offers",
                    description = "Retrieve active store discounts, promotions, and featured offers from WooCommerce.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("query", buildJsonObject { put("type", JsonPrimitive("string")) })
                        })
                    }
                )
            }
            val allowedInfoTypes = buildList {
                add("store_info")
                if (skills.storeLocation) add("store_location")
                if (skills.storePolicies) {
                    add("shipping_policy")
                    add("returns_policy")
                }
            }
            tools += AIReplyEngine.OpenAiToolDefinition(
                name = "get_store_info",
                description = "Retrieve verified store location, branches, working hours, shipping policy, or returns policy.",
                parametersSchema = buildJsonObject {
                    put("type", JsonPrimitive("object"))
                    put("properties", buildJsonObject {
                        put("info_type", buildJsonObject {
                            put("type", JsonPrimitive("string"))
                            put("enum", buildJsonArray { allowedInfoTypes.forEach { add(JsonPrimitive(it)) } })
                        })
                        put("query", buildJsonObject { put("type", JsonPrimitive("string")) })
                    })
                    put("required", buildJsonArray { add(JsonPrimitive("query")) })
                }
            )
            if (capabilities?.accountActionsEnabled == true && !isGroup) {
                tools += AIReplyEngine.OpenAiToolDefinition(
                    name = "account_action",
                    description = "Execute DM-only customer registration or magic login link after explicit customer confirmation.",
                    parametersSchema = buildJsonObject {
                        put("type", JsonPrimitive("object"))
                        put("properties", buildJsonObject {
                            put("action", buildJsonObject {
                                put("type", JsonPrimitive("string"))
                                put("enum", buildJsonArray {
                                    add(JsonPrimitive("register"))
                                    add(JsonPrimitive("magic_login"))
                                })
                            })
                            put("confirmed", buildJsonObject { put("type", JsonPrimitive("boolean")) })
                        })
                        put("required", buildJsonArray { add(JsonPrimitive("action")) })
                    }
                )
            }
        }
        if (webhookToolAvailable && webhookConfig != null) {
            tools += AIReplyEngine.OpenAiToolDefinition(
                name = "call_external_webhook",
                description = webhookConfig.effectiveToolDescription(),
                parametersSchema = buildJsonObject {
                    put("type", JsonPrimitive("object"))
                    put("properties", buildJsonObject {
                        put("query", buildJsonObject { put("type", JsonPrimitive("string")) })
                        put("reason", buildJsonObject { put("type", JsonPrimitive("string")) })
                    })
                    put("required", buildJsonArray { add(JsonPrimitive("query")) })
                }
            )
        }
        return tools
    }

    private fun parseToolArguments(rawArgs: String): JsonObject {
        val trimmed = rawArgs.trim()
        if (trimmed.isEmpty()) return buildJsonObject {}
        return runCatching {
            toolArgsJsonParser.parseToJsonElement(trimmed) as? JsonObject
        }.getOrNull() ?: buildJsonObject {}
    }

    private suspend fun executeNativeToolCall(
        toolCall: AIReplyEngine.OpenAiToolCall,
        toolArgs: JsonObject,
        input: CollaborationInput,
        aiSettings: AiSettingsState,
        contextEntity: com.example.data.local.entity.ConversationContextEntity,
        conversationKey: String,
        saAvailable: Boolean,
        capabilities: SmartAdvisorClient.SaCapabilities?,
        webhookToolAvailable: Boolean,
        serverConfig: ServerConfigEntity?,
        memoForMessage: TurnToolMemo?,
        traceId: String,
        latencies: MutableMap<String, Long>
    ): NativeToolExecutionOutcome {
        val toolName = toolCall.name.trim().lowercase()
        if (toolName == "call_external_webhook" || toolName == "webhook" || toolName == "external_webhook") {
            val rawQuery = toolArgs["query"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val activeEntityHint = if (aiSettings.useConversationContext) {
                conversationMemoryManager.resolveActiveEntityHint(contextEntity).trim()
            } else {
                ""
            }
            val queryText = resolveContextualToolQuery(
                modelQuery = rawQuery,
                userMessage = input.messageText,
                resolvedIntent = "general",
                activeEntityHint = activeEntityHint,
                lastProductDiscussed = contextEntity.lastProductDiscussed
            )
            val reasonText = toolArgs["reason"]?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() } ?: queryText
            val activeWebhookClient = webhookClient
            if (!webhookToolAvailable || serverConfig == null || activeWebhookClient == null) {
                val errJson = buildJsonObject {
                    put("ok", JsonPrimitive(false))
                    put("error", JsonPrimitive("Webhook غير مفعّل في وضع أداة AI"))
                }.toString()
                return NativeToolExecutionOutcome(
                    toolResultJson = errJson,
                    toolLabel = TOOL_WEBHOOK,
                    calledWebhook = false,
                    whReason = reasonText
                )
            }
            val whSig = "webhook:${normalizeToolKey(queryText)}"
            val whRes = memoForMessage?.webhooks?.get(whSig) ?: run {
                val startMs = clockMs()
                val msg = IncomingMessage(
                    app = input.packageName,
                    sender = input.senderName,
                    senderName = input.senderName,
                    message = input.messageText,
                    phone = input.phone,
                    groupName = input.groupName.orEmpty(),
                    isGroup = input.isGroup,
                    notificationId = input.messageId.ifBlank { "ai-tool-${clockMs()}" },
                    timestamp = clockMs(),
                    aiQuery = queryText
                )
                activeWebhookClient.invokeAsAiTool(
                    config = serverConfig,
                    msg = msg,
                    aiQuery = queryText,
                    idempotencyKey = if (input.isSandbox) null else input.messageId.ifBlank { null },
                    reason = reasonText,
                    traceId = traceId
                ).also { res ->
                    latencies["webhook_tool"] = (latencies["webhook_tool"] ?: 0L) +
                        (clockMs() - startMs).coerceAtLeast(0L)
                    if (res.ok) memoForMessage?.webhooks?.put(whSig, res)
                }
            }
            val snippet = whRes.extractedText.ifBlank { whRes.rawExcerpt }
            val resultJson = buildJsonObject {
                put("ok", JsonPrimitive(whRes.ok))
                put("status_code", JsonPrimitive(whRes.statusCode))
                put("data", JsonPrimitive(snippet))
                if (!whRes.redactedError.isNullOrBlank()) {
                    put("error", JsonPrimitive(whRes.redactedError))
                }
            }.toString()
            return NativeToolExecutionOutcome(
                toolResultJson = resultJson,
                toolLabel = TOOL_WEBHOOK,
                calledWebhook = true,
                whReason = reasonText,
                webhookStatusCode = whRes.statusCode,
                webhookSnippet = snippet,
                redactedError = whRes.redactedError,
                note = CollectedToolNote(
                    toolLabel = TOOL_WEBHOOK,
                    trustLabel = if (whRes.ok) "مصدر خارجي (Webhook)" else "تعذر الاستعلام من Webhook",
                    query = queryText,
                    reason = reasonText,
                    content = if (whRes.ok) snippet else (whRes.redactedError ?: "فشل الاتصال بالخادم الخارجي"),
                    ok = whRes.ok
                )
            )
        }

        if (toolName == "account_action") {
            val cleanAction = toolArgs["action"]?.jsonPrimitive?.contentOrNull?.trim()?.lowercase().orEmpty()
            if (input.isGroup) {
                return NativeToolExecutionOutcome(
                    toolResultJson = """{"ok":false,"blocked":"group_dm_only"}""",
                    toolLabel = TOOL_SMART_ADVISOR,
                    calledSa = true,
                    groupBlockedReply = "لحماية خصوصية حسابك، لا يمكن تنفيذ طلبات التسجيل أو روابط الدخول داخل المجموعات. يرجى مراسلتي في محادثة خاصة."
                )
            }
            val confirmed = toolArgs["confirmed"]?.jsonPrimitive?.booleanOrNull == true ||
                isExplicitAccountRequest(input.messageText, cleanAction)
            if (!confirmed) {
                return NativeToolExecutionOutcome(
                    toolResultJson = """{"ok":false,"confirmation_required":true,"message":"يجب طلب تأكيد صريح من العميل قبل تنفيذ إجراء الحساب"}""",
                    toolLabel = TOOL_SMART_ADVISOR,
                    calledSa = false,
                    saReason = "account_action_unconfirmed:$cleanAction"
                )
            }
            if (!saAvailable || !isAccountActionAllowed(capabilities, cleanAction)) {
                return NativeToolExecutionOutcome(
                    toolResultJson = """{"ok":false,"error":"account_action_disabled"}""",
                    toolLabel = TOOL_SMART_ADVISOR,
                    calledSa = false
                )
            }
            val actionRes = memoForMessage?.accountActions?.get(cleanAction) ?: run {
                val startMs = clockMs()
                smartAdvisorClient.performAccountAction(
                    action = cleanAction,
                    customerKey = contextEntity.customerKey,
                    phone = input.phone,
                    name = input.senderName,
                    idempotencyKey = if (input.isSandbox) null else input.messageId.ifBlank { null },
                    traceId = traceId
                ).also { res ->
                    latencies["sa_account_action"] = (clockMs() - startMs).coerceAtLeast(0L)
                    if (res.ok) memoForMessage?.accountActions?.put(cleanAction, res)
                }
            }
            val ephemeral = actionRes.ok && actionRes.linkCreated && actionRes.ephemeralLoginUrl.isNotBlank()
            val resultJson = buildJsonObject {
                put("ok", JsonPrimitive(actionRes.ok))
                put("status", JsonPrimitive(actionRes.status))
                put("message", JsonPrimitive(actionRes.message))
                if (ephemeral) put("login_url", JsonPrimitive(actionRes.ephemeralLoginUrl))
                if (!actionRes.error.isNullOrBlank()) put("error", JsonPrimitive(actionRes.error))
            }.toString()
            return NativeToolExecutionOutcome(
                toolResultJson = resultJson,
                toolLabel = TOOL_SMART_ADVISOR,
                calledSa = true,
                resolvedIntent = "account_action:$cleanAction",
                saReason = "account_action:$cleanAction",
                ephemeralLink = ephemeral,
                redactedError = actionRes.error
            )
        }

        // WooCommerce / Smart Advisor Knowledge Tools
        val mappedIntent = SmartAdvisorClient.normalizeKnowledgeIntent(
            when (toolName) {
                "search_products" -> toolArgs["intent"]?.jsonPrimitive?.contentOrNull?.ifBlank { "product_search" } ?: "product_search"
                "get_product_details" -> "product_details"
                "get_product_images" -> "product_images"
                "compare_products" -> "PRODUCT_COMPARE"
                "browse_categories" -> toolArgs["intent"]?.jsonPrimitive?.contentOrNull?.ifBlank { "CATEGORY_BROWSE" } ?: "CATEGORY_BROWSE"
                "get_offers" -> "offers"
                "get_store_info" -> toolArgs["info_type"]?.jsonPrimitive?.contentOrNull?.ifBlank { "store_info" } ?: "store_info"
                else -> toolArgs["intent"]?.jsonPrimitive?.contentOrNull?.ifBlank { "product_search" } ?: "product_search"
            }
        )
        val argProductId = toolArgs["product_id"]?.jsonPrimitive?.longOrNull
        val argProductIds = (toolArgs["product_ids"] as? JsonArray)
            ?.mapNotNull { it.jsonPrimitive.longOrNull }
            ?.filter { it > 0L }
            .orEmpty()
        val argLimit = toolArgs["limit"]?.jsonPrimitive?.intOrNull
        val rawQuery = toolArgs["query"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
        val activeEntityHint = if (aiSettings.useConversationContext) {
            conversationMemoryManager.resolveActiveEntityHint(contextEntity).trim()
        } else {
            ""
        }
        val queryText = resolveContextualToolQuery(
            modelQuery = rawQuery.ifBlank {
                if (argProductId != null) "#$argProductId" else ""
            },
            userMessage = input.messageText,
            resolvedIntent = mappedIntent,
            activeEntityHint = activeEntityHint,
            lastProductDiscussed = contextEntity.lastProductDiscussed
        )

        if (!saAvailable || !isKnowledgeSkillAllowed(capabilities, mappedIntent)) {
            val disabledJson = buildJsonObject {
                put("ok", JsonPrimitive(false))
                put("has_verified_data", JsonPrimitive(false))
                put("error", JsonPrimitive("أداة بيانات المتجر غير متاحة أو معطلة لهذه المهارة"))
            }.toString()
            return NativeToolExecutionOutcome(
                toolResultJson = disabledJson,
                toolLabel = TOOL_SMART_ADVISOR,
                calledSa = false,
                resolvedIntent = mappedIntent,
                saReason = "skill_disabled:$mappedIntent",
                needsHuman = true
            )
        }

        val saSig = "native:$toolName:${normalizeToolKey(queryText)}:$mappedIntent:${argProductId ?: 0}:${argProductIds.joinToString(",")}"
        val knowledge = memoForMessage?.knowledge?.get(saSig) ?: run {
            val startMs = clockMs()
            val shownIds = conversationMemoryManager.getShownProductIds(conversationKey)
            val activeCtx = conversationMemoryManager.getActiveKnowledgeContext(conversationKey)
            smartAdvisorClient.queryKnowledge(
                query = queryText,
                intent = mappedIntent,
                customerKey = contextEntity.customerKey,
                isGroup = input.isGroup,
                excludeProductIds = if (argProductId != null || argProductIds.isNotEmpty()) emptyList() else shownIds,
                traceId = traceId,
                activeContext = activeCtx,
                productId = argProductId,
                productIds = argProductIds,
                toolName = toolName,
                limit = argLimit
            ).also { res ->
                latencies["smart_advisor_knowledge"] = (latencies["smart_advisor_knowledge"] ?: 0L) +
                    (clockMs() - startMs).coerceAtLeast(0L)
                if (res.ok) {
                    memoForMessage?.knowledge?.put(saSig, res)
                    res.activeContext?.let { ctx ->
                        conversationMemoryManager.recordActiveKnowledgeContext(conversationKey, ctx)
                    }
                }
            }
        }

        val capStoreName = capabilities?.storeName.orEmpty()
        val effectiveKnowledge = if (knowledge.storeName.isBlank() && capStoreName.isNotBlank()) {
            knowledge.copy(storeName = capStoreName)
        } else {
            knowledge
        }
        val toolResultJson = buildNativeToolResultJson(effectiveKnowledge)

        return if (effectiveKnowledge.ok && effectiveKnowledge.hasVerifiedData) {
            val parsed = effectiveKnowledge.toParsedPayload()
            val shownIds = parsed.products.mapNotNull { it.productId }
            if (shownIds.isNotEmpty()) {
                conversationMemoryManager.recordShownProductIds(conversationKey, shownIds)
            }
            val snippet = buildVerifiedKnowledgeSnippet(effectiveKnowledge)
            NativeToolExecutionOutcome(
                toolResultJson = toolResultJson,
                toolLabel = toolName,
                calledSa = true,
                resolvedIntent = mappedIntent,
                saReason = "$toolName:$queryText",
                verifiedKnowledge = effectiveKnowledge,
                snippet = snippet,
                note = CollectedToolNote(
                    toolLabel = TOOL_SMART_ADVISOR,
                    trustLabel = "بيانات متجر مؤكدة (WooCommerce)",
                    query = queryText,
                    reason = "$toolName:$queryText",
                    content = snippet,
                    ok = true
                )
            )
        } else {
            val errMsg = effectiveKnowledge.suggestedReply.takeIf { effectiveKnowledge.ok && it.isNotBlank() }
                ?: effectiveKnowledge.error
                ?: "لا توجد بيانات مؤكدة من المتجر"
            NativeToolExecutionOutcome(
                toolResultJson = toolResultJson,
                toolLabel = toolName,
                calledSa = true,
                resolvedIntent = mappedIntent,
                saReason = "$toolName:$queryText",
                failedKnowledge = effectiveKnowledge,
                snippet = errMsg,
                needsHuman = !effectiveKnowledge.ok || !effectiveKnowledge.hasVerifiedData,
                note = CollectedToolNote(
                    toolLabel = TOOL_SMART_ADVISOR,
                    trustLabel = if (effectiveKnowledge.ok) "عدم تطابق أو عدم توفر في المتجر" else "فشل/لا توجد بيانات مؤكدة",
                    query = queryText,
                    reason = "$toolName:$queryText",
                    content = errMsg,
                    ok = false
                )
            )
        }
    }

    private fun buildNativeToolResultJson(k: SmartAdvisorClient.SaKnowledgeResponse): String {
        val parsedProducts = k.toParsedPayload().products
        return buildJsonObject {
            put("ok", JsonPrimitive(k.ok))
            put("has_verified_data", JsonPrimitive(k.hasVerifiedData))
            put("intent", JsonPrimitive(k.intent))
            if (k.storeName.isNotBlank()) put("store_name", JsonPrimitive(k.storeName))
            put("product_not_found", JsonPrimitive(k.productNotFound))
            put("exact_product_matched", JsonPrimitive(k.exactProductMatched))
            k.selectedProductId?.let { put("selected_product_id", JsonPrimitive(it)) }
            if (k.requestedProductName.isNotBlank()) put("requested_product_name", JsonPrimitive(k.requestedProductName))
            if (k.categoryName.isNotBlank()) put("category_name", JsonPrimitive(k.categoryName))
            if (!k.categoryUrl.isNullOrBlank()) put("category_url", JsonPrimitive(k.categoryUrl))
            if (k.categoryPath.isNotBlank()) put("category_path", JsonPrimitive(k.categoryPath))
            if (k.summary.isNotBlank()) put("summary", JsonPrimitive(k.summary))
            if (k.facts.isNotEmpty()) {
                put("facts", buildJsonArray { k.facts.forEach { add(JsonPrimitive(it)) } })
            }
            if (parsedProducts.isNotEmpty()) {
                put("products", buildJsonArray {
                    parsedProducts.forEach { p ->
                        val imgs = p.allValidImageUrls()
                        add(buildJsonObject {
                            p.productId?.let { put("id", JsonPrimitive(it)) }
                            put("name", JsonPrimitive(p.productName))
                            p.price?.let { put("price", JsonPrimitive(it)) }
                            p.currency?.let { put("currency", JsonPrimitive(it)) }
                            p.imageUrl?.let { put("image", JsonPrimitive(it)) }
                            if (imgs.isNotEmpty()) {
                                put("images", buildJsonArray { imgs.forEach { add(JsonPrimitive(it)) } })
                            }
                            p.productUrl?.let { put("url", JsonPrimitive(it)) }
                            p.shortDescription?.let { put("short_description", JsonPrimitive(it)) }
                        })
                    }
                })
            }
            val extraAlts = k.parseAlternatives()
            if (extraAlts.isNotEmpty()) {
                put("alternatives", buildJsonArray {
                    extraAlts.forEach { alt ->
                        add(buildJsonObject {
                            alt.productId?.let { put("id", JsonPrimitive(it)) }
                            put("name", JsonPrimitive(alt.productName))
                            alt.price?.let { put("price", JsonPrimitive(it)) }
                            alt.imageUrl?.let { put("image", JsonPrimitive(it)) }
                            alt.productUrl?.let { put("url", JsonPrimitive(it)) }
                        })
                    }
                })
            }
            if (!k.error.isNullOrBlank()) put("error", JsonPrimitive(k.error))
        }.toString()
    }

    private val toolArgsJsonParser = Json { ignoreUnknownKeys = true }

    companion object {
        const val MAX_TOOL_ROUNDS = 4
        const val TOOL_SMART_ADVISOR = "Smart Advisor"
        const val TOOL_WEBHOOK = "Webhook"

        internal fun checkKnowledgeSkillAllowed(
            capabilities: SmartAdvisorClient.SaCapabilities?,
            resolvedIntent: String
        ): Boolean {
            if (capabilities == null) return true
            if (capabilities.fetchedAtMs <= 0L) return capabilities.knowledgeEnabled
            if (!capabilities.knowledgeEnabled) return false
            return when (resolvedIntent.trim().lowercase()) {
                "product_search", "product_details",
                "category_browse", "category_link",
                "more_products", "product_compare", "product_comparison" -> capabilities.skills.productSearch
                "offers" -> capabilities.skills.offersDiscounts
                "shipping_policy", "returns_policy" -> capabilities.skills.storePolicies
                "store_location" -> capabilities.skills.storeLocation
                else -> true
            }
        }

        internal fun checkAccountActionAllowed(
            capabilities: SmartAdvisorClient.SaCapabilities?,
            action: String
        ): Boolean {
            if (capabilities == null || !capabilities.accountActionsEnabled) return false
            if (capabilities.fetchedAtMs <= 0L) return true
            return when (action.trim().lowercase()) {
                "register" -> capabilities.accountActionsDetail.registration
                "magic_login" -> capabilities.accountActionsDetail.magicLogin
                else -> false
            }
        }

        internal fun formatVerifiedKnowledgeSnippet(k: SmartAdvisorClient.SaKnowledgeResponse): String {
            val parsedProducts = k.toParsedPayload().products
            return buildString {
                if (k.storeName.isNotBlank()) {
                    append("المتجر: ").append(k.storeName).append('\n')
                }
                if (k.categoryPath.isNotBlank()) {
                    append("المسار الهرمي للتصنيف: ").append(k.categoryPath).append('\n')
                } else if (k.categoryName.isNotBlank()) {
                    val catLine = if (k.parentCategoryName.isNotBlank()) {
                        "${k.categoryName} (ضمن ${k.parentCategoryName})"
                    } else {
                        k.categoryName
                    }
                    append("التصنيف المحدد: ").append(catLine).append('\n')
                }
                if (k.clarificationNeeded && k.candidateCategories.isNotEmpty()) {
                    append("يتطلب توضيحاً واحداً بين التصنيفات المحتملة: ")
                        .append(k.candidateCategories.joinToString("، "))
                        .append('\n')
                }
                k.structuredQuestion?.let { q ->
                    append("السؤال المهيكل التالي [").append(q.questionKey)
                        .append(" | input_type=").append(q.inputType)
                    if (q.isDynamic) append(" | dynamic=true")
                    append("]: ").append(q.ask).append('\n')
                    if (q.quickReplies.isNotEmpty()) {
                        append("خيارات الرد السريع: ")
                            .append(q.quickReplies.joinToString(" / ") { opt -> "${opt.label} [${opt.value}]" })
                            .append('\n')
                    }
                }
                if (k.productAvailability.equals("out_of_stock", ignoreCase = true)) {
                    val req = k.requestedProductName.ifBlank { "المنتج المطلوب" }
                    append("تنبيه مهم: المنتج المحدد (").append(req).append(") موجود في المتجر ولكنه منتهي من المخزون حالياً (out_of_stock).\n")
                } else if (k.productNotFound) {
                    val req = k.requestedProductName.ifBlank { "المنتج المطلوب" }
                    append("تنبيه مهم: المنتج المحدد (").append(req).append(") غير متوفر حالياً في المتجر.\n")
                } else if (k.exactProductMatched) {
                    val req = k.requestedProductName.ifBlank { "المنتج المطلوب" }
                    append("تم العثور على المنتج المحدد (").append(req).append(") ومتوفر في المتجر:\n")
                }
                if (k.medicalSafetyApplied) {
                    append("تنبيه سلامة طبية: تجنّب أي نصيحة طبية أو وصفة علاجية، واكتفِ بمعلومات المنتج التجارية العامة.\n")
                }
                if (k.recommendationReason.isNotBlank()) {
                    append("سبب الترشيح: ").append(k.recommendationReason).append('\n')
                }
                if (k.clarifyingQuestion.isNotBlank() && k.structuredQuestion == null) {
                    append("سؤال توضيحي مقترح: ").append(k.clarifyingQuestion).append('\n')
                }
                if (k.summary.isNotBlank()) append(k.summary).append('\n')
                if (k.facts.isNotEmpty()) {
                    k.facts.forEach { append("- ").append(it).append('\n') }
                }
                k.categoryUrl?.takeIf { it.isNotBlank() }?.let { url ->
                    append("رابط التصنيف الموثوق: ").append(url).append('\n')
                }
                if (parsedProducts.isNotEmpty()) {
                    append(
                        if (k.productNotFound || k.productAvailability.equals("out_of_stock", ignoreCase = true)) {
                            "ملخص المنتجات البديلة المتوفرة في القسم:\n"
                        } else {
                            "ملخص المنتجات المؤكدة:\n"
                        }
                    )
                    parsedProducts.take(5).forEachIndexed { idx, p ->
                        append("${idx + 1}. ").append(p.productName)
                        ProductMessage.formatPriceLine(p.price, p.currency)?.let {
                            append(" | السعر: ").append(it)
                        }
                        if (p.alternativeReasons.isNotEmpty()) {
                            append(" | السبب: ").append(p.alternativeReasons.joinToString("، "))
                        }
                        p.productUrl?.let { append(" | الرابط: ").append(it) }
                        append('\n')
                    }
                }
                val extraAlternatives = k.parseAlternatives().filter { alt ->
                    parsedProducts.none { existing ->
                        (existing.productId != null && existing.productId == alt.productId) ||
                            existing.productName.equals(alt.productName, ignoreCase = true)
                    }
                }
                if (extraAlternatives.isNotEmpty()) {
                    append("البدائل المتوفرة المقترحة:\n")
                    extraAlternatives.take(3).forEachIndexed { idx, alt ->
                        append("${idx + 1}. ").append(alt.productName)
                        ProductMessage.formatPriceLine(alt.price, alt.currency)?.let {
                            append(" | السعر: ").append(it)
                        }
                        if (alt.alternativeReasons.isNotEmpty()) {
                            append(" | السبب: ").append(alt.alternativeReasons.joinToString("، "))
                        }
                        alt.productUrl?.let { append(" | الرابط: ").append(it) }
                        append('\n')
                    }
                }
                if (k.itemsJson != "[]" && k.itemsJson.isNotBlank()) {
                    append("بيانات المنتجات الخام (JSON): ").append(k.itemsJson.take(1200))
                }
            }.trim()
        }
    }
}
