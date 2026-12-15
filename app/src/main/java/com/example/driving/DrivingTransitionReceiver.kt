package com.example.driving

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import com.google.android.gms.location.ActivityTransition
import com.google.android.gms.location.ActivityTransitionResult
import com.google.android.gms.location.DetectedActivity
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch

class DrivingTransitionReceiver : BroadcastReceiver() {

    @EntryPoint
    @InstallIn(SingletonComponent::class)
    interface ReceiverEntryPoint {
        fun drivingModeManager(): DrivingModeManager
    }

    override fun onReceive(context: Context, intent: Intent?) {
        if (intent == null || !ActivityTransitionResult.hasResult(intent)) return
        val result = ActivityTransitionResult.extractResult(intent) ?: return

        val entryPoint = EntryPointAccessors.fromApplication(
            context.applicationContext,
            ReceiverEntryPoint::class.java
        )
        val drivingModeManager = entryPoint.drivingModeManager()

        val pendingResult = goAsync()
        CoroutineScope(Dispatchers.IO).launch {
            try {
                for (event in result.transitionEvents) {
                    if (event.activityType == DetectedActivity.IN_VEHICLE) {
                        val enteredVehicle =
                            event.transitionType == ActivityTransition.ACTIVITY_TRANSITION_ENTER
                        drivingModeManager.handleVehicleTransition(enteredVehicle)
                    }
                }
            } finally {
                pendingResult.finish()
            }
        }
    }
}
