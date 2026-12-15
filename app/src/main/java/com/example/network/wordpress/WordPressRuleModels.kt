package com.example.network.wordpress

import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.network.HttpTransport
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import kotlinx.serialization.Serializable

enum class WordPressRuleSyncDirection(val labelAr: String) {
    PULL_FROM_WORDPRESS("جلب من ووردبريس"),
    PUSH_TO_WORDPRESS("رفع إلى ووردبريس"),
    TWO_WAY_MERGE("مزامنة ثنائية الاتجاه")
}

enum class WordPressRuleMergePolicy(val labelAr: String) {
    REPLACE_LOCAL("استبدال القواعد المحلية بقواعد ووردبريس"),
    MERGE_KEEP_LOCAL("دمج مع إبقاء القواعد المحلية عند التعارض"),
    MERGE_PREFER_REMOTE("دمج مع أولوية قواعد ووردبريس عند التعارض")
}

enum class WordPressSyncAuthMode(val labelAr: String) {
    SMART_ADVISOR_API_KEY("مفتاح Smart Advisor (X-SA-API-Key)"),
    WP_APPLICATION_PASSWORD("كلمة مرور تطبيقات ووردبريس (Basic Auth)")
}

data class WordPressSyncConfig(
    val siteUrl: String = "",
    val endpointPath: String = DEFAULT_RULES_ENDPOINT_PATH,
    val authMode: WordPressSyncAuthMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
    val username: String = "",
    val secretVaultRef: String = SmartAdvisorAuthResolver.DEFAULT_API_KEY_REF,
    val timeoutSeconds: Int = HttpTransport.DEFAULT_TIMEOUT_SECONDS,
    val maxAttempts: Int = HttpTransport.DEFAULT_MAX_ATTEMPTS
) {
    companion object {
        const val DEFAULT_RULES_ENDPOINT_PATH = "/wp-json/smart-advisor/v1/whatsapp/assistant/rules"
        const val WP_APP_PASSWORD_SECRET_REF = "wp_rules_sync_app_password"
    }
}

@Serializable
data class WordPressRuleDto(
    val remoteId: String = "",
    val keyword: String,
    val replyText: String,
    val matchType: String = MatchType.CONTAINS.name,
    val isEnabled: Boolean = true,
    val priority: Int = 0,
    val replyType: String = ReplyRuleEntity.REPLY_TYPE_TEXT,
    val imageUri: String? = null,
    val templateTitle: String? = null,
    val updatedAtMs: Long = 0L
)

data class WordPressRulesRemoteState(
    val ok: Boolean,
    val rules: List<WordPressRuleDto> = emptyList(),
    val revision: Long = 0L,
    val storeName: String = "",
    val updatedAtMs: Long = 0L,
    val statusCode: Int = 200,
    val error: String? = null,
    val errorCode: String? = null,
    val conflict: Boolean = false
)

data class WordPressRuleSyncResult(
    val ok: Boolean,
    val direction: WordPressRuleSyncDirection,
    val statusCode: Int = 200,
    val pulledCount: Int = 0,
    val pushedCount: Int = 0,
    val createdCount: Int = 0,
    val updatedCount: Int = 0,
    val revision: Long = 0L,
    val syncedAtMs: Long = 0L,
    val message: String = "",
    val error: String? = null,
    val conflict: Boolean = false
)

data class WordPressRuleSyncStatus(
    val isSyncing: Boolean = false,
    val configuredSiteUrl: String = "",
    val authMode: WordPressSyncAuthMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
    val lastSyncTimeMs: Long = 0L,
    val lastDirection: WordPressRuleSyncDirection? = null,
    val lastRevision: Long = 0L,
    val remoteRuleCount: Int = 0,
    val lastMessage: String? = null,
    val lastError: String? = null
)
