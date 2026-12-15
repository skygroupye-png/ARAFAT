package com.example.ui.screens

import android.Manifest
import android.net.Uri
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.animateColorAsState
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.filled.AccessibilityNew
import androidx.compose.material.icons.filled.Apps
import androidx.compose.material.icons.filled.BatteryChargingFull
import androidx.compose.material.icons.filled.BugReport
import androidx.compose.material.icons.filled.DeleteSweep
import androidx.compose.material.icons.filled.DirectionsCar
import androidx.compose.material.icons.filled.Download
import androidx.compose.material.icons.filled.Fingerprint
import androidx.compose.material.icons.filled.Groups
import androidx.compose.material.icons.filled.MonitorHeart
import androidx.compose.material.icons.filled.NotificationsActive
import androidx.compose.material.icons.filled.People
import androidx.compose.material.icons.filled.PowerSettingsNew
import androidx.compose.material.icons.filled.Schedule
import androidx.compose.material.icons.filled.Sync
import androidx.compose.material.icons.filled.Timer
import androidx.compose.material.icons.filled.Tune
import androidx.compose.material.icons.filled.Upload
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.Checkbox
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Slider
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TimePicker
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.material3.rememberTimePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.R
import com.example.data.preferences.AutoMateSettings
import com.example.data.preferences.DrivingModeSensitivity
import com.example.data.preferences.SupportedMessagingApp
import java.util.Locale
import kotlin.math.roundToInt

