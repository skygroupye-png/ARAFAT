<?php
/**
 * Smart Advisor - Question Template Manager Database Schema & Migrations
 *
 * Implements the persistent source-of-truth schema for smart question templates,
 * immutable version snapshots, WooCommerce bindings, and anonymized learning
 * suggestions with atomic unique-session deduplication.
 *
 * Strictly uses dbDelta(), {$wpdb->prefix}sa_ table prefix, no Foreign Keys for
 * broad MySQL/MariaDB compatibility, and version-gated upgrades via sa_qtm_db_version.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Database {

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'sa_qtm_db_version';
    const SETTINGS_OPTION   = 'sa_qtm_settings';
    const SEED_OPTION       = 'sa_qtm_seeded_version';

    public static function table_templates() {
        global $wpdb;
        return $wpdb->prefix . 'sa_question_templates';
    }

    public static function table_versions() {
        global $wpdb;
        return $wpdb->prefix . 'sa_question_template_versions';
    }

    public static function table_suggestions() {
        global $wpdb;
        return $wpdb->prefix . 'sa_question_suggestions';
    }

    public static function table_suggestion_sessions() {
        global $wpdb;
        return $wpdb->prefix . 'sa_question_suggestion_sessions';
    }

    public static function table_bindings() {
        global $wpdb;
        return $wpdb->prefix . 'sa_question_template_bindings';
    }

    public static function all_tables() {
        return [
            self::table_templates(),
            self::table_versions(),
            self::table_suggestions(),
            self::table_suggestion_sessions(),
            self::table_bindings(),
        ];
    }

    public static function default_settings() {
        return [
            'enabled'                           => true,
            'dynamic_questions_enabled'         => true,
            'ai_timeout_seconds'                => 3,
            'max_dynamic_questions_per_session' => 2,
            'dynamic_confidence_threshold'      => 0.65,
            'learning_enabled'                  => true,
            'learning_min_unique_conversations' => 5,
            'session_retention_days'            => 30,
            'default_max_questions'             => 3,
            'budget_question'                   => [
                'ask'          => 'هل تفضل أن أقترح ضمن ميزانية محددة، أم أختار لك الأفضل بغض النظر عن السعر؟',
                'default_sort' => 'popularity',
                'parse_rules'  => [
                    'has_number'    => 'استخدم الرقم كحد أقصى للسعر',
                    'no_preference' => 'الأفضل حسب الشعبية/المبيعات، وليس الأعلى سعراً',
                    'cheapest'      => 'الأرخص (ترتيب تصاعدي)',
                    'unsure'        => 'الأكثر شعبية (وليس الأعلى سعراً)',
                ],
            ],
        ];
    }

    /**
     * Gate migrations by comparing sa_qtm_db_version in wp_options so normal
     * page loads do zero DDL work.
     */
    public static function maybe_upgrade() {
        $installed = (string) get_option( self::DB_VERSION_OPTION, '' );
        if ( version_compare( $installed, self::DB_VERSION, '>=' ) ) {
            return false;
        }
        return self::install();
    }

    /**
     * Install or upgrade QTM tables idempotently using dbDelta(), never dropping
     * or truncating existing user or template data.
     *
     * @return bool True if all tables verified present.
     */
    public static function install() {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return false;
        }

        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( ! function_exists( 'dbDelta' ) ) {
            return false;
        }

        $charset_collate     = $wpdb->get_charset_collate();
        $templates_table     = self::table_templates();
        $versions_table      = self::table_versions();
        $suggestions_table   = self::table_suggestions();
        $sugg_sessions_table = self::table_suggestion_sessions();
        $bindings_table      = self::table_bindings();

        $statements = [];

        $statements[] = "CREATE TABLE {$templates_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            template_key varchar(191) NOT NULL,
            name varchar(255) NOT NULL,
            description text DEFAULT NULL,
            schema_version varchar(20) NOT NULL DEFAULT '2.1.0',
            current_version bigint(20) unsigned NOT NULL DEFAULT 1,
            priority int(11) NOT NULL DEFAULT 100,
            template_data longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY template_key (template_key),
            KEY status (status),
            KEY priority_status (priority,status)
        ) {$charset_collate};";

        $statements[] = "CREATE TABLE {$versions_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            template_id bigint(20) unsigned NOT NULL,
            version_number bigint(20) unsigned NOT NULL,
            template_data longtext NOT NULL,
            change_summary text DEFAULT NULL,
            change_source varchar(30) NOT NULL DEFAULT 'manual',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY template_version (template_id,version_number),
            KEY template_id (template_id)
        ) {$charset_collate};";

        $statements[] = "CREATE TABLE {$suggestions_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            suggestion_key varchar(191) NOT NULL,
            template_id bigint(20) unsigned NOT NULL DEFAULT 0,
            intent_key varchar(191) NOT NULL,
            question_data longtext NOT NULL,
            occurrence_count int(10) unsigned NOT NULL DEFAULT 1,
            unique_conversations int(10) unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'pending',
            first_seen_at datetime NOT NULL,
            last_seen_at datetime NOT NULL,
            reviewed_by bigint(20) unsigned DEFAULT NULL,
            reviewed_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY suggestion_key (suggestion_key),
            KEY template_id (template_id),
            KEY status (status),
            KEY status_unique_count (status,unique_conversations)
        ) {$charset_collate};";

        // Privacy-preserving session hash table: guarantees unique_conversations increments
        // at most once per suggestion_key per opaque session under concurrent requests.
        $statements[] = "CREATE TABLE {$sugg_sessions_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            suggestion_id bigint(20) unsigned NOT NULL,
            session_hash char(64) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY suggestion_session (suggestion_id,session_hash),
            KEY created_at (created_at)
        ) {$charset_collate};";

        $statements[] = "CREATE TABLE {$bindings_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            template_id bigint(20) unsigned NOT NULL,
            binding_type varchar(30) NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            object_slug varchar(191) NOT NULL DEFAULT '',
            question_key varchar(191) NOT NULL DEFAULT '',
            mapping_data longtext DEFAULT NULL,
            sync_status varchar(20) NOT NULL DEFAULT 'valid',
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY template_id (template_id),
            KEY template_sync (template_id,sync_status),
            KEY binding_object (binding_type,object_id)
        ) {$charset_collate};";

        foreach ( $statements as $sql ) {
            dbDelta( $sql );
        }

        $missing = [];
        foreach ( self::all_tables() as $table_name ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
            if ( $exists !== $table_name ) {
                $missing[] = $table_name;
            }
        }

        if ( ! empty( $missing ) ) {
            error_log( '[Smart Advisor QTM] dbDelta failed for tables: ' . implode( ', ', $missing ) );
            return false;
        }

        self::ensure_default_settings_option();
        self::seed_default_templates_from_json();

        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
        return true;
    }

    /**
     * Ensure sa_qtm_settings exists without overwriting admin customizations.
     */
    public static function ensure_default_settings_option() {
        $defaults = self::default_settings();
        $existing = get_option( self::SETTINGS_OPTION, null );
        if ( ! is_array( $existing ) ) {
            $json_cfg = self::read_seed_json();
            if ( is_array( $json_cfg ) ) {
                if ( isset( $json_cfg['default_max_questions'] ) ) {
                    $defaults['default_max_questions'] = max( 1, min( 10, (int) $json_cfg['default_max_questions'] ) );
                }
                if ( ! empty( $json_cfg['budget_question'] ) && is_array( $json_cfg['budget_question'] ) ) {
                    $defaults['budget_question'] = $json_cfg['budget_question'];
                }
            }
            update_option( self::SETTINGS_OPTION, $defaults, false );
        }
    }

    /**
     * Read bundled config/question-templates.json strictly as initial seed / backup reference.
     */
    public static function read_seed_json() {
        if ( ! defined( 'MBA_SANDBOX_PATH' ) ) {
            return null;
        }
        $file = MBA_SANDBOX_PATH . 'config/question-templates.json';
        if ( ! is_readable( $file ) ) {
            return null;
        }
        $raw = file_get_contents( $file );
        if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
            return null;
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    /**
     * Idempotently seed templates from config/question-templates.json into the DB.
     * Existing DB templates are NEVER overwritten or duplicated on re-activation.
     */
    public static function seed_default_templates_from_json( $force_missing_only = false ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return 0;
        }

        $seed = self::read_seed_json();
        if ( ! is_array( $seed ) || empty( $seed['types'] ) || ! is_array( $seed['types'] ) ) {
            return 0;
        }

        $schema_version = sanitize_text_field( (string) ( $seed['version'] ?? '2.1.0' ) );
        $templates_table = self::table_templates();
        $versions_table  = self::table_versions();
        $now = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );

        $inserted = 0;
        $priority = 10;

        foreach ( $seed['types'] as $raw_key => $def ) {
            if ( ! is_array( $def ) ) {
                continue;
            }
            $template_key = self::sanitize_template_key( (string) $raw_key );
            if ( '' === $template_key ) {
                continue;
            }

            $existing_id = $wpdb->get_var(
                $wpdb->prepare( "SELECT id FROM {$templates_table} WHERE template_key = %s LIMIT 1", $template_key )
            );
            if ( $existing_id ) {
                $priority += 10;
                continue;
            }

            $normalized_def = self::normalize_seed_template_def( $template_key, $def, $seed );
            $json_payload   = function_exists( 'wp_json_encode' )
                ? wp_json_encode( $normalized_def, JSON_UNESCAPED_UNICODE )
                : json_encode( $normalized_def, JSON_UNESCAPED_UNICODE );
            if ( ! is_string( $json_payload ) || '' === $json_payload ) {
                continue;
            }

            $display_name = sanitize_text_field( (string) ( $def['name'] ?? str_replace( '_', ' ', $template_key ) ) );
            $description  = sanitize_text_field( (string) ( $def['description'] ?? ( 'قالب أسئلة وبحث لقسم ' . $display_name ) ) );

            $ok = $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$templates_table}
                    (template_key, name, description, schema_version, current_version, priority, template_data, status, created_at, updated_at)
                    VALUES (%s, %s, %s, %s, %d, %d, %s, %s, %s, %s)",
                    $template_key,
                    $display_name,
                    $description,
                    $schema_version,
                    1,
                    $priority,
                    $json_payload,
                    'active',
                    $now,
                    $now
                )
            );

            $template_id = (int) $wpdb->insert_id;
            if ( $ok && $template_id > 0 ) {
                $wpdb->query(
                    $wpdb->prepare(
                        "INSERT IGNORE INTO {$versions_table}
                        (template_id, version_number, template_data, change_summary, change_source, created_by, created_at)
                        VALUES (%d, %d, %s, %s, %s, %d, %s)",
                        $template_id,
                        1,
                        $json_payload,
                        'تهيئة أولية من config/question-templates.json',
                        'import',
                        0,
                        $now
                    )
                );
                $inserted++;
            }

            $priority += 10;
        }

        if ( $inserted > 0 ) {
            update_option( self::SEED_OPTION, $schema_version, false );
            if ( class_exists( 'SA_QTM_Repository' ) ) {
                SA_QTM_Repository::invalidate_cache();
            }
        }

        return $inserted;
    }

    /**
     * Purge expired opaque session hashes used for unique_conversations counting.
     */
    public static function purge_expired_suggestion_sessions( $retention_days = null ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return 0;
        }
        $settings = get_option( self::SETTINGS_OPTION, [] );
        $days = null !== $retention_days
            ? absint( $retention_days )
            : absint( $settings['session_retention_days'] ?? 30 );
        $days = max( 1, min( 365, $days ) );

        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
        $table  = self::table_suggestion_sessions();

        $deleted = $wpdb->query(
            $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 5000", $cutoff )
        );
        return is_numeric( $deleted ) ? (int) $deleted : 0;
    }

    public static function sanitize_template_key( $key ) {
        $key = trim( wp_strip_all_tags( (string) $key ) );
        $key = preg_replace( '/\s+/u', '_', $key );
        // Preserve Arabic letters, ASCII alphanumerics, underscores, and hyphens.
        $key = preg_replace( '/[^\p{Arabic}A-Za-z0-9_\-]/u', '', (string) $key );
        return function_exists( 'mb_substr' ) ? mb_substr( (string) $key, 0, 180, 'UTF-8' ) : substr( (string) $key, 0, 180 );
    }

    private static function normalize_seed_template_def( $template_key, array $def, array $root ) {
        $questions = [];
        $order = 10;
        foreach ( (array) ( $def['critical_questions'] ?? [] ) as $q ) {
            if ( ! is_array( $q ) || empty( $q['key'] ) ) {
                continue;
            }
            $item = $q;
            if ( ! isset( $item['type'] ) ) {
                $item['type'] = ! empty( $item['options'] ) ? 'single_select' : 'text';
            }
            if ( ! isset( $item['order'] ) ) {
                $item['order'] = $order;
            }
            if ( ! isset( $item['enabled'] ) ) {
                $item['enabled'] = true;
            }
            $questions[] = $item;
            $order += 10;
        }

        return [
            'template_key'       => $template_key,
            'keywords'           => array_values( array_filter( array_map( 'strval', (array) ( $def['keywords'] ?? [] ) ) ) ),
            'multi_category'     => ! empty( $def['multi_category'] ),
            'fallback_tags'      => array_values( array_filter( array_map( 'strval', (array) ( $def['fallback_tags'] ?? [] ) ) ) ),
            'category_ids'       => array_values( array_filter( array_map( 'absint', (array) ( $def['category_ids'] ?? [] ) ) ) ),
            'critical_questions' => $questions,
            'max_questions'      => max( 1, min( 10, (int) ( $def['max_questions'] ?? ( $root['default_max_questions'] ?? 3 ) ) ) ),
            'stop_when'          => array_values( array_filter( array_map( 'strval', (array) ( $def['stop_when'] ?? [] ) ) ) ),
        ];
    }
}
