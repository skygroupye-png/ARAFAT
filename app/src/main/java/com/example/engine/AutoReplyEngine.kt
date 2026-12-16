package com.example.engine

import android.app.Notification
import android.app.PendingIntent
import android.util.Log
import com.example.data.local.entity.ContactFilterListType
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.ContactFilterMode
import com.example.data.repository.AutoMateRepository
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.service.AutoReplyAccessibilityService
import com.example.worker.FollowUpScheduler
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import javax.inject.Inject
import javax.inject.Singleton

data class IncomingNotificationMessage(
    val packageName: String,
    val senderName: String,
    val messageText: String,
    val isGroup: Boolean,
    val replyAction: Notification.Action?,
    val contentIntent: PendingIntent?,
    val receivedAtMs: Long = System.currentTimeMillis(),
    val msgKey: String = "",
    val directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
    val contentSendInvoker: ((PendingIntent) -> Unit)? = null,
    val rawTitle: String = senderName,
    val phone: String = "",
    val groupName: String? = null,
    val onPreDispatchEcho: ((String) -> Unit)? = null
)

sealed class LocalOutcome {
    data class Handled(
        val deliveryMethod: String,
        val replyText: String,
        val isHandoff: Boolean = false
    ) : LocalOutcome()
    data object NoMatch : LocalOutcome()
    data object BlockedDisabled : LocalOutcome()
    data object BlockedPolicy : LocalOutcome()
    data object BlockedCooldown : LocalOutcome()
    data class BlockedHandoffPause(val reason: String) : LocalOutcome()
    data object BlockedRate : LocalOutcome()
    data class SendFailedConfirmed(val error: String) : LocalOutcome()
    data class SendDeliveryUnknown(val error: String) : LocalOutcome()
    data class SuppressedUnunderstood(
        val reason: String = "",
        val statusLabel: String = "UNKNOWN_INTENT"
    ) : LocalOutcome()
}

