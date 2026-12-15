<?php
/**
 * Smart Advisor - Question Template Manager Repository & Concurrency Layer
 *
 * Implements:
 * - Transient / in-process caching with immediate invalidation on write.
 * - Server-side Optimistic Locking (`UPDATE ... WHERE id = %d AND current_version = %d`)
 *   inside DB transactions when supported, returning structured conflict + Diff.
 * - Append-only immutable version history (`sa_question_template_versions`) and
 *   non-destructive version restoration (creates a new active version).
 * - Protection of AI generation jobs from overwriting newer manual edits.
 * - Privacy-preserving atomic learning occurrence & unique-session counting.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Repository {

    const RUNTIME_CACHE_TRANSIENT = 'sa_qtm_runtime_templates_v1';
    const CACHE_TTL_SECONDS       = 3600;
    const SCHEMA_VERSION          = '2.1.0';

    private static $runtime_mem_cache = null;

    public static function invalidate_cache() {
        self::$runtime_mem_cache = null;
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::RUNTIME_CACHE_TRANSIENT );
        }
        if ( class_exists( 'Service_Conversation_Analyzer' ) && method_exists( 'Service_Conversation_Analyzer', 'reset_templates_cache' ) ) {
            Service_Conversation_Analyzer::reset_templates_cache();
        }
    }

    public static function get_settings() {
        $defaults = class_exists( 'SA_QTM_Database' ) ? SA_QTM_Database::default_settings() : [];
        $saved    = function_exists( 'get_option' ) ? get_option( SA_QTM_Database::SETTINGS_OPTION, [] ) : [];
        if ( ! is_array( $saved ) ) {
            $saved = [];
        }
        return array_merge( $defaults, $saved );
    }

    public static function update_settings( array $input ) {
        $current = self::get_settings();
        $next    = $current;

        if ( array_key_exists( 'enabled', $input ) ) {
            $next['enabled'] = (bool) $input['enabled'];
        }
        if ( array_key_exists( 'dynamic_questions_enabled', $input ) ) {
            $next['dynamic_questions_enabled'] = (bool) $input['dynamic_questions_enabled'];
        }
        if ( array_key_exists( 'ai_timeout_seconds', $input ) ) {
            // SPEC 7.3 / B.4 hard ceiling: max 3 seconds for dynamic question attempt.
            $next['ai_timeout_seconds'] = max( 1, min( 3, (int) $input['ai_timeout_seconds'] ) );
        }
        if ( array_key_exists( 'max_dynamic_questions_per_session', $input ) ) {
            $next['max_dynamic_questions_per_session'] = max( 0, min( 5, (int) $input['max_dynamic_questions_per_session'] ) );
        }
        if ( array_key_exists( 'dynamic_confidence_threshold', $input ) ) {
            $next['dynamic_confidence_threshold'] = max( 0.1, min( 0.99, (float) $input['dynamic_confidence_threshold'] ) );
        }
        if ( array_key_exists( 'learning_enabled', $input ) ) {
            $next['learning_enabled'] = (bool) $input['learning_enabled'];
        }
        if ( array_key_exists( 'learning_min_unique_conversations', $input ) ) {
            $next['learning_min_unique_conversations'] = max( 1, min( 1000, (int) $input['learning_min_unique_conversations'] ) );
        }
        if ( array_key_exists( 'session_retention_days', $input ) ) {
            $next['session_retention_days'] = max( 1, min( 365, (int) $input['session_retention_days'] ) );
        }
        if ( array_key_exists( 'default_max_questions', $input ) ) {
            $next['default_max_questions'] = max( 1, min( 10, (int) $input['default_max_questions'] ) );
        }
        if ( isset( $input['budget_question'] ) && is_array( $input['budget_question'] ) ) {
            $bq = $current['budget_question'];
            if ( isset( $input['budget_question']['ask'] ) ) {
                $bq['ask'] = sanitize_text_field( (string) $input['budget_question']['ask'] );
            }
            if ( isset( $input['budget_question']['default_sort'] ) ) {
                $sort = sanitize_key( (string) $input['budget_question']['default_sort'] );
                if ( in_array( $sort, [ 'popularity', 'price_asc', 'rating_desc', 'newest' ], true ) ) {
                    $bq['default_sort'] = $sort;
                }
            }
            $next['budget_question'] = $bq;
        }

        if ( class_exists( 'SA_Settings' ) && method_exists( 'SA_Settings', 'ensure_db_storable' ) ) {
            $checked = SA_Settings::ensure_db_storable( $next );
            if ( is_wp_error( $checked ) ) {
                return $checked;
            }
        }

        update_option( SA_QTM_Database::SETTINGS_OPTION, $next, false );
        self::invalidate_cache();
        return $next;
    }

    /**
     * Returns unified runtime templates structure compatible with Service_Conversation_Analyzer
     * and Service_Smart_Search, served from DB (via Transient cache) with safe JSON fallback.
     */
    public static function get_runtime_templates() {
        $settings = self::get_settings();
        if ( empty( $settings['enabled'] ) ) {
            return null;
        }

        if ( is_array( self::$runtime_mem_cache ) && ! empty( self::$runtime_mem_cache['types'] ) ) {
            return self::$runtime_mem_cache;
        }

        if ( function_exists( 'get_transient' ) ) {
            $cached = get_transient( self::RUNTIME_CACHE_TRANSIENT );
            if ( is_array( $cached ) && isset( $cached['types'] ) ) {
                self::$runtime_mem_cache = $cached;
                return $cached;
            }
        }

        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return null;
        }

        $table = SA_QTM_Database::table_templates();
        $rows  = $wpdb->get_results(
            "SELECT id, template_key, name, schema_version, current_version, priority, template_data, status
             FROM {$table}
             WHERE status = 'active'
             ORDER BY priority ASC, id ASC",
            ARRAY_A
        );

        if ( ! is_array( $rows ) || empty( $rows ) ) {
            return null;
        }

        $types = [];
        foreach ( $rows as $row ) {
            $key     = (string) ( $row['template_key'] ?? '' );
            $decoded = json_decode( (string) ( $row['template_data'] ?? '' ), true );
            if ( '' === $key || ! is_array( $decoded ) ) {
                continue;
            }
            $decoded['_db_id']           = (int) ( $row['id'] ?? 0 );
            $decoded['_current_version'] = (int) ( $row['current_version'] ?? 1 );
            $decoded['_priority']        = (int) ( $row['priority'] ?? 100 );
            $decoded['_name']            = (string) ( $row['name'] ?? $key );
            $types[ $key ] = $decoded;
        }

        if ( empty( $types ) ) {
            return null;
        }

        $bundle = [
            'version'               => self::SCHEMA_VERSION,
            'source'                => 'database',
            'default_max_questions' => (int) ( $settings['default_max_questions'] ?? 3 ),
            'budget_question'       => $settings['budget_question'] ?? [
                'ask'          => 'هل تفضل أن أقترح ضمن ميزانية محددة، أم أختار لك الأفضل بغض النظر عن السعر؟',
                'default_sort' => 'popularity',
            ],
            'types'                 => $types,
        ];

        self::$runtime_mem_cache = $bundle;
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::RUNTIME_CACHE_TRANSIENT, $bundle, self::CACHE_TTL_SECONDS );
        }

        return $bundle;
    }

    public static function list_templates( array $args = [] ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return [];
        }
        $table  = SA_QTM_Database::table_templates();
        $status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';

        if ( '' !== $status && in_array( $status, [ 'active', 'disabled', 'draft' ], true ) ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status = %s ORDER BY priority ASC, id ASC",
                    $status
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY priority ASC, id ASC", ARRAY_A );
        }

        if ( ! is_array( $rows ) ) {
            return [];
        }

        foreach ( $rows as &$row ) {
            $row['id']              = (int) ( $row['id'] ?? 0 );
            $row['current_version'] = (int) ( $row['current_version'] ?? 1 );
            $row['priority']        = (int) ( $row['priority'] ?? 100 );
            $decoded                = json_decode( (string) ( $row['template_data'] ?? '{}' ), true );
            $row['decoded_data']    = is_array( $decoded ) ? $decoded : [];
        }
        unset( $row );

        return $rows;
    }

    public static function get_template( $id ) {
        global $wpdb;
        $id = absint( $id );
        if ( ! isset( $wpdb ) || $id <= 0 ) {
            return null;
        }
        $table = SA_QTM_Database::table_templates();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), ARRAY_A );
        if ( ! is_array( $row ) ) {
            return null;
        }
        $row['id']              = (int) $row['id'];
        $row['current_version'] = (int) $row['current_version'];
        $row['priority']        = (int) $row['priority'];
        $decoded                = json_decode( (string) ( $row['template_data'] ?? '{}' ), true );
        $row['decoded_data']    = is_array( $decoded ) ? $decoded : [];
        return $row;
    }

    public static function get_template_by_key( $template_key ) {
        global $wpdb;
        $key = SA_QTM_Database::sanitize_template_key( $template_key );
        if ( ! isset( $wpdb ) || '' === $key ) {
            return null;
        }
        $table = SA_QTM_Database::table_templates();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE template_key = %s LIMIT 1", $key ), ARRAY_A );
        if ( ! is_array( $row ) ) {
            return null;
        }
        $row['id']              = (int) $row['id'];
        $row['current_version'] = (int) $row['current_version'];
        $row['priority']        = (int) $row['priority'];
        $decoded                = json_decode( (string) ( $row['template_data'] ?? '{}' ), true );
        $row['decoded_data']    = is_array( $decoded ) ? $decoded : [];
        return $row;
    }

    /**
     * Validate and sanitize template payload before any DB write.
     */
    public static function validate_template_payload( array $data, $strict_stop_when = false ) {
        $errors   = [];
        $warnings = [];

        $allowed_types = [ 'text', 'single_select', 'multi_select', 'number', 'numeric', 'price_range', 'yes_no', 'diplomatic_budget' ];

        $keywords = [];
        foreach ( (array) ( $data['keywords'] ?? [] ) as $kw ) {
            $clean_kw = trim( sanitize_text_field( (string) $kw ) );
            if ( '' !== $clean_kw ) {
                $keywords[] = $clean_kw;
            }
        }
        $keywords = array_values( array_unique( $keywords ) );

        $fallback_tags = [];
        foreach ( (array) ( $data['fallback_tags'] ?? [] ) as $tag ) {
            $clean_tag = trim( sanitize_text_field( (string) $tag ) );
            if ( '' !== $clean_tag ) {
                $fallback_tags[] = $clean_tag;
            }
        }
        $fallback_tags = array_values( array_unique( $fallback_tags ) );

        $category_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $data['category_ids'] ?? [] ) ) ) ) );

        $raw_questions = (array) ( $data['critical_questions'] ?? [] );
        $questions     = [];
        $seen_keys     = [];
        $conditional_keys = [];

        foreach ( $raw_questions as $idx => $q ) {
            if ( ! is_array( $q ) ) {
                $errors[] = "صيغة السؤال رقم {$idx} غير صالحة.";
                continue;
            }
            $q_key = sanitize_key( str_replace( '-', '_', (string) ( $q['key'] ?? '' ) ) );
            if ( '' === $q_key ) {
                $errors[] = "السؤال رقم {$idx} يفتقد المفتاح (key).";
                continue;
            }
            if ( isset( $seen_keys[ $q_key ] ) ) {
                $errors[] = "مفتاح السؤال مكرر داخل القالب: {$q_key}";
                continue;
            }
            $seen_keys[ $q_key ] = true;

            $q_type = sanitize_key( (string) ( $q['type'] ?? ( ! empty( $q['options'] ) ? 'single_select' : 'text' ) ) );
            if ( ! in_array( $q_type, $allowed_types, true ) ) {
                $errors[] = "نوع السؤال غير مدعوم ({$q_type}) للمفتاح {$q_key}.";
                continue;
            }

            $ask = trim( sanitize_text_field( (string) ( $q['ask'] ?? '' ) ) );
            if ( 'diplomatic_budget' !== $q_type && '' === $ask ) {
                $errors[] = "نص السؤال فارغ للمفتاح {$q_key}.";
                continue;
            }

            $options = [];
            foreach ( (array) ( $q['options'] ?? [] ) as $opt ) {
                if ( is_array( $opt ) ) {
                    $val   = trim( sanitize_text_field( (string) ( $opt['value'] ?? $opt['label'] ?? '' ) ) );
                    $label = trim( sanitize_text_field( (string) ( $opt['label'] ?? $val ) ) );
                    if ( '' !== $val ) {
                        $options[] = [ 'value' => $val, 'label' => $label ];
                    }
                } else {
                    $clean_opt = trim( sanitize_text_field( (string) $opt ) );
                    if ( '' !== $clean_opt ) {
                        $options[] = $clean_opt;
                    }
                }
            }

            if ( in_array( $q_type, [ 'single_select', 'multi_select' ], true ) && empty( $options ) ) {
                $warnings[] = "السؤال ({$q_key}) من نوع اختيار لكنه لا يحتوي على خيارات.";
            }

            $depends_on = null;
            if ( ! empty( $q['depends_on'] ) && is_array( $q['depends_on'] ) ) {
                $dep_key = sanitize_key( str_replace( '-', '_', (string) ( $q['depends_on']['key'] ?? '' ) ) );
                if ( '' !== $dep_key ) {
                    if ( $dep_key === $q_key ) {
                        $errors[] = "السؤال ({$q_key}) لا يمكن أن يعتمد شرطياً على نفسه.";
                    }
                    $dep_vals = [];
                    foreach ( (array) ( $q['depends_on']['values'] ?? ( isset( $q['depends_on']['value'] ) ? [ $q['depends_on']['value'] ] : [] ) ) as $dv ) {
                        $clean_dv = trim( sanitize_text_field( (string) $dv ) );
                        if ( '' !== $clean_dv ) {
                            $dep_vals[] = $clean_dv;
                        }
                    }
                    $depends_on = [
                        'key'      => $dep_key,
                        'operator' => sanitize_key( (string) ( $q['depends_on']['operator'] ?? 'in' ) ),
                        'values'   => array_values( array_unique( $dep_vals ) ),
                    ];
                    $conditional_keys[ $q_key ] = $dep_key;
                }
            }

            $aliases = [];
            foreach ( (array) ( $q['attribute_aliases'] ?? [] ) as $alias ) {
                $clean_a = trim( sanitize_text_field( (string) $alias ) );
                if ( '' !== $clean_a ) {
                    $aliases[] = $clean_a;
                }
            }

            $sanitized_q = [
                'key'                    => $q_key,
                'ask'                    => $ask,
                'type'                   => $q_type,
                'options'                => $options,
                'required'               => isset( $q['required'] ) ? (bool) $q['required'] : true,
                'order'                  => isset( $q['order'] ) ? (int) $q['order'] : ( ( count( $questions ) + 1 ) * 10 ),
                'enabled'                => isset( $q['enabled'] ) ? (bool) $q['enabled'] : true,
                'affects_search'         => array_key_exists( 'affects_search', $q ) ? (bool) $q['affects_search'] : true,
                'affects_recommendation' => array_key_exists( 'affects_recommendation', $q ) ? (bool) $q['affects_recommendation'] : true,
                'filter_by'              => sanitize_key( (string) ( $q['filter_by'] ?? '' ) ),
                'attribute_aliases'      => array_values( array_unique( $aliases ) ),
            ];

            if ( null !== $depends_on ) {
                $sanitized_q['depends_on'] = $depends_on;
            }
            if ( isset( $q['min'] ) && is_numeric( $q['min'] ) ) {
                $sanitized_q['min'] = 0 + $q['min'];
            }
            if ( isset( $q['max'] ) && is_numeric( $q['max'] ) ) {
                $sanitized_q['max'] = 0 + $q['max'];
            }
            if ( isset( $q['validation'] ) && is_array( $q['validation'] ) ) {
                $sanitized_q['validation'] = [
                    'min_length' => isset( $q['validation']['min_length'] ) ? absint( $q['validation']['min_length'] ) : null,
                    'max_length' => isset( $q['validation']['max_length'] ) ? absint( $q['validation']['max_length'] ) : null,
                    'pattern'    => isset( $q['validation']['pattern'] ) ? sanitize_text_field( (string) $q['validation']['pattern'] ) : '',
                ];
            }

            $questions[] = $sanitized_q;
        }

        // Detect dead/unreachable conditional dependencies (referencing missing key or cycle).
        foreach ( $conditional_keys as $q_key => $parent_key ) {
            if ( ! isset( $seen_keys[ $parent_key ] ) ) {
                $errors[] = "السؤال الشرطي ({$q_key}) يعتمد على مفتاح غير موجود ({$parent_key}).";
            } elseif ( isset( $conditional_keys[ $parent_key ] ) && $conditional_keys[ $parent_key ] === $q_key ) {
                $errors[] = "توجد حلقة اعتماد شرطي دائرية بين ({$q_key}) و({$parent_key}).";
            }
        }

        usort( $questions, function( $a, $b ) {
            return (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 );
        } );

        $stop_when = [];
        foreach ( (array) ( $data['stop_when'] ?? [] ) as $sw ) {
            $clean_sw = sanitize_key( str_replace( '-', '_', (string) $sw ) );
            if ( '' === $clean_sw ) {
                continue;
            }
            if ( ! isset( $seen_keys[ $clean_sw ] ) ) {
                $warnings[] = "حقل stop_when ({$clean_sw}) لا يطابق أي سؤال معرف في critical_questions.";
            }
            // SPEC Section 4 critical rule: stop_when must not block conversation on an inactive conditional branch.
            if ( isset( $conditional_keys[ $clean_sw ] ) ) {
                $msg = "حقل stop_when ({$clean_sw}) يتبع فرعاً شرطياً (depends_on: {$conditional_keys[$clean_sw]}) ولا يجوز اعتباره عائقاً إلزامياً غير مشروط.";
                if ( $strict_stop_when ) {
                    $errors[] = $msg;
                } else {
                    $warnings[] = $msg;
                }
            }
            $stop_when[] = $clean_sw;
        }
        $stop_when = array_values( array_unique( $stop_when ) );

        $sanitized = [
            'template_key'       => SA_QTM_Database::sanitize_template_key( (string) ( $data['template_key'] ?? '' ) ),
            'keywords'           => $keywords,
            'multi_category'     => ! empty( $data['multi_category'] ),
            'fallback_tags'      => $fallback_tags,
            'category_ids'       => $category_ids,
            'critical_questions' => $questions,
            'max_questions'      => max( 1, min( 10, (int) ( $data['max_questions'] ?? 3 ) ) ),
            'stop_when'          => $stop_when,
        ];

        return [
            'valid'     => empty( $errors ),
            'errors'    => $errors,
            'warnings'  => $warnings,
            'sanitized' => $sanitized,
        ];
    }

    public static function create_template( array $input, $user_id = 0, $change_source = 'manual', $summary = 'إنشاء قالب جديد' ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return new WP_Error( 'sa_qtm_no_db', 'قاعدة البيانات غير متاحة.', [ 'status' => 500 ] );
        }

        $template_key = SA_QTM_Database::sanitize_template_key( (string) ( $input['template_key'] ?? $input['name'] ?? '' ) );
        if ( '' === $template_key ) {
            return new WP_Error( 'sa_qtm_invalid_key', 'معرف القالب (template_key) مطلوب.', [ 'status' => 400 ] );
        }
        if ( self::get_template_by_key( $template_key ) ) {
            return new WP_Error( 'sa_qtm_duplicate_key', 'معرف القالب مستخدم مسبقاً.', [ 'status' => 409 ] );
        }

        $name        = trim( sanitize_text_field( (string) ( $input['name'] ?? str_replace( '_', ' ', $template_key ) ) ) );
        $description = trim( sanitize_text_field( (string) ( $input['description'] ?? '' ) ) );
        $status      = in_array( (string) ( $input['status'] ?? 'active' ), [ 'active', 'disabled', 'draft' ], true )
            ? (string) $input['status']
            : 'active';
        $priority    = isset( $input['priority'] ) ? (int) $input['priority'] : 100;
        $raw_data    = isset( $input['template_data'] ) && is_array( $input['template_data'] ) ? $input['template_data'] : $input;
        $raw_data['template_key'] = $template_key;

        $validation = self::validate_template_payload( $raw_data, ! empty( $input['strict_validation'] ) );
        if ( ! $validation['valid'] ) {
            return new WP_Error( 'sa_qtm_validation_failed', implode( ' | ', $validation['errors'] ), [ 'status' => 422, 'errors' => $validation['errors'] ] );
        }

        $json_payload = wp_json_encode( $validation['sanitized'], JSON_UNESCAPED_UNICODE );
        $now          = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
        $source       = in_array( (string) $change_source, [ 'manual', 'ai', 'import', 'restore' ], true ) ? (string) $change_source : 'manual';

        $templates_table = SA_QTM_Database::table_templates();
        $versions_table  = SA_QTM_Database::table_versions();

        $tx = self::begin_transaction();
        $ok = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$templates_table}
                (template_key, name, description, schema_version, current_version, priority, template_data, status, created_at, updated_at)
                VALUES (%s, %s, %s, %s, %d, %d, %s, %s, %s, %s)",
                $template_key,
                $name ?: $template_key,
                $description,
                self::SCHEMA_VERSION,
                1,
                $priority,
                $json_payload,
                $status,
                $now,
                $now
            )
        );
        $template_id = (int) $wpdb->insert_id;

        if ( ! $ok || $template_id <= 0 ) {
            if ( $tx ) self::rollback();
            return new WP_Error( 'sa_qtm_insert_failed', 'تعذر حفظ القالب الجديد في قاعدة البيانات.', [ 'status' => 500 ] );
        }

        $v_ok = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$versions_table}
                (template_id, version_number, template_data, change_summary, change_source, created_by, created_at)
                VALUES (%d, %d, %s, %s, %s, %d, %s)",
                $template_id,
                1,
                $json_payload,
                sanitize_text_field( (string) $summary ),
                $source,
                absint( $user_id ),
                $now
            )
        );

        if ( ! $v_ok ) {
            if ( $tx ) self::rollback();
            return new WP_Error( 'sa_qtm_version_insert_failed', 'تعذر تسجيل الإصدار الأول للقالب.', [ 'status' => 500 ] );
        }

        if ( $tx ) self::commit();
        self::invalidate_cache();

        return self::get_template( $template_id );
    }

    /**
     * Server-side Optimistic Locking update inside transaction + immutable version snapshot.
     *
     * Rejects stale writes (`expected_version !== DB current_version`) with HTTP 409 and Diff,
     * ensuring neither concurrent admins nor stale AI generator jobs overwrite newer manual edits.
     */
    public static function update_template_with_lock( $id, array $input, $expected_version, $user_id = 0, $change_source = 'manual', $summary = 'تحديث القالب' ) {
        global $wpdb;
        $id               = absint( $id );
        $expected_version = absint( $expected_version );
        if ( ! isset( $wpdb ) || $id <= 0 || $expected_version <= 0 ) {
            return new WP_Error( 'sa_qtm_bad_request', 'معرف القالب ورقم الإصدار المتوقع مطلوبان.', [ 'status' => 400 ] );
        }

        $existing = self::get_template( $id );
        if ( ! $existing ) {
            return new WP_Error( 'sa_qtm_not_found', 'القالب غير موجود.', [ 'status' => 404 ] );
        }

        $name        = array_key_exists( 'name', $input ) ? trim( sanitize_text_field( (string) $input['name'] ) ) : $existing['name'];
        $description = array_key_exists( 'description', $input ) ? trim( sanitize_text_field( (string) $input['description'] ) ) : (string) ( $existing['description'] ?? '' );
        $status      = array_key_exists( 'status', $input ) && in_array( (string) $input['status'], [ 'active', 'disabled', 'draft' ], true )
            ? (string) $input['status']
            : (string) $existing['status'];
        $priority    = array_key_exists( 'priority', $input ) ? (int) $input['priority'] : (int) $existing['priority'];

        $raw_data = isset( $input['template_data'] ) && is_array( $input['template_data'] )
            ? $input['template_data']
            : ( ! empty( $input['critical_questions'] ) || ! empty( $input['keywords'] ) ? $input : $existing['decoded_data'] );
        $raw_data['template_key'] = $existing['template_key'];

        $validation = self::validate_template_payload( $raw_data, ! empty( $input['strict_validation'] ) );
        if ( ! $validation['valid'] ) {
            return new WP_Error( 'sa_qtm_validation_failed', implode( ' | ', $validation['errors'] ), [ 'status' => 422, 'errors' => $validation['errors'] ] );
        }

        $new_version  = $expected_version + 1;
        $json_payload = wp_json_encode( $validation['sanitized'], JSON_UNESCAPED_UNICODE );
        $now          = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
        $source       = in_array( (string) $change_source, [ 'manual', 'ai', 'import', 'restore' ], true ) ? (string) $change_source : 'manual';

        $templates_table = SA_QTM_Database::table_templates();
        $versions_table  = SA_QTM_Database::table_versions();

        $tx = self::begin_transaction();

        $affected = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$templates_table}
                 SET name = %s, description = %s, schema_version = %s, current_version = %d,
                     priority = %d, template_data = %s, status = %s, updated_at = %s
                 WHERE id = %d AND current_version = %d",
                $name ?: $existing['template_key'],
                $description,
                self::SCHEMA_VERSION,
                $new_version,
                $priority,
                $json_payload,
                $status,
                $now,
                $id,
                $expected_version
            )
        );

        if ( ! $affected || 0 === (int) $affected ) {
            if ( $tx ) self::rollback();
            $latest = self::get_template( $id );
            if ( ! $latest ) {
                return new WP_Error( 'sa_qtm_not_found', 'القالب لم يعد موجوداً.', [ 'status' => 404 ] );
            }
            return new WP_Error(
                'sa_qtm_version_conflict',
                'تعارض في الحفظ المتزامن: تم تعديل القالب على الخادم منذ آخر قراءة.',
                [
                    'status'           => 409,
                    'expected_version' => $expected_version,
                    'current_version'  => (int) $latest['current_version'],
                    'current_template' => $latest,
                    'diff'             => self::compute_diff( $latest['decoded_data'], $validation['sanitized'] ),
                ]
            );
        }

        $v_ok = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$versions_table}
                (template_id, version_number, template_data, change_summary, change_source, created_by, created_at)
                VALUES (%d, %d, %s, %s, %s, %d, %s)",
                $id,
                $new_version,
                $json_payload,
                sanitize_text_field( (string) $summary ),
                $source,
                absint( $user_id ),
                $now
            )
        );

        if ( ! $v_ok ) {
            if ( $tx ) self::rollback();
            return new WP_Error( 'sa_qtm_version_snapshot_failed', 'فشل حفظ سجل الإصدار؛ تم التراجع عن التعديل.', [ 'status' => 500 ] );
        }

        if ( $tx ) self::commit();
        self::invalidate_cache();

        return self::get_template( $id );
    }

    /**
     * Non-destructive restore: creates a NEW active version with the snapshot payload
     * instead of deleting or rewriting subsequent versions (SPEC 3.3 / B.2).
     */
    public static function restore_version( $template_id, $target_version, $expected_current_version, $user_id = 0 ) {
        global $wpdb;
        $template_id              = absint( $template_id );
        $target_version           = absint( $target_version );
        $expected_current_version = absint( $expected_current_version );

        if ( ! isset( $wpdb ) || $template_id <= 0 || $target_version <= 0 ) {
            return new WP_Error( 'sa_qtm_bad_request', 'معرف القالب ورقم الإصدار المطلوب استعادته مطلوبان.', [ 'status' => 400 ] );
        }

        $versions_table = SA_QTM_Database::table_versions();
        $snapshot       = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$versions_table} WHERE template_id = %d AND version_number = %d LIMIT 1",
                $template_id,
                $target_version
            ),
            ARRAY_A
        );

        if ( ! is_array( $snapshot ) ) {
            return new WP_Error( 'sa_qtm_version_not_found', 'الإصدار المطلوب استعادته غير موجود.', [ 'status' => 404 ] );
        }

        $decoded = json_decode( (string) ( $snapshot['template_data'] ?? '{}' ), true );
        if ( ! is_array( $decoded ) ) {
            return new WP_Error( 'sa_qtm_corrupt_snapshot', 'بيانات الإصدار المحفوظة غير صالحة.', [ 'status' => 500 ] );
        }

        if ( $expected_current_version <= 0 ) {
            $current = self::get_template( $template_id );
            $expected_current_version = $current ? (int) $current['current_version'] : 1;
        }

        return self::update_template_with_lock(
            $template_id,
            [ 'template_data' => $decoded ],
            $expected_current_version,
            $user_id,
            'restore',
            "استعادة من الإصدار رقم {$target_version}"
        );
    }

    public static function get_versions( $template_id ) {
        global $wpdb;
        $template_id = absint( $template_id );
        if ( ! isset( $wpdb ) || $template_id <= 0 ) {
            return [];
        }
        $table = SA_QTM_Database::table_versions();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE template_id = %d ORDER BY version_number DESC",
                $template_id
            ),
            ARRAY_A
        );
        if ( ! is_array( $rows ) ) {
            return [];
        }
        foreach ( $rows as &$r ) {
            $r['id']             = (int) ( $r['id'] ?? 0 );
            $r['template_id']    = (int) ( $r['template_id'] ?? 0 );
            $r['version_number'] = (int) ( $r['version_number'] ?? 1 );
            $r['created_by']     = (int) ( $r['created_by'] ?? 0 );
            $decoded             = json_decode( (string) ( $r['template_data'] ?? '{}' ), true );
            $r['decoded_data']   = is_array( $decoded ) ? $decoded : [];
        }
        unset( $r );
        return $rows;
    }

    public static function compute_diff( array $from_data, array $to_data ) {
        $from_kw = array_values( (array) ( $from_data['keywords'] ?? [] ) );
        $to_kw   = array_values( (array) ( $to_data['keywords'] ?? [] ) );

        $from_q = [];
        foreach ( (array) ( $from_data['critical_questions'] ?? [] ) as $q ) {
            if ( ! empty( $q['key'] ) ) $from_q[ $q['key'] ] = $q;
        }
        $to_q = [];
        foreach ( (array) ( $to_data['critical_questions'] ?? [] ) as $q ) {
            if ( ! empty( $q['key'] ) ) $to_q[ $q['key'] ] = $q;
        }

        $added_q    = array_values( array_diff( array_keys( $to_q ), array_keys( $from_q ) ) );
        $removed_q  = array_values( array_diff( array_keys( $from_q ), array_keys( $to_q ) ) );
        $modified_q = [];
        foreach ( array_intersect( array_keys( $from_q ), array_keys( $to_q ) ) as $k ) {
            if ( wp_json_encode( $from_q[ $k ] ) !== wp_json_encode( $to_q[ $k ] ) ) {
                $modified_q[] = $k;
            }
        }

        return [
            'keywords_added'     => array_values( array_diff( $to_kw, $from_kw ) ),
            'keywords_removed'   => array_values( array_diff( $from_kw, $to_kw ) ),
            'questions_added'    => $added_q,
            'questions_removed'  => $removed_q,
            'questions_modified' => $modified_q,
            'stop_when_changed'  => ( (array) ( $from_data['stop_when'] ?? [] ) ) !== ( (array) ( $to_data['stop_when'] ?? [] ) ),
            'categories_changed' => ( (array) ( $from_data['category_ids'] ?? [] ) ) !== ( (array) ( $to_data['category_ids'] ?? [] ) ),
        ];
    }

    public static function delete_template( $id ) {
        global $wpdb;
        $id = absint( $id );
        if ( ! isset( $wpdb ) || $id <= 0 ) {
            return false;
        }
        $tx = self::begin_transaction();
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . SA_QTM_Database::table_bindings() . ' WHERE template_id = %d', $id ) );
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . SA_QTM_Database::table_versions() . ' WHERE template_id = %d', $id ) );
        $deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . SA_QTM_Database::table_templates() . ' WHERE id = %d', $id ) );
        if ( $tx ) self::commit();
        self::invalidate_cache();
        return (bool) $deleted;
    }

    public static function reorder_priorities( array $ordered_ids ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return false;
        }
        $table    = SA_QTM_Database::table_templates();
        $priority = 10;
        $now      = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );

        foreach ( $ordered_ids as $id ) {
            $id = absint( $id );
            if ( $id <= 0 ) continue;
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table} SET priority = %d, updated_at = %s WHERE id = %d",
                    $priority,
                    $now,
                    $id
                )
            );
            $priority += 10;
        }
        self::invalidate_cache();
        return true;
    }

    /**
     * Bindings persistence for WooCommerce Term IDs & Attribute Slugs.
     */
    public static function replace_template_bindings( $template_id, array $bindings ) {
        global $wpdb;
        $template_id = absint( $template_id );
        if ( ! isset( $wpdb ) || $template_id <= 0 ) {
            return false;
        }

        $table = SA_QTM_Database::table_bindings();
        $now   = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );

        $tx = self::begin_transaction();
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE template_id = %d", $template_id ) );

        foreach ( $bindings as $b ) {
            if ( ! is_array( $b ) ) continue;
            $type   = in_array( (string) ( $b['binding_type'] ?? '' ), [ 'category', 'attribute', 'term' ], true )
                ? (string) $b['binding_type']
                : 'category';
            $obj_id = absint( $b['object_id'] ?? 0 );
            $slug   = sanitize_text_field( (string) ( $b['object_slug'] ?? '' ) );
            $q_key  = sanitize_key( (string) ( $b['question_key'] ?? '' ) );
            $sync   = in_array( (string) ( $b['sync_status'] ?? 'valid' ), [ 'valid', 'missing', 'changed' ], true )
                ? (string) $b['sync_status']
                : 'valid';
            $map    = wp_json_encode( is_array( $b['mapping_data'] ?? null ) ? $b['mapping_data'] : [], JSON_UNESCAPED_UNICODE );

            $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO {$table}
                    (template_id, binding_type, object_id, object_slug, question_key, mapping_data, sync_status, updated_at)
                    VALUES (%d, %s, %d, %s, %s, %s, %s, %s)",
                    $template_id,
                    $type,
                    $obj_id,
                    $slug,
                    $q_key,
                    $map,
                    $sync,
                    $now
                )
            );
        }

        if ( $tx ) self::commit();
        self::invalidate_cache();
        return true;
    }

    public static function get_template_bindings( $template_id = 0 ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return [];
        }
        $table       = SA_QTM_Database::table_bindings();
        $template_id = absint( $template_id );
        if ( $template_id > 0 ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE template_id = %d ORDER BY id ASC", $template_id ), ARRAY_A );
        } else {
            $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY template_id ASC, id ASC", ARRAY_A );
        }
        if ( ! is_array( $rows ) ) {
            return [];
        }
        foreach ( $rows as &$r ) {
            $r['id']           = (int) ( $r['id'] ?? 0 );
            $r['template_id']  = (int) ( $r['template_id'] ?? 0 );
            $r['object_id']    = (int) ( $r['object_id'] ?? 0 );
            $decoded           = json_decode( (string) ( $r['mapping_data'] ?? '{}' ), true );
            $r['mapping_data'] = is_array( $decoded ) ? $decoded : [];
        }
        unset( $r );
        return $rows;
    }

    /**
     * Privacy-preserving & atomic learning occurrence recorder (SPEC 9 / B.3).
     * Never stores raw customer messages, phone numbers, or public user IDs.
     */
    public static function record_suggestion_occurrence( $template_id, $intent_key, array $question_data, $opaque_session_id ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return null;
        }
        $intent_key = sanitize_key( str_replace( '-', '_', (string) $intent_key ) );
        if ( '' === $intent_key ) {
            return null;
        }

        $template_id    = absint( $template_id );
        $suggestion_key = SA_QTM_Database::sanitize_template_key( $template_id . ':' . $intent_key );
        $now            = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );

        // Sanitize abstract question proposal only (strip any message-specific PII).
        $clean_q = [
            'key'     => sanitize_key( str_replace( '-', '_', (string) ( $question_data['key'] ?? $intent_key ) ) ),
            'ask'     => trim( sanitize_text_field( (string) ( $question_data['ask'] ?? '' ) ) ),
            'type'    => sanitize_key( (string) ( $question_data['type'] ?? 'single_select' ) ),
            'options' => array_values( array_unique( array_filter( array_map( function( $o ) {
                return trim( sanitize_text_field( (string) $o ) );
            }, (array) ( $question_data['options'] ?? [] ) ) ) ) ),
        ];
        $q_json = wp_json_encode( $clean_q, JSON_UNESCAPED_UNICODE );

        $sugg_table = SA_QTM_Database::table_suggestions();
        $sess_table = SA_QTM_Database::table_suggestion_sessions();

        // Atomic upsert for occurrence_count under concurrent load.
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$sugg_table}
                (suggestion_key, template_id, intent_key, question_data, occurrence_count, unique_conversations, status, first_seen_at, last_seen_at, created_at)
                VALUES (%s, %d, %s, %s, 1, 0, 'pending', %s, %s, %s)
                ON DUPLICATE KEY UPDATE
                    occurrence_count = occurrence_count + 1,
                    last_seen_at = VALUES(last_seen_at)",
                $suggestion_key,
                $template_id,
                $intent_key,
                $q_json,
                $now,
                $now,
                $now
            )
        );

        $sugg_row = $wpdb->get_row(
            $wpdb->prepare( "SELECT id FROM {$sugg_table} WHERE suggestion_key = %s LIMIT 1", $suggestion_key ),
            ARRAY_A
        );
        $sugg_id = (int) ( $sugg_row['id'] ?? 0 );
        if ( $sugg_id <= 0 ) {
            return null;
        }

        // Irreversible HMAC hash for opaque session deduplication (no raw phone/customer id stored).
        $salt         = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_qtm_salt' );
        $session_hash = hash_hmac( 'sha256', (string) $opaque_session_id, $salt );

        $sess_inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$sess_table} (suggestion_id, session_hash, created_at) VALUES (%d, %s, %s)",
                $sugg_id,
                $session_hash,
                $now
            )
        );

        if ( $sess_inserted && (int) $sess_inserted > 0 ) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$sugg_table} SET unique_conversations = unique_conversations + 1 WHERE id = %d",
                    $sugg_id
                )
            );
        }

        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$sugg_table} WHERE id = %d LIMIT 1", $sugg_id ), ARRAY_A );
    }

    public static function list_suggestions( $status = '', $min_unique = 0 ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return [];
        }
        $table      = SA_QTM_Database::table_suggestions();
        $min_unique = max( 0, (int) $min_unique );

        if ( '' !== $status && in_array( $status, [ 'pending', 'approved', 'rejected', 'applied' ], true ) ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status = %s AND unique_conversations >= %d ORDER BY unique_conversations DESC, occurrence_count DESC, id DESC",
                    $status,
                    $min_unique
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE unique_conversations >= %d ORDER BY unique_conversations DESC, occurrence_count DESC, id DESC",
                    $min_unique
                ),
                ARRAY_A
            );
        }
        if ( ! is_array( $rows ) ) {
            return [];
        }
        foreach ( $rows as &$r ) {
            $r['id']                   = (int) ( $r['id'] ?? 0 );
            $r['template_id']          = (int) ( $r['template_id'] ?? 0 );
            $r['occurrence_count']     = (int) ( $r['occurrence_count'] ?? 0 );
            $r['unique_conversations'] = (int) ( $r['unique_conversations'] ?? 0 );
            $decoded                   = json_decode( (string) ( $r['question_data'] ?? '{}' ), true );
            $r['question_data']        = is_array( $decoded ) ? $decoded : [];
        }
        unset( $r );
        return $rows;
    }

    /**
     * Idempotent, permission-checked state transition for learning suggestions.
     */
    public static function review_suggestion( $suggestion_id, $target_status, $reviewer_user_id ) {
        global $wpdb;
        $suggestion_id    = absint( $suggestion_id );
        $reviewer_user_id = absint( $reviewer_user_id );
        if ( ! isset( $wpdb ) || $suggestion_id <= 0 ) {
            return new WP_Error( 'sa_qtm_bad_request', 'معرف الاقتراح غير صالح.', [ 'status' => 400 ] );
        }
        if ( ! in_array( $target_status, [ 'approved', 'rejected', 'applied' ], true ) ) {
            return new WP_Error( 'sa_qtm_invalid_status', 'حالة المراجعة غير صالحة.', [ 'status' => 400 ] );
        }

        $table = SA_QTM_Database::table_suggestions();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $suggestion_id ), ARRAY_A );
        if ( ! is_array( $row ) ) {
            return new WP_Error( 'sa_qtm_not_found', 'الاقتراح غير موجود.', [ 'status' => 404 ] );
        }

        $allowed_from = ( 'applied' === $target_status ) ? [ 'pending', 'approved' ] : [ 'pending' ];
        if ( ! in_array( (string) $row['status'], $allowed_from, true ) ) {
            return new WP_Error(
                'sa_qtm_already_reviewed',
                'تمت مراجعة هذا الاقتراح مسبقاً ولا يمكن تكرار العملية.',
                [ 'status' => 409, 'current_status' => $row['status'] ]
            );
        }

        $now          = function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
        $placeholders = implode( ',', array_fill( 0, count( $allowed_from ), '%s' ) );
        $params       = array_merge( [ $target_status, $reviewer_user_id, $now, $suggestion_id ], $allowed_from );

        $affected = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET status = %s, reviewed_by = %d, reviewed_at = %s WHERE id = %d AND status IN ({$placeholders})",
                $params
            )
        );

        if ( ! $affected || 0 === (int) $affected ) {
            return new WP_Error( 'sa_qtm_review_conflict', 'تم تعديل حالة الاقتراح من عملية متزامنة أخرى.', [ 'status' => 409 ] );
        }

        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $suggestion_id ), ARRAY_A );
    }

    private static function begin_transaction() {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
            return false;
        }
        $res = $wpdb->query( 'START TRANSACTION' );
        return false !== $res;
    }

    private static function commit() {
        global $wpdb;
        if ( isset( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( 'COMMIT' );
        }
    }

    private static function rollback() {
        global $wpdb;
        if ( isset( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $wpdb->query( 'ROLLBACK' );
        }
    }
}
