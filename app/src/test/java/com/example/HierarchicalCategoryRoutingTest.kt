package com.example

import android.content.Context
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import com.example.data.local.AutoMateDatabase
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ResponseLength
import com.example.data.security.SmartAdvisorPrefs
import android.app.PendingIntent
import android.content.Intent
import com.example.engine.CategoryCardPayload
import com.example.engine.ConversationMemoryManager
import com.example.engine.IdempotencyGuard
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplyQualityAuditor
import com.example.engine.ReplyQualityGrade
import com.example.engine.ReplyQualityGuard
import com.example.engine.ResponseType
import com.example.engine.SmartCollaborationCoordinator
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.MemoryOutboxCoordinator
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class HierarchicalCategoryRoutingTest {

    private class RecordingTransport(
        var handler: suspend (url: String, method: String, body: String?) -> Result =
            { _, _, _ -> Result.Failure("not stubbed", 500) }
    ) : HttpTransport() {
        val calls = mutableListOf<Triple<String, String, String?>>()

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
            calls += Triple(url, method, body)
            return handler(url, method, body)
        }
    }

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var secretVault: SecretVault
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var smartAdvisorPrefs: SmartAdvisorPrefs
    private lateinit var transport: RecordingTransport
    private lateinit var aiReplyEngine: AIReplyEngine
    private lateinit var smartAdvisorClient: SmartAdvisorClient
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var coordinator: SmartCollaborationCoordinator
    private var fakeNowMs = 1_764_000_000_000L
    private val json = Json { ignoreUnknownKeys = true }

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        db = Room.inMemoryDatabaseBuilder(context, AutoMateDatabase::class.java)
            .allowMainThreadQueries()
            .build()
        val suffix = System.nanoTime()
        secretVault = SecretVault(
            context,
            context.getSharedPreferences("hier_vault_$suffix", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("hier_ai_$suffix", Context.MODE_PRIVATE)
        )
        smartAdvisorPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("hier_sa_$suffix", Context.MODE_PRIVATE)
        )
        secretVault.put(AiSettingsPrefs.apiKeyRefFor(AIReplyEngine.Provider.GEMINI), "test-ai-secret-1234")
        secretVault.put("sa_key", "test-sa-secret-1234")
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = true,
                provider = AIReplyEngine.Provider.GEMINI,
                fallbackEnabled = false,
                saCollaborationEnabled = true,
                useConversationContext = true,
                syncCustomerMemory = false,
                qualityGateEnabled = true,
                qualityGateMinScore = 60
            )
        )
        smartAdvisorPrefs.saveCredentials(
            baseUrl = "https://store.example.test",
            apiKeyRef = "sa_key",
            enabled = true
        )

        transport = RecordingTransport()
        aiReplyEngine = AIReplyEngine(transport, secretVault)
        smartAdvisorClient = SmartAdvisorClient(
            transport = transport,
            vault = secretVault,
            baseUrlProvider = { smartAdvisorPrefs.baseUrl },
            apiKeyRefProvider = { smartAdvisorPrefs.apiKeyRef },
            timeoutSecondsProvider = { 15 },
            maxAttemptsProvider = { 1 },
            clockMs = { fakeNowMs }
        )
        memoryManager = ConversationMemoryManager(
            contextDao = db.conversationContextDao(),
            secretVault = secretVault,
            clockMs = { fakeNowMs }
        )
        val outbox = MemoryOutboxCoordinator(
            outboxDao = db.memoryOutboxDao(),
            smartAdvisorClient = smartAdvisorClient,
            conversationMemoryManager = memoryManager,
            secretVault = secretVault,
            workManager = null,
            clockMs = { fakeNowMs }
        )
        coordinator = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            smartAdvisorClient = smartAdvisorClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = outbox,
            secretVault = secretVault,
            clockMs = { fakeNowMs }
        )
    }

    @After
    fun tearDown() {
        db.close()
    }

    private fun geminiDecisionJson(replyJsonObj: String): HttpTransport.Result.Success {
        val escaped = json.encodeToString(kotlinx.serialization.serializer<String>(), replyJsonObj)
        return HttpTransport.Result.Success(
            body = """
                {
                  "candidates": [
                    {
                      "content": {
                        "parts": [
                          { "text": $escaped }
                        ]
                      }
                    }
                  ]
                }
            """.trimIndent(),
            code = 200,
            ms = 20L
        )
    }

    @Test
    fun `direct sub-category request routes to المخدات child under المفروشات with single narrowing question`() = runBlocking {
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر الراحة",
                      "knowledge": true,
                      "memory": false,
                      "account_actions": false,
                      "active_context_sync": true
                    }
                    """.trimIndent(),
                    200,
                    10L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر الراحة",
                      "intent": "CATEGORY_BROWSE",
                      "summary": "التصنيف الفرعي المناسب: المخدات (ضمن المفروشات) | رابط التصنيف الموثوق: https://store.example.test/product-category/pillows/",
                      "facts": [
                        "التصنيف الفرعي المناسب: المخدات (ضمن المفروشات)",
                        "رابط التصنيف الموثوق: https://store.example.test/product-category/pillows/"
                      ],
                      "category_id": 61,
                      "category_name": "المخدات",
                      "category_url": "https://store.example.test/product-category/pillows/",
                      "parent_category_id": 60,
                      "parent_category_name": "المفروشات",
                      "category_path": "المفروشات > المخدات",
                      "category_level": 2,
                      "clarification_needed": false,
                      "active_context": {
                        "category_id": 61,
                        "category_name": "المخدات",
                        "category_url": "https://store.example.test/product-category/pillows/",
                        "parent_category_id": 60,
                        "parent_category_name": "المفروشات",
                        "category_path": "المفروشات > المخدات",
                        "category_level": 2,
                        "product_type": "مخدة",
                        "concept_key": "bedding_pillow"
                      },
                      "items": [],
                      "has_verified_data": true,
                      "suggested_reply": "بكل سرور 🛏️\nيمكنكم مشاهدة تشكيلة المخدات (ضمن المفروشات) عبر الرابط:\nhttps://store.example.test/product-category/pillows/\n\nهل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟"
                    }
                    """.trimIndent(),
                    200,
                    15L
                )
                else -> {
                    geminiTurn++
                    if (geminiTurn == 1) {
                        geminiDecisionJson(
                            """{"intent":"product_search","confidence":0.95,"needs_store_data":true,"store_query":"مخدة","store_intent":"product_search","reply":""}"""
                        )
                    } else {
                        geminiDecisionJson(
                            """{"intent":"CATEGORY_BROWSE","confidence":0.96,"reply":"تفضل قسم *المخدات* (ضمن المفروشات) عبر الرابط التالي:\nhttps://store.example.test/product-category/pillows/\n\nهل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟"}"""
                        )
                    }
                }
            }
        }

        val outcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "أحمد",
                phone = "967777300001",
                messageText = "أريد مخدة",
                messageId = "msg-pillow-1"
            )
        )

        assertTrue(outcome.calledSmartAdvisor)
        assertTrue(outcome.verifiedStoreDataUsed)
        assertEquals(61L, outcome.categoryId)
        assertEquals("المخدات", outcome.categoryName)
        assertEquals("المفروشات", outcome.parentCategoryName)
        assertEquals("المفروشات > المخدات", outcome.categoryPath)
        assertEquals("https://store.example.test/product-category/pillows/", outcome.categoryUrl)
        assertEquals(ResponseType.CATEGORY_LINK, outcome.responseType)
        assertNotNull(outcome.replyText)
        assertTrue(outcome.replyText!!.contains("https://store.example.test/product-category/pillows/"))
        assertTrue(outcome.replyText!!.contains("طبية"))
        assertEquals(ReplyQualityGrade.EXCELLENT, outcome.qualityReport?.grade)
    }

    @Test
    fun `parent to child WhatsApp narrowing preserves المفروشات active_context and narrows to المخدات`() = runBlocking {
        var knowledgeCount = 0
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر الراحة","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> {
                    knowledgeCount++
                    if (knowledgeCount == 1) {
                        HttpTransport.Result.Success(
                            """
                            {
                              "ok": true,
                              "store_name": "متجر الراحة",
                              "intent": "CATEGORY_BROWSE",
                              "category_id": 60,
                              "category_name": "المفروشات",
                              "category_url": "https://store.example.test/product-category/bedding/",
                              "category_path": "المفروشات",
                              "category_level": 1,
                              "has_verified_data": true,
                              "active_context": {
                                "category_id": 60,
                                "category_name": "المفروشات",
                                "category_url": "https://store.example.test/product-category/bedding/",
                                "category_path": "المفروشات",
                                "category_level": 1,
                                "product_type": "مفروشات",
                                "domain": "bedding"
                              },
                              "items": [],
                              "suggested_reply": "تفضل قسم المفروشات: https://store.example.test/product-category/bedding/\nهل تفضل المخدات أم الشراشف؟"
                            }
                            """.trimIndent(),
                            200,
                            10L
                        )
                    } else {
                        HttpTransport.Result.Success(
                            """
                            {
                              "ok": true,
                              "store_name": "متجر الراحة",
                              "intent": "CATEGORY_BROWSE",
                              "category_id": 61,
                              "category_name": "المخدات",
                              "category_url": "https://store.example.test/product-category/pillows/",
                              "parent_category_id": 60,
                              "parent_category_name": "المفروشات",
                              "category_path": "المفروشات > المخدات",
                              "category_level": 2,
                              "has_verified_data": true,
                              "active_context": {
                                "category_id": 61,
                                "category_name": "المخدات",
                                "category_url": "https://store.example.test/product-category/pillows/",
                                "parent_category_id": 60,
                                "parent_category_name": "المفروشات",
                                "category_path": "المفروشات > المخدات",
                                "category_level": 2,
                                "product_type": "مخدة",
                                "domain": "bedding"
                              },
                              "items": [],
                              "suggested_reply": "تفضل قسم المخدات ضمن المفروشات: https://store.example.test/product-category/pillows/\nهل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟"
                            }
                            """.trimIndent(),
                            200,
                            10L
                        )
                    }
                }
                else -> {
                    geminiTurn++
                    when (geminiTurn) {
                        1 -> geminiDecisionJson("""{"intent":"product_search","confidence":0.94,"needs_store_data":true,"store_query":"مفروشات","store_intent":"product_search","reply":""}""")
                        2 -> geminiDecisionJson("""{"intent":"CATEGORY_BROWSE","confidence":0.95,"reply":"يمكنكم تصفح قسم المفروشات عبر:\nhttps://store.example.test/product-category/bedding/\n\nأي نوع تبحث عنه: مخدات أم شراشف؟"}""")
                        3 -> geminiDecisionJson("""{"intent":"product_search","confidence":0.93,"needs_store_data":true,"store_query":"مخدات","store_intent":"product_search","reply":""}""")
                        else -> geminiDecisionJson("""{"intent":"CATEGORY_BROWSE","confidence":0.96,"reply":"إليك رابط تصنيف المخدات ضمن المفروشات:\nhttps://store.example.test/product-category/pillows/\n\nهل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟"}""")
                    }
                }
            }
        }

        val turn1 = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "خالد",
                phone = "967777300002",
                messageText = "هل عندكم مفروشات؟",
                messageId = "msg-narrow-1"
            )
        )
        assertEquals(60L, turn1.categoryId)
        assertTrue(turn1.replyText!!.contains("https://store.example.test/product-category/bedding/"))

        fakeNowMs += 5_000L
        val turn2 = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "خالد",
                phone = "967777300002",
                messageText = "مخدات",
                messageId = "msg-narrow-2"
            )
        )

        // Verify Android forwarded the parent active_context in the 2nd /knowledge POST body
        val knowledgePosts = transport.calls.filter { it.first.endsWith("/knowledge") }
        assertEquals(2, knowledgePosts.size)
        val req2Json = json.parseToJsonElement(knowledgePosts[1].third!!).jsonObject
        val sentCtx = req2Json["active_context"]!!.jsonObject
        assertEquals("60", sentCtx["category_id"]!!.jsonPrimitive.content)
        assertEquals("المفروشات", sentCtx["category_name"]!!.jsonPrimitive.content)

        // Verify turn2 narrowed to sub-category 61 without repeating turn1's text
        assertEquals(61L, turn2.categoryId)
        assertEquals("المفروشات", turn2.parentCategoryName)
        assertEquals("https://store.example.test/product-category/pillows/", turn2.categoryUrl)
        assertTrue(turn2.replyText!!.contains("https://store.example.test/product-category/pillows/"))
        assertNotEquals(turn1.replyText, turn2.replyText)
    }

    @Test
    fun `clarificationNeeded turns and non-existent categories strip hallucinated URLs and never invent links`() = runBlocking {
        // 1. Ambiguous overlapping categories (clarification_needed = true, category_url = null)
        val ambiguousKnowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "CATEGORY_BROWSE",
            categoryUrl = null,
            clarificationNeeded = true,
            candidateCategories = listOf("مستلزمات السفر", "حقائب السفر"),
            suggestedReply = "يوجد أكثر من قسم قريب من طلبك في المتجر. هل تقصد: مستلزمات السفر أم حقائب السفر؟"
        )
        val parsedClarify = ambiguousKnowledge.toParsedPayload()
        assertEquals(ResponseType.TEXT_MESSAGE, parsedClarify.responseType)
        assertTrue(parsedClarify.clarificationNeeded)
        assertNull(parsedClarify.categoryUrl)

        val hallucinatedClarifyDraft =
            "هل تقصد مستلزمات السفر أم حقائب السفر؟ يمكنك زيارة https://store.example.test/product-category/invented/"
        val groundedClarify = ReplyQualityGuard.polishAndGroundReply(
            candidateReply = hallucinatedClarifyDraft,
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = ambiguousKnowledge,
            parsedPayload = parsedClarify,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = false
        )
        assertFalse(groundedClarify.contains("http"))
        assertFalse(groundedClarify.contains("رابط التصنيف الموثوق"))

        val clarifyAudit = ReplyQualityAuditor.audit(
            replyText = groundedClarify,
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = ambiguousKnowledge,
            parsedPayload = parsedClarify
        )
        assertEquals(ReplyQualityGrade.EXCELLENT, clarifyAudit.grade)

        // 2. Full coordinator flow for non-existent category where synthesis model hallucinates a fake URL
        var geminiStep = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر الراحة","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر الراحة",
                      "intent": "CATEGORY_BROWSE",
                      "category_id": null,
                      "category_name": null,
                      "category_url": null,
                      "items": [],
                      "has_verified_data": false,
                      "suggested_reply": "عذراً، لم أجد تصنيفاً مطابقاً لطلبك في المتجر حالياً. هل تقصد أحد الأقسام المتوفرة مثل: المفروشات، الأحذية أم تبحث عن مواصفات أخرى؟"
                    }
                    """.trimIndent(),
                    200,
                    10L
                )
                else -> {
                    geminiStep++
                    if (geminiStep == 1) {
                        geminiDecisionJson("""{"intent":"product_search","confidence":0.9,"needs_store_data":true,"store_query":"دراجات نارية","store_intent":"product_search","reply":""}""")
                    } else {
                        geminiDecisionJson("""{"intent":"CATEGORY_BROWSE","confidence":0.9,"reply":"يمكنك تصفح الدراجات عبر https://store.example.test/product-category/motorcycles/"}""")
                    }
                }
            }
        }

        val unknownOutcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "سعيد",
                phone = "967777300003",
                messageText = "عندكم دراجات نارية؟",
                messageId = "msg-unknown-1"
            )
        )
        assertNull(unknownOutcome.categoryUrl)
        assertNotNull(unknownOutcome.replyText)
        assertFalse(unknownOutcome.replyText!!.contains("http"))
        assertTrue(unknownOutcome.replyText!!.contains("لم أجد تصنيفاً"))
    }

    @Test
    fun `SmartAdvisorResponseParser extracts hierarchical reply metadata cleanly`() {
        val rawWpReply = """
            {
              "ok": true,
              "intent": "CATEGORY_BROWSE",
              "store_name": "متجر النخبة",
              "category_id": 61,
              "category_name": "المخدات",
              "category_url": "https://store.example.test/product-category/pillows/",
              "parent_category_id": 60,
              "parent_category_name": "المفروشات",
              "category_path": "المفروشات > المخدات",
              "category_level": 2,
              "clarification_needed": false,
              "reply": "تفضل رابط المخدات ضمن المفروشات:\nhttps://store.example.test/product-category/pillows/"
            }
        """.trimIndent()

        val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(rawWpReply)!!
        assertEquals(ResponseType.CATEGORY_LINK, parsed.responseType)
        assertEquals(61L, parsed.categoryId)
        assertEquals("المخدات", parsed.categoryName)
        assertEquals(60L, parsed.parentCategoryId)
        assertEquals("المفروشات", parsed.parentCategoryName)
        assertEquals("المفروشات > المخدات", parsed.categoryPath)
        assertEquals(2, parsed.categoryLevel)
        assertFalse(parsed.clarificationNeeded)
        assertEquals("https://store.example.test/product-category/pillows/", parsed.categoryUrl)

        val parsedAmb = SmartAdvisorResponseParser.parseReplyEndpoint(
            """
            {
              "ok": true,
              "intent": "CATEGORY_BROWSE",
              "clarification_needed": true,
              "category_id": null,
              "category_url": null,
              "reply": "هل تقصد مستلزمات السفر أم حقائب السفر؟"
            }
            """.trimIndent()
        )!!
        assertEquals(ResponseType.TEXT_MESSAGE, parsedAmb.responseType)
        assertTrue(parsedAmb.clarificationNeeded)
        assertNull(parsedAmb.categoryUrl)
        assertFalse(parsedAmb.categoryPath.contains("http"))
    }

    @Test
    fun `synonym category lookup preserves all 3 verified product links and category link under SHORT length setting`() = runBlocking {
        aiSettingsPrefs.save(
            aiSettingsPrefs.current().copy(
                responseLength = ResponseLength.SHORT,
                maxReplyLengthChars = 160
            )
        )
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر الجمال","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر الجمال",
                      "intent": "PRODUCT_SEARCH",
                      "category_id": 92,
                      "category_name": "الحماية من الشمس",
                      "category_url": "https://store.example.test/product-category/sun-protection/",
                      "matched_via_synonym": true,
                      "summary": "لم نجد تصنيفاً باسم واقي شمس مباشرة، وأقرب تصنيف مرادف: الحماية من الشمس",
                      "facts": [
                        "التصنيف المرادف: الحماية من الشمس",
                        "رابط التصنيف الموثوق: https://store.example.test/product-category/sun-protection/"
                      ],
                      "items": [
                        {
                          "id": 921,
                          "name": "كريم الحماية من الشمس SPF 50",
                          "price": "89 ر.س",
                          "url": "https://store.example.test/product/sun-protection-spf50/",
                          "in_stock": true
                        },
                        {
                          "id": 922,
                          "name": "لوشن صن بلوك مقاوم للماء",
                          "price": "110 ر.س",
                          "url": "https://store.example.test/product/waterproof-sunblock/",
                          "in_stock": true
                        },
                        {
                          "id": 923,
                          "name": "واقي شمس خفيف للبشرة الدهنية",
                          "price": "95 ر.س",
                          "url": "https://store.example.test/product/light-sunscreen-gel/",
                          "in_stock": true
                        }
                      ],
                      "has_verified_data": true,
                      "suggested_reply": "إليك منتجات الحماية من الشمس:\nhttps://store.example.test/product/sun-protection-spf50/\nhttps://store.example.test/product/waterproof-sunblock/\nhttps://store.example.test/product/light-sunscreen-gel/\nالتصنيف: https://store.example.test/product-category/sun-protection/"
                    }
                    """.trimIndent(),
                    200,
                    12L
                )
                else -> {
                    geminiTurn++
                    if (geminiTurn == 1) {
                        geminiDecisionJson(
                            """{"intent":"product_search","confidence":0.94,"needs_store_data":true,"store_query":"واقي شمس","store_intent":"product_search","reply":""}"""
                        )
                    } else {
                        // Simulate synthesis model dropping product #2 and #3 links
                        geminiDecisionJson(
                            """{"intent":"PRODUCT_SEARCH","confidence":0.95,"reply":"أقرب قسم مناسب لطلبك هو الحماية من الشمس:\nhttps://store.example.test/product-category/sun-protection/\nوهذا أول منتج:\nhttps://store.example.test/product/sun-protection-spf50/"}"""
                        )
                    }
                }
            }
        }

        val outcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "سارة",
                phone = "967777300010",
                messageText = "أريد واقي شمس",
                messageId = "msg-sunscreen-1"
            )
        )

        val reply = outcome.replyText.orEmpty()
        assertEquals(ResponseType.PRODUCT_LIST, outcome.responseType)
        assertEquals(3, outcome.products.size)
        assertEquals("https://store.example.test/product-category/sun-protection/", outcome.categoryUrl)
        assertTrue("Category URL missing in reply: $reply", reply.contains("https://store.example.test/product-category/sun-protection/"))
        assertTrue("Product 1 URL missing in reply: $reply", reply.contains("https://store.example.test/product/sun-protection-spf50/"))
        assertTrue("Product 2 URL missing in reply: $reply", reply.contains("https://store.example.test/product/waterproof-sunblock/"))
        assertTrue("Product 3 URL missing in reply: $reply", reply.contains("https://store.example.test/product/light-sunscreen-gel/"))
    }

    @Test
    fun `priority 4 synonym product fallback without category link preserves all 3 product links`() = runBlocking {
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر الجمال","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر الجمال",
                      "intent": "PRODUCT_SEARCH",
                      "category_id": null,
                      "category_name": null,
                      "category_url": null,
                      "matched_via_synonym": true,
                      "items": [
                        {
                          "id": 931,
                          "name": "كريم الحماية من الشمس اليومي",
                          "price": "79 ر.س",
                          "url": "https://store.example.test/product/daily-sun-care/",
                          "in_stock": true
                        },
                        {
                          "id": 932,
                          "name": "صن بلوك سائل SPF 50",
                          "price": "99 ر.س",
                          "url": "https://store.example.test/product/fluid-sunblock-50/",
                          "in_stock": true
                        },
                        {
                          "id": 933,
                          "name": "جل Sun Protection للبشرة الحساسة",
                          "price": "88 ر.س",
                          "url": "https://store.example.test/product/sensitive-sunscreen/",
                          "in_stock": true
                        }
                      ],
                      "has_verified_data": true,
                      "suggested_reply": "إليك أقرب منتجات متوفرة:"
                    }
                    """.trimIndent(),
                    200,
                    12L
                )
                else -> {
                    geminiTurn++
                    if (geminiTurn == 1) {
                        geminiDecisionJson(
                            """{"intent":"product_search","confidence":0.9,"needs_store_data":true,"store_query":"واقي شمس","store_intent":"product_search","reply":""}"""
                        )
                    } else {
                        geminiDecisionJson(
                            """{"intent":"PRODUCT_SEARCH","confidence":0.9,"reply":"إليك الخيارات المتوفرة لطلبك:"}"""
                        )
                    }
                }
            }
        }

        val outcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "ريم",
                phone = "967777300011",
                messageText = "عندكم واقي شمس؟",
                messageId = "msg-sunscreen-p4"
            )
        )

        val reply = outcome.replyText.orEmpty()
        assertEquals(ResponseType.PRODUCT_LIST, outcome.responseType)
        assertNull(outcome.categoryUrl)
        assertEquals(3, outcome.products.size)
        assertFalse("Should not invent category URL: $reply", reply.contains("product-category/"))
        assertTrue("Product 1 URL missing: $reply", reply.contains("https://store.example.test/product/daily-sun-care/"))
        assertTrue("Product 2 URL missing: $reply", reply.contains("https://store.example.test/product/fluid-sunblock-50/"))
        assertTrue("Product 3 URL missing: $reply", reply.contains("https://store.example.test/product/sensitive-sunscreen/"))
    }

    @Test
    fun `specific product found via knowledge automatically selects PRODUCT_IMAGE card even without LLM selected_product_id`() = runBlocking {
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر العطور","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر العطور",
                      "intent": "PRODUCT_SEARCH",
                      "selected_product_id": 1001,
                      "exact_product_matched": true,
                      "product_not_found": false,
                      "requested_product_name": "عطر فهرنهايت",
                      "category_id": 101,
                      "category_name": "عطور رجالية",
                      "category_url": "https://store.example.test/product-category/mens-perfumes/",
                      "items": [
                        {
                          "id": 1001,
                          "name": "عطر ديور فهرنهايت او دو تواليت 100مل",
                          "price": "420 ر.س",
                          "image": "https://store.example.test/wp-content/uploads/fahrenheit.jpg",
                          "url": "https://store.example.test/product/dior-fahrenheit-edt/",
                          "short_description": "عطر رجالي كلاسيكي فاخر",
                          "in_stock": true
                        }
                      ],
                      "has_verified_data": true,
                      "suggested_reply": "عطر ديور فهرنهايت متوفر بسعر 420 ر.س"
                    }
                    """.trimIndent(),
                    200,
                    12L
                )
                else -> {
                    geminiTurn++
                    if (geminiTurn == 1) {
                        geminiDecisionJson(
                            """{"intent":"product_search","confidence":0.95,"needs_store_data":true,"store_query":"اشتي عطر فهرنهايت","store_intent":"product_search","reply":""}"""
                        )
                    } else {
                        // LLM omits selected_product_id intentionally to verify backend selected_product_id propagation
                        geminiDecisionJson(
                            """{"intent":"PRODUCT_SEARCH","confidence":0.97,"reply":"تفضل بطاقة عطر ديور فهرنهايت المتوفر لدينا."}"""
                        )
                    }
                }
            }
        }

        val outcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "فهد",
                phone = "967777300020",
                messageText = "اشتي عطر فهرنهايت",
                messageId = "msg-perfume-found"
            )
        )

        assertEquals(ResponseType.PRODUCT_IMAGE, outcome.responseType)
        assertFalse(outcome.productNotFound)
        assertNull(outcome.categoryCard)
        assertNotNull(outcome.productMessage)
        assertEquals(1001L, outcome.productMessage!!.productId)
        assertEquals("https://store.example.test/wp-content/uploads/fahrenheit.jpg", outcome.productMessage!!.imageUrl)
        assertEquals("https://store.example.test/product/dior-fahrenheit-edt/", outcome.productMessage!!.productUrl)
        assertTrue(outcome.replyText.orEmpty().contains("عطر ديور فهرنهايت"))
        assertEquals(ReplyQualityGrade.EXCELLENT, outcome.qualityReport?.grade)
    }

    @Test
    fun `unfound specific product preserves unavailable notice, category URL card, and 3 alternative product links`() = runBlocking {
        aiSettingsPrefs.save(
            aiSettingsPrefs.current().copy(
                responseLength = ResponseLength.SHORT,
                maxReplyLengthChars = 160
            )
        )
        var geminiTurn = 0
        transport.handler = { url, _, _ ->
            when {
                url.endsWith("/capabilities") -> HttpTransport.Result.Success(
                    """{"ok":true,"store_name":"متجر العطور","knowledge":true,"active_context_sync":true}""",
                    200,
                    5L
                )
                url.endsWith("/knowledge") -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "store_name": "متجر العطور",
                      "intent": "PRODUCT_SEARCH",
                      "selected_product_id": null,
                      "exact_product_matched": false,
                      "product_not_found": true,
                      "requested_product_name": "عطر جيفنشي جنتلمان",
                      "category_id": 101,
                      "category_name": "عطور رجالية",
                      "category_url": "https://store.example.test/product-category/mens-perfumes/",
                      "category_card": {
                        "type": "category_card",
                        "category_id": 101,
                        "title": "عطور رجالية",
                        "url": "https://store.example.test/product-category/mens-perfumes/",
                        "image": "https://store.example.test/wp-content/uploads/mens-perfumes.jpg"
                      },
                      "items": [
                        {
                          "id": 1002,
                          "name": "عطر ديور سوفاج او دو بارفان",
                          "price": "460 ر.س",
                          "price_numeric": 460.0,
                          "url": "https://store.example.test/product/dior-sauvage-edp/",
                          "is_alternative": true,
                          "alternative_for": "عطر جيفنشي جنتلمان",
                          "alternative_reasons": ["نفس الفئة", "متوفر بالمخزون"],
                          "in_stock": true
                        },
                        {
                          "id": 1003,
                          "name": "عطر شانيل بلو دي شانيل",
                          "price": "510 ر.س",
                          "price_numeric": 510.0,
                          "url": "https://store.example.test/product/bleu-de-chanel/",
                          "is_alternative": true,
                          "in_stock": true
                        },
                        {
                          "id": 1004,
                          "name": "عطر توم فورد عود وود",
                          "price": "790 ر.س",
                          "price_numeric": 790.0,
                          "url": "https://store.example.test/product/tom-ford-oud-wood/",
                          "is_alternative": true,
                          "in_stock": true
                        }
                      ],
                      "has_verified_data": true,
                      "suggested_reply": "عذراً، «عطر جيفنشي جنتلمان» غير متوفر لدينا حالياً.\n\nhttps://store.example.test/product-category/mens-perfumes/\n\nبدائل متوفرة:\n• عطر ديور سوفاج — https://store.example.test/product/dior-sauvage-edp/\n• عطر شانيل بلو دي شانيل — https://store.example.test/product/bleu-de-chanel/\n• عطر توم فورد عود وود — https://store.example.test/product/tom-ford-oud-wood/"
                    }
                    """.trimIndent(),
                    200,
                    12L
                )
                else -> {
                    geminiTurn++
                    if (geminiTurn == 1) {
                        geminiDecisionJson(
                            """{"intent":"product_search","confidence":0.95,"needs_store_data":true,"store_query":"اشتي عطر جيفنشي جنتلمان","store_intent":"product_search","reply":""}"""
                        )
                    } else {
                        // Simulate synthesis model dropping category link, unavailability notice, and alternative #2/#3
                        geminiDecisionJson(
                            """{"intent":"PRODUCT_SEARCH","confidence":0.95,"reply":"يمكنك تجربة عطر ديور سوفاج:\nhttps://store.example.test/product/dior-sauvage-edp/"}"""
                        )
                    }
                }
            }
        }

        val outcome = coordinator.collaborate(
            SmartCollaborationCoordinator.CollaborationInput(
                packageName = "com.whatsapp",
                senderName = "وليد",
                phone = "967777300021",
                messageText = "اشتي عطر جيفنشي جنتلمان",
                messageId = "msg-perfume-missing"
            )
        )

        val reply = outcome.replyText.orEmpty()
        assertEquals(ResponseType.PRODUCT_LIST, outcome.responseType)
        assertNull(outcome.productMessage)
        assertTrue(outcome.productNotFound)
        assertEquals("عطر جيفنشي جنتلمان", outcome.requestedProductName)
        assertNotNull(outcome.categoryCard)
        assertEquals("عطور رجالية", outcome.categoryCard!!.title)
        assertEquals("https://store.example.test/product-category/mens-perfumes/", outcome.categoryCard!!.url)
        assertEquals("https://store.example.test/wp-content/uploads/mens-perfumes.jpg", outcome.categoryCard!!.imageUrl)
        assertEquals(3, outcome.products.size)
        assertTrue(outcome.products.all { it.isAlternative })
        assertEquals(460.0, outcome.products.first().priceNumeric ?: 0.0, 0.01)
        assertTrue(outcome.products.first().alternativeReasons.contains("نفس الفئة"))
        assertTrue("Unavailability notice missing: $reply", reply.contains("غير متوفر"))
        assertTrue("Category card URL missing: $reply", reply.contains("https://store.example.test/product-category/mens-perfumes/"))
        assertTrue("Alt 1 URL missing: $reply", reply.contains("https://store.example.test/product/dior-sauvage-edp/"))
        assertTrue("Alt 2 URL missing: $reply", reply.contains("https://store.example.test/product/bleu-de-chanel/"))
        assertTrue("Alt 3 URL missing: $reply", reply.contains("https://store.example.test/product/tom-ford-oud-wood/"))
        assertEquals(ReplyQualityGrade.EXCELLENT, outcome.qualityReport?.grade)

        // Also ensure single-alternative product_not_found remains PRODUCT_LIST rather than collapsing to PRODUCT_IMAGE
        val singleAltPayload = SmartAdvisorResponseParser.parseKnowledgeItems(
            itemsJson = """[{"id":1002,"name":"عطر ديور سوفاج","price":"460 ر.س","image":"https://store.example.test/wp-content/uploads/sauvage.jpg","url":"https://store.example.test/product/dior-sauvage-edp/"}]""",
            intent = "PRODUCT_SEARCH",
            summary = "غير متوفر حالياً",
            categoryName = "عطور رجالية",
            categoryUrl = "https://store.example.test/product-category/mens-perfumes/",
            productNotFound = true,
            requestedProductName = "عطر جيفنشي جنتلمان"
        )
        assertEquals(ResponseType.PRODUCT_LIST, singleAltPayload.responseType)
        assertNull(singleAltPayload.selectedProduct)
        assertTrue(singleAltPayload.productNotFound)
        assertNotNull(singleAltPayload.categoryCard)
        assertEquals("عطور رجالية", singleAltPayload.categoryCard!!.title)
    }

    @Test
    fun `category_image populates categoryCard imageUrl, rejects placeholders, and dispatches WhatsApp image card`() = runBlocking {
        val catJson = """
            {
              "ok": true,
              "store_name": "متجر النخبة",
              "intent": "CATEGORY_LINK",
              "category_id": 101,
              "category_name": "عطور رجالية",
              "category_url": "https://store.example.test/product-category/mens-perfumes/",
              "category_image": "https://store.example.test/wp-content/uploads/mens-perfumes-banner.jpg",
              "category_path": "العطور ← عطور رجالية",
              "reply": "تفضل رابط قسم عطور رجالية:\nhttps://store.example.test/product-category/mens-perfumes/"
            }
        """.trimIndent()

        val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(catJson)!!
        assertEquals(ResponseType.CATEGORY_LINK, parsed.responseType)
        assertNull(parsed.selectedProduct)
        assertNotNull(parsed.categoryCard)
        assertEquals(
            "https://store.example.test/wp-content/uploads/mens-perfumes-banner.jpg",
            parsed.categoryCard!!.imageUrl
        )
        assertTrue(parsed.categoryCard!!.canSendAsImage())
        assertTrue(parsed.categoryCard!!.buildCaption("متجر النخبة").contains("عطور رجالية"))

        val placeholderJson = catJson.replace(
            "https://store.example.test/wp-content/uploads/mens-perfumes-banner.jpg",
            "https://store.example.test/wp-content/uploads/woocommerce-placeholder.png"
        )
        val parsedPlaceholder = SmartAdvisorResponseParser.parseReplyEndpoint(placeholderJson)!!
        assertEquals(ResponseType.CATEGORY_LINK, parsedPlaceholder.responseType)
        assertNull(parsedPlaceholder.categoryCard?.imageUrl)
        assertFalse(parsedPlaceholder.categoryCard!!.canSendAsImage())

        // Verify ReplyDispatcher sends custom category image via Accessibility handoff when valid
        val validPngBytes = byteArrayOf(
            0x89.toByte(), 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A,
            0x00, 0x00, 0x00, 0x0D, 0x49, 0x48, 0x44, 0x52,
            0x00, 0x00, 0x00, 0x01, 0x00, 0x00, 0x00, 0x01,
            0x08, 0x02, 0x00, 0x00, 0x00, 0x90.toByte(), 0x77, 0x53, 0xDE.toByte(),
            0x00, 0x00, 0x00, 0x0C, 0x49, 0x44, 0x41, 0x54,
            0x08, 0xD7.toByte(), 0x63, 0xF8.toByte(), 0xFF.toByte(), 0xFF.toByte(), 0x3F, 0x00,
            0x05, 0xFE.toByte(), 0x02, 0xFE.toByte(), 0xDC.toByte(), 0xCC.toByte(), 0x59, 0xE7.toByte(),
            0x00, 0x00, 0x00, 0x00, 0x49, 0x45, 0x4E, 0x44, 0xAE.toByte(), 0x42, 0x60, 0x82.toByte()
        )
        val mockOkHttp = OkHttpClient.Builder()
            .addInterceptor { chain ->
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .header("Content-Type", "image/png")
                    .body(validPngBytes.toResponseBody("image/png".toMediaType()))
                    .build()
            }
            .build()
        val cacheManager = ProductImageCacheManager(context, mockOkHttp)
        val pendingCoord = PendingReplyCoordinator()
        val idempotency = IdempotencyGuard(db.dedupKeyDao())
        val dispatcher = ReplyDispatcher(context, pendingCoord, idempotency, cacheManager)

        val msgKey = IdempotencyGuard.deriveMsgKey("com.whatsapp", "cat-sender-1", "رابط العطور")
        assertTrue(idempotency.tryAcquireReservation(msgKey))
        val pendingIntent = PendingIntent.getActivity(
            context,
            901,
            Intent("com.example.TEST_CAT_CHAT"),
            PendingIntent.FLAG_IMMUTABLE
        )
        var handoffCalls = 0
        val sendOutcome = dispatcher.dispatchCategoryCardReply(
            msgKey = msgKey,
            targetPackage = "com.whatsapp",
            senderName = "فهد",
            categoryCard = parsed.categoryCard,
            captionText = parsed.replyText,
            fallbackTextReply = parsed.replyText,
            storeName = "متجر النخبة",
            replyAction = null,
            contentIntent = pendingIntent,
            useAccessibilityFallback = true,
            contentSendInvoker = { handoffCalls++ }
        )
        assertTrue(sendOutcome is ReplyDispatcher.SendOutcome.Sent)
        assertTrue((sendOutcome as ReplyDispatcher.SendOutcome.Sent).isHandoff)
        assertEquals("Accessibility-CategoryImage", sendOutcome.deliveryMethod)
        assertEquals(1, handoffCalls)
        val queued = pendingCoord.peekValidForPackage("com.whatsapp")
        assertNotNull(queued)
        assertEquals(ResponseType.CATEGORY_LINK, queued!!.responseType)
        assertTrue(queued.requireCaptionBeforeSend)
        assertFalse(queued.imageUri.isNullOrBlank())
        assertTrue(queued.replyText.contains("https://store.example.test/product-category/mens-perfumes/"))
    }
}
