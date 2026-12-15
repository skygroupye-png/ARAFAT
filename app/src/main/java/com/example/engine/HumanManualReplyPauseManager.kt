package com.example.engine

import android.content.Context
import android.content.SharedPreferences
import androidx.core.content.edit
import com.example.data.preferences.AiSettingsState
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.Serializable
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import java.util.concurrent.ConcurrentHashMap
import javax.inject.Inject
import javax.inject.Singleton

@Serializable
internal data class StoredManualFreezeEntry(
    val triggeredAtMs: Long,
    val clearedAtMs: Long = 0L
)

data class ManualReplyFreezeCheckResult(
    val isFrozen: Boolean,
    val remainingSeconds: Long = 0L,
    val remainingMinutes: Int = 0,
    val reason: String = ""
)

/**
 * Per-conversation temporary freeze after a genuine manual human reply is detected.
 * Entries are isolated strictly by canonical [ConversationKey] (app + source + peer/group ID).
 * Bot echoes must NEVER call [freeze].
 */
@Singleton
class HumanManualReplyPauseManager internal constructor(
    private val context: Context?,
    private val overridePrefs: SharedPreferences?,
    private val clockMs: () -> Long = { System.currentTimeMillis() }
) {
    @Inject
    constructor(@ApplicationContext context: Context) : this(context, null, { System.currentTimeMillis() })

    private val prefs: SharedPreferences by lazy {
        overridePrefs ?: run {
            val appContext = requireNotNull(context) { "Context required for HumanManualReplyPauseManager" }
            appContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        }
    }

    private val lock = Any()
    private val entries = ConcurrentHashMap<String, StoredManualFreezeEntry>()
    private val _activeFreezeCount = MutableStateFlow(0)
    val activeFreezeCount: StateFlow<Int> = _activeFreezeCount.asStateFlow()

    @Volatile
    private var loaded = false

    @Volatile
    private var globalClearedAtMs: Long = 0L

    fun freeze(
        convKey: String,
        freezeMinutes: Int = AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES,
        nowMs: Long = clockMs()
    ): Boolean {
        val cleanKey = convKey.trim()
        if (cleanKey.isEmpty()) return false
        ensureLoaded()
        synchronized(lock) {
            entries[cleanKey] = StoredManualFreezeEntry(
                triggeredAtMs = nowMs,
                clearedAtMs = 0L
            )
            persistLocked()
            updateActiveCountLocked(freezeMinutes, nowMs)
        }
        return true
    }

    fun isFrozen(
        convKey: String,
        settings: AiSettingsState,
        nowMs: Long = clockMs()
    ): ManualReplyFreezeCheckResult {
        val cleanKey = convKey.trim()
        if (!settings.pauseOnManualReplyEnabled || cleanKey.isEmpty()) {
            return ManualReplyFreezeCheckResult(isFrozen = false)
        }
        ensureLoaded()

        val freezeDurationMs = clampFreezeMinutes(settings.manualReplyFreezeMinutes) * 60_000L
        val entry = synchronized(lock) { entries[cleanKey] }
            ?: return ManualReplyFreezeCheckResult(isFrozen = false)

        if (entry.triggeredAtMs <= 0L ||
            entry.triggeredAtMs <= globalClearedAtMs ||
            entry.clearedAtMs >= entry.triggeredAtMs
        ) {
            return ManualReplyFreezeCheckResult(isFrozen = false)
        }

        val elapsedMs = nowMs - entry.triggeredAtMs
        if (elapsedMs !in 0L until freezeDurationMs) {
            synchronized(lock) {
                entries.remove(cleanKey)
                persistLocked()
                updateActiveCountLocked(settings.manualReplyFreezeMinutes, nowMs)
            }
            return ManualReplyFreezeCheckResult(isFrozen = false)
        }

        val remainingMs = (freezeDurationMs - elapsedMs).coerceAtLeast(1L)
        val remainingSec = ((remainingMs + 999L) / 1000L).coerceAtLeast(1L)
        val remainingMin = ((remainingMs + 59_999L) / 60_000L).toInt().coerceAtLeast(1)
        return ManualReplyFreezeCheckResult(
            isFrozen = true,
            remainingSeconds = remainingSec,
            remainingMinutes = remainingMin,
            reason = "تم تجميد الرد التلقائي لهذه المحادثة بعد الرد اليدوي (متبقي ${HumanHandoffPauseManager.formatRemainingAr(remainingMin)})"
        )
    }

    fun remainingSeconds(
        convKey: String,
        freezeMinutes: Int = AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES,
        nowMs: Long = clockMs()
    ): Long {
        val result = isFrozen(
            convKey = convKey,
            settings = AiSettingsState(
                pauseOnManualReplyEnabled = true,
                manualReplyFreezeMinutes = clampFreezeMinutes(freezeMinutes)
            ),
            nowMs = nowMs
        )
        return if (result.isFrozen) result.remainingSeconds else 0L
    }

    fun clear(
        convKey: String,
        freezeMinutes: Int = AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES,
        nowMs: Long = clockMs()
    ): Boolean {
        val cleanKey = convKey.trim()
        if (cleanKey.isEmpty()) return false
        ensureLoaded()
        var cleared = false
        synchronized(lock) {
            val existing = entries[cleanKey]
            if (existing != null) {
                if (existing.clearedAtMs < existing.triggeredAtMs) {
                    cleared = true
                }
                entries[cleanKey] = existing.copy(clearedAtMs = nowMs)
                persistLocked()
                updateActiveCountLocked(freezeMinutes, nowMs)
            }
        }
        return cleared
    }

    fun clearAll(nowMs: Long = clockMs()) {
        ensureLoaded()
        synchronized(lock) {
            globalClearedAtMs = nowMs
            entries.clear()
            prefs.edit(commit = true) {
                putString(KEY_ENTRIES_JSON, "{}")
                putLong(KEY_GLOBAL_CLEARED_AT, nowMs)
            }
            _activeFreezeCount.value = 0
        }
    }

    fun refreshActiveCount(freezeMinutes: Int, nowMs: Long = clockMs()): Int {
        ensureLoaded()
        synchronized(lock) {
            return updateActiveCountLocked(freezeMinutes, nowMs)
        }
    }

    private fun clampFreezeMinutes(minutes: Int): Int =
        minutes.coerceIn(
            AiSettingsState.MIN_MANUAL_REPLY_FREEZE_MINUTES,
            AiSettingsState.MAX_MANUAL_REPLY_FREEZE_MINUTES
        )

    private fun ensureLoaded() {
        if (loaded) return
        synchronized(lock) {
            if (loaded) return
            globalClearedAtMs = prefs.getLong(KEY_GLOBAL_CLEARED_AT, 0L)
            val raw = prefs.getString(KEY_ENTRIES_JSON, null)
            if (!raw.isNullOrBlank()) {
                runCatching {
                    val decoded = json.decodeFromString<Map<String, StoredManualFreezeEntry>>(raw)
                    entries.clear()
                    entries.putAll(decoded)
                }
            }
            updateActiveCountLocked(AiSettingsState.DEFAULT_MANUAL_REPLY_FREEZE_MINUTES, clockMs())
            loaded = true
        }
    }

    private fun persistLocked() {
        val now = clockMs()
        val maxRetentionMs = AiSettingsState.MAX_MANUAL_REPLY_FREEZE_MINUTES * 60_000L
        val iterator = entries.entries.iterator()
        while (iterator.hasNext()) {
            val item = iterator.next().value
            val latestTs = maxOf(item.triggeredAtMs, item.clearedAtMs)
            if (latestTs > 0L && (now - latestTs) > maxRetentionMs) {
                iterator.remove()
            }
        }
        prefs.edit(commit = true) {
            putString(KEY_ENTRIES_JSON, json.encodeToString(entries.toMap()))
        }
    }

    private fun updateActiveCountLocked(freezeMinutes: Int, nowMs: Long): Int {
        val durationMs = clampFreezeMinutes(freezeMinutes) * 60_000L
        val count = entries.values.count { entry ->
            entry.triggeredAtMs > 0L &&
                entry.triggeredAtMs > globalClearedAtMs &&
                entry.clearedAtMs < entry.triggeredAtMs &&
                (nowMs - entry.triggeredAtMs) in 0L until durationMs
        }
        _activeFreezeCount.value = count
        return count
    }

    companion object {
        private const val PREFS_NAME = "automate_manual_reply_freeze_prefs"
        private const val KEY_ENTRIES_JSON = "manual_reply_freeze_entries_json"
        private const val KEY_GLOBAL_CLEARED_AT = "manual_reply_freeze_global_cleared_at"
        private val json = Json { ignoreUnknownKeys = true }
    }
}
