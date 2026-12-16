package com.example.engine

import android.app.Notification
import android.os.Build
import android.service.notification.StatusBarNotification

enum class NotificationEventType {
    PRIVATE_OR_GROUP_CHAT,
    COMMENT,
    STATUS_OR_STORY
}

enum class NotificationFilterAction {
    ALLOW,
    SKIP
}

data class NotificationEventInput(
    val packageName: String,
    val sbnTag: String? = null,
    val channelId: String? = null,
    val category: String? = null,
    val title: String = "",
    val subText: String? = null,
    val summaryText: String? = null,
    val infoText: String? = null,
    val hasMessagingStyle: Boolean = false,
    val hasReplyAction: Boolean = false
)

data class NotificationEventDecision(
    val action: NotificationFilterAction,
    val eventType: NotificationEventType,
    val reasonCode: String,
    val reasonAr: String
)

/**
 * Classifies notifications using verified Android structural metadata (channelId, category,
 * sbnTag, subText/summaryText/infoText, MessagingStyle presence) so confirmed comments and
 * status/story events are ignored cleanly without ever relying on replyAction presence alone
 * or blocking genuine private DMs because of message body text similarities.
 */
object NotificationEventClassifier {

    private val STATUS_CHANNEL_OR_TAG_REGEX = Regex(
        pattern = """(^|[._:/\-])(story|stories|story_replies|story_reply|status|status_updates?|status_reactions?|whatsapp_status|ig_stories|fb_stories|moments)([._:/\-]|$)""",
        option = RegexOption.IGNORE_CASE
    )

    private val COMMENT_CHANNEL_OR_TAG_REGEX = Regex(
        pattern = """(^|[._:/\-])(comment|comments|post_comments?|comment_replies|comment_reply|live_comments?|reel_comments?|ig_comments|fb_comments|feed_comments)([._:/\-]|$)""",
        option = RegexOption.IGNORE_CASE
    )

    private val STATUS_STRUCTURAL_TEXT_REGEX = Regex(
        pattern = """(\breplied to your story\b|\badded to their story\b|\bstory update\b|\bstatus update\b|رد[تْ]?\s+على\s+قصتك|رد[تْ]?\s+على\s+حالتك|تحديثات?\s+الحالة|أضاف\s+حالة\s+جديدة|أضافت\s+حالة\s+جديدة)""",
        option = RegexOption.IGNORE_CASE
    )

    private val COMMENT_STRUCTURAL_TEXT_REGEX = Regex(
        pattern = """(\bcommented on your\b|\breplied to your comment\b|\bmentioned you in a comment\b|\bcomments?\b|عل[ّق]+\s+على\s+(?:منشورك|صورتك|فيديو|مقطعك)|عل[ّق]+ت\s+على\s+(?:منشورك|صورتك|فيديو|مقطعك)|رد[ّتْ]?\s+على\s+تعليقك|أشار\s+إليك\s+في\s+تعليق|التعليقات\s*:)""",
        option = RegexOption.IGNORE_CASE
    )

    private val COMMENT_TITLE_EVENT_PHRASE_REGEX = Regex(
        pattern = """(\bcommented on your\b|\breplied to your comment\b|\bmentioned you in a comment\b|عل[ّق]+\s+على\s+(?:منشورك|صورتك|فيديو|مقطعك)|عل[ّق]+ت\s+على\s+(?:منشورك|صورتك|فيديو|مقطعك)|رد[ّتْ]?\s+على\s+تعليقك|أشار\s+إليك\s+في\s+تعليق)""",
        option = RegexOption.IGNORE_CASE
    )

    private val STATUS_TITLE_EVENT_PHRASE_REGEX = Regex(
        pattern = """(\breplied to your story\b|\badded to (?:his|her|their) story\b|رد[تْ]?\s+على\s+قصتك|أضاف\s+حالة\s+جديدة|أضافت\s+حالة\s+جديدة)""",
        option = RegexOption.IGNORE_CASE
    )

    fun fromStatusBarNotification(sbn: StatusBarNotification): NotificationEventInput {
        val notification = sbn.notification
        val extras = notification?.extras
        val channelId = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            notification?.channelId
        } else {
            null
        }
        val hasReplyAction = notification?.actions?.any { it.remoteInputs?.isNotEmpty() == true } == true
        val hasMessagingStyle = extras?.containsKey(Notification.EXTRA_MESSAGES) == true ||
            notification?.category == Notification.CATEGORY_MESSAGE

