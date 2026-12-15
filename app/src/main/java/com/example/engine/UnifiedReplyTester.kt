package com.example.engine

import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.network.smartadvisor.SmartAdvisorClient
import javax.inject.Inject
import javax.inject.Singleton

enum class ReplySourceCategory(val labelAr: String) {
    DRIVING_MODE("وضع القيادة"),
    MENU_REPLY("القائمة التفاعلية"),
    LOCAL_RULE("قاعدة محلية"),
    AI_ENGINE("الذكاء الاصطناعي"),
    WILDCARD_RULE("قاعدة افتراضية (*)"),
    WEBHOOK("خادم Webhook"),
    SMART_ADVISOR("Smart Advisor"),
    POLICY_BLOCKED("محجوب بالسياسة"),
    NO_MATCH("لا يوجد تطابق"),
    ERROR("خطأ في الخادم")
}

data class UnifiedTestResult(
    val matched: Boolean,
    val replyText: String,
    val sourceLabel: String,
    val sourceCategory: ReplySourceCategory,
    val imageUri: String? = null,
    val evaluatedPath: List<String> = emptyList(),
    val latencyMs: Long = 0L,
    val conversationKeyUsed: String = "",
    val matchedRuleKeyword: String = "",
    val usedNewApi: Boolean = false,
    val activeEngineLabel: String = "",
    val switchedToQwen: Boolean = false,
    val calledSmartAdvisor: Boolean = false,
    val calledWebhook: Boolean = false,
    val detectedIntent: String = "",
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
    val stageLatenciesMs: Map<String, Long> = emptyMap(),
    val redactedError: String? = null,
    val responseType: ResponseType = ResponseType.TEXT_MESSAGE,
    val productMessage: ProductMessage? = null,
    val suppressedByUnknownIntent: Boolean = false,
    val processingClassification: MessageProcessingClassification? = null,
    val qualityReport: ReplyQualityReport? = null,
    val products: List<ProductMessage> = emptyList(),
    val categoryUrl: String? = null,
    val categoryName: String = "",
    val categoryPath: String = "",
    val categoryCard: CategoryCardPayload? = null,
    val productNotFound: Boolean = false,
    val requestedProductName: String = "",
    val imageUris: List<String> = emptyList(),
    val cardTemplate: com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig =
        com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig()
)

enum class AiPreviewStatus {
    SUCCESS,
    SUPPRESSED_UNKNOWN_INTENT,
    NOT_CONFIGURED,
    ERROR
}

data class RuleMatchInspection(
    val rule: ReplyRuleEntity,
    val resolvedReplyText: String,
    val templateTitle: String? = null,
    val replyType: String = rule.replyType,
    val imageUri: String? = rule.imageUri,
    val isWildcard: Boolean = false,
    val isNonConclusiveAiAssisted: Boolean = false,
    val isWinner: Boolean = false
)

data class AiReplyPreview(
    val status: AiPreviewStatus,
    val replyText: String = "",
    val engineLabel: String = "",
    val latencyMs: Long = 0L,
    val switchedToFallback: Boolean = false,
    val detectedIntent: String = "",
    val usedRuleContextHint: String = "",
    val calledSmartAdvisor: Boolean = false,
    val calledWebhook: Boolean = false,
    val redactedError: String? = null,
    val aiMasterEnabled: Boolean = false,
    val qualityReport: ReplyQualityReport? = null
)

data class KeywordRulesAiSimulationResult(
    val simulatedMessage: String,
    val isGroup: Boolean,
    val winningRule: RuleMatchInspection?,
    val allMatchedEnabledRules: List<RuleMatchInspection>,
    val disabledMatchingRules: List<ReplyRuleEntity>,
    val aiPreview: AiReplyPreview,
    val totalLatencyMs: Long
)

