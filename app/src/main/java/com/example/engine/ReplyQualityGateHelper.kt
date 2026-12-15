package com.example.engine

import com.example.data.preferences.AiSettingsState
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser

/**
 * Phase 4 Live Quality Gate Helper:
 * Evaluates a candidate reply's ReplyQualityReport against aiSettings.qualityGateMinScore.
 * When below threshold, attempts at most ONE bounded recovery:
 * 1) Deterministic repair from verified WordPress store data (zero extra API cost), or
 * 2) A single bounded AI refinement turn instructing the model to fix warnings cleanly.
 * Adopts the candidate ONLY when its quality score strictly improves.
 */
object ReplyQualityGateHelper {

    data class GateOutcome(
        val replyText: String?,
        val qualityReport: ReplyQualityReport?,
        val retried: Boolean = false,
        val improved: Boolean = false
    )

    suspend fun evaluateAndRefineIfNeeded(
        initialReplyText: String?,
        initialReport: ReplyQualityReport?,
        aiSettings: AiSettingsState,
        userMessage: String,
        saIntent: String,
        verifiedStoreDataUsed: Boolean,
        verifiedKnowledge: SmartAdvisorClient.SaKnowledgeResponse?,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?,
        webhookDataSnippet: String,
        verifiedDataSnippet: String,
        recentTurns: List<AIReplyEngine.ChatTurn>,
        initialAnomalies: List<DiagnosticAnomaly>,
        containsEphemeralLink: Boolean,
        expectedVerifiedDataMissing: Boolean,
        hasMediaAttachment: Boolean,
        secretVault: SecretVault,
        traceId: String,
        aiRefiner: suspend (systemInstruction: String) -> AIReplyEngine.CollaborationAiOutcome?
    ): GateOutcome {
        if (initialReplyText.isNullOrBlank() ||
            initialReport == null ||
            !aiSettings.qualityGateEnabled ||
            containsEphemeralLink
        ) {
            return GateOutcome(
                replyText = initialReplyText,
                qualityReport = initialReport,
                retried = false,
                improved = false
            )
        }

        val threshold = aiSettings.qualityGateMinScore.coerceIn(
            AiSettingsState.MIN_QUALITY_GATE_SCORE,
            AiSettingsState.MAX_QUALITY_GATE_SCORE
        )
        if (initialReport.score >= threshold) {
            return GateOutcome(
                replyText = initialReplyText,
                qualityReport = initialReport,
                retried = false,
                improved = false
            )
        }

        val previousAssistantReplies = recentTurns
            .filter { it.role.equals("assistant", ignoreCase = true) }
            .map { it.text.trim() }
            .filter { it.isNotBlank() }

        var bestText = initialReplyText
        var bestReport = initialReport
        var improved = false

        // Step 1: Deterministic verified WordPress fallback first (fast, free, 100% grounded)
        if (verifiedStoreDataUsed && verifiedKnowledge != null && verifiedKnowledge.hasVerifiedData) {
            val deterministic = ReplyQualityGuard.selectDeterministicVerifiedFallback(
                verifiedKnowledge = verifiedKnowledge,
                parsedPayload = parsedPayload
            )
            if (deterministic.isNotBlank()) {
                val polished = ReplyQualityGuard.polishAndGroundReplyDetailed(
                    candidateReply = deterministic,
                    saIntent = saIntent,
                    verifiedStoreDataUsed = true,
                    verifiedKnowledge = verifiedKnowledge,
                    parsedPayload = parsedPayload,
                    webhookDataSnippet = webhookDataSnippet,
                    anomalies = initialAnomalies,
                    containsEphemeralLink = false
                )
                val bounded = AIReplyEngine.enforceToneAndLength(
                    secretVault.redact(SensitiveDataRedactor.scrub(polished.text, secretVault)),
                    aiSettings
                ).trim()

                if (bounded.isNotBlank()) {
                    val candidateAnomalies = filterRepairedAnomalies(bounded, initialReplyText, initialAnomalies)
                    val candidateReport = ReplyQualityAuditor.audit(
                        replyText = bounded,
                        saIntent = saIntent,
                        verifiedStoreDataUsed = true,
                        verifiedKnowledge = verifiedKnowledge,
                        parsedPayload = parsedPayload,
                        webhookDataSnippet = webhookDataSnippet,
                        recentAssistantReplies = previousAssistantReplies,
                        anomalies = candidateAnomalies,
                        autoRepairsApplied = (bestReport.autoRepairsApplied + polished.appliedRepairs +
                            "تحسين عبر بوابة الجودة (${bestReport.score}%)").distinct(),
                        containsEphemeralLink = false,
                        expectedVerifiedDataMissing = expectedVerifiedDataMissing,
                        hasMediaAttachment = hasMediaAttachment
                    )
                    if (candidateReport.score > bestReport.score) {
                        bestText = bounded
                        bestReport = candidateReport
                        improved = true
                    }
                }
            }
        }

        // If deterministic verified repair already clears the quality threshold, finish without an LLM call.
        if (bestReport.score >= threshold) {
            return GateOutcome(
                replyText = bestText,
                qualityReport = bestReport,
                retried = true,
                improved = improved
            )
        }

        // Step 2: At most ONE bounded AI refinement pass when enabled and primary/fallback engine is configured.
        val refinementPrompt = buildRefinementInstruction(
            aiSettings = aiSettings,
            draftReply = bestText,
            warnings = bestReport.warnings,
            verifiedDataSnippet = verifiedDataSnippet,
            previousAssistantReplies = previousAssistantReplies
        )
        val refineOutcome = runCatching { aiRefiner(refinementPrompt) }.getOrNull()
        val refinedRaw = refineOutcome?.decision?.reply?.trim().orEmpty()
        if (refinedRaw.isNotBlank()) {
            val sanitizedRaw = AIReplyEngine.enforceToneAndLength(
                secretVault.redact(SensitiveDataRedactor.scrub(refinedRaw, secretVault)),
                aiSettings
            )
            val candidateAnomalies = filterRepairedAnomalies(sanitizedRaw, initialReplyText, initialAnomalies)
            val polished = ReplyQualityGuard.polishAndGroundReplyDetailed(
                candidateReply = sanitizedRaw,
                saIntent = saIntent,
                verifiedStoreDataUsed = verifiedStoreDataUsed,
                verifiedKnowledge = verifiedKnowledge,
                parsedPayload = parsedPayload,
                webhookDataSnippet = webhookDataSnippet,
                anomalies = candidateAnomalies,
                containsEphemeralLink = false
            )
            val finalCandidate = AIReplyEngine.enforceToneAndLength(polished.text, aiSettings).trim()
            if (finalCandidate.isNotBlank()) {
                val finalAnomalies = filterRepairedAnomalies(finalCandidate, initialReplyText, initialAnomalies)
                val finalReport = ReplyQualityAuditor.audit(
                    replyText = finalCandidate,
                    saIntent = saIntent,
                    verifiedStoreDataUsed = verifiedStoreDataUsed,
                    verifiedKnowledge = verifiedKnowledge,
                    parsedPayload = parsedPayload,
                    webhookDataSnippet = webhookDataSnippet,
                    recentAssistantReplies = previousAssistantReplies,
                    anomalies = finalAnomalies,
                    autoRepairsApplied = (polished.appliedRepairs +
                        "إصلاح تلقائي عبر بوابة الجودة (${initialReport.score}% ← )").distinct(),
                    containsEphemeralLink = false,
                    expectedVerifiedDataMissing = expectedVerifiedDataMissing,
                    hasMediaAttachment = hasMediaAttachment
                )
                if (finalReport.score > bestReport.score) {
                    bestText = finalCandidate
                    bestReport = finalReport.copy(
                        autoRepairsApplied = (polished.appliedRepairs +
                            "إصلاح تلقائي عبر بوابة الجودة (${initialReport.score}%→${finalReport.score}%)").distinct()
                    )
                    improved = true
                }
            }
        }

        return GateOutcome(
            replyText = bestText,
            qualityReport = bestReport,
            retried = true,
            improved = improved
        )
    }

