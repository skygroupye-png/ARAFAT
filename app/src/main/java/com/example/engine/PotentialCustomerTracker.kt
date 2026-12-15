package com.example.engine

import com.example.data.contacts.ContactsManager
import com.example.data.local.dao.PotentialCustomerDao
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.LeadStatus
import com.example.data.local.entity.PotentialCustomerEntity
import com.example.data.preferences.PurchaseIntentKeywordsStore
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Shared purchase-intent tracking service across WhatsApp and Telegram.
 * Responsible for:
 * - Decoupled classification using editable PurchaseIntentKeywordsStore rules
 * - Channel-isolated stable customer keys (WHATSAPP vs TELEGRAM never merged)
 * - Deduplication of identical message deliveries and updating existing leads
 * - Contact enrichment from device contacts when permission is granted
 */
@Singleton
class PotentialCustomerTracker @Inject constructor(
    private val dao: PotentialCustomerDao,
    private val keywordsStore: PurchaseIntentKeywordsStore,
    private val contactsManager: ContactsManager
) {
    private var clockMs: () -> Long = { System.currentTimeMillis() }
    private val mutex = Mutex()

    internal constructor(
        dao: PotentialCustomerDao,
        keywordsStore: PurchaseIntentKeywordsStore,
        contactsManager: ContactsManager,
        clockMs: () -> Long
    ) : this(dao, keywordsStore, contactsManager) {
        this.clockMs = clockMs
    }

    suspend fun trackIfPotentialCustomer(
        payload: NotificationPayload,
        msgKey: String = "",
        timestampMs: Long = payload.messageTimestampMs.takeIf { it > 0L } ?: clockMs()
    ): PotentialCustomerEntity? {
        val channel = LeadChannel.fromPackageName(payload.packageName) ?: return null
        if (payload.isGroup) return null
        if (payload.messageText.isBlank()) return null

        val rules = keywordsStore.getCurrentKeywords()
        val classification = PurchaseIntentClassifier.classify(
            message = payload.messageText,
            keywordRules = rules
        )
        if (!classification.isPotentialCustomer) {
            return null
        }

        val cleanSender = payload.senderName.trim().ifEmpty { payload.rawTitle.trim() }
        val candidatePhone = payload.phone.trim()
            .ifEmpty {
                payload.whatsappJid.substringBefore("@").takeIf { it.isNotBlank() }?.let { "+$it" }.orEmpty()
            }
            .ifEmpty {
                cleanSender.takeIf { looksPhoneLike(it) }.orEmpty()
            }

        val resolvedContact = runCatching {
            contactsManager.resolveContactForLead(
                senderName = cleanSender,
                rawPhone = candidatePhone
            )
        }.getOrNull()

        val effectivePhone = candidatePhone.ifEmpty {
            resolvedContact?.phoneNumber?.trim().orEmpty()
        }
        val effectiveContactName = resolvedContact?.displayName?.trim().orEmpty()

        val normalizedText = PurchaseIntentClassifier.normalizeArabic(payload.messageText)
        val effectiveMsgKey = msgKey.trim().ifEmpty {
            IdempotencyGuard.deriveMsgKey(
                packageName = payload.packageName,
                sbnKey = payload.sbnKey.ifBlank { "${payload.packageName}|$cleanSender" },
                text = payload.messageText,
                messageTimestampMs = timestampMs
            )
        }
        val convKey = ConversationKey.build(
            packageName = payload.packageName,
            senderName = cleanSender,
            phone = effectivePhone,
            groupName = payload.groupName,
            isGroup = payload.isGroup
        )

        val leadKey = deriveLeadKey(
            channel = channel,
            phoneNumber = effectivePhone,
            whatsappJid = payload.whatsappJid,
            telegramUsername = payload.telegramUsername,
            telegramUserId = payload.telegramUserId,
            telegramChatId = payload.telegramChatId,
            senderName = cleanSender
        )

        return mutex.withLock {
            val existing = dao.getByLeadKey(leadKey)
            if (existing != null) {
                val isDuplicateDelivery = (effectiveMsgKey.isNotEmpty() && existing.lastMsgKey == effectiveMsgKey) ||
                    (existing.lastNormalizedMessage == normalizedText &&
                        (timestampMs - existing.lastMessageTimestamp) in 0L..DUPLICATE_MESSAGE_WINDOW_MS)
                if (isDuplicateDelivery) {
                    return@withLock existing
                }

                val updated = existing.copy(
                    packageName = payload.packageName.ifBlank { existing.packageName },
                    contactName = effectiveContactName.ifEmpty { existing.contactName },
                    rawSenderName = cleanSender.ifEmpty { existing.rawSenderName },
                    phoneNumber = effectivePhone.ifEmpty { existing.phoneNumber },
                    telegramUserId = payload.telegramUserId.trim().ifEmpty { existing.telegramUserId },
                    telegramUsername = payload.telegramUsername.trim().ifEmpty { existing.telegramUsername },
                    telegramChatId = payload.telegramChatId.trim().ifEmpty { existing.telegramChatId },
                    whatsappJid = payload.whatsappJid.trim().ifEmpty { existing.whatsappJid },
                    conversationKey = convKey.ifEmpty { existing.conversationKey },
                    lastIntentMessage = payload.messageText.trim(),
                    lastMessageTimestamp = maxOf(existing.lastMessageTimestamp, timestampMs),
                    lastMsgKey = effectiveMsgKey,
                    lastNormalizedMessage = normalizedText,
                    matchedKeywordsJson = PotentialCustomerEntity.encodeKeywords(classification.matchedKeywords),
                    classificationReason = classification.reason,
                    intentCategory = classification.category.name,
                    messageCount = existing.messageCount + 1,
                    updatedAt = clockMs()
                )
                dao.upsert(updated)
                updated
            } else {
                val now = clockMs()
                val created = PotentialCustomerEntity(
                    leadKey = leadKey,
                    channel = channel.name,
                    packageName = payload.packageName,
                    contactName = effectiveContactName,
                    rawSenderName = cleanSender,
                    phoneNumber = effectivePhone,
                    telegramUserId = payload.telegramUserId.trim(),
                    telegramUsername = payload.telegramUsername.trim(),
                    telegramChatId = payload.telegramChatId.trim(),
                    whatsappJid = payload.whatsappJid.trim(),
                    conversationKey = convKey,
                    lastIntentMessage = payload.messageText.trim(),
                    lastMessageTimestamp = timestampMs,
                    lastMsgKey = effectiveMsgKey,
                    lastNormalizedMessage = normalizedText,
                    matchedKeywordsJson = PotentialCustomerEntity.encodeKeywords(classification.matchedKeywords),
                    classificationReason = classification.reason,
                    intentCategory = classification.category.name,
                    status = LeadStatus.NEW.name,
                    messageCount = 1,
                    createdAt = now,
                    updatedAt = now
                )
                dao.upsert(created)
                created
            }
        }
    }

    companion object {
        const val DUPLICATE_MESSAGE_WINDOW_MS = 60_000L

        fun deriveLeadKey(
            channel: LeadChannel,
            phoneNumber: String = "",
            whatsappJid: String = "",
            telegramUsername: String = "",
            telegramUserId: String = "",
            telegramChatId: String = "",
            senderName: String = ""
        ): String {
            return when (channel) {
                LeadChannel.WHATSAPP -> {
                    val intlDigits = ExternalChatLauncher.normalizeWhatsAppInternationalDigits(phoneNumber)
                    val jidDigits = whatsappJid.substringBefore("@").filter { it.isDigit() }
                    val rawDigits = ExternalChatLauncher.toAsciiDigits(phoneNumber).filter { it.isDigit() }
                    val idPart = when {
                        !intlDigits.isNullOrEmpty() -> "phone:$intlDigits"
                        jidDigits.length >= 7 -> "phone:$jidDigits"
                        rawDigits.length >= 7 -> "phone:$rawDigits"
                        else -> "name:${PurchaseIntentClassifier.normalizeArabic(senderName).ifBlank { "unknown" }}"
                    }
                    "WHATSAPP:$idPart"
                }
                LeadChannel.TELEGRAM -> {
                    val cleanUsername = telegramUsername.trim().removePrefix("@").lowercase()
                    val cleanUserId = telegramUserId.trim()
                    val cleanChatId = telegramChatId.trim()
                    val phoneDigits = ExternalChatLauncher.normalizeWhatsAppInternationalDigits(phoneNumber)
                        ?: ExternalChatLauncher.toAsciiDigits(phoneNumber).filter { it.isDigit() }.takeIf { it.length >= 7 }
                    val idPart = when {
                        cleanUsername.isNotEmpty() -> "user:$cleanUsername"
                        cleanUserId.isNotEmpty() -> "uid:$cleanUserId"
                        cleanChatId.isNotEmpty() -> "cid:$cleanChatId"
                        !phoneDigits.isNullOrEmpty() -> "phone:$phoneDigits"
                        else -> "name:${PurchaseIntentClassifier.normalizeArabic(senderName).ifBlank { "unknown" }}"
                    }
                    "TELEGRAM:$idPart"
                }
            }
        }

        private fun looksPhoneLike(raw: String): Boolean {
            val ascii = ExternalChatLauncher.toAsciiDigits(raw.trim())
            val digits = ascii.count { it.isDigit() }
            return digits >= 7 && ascii.all { it.isDigit() || it in setOf('+', ' ', '-', '(', ')') }
        }
    }
}
