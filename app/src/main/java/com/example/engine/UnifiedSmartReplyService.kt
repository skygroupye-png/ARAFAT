package com.example.engine

import com.example.data.local.entity.ContactFilterListType
import com.example.data.local.entity.GroupReplyMode
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.WebhookMode
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ContactFilterMode
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ResolvedRuleContent
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.network.HttpTransport
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class UnifiedSmartReplyService internal constructor(
    private val repository: AutoMateRepository,
    private val menuReplyManager: MenuReplyManager,
    private val aiSettingsPrefs: AiSettingsPrefs,
    private val aiReplyEngine: AIReplyEngine,
    private val secretVault: SecretVault,
    private val serverRepo: ServerConfigRepository?,
    private val webhookClient: WebhookClient?,
    private val smartAdvisorClient: SmartAdvisorClient?,
    private val smartAdvisorPrefs: SmartAdvisorPrefs?,
    private val conversationMemoryManager: ConversationMemoryManager? = null,
    private val smartCollaborationCoordinator: SmartCollaborationCoordinator? = null,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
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
        diagnosticLogger = diagnosticLogger
    )

    data class Request(
        val packageName: String = "com.whatsapp",
        val senderName: String,
        val rawTitle: String = senderName,
        val phone: String = "",
        val groupName: String? = null,
        val isGroup: Boolean = false,
        val messageText: String,
        val msgKey: String = "",
        val conversationKeyOverride: String? = null,
        val isSandbox: Boolean = false,
        val checkPolicy: Boolean = true,
        val includeExternalStandalone: Boolean = true,
        val requireLocalActiveWhenCheckingPolicy: Boolean = false,
        val receivedAtMs: Long = System.currentTimeMillis()
    )

    data class Decision(
        val matched: Boolean,
        val replyText: String = "",
        val displayReplyText: String = replyText,
        val sourceLabel: String = ReplySourceCategory.NO_MATCH.labelAr,
        val sourceCategory: ReplySourceCategory = ReplySourceCategory.NO_MATCH,
        val matchedRule: ReplyRuleEntity? = null,
        val resolvedRuleContent: ResolvedRuleContent? = null,
        val replyType: String = ReplyRuleEntity.REPLY_TYPE_TEXT,
        val imageUri: String? = null,
        val evaluatedPath: List<String> = emptyList(),
        val latencyMs: Long = 0L,
        val conversationKey: String = "",
        val blockedDisabled: Boolean = false,
        val blockedPolicy: Boolean = false,
        val usedSmartCollaboration: Boolean = false,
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
        val products: List<ProductMessage> = emptyList(),
        val fallbackTextReply: String = "",
        val storeName: String = "",
        val suppressedByUnknownIntent: Boolean = false,
        val processingClassification: MessageProcessingClassification? = null,
        val traceId: String = "",
        val qualityReport: ReplyQualityReport? = null,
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

    suspend fun resolve(request: Request): Decision {
        val baseTraceId = DiagnosticTraceContext.newTraceId()
        val decision = resolveInternal(request, baseTraceId)
        val effectiveTraceId = decision.traceId.ifBlank { baseTraceId }
        val withTrace = if (decision.traceId.isBlank()) decision.copy(traceId = effectiveTraceId) else decision
        val finalDecision = if (withTrace.matched && withTrace.qualityReport == null && withTrace.displayReplyText.isNotBlank()) {
            val audited = ReplyQualityAuditor.audit(
                replyText = withTrace.replyText.ifBlank { withTrace.displayReplyText },
                saIntent = withTrace.detectedIntent,
                verifiedStoreDataUsed = withTrace.verifiedStoreDataUsed,
                webhookDataSnippet = withTrace.webhookDataSnippet,
                hasMediaAttachment = !withTrace.imageUri.isNullOrBlank() || withTrace.productMessage != null
            )
            withTrace.copy(qualityReport = audited)
        } else {
            withTrace
        }
        recordStage11ReturnedToApp(request, finalDecision, effectiveTraceId)
        return finalDecision
    }

    private suspend fun resolveInternal(request: Request, requestTraceId: String): Decision {
        val startMs = clockMs()
        val evaluated = mutableListOf<String>()
        val cleanMessage = ExternalReplyQualityGuard.stripFacebookPageSenderPrefix(
            packageName = request.packageName,
            rawMessage = request.messageText
        )
        val effectiveDownstreamMessage = ExternalReplyQualityGuard.stripMetaAdBoilerplate(cleanMessage)
            .ifBlank { cleanMessage }
        val resolvedConvKey = resolveConversationKey(request)

        // 1. Validate message
        if (cleanMessage.isEmpty()) {
            evaluated += "التحقق من الرسالة (فارغة)"
            return Decision(
                matched = false,
                replyText = if (request.isSandbox) "أرسل رسالة غير فارغة لاختبار الرد التلقائي." else "",
                displayReplyText = if (request.isSandbox) "أرسل رسالة غير فارغة لاختبار الرد التلقائي." else "",
                sourceLabel = ReplySourceCategory.NO_MATCH.labelAr,
                sourceCategory = ReplySourceCategory.NO_MATCH,
                evaluatedPath = evaluated,
                conversationKey = resolvedConvKey
            )
        }

        val settings = repository.getCurrentSettings()
        val aiSettings = aiSettingsPrefs.current()
        val serverConfig = serverRepo?.get()
        val webhookEnabled = serverConfig?.isEnabled == true
        val saEnabled = smartAdvisorPrefs?.enabled == true
        val isStandaloneWebhookConfigured = webhookEnabled &&
            (serverConfig?.effectiveWebhookMode() == WebhookMode.STANDALONE_FALLBACK)
        // Phase 1 architectural rule: Webhook (including STANDALONE_FALLBACK) must NOT own customer replies.
        val webhookStandaloneEligible = false
        val saStandaloneEligible = saEnabled

        // 2. Policy & activation checks
        if (request.checkPolicy) {
            if (request.requireLocalActiveWhenCheckingPolicy) {
                val isLocalActive = (settings.isAutoReplyEnabled || settings.isDrivingModeEnabled) &&
                    (request.packageName in settings.enabledPackages)
                if (!isLocalActive) {
                    return Decision(
                        matched = false,
                        blockedDisabled = true,
                        evaluatedPath = evaluated,
                        conversationKey = resolvedConvKey
                    )
                }
                if (!isContactAllowed(request.senderName, settings.contactFilterMode)) {
                    return Decision(
                        matched = false,
                        blockedPolicy = true,
                        evaluatedPath = evaluated,
                        conversationKey = resolvedConvKey,
                        sourceCategory = ReplySourceCategory.POLICY_BLOCKED,
                        sourceLabel = ReplySourceCategory.POLICY_BLOCKED.labelAr
                    )
                }
            }

            if (request.isGroup) {
                evaluated += "سياسة المجموعات"
                val groupMode = serverConfig?.let {
                    runCatching { GroupReplyMode.valueOf(it.sendOnGroup) }.getOrDefault(GroupReplyMode.KEYWORD_ONLY)
                } ?: GroupReplyMode.KEYWORD_ONLY
                val localEnabled = settings.isAutoReplyEnabled || settings.isDrivingModeEnabled
                val groupBlocked = (localEnabled && !settings.replyInGroups) ||
                    (!localEnabled && webhookStandaloneEligible && groupMode == GroupReplyMode.NEVER) ||
                    (!localEnabled && !webhookStandaloneEligible && saStandaloneEligible && !settings.replyInGroups) ||
                    (!localEnabled && isStandaloneWebhookConfigured && !saStandaloneEligible && groupMode == GroupReplyMode.NEVER)
                if (groupBlocked) {
                    return Decision(
                        matched = false,
                        replyText = if (request.isSandbox) "تم تخطي الرسالة: الرد التلقائي في المجموعات معطّل في الإعدادات." else "",
                        displayReplyText = if (request.isSandbox) "تم تخطي الرسالة: الرد التلقائي في المجموعات معطّل في الإعدادات." else "",
                        sourceLabel = ReplySourceCategory.POLICY_BLOCKED.labelAr,
                        sourceCategory = ReplySourceCategory.POLICY_BLOCKED,
                        blockedPolicy = true,
                        evaluatedPath = evaluated,
                        latencyMs = elapsed(startMs),
                        conversationKey = resolvedConvKey
                    )
                }
            }
        }

        // 3. Driving Mode (Sandbox preview only; Phase 1 prohibits local customer replies in live path)
        if (request.isSandbox && settings.isDrivingModeEnabled && settings.drivingModeReplyText.isNotBlank()) {
            evaluated += "وضع القيادة"
            val finalDriving = SensitiveDataRedactor.scrub(settings.drivingModeReplyText.trim(), secretVault)
            return Decision(
                matched = true,
                replyText = finalDriving,
                displayReplyText = finalDriving,
                sourceLabel = ReplySourceCategory.DRIVING_MODE.labelAr,
                sourceCategory = ReplySourceCategory.DRIVING_MODE,
                evaluatedPath = evaluated,
                latencyMs = elapsed(startMs),
                conversationKey = resolvedConvKey
            )
        } else if (!request.isSandbox && settings.isDrivingModeEnabled) {
            evaluated += "تخطي وضع القيادة في المسار الحي (الملكية لـ Smart Advisor)"
        }

        // 4. Interactive Menus (Sandbox preview only; Phase 1 prohibits local menu replies on customer notifications)
        if (request.isSandbox) {
            evaluated += "القوائم التفاعلية"
            val menuKey = resolvedConvKey
            val menuReply = menuReplyManager.processConversationMessage(menuKey, cleanMessage)
            if (!menuReply.isNullOrBlank()) {
                return Decision(
                    matched = true,
                    replyText = menuReply,
                    displayReplyText = menuReply,
                    sourceLabel = ReplySourceCategory.MENU_REPLY.labelAr,
                    sourceCategory = ReplySourceCategory.MENU_REPLY,
                    evaluatedPath = evaluated,
                    latencyMs = elapsed(startMs),
                    conversationKey = resolvedConvKey
                )
            }
        } else {
            evaluated += "تخطي القوائم التفاعلية في المسار الحي (الملكية لـ Smart Advisor)"
        }

        // 5. User Keyword Rules (Sandbox preview only; Phase 1 prohibits local keyword/starter/fixed replies on customer path)
        val enabledRules = if (request.isSandbox && aiSettings.useKeywordRules) {
            repository.getEnabledRulesOnce()
        } else {
            evaluated += if (!request.isSandbox) {
                "تخطي قواعد الكلمات في المسار الحي (الملكية لـ Smart Advisor)"
            } else {
                "تخطي قواعد الكلمات (معطلة)"
            }
            emptyList()
        }
        if (request.isSandbox && aiSettings.useKeywordRules) {
            evaluated += "القواعد المحلية"
            var specificRules = enabledRules.filter { it.keyword.trim() != "*" }
            val smartOrExternalActive = saStandaloneEligible || webhookStandaloneEligible
            var matchedSpecific = RuleMatcher.findBestMatch(cleanMessage, specificRules)
            while (matchedSpecific != null && smartOrExternalActive) {
                val candidateResolved = repository.resolveRuleContent(matchedSpecific)
                if (shouldDeferGenericStarterRule(candidateResolved, cleanMessage)) {
                    evaluated += "تجاوز قاعدة تمهيدية عامة (${matchedSpecific.keyword})"
                    specificRules = specificRules.filter { it.id != matchedSpecific!!.id }
                    matchedSpecific = RuleMatcher.findBestMatch(cleanMessage, specificRules)
                } else {
                    break
                }
            }
            if (matchedSpecific != null) {
                val resolvedRule = repository.resolveRuleContent(matchedSpecific)
                val nonConclusiveHint = extractNonConclusiveRuleHint(matchedSpecific, resolvedRule)
                if (nonConclusiveHint == null) {
                    val variableMsg = buildIncomingMessage(request, cleanMessage)
                    val resolvedText = VariableEngine.resolveTemplate(resolvedRule.replyText, variableMsg)
                    if (resolvedText.isNotBlank() || resolvedRule.imageUri?.isNotBlank() == true) {
                        val isQuickReply = ReplyRuleEntity.isQuickReplyType(resolvedRule.replyType)
                        val hasImage = ReplyRuleEntity.isImageAttachmentType(resolvedRule.replyType) &&
                            !resolvedRule.imageUri.isNullOrBlank()
                        val cleanRuleText = when {
                            isQuickReply -> ReplyRuleEntity.normalizeQuickReplyCommand(resolvedText)
                            resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_IMAGE && resolvedText.trim() == "[صورة]" -> ""
                            else -> resolvedText.trim()
                        }
                        val displayReply = when {
                            isQuickReply -> "رد سريع (واتساب للأعمال): $cleanRuleText"
                            hasImage && resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_IMAGE ->
                                cleanRuleText.ifBlank { "رد بصورة" }
                            hasImage && resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_BOTH ->
                                cleanRuleText.ifBlank { "رد بصورة" }
                            else -> cleanRuleText
                        }
                        val label = buildString {
                            append("قاعدة: ").append(matchedSpecific.keyword)
                            if (!resolvedRule.templateTitle.isNullOrBlank()) {
                                append(" • قالب: ").append(resolvedRule.templateTitle)
                            }
                        }
                        return Decision(
                            matched = true,
                            replyText = cleanRuleText,
                            displayReplyText = displayReply,
                            sourceLabel = label,
                            sourceCategory = ReplySourceCategory.LOCAL_RULE,
                            matchedRule = matchedSpecific,
                            resolvedRuleContent = resolvedRule,
                            replyType = resolvedRule.replyType,
                            imageUri = if (hasImage) resolvedRule.imageUri else null,
                            evaluatedPath = evaluated,
                            latencyMs = elapsed(startMs),
                            conversationKey = resolvedConvKey
                        )
                    }
                } else {
                    evaluated += "قاعدة غير حاسمة (${matchedSpecific.keyword}) ← تحويل للرد الخارجي"
                }
            }
        }

        // 6. Phase 1 architectural boundary: Android AI (SmartCollaborationCoordinator / AIReplyEngine)
        // is strictly for Personal AI tasks and MUST NOT generate WhatsApp/Telegram customer replies.

        // 7. Wildcard Rule "*" (Sandbox preview only when Smart Advisor & Webhook are inactive;
        // Phase 1 prohibits wildcard catch-all replies on live customer notifications)
        if (request.isSandbox && aiSettings.useKeywordRules && !saStandaloneEligible && !webhookStandaloneEligible) {
            val wildcardRules = enabledRules.filter { it.keyword.trim() == "*" }
            val wildcardMatch = RuleMatcher.findBestMatch(cleanMessage, wildcardRules)
            if (wildcardMatch != null) {
                val resolvedRule = repository.resolveRuleContent(wildcardMatch)
                val variableMsg = buildIncomingMessage(request, cleanMessage)
                val resolvedText = VariableEngine.resolveTemplate(resolvedRule.replyText, variableMsg)
                if (resolvedText.isNotBlank() || resolvedRule.imageUri?.isNotBlank() == true) {
                    evaluated += "القاعدة الافتراضية (*)"
                    val isQuickReply = ReplyRuleEntity.isQuickReplyType(resolvedRule.replyType)
                    val hasImage = ReplyRuleEntity.isImageAttachmentType(resolvedRule.replyType) &&
                        !resolvedRule.imageUri.isNullOrBlank()
                    val cleanRuleText = when {
                        isQuickReply -> ReplyRuleEntity.normalizeQuickReplyCommand(resolvedText)
                        resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_IMAGE && resolvedText.trim() == "[صورة]" -> ""
                        else -> resolvedText.trim()
                    }
                    val displayReply = when {
                        isQuickReply -> "رد سريع (واتساب للأعمال): $cleanRuleText"
                        hasImage && resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_IMAGE ->
                            cleanRuleText.ifBlank { "رد بصورة" }
                        hasImage && resolvedRule.replyType == ReplyRuleEntity.REPLY_TYPE_BOTH ->
                            cleanRuleText.ifBlank { "رد بصورة" }
                        else -> cleanRuleText
                    }
                    val label = if (!resolvedRule.templateTitle.isNullOrBlank()) {
                        "${ReplySourceCategory.WILDCARD_RULE.labelAr} • قالب: ${resolvedRule.templateTitle}"
                    } else {
                        ReplySourceCategory.WILDCARD_RULE.labelAr
                    }
                    return Decision(
                        matched = true,
                        replyText = cleanRuleText,
                        displayReplyText = displayReply,
                        sourceLabel = label,
                        sourceCategory = ReplySourceCategory.WILDCARD_RULE,
                        matchedRule = wildcardMatch,
                        resolvedRuleContent = resolvedRule,
                        replyType = resolvedRule.replyType,
                        imageUri = if (hasImage) resolvedRule.imageUri else null,
                        evaluatedPath = evaluated,
                        latencyMs = elapsed(startMs),
                        conversationKey = resolvedConvKey
                    )
                }
            }
        }

        // 8. Standalone Webhook / Standalone Smart Advisor (independent of Personal AI enabled state)
        if (request.includeExternalStandalone) {
            val isWebhookActive = webhookStandaloneEligible && serverConfig != null && webhookClient != null
            val isSaActive = saStandaloneEligible && smartAdvisorClient != null
            if (isWebhookActive || isSaActive) {
                val memCtx = conversationMemoryManager?.recordIncomingUserMessage(
                    conversationKey = resolvedConvKey,
                    packageName = request.packageName,
                    isGroup = request.isGroup,
                    displayName = request.senderName,
                    phone = request.phone,
                    messageText = cleanMessage,
                    contextWindowPairs = aiSettings.contextWindowPairs,
                    isSandbox = request.isSandbox
                )
                val activeSaCtx = conversationMemoryManager?.getActiveKnowledgeContext(resolvedConvKey)
                val activeProduct = memCtx?.lastProductDiscussed.orEmpty()
                val effectiveProductHint = activeProduct.ifBlank {
                    ExternalReplyQualityGuard.extractCleanProductCandidate(cleanMessage)
                }
                val outboundMessage = effectiveDownstreamMessage
                if (isWebhookActive && serverConfig != null && webhookClient != null) {
                    evaluated += "خادم Webhook"
                    val msg = buildIncomingMessage(request, outboundMessage)
                    val isSaEndpoint = SmartAdvisorAuthResolver.isSmartAdvisorUrl(serverConfig.url)
                    val result = webhookClient.send(
                        config = serverConfig,
                        msg = msg,
                        idempotencyKey = if (request.isSandbox) "test-preview-$startMs" else request.msgKey,
                        traceId = requestTraceId
                    )
                    return mapExternalResult(
                        result = result,
                        replyKey = serverConfig.responseReplyKey,
                        successLabel = ReplySourceCategory.WEBHOOK.labelAr,
                        successCategory = ReplySourceCategory.WEBHOOK,
                        isSmartAdvisorEndpoint = isSaEndpoint,
                        userMessage = cleanMessage,
                        activeProduct = effectiveProductHint,
                        followUpKind = ExternalReplyQualityGuard.FollowUpKind.NONE,
                        contextWindowPairs = aiSettings.contextWindowPairs,
                        isSandbox = request.isSandbox,
                        evaluated = evaluated,
                        elapsedMs = elapsed(startMs),
                        conversationKey = resolvedConvKey,
                        traceId = requestTraceId
                    )
                }

                if (isSaActive && smartAdvisorClient != null) {
                    evaluated += "Smart Advisor"
                    val msg = buildIncomingMessage(request, outboundMessage)
                    val shownIds = conversationMemoryManager?.getShownProductIds(resolvedConvKey).orEmpty()
                    val result = smartAdvisorClient.send(
                        msg = msg,
                        idempotencyKey = if (request.isSandbox) "test-preview-$startMs" else request.msgKey,
                        excludeProductIds = shownIds,
                        traceId = requestTraceId,
                        activeContext = activeSaCtx
                    )
                    return mapExternalResult(
                        result = result,
                        replyKey = "reply",
                        successLabel = ReplySourceCategory.SMART_ADVISOR.labelAr,
                        successCategory = ReplySourceCategory.SMART_ADVISOR,
                        isSmartAdvisorEndpoint = true,
                        userMessage = cleanMessage,
                        activeProduct = effectiveProductHint,
                        followUpKind = ExternalReplyQualityGuard.FollowUpKind.NONE,
                        contextWindowPairs = aiSettings.contextWindowPairs,
                        isSandbox = request.isSandbox,
                        evaluated = evaluated,
                        elapsedMs = elapsed(startMs),
                        conversationKey = resolvedConvKey,
                        traceId = requestTraceId
                    )
                }
            }
        }

        val noMatchText = if (request.isSandbox) {
            "لم تطابق الرسالة أي قاعدة أو قائمة أو خدمة ذكية أو خادم نشط حالياً."
        } else {
            ""
        }
        return Decision(
            matched = false,
            replyText = noMatchText,
            displayReplyText = noMatchText,
            sourceLabel = ReplySourceCategory.NO_MATCH.labelAr,
            sourceCategory = ReplySourceCategory.NO_MATCH,
            evaluatedPath = evaluated,
            latencyMs = elapsed(startMs),
            conversationKey = resolvedConvKey,
            traceId = requestTraceId
        )
    }

    suspend fun isContactAllowed(senderName: String, mode: ContactFilterMode): Boolean {
        val normalizedSender = senderName.trim().lowercase()
        return when (mode) {
            ContactFilterMode.ALL -> true
            ContactFilterMode.INCLUDE_ONLY -> {
                val allowed = repository.getContactFiltersByType(ContactFilterListType.INCLUDE)
                allowed.any {
                    val target = it.contactName.trim().lowercase()
                    normalizedSender == target || normalizedSender.contains(target)
                }
            }
            ContactFilterMode.EXCLUDE_LIST -> {
                val excluded = repository.getContactFiltersByType(ContactFilterListType.EXCLUDE)
                excluded.none {
                    val target = it.contactName.trim().lowercase()
                    normalizedSender == target || normalizedSender.contains(target)
                }
            }
        }
    }

    private fun resolveConversationKey(request: Request): String {
        request.conversationKeyOverride?.takeIf { it.isNotBlank() }?.let { override ->
            if (override != UnifiedReplyTester.DEFAULT_TEST_CONVERSATION_KEY) {
                return override
            }
            if (request.isGroup || request.phone.isNotBlank()) {
                return ConversationKey.build(
                    packageName = request.packageName,
                    senderName = request.senderName,
                    phone = request.phone,
                    groupName = if (request.isGroup) request.groupName ?: "مجموعة تجريبية" else request.groupName,
                    isGroup = request.isGroup
                )
            }
            return override
        }
        return ConversationKey.build(
            packageName = request.packageName,
            senderName = request.senderName,
            phone = request.phone,
            groupName = request.groupName,
            isGroup = request.isGroup
        )
    }

    private fun extractNonConclusiveRuleHint(
        rule: ReplyRuleEntity,
        resolved: ResolvedRuleContent
    ): String? {
        val rawText = resolved.replyText.trim()
        val hasImage = ReplyRuleEntity.isImageAttachmentType(resolved.replyType) && !resolved.imageUri.isNullOrBlank()
        if (rawText.isBlank() && !hasImage) {
            return "تمت مطابقة الكلمة المفتاحية (${rule.keyword}) بدون نص رد ثابت."
        }
        val marker = listOf("[AI]", "{{ai_context}}", "{{ai_assist}}")
            .firstOrNull { rawText.contains(it, ignoreCase = true) }
        if (marker != null) {
            val cleaned = rawText
                .replace("[AI]", "", ignoreCase = true)
                .replace("{{ai_context}}", "", ignoreCase = true)
                .replace("{{ai_assist}}", "", ignoreCase = true)
                .trim()
            return cleaned.ifBlank { "تمت مطابقة الكلمة المفتاحية (${rule.keyword}) للاستعانة بها في السياق." }
        }
        return null
    }

    private fun shouldDeferGenericStarterRule(
        resolved: ResolvedRuleContent,
        incomingMessage: String
    ): Boolean {
        val text = resolved.replyText.trim()
        if (text.contains("سأزودك بكافة التفاصيل والأسعار فور تفرغي")) {
            return true
        }
        val strippedFromMeta = ExternalReplyQualityGuard.stripMetaAdBoilerplate(incomingMessage)
        val hasAdditionalIntentAfterMeta = strippedFromMeta != incomingMessage.trim() &&
            strippedFromMeta.isNotBlank()
        val incomingHasSubstance = hasAdditionalIntentAfterMeta ||
            incomingMessage.lines().count { it.isNotBlank() } > 1 ||
            ExternalReplyQualityGuard.extractMeaningfulProductTokens(incomingMessage).isNotEmpty() ||
            ExternalReplyQualityGuard.extractCleanProductCandidate(incomingMessage).isNotBlank() ||
            ExternalReplyQualityGuard.isCurrencyQuestion(incomingMessage) ||
            ExternalReplyQualityGuard.isReturnPolicyQuestion(incomingMessage) ||
            incomingMessage.contains("بكم") ||
            incomingMessage.contains("سعر") ||
            incomingMessage.contains("متوفر") ||
            incomingMessage.contains("عندكم") ||
            incomingMessage.contains("صورة") ||
            incomingMessage.contains("صوره") ||
            incomingMessage.contains("صوؤ") ||
            incomingMessage.contains("معلومات") ||
            incomingMessage.contains("تفاصيل") ||
            incomingMessage.contains("مقاس") ||
            incomingMessage.contains("عنوان") ||
            incomingMessage.contains("موقع") ||
            incomingMessage.contains("فين") ||
            incomingMessage.contains("وين") ||
            incomingMessage.contains("توصيل") ||
            incomingMessage.contains("شحن") ||
            incomingMessage.contains("عرض") ||
            incomingMessage.contains("خصم") ||
            incomingMessage.contains("؟") ||
            incomingMessage.contains("?") ||
            incomingMessage.contains("información", ignoreCase = true) ||
            incomingMessage.contains("informacion", ignoreCase = true)

        if (!incomingHasSubstance) {
            return false
        }
        if (text.contains("أنا مشغول حالياً وسأرد عليك في أقرب وقت")) {
            return true
        }

        // Defer pure generic greeting/welcome/color-prompt rules when customer already asks a specific question/product
        val hasSpecificInfoInRule = text.contains("http://", ignoreCase = true) ||
            text.contains("https://", ignoreCase = true) ||
            text.any { it.isDigit() }
        if (hasSpecificInfoInRule || text.length > 180) {
            return false
        }
        val normReply = ExternalReplyQualityGuard.normalizeArabic(text)
        val isGenericGreetingReply = listOf(
            "وعليكم السلام",
            "تفضلوا نحن تحت خدمتكم",
            "تحت خدمتكم",
            "اهلا بك",
            "اهلا وسهلا",
            "مرحبا بك",
            "كيف يمكنني مساعدتك",
            "كيف نقدر نساعدك",
            "حياك الله",
            "اختر اللون",
            "جاهزين للتجهيز"
        ).any { normReply.contains(ExternalReplyQualityGuard.normalizeArabic(it)) }
        return isGenericGreetingReply || hasAdditionalIntentAfterMeta
    }

    private fun buildDirectAiSystemPrompt(
        aiSettings: AiSettingsState,
        keywordContextHint: String
    ): String {
        return buildString {
            if (aiSettings.systemPrompt.isNotBlank()) {
                append(aiSettings.systemPrompt.trim()).append("\n\n")
            }
            append("ضوابط الرد:\n")
            append("- النبرة: ").append(aiSettings.effectiveToneInstruction()).append('\n')
            append("- الطول: ").append(aiSettings.effectiveLengthInstruction()).append('\n')
            append("- اللغة: ").append(aiSettings.effectiveLanguageInstruction())
            if (keywordContextHint.isNotBlank()) {
                append("\n- تلميح قاعدة الكلمات المفتاحية: ").append(keywordContextHint)
            }
        }.trim()
    }

    private fun buildIncomingMessage(request: Request, cleanMessage: String): IncomingMessage {
        return IncomingMessage(
            app = request.packageName,
            sender = request.senderName,
            senderName = request.senderName,
            message = cleanMessage,
            phone = request.phone,
            groupName = request.groupName.orEmpty(),
            isGroup = request.isGroup,
            notificationId = request.msgKey.ifBlank { "unified-${request.receivedAtMs}" },
            timestamp = request.receivedAtMs
        )
    }

    private suspend fun mapExternalResult(
        result: HttpTransport.Result,
        replyKey: String,
        successLabel: String,
        successCategory: ReplySourceCategory,
        isSmartAdvisorEndpoint: Boolean,
        userMessage: String,
        activeProduct: String,
        followUpKind: ExternalReplyQualityGuard.FollowUpKind,
        contextWindowPairs: Int,
        isSandbox: Boolean,
        evaluated: List<String>,
        elapsedMs: Long,
        conversationKey: String,
        traceId: String
    ): Decision {
        return when (result) {
            is HttpTransport.Result.Success -> {
                if (successCategory == ReplySourceCategory.SMART_ADVISOR || isSmartAdvisorEndpoint) {
                    val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(
                        body = result.body,
                        preferredReplyKey = replyKey
                    )
                    if (parsed != null) {
                        val isProductImageCandidate = parsed.responseType == ResponseType.PRODUCT_IMAGE &&
                            parsed.selectedProduct?.canSendAsImage() == true
                        val isCatImageCandidate = !isProductImageCandidate &&
                            parsed.categoryCard?.canSendAsImage() == true &&
                            (parsed.responseType == ResponseType.CATEGORY_LINK || parsed.productNotFound)
                        val candidateRawText = when {
                            isProductImageCandidate && parsed.selectedProduct != null ->
                                parsed.selectedProduct.buildCaption()
                            isCatImageCandidate ->
                                parsed.replyText.ifBlank { parsed.categoryCard?.buildCaption(parsed.storeName).orEmpty() }
                            else -> parsed.replyText
                        }
                        val guarded = if (isSandbox) {
                            ExternalReplyQualityGuard.guardExternalPayload(
                                userMessage = userMessage,
                                activeProduct = activeProduct,
                                followUpKind = followUpKind,
                                rawReplyText = candidateRawText,
                                parsedPayload = parsed
                            )
                        } else {
                            val inspection = ExternalReplyQualityGuard.inspectExternalPayload(
                                userMessage = userMessage,
                                activeProduct = activeProduct,
                                rawReplyText = candidateRawText,
                                parsedPayload = parsed
                            )
                            if (!inspection.isValid) {
                                logExternalInspectionWarning(traceId, inspection)
                            }
                            ExternalReplyQualityGuard.ExternalPayloadEvaluation(
                                replyText = candidateRawText,
                                suppressedProductCard = false,
                                suppressedCategoryCard = false,
                                repairReason = inspection.anomalyReason
                            )
                        }
                        if (!guarded.suppressedProductCard && !guarded.suppressedCategoryCard) {
                            val shownIds = parsed.products.mapNotNull { it.productId }
                            if (shownIds.isNotEmpty()) {
                                conversationMemoryManager?.recordShownProductIds(conversationKey, shownIds)
                            }
                            parsed.activeContext?.let { ctx ->
                                conversationMemoryManager?.recordActiveKnowledgeContext(conversationKey, ctx)
                            }
                        }

                        if (!guarded.suppressedProductCard && isProductImageCandidate && parsed.selectedProduct != null) {
                            val currentAiSettings = aiSettingsPrefs.current()
                            val scrubbedCaption = SensitiveDataRedactor.scrub(
                                parsed.selectedProduct.buildCaption(),
                                secretVault
                            )
                            val caption = if (isSandbox) {
                                AiReplyTemplateFormatter.applyTemplates(scrubbedCaption, currentAiSettings)
                            } else {
                                scrubbedCaption
                            }
                            val scrubbedFallback = SensitiveDataRedactor.scrub(
                                parsed.replyText.ifBlank { parsed.selectedProduct.buildTextFallbackReply() },
                                secretVault
                            )
                            val fallbackText = if (isSandbox) {
                                AiReplyTemplateFormatter.applyTemplates(scrubbedFallback, currentAiSettings)
                            } else {
                                scrubbedFallback
                            }
                            if (isSandbox) {
                                conversationMemoryManager?.commitAssistantTurnImmediately(
                                    conversationKey = conversationKey,
                                    assistantReply = caption,
                                    contextWindowPairs = contextWindowPairs,
                                    productOverride = activeProduct,
                                    isSandbox = true
                                )
                            }
                            return Decision(
                                matched = true,
                                replyText = caption,
                                displayReplyText = "[صورة منتج]\n$caption",
                                sourceLabel = successLabel,
                                sourceCategory = successCategory,
                                replyType = ReplyRuleEntity.REPLY_TYPE_BOTH,
                                imageUri = parsed.selectedProduct.imageUrl,
                                evaluatedPath = evaluated,
                                latencyMs = elapsedMs,
                                conversationKey = conversationKey,
                                calledSmartAdvisor = successCategory == ReplySourceCategory.SMART_ADVISOR,
                                calledWebhook = successCategory == ReplySourceCategory.WEBHOOK,
                                detectedIntent = parsed.intent,
                                responseType = ResponseType.PRODUCT_IMAGE,
                                productMessage = parsed.selectedProduct,
                                products = parsed.products,
                                fallbackTextReply = fallbackText,
                                storeName = parsed.storeName,
                                traceId = traceId,
                                categoryUrl = parsed.categoryUrl,
                                categoryName = parsed.categoryName,
                                categoryPath = parsed.categoryPath,
                                categoryCard = parsed.categoryCard,
                                productNotFound = parsed.productNotFound,
                                requestedProductName = parsed.requestedProductName,
                                imageUris = parsed.selectedProduct.allValidImageUrls()
                            )
                        }
                        val isCatImageCard = !guarded.suppressedCategoryCard && isCatImageCandidate
                        val resolvedSkillText = guarded.replyText.ifBlank {
                            if (isCatImageCard) parsed.categoryCard?.buildCaption(parsed.storeName).orEmpty() else ""
                        }
                        if (resolvedSkillText.isNotBlank()) {
                            val scrubbedRaw = SensitiveDataRedactor.scrub(resolvedSkillText, secretVault)
                            val scrubbed = if (isSandbox) {
                                AiReplyTemplateFormatter.applyTemplates(scrubbedRaw, aiSettingsPrefs.current())
                            } else {
                                scrubbedRaw
                            }
                            if (isSandbox) {
                                conversationMemoryManager?.commitAssistantTurnImmediately(
                                    conversationKey = conversationKey,
                                    assistantReply = scrubbed,
                                    contextWindowPairs = contextWindowPairs,
                                    productOverride = activeProduct,
                                    isSandbox = true
                                )
                            }
                            return Decision(
                                matched = true,
                                replyText = scrubbed,
                                displayReplyText = if (isCatImageCard) "[صورة تصنيف]\n$scrubbed" else scrubbed,
                                sourceLabel = successLabel,
                                sourceCategory = successCategory,
                                replyType = if (isCatImageCard) ReplyRuleEntity.REPLY_TYPE_BOTH else ReplyRuleEntity.REPLY_TYPE_TEXT,
                                imageUri = if (isCatImageCard) parsed.categoryCard?.imageUrl else null,
                                evaluatedPath = evaluated,
                                latencyMs = elapsedMs,
                                conversationKey = conversationKey,
                                calledSmartAdvisor = successCategory == ReplySourceCategory.SMART_ADVISOR,
                                calledWebhook = successCategory == ReplySourceCategory.WEBHOOK,
                                detectedIntent = parsed.intent,
                                responseType = if (guarded.suppressedCategoryCard || guarded.suppressedProductCard) ResponseType.TEXT_MESSAGE else parsed.responseType,
                                products = if (guarded.suppressedProductCard || guarded.suppressedCategoryCard) emptyList() else parsed.products,
                                fallbackTextReply = scrubbed,
                                storeName = parsed.storeName,
                                traceId = traceId,
                                categoryUrl = if (guarded.suppressedCategoryCard) null else parsed.categoryUrl,
                                categoryName = if (guarded.suppressedCategoryCard) "" else parsed.categoryName,
                                categoryPath = if (guarded.suppressedCategoryCard) "" else parsed.categoryPath,
                                categoryCard = if (guarded.suppressedCategoryCard) null else parsed.categoryCard,
                                productNotFound = parsed.productNotFound,
                                requestedProductName = parsed.requestedProductName
                            )
                        }
                    }
                }

                val reply = VariableEngine.extractReply(result.body, replyKey)
                if (!reply.isNullOrBlank()) {
                    val guarded = if (isSandbox) {
                        ExternalReplyQualityGuard.guardExternalPayload(
                            userMessage = userMessage,
                            activeProduct = activeProduct,
                            followUpKind = followUpKind,
                            rawReplyText = reply,
                            parsedPayload = null
                        )
                    } else {
                        val inspection = ExternalReplyQualityGuard.inspectExternalPayload(
                            userMessage = userMessage,
                            activeProduct = activeProduct,
                            rawReplyText = reply,
                            parsedPayload = null
                        )
                        if (!inspection.isValid) {
                            logExternalInspectionWarning(traceId, inspection)
                        }
                        ExternalReplyQualityGuard.ExternalPayloadEvaluation(
                            replyText = reply,
                            suppressedProductCard = false,
                            suppressedCategoryCard = false,
                            repairReason = inspection.anomalyReason
                        )
                    }
                    val scrubbedRaw = SensitiveDataRedactor.scrub(guarded.replyText, secretVault)
                    val scrubbed = if (isSandbox) {
                        AiReplyTemplateFormatter.applyTemplates(scrubbedRaw, aiSettingsPrefs.current())
                    } else {
                        scrubbedRaw
                    }
                    if (isSandbox) {
                        conversationMemoryManager?.commitAssistantTurnImmediately(
                            conversationKey = conversationKey,
                            assistantReply = scrubbed,
                            contextWindowPairs = contextWindowPairs,
                            productOverride = activeProduct,
                            isSandbox = true
                        )
                    }
                    Decision(
                        matched = true,
                        replyText = scrubbed,
                        displayReplyText = scrubbed,
                        sourceLabel = successLabel,
                        sourceCategory = successCategory,
                        evaluatedPath = evaluated,
                        latencyMs = elapsedMs,
                        conversationKey = conversationKey,
                        calledWebhook = successCategory == ReplySourceCategory.WEBHOOK,
                        calledSmartAdvisor = successCategory == ReplySourceCategory.SMART_ADVISOR,
                        traceId = traceId
                    )
                } else {
                    val msg = "استجاب الخادم بنجاح ولكن حقل الرد ($replyKey) فارغ."
                    Decision(
                        matched = false,
                        replyText = msg,
                        displayReplyText = msg,
                        sourceLabel = ReplySourceCategory.NO_MATCH.labelAr,
                        sourceCategory = ReplySourceCategory.NO_MATCH,
                        evaluatedPath = evaluated,
                        latencyMs = elapsedMs,
                        conversationKey = conversationKey,
                        processingClassification = MessageProcessingClassification(
                            status = MessageProcessingStatus.INVALID_RESPONSE,
                            source = successLabel,
                            failureReason = "empty_external_response"
                        ),
                        traceId = traceId
                    )
                }
            }
            is HttpTransport.Result.Conflict -> {
                val msg = "تعارض من الخادم (HTTP 409): الطلب قيد المعالجة مسبقاً."
                Decision(
                    matched = false,
                    replyText = msg,
                    displayReplyText = msg,
                    sourceLabel = ReplySourceCategory.ERROR.labelAr,
                    sourceCategory = ReplySourceCategory.ERROR,
                    evaluatedPath = evaluated,
                    latencyMs = elapsedMs,
                    conversationKey = conversationKey,
                    processingClassification = MessageProcessingClassification(
                        status = MessageProcessingStatus.SERVICE_ERROR,
                        source = successLabel,
                        failureReason = "http_409_conflict"
                    ),
                    traceId = traceId
                )
            }
            is HttpTransport.Result.Failure -> {
                val safeErr = SensitiveDataRedactor.scrub(result.error, secretVault)
                val msg = "تعذر الرد من الخادم: $safeErr"
                val isTimeout = result.code == 408 || result.code == 504 ||
                    safeErr.contains("timeout", ignoreCase = true) ||
                    safeErr.contains("timed out", ignoreCase = true) ||
                    safeErr.contains("مهلة", ignoreCase = true)
                Decision(
                    matched = false,
                    replyText = msg,
                    displayReplyText = msg,
                    sourceLabel = ReplySourceCategory.ERROR.labelAr,
                    sourceCategory = ReplySourceCategory.ERROR,
                    evaluatedPath = evaluated,
                    latencyMs = elapsedMs,
                    conversationKey = conversationKey,
                    redactedError = safeErr,
                    processingClassification = MessageProcessingClassification(
                        status = if (isTimeout) MessageProcessingStatus.TIMEOUT else MessageProcessingStatus.SERVICE_ERROR,
                        source = successLabel,
                        failureReason = safeErr
                    ),
                    traceId = traceId
                )
            }
        }
    }

    private fun recordStage11ReturnedToApp(request: Request, decision: Decision, traceId: String) {
        if (!decision.usedSmartCollaboration && !decision.calledSmartAdvisor && !decision.calledWebhook && decision.sourceCategory != ReplySourceCategory.ERROR) {
            return
        }
        val anomalies = mutableListOf<DiagnosticAnomaly>()
        val isEmptyMatchedReply = decision.matched && decision.replyText.isBlank() && decision.imageUri.isNullOrBlank()
        if (isEmptyMatchedReply || decision.processingClassification?.failureReason == "empty_external_response") {
            anomalies += DiagnosticAnomaly.EMPTY_REPLY
        }
        val outcome = when {
            decision.sourceCategory == ReplySourceCategory.ERROR -> DiagnosticOutcome.FAILURE
            isEmptyMatchedReply -> DiagnosticOutcome.FAILURE
            decision.suppressedByUnknownIntent -> DiagnosticOutcome.UNKNOWN
            decision.matched -> DiagnosticOutcome.SUCCESS
            else -> DiagnosticOutcome.UNKNOWN
        }
        val category = when {
            anomalies.isNotEmpty() -> DiagnosticCategory.REPLY_ANOMALY
            decision.sourceCategory == ReplySourceCategory.ERROR -> DiagnosticCategory.NETWORK_HTTP
            else -> DiagnosticCategory.STAGE_PIPELINE
        }
        diagnosticLogger.logTrace(
            traceId = traceId,
            operationType = if (request.isSandbox) "sandbox_reply_resolution" else "live_reply_resolution",
            stage = DiagnosticStage.STAGE_11_REPLY_RETURNED_TO_APP,
            outcome = outcome,
            category = category,
            latencyMs = decision.latencyMs,
            errorCode = decision.processingClassification?.status?.name?.lowercase().orEmpty(),
            description = when {
                decision.matched -> "تم إرجاع الرد إلى التطبيق بنجاح (${decision.sourceCategory.name})"
                decision.suppressedByUnknownIntent -> "عاد القرار بكتم الرد لعدم فهم الرسالة"
                !decision.redactedError.isNullOrBlank() -> decision.redactedError
                else -> "عاد التقييم بدون رد مطابق"
            },
            engineUsed = decision.activeEngineLabel,
            fallbackTriggered = decision.switchedToQwen,
            anomalies = anomalies,
            isVerboseStep = outcome == DiagnosticOutcome.SUCCESS && anomalies.isEmpty()
        )
    }

    private fun logExternalInspectionWarning(
        traceId: String,
        inspection: ExternalReplyQualityGuard.ExternalPayloadInspection
    ) {
        val anomalies = buildList {
            if (inspection.anomalyReason == "blocked_irrelevant_search_results" ||
                inspection.anomalyReason == "repaired_currency_question_reply" ||
                inspection.anomalyReason == "repaired_return_policy_reply" ||
                inspection.anomalyReason == "blocked_soap_dish_mismatch"
            ) {
                add(DiagnosticAnomaly.REPLY_QUESTION_MISMATCH)
            } else {
                add(DiagnosticAnomaly.INVALID_REPLY)
            }
        }
        diagnosticLogger.logTrace(
            traceId = traceId,
            operationType = "external_reply_quality_audit",
            stage = DiagnosticStage.STAGE_10_REPLY_COMPOSED,
            outcome = DiagnosticOutcome.UNKNOWN,
            category = DiagnosticCategory.REPLY_ANOMALY,
            errorCode = inspection.anomalyReason,
            description = "تم رصد ملاحظة جودة على رد WordPress وتمرير الرد الأصلي كما هو: ${inspection.warnings.joinToString(", ")}",
            anomalies = anomalies
        )
    }

    private fun elapsed(startMs: Long): Long = (clockMs() - startMs).coerceAtLeast(0L)
}
