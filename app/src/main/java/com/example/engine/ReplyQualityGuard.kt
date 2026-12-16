package com.example.engine

import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import java.net.URI

/**
 * Phase 2 Reply Quality & Grounding Guard:
 * 1. Normalizes LLM Markdown / HTML artifacts into clean WhatsApp-native formatting.
 * 2. Prevents hallucinated / ungrounded URLs when verified WordPress / Webhook data is present.
 * 3. Repairs intent-mismatched or incomplete replies deterministically from verified WordPress facts/catalog data.
 */
object ReplyQualityGuard {

    private val MARKDOWN_LINK_REGEX = Regex("""\[([^\]]{1,120})]\((https?://[^\s)]+)\)""")
    private val MARKDOWN_BOLD_REGEX = Regex("""(?<!\*)\*\*([^*\n]{1,200})\*\*(?!\*)""")
    private val MARKDOWN_HEADER_REGEX = Regex("""(?m)^\s*#{1,6}\s+(.+)$""")
    private val URL_TOKEN_REGEX = Regex("""https?://[^\s)\]>]+""")
    private val HTML_TAG_REGEX = Regex("""</?(?:p|div|span|strong|b|em|i|ul|ol|li|h[1-6]|br)\b[^>]*>""", RegexOption.IGNORE_CASE)

    private val CODE_FENCE_LINE_REGEX = Regex("""(?im)^\s*```[a-z0-9_-]*\s*$""")

    fun formatForWhatsApp(rawReply: String): String {
        if (rawReply.isBlank()) return ""
        var text = rawReply.trim()

        // Strip leaked markdown code fences (e.g., ```json ... ```)
        text = CODE_FENCE_LINE_REGEX.replace(text, "")
            .replace("```json", "", ignoreCase = true)
            .replace("```", "")

        // Strip common leftover HTML tags cleanly
        text = text
            .replace(Regex("""<br\s*/?>""", RegexOption.IGNORE_CASE), "\n")
            .replace(Regex("""</p\s*>""", RegexOption.IGNORE_CASE), "\n")
            .replace(HTML_TAG_REGEX, "")
            .replace("&nbsp;", " ")
            .replace("&amp;", "&")
            .replace("&quot;", "\"")

        // Flatten Markdown links [label](url) -> label: url (or plain url if redundant)
        text = MARKDOWN_LINK_REGEX.replace(text) { m ->
            val label = m.groupValues[1].trim()
            val url = m.groupValues[2].trim()
            if (label.isEmpty() || label.equals(url, ignoreCase = true) || label in GENERIC_LINK_LABELS) {
                url
            } else {
                "$label: $url"
            }
        }

        // Convert Markdown headings & bold syntax into WhatsApp-native *bold*
        text = MARKDOWN_HEADER_REGEX.replace(text) { m ->
            "*${m.groupValues[1].trim()}*"
        }
        text = MARKDOWN_BOLD_REGEX.replace(text) { m ->
            "*${m.groupValues[1].trim()}*"
        }

        return text
            .replace(Regex("""[ \t]+\n"""), "\n")
            .replace(Regex("""\n{3,}"""), "\n\n")
            .trim()
    }

    fun extractAllowedUrls(
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?,
        webhookDataSnippet: String = ""
    ): Set<String> {
        val urls = linkedSetOf<String>()
        fun collect(raw: String?) {
            if (raw.isNullOrBlank()) return
            URL_TOKEN_REGEX.findAll(raw).forEach { match ->
                val norm = normalizeUrlForComparison(match.value)
                if (norm.isNotEmpty()) urls.add(norm)
            }
        }

        verifiedKnowledge?.let { k ->
            collect(k.categoryUrl)
            collect(k.summary)
            collect(k.suggestedReply)
            k.facts.forEach(::collect)
            collect(k.activeContext?.categoryUrl)
        }
        parsedPayload?.let { p ->
            collect(p.categoryUrl)
            p.products.forEach { prod ->
                collect(prod.productUrl)
                collect(prod.imageUrl)
            }
        }
        collect(webhookDataSnippet)
        return urls
    }

