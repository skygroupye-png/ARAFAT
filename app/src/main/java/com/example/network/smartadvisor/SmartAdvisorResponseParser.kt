package com.example.network.smartadvisor

import com.example.engine.CategoryCardPayload
import com.example.engine.ProductMessage
import com.example.engine.ResponseType
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull

/**
 * Defensive JSON parser and response-type classifier for Smart Advisor
 * `/whatsapp/reply` and `/whatsapp/assistant/knowledge` responses.
 */
object SmartAdvisorResponseParser {

    data class ParsedPayload(
        val responseType: ResponseType,
        val products: List<ProductMessage> = emptyList(),
        val selectedProduct: ProductMessage? = null,
        val replyText: String = "",
        val suggestedReply: String = "",
        val storeName: String = "",
        val intent: String = "general",
        val categoryId: Long? = null,
        val categoryName: String = "",
        val categoryUrl: String? = null,
        val parentCategoryId: Long? = null,
        val parentCategoryName: String = "",
        val categoryPath: String = "",
        val categoryLevel: Int = 0,
        val clarificationNeeded: Boolean = false,
        val productNotFound: Boolean = false,
        val exactProductMatched: Boolean = false,
        val requestedProductName: String = "",
        val categoryCard: CategoryCardPayload? = null,
        val apiVersion: String = "",
        val serverResponseType: String = "",
        val structuredQuestion: SmartAdvisorClient.SaStructuredQuestion? = null,
        val activeContext: SmartAdvisorClient.SaActiveContext? = null,
        val cardTemplate: SmartAdvisorClient.SaCardTemplateConfig = SmartAdvisorClient.SaCardTemplateConfig(),
        val hasExplicitCardTemplate: Boolean = false
    )

    private val json = Json { ignoreUnknownKeys = true }

    private val CATEGORY_INTENTS = setOf("CATEGORY_BROWSE", "CATEGORY_LINK")
    private val COMPARISON_INTENTS = setOf("PRODUCT_COMPARE", "PRODUCT_COMPARISON")

