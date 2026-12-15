package com.example

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.view.accessibility.AccessibilityNodeInfo
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.LayoutDirection
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.work.Configuration
import androidx.work.WorkManager
import com.example.data.backup.BackupManager
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.DedupKeyEntity
import com.example.data.local.entity.ServerConfigEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ResponseLength
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepositoryImpl
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationMemoryManager
import com.example.engine.IdempotencyGuard
import com.example.engine.ImageDeliveryState
import com.example.engine.IncomingNotificationMessage
import com.example.engine.LocalOutcome
import com.example.engine.MenuReplyManager
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ProductMessage
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplySourceCategory
import com.example.engine.ResponseType
import com.example.engine.SmartCollaborationCoordinator
import com.example.engine.UnifiedReplyTester
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.service.AutoReplyAccessibilityService
import com.example.ui.components.BidiDisplayFormatter
import com.example.ui.screens.TestReplyContent
import com.example.ui.theme.AutoMateTheme
import com.example.ui.viewmodel.TestChatMessage
import com.example.ui.viewmodel.TestReplyUiState
import com.example.worker.FollowUpScheduler
import com.example.worker.MemoryOutboxCoordinator
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows
import org.robolectric.annotation.Config
import java.io.File
import java.util.Base64
import java.util.concurrent.atomic.AtomicInteger

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class ProductOrchestratorE2ETest {

    @get:Rule
    val composeRule = createComposeRule()

    private class ScriptedTransport(
        var handler: suspend (url: String, method: String, body: String?) -> Result
    ) : HttpTransport() {
        data class Call(val url: String, val method: String, val body: String?)

        val calls = mutableListOf<Call>()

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
            calls += Call(url, method, body)
            return handler(url, method, body)
        }
    }

    private class MediaFlowTracker {
        val attachClicks = AtomicInteger(0)
        val galleryClicks = AtomicInteger(0)
        val thumbClicks = mutableListOf<Int>()
        val captionWrites = mutableListOf<String>()
        val sendClicks = AtomicInteger(0)
        val captionsBeforeSend = mutableListOf<Boolean>()
    }

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsDataStore: SettingsDataStore
    private lateinit var repository: AutoMateRepository
    private lateinit var serverRepo: ServerConfigRepositoryImpl
    private lateinit var menuReplyManager: MenuReplyManager
    private lateinit var secretVault: SecretVault
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var smartAdvisorPrefs: SmartAdvisorPrefs
    private lateinit var workManager: WorkManager
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var pendingCoordinator: PendingReplyCoordinator
    private lateinit var idempotencyGuard: IdempotencyGuard

    private val json = Json { ignoreUnknownKeys = true }
    private var fakeNowMs = 1_765_000_000_000L

    @Before
    fun setUp() = runBlocking {
        context = ApplicationProvider.getApplicationContext()
        db = Room.inMemoryDatabaseBuilder(context, AutoMateDatabase::class.java)
            .allowMainThreadQueries()
            .build()
        settingsDataStore = SettingsDataStore(context)
        settingsDataStore.setAutoReplyEnabled(true)
        settingsDataStore.setDrivingModeEnabled(false)
        settingsDataStore.setReplyDelaySeconds(0)
        settingsDataStore.setCooldownMinutes(0)
        settingsDataStore.setReplyInGroups(false)
        settingsDataStore.setUseAccessibilityFallback(true)
        settingsDataStore.toggleSupportedPackage("com.whatsapp", true)
        settingsDataStore.toggleSupportedPackage("org.telegram.messenger", true)

        workManager = runCatching { WorkManager.getInstance(context) }.getOrElse {
            WorkManager.initialize(
                context,
                Configuration.Builder().setExecutor { r -> r.run() }.build()
            )
            WorkManager.getInstance(context)
        }

        val suffix = System.nanoTime()
        secretVault = SecretVault(
            context,
            context.getSharedPreferences("e2e_vault_$suffix", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("e2e_ai_$suffix", Context.MODE_PRIVATE)
        )
        smartAdvisorPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("e2e_sa_$suffix", Context.MODE_PRIVATE)
        )
        repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsDataStore,
            backupManager = BackupManager(context, json)
        )
        serverRepo = ServerConfigRepositoryImpl(db.serverConfigDao())
        menuReplyManager = MenuReplyManager(db.menuReplyDao(), json)
        memoryManager = ConversationMemoryManager(db.conversationContextDao(), secretVault, clockMs = { fakeNowMs })
        pendingCoordinator = PendingReplyCoordinator(clockMs = { fakeNowMs })
        idempotencyGuard = IdempotencyGuard(db.dedupKeyDao(), clockMs = { fakeNowMs })
    }

    @After
    fun tearDown() = runBlocking {
        settingsDataStore.setAutoReplyEnabled(false)
        db.close()
    }

    @Test
    fun `native OpenAI tool calling searches WooCommerce, promotes gallery images, keeps AI wording, and returns multi-product cards`() = runTest {
        var aiRound = 0
        val aiBodies = mutableListOf<String>()
        val wpBodies = mutableListOf<String>()

        val transport = ScriptedTransport { url, _, body ->
            when {
                url.contains("capabilities") -> HttpTransport.Result.Success(
                    code = 200,
                    ms = 5L,
                    body = """
                        {
                          "ok": true,
                          "store_name": "متجر النخبة",
                          "capabilities": {
                            "knowledge": true,
                            "native_tool_calling": true,
                            "multi_product_images": true
                          }
                        }
                    """.trimIndent()
                )
                url.contains("knowledge") -> {
                    wpBodies += body.orEmpty()
                    HttpTransport.Result.Success(
                        code = 200,
                        ms = 12L,
                        body = """
                            {
                              "ok": true,
                              "store_name": "متجر النخبة",
                              "intent": "PRODUCT_SEARCH",
                              "has_verified_data": true,
                              "summary": "يتوفر عطر فهرنهايت وعطر سوفاج في متجر النخبة.",
                              "items": [
                                {
                                  "id": 401,
                                  "name": "عطر ديور فهرنهايت 100مل",
                                  "price": "420",
                                  "currency": "ر.س",
                                  "short_description": "ثبات عالي وفوحان كلاسيكي",
                                  "url": "https://www.777736225.com/product/fahrenheit/",
                                  "image": "https://www.777736225.com/wp-content/uploads/woocommerce-placeholder.png",
                                  "images": [
                                    "https://www.777736225.com/wp-content/uploads/woocommerce-placeholder.png",
                                    "https://www.777736225.com/wp-content/uploads/fahrenheit-bottle.jpg",
                                    "https://www.777736225.com/wp-content/uploads/fahrenheit-box.jpg"
                                  ]
                                },
                                {
                                  "id": 402,
                                  "name": "عطر ديور سوفاج 100مل",
                                  "price": "460",
                                  "currency": "ر.س",
                                  "short_description": "عطر رجالي فواح حديث",
                                  "url": "https://www.777736225.com/product/sauvage/",
                                  "image": "https://www.777736225.com/wp-content/uploads/sauvage-main.jpg",
                                  "images": [
                                    "https://www.777736225.com/wp-content/uploads/sauvage-main.jpg"
                                  ]
                                }
                              ]
                            }
                        """.trimIndent()
                    )
                }
                url.contains("chat/completions") -> {
                    aiBodies += body.orEmpty()
                    aiRound++
                    if (aiRound == 1) {
                        // LLM returns native tool_calls with null content
                        HttpTransport.Result.Success(
                            code = 200,
                            ms = 18L,
                            body = """
                                {
                                  "choices": [
                                    {
                                      "message": {
                                        "role": "assistant",
                                        "content": null,
                                        "tool_calls": [
                                          {
                                            "id": "call_wc_001",
                                            "type": "function",
                                            "function": {
                                              "name": "search_products",
                                              "arguments": "{\"query\":\"عطر ديور فهرنهايت\",\"limit\":5}"
                                            }
                                          }
                                        ]
                                      }
                                    }
                                  ]
                                }
                            """.trimIndent()
                        )
                    } else {
                        // LLM composes custom AI Orchestrator wording referencing both products
                        HttpTransport.Result.Success(
                            code = 200,
                            ms = 22L,
                            body = """
                                {
                                  "choices": [
                                    {
                                      "message": {
                                        "role": "assistant",
                                        "content": "أهلاً بك يا غالي! هذه أفضل خيارات ديور المتوفرة لدينا حالياً مع صورها وأسعارها:\n1) عطر ديور فهرنهايت 100مل — 420 ر.س (https://www.777736225.com/product/fahrenheit/)\n2) عطر ديور سوفاج 100مل — 460 ر.س (https://www.777736225.com/product/sauvage/)"
                                      }
                                    }
                                  ]
                                }
                            """.trimIndent()
                        )
                    }
                }
                else -> HttpTransport.Result.Failure("unexpected $url", 404)
            }
        }

        secretVault.put(AiSettingsPrefs.KEY_REF_NEW_API, "sk-newapi-live")
        secretVault.put("sa_e2e", "sa-secret-e2e")
        smartAdvisorPrefs.saveCredentials(
            baseUrl = "https://www.777736225.com/wp-json/smart-advisor/v1/whatsapp/reply",
            apiKeyRef = "sa_e2e",
            enabled = true
        )
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = true,
                provider = AIReplyEngine.Provider.NEW_API,
                primaryBaseUrl = "https://gateway.example.com/v1",
                model = "gpt-4o-mini",
                fallbackEnabled = true,
                ollamaBaseUrl = "http://127.0.0.1:11434",
                ollamaModel = "qwen2.5:7b",
                useKeywordRules = false,
                saCollaborationEnabled = true,
                responseLength = ResponseLength.DETAILED
            )
        )

        val saClient = SmartAdvisorClient(transport, smartAdvisorPrefs, secretVault)
        val aiEngine = AIReplyEngine(transport, secretVault)
        val outbox = MemoryOutboxCoordinator(db.memoryOutboxDao(), saClient, memoryManager, secretVault, null)
        val collab = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = outbox,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = WebhookClient(transport, secretVault),
            clockMs = { fakeNowMs }
        )
        val tester = UnifiedReplyTester(
            repository = repository,
            menuReplyManager = menuReplyManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = WebhookClient(transport, secretVault),
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            clockMs = { fakeNowMs }
        )

        val result = tester.evaluate("اشتي عطر ديور فهرنهايت وصورته")

        assertTrue(result.matched)
        assertEquals(2, aiBodies.size)
        assertEquals(1, wpBodies.size)

        // Verify Round 1 sent real OpenAI tools schema + tool_choice=auto
        val req1 = json.parseToJsonElement(aiBodies[0]).jsonObject
        val toolsArray = req1["tools"]!!.jsonArray
        val toolNames = toolsArray.map { it.jsonObject["function"]!!.jsonObject["name"]!!.jsonPrimitive.content }
        assertTrue(toolNames.containsAll(listOf("search_products", "get_product_details", "get_product_images", "compare_products", "browse_categories", "get_offers", "get_store_info")))
        assertEquals("auto", req1["tool_choice"]?.jsonPrimitive?.content)

        // Verify Round 2 sent assistant(tool_calls) + role=tool with matching tool_call_id & verified product data
        val req2 = json.parseToJsonElement(aiBodies[1]).jsonObject
        val messages2 = req2["messages"]!!.jsonArray
        val toolMsg = messages2.first { it.jsonObject["role"]?.jsonPrimitive?.content == "tool" }.jsonObject
        assertEquals("call_wc_001", toolMsg["tool_call_id"]?.jsonPrimitive?.content)
        val toolContent = toolMsg["content"]?.jsonPrimitive?.content.orEmpty()
        assertTrue(toolContent.contains("fahrenheit-bottle.jpg"))
        assertTrue(toolContent.contains("sauvage-main.jpg"))
        assertFalse(toolContent.contains("woocommerce-placeholder.png"))

        // Verify WP request used tool_name + limit
        assertTrue(wpBodies[0].contains("search_products"))

        // Rule 6: AI Orchestrator wording retained — NOT overwritten by buildCaption()!
        assertTrue(result.replyText.contains("أهلاً بك يا غالي! هذه أفضل خيارات ديور المتوفرة لدينا حالياً"))
        assertFalse(result.replyText.startsWith("متجر النخبة - عطر ديور فهرنهايت"))

        // Rule 7: Multi-product display with valid promoted gallery images, prices, and links!
        assertEquals(2, result.products.size)
        assertEquals(
            "https://www.777736225.com/wp-content/uploads/fahrenheit-bottle.jpg",
            result.products[0].imageUrl
        )
        assertEquals(
            listOf(
                "https://www.777736225.com/wp-content/uploads/fahrenheit-bottle.jpg",
                "https://www.777736225.com/wp-content/uploads/fahrenheit-box.jpg"
            ),
            result.products[0].galleryImageUrls
        )
        assertEquals(
            listOf(
                "https://www.777736225.com/wp-content/uploads/fahrenheit-bottle.jpg",
                "https://www.777736225.com/wp-content/uploads/sauvage-main.jpg"
            ),
            result.imageUris
        )
        assertEquals(listOf("search_products"), result.invokedTools)
    }

    @Test
    fun `Ollama Qwen fallback handles native OpenAI tool calling and delivers multi-product WhatsApp images via Accessibility`() = runTest {
        var ollamaRound = 0
        val calledUrls = mutableListOf<String>()

        val transport = ScriptedTransport { url, _, _ ->
            calledUrls += url
            when {
                url.contains("gateway.example.com") -> {
                    // Simulate NewAPI Gateway failure so Ollama/Qwen takes over cleanly
                    HttpTransport.Result.Failure("NewAPI gateway unavailable", 503)
                }
                url.contains("ollama.example.com") -> {
                    ollamaRound++
                    if (ollamaRound == 1) {
                        HttpTransport.Result.Success(
                            code = 200,
                            ms = 14L,
                            body = """
                                {
                                  "message": {
                                    "role": "assistant",
                                    "content": "",
                                    "tool_calls": [
                                      {
                                        "id": "call_qwen_1",
                                        "type": "function",
                                        "function": {
                                          "name": "search_products",
                                          "arguments": {"query":"ساعة","limit":4}
                                        }
                                      }
                                    ]
                                  }
                                }
                            """.trimIndent()
                        )
                    } else {
                        HttpTransport.Result.Success(
                            code = 200,
                            ms = 16L,
                            body = """
                                {
                                  "message": {
                                    "role": "assistant",
                                    "content": "إليك الساعات المتوفرة لدينا:\n• ساعة كلاسيك — 250 ر.س (https://www.777736225.com/product/watch-1/)\n• ساعة سبورت — 310 ر.س (https://www.777736225.com/product/watch-2/)"
                                  }
                                }
                            """.trimIndent()
                        )
                    }
                }
                url.contains("capabilities") -> HttpTransport.Result.Success(
                    code = 200,
                    ms = 5L,
                    body = """{"ok":true,"store_name":"متجر النخبة","capabilities":{"knowledge":true,"native_tool_calling":true}}"""
                )
                url.contains("knowledge") -> HttpTransport.Result.Success(
                    code = 200,
                    ms = 10L,
                    body = """
                        {
                          "ok": true,
                          "store_name": "متجر النخبة",
                          "intent": "PRODUCT_SEARCH",
                          "has_verified_data": true,
                          "items": [
                            {
                              "id": 601,
                              "name": "ساعة كلاسيك",
                              "price": "250",
                              "currency": "ر.س",
                              "url": "https://www.777736225.com/product/watch-1/",
                              "image": "https://www.777736225.com/wp-content/uploads/watch-1.png"
                            },
                            {
                              "id": 602,
                              "name": "ساعة سبورت",
                              "price": "310",
                              "currency": "ر.س",
                              "url": "https://www.777736225.com/product/watch-2/",
                              "image": "https://www.777736225.com/wp-content/uploads/watch-2.png"
                            }
                          ]
                        }
                    """.trimIndent()
                )
                else -> HttpTransport.Result.Failure("unexpected", 404)
            }
        }

        secretVault.put(AiSettingsPrefs.KEY_REF_NEW_API, "sk-newapi-down")
        secretVault.put("sa_wa_e2e", "sa-secret")
        smartAdvisorPrefs.saveCredentials(
            baseUrl = "https://www.777736225.com/wp-json/smart-advisor/v1/whatsapp/reply",
            apiKeyRef = "sa_wa_e2e",
            enabled = true
        )
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = true,
                provider = AIReplyEngine.Provider.NEW_API,
                primaryBaseUrl = "https://gateway.example.com/v1",
                model = "gpt-4o-mini",
                fallbackEnabled = true,
                ollamaBaseUrl = "https://ollama.example.com",
                ollamaModel = "qwen2.5:7b",
                useKeywordRules = false,
                saCollaborationEnabled = true
            )
        )

        val cacheManager = buildMockImageCacheManager()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotencyGuard, cacheManager)
        val saClient = SmartAdvisorClient(transport, smartAdvisorPrefs, secretVault)
        val aiEngine = AIReplyEngine(transport, secretVault)
        val outbox = MemoryOutboxCoordinator(db.memoryOutboxDao(), saClient, memoryManager, secretVault, null)
        val collab = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = outbox,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = WebhookClient(transport, secretVault),
            clockMs = { fakeNowMs }
        )
        val engine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoordinator,
            menuReplyManager = menuReplyManager,
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            secretVault = secretVault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            clockMs = { fakeNowMs }
        )

        val msgKey = IdempotencyGuard.deriveMsgKey("com.whatsapp", "e2e-wa-1", "أريد ساعات رجالية")
        assertTrue(idempotencyGuard.tryAcquireReservation(msgKey))

        val outcome = engine.processIncomingMessage(
            IncomingNotificationMessage(
                packageName = "com.whatsapp",
                senderName = "خالد",
                messageText = "أريد ساعات رجالية",
                isGroup = false,
                replyAction = null,
                contentIntent = dummyPendingIntent(),
                receivedAtMs = fakeNowMs,
                msgKey = msgKey,
                contentSendInvoker = {}
            )
        )

        assertTrue(outcome is LocalOutcome.Handled)
        assertEquals("Accessibility-ProductImages", (outcome as LocalOutcome.Handled).deliveryMethod)
        assertTrue(calledUrls.any { it.contains("ollama.example.com") })

        val pending = pendingCoordinator.peekValidForPackage("com.whatsapp")
        assertNotNull(pending)
        // Rule 6: Primary caption holds AI Orchestrator wording!
        assertTrue(pending!!.replyText.contains("إليك الساعات المتوفرة لدينا"))
        // Rule 7: Second product image staged in additionalMediaItems
        assertEquals(1, pending.additionalMediaItems.size)
        assertTrue(pending.additionalMediaItems[0].caption.contains("ساعة سبورت"))

        // Accessibility executes multi-product WhatsApp delivery cleanly
        val service = Robolectric.setupService(AutoReplyAccessibilityService::class.java)
        val tracker = MediaFlowTracker()
        val trees = buildWhatsAppMultiImageTrees("خالد", tracker)
        var step = 0
        val delivered = service.handleEventInternal(
            eventPackage = "com.whatsapp",
            rootNode = trees.first(),
            coordinatorOverride = pendingCoordinator,
            idempotencyGuardOverride = idempotencyGuard,
            memoryManagerOverride = memoryManager,
            cacheManagerOverride = cacheManager,
            stepDelayMs = 0L,
            postSendVerifyDelayMs = 0L,
            rootProvider = {
                step++
                trees.getOrElse(step) { trees.last() }
            }
        )

        assertTrue(delivered)
        assertEquals(2, tracker.attachClicks.get())
        assertEquals(2, tracker.galleryClicks.get())
        assertEquals(listOf(0, 1), tracker.thumbClicks)
        assertEquals(2, tracker.sendClicks.get())
        assertTrue(tracker.captionWrites[0].contains("إليك الساعات المتوفرة لدينا"))
        assertTrue(tracker.captionWrites[1].contains("ساعة سبورت"))
        assertTrue(tracker.captionsBeforeSend.all { it })
        assertEquals(ImageDeliveryState.SENT, pendingCoordinator.getDeliveryState(msgKey))
        assertEquals(DedupKeyEntity.STATE_COMPLETED, db.dedupKeyDao().getByKey(msgKey)?.state)
    }

    @Test
    fun `Telegram product image flow delivers multi-product images via direct attach sheet and enforces DELIVERY_UNKNOWN idempotency`() = runTest {
        val cacheManager = buildMockImageCacheManager()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotencyGuard, cacheManager)

        val prod1 = ProductMessage(
            productId = 701L,
            storeName = "متجر النخبة",
            imageUrl = "https://www.777736225.com/wp-content/uploads/tg-1.png",
            productName = "نظارة شمسية أولى",
            price = "180",
            currency = "ر.س",
            productUrl = "https://www.777736225.com/product/tg-1/"
        )
        val prod2 = ProductMessage(
            productId = 702L,
            storeName = "متجر النخبة",
            imageUrl = "https://www.777736225.com/wp-content/uploads/tg-2.png",
            productName = "نظارة شمسية ثانية",
            price = "210",
            currency = "ر.س",
            productUrl = "https://www.777736225.com/product/tg-2/"
        )

        val tgKey = IdempotencyGuard.deriveMsgKey("org.telegram.messenger", "tg-1", "صور النظارات")
        assertTrue(idempotencyGuard.tryAcquireReservation(tgKey))

        val dispatchOutcome = dispatcher.dispatchProductReply(
            msgKey = tgKey,
            targetPackage = "org.telegram.messenger",
            senderName = "سالم",
            responseType = ResponseType.PRODUCT_LIST,
            productMessage = prod1,
            fallbackTextReply = "خيارات النظارات المتوفرة",
            replyAction = null,
            contentIntent = dummyPendingIntent(),
            useAccessibilityFallback = true,
            contentSendInvoker = {},
            captionTextOverride = "إليك النظارتين المتوفرتين لدينا اليوم 👇",
            additionalProducts = listOf(prod2)
        )
        assertTrue(dispatchOutcome is ReplyDispatcher.SendOutcome.Sent)

        // Telegram accessibility UI: ActionBar without viewId + attach opens direct photo grid + Add a caption hint
        val service = Robolectric.setupService(AutoReplyAccessibilityService::class.java)
        val tracker = MediaFlowTracker()
        val tgTrees = buildTelegramDirectSheetTrees("سالم", tracker)
        var tgStep = 0
        val tgDelivered = service.handleEventInternal(
            eventPackage = "org.telegram.messenger",
            rootNode = tgTrees.first(),
            coordinatorOverride = pendingCoordinator,
            idempotencyGuardOverride = idempotencyGuard,
            memoryManagerOverride = memoryManager,
            cacheManagerOverride = cacheManager,
            stepDelayMs = 0L,
            postSendVerifyDelayMs = 0L,
            rootProvider = {
                tgStep++
                tgTrees.getOrElse(tgStep) { tgTrees.last() }
            }
        )

        assertTrue(tgDelivered)
        assertEquals(2, tracker.attachClicks.get())
        assertEquals(0, tracker.galleryClicks.get()) // Telegram skips separate Gallery step!
        assertEquals(listOf(0, 1), tracker.thumbClicks)
        assertEquals(2, tracker.sendClicks.get())
        assertTrue(tracker.captionWrites[0].contains("إليك النظارتين المتوفرتين لدينا اليوم"))
        assertTrue(tracker.captionWrites[1].contains("نظارة شمسية ثانية"))
        assertEquals(ImageDeliveryState.SENT, pendingCoordinator.getDeliveryState(tgKey))
        assertEquals(DedupKeyEntity.STATE_COMPLETED, db.dedupKeyDao().getByKey(tgKey)?.state)

        // Verify DELIVERY_UNKNOWN blocks retries cleanly on Telegram too
        val unkKey = IdempotencyGuard.deriveMsgKey("org.telegram.messenger", "tg-unk", "نظارة")
        assertTrue(idempotencyGuard.tryAcquireReservation(unkKey))
        idempotencyGuard.markDeliveryUnknown(unkKey)
        val blockedOutcome = dispatcher.dispatchProductReply(
            msgKey = unkKey,
            targetPackage = "org.telegram.messenger",
            senderName = "سالم",
            responseType = ResponseType.PRODUCT_IMAGE,
            productMessage = prod1,
            fallbackTextReply = prod1.buildTextFallbackReply(),
            replyAction = null,
            contentIntent = dummyPendingIntent(),
            useAccessibilityFallback = true
        )
        assertTrue(blockedOutcome is ReplyDispatcher.SendOutcome.DeliveryUnknown)
    }

    @Test
    fun `Unified Chat UI renders multi-product cards with prices and links alongside primary product`() {
        val products = listOf(
            ProductMessage(
                productId = 801L,
                storeName = "متجر النخبة",
                imageUrl = "https://www.777736225.com/wp-content/uploads/p1.jpg",
                productName = "عطر خشب الصندل",
                price = "280",
                currency = "ر.س",
                productUrl = "https://www.777736225.com/product/sandalwood/"
            ),
            ProductMessage(
                productId = 802L,
                storeName = "متجر النخبة",
                imageUrl = "https://www.777736225.com/wp-content/uploads/p2.jpg",
                productName = "عطر العنبر الفاخر",
                price = "350",
                currency = "ر.س",
                productUrl = "https://www.777736225.com/product/amber/"
            )
        )

        val message = TestChatMessage(
            text = "هذه العطور المناسبة لطلبك مع الأسعار والروابط:",
            isFromUser = false,
            timestampMs = fakeNowMs,
            sourceLabel = "NewAPI + Smart Advisor",
            sourceCategory = ReplySourceCategory.SMART_ADVISOR,
            responseType = ResponseType.PRODUCT_LIST,
            productMessage = products.first(),
            products = products,
            imageUri = products.first().imageUrl,
            imageUris = products.mapNotNull { it.imageUrl }
        )

        composeRule.setContent {
            AutoMateTheme {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                    TestReplyContent(
                        uiState = TestReplyUiState(messages = listOf(message)),
                        onBack = {},
                        onSendMessage = {},
                        onToggleGroupMode = {},
                        onReset = {}
                    )
                }
            }
        }

        composeRule.onNodeWithTag("alternative_products_section").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_card_0").performScrollTo()
            .assertIsDisplayed()
            .assert(hasAnyDescendant(hasText("عطر خشب الصندل", substring = true)))
            .assert(hasAnyDescendant(hasText(BidiDisplayFormatter.isolateTokensInRtlText("280 ر.س"), substring = true)))
        composeRule.onNodeWithTag("alt_product_open_button_0").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_card_1").performScrollTo()
            .assertIsDisplayed()
            .assert(hasAnyDescendant(hasText("عطر العنبر الفاخر", substring = true)))
            .assert(hasAnyDescendant(hasText(BidiDisplayFormatter.isolateTokensInRtlText("350 ر.س"), substring = true)))
        composeRule.onNodeWithTag("alt_product_open_button_1").performScrollTo().assertIsDisplayed()
    }

    private fun buildWhatsAppMultiImageTrees(senderName: String, tracker: MediaFlowTracker): List<AccessibilityNodeInfo> {
        val pkg = "com.whatsapp"
        fun singleRound(): List<AccessibilityNodeInfo> {
            val chat = makeWhatsAppRoot(pkg, senderName)
            Shadows.shadowOf(chat).addChild(makeAttachNode(pkg, "$pkg:id/input_attach_button", "إرفاق", tracker))

            val sheet = makeWhatsAppRoot(pkg, senderName)
            Shadows.shadowOf(sheet).addChild(AccessibilityNodeInfo.obtain().apply {
                packageName = pkg
                className = "android.widget.TextView"
                text = "المعرض"
                isVisibleToUser = true
                isClickable = true
                Shadows.shadowOf(this).setOnPerformActionListener { action, _ ->
                    if (action == AccessibilityNodeInfo.ACTION_CLICK) tracker.galleryClicks.incrementAndGet()
                    true
                }
            })

            val picker = makeWhatsAppRoot(pkg, senderName)
            repeat(2) { thumbIdx ->
                Shadows.shadowOf(picker).addChild(AccessibilityNodeInfo.obtain().apply {
                    packageName = pkg
                    className = "android.widget.ImageView"
                    viewIdResourceName = "$pkg:id/thumbnail"
                    isVisibleToUser = true
                    isClickable = true
                    Shadows.shadowOf(this).setOnPerformActionListener { action, _ ->
                        if (action == AccessibilityNodeInfo.ACTION_CLICK) tracker.thumbClicks += thumbIdx
                        true
                    }
                })
            }

            val preview = makeWhatsAppRoot(pkg, senderName)
            Shadows.shadowOf(preview).addChild(makeCaptionEdit(pkg, "$pkg:id/caption", null, tracker))
            Shadows.shadowOf(preview).addChild(makeSendNode(pkg, "$pkg:id/send", "إرسال", tracker))
            return listOf(chat, sheet, picker, preview, preview)
        }
        return singleRound() + singleRound()
    }

    private fun buildTelegramDirectSheetTrees(senderName: String, tracker: MediaFlowTracker): List<AccessibilityNodeInfo> {
        val pkg = "org.telegram.messenger"
        fun makeTelegramRoot(): AccessibilityNodeInfo {
            val root = AccessibilityNodeInfo.obtain().apply {
                packageName = pkg
                className = "android.widget.FrameLayout"
                isVisibleToUser = true
            }
            val actionBar = AccessibilityNodeInfo.obtain().apply {
                packageName = pkg
                className = "org.telegram.ui.ActionBar.ActionBar"
                isVisibleToUser = true
            }
            val title = AccessibilityNodeInfo.obtain().apply {
                packageName = pkg
                className = "android.widget.TextView"
                // Telegram ActionBar title often has null viewIdResourceName!
                text = senderName
                isVisibleToUser = true
                isEditable = false
            }
            Shadows.shadowOf(actionBar).addChild(title)
            Shadows.shadowOf(root).addChild(actionBar)
            return root
        }

        fun singleRound(): List<AccessibilityNodeInfo> {
            val chat = makeTelegramRoot()
            Shadows.shadowOf(chat).addChild(makeAttachNode(pkg, null, "Attach media", tracker))

            // Telegram attach opens bottom sheet with photo tiles directly (NO separate Gallery step)
            val bottomSheet = makeTelegramRoot()
            repeat(2) { idx ->
                Shadows.shadowOf(bottomSheet).addChild(AccessibilityNodeInfo.obtain().apply {
                    packageName = pkg
                    className = "android.view.View"
                    contentDescription = "Photo ${idx + 1}"
                    isVisibleToUser = true
                    isClickable = true
                    Shadows.shadowOf(this).setOnPerformActionListener { action, _ ->
                        if (action == AccessibilityNodeInfo.ACTION_CLICK) tracker.thumbClicks += idx
                        true
                    }
                })
            }

            val preview = makeTelegramRoot()
            Shadows.shadowOf(preview).addChild(makeCaptionEdit(pkg, null, "Add a caption...", tracker))
            Shadows.shadowOf(preview).addChild(makeSendNode(pkg, null, "Send", tracker))
            return listOf(chat, bottomSheet, preview, preview)
        }
        return singleRound() + singleRound()
    }

    private fun makeWhatsAppRoot(pkg: String, senderName: String): AccessibilityNodeInfo {
        val root = AccessibilityNodeInfo.obtain().apply {
            packageName = pkg
            className = "android.widget.FrameLayout"
            isVisibleToUser = true
        }
        val title = AccessibilityNodeInfo.obtain().apply {
            packageName = pkg
            className = "android.widget.TextView"
            viewIdResourceName = "$pkg:id/conversation_contact_name"
            text = senderName
            isVisibleToUser = true
            isEditable = false
        }
        Shadows.shadowOf(root).addChild(title)
        return root
    }

    private fun makeAttachNode(
        pkg: String,
        viewId: String?,
        desc: String,
        tracker: MediaFlowTracker
    ): AccessibilityNodeInfo = AccessibilityNodeInfo.obtain().apply {
        packageName = pkg
        className = "android.widget.ImageButton"
        viewIdResourceName = viewId
        contentDescription = desc
        isVisibleToUser = true
        isClickable = true
        Shadows.shadowOf(this).setOnPerformActionListener { action, _ ->
            if (action == AccessibilityNodeInfo.ACTION_CLICK) tracker.attachClicks.incrementAndGet()
            true
        }
    }

    private fun makeCaptionEdit(
        pkg: String,
        viewId: String?,
        hint: String?,
        tracker: MediaFlowTracker
    ): AccessibilityNodeInfo = AccessibilityNodeInfo.obtain().apply {
        packageName = pkg
        className = "android.widget.EditText"
        viewIdResourceName = viewId
        hintText = hint
        isVisibleToUser = true
        isEditable = true
        isFocusable = true
        Shadows.shadowOf(this).setOnPerformActionListener { action, args ->
            if (action == AccessibilityNodeInfo.ACTION_SET_TEXT) {
                tracker.captionWrites += args
                    ?.getCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE)
                    ?.toString()
                    .orEmpty()
            }
            true
        }
    }

    private fun makeSendNode(
        pkg: String,
        viewId: String?,
        desc: String,
        tracker: MediaFlowTracker
    ): AccessibilityNodeInfo = AccessibilityNodeInfo.obtain().apply {
        packageName = pkg
        className = "android.widget.ImageButton"
        viewIdResourceName = viewId
        contentDescription = desc
        isVisibleToUser = true
        isClickable = true
        Shadows.shadowOf(this).setOnPerformActionListener { action, _ ->
            if (action == AccessibilityNodeInfo.ACTION_CLICK) {
                val clickIdx = tracker.sendClicks.incrementAndGet()
                tracker.captionsBeforeSend += (tracker.captionWrites.size >= clickIdx)
            }
            true
        }
    }

    private fun buildMockImageCacheManager(): ProductImageCacheManager {
        val okHttp = OkHttpClient.Builder()
            .addInterceptor { chain ->
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .header("Content-Type", "image/png")
                    .body(VALID_1X1_PNG.toResponseBody("image/png".toMediaType()))
                    .build()
            }
            .build()
        return ProductImageCacheManager(
            context = context,
            okHttpClient = okHttp,
            cacheRootDir = File(context.cacheDir, "e2e_img_cache_${System.nanoTime()}")
        )
    }

    private fun dummyPendingIntent(): PendingIntent = PendingIntent.getActivity(
        context,
        777,
        Intent("com.example.E2E_TEST_INTENT"),
        PendingIntent.FLAG_IMMUTABLE
    )

    companion object {
        private val VALID_1X1_PNG: ByteArray = Base64.getDecoder().decode(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
        )
    }
}
