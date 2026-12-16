package com.example.engine

import com.example.network.smartadvisor.SmartAdvisorResponseParser

/**
 * Deterministic conversational intent & response quality guard for external
 * Smart Advisor / Webhook replies and pre-dispatch validation.
 *
 * Prevents:
 * 1. Sending short acknowledgments ("تم"), timing questions ("ومتي", "متى بيتوفر"),
 *    or restock-notification requests ("بس يتوفر عندكم كلموني") as literal product searches.
 * 2. Recommending uncategorized junk categories ("لا يوجد تصنيف", without-dashtabandi).
 * 3. Semantic category/product mismatches (e.g. "أطباق الصابون" / hardware for "صابون" skincare).
 * 4. Irrelevant "بحثنا لك عن ..." fallback lists that have zero overlap with the requested item.
 * 5. Broken "يمكنك زيارة الرابط" claims when no URL is included in the reply.
 */
object ExternalReplyQualityGuard {

    enum class FollowUpKind {
        NONE,
        ACKNOWLEDGMENT,
        RESTOCK_NOTIFY_REQUEST,
        RESTOCK_TIMING_OR_AVAILABILITY,
        IMAGE_FOLLOWUP,
        PRICE_FOLLOWUP,
        ADDRESS_OR_DELIVERY_LOCATION,
        ORDER_SELECTION_CONFIRMATION,
        UNCLEAR_CHATTER
    }

    data class PreExternalEvaluation(
        val followUpKind: FollowUpKind = FollowUpKind.NONE,
        val shortCircuitReply: String? = null,
        val rewrittenOutboundQuery: String? = null,
        val activeProductHint: String = ""
    )

    data class ExternalPayloadEvaluation(
        val replyText: String,
        val suppressedProductCard: Boolean = false,
        val suppressedCategoryCard: Boolean = false,
        val repairReason: String = ""
    )

    data class ExternalPayloadInspection(
        val isValid: Boolean = true,
        val anomalyReason: String = "",
        val warnings: List<String> = emptyList(),
        val suppressUncategorizedCategoryCard: Boolean = false
    )

    private val DIACRITICS_AND_TATWEEL = Regex("[\u064B-\u065F\u0670\u0640]")
    private val NON_WORD_AR_EN = Regex("""[^\p{L}\p{N}\s]+""")
    private val URL_REGEX = Regex("""https?://[^\s)\]>]+""", RegexOption.IGNORE_CASE)

    private val ACKNOWLEDGMENT_TOKENS = setOf(
        "تم", "تمام", "طيب", "ماشي", "اوك", "اوكي", "اووك", "حسنا",
        "شكرا", "مشكور", "مشكوره", "يعطيك العافيه", "الله يعافيك",
        "تسلم", "يسلمو", "جزاك الله خير", "بالتوفيق", "الله يوفقك",
        "ok", "okay", "done", "thanks", "thank you", "ty"
    )

    private val ACKNOWLEDGMENT_WORD_PARTS = setOf(
        "تم", "تمام", "طيب", "ماشي", "اوك", "اوكي", "اووك", "حسنا",
        "شكرا", "مشكور", "مشكوره", "يعطيك", "العافيه", "الله", "يعافيك",
        "تسلم", "يسلمو", "جزاك", "خير", "بالتوفيق", "جزيلا", "لك",
        "ok", "okay", "done", "thanks", "thank", "you", "ty"
    )

    private val HONORIFIC_NOISE_WORDS = setOf(
        "اخي", "يا", "اختي", "حبيبي", "صديقي", "غالي", "عزيزي", "السمسم"
    )

    private val PURE_TIMING_OR_AVAILABILITY_TOKENS = setOf(
        "متي", "ومتي", "طيب متي", "متي طيب", "ومتي طيب",
        "متي بيتوفر", "متي يتوفر", "طيب متي بيتوفر", "طيب متي يتوفر",
        "بيتوفر", "يتوفر", "متوفر", "في عندكم", "عندكم",
        "بيتوفر عندكم طيب او لا", "يتوفر عندكم طيب او لا",
        "طيب او لا", "او لا", "موجود او لا", "متوفر او لا"
    )

    private val NOTIFY_VERBS = listOf(
        "كلموني", "بلغوني", "خبروني", "علموني", "نبهوني", "اشعروني",
        "تواصلو معي", "تواصلوا معي", "راسلوني", "ارسلو لي", "ارسلوا لي",
        "اتصلو فيني", "اتصلوا فيني", "قولو لي", "قولوا لي"
    )

    private val AVAILABILITY_CUES = listOf(
        "يتوفر", "توفر", "بيتوفر", "متوفر", "وصل", "يوصل", "يجي", "توفروه", "توفرونه",
        "من قبل", "كان عندكم", "يرجع", "بيرجع", "ضروري توفر", "لازم توفر"
    )

    private val IMAGE_FOLLOWUP_CUES = listOf(
        "صورته", "صوره له", "صور له", "ارسلي صورته", "ارسل صورته",
        "ممكن صورته", "وريني صورته", "ابغى صورته", "اشتي صورته", "صوره المنتج",
        "صوره على الطبيعه", "صورة على الطبيعة", "صوره بالطبيعه", "صورة بالطبيعة",
        "رسل لي صوره", "رسلي صوره", "ارسل لي صوره", "ممكن صوره", "صوره طبيعيه",
        "صوو", "صوور", "صؤر"
    )

