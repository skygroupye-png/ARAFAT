package com.example

import com.example.data.local.dao.ReplyLogDao
import com.example.data.local.dao.ReplyRuleDao
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.repository.StatisticsRepository
import com.example.data.repository.StatsPeriod
import com.example.engine.AutoReplyEngine
import com.example.engine.DiagnosticAnomaly
import com.example.engine.ProductMessage
import com.example.engine.ReplyQualityAuditor
import com.example.engine.ReplyQualityGrade
import com.example.engine.ReplyQualityGuard
import com.example.engine.ReplySourceCategory
import com.example.engine.ResponseType
import com.example.network.HttpTransport
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.lang.reflect.Proxy

class Phase3QualityAuditAndWpTelemetryTest {

    private class RecordingHttpTransport(
        private val responder: (String, String, Map<String, String>, String?) -> HttpTransport.Result
    ) : HttpTransport() {
        val requests = mutableListOf<Triple<String, String, String?>>()
        var lastHeaders: Map<String, String> = emptyMap()

        override suspend fun execute(
            url: String,
            method: String,
            headers: Map<String, String>,
            body: String?,
            contentType: String,
            maxAttempts: Int,
            timeoutSeconds: Int,
            idempotencyKey: String?
        ): Result {
            requests.add(Triple(url, method, body))
            lastHeaders = headers
            return responder(url, method, headers, body)
        }
    }

    @Test
    fun `ReplyQualityAuditor scores clean grounded non-repeating reply as EXCELLENT`() {
        val verifiedProduct = ProductMessage(
            productId = 55L,
            storeName = "متجر النخبة",
            imageUrl = "https://store.example.com/img/watch.jpg",
            productName = "ساعة كلاسيك",
            price = "350",
            currency = "ر.س",
            productUrl = "https://store.example.com/product/classic-watch"
        )
        val knowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "product_search",
            categoryUrl = "https://store.example.com/cat/watches",
            suggestedReply = "متوفر لدينا *ساعة كلاسيك* بسعر 350 ر.س عبر https://store.example.com/product/classic-watch"
        )
        val parsed = SmartAdvisorResponseParser.ParsedPayload(
            responseType = ResponseType.TEXT_MESSAGE,
            products = listOf(verifiedProduct),
            replyText = knowledge.suggestedReply,
            categoryUrl = knowledge.categoryUrl
        )

        val report = ReplyQualityAuditor.audit(
            replyText = knowledge.suggestedReply,
            saIntent = "product_search",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = knowledge,
            parsedPayload = parsed,
            recentAssistantReplies = listOf("أهلاً بك! كيف أقدر أساعدك اليوم؟")
        )

