package com.example.engine

import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.PotentialCustomerEntity

sealed interface LaunchChatResult {
    data class Success(
        val intent: Intent,
        val targetUri: String,
        val targetPackage: String?
    ) : LaunchChatResult

    data class Error(val messageAr: String) : LaunchChatResult
}

object ExternalChatLauncher {

    const val WHATSAPP_PACKAGE = "com.whatsapp"
    const val WHATSAPP_BUSINESS_PACKAGE = "com.whatsapp.w4b"
    const val TELEGRAM_PACKAGE = "org.telegram.messenger"
    private val TELEGRAM_PACKAGES = listOf(
        "org.telegram.messenger",
        "org.telegram.messenger.web",
        "org.thunderdog.challegram"
    )
    private val BIDI_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069\uFEFF]")
    private val TELEGRAM_USERNAME_REGEX = Regex("^[A-Za-z0-9_]{3,64}$")
    private val NUMERIC_ID_REGEX = Regex("^-?\\d{4,20}$")

    fun openOriginalChat(context: Context, lead: PotentialCustomerEntity): LaunchChatResult {
        val result = buildLaunchIntent(context, lead)
        if (result is LaunchChatResult.Success) {
            return runCatching {
                context.startActivity(result.intent)
                result
            }.getOrElse {
                LaunchChatResult.Error("تعذر فتح المحادثة على هذا الجهاز: ${it.localizedMessage ?: "تطبيق المراسلة غير متاح"}")
            }
        }
        return result
    }

    fun buildLaunchIntent(context: Context, lead: PotentialCustomerEntity): LaunchChatResult {
        return when (lead.effectiveChannel()) {
            LeadChannel.WHATSAPP -> buildWhatsAppIntent(context, lead)
            LeadChannel.TELEGRAM -> buildTelegramIntent(context, lead)
        }
    }

    private fun buildWhatsAppIntent(
        context: Context,
        lead: PotentialCustomerEntity
    ): LaunchChatResult {
        val rawCandidate = lead.phoneNumber.ifBlank {
            lead.whatsappJid.substringBefore("@").takeIf { it.isNotBlank() }.orEmpty()
        }.ifBlank {
            lead.rawSenderName.takeIf { looksLikePhone(it) }.orEmpty()
        }

        val internationalDigits = normalizeWhatsAppInternationalDigits(rawCandidate)
            ?: return LaunchChatResult.Error(
                "تعذر فتح محادثة واتساب مباشرة: رقم الهاتف غير مكتمل أو يفتقد رمز الدولة الدولي"
            )

        val uriString = "https://api.whatsapp.com/send?phone=$internationalDigits"
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse(uriString)).apply {
            addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        }

        val preferredPackages = if (lead.packageName.equals(WHATSAPP_BUSINESS_PACKAGE, ignoreCase = true)) {
            listOf(WHATSAPP_BUSINESS_PACKAGE, WHATSAPP_PACKAGE)
        } else {
            listOf(WHATSAPP_PACKAGE, WHATSAPP_BUSINESS_PACKAGE)
        }

        val pm = context.packageManager
        val installedPackage = preferredPackages.firstOrNull { isPackageInstalled(pm, it) }
            ?: return LaunchChatResult.Error(
                "تعذر فتح المحادثة: تطبيق واتساب أو واتساب للأعمال غير مثبت على الجهاز"
            )

        intent.setPackage(installedPackage)
        if (intent.resolveActivity(pm) == null) {
            // Fallback check between standard WhatsApp and WhatsApp Business if only one handles the URI
            val alternate = preferredPackages.firstOrNull { pkg ->
                pkg != installedPackage &&
                    isPackageInstalled(pm, pkg) &&
                    Intent(Intent.ACTION_VIEW, Uri.parse(uriString)).setPackage(pkg).resolveActivity(pm) != null
            } ?: return LaunchChatResult.Error(
                "تعذر الوصول إلى محادثة واتساب مباشرة عبر التطبيق المثبت"
            )
            intent.setPackage(alternate)
            return LaunchChatResult.Success(intent, uriString, alternate)
        }

        return LaunchChatResult.Success(intent, uriString, installedPackage)
    }

    private fun buildTelegramIntent(
        context: Context,
        lead: PotentialCustomerEntity
    ): LaunchChatResult {
        val pm = context.packageManager
        val installedTelegram = TELEGRAM_PACKAGES.firstOrNull { isPackageInstalled(pm, it) }
            ?: return LaunchChatResult.Error(
                "تعذر فتح المحادثة: تطبيق تيليجرام غير مثبت على الجهاز"
            )

        val cleanUsername = lead.telegramUsername.trim().removePrefix("@")
        val cleanUserId = lead.telegramUserId.trim()
        val cleanChatId = lead.telegramChatId.trim()

        val uriCandidates = buildList {
            if (cleanUsername.isNotEmpty() && TELEGRAM_USERNAME_REGEX.matches(cleanUsername)) {
                add("tg://resolve?domain=$cleanUsername")
            }
            if (cleanUserId.isNotEmpty() && NUMERIC_ID_REGEX.matches(cleanUserId)) {
                add("tg://openmessage?user_id=$cleanUserId")
            }
            if (cleanChatId.isNotEmpty() && NUMERIC_ID_REGEX.matches(cleanChatId)) {
                add("tg://openmessage?chat_id=$cleanChatId")
            }
        }

        if (uriCandidates.isEmpty()) {
            return LaunchChatResult.Error(
                "لا يتوفر معرّف محادثة أو اسم مستخدم كافٍ لفتح محادثة تيليجرام مباشرة بأمان"
            )
        }

        for (uriString in uriCandidates) {
            val intent = Intent(Intent.ACTION_VIEW, Uri.parse(uriString)).apply {
                setPackage(installedTelegram)
                addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            }
            if (intent.resolveActivity(pm) != null) {
                return LaunchChatResult.Success(intent, uriString, installedTelegram)
            }
        }

        return LaunchChatResult.Error(
            "تعذر فتح محادثة تيليجرام مباشرة بهذا المعرّف؛ يرجى التحقق من التطبيق أو فتح المحادثة من تيليجرام"
        )
    }

    fun normalizeWhatsAppInternationalDigits(rawPhone: String): String? {
        val ascii = toAsciiDigits(rawPhone.replace(BIDI_REGEX, "").trim())
        if (ascii.isEmpty()) return null

        val hasPlus = ascii.startsWith("+")
        val digitsOnly = ascii.filter { it.isDigit() }
        if (digitsOnly.isEmpty()) return null

        val normalizedDigits = when {
            hasPlus -> digitsOnly
            digitsOnly.startsWith("00") && digitsOnly.length > 4 -> digitsOnly.drop(2)
            digitsOnly.startsWith("0") -> return null // Local-only number without country code; avoid wrong chat
            else -> digitsOnly
        }

        return if (normalizedDigits.length in 7..15 && !normalizedDigits.startsWith("0")) {
            normalizedDigits
        } else {
            null
        }
    }

    fun toAsciiDigits(input: String): String {
        val sb = StringBuilder(input.length)
        for (ch in input) {
            sb.append(
                when (ch) {
                    in '٠'..'٩' -> ('0' + (ch - '٠'))
                    in '۰'..'۹' -> ('0' + (ch - '۰'))
                    else -> ch
                }
            )
        }
        return sb.toString()
    }

    private fun looksLikePhone(raw: String): Boolean {
        val ascii = toAsciiDigits(raw.replace(BIDI_REGEX, "").trim())
        val digits = ascii.count { it.isDigit() }
        return digits >= 7 && ascii.all { it.isDigit() || it in setOf('+', ' ', '-', '(', ')') }
    }

    private fun isPackageInstalled(pm: PackageManager, packageName: String): Boolean {
        return runCatching {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                pm.getPackageInfo(packageName, PackageManager.PackageInfoFlags.of(0))
            } else {
                @Suppress("DEPRECATION")
                pm.getPackageInfo(packageName, 0)
            }
            true
        }.getOrDefault(false)
    }
}