    data class PolishResult(
        val text: String,
        val appliedRepairs: List<String> = emptyList()
    )

    internal fun collectUngroundedUrls(
        reply: String,
        allowedUrls: Set<String>,
        rejectAnyWhenEmpty: Boolean = false
    ): List<String> {
        if (reply.isBlank()) return emptyList()
        if (allowedUrls.isEmpty() && !rejectAnyWhenEmpty) return emptyList()
        return URL_TOKEN_REGEX.findAll(reply)
            .map { it.value }
            .filter { token -> normalizeUrlForComparison(token) !in allowedUrls }
            .distinct()
            .toList()
    }

    fun sanitizeUngroundedUrls(
        reply: String,
        allowedUrls: Set<String>,
        fallbackUrl: String? = null,
        rejectAnyWhenEmpty: Boolean = false
    ): String {
        if (reply.isBlank()) return reply
        if (allowedUrls.isEmpty() && !rejectAnyWhenEmpty) return reply
        val cleanFallback = fallbackUrl?.trim()?.takeIf { it.isNotEmpty() }
        var replacedWithFallback = false

        val sanitized = URL_TOKEN_REGEX.replace(reply) { match ->
            val rawToken = match.value
            val normalizedToken = normalizeUrlForComparison(rawToken)
            val trailingPunct = rawToken.takeLastWhile { it in TRAILING_PUNCTUATION }
            if (normalizedToken in allowedUrls) {
                rawToken
            } else if (!replacedWithFallback && cleanFallback != null && !reply.contains(cleanFallback)) {
                replacedWithFallback = true
                "$cleanFallback$trailingPunct"
            } else {
                ""
            }
        }

        return sanitized
            .replace(Regex("""[:：]\s*(?=\n|$)"""), "")
            .replace(Regex("""[ \t]{2,}"""), " ")
            .replace(Regex("""\n{3,}"""), "\n\n")
            .trim()
    }

    fun polishAndGroundReply(
        candidateReply: String,
        saIntent: String,
        verifiedStoreDataUsed: Boolean,
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?,
        webhookDataSnippet: String,
        anomalies: List<DiagnosticAnomaly>,
        containsEphemeralLink: Boolean,
        userMessage: String = ""
    ): String = polishAndGroundReplyDetailed(
        candidateReply = candidateReply,
        saIntent = saIntent,
        verifiedStoreDataUsed = verifiedStoreDataUsed,
        verifiedKnowledge = verifiedKnowledge,
        parsedPayload = parsedPayload,
        webhookDataSnippet = webhookDataSnippet,
        anomalies = anomalies,
        containsEphemeralLink = containsEphemeralLink,
        userMessage = userMessage
    ).text

