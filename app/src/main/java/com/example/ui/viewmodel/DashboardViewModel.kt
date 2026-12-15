package com.example.ui.viewmodel

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.data.repository.DashboardChartMode
import com.example.data.repository.DashboardGranularity
import com.example.data.repository.DashboardRepository
import com.example.data.repository.DashboardSummary
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.stateIn
import javax.inject.Inject

data class DashboardUiState(
    val granularity: DashboardGranularity = DashboardGranularity.DAY,
    val chartMode: DashboardChartMode = DashboardChartMode.AREA,
    val selectedBucketIndex: Int? = null,
    val summary: DashboardSummary = DashboardSummary(),
    val isLoading: Boolean = true
)

@OptIn(ExperimentalCoroutinesApi::class)
@HiltViewModel
class DashboardViewModel @Inject constructor(
    private val dashboardRepository: DashboardRepository
) : ViewModel() {

    private val selectedGranularity = MutableStateFlow(DashboardGranularity.DAY)
    private val selectedChartMode = MutableStateFlow(DashboardChartMode.AREA)
    private val selectedBucketIndex = MutableStateFlow<Int?>(null)

    private val summaryFlow = selectedGranularity.flatMapLatest { granularity ->
        dashboardRepository.observeDashboard(granularity)
    }

    val uiState: StateFlow<DashboardUiState> = combine(
        selectedGranularity,
        selectedChartMode,
        selectedBucketIndex,
        summaryFlow
    ) { granularity, mode, bucketIdx, summary ->
        val safeSelected = when {
            summary.buckets.isEmpty() -> null
            bucketIdx != null -> bucketIdx.coerceIn(0, summary.buckets.lastIndex)
            else -> summary.buckets.lastIndex
        }
        DashboardUiState(
            granularity = granularity,
            chartMode = mode,
            selectedBucketIndex = safeSelected,
            summary = summary,
            isLoading = false
        )
    }.stateIn(
        scope = viewModelScope,
        started = SharingStarted.WhileSubscribed(5_000),
        initialValue = DashboardUiState()
    )

    fun selectGranularity(granularity: DashboardGranularity) {
        if (selectedGranularity.value != granularity) {
            selectedGranularity.value = granularity
            selectedBucketIndex.value = null
        }
    }

    fun selectChartMode(mode: DashboardChartMode) {
        selectedChartMode.value = mode
    }

    fun selectBucket(index: Int?) {
        selectedBucketIndex.value = index
    }
}