    fun parseReplyEndpoint(
        body: String,
        preferredReplyKey: String = "reply",
        fallbackStoreName: String = "",
        selectedProductId: Long? = null
    ): ParsedPayload? {
        val root = runCatching { json.parseToJsonElement(body) as? JsonObject }.getOrNull()
            ?: return null
        val dataObj = (root["data"] as? JsonObject) ?: root

        val storeName = firstNonBlank(
            str(root["store_name"]),
            str(dataObj["store_name"]),
            fallbackStoreName
        )
        val intent = firstNonBlank(
            str(root["intent"]),
            str(dataObj["intent"]),
            "general"
        )
        val categoryId = (root["category_id"] ?: dataObj["category_id"])?.jsonPrimitive?.longOrNull
        val categoryName = firstNonBlank(
            str(root["category_name"]),
            str(dataObj["category_name"])
        )
        val categoryUrl = firstNonBlank(
            str(root["category_url"]),
            str(dataObj["category_url"])
        ).takeIf { ProductMessage.isValidWebUrl(it) }
        val parentCategoryId = (root["parent_category_id"] ?: dataObj["parent_category_id"])?.jsonPrimitive?.longOrNull
        val parentCategoryName = firstNonBlank(
            str(root["parent_category_name"]),
            str(dataObj["parent_category_name"])
        )
        val categoryPath = firstNonBlank(
            str(root["category_path"]),
            str(dataObj["category_path"])
        )
        val categoryLevel = (root["category_level"] ?: dataObj["category_level"])?.jsonPrimitive?.intOrNull ?: 0
        val clarificationNeeded = (root["clarification_needed"] ?: dataObj["clarification_needed"])
            ?.jsonPrimitive?.booleanOrNull == true
        val resolvedSelectedProductId = selectedProductId
            ?: (root["selected_product_id"] ?: dataObj["selected_product_id"])?.jsonPrimitive?.longOrNull
        val productNotFound = (root["product_not_found"] ?: dataObj["product_not_found"])
            ?.jsonPrimitive?.booleanOrNull == true
        val exactProductMatched = (root["exact_product_matched"] ?: dataObj["exact_product_matched"])
            ?.jsonPrimitive?.booleanOrNull == true
        val requestedProductName = firstNonBlank(
            str(root["requested_product_name"]),
            str(dataObj["requested_product_name"])
        )
        val parsedCategoryCard = parseCategoryCardObject(
            (root["category_card"] as? JsonObject) ?: (dataObj["category_card"] as? JsonObject)
        )
        val categoryImage = firstNonBlank(
            str(root["category_image"]),
            str(dataObj["category_image"]),
            parsedCategoryCard?.imageUrl.orEmpty()
        ).takeIf { ProductMessage.isValidProductImageUrl(it) }

        val rawProducts = extractProducts(root, dataObj, storeName)

        val directReply = firstNonBlank(
            extractNestedText(root, preferredReplyKey),
            str(root["reply"]),
            str(dataObj["reply"]),
            str(root["text"]),
            str(root["message"]),
            str(root["suggested_reply"]),
            str(dataObj["suggested_reply"])
        )
        val suggested = firstNonBlank(
            str(root["suggested_reply"]),
            str(dataObj["suggested_reply"]),
            directReply
        )
        val apiVersion = firstNonBlank(
            str(root["api_version"]),
            str(dataObj["api_version"])
        )
        val serverResponseType = firstNonBlank(
            str(root["response_type"]),
            str(dataObj["response_type"])
        )
        val structuredQuestion = parseStructuredQuestion(
            (root["question"] as? JsonObject) ?: (dataObj["question"] as? JsonObject)
        )
        val ctxObj = (root["active_context"] as? JsonObject) ?: (dataObj["active_context"] as? JsonObject)
        val cardTemplateObj = (root["card_template"] as? JsonObject) ?: (dataObj["card_template"] as? JsonObject)
        val parsedCardTemplate = SmartAdvisorClient.parseCardTemplateObject(cardTemplateObj)

        val classified = classifyPayload(
            intent = intent,
            products = rawProducts,
            replyText = directReply,
            suggestedReply = suggested,
            storeName = storeName,
            categoryId = categoryId,
            categoryName = categoryName,
            categoryUrl = categoryUrl,
            parentCategoryId = parentCategoryId,
            parentCategoryName = parentCategoryName,
            categoryPath = categoryPath,
            categoryLevel = categoryLevel,
            clarificationNeeded = clarificationNeeded,
            selectedProductId = resolvedSelectedProductId,
            productNotFound = productNotFound,
            exactProductMatched = exactProductMatched,
            requestedProductName = requestedProductName,
            categoryCard = parsedCategoryCard,
            categoryImage = categoryImage,
            apiVersion = apiVersion,
            serverResponseType = serverResponseType,
            structuredQuestion = structuredQuestion,
            cardTemplate = parsedCardTemplate,
            hasExplicitCardTemplate = cardTemplateObj != null
        )
        val parsedActiveCtx = buildActiveContextFromReply(
            ctxObj = ctxObj,
            classified = classified
        )
        return if (parsedActiveCtx != null) classified.copy(activeContext = parsedActiveCtx) else classified
    }

