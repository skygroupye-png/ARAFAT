package com.example.engine

import com.example.data.local.entity.ReplyLogEntity
import java.util.concurrent.ConcurrentHashMap

/**
 * Thread-safe L1 conversation cache backed by Room hydration for Echo & Cooldown guards.
 * Uses `0L` as a sentinel in [lastReplyTimestamps] to indicate DB was queried and had no record.
 */
internal class ConversationGuardState {

    private data class SentEcho(
        val normalizedText: String,
        val normalizedCaption: String,
        val timestampMs: Long
    )

    private val lastSentReplies = ConcurrentHashMap<String, SentEcho>()
    private val lastReplyTimestamps = ConcurrentHashMap<String, Long>()

    fun recordSent(convKey: String, replyText: String, timestampMs: Long) {
        if (convKey.isBlank()) return
        lastReplyTimestamps[convKey] = timestampMs
        val echo = buildSentEcho(replyText, timestampMs)
        if (echo != null) {
            lastSentReplies[convKey] = echo
        }
    }

    suspend fun isRecentEcho(
        convKey: String,
        legacyConvKey: String? = null,
        normalizedIncoming: String,
        nowMs: Long,
        windowMs: Long,
        fetchLatestFromDb: suspend (String) -> ReplyLogEntity?
    ): Boolean {
        if (normalizedIncoming.isEmpty()) return false

        val cached = lastSentReplies[convKey]
            ?: legacyConvKey?.let { lastSentReplies[it] }
            ?: hydrateFromDb(convKey, fetchLatestFromDb)

        if (cached == null) return false
        val elapsed = nowMs - cached.timestampMs
        if (elapsed !in 0L..windowMs) return false
        return cached.normalizedText == normalizedIncoming ||
            (cached.normalizedCaption.isNotEmpty() && cached.normalizedCaption == normalizedIncoming)
    }

    suspend fun isCooldownActive(
        convKey: String,
        legacyConvKey: String? = null,
        nowMs: Long,
        cooldownMs: Long,
        fetchLatestFromDb: suspend (String) -> ReplyLogEntity?
    ): Boolean {
        if (cooldownMs <= 0L) return false

        var lastSentAt = lastReplyTimestamps[convKey]
            ?: legacyConvKey?.let { lastReplyTimestamps[it] }

        if (lastSentAt == null) {
            hydrateFromDb(convKey, fetchLatestFromDb)
            lastSentAt = lastReplyTimestamps[convKey]
        }

        if (lastSentAt == null || lastSentAt <= 0L) return false
        val elapsed = nowMs - lastSentAt
        return elapsed in 0L until cooldownMs
    }

    fun clearRamCache() {
        lastSentReplies.clear()
        lastReplyTimestamps.clear()
    }

    private suspend fun hydrateFromDb(
        convKey: String,
        fetchLatestFromDb: suspend (String) -> ReplyLogEntity?
    ): SentEcho? {
        if (convKey.isBlank()) return null
        // Avoid repeated DB queries if we already checked this conversation
        if (lastReplyTimestamps.containsKey(convKey)) {
            return lastSentReplies[convKey]
        }
        val latest = runCatching { fetchLatestFromDb(convKey) }.getOrNull()
        if (latest == null || latest.timestamp <= 0L) {
            lastReplyTimestamps.putIfAbsent(convKey, 0L)
            return null
        }
        lastReplyTimestamps[convKey] = latest.timestamp
        val echo = buildSentEcho(latest.sentReply, latest.timestamp)
        if (echo != null) {
            lastSentReplies[convKey] = echo
        }
        return echo
    }

    private fun buildSentEcho(replyText: String, timestampMs: Long): SentEcho? {
        val cleanFull = NotificationCoordinator.normalizeForComparison(replyText)
        if (cleanFull.isEmpty()) return null
        val strippedPrefix = replyText
            .removePrefix("[صورة منتج]\n")
            .removePrefix("[صورة منتج]")
            .removePrefix("[صورة] ")
            .removePrefix("[صورة]")
        val cleanCaption = NotificationCoordinator.normalizeForComparison(strippedPrefix)
        return SentEcho(
            normalizedText = cleanFull,
            normalizedCaption = if (cleanCaption != cleanFull) cleanCaption else "",
            timestampMs = timestampMs
        )
    }
}
