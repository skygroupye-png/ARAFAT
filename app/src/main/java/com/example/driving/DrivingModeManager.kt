package com.example.driving

import android.Manifest
import android.annotation.SuppressLint
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.util.Log
import androidx.core.content.ContextCompat
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.workDataOf
import com.example.data.preferences.DrivingModeSensitivity
import com.example.data.preferences.SettingsDataStore
import com.example.service.AutoReplyKeepAliveService
import com.example.worker.DrivingConfirmationWorker
import com.google.android.gms.location.ActivityRecognition
import com.google.android.gms.location.ActivityTransition
import com.google.android.gms.location.ActivityTransitionRequest
import com.google.android.gms.location.DetectedActivity
import dagger.hilt.android.qualifiers.ApplicationContext
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton

sealed interface DrivingTransitionDecision {
    data object ImmediateEnter : DrivingTransitionDecision
    data object ImmediateExit : DrivingTransitionDecision
    data class ScheduleDelayedEnter(val delayMs: Long) : DrivingTransitionDecision
    data class ScheduleDelayedExit(val delayMs: Long) : DrivingTransitionDecision
    data object CancelPendingOnly : DrivingTransitionDecision
    data object NoOp : DrivingTransitionDecision
}

@Singleton
class DrivingModeManager @Inject constructor(
    @ApplicationContext private val context: Context,
    private val settingsDataStore: SettingsDataStore,
    private val workManager: WorkManager
) {
    suspend fun setDrivingMode(enabled: Boolean) {
        workManager.cancelUniqueWork(WORK_DRIVING_TRANSITION)
        settingsDataStore.clearPendingVehicleTransition()
        settingsDataStore.setDrivingModeEnabled(enabled)
        val current = settingsDataStore.currentSettings()
        AutoReplyKeepAliveService.syncWithSettings(context, current)
    }

    suspend fun handleVehicleTransition(
        enteredVehicle: Boolean,
        nowMs: Long = System.currentTimeMillis()
    ) {
        val current = settingsDataStore.currentSettings()
        if (!current.isAutoDetectDrivingEnabled) return

        val (pendingKind, _) = settingsDataStore.getPendingVehicleTransition()
        when (
            val decision = evaluateVehicleTransition(
                enteredVehicle = enteredVehicle,
                currentDrivingModeEnabled = current.isDrivingModeEnabled,
                sensitivity = current.drivingModeSensitivity,
                pendingTransitionKind = pendingKind
            )
        ) {
            DrivingTransitionDecision.ImmediateEnter -> setDrivingMode(true)
            DrivingTransitionDecision.ImmediateExit -> setDrivingMode(false)
            is DrivingTransitionDecision.ScheduleDelayedEnter -> {
                settingsDataStore.setPendingVehicleTransition(TRANSITION_ENTER, nowMs)
                enqueueConfirmationWork(TRANSITION_ENTER, nowMs, decision.delayMs)
            }
            is DrivingTransitionDecision.ScheduleDelayedExit -> {
                settingsDataStore.setPendingVehicleTransition(TRANSITION_EXIT, nowMs)
                enqueueConfirmationWork(TRANSITION_EXIT, nowMs, decision.delayMs)
            }
            DrivingTransitionDecision.CancelPendingOnly -> {
                workManager.cancelUniqueWork(WORK_DRIVING_TRANSITION)
                settingsDataStore.clearPendingVehicleTransition()
            }
            DrivingTransitionDecision.NoOp -> Unit
        }
    }

    private fun enqueueConfirmationWork(kind: String, transitionAtMs: Long, delayMs: Long) {
        val request = OneTimeWorkRequestBuilder<DrivingConfirmationWorker>()
            .setInitialDelay(delayMs.coerceAtLeast(1_000L), TimeUnit.MILLISECONDS)
            .setInputData(
                workDataOf(
                    DrivingConfirmationWorker.KEY_TRANSITION_KIND to kind,
                    DrivingConfirmationWorker.KEY_TRANSITION_AT_MS to transitionAtMs
                )
            )
            .build()
        workManager.enqueueUniqueWork(
            WORK_DRIVING_TRANSITION,
            ExistingWorkPolicy.REPLACE,
            request
        )
    }

    fun hasActivityRecognitionPermission(): Boolean {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            ContextCompat.checkSelfPermission(
                context,
                Manifest.permission.ACTIVITY_RECOGNITION
            ) == PackageManager.PERMISSION_GRANTED
        } else {
            true
        }
    }

    @SuppressLint("MissingPermission")
    fun setAutoDrivingDetection(enabled: Boolean): Boolean {
        val client = ActivityRecognition.getClient(context)
        val pendingIntent = buildTransitionPendingIntent()

        if (!enabled) {
            workManager.cancelUniqueWork(WORK_DRIVING_TRANSITION)
            runCatching { client.removeActivityTransitionUpdates(pendingIntent) }
            return true
        }

        if (!hasActivityRecognitionPermission()) {
            return false
        }

        val transitions = listOf(
            ActivityTransition.Builder()
                .setActivityType(DetectedActivity.IN_VEHICLE)
                .setActivityTransition(ActivityTransition.ACTIVITY_TRANSITION_ENTER)
                .build(),
            ActivityTransition.Builder()
                .setActivityType(DetectedActivity.IN_VEHICLE)
                .setActivityTransition(ActivityTransition.ACTIVITY_TRANSITION_EXIT)
                .build()
        )
        val request = ActivityTransitionRequest(transitions)

        return runCatching {
            client.requestActivityTransitionUpdates(request, pendingIntent)
                .addOnFailureListener { err ->
                    Log.w(TAG, "ActivityRecognition unavailable on this device", err)
                }
            true
        }.getOrDefault(false)
    }

    private fun buildTransitionPendingIntent(): PendingIntent {
        val intent = Intent(context, DrivingTransitionReceiver::class.java).apply {
            action = ACTION_DRIVING_TRANSITION
        }
        val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_MUTABLE
        } else {
            PendingIntent.FLAG_UPDATE_CURRENT
        }
        return PendingIntent.getBroadcast(context, REQUEST_CODE, intent, flags)
    }

    companion object {
        private const val TAG = "DrivingModeManager"
        private const val REQUEST_CODE = 5521
        private const val WORK_DRIVING_TRANSITION = "automate_driving_transition_confirm"
        const val ACTION_DRIVING_TRANSITION = "com.example.action.DRIVING_TRANSITION"
        const val TRANSITION_ENTER = "ENTER"
        const val TRANSITION_EXIT = "EXIT"

        fun evaluateVehicleTransition(
            enteredVehicle: Boolean,
            currentDrivingModeEnabled: Boolean,
            sensitivity: DrivingModeSensitivity,
            pendingTransitionKind: String = ""
        ): DrivingTransitionDecision {
            return if (enteredVehicle) {
                when {
                    pendingTransitionKind == TRANSITION_EXIT && currentDrivingModeEnabled ->
                        DrivingTransitionDecision.CancelPendingOnly
                    currentDrivingModeEnabled ->
                        if (pendingTransitionKind.isNotEmpty()) {
                            DrivingTransitionDecision.CancelPendingOnly
                        } else {
                            DrivingTransitionDecision.NoOp
                        }
                    sensitivity.enterConfirmationDelayMs <= 0L ->
                        DrivingTransitionDecision.ImmediateEnter
                    else ->
                        DrivingTransitionDecision.ScheduleDelayedEnter(sensitivity.enterConfirmationDelayMs)
                }
            } else {
                when {
                    pendingTransitionKind == TRANSITION_ENTER && !currentDrivingModeEnabled ->
                        DrivingTransitionDecision.CancelPendingOnly
                    !currentDrivingModeEnabled ->
                        if (pendingTransitionKind.isNotEmpty()) {
                            DrivingTransitionDecision.CancelPendingOnly
                        } else {
                            DrivingTransitionDecision.NoOp
                        }
                    sensitivity.exitGraceDelayMs <= 0L ->
                        DrivingTransitionDecision.ImmediateExit
                    else ->
                        DrivingTransitionDecision.ScheduleDelayedExit(sensitivity.exitGraceDelayMs)
                }
            }
        }
    }
}
