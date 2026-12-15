package com.example.data.repository

import com.example.data.local.dao.ReplyLogDao
import com.example.data.local.entity.ReplyLogEntity
import com.example.engine.ReplySourceCategory
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale
import javax.inject.Inject
import javax.inject.Singleton

enum class DashboardGranularity(val labelAr: String) {
    DAY("يومي"),
    WEEK("أسبوعي"),
    MONTH("شهري")
}

enum class DashboardChartMode(val labelAr: String) {
    AREA("منحنى"),
    BAR("أعمدة")
}

data class DashboardBucket(
    val label: String,
    val fullRangeLabel: String,
    val autoRepliedCount: Int,
    val keywordRuleCount: Int,
    val aiAndAdvisorCount: Int,
    val otherAutoCount: Int,
    val failedCount: Int,
    val skippedCount: Int
)

data class DashboardSummary(
    val granularity: DashboardGranularity = DashboardGranularity.DAY,
    val buckets: List<DashboardBucket> = emptyList(),
    val todayCount: Int = 0,
    val thisWeekCount: Int = 0,
    val thisMonthCount: Int = 0,
    val totalInSelectedRange: Int = 0,
    val averagePerBucket: Float = 0f,
    val peakLabel: String = "—",
    val peakCount: Int = 0,
    val growthPercentVsPrevious: Float? = null
)