    private fun buildActiveContextFromReply(
        ctxObj: JsonObject?,
        classified: ParsedPayload
    ): SmartAdvisorClient.SaActiveContext? {
        val ctxCatName = ctxObj?.get("category_name")?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
        val ctxCatUrl = ctxObj?.get("category_url")?.jsonPrimitive?.contentOrNull?.trim()
            ?.takeIf { ProductMessage.isValidWebUrl(it) }
        val isCtxJunk = com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(ctxCatName) ||
            com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(ctxCatUrl)
        val effCatName = if (isCtxJunk) classified.categoryName else ctxCatName.ifBlank { classified.categoryName }
        val effCatUrl = if (isCtxJunk) classified.categoryUrl else (ctxCatUrl ?: classified.categoryUrl)
        val effCatId = ctxObj?.get("category_id")?.jsonPrimitive?.longOrNull ?: classified.categoryId
        val effClarify = ctxObj?.get("clarification_needed")?.jsonPrimitive?.booleanOrNull ?: classified.clarificationNeeded
        val effProductType = ctxObj?.get("product_type")?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
        val effConceptKey = ctxObj?.get("concept_key")?.jsonPrimitive?.contentOrNull?.trim().orEmpty()
        val shownIds = (ctxObj?.get("shown_product_ids") as? JsonArray)
            ?.mapNotNull { it.jsonPrimitive.longOrNull }
            ?: classified.products.mapNotNull { it.productId }

        val hasData = !isCtxJunk && (effCatId != null || effCatName.isNotBlank() || effProductType.isNotBlank() || shownIds.isNotEmpty() || effClarify)
        if (!hasData) return null
        return SmartAdvisorClient.SaActiveContext(
            rawJson = ctxObj?.toString() ?: "{}",
            categoryId = effCatId,
            categoryName = effCatName,
            categoryUrl = effCatUrl,
            productType = effProductType,
            shownProductIds = shownIds,
            parentCategoryId = classified.parentCategoryId,
            parentCategoryName = classified.parentCategoryName,
            categoryPath = classified.categoryPath,
            categoryLevel = classified.categoryLevel,
            conceptKey = effConceptKey,
            clarificationNeeded = effClarify
        )
    }

    fun parseKnowledgeItems(
        itemsJson: String,
        storeName: String = "",
        intent: String = "general",
        summary: String = "",
        categoryUrl: String? = null,
        selectedProductId: Long? = null,
        categoryId: Long? = null,
        categoryName: String = "",
        parentCategoryId: Long? = null,
        parentCategoryName: String = "",
        categoryPath: String = "",
        categoryLevel: Int = 0,
        clarificationNeeded: Boolean = false,
        productNotFound: Boolean = false,
        exactProductMatched: Boolean = false,
        requestedProductName: String = "",
        categoryCard: CategoryCardPayload? = null,
        categoryImage: String? = null,
        apiVersion: String = "",
        serverResponseType: String = "",
        structuredQuestion: SmartAdvisorClient.SaStructuredQuestion? = null,
        cardTemplate: SmartAdvisorClient.SaCardTemplateConfig = SmartAdvisorClient.SaCardTemplateConfig(),
        hasExplicitCardTemplate: Boolean = false
    ): ParsedPayload {
        val arr = runCatching {
            if (itemsJson.isBlank()) null else json.parseToJsonElement(itemsJson) as? JsonArray
        }.getOrNull()

        val products = arr?.mapNotNull { el ->
            (el as? JsonObject)?.let { parseProductObject(it, storeName) }
        }.orEmpty()

        return classifyPayload(
            intent = intent,
            products = products,
            replyText = summary,
            suggestedReply = summary,
            storeName = storeName,
            categoryId = categoryId,
            categoryName = categoryName,
            categoryUrl = categoryUrl?.takeIf { ProductMessage.isValidWebUrl(it) },
            parentCategoryId = parentCategoryId,
            parentCategoryName = parentCategoryName,
            categoryPath = categoryPath,
            categoryLevel = categoryLevel,
            clarificationNeeded = clarificationNeeded,
            selectedProductId = selectedProductId,
            productNotFound = productNotFound,
            exactProductMatched = exactProductMatched,
            requestedProductName = requestedProductName,
            categoryCard = categoryCard,
            categoryImage = categoryImage,
            apiVersion = apiVersion,
            serverResponseType = serverResponseType,
            structuredQuestion = structuredQuestion,
            cardTemplate = cardTemplate,
            hasExplicitCardTemplate = hasExplicitCardTemplate
        )
    }

