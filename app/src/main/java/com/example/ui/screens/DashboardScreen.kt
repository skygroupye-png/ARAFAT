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
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Chat
import androidx.compose.material.icons.automirrored.filled.ShowChart
import androidx.compose.material.icons.automirrored.filled.TrendingUp
import androidx.compose.material.icons.filled.Analytics
import androidx.compose.material.icons.filled.BarChart
import androidx.compose.material.icons.filled.CalendarMonth
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.EmojiEvents
import androidx.compose.material.icons.filled.Today
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.example.data.repository.DashboardBucket
import com.example.data.repository.DashboardChartMode
import com.example.data.repository.DashboardGranularity
import com.example.data.repository.DashboardSummary
import com.example.ui.components.AutoReplyInteractiveChart
import com.example.ui.theme.SpaceGroteskFontFamily
import com.example.ui.viewmodel.DashboardViewModel
import java.util.Locale

@OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
@Composable
fun DashboardScreen(
    onNavigateToStatistics: () -> Unit,
    onNavigateToTestReply: () -> Unit,
    onNavigateToLogs: () -> Unit,
    modifier: Modifier = Modifier,
    viewModel: DashboardViewModel = hiltViewModel()
) {
    val uiState by viewModel.uiState.collectAsStateWithLifecycle()
    val summary = uiState.summary

    Scaffold(
        modifier = modifier.fillMaxSize(),
        contentWindowInsets = WindowInsets(0),
        topBar = {
            TopAppBar(
                title = {
                    Column {
                        Text(
                            text = "لوحة تحليلات الردود",
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                        Text(
                            text = "الرسائل المجاب عليها تلقائياً",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                    }
                },
                actions = {
                    TextButton(
                        onClick = onNavigateToStatistics,
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("dashboard_open_detailed_stats")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Analytics,
                            contentDescription = "الإحصائيات التفصيلية",
                            modifier = Modifier.size(18.dp)
                        )
                        Spacer(modifier = Modifier.width(4.dp))
                        Text(
                            text = "التفاصيل",
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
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
                    .testTag("dashboard_screen_list"),
                contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp)
            ) {
                // 1. Live KPI Summary Strip: Today / Week / Month
                item {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(10.dp)
                    ) {
                        DashboardKpiCard(
                            title = "اليوم",
                            value = "${summary.todayCount}",
                            icon = Icons.Filled.Today,
                            accentColor = MaterialTheme.colorScheme.primary,
                            isActive = uiState.granularity == DashboardGranularity.DAY,
                            onClick = { viewModel.selectGranularity(DashboardGranularity.DAY) },
                            modifier = Modifier
                                .weight(1f)
                                .testTag("dashboard_kpi_today")
                        )
                        DashboardKpiCard(
                            title = "هذا الأسبوع",
                            value = "${summary.thisWeekCount}",
                            icon = Icons.Filled.DateRange,
                            accentColor = MaterialTheme.colorScheme.secondary,
                            isActive = uiState.granularity == DashboardGranularity.WEEK,
                            onClick = { viewModel.selectGranularity(DashboardGranularity.WEEK) },
                            modifier = Modifier
                                .weight(1f)
                                .testTag("dashboard_kpi_week")
                        )
                        DashboardKpiCard(
                            title = "هذا الشهر",
                            value = "${summary.thisMonthCount}",
                            icon = Icons.Filled.CalendarMonth,
                            accentColor = MaterialTheme.colorScheme.tertiary,
                            isActive = uiState.granularity == DashboardGranularity.MONTH,
                            onClick = { viewModel.selectGranularity(DashboardGranularity.MONTH) },
                            modifier = Modifier
                                .weight(1f)
                                .testTag("dashboard_kpi_month")
                        )
                    }
                }

                // 2. Main Interactive Chart Card (Day / Week / Month + Area / Bar toggle)
                item {
                    Card(
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag("dashboard_main_chart_card"),
                        shape = MaterialTheme.shapes.large,
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface),
                        elevation = CardDefaults.cardElevation(defaultElevation = 2.dp)
                    ) {
                        Column(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(14.dp)
                        ) {
                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.SpaceBetween,
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Column(modifier = Modifier.weight(1f)) {
                                    Text(
                                        text = when (uiState.granularity) {
                                            DashboardGranularity.DAY -> "الردود التلقائية — آخر 14 يوماً"
                                            DashboardGranularity.WEEK -> "الردود التلقائية — آخر 8 أسابيع"
                                            DashboardGranularity.MONTH -> "الردود التلقائية — آخر 12 شهراً"
                                        },
                                        style = MaterialTheme.typography.titleMedium,
                                        fontWeight = FontWeight.Bold
                                    )
                                    Text(
                                        text = "الإجمالي في النطاق: ${summary.totalInSelectedRange} • المتوسط: ${String.format(Locale.US, "%.1f", summary.averagePerBucket)}",
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant
                                    )
                                }
                            }

                            // Granularity selector (Day / Week / Month) & Chart style switch (Area / Bar)
                            FlowRow(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.SpaceBetween,
                                verticalArrangement = Arrangement.spacedBy(8.dp)
                            ) {
                                SingleChoiceSegmentedButtonRow(
                                    modifier = Modifier.testTag("dashboard_granularity_row")
                                ) {
                                    DashboardGranularity.entries.forEachIndexed { index, gran ->
                                        SegmentedButton(
                                            selected = uiState.granularity == gran,
                                            onClick = { viewModel.selectGranularity(gran) },
                                            shape = SegmentedButtonDefaults.itemShape(
                                                index = index,
                                                count = DashboardGranularity.entries.size
                                            ),
                                            modifier = Modifier
                                                .minimumInteractiveComponentSize()
                                                .testTag("dashboard_granularity_${gran.name.lowercase()}"),
                                            label = {
                                                Text(
                                                    text = gran.labelAr,
                                                    maxLines = 1,
                                                    overflow = TextOverflow.Ellipsis
                                                )
                                            }
                                        )
                                    }
                                }

                                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                                    FilterChip(
                                        selected = uiState.chartMode == DashboardChartMode.AREA,
                                        onClick = { viewModel.selectChartMode(DashboardChartMode.AREA) },
                                        leadingIcon = {
                                            Icon(
                                                imageVector = Icons.AutoMirrored.Filled.ShowChart,
                                                contentDescription = "مخطط منحنى",
                                                modifier = Modifier.size(16.dp)
                                            )
                                        },
                                        label = { Text(DashboardChartMode.AREA.labelAr) },
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag("dashboard_mode_area")
                                    )
                                    FilterChip(
                                        selected = uiState.chartMode == DashboardChartMode.BAR,
                                        onClick = { viewModel.selectChartMode(DashboardChartMode.BAR) },
                                        leadingIcon = {
                                            Icon(
                                                imageVector = Icons.Filled.BarChart,
                                                contentDescription = "مخطط أعمدة",
                                                modifier = Modifier.size(16.dp)
                                            )
                                        },
                                        label = { Text(DashboardChartMode.BAR.labelAr) },
                                        modifier = Modifier
                                            .minimumInteractiveComponentSize()
                                            .testTag("dashboard_mode_bar")
                                    )
                                }
                            }

                            if (summary.totalInSelectedRange == 0) {
                                DashboardEmptyChartState(
                                    granularity = uiState.granularity,
                                    onTestReply = onNavigateToTestReply
                                )
                            } else {
                                AutoReplyInteractiveChart(
                                    buckets = summary.buckets,
                                    granularity = uiState.granularity,
                                    chartMode = uiState.chartMode,
                                    selectedIndex = uiState.selectedBucketIndex,
                                    onSelectIndex = viewModel::selectBucket
                                )
                            }
                        }
                    }
                }

                // 3. Peak & Trend Highlights Card
                item {
                    PeakAndTrendCard(
                        summary = summary,
                        onOpenLogs = onNavigateToLogs
                    )
                }

                // 4. Period Breakdown Table (Newest First)
                if (summary.buckets.isNotEmpty()) {
                    item {
                        Text(
                            text = when (uiState.granularity) {
                                DashboardGranularity.DAY -> "السجل الزمني اليومي"
                                DashboardGranularity.WEEK -> "السجل الزمني الأسبوعي"
                                DashboardGranularity.MONTH -> "السجل الزمني الشهري"
                            },
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.Bold,
                            color = MaterialTheme.colorScheme.onBackground
                        )
                    }

                    val reversedWithOriginalIndex = summary.buckets
                        .mapIndexed { originalIdx, bucket -> originalIdx to bucket }
                        .asReversed()
                    val maxBucketCount = summary.buckets.maxOfOrNull { it.autoRepliedCount }?.coerceAtLeast(1) ?: 1

                    itemsIndexed(
                        items = reversedWithOriginalIndex,
                        key = { _, pair -> "${uiState.granularity.name}_${pair.first}_${pair.second.label}" }
                    ) { _, (originalIdx, bucket) ->
                        BucketBreakdownRowCard(
                            bucket = bucket,
                            maxCount = maxBucketCount,
                            isSelected = uiState.selectedBucketIndex == originalIdx,
                            onClick = { viewModel.selectBucket(originalIdx) }
                        )
                    }
                }

                item { Spacer(modifier = Modifier.height(16.dp)) }
            }
        }
    }
}

