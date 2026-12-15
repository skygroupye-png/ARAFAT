package com.example.worker

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import com.example.data.preferences.SettingsDataStore
import com.example.driving.DrivingModeManager
import com.example.service.AutoReplyKeepAliveService
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject

@HiltWorker
class DrivingConfirmationWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val settingsDataStore: SettingsDataStore
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        val kind = inputData.getString(KEY_TRANSITION_KIND).orEmpty()
        val expectedAtMs = inputData.getLong(KEY_TRANSITION_AT_MS, 0L)
        if (kind.isBlank() || expectedAtMs <= 0L) {
            return Result.success()
        }

        val settings = settingsDataStore.currentSettings()
        if (!settings.isAutoDetectDrivingEnabled) {
            settingsDataStore.clearPendingVehicleTransition()
            return Result.success()
        }

        val (pendingKind, pendingAtMs) = settingsDataStore.getPendingVehicleTransition()
        if (pendingKind != kind || pendingAtMs != expectedAtMs) {
            return Result.success()
        }

        settingsDataStore.clearPendingVehicleTransition()
        val targetDriving = kind == DrivingModeManager.TRANSITION_ENTER
        settingsDataStore.setDrivingModeEnabled(targetDriving)
        AutoReplyKeepAliveService.syncState(
            context = applicationContext,
            active = settings.keepAliveForegroundEnabled && (settings.isAutoReplyEnabled || targetDriving),
            drivingMode = targetDriving
        )
        return Result.success()
    }

    companion object {
        const val KEY_TRANSITION_KIND = "key_driving_transition_kind"
        const val KEY_TRANSITION_AT_MS = "key_driving_transition_at_ms"
    }
}