    fun classifyPayload(
        intent: String,
        products: List<ProductMessage>,
        replyText: String,
        suggestedReply: String = replyText,
        storeName: String = "",
        categoryId: Long? = null,
        categoryName: String = "",
        categoryUrl: String? = null,
        parentCategoryId: Long? = null,
        parentCategoryName: String = "",
        categoryPath: String = "",
        categoryLevel: Int = 0,
        clarificationNeeded: Boolean = false,
        selectedProductId: Long? = null,
        productNotFound: Boolean = false,
        exactProductMatched: Boolean = false,
        requestedProductName: String = "",
        categoryCard: CategoryCardPayload? = null,
        categoryImage: String? = null,
        apiVersion: String = "",
        serverResponseType: String = "",
        structuredQuestion: SmartAdvisorClient.SaStructuredQuestion? = null,
        cardTemplate: SmartAdvisorClient.SaCardTemplateConfig = SmartAdvisorClient.SaCardTemplateConfig(),
        hasExplicitCardTemplate: Boolean = false
    ): ParsedPayload {
        val normalizedIntent = intent.trim().uppercase()
        val isJunkCategory = com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(categoryName) ||
            com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(categoryUrl) ||
            com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(categoryCard?.title) ||
            com.example.engine.ExternalReplyQualityGuard.isUncategorizedTextOrUrl(categoryCard?.url)
        val safeCategoryName = if (isJunkCategory) "" else categoryName
        val safeCategoryUrl = if (isJunkCategory) null else categoryUrl
        val resolvedCardImage = categoryCard?.imageUrl?.takeIf { ProductMessage.isValidProductImageUrl(it) }
            ?: categoryImage?.takeIf { ProductMessage.isValidProductImageUrl(it) }
        val effectiveCategoryCard = when {
            !cardTemplate.showCategoryCard -> null
            isJunkCategory -> null
            clarificationNeeded -> null
            exactProductMatched && !productNotFound -> null
            categoryCard != null && categoryCard.isValid() -> {
                val baseImg = if (categoryCard.imageUrl.isNullOrBlank() && resolvedCardImage != null) {
                    resolvedCardImage
                } else {
                    categoryCard.imageUrl
                }
                categoryCard.copy(
                    imageUrl = if (cardTemplate.showCategoryImage) baseImg else null,
                    productCount = if (cardTemplate.showCategoryCount) categoryCard.productCount else 0,
                    ctaLabel = categoryCard.ctaLabel.takeIf { it.isNotBlank() && it != "عرض التصنيف" }
                        ?: cardTemplate.categoryCtaLabel
                )
            }
            (productNotFound || normalizedIntent in CATEGORY_INTENTS) &&
                safeCategoryUrl != null &&
                ProductMessage.isValidWebUrl(safeCategoryUrl) &&
                safeCategoryName.isNotBlank() -> CategoryCardPayload(
                categoryId = categoryId,
                title = safeCategoryName,
                subtitle = categoryPath.ifBlank { parentCategoryName },
                url = safeCategoryUrl,
                imageUrl = if (cardTemplate.showCategoryImage) resolvedCardImage else null,
                productCount = 0,
                ctaLabel = cardTemplate.categoryCtaLabel
            )
            else -> null
        }

        // 1. Category browse / link MUST never turn into product images.
        // If clarification is needed without a resolved URL, keep as TEXT_MESSAGE so we don't emit empty link payloads.
        if (normalizedIntent in CATEGORY_INTENTS) {
            val catResponseType = if (clarificationNeeded && safeCategoryUrl == null) {
                ResponseType.TEXT_MESSAGE
            } else {
                ResponseType.CATEGORY_LINK
            }
            return ParsedPayload(
                responseType = catResponseType,
                products = emptyList(),
                selectedProduct = null,
                replyText = replyText,
                suggestedReply = suggestedReply,
                storeName = storeName,
                intent = intent,
                categoryId = categoryId,
                categoryName = safeCategoryName,
                categoryUrl = safeCategoryUrl,
                parentCategoryId = parentCategoryId,
                parentCategoryName = parentCategoryName,
                categoryPath = categoryPath,
                categoryLevel = categoryLevel,
                clarificationNeeded = clarificationNeeded,
                productNotFound = productNotFound,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                categoryCard = effectiveCategoryCard,
                apiVersion = apiVersion,
                serverResponseType = serverResponseType,
                structuredQuestion = structuredQuestion,
                cardTemplate = cardTemplate,
                hasExplicitCardTemplate = hasExplicitCardTemplate
            )
        }

        // 2. Product comparison MUST remain comparison text (never random images).
        if (normalizedIntent in COMPARISON_INTENTS) {
            return ParsedPayload(
                responseType = ResponseType.PRODUCT_COMPARISON,
                products = products,
                selectedProduct = null,
                replyText = replyText,
                suggestedReply = suggestedReply,
                storeName = storeName,
                intent = intent,
                categoryId = categoryId,
                categoryName = safeCategoryName,
                categoryUrl = safeCategoryUrl,
                parentCategoryId = parentCategoryId,
                parentCategoryName = parentCategoryName,
                categoryPath = categoryPath,
                categoryLevel = categoryLevel,
                clarificationNeeded = clarificationNeeded,
                productNotFound = productNotFound,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                categoryCard = effectiveCategoryCard,
                apiVersion = apiVersion,
                serverResponseType = serverResponseType,
                structuredQuestion = structuredQuestion,
                cardTemplate = cardTemplate,
                hasExplicitCardTemplate = hasExplicitCardTemplate
            )
        }

        // 3. Explicit selected product (from AI Orchestrator or backend exact match) if verified with valid image
        if (!productNotFound && selectedProductId != null) {
            val picked = products.firstOrNull { it.productId == selectedProductId }
            if (picked != null && picked.canSendAsImage()) {
                val caption = picked.buildCaption()
                return ParsedPayload(
                    responseType = ResponseType.PRODUCT_IMAGE,
                    products = products,
                    selectedProduct = picked,
                    replyText = caption.ifBlank { replyText },
                    suggestedReply = suggestedReply,
                    storeName = storeName,
                    intent = intent,
                    categoryId = categoryId,
                    categoryName = safeCategoryName,
                    categoryUrl = safeCategoryUrl,
                    parentCategoryId = parentCategoryId,
                    parentCategoryName = parentCategoryName,
                    categoryPath = categoryPath,
                    categoryLevel = categoryLevel,
                    clarificationNeeded = clarificationNeeded,
                    productNotFound = false,
                    exactProductMatched = exactProductMatched,
                    requestedProductName = requestedProductName,
                    apiVersion = apiVersion,
                    serverResponseType = serverResponseType,
                    structuredQuestion = structuredQuestion,
                    cardTemplate = cardTemplate,
                    hasExplicitCardTemplate = hasExplicitCardTemplate
                )
            }
        }

        // 4. Single product -> PRODUCT_IMAGE only if image URL is valid & non-placeholder (and not an alternative fallback for missing item)
        if (!productNotFound && products.size == 1) {
            val single = products.first()
            if (single.canSendAsImage()) {
                val caption = single.buildCaption()
                return ParsedPayload(
                    responseType = ResponseType.PRODUCT_IMAGE,
                    products = products,
                    selectedProduct = single,
                    replyText = caption.ifBlank { replyText },
                    suggestedReply = suggestedReply,
                    storeName = storeName,
                    intent = intent,
                    categoryId = categoryId,
                    categoryName = safeCategoryName,
                    categoryUrl = safeCategoryUrl,
                    parentCategoryId = parentCategoryId,
                    parentCategoryName = parentCategoryName,
                    categoryPath = categoryPath,
                    categoryLevel = categoryLevel,
                    clarificationNeeded = clarificationNeeded,
                    productNotFound = false,
                    exactProductMatched = exactProductMatched,
                    requestedProductName = requestedProductName,
                    apiVersion = apiVersion,
                    serverResponseType = serverResponseType,
                    structuredQuestion = structuredQuestion,
                    cardTemplate = cardTemplate,
                    hasExplicitCardTemplate = hasExplicitCardTemplate
                )
            }
            val textFallback = replyText.ifBlank { single.buildTextFallbackReply() }
            return ParsedPayload(
                responseType = ResponseType.TEXT_MESSAGE,
                products = products,
                selectedProduct = null,
                replyText = textFallback,
                suggestedReply = suggestedReply,
                storeName = storeName,
                intent = intent,
                categoryId = categoryId,
                categoryName = safeCategoryName,
                categoryUrl = safeCategoryUrl,
                parentCategoryId = parentCategoryId,
                parentCategoryName = parentCategoryName,
                categoryPath = categoryPath,
                categoryLevel = categoryLevel,
                clarificationNeeded = clarificationNeeded,
                productNotFound = false,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                apiVersion = apiVersion,
                serverResponseType = serverResponseType,
                structuredQuestion = structuredQuestion,
                cardTemplate = cardTemplate,
                hasExplicitCardTemplate = hasExplicitCardTemplate
            )
        }

        // 5. Multiple products (or 1+ alternative products when requested product was not found) -> PRODUCT_LIST text message
        if (products.size > 1 || (productNotFound && products.isNotEmpty())) {
            val effectiveText = replyText.ifBlank { formatProductListFallback(products) }
            return ParsedPayload(
                responseType = ResponseType.PRODUCT_LIST,
                products = products,
                selectedProduct = null,
                replyText = effectiveText,
                suggestedReply = suggestedReply,
                storeName = storeName,
                intent = intent,
                categoryId = categoryId,
                categoryName = safeCategoryName,
                categoryUrl = safeCategoryUrl,
                parentCategoryId = parentCategoryId,
                parentCategoryName = parentCategoryName,
                categoryPath = categoryPath,
                categoryLevel = categoryLevel,
                clarificationNeeded = clarificationNeeded,
                productNotFound = productNotFound,
                exactProductMatched = exactProductMatched,
                requestedProductName = requestedProductName,
                categoryCard = effectiveCategoryCard,
                apiVersion = apiVersion,
                serverResponseType = serverResponseType,
                structuredQuestion = structuredQuestion,
                cardTemplate = cardTemplate,
                hasExplicitCardTemplate = hasExplicitCardTemplate
            )
        }

        // 6. Plain text message
        return ParsedPayload(
            responseType = ResponseType.TEXT_MESSAGE,
            products = emptyList(),
            selectedProduct = null,
            replyText = replyText,
            suggestedReply = suggestedReply,
            storeName = storeName,
            intent = intent,
            categoryId = categoryId,
            categoryName = safeCategoryName,
            categoryUrl = safeCategoryUrl,
            parentCategoryId = parentCategoryId,
            parentCategoryName = parentCategoryName,
            categoryPath = categoryPath,
            categoryLevel = categoryLevel,
            clarificationNeeded = clarificationNeeded,
            productNotFound = productNotFound,
            exactProductMatched = exactProductMatched,
            requestedProductName = requestedProductName,
            categoryCard = effectiveCategoryCard,
            apiVersion = apiVersion,
            serverResponseType = serverResponseType,
            structuredQuestion = structuredQuestion,
            cardTemplate = cardTemplate,
            hasExplicitCardTemplate = hasExplicitCardTemplate
        )
    }

