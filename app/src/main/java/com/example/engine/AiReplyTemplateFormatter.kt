package com.example.engine

import com.example.data.preferences.AiSettingsState

/**
 * Applies saved greeting and closing templates to AI and Smart Reply outputs
 * without duplicating existing openings/closings or altering verified URLs.
 */
object AiReplyTemplateFormatter {

    private val GENERIC_STORE_INTRO_REGEX = Regex(
        """^(?:أهلاً بك!\s*(?:\n|\s)*أنا مساعد المتجر[^\n]*\n*|أهلاً وسهلاً بك في متجر[^\n]*\n*|مرحباً بك في متجر[^\n]*\n*)"""
    )

    fun applyTemplates(
        replyText: String,
        settings: AiSettingsState?
    ): String {
        val raw = replyText.trim()
        if (raw.isEmpty() || settings == null || !settings.replyTemplatesEnabled) {
            return replyText
        }

        val greeting = settings.effectiveGreetingTemplate()
        val closing = settings.effectiveClosingTemplate()
        if (greeting.isEmpty() && closing.isEmpty()) {
            return replyText
        }

        var body = raw

        if (greeting.isNotEmpty()) {
            val stripped = body.replaceFirst(GENERIC_STORE_INTRO_REGEX, "").trim()
            if (stripped.isNotEmpty()) {
                body = stripped
            }
        }

        val normBody = ExternalReplyQualityGuard.normalizeArabic(body)
        val normGreeting = ExternalReplyQualityGuard.normalizeArabic(greeting)
        val normClosing = ExternalReplyQualityGuard.normalizeArabic(closing)

        val parts = mutableListOf<String>()

        if (greeting.isNotEmpty()) {
            val alreadyStartsWithGreeting = normGreeting.isNotEmpty() &&
                normBody.startsWith(normGreeting)
            if (!alreadyStartsWithGreeting) {
                parts += greeting
            }
        }

        parts += body

        if (closing.isNotEmpty()) {
            val tailWindow = body.lines()
                .filter { it.isNotBlank() }
                .takeLast(2)
                .joinToString(" ")
                .let { ExternalReplyQualityGuard.normalizeArabic(it) }
            val alreadyEndsWithClosing = normClosing.isNotEmpty() &&
                (normBody.endsWith(normClosing) || tailWindow.contains(normClosing))
            if (!alreadyEndsWithClosing) {
                parts += closing
            }
        }

        return parts.joinToString("\n\n").trim()
    }
}
