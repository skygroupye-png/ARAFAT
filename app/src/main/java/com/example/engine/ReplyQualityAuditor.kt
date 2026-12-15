package com.example.engine

import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser

enum class ReplyQualityGrade(val labelAr: String) {
    EXCELLENT("ممتاز"),
    GOOD("جيد"),
    NEEDS_REVIEW("يحتاج مراجعة"),
    POOR("ضعيف")
}

data class ReplyQualityReport(
    val score: Int,
    val grade: ReplyQualityGrade,
    val passedChecks: List<String> = emptyList(),
    val warnings: List<String> = emptyList(),
    val autoRepairsApplied: List<String> = emptyList()
)

/**
 * Phase 3 Reply Quality Auditor:
 * Scores generated replies deterministically across 5 dimensions:
 * completeness, WhatsApp-native formatting, store data grounding,
 * non-repetition, and question-intent alignment.
 */
object ReplyQualityAuditor {

    private val LEFTOVER_MARKDOWN_LINK = Regex("""\[[^\]]{1,120}]\(https?://[^\s)]+\)""")
    private val LEFTOVER_MARKDOWN_BOLD = Regex("""\*\*[^*\n]{1,200}\*\*""")
    private val LEFTOVER_MARKDOWN_HEADING = Regex("""(?m)^\s*#{1,6}\s+.+$""")
    private val LEFTOVER_HTML_TAG = Regex("""</?(?:p|div|span|strong|b|em|i|ul|ol|li|h[1-6]|br)\b[^>]*>""", RegexOption.IGNORE_CASE)
    private val SPECULATIVE_PRICE_OR_STOCK = Regex("""(?i)(?:\b\d{2,5}\b|ريال|ر\.س|دولار|سعره|متوفر|بالمخزون)""")

