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
import com.example.data.local.entity.ContactFilterListType
import com.example.data.local.entity.DedupKeyEntity
import com.example.data.local.entity.MatchType
import com.example.data.local.entity.MenuReplyEntity
import com.example.data.local.entity.ReplyLogEntity
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ServerConfigEntity
import com.example.data.local.entity.WebhookMode
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ContactFilterMode
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.repository.ServerConfigRepositoryImpl
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationKey
import com.example.engine.ConversationMemoryManager
import com.example.engine.DiagnosticCategory
import com.example.engine.DiagnosticStage
import com.example.engine.HumanHandoffPauseManager
import com.example.engine.HumanManualReplyPauseManager
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuOption
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.SafeDiagnosticLogger
import com.example.engine.SmartCollaborationCoordinator
import com.example.engine.UnifiedSmartReplyService
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.ui.viewmodel.AISettingsViewModel
import com.example.worker.FollowUpScheduler
import com.example.worker.MemoryOutboxCoordinator
import com.example.worker.MessageQueueWorker
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import okhttp3.OkHttpClient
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
import java.net.ConnectException
import java.net.SocketTimeoutException

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class Phase1CustomerReplyOwnershipTest {

    private class RecordingTransport(
        var handler: suspend (
            url: String,
            method: String,
            headers: Map<String, String>,
            body: String?,
            idempotencyKey: String?
        ) -> Result = { _, _, _, _, _ -> Result.Failure("not stubbed", 500) }
    ) : HttpTransport() {
        data class Call(
            val url: String,
            val method: String,
            val headers: Map<String, String>,
            val body: String?,
            val idempotencyKey: String?
        )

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
            calls += Call(url, method, headers, body, idempotencyKey)
            return handler(url, method, headers, body, idempotencyKey)
        }
    }

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsDataStore: SettingsDataStore
    private lateinit var repository: AutoMateRepository
    private lateinit var serverRepo: ServerConfigRepository
    private lateinit var menuReplyManager: MenuReplyManager
    private lateinit var secretVault: SecretVault
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var smartAdvisorPrefs: SmartAdvisorPrefs
    private lateinit var transport: RecordingTransport
    private lateinit var aiReplyEngine: AIReplyEngine
    private lateinit var webhookClient: WebhookClient
    private lateinit var smartAdvisorClient: SmartAdvisorClient
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var outboxCoordinator: MemoryOutboxCoordinator
    private lateinit var collaborationCoordinator: SmartCollaborationCoordinator
    private lateinit var unifiedService: UnifiedSmartReplyService
    private lateinit var idempotencyGuard: IdempotencyGuard
    private lateinit var pendingReplyCoordinator: PendingReplyCoordinator
    private lateinit var replyDispatcher: ReplyDispatcher
    private lateinit var diagLogger: SafeDiagnosticLogger
    private lateinit var handoffPauseManager: HumanHandoffPauseManager
    private lateinit var manualFreezeManager: HumanManualReplyPauseManager
    private lateinit var workManager: WorkManager
    private lateinit var autoReplyEngine: AutoReplyEngine
    private lateinit var notificationCoordinator: NotificationCoordinator

    private var fakeNowMs: Long = 1_765_000_000_000L
    private lateinit var prefsSuffix: String
    private val json = Json { ignoreUnknownKeys = true }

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
        settingsDataStore.setUseAccessibilityFallback(false)
        settingsDataStore.setContactFilterMode(ContactFilterMode.ALL)

        repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsDataStore,
            backupManager = BackupManager(context, json),
            replyTemplateDao = db.replyTemplateDao()
        )
        serverRepo = ServerConfigRepositoryImpl(db.serverConfigDao())
        menuReplyManager = MenuReplyManager(db.menuReplyDao(), json)

        prefsSuffix = System.nanoTime().toString()
        secretVault = SecretVault(
            context,
            context.getSharedPreferences("p1_vault_$prefsSuffix", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("p1_ai_$prefsSuffix", Context.MODE_PRIVATE)
        )
        smartAdvisorPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("p1_sa_$prefsSuffix", Context.MODE_PRIVATE)
        )

        transport = RecordingTransport()
        aiReplyEngine = AIReplyEngine(transport, secretVault)
        webhookClient = WebhookClient(transport, secretVault)
        smartAdvisorClient = SmartAdvisorClient(
            transport = transport,
            vault = secretVault,
            baseUrlProvider = { smartAdvisorPrefs.baseUrl },
            apiKeyRefProvider = { smartAdvisorPrefs.apiKeyRef },
            timeoutSecondsProvider = { smartAdvisorPrefs.timeoutSeconds },
            maxAttemptsProvider = { smartAdvisorPrefs.maxAttempts },
            clockMs = { fakeNowMs }
        )
        memoryManager = ConversationMemoryManager(
            contextDao = db.conversationContextDao(),
            secretVault = secretVault,
            clockMs = { fakeNowMs }
        )
        outboxCoordinator = MemoryOutboxCoordinator(
            outboxDao = db.memoryOutboxDao(),
            smartAdvisorClient = smartAdvisorClient,
            conversationMemoryManager = memoryManager,
            secretVault = secretVault,
            workManager = null,
            clockMs = { fakeNowMs }
        )
        diagLogger = SafeDiagnosticLogger(secretVault, { fakeNowMs })
        collaborationCoordinator = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            smartAdvisorClient = smartAdvisorClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = outboxCoordinator,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            clockMs = { fakeNowMs }
        )
        unifiedService = UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = menuReplyManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = smartAdvisorClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collaborationCoordinator,
            clockMs = { fakeNowMs },
            diagnosticLogger = diagLogger
        )
        idempotencyGuard = IdempotencyGuard(db.dedupKeyDao(), clockMs = { fakeNowMs })
        pendingReplyCoordinator = PendingReplyCoordinator(clockMs = { fakeNowMs })
        replyDispatcher = ReplyDispatcher(context, pendingReplyCoordinator, idempotencyGuard)
        handoffPauseManager = HumanHandoffPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("p1_handoff_$prefsSuffix", Context.MODE_PRIVATE),
            clockMs = { fakeNowMs }
        )
        manualFreezeManager = HumanManualReplyPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("p1_freeze_$prefsSuffix", Context.MODE_PRIVATE),
            clockMs = { fakeNowMs }
        )
        workManager = runCatching { WorkManager.getInstance(context) }.getOrElse {
            WorkManager.initialize(
                context,
                Configuration.Builder().setExecutor { r -> r.run() }.build()
            )
            WorkManager.getInstance(context)
        }
        autoReplyEngine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingReplyCoordinator,
            menuReplyManager = menuReplyManager,
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = secretVault,
            replyDispatcher = replyDispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collaborationCoordinator,
            injectedUnifiedService = unifiedService,
            clockMs = { fakeNowMs },
            diagnosticLogger = diagLogger,
            humanHandoffPauseManager = handoffPauseManager,
            humanManualReplyPauseManager = manualFreezeManager
        )
        notificationCoordinator = buildCoordinator(smartAdvisorClient)
    }

    private fun buildCoordinator(customSaClient: SmartAdvisorClient): NotificationCoordinator {
        return NotificationCoordinator(
            autoReplyEngine = autoReplyEngine,
            replyDispatcher = replyDispatcher,
            repository = repository,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = customSaClient,
            smartAdvisorPrefs = smartAdvisorPrefs,
            idempotencyGuard = idempotencyGuard,
            rateLimiter = TokenBucketRateLimiter(capacity = 50, refillRatePerMinute = 50),
            workManager = workManager,
            aiSettingsPrefs = aiSettingsPrefs,
            clockMs = { fakeNowMs },
            queueScheduler = null,
            conversationMemoryManager = memoryManager,
            diagnosticLogger = diagLogger,
            humanHandoffPauseManager = handoffPauseManager,
            humanManualReplyPauseManager = manualFreezeManager
        )
    }

    @After
    fun tearDown() = runBlocking {
        db.close()
    }

    private fun configureSmartAdvisor(enabled: Boolean = true) {
        secretVault.put("sa_phase1_key", "sa-secret-token")
        smartAdvisorPrefs.saveCredentials(
            baseUrl = "https://www.777736225.com",
            apiKeyRef = "sa_phase1_key",
            enabled = enabled
        )
    }

    private fun configurePersonalAi(
        enabled: Boolean,
        safeFallback: String = "رد احتياطي محلي",
        useKeywordRules: Boolean = true,
        replyTemplatesEnabled: Boolean = false
    ) {
        secretVault.put(AiSettingsPrefs.apiKeyRefFor(AIReplyEngine.Provider.OPENAI), "sk-personal-ai")
        secretVault.put(AiSettingsPrefs.KEY_REF_NEW_API, "sk-newapi-personal")
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = enabled,
                provider = AIReplyEngine.Provider.OPENAI,
                primaryBaseUrl = "https://personal-ai.example.com",
                fallbackEnabled = true,
                ollamaBaseUrl = "https://ollama-personal.example.com",
                saCollaborationEnabled = true,
                safeFallbackReply = safeFallback,
                useKeywordRules = useKeywordRules,
                replyTemplatesEnabled = replyTemplatesEnabled,
                selectedGreetingTemplate = if (replyTemplatesEnabled) "أهلاً بك،" else "",
                selectedClosingTemplate = if (replyTemplatesEnabled) "تحياتنا." else ""
            )
        )
    }

    private fun dummyAction(): Notification.Action {
        val intent = Intent("com.example.PHASE1_REPLY")
        val pi = PendingIntent.getBroadcast(
            context,
            7,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        val remoteInput = RemoteInput.Builder("key_text_reply").setLabel("رد").build()
        return Notification.Action.Builder(0, "رد", pi).addRemoteInput(remoteInput).build()
    }

    // 1. WhatsApp with Android AI enabled -> routes to WordPress
    @Test
    fun `01 whatsapp message reaches WordPress whatsapp reply when aiSettings enabled is true`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true)
        transport.handler = { url, _, _, _, _ ->
            if (url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply")) {
                HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress للواتساب"}""", 200, 15L)
            } else {
                HttpTransport.Result.Failure("unexpected AI/assistant call to $url", 500)
            }
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa-sbn-ai-on",
                notificationId = "101",
                senderName = "عميل واتساب",
                rawTitle = "عميل واتساب",
                messageText = "اشتي صندل رجالي",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress للواتساب"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 2. WhatsApp with Android AI disabled -> still routes to WordPress
    @Test
    fun `02 whatsapp message reaches WordPress whatsapp reply when aiSettings enabled is false`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = false)
        transport.handler = { url, _, _, _, _ ->
            if (url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply")) {
                HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress مع AI معطل"}""", 200, 15L)
            } else {
                HttpTransport.Result.Failure("unexpected call $url", 500)
            }
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "w4b-sbn-ai-off",
                notificationId = "102",
                senderName = "عميل أعمال",
                rawTitle = "عميل أعمال",
                messageText = "كم سعر الغسول؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress مع AI معطل"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 3. Telegram with Android AI enabled and disabled -> routes to WordPress
    @Test
    fun `03 telegram message reaches WordPress whatsapp reply regardless of aiSettings enabled`() = runTest {
        configureSmartAdvisor()
        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress للتليجرام"}""", 200, 10L)
        }

        for ((idx, aiOn) in listOf(true, false).withIndex()) {
            transport.calls.clear()
            configurePersonalAi(enabled = aiOn)
            val dispatched = mutableListOf<String>()
            val result = notificationCoordinator.process(
                NotificationPayload(
                    packageName = "org.telegram.messenger",
                    sbnKey = "tg-sbn-$idx",
                    notificationId = "tg-$idx",
                    senderName = "عميل تليجرام $idx",
                    rawTitle = "عميل تليجرام $idx",
                    messageText = "هل يتوفر عندكم توصيل؟",
                    replyAction = dummyAction(),
                    directSendInvoker = { _, text -> dispatched += text },
                    messageTimestampMs = fakeNowMs + idx + 1L
                )
            )

            assertTrue("Telegram should be handled when aiEnabled=$aiOn", result.isHandled)
            assertEquals(listOf("رد WordPress للتليجرام"), dispatched)
            assertEquals(1, transport.calls.size)
            assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
        }
    }

    // 4. Matching specific local keyword rule -> still routes to WordPress (never local rule)
    @Test
    fun `04 matching specific local keyword rule routes to WordPress without local rule reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, useKeywordRules = true)
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "سعر الصندل",
                replyText = "رد قاعدة محلية ممنوع إرساله للعميل",
                matchType = MatchType.CONTAINS,
                isEnabled = true,
                priority = 100
            )
        )
        transport.handler = { url, _, _, _, _ ->
            if (url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply")) {
                HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress الرسمي حول سعر الصندل"}""", 200, 10L)
            } else {
                HttpTransport.Result.Failure("unexpected endpoint $url", 500)
            }
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "rule-match-sbn",
                notificationId = "104",
                senderName = "سالم",
                rawTitle = "سالم",
                messageText = "كم سعر الصندل الرجالي؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress الرسمي حول سعر الصندل"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 5. Matching wildcard rule "*" -> still routes to WordPress
    @Test
    fun `05 matching wildcard star rule routes to WordPress without local wildcard reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, useKeywordRules = true)
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "*",
                replyText = "رد افتراضي محلي ممنوع إرساله",
                matchType = MatchType.EXACT,
                isEnabled = true,
                priority = 1
            )
        )
        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress المعتمد بدلاً من النجمة"}""", 200, 10L)
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wildcard-sbn",
                notificationId = "105",
                senderName = "خالد",
                rawTitle = "خالد",
                messageText = "تم",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress المعتمد بدلاً من النجمة"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 6. Active interactive menu -> still routes to WordPress (no MenuReplyManager local response)
    @Test
    fun `06 active interactive menu routes to WordPress without local menu reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = false)
        val menu = MenuReplyEntity(
            trigger = "القائمة",
            title = "اختر القسم",
            optionsJson = menuReplyManager.encodeOptions(
                listOf(MenuOption(number = 1, label = "العطور", response = "رد قائمة محلي ممنوع"))
            ),
            enabled = true,
            createdAt = fakeNowMs
        )
        db.menuReplyDao().insert(menu)
        val convKey = ConversationKey.build("com.whatsapp", "عميل قائمة", isGroup = false)
        menuReplyManager.setActiveMenu(convKey, menu)
        menuReplyManager.setActiveMenu("com.whatsapp:عميل قائمة", menu)

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress للرسالة الرقمية"}""", 200, 10L)
        }

        val dispatched = mutableListOf<String>()
        val resultOption = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "menu-opt-sbn",
                notificationId = "106a",
                senderName = "عميل قائمة",
                rawTitle = "عميل قائمة",
                messageText = "1",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )
        val resultTrigger = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "menu-trig-sbn",
                notificationId = "106b",
                senderName = "عميل قائمة",
                rawTitle = "عميل قائمة",
                messageText = "القائمة",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs + 1
            )
        )

        assertTrue(resultOption.isHandled)
        assertTrue(resultTrigger.isHandled)
        assertEquals(listOf("رد WordPress للرسالة الرقمية", "رد WordPress للرسالة الرقمية"), dispatched)
        assertEquals(2, transport.calls.size)
        assertTrue(transport.calls.all { it.url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply") })
    }

    // 7. Driving mode enabled -> still routes to WordPress
    @Test
    fun `07 driving mode enabled routes to WordPress without local driving reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = false)
        settingsDataStore.setDrivingModeEnabled(true)
        settingsDataStore.setDrivingModeReplyText("أنا أقود السيارة حالياً (ممنوع للعملاء)")

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress أثناء تفعيل وضع القيادة"}""", 200, 10L)
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "driving-sbn",
                notificationId = "107",
                senderName = "ماجد",
                rawTitle = "ماجد",
                messageText = "هل المحل مفتوح؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress أثناء تفعيل وضع القيادة"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 8. WebhookMode.STANDALONE_FALLBACK -> routes to SmartAdvisorClient when enabled; no Webhook fallback when SA disabled
    @Test
    fun `08 WebhookMode STANDALONE_FALLBACK routes to SmartAdvisorClient and never uses Webhook as fallback owner`() = runTest {
        serverRepo.save(
            ServerConfigEntity(
                isEnabled = true,
                url = "https://webhook.example.com/standalone-reply",
                webhookMode = WebhookMode.STANDALONE_FALLBACK.name
            )
        )
        transport.handler = { url, _, _, _, _ ->
            if (url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply")) {
                HttpTransport.Result.Success("""{"ok":true,"reply":"رد Smart Advisor مع إهمال Standalone Webhook"}""", 200, 10L)
            } else {
                HttpTransport.Result.Success("""{"reply":"رد Webhook ممنوع"}""", 200, 10L)
            }
        }

        // Part A: Smart Advisor enabled -> goes exclusively to SmartAdvisorClient, never Webhook
        configureSmartAdvisor(enabled = true)
        val dispatched = mutableListOf<String>()
        val saEnabledResult = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "webhook-standalone-sa-on",
                notificationId = "108a",
                senderName = "عميل ويب هوك",
                rawTitle = "عميل ويب هوك",
                messageText = "استفسار عن طلب",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )
        assertTrue(saEnabledResult.isHandled)
        assertEquals(listOf("رد Smart Advisor مع إهمال Standalone Webhook"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))

        // Part B: Smart Advisor disabled -> Standalone Webhook MUST NOT take over in coordinator or retry worker
        transport.calls.clear()
        dispatched.clear()
        configureSmartAdvisor(enabled = false)
        val saDisabledResult = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "webhook-standalone-sa-off",
                notificationId = "108b",
                senderName = "عميل ويب هوك",
                rawTitle = "عميل ويب هوك",
                messageText = "استفسار آخر",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs + 1
            )
        )
        assertFalse(saDisabledResult.isHandled)
        assertTrue(dispatched.isEmpty())
        assertTrue(transport.calls.none { it.url.contains("webhook.example.com") })

        // Part C: MessageQueueWorker retry also skips Standalone Webhook when SA disabled, and uses SA when SA enabled
        db.replyLogDao().insertLog(
            ReplyLogEntity(
                senderName = "عميل طابور",
                packageName = "com.whatsapp",
                incomingMessage = "إعادة محاولة",
                sentReply = "503",
                isGroup = false,
                deliveryMethod = MessageQueueWorker.STATUS_FAILED,
                timestamp = fakeNowMs + 2,
                retryCount = 0,
                msgKey = "queue-key-standalone-test"
            )
        )
        val recoveredDisabled = mutableListOf<String>()
        MessageQueueWorker.executeQueueRetry(
            logDao = db.replyLogDao(),
            serverConfigRepository = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = smartAdvisorClient,
            saEnabled = false,
            dedupKeyDao = db.dedupKeyDao(),
            idempotencyGuard = idempotencyGuard,
            onReplyRecovered = { _, _, reply -> recoveredDisabled += reply }
        )
        assertTrue(recoveredDisabled.isEmpty())
        assertTrue(transport.calls.none { it.url.contains("webhook.example.com") })

        configureSmartAdvisor(enabled = true)
        db.replyLogDao().insertLog(
            ReplyLogEntity(
                senderName = "عميل طابور ٢",
                packageName = "com.whatsapp",
                incomingMessage = "إعادة محاولة SA",
                sentReply = "503",
                isGroup = false,
                deliveryMethod = MessageQueueWorker.STATUS_FAILED,
                timestamp = fakeNowMs + 3,
                retryCount = 0,
                msgKey = "queue-key-sa-retry"
            )
        )
        val recoveredEnabled = mutableListOf<String>()
        MessageQueueWorker.executeQueueRetry(
            logDao = db.replyLogDao(),
            serverConfigRepository = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = smartAdvisorClient,
            saEnabled = true,
            dedupKeyDao = db.dedupKeyDao(),
            idempotencyGuard = idempotencyGuard,
            onReplyRecovered = { _, _, reply -> recoveredEnabled += reply }
        )
        assertEquals(listOf("رد Smart Advisor مع إهمال Standalone Webhook"), recoveredEnabled)
        assertTrue(transport.calls.any { it.url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply") })
        assertTrue(transport.calls.none { it.url.contains("webhook.example.com") })
    }

    // 9. WebhookMode.AI_TOOL -> routes solely to SmartAdvisorClient
    @Test
    fun `09 WebhookMode AI_TOOL routes customer inquiry exclusively to SmartAdvisorClient`() = runTest {
        configureSmartAdvisor(enabled = true)
        configurePersonalAi(enabled = true)
        serverRepo.save(
            ServerConfigEntity(
                isEnabled = true,
                url = "https://webhook.example.com/ai-tool",
                webhookMode = WebhookMode.AI_TOOL.name
            )
        )
        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد WordPress مع وجود AI_TOOL Webhook"}""", 200, 10L)
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "webhook-ai-tool-sbn",
                notificationId = "109",
                senderName = "فهد",
                rawTitle = "فهد",
                messageText = "حالة طلبي رقم 55",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf("رد WordPress مع وجود AI_TOOL Webhook"), dispatched)
        assertEquals(1, transport.calls.size)
        assertTrue(transport.calls.single().url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply"))
    }

    // 10. ExternalReplyQualityGuard audit logs anomaly without replacing WordPress text or applying local templates
    @Test
    fun `10 WordPress reply triggering ExternalReplyQualityGuard is delivered unmodified and logs anomaly`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, replyTemplatesEnabled = true)
        val wpOriginalReply = "يمكنك زيارة الرابط التالي لمعرفة التفاصيل"
        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"$wpOriginalReply"}""", 200, 12L)
        }

        val dispatched = mutableListOf<String>()
        val result = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "guard-audit-sbn",
                notificationId = "110",
                senderName = "رائد",
                rawTitle = "رائد",
                messageText = "أرسل تفاصيل المنتج",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(result.isHandled)
        assertEquals(listOf(wpOriginalReply), dispatched)
        val auditTraces = diagLogger.traceRecordsSnapshot().filter {
            it.stage == DiagnosticStage.STAGE_10_REPLY_COMPOSED &&
                it.category == DiagnosticCategory.REPLY_ANOMALY
        }
        assertTrue("Anomaly must be logged without rewriting WP reply", auditTraces.isNotEmpty())
        assertEquals("fixed_missing_url_claim", auditTraces.first().errorCode)
    }

    // 11. HTTP 503 and 429 -> no local fallback
    @Test
    fun `11 HTTP 503 and 429 fail cleanly without local fallback or Personal AI reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, safeFallback = "رد احتياطي محلي ممنوع")
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "*",
                replyText = "رد نجمة ممنوع",
                matchType = MatchType.EXACT,
                isEnabled = true,
                priority = 1
            )
        )

        for ((idx, statusCode) in listOf(503, 429).withIndex()) {
            transport.calls.clear()
            transport.handler = { _, _, _, _, _ ->
                HttpTransport.Result.Failure(
                    error = "HTTP $statusCode error",
                    code = statusCode,
                    kind = if (statusCode == 429) HttpTransport.FailureKind.RATE_LIMITED else HttpTransport.FailureKind.FAILED_CONFIRMED
                )
            }
            val dispatched = mutableListOf<String>()
            val result = notificationCoordinator.process(
                NotificationPayload(
                    packageName = "com.whatsapp",
                    sbnKey = "http-err-$statusCode-$idx",
                    notificationId = "111-$statusCode",
                    senderName = "ناصر $statusCode",
                    rawTitle = "ناصر $statusCode",
                    messageText = "بكم الصندل؟",
                    replyAction = dummyAction(),
                    directSendInvoker = { _, text -> dispatched += text },
                    messageTimestampMs = fakeNowMs + idx
                )
            )
            assertFalse(result.isHandled)
            assertEquals(MessageQueueWorker.STATUS_FAILED_CONFIRMED, result.deliveryMethod)
            assertTrue("No fallback reply must be dispatched on HTTP $statusCode", dispatched.isEmpty())
            assertTrue(transport.calls.all { it.url.endsWith("/wp-json/smart-advisor/v1/whatsapp/reply") })
        }
    }

    // 12. HTTP 408 and 409 -> DELIVERY_UNKNOWN without local fallback
    @Test
    fun `12 HTTP 408 and 409 produce DELIVERY_UNKNOWN with no local fallback`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, safeFallback = "رد احتياطي ممنوع")

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Failure(
                error = "HTTP 408 Request Timeout",
                code = 408,
                kind = HttpTransport.FailureKind.DELIVERY_UNKNOWN
            )
        }
        val dispatched408 = mutableListOf<String>()
        val res408 = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "http-408",
                notificationId = "112a",
                senderName = "عميل 408",
                rawTitle = "عميل 408",
                messageText = "كم السعر؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched408 += text },
                messageTimestampMs = fakeNowMs
            )
        )
        assertEquals(MessageQueueWorker.STATUS_DELIVERY_UNKNOWN, res408.deliveryMethod)
        assertEquals(DedupKeyEntity.STATE_DELIVERY_UNKNOWN, db.dedupKeyDao().getByKey(res408.msgKey)?.state)
        assertTrue(dispatched408.isEmpty())

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Conflict(body = """{"error":"conflict"}""", code = 409)
        }
        val dispatched409 = mutableListOf<String>()
        val res409 = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "http-409",
                notificationId = "112b",
                senderName = "عميل 409",
                rawTitle = "عميل 409",
                messageText = "كم السعر؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatched409 += text },
                messageTimestampMs = fakeNowMs + 1
            )
        )
        assertEquals(MessageQueueWorker.STATUS_DELIVERY_UNKNOWN, res409.deliveryMethod)
        assertEquals(DedupKeyEntity.STATE_DELIVERY_UNKNOWN, db.dedupKeyDao().getByKey(res409.msgKey)?.state)
        assertTrue(dispatched409.isEmpty())
    }

    // 13. SocketTimeoutException and ConnectException -> no local fallback
    @Test
    fun `13 SocketTimeoutException and ConnectException produce no local fallback`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, safeFallback = "رد احتياطي ممنوع عند انقطاع الشبكة")
        smartAdvisorPrefs.maxAttempts = 1

        val timeoutOkHttp = OkHttpClient.Builder()
            .addInterceptor { throw SocketTimeoutException("read timed out") }
            .build()
        val timeoutSaClient = SmartAdvisorClient(
            transport = HttpTransport(timeoutOkHttp, sleeper = {}),
            vault = secretVault,
            baseUrlProvider = { smartAdvisorPrefs.baseUrl },
            apiKeyRefProvider = { smartAdvisorPrefs.apiKeyRef },
            timeoutSecondsProvider = { smartAdvisorPrefs.timeoutSeconds },
            maxAttemptsProvider = { 1 },
            clockMs = { fakeNowMs }
        )
        val timeoutCoordinator = buildCoordinator(timeoutSaClient)
        val timeoutDispatched = mutableListOf<String>()
        val timeoutRes = timeoutCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "net-timeout",
                notificationId = "113a",
                senderName = "عميل مهلة",
                rawTitle = "عميل مهلة",
                messageText = "هل يوجد صندل؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> timeoutDispatched += text },
                messageTimestampMs = fakeNowMs
            )
        )
        assertFalse(timeoutRes.isHandled)
        assertEquals(MessageQueueWorker.STATUS_DELIVERY_UNKNOWN, timeoutRes.deliveryMethod)
        assertTrue(timeoutDispatched.isEmpty())

        val connectOkHttp = OkHttpClient.Builder()
            .addInterceptor { throw ConnectException("Connection refused") }
            .build()
        val connectSaClient = SmartAdvisorClient(
            transport = HttpTransport(connectOkHttp, sleeper = {}),
            vault = secretVault,
            baseUrlProvider = { smartAdvisorPrefs.baseUrl },
            apiKeyRefProvider = { smartAdvisorPrefs.apiKeyRef },
            timeoutSecondsProvider = { smartAdvisorPrefs.timeoutSeconds },
            maxAttemptsProvider = { 1 },
            clockMs = { fakeNowMs }
        )
        val connectCoordinator = buildCoordinator(connectSaClient)
        val connectDispatched = mutableListOf<String>()
        val connectRes = connectCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "net-connect",
                notificationId = "113b",
                senderName = "عميل شبكة",
                rawTitle = "عميل شبكة",
                messageText = "هل يوجد صندل؟",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> connectDispatched += text },
                messageTimestampMs = fakeNowMs + 1
            )
        )
        assertFalse(connectRes.isHandled)
        assertEquals(MessageQueueWorker.STATUS_FAILED_CONFIRMED, connectRes.deliveryMethod)
        assertTrue(connectDispatched.isEmpty())
    }

    // 14. Empty JSON reply and invalid non-JSON -> WEBHOOK_NO_REPLY, no local reply
    @Test
    fun `14 empty JSON and invalid non-JSON return WEBHOOK_NO_REPLY without local reply`() = runTest {
        configureSmartAdvisor()
        configurePersonalAi(enabled = true, safeFallback = "رد احتياطي ممنوع")

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":""}""", 200, 10L)
        }
        val dispatchedEmpty = mutableListOf<String>()
        val emptyRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "empty-json",
                notificationId = "114a",
                senderName = "عميل فارغ",
                rawTitle = "عميل فارغ",
                messageText = "مرحبا",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatchedEmpty += text },
                messageTimestampMs = fakeNowMs
            )
        )
        assertFalse(emptyRes.isHandled)
        assertEquals("WEBHOOK_NO_REPLY", emptyRes.deliveryMethod)
        assertTrue(dispatchedEmpty.isEmpty())

        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("<html><body>502 Bad Gateway</body></html>", 200, 10L)
        }
        val dispatchedInvalid = mutableListOf<String>()
        val invalidRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "invalid-html",
                notificationId = "114b",
                senderName = "عميل html",
                rawTitle = "عميل html",
                messageText = "مرحبا",
                replyAction = dummyAction(),
                directSendInvoker = { _, text -> dispatchedInvalid += text },
                messageTimestampMs = fakeNowMs + 1
            )
        )
        assertFalse(invalidRes.isHandled)
        assertEquals("WEBHOOK_NO_REPLY", invalidRes.deliveryMethod)
        assertTrue(dispatchedInvalid.isEmpty())
    }

    // 15. DELIVERY_UNKNOWN non-resend + HumanHandoffPauseManager + HumanManualReplyPauseManager + local guards
    @Test
    fun `15 DELIVERY_UNKNOWN protection, HumanHandoffPauseManager, HumanManualReplyPauseManager, and guards remain intact`() = runTest {
        configurePersonalAi(enabled = true)

        // A. Both auto-reply and Smart Advisor disabled -> Personal AI enabled must NOT trigger customer reply
        settingsDataStore.setAutoReplyEnabled(false)
        smartAdvisorPrefs.enabled = false
        val disabledRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-disabled",
                notificationId = "201",
                senderName = "عميل",
                rawTitle = "عميل",
                messageText = "السلام عليكم",
                replyAction = dummyAction(),
                messageTimestampMs = fakeNowMs
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_DISABLED, disabledRes.deliveryMethod)

        configureSmartAdvisor(enabled = true)
        settingsDataStore.setAutoReplyEnabled(true)

        // B. Contact blocklist
        settingsDataStore.setContactFilterMode(ContactFilterMode.EXCLUDE_LIST)
        repository.addContactFilter("عميل محظور", ContactFilterListType.EXCLUDE)
        val blockedRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-blocked",
                notificationId = "202",
                senderName = "عميل محظور",
                rawTitle = "عميل محظور",
                messageText = "مرحبا",
                replyAction = dummyAction(),
                messageTimestampMs = fakeNowMs + 1
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_POLICY, blockedRes.deliveryMethod)
        settingsDataStore.setContactFilterMode(ContactFilterMode.ALL)

        // C. Group blocking
        settingsDataStore.setReplyInGroups(false)
        val groupRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-group",
                notificationId = "203",
                senderName = "قروب المتجر",
                rawTitle = "قروب المتجر",
                groupName = "قروب المتجر",
                isGroup = true,
                messageText = "كم السعر؟",
                replyAction = dummyAction(),
                messageTimestampMs = fakeNowMs + 2
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_POLICY, groupRes.deliveryMethod)

        // D. HumanHandoffPauseManager pauses follow-ups after handoff cue
        val handoffConvKey = ConversationKey.build("com.whatsapp", "عميل تحويل موظف", isGroup = false)
        assertTrue(
            handoffPauseManager.recordOutgoingReplyIfHandoff(
                convKey = handoffConvKey,
                replyText = "سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت",
                handoffProduct = "صندل رجالي",
                nowMs = fakeNowMs
            )
        )
        val handoffRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-handoff",
                notificationId = "204a",
                senderName = "عميل تحويل موظف",
                rawTitle = "عميل تحويل موظف",
                messageText = "بانتظار ردكم",
                replyAction = dummyAction(),
                messageTimestampMs = fakeNowMs + 3
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF, handoffRes.deliveryMethod)

        // E. HumanManualReplyPauseManager freezes conversation
        val freezeConvKey = ConversationKey.build("com.whatsapp", "عميل تدخل بشري", isGroup = false)
        manualFreezeManager.freeze(freezeConvKey, 15, fakeNowMs)
        val freezeRes = notificationCoordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-freeze",
                notificationId = "204b",
                senderName = "عميل تدخل بشري",
                rawTitle = "عميل تدخل بشري",
                messageText = "هل المنتج متوفر؟",
                replyAction = dummyAction(),
                messageTimestampMs = fakeNowMs + 4
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_MANUAL_FREEZE, freezeRes.deliveryMethod)

        // F. DELIVERY_UNKNOWN non-resending protection in coordinator & worker
        transport.handler = { _, _, _, _, _ ->
            HttpTransport.Result.Success("""{"ok":true,"reply":"رد غير مؤكد التسليم"}""", 200, 10L)
        }
        val unknownPayload = NotificationPayload(
            packageName = "com.whatsapp",
            sbnKey = "sbn-unknown-delivery",
            notificationId = "301",
            senderName = "عميل غير مؤكد",
            rawTitle = "عميل غير مؤكد",
            messageText = "مرحبا",
            replyAction = dummyAction(),
            directSendInvoker = { _, _ -> throw RuntimeException("uncertain IPC failure") },
            messageTimestampMs = fakeNowMs + 5
        )
        val firstUnknown = notificationCoordinator.process(unknownPayload)
        assertEquals(MessageQueueWorker.STATUS_DELIVERY_UNKNOWN, firstUnknown.deliveryMethod)
        assertEquals(DedupKeyEntity.STATE_DELIVERY_UNKNOWN, db.dedupKeyDao().getByKey(firstUnknown.msgKey)?.state)

        val secondUnknown = notificationCoordinator.process(unknownPayload)
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_DEDUP, secondUnknown.deliveryMethod)
        assertEquals(1, transport.calls.size)

        db.replyLogDao().insertLog(
            ReplyLogEntity(
                senderName = "عميل غير مؤكد",
                packageName = "com.whatsapp",
                incomingMessage = "مرحبا",
                sentReply = "Timeout",
                isGroup = false,
                deliveryMethod = MessageQueueWorker.STATUS_FAILED,
                timestamp = fakeNowMs + 6,
                retryCount = 0,
                msgKey = firstUnknown.msgKey
            )
        )
        val recovered = mutableListOf<String>()
        MessageQueueWorker.executeQueueRetry(
            logDao = db.replyLogDao(),
            serverConfigRepository = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = smartAdvisorClient,
            saEnabled = true,
            dedupKeyDao = db.dedupKeyDao(),
            idempotencyGuard = idempotencyGuard,
            onReplyRecovered = { _, _, reply -> recovered += reply }
        )
        assertTrue(recovered.isEmpty())
        assertEquals(1, transport.calls.size)
        val logs = db.replyLogDao().getLogsSince(0L)
        assertEquals(MessageQueueWorker.STATUS_DELIVERY_UNKNOWN, logs.first().deliveryMethod)
    }

    // 16. Personal AI (AIReplyEngine) still works independently
    @Test
    fun `16 AIReplyEngine works independently for Personal AI tasks`() = runTest {
        secretVault.put(AiSettingsPrefs.apiKeyRefFor(AIReplyEngine.Provider.OPENAI), "sk-personal-test")
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = true,
                provider = AIReplyEngine.Provider.OPENAI,
                fallbackEnabled = true,
                ollamaBaseUrl = "https://ollama-personal.example.com"
            )
        )
        transport.handler = { url, _, _, _, _ ->
            when {
                url.contains("api.openai.com") -> HttpTransport.Result.Success(
                    body = """{"choices":[{"message":{"content":"مساعدة شخصية ناجحة"}}]}""",
                    code = 200,
                    ms = 12L
                )
                url.contains("ollama-personal.example.com") -> HttpTransport.Result.Success(
                    body = """{"choices":[{"message":{"content":"متصل محلياً"}}]}""",
                    code = 200,
                    ms = 8L
                )
                else -> HttpTransport.Result.Failure("Unexpected endpoint $url", 500)
            }
        }

        val currentSettings = aiSettingsPrefs.current()
        val primaryOutcome = aiReplyEngine.testPrimaryConnection(currentSettings)
        val fallbackOutcome = aiReplyEngine.testFallbackConnection(currentSettings)
        assertNotNull(primaryOutcome)
        assertTrue(primaryOutcome.success)
        assertTrue(fallbackOutcome.success)

        val personalReply = aiReplyEngine.generateReply(
            message = "لخص لي مهامي اليومية",
            config = AIReplyEngine.AIConfig(
                provider = AIReplyEngine.Provider.OPENAI,
                apiKey = "sk-personal-test",
                model = "gpt-4o-mini",
                systemPrompt = "أنت مساعد شخصي"
            )
        )
        assertEquals("مساعدة شخصية ناجحة", personalReply)

        val vm = AISettingsViewModel(aiSettingsPrefs, secretVault, aiReplyEngine)
        assertTrue(vm.uiState.value.enabled)
    }
}
