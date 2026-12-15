package com.example

import android.app.Notification
import android.app.PendingIntent
import android.app.RemoteInput
import android.content.Context
import android.content.Intent
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.work.Configuration
import androidx.work.WorkManager
import com.example.data.backup.BackupManager
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ServerConfigEntity
import com.example.data.local.entity.WebhookMode
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationMemoryManager
import com.example.engine.ExternalReplyQualityGuard
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplyQualityGuard
import com.example.engine.UnifiedSmartReplyService
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.FollowUpScheduler
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ReplyQualityRegressionTest {

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsStore: SettingsDataStore
    private lateinit var vault: SecretVault
    private lateinit var saPrefs: SmartAdvisorPrefs
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var repository: AutoMateRepository
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var workManager: WorkManager

    private class FakeServerRepo(initial: ServerConfigEntity?) : ServerConfigRepository {
        private val flow = MutableStateFlow(initial)
        override fun observe(): Flow<ServerConfigEntity?> = flow
        override suspend fun get(): ServerConfigEntity? = flow.value
        override suspend fun save(config: ServerConfigEntity) {
            flow.value = config
        }
    }

    @Before
    fun setUp() = runBlocking {
        context = ApplicationProvider.getApplicationContext()
        db = Room.inMemoryDatabaseBuilder(context, AutoMateDatabase::class.java)
            .allowMainThreadQueries()
            .build()
        settingsStore = SettingsDataStore(context)
        settingsStore.setAutoReplyEnabled(true)
        settingsStore.setDrivingModeEnabled(false)
        settingsStore.setCooldownMinutes(0)
        settingsStore.setReplyDelaySeconds(0)
        settingsStore.setReplyInGroups(false)
        settingsStore.toggleSupportedPackage("com.whatsapp", true)
        settingsStore.toggleSupportedPackage("com.whatsapp.w4b", true)

        vault = SecretVault(
            context,
            context.getSharedPreferences("rqr_vault_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("rqr_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("rqr_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs.save(AiSettingsState(enabled = false))

        repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsStore,
            backupManager = BackupManager(context, Json { ignoreUnknownKeys = true })
        )
        memoryManager = ConversationMemoryManager(db.conversationContextDao(), vault)
        workManager = runCatching { WorkManager.getInstance(context) }.getOrElse {
            WorkManager.initialize(
                context,
                Configuration.Builder().setExecutor { r -> r.run() }.build()
            )
            WorkManager.getInstance(context)
        }
    }

    @After
    fun tearDown() = runBlocking {
        settingsStore.setAutoReplyEnabled(false)
        db.close()
    }

    private fun buildDummyReplyAction(): Notification.Action {
        val remoteInput = RemoteInput.Builder("key_text_reply").setLabel("Reply").build()
        val pi = PendingIntent.getBroadcast(
            context,
            401,
            Intent("com.example.ACTION_REPLY"),
            PendingIntent.FLAG_IMMUTABLE
        )
        return Notification.Action.Builder(0, "Reply", pi)
            .addRemoteInput(remoteInput)
            .build()
    }

    private fun buildPipeline(
        serverConfig: ServerConfigEntity?,
        transport: HttpTransport,
        nowProvider: () -> Long
    ): Pair<NotificationCoordinator, UnifiedSmartReplyService> {
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), nowProvider)
        val pendingCoordinator = PendingReplyCoordinator()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotency)
        val menuManager = MenuReplyManager(db.menuReplyDao(), Json { ignoreUnknownKeys = true })
        val aiEngine = AIReplyEngine(transport, vault)
        val serverRepo = FakeServerRepo(serverConfig)
        val webhookClient = WebhookClient(transport, vault)
        val saClient = SmartAdvisorClient(transport, saPrefs, vault)
        val unifiedService = UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = menuManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            secretVault = vault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = null,
            clockMs = nowProvider
        )
        val autoReplyEngine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoordinator,
            menuReplyManager = menuManager,
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            secretVault = vault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = null,
            injectedUnifiedService = unifiedService,
            clockMs = nowProvider
        )
        val coordinator = NotificationCoordinator(
            autoReplyEngine = autoReplyEngine,
            replyDispatcher = dispatcher,
            repository = repository,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            idempotencyGuard = idempotency,
            rateLimiter = TokenBucketRateLimiter(100, 100, nowProvider),
            workManager = workManager,
            aiSettingsPrefs = aiSettingsPrefs,
            clockMs = nowProvider,
            queueScheduler = null,
            conversationMemoryManager = memoryManager
        )
        return coordinator to unifiedService
    }

    @Test
    fun starter_rules_default_to_disabled_to_avoid_hijacking_external_catalog_queries() = runTest {
        repository.ensureStarterRulesIfEmpty()
        val rules = repository.rulesFlow.first()
        assertEquals(3, rules.size)
        assertTrue(rules.none { it.isEnabled })
    }

    @Test
    fun real_whatsapp_soap_conversation_fixes_all_8_reply_quality_failures() = runTest {
        // Seed legacy enabled starter rules (as existing users have on disk) to ensure Step 5 defers them
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "السلام عليكم, مرحبا, أهلا",
                replyText = "وعليكم السلام ورحمة الله، أهلاً بك! أنا مشغول حالياً وسأرد عليك في أقرب وقت.",
                matchType = MatchType.CONTAINS,
                priority = 10,
                isEnabled = true
            )
        )
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "السعر, بكم, تفاصيل",
                replyText = "أهلاً بك! شكراً لتواصلك، سأزودك بكافة التفاصيل والأسعار فور تفرغي.",
                matchType = MatchType.CONTAINS,
                priority = 5,
                isEnabled = true
            )
        )

        val externalPayloads = mutableListOf<String>()
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                val bodyBuf = okio.Buffer()
                chain.request().body?.writeTo(bodyBuf)
                val reqBody = bodyBuf.readUtf8()
                externalPayloads += reqBody

                val responseJson = when {
                    reqBody.contains("طلبي صابون الورس اليمني") -> """
                        {
                          "intent": "CATEGORY_BROWSE",
                          "category_id": 88,
                          "category_name": "أطباق الصابون",
                          "category_url": "https://www.777736225.com/product-category/home-tools/hardware/soap-dishes/",
                          "category_path": "أدوات منزلية / أطباق الصابون",
                          "category_image": "https://www.777736225.com/wp-content/uploads/dish.jpg",
                          "category_card": {
                            "title": "أطباق الصابون",
                            "subtitle": "أدوات منزلية",
                            "url": "https://www.777736225.com/product-category/home-tools/hardware/soap-dishes/",
                            "image_url": "https://www.777736225.com/wp-content/uploads/dish.jpg"
                          },
                          "reply": "ننصحك بتصفح تصنيف أطباق الصابون:\nhttps://www.777736225.com/product-category/home-tools/hardware/soap-dishes/\n\nأخبرني: هل تبحث عن جهاز أو أداة للمطبخ أم للاستخدام اليومي في المنزل؟"
                        }
                    """.trimIndent()
                    reqBody.contains("السعر") -> """
                        {
                          "intent": "PRODUCT_SEARCH",
                          "reply": "بحثنا لك عن «صابون الورس اليمني - السعر» وما يطابقه في المتجر، وإليك أبرز الخيارات المتوفرة:\n\n• خلاط رقمي SK-277 سوكاني — 6500 ريال\nhttps://www.777736225.com/product/sokany-blender/",
                          "products": [
                            {"id": 501, "name": "خلاط رقمي SK-277 سوكاني", "price": "6500", "url": "https://www.777736225.com/product/sokany-blender/"}
                          ]
                        }
                    """.trimIndent()
                    reqBody.contains("صابون الورس اليمني") && !reqBody.contains("في عندكم") -> """
                        {
                          "reply": "عذراً، لا أستطيع إرسال الصور. ولكن يمكنك زيارة الرابط التالي للحصول على تفاصيل المنتج وصوره"
                        }
                    """.trimIndent()
                    else -> """
                        {
                          "reply": "عذراً، المنتج المطلوب غير متوفر حالياً ضمن متجرنا، وسيتواصل معك فريق المتجر فور توفره."
                        }
                    """.trimIndent()
                }
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(responseJson.toResponseBody())
                    .build()
            }
            .build()

        var nowMs = 1_700_000_000_000L
        val serverConfig = ServerConfigEntity(
            isEnabled = true,
            url = "https://www.777736225.com/wp-json/smart-advisor/v1/whatsapp/reply",
            headersJson = """[{"key":"X-SA-API-Key","valueRef":"test-advisor-key-123","isSecret":false}]""",
            requestFieldsJson = """[{"key":"message","valueTemplate":"{{message}}"}]""",
            webhookMode = WebhookMode.STANDALONE_FALLBACK.name
        )
        val (coordinator, _) = buildPipeline(serverConfig, HttpTransport(client)) { nowMs }
        val sentReplies = mutableListOf<String>()

        suspend fun sendCustomerMessage(id: String, text: String): String {
            nowMs += 5_000L
            val res = coordinator.process(
                NotificationPayload(
                    packageName = "com.whatsapp.w4b",
                    sbnKey = "w4b-$id",
                    notificationId = id,
                    senderName = "+967 738 067 170",
                    rawTitle = "+967 738 067 170",
                    messageText = text,
                    phone = "+967738067170",
                    replyAction = buildDummyReplyAction(),
                    directSendInvoker = { _, r -> sentReplies += r },
                    messageTimestampMs = nowMs
                )
            )
            assertTrue("Message $id should be handled (was ${res.deliveryMethod})", res.isHandled)
            return sentReplies.last()
        }

        // 1. Mixed greeting + product + price + photo question -> MUST NOT hit busy/price starter rule!
        val r1 = sendCustomerMessage(
            "1",
            "ااو\nالو\nسلام عليكم\nفي عندكم صابون الورس اليمني الاصلي وبكم وومكن ترسلي صورته"
        )
        assertFalse(r1.contains("سأزودك بكافة التفاصيل والأسعار فور تفرغي"))
        assertFalse(r1.contains("أنا مشغول حالياً"))
        assertEquals(1, externalPayloads.size)

        // 2. Short acknowledgment "تم" -> MUST NOT search WooCommerce for "تم" or return perfume/watch!
        val externalBeforeTurn2 = externalPayloads.size
        val r2 = sendCustomerMessage("2", "تم")
        assertEquals(externalBeforeTurn2, externalPayloads.size)
        assertTrue(r2.contains("صابون الورس اليمني"))
        assertFalse(r2.contains("عطر"))

        // 3. Semantic category mismatch "أطباق الصابون" -> MUST be blocked, never suggest soap-dishes/kitchenware!
        val r3 = sendCustomerMessage("3", "طلبي صابون الورس اليمني في عندكم")
        assertFalse(r3.contains("أطباق الصابون"))
        assertFalse(r3.contains("soap-dishes"))
        assertFalse(r3.contains("أداة للمطبخ"))
        assertTrue(r3.contains("صابون الورس اليمني"))

        // 4. Contextual price follow-up "بكم سعره" -> MUST NOT hit generic starter rule AND must block unrelated blender search!
        val r4 = sendCustomerMessage("4", "بكم سعره")
        assertFalse(r4.contains("سأزودك بكافة التفاصيل والأسعار فور تفرغي"))
        assertFalse(r4.contains("خلاط"))
        assertTrue(r4.contains("صابون الورس اليمني"))

        // 5. Contextual image follow-up "ارسلي صورته" -> MUST repair linkless "زيارة الرابط التالي" claim!
        val r5 = sendCustomerMessage("5", "ارسلي صورته")
        assertFalse(r5.contains("زيارة الرابط التالي"))
        assertTrue(r5.contains("صابون الورس اليمني"))

        // 6. Restock timing question "طيب متي بيتوفر\nكان عندكم من قبل" -> MUST NOT hit product search!
        val externalBeforeTurn6 = externalPayloads.size
        val r6 = sendCustomerMessage("6", "طيب متي بيتوفر\nكان عندكم من قبل")
        assertEquals(externalBeforeTurn6, externalPayloads.size)
        assertTrue(r6.contains("صابون الورس اليمني"))

        // 7. Availability question "بيتوفر عندكم طيب او لا" -> MUST NOT emit uncategorized category!
        val externalBeforeTurn7 = externalPayloads.size
        val r7 = sendCustomerMessage("7", "بيتوفر عندكم طيب او لا")
        assertEquals(externalBeforeTurn7, externalPayloads.size)
        assertFalse(r7.contains("لا يوجد تصنيف"))
        assertFalse(r7.contains("without-dashtabandi"))

        // 8. Single-word timing "ومتي" -> MUST NOT search "ومتي" & return blender!
        val externalBeforeTurn8 = externalPayloads.size
        val r8 = sendCustomerMessage("8", "ومتي")
        assertEquals(externalBeforeTurn8, externalPayloads.size)
        assertFalse(r8.contains("خلاط"))
        assertTrue(r8.contains("صابون الورس اليمني"))

        // 9. Restock urge "ايوه ضروري توفر صابون" -> MUST NOT suggest moisturizer/face-wash categories!
        val externalBeforeTurn9 = externalPayloads.size
        val r9 = sendCustomerMessage("9", "ايوه ضروري توفر صابون")
        assertEquals(externalBeforeTurn9, externalPayloads.size)
        assertFalse(r9.contains("كريمات ترطيب"))
        assertTrue(r9.contains("صابون الورس اليمني"))

        // 10. Restock notify "بس يتوفر عندكم كلموني" -> MUST confirm notification for active product, never reset to greeting!
        val externalBeforeTurn10 = externalPayloads.size
        val r10 = sendCustomerMessage("10", "بس يتوفر عندكم كلموني")
        assertEquals(externalBeforeTurn10, externalPayloads.size)
        assertFalse(r10.contains("يمكنك ذكر المنتج الذي تبحث عنه"))
        assertTrue(r10.contains("صابون الورس اليمني"))
    }

    @Test
    fun parser_and_guards_block_without_dashtabandi_and_repair_ai_soap_mismatch() {
        val uncategorizedJson = """
            {
              "intent": "CATEGORY_LINK",
              "category_id": 15,
              "category_name": "لا يوجد تصنيف",
              "category_url": "https://www.777736225.com/without-dashtabandi/",
              "reply": "يتوفر لدينا تصنيف لا يوجد تصنيف:\nhttps://www.777736225.com/without-dashtabandi/"
            }
        """.trimIndent()
        val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(uncategorizedJson)!!
        assertEquals("", parsed.categoryName)
        assertNull(parsed.categoryUrl)
        assertNull(parsed.categoryCard)

        val guardedExternal = ExternalReplyQualityGuard.guardExternalPayload(
            userMessage = "بيتوفر عندكم طيب او لا",
            activeProduct = "صابون الورس اليمني",
            followUpKind = ExternalReplyQualityGuard.FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY,
            rawReplyText = parsed.replyText,
            parsedPayload = parsed
        )
        assertFalse(guardedExternal.replyText.contains("لا يوجد تصنيف"))
        assertFalse(guardedExternal.replyText.contains("without-dashtabandi"))
        assertTrue(guardedExternal.suppressedCategoryCard)

        val aiPolished = ReplyQualityGuard.polishAndGroundReplyDetailed(
            candidateReply = "ننصحك بتصفح أطباق الصابون:\nhttps://www.777736225.com/product-category/home-tools/hardware/soap-dishes/",
            saIntent = "CATEGORY_BROWSE",
            verifiedStoreDataUsed = false,
            verifiedKnowledge = null,
            parsedPayload = null,
            webhookDataSnippet = "",
            anomalies = emptyList(),
            containsEphemeralLink = false,
            userMessage = "في عندكم صابون الورس اليمني"
        )
        assertFalse(aiPolished.text.contains("أطباق الصابون"))
        assertFalse(aiPolished.text.contains("soap-dishes"))
        assertTrue(aiPolished.appliedRepairs.contains("blocked_soap_dish_mismatch"))
    }
}
