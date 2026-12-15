package com.example

import android.app.Application
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.core.app.ApplicationProvider
import com.example.data.local.entity.ReplyLogEntity
import com.example.ui.screens.HomeScreen
import com.example.ui.screens.LogsScreenContent
import com.example.ui.theme.AutoMateTheme
import com.example.ui.viewmodel.LogFilter
import com.example.ui.viewmodel.LogsViewModel
import com.example.ui.viewmodel.MainUiState
import com.example.ui.viewmodel.RedactedLogItem
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class LogsCopyFeatureTest {

    @get:Rule
    val composeRule = createComposeRule()

    private lateinit var context: Context

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
    }

    @Test
    fun `formatLogForCopy and formatLogsForCopy format single and multiple logs accurately`() {
        val item1 = RedactedLogItem(
            id = 1L,
            senderName = "أحمد",
            packageName = "com.whatsapp",
            incomingMessage = "مرحبا",
            sentReply = "أهلاً بك!",
            isGroup = false,
            deliveryMethod = "SUCCESS",
            timestamp = 1_700_000_000_000L,
            retryCount = 0,
            isSuccess = true
        )
        val item2 = RedactedLogItem(
            id = 2L,
            senderName = "فريق العمل",
            packageName = "org.telegram.messenger",
            incomingMessage = "تنبيه",
            sentReply = "تم التخطي للجدول",
            isGroup = true,
            deliveryMethod = "SKIPPED_POLICY",
            timestamp = 1_700_000_060_000L,
            retryCount = 1,
            isSuccess = false,
            isSkipped = true
        )

        val single = LogsViewModel.formatLogForCopy(item1)
        assertTrue(single.contains("المرسل: أحمد"))
        assertTrue(single.contains("الوارد: مرحبا"))
        assertTrue(single.contains("الرد: أهلاً بك!"))

        val combined = LogsViewModel.formatLogsForCopy(listOf(item1, item2))
        assertTrue(combined.contains("---"))
        assertTrue(combined.contains("فريق العمل (مجموعة)"))
        assertTrue(combined.contains("سبب التخطي: تم التخطي للجدول"))
        assertTrue(combined.contains("المحاولات: 1"))
    }

    @Test
    fun `LogsScreenContent copy buttons invoke callbacks and reflect empty vs populated state`() {
        val sampleLogs = listOf(
            RedactedLogItem(
                id = 10L,
                senderName = "سارة",
                packageName = "com.whatsapp",
                incomingMessage = "كم السعر؟",
                sentReply = "100 ريال",
                isGroup = false,
                deliveryMethod = "SUCCESS",
                timestamp = 1_700_000_000_000L,
                retryCount = 0,
                isSuccess = true
            )
        )
        var copiedAllCount = 0
        var copiedSingleId: Long? = null

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    LogsScreenContent(
                        logs = sampleLogs,
                        searchQuery = "",
                        selectedFilter = LogFilter.ALL,
                        retryingLogIds = emptySet(),
                        onBack = {},
                        onSearchQueryChange = {},
                        onSelectFilter = {},
                        onManualRetry = {},
                        onClearLogs = {},
                        onCopyAllLogs = { copiedAllCount++ },
                        onCopySingleLog = { copiedSingleId = it.id }
                    )
                }
            }
        }

        composeRule.onNodeWithTag("logs_copy_all_button")
            .assertIsDisplayed()
            .assertIsEnabled()
            .performClick()
        composeRule.waitForIdle()
        assertEquals(1, copiedAllCount)

        composeRule.onNodeWithTag("copy_log_button_10")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()
        assertEquals(10L, copiedSingleId)
    }

    @Test
    fun `LogsScreenContent disables copy all button when logs list is empty`() {
        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    LogsScreenContent(
                        logs = emptyList(),
                        searchQuery = "",
                        selectedFilter = LogFilter.ALL,
                        retryingLogIds = emptySet(),
                        onBack = {},
                        onSearchQueryChange = {},
                        onSelectFilter = {},
                        onManualRetry = {},
                        onClearLogs = {},
                        onCopyAllLogs = {},
                        onCopySingleLog = {}
                    )
                }
            }
        }

        composeRule.onNodeWithTag("logs_copy_all_button")
            .assertIsDisplayed()
            .assertIsNotEnabled()
        composeRule.onNodeWithTag("logs_share_all_button")
            .assertIsDisplayed()
            .assertIsNotEnabled()
    }

    @Test
    fun `HomeScreen recent logs copy buttons copy text to system clipboard and notify`() {
        val recentLog = ReplyLogEntity(
            id = 55L,
            senderName = "عميل اختباري",
            packageName = "com.whatsapp",
            incomingMessage = "هل المنتج متوفر؟",
            sentReply = "نعم متوفر حالياً",
            isGroup = false,
            deliveryMethod = "DirectReply",
            timestamp = 1_700_000_000_000L
        )
        val notifications = mutableListOf<String>()

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    HomeScreen(
                        uiState = MainUiState(
                            recentLogs = listOf(recentLog),
                            isSettingsLoaded = true
                        ),
                        onToggleAutoReply = {},
                        onToggleDrivingMode = {},
                        onRefreshPermissions = {},
                        onClearLogs = {},
                        onNavigateToRules = {},
                        onNavigateToToolsAndMemory = {},
                        onNavigateToSettings = {},
                        onNotifyMessage = { notifications.add(it) }
                    )
                }
            }
        }

        composeRule.onNode(hasScrollToNodeAction())
            .performScrollToNode(hasTestTag("home_copy_logs_button"))
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("home_copy_logs_button")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()

        val clipboard = context.getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager
        val copiedAllText = clipboard.primaryClip?.getItemAt(0)?.text?.toString().orEmpty()
        assertTrue(copiedAllText.contains("عميل اختباري"))
        assertTrue(copiedAllText.contains("هل المنتج متوفر؟"))
        assertTrue(copiedAllText.contains("نعم متوفر حالياً"))
        assertEquals(1, notifications.size)

        composeRule.onNode(hasScrollToNodeAction())
            .performScrollToNode(hasTestTag("home_copy_log_button_55"))
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("home_copy_log_button_55")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()
        assertEquals(2, notifications.size)
    }

    @Test
    fun `buildShareIntent and launchShareLogsIntent create ACTION_CHOOSER with text_plain payload`() {
        val app = ApplicationProvider.getApplicationContext<Application>()
        while (Shadows.shadowOf(app).nextStartedActivity != null) {
            // Drain any previously started activities
        }

        val shareText = "المرسل: خالد\nالرد: أهلاً بك"
        val chooser = LogsViewModel.buildShareIntent(app, shareText)
        assertEquals(Intent.ACTION_CHOOSER, chooser.action)

        @Suppress("DEPRECATION")
        val target = chooser.getParcelableExtra<Intent>(Intent.EXTRA_INTENT)
        assertEquals(Intent.ACTION_SEND, target?.action)
        assertEquals("text/plain", target?.type)
        assertEquals(shareText, target?.getStringExtra(Intent.EXTRA_TEXT))
        assertEquals(app.getString(R.string.logs_share_subject), target?.getStringExtra(Intent.EXTRA_SUBJECT))

        val launched = LogsViewModel.launchShareLogsIntent(app, shareText)
        assertTrue(launched)
        val started = Shadows.shadowOf(app).nextStartedActivity
        assertEquals(Intent.ACTION_CHOOSER, started?.action)

        val emptyLaunched = LogsViewModel.launchShareLogsIntent(app, "   ")
        org.junit.Assert.assertFalse(emptyLaunched)
    }

    @Test
    fun `LogsScreenContent share buttons invoke callbacks and disable when empty`() {
        val sampleLogs = listOf(
            RedactedLogItem(
                id = 20L,
                senderName = "خالد",
                packageName = "com.whatsapp",
                incomingMessage = "تفاصيل الطلب",
                sentReply = "تم الشحن",
                isGroup = false,
                deliveryMethod = "SUCCESS",
                timestamp = 1_700_000_000_000L,
                retryCount = 0,
                isSuccess = true
            )
        )
        var shareAllClicks = 0
        var sharedSingleId: Long? = null

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    LogsScreenContent(
                        logs = sampleLogs,
                        searchQuery = "",
                        selectedFilter = LogFilter.ALL,
                        retryingLogIds = emptySet(),
                        onBack = {},
                        onSearchQueryChange = {},
                        onSelectFilter = {},
                        onManualRetry = {},
                        onClearLogs = {},
                        onCopyAllLogs = {},
                        onCopySingleLog = {},
                        onShareAllLogs = {
                            shareAllClicks++
                            true
                        },
                        onShareSingleLog = { item ->
                            sharedSingleId = item.id
                            true
                        }
                    )
                }
            }
        }

        composeRule.onNodeWithTag("logs_share_all_button")
            .assertIsDisplayed()
            .assertIsEnabled()
            .performClick()
        composeRule.waitForIdle()
        assertEquals(1, shareAllClicks)

        composeRule.onNodeWithTag("share_log_button_20")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()
        assertEquals(20L, sharedSingleId)
    }

    @Test
    fun `HomeScreen share buttons launch external share Intent chooser`() {
        val app = ApplicationProvider.getApplicationContext<Application>()
        while (Shadows.shadowOf(app).nextStartedActivity != null) {
            // Drain any previously started activities
        }
        val recentLog = ReplyLogEntity(
            id = 77L,
            senderName = "مستخدم للمشاركة",
            packageName = "com.whatsapp",
            incomingMessage = "كيف أطلب؟",
            sentReply = "عبر الرابط التالي",
            isGroup = false,
            deliveryMethod = "DirectReply",
            timestamp = 1_700_000_000_000L
        )

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    HomeScreen(
                        uiState = MainUiState(
                            recentLogs = listOf(recentLog),
                            isSettingsLoaded = true
                        ),
                        onToggleAutoReply = {},
                        onToggleDrivingMode = {},
                        onRefreshPermissions = {},
                        onClearLogs = {},
                        onNavigateToRules = {},
                        onNavigateToToolsAndMemory = {},
                        onNavigateToSettings = {}
                    )
                }
            }
        }

        composeRule.onNode(hasScrollToNodeAction())
            .performScrollToNode(hasTestTag("home_share_logs_button"))
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("home_share_logs_button")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()

        val shareAllIntent = Shadows.shadowOf(app).nextStartedActivity
        assertEquals(Intent.ACTION_CHOOSER, shareAllIntent?.action)

        composeRule.onNode(hasScrollToNodeAction())
            .performScrollToNode(hasTestTag("home_share_log_button_77"))
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("home_share_log_button_77")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()

        val shareSingleIntent = Shadows.shadowOf(app).nextStartedActivity
        assertEquals(Intent.ACTION_CHOOSER, shareSingleIntent?.action)
    }
}
