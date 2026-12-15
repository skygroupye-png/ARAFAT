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
import com.example.engine.HumanHandoffPauseManager
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationMessageExtractor
import com.example.engine.NotificationPayload
import com.example.engine.ParsedNotificationMessage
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
import java.util.concurrent.atomic.AtomicInteger

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class HumanHandoffPauseTest {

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
            context.getSharedPreferences("hh_vault_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("hh_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("hh_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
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
            778,
            Intent("com.example.ACTION_HH_TEST"),
            PendingIntent.FLAG_IMMUTABLE
        )
        return Notification.Action.Builder(0, "Reply", pi)
            .addRemoteInput(remoteInput)
            .build()
    }

    private fun buildPipeline(
        serverConfig: ServerConfigEntity?,
        transport: HttpTransport,
        pauseManager: HumanHandoffPauseManager,
        nowProvider: () -> Long
    ): NotificationCoordinator {
        val json = Json { ignoreUnknownKeys = true }
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), nowProvider)
        val pendingCoordinator = PendingReplyCoordinator()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotency)
        val menuManager = MenuReplyManager(db.menuReplyDao(), json)
        val followUpScheduler = FollowUpScheduler(workManager, db.followUpDao())
        val webhookClient = WebhookClient(transport, vault)
        val saClient = SmartAdvisorClient(transport, saPrefs, vault)
        val aiReplyEngine = AIReplyEngine(transport, vault)
        val serverRepo = FakeServerRepo(serverConfig)
        val diagnosticLogger = SafeDiagnosticLogger(vault, nowProvider)
        val collab = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = null,
            secretVault = vault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            diagnosticLogger = diagnosticLogger,
            clockMs = nowProvider
        )
        val unifiedService = UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = menuManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = vault,
            serverRepo = serverRepo,
            webhookClient = webhookClient,
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            clockMs = nowProvider,
            diagnosticLogger = diagnosticLogger
        )
        val autoReplyEngine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoordinator,
            menuReplyManager = menuManager,
            followUpScheduler = followUpScheduler,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = aiReplyEngine,
            secretVault = vault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            injectedUnifiedService = unifiedService,
            clockMs = nowProvider,
            diagnosticLogger = diagnosticLogger,
            humanHandoffPauseManager = pauseManager
        )
        return NotificationCoordinator(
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
            conversationMemoryManager = memoryManager,
            diagnosticLogger = diagnosticLogger,
            humanHandoffPauseManager = pauseManager
        )
    }

    @Test
    fun triggers_pause_on_handoff_sentence_and_skips_followups_while_allowing_new_product() = runTest {
        var now = 1_700_000_000_000L
        val pauseManager = HumanHandoffPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("hh_pause_${System.nanoTime()}", Context.MODE_PRIVATE),
            clockMs = { now }
        )
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = false,
                saCollaborationEnabled = false,
                pauseOnHumanHandoffEnabled = true,
                humanHandoffPauseMinutes = 120,
                humanHandoffAllowNewProductInquiry = true
            )
        )
        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp-reply",
            apiKeyRef = "tok",
            enabled = true
        )
        val externalCalls = AtomicInteger(0)
        val client = OkHttpClient.Builder()
            .addInterceptor { chain ->
                externalCalls.incrementAndGet()
                val body = String(okio.Buffer().also { chain.request().body?.writeTo(it) }.readByteArray())
                val replyJson = if (body.contains("عطور")) {
                    """{"ok":true,"intent":"PRODUCT_SEARCH","reply":"متوفر لدينا تشكيلة عطور رجالية مميزة:\nhttps://example.com/product/perfume-1/"}"""
                } else {
                    """{"ok":true,"intent":"PRODUCT_NOT_FOUND","product_not_found":true,"reply":"عذراً، لم نعثر على «سماعة برو» متوفراً حالياً في المتجر. سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت."}"""
                }
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(replyJson.toResponseBody())
                    .build()
            }
            .build()

        val coordinator = buildPipeline(
            serverConfig = ServerConfigEntity(isEnabled = false, url = "", webhookMode = WebhookMode.STANDALONE_FALLBACK.name),
            transport = HttpTransport(client),
            pauseManager = pauseManager,
            nowProvider = { now }
        )

        // 1. Customer asks for unavailable product -> bot responds with team-check handoff sentence
        val r1 = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_hh_1",
                notificationId = "1",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "عندكم سماعة برو؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(r1.isHandled)
        assertTrue(r1.replyText.contains("سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت"))
        assertEquals(1, externalCalls.get())
        assertEquals(1, pauseManager.refreshActiveCount(120, now))

        // 2. Customer replies with short followup / waiting chatter -> MUST SKIP without calling server
        now += 30_000L
        val r2 = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_hh_2",
                notificationId = "2",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "طيب انتظركم متى تردون؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertFalse(r2.isHandled)
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF, r2.deliveryMethod)
        assertEquals(1, externalCalls.get())

        // 3. Customer asks specifically about the same missing product -> MUST STILL SKIP
        now += 30_000L
        val r3 = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_hh_3",
                notificationId = "3",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "بس توصل سماعة برو كلموني",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertFalse(r3.isHandled)
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF, r3.deliveryMethod)
        assertEquals(1, externalCalls.get())

        // 4. Customer asks about a completely different product while new-product exception is ON -> ALLOWED!
        now += 30_000L
        val r4 = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_hh_4",
                notificationId = "4",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "طيب عندكم عطور رجالية؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(r4.isHandled)
        assertTrue(r4.replyText.contains("عطور"))
        assertEquals(2, externalCalls.get())
    }

    @Test
    fun manual_human_reply_clears_pause_immediately_while_bot_echo_does_not() = runTest {
        var now = 1_700_000_000_000L
        val pauseManager = HumanHandoffPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("hh_pause_${System.nanoTime()}", Context.MODE_PRIVATE),
            clockMs = { now }
        )
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = false,
                saCollaborationEnabled = false,
                pauseOnHumanHandoffEnabled = true,
                humanHandoffPauseMinutes = 240,
                humanHandoffAllowNewProductInquiry = false
            )
        )
        saPrefs.saveCredentials(
            baseUrl = "https://example.com/wp-json/smart-advisor/v1/whatsapp-reply",
            apiKeyRef = "tok",
            enabled = true
        )
        val client = OkHttpClient.Builder()
            .addInterceptor {
                val replyJson = """{"ok":true,"intent":"PRODUCT_NOT_FOUND","product_not_found":true,"reply":"سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت."}"""
                Response.Builder()
                    .request(it.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .body(replyJson.toResponseBody())
                    .build()
            }
            .build()

        val coordinator = buildPipeline(
            serverConfig = null,
            transport = HttpTransport(client),
            pauseManager = pauseManager,
            nowProvider = { now }
        )

        val r1 = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_echo_1",
                notificationId = "10",
                senderName = "+967 733 444 555",
                rawTitle = "+967 733 444 555",
                phone = "+967733444555",
                messageText = "عندكم شاحن لابتوب ديل؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(r1.isHandled)

        // Bot's own self notification echo must NOT clear the pause
        now += 1_000L
        val botSelfNotif = NotificationMessageExtractor.extractSelfOutgoingFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(
                    text = "سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت.",
                    timestampMs = now,
                    senderName = "أنت"
                )
            ),
            rawTitle = "+967 733 444 555",
            selfDisplayNames = setOf("أنت")
        )
        assertNotNull(botSelfNotif)
        val clearedByEcho = coordinator.onSelfOutgoingNotification(
            packageName = "com.whatsapp.w4b",
            senderName = "+967 733 444 555",
            rawTitle = "+967 733 444 555",
            phone = "+967733444555",
            messageText = botSelfNotif!!.messageText
        )
        assertFalse(clearedByEcho)

        // Even with allowNewProductInquiry = false, customer message is skipped while paused
        now += 10_000L
        val skipped = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_echo_2",
                notificationId = "11",
                senderName = "+967 733 444 555",
                rawTitle = "+967 733 444 555",
                phone = "+967733444555",
                messageText = "تمام",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_HUMAN_HANDOFF, skipped.deliveryMethod)

        // Now merchant manually replies from notification -> pause MUST clear immediately!
        now += 5_000L
        val humanSelfNotif = NotificationMessageExtractor.extractSelfOutgoingFromMessageList(
            messages = listOf(
                ParsedNotificationMessage(
                    text = "حياك الله، وفرنا لك الشاحن الأصلي بسعر 8500 ريال",
                    timestampMs = now,
                    senderName = "أنت"
                )
            ),
            rawTitle = "+967 733 444 555",
            selfDisplayNames = setOf("أنت")
        )
        assertNotNull(humanSelfNotif)
        val clearedByHuman = coordinator.onSelfOutgoingNotification(
            packageName = "com.whatsapp.w4b",
            senderName = "+967 733 444 555",
            rawTitle = "+967 733 444 555",
            phone = "+967733444555",
            messageText = humanSelfNotif!!.messageText
        )
        assertTrue(clearedByHuman)
        assertEquals(0, pauseManager.refreshActiveCount(240, now))

        // Next customer message is NOT skipped anymore
        now += 5_000L
        val resumed = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_echo_3",
                notificationId = "12",
                senderName = "+967 733 444 555",
                rawTitle = "+967 733 444 555",
                phone = "+967733444555",
                messageText = "أرسل لي رابط الطلب",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(resumed.isHandled)
    }

    @Test
    fun pause_expires_after_timeout_and_viewmodel_clear_all_resumes_immediately() = runTest {
        var now = 1_700_000_000_000L
        val prefs = context.getSharedPreferences("hh_pause_${System.nanoTime()}", Context.MODE_PRIVATE)
        val pauseManager = HumanHandoffPauseManager(context = null, overridePrefs = prefs, clockMs = { now })

        val state = AiSettingsState(
            pauseOnHumanHandoffEnabled = true,
            humanHandoffPauseMinutes = 60,
            humanHandoffAllowNewProductInquiry = true
        )
        aiSettingsPrefs.save(state)
        assertTrue(aiSettingsPrefs.current().pauseOnHumanHandoffEnabled)
        assertEquals(60, aiSettingsPrefs.current().humanHandoffPauseMinutes)

        assertTrue(
            pauseManager.recordOutgoingReplyIfHandoff(
                convKey = "wa:+967700000111",
                replyText = "عذراً، لم نعثر على «شاشة ألعاب» متوفراً حالياً في المتجر. سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت.",
                handoffProduct = "شاشة ألعاب",
                nowMs = now
            )
        )

        // At +59 minutes -> still skipped
        now += 59 * 60_000L
        val stillPaused = pauseManager.evaluateIncomingMessage(
            convKey = "wa:+967700000111",
            incomingText = "أنتظركم",
            settings = state,
            nowMs = now
        )
        assertTrue(stillPaused.shouldSkip)

        // At +61 minutes -> expired automatically!
        now += 2 * 60_000L
        val expired = pauseManager.evaluateIncomingMessage(
            convKey = "wa:+967700000111",
            incomingText = "أنتظركم",
            settings = state,
            nowMs = now
        )
        assertFalse(expired.shouldSkip)

        // Test ViewModel clearAllHandoffPauses()
        pauseManager.recordOutgoingReplyIfHandoff(
            convKey = "wa:+967700000222",
            replyText = "سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت.",
            nowMs = now
        )
        val vm = AISettingsViewModel(
            aiSettingsPrefs = aiSettingsPrefs,
            vault = vault,
            aiReplyEngine = AIReplyEngine(HttpTransport(OkHttpClient()), vault),
            humanHandoffPauseManager = pauseManager
        )
        assertEquals(1, vm.uiState.value.activeHandoffPauseCount)
        vm.clearAllHandoffPauses()
        assertEquals(0, vm.uiState.value.activeHandoffPauseCount)
        val afterClear = pauseManager.evaluateIncomingMessage(
            convKey = "wa:+967700000222",
            incomingText = "تمام",
            settings = state,
            nowMs = now
        )
        assertFalse(afterClear.shouldSkip)
    }
}
