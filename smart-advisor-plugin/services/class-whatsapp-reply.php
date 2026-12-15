<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Reply {

    const OPTION_KEY_HASH = 'sa_whatsapp_api_key_hash';
    const MAX_PER_MINUTE  = 60;

    private static $cached_config = null;

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        register_rest_route( 'smart-advisor/v1', '/whatsapp/reply', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle' ],
            'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
    }

    public static function reset_request_cache() {
        self::$cached_config = null;
    }

    private static function get_config() {
        if ( null !== self::$cached_config ) {
            return self::$cached_config;
        }
        self::$cached_config = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        return self::$cached_config;
    }

    private static function global_skill_enabled( $skill ) {
        if ( ! class_exists( 'SA_Customer_Service_Settings' ) ) return true;
        $settings = SA_Customer_Service_Settings::get_config();
        return ! empty( $settings['enabled'] ) && ! empty( $settings['skills'][ $skill ] );
    }

    private static function get_store_team_label() {
        $store_name = function_exists( 'get_bloginfo' ) ? trim( sanitize_text_field( (string) get_bloginfo( 'name' ) ) ) : '';
        return '' !== $store_name ? 'فريق ' . $store_name : 'فريق المتجر';
    }

    private static function handoff_transient_key( $sender_hash ) {
        $clean = preg_replace( '/[^a-f0-9]/i', '', (string) $sender_hash );
        return '' !== $clean ? 'sa_wa_handoff_' . $clean : '';
    }

    public static function is_sender_handoff_paused( $sender_hash ) {
        $key = self::handoff_transient_key( $sender_hash );
        if ( '' === $key || ! function_exists( 'get_transient' ) ) {
            return false;
        }
        $state = get_transient( $key );
        return is_array( $state ) && ! empty( $state['paused'] );
    }

    public static function mark_sender_handoff_paused( $sender_hash, $reason = 'no_answer_handoff' ) {
        $key = self::handoff_transient_key( $sender_hash );
        if ( '' === $key || ! function_exists( 'set_transient' ) ) {
            return false;
        }
        $ttl = defined( 'DAY_IN_SECONDS' ) ? (int) DAY_IN_SECONDS : 86400;
        if ( function_exists( 'apply_filters' ) ) {
            $ttl = max( 60, (int) apply_filters( 'sa_wa_handoff_pause_ttl', $ttl, $sender_hash, $reason ) );
        }
        return (bool) set_transient( $key, [
            'paused'    => true,
            'reason'    => sanitize_key( (string) $reason ),
            'paused_at' => time(),
        ], $ttl );
    }

    public static function clear_sender_handoff_paused( $sender_hash ) {
        $key = self::handoff_transient_key( $sender_hash );
        if ( '' === $key || ! function_exists( 'delete_transient' ) ) {
            return false;
        }
        return (bool) delete_transient( $key );
    }

    /**
     * Authentication & availability check ONLY.
     * Rate-limiting runs AFTER Inbox idempotency check so cached replays never consume quota.
     */
    public static function permission( $request ) {
        self::reset_request_cache();
        $trace_id = class_exists( 'SA_Diagnostic_Logger' ) ? SA_Diagnostic_Logger::extract_trace_id( $request ) : '';
        $config = self::get_config();
        if ( empty( $config['enabled'] ) ) {
            self::log_auth_diag( $trace_id, '/wp-json/smart-advisor/v1/whatsapp/reply', 403, 'AUTH_REJECTED', 'sa_wa_disabled', 'الخدمة معطلة.' );
            return new WP_Error( 'sa_wa_disabled', 'الخدمة معطلة.', [ 'status' => 403 ] );
        }
        if ( class_exists( 'SA_Customer_Service_Settings' ) ) {
            $service_config = SA_Customer_Service_Settings::get_config();
            if ( empty( $service_config['enabled'] ) ) {
                self::log_auth_diag( $trace_id, '/wp-json/smart-advisor/v1/whatsapp/reply', 403, 'AUTH_REJECTED', 'sa_customer_service_disabled', 'المساعد وخدمة العملاء معطلان حالياً.' );
                return new WP_Error( 'sa_customer_service_disabled', 'المساعد وخدمة العملاء معطلان حالياً.', [ 'status' => 403 ] );
            }
        }

        $provided = method_exists( $request, 'get_header' ) ? $request->get_header( 'X-SA-API-Key' ) : '';
        $provided = is_string( $provided ) ? trim( $provided ) : '';
        if ( '' === $provided ) {
            self::log_auth_diag( $trace_id, '/wp-json/smart-advisor/v1/whatsapp/reply', 401, 'AUTH_REJECTED', 'sa_missing_key', 'مفتاح API مطلوب في ترويسة X-SA-API-Key.' );
            return new WP_Error( 'sa_missing_key', 'مفتاح API مطلوب في ترويسة X-SA-API-Key.', [ 'status' => 401 ] );
        }

        $stored = trim( (string) get_option( self::OPTION_KEY_HASH, '' ) );
        if ( '' === $stored ) {
            self::log_auth_diag( $trace_id, '/wp-json/smart-advisor/v1/whatsapp/reply', 503, 'KEY_NOT_CONFIGURED', 'sa_key_not_configured', 'مفتاح API غير مضبوط في إعدادات الإضافة على الخادم.' );
            return new WP_Error( 'sa_key_not_configured', 'مفتاح API غير مضبوط في إعدادات الإضافة على الخادم. يرجى توليد مفتاح أمان من لوحة تحكم WordPress.', [ 'status' => 503 ] );
        }

        $secret = defined( 'AUTH_KEY' ) ? AUTH_KEY : ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'sa_auth_salt' );
        if ( ! hash_equals( $stored, hash_hmac( 'sha256', $provided, $secret ) ) ) {
            self::log_auth_diag( $trace_id, '/wp-json/smart-advisor/v1/whatsapp/reply', 403, 'AUTH_REJECTED', 'sa_bad_key', 'مفتاح API غير صحيح.' );
            return new WP_Error( 'sa_bad_key', 'مفتاح API غير صحيح.', [ 'status' => 403 ] );
        }

        return true;
    }

    private static function log_auth_diag( $trace_id, $path, $http_status, $auth_state, $error_code, $desc ) {
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'trace_id'          => $trace_id,
                'operation'         => 'wp_auth_check',
                'method'            => 'POST',
                'path'              => $path,
                'http_status'       => (int) $http_status,
                'auth_state'        => $auth_state,
                'stage'             => 'auth_verified',
                'error_code'        => $error_code,
                'short_description' => $desc,
                'outcome'           => 'FAILURE',
                'steps'             => [ 'wp_received', 'auth_rejected' ],
            ] );
        }
    }

    private static function build_diag_trace( $trace_id, $stage, array $steps, $error_code = '', $memory_status = '', $duplicate = false, $empty_reply = false ) {
        $gem = class_exists( 'Core_Gemini' ) && method_exists( 'Core_Gemini', 'get_last_trace' )
            ? Core_Gemini::get_last_trace()
            : [ 'engine' => '', 'fallback_triggered' => false, 'error_code' => '', 'steps' => [] ];
        $merged_steps = array_values( array_unique( array_merge( $steps, (array) ( $gem['steps'] ?? [] ) ) ) );
        return [
            'trace_id'           => (string) $trace_id,
            'auth_status'        => 'accepted',
            'stage'              => (string) $stage,
            'engine'             => (string) ( $gem['engine'] ?? '' ),
            'fallback_triggered' => ! empty( $gem['fallback_triggered'] ),
            'error_code'         => (string) ( '' !== $error_code ? $error_code : ( $gem['error_code'] ?? '' ) ),
            'memory_status'      => (string) $memory_status,
            'duplicate_blocked'  => (bool) $duplicate,
            'empty_reply'        => (bool) $empty_reply,
            'steps'              => $merged_steps,
        ];
    }

    /**
     * Atomic DB global per-minute rate limiter (Fail-Closed on DB error).
     * Probabilistic cleanup runs 1 in 50 requests instead of every request.
     *
     * @return true|WP_Error
     */
    public static function enforce_global_rate_limit( $max_per_minute = self::MAX_PER_MINUTE ) {
        global $wpdb;
        $window = (int) floor( time() / 60 );
        $key = 'sa_wa_rl_' . $window;
        $value_name = '_transient_' . $key;
        $timeout_name = '_transient_timeout_' . $key;

        $saved = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
            $value_name,
            '1'
        ) );
        if ( false === $saved ) {
            return new WP_Error( 'sa_rl_error', 'فشل التحقق من حد الطلبات.', [ 'status' => 503 ] );
        }

        $timeout_saved = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $timeout_name,
            (string) ( ( $window + 2 ) * 60 )
        ) );
        if ( false === $timeout_saved ) {
            return new WP_Error( 'sa_rl_error', 'فشل ضبط انتهاء عداد الطلبات.', [ 'status' => 503 ] );
        }

        if ( mt_rand( 1, 50 ) === 1 ) {
            $now = time();
            $wpdb->query( $wpdb->prepare(
                "DELETE counter FROM {$wpdb->options} counter
                 INNER JOIN {$wpdb->options} expiry
                    ON expiry.option_name = CONCAT('_transient_timeout_', SUBSTRING(counter.option_name, 12))
                 WHERE counter.option_name LIKE '_transient_sa_wa_rl_%' AND CAST(expiry.option_value AS UNSIGNED) < %d",
                $now
            ) );
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_sa_wa_rl_%' AND CAST(option_value AS UNSIGNED) < %d",
                $now
            ) );
        }

        $count = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $value_name
        ) );
        if ( null === $count || false === $count ) {
            return new WP_Error( 'sa_rl_error', 'تعذر قراءة عداد الطلبات.', [ 'status' => 503 ] );
        }

        if ( (int) $count > (int) $max_per_minute ) {
            return new WP_Error( 'sa_rate', 'تجاوز الحد المسموح للطلبات.', [ 'status' => 429 ] );
        }
        return true;
    }

    private static function render_template( $key, $variables = [], $fallback = '' ) {
        $config = self::get_config();
        $templates = is_array( $config['reply_templates'] ?? null ) ? $config['reply_templates'] : [];
        $template = isset( $templates[ $key ] ) && is_string( $templates[ $key ] ) ? $templates[ $key ] : $fallback;
        if ( '' === trim( $template ) ) $template = $fallback;
        $defaults = [
            '{store_name}' => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '',
            '{bot_name}'   => sanitize_text_field( $config['bot_name'] ?? 'مساعد المتجر' ),
            '{link}'       => '',
            '{phone}'      => '',
            '{error}'      => '',
        ];
        foreach ( $variables as $name => $value ) {
            $placeholder = '{' . trim( (string) $name, '{}' ) . '}';
            if ( array_key_exists( $placeholder, $defaults ) ) $defaults[ $placeholder ] = (string) $value;
        }
        return strtr( $template, $defaults );
    }

    private static function build_rest_response( $payload, $status = 200, $replayed = false, $extra_headers = [] ) {
        $resp = new WP_REST_Response( $payload, $status );
        $resp->header( 'Idempotency-Supported', 'true' );
        if ( $replayed ) {
            $resp->header( 'Idempotency-Replayed', 'true' );
        }
        foreach ( $extra_headers as $h_name => $h_val ) {
            $resp->header( $h_name, (string) $h_val );
        }
        return $resp;
    }

    private static function response( $reply, $status = 200, $extra_headers = [] ) {
        return self::build_rest_response(
            [ 'reply' => self::format_for_whatsapp( $reply ) ],
            $status,
            false,
            $extra_headers
        );
    }

    public static function handle( $request ) {
        $trace_id = class_exists( 'SA_Diagnostic_Logger' ) ? SA_Diagnostic_Logger::extract_trace_id( $request ) : '';
        $trace_steps = [ 'wp_received', 'auth_verified' ];
        $trace_stage = 'wp_received';
        $memory_status = '';

        $config  = self::get_config();
        $message = $request->get_param( 'message' );
        $interactive_reply_id = sanitize_text_field( (string) $request->get_param( 'interactive_reply_id' ) );
        $sender  = $request->get_param( 'sender' );

        if ( ! is_string( $sender ) || trim( $sender ) === '' ) {
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'trace_id'          => $trace_id,
                    'operation'         => 'wp_whatsapp_reply',
                    'method'            => 'POST',
                    'path'              => '/wp-json/smart-advisor/v1/whatsapp/reply',
                    'http_status'       => 400,
                    'auth_state'        => 'SERVER_ACCEPTED',
                    'stage'             => 'wp_received',
                    'error_code'        => 'sa_missing_sender',
                    'short_description' => 'لم يتم التعرف على معرف المرسل',
                    'outcome'           => 'FAILURE',
                    'steps'             => $trace_steps,
                ] );
            }
            return self::build_rest_response( [
                'reply'            => 'خطأ: لم يتم التعرف على رقم المرسل.',
                'auth_status'      => 'accepted',
                'diagnostic_trace' => self::build_diag_trace( $trace_id, 'wp_received', $trace_steps, 'sa_missing_sender' ),
            ], 400 );
        }
        $sender = preg_replace( '/[^\p{L}\p{N}_+@.\-]/u', '', trim( $sender ) );
        if ( '' === $sender || strlen( $sender ) > 128 ) {
            return self::build_rest_response( [
                'reply'            => 'تعذر التحقق من هوية المرسل.',
                'auth_status'      => 'accepted',
                'diagnostic_trace' => self::build_diag_trace( $trace_id, 'wp_received', $trace_steps, 'sa_invalid_sender' ),
            ], 400 );
        }

        if ( ! is_string( $message ) || trim( $message ) === '' ) {
            return self::response( 'كيف يمكنني مساعدتك؟', 200 );
        }

        if ( function_exists( 'mb_strlen' ) && mb_strlen( $message, 'UTF-8' ) > 500 ) {
            $message = mb_substr( $message, 0, 500, 'UTF-8' );
        }

        // === DELIVERY_UNKNOWN GUARD (Prevent duplicate/blind re-processing on uncertain gateway ack) ===
        $delivery_status = strtoupper( trim( (string) (
            $request->get_param( 'delivery_status' )
            ?: ( method_exists( $request, 'get_header' ) ? $request->get_header( 'X-SA-Delivery-Status' ) : '' )
        ) ) );
        if ( 'DELIVERY_UNKNOWN' === $delivery_status ) {
            $trace_steps[] = 'delivery_unknown_guard';
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'trace_id'          => $trace_id,
                    'operation'         => 'wp_whatsapp_reply',
                    'method'            => 'POST',
                    'path'              => '/wp-json/smart-advisor/v1/whatsapp/reply',
                    'http_status'       => 200,
                    'auth_state'        => 'SERVER_ACCEPTED',
                    'stage'             => 'wp_received',
                    'error_code'        => 'delivery_unknown_guard',
                    'short_description' => 'تم منع إعادة المعالجة لوجود حالة DELIVERY_UNKNOWN',
                    'outcome'           => 'UNKNOWN',
                    'anomalies'         => [ 'DUPLICATE_MESSAGE_OR_REPLY' ],
                    'steps'             => $trace_steps,
                ] );
            }
            return self::build_rest_response( [
                'reply'            => '',
                'intent'           => 'DELIVERY_UNKNOWN',
                'status'           => 'DELIVERY_UNKNOWN',
                'skip_resend'      => true,
                'delivery_unknown' => true,
                'context_updated'  => false,
                'auth_status'      => 'accepted',
                'diagnostic_trace' => self::build_diag_trace( $trace_id, 'wp_received', $trace_steps, 'delivery_unknown_guard', '', true, true ),
            ], 200 );
        }

        $orchestrator_mode = self::is_orchestrator_mode( $request );

        // === CENTRAL INBOX IDEMPOTENCY ===
        $identity = class_exists( 'SA_WhatsApp_Inbox' )
            ? SA_WhatsApp_Inbox::extract_identity( $request )
            : [ 'provider' => 'generic', 'message_id' => '', 'has_message_id' => false, 'sender_hash' => '', 'is_group' => false, 'retry_token' => '' ];

        $inbox_key = $identity['has_message_id']
            ? $identity['message_id']
            : ( ! empty( $identity['retry_token'] ) ? 'delivery:' . $identity['retry_token'] : '' );

        if ( ! $identity['has_message_id'] && class_exists( 'SA_WhatsApp_Inbox' ) ) {
            SA_WhatsApp_Inbox::record_missing_message_id( $identity['provider'], $identity['sender_hash'] );
        }

        $lock_id = 0;
        $owner_token = '';
        $lock_closed = false;

        if ( '' !== $inbox_key && class_exists( 'SA_WhatsApp_Inbox' ) ) {
            $acq = SA_WhatsApp_Inbox::acquire( $identity['provider'], $inbox_key, $identity['sender_hash'] );
            if ( 'replay' === $acq['outcome'] || 'failed_permanent' === $acq['outcome'] ) {
                $trace_steps[] = 'duplicate_replayed';
                if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                    SA_Diagnostic_Logger::log_event( [
                        'trace_id'          => $trace_id,
                        'operation'         => 'wp_whatsapp_reply',
                        'method'            => 'POST',
                        'path'              => '/wp-json/smart-advisor/v1/whatsapp/reply',
                        'http_status'       => 200,
                        'auth_state'        => 'SERVER_ACCEPTED',
                        'stage'             => 'wp_received',
                        'error_code'        => 'idempotency_replay',
                        'short_description' => 'تم التقاط رسالة مكررة وإرجاع الرد المخزن دون إعادة توليد',
                        'outcome'           => 'UNKNOWN',
                        'anomalies'         => [ 'DUPLICATE_MESSAGE_OR_REPLY' ],
                        'steps'             => $trace_steps,
                    ] );
                }
                return SA_WhatsApp_Inbox::replay_response_from_row( $acq['row'] );
            }
            if ( 'in_flight' === $acq['outcome'] ) {
                $trace_steps[] = 'in_flight_conflict';
                return self::build_rest_response(
                    [
                        'ok'               => false,
                        'error'            => 'الرسالة قيد المعالجة حالياً.',
                        'error_code'       => 'sa_in_flight',
                        'status'           => 'processing',
                        'auth_status'      => 'accepted',
                        'diagnostic_trace' => self::build_diag_trace( $trace_id, 'wp_received', $trace_steps, 'sa_in_flight', '', true, true ),
                    ],
                    409,
                    false,
                    [ 'Retry-After' => (int) ( $acq['retry_after'] ?? 5 ) ]
                );
            }
            if ( 'db_error' === $acq['outcome'] ) {
                $db_err_msg = 'الخدمة غير متاحة مؤقتاً.';
                $db_err_payload = [
                    'ok'               => false,
                    'status'           => 'error',
                    'error_code'       => 'sa_inbox_unavailable',
                    'error'            => $db_err_msg,
                    'reply'            => $orchestrator_mode ? '' : $db_err_msg,
                    'auth_status'      => 'accepted',
                    'diagnostic_trace' => self::build_diag_trace( $trace_id, 'wp_received', $trace_steps, 'sa_inbox_unavailable', '', false, false ),
                ];
                if ( $orchestrator_mode ) {
                    $db_err_payload['suggested_reply']                = $db_err_msg;
                    $db_err_payload['reply_deferred_to_orchestrator'] = true;
                }
                return self::build_rest_response(
                    $db_err_payload,
                    503,
                    false,
                    [ 'Retry-After' => 10 ]
                );
            }
            if ( 'acquired' === $acq['outcome'] ) {
                $lock_id     = (int) $acq['id'];
                $owner_token = (string) $acq['owner_token'];
            }
        }

        $missing_id_header = $identity['has_message_id'] ? [] : [ 'X-SA-Message-Id-Status' => 'missing' ];

        $finish_complete = function( $payload, $status = 200 ) use ( &$lock_closed, $lock_id, $owner_token, $missing_id_header, $trace_id, &$trace_stage, &$trace_steps, &$memory_status, $orchestrator_mode ) {
            $lock_closed = true;
            $reply_text = $orchestrator_mode ? (string) ( $payload['suggested_reply'] ?? $payload['reply'] ?? '' ) : (string) ( $payload['reply'] ?? '' );
            $has_reply_payload = '' !== trim( $reply_text ) || ! empty( $payload['products'] ) ||
                ! empty( $payload['category_card'] ) || ! empty( $payload['whatsapp_interactive'] ) ||
                ! empty( $payload['question'] );
            if ( $has_reply_payload ) {
                $trace_steps[] = 'reply_composed';
            }
            // This step records completion of the REST response, not delivery to a chat client.
            $trace_steps[] = 'response_sent';
            $trace_stage = $has_reply_payload ? 'reply_composed' : 'reply_returned_to_app';
            $is_empty = ! $has_reply_payload;
            $err_code = (string) ( $payload['error_code'] ?? '' );
            $payload['auth_status'] = 'accepted';
            $payload['diagnostic_trace'] = self::build_diag_trace( $trace_id, $trace_stage, $trace_steps, $err_code, $memory_status, false, $is_empty );
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                $ok_flag = isset( $payload['ok'] ) ? (bool) $payload['ok'] : true;
                $anomalies = [];
                if ( ! $ok_flag && 200 === (int) $status ) {
                    $anomalies[] = 'HTTP_200_LOGICAL_FAILURE';
                }
                if ( $is_empty && $ok_flag && empty( $payload['skip_reply'] ) ) {
                    $anomalies[] = 'EMPTY_REPLY';
                }
                if ( 'failed' === $memory_status ) {
                    $anomalies[] = 'MEMORY_RETRIEVAL_FAILED';
                }
                SA_Diagnostic_Logger::log_event( [
                    'trace_id'           => $trace_id,
                    'operation'          => 'wp_whatsapp_reply',
                    'method'             => 'POST',
                    'path'               => '/wp-json/smart-advisor/v1/whatsapp/reply',
                    'http_status'        => (int) $status,
                    'auth_state'         => 'SERVER_ACCEPTED',
                    'stage'              => $trace_stage,
                    'error_code'         => $payload['diagnostic_trace']['error_code'],
                    'short_description'  => $ok_flag
                        ? ( $is_empty
                            ? ( ! empty( $payload['skip_reply'] ) ? 'اكتملت استجابة REST مع skip_reply مقصود' : 'اكتملت استجابة REST دون نص رد' )
                            : 'تمت معالجة الطلب وإرجاع الرد بنجاح' )
                        : (string) ( $payload['error'] ?? 'فشل منطقي في معالجة الرد' ),
                    'engine'             => $payload['diagnostic_trace']['engine'],
                    'fallback_triggered' => $payload['diagnostic_trace']['fallback_triggered'],
                    'outcome'            => $ok_flag ? ( $is_empty ? 'UNKNOWN' : 'SUCCESS' ) : 'FAILURE',
                    'anomalies'          => $anomalies,
                    'steps'              => $payload['diagnostic_trace']['steps'],
                ] );
            }
            if ( $lock_id > 0 && '' !== $owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::complete( $lock_id, $owner_token, $payload, $status );
            }
            return self::build_rest_response( $payload, $status, false, $missing_id_header );
        };

        $finish_fail = function( $inbox_status, $error_msg, $payload, $http_status = 503, $extra_headers = [] ) use ( &$lock_closed, $lock_id, $owner_token, $missing_id_header, $trace_id, &$trace_stage, &$trace_steps, &$memory_status ) {
            $lock_closed = true;
            $trace_steps[] = 'response_error_sent';
            $err_code = (string) ( $payload['error_code'] ?? '' );
            $payload['auth_status'] = 'accepted';
            $payload['diagnostic_trace'] = self::build_diag_trace( $trace_id, $trace_stage, $trace_steps, $err_code, $memory_status, false, false );
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'trace_id'           => $trace_id,
                    'operation'          => 'wp_whatsapp_reply',
                    'method'             => 'POST',
                    'path'               => '/wp-json/smart-advisor/v1/whatsapp/reply',
                    'http_status'        => (int) $http_status,
                    'auth_state'         => 'SERVER_ACCEPTED',
                    'stage'              => $trace_stage,
                    'error_code'         => $err_code ?: sanitize_key( (string) $error_msg ),
                    'short_description'  => (string) ( $payload['error'] ?? $error_msg ),
                    'engine'             => $payload['diagnostic_trace']['engine'],
                    'fallback_triggered' => $payload['diagnostic_trace']['fallback_triggered'],
                    'outcome'            => 'FAILURE',
                    'steps'              => $payload['diagnostic_trace']['steps'],
                ] );
            }
            if ( $lock_id > 0 && '' !== $owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::fail( $lock_id, $owner_token, $inbox_status, $error_msg, $payload, $http_status );
            }
            return self::build_rest_response( $payload, $http_status, false, array_merge( $missing_id_header, $extra_headers ) );
        };

        if ( $lock_id > 0 && '' !== $owner_token && function_exists( 'register_shutdown_function' ) ) {
            register_shutdown_function( function() use ( &$lock_closed, $lock_id, $owner_token ) {
                if ( ! $lock_closed && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                    SA_WhatsApp_Inbox::fail( $lock_id, $owner_token, SA_WhatsApp_Inbox::STATUS_RETRYABLE, 'unexpected_shutdown', null, 503 );
                }
            } );
        }

        try {
            // Global rate limit runs ONLY for newly acquired work (never penalizes cached replays).
            $rl = self::enforce_global_rate_limit();
            if ( is_wp_error( $rl ) ) {
                $err_data = $rl->get_error_data();
                $err_status = is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 503;
                $rl_msg = $rl->get_error_message();
                return $finish_fail(
                    'RETRYABLE',
                    $rl_msg,
                    [
                        'ok'         => false,
                        'status'     => 'error',
                        'error_code' => $rl->get_error_code(),
                        'error'      => $rl_msg,
                    ],
                    $err_status,
                    [ 'Retry-After' => 60 ]
                );
            }

            if ( ! class_exists( 'Service_Conversation_Analyzer' ) ) {
                $err_reply = self::format_for_whatsapp( self::render_template( 'service_error', [], 'الخدمة غير متاحة حالياً.' ) );
                $err_payload = [
                    'ok'         => false,
                    'status'     => 'error',
                    'error_code' => 'sa_missing_analyzer',
                    'error'      => $err_reply,
                    'reply'      => $orchestrator_mode ? '' : $err_reply,
                ];
                if ( $orchestrator_mode ) {
                    $err_payload['suggested_reply']                = $err_reply;
                    $err_payload['reply_deferred_to_orchestrator'] = true;
                }
                return $finish_fail( 'RETRYABLE', 'missing_analyzer', $err_payload, 503, [ 'Retry-After' => 15 ] );
            }

            // === INPUT SANITIZATION & SYSTEM NOISE FILTERING ===
            $message = self::strip_facebook_page_sender_prefix( $message, $request );
            $message = self::strip_whatsapp_call_prefix( $message );
            if ( self::is_non_replyable_system_noise( $message ) ) {
                $trace_steps[] = 'ignored_system_noise';
                return $finish_complete( [
                    'ok'         => true,
                    'status'     => 'ignored',
                    'reply'      => '',
                    'intent'     => 'IGNORED_SYSTEM_NOISE',
                    'skip_reply' => true,
                ], 200 );
            }

            // === ONE-TIME HUMAN HANDOFF SILENT PAUSE ===
            if ( ! empty( $identity['sender_hash'] ) && self::is_sender_handoff_paused( $identity['sender_hash'] ) ) {
                $trace_steps[] = 'handoff_paused_silent';
                return $finish_complete( [
                    'ok'                   => true,
                    'status'               => 'handoff_paused',
                    'reply'                => '',
                    'intent'               => 'HANDOFF_PAUSED_SILENT',
                    'skip_reply'           => true,
                    'handoff_pause_active' => true,
                ], 200 );
            }

            // === CUSTOMER BANK REMITTANCE / TRANSFER NOTICE ===
            if ( self::is_remittance_transfer_notice( $message ) ) {
                $trace_steps[] = 'remittance_handoff_once';
                $team_label = self::get_store_team_label();
                $remit_reply = "أهلاً بك، وصلتنا ملاحظتك بخصوص الحوالة المالية، وسيتولى {$team_label} مراجعتها وتأكيدها معك في أقرب وقت.";
                if ( ! empty( $identity['sender_hash'] ) ) {
                    self::mark_sender_handoff_paused( $identity['sender_hash'], 'remittance_notice' );
                }
                $remit_payload = [
                    'ok'                   => true,
                    'status'               => 'ok',
                    'reply'                => $orchestrator_mode ? '' : self::format_for_whatsapp( $remit_reply ),
                    'store_name'           => function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '',
                    'intent'               => 'REMITTANCE_HANDOFF',
                    'products'             => [],
                    'handoff_triggered'    => true,
                    'handoff_pause_active' => true,
                ];
                if ( $orchestrator_mode ) {
                    $remit_payload['suggested_reply']                = self::format_for_whatsapp( $remit_reply );
                    $remit_payload['reply_deferred_to_orchestrator'] = true;
                }
                return $finish_complete( $remit_payload, 200 );
            }

            $meta_stripped = self::strip_meta_ad_boilerplate( $message );
            if ( $meta_stripped['had_meta'] ) {
                $trace_steps[] = 'meta_ad_boilerplate_stripped';
                // Do not block or short-circuit Meta click-to-WhatsApp boilerplate.
                // If no product text remains, continue with the normal flow.
                if ( '' !== $meta_stripped['cleaned'] && preg_match( '/[\p{L}\p{N}]/u', $meta_stripped['cleaned'] ) ) {
                    $message = $meta_stripped['cleaned'];
                }
            }
            // === END INPUT SANITIZATION ===

            // === REGISTRATION INTERCEPTION ===
            if ( class_exists( 'SA_WhatsApp_Registration' ) && SA_WhatsApp_Registration::is_register_request( $message ) ) {
                if ( ! empty( $identity['is_group'] ) ) {
                    return $finish_complete( [ 'reply' => 'لحماية خصوصية حسابك، لا يمكن تنفيذ طلبات التسجيل في المجموعات. تواصل معي في محادثة خاصة.' ], 200 );
                }

                $reg_phone = SA_WhatsApp_Registration::extract_phone( $message );
                if ( '' === $reg_phone ) {
                    return $finish_complete( [ 'reply' => 'يرجى إرسال كلمة تسجيل متبوعة برقم جوالك (مثال: تسجيل 777123456).' ], 200 );
                }

                if ( class_exists( 'SA_WhatsApp_Inbox' ) ) {
                    $ownership = SA_WhatsApp_Inbox::verify_sender_phone_ownership( $request, $reg_phone, $config );
                    if ( empty( $ownership['allowed'] ) ) {
                        return $finish_complete( [ 'reply' => 'تعذر التحقق من ملكية الرقم المرسل. استخدم الواتساب المرتبط بالرقم نفسه.' ], 200 );
                    }
                }

                if ( ! class_exists( 'SA_WhatsApp_Magic_Link' ) || ! SA_WhatsApp_Magic_Link::check_rate_limit( 'reg_' . $sender ) ) {
                    return $finish_complete( [ 'reply' => 'تجاوزت حد المحاولات. حاول بعد ساعة.' ], 200 );
                }

                list( $reg_uid, $reg_is_new, $reg_err ) = SA_WhatsApp_Registration::find_or_create( $reg_phone );

                if ( $reg_is_new && $reg_uid ) {
                    $setup_url = SA_WhatsApp_Registration::generate_setup_link( $reg_uid );
                    $reply = self::render_template( 'registration_success', [ 'link' => $setup_url ], "تم إنشاء حسابك بنجاح!\n\n{link}" );
                } elseif ( 'exists' === $reg_err && $reg_uid && SA_WhatsApp_Registration::is_pending( $reg_uid ) ) {
                    $setup_url = SA_WhatsApp_Registration::generate_setup_link( $reg_uid );
                    $reply = '' !== $setup_url
                        ? self::render_template( 'registration_success', [ 'link' => $setup_url ], "تم تجهيز رابط تفعيل حسابك:\n\n{link}" )
                        : self::render_template( 'registration_error', [ 'error' => 'تعذر تجهيز رابط التفعيل.' ], 'تعذر إكمال الطلب: {error}' );
                } elseif ( 'exists' === $reg_err ) {
                    $reply = self::render_template( 'registration_exists', [ 'phone' => $reg_phone ], "هذا الرقم مسجل مسبقاً.\nاستخدم: اربط حسابي {phone}" );
                } else {
                    $reply = self::render_template( 'registration_error', [ 'error' => $reg_err ], 'تعذر إنشاء الحساب: {error}' );
                }
                return $finish_complete( [ 'reply' => self::format_for_whatsapp( $reply ) ], 200 );
            }
            // === END REGISTRATION ===

            // === UNIFIED LOGIN/REGISTRATION INTERCEPTION ===
            if ( class_exists( 'SA_WhatsApp_Magic_Link' ) ) {
                $extracted_phone = '';
                $is_link_req = SA_WhatsApp_Magic_Link::is_link_request( $message )
                    || SA_WhatsApp_Magic_Link::is_phone_message( $message );
                if ( $is_link_req && preg_match( '/([0-9]{9,15})/', $message, $m ) ) {
                    $extracted_phone = $m[1];
                }

                if ( $is_link_req ) {
                    if ( ! empty( $identity['is_group'] ) ) {
                        return $finish_complete( [ 'reply' => 'لحماية خصوصية حسابك، لا يمكن إرسال روابط الدخول في المجموعات. راسلني في محادثة خاصة.' ], 200 );
                    }

                    if ( '' !== $extracted_phone ) {
                        if ( class_exists( 'SA_WhatsApp_Inbox' ) ) {
                            $ownership = SA_WhatsApp_Inbox::verify_sender_phone_ownership( $request, $extracted_phone, $config );
                            if ( empty( $ownership['allowed'] ) ) {
                                return $finish_complete( [ 'reply' => 'تعذر التحقق من ملكية الرقم المرسل. يرجى المراسلة من رقم الجوال نفسه.' ], 200 );
                            }
                        }

                        if ( ! SA_WhatsApp_Magic_Link::check_rate_limit( 'ml_' . $sender ) ) {
                            return $finish_complete( [ 'reply' => 'تجاوزت حد المحاولات. حاول بعد ساعة.' ], 200 );
                        }

                        $ml_user_id = SA_WhatsApp_Magic_Link::find_user_by_phone( $extracted_phone );

                        if ( $ml_user_id ) {
                            if ( class_exists( 'SA_WhatsApp_Registration' ) && SA_WhatsApp_Registration::is_pending( $ml_user_id ) ) {
                                // Pending account must finish password setup before magic login.
                                $setup_url = SA_WhatsApp_Registration::generate_setup_link( $ml_user_id );
                                $reply = '' !== $setup_url
                                    ? self::render_template( 'registration_success', [ 'link' => $setup_url ], "حسابك بانتظار التفعيل وتعيين كلمة المرور:\n\n{link}" )
                                    : 'تعذر تجهيز رابط التفعيل حالياً.';
                            } elseif ( SA_WhatsApp_Magic_Link::is_user_eligible( $ml_user_id ) ) {
                                $ml_url = SA_WhatsApp_Magic_Link::generate_token( $ml_user_id );
                                if ( '' !== $ml_url ) {
                                    $link_text = self::render_template( 'magic_link', [ 'link' => $ml_url ], "رابط الدخول إلى حسابك:\n{link}" );
                                    $reply = self::render_template( 'login_link_intro', [ 'phone' => $extracted_phone ], 'جاري ربط رقمك {phone} بحسابك...' ) . "\n\n" . $link_text;
                                } else {
                                    return $finish_fail( 'RETRYABLE', 'magic_link_save_failed', [ 'reply' => 'تعذر إنشاء رابط الدخول حالياً. حاول لاحقاً.' ], 503, [ 'Retry-After' => 10 ] );
                                }
                            } else {
                                $reply = 'تعذر إنشاء رابط دخول لهذا الحساب عبر واتساب.';
                            }
                        } else {
                            if ( class_exists( 'SA_WhatsApp_Registration' ) ) {
                                list( $new_uid, $is_new, $err ) = SA_WhatsApp_Registration::find_or_create( $extracted_phone );
                                if ( $is_new && $new_uid ) {
                                    $setup_url = SA_WhatsApp_Registration::generate_setup_link( $new_uid );
                                    $reply = self::render_template( 'new_account_intro', [ 'phone' => $extracted_phone ], 'جاري تسجيل حساب جديد على رقمك {phone}...' ) . "\n\n" . self::render_template( 'registration_success', [ 'link' => $setup_url ], "تم إنشاء حسابك بنجاح!\n{link}" );
                                } elseif ( 'exists' === $err && $new_uid && SA_WhatsApp_Registration::is_pending( $new_uid ) ) {
                                    $setup_url = SA_WhatsApp_Registration::generate_setup_link( $new_uid );
                                    $reply = self::render_template( 'registration_success', [ 'link' => $setup_url ], "تم تجهيز رابط تفعيل حسابك:\n\n{link}" );
                                } else {
                                    $reply = self::render_template( 'registration_error', [ 'error' => $err ], 'تعذر إنشاء الحساب: {error}' );
                                }
                            } else {
                                $reply = self::render_template( 'registration_error', [ 'error' => 'لم أجد حساباً مسجلاً بهذا الرقم.' ], 'تعذر إكمال الطلب: {error}' );
                            }
                        }
                        return $finish_complete( [ 'reply' => self::format_for_whatsapp( $reply ) ], 200 );
                    } else {
                        $link_msg = self::render_template( 'link_request', [], $config['link_request_message'] ?? 'لربط حسابك بالواتساب، أرسل رقم جوالك المسجل في المتجر.' );
                        return $finish_complete( [ 'reply' => self::format_for_whatsapp( $link_msg ) ], 200 );
                    }
                }
            }
            // === END MAGIC LINK ===

            // === ADDRESS FAST-PATH ===
            $is_customer_delivery_addr = (bool) preg_match( '/(?:عل[ىي]\s+هذا\s+العنوان|الموقع\s*\.?\s*(?:شارع|حار[ةه]|جوار|منطق[ةه]|حي|حزيز|شملان|خولان)|الموقع\s+الرسمي|علي\s+اكسبرس|aliexpress)/iu', $message );
            $asks_store_location = (bool) preg_match( '/(?:عنوان(?:كم|\s+المتجر)|وين\s*(?:ال)?متجر|فين\s*(?:ال)?متجر|مكان\s*المتجر|موقع(?:كم|\s+المتجر)|وين\s*موقعكم|فين\s*موقعكم|الفرع|فروعكم|خريطة\s*المتجر|خريطه\s*المتجر)/iu', $message );
            if ( ! $is_customer_delivery_addr && $asks_store_location ) {
                $cs = class_exists( 'SA_Customer_Service_Settings' ) ? SA_Customer_Service_Settings::get_config() : [];
                $store_address = trim( (string) ( $cs['store_address'] ?? '' ) );
                if ( '' !== $store_address ) {
                    $lines = [ '📍 *عنوان المتجر*', '', $store_address ];
                    if ( ! empty( $cs['store_hours'] ) ) { $lines[] = ''; $lines[] = '🕒 ' . $cs['store_hours']; }
                    if ( ! empty( $cs['store_phone'] ) ) { $lines[] = ''; $lines[] = '📞 ' . $cs['store_phone']; }
                    if ( ! empty( $cs['store_map_url'] ) ) { $lines[] = ''; $lines[] = '🗺️ الموقع على الخريطة:'; $lines[] = $cs['store_map_url']; }
                    return $finish_complete( [ 'reply' => self::format_for_whatsapp( implode( "\n", $lines ) ) ], 200 );
                }
            }
            // === END ADDRESS FAST-PATH ===

            $trace_steps[] = 'context_memory_loaded';
            $trace_stage = 'context_memory_loaded';
            $secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_ctx_salt' );
            $cache_key = 'sa_wa_ctx_' . hash_hmac( 'sha256', $sender, $secret );
            $context = get_transient( $cache_key );

            $history = [];
            $known_context = [];
            $conversation_state = [];
            $active_context = [];

            if ( is_array( $context ) && $config['memory_minutes'] > 0 ) {
                $memory_status = 'loaded';
                $history = is_array( $context['history'] ?? null ) ? $context['history'] : [];
                $known_context = is_array( $context['known_context'] ?? null ) ? $context['known_context'] : [];
                $conversation_state = is_array( $context['conversation_state'] ?? null ) ? $context['conversation_state'] : [];
                $active_context = is_array( $context['active_context'] ?? null ) ? $context['active_context'] : [];

                if ( empty( $known_context['type'] ) ) {
                    $legacy_type = Service_Conversation_Analyzer::recover_type_from_history( $history );
                    if ( null !== $legacy_type ) {
                        $known_context = [ 'type' => $legacy_type, 'known' => $known_context ];
                    }
                }
            } else {
                $memory_status = 'empty';
            }

            $agent_core_on = class_exists( 'SA_Agent_Core' )
                && ( ! array_key_exists( 'agent_core_enabled', $config ) || ! empty( $config['agent_core_enabled'] ) );
            $agent_plan    = null;
            $delivery_mode = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $config ) : 'auto_api';

            // === AGENT CORE: ACTIVE PENDING APPROVAL GATE (Phase 3/4 Permission Guard) ===
            if ( $agent_core_on && ! empty( $identity['sender_hash'] ) && class_exists( 'SA_Agent_Store' ) ) {
                $active_pending = SA_Agent_Store::get_active_pending_action( $identity['sender_hash'] );
                if ( is_array( $active_pending ) ) {
                    $guard_plan = SA_Agent_Core::plan_turn( [
                        'message'            => $message,
                        'interactive_reply_id' => $interactive_reply_id,
                        'sender_hash'        => $identity['sender_hash'],
                        'active_context'     => $active_context,
                        'known_context'      => $known_context,
                        'conversation_state' => $conversation_state,
                        'trace_id'           => $trace_id,
                        'is_group'           => ! empty( $identity['is_group'] ),
                        'allow_llm'          => false,
                    ] );
                    if ( SA_Agent_Core::TOOL_APPROVAL_GUARD === ( $guard_plan['tool'] ?? '' ) ) {
                        $trace_steps[] = 'agent_pending_guard';
                        $handled_pending = apply_filters( 'sa_agent_handle_pending_decision', null, $guard_plan, $request, [
                            'sender'      => $sender,
                            'sender_hash' => $identity['sender_hash'],
                            'is_group'    => ! empty( $identity['is_group'] ),
                            'config'      => $config,
                            'trace_id'    => $trace_id,
                        ] );
                        if ( is_array( $handled_pending ) && ! empty( $handled_pending['reply'] ) ) {
                            SA_Agent_Core::record_decision_safe( $guard_plan, [
                                'provider'           => $identity['provider'] ?? 'whatsapp_cloud',
                                'inbound_message_id' => $inbox_key,
                                'sender_hash'        => $identity['sender_hash'],
                                'delivery_mode'      => $delivery_mode,
                                'request_excerpt'    => $message,
                            ] );
                            $pending_payload = array_merge( [
                                'ok'          => true,
                                'status'      => 'ok',
                                'intent'      => strtoupper( (string) $guard_plan['intent'] ),
                                'products'    => [],
                                'agent_trace' => [
                                    'intent'             => $guard_plan['intent'],
                                    'tool'               => $guard_plan['tool'],
                                    'engine_used'        => $guard_plan['engine_used'],
                                    'fallback_triggered' => false,
                                    'requires_approval'  => true,
                                ],
                            ], $handled_pending );
                            $pending_payload['reply'] = $orchestrator_mode ? '' : self::format_for_whatsapp( (string) $handled_pending['reply'] );
                            if ( $orchestrator_mode ) {
                                $pending_payload['suggested_reply']                = self::format_for_whatsapp( (string) $handled_pending['reply'] );
                                $pending_payload['reply_deferred_to_orchestrator'] = true;
                            }
                            return $finish_complete( $pending_payload, 200 );
                        }
                    }
                }
            }
            // === END AGENT PENDING APPROVAL GATE ===

            // === EARLY MESSAGE PRE-FILTER (INJECTION, SPAM, HANDOFF, GREETINGS & CASUAL CHITCHAT) ===
            if ( class_exists( 'SA_Message_Prefilter' ) ) {
                $wa_greeting_enabled = ! array_key_exists( 'greeting', (array) ( $config['skills'] ?? [] ) )
                    || ! empty( $config['skills']['greeting'] );
                $wa_prefilter = SA_Message_Prefilter::filter( $message, [
                    'channel'                => 'whatsapp',
                    'has_active_prompt'      => ( '' !== $interactive_reply_id || ! empty( $active_context['awaiting_clarification'] ) || ! empty( $conversation_state['pending_action'] ) ),
                    'greeting_skill_enabled' => $wa_greeting_enabled,
                ] );
                $wa_pf_action = (string) ( $wa_prefilter['action'] ?? 'allow' );
                if ( 'allow' !== $wa_pf_action ) {
                    $trace_steps[] = 'prefilter_' . $wa_pf_action;
                    $wa_pf_reply   = (string) ( $wa_prefilter['reply'] ?? '' );
                    if ( 'quick_reply' === $wa_pf_action && 'greeting' === ( $wa_prefilter['reason'] ?? '' ) ) {
                        $tpl_welcome = trim( (string) self::render_template( 'welcome' ) );
                        if ( '' !== $tpl_welcome ) {
                            $wa_pf_reply = $tpl_welcome;
                        }
                    }
                    $formatted_pf = self::format_for_whatsapp( $wa_pf_reply );
                    $is_pf_handoff = ( 'handoff' === $wa_pf_action );
                    if ( $is_pf_handoff && ! empty( $identity['sender_hash'] ) ) {
                        self::mark_sender_handoff_paused( $identity['sender_hash'], 'prefilter_handoff' );
                    }
                    $pf_intent = 'block' === $wa_pf_action
                        ? 'PREFILTER_BLOCKED'
                        : ( $is_pf_handoff ? 'HUMAN_HANDOFF' : 'CHITCHAT' );
                    $pf_payload = [
                        'ok'                   => true,
                        'status'               => 'ok',
                        'reply'                => $orchestrator_mode ? '' : $formatted_pf,
                        'store_name'           => function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '',
                        'intent'               => $pf_intent,
                        'prefilter_reason'     => (string) ( $wa_prefilter['reason'] ?? '' ),
                        'products'             => [],
                        'handoff_triggered'    => $is_pf_handoff,
                        'handoff_pause_active' => $is_pf_handoff,
                    ];
                    if ( $orchestrator_mode ) {
                        $pf_payload['suggested_reply']                = $formatted_pf;
                        $pf_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    return $finish_complete( $pf_payload, 200 );
                }
                if ( '' !== (string) ( $wa_prefilter['clean_message'] ?? '' ) ) {
                    $message = (string) $wa_prefilter['clean_message'];
                }
            }
            // === END EARLY MESSAGE PRE-FILTER ===

            // === CATEGORY INTENT & WOOCOMMERCE TAXONOMY LINK PIPELINE ===
            if ( class_exists( 'SA_Category_Intent_Service' ) && SA_Category_Intent_Service::is_available() ) {
                $effective_config = $config;
                if ( empty( $effective_config['skills'] ) || ! is_array( $effective_config['skills'] ) ) {
                    $effective_config['skills'] = [];
                }
                if ( ! self::global_skill_enabled( 'product_search' ) ) {
                    $effective_config['skills']['product_search'] = 0;
                }

                $cat_result = SA_Category_Intent_Service::process_turn( $message, $active_context, $effective_config );
                if ( is_array( $cat_result ) && ! empty( $cat_result['handled'] ) ) {
                    $raw_reply       = (string) ( $cat_result['reply'] ?? '' );
                    $formatted_reply = self::format_for_whatsapp( $raw_reply );
                    $next_active     = is_array( $cat_result['active_context'] ?? null ) ? $cat_result['active_context'] : $active_context;

                    $cat_question = ( ! empty( $cat_result['clarification_needed'] ) && ! empty( $cat_result['candidates'] ) && class_exists( 'SA_QTM_Channel_Adapter' ) )
                        ? SA_QTM_Channel_Adapter::build_clarification_question_from_candidates( (array) $cat_result['candidates'], $formatted_reply )
                        : null;
                    $cat_interactive = null;
                    if ( is_array( $cat_question ) && class_exists( 'SA_QTM_Channel_Adapter' ) ) {
                        $wa_cat_fmt = SA_QTM_Channel_Adapter::format_question_for_whatsapp( $formatted_reply, $cat_question );
                        $formatted_reply = self::format_for_whatsapp( $wa_cat_fmt['text'] );
                        $cat_interactive = $wa_cat_fmt['whatsapp_interactive'];
                    }

                    if ( $config['memory_minutes'] > 0 ) {
                        $last_ctx_msg_id = is_array( $context ) ? (string) ( $context['last_message_id'] ?? '' ) : '';
                        if ( '' === $inbox_key || $last_ctx_msg_id !== $inbox_key ) {
                            $new_history = $history;
                            $new_history[] = [ 'role' => 'user', 'content' => $message ];
                            $new_history[] = [ 'role' => 'assistant', 'content' => $formatted_reply ];

                            $max_h = absint( $config['max_history'] ?? 4 );
                            if ( count( $new_history ) > $max_h * 2 ) {
                                $new_history = array_slice( $new_history, -( $max_h * 2 ) );
                            }

                            $synced_known = is_array( $next_active['filters'] ?? null ) ? $next_active['filters'] : [];
                            if ( ! empty( $next_active['gender'] ) ) {
                                $synced_known['gender'] = $next_active['gender'];
                            }

                            $new_context = [
                                'history'            => $new_history,
                                'known_context'      => [
                                    'type'  => $next_active['product_type'] ?? null,
                                    'known' => $synced_known,
                                ],
                                'conversation_state' => array_merge( $conversation_state, [
                                    'last_product_ids' => (array) ( $next_active['last_product_ids'] ?? [] ),
                                ] ),
                                'active_context'     => $next_active,
                                'last_message_id'    => $inbox_key,
                            ];
                            set_transient( $cache_key, $new_context, $config['memory_minutes'] * MINUTE_IN_SECONDS );
                        }
                    }

                    $store_name = function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '';
                    $alternatives = (array) ( $cat_result['alternatives'] ?? [] );
                    $cat_handoff_triggered = ! empty( $cat_result['handoff_triggered'] )
                        || ( ! empty( $cat_result['product_not_found'] )
                            && empty( $cat_result['products'] )
                            && empty( $alternatives )
                            && empty( $cat_result['category_url'] ) );
                    if ( $cat_handoff_triggered && ! empty( $identity['sender_hash'] ) ) {
                        self::mark_sender_handoff_paused( $identity['sender_hash'], 'product_not_found_handoff' );
                    }
                    $payload = [
                        'ok'                     => true,
                        'status'                 => 'ok',
                        'reply'                  => $orchestrator_mode ? '' : $formatted_reply,
                        'store_name'             => $store_name,
                        'intent'                 => $cat_result['intent'],
                        'category_id'            => $cat_result['category_id'],
                        'category_name'          => $cat_result['category_name'],
                        'category_url'           => $cat_result['category_url'],
                        'category_image'         => (string) ( $cat_result['category_image'] ?? '' ),
                        'parent_category_id'     => $cat_result['parent_category_id'] ?? null,
                        'parent_category_name'   => $cat_result['parent_category_name'] ?? null,
                        'category_path'          => $cat_result['category_path'] ?? null,
                        'category_level'         => (int) ( $cat_result['category_level'] ?? 0 ),
                        'clarification_needed'   => ! empty( $cat_result['clarification_needed'] ),
                        'question'               => $cat_question,
                        'whatsapp_interactive'   => $cat_interactive,
                        'matched_via_synonym'    => ! empty( $cat_result['matched_via_synonym'] ),
                        'fallback_to_parent'     => ! empty( $cat_result['fallback_to_parent'] ),
                        'product_not_found'      => ! empty( $cat_result['product_not_found'] ),
                        'product_found'          => array_key_exists( 'product_found', $cat_result ) ? $cat_result['product_found'] : null,
                        'product_availability'   => (string) ( $cat_result['product_availability'] ?? '' ),
                        'exact_product_matched'  => ! empty( $cat_result['exact_product_matched'] ),
                        'requested_product'      => (string) ( $cat_result['requested_product'] ?? $cat_result['requested_product_name'] ?? '' ),
                        'requested_product_name' => (string) ( $cat_result['requested_product_name'] ?? '' ),
                        'requested_product_id'   => $cat_result['requested_product_id'] ?? null,
                        'selected_product_id'    => $cat_result['selected_product_id'] ?? null,
                        'category_card'          => $cat_result['category_card'] ?? null,
                        'show_category_card'     => ! empty( $cat_result['show_category_card'] ) || ! empty( $cat_result['category_card'] ),
                        'search_stage'           => (string) ( $cat_result['search_stage'] ?? '' ),
                        'clarifying_question'    => (string) ( $cat_result['clarifying_question'] ?? '' ),
                        'medical_safety_applied' => ! empty( $cat_result['medical_safety_applied'] ),
                        'candidate_categories'   => (array) ( $cat_result['candidates'] ?? [] ),
                        'product_type'           => $cat_result['product_type'],
                        'gender'                 => $cat_result['gender'],
                        'filters'                => $cat_result['filters'],
                        'matches'                => (array) ( $cat_result['matches'] ?? [] ),
                        'alternatives'           => $alternatives,
                        'alternatives_count'     => (int) ( $cat_result['alternatives_count'] ?? count( $alternatives ) ),
                        'recommendation_reason'  => (string) ( $cat_result['recommendation_reason'] ?? '' ),
                        'sort_options'           => (array) ( $cat_result['sort_options'] ?? [ 'relevance', 'price_asc', 'rating_desc', 'sales_desc', 'newest' ] ),
                        'display_options'        => (array) ( $cat_result['display_options'] ?? [ 'cards', 'compact_list', 'text' ] ),
                        'active_sort'            => (string) ( $cat_result['active_sort'] ?? 'relevance' ),
                        'display_mode'           => (string) ( $cat_result['display_mode'] ?? 'cards' ),
                        'context_updated'        => (bool) $cat_result['context_updated'],
                        'active_context'         => $next_active,
                        'products'               => $cat_result['products'] ?? [],
                        'handoff_triggered'      => $cat_handoff_triggered,
                        'handoff_pause_active'   => $cat_handoff_triggered,
                    ];
                    if ( $orchestrator_mode ) {
                        $payload['suggested_reply']                = $formatted_reply;
                        $payload['reply_deferred_to_orchestrator'] = true;
                    }
                    if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
                        $payload = SA_QTM_Channel_Adapter::decorate_payload( $payload, [
                            'request_id'      => $trace_id,
                            'idempotency_key' => $inbox_key,
                            'conversation_id' => SA_QTM_Channel_Adapter::opaque_conversation_id( $sender ),
                            'context_out'     => [
                                'type'  => $next_active['product_type'] ?? null,
                                'known' => is_array( $next_active['filters'] ?? null ) ? $next_active['filters'] : [],
                            ],
                            'state_out'       => $conversation_state,
                            'extra'           => [
                                'category_id'  => $cat_result['category_id'] ?? null,
                                'category_url' => $cat_result['category_url'] ?? null,
                                'question'     => $cat_question,
                            ],
                        ] );
                    }
                    if ( $agent_core_on ) {
                        SA_Agent_Core::record_decision_safe( [
                            'trace_id'           => $trace_id,
                            'intent'             => strtolower( (string) ( $cat_result['intent'] ?? 'category_pipeline' ) ),
                            'tool'               => SA_Agent_Core::TOOL_CATEGORY_PIPELINE,
                            'engine_used'        => 'local_guard',
                            'fallback_triggered' => false,
                            'requires_approval'  => false,
                            'source'             => 'category_pipeline',
                            'confidence'         => 0.95,
                        ], [
                            'provider'           => $identity['provider'] ?? 'whatsapp_cloud',
                            'inbound_message_id' => $inbox_key,
                            'sender_hash'        => $identity['sender_hash'] ?? '',
                            'delivery_mode'      => $delivery_mode,
                            'request_excerpt'    => $message,
                        ] );
                    }
                    return $finish_complete( $payload, 200 );
                }
            }
            // === END CATEGORY INTENT PIPELINE ===

            // === DEICTIC PHOTO PLACEHOLDER & CUSTOMER SERVICE COMPOSER ===
            if ( self::is_deictic_photo_placeholder( $message ) && empty( $active_context['last_product_ids'] ) && empty( $known_context['type'] ) ) {
                $deictic_reply = 'أهلاً بك! يبدو أن الصورة أو تفاصيل المنتج لم تصلني بشكل واضح هنا، هل يمكنك كتابة اسم المنتج أو نوعه وسأبحث لك عنه فوراً؟';
                $deictic_payload = [
                    'ok'                   => true,
                    'status'               => 'ok',
                    'reply'                => $orchestrator_mode ? '' : self::format_for_whatsapp( $deictic_reply ),
                    'intent'               => 'CLARIFICATION',
                    'clarification_needed' => true,
                    'products'             => [],
                ];
                if ( $orchestrator_mode ) {
                    $deictic_payload['suggested_reply']                = self::format_for_whatsapp( $deictic_reply );
                    $deictic_payload['reply_deferred_to_orchestrator'] = true;
                }
                return $finish_complete( $deictic_payload, 200 );
            }

            // Guard conversational non-shopping chatter, delivery addresses, or meta complaints cleanly without product catalog search.
            if ( class_exists( 'SA_Taxonomy_Tree_Resolver' )
                && method_exists( 'SA_Taxonomy_Tree_Resolver', 'is_non_shopping_chatter_or_address' )
                && ( ! class_exists( 'SA_Customer_Service_Composer' ) || ! SA_Customer_Service_Composer::is_service_turn( $message ) )
                && SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( $message ) ) {
                $norm_chatter = SA_Taxonomy_Tree_Resolver::normalize_ar( $message );
                $is_pure_greet = (bool) preg_match( '/^(?:السلام عليكم(?: ورحمه الله(?: وبركاته)?)?|سلام عليكم(?: ورحمه الله(?: وبركاته)?)?|وعليكم السلام|مرحبا|اهلا(?: وسهلا)?|هلا(?: والله)?|صباح الخير|صباح النور|مساء الخير|مساء النور|كيف الحال|كيف حالك|شلونك|الو+|الوه+|سلام|هاي|hello|hi)$/u', $norm_chatter );
                if ( ! $is_pure_greet ) {
                    $team_label = self::get_store_team_label();
                    $is_polite_ack = (bool) preg_match( '/^(?:طيب|تمام|ماشي|اوكيه?|سابر|حاضر|ابشر|شكرا+|مشكور|ممتاز|يعطيك العافيه|الله يسلمك|تسلم|حياك)(?:\s+(?:طيب|تمام|شكرا+|مشكور|اخي|اختي|والله))*$/u', $norm_chatter );
                    $is_delivery_addr = (bool) preg_match( '/(?:علي هذا العنوان|على هذا العنوان|شارع|حاره|جوار|حزيز|اربعون|شملان|خولان|السبعين|الستين|الزبيري|حده|التحرير)/u', $norm_chatter );
                    $chatter_handoff = ! $is_polite_ack;
                    if ( $is_polite_ack ) {
                        $chatter_reply = 'حياك الله، يسعدنا خدمتك في أي وقت 🌸';
                    } elseif ( $is_delivery_addr ) {
                        $chatter_reply = "أهلاً بك، تم استلام تفاصيل العنوان وسيتواصل معك {$team_label} لتأكيد التوصيل في أقرب وقت.";
                    } else {
                        $chatter_reply = "أهلاً بك، وصلت رسالتك وسيتابعها {$team_label} ويرد عليك بكل سرور في أقرب وقت.";
                    }
                    if ( $chatter_handoff && ! empty( $identity['sender_hash'] ) ) {
                        self::mark_sender_handoff_paused( $identity['sender_hash'], $is_delivery_addr ? 'delivery_address_handoff' : 'chatter_handoff' );
                    }
                    $chatter_payload = [
                        'ok'                   => true,
                        'status'               => 'ok',
                        'reply'                => $orchestrator_mode ? '' : self::format_for_whatsapp( $chatter_reply ),
                        'store_name'           => function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '',
                        'intent'               => $chatter_handoff ? 'HUMAN_HANDOFF' : 'POLITE_ACK',
                        'products'             => [],
                        'handoff_triggered'    => $chatter_handoff,
                        'handoff_pause_active' => $chatter_handoff,
                    ];
                    if ( $orchestrator_mode ) {
                        $chatter_payload['suggested_reply']                = self::format_for_whatsapp( $chatter_reply );
                        $chatter_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    return $finish_complete( $chatter_payload, 200 );
                }
            }

            if ( class_exists( 'SA_Customer_Service_Composer' )
                && method_exists( 'SA_Customer_Service_Composer', 'is_service_turn' )
                && SA_Customer_Service_Composer::is_service_turn( $message ) ) {
                $cs_res = SA_Customer_Service_Composer::compose( $message, $history, [], '', [] );
                $cs_reply = trim( (string) ( $cs_res['reply'] ?? '' ) );
                if ( '' !== $cs_reply && 'engine' !== ( $cs_res['path'] ?? 'engine' ) ) {
                    $cs_handoff = in_array( ( $cs_res['path'] ?? '' ), [ 'handoff_guidance', 'fallback' ], true );
                    if ( $cs_handoff && ! empty( $identity['sender_hash'] ) ) {
                        self::mark_sender_handoff_paused( $identity['sender_hash'], 'customer_service_handoff' );
                    }
                    $formatted_cs = self::format_for_whatsapp( $cs_reply );
                    $cs_payload = [
                        'ok'                   => true,
                        'status'               => 'ok',
                        'reply'                => $orchestrator_mode ? '' : $formatted_cs,
                        'intent'               => 'CUSTOMER_SERVICE',
                        'products'             => [],
                        'handoff_triggered'    => $cs_handoff,
                        'handoff_pause_active' => $cs_handoff,
                    ];
                    if ( $orchestrator_mode ) {
                        $cs_payload['suggested_reply']                = $formatted_cs;
                        $cs_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    if ( $agent_core_on ) {
                        SA_Agent_Core::record_decision_safe( [
                            'trace_id'           => $trace_id,
                            'intent'             => SA_Agent_Core::INTENT_CUSTOMER_SERVICE,
                            'tool'               => SA_Agent_Core::TOOL_CUSTOMER_SERVICE,
                            'engine_used'        => 'customer_service_composer',
                            'fallback_triggered' => ! empty( $cs_res['provider_error'] ),
                            'requires_approval'  => false,
                            'source'             => (string) ( $cs_res['path'] ?? 'customer_service' ),
                            'confidence'         => 0.92,
                        ], [
                            'provider'           => $identity['provider'] ?? 'whatsapp_cloud',
                            'inbound_message_id' => $inbox_key,
                            'sender_hash'        => $identity['sender_hash'] ?? '',
                            'delivery_mode'      => $delivery_mode,
                            'request_excerpt'    => $message,
                        ] );
                    }
                    return $finish_complete( $cs_payload, 200 );
                }
            }
            // === END DEICTIC & CS COMPOSER ===

            $trace_steps[] = 'intent_analyzed';
            $trace_stage = 'intent_analyzed';
            if ( class_exists( 'SA_QTM_Channel_Adapter' ) && empty( $known_context['session_id'] ) ) {
                $known_context['session_id'] = SA_QTM_Channel_Adapter::opaque_conversation_id( $sender );
            }
            $gemini_calls_before = ( class_exists( 'Core_Gemini' ) && method_exists( 'Core_Gemini', 'get_call_counter' ) )
                ? Core_Gemini::get_call_counter()
                : 0;
            $analysis = Service_Conversation_Analyzer::analyze( $message, $history, $known_context, $conversation_state );
            $gemini_exhausted_in_analyzer = false;
            if ( class_exists( 'Core_Gemini' ) && method_exists( 'Core_Gemini', 'get_call_counter' ) && Core_Gemini::get_call_counter() > $gemini_calls_before ) {
                $gem_trace = Core_Gemini::get_last_trace();
                $gem_err   = (string) ( $gem_trace['error_code'] ?? '' );
                if ( in_array( $gem_err, [ 'all_providers_failed', 'auth_error', 'bad_request', 'budget_exceeded' ], true ) ) {
                    $gemini_exhausted_in_analyzer = true;
                }
            }

            if ( ! empty( $analysis['error'] ) ) {
                $err_reply = self::format_for_whatsapp( self::render_template( 'service_error', [], 'عذراً، أواجه ضغطاً في الخدمة حالياً. حاول مرة أخرى بعد قليل.' ) );
                $err_payload = [
                    'ok'         => false,
                    'status'     => 'error',
                    'error_code' => 'sa_analyzer_temporary_error',
                    'error'      => $err_reply,
                    'reply'      => $orchestrator_mode ? '' : $err_reply,
                ];
                if ( $orchestrator_mode ) {
                    $err_payload['suggested_reply']                = $err_reply;
                    $err_payload['reply_deferred_to_orchestrator'] = true;
                }
                return $finish_fail( 'RETRYABLE', 'analyzer_temporary_error', $err_payload, 503, [ 'Retry-After' => 10 ] );
            }

            $action = $analysis['action'] ?? 'chitchat';
            $message_lc = function_exists( 'mb_strtolower' ) ? mb_strtolower( $message, 'UTF-8' ) : strtolower( $message );
            $asks_offers = (bool) (
                preg_match( '/(عروض|خصومات|تخفيضات|التخفيض|الخصم|فيه خصم|عندكم خصم|عرض خاص|sale|discount|offer)/iu', $message_lc )
                || preg_match( '/(?:^|\s)(?:ال)?عرض(?:\s|[؟?!.,]|$)/iu', $message_lc )
            );
            if ( $asks_offers ) $action = 'offers';
            $reply = '';
            $legacy_products = [];
            $legacy_intent = $action;
            $legacy_ok = true;
            $legacy_status = 'ok';
            $legacy_error_code = '';
            $legacy_error = '';
            $wa_question = null;
            $wa_interactive = null;
            $agent_handled = false;
            $agent_search_meta = null;
            $handoff_triggered = false;

            // === AGENT CORE HYBRID ROUTING FOR OPEN-ENDED / COMPLEX INTENTS ===
            if ( $agent_core_on && ( 'chitchat' === $action || ( 'search' === $action && empty( $analysis['type'] ) ) ) ) {
                $agent_plan = SA_Agent_Core::plan_turn( [
                    'message'            => $message,
                    'interactive_reply_id' => $interactive_reply_id,
                    'sender_hash'        => $identity['sender_hash'] ?? '',
                    'history'            => $history,
                    'known_context'      => $known_context,
                    'active_context'     => $active_context,
                    'conversation_state' => $conversation_state,
                    'trace_id'           => $trace_id,
                    'is_group'           => ! empty( $identity['is_group'] ),
                    'allow_llm'          => ! $gemini_exhausted_in_analyzer,
                ] );
                $trace_steps[] = 'agent_core_' . $agent_plan['tool'];

                if ( SA_Agent_Core::TOOL_OFFERS === $agent_plan['tool'] ) {
                    $action = 'offers';
                } elseif ( SA_Agent_Core::TOOL_COMPARE_PRODUCTS === $agent_plan['tool'] ) {
                    $last_ids = array_values( array_filter( array_map( 'absint', array_merge(
                        (array) ( $active_context['last_product_ids'] ?? [] ),
                        (array) ( $conversation_state['last_product_ids'] ?? [] )
                    ) ) ) );
                    $compared = self::load_products_by_ids( array_slice( array_unique( $last_ids ), 0, 3 ) );
                    if ( count( $compared ) < 2 && '' !== (string) $agent_plan['search_query'] ) {
                        $compared = self::search_catalog_by_keyword( $agent_plan['search_query'], (array) ( $agent_plan['attributes'] ?? [] ), 3 );
                    }
                    $reply           = SA_Agent_Core::build_product_comparison_reply( $compared );
                    $legacy_products = $compared;
                    $legacy_intent   = 'PRODUCT_COMPARE';
                    $agent_handled   = true;
                } elseif ( SA_Agent_Core::TOOL_CUSTOMER_SERVICE === $agent_plan['tool'] && class_exists( 'SA_Customer_Service_Composer' ) ) {
                    $cs_res        = SA_Customer_Service_Composer::compose( $message, $history, [ 'force_service' => true ], '', [] );
                    $reply         = (string) ( $cs_res['reply'] ?? '' );
                    $legacy_intent = 'CUSTOMER_SERVICE';
                    $agent_handled = ( '' !== trim( $reply ) );
                    if ( SA_Agent_Core::INTENT_HANDOFF === ( $agent_plan['intent'] ?? '' ) || in_array( ( $cs_res['path'] ?? '' ), [ 'handoff_guidance', 'fallback' ], true ) ) {
                        $handoff_triggered = true;
                    }
                } elseif ( in_array( $agent_plan['tool'], [ SA_Agent_Core::TOOL_CART, SA_Agent_Core::TOOL_ORDER ], true ) ) {
                    $sensitive_res = apply_filters( 'sa_agent_handle_sensitive_tool', null, $agent_plan, $request, [
                        'sender'             => $sender,
                        'sender_hash'        => $identity['sender_hash'] ?? '',
                        'is_group'           => ! empty( $identity['is_group'] ),
                        'active_context'     => $active_context,
                        'conversation_state' => $conversation_state,
                        'config'             => $config,
                    ] );
                    if ( is_array( $sensitive_res ) && ! empty( $sensitive_res['reply'] ) ) {
                        $reply           = (string) $sensitive_res['reply'];
                        $legacy_products = is_array( $sensitive_res['products'] ?? null ) ? $sensitive_res['products'] : [];
                        $legacy_intent   = strtoupper( (string) $agent_plan['intent'] );
                        if ( ! empty( $sensitive_res['whatsapp_interactive'] ) ) {
                            $wa_interactive = $sensitive_res['whatsapp_interactive'];
                        }
                        $agent_handled = true;
                    } else {
                        $reply = '' !== $agent_plan['safe_reply']
                            ? $agent_plan['safe_reply']
                            : ( SA_Agent_Core::TOOL_ORDER === $agent_plan['tool']
                                ? 'للاستعلام عن حالة طلبك وحماية بياناتك، يرجى أولاً ربط حسابك عبر إرسال: اربط حسابي ثم رقم جوالك.'
                                : 'لحماية سلة مشترياتك وتأكيد الطلب، يرجى تحديد اسم المنتج أو اختياره وسأطلب تأكيدك قبل الإضافة.' );
                        $legacy_intent = strtoupper( (string) $agent_plan['intent'] );
                        $agent_handled = true;
                    }
                } elseif ( in_array( $agent_plan['tool'], [ SA_Agent_Core::TOOL_SMART_SEARCH, SA_Agent_Core::TOOL_CATEGORY_PIPELINE ], true ) ) {
                    $unified_res = null;
                    if ( class_exists( 'SA_Unified_Product_Search' ) ) {
                        $need_input = ! empty( $agent_plan['need_profile'] ) && is_array( $agent_plan['need_profile'] )
                            ? $agent_plan['need_profile']
                            : $message;
                        $unified_res = SA_Unified_Product_Search::search( $need_input, $active_context, $config );
                    }
                    if ( is_array( $unified_res ) && ! empty( $unified_res['handled'] ) ) {
                        $reply             = (string) ( $unified_res['reply'] ?? '' );
                        $legacy_products   = (array) ( $unified_res['products'] ?? [] );
                        $legacy_intent     = (string) ( $unified_res['intent'] ?? 'PRODUCT_SEARCH' );
                        if ( is_array( $unified_res['active_context'] ?? null ) ) {
                            $active_context = $unified_res['active_context'];
                        }
                        $agent_search_meta = $unified_res;
                        $agent_handled     = true;
                    } else {
                        $q_term = trim( (string) ( $agent_plan['search_query'] ?: $message ) );
                        $attrs  = is_array( $agent_plan['attributes'] ?? null ) ? $agent_plan['attributes'] : [];
                        if ( ! isset( $attrs['budget_max'] ) || null === $attrs['budget_max'] ) {
                            $attrs['budget_max'] = SA_Agent_Core::extract_budget_max( $message );
                        }
                        $found = self::search_catalog_by_keyword( $q_term, $attrs, 3 );
                        if ( ! empty( $found ) ) {
                            $legacy_products = $found;
                            $legacy_intent   = 'PRODUCT_SEARCH';
                            $lines           = [ self::render_template( 'products_intro', [], 'وجدت لك هذه المنتجات:' ) ];
                            foreach ( $found as $idx => $p ) {
                                $line = '• ' . ( $p['name'] ?? 'منتج' );
                                if ( '' !== (string) ( $p['price'] ?? '' ) ) {
                                    $line .= ' — ' . $p['price'];
                                }
                                if ( 'single_link' === $config['reply_mode'] && 0 === $idx && ! empty( $p['url'] ) ) {
                                    $line .= "\n\n " . $p['url'] . " \n";
                                } elseif ( 'multi_link' === $config['reply_mode'] && ! empty( $p['url'] ) ) {
                                    $line .= "\n " . $p['url'];
                                }
                                $lines[] = $line;
                            }
                            $lines[]       = self::render_template( 'products_outro', [], 'هل تريد تفاصيل أكثر أو مقارنة بينها؟' );
                            $reply         = implode( "\n", $lines );
                            $agent_handled = true;
                        } else {
                            $legacy_intent = 'PRODUCT_SEARCH';
                            $team_label    = self::get_store_team_label();
                            if ( ! empty( $attrs['budget_max'] ) ) {
                                $reply = 'أهلاً بك، بحثنا في المتجر ضمن ميزانية (' . (float) $attrs['budget_max'] . ") ولم نجد خياراً مطابقاً حالياً. سيتحقق {$team_label} من الخيارات القريبة ويرد عليك في أقرب وقت.";
                            } else {
                                $reply = self::render_template( 'no_products', [], "أهلاً بك، بحثنا عن طلبك ولم نجد له نتيجة مطابقة في المتجر حالياً. سيتحقق {$team_label} من توفره ويرد عليك في أقرب وقت." );
                            }
                            $handoff_triggered = true;
                            $agent_handled = true;
                        }
                    }
                } elseif ( SA_Agent_Core::TOOL_NONE === $agent_plan['tool'] && '' !== $agent_plan['safe_reply'] ) {
                    $reply         = $agent_plan['safe_reply'];
                    $legacy_intent = strtoupper( (string) $agent_plan['intent'] );
                    $agent_handled = true;
                }
            }

            if ( $agent_handled ) {
                // Already handled by Agent Core; skip legacy switch below.
            } elseif ( 'offers' === $action ) {
                $legacy_intent = 'OFFERS';
                if ( empty( $config['skills']['offers'] ) || ! self::global_skill_enabled( 'offers_discounts' ) ) {
                    $reply = self::render_template( 'offers_disabled', [], 'العروض والخصومات غير متاحة حالياً.' );
                    $legacy_ok = false;
                    $legacy_status = 'disabled';
                    $legacy_error_code = 'sa_offers_disabled';
                    $legacy_error = $reply;
                } elseif ( ! function_exists( 'wc_get_products' ) ) {
                    $reply = 'تعذر الوصول إلى عروض المتجر حالياً.';
                    $err_payload = [
                        'ok'         => false,
                        'status'     => 'error',
                        'error_code' => 'sa_woocommerce_unavailable',
                        'error'      => $reply,
                        'reply'      => $orchestrator_mode ? '' : $reply,
                    ];
                    if ( $orchestrator_mode ) {
                        $err_payload['suggested_reply']                = $reply;
                        $err_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    return $finish_fail( 'RETRYABLE', 'woocommerce_unavailable', $err_payload, 503, [ 'Retry-After' => 15 ] );
                } else {
                    $sale_products = wc_get_products( [ 'status' => 'publish', 'limit' => 3, 'return' => 'objects', 'on_sale' => true, 'stock_status' => 'instock', 'orderby' => 'date', 'order' => 'DESC' ] );
                    $lines = [];
                    foreach ( (array) $sale_products as $product ) {
                        if ( ! $product || ! $product->is_visible() || ! $product->is_purchasable() || ! $product->is_in_stock() || ! $product->is_on_sale() ) continue;
                        $pid = (int) $product->get_id();
                        $card = self::normalize_wc_product_card( $product );
                        $p_name = $card['name'];
                        $p_price = $card['price'];
                        $url = $card['url'];
                        $legacy_products[] = $card;
                        $line = '• ' . $p_name . ' — ' . $p_price;
                        if ( 'single_link' === $config['reply_mode'] && empty( $lines ) && $url ) $line .= "\n" . $url;
                        elseif ( 'multi_link' === $config['reply_mode'] && $url ) $line .= "\n" . $url;
                        $lines[] = $line;
                    }
                    $reply = $lines
                        ? self::render_template( 'offers_intro', [], 'هذه بعض العروض المتاحة حالياً:' ) . "\n" . implode( "\n\n", $lines )
                        : self::render_template( 'no_offers', [], 'لا توجد منتجات عليها عروض ومتاحة للشراء حالياً.' );
                }
            } elseif ( 'chitchat' === $action || 'refuse' === $action ) {
                if ( empty( $config['skills']['greeting'] ) ) {
                    $err_reply = self::format_for_whatsapp( self::render_template( 'service_error', [], 'عذراً، خدمة التحية غير متاحة حالياً.' ) );
                    $err_payload = [
                        'ok'         => false,
                        'status'     => 'error',
                        'error_code' => 'sa_greeting_skill_disabled',
                        'error'      => $err_reply,
                        'reply'      => $orchestrator_mode ? '' : $err_reply,
                    ];
                    if ( $orchestrator_mode ) {
                        $err_payload['suggested_reply']                = $err_reply;
                        $err_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    return $finish_fail( 'RETRYABLE', 'greeting_skill_disabled', $err_payload, 503, [ 'Retry-After' => 15 ] );
                }
                $reply = $analysis['reply_text'] ?: 'كيف يمكنني مساعدتك؟';
                if ( 'chitchat' === $action ) {
                    $is_greeting_msg = (bool) preg_match( '/^(?:السلام\s*عليكم|وعليكم\s*السلام|اهلا|مرحبا|هلا|هاي|صباح\s*الخير|مساء\s*الخير|كيف\s*الحال|hi|hello)/iu', trim( (string) $message ) );
                    if ( ! $orchestrator_mode && $is_greeting_msg ) {
                        $welcome = trim( (string) self::render_template( 'welcome' ) );
                        if ( '' !== $welcome ) {
                            $reply = $welcome . "\n" . $reply;
                        }
                    }
                } else {
                    $legacy_ok = false;
                    $legacy_status = 'refused';
                    $legacy_error_code = 'sa_request_refused';
                    $legacy_error = $reply;
                }
            } elseif ( 'ask' === $action ) {
                $reply = $analysis['question_text'] ?: self::render_template( 'ask_clarification', [], 'هل يمكنك توضيح طلبك؟' );
                if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
                    $wa_question = SA_QTM_Channel_Adapter::build_question_payload( $analysis['question_meta'] ?? [], $reply );
                    $wa_q_fmt = SA_QTM_Channel_Adapter::format_question_for_whatsapp( $reply, $wa_question );
                    $reply = $wa_q_fmt['text'];
                    $wa_interactive = $wa_q_fmt['whatsapp_interactive'];
                }
            } else {
                $legacy_intent = 'PRODUCT_SEARCH';
                if ( empty( $config['skills']['product_search'] ) || ! self::global_skill_enabled( 'product_search' ) ) {
                    $disabled_reply = self::format_for_whatsapp( self::render_template( 'search_disabled', [], 'البحث غير متاح حالياً.' ) );
                    $disabled_payload = [
                        'ok'         => false,
                        'status'     => 'disabled',
                        'error_code' => 'sa_search_disabled',
                        'error'      => $disabled_reply,
                        'reply'      => $orchestrator_mode ? '' : $disabled_reply,
                    ];
                    if ( $orchestrator_mode ) {
                        $disabled_payload['suggested_reply']                = $disabled_reply;
                        $disabled_payload['reply_deferred_to_orchestrator'] = true;
                    }
                    return $finish_complete( $disabled_payload, 200 );
                }

                $type     = $analysis['type'] ?? ( $known_context['type'] ?? null );
                $known    = is_array( $analysis['known'] ?? null ) ? $analysis['known'] : [];
                $msg_norm = self::normalize_search_blob( $message );

                if ( self::blob_contains_term( $msg_norm, 'عطر' ) ) { $type = 'عطر'; }
                elseif ( self::blob_contains_term( $msg_norm, 'حذاء' ) ) { $type = 'حذاء'; }
                elseif ( self::blob_contains_term( $msg_norm, 'ساعه' ) ) { $type = 'ساعة'; }

                if ( null === $type && empty( $known['name_contains'] ) ) {
                    $reply = self::render_template( 'ask_clarification', [], 'ماذا تبحث عنه؟' );
                } elseif ( ! class_exists( 'Service_Smart_Search' ) ) {
                    $reply = self::render_template( 'search_disabled', [], 'البحث غير متاح.' );
                    $legacy_ok = false;
                    $legacy_status = 'disabled';
                    $legacy_error_code = 'sa_search_unavailable';
                    $legacy_error = $reply;
                } else {
                    $products = null === $type
                        ? Service_Smart_Search::find_by_name_contains( $known['name_contains'], 5, $known )
                        : Service_Smart_Search::find( $type, $known, $message, 5 );

                    if ( empty( $products ) ) {
                        $team_label = self::get_store_team_label();
                        $reply = self::render_template( 'no_products', [], "أهلاً بك، لم نجد منتجات مطابقة لطلبك حالياً في قوائمنا، وسيتحقق {$team_label} من توفره ويرد عليك في أقرب وقت." );
                        $handoff_triggered = true;
                    } else {
                        $listed = array_slice( $products, 0, 3 );
                        $legacy_products = $listed;
                        $lines  = [ self::render_template( 'products_intro', [], 'وجدت لك:' ) ];
                        $first  = true;

                        foreach ( $listed as $p ) {
                            $name  = $p['name'] ?? 'منتج';
                            $price = $p['price'] ?? '';
                            $raw_url = $p['url'] ?? '';
                            $safe_url = esc_url_raw( rawurldecode( $raw_url ) );

                            $line = '• ' . $name;
                            if ( '' !== $price ) $line .= ' — ' . $price;

                            if ( 'single_link' === $config['reply_mode'] ) {
                                if ( $first && '' !== $safe_url ) {
                                    $line .= "\n\n " . $safe_url . " \n";
                                    $first = false;
                                }
                            } elseif ( 'multi_link' === $config['reply_mode'] ) {
                                if ( '' !== $safe_url ) $line .= "\n " . $safe_url;
                            }
                            $lines[] = $line;
                        }
                        $lines[] = self::render_template( 'products_outro', [], 'هل تريد تفاصيل أكثر؟' );
                        $reply = implode( "\n", $lines );
                    }
                }
            }

            if ( '' === trim( (string) $reply ) ) {
                $reply = 'كيف يمكنني مساعدتك اليوم؟';
            }

            if ( $config['memory_minutes'] > 0 ) {
                $last_ctx_msg_id = is_array( $context ) ? (string) ( $context['last_message_id'] ?? '' ) : '';
                if ( '' === $inbox_key || $last_ctx_msg_id !== $inbox_key ) {
                    $new_history = $history;
                    $new_history[] = [ 'role' => 'user', 'content' => $message ];
                    $new_history[] = [ 'role' => 'assistant', 'content' => $reply ];

                    $max_h = absint( $config['max_history'] ?? 4 );
                    if ( count( $new_history ) > $max_h * 2 ) {
                        $new_history = array_slice( $new_history, -( $max_h * 2 ) );
                    }

                    $memory_type = $analysis['type'] ?? ( $known_context['type'] ?? null );
                    $memory_known = is_array( $analysis['known'] ?? null ) ? $analysis['known'] : [];
                    if ( null !== $memory_type && [] === $memory_known && is_array( $known_context['known'] ?? null ) ) {
                        $memory_known = $known_context['known'];
                    }
                    $new_context = [
                        'history'            => $new_history,
                        'known_context'      => [ 'type' => $memory_type, 'known' => $memory_known ],
                        'conversation_state' => $analysis['conversation_state'] ?? $conversation_state,
                        'active_context'     => $active_context,
                        'last_message_id'    => $inbox_key,
                    ];
                    set_transient( $cache_key, $new_context, $config['memory_minutes'] * MINUTE_IN_SECONDS );
                }
            }

            if ( is_array( $agent_search_meta ) && empty( $legacy_products ) && empty( $agent_search_meta['category_url'] ) && empty( $agent_search_meta['clarifying_question'] ) ) {
                $handoff_triggered = true;
            }
            if ( $handoff_triggered && ! empty( $identity['sender_hash'] ) ) {
                self::mark_sender_handoff_paused( $identity['sender_hash'], 'no_answer_handoff' );
            }

            $card_tpl = ( class_exists( 'SA_Customer_Service_Settings' ) && method_exists( 'SA_Customer_Service_Settings', 'get_card_template_config' ) )
                ? SA_Customer_Service_Settings::get_card_template_config()
                : [];
            if ( ! empty( $card_tpl ) && class_exists( 'SA_Customer_Service_Settings' ) && method_exists( 'SA_Customer_Service_Settings', 'apply_card_template_to_products' ) ) {
                $legacy_products = SA_Customer_Service_Settings::apply_card_template_to_products( (array) $legacy_products, $card_tpl );
            }

            $store_name = function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '';
            $final_reply = self::format_for_whatsapp( $reply );
            $final_payload = [
                'ok'                   => $legacy_ok,
                'status'               => $legacy_status,
                'reply'                => $orchestrator_mode ? '' : $final_reply,
                'store_name'           => $store_name,
                'intent'               => $legacy_intent,
                'products'             => $legacy_products,
                'card_template'        => $card_tpl,
                'handoff_triggered'    => $handoff_triggered,
                'handoff_pause_active' => $handoff_triggered,
            ];
            if ( is_array( $agent_search_meta ) ) {
                $raw_cat_card = $agent_search_meta['category_card'] ?? null;
                $show_cat_tpl = empty( $card_tpl ) || ! empty( $card_tpl['show_category_card'] );
                if ( ! $show_cat_tpl ) {
                    $raw_cat_card = null;
                } elseif ( is_array( $raw_cat_card ) ) {
                    if ( isset( $card_tpl['show_category_image'] ) && empty( $card_tpl['show_category_image'] ) ) {
                        $raw_cat_card['image'] = '';
                    }
                    if ( isset( $card_tpl['show_category_count'] ) && empty( $card_tpl['show_category_count'] ) ) {
                        unset( $raw_cat_card['product_count'] );
                    }
                    if ( ! empty( $card_tpl['category_cta_label'] ) ) {
                        $raw_cat_card['cta_label'] = sanitize_text_field( (string) $card_tpl['category_cta_label'] );
                    }
                }
                $alts = ( ! empty( $card_tpl ) && class_exists( 'SA_Customer_Service_Settings' ) && method_exists( 'SA_Customer_Service_Settings', 'apply_card_template_to_products' ) )
                    ? SA_Customer_Service_Settings::apply_card_template_to_products( (array) ( $agent_search_meta['alternatives'] ?? [] ), $card_tpl )
                    : (array) ( $agent_search_meta['alternatives'] ?? [] );
                $final_payload['category_card']          = $raw_cat_card;
                $final_payload['show_category_card']     = null !== $raw_cat_card && ! empty( $agent_search_meta['show_category_card'] );
                $final_payload['category_id']            = $agent_search_meta['category_id'] ?? null;
                $final_payload['category_name']          = $agent_search_meta['category_name'] ?? null;
                $final_payload['category_url']           = $agent_search_meta['category_url'] ?? null;
                $final_payload['category_image']         = ( ! empty( $card_tpl ) && empty( $card_tpl['show_category_image'] ) ) ? '' : (string) ( $agent_search_meta['category_image'] ?? '' );
                $final_payload['search_stage']           = (string) ( $agent_search_meta['search_stage'] ?? '' );
                $final_payload['clarifying_question']    = (string) ( $agent_search_meta['clarifying_question'] ?? '' );
                $final_payload['medical_safety_applied'] = ! empty( $agent_search_meta['medical_safety_applied'] );
                $final_payload['matches']                = (array) ( $agent_search_meta['matches'] ?? [] );
                $final_payload['alternatives']           = $alts;
                $final_payload['alternatives_count']     = (int) ( $agent_search_meta['alternatives_count'] ?? count( $alts ) );
                $final_payload['active_context']         = $active_context;
            }
            if ( null !== $wa_question ) {
                $final_payload['question'] = $wa_question;
            }
            if ( null !== $wa_interactive ) {
                $final_payload['whatsapp_interactive'] = $wa_interactive;
            }
            if ( '' !== $legacy_error_code ) {
                $final_payload['error_code'] = $legacy_error_code;
            }
            if ( '' !== $legacy_error ) {
                $final_payload['error'] = self::format_for_whatsapp( $legacy_error );
            }
            if ( $orchestrator_mode ) {
                $final_payload['suggested_reply']                = $final_reply;
                $final_payload['reply_deferred_to_orchestrator'] = true;
            }
            if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
                $memory_type  = $analysis['type'] ?? ( $known_context['type'] ?? null );
                $memory_known = is_array( $analysis['known'] ?? null ) ? $analysis['known'] : ( is_array( $known_context['known'] ?? null ) ? $known_context['known'] : [] );
                $final_payload = SA_QTM_Channel_Adapter::decorate_payload( $final_payload, [
                    'request_id'      => $trace_id,
                    'idempotency_key' => $inbox_key,
                    'conversation_id' => SA_QTM_Channel_Adapter::opaque_conversation_id( $sender ),
                    'context_out'     => [ 'type' => $memory_type, 'known' => $memory_known ],
                    'state_out'       => $analysis['conversation_state'] ?? $conversation_state,
                    'extra'           => [
                        'question'        => $wa_question,
                        'question_meta'   => $analysis['question_meta'] ?? null,
                        'question_source' => $analysis['question_source'] ?? null,
                        'memory'          => $analysis['memory'] ?? [],
                        'sort_override'   => $analysis['sort_override'] ?? '',
                    ],
                ] );
            }
            if ( is_array( $agent_plan ) ) {
                $final_payload['agent_trace'] = [
                    'intent'             => $agent_plan['intent'],
                    'tool'               => $agent_plan['tool'],
                    'engine_used'        => $agent_plan['engine_used'],
                    'fallback_triggered' => ! empty( $agent_plan['fallback_triggered'] ),
                    'requires_approval'  => ! empty( $agent_plan['requires_approval'] ),
                ];
            }
            if ( $agent_core_on ) {
                $gem_trace  = ( class_exists( 'Core_Gemini' ) && method_exists( 'Core_Gemini', 'get_last_trace' ) )
                    ? Core_Gemini::get_last_trace()
                    : [];
                $audit_plan = is_array( $agent_plan ) ? $agent_plan : [
                    'trace_id'           => $trace_id,
                    'intent'             => strtolower( (string) $legacy_intent ),
                    'tool'               => 'offers' === $action ? SA_Agent_Core::TOOL_OFFERS : SA_Agent_Core::TOOL_SMART_SEARCH,
                    'engine_used'        => (string) ( $gem_trace['engine'] ?? 'local_guard' ),
                    'fallback_triggered' => ! empty( $gem_trace['fallback_triggered'] ),
                    'requires_approval'  => false,
                    'source'             => 'conversation_analyzer',
                    'confidence'         => 0.85,
                ];
                SA_Agent_Core::record_decision_safe( $audit_plan, [
                    'provider'           => $identity['provider'] ?? 'whatsapp_cloud',
                    'inbound_message_id' => $inbox_key,
                    'sender_hash'        => $identity['sender_hash'] ?? '',
                    'delivery_mode'      => $delivery_mode,
                    'outcome'            => $legacy_ok ? 'SUCCESS' : 'FAILED',
                    'request_excerpt'    => $message,
                ] );
            }
            return $finish_complete( $final_payload, 200 );
        } catch ( Throwable $e ) {
            error_log( '[Smart Advisor] WhatsApp reply error: ' . $e->getMessage() );
            $catch_reply = 'حدث خطأ مؤقت أثناء معالجة الرسالة.';
            $catch_payload = [
                'ok'         => false,
                'status'     => 'error',
                'error_code' => 'sa_internal_temporary_error',
                'error'      => $catch_reply,
                'reply'      => $orchestrator_mode ? '' : $catch_reply,
            ];
            if ( $orchestrator_mode ) {
                $catch_payload['suggested_reply']                = $catch_reply;
                $catch_payload['reply_deferred_to_orchestrator'] = true;
            }
            return $finish_fail( 'RETRYABLE', $e->getMessage(), $catch_payload, 503, [ 'Retry-After' => 10 ] );
        }
    }

    private static function is_orchestrator_mode( $request ) {
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
            return false;
        }
        $orch = $request->get_param( 'orchestrator' );
        $suppress = $request->get_param( 'suppress_reply' );
        $compose_mode = strtolower( trim( (string) $request->get_param( 'compose_mode' ) ) );
        $reply_owner  = strtolower( trim( (string) $request->get_param( 'reply_owner' ) ) );
        $header_owner = method_exists( $request, 'get_header' ) ? strtolower( trim( (string) $request->get_header( 'X-SA-Reply-Owner' ) ) ) : '';

        return ! empty( $orch )
            || ( null !== $suppress && filter_var( $suppress, FILTER_VALIDATE_BOOLEAN ) )
            || 'structured_only' === $compose_mode
            || 'automate_ai' === $reply_owner
            || 'automate_ai' === $header_owner;
    }

    private static function strip_facebook_page_sender_prefix( $message, $request = null ) {
        $text = trim( (string) $message );
        $text = preg_replace( '/[\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', $text );
        $text = trim( (string) $text );
        if ( '' === $text ) {
            return '';
        }
        $pkg = '';
        if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
            $pkg = strtolower( trim( (string) ( $request->get_param( 'package_name' ) ?: $request->get_param( 'app_package' ) ?: $request->get_param( 'channel' ) ?: '' ) ) );
        }
        if ( preg_match( '/^\s*([^\n:]{2,42})\s*:\s+(.+)$/su', $text, $m ) ) {
            $prefix = trim( $m[1] );
            $body   = trim( $m[2] );
            if ( '' === $body ) {
                return $text;
            }
            $is_fb = ( false !== strpos( $pkg, 'facebook' ) || false !== strpos( $pkg, 'pages' ) );
            $is_field_label = (bool) preg_match( '/^(?:السعر|سعر|مقاس|المقاس|الطلب|طلب|عنوان|العنوان|ملاحظة|ملاحظه|لون|اللون|منتج|المنتج|رقم|بريد|هاتف|اسم|كمية|الكمية)$/iu', $prefix );
            $is_latin_name = (bool) preg_match( '/^[A-Za-z][A-Za-z0-9._\-\s]{1,40}$/', $prefix );
            $is_multi_word = count( preg_split( '/\s+/u', $prefix, -1, PREG_SPLIT_NO_EMPTY ) ) >= 2;
            if ( ! $is_field_label && ( $is_fb || $is_latin_name || $is_multi_word ) ) {
                return $body;
            }
        }
        return $text;
    }

    private static function strip_whatsapp_call_prefix( $message ) {
        $text = trim( (string) $message );
        if ( '' === $text ) {
            return '';
        }
        $cleaned = preg_replace(
            '/^\s*🔗?\s*مكالمة\s+(?:فيديو|صوتية)\s+عبر\s+واتساب\s*(?:\|\s*)?(?:https?:\/\/call\.whatsapp\.com\/\S+)?\s*(?:\|\s*)?/iu',
            '',
            $text
        );
        return trim( (string) $cleaned );
    }

    private static function is_remittance_transfer_notice( $message ) {
        $norm = class_exists( 'SA_Taxonomy_Tree_Resolver' )
            ? SA_Taxonomy_Tree_Resolver::normalize_ar( $message )
            : mb_strtolower( trim( (string) $message ), 'UTF-8' );
        return (bool) preg_match( '/(?:اودع\/|اودع\s+لك|لحسابك|رسلت\s+الفلوس|حولت\s+الفلوس|حولت\s+المبلغ|الفلوس\s+ناقصه|ناقصه\s+الفلوس)/u', $norm );
    }

    private static function is_non_replyable_system_noise( $message ) {
        $raw = trim( (string) $message );
        if ( '' === $raw ) {
            return true;
        }
        $stripped_html = trim( wp_strip_all_tags( $raw ) );
        if ( '' === $stripped_html || ! preg_match( '/[\p{L}\p{N}]/u', $stripped_html ) ) {
            return true;
        }
        // Standalone WhatsApp call links
        if ( preg_match( '/^(?:🔗?\s*)?(?:مكالمة\s+(?:فيديو|صوتية)\s+عبر\s+واتساب\s*\|?\s*)?https?:\/\/call\.whatsapp\.com\/\S+$/iu', $stripped_html ) ) {
            return true;
        }
        // Meta Cloud API test message & Meta Ad privacy notice
        if ( preg_match( '/(?:welcome and congratulations.*whatsapp business platform|this message demonstrates your ability|بدأت هذه الدردشة من إعلان على\s*meta|مشاركة البيانات للأنشطة المتعلقة بالعملاء|this chat started from an ad on\s*meta)/iu', $stripped_html ) ) {
            return true;
        }
        // Bank card deduction / balance SMS alerts
        if ( preg_match( '/(?:تم\s+خصم\s+.*?(?:مقابل\s+تغذية\s+بطاقة|رصيدك|\*\*\*\d{4}))/iu', $stripped_html ) ) {
            return true;
        }
        // WhatsApp progress / deletion / backup / % complete
        if ( preg_match( '/(?:جارٍ حذف الدردشة|جاري حذف الدردشة|حذف الدردشة المحددة|جارٍ التحقق من رسائل جديدة|جاري التحقق من رسائل جديدة|^\d{1,3}%$)/iu', $stripped_html ) ) {
            return true;
        }
        // Automated bank / IVR menus & validation loops (KuraimiIMB, etc.)
        if ( preg_match( '/(?:الإدخال غير صالح|الادخال غير صالح|يرجى المحاولة مرة أخرى|الرجاء إدخال رقم السؤال من الخيارات|عزيزي العميل.*الإدخال غير صالح|عزيزي العميل.*المحاولة مرة أخرى)/iu', $stripped_html ) ) {
            return true;
        }
        if ( preg_match_all( '/(?:^|\n)\s*[1-9]\.\s+/u', $stripped_html ) >= 2
            && preg_match( '/(?:صراف|الصراف|بطاقة|بنك|كريمي|الكريمي|مصرف|تفعيل حسابي|التطبيق الخاص بي)/iu', $stripped_html ) ) {
            return true;
        }
        return false;
    }

    private static function strip_meta_ad_boilerplate( $message ) {
        $raw = trim( (string) $message );
        $pattern = '/(?:¡?hola!?\s*quiero\s+m[aá]s\s+informaci[oó]n|hello!?\s*i\s*want\s*more\s*info|hello!?\s*can\s+i\s+get\s+more\s+info\s+on\s+this[؟?\.!]*|مرحب[ااً]!?[.,،؛]*\s*(?:هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)|هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)/iu';
        $had = (bool) preg_match( $pattern, $raw );
        if ( ! $had ) {
            return [ 'had_meta' => false, 'cleaned' => $raw ];
        }
        $cleaned = trim( (string) preg_replace( $pattern, ' ', $raw ) );
        $cleaned = trim( (string) preg_replace( '/\s+/u', ' ', $cleaned ) );
        return [ 'had_meta' => true, 'cleaned' => $cleaned ];
    }

    private static function is_deictic_photo_placeholder( $message ) {
        $clean = trim( (string) $message );
        $clean = trim( (string) preg_replace( '/[؟?!.,،؛]+$/u', '', $clean ) );
        return (bool) preg_match( '/^(?:📷\s*)?(?:هل\s*)?(?:يوجد|متوفر|عندكم|عندك)?\s*(?:عندكم\s*|عندك\s*)?(?:نفس|مثل)\s+(?:هذا|هذه|هذي|ذا)(?:\s*(?:المنتج|الصوره|الصورة))?$/iu', $clean );
    }

    private static function load_products_by_ids( array $ids ) {
        if ( empty( $ids ) || ! function_exists( 'wc_get_product' ) ) {
            return [];
        }
        $out = [];
        foreach ( $ids as $id ) {
            $product = wc_get_product( absint( $id ) );
            if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_visible() ) {
                continue;
            }
            $out[] = self::normalize_wc_product_card( $product );
        }
        return $out;
    }

    private static function search_catalog_by_keyword( $keyword, array $attributes = [], $limit = 3 ) {
        $raw_keyword = trim( sanitize_text_field( (string) $keyword ) );
        if ( '' === $raw_keyword || ! function_exists( 'wc_get_products' ) ) {
            return [];
        }

        $limit      = max( 1, min( 6, absint( $limit ) ) );
        $clean_kw   = class_exists( 'SA_Agent_Core' ) ? SA_Agent_Core::extract_search_keywords( $raw_keyword ) : $raw_keyword;
        $search_str = '' !== $clean_kw ? $clean_kw : $raw_keyword;

        $budget_max = ( isset( $attributes['budget_max'] ) && is_numeric( $attributes['budget_max'] ) && (float) $attributes['budget_max'] > 0 )
            ? (float) $attributes['budget_max']
            : ( class_exists( 'SA_Agent_Core' ) ? SA_Agent_Core::extract_budget_max( $raw_keyword ) : null );

        $norm_q  = self::normalize_search_blob( $search_str );
        $norm_rw = self::normalize_search_blob( $raw_keyword );
        $wa_stop = [ 'اشتي', 'اريد', 'ابغى', 'ابغي', 'ابي', 'بدي', 'ودي', 'عايز', 'عاوز', 'ابحث', 'بحث', 'عندكم', 'معاكم', 'لديكم', 'عن', 'لي', 'لك', 'من', 'في', 'علي', 'اصلي', 'الاصلي', 'اصليه', 'جديد', 'الجديد' ];
        $core_tokens = array_values( array_filter( preg_split( '/\s+/u', $norm_q, -1, PREG_SPLIT_NO_EMPTY ), function( $t ) use ( $wa_stop ) {
            if ( in_array( $t, $wa_stop, true ) ) {
                return false;
            }
            $len = function_exists( 'mb_strlen' ) ? mb_strlen( $t, 'UTF-8' ) : strlen( $t );
            return $len >= 3 || 1 === preg_match( '/^(?:\d{1,3}|[a-z]+\d+|\d+[a-z]+)$/i', $t );
        } ) );
        $core_token_count = count( $core_tokens );
        $soft_mods = [];
        foreach ( [ 'اصلي', 'اصليه', 'جديد', 'جديده' ] as $sm ) {
            if ( self::blob_contains_term( $norm_rw, $sm ) ) {
                $soft_mods[] = $sm;
            }
        }
        // Keep explicit request terms distinct from semantic expansions.
        // Expansions can improve ranking, but cannot qualify a product alone.
        $synonym_tokens = [];
        $tokens = $core_tokens;
        if ( preg_match( '/(?:يرتب|ترتيب|ينظم|تنظيم|منظم|تخزين)/u', $norm_q ) ) {
            $tokens = array_merge( $tokens, [ 'منظم', 'منظمات', 'ترتيب', 'تنظيم', 'تخزين', 'رف', 'رفوف', 'سله', 'حافظات' ] );
        }
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            foreach ( $core_tokens as $tk ) {
                $synonym_tokens = array_merge( $synonym_tokens, SA_Taxonomy_Tree_Resolver::stem_variants( $tk ) );
            }
            $synonym_tokens = array_merge( $synonym_tokens, SA_Taxonomy_Tree_Resolver::get_synonym_pool( $search_str ) );
            $tokens = array_merge( $tokens, $synonym_tokens );
        }
        $tokens = array_values( array_unique( array_diff( array_filter( $tokens ), $wa_stop ) ) );

        $query_args = [
            'status'       => 'publish',
            'limit'        => max( 6, $limit * 2 ),
            'return'       => 'objects',
            'stock_status' => 'instock',
            's'            => $search_str,
            'orderby'      => 'popularity',
            'order'        => 'DESC',
        ];
        $products = (array) wc_get_products( $query_args );

        $out       = [];
        $scored    = [];
        $seen      = [];
        $seen_keys = [];
        foreach ( $products as $product ) {
            if ( ! $product || ! $product->is_visible() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
                continue;
            }
            $pid       = (int) $product->get_id();
            $price_num = (float) $product->get_price();
            if ( $pid <= 0 || isset( $seen[ $pid ] ) || $price_num <= 0 || ( null !== $budget_max && $price_num > $budget_max ) ) {
                continue;
            }
            $sku_key   = method_exists( $product, 'get_sku' ) ? trim( (string) $product->get_sku() ) : '';
            $name_raw  = (string) $product->get_name();
            $slug_raw  = method_exists( $product, 'get_slug' ) ? str_replace( [ '-', '_' ], ' ', (string) $product->get_slug() ) : '';
            $name_key  = self::normalize_search_blob( $name_raw );
            $norm_id   = self::normalize_search_blob( $name_raw . ' ' . $slug_raw . ' ' . $sku_key );
            $dkey      = '' !== $sku_key ? ( 'sku:' . strtolower( $sku_key ) ) : ( 'name:' . $name_key );
            if ( isset( $seen_keys[ $dkey ] ) ) {
                continue;
            }

            $direct_title_hits = 0;
            $primary_title_hits = 0;
            foreach ( $core_tokens as $tk ) {
                if ( self::blob_contains_term( $norm_id, $tk ) ) {
                    $primary_title_hits++;
                }
            }
            foreach ( $tokens as $tk ) {
                if ( self::blob_contains_term( $norm_id, $tk ) ) {
                    $direct_title_hits++;
                }
            }
            if ( $core_token_count > 0 && 0 === $primary_title_hits ) {
                continue;
            }

            $dscore = 120 + ( $direct_title_hits * 60 );
            if ( '' !== $norm_q && self::blob_contains_term( $name_key, $norm_q ) ) {
                $dscore += 180;
            }
            $sec_text = self::normalize_search_blob(
                ( method_exists( $product, 'get_short_description' ) ? $product->get_short_description() : '' )
                . ' ' . ( method_exists( $product, 'get_description' ) ? wp_strip_all_tags( (string) $product->get_description() ) : '' )
            );
            foreach ( $soft_mods as $sm ) {
                if ( self::blob_contains_term( $name_key . ' ' . $sec_text, $sm ) ) {
                    $dscore += 45;
                }
            }

            $card            = self::normalize_wc_product_card( $product );
            $card['_score']  = $dscore;
            $scored[]        = $card;
            $seen[ $pid ]    = true;
            $seen_keys[ $dkey ] = true;
        }

        // Token & Arabic synonym scan when direct WooCommerce LIKE 's' yields fewer than $limit valid title matches
        if ( count( $scored ) < $limit && ! empty( $tokens ) ) {
            $pool = (array) wc_get_products( [
                'status'       => 'publish',
                'limit'        => 60,
                'return'       => 'objects',
                'stock_status' => 'instock',
            ] );
            foreach ( $pool as $product ) {
                if ( ! $product || ! $product->is_visible() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
                    continue;
                }
                $pid       = (int) $product->get_id();
                $price_num = (float) $product->get_price();
                if ( $pid <= 0 || isset( $seen[ $pid ] ) || $price_num <= 0 || ( null !== $budget_max && $price_num > $budget_max ) ) {
                    continue;
                }
                $sku_key   = method_exists( $product, 'get_sku' ) ? trim( (string) $product->get_sku() ) : '';
                $name_raw  = (string) $product->get_name();
                $slug_raw  = method_exists( $product, 'get_slug' ) ? str_replace( [ '-', '_' ], ' ', (string) $product->get_slug() ) : '';
                $norm_name = self::normalize_search_blob( $name_raw );
                $norm_id   = self::normalize_search_blob( $name_raw . ' ' . $slug_raw . ' ' . $sku_key );
                $dkey      = '' !== $sku_key ? ( 'sku:' . strtolower( $sku_key ) ) : ( 'name:' . $norm_name );
                if ( isset( $seen_keys[ $dkey ] ) ) {
                    continue;
                }

                $full_desc = method_exists( $product, 'get_description' ) ? wp_strip_all_tags( (string) $product->get_description() ) : '';
                if ( function_exists( 'mb_strlen' ) && mb_strlen( $full_desc, 'UTF-8' ) > 1200 ) {
                    $full_desc = mb_substr( $full_desc, 0, 1200, 'UTF-8' );
                }
                $attr_text = '';
                if ( method_exists( $product, 'get_attributes' ) ) {
                    foreach ( (array) $product->get_attributes() as $attr ) {
                        if ( is_object( $attr ) && method_exists( $attr, 'get_options' ) ) {
                            $attr_text .= ' ' . implode( ' ', array_map( 'strval', (array) $attr->get_options() ) );
                        }
                    }
                }
                $sec_raw  = ( method_exists( $product, 'get_short_description' ) ? $product->get_short_description() : '' ) . ' ' . $full_desc . ' ' . $attr_text;
                $norm_sec = self::normalize_search_blob( $sec_raw );

                $score      = 0;
                $title_hits = 0;
                $primary_title_hits = 0;
                $sec_hits   = 0;
                foreach ( $core_tokens as $tk ) {
                    if ( self::blob_contains_term( $norm_id, $tk ) ) {
                        $primary_title_hits++;
                    }
                }
                foreach ( $tokens as $tk ) {
                    if ( self::blob_contains_term( $norm_id, $tk ) ) {
                        $title_hits++;
                        $score += ( false !== strpos( $tk, ' ' ) ? 140 : 60 );
                        continue;
                    }
                    if ( self::blob_contains_term( $norm_sec, $tk ) ) {
                        $sec_hits++;
                        $score += ( false !== strpos( $tk, ' ' ) ? 30 : 12 );
                    }
                }
                if ( $core_token_count > 0 && 0 === $primary_title_hits ) {
                    continue;
                }
                foreach ( $soft_mods as $sm ) {
                    if ( self::blob_contains_term( $norm_name . ' ' . $norm_sec, $sm ) ) {
                        $score += 45;
                    }
                }
                if ( $score > 0 ) {
                    $card            = self::normalize_wc_product_card( $product );
                    $card['_score']  = $score;
                    $scored[]        = $card;
                    $seen[ $pid ]    = true;
                    $seen_keys[ $dkey ] = true;
                }
            }
        }
        usort( $scored, function( $a, $b ) {
            return (int) ( $b['_score'] ?? 0 ) <=> (int) ( $a['_score'] ?? 0 );
        } );
        foreach ( $scored as $sc ) {
            unset( $sc['_score'] );
            $out[] = $sc;
            if ( count( $out ) >= $limit ) {
                break;
            }
        }

        return $out;
    }

    private static function normalize_search_blob( $text ) {
        if ( class_exists( 'SA_Agent_Core' ) && method_exists( 'SA_Agent_Core', 'normalize_ar' ) ) {
            return SA_Agent_Core::normalize_ar( (string) $text );
        }
        $s = (string) $text;
        $s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
        $s = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s );
        $s = str_replace( [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ؤ', 'ئ' ], [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', 'و', 'ي' ], $s );
        $s = preg_replace( '/[^\p{Arabic}a-z0-9\s]+/iu', ' ', $s );
        return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
    }

    private static function blob_contains_term( $blob, $term ) {
        $blob = trim( (string) $blob );
        $term = trim( (string) $term );
        if ( '' === $blob || '' === $term ) {
            return false;
        }
        if ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $term ) ) {
            return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu', $blob );
        }
        $parts = preg_split( '/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY );
        if ( empty( $parts ) ) {
            return false;
        }
        $part_patterns = [];
        foreach ( $parts as $part ) {
            $is_ar     = 1 === preg_match( '/^\p{Arabic}+$/u', $part );
            $len       = function_exists( 'mb_strlen' ) ? mb_strlen( $part, 'UTF-8' ) : strlen( $part );
            $starts_al = ( 0 === strpos( $part, 'ال' ) );
            if ( $is_ar && $starts_al && $len >= 5 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( substr( $part, 4 ), '/' );
            } elseif ( $is_ar && ! $starts_al && $len >= 2 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( $part, '/' );
            } else {
                $part_patterns[] = preg_quote( $part, '/' );
            }
        }
        return 1 === preg_match( '/(?<![\p{L}\p{N}])' . implode( '[\s\p{P}\p{S}_]+', $part_patterns ) . '(?![\p{L}\p{N}])/iu', $blob );
    }

    private static function normalize_wc_product_card( $product ) {
        $pid        = (int) $product->get_id();
        $img_bundle = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) )
            ? Service_Smart_Search::resolve_product_image_urls( $product, 'large' )
            : [ 'primary' => '', 'images' => [] ];
        $pricing    = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_effective_prices' ) )
            ? Service_Smart_Search::resolve_effective_prices( $product )
            : [ 'price_numeric' => (float) $product->get_price(), 'price_formatted' => '', 'currency' => '' ];
        $raw_price_html = wp_strip_all_tags( (string) $product->get_price_html() );
        $price_text     = '' !== trim( $raw_price_html ) ? $raw_price_html : $pricing['price_formatted'];
        return [
            'id'                => $pid,
            'product_id'        => $pid,
            'name'              => (string) $product->get_name(),
            'price'             => $price_text,
            'price_numeric'     => $pricing['price_numeric'],
            'currency'          => $pricing['currency'] ?: ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
            'in_stock'          => (bool) $product->is_in_stock(),
            'average_rating'    => method_exists( $product, 'get_average_rating' ) ? (float) $product->get_average_rating() : 0.0,
            'rating_count'      => method_exists( $product, 'get_rating_count' ) ? (int) $product->get_rating_count() : 0,
            'short_description' => trim( wp_strip_all_tags( (string) $product->get_short_description() ) ),
            'image'             => $img_bundle['primary'],
            'images'            => $img_bundle['images'],
            'url'               => esc_url_raw( get_permalink( $pid ) ),
        ];
    }

    private static function format_for_whatsapp( $text ) {
        $text = preg_replace( '/\*\*(.+?)\*\*/u', '*$1*', (string) $text );
        $text = preg_replace( "/\n{3,}/u", "\n\n", $text );
        return trim( $text );
    }
}
SA_WhatsApp_Reply::init();
