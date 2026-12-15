package com.example

import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.engine.DiagnosticAnomaly
import com.example.engine.ProductMessage
import com.example.engine.ReplyQualityGuard
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test

class Phase2ReplyQualityAndWpIntegrationTest {

    private class RecordingHttpTransport(
        private val responder: (String, String, String?) -> HttpTransport.Result
    ) : HttpTransport() {
        val requests = mutableListOf<Triple<String, String, String?>>()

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
            return responder(url, method, body)
        }
    }

    @Test
    fun `formatForWhatsApp converts markdown links bold headings and stray html cleanly`() {
        val raw = """
            ### أفضل العطور المتوفرة
            تفضل **عطر العود الملكي** الأصلي!
            [اضغط هنا](https://store.example.com/product/oud) أو تصفح [المتجر الكامل](https://store.example.com/shop)<br/>شكراً لتواصلك &amp; أهلاً بك.
        """.trimIndent()

        val formatted = ReplyQualityGuard.formatForWhatsApp(raw)

        assertFalse(formatted.contains("###"))
        assertFalse(formatted.contains("**"))
        assertFalse(formatted.contains("<br"))
        assertFalse(formatted.contains("[اضغط هنا]("))
        assertTrue(formatted.contains("*أفضل العطور المتوفرة*"))
        assertTrue(formatted.contains("*عطر العود الملكي*"))
        assertTrue(formatted.contains("https://store.example.com/product/oud"))
        assertTrue(formatted.contains("المتجر الكامل: https://store.example.com/shop"))
        assertTrue(formatted.contains("شكراً لتواصلك & أهلاً بك."))
    }

    @Test
    fun `polishAndGroundReply strips hallucinated URLs and repairs question mismatch using verified WP data`() {
        val verifiedProduct = ProductMessage(
            productId = 101L,
            storeName = "متجر النخبة",
            imageUrl = "https://store.example.com/img/oud.jpg",
            productName = "عطر العود الملكي",
            price = "240",
            currency = "ر.س",
            productUrl = "https://store.example.com/product/royal-oud"
        )
        val verifiedKnowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "returns_policy",
            summary = "يمكن الاسترجاع خلال 14 يوماً بحالته الأصلية.",
            facts = listOf("سياسة الاسترجاع والاستبدال: الاسترجاع متاح خلال 14 يوماً مجاناً."),
            categoryUrl = "https://store.example.com/returns",
            suggestedReply = "سياسة الاسترجاع لدينا: يمكنك استرجاع المنتج خلال 14 يوماً بحالته الأصلية عبر https://store.example.com/returns"
        )
        val parsed = SmartAdvisorResponseParser.ParsedPayload(
            responseType = com.example.engine.ResponseType.TEXT_MESSAGE,
            products = listOf(verifiedProduct),
            replyText = verifiedKnowledge.suggestedReply,
            categoryUrl = "https://store.example.com/returns"
        )

        // 1. Hallucinated URL replacement
        val hallucinatedDraft = "يمكنك مشاهدة المنتج هنا https://fake-hallucinated.site/abc123 بسعر 240 ر.س."
        val sanitized = ReplyQualityGuard.polishAndGroundReply(
            candidateReply = hallucinatedDraft,
            saIntent = "product_search",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = verifiedKnowledge,
            parsedPayload = parsed,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = false
        )
        assertFalse(sanitized.contains("fake-hallucinated.site"))
        assertTrue(sanitized.contains("https://store.example.com/returns"))

        // 2. Question-mismatch repair when REPLY_QUESTION_MISMATCH detected
        val mismatchedDraft = "التوصيل متاح خلال يومين."
        val repaired = ReplyQualityGuard.polishAndGroundReply(
            candidateReply = mismatchedDraft,
            saIntent = "returns_policy",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = verifiedKnowledge,
            parsedPayload = parsed,
            webhookDataSnippet = "",
            anomalies = listOf(DiagnosticAnomaly.REPLY_QUESTION_MISMATCH),
            containsEphemeralLink = false
        )
        assertTrue(repaired.contains("14 يوماً"))
        assertTrue(repaired.contains("https://store.example.com/returns"))
    }

    @Test
    fun `polishAndGroundReply appends missing categoryUrl on CATEGORY_BROWSE and preserves ephemeral login links`() {
        val catKnowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "CATEGORY_BROWSE",
            categoryUrl = "https://store.example.com/category/perfumes",
            suggestedReply = "تفضل قسم العطور: https://store.example.com/category/perfumes"
        )
        val polishedCategory = ReplyQualityGuard.polishAndGroundReply(
            candidateReply = "يتوفر لدينا تشكيلة مميزة من العطور، ما النوع الذي تفضله؟",
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = catKnowledge,
            parsedPayload = null,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = false
        )
        assertTrue(polishedCategory.contains("https://store.example.com/category/perfumes"))

        val ephemeral = ReplyQualityGuard.polishAndGroundReply(
            candidateReply = "**رابط دخولك**: https://store.example.com/magic?token=oneTime123",
            saIntent = "magic_login",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = catKnowledge,
            parsedPayload = null,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = true
        )
        assertTrue(ephemeral.contains("https://store.example.com/magic?token=oneTime123"))
        assertTrue(ephemeral.contains("*رابط دخولك*"))
    }

    @Test
    fun `SmartAdvisorClient parses active_context and forwards it on follow-up knowledge queries`() = runBlocking {
        val transport = RecordingHttpTransport { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر النخبة",
                      "knowledge": true,
                      "memory": false,
                      "account_actions": false,
                      "active_context_sync": true
                    }
                    """.trimIndent(),
                    200,
                    10L
                )
                else -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "intent": "CATEGORY_BROWSE",
                      "category_id": 42,
                      "category_name": "عطور",
                      "category_url": "https://store.example.com/cat/perfumes",
                      "product_type": "عطور",
                      "gender": "",
                      "context_updated": true,
                      "active_context": {
                        "category_id": 42,
                        "category_name": "عطور",
                        "category_url": "https://store.example.com/cat/perfumes",
                        "product_type": "عطور",
                        "gender": "",
                        "shown_product_ids": [10, 11]
                      },
                      "items": [],
                      "has_verified_data": true
                    }
                    """.trimIndent(),
                    200,
                    15L
                )
            }
        }
        val client = SmartAdvisorClient(
            transport = transport,
            vault = null,
            baseUrlProvider = { "https://store.example.com" },
            apiKeyRefProvider = { "sa_key" },
            secretLookup = { "secret-token" }
        )

        val caps = client.fetchCapabilities(forceRefresh = true)
        assertTrue(caps.activeContextSync)

        val turn1 = client.queryKnowledge(
            query = "ابغى عطور",
            intent = "product_search"
        )
        assertTrue(turn1.ok)
        assertNotNull(turn1.activeContext)
        assertEquals(42L, turn1.activeContext?.categoryId)
        assertEquals("عطور", turn1.activeContext?.categoryName)
        assertEquals(listOf(10L, 11L), turn1.activeContext?.shownProductIds)

        client.queryKnowledge(
            query = "رجالي",
            intent = "product_search",
            excludeProductIds = listOf(12L),
            activeContext = turn1.activeContext
        )

        val secondPostBody = transport.requests.last().third!!
        val parsedReq = Json.parseToJsonElement(secondPostBody).jsonObject
        val sentCtx = parsedReq["active_context"]!!.jsonObject
        assertEquals("42", sentCtx["category_id"]!!.jsonPrimitive.content)
        assertEquals("عطور", sentCtx["product_type"]!!.jsonPrimitive.content)
        val shownArr = sentCtx["shown_product_ids"]!!.jsonArray.map { it.jsonPrimitive.content }
        assertEquals(listOf("10", "11", "12"), shownArr)
    }
}
