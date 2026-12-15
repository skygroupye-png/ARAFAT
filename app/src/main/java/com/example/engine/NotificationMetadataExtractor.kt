package com.example.engine

import android.app.Notification
import android.app.Person
import android.os.Build
import android.os.Bundle
import android.os.Parcelable
import android.service.notification.StatusBarNotification

data class ExtractedChannelMetadata(
    val phoneNumber: String = "",
    val whatsappJid: String = "",
    val telegramUserId: String = "",
    val telegramUsername: String = "",
    val telegramChatId: String = "",
    val subText: String = ""
)

object NotificationMetadataExtractor {

    private val BIDI_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069\uFEFF]")
    private val WA_JID_REGEX = Regex("""(\d{7,15})@(?:s\.whatsapp\.net|c\.us)""", RegexOption.IGNORE_CASE)
    private val PHONE_CANDIDATE_REGEX = Regex("""(\+?\d[\d\s\-()]{6,20}\d)""")
    private val TELEGRAM_USERNAME_REGEX = Regex("""@([A-Za-z][A-Za-z0-9_]{2,63})""")
    private val TELEGRAM_USER_ID_URI_REGEX = Regex("""(?:user_id=|tg:user\?id=|telegram:user:)(\d{4,20})""", RegexOption.IGNORE_CASE)
    private val TELEGRAM_CHAT_ID_URI_REGEX = Regex("""(?:chat_id=|dialog_|tg:chat\?id=)(-?\d{4,20})""", RegexOption.IGNORE_CASE)
    private val PURE_DIGITS_ID_REGEX = Regex("""^(-?\d{5,20})$""")

    fun extract(
        sbn: StatusBarNotification,
        rawTitle: String
    ): ExtractedChannelMetadata {
        val notification = sbn.notification
        val extras = notification?.extras ?: Bundle.EMPTY
        val pkg = sbn.packageName?.trim().orEmpty().lowercase()
        val shortcutId = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            notification?.shortcutId?.trim().orEmpty()
        } else {
            ""
        }
        val subText = extras.getCharSequence(Notification.EXTRA_SUB_TEXT)?.toString()?.trim().orEmpty()
        val infoText = extras.getCharSequence(Notification.EXTRA_INFO_TEXT)?.toString()?.trim().orEmpty()
        val sbnTag = sbn.tag?.trim().orEmpty()
        val sbnKey = sbn.key?.trim().orEmpty()

        val personCandidates = collectPersonStrings(extras)
        val allHints = buildList {
            if (shortcutId.isNotEmpty()) add(shortcutId)
            if (sbnTag.isNotEmpty()) add(sbnTag)
            if (sbnKey.isNotEmpty()) add(sbnKey)
            if (rawTitle.isNotBlank()) add(rawTitle)
            if (subText.isNotEmpty()) add(subText)
            if (infoText.isNotEmpty()) add(infoText)
            addAll(personCandidates)
        }

        var whatsappJid = ""
        var phoneNumber = ""
        var telegramUsername = ""
        var telegramUserId = ""
        var telegramChatId = ""

        if (pkg.startsWith("com.whatsapp")) {
            for (hint in allHints) {
                if (whatsappJid.isEmpty()) {
                    WA_JID_REGEX.find(hint)?.let { match ->
                        whatsappJid = match.value
                        if (phoneNumber.isEmpty()) {
                            phoneNumber = "+${match.groupValues[1]}"
                        }
                    }
                }
                if (phoneNumber.isEmpty() && hint.startsWith("tel:", ignoreCase = true)) {
                    val cleanTel = cleanPhoneCandidate(hint.removePrefix("tel:").removePrefix("TEL:"))
                    if (cleanTel.isNotEmpty()) phoneNumber = cleanTel
                }
            }
            if (phoneNumber.isEmpty()) {
                val fromTitleOrPersons = (listOf(rawTitle, subText) + personCandidates)
                    .firstNotNullOfOrNull { cleanPhoneCandidate(it).takeIf { p -> p.isNotEmpty() } }
                if (!fromTitleOrPersons.isNullOrEmpty()) {
                    phoneNumber = fromTitleOrPersons
                }
            }
        } else if (pkg.startsWith("org.telegram") || pkg.contains("challegram")) {
            for (hint in allHints) {
                if (telegramUsername.isEmpty()) {
                    TELEGRAM_USERNAME_REGEX.find(hint)?.let { match ->
                        telegramUsername = "@${match.groupValues[1]}"
                    }
                }
                if (telegramUserId.isEmpty()) {
                    TELEGRAM_USER_ID_URI_REGEX.find(hint)?.let { match ->
                        telegramUserId = match.groupValues[1]
                    }
                }
                if (telegramChatId.isEmpty()) {
                    TELEGRAM_CHAT_ID_URI_REGEX.find(hint)?.let { match ->
                        telegramChatId = match.groupValues[1]
                    }
                }
                if (phoneNumber.isEmpty() && hint.startsWith("tel:", ignoreCase = true)) {
                    val cleanTel = cleanPhoneCandidate(hint.removePrefix("tel:").removePrefix("TEL:"))
                    if (cleanTel.isNotEmpty()) phoneNumber = cleanTel
                }
            }
            // Telegram Android often sets shortcutId or tag to numeric dialog/user ID
            if (telegramUserId.isEmpty() && telegramChatId.isEmpty()) {
                val numericCandidate = listOf(shortcutId, sbnTag)
                    .map { it.trim() }
                    .firstOrNull { PURE_DIGITS_ID_REGEX.matches(it) }
                if (numericCandidate != null) {
                    if (numericCandidate.startsWith("-")) {
                        telegramChatId = numericCandidate
                    } else {
                        telegramUserId = numericCandidate
                        telegramChatId = numericCandidate
                    }
                }
            }
            if (phoneNumber.isEmpty()) {
                val fromTitleOrSub = listOf(rawTitle, subText)
                    .firstNotNullOfOrNull { cleanPhoneCandidate(it).takeIf { p -> p.isNotEmpty() } }
                if (!fromTitleOrSub.isNullOrEmpty()) {
                    phoneNumber = fromTitleOrSub
                }
            }
        }

        return ExtractedChannelMetadata(
            phoneNumber = phoneNumber,
            whatsappJid = whatsappJid,
            telegramUserId = telegramUserId,
            telegramUsername = telegramUsername,
            telegramChatId = telegramChatId,
            subText = subText
        )
    }

    private fun collectPersonStrings(extras: Bundle): List<String> {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.P) return emptyList()
        val result = mutableListOf<String>()

        fun appendPerson(person: Person?) {
            if (person == null) return
            person.uri?.trim()?.takeIf { it.isNotEmpty() }?.let(result::add)
            person.key?.trim()?.takeIf { it.isNotEmpty() }?.let(result::add)
            person.name?.toString()?.trim()?.takeIf { it.isNotEmpty() }?.let(result::add)
        }

        val peopleList: ArrayList<Parcelable>? = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            extras.getParcelableArrayList(Notification.EXTRA_PEOPLE_LIST, Parcelable::class.java)
        } else {
            @Suppress("DEPRECATION")
            extras.getParcelableArrayList(Notification.EXTRA_PEOPLE_LIST)
        }
        peopleList?.forEach { item -> appendPerson(item as? Person) }

        val rawMessages: Array<Parcelable>? = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            extras.getParcelableArray(Notification.EXTRA_MESSAGES, Parcelable::class.java)
        } else {
            @Suppress("DEPRECATION")
            extras.getParcelableArray(Notification.EXTRA_MESSAGES)
        }
        rawMessages?.forEach { item ->
            val bundle = item as? Bundle ?: return@forEach
            val person = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                bundle.getParcelable("sender_person", Person::class.java)
            } else {
                @Suppress("DEPRECATION")
                bundle.getParcelable("sender_person") as? Person
            }
            appendPerson(person)
        }

        return result
    }

    internal fun cleanPhoneCandidate(raw: String): String {
        val cleaned = ExternalChatLauncher.toAsciiDigits(raw.replace(BIDI_REGEX, "").trim())
        val match = PHONE_CANDIDATE_REGEX.find(cleaned) ?: return ""
        val candidate = match.groupValues[1].trim()
        // Reject when the whole string contains a lot of non-phone words unless strictly phone-formatted
        val nonPhoneAlpha = cleaned.replace(candidate, "").any { it.isLetter() }
        if (nonPhoneAlpha && !cleaned.startsWith("tel:", ignoreCase = true)) return ""
        val digits = candidate.filter { it.isDigit() }
        return if (digits.length in 7..15) {
            if (candidate.startsWith("+")) "+$digits" else candidate
        } else {
            ""
        }
    }
}
