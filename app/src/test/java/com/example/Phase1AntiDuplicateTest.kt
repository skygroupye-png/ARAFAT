package com.example

import com.example.data.local.entity.ReplyLogEntity
import com.example.engine.ConversationGuardState
import com.example.engine.IdempotencyGuard
import com.example.engine.InboundMessageCoalescer
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationMessageExtractor
import com.example.engine.NotificationPayload
import com.example.engine.ParsedNotificationMessage
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class Phase1AntiDuplicateTest {

    @Test
    fun `extractor picks latest incoming message from stacked MessagingStyle messages`() {
        val extracted = NotificationMessageExtractor.extractFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(text = "السلام عليكم", timestampMs = 1_000L, senderName = "أحمد"),
                ParsedNotificationMessage(text = "بكم عطر العود؟", timestampMs = 2_500L, senderName = "أحمد")
            ),
            rawTitle = "أحمد",
            fallbackBigText = "السلام عليكم\nبكم عطر العود؟"
        )

        assertNotNull(extracted)
        assertEquals("بكم عطر العود؟", extracted?.messageText)
        assertEquals(2_500L, extracted?.messageTimestampMs)
        assertTrue(extracted?.fromMessagingStyle == true)
    }

    @Test
    fun `extractor returns null when latest MessagingStyle message is self authored`() {
        val extracted = NotificationMessageExtractor.extractFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(text = "بكم التوصيل؟", timestampMs = 1_000L, senderName = "سارة"),
                ParsedNotificationMessage(text = "التوصيل مجاني للطلبات فوق 200", timestampMs = 2_000L, senderName = "أنت")
            ),
            rawTitle = "سارة",
            selfDisplayNames = setOf("متجر النخبة")
        )

        assertNull(extracted)

        val customSelf = NotificationMessageExtractor.extractFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(text = "متى يصل؟", timestampMs = 1_000L, senderName = "سارة"),
                ParsedNotificationMessage(text = "خلال يومين", timestampMs = 2_000L, senderName = "متجر النخبة")
            ),
            rawTitle = "سارة",
            selfDisplayNames = setOf("متجر النخبة")
        )
        assertNull(customSelf)
    }

    @Test
    fun `extractor picks customer follow-up after intermediate self reply`() {
        val extracted = NotificationMessageExtractor.extractFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(text = "مرحبا", timestampMs = 1_000L, senderName = "فهد"),
                ParsedNotificationMessage(text = "أهلاً بك", timestampMs = 1_500L, senderName = "أنت"),
                ParsedNotificationMessage(text = "هل متوفر مقاس كبير؟", timestampMs = 3_000L, senderName = "فهد")
            ),
            rawTitle = "فهد"
        )

        assertNotNull(extracted)
        assertEquals("هل متوفر مقاس كبير؟", extracted?.messageText)
        assertEquals(3_000L, extracted?.messageTimestampMs)
    }

    @Test
    fun `extractor falls back to bigText and normalText when MessagingStyle absent`() {
        val extracted = NotificationMessageExtractor.extractFromMessageList(
            messages = emptyList(),
            rawTitle = "عميل جديد",
            fallbackBigText = "   ",
            fallbackNormalText = "تفاصيل المنتج لو سمحت"
        )

        assertNotNull(extracted)
        assertEquals("تفاصيل المنتج لو سمحت", extracted?.messageText)
        assertEquals(0L, extracted?.messageTimestampMs)
        assertFalse(extracted?.fromMessagingStyle == true)
    }

    @Test
    fun `deriveMsgKey incorporates messageTimestampMs when positive and matches 3-arg at zero`() {
        val legacyKey = IdempotencyGuard.deriveMsgKey("com.whatsapp", "sbn-1", "مرحبا")
        val zeroTsKey = IdempotencyGuard.deriveMsgKey("com.whatsapp", "sbn-1", "مرحبا", 0L)
        val ts1Key = IdempotencyGuard.deriveMsgKey("com.whatsapp", "sbn-1", "مرحبا", 1_700_000_001_000L)
        val ts1Replay = IdempotencyGuard.deriveMsgKey("com.whatsapp", "sbn-1", "  مرحبا  ", 1_700_000_001_000L)
        val ts2Key = IdempotencyGuard.deriveMsgKey("com.whatsapp", "sbn-1", "مرحبا", 1_700_000_009_000L)

        assertEquals(legacyKey, zeroTsKey)
        assertEquals(ts1Key, ts1Replay)
        assertNotEquals(legacyKey, ts1Key)
        assertNotEquals(ts1Key, ts2Key)
    }

    @Test
    fun `coalescer merges rapid burst per conversation and deduplicates repeated segments`() = runTest {
        val dispatcher = StandardTestDispatcher(testScheduler)
        val scope = TestScope(dispatcher)
        val coalescer = InboundMessageCoalescer(scope = scope, debounceMs = 2_500L)
        val flushed = mutableListOf<NotificationPayload>()

        coalescer.submit(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-a",
                notificationId = "1",
                senderName = "خالد",
                rawTitle = "خالد",
                messageText = "السلام عليكم",
                messageTimestampMs = 1_000L
            )
        ) { flushed += it }

        advanceTimeBy(1_000L)
        runCurrent()
        assertEquals(0, flushed.size)

        // Duplicate update with same timestamp -> ignored in burst text
        coalescer.submit(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-a",
                notificationId = "1",
                senderName = "خالد",
                rawTitle = "خالد",
                messageText = "السلام عليكم",
                messageTimestampMs = 1_000L
            )
        ) { flushed += it }

        advanceTimeBy(1_000L)
        runCurrent()
        assertEquals(0, flushed.size)

        // Follow-up question before debounce expires
        coalescer.submit(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-a",
                notificationId = "1",
                senderName = "خالد",
                rawTitle = "خالد",
                messageText = "بكم عطر المسك؟",
                messageTimestampMs = 2_200L
            )
        ) { flushed += it }

        // Separate customer conversation stays independent
        coalescer.submit(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-b",
                notificationId = "2",
                senderName = "نورة",
                rawTitle = "نورة",
                messageText = "متى تفتحون؟",
                messageTimestampMs = 2_300L
            )
        ) { flushed += it }

        advanceTimeBy(2_000L)
        runCurrent()
        assertEquals(0, flushed.size)

        advanceTimeBy(600L)
        runCurrent()
        assertEquals(2, flushed.size)

        val khaledPayload = flushed.first { it.senderName == "خالد" }
        assertEquals("السلام عليكم\nبكم عطر المسك؟", khaledPayload.messageText)
        assertEquals(2_200L, khaledPayload.messageTimestampMs)

        val nouraPayload = flushed.first { it.senderName == "نورة" }
        assertEquals("متى تفتحون؟", nouraPayload.messageText)
        assertEquals(0, coalescer.pendingCount())
    }

    @Test
    fun `conversation guard recovers cooldown and echo suppression from Room log after RAM clear`() = runTest {
        val guard = ConversationGuardState()
        val convKey = "com.whatsapp|dm|أحمد"
        val sentAt = 10_000_000L

        val persistedLog = ReplyLogEntity(
            senderName = "أحمد",
            packageName = "com.whatsapp",
            incomingMessage = "بكم العطر؟",
            sentReply = "[صورة منتج]\nسعر العطر 150 ريال",
            isGroup = false,
            deliveryMethod = "SmartAdvisor-ProductImage",
            timestamp = sentAt,
            msgKey = "k1",
            conversationKey = convKey
        )

        // Simulate app/service restart: RAM cache is empty, only Room log exists
        guard.clearRamCache()

        // 30s later: echo matching stripped caption is blocked
        assertTrue(
            guard.isRecentEcho(
                convKey = convKey,
                normalizedIncoming = NotificationCoordinator.normalizeForComparison("سعر العطر 150 ريال"),
                nowMs = sentAt + 30_000L,
                windowMs = NotificationCoordinator.ECHO_WINDOW_MS,
                fetchLatestFromDb = { persistedLog }
            )
        )

        // 2 minutes later (within 5m cooldown): cooldown still active after RAM clear
        assertTrue(
            guard.isCooldownActive(
                convKey = convKey,
                nowMs = sentAt + 120_000L,
                cooldownMs = 5L * 60_000L,
                fetchLatestFromDb = { persistedLog }
            )
        )

        // After 6 minutes: both echo and cooldown expired
        assertFalse(
            guard.isRecentEcho(
                convKey = convKey,
                normalizedIncoming = NotificationCoordinator.normalizeForComparison("سعر العطر 150 ريال"),
                nowMs = sentAt + 6L * 60_000L,
                windowMs = NotificationCoordinator.ECHO_WINDOW_MS,
                fetchLatestFromDb = { persistedLog }
            )
        )
        assertFalse(
            guard.isCooldownActive(
                convKey = convKey,
                nowMs = sentAt + 6L * 60_000L,
                cooldownMs = 5L * 60_000L,
                fetchLatestFromDb = { persistedLog }
            )
        )
    }
}