@Composable
private fun DashboardKpiCard(
    title: String,
    value: String,
    icon: ImageVector,
    accentColor: Color,
    isActive: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier
) {
    Card(
        onClick = onClick,
        modifier = modifier.minimumInteractiveComponentSize(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(
            containerColor = if (isActive) {
                accentColor.copy(alpha = 0.14f)
            } else {
                MaterialTheme.colorScheme.surface
            }
        ),
        elevation = CardDefaults.cardElevation(defaultElevation = if (isActive) 0.dp else 1.dp)
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(12.dp),
            verticalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            Surface(
                shape = CircleShape,
                color = accentColor.copy(alpha = 0.16f),
                modifier = Modifier.size(32.dp)
            ) {
                Box(contentAlignment = Alignment.Center) {
                    Icon(
                        imageVector = icon,
                        contentDescription = title,
                        tint = accentColor,
                        modifier = Modifier.size(18.dp)
                    )
                }
            }
            Text(
                text = value,
                style = MaterialTheme.typography.headlineSmall.copy(
                    fontFamily = SpaceGroteskFontFamily,
                    fontWeight = FontWeight.Bold
                ),
                color = MaterialTheme.colorScheme.onSurface,
                maxLines = 1
            )
            Text(
                text = title,
                style = MaterialTheme.typography.labelMedium,
                color = if (isActive) accentColor else MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis
            )
        }
    }
}

