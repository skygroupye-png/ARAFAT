package com.example.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.CloudDone
import androidx.compose.material.icons.filled.CloudDownload
import androidx.compose.material.icons.filled.CloudSync
import androidx.compose.material.icons.filled.CloudUpload
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import com.example.network.wordpress.WordPressRuleMergePolicy
import com.example.network.wordpress.WordPressRuleSyncStatus
import com.example.network.wordpress.WordPressSyncAuthMode
import com.example.network.wordpress.WordPressSyncConfig
import java.text.DateFormat
import java.util.Date

@Composable
fun WordPressRuleSyncDialog(
    syncStatus: WordPressRuleSyncStatus,
    currentConfig: WordPressSyncConfig,
    onDismiss: () -> Unit,
    onBidirectionalSync: () -> Unit,
    onPullRules: (WordPressRuleMergePolicy) -> Unit,
    onPushRules: () -> Unit,
    onSaveConfig: (
        customSiteUrl: String,
        authMode: WordPressSyncAuthMode,
        username: String,
        applicationPassword: String
    ) -> Unit,
    onOpenSaSettings: (() -> Unit)? = null
) {
    var showAdvancedConfig by remember { mutableStateOf(false) }
    var siteUrlInput by remember(currentConfig.siteUrl) { mutableStateOf(currentConfig.siteUrl) }
    var selectedAuthMode by remember(currentConfig.authMode) { mutableStateOf(currentConfig.authMode) }
    var usernameInput by remember(currentConfig.username) { mutableStateOf(currentConfig.username) }
    var appPasswordInput by remember { mutableStateOf("") }
    var pullPolicy by remember { mutableStateOf(WordPressRuleMergePolicy.MERGE_PREFER_REMOTE) }

    AlertDialog(
        onDismissRequest = onDismiss,
        title = {
            Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                Icon(
                    imageVector = Icons.Filled.CloudSync,
                    contentDescription = "مزامنة ووردبريس",
                    tint = MaterialTheme.colorScheme.primary
                )
                Text(
                    text = "مزامنة قواعد الرد مع ووردبريس",
                    fontWeight = FontWeight.Bold
                )
            }
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) {
                Surface(
                    color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f),
                    shape = MaterialTheme.shapes.small,
                    modifier = Modifier.fillMaxWidth()
                ) {
                    Column(
                        modifier = Modifier.padding(12.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        Text(
                            text = "الموقع المتصل: ${syncStatus.configuredSiteUrl.ifBlank { "غير مهيأ (اضبط رابط الموقع أو Smart Advisor)" }}",
                            style = MaterialTheme.typography.bodySmall
                        )
                        if (syncStatus.lastSyncTimeMs > 0L) {
                            val timeLabel = remember(syncStatus.lastSyncTimeMs) {
                                DateFormat.getDateTimeInstance(DateFormat.SHORT, DateFormat.SHORT)
                                    .format(Date(syncStatus.lastSyncTimeMs))
                            }
                            Text(
                                text = "آخر مزامنة: $timeLabel • النسخة: ${syncStatus.lastRevision} • قواعد الخادم: ${syncStatus.remoteRuleCount}",
                                style = MaterialTheme.typography.labelMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                        }
                        syncStatus.lastMessage?.takeIf { it.isNotBlank() }?.let { msg ->
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(6.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.CloudDone,
                                    contentDescription = null,
                                    modifier = Modifier.size(16.dp),
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = msg,
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.primary
                                )
                            }
                        }
                        syncStatus.lastError?.takeIf { it.isNotBlank() }?.let { err ->
                            Text(
                                text = err,
                                style = MaterialTheme.typography.labelMedium,
                                color = MaterialTheme.colorScheme.error
                            )
                        }
                    }
                }

                if (syncStatus.isSyncing) {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.Center,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        CircularProgressIndicator(modifier = Modifier.size(22.dp), strokeWidth = 2.dp)
                        Spacer(modifier = Modifier.width(8.dp))
                        Text("جاري المزامنة مع WordPress REST API...")
                    }
                }

                Button(
                    onClick = onBidirectionalSync,
                    enabled = !syncStatus.isSyncing,
                    modifier = Modifier
                        .fillMaxWidth()
                        .minimumInteractiveComponentSize()
                        .testTag("wp_sync_bidirectional_btn")
                ) {
                    Icon(Icons.Filled.CloudSync, contentDescription = null, modifier = Modifier.size(18.dp))
                    Spacer(modifier = Modifier.width(8.dp))
                    Text("مزامنة ذكية ثنائية الاتجاه")
                }

                Text(
                    text = "سياسة الجلب من ووردبريس:",
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant
                )
                Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    WordPressRuleMergePolicy.entries.forEach { policy ->
                        FilterChip(
                            selected = pullPolicy == policy,
                            onClick = { pullPolicy = policy },
                            label = {
                                Text(
                                    text = policy.labelAr,
                                    style = MaterialTheme.typography.labelSmall
                                )
                            },
                            modifier = Modifier.fillMaxWidth()
                        )
                    }
                }

                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    OutlinedButton(
                        onClick = { onPullRules(pullPolicy) },
                        enabled = !syncStatus.isSyncing,
                        modifier = Modifier
                            .weight(1f)
                            .minimumInteractiveComponentSize()
                            .testTag("wp_sync_pull_btn")
                    ) {
                        Icon(Icons.Filled.CloudDownload, contentDescription = null, modifier = Modifier.size(18.dp))
                        Spacer(modifier = Modifier.width(4.dp))
                        Text("جلب")
                    }
                    OutlinedButton(
                        onClick = onPushRules,
                        enabled = !syncStatus.isSyncing,
                        modifier = Modifier
                            .weight(1f)
                            .minimumInteractiveComponentSize()
                            .testTag("wp_sync_push_btn")
                    ) {
                        Icon(Icons.Filled.CloudUpload, contentDescription = null, modifier = Modifier.size(18.dp))
                        Spacer(modifier = Modifier.width(4.dp))
                        Text("رفع")
                    }
                }

                HorizontalDivider()

                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    TextButton(
                        onClick = { showAdvancedConfig = !showAdvancedConfig },
                        modifier = Modifier.testTag("wp_sync_toggle_config_btn")
                    ) {
                        Icon(Icons.Filled.Settings, contentDescription = null, modifier = Modifier.size(16.dp))
                        Spacer(modifier = Modifier.width(4.dp))
                        Text(if (showAdvancedConfig) "إخفاء إعدادات الاتصال" else "تخصيص رابط والمصادقة")
                    }
                    if (onOpenSaSettings != null) {
                        TextButton(
                            onClick = {
                                onDismiss()
                                onOpenSaSettings()
                            },
                            modifier = Modifier.testTag("wp_sync_open_sa_btn")
                        ) {
                            Text("إعدادات Smart Advisor")
                        }
                    }
                }

                if (showAdvancedConfig) {
                    OutlinedTextField(
                        value = siteUrlInput,
                        onValueChange = { siteUrlInput = it },
                        label = { Text("رابط موقع ووردبريس (HTTPS)") },
                        placeholder = { Text("https://example.com") },
                        singleLine = true,
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("wp_sync_site_url_input")
                    )

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(6.dp)
                    ) {
                        FilterChip(
                            selected = selectedAuthMode == WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
                            onClick = { selectedAuthMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY },
                            label = { Text("مفتاح Smart Advisor", style = MaterialTheme.typography.labelSmall) },
                            modifier = Modifier.weight(1f)
                        )
                        FilterChip(
                            selected = selectedAuthMode == WordPressSyncAuthMode.WP_APPLICATION_PASSWORD,
                            onClick = { selectedAuthMode = WordPressSyncAuthMode.WP_APPLICATION_PASSWORD },
                            label = { Text("Application Password", style = MaterialTheme.typography.labelSmall) },
                            modifier = Modifier.weight(1f)
                        )
                    }

                    if (selectedAuthMode == WordPressSyncAuthMode.WP_APPLICATION_PASSWORD) {
                        OutlinedTextField(
                            value = usernameInput,
                            onValueChange = { usernameInput = it },
                            label = { Text("اسم مستخدم ووردبريس") },
                            singleLine = true,
                            modifier = Modifier
                                .fillMaxWidth()
                                .testTag("wp_sync_username_input")
                        )
                        OutlinedTextField(
                            value = appPasswordInput,
                            onValueChange = { appPasswordInput = it },
                            label = { Text("كلمة مرور التطبيق (Application Password)") },
                            visualTransformation = PasswordVisualTransformation(),
                            singleLine = true,
                            modifier = Modifier
                                .fillMaxWidth()
                                .testTag("wp_sync_app_password_input")
                        )
                    }

                    OutlinedButton(
                        onClick = {
                            onSaveConfig(
                                siteUrlInput,
                                selectedAuthMode,
                                usernameInput,
                                appPasswordInput
                            )
                            appPasswordInput = ""
                        },
                        modifier = Modifier
                            .fillMaxWidth()
                            .minimumInteractiveComponentSize()
                            .testTag("wp_sync_save_config_btn")
                    ) {
                        Text("حفظ إعدادات مزامنة ووردبريس")
                    }
                }
            }
        },
        confirmButton = {
            TextButton(onClick = onDismiss) {
                Text("إغلاق")
            }
        }
    )
}
