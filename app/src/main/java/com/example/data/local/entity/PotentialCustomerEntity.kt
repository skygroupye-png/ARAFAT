package com.example.data.local.entity

import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json

enum class LeadChannel(val labelAr: String, val labelEn: String) {
    WHATSAPP("واتساب", "WhatsApp"),
    TELEGRAM("تيليجرام", "Telegram");

    companion object {
        fun fromPackageName(packageName: String): LeadChannel? = when (packageName.trim().lowercase()) {
            "com.whatsapp", "com.whatsapp.w4b" -> WHATSAPP
            "org.telegram.messenger", "org.telegram.messenger.web", "org.thunderdog.challegram" -> TELEGRAM
            else -> null
        }

        fun fromStored(value: String): LeadChannel = when (value.trim().uppercase()) {
            TELEGRAM.name -> TELEGRAM
            else -> WHATSAPP
        }
    }
}

enum class LeadStatus(val labelAr: String) {
    NEW("جديد"),
    INTERESTED("مهتم"),
    FOLLOWED_UP("تمت المتابعة"),
    NOT_INTERESTED("غير مهتم");

    companion object {
        fun fromStored(value: String): LeadStatus = entries.firstOrNull {
            it.name.equals(value.trim(), ignoreCase = true)
        } ?: NEW
    }
}

@Entity(
    tableName = "potential_customers",
    indices = [
        Index(value = ["channel"]),
        Index(value = ["lastMessageTimestamp"]),
        Index(value = ["status"])
    ]
)
data class PotentialCustomerEntity(
    @PrimaryKey
    val leadKey: String,
    val channel: String,
    val packageName: String,
    val contactName: String = "",
    val rawSenderName: String = "",
    val phoneNumber: String = "",
    val telegramUserId: String = "",
    val telegramUsername: String = "",
    val telegramChatId: String = "",
    val whatsappJid: String = "",
    val conversationKey: String = "",
    val lastIntentMessage: String,
    val lastMessageTimestamp: Long,
    val lastMsgKey: String = "",
    val lastNormalizedMessage: String = "",
    val matchedKeywordsJson: String = "[]",
    val classificationReason: String = "",
    val intentCategory: String = "",
    val status: String = LeadStatus.NEW.name,
    val messageCount: Int = 1,
    val createdAt: Long,
    val updatedAt: Long
) {
    fun effectiveChannel(): LeadChannel = LeadChannel.fromStored(channel)

    fun effectiveStatus(): LeadStatus = LeadStatus.fromStored(status)

    fun matchedKeywordsList(): List<String> = decodeKeywords(matchedKeywordsJson)

    fun displayName(): String = contactName.trim()
        .ifEmpty { rawSenderName.trim() }
        .ifEmpty { primaryIdentifierDisplay() }

    fun primaryIdentifierDisplay(): String = when (effectiveChannel()) {
        LeadChannel.WHATSAPP -> {
            phoneNumber.trim()
                .ifEmpty {
                    whatsappJid.substringBefore("@").takeIf { it.isNotBlank() }?.let { "+$it" }.orEmpty()
                }
                .ifEmpty { rawSenderName.trim() }
                .ifEmpty { "غير متوفر" }
        }
        LeadChannel.TELEGRAM -> {
            telegramUsername.trim().takeIf { it.isNotBlank() }?.let { "@${it.removePrefix("@")}" }
                ?: telegramChatId.trim().takeIf { it.isNotBlank() }?.let { "Chat ID: $it" }
                ?: telegramUserId.trim().takeIf { it.isNotBlank() }?.let { "User ID: $it" }
                ?: phoneNumber.trim().takeIf { it.isNotBlank() }
                ?: rawSenderName.trim().ifEmpty { "غير متوفر" }
        }
    }

    companion object {
        private val json = Json {
            ignoreUnknownKeys = true
            encodeDefaults = true
        }

        fun encodeKeywords(keywords: List<String>): String =
            json.encodeToString(keywords.map { it.trim() }.filter { it.isNotEmpty() }.distinct())

        fun decodeKeywords(raw: String): List<String> {
            if (raw.isBlank()) return emptyList()
            return runCatching { json.decodeFromString<List<String>>(raw) }.getOrDefault(emptyList())
        }
    }
}