    private val FACEBOOK_PAGE_AUTHOR_PREFIX_REGEX = Regex(
        """^\s*[\p{L}\p{N}._-]+(?:\s+[\p{L}\p{N}._-]+){0,3}\s*:\s+(.+)$""",
        RegexOption.DOT_MATCHES_ALL
    )

    private val META_AD_BOILERPLATE_REGEX = Regex(
        """(?:مرحب[ااً]*\s*[!،.]?\s*هل\s+يمكنني\s+الحصول\s+على\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا\s*[؟?!.]*|¡?hola!?\s*quiero\s+m[aá]s\s+informaci[oó]n[.!]?|hello!?\s*(?:can\s+i\s+get|i\s+want)\s+more\s+info(?:rmation)?(?:\s+(?:about|on)\s+this)?[?!.]*)""",
        RegexOption.IGNORE_CASE
    )

    private val RETURN_POLICY_MARKERS = listOf(
        "يرجع", "رجوع", "ارجاع", "استرجاع", "استبدال", "ترجيع", "مرتجع",
        "ما ناسب", "لو ما ناسب", "اذا ما ناسب", "ما عجبني", "سياسة الاسترجاع"
    )

    private val CURRENCY_QUESTION_REGEX = Regex(
        """(?:عمل[ةه]|سعر\s+الصرف|(?:جديد|جديده)\s+(?:ولا|او|ام)\s+(?:قديم|قديمه)|(?:قديم|قديمه)\s+(?:ولا|او|ام)\s+(?:جديد|جديده)|بالقديم|بالجديد)""",
        RegexOption.IGNORE_CASE
    )

    private val PRICE_FOLLOWUP_CUES = listOf(
        "بكم سعره", "كم سعره", "سعره كم", "بكم هو", "كم قيمته", "بكم السعر", "كم السعر", "بكم"
    )

    private val UNCATEGORIZED_MARKERS = listOf(
        "لا يوجد تصنيف",
        "بدون تصنيف",
        "غير مصنف",
        "without-dashtabandi",
        "/uncategorized"
    )

    private val SOAP_SKINCARE_TERMS = listOf("صابون", "صابونه", "صوابين", "الورس", "ورس")
    private val HARDWARE_OR_DISH_TERMS = listOf(
        "اطباق الصابون", "طبق صابون", "حامل صابون", "علبه صابون", "صحن صابون",
        "soap-dishes", "soap dish", "ادوات منزليه", "المطبخ", "جهاز او اداه",
        "/hardware/"
    )
    private val USER_WANTS_DISH_TERMS = listOf(
        "طبق", "اطباق", "صحن", "حامل", "علبه", "ستاند", "مطبخ", "ادوات منزليه", "dish", "holder"
    )

    private val SEARCH_HEADER_REGEX = Regex("""بحثنا لك عن\s*[«"]([^»"\n]+)[»"]""")

    private val ADDRESS_LOCATION_MARKERS = listOf(
        "شارع", "حاره", "جوار", "بجانب", "امام", "خلف", "جسر", "جوله",
        "شملان", "خولان", "الاصبحي", "حده", "التحرير", "الزبيري", "الستين",
        "العمري", "صنعاء", "عدن", "تعز"
    )

    private val STORE_LOCATION_QUESTION_MARKERS = listOf(
        "عنوانكم", "موقعكم", "وين المتجر", "فين المتجر", "وين محلكم", "فين محلكم", "اين يقع", "ارسل الموقع"
    )

    private val ORDER_SELECTION_MARKERS = listOf(
        "با اخذ", "باخذ", "باخذها", "قد با اخذ", "قد باخذ", "اخترت", "اخترته",
        "اخترتها", "خلاص هذا واحد", "نفرين", "واحد منه"
    )

    private val CHATTER_FRUSTRATION_MARKERS = listOf(
        "لا تربش", "تربش الدنيا", "انتبه تغير", "تغير رئيك", "تغير رايك",
        "معرفتك كبيره", "راح تلقى", "اسالك على شي معين", "على شي معين"
    )

    private val SHORT_NON_SHOPPING_FRAGMENTS = setOf(
        "اسيت", "منكم", "كلمت تعشاء", "تعشاء", "يعني هذا صغير", "يعني هذا كبير"
    )