        assertEquals(100, report.score)
        assertEquals(ReplyQualityGrade.EXCELLENT, report.grade)
        assertTrue(report.warnings.isEmpty())
        assertTrue(report.passedChecks.size >= 3)
    }

    @Test
    fun `ReplyQualityAuditor penalizes duplicate loops markdown leftovers and ungrounded links`() {
        val knowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "returns_policy",
            categoryUrl = "https://store.example.com/returns",
            suggestedReply = "الاسترجاع متاح خلال 14 يوماً"
        )

        val poorReply = "**سياسة الاسترجاع**: يمكنك زيارة [الرابط](https://untrusted-phish.example.net/x) للاستبدال فوراً."
        val report = ReplyQualityAuditor.audit(
            replyText = poorReply,
            saIntent = "returns_policy",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = knowledge,
            recentAssistantReplies = listOf(poorReply),
            anomalies = listOf(DiagnosticAnomaly.REPLY_LOOP_DETECTED, DiagnosticAnomaly.REPLY_QUESTION_MISMATCH)
        )

        assertTrue(report.score < 40)
        assertEquals(ReplyQualityGrade.POOR, report.grade)
        assertTrue(report.warnings.any { it.contains("Markdown") })
        assertTrue(report.warnings.any { it.contains("رابط غير موجود") })
        assertTrue(report.warnings.any { it.contains("تكرار") })
    }

    @Test
    fun `polishAndGroundReplyDetailed tracks applied repairs cleanly for auditor`() {
        val knowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "CATEGORY_BROWSE",
            categoryUrl = "https://store.example.com/cat/perfumes",
            suggestedReply = "تفضل قسم العطور عبر https://store.example.com/cat/perfumes"
        )
        val draft = "### قسم العطور\nتفضل **أفضل العطور** من المتجر عبر https://hallucinated.site/abc"

        val detailed = ReplyQualityGuard.polishAndGroundReplyDetailed(
            candidateReply = draft,
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = knowledge,
            parsedPayload = null,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = false
        )

        assertTrue(detailed.appliedRepairs.contains("تحويل التنسيق إلى صيغة واتساب"))
        assertTrue(detailed.appliedRepairs.contains("إزالة أو استبدال رابط غير موثق"))
        assertFalse(detailed.text.contains("hallucinated.site"))
        assertTrue(detailed.text.contains("https://store.example.com/cat/perfumes"))

        val audited = ReplyQualityAuditor.audit(
            replyText = detailed.text,
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = knowledge,
            autoRepairsApplied = detailed.appliedRepairs
        )
        assertEquals(100, audited.score)
        assertEquals(detailed.appliedRepairs, audited.autoRepairsApplied)
    }

    @Test
    fun `SmartAdvisorClient parses Phase 3 capabilities and pushes quality telemetry`() = runBlocking {
        val transport = RecordingHttpTransport { url, _, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "version": "6.5.8",
                      "store_name": "متجر النخبة",
                      "knowledge": true,
                      "memory": true,
                      "account_actions": true,
                      "active_context_sync": true,
                      "rules_sync": true,
                      "rules_count": 14,
                      "rules_revision": 3,
                      "reply_quality_grounding": true,
                      "quality_telemetry": true
                    }
                    """.trimIndent(),
                    200,
                    12L
                )
                url.endsWith("/quality-telemetry") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "telemetry": {
                        "total_messages": 120,
                        "total_replies": 114,
                        "updated_at": 1763840000000
                      }
                    }
                    """.trimIndent(),
                    200,
                    18L
                )
                else -> HttpTransport.Result.Failure("Unexpected URL", 404)
            }
        }

        val client = SmartAdvisorClient(
            transport = transport,
            vault = null,
            baseUrlProvider = { "https://store.example.com" },
            apiKeyRefProvider = { "sa_key" },
            secretLookup = { "secret-wp-token" }
        )

        val caps = client.fetchCapabilities(forceRefresh = true)
        assertTrue(caps.rulesSyncEnabled)
        assertTrue(caps.replyQualityGrounding)
        assertTrue(caps.qualityTelemetryEnabled)
        assertEquals(14, caps.rulesCount)
        assertEquals(3, caps.rulesRevision)
        assertEquals("6.5.8", caps.pluginVersion)

        val telRes = client.pushQualityTelemetry(
            SmartAdvisorClient.SaQualityTelemetryPayload(
                totalMessages = 120,
                totalReplies = 114,
                successRatePercent = 95f,
                duplicatesPrevented = 9,
                ununderstoodSuppressed = 4,
                verifiedStoreReplies = 42,
                avgQualityScore = 94,
                period = "all"
            )
        )

        assertTrue(telRes.ok)
        assertEquals(1763840000000L, telRes.updatedAtMs)
        assertEquals("secret-wp-token", transport.lastHeaders[SmartAdvisorClient.HEADER_API_KEY])

        val sentJson = Json.parseToJsonElement(transport.requests.last().third!!).jsonObject
        assertEquals("120", sentJson["total_messages"]!!.jsonPrimitive.content)
        assertEquals("9", sentJson["duplicates_prevented"]!!.jsonPrimitive.content)
        assertEquals("4", sentJson["ununderstood_suppressed"]!!.jsonPrimitive.content)
        assertEquals("42", sentJson["verified_store_replies"]!!.jsonPrimitive.content)
        assertEquals("94", sentJson["avg_quality_score"]!!.jsonPrimitive.content)
    }

    @Test
    fun `StatisticsRepository computes duplicates prevented, unknown intent suppressed, and verified store replies`() {
        val logDao = Proxy.newProxyInstance(
            ReplyLogDao::class.java.classLoader,
            arrayOf(ReplyLogDao::class.java)
        ) { _, method, _ ->
            if (method.name == "observeAllLogs") flowOf(emptyList<ReplyLogEntity>()) else null
        } as ReplyLogDao
        val ruleDao = Proxy.newProxyInstance(
            ReplyRuleDao::class.java.classLoader,
            arrayOf(ReplyRuleDao::class.java)
        ) { _, method, _ ->
            if (method.name == "observeAllRules") flowOf(emptyList<com.example.data.local.entity.ReplyRuleEntity>()) else null
        } as ReplyRuleDao

        val repo = StatisticsRepository(logDao, ruleDao)
        val now = 1_763_840_000_000L
        val logs = listOf(
            ReplyLogEntity(
                senderName = "أحمد",
                packageName = "com.whatsapp",
                incomingMessage = "سعر العطر؟",
                sentReply = "متوفر بـ 180 ر.س",
                isGroup = false,
                deliveryMethod = "DirectReply",
                timestamp = now - 1000L,
                sourceCategory = ReplySourceCategory.SMART_ADVISOR.name
            ),
            ReplyLogEntity(
                senderName = "أحمد",
                packageName = "com.whatsapp",
                incomingMessage = "سعر العطر؟",
                sentReply = "تم الحجب",
                isGroup = false,
                deliveryMethod = MessageQueueWorker.STATUS_SKIPPED_DEDUP,
                timestamp = now - 500L
            ),
            ReplyLogEntity(
                senderName = "سارة",
                packageName = "com.whatsapp",
                incomingMessage = "مرحبا",
                sentReply = "تهدئة",
                isGroup = false,
                deliveryMethod = MessageQueueWorker.STATUS_SKIPPED_COOLDOWN,
                timestamp = now - 400L
            ),
            ReplyLogEntity(
                senderName = "خالد",
                packageName = "com.whatsapp",
                incomingMessage = "؟؟؟",
                sentReply = "كتم تلقائي",
                isGroup = false,
                deliveryMethod = AutoReplyEngine.DELIVERY_SKIPPED_UNKNOWN_INTENT,
                timestamp = now - 300L
            )
        )

        val summary = repo.buildSummary(
            allLogs = logs,
            allRules = emptyList(),
            period = StatsPeriod.ALL,
            nowMs = now
        )

        assertEquals(1, summary.totalMessages)
        assertEquals(1, summary.totalReplies)
        assertEquals(2, summary.duplicatesOrCooldownPreventedCount)
        assertEquals(1, summary.suppressedUnknownIntentCount)
        assertEquals(1, summary.verifiedStoreRepliesCount)
    }
}