    fun parseProductObject(obj: JsonObject, defaultStoreName: String = ""): ProductMessage? {
        val name = firstNonBlank(
            str(obj["name"]),
            str(obj["title"]),
            str(obj["product_name"])
        ).let { ProductMessage.normalizeInlineText(it) }
        if (name.isEmpty()) return null

        val id = (obj["id"] ?: obj["product_id"])?.jsonPrimitive?.longOrNull
        val rawImage = extractProductImageUrl(obj)?.takeIf { ProductMessage.isValidProductImageUrl(it) }
        val galleryUrls = extractGalleryImageUrls(obj)
        val effectivePrimaryImage = rawImage ?: galleryUrls.firstOrNull()
        val rawPrice = firstNonBlank(
            str(obj["price"]),
            str(obj["price_html"]),
            obj["price_numeric"]?.jsonPrimitive?.doubleOrNull?.takeIf { it > 0.0 }?.let { num ->
                if (num % 1.0 == 0.0) num.toLong().toString() else num.toString()
            }.orEmpty()
        )
        val currency = str(obj["currency"]).trim().takeIf { it.isNotEmpty() }
        val desc = firstNonBlank(
            str(obj["short_description"]),
            str(obj["description"])
        ).takeIf { it.isNotBlank() }?.let { ProductMessage.normalizeBlockText(it) }
            ?.takeIf { it.isNotBlank() }

        val url = firstNonBlank(
            str(obj["url"]),
            str(obj["permalink"]),
            str(obj["product_url"])
        ).takeIf { ProductMessage.isValidWebUrl(it) }

        val itemStoreName = firstNonBlank(
            str(obj["store_name"]),
            defaultStoreName
        )
        val priceNumeric = obj["price_numeric"]?.jsonPrimitive?.doubleOrNull?.takeIf { it > 0.0 }
            ?: Regex("""\d+(?:\.\d+)?""").find(rawPrice)?.value?.toDoubleOrNull()
        val isAlternative = obj["is_alternative"]?.jsonPrimitive?.booleanOrNull == true ||
            str(obj["alternative_for"]).isNotBlank()
        val alternativeFor = str(obj["alternative_for"]).takeIf { it.isNotBlank() }
        val alternativeReasons = (obj["alternative_reasons"] as? JsonArray)
            ?.mapNotNull { it.jsonPrimitive.contentOrNull?.trim()?.takeIf(String::isNotEmpty) }
            .orEmpty()

        return ProductMessage(
            productId = id,
            storeName = ProductMessage.normalizeInlineText(itemStoreName),
            imageUrl = effectivePrimaryImage,
            productName = name,
            price = rawPrice.takeIf { it.isNotBlank() },
            currency = currency,
            shortDescription = desc,
            productUrl = url,
            isAlternative = isAlternative,
            alternativeFor = alternativeFor,
            alternativeReasons = alternativeReasons,
            priceNumeric = priceNumeric,
            galleryImageUrls = galleryUrls
        )
    }