    private val STOP_WORDS = setOf(
        "في", "من", "منكم", "على", "عن", "الي", "الى", "مع", "او", "و", "ثم", "هل", "ما", "ماذا", "ولا", "لو",
        "متي", "ومتي", "كيف", "ليش", "لماذا", "وين", "اين", "فين", "طيب", "بس", "ايوه", "نعم", "لا",
        "عندكم", "يتوفر", "بيتوفر", "توفر", "توفرو", "توفرون", "متوفر", "مافي", "ماشي", "كان", "قبل", "بعد", "هذا", "هذه", "هذي",
        "هنا", "هناك", "ممكن", "وممكن", "وومكن", "ارسلي", "ارسل", "رسل", "رسلي", "ترسل", "ابغى", "ابغ", "اريد", "اشتي", "اشت", "ابي", "بكم",
        "كم", "سعر", "السعر", "اسعار", "سعره", "عمله", "عملة", "جديد", "جديده", "قديم", "قديمه", "الاحدث", "احدث",
        "صور", "صوره", "صورته", "صوو", "صوور", "بالطبيعه", "الطبيعه", "طبيعه", "طبيعيه", "حقيقيه", "حقيقي", "تصوير",
        "طلبي", "الطلب", "طلب", "ناسب", "يناسب", "مناسب", "يرجع", "رجوع", "ارجاع", "استرجاع", "استبدال", "ترجيع", "مرتجع",
        "لكم", "لنا", "معكم", "لديكم", "يوجد", "نفس", "نفسه", "نفسها", "موقعكم", "عنوانكم", "عنوان", "موقع",
        "اعرض", "عرض", "المنتجات", "منتجات", "مقاربه", "قريبه", "مشابهه",
        "الاصلي", "اصلي", "اصل", "لو", "سمحت", "سمحتم", "علبه", "حبه", "نفر", "نفرين", "واحد",
        "ضروري", "المنتج", "منتج", "شئ", "شي", "ايه", "اي", "الو", "ااو", "سلام", "عليكم",
        "السلام", "مرحبا", "اهلا", "تم", "تمام", "توفروه", "توفرونه", "كلموني", "كلمون", "بلغوني", "بلغون", "خبروني", "خبرون",
        "خلاص", "قد", "با", "اخذ", "باخذ", "باخذها", "اخترت", "اخترته", "اخترتها", "منه", "حبتين", "قطعه", "قطعتين",
        "معرفتك", "راح", "تلقي",
        "اخي", "يا", "اختي", "حبيبي", "طويل", "عريض", "متجر", "يعني", "انتبه", "تغير", "رئيك", "رايك", "صغير", "كبير", "كبيره",
        "جوار", "شارع", "حاره", "جسر", "معلومات", "مزيد", "حول", "يمكنني", "الحصول", "حصول",
        "ارسال", "رساله", "صوتيه", "ملصق", "فيديو", "تفاعل", "بالرمز", "انتظار", "التحقق",
        "hola", "quiero", "mas", "informacion", "hello", "more", "info", "information", "about", "this", "can", "get"
    )

