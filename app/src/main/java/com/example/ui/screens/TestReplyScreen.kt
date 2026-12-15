package com.example.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.Chat
import androidx.compose.material.icons.automirrored.filled.Rule
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.AutoAwesome
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Clear
import androidx.compose.material.icons.filled.ContentCopy
import androidx.compose.material.icons.filled.DoneAll
import androidx.compose.material.icons.filled.ErrorOutline
import androidx.compose.material.icons.filled.Groups
import androidx.compose.material.icons.filled.Image
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material.icons.filled.SupportAgent
import androidx.compose.material.icons.filled.WarningAmber
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledIconButton
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.PrimaryTabRow
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Tab
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.layout.heightIn
import androidx.compose.ui.platform.LocalContext
import android.widget.Toast
import coil.compose.SubcomposeAsyncImage
import com.example.R
import com.example.engine.AiPreviewStatus
import com.example.engine.KeywordRulesAiSimulationResult
import com.example.engine.ReplyQualityGrade
import com.example.engine.ReplyQualityReport
import com.example.engine.ReplySourceCategory
import com.example.engine.ResponseType
import com.example.engine.RuleMatchInspection
import com.example.ui.components.AlternativeProductsSection
import com.example.ui.components.CategoryIntroCard
import com.example.ui.components.MatchedProductCard
import com.example.ui.viewmodel.TestChatMessage
import com.example.ui.viewmodel.TestReplyUiState
import com.example.ui.viewmodel.TestReplyViewModel
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