    private fun filterRepairedAnomalies(
        candidateText: String,
        previousDraftText: String,
        initialAnomalies: List<DiagnosticAnomaly>
    ): List<DiagnosticAnomaly> {
        if (candidateText.trim() == previousDraftText.trim()) return initialAnomalies
        return initialAnomalies.filterNot {
            it == DiagnosticAnomaly.REPLY_LOOP_DETECTED ||
                it == DiagnosticAnomaly.REPLY_QUESTION_MISMATCH
        }
    }

    internal fun buildRefinementInstruction(
        aiSettings: AiSettingsState,
        draftReply: String,
        warnings: List<String>,
        verifiedDataSnippet: String,
        previousAssistantReplies: List<String>
    ): String = buildString {
        append("أنت مدقق جودة الردود في تطبيق AutoMate AI.\n")
        append("المطلوب: إعادة صياغة المسودة التالية في رد واحد واضح ومباشر للعميل عبر واتساب دون تكرار الردود السابقة ودون اختلاق أي أسعار أو روابط.\n")
        if (warnings.isNotEmpty()) {
            append("\nالملاحظات المطلوب معالجتها:\n")
            warnings.forEach { append("- ").append(it).append('\n') }
        }
        append("\nضوابط الأسلوب:\n")
        append("- النبرة: ").append(aiSettings.effectiveToneInstruction()).append('\n')
        append("- الطول: ").append(aiSettings.effectiveLengthInstruction()).append('\n')
        append("- اللغة: ").append(aiSettings.effectiveLanguageInstruction()).append('\n')
        if (verifiedDataSnippet.isNotBlank()) {
            append("\nالبيانات الموثقة المسموح باستخدامها فقط:\n")
            append(verifiedDataSnippet.take(1500)).append('\n')
        }
        if (previousAssistantReplies.isNotEmpty()) {
            append("\nتجنب تكرار آخر رد للمساعد:\n")
            append(previousAssistantReplies.last().take(300)).append('\n')
        }
        append("\nالمسودة السابقة المراد تحسينها:\n")
        append(draftReply.take(800)).append('\n')
        append("\nأعد الإخراج بصيغة JSON يحتوي الحقل reply بالرد المحسّن والمهيأ لواتساب.")
    }.trim()
}
