package com.example.engine

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Coalesces rapid consecutive notifications from the same conversation within [debounceMs]
 * into a single combined [NotificationPayload] before processing.
 */
@Singleton
class InboundMessageCoalescer internal constructor(
    private val scope: CoroutineScope,
    private val debounceMs: Long
) {
    @Inject
    constructor() : this(
        scope = CoroutineScope(SupervisorJob() + Dispatchers.Default),
        debounceMs = DEFAULT_DEBOUNCE_MS
    )

    private data class PendingBurst(
        val latestPayload: NotificationPayload,
        val segments: MutableList<String>,
        val seenNormalizedSegments: MutableSet<String>,
        val seenTimestamps: MutableSet<Long>,
        var generation: Long,
        var job: Job? = null
    )

    private val lock = Any()
    private val pendingByConversation = mutableMapOf<String, PendingBurst>()

    fun submit(
        payload: NotificationPayload,
        onFlush: suspend (NotificationPayload) -> Unit
    ) {
        val convKey = ConversationKey.build(
            packageName = payload.packageName,
            senderName = payload.senderName,
            phone = payload.phone,
            groupName = payload.groupName,
            isGroup = payload.isGroup
        )

        if (debounceMs <= 0L) {
            scope.launch { onFlush(payload) }
            return
        }

        val generationToRun: Long
        synchronized(lock) {
            val existing = pendingByConversation[convKey]
            val incomingSegment = payload.messageText.trim()
            val normalizedSegment = NotificationCoordinator.normalizeForComparison(incomingSegment)

            if (existing == null) {
                val nextGen = 1L
                val segments = mutableListOf<String>()
                val seenNormalized = mutableSetOf<String>()
                val seenTs = mutableSetOf<Long>()
                if (incomingSegment.isNotEmpty()) {
                    segments.add(incomingSegment)
                    if (normalizedSegment.isNotEmpty()) seenNormalized.add(normalizedSegment)
                }
                if (payload.messageTimestampMs > 0L) {
                    seenTs.add(payload.messageTimestampMs)
                }
                val burst = PendingBurst(
                    latestPayload = payload,
                    segments = segments,
                    seenNormalizedSegments = seenNormalized,
                    seenTimestamps = seenTs,
                    generation = nextGen
                )
                pendingByConversation[convKey] = burst
                generationToRun = nextGen
                burst.job = launchFlushJob(convKey, generationToRun, onFlush)
            } else {
                existing.job?.cancel()
                val nextGen = existing.generation + 1L
                existing.generation = nextGen

                val isDuplicateTimestamp = payload.messageTimestampMs > 0L &&
                    payload.messageTimestampMs in existing.seenTimestamps
                val isDuplicateText = normalizedSegment.isNotEmpty() &&
                    normalizedSegment in existing.seenNormalizedSegments

                if (!isDuplicateTimestamp && !isDuplicateText && incomingSegment.isNotEmpty()) {
                    existing.segments.add(incomingSegment)
                    if (normalizedSegment.isNotEmpty()) {
                        existing.seenNormalizedSegments.add(normalizedSegment)
                    }
                }
                if (payload.messageTimestampMs > 0L) {
                    existing.seenTimestamps.add(payload.messageTimestampMs)
                }

                val merged = mergePayloads(existing.latestPayload, payload, existing.segments)
                pendingByConversation[convKey] = existing.copy(latestPayload = merged, generation = nextGen)
                generationToRun = nextGen
                pendingByConversation[convKey]?.job = launchFlushJob(convKey, generationToRun, onFlush)
            }
        }
    }

    private fun launchFlushJob(
        convKey: String,
        expectedGeneration: Long,
        onFlush: suspend (NotificationPayload) -> Unit
    ): Job {
        return scope.launch {
            delay(debounceMs)
            val payloadToFlush: NotificationPayload? = synchronized(lock) {
                val current = pendingByConversation[convKey]
                if (current != null && current.generation == expectedGeneration) {
                    pendingByConversation.remove(convKey)
                    current.latestPayload
                } else {
                    null
                }
            }
            if (payloadToFlush != null) {
                onFlush(payloadToFlush)
            }
        }
    }

    private fun mergePayloads(
        previous: NotificationPayload,
        newest: NotificationPayload,
        segments: List<String>
    ): NotificationPayload {
        val combinedText = segments.joinToString("\n").ifBlank { newest.messageText }
        return newest.copy(
            messageText = combinedText,
            replyAction = newest.replyAction ?: previous.replyAction,
            contentIntent = newest.contentIntent ?: previous.contentIntent,
            directSendInvoker = newest.directSendInvoker ?: previous.directSendInvoker,
            contentSendInvoker = newest.contentSendInvoker ?: previous.contentSendInvoker,
            phone = newest.phone.ifBlank { previous.phone },
            groupName = newest.groupName ?: previous.groupName,
            messageTimestampMs = maxOf(previous.messageTimestampMs, newest.messageTimestampMs),
            telegramUsername = newest.telegramUsername.ifBlank { previous.telegramUsername },
            telegramUserId = newest.telegramUserId.ifBlank { previous.telegramUserId },
            telegramChatId = newest.telegramChatId.ifBlank { previous.telegramChatId },
            whatsappJid = newest.whatsappJid.ifBlank { previous.whatsappJid },
            subText = newest.subText.ifBlank { previous.subText }
        )
    }

    fun pendingCount(): Int = synchronized(lock) { pendingByConversation.size }

    fun cancelConversation(convKey: String): Boolean {
        val cleanKey = convKey.trim()
        if (cleanKey.isEmpty()) return false
        return synchronized(lock) {
            val removed = pendingByConversation.remove(cleanKey)
            removed?.job?.cancel()
            removed != null
        }
    }

    fun cancelAll() {
        synchronized(lock) {
            pendingByConversation.values.forEach { it.job?.cancel() }
            pendingByConversation.clear()
        }
    }

    companion object {
        const val DEFAULT_DEBOUNCE_MS = 2_500L
    }
}
