package com.example.engine

import com.example.data.preferences.PurchaseIntentKeywordCategory
import com.example.data.preferences.PurchaseIntentKeywordRule
import com.example.data.preferences.PurchaseIntentKeywordsStore

enum class PurchaseIntentOutcomeCategory(val labelAr: String) {
    ORDER_INTENT("نية طلب واضحة"),
    PURCHASE_DESIRE("رغبة في الشراء"),
    PRODUCT_INQUIRY("استفسار تجاري مهتم"),
    GENERAL_INQUIRY("استفسار عام"),
    NON_PURCHASE("سياق غير شرائي")
}

data class PurchaseIntentClassification(
    val isPotentialCustomer: Boolean,
    val category: PurchaseIntentOutcomeCategory,
    val matchedKeywords: List<String>,
    val reason: String
) {
    val isClearOrderIntent: Boolean
        get() = category == PurchaseIntentOutcomeCategory.ORDER_INTENT
}

/**
 * Local, deterministic, context-aware purchase intent classifier shared across WhatsApp and Telegram.
 * Intentionally decoupled from notification extraction so it can be unit-tested and updated via
 * editable keyword rules without external AI calls.
 */
object PurchaseIntentClassifier {

    private val BIDI_AND_INVISIBLE_REGEX = Regex("[\u200E\u200F\u202A-\u202E\u2066-\u2069\uFEFF]")
    private val ARABIC_DIACRITICS_REGEX = Regex("[\u064B-\u065F\u0670\u06D6-\u06ED]")
    private val TATWEEL_REGEX = Regex("\u0640+")
    private val PUNCTUATION_NOISE_REGEX = Regex("""[؟?!.,،؛:"'()\[\]{}<>«»/\\|`~@#$%^&*_+=]+""")
    private val MULTI_SPACE_REGEX = Regex("""\s+""")

    private val NEGATION_PREFIX_TOKENS = setOf(
        "ما", "لا", "مش", "مو", "مب", "ماني", "مابا", "ماعاد", "معد", "لم", "لن",
        "بدون", "بلا", "غير", "بطلت", "الغيت", "لغيت", "تراجعت", "معاد"
    )

    private val NEGATION_PHRASES = listOf(
        "ما اريد", "لا اريد", "مش عايز", "مو عايز", "ما عايز", "مش عاوز",
        "ما ابغي", "ما ابغى", "لا ابغي", "ما اشتي", "لا اشتي", "ما بدي", "مش بدي",
        "ما ودي", "مو ودي", "ما اطلب", "ما بطلب", "لا اطلب", "لا تحجز", "لا ترسل",
        "بطلت اطلب", "بطلت اشتري", "لغيت الطلب", "الغيت الطلب", "الغي الطلب",
        "غير مهتم", "مو مهتم", "مش مهتم", "لا احتاج", "ما احتاج", "ما ابغاه", "ما اشتيه"
    )

    private val NON_PURCHASE_CONTEXT_PHRASES = listOf(
        "انام", "نوم", "ارتاح", "اكل", "اشرب", "اطلع", "اروح", "امشي", "اسافر",
        "اتوظف", "وظيفه", "توظيف", "راتب", "دوام", "ساعات العمل", "وقت الدوام", "متي تفتحون",
        "مشكله تقنيه", "دعم فني", "شكوي", "اشتكي", "بلاغ", "كلمه السر", "باسورد",
        "ارجاع", "استرجاع", "استرداد", "تبديل", "صيانه", "الغاء الطلب", "الغاء الحجز",
        "اتعرف عليك", "ادردش", "اسولف", "اسالك سؤال", "سلام فقط", "فقط اسلم",
        "رقم الدعم", "موقعكم فقط", "ارسل لك ملف", "ارسل لك الصوره", "ارسل لك اللوكيشن",
        "ارسل لي الموقع", "ارسل لي اللوكيشن", "ارسل لي اللينك", "ارسل لي الرابط فقط",
        "اتكلم معك في موضوع خاص", "موضوع شخصي"
    )

    private val GENERAL_INQUIRY_PATTERNS = listOf(
        "كم سعر", "بكم هذا", "بكم ذا", "كم السعر", "ما هو السعر", "كم يكلف",
        "تفاصيل المنتج", "معلومات عن", "متي يفتح", "وين موقعكم", "فين مكانكم"
    )

