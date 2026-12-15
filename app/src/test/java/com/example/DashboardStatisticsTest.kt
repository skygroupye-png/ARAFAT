package com.example

import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.repository.DashboardGranularity
import com.example.data.repository.DashboardRepository
import com.example.engine.ReplySourceCategory
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import java.util.Calendar

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class DashboardStatisticsTest {

    private lateinit var db: AutoMateDatabase
    private lateinit var repository: DashboardRepository

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(
            ApplicationProvider.getApplicationContext(),
            AutoMateDatabase::class.java
        ).allowMainThreadQueries().build()
        repository = DashboardRepository(replyLogDao = db.replyLogDao())
    }

    @After
    fun tearDown() {
        db.close()
    }

    @Test
    fun `day granularity builds 14 buckets excluding skipped and failed logs from autoRepliedCount`() = runTest {
        val now = fixedTimestamp(2026, Calendar.NOVEMBER, 27, 15, 30)
        val oneDayMs = 86_400_000L

        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = now - 60_000L,
                deliveryMethod = "DirectReply",
                sourceCategory = ReplySourceCategory.LOCAL_RULE.name
            )
        )
        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = now - 30_000L,
                deliveryMethod = "Accessibility",
                sourceCategory = ReplySourceCategory.SMART_ADVISOR.name
            )
        )
        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = now - oneDayMs,
                deliveryMethod = "Webhook-DirectReply",
                sourceCategory = ReplySourceCategory.WEBHOOK.name
            )
        )
        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = now - 10_000L,
                deliveryMethod = MessageQueueWorker.STATUS_FAILED,
                sourceCategory = ReplySourceCategory.LOCAL_RULE.name
            )
        )
        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = now - 5_000L,
                deliveryMethod = MessageQueueWorker.STATUS_SKIPPED_COOLDOWN,
                sourceCategory = ReplySourceCategory.LOCAL_RULE.name
            )
        )

        val summary = repository.observeDashboard(DashboardGranularity.DAY, nowMs = now).first()

        assertEquals(14, summary.buckets.size)
        assertEquals(2, summary.todayCount)
        assertEquals(3, summary.totalInSelectedRange)

        val todayBucket = summary.buckets.last()
        assertEquals(2, todayBucket.autoRepliedCount)
        assertEquals(1, todayBucket.keywordRuleCount)
        assertEquals(1, todayBucket.aiAndAdvisorCount)
        assertEquals(1, todayBucket.failedCount)
        assertEquals(1, todayBucket.skippedCount)

        val yesterdayBucket = summary.buckets[summary.buckets.lastIndex - 1]
        assertEquals(1, yesterdayBucket.autoRepliedCount)
        assertEquals(1, yesterdayBucket.otherAutoCount)
        assertEquals(100f, summary.growthPercentVsPrevious ?: 0f, 0.1f)
    }

    @Test
    fun `week granularity builds 8 chronological weekly buckets and identifies peak`() = runTest {
        val now = fixedTimestamp(2026, Calendar.NOVEMBER, 27, 12, 0)
        val oneWeekMs = 7L * 86_400_000L

        // 3 replies in current week
        repeat(3) { idx ->
            db.replyLogDao().insertLog(
                sampleLog(
                    timestamp = now - (idx + 1) * 60_000L,
                    deliveryMethod = "DirectReply",
                    sourceCategory = ReplySourceCategory.LOCAL_RULE.name
                )
            )
        }
        // 5 replies two weeks ago (peak week)
        repeat(5) { idx ->
            db.replyLogDao().insertLog(
                sampleLog(
                    timestamp = now - (2 * oneWeekMs) - (idx * 60_000L),
                    deliveryMethod = "DirectReply",
                    sourceCategory = ReplySourceCategory.AI_ENGINE.name
                )
            )
        }

        val summary = repository.observeDashboard(DashboardGranularity.WEEK, nowMs = now).first()

        assertEquals(8, summary.buckets.size)
        assertEquals(3, summary.thisWeekCount)
        assertEquals(8, summary.totalInSelectedRange)
        assertEquals(5, summary.peakCount)
        assertEquals(3, summary.buckets.last().autoRepliedCount)
        assertEquals(5, summary.buckets[summary.buckets.lastIndex - 2].autoRepliedCount)
    }

    @Test
    fun `month granularity builds 12 monthly buckets across year boundary`() = runTest {
        val now = fixedTimestamp(2026, Calendar.NOVEMBER, 27, 10, 0)
        val janTimestamp = fixedTimestamp(2026, Calendar.JANUARY, 15, 14, 0)
        val novTimestamp = fixedTimestamp(2026, Calendar.NOVEMBER, 3, 9, 0)

        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = janTimestamp,
                deliveryMethod = "DirectReply",
                sourceCategory = ReplySourceCategory.LOCAL_RULE.name
            )
        )
        db.replyLogDao().insertLog(
            sampleLog(
                timestamp = novTimestamp,
                deliveryMethod = "DirectReply",
                sourceCategory = ReplySourceCategory.SMART_ADVISOR.name
            )
        )

        val summary = repository.observeDashboard(DashboardGranularity.MONTH, nowMs = now).first()

        assertEquals(12, summary.buckets.size)
        assertEquals(1, summary.thisMonthCount)
        assertEquals(2, summary.totalInSelectedRange)
        assertEquals("01/26", summary.buckets[1].label)
        assertEquals(1, summary.buckets[1].autoRepliedCount)
        assertEquals("11/26", summary.buckets.last().label)
        assertEquals(1, summary.buckets.last().autoRepliedCount)
    }

    @Test
    fun `empty repository returns zero totals and null growth`() = runTest {
        val now = fixedTimestamp(2026, Calendar.NOVEMBER, 27, 10, 0)
        val summary = repository.observeDashboard(DashboardGranularity.DAY, nowMs = now).first()

        assertEquals(0, summary.todayCount)
        assertEquals(0, summary.thisWeekCount)
        assertEquals(0, summary.thisMonthCount)
        assertEquals(0, summary.totalInSelectedRange)
        assertEquals(0, summary.peakCount)
        assertTrue(summary.buckets.all { it.autoRepliedCount == 0 })
        assertNull(summary.growthPercentVsPrevious)
    }

    private fun fixedTimestamp(year: Int, month: Int, day: Int, hour: Int, minute: Int): Long {
        return Calendar.getInstance().apply {
            set(Calendar.YEAR, year)
            set(Calendar.MONTH, month)
            set(Calendar.DAY_OF_MONTH, day)
            set(Calendar.HOUR_OF_DAY, hour)
            set(Calendar.MINUTE, minute)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }.timeInMillis
    }

    private fun sampleLog(
        timestamp: Long,
        deliveryMethod: String,
        sourceCategory: String
    ): ReplyLogEntity {
        return ReplyLogEntity(
            senderName = "Tester",
            packageName = "com.whatsapp",
            incomingMessage = "مرحبا",
            sentReply = "أهلاً بك",
            isGroup = false,
            deliveryMethod = deliveryMethod,
            timestamp = timestamp,
            sourceCategory = sourceCategory
        )
    }
}
