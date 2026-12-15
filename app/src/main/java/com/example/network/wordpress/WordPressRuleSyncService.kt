package com.example.network.wordpress

import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ReplyTemplateEntity
import com.example.data.repository.AutoMateRepository
import com.example.network.security.SecretVault
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import java.security.MessageDigest
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Service layer orchestrating synchronization of auto-reply rules between local Room storage
 * and a WordPress site via WordPress REST API.
 */
@Singleton
class WordPressRuleSyncService internal constructor(
    private val restClient: WordPressRestClient,
    private val localRuleStore: LocalRuleStore,
    private val syncPrefs: WordPressSyncPrefs?,
    private val secretWriter: (String, String) -> Unit,
    private val defaultConfigReader: () -> WordPressSyncConfig,
    private val clockMs: () -> Long = { System.currentTimeMillis() }
) {
    interface LocalRuleStore {
        suspend fun getAllRules(): List<ReplyRuleEntity>
        suspend fun getAllTemplates(): List<ReplyTemplateEntity>
        suspend fun upsertRule(rule: ReplyRuleEntity)
        suspend fun replaceAllRules(rules: List<ReplyRuleEntity>)
    }

    private class RepositoryLocalRuleStore(
        private val repository: AutoMateRepository
    ) : LocalRuleStore {
        override suspend fun getAllRules(): List<ReplyRuleEntity> = repository.getAllRulesOnce()
        override suspend fun getAllTemplates(): List<ReplyTemplateEntity> = repository.getAllTemplatesOnce()
        override suspend fun upsertRule(rule: ReplyRuleEntity) = repository.upsertRule(rule)
        override suspend fun replaceAllRules(rules: List<ReplyRuleEntity>) = repository.replaceAllRules(rules)
    }

    @Inject
    constructor(
        restClient: WordPressRestClient,
        repository: AutoMateRepository,
        syncPrefs: WordPressSyncPrefs,
        smartAdvisorPrefs: com.example.data.security.SmartAdvisorPrefs,
        vault: SecretVault
    ) : this(
        restClient = restClient,
        localRuleStore = RepositoryLocalRuleStore(repository),
        syncPrefs = syncPrefs,
        secretWriter = { ref, value ->
            if (value.isBlank()) vault.remove(ref) else vault.put(ref, value.trim())
        },
        defaultConfigReader = {
            val siteUrl = syncPrefs.customSiteUrl.ifBlank { smartAdvisorPrefs.baseUrl }
            val mode = syncPrefs.authMode
            val secretRef = when (mode) {
                WordPressSyncAuthMode.SMART_ADVISOR_API_KEY ->
                    com.example.network.smartadvisor.SmartAdvisorAuthResolver.resolveEffectiveKeyRef(
                        vault,
                        smartAdvisorPrefs.apiKeyRef
                    )
                WordPressSyncAuthMode.WP_APPLICATION_PASSWORD ->
                    WordPressSyncConfig.WP_APP_PASSWORD_SECRET_REF
            }
            WordPressSyncConfig(
                siteUrl = siteUrl,
                endpointPath = syncPrefs.endpointPath,
                authMode = mode,
                username = syncPrefs.wpUsername,
                secretVaultRef = secretRef,
                timeoutSeconds = smartAdvisorPrefs.timeoutSeconds,
                maxAttempts = smartAdvisorPrefs.maxAttempts
            )
        },
        clockMs = { System.currentTimeMillis() }
    )

    private val syncMutex = Mutex()
    private val _syncStatus = MutableStateFlow(loadInitialStatus())
    val syncStatus: StateFlow<WordPressRuleSyncStatus> = _syncStatus.asStateFlow()

    fun currentConfig(): WordPressSyncConfig = defaultConfigReader()

    fun refreshStatus() {
        val cfg = defaultConfigReader()
        _syncStatus.value = _syncStatus.value.copy(
            configuredSiteUrl = cfg.siteUrl,
            authMode = cfg.authMode
        )
    }

    fun updateSyncConfiguration(
        customSiteUrl: String,
        authMode: WordPressSyncAuthMode,
        username: String = "",
        applicationPassword: String = "",
        endpointPath: String = WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH
    ) {
        syncPrefs?.let { prefs ->
            prefs.customSiteUrl = customSiteUrl
            prefs.authMode = authMode
            prefs.wpUsername = username
            prefs.endpointPath = endpointPath
        }
        if (authMode == WordPressSyncAuthMode.WP_APPLICATION_PASSWORD && applicationPassword.isNotBlank()) {
            secretWriter(WordPressSyncConfig.WP_APP_PASSWORD_SECRET_REF, applicationPassword.trim())
        }
        val updatedConfig = defaultConfigReader()
        _syncStatus.value = _syncStatus.value.copy(
            configuredSiteUrl = updatedConfig.siteUrl,
            authMode = updatedConfig.authMode,
            lastError = null
        )
    }

    suspend fun pullRules(
        policy: WordPressRuleMergePolicy = WordPressRuleMergePolicy.MERGE_PREFER_REMOTE,
        config: WordPressSyncConfig? = null
    ): WordPressRuleSyncResult = syncMutex.withLock {
        val effectiveConfig = config ?: defaultConfigReader()
        markSyncStarted(effectiveConfig)

        val remoteState = restClient.fetchRules(effectiveConfig)
        if (!remoteState.ok) {
            return@withLock finishWithFailure(
                direction = WordPressRuleSyncDirection.PULL_FROM_WORDPRESS,
                statusCode = remoteState.statusCode,
                error = remoteState.error ?: "فشل جلب القواعد من موقع ووردبريس",
                conflict = remoteState.conflict,
                config = effectiveConfig
            )
        }

        val existingLocal = localRuleStore.getAllRules()
        val templates = localRuleStore.getAllTemplates()
        val templatesByTitle = templates.associateBy { it.title.trim().lowercase() }
        val existingByCanonicalKey = existingLocal.associateBy { canonicalKey(it.matchType, it.keyword) }

        var createdCount = 0
        var updatedCount = 0

        when (policy) {
            WordPressRuleMergePolicy.REPLACE_LOCAL -> {
                val mapped = remoteState.rules.mapNotNull { dto ->
                    val matchType = parseMatchType(dto.matchType)
                    val existing = existingByCanonicalKey[canonicalKey(matchType, dto.keyword)]
                    toLocalEntity(dto, existing, templatesByTitle)?.copy(id = 0L)
                }
                localRuleStore.replaceAllRules(mapped)
                createdCount = mapped.size
            }
            WordPressRuleMergePolicy.MERGE_KEEP_LOCAL,
            WordPressRuleMergePolicy.MERGE_PREFER_REMOTE -> {
                for (dto in remoteState.rules) {
                    val matchType = parseMatchType(dto.matchType)
                    val existing = existingByCanonicalKey[canonicalKey(matchType, dto.keyword)]
                    if (existing == null) {
                        val newRule = toLocalEntity(dto, null, templatesByTitle) ?: continue
                        localRuleStore.upsertRule(newRule)
                        createdCount++
                    } else if (policy == WordPressRuleMergePolicy.MERGE_PREFER_REMOTE) {
                        val updated = toLocalEntity(dto, existing, templatesByTitle) ?: continue
                        if (!rulesMatchContent(existing, updated)) {
                            localRuleStore.upsertRule(updated)
                            updatedCount++
                        }
                    }
                }
            }
        }

        val now = clockMs()
        val msg = "تم جلب ${remoteState.rules.size} قاعدة من ووردبريس (إضافة $createdCount، تحديث $updatedCount)"
        return@withLock finishWithSuccess(
            WordPressRuleSyncResult(
                ok = true,
                direction = WordPressRuleSyncDirection.PULL_FROM_WORDPRESS,
                statusCode = remoteState.statusCode,
                pulledCount = remoteState.rules.size,
                pushedCount = 0,
                createdCount = createdCount,
                updatedCount = updatedCount,
                revision = remoteState.revision,
                syncedAtMs = now,
                message = msg
            ),
            remoteCount = remoteState.rules.size,
            config = effectiveConfig
        )
    }

    suspend fun pushRules(
        config: WordPressSyncConfig? = null,
        forceOverwrite: Boolean = false
    ): WordPressRuleSyncResult = syncMutex.withLock {
        val effectiveConfig = config ?: defaultConfigReader()
        markSyncStarted(effectiveConfig)

        val localRules = localRuleStore.getAllRules()
        val templatesById = localRuleStore.getAllTemplates().associateBy { it.id }
        val dtos = localRules.mapNotNull { toRemoteDto(it, templatesById) }

        val knownRev = if (forceOverwrite) {
            null
        } else {
            syncPrefs?.lastRevision?.takeIf { it > 0L }
                ?: restClient.fetchRules(effectiveConfig).takeIf { it.ok }?.revision?.takeIf { it > 0L }
        }

        val idempotencyKey = deriveSyncIdempotencyKey("push", knownRev ?: 0L, dtos)
        val pushState = restClient.pushRules(
            rules = dtos,
            expectedRevision = knownRev,
            replaceAll = true,
            idempotencyKey = idempotencyKey,
            config = effectiveConfig
        )

        if (!pushState.ok) {
            if (pushState.conflict && pushState.revision > 0L) {
                syncPrefs?.lastRevision = pushState.revision
            }
            return@withLock finishWithFailure(
                direction = WordPressRuleSyncDirection.PUSH_TO_WORDPRESS,
                statusCode = pushState.statusCode,
                error = pushState.error ?: "فشل رفع القواعد إلى موقع ووردبريس",
                conflict = pushState.conflict,
                config = effectiveConfig
            )
        }

        val now = clockMs()
        val finalCount = pushState.rules.size.takeIf { it > 0 } ?: dtos.size
        val msg = "تم رفع ${dtos.size} قاعدة إلى ووردبريس بنجاح (النسخة ${pushState.revision})"
        return@withLock finishWithSuccess(
            WordPressRuleSyncResult(
                ok = true,
                direction = WordPressRuleSyncDirection.PUSH_TO_WORDPRESS,
                statusCode = pushState.statusCode,
                pulledCount = 0,
                pushedCount = dtos.size,
                revision = pushState.revision,
                syncedAtMs = now,
                message = msg
            ),
            remoteCount = finalCount,
            config = effectiveConfig
        )
    }

    suspend fun syncBidirectional(
        config: WordPressSyncConfig? = null
    ): WordPressRuleSyncResult = syncMutex.withLock {
        val effectiveConfig = config ?: defaultConfigReader()
        markSyncStarted(effectiveConfig)

        var remoteState = restClient.fetchRules(effectiveConfig)
        if (!remoteState.ok) {
            return@withLock finishWithFailure(
                direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
                statusCode = remoteState.statusCode,
                error = remoteState.error ?: "تعذر الاتصال بموقع ووردبريس لجلب القواعد",
                conflict = remoteState.conflict,
                config = effectiveConfig
            )
        }

        var attempt = 0
        while (attempt < 2) {
            val mergeOutcome = executeMergeCycle(remoteState, effectiveConfig)
            if (mergeOutcome.conflictRetryState != null && attempt == 0) {
                remoteState = mergeOutcome.conflictRetryState
                attempt++
                continue
            }
            return@withLock mergeOutcome.result
        }

        return@withLock finishWithFailure(
            direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
            statusCode = 409,
            error = "تعذر إتمام المزامنة بسبب تعارض متزامن في التعديلات",
            conflict = true,
            config = effectiveConfig
        )
    }

    private data class MergeCycleOutcome(
        val result: WordPressRuleSyncResult,
        val conflictRetryState: WordPressRulesRemoteState? = null
    )

    private suspend fun executeMergeCycle(
        remoteState: WordPressRulesRemoteState,
        effectiveConfig: WordPressSyncConfig
    ): MergeCycleOutcome {
        val localRules = localRuleStore.getAllRules()
        val templates = localRuleStore.getAllTemplates()
        val templatesById = templates.associateBy { it.id }
        val templatesByTitle = templates.associateBy { it.title.trim().lowercase() }

        val localByKey = linkedMapOf<String, ReplyRuleEntity>()
        localRules.forEach { rule ->
            localByKey[canonicalKey(rule.matchType, rule.keyword)] = rule
        }

        val remoteByKey = linkedMapOf<String, WordPressRuleDto>()
        remoteState.rules.forEach { dto ->
            val mt = parseMatchType(dto.matchType)
            remoteByKey[canonicalKey(mt, dto.keyword)] = dto
        }

        val allKeys = LinkedHashSet<String>().apply {
            addAll(remoteByKey.keys)
            addAll(localByKey.keys)
        }

        var createdLocal = 0
        var updatedLocal = 0
        val mergedDtos = mutableListOf<WordPressRuleDto>()
        var remoteNeedsPush = false

        for (key in allKeys) {
            val local = localByKey[key]
            val remote = remoteByKey[key]
            when {
                local == null && remote != null -> {
                    val entity = toLocalEntity(remote, null, templatesByTitle)
                    if (entity != null) {
                        localRuleStore.upsertRule(entity)
                        createdLocal++
                    }
                    mergedDtos.add(remote)
                }
                local != null && remote == null -> {
                    toRemoteDto(local, templatesById)?.let {
                        mergedDtos.add(it)
                        remoteNeedsPush = true
                    }
                }
                local != null && remote != null -> {
                    // Conflict when rule exists on both sides: prefer newest timestamp,
                    // defaulting to local if remote carries no timestamp (or equal).
                    val remoteNewer = remote.updatedAtMs > 0L && remote.updatedAtMs > local.createdAt
                    if (remoteNewer) {
                        val updatedEntity = toLocalEntity(remote, local, templatesByTitle)
                        if (updatedEntity != null && !rulesMatchContent(local, updatedEntity)) {
                            localRuleStore.upsertRule(updatedEntity)
                            updatedLocal++
                        }
                        mergedDtos.add(remote)
                    } else {
                        val localDto = toRemoteDto(local, templatesById)
                        if (localDto != null) {
                            mergedDtos.add(localDto)
                            if (!dtoMatchesContent(localDto, remote)) {
                                remoteNeedsPush = true
                            }
                        } else {
                            mergedDtos.add(remote)
                        }
                    }
                }
            }
        }

        var finalRevision = remoteState.revision
        var pushedCount = 0

        if (remoteNeedsPush) {
            val pushKey = deriveSyncIdempotencyKey("merge", remoteState.revision, mergedDtos)
            val pushRes = restClient.pushRules(
                rules = mergedDtos,
                expectedRevision = remoteState.revision.takeIf { it > 0L },
                replaceAll = true,
                idempotencyKey = pushKey,
                config = effectiveConfig
            )
            if (!pushRes.ok) {
                if (pushRes.conflict && pushRes.rules.isNotEmpty()) {
                    return MergeCycleOutcome(
                        result = WordPressRuleSyncResult(
                            ok = false,
                            direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
                            statusCode = 409,
                            conflict = true,
                            error = pushRes.error
                        ),
                        conflictRetryState = pushRes.copy(ok = true, conflict = false, statusCode = 200)
                    )
                }
                return MergeCycleOutcome(
                    result = finishWithFailure(
                        direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
                        statusCode = pushRes.statusCode,
                        error = pushRes.error ?: "فشل إرسال التعديلات المدمجة إلى ووردبريس",
                        conflict = pushRes.conflict,
                        config = effectiveConfig
                    )
                )
            }
            finalRevision = pushRes.revision
            pushedCount = mergedDtos.size
        }

        val now = clockMs()
        val msg = "اكتملت المزامنة الثنائية: جلب ${remoteState.rules.size}، رفع $pushedCount، إضافة محلية $createdLocal، تحديث $updatedLocal"
        return MergeCycleOutcome(
            result = finishWithSuccess(
                WordPressRuleSyncResult(
                    ok = true,
                    direction = WordPressRuleSyncDirection.TWO_WAY_MERGE,
                    statusCode = 200,
                    pulledCount = remoteState.rules.size,
                    pushedCount = pushedCount,
                    createdCount = createdLocal,
                    updatedCount = updatedLocal,
                    revision = finalRevision,
                    syncedAtMs = now,
                    message = msg
                ),
                remoteCount = mergedDtos.size,
                config = effectiveConfig
            )
        )
    }

    internal fun toRemoteDto(
        rule: ReplyRuleEntity,
        templatesById: Map<Long, ReplyTemplateEntity>
    ): WordPressRuleDto? {
        val cleanKeyword = rule.keyword.trim()
        val linkedTemplate = rule.templateId?.let { templatesById[it] }
        val effectiveReply = (linkedTemplate?.body ?: rule.replyText).trim()
        val effectiveReplyType = linkedTemplate?.replyType ?: rule.replyType
        val effectiveImageUri = WordPressRestClient.sanitizeRemoteImageUri(
            linkedTemplate?.imageUri ?: rule.imageUri
        )
        if (cleanKeyword.isEmpty() || (effectiveReply.isEmpty() && effectiveImageUri == null)) {
            return null
        }
        return WordPressRuleDto(
            remoteId = deriveRemoteId(rule.matchType, cleanKeyword),
            keyword = cleanKeyword,
            replyText = effectiveReply,
            matchType = rule.matchType.name,
            isEnabled = rule.isEnabled,
            priority = rule.priority,
            replyType = effectiveReplyType,
            imageUri = effectiveImageUri,
            templateTitle = linkedTemplate?.title?.trim()?.takeIf { it.isNotEmpty() },
            updatedAtMs = rule.createdAt
        )
    }

    internal fun toLocalEntity(
        dto: WordPressRuleDto,
        existingRule: ReplyRuleEntity?,
        templatesByTitle: Map<String, ReplyTemplateEntity>
    ): ReplyRuleEntity? {
        val cleanKeyword = dto.keyword.trim()
        val cleanReply = dto.replyText.trim()
        val safeImageUri = WordPressRestClient.sanitizeRemoteImageUri(dto.imageUri)
        if (cleanKeyword.isEmpty() || (cleanReply.isEmpty() && safeImageUri == null)) {
            return null
        }

        val matchType = parseMatchType(dto.matchType)
        val replyType = WordPressRestClient.normalizeReplyType(dto.replyType)
        val linkedTemplate = dto.templateTitle?.trim()?.lowercase()?.let { templatesByTitle[it] }

        return ReplyRuleEntity(
            id = existingRule?.id ?: 0L,
            keyword = cleanKeyword,
            replyText = cleanReply,
            matchType = matchType,
            isEnabled = dto.isEnabled,
            priority = dto.priority.coerceIn(-1000, 10_000),
            hitCount = existingRule?.hitCount ?: 0,
            createdAt = dto.updatedAtMs.takeIf { it > 0L } ?: existingRule?.createdAt ?: clockMs(),
            replyType = replyType,
            imageUri = safeImageUri,
            templateId = linkedTemplate?.id ?: existingRule?.templateId
        )
    }

    private fun markSyncStarted(config: WordPressSyncConfig) {
        _syncStatus.value = _syncStatus.value.copy(
            isSyncing = true,
            configuredSiteUrl = config.siteUrl,
            authMode = config.authMode,
            lastError = null
        )
    }

    private fun finishWithSuccess(
        result: WordPressRuleSyncResult,
        remoteCount: Int,
        config: WordPressSyncConfig
    ): WordPressRuleSyncResult {
        syncPrefs?.recordSyncMetadata(
            direction = result.direction,
            revision = result.revision,
            remoteCount = remoteCount,
            syncedAtMs = result.syncedAtMs,
            message = result.message
        )
        _syncStatus.value = WordPressRuleSyncStatus(
            isSyncing = false,
            configuredSiteUrl = config.siteUrl,
            authMode = config.authMode,
            lastSyncTimeMs = result.syncedAtMs,
            lastDirection = result.direction,
            lastRevision = result.revision,
            remoteRuleCount = remoteCount,
            lastMessage = result.message,
            lastError = null
        )
        return result
    }

    private fun finishWithFailure(
        direction: WordPressRuleSyncDirection,
        statusCode: Int,
        error: String,
        conflict: Boolean,
        config: WordPressSyncConfig
    ): WordPressRuleSyncResult {
        _syncStatus.value = _syncStatus.value.copy(
            isSyncing = false,
            configuredSiteUrl = config.siteUrl,
            authMode = config.authMode,
            lastDirection = direction,
            lastError = error
        )
        return WordPressRuleSyncResult(
            ok = false,
            direction = direction,
            statusCode = statusCode,
            error = error,
            conflict = conflict,
            syncedAtMs = clockMs()
        )
    }

    private fun loadInitialStatus(): WordPressRuleSyncStatus {
        val cfg = runCatching { defaultConfigReader() }.getOrDefault(WordPressSyncConfig())
        return WordPressRuleSyncStatus(
            isSyncing = false,
            configuredSiteUrl = cfg.siteUrl,
            authMode = cfg.authMode,
            lastSyncTimeMs = syncPrefs?.lastSyncTimeMs ?: 0L,
            lastDirection = syncPrefs?.lastDirection,
            lastRevision = syncPrefs?.lastRevision ?: 0L,
            remoteRuleCount = syncPrefs?.remoteRuleCount ?: 0,
            lastMessage = syncPrefs?.lastMessage,
            lastError = null
        )
    }

    private fun rulesMatchContent(a: ReplyRuleEntity, b: ReplyRuleEntity): Boolean {
        return a.keyword.trim() == b.keyword.trim() &&
            a.replyText.trim() == b.replyText.trim() &&
            a.matchType == b.matchType &&
            a.isEnabled == b.isEnabled &&
            a.priority == b.priority &&
            a.replyType == b.replyType &&
            a.imageUri == b.imageUri &&
            a.templateId == b.templateId
    }

    private fun dtoMatchesContent(a: WordPressRuleDto, b: WordPressRuleDto): Boolean {
        return a.keyword.trim() == b.keyword.trim() &&
            a.replyText.trim() == b.replyText.trim() &&
            a.matchType == b.matchType &&
            a.isEnabled == b.isEnabled &&
            a.priority == b.priority &&
            a.replyType == b.replyType &&
            a.imageUri == b.imageUri
    }

    companion object {
        fun canonicalKey(matchType: MatchType, keyword: String): String =
            "${matchType.name}|${keyword.trim().lowercase()}"

        fun deriveRemoteId(matchType: MatchType, keyword: String): String {
            val raw = canonicalKey(matchType, keyword)
            val digest = MessageDigest.getInstance("SHA-256")
                .digest(raw.toByteArray(Charsets.UTF_8))
                .joinToString("") { "%02x".format(it) }
                .take(16)
            return "rule_$digest"
        }

        internal fun parseMatchType(raw: String): MatchType {
            val upper = raw.trim().uppercase()
            return MatchType.entries.firstOrNull { it.name == upper } ?: MatchType.CONTAINS
        }

        internal fun deriveSyncIdempotencyKey(
            op: String,
            revision: Long,
            dtos: List<WordPressRuleDto>
        ): String {
            val signature = dtos.joinToString(";") {
                "${it.matchType}:${it.keyword}:${it.replyText}:${it.isEnabled}:${it.priority}"
            }
            val digest = MessageDigest.getInstance("SHA-256")
                .digest("$op|$revision|$signature".toByteArray(Charsets.UTF_8))
                .joinToString("") { "%02x".format(it) }
                .take(24)
            return "wp_rules_${op}_$digest"
        }
    }
}
