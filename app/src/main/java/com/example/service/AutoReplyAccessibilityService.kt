package com.example.service

import android.accessibilityservice.AccessibilityService
import android.accessibilityservice.GestureDescription
import android.content.Intent
import android.graphics.Path
import android.graphics.Rect
import android.net.Uri
import android.os.Bundle
import android.util.Log
import android.view.accessibility.AccessibilityEvent
import android.view.accessibility.AccessibilityNodeInfo
import com.example.data.local.entity.DedupKeyEntity
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.repository.AutoMateRepository
import com.example.engine.ConversationMemoryManager
import com.example.engine.IdempotencyGuard
import com.example.engine.ImageDeliveryState
import com.example.engine.PendingAccessibilityReply
import com.example.engine.PendingReplyCoordinator
import com.example.media.ProductImageCacheManager
import com.example.worker.MessageQueueWorker
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withTimeoutOrNull
import java.util.Collections
import java.util.concurrent.ConcurrentHashMap
import kotlin.coroutines.resume

class AutoReplyAccessibilityService : AccessibilityService() {

    @EntryPoint
    @InstallIn(SingletonComponent::class)
    interface AccessibilityEntryPoint {
        fun pendingReplyCoordinator(): PendingReplyCoordinator
        fun idempotencyGuard(): IdempotencyGuard
        fun conversationMemoryManager(): ConversationMemoryManager
        fun productImageCacheManager(): ProductImageCacheManager
        fun autoMateRepository(): AutoMateRepository
    }

    internal enum class PostSendStatus {
        CONFIRMED,
        FAILED_PRE_SEND,
        AMBIGUOUS
    }

    private val entryPoint: AccessibilityEntryPoint by lazy {
        EntryPointAccessors.fromApplication(
            applicationContext,
            AccessibilityEntryPoint::class.java
        )
    }

    private val coordinator: PendingReplyCoordinator by lazy {
        entryPoint.pendingReplyCoordinator()
    }

    private val idempotencyGuard: IdempotencyGuard by lazy {
        entryPoint.idempotencyGuard()
    }

    private val conversationMemoryManager: ConversationMemoryManager? by lazy {
        runCatching { entryPoint.conversationMemoryManager() }.getOrNull()
    }

    private val productImageCacheManager: ProductImageCacheManager? by lazy {
        runCatching { entryPoint.productImageCacheManager() }.getOrNull()
    }

    private val repository: AutoMateRepository? by lazy {
        runCatching { entryPoint.autoMateRepository() }.getOrNull()
    }

    private val serviceScope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val activePendingIds: MutableSet<Long> = Collections.newSetFromMap(ConcurrentHashMap())

    override fun onServiceConnected() {
        super.onServiceConnected()
        activeInstance = this
        coordinator.setAccessibilityConnected(true)
    }

    override fun onDestroy() {
        if (activeInstance === this) {
            activeInstance = null
        }
        coordinator.setAccessibilityConnected(false)
        serviceScope.cancel()
        super.onDestroy()
    }

    override fun onInterrupt() {
        // No-op
    }

    fun triggerPendingCheck(packageName: String) {
        serviceScope.launch {
            val delays = listOf(350L, 950L, 1800L)
            for (waitMs in delays) {
                delay(waitMs)
                if (coordinator.peekValidForPackage(packageName) == null) return@launch
                val currentRoot = runCatching { rootInActiveWindow }.getOrNull() ?: continue
                val handled = handleEventInternal(
                    eventPackage = packageName,
                    rootNode = currentRoot
                )
                if (handled || coordinator.peekValidForPackage(packageName) == null) {
                    return@launch
                }
            }
        }
    }

    override fun onAccessibilityEvent(event: AccessibilityEvent?) {
        if (event == null) return
        val pkg = event.packageName?.toString()?.trim() ?: return
        val pending = coordinator.peekValidForPackage(pkg) ?: return
        if (pending.id in activePendingIds) return
        val rootNode = rootInActiveWindow ?: return
        val eventTitle = event.text?.firstOrNull()

        serviceScope.launch {
            handleEventInternal(
                eventPackage = pkg,
                rootNode = rootNode,
                eventTitleFallback = eventTitle
            )
        }
    }

    internal suspend fun handleEventInternal(
        eventPackage: String?,
        rootNode: AccessibilityNodeInfo?,
        coordinatorOverride: PendingReplyCoordinator = coordinator,
        idempotencyGuardOverride: IdempotencyGuard = idempotencyGuard,
        rootPackageOverride: String? = null,
        eventTitleFallback: CharSequence? = null,
        windowTitleOverride: CharSequence? = null,
        clockMs: () -> Long = { System.currentTimeMillis() },
        sendButtonDelayMs: Long = 220L,
        memoryManagerOverride: ConversationMemoryManager? = null,
        cacheManagerOverride: ProductImageCacheManager? = null,
        stepDelayMs: Long = 450L,
        postSendVerifyDelayMs: Long = 250L,
        rootProvider: (() -> AccessibilityNodeInfo?)? = null,
        postSendVerifier: ((AccessibilityNodeInfo?) -> PostSendStatus)? = null,
        windowsProvider: (() -> List<AccessibilityNodeInfo>)? = null,
        quickReplyPollIntervalMs: Long = QUICK_REPLY_POLL_INTERVAL_MS,
        quickReplyPopupTimeoutMs: Long = QUICK_REPLY_POPUP_TIMEOUT_MS,
        quickReplyLoadTimeoutMs: Long = QUICK_REPLY_LOAD_TIMEOUT_MS,
        quickReplyStableChecks: Int = QUICK_REPLY_STABLE_CHECKS
    ): Boolean {
        val pkg = eventPackage?.trim().orEmpty()
        if (pkg.isEmpty()) return false
        val root = rootNode ?: return false

        val rootPkg = (rootPackageOverride ?: root.packageName?.toString())?.trim().orEmpty()
        if (rootPkg.isNotEmpty() && rootPkg != pkg) return false

        val pending = coordinatorOverride.peekValidForPackage(pkg) ?: return false
        if (pending.targetPackage != pkg) return false

        val resolvedMemoryManager = memoryManagerOverride ?: conversationMemoryManager
        val resolvedCacheManager = cacheManagerOverride ?: productImageCacheManager

        // I4: TTL > 30s -> reject & drop
        if (clockMs() - pending.createdAtMs > PendingReplyCoordinator.REPLY_EXPIRY_MS) {
            coordinatorOverride.consumeAtomic(pending.id)
            resolvedMemoryManager?.discardPendingHandoffTurn(pending.msgKey)
            cleanupAllStagedMedia(pending, resolvedCacheManager)
            return false
        }

        // I4: dedup_keys SEND_SENT / DELIVERY_UNKNOWN / COMPLETED -> reject & drop
        if (pending.msgKey.isNotBlank()) {
            val dedupEntry = idempotencyGuardOverride.getEntry(pending.msgKey)
            if (dedupEntry != null && isBlockedDedupState(dedupEntry)) {
                coordinatorOverride.consumeAtomic(pending.id)
                cleanupAllStagedMedia(pending, resolvedCacheManager)
                return false
            }
        }

        // I4: Open conversation title must match senderName (best-effort; unverified -> do not write)
        if (!matchesOpenConversation(root, pending.senderName, eventTitleFallback, windowTitleOverride)) {
            return false
        }

        if (pending.isQuickReply) {
            if (!activePendingIds.add(pending.id)) return false
            if (!coordinatorOverride.consumeAtomic(pending.id)) {
                activePendingIds.remove(pending.id)
                return false
            }
            return try {
                performQuickReplyFlow(
                    pending = pending,
                    initialRoot = root,
                    coordinatorOverride = coordinatorOverride,
                    idempotencyGuardOverride = idempotencyGuardOverride,
                    memoryManagerOverride = resolvedMemoryManager,
                    clockMs = clockMs,
                    pollIntervalMs = quickReplyPollIntervalMs,
                    popupWaitTimeoutMs = quickReplyPopupTimeoutMs,
                    mediaLoadTimeoutMs = quickReplyLoadTimeoutMs,
                    stableReadyChecksRequired = quickReplyStableChecks,
                    postSendVerifyDelayMs = postSendVerifyDelayMs,
                    rootProvider = rootProvider ?: { runCatching { rootInActiveWindow }.getOrNull() },
                    windowsProvider = windowsProvider ?: {
                        runCatching { windows.mapNotNull { it.root } }.getOrDefault(emptyList())
                    },
                    postSendVerifier = postSendVerifier
                )
            } finally {
                activePendingIds.remove(pending.id)
            }
        }

        val pendingUri = pending.imageUri
        if (!pendingUri.isNullOrBlank()) {
            // I5: Atomic single-use removal BEFORE acting
            if (!coordinatorOverride.consumeAtomic(pending.id)) return false
            return performProductImageFlow(
                pending = pending,
                initialRoot = root,
                coordinatorOverride = coordinatorOverride,
                idempotencyGuardOverride = idempotencyGuardOverride,
                memoryManagerOverride = resolvedMemoryManager,
                cacheManagerOverride = resolvedCacheManager,
                stepDelayMs = stepDelayMs,
                postSendVerifyDelayMs = postSendVerifyDelayMs,
                rootProvider = rootProvider ?: { runCatching { rootInActiveWindow }.getOrNull() },
                postSendVerifier = postSendVerifier
            )
        }

        val editNode = findEditableInputNode(root) ?: return false

        // I5: Atomic removal BEFORE writing; if taken concurrently, abort with zero writes
        if (!coordinatorOverride.consumeAtomic(pending.id)) {
            return false
        }

        val args = Bundle().apply {
            putCharSequence(
                AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE,
                pending.replyText
            )
        }
        editNode.performAction(AccessibilityNodeInfo.ACTION_FOCUS)
        val textApplied = editNode.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, args)
        if (!textApplied) return false

