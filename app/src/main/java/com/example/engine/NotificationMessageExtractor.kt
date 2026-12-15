package com.example.engine

import android.app.Notification
import android.app.Person
import android.os.Build
import android.os.Bundle
import android.os.Parcelable

data class ParsedNotificationMessage(
    val text: CharSequence?,
    val timestampMs: Long = 0L,
    val senderName: CharSequence? = null
)

data class ExtractedNotificationContent(
    val messageText: String,
    val messageTimestampMs: Long,
    val effectiveRawTitle: String,
    val fromMessagingStyle: Boolean
)

data class SelfOutgoingNotificationEvent(
    val messageText: String,
    val messageTimestampMs: Long,
    val effectiveRawTitle: String
)

object NotificationMessageExtractor {

    private val BIDI_CONTROL_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069]")
    private val DEFAULT_SELF_LABELS = setOf("أنت", "انت", "أنا", "انا", "you", "me")

    fun extractFromNotification(
        notification: Notification,
        rawTitle: String,
        conversationTitle: String?,
        isGroup: Boolean
    ): ExtractedNotificationContent? {
        val extras = notification.extras ?: return null
        val messages = readMessagingStyleMessages(extras)
        val selfNames = readSelfDisplayNames(extras)
        val bigText = extras.getCharSequence(Notification.EXTRA_BIG_TEXT)?.toString()
        val normalText = extras.getCharSequence(Notification.EXTRA_TEXT)?.toString()

        return extractFromMessageList(
            messages = messages,
            rawTitle = rawTitle,
            conversationTitle = conversationTitle,
            isGroup = isGroup,
            selfDisplayNames = selfNames,
            fallbackBigText = bigText,
            fallbackNormalText = normalText
        )
    }

    fun extractFromMessageList(
        messages: List<ParsedNotificationMessage>,
        rawTitle: String,
        conversationTitle: String? = null,
        isGroup: Boolean = false,
        selfDisplayNames: Set<String> = emptySet(),
        fallbackBigText: String? = null,
        fallbackNormalText: String? = null
    ): ExtractedNotificationContent? {
        val cleanedRawTitle = rawTitle.trim()

        val validIndexed = messages.withIndex().filter { (_, msg) ->
            !msg.text?.toString()?.trim().isNullOrEmpty()
        }

        if (validIndexed.isNotEmpty()) {
            // Pick the chronologically latest message (tie-break by last appearance in array)
            val latest = validIndexed.maxWithOrNull(
                compareBy<IndexedValue<ParsedNotificationMessage>>(
                    { it.value.timestampMs },
                    { it.index }
                )
            )?.value ?: return null

            val latestSender = latest.senderName?.toString()?.trim().orEmpty()
            if (isSelfSender(latestSender, cleanedRawTitle, selfDisplayNames)) {
                // Notification update was caused by our own outgoing reply; ignore so stale incoming
                // messages earlier in EXTRA_MESSAGES are not re-processed.
                return null
            }

            val latestText = latest.text?.toString()?.trim().orEmpty()
            if (latestText.isEmpty()) return null

            val effectiveTitle = cleanedRawTitle.ifEmpty {
                latestSender.ifEmpty { conversationTitle?.trim().orEmpty() }
            }
            if (effectiveTitle.isEmpty()) return null

            return ExtractedNotificationContent(
                messageText = latestText,
                messageTimestampMs = latest.timestampMs.coerceAtLeast(0L),
                effectiveRawTitle = effectiveTitle,
                fromMessagingStyle = true
            )
        }

        val fallbackText = fallbackBigText?.trim()?.takeIf { it.isNotEmpty() }
            ?: fallbackNormalText?.trim()?.takeIf { it.isNotEmpty() }
            ?: return null

        val effectiveTitle = cleanedRawTitle.ifEmpty { conversationTitle?.trim().orEmpty() }
        if (effectiveTitle.isEmpty()) return null

        return ExtractedNotificationContent(
            messageText = fallbackText,
            messageTimestampMs = 0L,
            effectiveRawTitle = effectiveTitle,
            fromMessagingStyle = false
        )
    }

    fun extractSelfOutgoingEvent(
        notification: Notification,
        rawTitle: String,
        conversationTitle: String?
    ): SelfOutgoingNotificationEvent? {
        val extras = notification.extras ?: return null
        val messages = readMessagingStyleMessages(extras)
        val selfNames = readSelfDisplayNames(extras)
        return extractSelfOutgoingFromMessageList(
            messages = messages,
            rawTitle = rawTitle,
            conversationTitle = conversationTitle,
            selfDisplayNames = selfNames
        )
    }

    fun extractSelfOutgoingFromMessageList(
        messages: List<ParsedNotificationMessage>,
        rawTitle: String,
        conversationTitle: String? = null,
        selfDisplayNames: Set<String> = emptySet()
    ): SelfOutgoingNotificationEvent? {
        val cleanedRawTitle = rawTitle.trim()
        val validIndexed = messages.withIndex().filter { (_, msg) ->
            !msg.text?.toString()?.trim().isNullOrEmpty()
        }
        if (validIndexed.isEmpty()) return null

        val latest = validIndexed.maxWithOrNull(
            compareBy<IndexedValue<ParsedNotificationMessage>>(
                { it.value.timestampMs },
                { it.index }
            )
        )?.value ?: return null

        val latestSender = latest.senderName?.toString()?.trim().orEmpty()
        if (!isSelfSender(latestSender, cleanedRawTitle, selfDisplayNames)) return null

        val latestText = latest.text?.toString()?.trim().orEmpty()
        if (latestText.isEmpty()) return null

        val effectiveTitle = cleanedRawTitle.ifEmpty { conversationTitle?.trim().orEmpty() }
        if (effectiveTitle.isEmpty()) return null

        return SelfOutgoingNotificationEvent(
            messageText = latestText,
            messageTimestampMs = latest.timestampMs.coerceAtLeast(0L),
            effectiveRawTitle = effectiveTitle
        )
    }

    internal fun isSelfSender(
        sender: String,
        rawTitle: String,
        selfDisplayNames: Set<String>
    ): Boolean {
        val cleanSender = normalizeLabel(sender)
        if (cleanSender.isEmpty()) return false

        val normalizedSelfNames = selfDisplayNames.map(::normalizeLabel).filter { it.isNotEmpty() }.toSet()
        if (cleanSender in normalizedSelfNames) {
            return true
        }

        val cleanTitle = normalizeLabel(rawTitle)
        return cleanSender in DEFAULT_SELF_LABELS && cleanSender != cleanTitle
    }

    private fun normalizeLabel(raw: String): String =
        raw.replace(BIDI_CONTROL_REGEX, "").trim().lowercase()

    private fun readMessagingStyleMessages(extras: Bundle): List<ParsedNotificationMessage> {
        val rawArray: Array<Parcelable>? = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            extras.getParcelableArray(Notification.EXTRA_MESSAGES, Parcelable::class.java)
        } else {
            @Suppress("DEPRECATION")
            extras.getParcelableArray(Notification.EXTRA_MESSAGES)
        }
        if (rawArray.isNullOrEmpty()) return emptyList()

        return rawArray.mapNotNull { item ->
            val bundle = item as? Bundle ?: return@mapNotNull null
            val text = bundle.getCharSequence("text")
            val time = bundle.getLong("time", 0L)
            val personName: CharSequence? = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                val person = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                    bundle.getParcelable("sender_person", Person::class.java)
                } else {
                    @Suppress("DEPRECATION")
                    bundle.getParcelable("sender_person") as? Person
                }
                person?.name
            } else {
                null
            }
            val senderName = personName?.takeIf { it.isNotBlank() } ?: bundle.getCharSequence("sender")
            ParsedNotificationMessage(
                text = text,
                timestampMs = time,
                senderName = senderName
            )
        }
    }

    private fun readSelfDisplayNames(extras: Bundle): Set<String> = buildSet {
        extras.getCharSequence(Notification.EXTRA_SELF_DISPLAY_NAME)
            ?.toString()
            ?.trim()
            ?.takeIf { it.isNotEmpty() }
            ?.let(::add)

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            val messagingUser = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                extras.getParcelable(Notification.EXTRA_MESSAGING_PERSON, Person::class.java)
            } else {
                @Suppress("DEPRECATION")
                extras.getParcelable(Notification.EXTRA_MESSAGING_PERSON) as? Person
            }
            messagingUser?.name?.toString()?.trim()?.takeIf { it.isNotEmpty() }?.let(::add)
        }
    }
}
