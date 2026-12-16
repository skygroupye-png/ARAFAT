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
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationKey
import com.example.engine.ConversationMemoryManager
import com.example.engine.DiagnosticAnomaly
import com.example.engine.DiagnosticAuthState
import com.example.engine.DiagnosticNetworkRecorder
import com.example.engine.DiagnosticOutcome
import com.example.engine.DiagnosticStage
import com.example.engine.HumanHandoffPauseManager
import com.example.engine.HumanManualReplyPauseManager
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationEventClassifier
import com.example.engine.NotificationEventInput
import com.example.engine.NotificationFilterAction
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ProductMessage
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplyQualityGuard
import com.example.engine.ResponseType
import com.example.engine.SafeDiagnosticLogger
import com.example.engine.SmartCollaborationCoordinator
import com.example.engine.UnifiedSmartReplyService
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
import com.example.network.ResponseOutcomeAnalyzer
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.worker.FollowUpScheduler
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import java.util.Base64
import java.util.concurrent.atomic.AtomicInteger

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class WhatsAppReplyReliabilityFixesTest {

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsStore: SettingsDataStore
    private lateinit var vault: SecretVault
    private lateinit var saPrefs: SmartAdvisorPrefs
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var repository: AutoMateRepository
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var workManager: WorkManager

    private class EmptyServerRepo : ServerConfigRepository {
        private val flow = MutableStateFlow<ServerConfigEntity?>(null)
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
        settingsStore.toggleSupportedPackage("com.whatsapp", true)

        vault = SecretVault(
            context,
            context.getSharedPreferences("wa_rel_v_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("wa_rel_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("wa_rel_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs.save(
            AiSettingsState(
                enabled = false,
                saCollaborationEnabled = false,
                pauseOnManualReplyEnabled = true,
                manualReplyFreezeMinutes = 15
            )
        )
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
            801,
            Intent("com.example.ACTION_REL_REPLY"),
            PendingIntent.FLAG_IMMUTABLE
        )
        return Notification.Action.Builder(0, "Reply", pi)
            .addRemoteInput(remoteInput)
            .build()
    }

    private fun buildDummyContentIntent(): PendingIntent {
        return PendingIntent.getActivity(
            context,
            802,
            Intent("com.example.ACTION_REL_OPEN"),
            PendingIntent.FLAG_IMMUTABLE
        )
    }

    @Test
    fun system_ui_and_android_system_packages_are_skipped_by_classifier() {
        val sysUi = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "com.android.systemui",
                channelId = "battery",
                title = "System UI",
                hasMessagingStyle = false,
                hasReplyAction = false
            )
        )
        assertEquals(NotificationFilterAction.SKIP, sysUi.action)
        assertEquals("system_package_ignored", sysUi.reasonCode)

        val whatsappBiz = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "com.whatsapp.w4b",
                channelId = "individual_chat_defaults",
                category = Notification.CATEGORY_MESSAGE,
                title = "عميل جديد",
                hasMessagingStyle = true,
                hasReplyAction = true
            )
        )
        assertEquals(NotificationFilterAction.ALLOW, whatsappBiz.action)
    }

    @Test
    fun quality_guard_strips_leaked_json_code_fences_from_whatsapp_replies() {
        val raw = """
            ```json
            
            • صندل رجالي طبي عصري — 7500 YER
            https://www.777736225.com/shop/sandal-1/
            
            ```
        """.trimIndent()
        val cleaned = ReplyQualityGuard.formatForWhatsApp(raw)
        assertFalse(cleaned.contains("```"))
        assertFalse(cleaned.contains("```json"))
        assertTrue(cleaned.contains("• صندل رجالي طبي عصري — 7500 YER"))
        assertTrue(cleaned.contains("https://www.777736225.com/shop/sandal-1/"))
    }

    @Test
    fun diagnostic_recorder_ignores_empty_reply_on_handoff_paused_silent_and_flags_gateway_auth_error() {
        var now = 1_765_800_000_000L
        val logger = SafeDiagnosticLogger(vault, { now++ }, context = context, initialDetailedEnabled = true)
        logger.clear()

        val silentBody = """
            {
              "ok": true,
              "reply": "",
              "trace": {
                "trace_id": "tr_silent_1",
                "steps": ["auth_ok", "handoff_paused_silent"]
              }
            }
        """.trimIndent()
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = logger,
            traceId = "tr_silent_1",
            operationType = "smart_advisor_reply",
            method = "POST",
            rawUrl = "https://www.777736225.com/wp-json/smart-advisor/v1/whatsapp/reply",
            result = HttpTransport.Result.Success(silentBody, 200, 120L),
            defaultStage = DiagnosticStage.STAGE_04_SERVER_RESPONSE,
            analyzedOutcome = ResponseOutcomeAnalyzer.analyze(200, silentBody, expectedReply = true),
            expectReplyPayload = true
        )
        val silentRecord = logger.traceRecords.value.last()
        assertEquals(DiagnosticOutcome.UNKNOWN, silentRecord.outcome)
        assertEquals(com.example.engine.DiagnosticCategory.STAGE_PIPELINE, silentRecord.category)
        assertFalse(silentRecord.anomalies.contains(DiagnosticAnomaly.EMPTY_REPLY))

        val authErrBody = """
            {
              "ok": true,
              "reply": "",
              "trace": {
                "trace_id": "tr_auth_err",
                "error_code": "gateway_failed_auth_error",
                "steps": ["auth_ok", "gateway_failed_auth_error"]
              }
            }
        """.trimIndent()
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = logger,
            traceId = "tr_auth_err",
            operationType = "smart_advisor_reply",
            method = "POST",
            rawUrl = "https://www.777736225.com/wp-json/smart-advisor/v1/whatsapp/reply",
            result = HttpTransport.Result.Success(authErrBody, 200, 150L),
            defaultStage = DiagnosticStage.STAGE_04_SERVER_RESPONSE,
            analyzedOutcome = ResponseOutcomeAnalyzer.analyze(200, authErrBody, expectedReply = true),
            expectReplyPayload = true
        )
        val authRecord = logger.traceRecords.value.last()
        assertEquals(DiagnosticAuthState.AUTH_REJECTED, authRecord.authState)
        assertEquals(DiagnosticOutcome.FAILURE, authRecord.outcome)
    }

    @Test
    fun pre_send_echo_prevents_false_manual_freeze_even_with_immediate_truncated_whatsapp_echo() = runTest {
        var now = 1_765_810_000_000L
        val prefs = context.getSharedPreferences("wa_rel_man_${System.nanoTime()}", Context.MODE_PRIVATE)
        val manualManager = HumanManualReplyPauseManager(context = null, overridePrefs = prefs, clockMs = { now })
        val handoffManager = HumanHandoffPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("wa_rel_hh_${System.nanoTime()}", Context.MODE_PRIVATE),
            clockMs = { now }
        )
        val json = Json { ignoreUnknownKeys = true }
        val transport = HttpTransport(OkHttpClient())
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), { now })
        val pendingCoord = PendingReplyCoordinator { now }
        val dispatcher = ReplyDispatcher(context, pendingCoord, idempotency)
        val diagLogger = SafeDiagnosticLogger(vault, { now })

        val longReply = "وعليكم السلام ورحمة الله وبركاته، تفضلوا نحن تحت خدمتكم في متجر افتح يا سمسم على مدار الساعة"
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "السلام عليكم",
                replyText = longReply,
                matchType = MatchType.CONTAINS,
                priority = 10,
                isEnabled = true
            )
        )

        val collab = SmartCollaborationCoordinator(
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(transport, vault),
            smartAdvisorClient = SmartAdvisorClient(transport, saPrefs, vault),
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            memoryOutboxCoordinator = null,
            secretVault = vault,
            serverRepo = EmptyServerRepo(),
            webhookClient = WebhookClient(transport, vault),
            diagnosticLogger = diagLogger,
            clockMs = { now }
        )
        val unified = UnifiedSmartReplyService(
            repository = repository,
            menuReplyManager = MenuReplyManager(db.menuReplyDao(), json),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(transport, vault),
            secretVault = vault,
            serverRepo = EmptyServerRepo(),
            webhookClient = WebhookClient(transport, vault),
            smartAdvisorClient = SmartAdvisorClient(transport, saPrefs, vault),
            smartAdvisorPrefs = saPrefs,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            clockMs = { now },
            diagnosticLogger = diagLogger
        )
        val autoReplyEngine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoord,
            menuReplyManager = MenuReplyManager(db.menuReplyDao(), json),
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(transport, vault),
            secretVault = vault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = collab,
            injectedUnifiedService = unified,
            clockMs = { now },
            diagnosticLogger = diagLogger,
            humanHandoffPauseManager = handoffManager,
            humanManualReplyPauseManager = manualManager
        )
        val coordinator = NotificationCoordinator(
            autoReplyEngine = autoReplyEngine,
            replyDispatcher = dispatcher,
            repository = repository,
            serverRepo = EmptyServerRepo(),
            webhookClient = WebhookClient(transport, vault),
            smartAdvisorClient = SmartAdvisorClient(transport, saPrefs, vault),
            smartAdvisorPrefs = saPrefs,
            idempotencyGuard = idempotency,
            rateLimiter = TokenBucketRateLimiter(100, 100, { now }),
            workManager = workManager,
            aiSettingsPrefs = aiSettingsPrefs,
            clockMs = { now },
            queueScheduler = null,
            conversationMemoryManager = memoryManager,
            diagnosticLogger = diagLogger,
            humanHandoffPauseManager = handoffManager,
            humanManualReplyPauseManager = manualManager
        )

        var selfEchoFrozeDuringSend: Boolean? = null
        val outcome = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn-pre-echo-1",
                notificationId = "501",
                senderName = "متجر افتح يا سمسم",
                rawTitle = "متجر افتح يا سمسم",
                phone = "+967777736225",
                messageText = "السلام عليكم",
                replyAction = buildDummyReplyAction(),
                contentIntent = buildDummyContentIntent(),
                directSendInvoker = { _, sentText ->
                    // Simulate WhatsApp firing immediate self-notification (truncated + missing phone)
                    // synchronously right inside actionIntent.send() before process() returns!
                    selfEchoFrozeDuringSend = coordinator.onSelfOutgoingNotification(
                        packageName = "com.whatsapp.w4b",
                        senderName = "متجر افتح يا سمسم",
                        rawTitle = "متجر افتح يا سمسم",
                        phone = "",
                        messageText = sentText.take(36) + "…"
                    )
                },
                messageTimestampMs = now
            )
        )

        assertTrue(outcome.isHandled)
        assertEquals(false, selfEchoFrozeDuringSend)
        assertEquals(0, manualManager.refreshActiveCount(15, now))
        assertFalse(diagLogger.traceRecords.value.any { it.operationType == "manual_reply_freeze_triggered" })

        // Verify genuine human manual reply still freezes as expected
        val humanFroze = coordinator.onSelfOutgoingNotification(
            packageName = "com.whatsapp.w4b",
            senderName = "متجر افتح يا سمسم",
            rawTitle = "متجر افتح يا سمسم",
            phone = "+967777736225",
            messageText = "رد يدوي مختلف تماماً من التاجر"
        )
        assertTrue(humanFroze)
        assertEquals(1, manualManager.refreshActiveCount(15, now))
        assertTrue(
            manualManager.isFrozen(
                ConversationKey.build("com.whatsapp.w4b", "متجر افتح يا سمسم", "+967777736225", isGroup = false),
                aiSettingsPrefs.current(),
                now
            ).isFrozen
        )
    }

    @Test
    fun dispatchProductReply_falls_back_to_DirectReply_when_accessibility_is_disconnected() = runTest {
        val validPng = Base64.getDecoder().decode(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
        )
        val okHttp = OkHttpClient.Builder()
            .addInterceptor { chain ->
                Response.Builder()
                    .request(chain.request())
                    .protocol(Protocol.HTTP_1_1)
                    .code(200)
                    .message("OK")
                    .header("Content-Type", "image/png")
                    .body(validPng.toResponseBody("image/png".toMediaType()))
                    .build()
            }
            .build()

        val pendingCoord = PendingReplyCoordinator()
        // Accessibility is explicitly NOT connected (production state when user hasn't enabled Accessibility)
        pendingCoord.setAccessibilityConnected(false)
        val idempotency = IdempotencyGuard(db.dedupKeyDao())
        val dispatcher = ReplyDispatcher(
            context = context,
            pendingReplyCoordinator = pendingCoord,
            idempotencyGuard = idempotency,
            productImageCacheManager = ProductImageCacheManager(context, okHttp)
        )
        val product = ProductMessage(
            productId = 101L,
            storeName = "متجر افتح يا سمسم",
            imageUrl = "https://www.777736225.com/wp-content/uploads/sandal.png",
            productName = "صندل رجالي طبي عصري",
            price = "7500",
            currency = "YER",
            productUrl = "https://www.777736225.com/shop/sandal/"
        )

        val msgKey = IdempotencyGuard.deriveMsgKey("com.whatsapp.w4b", "acc-off-1", "اشتي صندل رجالي")
        assertTrue(idempotency.tryAcquireReservation(msgKey))

        val directSendCount = AtomicInteger(0)
        var capturedDirectText = ""

        val outcome = dispatcher.dispatchProductReply(
            msgKey = msgKey,
            targetPackage = "com.whatsapp.w4b",
            senderName = "عميل",
            responseType = ResponseType.PRODUCT_IMAGE,
            productMessage = product,
            fallbackTextReply = product.buildTextFallbackReply(),
            replyAction = buildDummyReplyAction(),
            contentIntent = buildDummyContentIntent(),
            useAccessibilityFallback = true,
            directSendInvoker = { _, text ->
                directSendCount.incrementAndGet()
                capturedDirectText = text
            },
            contentSendInvoker = null // production path!
        )

        assertTrue(outcome is ReplyDispatcher.SendOutcome.Sent)
        val sent = outcome as ReplyDispatcher.SendOutcome.Sent
        assertFalse(sent.isHandoff)
        assertEquals("DirectReply-TextFallback", sent.deliveryMethod)
        assertEquals(1, directSendCount.get())
        assertTrue(capturedDirectText.contains("صندل رجالي طبي عصري"))
        assertEquals(0, pendingCoord.pendingCount())
    }
}