@OptIn(ExperimentalLayoutApi::class, ExperimentalMaterial3Api::class)
@Composable
fun SettingsScreen(
    settings: AutoMateSettings,
    contactFilterCount: Int,
    onNavigateToContactsFilter: () -> Unit,
    onSetReplyInGroups: (Boolean) -> Unit,
    onSetDelaySeconds: (Int) -> Unit,
    onSetCooldownMinutes: (Int) -> Unit,
    onSetScheduleEnabled: (Boolean) -> Unit,
    onSetScheduleWindow: (Int, Int, Int, Int) -> Unit,
    onSetAutoDetectDriving: (Boolean) -> Unit,
    onUpdateDrivingReplyText: (String) -> Unit,
    onTogglePackage: (String, Boolean) -> Unit,
    onSetAccessibilityFallback: (Boolean) -> Unit,
    onExportJson: (Uri) -> Unit,
    onImportJson: (Uri, Boolean) -> Unit,
    modifier: Modifier = Modifier,
    isBiometricAvailable: Boolean = false,
    onSetBiometricLock: (Boolean) -> Unit = {},
    diagnosticEventsCount: Int = 0,
    diagnosticErrorsCount: Int = 0,
    onSetDiagnosticLogging: (Boolean) -> Unit = {},
    onNavigateToDiagnostics: () -> Unit = {},
    onClearDiagnosticLogs: () -> Unit = {},
    onToggleAutoReply: (Boolean) -> Unit = {},
    onToggleDrivingMode: (Boolean) -> Unit = {},
    onSetDrivingModeSensitivity: (DrivingModeSensitivity) -> Unit = {},
    isKeepAliveRunning: Boolean = false,
    isBatteryOptimizationIgnored: Boolean = true,
    onSetKeepAliveForeground: (Boolean) -> Unit = {},
    onOpenBatteryOptimizationSettings: () -> Unit = {}
) {
    var pickingStartTime by remember { mutableStateOf(false) }
    var pickingEndTime by remember { mutableStateOf(false) }
    var drivingTextDraft by remember(settings.drivingModeReplyText) {
        mutableStateOf(settings.drivingModeReplyText)
    }
    var pendingImportUri by remember { mutableStateOf<Uri?>(null) }

    val activityRecognitionLauncher = rememberLauncherForActivityResult(
        contract = ActivityResultContracts.RequestPermission()
    ) { granted ->
        onSetAutoDetectDriving(granted)
    }

    val exportLauncher = rememberLauncherForActivityResult(
        contract = ActivityResultContracts.CreateDocument("application/json")
    ) { uri -> uri?.let(onExportJson) }

    val importLauncher = rememberLauncherForActivityResult(
        contract = ActivityResultContracts.OpenDocument()
    ) { uri ->
        if (uri != null) {
            pendingImportUri = uri
        }
    }

    Scaffold(
        modifier = modifier.fillMaxSize(),
        contentWindowInsets = WindowInsets(0),
        topBar = {
            TopAppBar(
                title = {
                    Text(
                        text = stringResource(R.string.settings_title),
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
            )
        }
    ) { innerPadding ->
        Box(
            modifier = Modifier
                .fillMaxSize()
                .padding(innerPadding),
            contentAlignment = Alignment.TopCenter
        ) {
            LazyColumn(
                modifier = Modifier
                    .fillMaxSize()
                    .widthIn(max = 680.dp),
                contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp)
            ) {

                // 1. Auto-Reply Service Master Control (Instant Sync with Home & Background Service)
                item {
                    AutoReplyMasterSettingsCard(
                        isAutoReplyEnabled = settings.isAutoReplyEnabled,
                        isDrivingModeEnabled = settings.isDrivingModeEnabled,
                        keepAliveForegroundEnabled = settings.keepAliveForegroundEnabled,
                        isKeepAliveRunning = isKeepAliveRunning,
                        isBatteryOptimizationIgnored = isBatteryOptimizationIgnored,
                        onToggleAutoReply = onToggleAutoReply,
                        onSetKeepAliveForeground = onSetKeepAliveForeground,
                        onOpenBatteryOptimizationSettings = onOpenBatteryOptimizationSettings
                    )
                }

                // 2. Driving Mode & Sensitivity Presets
                item {
                    SettingsSectionCard(title = stringResource(R.string.settings_section_driving)) {
                        // Manual Driving Mode Toggle
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.DirectionsCar,
                                    contentDescription = stringResource(R.string.settings_driving_manual_title),
                                    tint = if (settings.isDrivingModeEnabled) {
                                        MaterialTheme.colorScheme.tertiary
                                    } else {
                                        MaterialTheme.colorScheme.onSurfaceVariant
                                    }
                                )
                                Column {
                                    Text(
                                        text = stringResource(R.string.settings_driving_manual_title),
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = stringResource(R.string.settings_driving_manual_subtitle),
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.isDrivingModeEnabled,
                                onCheckedChange = onToggleDrivingMode,
                                modifier = Modifier.testTag("settings_driving_mode_switch")
                            )
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        // Auto-detect Driving Switch
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Tune,
                                    contentDescription = "الكشف التلقائي للقيادة",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "كشف ركوب السيارة تلقائياً",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "يستخدم Activity Recognition API لتفعيل وضع القيادة",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.isAutoDetectDrivingEnabled,
                                onCheckedChange = { enable ->
                                    if (enable && Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                                        activityRecognitionLauncher.launch(Manifest.permission.ACTIVITY_RECOGNITION)
                                    } else {
                                        onSetAutoDetectDriving(enable)
                                    }
                                },
                                modifier = Modifier.testTag("auto_detect_driving_switch")
                            )
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        // Driving Mode Sensitivity 3-Tier Preset Selector
                        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.SpaceBetween
                            ) {
                                Text(
                                    text = stringResource(R.string.settings_driving_sensitivity_title),
                                    style = MaterialTheme.typography.titleMedium
                                )
                                Surface(
                                    color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.7f),
                                    shape = MaterialTheme.shapes.small
                                ) {
                                    Text(
                                        text = settings.drivingModeSensitivity.labelAr,
                                        style = MaterialTheme.typography.labelMedium,
                                        fontWeight = FontWeight.Bold,
                                        color = MaterialTheme.colorScheme.onTertiaryContainer,
                                        modifier = Modifier.padding(horizontal = 8.dp, vertical = 3.dp)
                                    )
                                }
                            }

                            val sensitivityOptions = DrivingModeSensitivity.entries
                            SingleChoiceSegmentedButtonRow(
                                modifier = Modifier.fillMaxWidth()
                            ) {
                                sensitivityOptions.forEachIndexed { index, level ->
                                    val selected = settings.drivingModeSensitivity == level
                                    val tag = when (level) {
                                        DrivingModeSensitivity.LOW -> "driving_sensitivity_low"
                                        DrivingModeSensitivity.MEDIUM -> "driving_sensitivity_medium"
                                        DrivingModeSensitivity.HIGH -> "driving_sensitivity_high"
                                    }
                                    SegmentedButton(
                                        selected = selected,
                                        onClick = { onSetDrivingModeSensitivity(level) },
                                        shape = SegmentedButtonDefaults.itemShape(
                                            index = index,
                                            count = sensitivityOptions.size
                                        ),
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag(tag),
                                        label = {
                                            Text(
                                                text = level.labelAr,
                                                maxLines = 1,
                                                overflow = TextOverflow.Ellipsis
                                            )
                                        }
                                    )
                                }
                            }

                            Surface(
                                color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.5f),
                                shape = MaterialTheme.shapes.small,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .testTag("driving_sensitivity_description")
                            ) {
                                Text(
                                    text = settings.drivingModeSensitivity.descriptionAr,
                                    style = MaterialTheme.typography.bodyMedium,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    modifier = Modifier.padding(horizontal = 12.dp, vertical = 10.dp)
                                )
                            }
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        OutlinedTextField(
                            value = drivingTextDraft,
                            onValueChange = { drivingTextDraft = it },
                            label = { Text("رسالة الرد أثناء القيادة") },
                            minLines = 2,
                            modifier = Modifier.fillMaxWidth()
                        )
                        Button(
                            onClick = { onUpdateDrivingReplyText(drivingTextDraft.trim()) },
                            enabled = drivingTextDraft.isNotBlank() && drivingTextDraft != settings.drivingModeReplyText,
                            modifier = Modifier.align(Alignment.End)
                        ) {
                            Text("حفظ رسالة القيادة")
                        }
                    }
                }

                // 3. Smart Delay & Cooldown
                item {
                    SettingsSectionCard(title = "الرد الذكي (التأخير والتهدئة)") {
                        Row(
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.spacedBy(10.dp)
                        ) {
                            Icon(
                                imageVector = Icons.Filled.Timer,
                                contentDescription = "تأخير الرد",
                                tint = MaterialTheme.colorScheme.tertiary
                            )
                            Text(
                                text = if (settings.replyDelaySeconds == 0) {
                                    "الرد فوري (0 ثانية)"
                                } else {
                                    "تأخير الإرسال: ${settings.replyDelaySeconds} ثوانٍ"
                                },
                                style = MaterialTheme.typography.titleMedium
                            )
                        }

                        Slider(
                            value = settings.replyDelaySeconds.toFloat(),
                            onValueChange = { onSetDelaySeconds(it.roundToInt()) },
                            valueRange = 0f..60f,
                            steps = 11,
                            modifier = Modifier.testTag("reply_delay_slider")
                        )

                        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            listOf(0, 3, 5, 10, 30).forEach { sec ->
                                FilterChip(
                                    selected = settings.replyDelaySeconds == sec,
                                    onClick = { onSetDelaySeconds(sec) },
                                    label = { Text(if (sec == 0) "فوري" else "${sec} ث") }
                                )
                            }
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            Text(
                                text = "عدم تكرار الرد لنفس الشخص قبل مرور:",
                                style = MaterialTheme.typography.bodyLarge
                            )
                            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                listOf(0, 1, 2, 5, 15).forEach { mins ->
                                    FilterChip(
                                        selected = settings.cooldownMinutes == mins,
                                        onClick = { onSetCooldownMinutes(mins) },
                                        label = { Text(if (mins == 0) "بدون حد" else "$mins د") }
                                    )
                                }
                            }
                        }
                    }
                }

                // 4. WorkManager Schedule
                item {
                    SettingsSectionCard(title = "الجدول الزمني (WorkManager)") {
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Schedule,
                                    contentDescription = "الجدول الزمني",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "تشغيل وإيقاف تلقائي حسب الوقت",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "يعمل بالخلفية بدقة عبر WorkManager",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.isScheduleEnabled,
                                onCheckedChange = onSetScheduleEnabled,
                                modifier = Modifier.testTag("schedule_enabled_switch")
                            )
                        }

                        AnimatedVisibility(visible = settings.isScheduleEnabled) {
                            Row(
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .padding(top = 8.dp),
                                horizontalArrangement = Arrangement.spacedBy(10.dp)
                            ) {
                                OutlinedButton(
                                    onClick = { pickingStartTime = true },
                                    modifier = Modifier
                                        .weight(1f)
                                        .minimumInteractiveComponentSize()
                                        .testTag("schedule_start_time_btn")
                                ) {
                                    Text(
                                        "من: ${formatTime(settings.scheduleStartHour, settings.scheduleStartMinute)}"
                                    )
                                }
                                OutlinedButton(
                                    onClick = { pickingEndTime = true },
                                    modifier = Modifier
                                        .weight(1f)
                                        .minimumInteractiveComponentSize()
                                        .testTag("schedule_end_time_btn")
                                ) {
                                    Text(
                                        "إلى: ${formatTime(settings.scheduleEndHour, settings.scheduleEndMinute)}"
                                    )
                                }
                            }
                        }
                    }
                }

                // 5. Contacts Filter & Group Chats
                item {
                    SettingsSectionCard(title = "الجمهور والمجموعات") {
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .minimumInteractiveComponentSize()
                                .clickable(onClick = onNavigateToContactsFilter)
                                .padding(vertical = 8.dp)
                                .testTag("open_contacts_filter_row"),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.People,
                                    contentDescription = "فلترة جهات الاتصال",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "فلترة جهات الاتصال",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "${settings.contactFilterMode.labelAr} • $contactFilterCount اسم محفوظ",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Icon(
                                imageVector = Icons.AutoMirrored.Filled.KeyboardArrowRight,
                                contentDescription = "فتح إدارة جهات الاتصال"
                            )
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(vertical = 6.dp),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Groups,
                                    contentDescription = "دعم المجموعات",
                                    tint = MaterialTheme.colorScheme.secondary
                                )
                                Column {
                                    Text(
                                        text = "الرد التلقائي في المجموعات",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "تفعيل أو إيقاف الرد التلقائي داخل القروبات",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.replyInGroups,
                                onCheckedChange = onSetReplyInGroups,
                                modifier = Modifier.testTag("reply_in_groups_switch")
                            )
                        }
                    }
                }

                // 6. Supported Messaging Apps & Accessibility Fallback
                item {
                    SettingsSectionCard(title = "التطبيقات المدعومة وطريقة الإرسال") {
                        Row(
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.spacedBy(8.dp)
                        ) {
                            Icon(
                                imageVector = Icons.Filled.Apps,
                                contentDescription = "التطبيقات المدعومة",
                                tint = MaterialTheme.colorScheme.secondary
                            )
                            Text(
                                text = "اختر التطبيقات التي يراقبها AutoMate AI:",
                                style = MaterialTheme.typography.bodyLarge
                            )
                        }
                        SupportedMessagingApp.entries.forEach { app ->
                            val checked = app.packageName in settings.enabledPackages
                            Row(
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .clickable { onTogglePackage(app.packageName, !checked) }
                                    .padding(vertical = 4.dp),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.SpaceBetween
                            ) {
                                Column {
                                    Text(app.displayName, style = MaterialTheme.typography.bodyLarge)
                                    Text(
                                        app.packageName,
                                        style = MaterialTheme.typography.labelSmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                                Checkbox(
                                    checked = checked,
                                    onCheckedChange = { onTogglePackage(app.packageName, it) }
                                )
                            }
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(10.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.AccessibilityNew,
                                    contentDescription = "إمكانية الوصول",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        "الإرسال عبر AccessibilityService",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        "كتابة الرد والضغط على إرسال تلقائياً عند تعذر الرد المباشر",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.useAccessibilityFallback,
                                onCheckedChange = onSetAccessibilityFallback
                            )
                        }
                    }
                }

                // 7. Security & Biometric Lock
                item {
                    SettingsSectionCard(title = "الأمان والقفل البيومتري") {
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(10.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Fingerprint,
                                    contentDescription = "القفل البيومتري",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "قفل التطبيق بالبصمة",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = if (isBiometricAvailable) {
                                            "طلب المصادقة البيومترية عند فتح التطبيق"
                                        } else {
                                            "المصادقة البيومترية غير مفعلة على هذا الجهاز"
                                        },
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.isBiometricLockEnabled,
                                onCheckedChange = onSetBiometricLock,
                                enabled = isBiometricAvailable,
                                modifier = Modifier.testTag("biometric_lock_switch")
                            )
                        }
                    }
                }

                // 8. Local Backup (JSON)
                item {
                    SettingsSectionCard(title = "النسخ الاحتياطي المحلي (JSON)") {
                        Text(
                            text = "احفظ قواعد الردود وقوائم جهات الاتصال في ملف JSON محلي أو استعدها في أي وقت.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            horizontalArrangement = Arrangement.spacedBy(10.dp)
                        ) {
                            Button(
                                onClick = { exportLauncher.launch("automate_ai_backup.json") },
                                modifier = Modifier
                                    .weight(1f)
                                    .minimumInteractiveComponentSize()
                                    .testTag("settings_export_json_btn")
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Upload,
                                    contentDescription = "تصدير",
                                    modifier = Modifier.size(18.dp)
                                )
                                Spacer(modifier = Modifier.width(6.dp))
                                Text("تصدير", maxLines = 1, overflow = TextOverflow.Ellipsis)
                            }
                            OutlinedButton(
                                onClick = { importLauncher.launch(arrayOf("application/json", "text/plain")) },
                                modifier = Modifier
                                    .weight(1f)
                                    .minimumInteractiveComponentSize()
                                    .testTag("settings_import_json_btn")
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Download,
                                    contentDescription = "استيراد",
                                    modifier = Modifier.size(18.dp)
                                )
                                Spacer(modifier = Modifier.width(6.dp))
                                Text("استيراد", maxLines = 1, overflow = TextOverflow.Ellipsis)
                            }
                        }
                    }
                }

                // 9. Dedicated Diagnostics & Error Logging Section (Settings ONLY)
                item {
                    SettingsSectionCard(title = "التشخيص وسجل الأخطاء") {
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(10.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.MonitorHeart,
                                    contentDescription = "تفعيل التسجيل التشخيصي التفصيلي",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "تفعيل التسجيل التشخيصي التفصيلي",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "يسجل جميع مراحل المعالجة والمحركات (بحد أقصى 100 حدث مشفر)، بينما تُحفظ الأخطاء الحرجة دائماً.",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Switch(
                                checked = settings.diagnosticLoggingEnabled,
                                onCheckedChange = onSetDiagnosticLogging,
                                modifier = Modifier.testTag("diagnostic_logging_switch")
                            )
                        }

                        HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))

                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .minimumInteractiveComponentSize()
                                .clickable(onClick = onNavigateToDiagnostics)
                                .padding(vertical = 8.dp)
                                .testTag("open_diagnostics_row"),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp),
                                modifier = Modifier.weight(1f)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.BugReport,
                                    contentDescription = "سجل التشخيص والأخطاء",
                                    tint = if (diagnosticErrorsCount > 0) {
                                        MaterialTheme.colorScheme.error
                                    } else {
                                        MaterialTheme.colorScheme.secondary
                                    }
                                )
                                Column {
                                    Text(
                                        text = "سجل التشخيص والأخطاء",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "$diagnosticEventsCount حدث مسجل • $diagnosticErrorsCount خطأ أو تحذير",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Icon(
                                imageVector = Icons.AutoMirrored.Filled.KeyboardArrowRight,
                                contentDescription = "فتح سجل التشخيص والأخطاء"
                            )
                        }

                        OutlinedButton(
                            onClick = onClearDiagnosticLogs,
                            enabled = diagnosticEventsCount > 0,
                            modifier = Modifier
                                .fillMaxWidth()
                                .minimumInteractiveComponentSize()
                                .testTag("clear_diagnostics_btn")
                        ) {
                            Icon(
                                imageVector = Icons.Filled.DeleteSweep,
                                contentDescription = "مسح سجل التشخيص",
                                modifier = Modifier.size(18.dp)
                            )
                            Spacer(modifier = Modifier.width(6.dp))
                            Text("مسح سجل التشخيص")
                        }
                    }
                }

                item { Spacer(modifier = Modifier.height(20.dp)) }
            }
        }
    }

    if (pickingStartTime) {
        TimePickerModal(
            title = "وقت بدء التشغيل",
            initialHour = settings.scheduleStartHour,
            initialMinute = settings.scheduleStartMinute,
            onDismiss = { pickingStartTime = false },
            onConfirm = { h, m ->
                onSetScheduleWindow(h, m, settings.scheduleEndHour, settings.scheduleEndMinute)
                pickingStartTime = false
            }
        )
    }

    if (pickingEndTime) {
        TimePickerModal(
            title = "وقت الإيقاف",
            initialHour = settings.scheduleEndHour,
            initialMinute = settings.scheduleEndMinute,
            onDismiss = { pickingEndTime = false },
            onConfirm = { h, m ->
                onSetScheduleWindow(settings.scheduleStartHour, settings.scheduleStartMinute, h, m)
                pickingEndTime = false
            }
        )
    }

    pendingImportUri?.let { uri ->
        AlertDialog(
            onDismissRequest = { pendingImportUri = null },
            title = { Text("استيراد النسخة الاحتياطية") },
            text = { Text("هل تريد دمج القواعد المستوردة مع الحالية أم استبدالها بالكامل؟") },
            confirmButton = {
                Button(onClick = {
                    onImportJson(uri, false)
                    pendingImportUri = null
                }) {
                    Text("دمج")
                }
            },
            dismissButton = {
                TextButton(onClick = {
                    onImportJson(uri, true)
                    pendingImportUri = null
                }) {
                    Text("استبدال الكل")
                }
            }
        )
    }
}

