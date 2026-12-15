<?php
/**
 * Smart Advisor - REST Controller
 * Version: 2.1.0
 *
 * Fixes over v1.0.0:
 *  - Aligned max_execution_time (60s) with REQUEST_TIMEOUT (50s)
 *  - Fixed rate limit: true fixed window per minute (not sliding)
 *  - CDN support: trusts X-Forwarded-For if REMOTE_ADDR is a proxy
 *  - 404 no longer stops the fallback chain (was breaking Ollama→Gemini)
 *  - Sanitizes message + history, checks length, blocks empty
 *  - Uses Service_Smart_Search::find() which now returns ready-to-display products
 *  - Product URLs validated through Core_Security::validate_product_url
 *  - JSON output enforced (schema + escaping)
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Core_Chat_Controller {

    /** Server-side max execution time (should be > client timeout). */
    const SERVER_MAX_EXECUTION = 60;

    /** Rate limit: 15 requests per IP per minute (fixed window). */
    const RATE_LIMIT_MAX    = 15;
    const RATE_LIMIT_WINDOW = 60;

    /** Max message length. */
    const MAX_MESSAGE_LEN = 500;

    /** Per-request tracking for SPEC 12.2 envelope decoration. */
    private static $current_request_meta = [];

    public static function chat_permission( $request ) {
        $nonce = $request->get_header( 'X-WP-Nonce' );
        if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            return new WP_Error( 'sa_invalid_nonce', 'انتهت صلاحية الجلسة. حدّث الصفحة ثم حاول مجدداً.', [ 'status' => 403 ] );
        }
        if ( class_exists( 'SA_Settings' ) ) {
            if ( is_user_logged_in() ) {
                if ( ! SA_Settings::get( 'display_to_logged_in', true ) ) {
                    return new WP_Error( 'sa_chat_unavailable', 'الدردشة غير متاحة للأعضاء حاليا.', [ 'status' => 403 ] );
                }
            } else {
                if ( ! SA_Settings::get( 'display_to_guests', true ) ) {
                    return new WP_Error( 'sa_chat_unavailable', 'الدردشة غير متاحة للزوار حاليا.', [ 'status' => 403 ] );
                }
            }
        }
        return true;
    }

    public static function init() {
        add_action( 'rest_api_init', function() {
            register_rest_route( 'smart-advisor/v1', '/chat', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle' ],
                'permission_callback' => [ __CLASS__, 'chat_permission' ],
                'args'                => [
                    'message' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_textarea_field',
                    ],
                ],
            ] );
            register_rest_route( 'smart-advisor/v1', '/chat/answer', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_answer' ],
                'permission_callback' => [ __CLASS__, 'chat_permission' ],
            ] );
            register_rest_route( 'smart-advisor/v1', '/chat/clarify', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_clarify' ],
                'permission_callback' => [ __CLASS__, 'chat_permission' ],
            ] );
            register_rest_route( 'smart-advisor/v1', '/chat/media', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_media' ],
                'permission_callback' => [ __CLASS__, 'chat_permission' ],
            ] );
            register_rest_route( 'smart-advisor/v1', '/session', [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'session' ],
                'permission_callback' => [ __CLASS__, 'session_permission' ],
            ] );
        } );
    }

    /**
     * Handle structured quick-reply or free-text answers via POST /smart-advisor/v1/chat/answer.
     * Per SPEC 12.1: free-text input also passes through extraction & contradiction resolution.
     */
    public static function handle_answer( WP_REST_Request $request ) {
        $raw_message  = $request->get_param( 'message' );
        $question_key = sanitize_key( str_replace( '-', '_', (string) $request->get_param( 'question_key' ) ) );
        $raw_value    = $request->get_param( 'value' );
        if ( null === $raw_value || '' === $raw_value ) {
            $raw_value = $request->get_param( 'answer' );
        }
        $raw_label = $request->get_param( 'label' );

        if ( ( ! is_string( $raw_message ) || '' === trim( $raw_message ) ) ) {
            if ( is_array( $raw_value ) ) {
                $parts = array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $raw_value ) ) );
                $raw_message = implode( '، ', $parts );
            } elseif ( is_scalar( $raw_label ) && '' !== trim( (string) $raw_label ) ) {
                $raw_message = (string) $raw_label;
            } elseif ( is_scalar( $raw_value ) && '' !== trim( (string) $raw_value ) ) {
                $raw_message = (string) $raw_value;
            }
        }
        if ( is_string( $raw_message ) ) {
            $request->set_param( 'message', $raw_message );
        }

        if ( '' !== $question_key && ( is_scalar( $raw_value ) || is_array( $raw_value ) ) ) {
            $kc = $request->get_param( 'known_context' );
            if ( ! is_array( $kc ) ) {
                $kc = [];
            }
            $kc['explicit_answer'] = [
                'question_key' => $question_key,
                'value'        => is_array( $raw_value )
                    ? implode( '، ', array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $raw_value ) ) ) )
                    : sanitize_text_field( (string) $raw_value ),
            ];
            $request->set_param( 'known_context', $kc );
        }

        return self::handle( $request );
    }

    /**
     * Handle disambiguation / correction turns via POST /smart-advisor/v1/chat/clarify.
     */
    public static function handle_clarify( WP_REST_Request $request ) {
        $raw_message = $request->get_param( 'message' );
        if ( ! is_string( $raw_message ) || '' === trim( $raw_message ) ) {
            foreach ( [ 'clarification', 'correction', 'label', 'value' ] as $alt_key ) {
                $alt = $request->get_param( $alt_key );
                if ( is_scalar( $alt ) && '' !== trim( (string) $alt ) ) {
                    $request->set_param( 'message', (string) $alt );
                    break;
                }
            }
        }
        return self::handle( $request );
    }

    public static function session_permission() {
        return true;
    }

    public static function session() {
        $response = new WP_REST_Response( [
            'nonce' => wp_create_nonce( 'wp_rest' ),
        ], 200 );
        // A REST nonce is session-specific; never let a CDN or browser cache
        // reuse it for another visitor or after the underlying session changes.
        $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
        $response->header( 'Pragma', 'no-cache' );
        return $response;
    }

    /**
     * Handle storefront chat image turns (Feature 1 Product Search & Feature 3 Transfer Receipt OCR)
     * via POST /smart-advisor/v1/chat/media.
     */
    public static function handle_media( WP_REST_Request $request ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::SERVER_MAX_EXECUTION );
        }
        if ( ! self::rate_limit_check() ) {
            return new WP_REST_Response(
                [ 'error' => 'تم تجاوز عدد الطلبات المسموح به. يرجى المحاولة بعد دقيقة.' ],
                429
            );
        }

        if ( ! class_exists( 'SA_Vision_Media_Service' ) ) {
            return new WP_REST_Response( [ 'error' => 'خدمة تحليل الصور غير متاحة حالياً.' ], 503 );
        }

        $image_data = (string) $request->get_param( 'image_data' );
        if ( '' === trim( $image_data ) ) {
            return new WP_REST_Response( [ 'error' => 'لم يتم إرفاق أي صورة.' ], 400 );
        }

        $caption = sanitize_textarea_field( (string) $request->get_param( 'message' ) );
        $caption = function_exists( 'mb_substr' )
            ? mb_substr( $caption, 0, self::MAX_MESSAGE_LEN, 'UTF-8' )
            : substr( $caption, 0, self::MAX_MESSAGE_LEN );

        $media_mode    = sanitize_key( (string) $request->get_param( 'media_mode' ) );
        $mime_type     = sanitize_text_field( (string) $request->get_param( 'mime_type' ) );
        $order_id_hint = absint( $request->get_param( 'order_id' ) );

        $raw_known = $request->get_param( 'known_context' );
        $known_ctx = [
            'type'  => ( is_array( $raw_known ) && is_string( $raw_known['type'] ?? null ) ) ? sanitize_text_field( $raw_known['type'] ) : null,
            'known' => ( is_array( $raw_known ) && is_array( $raw_known['known'] ?? null ) ) ? $raw_known['known'] : [],
        ];

        $conv_state = class_exists( 'Service_Conversation_Analyzer' )
            ? Service_Conversation_Analyzer::sanitize_conversation_state( $request->get_param( 'conversation_state' ) )
            : [];

        $actor_seed = is_user_logged_in() ? 'u:' . get_current_user_id() : 'ip:' . self::get_client_ip();
        self::$current_request_meta = [
            'request_id'      => 'req_' . substr( hash( 'sha256', microtime( true ) . '|' . $actor_seed ), 0, 12 ),
            'idempotency_key' => '',
            'conversation_id' => class_exists( 'SA_QTM_Channel_Adapter' ) ? SA_QTM_Channel_Adapter::opaque_conversation_id( $actor_seed ) : '',
        ];

        try {
            $res = SA_Vision_Media_Service::process_chat_media( [
                'image_data'         => $image_data,
                'mime_type'          => $mime_type,
                'caption'            => $caption,
                'media_mode'         => $media_mode ?: 'auto',
                'order_id'           => $order_id_hint,
                'known_context'      => $known_ctx,
                'conversation_state' => $conv_state,
            ] );

            if ( is_wp_error( $res ) ) {
                $err_code = $res->get_error_code();
                $status   = in_array( $err_code, [ 'empty_image', 'invalid_image_data', 'image_too_large', 'unsupported_image_type' ], true ) ? 400 : 503;
                return new WP_REST_Response( [
                    'error'      => $res->get_error_message(),
                    'error_code' => $err_code,
                ], $status );
            }

            $formatted_products = ! empty( $res['raw_products'] )
                ? self::format_products( array_slice( (array) $res['raw_products'], 0, 3 ) )
                : [];

            $extra = [
                'vision_meta' => $res['vision_meta'] ?? null,
            ];
            if ( ! empty( $res['category_card'] ) && is_array( $res['category_card'] ) ) {
                $extra['category_card']      = $res['category_card'];
                $extra['show_category_card'] = true;
            }

            return self::chat_response(
                (string) ( $res['reply'] ?? '' ),
                $formatted_products,
                $res['known_context'] ?? $known_ctx,
                $res['conversation_state'] ?? $conv_state,
                $extra
            );
        } finally {
            self::$current_request_meta = [];
        }
    }

    // -------------------------------------------------------------------------
    // Rate limit — true fixed window per minute
    // -------------------------------------------------------------------------

    private static function rate_limit_check() {
        global $wpdb;

        $ip = self::get_client_ip();
        if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            $ip = 'unknown';
        }

        // Fixed window with an atomic database increment. Store the counter
        // under WordPress' real transient key so its timeout is honoured.
        $window = (int) floor( time() / self::RATE_LIMIT_WINDOW );
        $hash   = hash_hmac( 'sha256', $ip . '|' . $window, wp_salt( 'auth' ) );
        $key    = 'sa_rl_' . substr( $hash, 0, 40 );
        $value_name   = '_transient_' . $key;
        $timeout_name = '_transient_timeout_' . $key;
        $now = time();

        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
            $value_name,
            '1'
        ) );
        if ( false === $inserted ) {
            // Fail closed if the limiter cannot persist its counter.
            return false;
        }

        // INSERT IGNORE preserves the original window expiry under concurrency.
        $timeout_saved = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')",
            $timeout_name,
            (string) ( $now + self::RATE_LIMIT_WINDOW + 5 )
        ) );
        if ( false === $timeout_saved ) return false;

        $count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $value_name
        ) );

        return $count > 0 && $count <= self::RATE_LIMIT_MAX;
    }

    /**
     * Resolve client IP, supporting CDN/proxy headers.
     * Trust X-Forwarded-For only if REMOTE_ADDR is in the trusted list.
     * Configurable via SA_TRUSTED_PROXIES constant in wp-config.php.
     */
    private static function get_client_ip() {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';

        $trusted = defined( 'SA_TRUSTED_PROXIES' ) && is_array( SA_TRUSTED_PROXIES )
            ? SA_TRUSTED_PROXIES
            : [];

        if ( ! empty( $trusted ) && in_array( $remote, $trusted, true ) ) {
            if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
                $forwarded = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] );
                $first = trim( $forwarded[0] );
                if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
                    return $first;
                }
            }
            if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
                $cf = trim( $_SERVER['HTTP_CF_CONNECTING_IP'] );
                if ( filter_var( $cf, FILTER_VALIDATE_IP ) ) {
                    return $cf;
                }
            }
        }

        return $remote;
    }

    // -------------------------------------------------------------------------
    // Main handler
    // -------------------------------------------------------------------------

    private static function cart_shoe_size() {
        // Privacy: inferring size from order history requires explicit consent.
        if ( is_user_logged_in() && class_exists( 'SA_Customer_Behavior' )
            && ! SA_Customer_Behavior::has_consent( get_current_user_id() ) ) {
            return null;
        }
        $aliases = [ 'المقاس', 'pa_shoes', 'pa_mens-shoe-sizes', 'pa_size', 'pa_المقاسات-الملابس', 'pa_shoe-size', 'size' ];
        $from_item = function( $item ) use ( $aliases ) {
            if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta_data' ) ) return null;
            foreach ( $item->get_meta_data() as $meta ) {
                $key = strtolower( (string) $meta->key );
                $key = ltrim( $key, '_' );
                $match = false;
                foreach ( $aliases as $alias ) {
                    if ( $key === strtolower( $alias ) || strpos( $key, 'size' ) !== false || strpos( $key, 'مقاس' ) !== false ) {
                        $match = true;
                        break;
                    }
                }
                if ( ! $match ) continue;
                $val = is_scalar( $meta->value ) ? (string) $meta->value : '';
                if ( preg_match( '/(\d{2})/', $val, $m ) ) {
                    $n = (int) $m[1];
                    if ( $n >= 32 && $n <= 48 ) return $n;
                }
            }
            if ( method_exists( $item, 'get_variation_id' ) && $item->get_variation_id() && function_exists( 'wc_get_product' ) ) {
                $variation = wc_get_product( $item->get_variation_id() );
                if ( $variation && method_exists( $variation, 'get_attributes' ) ) {
                    foreach ( $variation->get_attributes() as $attr_key => $attr_val ) {
                        $ak = strtolower( (string) $attr_key );
                        if ( strpos( $ak, 'size' ) === false && strpos( $ak, 'مقاس' ) === false && strpos( $ak, 'shoes' ) === false ) continue;
                        if ( preg_match( '/(\d{2})/', (string) $attr_val, $m ) ) {
                            $n = (int) $m[1];
                            if ( $n >= 32 && $n <= 48 ) return $n;
                        }
                    }
                }
            }
            return null;
        };

        if ( function_exists( 'WC' ) && WC() && WC()->cart && ! WC()->cart->is_empty() ) {
            foreach ( WC()->cart->get_cart() as $cart_item ) {
                $item_obj = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
                $size = null;
                if ( ! empty( $cart_item['variation'] ) && is_array( $cart_item['variation'] ) ) {
                    foreach ( $cart_item['variation'] as $vk => $vv ) {
                        $vk = strtolower( (string) $vk );
                        if ( strpos( $vk, 'size' ) === false && strpos( $vk, 'مقاس' ) === false && strpos( $vk, 'shoes' ) === false ) continue;
                        if ( preg_match( '/(\d{2})/', (string) $vv, $m ) ) {
                            $n = (int) $m[1];
                            if ( $n >= 32 && $n <= 48 ) return $n;
                        }
                    }
                }
                if ( $item_obj ) $size = $from_item( $item_obj );
                if ( $size ) return $size;
            }
        }

        if ( is_user_logged_in() && function_exists( 'wc_get_orders' ) ) {
            $orders = wc_get_orders( [
                'customer_id' => get_current_user_id(),
                'limit'       => 5,
                'status'      => [ 'processing', 'completed', 'on-hold' ],
                'orderby'     => 'date',
                'order'       => 'DESC',
            ] );
            foreach ( (array) $orders as $order ) {
                foreach ( $order->get_items() as $item ) {
                    $size = $from_item( $item );
                    if ( $size ) return $size;
                }
            }
        }
        return null;
    }

    private static function profile_budget_for_search() {
        if ( ! is_user_logged_in() ) return null;
        $uid = get_current_user_id();
        if ( ! $uid ) return null;
        if ( class_exists( 'SA_Customer_Behavior' ) && ! SA_Customer_Behavior::has_consent( $uid ) ) return null;
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT preference_value FROM {$wpdb->prefix}sa_customer_preferences WHERE user_id=%d AND preference_key=%s AND (source='customer' OR is_confirmed=1) LIMIT 1",
            $uid,
            'budget_max'
        ), ARRAY_A );
        if ( ! $row || empty( $row['preference_value'] ) ) return null;
        $decoded = json_decode( $row['preference_value'], true );
        if ( JSON_ERROR_NONE !== json_last_error() ) $decoded = $row['preference_value'];
        if ( is_numeric( $decoded ) && (float) $decoded > 0 ) return (float) $decoded;
        return null;
    }

    private static function profile_preferences_for_search() {
        if ( ! is_user_logged_in() ) return [];
        $uid = get_current_user_id();
        if ( ! $uid || ( class_exists( 'SA_Customer_Behavior' ) && ! SA_Customer_Behavior::has_consent( $uid ) ) ) return [];
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT preference_key, preference_value FROM {$wpdb->prefix}sa_customer_preferences WHERE user_id=%d AND (source='customer' OR is_confirmed=1)",
            $uid
        ), ARRAY_A );
        $hints = []; $disliked = []; $out = [];
        $hint_keys = [ 'favorite_categories', 'favorite_colors', 'favorite_styles', 'favorite_materials', 'favorite_brands', 'shopping_interests', 'gift_interests' ];
        foreach ( (array) $rows as $row ) {
            $key = (string) ( $row['preference_key'] ?? '' );
            $value = json_decode( (string) ( $row['preference_value'] ?? '' ), true );
            if ( JSON_ERROR_NONE !== json_last_error() ) $value = $row['preference_value'] ?? '';
            if ( 'budget_min' === $key && is_numeric( $value ) && (float) $value > 0 ) $out['budget_min'] = (float) $value;
            if ( 'budget_max' === $key && is_numeric( $value ) && (float) $value > 0 ) $out['budget_max'] = (float) $value;
            if ( in_array( $key, $hint_keys, true ) ) {
                $values = is_array( $value ) ? $value : preg_split( '/[,،\n]+/u', (string) $value );
                foreach ( (array) $values as $item ) { $item = trim( sanitize_text_field( (string) $item ) ); if ( $item !== '' ) $hints[] = $item; }
            }
            if ( 'disliked_products' === $key ) {
                $values = is_array( $value ) ? $value : preg_split( '/[,،\n]+/u', (string) $value );
                foreach ( (array) $values as $item ) { $item = trim( sanitize_text_field( (string) $item ) ); if ( $item !== '' ) $disliked[] = $item; }
            }
        }
        if ( $hints ) $out['profile_hints'] = array_slice( array_values( array_unique( $hints ) ), 0, 30 );
        if ( $disliked ) $out['disliked_products'] = array_slice( array_values( array_unique( $disliked ) ), 0, 20 );
        return $out;
    }

    public static function handle( WP_REST_Request $request ) {
        // 1) Align server timeouts (60s, not 120s)
        @set_time_limit( self::SERVER_MAX_EXECUTION );
        @ini_set( 'max_execution_time', (string) self::SERVER_MAX_EXECUTION );
        $effective = (int) ini_get( 'max_execution_time' );
        if ( $effective > 0 && $effective < 35 ) {
            add_filter( 'sa_ai_http_timeout', function() use ( $effective ) {
                return max( 10, $effective - 10 );
            } );
        }

        // 1.5) Optional client idempotency key (Idempotency-Key / X-Message-ID / message_id)
        $idem_raw = '';
        foreach ( [
            $request->get_header( 'Idempotency-Key' ),
            $request->get_header( 'X-Message-ID' ),
            $request->get_param( 'message_id' ),
        ] as $cand ) {
            if ( is_scalar( $cand ) && '' !== trim( (string) $cand ) ) {
                $idem_raw = (string) $cand;
                break;
            }
        }
        $chat_lock_id = 0;
        $chat_owner_token = '';
        if ( '' !== $idem_raw && class_exists( 'SA_WhatsApp_Inbox' ) ) {
            $idem_key = SA_WhatsApp_Inbox::normalize_message_id( $idem_raw );
            if ( '' !== $idem_key ) {
                $actor = is_user_logged_in() ? 'u:' . get_current_user_id() : 'ip:' . self::get_client_ip();
                $acq = SA_WhatsApp_Inbox::acquire_action( 'web_chat_' . substr( SA_WhatsApp_Inbox::hash_value( $actor ), 0, 12 ), $idem_key, SA_WhatsApp_Inbox::hash_value( $actor ) );
                if ( 'replay' === $acq['outcome'] || 'failed_permanent' === $acq['outcome'] ) {
                    return SA_WhatsApp_Inbox::replay_response_from_row( $acq['row'] );
                }
                if ( 'in_flight' === $acq['outcome'] ) {
                    $resp = new WP_REST_Response( [ 'error' => 'الطلب قيد المعالجة حالياً.' ], 409 );
                    $resp->header( 'Idempotency-Supported', 'true' );
                    $resp->header( 'Retry-After', (string) ( $acq['retry_after'] ?? 5 ) );
                    return $resp;
                }
                if ( 'acquired' === $acq['outcome'] ) {
                    $chat_lock_id = (int) $acq['id'];
                    $chat_owner_token = (string) $acq['owner_token'];
                }
            }
        }

        // 2) Rate limit (charged ONLY for non-replayed requests)
        if ( ! self::rate_limit_check() ) {
            if ( $chat_lock_id > 0 && '' !== $chat_owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::fail_action( $chat_lock_id, $chat_owner_token, 'RETRYABLE', 'rate_limited', null, 429 );
            }
            return new WP_REST_Response(
                [ 'error' => 'تم تجاوز عدد الطلبات المسموح به. يرجى المحاولة بعد دقيقة.' ],
                429
            );
        }

        $actor_seed = is_user_logged_in() ? 'u:' . get_current_user_id() : 'ip:' . self::get_client_ip();
        self::$current_request_meta = [
            'request_id'      => 'req_' . substr( hash( 'sha256', microtime( true ) . '|' . $actor_seed ), 0, 12 ),
            'idempotency_key' => $idem_raw,
            'conversation_id' => class_exists( 'SA_QTM_Channel_Adapter' ) ? SA_QTM_Channel_Adapter::opaque_conversation_id( $actor_seed ) : '',
        ];

        try {
            $result = self::handle_inner( $request );
            if ( $chat_lock_id > 0 && '' !== $chat_owner_token && class_exists( 'SA_WhatsApp_Inbox' ) && $result instanceof WP_REST_Response ) {
                $status = $result->get_status();
                if ( $status >= 200 && $status < 300 ) {
                    SA_WhatsApp_Inbox::complete_action( $chat_lock_id, $chat_owner_token, $result->get_data(), $status );
                } else {
                    SA_WhatsApp_Inbox::fail_action( $chat_lock_id, $chat_owner_token, 'RETRYABLE', 'chat_http_' . $status, null, $status );
                }
                $result->header( 'Idempotency-Supported', 'true' );
            }
            return $result;
        } catch ( Throwable $e ) {
            if ( $chat_lock_id > 0 && '' !== $chat_owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::fail_action( $chat_lock_id, $chat_owner_token, 'RETRYABLE', $e->getMessage(), null, 503 );
            }
            throw $e;
        } finally {
            self::$current_request_meta = [];
        }
    }

    private static function handle_inner( WP_REST_Request $request ) {

        // 3) Sanitize message
        $raw = $request->get_param( 'message' );
        if ( ! is_string( $raw ) ) {
            return new WP_REST_Response( [ 'error' => 'صيغة غير صحيحة' ], 400 );
        }

        $message = sanitize_textarea_field( $raw );
        $message = function_exists( 'mb_substr' )
            ? mb_substr( $message, 0, self::MAX_MESSAGE_LEN, 'UTF-8' )
            : substr( $message, 0, self::MAX_MESSAGE_LEN );

        if ( trim( $message ) === '' ) {
            return new WP_REST_Response( [ 'error' => 'الرسالة فارغة' ], 400 );
        }

        // 4) Sanitize history
        $history = Core_Security::sanitize_history( $request->get_param( 'history' ) );

        // 5) Restore the customer's confirmed preferences for this conversation.
        $known_context = $request->get_param( 'known_context' );
        if ( ! is_array( $known_context ) ) $known_context = [];
        $type_in = isset( $known_context['type'] ) && is_string( $known_context['type'] )
            ? ( function_exists( 'mb_substr' ) ? mb_substr( $known_context['type'], 0, 50, 'UTF-8' ) : substr( $known_context['type'], 0, 50 ) )
            : null;
        $known_in = is_array( $known_context['known'] ?? null ) ? $known_context['known'] : [];
        $clean_known = [];
        $known_count = 0;
        foreach ( $known_in as $k => $v ) {
            if ( $known_count >= 20 ) break;
            if ( ! is_string( $k ) && ! is_int( $k ) ) continue;
            $k = (string) $k;
            $k_len = function_exists( 'mb_strlen' ) ? mb_strlen( $k, 'UTF-8' ) : strlen( $k );
            if ( $k_len > 50 || $k_len < 1 ) continue;
            if ( ! is_scalar( $v ) ) continue;
            $vs = (string) $v;
            $v_len = function_exists( 'mb_strlen' ) ? mb_strlen( $vs, 'UTF-8' ) : strlen( $vs );
            if ( $v_len > 200 ) {
                $vs = function_exists( 'mb_substr' ) ? mb_substr( $vs, 0, 200, 'UTF-8' ) : substr( $vs, 0, 200 );
            }
            $clean_known[ $k ] = ( is_int( $v ) || is_float( $v ) ) ? $v : $vs;
            $known_count++;
        }
        $explicit_answer = null;
        if ( ! empty( $known_context['explicit_answer'] ) && is_array( $known_context['explicit_answer'] ) ) {
            $ea_k = sanitize_key( str_replace( '-', '_', (string) ( $known_context['explicit_answer']['question_key'] ?? '' ) ) );
            $ea_v = isset( $known_context['explicit_answer']['value'] ) && is_scalar( $known_context['explicit_answer']['value'] )
                ? sanitize_text_field( (string) $known_context['explicit_answer']['value'] )
                : '';
            if ( '' !== $ea_k && '' !== $ea_v ) {
                $explicit_answer = [ 'question_key' => $ea_k, 'value' => $ea_v ];
            }
        }
        $known_context = [ 'type' => $type_in, 'known' => $clean_known ];
        if ( null !== $explicit_answer ) {
            $known_context['explicit_answer'] = $explicit_answer;
        }
        if ( ! empty( self::$current_request_meta['conversation_id'] ) ) {
            $known_context['session_id'] = self::$current_request_meta['conversation_id'];
        }

        // Preserve the literal customer turn for intent/service routing; project context is auxiliary only.
        $user_message_only = $message;
        // Load only the explicitly selected, customer-owned active project. Never trust client-supplied answers.
        $project_context_note = '';
        $project_id = absint( $request->get_param( 'project_id' ) );
        if ( $project_id && is_user_logged_in() && class_exists( 'SA_Customer_Behavior' ) && SA_Customer_Behavior::has_consent( get_current_user_id() ) ) {
            global $wpdb;
            $project = $wpdb->get_row( $wpdb->prepare( 'SELECT id, project_name, project_type FROM ' . $wpdb->prefix . 'sa_customer_projects WHERE id=%d AND user_id=%d AND status=%s LIMIT 1', $project_id, get_current_user_id(), 'active' ), ARRAY_A );
            if ( $project ) {
                $type_config = class_exists( 'SA_Project_Type_Settings' ) ? SA_Project_Type_Settings::get_type( $project['project_type'] ) : null;
                $stored_answers = get_user_meta( get_current_user_id(), 'sa_project_answers_' . $project_id, true );
                $allowed_lines = [];
                foreach ( (array) ( $type_config['questions'] ?? [] ) as $question ) {
                    $qkey = sanitize_key( $question['key'] ?? '' );
                    if ( ! $qkey || empty( $question['use_in_chat'] ) || ( array_key_exists( 'save_answer', $question ) && empty( $question['save_answer'] ) ) || ! array_key_exists( $qkey, (array) $stored_answers ) ) continue;
                    $answer = $stored_answers[ $qkey ];
                    if ( is_array( $answer ) ) $answer = implode( ', ', array_map( 'sanitize_text_field', $answer ) );
                    if ( ! is_scalar( $answer ) ) continue;
                    $allowed_lines[] = sanitize_text_field( $question['label'] ) . ': ' . sanitize_text_field( (string) $answer );
                }
                if ( $allowed_lines ) {
                    $project_context_note = "\n\n[سياق المشروع النشط: " . sanitize_text_field( $project['project_name'] ) . "]\n" . implode( "\n", array_slice( $allowed_lines, 0, 20 ) ) . "\nاستخدم هذه المعلومات عند صلتها بطلب العميل فقط، ولا تفترض أنها تخص مشترياته خارج هذا المشروع.";
                    $message .= $project_context_note;
                }
            }
        }
        $conversation_state = class_exists( 'Service_Conversation_Analyzer' )
            ? Service_Conversation_Analyzer::sanitize_conversation_state( $request->get_param( 'conversation_state' ) )
            : [];

        $req_action     = sanitize_key( (string) $request->get_param( 'action' ) );
        $req_product_id = absint( $request->get_param( 'product_id' ) );
        if ( 'request_cart_add' === $req_action && $req_product_id > 0 ) {
            $shown_ids = array_map( 'absint', (array) ( $conversation_state['last_product_ids'] ?? [] ) );
            if ( in_array( $req_product_id, $shown_ids, true ) ) {
                return self::create_kitchen_cart_plan( $known_context, $conversation_state, [ $req_product_id ] );
            }
        }

        $card_tpl = self::get_card_template();
        $card_max_products = max( 1, min( 5, (int) ( $card_tpl['max_products'] ?? 3 ) ) );

        // 5.5) Early deterministic pre-filtering (injection, spam, boundary-safe handoff, greetings & casual chitchat).
        if ( class_exists( 'SA_Message_Prefilter' ) ) {
            $prefilter = SA_Message_Prefilter::filter( $user_message_only, [
                'channel'           => 'web',
                'max_len'           => self::MAX_MESSAGE_LEN,
                'has_active_prompt' => (
                    null !== $explicit_answer
                    || ! empty( $conversation_state['awaiting_clarification'] )
                    || ! empty( $conversation_state['pending_action'] )
                ),
            ] );
            if ( 'allow' !== ( $prefilter['action'] ?? 'allow' ) ) {
                $pf_action = (string) ( $prefilter['action'] ?? '' );
                $pf_extra  = [ 'prefilter_reason' => (string) ( $prefilter['reason'] ?? '' ) ];
                if ( 'block' === $pf_action ) {
                    $pf_extra['intent'] = 'PREFILTER_BLOCKED';
                } elseif ( 'handoff' === $pf_action ) {
                    $pf_extra['intent']            = 'HUMAN_HANDOFF';
                    $pf_extra['handoff_triggered'] = true;
                } else {
                    $pf_extra['intent'] = 'CHITCHAT';
                }
                return self::chat_response( (string) ( $prefilter['reply'] ?? '' ), [], $known_context, $conversation_state, $pf_extra );
            }
            if ( '' !== (string) ( $prefilter['clean_message'] ?? '' ) ) {
                $user_message_only = (string) $prefilter['clean_message'];
                $message           = '' !== $project_context_note
                    ? ( $user_message_only . $project_context_note )
                    : $user_message_only;
            }
        }

        // Compare the products shown in this conversation using current WooCommerce
        // data, rather than trusting prices or stock values sent by the browser.
        if ( preg_match( '/(?:قارن|مقارنة|الفرق بين|ايهما افضل|أيهما أفضل|compare)/iu', $user_message_only ) ) {
            $comparison_products = Service_Smart_Search::compare_products( $conversation_state['last_product_ids'] ?? [], 3 );
            $comparison = Service_Smart_Search::comparison_summary( $comparison_products );
            if ( ! empty( $comparison ) ) {
                $lines = [ 'هذه مقارنة مباشرة بين المنتجات التي عرضتها لك، وفق بيانات المتجر الحالية:' ];
                $alternative_products = [];
                foreach ( $comparison as $index => $item ) {
                    $parts = [ ( $index + 1 ) . ') ' . $item['name'], 'السعر: ' . ( $item['price'] !== '' ? $item['price'] : 'غير محدد' ), 'التوفر: ' . $item['stock'] ];
                    if ( $item['brand'] !== '' ) $parts[] = 'العلامة: ' . $item['brand'];
                    if ( $item['category'] !== '' ) $parts[] = 'القسم: ' . $item['category'];
                    if ( $item['rating'] > 0 ) $parts[] = 'التقييم: ' . number_format_i18n( $item['rating'], 1 ) . ' (' . $item['reviews'] . ' مراجعة)';
                    if ( $item['sale'] ) $parts[] = 'عليه تخفيض';
                    if ( ! empty( $item['attributes'] ) ) $parts[] = implode( '، ', $item['attributes'] );
                    if ( $item['type'] === 'variable' ) $parts[] = 'منتج متعدد الخيارات؛ يلزم اختيار المتغير قبل الشراء';
                    $lines[] = implode( ' | ', $parts );

                    if ( $item['stock'] === 'غير متوفر حالياً' ) {
                        $alternatives = Service_Smart_Search::find_alternatives_for_product( $item['id'], 2 );
                        if ( ! empty( $alternatives ) ) {
                            $lines[] = 'بدائل متاحة للمنتج غير المتوفر «' . $item['name'] . '»: ' . implode( '، ', array_map( function( $alternative ) {
                                $reason = ! empty( $alternative['alternative_reasons'] ) ? ' (' . implode( '، ', $alternative['alternative_reasons'] ) . ')' : '';
                                return sanitize_text_field( (string) ( $alternative['name'] ?? 'منتج' ) ) . $reason;
                            }, $alternatives ) );
                            $alternative_products = array_merge( $alternative_products, $alternatives );
                        } else {
                            $lines[] = 'لم أعثر على بديل متاح مطابق بشكل كافٍ لهذا المنتج حالياً.';
                        }
                    }
                }
                $lines[] = 'الأفضل يعتمد على أولويتك: السعر، التقييم، التوفر أو المواصفات. أخبرني بما يهمك لأرشح لك الأنسب.';
                $cards = array_merge( $comparison_products, $alternative_products );
                $unique_cards = [];
                $seen_card_ids = [];
                foreach ( $cards as $card ) {
                    $card_id = absint( $card['id'] ?? 0 );
                    if ( ! $card_id || isset( $seen_card_ids[ $card_id ] ) ) continue;
                    $seen_card_ids[ $card_id ] = true;
                    $unique_cards[] = $card;
                }
                return self::chat_response( implode( "\n", $lines ), self::format_products( array_slice( $unique_cards, 0, 6 ) ), $known_context, $conversation_state );
            }
            return self::chat_response( 'لم أعثر على منتجين سابقين على الأقل لمقارنتهما. اطلب مني عرض المنتجات أولاً، ثم اكتب: قارن بينها.', [], $known_context, $conversation_state );
        }

        // 6) Handle clear customer-service policy/handoff turns before intent analysis (no classifier LLM call).
        if ( class_exists( 'SA_Customer_Service_Composer' ) && SA_Customer_Service_Composer::is_service_turn( $user_message_only ) ) {
            $service = SA_Customer_Service_Composer::compose( $user_message_only, $history, [], '', [] );
            if ( ( $service['path'] ?? '' ) !== 'engine' ) {
                return self::chat_response( $service['reply'] ?? '', [], $known_context, $conversation_state );
            }
        }

        // 6.5) Hierarchical WooCommerce Category & Sub-Category Intent Routing (Site Web Chat).
        if ( class_exists( 'SA_Category_Intent_Service' ) && SA_Category_Intent_Service::is_available() && '' !== trim( (string) $user_message_only ) ) {
            $web_active_ctx = is_array( $conversation_state['active_context'] ?? null )
                ? $conversation_state['active_context']
                : [];
            $web_config = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
            $cat_res = SA_Category_Intent_Service::process_turn( $user_message_only, $web_active_ctx, $web_config );
            if ( is_array( $cat_res ) && ! empty( $cat_res['handled'] ) ) {
                $next_active = is_array( $cat_res['active_context'] ?? null )
                    ? $cat_res['active_context']
                    : $web_active_ctx;
                $web_known = is_array( $next_active['filters'] ?? null ) ? $next_active['filters'] : [];
                if ( ! empty( $next_active['gender'] ) ) {
                    $web_known['gender'] = $next_active['gender'];
                }
                $web_ctx_out = [
                    'type'  => $next_active['product_type'] ?? ( $known_context['type'] ?? null ),
                    'known' => $web_known,
                ];
                $web_state_out = array_merge( $conversation_state, [
                    'last_product_ids' => (array) ( $next_active['last_product_ids'] ?? [] ),
                    'active_context'   => $next_active,
                ] );
                $formatted_web_products = ! empty( $cat_res['products'] )
                    ? self::format_products( array_slice( (array) $cat_res['products'], 0, $card_max_products ) )
                    : [];
                $web_intent = (string) ( $cat_res['intent'] ?? '' );
                $include_cat_card = ! empty( $cat_res['category_card'] ) && ! empty( $card_tpl['show_category_card'] ) && (
                    ! empty( $cat_res['show_category_card'] )
                    || ! empty( $cat_res['product_not_found'] )
                    || in_array( $web_intent, [ SA_Category_Intent_Service::INTENT_CATEGORY_BROWSE, SA_Category_Intent_Service::INTENT_CATEGORY_LINK ], true )
                );
                $formatted_alts = ! empty( $cat_res['alternatives'] )
                    ? self::format_products( array_slice( (array) $cat_res['alternatives'], 0, $card_max_products ) )
                    : [];
                $cat_question = ( ! empty( $cat_res['clarification_needed'] ) && ! empty( $cat_res['candidates'] ) && class_exists( 'SA_QTM_Channel_Adapter' ) )
                    ? SA_QTM_Channel_Adapter::build_clarification_question_from_candidates( (array) $cat_res['candidates'], (string) ( $cat_res['reply'] ?? '' ) )
                    : null;
                return self::chat_response(
                    (string) ( $cat_res['reply'] ?? '' ),
                    $formatted_web_products,
                    $web_ctx_out,
                    $web_state_out,
                    [
                        'intent'                 => $cat_res['intent'] ?? null,
                        'search_stage'           => (string) ( $cat_res['search_stage'] ?? '' ),
                        'category_id'            => $cat_res['category_id'] ?? null,
                        'category_name'          => $cat_res['category_name'] ?? null,
                        'category_url'           => $cat_res['category_url'] ?? null,
                        'category_image'         => (string) ( $cat_res['category_image'] ?? '' ),
                        'parent_category_id'     => $cat_res['parent_category_id'] ?? null,
                        'parent_category_name'   => $cat_res['parent_category_name'] ?? null,
                        'category_path'          => $cat_res['category_path'] ?? null,
                        'category_level'         => (int) ( $cat_res['category_level'] ?? 0 ),
                        'clarification_needed'   => ! empty( $cat_res['clarification_needed'] ),
                        'clarifying_question'    => (string) ( $cat_res['clarifying_question'] ?? '' ),
                        'medical_safety_applied' => ! empty( $cat_res['medical_safety_applied'] ),
                        'question'               => $cat_question,
                        'matched_via_synonym'    => ! empty( $cat_res['matched_via_synonym'] ),
                        'product_not_found'      => ! empty( $cat_res['product_not_found'] ),
                        'product_found'          => array_key_exists( 'product_found', $cat_res ) ? $cat_res['product_found'] : null,
                        'product_availability'   => (string) ( $cat_res['product_availability'] ?? '' ),
                        'exact_product_matched'  => ! empty( $cat_res['exact_product_matched'] ),
                        'requested_product'      => (string) ( $cat_res['requested_product'] ?? $cat_res['requested_product_name'] ?? '' ),
                        'requested_product_name' => (string) ( $cat_res['requested_product_name'] ?? '' ),
                        'requested_product_id'   => $cat_res['requested_product_id'] ?? null,
                        'selected_product_id'    => $cat_res['selected_product_id'] ?? null,
                        'category_card'          => $include_cat_card ? $cat_res['category_card'] : null,
                        'show_category_card'     => $include_cat_card,
                        'alternatives'           => $formatted_alts,
                        'alternatives_count'     => (int) ( $cat_res['alternatives_count'] ?? count( $formatted_alts ) ),
                        'recommendation_reason'  => (string) ( $cat_res['recommendation_reason'] ?? '' ),
                        'sort_options'           => (array) ( $cat_res['sort_options'] ?? [ 'relevance', 'price_asc', 'rating_desc', 'sales_desc', 'newest' ] ),
                        'display_options'        => (array) ( $cat_res['display_options'] ?? [ 'cards', 'compact_list', 'text' ] ),
                        'active_sort'            => (string) ( $cat_res['active_sort'] ?? 'relevance' ),
                        'display_mode'           => (string) ( $cat_res['display_mode'] ?? 'cards' ),
                    ]
                );
            }
        }

        // 7) Analyze shopping/project/cart intent (existing engine remains unchanged).
        $analysis = Service_Conversation_Analyzer::analyze( $message, $history, $known_context, $conversation_state );
        $context_out = [
            'type'  => $analysis['type'] ?? ( $known_context['type'] ?? null ),
            'known' => is_array( $analysis['known'] ?? null ) ? $analysis['known'] : ( $known_context['known'] ?? [] ),
        ];
        $state_out = is_array( $analysis['conversation_state'] ?? null )
            ? Service_Conversation_Analyzer::sanitize_conversation_state( $analysis['conversation_state'] )
            : $conversation_state;

        if ( ! empty( $analysis['error'] ) ) {
            return self::chat_response( $analysis['reply_text'] ?? 'عذراً، واجهت مشكلة مؤقتة.', [], $context_out, $state_out, [ 'error_code' => 'sa_analyzer_error' ] );
        }

        if ( in_array( $analysis['action'], [ 'chitchat', 'refuse' ], true ) ) {
            return self::chat_response( $analysis['reply_text'] ?: 'كيف يمكنني مساعدتك؟', [], $context_out, $state_out );
        }

        if ( $analysis['action'] === 'ask' ) {
            $ask_text = $analysis['question_text'] ?: 'هل يمكنك توضيح طلبك؟';
            $q_payload = class_exists( 'SA_QTM_Channel_Adapter' )
                ? SA_QTM_Channel_Adapter::build_question_payload( $analysis['question_meta'] ?? [], $ask_text )
                : null;
            return self::chat_response(
                $ask_text,
                [],
                $context_out,
                $state_out,
                [
                    'question'        => $q_payload,
                    'question_meta'   => $analysis['question_meta'] ?? null,
                    'question_source' => $analysis['question_source'] ?? null,
                    'memory'          => $analysis['memory'] ?? ( $state_out['qtm_memory'] ?? [] ),
                    'sort_override'   => $analysis['sort_override'] ?? '',
                ]
            );
        }

        if ( in_array( $analysis['action'], [ 'plan_cart', 'build_cart' ], true ) ) {
            return self::handle_kitchen_cart( $analysis['action'], $context_out, $state_out );
        }

        // 6) Search
        $type = $analysis['type'];
        $search_known = is_array( $analysis['known'] ) ? $analysis['known'] : [];
        if ( $type === null && empty( $search_known['name_contains'] ) ) {
            if ( class_exists( 'SA_Agent_Core' ) && class_exists( 'SA_Unified_Product_Search' ) ) {
                $active_ctx_web = is_array( $conversation_state['active_context'] ?? null ) ? $conversation_state['active_context'] : [];
                $need_web = SA_Agent_Core::analyze_need( [
                    'message'        => $user_message_only,
                    'active_context' => $active_ctx_web,
                ] );
                if ( SA_Unified_Product_Search::should_handle_turn( $need_web, [], $active_ctx_web ) ) {
                    $u_web = SA_Unified_Product_Search::search( $need_web, $active_ctx_web );
                    if ( is_array( $u_web ) && ! empty( $u_web['handled'] ) ) {
                        $next_active_u = is_array( $u_web['active_context'] ?? null ) ? $u_web['active_context'] : $active_ctx_web;
                        $web_ctx_u = [
                            'type'  => $next_active_u['product_type'] ?? null,
                            'known' => is_array( $next_active_u['filters'] ?? null ) ? $next_active_u['filters'] : [],
                        ];
                        $web_state_u = array_merge( $conversation_state, [
                            'last_product_ids' => (array) ( $next_active_u['last_product_ids'] ?? [] ),
                            'active_context'   => $next_active_u,
                        ] );
                        $formatted_u_products = ! empty( $u_web['products'] )
                            ? self::format_products( array_slice( (array) $u_web['products'], 0, $card_max_products ) )
                            : [];
                        $formatted_u_alts = ! empty( $u_web['alternatives'] )
                            ? self::format_products( array_slice( (array) $u_web['alternatives'], 0, $card_max_products ) )
                            : [];
                        return self::chat_response(
                            (string) ( $u_web['reply'] ?? '' ),
                            $formatted_u_products,
                            $web_ctx_u,
                            $web_state_u,
                            [
                                'intent'                 => $u_web['intent'] ?? 'PRODUCT_SEARCH',
                                'search_stage'           => (string) ( $u_web['search_stage'] ?? '' ),
                                'category_id'            => $u_web['category_id'] ?? null,
                                'category_name'          => $u_web['category_name'] ?? null,
                                'category_url'           => $u_web['category_url'] ?? null,
                                'category_image'         => (string) ( $u_web['category_image'] ?? '' ),
                                'parent_category_id'     => $u_web['parent_category_id'] ?? null,
                                'parent_category_name'   => $u_web['parent_category_name'] ?? null,
                                'category_path'          => $u_web['category_path'] ?? null,
                                'category_level'         => (int) ( $u_web['category_level'] ?? 0 ),
                                'clarification_needed'   => ! empty( $u_web['clarification_needed'] ),
                                'clarifying_question'    => (string) ( $u_web['clarifying_question'] ?? '' ),
                                'medical_safety_applied' => ! empty( $u_web['medical_safety_applied'] ),
                                'category_card'          => $u_web['category_card'] ?? null,
                                'show_category_card'     => ! empty( $u_web['show_category_card'] ),
                                'alternatives'           => $formatted_u_alts,
                                'alternatives_count'     => (int) ( $u_web['alternatives_count'] ?? count( $formatted_u_alts ) ),
                                'recommendation_reason'  => (string) ( $u_web['recommendation_reason'] ?? '' ),
                            ]
                        );
                    }
                }
            }
            return self::chat_response( 'ماذا تبحث عنه بالضبط؟ (ساعة، عطر، حذاء، ...)', [], $context_out, $state_out );
        }

        $conversation_budget_max = $search_known['budget_max'] ?? null;
        unset( $search_known['budget_raw'], $search_known['budget'], $search_known['budget_max'], $search_known['budget_sort'] );
        $profile_preferences = self::profile_preferences_for_search();
        foreach ( $profile_preferences as $pref_key => $pref_value ) {
            if ( in_array( $pref_key, [ 'profile_hints', 'disliked_products' ], true ) ) {
                $search_known[ $pref_key ] = array_values( array_unique( array_merge( (array) ( $search_known[ $pref_key ] ?? [] ), (array) $pref_value ) ) );
            } elseif ( ! isset( $search_known[ $pref_key ] ) ) {
                $search_known[ $pref_key ] = $pref_value;
            }
        }
        $profile_budget = self::profile_budget_for_search();
        if ( is_numeric( $conversation_budget_max ) && (float) $conversation_budget_max > 0 ) $search_known['budget_max'] = (float) $conversation_budget_max;
        elseif ( $profile_budget !== null && empty( $search_known['budget_max'] ) ) $search_known['budget_max'] = $profile_budget;
        if ( empty( $search_known['size'] ) ) {
            $cart_size = self::cart_shoe_size();
            if ( $cart_size !== null ) $search_known['size'] = $cart_size;
        }

        $exclude = [];
        if ( ! empty( $analysis['exclude_ids'] ) && is_array( $analysis['exclude_ids'] ) ) {
            $exclude = $analysis['exclude_ids'];
        } elseif ( ( $analysis['intent'] ?? '' ) === 'continue' && ! empty( $state_out['last_product_ids'] ) ) {
            $exclude = $state_out['last_product_ids'];
        }

        if ( $type === null && ! empty( $search_known['name_contains'] ) ) {
            $products = Service_Smart_Search::find_by_name_contains( $search_known['name_contains'], 15, $search_known );
        } else {
            $products = Service_Smart_Search::find( $type, $search_known, $message, 15 );
        }
        if ( ! empty( $exclude ) ) {
            $filtered = Service_Smart_Search::exclude_ids( $products, $exclude );
            if ( ! empty( $filtered ) ) {
                $products = $filtered;
            } else {
                $state_out['pending_action'] = null;
                return self::chat_response(
                    'لا توجد بدائل إضافية مطابقة حالياً. هل تريد تعديل البحث أو تجربة وصف آخر؟',
                    [],
                    $context_out,
                    $state_out
                );
            }
        }

        if ( empty( $products ) ) {
            $budget_max = isset( $search_known['budget_max'] ) && is_numeric( $search_known['budget_max'] )
                ? (float) $search_known['budget_max']
                : 0;

            $empty_reply = $budget_max > 0
                ? 'لم أجد منتجات ضمن ميزانيتك المحفوظة في الملف الشخصي. يمكنك تعديل الميزانية من مستشاري الشخصي أو تجربة وصف آخر.'
                : 'لم أجد منتجات متاحة تطابق طلبك حالياً. هل ترغب بتجربة وصف آخر أو استعراض قسم قريب؟';

            return self::chat_response( $empty_reply, [], $context_out, $state_out );
        }

        $listed = array_slice( $products, 0, ( ( $search_known['kit'] ?? '' ) === 'bridal' ) ? 15 : 8 );
        $has_more = count( $products ) > count( $listed );
        $reply_text = Service_Conversation_Analyzer::recommend( $listed, [
            'type'               => $type,
            'known'              => $analysis['known'],
            'user_message'       => $message,
            'offer_alternatives' => $has_more,
        ] );

        $ids = [];
        foreach ( $listed as $p ) {
            $id = absint( $p['id'] ?? 0 );
            if ( $id ) $ids[] = $id;
        }
        $state_out['last_product_ids'] = array_slice( $ids, 0, 30 );
        if ( $has_more ) {
            $state_out['pending_action'] = 'show_alternatives';
            $state_out['pending_question'] = 'هل تريد رؤية منتجات أخرى؟';
        } else {
            $state_out['pending_action'] = null;
            $state_out['pending_question'] = '';
        }

        $final = self::format_products( array_slice( $listed, 0, $card_max_products ) );
        return self::chat_response( (string) $reply_text, $final, $context_out, $state_out, [
            'memory'        => $analysis['memory'] ?? ( $state_out['qtm_memory'] ?? [] ),
            'sort_override' => $analysis['sort_override'] ?? '',
        ] );
    }

    private static function get_card_template() {
        if ( class_exists( 'SA_Customer_Service_Settings' ) && method_exists( 'SA_Customer_Service_Settings', 'get_card_template_config' ) ) {
            return SA_Customer_Service_Settings::get_card_template_config();
        }
        return [
            'show_product_images' => 1,
            'images_per_product'  => 2,
            'max_products'        => 3,
            'product_cta_mode'    => 'both',
            'view_product_label'  => 'عرض المنتج',
            'add_to_cart_label'   => 'أضف إلى السلة',
            'show_category_card'  => 1,
            'show_category_image' => 1,
            'show_category_count' => 1,
            'category_cta_label'  => 'عرض التصنيف',
        ];
    }

    private static function chat_response( $reply, $products, $context_out, $state_out, $extra = [] ) {
        if ( class_exists( 'SA_Customer_Service_Composer' ) ) $reply = SA_Customer_Service_Composer::style( $reply );
        $tpl = self::get_card_template();
        $payload = [
            'reply'              => (string) $reply,
            'products'           => is_array( $products ) ? $products : [],
            'known_context'      => $context_out,
            'conversation_state' => $state_out,
            'card_template'      => $tpl,
        ];
        if ( is_array( $extra ) && ! empty( $extra ) ) {
            foreach ( $extra as $k => $v ) {
                if ( in_array( $k, [ 'question_meta', 'memory', 'sort_override' ], true ) ) {
                    continue;
                }
                if ( ! array_key_exists( $k, $payload ) ) {
                    $payload[ $k ] = $v;
                }
            }
        }
        if ( empty( $tpl['show_category_card'] ) ) {
            $payload['category_card']      = null;
            $payload['show_category_card'] = false;
        } elseif ( is_array( $payload['category_card'] ?? null ) ) {
            if ( empty( $tpl['show_category_image'] ) ) {
                $payload['category_card']['image'] = '';
                if ( isset( $payload['category_image'] ) ) {
                    $payload['category_image'] = '';
                }
            }
            if ( empty( $tpl['show_category_count'] ) ) {
                unset( $payload['category_card']['product_count'] );
            }
            if ( ! empty( $tpl['category_cta_label'] ) ) {
                $payload['category_card']['cta_label'] = sanitize_text_field( (string) $tpl['category_cta_label'] );
            }
        }
        if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
            $payload = SA_QTM_Channel_Adapter::decorate_payload( $payload, [
                'request_id'      => self::$current_request_meta['request_id'] ?? '',
                'idempotency_key' => self::$current_request_meta['idempotency_key'] ?? '',
                'conversation_id' => self::$current_request_meta['conversation_id'] ?? '',
                'context_out'     => is_array( $context_out ) ? $context_out : [],
                'state_out'       => is_array( $state_out ) ? $state_out : [],
                'extra'           => is_array( $extra ) ? $extra : [],
            ] );
        }
        return new WP_REST_Response( $payload, 200 );
    }

    private static function format_product_attributes( $attributes ) {
        $out = [];
        foreach ( (array) $attributes as $attribute ) {
            if ( ! is_array( $attribute ) ) continue;
            $label = sanitize_text_field( (string) ( $attribute['label'] ?? $attribute['name'] ?? '' ) );
            $values = array_filter( (array) ( $attribute['values'] ?? [] ), 'is_scalar' );
            $value = sanitize_text_field( implode( ', ', array_map( 'strval', $values ) ) );
            $line = trim( $label . ( $value !== '' ? ': ' . $value : '' ) );
            if ( $line !== '' ) $out[] = $line;
            if ( count( $out ) >= 2 ) break;
        }
        return $out;
    }

    private static function format_products( $listed ) {
        $tpl       = self::get_card_template();
        $show_imgs = ! empty( $tpl['show_product_images'] );
        $img_limit = max( 1, min( 4, (int) ( $tpl['images_per_product'] ?? 2 ) ) );
        $final     = [];
        foreach ( (array) $listed as $p ) {
            $product_id = absint( $p['id'] ?? 0 );
            $url = (string) ( $p['url'] ?? '' );
            $safe_url = class_exists( 'Core_Security' )
                ? Core_Security::validate_product_url( $url )
                : ( function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url );

            // Product cards must never expose direct add-to-cart URLs.
            // All cart mutations must pass through the server-side approval token.
            $cart_url = '';
            $ptype = (string) ( $p['product_type'] ?? '' );
            $cart_label = $ptype === 'variable'
                ? 'يتطلب تحديد الخيارات'
                : 'الإضافة بعد التأكيد';

            $imgs = [];
            if ( $show_imgs ) {
                $raw_candidates = [];
                if ( ! empty( $p['image'] ) ) {
                    $raw_candidates[] = (string) $p['image'];
                }
                if ( ! empty( $p['images'] ) && is_array( $p['images'] ) ) {
                    foreach ( $p['images'] as $cand_img ) {
                        $raw_candidates[] = (string) $cand_img;
                    }
                }
                if ( empty( $raw_candidates ) && $product_id > 0 && function_exists( 'wc_get_product' ) && class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) ) {
                    $wc_obj = wc_get_product( $product_id );
                    if ( $wc_obj && is_object( $wc_obj ) ) {
                        $bundle = Service_Smart_Search::resolve_product_image_urls( $wc_obj, 'large' );
                        if ( ! empty( $bundle['images'] ) && is_array( $bundle['images'] ) ) {
                            $raw_candidates = $bundle['images'];
                        }
                    }
                }
                foreach ( $raw_candidates as $raw_img ) {
                    $clean_img = function_exists( 'esc_url_raw' ) ? esc_url_raw( trim( $raw_img ) ) : trim( $raw_img );
                    if ( '' !== $clean_img && preg_match( '#^https?://#i', $clean_img ) && ! in_array( $clean_img, $imgs, true ) ) {
                        $imgs[] = $clean_img;
                    }
                    if ( count( $imgs ) >= $img_limit ) {
                        break;
                    }
                }
            }

            $in_stock = isset( $p['in_stock'] )
                ? (bool) $p['in_stock']
                : ( isset( $p['is_in_stock'] ) ? (bool) $p['is_in_stock'] : null );
            $final[] = [
                'id'                    => $product_id,
                'product_id'            => $product_id,
                'name'                  => sanitize_text_field( (string) ( $p['name'] ?? 'منتج' ) ),
                'url'                   => $safe_url ?: '',
                'price'                 => sanitize_text_field( (string) ( $p['price'] ?? '' ) ),
                'price_numeric'         => isset( $p['price_numeric'] ) ? (float) $p['price_numeric'] : null,
                'currency'              => sanitize_text_field( (string) ( $p['currency'] ?? ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ) ) ),
                'image'                 => $imgs[0] ?? '',
                'images'                => $imgs,
                'short_description'     => sanitize_text_field( (string) ( $p['short_description'] ?? '' ) ),
                'brand'                 => sanitize_text_field( (string) ( $p['brand'] ?? '' ) ),
                'attributes'            => self::format_product_attributes( $p['attributes'] ?? [] ),
                'in_stock'              => $in_stock,
                'stock_status'          => sanitize_text_field( (string) ( $p['stock_status'] ?? ( null === $in_stock ? '' : ( $in_stock ? 'instock' : 'outofstock' ) ) ) ),
                'average_rating'        => isset( $p['average_rating'] ) ? (float) $p['average_rating'] : null,
                'rating_count'          => isset( $p['rating_count'] ) ? absint( $p['rating_count'] ) : null,
                'total_sales'           => isset( $p['total_sales'] ) ? absint( $p['total_sales'] ) : null,
                'relevance_score'       => isset( $p['relevance_score'] ) ? (int) $p['relevance_score'] : null,
                'cart_url'              => $cart_url,
                'cart_label'            => $cart_label,
                'is_alternative'        => ! empty( $p['is_alternative'] ) || ! empty( $p['alternative_for'] ),
                'alternative_for'       => sanitize_text_field( (string) ( $p['alternative_for'] ?? '' ) ),
                'alternative_reasons'   => array_map( 'sanitize_text_field', array_filter( (array) ( $p['alternative_reasons'] ?? [] ), 'is_scalar' ) ),
                'recommendation_reasons'=> array_map( 'sanitize_text_field', array_filter( (array) ( $p['recommendation_reasons'] ?? [] ), 'is_scalar' ) ),
            ];
        }
        return $final;
    }

    /** Return the effective cart-assistant configuration. Fail closed if settings are unavailable. */
    private static function cart_assistant_config() {
        if ( ! class_exists( 'SA_Customer_Service_Settings' ) ) return [];
        $config = SA_Customer_Service_Settings::get_config();
        if ( empty( $config['enabled'] ) || empty( $config['skills']['cart_guidance'] ) ) return [];
        return $config;
    }

    /** Stable identity for a pending cart approval, including WooCommerce guests. */
    private static function cart_approval_identity() {
        if ( function_exists( 'WC' ) && WC() && ( ! WC()->session || ! WC()->cart ) && function_exists( 'wc_load_cart' ) ) wc_load_cart();
        $session_id = '';
        if ( function_exists( 'WC' ) && WC() && WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) {
            $session_id = (string) WC()->session->get_customer_id();
        }
        if ( is_user_logged_in() ) return 'user:' . get_current_user_id() . ( $session_id !== '' ? '|session:' . $session_id : '' );
        return $session_id !== '' ? 'session:' . $session_id : '';
    }

    /** Create a one-time, server-side approval record; client state carries only the opaque token. */
    private static function create_cart_approval( $candidates ) {
        $identity = self::cart_approval_identity();
        if ( $identity === '' ) return '';
        $approved = [];
        foreach ( (array) $candidates as $candidate ) {
            if ( ! is_array( $candidate ) ) continue;
            $id = absint( $candidate['id'] ?? 0 );
            if ( ! $id || isset( $approved[ $id ] ) ) continue;
            $approved[ $id ] = [
                'product_id' => $id,
                'term_id' => absint( $candidate['term_id'] ?? 0 ),
            ];
        }
        if ( empty( $approved ) ) return '';
        $token = strtolower( wp_generate_password( 56, false, false ) );
        $saved = set_transient( 'sa_cart_approval_' . hash( 'sha256', $token ), [
            'identity' => $identity,
            'candidates' => array_values( $approved ),
            'created_at' => time(),
        ], 10 * MINUTE_IN_SECONDS );
        return $saved ? $token : '';
    }

    /** Consume a matching approval exactly once. Never trust product IDs from browser state. */
    private static function consume_cart_approval( $token ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-z0-9]{48,80}$/', $token ) ) return [];
        $token_hash = hash( 'sha256', $token );
        $key = 'sa_cart_approval_' . $token_hash;

        // add_option() is backed by a unique option_name and provides an atomic
        // claim across concurrent requests (get_transient()+delete_transient()
        // alone can allow two simultaneous requests to consume the same token).
        $lock_key = 'sa_cart_approval_lock_' . $token_hash;
        $lock_value = (string) time() . ':' . wp_generate_password( 12, false, false );
        if ( ! add_option( $lock_key, $lock_value, '', false ) ) {
            $existing_lock = (string) get_option( $lock_key, '' );
            $lock_parts = explode( ':', $existing_lock, 2 );
            $lock_time = isset( $lock_parts[0] ) ? (int) $lock_parts[0] : 0;
            if ( $lock_time > 0 && ( time() - $lock_time ) > 60 ) {
                delete_option( $lock_key );
                if ( ! add_option( $lock_key, $lock_value, '', false ) ) return [];
            } else {
                return [];
            }
        }

        try {
            $record = get_transient( $key );
            delete_transient( $key );
            if ( ! is_array( $record ) || empty( $record['identity'] ) || empty( $record['candidates'] ) ) return [];
            if ( ! hash_equals( (string) $record['identity'], self::cart_approval_identity() ) ) return [];
            if ( empty( $record['created_at'] ) || ( time() - (int) $record['created_at'] ) > 10 * MINUTE_IN_SECONDS ) return [];
            $approved = [];
            foreach ( (array) $record['candidates'] as $candidate ) {
                if ( ! is_array( $candidate ) ) continue;
                $id = absint( $candidate['product_id'] ?? 0 );
                if ( ! $id || isset( $approved[ $id ] ) ) continue;
                $approved[ $id ] = [ 'product_id' => $id, 'term_id' => absint( $candidate['term_id'] ?? 0 ) ];
            }
            return array_values( $approved );
        } finally {
            delete_option( $lock_key );
        }
    }

    private static function handle_kitchen_cart( $action, $context_out, $state_out ) {
        $config = self::cart_assistant_config();
        if ( empty( $config ) ) {
            $state_out['pending_action'] = null;
            $state_out['pending_cart_token'] = '';
            return self::chat_response( 'ميزة المساعدة في السلة غير مفعّلة حالياً من إعدادات المتجر.', [], $context_out, $state_out );
        }

        if ( ! class_exists( 'SA_Kitchen_Cart' ) ) {
            return self::chat_response( 'تعذر تجهيز السلة حالياً.', [], $context_out, $state_out );
        }

        // An add is possible only by consuming a one-time approval created by a previous plan.
        if ( $action === 'build_cart' ) {
            if ( empty( $config['permissions']['add_to_cart'] ) ) {
                $state_out['pending_action'] = null;
                $state_out['pending_cart_token'] = '';
                return self::chat_response( 'يمكنني عرض المنتجات المقترحة، لكن الإضافة إلى السلة غير مسموحة حالياً من إعدادات المتجر.', [], $context_out, $state_out );
            }
            $approved_items = self::consume_cart_approval( $state_out['pending_cart_token'] ?? '' );
            if ( empty( $approved_items ) ) {
                $state_out['pending_cart_token'] = '';
                $state_out['pending_action'] = null;
                return self::create_kitchen_cart_plan( $context_out, $state_out, $state_out['last_product_ids'] ?? [] );
            }
            $approved_ids = array_column( $approved_items, 'product_id' );
            $term_by_product = [];
            foreach ( $approved_items as $approved_item ) $term_by_product[ absint( $approved_item['product_id'] ) ] = absint( $approved_item['term_id'] ?? 0 );
            $candidates = SA_Kitchen_Cart::candidates_from_ids( $approved_ids );
            foreach ( $candidates as &$candidate ) {
                $candidate['term_id'] = $term_by_product[ absint( $candidate['id'] ?? 0 ) ] ?? 0;
            }
            unset( $candidate );
            $state_out['pending_cart_token'] = '';
            $state_out['pending_action'] = null;
            if ( empty( $candidates ) ) {
                return self::chat_response( 'انتهت صلاحية موافقة السلة أو لم تعد المنتجات متاحة. سأحتاج إلى إعداد خطة جديدة.', [], $context_out, $state_out );
            }
            return self::finish_cart_add( $candidates, $context_out, $state_out, false );
        }

        return self::create_kitchen_cart_plan( $context_out, $state_out );
    }

    /** Build a kitchen plan only; never mutate WooCommerce cart here. */
    private static function create_kitchen_cart_plan( $context_out, $state_out, $preferred_ids = [] ) {
        $groups = SA_Kitchen_Cart::collect_store_groups( 8 );
        $already = $state_out['cart_plan']['added_product_ids'] ?? [];
        $already_terms = $state_out['cart_plan']['added_term_ids'] ?? [];
        $budget = self::profile_budget_for_search();
        $plan = SA_Kitchen_Cart::plan( $groups, $already, $already_terms, $budget );
        $candidates = ! empty( $preferred_ids )
            ? SA_Kitchen_Cart::candidates_from_ids( $preferred_ids, $plan['candidates'] )
            : $plan['candidates'];
        // Consent must cover exactly the products the customer can see and review.
        // Never approve hidden candidates that are omitted from the chat cards.
        $visible_candidates = array_slice( $candidates, 0, 3 );
        $cards = self::format_products( $visible_candidates );
        $ids = [];
        foreach ( $visible_candidates as $product ) {
            $id = absint( $product['id'] ?? 0 );
            if ( $id ) $ids[] = $id;
        }
        $token = self::create_cart_approval( $visible_candidates );
        $state_out['last_product_ids'] = array_slice( $ids, 0, 30 );
        $state_out['pending_cart_token'] = $token;
        $state_out['pending_action'] = $token !== '' ? 'confirm_cart_add' : null;
        $state_out['pending_question'] = $token !== '' ? 'هل تؤكد إضافة المنتجات المعروضة إلى سلة مشترياتك؟' : '';

        if ( empty( $candidates ) ) {
            return self::chat_response( 'لم أجد منتجات متاحة لتكوين سلة مناسبة حالياً. حدّد نوع المنتجات أو التصنيف الذي تريده.', [], $context_out, $state_out );
        }
        $reply = SA_Kitchen_Cart::plan_reply( [ 'candidates' => $visible_candidates, 'skipped_term_ids' => $plan['skipped_term_ids'] ?? [] ] );
        if ( $token === '' ) $reply .= "\n\nتعذر حفظ موافقة آمنة لهذه الجلسة؛ لم تتم إضافة أي منتج.";
        else $reply .= "\n\nلن تتم إضافة المنتجات إلا بعد تأكيدك الصريح خلال 10 دقائق.";
        return self::chat_response( $reply, $cards, $context_out, $state_out );
    }

    private static function finish_cart_add( $candidates, $context_out, $state_out, $kitchen_followup ) {
        $config = self::cart_assistant_config();
        if ( empty( $config ) || empty( $config['permissions']['add_to_cart'] ) ) {
            return self::chat_response( 'لم تتم الإضافة لأن صلاحية المساعدة أو الإضافة إلى السلة غير مفعّلة.', [], $context_out, $state_out );
        }
        if ( function_exists( 'WC' ) && WC() && ( ! WC()->session || ! WC()->cart ) && function_exists( 'wc_load_cart' ) ) wc_load_cart();
        $wc_cart = ( function_exists( 'WC' ) && WC() && WC()->cart ) ? WC()->cart : null;
        if ( ! $wc_cart ) {
            return self::chat_response( 'تعذر تهيئة سلة المتجر. لم تتم إضافة أي منتج؛ حدّث الصفحة وحاول مرة أخرى.', [], $context_out, $state_out );
        }
        $add = SA_Kitchen_Cart::add_candidates( $candidates, $wc_cart );
        foreach ( $add['added'] as $p ) {
            $pid = (int) ( $p['id'] ?? 0 );
            $tid = (int) ( $p['term_id'] ?? 0 );
            if ( $pid && ! in_array( $pid, $state_out['cart_plan']['added_product_ids'], true ) ) {
                $state_out['cart_plan']['added_product_ids'][] = $pid;
            }
            if ( $tid && ! in_array( $tid, $state_out['cart_plan']['added_term_ids'], true ) ) {
                $state_out['cart_plan']['added_term_ids'][] = $tid;
            }
        }
        foreach ( $add['failed'] as $p ) {
            $tid = (int) ( $p['term_id'] ?? 0 );
            if ( $tid && ! in_array( $tid, $state_out['cart_plan']['failed_term_ids'], true ) ) {
                $state_out['cart_plan']['failed_term_ids'][] = $tid;
            }
        }
        if ( $kitchen_followup ) {
            $state_out['pending_action'] = 'ask_next_kitchen_term';
            $state_out['pending_question'] = 'هل تريد إضافة تصنيف مطبخ آخر (مثل التخزين أو الأواني)؟';
        } else {
            $state_out['pending_action'] = null;
            $state_out['pending_question'] = '';
        }
        $shown = ! empty( $add['added'] ) ? $add['added'] : $candidates;
        $cards = self::format_products( array_slice( $shown, 0, 3 ) );
        if ( ! empty( $add['needs_session'] ) && ! empty( $add['add_urls'] ) ) {
            foreach ( $cards as $i => $card ) {
                $id = (int) ( $card['id'] ?? 0 );
                foreach ( $add['add_urls'] as $u ) {
                    if ( (int) ( $u['id'] ?? 0 ) === $id && ! empty( $u['url'] ) ) {
                        $cards[ $i ]['cart_url'] = $u['url'];
                    }
                }
            }
        }
        return self::chat_response( SA_Kitchen_Cart::add_reply( $add ), $cards, $context_out, $state_out );
    }
}