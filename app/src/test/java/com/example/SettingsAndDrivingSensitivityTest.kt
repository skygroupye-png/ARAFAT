package com.example

import android.content.Context
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.core.app.ApplicationProvider
import androidx.work.Configuration
import androidx.work.WorkManager
import com.example.data.preferences.AutoMateSettings
import com.example.data.preferences.DrivingModeSensitivity
import com.example.data.preferences.SettingsDataStore
import com.example.driving.DrivingModeManager
import com.example.driving.DrivingTransitionDecision
import com.example.ui.screens.SettingsScreen
import com.example.ui.theme.AutoMateTheme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class SettingsAndDrivingSensitivityTest {

    @get:Rule
    val composeRule = createComposeRule()

    private lateinit var context: Context
    private lateinit var settingsDataStore: SettingsDataStore
    private lateinit var workManager: WorkManager
    private lateinit var drivingModeManager: DrivingModeManager

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        workManager = runCatching { WorkManager.getInstance(context) }.getOrElse {
            WorkManager.initialize(context, Configuration.Builder().build())
            WorkManager.getInstance(context)
        }
        settingsDataStore = SettingsDataStore(context)
        drivingModeManager = DrivingModeManager(context, settingsDataStore, workManager)

        runBlocking {
            settingsDataStore.setAutoReplyEnabled(false)
            settingsDataStore.setDrivingModeEnabled(false)
            settingsDataStore.setAutoDetectDrivingEnabled(false)
            settingsDataStore.setDrivingModeSensitivity(DrivingModeSensitivity.MEDIUM)
            settingsDataStore.clearPendingVehicleTransition()
        }
    }

    @Test
    fun `evaluateVehicleTransition applies HIGH sensitivity immediately on enter and exit`() {
        val enterDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = true,
            currentDrivingModeEnabled = false,
            sensitivity = DrivingModeSensitivity.HIGH,
            pendingTransitionKind = ""
        )
        assertEquals(DrivingTransitionDecision.ImmediateEnter, enterDecision)

        val exitDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = false,
            currentDrivingModeEnabled = true,
            sensitivity = DrivingModeSensitivity.HIGH,
            pendingTransitionKind = ""
        )
        assertEquals(DrivingTransitionDecision.ImmediateExit, exitDecision)
    }

    @Test
    fun `evaluateVehicleTransition applies MEDIUM sensitivity immediate enter with 60s exit grace and cancels flap`() {
        val enterDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = true,
            currentDrivingModeEnabled = false,
            sensitivity = DrivingModeSensitivity.MEDIUM,
            pendingTransitionKind = ""
        )
        assertEquals(DrivingTransitionDecision.ImmediateEnter, enterDecision)

        val exitDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = false,
            currentDrivingModeEnabled = true,
            sensitivity = DrivingModeSensitivity.MEDIUM,
            pendingTransitionKind = ""
        )
        assertEquals(DrivingTransitionDecision.ScheduleDelayedExit(60_000L), exitDecision)

        // Re-entering before exit grace expires cancels the pending exit so mode stays active
        val resumeDrivingDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = true,
            currentDrivingModeEnabled = true,
            sensitivity = DrivingModeSensitivity.MEDIUM,
            pendingTransitionKind = DrivingModeManager.TRANSITION_EXIT
        )
        assertEquals(DrivingTransitionDecision.CancelPendingOnly, resumeDrivingDecision)
    }

    @Test
    fun `evaluateVehicleTransition applies LOW sensitivity 45s enter confirmation and ignores brief trigger`() {
        val enterDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = true,
            currentDrivingModeEnabled = false,
            sensitivity = DrivingModeSensitivity.LOW,
            pendingTransitionKind = ""
        )
        assertEquals(DrivingTransitionDecision.ScheduleDelayedEnter(45_000L), enterDecision)

        // Brief exit before confirmation window completes cancels pending enter
        val quickExitDecision = DrivingModeManager.evaluateVehicleTransition(
            enteredVehicle = false,
            currentDrivingModeEnabled = false,
            sensitivity = DrivingModeSensitivity.LOW,
            pendingTransitionKind = DrivingModeManager.TRANSITION_ENTER
        )
        assertEquals(DrivingTransitionDecision.CancelPendingOnly, quickExitDecision)
    }

    @Test
    fun `SettingsDataStore persists drivingModeSensitivity and handleVehicleTransition respects sensitivity`() = runBlocking {
        settingsDataStore.setDrivingModeSensitivity(DrivingModeSensitivity.HIGH)
        assertEquals(DrivingModeSensitivity.HIGH, settingsDataStore.currentSettings().drivingModeSensitivity)

        // When auto-detect is disabled, vehicle transition does not toggle driving mode
        drivingModeManager.handleVehicleTransition(enteredVehicle = true, nowMs = 1_000L)
        assertFalse(settingsDataStore.currentSettings().isDrivingModeEnabled)

        // Enable auto-detect and test HIGH sensitivity immediate activation & deactivation
        settingsDataStore.setAutoDetectDrivingEnabled(true)
        drivingModeManager.handleVehicleTransition(enteredVehicle = true, nowMs = 2_000L)
        assertTrue(settingsDataStore.currentSettings().isDrivingModeEnabled)

        drivingModeManager.handleVehicleTransition(enteredVehicle = false, nowMs = 3_000L)
        assertFalse(settingsDataStore.currentSettings().isDrivingModeEnabled)

        // Switch to LOW sensitivity: ENTER stores pending state without immediate activation, quick EXIT cancels it
        settingsDataStore.setDrivingModeSensitivity(DrivingModeSensitivity.LOW)
        drivingModeManager.handleVehicleTransition(enteredVehicle = true, nowMs = 4_000L)
        assertFalse(settingsDataStore.currentSettings().isDrivingModeEnabled)
        assertEquals(DrivingModeManager.TRANSITION_ENTER to 4_000L, settingsDataStore.getPendingVehicleTransition())

        drivingModeManager.handleVehicleTransition(enteredVehicle = false, nowMs = 10_000L)
        assertFalse(settingsDataStore.currentSettings().isDrivingModeEnabled)
        assertEquals("" to 0L, settingsDataStore.getPendingVehicleTransition())
    }

    @Test
    fun `SettingsScreen renders master service toggle, manual driving toggle, and 3 sensitivity tiers`() {
        var uiSettings by mutableStateOf(
            AutoMateSettings(
                isAutoReplyEnabled = false,
                isDrivingModeEnabled = false,
                drivingModeSensitivity = DrivingModeSensitivity.MEDIUM
            )
        )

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
                        onToggleAutoReply = { enabled ->
                            uiSettings = uiSettings.copy(isAutoReplyEnabled = enabled)
                        },
                        onToggleDrivingMode = { enabled ->
                            uiSettings = uiSettings.copy(isDrivingModeEnabled = enabled)
                        },
                        onSetDrivingModeSensitivity = { level ->
                            uiSettings = uiSettings.copy(drivingModeSensitivity = level)
                        }
                    )
                }
            }
        }

        // 1. Master service toggle reflects off -> click -> turns on
        composeRule.onNodeWithTag("settings_auto_reply_switch")
            .assertIsDisplayed()
            .assertIsOff()
            .performClick()
        composeRule.waitForIdle()
        assertTrue(uiSettings.isAutoReplyEnabled)
        composeRule.onNodeWithTag("settings_auto_reply_switch").assertIsOn()

        // 2. Manual driving mode toggle works
        composeRule.onNodeWithTag("settings_driving_mode_switch")
            .assertIsDisplayed()
            .assertIsOff()
            .performClick()
        composeRule.waitForIdle()
        assertTrue(uiSettings.isDrivingModeEnabled)
        composeRule.onNodeWithTag("settings_driving_mode_switch").assertIsOn()

        // 3. Sensitivity defaults to MEDIUM and switches cleanly between LOW and HIGH with updated description
        composeRule.onNode(hasScrollToNodeAction())
            .performScrollToNode(hasTestTag("driving_sensitivity_description"))
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("driving_sensitivity_medium").assertIsSelected()
        composeRule.onNodeWithText(DrivingModeSensitivity.MEDIUM.descriptionAr).assertIsDisplayed()

        composeRule.onNodeWithTag("driving_sensitivity_low").performClick()
        composeRule.waitForIdle()
        assertEquals(DrivingModeSensitivity.LOW, uiSettings.drivingModeSensitivity)
        composeRule.onNodeWithTag("driving_sensitivity_low").assertIsSelected()
        composeRule.onNodeWithText(DrivingModeSensitivity.LOW.descriptionAr).assertIsDisplayed()

        composeRule.onNodeWithTag("driving_sensitivity_high").performClick()
        composeRule.waitForIdle()
        assertEquals(DrivingModeSensitivity.HIGH, uiSettings.drivingModeSensitivity)
        composeRule.onNodeWithTag("driving_sensitivity_high").assertIsSelected()
        composeRule.onNodeWithText(DrivingModeSensitivity.HIGH.descriptionAr).assertIsDisplayed()
    }
}