@Singleton
class DashboardRepository @Inject constructor(
    private val replyLogDao: ReplyLogDao
) {
    fun observeDashboard(
        granularity: DashboardGranularity,
        nowMs: Long = System.currentTimeMillis()
    ): Flow<DashboardSummary> {
        return replyLogDao.observeAllLogs().map { logs ->
            buildDashboardSummary(
                allLogs = logs,
                granularity = granularity,
                nowMs = nowMs
            )
        }
    }

    fun buildDashboardSummary(
        allLogs: List<ReplyLogEntity>,
        granularity: DashboardGranularity,
        nowMs: Long = System.currentTimeMillis()
    ): DashboardSummary {
        val todayStart = startOfDayMs(nowMs)
        val todayEnd = addDaysMs(todayStart, 1)

        val weekStart = startOfWeekMs(nowMs)
        val weekEnd = addWeeksMs(weekStart, 1)

        val monthStart = startOfMonthMs(nowMs)
        val monthEnd = addMonthsMs(monthStart, 1)

        val todayCount = countSuccessfulInWindow(allLogs, todayStart, todayEnd)
        val thisWeekCount = countSuccessfulInWindow(allLogs, weekStart, weekEnd)
        val thisMonthCount = countSuccessfulInWindow(allLogs, monthStart, monthEnd)

        val buckets = when (granularity) {
            DashboardGranularity.DAY -> buildDailyBuckets(allLogs, nowMs, dayCount = 14)
            DashboardGranularity.WEEK -> buildWeeklyBuckets(allLogs, nowMs, weekCount = 8)
            DashboardGranularity.MONTH -> buildMonthlyBuckets(allLogs, nowMs, monthCount = 12)
        }

        val totalInRange = buckets.sumOf { it.autoRepliedCount }
        val avgPerBucket = if (buckets.isEmpty()) 0f else totalInRange.toFloat() / buckets.size
        val peakBucket = buckets.maxByOrNull { it.autoRepliedCount }
        val peakCount = peakBucket?.autoRepliedCount ?: 0
        val peakLabel = if (peakCount > 0 && peakBucket != null) peakBucket.fullRangeLabel else "—"

        val growth = if (buckets.size >= 2) {
            val current = buckets.last().autoRepliedCount
            val previous = buckets[buckets.lastIndex - 1].autoRepliedCount
            when {
                previous == 0 && current == 0 -> null
                previous == 0 -> 100f
                else -> ((current - previous) * 100f) / previous
            }
        } else {
            null
        }

        return DashboardSummary(
            granularity = granularity,
            buckets = buckets,
            todayCount = todayCount,
            thisWeekCount = thisWeekCount,
            thisMonthCount = thisMonthCount,
            totalInSelectedRange = totalInRange,
            averagePerBucket = avgPerBucket,
            peakLabel = peakLabel,
            peakCount = peakCount,
            growthPercentVsPrevious = growth
        )
    }

    private fun buildDailyBuckets(
        allLogs: List<ReplyLogEntity>,
        nowMs: Long,
        dayCount: Int
    ): List<DashboardBucket> {
        val shortDateFmt = SimpleDateFormat("dd/MM", Locale.US)
        val fullDayFmt = SimpleDateFormat("EEEE dd/MM", Locale("ar"))

        return (dayCount - 1 downTo 0).map { daysAgo ->
            val start = addDaysMs(startOfDayMs(nowMs), -daysAgo)
            val end = addDaysMs(start, 1)
            summarizeWindow(
                label = shortDateFmt.format(Date(start)),
                fullRangeLabel = fullDayFmt.format(Date(start)),
                logs = allLogs.filter { it.timestamp in start until end }
            )
        }
    }

    private fun buildWeeklyBuckets(
        allLogs: List<ReplyLogEntity>,
        nowMs: Long,
        weekCount: Int
    ): List<DashboardBucket> {
        val shortDateFmt = SimpleDateFormat("dd/MM", Locale.US)
        val currentWeekStart = startOfWeekMs(nowMs)

        return (weekCount - 1 downTo 0).map { weeksAgo ->
            val start = addWeeksMs(currentWeekStart, -weeksAgo)
            val end = addWeeksMs(start, 1)
            val lastIncludedDayMs = end - 1L
            val startLabel = shortDateFmt.format(Date(start))
            val endLabel = shortDateFmt.format(Date(lastIncludedDayMs))
            summarizeWindow(
                label = startLabel,
                fullRangeLabel = "أسبوع $startLabel – $endLabel",
                logs = allLogs.filter { it.timestamp in start until end }
            )
        }
    }

    private fun buildMonthlyBuckets(
        allLogs: List<ReplyLogEntity>,
        nowMs: Long,
        monthCount: Int
    ): List<DashboardBucket> {
        val shortMonthFmt = SimpleDateFormat("MM/yy", Locale.US)
        val fullMonthFmt = SimpleDateFormat("MMMM yyyy", Locale("ar"))
        val currentMonthStart = startOfMonthMs(nowMs)

        return (monthCount - 1 downTo 0).map { monthsAgo ->
            val start = addMonthsMs(currentMonthStart, -monthsAgo)
            val end = addMonthsMs(start, 1)
            summarizeWindow(
                label = shortMonthFmt.format(Date(start)),
                fullRangeLabel = fullMonthFmt.format(Date(start)),
                logs = allLogs.filter { it.timestamp in start until end }
            )
        }
    }

    private fun summarizeWindow(
        label: String,
        fullRangeLabel: String,
        logs: List<ReplyLogEntity>
    ): DashboardBucket {
        var keywordRuleCount = 0
        var aiAndAdvisorCount = 0
        var otherAutoCount = 0
        var failedCount = 0
        var skippedCount = 0

        for (log in logs) {
            when {
                isSkippedStatus(log.deliveryMethod) -> skippedCount++
                isFailedStatus(log.deliveryMethod) -> failedCount++
                isSuccessfulAutoReply(log.deliveryMethod) -> {
                    when (classifySource(log)) {
                        SourceKind.KEYWORD -> keywordRuleCount++
                        SourceKind.AI -> aiAndAdvisorCount++
                        SourceKind.OTHER -> otherAutoCount++
                    }
                }
            }
        }

        return DashboardBucket(
            label = label,
            fullRangeLabel = fullRangeLabel,
            autoRepliedCount = keywordRuleCount + aiAndAdvisorCount + otherAutoCount,
            keywordRuleCount = keywordRuleCount,
            aiAndAdvisorCount = aiAndAdvisorCount,
            otherAutoCount = otherAutoCount,
            failedCount = failedCount,
            skippedCount = skippedCount
        )
    }

    private fun countSuccessfulInWindow(
        logs: List<ReplyLogEntity>,
        startMs: Long,
        endMs: Long
    ): Int {
        return logs.count { log ->
            log.timestamp in startMs until endMs && isSuccessfulAutoReply(log.deliveryMethod)
        }
    }

    private enum class SourceKind {
        KEYWORD,
        AI,
        OTHER
    }

    private fun classifySource(log: ReplyLogEntity): SourceKind {
        val category = log.sourceCategory.trim().ifEmpty {
            when {
                log.matchedRuleKeyword.trim() == "*" -> ReplySourceCategory.WILDCARD_RULE.name
                log.matchedRuleKeyword.isNotBlank() -> ReplySourceCategory.LOCAL_RULE.name
                log.deliveryMethod.contains("Webhook", ignoreCase = true) -> ReplySourceCategory.WEBHOOK.name
                else -> ReplySourceCategory.LOCAL_RULE.name
            }
        }
        return when (category) {
            ReplySourceCategory.LOCAL_RULE.name,
            ReplySourceCategory.WILDCARD_RULE.name -> SourceKind.KEYWORD
            ReplySourceCategory.AI_ENGINE.name,
            ReplySourceCategory.SMART_ADVISOR.name -> SourceKind.AI
            else -> SourceKind.OTHER
        }
    }

    private fun isSkippedStatus(method: String): Boolean {
        val trimmed = method.trim()
        return trimmed.isEmpty() ||
            trimmed.startsWith("SKIPPED_") ||
            trimmed == "NO_MATCH" ||
            trimmed == "REPLY_SUPPRESSED" ||
            trimmed == "WEBHOOK_NO_REPLY"
    }

    private fun isFailedStatus(method: String): Boolean {
        return method == MessageQueueWorker.STATUS_FAILED ||
            method == MessageQueueWorker.STATUS_FAILED_CONFIRMED ||
            method == MessageQueueWorker.STATUS_PERMANENTLY_FAILED ||
            method == MessageQueueWorker.STATUS_DELIVERY_UNKNOWN ||
            method == MessageQueueWorker.STATUS_IN_FLIGHT
    }

    private fun isSuccessfulAutoReply(method: String): Boolean {
        return !isSkippedStatus(method) && !isFailedStatus(method)
    }

    private fun startOfDayMs(timestampMs: Long): Long {
        return Calendar.getInstance().apply {
            timeInMillis = timestampMs
            set(Calendar.HOUR_OF_DAY, 0)
            set(Calendar.MINUTE, 0)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }.timeInMillis
    }

    private fun startOfWeekMs(timestampMs: Long): Long {
        return Calendar.getInstance().apply {
            timeInMillis = timestampMs
            set(Calendar.HOUR_OF_DAY, 0)
            set(Calendar.MINUTE, 0)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
            set(Calendar.DAY_OF_WEEK, firstDayOfWeek)
            if (timeInMillis > timestampMs) {
                add(Calendar.WEEK_OF_YEAR, -1)
            }
        }.timeInMillis
    }

    private fun startOfMonthMs(timestampMs: Long): Long {
        return Calendar.getInstance().apply {
            timeInMillis = timestampMs
            set(Calendar.DAY_OF_MONTH, 1)
            set(Calendar.HOUR_OF_DAY, 0)
            set(Calendar.MINUTE, 0)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }.timeInMillis
    }

    private fun addDaysMs(baseStartMs: Long, deltaDays: Int): Long {
        return Calendar.getInstance().apply {
            timeInMillis = baseStartMs
            add(Calendar.DAY_OF_YEAR, deltaDays)
        }.timeInMillis
    }

    private fun addWeeksMs(baseStartMs: Long, deltaWeeks: Int): Long {
        return Calendar.getInstance().apply {
            timeInMillis = baseStartMs
            add(Calendar.WEEK_OF_YEAR, deltaWeeks)
        }.timeInMillis
    }

    private fun addMonthsMs(baseStartMs: Long, deltaMonths: Int): Long {
        return Calendar.getInstance().apply {
            timeInMillis = baseStartMs
            add(Calendar.MONTH, deltaMonths)
        }.timeInMillis
    }
}