@Singleton
class AutoReplyEngine internal constructor(
    private val repository: AutoMateRepository,
    private val pendingReplyCoordinator: PendingReplyCoordinator,
    private val menuReplyManager: MenuReplyManager,
    private val followUpScheduler: FollowUpScheduler,
    private val aiSettingsPrefs: AiSettingsPrefs,
    private val aiReplyEngine: AIReplyEngine,
    private val secretVault: SecretVault,
    private val replyDispatcher: ReplyDispatcher,
    private val conversationMemoryManager: ConversationMemoryManager? = null,
    private val smartCollaborationCoordinator: SmartCollaborationCoordinator? = null,
    private val injectedUnifiedService: UnifiedSmartReplyService? = null,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val diagnosticLogger: SafeDiagnosticLogger = SafeDiagnosticLogger(secretVault, clockMs),
    private val humanHandoffPauseManager: HumanHandoffPauseManager? = null,
    private val humanManualReplyPauseManager: HumanManualReplyPauseManager? = null
) {
    @Inject
    constructor(
        repository: AutoMateRepository,
        pendingReplyCoordinator: PendingReplyCoordinator,
        menuReplyManager: MenuReplyManager,
        followUpScheduler: FollowUpScheduler,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        replyDispatcher: ReplyDispatcher,
        conversationMemoryManager: ConversationMemoryManager,
        smartCollaborationCoordinator: SmartCollaborationCoordinator,
        unifiedSmartReplyService: UnifiedSmartReplyService,
        diagnosticLogger: SafeDiagnosticLogger,
        humanHandoffPauseManager: HumanHandoffPauseManager,
        humanManualReplyPauseManager: HumanManualReplyPauseManager
    ) : this(
        repository = repository,
        pendingReplyCoordinator = pendingReplyCoordinator,
        menuReplyManager = menuReplyManager,
        followUpScheduler = followUpScheduler,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        replyDispatcher = replyDispatcher,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        injectedUnifiedService = unifiedSmartReplyService,
        clockMs = { System.currentTimeMillis() },
        diagnosticLogger = diagnosticLogger,
        humanHandoffPauseManager = humanHandoffPauseManager,
        humanManualReplyPauseManager = humanManualReplyPauseManager
    )

    constructor(
        repository: AutoMateRepository,
        pendingReplyCoordinator: PendingReplyCoordinator,
        menuReplyManager: MenuReplyManager,
        followUpScheduler: FollowUpScheduler,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        replyDispatcher: ReplyDispatcher,
        conversationMemoryManager: ConversationMemoryManager,
        smartCollaborationCoordinator: SmartCollaborationCoordinator,
        unifiedSmartReplyService: UnifiedSmartReplyService
    ) : this(
        repository = repository,
        pendingReplyCoordinator = pendingReplyCoordinator,
        menuReplyManager = menuReplyManager,
        followUpScheduler = followUpScheduler,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        replyDispatcher = replyDispatcher,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        injectedUnifiedService = unifiedSmartReplyService,
        clockMs = { System.currentTimeMillis() }
    )

    constructor(
        repository: AutoMateRepository,
        pendingReplyCoordinator: PendingReplyCoordinator,
        menuReplyManager: MenuReplyManager,
        followUpScheduler: FollowUpScheduler,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        replyDispatcher: ReplyDispatcher,
        conversationMemoryManager: ConversationMemoryManager? = null,
        smartCollaborationCoordinator: SmartCollaborationCoordinator? = null
    ) : this(
        repository = repository,
        pendingReplyCoordinator = pendingReplyCoordinator,
        menuReplyManager = menuReplyManager,
        followUpScheduler = followUpScheduler,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        replyDispatcher = replyDispatcher,
        conversationMemoryManager = conversationMemoryManager,
        smartCollaborationCoordinator = smartCollaborationCoordinator,
        injectedUnifiedService = null
    )

    constructor(
        repository: AutoMateRepository,
        pendingReplyCoordinator: PendingReplyCoordinator,
        menuReplyManager: MenuReplyManager,
        followUpScheduler: FollowUpScheduler,
        aiSettingsPrefs: AiSettingsPrefs,
        aiReplyEngine: AIReplyEngine,
        secretVault: SecretVault,
        replyDispatcher: ReplyDispatcher
    ) : this(
        repository = repository,
        pendingReplyCoordinator = pendingReplyCoordinator,
        menuReplyManager = menuReplyManager,
        followUpScheduler = followUpScheduler,
        aiSettingsPrefs = aiSettingsPrefs,
        aiReplyEngine = aiReplyEngine,
        secretVault = secretVault,
        replyDispatcher = replyDispatcher,
        conversationMemoryManager = null,
        smartCollaborationCoordinator = null,
        injectedUnifiedService = null
    )

    private val unifiedService: UnifiedSmartReplyService by lazy {
        injectedUnifiedService ?: UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = menuReplyManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = secretVault,
            serverRepo = null,
            webhookClient = null,
            smartAdvisorClient = null,
            smartAdvisorPrefs = null,
            conversationMemoryManager = conversationMemoryManager,
            smartCollaborationCoordinator = smartCollaborationCoordinator,
            clockMs = clockMs,
            diagnosticLogger = diagnosticLogger
        )
    }

    private val engineScope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private val conversationGuardState = ConversationGuardState()

    fun onNotificationReceived(incoming: IncomingNotificationMessage) {
        engineScope.launch {
            runCatching {
                processIncomingMessage(incoming)
            }.onFailure { err ->
                Log.e(TAG, "Failed processing incoming message", err)
            }
        }
    }

    suspend fun processIncomingMessage(
        incoming: IncomingNotificationMessage,
        skipPreChecks: Boolean = false
    ): LocalOutcome {
        val settings = repository.getCurrentSettings()
        val isLocalActive = (settings.isAutoReplyEnabled || settings.isDrivingModeEnabled) &&
            (incoming.packageName in settings.enabledPackages)
        val aiSettings = aiSettingsPrefs.current()

        val senderKey = "${incoming.packageName}:${incoming.senderName.trim().lowercase()}"
        val conversationKey = ConversationKey.build(
            packageName = incoming.packageName,
            senderName = incoming.senderName,
            phone = incoming.phone,
            groupName = incoming.groupName,
            isGroup = incoming.isGroup
        )
        val now = clockMs()

        if (!skipPreChecks) {
            if (!isLocalActive) {
                return LocalOutcome.BlockedDisabled
            }
            if (incoming.isGroup && !settings.replyInGroups) return LocalOutcome.BlockedPolicy
            if (!isContactAllowed(incoming.senderName, settings.contactFilterMode)) {
                return LocalOutcome.BlockedPolicy
            }

            val cooldownMs = settings.cooldownMinutes * 60_000L
            val inCooldown = conversationGuardState.isCooldownActive(
                convKey = conversationKey,
                legacyConvKey = senderKey,
                nowMs = now,
                cooldownMs = cooldownMs,
                fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
            )
            if (inCooldown) {
                return LocalOutcome.BlockedCooldown
            }

            val handoffPause = humanHandoffPauseManager?.evaluateIncomingMessage(
                convKey = conversationKey,
                legacyConvKey = senderKey,
                incomingText = incoming.messageText,
                settings = aiSettings,
                nowMs = now,
                fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
            )
            if (handoffPause?.shouldSkip == true) {
                return LocalOutcome.BlockedHandoffPause(handoffPause.reason)
            }

            val manualFreeze = humanManualReplyPauseManager?.isFrozen(
                convKey = conversationKey,
                settings = aiSettings,
                nowMs = now
            )
            if (manualFreeze?.isFrozen == true) {
                return LocalOutcome.BlockedHandoffPause(manualFreeze.reason)
            }
        } else if (!isLocalActive) {
            // Local auto-reply is off while an external Smart Advisor / webhook path may still be active
            return LocalOutcome.NoMatch
        }

        val decision = unifiedService.resolve(
            UnifiedSmartReplyService.Request(
                packageName = incoming.packageName,
                senderName = incoming.senderName,
                rawTitle = incoming.rawTitle,
                phone = incoming.phone,
                groupName = incoming.groupName,
                isGroup = incoming.isGroup,
                messageText = incoming.messageText,
                msgKey = incoming.msgKey,
                conversationKeyOverride = conversationKey,
                isSandbox = false,
                checkPolicy = !skipPreChecks,
                includeExternalStandalone = false,
                requireLocalActiveWhenCheckingPolicy = false,
                receivedAtMs = incoming.receivedAtMs
            )
        )

        if (decision.blockedDisabled) return LocalOutcome.BlockedDisabled
        if (decision.blockedPolicy) return LocalOutcome.BlockedPolicy
        if (decision.suppressedByUnknownIntent) {
            val statusName = decision.processingClassification?.status?.name
                ?: MessageProcessingStatus.UNKNOWN_INTENT.name
            val safeReason = SensitiveDataRedactor.scrub(
                decision.processingClassification?.failureReason?.takeIf { it.isNotBlank() }
                    ?: "تم كتم الرد تلقائياً لعدم فهم الرسالة ($statusName)",
                secretVault
            )
            repository.recordReplyLog(
                ReplyLogEntity(
                    senderName = incoming.senderName,
                    packageName = incoming.packageName,
                    incomingMessage = SensitiveDataRedactor.scrub(incoming.messageText, secretVault),
                    sentReply = safeReason,
                    isGroup = incoming.isGroup,
                    deliveryMethod = DELIVERY_SKIPPED_UNKNOWN_INTENT,
                    timestamp = now,
                    msgKey = incoming.msgKey,
                    conversationKey = conversationKey,
                    sourceCategory = statusName,
                    matchedRuleKeyword = ""
                )
            )
            return LocalOutcome.SuppressedUnunderstood(
                reason = safeReason,
                statusLabel = statusName
            )
        }

        val matchedRule = decision.matchedRule
        val resolvedRuleContent = decision.resolvedRuleContent
        val replyToSend = decision.replyText.takeIf { it.isNotBlank() }
        val sourceCategoryLabel = decision.sourceCategory.name
        val usedSmartCollab = decision.usedSmartCollaboration
        val ruleReplyType = decision.replyType
        val ruleImageUri = decision.imageUri?.takeIf { it.isNotBlank() }

        if (!decision.matched ||
            decision.sourceCategory == ReplySourceCategory.DRIVING_MODE ||
            decision.sourceCategory == ReplySourceCategory.MENU_REPLY ||
            decision.sourceCategory == ReplySourceCategory.LOCAL_RULE ||
            decision.sourceCategory == ReplySourceCategory.AI_ENGINE ||
            decision.sourceCategory == ReplySourceCategory.WILDCARD_RULE ||
            decision.sourceCategory == ReplySourceCategory.WEBHOOK ||
            (replyToSend.isNullOrBlank() && ruleImageUri == null)
        ) {
            return LocalOutcome.NoMatch
        }

        // Record incoming turn locally for non-AI rule replies only after confirming we have a response
        if (!usedSmartCollab && conversationMemoryManager != null && !settings.isDrivingModeEnabled) {
            conversationMemoryManager.recordIncomingUserMessage(
                conversationKey = conversationKey,
                packageName = incoming.packageName,
                isGroup = incoming.isGroup,
                displayName = incoming.senderName,
                phone = incoming.phone,
                messageText = incoming.messageText,
                contextWindowPairs = aiSettings.contextWindowPairs,
                isSandbox = false
            )
        }

        // Smart delay
        if (settings.replyDelaySeconds > 0) {
            delay(settings.replyDelaySeconds * 1000L)
            val latestSettings = repository.getCurrentSettings()
            if (!latestSettings.isAutoReplyEnabled && !latestSettings.isDrivingModeEnabled) {
                return LocalOutcome.BlockedDisabled
            }
        }

        val textContent = replyToSend.orEmpty()
        var finalOutcome: ReplyDispatcher.SendOutcome? = null

        val cardTemplate = decision.cardTemplate
        val isCategoryImageCard = cardTemplate.showCategoryCard &&
            cardTemplate.showCategoryImage &&
            decision.categoryCard?.canSendAsImage() == true &&
            (decision.responseType == ResponseType.CATEGORY_LINK || decision.productNotFound)

        val cleanRuleText = textContent.trim().let {
            if (ruleReplyType == ReplyRuleEntity.REPLY_TYPE_IMAGE && it == "[صورة]") "" else it
        }

        val imageCapableProducts = buildList<ProductMessage> {
            decision.productMessage?.takeIf { it.canSendAsImage() }?.let { add(it) }
            decision.products.filter { it.canSendAsImage() }.forEach { prod ->
                if (none {
                        (it.productId != null && it.productId == prod.productId) ||
                            it.imageUrl.equals(prod.imageUrl, ignoreCase = true)
                    }
                ) {
                    add(prod)
                }
            }
        }.take(cardTemplate.maxProducts.coerceIn(1, 5))
        val shouldDispatchProductImages = cardTemplate.showProductImages &&
            imageCapableProducts.isNotEmpty() && (
            decision.responseType == ResponseType.PRODUCT_IMAGE ||
                ((decision.responseType == ResponseType.PRODUCT_LIST ||
                    decision.responseType == ResponseType.PRODUCT_COMPARISON) &&
                    !(decision.productNotFound && isCategoryImageCard))
            )

        if (shouldDispatchProductImages) {
            val preEchoText = decision.displayReplyText.ifBlank { textContent }
            if (preEchoText.isNotBlank()) incoming.onPreDispatchEcho?.invoke(preEchoText)
            finalOutcome = replyDispatcher.dispatchProductReply(
                msgKey = incoming.msgKey,
                targetPackage = incoming.packageName,
                senderName = incoming.senderName,
                responseType = decision.responseType,
                productMessage = imageCapableProducts.first(),
                fallbackTextReply = decision.fallbackTextReply.ifBlank { textContent },
                replyAction = incoming.replyAction,
                contentIntent = incoming.contentIntent,
                useAccessibilityFallback = settings.useAccessibilityFallback,
                directMethodLabel = "DirectReply",
                accessibilityTextMethodLabel = "Accessibility",
                accessibilityImageMethodLabel = if (imageCapableProducts.size > 1 || cardTemplate.imagesPerProduct > 1) {
                    "Accessibility-ProductImages"
                } else {
                    "Accessibility-ProductImage"
                },
                directSendInvoker = incoming.directSendInvoker,
                contentSendInvoker = incoming.contentSendInvoker,
                captionTextOverride = textContent,
                additionalProducts = imageCapableProducts.drop(1),
                cardTemplate = cardTemplate
            )
        } else if (isCategoryImageCard) {
            val catCard = decision.categoryCard!!
            val caption = textContent.ifBlank {
                catCard.buildCaption(
                    storeName = decision.storeName,
                    includeCount = cardTemplate.showCategoryCount
                )
            }
            val preEchoText = decision.displayReplyText.ifBlank { caption }
            if (preEchoText.isNotBlank()) incoming.onPreDispatchEcho?.invoke(preEchoText)
            finalOutcome = replyDispatcher.dispatchCategoryCardReply(
                msgKey = incoming.msgKey,
                targetPackage = incoming.packageName,
                senderName = incoming.senderName,
                categoryCard = catCard,
                captionText = caption,
                fallbackTextReply = decision.fallbackTextReply.ifBlank { caption },
                storeName = decision.storeName,
                replyAction = incoming.replyAction,
                contentIntent = incoming.contentIntent,
                useAccessibilityFallback = settings.useAccessibilityFallback,
                directMethodLabel = "DirectReply",
                accessibilityTextMethodLabel = "Accessibility",
                accessibilityImageMethodLabel = "Accessibility-CategoryImage",
                directSendInvoker = incoming.directSendInvoker,
                contentSendInvoker = incoming.contentSendInvoker,
                cardTemplate = cardTemplate
            )
        } else if ((ruleReplyType == ReplyRuleEntity.REPLY_TYPE_IMAGE ||
                ruleReplyType == ReplyRuleEntity.REPLY_TYPE_BOTH) && ruleImageUri != null
        ) {
            if (cleanRuleText.isNotBlank()) incoming.onPreDispatchEcho?.invoke(cleanRuleText)
            finalOutcome = replyDispatcher.dispatchRuleImageReply(
                msgKey = incoming.msgKey,
                targetPackage = incoming.packageName,
                senderName = incoming.senderName,
                imageUri = ruleImageUri,
                captionText = cleanRuleText,
                fallbackTextReply = cleanRuleText,
                replyAction = incoming.replyAction,
                contentIntent = incoming.contentIntent,
                useAccessibilityFallback = settings.useAccessibilityFallback,
                directMethodLabel = "DirectReply",
                accessibilityTextMethodLabel = "Accessibility",
                accessibilityImageMethodLabel = "Accessibility-RuleImage",
                directSendInvoker = incoming.directSendInvoker,
                contentSendInvoker = incoming.contentSendInvoker
            )
        } else if (ruleReplyType == ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY && cleanRuleText.isNotBlank()) {
            val quickCommand = ReplyRuleEntity.normalizeQuickReplyCommand(cleanRuleText)
            finalOutcome = replyDispatcher.dispatchQuickReply(
                msgKey = incoming.msgKey,
                targetPackage = incoming.packageName,
                senderName = incoming.senderName,
                quickReplyCommand = quickCommand,
                contentIntent = incoming.contentIntent,
                useAccessibilityFallback = settings.useAccessibilityFallback,
                accessibilityQuickReplyMethodLabel = "Accessibility-QuickReply",
                contentSendInvoker = incoming.contentSendInvoker
            )
        } else if (cleanRuleText.isNotBlank()) {
            incoming.onPreDispatchEcho?.invoke(cleanRuleText)
            finalOutcome = replyDispatcher.dispatchReply(
                msgKey = incoming.msgKey,
                targetPackage = incoming.packageName,
                senderName = incoming.senderName,
                replyText = cleanRuleText,
                replyAction = incoming.replyAction,
                contentIntent = incoming.contentIntent,
                useAccessibilityFallback = settings.useAccessibilityFallback,
                directMethodLabel = "DirectReply",
                accessibilityMethodLabel = "Accessibility",
                directSendInvoker = incoming.directSendInvoker,
                contentSendInvoker = incoming.contentSendInvoker
            )
        }

        return when (val outcome = finalOutcome ?: ReplyDispatcher.SendOutcome.FailedConfirmed("لم يتم الإرسال")) {
            is ReplyDispatcher.SendOutcome.Sent -> {
                diagnosticLogger.logTrace(
                    traceId = decision.traceId.ifBlank { DiagnosticTraceContext.newTraceId() },
                    operationType = "reply_dispatch",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.STAGE_PIPELINE,
                    engineUsed = decision.activeEngineLabel,
                    fallbackTriggered = decision.switchedToQwen,
                    description = "تم إرسال وعرض الرد للعميل عبر ${outcome.deliveryMethod}",
                    isVerboseStep = true
                )
                matchedRule?.let { rule ->
                    repository.incrementRuleHit(rule.id)
                    resolvedRuleContent?.templateId?.let { tid ->
                        repository.incrementTemplateUsage(tid)
                    }
                    followUpScheduler.scheduleFollowUp(
                        ruleId = rule.id,
                        recipient = incoming.senderName,
                        app = incoming.packageName
                    )
                }
                val rawReply = when {
                    shouldDispatchProductImages ->
                        decision.displayReplyText.ifBlank { "[صورة منتج]\n$textContent".trim() }
                    isCategoryImageCard ->
                        decision.displayReplyText.ifBlank { "[صورة تصنيف]\n$textContent".trim() }
                    ruleReplyType == ReplyRuleEntity.REPLY_TYPE_IMAGE ->
                        cleanRuleText.ifBlank { "[صورة]" }
                    ruleReplyType == ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY ->
                        "رد سريع: ${ReplyRuleEntity.normalizeQuickReplyCommand(cleanRuleText)}"
                    else -> cleanRuleText
                }
                val safeLoggedReply = SensitiveDataRedactor.scrub(rawReply, secretVault)

                // Commit assistant turn ONLY upon confirmed send; defer handoff until Accessibility confirms Send click!
                if (conversationMemoryManager != null && !settings.isDrivingModeEnabled) {
                    if (outcome.isHandoff) {
                        conversationMemoryManager.stagePendingAssistantTurn(
                            msgKey = incoming.msgKey,
                            conversationKey = conversationKey,
                            assistantReply = safeLoggedReply,
                            isSandbox = false
                        )
                    } else {
                        conversationMemoryManager.commitAssistantTurnImmediately(
                            conversationKey = conversationKey,
                            assistantReply = safeLoggedReply,
                            contextWindowPairs = aiSettings.contextWindowPairs,
                            isSandbox = false
                        )
                    }
                }

                val sentAtMs = clockMs()
                conversationGuardState.recordSent(conversationKey, safeLoggedReply, sentAtMs)
                if (senderKey != conversationKey) {
                    conversationGuardState.recordSent(senderKey, safeLoggedReply, sentAtMs)
                }
                humanHandoffPauseManager?.recordOutgoingReplyIfHandoff(
                    convKey = conversationKey,
                    legacyConvKey = senderKey,
                    replyText = safeLoggedReply,
                    handoffProduct = ExternalReplyQualityGuard.extractCleanProductCandidate(incoming.messageText),
                    nowMs = sentAtMs
                )

                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = incoming.senderName,
                        packageName = incoming.packageName,
                        incomingMessage = SensitiveDataRedactor.scrub(incoming.messageText, secretVault),
                        sentReply = safeLoggedReply,
                        isGroup = incoming.isGroup,
                        deliveryMethod = outcome.deliveryMethod,
                        timestamp = sentAtMs,
                        msgKey = incoming.msgKey,
                        conversationKey = conversationKey,
                        sourceCategory = sourceCategoryLabel,
                        matchedRuleKeyword = matchedRule?.keyword.orEmpty()
                    )
                )
                LocalOutcome.Handled(
                    deliveryMethod = outcome.deliveryMethod,
                    replyText = rawReply,
                    isHandoff = outcome.isHandoff
                )
            }
            is ReplyDispatcher.SendOutcome.FailedConfirmed -> {
                diagnosticLogger.logTrace(
                    traceId = decision.traceId.ifBlank { DiagnosticTraceContext.newTraceId() },
                    operationType = "reply_dispatch",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.FAILURE,
                    category = DiagnosticCategory.REPLY_ANOMALY,
                    errorCode = "reply_not_displayed_in_ui",
                    engineUsed = decision.activeEngineLabel,
                    fallbackTriggered = decision.switchedToQwen,
                    description = "وصل الرد للتطبيق ولكن فشل إرساله/عرضه للمستخدم: ${outcome.error}",
                    anomalies = listOf(DiagnosticAnomaly.REPLY_NOT_DISPLAYED_IN_UI)
                )
                conversationMemoryManager?.discardPendingHandoffTurn(incoming.msgKey)
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = incoming.senderName,
                        packageName = incoming.packageName,
                        incomingMessage = SensitiveDataRedactor.scrub(incoming.messageText, secretVault),
                        sentReply = SensitiveDataRedactor.scrub(outcome.error, secretVault),
                        isGroup = incoming.isGroup,
                        deliveryMethod = MessageQueueWorker.STATUS_FAILED_CONFIRMED,
                        timestamp = clockMs(),
                        msgKey = incoming.msgKey,
                        conversationKey = conversationKey,
                        sourceCategory = sourceCategoryLabel,
                        matchedRuleKeyword = matchedRule?.keyword.orEmpty()
                    )
                )
                LocalOutcome.SendFailedConfirmed(outcome.error)
            }
            is ReplyDispatcher.SendOutcome.DeliveryUnknown -> {
                diagnosticLogger.logTrace(
                    traceId = decision.traceId.ifBlank { DiagnosticTraceContext.newTraceId() },
                    operationType = "reply_dispatch",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.UNKNOWN,
                    category = DiagnosticCategory.REPLY_ANOMALY,
                    errorCode = "reply_delivery_unknown",
                    engineUsed = decision.activeEngineLabel,
                    fallbackTriggered = decision.switchedToQwen,
                    description = "وصل الرد للتطبيق وحالة عرضه للمستخدم غير مؤكدة: ${outcome.error}",
                    anomalies = listOf(DiagnosticAnomaly.REPLY_NOT_DISPLAYED_IN_UI)
                )
                conversationMemoryManager?.discardPendingHandoffTurn(incoming.msgKey)
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = incoming.senderName,
                        packageName = incoming.packageName,
                        incomingMessage = SensitiveDataRedactor.scrub(incoming.messageText, secretVault),
                        sentReply = SensitiveDataRedactor.scrub(outcome.error, secretVault),
                        isGroup = incoming.isGroup,
                        deliveryMethod = MessageQueueWorker.STATUS_DELIVERY_UNKNOWN,
                        timestamp = clockMs(),
                        msgKey = incoming.msgKey,
                        conversationKey = conversationKey,
                        sourceCategory = sourceCategoryLabel,
                        matchedRuleKeyword = matchedRule?.keyword.orEmpty()
                    )
                )
                LocalOutcome.SendDeliveryUnknown(outcome.error)
            }
        }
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

    companion object {
        private const val TAG = "AutoReplyEngine"
        const val DELIVERY_SKIPPED_UNKNOWN_INTENT = "SKIPPED_UNKNOWN_INTENT"
    }
}
