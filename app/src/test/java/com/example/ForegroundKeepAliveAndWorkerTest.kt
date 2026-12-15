package com.example

import android.app.Application
import android.app.Notification
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.core.app.ApplicationProvider
import com.example.data.preferences.AutoMateSettings
import com.example.data.preferences.SettingsDataStore
import com.example.service.AutoReplyKeepAliveService
import com.example.service.ServiceStatusHelper
import com.example.ui.screens.SettingsScreen
import com.example.ui.theme.AutoMateTheme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ForegroundKeepAliveAndWorkerTest {

    @get:Rule
    val composeRule = createComposeRule()

    private lateinit var app: Application
    private lateinit var settingsDataStore: SettingsDataStore

    @Before
    fun setUp() {
        app = ApplicationProvider.getApplicationContext()
        Shadows.shadowOf(app).clearStartedServices()
        settingsDataStore = SettingsDataStore(app)
        runBlocking {
            settingsDataStore.setKeepAliveForegroundEnabled(true)
            settingsDataStore.setAutoReplyEnabled(false)
            settingsDataStore.setDrivingModeEnabled(false)
        }
    }

    @Test
    fun `AutoReplyKeepAliveService starts foreground notification with dataSync type and updates isRunning`() {
        val intent = Intent(app, AutoReplyKeepAliveService::class.java).apply {
            action = AutoReplyKeepAliveService.ACTION_START
            putExtra(AutoReplyKeepAliveService.EXTRA_DRIVING_MODE, false)
        }

        val controller = Robolectric.buildService(AutoReplyKeepAliveService::class.java, intent)
            .create()
            .startCommand(0, 1)

        val service = controller.get()
        val shadowService = Shadows.shadowOf(service)

        assertTrue(AutoReplyKeepAliveService.isRunning.value)
        assertEquals(AutoReplyKeepAliveService.NOTIFICATION_ID, shadowService.lastForegroundNotificationId)
        val notification = shadowService.lastForegroundNotification
        assertNotNull(notification)
        assertEquals(AutoMateApp.CHANNEL_ID_SERVICE, notification.channelId)
        assertTrue((notification.flags and Notification.FLAG_ONGOING_EVENT) != 0)
        assertEquals(app.getString(R.string.notif_service_title), notification.extras.getCharSequence(Notification.EXTRA_TITLE)?.toString())
        assertEquals(app.getString(R.string.notif_service_body_auto), notification.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString())
        assertTrue(notification.actions?.any { it.title == app.getString(R.string.notif_action_pause) } == true)

        // Switching to driving mode updates notification body text
        val drivingIntent = Intent(app, AutoReplyKeepAliveService::class.java).apply {
            action = AutoReplyKeepAliveService.ACTION_START
            putExtra(AutoReplyKeepAliveService.EXTRA_DRIVING_MODE, true)
        }
        controller.withIntent(drivingIntent).startCommand(0, 2)
        assertEquals(
            app.getString(R.string.notif_service_body_driving),
            shadowService.lastForegroundNotification.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString()
        )

        // ACTION_STOP clears running state and removes foreground notification
        val stopIntent = Intent(app, AutoReplyKeepAliveService::class.java).apply {
            action = AutoReplyKeepAliveService.ACTION_STOP
        }
        controller.withIntent(stopIntent).startCommand(0, 3)
        assertFalse(AutoReplyKeepAliveService.isRunning.value)
        assertTrue(shadowService.isForegroundStopped)
        assertTrue(shadowService.isStoppedBySelf)
    }

    @Test
    fun `ACTION_PAUSE_AUTO_REPLY stops foreground service cleanly`() {
        val startIntent = Intent(app, AutoReplyKeepAliveService::class.java).apply {
            action = AutoReplyKeepAliveService.ACTION_START
        }
        val controller = Robolectric.buildService(AutoReplyKeepAliveService::class.java, startIntent)
            .create()
            .startCommand(0, 1)

        assertTrue(AutoReplyKeepAliveService.isRunning.value)

        val pauseIntent = Intent(app, AutoReplyKeepAliveService::class.java).apply {
            action = AutoReplyKeepAliveService.ACTION_PAUSE_AUTO_REPLY
        }
        controller.withIntent(pauseIntent).startCommand(0, 2)

        val shadowService = Shadows.shadowOf(controller.get())
        assertFalse(AutoReplyKeepAliveService.isRunning.value)
        assertTrue(shadowService.isForegroundStopped)
        assertTrue(shadowService.isStoppedBySelf)
    }

    @Test
    fun `buildWorkerForegroundInfo produces ongoing dataSync notification on service channel`() {
        val info = AutoReplyKeepAliveService.buildWorkerForegroundInfo(
            context = app,
            notificationId = AutoReplyKeepAliveService.WORKER_QUEUE_NOTIFICATION_ID,
            title = app.getString(R.string.notif_worker_title),
            body = app.getString(R.string.notif_worker_body_queue)
        )

        assertEquals(AutoReplyKeepAliveService.WORKER_QUEUE_NOTIFICATION_ID, info.notificationId)
        assertEquals(ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC, info.foregroundServiceType)
        assertEquals(AutoMateApp.CHANNEL_ID_SERVICE, info.notification.channelId)
        assertTrue((info.notification.flags and Notification.FLAG_ONGOING_EVENT) != 0)
        assertEquals(
            app.getString(R.string.notif_worker_body_queue),
            info.notification.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString()
        )
    }

    @Test
    fun `syncWithSettings respects keepAliveForegroundEnabled preference`() {
        AutoReplyKeepAliveService.syncWithSettings(
            context = app,
            settings = AutoMateSettings(
                isAutoReplyEnabled = true,
                keepAliveForegroundEnabled = false
            )
        )
        assertNull(Shadows.shadowOf(app).nextStartedService)

        AutoReplyKeepAliveService.syncWithSettings(
            context = app,
            settings = AutoMateSettings(
                isAutoReplyEnabled = true,
                keepAliveForegroundEnabled = true
            )
        )
        val startedIntent = Shadows.shadowOf(app).nextStartedService
        assertNotNull(startedIntent)
        assertEquals(AutoReplyKeepAliveService::class.java.name, startedIntent?.component?.className)
        assertEquals(AutoReplyKeepAliveService.ACTION_START, startedIntent?.action)
    }

    @Test
    fun `SettingsDataStore persists keepAliveForegroundEnabled defaulting to true`() = runBlocking {
        assertTrue(settingsDataStore.currentSettings().keepAliveForegroundEnabled)
        settingsDataStore.setKeepAliveForegroundEnabled(false)
        assertFalse(settingsDataStore.currentSettings().keepAliveForegroundEnabled)
        settingsDataStore.setKeepAliveForegroundEnabled(true)
        assertTrue(settingsDataStore.currentSettings().keepAliveForegroundEnabled)
    }

    @Test
    fun `ServiceStatusHelper inspects battery optimization safely and manifest avoids banned permission`() {
        val perms = ServiceStatusHelper.inspectPermissions(app)
        assertNotNull(perms)

        val pkgInfo = app.packageManager.getPackageInfo(app.packageName, PackageManager.GET_PERMISSIONS)
        val requested = pkgInfo.requestedPermissions?.toSet().orEmpty()
        assertFalse(requested.contains("android.permission.REQUEST_IGNORE_BATTERY_OPTIMIZATIONS"))
        assertTrue(requested.contains("android.permission.FOREGROUND_SERVICE"))
        assertTrue(requested.contains("android.permission.FOREGROUND_SERVICE_DATA_SYNC"))
    }

    @Test
    fun `SettingsScreen displays foreground protection toggle, live badge, and battery settings button`() {
        var uiSettings by mutableStateOf(
            AutoMateSettings(
                isAutoReplyEnabled = true,
                keepAliveForegroundEnabled = true
            )
        )
        var batterySettingsClicked = false

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    SettingsScreen(
                        settings = uiSettings,
                        contactFilterCount = 0,
                        onNavigateToContactsFilter = {},
                        onSetReplyInGroups = {},
                        onSetDelaySeconds = {},
                        onSetCooldownMinutes = {},
                        onSetScheduleEnabled = {},
                        onSetScheduleWindow = { _, _, _, _ -> },
                        onSetAutoDetectDriving = {},
                        onUpdateDrivingReplyText = {},
                        onTogglePackage = { _, _ -> },
                        onSetAccessibilityFallback = {},
                        onExportJson = {},
                        onImportJson = { _, _ -> },
                        isKeepAliveRunning = true,
                        isBatteryOptimizationIgnored = false,
                        onSetKeepAliveForeground = { enabled ->
                            uiSettings = uiSettings.copy(keepAliveForegroundEnabled = enabled)
                        },
                        onOpenBatteryOptimizationSettings = {
                            batterySettingsClicked = true
                        }
                    )
                }
            }
        }

        composeRule.onNodeWithTag("keep_alive_foreground_switch")
            .assertIsDisplayed()
            .assertIsOn()
            .performClick()
        composeRule.waitForIdle()
        assertFalse(uiSettings.keepAliveForegroundEnabled)

        composeRule.onNodeWithTag("foreground_service_status_badge").assertIsDisplayed()
        composeRule.onNodeWithText(app.getString(R.string.settings_foreground_active_badge)).assertIsDisplayed()

        composeRule.onNodeWithTag("battery_optimization_status_row").assertIsDisplayed()
        composeRule.onNodeWithTag("open_battery_settings_btn")
            .assertIsDisplayed()
            .performClick()
        composeRule.waitForIdle()
        assertTrue(batterySettingsClicked)
    }
}
