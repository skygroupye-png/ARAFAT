package com.example.engine

import android.app.ActivityOptions
import android.app.Notification
import android.app.PendingIntent
import android.app.RemoteInput
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.util.Log
import com.example.data.local.entity.DedupKeyEntity
import com.example.data.local.entity.ReplyRuleEntity
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class ReplyDispatcher private constructor(
    @ApplicationContext private val context: Context,
    private val pendingReplyCoordinator: PendingReplyCoordinator,
    private val idempotencyGuard: IdempotencyGuard,
    private val productImageCacheManager: ProductImageCacheManager?,
    @Suppress("UNUSED_PARAMETER") unusedMarker: Boolean
) {
    @Inject
    constructor(
        @ApplicationContext context: Context,
        pendingReplyCoordinator: PendingReplyCoordinator,
        idempotencyGuard: IdempotencyGuard,
        productImageCacheManager: ProductImageCacheManager
    ) : this(
        context = context,
        pendingReplyCoordinator = pendingReplyCoordinator,
        idempotencyGuard = idempotencyGuard,
        productImageCacheManager = productImageCacheManager,
        unusedMarker = true
    )

    constructor(
        context: Context,
        pendingReplyCoordinator: PendingReplyCoordinator,
        idempotencyGuard: IdempotencyGuard
    ) : this(
        context = context,
        pendingReplyCoordinator = pendingReplyCoordinator,
        idempotencyGuard = idempotencyGuard,
        productImageCacheManager = null,
        unusedMarker = true
    )

    sealed class SendOutcome {
        data class Sent(
            val deliveryMethod: String,
            val isHandoff: Boolean = false
        ) : SendOutcome()
        data class FailedConfirmed(val error: String) : SendOutcome()
        data class DeliveryUnknown(val error: String) : SendOutcome()
    }

    suspend fun dispatchProductReply(
        msgKey: String,
        targetPackage: String,
        senderName: String,
        responseType: ResponseType,
        productMessage: ProductMessage?,
        fallbackTextReply: String,
        replyAction: Notification.Action?,
        contentIntent: PendingIntent?,
        useAccessibilityFallback: Boolean,
        directMethodLabel: String = "DirectReply",
        accessibilityTextMethodLabel: String = "Accessibility",
        accessibilityImageMethodLabel: String = "Accessibility-ProductImage",
        directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
        contentSendInvoker: ((PendingIntent) -> Unit)? = null,
        captionTextOverride: String = "",
        additionalProducts: List<ProductMessage> = emptyList(),
        cardTemplate: com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig =
            com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig()
    ): SendOutcome {
        if (msgKey.isNotBlank()) {
            val existing = idempotencyGuard.getEntry(msgKey)
            if (existing != null) {
                if (existing.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN ||
                    existing.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN
                ) {
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
                    return SendOutcome.DeliveryUnknown("حظر إعادة الإرسال: حالة التسليم غير معروفة")
                }
                if (existing.sendState == DedupKeyEntity.SEND_SENT) {
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.SENT)
                    return SendOutcome.Sent(accessibilityImageMethodLabel)
                }
            }
        }

        val resolvedTextFallback = fallbackTextReply.trim()
            .ifBlank { captionTextOverride.trim() }
            .ifBlank { productMessage?.buildTextFallbackReply().orEmpty() }

        val maxProds = cardTemplate.maxProducts.coerceIn(1, 5)
        val maxImgsPerProd = cardTemplate.imagesPerProduct.coerceIn(1, 4)

        val orderedProducts = buildList<ProductMessage> {
            if (productMessage?.canSendAsImage() == true) add(productMessage)
            additionalProducts.filter { it.canSendAsImage() }.forEach { extra ->
                if (none {
                        (it.productId != null && it.productId == extra.productId) ||
                            it.imageUrl.equals(extra.imageUrl, ignoreCase = true)
                    }
                ) {
                    add(extra)
                }
            }
        }.take(maxProds)

        val primaryProduct = orderedProducts.firstOrNull()
        val allowsImageDelivery = cardTemplate.showProductImages && (
            responseType == ResponseType.PRODUCT_IMAGE ||
                ((responseType == ResponseType.PRODUCT_LIST || responseType == ResponseType.PRODUCT_COMPARISON) &&
                    orderedProducts.isNotEmpty())
            )

        val accessibilityReady = isAccessibilityReadyForHandoff(useAccessibilityFallback, contentSendInvoker)
        if (!allowsImageDelivery ||
            primaryProduct == null ||
            !accessibilityReady ||
            contentIntent == null
        ) {
            val fallbackLabel = if (allowsImageDelivery && primaryProduct != null && !accessibilityReady && replyAction != null) {
                "$directMethodLabel-TextFallback"
            } else {
                directMethodLabel
            }
            return dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = accessibilityReady,
                directMethodLabel = fallbackLabel,
                accessibilityMethodLabel = accessibilityTextMethodLabel,
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        }

        val cacheManager = productImageCacheManager
            ?: ProductImageCacheManager(context, HttpTransport.defaultClient())

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.QUEUED)
        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DOWNLOADING_IMAGE)

        val primaryImageUrl = primaryProduct.allValidImageUrls().firstOrNull() ?: primaryProduct.imageUrl
        val extraTargets: List<Pair<String, String>> = buildList {
            val seenUrls = mutableSetOf<String>()
            primaryImageUrl?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }?.let { seenUrls += it }
            orderedProducts.forEachIndexed { prodIdx, prod ->
                prod.allValidImageUrls().take(maxImgsPerProd).forEachIndexed { imgIdx, rawUrl ->
                    val norm = rawUrl.trim().lowercase()
                    if (norm.isNotEmpty() && seenUrls.add(norm)) {
                        val cap = if (imgIdx == 0 && prodIdx > 0) {
                            prod.buildCaption().ifBlank { prod.productName }
                        } else {
                            "${prod.productName} (${imgIdx + 1})"
                        }
                        add(rawUrl to cap)
                    }
                }
            }
        }.take((MAX_MULTI_PRODUCT_IMAGES - 1).coerceAtLeast(0))

        val cacheResult = cacheManager.getOrDownload(primaryImageUrl)
        if (cacheResult !is ProductImageCacheManager.CacheResult.Ready) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            Log.w(TAG, "Product image unavailable pre-send; falling back cleanly to text")
            return dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = useAccessibilityFallback,
                directMethodLabel = "$directMethodLabel-TextFallback",
                accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        }

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.IMAGE_READY)
        val stagedMediaUri = cacheManager.stageForGalleryPicker(cacheResult, orderOffsetSeconds = 0L)
        val additionalMediaItems = mutableListOf<PendingMediaItem>()
        extraTargets.forEachIndexed { idx, (extraUrl, extraCaption) ->
            val extraCache = cacheManager.getOrDownload(extraUrl)
            if (extraCache is ProductImageCacheManager.CacheResult.Ready) {
                val extraStaged = cacheManager.stageForGalleryPicker(
                    ready = extraCache,
                    orderOffsetSeconds = (idx + 1).toLong()
                )
                additionalMediaItems += PendingMediaItem(
                    imageUri = extraCache.fileProviderUri.toString(),
                    mediaStoreUri = extraStaged?.toString(),
                    caption = extraCaption
                )
            }
        }

        val caption = captionTextOverride.trim()
            .ifBlank { primaryProduct.buildCaption() }
            .ifBlank { resolvedTextFallback }

        val allStagedUris = buildList {
            stagedMediaUri?.toString()?.let { add(it) }
            additionalMediaItems.mapNotNullTo(this) { it.mediaStoreUri }
        }

        if (msgKey.isNotBlank()) {
            idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
        }

        val pendingImageReply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = targetPackage,
            senderName = senderName,
            replyText = caption,
            imageUri = cacheResult.fileProviderUri.toString(),
            mediaStoreUri = stagedMediaUri?.toString(),
            responseType = responseType,
            deliveryState = ImageDeliveryState.IMAGE_READY,
            fallbackTextReply = resolvedTextFallback,
            requireCaptionBeforeSend = true,
            additionalMediaItems = additionalMediaItems,
            onPreSendImageFailure = {
                allStagedUris.forEach { uri -> cacheManager.cleanupStagedMedia(uri) }
                if (resolvedTextFallback.isNotBlank()) {
                    dispatchReply(
                        msgKey = msgKey,
                        targetPackage = targetPackage,
                        senderName = senderName,
                        replyText = resolvedTextFallback,
                        replyAction = replyAction,
                        contentIntent = contentIntent,
                        useAccessibilityFallback = useAccessibilityFallback,
                        directMethodLabel = "$directMethodLabel-TextFallback",
                        accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                        directSendInvoker = directSendInvoker,
                        contentSendInvoker = contentSendInvoker
                    )
                }
            }
        )
        pendingReplyCoordinator.enqueue(pendingImageReply)

        val handoffResult = runCatching {
            if (contentSendInvoker != null) {
                contentSendInvoker.invoke(contentIntent)
            } else {
                sendContentIntentSafely(contentIntent)
            }
        }

        if (handoffResult.isSuccess) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_HANDOFF)
            }
            runCatching { pendingReplyCoordinator.markServiceActivity() }
            com.example.service.AutoReplyAccessibilityService.activeInstance?.triggerPendingCheck(targetPackage)
            return SendOutcome.Sent(accessibilityImageMethodLabel, isHandoff = true)
        }

        if (msgKey.isNotBlank()) {
            pendingReplyCoordinator.removeByMsgKey(msgKey)
        }
        pendingReplyCoordinator.consumeAtomic(pendingImageReply.id)
        allStagedUris.forEach { uri -> cacheManager.cleanupStagedMedia(uri) }

        val handoffErr = handoffResult.exceptionOrNull()!!
        return if (isConfirmedSendFailure(handoffErr)) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = false,
                directMethodLabel = "$directMethodLabel-TextFallback",
                accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        } else {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.markDeliveryUnknown(msgKey)
            }
            SendOutcome.DeliveryUnknown(
                handoffErr.message ?: handoffErr::class.java.simpleName
            )
        }
    }

    suspend fun dispatchCategoryCardReply(
        msgKey: String,
        targetPackage: String,
        senderName: String,
        categoryCard: CategoryCardPayload?,
        captionText: String,
        fallbackTextReply: String,
        storeName: String = "",
        replyAction: Notification.Action?,
        contentIntent: PendingIntent?,
        useAccessibilityFallback: Boolean,
        directMethodLabel: String = "DirectReply",
        accessibilityTextMethodLabel: String = "Accessibility",
        accessibilityImageMethodLabel: String = "Accessibility-CategoryImage",
        directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
        contentSendInvoker: ((PendingIntent) -> Unit)? = null,
        cardTemplate: com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig =
            com.example.network.smartadvisor.SmartAdvisorClient.SaCardTemplateConfig()
    ): SendOutcome {
        if (msgKey.isNotBlank()) {
            val existing = idempotencyGuard.getEntry(msgKey)
            if (existing != null) {
                if (existing.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN ||
                    existing.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN
                ) {
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
                    return SendOutcome.DeliveryUnknown("حظر إعادة الإرسال: حالة التسليم غير معروفة")
                }
                if (existing.sendState == DedupKeyEntity.SEND_SENT) {
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.SENT)
                    return SendOutcome.Sent(accessibilityImageMethodLabel)
                }
            }
        }

        val resolvedTextFallback = fallbackTextReply.trim()
            .ifBlank { captionText.trim() }
            .ifBlank {
                categoryCard?.buildTextFallbackReply(
                    storeName = storeName,
                    includeCount = cardTemplate.showCategoryCount
                ).orEmpty()
            }

        val accessibilityReady = isAccessibilityReadyForHandoff(useAccessibilityFallback, contentSendInvoker)
        if (categoryCard == null ||
            !cardTemplate.showCategoryCard ||
            !cardTemplate.showCategoryImage ||
            !categoryCard.canSendAsImage() ||
            !accessibilityReady ||
            contentIntent == null
        ) {
            val wantsImage = categoryCard != null &&
                cardTemplate.showCategoryCard &&
                cardTemplate.showCategoryImage &&
                categoryCard.canSendAsImage()
            val fallbackLabel = if (wantsImage && !accessibilityReady && replyAction != null) {
                "$directMethodLabel-TextFallback"
            } else {
                directMethodLabel
            }
            return dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = accessibilityReady,
                directMethodLabel = fallbackLabel,
                accessibilityMethodLabel = accessibilityTextMethodLabel,
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        }

        val cacheManager = productImageCacheManager
            ?: ProductImageCacheManager(context, HttpTransport.defaultClient())

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.QUEUED)
        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DOWNLOADING_IMAGE)

        val cacheResult = cacheManager.getOrDownload(categoryCard.imageUrl)
        if (cacheResult !is ProductImageCacheManager.CacheResult.Ready) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            Log.w(TAG, "Category image unavailable pre-send; falling back cleanly to text")
            return dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = useAccessibilityFallback,
                directMethodLabel = "$directMethodLabel-TextFallback",
                accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        }

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.IMAGE_READY)
        val stagedMediaUri = cacheManager.stageForGalleryPicker(cacheResult)
        val caption = captionText.trim()
            .ifBlank { categoryCard.buildCaption(storeName = storeName, includeCount = cardTemplate.showCategoryCount) }
            .ifBlank { resolvedTextFallback }

        if (msgKey.isNotBlank()) {
            idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
        }

        val pendingImageReply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = targetPackage,
            senderName = senderName,
            replyText = caption,
            imageUri = cacheResult.fileProviderUri.toString(),
            mediaStoreUri = stagedMediaUri?.toString(),
            responseType = ResponseType.CATEGORY_LINK,
            deliveryState = ImageDeliveryState.IMAGE_READY,
            fallbackTextReply = resolvedTextFallback,
            requireCaptionBeforeSend = true,
            onPreSendImageFailure = {
                cacheManager.cleanupStagedMedia(stagedMediaUri?.toString())
                if (resolvedTextFallback.isNotBlank()) {
                    dispatchReply(
                        msgKey = msgKey,
                        targetPackage = targetPackage,
                        senderName = senderName,
                        replyText = resolvedTextFallback,
                        replyAction = replyAction,
                        contentIntent = contentIntent,
                        useAccessibilityFallback = useAccessibilityFallback,
                        directMethodLabel = "$directMethodLabel-TextFallback",
                        accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                        directSendInvoker = directSendInvoker,
                        contentSendInvoker = contentSendInvoker
                    )
                }
            }
        )
        pendingReplyCoordinator.enqueue(pendingImageReply)

        val handoffResult = runCatching {
            if (contentSendInvoker != null) {
                contentSendInvoker.invoke(contentIntent)
            } else {
                sendContentIntentSafely(contentIntent)
            }
        }

        if (handoffResult.isSuccess) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_HANDOFF)
            }
            runCatching { pendingReplyCoordinator.markServiceActivity() }
            com.example.service.AutoReplyAccessibilityService.activeInstance?.triggerPendingCheck(targetPackage)
            return SendOutcome.Sent(accessibilityImageMethodLabel, isHandoff = true)
        }

        if (msgKey.isNotBlank()) {
            pendingReplyCoordinator.removeByMsgKey(msgKey)
        }
        pendingReplyCoordinator.consumeAtomic(pendingImageReply.id)
        cacheManager.cleanupStagedMedia(stagedMediaUri?.toString())

        val handoffErr = handoffResult.exceptionOrNull()!!
        return if (isConfirmedSendFailure(handoffErr)) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            dispatchReply(
                msgKey = msgKey,
                targetPackage = targetPackage,
                senderName = senderName,
                replyText = resolvedTextFallback,
                replyAction = replyAction,
                contentIntent = contentIntent,
                useAccessibilityFallback = false,
                directMethodLabel = "$directMethodLabel-TextFallback",
                accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                directSendInvoker = directSendInvoker,
                contentSendInvoker = contentSendInvoker
            )
        } else {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.markDeliveryUnknown(msgKey)
            }
            SendOutcome.DeliveryUnknown(
                handoffErr.message ?: handoffErr::class.java.simpleName
            )
        }
    }

    suspend fun dispatchRuleImageReply(
        msgKey: String,
        targetPackage: String,
        senderName: String,
        imageUri: String,
        captionText: String,
        fallbackTextReply: String,
        replyAction: Notification.Action?,
        contentIntent: PendingIntent?,
        useAccessibilityFallback: Boolean,
        directMethodLabel: String = "DirectReply",
        accessibilityTextMethodLabel: String = "Accessibility",
        accessibilityImageMethodLabel: String = "Accessibility-RuleImage",
        directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
        contentSendInvoker: ((PendingIntent) -> Unit)? = null
    ): SendOutcome {
        if (msgKey.isNotBlank()) {
            val existing = idempotencyGuard.getEntry(msgKey)
            if (existing != null) {
                if (existing.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN ||
                    existing.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN
                ) {
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
                    return SendOutcome.DeliveryUnknown("حظر إعادة الإرسال: حالة التسليم غير معروفة")
                }
                if (existing.sendState == DedupKeyEntity.SEND_SENT) {
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.SENT)
                    return SendOutcome.Sent(accessibilityImageMethodLabel)
                }
            }
        }

        val cleanCaption = captionText.trim().let { if (it == "[صورة]") "" else it }
        val resolvedTextFallback = fallbackTextReply.trim()
            .let { if (it == "[صورة]") "" else it }
            .ifBlank { cleanCaption }

        val accessibilityReady = isAccessibilityReadyForHandoff(useAccessibilityFallback, contentSendInvoker)
        if (!accessibilityReady || contentIntent == null) {
            if (resolvedTextFallback.isNotBlank() && replyAction != null) {
                return dispatchReply(
                    msgKey = msgKey,
                    targetPackage = targetPackage,
                    senderName = senderName,
                    replyText = resolvedTextFallback,
                    replyAction = replyAction,
                    contentIntent = contentIntent,
                    useAccessibilityFallback = false,
                    directMethodLabel = "$directMethodLabel-TextFallback",
                    accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                    directSendInvoker = directSendInvoker,
                    contentSendInvoker = contentSendInvoker
                )
            }
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed(
                if (!useAccessibilityFallback) {
                    "إرسال الصور التلقائي عبر واتساب يتطلب تفعيل إمكانية الوصول"
                } else {
                    "خدمة إمكانية الوصول (Accessibility) غير مفعلة أو غير متصلة"
                }
            )
        }

        val cacheManager = productImageCacheManager
            ?: ProductImageCacheManager(context, HttpTransport.defaultClient())

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.QUEUED)
        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DOWNLOADING_IMAGE)

        val cacheResult = cacheManager.resolveForLocalOrRemoteUri(imageUri)
        if (cacheResult !is ProductImageCacheManager.CacheResult.Ready) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            val errReason = (cacheResult as? ProductImageCacheManager.CacheResult.Rejected)?.reason
                ?: "تعذر قراءة الصورة المختارة"
            Log.w(TAG, "Rule image unavailable pre-send: $errReason")
            if (resolvedTextFallback.isNotBlank()) {
                return dispatchReply(
                    msgKey = msgKey,
                    targetPackage = targetPackage,
                    senderName = senderName,
                    replyText = resolvedTextFallback,
                    replyAction = replyAction,
                    contentIntent = contentIntent,
                    useAccessibilityFallback = useAccessibilityFallback,
                    directMethodLabel = "$directMethodLabel-TextFallback",
                    accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                    directSendInvoker = directSendInvoker,
                    contentSendInvoker = contentSendInvoker
                )
            }
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed(errReason)
        }

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.IMAGE_READY)
        val stagedMediaUri = cacheManager.stageForGalleryPicker(cacheResult)

        if (msgKey.isNotBlank()) {
            idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
        }

        val pendingImageReply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = targetPackage,
            senderName = senderName,
            replyText = cleanCaption,
            imageUri = cacheResult.fileProviderUri.toString(),
            mediaStoreUri = stagedMediaUri?.toString(),
            responseType = ResponseType.TEXT_MESSAGE,
            deliveryState = ImageDeliveryState.IMAGE_READY,
            fallbackTextReply = resolvedTextFallback,
            requireCaptionBeforeSend = cleanCaption.isNotBlank(),
            onPreSendImageFailure = {
                cacheManager.cleanupStagedMedia(stagedMediaUri?.toString())
                if (resolvedTextFallback.isNotBlank()) {
                    dispatchReply(
                        msgKey = msgKey,
                        targetPackage = targetPackage,
                        senderName = senderName,
                        replyText = resolvedTextFallback,
                        replyAction = replyAction,
                        contentIntent = contentIntent,
                        useAccessibilityFallback = useAccessibilityFallback,
                        directMethodLabel = "$directMethodLabel-TextFallback",
                        accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                        directSendInvoker = directSendInvoker,
                        contentSendInvoker = contentSendInvoker
                    )
                }
            }
        )
        pendingReplyCoordinator.enqueue(pendingImageReply)

        val handoffResult = runCatching {
            if (contentSendInvoker != null) {
                contentSendInvoker.invoke(contentIntent)
            } else {
                sendContentIntentSafely(contentIntent)
            }
        }

        if (handoffResult.isSuccess) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_HANDOFF)
            }
            runCatching { pendingReplyCoordinator.markServiceActivity() }
            com.example.service.AutoReplyAccessibilityService.activeInstance?.triggerPendingCheck(targetPackage)
            return SendOutcome.Sent(accessibilityImageMethodLabel, isHandoff = true)
        }

        if (msgKey.isNotBlank()) {
            pendingReplyCoordinator.removeByMsgKey(msgKey)
        }
        pendingReplyCoordinator.consumeAtomic(pendingImageReply.id)
        cacheManager.cleanupStagedMedia(stagedMediaUri?.toString())

        val handoffErr = handoffResult.exceptionOrNull()!!
        return if (isConfirmedSendFailure(handoffErr)) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            if (resolvedTextFallback.isNotBlank()) {
                dispatchReply(
                    msgKey = msgKey,
                    targetPackage = targetPackage,
                    senderName = senderName,
                    replyText = resolvedTextFallback,
                    replyAction = replyAction,
                    contentIntent = contentIntent,
                    useAccessibilityFallback = false,
                    directMethodLabel = "$directMethodLabel-TextFallback",
                    accessibilityMethodLabel = "$accessibilityTextMethodLabel-TextFallback",
                    directSendInvoker = directSendInvoker,
                    contentSendInvoker = contentSendInvoker
                )
            } else {
                SendOutcome.FailedConfirmed(
                    handoffErr.message ?: handoffErr::class.java.simpleName
                )
            }
        } else {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.markDeliveryUnknown(msgKey)
            }
            SendOutcome.DeliveryUnknown(
                handoffErr.message ?: handoffErr::class.java.simpleName
            )
        }
    }

    suspend fun dispatchQuickReply(
        msgKey: String,
        targetPackage: String,
        senderName: String,
        quickReplyCommand: String,
        contentIntent: PendingIntent?,
        useAccessibilityFallback: Boolean,
        accessibilityQuickReplyMethodLabel: String = "Accessibility-QuickReply",
        contentSendInvoker: ((PendingIntent) -> Unit)? = null
    ): SendOutcome {
        if (msgKey.isNotBlank()) {
            val existing = idempotencyGuard.getEntry(msgKey)
            if (existing != null) {
                if (existing.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN ||
                    existing.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN
                ) {
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
                    return SendOutcome.DeliveryUnknown("حظر إعادة الإرسال: حالة التسليم غير معروفة")
                }
                if (existing.sendState == DedupKeyEntity.SEND_SENT) {
                    pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.SENT)
                    return SendOutcome.Sent(accessibilityQuickReplyMethodLabel)
                }
            }
        }

        val normalizedCommand = ReplyRuleEntity.normalizeQuickReplyCommand(quickReplyCommand)
        val shortcut = ReplyRuleEntity.extractQuickReplyShortcut(normalizedCommand)
        if (shortcut.isBlank()) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed("اختصار الرد السريع غير صالح")
        }

        if (!isWhatsAppQuickReplyPackage(targetPackage)) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed("الرد السريع (/) متاح فقط في واتساب (الحزمة: $targetPackage)")
        }

        if (!isAccessibilityReadyForHandoff(useAccessibilityFallback, contentSendInvoker) || contentIntent == null) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed("تشغيل الرد السريع لواتساب للأعمال يتطلب تفعيل خدمة إمكانية الوصول")
        }

        pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.QUEUED)
        if (msgKey.isNotBlank()) {
            idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
        }

        val pendingQuickReply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = targetPackage,
            senderName = senderName,
            replyText = normalizedCommand,
            responseType = ResponseType.TEXT_MESSAGE,
            deliveryState = ImageDeliveryState.QUEUED,
            isQuickReply = true
        )
        pendingReplyCoordinator.enqueue(pendingQuickReply)

        val handoffResult = runCatching {
            if (contentSendInvoker != null) {
                contentSendInvoker.invoke(contentIntent)
            } else {
                sendContentIntentSafely(contentIntent)
            }
        }

        if (handoffResult.isSuccess) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_HANDOFF)
            }
            runCatching { pendingReplyCoordinator.markServiceActivity() }
            com.example.service.AutoReplyAccessibilityService.activeInstance?.triggerPendingCheck(targetPackage)
            return SendOutcome.Sent(accessibilityQuickReplyMethodLabel, isHandoff = true)
        }

        if (msgKey.isNotBlank()) {
            pendingReplyCoordinator.removeByMsgKey(msgKey)
        }
        pendingReplyCoordinator.consumeAtomic(pendingQuickReply.id)

        val handoffErr = handoffResult.exceptionOrNull()!!
        return if (isConfirmedSendFailure(handoffErr)) {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.FAILED)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            SendOutcome.FailedConfirmed(
                handoffErr.message ?: handoffErr::class.java.simpleName
            )
        } else {
            pendingReplyCoordinator.recordDeliveryState(msgKey, ImageDeliveryState.DELIVERY_UNKNOWN)
            if (msgKey.isNotBlank()) {
                idempotencyGuard.markDeliveryUnknown(msgKey)
            }
            SendOutcome.DeliveryUnknown(
                handoffErr.message ?: handoffErr::class.java.simpleName
            )
        }
    }

    suspend fun dispatchReply(
        msgKey: String,
        targetPackage: String,
        senderName: String,
        replyText: String,
        replyAction: Notification.Action?,
        contentIntent: PendingIntent?,
        useAccessibilityFallback: Boolean,
        directMethodLabel: String = "DirectReply",
        accessibilityMethodLabel: String = "Accessibility",
        directSendInvoker: ((Notification.Action, String) -> Unit)? = null,
        contentSendInvoker: ((PendingIntent) -> Unit)? = null
    ): SendOutcome {
        if (msgKey.isNotBlank()) {
            val existing = idempotencyGuard.getEntry(msgKey)
            if (existing != null) {
                if (existing.sendState == DedupKeyEntity.SEND_DELIVERY_UNKNOWN ||
                    existing.state == DedupKeyEntity.STATE_DELIVERY_UNKNOWN
                ) {
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                    return SendOutcome.DeliveryUnknown("حظر إعادة الإرسال: حالة التسليم غير معروفة")
                }
                if (existing.sendState == DedupKeyEntity.SEND_SENT) {
                    return SendOutcome.Sent(directMethodLabel)
                }
            }
        }

        val hasDirectInput = replyAction?.remoteInputs?.isNotEmpty() == true
        var directFailureError: String? = null

        if (hasDirectInput) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
            }

            val directResult = runCatching {
                if (directSendInvoker != null) {
                    directSendInvoker.invoke(replyAction, replyText)
                } else {
                    val intent = Intent()
                    val results = Bundle()
                    for (input in replyAction.remoteInputs) {
                        results.putCharSequence(input.resultKey, replyText)
                    }
                    RemoteInput.addResultsToIntent(replyAction.remoteInputs, intent, results)
                    replyAction.actionIntent.send(context, 0, intent)
                }
            }

            if (directResult.isSuccess) {
                if (msgKey.isNotBlank()) {
                    idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_SENT)
                }
                runCatching { pendingReplyCoordinator.markServiceActivity() }
                return SendOutcome.Sent(directMethodLabel, isHandoff = false)
            }

            val err = directResult.exceptionOrNull()!!
            if (isConfirmedSendFailure(err)) {
                directFailureError = err.message ?: err::class.java.simpleName
                if (msgKey.isNotBlank()) {
                    idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
                }
                Log.w(TAG, "DirectReply confirmed failure, fallback eligible once", err)
            } else {
                val unknownError = err.message ?: err::class.java.simpleName
                if (msgKey.isNotBlank()) {
                    idempotencyGuard.markDeliveryUnknown(msgKey)
                    pendingReplyCoordinator.removeByMsgKey(msgKey)
                }
                Log.e(TAG, "DirectReply ambiguous failure -> DELIVERY_UNKNOWN (blocking fallback)", err)
                return SendOutcome.DeliveryUnknown(unknownError)
            }
        }

        // Accessibility fallback is ONLY attempted when DirectReply was unavailable OR FAILED_CONFIRMED (at most once)
        val accessibilityReady = isAccessibilityReadyForHandoff(useAccessibilityFallback, contentSendInvoker)
        if (!accessibilityReady || contentIntent == null) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            return SendOutcome.FailedConfirmed(
                directFailureError ?: if (useAccessibilityFallback && contentIntent != null) {
                    "خدمة إمكانية الوصول (Accessibility) غير مفعلة أو غير متصلة"
                } else {
                    "لا توجد وسيلة إرسال متاحة"
                }
            )
        }

        if (msgKey.isNotBlank()) {
            idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_IN_FLIGHT)
        }

        val pendingReply = PendingAccessibilityReply(
            msgKey = msgKey,
            targetPackage = targetPackage,
            senderName = senderName,
            replyText = replyText
        )
        pendingReplyCoordinator.enqueue(pendingReply)

        val fallbackResult = runCatching {
            if (contentSendInvoker != null) {
                contentSendInvoker.invoke(contentIntent)
            } else {
                sendContentIntentSafely(contentIntent)
            }
        }

        if (fallbackResult.isSuccess) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_HANDOFF)
            }
            runCatching { pendingReplyCoordinator.markServiceActivity() }
            com.example.service.AutoReplyAccessibilityService.activeInstance?.triggerPendingCheck(targetPackage)
            return SendOutcome.Sent(accessibilityMethodLabel, isHandoff = true)
        }

        if (msgKey.isNotBlank()) {
            pendingReplyCoordinator.removeByMsgKey(msgKey)
        }
        pendingReplyCoordinator.consumeAtomic(pendingReply.id)

        val fallbackErr = fallbackResult.exceptionOrNull()!!
        return if (isConfirmedSendFailure(fallbackErr)) {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.updateSendState(msgKey, DedupKeyEntity.SEND_FAILED_CONFIRMED)
            }
            SendOutcome.FailedConfirmed(
                fallbackErr.message ?: directFailureError ?: fallbackErr::class.java.simpleName
            )
        } else {
            if (msgKey.isNotBlank()) {
                idempotencyGuard.markDeliveryUnknown(msgKey)
            }
            SendOutcome.DeliveryUnknown(
                fallbackErr.message ?: fallbackErr::class.java.simpleName
            )
        }
    }

    private fun isAccessibilityReadyForHandoff(
        useAccessibilityFallback: Boolean,
        contentSendInvoker: ((PendingIntent) -> Unit)?
    ): Boolean {
        if (!useAccessibilityFallback) return false
        if (contentSendInvoker != null) return true
        if (pendingReplyCoordinator.connectionStatus.value.isAccessibilityConnected ||
            com.example.service.AutoReplyAccessibilityService.activeInstance != null
        ) {
            return true
        }
        return runCatching {
            com.example.service.ServiceStatusHelper.inspectPermissions(context).isAccessibilityEnabled
        }.getOrDefault(false)
    }

    private fun sendContentIntentSafely(contentIntent: PendingIntent) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
            val options = ActivityOptions.makeBasic()
                .setPendingIntentBackgroundActivityStartMode(
                    ActivityOptions.MODE_BACKGROUND_ACTIVITY_START_ALLOWED
                )
            contentIntent.send(context, 0, null, null, null, null, options.toBundle())
        } else {
            contentIntent.send()
        }
    }

    companion object {
        private const val TAG = "ReplyDispatcher"
        const val MAX_MULTI_PRODUCT_IMAGES = 8
        const val WHATSAPP_PACKAGE = "com.whatsapp"
        const val WHATSAPP_BUSINESS_PACKAGE = "com.whatsapp.w4b"

        fun isWhatsAppQuickReplyPackage(packageName: String): Boolean {
            val clean = packageName.trim().lowercase()
            if (clean.isEmpty()) return false
            return clean == WHATSAPP_BUSINESS_PACKAGE ||
                clean == WHATSAPP_PACKAGE ||
                clean.startsWith("$WHATSAPP_PACKAGE.") ||
                clean.contains("whatsapp")
        }

        fun isConfirmedSendFailure(error: Throwable): Boolean {
            return error is PendingIntent.CanceledException ||
                error is SecurityException ||
                error is IllegalArgumentException
        }
    }
}