@Singleton
class UnifiedReplyTester internal constructor(
    private val repository: AutoMateRepository,
    private val menuReplyManager: MenuReplyManager,
    private val aiSettingsPrefs: AiSettingsPrefs,
    private val aiReplyEngine: AIReplyEngine,
    private val secretVault: SecretVault,
    private val serverRepo: ServerConfigRepository,
    private val webhookClient: WebhookClient,
    private val smartAdvisorClient: SmartAdvisorClient,
    private val smartAdvisorPrefs: SmartAdvisorPrefs,
    private val conversationMemoryManager: ConversationMemoryManager? = null,
    private val smartCollaborationCoordinator: SmartCollaborationCoordinator? = null,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val injectedUnifiedService: UnifiedSmartReplyService? = null,
    private val diagnosticLogger: SafeDiagnosticLogger = SafeDiagnosticLogger(secretVault, clockMs)
) {
    @Inject
    constructor(
        repository: AutoMateRepository,
        menuReplyManager: MenuReplyManager,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        conversationMemoryManager: ConversationMemoryManager,
        smartCollaborationCoordinator: SmartCollaborationCoordinator,
        unifiedSmartReplyService: UnifiedSmartReplyService,
        diagnosticLogger: SafeDiagnosticLogger
    ) : this(
        repository = repository,
        menuReplyManager = menuReplyManager,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        clockMs = { System.currentTimeMillis() },
        injectedUnifiedService = unifiedSmartReplyService,
        diagnosticLogger = diagnosticLogger
    )

    internal constructor(
        repository: AutoMateRepository,
        menuReplyManager: MenuReplyManager,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        conversationMemoryManager: ConversationMemoryManager,
        smartCollaborationCoordinator: SmartCollaborationCoordinator,
        unifiedSmartReplyService: UnifiedSmartReplyService
    ) : this(
        repository = repository,
        menuReplyManager = menuReplyManager,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        clockMs = { System.currentTimeMillis() },
        injectedUnifiedService = unifiedSmartReplyService
    )

    internal constructor(
        repository: AutoMateRepository,
        menuReplyManager: MenuReplyManager,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        conversationMemoryManager: ConversationMemoryManager? = null,
        smartCollaborationCoordinator: SmartCollaborationCoordinator? = null,
        clockMs: () -> Long = { System.currentTimeMillis() }
    ) : this(
        repository = repository,
        menuReplyManager = menuReplyManager,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        clockMs = clockMs,
        injectedUnifiedService = null
    )

    internal constructor(
        repository: AutoMateRepository,
        menuReplyManager: MenuReplyManager,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        clockMs: () -> Long
    ) : this(
        repository = repository,
        menuReplyManager = menuReplyManager,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        conversationMemoryManager = null,
        smartCollaborationCoordinator = null,
        clockMs = clockMs,
        injectedUnifiedService = null
    )

    private val unifiedService: UnifiedSmartReplyService by lazy {
        injectedUnifiedService ?: UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = menuReplyManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = smartAdvisorClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = conversationMemoryManager,
            smartCollaborationCoordinator = smartCollaborationCoordinator,
            clockMs = clockMs
        )
    }

    suspend fun evaluate(
        message: String,
        senderName: String = DEFAULT_TEST_SENDER,
        isGroup: Boolean = false,
        conversationKey: String = DEFAULT_TEST_CONVERSATION_KEY,
        phone: String = ""
    ): UnifiedTestResult {
        val now = clockMs()
        val decision = unifiedService.resolve(
            UnifiedSmartReplyService.Request(
                packageName = "com.whatsapp",
                senderName = senderName,
                rawTitle = senderName,
                phone = phone,
                groupName = if (isGroup) "مجموعة تجريبية" else null,
                isGroup = isGroup,
                messageText = message,
                msgKey = "unified-test-$now",
                conversationKeyOverride = conversationKey,
                isSandbox = true,
                checkPolicy = true,
                includeExternalStandalone = true,
                requireLocalActiveWhenCheckingPolicy = false,
                receivedAtMs = now
            )
        )

        if (decision.matched && (decision.usedSmartCollaboration || decision.calledSmartAdvisor || decision.calledWebhook)) {
            if (decision.displayReplyText.isBlank()) {
                diagnosticLogger.logTrace(
                    traceId = decision.traceId.ifBlank { DiagnosticTraceContext.newTraceId() },
                    operationType = "sandbox_ui_render",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.FAILURE,
                    category = DiagnosticCategory.REPLY_ANOMALY,
                    errorCode = "reply_not_displayed_in_ui",
                    engineUsed = decision.activeEngineLabel,
                    fallbackTriggered = decision.switchedToQwen,
                    description = "وصل الرد للتطبيق في بيئة الاختبار ولكن نص العرض كان فارغاً",
                    anomalies = listOf(DiagnosticAnomaly.REPLY_NOT_DISPLAYED_IN_UI)
                )
            } else {
                diagnosticLogger.logTrace(
                    traceId = decision.traceId.ifBlank { DiagnosticTraceContext.newTraceId() },
                    operationType = "sandbox_ui_render",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.STAGE_PIPELINE,
                    engineUsed = decision.activeEngineLabel,
                    fallbackTriggered = decision.switchedToQwen,
                    description = "تم عرض الرد في شاشة اختبار الردود بنجاح",
                    isVerboseStep = true
                )
            }
        }

        return UnifiedTestResult(
            matched = decision.matched,
            replyText = decision.displayReplyText,
            sourceLabel = decision.sourceLabel,
            sourceCategory = decision.sourceCategory,
            imageUri = decision.imageUri,
            evaluatedPath = decision.evaluatedPath,
            latencyMs = decision.latencyMs,
            conversationKeyUsed = decision.conversationKey,
            matchedRuleKeyword = decision.matchedRule?.keyword.orEmpty(),
            usedNewApi = decision.usedNewApi,
            activeEngineLabel = decision.activeEngineLabel,
            switchedToQwen = decision.switchedToQwen,
            calledSmartAdvisor = decision.calledSmartAdvisor,
            calledWebhook = decision.calledWebhook,
            detectedIntent = decision.detectedIntent,
            saToolReason = decision.saToolReason,
            webhookToolReason = decision.webhookToolReason,
            webhookDataSnippet = decision.webhookDataSnippet,
            webhookStatusCode = decision.webhookStatusCode,
            invokedTools = decision.invokedTools,
            toolRoundsUsed = decision.toolRoundsUsed,
            verifiedStoreDataUsed = decision.verifiedStoreDataUsed,
            verifiedDataSnippet = decision.verifiedDataSnippet,
            memoryLoaded = decision.memoryLoaded,
            memoryUpdated = decision.memoryUpdated,
            needsHuman = decision.needsHuman,
            stageLatenciesMs = decision.stageLatenciesMs,
            redactedError = decision.redactedError,
            responseType = decision.responseType,
            productMessage = decision.productMessage,
            suppressedByUnknownIntent = decision.suppressedByUnknownIntent,
            processingClassification = decision.processingClassification,
            qualityReport = decision.qualityReport,
            products = decision.products,
            categoryUrl = decision.categoryUrl,
            categoryName = decision.categoryName,
            categoryPath = decision.categoryPath,
            categoryCard = decision.categoryCard,
            productNotFound = decision.productNotFound,
            requestedProductName = decision.requestedProductName,
            imageUris = decision.imageUris,
            cardTemplate = decision.cardTemplate
        )
    }

    suspend fun evaluateKeywordRulesAndAiPreview(
        message: String,
        senderName: String = DEFAULT_TEST_SENDER,
        isGroup: Boolean = false,
        conversationKey: String = DEFAULT_TEST_CONVERSATION_KEY,
        phone: String = "",
        includeRuleContextInAi: Boolean = false
    ): KeywordRulesAiSimulationResult {
        val totalStartMs = clockMs()
        val cleanMessage = message.trim()
        val allRules = repository.getAllRulesOnce()
            .sortedWith(compareByDescending<ReplyRuleEntity> { it.priority }.thenByDescending { it.createdAt })

        if (cleanMessage.isEmpty()) {
            val aiSettings = aiSettingsPrefs.current()
            return KeywordRulesAiSimulationResult(
                simulatedMessage = "",
                isGroup = isGroup,
                winningRule = null,
                allMatchedEnabledRules = emptyList(),
                disabledMatchingRules = emptyList(),
                aiPreview = AiReplyPreview(
                    status = AiPreviewStatus.ERROR,
                    redactedError = "أدخل رسالة محاكاة غير فارغة لاختبار القواعد ورد الذكاء الاصطناعي.",
                    aiMasterEnabled = aiSettings.enabled
                ),
                totalLatencyMs = 0L
            )
        }

        val enabledRules = allRules.filter { it.isEnabled }
        val disabledMatchingRules = allRules.filter { !it.isEnabled && RuleMatcher.matchesRule(cleanMessage, it) }

        val winningEntity = RuleMatcher.findBestMatch(cleanMessage, enabledRules)
        val incomingMessage = IncomingMessage(
            app = "com.whatsapp",
            sender = senderName,
            senderName = senderName,
            message = cleanMessage,
            phone = phone,
            groupName = if (isGroup) "مجموعة تجريبية" else "",
            isGroup = isGroup,
            notificationId = "rule-ai-sim-$totalStartMs",
            timestamp = totalStartMs
        )

        val matchedEnabledEntities = enabledRules
            .filter { RuleMatcher.matchesRule(cleanMessage, it) }
            .sortedWith(
                compareBy<ReplyRuleEntity> { it.keyword.trim() == "*" }
                    .thenByDescending { it.priority }
                    .thenByDescending { it.createdAt }
            )

        val allInspections = matchedEnabledEntities.map { entity ->
            val resolved = repository.resolveRuleContent(entity)
            val resolvedBody = VariableEngine.resolveTemplate(resolved.replyText, incomingMessage)
            val rawLower = resolved.replyText.lowercase()
            val isNonConclusive = resolved.replyText.isBlank() && resolved.imageUri.isNullOrBlank() ||
                rawLower.contains("[ai]") ||
                rawLower.contains("{{ai_context}}") ||
                rawLower.contains("{{ai_assist}}")
            val cleanBody = when {
                ReplyRuleEntity.isQuickReplyType(resolved.replyType) && resolvedBody.isNotBlank() ->
                    "رد سريع (واتساب للأعمال): ${ReplyRuleEntity.normalizeQuickReplyCommand(resolvedBody)}"
                resolved.replyType == ReplyRuleEntity.REPLY_TYPE_IMAGE && resolvedBody.trim() == "[صورة]" -> ""
                else -> resolvedBody.trim()
            }
            val effectiveImg = if (ReplyRuleEntity.isImageAttachmentType(resolved.replyType)) {
                resolved.imageUri?.takeIf { it.isNotBlank() }
            } else {
                null
            }
            RuleMatchInspection(
                rule = entity,
                resolvedReplyText = cleanBody,
                templateTitle = resolved.templateTitle,
                replyType = resolved.replyType,
                imageUri = effectiveImg,
                isWildcard = entity.keyword.trim() == "*",
                isNonConclusiveAiAssisted = isNonConclusive,
                isWinner = winningEntity?.id == entity.id
            )
        }
        val winningInspection = allInspections.firstOrNull { it.isWinner }

        val aiSettings = aiSettingsPrefs.current()
        val ruleContextHint = buildRuleContextHint(winningInspection, includeRuleContextInAi)
        val aiPreview = runAiPreview(
            cleanMessage = cleanMessage,
            senderName = senderName,
            isGroup = isGroup,
            phone = phone,
            conversationKey = "${conversationKey}:rule_ai_preview",
            aiSettings = aiSettings,
            ruleContextHint = ruleContextHint
        )

        return KeywordRulesAiSimulationResult(
            simulatedMessage = cleanMessage,
            isGroup = isGroup,
            winningRule = winningInspection,
            allMatchedEnabledRules = allInspections,
            disabledMatchingRules = disabledMatchingRules,
            aiPreview = aiPreview,
            totalLatencyMs = (clockMs() - totalStartMs).coerceAtLeast(0L)
        )
    }

    fun isAiEngineConfigured(aiSettings: AiSettingsState = aiSettingsPrefs.current()): Boolean {
        val primaryKey = secretVault.get(AiSettingsPrefs.apiKeyRefFor(aiSettings.provider)).trim()
        val primaryConfigured = when (aiSettings.provider) {
            AIReplyEngine.Provider.OPENAI,
            AIReplyEngine.Provider.GEMINI -> primaryKey.isNotBlank()
            AIReplyEngine.Provider.NEW_API -> primaryKey.isNotBlank() && aiSettings.primaryBaseUrl.isNotBlank()
            AIReplyEngine.Provider.OLLAMA -> aiSettings.primaryBaseUrl.isNotBlank() || aiSettings.ollamaBaseUrl.isNotBlank()
        }
        val fallbackConfigured = aiSettings.fallbackEnabled && (
            aiSettings.ollamaBaseUrl.isNotBlank() ||
                (aiSettings.fallbackUseNewApiGateway &&
                    aiSettings.primaryBaseUrl.isNotBlank() &&
                    secretVault.get(AiSettingsPrefs.KEY_REF_NEW_API).isNotBlank())
            )
        return primaryConfigured || fallbackConfigured
    }

    private suspend fun runAiPreview(
        cleanMessage: String,
        senderName: String,
        isGroup: Boolean,
        phone: String,
        conversationKey: String,
        aiSettings: AiSettingsState,
        ruleContextHint: String
    ): AiReplyPreview {
        if (!isAiEngineConfigured(aiSettings)) {
            return AiReplyPreview(
                status = AiPreviewStatus.NOT_CONFIGURED,
                engineLabel = "${aiSettings.provider.labelAr} (${aiSettings.effectivePrimaryModel()})",
                usedRuleContextHint = ruleContextHint,
                aiMasterEnabled = aiSettings.enabled
            )
        }

        val aiStartMs = clockMs()
        val coordinator = smartCollaborationCoordinator
        if (coordinator != null) {
            val outcome = runCatching {
                coordinator.collaborate(
                    SmartCollaborationCoordinator.CollaborationInput(
                        packageName = "com.whatsapp",
                        senderName = senderName,
                        rawTitle = senderName,
                        phone = phone,
                        groupName = if (isGroup) "مجموعة تجريبية" else null,
                        isGroup = isGroup,
                        messageText = cleanMessage,
                        isSandbox = true,
                        conversationKeyOverride = conversationKey,
                        messageId = "rule-ai-preview-$aiStartMs",
                        keywordContextHint = ruleContextHint
                    )
                )
            }.getOrElse { err ->
                return AiReplyPreview(
                    status = AiPreviewStatus.ERROR,
                    engineLabel = "${aiSettings.provider.labelAr} (${aiSettings.effectivePrimaryModel()})",
                    latencyMs = (clockMs() - aiStartMs).coerceAtLeast(0L),
                    usedRuleContextHint = ruleContextHint,
                    redactedError = SensitiveDataRedactor.scrub(
                        err.localizedMessage ?: "تعذر توليد الرد من محرك الذكاء الاصطناعي",
                        secretVault
                    ),
                    aiMasterEnabled = aiSettings.enabled
                )
            }

            val aiLatency = (clockMs() - aiStartMs).coerceAtLeast(0L)
            if (outcome.suppressedByUnknownIntent) {
                return AiReplyPreview(
                    status = AiPreviewStatus.SUPPRESSED_UNKNOWN_INTENT,
                    engineLabel = outcome.activeEngine.ifBlank { aiSettings.provider.labelAr },
                    latencyMs = aiLatency,
                    switchedToFallback = outcome.switchedToQwen,
                    detectedIntent = outcome.saIntent,
                    usedRuleContextHint = ruleContextHint,
                    redactedError = outcome.redactedError,
                    aiMasterEnabled = aiSettings.enabled
                )
            }
            if (!outcome.replyText.isNullOrBlank()) {
                return AiReplyPreview(
                    status = AiPreviewStatus.SUCCESS,
                    replyText = SensitiveDataRedactor.scrub(outcome.replyText, secretVault),
                    engineLabel = outcome.activeEngine.ifBlank {
                        "${aiSettings.provider.labelAr} (${aiSettings.effectivePrimaryModel()})"
                    },
                    latencyMs = aiLatency,
                    switchedToFallback = outcome.switchedToQwen,
                    detectedIntent = outcome.saIntent,
                    usedRuleContextHint = ruleContextHint,
                    calledSmartAdvisor = outcome.calledSmartAdvisor,
                    calledWebhook = outcome.calledWebhook,
                    redactedError = outcome.redactedError,
                    aiMasterEnabled = aiSettings.enabled,
                    qualityReport = outcome.qualityReport
                )
            }
            return AiReplyPreview(
                status = AiPreviewStatus.ERROR,
                engineLabel = outcome.activeEngine.ifBlank { aiSettings.provider.labelAr },
                latencyMs = aiLatency,
                switchedToFallback = outcome.switchedToQwen,
                usedRuleContextHint = ruleContextHint,
                redactedError = outcome.redactedError ?: "لم يرجع محرك الذكاء الاصطناعي رداً صالحاً.",
                aiMasterEnabled = aiSettings.enabled
            )
        }

        // Direct fallback path when coordinator is not injected (e.g., lightweight tests)
        val systemPrompt = buildString {
            if (aiSettings.systemPrompt.isNotBlank()) {
                append(aiSettings.systemPrompt.trim()).append("\n\n")
            }
            append("ضوابط الرد:\n")
            append("- النبرة: ").append(aiSettings.effectiveToneInstruction()).append('\n')
            append("- الطول: ").append(aiSettings.effectiveLengthInstruction()).append('\n')
            append("- اللغة: ").append(aiSettings.effectiveLanguageInstruction())
            if (ruleContextHint.isNotBlank()) {
                append("\n- سياق القاعدة المطابقة: ").append(ruleContextHint)
            }
        }.trim()

        val config = AIReplyEngine.AIConfig(
            provider = aiSettings.provider,
            apiKey = secretVault.get(AiSettingsPrefs.apiKeyRefFor(aiSettings.provider)),
            model = aiSettings.effectivePrimaryModel(),
            systemPrompt = systemPrompt,
            temperature = aiSettings.temperature,
            maxTokens = aiSettings.maxTokens,
            baseUrl = aiSettings.primaryBaseUrl
        )
        val rawReply = aiReplyEngine.generateReplyWithFallback(
            message = cleanMessage,
            primaryConfig = config,
            context = "المرسل: $senderName"
        )
        val aiLatency = (clockMs() - aiStartMs).coerceAtLeast(0L)
        val finalReply = rawReply?.let {
            val scrubbed = SensitiveDataRedactor.scrub(it, secretVault)
            val formatted = ReplyQualityGuard.formatForWhatsApp(scrubbed)
            AIReplyEngine.enforceToneAndLength(formatted, aiSettings)
        }
        return if (!finalReply.isNullOrBlank()) {
            AiReplyPreview(
                status = AiPreviewStatus.SUCCESS,
                replyText = finalReply,
                engineLabel = "${aiSettings.provider.labelAr} (${aiSettings.effectivePrimaryModel()})",
                latencyMs = aiLatency,
                usedRuleContextHint = ruleContextHint,
                aiMasterEnabled = aiSettings.enabled,
                qualityReport = ReplyQualityAuditor.audit(replyText = finalReply)
            )
        } else {
            AiReplyPreview(
                status = AiPreviewStatus.ERROR,
                engineLabel = "${aiSettings.provider.labelAr} (${aiSettings.effectivePrimaryModel()})",
                latencyMs = aiLatency,
                usedRuleContextHint = ruleContextHint,
                redactedError = "تعذر الحصول على استجابة من محرك الذكاء الاصطناعي",
                aiMasterEnabled = aiSettings.enabled
            )
        }
    }

    private fun buildRuleContextHint(
        winningRule: RuleMatchInspection?,
        includeRuleContextInAi: Boolean
    ): String {
        if (winningRule == null) return ""
        val cleaned = winningRule.resolvedReplyText
            .replace("[AI]", "", ignoreCase = true)
            .replace("{{ai_context}}", "", ignoreCase = true)
            .replace("{{ai_assist}}", "", ignoreCase = true)
            .trim()
        if (winningRule.isNonConclusiveAiAssisted) {
            return cleaned.ifBlank {
                "تمت مطابقة الكلمة المفتاحية (${winningRule.rule.keyword}) للاستعانة بها في صياغة رد الذكاء."
            }
        }
        if (!includeRuleContextInAi) return ""
        return "طابقت الرسالة القاعدة (${winningRule.rule.keyword})، والرد المحلي المقابل لها هو: $cleaned"
    }

    fun resetSession(conversationKey: String = DEFAULT_TEST_CONVERSATION_KEY) {
        menuReplyManager.clearActiveMenu(conversationKey)
        conversationMemoryManager?.clearSandboxConversation(conversationKey)
        conversationMemoryManager?.clearSandboxConversation("${conversationKey}:rule_ai_preview")
        conversationMemoryManager?.clearSandboxConversation(
            ConversationKey.build("com.whatsapp", DEFAULT_TEST_SENDER, isGroup = true, groupName = "مجموعة تجريبية")
        )
        conversationMemoryManager?.clearSandboxConversation(
            ConversationKey.build("com.whatsapp", DEFAULT_TEST_SENDER, isGroup = false)
        )
    }

    companion object {
        const val DEFAULT_TEST_SENDER = "مستخدم الاختبار"
        const val DEFAULT_TEST_CONVERSATION_KEY = "test_unified_reply:default"
    }
}