    fun polishAndGroundReplyDetailed(
        candidateReply: String,
        saIntent: String,
        verifiedStoreDataUsed: Boolean,
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?,
        webhookDataSnippet: String,
        anomalies: List<DiagnosticAnomaly>,
        containsEphemeralLink: Boolean,
        userMessage: String = ""
    ): PolishResult {
        val repairs = mutableListOf<String>()
        val formatted = formatForWhatsApp(candidateReply)
        if (formatted != candidateReply.trim()) {
            repairs += "تحويل التنسيق إلى صيغة واتساب"
        }
        if (containsEphemeralLink) {
            return PolishResult(text = formatted, appliedRepairs = repairs)
        }

        var working = formatted
        val upperIntent = saIntent.trim().uppercase()
        val knowledgeIntent = verifiedKnowledge?.intent?.trim()?.uppercase().orEmpty()
        val isCategoryOrClarify = verifiedKnowledge?.clarificationNeeded == true ||
            upperIntent == "CATEGORY_BROWSE" ||
            upperIntent == "CATEGORY_LINK" ||
            knowledgeIntent == "CATEGORY_BROWSE" ||
            knowledgeIntent == "CATEGORY_LINK"

        if (verifiedStoreDataUsed && verifiedKnowledge != null && verifiedKnowledge.hasVerifiedData) {
            val allowedUrls = extractAllowedUrls(verifiedKnowledge, parsedPayload, webhookDataSnippet)
            val primaryVerifiedUrl = if (verifiedKnowledge.clarificationNeeded) {
                null
            } else {
                parsedPayload?.categoryUrl
                    ?: verifiedKnowledge.categoryUrl
                    ?: parsedPayload?.products?.firstOrNull()?.productUrl
            }

            if (collectUngroundedUrls(working, allowedUrls, rejectAnyWhenEmpty = isCategoryOrClarify).isNotEmpty()) {
                val afterUrlSanitize = sanitizeUngroundedUrls(
                    reply = working,
                    allowedUrls = allowedUrls,
                    fallbackUrl = primaryVerifiedUrl,
                    rejectAnyWhenEmpty = isCategoryOrClarify
                )
                if (afterUrlSanitize != working) {
                    repairs += "إزالة أو استبدال رابط غير موثق"
                    working = afterUrlSanitize
                }
            }

            val hasQuestionMismatch = DiagnosticAnomaly.REPLY_QUESTION_MISMATCH in anomalies
            if (hasQuestionMismatch || working.isBlank()) {
                val deterministicVerified = selectDeterministicVerifiedFallback(
                    verifiedKnowledge = verifiedKnowledge,
                    parsedPayload = parsedPayload
                )
                if (deterministicVerified.isNotBlank()) {
                    working = formatForWhatsApp(deterministicVerified)
                    repairs += "إصلاح عدم تطابق الرد من بيانات المتجر"
                }
            }

            if (verifiedKnowledge.productNotFound) {
                val lowerWorking = working.lowercase()
                val mentionsUnavailability = lowerWorking.contains("غير متوفر") ||
                    lowerWorking.contains("غير متاح") ||
                    lowerWorking.contains("لم يتوفر") ||
                    lowerWorking.contains("نفد") ||
                    lowerWorking.contains("نفذ")
                if (!mentionsUnavailability) {
                    val reqName = verifiedKnowledge.requestedProductName.ifBlank { "المنتج المطلوب" }
                    working = "عذراً، «$reqName» غير متوفر لدينا حالياً.\n\n$working".trim()
                    repairs += "توضيح عدم توفر المنتج المطلوب"
                }
            }

            // Ensure resolved category browse / category link / unfound-product category card responses never drop the verified WooCommerce category link.
            // Skip appending if the turn is asking a clarifying disambiguation question with no chosen category yet or if category is uncategorized.
            val catUrl = if (verifiedKnowledge.clarificationNeeded) {
                null
            } else {
                (verifiedKnowledge.categoryUrl?.trim()?.takeIf { it.isNotEmpty() }
                    ?: parsedPayload?.categoryUrl?.trim()?.takeIf { it.isNotEmpty() })
                    ?.takeUnless { ExternalReplyQualityGuard.isUncategorizedTextOrUrl(it) }
            }
            if ((upperIntent == "CATEGORY_BROWSE" || upperIntent == "CATEGORY_LINK" || verifiedKnowledge.productNotFound) &&
                catUrl != null &&
                !working.contains(catUrl)
            ) {
                val catLabel = if (verifiedKnowledge.productNotFound) "تصفح التصنيف البديل:" else "رابط التصنيف الموثوق:"
                working = "$working\n\n$catLabel\n$catUrl".trim()
                repairs += "إرفاق رابط التصنيف الموثوق"
            }

            if (upperIntent in setOf("PRODUCT_SEARCH", "PRODUCT_FILTER", "MORE_PRODUCTS") &&
                parsedPayload != null
            ) {
                val expectedProducts = parsedPayload.products
                    .filter { !it.productUrl.isNullOrBlank() }
                    .take(3)
                if (expectedProducts.size >= 2 || (verifiedKnowledge.productNotFound && expectedProducts.isNotEmpty())) {
                    val missingProducts = expectedProducts.filter { prod ->
                        val normProdUrl = normalizeUrlForComparison(prod.productUrl.orEmpty())
                        val presentUrls = URL_TOKEN_REGEX.findAll(working)
                            .map { normalizeUrlForComparison(it.value) }
                            .toSet()
                        normProdUrl.isNotEmpty() && normProdUrl !in presentUrls
                    }
                    if (missingProducts.isNotEmpty()) {
                        val addedLines = missingProducts.joinToString("\n\n") { prod ->
                            val pricePart = ProductMessage.formatPriceLine(prod.price, prod.currency)
                                ?.let { " — $it" }
                                .orEmpty()
                            "• ${prod.productName}$pricePart\n${prod.productUrl}"
                        }
                        working = "$working\n\n$addedLines".trim()
                        repairs += "استكمال روابط المنتجات المؤكدة"
                    }
                }
            }
        } else if (verifiedKnowledge != null && !verifiedKnowledge.hasVerifiedData && verifiedKnowledge.ok && isCategoryOrClarify) {
            // Non-existent category or unverified browse response must NEVER emit invented links
            if (collectUngroundedUrls(working, emptySet(), rejectAnyWhenEmpty = true).isNotEmpty()) {
                val stripped = sanitizeUngroundedUrls(working, emptySet(), fallbackUrl = null, rejectAnyWhenEmpty = true)
                if (stripped != working) {
                    repairs += "إزالة رابط غير موجود في المتجر"
                    working = stripped
                }
            }
        }

        val queryAnchor = listOf(userMessage, verifiedKnowledge?.requestedProductName.orEmpty())
            .filter { it.isNotBlank() }
            .joinToString(" ")
        val postGuarded = ExternalReplyQualityGuard.guardExternalPayload(
            userMessage = queryAnchor,
            activeProduct = verifiedKnowledge?.requestedProductName.orEmpty(),
            followUpKind = ExternalReplyQualityGuard.FollowUpKind.NONE,
            rawReplyText = working,
            parsedPayload = parsedPayload
        )
        if (postGuarded.repairReason.isNotBlank() && postGuarded.replyText != working) {
            working = postGuarded.replyText
            repairs += postGuarded.repairReason
        }

        return PolishResult(text = working, appliedRepairs = repairs.distinct())
    }