    fun parseCategoryCardObject(obj: JsonObject?): CategoryCardPayload? {
        if (obj == null) return null
        val title = firstNonBlank(str(obj["title"]), str(obj["name"]))
        val url = str(obj["url"])
        if (title.isBlank() || !ProductMessage.isValidWebUrl(url)) return null
        val catId = (obj["category_id"] ?: obj["id"])?.jsonPrimitive?.longOrNull
        val subtitle = str(obj["subtitle"])
        val image = firstNonBlank(
            str(obj["image"]),
            str(obj["image_url"]),
            str(obj["thumbnail"])
        ).takeIf { ProductMessage.isValidProductImageUrl(it) }
        val count = obj["product_count"]?.jsonPrimitive?.intOrNull ?: 0
        val rawCta = str(obj["cta_label"])
        val ctaLabel = if (rawCta.isBlank() || rawCta == "تصفح التصنيف") "عرض التصنيف" else rawCta
        return CategoryCardPayload(
            categoryId = catId,
            title = ProductMessage.normalizeInlineText(title),
            subtitle = ProductMessage.normalizeInlineText(subtitle),
            url = url,
            imageUrl = image,
            productCount = count.coerceAtLeast(0),
            ctaLabel = ProductMessage.normalizeInlineText(ctaLabel)
        )
    }