    private val ORDER_ACTION_TOKENS = setOf(
        "اطلب", "نطلب", "تطلب", "بطلب", "طلب", "طلبيه", "الطلب", "اشتري", "نشتري",
        "شراء", "احجز", "حجز", "ارسل", "توصل", "توصيل", "شحن", "الشحن", "ادفع", "دفع",
        "تحويل", "فاتوره", "كاش", "استلام", "اكد", "تأكيد", "تاكيد"
    )

    private val PRICE_AND_AVAILABILITY_TOKENS = setOf(
        "سعر", "السعر", "اسعار", "الاسعار", "بكم", "كم", "تكلفه", "التكلفه",
        "متوفر", "توفر", "موجود", "موجوده", "عرض", "عروض", "خصم", "تخفيض",
        "مقاس", "مقاسات", "لون", "الوان", "ضمان", "كتالوج", "قائمه", "منيو"
    )

    private val COMMERCIAL_OBJECT_TOKENS = setOf(
        "منتج", "المنتج", "منتجات", "بضاعه", "غرض", "غريض", "قطعه", "حبه", "حبتين",
        "كميه", "كرتون", "طقم", "نسخه", "اشتراك", "باقه", "خدمه", "جهاز",
        "جوال", "موبايل", "تلفون", "هاتف", "ايفون", "سامسونج", "شاومي", "هواوي", "ريدمي",
        "لابتوب", "كمبيوتر", "شاشه", "تابلت", "ايباد", "سماعه", "سماعات", "شاحن", "ساعه",
        "كاميرا", "عطر", "عطور", "ملابس", "ثوب", "فستان", "عبايه", "حذاء", "جزمه",
        "شنطه", "حقيبه", "نظاره", "كتاب", "مكيف", "ثلاجه", "غساله", "ماكينه",
        "كريم", "زيت", "عسل", "قهوه", "تمر", "هديه", "هدايا", "باوربانك", "راوتر"
    )

    private val DEMONSTRATIVE_OR_QUANTITY_TOKENS = setOf(
        "هذا", "هذه", "هذي", "ذا", "ده", "دي", "واحد", "واحده", "اثنين", "ثنتين",
        "ثلاثه", "منه", "منها", "نفسه", "نفسها", "عندكم", "لديكم"
    )

    private val NON_PRODUCT_SEND_OBJECTS = setOf(
        "موقع", "الموقع", "لوكيشن", "اللوكيشن", "ملف", "الملف", "رقم", "الرقم",
        "حساب", "فيديو", "شهاده", "ورقه"
    )

    // Phrases that inherently carry explicit order intent when not negated
    private val INHERENT_ORDER_NORMALIZED = setOf(
        "كيف اطلب", "اريد اطلب", "ابغي اطلب", "اشتي اطلب", "عايز اطلب",
        "بدي اطلب", "ودي اطلب", "احجز لي", "ارسل لي", "اشتري", "بطلب"
    )

    // Generic desire verbs that must NOT trigger alone without commercial/object context
    private val CONTEXT_REQUIRED_DESIRE_NORMALIZED = setOf(
        "اريد", "ابغي", "عايز", "عاوز", "بدي", "ودي", "اشتي"
    )

