package com.example

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import com.example.engine.ResponseType
import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class QtmApiCompatibilityTest {

    private class StubTransport(
        private val responseProvider: (url: String, method: String, body: String?) -> String
    ) : HttpTransport() {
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
            return Result.Success(
                body = responseProvider(url, method, body),
                code = 200,
                ms = 18L
            )
        }
    }

    private fun createVault(): SecretVault {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val prefs = context.getSharedPreferences("qtm_compat_test_${System.nanoTime()}", Context.MODE_PRIVATE)
        return SecretVault(context, prefs)
    }

    @Test
    fun `fetchCapabilities parses v1_1 qtm flags and preserves defaults for legacy payload`() = runTest {
        val vault = createVault()
        val v11Client = SmartAdvisorClient(
            transport = StubTransport { _, _, _ ->
                """
                {
                  "version": "6.7.0",
                  "qtm_api_version": "1.1",
                  "store_name": "متجر النخبة",
                  "capabilities": {
                    "knowledge": true,
                    "memory": true,
                    "structured_questions": true
                  }
                }
                """.trimIndent()
            },
            vault = vault,
            baseUrlProvider = { "https://store.example.com" },
            apiKeyRefProvider = { "" }
        )

        val caps = v11Client.fetchCapabilities(forceRefresh = true)
        assertEquals("1.1", caps.qtmApiVersion)
        assertTrue(caps.structuredQuestions)
        assertEquals("متجر النخبة", caps.storeName)

        val legacyClient = SmartAdvisorClient(
            transport = StubTransport { _, _, _ ->
                """
                {
                  "version": "6.5.0",
                  "store_name": "متجر قديم",
                  "capabilities": {
                    "knowledge": true
                  }
                }
                """.trimIndent()
            },
            vault = vault,
            baseUrlProvider = { "https://legacy.example.com" },
            apiKeyRefProvider = { "" }
        )

        val legacyCaps = legacyClient.fetchCapabilities(forceRefresh = true)
        assertEquals("", legacyCaps.qtmApiVersion)
        assertFalse(legacyCaps.structuredQuestions)
        assertEquals("متجر قديم", legacyCaps.storeName)
    }

    @Test
    fun `queryKnowledge parses v1_1 structured question while staying compatible with legacy payload`() = runTest {
        val vault = createVault()
        val client = SmartAdvisorClient(
            transport = StubTransport { _, _, _ ->
                """
                {
                  "ok": true,
                  "api_version": "1.1",
                  "response_type": "question",
                  "intent": "product_search",
                  "has_verified_data": true,
                  "store_name": "متجر الأناقة",
                  "suggested_reply": "أي نوع حذاء تفضل؟",
                  "summary": "أي نوع حذاء تفضل؟",
                  "items": [],
                  "question": {
                    "question_key": "shoe_type",
                    "intent_key": "shoe_type",
                    "ask": "أي نوع حذاء تفضل؟",
                    "input_type": "single_select",
                    "quick_replies": [
                      {"value": "running", "label": "جري"},
                      {"value": "casual", "label": "كاجوال"}
                    ],
                    "allow_free_text": true,
                    "required": true,
                    "is_dynamic": false
                  }
                }
                """.trimIndent()
            },
            vault = vault,
            baseUrlProvider = { "https://store.example.com" },
            apiKeyRefProvider = { "" }
        )

        val res = client.queryKnowledge(query = "أبغى حذاء", intent = "product_search")
        assertTrue(res.ok)
        assertEquals("1.1", res.apiVersion)
        assertEquals("question", res.responseType)
        assertNotNull(res.structuredQuestion)
        assertEquals("shoe_type", res.structuredQuestion?.questionKey)
        assertEquals("single_select", res.structuredQuestion?.inputType)
        assertEquals(2, res.structuredQuestion?.quickReplies?.size)
        assertEquals("running", res.structuredQuestion?.quickReplies?.first()?.value)
        assertEquals("جري", res.structuredQuestion?.quickReplies?.first()?.label)

        val parsed = res.toParsedPayload()
        assertEquals(ResponseType.TEXT_MESSAGE, parsed.responseType)
        assertEquals("1.1", parsed.apiVersion)
        assertEquals("question", parsed.serverResponseType)
        assertEquals("shoe_type", parsed.structuredQuestion?.questionKey)

        // Legacy payload without api_version or question must parse identically
        val legacyClient = SmartAdvisorClient(
            transport = StubTransport { _, _, _ ->
                """
                {
                  "ok": true,
                  "intent": "product_search",
                  "has_verified_data": true,
                  "summary": "عطر روز متوفر بسعر 190 ر.س",
                  "items": [
                    {
                      "id": 55,
                      "name": "عطر روز",
                      "price": "190 ر.س",
                      "url": "https://store.example.com/product/rose",
                      "image": "https://store.example.com/wp-content/uploads/rose.jpg"
                    }
                  ]
                }
                """.trimIndent()
            },
            vault = vault,
            baseUrlProvider = { "https://store.example.com" },
            apiKeyRefProvider = { "" }
        )

        val legacyRes = legacyClient.queryKnowledge(query = "عطر روز", intent = "product_search")
        assertEquals("", legacyRes.apiVersion)
        assertNull(legacyRes.structuredQuestion)
        val legacyParsed = legacyRes.toParsedPayload()
        assertEquals(ResponseType.PRODUCT_IMAGE, legacyParsed.responseType)
        assertEquals(55L, legacyParsed.selectedProduct?.productId)
    }

    @Test
    fun `parseReplyEndpoint parses v1_1 dynamic question and legacy whatsapp reply cleanly`() {
        val v11ReplyJson = """
            {
              "reply": "ما ميزانيتك التقريبية؟",
              "api_version": "1.1",
              "response_type": "question",
              "intent": "product_search",
              "question": {
                "question_key": "dyn_budget",
                "intent_key": "budget",
                "ask": "ما ميزانيتك التقريبية؟",
                "input_type": "price_range",
                "quick_replies": [
                  {"value": "under_200", "label": "أقل من 200"},
                  {"value": "200_500", "label": "200 - 500"}
                ],
                "allow_free_text": true,
                "required": false,
                "is_dynamic": true
              }
            }
        """.trimIndent()

        val parsedV11 = SmartAdvisorResponseParser.parseReplyEndpoint(v11ReplyJson)
        assertNotNull(parsedV11)
        assertEquals(ResponseType.TEXT_MESSAGE, parsedV11?.responseType)
        assertEquals("1.1", parsedV11?.apiVersion)
        assertEquals("question", parsedV11?.serverResponseType)
        assertNotNull(parsedV11?.structuredQuestion)
        assertEquals("dyn_budget", parsedV11?.structuredQuestion?.questionKey)
        assertEquals("price_range", parsedV11?.structuredQuestion?.inputType)
        assertTrue(parsedV11?.structuredQuestion?.isDynamic == true)
        assertFalse(parsedV11?.structuredQuestion?.required == true)

        val legacyReplyJson = """
            {
              "reply": "تفضل المنتجات المتوفرة",
              "products": [
                {"id": 10, "name": "حذاء رياضي", "price": "150", "url": "https://store.example.com/p/10"},
                {"id": 11, "name": "حذاء يومي", "price": "180", "url": "https://store.example.com/p/11"}
              ]
            }
        """.trimIndent()
        val parsedLegacy = SmartAdvisorResponseParser.parseReplyEndpoint(legacyReplyJson)
        assertNotNull(parsedLegacy)
        assertEquals(ResponseType.PRODUCT_LIST, parsedLegacy?.responseType)
        assertEquals(2, parsedLegacy?.products?.size)
        assertNull(parsedLegacy?.structuredQuestion)
        assertEquals("", parsedLegacy?.apiVersion)
    }
}