        if (sendButtonDelayMs > 0L) {
            delay(sendButtonDelayMs)
        }

        val refreshedRoot = rootProvider?.invoke()
            ?: runCatching { rootInActiveWindow }.getOrNull()
            ?: root
        val sendNode = findSendButtonNode(refreshedRoot)
        if (sendNode != null && sendNode.performAction(AccessibilityNodeInfo.ACTION_CLICK)) {
            coordinatorOverride.markServiceActivity()
            // I6: Update sendState = SEND_SENT & STATE_COMPLETED ONLY upon successful Accessibility send
            if (pending.msgKey.isNotBlank()) {
                idempotencyGuardOverride.updateSendState(pending.msgKey, DedupKeyEntity.SEND_SENT)
                idempotencyGuardOverride.markCompleted(pending.msgKey)
                resolvedMemoryManager?.confirmHandoffTurnSent(pending.msgKey)
            }
            return true
        }
        return false
    }

    fun sendReply(
        packageName: String,
        message: String,
        senderName: String = "",
        msgKey: String = ""
    ) {
        val reply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = packageName,
            senderName = senderName,
            replyText = message
        )
        coordinator.enqueue(reply)
        serviceScope.launch {
            val currentRoot = rootInActiveWindow
            if (currentRoot?.packageName?.toString() == packageName &&
                matchesOpenConversation(currentRoot, senderName)
            ) {
                val handled = handleEventInternal(
                    eventPackage = packageName,
                    rootNode = currentRoot
                )
                if (handled) return@launch
            }
            launchPackage(packageName)
        }
    }

    fun sendImage(
        packageName: String,
        imageUri: Uri,
        caption: String = "",
        senderName: String = "",
        msgKey: String = ""
    ) {
        val pending = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = packageName,
            senderName = senderName,
            replyText = caption,
            imageUri = imageUri.toString(),
            requireCaptionBeforeSend = caption.isNotBlank()
        )
        coordinator.enqueue(pending)
        serviceScope.launch {
            launchPackage(packageName)
            delay(700L)
            val root = runCatching { rootInActiveWindow }.getOrNull() ?: return@launch
            if (senderName.isNotBlank()) {
                handleEventInternal(
                    eventPackage = packageName,
                    rootNode = root
                )
            } else if (coordinator.consumeAtomic(pending.id)) {
                performProductImageFlow(
                    pending = pending,
                    initialRoot = root,
                    coordinatorOverride = coordinator,
                    idempotencyGuardOverride = idempotencyGuard,
                    memoryManagerOverride = conversationMemoryManager,
                    cacheManagerOverride = productImageCacheManager,
                    stepDelayMs = 450L,
                    postSendVerifyDelayMs = 250L,
                    rootProvider = { runCatching { rootInActiveWindow }.getOrNull() },
                    postSendVerifier = null
                )
            }
        }
    }

    private fun launchPackage(packageName: String) {
        val launchIntent = packageManager.getLaunchIntentForPackage(packageName) ?: return
        launchIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        runCatching { startActivity(launchIntent) }
    }

    private suspend fun performProductImageFlow(
        pending: PendingAccessibilityReply,
        initialRoot: AccessibilityNodeInfo,
        coordinatorOverride: PendingReplyCoordinator,
        idempotencyGuardOverride: IdempotencyGuard,
        memoryManagerOverride: ConversationMemoryManager?,
        cacheManagerOverride: ProductImageCacheManager?,
        stepDelayMs: Long,
        postSendVerifyDelayMs: Long,
        rootProvider: () -> AccessibilityNodeInfo?,
        postSendVerifier: ((AccessibilityNodeInfo?) -> PostSendStatus)?
    ): Boolean {
        fun recordState(state: ImageDeliveryState) {
            if (pending.msgKey.isNotBlank()) {
                coordinatorOverride.recordDeliveryState(pending.msgKey, state)
            }
        }

        suspend fun failPreSend(reason: String): Boolean {
            Log.w(TAG, "Product image pre-send failure: $reason")
            recordState(ImageDeliveryState.FAILED)
            if (pending.msgKey.isNotBlank()) {
                idempotencyGuardOverride.updateSendState(
                    pending.msgKey,
                    DedupKeyEntity.SEND_FAILED_CONFIRMED
                )
            }
            memoryManagerOverride?.discardPendingHandoffTurn(pending.msgKey)
            cleanupAllStagedMedia(pending, cacheManagerOverride)
            runCatching { pending.onPreSendImageFailure?.invoke() }
                .onFailure { err -> Log.e(TAG, "Pre-send text fallback invocation failed", err) }
            return false
        }

        val primaryResult = executeSingleImageSendStep(
            startRoot = initialRoot,
            captionText = pending.replyText,
            requireCaptionBeforeSend = pending.requireCaptionBeforeSend,
            thumbnailIndex = 0,
            isPrimaryItem = true,
            pending = pending,
            coordinatorOverride = coordinatorOverride,
            idempotencyGuardOverride = idempotencyGuardOverride,
            memoryManagerOverride = memoryManagerOverride,
            cacheManagerOverride = cacheManagerOverride,
            stepDelayMs = stepDelayMs,
            postSendVerifyDelayMs = postSendVerifyDelayMs,
            rootProvider = rootProvider,
            postSendVerifier = postSendVerifier,
            recordState = ::recordState,
            failPreSend = ::failPreSend
        )
        if (!primaryResult) {
            return false
        }

        recordState(ImageDeliveryState.SENT)
        coordinatorOverride.markServiceActivity()
        if (pending.msgKey.isNotBlank()) {
            idempotencyGuardOverride.updateSendState(pending.msgKey, DedupKeyEntity.SEND_SENT)
            idempotencyGuardOverride.markCompleted(pending.msgKey)
            memoryManagerOverride?.confirmHandoffTurnSent(pending.msgKey)
        }
        runCatching { cacheManagerOverride?.cleanupStagedMedia(pending.mediaStoreUri) }

        if (pending.additionalMediaItems.isNotEmpty()) {
            for ((extraIndex, extraItem) in pending.additionalMediaItems.withIndex()) {
                if (stepDelayMs > 0L) delay(stepDelayMs)
                val nextRoot = runCatching { rootProvider() }.getOrNull() ?: initialRoot
                runCatching {
                    executeSingleImageSendStep(
                        startRoot = nextRoot,
                        captionText = extraItem.caption,
                        requireCaptionBeforeSend = extraItem.caption.isNotBlank(),
                        thumbnailIndex = extraIndex + 1,
                        isPrimaryItem = false,
                        pending = pending,
                        coordinatorOverride = coordinatorOverride,
                        idempotencyGuardOverride = idempotencyGuardOverride,
                        memoryManagerOverride = memoryManagerOverride,
                        cacheManagerOverride = cacheManagerOverride,
                        stepDelayMs = stepDelayMs,
                        postSendVerifyDelayMs = postSendVerifyDelayMs,
                        rootProvider = rootProvider,
                        postSendVerifier = null,
                        recordState = { _ -> },
                        failPreSend = { reason ->
                            Log.w(TAG, "Additional product image #${extraIndex + 2} skipped: $reason")
                            false
                        }
                    )
                }.onFailure { err ->
                    Log.w(TAG, "Additional product image #${extraIndex + 2} threw exception", err)
                }
                runCatching { cacheManagerOverride?.cleanupStagedMedia(extraItem.mediaStoreUri) }
            }
        }
        return true
    }

    private suspend fun executeSingleImageSendStep(
        startRoot: AccessibilityNodeInfo,
        captionText: String,
        requireCaptionBeforeSend: Boolean,
        thumbnailIndex: Int,
        isPrimaryItem: Boolean,
        pending: PendingAccessibilityReply,
        coordinatorOverride: PendingReplyCoordinator,
        idempotencyGuardOverride: IdempotencyGuard,
        memoryManagerOverride: ConversationMemoryManager?,
        cacheManagerOverride: ProductImageCacheManager?,
        stepDelayMs: Long,
        postSendVerifyDelayMs: Long,
        rootProvider: () -> AccessibilityNodeInfo?,
        postSendVerifier: ((AccessibilityNodeInfo?) -> PostSendStatus)?,
        recordState: (ImageDeliveryState) -> Unit,
        failPreSend: suspend (String) -> Boolean
    ): Boolean {
        // Step 1: Click attachment icon -> OPENING_ATTACHMENTS (supports WhatsApp & Telegram)
        if (isPrimaryItem) {
            recordState(ImageDeliveryState.OPENING_ATTACHMENTS)
        }
        val attachNode = findByViewId(startRoot, ATTACH_VIEW_ID_FRAGMENTS)
            ?: findByText(startRoot, ATTACH_LABEL_KEYWORDS)

        val attachClicked = runCatching {
            attachNode?.performAction(AccessibilityNodeInfo.ACTION_CLICK) == true
        }.getOrDefault(false)
        if (!attachClicked) {
            return failPreSend("تعذر النقر على زر المرفقات")
        }

        if (stepDelayMs > 0L) delay(stepDelayMs)

        // Step 2: Select Gallery option OR directly use inline media sheet (Telegram shows thumbnails immediately)
        val galleryRoot = rootProvider() ?: startRoot
        val galleryNode = findByText(
            galleryRoot,
            listOf("gallery", "photos", "المعرض", "معرض", "صور")
        ) ?: findByViewId(galleryRoot, listOf("gallery", "pick_from_gallery", "photos"))

        val pickerRoot: AccessibilityNodeInfo = if (galleryNode != null) {
            val galleryClicked = runCatching {
                galleryNode.performAction(AccessibilityNodeInfo.ACTION_CLICK) == true
            }.getOrDefault(false)
            if (!galleryClicked) {
                return failPreSend("تعذر فتح المعرض لاختيار صورة المنتج")
            }
            if (stepDelayMs > 0L) delay(stepDelayMs)
            rootProvider() ?: galleryRoot
        } else {
            val inlineThumbnails = collectMediaThumbnailNodes(galleryRoot)
            if (inlineThumbnails.isEmpty()) {
                return failPreSend("تعذر فتح المعرض لاختيار صورة المنتج")
            }
            galleryRoot
        }

        // Step 3: Select image thumbnail (supports multi-product distinct indices) -> IMAGE_SELECTED
        val mediaCandidates = collectMediaThumbnailNodes(pickerRoot)
        val mediaNode = mediaCandidates.getOrNull(thumbnailIndex) ?: mediaCandidates.firstOrNull()
        val mediaClicked = runCatching {
            mediaNode?.performAction(AccessibilityNodeInfo.ACTION_CLICK) == true
        }.getOrDefault(false)
        if (!mediaClicked) {
            return failPreSend("تعذر اختيار صورة المنتج من المعرض")
        }
        if (isPrimaryItem) {
            recordState(ImageDeliveryState.IMAGE_SELECTED)
        }

        if (stepDelayMs > 0L) delay(stepDelayMs)

        // Step 4: CRITICAL SAFETY GATE — Enter caption BEFORE clicking Send
        val previewRoot = rootProvider() ?: pickerRoot
        val needsCaption = requireCaptionBeforeSend || captionText.isNotBlank()
        if (needsCaption) {
            val captionNode = findCaptionInputNode(previewRoot)
                ?: return failPreSend("لم يتم العثور على حقل التعليق المصاحب للصورة؛ تم إلغاء إرسال الصورة")
            val focused = runCatching {
                captionNode.performAction(AccessibilityNodeInfo.ACTION_FOCUS)
            }.getOrDefault(false)
            if (!focused && captionNode.isFocusable) {
                Log.d(TAG, "Caption focus returned false, attempting SET_TEXT directly")
            }
            val args = Bundle().apply {
                putCharSequence(
                    AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE,
                    captionText
                )
            }
            val captionApplied = runCatching {
                captionNode.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, args)
            }.getOrDefault(false)
            if (!captionApplied) {
                return failPreSend("فشل إدخال التعليق المصاحب للصورة؛ لن يتم إرسال صورة بلا نص")
            }
            if (isPrimaryItem) {
                recordState(ImageDeliveryState.CAPTION_ENTERED)
            }
            if (stepDelayMs > 0L) delay(stepDelayMs)
        }

        // Step 5: Find and click Send button -> SENDING -> SENT / FAILED / DELIVERY_UNKNOWN
        val sendRoot = rootProvider() ?: previewRoot
        val sendButton = findSendButtonNode(sendRoot)
            ?: findByText(sendRoot, listOf("إرسال", "ارسال", "send"))
            ?: return failPreSend("لم يتم العثور على زر الإرسال بعد إدخال التعليق")

        if (isPrimaryItem) {
            recordState(ImageDeliveryState.SENDING)
        }
        val clickAttempt = runCatching {
            sendButton.performAction(AccessibilityNodeInfo.ACTION_CLICK)
        }
        if (clickAttempt.isFailure) {
            return if (isPrimaryItem) {
                handleAmbiguousImageSend(
                    pending = pending,
                    coordinatorOverride = coordinatorOverride,
                    idempotencyGuardOverride = idempotencyGuardOverride,
                    memoryManagerOverride = memoryManagerOverride,
                    cacheManagerOverride = cacheManagerOverride,
                    reason = clickAttempt.exceptionOrNull()?.message ?: "استثناء بعد الضغط على زر الإرسال"
                )
            } else {
                false
            }
        }
        if (clickAttempt.getOrDefault(false) != true) {
            return failPreSend("تعذر تفعيل زر إرسال الصورة")
        }

        if (postSendVerifyDelayMs > 0L) {
            delay(postSendVerifyDelayMs)
        }

        if (postSendVerifier != null) {
            val verifyRoot = runCatching { rootProvider() }.getOrNull() ?: sendRoot
            when (postSendVerifier.invoke(verifyRoot)) {
                PostSendStatus.CONFIRMED -> Unit
                PostSendStatus.FAILED_PRE_SEND -> {
                    return failPreSend("فشل مؤكد في شاشة الإرسال قبل التسليم")
                }
                PostSendStatus.AMBIGUOUS -> {
                    return handleAmbiguousImageSend(
                        pending = pending,
                        coordinatorOverride = coordinatorOverride,
                        idempotencyGuardOverride = idempotencyGuardOverride,
                        memoryManagerOverride = memoryManagerOverride,
                        cacheManagerOverride = cacheManagerOverride,
                        reason = "نتيجة إرسال الصورة غير مؤكدة بعد النقر على الإرسال"
                    )
                }
            }
        }
        return true
    }

    private suspend fun cleanupAllStagedMedia(
        pending: PendingAccessibilityReply,
        cacheManagerOverride: ProductImageCacheManager?
    ) {
        val manager = cacheManagerOverride ?: return
        runCatching { manager.cleanupStagedMedia(pending.mediaStoreUri) }
        pending.additionalMediaItems.forEach { item ->
            runCatching { manager.cleanupStagedMedia(item.mediaStoreUri) }
        }
    }

    private suspend fun handleAmbiguousImageSend(
        pending: PendingAccessibilityReply,
        coordinatorOverride: PendingReplyCoordinator,
        idempotencyGuardOverride: IdempotencyGuard,
        memoryManagerOverride: ConversationMemoryManager?,
        cacheManagerOverride: ProductImageCacheManager?,
        reason: String
    ): Boolean {
        Log.e(TAG, "Product image send ambiguous -> DELIVERY_UNKNOWN (blocking retries & fallback): $reason")
        if (pending.msgKey.isNotBlank()) {
            coordinatorOverride.recordDeliveryState(pending.msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
            idempotencyGuardOverride.markDeliveryUnknown(pending.msgKey)
        }
        memoryManagerOverride?.discardPendingHandoffTurn(pending.msgKey)
        cleanupAllStagedMedia(pending, cacheManagerOverride)
        return false
    }

    private suspend fun performQuickReplyFlow(
        pending: PendingAccessibilityReply,
        initialRoot: AccessibilityNodeInfo,
        coordinatorOverride: PendingReplyCoordinator,
        idempotencyGuardOverride: IdempotencyGuard,
        memoryManagerOverride: ConversationMemoryManager?,
        clockMs: () -> Long,
        pollIntervalMs: Long,
        popupWaitTimeoutMs: Long,
        mediaLoadTimeoutMs: Long,
        stableReadyChecksRequired: Int,
        postSendVerifyDelayMs: Long,
        rootProvider: () -> AccessibilityNodeInfo?,
        windowsProvider: () -> List<AccessibilityNodeInfo>,
        postSendVerifier: ((AccessibilityNodeInfo?) -> PostSendStatus)?
    ): Boolean {
        val command = ReplyRuleEntity.normalizeQuickReplyCommand(pending.replyText)
        val shortcut = ReplyRuleEntity.extractQuickReplyShortcut(command)

        fun recordState(state: ImageDeliveryState) {
            if (pending.msgKey.isNotBlank()) {
                coordinatorOverride.recordDeliveryState(pending.msgKey, state)
            }
        }

        fun collectRoots(fallback: AccessibilityNodeInfo): List<AccessibilityNodeInfo> {
            val out = mutableListOf<AccessibilityNodeInfo>()
            fun addUnique(node: AccessibilityNodeInfo?) {
                if (node == null) return
                val nodePkg = node.packageName?.toString()?.trim().orEmpty()
                if (nodePkg.isNotEmpty() && nodePkg != pending.targetPackage) return
                if (out.none { it === node }) {
                    out += node
                }
            }
            addUnique(runCatching { rootProvider() }.getOrNull())
            runCatching { windowsProvider() }.getOrDefault(emptyList()).forEach { addUnique(it) }
            if (out.isEmpty()) addUnique(fallback)
            return out
        }

        suspend fun performRobustClick(node: AccessibilityNodeInfo): Boolean {
            val directClicked = runCatching {
                node.performAction(AccessibilityNodeInfo.ACTION_CLICK)
            }.getOrDefault(false)
            if (directClicked) return true

            if (activeInstance !== this@AutoReplyAccessibilityService) return false
            val rect = Rect()
            runCatching { node.getBoundsInScreen(rect) }
            if (rect.isEmpty || rect.width() <= 0 || rect.height() <= 0) return false

            val tapPath = Path().apply {
                moveTo(rect.exactCenterX(), rect.exactCenterY())
            }
            val gesture = GestureDescription.Builder()
                .addStroke(GestureDescription.StrokeDescription(tapPath, 0L, 60L))
                .build()

            return withTimeoutOrNull(1_000L) {
                suspendCancellableCoroutine<Boolean> { cont ->
                    val dispatched = runCatching {
                        dispatchGesture(
                            gesture,
                            object : GestureResultCallback() {
                                override fun onCompleted(gestureDescription: GestureDescription?) {
                                    if (cont.isActive) cont.resume(true)
                                }

                                override fun onCancelled(gestureDescription: GestureDescription?) {
                                    if (cont.isActive) cont.resume(false)
                                }
                            },
                            null
                        )
                    }.getOrDefault(false)
                    if (!dispatched && cont.isActive) {
                        cont.resume(false)
                    }
                }
            } ?: false
        }

        suspend fun enterQuickReplyCommand(
            targetNode: AccessibilityNodeInfo,
            useSlashWarmup: Boolean
        ): Boolean {
            runCatching { targetNode.performAction(AccessibilityNodeInfo.ACTION_FOCUS) }
            runCatching { targetNode.performAction(AccessibilityNodeInfo.ACTION_CLICK) }

            if (useSlashWarmup) {
                val slashArgs = Bundle().apply {
                    putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, "/")
                }
                val slashApplied = runCatching {
                    targetNode.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, slashArgs)
                }.getOrDefault(false)
                if (slashApplied) {
                    val slashSel = Bundle().apply {
                        putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_START_INT, 1)
                        putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_END_INT, 1)
                    }
                    runCatching { targetNode.performAction(AccessibilityNodeInfo.ACTION_SET_SELECTION, slashSel) }
                    delay(120L)
                }
            }

            val latestEditNode = runCatching { rootProvider() }.getOrNull()
                ?.let { findEditableInputNode(it) }
                ?: targetNode
            runCatching { latestEditNode.performAction(AccessibilityNodeInfo.ACTION_FOCUS) }

            val textArgs = Bundle().apply {
                putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, command)
            }
            val applied = runCatching {
                latestEditNode.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, textArgs)
            }.getOrDefault(false)
            if (!applied) return false

            val selArgs = Bundle().apply {
                putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_START_INT, command.length)
                putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_END_INT, command.length)
            }
            runCatching { latestEditNode.performAction(AccessibilityNodeInfo.ACTION_SET_SELECTION, selArgs) }
            return true
        }

        fun clearRawCommandFromInputs(roots: List<AccessibilityNodeInfo>) {
            val normalizedCmd = normalizeTitle(command)
            roots.forEach { r ->
                val edit = findEditableInputNode(r) ?: return@forEach
                val current = normalizeTitle(edit.text?.toString().orEmpty())
                if (current == normalizedCmd || current == "/${normalizeTitle(shortcut)}") {
                    val clearArgs = Bundle().apply {
                        putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, "")
                    }
                    runCatching { edit.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, clearArgs) }
                }
            }
        }

        suspend fun failQuickReply(reason: String, latestRoots: List<AccessibilityNodeInfo>): Boolean {
            Log.w(TAG, "Quick reply pre-send failure: $reason")
            clearRawCommandFromInputs(latestRoots)
            recordState(ImageDeliveryState.FAILED)
            if (pending.msgKey.isNotBlank()) {
                idempotencyGuardOverride.updateSendState(
                    pending.msgKey,
                    DedupKeyEntity.SEND_FAILED_CONFIRMED
                )
            }
            memoryManagerOverride?.discardPendingHandoffTurn(pending.msgKey)
            val repo = repository
            if (repo != null) {
                serviceScope.launch {
                    runCatching {
                        repo.recordReplyLog(
                            ReplyLogEntity(
                                senderName = pending.senderName,
                                packageName = pending.targetPackage,
                                incomingMessage = command,
                                sentReply = "فشل الرد السريع ($command): $reason",
                                isGroup = false,
                                deliveryMethod = "FAILED_QUICK_REPLY",
                                timestamp = clockMs(),
                                msgKey = pending.msgKey,
                                conversationKey = "",
                                sourceCategory = "QUICK_REPLY",
                                matchedRuleKeyword = command
                            )
                        )
                    }
                }
            }
            runCatching { pending.onPreSendImageFailure?.invoke() }
            return false
        }

        if (shortcut.isEmpty()) {
            return failQuickReply("اختصار الرد السريع فارغ", listOf(initialRoot))
        }

        // Step 1: Type /shortcut into chat EditText (do NOT click send yet)
        val editNode = findEditableInputNode(initialRoot)
            ?: return failQuickReply("تعذر العثور على حقل الكتابة لإدخال الرد السريع", listOf(initialRoot))

        recordState(ImageDeliveryState.TYPING_QUICK_REPLY)
        val textApplied = enterQuickReplyCommand(
            targetNode = editNode,
            useSlashWarmup = pollIntervalMs > 0L
        )
        if (!textApplied) {
            return failQuickReply("فشل إدخال اختصار الرد السريع ($command)", listOf(initialRoot))
        }

        // Step 2: Poll until the WhatsApp Business "ردود سريعة" popup item appears, then tap it
        recordState(ImageDeliveryState.WAITING_QUICK_REPLY_POPUP)
        val effectiveIntervalMs = pollIntervalMs.coerceAtLeast(0L)
        val popupDeadline = clockMs() + popupWaitTimeoutMs
        val maxPopupChecks = ((popupWaitTimeoutMs / effectiveIntervalMs.coerceAtLeast(1L)) + 2L)
            .coerceIn(1L, 60L)
            .toInt()

        var popupClicked = false
        var latestRoots = collectRoots(initialRoot)

        for (attempt in 0 until maxPopupChecks) {
            if (attempt > 0 && effectiveIntervalMs > 0L) {
                delay(effectiveIntervalMs)
            } else if (attempt == 0 && effectiveIntervalMs > 0L) {
                delay(minOf(effectiveIntervalMs, 150L))
            }

            if (attempt == 5 && effectiveIntervalMs > 0L) {
                val retypeTarget = latestRoots.firstNotNullOfOrNull { findEditableInputNode(it) }
                    ?: runCatching { rootProvider() }.getOrNull()?.let { findEditableInputNode(it) }
                if (retypeTarget != null) {
                    val clearArgs = Bundle().apply {
                        putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, "")
                    }
                    runCatching { retypeTarget.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, clearArgs) }
                    delay(80L)
                    enterQuickReplyCommand(targetNode = retypeTarget, useSlashWarmup = true)
                }
            }

            latestRoots = collectRoots(initialRoot)
            val popupItem = findQuickReplyPopupItem(latestRoots, shortcut)
            if (popupItem != null && performRobustClick(popupItem)) {
                popupClicked = true
                break
            }

            if (clockMs() >= popupDeadline) break
        }

        if (!popupClicked) {
            return failQuickReply(
                "لم تظهر قائمة الردود السريعة للاختصار $command في التطبيق (${pending.targetPackage})",
                latestRoots
            )
        }

        recordState(ImageDeliveryState.QUICK_REPLY_SELECTED)
        recordState(ImageDeliveryState.LOADING_MEDIA_PREVIEW)

        // Step 3: Poll until Quick Reply expands and any attached media finishes loading cleanly
        val loadDeadline = clockMs() + mediaLoadTimeoutMs
        val maxLoadChecks = ((mediaLoadTimeoutMs / effectiveIntervalMs.coerceAtLeast(1L)) + 2L)
            .coerceIn(2L, 80L)
            .toInt()
        val requiredStableChecks = stableReadyChecksRequired.coerceAtLeast(1)

        var consecutiveReady = 0
        var readySendNode: AccessibilityNodeInfo? = null

        for (attempt in 0 until maxLoadChecks) {
            if (effectiveIntervalMs > 0L) {
                delay(if (attempt == 0) minOf(effectiveIntervalMs, 180L) else effectiveIntervalMs)
            }

            latestRoots = collectRoots(initialRoot)
            val foregroundRoot = runCatching { rootProvider() }.getOrNull() ?: latestRoots.firstOrNull()
            val stage3Roots = if (foregroundRoot != null) listOf(foregroundRoot) else latestRoots
            val inMediaComposer = foregroundRoot != null &&
                (nodeHasMediaComposerMarker(foregroundRoot) ||
                    !matchesOpenConversation(foregroundRoot, pending.senderName))

            val rawCommandStillInInput = hasEditableWithExactText(stage3Roots, command)
            val popupStillVisible = if (inMediaComposer) {
                false
            } else {
                hasQuickReplyPopupHeader(latestRoots) ||
                    findQuickReplyPopupItem(latestRoots, shortcut) != null
            }

            val candidateSend = collectReadySendButtons(stage3Roots).lastOrNull()
                ?: if (!inMediaComposer) collectReadySendButtons(latestRoots).lastOrNull() else null
            val mediaLoadingInProgress = hasVisibleLoadingIndicator(
                roots = stage3Roots,
                sendReady = candidateSend != null
            )
            val contentExpanded = if (inMediaComposer) {
                true
            } else {
                hasExpandedQuickReplyContent(
                    roots = stage3Roots,
                    command = command,
                    senderName = pending.senderName
                )
            }

            val contentConfirmedReady = candidateSend != null &&
                !rawCommandStillInInput &&
                !popupStillVisible &&
                !mediaLoadingInProgress &&
                contentExpanded

            if (contentConfirmedReady) {
                consecutiveReady++
                if (consecutiveReady >= requiredStableChecks) {
                    readySendNode = candidateSend
                    break
                }
            } else {
                consecutiveReady = 0
            }

            if (clockMs() >= loadDeadline) break
        }

        val finalSendNode = readySendNode
            ?: return failQuickReply("انتهت مهلة تحميل الرد السريع ($command) قبل جاهزية زر الإرسال", latestRoots)

        recordState(ImageDeliveryState.SENDING)
        val clickAttempt = runCatching {
            performRobustClick(finalSendNode)
        }
        if (clickAttempt.isFailure) {
            return handleAmbiguousImageSend(
                pending = pending,
                coordinatorOverride = coordinatorOverride,
                idempotencyGuardOverride = idempotencyGuardOverride,
                memoryManagerOverride = memoryManagerOverride,
                cacheManagerOverride = null,
                reason = clickAttempt.exceptionOrNull()?.message ?: "استثناء بعد الضغط على إرسال الرد السريع"
            )
        }
        if (clickAttempt.getOrDefault(false) != true) {
            return failQuickReply("تعذر النقر على زر الإرسال بعد تحميل الرد السريع", latestRoots)
        }

        if (postSendVerifyDelayMs > 0L) {
            delay(postSendVerifyDelayMs)
        }

        if (postSendVerifier != null) {
            val verifyRoot = runCatching { rootProvider() }.getOrNull() ?: latestRoots.firstOrNull()
            when (postSendVerifier.invoke(verifyRoot)) {
                PostSendStatus.CONFIRMED -> Unit
                PostSendStatus.FAILED_PRE_SEND -> {
                    return failQuickReply("فشل إرسال الرد السريع بعد النقر على الإرسال", latestRoots)
                }
                PostSendStatus.AMBIGUOUS -> {
                    return handleAmbiguousImageSend(
                        pending = pending,
                        coordinatorOverride = coordinatorOverride,
                        idempotencyGuardOverride = idempotencyGuardOverride,
                        memoryManagerOverride = memoryManagerOverride,
                        cacheManagerOverride = null,
                        reason = "نتيجة إرسال الرد السريع غير مؤكدة"
                    )
                }
            }
        }

        recordState(ImageDeliveryState.SENT)
        coordinatorOverride.markServiceActivity()
        if (pending.msgKey.isNotBlank()) {
            idempotencyGuardOverride.updateSendState(pending.msgKey, DedupKeyEntity.SEND_SENT)
            idempotencyGuardOverride.markCompleted(pending.msgKey)
            memoryManagerOverride?.confirmHandoffTurnSent(pending.msgKey)
        }
        return true
    }

    internal fun matchesOpenConversation(
        rootNode: AccessibilityNodeInfo,
        senderName: String,
        eventTitleFallback: CharSequence? = null,
        windowTitleOverride: CharSequence? = null
    ): Boolean {
        val expected = normalizeTitle(senderName)
        if (expected.isEmpty()) return false

        val explicitTitleTexts = mutableListOf<String>()
        collectHeaderTitleTexts(rootNode, explicitTitleTexts)

        val candidates = if (explicitTitleTexts.isNotEmpty()) {
            explicitTitleTexts
        } else {
            val windowTitle = windowTitleOverride?.toString()
                ?: runCatching { rootNode.window?.title?.toString() }.getOrNull()
            val headerFallbacks = mutableListOf<String>()
            collectTopHeaderFallbackTexts(rootNode, headerFallbacks)
            buildList {
                if (!windowTitle.isNullOrBlank()) add(windowTitle)
                eventTitleFallback?.toString()?.takeIf { it.isNotBlank() }?.let { add(it) }
                addAll(headerFallbacks)
            }
        }

        val normalizedCandidates = candidates
            .map { normalizeTitle(it) }
            .filter { it.isNotEmpty() }

        if (normalizedCandidates.isEmpty()) {
            return false
        }

        val expectedDigits = expected.filter { it.isDigit() }
        return normalizedCandidates.any { candidate ->
            if (candidate == expected ||
                candidate.contains(expected) ||
                expected.contains(candidate)
            ) {
                true
            } else {
                val candidateDigits = candidate.filter { it.isDigit() }
                if (expectedDigits.length >= 7 && candidateDigits.length >= 7) {
                    val suffixLen = minOf(9, minOf(expectedDigits.length, candidateDigits.length))
                    candidateDigits.takeLast(suffixLen) == expectedDigits.takeLast(suffixLen)
                } else {
                    false
                }
            }
        }
    }

    private fun collectHeaderTitleTexts(node: AccessibilityNodeInfo, out: MutableList<String>) {
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        if (node.isVisibleToUser && !node.isEditable && isTitleViewId(viewId)) {
            val text = node.text?.toString()?.trim().orEmpty()
            val desc = node.contentDescription?.toString()?.trim().orEmpty()
            if (text.isNotEmpty()) out += text
            if (desc.isNotEmpty() && desc != text) out += desc
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            collectHeaderTitleTexts(child, out)
        }
    }

    private fun collectTopHeaderFallbackTexts(
        node: AccessibilityNodeInfo,
        out: MutableList<String>,
        insideActionHeader: Boolean = false
    ) {
        if (!node.isVisibleToUser) return
        val cls = node.className?.toString()?.lowercase().orEmpty()
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        val isHeaderContainer = insideActionHeader ||
            cls.contains("actionbar") ||
            cls.contains("toolbar") ||
            viewId.contains("action_bar") ||
            viewId.contains("toolbar") ||
            viewId.contains("header")

        if (!node.isEditable && isHeaderContainer) {
            val rect = Rect()
            runCatching { node.getBoundsInScreen(rect) }
            val nearTop = rect.isEmpty || rect.top <= 360
            if (nearTop) {
                val text = node.text?.toString()?.trim().orEmpty()
                val desc = node.contentDescription?.toString()?.trim().orEmpty()
                if (text.length >= 2 && text.lowercase() !in IGNORED_HEADER_LABELS) out += text
                if (desc.length >= 2 && desc != text && desc.lowercase() !in IGNORED_HEADER_LABELS) out += desc
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            collectTopHeaderFallbackTexts(child, out, isHeaderContainer)
        }
    }

    private fun isTitleViewId(viewId: String): Boolean {
        if (viewId.isEmpty()) return false
        return TITLE_ID_FRAGMENTS.any { viewId.contains(it) } ||
            viewId.endsWith(":id/title") ||
            viewId.endsWith(":id/name")
    }

    internal fun isBlockedDedupState(entry: DedupKeyEntity): Boolean {
        if (entry.state == DedupKeyEntity.STATE_COMPLETED ||
            entry.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN ||
            entry.sendState == DedupKeyEntity.SEND_SENT ||
            entry.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN
        ) {
            return true
        }
        // SEND_IN_FLIGHT, SEND_NONE, and SEND_HANDOFF remain eligible for Accessibility consumption
        return false
    }

    private fun normalizeTitle(raw: String): String {
        return raw.replace(BIDI_CONTROL_REGEX, "")
            .trim()
            .replace(WHITESPACE_REGEX, " ")
            .lowercase()
    }

    private fun clickableSelfOrParent(node: AccessibilityNodeInfo): AccessibilityNodeInfo? {
        var current: AccessibilityNodeInfo? = node
        while (current != null && !current.isClickable) {
            current = current.parent
        }
        return current
    }

    private fun findByViewId(
        node: AccessibilityNodeInfo,
        idFragments: List<String>
    ): AccessibilityNodeInfo? {
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        if (node.isVisibleToUser && idFragments.any { viewId.contains(it) }) {
            clickableSelfOrParent(node)?.let { return it }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            val found = findByViewId(child, idFragments)
            if (found != null) return found
        }
        return null
    }

    private fun findByText(
        node: AccessibilityNodeInfo,
        keywords: List<String>
    ): AccessibilityNodeInfo? {
        val text = node.text?.toString()?.lowercase().orEmpty()
        val desc = node.contentDescription?.toString()?.lowercase().orEmpty()
        val matches = keywords.any { kw -> text.contains(kw) || desc.contains(kw) }
        if (matches && node.isVisibleToUser) {
            clickableSelfOrParent(node)?.let { return it }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            val found = findByText(child, keywords)
            if (found != null) return found
        }
        return null
    }

    private fun findCaptionInputNode(root: AccessibilityNodeInfo): AccessibilityNodeInfo? {
        return findEditableByIdOrHint(root, CAPTION_ID_OR_HINT_FRAGMENTS)
            ?: findEditableInputNode(root)
    }

    private fun findEditableByIdOrHint(
        node: AccessibilityNodeInfo,
        fragments: List<String>
    ): AccessibilityNodeInfo? {
        val isEditableField = node.isEditable || node.className?.toString()?.contains("EditText") == true
        if (isEditableField && node.isVisibleToUser) {
            val viewId = node.viewIdResourceName?.lowercase().orEmpty()
            val desc = node.contentDescription?.toString()?.lowercase().orEmpty()
            val text = node.text?.toString()?.lowercase().orEmpty()
            val hint = node.hintText?.toString()?.lowercase().orEmpty()
            if (fragments.any {
                    viewId.contains(it) || desc.contains(it) || text.contains(it) || hint.contains(it)
                }
            ) {
                return node
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            val found = findEditableByIdOrHint(child, fragments)
            if (found != null) return found
        }
        return null
    }

    private fun collectMediaThumbnailNodes(root: AccessibilityNodeInfo): List<AccessibilityNodeInfo> {
        val out = mutableListOf<AccessibilityNodeInfo>()
        collectMediaThumbnailNodesRecursive(root, out)
        return out
    }

    private fun collectMediaThumbnailNodesRecursive(
        node: AccessibilityNodeInfo,
        out: MutableList<AccessibilityNodeInfo>
    ) {
        if (!node.isVisibleToUser) return
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        val text = node.text?.toString()?.lowercase().orEmpty()
        val desc = node.contentDescription?.toString()?.lowercase().orEmpty()
        val matchesThumbnailId = MEDIA_THUMB_ID_FRAGMENTS.any { viewId.contains(it) }
        val matchesThumbnailLabel = MEDIA_THUMB_LABEL_KEYWORDS.any { kw ->
            text.contains(kw) || desc.contains(kw)
        }
        if ((matchesThumbnailId || matchesThumbnailLabel) && !node.isEditable) {
            val clickable = clickableActionableSelfOrParent(node)
            if (clickable != null &&
                clickable.isVisibleToUser &&
                !isExcludedMediaControlNode(clickable) &&
                out.none { it === clickable }
            ) {
                out += clickable
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            collectMediaThumbnailNodesRecursive(child, out)
        }
    }

    private fun isExcludedMediaControlNode(node: AccessibilityNodeInfo): Boolean {
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        val desc = node.contentDescription?.toString()?.lowercase().orEmpty()
        return viewId.contains("attach") ||
            viewId.contains("send") ||
            viewId.contains("emoji") ||
            viewId.contains("voice") ||
            desc.contains("attach") ||
            desc.contains("إرفاق")
    }

    private fun findEditableInputNode(node: AccessibilityNodeInfo): AccessibilityNodeInfo? {
        if (node.isEditable || node.className?.toString()?.contains("EditText") == true) {
            if (node.isVisibleToUser) return node
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            val found = findEditableInputNode(child)
            if (found != null) return found
        }
        return null
    }

    private fun findSendButtonNode(node: AccessibilityNodeInfo): AccessibilityNodeInfo? {
        return collectSendButtonNodes(node).firstOrNull()
    }

    private fun collectSendButtonNodes(root: AccessibilityNodeInfo): List<AccessibilityNodeInfo> {
        val out = mutableListOf<AccessibilityNodeInfo>()
        collectSendButtonNodesRecursive(root, out)
        return out
    }

    private fun collectSendButtonNodesRecursive(
        node: AccessibilityNodeInfo,
        out: MutableList<AccessibilityNodeInfo>
    ) {
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        val desc = node.contentDescription?.toString()?.lowercase().orEmpty()
        val text = node.text?.toString()?.lowercase().orEmpty()

        val matchesKnownSendId = viewId.endsWith(":id/send") ||
            viewId.endsWith(":id/send_btn") ||
            viewId.endsWith(":id/chat_send_button") ||
            viewId.contains("send_button") ||
            viewId.contains("btn_send") ||
            viewId.contains("send_media")

        val matchesSendLabel = desc.contains("send") ||
            desc.contains("إرسال") ||
            desc.contains("ارسال") ||
            text == "send" ||
            text == "إرسال" ||
            text == "ارسال"

        if (node.isVisibleToUser && (matchesKnownSendId || matchesSendLabel)) {
            clickableActionableSelfOrParent(node)?.let { clickable ->
                if (clickable.isVisibleToUser && out.none { it === clickable }) {
                    out += clickable
                }
            }
        }

        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            collectSendButtonNodesRecursive(child, out)
        }
    }

    private fun collectReadySendButtons(roots: List<AccessibilityNodeInfo>): List<AccessibilityNodeInfo> {
        val out = mutableListOf<AccessibilityNodeInfo>()
        for (root in roots) {
            for (candidate in collectSendButtonNodes(root)) {
                if (candidate.isEnabled && candidate.isVisibleToUser && out.none { it === candidate }) {
                    out += candidate
                }
            }
        }
        return out
    }

    private fun hasEditableWithExactText(
        roots: List<AccessibilityNodeInfo>,
        command: String
    ): Boolean {
        val expected = normalizeTitle(command)
        if (expected.isEmpty()) return false
        return roots.any { nodeContainsEditableText(it, expected) }
    }

    private fun nodeContainsEditableText(
        node: AccessibilityNodeInfo,
        expectedNormalized: String
    ): Boolean {
        val isEditableField = node.isEditable || node.className?.toString()?.contains("EditText") == true
        if (isEditableField && node.isVisibleToUser) {
            val current = normalizeTitle(node.text?.toString().orEmpty())
            if (current == expectedNormalized) return true
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (nodeContainsEditableText(child, expectedNormalized)) return true
        }
        return false
    }

    private fun hasVisibleLoadingIndicator(
        roots: List<AccessibilityNodeInfo>,
        sendReady: Boolean = false
    ): Boolean {
        return roots.any { nodeHasLoadingIndicator(it, sendReady) }
    }

    private fun nodeHasLoadingIndicator(
        node: AccessibilityNodeInfo,
        sendReady: Boolean
    ): Boolean {
        if (node.isVisibleToUser) {
            val className = node.className?.toString()?.lowercase().orEmpty()
            val viewId = node.viewIdResourceName?.lowercase().orEmpty()
            val text = node.text?.toString()?.lowercase().orEmpty()
            val desc = node.contentDescription?.toString()?.lowercase().orEmpty()

            val explicitLoading = viewId.contains("loading_spinner") ||
                viewId.contains("media_loading") ||
                text.contains("جاري التحميل") ||
                desc.contains("جاري التحميل") ||
                text.contains("جاري التجهيز") ||
                desc.contains("جاري التجهيز") ||
                text.contains("loading media") ||
                desc.contains("loading media") ||
                text.contains("preparing") ||
                desc.contains("preparing")
            if (explicitLoading) {
                return true
            }

            val isScrubberOrSeek = className.contains("seekbar") ||
                viewId.contains("seek") ||
                viewId.contains("trim") ||
                viewId.contains("scrubber") ||
                viewId.contains("audio") ||
                viewId.contains("voice")

            if (!isScrubberOrSeek) {
                if (className.contains("progressbar")) {
                    return true
                }
                if (viewId.contains("progress") && (!sendReady || viewId.contains("loading"))) {
                    return true
                }
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (nodeHasLoadingIndicator(child, sendReady)) return true
        }
        return false
    }

    private fun hasQuickReplyPopupHeader(roots: List<AccessibilityNodeInfo>): Boolean {
        return roots.any { nodeHasQuickReplyHeader(it) }
    }

    private fun nodeHasQuickReplyHeader(node: AccessibilityNodeInfo): Boolean {
        if (node.isVisibleToUser) {
            val viewId = node.viewIdResourceName?.lowercase().orEmpty()
            val text = normalizeTitle(node.text?.toString().orEmpty())
            val desc = normalizeTitle(node.contentDescription?.toString().orEmpty())
            if (viewId.contains("quick_repl") ||
                text.contains("ردود سريعة") ||
                text.contains("الردود السريعة") ||
                text.contains("quick replies") ||
                text.contains("quick reply") ||
                desc.contains("ردود سريعة") ||
                desc.contains("الردود السريعة") ||
                desc.contains("quick replies")
            ) {
                return true
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (nodeHasQuickReplyHeader(child)) return true
        }
        return false
    }

    internal fun findQuickReplyPopupItem(
        roots: List<AccessibilityNodeInfo>,
        shortcut: String
    ): AccessibilityNodeInfo? {
        val expected = normalizeTitle(shortcut.removePrefix("/"))
        if (expected.isEmpty()) return null

        val hasPopupHeader = hasQuickReplyPopupHeader(roots)
        val editRect = Rect()
        for (root in roots) {
            val edit = findEditableInputNode(root) ?: continue
            runCatching { edit.getBoundsInScreen(editRect) }
            if (!editRect.isEmpty) break
        }
        var fallbackCandidate: AccessibilityNodeInfo? = null

        for (root in roots) {
            val matches = mutableListOf<AccessibilityNodeInfo>()
            collectQuickReplyTextMatches(root, expected, matches)
            for (match in matches) {
                val clickable = clickableActionableSelfOrParent(match) ?: continue
                if (!clickable.isVisibleToUser || !clickable.isEnabled) continue
                if (containsEditableChild(clickable)) continue
                if (isExcludedQuickReplyNode(match) ||
                    isExcludedQuickReplyNode(clickable)
                ) {
                    continue
                }
                if (isInsideQuickReplyContainer(match, clickable)) {
                    return clickable
                }
                if (hasPopupHeader && fallbackCandidate == null) {
                    fallbackCandidate = clickable
                } else if (!editRect.isEmpty && fallbackCandidate == null) {
                    val itemRect = Rect()
                    runCatching { clickable.getBoundsInScreen(itemRect) }
                    if (!itemRect.isEmpty &&
                        itemRect.bottom <= editRect.top + 32 &&
                        itemRect.top >= 120
                    ) {
                        fallbackCandidate = clickable
                    }
                }
            }
        }
        return fallbackCandidate
    }

    private fun collectQuickReplyTextMatches(
        node: AccessibilityNodeInfo,
        expectedShortcut: String,
        out: MutableList<AccessibilityNodeInfo>
    ) {
        val isEditableField = node.isEditable || node.className?.toString()?.contains("EditText") == true
        if (!isEditableField && node.isVisibleToUser) {
            val textNorm = normalizeTitle(node.text?.toString().orEmpty())
            val descNorm = normalizeTitle(node.contentDescription?.toString().orEmpty())
            if (matchesShortcutLabel(textNorm, expectedShortcut) ||
                matchesShortcutLabel(descNorm, expectedShortcut)
            ) {
                out += node
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            collectQuickReplyTextMatches(child, expectedShortcut, out)
        }
    }

    private fun matchesShortcutLabel(candidate: String, expectedShortcut: String): Boolean {
        if (candidate.isEmpty()) return false
        val stripped = candidate.removePrefix("/").trim()
        if (stripped == expectedShortcut) return true
        return QUICK_REPLY_LABEL_SEPARATORS.any { sep ->
            stripped.startsWith("$expectedShortcut$sep")
        }
    }

    private fun clickableActionableSelfOrParent(node: AccessibilityNodeInfo): AccessibilityNodeInfo? {
        var current: AccessibilityNodeInfo? = node
        while (current != null) {
            val supportsActionClick = runCatching {
                current.actionList?.any { it.id == AccessibilityNodeInfo.ACTION_CLICK } == true
            }.getOrDefault(false)
            if (current.isClickable || supportsActionClick) {
                return current
            }
            current = current.parent
        }
        return null
    }

    private fun containsEditableChild(node: AccessibilityNodeInfo): Boolean {
        if (node.isEditable || node.className?.toString()?.contains("EditText") == true) {
            return true
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (containsEditableChild(child)) return true
        }
        return false
    }

    private fun isExcludedQuickReplyNode(node: AccessibilityNodeInfo): Boolean {
        val viewId = node.viewIdResourceName?.lowercase().orEmpty()
        if (viewId.isEmpty() || viewId.contains("quick_repl")) return false
        if (viewId.endsWith(":id/entry") || viewId.endsWith(":id/send")) return true
        return QUICK_REPLY_EXCLUDED_IDS.any { viewId.contains(it) }
    }

    private fun isInsideQuickReplyContainer(
        matchNode: AccessibilityNodeInfo,
        clickableNode: AccessibilityNodeInfo
    ): Boolean {
        var cur: AccessibilityNodeInfo? = matchNode
        var steps = 0
        while (cur != null && steps < 12) {
            val viewId = cur.viewIdResourceName?.lowercase().orEmpty()
            val cls = cur.className?.toString()?.lowercase().orEmpty()
            if (viewId.contains("quick_repl") ||
                viewId.contains("autocomplete") ||
                viewId.contains("mention") ||
                viewId.contains("bottom_sheet") ||
                viewId.contains("popup") ||
                cls.contains("recyclerview") ||
                cls.contains("listview") ||
                cls.contains("scrollview") ||
                cls.contains("composeview")
            ) {
                return true
            }
            if (cur === clickableNode) {
                val parent = cur.parent
                val parentId = parent?.viewIdResourceName?.lowercase().orEmpty()
                val parentCls = parent?.className?.toString()?.lowercase().orEmpty()
                if (parentId.contains("quick_repl") ||
                    parentId.contains("autocomplete") ||
                    parentId.contains("mention") ||
                    parentId.contains("bottom_sheet") ||
                    parentId.contains("popup") ||
                    parentCls.contains("recyclerview") ||
                    parentCls.contains("listview") ||
                    parentCls.contains("scrollview") ||
                    parentCls.contains("composeview")
                ) {
                    return true
                }
            }
            cur = cur.parent
            steps++
        }
        return false
    }

    private fun hasExpandedQuickReplyContent(
        roots: List<AccessibilityNodeInfo>,
        command: String,
        senderName: String
    ): Boolean {
        val normalizedCmd = normalizeTitle(command)
        var hasExpandedEditableText = false
        var hasMediaComposerMarkers = false
        var stillShowingConversationHeader = false

        for (root in roots) {
            if (matchesOpenConversation(root, senderName)) {
                stillShowingConversationHeader = true
            }
            if (nodeHasExpandedNonCommandText(root, normalizedCmd)) {
                hasExpandedEditableText = true
            }
            if (nodeHasMediaComposerMarker(root)) {
                hasMediaComposerMarkers = true
            }
        }

        // Media quick replies switch away from conversation header OR expose caption/preview nodes;
        // Text quick replies populate an EditText with expanded text != raw "/shortcut".
        return hasExpandedEditableText || hasMediaComposerMarkers || !stillShowingConversationHeader
    }

    private fun nodeHasExpandedNonCommandText(
        node: AccessibilityNodeInfo,
        normalizedCommand: String
    ): Boolean {
        val isEditableField = node.isEditable || node.className?.toString()?.contains("EditText") == true
        if (isEditableField && node.isVisibleToUser) {
            val current = normalizeTitle(node.text?.toString().orEmpty())
            val hint = normalizeTitle(node.hintText?.toString().orEmpty())
            if (current.isNotEmpty() && current != normalizedCommand && current != hint) {
                return true
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (nodeHasExpandedNonCommandText(child, normalizedCommand)) return true
        }
        return false
    }

    private fun nodeHasMediaComposerMarker(node: AccessibilityNodeInfo): Boolean {
        if (node.isVisibleToUser) {
            val viewId = node.viewIdResourceName?.lowercase().orEmpty()
            if (MEDIA_COMPOSER_ID_FRAGMENTS.any { viewId.contains(it) }) {
                return true
            }
        }
        for (i in 0 until node.childCount) {
            val child = node.getChild(i) ?: continue
            if (nodeHasMediaComposerMarker(child)) return true
        }
        return false
    }

    companion object {
        private const val TAG = "AutoReplyAccessibility"
        private const val QUICK_REPLY_POLL_INTERVAL_MS = 200L
        private const val QUICK_REPLY_POPUP_TIMEOUT_MS = 4_500L
        private const val QUICK_REPLY_LOAD_TIMEOUT_MS = 15_000L
        private const val QUICK_REPLY_STABLE_CHECKS = 2

        @Volatile
        var activeInstance: AutoReplyAccessibilityService? = null
            private set

        private val ATTACH_VIEW_ID_FRAGMENTS = listOf(
            "attach",
            "clip",
            "input_attach",
            "attachment",
            "btn_attach",
            "attach_button",
            "message_attach"
        )
        private val ATTACH_LABEL_KEYWORDS = listOf(
            "attach media",
            "إرفاق وسائط",
            "إرفاق ملف",
            "attach",
            "مرفق",
            "إرفاق"
        )
        private val MEDIA_THUMB_ID_FRAGMENTS = listOf(
            "thumbnail",
            "media_item",
            "grid",
            "image",
            "photo",
            "thumb",
            "gallery_item"
        )
        private val MEDIA_THUMB_LABEL_KEYWORDS = listOf(
            "photo",
            "image",
            "صورة",
            "thumbnail"
        )
        private val IGNORED_HEADER_LABELS = setOf(
            "telegram",
            "whatsapp",
            "whatsapp business",
            "online",
            "متصل",
            "typing...",
            "جاري الكتابة...",
            "connecting..."
        )
        private val TITLE_ID_FRAGMENTS = listOf(
            "conversation_contact_name",
            "contact_name",
            "chat_title",
            "toolbar_title",
            "action_bar_title",
            "header_title",
            "recipient_name",
            "user_name",
            "conversation_title",
            "chat_name"
        )
        private val CAPTION_ID_OR_HINT_FRAGMENTS = listOf(
            "caption",
            "add_caption",
            "add a caption",
            "media_caption",
            "comment",
            "entry",
            "message_edit_text",
            "إضافة تعليق",
            "أضف شرح",
            "إضافة شرح",
            "تعليق",
            "شرح"
        )
        private val QUICK_REPLY_EXCLUDED_IDS = listOf(
            "message_text",
            "date_wrapper",
            "quoted",
            "conversation_contact_name",
            "toolbar_title"
        )
        private val MEDIA_COMPOSER_ID_FRAGMENTS = listOf(
            "caption",
            "media_preview",
            "gallery_preview",
            "doodle",
            "crop",
            "add_media",
            "media_pager",
            "thumbnail_recycler",
            "photo_pager"
        )
        private val QUICK_REPLY_LABEL_SEPARATORS = listOf(
            " ", "\n", ",", "،", ":", "•", "-", "|", "/"
        )
        private val BIDI_CONTROL_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069]")
        private val WHITESPACE_REGEX = Regex("\\s+")
    }
}

