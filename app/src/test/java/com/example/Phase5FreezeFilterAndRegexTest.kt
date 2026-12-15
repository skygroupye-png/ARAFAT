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
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ConversationKey
import com.example.engine.ConversationMemoryManager
import com.example.engine.HumanHandoffPauseManager
import com.example.engine.HumanManualReplyPauseManager
import com.example.engine.IdempotencyGuard
import com.example.engine.InboundMessageCoalescer
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationEventClassifier
import com.example.engine.NotificationEventInput
import com.example.engine.NotificationEventType
import com.example.engine.NotificationFilterAction
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.RuleMatcher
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
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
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

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class Phase5FreezeFilterAndRegexTest {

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
        private val flow = MutableStateFlow<com.example.data.local.entity.ServerConfigEntity?>(null)
        override fun observe(): Flow<com.example.data.local.entity.ServerConfigEntity?> = flow
        override suspend fun get() = flow.value
        override suspend fun save(config: com.example.data.local.entity.ServerConfigEntity) {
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
        settingsStore.setReplyInGroups(true)
        settingsStore.toggleSupportedPackage("com.whatsapp", true)
        settingsStore.toggleSupportedPackage("com.whatsapp.w4b", true)
        settingsStore.toggleSupportedPackage("org.telegram.messenger", true)

        vault = SecretVault(
            context,
            context.getSharedPreferences("p5_vault_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("p5_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("p5_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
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
            910,
            Intent("com.example.ACTION_P5_TEST"),
            PendingIntent.FLAG_IMMUTABLE
        )
        return Notification.Action.Builder(0, "Reply", pi)
            .addRemoteInput(remoteInput)
            .build()
    }

    private fun buildCoordinator(
        manualPauseManager: HumanManualReplyPauseManager,
        coalescer: InboundMessageCoalescer,
        nowProvider: () -> Long
    ): Pair<NotificationCoordinator, SafeDiagnosticLogger> {
        val json = Json { ignoreUnknownKeys = true }
        val transport = HttpTransport(OkHttpClient())
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), nowProvider)
        val pendingCoordinator = PendingReplyCoordinator()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotency)
        val menuManager = MenuReplyManager(db.menuReplyDao(), json)
        val followUpScheduler = FollowUpScheduler(workManager, db.followUpDao())
        val webhookClient = WebhookClient(transport, vault)
        val saClient = SmartAdvisorClient(transport, saPrefs, vault)
        val aiReplyEngine = AIReplyEngine(transport, vault)
        val serverRepo = EmptyServerRepo()
        val diagnosticLogger = SafeDiagnosticLogger(vault, nowProvider)
        val handoffPauseManager = HumanHandoffPauseManager(
            context = null,
            overridePrefs = context.getSharedPreferences("p5_hh_${System.nanoTime()}", Context.MODE_PRIVATE),
            clockMs = nowProvider
        )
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
            humanHandoffPauseManager = handoffPauseManager,
            humanManualReplyPauseManager = manualPauseManager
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
            conversationMemoryManager = memoryManager,
            diagnosticLogger = diagnosticLogger,
            humanHandoffPauseManager = handoffPauseManager,
            humanManualReplyPauseManager = manualPauseManager,
            inboundMessageCoalescer = coalescer
        )
        return coordinator to diagnosticLogger
    }

    @Test
    fun manual_reply_freeze_is_isolated_by_app_source_and_conversation_echo_immune_and_auto_expires() = runTest {
        var now = 1_700_000_000_000L
        val prefs = context.getSharedPreferences("p5_manual_${System.nanoTime()}", Context.MODE_PRIVATE)
        val manualManager = HumanManualReplyPauseManager(context = null, overridePrefs = prefs, clockMs = { now })
        val coalescer = InboundMessageCoalescer(
            scope = CoroutineScope(SupervisorJob() + Dispatchers.Default),
            debounceMs = 60_000L
        )
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "السعر",
                replyText = "السعر 99 ريال",
                matchType = MatchType.CONTAINS,
                priority = 10,
                isEnabled = true
            )
        )

        val (coordinator, diagLogger) = buildCoordinator(manualManager, coalescer) { now }

        // Queue a coalesced inbound message in WhatsApp Business DM with +967770111222
        val targetConvKey = ConversationKey.build(
            packageName = "com.whatsapp.w4b",
            senderName = "+967 770 111 222",
            phone = "+967770111222",
            isGroup = false
        )
        coalescer.submit(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_burst_1",
                notificationId = "100",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "كم السعر",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        ) { }
        assertEquals(1, coalescer.pendingCount())

        // 1. Human manually replies on WhatsApp Business -> MUST freeze ONLY target conversation AND cancel coalescer
        now += 1_000L
        val froze = coordinator.onSelfOutgoingNotification(
            packageName = "com.whatsapp.w4b",
            senderName = "+967 770 111 222",
            rawTitle = "+967 770 111 222",
            phone = "+967770111222",
            messageText = "حياك الله أخي، بخصوص طلبك أبشر"
        )
        assertTrue(froze)
        assertEquals(0, coalescer.pendingCount())
        assertEquals(1, manualManager.refreshActiveCount(15, now))
        assertTrue(diagLogger.traceRecords.value.any { it.operationType == "manual_reply_freeze_triggered" })

        // 2. Incoming message on the FROZEN conversation -> MUST BE SKIPPED with STATUS_SKIPPED_MANUAL_FREEZE
        now += 5_000L
        val frozenSkip = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_frozen_in",
                notificationId = "101",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "كم السعر؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertFalse(frozenSkip.isHandled)
        assertEquals(MessageQueueWorker.STATUS_SKIPPED_MANUAL_FREEZE, frozenSkip.deliveryMethod)

        // 3. Same phone number on PERSONAL WhatsApp (different app) MUST NOT be frozen!
        val otherAppAllowed = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn_other_app",
                notificationId = "102",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "كم السعر؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(otherAppAllowed.isHandled)
        assertEquals("السعر 99 ريال", otherAppAllowed.replyText)

        // 4. Same app WhatsApp Business in a GROUP chat (different source) MUST NOT be frozen!
        val groupAllowed = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_group_in",
                notificationId = "103",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                groupName = "مجموعة العروض",
                isGroup = true,
                messageText = "كم السعر الآن؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(groupAllowed.isHandled)

        // 5. Bot's own outgoing echo on Telegram MUST NOT freeze Telegram conversation!
        val tgConvKey = ConversationKey.build("org.telegram.messenger", "خالد", isGroup = false)
        coordinator.recordOutgoingReply("org.telegram.messenger", "خالد", "السعر 99 ريال")
        now += 1_000L
        val echoFroze = coordinator.onSelfOutgoingNotification(
            packageName = "org.telegram.messenger",
            senderName = "خالد",
            rawTitle = "خالد",
            messageText = "السعر 99 ريال"
        )
        assertFalse(echoFroze)
        assertFalse(manualManager.isFrozen(tgConvKey, aiSettingsPrefs.current(), now).isFrozen)

        // 6. After 15 minutes pass, freeze on targetConvKey expires automatically and replies resume!
        now += 16 * 60_000L
        assertFalse(manualManager.isFrozen(targetConvKey, aiSettingsPrefs.current(), now).isFrozen)
        val afterExpiry = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp.w4b",
                sbnKey = "sbn_after_expiry",
                notificationId = "104",
                senderName = "+967 770 111 222",
                rawTitle = "+967 770 111 222",
                phone = "+967770111222",
                messageText = "كم السعر بعد الانتهاء؟",
                replyAction = buildDummyReplyAction(),
                directSendInvoker = { _, _ -> },
                messageTimestampMs = now
            )
        )
        assertTrue(afterExpiry.isHandled)
        coalescer.cancelAll()
    }

    @Test
    fun notification_event_classifier_filters_confirmed_comments_and_statuses_without_blocking_dms() {
        // 1. Confirmed comment channel WITH inline reply action -> MUST SKIP (does NOT rely on replyAction alone)
        val igCommentWithReply = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "com.instagram.android",
                channelId = "ig_comments",
                title = "ahmed",
                subText = "التعليقات",
                hasMessagingStyle = false,
                hasReplyAction = true
            )
        )
        assertEquals(NotificationFilterAction.SKIP, igCommentWithReply.action)
        assertEquals(NotificationEventType.COMMENT, igCommentWithReply.eventType)
        assertTrue(igCommentWithReply.reasonCode.isNotBlank())

        // 2. Confirmed WhatsApp/Instagram status/story update -> MUST SKIP
        val waStatus = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "com.whatsapp",
                channelId = "status_updates",
                title = "سارة",
                subText = "تحديثات الحالة",
                hasMessagingStyle = false,
                hasReplyAction = false
            )
        )
        assertEquals(NotificationFilterAction.SKIP, waStatus.action)
        assertEquals(NotificationEventType.STATUS_OR_STORY, waStatus.eventType)

        // 3. Valid private DM even WITHOUT inline replyAction -> MUST ALLOW (never drops DM because replyAction == null)
        val privateDmNoAction = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "org.telegram.messenger",
                channelId = "PRIVATE_CHATS_CHANNEL",
                category = Notification.CATEGORY_MESSAGE,
                title = "محمد علي",
                hasMessagingStyle = false,
                hasReplyAction = false
            )
        )
        assertEquals(NotificationFilterAction.ALLOW, privateDmNoAction.action)
        assertEquals(NotificationEventType.PRIVATE_OR_GROUP_CHAT, privateDmNoAction.eventType)

        // 4. Genuine MessagingStyle DM where contact name or text looks similar -> MUST ALLOW
        val verifiedDm = NotificationEventClassifier.classify(
            NotificationEventInput(
                packageName = "com.whatsapp.w4b",
                channelId = "individual_chat_defaults",
                category = Notification.CATEGORY_MESSAGE,
                title = "مركز الحالة والتعليقات",
                hasMessagingStyle = true,
                hasReplyAction = true
            )
        )
        assertEquals(NotificationFilterAction.ALLOW, verifiedDm.action)
        assertEquals("verified_messaging_style_chat", verifiedDm.reasonCode)
    }

    @Test
    fun rule_matcher_preserves_descending_priority_and_rejects_unsafe_regex() {
        val broad = ReplyRuleEntity(
            id = 1,
            keyword = "الشحن",
            replyText = "رد عام عن الشحن",
            matchType = MatchType.CONTAINS,
            priority = 10,
            isEnabled = true
        )
        val specificHigher = ReplyRuleEntity(
            id = 2,
            keyword = "الشحن السريع",
            replyText = "رد مخصص للشحن السريع",
            matchType = MatchType.EXACT,
            priority = 100,
            isEnabled = true
        )
        val winner = RuleMatcher.findBestMatch("الشحن السريع", listOf(broad, specificHigher))
        assertNotNull(winner)
        assertEquals(2L, winner!!.id)

        assertFalse(RuleMatcher.isSafeRegexPattern("(.*)+foo"))
        assertFalse(RuleMatcher.isSafeRegexPattern("[broken("))
        assertFalse(RuleMatcher.isSafeRegexPattern("a".repeat(250)))
        assertTrue(RuleMatcher.isSafeRegexPattern("""^طلب\s+#?\d+$"""))

        val unsafeRule = ReplyRuleEntity(
            id = 3,
            keyword = "(.*)+foo",
            replyText = "unsafe",
            matchType = MatchType.REGEX,
            priority = 999,
            isEnabled = true
        )
        assertFalse(RuleMatcher.matchesRule("foo bar", unsafeRule))
    }

    @Test
    fun ai_settings_viewmodel_persists_manual_freeze_controls_and_clears_active_freezes() {
        var now = 1_700_000_000_000L
        val manualPrefs = context.getSharedPreferences("p5_vm_manual_${System.nanoTime()}", Context.MODE_PRIVATE)
        val manualManager = HumanManualReplyPauseManager(context = null, overridePrefs = manualPrefs, clockMs = { now })
        manualManager.freeze("com.whatsapp.w4b|dm|+967700000333", 30, now)

        val vm = AISettingsViewModel(
            aiSettingsPrefs = aiSettingsPrefs,
            vault = vault,
            aiReplyEngine = AIReplyEngine(HttpTransport(OkHttpClient()), vault),
            humanHandoffPauseManager = null,
            humanManualReplyPauseManager = manualManager
        )
        assertEquals(1, vm.uiState.value.activeManualFreezeCount)
        vm.selectManualReplyFreezeMinutes(60)
        vm.setPauseOnManualReplyEnabled(false)
        assertFalse(aiSettingsPrefs.current().pauseOnManualReplyEnabled)
        assertEquals(60, aiSettingsPrefs.current().manualReplyFreezeMinutes)

        vm.clearAllManualFreezes()
        assertEquals(0, vm.uiState.value.activeManualFreezeCount)
    }
}