    fun audit(
        replyText: String,
        saIntent: String = "",
        verifiedStoreDataUsed: Boolean = false,
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse? = null,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload? = null,
        webhookDataSnippet: String = "",
        recentAssistantReplies: List<String> = emptyList(),
        anomalies: List<DiagnosticAnomaly> = emptyList(),
        autoRepairsApplied: List<String> = emptyList(),
        containsEphemeralLink: Boolean = false,
        expectedVerifiedDataMissing: Boolean = false,
        hasMediaAttachment: Boolean = false
    ): ReplyQualityReport {
        val clean = replyText.trim()
        val passed = mutableListOf<String>()
        val warnings = mutableListOf<String>()
        var score = 100

        // 1. Completeness & Length
        if (clean.isEmpty() && !hasMediaAttachment) {
            return ReplyQualityReport(
                score = 0,
                grade = ReplyQualityGrade.POOR,
                passedChecks = emptyList(),
                warnings = listOf("الرد فارغ"),
                autoRepairsApplied = autoRepairsApplied
            )
        }
        if (clean.length < 8 && !hasMediaAttachment) {
            score -= 15
            warnings += "الرد قصير جداً وقد لا يكون كافياً للعميل"
        } else {
            passed += "طول الرد مناسب"
        }

        // 2. WhatsApp-native formatting readiness
        val hasFormattingArtifacts = LEFTOVER_MARKDOWN_LINK.containsMatchIn(clean) ||
            LEFTOVER_MARKDOWN_BOLD.containsMatchIn(clean) ||
            LEFTOVER_MARKDOWN_HEADING.containsMatchIn(clean) ||
            LEFTOVER_HTML_TAG.containsMatchIn(clean)
        if (hasFormattingArtifacts) {
            score -= 15
            warnings += "يحتوي على بقايا تنسيق Markdown أو HTML"
        } else {
            passed += "تنسيق متوافق مع واتساب"
        }

        // 3. Verified WordPress / Webhook grounding
        val upperIntent = saIntent.trim().uppercase()
        val knowledgeIntent = verifiedKnowledge?.intent?.trim()?.uppercase().orEmpty()
        val isCategoryOrClarify = verifiedKnowledge?.clarificationNeeded == true ||
            upperIntent == "CATEGORY_BROWSE" ||
            upperIntent == "CATEGORY_LINK" ||
            knowledgeIntent == "CATEGORY_BROWSE" ||
            knowledgeIntent == "CATEGORY_LINK"

        if (verifiedStoreDataUsed && verifiedKnowledge != null && verifiedKnowledge.hasVerifiedData && !containsEphemeralLink) {
            val allowedUrls = ReplyQualityGuard.extractAllowedUrls(verifiedKnowledge, parsedPayload, webhookDataSnippet)
            val ungrounded = ReplyQualityGuard.collectUngroundedUrls(
                reply = clean,
                allowedUrls = allowedUrls,
                rejectAnyWhenEmpty = isCategoryOrClarify
            )
            if (ungrounded.isNotEmpty()) {
                score -= 30
                warnings += "يحتوي على رابط غير موجود في بيانات المتجر الموثقة"
            } else {
                passed += "الروابط متطابقة مع بيانات المتجر الموثقة"
            }

            val expectedCatUrl = if (verifiedKnowledge.clarificationNeeded) {
                null
            } else {
                verifiedKnowledge.categoryUrl?.trim()?.takeIf { it.isNotEmpty() }
                    ?: parsedPayload?.categoryUrl?.trim()?.takeIf { it.isNotEmpty() }
            }
            if ((upperIntent == "CATEGORY_BROWSE" || upperIntent == "CATEGORY_LINK" || verifiedKnowledge.productNotFound) &&
                expectedCatUrl != null &&
                !clean.contains(expectedCatUrl)
            ) {
                score -= 15
                warnings += "رابط التصنيف الموثوق مفقود من الرد"
            }
        } else if (expectedVerifiedDataMissing) {
            if (isCategoryOrClarify && ReplyQualityGuard.collectUngroundedUrls(clean, emptySet(), rejectAnyWhenEmpty = true).isNotEmpty()) {
                score -= 30
                warnings += "يحتوي على رابط تصنيف مخترع غير موجود في المتجر"
            } else if (SPECULATIVE_PRICE_OR_STOCK.containsMatchIn(clean)) {
                score -= 25
                warnings += "ادعاء سعر أو توفر دون بيانات متجر موثقة"
            }
        }

        // 4. Anti-duplication / loop check against recent assistant replies
        val cleanPrevious = recentAssistantReplies.map { it.trim() }.filter { it.isNotBlank() }
        val normalizedCurrent = normalizeForSimilarity(clean)
        val hasExactOrNearRepeat = normalizedCurrent.length > 14 && cleanPrevious.any { prev ->
            val normPrev = normalizeForSimilarity(prev)
            normPrev == normalizedCurrent || tokenJaccard(normPrev, normalizedCurrent) >= 0.85
        }
        if (DiagnosticAnomaly.REPLY_LOOP_DETECTED in anomalies || hasExactOrNearRepeat) {
            score -= 30
            warnings += "تكرار شبه مطابق لرد سابق في نفس المحادثة"
        } else if (cleanPrevious.isNotEmpty()) {
            passed += "غير مكرر مقارنة بالردود السابقة"
        }

        // 5. Intent & question alignment
        val unrepairedMismatch = DiagnosticAnomaly.REPLY_QUESTION_MISMATCH in anomalies &&
            autoRepairsApplied.none { it.contains("تطابق") }
        if (unrepairedMismatch) {
            score -= 25
            warnings += "عدم تطابق موضوع الرد مع سؤال العميل"
        } else {
            passed += "متوافق مع نية وسؤال العميل"
        }

        val boundedScore = score.coerceIn(0, 100)
        val grade = when {
            boundedScore >= 85 -> ReplyQualityGrade.EXCELLENT
            boundedScore >= 65 -> ReplyQualityGrade.GOOD
            boundedScore >= 40 -> ReplyQualityGrade.NEEDS_REVIEW
            else -> ReplyQualityGrade.POOR
        }

        return ReplyQualityReport(
            score = boundedScore,
            grade = grade,
            passedChecks = passed.distinct(),
            warnings = warnings.distinct(),
            autoRepairsApplied = autoRepairsApplied.distinct()
        )
    }

    private fun normalizeForSimilarity(text: String): String {
        return text
            .lowercase()
            .replace(Regex("""[^\p{L}\p{N}\s]"""), " ")
            .replace(Regex("""\s+"""), " ")
            .trim()
    }

    private fun tokenJaccard(a: String, b: String): Double {
        val tokensA = a.split(' ').filter { it.length > 1 }.toSet()
        val tokensB = b.split(' ').filter { it.length > 1 }.toSet()
        if (tokensA.isEmpty() || tokensB.isEmpty()) return 0.0
        val intersection = tokensA.intersect(tokensB).size.toDouble()
        val union = tokensA.union(tokensB).size.toDouble()
        return if (union == 0.0) 0.0 else intersection / union
    }
}