@Composable
fun TestReplyScreen(
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    initialTab: Int = 0,
    prefillMessage: String = "",
    onNavigateToAISettings: () -> Unit = {},
    viewModel: TestReplyViewModel = hiltViewModel()
) {
    BackHandler(onBack = onBack)

    val uiState by viewModel.uiState.collectAsStateWithLifecycle()

    LaunchedEffect(initialTab, prefillMessage) {
        viewModel.applyInitialArgs(initialTab = initialTab, prefillMessage = prefillMessage)
        viewModel.refreshCapabilitiesSummary()
    }

    TestReplyContent(
        uiState = uiState,
        onBack = onBack,
        onSendMessage = viewModel::sendTestMessage,
        onToggleGroupMode = viewModel::toggleGroupMode,
        onReset = viewModel::resetConversation,
        onSelectTab = viewModel::selectTab,
        onRuleTestInputChange = viewModel::updateRuleTestInput,
        onToggleIncludeRuleContext = viewModel::toggleIncludeRuleContextInAi,
        onRunRuleAndAiSimulation = { viewModel.runRuleAndAiSimulation() },
        onNavigateToAISettings = onNavigateToAISettings,
        modifier = modifier
    )
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TestReplyContent(
    uiState: TestReplyUiState,
    onBack: () -> Unit,
    onSendMessage: (String) -> Unit,
    onToggleGroupMode: (Boolean) -> Unit,
    onReset: () -> Unit,
    modifier: Modifier = Modifier,
    onSelectTab: (Int) -> Unit = {},
    onRuleTestInputChange: (String) -> Unit = {},
    onToggleIncludeRuleContext: (Boolean) -> Unit = {},
    onRunRuleAndAiSimulation: () -> Unit = {},
    onNavigateToAISettings: () -> Unit = {}
) {
    var inputText by rememberSaveable { mutableStateOf("") }
    val listState = rememberLazyListState()

    val submitCurrentInput = {
        val textToSend = inputText.trim()
        if (textToSend.isNotEmpty() && !uiState.isEvaluating) {
            inputText = ""
            onSendMessage(textToSend)
        }
    }

    LaunchedEffect(uiState.messages.size, uiState.isEvaluating) {
        if (uiState.messages.isNotEmpty()) {
            val targetIndex = uiState.messages.size - 1 + if (uiState.isEvaluating) 1 else 0
            listState.animateScrollToItem(targetIndex.coerceAtLeast(0))
        }
    }

    val canvasTopColor = MaterialTheme.colorScheme.background
    val canvasBottomColor = MaterialTheme.colorScheme.surface
    val accentGlow = MaterialTheme.colorScheme.primary.copy(alpha = 0.08f)

    Scaffold(
        modifier = modifier.fillMaxSize(),
        contentWindowInsets = WindowInsets(0, 0, 0, 0),
        containerColor = canvasTopColor,
        topBar = {
            TopAppBar(
                colors = TopAppBarDefaults.topAppBarColors(
                    containerColor = MaterialTheme.colorScheme.surface,
                    titleContentColor = MaterialTheme.colorScheme.onSurface
                ),
                navigationIcon = {
                    IconButton(
                        onClick = onBack,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("test_reply_back_button")
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.ArrowBack,
                            contentDescription = stringResource(R.string.test_reply_back_desc)
                        )
                    }
                },
                title = {
                    Row(
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(10.dp)
                    ) {
                        Surface(
                            shape = CircleShape,
                            color = MaterialTheme.colorScheme.primary,
                            modifier = Modifier.size(38.dp)
                        ) {
                            Box(contentAlignment = Alignment.Center) {
                                Icon(
                                    imageVector = Icons.AutoMirrored.Filled.Chat,
                                    contentDescription = null,
                                    tint = MaterialTheme.colorScheme.onPrimary,
                                    modifier = Modifier.size(20.dp)
                                )
                            }
                        }
                        Column(modifier = Modifier.weight(1f, fill = false)) {
                            Text(
                                text = stringResource(R.string.test_reply_title),
                                style = MaterialTheme.typography.titleMedium,
                                fontWeight = FontWeight.Bold,
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis,
                                modifier = Modifier.testTag("test_reply_title")
                            )
                            Text(
                                text = if (uiState.isGroupMode) {
                                    "وضع المجموعة • ${uiState.activePipelineSummary}"
                                } else {
                                    uiState.activePipelineSummary
                                },
                                style = MaterialTheme.typography.labelSmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                        }
                    }
                },
                actions = {
                    IconButton(
                        onClick = { onToggleGroupMode(!uiState.isGroupMode) },
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("test_reply_group_toggle")
                    ) {
                        Icon(
                            imageVector = if (uiState.isGroupMode) Icons.Filled.Groups else Icons.Filled.Person,
                            contentDescription = if (uiState.isGroupMode) {
                                stringResource(R.string.test_reply_mode_group)
                            } else {
                                stringResource(R.string.test_reply_mode_private)
                            },
                            tint = if (uiState.isGroupMode) {
                                MaterialTheme.colorScheme.primary
                            } else {
                                MaterialTheme.colorScheme.onSurfaceVariant
                            }
                        )
                    }
                    IconButton(
                        onClick = onReset,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("test_reply_reset_button")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Refresh,
                            contentDescription = stringResource(R.string.test_reply_reset_desc),
                            tint = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
            )
        },
        bottomBar = {
            if (uiState.activeTab == 0) {
                Column(modifier = Modifier.fillMaxWidth()) {
                    QuickScenarioPromptsBar(
                        isEvaluating = uiState.isEvaluating,
                        onSelectPrompt = onSendMessage
                    )
                    ChatComposerBar(
                        inputText = inputText,
                        isEvaluating = uiState.isEvaluating,
                        onInputChange = { inputText = it },
                        onSend = submitCurrentInput
                    )
                }
            }
        }
    ) { innerPadding ->
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(innerPadding)
                .background(
                    Brush.verticalGradient(
                        colors = listOf(canvasTopColor, canvasBottomColor)
                    )
                )
                .drawBehind {
                    drawCircle(
                        color = accentGlow,
                        radius = size.minDimension * 0.45f,
                        center = Offset(size.width * 0.2f, size.height * 0.25f)
                    )
                }
        ) {
            PrimaryTabRow(
                selectedTabIndex = uiState.activeTab,
                containerColor = MaterialTheme.colorScheme.surface
            ) {
                Tab(
                    selected = uiState.activeTab == 0,
                    onClick = { onSelectTab(0) },
                    text = {
                        Text(
                            text = "المحاكي الموحد",
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                    },
                    modifier = Modifier.testTag("test_reply_tab_unified")
                )
                Tab(
                    selected = uiState.activeTab == 1,
                    onClick = { onSelectTab(1) },
                    text = {
                        Text(
                            text = "اختبار القواعد + AI",
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                    },
                    modifier = Modifier.testTag("test_reply_tab_rules_ai")
                )
            }

            Box(
                modifier = Modifier
                    .weight(1f)
                    .fillMaxWidth(),
                contentAlignment = Alignment.TopCenter
            ) {
                if (uiState.activeTab == 0) {
                    LazyColumn(
                        state = listState,
                        modifier = Modifier
                            .fillMaxSize()
                            .widthIn(max = 720.dp)
                            .testTag("test_reply_message_list"),
                        contentPadding = PaddingValues(horizontal = 14.dp, vertical = 12.dp),
                        verticalArrangement = Arrangement.spacedBy(10.dp)
                    ) {
                        item(key = "day_header") {
                            Box(
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .padding(vertical = 4.dp),
                                contentAlignment = Alignment.Center
                            ) {
                                Surface(
                                    color = MaterialTheme.colorScheme.primaryContainer,
                                    shape = RoundedCornerShape(50.dp),
                                    tonalElevation = 2.dp,
                                    modifier = Modifier.testTag("test_reply_day_chip")
                                ) {
                                    Text(
                                        text = stringResource(R.string.test_reply_today),
                                        style = MaterialTheme.typography.labelLarge,
                                        color = MaterialTheme.colorScheme.onPrimaryContainer,
                                        fontWeight = FontWeight.Medium,
                                        modifier = Modifier.padding(horizontal = 18.dp, vertical = 6.dp)
                                    )
                                }
                            }
                        }

                        items(uiState.messages, key = { it.id }) { msg ->
                            ChatMessageBubble(
                                message = msg,
                                onQuickSend = onSendMessage
                            )
                        }

                        item(key = "evaluating_indicator") {
                            androidx.compose.animation.AnimatedVisibility(visible = uiState.isEvaluating) {
                                EvaluatingReplyBubble()
                            }
                        }
                    }
                } else {
                    RuleAndAiSimulatorPane(
                        uiState = uiState,
                        onInputChange = onRuleTestInputChange,
                        onToggleIncludeRuleContext = onToggleIncludeRuleContext,
                        onRunSimulation = onRunRuleAndAiSimulation,
                        onNavigateToAISettings = onNavigateToAISettings
                    )
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun RuleAndAiSimulatorPane(
    uiState: TestReplyUiState,
    onInputChange: (String) -> Unit,
    onToggleIncludeRuleContext: (Boolean) -> Unit,
    onRunSimulation: () -> Unit,
    onNavigateToAISettings: () -> Unit
) {
    val clipboard = LocalClipboardManager.current

    LazyColumn(
        modifier = Modifier
            .fillMaxSize()
            .widthIn(max = 720.dp)
            .navigationBarsPadding()
            .imePadding()
            .testTag("rule_ai_simulator_list"),
        contentPadding = PaddingValues(horizontal = 16.dp, vertical = 14.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        item {
            Card(
                modifier = Modifier.fillMaxWidth(),
                shape = MaterialTheme.shapes.large,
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
                            imageVector = Icons.AutoMirrored.Filled.Rule,
                            contentDescription = null,
                            tint = MaterialTheme.colorScheme.primary
                        )
                        Column(modifier = Modifier.weight(1f)) {
                            Text(
                                text = "محاكاة رسالة لاختبار القواعد والذكاء الاصطناعي",
                                style = MaterialTheme.typography.titleMedium,
                                fontWeight = FontWeight.Bold
                            )
                            Text(
                                text = "اكتب رسالة واردة متوقعة لمشاهدة القاعدة المطابقة وما سيكون عليه رد الذكاء الاصطناعي في نفس الوقت.",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                        }
                    }

                    OutlinedTextField(
                        value = uiState.ruleTestInput,
                        onValueChange = onInputChange,
                        label = { Text("الرسالة المحاكاة (مثال: كم سعر المنتج؟)") },
                        placeholder = { Text("اكتب رسالة العميل هنا...") },
                        minLines = 2,
                        maxLines = 5,
                        trailingIcon = {
                            if (uiState.ruleTestInput.isNotEmpty()) {
                                IconButton(
                                    onClick = { onInputChange("") },
                                    modifier = Modifier.minimumInteractiveComponentSize()
                                ) {
                                    Icon(
                                        imageVector = Icons.Filled.Clear,
                                        contentDescription = "مسح النص"
                                    )
                                }
                            }
                        },
                        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
                        keyboardActions = KeyboardActions(onSend = { onRunSimulation() }),
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("rule_ai_simulator_input")
                    )

                    if (uiState.quickRuleSamples.isNotEmpty()) {
                        Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                            Text(
                                text = "كلمات سريعة من قواعدك المفعّلة:",
                                style = MaterialTheme.typography.labelMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(8.dp),
                                verticalArrangement = Arrangement.spacedBy(6.dp)
                            ) {
                                uiState.quickRuleSamples.forEach { sample ->
                                    AssistChip(
                                        onClick = { onInputChange(sample) },
                                        label = {
                                            Text(
                                                text = sample,
                                                maxLines = 1,
                                                overflow = TextOverflow.Ellipsis
                                            )
                                        },
                                        modifier = Modifier.minimumInteractiveComponentSize()
                                    )
                                }
                            }
                        }
                    }

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.SpaceBetween
                    ) {
                        Column(modifier = Modifier.weight(1f)) {
                            Text(
                                text = "تضمين القاعدة المطابقة كسياق للـ AI",
                                style = MaterialTheme.typography.bodyMedium,
                                fontWeight = FontWeight.Medium
                            )
                            Text(
                                text = "يمرر نص القاعدة المطابقة للموديل لصياغة رد ذكي مخصص أو إثرائه.",
                                style = MaterialTheme.typography.labelSmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                        }
                        Spacer(modifier = Modifier.width(8.dp))
                        Switch(
                            checked = uiState.includeRuleContextInAi,
                            onCheckedChange = onToggleIncludeRuleContext,
                            modifier = Modifier.testTag("rule_ai_context_switch")
                        )
                    }

                    Button(
                        onClick = onRunSimulation,
                        enabled = uiState.ruleTestInput.isNotBlank() && !uiState.isSimulatingRulesAndAi,
                        modifier = Modifier
                            .fillMaxWidth()
                            .minimumInteractiveComponentSize()
                            .testTag("rule_ai_simulator_run_btn")
                    ) {
                        if (uiState.isSimulatingRulesAndAi) {
                            CircularProgressIndicator(
                                modifier = Modifier.size(18.dp),
                                strokeWidth = 2.dp,
                                color = MaterialTheme.colorScheme.onPrimary
                            )
                            Spacer(modifier = Modifier.width(8.dp))
                            Text("جاري فحص القواعد وتوليد رد AI...")
                        } else {
                            Icon(
                                imageVector = Icons.Filled.PlayArrow,
                                contentDescription = null,
                                modifier = Modifier.size(20.dp)
                            )
                            Spacer(modifier = Modifier.width(8.dp))
                            Text("اختبار القواعد ورد الذكاء الاصطناعي")
                        }
                    }
                }
            }
        }

        val sim = uiState.ruleAiResult
        if (sim != null) {
            item(key = "rule_match_card") {
                KeywordMatchInspectionCard(
                    result = sim,
                    onCopyText = { text -> clipboard.setText(AnnotatedString(text)) }
                )
            }
            item(key = "ai_preview_card") {
                AiGeneratedReplyPreviewCard(
                    result = sim,
                    onCopyText = { text -> clipboard.setText(AnnotatedString(text)) },
                    onNavigateToAISettings = onNavigateToAISettings
                )
            }
        } else if (!uiState.isSimulatingRulesAndAi) {
            item(key = "empty_hint") {
                Card(
                    modifier = Modifier.fillMaxWidth(),
                    colors = CardDefaults.cardColors(
                        containerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.45f)
                    )
                ) {
                    Column(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(20.dp),
                        horizontalAlignment = Alignment.CenterHorizontally,
                        verticalArrangement = Arrangement.spacedBy(8.dp)
                    ) {
                        Icon(
                            imageVector = Icons.Filled.AutoAwesome,
                            contentDescription = null,
                            tint = MaterialTheme.colorScheme.primary,
                            modifier = Modifier.size(32.dp)
                        )
                        Text(
                            text = "جاهز للمحاكاة",
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.SemiBold
                        )
                        Text(
                            text = "أدخل رسالة تجريبية واضغط على زر الاختبار لمقارنة نتيجة قواعد الكلمات المفتاحية جنباً إلى جنب مع الرد المولّد بالذكاء الاصطناعي (${uiState.aiProviderLabel}).",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun KeywordMatchInspectionCard(
    result: KeywordRulesAiSimulationResult,
    onCopyText: (String) -> Unit
) {
    val winner = result.winningRule
    val matched = winner != null

    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("rule_ai_match_card"),
        shape = MaterialTheme.shapes.large,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                    modifier = Modifier.weight(1f)
                ) {
                    Icon(
                        imageVector = if (matched) Icons.Filled.CheckCircle else Icons.Filled.WarningAmber,
                        contentDescription = null,
                        tint = if (matched) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.tertiary
                    )
                    Text(
                        text = "نتيجة مطابقة قواعد الكلمات المفتاحية",
                        style = MaterialTheme.typography.titleMedium,
                        fontWeight = FontWeight.Bold
                    )
                }
                Surface(
                    color = if (matched) {
                        MaterialTheme.colorScheme.primaryContainer
                    } else {
                        MaterialTheme.colorScheme.surfaceVariant
                    },
                    shape = RoundedCornerShape(50.dp)
                ) {
                    Text(
                        text = if (matched) "مطابق" else "لا يوجد تطابق",
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.SemiBold,
                        color = if (matched) {
                            MaterialTheme.colorScheme.onPrimaryContainer
                        } else {
                            MaterialTheme.colorScheme.onSurfaceVariant
                        },
                        modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
                    )
                }
            }

            if (winner != null) {
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(6.dp),
                    verticalArrangement = Arrangement.spacedBy(6.dp)
                ) {
                    TraceMiniChip(text = "الكلمة: ${if (winner.isWildcard) "افتراضي (*)" else winner.rule.keyword}")
                    TraceMiniChip(text = "النوع: ${winner.rule.matchType.labelAr}")
                    TraceMiniChip(text = "الأولوية: ${winner.rule.priority}")
                    if (!winner.templateTitle.isNullOrBlank()) {
                        TraceMiniChip(text = "قالب: ${winner.templateTitle}")
                    }
                    if (winner.isNonConclusiveAiAssisted) {
                        TraceMiniChip(text = "قاعدة توجيه للـ AI")
                    }
                }

                Surface(
                    color = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.35f),
                    shape = RoundedCornerShape(12.dp),
                    modifier = Modifier.fillMaxWidth()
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
                                text = "رد القاعدة الفائزة:",
                                style = MaterialTheme.typography.labelMedium,
                                fontWeight = FontWeight.SemiBold,
                                color = MaterialTheme.colorScheme.primary
                            )
                            if (winner.resolvedReplyText.isNotBlank()) {
                                IconButton(
                                    onClick = { onCopyText(winner.resolvedReplyText) },
                                    modifier = Modifier.size(32.dp)
                                ) {
                                    Icon(
                                        imageVector = Icons.Filled.ContentCopy,
                                        contentDescription = "نسخ رد القاعدة",
                                        modifier = Modifier.size(16.dp)
                                    )
                                }
                            }
                        }
                        val hasImage = !winner.imageUri.isNullOrBlank()
                        val displayRuleText = when {
                            winner.resolvedReplyText.isNotBlank() -> winner.resolvedReplyText
                            hasImage -> "(قاعدة رد بصورة بدون نص إضافي)"
                            else -> "(قاعدة بدون نص — قد تحتوي على توجيه للذكاء الاصطناعي)"
                        }
                        Text(
                            text = displayRuleText,
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurface
                        )
                        if (hasImage) {
                            RuleAttachedImageCard(
                                imageUri = winner.imageUri!!,
                                modifier = Modifier.padding(top = 4.dp)
                            )
                        }
                    }
                }

                val secondaryMatches = result.allMatchedEnabledRules.filter { !it.isWinner }
                if (secondaryMatches.isNotEmpty()) {
                    HorizontalDivider(modifier = Modifier.padding(vertical = 2.dp))
                    Text(
                        text = "قواعد أخرى مطابقة (${secondaryMatches.size}) لم تُختَر لوجود أولوية أعلى:",
                        style = MaterialTheme.typography.labelMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                    secondaryMatches.forEach { sec ->
                        Surface(
                            color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.45f),
                            shape = RoundedCornerShape(8.dp),
                            modifier = Modifier.fillMaxWidth()
                        ) {
                            Text(
                                text = "• ${sec.rule.keyword} (${sec.rule.matchType.labelAr} • أولوية ${sec.rule.priority}): ${sec.resolvedReplyText.take(80)}",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp)
                            )
                        }
                    }
                }
            } else {
                Text(
                    text = "لم تطابق هذه الرسالة أي قاعدة كلمات مفتاحية مفعّلة. في التشغيل الفعلي سيتم تمريرها مباشرة إلى محرك الذكاء الاصطناعي (إن كان مفعّلاً).",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant
                )
            }

            if (result.disabledMatchingRules.isNotEmpty()) {
                Surface(
                    color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.45f),
                    shape = RoundedCornerShape(8.dp),
                    modifier = Modifier.fillMaxWidth()
                ) {
                    Text(
                        text = "ملاحظة: توجد ${result.disabledMatchingRules.size} قاعدة معطّلة كانت ستطابق هذه الرسالة (${result.disabledMatchingRules.joinToString("، ") { it.keyword }}).",
                        style = MaterialTheme.typography.labelSmall,
                        color = MaterialTheme.colorScheme.onTertiaryContainer,
                        modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp)
                    )
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun AiGeneratedReplyPreviewCard(
    result: KeywordRulesAiSimulationResult,
    onCopyText: (String) -> Unit,
    onNavigateToAISettings: () -> Unit
) {
    val ai = result.aiPreview
    val isSuccess = ai.status == AiPreviewStatus.SUCCESS

    Card(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("rule_ai_preview_card"),
        shape = MaterialTheme.shapes.large,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier.padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                    modifier = Modifier.weight(1f)
                ) {
                    Icon(
                        imageVector = if (ai.status == AiPreviewStatus.ERROR) Icons.Filled.ErrorOutline else Icons.Filled.AutoAwesome,
                        contentDescription = null,
                        tint = if (ai.status == AiPreviewStatus.ERROR) {
                            MaterialTheme.colorScheme.error
                        } else {
                            MaterialTheme.colorScheme.secondary
                        }
                    )
                    Text(
                        text = "الرد المولّد بالذكاء الاصطناعي",
                        style = MaterialTheme.typography.titleMedium,
                        fontWeight = FontWeight.Bold
                    )
                }
                if (ai.latencyMs > 0L) {
                    Surface(
                        color = MaterialTheme.colorScheme.secondaryContainer,
                        shape = RoundedCornerShape(50.dp)
                    ) {
                        Text(
                            text = "${ai.latencyMs} ms",
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSecondaryContainer,
                            modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
                        )
                    }
                }
            }

            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(6.dp),
                verticalArrangement = Arrangement.spacedBy(6.dp)
            ) {
                if (ai.engineLabel.isNotBlank()) {
                    TraceMiniChip(text = "المحرك: ${ai.engineLabel}")
                }
                if (!ai.aiMasterEnabled) {
                    TraceMiniChip(text = "المفتاح الرئيسي للـ AI متوقف (وضع المعاينة)")
                }
                if (ai.switchedToFallback) {
                    TraceMiniChip(text = "تحويل للمحرك الاحتياطي")
                }
                if (ai.calledSmartAdvisor) {
                    TraceMiniChip(text = "Smart Advisor")
                }
                if (ai.calledWebhook) {
                    TraceMiniChip(text = "Webhook")
                }
                if (ai.detectedIntent.isNotBlank()) {
                    TraceMiniChip(text = "النية: ${ai.detectedIntent}")
                }
            }

            when (ai.status) {
                AiPreviewStatus.SUCCESS -> {
                    Surface(
                        color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.42f),
                        shape = RoundedCornerShape(12.dp),
                        modifier = Modifier.fillMaxWidth()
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
                                    text = "نص الرد المتوقع من AI:",
                                    style = MaterialTheme.typography.labelMedium,
                                    fontWeight = FontWeight.SemiBold,
                                    color = MaterialTheme.colorScheme.secondary
                                )
                                IconButton(
                                    onClick = { onCopyText(ai.replyText) },
                                    modifier = Modifier.size(32.dp)
                                ) {
                                    Icon(
                                        imageVector = Icons.Filled.ContentCopy,
                                        contentDescription = "نسخ رد الذكاء الاصطناعي",
                                        modifier = Modifier.size(16.dp)
                                    )
                                }
                            }
                            Text(
                                text = ai.replyText,
                                style = MaterialTheme.typography.bodyLarge,
                                color = MaterialTheme.colorScheme.onSurface
                            )
                        }
                    }
                    if (ai.usedRuleContextHint.isNotBlank()) {
                        Text(
                            text = "تم تمرير سياق القاعدة المطابقة إلى الذكاء الاصطناعي أثناء التوليد.",
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                    ai.qualityReport?.let { report ->
                        QualityReportSummaryBlock(
                            report = report,
                            modifier = Modifier.testTag("rule_ai_quality_badge")
                        )
                    }
                }

                AiPreviewStatus.SUPPRESSED_UNKNOWN_INTENT -> {
                    Surface(
                        color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.45f),
                        shape = RoundedCornerShape(12.dp),
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Text(
                            text = "صنّف الذكاء الاصطناعي هذه الرسالة كنية غير مفهومة، لذا سيتم كتم الرد تلقائياً وفق إعداداتك.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onTertiaryContainer,
                            modifier = Modifier.padding(12.dp)
                        )
                    }
                }

                AiPreviewStatus.NOT_CONFIGURED -> {
                    Surface(
                        color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f),
                        shape = RoundedCornerShape(12.dp),
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Column(
                            modifier = Modifier.padding(12.dp),
                            verticalArrangement = Arrangement.spacedBy(10.dp)
                        ) {
                            Text(
                                text = "لم يتم إعداد مفتاح API أو عنوان خادم الذكاء الاصطناعي بعد. أضف مفتاح مزود الخدمة (مثل Gemini أو OpenAI أو Ollama) لمعاينة الرد المولّد فعلياً.",
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant
                            )
                            FilledTonalButton(
                                onClick = onNavigateToAISettings,
                                modifier = Modifier
                                    .minimumInteractiveComponentSize()
                                    .testTag("rule_ai_open_settings_btn")
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Settings,
                                    contentDescription = null,
                                    modifier = Modifier.size(18.dp)
                                )
                                Spacer(modifier = Modifier.width(6.dp))
                                Text("إعداد الذكاء الاصطناعي")
                            }
                        }
                    }
                }

                AiPreviewStatus.ERROR -> {
                    Surface(
                        color = MaterialTheme.colorScheme.errorContainer.copy(alpha = 0.45f),
                        shape = RoundedCornerShape(12.dp),
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Column(
                            modifier = Modifier.padding(12.dp),
                            verticalArrangement = Arrangement.spacedBy(8.dp)
                        ) {
                            Text(
                                text = ai.redactedError ?: "تعذر الاتصال بمحرك الذكاء الاصطناعي.",
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onErrorContainer
                            )
                            TextButton(
                                onClick = onNavigateToAISettings,
                                modifier = Modifier.minimumInteractiveComponentSize()
                            ) {
                                Text("مراجعة إعدادات الذكاء الاصطناعي")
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
private fun ChatMessageBubble(
    message: TestChatMessage,
    onQuickSend: (String) -> Unit = {}
) {
    val clipboard = LocalClipboardManager.current
    val context = LocalContext.current
    val copyWithToast: (String) -> Unit = { value ->
        clipboard.setText(AnnotatedString(value))
        Toast.makeText(context, "تم نسخ الرابط", Toast.LENGTH_SHORT).show()
    }
    val alignment = if (message.isFromUser) Alignment.CenterEnd else Alignment.CenterStart
    val bubbleShape = if (message.isFromUser) {
        RoundedCornerShape(topStart = 18.dp, topEnd = 4.dp, bottomStart = 18.dp, bottomEnd = 18.dp)
    } else {
        RoundedCornerShape(topStart = 4.dp, topEnd = 18.dp, bottomStart = 18.dp, bottomEnd = 18.dp)
    }
    val bubbleColor = if (message.isFromUser) {
        MaterialTheme.colorScheme.primaryContainer
    } else {
        MaterialTheme.colorScheme.surfaceVariant
    }
    val textColor = if (message.isFromUser) {
        MaterialTheme.colorScheme.onPrimaryContainer
    } else {
        MaterialTheme.colorScheme.onSurface
    }
    val timeText = remember(message.timestampMs) {
        formatArabicTime(message.timestampMs)
    }
    var showTraceDetails by remember(message.id) { mutableStateOf(false) }
    val hasCollaborationTrace = !message.isFromUser && !message.isWelcome && (
        message.usedNewApi ||
            message.switchedToQwen ||
            message.calledSmartAdvisor ||
            message.calledWebhook ||
            message.verifiedStoreDataUsed ||
            message.memoryLoaded ||
            message.memoryUpdated ||
            message.needsHuman ||
            message.matchedRuleKeyword.isNotBlank() ||
            message.stageLatenciesMs.isNotEmpty() ||
            !message.redactedError.isNullOrBlank() ||
            message.qualityReport != null
        )

    Box(
        modifier = Modifier
            .fillMaxWidth()
            .testTag(if (message.isFromUser) "chat_bubble_user" else "chat_bubble_bot"),
        contentAlignment = alignment
    ) {
        Surface(
            color = bubbleColor,
            shape = bubbleShape,
            tonalElevation = if (message.isFromUser) 2.dp else 1.dp,
            border = if (message.isFromUser) null else BorderStroke(
                width = 0.75.dp,
                color = MaterialTheme.colorScheme.outline.copy(alpha = 0.28f)
            ),
            modifier = Modifier.widthIn(min = 120.dp, max = 340.dp)
        ) {
            Column(
                modifier = Modifier.padding(horizontal = 14.dp, vertical = 10.dp),
                verticalArrangement = Arrangement.spacedBy(5.dp)
            ) {
                if (!message.isFromUser && !message.isWelcome && !message.sourceLabel.isNullOrBlank()) {
                    SourceBadgePill(
                        label = message.sourceLabel,
                        category = message.sourceCategory ?: ReplySourceCategory.NO_MATCH
                    )
                }

                val hasAttachedRuleImage = !message.isFromUser && !message.isWelcome &&
                    !message.imageUri.isNullOrBlank() &&
                    message.productMessage == null &&
                    message.categoryCard == null

                if (message.text.isNotBlank() && !(hasAttachedRuleImage && message.text.trim() == "رد بصورة")) {
                    Text(
                        text = message.text,
                        style = MaterialTheme.typography.bodyLarge,
                        color = textColor
                    )
                }

                if (!message.isFromUser && !message.isWelcome) {
                    val onCartAddAction: (com.example.engine.ProductMessage) -> Unit = { prod ->
                        onQuickSend("أضف ${prod.productName} إلى السلة")
                    }
                    if (message.productMessage != null && message.products.size <= 1) {
                        MatchedProductCard(
                            product = message.productMessage,
                            onCopyUrl = copyWithToast,
                            cardTemplate = message.cardTemplate,
                            onAddToCart = onCartAddAction
                        )
                    } else if (!message.imageUri.isNullOrBlank() &&
                        message.categoryCard == null &&
                        message.products.isEmpty()
                    ) {
                        RuleAttachedImageCard(imageUri = message.imageUri)
                    }

                    if (message.categoryCard != null && (message.cardTemplate.showCategoryCard || message.productNotFound)) {
                        CategoryIntroCard(
                            card = message.categoryCard,
                            productNotFound = message.productNotFound,
                            requestedProductName = message.requestedProductName,
                            onCopyUrl = copyWithToast,
                            cardTemplate = message.cardTemplate
                        )
                    }

                    if (message.products.size > 1 || (message.products.isNotEmpty() && message.productMessage == null)) {
                        AlternativeProductsSection(
                            products = message.products,
                            categoryName = message.categoryName,
                            productNotFound = message.productNotFound,
                            onCopyUrl = copyWithToast,
                            onQuickFollowUp = onQuickSend,
                            cardTemplate = message.cardTemplate,
                            onAddToCart = onCartAddAction
                        )
                    }
                }

                if (hasCollaborationTrace || message.responseType != ResponseType.TEXT_MESSAGE || message.productNotFound) {
                    FlowRow(
                        horizontalArrangement = Arrangement.spacedBy(6.dp),
                        verticalArrangement = Arrangement.spacedBy(4.dp)
                    ) {
                        if (message.productNotFound) TraceMiniChip("المنتج غير متوفر")
                        when (message.responseType) {
                            ResponseType.PRODUCT_IMAGE -> TraceMiniChip("رسالة صورة + وصف", icon = Icons.Filled.Image)
                            ResponseType.CATEGORY_LINK -> TraceMiniChip(
                                text = if (message.categoryCard?.canSendAsImage() == true) "بطاقة تصنيف بالصورة" else "بطاقة تصنيف",
                                icon = if (message.categoryCard?.canSendAsImage() == true) Icons.Filled.Image else null
                            )
                            ResponseType.PRODUCT_LIST -> TraceMiniChip(if (message.productNotFound) "بدائل مقترحة" else "قائمة منتجات")
                            ResponseType.PRODUCT_COMPARISON -> TraceMiniChip("مقارنة منتجات")
                            ResponseType.TEXT_MESSAGE -> Unit
                        }
                        if (message.usedNewApi) TraceMiniChip("New API")
                        if (message.switchedToQwen) TraceMiniChip("Fallback: Qwen")
                        if (message.calledSmartAdvisor) TraceMiniChip("أداة: Smart Advisor")
                        if (message.calledWebhook) TraceMiniChip("أداة: Webhook")
                        if (message.toolRoundsUsed > 0) TraceMiniChip("جولات: ${message.toolRoundsUsed}")
                        if (message.verifiedStoreDataUsed) TraceMiniChip("بيانات متجر مؤكدة")
                        if (message.memoryLoaded) TraceMiniChip("ذاكرة محملة")
                        if (message.memoryUpdated) TraceMiniChip("ذاكرة محدثة")
                        if (message.needsHuman) {
                            TraceMiniChip("تحويل لبشري", icon = Icons.Filled.SupportAgent)
                        }
                        message.qualityReport?.let { report ->
                            QualityScorePill(
                                report = report,
                                modifier = Modifier.testTag("chat_quality_pill")
                            )
                        }
                    }

                    TextButton(
                        onClick = { showTraceDetails = !showTraceDetails },
                        contentPadding = PaddingValues(horizontal = 4.dp, vertical = 0.dp),
                        modifier = Modifier.testTag("test_reply_trace_toggle")
                    ) {
                        Text(
                            text = if (showTraceDetails) "إخفاء تفاصيل التتبع" else "عرض تفاصيل التتبع",
                            style = MaterialTheme.typography.labelSmall
                        )
                    }

                    AnimatedVisibility(visible = showTraceDetails) {
                        Surface(
                            color = MaterialTheme.colorScheme.surface.copy(alpha = 0.65f),
                            shape = RoundedCornerShape(10.dp),
                            modifier = Modifier.fillMaxWidth()
                        ) {
                            Column(
                                modifier = Modifier.padding(8.dp),
                                verticalArrangement = Arrangement.spacedBy(3.dp)
                            ) {
                                if (message.conversationKeyUsed.isNotBlank()) {
                                    Text(
                                        text = "مفتاح المحادثة: ${message.conversationKeyUsed}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.matchedRuleKeyword.isNotBlank()) {
                                    Text(
                                        text = "القاعدة المطابقة: ${message.matchedRuleKeyword}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.detectedIntent.isNotBlank()) {
                                    Text(
                                        text = "النية المكتشفة: ${message.detectedIntent}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.activeEngineLabel.isNotBlank()) {
                                    Text(
                                        text = "المحرك الفعلي: ${message.activeEngineLabel}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.invokedTools.isNotEmpty()) {
                                    Text(
                                        text = "الأدوات المستدعاة: ${message.invokedTools.joinToString(" + ")}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.saToolReason.isNotBlank()) {
                                    Text(
                                        text = "سبب Smart Advisor: ${message.saToolReason}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.verifiedDataSnippet.isNotBlank()) {
                                    Text(
                                        text = "بيانات المتجر: ${message.verifiedDataSnippet.take(180)}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.calledWebhook) {
                                    val statusText = message.webhookStatusCode?.let { "HTTP $it" } ?: "غير متصل"
                                    val reasonPart = message.webhookToolReason.ifBlank { "استعلام خارجي" }
                                    Text(
                                        text = "أداة Webhook ($statusText | مصدر خارجي): $reasonPart",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.webhookDataSnippet.isNotBlank()) {
                                    Text(
                                        text = "نتيجة Webhook: ${message.webhookDataSnippet.take(180)}",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (message.stageLatenciesMs.isNotEmpty()) {
                                    val timingStr = message.stageLatenciesMs.entries
                                        .joinToString(" | ") { "${it.key}:${it.value}ms" }
                                    Text(
                                        text = "الزمن حسب المرحلة: $timingStr",
                                        style = MaterialTheme.typography.labelSmall
                                    )
                                }
                                if (!message.redactedError.isNullOrBlank()) {
                                    Text(
                                        text = "ملاحظة/خطأ منقّح: ${message.redactedError}",
                                        style = MaterialTheme.typography.labelSmall,
                                        color = MaterialTheme.colorScheme.error
                                    )
                                }
                                message.qualityReport?.let { report ->
                                    if (report.autoRepairsApplied.isNotEmpty()) {
                                        Text(
                                            text = "تحسينات تلقائية: ${report.autoRepairsApplied.joinToString(" • ")}",
                                            style = MaterialTheme.typography.labelSmall,
                                            color = MaterialTheme.colorScheme.primary
                                        )
                                    }
                                    if (report.warnings.isNotEmpty()) {
                                        Text(
                                            text = "ملاحظات الجودة: ${report.warnings.joinToString(" • ")}",
                                            style = MaterialTheme.typography.labelSmall,
                                            color = MaterialTheme.colorScheme.error
                                        )
                                    }
                                    if (report.passedChecks.isNotEmpty()) {
                                        Text(
                                            text = "فحوصات ناجحة: ${report.passedChecks.joinToString(" • ")}",
                                            style = MaterialTheme.typography.labelSmall,
                                            color = MaterialTheme.colorScheme.onSurfaceVariant
                                        )
                                    }
                                }
                            }
                        }
                    }
                }

                if (!message.isFromUser && !message.isWelcome && message.evaluatedPath.isNotEmpty()) {
                    Text(
                        text = "المسار: ${message.evaluatedPath.joinToString(" ← ")} • ${message.latencyMs} مللي ثانية",
                        style = MaterialTheme.typography.labelSmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }

                Row(
                    modifier = Modifier.align(Alignment.End),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(4.dp)
                ) {
                    Text(
                        text = timeText,
                        style = MaterialTheme.typography.labelSmall,
                        color = if (message.isFromUser) {
                            MaterialTheme.colorScheme.onPrimaryContainer.copy(alpha = 0.78f)
                        } else {
                            MaterialTheme.colorScheme.onSurfaceVariant
                        }
                    )
                    if (message.isFromUser) {
                        Icon(
                            imageVector = Icons.Filled.DoneAll,
                            contentDescription = "تم الإرسال للاختبار",
                            tint = MaterialTheme.colorScheme.primary,
                            modifier = Modifier.size(15.dp)
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun RuleAttachedImageCard(
    imageUri: String,
    modifier: Modifier = Modifier
) {
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.85f),
        shape = RoundedCornerShape(12.dp),
        border = BorderStroke(0.75.dp, MaterialTheme.colorScheme.outline.copy(alpha = 0.25f)),
        modifier = modifier
            .fillMaxWidth()
            .testTag("chat_rule_attached_image")
    ) {
        SubcomposeAsyncImage(
            model = imageUri,
            contentDescription = "صورة الرد المرفقة",
            contentScale = ContentScale.Crop,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = 120.dp, max = 220.dp)
                .clip(RoundedCornerShape(12.dp)),
            loading = {
                Box(
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(140.dp),
                    contentAlignment = Alignment.Center
                ) {
                    CircularProgressIndicator(modifier = Modifier.size(24.dp), strokeWidth = 2.dp)
                }
            },
            error = {
                Column(
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(14.dp),
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(6.dp)
                ) {
                    Icon(
                        imageVector = Icons.Filled.ErrorOutline,
                        contentDescription = "تعذر تحميل الصورة",
                        tint = MaterialTheme.colorScheme.error,
                        modifier = Modifier.size(26.dp)
                    )
                    Text(
                        text = if (imageUri.startsWith("content://media/picker")) {
                            "تعذر عرض الصورة لأن إذن المعرض المؤقت انتهى — أعد اختيار الصورة في القاعدة لتثبيتها"
                        } else {
                            "تعذر تحميل الصورة المرفقة — تأكد من صلاحية الصورة في القاعدة"
                        },
                        style = MaterialTheme.typography.labelMedium,
                        color = MaterialTheme.colorScheme.error
                    )
                }
            }
        )
    }
}

@Composable
private fun TraceMiniChip(
    text: String,
    icon: androidx.compose.ui.graphics.vector.ImageVector? = null
) {
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.75f),
        shape = RoundedCornerShape(50.dp),
        border = BorderStroke(0.5.dp, MaterialTheme.colorScheme.outline.copy(alpha = 0.35f))
    ) {
        Row(
            modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(3.dp)
        ) {
            if (icon != null) {
                Icon(
                    imageVector = icon,
                    contentDescription = null,
                    modifier = Modifier.size(12.dp),
                    tint = MaterialTheme.colorScheme.primary
                )
            }
            Text(
                text = text,
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant
            )
        }
    }
}

@Composable
private fun SourceBadgePill(
    label: String,
    category: ReplySourceCategory
) {
    val (bgColor, fgColor) = when (category) {
        ReplySourceCategory.LOCAL_RULE,
        ReplySourceCategory.WILDCARD_RULE,
        ReplySourceCategory.MENU_REPLY ->
            MaterialTheme.colorScheme.primary.copy(alpha = 0.16f) to MaterialTheme.colorScheme.primary
        ReplySourceCategory.AI_ENGINE,
        ReplySourceCategory.WEBHOOK,
        ReplySourceCategory.SMART_ADVISOR ->
            MaterialTheme.colorScheme.secondary.copy(alpha = 0.18f) to MaterialTheme.colorScheme.secondary
        ReplySourceCategory.DRIVING_MODE,
        ReplySourceCategory.POLICY_BLOCKED ->
            MaterialTheme.colorScheme.tertiary.copy(alpha = 0.18f) to MaterialTheme.colorScheme.tertiary
        ReplySourceCategory.NO_MATCH,
        ReplySourceCategory.ERROR ->
            MaterialTheme.colorScheme.error.copy(alpha = 0.16f) to MaterialTheme.colorScheme.error
    }

    Surface(
        color = bgColor,
        shape = RoundedCornerShape(50.dp)
    ) {
        Text(
            text = label,
            style = MaterialTheme.typography.labelSmall,
            fontWeight = FontWeight.SemiBold,
            color = fgColor,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.padding(horizontal = 10.dp, vertical = 3.dp)
        )
    }
}

@Composable
private fun EvaluatingReplyBubble() {
    Box(
        modifier = Modifier
            .fillMaxWidth()
            .testTag("evaluating_reply_bubble"),
        contentAlignment = Alignment.CenterStart
    ) {
        Surface(
            color = MaterialTheme.colorScheme.surfaceVariant,
            shape = RoundedCornerShape(topStart = 4.dp, topEnd = 18.dp, bottomStart = 18.dp, bottomEnd = 18.dp),
            border = BorderStroke(0.75.dp, MaterialTheme.colorScheme.outline.copy(alpha = 0.25f))
        ) {
            Row(
                modifier = Modifier.padding(horizontal = 14.dp, vertical = 10.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(10.dp)
            ) {
                CircularProgressIndicator(
                    modifier = Modifier.size(16.dp),
                    strokeWidth = 2.dp
                )
                Text(
                    text = "جاري فحص القواعد والرد الموحد...",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant
                )
            }
        }
    }
}

@Composable
private fun QuickScenarioPromptsBar(
    isEvaluating: Boolean,
    onSelectPrompt: (String) -> Unit
) {
    val samples = remember {
        listOf(
            "اشتي عطر فهرنهايت",
            "اشتي عطر غير متوفر",
            "أريد مخدة",
            "أريد واقي شمس"
        )
    }
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.94f),
        tonalElevation = 1.dp
    ) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .horizontalScroll(rememberScrollState())
                .padding(horizontal = 12.dp, vertical = 6.dp),
            horizontalArrangement = Arrangement.spacedBy(8.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            samples.forEachIndexed { idx, prompt ->
                AssistChip(
                    onClick = { if (!isEvaluating) onSelectPrompt(prompt) },
                    enabled = !isEvaluating,
                    label = { Text(prompt, style = MaterialTheme.typography.labelMedium) },
                    modifier = Modifier.testTag("test_reply_quick_prompt_$idx")
                )
            }
        }
    }
}

@Composable
private fun ChatComposerBar(
    inputText: String,
    isEvaluating: Boolean,
    onInputChange: (String) -> Unit,
    onSend: () -> Unit
) {
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.96f),
        tonalElevation = 3.dp
    ) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .navigationBarsPadding()
                .imePadding()
                .padding(horizontal = 12.dp, vertical = 10.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            OutlinedTextField(
                value = inputText,
                onValueChange = onInputChange,
                placeholder = {
                    Text(
                        text = stringResource(R.string.test_reply_input_hint),
                        style = MaterialTheme.typography.bodyLarge
                    )
                },
                shape = RoundedCornerShape(28.dp),
                singleLine = false,
                maxLines = 4,
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
                keyboardActions = KeyboardActions(onSend = { onSend() }),
                colors = OutlinedTextFieldDefaults.colors(
                    focusedContainerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.72f),
                    unfocusedContainerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.55f),
                    focusedBorderColor = MaterialTheme.colorScheme.primary,
                    unfocusedBorderColor = Color.Transparent
                ),
                modifier = Modifier
                    .weight(1f)
                    .testTag("test_reply_input")
            )

            FilledIconButton(
                onClick = onSend,
                enabled = inputText.isNotBlank() && !isEvaluating,
                shape = CircleShape,
                colors = IconButtonDefaults.filledIconButtonColors(
                    containerColor = MaterialTheme.colorScheme.primary,
                    contentColor = MaterialTheme.colorScheme.onPrimary,
                    disabledContainerColor = MaterialTheme.colorScheme.surfaceVariant,
                    disabledContentColor = MaterialTheme.colorScheme.onSurfaceVariant
                ),
                modifier = Modifier
                    .size(50.dp)
                    .minimumInteractiveComponentSize()
                    .testTag("test_reply_send_button")
            ) {
                Icon(
                    imageVector = Icons.AutoMirrored.Filled.Send,
                    contentDescription = stringResource(R.string.test_reply_send_desc)
                )
            }
        }
    }
}

@Composable
private fun QualityScorePill(
    report: ReplyQualityReport,
    modifier: Modifier = Modifier
) {
    val (bgColor, fgColor) = when (report.grade) {
        ReplyQualityGrade.EXCELLENT ->
            MaterialTheme.colorScheme.primary.copy(alpha = 0.14f) to MaterialTheme.colorScheme.primary
        ReplyQualityGrade.GOOD ->
            MaterialTheme.colorScheme.secondary.copy(alpha = 0.14f) to MaterialTheme.colorScheme.secondary
        ReplyQualityGrade.NEEDS_REVIEW ->
            MaterialTheme.colorScheme.tertiary.copy(alpha = 0.16f) to MaterialTheme.colorScheme.tertiary
        ReplyQualityGrade.POOR ->
            MaterialTheme.colorScheme.error.copy(alpha = 0.15f) to MaterialTheme.colorScheme.error
    }

    Surface(
        color = bgColor,
        shape = RoundedCornerShape(50.dp),
        modifier = modifier
    ) {
        Text(
            text = "جودة الرد: ${report.score}/100 • ${report.grade.labelAr}",
            style = MaterialTheme.typography.labelSmall,
            fontWeight = FontWeight.SemiBold,
            color = fgColor,
            modifier = Modifier.padding(horizontal = 8.dp, vertical = 3.dp)
        )
    }
}

@Composable
private fun QualityReportSummaryBlock(
    report: ReplyQualityReport,
    modifier: Modifier = Modifier
) {
    Surface(
        color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.4f),
        shape = RoundedCornerShape(10.dp),
        modifier = modifier.fillMaxWidth()
    ) {
        Column(
            modifier = Modifier.padding(10.dp),
            verticalArrangement = Arrangement.spacedBy(4.dp)
        ) {
            QualityScorePill(report = report)
            if (report.autoRepairsApplied.isNotEmpty()) {
                Text(
                    text = "تحسينات تلقائية: ${report.autoRepairsApplied.joinToString(" • ")}",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.primary
                )
            }
            if (report.warnings.isNotEmpty()) {
                Text(
                    text = "ملاحظات: ${report.warnings.joinToString(" • ")}",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.error
                )
            }
            if (report.passedChecks.isNotEmpty()) {
                Text(
                    text = "تم التحقق: ${report.passedChecks.joinToString(" • ")}",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant
                )
            }
        }
    }
}

private fun formatArabicTime(timestampMs: Long): String {
    val raw = SimpleDateFormat("hh:mm a", Locale.US).format(Date(timestampMs))
    return raw.replace("AM", "ص").replace("PM", "م")
}
