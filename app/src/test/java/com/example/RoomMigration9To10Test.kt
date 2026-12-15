package com.example

import android.content.Context
import androidx.room.Room
import androidx.sqlite.db.SupportSQLiteDatabase
import androidx.sqlite.db.SupportSQLiteOpenHelper
import androidx.sqlite.db.framework.FrameworkSQLiteOpenHelperFactory
import androidx.test.core.app.ApplicationProvider
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.LeadChannel
import com.example.data.local.entity.LeadStatus
import com.example.data.local.entity.PotentialCustomerEntity
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import java.io.File

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36])
class RoomMigration9To10Test {

    @Test
    fun room_migration_9_to_10_preserves_existing_data_and_creates_potential_customers_table() = runTest {
        val context = ApplicationProvider.getApplicationContext<Context>()

        val schemaV9File = listOf(
            File("schemas/com.example.data.local.AutoMateDatabase/9.json"),
            File("app/schemas/com.example.data.local.AutoMateDatabase/9.json")
        ).firstOrNull { it.exists() }
        assertNotNull("9.json schema file must exist", schemaV9File)

        val rootV9 = Json.parseToJsonElement(schemaV9File!!.readText()).jsonObject
        val databaseV9 = rootV9["database"]!!.jsonObject
        val entitiesV9 = databaseV9["entities"]!!.jsonArray
        val setupQueriesV9 = databaseV9["setupQueries"]!!.jsonArray

        val dbFile = File(context.cacheDir, "migration_9_to_10_${System.nanoTime()}.db")
        if (dbFile.exists()) dbFile.delete()

        val v9Helper = FrameworkSQLiteOpenHelperFactory().create(
            SupportSQLiteOpenHelper.Configuration.builder(context)
                .name(dbFile.absolutePath)
                .callback(object : SupportSQLiteOpenHelper.Callback(9) {
                    override fun onCreate(db: SupportSQLiteDatabase) {
                        for (entity in entitiesV9) {
                            val obj = entity.jsonObject
                            val tableName = obj["tableName"]!!.jsonPrimitive.content
                            val createSql = obj["createSql"]!!.jsonPrimitive.content
                                .replace("\${TABLE_NAME}", tableName)
                            db.execSQL(createSql)
                            obj["indices"]?.jsonArray?.forEach { idx ->
                                val idxSql = idx.jsonObject["createSql"]!!.jsonPrimitive.content
                                    .replace("\${TABLE_NAME}", tableName)
                                db.execSQL(idxSql)
                            }
                        }
                        for (q in setupQueriesV9) {
                            db.execSQL(q.jsonPrimitive.content)
                        }
                    }

                    override fun onUpgrade(db: SupportSQLiteDatabase, oldVersion: Int, newVersion: Int) = Unit
                })
                .build()
        )

        v9Helper.writableDatabase.apply {
            execSQL(
                """
                INSERT INTO server_config (id, isEnabled, url, method, contentType, headersJson, requestFieldsJson, responseReplyKey, timeoutSeconds, retryCount, sendOnGroup, sendOnPrivate, updatedAt, webhookMode, toolDescription, toolMaxResponseChars)
                VALUES (1, 1, 'https://erp.example.com/hook', 'POST', 'JSON', '[]', '[]', 'reply', 30, 3, 'KEYWORD_ONLY', 1, 1700000000, 'AI_TOOL', 'ERP', 2000)
                """.trimIndent()
            )
            execSQL(
                """
                INSERT INTO reply_rules (id, keyword, replyText, matchType, isEnabled, priority, hitCount, createdAt, replyType, imageUri, templateId)
                VALUES (15, 'توصيل', 'التوصيل خلال 24 ساعة', 'CONTAINS', 1, 10, 3, 1700000000, 'TEXT', NULL, NULL)
                """.trimIndent()
            )
            close()
        }
        v9Helper.close()

        val migratedDb = Room.databaseBuilder(
            context,
            AutoMateDatabase::class.java,
            dbFile.absolutePath
        )
            .addMigrations(AutoMateDatabase.MIGRATION_9_10)
            .allowMainThreadQueries()
            .build()

        // Existing v9 data remains intact
        val serverConfig = migratedDb.serverConfigDao().get()
        assertNotNull(serverConfig)
        assertEquals("https://erp.example.com/hook", serverConfig?.url)
        val rule = migratedDb.replyRuleDao().getAllRulesOnce().firstOrNull { it.id == 15L }
        assertNotNull(rule)
        assertEquals("توصيل", rule?.keyword)

        // New potential_customers table works cleanly
        val lead = PotentialCustomerEntity(
            leadKey = "WHATSAPP:967771234567",
            channel = LeadChannel.WHATSAPP.name,
            packageName = "com.whatsapp",
            contactName = "أحمد صالح",
            rawSenderName = "+967771234567",
            phoneNumber = "+967771234567",
            lastIntentMessage = "اشتي جوال سامسونج",
            lastMessageTimestamp = 1_700_000_500L,
            matchedKeywordsJson = PotentialCustomerEntity.encodeKeywords(listOf("اشتي")),
            classificationReason = "رغبة شراء واضحة عبر «اشتي»",
            intentCategory = "PURCHASE_DESIRE",
            status = LeadStatus.NEW.name,
            messageCount = 1,
            createdAt = 1_700_000_500L,
            updatedAt = 1_700_000_500L
        )
        migratedDb.potentialCustomerDao().upsert(lead)
        val saved = migratedDb.potentialCustomerDao().getByLeadKey("WHATSAPP:967771234567")
        assertNotNull(saved)
        assertEquals("أحمد صالح", saved?.contactName)
        assertEquals(LeadChannel.WHATSAPP, saved?.effectiveChannel())
        assertTrue(saved?.matchedKeywordsList()?.contains("اشتي") == true)

        migratedDb.close()
        dbFile.delete()
    }
}
