package com.example.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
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
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.Chat
import androidx.compose.material.icons.automirrored.filled.OpenInNew
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.DeleteOutline
import androidx.compose.material.icons.filled.Info
import androidx.compose.material.icons.filled.PersonSearch
import androidx.compose.material.icons.filled.Schedule
import androidx.compose.material.icons.filled.Search
import androidx.compose.material.icons.filled.Tune
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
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
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.LeadStatus
import com.example.data.local.entity.PotentialCustomerEntity
import com.example.ui.viewmodel.LeadChannelFilter
import com.example.ui.viewmodel.PotentialCustomersViewModel
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

private val WhatsAppGreen = Color(0xFF25D366)
private val TelegramBlue = Color(0xFF229ED9)

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PotentialCustomersScreen(
    onBack: () -> Unit,
    onNavigateToKeywords: () -> Unit,
    modifier: Modifier = Modifier,
    viewModel: PotentialCustomersViewModel = hiltViewModel()
) {
    val uiState by viewModel.uiState.collectAsStateWithLifecycle()
    val context = LocalContext.current
    val snackbarHostState = remember { SnackbarHostState() }
    var selectedLeadForDetails by remember { mutableStateOf<PotentialCustomerEntity?>(null) }

    LaunchedEffect(uiState.feedbackMessage) {
        uiState.feedbackMessage?.let { msg ->
            snackbarHostState.showSnackbar(msg)
            viewModel.consumeFeedbackMessage()
        }
    }

    Scaffold(
        modifier = modifier.fillMaxSize(),
        contentWindowInsets = WindowInsets(0),
        snackbarHost = { SnackbarHost(hostState = snackbarHostState) },
        topBar = {
            TopAppBar(
                title = {
                    Column {
                        Text(
                            text = "العملاء المحتملون",
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                        Text(
                            text = "Potential Customers",
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            maxLines = 1
                        )
                    }
                },
                navigationIcon = {
                    IconButton(
                        onClick = onBack,
                        modifier = Modifier.minimumInteractiveComponentSize()
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.ArrowBack,
                            contentDescription = "رجوع"
                        )
                    }
                },
                actions = {
                    TextButton(
                        onClick = onNavigateToKeywords,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("manage_purchase_keywords_btn")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Tune,
                            contentDescription = "إدارة كلمات نية الشراء",
                            modifier = Modifier.size(18.dp)
                        )
                        Spacer(modifier = Modifier.width(4.dp))
                        Text("الكلمات", maxLines = 1)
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
                    .testTag("potential_customers_list"),
                contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) {
                // Summary bar
                item {
                    SummaryMetricsCard(
                        total = uiState.totalCount,
                        whatsAppCount = uiState.whatsAppCount,
                        telegramCount = uiState.telegramCount,
                        newCount = uiState.newLeadsCount
                    )
                }

                // Search bar
                item {
                    OutlinedTextField(
                        value = uiState.searchQuery,
                        onValueChange = viewModel::setSearchQuery,
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("potential_customers_search"),
                        placeholder = { Text("ابحث بالاسم، الرقم، المعرّف، الرسالة أو الكلمة...") },
                        leadingIcon = {
                            Icon(imageVector = Icons.Filled.Search, contentDescription = null)
                        },
                        trailingIcon = {
                            if (uiState.searchQuery.isNotEmpty()) {
                                IconButton(onClick = { viewModel.setSearchQuery("") }) {
                                    Icon(imageVector = Icons.Filled.Close, contentDescription = "مسح البحث")
                                }
                            }
                        },
                        singleLine = true,
                        shape = RoundedCornerShape(14.dp)
                    )
                }

                // Channel Filter Row
                item {
                    LazyRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp)
                    ) {
                        items(LeadChannelFilter.entries) { ch ->
                            FilterChip(
                                selected = uiState.channelFilter == ch,
                                onClick = { viewModel.setChannelFilter(ch) },
                                label = { Text(ch.labelAr, maxLines = 1) },
                                modifier = Modifier.testTag("channel_filter_${ch.name}")
                            )
                        }
                    }
                }

                // Status Filter Row
                item {
                    LazyRow(
                        horizontalArrangement = Arrangement.spacedBy(8.dp)
                    ) {
                        item {
                            FilterChip(
                                selected = uiState.statusFilter == null,
                                onClick = { viewModel.setStatusFilter(null) },
                                label = { Text("كل الحالات", maxLines = 1) }
                            )
                        }
                        items(LeadStatus.entries) { st ->
                            FilterChip(
                                selected = uiState.statusFilter == st,
                                onClick = {
                                    viewModel.setStatusFilter(if (uiState.statusFilter == st) null else st)
                                },
                                label = { Text(st.labelAr, maxLines = 1) },
                                modifier = Modifier.testTag("status_filter_${st.name}")
                            )
                        }
                    }
                }

                if (uiState.filteredLeads.isEmpty()) {
                    item {
                        EmptyPotentialCustomersCard(
                            hasAnyLeads = uiState.allLeads.isNotEmpty(),
                            onManageKeywords = onNavigateToKeywords
                        )
                    }
                } else {
                    items(uiState.filteredLeads, key = { it.leadKey }) { lead ->
                        PotentialCustomerCard(
                            lead = lead,
                            onRowOrIdentifierClick = { viewModel.openOriginalChat(context, lead) },
                            onStatusChange = { newStatus -> viewModel.updateLeadStatus(lead.leadKey, newStatus) },
                            onShowDetails = { selectedLeadForDetails = lead }
                        )
                    }
                }

                item { Spacer(modifier = Modifier.height(16.dp)) }
            }
        }
    }

    selectedLeadForDetails?.let { lead ->
        LeadDetailDialog(
            lead = lead,
            onDismiss = { selectedLeadForDetails = null },
            onOpenChat = {
                selectedLeadForDetails = null
                viewModel.openOriginalChat(context, lead)
            },
            onStatusChange = { status ->
                viewModel.updateLeadStatus(lead.leadKey, status)
                selectedLeadForDetails = lead.copy(status = status.name)
            },
            onDelete = {
                selectedLeadForDetails = null
                viewModel.deleteLead(lead.leadKey)
            }
        )
    }
}

