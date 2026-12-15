package com.example

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.platform.UriHandler
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.LayoutDirection
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.work.Configuration
import androidx.work.WorkManager
import com.example.data.backup.BackupManager
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.ServerConfigEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.data.repository.ServerConfigRepository
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.AutoReplyEngine
import com.example.engine.CategoryCardPayload
import com.example.engine.ConversationMemoryManager
import com.example.engine.IdempotencyGuard
import com.example.engine.MenuReplyManager
import com.example.engine.NotificationCoordinator
import com.example.engine.NotificationPayload
import com.example.engine.PendingReplyCoordinator
import com.example.engine.ProductMessage
import com.example.engine.ReplyDispatcher
import com.example.engine.ResponseType
import com.example.media.ProductImageCacheManager
import com.example.network.HttpTransport
import com.example.network.TokenBucketRateLimiter
import com.example.network.WebhookClient
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.ui.components.AlternativeProductsSection
import com.example.ui.components.CategoryIntroCard
import com.example.ui.components.MatchedProductCard
import com.example.ui.theme.AutoMateTheme
import com.example.worker.FollowUpScheduler
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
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
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class UnifiedCategoryProductCardTest {

    @get:Rule
    val composeRule = createComposeRule()

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var settingsDataStore: SettingsDataStore
    private lateinit var workManager: WorkManager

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
        settingsDataStore.setDrivingModeEnabled(false)
        db.close()
    }

    @Test
    fun `category card renders with product card design, opens category URL on click, and never mixes product and category data`() {
        val openedUris = mutableListOf<String>()
        val copiedTexts = mutableListOf<String>()
        val fakeUriHandler = object : UriHandler {
            override fun openUri(uri: String) {
                openedUris += uri
            }
        }

        val categoryUrl = "https://store.example.test/product-category/mens-perfumes/"
        val altProduct1Url = "https://store.example.test/product/dior-sauvage-edp/"
        val altProduct2Url = "https://store.example.test/product/bleu-de-chanel/"

        val categoryCard = CategoryCardPayload(
            categoryId = 101L,
            title = "عطور رجالية",
            subtitle = "العطور > عطور رجالية",
            url = categoryUrl,
            imageUrl = "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
            productCount = 3
        )
        val alternatives = listOf(
            ProductMessage(
                productId = 1002L,
                storeName = "متجر العطور",
                imageUrl = "https://store.example.test/wp-content/uploads/sauvage.jpg",
                productName = "عطر ديور سوفاج او دو بارفان",
                price = "460",
                currency = "ر.س",
                shortDescription = "عطر رجالي فواح وثابت",
                productUrl = altProduct1Url,
                isAlternative = true,
                alternativeFor = "عطر جيفنشي جنتلمان",
                alternativeReasons = listOf("نفس الفئة"),
                priceNumeric = 460.0
            ),
            ProductMessage(
                productId = 1003L,
                storeName = "متجر العطور",
                imageUrl = "https://store.example.test/wp-content/uploads/bleu.jpg",
                productName = "عطر شانيل بلو دي شانيل",
                price = "510",
                currency = "ر.س",
                shortDescription = "عطر رجالي أنيق",
                productUrl = altProduct2Url,
                isAlternative = true,
                alternativeFor = "عطر جيفنشي جنتلمان",
                alternativeReasons = listOf("بديل مقارب"),
                priceNumeric = 510.0
            )
        )

        composeRule.setContent {
            AutoMateTheme {
                CompositionLocalProvider(
                    LocalLayoutDirection provides LayoutDirection.Rtl,
                    LocalUriHandler provides fakeUriHandler
                ) {
                    Column(modifier = Modifier.verticalScroll(rememberScrollState())) {
                        CategoryIntroCard(
                            card = categoryCard,
                            productNotFound = true,
                            requestedProductName = "عطر جيفنشي جنتلمان",
                            onCopyUrl = { copiedTexts += it }
                        )
                        AlternativeProductsSection(
                            products = alternatives,
                            categoryName = "عطور رجالية",
                            productNotFound = true,
                            onCopyUrl = { copiedTexts += it },
                            onQuickFollowUp = {}
                        )
                    }
                }
            }
        }

        // Category card & unavailable banner rendered with exact CTA "عرض التصنيف"
        composeRule.onNodeWithTag("product_not_found_banner").assertIsDisplayed()
        composeRule.onNodeWithTag("category_intro_card").assertIsDisplayed()
        composeRule.onNodeWithTag("category_card_thumbnail").assertIsDisplayed()
        composeRule.onNodeWithText("عطور رجالية").assertIsDisplayed()
        composeRule.onNodeWithText("3 منتج متاح في القسم").assertIsDisplayed()
        composeRule.onNodeWithTag("category_card_open_button").assertIsDisplayed()
        composeRule.onAllNodesWithText("عرض التصنيف").assertCountEquals(1)

        // Clicking "عرض التصنيف" opens the exact category URL (not a product URL)
        composeRule.onNodeWithTag("category_card_open_button").performClick()
        assertEquals(listOf(categoryUrl), openedUris)

        // Clicking copy on category card copies the exact category URL
        composeRule.onNodeWithTag("category_card_copy_button").performClick()
        assertEquals(listOf(categoryUrl), copiedTexts)

        // Alternative product cards rendered AFTER category card using the shared product card layout
        composeRule.onNodeWithTag("alternative_products_section").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_card_0").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_thumbnail_0").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_open_button_0").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("alt_product_card_1").performScrollTo().assertIsDisplayed()
        composeRule.onAllNodesWithText("عرض المنتج").assertCountEquals(2)

        // Structural dimension parity: category card and product card thumbnails have identical dimensions
        val catThumbBounds = composeRule.onNodeWithTag("category_card_thumbnail").getUnclippedBoundsInRoot()
        val prodThumbBounds = composeRule.onNodeWithTag("alt_product_thumbnail_0").getUnclippedBoundsInRoot()
        assertEquals(catThumbBounds.right - catThumbBounds.left, prodThumbBounds.right - prodThumbBounds.left)
        assertEquals(catThumbBounds.bottom - catThumbBounds.top, prodThumbBounds.bottom - prodThumbBounds.top)

        // Zero mixing between category card data and product card data
        composeRule.onNodeWithTag("category_intro_card")
            .assert(hasAnyDescendant(hasText("عطور رجالية", substring = true)))
            .assert(hasAnyDescendant(hasText("عرض التصنيف")))
            .assert(hasAnyDescendant(hasText("عطر ديور سوفاج", substring = true)).not())
            .assert(hasAnyDescendant(hasText("عرض المنتج")).not())

        composeRule.onNodeWithTag("alt_product_card_0")
            .assert(hasAnyDescendant(hasText("عطر ديور سوفاج", substring = true)))
            .assert(hasAnyDescendant(hasText("عرض المنتج")))
            .assert(hasAnyDescendant(hasText("عرض التصنيف")).not())
            .assert(hasAnyDescendant(hasText("التصنيف ذو الصلة")).not())

        // Clicking "عرض المنتج" on alternative product opens exact product URL (not category URL)
        composeRule.onNodeWithTag("alt_product_open_button_0").performScrollTo().performClick()
        assertEquals(listOf(categoryUrl, altProduct1Url), openedUris)
    }

    @Test
    fun `matched product card and category intro card share identical thumbnail and card layout proportions`() {
        val sampleProduct = ProductMessage(
            productId = 1001L,
            storeName = "متجر العطور",
            imageUrl = "https://store.example.test/wp-content/uploads/fahrenheit.jpg",
            productName = "عطر ديور فهرنهايت 100مل",
            price = "420",
            currency = "ر.س",
            shortDescription = "عطر رجالي كلاسيكي فاخر",
            productUrl = "https://store.example.test/product/dior-fahrenheit-edt/"
        )
        val sampleCategory = CategoryCardPayload(
            categoryId = 101L,
            title = "عطور رجالية",
            subtitle = "العطور > عطور رجالية",
            url = "https://store.example.test/product-category/mens-perfumes/",
            imageUrl = "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
            productCount = 8,
            ctaLabel = "تصفح التصنيف" // Legacy label must normalize to "عرض التصنيف"
        )

        composeRule.setContent {
            AutoMateTheme {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                    Column {
                        MatchedProductCard(product = sampleProduct, onCopyUrl = {})
                        CategoryIntroCard(
                            card = sampleCategory,
                            productNotFound = false,
                            requestedProductName = "",
                            onCopyUrl = {}
                        )
                    }
                }
            }
        }

        composeRule.onNodeWithTag("matched_product_card").assertIsDisplayed()
        composeRule.onNodeWithTag("category_intro_card").assertIsDisplayed()
        composeRule.onNodeWithTag("category_card_open_button").assertTextEquals("عرض التصنيف")
        composeRule.onNodeWithTag("matched_product_open_button").assertTextEquals("عرض المنتج")

        val matchedCardBounds = composeRule.onNodeWithTag("matched_product_card").getUnclippedBoundsInRoot()
        val categoryCardBounds = composeRule.onNodeWithTag("category_intro_card").getUnclippedBoundsInRoot()
        assertEquals(
            matchedCardBounds.right - matchedCardBounds.left,
            categoryCardBounds.right - categoryCardBounds.left
        )
        val matchedThumb = composeRule.onNodeWithTag("matched_product_thumbnail").getUnclippedBoundsInRoot()
        val categoryThumb = composeRule.onNodeWithTag("category_card_thumbnail").getUnclippedBoundsInRoot()
        assertEquals(matchedThumb.right - matchedThumb.left, categoryThumb.right - categoryThumb.left)
        assertEquals(matchedThumb.bottom - matchedThumb.top, categoryThumb.bottom - categoryThumb.top)
    }

    @Test
    fun `WhatsApp NotificationCoordinator dispatches custom category image card even when alternatives are present`() = runBlocking {
        val suffix = System.nanoTime()
        val fakeNowMs = 1_764_000_000_000L
        val testJson = Json { ignoreUnknownKeys = true }
        val vault = SecretVault(context, context.getSharedPreferences("wa_cat_vault_$suffix", Context.MODE_PRIVATE))
        val aiSettingsPrefs = AiSettingsPrefs(context, context.getSharedPreferences("wa_cat_ai_$suffix", Context.MODE_PRIVATE))
        val saPrefs = SmartAdvisorPrefs(context, context.getSharedPreferences("wa_cat_sa_$suffix", Context.MODE_PRIVATE))
        vault.put("sa_key", "secret-key-12345")
        saPrefs.saveCredentials("https://store.example.test", "sa_key", enabled = true)
        aiSettingsPrefs.save(AiSettingsState(enabled = false, useKeywordRules = false))

        val wpReplyJson = """
            {
              "ok": true,
              "store_name": "متجر العطور",
              "intent": "PRODUCT_SEARCH",
              "product_found": false,
              "product_availability": "not_found",
              "product_not_found": true,
              "requested_product_name": "عطر جيفنشي جنتلمان",
              "category_id": 101,
              "category_name": "عطور رجالية",
              "category_url": "https://store.example.test/product-category/mens-perfumes/",
              "category_image": "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
              "category_card": {
                "type": "category_card",
                "id": 101,
                "category_id": 101,
                "title": "عطور رجالية",
                "subtitle": "العطور > عطور رجالية",
                "url": "https://store.example.test/product-category/mens-perfumes/",
                "image": "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
                "product_count": 2,
                "cta_label": "عرض التصنيف"
              },
              "products": [
                {
                  "id": 1002,
                  "name": "عطر ديور سوفاج",
                  "price": "460 ر.س",
                  "url": "https://store.example.test/product/dior-sauvage-edp/",
                  "is_alternative": true
                },
                {
                  "id": 1003,
                  "name": "عطر شانيل بلو دي شانيل",
                  "price": "510 ر.س",
                  "url": "https://store.example.test/product/bleu-de-chanel/",
                  "is_alternative": true
                }
              ],
              "reply": "عذراً، «عطر جيفنشي جنتلمان» غير متوفر حالياً.\n\nتصفح قسم عطور رجالية:\nhttps://store.example.test/product-category/mens-perfumes/\n\nبدائل متوفرة:\n• عطر ديور سوفاج — 460 ر.س\nhttps://store.example.test/product/dior-sauvage-edp/\n• عطر شانيل بلو دي شانيل — 510 ر.س\nhttps://store.example.test/product/bleu-de-chanel/"
            }
        """.trimIndent()

        // Verify parser normalizes CTA & keeps both categoryCard and alternative products
        val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(wpReplyJson)
        assertNotNull(parsed)
        assertEquals(ResponseType.PRODUCT_LIST, parsed!!.responseType)
        assertTrue(parsed.productNotFound)
        assertNotNull(parsed.categoryCard)
        assertEquals("عرض التصنيف", parsed.categoryCard!!.ctaLabel)
        assertTrue(parsed.categoryCard!!.canSendAsImage())
        assertEquals(2, parsed.products.size)

        val stubTransport = object : HttpTransport() {
            override suspend fun execute(
                url: String,
                method: String,
                headers: Map<String, String>,
                body: String?,
                contentType: String,
                maxAttempts: Int,
                timeoutSeconds: Int,
                idempotencyKey: String?
            ): Result = Result.Success(wpReplyJson, 200, 10L)
        }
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

        val repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = settingsDataStore,
            backupManager = BackupManager(context, testJson)
        )
        val serverRepo = object : ServerConfigRepository {
            private val flow = MutableStateFlow<ServerConfigEntity?>(null)
            override fun observe(): Flow<ServerConfigEntity?> = flow
            override suspend fun get(): ServerConfigEntity? = flow.value
            override suspend fun save(config: ServerConfigEntity) {
                flow.value = config
            }
        }
        val pendingCoord = PendingReplyCoordinator(clockMs = { fakeNowMs })
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), clockMs = { fakeNowMs })
        val cacheManager = ProductImageCacheManager(context, mockOkHttp)
        val dispatcher = ReplyDispatcher(context, pendingCoord, idempotency, cacheManager)
        val memoryManager = ConversationMemoryManager(db.conversationContextDao(), vault, clockMs = { fakeNowMs })
        val menuReplyManager = MenuReplyManager(db.menuReplyDao(), testJson)
        val saClient = SmartAdvisorClient(
            transport = stubTransport,
            prefs = saPrefs,
            vault = vault
        )
        val engine = AutoReplyEngine(
            repository = repository,
            pendingReplyCoordinator = pendingCoord,
            menuReplyManager = menuReplyManager,
            followUpScheduler = FollowUpScheduler(workManager, db.followUpDao()),
            aiSettingsPrefs = aiSettingsPrefs,
            aiReplyEngine = AIReplyEngine(stubTransport, vault),
            secretVault = vault,
            replyDispatcher = dispatcher,
            conversationMemoryManager = memoryManager,
            smartCollaborationCoordinator = null
        )
        val coordinator = NotificationCoordinator(
            autoReplyEngine = engine,
            replyDispatcher = dispatcher,
            repository = repository,
            serverRepo = serverRepo,
            webhookClient = WebhookClient(stubTransport, vault),
            smartAdvisorClient = saClient,
            smartAdvisorPrefs = saPrefs,
            idempotencyGuard = idempotency,
            rateLimiter = TokenBucketRateLimiter(50, 50),
            workManager = workManager,
            aiSettingsPrefs = aiSettingsPrefs,
            clockMs = { fakeNowMs },
            queueScheduler = null,
            conversationMemoryManager = memoryManager
        )

        val pendingIntent = PendingIntent.getActivity(
            context,
            902,
            Intent("com.example.TEST_WA_CAT_WITH_ALTS"),
            PendingIntent.FLAG_IMMUTABLE
        )
        var handoffCalls = 0
        val coordResult = coordinator.process(
            NotificationPayload(
                packageName = "com.whatsapp",
                sbnKey = "sbn-cat-alts-1",
                notificationId = "902",
                senderName = "فهد",
                rawTitle = "فهد",
                messageText = "اشتي عطر جيفنشي جنتلمان",
                contentIntent = pendingIntent,
                contentSendInvoker = { handoffCalls++ },
                messageTimestampMs = fakeNowMs
            )
        )

        assertTrue(coordResult.isHandled)
        assertEquals("SmartAdvisor-CategoryImage", coordResult.deliveryMethod)
        assertEquals(1, handoffCalls)
        val queued = pendingCoord.peekValidForPackage("com.whatsapp")
        assertNotNull(queued)
        assertEquals(ResponseType.CATEGORY_LINK, queued!!.responseType)
        assertFalse(queued.imageUri.isNullOrBlank())
        assertTrue(queued.replyText.contains("https://store.example.test/product-category/mens-perfumes/"))
        assertTrue(queued.replyText.contains("https://store.example.test/product/dior-sauvage-edp/"))
        assertTrue(queued.replyText.contains("https://store.example.test/product/bleu-de-chanel/"))
    }

    @Test
    fun `SmartAdvisorResponseParser parses card_template fields and applies category toggles`() {
        val jsonBody = """
            {
              "ok": true,
              "store_name": "متجر العطور",
              "intent": "CATEGORY_LINK",
              "category_id": 101,
              "category_name": "عطور رجالية",
              "category_url": "https://store.example.test/product-category/mens-perfumes/",
              "category_image": "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
              "category_card": {
                "category_id": 101,
                "title": "عطور رجالية",
                "url": "https://store.example.test/product-category/mens-perfumes/",
                "image": "https://store.example.test/wp-content/uploads/mens-perfumes.jpg",
                "product_count": 14,
                "cta_label": "عرض التصنيف"
              },
              "card_template": {
                "show_product_images": 0,
                "images_per_product": 3,
                "max_products": 4,
                "product_cta_mode": "add_to_cart",
                "view_product_label": "شاهد المنتج",
                "add_to_cart_label": "أضفه الآن",
                "show_category_card": 1,
                "show_category_image": 0,
                "show_category_count": 0,
                "category_cta_label": "تصفح القسم"
              },
              "reply": "إليك قسم العطور الرجالية."
            }
        """.trimIndent()

        val parsed = SmartAdvisorResponseParser.parseReplyEndpoint(jsonBody)
        assertNotNull(parsed)
        assertFalse(parsed!!.cardTemplate.showProductImages)
        assertEquals(3, parsed.cardTemplate.imagesPerProduct)
        assertEquals(4, parsed.cardTemplate.maxProducts)
        assertEquals(SmartAdvisorClient.SaProductCtaMode.ADD_TO_CART, parsed.cardTemplate.productCtaMode)
        assertEquals("شاهد المنتج", parsed.cardTemplate.viewProductLabel)
        assertEquals("أضفه الآن", parsed.cardTemplate.addToCartLabel)
        assertTrue(parsed.cardTemplate.showCategoryCard)
        assertFalse(parsed.cardTemplate.showCategoryImage)
        assertFalse(parsed.cardTemplate.showCategoryCount)
        assertEquals("تصفح القسم", parsed.cardTemplate.categoryCtaLabel)
        assertNotNull(parsed.categoryCard)
        assertEquals(null, parsed.categoryCard!!.imageUrl)
        assertEquals(0, parsed.categoryCard!!.productCount)
        assertEquals("تصفح القسم", parsed.categoryCard!!.ctaLabel)
    }

    @Test
    fun `MatchedProductCard honors multi-image gallery switcher, cart CTA mode, and image toggle`() {
        val cartClickedProducts = mutableListOf<String>()
        val multiImageProduct = ProductMessage(
            productId = 777L,
            storeName = "متجر العطور",
            imageUrl = "https://store.example.test/wp-content/uploads/p1.jpg",
            galleryImageUrls = listOf(
                "https://store.example.test/wp-content/uploads/p1.jpg",
                "https://store.example.test/wp-content/uploads/p2.jpg",
                "https://store.example.test/wp-content/uploads/p3.jpg"
            ),
            productName = "عطر فاخر متعدد الصور",
            price = "350",
            currency = "ر.س",
            shortDescription = "وصف مختصر",
            productUrl = "https://store.example.test/product/luxury-777/"
        )
        val tplGalleryAndBothCta = SmartAdvisorClient.SaCardTemplateConfig(
            showProductImages = true,
            imagesPerProduct = 2,
            productCtaMode = SmartAdvisorClient.SaProductCtaMode.BOTH,
            viewProductLabel = "عرض المنتج",
            addToCartLabel = "أضف إلى السلة"
        )

        composeRule.setContent {
            AutoMateTheme {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                    MatchedProductCard(
                        product = multiImageProduct,
                        onCopyUrl = {},
                        cardTemplate = tplGalleryAndBothCta,
                        onAddToCart = { cartClickedProducts += it.productName }
                    )
                }
            }
        }

        composeRule.onNodeWithTag("matched_product_thumbnail").assertIsDisplayed()
        composeRule.onNodeWithTag("product_gallery_strip").assertIsDisplayed()
        composeRule.onNodeWithTag("product_gallery_thumb_0").assertIsDisplayed()
        composeRule.onNodeWithTag("product_gallery_thumb_1").assertIsDisplayed()
        composeRule.onNodeWithTag("product_gallery_thumb_2").assertDoesNotExist()
        composeRule.onNodeWithTag("matched_product_open_button").assertIsDisplayed()
        composeRule.onNodeWithTag("matched_product_cart_button").assertIsDisplayed()

        composeRule.onNodeWithTag("product_gallery_thumb_1").performClick()
        composeRule.onNodeWithTag("matched_product_cart_button").performClick()
        assertEquals(listOf("عطر فاخر متعدد الصور"), cartClickedProducts)
    }

    @Test
    fun `MatchedProductCard and CategoryIntroCard hide images and count when disabled in template`() {
        val sampleProduct = ProductMessage(
            productId = 888L,
            storeName = "متجر العطور",
            imageUrl = "https://store.example.test/wp-content/uploads/p1.jpg",
            galleryImageUrls = listOf(
                "https://store.example.test/wp-content/uploads/p1.jpg",
                "https://store.example.test/wp-content/uploads/p2.jpg"
            ),
            productName = "عطر نصي فقط",
            price = "220",
            currency = "ر.س",
            productUrl = "https://store.example.test/product/text-only-888/"
        )
        val sampleCategory = CategoryCardPayload(
            categoryId = 202L,
            title = "قسم العود",
            url = "https://store.example.test/product-category/oud/",
            imageUrl = "https://store.example.test/wp-content/uploads/oud.jpg",
            productCount = 19,
            ctaLabel = "عرض التصنيف"
        )
        val tplHiddenMedia = SmartAdvisorClient.SaCardTemplateConfig(
            showProductImages = false,
            productCtaMode = SmartAdvisorClient.SaProductCtaMode.ADD_TO_CART,
            showCategoryCard = true,
            showCategoryImage = false,
            showCategoryCount = false,
            categoryCtaLabel = "افتح التصنيف"
        )

        composeRule.setContent {
            AutoMateTheme {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                    Column {
                        MatchedProductCard(
                            product = sampleProduct,
                            onCopyUrl = {},
                            cardTemplate = tplHiddenMedia,
                            onAddToCart = {}
                        )
                        CategoryIntroCard(
                            card = sampleCategory,
                            productNotFound = false,
                            requestedProductName = "",
                            onCopyUrl = {},
                            cardTemplate = tplHiddenMedia
                        )
                    }
                }
            }
        }

        composeRule.onNodeWithTag("matched_product_thumbnail").assertDoesNotExist()
        composeRule.onNodeWithTag("product_gallery_strip").assertDoesNotExist()
        composeRule.onNodeWithTag("matched_product_open_button").assertDoesNotExist()
        composeRule.onNodeWithTag("matched_product_cart_button").assertIsDisplayed()

        composeRule.onNodeWithTag("category_card_thumbnail").assertDoesNotExist()
        composeRule.onNodeWithText("19 منتج متاح في القسم").assertDoesNotExist()
        composeRule.onNodeWithTag("category_card_open_button").assertTextEquals("افتح التصنيف")
    }

    @Test
    fun `ReplyDispatcher respects showProductImages and imagesPerProduct in unified cardTemplate`() = runBlocking {
        val fakeNowMs = 1_764_100_000_000L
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

        val pendingCoord = PendingReplyCoordinator(clockMs = { fakeNowMs })
        val idempotency = IdempotencyGuard(db.dedupKeyDao(), clockMs = { fakeNowMs })
        val dispatcher = ReplyDispatcher(
            context = context,
            pendingReplyCoordinator = pendingCoord,
            idempotencyGuard = idempotency,
            productImageCacheManager = ProductImageCacheManager(context, mockOkHttp)
        )
        val product = ProductMessage(
            productId = 909L,
            storeName = "متجر العطور",
            imageUrl = "https://store.example.test/wp-content/uploads/a1.png",
            galleryImageUrls = listOf(
                "https://store.example.test/wp-content/uploads/a1.png",
                "https://store.example.test/wp-content/uploads/a2.png",
                "https://store.example.test/wp-content/uploads/a3.png"
            ),
            productName = "عطر تجربة",
            price = "299",
            currency = "ر.س",
            productUrl = "https://store.example.test/product/test-909/"
        )
        val pendingIntent = PendingIntent.getActivity(
            context,
            909,
            Intent("com.example.TEST_MULTI_IMG_TPL"),
            PendingIntent.FLAG_IMMUTABLE
        )

        var handoffs = 0
        val imgOutcome = dispatcher.dispatchProductReply(
            msgKey = "tpl-img-2",
            targetPackage = "com.whatsapp",
            senderName = "سعد",
            responseType = ResponseType.PRODUCT_IMAGE,
            productMessage = product,
            fallbackTextReply = "عطر تجربة بسعر 299 ر.س",
            replyAction = null,
            contentIntent = pendingIntent,
            useAccessibilityFallback = true,
            contentSendInvoker = { handoffs++ },
            cardTemplate = SmartAdvisorClient.SaCardTemplateConfig(
                showProductImages = true,
                imagesPerProduct = 2
            )
        )
        assertTrue(imgOutcome is ReplyDispatcher.SendOutcome.Sent)
        assertEquals(1, handoffs)
        val queued = pendingCoord.peekValidForPackage("com.whatsapp")
        assertNotNull(queued)
        assertEquals(1, queued!!.additionalMediaItems.size) // primary + 1 extra = 2 total images

        val directReplies = mutableListOf<String>()
        val pendingCoordNoImg = PendingReplyCoordinator(clockMs = { fakeNowMs + 10 })
        val dispatcher2 = ReplyDispatcher(
            context = context,
            pendingReplyCoordinator = pendingCoordNoImg,
            idempotencyGuard = idempotency,
            productImageCacheManager = ProductImageCacheManager(context, mockOkHttp)
        )
        val textOnlyOutcome = dispatcher2.dispatchProductReply(
            msgKey = "tpl-text-only",
            targetPackage = "com.whatsapp",
            senderName = "سعد",
            responseType = ResponseType.PRODUCT_IMAGE,
            productMessage = product,
            fallbackTextReply = "عطر تجربة بسعر 299 ر.س",
            replyAction = null,
            contentIntent = pendingIntent,
            useAccessibilityFallback = true,
            contentSendInvoker = { directReplies += "accessibility-text" },
            cardTemplate = SmartAdvisorClient.SaCardTemplateConfig(
                showProductImages = false,
                imagesPerProduct = 2
            )
        )
        assertTrue(textOnlyOutcome is ReplyDispatcher.SendOutcome.Sent)
        assertEquals(null, pendingCoordNoImg.peekValidForPackage("com.whatsapp")?.imageUri)
    }
}