@Composable
private fun DashboardEmptyChartState(
    granularity: DashboardGranularity,
    onTestReply: () -> Unit
) {
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(16.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.35f))
            .padding(24.dp)
            .testTag("dashboard_empty_state"),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(10.dp)
    ) {
        Surface(
            shape = CircleShape,
            color = MaterialTheme.colorScheme.primary.copy(alpha = 0.15f),
            modifier = Modifier.size(54.dp)
        ) {
            Box(contentAlignment = Alignment.Center) {
                Icon(
                    imageVector = Icons.AutoMirrored.Filled.ShowChart,
                    contentDescription = "لا توجد بيانات",
                    tint = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.size(28.dp)
                )
            }
        }
        Text(
            text = "لا توجد ردود تلقائية مسجلة في العرض الـ«${granularity.labelAr}»",
            style = MaterialTheme.typography.titleSmall,
            fontWeight = FontWeight.SemiBold,
            color = MaterialTheme.colorScheme.onSurface
        )
        Text(
            text = "بمجرد بدء الرد التلقائي على الرسائل أو تشغيل اختبار محادثة، ستظهر المنحنيات والأعمدة هنا مباشرة.",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant
        )
        Button(
            onClick = onTestReply,
            modifier = Modifier
                .minimumInteractiveComponentSize()
                .testTag("dashboard_empty_test_btn")
        ) {
            Icon(
                imageVector = Icons.AutoMirrored.Filled.Chat,
                contentDescription = null,
                modifier = Modifier.size(18.dp)
            )
            Spacer(modifier = Modifier.width(6.dp))
            Text("تجربة الرد التلقائي")
        }
    }
}