    internal fun selectDeterministicVerifiedFallback(
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?
    ): String {
        verifiedKnowledge.suggestedReply.trim().takeIf { it.isNotEmpty() }?.let { return it }
        parsedPayload?.replyText?.trim()?.takeIf { it.isNotEmpty() }?.let { return it }
        if (verifiedKnowledge.facts.isNotEmpty()) {
            return verifiedKnowledge.facts.joinToString("\n")
        }
        return verifiedKnowledge.summary.trim()
    }

    internal fun normalizeUrlForComparison(rawUrl: String): String {
        val trimmed = rawUrl.trim().trimEnd(*TRAILING_PUNCTUATION).trimEnd('/')
        return runCatching {
            val uri = URI(trimmed)
            val host = uri.host?.lowercase().orEmpty()
            val scheme = uri.scheme?.lowercase().orEmpty()
            if (scheme.isEmpty() || host.isEmpty()) trimmed.lowercase()
            else "$scheme://$host${uri.path.orEmpty().trimEnd('/')}${uri.rawQuery?.let { "?$it" }.orEmpty()}"
        }.getOrElse { trimmed.lowercase() }
    }

    private val TRAILING_PUNCTUATION = charArrayOf('.', ',', '،', ';', '؛', '!', '?', '؟', ')', ']', '>')
    private val GENERIC_LINK_LABELS = setOf("هنا", "رابط", "الرابط", "link", "here", "اضغط هنا")
}
