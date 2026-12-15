package com.example

import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.local.entity.ReplyTemplateEntity
import com.example.network.HttpTransport
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import com.example.network.wordpress.WordPressRestClient
import com.example.network.wordpress.WordPressRuleDto
import com.example.network.wordpress.WordPressRuleMergePolicy
import com.example.network.wordpress.WordPressRuleSyncDirection
import com.example.network.wordpress.WordPressRuleSyncService
import com.example.network.wordpress.WordPressSyncAuthMode
import com.example.network.wordpress.WordPressSyncConfig
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.Base64

class WordPressRuleSyncTest {

    private data class RecordedCall(
        val url: String,
        val method: String,
        val headers: Map<String, String>,
        val body: String?,
        val idempotencyKey: String?
    )

    private class FakeHttpTransport(
        private val responder: (RecordedCall) -> HttpTransport.Result
    ) : HttpTransport() {
        val calls = mutableListOf<RecordedCall>()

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
            val call = RecordedCall(url, method, headers, body, idempotencyKey)
            calls.add(call)
            return responder(call)
        }
    }

    private class InMemoryRuleStore(
        initialRules: List<ReplyRuleEntity> = emptyList(),
        private val templates: List<ReplyTemplateEntity> = emptyList()
    ) : WordPressRuleSyncService.LocalRuleStore {
        private val rules = initialRules.toMutableList()
        private var nextId = (initialRules.maxOfOrNull { it.id } ?: 0L) + 1L

        override suspend fun getAllRules(): List<ReplyRuleEntity> = rules.toList()

        override suspend fun getAllTemplates(): List<ReplyTemplateEntity> = templates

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
            rules.forEach { rule ->
                this.rules.add(rule.copy(id = nextId++))
            }
        }
    }

    private fun makeClient(
        transport: HttpTransport,
        secrets: Map<String, String> = mapOf("sa_key" to "test_sa_secret_1234", "wp_pass" to "abcd efgh 1234"),
        defaultConfig: WordPressSyncConfig = WordPressSyncConfig(
            siteUrl = "https://store.example.com",
            authMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
            secretVaultRef = "sa_key"
        )
    ): WordPressRestClient {
        return WordPressRestClient(
            transport = transport,
            vault = null,
            secretLookup = { ref -> secrets[ref].orEmpty() },
            defaultConfigProvider = { defaultConfig }
        )
    }

    @Test
    fun `resolveRulesEndpoint normalizes root URL and reply endpoint URL`() {
        val client = makeClient(FakeHttpTransport { HttpTransport.Result.Success("{}", 200, 10L) })

        assertEquals(
            "https://shop.example.com/wp-json/smart-advisor/v1/whatsapp/assistant/rules",
            client.resolveRulesEndpoint("https://shop.example.com/")
        )
        assertEquals(
            "https://shop.example.com/blog/wp-json/smart-advisor/v1/whatsapp/assistant/rules",
            client.resolveRulesEndpoint("https://shop.example.com/blog/wp-json/smart-advisor/v1/whatsapp/reply")
        )
        assertEquals(
            "",
            client.resolveRulesEndpoint("https://shop.example.com", "https://evil.example.net/rules")
        )
    }

    @Test
    fun `security validation blocks insecure http private hosts traversal and unsafe image URIs`() {
        val transport = FakeHttpTransport { HttpTransport.Result.Success("{}", 200, 10L) }
        val client = makeClient(transport)

        assertNotNull(client.validateEndpointUrl("http://shop.example.com/wp-json/smart-advisor/v1/whatsapp/assistant/rules"))
        assertNotNull(client.validateEndpointUrl("https://localhost/wp-json/smart-advisor/v1/whatsapp/assistant/rules"))
        assertNotNull(client.validateEndpointUrl("https://169.254.169.254/latest/meta-data"))
        assertNotNull(client.validateEndpointUrl("https://192.168.1.10/wp-json/smart-advisor/v1/whatsapp/assistant/rules"))
        assertNotNull(client.validateEndpointUrl("https://shop.example.com/wp-json/../admin"))
        assertNull(client.validateEndpointUrl("https://shop.example.com/wp-json/smart-advisor/v1/whatsapp/assistant/rules"))

        runBlocking {
            val blockedPull = client.fetchRules(
                WordPressSyncConfig(siteUrl = "http://shop.example.com", secretVaultRef = "sa_key")
            )
            assertFalse(blockedPull.ok)
            assertEquals("wp_invalid_or_insecure_url", blockedPull.errorCode)

            val blockedDelete = client.deleteRule("../bad")
            assertFalse(blockedDelete.ok)
            assertEquals("wp_invalid_rule_id", blockedDelete.errorCode)
        }
        assertTrue(transport.calls.isEmpty())

        val parsed = client.parseRulesResponse(
            """
            [
              {
                "keyword": "عرض",
                "reply_text": "أهلاً بك",
                "image_uri": "javascript:alert(1)"
              },
              {
                "keyword": "خصم",
                "reply_text": "خصم 20%",
                "image_uri": "https://127.0.0.1/img.png"
              },
              {
                "keyword": "كتالوج",
                "reply_text": "تفضل الكتالوج",
                "image_uri": "https://cdn.example.com/catalog.jpg"
              }
            ]
            """.trimIndent(),
            200
        )
        assertTrue(parsed.ok)
        assertEquals(3, parsed.rules.size)
        assertNull(parsed.rules[0].imageUri)
        assertNull(parsed.rules[1].imageUri)
        assertEquals("https://cdn.example.com/catalog.jpg", parsed.rules[2].imageUri)
    }

    @Test
    fun `auth headers attach Smart Advisor key or WordPress Basic Auth and fail closed when missing`() {
        val client = makeClient(FakeHttpTransport { HttpTransport.Result.Success("{}", 200, 10L) })

        val saHeaders = client.buildAuthHeaders(
            WordPressSyncConfig(
                siteUrl = "https://shop.example.com",
                authMode = WordPressSyncAuthMode.SMART_ADVISOR_API_KEY,
                secretVaultRef = "sa_key"
            )
        )
        assertEquals("test_sa_secret_1234", saHeaders?.get(SmartAdvisorAuthResolver.HEADER_API_KEY))

        val wpHeaders = client.buildAuthHeaders(
            WordPressSyncConfig(
                siteUrl = "https://shop.example.com",
                authMode = WordPressSyncAuthMode.WP_APPLICATION_PASSWORD,
                username = "wpadmin",
                secretVaultRef = "wp_pass"
            )
        )
        val expectedBasic = "Basic " + Base64.getEncoder().encodeToString("wpadmin:abcd efgh 1234".toByteArray(Charsets.UTF_8))
        assertEquals(expectedBasic, wpHeaders?.get("Authorization"))

        val missingHeaders = client.buildAuthHeaders(
            WordPressSyncConfig(
                siteUrl = "https://shop.example.com",
                authMode = WordPressSyncAuthMode.WP_APPLICATION_PASSWORD,
                username = "",
                secretVaultRef = "wp_pass"
            )
        )
        assertNull(missingHeaders)
    }

    @Test
    fun `pullRules merges remote updates preserving local hitCount and handles replace policy`() = runBlocking {
        val localExisting = ReplyRuleEntity(
            id = 10L,
            keyword = "السعر",
            replyText = "الرد القديم",
            matchType = MatchType.CONTAINS,
            isEnabled = true,
            priority = 1,
            hitCount = 42,
            createdAt = 1_700_000_000_000L
        )
        val localOnly = ReplyRuleEntity(
            id = 11L,
            keyword = "ساعات العمل",
            replyText = "من 9 إلى 5",
            matchType = MatchType.EXACT,
            isEnabled = true,
            priority = 3,
            hitCount = 7,
            createdAt = 1_700_000_000_000L
        )
        val store = InMemoryRuleStore(initialRules = listOf(localExisting, localOnly))
        val remotePayload = """
            {
              "ok": true,
              "revision": 5,
              "store_name": "متجر العطور",
              "rules": [
                {
                  "remote_id": "rule_price",
                  "keyword": "السعر",
                  "reply_text": "تبدأ الأسعار من 99 ريال",
                  "match_type": "CONTAINS",
                  "is_enabled": true,
                  "priority": 9,
                  "updated_at": 1700000500
                },
                {
                  "remote_id": "rule_shipping",
                  "keyword": "الشحن",
                  "reply_text": "الشحن مجاني فوق 200 ريال",
                  "match_type": "STARTS_WITH",
                  "is_enabled": true,
                  "priority": 4,
                  "updated_at": 1700000600000
                }
              ]
            }
        """.trimIndent()
        val transport = FakeHttpTransport { HttpTransport.Result.Success(remotePayload, 200, 25L) }
        val client = makeClient(transport)
        val service = WordPressRuleSyncService(
            restClient = client,
            localRuleStore = store,
            syncPrefs = null,
            secretWriter = { _, _ -> },
            defaultConfigReader = {
                WordPressSyncConfig(siteUrl = "https://shop.example.com", secretVaultRef = "sa_key")
            },
            clockMs = { 1_700_001_000_000L }
        )

        val result = service.pullRules(WordPressRuleMergePolicy.MERGE_PREFER_REMOTE)
        assertTrue(result.ok)
        assertEquals(WordPressRuleSyncDirection.PULL_FROM_WORDPRESS, result.direction)
        assertEquals(5L, result.revision)
        assertEquals(1, result.createdCount)
        assertEquals(1, result.updatedCount)

        val afterMerge = store.getAllRules()
        assertEquals(3, afterMerge.size)
        val priceRule = afterMerge.first { it.keyword == "السعر" }
        assertEquals("تبدأ الأسعار من 99 ريال", priceRule.replyText)
        assertEquals(42, priceRule.hitCount)
        assertEquals(9, priceRule.priority)

        val replaceResult = service.pullRules(WordPressRuleMergePolicy.REPLACE_LOCAL)
        assertTrue(replaceResult.ok)
        assertEquals(2, store.getAllRules().size)
    }

    @Test
    fun `pushRules resolves linked template text and sends idempotency key`() = runBlocking {
        val template = ReplyTemplateEntity(
            id = 77L,
            title = "قالب الترحيب",
            category = ReplyTemplateEntity.CATEGORY_WELCOME,
            body = "مرحباً بك في متجرنا المعتمد!",
            replyType = ReplyRuleEntity.REPLY_TYPE_TEXT
        )
        val ruleWithTemplate = ReplyRuleEntity(
            id = 1L,
            keyword = "مرحبا",
            replyText = "نص احتياطي",
            matchType = MatchType.CONTAINS,
            priority = 5,
            templateId = 77L,
            createdAt = 1_700_000_000_000L
        )
        val store = InMemoryRuleStore(initialRules = listOf(ruleWithTemplate), templates = listOf(template))
        val transport = FakeHttpTransport { call ->
            if (call.method == "GET") {
                HttpTransport.Result.Success("""{"ok":true,"revision":2,"rules":[]}""", 200, 12L)
            } else {
                HttpTransport.Result.Success("""{"ok":true,"revision":3,"rules":[]}""", 200, 18L)
            }
        }
        val client = makeClient(transport)
        val service = WordPressRuleSyncService(
            restClient = client,
            localRuleStore = store,
            syncPrefs = null,
            secretWriter = { _, _ -> },
            defaultConfigReader = {
                WordPressSyncConfig(siteUrl = "https://shop.example.com", secretVaultRef = "sa_key")
            }
        )

        val res = service.pushRules()
        assertTrue(res.ok)
        assertEquals(1, res.pushedCount)
        assertEquals(3L, res.revision)

        val postCall = transport.calls.last { it.method == "POST" }
        assertNotNull(postCall.idempotencyKey)
        val sentJson = Json.parseToJsonElement(postCall.body!!).jsonObject
        val sentRule = sentJson["rules"]!!.jsonArray[0].jsonObject
        assertEquals("مرحباً بك في متجرنا المعتمد!", sentRule["reply_text"]!!.jsonPrimitive.content)
        assertEquals("قالب الترحيب", sentRule["template_title"]!!.jsonPrimitive.content)
    }

    @Test
    fun `syncBidirectional merges both sides and retries automatically on 409 conflict`() = runBlocking {
        val localNew = ReplyRuleEntity(
            id = 5L,
            keyword = "الضمان",
            replyText = "ضمان لمدة سنتين",
            matchType = MatchType.CONTAINS,
            priority = 8,
            createdAt = 1_700_000_200_000L
        )
        val store = InMemoryRuleStore(initialRules = listOf(localNew))
        var postAttempt = 0
        val transport = FakeHttpTransport { call ->
            when (call.method) {
                "GET" -> HttpTransport.Result.Success(
                    """
                    {
                      "ok": true,
                      "revision": 10,
                      "rules": [
                        {
                          "remote_id": "wp_r1",
                          "keyword": "الاسترجاع",
                          "reply_text": "الاسترجاع متاح خلال 14 يوماً",
                          "match_type": "CONTAINS",
                          "is_enabled": true,
                          "priority": 6,
                          "updated_at": 1700000100000
                        }
                      ]
                    }
                    """.trimIndent(),
                    200,
                    15L
                )
                "POST" -> {
                    postAttempt++
                    if (postAttempt == 1) {
                        HttpTransport.Result.Conflict(
                            body = """
                            {
                              "ok": false,
                              "conflict": true,
                              "revision": 11,
                              "rules": [
                                {
                                  "remote_id": "wp_r1",
                                  "keyword": "الاسترجاع",
                                  "reply_text": "الاسترجاع متاح خلال 14 يوماً",
                                  "match_type": "CONTAINS",
                                  "is_enabled": true,
                                  "priority": 6,
                                  "updated_at": 1700000100000
                                },
                                {
                                  "remote_id": "wp_r2",
                                  "keyword": "الدفع",
                                  "reply_text": "متاح الدفع عند الاستلام",
                                  "match_type": "EXACT",
                                  "is_enabled": true,
                                  "priority": 5,
                                  "updated_at": 1700000150000
                                }
                              ]
                            }
                            """.trimIndent(),
                            code = 409
                        )
                    } else {
                        HttpTransport.Result.Success("""{"ok":true,"revision":12,"rules":[]}""", 200, 20L)
                    }
                }
                else -> HttpTransport.Result.Failure("unexpected", 400)
            }
        }

        val client = makeClient(transport)
        val service = WordPressRuleSyncService(
            restClient = client,
            localRuleStore = store,
            syncPrefs = null,
            secretWriter = { _, _ -> },
            defaultConfigReader = {
                WordPressSyncConfig(siteUrl = "https://shop.example.com", secretVaultRef = "sa_key")
            }
        )

        val result = service.syncBidirectional()
        assertTrue(result.ok)
        assertEquals(2, postAttempt)
        assertEquals(12L, result.revision)
        assertEquals(3, result.pushedCount)
        assertEquals(3, store.getAllRules().size)
    }
}