@Composable
private fun PeakAndTrendCard(
    summary: DashboardSummary,
    onOpenLogs: () -> Unit
) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Icon(
                        imageVector = Icons.Filled.EmojiEvents,
                        contentDescription = "ذروة النشاط",
                        tint = MaterialTheme.colorScheme.tertiary
                    )
                    Column {
                        Text(
                            text = "أعلى فترة نشاط (${summary.granularity.labelAr})",
                            style = MaterialTheme.typography.titleSmall,
                            fontWeight = FontWeight.Bold
                        )
                        Text(
                            text = if (summary.peakCount > 0) {
                                "${summary.peakLabel} — ${summary.peakCount} رد تلقائي"
                            } else {
                                "بانتظار تسجيل أول رد تلقائي"
                            },
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant
                        )
                    }
                }
                OutlinedButton(
                    onClick = onOpenLogs,
                    modifier = Modifier
                        .minimumInteractiveComponentSize()
                        .testTag("dashboard_view_logs_btn")
                ) {
                    Text("السجل")
                }
            }

            summary.growthPercentVsPrevious?.let { growth ->
                HorizontalDivider(color = MaterialTheme.colorScheme.outline.copy(alpha = 0.16f))
                val isPositive = growth >= 0f
                val badgeColor = if (isPositive) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.error
                val formattedGrowth = String.format(Locale.US, "%+.0f%%", growth)
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Icon(
                        imageVector = Icons.AutoMirrored.Filled.TrendingUp,
                        contentDescription = "مؤشر التغير",
                        tint = badgeColor,
                        modifier = Modifier.size(18.dp)
                    )
                    Text(
                        text = "التغير مقارنة بالفترة السابقة: $formattedGrowth",
                        style = MaterialTheme.typography.bodySmall,
                        color = badgeColor,
                        fontWeight = FontWeight.SemiBold
                    )
                }
            }
        }
    }
}

@Composable
private fun BucketBreakdownRowCard(
    bucket: DashboardBucket,
    maxCount: Int,
    isSelected: Boolean,
    onClick: () -> Unit
) {
    val progress = (bucket.autoRepliedCount.toFloat() / maxCount.coerceAtLeast(1)).coerceIn(0f, 1f)
    Card(
        modifier = Modifier
            .fillMaxWidth()
            .clickable(onClick = onClick)
            .minimumInteractiveComponentSize(),
        shape = MaterialTheme.shapes.medium,
        colors = CardDefaults.cardColors(
            containerColor = if (isSelected) {
                MaterialTheme.colorScheme.primary.copy(alpha = 0.08f)
            } else {
                MaterialTheme.colorScheme.surface
            }
        )
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(horizontal = 14.dp, vertical = 12.dp),
            verticalArrangement = Arrangement.spacedBy(6.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Text(
                    text = bucket.fullRangeLabel,
                    style = MaterialTheme.typography.bodyMedium,
                    fontWeight = if (isSelected) FontWeight.Bold else FontWeight.Medium,
                    modifier = Modifier.weight(1f),
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis
                )
                Text(
                    text = "${bucket.autoRepliedCount} رد",
                    style = MaterialTheme.typography.labelLarge.copy(
                        fontFamily = SpaceGroteskFontFamily,
                        fontWeight = FontWeight.Bold
                    ),
                    color = if (bucket.autoRepliedCount > 0) {
                        MaterialTheme.colorScheme.primary
                    } else {
                        MaterialTheme.colorScheme.onSurfaceVariant
                    }
                )
            }
            LinearProgressIndicator(
                progress = { progress },
                modifier = Modifier
                    .fillMaxWidth()
                    .height(6.dp)
                    .clip(RoundedCornerShape(3.dp)),
                color = MaterialTheme.colorScheme.primary,
                trackColor = MaterialTheme.colorScheme.surfaceVariant
            )
        }
    }
}