        return NotificationEventInput(
            packageName = sbn.packageName.orEmpty(),
            sbnTag = sbn.tag,
            channelId = channelId,
            category = notification?.category,
            title = extras?.getCharSequence(Notification.EXTRA_TITLE)?.toString()?.trim().orEmpty(),
            subText = extras?.getCharSequence(Notification.EXTRA_SUB_TEXT)?.toString()?.trim(),
            summaryText = extras?.getCharSequence(Notification.EXTRA_SUMMARY_TEXT)?.toString()?.trim(),
            infoText = extras?.getCharSequence(Notification.EXTRA_INFO_TEXT)?.toString()?.trim(),
            hasMessagingStyle = hasMessagingStyle,
            hasReplyAction = hasReplyAction
        )
    }

    private val SYSTEM_IGNORED_PACKAGES = setOf(
        "com.android.systemui",
        "android",
        "com.android.settings",
        "com.android.vending",
        "com.google.android.gms",
        "com.android.phone",
        "com.android.providers.downloads"
    )

    fun classify(input: NotificationEventInput): NotificationEventDecision {
        val pkg = input.packageName.trim().lowercase()
        if (pkg in SYSTEM_IGNORED_PACKAGES) {
            return NotificationEventDecision(
                action = NotificationFilterAction.SKIP,
                eventType = NotificationEventType.STATUS_OR_STORY,
                reasonCode = "system_package_ignored",
                reasonAr = "تم تجاهل إشعار نظام غير متعلق بالمحادثات"
            )
        }
        val channel = input.channelId?.trim().orEmpty()
        val tag = input.sbnTag?.trim().orEmpty()
        val category = input.category?.trim().orEmpty()
        val structuralText = listOfNotNull(
            input.subText?.trim()?.takeIf { it.isNotEmpty() },
            input.summaryText?.trim()?.takeIf { it.isNotEmpty() },
            input.infoText?.trim()?.takeIf { it.isNotEmpty() }
        ).joinToString(" | ")
        val title = input.title.trim()

        // 1. Confirmed Status / Story metadata
        if (category.equals("status", ignoreCase = true) ||
            (channel.isNotEmpty() && STATUS_CHANNEL_OR_TAG_REGEX.containsMatchIn(channel)) ||
            (tag.isNotEmpty() && STATUS_CHANNEL_OR_TAG_REGEX.containsMatchIn(tag))
        ) {
            return NotificationEventDecision(
                action = NotificationFilterAction.SKIP,
                eventType = NotificationEventType.STATUS_OR_STORY,
                reasonCode = "confirmed_status_or_story_channel",
                reasonAr = "تم تجاهل الإشعار لأنه إشعار حالة/قصة مؤكد (channel/tag/category)"
            )
        }
        if (structuralText.isNotEmpty() && STATUS_STRUCTURAL_TEXT_REGEX.containsMatchIn(structuralText)) {
            return NotificationEventDecision(
                action = NotificationFilterAction.SKIP,
                eventType = NotificationEventType.STATUS_OR_STORY,
                reasonCode = "confirmed_status_or_story_metadata",
                reasonAr = "تم تجاهل الإشعار لأنه تحديث حالة/قصة مؤكد في بيانات الإشعار"
            )
        }

        // 2. Confirmed Comment metadata (evaluated BEFORE checking replyAction or MessagingStyle;
        // social apps frequently attach inline Reply buttons on post comments).
        if ((channel.isNotEmpty() && COMMENT_CHANNEL_OR_TAG_REGEX.containsMatchIn(channel)) ||
            (tag.isNotEmpty() && COMMENT_CHANNEL_OR_TAG_REGEX.containsMatchIn(tag))
        ) {
            return NotificationEventDecision(
                action = NotificationFilterAction.SKIP,
                eventType = NotificationEventType.COMMENT,
                reasonCode = "confirmed_comment_channel",
                reasonAr = "تم تجاهل الإشعار لأنه تعليق مؤكد (channel/tag)"
            )
        }
        if (structuralText.isNotEmpty() && COMMENT_STRUCTURAL_TEXT_REGEX.containsMatchIn(structuralText)) {
            return NotificationEventDecision(
                action = NotificationFilterAction.SKIP,
                eventType = NotificationEventType.COMMENT,
                reasonCode = "confirmed_comment_metadata",
                reasonAr = "تم تجاهل الإشعار لأنه تعليق مؤكد في بيانات الإشعار الفرعية"
            )
        }

        // For non-MessagingStyle notifications (or CATEGORY_SOCIAL), check explicit full event phrases in title.
        if (!input.hasMessagingStyle) {
            if (title.isNotEmpty() && STATUS_TITLE_EVENT_PHRASE_REGEX.containsMatchIn(title)) {
                return NotificationEventDecision(
                    action = NotificationFilterAction.SKIP,
                    eventType = NotificationEventType.STATUS_OR_STORY,
                    reasonCode = "confirmed_status_or_story_title_event",
                    reasonAr = "تم تجاهل الإشعار لأنه إشعار حالة/قصة مؤكد من عنوان الحدث"
                )
            }
            if (title.isNotEmpty() && COMMENT_TITLE_EVENT_PHRASE_REGEX.containsMatchIn(title)) {
                return NotificationEventDecision(
                    action = NotificationFilterAction.SKIP,
                    eventType = NotificationEventType.COMMENT,
                    reasonCode = "confirmed_comment_title_event",
                    reasonAr = "تم تجاهل الإشعار لأنه إشعار تعليق مؤكد من عنوان الحدث"
                )
            }
            if (category.equals(Notification.CATEGORY_SOCIAL, ignoreCase = true) && !input.hasReplyAction) {
                return NotificationEventDecision(
                    action = NotificationFilterAction.SKIP,
                    eventType = NotificationEventType.COMMENT,
                    reasonCode = "confirmed_social_non_message_category",
                    reasonAr = "تم تجاهل إشعار تفاعل اجتماعي غير خاص (CATEGORY_SOCIAL)"
                )
            }
        }

        // 3. Otherwise allow valid DM/group chats without relying on replyAction alone
        // and never blocking uncertain private notifications.
        return if (input.hasMessagingStyle) {
            NotificationEventDecision(
                action = NotificationFilterAction.ALLOW,
                eventType = NotificationEventType.PRIVATE_OR_GROUP_CHAT,
                reasonCode = "verified_messaging_style_chat",
                reasonAr = "السماح بالإشعار: محادثة MessagingStyle موثقة"
            )
        } else {
            NotificationEventDecision(
                action = NotificationFilterAction.ALLOW,
                eventType = NotificationEventType.PRIVATE_OR_GROUP_CHAT,
                reasonCode = "private_chat_default_no_confirmed_comment_or_status",
                reasonAr = "السماح بالإشعار: لا يوجد مؤشر مؤكد لتعليق أو حالة"
            )
        }
    }
}
