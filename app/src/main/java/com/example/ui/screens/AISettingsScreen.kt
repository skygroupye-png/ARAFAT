package com.example.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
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
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.CloudDone
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Description
import androidx.compose.material.icons.filled.FormatQuote
import androidx.compose.material.icons.filled.Psychology
import androidx.compose.material.icons.filled.Shield
import androidx.compose.material.icons.filled.SupportAgent
import androidx.compose.material.icons.filled.Tune
import androidx.compose.material.icons.filled.Visibility
import androidx.compose.material.icons.filled.VisibilityOff
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.MenuAnchorType
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Slider
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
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
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.example.R
import com.example.data.preferences.AiSettingsState
import com.example.data.preferences.ReplyLanguage
import com.example.data.preferences.ResponseLength
import com.example.data.preferences.ResponseTone
import com.example.data.preferences.UnunderstoodFallbackMode
import com.example.network.ai.AIReplyEngine
import com.example.ui.viewmodel.AISettingsViewModel
import java.util.Locale

@OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
@Composable
fun AISettingsScreen(
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    viewModel: AISettingsViewModel = hiltViewModel()
) {
    BackHandler(onBack = onBack)

    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbarHostState = remember { SnackbarHostState() }
    var providerExpanded by remember { mutableStateOf(false) }
    var apiKeyVisible by remember { mutableStateOf(false) }
    var newApiKeyVisible by remember { mutableStateOf(false) }
    var ollamaKeyVisible by remember { mutableStateOf(false) }

    LaunchedEffect(state.statusMessage) {
        state.statusMessage?.let { msg ->
            snackbarHostState.showSnackbar(msg)
            viewModel.consumeStatusMessage()
        }
    }

    Scaffold(
        modifier = modifier.fillMaxSize(),
        snackbarHost = { SnackbarHost(hostState = snackbarHostState) },
        topBar = {
            TopAppBar(
                title = { Text("إعدادات الذكاء الاصطناعي") },
                navigationIcon = {
                    IconButton(
                        onClick = onBack,
                        modifier = Modifier.testTag("ai_settings_back_button")
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.ArrowBack,
                            contentDescription = "رجوع"
                        )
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
                    .widthIn(max = 680.dp)
                    .testTag("ai_settings_list"),
                contentPadding = PaddingValues(16.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp)
            ) {
                // 1. Master Enable Switch
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(16.dp),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Column(modifier = Modifier.weight(1f)) {
                                Text(
                                    text = "تفعيل المنسّق الذكي الوحيد (AI Orchestrator)",
                                    style = MaterialTheme.typography.titleMedium
                                )
                                Text(
                                    text = "AI هو عقل المحادثة الوحيد: يدير الحوار عبر New API مع احتياطي Ollama/Qwen، ويستدعي Smart Advisor (بيانات المتجر) وWebhook (خدمات خارجية) كأدوات عند الحاجة.",
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant
                                )
                            }
                            Spacer(modifier = Modifier.width(12.dp))
                            Switch(
                                checked = state.enabled,
                                onCheckedChange = viewModel::setEnabled,
                                modifier = Modifier.testTag("ai_enabled_switch")
                            )
                        }
                    }
                }

                // 2. Primary AI Engine / New API Gateway
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.CloudDone,
                                    contentDescription = null,
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = "المحرك الرئيسي (New API / بوابة AI)",
                                    style = MaterialTheme.typography.titleMedium
                                )
                            }

                            ExposedDropdownMenuBox(
                                expanded = providerExpanded,
                                onExpandedChange = { providerExpanded = it }
                            ) {
                                OutlinedTextField(
                                    value = state.provider.labelAr,
                                    onValueChange = {},
                                    readOnly = true,
                                    label = { Text("مزود الذكاء الرئيسي") },
                                    trailingIcon = {
                                        ExposedDropdownMenuDefaults.TrailingIcon(expanded = providerExpanded)
                                    },
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .menuAnchor(MenuAnchorType.PrimaryNotEditable)
                                        .testTag("ai_provider_dropdown")
                                )
                                ExposedDropdownMenu(
                                    expanded = providerExpanded,
                                    onDismissRequest = { providerExpanded = false }
                                ) {
                                    AIReplyEngine.Provider.entries.forEach { provider ->
                                        DropdownMenuItem(
                                            text = { Text(provider.labelAr) },
                                            onClick = {
                                                viewModel.selectProvider(provider)
                                                providerExpanded = false
                                            }
                                        )
                                    }
                                }
                            }

                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                                    OutlinedTextField(
                                        value = state.primaryBaseUrl,
                                        onValueChange = viewModel::updatePrimaryBaseUrl,
                                        label = { Text("رابط بوابة New API (HTTPS)") },
                                        placeholder = { Text("https://api.yourdomain.com") },
                                        singleLine = true,
                                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .testTag("ai_primary_base_url_input")
                                    )

                                    OutlinedTextField(
                                        value = state.newApiKey.ifBlank { state.apiKey },
                                        onValueChange = { value ->
                                            if (state.provider == AIReplyEngine.Provider.NEW_API || state.primaryBaseUrl.isNotBlank()) {
                                                viewModel.updateNewApiKey(value)
                                            }
                                            viewModel.updateApiKey(value)
                                        },
                                        label = { Text("مفتاح API الرئيسي (SecretVault)") },
                                        singleLine = true,
                                        visualTransformation = if (apiKeyVisible || newApiKeyVisible) {
                                            VisualTransformation.None
                                        } else {
                                            PasswordVisualTransformation()
                                        },
                                        trailingIcon = {
                                            IconButton(onClick = {
                                                apiKeyVisible = !apiKeyVisible
                                                newApiKeyVisible = apiKeyVisible
                                            }) {
                                                Icon(
                                                    imageVector = if (apiKeyVisible) {
                                                        Icons.Filled.VisibilityOff
                                                    } else {
                                                        Icons.Filled.Visibility
                                                    },
                                                    contentDescription = if (apiKeyVisible) "إخفاء المفتاح" else "إظهار المفتاح"
                                                )
                                            }
                                        },
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .testTag("ai_api_key_input")
                                    )

                                    OutlinedTextField(
                                        value = state.primaryModel.ifBlank { state.model },
                                        onValueChange = { modelName ->
                                            viewModel.updatePrimaryModel(modelName)
                                            viewModel.selectModel(modelName)
                                        },
                                        label = { Text("اسم النموذج الرئيسي (قابل للتعديل)") },
                                        placeholder = { Text("gpt-4o-mini") },
                                        singleLine = true,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .testTag("ai_primary_model_input")
                                    )
                                }
                            }

                            Column {
                                Text(
                                    text = "درجة الإبداع (Temperature): ${
                                        String.format(Locale.US, "%.2f", state.temperature)
                                    }",
                                    style = MaterialTheme.typography.labelLarge
                                )
                                Slider(
                                    value = state.temperature,
                                    onValueChange = viewModel::updateTemperature,
                                    valueRange = 0f..1f,
                                    steps = 9,
                                    modifier = Modifier.testTag("ai_temperature_slider")
                                )
                            }

                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                OutlinedTextField(
                                    value = state.maxTokens.toString(),
                                    onValueChange = viewModel::updateMaxTokens,
                                    label = { Text("MaxTokens (50 - 1200)") },
                                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                                    singleLine = true,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("ai_max_tokens_input")
                                )
                            }

                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.SpaceBetween,
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Text(
                                    text = "حالة الرئيسي: ${state.lastPrimaryStatus}",
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.primary,
                                    modifier = Modifier.weight(1f)
                                )
                                OutlinedButton(
                                    onClick = viewModel::testAiReply,
                                    enabled = !state.isTesting,
                                    modifier = Modifier
                                        .minimumInteractiveComponentSize()
                                        .testTag("ai_test_button")
                                ) {
                                    if (state.isTesting) {
                                        CircularProgressIndicator(
                                            strokeWidth = 2.dp,
                                            modifier = Modifier.size(16.dp)
                                        )
                                        Spacer(modifier = Modifier.width(6.dp))
                                    } else {
                                        Icon(
                                            imageVector = Icons.Filled.Psychology,
                                            contentDescription = "اختبار الرئيسي",
                                            modifier = Modifier.padding(end = 6.dp)
                                        )
                                    }
                                    Text("اختبار New API", maxLines = 1, overflow = TextOverflow.Ellipsis)
                                }
                            }

                            state.testResult?.let { resultText ->
                                Surface(
                                    color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.4f),
                                    shape = MaterialTheme.shapes.small
                                ) {
                                    Text(
                                        text = "نتيجة اختبار الرئيسي: $resultText",
                                        style = MaterialTheme.typography.bodyMedium,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .padding(12.dp)
                                    )
                                }
                            }
                        }
                    }
                }

                // 3. Fallback Engine: Ollama / Qwen
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Text(
                                text = "المحرك الاحتياطي (Ollama / Qwen)",
                                style = MaterialTheme.typography.titleMedium
                            )

                            SettingSwitchRow(
                                title = "تفعيل التحويل التلقائي للاحتياطي",
                                subtitle = "ينتقل تلقائياً إلى نموذج Qwen عند تعطل أو مهلة المحرك الرئيسي.",
                                checked = state.fallbackEnabled,
                                onCheckedChange = viewModel::setFallbackEnabled,
                                testTag = "ai_fallback_enabled_switch"
                            )

                            SettingSwitchRow(
                                title = "تشغيل نموذج Qwen عبر بوابة New API",
                                subtitle = "مفيد إذا كانت البوابة تدير التوجيه بدلاً من رابط Ollama مباشر.",
                                checked = state.fallbackUseNewApiGateway,
                                onCheckedChange = viewModel::setFallbackUseNewApiGateway,
                                testTag = "ai_fallback_gateway_switch"
                            )

                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                                    if (!state.fallbackUseNewApiGateway) {
                                        OutlinedTextField(
                                            value = state.ollamaBaseUrl,
                                            onValueChange = viewModel::updateOllamaBaseUrl,
                                            label = { Text("رابط Ollama الخارجي الآمن (HTTPS)") },
                                            placeholder = { Text("https://ollama.yourdomain.com") },
                                            singleLine = true,
                                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                                            modifier = Modifier
                                                .fillMaxWidth()
                                                .testTag("ai_ollama_url_input")
                                        )

                                        OutlinedTextField(
                                            value = state.ollamaApiKey,
                                            onValueChange = viewModel::updateOllamaApiKey,
                                            label = { Text("مفتاح حماية Ollama/النفق (اختياري)") },
                                            singleLine = true,
                                            visualTransformation = if (ollamaKeyVisible) {
                                                VisualTransformation.None
                                            } else {
                                                PasswordVisualTransformation()
                                            },
                                            trailingIcon = {
                                                IconButton(onClick = { ollamaKeyVisible = !ollamaKeyVisible }) {
                                                    Icon(
                                                        imageVector = if (ollamaKeyVisible) {
                                                            Icons.Filled.VisibilityOff
                                                        } else {
                                                            Icons.Filled.Visibility
                                                        },
                                                        contentDescription = "إظهار/إخفاء مفتاح Ollama"
                                                    )
                                                }
                                            },
                                            modifier = Modifier
                                                .fillMaxWidth()
                                                .testTag("ai_ollama_key_input")
                                        )
                                    }

                                    OutlinedTextField(
                                        value = state.ollamaModel,
                                        onValueChange = viewModel::updateOllamaModel,
                                        label = { Text("اسم النموذج الاحتياطي") },
                                        placeholder = { Text(AiSettingsState.DEFAULT_QWEN_MODEL) },
                                        singleLine = true,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .testTag("ai_ollama_model_input")
                                    )
                                }
                            }

                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.SpaceBetween,
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Text(
                                    text = "حالة الاحتياطي: ${state.lastFallbackStatus}",
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.secondary,
                                    modifier = Modifier.weight(1f)
                                )
                                OutlinedButton(
                                    onClick = viewModel::testFallbackQwen,
                                    enabled = !state.isTestingFallback,
                                    modifier = Modifier
                                        .minimumInteractiveComponentSize()
                                        .testTag("ai_test_fallback_button")
                                ) {
                                    if (state.isTestingFallback) {
                                        CircularProgressIndicator(
                                            strokeWidth = 2.dp,
                                            modifier = Modifier.size(16.dp)
                                        )
                                        Spacer(modifier = Modifier.width(6.dp))
                                    }
                                    Text("اختبار Qwen", maxLines = 1, overflow = TextOverflow.Ellipsis)
                                }
                            }

                            state.fallbackTestResult?.let { fbText ->
                                Surface(
                                    color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.45f),
                                    shape = MaterialTheme.shapes.small
                                ) {
                                    Text(
                                        text = "نتيجة اختبار الاحتياطي: $fbText",
                                        style = MaterialTheme.typography.bodyMedium,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .padding(12.dp)
                                    )
                                }
                            }
                        }
                    }
                }

                // 4. Unified Style Controls: Tone, Length & Language
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Tune,
                                    contentDescription = null,
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = "نبرة الرد والطول واللغة (Unified Smart Reply)",
                                    style = MaterialTheme.typography.titleMedium
                                )
                            }

                            Text(
                                text = "نبرة الرد",
                                style = MaterialTheme.typography.labelLarge
                            )
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(8.dp),
                                verticalArrangement = Arrangement.spacedBy(4.dp)
                            ) {
                                ResponseTone.entries.forEach { tone ->
                                    FilterChip(
                                        selected = state.responseTone == tone,
                                        onClick = { viewModel.selectResponseTone(tone) },
                                        label = { Text(tone.labelAr) },
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag("ai_tone_chip_${tone.name}")
                                    )
                                }
                            }

                            if (state.responseTone == ResponseTone.CUSTOM) {
                                OutlinedTextField(
                                    value = state.customToneInstruction,
                                    onValueChange = viewModel::updateCustomToneInstruction,
                                    label = { Text("تعليمات النبرة المخصصة") },
                                    placeholder = { Text("مثال: رد بلهجة سعودية دافئة ومهذبة") },
                                    minLines = 2,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("ai_custom_tone_input")
                                )
                            }

                            Text(
                                text = "طول الرد المستهدف",
                                style = MaterialTheme.typography.labelLarge
                            )
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(8.dp),
                                verticalArrangement = Arrangement.spacedBy(4.dp)
                            ) {
                                ResponseLength.entries.forEach { len ->
                                    FilterChip(
                                        selected = state.responseLength == len,
                                        onClick = { viewModel.selectResponseLength(len) },
                                        label = { Text("${len.labelAr} (~${len.defaultMaxChars})") },
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag("ai_length_chip_${len.name}")
                                    )
                                }
                            }

                            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                                OutlinedTextField(
                                    value = if (state.maxReplyLengthChars > 0) state.maxReplyLengthChars.toString() else "",
                                    onValueChange = viewModel::updateMaxReplyLengthChars,
                                    label = { Text("الحد الأقصى لطول الرد بالحروف (40 - 2000)") },
                                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                                    singleLine = true,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("ai_max_reply_chars_input")
                                )
                            }

                            Text(
                                text = "لغة الرد",
                                style = MaterialTheme.typography.labelLarge
                            )
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(8.dp),
                                verticalArrangement = Arrangement.spacedBy(4.dp)
                            ) {
                                ReplyLanguage.entries.forEach { lang ->
                                    FilterChip(
                                        selected = state.replyLanguage == lang,
                                        onClick = { viewModel.selectReplyLanguage(lang) },
                                        label = { Text(lang.labelAr) },
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag("ai_language_chip_${lang.name}")
                                    )
                                }
                            }

                            if (state.replyLanguage == ReplyLanguage.CUSTOM) {
                                OutlinedTextField(
                                    value = state.customReplyLanguage,
                                    onValueChange = viewModel::updateCustomReplyLanguage,
                                    label = { Text("اسم اللغة المطلوبة") },
                                    placeholder = { Text("مثال: الفرنسية أو الأردية") },
                                    singleLine = true,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("ai_custom_language_input")
                                )
                            }
                        }
                    }
                }

                // 4b. AI Reply Templates (Greeting & Closing)
                item {
                    ReplyTemplatesSettingsCard(
                        state = state,
                        onToggleEnabled = viewModel::setReplyTemplatesEnabled,
                        onSelectGreeting = viewModel::selectGreetingTemplate,
                        onAddGreeting = viewModel::addCustomGreetingTemplate,
                        onRemoveGreeting = viewModel::removeGreetingTemplate,
                        onSelectClosing = viewModel::selectClosingTemplate,
                        onAddClosing = viewModel::addCustomClosingTemplate,
                        onRemoveClosing = viewModel::removeClosingTemplate
                    )
                }

                // 4c. Human Handoff Temporary Pause
                item {
                    HumanHandoffPauseSettingsCard(
                        state = state,
                        onTogglePauseEnabled = viewModel::setPauseOnHumanHandoffEnabled,
                        onSelectDurationMinutes = viewModel::selectHumanHandoffPauseMinutes,
                        onToggleAllowNewProduct = viewModel::setHumanHandoffAllowNewProductInquiry,
                        onClearAllPauses = viewModel::clearAllHandoffPauses
                    )
                }

                // 4d. Per-Conversation Manual Reply Freeze & Event Filter Status
                item {
                    ManualReplyFreezeSettingsCard(
                        state = state,
                        onToggleFreezeEnabled = viewModel::setPauseOnManualReplyEnabled,
                        onSelectDurationMinutes = viewModel::selectManualReplyFreezeMinutes,
                        onClearAllFreezes = viewModel::clearAllManualFreezes
                    )
                }

                // 5. Ununderstood Messages Handling
                item {
                    Card(
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("ai_ununderstood_section_card"),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Shield,
                                    contentDescription = null,
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = stringResource(R.string.ai_ununderstood_section_title),
                                    style = MaterialTheme.typography.titleMedium
                                )
                            }

                            SettingSwitchRow(
                                title = stringResource(R.string.ai_ununderstood_suppress_title),
                                subtitle = stringResource(R.string.ai_ununderstood_suppress_subtitle),
                                checked = state.suppressReplyWhenUnunderstood,
                                onCheckedChange = viewModel::setSuppressReplyWhenUnunderstood,
                                testTag = "ai_ununderstood_suppress_switch"
                            )

                            AnimatedVisibility(visible = state.suppressReplyWhenUnunderstood) {
                                Surface(
                                    color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.4f),
                                    shape = MaterialTheme.shapes.small
                                ) {
                                    Text(
                                        text = stringResource(R.string.ai_ununderstood_suppressed_active_hint),
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .padding(10.dp)
                                    )
                                }
                            }

                            HorizontalDivider()

                            Text(
                                text = stringResource(R.string.ai_ununderstood_fallback_modes_title),
                                style = MaterialTheme.typography.labelLarge
                            )

                            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                                UnunderstoodFallbackMode.entries.forEach { mode ->
                                    val isSelected = state.ununderstoodFallbackMode == mode
                                    Surface(
                                        shape = MaterialTheme.shapes.small,
                                        color = if (isSelected) {
                                            MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.45f)
                                        } else {
                                            MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.28f)
                                        },
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .minimumInteractiveComponentSize()
                                            .selectable(
                                                selected = isSelected,
                                                onClick = { viewModel.selectUnunderstoodFallbackMode(mode) },
                                                role = Role.RadioButton
                                            )
                                            .testTag("ai_ununderstood_mode_${mode.name}")
                                    ) {
                                        Row(
                                            modifier = Modifier
                                                .fillMaxWidth()
                                                .padding(horizontal = 12.dp, vertical = 10.dp),
                                            verticalAlignment = Alignment.CenterVertically,
                                            horizontalArrangement = Arrangement.spacedBy(10.dp)
                                        ) {
                                            RadioButton(
                                                selected = isSelected,
                                                onClick = null
                                            )
                                            Column(modifier = Modifier.weight(1f)) {
                                                Text(
                                                    text = mode.labelAr,
                                                    style = MaterialTheme.typography.bodyLarge
                                                )
                                                Text(
                                                    text = mode.descriptionAr,
                                                    style = MaterialTheme.typography.bodySmall,
                                                    color = MaterialTheme.colorScheme.onSurfaceVariant
                                                )
                                            }
                                        }
                                    }
                                }
                            }

                            AnimatedVisibility(
                                visible = state.ununderstoodFallbackMode == UnunderstoodFallbackMode.CUSTOM_REPLY
                            ) {
                                OutlinedTextField(
                                    value = state.ununderstoodCustomReply,
                                    onValueChange = viewModel::updateUnunderstoodCustomReply,
                                    label = { Text(stringResource(R.string.ai_ununderstood_custom_reply_label)) },
                                    placeholder = { Text(stringResource(R.string.ai_ununderstood_custom_reply_hint)) },
                                    minLines = 2,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .testTag("ai_ununderstood_custom_reply_input")
                                )
                            }
                        }
                    }
                }

                // 5b. Live Quality Gate & Bounded Auto-Retry (Phase 4)
                item {
                    Card(
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("ai_quality_gate_card"),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            SettingSwitchRow(
                                title = "بوابة الجودة التلقائية قبل الإرسال",
                                subtitle = "إذا انخفض تقييم الرد عن الحد الأدنى، يُجرى إصلاح تلقائي من بيانات المتجر الموثقة أو إعادة صياغة واحدة ذكية دون تكرار.",
                                checked = state.qualityGateEnabled,
                                onCheckedChange = viewModel::setQualityGateEnabled,
                                testTag = "ai_quality_gate_switch"
                            )

                            AnimatedVisibility(visible = state.qualityGateEnabled) {
                                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                    Text(
                                        text = "الحد الأدنى لقبول الرد مباشرة: ${state.qualityGateMinScore}%",
                                        style = MaterialTheme.typography.labelLarge
                                    )
                                    val thresholds = listOf(50 to "مرن (50%)", 55 to "متوازن (55%)", 70 to "صارم (70%)", 80 to "فائق (80%)")
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                                        verticalArrangement = Arrangement.spacedBy(4.dp)
                                    ) {
                                        thresholds.forEach { (value, label) ->
                                            FilterChip(
                                                selected = state.qualityGateMinScore == value,
                                                onClick = { viewModel.selectQualityGateMinScore(value) },
                                                label = { Text(label) },
                                                modifier = Modifier
                                                    .minimumInteractiveComponentSize()
                                                    .testTag("ai_quality_gate_threshold_$value")
                                            )
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                // 6. System Prompt, Safe Fallback & Save (Memory & Tools moved to ToolsAndMemoryScreen)
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Description,
                                    contentDescription = null,
                                    tint = MaterialTheme.colorScheme.primary
                                )
                                Text(
                                    text = "التوجيه الأساسي والرد البديل الآمن",
                                    style = MaterialTheme.typography.titleMedium
                                )
                            }

                            Text(
                                text = "تُدار إعدادات ذاكرة المحادثة وأدوات Smart Advisor وWebhook من تبويب «الأدوات والذاكرة».",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )

                            OutlinedTextField(
                                value = state.safeFallbackReply,
                                onValueChange = viewModel::updateSafeFallbackReply,
                                label = { Text("رد بديل آمن عند فشل جميع المحركات (اختياري)") },
                                placeholder = { Text("اتركه فارغاً لعدم إرسال رد غير موثوق") },
                                singleLine = false,
                                minLines = 2,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .testTag("ai_safe_fallback_input")
                            )

                            OutlinedTextField(
                                value = state.systemPrompt,
                                onValueChange = viewModel::updateSystemPrompt,
                                label = { Text("التوجيه الأساسي (System Prompt)") },
                                minLines = 3,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .testTag("ai_system_prompt_input")
                            )

                            if (state.lastErrorRedacted.isNotBlank()) {
                                Surface(
                                    color = MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.55f),
                                    shape = MaterialTheme.shapes.small
                                ) {
                                    Text(
                                        text = "آخر خطأ منقّح: ${state.lastErrorRedacted}",
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onErrorContainer,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .padding(10.dp)
                                    )
                                }
                            }

                            Button(
                                onClick = viewModel::saveSettings,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .minimumInteractiveComponentSize()
                                    .testTag("ai_save_button")
                            ) {
                                Text(
                                    text = "حفظ إعدادات المحرك والأسلوب",
                                    maxLines = 1,
                                    overflow = TextOverflow.Ellipsis
                                )
                            }
                        }
                    }
                }

                item { Spacer(modifier = Modifier.height(16.dp)) }
            }
        }
    }
}

