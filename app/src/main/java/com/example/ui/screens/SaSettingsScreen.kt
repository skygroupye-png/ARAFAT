package com.example.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.HelpOutline
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Key
import androidx.compose.material.icons.filled.RestartAlt
import androidx.compose.material.icons.filled.Save
import androidx.compose.material.icons.filled.SmartToy
import androidx.compose.material.icons.filled.Sync
import androidx.compose.material.icons.filled.Visibility
import androidx.compose.material.icons.filled.VisibilityOff
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.example.R
import com.example.data.security.SmartAdvisorPrefs
import com.example.ui.components.UnifiedTestResultCard
import com.example.ui.viewmodel.SaSettingsViewModel

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SaSettingsScreen(
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    viewModel: SaSettingsViewModel = hiltViewModel()
) {
    BackHandler(onBack = onBack)

    val baseUrl by viewModel.baseUrl.collectAsStateWithLifecycle()
    val apiKeyRef by viewModel.apiKey.collectAsStateWithLifecycle()
    val enabled by viewModel.enabled.collectAsStateWithLifecycle()
    val testResult by viewModel.testResult.collectAsStateWithLifecycle()
    val isTesting by viewModel.isTesting.collectAsStateWithLifecycle()
    val saveStatus by viewModel.saveStatus.collectAsStateWithLifecycle()
    val capabilities by viewModel.capabilities.collectAsStateWithLifecycle()
    val isCheckingCapabilities by viewModel.isCheckingCapabilities.collectAsStateWithLifecycle()
    val isSyncingTelemetry by viewModel.isSyncingTelemetry.collectAsStateWithLifecycle()
    val telemetrySyncMessage by viewModel.telemetrySyncMessage.collectAsStateWithLifecycle()
    val remoteTelemetry by viewModel.remoteTelemetry.collectAsStateWithLifecycle()
    val autoSyncEnabled by viewModel.autoSyncEnabled.collectAsStateWithLifecycle()
    val autoSyncIntervalHours by viewModel.autoSyncIntervalHours.collectAsStateWithLifecycle()
    val lastAutoSyncStatus by viewModel.lastAutoSyncStatus.collectAsStateWithLifecycle()
    val isRunningBackgroundSyncNow by viewModel.isRunningBackgroundSyncNow.collectAsStateWithLifecycle()
    val snackbarHostState = remember { SnackbarHostState() }

    var apiKeyInput by remember { mutableStateOf("") }
    var showApiKey by remember { mutableStateOf(false) }

    LaunchedEffect(saveStatus) {
        saveStatus?.let { msg ->
            snackbarHostState.showSnackbar(msg)
            viewModel.consumeSaveStatus()
        }
    }

    Scaffold(
        modifier = modifier.fillMaxSize(),
        snackbarHost = { SnackbarHost(hostState = snackbarHostState) },
        topBar = {
            TopAppBar(
                title = { Text("Smart Advisor") },
                navigationIcon = {
                    IconButton(
                        onClick = onBack,
                        modifier = Modifier.testTag("sa_back_button")
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.ArrowBack,
                            contentDescription = "رجوع"
                        )
                    }
                },
                actions = {
                    TextButton(
                        onClick = viewModel::save,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("sa_save_button")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Save,
                            contentDescription = null,
                            modifier = Modifier.size(18.dp)
                        )
                        Spacer(modifier = Modifier.width(4.dp))
                        Text("احفظ")
                    }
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
                    .widthIn(max = 720.dp),
                contentPadding = PaddingValues(16.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp)
            ) {
                // Enable / Disable SmartAdvisor Card
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(
                            containerColor = MaterialTheme.colorScheme.surface
                        )
                    ) {
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(16.dp),
                            horizontalArrangement = Arrangement.SpaceBetween,
                            verticalAlignment = Alignment.CenterVertically
                        ) {
                            Row(
                                modifier = Modifier.weight(1f),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(12.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.SmartToy,
                                    contentDescription = "Smart Advisor",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Column {
                                    Text(
                                        text = "تفعيل Smart Advisor",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "مصدر بيانات متجرك الموثوقة (WooCommerce: المنتجات، الأسعار، الطلبات، السياسات) كأداة للمنسّق الذكي.",
                                        style = MaterialTheme.typography.bodyMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }
                            Spacer(modifier = Modifier.width(8.dp))
                            Switch(
                                checked = enabled,
                                onCheckedChange = viewModel::toggleEnabled,
                                modifier = Modifier.testTag("sa_enabled_switch")
                            )
                        }
                    }
                }

                // Credentials Card (Base URL + API Key)
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(
                            containerColor = MaterialTheme.colorScheme.surface
                        )
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Text(
                                text = "إعدادات الاتصال",
                                style = MaterialTheme.typography.titleMedium
                            )

                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                OutlinedTextField(
                                    value = baseUrl,
                                    onValueChange = viewModel::updateBaseUrl,
                                    label = { Text("رابط نقطة النهاية (Endpoint URL)") },
                                    placeholder = { Text(SmartAdvisorPrefs.DEFAULT_BASE_URL) },
                                    singleLine = true,
                                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("sa_base_url_input")
                                )
                            }

                            OutlinedButton(
                                onClick = viewModel::restoreDefaultUrl,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .minimumInteractiveComponentSize()
                                    .testTag("sa_restore_default_url_btn")
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.RestartAlt,
                                    contentDescription = null,
                                    modifier = Modifier.size(18.dp)
                                )
                                Spacer(modifier = Modifier.width(6.dp))
                                Text(
                                    text = "استعادة الرابط الافتراضي (777736225.com)",
                                    maxLines = 1,
                                    overflow = TextOverflow.Ellipsis
                                )
                            }

                            val hasKey = apiKeyRef.isNotBlank() && viewModel.hasStoredApiKey()
                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                OutlinedTextField(
                                    value = apiKeyInput,
                                    onValueChange = { newValue ->
                                        apiKeyInput = newValue
                                        if (newValue.trim().isNotEmpty()) {
                                            viewModel.updateApiKey(newValue)
                                        } else if (!hasKey) {
                                            viewModel.updateApiKey("")
                                        }
                                    },
                                    label = {
                                        Text(
                                            if (hasKey) "مفتاح API (محفوظ مشفراً — اكتب للتحديث)"
                                            else "مفتاح API (X-SA-API-Key)"
                                        )
                                    },
                                    placeholder = { Text("أدخل مفتاح Smart Advisor السري") },
                                    singleLine = true,
                                    leadingIcon = {
                                        Icon(
                                            imageVector = Icons.Filled.Key,
                                            contentDescription = "مفتاح API",
                                            tint = MaterialTheme.colorScheme.primary
                                        )
                                    },
                                    visualTransformation = if (showApiKey) {
                                        VisualTransformation.None
                                    } else {
                                        PasswordVisualTransformation()
                                    },
                                    trailingIcon = {
                                        IconButton(
                                            onClick = { showApiKey = !showApiKey },
                                            modifier = Modifier.testTag("sa_toggle_key_visibility")
                                        ) {
                                            Icon(
                                                imageVector = if (showApiKey) {
                                                    Icons.Filled.VisibilityOff
                                                } else {
                                                    Icons.Filled.Visibility
                                                },
                                                contentDescription = "إظهار أو إخفاء المفتاح"
                                            )
                                        }
                                    },
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("sa_api_key_input")
                                )
                            }

                            if (hasKey) {
                                Row(
                                    modifier = Modifier.fillMaxWidth(),
                                    horizontalArrangement = Arrangement.SpaceBetween,
                                    verticalAlignment = Alignment.CenterVertically
                                ) {
                                    Text(
                                        text = "مفتاح API محفوظ ومشفّر في SecretVault ($apiKeyRef)",
                                        style = MaterialTheme.typography.labelMedium,
                                        color = MaterialTheme.colorScheme.primary,
                                        modifier = Modifier.weight(1f)
                                    )
                                    TextButton(
                                        onClick = {
                                            apiKeyInput = ""
                                            viewModel.clearApiKey()
                                        },
                                        modifier = Modifier.testTag("sa_clear_key_button")
                                    ) {
                                        Text("مسح المفتاح")
                                    }
                                }
                            } else {
                                Text(
                                    text = "تنبيه: يتطلب المسار مفتاح API عبر ترويسة X-SA-API-Key. أدخل المفتاح قبل الاختبار.",
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.error,
                                    modifier = Modifier.testTag("sa_missing_key_hint")
                                )
                            }
                        }
                    }
                }

                // Connection Test Button + TestResultCard
                item {
                    Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                        Button(
                            onClick = viewModel::testConnection,
                            enabled = !isTesting,
                            modifier = Modifier
                                .fillMaxWidth()
                                .minimumInteractiveComponentSize()
                                .testTag("sa_test_connection_button")
                        ) {
                            if (isTesting) {
                                CircularProgressIndicator(
                                    modifier = Modifier.size(18.dp),
                                    strokeWidth = 2.dp,
                                    color = MaterialTheme.colorScheme.onPrimary
                                )
                                Spacer(modifier = Modifier.width(8.dp))
                                Text("جارٍ اختبار الاتصال...")
                            } else {
                                Icon(
                                    imageVector = Icons.AutoMirrored.Filled.Send,
                                    contentDescription = "اختبار الاتصال",
                                    modifier = Modifier.size(18.dp)
                                )
                                Spacer(modifier = Modifier.width(8.dp))
                                Text("اختبار الاتصال")
                            }
                        }

                        AnimatedVisibility(visible = testResult != null) {
                            testResult?.let { result ->
                                UnifiedTestResultCard(
                                    model = result.toUnifiedCardModel(),
                                    cardTestTag = "sa_test_result_card"
                                )
                            }
                        }
                    }
                }

                // WordPress Plugin Capabilities & Quality Telemetry Sync Card
                item {
                    Card(
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("sa_capabilities_card"),
                        colors = CardDefaults.cardColors(
                            containerColor = MaterialTheme.colorScheme.surface
                        )
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(10.dp)
                        ) {
                            Text(
                                text = "قدرات إضافة ووردبريس ومزامنة الجودة",
                                style = MaterialTheme.typography.titleMedium
                            )
                            Text(
                                text = "تحقق من تفعيل خصائص المرحلة الثانية والثالثة في إضافة Smart Advisor على متجرك وأرسل ملخص الجودة وإحصاءات منع التكرار.",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )

                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                OutlinedButton(
                                    onClick = viewModel::refreshCapabilities,
                                    enabled = !isCheckingCapabilities,
                                    modifier = Modifier
                                        .weight(1f)
                                        .minimumInteractiveComponentSize()
                                        .testTag("sa_check_capabilities_btn")
                                ) {
                                    if (isCheckingCapabilities) {
                                        CircularProgressIndicator(
                                            modifier = Modifier.size(16.dp),
                                            strokeWidth = 2.dp
                                        )
                                    } else {
                                        Icon(
                                            imageVector = Icons.Filled.CheckCircle,
                                            contentDescription = null,
                                            modifier = Modifier.size(16.dp)
                                        )
                                    }
                                    Spacer(modifier = Modifier.width(6.dp))
                                    Text(
                                        text = "فحص القدرات",
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                }

                                OutlinedButton(
                                    onClick = viewModel::syncQualityTelemetry,
                                    enabled = !isSyncingTelemetry,
                                    modifier = Modifier
                                        .weight(1f)
                                        .minimumInteractiveComponentSize()
                                        .testTag("sa_sync_telemetry_btn")
                                ) {
                                    if (isSyncingTelemetry) {
                                        CircularProgressIndicator(
                                            modifier = Modifier.size(16.dp),
                                            strokeWidth = 2.dp
                                        )
                                    } else {
                                        Icon(
                                            imageVector = Icons.Filled.Sync,
                                            contentDescription = null,
                                            modifier = Modifier.size(16.dp)
                                        )
                                    }
                                    Spacer(modifier = Modifier.width(6.dp))
                                    Text(
                                        text = "مزامنة الجودة",
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                }
                            }

                            telemetrySyncMessage?.let { msg ->
                                Text(
                                    text = msg,
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.primary
                                )
                            }

                            capabilities?.takeIf { it.fetchedAtMs > 0L }?.let { caps ->
                                if (caps.integrationDisabled) {
                                    Surface(
                                        color = MaterialTheme.colorScheme.errorContainer,
                                        shape = RoundedCornerShape(12.dp),
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .testTag("sa_integration_disabled_banner")
                                    ) {
                                        Text(
                                            text = stringResource(R.string.sa_integration_disabled_notice),
                                            style = MaterialTheme.typography.bodySmall,
                                            color = MaterialTheme.colorScheme.onErrorContainer,
                                            modifier = Modifier.padding(12.dp)
                                        )
                                    }
                                } else {
                                    HorizontalDivider()
                                    val metaParts = buildList {
                                        if (caps.pluginVersion.isNotBlank()) add("الإضافة v${caps.pluginVersion}")
                                        if (caps.qtmApiVersion.isNotBlank()) add("QTM ${caps.qtmApiVersion}")
                                        add("النسخة #${caps.rulesRevision}")
                                        add("مالك المحادثة: ${caps.conversationOwner}")
                                    }
                                    Text(
                                        text = metaParts.joinToString(" • "),
                                        style = MaterialTheme.typography.labelMedium,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                        modifier = Modifier.testTag("sa_plugin_meta_summary")
                                    )

                                    @OptIn(ExperimentalLayoutApi::class)
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(6.dp),
                                        verticalArrangement = Arrangement.spacedBy(6.dp)
                                    ) {
                                        SaCapabilityBadge("المعرفة", caps.knowledgeEnabled)
                                        SaCapabilityBadge("الذاكرة", caps.memoryEnabled)
                                        SaCapabilityBadge("الحسابات", caps.accountActionsEnabled)
                                        SaCapabilityBadge("السياق متعدد الأدوار", caps.activeContextSync)
                                        SaCapabilityBadge("مزامنة القواعد (${caps.rulesCount})", caps.rulesSyncEnabled)
                                        SaCapabilityBadge("تدقيق الجودة", caps.replyQualityGrounding)
                                        SaCapabilityBadge("مزامنة الإحصاءات", caps.qualityTelemetryEnabled)
                                        SaCapabilityBadge("الأسئلة المهيكلة", caps.structuredQuestions)
                                    }

                                    Text(
                                        text = stringResource(R.string.sa_plugin_skills_title),
                                        style = MaterialTheme.typography.labelLarge
                                    )
                                    @OptIn(ExperimentalLayoutApi::class)
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(6.dp),
                                        verticalArrangement = Arrangement.spacedBy(6.dp),
                                        modifier = Modifier.testTag("sa_skills_flow")
                                    ) {
                                        SaCapabilityBadge("البحث في المنتجات", caps.skills.productSearch)
                                        SaCapabilityBadge("العروض والخصومات", caps.skills.offersDiscounts)
                                        SaCapabilityBadge("سياسات المتجر", caps.skills.storePolicies)
                                        SaCapabilityBadge("موقع المتجر", caps.skills.storeLocation)
                                        SaCapabilityBadge("مشاريع وتفضيلات العميل", caps.skills.customerProjects)
                                    }

                                    Text(
                                        text = stringResource(R.string.sa_account_actions_detail_title),
                                        style = MaterialTheme.typography.labelLarge
                                    )
                                    @OptIn(ExperimentalLayoutApi::class)
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(6.dp),
                                        verticalArrangement = Arrangement.spacedBy(6.dp),
                                        modifier = Modifier.testTag("sa_account_actions_detail_flow")
                                    ) {
                                        SaCapabilityBadge(
                                            "تسجيل حساب جديد",
                                            caps.accountActionsEnabled && caps.accountActionsDetail.registration
                                        )
                                        SaCapabilityBadge(
                                            "رابط دخول سريع",
                                            caps.accountActionsEnabled && caps.accountActionsDetail.magicLogin
                                        )
                                    }

                                    if (caps.supportedDomains.isNotEmpty()) {
                                        Text(
                                            text = stringResource(R.string.sa_supported_domains_title),
                                            style = MaterialTheme.typography.labelLarge
                                        )
                                        @OptIn(ExperimentalLayoutApi::class)
                                        FlowRow(
                                            horizontalArrangement = Arrangement.spacedBy(6.dp),
                                            verticalArrangement = Arrangement.spacedBy(6.dp),
                                            modifier = Modifier.testTag("sa_supported_domains_flow")
                                        ) {
                                            caps.supportedDomains.forEach { domain ->
                                                SaCapabilityBadge(
                                                    label = domainLabelAr(domain),
                                                    active = caps.memoryEnabled
                                                )
                                            }
                                        }
                                    }
                                }
                            }

                            remoteTelemetry?.takeIf { it.ok }?.let { tel ->
                                Surface(
                                    color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.45f),
                                    shape = RoundedCornerShape(12.dp),
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("sa_remote_telemetry_card")
                                ) {
                                    Column(
                                        modifier = Modifier.padding(12.dp),
                                        verticalArrangement = Arrangement.spacedBy(6.dp)
                                    ) {
                                        Row(
                                            modifier = Modifier.fillMaxWidth(),
                                            horizontalArrangement = Arrangement.SpaceBetween,
                                            verticalAlignment = Alignment.CenterVertically
                                        ) {
                                            Text(
                                                text = stringResource(R.string.sa_remote_telemetry_title),
                                                style = MaterialTheme.typography.labelLarge,
                                                fontWeight = FontWeight.SemiBold
                                            )
                                            TextButton(
                                                onClick = viewModel::fetchRemoteTelemetry,
                                                enabled = !isSyncingTelemetry,
                                                modifier = Modifier
                                                    .minimumInteractiveComponentSize()
                                                    .testTag("sa_fetch_remote_telemetry_btn")
                                            ) {
                                                Text("تحديث")
                                            }
                                        }
                                        Text(
                                            text = "الرسائل: ${tel.totalMessages} | الردود: ${tel.totalReplies} | النجاح: ${"%.0f".format(tel.successRatePercent)}% | منع التكرار: ${tel.duplicatesPrevented} | ردود المتجر: ${tel.verifiedStoreReplies}",
                                            style = MaterialTheme.typography.bodySmall,
                                            color = MaterialTheme.colorScheme.onSurfaceVariant
                                        )
                                        if (tel.appVersion.isNotBlank()) {
                                            Text(
                                                text = "إصدار التطبيق المزامَن: ${tel.appVersion}",
                                                style = MaterialTheme.typography.labelSmall,
                                                color = MaterialTheme.colorScheme.primary
                                            )
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                // Scheduled Background WordPress Auto-Sync Card (Phase 4 - WorkManager)
                item {
                    Card(
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("sa_auto_sync_card"),
                        colors = CardDefaults.cardColors(
                            containerColor = MaterialTheme.colorScheme.surface
                        )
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
                                Column(modifier = Modifier.weight(1f)) {
                                    Text(
                                        text = "المزامنة المجدولة بالخلفية (WorkManager)",
                                        style = MaterialTheme.typography.titleMedium
                                    )
                                    Text(
                                        text = "تحديث متبادل تلقائي للقواعد وملخص الجودة مع ووردبريس عند توفر اتصال بالشبكة.",
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                                Spacer(modifier = Modifier.width(8.dp))
                                Switch(
                                    checked = autoSyncEnabled,
                                    onCheckedChange = viewModel::setAutoSyncEnabled,
                                    modifier = Modifier.testTag("sa_auto_sync_switch")
                                )
                            }

                            AnimatedVisibility(visible = autoSyncEnabled) {
                                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                    HorizontalDivider()
                                    Text(
                                        text = "فترة التشغيل الدورية: كل $autoSyncIntervalHours ساعة",
                                        style = MaterialTheme.typography.labelLarge
                                    )
                                    @OptIn(ExperimentalLayoutApi::class)
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                                        verticalArrangement = Arrangement.spacedBy(4.dp)
                                    ) {
                                        listOf(6, 12, 24).forEach { hours ->
                                            FilterChip(
                                                selected = autoSyncIntervalHours == hours,
                                                onClick = { viewModel.selectAutoSyncIntervalHours(hours) },
                                                label = { Text("كل $hours ساعة") },
                                                modifier = Modifier
                                                    .minimumInteractiveComponentSize()
                                                    .testTag("sa_auto_sync_interval_${hours}h")
                                            )
                                        }
                                    }
                                }
                            }

                            lastAutoSyncStatus?.takeIf { it.isNotBlank() }?.let { status ->
                                Text(
                                    text = "آخر حالة مزامنة مجدولة: $status",
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant
                                )
                            }

                            OutlinedButton(
                                onClick = viewModel::runBackgroundSyncNow,
                                enabled = !isRunningBackgroundSyncNow,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .minimumInteractiveComponentSize()
                                    .testTag("sa_auto_sync_now_btn")
                            ) {
                                if (isRunningBackgroundSyncNow) {
                                    CircularProgressIndicator(
                                        modifier = Modifier.size(16.dp),
                                        strokeWidth = 2.dp
                                    )
                                    Spacer(modifier = Modifier.width(6.dp))
                                    Text("جارٍ تشغيل المزامنة الكاملة...")
                                } else {
                                    Icon(
                                        imageVector = Icons.Filled.Sync,
                                        contentDescription = null,
                                        modifier = Modifier.size(16.dp)
                                    )
                                    Spacer(modifier = Modifier.width(6.dp))
                                    Text(
                                        text = "تشغيل مزامنة القواعد والجودة الآن",
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                }
                            }
                        }
                    }
                }

                // How SmartAdvisor Works Card
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(
                            containerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.35f)
                        )
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(8.dp)
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.AutoMirrored.Filled.HelpOutline,
                                    contentDescription = "كيف يعمل Smart Advisor",
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = "كيف يعمل Smart Advisor؟",
                                    style = MaterialTheme.typography.titleMedium
                                )
                            }
                            Text(
                                text = "1. أدخل رابط متجرك (يتم تلقائياً استخدام مسار /wp-json/smart-advisor/v1/whatsapp/reply).\n" +
                                    "2. أدخل مفتاح API ليتم تشفيره وحفظه في SecretVault وإرساله في ترويسة X-SA-API-Key.\n" +
                                    "3. عند تفعيل الميزة، يرسل التطبيق بيانات الرسالة (app, sender, message, group_name, phone) ويعيد رد المستشار الذكي فوراً.\n" +
                                    "4. اضغط \"اختبار الاتصال\" لإرسال رسالة تجريبية والتحقق من استجابة الخادم.",
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                        }
                    }
                }

                item {
                    Spacer(modifier = Modifier.height(24.dp))
                }
            }
        }
    }
}

@Composable
private fun SaCapabilityBadge(
    label: String,
    active: Boolean
) {
    Surface(
        color = if (active) {
            MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.7f)
        } else {
            MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.7f)
        },
        shape = RoundedCornerShape(50.dp)
    ) {
        Text(
            text = if (active) "✓ $label" else "— $label",
            style = MaterialTheme.typography.labelSmall,
            color = if (active) {
                MaterialTheme.colorScheme.onPrimaryContainer
            } else {
                MaterialTheme.colorScheme.onSurfaceVariant
            },
            modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
        )
    }
}

private fun domainLabelAr(domain: String): String = when (domain.trim().lowercase()) {
    "general" -> "عام"
    "perfumes" -> "العطور"
    "skincare" -> "العناية بالبشرة"
    "shoes" -> "الأحذية"
    "watches" -> "الساعات"
    "electronics" -> "الإلكترونيات"
    "fashion" -> "الأزياء"
    "home_kitchen" -> "المنزل والمطبخ"
    else -> domain
}


