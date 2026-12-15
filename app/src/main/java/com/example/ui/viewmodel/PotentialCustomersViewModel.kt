package com.example.ui.viewmodel

import android.content.Context
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.data.local.dao.PotentialCustomerDao
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.LeadStatus
import com.example.data.local.entity.PotentialCustomerEntity
import com.example.data.preferences.PurchaseIntentKeywordCategory
import com.example.data.preferences.PurchaseIntentKeywordRule
import com.example.data.preferences.PurchaseIntentKeywordsStore
import com.example.engine.ExternalChatLauncher
import com.example.engine.LaunchChatResult
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

enum class LeadChannelFilter(val labelAr: String) {
    ALL("الكل"),
    WHATSAPP("واتساب"),
    TELEGRAM("تيليجرام")
}

data class PotentialCustomersUiState(
    val allLeads: List<PotentialCustomerEntity> = emptyList(),
    val filteredLeads: List<PotentialCustomerEntity> = emptyList(),
    val channelFilter: LeadChannelFilter = LeadChannelFilter.ALL,
    val statusFilter: LeadStatus? = null,
    val searchQuery: String = "",
    val keywords: List<PurchaseIntentKeywordRule> = PurchaseIntentKeywordsStore.defaultKeywordRules(),
    val feedbackMessage: String? = null
) {
    val totalCount: Int get() = allLeads.size
    val whatsAppCount: Int get() = allLeads.count { it.effectiveChannel() == LeadChannel.WHATSAPP }
    val telegramCount: Int get() = allLeads.count { it.effectiveChannel() == LeadChannel.TELEGRAM }
    val newLeadsCount: Int get() = allLeads.count { it.effectiveStatus() == LeadStatus.NEW }
}

@HiltViewModel
class PotentialCustomersViewModel @Inject constructor(
    private val dao: PotentialCustomerDao,
    private val keywordsStore: PurchaseIntentKeywordsStore
) : ViewModel() {

    private val channelFilter = MutableStateFlow(LeadChannelFilter.ALL)
    private val statusFilter = MutableStateFlow<LeadStatus?>(null)
    private val searchQuery = MutableStateFlow("")
    private val feedbackMessage = MutableStateFlow<String?>(null)

    private val filtersFlow = combine(channelFilter, statusFilter, searchQuery) { ch, st, q ->
        Triple(ch, st, q)
    }

    val uiState: StateFlow<PotentialCustomersUiState> = combine(
        dao.observeAllOrderedByActivity(),
        keywordsStore.keywordsFlow,
        filtersFlow,
        feedbackMessage
    ) { leads, keywords, (chFilter, stFilter, query), feedback ->
        val cleanQuery = query.trim()
        val filtered = leads.filter { lead ->
            val matchesChannel = when (chFilter) {
                LeadChannelFilter.ALL -> true
                LeadChannelFilter.WHATSAPP -> lead.effectiveChannel() == LeadChannel.WHATSAPP
                LeadChannelFilter.TELEGRAM -> lead.effectiveChannel() == LeadChannel.TELEGRAM
            }
            val matchesStatus = stFilter == null || lead.effectiveStatus() == stFilter
            val matchesSearch = if (cleanQuery.isEmpty()) {
                true
            } else {
                lead.displayName().contains(cleanQuery, ignoreCase = true) ||
                    lead.phoneNumber.contains(cleanQuery, ignoreCase = true) ||
                    lead.telegramUsername.contains(cleanQuery, ignoreCase = true) ||
                    lead.telegramUserId.contains(cleanQuery, ignoreCase = true) ||
                    lead.telegramChatId.contains(cleanQuery, ignoreCase = true) ||
                    lead.lastIntentMessage.contains(cleanQuery, ignoreCase = true) ||
                    lead.matchedKeywordsList().any { it.contains(cleanQuery, ignoreCase = true) }
            }
            matchesChannel && matchesStatus && matchesSearch
        }
        PotentialCustomersUiState(
            allLeads = leads,
            filteredLeads = filtered,
            channelFilter = chFilter,
            statusFilter = stFilter,
            searchQuery = query,
            keywords = keywords,
            feedbackMessage = feedback
        )
    }.stateIn(
        scope = viewModelScope,
        started = SharingStarted.WhileSubscribed(5_000L),
        initialValue = PotentialCustomersUiState()
    )

    fun setChannelFilter(filter: LeadChannelFilter) {
        channelFilter.value = filter
    }

    fun setStatusFilter(status: LeadStatus?) {
        statusFilter.value = status
    }

    fun setSearchQuery(query: String) {
        searchQuery.value = query
    }

    fun updateLeadStatus(leadKey: String, status: LeadStatus) {
        viewModelScope.launch {
            dao.updateStatus(
                leadKey = leadKey,
                status = status.name,
                updatedAt = System.currentTimeMillis()
            )
            feedbackMessage.value = "تم تحديث حالة العميل إلى «${status.labelAr}»"
        }
    }

    fun deleteLead(leadKey: String) {
        viewModelScope.launch {
            dao.deleteByLeadKey(leadKey)
            feedbackMessage.value = "تم حذف العميل من قائمة العملاء المحتملين"
        }
    }

    fun openOriginalChat(context: Context, lead: PotentialCustomerEntity) {
        when (val result = ExternalChatLauncher.openOriginalChat(context, lead)) {
            is LaunchChatResult.Success -> Unit
            is LaunchChatResult.Error -> {
                feedbackMessage.value = result.messageAr
            }
        }
    }

    fun addKeyword(phrase: String, category: PurchaseIntentKeywordCategory) {
        viewModelScope.launch {
            keywordsStore.addKeyword(phrase, category)
                .onSuccess { feedbackMessage.value = "تمت إضافة عبارة «${it.phrase}»" }
                .onFailure { feedbackMessage.value = it.message ?: "تعذر إضافة العبارة" }
        }
    }

    fun updateKeyword(
        id: String,
        phrase: String,
        category: PurchaseIntentKeywordCategory,
        isEnabled: Boolean
    ) {
        viewModelScope.launch {
            keywordsStore.updateKeyword(id, phrase, category, isEnabled)
                .onSuccess { feedbackMessage.value = "تم تحديث العبارة بنجاح" }
                .onFailure { feedbackMessage.value = it.message ?: "تعذر تحديث العبارة" }
        }
    }

    fun toggleKeyword(id: String, enabled: Boolean) {
        viewModelScope.launch {
            keywordsStore.toggleKeyword(id, enabled)
        }
    }

    fun deleteKeyword(id: String) {
        viewModelScope.launch {
            keywordsStore.deleteKeyword(id)
            feedbackMessage.value = "تم حذف العبارة من قائمة الكلمات"
        }
    }

    fun resetDefaultKeywords() {
        viewModelScope.launch {
            keywordsStore.resetDefaults()
            feedbackMessage.value = "تمت استعادة الكلمات الافتراضية"
        }
    }

    fun consumeFeedbackMessage() {
        feedbackMessage.value = null
    }
}