    fun classify(
        message: String,
        keywordRules: List<PurchaseIntentKeywordRule> = PurchaseIntentKeywordsStore.defaultKeywordRules()
    ): PurchaseIntentClassification {
        val raw = message.trim()
        if (raw.isEmpty()) {
            return PurchaseIntentClassification(
                isPotentialCustomer = false,
                category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                matchedKeywords = emptyList(),
                reason = "رسالة فارغة"
            )
        }

        val normalizedFull = normalizeArabic(raw)
        if (normalizedFull.isEmpty()) {
            return PurchaseIntentClassification(
                isPotentialCustomer = false,
                category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                matchedKeywords = emptyList(),
                reason = "لا يوجد نص قابل للتحليل"
            )
        }

        val clauses = splitClauses(normalizedFull)
        val enabledRules = keywordRules.filter { it.isEnabled && it.phrase.isNotBlank() }

        // 1. Evaluate negated or non-purchase clauses per clause
        val matchedRules = mutableListOf<PurchaseIntentKeywordRule>()
        val matchedTokensSeen = linkedSetOf<String>()
        var sawNegation = false
        var sawNonPurchaseContext = false

        for (clause in clauses) {
            val clauseTokens = tokenize(clause)
            if (clauseTokens.isEmpty()) continue

            val clauseHasNegationPhrase = NEGATION_PHRASES.any { containsPhrase(clause, it) }
            val clauseHasNonPurchase = NON_PURCHASE_CONTEXT_PHRASES.any { containsPhrase(clause, it) }
            if (clauseHasNonPurchase) {
                sawNonPurchaseContext = true
            }

            // Sort longer phrases first so "أريد أطلب" / "كيف أطلب؟" match before single "أريد"
            val sortedRules = enabledRules.sortedByDescending { normalizeArabic(it.phrase).length }
            for (rule in sortedRules) {
                val normPhrase = normalizeArabic(rule.phrase)
                if (normPhrase.isEmpty()) continue

                val matchIndex = findPhraseTokenStart(clauseTokens, tokenize(normPhrase))
                if (matchIndex < 0) continue

                // Check negation immediately preceding the matched phrase in the same clause
                val precedingNegation = hasPrecedingNegation(clauseTokens, matchIndex)
                if (clauseHasNegationPhrase || precedingNegation) {
                    sawNegation = true
                    continue
                }

                // Special guard for "ارسل لي" if object is strictly non-commercial (e.g. "أرسل لي الموقع")
                if (normPhrase == "ارسل لي" && isStrictlyNonProductSend(clauseTokens, matchIndex)) {
                    sawNonPurchaseContext = true
                    continue
                }

                // Special guard for non-purchase context in the same clause unless explicit order verb overrides
                if (clauseHasNonPurchase && !hasStrongOrderSignal(clauseTokens)) {
                    continue
                }

                if (matchedTokensSeen.add(normPhrase)) {
                    matchedRules.add(rule)
                } else if (rule.category == PurchaseIntentKeywordCategory.ORDER_INTENT) {
                    // Prefer upgrading category if an identical normalized rule has stronger category
                    matchedRules.removeAll { normalizeArabic(it.phrase) == normPhrase }
                    matchedRules.add(rule)
                }
            }
        }

        val allTokens = tokenize(normalizedFull)
        val hasOrderSignal = hasStrongOrderSignal(allTokens) ||
            matchedRules.any {
                it.category == PurchaseIntentKeywordCategory.ORDER_INTENT ||
                    normalizeArabic(it.phrase) in INHERENT_ORDER_NORMALIZED
            }
        val hasPriceOrAvailSignal = allTokens.any { it in PRICE_AND_AVAILABILITY_TOKENS }
        val hasProductOrCommercialSignal = allTokens.any { it in COMMERCIAL_OBJECT_TOKENS }
        val hasDemoOrQtySignal = allTokens.any { it in DEMONSTRATIVE_OR_QUANTITY_TOKENS }

        // If nothing matched any configured keyword
        if (matchedRules.isEmpty()) {
            if (sawNegation) {
                return PurchaseIntentClassification(
                    isPotentialCustomer = false,
                    category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                    matchedKeywords = emptyList(),
                    reason = "تضمنت الرسالة صيغة نفي أو عدول عن الشراء"
                )
            }
            val looksLikeGeneralInquiry = GENERAL_INQUIRY_PATTERNS.any { containsPhrase(normalizedFull, it) } ||
                (hasPriceOrAvailSignal && (raw.contains('؟') || raw.contains('?') || hasProductOrCommercialSignal))
            if (looksLikeGeneralInquiry && !sawNonPurchaseContext) {
                return PurchaseIntentClassification(
                    isPotentialCustomer = false,
                    category = PurchaseIntentOutcomeCategory.GENERAL_INQUIRY,
                    matchedKeywords = emptyList(),
                    reason = "استفسار عام عن السعر أو المنتج دون عبارة رغبة شراء أو نية طلب صريحة"
                )
            }
            return PurchaseIntentClassification(
                isPotentialCustomer = false,
                category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                matchedKeywords = emptyList(),
                reason = if (sawNonPurchaseContext) {
                    "سياق غير شرائي أو خارج نطاق طلب المنتجات"
                } else {
                    "لم تُرصد نية شراء أو طلب واضحة"
                }
            )
        }

        // Evaluate context rules on matched keywords:
        // Do NOT classify merely because a desire keyword ("أريد", etc.) appeared in a non-buying context.
        val hasExplicitOrderRule = matchedRules.any {
            it.category == PurchaseIntentKeywordCategory.ORDER_INTENT ||
                normalizeArabic(it.phrase) in INHERENT_ORDER_NORMALIZED
        }
        val hasOnlyDesireRules = !hasExplicitOrderRule && matchedRules.all {
            normalizeArabic(it.phrase) in CONTEXT_REQUIRED_DESIRE_NORMALIZED
        }
        val hasAmbiguousOreedOnly = !hasExplicitOrderRule &&
            matchedRules.size == 1 &&
            normalizeArabic(matchedRules.first().phrase) == "اريد"

        if (hasAmbiguousOreedOnly) {
            val hasCommercialContext = hasOrderSignal ||
                hasPriceOrAvailSignal ||
                hasProductOrCommercialSignal ||
                hasDemoOrQtySignal
            if (!hasCommercialContext || sawNonPurchaseContext) {
                return PurchaseIntentClassification(
                    isPotentialCustomer = false,
                    category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                    matchedKeywords = emptyList(),
                    reason = "ورود كلمة «أريد» وحدها في سياق غير شرائي لا يكفي للتصنيف كعميل محتمل"
                )
            }
        } else if (hasOnlyDesireRules) {
            // Dialect desire words ("اشتي", "ابغى", "عايز", "بدي", "ودي") require at least an object/context
            // after/around the word and must not be purely non-buying chatter.
            val hasSufficientContext = hasOrderSignal ||
                hasPriceOrAvailSignal ||
                hasProductOrCommercialSignal ||
                hasDemoOrQtySignal ||
                hasSubstanceBeyondDesireWord(allTokens, matchedRules)
            if (!hasSufficientContext || (sawNonPurchaseContext && !hasProductOrCommercialSignal && !hasOrderSignal)) {
                return PurchaseIntentClassification(
                    isPotentialCustomer = false,
                    category = PurchaseIntentOutcomeCategory.NON_PURCHASE,
                    matchedKeywords = emptyList(),
                    reason = "ظهرت كلمة رغبة دون سياق شرائي أو منتج واضح"
                )
            }
        }

        val matchedLabels = matchedRules.map { it.phrase }.distinct()

        // Distinguish ORDER_INTENT vs PRODUCT_INQUIRY vs PURCHASE_DESIRE
        val finalCategory = when {
            hasExplicitOrderRule || hasOrderSignal -> PurchaseIntentOutcomeCategory.ORDER_INTENT
            hasPriceOrAvailSignal && !hasProductOrCommercialSignal -> PurchaseIntentOutcomeCategory.PRODUCT_INQUIRY
            matchedRules.any { it.category == PurchaseIntentKeywordCategory.PRODUCT_INQUIRY } &&
                !hasProductOrCommercialSignal -> PurchaseIntentOutcomeCategory.PRODUCT_INQUIRY
            else -> PurchaseIntentOutcomeCategory.PURCHASE_DESIRE
        }

        val reason = buildString {
            when (finalCategory) {
                PurchaseIntentOutcomeCategory.ORDER_INTENT -> {
                    append("نية طلب واضحة عبر ")
                    append(matchedLabels.joinToString("، ") { "«$it»" })
                }
                PurchaseIntentOutcomeCategory.PRODUCT_INQUIRY -> {
                    append("اهتمام شرائي مرتبط بالاستفسار عن السعر أو التوفر عبر ")
                    append(matchedLabels.joinToString("، ") { "«$it»" })
                }
                PurchaseIntentOutcomeCategory.PURCHASE_DESIRE -> {
                    append("رغبة شراء واضحة عبر ")
                    append(matchedLabels.joinToString("، ") { "«$it»" })
                    if (hasProductOrCommercialSignal) {
                        append(" مع ذكر منتج أو طلب تجاري")
                    }
                }
                else -> append("تصنيف نية شراء")
            }
        }

        return PurchaseIntentClassification(
            isPotentialCustomer = true,
            category = finalCategory,
            matchedKeywords = matchedLabels,
            reason = reason
        )
    }

