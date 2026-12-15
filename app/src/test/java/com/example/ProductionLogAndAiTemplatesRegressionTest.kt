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
import com.example.engine.AiReplyTemplateFormatter
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationMemoryManager
import com.example.engine.ExternalReplyQualityGuard
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplySourceCategory
import com.example.engine.SmartCollaborationCoordinator
import com.example.engine.UnifiedSmartReplyService
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.worker.FollowUpScheduler
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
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
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ProductionLogAndAiTemplatesRegressionTest {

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
        settingsStore.toggleSupportedPackage("com.whatsapp.w4b", true)

        vault = SecretVault(
            context,
            context.getSharedPreferences("plat_vault_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("plat_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("plat_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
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
            512,
            Intent("com.example.ACTION_REPLY_TEST"),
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
        val collaborationCoordinator = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiEngine,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = null,
            secretVault = vault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            clockMs = nowProvider
        )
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
            smartCollaborationCoordinator = collaborationCoordinator,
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
            smartCollaborationCoordinator = collaborationCoordinator,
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
    fun ai_settings_prefs_persists_reply_templates_with_safe_default_false() {
        val freshPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("tpl_test_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        assertFalse(freshPrefs.current().replyTemplatesEnabled)

        val updated = freshPrefs.current().copy(
            replyTemplatesEnabled = true,
            selectedGreetingTemplate = "مرحباً بك عميلنا العزيز في متجرنا 🌹",
            selectedClosingTemplate = "يسعدنا دائماً خدمتك، لا تتردد في أي استفسار 🌟",
            greetingTemplates = listOf(
                "مرحباً بك عميلنا العزيز في متجرنا 🌹",
                "تحية مخصصة"
            ),
            closingTemplates = listOf(
                "يسعدنا دائماً خدمتك، لا تتردد في أي استفسار 🌟",
                "خاتمة مخصصة"
            )
        )
        freshPrefs.save(updated)

        val reloaded = freshPrefs.current()
        assertTrue(reloaded.replyTemplatesEnabled)
        assertEquals("مرحباً بك عميلنا العزيز في متجرنا 🌹", reloaded.selectedGreetingTemplate)
        assertEquals("يسعدنا دائماً خدمتك، لا تتردد في أي استفسار 🌟", reloaded.selectedClosingTemplate)
        assertTrue(reloaded.greetingTemplates.contains("تحية مخصصة"))
        assertTrue(reloaded.closingTemplates.contains("خاتمة مخصصة"))
    }

    @Test
    fun reply_template_formatter_deduplicates_and_preserves_verified_urls() {
        val greeting = "أهلاً وسهلاً بك في متجرنا الراقي ✨"
        val closing = "يسعدنا دائماً خدمتك 🌟"
        val disabled = AiSettingsState(
            replyTemplatesEnabled = false,
            selectedGreetingTemplate = greeting,
            selectedClosingTemplate = closing
        )
        val raw = "تفضل رابط قسم العطور:\nhttps://example.com/product-category/perfumes/"
        assertEquals(raw, AiReplyTemplateFormatter.applyTemplates(raw, disabled))

        val enabled = disabled.copy(replyTemplatesEnabled = true)
        val formatted = AiReplyTemplateFormatter.applyTemplates(
            "أهلاً بك! أنا مساعد المتجر من متجر أفتح يا سمسم\n\n$raw",
            enabled
        )
        assertTrue(formatted.startsWith(greeting))
        assertTrue(formatted.endsWith(closing))
        assertTrue(formatted.contains("https://example.com/product-category/perfumes/"))
        assertFalse(formatted.contains("أنا مساعد المتجر من متجر أفتح يا سمسم"))

        val secondPass = AiReplyTemplateFormatter.applyTemplates(formatted, enabled)
        assertEquals(formatted, secondPass)
    }

    @Test
    fun notification_coordinator_suppresses_system_otp_reaction_media_and_alibaba_before_network() = runTest {
        var httpCalls = 0
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                httpCalls++
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body("{}".toResponseBody())
                    .build()
            }
            .build()

        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp-reply",
            apiKeyRef = "tok",
            enabled = true
        )
        val (coordinator, _) = buildPipeline(null, HttpTransport(client)) { 1_700_000_000_000L }

        val noiseCases = listOf(
            "واتساب للأعمال" to "جارٍ التحقق من رسائل جديدة",
            "واتساب للأعمال" to "4 رسائل جديدة",
            "+967 738 067 170" to "257022 is your verification code",
            "أمجد المذحجي 1" to "تفاعل بالرمز ❤️ على رسالتك",
            "+967 772 184 195" to "📷 ‏تم إرسال 1 صورة",
            "+967 772 184 195" to "🎤 رسالة صوتية (0:10)",
            "+967 772 184 195" to "في انتظار هذه الرسالة. قد يستغرق هذا بعض الوقت.",
            "Alibaba.com" to "Your order update is ready"
        )

        noiseCases.forEachIndexed { idx, (sender, msg) ->
            val res = coordinator.process(
                NotificationPayload(
                    packageName = "com.whatsapp.w4b",
                    sbnKey = "noise_$idx",
                    notificationId = "nid_$idx",
                    senderName = sender,
                    rawTitle = sender,
                    messageText = msg,
                    isGroup = false,
                    replyAction = buildDummyReplyAction(),
                    messageTimestampMs = 1_700_000_000_000L + idx * 1000L
                )
            )
            assertEquals(MessageQueueWorker.STATUS_SKIPPED_SELF, res.deliveryMethod)
            assertFalse(res.isHandled)
        }
        assertEquals(0, httpCalls)
    }

    @Test
    fun unified_service_defers_generic_greeting_rule_for_multiline_price_query_and_applies_templates() = runTest {
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "السلام عليكم",
                replyText = "وعليكم السلام ورحمة الله، تفضلوا نحن تحت خدمتكم .",
                matchType = MatchType.CONTAINS,
                priority = 10,
                isEnabled = true
            )
        )

        val customGreeting = "حياكم الله في متجر أفتح يا سمسم 🌹"
        val customClosing = "للطلب المباشر أرسل المقاس المطلوب ✨"
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = false,
                saCollaborationEnabled = false,
                replyTemplatesEnabled = true,
                selectedGreetingTemplate = customGreeting,
                selectedClosingTemplate = customClosing
            )
        )
        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp-reply",
            apiKeyRef = "tok",
            enabled = true
        )

        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                val json = """
                    {
                      "ok": true,
                      "intent": "PRODUCT_SEARCH",
                      "reply": "متوفر لدينا عدة أحذية مميزة:\n• حذاء رياضي كلاسيك — 4500 ر.ي\nhttps://example.com/product/shoe-1/"
                    }
                """.trimIndent()
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(json.toResponseBody())
                    .build()
            }
            .build()

        val (_, unifiedService) = buildPipeline(null, HttpTransport(client)) { 1_700_000_100_000L }

        val decision = unifiedService.resolve(
            UnifiedSmartReplyService.Request(
                packageName = "com.whatsapp.w4b",
                senderName = "+967 770 000 111",
                messageText = "السلام عليكم\nبكم سعر هذة الجزمة عندكم",
                msgKey = "shoe_q_1"
            )
        )

        assertTrue(decision.matched)
        assertFalse(decision.replyText.contains("نحن تحت خدمتكم"))
        assertTrue(decision.replyText.startsWith(customGreeting))
        assertTrue(decision.replyText.endsWith(customClosing))
        assertTrue(decision.replyText.contains("https://example.com/product/shoe-1/"))
    }

    @Test
    fun quality_guard_handles_real_log_acks_addresses_orders_photo_requests_and_chatter() {
        val ack1 = ExternalReplyQualityGuard.evaluatePreExternal("طيب\nشكراً", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.ACKNOWLEDGMENT, ack1.followUpKind)

        val ack2 = ExternalReplyQualityGuard.evaluatePreExternal("👍 طيب اخي", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.ACKNOWLEDGMENT, ack2.followUpKind)

        val addrEval = ExternalReplyQualityGuard.evaluatePreExternal("شارع خولان جوار جسر العمري", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.ADDRESS_OR_DELIVERY_LOCATION, addrEval.followUpKind)
        assertNotNull(addrEval.shortCircuitReply)

        val orderEval = ExternalReplyQualityGuard.evaluatePreExternal("خلاص قد با اخذ نفرين", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.ORDER_SELECTION_CONFIRMATION, orderEval.followUpKind)
        assertNotNull(orderEval.shortCircuitReply)

        val chatterEval = ExternalReplyQualityGuard.evaluatePreExternal("انتبة تغير رئيك", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.UNCLEAR_CHATTER, chatterEval.followUpKind)
        assertNotNull(chatterEval.shortCircuitReply)

        val quiltPhoto = ExternalReplyQualityGuard.evaluatePreExternal("رسل لي صورة الحاف بالطبيعه لو سمحت", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.IMAGE_FOLLOWUP, quiltPhoto.followUpKind)
        val quiltCandidate = ExternalReplyQualityGuard.extractCleanProductCandidate("رسل لي صورة الحاف بالطبيعه لو سمحت")
        assertTrue(quiltCandidate.contains("لحاف") || quiltCandidate.contains("الحاف"))

        val metaAdPhoto = ExternalReplyQualityGuard.evaluatePreExternal("¡Hola! Quiero más información\nممكن صوره على الطبيعه", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.IMAGE_FOLLOWUP, metaAdPhoto.followUpKind)
        assertTrue(ExternalReplyQualityGuard.extractCleanProductCandidate("¡Hola! Quiero más información\nممكن صوره على الطبيعه").isEmpty())

        val parsedFallback = SmartAdvisorResponseParser.parseReplyEndpoint(
            """
                {
                  "intent": "PRODUCT_SEARCH",
                  "reply": "بحثنا لك عن «معرفتك كبيره راح تلقى» وإليك الخيارات المتوفرة:\n• محول طاقة AC/DC 220V — 3500 ر.ي\nhttps://example.com/product/ac-dc/",
                  "products": [
                    {"id": 99, "name": "محول طاقة AC/DC 220V", "price": "3500", "url": "https://example.com/product/ac-dc/"}
                  ]
                }
            """.trimIndent()
        )!!
        val guardRes = ExternalReplyQualityGuard.guardExternalPayload(
            userMessage = "معرفتك كبيره راح تلقى",
            activeProduct = "",
            followUpKind = ExternalReplyQualityGuard.FollowUpKind.UNCLEAR_CHATTER,
            rawReplyText = parsedFallback.replyText,
            parsedPayload = parsedFallback
        )
        assertFalse(guardRes.replyText.contains("محول طاقة"))
        assertTrue(guardRes.suppressedProductCard)
    }

    @Test
    fun conversation_memory_ignores_noise_address_order_and_chatter_turns() = runTest {
        val convKey = "wa:+96777000999"
        memoryManager.recordIncomingUserMessage(
            conversationKey = convKey,
            packageName = "com.whatsapp.w4b",
            isGroup = false,
            displayName = "+967 770 009 99",
            phone = "+96777000999",
            messageText = "بغيت لحاف قطني نفرين",
            contextWindowPairs = 6
        )
        memoryManager.commitAssistantTurnImmediately(
            conversationKey = convKey,
            assistantReply = "تم عرض لحاف قطني نفرين",
            contextWindowPairs = 6,
            productOverride = "لحاف قطني"
        )
        listOf(
            "شارع خولان جوار جسر العمري",
            "🎤 رسالة صوتية (0:10)",
            "خلاص قد با اخذ نفرين",
            "معرفتك كبيره راح تلقى"
        ).forEach { msg ->
            memoryManager.recordIncomingUserMessage(
                conversationKey = convKey,
                packageName = "com.whatsapp.w4b",
                isGroup = false,
                displayName = "+967 770 009 99",
                phone = "+96777000999",
                messageText = msg,
                contextWindowPairs = 6
            )
        }

        val entity = db.conversationContextDao().getByKey(convKey)
        assertNotNull(entity)
        assertEquals("لحاف قطني", entity?.lastProductDiscussed)
    }

    @Test
    fun unknown_intent_suppression_does_not_get_wrapped_with_reply_templates() = runTest {
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = true,
                provider = AIReplyEngine.Provider.OPENAI,
                model = "gpt-4o-mini",
                suppressReplyWhenUnunderstood = true,
                replyTemplatesEnabled = true,
                selectedGreetingTemplate = "أهلاً بك ✨",
                selectedClosingTemplate = "شكراً لتواصلك 🌟"
            )
        )
        val serverConfig = ServerConfigEntity(
            isEnabled = false,
            url = "https://example.com/webhook",
            webhookMode = WebhookMode.STANDALONE_FALLBACK.name
        )
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                val body = """
                    {
                      "choices": [
                        {
                          "message": {
                            "content": "{\"intent\":\"UNKNOWN_INTENT\",\"confidence\":0.15,\"needs_store_data\":false,\"needs_webhook_data\":false,\"reply\":\"\"}"
                          }
                        }
                      ]
                    }
                """.trimIndent()
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(body.toResponseBody())
                    .build()
            }
            .build()
        vault.put(AiSettingsPrefs.apiKeyRefFor(AIReplyEngine.Provider.OPENAI), "sk-test-123")

        val (_, unifiedService) = buildPipeline(serverConfig, HttpTransport(client)) { 1_700_000_200_000L }
        val decision = unifiedService.resolve(
            UnifiedSmartReplyService.Request(
                packageName = "com.whatsapp.w4b",
                senderName = "+967 770 000 222",
                messageText = "اسيت",
                msgKey = "noise_ai_1",
                includeExternalStandalone = false
            )
        )
        assertFalse(decision.matched)
        assertTrue(decision.suppressedByUnknownIntent)
        assertEquals("", decision.replyText)
        assertEquals(ReplySourceCategory.NO_MATCH, decision.sourceCategory)
    }

    @Test
    fun notification_coordinator_suppresses_bank_ivr_progress_meta_privacy_and_punctuation_before_network() = runTest {
        var httpCalls = 0
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                httpCalls++
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body("{}".toResponseBody())
                    .build()
            }
            .build()

        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp/reply",
            apiKeyRef = "tok",
            enabled = true
        )
        val (coordinator, _) = buildPipeline(null, HttpTransport(client)) { 1_700_000_300_000L }

        val suppressedCases = listOf(
            "KuraimiIMB" to "الرجاء إدخال رقم السؤال من الخيارات أدناه:\n1. كيفية تفعيل حسابي عبر الصراف الآلي\n2. كيفية التسجيل عبر الإنترنت باستخدام بطاقة الصراف الآلي",
            "KuraimiIMB" to "عزيزي العميل الإدخال غير صالح. يرجى المحاولة مرة أخرى.",
            "واتساب للأعمال" to "جارٍ حذف الدردشة المحددة...",
            "واتساب للأعمال" to "100%",
            "+967 774 777 598" to "بدأت هذه الدردشة من إعلان على Meta. تم تشغيل مشاركة البيانات للأنشطة المتعلقة بالعملاء. <b>إدارة</b>",
            "+967 733 737 018" to "....؟؟",
            "+967 733 737 018" to "...",
            "+967 770 434 734" to "."
        )

        suppressedCases.forEachIndexed { idx, (sender, msg) ->
            val res = coordinator.process(
                NotificationPayload(
                    packageName = "com.whatsapp.w4b",
                    sbnKey = "prod_noise_$idx",
                    notificationId = "prod_nid_$idx",
                    senderName = sender,
                    rawTitle = sender,
                    messageText = msg,
                    isGroup = false,
                    replyAction = buildDummyReplyAction(),
                    messageTimestampMs = 1_700_000_300_000L + idx * 1000L
                )
            )
            assertEquals("Expected suppression for: $msg", MessageQueueWorker.STATUS_SKIPPED_SELF, res.deliveryMethod)
            assertFalse(res.isHandled)
        }
        assertEquals(0, httpCalls)
    }

    @Test
    fun quality_guard_and_memory_prevent_meta_boilerplate_pollution_deictic_echo_currency_and_return_leaks() = runTest {
        // 1. Arabic Meta ad boilerplate must NOT leak "حصول" into memory
        val convKey = "wa:+967770667004"
        memoryManager.recordIncomingUserMessage(
            conversationKey = convKey,
            packageName = "com.whatsapp.w4b",
            isGroup = false,
            displayName = "+967 770 667 004",
            phone = "+967770667004",
            messageText = "مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟\nالسلام عليكم",
            contextWindowPairs = 6
        )
        val memAfterMeta = db.conversationContextDao().getByKey(convKey)
        assertEquals("", memAfterMeta?.lastProductDiscussed.orEmpty())

        // 2. Typo "صوؤ" must be recognized as IMAGE_FOLLOWUP
        val typoPhotoEval = ExternalReplyQualityGuard.evaluatePreExternal("صوؤ", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.IMAGE_FOLLOWUP, typoPhotoEval.followUpKind)
        assertNotNull(typoPhotoEval.shortCircuitReply)

        // 3. Deictic photo placeholder "📷 هل يوجد عندكم نفس هذه" short-circuits gracefully
        val deicticEval = ExternalReplyQualityGuard.evaluatePreExternal("📷 هل يوجد عندكم نفس هذه", "", false)
        assertEquals(ExternalReplyQualityGuard.FollowUpKind.IMAGE_FOLLOWUP, deicticEval.followUpKind)
        assertFalse(deicticEval.shortCircuitReply.orEmpty().contains("لم نعثر على"))

        // 4. Multi-line return policy question ("كم السعر\nوهل لو الطلب ما ناسب ممكن يرجع لكم") repairs false missing-product echo
        val badReturnPayload = SmartAdvisorResponseParser.parseReplyEndpoint(
            """
                {
                  "ok": true,
                  "intent": "PRODUCT_SEARCH",
                  "reply": "عذراً، لم نعثر على «كم السعر وهل لو الطلب ما ناسب ممكن يرجع لكم» متوفراً حالياً في المتجر."
                }
            """.trimIndent()
        )!!
        val guardedReturn = ExternalReplyQualityGuard.guardExternalPayload(
            userMessage = "كم السعر\nوهل لو الطلب ما ناسب ممكن يرجع لكم",
            activeProduct = "",
            followUpKind = ExternalReplyQualityGuard.FollowUpKind.NONE,
            rawReplyText = badReturnPayload.replyText,
            parsedPayload = badReturnPayload
        )
        assertEquals("repaired_return_policy_reply", guardedReturn.repairReason)
        assertFalse(guardedReturn.replyText.contains("لم نعثر على"))

        // 5. Facebook Business Suite prefix stripping + currency question protection
        settingsStore.toggleSupportedPackage("com.facebook.pages.app", true)
        val strippedFb = ExternalReplyQualityGuard.stripFacebookPageSenderPrefix(
            packageName = "com.facebook.pages.app",
            rawMessage = "\u200FOmima Al-hedi: \u200Fالسعر عملة جديد ولا قديم"
        )
        assertEquals("السعر عملة جديد ولا قديم", strippedFb)

        val badCurrencyPayload = SmartAdvisorResponseParser.parseReplyEndpoint(
            """
                {
                  "ok": true,
                  "intent": "PRODUCT_FILTER",
                  "reply": "بكل سرور! أي نوع من المنتجات تبحث عنه تحديداً (الأحدث) حتى أساعدك؟"
                }
            """.trimIndent()
        )!!
        val guardedCurrency = ExternalReplyQualityGuard.guardExternalPayload(
            userMessage = strippedFb,
            activeProduct = "",
            followUpKind = ExternalReplyQualityGuard.FollowUpKind.NONE,
            rawReplyText = badCurrencyPayload.replyText,
            parsedPayload = badCurrencyPayload
        )
        assertEquals("repaired_currency_question_reply", guardedCurrency.repairReason)
        assertFalse(guardedCurrency.replyText.contains("(الأحدث)"))
    }

    @Test
    fun unified_service_defers_meta_starter_rule_for_location_and_forwards_clean_query() = runTest {
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟",
                replyText = "أهلا وسهلا اختر اللون وسيتم التجهيز",
                matchType = MatchType.CONTAINS,
                priority = 10,
                isEnabled = true
            )
        )
        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp/reply",
            apiKeyRef = "tok",
            enabled = true
        )
        var capturedBody = ""
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                val req = chain.request()
                val buf = okio.Buffer()
                req.body?.writeTo(buf)
                capturedBody = buf.readUtf8()
                val json = """
                    {
                      "ok": true,
                      "intent": "CUSTOMER_SERVICE",
                      "reply": "📍 *عنوان المتجر*\nصنعاء - شارع الستين"
                    }
                """.trimIndent()
                Response.Builder()
                    .request(req)
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(json.toResponseBody())
                    .build()
            }
            .build()

        val (_, unifiedService) = buildPipeline(null, HttpTransport(client)) { 1_700_000_400_000L }
        val decision = unifiedService.resolve(
            UnifiedSmartReplyService.Request(
                packageName = "com.whatsapp.w4b",
                senderName = "+967 773 599 676",
                messageText = "مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟\nموقعكم فين",
                msgKey = "meta_loc_1"
            )
        )
        assertTrue(decision.matched)
        assertFalse(decision.replyText.contains("اختر اللون"))
        assertTrue(decision.replyText.contains("عنوان المتجر"))
        assertFalse(capturedBody.contains("الحصول على مزيد من المعلومات"))
        assertTrue(capturedBody.contains("موقعكم فين"))
    }
}
