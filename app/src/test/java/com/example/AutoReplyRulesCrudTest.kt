package com.example

import android.content.Context
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import com.example.data.backup.BackupManager
import com.example.data.local.AutoMateDatabase
import com.example.data.local.entity.MatchType
import com.example.data.local.entity.ReplyRuleEntity
import com.example.data.preferences.SettingsDataStore
import com.example.data.repository.AutoMateRepository
import com.example.ui.screens.RulesScreen
import com.example.ui.theme.AutoMateTheme
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AutoReplyRulesCrudTest {

    @get:Rule
    val composeRule = createComposeRule()

    private lateinit var context: Context
    private lateinit var db: AutoMateDatabase
    private lateinit var repository: AutoMateRepository

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        db = Room.inMemoryDatabaseBuilder(context, AutoMateDatabase::class.java)
            .allowMainThreadQueries()
            .build()
        repository = AutoMateRepository(
            replyRuleDao = db.replyRuleDao(),
            contactFilterDao = db.contactFilterDao(),
            replyLogDao = db.replyLogDao(),
            settingsDataStore = SettingsDataStore(context),
            backupManager = BackupManager(context, Json { ignoreUnknownKeys = true }),
            replyTemplateDao = db.replyTemplateDao()
        )
    }

    @After
    fun tearDown() {
        db.close()
    }

    @Test
    fun room_repository_crud_persists_create_read_update_toggle_and_delete() = runTest {
        repository.ensureStarterRulesIfEmpty()
        val starters = repository.rulesFlow.first()
        assertEquals(3, starters.size)

        // Create
        repository.upsertRule(
            ReplyRuleEntity(
                keyword = "مواعيد العمل",
                replyText = "نعمل يومياً من 9 صباحاً حتى 6 مساءً.",
                matchType = MatchType.CONTAINS,
                priority = 10
            )
        )

        // Read
        val allAfterCreate = repository.rulesFlow.first()
        val created = allAfterCreate.first { it.keyword == "مواعيد العمل" }
        val createdId = created.id
        assertTrue(createdId > 0L)
        assertEquals("نعمل يومياً من 9 صباحاً حتى 6 مساءً.", created.replyText)
        assertTrue(created.isEnabled)

        // Update
        repository.upsertRule(
            created.copy(
                keyword = "ساعات الدوام",
                replyText = "العمل من الأحد للخميس 9-5.",
                matchType = MatchType.EXACT,
                priority = 8
            )
        )
        val updated = repository.rulesFlow.first().first { it.id == createdId }
        assertEquals("ساعات الدوام", updated.keyword)
        assertEquals("العمل من الأحد للخميس 9-5.", updated.replyText)
        assertEquals(MatchType.EXACT, updated.matchType)
        assertEquals(8, updated.priority)

        // Toggle
        repository.setRuleEnabled(createdId, false)
        assertFalse(repository.rulesFlow.first().first { it.id == createdId }.isEnabled)

        // Delete
        repository.deleteRule(createdId)
        assertFalse(repository.rulesFlow.first().any { it.id == createdId })
    }

    @Test
    fun ui_creates_updates_toggles_and_deletes_rule_in_room() {
        var rulesState by mutableStateOf<List<ReplyRuleEntity>>(emptyList())

        composeRule.setContent {
            AutoMateTheme {
                RulesScreen(
                    rules = rulesState,
                    onSaveRule = { rule ->
                        runBlocking {
                            repository.upsertRule(rule)
                            rulesState = db.replyRuleDao().getAllRulesOnce()
                        }
                    },
                    onToggleRule = { id, enabled ->
                        runBlocking {
                            repository.setRuleEnabled(id, enabled)
                            rulesState = db.replyRuleDao().getAllRulesOnce()
                        }
                    },
                    onDeleteRule = { id ->
                        runBlocking {
                            repository.deleteRule(id)
                            rulesState = db.replyRuleDao().getAllRulesOnce()
                        }
                    }
                )
            }
        }
        composeRule.waitForIdle()

        // Empty state offers add CTA; click it to open editor and Create rule
        composeRule.onNodeWithTag("rules_empty_add_btn").assertIsDisplayed().performClick()
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("rule_keyword_input").performTextInput("خصم")
        composeRule.onNodeWithTag("rule_reply_input").performTextInput("استخدم كود VIP10 للخصم")
        composeRule.onNodeWithTag("save_rule_button").assertIsEnabled().performClick()
        composeRule.waitForIdle()

        assertEquals(1, rulesState.size)
        val created = rulesState.first()
        assertEquals("خصم", created.keyword)
        assertEquals("استخدم كود VIP10 للخصم", created.replyText)
        composeRule.onNodeWithTag("rule_card_${created.id}").assertIsDisplayed()

        // Edit rule
        composeRule.onNodeWithTag("rule_edit_btn_${created.id}").performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("rule_reply_input").performTextClearance()
        composeRule.onNodeWithTag("rule_reply_input").performTextInput("تم تحديث عرض الخصم إلى 20%")
        composeRule.onNodeWithTag("save_rule_button").performClick()
        composeRule.waitForIdle()

        assertEquals("تم تحديث عرض الخصم إلى 20%", rulesState.first().replyText)
        composeRule.onNodeWithText("تم تحديث عرض الخصم إلى 20%").assertIsDisplayed()

        // Toggle rule off and verify disabled filter
        composeRule.onNodeWithTag("rule_toggle_switch_${created.id}").performClick()
        composeRule.waitForIdle()
        assertFalse(rulesState.first().isEnabled)

        composeRule.onNodeWithTag("rules_filter_enabled").performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("rule_card_${created.id}").assertDoesNotExist()

        composeRule.onNodeWithTag("rules_filter_disabled").performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("rule_card_${created.id}").assertIsDisplayed()

        // Cancel delete keeps rule in Room
        composeRule.onNodeWithTag("rule_delete_btn_${created.id}").performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("delete_rule_cancel_btn").assertIsDisplayed().performClick()
        composeRule.waitForIdle()
        assertEquals(1, rulesState.size)

        // Confirm delete removes rule from Room
        composeRule.onNodeWithTag("rule_delete_btn_${created.id}").performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("delete_rule_confirm_btn").assertIsDisplayed().performClick()
        composeRule.waitForIdle()
        assertTrue(rulesState.isEmpty())
    }

    @Test
    fun ui_search_filters_rules_and_validates_regex_keywords() {
        val ruleA = ReplyRuleEntity(
            id = 10L,
            keyword = "شحن",
            replyText = "الشحن خلال يومين",
            matchType = MatchType.CONTAINS,
            isEnabled = true
        )
        val ruleB = ReplyRuleEntity(
            id = 11L,
            keyword = "ضمان",
            replyText = "الضمان لمدة سنة كاملة",
            matchType = MatchType.EXACT,
            isEnabled = true
        )

        var lastSaved: ReplyRuleEntity? = null
        composeRule.setContent {
            AutoMateTheme {
                RulesScreen(
                    rules = listOf(ruleA, ruleB),
                    onSaveRule = { lastSaved = it },
                    onToggleRule = { _, _ -> },
                    onDeleteRule = {}
                )
            }
        }
        composeRule.waitForIdle()

        // Search filters down to matching rule
        composeRule.onNodeWithTag("rules_search_input").performTextInput("ضمان")
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("rule_card_11").assertIsDisplayed()
        composeRule.onNodeWithTag("rule_card_10").assertDoesNotExist()

        // Open FAB editor and test live Regex validation
        composeRule.onNodeWithTag("add_rule_fab").performClick()
        composeRule.waitForIdle()

        composeRule.onNodeWithTag("rule_reply_input").performTextInput("رد تلقائي بالنمط")
        composeRule.onNodeWithText(MatchType.REGEX.labelAr).performScrollTo().performClick()
        composeRule.waitForIdle()

        // Invalid regex pattern disables save button and displays error
        composeRule.onNodeWithTag("rule_keyword_input").performScrollTo().performTextInput("[unclosed")
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("save_rule_button").assertIsNotEnabled()

        // Valid regex pattern re-enables save button and saves cleanly
        composeRule.onNodeWithTag("rule_keyword_input").performTextClearance()
        composeRule.onNodeWithTag("rule_keyword_input").performTextInput("^سعر.*")
        composeRule.waitForIdle()
        composeRule.onNodeWithTag("save_rule_button").assertIsEnabled().performClick()
        composeRule.waitForIdle()

        assertEquals("^سعر.*", lastSaved?.keyword)
        assertEquals(MatchType.REGEX, lastSaved?.matchType)
    }
}
