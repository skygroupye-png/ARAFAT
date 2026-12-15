package com.example.ui.navigation

import kotlinx.serialization.Serializable

@Serializable
data object HomeRoute

@Serializable
data object DashboardRoute

@Serializable
data object RulesRoute

@Serializable
data object ToolsAndMemoryRoute

@Serializable
data object SettingsRoute

@Serializable
data object ContactsFilterRoute

@Serializable
data object ServerRoute

@Serializable
data object SaSettingsRoute

@Serializable
data object LogsRoute

@Serializable
data object AISettingsRoute

@Serializable
data object StatisticsRoute

@Serializable
data object MenuReplyRoute

@Serializable
data object FollowUpRoute

@Serializable
data class TestReplyRoute(
    val initialTab: Int = 0,
    val prefillMessage: String = ""
)

@Serializable
data object ReplyTemplatesRoute

@Serializable
data object DiagnosticsRoute

@Serializable
data object PotentialCustomersRoute

@Serializable
data object PurchaseIntentKeywordsRoute
