<?php
/**
 * Customer data schema for Smart Advisor.
 * This class creates storage only; consent enforcement and CRUD APIs are implemented separately.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Customer_Database {
    const DB_VERSION = '1.6.0';
    const DB_VERSION_OPTION = 'sa_customer_db_version';

    /** Database upgrades are invoked directly from the plugin's plugins_loaded callback. */
    public static function init() {
        self::maybe_upgrade();
    }

    public static function maybe_upgrade() {
        $installed = get_option( self::DB_VERSION_OPTION, '' );
        if ( version_compare( (string) $installed, self::DB_VERSION, '>=' ) ) {
            return;
        }
        self::install();
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $profiles = $wpdb->prefix . 'sa_customer_profiles';
        $searches = $wpdb->prefix . 'sa_customer_searches';
        $sizes = $wpdb->prefix . 'sa_customer_sizes';
        $preferences = $wpdb->prefix . 'sa_customer_preferences';
        $summaries = $wpdb->prefix . 'sa_conversation_summaries';
        $projects = $wpdb->prefix . 'sa_customer_projects';
        $events = $wpdb->prefix . 'sa_customer_events';
        $project_progress = $wpdb->prefix . 'sa_project_progress';
        $automate_memories = $wpdb->prefix . 'sa_automate_memories';
        $automate_events = $wpdb->prefix . 'sa_automate_memory_events';
        $whatsapp_inbox = $wpdb->prefix . 'sa_whatsapp_inbox';
        $action_idempotency = $wpdb->prefix . 'sa_action_idempotency';
        $whatsapp_outbox = $wpdb->prefix . 'sa_whatsapp_outbox';
        $agent_pending_actions = $wpdb->prefix . 'sa_agent_pending_actions';
        $agent_decision_logs = $wpdb->prefix . 'sa_agent_decision_logs';

        $sql = [];
        $sql[] = "CREATE TABLE {$profiles} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            consent_status varchar(20) NOT NULL DEFAULT 'pending',
            consent_version varchar(20) NOT NULL DEFAULT '',
            consented_at datetime DEFAULT NULL,
            revoked_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id),
            KEY consent_status (consent_status)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$searches} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned DEFAULT NULL,
            session_hash char(64) DEFAULT NULL,
            search_query text NOT NULL,
            result_product_ids longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id_created (user_id,created_at),
            KEY session_hash (session_hash),
            KEY created_at (created_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$sizes} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            category_id bigint(20) unsigned DEFAULT NULL,
            product_id bigint(20) unsigned DEFAULT NULL,
            size_key varchar(100) NOT NULL,
            size_value varchar(255) NOT NULL,
            source varchar(30) NOT NULL DEFAULT 'customer',
            confidence decimal(5,2) DEFAULT NULL,
            is_latest tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_category (user_id,category_id),
            KEY user_product (user_id,product_id),
            KEY user_latest (user_id,is_latest)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$preferences} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            preference_key varchar(100) NOT NULL,
            preference_value longtext NOT NULL,
            source varchar(20) NOT NULL DEFAULT 'customer',
            confidence decimal(5,4) DEFAULT NULL,
            is_confirmed tinyint(1) NOT NULL DEFAULT 1,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_preference (user_id,preference_key)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$projects} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            project_name varchar(150) NOT NULL,
            project_type varchar(40) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            budget_min decimal(18,4) DEFAULT NULL,
            budget_max decimal(18,4) DEFAULT NULL,
            target_date date DEFAULT NULL,
            notes text DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_status (user_id,status),
            KEY user_updated (user_id,updated_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$summaries} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned DEFAULT NULL,
            session_hash char(64) DEFAULT NULL,
            summary longtext NOT NULL,
            context_data longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id_updated (user_id,updated_at),
            KEY session_hash (session_hash)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            event_type varchar(20) NOT NULL,
            reference_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_price decimal(18,4) DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_type_date (user_id,event_type,created_at),
            KEY user_product (user_id,product_id),
            KEY product_type (product_id,event_type)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$project_progress} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            project_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            item_key varchar(100) NOT NULL,
            item_title varchar(190) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            actual_cost decimal(18,4) NOT NULL DEFAULT 0,
            notes text DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY project_item (project_id,item_key),
            KEY user_project (user_id,project_id),
            KEY project_status (project_id,status)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$automate_memories} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            customer_key varchar(191) NOT NULL,
            domain varchar(40) NOT NULL DEFAULT 'general',
            user_id bigint(20) unsigned DEFAULT NULL,
            phone varchar(32) NOT NULL DEFAULT '',
            summary longtext DEFAULT NULL,
            preferences_json longtext DEFAULT NULL,
            interests_json longtext DEFAULT NULL,
            constraints_json longtext DEFAULT NULL,
            is_confirmed tinyint(1) NOT NULL DEFAULT 1,
            consent_granted tinyint(1) NOT NULL DEFAULT 0,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            last_event_id varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY customer_domain (customer_key,domain),
            KEY user_id (user_id),
            KEY updated_at (updated_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$automate_events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            customer_key varchar(191) NOT NULL,
            event_id varchar(100) NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY customer_event (customer_key,event_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$whatsapp_inbox} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider varchar(40) NOT NULL DEFAULT 'generic',
            message_id varchar(191) NOT NULL,
            sender_hash char(64) NOT NULL DEFAULT '',
            owner_token char(36) DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'PROCESSING',
            response_payload longtext DEFAULT NULL,
            http_status smallint(6) NOT NULL DEFAULT 200,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            lease_expires_at datetime DEFAULT NULL,
            attempt_count int(10) unsigned NOT NULL DEFAULT 1,
            last_error text DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY provider_message (provider,message_id),
            KEY status_lease (status,lease_expires_at),
            KEY sender_updated (sender_hash,updated_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$action_idempotency} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            scope varchar(40) NOT NULL,
            idempotency_key varchar(191) NOT NULL,
            actor_hash char(64) NOT NULL DEFAULT '',
            owner_token char(36) DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'PROCESSING',
            response_payload longtext DEFAULT NULL,
            http_status smallint(6) NOT NULL DEFAULT 200,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            lease_expires_at datetime DEFAULT NULL,
            attempt_count int(10) unsigned NOT NULL DEFAULT 1,
            last_error text DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY scope_key (scope,idempotency_key),
            KEY status_lease (status,lease_expires_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$whatsapp_outbox} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            idempotency_key varchar(191) NOT NULL,
            provider varchar(40) NOT NULL DEFAULT 'whatsapp_cloud',
            inbound_message_id varchar(191) NOT NULL DEFAULT '',
            inbox_id bigint(20) unsigned DEFAULT NULL,
            recipient_phone varchar(32) NOT NULL DEFAULT '',
            sender_hash char(64) NOT NULL DEFAULT '',
            delivery_mode varchar(30) NOT NULL DEFAULT 'auto_api',
            message_type varchar(30) NOT NULL DEFAULT 'text',
            reply_text longtext NOT NULL,
            payload_json longtext DEFAULT NULL,
            status varchar(32) NOT NULL DEFAULT 'QUEUED',
            owner_token char(36) DEFAULT NULL,
            outbound_wamid varchar(191) DEFAULT NULL,
            echo_wamid varchar(191) DEFAULT NULL,
            attempt_count int(10) unsigned NOT NULL DEFAULT 0,
            max_attempts int(10) unsigned NOT NULL DEFAULT 3,
            next_attempt_at datetime DEFAULT NULL,
            last_error text DEFAULT NULL,
            graph_http_status smallint(6) DEFAULT NULL,
            sent_at datetime DEFAULT NULL,
            delivered_at datetime DEFAULT NULL,
            read_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY outbound_wamid (outbound_wamid),
            KEY status_next (status,next_attempt_at),
            KEY sender_status (sender_hash,status,updated_at),
            KEY updated_at (updated_at)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$agent_pending_actions} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            action_token varchar(64) NOT NULL,
            sender_hash char(64) NOT NULL,
            user_id bigint(20) unsigned DEFAULT NULL,
            action_type varchar(40) NOT NULL,
            action_payload longtext NOT NULL,
            summary_text text NOT NULL,
            status varchar(30) NOT NULL DEFAULT 'PENDING_APPROVAL',
            idempotency_key varchar(191) NOT NULL DEFAULT '',
            decision_source varchar(40) NOT NULL DEFAULT '',
            execution_result longtext DEFAULT NULL,
            expires_at datetime NOT NULL,
            resolved_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY action_token (action_token),
            KEY sender_status_exp (sender_hash,status,expires_at),
            KEY user_status (user_id,status)
        ) {$charset_collate};";

        $sql[] = "CREATE TABLE {$agent_decision_logs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            trace_id varchar(64) NOT NULL DEFAULT '',
            provider varchar(40) NOT NULL DEFAULT 'whatsapp_cloud',
            inbound_message_id varchar(191) NOT NULL DEFAULT '',
            sender_hash char(64) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned DEFAULT NULL,
            intent varchar(60) NOT NULL DEFAULT '',
            selected_tool varchar(60) NOT NULL DEFAULT '',
            engine_used varchar(40) NOT NULL DEFAULT '',
            fallback_triggered tinyint(1) NOT NULL DEFAULT 0,
            delivery_mode varchar(30) NOT NULL DEFAULT 'auto_api',
            approval_required tinyint(1) NOT NULL DEFAULT 0,
            outcome varchar(30) NOT NULL DEFAULT 'SUCCESS',
            latency_ms int(10) unsigned NOT NULL DEFAULT 0,
            request_excerpt varchar(255) NOT NULL DEFAULT '',
            decision_meta longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY trace_id (trace_id),
            KEY sender_created (sender_hash,created_at),
            KEY intent_created (intent,created_at),
            KEY created_at (created_at)
        ) {$charset_collate};";

        foreach ( $sql as $statement ) {
            dbDelta( $statement );
        }

        $missing = [];
        foreach ( [ $profiles, $searches, $sizes, $preferences, $summaries, $projects, $events, $project_progress, $automate_memories, $automate_events, $whatsapp_inbox, $action_idempotency, $whatsapp_outbox, $agent_pending_actions, $agent_decision_logs ] as $table_name ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
            if ( $exists !== $table_name ) { $missing[] = $table_name; }
        }
        if ( $missing ) {
            error_log( '[Smart Advisor] dbDelta failed: ' . implode( ', ', $missing ) );
            return;
        }

        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
    }
}