@Composable
private fun SummaryMetricsCard(
    total: Int,
    whatsAppCount: Int,
    telegramCount: Int,
    newCount: Int
) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(
            containerColor = MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.30f)
        )
    ) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .padding(14.dp),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            MetricMiniColumn(label = "الإجمالي", value = "$total", color = MaterialTheme.colorScheme.primary)
            MetricMiniColumn(label = "جديد", value = "$newCount", color = MaterialTheme.colorScheme.tertiary)
            MetricMiniColumn(label = "واتساب", value = "$whatsAppCount", color = WhatsAppGreen)
            MetricMiniColumn(label = "تيليجرام", value = "$telegramCount", color = TelegramBlue)
        }
    }
}

@Composable
private fun MetricMiniColumn(
    label: String,
    value: String,
    color: Color
) {
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Text(
            text = value,
            style = MaterialTheme.typography.titleLarge,
            fontWeight = FontWeight.Bold,
            color = color
        )
        Text(
            text = label,
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant
        )
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun PotentialCustomerCard(
    lead: PotentialCustomerEntity,
    onRowOrIdentifierClick: () -> Unit,
    onStatusChange: (LeadStatus) -> Unit,
    onShowDetails: () -> Unit
) {
    val channel = lead.effectiveChannel()
    val status = lead.effectiveStatus()
    val channelColor = if (channel == LeadChannel.WHATSAPP) WhatsAppGreen else TelegramBlue
    val dateFormat = remember { SimpleDateFormat("dd/MM/yyyy • hh:mm a", Locale("ar")) }
    var statusMenuExpanded by remember { mutableStateOf(false) }

    Card(
        modifier = Modifier
            .fillMaxWidth()
            .clickable(onClick = onRowOrIdentifierClick)
            .testTag("lead_card_${lead.leadKey}"),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface),
        elevation = CardDefaults.cardElevation(defaultElevation = 1.dp)
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(14.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            // Header: Channel icon + Customer Name + Status Badge + Info button
            Row(
                modifier = Modifier.fillMaxWidth(),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                Row(
                    modifier = Modifier.weight(1f),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    ChannelIconBadge(channel = channel, color = channelColor)
                    Column(modifier = Modifier.weight(1f)) {
                        Text(
                            text = lead.displayName(),
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.Bold,
                            color = MaterialTheme.colorScheme.onSurface,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                        Row(
                            modifier = Modifier
                                .clickable(onClick = onRowOrIdentifierClick)
                                .padding(vertical = 2.dp),
                            verticalAlignment = Alignment.CenterVertically,
                            horizontalArrangement = Arrangement.spacedBy(4.dp)
                        ) {
                            Text(
                                text = lead.primaryIdentifierDisplay(),
                                style = MaterialTheme.typography.bodySmall.copy(
                                    textDecoration = TextDecoration.Underline
                                ),
                                color = channelColor,
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                            Icon(
                                imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                                contentDescription = "فتح المحادثة الأصلية",
                                tint = channelColor,
                                modifier = Modifier.size(14.dp)
                            )
                        }
                    }
                }

                Row(verticalAlignment = Alignment.CenterVertically) {
                    Box {
                        LeadStatusBadge(
                            status = status,
                            onClick = { statusMenuExpanded = true }
                        )
                        DropdownMenu(
                            expanded = statusMenuExpanded,
                            onDismissRequest = { statusMenuExpanded = false }
                        ) {
                            LeadStatus.entries.forEach { option ->
                                DropdownMenuItem(
                                    text = { Text(option.labelAr) },
                                    leadingIcon = {
                                        if (option == status) {
                                            Icon(
                                                imageVector = Icons.Filled.CheckCircle,
                                                contentDescription = null,
                                                tint = MaterialTheme.colorScheme.primary
                                            )
                                        }
                                    },
                                    onClick = {
                                        statusMenuExpanded = false
                                        onStatusChange(option)
                                    }
                                )
                            }
                        }
                    }

                    IconButton(
                        onClick = onShowDetails,
                        modifier = Modifier.minimumInteractiveComponentSize()
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Info,
                            contentDescription = "تفاصيل العميل",
                            tint = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.size(20.dp)
                        )
                    }
                }
            }

            // Last purchase-intent message box
            Surface(
                color = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.45f),
                shape = RoundedCornerShape(10.dp),
                modifier = Modifier.fillMaxWidth()
            ) {
                Text(
                    text = lead.lastIntentMessage,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurface,
                    maxLines = 3,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp)
                )
            }

            // Matched keywords + classification reason
            val matchedKeywords = lead.matchedKeywordsList()
            if (matchedKeywords.isNotEmpty() || lead.classificationReason.isNotBlank()) {
                Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    if (matchedKeywords.isNotEmpty()) {
                        FlowRow(
                            horizontalArrangement = Arrangement.spacedBy(6.dp),
                            verticalArrangement = Arrangement.spacedBy(6.dp)
                        ) {
                            matchedKeywords.forEach { keyword ->
                                Surface(
                                    color = MaterialTheme.colorScheme.primary.copy(alpha = 0.14f),
                                    shape = RoundedCornerShape(8.dp)
                                ) {
                                    Text(
                                        text = keyword,
                                        style = MaterialTheme.typography.labelSmall,
                                        color = MaterialTheme.colorScheme.primary,
                                        modifier = Modifier.padding(horizontal = 8.dp, vertical = 4.dp)
                                    )
                                }
                            }
                        }
                    }
                    if (lead.classificationReason.isNotBlank()) {
                        Text(
                            text = lead.classificationReason,
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            maxLines = 2,
                            overflow = TextOverflow.Ellipsis
                        )
                    }
                }
            }

            // Footer: Channel tag + Timestamp + Activity count
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(6.dp)
                ) {
                    Icon(
                        imageVector = Icons.Filled.Schedule,
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.size(14.dp)
                    )
                    Text(
                        text = dateFormat.format(Date(lead.lastMessageTimestamp)),
                        style = MaterialTheme.typography.labelSmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }
                Text(
                    text = buildString {
                        append(channel.labelAr)
                        if (lead.messageCount > 1) {
                            append(" • ${lead.messageCount} رسائل")
                        }
                    },
                    style = MaterialTheme.typography.labelSmall,
                    color = channelColor,
                    fontWeight = FontWeight.Medium
                )
            }
        }
    }
}

