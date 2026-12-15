package com.example.network.smartadvisor

import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.CategoryCardPayload
import com.example.engine.DiagnosticAnomaly
import com.example.engine.DiagnosticAuthState
import com.example.engine.DiagnosticCategory
import com.example.engine.DiagnosticNetworkRecorder
import com.example.engine.DiagnosticOutcome
import com.example.engine.DiagnosticSanitizer
import com.example.engine.DiagnosticStage
import com.example.engine.DiagnosticTraceContext
import com.example.engine.IncomingMessage
import com.example.engine.SafeDiagnosticLogger
import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull
import java.net.URI
import java.util.concurrent.ConcurrentHashMap
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class SmartAdvisorClient internal constructor(
    private val transport: HttpTransport,
    private val vault: SecretVault?,
    private val baseUrlProvider: () -> String,
    private val apiKeyRefProvider: () -> String,
    private val timeoutSecondsProvider: () -> Int = { HttpTransport.DEFAULT_TIMEOUT_SECONDS },
    private val maxAttemptsProvider: () -> Int = { HttpTransport.DEFAULT_MAX_ATTEMPTS },
    private val clockMs: () -> Long = { System.currentTimeMillis() },
    private val diagnosticLogger: SafeDiagnosticLogger? = null,
    private val secretLookup: (String) -> String = { ref -> vault?.get(ref).orEmpty() }
) {
    @Inject
    constructor(
        transport: HttpTransport,
        prefs: SmartAdvisorPrefs,
        vault: SecretVault,
        diagnosticLogger: SafeDiagnosticLogger
    ) : this(
        transport = transport,
        vault = vault,
        baseUrlProvider = { prefs.baseUrl },
        apiKeyRefProvider = { prefs.apiKeyRef },
        timeoutSecondsProvider = { prefs.timeoutSeconds },
        maxAttemptsProvider = { prefs.maxAttempts },
        clockMs = { System.currentTimeMillis() },
        diagnosticLogger = diagnosticLogger
    )

    constructor(
        transport: HttpTransport,
        prefs: SmartAdvisorPrefs,
        vault: SecretVault
    ) : this(
        transport = transport,
        vault = vault,
        baseUrlProvider = { prefs.baseUrl },
        apiKeyRefProvider = { prefs.apiKeyRef },
        timeoutSecondsProvider = { prefs.timeoutSeconds },
        maxAttemptsProvider = { prefs.maxAttempts },
        clockMs = { System.currentTimeMillis() },
        diagnosticLogger = null
    )

    data class SaActiveContext(
        val rawJson: String = "{}",
        val categoryId: Long? = null,
        val categoryName: String = "",
        val categoryUrl: String? = null,
        val productType: String = "",
        val gender: String = "",
        val shownProductIds: List<Long> = emptyList(),
        val lastProductIds: List<Long> = emptyList(),
        val parentCategoryId: Long? = null,
        val parentCategoryName: String = "",
        val categoryPath: String = "",
        val categoryLevel: Int = 0,
        val conceptKey: String = "",
        val clarificationNeeded: Boolean = false
    )

    data class SaQuickReply(
        val value: String,
        val label: String
    )

    data class SaStructuredQuestion(
        val questionKey: String,
        val intentKey: String = questionKey,
        val ask: String = "",
        val inputType: String = "text",
        val quickReplies: List<SaQuickReply> = emptyList(),
        val allowFreeText: Boolean = true,
        val required: Boolean = true,
        val isDynamic: Boolean = false
    )

    data class SaCapabilitiesSkills(
        val productSearch: Boolean = true,
        val offersDiscounts: Boolean = true,
        val storePolicies: Boolean = true,
        val storeLocation: Boolean = true,
        val customerProjects: Boolean = true
    )

    data class SaAccountActionsDetail(
        val registration: Boolean = true,
        val magicLogin: Boolean = true
    )

    data class SaMemoryContract(
        val summaryOnly: Boolean = true,
        val multiDomain: Boolean = true,
        val keyedBy: String = "customer_key",
        val maxBytes: Int = 8192,
        val requiresCustomerConsent: Boolean = true
    )

    data class SaMemoryDomainBucket(
        val summary: String = "",
        val preferences: List<String> = emptyList(),
        val interests: List<String> = emptyList(),
        val constraints: List<String> = emptyList(),
        val updatedAt: String = ""
    )

    data class SaQualityTelemetrySnapshot(
        val ok: Boolean,
        val totalMessages: Int = 0,
        val totalReplies: Int = 0,
        val successRatePercent: Float = 0f,
        val duplicatesPrevented: Int = 0,
        val ununderstoodSuppressed: Int = 0,
        val verifiedStoreReplies: Int = 0,
        val avgQualityScore: Int = 0,
        val period: String = "all",
        val appVersion: String = "",
        val updatedAtMs: Long = 0L,
        val statusCode: Int = 200,
        val skillDisabled: Boolean = false,
        val error: String? = null
    )

    enum class SaProductCtaMode(val wireValue: String) {
        VIEW_PRODUCT("view_product"),
        ADD_TO_CART("add_to_cart"),
        BOTH("both");

        companion object {
            fun fromWire(raw: String?): SaProductCtaMode {
                return when (raw?.trim()?.lowercase()) {
                    "view_product" -> VIEW_PRODUCT
                    "add_to_cart" -> ADD_TO_CART
                    else -> BOTH
                }
            }
        }
    }

    data class SaCardTemplateConfig(
        val showProductImages: Boolean = true,
        val imagesPerProduct: Int = 2,
        val maxProducts: Int = 3,
        val productCtaMode: SaProductCtaMode = SaProductCtaMode.BOTH,
        val viewProductLabel: String = "عرض المنتج",
        val addToCartLabel: String = "أضف إلى السلة",
        val showCategoryCard: Boolean = true,
        val showCategoryImage: Boolean = true,
        val showCategoryCount: Boolean = true,
        val categoryCtaLabel: String = "عرض التصنيف"
    )

    data class SaCapabilities(
        val knowledgeEnabled: Boolean = true,
        val memoryEnabled: Boolean = false,
        val accountActionsEnabled: Boolean = false,
        val consentRequired: Boolean = true,
        val storeName: String = "",
        val fetchedAtMs: Long = 0L,
        val activeContextSync: Boolean = false,
        val rulesSyncEnabled: Boolean = false,
        val replyQualityGrounding: Boolean = false,
        val qualityTelemetryEnabled: Boolean = false,
        val rulesCount: Int = 0,
        val rulesRevision: Int = 0,
        val pluginVersion: String = "",
        val qtmApiVersion: String = "",
        val structuredQuestions: Boolean = false,
        val integrationName: String = "",
        val integrationDisabled: Boolean = false,
        val conversationOwner: String = "automate_ai",
        val liveHistoryStorage: Boolean = false,
        val accountActionsDetail: SaAccountActionsDetail = SaAccountActionsDetail(),
        val supportedDomains: List<String> = DEFAULT_SUPPORTED_DOMAINS,
        val skills: SaCapabilitiesSkills = SaCapabilitiesSkills(),
        val memoryContract: SaMemoryContract = SaMemoryContract(),
        val cardTemplate: SaCardTemplateConfig = SaCardTemplateConfig()
    )

    data class SaQualityTelemetryPayload(
        val totalMessages: Int,
        val totalReplies: Int,
        val successRatePercent: Float,
        val duplicatesPrevented: Int,
        val ununderstoodSuppressed: Int,
        val verifiedStoreReplies: Int,
        val avgQualityScore: Int,
        val period: String = "all",
        val appVersion: String = ""
    )

    data class SaQualityTelemetryResponse(
        val ok: Boolean,
        val statusCode: Int = 200,
        val updatedAtMs: Long = 0L,
        val error: String? = null
    )

    data class SaKnowledgeResponse(
        val ok: Boolean,
        val hasVerifiedData: Boolean,
        val intent: String,
        val summary: String = "",
        val facts: List<String> = emptyList(),
        val itemsJson: String = "[]",
        val statusCode: Int = 200,
        val skillDisabled: Boolean = false,
        val error: String? = null,
        val storeName: String = "",
        val categoryUrl: String? = null,
        val suggestedReply: String = "",
        val activeContext: SaActiveContext? = null,
        val categoryId: Long? = null,
        val categoryName: String = "",
        val parentCategoryId: Long? = null,
        val parentCategoryName: String = "",
        val categoryPath: String = "",
        val categoryLevel: Int = 0,
        val clarificationNeeded: Boolean = false,
        val candidateCategories: List<String> = emptyList(),
        val selectedProductId: Long? = null,
        val productNotFound: Boolean = false,
        val exactProductMatched: Boolean = false,
        val requestedProductName: String = "",
        val categoryCard: CategoryCardPayload? = null,
        val categoryImage: String? = null,
        val apiVersion: String = "",
        val responseType: String = "",
        val structuredQuestion: SaStructuredQuestion? = null,
        val productFound: Boolean? = null,
        val productAvailability: String = "",
        val alternativesJson: String = "[]",
        val alternativesCount: Int = 0,
        val recommendationReason: String = "",
        val searchStage: String = "",
        val clarifyingQuestion: String = "",
        val medicalSafetyApplied: Boolean = false,
        val cardTemplate: SaCardTemplateConfig = SaCardTemplateConfig(),
        val hasExplicitCardTemplate: Boolean = false
    ) {
        fun parseAlternatives(): List<com.example.engine.ProductMessage> {
            val raw = alternativesJson.trim()
            if (raw.isEmpty() || raw == "[]") return emptyList()
            return SmartAdvisorResponseParser.parseKnowledgeItems(
                itemsJson = raw,
                storeName = storeName,
                intent = intent
            ).products
        }

        fun toParsedPayload(
            selectedProductId: Long? = null,
            cardTemplateOverride: SaCardTemplateConfig? = null
        ): SmartAdvisorResponseParser.ParsedPayload {
            val effectiveItemsJson = when {
                itemsJson.isNotBlank() && itemsJson.trim() != "[]" -> itemsJson
                alternativesJson.isNotBlank() && alternativesJson.trim() != "[]" -> alternativesJson
                else -> itemsJson
            }
            val effectiveCardTemplate = if (hasExplicitCardTemplate) {
                cardTemplate
            } else {
                cardTemplateOverride ?: cardTemplate
            }
            return SmartAdvisorResponseParser.parseKnowledgeItems(
                itemsJson = effectiveItemsJson,
                storeName = storeName,
                intent = intent,
                summary = suggestedReply.ifBlank { summary },
                categoryUrl = categoryUrl,
                selectedProductId = selectedProductId ?: this.selectedProductId,
                categoryId = categoryId ?: activeContext?.categoryId,
                categoryName = categoryName.ifBlank { activeContext?.categoryName.orEmpty() },
                parentCategoryId = parentCategoryId ?: activeContext?.parentCategoryId,
                parentCategoryName = parentCategoryName.ifBlank { activeContext?.parentCategoryName.orEmpty() },
                categoryPath = categoryPath.ifBlank { activeContext?.categoryPath.orEmpty() },
                categoryLevel = if (categoryLevel > 0) categoryLevel else (activeContext?.categoryLevel ?: 0),
                clarificationNeeded = clarificationNeeded || (activeContext?.clarificationNeeded == true),
                productNotFound = productNotFound,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                categoryCard = categoryCard,
                categoryImage = categoryImage,
                apiVersion = apiVersion,
                serverResponseType = responseType,
                structuredQuestion = structuredQuestion,
                cardTemplate = effectiveCardTemplate
            )
        }
    }

    data class SaMemoryPayload(
        val summary: String = "",
        val preferences: List<String> = emptyList(),
        val interests: List<String> = emptyList(),
        val constraints: List<String> = emptyList(),
        val confirmed: Boolean = false,
        val domains: Map<String, SaMemoryDomainBucket> = emptyMap()
    )

    data class SaMemoryResponse(
        val ok: Boolean,
        val consentRequired: Boolean = false,
        val skillDisabled: Boolean = false,
        val conflict: Boolean = false,
        val revision: Long = 0L,
        val memory: SaMemoryPayload? = null,
        val statusCode: Int = 200,
        val error: String? = null,
        val deleted: Boolean = false,
        val domain: String = "all"
    )

    data class SaAccountActionResponse(
        val ok: Boolean,
        val status: String = "",
        val message: String = "",
        val accountCreated: Boolean = false,
        val linkCreated: Boolean = false,
        val ephemeralLoginUrl: String = "",
        val skillDisabled: Boolean = false,
        val statusCode: Int = 200,
        val error: String? = null
    )

    private val json = Json { ignoreUnknownKeys = true }
    private val capabilitiesCache = ConcurrentHashMap<String, SaCapabilities>()

    // -------------------------------------------------------------------------
    // Legacy endpoint (Kept strictly compatible for SmartAdvisorClientTest & standalone toggle)
    // -------------------------------------------------------------------------

    fun endpoint(): String {
        val base = baseUrlProvider().trim().trimEnd('/')
        if (base.isEmpty()) return ""
        return if (base.contains("/wp-json")) {
            base
        } else {
            "$base/wp-json/smart-advisor/v1/whatsapp/reply"
        }
    }

    fun assistantBaseUrl(): String {
        val base = baseUrlProvider().trim().trimEnd('/')
        if (base.isEmpty()) return ""
        val uri = runCatching { URI(base) }.getOrNull() ?: return ""
        if (!uri.scheme.equals("https", ignoreCase = true)) return ""
        val wpIndex = base.indexOf("/wp-json")
        val siteOrigin = if (wpIndex >= 0) base.substring(0, wpIndex) else base
        return "${siteOrigin.trimEnd('/')}/wp-json/smart-advisor/v1/whatsapp/assistant"
    }

    fun buildHeaders(): Map<String, String> {
        val ref = apiKeyRefProvider().trim()
        if (ref.isEmpty()) return emptyMap()
        val apiKey = secretLookup(ref)
        if (apiKey.isEmpty()) return emptyMap()
        return mapOf(HEADER_API_KEY to apiKey)
    }

    fun buildBody(
        msg: IncomingMessage,
        excludeProductIds: List<Long> = emptyList(),
        activeContext: SaActiveContext? = null
    ): String {
        val mergedShownIds = (activeContext?.shownProductIds.orEmpty() + excludeProductIds)
            .filter { it > 0L }
            .distinct()
        return buildJsonObject {
            put("app", JsonPrimitive(msg.app))
            put("sender", JsonPrimitive(msg.sender))
            put("message", JsonPrimitive(msg.message))
            put("group_name", JsonPrimitive(msg.groupName))
            put("phone", JsonPrimitive(msg.phone))
            if (activeContext != null || mergedShownIds.isNotEmpty()) {
                put(
                    "active_context",
                    buildJsonObject {
                        if (activeContext?.categoryId != null) {
                            put("category_id", JsonPrimitive(activeContext.categoryId))
                        }
                        if (activeContext?.categoryName?.isNotBlank() == true) {
                            put("category_name", JsonPrimitive(activeContext.categoryName))
                        }
                        if (activeContext?.categoryUrl?.isNotBlank() == true) {
                            put("category_url", JsonPrimitive(activeContext.categoryUrl))
                        }
                        if (activeContext?.productType?.isNotBlank() == true) {
                            put("product_type", JsonPrimitive(activeContext.productType))
                        }
                        if (activeContext?.conceptKey?.isNotBlank() == true) {
                            put("concept_key", JsonPrimitive(activeContext.conceptKey))
                        }
                        if (mergedShownIds.isNotEmpty()) {
                            put(
                                "shown_product_ids",
                                buildJsonArray {
                                    mergedShownIds.forEach { add(JsonPrimitive(it)) }
                                }
                            )
                        }
                    }
                )
            }
        }.toString()
    }

    suspend fun send(
        msg: IncomingMessage,
        idempotencyKey: String? = null,
        excludeProductIds: List<Long> = emptyList(),
        traceId: String = DiagnosticTraceContext.newTraceId(),
        activeContext: SaActiveContext? = null
    ): HttpTransport.Result {
        val url = endpoint()
        if (url.isBlank()) {
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = "sa_whatsapp_reply",
                method = "POST",
                rawUrl = url,
                errorCode = "missing_url",
                reasonAr = "رابط Smart Advisor غير مهيأ"
            )
            return unconfiguredFailure()
        }
        if (!url.startsWith("https://", ignoreCase = true)) {
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = "sa_whatsapp_reply",
                method = "POST",
                rawUrl = url,
                errorCode = "insecure_transport",
                reasonAr = "يتطلب Smart Advisor استخدام رابط HTTPS مشفر لحماية مفتاح API."
            )
            return HttpTransport.Result.Failure(
                error = "يتطلب Smart Advisor استخدام رابط HTTPS مشفر لحماية مفتاح API.",
                code = -1,
                ms = 0L,
                kind = HttpTransport.FailureKind.NON_RETRYABLE,
                retryable = false
            )
        }
        val headers = prepareHeadersWithDiagnostics(
            traceId = traceId,
            operationType = "sa_whatsapp_reply",
            method = "POST",
            url = url
        )
        val effectiveKey = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() }
            ?: msg.notificationId.trim().takeIf {
                it.isNotEmpty() && it != "smart-advisor-test" && !it.startsWith("queue-retry-")
            }
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = headers,
            body = buildBody(msg, excludeProductIds, activeContext),
            contentType = "JSON",
            maxAttempts = effectiveAttempts(),
            timeoutSeconds = effectiveTimeoutSeconds(),
            idempotencyKey = effectiveKey
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_whatsapp_reply",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentApiSecrets(),
            expectReplyPayload = true
        )
        return result
    }

    suspend fun test(traceId: String = DiagnosticTraceContext.newTraceId()): HttpTransport.Result {
        val testMsg = IncomingMessage(
            app = "com.whatsapp",
            sender = "AutoMate-Test",
            senderName = "AutoMate-Test",
            message = "مرحبا",
            phone = "",
            groupName = "",
            isGroup = false,
            notificationId = "smart-advisor-test"
        )
        return send(testMsg, traceId = traceId)
    }

    // -------------------------------------------------------------------------
    // Smart Advisor 6.5.0 Assistant Endpoints
    // -------------------------------------------------------------------------

    suspend fun fetchCapabilities(
        forceRefresh: Boolean = false,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): SaCapabilities {
        val base = assistantBaseUrl()
        if (base.isBlank()) return SaCapabilities()

        val now = clockMs()
        if (!forceRefresh) {
            val cached = capabilitiesCache[base]
            if (cached != null && (now - cached.fetchedAtMs) < CAPABILITIES_CACHE_TTL_MS) {
                return cached
            }
        }

        val url = "$base/capabilities"
        val res = transport.execute(
            url = url,
            method = "GET",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_capabilities", "GET", url),
            body = null,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_capabilities",
            method = "GET",
            rawUrl = url,
            result = res,
            defaultStage = DiagnosticStage.STAGE_03_AUTH_VERIFIED,
            extraSecretsToRedact = currentApiSecrets()
        )
        if (res is HttpTransport.Result.Success) {
            val parsed = runCatching {
                val obj = json.parseToJsonElement(res.body).jsonObject
                val capsObj = (obj["capabilities"] as? JsonObject) ?: obj
                val skillsObj = (capsObj["skills"] as? JsonObject) ?: (obj["skills"] as? JsonObject)
                val acctDetailObj = (capsObj["account_actions_detail"] as? JsonObject)
                    ?: (obj["account_actions_detail"] as? JsonObject)
                val contractObj = (capsObj["memory_contract"] as? JsonObject)
                    ?: (obj["memory_contract"] as? JsonObject)
                val parsedDomains = ((capsObj["supported_domains"] ?: obj["supported_domains"]) as? JsonArray)
                    ?.mapNotNull { it.jsonPrimitive.contentOrNull?.trim()?.takeIf(String::isNotEmpty) }
                    ?.takeIf { it.isNotEmpty() }
                    ?: DEFAULT_SUPPORTED_DOMAINS
                val memEnabled = capsObj["memory"]?.jsonPrimitive?.booleanOrNull
                    ?: capsObj["memory_enabled"]?.jsonPrimitive?.booleanOrNull
                    ?: false
                val acctEnabled = capsObj["account_actions"]?.jsonPrimitive?.booleanOrNull
                    ?: capsObj["account_actions_enabled"]?.jsonPrimitive?.booleanOrNull
                    ?: false

                SaCapabilities(
                    knowledgeEnabled = capsObj["knowledge"]?.jsonPrimitive?.booleanOrNull
                        ?: capsObj["knowledge_enabled"]?.jsonPrimitive?.booleanOrNull
                        ?: true,
                    memoryEnabled = memEnabled,
                    accountActionsEnabled = acctEnabled,
                    consentRequired = capsObj["consent_required"]?.jsonPrimitive?.booleanOrNull ?: true,
                    storeName = obj["store_name"]?.jsonPrimitive?.contentOrNull.orEmpty(),
                    fetchedAtMs = now,
                    activeContextSync = capsObj["active_context_sync"]?.jsonPrimitive?.booleanOrNull ?: false,
                    rulesSyncEnabled = capsObj["rules_sync"]?.jsonPrimitive?.booleanOrNull ?: false,
                    replyQualityGrounding = capsObj["reply_quality_grounding"]?.jsonPrimitive?.booleanOrNull ?: false,
                    qualityTelemetryEnabled = capsObj["quality_telemetry"]?.jsonPrimitive?.booleanOrNull ?: false,
                    rulesCount = obj["rules_count"]?.jsonPrimitive?.intOrNull
                        ?: capsObj["rules_count"]?.jsonPrimitive?.intOrNull ?: 0,
                    rulesRevision = obj["rules_revision"]?.jsonPrimitive?.intOrNull
                        ?: capsObj["rules_revision"]?.jsonPrimitive?.intOrNull ?: 0,
                    pluginVersion = obj["version"]?.jsonPrimitive?.contentOrNull.orEmpty(),
                    qtmApiVersion = (obj["qtm_api_version"] ?: capsObj["qtm_api_version"])?.jsonPrimitive?.contentOrNull.orEmpty(),
                    structuredQuestions = (capsObj["structured_questions"] ?: obj["structured_questions"])?.jsonPrimitive?.booleanOrNull ?: false,
                    integrationName = (obj["integration"] ?: capsObj["integration"])?.jsonPrimitive?.contentOrNull.orEmpty(),
                    integrationDisabled = false,
                    conversationOwner = (obj["conversation_owner"] ?: capsObj["conversation_owner"])
                        ?.jsonPrimitive?.contentOrNull?.takeIf { it.isNotBlank() } ?: "automate_ai",
                    liveHistoryStorage = (obj["live_history_storage"] ?: capsObj["live_history_storage"])
                        ?.jsonPrimitive?.booleanOrNull ?: false,
                    accountActionsDetail = SaAccountActionsDetail(
                        registration = acctDetailObj?.get("registration")?.jsonPrimitive?.booleanOrNull ?: acctEnabled,
                        magicLogin = acctDetailObj?.get("magic_login")?.jsonPrimitive?.booleanOrNull ?: acctEnabled
                    ),
                    supportedDomains = parsedDomains,
                    skills = SaCapabilitiesSkills(
                        productSearch = skillsObj?.get("product_search")?.jsonPrimitive?.booleanOrNull ?: true,
                        offersDiscounts = skillsObj?.get("offers_discounts")?.jsonPrimitive?.booleanOrNull ?: true,
                        storePolicies = skillsObj?.get("store_policies")?.jsonPrimitive?.booleanOrNull ?: true,
                        storeLocation = skillsObj?.get("store_location")?.jsonPrimitive?.booleanOrNull ?: true,
                        customerProjects = skillsObj?.get("customer_projects")?.jsonPrimitive?.booleanOrNull ?: memEnabled
                    ),
                    memoryContract = SaMemoryContract(
                        summaryOnly = contractObj?.get("summary_only")?.jsonPrimitive?.booleanOrNull ?: true,
                        multiDomain = contractObj?.get("multi_domain")?.jsonPrimitive?.booleanOrNull ?: true,
                        keyedBy = contractObj?.get("keyed_by")?.jsonPrimitive?.contentOrNull ?: "customer_key",
                        maxBytes = contractObj?.get("max_bytes")?.jsonPrimitive?.intOrNull ?: 8192,
                        requiresCustomerConsent = contractObj?.get("requires_customer_consent")?.jsonPrimitive?.booleanOrNull ?: true
                    ),
                    cardTemplate = parseCardTemplateObject(
                        (obj["card_template"] as? JsonObject) ?: (capsObj["card_template"] as? JsonObject)
                    )
                )
            }.getOrNull()
            if (parsed != null) {
                capabilitiesCache[base] = parsed
                return parsed
            }
        } else if (res is HttpTransport.Result.Failure && res.code == 403) {
            capabilitiesCache.remove(base)
            return SaCapabilities(
                knowledgeEnabled = false,
                memoryEnabled = false,
                accountActionsEnabled = false,
                fetchedAtMs = now,
                integrationDisabled = true
            )
        }
        return capabilitiesCache[base] ?: SaCapabilities()
    }

    suspend fun fetchQualityTelemetry(
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): SaQualityTelemetrySnapshot {
        val base = assistantBaseUrl()
        if (base.isBlank()) {
            return SaQualityTelemetrySnapshot(
                ok = false,
                statusCode = -1,
                error = "رابط Smart Advisor الآمن (HTTPS) غير مهيأ"
            )
        }
        val url = "$base/quality-telemetry"
        val result = transport.execute(
            url = url,
            method = "GET",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_quality_telemetry_get", "GET", url),
            body = null,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_quality_telemetry_get",
            method = "GET",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentApiSecrets()
        )
        return when (result) {
            is HttpTransport.Result.Success -> runCatching {
                val obj = json.parseToJsonElement(result.body).jsonObject
                val telObj = (obj["telemetry"] as? JsonObject) ?: obj
                SaQualityTelemetrySnapshot(
                    ok = obj["ok"]?.jsonPrimitive?.booleanOrNull ?: true,
                    totalMessages = telObj["total_messages"]?.jsonPrimitive?.intOrNull ?: 0,
                    totalReplies = telObj["total_replies"]?.jsonPrimitive?.intOrNull ?: 0,
                    successRatePercent = telObj["success_rate_percent"]?.jsonPrimitive?.doubleOrNull?.toFloat() ?: 0f,
                    duplicatesPrevented = telObj["duplicates_prevented"]?.jsonPrimitive?.intOrNull ?: 0,
                    ununderstoodSuppressed = telObj["ununderstood_suppressed"]?.jsonPrimitive?.intOrNull ?: 0,
                    verifiedStoreReplies = telObj["verified_store_replies"]?.jsonPrimitive?.intOrNull ?: 0,
                    avgQualityScore = telObj["avg_quality_score"]?.jsonPrimitive?.intOrNull ?: 0,
                    period = telObj["period"]?.jsonPrimitive?.contentOrNull.orEmpty().ifBlank { "all" },
                    appVersion = telObj["app_version"]?.jsonPrimitive?.contentOrNull.orEmpty(),
                    updatedAtMs = telObj["updated_at"]?.jsonPrimitive?.longOrNull ?: 0L,
                    statusCode = result.code,
                    error = obj["error"]?.jsonPrimitive?.contentOrNull
                )
            }.getOrElse {
                SaQualityTelemetrySnapshot(
                    ok = false,
                    statusCode = result.code,
                    error = "تعذر قراءة ملخص الجودة من الخادم"
                )
            }
            is HttpTransport.Result.Conflict -> SaQualityTelemetrySnapshot(
                ok = false,
                statusCode = result.code,
                error = "تعارض أثناء قراءة ملخص الجودة"
            )
            is HttpTransport.Result.Failure -> SaQualityTelemetrySnapshot(
                ok = false,
                statusCode = result.code,
                skillDisabled = result.code == 403,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    suspend fun pushQualityTelemetry(
        telemetry: SaQualityTelemetryPayload,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): SaQualityTelemetryResponse {
        val base = assistantBaseUrl()
        if (base.isBlank()) {
            return SaQualityTelemetryResponse(
                ok = false,
                statusCode = -1,
                error = "رابط Smart Advisor الآمن (HTTPS) غير مهيأ"
            )
        }
        val url = "$base/quality-telemetry"
        val body = buildJsonObject {
            put("total_messages", JsonPrimitive(telemetry.totalMessages.coerceAtLeast(0)))
            put("total_replies", JsonPrimitive(telemetry.totalReplies.coerceAtLeast(0)))
            put("success_rate_percent", JsonPrimitive(telemetry.successRatePercent.coerceIn(0f, 100f)))
            put("duplicates_prevented", JsonPrimitive(telemetry.duplicatesPrevented.coerceAtLeast(0)))
            put("ununderstood_suppressed", JsonPrimitive(telemetry.ununderstoodSuppressed.coerceAtLeast(0)))
            put("verified_store_replies", JsonPrimitive(telemetry.verifiedStoreReplies.coerceAtLeast(0)))
            put("avg_quality_score", JsonPrimitive(telemetry.avgQualityScore.coerceIn(0, 100)))
            put("period", JsonPrimitive(telemetry.period.ifBlank { "all" }))
            if (telemetry.appVersion.isNotBlank()) {
                put("app_version", JsonPrimitive(telemetry.appVersion))
            }
        }.toString()

        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_quality_telemetry", "POST", url),
            body = body,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_quality_telemetry",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentApiSecrets()
        )
        return when (result) {
            is HttpTransport.Result.Success -> runCatching {
                val obj = json.parseToJsonElement(result.body).jsonObject
                val telObj = obj["telemetry"] as? JsonObject
                SaQualityTelemetryResponse(
                    ok = obj["ok"]?.jsonPrimitive?.booleanOrNull ?: true,
                    statusCode = result.code,
                    updatedAtMs = telObj?.get("updated_at")?.jsonPrimitive?.longOrNull ?: 0L,
                    error = obj["error"]?.jsonPrimitive?.contentOrNull
                )
            }.getOrElse {
                SaQualityTelemetryResponse(
                    ok = false,
                    statusCode = result.code,
                    error = "تعذر قراءة استجابة مزامنة الجودة"
                )
            }
            is HttpTransport.Result.Conflict -> SaQualityTelemetryResponse(
                ok = false,
                statusCode = result.code,
                error = "تعارض أثناء مزامنة ملخص الجودة"
            )
            is HttpTransport.Result.Failure -> SaQualityTelemetryResponse(
                ok = false,
                statusCode = result.code,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    suspend fun queryKnowledge(
        query: String,
        intent: String,
        customerKey: String = "",
        isGroup: Boolean = false,
        excludeProductIds: List<Long> = emptyList(),
        traceId: String = DiagnosticTraceContext.newTraceId(),
        activeContext: SaActiveContext? = null,
        productId: Long? = null,
        productIds: List<Long> = emptyList(),
        toolName: String = "",
        limit: Int? = null
    ): SaKnowledgeResponse {
        val base = assistantBaseUrl()
        if (base.isBlank()) {
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = "sa_knowledge",
                method = "POST",
                rawUrl = "",
                errorCode = "missing_url",
                reasonAr = "رابط Smart Advisor الآمن (HTTPS) غير مهيأ"
            )
            return SaKnowledgeResponse(
                ok = false,
                hasVerifiedData = false,
                intent = normalizeKnowledgeIntent(intent),
                statusCode = -1,
                error = "رابط Smart Advisor الآمن (HTTPS) غير مهيأ"
            )
        }

        val normalizedIntent = normalizeKnowledgeIntent(intent)
        val mergedShownIds = (activeContext?.shownProductIds.orEmpty() + excludeProductIds)
            .filter { it > 0L }
            .distinct()
        val cleanProductIds = productIds.filter { it > 0L }.distinct()
        val payload = buildJsonObject {
            put("query", JsonPrimitive(query.trim()))
            put("intent", JsonPrimitive(normalizedIntent))
            if (customerKey.isNotBlank()) put("customer_key", JsonPrimitive(customerKey))
            put("is_group", JsonPrimitive(isGroup))
            if (productId != null && productId > 0L) {
                put("product_id", JsonPrimitive(productId))
            }
            if (cleanProductIds.isNotEmpty()) {
                put(
                    "product_ids",
                    buildJsonArray {
                        cleanProductIds.forEach { add(JsonPrimitive(it)) }
                    }
                )
            }
            if (toolName.isNotBlank()) {
                put("tool_name", JsonPrimitive(toolName.trim()))
            }
            if (limit != null && limit > 0) {
                put("limit", JsonPrimitive(limit.coerceIn(1, 20)))
            }
            if (excludeProductIds.isNotEmpty()) {
                put(
                    "exclude_ids",
                    buildJsonArray {
                        excludeProductIds.distinct().forEach { add(JsonPrimitive(it)) }
                    }
                )
            }
            if (activeContext != null || mergedShownIds.isNotEmpty()) {
                val baseCtxObj = runCatching {
                    activeContext?.rawJson?.takeIf { it.isNotBlank() && it != "{}" }
                        ?.let { json.parseToJsonElement(it) as? JsonObject }
                }.getOrNull()
                put(
                    "active_context",
                    buildJsonObject {
                        baseCtxObj?.forEach { (k, v) ->
                            if (k != "shown_product_ids") put(k, v)
                        }
                        if (activeContext?.categoryId != null && baseCtxObj?.containsKey("category_id") != true) {
                            put("category_id", JsonPrimitive(activeContext.categoryId))
                        }
                        val categoryName = activeContext?.categoryName?.takeIf { it.isNotBlank() }
                        if (categoryName != null && baseCtxObj?.containsKey("category_name") != true) {
                            put("category_name", JsonPrimitive(categoryName))
                        }
                        val categoryUrl = activeContext?.categoryUrl?.takeIf { it.isNotBlank() }
                        if (categoryUrl != null && baseCtxObj?.containsKey("category_url") != true) {
                            put("category_url", JsonPrimitive(categoryUrl))
                        }
                        val productType = activeContext?.productType?.takeIf { it.isNotBlank() }
                        if (productType != null && baseCtxObj?.containsKey("product_type") != true) {
                            put("product_type", JsonPrimitive(productType))
                        }
                        val gender = activeContext?.gender?.takeIf { it.isNotBlank() }
                        if (gender != null && baseCtxObj?.containsKey("gender") != true) {
                            put("gender", JsonPrimitive(gender))
                        }
                        if (activeContext?.parentCategoryId != null && baseCtxObj?.containsKey("parent_category_id") != true) {
                            put("parent_category_id", JsonPrimitive(activeContext.parentCategoryId))
                        }
                        val parentCategoryName = activeContext?.parentCategoryName?.takeIf { it.isNotBlank() }
                        if (parentCategoryName != null && baseCtxObj?.containsKey("parent_category_name") != true) {
                            put("parent_category_name", JsonPrimitive(parentCategoryName))
                        }
                        val categoryPath = activeContext?.categoryPath?.takeIf { it.isNotBlank() }
                        if (categoryPath != null && baseCtxObj?.containsKey("category_path") != true) {
                            put("category_path", JsonPrimitive(categoryPath))
                        }
                        if ((activeContext?.categoryLevel ?: 0) > 0 && baseCtxObj?.containsKey("category_level") != true) {
                            put("category_level", JsonPrimitive(activeContext!!.categoryLevel))
                        }
                        val conceptKey = activeContext?.conceptKey?.takeIf { it.isNotBlank() }
                        if (conceptKey != null && baseCtxObj?.containsKey("concept_key") != true) {
                            put("concept_key", JsonPrimitive(conceptKey))
                        }
                        if (activeContext?.clarificationNeeded == true && baseCtxObj?.containsKey("clarification_needed") != true) {
                            put("clarification_needed", JsonPrimitive(true))
                        }
                        if (mergedShownIds.isNotEmpty()) {
                            put(
                                "shown_product_ids",
                                buildJsonArray {
                                    mergedShownIds.forEach { add(JsonPrimitive(it)) }
                                }
                            )
                        }
                    }
                )
            }
        }.toString()

        val url = "$base/knowledge"
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_knowledge", "POST", url),
            body = payload,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_knowledge",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentApiSecrets()
        )

        return when (result) {
            is HttpTransport.Result.Success -> parseKnowledgeSuccess(result.body, result.code, normalizedIntent)
            is HttpTransport.Result.Conflict -> SaKnowledgeResponse(
                ok = false,
                hasVerifiedData = false,
                intent = normalizedIntent,
                statusCode = result.code,
                error = "تعارض من الخادم"
            )
            is HttpTransport.Result.Failure -> SaKnowledgeResponse(
                ok = false,
                hasVerifiedData = false,
                intent = normalizedIntent,
                statusCode = result.code,
                skillDisabled = result.code == 403,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    suspend fun getCustomerMemory(
        customerKey: String,
        phone: String = "",
        traceId: String = DiagnosticTraceContext.newTraceId(),
        domain: String = ""
    ): SaMemoryResponse {
        val base = assistantBaseUrl()
        if (base.isBlank() || customerKey.isBlank()) {
            return SaMemoryResponse(ok = false, statusCode = -1, error = "بيانات غير مكتملة")
        }

        val payload = buildJsonObject {
            put("action", JsonPrimitive("get"))
            put("customer_key", JsonPrimitive(customerKey))
            if (phone.isNotBlank()) put("phone", JsonPrimitive(phone))
            if (domain.isNotBlank()) put("domain", JsonPrimitive(domain.trim().lowercase()))
        }.toString()

        val url = "$base/memory"
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_memory_get", "POST", url),
            body = payload,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_memory_get",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
            extraSecretsToRedact = currentApiSecrets()
        )

        val response = when (result) {
            is HttpTransport.Result.Success -> parseMemoryResponse(result.body, result.code)
            is HttpTransport.Result.Conflict -> parseMemoryConflict(result.body, result.code)
            is HttpTransport.Result.Failure -> SaMemoryResponse(
                ok = false,
                skillDisabled = result.code == 403,
                statusCode = result.code,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
        if (!response.ok && !response.consentRequired && !response.skillDisabled) {
            diagnosticLogger?.logTrace(
                traceId = traceId,
                operationType = "sa_memory_get",
                stage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
                outcome = DiagnosticOutcome.FAILURE,
                category = DiagnosticCategory.MEMORY_CONTEXT,
                httpMethod = "POST",
                rawUrl = url,
                httpStatusCode = response.statusCode,
                errorCode = "memory_retrieval_failed",
                description = response.error ?: "فشل استرجاع ذاكرة العميل من الخادم",
                anomalies = listOf(DiagnosticAnomaly.MEMORY_RETRIEVAL_FAILED),
                extraSecretsToRedact = currentApiSecrets()
            )
        }
        return response
    }

    suspend fun saveCustomerMemory(
        customerKey: String,
        eventId: String,
        revision: Long,
        memory: SaMemoryPayload,
        consentConfirmed: Boolean,
        phone: String = "",
        traceId: String = DiagnosticTraceContext.newTraceId(),
        domain: String = ""
    ): SaMemoryResponse {
        val base = assistantBaseUrl()
        if (base.isBlank() || customerKey.isBlank()) {
            return SaMemoryResponse(ok = false, statusCode = -1, error = "بيانات غير مكتملة")
        }
        if (!consentConfirmed) {
            return SaMemoryResponse(
                ok = false,
                consentRequired = true,
                statusCode = 400,
                error = "موافقة العميل مطلوبة قبل حفظ الذاكرة الدائمة"
            )
        }

        val payload = buildJsonObject {
            put("action", JsonPrimitive("save"))
            put("customer_key", JsonPrimitive(customerKey))
            if (phone.isNotBlank()) put("phone", JsonPrimitive(phone))
            if (domain.isNotBlank()) put("domain", JsonPrimitive(domain.trim().lowercase()))
            put("event_id", JsonPrimitive(eventId))
            put("revision", JsonPrimitive(revision))
            put("consent_confirmed", JsonPrimitive(true))
            put("memory", buildJsonObject {
                put("summary", JsonPrimitive(SensitiveDataRedactor.scrub(memory.summary, vault)))
                put("preferences", buildJsonArray {
                    memory.preferences.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                })
                put("interests", buildJsonArray {
                    memory.interests.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                })
                put("constraints", buildJsonArray {
                    memory.constraints.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                })
                if (memory.domains.isNotEmpty()) {
                    put("domains", buildJsonObject {
                        memory.domains.forEach { (domKey, bucket) ->
                            val cleanDom = domKey.trim().lowercase()
                            if (cleanDom.isNotEmpty() && cleanDom != "all") {
                                put(cleanDom, buildJsonObject {
                                    put("summary", JsonPrimitive(SensitiveDataRedactor.scrub(bucket.summary, vault)))
                                    put("preferences", buildJsonArray {
                                        bucket.preferences.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                                    })
                                    put("interests", buildJsonArray {
                                        bucket.interests.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                                    })
                                    put("constraints", buildJsonArray {
                                        bucket.constraints.forEach { add(JsonPrimitive(SensitiveDataRedactor.scrub(it, vault))) }
                                    })
                                })
                            }
                        }
                    })
                }
                put("confirmed", JsonPrimitive(true))
            })
        }.toString()

        val url = "$base/memory"
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_memory_save", "POST", url),
            body = payload,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds(),
            idempotencyKey = eventId
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_memory_save",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
            extraSecretsToRedact = currentApiSecrets()
        )

        return when (result) {
            is HttpTransport.Result.Success -> parseMemoryResponse(result.body, result.code)
            is HttpTransport.Result.Conflict -> parseMemoryConflict(result.body, result.code)
            is HttpTransport.Result.Failure -> SaMemoryResponse(
                ok = false,
                skillDisabled = result.code == 403,
                statusCode = result.code,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    suspend fun deleteCustomerMemory(
        customerKey: String,
        domain: String = "all",
        phone: String = "",
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): SaMemoryResponse {
        val base = assistantBaseUrl()
        if (base.isBlank() || customerKey.isBlank()) {
            return SaMemoryResponse(ok = false, statusCode = -1, error = "بيانات غير مكتملة")
        }

        val cleanDomain = domain.trim().lowercase().ifBlank { "all" }
        val payload = buildJsonObject {
            put("action", JsonPrimitive("delete"))
            put("customer_key", JsonPrimitive(customerKey))
            if (phone.isNotBlank()) put("phone", JsonPrimitive(phone))
            put("domain", JsonPrimitive(cleanDomain))
        }.toString()

        val url = "$base/memory"
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_memory_delete", "POST", url),
            body = payload,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds()
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_memory_delete",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_05_CONTEXT_MEMORY_LOADED,
            extraSecretsToRedact = currentApiSecrets()
        )

        return when (result) {
            is HttpTransport.Result.Success -> parseMemoryResponse(result.body, result.code)
            is HttpTransport.Result.Conflict -> parseMemoryConflict(result.body, result.code)
            is HttpTransport.Result.Failure -> SaMemoryResponse(
                ok = false,
                skillDisabled = result.code == 403,
                statusCode = result.code,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    suspend fun performAccountAction(
        action: String,
        customerKey: String,
        phone: String = "",
        email: String = "",
        name: String = "",
        idempotencyKey: String? = null,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): SaAccountActionResponse {
        val base = assistantBaseUrl()
        if (base.isBlank()) {
            return SaAccountActionResponse(
                ok = false,
                statusCode = -1,
                error = "رابط Smart Advisor غير مهيأ"
            )
        }
        val cleanAction = action.trim().lowercase()
        if (cleanAction != "register" && cleanAction != "magic_login") {
            return SaAccountActionResponse(
                ok = false,
                statusCode = 400,
                error = "إجراء حساب غير مدعوم"
            )
        }

        val payload = buildJsonObject {
            put("action", JsonPrimitive(cleanAction))
            if (customerKey.isNotBlank()) put("customer_key", JsonPrimitive(customerKey))
            if (phone.isNotBlank()) put("phone", JsonPrimitive(phone))
            if (email.isNotBlank()) put("email", JsonPrimitive(email))
            if (name.isNotBlank()) put("name", JsonPrimitive(name))
        }.toString()

        val url = "$base/account-action"
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = prepareHeadersWithDiagnostics(traceId, "sa_account_action", "POST", url),
            body = payload,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveTimeoutSeconds(),
            idempotencyKey = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() }
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "sa_account_action",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_10_REPLY_COMPOSED,
            extraSecretsToRedact = currentApiSecrets()
        )

        return when (result) {
            is HttpTransport.Result.Success -> parseAccountActionSuccess(result.body, result.code)
            is HttpTransport.Result.Conflict -> SaAccountActionResponse(
                ok = false,
                statusCode = result.code,
                error = "تعارض أثناء تنفيذ إجراء الحساب"
            )
            is HttpTransport.Result.Failure -> SaAccountActionResponse(
                ok = false,
                skillDisabled = result.code == 403,
                statusCode = result.code,
                error = SensitiveDataRedactor.scrub(result.error, vault)
            )
        }
    }

    private fun prepareHeadersWithDiagnostics(
        traceId: String,
        operationType: String,
        method: String,
        url: String
    ): Map<String, String> {
        val authHeaders = buildHeaders()
        if (authHeaders.containsKey(HEADER_API_KEY)) {
            DiagnosticNetworkRecorder.recordHeaderAttached(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = operationType,
                method = method,
                rawUrl = url,
                headerName = HEADER_API_KEY
            )
        } else {
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = operationType,
                method = method,
                rawUrl = url,
                errorCode = "sa_missing_key_client",
                reasonAr = "مفتاح X-SA-API-Key غير مضبوط محلياً عند تجهيز الطلب"
            )
        }
        return authHeaders + (DiagnosticSanitizer.HEADER_TRACE_ID to traceId)
    }

    private fun currentApiSecrets(): List<String> {
        val ref = apiKeyRefProvider().trim()
        if (ref.isEmpty()) return emptyList()
        val key = secretLookup(ref).trim()
        return if (key.length >= 4) listOf(key) else emptyList()
    }

    fun clearCapabilitiesCache() {
        capabilitiesCache.clear()
    }

    private fun parseKnowledgeSuccess(body: String, code: Int, fallbackIntent: String): SaKnowledgeResponse {
        return runCatching {
            val obj = json.parseToJsonElement(body).jsonObject
            val dataObj = (obj["data"] as? JsonObject) ?: obj
            val itemsElement = dataObj["items"] ?: dataObj["products"] ?: obj["items"] ?: obj["products"]
            val itemsJson = (itemsElement as? JsonArray)?.toString() ?: "[]"
            val alternativesElement = obj["alternatives"] ?: dataObj["alternatives"]
            val alternativesJson = (alternativesElement as? JsonArray)?.toString() ?: "[]"
            val alternativesCount = (obj["alternatives_count"] ?: dataObj["alternatives_count"])?.jsonPrimitive?.intOrNull
                ?: ((alternativesElement as? JsonArray)?.size ?: 0)
            val recommendationReason = (obj["recommendation_reason"] ?: dataObj["recommendation_reason"])
                ?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val searchStage = (obj["search_stage"] ?: dataObj["search_stage"])
                ?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val clarifyingQuestion = (obj["clarifying_question"] ?: dataObj["clarifying_question"])
                ?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val medicalSafetyApplied = (obj["medical_safety_applied"] ?: dataObj["medical_safety_applied"])
                ?.jsonPrimitive?.booleanOrNull == true
            val productFound = (obj["product_found"] ?: dataObj["product_found"])
                ?.jsonPrimitive?.booleanOrNull
            val productAvailability = (obj["product_availability"] ?: dataObj["product_availability"])
                ?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val facts = ((dataObj["facts"] ?: obj["facts"]) as? JsonArray)
                ?.mapNotNull { it.jsonPrimitive.contentOrNull?.trim()?.takeIf(String::isNotEmpty) }
                ?: emptyList()
            val summary = (dataObj["summary"] ?: obj["summary"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val explicitVerified = (dataObj["has_verified_data"] ?: obj["has_verified_data"])
                ?.jsonPrimitive?.booleanOrNull
            val hasItemsOrFacts = itemsJson != "[]" || alternativesJson != "[]" || facts.isNotEmpty() || summary.isNotBlank() || clarifyingQuestion.isNotBlank()
            val hasVerified = explicitVerified ?: hasItemsOrFacts
            val storeName = (obj["store_name"] ?: dataObj["store_name"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val categoryUrl = (obj["category_url"] ?: dataObj["category_url"])?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() }
            val suggestedReply = (obj["suggested_reply"] ?: dataObj["suggested_reply"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val catId = (obj["category_id"] ?: dataObj["category_id"])?.jsonPrimitive?.longOrNull
            val catName = (obj["category_name"] ?: dataObj["category_name"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val parentCatId = (obj["parent_category_id"] ?: dataObj["parent_category_id"])?.jsonPrimitive?.longOrNull
            val parentCatName = (obj["parent_category_name"] ?: dataObj["parent_category_name"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val catPath = (obj["category_path"] ?: dataObj["category_path"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val catLevel = (obj["category_level"] ?: dataObj["category_level"])?.jsonPrimitive?.intOrNull ?: 0
            val clarificationNeeded = (obj["clarification_needed"] ?: dataObj["clarification_needed"])
                ?.jsonPrimitive?.booleanOrNull == true
            val candidateCats = ((obj["candidate_categories"] ?: dataObj["candidate_categories"]) as? JsonArray)
                ?.mapNotNull { el ->
                    (el as? JsonObject)?.get("name")?.jsonPrimitive?.contentOrNull?.trim()
                        ?.takeIf { it.isNotEmpty() }
                }
                .orEmpty()
            val selectedProductId = (obj["selected_product_id"] ?: dataObj["selected_product_id"])
                ?.jsonPrimitive?.longOrNull
            val productNotFound = (obj["product_not_found"] ?: dataObj["product_not_found"])
                ?.jsonPrimitive?.booleanOrNull == true
            val exactProductMatched = (obj["exact_product_matched"] ?: dataObj["exact_product_matched"])
                ?.jsonPrimitive?.booleanOrNull == true
            val requestedProductName = (obj["requested_product_name"] ?: dataObj["requested_product_name"])
                ?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val categoryCard = SmartAdvisorResponseParser.parseCategoryCardObject(
                (obj["category_card"] as? JsonObject) ?: (dataObj["category_card"] as? JsonObject)
            )
            val categoryImage = (obj["category_image"] ?: dataObj["category_image"])?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() }
                ?: categoryCard?.imageUrl
            val ctxObj = (obj["active_context"] as? JsonObject) ?: (dataObj["active_context"] as? JsonObject)
            val parsedActiveContext = parseActiveContext(
                ctxObj = ctxObj,
                fallbackCatId = catId,
                fallbackCatName = catName,
                fallbackCatUrl = categoryUrl,
                fallbackProductType = (obj["product_type"] ?: dataObj["product_type"])?.jsonPrimitive?.contentOrNull.orEmpty(),
                fallbackGender = (obj["gender"] ?: dataObj["gender"])?.jsonPrimitive?.contentOrNull.orEmpty(),
                fallbackParentCatId = parentCatId,
                fallbackParentCatName = parentCatName,
                fallbackCategoryPath = catPath,
                fallbackCategoryLevel = catLevel,
                fallbackClarificationNeeded = clarificationNeeded
            )

            val apiVersion = (obj["api_version"] ?: dataObj["api_version"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val responseType = (obj["response_type"] ?: dataObj["response_type"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val structuredQuestion = SmartAdvisorResponseParser.parseStructuredQuestion(
                (obj["question"] as? JsonObject) ?: (dataObj["question"] as? JsonObject)
            )
            val cardTemplateObj = (obj["card_template"] as? JsonObject) ?: (dataObj["card_template"] as? JsonObject)
            val parsedCardTemplate = parseCardTemplateObject(cardTemplateObj)

            SaKnowledgeResponse(
                ok = obj["ok"]?.jsonPrimitive?.booleanOrNull ?: true,
                hasVerifiedData = hasVerified,
                intent = (obj["intent"] ?: dataObj["intent"])?.jsonPrimitive?.contentOrNull ?: fallbackIntent,
                summary = summary,
                facts = facts,
                itemsJson = itemsJson,
                statusCode = code,
                storeName = storeName,
                categoryUrl = categoryUrl,
                suggestedReply = suggestedReply,
                activeContext = parsedActiveContext,
                categoryId = catId,
                categoryName = catName,
                parentCategoryId = parentCatId,
                parentCategoryName = parentCatName,
                categoryPath = catPath,
                categoryLevel = catLevel,
                clarificationNeeded = clarificationNeeded,
                candidateCategories = candidateCats,
                selectedProductId = selectedProductId,
                productNotFound = productNotFound,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                categoryCard = categoryCard,
                categoryImage = categoryImage,
                apiVersion = apiVersion,
                responseType = responseType,
                structuredQuestion = structuredQuestion,
                productFound = productFound,
                productAvailability = productAvailability,
                alternativesJson = alternativesJson,
                alternativesCount = alternativesCount,
                recommendationReason = recommendationReason,
                searchStage = searchStage,
                clarifyingQuestion = clarifyingQuestion,
                medicalSafetyApplied = medicalSafetyApplied,
                cardTemplate = parsedCardTemplate,
                hasExplicitCardTemplate = cardTemplateObj != null
            )
        }.getOrElse {
            SaKnowledgeResponse(
                ok = false,
                hasVerifiedData = false,
                intent = fallbackIntent,
                statusCode = code,
                error = "تعذر قراءة استجابة معرفة المتجر"
            )
        }
    }

    private fun parseActiveContext(
        ctxObj: JsonObject?,
        fallbackCatId: Long?,
        fallbackCatName: String,
        fallbackCatUrl: String?,
        fallbackProductType: String,
        fallbackGender: String,
        fallbackParentCatId: Long? = null,
        fallbackParentCatName: String = "",
        fallbackCategoryPath: String = "",
        fallbackCategoryLevel: Int = 0,
        fallbackClarificationNeeded: Boolean = false
    ): SaActiveContext? {
        val catId = ctxObj?.get("category_id")?.jsonPrimitive?.longOrNull ?: fallbackCatId
        val catName = ctxObj?.get("category_name")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackCatName.trim()
        val catUrl = ctxObj?.get("category_url")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackCatUrl
        val productType = ctxObj?.get("product_type")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackProductType.trim()
        val gender = ctxObj?.get("gender")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackGender.trim()
        val parentCatId = ctxObj?.get("parent_category_id")?.jsonPrimitive?.longOrNull ?: fallbackParentCatId
        val parentCatName = ctxObj?.get("parent_category_name")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackParentCatName.trim()
        val catPath = ctxObj?.get("category_path")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { it.isNotEmpty() } ?: fallbackCategoryPath.trim()
        val catLevel = ctxObj?.get("category_level")?.jsonPrimitive?.intOrNull ?: fallbackCategoryLevel
        val conceptKey = ctxObj?.get("concept_key")?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
        val clarificationNeeded = ctxObj?.get("clarification_needed")?.jsonPrimitive?.booleanOrNull
            ?: fallbackClarificationNeeded
        val shownIds = (ctxObj?.get("shown_product_ids") as? JsonArray)
            ?.mapNotNull { it.jsonPrimitive.longOrNull }
            .orEmpty()
        val lastIds = (ctxObj?.get("last_product_ids") as? JsonArray)
            ?.mapNotNull { it.jsonPrimitive.longOrNull }
            .orEmpty()

        val hasAny = ctxObj != null || catId != null || catName.isNotEmpty() || productType.isNotEmpty() || gender.isNotEmpty() || clarificationNeeded
        if (!hasAny) return null

        return SaActiveContext(
            rawJson = ctxObj?.toString() ?: "{}",
            categoryId = catId,
            categoryName = catName,
            categoryUrl = catUrl,
            productType = productType,
            gender = gender,
            shownProductIds = shownIds,
            lastProductIds = lastIds,
            parentCategoryId = parentCatId,
            parentCategoryName = parentCatName,
            categoryPath = catPath,
            categoryLevel = catLevel,
            conceptKey = conceptKey,
            clarificationNeeded = clarificationNeeded
        )
    }

    private fun parseMemoryResponse(body: String, code: Int): SaMemoryResponse {
        return runCatching {
            val obj = json.parseToJsonElement(body).jsonObject
            val memObj = (obj["memory"] as? JsonObject) ?: (obj["data"] as? JsonObject)?.get("memory") as? JsonObject
            val parsedMem = memObj?.let { m ->
                val rawDomainsObj = m["domains"] as? JsonObject
                val parsedDomains = rawDomainsObj?.entries?.mapNotNull { (domKey, el) ->
                    val domObj = el as? JsonObject ?: return@mapNotNull null
                    domKey.trim().lowercase() to SaMemoryDomainBucket(
                        summary = domObj["summary"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                        preferences = extractStringList(domObj["preferences"]),
                        interests = extractStringList(domObj["interests"]),
                        constraints = extractStringList(domObj["constraints"]),
                        updatedAt = domObj["updated_at"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                    )
                }?.toMap().orEmpty()
                SaMemoryPayload(
                    summary = m["summary"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty(),
                    preferences = extractStringList(m["preferences"]),
                    interests = extractStringList(m["interests"]),
                    constraints = extractStringList(m["constraints"]),
                    confirmed = m["confirmed"]?.jsonPrimitive?.booleanOrNull == true,
                    domains = parsedDomains
                )
            }
            val consentReq = obj["consent_required"]?.jsonPrimitive?.booleanOrNull == true
            SaMemoryResponse(
                ok = (obj["ok"]?.jsonPrimitive?.booleanOrNull ?: !consentReq) && !consentReq,
                consentRequired = consentReq,
                revision = obj["revision"]?.jsonPrimitive?.longOrNull ?: 0L,
                memory = parsedMem,
                statusCode = code,
                error = obj["error"]?.jsonPrimitive?.contentOrNull,
                deleted = obj["deleted"]?.jsonPrimitive?.booleanOrNull == true,
                domain = obj["domain"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty().ifBlank { "all" }
            )
        }.getOrElse {
            SaMemoryResponse(ok = false, statusCode = code, error = "تعذر قراءة استجابة الذاكرة")
        }
    }

    private fun parseMemoryConflict(body: String, code: Int): SaMemoryResponse {
        val baseParsed = parseMemoryResponse(body, code)
        return baseParsed.copy(
            ok = false,
            conflict = true,
            statusCode = 409,
            error = baseParsed.error ?: "تعارض في نسخة الذاكرة (HTTP 409)"
        )
    }

    private fun parseAccountActionSuccess(body: String, code: Int): SaAccountActionResponse {
        return runCatching {
            val obj = json.parseToJsonElement(body).jsonObject
            val status = obj["status"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val message = obj["message"]?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
            val accountCreated = obj["account_created"]?.jsonPrimitive?.booleanOrNull
                ?: (status == "account_created")
            val linkCreated = obj["link_created"]?.jsonPrimitive?.booleanOrNull
                ?: (status == "link_created")
            val ephemeralUrl = (
                obj["login_url"]
                    ?: obj["magic_link"]
                    ?: obj["ephemeral_login_url"]
                )?.jsonPrimitive?.contentOrNull.orEmpty()

            SaAccountActionResponse(
                ok = obj["ok"]?.jsonPrimitive?.booleanOrNull ?: (accountCreated || linkCreated),
                status = status,
                message = SensitiveDataRedactor.scrub(message, vault),
                accountCreated = accountCreated,
                linkCreated = linkCreated,
                ephemeralLoginUrl = ephemeralUrl,
                statusCode = code
            )
        }.getOrElse {
            SaAccountActionResponse(
                ok = false,
                statusCode = code,
                error = "تعذر قراءة استجابة إجراء الحساب"
            )
        }
    }

    private fun extractStringList(element: kotlinx.serialization.json.JsonElement?): List<String> {
        val arr = element as? JsonArray ?: return emptyList()
        return arr.mapNotNull { it.jsonPrimitive.contentOrNull?.trim()?.takeIf(String::isNotEmpty) }
    }

    private fun effectiveAttempts(): Int =
        maxAttemptsProvider().coerceIn(1, HttpTransport.MAX_ALLOWED_ATTEMPTS)

    private fun effectiveTimeoutSeconds(): Int =
        timeoutSecondsProvider().coerceIn(
            HttpTransport.MIN_TIMEOUT_SECONDS,
            HttpTransport.MAX_TIMEOUT_SECONDS
        )

    private fun unconfiguredFailure(): HttpTransport.Result.Failure =
        HttpTransport.Result.Failure(
            error = "رابط Smart Advisor غير مهيأ",
            code = -1,
            ms = 0L,
            kind = HttpTransport.FailureKind.NON_RETRYABLE,
            retryable = false
        )

    companion object {
        const val HEADER_API_KEY = "X-SA-API-Key"
        const val CAPABILITIES_CACHE_TTL_MS = 10L * 60_000L

        val DEFAULT_SUPPORTED_DOMAINS = listOf(
            "general",
            "perfumes",
            "skincare",
            "shoes",
            "watches",
            "electronics",
            "fashion",
            "home_kitchen"
        )

        val SUPPORTED_KNOWLEDGE_INTENTS = setOf(
            "product_search",
            "product_details",
            "product_images",
            "offers",
            "store_info",
            "store_location",
            "shipping_policy",
            "returns_policy",
            "general"
        )

        private val UPPERCASE_ASSISTANT_INTENTS = setOf(
            "CATEGORY_BROWSE",
            "CATEGORY_LINK",
            "MORE_PRODUCTS",
            "PRODUCT_COMPARE",
            "PRODUCT_COMPARISON"
        )

        fun normalizeKnowledgeIntent(rawIntent: String): String {
            val trimmed = rawIntent.trim()
            val upper = trimmed.uppercase()
            if (upper in UPPERCASE_ASSISTANT_INTENTS) return upper
            val cleaned = trimmed.lowercase()
            return if (cleaned in SUPPORTED_KNOWLEDGE_INTENTS) cleaned else "general"
        }

        private fun parseWireBool(element: kotlinx.serialization.json.JsonElement?, default: Boolean): Boolean {
            if (element == null) return default
            val prim = element as? kotlinx.serialization.json.JsonPrimitive ?: return default
            prim.booleanOrNull?.let { return it }
            val text = prim.contentOrNull?.trim()?.lowercase() ?: return default
            return when (text) {
                "1", "true", "yes", "on" -> true
                "0", "false", "no", "off", "" -> false
                else -> default
            }
        }

        fun parseCardTemplateObject(obj: JsonObject?): SaCardTemplateConfig {
            if (obj == null) return SaCardTemplateConfig()
            val showProductImages = parseWireBool(obj["show_product_images"], true)
            val imagesPerProduct = (obj["images_per_product"]?.jsonPrimitive?.intOrNull ?: 2).coerceIn(1, 4)
            val maxProducts = (obj["max_products"]?.jsonPrimitive?.intOrNull ?: 3).coerceIn(1, 5)
            val productCtaMode = SaProductCtaMode.fromWire(obj["product_cta_mode"]?.jsonPrimitive?.contentOrNull)
            val viewProductLabel = obj["view_product_label"]?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() } ?: "عرض المنتج"
            val addToCartLabel = obj["add_to_cart_label"]?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() } ?: "أضف إلى السلة"
            val showCategoryCard = parseWireBool(obj["show_category_card"], true)
            val showCategoryImage = parseWireBool(obj["show_category_image"], true)
            val showCategoryCount = parseWireBool(obj["show_category_count"], true)
            val categoryCtaLabel = obj["category_cta_label"]?.jsonPrimitive?.contentOrNull?.trim()
                ?.takeIf { it.isNotEmpty() } ?: "عرض التصنيف"
            return SaCardTemplateConfig(
                showProductImages = showProductImages,
                imagesPerProduct = imagesPerProduct,
                maxProducts = maxProducts,
                productCtaMode = productCtaMode,
                viewProductLabel = viewProductLabel,
                addToCartLabel = addToCartLabel,
                showCategoryCard = showCategoryCard,
                showCategoryImage = showCategoryImage,
                showCategoryCount = showCategoryCount,
                categoryCtaLabel = categoryCtaLabel
            )
        }
    }
}
