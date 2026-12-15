package com.example.service

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import androidx.work.ForegroundInfo
import com.example.AutoMateApp
import com.example.MainActivity
import com.example.R
import com.example.data.preferences.AutoMateSettings
import com.example.data.preferences.SettingsDataStore
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch

class AutoReplyKeepAliveService : Service() {

    @EntryPoint
    @InstallIn(SingletonComponent::class)
    interface KeepAliveEntryPoint {
        fun settingsDataStore(): SettingsDataStore
    }

    private val serviceScope = CoroutineScope(SupervisorJob() + Dispatchers.IO)

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> {
                _isRunning.value = false
                stopForeground(STOP_FOREGROUND_REMOVE)
                stopSelf()
                return START_NOT_STICKY
            }
            ACTION_PAUSE_AUTO_REPLY -> {
                _isRunning.value = false
                val pendingSettings = runCatching {
                    EntryPointAccessors.fromApplication(
                        applicationContext,
                        KeepAliveEntryPoint::class.java
                    ).settingsDataStore()
                }.getOrNull()
                if (pendingSettings != null) {
                    serviceScope.launch {
                        runCatching {
                            pendingSettings.setAutoReplyEnabled(false)
                            pendingSettings.setDrivingModeEnabled(false)
                        }
                    }
                }
                stopForeground(STOP_FOREGROUND_REMOVE)
                stopSelf()
                return START_NOT_STICKY
            }
        }

        ensureServiceChannel(this)
        val isDriving = intent?.getBooleanExtra(EXTRA_DRIVING_MODE, false) ?: false
        val notification = buildServiceNotification(this, isDriving)

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(
                NOTIFICATION_ID,
                notification,
                ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC
            )
        } else {
            startForeground(NOTIFICATION_ID, notification)
        }
        _isRunning.value = true

        return START_STICKY
    }

    override fun onDestroy() {
        _isRunning.value = false
        serviceScope.cancel()
        super.onDestroy()
    }

    companion object {
        const val NOTIFICATION_ID = 4041
        const val WORKER_QUEUE_NOTIFICATION_ID = 4042
        const val WORKER_FOLLOWUP_NOTIFICATION_ID = 4043

        const val ACTION_START = "com.example.action.START_KEEP_ALIVE"
        const val ACTION_STOP = "com.example.action.STOP_KEEP_ALIVE"
        const val ACTION_PAUSE_AUTO_REPLY = "com.example.action.PAUSE_AUTO_REPLY"
        const val EXTRA_DRIVING_MODE = "extra_driving_mode"

        private val _isRunning = MutableStateFlow(false)
        val isRunning: StateFlow<Boolean> = _isRunning.asStateFlow()

        fun ensureServiceChannel(context: Context) {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                val manager = context.getSystemService(NotificationManager::class.java) ?: return
                if (manager.getNotificationChannel(AutoMateApp.CHANNEL_ID_SERVICE) == null) {
                    val channel = NotificationChannel(
                        AutoMateApp.CHANNEL_ID_SERVICE,
                        context.getString(R.string.channel_service_name),
                        NotificationManager.IMPORTANCE_LOW
                    ).apply {
                        description = context.getString(R.string.channel_service_desc)
                        setShowBadge(false)
                    }
                    manager.createNotificationChannel(channel)
                }
            }
        }

        fun buildServiceNotification(context: Context, drivingMode: Boolean): Notification {
            ensureServiceChannel(context)
            val bodyText = if (drivingMode) {
                context.getString(R.string.notif_service_body_driving)
            } else {
                context.getString(R.string.notif_service_body_auto)
            }

            val openAppIntent = PendingIntent.getActivity(
                context,
                0,
                Intent(context, MainActivity::class.java),
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
            )

            val pauseIntent = PendingIntent.getService(
                context,
                1,
                Intent(context, AutoReplyKeepAliveService::class.java).apply {
                    action = ACTION_PAUSE_AUTO_REPLY
                },
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
            )

            return NotificationCompat.Builder(context, AutoMateApp.CHANNEL_ID_SERVICE)
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentTitle(context.getString(R.string.notif_service_title))
                .setContentText(bodyText)
                .setStyle(NotificationCompat.BigTextStyle().bigText(bodyText))
                .setContentIntent(openAppIntent)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setSilent(true)
                .setCategory(NotificationCompat.CATEGORY_SERVICE)
                .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
                .addAction(
                    android.R.drawable.ic_media_pause,
                    context.getString(R.string.notif_action_pause),
                    pauseIntent
                )
                .build()
        }

        fun buildWorkerForegroundInfo(
            context: Context,
            notificationId: Int,
            title: String,
            body: String
        ): ForegroundInfo {
            ensureServiceChannel(context)
            val openAppIntent = PendingIntent.getActivity(
                context,
                notificationId,
                Intent(context, MainActivity::class.java),
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
            )
            val notification = NotificationCompat.Builder(context, AutoMateApp.CHANNEL_ID_SERVICE)
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentTitle(title)
                .setContentText(body)
                .setContentIntent(openAppIntent)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setSilent(true)
                .setCategory(NotificationCompat.CATEGORY_SERVICE)
                .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
                .build()

            return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                ForegroundInfo(
                    notificationId,
                    notification,
                    ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC
                )
            } else {
                ForegroundInfo(notificationId, notification)
            }
        }

        fun syncWithSettings(context: Context, settings: AutoMateSettings) {
            val shouldRun = settings.keepAliveForegroundEnabled &&
                (settings.isAutoReplyEnabled || settings.isDrivingModeEnabled)
            syncState(
                context = context,
                active = shouldRun,
                drivingMode = settings.isDrivingModeEnabled
            )
        }

        fun syncState(context: Context, active: Boolean, drivingMode: Boolean) {
            runCatching {
                if (active) {
                    val intent = Intent(context, AutoReplyKeepAliveService::class.java).apply {
                        action = ACTION_START
                        putExtra(EXTRA_DRIVING_MODE, drivingMode)
                    }
                    ContextCompat.startForegroundService(context, intent)
                } else {
                    _isRunning.value = false
                    context.stopService(Intent(context, AutoReplyKeepAliveService::class.java))
                }
            }
        }
    }
}