@Composable
private fun ChannelIconBadge(
    channel: LeadChannel,
    color: Color
) {
    Surface(
        shape = CircleShape,
        color = color.copy(alpha = 0.16f),
        modifier = Modifier.size(42.dp)
    ) {
        Box(contentAlignment = Alignment.Center) {
            Icon(
                imageVector = if (channel == LeadChannel.WHATSAPP) {
                    Icons.AutoMirrored.Filled.Chat
                } else {
                    Icons.AutoMirrored.Filled.Send
                },
                contentDescription = channel.labelEn,
                tint = color,
                modifier = Modifier.size(22.dp)
            )
        }
    }
}

@Composable
private fun LeadStatusBadge(
    status: LeadStatus,
    onClick: () -> Unit
) {
    val (bg, fg) = when (status) {
        LeadStatus.NEW -> MaterialTheme.colorScheme.primary.copy(alpha = 0.16f) to MaterialTheme.colorScheme.primary
        LeadStatus.INTERESTED -> MaterialTheme.colorScheme.tertiary.copy(alpha = 0.18f) to MaterialTheme.colorScheme.tertiary
        LeadStatus.FOLLOWED_UP -> MaterialTheme.colorScheme.secondary.copy(alpha = 0.18f) to MaterialTheme.colorScheme.secondary
        LeadStatus.NOT_INTERESTED -> MaterialTheme.colorScheme.surfaceVariant to MaterialTheme.colorScheme.onSurfaceVariant
    }

    Surface(
        color = bg,
        shape = RoundedCornerShape(50.dp),
        modifier = Modifier.clickable(onClick = onClick)
    ) {
        Text(
            text = status.labelAr,
            style = MaterialTheme.typography.labelMedium,
            color = fg,
            fontWeight = FontWeight.Medium,
            modifier = Modifier.padding(horizontal = 10.dp, vertical = 5.dp)
        )
    }
}