    private val BIDI_FORMAT_CHARS = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069]")

    fun stripFacebookPageSenderPrefix(packageName: String, rawMessage: String): String {
        val trimmed = BIDI_FORMAT_CHARS.replace(rawMessage, "").trim()
        if (packageName != "com.facebook.pages.app") return trimmed
        val match = FACEBOOK_PAGE_AUTHOR_PREFIX_REGEX.find(trimmed) ?: return trimmed
        val prefix = trimmed.substringBefore(":").trim()
        val body = match.groupValues.getOrNull(1)?.trim().orEmpty()
        if (body.isEmpty()) return trimmed
        val normPrefix = normalizeArabic(prefix)
        val nonAuthorWords = setOf("السعر", "الطلب", "العنوان", "ملاحظه", "تفاصيل", "المنتج")
        if (normPrefix in nonAuthorWords) return trimmed
        return body
    }

    fun stripMetaAdBoilerplate(rawMessage: String): String {
        return META_AD_BOILERPLATE_REGEX.replace(rawMessage, " ")
            .replace(Regex("[ \t]+"), " ")
            .replace(Regex("\\n{2,}"), "\n")
            .trim()
    }

    fun isCurrencyQuestion(rawMessage: String): Boolean {
        val norm = normalizeArabic(rawMessage)
        return CURRENCY_QUESTION_REGEX.containsMatchIn(norm)
    }

    fun isReturnPolicyQuestion(rawMessage: String): Boolean {
        val norm = normalizeArabic(rawMessage)
        return RETURN_POLICY_MARKERS.any { norm.contains(normalizeArabic(it)) }
    }

    fun normalizeArabic(raw: String): String {
        if (raw.isBlank()) return ""
        val collapsed = raw
            .replace(DIACRITICS_AND_TATWEEL, "")
            .replace('أ', 'ا')
            .replace('إ', 'ا')
            .replace('آ', 'ا')
            .replace('ى', 'ي')
            .replace('ة', 'ه')
            .replace("ؤ", "و")
            .replace("ئ", "ي")
            .replace(Regex("(.)\\1{2,}"), "$1")
        return NON_WORD_AR_EN.replace(collapsed, " ")
            .replace(Regex("\\s+"), " ")
            .trim()
            .lowercase()
    }

    fun isUncategorizedTextOrUrl(raw: String?): Boolean {
        if (raw.isNullOrBlank()) return false
        val norm = normalizeArabic(raw)
        val lower = raw.lowercase()
        return UNCATEGORIZED_MARKERS.any { marker ->
            lower.contains(marker) || norm.contains(normalizeArabic(marker))
        }
    }

    fun extractMeaningfulProductTokens(raw: String): Set<String> {
        val stripped = stripMetaAdBoilerplate(raw)
        val norm = normalizeArabic(stripped)
        if (norm.isEmpty()) return emptySet()
        return norm.split(' ')
            .asSequence()
            .filter { token ->
                val noAl = if (token.length > 3 && token.startsWith("ال")) token.substring(2) else token
                token !in STOP_WORDS && noAl !in STOP_WORDS
            }
            .map { token ->
                val noAl = if (token.length > 3 && token.startsWith("ال")) token.substring(2) else token
                noAl.trimEnd('ه', 'ي', 'ا', 'ت')
                    .ifBlank { noAl }
            }
            .filter { it.length >= 2 && it !in STOP_WORDS && normalizeArabic(it) !in STOP_WORDS }
            .toSet()
    }

    fun extractCleanProductCandidate(rawMessage: String): String {
        val withoutMeta = stripMetaAdBoilerplate(rawMessage)
        if (withoutMeta.isBlank()) return ""
        if (isCurrencyQuestion(withoutMeta) || isReturnPolicyQuestion(withoutMeta)) {
            return ""
        }
        val lines = withoutMeta.lines()
            .map { it.trim() }
            .filter { it.isNotEmpty() }
        val joined = lines.joinToString(" ")
            .replace(Regex("""[📷🎥🎬🎤🎧📄📎💟🖼️]"""), " ")
            .replace(Regex("""^(?:(?:اا+و|ا+لو|هلو|السلام عليكم|سلام عليكم|مرحبا+|اهلا+|اهلاً|صباح الخير|مساء الخير|طلبي)\s+)+"""), "")
            .replace(Regex("""(?:^|\s)(?:السلام عليكم|سلام عليكم|مرحبا|اهلا)\s+"""), " ")
            .replace(Regex("""^(?:ايوه|نعم|ايه|اي)?\s*(?:ضروري|لازم|يا ليت|يا ريت)\s+(?:توفروا|توفرو|توفر)\s+"""), "")
            .replace(Regex("""^(?:رسل لي|رسلي|ارسل لي|ارسلي|ارسل|ممكن)\s+(?:صورة|صوره|صور)\s+"""), "")
            .replace(Regex("""^(?:في عندكم|هل يوجد عندكم|هل يوجد|هل يتوفر|عندكم|ابحث عن|أبحث عن|اريد|أريد|ابي|أبي|ابغى|أبغى|اشتي|أشتي|كم السعر|كم سعر|بكم)\s+"""), "")
            .replace(Regex("""(?:^|\s+)(?:بالطبيعة|بالطبيعه|على الطبيعة|على الطبيعه|في الطبيعه|في الطبيعة|في عندكم|عندكم|وبكم.*|وومكن.*|وممكن.*|ترسلي.*|صورته.*|بسعر.*|لو سمحت.*)$"""), "")
            .replace(Regex("""(?:^|\s+)(?:بالطبيعة|بالطبيعه|على الطبيعة|على الطبيعه)\b"""), "")
            .replace(Regex("""[؟?!.,،]+$"""), "")
            .replace(Regex("\\s+"), " ")
            .trim()
        val wordCount = joined.split(' ').count { it.isNotBlank() }
        return if (extractMeaningfulProductTokens(joined).isNotEmpty() &&
            joined.length <= 45 &&
            wordCount <= 5 &&
            !joined.contains('\n')
        ) {
            joined
        } else {
            ""
        }
    }

    fun evaluatePreExternal(
        userMessage: String,
        activeProduct: String,
        hasActiveContext: Boolean,
        waitingForCategoryClarification: Boolean = false
    ): PreExternalEvaluation {
        val cleanMsg = userMessage.trim()
        if (cleanMsg.isEmpty()) return PreExternalEvaluation()
        val norm = normalizeArabic(cleanMsg)
        val productLabel = activeProduct.trim().ifBlank {
            extractCleanProductCandidate(cleanMsg)
        }

        // 1. Pure & multi-line/honorific acknowledgments ("تم", "شكراً", "طيب\nشكراً", "👍 طيب اخي")
        if (isPureAcknowledgment(cleanMsg, norm)) {
            val reply = if (productLabel.isNotBlank()) {
                "يسعدنا خدمتك دائماً! إذا احتجت أي تفاصيل إضافية بخصوص «$productLabel» أو أي منتج آخر في المتجر، أنا هنا لمساعدتك 🌹"
            } else {
                "العفو، يسعدنا تواصلك معنا دائماً! إذا احتجت أي مساعدة في منتجات المتجر لا تتردد في مراسلتنا 🌹"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.ACKNOWLEDGMENT,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 1b. Customer delivery address / landmark follow-up ("شارع خولان جوار جسر العمري", "شملان حارة السلام")
        val meaningfulTokens = extractMeaningfulProductTokens(cleanMsg)
        val asksStoreLocation = STORE_LOCATION_QUESTION_MARKERS.any { norm.contains(normalizeArabic(it)) }
        val looksLikeDeliveryAddress = !asksStoreLocation &&
            !norm.contains("؟") &&
            ADDRESS_LOCATION_MARKERS.count { marker ->
                val nm = normalizeArabic(marker)
                norm.split(' ').any { it == nm || it == "ال$nm" }
            } >= 2
        if (looksLikeDeliveryAddress) {
            val reply = if (activeProduct.isNotBlank()) {
                "شكراً لمشاركة تفاصيل العنوان بخصوص طلب «$activeProduct» 📍 تم استلام موقعك وسيتواصل معك فريق المتجر لتأكيد الطلب والتوصيل قريباً."
            } else {
                "شكراً لمشاركة العنوان! تم استلام تفاصيل موقعك وسيتواصل معك فريق المتجر لتنسيق الطلب والتوصيل بإذن الله 📍"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.ADDRESS_OR_DELIVERY_LOCATION,
                shortCircuitReply = reply,
                activeProductHint = activeProduct.trim()
            )
        }

        // 1c. Quantity / product choice confirmation ("خلاص قد با اخذ نفرين", "خلاص هذا واحد اخترته")
        if (ORDER_SELECTION_MARKERS.any { norm.contains(normalizeArabic(it)) } &&
            (meaningfulTokens.isEmpty() || activeProduct.isNotBlank())
        ) {
            val subject = activeProduct.trim().ifBlank { productLabel }
            val reply = if (subject.isNotBlank()) {
                "تمام اختيار موفق لـ «$subject»! لتأكيد طلبك يرجى تزويدنا بالاسم ورقم التواصل وعنوان التوصيل وسيتواصل معك فريقنا لإتمامه ✅"
            } else {
                "تمام اختيار موفق! لتأكيد طلبك يرجى تزويدنا بالاسم ورقم التواصل وعنوان التوصيل وسيتواصل معك فريقنا لإتمامه ✅"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.ORDER_SELECTION_CONFIRMATION,
                shortCircuitReply = reply,
                activeProductHint = subject
            )
        }

        // 2. Notify-when-back-in-stock request ("بس يتوفر عندكم كلموني", "بلغوني اذا توفر")
        val asksToBeNotified = NOTIFY_VERBS.any { norm.contains(normalizeArabic(it)) } &&
            (AVAILABILITY_CUES.any { norm.contains(normalizeArabic(it)) } || hasActiveContext)
        if (asksToBeNotified) {
            val reply = if (productLabel.isNotBlank()) {
                "أبشر، تم تسجيل رغبتك للتنبيه عند توفر «$productLabel». سيتواصل معك فريق المتجر فور توفره إن شاء الله 🙏"
            } else {
                "أبشر، تم تسجيل طلبك وسيتواصل معك فريق المتجر فور توفر المنتج إن شاء الله 🙏"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_NOTIFY_REQUEST,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 3. Restock / availability timing question ("ومتي", "طيب متي بيتوفر كان عندكم من قبل", "بيتوفر عندكم طيب او لا")
        val isPureTiming = norm in PURE_TIMING_OR_AVAILABILITY_TOKENS
        val hasTimingOrPreviousHistory = (norm.contains("متي") || norm.contains("من قبل") || norm.contains("طيب او لا")) &&
            (AVAILABILITY_CUES.any { norm.contains(normalizeArabic(it)) } || hasActiveContext)
        if (isPureTiming || (hasTimingOrPreviousHistory && (meaningfulTokens.isEmpty() || productLabel.isNotBlank()))) {
            val reply = if (productLabel.isNotBlank()) {
                "نعتذر منك، لا يتوفر لدينا حالياً موعد مؤكد لتوفر «$productLabel» في المتجر. سنرفع طلبك لفريق المتجر للتحقق من إمكانية توفيره والرد عليك في أقرب وقت."
            } else {
                "نعتذر منك، لا يتوفر لدينا حالياً موعد مؤكد لإعادة توفر المنتج المطلوب. يمكنك كتابة اسم المنتج وسيتحقق فريق المتجر من موعد توفره ويرد عليك قريباً."
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 4. Restock demand mentioning category/item ("ايوه ضروري توفر صابون")
        val isExplicitRestockUrge = (norm.contains("ضروري توفر") ||
            norm.contains("ضروري توفرو") ||
            norm.contains("لازم توفر") ||
            norm.contains("يا ليت توفر") ||
            norm.contains("يا ريت توفر")) &&
            meaningfulTokens.isNotEmpty()
        if (isExplicitRestockUrge) {
            val subject = productLabel.ifBlank { cleanMsg }
            val reply = "نقدّر اهتمامك بـ «$subject». يظهر أنه غير متوفر حالياً ضمن المنتجات المعروضة في المتجر، وقد سجلنا رغبتك لتوفيره وسيتواصل معك فريق المتجر فور توفره 🙏"
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY,
                shortCircuitReply = reply,
                activeProductHint = subject
            )
        }

        // 5. Image request (either contextual follow-up like "ممكن صورته" / "صوؤ", or explicit product like "رسل لي صورة الحاف بالطبيعه لو سمحت")
        val asksForImage = IMAGE_FOLLOWUP_CUES.any { norm == normalizeArabic(it) || norm.contains(normalizeArabic(it)) } ||
            norm in setOf("صور", "صوره", "صوو", "صوور", "صؤر") ||
            ((norm.contains("صوره") || norm.contains("صور") || norm.contains("صوو")) &&
                (norm.contains("رسل") || norm.contains("ارسل") || norm.contains("ممكن") || norm.contains("بالطبيعه") || norm.contains("على الطبيعه")))
        if (asksForImage) {
            val explicitTarget = extractCleanProductCandidate(cleanMsg)
            val resolvedImageTarget = explicitTarget.ifBlank { productLabel }
            return if (resolvedImageTarget.isNotBlank()) {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    rewrittenOutboundQuery = resolvedImageTarget,
                    activeProductHint = resolvedImageTarget
                )
            } else {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    shortCircuitReply = "يسعدني مساعدتك! ما اسم المنتج الذي ترغب في مشاهدة صورته وتفاصيله؟"
                )
            }
        }

        // 5a. Deictic photo/product query ("📷 هل يوجد عندكم نفس هذه", "عندكم نفس هذا؟") with no product name
        val isDeicticPhotoQuery = (cleanMsg.contains("📷") || cleanMsg.contains("🖼️") || norm.contains("نفس هذه") || norm.contains("نفس هذا") || norm.contains("نفس الصوره")) &&
            meaningfulTokens.isEmpty()
        if (isDeicticPhotoQuery) {
            return if (activeProduct.isNotBlank()) {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    rewrittenOutboundQuery = activeProduct,
                    activeProductHint = activeProduct.trim()
                )
            } else {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    shortCircuitReply = "أهلاً بك! لا أستطيع معاينة الصورة تلقائياً، فضلاً اكتب اسم المنتج أو نوعه لأتحقق لك من توفره وسعره فوراً، أو سيتابع معك فريق المتجر قريباً 🙏"
                )
            }
        }

        // 5b. Meta Ad Spanish/English/Arabic boilerplate with no substantive product/question
        val strippedMetaOnly = stripMetaAdBoilerplate(cleanMsg)
        val normAfterMeta = normalizeArabic(strippedMetaOnly)
        val hasMetaGreetingOnly = strippedMetaOnly != cleanMsg.trim() &&
            meaningfulTokens.isEmpty() &&
            !isCurrencyQuestion(strippedMetaOnly) &&
            !isReturnPolicyQuestion(strippedMetaOnly) &&
            !asksStoreLocation &&
            (normAfterMeta.isEmpty() || normAfterMeta in setOf("السلام عليكم", "سلام عليكم", "مرحبا", "اهلا"))
        if (hasMetaGreetingOnly ||
            ((norm.contains("hola quiero mas informacion") || norm.contains("quiero mas informacion")) && meaningfulTokens.isEmpty())
        ) {
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.UNCLEAR_CHATTER,
                shortCircuitReply = if (activeProduct.isNotBlank()) {
                    "أهلاً بك! إذا كنت تقصد تفاصيل إضافية بخصوص «$activeProduct»، أخبرني ما الذي تود معرفته (السعر، المقاس، أو الصور) وسأساعدك فوراً 🌹"
                } else {
                    "أهلاً بك! يسعدنا خدمتك، هل يمكنك ذكر اسم المنتج الذي تود الاستفسار عنه لأزودك بالتفاصيل والأسعار فوراً؟ 🌹"
                },
                activeProductHint = activeProduct.trim()
            )
        }

        // 5c. Conversational complaints / unclear short chatter without a product lookup target
        val isComplaintOrChatter = CHATTER_FRUSTRATION_MARKERS.any { norm.contains(normalizeArabic(it)) } ||
            norm in SHORT_NON_SHOPPING_FRAGMENTS ||
            (norm.contains("متجر طويل عريض") && meaningfulTokens.isEmpty())
        if (isComplaintOrChatter) {
            val reply = if (norm.contains("صابون") || norm.contains("ورس")) {
                "نعتذر منك، يبدو أن «صابونة الورس» غير متوفرة حالياً في المتجر. قد نسجل رغبتك أو يمكنك اختيار منتج آخر من قسم العناية بالبشرة وسنخدمك فوراً 🙏"
            } else if (activeProduct.isNotBlank() && norm.contains("صغير")) {
                "أبشر! إذا كان المقاس غير مناسب في «$activeProduct»، أخبرنا بالمقاس المطلوب (مثلاً نفرين أو مقاس أكبر) وسنعرض لك الخيارات المناسبة 👍"
            } else {
                "أهلاً بك! نعتذر إذا لم يتضح طلبك بالشكل الكافي — اكتب لنا اسم المنتج أو القسم الذي تبحث عنه وسنخدمك فوراً 🌹"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.UNCLEAR_CHATTER,
                shortCircuitReply = reply,
                activeProductHint = activeProduct.trim()
            )
        }

        // 6. Contextual price follow-up ("بكم سعره", "كم سعره")
        if (PRICE_FOLLOWUP_CUES.any { norm == normalizeArabic(it) || (norm.startsWith(normalizeArabic(it)) && meaningfulTokens.isEmpty()) } &&
            !waitingForCategoryClarification
        ) {
            return if (productLabel.isNotBlank()) {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.PRICE_FOLLOWUP,
                    rewrittenOutboundQuery = "$productLabel - السعر",
                    activeProductHint = productLabel
                )
            } else {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.PRICE_FOLLOWUP,
                    shortCircuitReply = "أهلاً بك! ما اسم المنتج الذي ترغب في معرفة سعره لأزودك بالتفاصيل فوراً؟"
                )
            }
        }

        return PreExternalEvaluation(activeProductHint = productLabel)
    }

    private fun isPureAcknowledgment(rawMessage: String, norm: String): Boolean {
        if (norm.isEmpty()) return false
        if (norm in ACKNOWLEDGMENT_TOKENS) return true
        if (rawMessage.contains('؟') || rawMessage.contains('?')) return false
        val tokens = norm.split(' ').filter { it.isNotBlank() }
        if (tokens.isEmpty() || tokens.size > 6) return false
        val nonHonorific = tokens.filter { it !in HONORIFIC_NOISE_WORDS }
        if (nonHonorific.isEmpty()) return false
        return nonHonorific.all { it in ACKNOWLEDGMENT_WORD_PARTS }
    }

    fun isSoapVsDishMismatch(
        userQuery: String,
        replyText: String,
        categoryName: String = "",
        categoryUrl: String? = null,
        categoryPath: String = ""
    ): Boolean {
        val normQuery = normalizeArabic(userQuery)
        val wantsSoap = SOAP_SKINCARE_TERMS.any { normQuery.contains(normalizeArabic(it)) }
        if (!wantsSoap) return false
        val userExplicitlyAskedForDish = USER_WANTS_DISH_TERMS.any { normQuery.contains(normalizeArabic(it)) }
        if (userExplicitlyAskedForDish) return false

        val combinedTarget = normalizeArabic("$replyText $categoryName $categoryPath ${categoryUrl.orEmpty()}")
        val rawUrlLower = categoryUrl.orEmpty().lowercase()
        val rawReplyLower = replyText.lowercase()
        return HARDWARE_OR_DISH_TERMS.any { marker ->
            combinedTarget.contains(normalizeArabic(marker)) ||
                rawUrlLower.contains(marker) ||
                rawReplyLower.contains(marker)
        }
    }

    fun hasBrokenVisitLinkPromise(replyText: String): Boolean {
        if (replyText.isBlank()) return false
        val hasUrl = URL_REGEX.containsMatchIn(replyText)
        if (hasUrl) return false
        val norm = normalizeArabic(replyText)
        return norm.contains("زياره الرابط") ||
            norm.contains("الرابط التالي") ||
            norm.contains("عبر الرابط") ||
            norm.contains("الرابط للحصول")
    }

    fun inspectExternalPayload(
        userMessage: String,
        activeProduct: String,
        rawReplyText: String,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?
    ): ExternalPayloadInspection {
        val cleanReply = rawReplyText.trim()
        val subject = activeProduct.trim().ifBlank { extractCleanProductCandidate(userMessage) }
        val catName = parsedPayload?.categoryName.orEmpty()
        val catPath = parsedPayload?.categoryPath.orEmpty()
        val catUrl = parsedPayload?.categoryUrl ?: parsedPayload?.categoryCard?.url
        val warnings = mutableListOf<String>()
        var primaryReason = ""
        var suppressUncategorized = false

        // 1. Flag "لا يوجد تصنيف" / without-dashtabandi / uncategorized
        if (isUncategorizedTextOrUrl(cleanReply) ||
            isUncategorizedTextOrUrl(catName) ||
            isUncategorizedTextOrUrl(catUrl) ||
            isUncategorizedTextOrUrl(parsedPayload?.categoryCard?.title)
        ) {
            warnings += "blocked_uncategorized_category"
            if (primaryReason.isEmpty()) primaryReason = "blocked_uncategorized_category"
            suppressUncategorized = true
        }

        // 2. Flag soap -> soap-dishes / hardware kitchen mismatch
        if (isSoapVsDishMismatch(
                userQuery = "$userMessage $subject",
                replyText = cleanReply,
                categoryName = catName,
                categoryUrl = catUrl,
                categoryPath = catPath
            )
        ) {
            warnings += "blocked_soap_dish_mismatch"
            if (primaryReason.isEmpty()) primaryReason = "blocked_soap_dish_mismatch"
        }

        // 2b. Flag currency question anomalies
        if (isCurrencyQuestion(userMessage) &&
            (cleanReply.contains("(الأحدث)") || cleanReply.contains("لم نعثر على") || SEARCH_HEADER_REGEX.containsMatchIn(cleanReply))
        ) {
            warnings += "repaired_currency_question_reply"
            if (primaryReason.isEmpty()) primaryReason = "repaired_currency_question_reply"
        }

        // 2c. Flag return/exchange policy missing-product leaks
        if (isReturnPolicyQuestion(userMessage) &&
            (cleanReply.contains("لم نعثر على") || SEARCH_HEADER_REGEX.containsMatchIn(cleanReply))
        ) {
            warnings += "repaired_return_policy_reply"
            if (primaryReason.isEmpty()) primaryReason = "repaired_return_policy_reply"
        }

        // 3. Flag irrelevant "بحثنا لك عن «...»" search results when items don't match requested product
        val searchHeaderMatch = SEARCH_HEADER_REGEX.find(cleanReply)
        if (searchHeaderMatch != null) {
            val echoedQuery = searchHeaderMatch.groupValues[1]
            val echoedTokens = extractMeaningfulProductTokens(echoedQuery)
            val queryTokens = extractMeaningfulProductTokens("$subject $userMessage")
            val candidateProductText = buildString {
                if (parsedPayload != null && parsedPayload.products.isNotEmpty()) {
                    parsedPayload.products.forEach {
                        append(it.productName).append(' ').append(it.productUrl.orEmpty()).append(' ')
                    }
                } else {
                    cleanReply.lines()
                        .filter { it.trim().startsWith("•") || it.contains("http") }
                        .forEach { append(it).append(' ') }
                }
            }
            val resultTokens = extractMeaningfulProductTokens(candidateProductText)
            val hasMeaningfulOverlap = queryTokens.isNotEmpty() &&
                queryTokens.any { qt ->
                    resultTokens.any { rt -> rt == qt || (qt.length >= 4 && rt.contains(qt)) || (rt.length >= 4 && qt.contains(rt)) }
                }

            if (echoedTokens.isEmpty() || queryTokens.isEmpty() || !hasMeaningfulOverlap) {
                warnings += "blocked_irrelevant_search_results"
                if (primaryReason.isEmpty()) primaryReason = "blocked_irrelevant_search_results"
            }
        }

        // 4. Flag broken "زيارة الرابط" claim without any URL in message
        if (hasBrokenVisitLinkPromise(cleanReply)) {
            warnings += "fixed_missing_url_claim"
            if (primaryReason.isEmpty()) primaryReason = "fixed_missing_url_claim"
        }

        return ExternalPayloadInspection(
            isValid = warnings.isEmpty(),
            anomalyReason = primaryReason,
            warnings = warnings,
            suppressUncategorizedCategoryCard = suppressUncategorized
        )
    }

    fun guardExternalPayload(
        userMessage: String,
        activeProduct: String,
        followUpKind: FollowUpKind,
        rawReplyText: String,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?
    ): ExternalPayloadEvaluation {
        val cleanReply = rawReplyText.trim()
        val subject = activeProduct.trim().ifBlank { extractCleanProductCandidate(userMessage) }
        val inspection = inspectExternalPayload(
            userMessage = userMessage,
            activeProduct = activeProduct,
            rawReplyText = cleanReply,
            parsedPayload = parsedPayload
        )
        return when (inspection.anomalyReason) {
            "blocked_uncategorized_category" -> ExternalPayloadEvaluation(
                replyText = buildUnavailableFallback(subject, followUpKind),
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "blocked_uncategorized_category"
            )
            "blocked_soap_dish_mismatch" -> {
                val fallback = if (subject.isNotBlank()) {
                    "عذراً، لم نعثر على «$subject» متوفراً ضمن منتجات الصابون والعناية بالبشرة حالياً في المتجر. يمكنك ذكر نوع آخر من الصابون أو سيتحقق فريق المتجر من توفره لك قريباً."
                } else {
                    "عذراً، لم نعثر على الصابون المطلوب متوفراً حالياً في قسم العناية بالبشرة. سيتحقق فريق المتجر من توفره ويرد عليك قريباً."
                }
                ExternalPayloadEvaluation(
                    replyText = fallback,
                    suppressedProductCard = true,
                    suppressedCategoryCard = true,
                    repairReason = "blocked_soap_dish_mismatch"
                )
            }
            "repaired_currency_question_reply" -> ExternalPayloadEvaluation(
                replyText = "للتأكد من العملة المعتمدة في التسعير (جديد أو قديم) لهذا الطلب، يرجى انتظار تأكيد فريق المتجر وسيرد عليك بالتفاصيل الصحيحة في أقرب وقت 🙏",
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "repaired_currency_question_reply"
            )
            "repaired_return_policy_reply" -> ExternalPayloadEvaluation(
                replyText = "بخصوص سياسة الاسترجاع والاستبدال، سيتحقق فريق المتجر من طلبك ويوضح لك كافة الشروط والتفاصيل المناسبة في أقرب وقت 🙏",
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "repaired_return_policy_reply"
            )
            "blocked_irrelevant_search_results" -> ExternalPayloadEvaluation(
                replyText = buildUnavailableFallback(subject, followUpKind),
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "blocked_irrelevant_search_results"
            )
            "fixed_missing_url_claim" -> {
                val safeSubject = sanitizeQuotedSubject(subject)
                val repaired = when {
                    followUpKind == FollowUpKind.IMAGE_FOLLOWUP && safeSubject.isNotBlank() ->
                        "عذراً، لا تتوفر لدينا صورة أو صفحة مفعّلة للمنتج «$safeSubject» حالياً، وسيتواصل معك فريق المتجر لتزويدك بالصورة والتفاصيل قريباً."
                    safeSubject.isNotBlank() ->
                        "عذراً، لا تتوفر صورة للمنتج «$safeSubject» حالياً في نظام الرد الآلي، وسيتواصل معك فريق المتجر لتزويدك بالتفاصيل."
                    else ->
                        "عذراً، لا أستطيع إرسال الصور حالياً ولا يتوفر رابط مباشر للمنتج، وسيتواصل معك فريق المتجر لتزويدك بالتفاصيل."
                }
                ExternalPayloadEvaluation(
                    replyText = repaired,
                    suppressedProductCard = true,
                    suppressedCategoryCard = false,
                    repairReason = "fixed_missing_url_claim"
                )
            }
            else -> ExternalPayloadEvaluation(replyText = cleanReply)
        }
    }

    private fun sanitizeQuotedSubject(subject: String): String {
        val candidate = stripMetaAdBoilerplate(subject).trim()
        if (candidate.isBlank() || candidate.length > 45 || candidate.contains('\n')) return ""
        val words = candidate.split(Regex("\\s+")).filter { it.isNotBlank() }
        if (words.size > 5) return ""
        if (isCurrencyQuestion(candidate) || isReturnPolicyQuestion(candidate)) return ""
        if (extractMeaningfulProductTokens(candidate).isEmpty()) return ""
        return candidate
    }

    private fun buildUnavailableFallback(
        subject: String,
        followUpKind: FollowUpKind
    ): String {
        val cleanSubject = sanitizeQuotedSubject(subject)
        return when (followUpKind) {
            FollowUpKind.PRICE_FOLLOWUP -> if (cleanSubject.isNotBlank()) {
                "نعتذر منك، لم يظهر لنا سعر مسجل حالياً لـ «$cleanSubject» في المتجر، وسيتحقق فريق المتجر من السعر والتوفر ويرد عليك قريباً."
            } else {
                "أهلاً بك! ما اسم المنتج الذي ترغب في معرفة سعره لأتحقق لك من تفاصيله؟"
            }
            FollowUpKind.IMAGE_FOLLOWUP -> if (cleanSubject.isNotBlank()) {
                "عذراً، لم نعثر على عرض متاح بصورة للمنتج «$cleanSubject» حالياً في المتجر، وسيتواصل معك فريق المتجر لتزويدك بالصورة والتفاصيل."
            } else {
                "يسعدني مساعدتك! ما اسم المنتج الذي ترغب في مشاهدة صورته؟"
            }
            FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY -> if (cleanSubject.isNotBlank()) {
                "نعتذر منك، لا يتوفر حالياً في المتجر عرض مؤكد أو موعد لتوفر «$cleanSubject». سيتحقق فريق المتجر من إمكانية توفيره ويرد عليك قريباً."
            } else {
                "نعتذر منك، لم نتمكن من تحديد توفر المنتج المطلوب حالياً. يمكنك ذكر اسم المنتج وسيتحقق فريق المتجر منه في أقرب وقت."
            }
            else -> if (cleanSubject.isNotBlank()) {
                "عذراً، لم نعثر على «$cleanSubject» متوفراً حالياً في المتجر. سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت."
            } else {
                "أهلاً بك! يسعدني مساعدتك في متجرنا، اكتب اسم المنتج أو القسم الذي تبحث عنه وسأعرض لك الخيارات المتوفرة فوراً."
            }
        }
    }
}