    fun parseStructuredQuestion(obj: JsonObject?): SmartAdvisorClient.SaStructuredQuestion? {
        if (obj == null) return null
        val questionKey = firstNonBlank(str(obj["question_key"]), str(obj["key"]))
        if (questionKey.isBlank()) return null
        val intentKey = firstNonBlank(str(obj["intent_key"]), questionKey)
        val ask = str(obj["ask"])
        val rawInputType = firstNonBlank(str(obj["input_type"]), str(obj["type"]), "text")
        val quickReplies = (obj["quick_replies"] as? JsonArray)?.mapNotNull { el ->
            when (el) {
                is JsonObject -> {
                    val v = firstNonBlank(str(el["value"]), str(el["label"]))
                    val l = firstNonBlank(str(el["label"]), v)
                    if (v.isBlank() && l.isBlank()) null else SmartAdvisorClient.SaQuickReply(v, l)
                }
                else -> {
                    val s = str(el)
                    if (s.isBlank()) null else SmartAdvisorClient.SaQuickReply(s, s)
                }
            }
        }.orEmpty()

        return SmartAdvisorClient.SaStructuredQuestion(
            questionKey = questionKey,
            intentKey = intentKey,
            ask = ask,
            inputType = rawInputType,
            quickReplies = quickReplies,
            allowFreeText = obj["allow_free_text"]?.jsonPrimitive?.booleanOrNull ?: true,
            required = obj["required"]?.jsonPrimitive?.booleanOrNull ?: true,
            isDynamic = obj["is_dynamic"]?.jsonPrimitive?.booleanOrNull == true
        )
    }

