package com.example.service

import android.app.Notification
import android.os.Build
import android.service.notification.NotificationListenerService
import android.service.notification.StatusBarNotification
import android.util.Log
import com.example.engine.DiagnosticCategory
import com.example.engine.DiagnosticOutcome
import com.example.engine.DiagnosticStage
import com.example.engine.DiagnosticTraceContext
import com.example.engine.InboundMessageCoalescer
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationEventClassifier
import com.example.engine.NotificationFilterAction
import com.example.engine.NotificationMessageExtractor
import com.example.engine.NotificationMetadataExtractor
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.SafeDiagnosticLogger
import dagger.hilt.android.AndroidEntryPoint
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import javax.inject.Inject

@AndroidEntryPoint
class AutoReplyNotificationListenerService : NotificationListenerService() {

    @Inject
    lateinit var notificationCoordinator: NotificationCoordinator

    @Inject
    lateinit var pendingReplyCoordinator: PendingReplyCoordinator

    @Inject
    lateinit var replyDispatcher: ReplyDispatcher

    @Inject
    lateinit var inboundMessageCoalescer: InboundMessageCoalescer

    @Inject
    lateinit var diagnosticLogger: SafeDiagnosticLogger

    private val serviceScope = CoroutineScope(SupervisorJob() + Dispatchers.IO)

    override fun onListenerConnected() {
        super.onListenerConnected()
        pendingReplyCoordinator.setNotificationListenerConnected(true)
    }

    override fun onListenerDisconnected() {
        pendingReplyCoordinator.setNotificationListenerConnected(false)
        super.onListenerDisconnected()
    }

    override fun onDestroy() {
        serviceScope.cancel()
        if (::inboundMessageCoalescer.isInitialized) {
            inboundMessageCoalescer.cancelAll()
        }
        super.onDestroy()
    }

    override fun onNotificationPosted(sbn: StatusBarNotification?) {
        val notification = sbn?.notification ?: return
        val pkg = sbn.packageName ?: return

        // Ignore our own app notifications and group summary rollups
        if (pkg == packageName) return
        if ((notification.flags and Notification.FLAG_GROUP_SUMMARY) != 0) return
        if ((notification.flags and Notification.FLAG_ONGOING_EVENT) != 0) return

        val extras = notification.extras ?: return
        val progressMax = extras.getInt(Notification.EXTRA_PROGRESS_MAX, 0)
        val progressIndeterminate = extras.getBoolean(Notification.EXTRA_PROGRESS_INDETERMINATE, false)
        if (progressMax > 0 || progressIndeterminate) return

        val eventDecision = NotificationEventClassifier.classify(
            NotificationEventClassifier.fromStatusBarNotification(sbn)
        )
        if (eventDecision.action == NotificationFilterAction.SKIP) {
            if (::diagnosticLogger.isInitialized) {
                diagnosticLogger.logTrace(
                    traceId = DiagnosticTraceContext.newTraceId(),
                    operationType = "notification_filter_skipped",
                    stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                    outcome = DiagnosticOutcome.UNKNOWN,
                    category = DiagnosticCategory.STAGE_PIPELINE,
                    errorCode = eventDecision.reasonCode,
                    description = "${eventDecision.reasonAr} ($pkg)"
                )
            }
            return
        }
        if (::diagnosticLogger.isInitialized) {
            diagnosticLogger.logTrace(
                traceId = DiagnosticTraceContext.newTraceId(),
                operationType = "notification_filter_allowed",
                stage = DiagnosticStage.STAGE_01_USER_MESSAGE_SENT,
                outcome = DiagnosticOutcome.SUCCESS,
                category = DiagnosticCategory.STAGE_PIPELINE,
                stageDetailCode = eventDecision.reasonCode,
                description = "${eventDecision.reasonAr} ($pkg)",
                isVerboseStep = true
            )
        }

        val initialTitle = extras.getCharSequence(Notification.EXTRA_TITLE)?.toString()?.trim().orEmpty()
        val conversationTitle = extras.getCharSequence(Notification.EXTRA_CONVERSATION_TITLE)?.toString()?.trim()
        val isGroupExplicit = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            extras.getBoolean(Notification.EXTRA_IS_GROUP_CONVERSATION, false)
        } else {
            !conversationTitle.isNullOrEmpty()
        }
        val isGroup = isGroupExplicit || (!conversationTitle.isNullOrEmpty() && conversationTitle != initialTitle)

