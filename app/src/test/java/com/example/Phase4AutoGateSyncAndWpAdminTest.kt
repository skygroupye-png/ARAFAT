package com.example

import android.content.Context
import android.content.SharedPreferences
import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ReplyTemplateEntity
import com.example.data.preferences.AiSettingsPrefs
import com.example.data.preferences.AiSettingsState
import com.example.engine.DiagnosticAnomaly
import com.example.engine.ProductMessage
import com.example.engine.ReplyQualityAuditor
import com.example.engine.ReplyQualityGateHelper
import com.example.engine.ResponseType
import com.example.network.HttpTransport
import com.example.network.ai.AIReplyEngine
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.network.smartadvisor.SmartAdvisorResponseParser
import com.example.network.wordpress.WordPressRestClient
import com.example.network.wordpress.WordPressRuleSyncService
import com.example.network.wordpress.WordPressSyncAuthMode
import com.example.network.wordpress.WordPressSyncConfig
import com.example.network.wordpress.WordPressSyncPrefs
import com.example.worker.WordPressAutoSyncCoordinator
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class Phase4AutoGateSyncAndWpAdminTest {

    private class InMemorySharedPreferences : SharedPreferences {
        private val data = linkedMapOf<String, Any?>()

        override fun getAll(): MutableMap<String, *> = data.toMutableMap()
        override fun getString(key: String?, defValue: String?): String? = data[key] as? String ?: defValue
        override fun getStringSet(key: String?, defValues: MutableSet<String>?): MutableSet<String>? =
            @Suppress("UNCHECKED_CAST") (data[key] as? MutableSet<String>) ?: defValues

        override fun getInt(key: String?, defValue: Int): Int = data[key] as? Int ?: defValue
        override fun getLong(key: String?, defValue: Long): Long = data[key] as? Long ?: defValue
        override fun getFloat(key: String?, defValue: Float): Float = data[key] as? Float ?: defValue
        override fun getBoolean(key: String?, defValue: Boolean): Boolean = data[key] as? Boolean ?: defValue
        override fun contains(key: String?): Boolean = data.containsKey(key)
        override fun registerOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) {}
        override fun unregisterOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) {}

        override fun edit(): SharedPreferences.Editor = object : SharedPreferences.Editor {
            private val pending = linkedMapOf<String, Any?>()
            private val removals = linkedSetOf<String>()
            private var clearAll = false

            override fun putString(key: String?, value: String?): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = value
            }

            override fun putStringSet(key: String?, values: MutableSet<String>?): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = values?.toMutableSet()
            }

            override fun putInt(key: String?, value: Int): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = value
            }

            override fun putLong(key: String?, value: Long): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = value
            }

            override fun putFloat(key: String?, value: Float): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = value
            }

            override fun putBoolean(key: String?, value: Boolean): SharedPreferences.Editor = apply {
                if (key != null) pending[key] = value
            }

            override fun remove(key: String?): SharedPreferences.Editor = apply {
                if (key != null) removals.add(key)
            }

            override fun clear(): SharedPreferences.Editor = apply { clearAll = true }

            override fun commit(): Boolean {
                apply()
                return true
            }

            override fun apply() {
                if (clearAll) data.clear()
                removals.forEach { data.remove(it) }
                data.putAll(pending)
            }
        }
    }

    private class RecordingHttpTransport(
        private val responder: (url: String, method: String, body: String?) -> HttpTransport.Result
    ) : HttpTransport() {
        val calls = mutableListOf<Triple<String, String, String?>>()

        override suspend fun execute(
            url: String,
            method: String,
            headers: Map<String, String>,
            body: String?,
            contentType: String,
            maxAttempts: Int,
            timeoutSeconds: Int,
            idempotencyKey: String?
        ): Result {
            calls.add(Triple(url, method, body))
            return responder(url, method, body)
        }
    }

    private class FakeRuleStore(
        initialRules: List<ReplyRuleEntity> = emptyList()
    ) : WordPressRuleSyncService.LocalRuleStore {
        val rules = initialRules.toMutableList()
        private var nextId = (initialRules.maxOfOrNull { it.id } ?: 0L) + 1L

        override suspend fun getAllRules(): List<ReplyRuleEntity> = rules.toList()
        override suspend fun getAllTemplates(): List<ReplyTemplateEntity> = emptyList()
        override suspend fun upsertRule(rule: ReplyRuleEntity) {
            if (rule.id == 0L) {
                rules.add(rule.copy(id = nextId++))
            } else {
                val idx = rules.indexOfFirst { it.id == rule.id }
                if (idx >= 0) rules[idx] = rule else rules.add(rule)
            }
        }

        override suspend fun replaceAllRules(rules: List<ReplyRuleEntity>) {
            this.rules.clear()
            rules.forEach { this.rules.add(it.copy(id = nextId++)) }
        }
    }

    @Test
    fun `AiSettingsPrefs persists and clamps qualityGateEnabled and qualityGateMinScore`() {
        val prefs = AiSettingsPrefs(null, InMemorySharedPreferences())
        assertTrue(prefs.current().qualityGateEnabled)
        assertEquals(55, prefs.current().qualityGateMinScore)

        prefs.save(AiSettingsState(qualityGateEnabled = false, qualityGateMinScore = 95))
        assertFalse(prefs.current().qualityGateEnabled)
        assertEquals(AiSettingsState.MAX_QUALITY_GATE_SCORE, prefs.current().qualityGateMinScore)

        prefs.save(AiSettingsState(qualityGateEnabled = true, qualityGateMinScore = 10))
        assertTrue(prefs.current().qualityGateEnabled)
        assertEquals(AiSettingsState.MIN_QUALITY_GATE_SCORE, prefs.current().qualityGateMinScore)
    }

    @Test
    fun `Quality Gate repairs verified WordPress mismatch deterministically with zero extra LLM calls`() = runBlocking {
        val vault = SecretVault(null, InMemorySharedPreferences())
        val verifiedKnowledge = SmartAdvisorClient.SaKnowledgeResponse(
            ok = true,
            hasVerifiedData = true,
            intent = "product_search",
            categoryUrl = "https://store.example.com/cat/perfumes",
            suggestedReply = "متوفر لدينا عطر عود أصيل بسعر 290 ر.س عبر https://store.example.com/p/oud",
            facts = listOf("عطر عود أصيل بسعر 290 ر.س")
        )
        val parsed = SmartAdvisorResponseParser.ParsedPayload(
            responseType = ResponseType.TEXT_MESSAGE,
            products = listOf(
                ProductMessage(
                    productId = 101L,
                    storeName = "متجر العود",
                    imageUrl = null,
                    productName = "عطر عود أصيل",
                    price = "290",
                    currency = "ر.س",
                    productUrl = "https://store.example.com/p/oud"
                )
            ),
            replyText = verifiedKnowledge.suggestedReply,
            categoryUrl = verifiedKnowledge.categoryUrl
        )
        val badDraft = "شاهد العرض من [هنا](https://fake-hallucinated.example.org/p)"
        val badAnomalies = listOf(
            DiagnosticAnomaly.REPLY_LOOP_DETECTED,
            DiagnosticAnomaly.REPLY_QUESTION_MISMATCH
        )
        val initialReport = ReplyQualityAuditor.audit(
            replyText = badDraft,
            saIntent = "product_search",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = verifiedKnowledge,
            parsedPayload = parsed,
            recentAssistantReplies = listOf(badDraft),
            anomalies = badAnomalies
        )
        assertTrue(initialReport.score < 55)

        var aiCalls = 0
        val gateResult = ReplyQualityGateHelper.evaluateAndRefineIfNeeded(
            initialReplyText = badDraft,
            initialReport = initialReport,
            aiSettings = AiSettingsState(qualityGateEnabled = true, qualityGateMinScore = 65),
            userMessage = "بكم عطر العود؟",
            saIntent = "product_search",
            verifiedStoreDataUsed = true,
            verifiedKnowledge = verifiedKnowledge,
            parsedPayload = parsed,
            webhookDataSnippet = "",
            verifiedDataSnippet = "عطر عود أصيل بسعر 290 ر.س",
            recentTurns = listOf(AIReplyEngine.ChatTurn("assistant", badDraft)),
            initialAnomalies = badAnomalies,
            containsEphemeralLink = false,
            expectedVerifiedDataMissing = false,
            hasMediaAttachment = false,
            secretVault = vault,
            traceId = "trace-qg-wp",
            aiRefiner = {
                aiCalls++
                null
            }
        )

        assertTrue(gateResult.retried)
        assertTrue(gateResult.improved)
        assertEquals(0, aiCalls)
        assertTrue((gateResult.qualityReport?.score ?: 0) >= 80)
        assertTrue(gateResult.replyText.orEmpty().contains("290"))
        assertFalse(gateResult.replyText.orEmpty().contains("fake-hallucinated"))
    }

    @Test
    fun `Quality Gate invokes bounded single AI refinement pass and preserves score monotonicity`() = runBlocking {
        val vault = SecretVault(null, InMemorySharedPreferences())
        val duplicateDraft = "**أهلاً بك** التوصيل متاح لجميع المدن خلال يومين عبر شركة الشحن."
        val initialReport = ReplyQualityAuditor.audit(
            replyText = duplicateDraft,
            recentAssistantReplies = listOf(duplicateDraft),
            anomalies = listOf(DiagnosticAnomaly.REPLY_LOOP_DETECTED)
        )
        assertTrue(initialReport.score < 60)

        var refinerCalls = 0
        val improvedOutcome = ReplyQualityGateHelper.evaluateAndRefineIfNeeded(
            initialReplyText = duplicateDraft,
            initialReport = initialReport,
            aiSettings = AiSettingsState(qualityGateEnabled = true, qualityGateMinScore = 70),
            userMessage = "ما مدة الشحن؟",
            saIntent = "shipping_policy",
            verifiedStoreDataUsed = false,
            verifiedKnowledge = null,
            parsedPayload = null,
            webhookDataSnippet = "",
            verifiedDataSnippet = "",
            recentTurns = listOf(AIReplyEngine.ChatTurn("assistant", duplicateDraft)),
            initialAnomalies = listOf(DiagnosticAnomaly.REPLY_LOOP_DETECTED),
            containsEphemeralLink = false,
            expectedVerifiedDataMissing = false,
            hasMediaAttachment = false,
            secretVault = vault,
            traceId = "trace-qg-ai",
            aiRefiner = {
                refinerCalls++
                AIReplyEngine.CollaborationAiOutcome(
                    decision = AIReplyEngine.AiStructuredDecision(
                        intent = "shipping_policy",
                        confidence = 0.95,
                        reply = "يستغرق التوصيل من 24 إلى 48 ساعة عمل، ويسعدنا تأكيد طلبك الآن."
                    ),
                    primaryEngineLabel = "NewAPI",
                    activeEngineLabel = "NewAPI",
                    switchedToFallback = false
                )
            }
        )

        assertEquals(1, refinerCalls)
        assertTrue(improvedOutcome.retried)
        assertTrue(improvedOutcome.improved)
        assertTrue((improvedOutcome.qualityReport?.score ?: 0) > initialReport.score)
        assertTrue(improvedOutcome.qualityReport?.autoRepairsApplied?.any { it.contains("بوابة الجودة") } == true)

        // When gate is disabled or ephemeral link is present, zero retries occur
        var disabledCalls = 0
        val skipped = ReplyQualityGateHelper.evaluateAndRefineIfNeeded(
            initialReplyText = duplicateDraft,
            initialReport = initialReport,
            aiSettings = AiSettingsState(qualityGateEnabled = false, qualityGateMinScore = 70),
            userMessage = "ما مدة الشحن؟",
            saIntent = "shipping_policy",
            verifiedStoreDataUsed = false,
            verifiedKnowledge = null,
            parsedPayload = null,
            webhookDataSnippet = "",
            verifiedDataSnippet = "",
            recentTurns = listOf(AIReplyEngine.ChatTurn("assistant", duplicateDraft)),
            initialAnomalies = listOf(DiagnosticAnomaly.REPLY_LOOP_DETECTED),
            containsEphemeralLink = false,
            expectedVerifiedDataMissing = false,
            hasMediaAttachment = false,
            secretVault = vault,
            traceId = "trace-qg-off",
            aiRefiner = {
                disabledCalls++
                null
            }
        )
        assertEquals(0, disabledCalls)
        assertFalse(skipped.retried)
        assertEquals(duplicateDraft, skipped.replyText)
    }

    @Test
    fun `WordPressSyncPrefs persists WorkManager auto-sync settings cleanly`() {
        val syncPrefs = WordPressSyncPrefs(null, InMemorySharedPreferences())
        assertFalse(syncPrefs.autoSyncEnabled)
        assertEquals(12, syncPrefs.autoSyncIntervalHours)

        syncPrefs.autoSyncEnabled = true
        syncPrefs.autoSyncIntervalHours = 48 // clamped to 24
        syncPrefs.recordAutoSyncOutcome(123456L, "تمت المزامنة")

        assertTrue(syncPrefs.autoSyncEnabled)
        assertEquals(24, syncPrefs.autoSyncIntervalHours)
        assertEquals(123456L, syncPrefs.lastAutoSyncAttemptMs)
        assertEquals("تمت المزامنة", syncPrefs.lastAutoSyncStatus)
    }

    @Test
    fun `WordPressAutoSyncCoordinator syncs bidirectional rules and quality telemetry when enabled`() = runBlocking {
        val syncPrefs = WordPressSyncPrefs(null, InMemorySharedPreferences()).apply {
            autoSyncEnabled = false
            autoSyncIntervalHours = 6
        }
        val localStore = FakeRuleStore(
            initialRules = listOf(
                ReplyRuleEntity(
                    id = 1L,
                    keyword = "الضمان",
                    replyText = "الضمان شامل لمدة عامين",
                    matchType = MatchType.CONTAINS,
                    isEnabled = true,
                    createdAt = 2_000L
                )
            )
        )
        val transport = RecordingHttpTransport { url, method, _ ->
            when {
                url.endsWith("/whatsapp/assistant/rules") && method == "GET" -> HttpTransport.Result.Success(
                    """{"ok":true,"revision":4,"rules":[{"remote_id":"r_wp_1","keyword":"الشحن","reply_text":"التوصيل خلال 48 ساعة","match_type":"CONTAINS","is_enabled":true,"priority":2,"updated_at":1500}]}""",
                    200,
                    12L
                )
                url.endsWith("/whatsapp/assistant/rules") && method == "POST" -> HttpTransport.Result.Success(
                    """{"ok":true,"revision":5,"rules":[]}""",
                    200,
                    14L
                )
                url.endsWith("/whatsapp/assistant/quality-telemetry") && method == "POST" -> HttpTransport.Result.Success(
                    """{"ok":true,"telemetry":{"avg_quality_score":95}}""",
                    200,
                    11L
                )
                else -> HttpTransport.Result.Failure("Unexpected $method $url", 404, 5L)
            }
        }
        val wpConfig = WordPressSyncConfig(
            siteUrl = "https://store.example.com",
            authMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
            secretVaultRef = "sa_key"
        )
        val restClient = WordPressRestClient(
            transport = transport,
            vault = null,
            secretLookup = { "secret-token-123" },
            defaultConfigProvider = { wpConfig }
        )
        val ruleSyncService = WordPressRuleSyncService(
            restClient = restClient,
            localRuleStore = localStore,
            syncPrefs = syncPrefs,
            secretWriter = { _, _ -> },
            defaultConfigReader = { wpConfig },
            clockMs = { 5_000L }
        )
        val saClient = SmartAdvisorClient(
            transport = transport,
            baseUrlProvider = { "https://store.example.com/wp-json/smart-advisor/v1/whatsapp/reply" },
            apiKeyRefProvider = { "sa_key" },
            vault = null,
            secretLookup = { "secret-token-123" }
        )
        val coordinator = WordPressAutoSyncCoordinator(
            syncPrefs = syncPrefs,
            ruleSyncService = ruleSyncService,
            smartAdvisorClient = saClient,
            statisticsRepository = null,
            workManager = null,
            clockMs = { 5_000L },
            appVersion = "1.4.0"
        )

        // Disabled -> skips network calls cleanly
        val disabledOutcome = coordinator.runScheduledSync()
        assertTrue(disabledOutcome.skipped)
        assertTrue(transport.calls.isEmpty())

        // Enabled -> runs bidirectional rules sync + pushes quality telemetry
        syncPrefs.autoSyncEnabled = true
        val activeOutcome = coordinator.runScheduledSync()
        assertTrue(activeOutcome.ok)
        assertFalse(activeOutcome.skipped)
        assertFalse(activeOutcome.shouldRetry)
        assertTrue(activeOutcome.telemetrySynced)
        assertEquals(5L, activeOutcome.rulesResult?.revision)
        assertTrue(localStore.rules.any { it.keyword == "الشحن" })
        assertTrue(transport.calls.any { it.first.endsWith("/whatsapp/assistant/quality-telemetry") && it.second == "POST" })
        assertTrue(syncPrefs.lastAutoSyncStatus.orEmpty().contains("تمت مزامنة القواعد"))
    }
}
