package com.example.data.preferences

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.preferencesDataStore
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.serialization.Serializable
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

private val Context.purchaseIntentDataStore: DataStore<Preferences> by preferencesDataStore(
    name = "purchase_intent_keywords"
)

@Serializable
enum class PurchaseIntentKeywordCategory(val labelAr: String) {
    PURCHASE_DESIRE("رغبة في الشراء"),
    ORDER_INTENT("نية الطلب"),
    PRODUCT_INQUIRY("استفسار تجاري")
}

@Serializable
data class PurchaseIntentKeywordRule(
    val id: String,
    val phrase: String,
    val category: PurchaseIntentKeywordCategory = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
    val isEnabled: Boolean = true,
    val isDefault: Boolean = false
)

@Singleton
class PurchaseIntentKeywordsStore internal constructor(
    private val dataStore: DataStore<Preferences>,
    private val json: Json = defaultJson
) {
    @Inject
    constructor(@ApplicationContext context: Context) : this(
        dataStore = context.purchaseIntentDataStore,
        json = defaultJson
    )

    private object Keys {
        val KEYWORDS_JSON = stringPreferencesKey("keywords_rules_json")
    }

    val keywordsFlow: Flow<List<PurchaseIntentKeywordRule>> = dataStore.data.map { prefs ->
        decodeOrDefaults(prefs[Keys.KEYWORDS_JSON])
    }

    suspend fun getCurrentKeywords(): List<PurchaseIntentKeywordRule> {
        val prefs = dataStore.data.first()
        return decodeOrDefaults(prefs[Keys.KEYWORDS_JSON])
    }

    suspend fun addKeyword(
        phrase: String,
        category: PurchaseIntentKeywordCategory
    ): Result<PurchaseIntentKeywordRule> {
        val clean = phrase.trim()
        if (clean.isEmpty()) {
            return Result.failure(IllegalArgumentException("يرجى إدخال الكلمة أو العبارة"))
        }
        var createdRule: PurchaseIntentKeywordRule? = null
        var duplicateFound = false
        dataStore.edit { prefs ->
            val current = decodeOrDefaults(prefs[Keys.KEYWORDS_JSON]).toMutableList()
            val exists = current.any { it.phrase.trim().equals(clean, ignoreCase = true) }
            if (exists) {
                duplicateFound = true
            } else {
                val rule = PurchaseIntentKeywordRule(
                    id = UUID.randomUUID().toString(),
                    phrase = clean,
                    category = category,
                    isEnabled = true,
                    isDefault = false
                )
                current.add(0, rule)
                createdRule = rule
                prefs[Keys.KEYWORDS_JSON] = json.encodeToString(current)
            }
        }
        return if (duplicateFound || createdRule == null) {
            Result.failure(IllegalStateException("هذه العبارة موجودة مسبقاً في القائمة"))
        } else {
            Result.success(createdRule!!)
        }
    }

    suspend fun updateKeyword(
        id: String,
        phrase: String,
        category: PurchaseIntentKeywordCategory,
        isEnabled: Boolean
    ): Result<Unit> {
        val clean = phrase.trim()
        if (clean.isEmpty()) {
            return Result.failure(IllegalArgumentException("لا يمكن ترك العبارة فارغة"))
        }
        var duplicateFound = false
        dataStore.edit { prefs ->
            val current = decodeOrDefaults(prefs[Keys.KEYWORDS_JSON]).toMutableList()
            val index = current.indexOfFirst { it.id == id }
            if (index >= 0) {
                val existsElsewhere = current.any {
                    it.id != id && it.phrase.trim().equals(clean, ignoreCase = true)
                }
                if (existsElsewhere) {
                    duplicateFound = true
                } else {
                    current[index] = current[index].copy(
                        phrase = clean,
                        category = category,
                        isEnabled = isEnabled
                    )
                    prefs[Keys.KEYWORDS_JSON] = json.encodeToString(current)
                }
            }
        }
        return if (duplicateFound) {
            Result.failure(IllegalStateException("توجد عبارة أخرى مطابقة في القائمة"))
        } else {
            Result.success(Unit)
        }
    }

    suspend fun toggleKeyword(id: String, enabled: Boolean) {
        dataStore.edit { prefs ->
            val current = decodeOrDefaults(prefs[Keys.KEYWORDS_JSON]).map {
                if (it.id == id) it.copy(isEnabled = enabled) else it
            }
            prefs[Keys.KEYWORDS_JSON] = json.encodeToString(current)
        }
    }

    suspend fun deleteKeyword(id: String) {
        dataStore.edit { prefs ->
            val current = decodeOrDefaults(prefs[Keys.KEYWORDS_JSON]).filterNot { it.id == id }
            prefs[Keys.KEYWORDS_JSON] = json.encodeToString(current)
        }
    }

    suspend fun resetDefaults() {
        dataStore.edit { prefs ->
            prefs[Keys.KEYWORDS_JSON] = json.encodeToString(defaultKeywordRules())
        }
    }

    private fun decodeOrDefaults(raw: String?): List<PurchaseIntentKeywordRule> {
        if (raw.isNullOrBlank()) return defaultKeywordRules()
        return runCatching {
            json.decodeFromString<List<PurchaseIntentKeywordRule>>(raw)
        }.getOrElse {
            defaultKeywordRules()
        }
    }

    companion object {
        private val defaultJson = Json {
            ignoreUnknownKeys = true
            encodeDefaults = true
        }

        fun defaultKeywordRules(): List<PurchaseIntentKeywordRule> = listOf(
            // Order intent phrases (ordered longer/specific first)
            PurchaseIntentKeywordRule(
                id = "def_order_how",
                phrase = "كيف أطلب؟",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_order_want_order",
                phrase = "أريد أطلب",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_order_reserve",
                phrase = "احجز لي",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_order_send",
                phrase = "أرسل لي",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_order_buy",
                phrase = "اشتري",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_order_ordering",
                phrase = "بطلب",
                category = PurchaseIntentKeywordCategory.ORDER_INTENT,
                isEnabled = true,
                isDefault = true
            ),
            // Purchase desire words
            PurchaseIntentKeywordRule(
                id = "def_desire_ashti",
                phrase = "اشتي",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_oreed",
                phrase = "أريد",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_abgha_hamza",
                phrase = "أبغى",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_abgha_plain",
                phrase = "ابغى",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_ayez",
                phrase = "عايز",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_biddi",
                phrase = "بدي",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            ),
            PurchaseIntentKeywordRule(
                id = "def_desire_widdi",
                phrase = "ودي",
                category = PurchaseIntentKeywordCategory.PURCHASE_DESIRE,
                isEnabled = true,
                isDefault = true
            )
        )
    }
}
