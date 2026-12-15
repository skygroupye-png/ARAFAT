package com.example.network.wordpress

import android.content.Context
import android.content.SharedPreferences
import androidx.core.content.edit
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class WordPressSyncPrefs internal constructor(
    context: Context?,
    private val overridePrefs: SharedPreferences?
) {
    @Inject
    constructor(@ApplicationContext context: Context) : this(context, null)

    private val prefs: SharedPreferences by lazy {
        overridePrefs ?: run {
            val appContext = requireNotNull(context) { "Context required for WordPressSyncPrefs" }
            val masterKey = MasterKey.Builder(appContext)
                .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
                .build()

            EncryptedSharedPreferences.create(
                appContext,
                PREFS_FILE_NAME,
                masterKey,
                EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
                EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
            )
        }
    }

    var customSiteUrl: String
        get() = prefs.getString(KEY_CUSTOM_SITE_URL, "").orEmpty().trim()
        set(value) {
            prefs.edit(commit = true) { putString(KEY_CUSTOM_SITE_URL, value.trim().trimEnd('/')) }
        }

    var endpointPath: String
        get() = prefs.getString(KEY_ENDPOINT_PATH, WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH)
            .orEmpty()
            .ifBlank { WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH }
        set(value) {
            val clean = value.trim().ifBlank { WordPressSyncConfig.DEFAULT_RULES_ENDPOINT_PATH }
            prefs.edit(commit = true) { putString(KEY_ENDPOINT_PATH, clean) }
        }

    var authMode: WordPressSyncAuthMode
        get() {
            val raw = prefs.getString(KEY_AUTH_MODE, "").orEmpty()
            return runCatching { WordPressSyncAuthMode.valueOf(raw) }
                .getOrDefault(WordPressSyncAuthMode.SMART_ADVISOR_API_KEY)
        }
        set(value) {
            prefs.edit(commit = true) { putString(KEY_AUTH_MODE, value.name) }
        }

    var wpUsername: String
        get() = prefs.getString(KEY_WP_USERNAME, "").orEmpty().trim()
        set(value) {
            prefs.edit(commit = true) { putString(KEY_WP_USERNAME, value.trim()) }
        }

    var lastRevision: Long
        get() = prefs.getLong(KEY_LAST_REVISION, 0L)
        set(value) {
            prefs.edit(commit = true) { putLong(KEY_LAST_REVISION, value.coerceAtLeast(0L)) }
        }

    var lastSyncTimeMs: Long
        get() = prefs.getLong(KEY_LAST_SYNC_AT_MS, 0L)
        set(value) {
            prefs.edit(commit = true) { putLong(KEY_LAST_SYNC_AT_MS, value.coerceAtLeast(0L)) }
        }

    var remoteRuleCount: Int
        get() = prefs.getInt(KEY_REMOTE_RULE_COUNT, 0)
        set(value) {
            prefs.edit(commit = true) { putInt(KEY_REMOTE_RULE_COUNT, value.coerceAtLeast(0)) }
        }

    var lastDirection: WordPressRuleSyncDirection?
        get() {
            val raw = prefs.getString(KEY_LAST_DIRECTION, "").orEmpty()
            return if (raw.isBlank()) null else runCatching { WordPressRuleSyncDirection.valueOf(raw) }.getOrNull()
        }
        set(value) {
            prefs.edit(commit = true) { putString(KEY_LAST_DIRECTION, value?.name.orEmpty()) }
        }

    var lastMessage: String?
        get() = prefs.getString(KEY_LAST_MESSAGE, null)
        set(value) {
            prefs.edit(commit = true) {
                if (value == null) remove(KEY_LAST_MESSAGE) else putString(KEY_LAST_MESSAGE, value)
            }
        }

    var autoSyncEnabled: Boolean
        get() = prefs.getBoolean(KEY_AUTO_SYNC_ENABLED, false)
        set(value) {
            prefs.edit(commit = true) { putBoolean(KEY_AUTO_SYNC_ENABLED, value) }
        }

    var autoSyncIntervalHours: Int
        get() = prefs.getInt(KEY_AUTO_SYNC_INTERVAL_HOURS, DEFAULT_AUTO_SYNC_INTERVAL_HOURS)
            .coerceIn(MIN_AUTO_SYNC_INTERVAL_HOURS, MAX_AUTO_SYNC_INTERVAL_HOURS)
        set(value) {
            prefs.edit(commit = true) {
                putInt(
                    KEY_AUTO_SYNC_INTERVAL_HOURS,
                    value.coerceIn(MIN_AUTO_SYNC_INTERVAL_HOURS, MAX_AUTO_SYNC_INTERVAL_HOURS)
                )
            }
        }

    var lastAutoSyncAttemptMs: Long
        get() = prefs.getLong(KEY_LAST_AUTO_SYNC_ATTEMPT_MS, 0L)
        set(value) {
            prefs.edit(commit = true) { putLong(KEY_LAST_AUTO_SYNC_ATTEMPT_MS, value.coerceAtLeast(0L)) }
        }

    var lastAutoSyncStatus: String?
        get() = prefs.getString(KEY_LAST_AUTO_SYNC_STATUS, null)
        set(value) {
            prefs.edit(commit = true) {
                if (value == null) remove(KEY_LAST_AUTO_SYNC_STATUS) else putString(KEY_LAST_AUTO_SYNC_STATUS, value)
            }
        }

    fun recordSyncMetadata(
        direction: WordPressRuleSyncDirection,
        revision: Long,
        remoteCount: Int,
        syncedAtMs: Long,
        message: String
    ) {
        prefs.edit(commit = true) {
            putString(KEY_LAST_DIRECTION, direction.name)
            putLong(KEY_LAST_REVISION, revision.coerceAtLeast(0L))
            putInt(KEY_REMOTE_RULE_COUNT, remoteCount.coerceAtLeast(0))
            putLong(KEY_LAST_SYNC_AT_MS, syncedAtMs.coerceAtLeast(0L))
            putString(KEY_LAST_MESSAGE, message)
        }
    }

    fun recordAutoSyncOutcome(attemptedAtMs: Long, statusMessage: String) {
        prefs.edit(commit = true) {
            putLong(KEY_LAST_AUTO_SYNC_ATTEMPT_MS, attemptedAtMs.coerceAtLeast(0L))
            putString(KEY_LAST_AUTO_SYNC_STATUS, statusMessage.trim())
        }
    }

    fun clear() {
        prefs.edit(commit = true) { clear() }
    }

    companion object {
        private const val PREFS_FILE_NAME = "automate_wp_sync_prefs"
        private const val KEY_CUSTOM_SITE_URL = "wp_custom_site_url"
        private const val KEY_ENDPOINT_PATH = "wp_endpoint_path"
        private const val KEY_AUTH_MODE = "wp_auth_mode"
        private const val KEY_WP_USERNAME = "wp_username"
        private const val KEY_LAST_REVISION = "wp_last_revision"
        private const val KEY_LAST_SYNC_AT_MS = "wp_last_sync_at_ms"
        private const val KEY_REMOTE_RULE_COUNT = "wp_remote_rule_count"
        private const val KEY_LAST_DIRECTION = "wp_last_direction"
        private const val KEY_LAST_MESSAGE = "wp_last_message"
        private const val KEY_AUTO_SYNC_ENABLED = "wp_auto_sync_enabled"
        private const val KEY_AUTO_SYNC_INTERVAL_HOURS = "wp_auto_sync_interval_hours"
        private const val KEY_LAST_AUTO_SYNC_ATTEMPT_MS = "wp_last_auto_sync_attempt_ms"
        private const val KEY_LAST_AUTO_SYNC_STATUS = "wp_last_auto_sync_status"

        const val DEFAULT_AUTO_SYNC_INTERVAL_HOURS = 12
        const val MIN_AUTO_SYNC_INTERVAL_HOURS = 1
        const val MAX_AUTO_SYNC_INTERVAL_HOURS = 24
    }
}
