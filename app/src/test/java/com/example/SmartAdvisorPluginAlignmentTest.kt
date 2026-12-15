package com.example

import android.content.Context
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.core.app.ApplicationProvider
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.ResponseType
import com.example.engine.SmartCollaborationCoordinator
import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.smartadvisor.SmartAdvisorClient
import com.example.ui.screens.SaSettingsScreen
import com.example.ui.theme.AutoMateTheme
import com.example.ui.viewmodel.SaSettingsViewModel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class SmartAdvisorPluginAlignmentTest {

    @get:Rule
    val composeRule = createComposeRule()

    private class RecordingTransport(
        private val responder: (url: String, method: String, body: String?) -> HttpTransport.Result
    ) : HttpTransport() {
        val requests = mutableListOf<Triple<String, String, String?>>()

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
            requests.add(Triple(url, method, body))
            return responder(url, method, body)
        }
    }

    private fun createVaultAndPrefs(): Pair<SecretVault, SmartAdvisorPrefs> {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val rawPrefs = context.getSharedPreferences("sa_align_test_${System.nanoTime()}", Context.MODE_PRIVATE)
        val vault = SecretVault(context, rawPrefs)
        val saPrefs = SmartAdvisorPrefs(context, rawPrefs, false)
        vault.put(SaSettingsViewModel.SA_API_KEY_REF, "test-secret-api-key")
        saPrefs.saveCredentials(
            baseUrl = "https://store.example.com",
            apiKeyRef = SaSettingsViewModel.SA_API_KEY_REF,
            enabled = true
        )
        return vault to saPrefs
    }

    @Test
    fun `fetchCapabilities parses skills domains account_actions_detail memory_contract and 403 disabled`() {
        runBlocking {
        val (vault, prefs) = createVaultAndPrefs()
        val fullClient = SmartAdvisorClient(
            transport = RecordingTransport { _, _, _ ->
                HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "integration": "automate_smart_cooperation",
                          "version": "7.0.1",
                          "qtm_api_version": "1.1",
                          "store_name": "متجر افتح يا سمسم",
                          "conversation_owner": "automate_ai",
                          "live_history_storage": false,
                          "knowledge": true,
                          "memory": true,
                          "account_actions": true,
                          "consent_required": true,
                          "rules_sync": true,
                          "rules_count": 4,
                          "rules_revision": 9,
                          "active_context_sync": true,
                          "reply_quality_grounding": true,
                          "quality_telemetry": true,
                          "structured_questions": true,
                          "account_actions_detail": {
                            "registration": true,
                            "magic_login": false
                          },
                          "supported_domains": ["general", "perfumes", "skincare"],
                          "skills": {
                            "product_search": true,
                            "offers_discounts": false,
                            "store_policies": true,
                            "store_location": false,
                            "customer_projects": true
                          },
                          "memory_contract": {
                            "summary_only": true,
                            "multi_domain": true,
                            "keyed_by": "customer_key",
                            "max_bytes": 8192,
                            "requires_customer_consent": true
                          }
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 12L
                )
            },
            prefs = prefs,
            vault = vault
        )

        val caps = fullClient.fetchCapabilities(forceRefresh = true)
        assertFalse(caps.integrationDisabled)
        assertEquals("automate_smart_cooperation", caps.integrationName)
        assertEquals("7.0.1", caps.pluginVersion)
        assertEquals("automate_ai", caps.conversationOwner)
        assertFalse(caps.liveHistoryStorage)
        assertTrue(caps.accountActionsDetail.registration)
        assertFalse(caps.accountActionsDetail.magicLogin)
        assertEquals(listOf("general", "perfumes", "skincare"), caps.supportedDomains)
        assertTrue(caps.skills.productSearch)
        assertFalse(caps.skills.offersDiscounts)
        assertTrue(caps.skills.storePolicies)
        assertFalse(caps.skills.storeLocation)
        assertTrue(caps.memoryContract.summaryOnly)
        assertTrue(caps.memoryContract.multiDomain)
        assertEquals(8192, caps.memoryContract.maxBytes)

        val disabledClient = SmartAdvisorClient(
            transport = RecordingTransport { _, _, _ ->
                HttpTransport.Result.Failure(
                    error = "HTTP 403",
                    code = 403,
                    ms = 5L,
                    kind = HttpTransport.FailureKind.NON_RETRYABLE,
                    retryable = false
                )
            },
            prefs = prefs,
            vault = vault
        )
        val disabledCaps = disabledClient.fetchCapabilities(forceRefresh = true)
        assertTrue(disabledCaps.integrationDisabled)
        assertFalse(disabledCaps.knowledgeEnabled)
        assertFalse(disabledCaps.memoryEnabled)
        assertFalse(disabledCaps.accountActionsEnabled)
        }
    }

    @Test
    fun `memory endpoints send domain and delete action and parse multi-domain buckets`() {
        runBlocking {
        val (vault, prefs) = createVaultAndPrefs()
        val transport = RecordingTransport { _, _, body ->
            val req = Json.parseToJsonElement(body!!).jsonObject
            val action = req["action"]?.jsonPrimitive?.content
            when (action) {
                "get" -> HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "domain": "perfumes",
                          "revision": 3,
                          "memory": {
                            "summary": "يفضل العطور الخشبية",
                            "preferences": ["عود"],
                            "interests": ["عطور شتوية"],
                            "constraints": ["بدون مسك قوي"],
                            "confirmed": true,
                            "domains": {
                              "perfumes": {
                                "summary": "يفضل العطور الخشبية",
                                "preferences": ["عود"],
                                "interests": ["عطور شتوية"],
                                "constraints": ["بدون مسك قوي"],
                                "updated_at": "2026-12-05T10:00:00Z"
                              }
                            }
                          }
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 10L
                )
                "delete" -> HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "deleted": true,
                          "domain": "perfumes",
                          "revision": 4,
                          "memory": null
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 10L
                )
                else -> HttpTransport.Result.Success(
                    body = """{"ok": true, "revision": 5}""",
                    code = 200,
                    ms = 10L
                )
            }
        }
        val client = SmartAdvisorClient(transport = transport, prefs = prefs, vault = vault)

        val getRes = client.getCustomerMemory(customerKey = "cust_1", domain = "perfumes")
        assertTrue(getRes.ok)
        assertEquals(3L, getRes.revision)
        val bucket = getRes.memory?.domains?.get("perfumes")
        assertNotNull(bucket)
        assertEquals("يفضل العطور الخشبية", bucket?.summary)
        assertEquals(listOf("عود"), bucket?.preferences)

        val saveRes = client.saveCustomerMemory(
            customerKey = "cust_1",
            eventId = "evt_1",
            revision = 4L,
            memory = SmartAdvisorClient.SaMemoryPayload(summary = "عطر فانيليا", confirmed = true),
            consentConfirmed = true,
            domain = "perfumes"
        )
        assertTrue(saveRes.ok)
        val saveReqJson = Json.parseToJsonElement(transport.requests[1].third!!).jsonObject
        assertEquals("perfumes", saveReqJson["domain"]?.jsonPrimitive?.content)

        val delRes = client.deleteCustomerMemory(customerKey = "cust_1", domain = "perfumes")
        assertTrue(delRes.ok)
        assertTrue(delRes.deleted)
        assertEquals("perfumes", delRes.domain)
        val delReqJson = Json.parseToJsonElement(transport.requests[2].third!!).jsonObject
        assertEquals("delete", delReqJson["action"]?.jsonPrimitive?.content)
        assertEquals("perfumes", delReqJson["domain"]?.jsonPrimitive?.content)
        }
    }

    @Test
    fun `queryKnowledge parses availability alternatives recommendation reason and feeds coordinator snippet`() {
        runBlocking {
        val (vault, prefs) = createVaultAndPrefs()
        val client = SmartAdvisorClient(
            transport = RecordingTransport { _, _, _ ->
                HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "intent": "product_search",
                          "has_verified_data": true,
                          "store_name": "متجر العناية",
                          "product_not_found": true,
                          "product_found": true,
                          "product_availability": "out_of_stock",
                          "requested_product_name": "كريم ترطيب بلس",
                          "search_stage": "category_alternatives",
                          "recommendation_reason": "ترطيب مكثف مشابه وبنفس الفئة السعرية",
                          "medical_safety_applied": true,
                          "clarifying_question": "هل بشرتك جافة أم حساسة؟",
                          "category_url": "https://store.example.com/cat/skincare",
                          "items": [],
                          "alternatives_count": 2,
                          "alternatives": [
                            {
                              "id": 201,
                              "name": "كريم هيالورونيك",
                              "price": "120 ر.س",
                              "url": "https://store.example.com/p/201",
                              "is_alternative": true,
                              "alternative_reasons": ["ترطيب عميق"]
                            },
                            {
                              "id": 202,
                              "name": "لوشن سيراميد",
                              "price": "135 ر.س",
                              "url": "https://store.example.com/p/202",
                              "is_alternative": true,
                              "alternative_reasons": ["مناسب للبشرة الحساسة"]
                            }
                          ]
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 14L
                )
            },
            prefs = prefs,
            vault = vault
        )

        val res = client.queryKnowledge(query = "كريم ترطيب بلس", intent = "product_search")
        assertTrue(res.ok)
        assertEquals(true, res.productFound)
        assertEquals("out_of_stock", res.productAvailability)
        assertEquals(2, res.alternativesCount)
        assertTrue(res.medicalSafetyApplied)
        assertEquals("category_alternatives", res.searchStage)
        assertEquals("هل بشرتك جافة أم حساسة؟", res.clarifyingQuestion)

        val parsed = res.toParsedPayload()
        assertEquals(ResponseType.PRODUCT_LIST, parsed.responseType)
        assertEquals(2, parsed.products.size)

        val snippet = SmartCollaborationCoordinator.formatVerifiedKnowledgeSnippet(res)
        assertTrue(snippet.contains("out_of_stock"))
        assertTrue(snippet.contains("سلامة طبية"))
        assertTrue(snippet.contains("ترطيب مكثف مشابه"))
        assertTrue(snippet.contains("هل بشرتك جافة أم حساسة؟"))
        assertTrue(snippet.contains("كريم هيالورونيك"))
        }
    }

    @Test
    fun `SmartCollaborationCoordinator gates knowledge skills and account sub-actions from plugin capabilities`() {
        val caps = SmartAdvisorClient.SaCapabilities(
            knowledgeEnabled = true,
            accountActionsEnabled = true,
            fetchedAtMs = 1000L,
            accountActionsDetail = SmartAdvisorClient.SaAccountActionsDetail(
                registration = true,
                magicLogin = false
            ),
            skills = SmartAdvisorClient.SaCapabilitiesSkills(
                productSearch = true,
                offersDiscounts = false,
                storePolicies = false,
                storeLocation = true
            )
        )

        assertTrue(SmartCollaborationCoordinator.checkKnowledgeSkillAllowed(caps, "product_search"))
        assertFalse(SmartCollaborationCoordinator.checkKnowledgeSkillAllowed(caps, "offers"))
        assertFalse(SmartCollaborationCoordinator.checkKnowledgeSkillAllowed(caps, "returns_policy"))
        assertTrue(SmartCollaborationCoordinator.checkKnowledgeSkillAllowed(caps, "store_location"))
        assertTrue(SmartCollaborationCoordinator.checkAccountActionAllowed(caps, "register"))
        assertFalse(SmartCollaborationCoordinator.checkAccountActionAllowed(caps, "magic_login"))

        // Legacy/unfetched capabilities keep default permissive check without breaking tests
        val unfetched = SmartAdvisorClient.SaCapabilities(knowledgeEnabled = true, fetchedAtMs = 0L)
        assertTrue(SmartCollaborationCoordinator.checkKnowledgeSkillAllowed(unfetched, "offers"))
    }

    @Test
    fun `SaSettingsViewModel syncs appVersion fetches remote telemetry and updates SaSettingsScreen UI`() {
        runBlocking {
        val (vault, prefs) = createVaultAndPrefs()
        val transport = RecordingTransport { url, method, _ ->
            when {
                url.endsWith("/capabilities") && method == "GET" -> HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "version": "7.0.1",
                          "qtm_api_version": "1.1",
                          "store_name": "متجر التجربة",
                          "conversation_owner": "automate_ai",
                          "knowledge": true,
                          "memory": true,
                          "account_actions": true,
                          "rules_sync": true,
                          "rules_count": 3,
                          "rules_revision": 7,
                          "active_context_sync": true,
                          "reply_quality_grounding": true,
                          "quality_telemetry": true,
                          "structured_questions": true,
                          "account_actions_detail": {"registration": true, "magic_login": true},
                          "supported_domains": ["general", "perfumes"],
                          "skills": {
                            "product_search": true,
                            "offers_discounts": true,
                            "store_policies": true,
                            "store_location": true,
                            "customer_projects": true
                          }
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 10L
                )
                url.endsWith("/quality-telemetry") && method == "GET" -> HttpTransport.Result.Success(
                    body = """
                        {
                          "ok": true,
                          "telemetry": {
                            "total_messages": 42,
                            "total_replies": 39,
                            "success_rate_percent": 93.0,
                            "duplicates_prevented": 4,
                            "ununderstood_suppressed": 2,
                            "verified_store_replies": 30,
                            "avg_quality_score": 95,
                            "period": "all",
                            "app_version": "1.0",
                            "updated_at": 1733380000000
                          }
                        }
                    """.trimIndent(),
                    code = 200,
                    ms = 10L
                )
                url.endsWith("/quality-telemetry") && method == "POST" -> HttpTransport.Result.Success(
                    body = """{"ok": true, "telemetry": {"updated_at": 1733380005000}}""",
                    code = 200,
                    ms = 10L
                )
                else -> HttpTransport.Result.Success("""{"ok":true}""", 200, 10L)
            }
        }
        val client = SmartAdvisorClient(transport = transport, prefs = prefs, vault = vault)
        val vm = SaSettingsViewModel(prefs = prefs, client = client, vault = vault)

        vm.refreshCapabilities()
        val capsDeadline = System.currentTimeMillis() + 3000L
        while (vm.capabilities.value == null && System.currentTimeMillis() < capsDeadline) {
            Thread.sleep(20L)
        }
        val telDeadline = System.currentTimeMillis() + 3000L
        while (vm.remoteTelemetry.value == null && System.currentTimeMillis() < telDeadline) {
            Thread.sleep(20L)
        }
        assertEquals("7.0.1", vm.capabilities.value?.pluginVersion)
        assertEquals(42, vm.remoteTelemetry.value?.totalMessages)

        vm.syncQualityTelemetry()
        val postDeadline = System.currentTimeMillis() + 3000L
        while (transport.requests.none { it.first.endsWith("/quality-telemetry") && it.second == "POST" } &&
            System.currentTimeMillis() < postDeadline
        ) {
            Thread.sleep(20L)
        }
        val postBody = transport.requests.last { it.first.endsWith("/quality-telemetry") && it.second == "POST" }.third!!
        val postJson = Json.parseToJsonElement(postBody).jsonObject
        assertEquals(BuildConfig.VERSION_NAME, postJson["app_version"]?.jsonPrimitive?.content)

        composeRule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                AutoMateTheme {
                    SaSettingsScreen(onBack = {}, viewModel = vm)
                }
            }
        }
        composeRule.waitForIdle()
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasTestTag("sa_capabilities_card"))
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("sa_plugin_meta_summary").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("sa_skills_flow").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("sa_account_actions_detail_flow").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("sa_supported_domains_flow").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("العطور", substring = true).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag("sa_remote_telemetry_card").performScrollTo().assertIsDisplayed()
        }
    }
}