@Composable
private fun AutoReplyMasterSettingsCard(
    isAutoReplyEnabled: Boolean,
    isDrivingModeEnabled: Boolean,
    keepAliveForegroundEnabled: Boolean,
    isKeepAliveRunning: Boolean,
    isBatteryOptimizationIgnored: Boolean,
    onToggleAutoReply: (Boolean) -> Unit,
    onSetKeepAliveForeground: (Boolean) -> Unit,
    onOpenBatteryOptimizationSettings: () -> Unit
) {
    val active = isAutoReplyEnabled || isDrivingModeEnabled
    val containerColor by animateColorAsState(
        targetValue = when {
            isDrivingModeEnabled -> MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.42f)
            isAutoReplyEnabled -> MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.36f)
            else -> MaterialTheme.colorScheme.surface
        },
        label = "serviceCardContainer"
    )
    val borderColor by animateColorAsState(
        targetValue = when {
            isDrivingModeEnabled -> MaterialTheme.colorScheme.tertiary.copy(alpha = 0.5f)
            isAutoReplyEnabled -> MaterialTheme.colorScheme.primary.copy(alpha = 0.45f)
            else -> MaterialTheme.colorScheme.outline.copy(alpha = 0.2f)
        },
        label = "serviceCardBorder"
    )
    val badgeColor = when {
        isDrivingModeEnabled -> MaterialTheme.colorScheme.tertiary
        isAutoReplyEnabled -> MaterialTheme.colorScheme.primary
        else -> MaterialTheme.colorScheme.onSurfaceVariant
    }
    val badgeLabel = when {
        isDrivingModeEnabled -> stringResource(R.string.settings_service_badge_driving)
        isAutoReplyEnabled -> stringResource(R.string.settings_service_badge_active)
        else -> stringResource(R.string.settings_service_badge_paused)
    }

    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("settings_service_status_card"),
        shape = MaterialTheme.shapes.medium,
        border = BorderStroke(1.dp, borderColor),
        colors = CardDefaults.cardColors(containerColor = containerColor)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Surface(
                    color = MaterialTheme.colorScheme.primary.copy(alpha = 0.12f),
                    shape = MaterialTheme.shapes.small
                ) {
                    Text(
                        text = stringResource(R.string.settings_section_service),
                        style = MaterialTheme.typography.labelLarge,
                        fontWeight = FontWeight.Bold,
                        color = MaterialTheme.colorScheme.primary,
                        modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
                    )
                }

                Surface(
                    color = badgeColor.copy(alpha = 0.16f),
                    shape = CircleShape
                ) {
                    Row(
                        modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(6.dp)
                    ) {
                        Box(
                            modifier = Modifier
                                .size(8.dp)
                                .clip(CircleShape)
                                .background(badgeColor)
                        )
                        Text(
                            text = badgeLabel,
                            style = MaterialTheme.typography.labelMedium,
                            fontWeight = FontWeight.SemiBold,
                            color = badgeColor,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                    }
                }
            }

            Row(
                modifier = Modifier.fillMaxWidth(),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    modifier = Modifier.weight(1f)
                ) {
                    Surface(
                        shape = CircleShape,
                        color = badgeColor.copy(alpha = 0.14f),
                        modifier = Modifier.size(42.dp)
                    ) {
                        Box(contentAlignment = Alignment.Center) {
                            Icon(
                                imageVector = Icons.Filled.PowerSettingsNew,
                                contentDescription = stringResource(R.string.settings_service_toggle_title),
                                tint = badgeColor
                            )
                        }
                    }
                    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
                        Text(
                            text = stringResource(R.string.settings_service_toggle_title),
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.SemiBold
                        )
                        Text(
                            text = if (active) {
                                stringResource(R.string.settings_service_toggle_subtitle_active)
                            } else {
                                stringResource(R.string.settings_service_toggle_subtitle_inactive)
                            },
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
                Spacer(modifier = Modifier.width(8.dp))
                Switch(
                    checked = isAutoReplyEnabled,
                    onCheckedChange = onToggleAutoReply,
                    modifier = Modifier.testTag("settings_auto_reply_switch")
                )
            }

            HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.2f))

            Row(
                modifier = Modifier.fillMaxWidth(),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    modifier = Modifier.weight(1f)
                ) {
                    Icon(
                        imageVector = Icons.Filled.NotificationsActive,
                        contentDescription = stringResource(R.string.settings_keep_alive_title),
                        tint = if (keepAliveForegroundEnabled) {
                            MaterialTheme.colorScheme.primary
                        } else {
                            MaterialTheme.colorScheme.onSurfaceVariant
                        }
                    )
                    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
                        Text(
                            text = stringResource(R.string.settings_keep_alive_title),
                            style = MaterialTheme.typography.titleMedium
                        )
                        Text(
                            text = stringResource(R.string.settings_keep_alive_subtitle),
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
                Spacer(modifier = Modifier.width(8.dp))
                Switch(
                    checked = keepAliveForegroundEnabled,
                    onCheckedChange = onSetKeepAliveForeground,
                    modifier = Modifier.testTag("keep_alive_foreground_switch")
                )
            }

            Surface(
                color = MaterialTheme.colorScheme.surface.copy(alpha = 0.7f),
                shape = MaterialTheme.shapes.small,
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag("foreground_service_status_badge")
            ) {
                Row(
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Box(
                        modifier = Modifier
                            .size(8.dp)
                            .clip(CircleShape)
                            .background(
                                if (isKeepAliveRunning) {
                                    MaterialTheme.colorScheme.primary
                                } else {
                                    MaterialTheme.colorScheme.onSurfaceVariant
                                }
                            )
                    )
                    Text(
                        text = if (isKeepAliveRunning) {
                            stringResource(R.string.settings_foreground_active_badge)
                        } else {
                            stringResource(R.string.settings_foreground_inactive_badge)
                        },
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.SemiBold,
                        color = if (isKeepAliveRunning) {
                            MaterialTheme.colorScheme.primary
                        } else {
                            MaterialTheme.colorScheme.onSurfaceVariant
                        }
                    )
                }
            }

            HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.2f))

            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag("battery_optimization_status_row"),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    modifier = Modifier.weight(1f)
                ) {
                    Icon(
                        imageVector = Icons.Filled.BatteryChargingFull,
                        contentDescription = stringResource(R.string.settings_battery_title),
                        tint = if (isBatteryOptimizationIgnored) {
                            MaterialTheme.colorScheme.primary
                        } else {
                            MaterialTheme.colorScheme.tertiary
                        }
                    )
                    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
                        Text(
                            text = stringResource(R.string.settings_battery_title),
                            style = MaterialTheme.typography.titleMedium
                        )
                        Text(
                            text = if (isBatteryOptimizationIgnored) {
                                stringResource(R.string.settings_battery_exempt)
                            } else {
                                stringResource(R.string.settings_battery_restricted)
                            },
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
                Spacer(modifier = Modifier.width(8.dp))
                if (isBatteryOptimizationIgnored) {
                    Surface(
                        color = MaterialTheme.colorScheme.primary.copy(alpha = 0.14f),
                        shape = CircleShape
                    ) {
                        Text(
                            text = stringResource(R.string.settings_battery_exempt_badge),
                            style = MaterialTheme.typography.labelMedium,
                            color = MaterialTheme.colorScheme.primary,
                            maxLines = 1,
                            modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp)
                        )
                    }
                } else {
                    FilledTonalButton(
                        onClick = onOpenBatteryOptimizationSettings,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("open_battery_settings_btn")
                    ) {
                        Text(
                            text = stringResource(R.string.settings_battery_open_btn),
                            maxLines = 1
                        )
                    }
                }
            }

            Surface(
                color = MaterialTheme.colorScheme.surface.copy(alpha = 0.65f),
                shape = MaterialTheme.shapes.small,
                modifier = Modifier.fillMaxWidth()
            ) {
                Row(
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Icon(
                        imageVector = Icons.Filled.Sync,
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.secondary,
                        modifier = Modifier.size(16.dp)
                    )
                    Text(
                        text = stringResource(R.string.settings_service_sync_note),
                        style = MaterialTheme.typography.labelMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }
            }
        }
    }
}

