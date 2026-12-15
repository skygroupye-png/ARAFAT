package com.example

import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.ActivityInfo
import android.content.pm.PackageInfo
import android.content.pm.ResolveInfo
import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.work.Configuration
import androidx.work.WorkManager
import com.example.data.backup.BackupManager
import com.example.data.contacts.ContactsManager
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.LeadStatus
import com.example.data.local.entity.PotentialCustomerEntity
import com.example.data.local.entity.ServerConfigEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.PurchaseIntentKeywordCategory
import com.example.data.preferences.PurchaseIntentKeywordsStore
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.ExternalChatLauncher
import com.example.engine.IdempotencyGuard
import com.example.engine.LaunchChatResult
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.PotentialCustomerTracker
import com.example.engine.PurchaseIntentClassifier
import com.example.engine.PurchaseIntentOutcomeCategory
import com.example.engine.ReplyDispatcher
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.worker.FollowUpScheduler
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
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
import org.robolectric.Shadows
import org.robolectric.annotation.Config
import java.io.File

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PotentialCustomersSuiteTest {

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var keywordsStore: PurchaseIntentKeywordsStore
    private lateinit var contactsManager: ContactsManager
    private lateinit var tracker: PotentialCustomerTracker
    private var nowMs: Long = 1_700_000_000_000L

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        db = Room.inMemoryDatabaseBuilder(context, AutoMateDatabase::class.java)
            .allowMainThreadQueries()
            .build()
        val dsFile = File(context.cacheDir, "test_pi_keywords_${System.nanoTime()}.preferences_pb")
        val dataStore = PreferenceDataStoreFactory.create(produceFile = { dsFile })
        keywordsStore = PurchaseIntentKeywordsStore(dataStore)
        contactsManager = ContactsManager(
            context = context,
            resolverProvider = { context.contentResolver },
            permissionChecker = { false }
        )
        tracker = PotentialCustomerTracker(
            dao = db.potentialCustomerDao(),
            keywordsStore = keywordsStore,
            contactsManager = contactsManager,
            clockMs = { nowMs }
        )
    }

    @After
    fun tearDown() {
        db.close()
    }

    private fun registerMockMessagingPackage(packageName: String, scheme: String, host: String? = null) {
        val shadowPm = Shadows.shadowOf(context.packageManager)
        val pkgInfo = PackageInfo().apply {
            this.packageName = packageName
        }
        shadowPm.installPackage(pkgInfo)

        val resolveInfo = ResolveInfo().apply {
            activityInfo = ActivityInfo().apply {
                this.packageName = packageName
                this.name = "$packageName.MainActivity"
            }
        }
        val filter = IntentFilter(Intent.ACTION_VIEW).apply {
            addCategory(Intent.CATEGORY_DEFAULT)
            addCategory(Intent.CATEGORY_BROWSABLE)
            addDataScheme(scheme)
            if (host != null) addDataAuthority(host, null)
        }
        val component = ComponentName(packageName, "$packageName.MainActivity")
        shadowPm.addActivityIfNotPresent(component)
        shadowPm.addIntentFilterForActivity(component, filter)
    }

    // 1. WhatsApp message containing «اشتي جوال سامسونج» classifies as potential customer
    @Test
    fun scenario_01_whatsapp_message_ashti_mobile_is_classified_and_saved() = runTest {
        val result = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_01",
                notificationId = "1",
                senderName = "محمد",
                rawTitle = "محمد",
                phone = "+967771234567",
                messageText = "اشتي جوال سامسونج",
                messageTimestampMs = nowMs
            )
        )

        assertNotNull(result)
        assertEquals(LeadChannel.WHATSAPP, result?.effectiveChannel())
        assertEquals("+967771234567", result?.phoneNumber)
        assertTrue(result?.matchedKeywordsList()?.contains("اشتي") == true)
        assertEquals(LeadStatus.NEW, result?.effectiveStatus())
        val saved = db.potentialCustomerDao().getAllOrderedByActivity()
        assertEquals(1, saved.size)
    }

    // 2. Telegram message containing «أريد أعرف السعر» classifies as potential customer
    @Test
    fun scenario_02_telegram_message_oreed_price_is_classified_and_saved() = runTest {
        val result = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "org.telegram.messenger",
                sbnKey = "tg_02",
                notificationId = "2",
                senderName = "خالد",
                rawTitle = "خالد",
                telegramUsername = "@khaled_store",
                telegramUserId = "987654321",
                telegramChatId = "987654321",
                messageText = "أريد أعرف السعر",
                messageTimestampMs = nowMs
            )
        )

        assertNotNull(result)
        assertEquals(LeadChannel.TELEGRAM, result?.effectiveChannel())
        assertEquals("@khaled_store", result?.telegramUsername)
        assertEquals("987654321", result?.telegramChatId)
        assertTrue(result?.matchedKeywordsList()?.contains("أريد") == true)
        assertEquals(PurchaseIntentOutcomeCategory.PRODUCT_INQUIRY.name, result?.intentCategory)
    }

    // 3. General price question without explicit intent («كم سعر هذا المنتج؟») is NOT a potential customer
    @Test
    fun scenario_03_general_inquiry_without_purchase_intent_is_not_classified_as_lead() = runTest {
        val classification = PurchaseIntentClassifier.classify("كم سعر هذا المنتج؟")
        assertFalse(classification.isPotentialCustomer)
        assertEquals(PurchaseIntentOutcomeCategory.GENERAL_INQUIRY, classification.category)

        val saved = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_03",
                notificationId = "3",
                senderName = "علي",
                rawTitle = "علي",
                phone = "+967771112233",
                messageText = "كم سعر هذا المنتج؟",
                messageTimestampMs = nowMs
            )
        )
        assertNull(saved)
        assertTrue(db.potentialCustomerDao().getAllOrderedByActivity().isEmpty())
    }

    // 4. Clear order inquiry («كيف أطلب؟») classifies with explicit order intent
    @Test
    fun scenario_04_how_to_order_is_classified_with_clear_order_intent() = runTest {
        val classification = PurchaseIntentClassifier.classify("كيف أطلب؟")
        assertTrue(classification.isPotentialCustomer)
        assertTrue(classification.isClearOrderIntent)
        assertEquals(PurchaseIntentOutcomeCategory.ORDER_INTENT, classification.category)
        assertTrue(classification.matchedKeywords.contains("كيف أطلب؟"))

        val saved = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_04",
                notificationId = "4",
                senderName = "فهد",
                rawTitle = "فهد",
                phone = "+966501234567",
                messageText = "كيف أطلب؟",
                messageTimestampMs = nowMs
            )
        )
        assertNotNull(saved)
        assertEquals(PurchaseIntentOutcomeCategory.ORDER_INTENT.name, saved?.intentCategory)
    }

    // 5. Non-purchase «أريد» or negated purchase phrases are NOT classified as potential customer
    @Test
    fun scenario_05_non_purchase_and_negated_phrases_are_rejected() = runTest {
        val nonBuyingCases = listOf(
            "أريد أنام بدري اليوم",
            "أريد أتكلم معك في موضوع خاص",
            "ما أريد أطلب الآن",
            "بطلت اشتري وشكراً",
            "أرسل لي اللوكيشن لو سمحت"
        )
        for (text in nonBuyingCases) {
            val res = PurchaseIntentClassifier.classify(text)
            assertFalse("Expected non-purchase for '$text'", res.isPotentialCustomer)
            val tracked = tracker.trackIfPotentialCustomer(
                NotificationPayload(
                    packageName = "com.whatsapp",
                    sbnKey = "wa_05_${text.hashCode()}",
                    notificationId = "5",
                    senderName = "سعيد",
                    rawTitle = "سعيد",
                    phone = "+967770001122",
                    messageText = text,
                    messageTimestampMs = nowMs
                )
            )
            assertNull("Should not store lead for '$text'", tracked)
        }
        assertTrue(db.potentialCustomerDao().getAllOrderedByActivity().isEmpty())
    }

    // 6. Repeat purchase-intent message from same customer updates single record instead of duplicating
    @Test
    fun scenario_06_repeat_message_from_same_customer_updates_existing_record() = runTest {
        val first = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_06",
                notificationId = "60",
                senderName = "ياسر",
                rawTitle = "ياسر",
                phone = "+967773334455",
                messageText = "ابغى سماعة بلوتوث",
                messageTimestampMs = nowMs
            )
        )
        assertNotNull(first)
        db.potentialCustomerDao().updateStatus(first!!.leadKey, LeadStatus.INTERESTED.name, nowMs)

        // Advance time beyond 60s dedup window with a new purchase-intent message
        nowMs += 120_000L
        val second = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_06",
                notificationId = "61",
                senderName = "ياسر",
                rawTitle = "ياسر",
                phone = "+967773334455",
                messageText = "احجز لي واحدة لو سمحت",
                messageTimestampMs = nowMs
            )
        )

        val all = db.potentialCustomerDao().getAllOrderedByActivity()
        assertEquals(1, all.size)
        assertEquals(first.leadKey, second?.leadKey)
        assertEquals("احجز لي واحدة لو سمحت", all.first().lastIntentMessage)
        assertEquals(2, all.first().messageCount)
        // User-selected status must be preserved across updates
        assertEquals(LeadStatus.INTERESTED, all.first().effectiveStatus())
        assertTrue(all.first().matchedKeywordsList().contains("احجز لي"))
    }

    // 7. Same phone number on WhatsApp and Telegram keeps two completely separate records
    @Test
    fun scenario_07_same_phone_on_whatsapp_and_telegram_creates_two_separate_records() = runTest {
        val waLead = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_07",
                notificationId = "71",
                senderName = "ناصر",
                rawTitle = "ناصر",
                phone = "+967775556677",
                messageText = "أريد أطلب هذا المنتج",
                messageTimestampMs = nowMs
            )
        )
        nowMs += 5_000L
        val tgLead = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "org.telegram.messenger",
                sbnKey = "tg_07",
                notificationId = "72",
                senderName = "ناصر",
                rawTitle = "ناصر",
                phone = "+967775556677",
                telegramUserId = "55112233",
                messageText = "عايز شاحن أصلي",
                messageTimestampMs = nowMs
            )
        )

        assertNotNull(waLead)
        assertNotNull(tgLead)
        assertNotEquals(waLead?.leadKey, tgLead?.leadKey)
        val all = db.potentialCustomerDao().getAllOrderedByActivity()
        assertEquals(2, all.size)
        assertEquals(LeadChannel.TELEGRAM, all[0].effectiveChannel()) // Most recent first
        assertEquals(LeadChannel.WHATSAPP, all[1].effectiveChannel())
    }

    // 8. Clicking WhatsApp customer prepares exact WhatsApp chat intent without dialer or prefilled message
    @Test
    fun scenario_08_whatsapp_chat_intent_uses_international_number_no_dialer_no_autosend() {
        registerMockMessagingPackage("com.whatsapp", "https", "api.whatsapp.com")

        val lead = PotentialCustomerEntity(
            leadKey = "WHATSAPP:phone:967771234567",
            channel = LeadChannel.WHATSAPP.name,
            packageName = "com.whatsapp",
            rawSenderName = "أحمد",
            phoneNumber = "+967 771 234 567",
            lastIntentMessage = "اشتي جوال",
            lastMessageTimestamp = nowMs,
            createdAt = nowMs,
            updatedAt = nowMs
        )

        val launch = ExternalChatLauncher.buildLaunchIntent(context, lead)
        assertTrue(launch is LaunchChatResult.Success)
        val success = launch as LaunchChatResult.Success
        assertEquals(Intent.ACTION_VIEW, success.intent.action)
        assertNotEquals(Intent.ACTION_DIAL, success.intent.action)
        assertEquals("com.whatsapp", success.intent.`package`)
        assertEquals("https://api.whatsapp.com/send?phone=967771234567", success.targetUri)
        assertFalse(success.targetUri.contains("text="))
        assertFalse(success.targetUri.startsWith("tel:"))
    }

    // 9. Clicking Telegram customer prepares Telegram direct conversation intent using username or chat/user ID
    @Test
    fun scenario_09_telegram_chat_intent_uses_username_or_chat_id_and_never_phone_dialer() {
        registerMockMessagingPackage("org.telegram.messenger", "tg")

        val leadWithUsername = PotentialCustomerEntity(
            leadKey = "TELEGRAM:user:ali_buyer",
            channel = LeadChannel.TELEGRAM.name,
            packageName = "org.telegram.messenger",
            rawSenderName = "علي",
            telegramUsername = "@ali_buyer",
            telegramUserId = "44556677",
            lastIntentMessage = "بدي عطر",
            lastMessageTimestamp = nowMs,
            createdAt = nowMs,
            updatedAt = nowMs
        )

        val usernameLaunch = ExternalChatLauncher.buildLaunchIntent(context, leadWithUsername)
        assertTrue(usernameLaunch is LaunchChatResult.Success)
        val s1 = usernameLaunch as LaunchChatResult.Success
        assertEquals("tg://resolve?domain=ali_buyer", s1.targetUri)
        assertEquals("org.telegram.messenger", s1.intent.`package`)

        val leadWithChatIdOnly = PotentialCustomerEntity(
            leadKey = "TELEGRAM:cid:99887766",
            channel = LeadChannel.TELEGRAM.name,
            packageName = "org.telegram.messenger",
            rawSenderName = "طارق",
            telegramChatId = "99887766",
            lastIntentMessage = "بطلب الآن",
            lastMessageTimestamp = nowMs,
            createdAt = nowMs,
            updatedAt = nowMs
        )
        val chatIdLaunch = ExternalChatLauncher.buildLaunchIntent(context, leadWithChatIdOnly)
        assertTrue(chatIdLaunch is LaunchChatResult.Success)
        val s2 = chatIdLaunch as LaunchChatResult.Success
        assertEquals("tg://openmessage?chat_id=99887766", s2.targetUri)
    }

    // 10. Unopenable Telegram chat (phone-only or missing ID) or local WhatsApp number shows clear Arabic error without crash
    @Test
    fun scenario_10_unopenable_chat_returns_clear_error_without_crash_or_wrong_fallback() {
        registerMockMessagingPackage("org.telegram.messenger", "tg")
        registerMockMessagingPackage("com.whatsapp", "https", "api.whatsapp.com")

        // Telegram with phone only and NO username / user_id / chat_id must NOT guess a dialer or wrong target
        val tgPhoneOnly = PotentialCustomerEntity(
            leadKey = "TELEGRAM:phone:967770001122",
            channel = LeadChannel.TELEGRAM.name,
            packageName = "org.telegram.messenger",
            rawSenderName = "مستخدم تيليجرام",
            phoneNumber = "+967770001122",
            lastIntentMessage = "أريد أطلب",
            lastMessageTimestamp = nowMs,
            createdAt = nowMs,
            updatedAt = nowMs
        )
        val tgError = ExternalChatLauncher.openOriginalChat(context, tgPhoneOnly)
        assertTrue(tgError is LaunchChatResult.Error)
        assertTrue((tgError as LaunchChatResult.Error).messageAr.isNotBlank())

        // WhatsApp with local-only phone (missing country code) must return a clear error
        val waLocalOnly = PotentialCustomerEntity(
            leadKey = "WHATSAPP:name:ahmed",
            channel = LeadChannel.WHATSAPP.name,
            packageName = "com.whatsapp",
            rawSenderName = "أحمد",
            phoneNumber = "0771234567",
            lastIntentMessage = "اشتري جوال",
            lastMessageTimestamp = nowMs,
            createdAt = nowMs,
            updatedAt = nowMs
        )
        val waError = ExternalChatLauncher.openOriginalChat(context, waLocalOnly)
        assertTrue(waError is LaunchChatResult.Error)
        assertTrue((waError as LaunchChatResult.Error).messageAr.contains("رمز الدولة"))
    }

    // 11. Adding or editing purchase-intent keywords takes immediate effect in classification
    @Test
    fun scenario_11_adding_or_editing_keywords_updates_classification_immediately() = runTest {
        val customMessage = "كم الحساب النهائي على هذه القطعة؟"
        val before = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_11",
                notificationId = "11",
                senderName = "كريم",
                rawTitle = "كريم",
                phone = "+967774445566",
                messageText = customMessage,
                messageTimestampMs = nowMs
            )
        )
        assertNull("Custom phrase not added yet should not trigger lead", before)

        val added = keywordsStore.addKeyword(
            phrase = "كم الحساب النهائي",
            category = PurchaseIntentKeywordCategory.ORDER_INTENT
        )
        assertTrue(added.isSuccess)

        nowMs += 2_000L
        val after = tracker.trackIfPotentialCustomer(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_11b",
                notificationId = "12",
                senderName = "كريم",
                rawTitle = "كريم",
                phone = "+967774445566",
                messageText = customMessage,
                messageTimestampMs = nowMs
            )
        )
        assertNotNull(after)
        assertTrue(after?.matchedKeywordsList()?.contains("كم الحساب النهائي") == true)

        // Disabling that keyword immediately stops matching
        keywordsStore.toggleKeyword(added.getOrThrow().id, false)
        nowMs += 2_000L
        val afterDisable = PurchaseIntentClassifier.classify(
            message = customMessage,
            keywordRules = keywordsStore.getCurrentKeywords()
        )
        assertFalse(afterDisable.isPotentialCustomer)
    }

    // 12. Duplicate identical notification delivery is ignored cleanly
    @Test
    fun scenario_12_duplicate_identical_notification_delivery_is_ignored() = runTest {
        val payload = NotificationPayload(
            packageName = "com.whatsapp",
            sbnKey = "wa_12",
            notificationId = "120",
            senderName = "بلال",
            rawTitle = "بلال",
            phone = "+967778889900",
            messageText = "أبغى أطلب ساعة ذكية",
            messageTimestampMs = nowMs
        )

        val first = tracker.trackIfPotentialCustomer(payload, msgKey = "dedup_same_msg")
        val duplicateSameKey = tracker.trackIfPotentialCustomer(payload, msgKey = "dedup_same_msg")

        // Even with a different msgKey within 60 seconds and identical normalized text
        nowMs += 10_000L
        val duplicateWithinWindow = tracker.trackIfPotentialCustomer(
            payload.copy(messageText = "  ابغى  اطلب ساعة ذكية "),
            msgKey = "dedup_other_key"
        )

        assertNotNull(first)
        assertEquals(first?.leadKey, duplicateSameKey?.leadKey)
        assertEquals(first?.leadKey, duplicateWithinWindow?.leadKey)

        val all = db.potentialCustomerDao().getAllOrderedByActivity()
        assertEquals(1, all.size)
        assertEquals(1, all.first().messageCount)
    }

    // Bonus integration test: NotificationCoordinator captures potential customer even when auto-reply is off,
    // and ignores group chats and system notifications
    @Test
    fun integration_notification_coordinator_tracks_leads_without_breaking_reply_flow() = runTest {
        val settingsStore = SettingsDataStore(context)
        settingsStore.setAutoReplyEnabled(false)
        val testJson = Json { ignoreUnknownKeys = true }
        val repo = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsStore,
            backupManager = BackupManager(context, testJson)
        )
        val idempotencyGuard = IdempotencyGuard(db.dedupKeyDao()) { nowMs }
        val pendingCoordinator = PendingReplyCoordinator()
        val dispatcher = ReplyDispatcher(context, pendingCoordinator, idempotencyGuard)
        val vault = SecretVault(
            context,
            context.getSharedPreferences("pc_vault_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        val saPrefs = SmartAdvisorPrefs(
            context,
            context.getSharedPreferences("pc_sa_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        val aiPrefs = AiSettingsPrefs(
            context,
            context.getSharedPreferences("pc_ai_${System.nanoTime()}", Context.MODE_PRIVATE)
        )
        val transport = HttpTransport()
        val workManager = runCatching { WorkManager.getInstance(context) }.getOrElse {
            WorkManager.initialize(
                context,
                Configuration.Builder().setExecutor { r -> r.run() }.build()
            )
            WorkManager.getInstance(context)
        }
        val engine = AutoReplyEngine(
            repository = repo,
            pendingReplyCoordinator = pendingCoordinator,
            menuReplyManager = MenuReplyManager(db.menuReplyDao(), testJson),
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiPrefs,
            aiReplyEngine = AIReplyEngine(transport, vault),
            secretVault = vault,
            replyDispatcher = dispatcher
        )
        val fakeServerRepo = object : ServerConfigRepository {
            private val flow = MutableStateFlow<ServerConfigEntity?>(null)
            override fun observe(): Flow<ServerConfigEntity?> = flow
            override suspend fun get(): ServerConfigEntity? = flow.value
            override suspend fun save(config: ServerConfigEntity) { flow.value = config }
        }
        val coordinator = NotificationCoordinator(
            autoReplyEngine = engine,
            replyDispatcher = dispatcher,
            repository = repo,
            serverRepo = fakeServerRepo,
            webhookClient = WebhookClient(transport, vault),
            smartAdvisorClient = SmartAdvisorClient(transport, saPrefs, vault),
            smartAdvisorPrefs = saPrefs,
            idempotencyGuard = idempotencyGuard,
            rateLimiter = TokenBucketRateLimiter(10, 10) { nowMs },
            workManager = workManager,
            aiSettingsPrefs = aiPrefs,
            clockMs = { nowMs },
            queueScheduler = null,
            potentialCustomerTracker = tracker
        )

        // Direct WhatsApp message with purchase intent should be captured even with auto-reply disabled
        val dmOutcome = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_coord_1",
                notificationId = "901",
                senderName = "سالم",
                rawTitle = "سالم",
                phone = "+967779990011",
                messageText = "ودي احجز لي جوال ايفون",
                messageTimestampMs = nowMs
            )
        )
        assertFalse(dmOutcome.isHandled)

        // Group chat message should be ignored by PotentialCustomerTracker
        coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "wa_coord_group",
                notificationId = "902",
                senderName = "مجموعة التسوق",
                rawTitle = "سالم",
                groupName = "مجموعة التسوق",
                isGroup = true,
                messageText = "أريد أطلب جوال",
                messageTimestampMs = nowMs
            )
        )

        val leads = db.potentialCustomerDao().getAllOrderedByActivity()
        assertEquals(1, leads.size)
        assertEquals("سالم", leads.first().rawSenderName)
        assertEquals("+967779990011", leads.first().phoneNumber)
    }
}
