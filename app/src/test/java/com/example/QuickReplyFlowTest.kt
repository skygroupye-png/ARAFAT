package com.example

import com.example.data.local.entity.ReplyRuleEntity
import com.example.engine.ImageDeliveryState
import com.example.engine.PendingAccessibilityReply
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.network.wordpress.WordPressRestClient
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class QuickReplyFlowTest {

    @Test
    fun `isWhatsAppQuickReplyPackage accepts Business, standard, and modded WhatsApp packages`() {
        assertTrue(ReplyDispatcher.isWhatsAppQuickReplyPackage("com.whatsapp.w4b"))
        assertTrue(ReplyDispatcher.isWhatsAppQuickReplyPackage("com.whatsapp"))
        assertTrue(ReplyDispatcher.isWhatsAppQuickReplyPackage("com.gbwhatsapp"))
        assertFalse(ReplyDispatcher.isWhatsAppQuickReplyPackage("org.telegram.messenger"))
        assertFalse(ReplyDispatcher.isWhatsAppQuickReplyPackage("com.facebook.orca"))
        assertFalse(ReplyDispatcher.isWhatsAppQuickReplyPackage(""))
    }

    @Test
    fun `normalizeQuickReplyCommand ensures single leading slash and trims extras`() {
        assertEquals("/لحافتتركي", ReplyRuleEntity.normalizeQuickReplyCommand("لحافتتركي"))
        assertEquals("/لحافتتركي", ReplyRuleEntity.normalizeQuickReplyCommand("  /لحافتتركي  "))
        assertEquals("/لحافتتركي", ReplyRuleEntity.normalizeQuickReplyCommand("/لحافتتركي\nسطر إضافي"))
        assertEquals("", ReplyRuleEntity.normalizeQuickReplyCommand("   "))
    }

    @Test
    fun `extractQuickReplyShortcut removes slash cleanly`() {
        assertEquals("لحافتتركي", ReplyRuleEntity.extractQuickReplyShortcut("/لحافتتركي"))
        assertEquals("لحافتتركي", ReplyRuleEntity.extractQuickReplyShortcut("لحافتتركي"))
        assertEquals("", ReplyRuleEntity.extractQuickReplyShortcut("/"))
    }

    @Test
    fun `reply type helpers distinguish quick reply from image attachment types`() {
        assertTrue(ReplyRuleEntity.isQuickReplyType(ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY))
        assertFalse(ReplyRuleEntity.isQuickReplyType(ReplyRuleEntity.REPLY_TYPE_TEXT))
        assertFalse(ReplyRuleEntity.isImageAttachmentType(ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY))
        assertTrue(ReplyRuleEntity.isImageAttachmentType(ReplyRuleEntity.REPLY_TYPE_IMAGE))
        assertTrue(ReplyRuleEntity.isImageAttachmentType(ReplyRuleEntity.REPLY_TYPE_BOTH))
    }

    @Test
    fun `WordPress normalizeReplyType preserves QUICK_REPLY`() {
        assertEquals(
            ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY,
            WordPressRestClient.normalizeReplyType("quick_reply")
        )
        assertEquals(
            ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY,
            WordPressRestClient.normalizeReplyType("QUICK_REPLY")
        )
    }

    @Test
    fun `PendingReplyCoordinator enqueues and tracks state for quick reply`() {
        var nowMs = 1_000L
        val coordinator = PendingReplyCoordinator(clockMs = { nowMs })
        val pending = PendingAccessibilityReply(
            msgKey = "qr-msg-1",
            targetPackage = "com.whatsapp.w4b",
            senderName = "صادق مقراض",
            replyText = "/لحافتتركي",
            createdAtMs = nowMs,
            deliveryState = ImageDeliveryState.QUEUED,
            isQuickReply = true
        )

        coordinator.enqueue(pending)

        assertEquals(ImageDeliveryState.QUEUED, coordinator.getDeliveryState("qr-msg-1"))
        val peeked = coordinator.peekValidForPackage("com.whatsapp.w4b")
        assertNotNull(peeked)
        assertTrue(peeked!!.isQuickReply)
        assertEquals("/لحافتتركي", peeked.replyText)
        assertNull(coordinator.peekValidForPackage("com.whatsapp"))

        assertTrue(coordinator.consumeAtomic(pending.id))
        assertNull(coordinator.peekValidForPackage("com.whatsapp.w4b"))
    }
}