    fun normalizeArabic(raw: String): String {
        val noBidi = raw.replace(BIDI_AND_INVISIBLE_REGEX, "")
        val noDiacritics = noBidi
            .replace(ARABIC_DIACRITICS_REGEX, "")
            .replace(TATWEEL_REGEX, "")
        val sb = StringBuilder(noDiacritics.length)
        for (ch in noDiacritics) {
            sb.append(
                when (ch) {
                    'أ', 'إ', 'آ', 'ٱ' -> 'ا'
                    'ى' -> 'ي'
                    'ة' -> 'ه'
                    'ؤ' -> 'و'
                    'ئ' -> 'ي'
                    else -> ch.lowercaseChar()
                }
            )
        }
        return sb.toString()
            .replace(PUNCTUATION_NOISE_REGEX, " ")
            .replace(MULTI_SPACE_REGEX, " ")
            .trim()
    }

    private fun splitClauses(normalized: String): List<String> {
        return normalized
            .split(Regex("""[\n.!؟?،؛]+|\s+لكن\s+|\s+بس\s+"""))
            .map { it.trim() }
            .filter { it.isNotEmpty() }
    }

    private fun tokenize(text: String): List<String> =
        text.split(MULTI_SPACE_REGEX).map { it.trim() }.filter { it.isNotEmpty() }