@Composable
private fun EmptyPotentialCustomersCard(
    hasAnyLeads: Boolean,
    onManageKeywords: () -> Unit
) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(
            containerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.35f)
        )
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(24.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            Icon(
                imageVector = Icons.Filled.PersonSearch,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.size(40.dp)
            )
            Text(
                text = if (hasAnyLeads) {
                    "لا توجد نتائج مطابقة للبحث أو الفلتر"
                } else {
                    "لا يوجد عملاء محتملون مرصودون بعد"
                },
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold
            )
            Text(
                text = if (hasAnyLeads) {
                    "جرّب تعديل كلمات البحث أو تغيير تصفية القناة والحالة."
                } else {
                    "عند وصول رسائل تتضمن نية شراء أو طلب عبر واتساب أو تيليجرام، ستظهر هنا تلقائياً مرتبة حسب أحدث نشاط."
                },
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant
            )
            OutlinedButton(onClick = onManageKeywords) {
                Icon(
                    imageVector = Icons.Filled.Tune,
                    contentDescription = null,
                    modifier = Modifier.size(16.dp)
                )
                Spacer(modifier = Modifier.width(6.dp))
                Text("إدارة كلمات نية الشراء")
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun LeadDetailDialog(
    lead: PotentialCustomerEntity,
    onDismiss: () -> Unit,
    onOpenChat: () -> Unit,
    onStatusChange: (LeadStatus) -> Unit,
    onDelete: () -> Unit
) {
    val channel = lead.effectiveChannel()
    val currentStatus = lead.effectiveStatus()

    AlertDialog(
        onDismissRequest = onDismiss,
        title = {
            Text(
                text = lead.displayName(),
                maxLines = 1,
                overflow = TextOverflow.Ellipsis
            )
        },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                Text(
                    text = "القناة: ${channel.labelAr} (${channel.labelEn})",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant
                )
                Text(
                    text = "المعرّف: ${lead.primaryIdentifierDisplay()}",
                    style = MaterialTheme.typography.bodyMedium,
                    fontWeight = FontWeight.Medium
                )
                if (lead.telegramChatId.isNotBlank()) {
                    Text(
                        text = "معرّف محادثة تيليجرام: ${lead.telegramChatId}",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }
                HorizontalDivider()
                Text(
                    text = "آخر رسالة:",
                    style = MaterialTheme.typography.labelMedium,
                    fontWeight = FontWeight.Bold
                )
                Text(
                    text = lead.lastIntentMessage,
                    style = MaterialTheme.typography.bodyMedium
                )
                if (lead.classificationReason.isNotBlank()) {
                    Text(
                        text = "سبب التصنيف: ${lead.classificationReason}",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.primary
                    )
                }
                HorizontalDivider()
                Text(
                    text = "حالة العميل:",
                    style = MaterialTheme.typography.labelMedium,
                    fontWeight = FontWeight.Bold
                )
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(6.dp),
                    verticalArrangement = Arrangement.spacedBy(6.dp)
                ) {
                    LeadStatus.entries.forEach { st ->
                        FilterChip(
                            selected = currentStatus == st,
                            onClick = { onStatusChange(st) },
                            label = { Text(st.labelAr) }
                        )
                    }
                }
            }
        },
        confirmButton = {
            Button(onClick = onOpenChat) {
                Icon(
                    imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                    contentDescription = null,
                    modifier = Modifier.size(16.dp)
                )
                Spacer(modifier = Modifier.width(6.dp))
                Text("فتح المحادثة")
            }
        },
        dismissButton = {
            Row(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                TextButton(onClick = onDelete) {
                    Icon(
                        imageVector = Icons.Filled.DeleteOutline,
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.error,
                        modifier = Modifier.size(16.dp)
                    )
                    Spacer(modifier = Modifier.width(4.dp))
                    Text("حذف", color = MaterialTheme.colorScheme.error)
                }
                TextButton(onClick = onDismiss) {
                    Text("إغلاق")
                }
            }
        }
    )
}
