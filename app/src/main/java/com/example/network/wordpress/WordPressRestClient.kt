package com.example.network.wordpress

import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.security.SmartAdvisorPrefs
import com.example.engine.DiagnosticNetworkRecorder
import com.example.engine.DiagnosticSanitizer
import com.example.engine.DiagnosticStage
import com.example.engine.DiagnosticTraceContext
import com.example.engine.SafeDiagnosticLogger
import com.example.network.HttpTransport
import com.example.network.security.SecretVault
import com.example.network.security.SensitiveDataRedactor
import com.example.network.smartadvisor.SmartAdvisorAuthResolver
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull
import java.net.InetAddress
import java.net.URI
import java.util.Base64
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class WordPressRestClient internal constructor(
    private val transport: HttpTransport,
    private val vault: SecretVault?,
    private val secretLookup: (String) -> String,
    private val defaultConfigProvider: () -> WordPressSyncConfig,
    private val diagnosticLogger: SafeDiagnosticLogger? = null
) {
    @Inject
    constructor(
        transport: HttpTransport,
        smartAdvisorPrefs: SmartAdvisorPrefs,
        syncPrefs: WordPressSyncPrefs,
        vault: SecretVault,
        diagnosticLogger: SafeDiagnosticLogger
    ) : this(
        transport = transport,
        vault = vault,
        secretLookup = { ref ->
            val direct = if (ref.isNotBlank()) vault.get(ref).trim() else ""
            direct.ifEmpty {
                SmartAdvisorAuthResolver.resolveStoredApiKey(vault, smartAdvisorPrefs)
            }
        },
        defaultConfigProvider = {
            val siteUrl = syncPrefs.customSiteUrl.ifBlank { smartAdvisorPrefs.baseUrl }
            val mode = syncPrefs.authMode
            val secretRef = when (mode) {
                WordPressSyncAuthMode.SMART_ADVISOR_API_KEY ->
                    SmartAdvisorAuthResolver.resolveEffectiveKeyRef(vault, smartAdvisorPrefs.apiKeyRef)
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
        diagnosticLogger = diagnosticLogger
    )

    private val json = Json { ignoreUnknownKeys = true }

    fun resolveRulesEndpoint(
        siteUrl: String,
        endpointPath: String = WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH
    ): String {
        val rawSite = siteUrl.trim().trimEnd('/')
        if (rawSite.isEmpty()) return ""

        val cleanPath = endpointPath.trim()
        val parsedSite = parseUri(rawSite) ?: return ""

        // If endpointPath is already an explicit URL, allow only same-host HTTPS endpoints
        if (cleanPath.startsWith("https://", ignoreCase = true) ||
            cleanPath.startsWith("http://", ignoreCase = true)
        ) {
            val parsedTarget = parseUri(cleanPath) ?: return ""
            return if (parsedTarget.host.equals(parsedSite.host, ignoreCase = true)) {
                cleanPath.trimEnd('/')
            } else {
                ""
            }
        }

        val wpJsonIndex = rawSite.indexOf("/wp-json", ignoreCase = true)
        val siteOriginWithSubdir = if (wpJsonIndex >= 0) {
            rawSite.substring(0, wpJsonIndex).trimEnd('/')
        } else {
            rawSite
        }
        val normalizedPath = when {
            cleanPath.isEmpty() -> WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH
            cleanPath.startsWith("/") -> cleanPath
            else -> "/$cleanPath"
        }.trimEnd('/')

        return "$siteOriginWithSubdir$normalizedPath"
    }

    fun validateEndpointUrl(url: String): String? {
        val clean = url.trim()
        if (clean.isEmpty()) {
            return "رابط موقع ووردبريس غير مهيأ."
        }
        val uri = parseUri(clean)
            ?: return "صيغة رابط موقع ووردبريس غير صالحة."
        if (!uri.scheme.equals("https", ignoreCase = true)) {
            return "يتطلب الاتصال بواجهة WordPress REST استخدام بروتوكول HTTPS المشفر."
        }
        val rawPath = uri.path.orEmpty()
        if (rawPath.contains("..")) {
            return "مسار نقطة النهاية غير صالح."
        }
        val host = uri.host?.trim()?.lowercase().orEmpty()
        if (host.isEmpty() || isDisallowedHost(host)) {
            return "نطاق الخادم غير مسموح لأسباب أمنية (عنوان داخلي أو محلي)."
        }
        return null
    }

    suspend fun fetchRules(
        config: WordPressSyncConfig? = null,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): WordPressRulesRemoteState {
        val effectiveConfig = config ?: defaultConfigProvider()
        val url = resolveRulesEndpoint(effectiveConfig.siteUrl, effectiveConfig.endpointPath)
        validateEndpointUrl(url)?.let { reason ->
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = "wp_rules_pull",
                method = "GET",
                rawUrl = url,
                errorCode = "wp_invalid_or_insecure_url",
                reasonAr = reason
            )
            return WordPressRulesRemoteState(
                ok = false,
                statusCode = -1,
                error = reason,
                errorCode = "wp_invalid_or_insecure_url"
            )
        }

        val headers = prepareHeaders(effectiveConfig, traceId, "wp_rules_pull", "GET", url)
            ?: return missingAuthFailure()

        val result = transport.execute(
            url = url,
            method = "GET",
            headers = headers,
            body = null,
            contentType = "JSON",
            maxAttempts = effectiveConfig.maxAttempts.coerceIn(1, HttpTransport.MAX_ALLOWED_ATTEMPTS),
            timeoutSeconds = effectiveConfig.timeoutSeconds.coerceIn(
                HttpTransport.MIN_TIMEOUT_SECONDS,
                HttpTransport.MAX_TIMEOUT_SECONDS
            )
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "wp_rules_pull",
            method = "GET",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentSecrets(effectiveConfig)
        )
        return mapHttpResult(result)
    }

    suspend fun pushRules(
        rules: List<WordPressRuleDto>,
        expectedRevision: Long? = null,
        replaceAll: Boolean = true,
        idempotencyKey: String? = null,
        config: WordPressSyncConfig? = null,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): WordPressRulesRemoteState {
        val effectiveConfig = config ?: defaultConfigProvider()
        val url = resolveRulesEndpoint(effectiveConfig.siteUrl, effectiveConfig.endpointPath)
        validateEndpointUrl(url)?.let { reason ->
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = "wp_rules_push",
                method = "POST",
                rawUrl = url,
                errorCode = "wp_invalid_or_insecure_url",
                reasonAr = reason
            )
            return WordPressRulesRemoteState(
                ok = false,
                statusCode = -1,
                error = reason,
                errorCode = "wp_invalid_or_insecure_url"
            )
        }

        val headers = prepareHeaders(effectiveConfig, traceId, "wp_rules_push", "POST", url)
            ?: return missingAuthFailure()

        val payloadJson = buildPushBody(rules, expectedRevision, replaceAll)
        val result = transport.execute(
            url = url,
            method = "POST",
            headers = headers,
            body = payloadJson,
            contentType = "JSON",
            maxAttempts = effectiveConfig.maxAttempts.coerceIn(1, HttpTransport.MAX_ALLOWED_ATTEMPTS),
            timeoutSeconds = effectiveConfig.timeoutSeconds.coerceIn(
                HttpTransport.MIN_TIMEOUT_SECONDS,
                HttpTransport.MAX_TIMEOUT_SECONDS
            ),
            idempotencyKey = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() }
        )
        DiagnosticNetworkRecorder.recordHttpResult(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = "wp_rules_push",
            method = "POST",
            rawUrl = url,
            result = result,
            defaultStage = DiagnosticStage.STAGE_09_ENGINE_RESPONSE_RECEIVED,
            extraSecretsToRedact = currentSecrets(effectiveConfig)
        )
        return mapHttpResult(result)
    }

    suspend fun deleteRule(
        remoteId: String,
        expectedRevision: Long? = null,
        config: WordPressSyncConfig? = null,
        traceId: String = DiagnosticTraceContext.newTraceId()
    ): WordPressRulesRemoteState {
        val cleanId = remoteId.trim()
        if (!SAFE_RULE_ID_REGEX.matches(cleanId)) {
            return WordPressRulesRemoteState(
                ok = false,
                statusCode = 400,
                error = "معرّف القاعدة البعيدة غير صالح.",
                errorCode = "wp_invalid_rule_id"
            )
        }
        val effectiveConfig = config ?: defaultConfigProvider()
        val baseUrl = resolveRulesEndpoint(effectiveConfig.siteUrl, effectiveConfig.endpointPath)
        val url = if (baseUrl.isNotEmpty()) "$baseUrl/$cleanId" else ""
        validateEndpointUrl(url)?.let { reason ->
            return WordPressRulesRemoteState(
                ok = false,
                statusCode = -1,
                error = reason,
                errorCode = "wp_invalid_or_insecure_url"
            )
        }

        val headers = prepareHeaders(effectiveConfig, traceId, "wp_rules_delete", "DELETE", url)
            ?: return missingAuthFailure()

        val body = expectedRevision?.let { rev ->
            buildJsonObject { put("expected_revision", JsonPrimitive(rev)) }.toString()
        }
        val result = transport.execute(
            url = url,
            method = "DELETE",
            headers = headers,
            body = body,
            contentType = "JSON",
            maxAttempts = 1,
            timeoutSeconds = effectiveConfig.timeoutSeconds.coerceIn(
                HttpTransport.MIN_TIMEOUT_SECONDS,
                HttpTransport.MAX_TIMEOUT_SECONDS
            )
        )
        return mapHttpResult(result)
    }

    internal fun buildPushBody(
        rules: List<WordPressRuleDto>,
        expectedRevision: Long?,
        replaceAll: Boolean
    ): String {
        return buildJsonObject {
            put("action", JsonPrimitive("sync"))
            put("replace_all", JsonPrimitive(replaceAll))
            if (expectedRevision != null && expectedRevision > 0L) {
                put("expected_revision", JsonPrimitive(expectedRevision))
            }
            put("rules", buildJsonArray {
                rules.take(MAX_SYNC_RULES).forEach { rule ->
                    add(buildJsonObject {
                        if (rule.remoteId.isNotBlank()) put("remote_id", JsonPrimitive(rule.remoteId))
                        put("keyword", JsonPrimitive(rule.keyword.trim()))
                        put("reply_text", JsonPrimitive(rule.replyText.trim()))
                        put("match_type", JsonPrimitive(normalizeMatchType(rule.matchType)))
                        put("is_enabled", JsonPrimitive(rule.isEnabled))
                        put("priority", JsonPrimitive(rule.priority.coerceIn(-1000, 10_000)))
                        put("reply_type", JsonPrimitive(normalizeReplyType(rule.replyType)))
                        sanitizeRemoteImageUri(rule.imageUri)?.let { put("image_uri", JsonPrimitive(it)) }
                        rule.templateTitle?.trim()?.takeIf { it.isNotEmpty() }?.let {
                            put("template_title", JsonPrimitive(it))
                        }
                        if (rule.updatedAtMs > 0L) {
                            put("updated_at", JsonPrimitive(rule.updatedAtMs))
                        }
                    })
                }
            })
        }.toString()
    }

    internal fun parseRulesResponse(body: String, statusCode: Int): WordPressRulesRemoteState {
        return runCatching {
            val root = json.parseToJsonElement(body)
            when (root) {
                is JsonArray -> {
                    val parsed = root.mapNotNull(::parseRuleElement)
                    WordPressRulesRemoteState(
                        ok = true,
                        rules = parsed,
                        revision = 0L,
                        statusCode = statusCode
                    )
                }
                is JsonObject -> {
                    val dataObj = (root["data"] as? JsonObject) ?: root
                    val rulesArray = (dataObj["rules"] as? JsonArray)
                        ?: (root["rules"] as? JsonArray)
                        ?: (dataObj["items"] as? JsonArray)
                        ?: JsonArray(emptyList())
                    val parsed = rulesArray.mapNotNull(::parseRuleElement)
                    val okFlag = root["ok"]?.jsonPrimitive?.booleanOrNull ?: true
                    val revision = (dataObj["revision"] ?: root["revision"])?.jsonPrimitive?.longOrNull ?: 0L
                    val updatedAtRaw = (dataObj["updated_at"] ?: root["updated_at"])?.jsonPrimitive?.longOrNull ?: 0L
                    val storeName = (root["store_name"] ?: dataObj["store_name"])?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
                    val errorMsg = root["error"]?.jsonPrimitive?.contentOrNull?.trim()
                        ?: root["message"]?.jsonPrimitive?.contentOrNull?.trim()?.takeIf { !okFlag }
                    WordPressRulesRemoteState(
                        ok = okFlag,
                        rules = parsed,
                        revision = revision.coerceAtLeast(0L),
                        storeName = storeName,
                        updatedAtMs = normalizeEpochMs(updatedAtRaw),
                        statusCode = statusCode,
                        error = errorMsg?.let { SensitiveDataRedactor.scrub(it, vault) }
                    )
                }
                else -> WordPressRulesRemoteState(
                    ok = false,
                    statusCode = statusCode,
                    error = "استجابة غير متوقعة من واجهة WordPress REST"
                )
            }
        }.getOrElse {
            WordPressRulesRemoteState(
                ok = false,
                statusCode = statusCode,
                error = "تعذر تحليل استجابة قواعد ووردبريس"
            )
        }
    }

    private fun parseRuleElement(element: JsonElement): WordPressRuleDto? {
        val obj = element as? JsonObject ?: return null
        val keyword = obj.stringField("keyword", "keywords", "pattern").trim()
        val replyText = obj.stringField("reply_text", "replyText", "reply", "response")
            .trim()
        val imageUri = sanitizeRemoteImageUri(
            obj.stringField("image_uri", "imageUri", "image_url", "image").ifBlank { null }
        )
        if (keyword.isEmpty() || (replyText.isEmpty() && imageUri == null)) {
            return null
        }
        val remoteId = obj.stringField("remote_id", "remoteId", "id").trim()
        val matchType = normalizeMatchType(obj.stringField("match_type", "matchType"))
        val replyType = normalizeReplyType(obj.stringField("reply_type", "replyType"))
        val isEnabled = obj.boolField("is_enabled", "isEnabled", "enabled") ?: true
        val priority = (obj.intField("priority") ?: 0).coerceIn(-1000, 10_000)
        val templateTitle = obj.stringField("template_title", "templateTitle").trim().ifBlank { null }
        val updatedAtRaw = obj.longField("updated_at", "updatedAt", "updated_at_ms") ?: 0L

        return WordPressRuleDto(
            remoteId = remoteId,
            keyword = keyword.take(MAX_KEYWORD_LENGTH),
            replyText = replyText.take(MAX_REPLY_LENGTH),
            matchType = matchType,
            isEnabled = isEnabled,
            priority = priority,
            replyType = replyType,
            imageUri = imageUri,
            templateTitle = templateTitle,
            updatedAtMs = normalizeEpochMs(updatedAtRaw)
        )
    }

    private fun mapHttpResult(result: HttpTransport.Result): WordPressRulesRemoteState {
        return when (result) {
            is HttpTransport.Result.Success -> parseRulesResponse(result.body, result.code)
            is HttpTransport.Result.Conflict -> {
                val parsed = if (result.body.isNotBlank()) {
                    parseRulesResponse(result.body, result.code)
                } else {
                    WordPressRulesRemoteState(ok = false, statusCode = result.code)
                }
                parsed.copy(
                    ok = false,
                    conflict = true,
                    statusCode = 409,
                    error = parsed.error ?: "تعارض في نسخة القواعد على خادم ووردبريس (HTTP 409)",
                    errorCode = "wp_rules_conflict"
                )
            }
            is HttpTransport.Result.Failure -> {
                val parsedError = extractWpErrorMessage(result.bodyOrNullSafe(result.error))
                WordPressRulesRemoteState(
                    ok = false,
                    statusCode = result.code,
                    error = SensitiveDataRedactor.scrub(parsedError, vault),
                    errorCode = when (result.code) {
                        401 -> "wp_unauthorized"
                        403 -> "wp_forbidden"
                        404 -> "wp_endpoint_not_found"
                        429 -> "wp_rate_limited"
                        else -> "wp_http_error"
                    }
                )
            }
        }
    }

    private fun extractWpErrorMessage(raw: String): String {
        val clean = raw.trim()
        if (!clean.startsWith("{")) return clean
        return runCatching {
            val obj = json.parseToJsonElement(clean).jsonObject
            obj["message"]?.jsonPrimitive?.contentOrNull?.trim()
                ?: obj["error"]?.jsonPrimitive?.contentOrNull?.trim()
                ?: clean
        }.getOrDefault(clean)
    }

    private fun prepareHeaders(
        config: WordPressSyncConfig,
        traceId: String,
        operationType: String,
        method: String,
        url: String
    ): Map<String, String>? {
        val authHeaders = buildAuthHeaders(config)
        if (authHeaders == null) {
            val reason = when (config.authMode) {
                WordPressSyncAuthMode.SMART_ADVISOR_API_KEY ->
                    "مفتاح المصادقة (X-SA-API-Key) غير محفوظ لمزامنة ووردبريس."
                WordPressSyncAuthMode.WP_APPLICATION_PASSWORD ->
                    "اسم مستخدم ووردبريس أو كلمة مرور التطبيق غير مضبوطين."
            }
            DiagnosticNetworkRecorder.recordPreSendBlocked(
                logger = diagnosticLogger,
                traceId = traceId,
                operationType = operationType,
                method = method,
                rawUrl = url,
                errorCode = "wp_missing_credentials",
                reasonAr = reason
            )
            return null
        }

        val attachedHeaderName = if (config.authMode == WordPressSyncAuthMode.SMART_ADVISOR_API_KEY) {
            SmartAdvisorAuthResolver.HEADER_API_KEY
        } else {
            "Authorization"
        }
        DiagnosticNetworkRecorder.recordHeaderAttached(
            logger = diagnosticLogger,
            traceId = traceId,
            operationType = operationType,
            method = method,
            rawUrl = url,
            headerName = attachedHeaderName
        )

        return authHeaders + mapOf(
            "Accept" to "application/json",
            DiagnosticSanitizer.HEADER_TRACE_ID to traceId
        )
    }

    internal fun buildAuthHeaders(config: WordPressSyncConfig): Map<String, String>? {
        val secret = secretLookup(config.secretVaultRef).trim()
        return when (config.authMode) {
            WordPressSyncAuthMode.SMART_ADVISOR_API_KEY -> {
                if (secret.isEmpty()) return null
                mapOf(SmartAdvisorAuthResolver.HEADER_API_KEY to secret)
            }
            WordPressSyncAuthMode.WP_APPLICATION_PASSWORD -> {
                val user = config.username.trim()
                if (user.isEmpty() || secret.isEmpty()) return null
                val rawToken = "$user:$secret".toByteArray(Charsets.UTF_8)
                val encoded = Base64.getEncoder().encodeToString(rawToken)
                mapOf("Authorization" to "Basic $encoded")
            }
        }
    }

    private fun currentSecrets(config: WordPressSyncConfig): List<String> {
        val secret = secretLookup(config.secretVaultRef).trim()
        return if (secret.length >= 4) listOf(secret) else emptyList()
    }

    private fun missingAuthFailure(): WordPressRulesRemoteState =
        WordPressRulesRemoteState(
            ok = false,
            statusCode = -1,
            error = "بيانات المصادقة لووردبريس غير مضبوطة. يرجى إدخال مفتاح API أو بيانات كلمة مرور التطبيقات.",
            errorCode = "wp_missing_credentials"
        )

    private fun HttpTransport.Result.Failure.bodyOrNullSafe(fallback: String): String = fallback

    private fun JsonObject.stringField(vararg keys: String): String {
        for (key in keys) {
            val el = this[key] ?: continue
            val content = runCatching { el.jsonPrimitive.contentOrNull }.getOrNull()
            if (!content.isNullOrBlank()) return content
        }
        return ""
    }

    private fun JsonObject.boolField(vararg keys: String): Boolean? {
        for (key in keys) {
            val prim = this[key]?.let { runCatching { it.jsonPrimitive }.getOrNull() } ?: continue
            prim.booleanOrNull?.let { return it }
            when (prim.contentOrNull?.trim()?.lowercase()) {
                "1", "true", "yes" -> return true
                "0", "false", "no" -> return false
            }
        }
        return null
    }

    private fun JsonObject.intField(vararg keys: String): Int? {
        for (key in keys) {
            val prim = this[key]?.let { runCatching { it.jsonPrimitive }.getOrNull() } ?: continue
            prim.intOrNull?.let { return it }
            prim.contentOrNull?.trim()?.toIntOrNull()?.let { return it }
        }
        return null
    }

    private fun JsonObject.longField(vararg keys: String): Long? {
        for (key in keys) {
            val prim = this[key]?.let { runCatching { it.jsonPrimitive }.getOrNull() } ?: continue
            prim.longOrNull?.let { return it }
            prim.contentOrNull?.trim()?.toLongOrNull()?.let { return it }
        }
        return null
    }

    companion object {
        const val MAX_SYNC_RULES = 200
        const val MAX_KEYWORD_LENGTH = 500
        const val MAX_REPLY_LENGTH = 4000

        private val SAFE_RULE_ID_REGEX = Regex("^[A-Za-z0-9_.:-]{1,80}$")

        private fun parseUri(raw: String): URI? =
            runCatching { URI(raw.trim()) }.getOrNull()?.takeIf { !it.host.isNullOrBlank() }

        internal fun normalizeMatchType(raw: String): String {
            val upper = raw.trim().uppercase()
            return MatchType.entries.firstOrNull { it.name == upper }?.name ?: MatchType.CONTAINS.name
        }

        internal fun normalizeReplyType(raw: String): String {
            return when (raw.trim().uppercase()) {
                ReplyRuleEntity.REPLY_TYPE_IMAGE -> ReplyRuleEntity.REPLY_TYPE_IMAGE
                ReplyRuleEntity.REPLY_TYPE_BOTH -> ReplyRuleEntity.REPLY_TYPE_BOTH
                ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY -> ReplyRuleEntity.REPLY_TYPE_QUICK_REPLY
                else -> ReplyRuleEntity.REPLY_TYPE_TEXT
            }
        }

        internal fun normalizeEpochMs(rawTimestamp: Long): Long {
            if (rawTimestamp <= 0L) return 0L
            return if (rawTimestamp < 10_000_000_000L) rawTimestamp * 1_000L else rawTimestamp
        }

        internal fun sanitizeRemoteImageUri(raw: String?): String? {
            val clean = raw?.trim().orEmpty()
            if (clean.isEmpty()) return null
            val uri = parseUri(clean) ?: return null
            val scheme = uri.scheme?.lowercase().orEmpty()
            if (scheme != "https" && scheme != "http") return null
            val host = uri.host?.trim()?.lowercase().orEmpty()
            if (host.isEmpty() || isDisallowedHost(host)) return null
            return clean
        }

        internal fun isDisallowedHost(host: String): Boolean {
            val clean = host.trim().lowercase().removeSurrounding("[", "]")
            if (clean.isEmpty()) return true
            if (clean == "localhost" ||
                clean == "0.0.0.0" ||
                clean == "::1" ||
                clean.endsWith(".local") ||
                clean.endsWith(".internal")
            ) {
                return true
            }
            // Fast check for IPv4 literals (private, loopback, link-local / cloud metadata)
            val ipv4Parts = clean.split('.')
            if (ipv4Parts.size == 4 && ipv4Parts.all { it.toIntOrNull() in 0..255 }) {
                val addr = runCatching { InetAddress.getByName(clean) }.getOrNull() ?: return true
                return addr.isLoopbackAddress ||
                    addr.isSiteLocalAddress ||
                    addr.isLinkLocalAddress ||
                    addr.isAnyLocalAddress
            }
            return false
        }
    }
}