    private fun containsPhrase(clause: String, normalizedPhrase: String): Boolean {
        val clauseTokens = tokenize(clause)
        val phraseTokens = tokenize(normalizedPhrase)
        return findPhraseTokenStart(clauseTokens, phraseTokens) >= 0
    }

    private fun findPhraseTokenStart(
        clauseTokens: List<String>,
        phraseTokens: List<String>
    ): Int {
        if (phraseTokens.isEmpty() || clauseTokens.size < phraseTokens.size) return -1
        for (i in 0..(clauseTokens.size - phraseTokens.size)) {
            var matched = true
            for (j in phraseTokens.indices) {
                val cTok = clauseTokens[i + j]
                val pTok = phraseTokens[j]
                if (!tokenMatches(cTok, pTok)) {
                    matched = false
                    break
                }
            }
            if (matched) return i
        }
        return -1
    }

    private fun tokenMatches(actualToken: String, targetToken: String): Boolean {
        if (actualToken == targetToken) return true
        // Allow lightweight Arabic conjunction/preposition prefixes: و، ف، ب، ل، ك، س
        if (targetToken.length >= 3 && actualToken.length == targetToken.length + 1) {
            val prefix = actualToken[0]
            if (prefix in setOf('و', 'ف', 'ب', 'ل', 'س') && actualToken.substring(1) == targetToken) {
                return true
            }
        }
        // Allow common Arabic suffix pronouns on short verbs when length >= 3 (e.g., أريده, اشتيه, أبغاها)
        if (targetToken.length >= 3 && actualToken.startsWith(targetToken)) {
            val suffix = actualToken.substring(targetToken.length)
            if (suffix in setOf("ه", "ها", "هم", "ك", "كم", "ني")) {
                return true
            }
        }
        return false
    }

    private fun hasPrecedingNegation(clauseTokens: List<String>, matchIndex: Int): Boolean {
        val start = (matchIndex - 2).coerceAtLeast(0)
        for (idx in start until matchIndex) {
            val tok = clauseTokens[idx]
            if (tok in NEGATION_PREFIX_TOKENS) return true
            if (tok.startsWith("ما") && tok.length <= 5 && tok != "ماهر" && tok != "مادري") {
                return true
            }
        }
        return false
    }

    private fun isStrictlyNonProductSend(clauseTokens: List<String>, matchIndex: Int): Boolean {
        val after = clauseTokens.drop(matchIndex + 2)
        if (after.isEmpty()) return false
        return after.any { it in NON_PRODUCT_SEND_OBJECTS } &&
            after.none { it in COMMERCIAL_OBJECT_TOKENS || it in ORDER_ACTION_TOKENS }
    }

    private fun hasStrongOrderSignal(tokens: List<String>): Boolean {
        return tokens.any { tok ->
            tok in ORDER_ACTION_TOKENS ||
                (tok.length >= 4 && tok.substring(1) in ORDER_ACTION_TOKENS)
        }
    }

    private fun hasSubstanceBeyondDesireWord(
        allTokens: List<String>,
        matchedRules: List<PurchaseIntentKeywordRule>
    ): Boolean {
        val matchedNorm = matchedRules.flatMap { tokenize(normalizeArabic(it.phrase)) }.toSet()
        val remaining = allTokens.filterNot { it in matchedNorm || it in setOf("لو", "سمحت", "من", "فضلك", "يا", "اخي", "اختي") }
        // Require at least 1 substantive non-greeting word (e.g., "اشتي واحد", "أبغى عطر", "عايز اعرف")
        return remaining.isNotEmpty() && remaining.any { it.length >= 2 }
    }
}
