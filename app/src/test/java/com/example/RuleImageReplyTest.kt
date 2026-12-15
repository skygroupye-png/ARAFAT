package com.example

import android.app.Notification
import android.app.PendingIntent
import android.app.RemoteInput
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.view.accessibility.AccessibilityNodeInfo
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
import com.example.engine.ConversationMemoryManager
import com.example.engine.IdempotencyGuard
import com.example.engine.ImageDeliveryState
import com.example.engine.IncomingNotificationMessage
import com.example.engine.LocalOutcome
import com.example.engine.MenuReplyManager
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ReplyDispatcher
import com.example.engine.ReplySourceCategory
import com.example.engine.UnifiedReplyTester
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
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
import java.io.File
import java.util.Base64
import java.util.concurrent.atomic.AtomicInteger

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class RuleImageReplyTest {

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsDataStore: SettingsDataStore
    private lateinit var repository: AutoMateRepository
    private lateinit var aiSettingsPrefs: AiSettingsPrefs
    private lateinit var secretVault: SecretVault
    private lateinit var smartAdvisorPrefs: SmartAdvisorPrefs
    private lateinit var guard: IdempotencyGuard
    private lateinit var pendingCoordinator: PendingReplyCoordinator
    private lateinit var menuReplyManager: MenuReplyManager
    private lateinit var memoryManager: ConversationMemoryManager
    private lateinit var serverRepo: ServerConfigRepository
    private lateinit var workManager: WorkManager

    private val fakeNowMs = 1_760_000_000_000L
    private val testJson = Json { ignoreUnknownKeys = true }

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

        repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsDataStore,
            backupManager = BackupManager(context, testJson),
            replyTemplateDao = db.replyTemplateDao()
        )
        secretVault = SecretVault(
            context,
            context.getSharedPreferences("rule_img_v_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        aiSettingsPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("rule_img_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        smartAdvisorPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("rule_img_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        guard = IdempotencyGuard(db.dedupKeyDao(), clockMs = { fakeNowMs })
        pendingCoordinator = PendingReplyCoordinator(clockMs = { fakeNowMs })
        menuReplyManager = MenuReplyManager(db.menuReplyDao(), testJson)
        memoryManager = ConversationMemoryManager(db.conversationContextDao(), secretVault, clockMs = { fakeNowMs })
        serverRepo = object : ServerConfigRepository {
            private val flow = MutableStateFlow<ServerConfigEntity?>(null)
            override fun observe(): Flow<ServerConfigEntity?> = flow
            override suspend fun get(): ServerConfigEntity? = flow.value
            override suspend fun save(config: ServerConfigEntity) {
                flow.value = config
            }
        }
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
        settingsDataStore.setAutoReplyEnabled(false)
        db.close()
    }

    @Test
    fun `persistPickedImage copies local image to rule_images and resolveForLocalOrRemoteUri validates it`() = runTest {
        val srcFile = createTempPngFile("picked_sample.png")
        val persistedUriStr = ProductImageCacheManager.persistPickedImage(context, Uri.fromFile(srcFile))
        assertNotNull(persistedUriStr)
        assertTrue(persistedUriStr!!.startsWith("file://"))
        assertTrue(persistedUriStr.contains("/rule_images/"))

        val persistedFile = File(Uri.parse(persistedUriStr).path!!)
        assertTrue(persistedFile.exists())

        val cacheManager = ProductImageCacheManager(context, OkHttpClient())
        val resolved = cacheManager.resolveForLocalOrRemoteUri(persistedUriStr)
        assertTrue(resolved is ProductImageCacheManager.CacheResult.Ready)
        assertEquals("image/png", (resolved as ProductImageCacheManager.CacheResult.Ready).mimeType)

        val missing = cacheManager.resolveForLocalOrRemoteUri("file:///nonexistent/missing.png")
        assertTrue(missing is ProductImageCacheManager.CacheResult.Rejected)

        persistedFile.delete()
        srcFile.delete()
    }

    @Test
    fun `UnifiedReplyTester strips redundant image placeholder and keeps imageUri for simulator and inspection`() = runTest {
        val imgFile = createTempPngFile("sim_rule.png")
        val imgUri = Uri.fromFile(imgFile).toString()
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "1",
                replyText = "[صورة]",
                matchType = MatchType.EXACT,
                isEnabled = true,
                priority = 10,
                replyType = ReplyRuleEntity.REPLY_TYPE_IMAGE,
                imageUri = imgUri
            )
        )

        val tester = buildUnifiedTester()
        val result = tester.evaluate("1")
        assertTrue(result.matched)
        assertEquals(ReplySourceCategory.LOCAL_RULE, result.sourceCategory)
        assertEquals(imgUri, result.imageUri)
        assertFalse(result.replyText.contains("[صورة] [صورة]"))
        assertEquals("رد بصورة", result.replyText)

        val sim = tester.evaluateKeywordRulesAndAiPreview("1")
        assertNotNull(sim.winningRule)
        assertEquals(imgUri, sim.winningRule!!.imageUri)
        assertEquals("", sim.winningRule!!.resolvedReplyText)

        imgFile.delete()
    }

    @Test
    fun `AutoReplyEngine dispatches REPLY_TYPE_IMAGE and REPLY_TYPE_BOTH via ReplyDispatcher handoff and falls back on BOTH`() = runTest {
        val imgFile = createTempPngFile("whatsapp_rule.png")
        val imgUri = Uri.fromFile(imgFile).toString()

        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "كتالوج",
                replyText = "[صورة]",
                matchType = MatchType.CONTAINS,
                isEnabled = true,
                priority = 10,
                replyType = ReplyRuleEntity.REPLY_TYPE_IMAGE,
                imageUri = imgUri
            )
        )
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "عرض",
                replyText = "تفاصيل العرض الخاص",
                matchType = MatchType.CONTAINS,
                isEnabled = true,
                priority = 10,
                replyType = ReplyRuleEntity.REPLY_TYPE_BOTH,
                imageUri = imgUri
            )
        )

        val cacheManager = ProductImageCacheManager(
            context,
            OkHttpClient(),
            cacheRootDir = File(context.cacheDir, "rule_test_cache_${System.nanoTime()}")
        )
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, guard, cacheManager)
        val engine = buildAutoReplyEngine(dispatcher)

        val handoffs = AtomicInteger(0)
        val directTexts = mutableListOf<String>()

        val imageOutcome = engine.processIncomingMessage(
            IncomingNotificationMessage(
                packageName = "com.whatsapp",
                senderName = "أحمد",
                messageText = "كتالوج",
                isGroup = false,
                replyAction = buildDummyReplyAction(),
                contentIntent = buildDummyContentIntent(),
                msgKey = "rule-img-1",
                directSendInvoker = { _, text -> directTexts += text },
                contentSendInvoker = { handoffs.incrementAndGet() }
            )
        )
        assertTrue(imageOutcome is LocalOutcome.Handled)
        assertEquals("Accessibility-RuleImage", (imageOutcome as LocalOutcome.Handled).deliveryMethod)
        assertTrue(imageOutcome.isHandoff)
        assertEquals(1, handoffs.get())
        val queuedImageOnly = pendingCoordinator.peekValidForPackage("com.whatsapp")
        assertNotNull(queuedImageOnly)
        assertEquals("", queuedImageOnly!!.replyText)
        assertFalse(queuedImageOnly.requireCaptionBeforeSend)
        pendingCoordinator.clear()

        // REPLY_TYPE_BOTH with Accessibility enabled -> single image+caption handoff (not double reply!)
        val bothOutcome = engine.processIncomingMessage(
            IncomingNotificationMessage(
                packageName = "com.whatsapp",
                senderName = "سارة",
                messageText = "عرض",
                isGroup = false,
                replyAction = buildDummyReplyAction(),
                contentIntent = buildDummyContentIntent(),
                msgKey = "rule-both-1",
                directSendInvoker = { _, text -> directTexts += text },
                contentSendInvoker = { handoffs.incrementAndGet() }
            )
        )
        assertTrue(bothOutcome is LocalOutcome.Handled)
        assertEquals(2, handoffs.get())
        assertTrue(directTexts.isEmpty())
        val queuedBoth = pendingCoordinator.peekValidForPackage("com.whatsapp")
        assertNotNull(queuedBoth)
        assertEquals("تفاصيل العرض الخاص", queuedBoth!!.replyText)
        assertTrue(queuedBoth.requireCaptionBeforeSend)
        pendingCoordinator.clear()

        // REPLY_TYPE_BOTH when Accessibility fallback is off -> clean DirectReply text fallback
        settingsDataStore.setUseAccessibilityFallback(false)
        val fallbackOutcome = engine.processIncomingMessage(
            IncomingNotificationMessage(
                packageName = "com.whatsapp",
                senderName = "علي",
                messageText = "عرض",
                isGroup = false,
                replyAction = buildDummyReplyAction(),
                contentIntent = buildDummyContentIntent(),
                msgKey = "rule-both-fallback-1",
                directSendInvoker = { _, text -> directTexts += text },
                contentSendInvoker = { handoffs.incrementAndGet() }
            )
        )
        assertTrue(fallbackOutcome is LocalOutcome.Handled)
        assertEquals(listOf("تفاصيل العرض الخاص"), directTexts)
        assertEquals(ImageDeliveryState.QUEUED, pendingCoordinator.getDeliveryState("rule-both-fallback-1") ?: ImageDeliveryState.QUEUED)

        imgFile.delete()
    }

    private fun buildUnifiedTester(): UnifiedReplyTester {
        val noOpTransport = object : HttpTransport() {
            override suspend fun execute(
                url: String,
                method: String,
                headers: Map<String, String>,
                body: String?,
                contentType: String,
                maxAttempts: Int,
                timeoutSeconds: Int,
                idempotencyKey: String?
            ): Result = Result.Failure("unused", 500, 1L)
        }
        return UnifiedReplyTester(
            repository = repository,
            menuReplyManager = menuReplyManager,
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(noOpTransport, secretVault),
            secretVault = secretVault,
            serverRepo = serverRepo,
            webhookClient = WebhookClient(noOpTransport, secretVault, smartAdvisorPrefs),
            smartAdvisorClient = SmartAdvisorClient(noOpTransport, smartAdvisorPrefs, secretVault),
            smartAdvisorPrefs = smartAdvisorPrefs,
            conversationMemoryManager = memoryManager
        )
    }

    private fun buildAutoReplyEngine(dispatcher: ReplyDispatcher): AutoReplyEngine {
        val noOpTransport = object : HttpTransport() {
            override suspend fun execute(
                url: String,
                method: String,
                headers: Map<String, String>,
                body: String?,
                contentType: String,
                maxAttempts: Int,
                timeoutSeconds: Int,
                idempotencyKey: String?
            ): Result = Result.Failure("unused", 500, 1L)
        }
        return AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoordinator,
            menuReplyManager = menuReplyManager,
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(noOpTransport, secretVault),
            secretVault = secretVault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager
        )
    }

    private fun createTempPngFile(name: String): File {
        val validPngBase64 =
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2Z0AAAAASUVORK5CYII="
        val bytes = Base64.getDecoder().decode(validPngBase64)
        val file = File(context.cacheDir, name)
        file.writeBytes(bytes)
        return file
    }

    private fun buildDummyReplyAction(): Notification.Action {
        val pending = PendingIntent.getBroadcast(
            context,
            4001,
            Intent("com.example.TEST_DIRECT_REPLY"),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        val remoteInput = RemoteInput.Builder("key_text_reply").setLabel("Reply").build()
        return Notification.Action.Builder(null, "Reply", pending)
            .addRemoteInput(remoteInput)
            .build()
    }

    private fun buildDummyContentIntent(): PendingIntent {
        return PendingIntent.getActivity(
            context,
            4002,
            Intent("com.example.TEST_OPEN_CHAT"),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
    }
}