    private fun extractProducts(
        root: JsonObject,
        dataObj: JsonObject,
        storeName: String
    ): List<ProductMessage> {
        val arrayCandidates = listOfNotNull(
            root["products"] as? JsonArray,
            root["items"] as? JsonArray,
            dataObj["products"] as? JsonArray,
            dataObj["items"] as? JsonArray
        )
        val arrayProducts = arrayCandidates.firstOrNull()?.mapNotNull { el ->
            (el as? JsonObject)?.let { parseProductObject(it, storeName) }
        }.orEmpty()
        if (arrayProducts.isNotEmpty()) return arrayProducts

        val singleObj = (root["product"] as? JsonObject) ?: (dataObj["product"] as? JsonObject)
        if (singleObj != null) {
            val single = parseProductObject(singleObj, storeName)
            if (single != null) return listOf(single)
        }
        return emptyList()
    }

    private fun extractProductImageUrl(obj: JsonObject): String? {
        val candidates = listOf(
            str(obj["image"]),
            str(obj["image_url"]),
            str(obj["thumbnail"]),
            str(obj["featured_image"])
        ).filter { it.isNotBlank() }
        candidates.firstOrNull { ProductMessage.isValidProductImageUrl(it) }?.let { return it }

        val imagesArr = obj["images"] as? JsonArray
        imagesArr?.forEach { entry ->
            val candidate = when (entry) {
                is JsonObject -> firstNonBlank(str(entry["src"]), str(entry["url"]), str(entry["image"]))
                else -> entry.jsonPrimitive.contentOrNull?.trim().orEmpty()
            }
            if (ProductMessage.isValidProductImageUrl(candidate)) return candidate
        }
        return null
    }

    private fun extractGalleryImageUrls(obj: JsonObject): List<String> {
        val collected = linkedSetOf<String>()
        listOf(
            str(obj["image"]),
            str(obj["image_url"]),
            str(obj["thumbnail"]),
            str(obj["featured_image"])
        ).forEach { candidate ->
            if (ProductMessage.isValidProductImageUrl(candidate)) {
                collected += candidate.trim()
            }
        }
        val imagesArr = obj["images"] as? JsonArray
        imagesArr?.forEach { entry ->
            val candidate = when (entry) {
                is JsonObject -> firstNonBlank(str(entry["src"]), str(entry["url"]), str(entry["image"]))
                else -> entry.jsonPrimitive.contentOrNull?.trim().orEmpty()
            }
            if (ProductMessage.isValidProductImageUrl(candidate)) {
                collected += candidate.trim()
            }
        }
        return collected.toList()
    }

    private fun formatProductListFallback(products: List<ProductMessage>): String {
        return buildString {
            append("إليك المنتجات المتوفرة:\n")
            products.take(5).forEach { p ->
                append("• ").append(p.productName)
                ProductMessage.formatPriceLine(p.price, p.currency)?.let {
                    append(" — ").append(it)
                }
                p.productUrl?.let { append("\n").append(it) }
                append('\n')
            }
        }.trim()
    }

    private fun extractNestedText(obj: JsonObject, dotPath: String): String {
        val parts = dotPath.split('.').map { it.trim() }.filter { it.isNotEmpty() }
        var cur: JsonElement? = obj
        for (p in parts) {
            cur = (cur as? JsonObject)?.get(p)
        }
        return str(cur)
    }

    private fun str(element: JsonElement?): String {
        val prim = element as? kotlinx.serialization.json.JsonPrimitive ?: return ""
        return prim.contentOrNull?.trim().orEmpty()
    }

    private fun firstNonBlank(vararg values: String): String {
        return values.firstOrNull { it.isNotBlank() }?.trim().orEmpty()
    }
}