        val extracted = NotificationMessageExtractor.extractFromNotification(
            notification = notification,
            rawTitle = initialTitle,
            conversationTitle = conversationTitle,
            isGroup = isGroup
        )
        if (extracted == null) {
            val selfEvent = NotificationMessageExtractor.extractSelfOutgoingEvent(
                notification = notification,
                rawTitle = initialTitle,
                conversationTitle = conversationTitle
            )
            if (selfEvent != null) {
                val rawTitleSelf = selfEvent.effectiveRawTitle
                val senderSelf = if (isGroup && !conversationTitle.isNullOrEmpty()) {
                    conversationTitle
                } else {
                    rawTitleSelf
                }
                val selfMeta = NotificationMetadataExtractor.extract(
                    sbn = sbn,
                    rawTitle = rawTitleSelf
                )
                val phoneSelf = selfMeta.phoneNumber.ifBlank { extractPhoneIfPresent(rawTitleSelf) }
                serviceScope.launch {
                    runCatching {
                        notificationCoordinator.onSelfOutgoingNotification(
                            packageName = pkg,
                            senderName = senderSelf,
                            rawTitle = rawTitleSelf,
                            phone = phoneSelf,
                            groupName = conversationTitle,
                            isGroup = isGroup,
                            messageText = selfEvent.messageText
                        )
                    }.onFailure { err ->
                        Log.w(TAG, "Error handling self-outgoing notification", err)
                    }
                }
            }
            return
        }

        val rawTitle = extracted.effectiveRawTitle
        val messageText = extracted.messageText
        if (rawTitle.isEmpty() || messageText.isEmpty()) return

        val senderName = if (isGroup && !conversationTitle.isNullOrEmpty()) {
            conversationTitle
        } else {
            rawTitle
        }

        val replyAction = notification.actions?.firstOrNull { action ->
            action.remoteInputs?.isNotEmpty() == true
        }
        val channelMeta = NotificationMetadataExtractor.extract(
            sbn = sbn,
            rawTitle = rawTitle
        )
        val extractedPhone = channelMeta.phoneNumber.ifBlank { extractPhoneIfPresent(rawTitle) }

        val payload = NotificationPayload(
            packageName = pkg,
            sbnKey = sbn.key.orEmpty(),
            notificationId = sbn.id.toString(),
            senderName = senderName,
            rawTitle = rawTitle,
            messageText = messageText,
            phone = extractedPhone,
            groupName = conversationTitle,
            isGroup = isGroup,
            replyAction = replyAction,
            contentIntent = notification.contentIntent,
            messageTimestampMs = extracted.messageTimestampMs,
            telegramUsername = channelMeta.telegramUsername,
            telegramUserId = channelMeta.telegramUserId,
            telegramChatId = channelMeta.telegramChatId,
            whatsappJid = channelMeta.whatsappJid,
            subText = channelMeta.subText
        )

        inboundMessageCoalescer.submit(payload) { coalescedPayload ->
            runCatching {
                notificationCoordinator.process(coalescedPayload)
            }.onFailure { err ->
                Log.e(TAG, "Error handling posted notification", err)
            }
        }
    }

    suspend fun sendReplyViaBestMethod(
        sbn: StatusBarNotification,
        reply: String,
        app: String,
        sender: String,
        msgKey: String = "",
        useAccessibilityFallback: Boolean = true
    ): ReplyDispatcher.SendOutcome {
        val notification = sbn.notification
        val replyAction = notification.actions?.firstOrNull { action ->
            action.remoteInputs?.isNotEmpty() == true
        }
        return replyDispatcher.dispatchReply(
            msgKey = msgKey,
            targetPackage = app,
            senderName = sender,
            replyText = reply,
            replyAction = replyAction,
            contentIntent = notification.contentIntent,
            useAccessibilityFallback = useAccessibilityFallback,
            directMethodLabel = "Webhook-DirectReply",
            accessibilityMethodLabel = "Webhook-Accessibility"
        )
    }

    private fun extractPhoneIfPresent(rawTitle: String): String {
        val cleaned = rawTitle.trim()
        return if (PHONE_REGEX.matches(cleaned)) cleaned else ""
    }

    companion object {
        private const val TAG = "AutoReplyNotifService"
        private val PHONE_REGEX = Regex("""^\+?\d[\d\s\-()]{6,}$""")
    }
}