@Composable
private fun SettingsSectionCard(
    title: String,
    content: @Composable ColumnScope.() -> Unit
) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Surface(
                color = MaterialTheme.colorScheme.primary.copy(alpha = 0.12f),
                shape = MaterialTheme.shapes.small
            ) {
                Text(
                    text = title,
                    style = MaterialTheme.typography.labelLarge,
                    fontWeight = FontWeight.Bold,
                    color = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
                )
            }
            content()
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun TimePickerModal(
    title: String,
    initialHour: Int,
    initialMinute: Int,
    onDismiss: () -> Unit,
    onConfirm: (Int, Int) -> Unit
) {
    val state = rememberTimePickerState(
        initialHour = initialHour,
        initialMinute = initialMinute,
        is24Hour = false
    )
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = {
            TimePicker(state = state)
        },
        confirmButton = {
            Button(onClick = { onConfirm(state.hour, state.minute) }) {
                Text("تأكيد")
            }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) {
                Text("إلغاء")
            }
        }
    )
}

private fun formatTime(hour: Int, minute: Int): String {
    val period = if (hour < 12) "ص" else "م"
    val h12 = when {
        hour == 0 -> 12
        hour > 12 -> hour - 12
        else -> hour
    }
    return String.format(Locale.US, "%02d:%02d %s", h12, minute, period)
}
