package com.example.ui.components

import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.spring
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.data.repository.DashboardBucket
import com.example.data.repository.DashboardChartMode
import com.example.data.repository.DashboardGranularity
import com.example.ui.theme.SpaceGroteskFontFamily
import kotlin.math.ceil
import kotlin.math.roundToInt

@Composable
fun AutoReplyInteractiveChart(
    buckets: List<DashboardBucket>,
    granularity: DashboardGranularity,
    chartMode: DashboardChartMode,
    selectedIndex: Int?,
    onSelectIndex: (Int) -> Unit,
    modifier: Modifier = Modifier
) {
    if (buckets.isEmpty()) return

    val activeIndex = (selectedIndex ?: buckets.lastIndex).coerceIn(0, buckets.lastIndex)
    val activeBucket = buckets[activeIndex]

    val primaryColor = MaterialTheme.colorScheme.primary
    val secondaryColor = MaterialTheme.colorScheme.secondary
    val tertiaryColor = MaterialTheme.colorScheme.tertiary
    val gridColor = MaterialTheme.colorScheme.outline.copy(alpha = 0.25f)
    val axisTextColor = MaterialTheme.colorScheme.onSurfaceVariant
    val activeHighlightBg = primaryColor.copy(alpha = 0.08f)
    val surfaceColor = MaterialTheme.colorScheme.surface

    var animTarget by remember(granularity, chartMode) { mutableFloatStateOf(0f) }
    LaunchedEffect(granularity, chartMode, buckets) {
        animTarget = 1f
    }
    val animProgress by animateFloatAsState(
        targetValue = animTarget,
        animationSpec = spring(
            dampingRatio = Spring.DampingRatioLowBouncy,
            stiffness = Spring.StiffnessMediumLow
        ),
        label = "chartReveal"
    )

    val textMeasurer = rememberTextMeasurer()
    val density = LocalDensity.current
    val axisLabelStyle = TextStyle(
        fontFamily = SpaceGroteskFontFamily,
        fontWeight = FontWeight.Medium,
        fontSize = 10.sp,
        color = axisTextColor
    )
    val activeAxisLabelStyle = axisLabelStyle.copy(
        color = primaryColor,
        fontWeight = FontWeight.Bold
    )

    Column(
        modifier = modifier.fillMaxWidth(),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        // Recharts-style inspection tooltip header
        ChartTooltipBanner(
            bucket = activeBucket,
            primaryColor = primaryColor,
            secondaryColor = secondaryColor,
            tertiaryColor = tertiaryColor
        )

        // Legend row
        ChartLegendRow(
            chartMode = chartMode,
            primaryColor = primaryColor,
            secondaryColor = secondaryColor,
            tertiaryColor = tertiaryColor
        )

        val rawMax = buckets.maxOfOrNull { it.autoRepliedCount } ?: 0
        val yAxisMax = computeNiceYAxisMax(rawMax)
        val ySteps = 4

        val leftAxisWidthPx = with(density) { 34.dp.toPx() }
        val rightPadPx = with(density) { 12.dp.toPx() }
        val topPadPx = with(density) { 12.dp.toPx() }
        val bottomAxisHeightPx = with(density) { 26.dp.toPx() }

        CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
            Box(
                modifier = Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(14.dp))
                    .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.22f))
                    .padding(vertical = 8.dp, horizontal = 4.dp)
            ) {
                Canvas(
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(224.dp)
                        .testTag("dashboard_interactive_canvas")
                        .pointerInput(buckets.size, leftAxisWidthPx, rightPadPx) {
                            fun resolveBucketIndex(touchX: Float): Int {
                                val chartWidth = (size.width - leftAxisWidthPx - rightPadPx).coerceAtLeast(1f)
                                val relX = (touchX - leftAxisWidthPx).coerceIn(0f, chartWidth)
                                val count = buckets.size
                                return if (chartMode == DashboardChartMode.AREA && count > 1) {
                                    ((relX / chartWidth) * (count - 1)).roundToInt().coerceIn(0, count - 1)
                                } else {
                                    ((relX / chartWidth) * count).toInt().coerceIn(0, count - 1)
                                }
                            }

                            detectTapGestures { offset ->
                                onSelectIndex(resolveBucketIndex(offset.x))
                            }
                        }
                        .pointerInput(buckets.size, leftAxisWidthPx, rightPadPx, chartMode) {
                            fun resolveBucketIndex(touchX: Float): Int {
                                val chartWidth = (size.width - leftAxisWidthPx - rightPadPx).coerceAtLeast(1f)
                                val relX = (touchX - leftAxisWidthPx).coerceIn(0f, chartWidth)
                                val count = buckets.size
                                return if (chartMode == DashboardChartMode.AREA && count > 1) {
                                    ((relX / chartWidth) * (count - 1)).roundToInt().coerceIn(0, count - 1)
                                } else {
                                    ((relX / chartWidth) * count).toInt().coerceIn(0, count - 1)
                                }
                            }

                            detectHorizontalDragGestures { change, _ ->
                                change.consume()
                                onSelectIndex(resolveBucketIndex(change.position.x))
                            }
                        }
                ) {
                    val plotLeft = leftAxisWidthPx
                    val plotRight = (size.width - rightPadPx).coerceAtLeast(plotLeft + 10f)
                    val plotTop = topPadPx
                    val plotBottom = (size.height - bottomAxisHeightPx).coerceAtLeast(plotTop + 10f)
                    val plotWidth = plotRight - plotLeft
                    val plotHeight = plotBottom - plotTop

                    val dashEffect = PathEffect.dashPathEffect(floatArrayOf(8f, 8f), 0f)

                    // 1. Horizontal Cartesian gridlines + Y-axis labels
                    for (step in 0..ySteps) {
                        val fraction = step.toFloat() / ySteps
                        val y = plotBottom - fraction * plotHeight
                        val tickValue = ((yAxisMax * fraction).roundToInt())

                        drawLine(
                            color = gridColor,
                            start = Offset(plotLeft, y),
                            end = Offset(plotRight, y),
                            strokeWidth = if (step == 0) 1.4.dp.toPx() else 1.dp.toPx(),
                            pathEffect = if (step == 0) null else dashEffect
                        )

                        val measuredY = textMeasurer.measure(
                            text = tickValue.toString(),
                            style = axisLabelStyle
                        )
                        drawText(
                            textLayoutResult = measuredY,
                            topLeft = Offset(
                                x = (plotLeft - measuredY.size.width - 6.dp.toPx()).coerceAtLeast(2f),
                                y = (y - measuredY.size.height / 2f).coerceIn(0f, size.height - measuredY.size.height)
                            )
                        )
                    }

                    val count = buckets.size
                    val pointXList: List<Float> = if (chartMode == DashboardChartMode.AREA && count > 1) {
                        val stepX = plotWidth / (count - 1).toFloat()
                        List(count) { idx -> plotLeft + idx * stepX }
                    } else {
                        val slotW = plotWidth / count.toFloat()
                        List(count) { idx -> plotLeft + slotW * (idx + 0.5f) }
                    }

                    // 2. Highlight active crosshair column
                    val activeX = pointXList[activeIndex]
                    if (chartMode == DashboardChartMode.BAR) {
                        val slotW = plotWidth / count.toFloat()
                        drawRoundRect(
                            color = activeHighlightBg,
                            topLeft = Offset(activeX - slotW * 0.42f, plotTop),
                            size = Size(slotW * 0.84f, plotHeight),
                            cornerRadius = CornerRadius(8.dp.toPx(), 8.dp.toPx())
                        )
                    } else {
                        drawLine(
                            color = primaryColor.copy(alpha = 0.45f),
                            start = Offset(activeX, plotTop),
                            end = Offset(activeX, plotBottom),
                            strokeWidth = 1.4.dp.toPx(),
                            pathEffect = PathEffect.dashPathEffect(floatArrayOf(6f, 6f), 0f)
                        )
                    }

                    // 3. Draw Area/Line or Stacked Bars
                    if (chartMode == DashboardChartMode.AREA) {
                        val points = buckets.mapIndexed { idx, bucket ->
                            val ratio = (bucket.autoRepliedCount.toFloat() / yAxisMax).coerceIn(0f, 1f) * animProgress
                            Offset(
                                x = pointXList[idx],
                                y = plotBottom - ratio * plotHeight
                            )
                        }

                        if (points.size == 1) {
                            val pt = points.first()
                            drawCircle(color = primaryColor, radius = 6.dp.toPx(), center = pt)
                        } else {
                            val linePath = Path().apply {
                                moveTo(points.first().x, points.first().y)
                                for (i in 0 until points.lastIndex) {
                                    val p0 = points[i]
                                    val p1 = points[i + 1]
                                    val controlX = (p0.x + p1.x) / 2f
                                    cubicTo(
                                        x1 = controlX,
                                        y1 = p0.y,
                                        x2 = controlX,
                                        y2 = p1.y,
                                        x3 = p1.x,
                                        y3 = p1.y
                                    )
                                }
                            }

                            val areaPath = Path().apply {
                                addPath(linePath)
                                lineTo(points.last().x, plotBottom)
                                lineTo(points.first().x, plotBottom)
                                close()
                            }

                            drawPath(
                                path = areaPath,
                                brush = Brush.verticalGradient(
                                    colors = listOf(
                                        primaryColor.copy(alpha = 0.38f),
                                        primaryColor.copy(alpha = 0.03f)
                                    ),
                                    startY = plotTop,
                                    endY = plotBottom
                                )
                            )

                            drawPath(
                                path = linePath,
                                color = primaryColor,
                                style = Stroke(
                                    width = 2.6.dp.toPx(),
                                    cap = StrokeCap.Round,
                                    join = StrokeJoin.Round
                                )
                            )

                            points.forEachIndexed { idx, pt ->
                                val isSelected = idx == activeIndex
                                if (isSelected) {
                                    drawCircle(
                                        color = primaryColor.copy(alpha = 0.24f),
                                        radius = 10.dp.toPx(),
                                        center = pt
                                    )
                                }
                                drawCircle(
                                    color = surfaceColor,
                                    radius = if (isSelected) 5.5.dp.toPx() else 3.8.dp.toPx(),
                                    center = pt
                                )
                                drawCircle(
                                    color = primaryColor,
                                    radius = if (isSelected) 4.dp.toPx() else 2.5.dp.toPx(),
                                    center = pt
                                )
                            }
                        }
                    } else {
                        val slotW = plotWidth / count.toFloat()
                        val barWidth = (slotW * 0.56f).coerceIn(8.dp.toPx(), 30.dp.toPx())

                        buckets.forEachIndexed { idx, bucket ->
                            val xLeft = pointXList[idx] - barWidth / 2f
                            val total = bucket.autoRepliedCount
                            if (total > 0) {
                                val totalHeight = ((total.toFloat() / yAxisMax).coerceIn(0f, 1f)) * plotHeight * animProgress
                                val kwH = totalHeight * (bucket.keywordRuleCount.toFloat() / total)
                                val aiH = totalHeight * (bucket.aiAndAdvisorCount.toFloat() / total)
                                val otherH = (totalHeight - kwH - aiH).coerceAtLeast(0f)

                                var cursorY = plotBottom
                                val segments = listOf(
                                    otherH to tertiaryColor,
                                    aiH to secondaryColor,
                                    kwH to primaryColor
                                ).filter { it.first > 0.5f }

                                segments.forEachIndexed { segIdx, (segH, segColor) ->
                                    val topY = cursorY - segH
                                    val isTopSegment = segIdx == segments.lastIndex
                                    val corner = if (isTopSegment) 5.dp.toPx() else 0f
                                    drawRoundRect(
                                        color = if (idx == activeIndex) segColor else segColor.copy(alpha = 0.85f),
                                        topLeft = Offset(xLeft, topY),
                                        size = Size(barWidth, segH),
                                        cornerRadius = CornerRadius(corner, corner)
                                    )
                                    cursorY = topY
                                }
                            } else {
                                drawRoundRect(
                                    color = gridColor,
                                    topLeft = Offset(xLeft, plotBottom - 2.dp.toPx()),
                                    size = Size(barWidth, 2.dp.toPx()),
                                    cornerRadius = CornerRadius(2.dp.toPx(), 2.dp.toPx())
                                )
                            }
                        }
                    }

                    // 4. X-axis labels (adaptive step to avoid crowding)
                    val labelStep = when {
                        count <= 8 -> 1
                        count <= 14 -> 2
                        else -> 3
                    }
                    buckets.forEachIndexed { idx, bucket ->
                        val shouldDraw = idx == activeIndex || idx == 0 || idx == buckets.lastIndex || (idx % labelStep == 0)
                        if (shouldDraw) {
                            val style = if (idx == activeIndex) activeAxisLabelStyle else axisLabelStyle
                            val measured = textMeasurer.measure(text = bucket.label, style = style)
                            val maxLeft = (size.width - measured.size.width - 2f).coerceAtLeast(0f)
                            val x = (pointXList[idx] - measured.size.width / 2f).coerceIn(0f, maxLeft)
                            drawText(
                                textLayoutResult = measured,
                                topLeft = Offset(x = x, y = plotBottom + 6.dp.toPx())
                            )
                        }
                    }
                }
            }
        }

        Text(
            text = "اضغط أو اسحب عبر الرسم البياني لاستعراض عدد الردود في كل فترة",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant
        )
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun ChartTooltipBanner(
    bucket: DashboardBucket,
    primaryColor: Color,
    secondaryColor: Color,
    tertiaryColor: Color
) {
    Surface(
        modifier = Modifier
            .fillMaxWidth()
            .border(
                width = 1.dp,
                color = primaryColor.copy(alpha = 0.25f),
                shape = RoundedCornerShape(14.dp)
            )
            .testTag("dashboard_tooltip_banner"),
        shape = RoundedCornerShape(14.dp),
        color = primaryColor.copy(alpha = 0.08f)
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(horizontal = 14.dp, vertical = 10.dp),
            verticalArrangement = Arrangement.spacedBy(6.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically
            ) {
                Text(
                    text = bucket.fullRangeLabel,
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.onSurface,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.weight(1f)
                )
                Text(
                    text = "${bucket.autoRepliedCount} رد تلقائي",
                    style = MaterialTheme.typography.titleMedium.copy(
                        fontFamily = SpaceGroteskFontFamily,
                        fontWeight = FontWeight.Bold
                    ),
                    color = primaryColor
                )
            }

            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(12.dp),
                verticalArrangement = Arrangement.spacedBy(4.dp)
            ) {
                TooltipMiniStat(
                    dotColor = primaryColor,
                    label = "قواعد: ${bucket.keywordRuleCount}"
                )
                TooltipMiniStat(
                    dotColor = secondaryColor,
                    label = "ذكاء اصطناعي: ${bucket.aiAndAdvisorCount}"
                )
                TooltipMiniStat(
                    dotColor = tertiaryColor,
                    label = "أخرى: ${bucket.otherAutoCount}"
                )
                if (bucket.failedCount > 0 || bucket.skippedCount > 0) {
                    TooltipMiniStat(
                        dotColor = MaterialTheme.colorScheme.error,
                        label = "فاشلة/متخطاة: ${bucket.failedCount + bucket.skippedCount}"
                    )
                }
            }
        }
    }
}

@Composable
private fun TooltipMiniStat(dotColor: Color, label: String) {
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(5.dp)
    ) {
        Box(
            modifier = Modifier
                .size(7.dp)
                .clip(CircleShape)
                .background(dotColor)
        )
        Text(
            text = label,
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant
        )
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun ChartLegendRow(
    chartMode: DashboardChartMode,
    primaryColor: Color,
    secondaryColor: Color,
    tertiaryColor: Color
) {
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(14.dp),
        verticalArrangement = Arrangement.spacedBy(6.dp)
    ) {
        if (chartMode == DashboardChartMode.AREA) {
            TooltipMiniStat(dotColor = primaryColor, label = "إجمالي الردود التلقائية")
        } else {
            TooltipMiniStat(dotColor = primaryColor, label = "قواعد الكلمات")
            TooltipMiniStat(dotColor = secondaryColor, label = "الذكاء الاصطناعي و Smart Advisor")
            TooltipMiniStat(dotColor = tertiaryColor, label = "قنوات أخرى / Webhook")
        }
    }
}

private fun computeNiceYAxisMax(rawMax: Int): Int {
    if (rawMax <= 4) return 4
    val step = ceil(rawMax / 4.0).toInt().coerceAtLeast(1)
    return step * 4
}
