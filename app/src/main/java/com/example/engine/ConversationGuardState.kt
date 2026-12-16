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
    private val recentPackageEchoes = ConcurrentHashMap<String, MutableList<SentEcho>>()

    fun recordPreSendEcho(
        convKey: String,
        replyText: String,
        timestampMs: Long,
        packageName: String = ""
    ) {
        if (convKey.isBlank()) return
        val echo = buildSentEcho(replyText, timestampMs) ?: return
        lastSentReplies[convKey] = echo
        val cleanPkg = packageName.trim().lowercase().ifBlank {
            convKey.substringBefore('|').substringBefore(':').trim().lowercase()
        }
        if (cleanPkg.isNotEmpty()) {
            val list = recentPackageEchoes.getOrPut(cleanPkg) { mutableListOf() }
            synchronized(list) {
                list.removeAll { timestampMs - it.timestampMs > FAST_PACKAGE_ECHO_WINDOW_MS }
                list.add(echo)
                if (list.size > 15) {
                    list.removeAt(0)
                }
            }
        }
    }

    fun recordSent(
        convKey: String,
        replyText: String,
        timestampMs: Long,
        packageName: String = ""
    ) {
        if (convKey.isBlank()) return
        lastReplyTimestamps[convKey] = timestampMs
        recordPreSendEcho(
            convKey = convKey,
            replyText = replyText,
            timestampMs = timestampMs,
            packageName = packageName
        )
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

        if (cached != null) {
            val elapsed = nowMs - cached.timestampMs
            if (elapsed in 0L..windowMs && matchesEchoText(cached, normalizedIncoming)) {
                return true
            }
        }

        // Fast fallback for immediate DirectReply notification updates (< 4s) even if Android
        // changed notification title/count formatting on the echo SBN
        val cleanPkg = convKey.substringBefore('|').substringBefore(':').trim().lowercase()
        val pkgList = if (cleanPkg.isNotEmpty()) recentPackageEchoes[cleanPkg] else null
        if (pkgList != null) {
            synchronized(pkgList) {
                pkgList.removeAll { nowMs - it.timestampMs > FAST_PACKAGE_ECHO_WINDOW_MS }
                if (pkgList.any { (nowMs - it.timestampMs) in 0L..FAST_PACKAGE_ECHO_WINDOW_MS && matchesEchoText(it, normalizedIncoming) }) {
                    return true
                }
            }
        }
        return false
    }

    private fun matchesEchoText(cached: SentEcho, normalizedIncoming: String): Boolean {
        if (cached.normalizedText == normalizedIncoming ||
            (cached.normalizedCaption.isNotEmpty() && cached.normalizedCaption == normalizedIncoming)
        ) {
            return true
        }
        val cleanPrefix = normalizedIncoming
            .removeSuffix("...")
            .removeSuffix("…")
            .trim()
        if (cleanPrefix.length >= 16 &&
            (cleanPrefix.length < normalizedIncoming.length) &&
            (cached.normalizedText.startsWith(cleanPrefix) ||
                (cached.normalizedCaption.isNotEmpty() && cached.normalizedCaption.startsWith(cleanPrefix)))
        ) {
            return true
        }
        return false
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
        recentPackageEchoes.clear()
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
            .replace(Regex("""^\[صور منتجات \(\d+\)\]\n?"""), "")
            .removePrefix("[صورة منتج]\n")
            .removePrefix("[صورة منتج]")
            .removePrefix("[صورة تصنيف]\n")
            .removePrefix("[صورة تصنيف]")
            .removePrefix("[صورة] ")
            .removePrefix("[صورة]")
        val cleanCaption = NotificationCoordinator.normalizeForComparison(strippedPrefix)
        return SentEcho(
            normalizedText = cleanFull,
            normalizedCaption = if (cleanCaption != cleanFull) cleanCaption else "",
            timestampMs = timestampMs
        )
    }

    companion object {
        private const val FAST_PACKAGE_ECHO_WINDOW_MS = 4_000L
    }
}
