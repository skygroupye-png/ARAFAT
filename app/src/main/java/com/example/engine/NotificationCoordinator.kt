package com.example.engine

import android.app.Notification
import android.app.PendingIntent
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import com.example.data.local.entity.GroupReplyMode
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.WebhookMode
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.MessageQueueWorker
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton

data class NotificationPayload(
    val packageName: String,
    val sbnKey: String,
    val notificationId: String,
    val senderName: String,
    val rawTitle: String,
    val messageText: String,
    val phone: String = "",
    val groupName: String? = null,
    val isGroup: Boolean = false,
    val replyAction: Notification.Action? = null,
    val contentIntent: PendingIntent? = null,
    val directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
    val contentSendInvoker: ((PendingIntent) -> Unit)? = null,
    val messageTimestampMs: Long = 0L,
    val telegramUsername: String = "",
    val telegramUserId: String = "",
    val telegramChatId: String = "",
    val whatsappJid: String = "",
    val subText: String = ""
)

data class CoordinatorResult(
    val msgKey: String,
    val deliveryMethod: String,
    val replyText: String = "",
    val isHandled: Boolean = false
)

@Singleton
class NotificationCoordinator internal constructor(
    private val autoReplyEngine: AutoReplyEngine,
    private val replyDispatcher: ReplyDispatcher,
    private val repository: AutoMateRepository,
    private val serverRepo: ServerConfigRepository,
    private val webhookClient: WebhookClient,
    private val smartAdvisorClient: SmartAdvisorClient,
    private val smartAdvisorPrefs: SmartAdvisorPrefs,
    private val idempotencyGuard: IdempotencyGuard,
    private val rateLimiter: TokenBucketRateLimiter,
    private val workManager: WorkManager,
    private val aiSettingsPrefs: AiSettingsPrefs? = null,
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val queueScheduler: ((delayMs: Long) -> Unit)? = null,
    private val conversationMemoryManager: ConversationMemoryManager? = null,
    private val diagnosticLogger: SafeDiagnosticLogger? = null,
    private val humanHandoffPauseManager: HumanHandoffPauseManager? = null,
    private val humanManualReplyPauseManager: HumanManualReplyPauseManager? = null,
    private val inboundMessageCoalescer: InboundMessageCoalescer? = null,
    private val potentialCustomerTracker: PotentialCustomerTracker? = null
) {
    @Inject
    constructor(
        autoReplyEngine: AutoReplyEngine,
        replyDispatcher: ReplyDispatcher,
        repository: AutoMateRepository,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        idempotencyGuard: IdempotencyGuard,
        rateLimiter: TokenBucketRateLimiter,
        workManager: WorkManager,
        aiSettingsPrefs: AiSettingsPrefs,
        conversationMemoryManager: ConversationMemoryManager,
        diagnosticLogger: SafeDiagnosticLogger,
        humanHandoffPauseManager: HumanHandoffPauseManager,
        humanManualReplyPauseManager: HumanManualReplyPauseManager,
        inboundMessageCoalescer: InboundMessageCoalescer,
        potentialCustomerTracker: PotentialCustomerTracker
    ) : this(
        autoReplyEngine = autoReplyEngine,
        replyDispatcher = replyDispatcher,
        repository = repository,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        idempotencyGuard = idempotencyGuard,
        rateLimiter = rateLimiter,
        workManager = workManager,
        aiSettingsPrefs = aiSettingsPrefs,
        clockMs = { System.currentTimeMillis() },
        queueScheduler = null,
        conversationMemoryManager = conversationMemoryManager,
        diagnosticLogger = diagnosticLogger,
        humanHandoffPauseManager = humanHandoffPauseManager,
        humanManualReplyPauseManager = humanManualReplyPauseManager,
        inboundMessageCoalescer = inboundMessageCoalescer,
        potentialCustomerTracker = potentialCustomerTracker
    )

    internal constructor(
        autoReplyEngine: AutoReplyEngine,
        replyDispatcher: ReplyDispatcher,
        repository: AutoMateRepository,
        serverRepo: ServerConfigRepository,
        webhookClient: WebhookClient,
        smartAdvisorClient: SmartAdvisorClient,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        idempotencyGuard: IdempotencyGuard,
        rateLimiter: TokenBucketRateLimiter,
        workManager: WorkManager,
        clockMs: () -> Long,
        queueScheduler: ((delayMs: Long) -> Unit)?
    ) : this(
        autoReplyEngine = autoReplyEngine,
        replyDispatcher = replyDispatcher,
        repository = repository,
        serverRepo = serverRepo,
        webhookClient = webhookClient,
        smartAdvisorClient = smartAdvisorClient,
        smartAdvisorPrefs = smartAdvisorPrefs,
        idempotencyGuard = idempotencyGuard,
        rateLimiter = rateLimiter,
        workManager = workManager,
        aiSettingsPrefs = null,
        clockMs = clockMs,
        queueScheduler = queueScheduler,
        conversationMemoryManager = null
    )

    private val conversationGuardState = ConversationGuardState()

    fun recordOutgoingReply(
        packageName: String,
        senderName: String,
        replyText: String,
        handoffProduct: String = ""
    ) {
        val now = clockMs()
        val canonicalKey = ConversationKey.build(packageName = packageName, senderName = senderName)
        val legacyKey = conversationKey(packageName, senderName)
        conversationGuardState.recordSent(canonicalKey, replyText, now)
        if (legacyKey != canonicalKey) {
            conversationGuardState.recordSent(legacyKey, replyText, now)
        }
        humanHandoffPauseManager?.recordOutgoingReplyIfHandoff(
            convKey = canonicalKey,
            legacyConvKey = legacyKey,
            replyText = replyText,
            handoffProduct = handoffProduct,
            nowMs = now
        )
    }

    private fun recordPreSendEchoByKey(
        convKey: String,
        legacyConvKey: String? = null,
        replyText: String,
        packageName: String = ""
    ) {
        val now = clockMs()
        conversationGuardState.recordPreSendEcho(convKey, replyText, now, packageName)
        if (!legacyConvKey.isNullOrBlank() && legacyConvKey != convKey) {
            conversationGuardState.recordPreSendEcho(legacyConvKey, replyText, now, packageName)
        }
    }

    private fun recordOutgoingReplyByKey(
        convKey: String,
        legacyConvKey: String? = null,
        replyText: String,
        handoffProduct: String = ""
    ) {
        val now = clockMs()
        conversationGuardState.recordSent(convKey, replyText, now)
        if (!legacyConvKey.isNullOrBlank() && legacyConvKey != convKey) {
            conversationGuardState.recordSent(legacyConvKey, replyText, now)
        }
        humanHandoffPauseManager?.recordOutgoingReplyIfHandoff(
            convKey = convKey,
            legacyConvKey = legacyConvKey,
            replyText = replyText,
            handoffProduct = handoffProduct,
            nowMs = now
        )
    }

    suspend fun onSelfOutgoingNotification(
        packageName: String,
        senderName: String,
        rawTitle: String,
        phone: String = "",
        groupName: String? = null,
        isGroup: Boolean = false,
        messageText: String
    ): Boolean {
        val cleanText = messageText.trim()
        if (cleanText.isEmpty()) return false
        val now = clockMs()
        val convKey = ConversationKey.build(
            packageName = packageName,
            senderName = senderName.ifBlank { rawTitle },
            phone = phone,
            groupName = groupName,
            isGroup = isGroup
        )
        val legacyConvKey = conversationKey(packageName, senderName.ifBlank { rawTitle })
        val isBotEcho = conversationGuardState.isRecentEcho(
            convKey = convKey,
            legacyConvKey = legacyConvKey,
            normalizedIncoming = normalizeForComparison(cleanText),
            nowMs = now,
            windowMs = ECHO_WINDOW_MS,
            fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
        )
        if (isBotEcho) return false
        val cleared = humanHandoffPauseManager?.markHumanReplied(convKey, legacyConvKey, now) == true
        if (cleared) {
            diagnosticLogger?.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "human_handoff_resumed",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.SUCCESS,
                category = DiagnosticCategory.STAGE_PIPELINE,
                description = "تم رصد رد بشري في الإشعارات وفُك إيقاف الرد التلقائي للمحادثة",
                isVerboseStep = true
            )
        }
        val currentAiSettings = aiSettingsPrefs?.current()
        val freezeEnabled = currentAiSettings?.pauseOnManualReplyEnabled ?: true
        val freezeMinutes = currentAiSettings?.manualReplyFreezeMinutes
            ?: AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES
        val froze = if (freezeEnabled && humanManualReplyPauseManager != null) {
            inboundMessageCoalescer?.cancelConversation(convKey)
            val didFreeze = humanManualReplyPauseManager.freeze(convKey, freezeMinutes, now)
            if (didFreeze) {
                diagnosticLogger?.logTrace(
                    traceId = DiagnosticTraceContext.newTraceId(),
                    operationType = "manual_reply_freeze_triggered",
                    stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.STAGE_PIPELINE,
                    description = "تم رصد رد يدوي بشري: تجميد الرد الآلي لهذه المحادثة فقط لمدة $freezeMinutes دقيقة وإلغاء أي ردود معلّقة",
                    isVerboseStep = true
                )
            }
            didFreeze
        } else {
            false
        }
        return cleared || froze
    }

    suspend fun process(payload: NotificationPayload): CoordinatorResult {
        val cleanSbnKey = payload.sbnKey.trim().ifEmpty {
            "${payload.packageName}|${payload.senderName}"
        }
        val msgKey = IdempotencyGuard.deriveMsgKey(
            packageName = payload.packageName,
            sbnKey = cleanSbnKey,
            text = payload.messageText,
            messageTimestampMs = payload.messageTimestampMs
        )
        val now = clockMs()
        val convKey = ConversationKey.build(
            packageName = payload.packageName,
            senderName = payload.senderName,
            phone = payload.phone,
            groupName = payload.groupName,
            isGroup = payload.isGroup
        )
        val legacyConvKey = conversationKey(payload.packageName, payload.senderName)
        val settings = repository.getCurrentSettings()
        val serverConfig = serverRepo.get()
        val webhookEnabled = serverConfig?.isEnabled == true
        val saEnabled = smartAdvisorPrefs.enabled
        val aiSettings = aiSettingsPrefs?.current()
        val aiEnabled = aiSettings?.enabled == true
        val webhookStandaloneEligible = webhookEnabled && !aiEnabled &&
            (serverConfig?.effectiveWebhookMode() == WebhookMode.STANDALONE_FALLBACK)
        val saStandaloneEligible = saEnabled && !aiEnabled

        val isSystemNotif = isNonReplyableSystemNotification(payload.senderName, payload.messageText)
        val normalizedIncoming = normalizeForComparison(payload.messageText)
        val isEcho = if (!isSystemNotif) {
            conversationGuardState.isRecentEcho(
                convKey = convKey,
                legacyConvKey = legacyConvKey,
                normalizedIncoming = normalizedIncoming,
                nowMs = now,
                windowMs = ECHO_WINDOW_MS,
                fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
            )
        } else {
            false
        }

        if (!payload.isGroup && !isSystemNotif && !isEcho) {
            runCatching {
                potentialCustomerTracker?.trackIfPotentialCustomer(
                    payload = payload,
                    msgKey = msgKey,
                    timestampMs = payload.messageTimestampMs.takeIf { it > 0L } ?: now
                )
            }
        }

        // 1. Any path enabled? (No reservation, no token)
        val localActive = (settings.isAutoReplyEnabled || settings.isDrivingModeEnabled || aiEnabled) &&
            (payload.packageName in settings.enabledPackages)
        val externalEligible = (webhookStandaloneEligible || saStandaloneEligible) &&
            (payload.packageName in settings.enabledPackages || payload.replyAction != null)

        if (!localActive && !externalEligible) {
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_DISABLED, "التطبيق أو الرد التلقائي معطل", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_DISABLED)
        }

        // 2. Echo, System, Reaction, OTP, Pure Media & Summary check (No reservation, no token; L1 RAM + Room persisted)
        if (isSystemNotif) {
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_SELF, "تجاهل إشعار نظام أو وسائط أو رمز تحقق", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_SELF)
        }
        if (isEcho) {
            diagnosticLogger?.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "duplicate_echo_guard",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.UNKNOWN,
                category = DiagnosticCategory.REPLY_ANOMALY,
                errorCode = "echo_message_blocked",
                description = "تم حجب إشعار مطابق لصدى رد أُرسل حديثاً",
                anomalies = listOf(DiagnosticAnomaly.DUPLICATE_MESSAGE_OR_REPLY)
            )
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_SELF, "تجاهل صدى رد سابق", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_SELF)
        }

        // 3. Policy check: Contacts / Group / Private (No reservation, no token)
        if (!autoReplyEngine.isContactAllowed(payload.senderName, settings.contactFilterMode)) {
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_POLICY, "تم التخطي حسب فلتر جهات الاتصال", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_POLICY)
        }

        val groupMode = serverConfig?.let {
            runCatching { GroupReplyMode.valueOf(it.sendOnGroup) }.getOrDefault(GroupReplyMode.KEYWORD_ONLY)
        } ?: GroupReplyMode.KEYWORD_ONLY

        val groupBlocked = payload.isGroup && (
            (localActive && !settings.replyInGroups) ||
                (!localActive && webhookStandaloneEligible && groupMode == GroupReplyMode.NEVER) ||
                (!localActive && !webhookStandaloneEligible && saStandaloneEligible && !settings.replyInGroups)
            )
        val privateBlocked = !payload.isGroup && !localActive && webhookStandaloneEligible &&
            serverConfig?.sendOnPrivate == false && !saStandaloneEligible

        if (groupBlocked || privateBlocked) {
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_POLICY, "تم التخطي حسب سياسة المجموعات والخاص", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_POLICY)
        }

        // 4. Conversation Cooldown check (No reservation, no token; L1 RAM + Room persisted)
        val cooldownMs = settings.cooldownMinutes * 60_000L
        val inCooldown = conversationGuardState.isCooldownActive(
            convKey = convKey,
            legacyConvKey = legacyConvKey,
            nowMs = now,
            cooldownMs = cooldownMs,
            fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
        )
        if (inCooldown) {
            recordSkip(
                payload,
                msgKey,
                convKey,
                MessageQueueWorker.STATUS_SKIPPED_COOLDOWN,
                "ضمن فترة التهدئة للمحادثة (${settings.cooldownMinutes} دقيقة)",
                now
            )
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_COOLDOWN)
        }

        // 4b. Human-handoff temporary pause check ("سيتحقق فريق المتجر...")
        val effectiveAiSettings = aiSettings ?: AiSettingsState()
        val handoffPause = humanHandoffPauseManager?.evaluateIncomingMessage(
            convKey = convKey,
            legacyConvKey = legacyConvKey,
            incomingText = payload.messageText,
            settings = effectiveAiSettings,
            nowMs = now,
            fetchLatestFromDb = { key -> repository.getLatestSentReplyForConversation(key) }
        )
        if (handoffPause?.shouldSkip == true) {
            diagnosticLogger?.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "human_handoff_pause_skip",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.UNKNOWN,
                category = DiagnosticCategory.STAGE_PIPELINE,
                errorCode = "human_handoff_pause_active",
                description = handoffPause.reason,
                isVerboseStep = true
            )
            recordSkip(
                payload,
                msgKey,
                convKey,
                MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF,
                handoffPause.reason,
                now
            )
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF)
        }

        // 4c. Per-conversation manual-reply auto-freeze check
        val manualFreeze = humanManualReplyPauseManager?.isFrozen(
            convKey = convKey,
            settings = effectiveAiSettings,
            nowMs = now
        )
        if (manualFreeze?.isFrozen == true) {
            diagnosticLogger?.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "manual_reply_freeze_skip",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.UNKNOWN,
                category = DiagnosticCategory.STAGE_PIPELINE,
                errorCode = "manual_reply_freeze_active",
                description = manualFreeze.reason,
                isVerboseStep = true
            )
            recordSkip(
                payload,
                msgKey,
                convKey,
                MessageQueueWorker.STATUS_SKIPPED_MANUAL_FREEZE,
                manualFreeze.reason,
                now
            )
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_MANUAL_FREEZE)
        }

        // 5. Atomic Reservation (msgKey)
        val effectiveAttempts = when {
            webhookEnabled && serverConfig != null -> serverConfig.retryCount
            saEnabled -> smartAdvisorPrefs.maxAttempts
            else -> HttpTransport.DEFAULT_MAX_ATTEMPTS
        }
        val effectiveTimeoutSeconds = when {
            webhookEnabled && serverConfig != null -> serverConfig.timeoutSeconds
            saEnabled -> smartAdvisorPrefs.timeoutSeconds
            else -> HttpTransport.DEFAULT_TIMEOUT_SECONDS
        }
        val leaseMs = computeLeaseDurationMs(
            maxAttempts = effectiveAttempts,
            timeoutSeconds = effectiveTimeoutSeconds
        )
        if (!idempotencyGuard.tryAcquireReservation(msgKey, leaseDurationMs = leaseMs)) {
            diagnosticLogger?.log(
                tag = DiagnosticEventTag.DUPLICATE_BLOCKED,
                conversationId = convKey,
                messageId = msgKey,
                detectedStatus = MessageProcessingStatus.DUPLICATE_MESSAGE.name,
                decision = "IDEMPOTENCY_RESERVATION_DENIED",
                errorSource = "IdempotencyGuard"
            )
            diagnosticLogger?.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "duplicate_idempotency_guard",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.UNKNOWN,
                category = DiagnosticCategory.REPLY_ANOMALY,
                errorCode = "duplicate_message_blocked",
                description = "تم حجب رسالة مكررة أو قيد المعالجة مسبقاً عبر IdempotencyGuard",
                anomalies = listOf(DiagnosticAnomaly.DUPLICATE_MESSAGE_OR_REPLY)
            )
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_DEDUP, "رسالة مكررة أو قيد المعالجة", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_DEDUP)
        }

        // 6. Shared TokenBucketRateLimiter -> Release lease as EXPIRED on failure
        if (!rateLimiter.tryAcquire()) {
            idempotencyGuard.releaseReservation(msgKey)
            recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_RATE, "تجاوز الحد الأقصى للمعدل (10/دقيقة)", now)
            return CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_RATE)
        }

        // 7. Unified Engine path -> External webhook/standalone SA ONLY on NoMatch
        val incomingForEngine = IncomingNotificationMessage(
            packageName = payload.packageName,
            senderName = payload.senderName,
            messageText = payload.messageText,
            isGroup = payload.isGroup,
            replyAction = payload.replyAction,
            contentIntent = payload.contentIntent,
            receivedAtMs = now,
            msgKey = msgKey,
            directSendInvoker = payload.directSendInvoker,
            contentSendInvoker = payload.contentSendInvoker,
            rawTitle = payload.rawTitle,
            phone = payload.phone,
            groupName = payload.groupName,
            onPreDispatchEcho = { text ->
                recordPreSendEchoByKey(convKey, legacyConvKey, text, payload.packageName)
            }
        )

        return when (val outcome = autoReplyEngine.processIncomingMessage(incomingForEngine, skipPreChecks = true)) {
            is LocalOutcome.Handled -> {
                val productHint = ExternalReplyQualityGuard.extractCleanProductCandidate(payload.messageText)
                recordOutgoingReplyByKey(convKey, legacyConvKey, outcome.replyText, productHint)
                if (!outcome.isHandoff) {
                    idempotencyGuard.markCompleted(msgKey)
                }
                CoordinatorResult(msgKey, outcome.deliveryMethod, outcome.replyText, isHandled = true)
            }
            LocalOutcome.BlockedDisabled -> {
                idempotencyGuard.releaseReservation(msgKey)
                recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_DISABLED, "تم تعطيل الرد أثناء المهلة", now)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_DISABLED)
            }
            LocalOutcome.BlockedPolicy -> {
                idempotencyGuard.releaseReservation(msgKey)
                recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_POLICY, "محجوب بالسياسة", now)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_POLICY)
            }
            LocalOutcome.BlockedCooldown -> {
                idempotencyGuard.releaseReservation(msgKey)
                recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_COOLDOWN, "محجوب بالتهدئة", now)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_COOLDOWN)
            }
            is LocalOutcome.BlockedHandoffPause -> {
                idempotencyGuard.releaseReservation(msgKey)
                recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF, outcome.reason, now)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF)
            }
            LocalOutcome.BlockedRate -> {
                idempotencyGuard.releaseReservation(msgKey)
                recordSkip(payload, msgKey, convKey, MessageQueueWorker.STATUS_SKIPPED_RATE, "محجوب بحد المعدل", now)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_SKIPPED_RATE)
            }
            is LocalOutcome.SendFailedConfirmed -> {
                idempotencyGuard.markFailedConfirmed(msgKey)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_FAILED_CONFIRMED)
            }
            is LocalOutcome.SendDeliveryUnknown -> {
                idempotencyGuard.markDeliveryUnknown(msgKey)
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_DELIVERY_UNKNOWN)
            }
            is LocalOutcome.SuppressedUnunderstood -> {
                idempotencyGuard.markCompleted(msgKey)
                diagnosticLogger?.log(
                    tag = DiagnosticEventTag.REPLY_SUPPRESSED,
                    conversationId = convKey,
                    messageId = msgKey,
                    detectedStatus = outcome.statusLabel,
                    decision = "NOTIFICATION_SUPPRESSED_COMPLETED",
                    errorSource = "NotificationCoordinator"
                )
                CoordinatorResult(msgKey, "REPLY_SUPPRESSED", replyText = "", isHandled = false)
            }
            LocalOutcome.NoMatch -> {
                handleExternalFallback(
                    payload = payload,
                    msgKey = msgKey,
                    convKey = convKey,
                    serverConfig = serverConfig,
                    webhookEnabled = webhookStandaloneEligible,
                    saEnabled = saStandaloneEligible,
                    useAccessibilityFallback = settings.useAccessibilityFallback,
                    now = now
                )
            }
        }
    }

    private suspend fun handleExternalFallback(
        payload: NotificationPayload,
        msgKey: String,
        convKey: String,
        serverConfig: com.example.data.local.entity.ServerConfigEntity?,
        webhookEnabled: Boolean,
        saEnabled: Boolean,
        useAccessibilityFallback: Boolean,
        now: Long
    ): CoordinatorResult {
        if (!webhookEnabled && !saEnabled) {
            idempotencyGuard.releaseReservation(msgKey)
            return CoordinatorResult(msgKey, "NO_MATCH")
        }

        val cleanedInboundText = ExternalReplyQualityGuard.stripFacebookPageSenderPrefix(
            packageName = payload.packageName,
            rawMessage = payload.messageText
        )
        val contextWindowPairs = aiSettingsPrefs?.current()?.contextWindowPairs ?: 6
        val memCtx = conversationMemoryManager?.recordIncomingUserMessage(
            conversationKey = convKey,
            packageName = payload.packageName,
            isGroup = payload.isGroup,
            displayName = payload.senderName,
            phone = payload.phone,
            messageText = cleanedInboundText,
            contextWindowPairs = contextWindowPairs,
            isSandbox = false
        )
        val activeSaCtx = conversationMemoryManager?.getActiveKnowledgeContext(convKey)
        val activeProduct = memCtx?.lastProductDiscussed.orEmpty()
        val hasActiveContext = memCtx?.let {
            conversationMemoryManager.hasActiveContextualHistory(it, excludeLastUserMessage = true)
        } == true || activeSaCtx != null
        val preEval = ExternalReplyQualityGuard.evaluatePreExternal(
            userMessage = cleanedInboundText,
            activeProduct = activeProduct,
            hasActiveContext = hasActiveContext,
            waitingForCategoryClarification = activeSaCtx?.clarificationNeeded == true
        )
        val effectiveProductHint = preEval.activeProductHint.ifBlank { activeProduct }

        val currentAiSettings = aiSettingsPrefs?.current()
        if (preEval.shortCircuitReply != null) {
            val shortCircuitText = AiReplyTemplateFormatter.applyTemplates(preEval.shortCircuitReply, currentAiSettings)
            recordPreSendEchoByKey(
                convKey = convKey,
                legacyConvKey = conversationKey(payload.packageName, payload.senderName),
                replyText = shortCircuitText,
                packageName = payload.packageName
            )
            val sendOutcome = replyDispatcher.dispatchReply(
                msgKey = msgKey,
                targetPackage = payload.packageName,
                senderName = payload.senderName,
                replyText = shortCircuitText,
                replyAction = payload.replyAction,
                contentIntent = payload.contentIntent,
                useAccessibilityFallback = useAccessibilityFallback,
                directMethodLabel = if (webhookEnabled) "Webhook-DirectReply" else "SmartAdvisor-DirectReply",
                accessibilityMethodLabel = if (webhookEnabled) "Webhook-Accessibility" else "SmartAdvisor-Accessibility",
                directSendInvoker = payload.directSendInvoker,
                contentSendInvoker = payload.contentSendInvoker
            )
            return handleExternalSendOutcome(
                sendOutcome = sendOutcome,
                payload = payload,
                msgKey = msgKey,
                convKey = convKey,
                webhookEnabled = webhookEnabled,
                loggedReply = shortCircuitText,
                activeProductHint = effectiveProductHint,
                contextWindowPairs = contextWindowPairs,
                externalTraceId = DiagnosticTraceContext.newTraceId(),
                now = now
            )
        }

        val outboundText = preEval.rewrittenOutboundQuery?.takeIf { it.isNotBlank() }
            ?: ExternalReplyQualityGuard.stripMetaAdBoilerplate(cleanedInboundText).ifBlank { cleanedInboundText }
        val msg = IncomingMessage(
            app = payload.packageName,
            sender = payload.senderName,
            senderName = payload.senderName,
            message = outboundText,
            phone = payload.phone,
            groupName = payload.groupName.orEmpty(),
            isGroup = payload.isGroup,
            notificationId = payload.notificationId,
            timestamp = now
        )

        val externalTraceId = DiagnosticTraceContext.newTraceId()
        val result = when {
            webhookEnabled && serverConfig != null -> webhookClient.send(
                config = serverConfig,
                msg = msg,
                idempotencyKey = msgKey,
                traceId = externalTraceId
            )
            saEnabled -> {
                val excludeIds = conversationMemoryManager?.getShownProductIds(convKey).orEmpty()
                smartAdvisorClient.send(
                    msg = msg,
                    idempotencyKey = msgKey,
                    excludeProductIds = excludeIds,
                    traceId = externalTraceId,
                    activeContext = activeSaCtx
                )
            }
            else -> {
                idempotencyGuard.releaseReservation(msgKey)
                return CoordinatorResult(msgKey, "NO_MATCH")
            }
        }

        return when (result) {
            is HttpTransport.Result.Success -> {
                val replyKey = if (webhookEnabled && serverConfig != null) {
                    serverConfig.responseReplyKey
                } else {
                    "reply"
                }
                val isSaEndpoint = saEnabled ||
                    (webhookEnabled && serverConfig != null && SmartAdvisorAuthResolver.isSmartAdvisorUrl(serverConfig.url))
                val parsedSa = if (isSaEndpoint) {
                    SmartAdvisorResponseParser.parseReplyEndpoint(
                        body = result.body,
                        preferredReplyKey = replyKey
                    )
                } else {
                    null
                }

                val cardTemplate = parsedSa?.cardTemplate ?: SmartAdvisorClient.SaCardTemplateConfig()
                val imageCapableProducts = parsedSa?.products
                    ?.filter { it.canSendAsImage() }
                    ?.take(cardTemplate.maxProducts.coerceIn(1, 5))
                    .orEmpty()
                val isProductImageCandidate = cardTemplate.showProductImages && (
                    (parsedSa?.responseType == ResponseType.PRODUCT_IMAGE &&
                        parsedSa.selectedProduct?.canSendAsImage() == true) ||
                        ((parsedSa?.responseType == ResponseType.PRODUCT_LIST ||
                            parsedSa?.responseType == ResponseType.PRODUCT_COMPARISON) &&
                            imageCapableProducts.isNotEmpty())
                    )
                val candidateProduct = if (isProductImageCandidate) {
                    parsedSa?.selectedProduct?.takeIf { it.canSendAsImage() }
                        ?: imageCapableProducts.firstOrNull()
                } else {
                    null
                }
                val candidateCategoryCard = if (!isProductImageCandidate &&
                    cardTemplate.showCategoryCard &&
                    cardTemplate.showCategoryImage &&
                    parsedSa?.categoryCard?.canSendAsImage() == true &&
                    (parsedSa.responseType == ResponseType.CATEGORY_LINK || parsedSa.productNotFound)
                ) {
                    parsedSa.categoryCard
                } else {
                    null
                }
                val rawCandidateReply = when {
                    isProductImageCandidate && candidateProduct != null ->
                        parsedSa?.replyText?.takeIf { it.isNotBlank() } ?: candidateProduct.buildCaption()
                    candidateCategoryCard != null -> parsedSa?.replyText?.takeIf { it.isNotBlank() }
                        ?: candidateCategoryCard.buildCaption(
                            storeName = parsedSa?.storeName.orEmpty(),
                            includeCount = cardTemplate.showCategoryCount
                        )
                    else -> parsedSa?.replyText?.takeIf { it.isNotBlank() }
                        ?: VariableEngine.extractReply(result.body, replyKey)
                }

                if (rawCandidateReply.isNullOrBlank() && candidateProduct == null && candidateCategoryCard == null) {
                    idempotencyGuard.markCompleted(msgKey)
                    CoordinatorResult(msgKey, "WEBHOOK_NO_REPLY")
                } else {
                    val guarded = ExternalReplyQualityGuard.guardExternalPayload(
                        userMessage = cleanedInboundText,
                        activeProduct = effectiveProductHint,
                        followUpKind = preEval.followUpKind,
                        rawReplyText = rawCandidateReply.orEmpty(),
                        parsedPayload = parsedSa
                    )
                    val selectedProduct = if (guarded.suppressedProductCard) null else candidateProduct
                    val categoryCard = if (guarded.suppressedCategoryCard) null else candidateCategoryCard

                    if (parsedSa != null && !guarded.suppressedProductCard && !guarded.suppressedCategoryCard) {
                        val shownIds = parsedSa.products.mapNotNull { it.productId }
                        if (shownIds.isNotEmpty()) {
                            conversationMemoryManager?.recordShownProductIds(convKey, shownIds)
                        }
                        parsedSa.activeContext?.let { ctx ->
                            conversationMemoryManager?.recordActiveKnowledgeContext(convKey, ctx)
                        }
                    }

                    val rawCaptionOrReply = when {
                        selectedProduct != null -> guarded.replyText.ifBlank { selectedProduct.buildCaption() }
                        categoryCard != null -> guarded.replyText.ifBlank {
                            categoryCard.buildCaption(
                                storeName = parsedSa?.storeName.orEmpty(),
                                includeCount = cardTemplate.showCategoryCount
                            )
                        }
                        else -> guarded.replyText
                    }
                    val finalCaptionOrReply = AiReplyTemplateFormatter.applyTemplates(rawCaptionOrReply, currentAiSettings)
                    val rawTextFallback = when {
                        selectedProduct != null -> parsedSa?.replyText?.takeIf { it.isNotBlank() }
                            ?: selectedProduct.buildTextFallbackReply()
                        categoryCard != null -> guarded.replyText.ifBlank {
                            categoryCard.buildTextFallbackReply(
                                storeName = parsedSa?.storeName.orEmpty(),
                                includeCount = cardTemplate.showCategoryCount
                            )
                        }
                        else -> finalCaptionOrReply
                    }
                    val textFallback = AiReplyTemplateFormatter.applyTemplates(rawTextFallback, currentAiSettings)
                    val loggedReply = when {
                        selectedProduct != null -> "[صورة منتج]\n$finalCaptionOrReply"
                        categoryCard != null -> "[صورة تصنيف]\n$finalCaptionOrReply"
                        else -> finalCaptionOrReply
                    }

                    val extraProducts = if (selectedProduct != null) {
                        imageCapableProducts.filterNot { prod ->
                            (prod.productId != null && prod.productId == selectedProduct.productId) ||
                                prod.imageUrl.equals(selectedProduct.imageUrl, ignoreCase = true)
                        }
                    } else {
                        emptyList()
                    }

                    recordPreSendEchoByKey(
                        convKey = convKey,
                        legacyConvKey = conversationKey(payload.packageName, payload.senderName),
                        replyText = loggedReply,
                        packageName = payload.packageName
                    )
                    val sendOutcome = when {
                        selectedProduct != null -> replyDispatcher.dispatchProductReply(
                            msgKey = msgKey,
                            targetPackage = payload.packageName,
                            senderName = payload.senderName,
                            responseType = parsedSa?.responseType ?: ResponseType.PRODUCT_IMAGE,
                            productMessage = selectedProduct,
                            fallbackTextReply = textFallback,
                            replyAction = payload.replyAction,
                            contentIntent = payload.contentIntent,
                            useAccessibilityFallback = useAccessibilityFallback,
                            directMethodLabel = "SmartAdvisor-DirectReply",
                            accessibilityTextMethodLabel = "SmartAdvisor-Accessibility",
                            accessibilityImageMethodLabel = "SmartAdvisor-ProductImage",
                            directSendInvoker = payload.directSendInvoker,
                            contentSendInvoker = payload.contentSendInvoker,
                            captionTextOverride = finalCaptionOrReply,
                            additionalProducts = extraProducts,
                            cardTemplate = cardTemplate
                        )
                        categoryCard != null -> replyDispatcher.dispatchCategoryCardReply(
                            msgKey = msgKey,
                            targetPackage = payload.packageName,
                            senderName = payload.senderName,
                            categoryCard = categoryCard,
                            captionText = finalCaptionOrReply,
                            fallbackTextReply = textFallback,
                            storeName = parsedSa?.storeName.orEmpty(),
                            replyAction = payload.replyAction,
                            contentIntent = payload.contentIntent,
                            useAccessibilityFallback = useAccessibilityFallback,
                            directMethodLabel = "SmartAdvisor-DirectReply",
                            accessibilityTextMethodLabel = "SmartAdvisor-Accessibility",
                            accessibilityImageMethodLabel = "SmartAdvisor-CategoryImage",
                            directSendInvoker = payload.directSendInvoker,
                            contentSendInvoker = payload.contentSendInvoker,
                            cardTemplate = cardTemplate
                        )
                        else -> replyDispatcher.dispatchReply(
                            msgKey = msgKey,
                            targetPackage = payload.packageName,
                            senderName = payload.senderName,
                            replyText = textFallback,
                            replyAction = payload.replyAction,
                            contentIntent = payload.contentIntent,
                            useAccessibilityFallback = useAccessibilityFallback,
                            directMethodLabel = if (webhookEnabled) "Webhook-DirectReply" else "SmartAdvisor-DirectReply",
                            accessibilityMethodLabel = if (webhookEnabled) "Webhook-Accessibility" else "SmartAdvisor-Accessibility",
                            directSendInvoker = payload.directSendInvoker,
                            contentSendInvoker = payload.contentSendInvoker
                        )
                    }
                    handleExternalSendOutcome(
                        sendOutcome = sendOutcome,
                        payload = payload,
                        msgKey = msgKey,
                        convKey = convKey,
                        webhookEnabled = webhookEnabled,
                        loggedReply = loggedReply,
                        activeProductHint = effectiveProductHint,
                        contextWindowPairs = contextWindowPairs,
                        externalTraceId = externalTraceId,
                        now = now
                    )
                }
            }
            is HttpTransport.Result.Conflict -> {
                idempotencyGuard.markDeliveryUnknown(msgKey)
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = payload.senderName,
                        packageName = payload.packageName,
                        incomingMessage = payload.messageText,
                        sentReply = "تعارض من الخادم (HTTP 409): الطلب قيد التنفيذ",
                        isGroup = payload.isGroup,
                        deliveryMethod = MessageQueueWorker.STATUS_DELIVERY_UNKNOWN,
                        timestamp = now,
                        msgKey = msgKey,
                        conversationKey = convKey
                    )
                )
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_DELIVERY_UNKNOWN)
            }
            is HttpTransport.Result.Failure -> {
                when (result.kind) {
                    HttpTransport.FailureKind.DELIVERY_UNKNOWN -> {
                        idempotencyGuard.markDeliveryUnknown(msgKey)
                        repository.recordReplyLog(
                            ReplyLogEntity(
                                senderName = payload.senderName,
                                packageName = payload.packageName,
                                incomingMessage = payload.messageText,
                                sentReply = result.error,
                                isGroup = payload.isGroup,
                                deliveryMethod = MessageQueueWorker.STATUS_DELIVERY_UNKNOWN,
                                timestamp = now,
                                msgKey = msgKey,
                                conversationKey = convKey
                            )
                        )
                        CoordinatorResult(msgKey, MessageQueueWorker.STATUS_DELIVERY_UNKNOWN)
                    }
                    HttpTransport.FailureKind.NON_RETRYABLE -> {
                        idempotencyGuard.markFailedConfirmed(msgKey)
                        repository.recordReplyLog(
                            ReplyLogEntity(
                                senderName = payload.senderName,
                                packageName = payload.packageName,
                                incomingMessage = payload.messageText,
                                sentReply = result.error,
                                isGroup = payload.isGroup,
                                deliveryMethod = MessageQueueWorker.STATUS_PERMANENTLY_FAILED,
                                timestamp = now,
                                msgKey = msgKey,
                                conversationKey = convKey
                            )
                        )
                        CoordinatorResult(msgKey, MessageQueueWorker.STATUS_PERMANENTLY_FAILED)
                    }
                    HttpTransport.FailureKind.FAILED_CONFIRMED,
                    HttpTransport.FailureKind.RATE_LIMITED -> {
                        idempotencyGuard.markFailedConfirmed(msgKey)
                        repository.recordReplyLog(
                            ReplyLogEntity(
                                senderName = payload.senderName,
                                packageName = payload.packageName,
                                incomingMessage = payload.messageText,
                                sentReply = result.error,
                                isGroup = payload.isGroup,
                                deliveryMethod = MessageQueueWorker.STATUS_FAILED_CONFIRMED,
                                timestamp = now,
                                retryCount = 0,
                                msgKey = msgKey,
                                conversationKey = convKey
                            )
                        )
                        scheduleQueueRetry(result.retryAfterMs ?: DEFAULT_QUEUE_DELAY_MS)
                        CoordinatorResult(msgKey, MessageQueueWorker.STATUS_FAILED_CONFIRMED)
                    }
                }
            }
        }
    }

    private suspend fun handleExternalSendOutcome(
        sendOutcome: ReplyDispatcher.SendOutcome,
        payload: NotificationPayload,
        msgKey: String,
        convKey: String,
        webhookEnabled: Boolean,
        loggedReply: String,
        activeProductHint: String,
        contextWindowPairs: Int,
        externalTraceId: String,
        now: Long
    ): CoordinatorResult {
        return when (sendOutcome) {
            is ReplyDispatcher.SendOutcome.Sent -> {
                diagnosticLogger?.logTrace(
                    traceId = externalTraceId,
                    operationType = "external_reply_dispatch",
                    stage = DiagnosticStage.STAGE_13_REPLY_DISPATCH_ACCEPTED,
                    outcome = DiagnosticOutcome.SUCCESS,
                    category = DiagnosticCategory.STAGE_PIPELINE,
                    description = "قُبل بدء الإرسال عبر ${sendOutcome.deliveryMethod}؛ لا يتوفر تأكيد تسليم من هذه النتيجة",
                    isVerboseStep = true
                )
                recordOutgoingReplyByKey(
                    convKey = convKey,
                    legacyConvKey = conversationKey(payload.packageName, payload.senderName),
                    replyText = loggedReply,
                    handoffProduct = activeProductHint
                )
                if (sendOutcome.isHandoff) {
                    conversationMemoryManager?.stagePendingAssistantTurn(
                        msgKey = msgKey,
                        conversationKey = convKey,
                        assistantReply = loggedReply,
                        isSandbox = false
                    )
                } else {
                    idempotencyGuard.markCompleted(msgKey)
                    conversationMemoryManager?.commitAssistantTurnImmediately(
                        conversationKey = convKey,
                        assistantReply = loggedReply,
                        contextWindowPairs = contextWindowPairs,
                        productOverride = activeProductHint,
                        isSandbox = false
                    )
                }
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = payload.senderName,
                        packageName = payload.packageName,
                        incomingMessage = payload.messageText,
                        sentReply = loggedReply,
                        isGroup = payload.isGroup,
                        deliveryMethod = sendOutcome.deliveryMethod,
                        timestamp = now,
                        msgKey = msgKey,
                        conversationKey = convKey,
                        sourceCategory = if (webhookEnabled) {
                            ReplySourceCategory.WEBHOOK.name
                        } else {
                            ReplySourceCategory.SMART_ADVISOR.name
                        }
                    )
                )
                CoordinatorResult(msgKey, sendOutcome.deliveryMethod, loggedReply, isHandled = true)
            }
            is ReplyDispatcher.SendOutcome.FailedConfirmed -> {
                diagnosticLogger?.logTrace(
                    traceId = externalTraceId,
                    operationType = "external_reply_dispatch",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.FAILURE,
                    category = DiagnosticCategory.REPLY_ANOMALY,
                    errorCode = "reply_not_displayed_in_ui",
                    description = "وصل الرد من الخادم ولم يظهر/يُرسل للمستخدم: ${sendOutcome.error}",
                    anomalies = listOf(DiagnosticAnomaly.REPLY_NOT_DISPLAYED_IN_UI)
                )
                idempotencyGuard.markFailedConfirmed(msgKey)
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = payload.senderName,
                        packageName = payload.packageName,
                        incomingMessage = payload.messageText,
                        sentReply = sendOutcome.error,
                        isGroup = payload.isGroup,
                        deliveryMethod = MessageQueueWorker.STATUS_FAILED_CONFIRMED,
                        timestamp = now,
                        msgKey = msgKey,
                        conversationKey = convKey
                    )
                )
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_FAILED_CONFIRMED)
            }
            is ReplyDispatcher.SendOutcome.DeliveryUnknown -> {
                diagnosticLogger?.logTrace(
                    traceId = externalTraceId,
                    operationType = "external_reply_dispatch",
                    stage = DiagnosticStage.STAGE_12_REPLY_DISPLAYED_TO_USER,
                    outcome = DiagnosticOutcome.UNKNOWN,
                    category = DiagnosticCategory.REPLY_ANOMALY,
                    errorCode = "reply_delivery_unknown",
                    description = "حالة عرض الرد الخارجي للمستخدم غير مؤكدة: ${sendOutcome.error}",
                    anomalies = listOf(DiagnosticAnomaly.REPLY_NOT_DISPLAYED_IN_UI)
                )
                idempotencyGuard.markDeliveryUnknown(msgKey)
                repository.recordReplyLog(
                    ReplyLogEntity(
                        senderName = payload.senderName,
                        packageName = payload.packageName,
                        incomingMessage = payload.messageText,
                        sentReply = sendOutcome.error,
                        isGroup = payload.isGroup,
                        deliveryMethod = MessageQueueWorker.STATUS_DELIVERY_UNKNOWN,
                        timestamp = now,
                        msgKey = msgKey,
                        conversationKey = convKey
                    )
                )
                CoordinatorResult(msgKey, MessageQueueWorker.STATUS_DELIVERY_UNKNOWN)
            }
        }
    }

    private suspend fun recordSkip(
        payload: NotificationPayload,
        msgKey: String,
        convKey: String,
        deliveryMethod: String,
        reason: String,
        now: Long
    ) {
        repository.recordReplyLog(
            ReplyLogEntity(
                senderName = payload.senderName,
                packageName = payload.packageName,
                incomingMessage = payload.messageText,
                sentReply = reason,
                isGroup = payload.isGroup,
                deliveryMethod = deliveryMethod,
                timestamp = now,
                msgKey = msgKey,
                conversationKey = convKey
            )
        )
    }

    private fun scheduleQueueRetry(delayMs: Long) {
        val customScheduler = queueScheduler
        if (customScheduler != null) {
            customScheduler.invoke(delayMs)
            return
        }
        val request = OneTimeWorkRequestBuilder<MessageQueueWorker>()
            .setInitialDelay(delayMs.coerceAtLeast(1_000L), TimeUnit.MILLISECONDS)
            .build()
        workManager.enqueueUniqueWork(
            MessageQueueWorker.WORK_NAME,
            ExistingWorkPolicy.KEEP,
            request
        )
    }

    private fun computeLeaseDurationMs(maxAttempts: Int, timeoutSeconds: Int): Long {
        val safeAttempts = maxAttempts.coerceIn(1, HttpTransport.MAX_ALLOWED_ATTEMPTS)
        val safeTimeoutSeconds = timeoutSeconds.coerceIn(
            HttpTransport.MIN_TIMEOUT_SECONDS,
            HttpTransport.MAX_TIMEOUT_SECONDS
        )
        val safeTimeoutMs = safeTimeoutSeconds * 1_000L
        val backoffSum = HttpTransport.totalBackoffMs(safeAttempts)
        val leaseMs = maxOf(
            IdempotencyGuard.DEFAULT_LEASE_MS,
            safeAttempts.toLong() * safeTimeoutMs + backoffSum + 10_000L
        )
        IdempotencyGuard.validateLeaseDuration(
            leaseDurationMs = leaseMs,
            maxAttempts = safeAttempts,
            callTimeoutMs = safeTimeoutMs,
            totalBackoffMs = backoffSum
        )
        return leaseMs
    }

    companion object {
        const val ECHO_WINDOW_MS = 2L * 60_000L
        const val DEFAULT_QUEUE_DELAY_MS = 5L * 60_000L

        private val BIDI_CONTROL_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069]")
        private val SUMMARY_REGEX = Regex(
            """^(?:لديك\s+)?\d+\s+(?:رسائل|رسالة)\s+جديدة$|^\d+\s+new\s+messages?$|^\d+\s+unread\s+messages?$""",
            RegexOption.IGNORE_CASE
        )
        private val CHECKING_MESSAGES_REGEX = Regex(
            """^(?:جار[ٍي]?\s+التحقق\s+من\s+رسائل\s+جديدة|checking\s+for\s+new\s+messages).*$""",
            RegexOption.IGNORE_CASE
        )
        private val REACTION_NOTIFICATION_REGEX = Regex(
            """^(?:تفاعل\s+بالرمز|تفاعلت?\s+مع\s+رسالتك|reacted\s+to\s+your\s+message).*$""",
            RegexOption.IGNORE_CASE
        )
        private val OTP_VERIFICATION_REGEX = Regex(
            """^(?:[\d\-\s]{3,12}\s+is\s+your\s+verification\s+code.*|.*(?:verification\s+code|رمز\s+التحقق|كود\s+التحقق).*)$""",
            RegexOption.IGNORE_CASE
        )
        private val PURE_MEDIA_OR_PLACEHOLDER_REGEX = Regex(
            """^(?:[\p{So}\p{Cn}\s]*)?(?:تم\s+إرسال\s+(?:\d+\s+)?(?:صورة|صور|ملصق|ملف|مستند|فيديو|مقطع\s+صوتي)|رسالة\s+صوتية\s*\([^)]*\)|مكالمة\s+(?:صوتية|مرئية)\s+فائتة|في\s+انتظار\s+هذه\s+الرسالة.*|missed\s+(?:voice|video)\s+call|waiting\s+for\s+this\s+message.*|image\s+omitted|audio\s+omitted|sticker\s+omitted|video\s+omitted|document\s+omitted)$""",
            RegexOption.IGNORE_CASE
        )
        private val HTML_TAG_REGEX = Regex("<[^>]+>")
        private val PERCENT_PROGRESS_REGEX = Regex("""^\d{1,3}\s*%$""")
        private val PROGRESS_OPERATION_REGEX = Regex(
            """^(?:جار[ٍي]?\s+(?:حذف|الحذف|النسخ\s+الاحتياطي|التنزيل|التحميل|المزامن[ةه]|التهيئ[ةه])|جاري\s+(?:حذف|الحذف|النسخ)|deleting\s+chat|backing\s+up).*$""",
            RegexOption.IGNORE_CASE
        )
        private val META_PRIVACY_BANNER_REGEX = Regex(
            """(?:بد[اأ]ت\s+هذه\s+الدردش[ةه]\s+من\s+[إا]علان\s+عل[ىي]\s+meta|تم\s+تشغيل\s+مشارك[ةه]\s+البيانات\s+لل[أا]نشط[ةه]\s+المتعلق[ةه]\s+بالعملاء|this\s+chat\s+started\s+from\s+an\s+ad\s+on\s+meta|data\s+sharing\s+for\s+customer\s+activity)""",
            RegexOption.IGNORE_CASE
        )
        private val AUTOMATED_BOT_OR_IVR_REGEX = Regex(
            """(?:عزيزي\s+العميل\s+ال[إا]دخال\s+غير\s+صالح|ال[إا]دخال\s+غير\s+صالح\s*[.!،]?\s*يرج[ىي]\s+المحاول[ةه]\s+مر[ةه]\s+[أا]خر[ىي]|الرجاء\s+[إا]دخال\s+رقم\s+الس[ؤو]ال\s+من\s+الخيارات\s+[أا]دناه|بطاق[ةه]\s+صراف\s+[آا]لي|تفعيل\s+حسابي\s+عبر\s+الصراف\s+ال[آا]لي|your\s+input\s+is\s+invalid\s*\.?\s*please\s+try\s+again|please\s+enter\s+the\s+question\s+number\s+from\s+the\s+options\s+below)""",
            RegexOption.IGNORE_CASE
        )
        private val SYSTEM_SENDERS = setOf(
            "واتساب للأعمال",
            "واتساب",
            "whatsapp business",
            "whatsapp",
            "alibaba.com",
            "kuraimiimb",
            "kuraimi",
            "alkuraimi",
            "بنك الكريمي",
            "الكريمي",
            "yemen mobile",
            "يمن موبايل",
            "sabafon",
            "سبأفون",
            "yemen net",
            "يمن نت",
            "onecash",
            "ون كاش",
            "floosak",
            "فلوسك",
            "jawali",
            "جوالي",
            "jaib"
        )
        private val AUTOMATED_SENDER_MARKERS = listOf(
            "kuraimi", "alkuraimi", "كريمي",
            "yemen mobile", "yemenmobile", "يمن موبايل",
            "sabafon", "سبأفون", "سبافون",
            "yemen net", "yemennet", "يمن نت",
            "onecash", "ون كاش",
            "floosak", "فلوسك",
            "jawali", "جوالي"
        )

        fun conversationKey(packageName: String, senderName: String): String =
            "${packageName.trim()}:${senderName.trim().lowercase()}"

        fun normalizeForComparison(text: String): String {
            val cleaned = text.replace(BIDI_CONTROL_REGEX, "")
            return IdempotencyGuard.normalizeText(cleaned)
        }

        fun isSummaryText(normalizedText: String): Boolean {
            return normalizedText.isNotEmpty() && SUMMARY_REGEX.matches(normalizedText)
        }

        fun isNonReplyableSystemNotification(senderName: String, messageText: String): Boolean {
            val cleanSender = senderName.replace(BIDI_CONTROL_REGEX, "").trim().lowercase()
            if (cleanSender in SYSTEM_SENDERS || AUTOMATED_SENDER_MARKERS.any { cleanSender.contains(it) }) {
                return true
            }
            val cleanText = messageText.replace(BIDI_CONTROL_REGEX, "")
                .replace(HTML_TAG_REGEX, " ")
                .replace(Regex("\\s+"), " ")
                .trim()
            if (cleanText.isEmpty()) {
                return true
            }
            if (!cleanText.any { it.isLetterOrDigit() }) {
                return true
            }
            if (PERCENT_PROGRESS_REGEX.matches(cleanText)) {
                return true
            }
            val normalizedText = normalizeForComparison(cleanText)
            if (isSummaryText(normalizedText)) {
                return true
            }
            return CHECKING_MESSAGES_REGEX.matches(cleanText) ||
                PROGRESS_OPERATION_REGEX.matches(cleanText) ||
                REACTION_NOTIFICATION_REGEX.matches(cleanText) ||
                OTP_VERIFICATION_REGEX.matches(cleanText) ||
                PURE_MEDIA_OR_PLACEHOLDER_REGEX.matches(cleanText) ||
                META_PRIVACY_BANNER_REGEX.containsMatchIn(cleanText) ||
                AUTOMATED_BOT_OR_IVR_REGEX.containsMatchIn(cleanText)
        }
    }
}