@Composable
private fun SettingSwitchRow(
    title: String,
    subtitle: String,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    testTag: String
) {
    Row(
        modifier = Modifier.fillMaxWidth(),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.SpaceBetween
    ) {
        Column(modifier = Modifier.weight(1f)) {
            Text(text = title, style = MaterialTheme.typography.bodyLarge)
            Text(
                text = subtitle,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant
            )
        }
        Spacer(modifier = Modifier.width(12.dp))
        Switch(
            checked = checked,
            onCheckedChange = onCheckedChange,
            modifier = Modifier.testTag(testTag)
        )
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun ReplyTemplatesSettingsCard(
    state: com.example.ui.viewmodel.AISettingsUiState,
    onToggleEnabled: (Boolean) -> Unit,
    onSelectGreeting: (String) -> Unit,
    onAddGreeting: (String) -> Unit,
    onRemoveGreeting: (String) -> Unit,
    onSelectClosing: (String) -> Unit,
    onAddClosing: (String) -> Unit,
    onRemoveClosing: (String) -> Unit
) {
    var customGreetingInput by remember { mutableStateOf("") }
    var customClosingInput by remember { mutableStateOf("") }

    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("ai_reply_templates_card"),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                Icon(
                    imageVector = Icons.Filled.FormatQuote,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.primary
                )
                Text(
                    text = stringResource(R.string.ai_reply_templates_title),
                    style = MaterialTheme.typography.titleMedium
                )
            }

            SettingSwitchRow(
                title = stringResource(R.string.ai_reply_templates_switch_title),
                subtitle = stringResource(R.string.ai_reply_templates_switch_subtitle),
                checked = state.replyTemplatesEnabled,
                onCheckedChange = onToggleEnabled,
                testTag = "ai_reply_templates_switch"
            )

            AnimatedVisibility(visible = state.replyTemplatesEnabled) {
                Column(verticalArrangement = Arrangement.spacedBy(14.dp)) {
                    HorizontalDivider()

                    // Greeting Templates
                    Text(
                        text = stringResource(R.string.ai_reply_templates_greeting_header),
                        style = MaterialTheme.typography.labelLarge
                    )
                    FlowRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        FilterChip(
                            selected = state.selectedGreetingTemplate.isBlank(),
                            onClick = { onSelectGreeting("") },
                            label = { Text(stringResource(R.string.ai_reply_templates_none)) },
                            modifier = Modifier
                                .minimumInteractiveComponentSize()
                                .testTag("ai_greeting_none_chip")
                        )
                        state.greetingTemplates.forEachIndexed { idx, tpl ->
                            FilterChip(
                                selected = state.selectedGreetingTemplate == tpl,
                                onClick = { onSelectGreeting(tpl) },
                                label = {
                                    Text(
                                        text = tpl,
                                        maxLines = 2,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                },
                                trailingIcon = {
                                    IconButton(
                                        onClick = { onRemoveGreeting(tpl) },
                                        modifier = Modifier
                                            .size(24.dp)
                                            .testTag("ai_greeting_delete_$idx")
                                    ) {
                                        Icon(
                                            imageVector = Icons.Filled.Close,
                                            contentDescription = stringResource(R.string.ai_reply_templates_delete_desc),
                                            modifier = Modifier.size(16.dp)
                                        )
                                    }
                                },
                                modifier = Modifier
                                    .minimumInteractiveComponentSize()
                                    .testTag("ai_greeting_chip_$idx")
                            )
                        }
                    }

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        OutlinedTextField(
                            value = customGreetingInput,
                            onValueChange = { customGreetingInput = it },
                            label = { Text(stringResource(R.string.ai_reply_templates_custom_greeting_label)) },
                            placeholder = { Text("أهلاً وسهلاً بك في متجرنا 🌹") },
                            singleLine = true,
                            modifier = Modifier
                                .weight(1f)
                                .testTag("ai_custom_greeting_input")
                        )
                        OutlinedButton(
                            onClick = {
                                if (customGreetingInput.isNotBlank()) {
                                    onAddGreeting(customGreetingInput)
                                    customGreetingInput = ""
                                }
                            },
                            enabled = customGreetingInput.isNotBlank(),
                            modifier = Modifier
                                .minimumInteractiveComponentSize()
                                .testTag("ai_add_greeting_button")
                        ) {
                            Icon(
                                imageVector = Icons.Filled.Add,
                                contentDescription = null,
                                modifier = Modifier.size(18.dp)
                            )
                            Spacer(modifier = Modifier.width(4.dp))
                            Text(
                                text = stringResource(R.string.ai_reply_templates_add_btn),
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                        }
                    }

                    HorizontalDivider()

                    // Closing Templates
                    Text(
                        text = stringResource(R.string.ai_reply_templates_closing_header),
                        style = MaterialTheme.typography.labelLarge
                    )
                    FlowRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        FilterChip(
                            selected = state.selectedClosingTemplate.isBlank(),
                            onClick = { onSelectClosing("") },
                            label = { Text(stringResource(R.string.ai_reply_templates_none)) },
                            modifier = Modifier
                                .minimumInteractiveComponentSize()
                                .testTag("ai_closing_none_chip")
                        )
                        state.closingTemplates.forEachIndexed { idx, tpl ->
                            FilterChip(
                                selected = state.selectedClosingTemplate == tpl,
                                onClick = { onSelectClosing(tpl) },
                                label = {
                                    Text(
                                        text = tpl,
                                        maxLines = 2,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                },
                                trailingIcon = {
                                    IconButton(
                                        onClick = { onRemoveClosing(tpl) },
                                        modifier = Modifier
                                            .size(24.dp)
                                            .testTag("ai_closing_delete_$idx")
                                    ) {
                                        Icon(
                                            imageVector = Icons.Filled.Close,
                                            contentDescription = stringResource(R.string.ai_reply_templates_delete_desc),
                                            modifier = Modifier.size(16.dp)
                                        )
                                    }
                                },
                                modifier = Modifier
                                    .minimumInteractiveComponentSize()
                                    .testTag("ai_closing_chip_$idx")
                            )
                        }
                    }

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        OutlinedTextField(
                            value = customClosingInput,
                            onValueChange = { customClosingInput = it },
                            label = { Text(stringResource(R.string.ai_reply_templates_custom_closing_label)) },
                            placeholder = { Text("يسعدنا تواصلك معنا دائماً ✨") },
                            singleLine = true,
                            modifier = Modifier
                                .weight(1f)
                                .testTag("ai_custom_closing_input")
                        )
                        OutlinedButton(
                            onClick = {
                                if (customClosingInput.isNotBlank()) {
                                    onAddClosing(customClosingInput)
                                    customClosingInput = ""
                                }
                            },
                            enabled = customClosingInput.isNotBlank(),
                            modifier = Modifier
                                .minimumInteractiveComponentSize()
                                .testTag("ai_add_closing_button")
                        ) {
                            Icon(
                                imageVector = Icons.Filled.Add,
                                contentDescription = null,
                                modifier = Modifier.size(18.dp)
                            )
                            Spacer(modifier = Modifier.width(4.dp))
                            Text(
                                text = stringResource(R.string.ai_reply_templates_add_btn),
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                        }
                    }

                    // Live Preview
                    val previewText = com.example.engine.AiReplyTemplateFormatter.applyTemplates(
                        replyText = "يتوفر لدينا المنتج المطلوب بسعر مناسب وجودة عالية.",
                        settings = AiSettingsState(
                            replyTemplatesEnabled = state.replyTemplatesEnabled,
                            selectedGreetingTemplate = state.selectedGreetingTemplate,
                            selectedClosingTemplate = state.selectedClosingTemplate
                        )
                    )
                    Surface(
                        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.42f),
                        shape = MaterialTheme.shapes.small,
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("ai_reply_templates_preview")
                    ) {
                        Column(
                            modifier = Modifier.padding(12.dp),
                            verticalArrangement = Arrangement.spacedBy(4.dp)
                        ) {
                            Text(
                                text = stringResource(R.string.ai_reply_templates_preview_title),
                                style = MaterialTheme.typography.labelMedium,
                                color = MaterialTheme.colorScheme.primary
                            )
                            Text(
                                text = previewText,
                                style = MaterialTheme.typography.bodyMedium
                            )
                        }
                    }
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun HumanHandoffPauseSettingsCard(
    state: com.example.ui.viewmodel.AISettingsUiState,
    onTogglePauseEnabled: (Boolean) -> Unit,
    onSelectDurationMinutes: (Int) -> Unit,
    onToggleAllowNewProduct: (Boolean) -> Unit,
    onClearAllPauses: () -> Unit
) {
    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("ai_handoff_pause_card"),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                Icon(
                    imageVector = Icons.Filled.SupportAgent,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.primary
                )
                Text(
                    text = stringResource(R.string.ai_handoff_pause_title),
                    style = MaterialTheme.typography.titleMedium
                )
            }

            SettingSwitchRow(
                title = stringResource(R.string.ai_handoff_pause_switch_title),
                subtitle = stringResource(R.string.ai_handoff_pause_switch_subtitle),
                checked = state.pauseOnHumanHandoffEnabled,
                onCheckedChange = onTogglePauseEnabled,
                testTag = "ai_handoff_pause_switch"
            )

            AnimatedVisibility(visible = state.pauseOnHumanHandoffEnabled) {
                Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                    HorizontalDivider()

                    Text(
                        text = stringResource(R.string.ai_handoff_pause_duration_title),
                        style = MaterialTheme.typography.labelLarge
                    )

                    val durationOptions = listOf(
                        30 to "30 دقيقة",
                        60 to "ساعة",
                        120 to "ساعتان",
                        240 to "4 ساعات",
                        720 to "12 ساعة",
                        1440 to "24 ساعة"
                    )
                    FlowRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        durationOptions.forEach { (minutes, label) ->
                            FilterChip(
                                selected = state.humanHandoffPauseMinutes == minutes,
                                onClick = { onSelectDurationMinutes(minutes) },
                                label = { Text(label) },
                                modifier = Modifier
                                    .minimumInteractiveComponentSize()
                                    .testTag("ai_handoff_duration_$minutes")
                            )
                        }
                    }

                    SettingSwitchRow(
                        title = stringResource(R.string.ai_handoff_pause_allow_new_product_title),
                        subtitle = stringResource(R.string.ai_handoff_pause_allow_new_product_subtitle),
                        checked = state.humanHandoffAllowNewProductInquiry,
                        onCheckedChange = onToggleAllowNewProduct,
                        testTag = "ai_handoff_new_product_switch"
                    )

                    Surface(
                        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.35f),
                        shape = MaterialTheme.shapes.small,
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(horizontal = 12.dp, vertical = 10.dp),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Text(
                                text = if (state.activeHandoffPauseCount > 0) {
                                    stringResource(R.string.ai_handoff_pause_active_count, state.activeHandoffPauseCount)
                                } else {
                                    stringResource(R.string.ai_handoff_pause_none_active)
                                },
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.weight(1f)
                            )
                            if (state.activeHandoffPauseCount > 0) {
                                Spacer(modifier = Modifier.width(8.dp))
                                OutlinedButton(
                                    onClick = onClearAllPauses,
                                    modifier = Modifier
                                        .minimumInteractiveComponentSize()
                                        .testTag("ai_handoff_clear_all_button")
                                ) {
                                    Text(
                                        text = stringResource(R.string.ai_handoff_pause_clear_btn),
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun ManualReplyFreezeSettingsCard(
    state: com.example.ui.viewmodel.AISettingsUiState,
    onToggleFreezeEnabled: (Boolean) -> Unit,
    onSelectDurationMinutes: (Int) -> Unit,
    onClearAllFreezes: () -> Unit
) {
    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("ai_manual_freeze_card"),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Row(
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                Icon(
                    imageVector = Icons.Filled.Shield,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.primary
                )
                Text(
                    text = stringResource(R.string.ai_manual_freeze_title),
                    style = MaterialTheme.typography.titleMedium
                )
            }

            SettingSwitchRow(
                title = stringResource(R.string.ai_manual_freeze_switch_title),
                subtitle = stringResource(R.string.ai_manual_freeze_switch_subtitle),
                checked = state.pauseOnManualReplyEnabled,
                onCheckedChange = onToggleFreezeEnabled,
                testTag = "ai_manual_freeze_switch"
            )

            AnimatedVisibility(visible = state.pauseOnManualReplyEnabled) {
                Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                    HorizontalDivider()

                    Text(
                        text = stringResource(R.string.ai_manual_freeze_duration_title),
                        style = MaterialTheme.typography.labelLarge
                    )

                    val freezeOptions = listOf(
                        5 to "5 دقائق",
                        15 to "15 دقيقة",
                        30 to "30 دقيقة",
                        60 to "ساعة",
                        120 to "ساعتان"
                    )
                    FlowRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        freezeOptions.forEach { (minutes, label) ->
                            FilterChip(
                                selected = state.manualReplyFreezeMinutes == minutes,
                                onClick = { onSelectDurationMinutes(minutes) },
                                label = { Text(label) },
                                modifier = Modifier
                                    .minimumInteractiveComponentSize()
                                    .testTag("ai_manual_freeze_duration_$minutes")
                            )
                        }
                    }

                    Surface(
                        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.35f),
                        shape = MaterialTheme.shapes.small,
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(horizontal = 12.dp, vertical = 10.dp),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.SpaceBetween
                        ) {
                            Text(
                                text = if (state.activeManualFreezeCount > 0) {
                                    stringResource(R.string.ai_manual_freeze_active_count, state.activeManualFreezeCount)
                                } else {
                                    stringResource(R.string.ai_manual_freeze_none_active)
                                },
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.weight(1f)
                            )
                            if (state.activeManualFreezeCount > 0) {
                                Spacer(modifier = Modifier.width(8.dp))
                                OutlinedButton(
                                    onClick = onClearAllFreezes,
                                    modifier = Modifier
                                        .minimumInteractiveComponentSize()
                                        .testTag("ai_manual_freeze_clear_all_button")
                                ) {
                                    Text(
                                        text = stringResource(R.string.ai_manual_freeze_clear_btn),
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                }
                            }
                        }
                    }
                }
            }

            Surface(
                color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.4f),
                shape = MaterialTheme.shapes.small,
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag("ai_event_filter_status_banner")
            ) {
                Column(
                    modifier = Modifier.padding(12.dp),
                    verticalArrangement = Arrangement.spacedBy(4.dp)
                ) {
                    Text(
                        text = stringResource(R.string.ai_event_filter_status_title),
                        style = MaterialTheme.typography.labelLarge,
                        color = MaterialTheme.colorScheme.onTertiaryContainer
                    )
                    Text(
                        text = stringResource(R.string.ai_event_filter_status_subtitle),
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }
            }
        }
    }
}
