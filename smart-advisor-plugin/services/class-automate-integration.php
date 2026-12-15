<?php
/**
 * AutoMate AI cooperation API.
 * AutoMate owns live conversation context; Smart Advisor stores only approved
 * durable domain-scoped facts keyed by customer_key, never raw chat history.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_AutoMate_Integration {
    const MEMORY_KEY = 'automate_memory_summary';
    const MAX_MEMORY_BYTES = 6000;
    const MAX_ITEMS_PER_LIST = 30;
    const MAX_ITEM_LENGTH = 240;

    /**
     * Supported memory domains (matching Smart Advisor commerce verticals + general fallback).
     */
    const SUPPORTED_DOMAINS = [
        'general',
        'perfumes',
        'skincare',
        'shoes',
        'watches',
        'electronics',
        'fashion',
        'home_kitchen',
    ];

    /**
     * Domain keyword map used to route flat preference/interest/constraint strings
     * into durable per-domain buckets without losing cross-domain context.
     */
    private static function domain_keywords() {
        return [
            'perfumes' => [
                'عطر', 'عطور', 'عود', 'مسك', 'عنبر', 'بخور', 'فواح', 'ثبات', 'او دي بارفان',
                'أو دي بارفان', 'تواليت', 'خشبي', 'زهري', 'شرقي', 'سبايسي', 'فانيلا',
                'perfume', 'fragrance', 'cologne', 'oud', 'musk', 'amber', 'scent', 'edp', 'edt',
            ],
            'skincare' => [
                'بشرة', 'البشرة', 'بشره', 'البشره', 'جلد', 'كريم', 'سيروم', 'غسول', 'مرطب',
                'واقي شمس', 'حب الشباب', 'حبوب', 'تفتيح', 'تصبغات', 'دهنية', 'جافة', 'مختلطة',
                'حساسة', 'عناية', 'شعر', 'تساقط', 'قشرة', 'ماسك', 'تونر',
                'skincare', 'skin', 'serum', 'cleanser', 'moisturizer', 'sunscreen', 'acne', 'hair',
            ],
            'shoes' => [
                'حذاء', 'احذية', 'أحذية', 'جزمة', 'جزم', 'سنيكرز', 'كوتشي', 'صندل', 'كعب',
                'نعل', 'نمرة', 'مقاس حذاء', 'حذاء رياضي', 'جري', 'shoe', 'shoes', 'sneaker', 'boots',
            ],
            'watches' => [
                'ساعة', 'ساعات', 'ميناء', 'سير', 'اوتوماتيك', 'كوارتز', 'مقاوم للماء',
                'watch', 'watches', 'strap', 'chronograph', 'smartwatch', 'ساعة ذكية',
            ],
            'electronics' => [
                'جوال', 'هاتف', 'موبايل', 'ايفون', 'سامسونج', 'لابتوب', 'كمبيوتر', 'شاشة',
                'سماعة', 'سماعات', 'شاحن', 'بطارية', 'باور بانك', 'كابل', 'تخزين', 'رام',
                'electronics', 'phone', 'smartphone', 'laptop', 'headphone', 'charger', 'usb', 'android', 'ios',
            ],
            'fashion' => [
                'ملابس', 'ثوب', 'قميص', 'بنطلون', 'فستان', 'عباية', 'جاكيت', 'تيشيرت',
                'قماش', 'قطن', 'صوف', 'مقاس ملابس', 'fashion', 'clothing', 'shirt', 'dress', 'jacket',
            ],
            'home_kitchen' => [
                'مطبخ', 'مطابخ', 'منزل', 'أثاث', 'ديكور', 'غسالة', 'ثلاجة', 'فرن', 'خلاط',
                'قهوة', 'ادوات مطبخ', 'تأثيث', 'مشروع مطبخ', 'kitchen', 'home', 'appliance', 'cookware',
            ],
        ];
    }

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        $base = '/whatsapp/assistant';
        register_rest_route( 'smart-advisor/v1', $base . '/capabilities', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'capabilities' ],
            'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/knowledge', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'knowledge' ],
            'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/memory', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'memory' ],
            'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/account-action', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'account_action' ],
            'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/rules', [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'get_rules' ],
                'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'sync_rules' ],
                'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
            ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/rules/(?P<rule_id>[A-Za-z0-9_.:-]+)', [
            'methods'             => 'DELETE',
            'callback'            => [ __CLASS__, 'delete_rule' ],
            'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', $base . '/quality-telemetry', [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'get_quality_telemetry' ],
                'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'record_quality_telemetry' ],
                'permission_callback' => [ 'SA_WhatsApp_Reply', 'permission' ],
            ],
        ] );
    }

    private static function config() {
        return class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
    }

    private static function enabled( $feature ) {
        $c = self::config();
        return ! empty( $c['integration_enabled'] ) && ! empty( $c[ $feature ] );
    }

    private static function ensure_schema() {
        if ( class_exists( 'SA_Customer_Database' ) ) {
            SA_Customer_Database::maybe_upgrade();
        }
    }

    private static function respond( $data, $status = 200, $replayed = false, $extra_headers = [] ) {
        $resp = new WP_REST_Response( $data, (int) $status );
        $resp->header( 'Idempotency-Supported', 'true' );
        if ( $replayed ) {
            $resp->header( 'Idempotency-Replayed', 'true' );
        }
        foreach ( $extra_headers as $h_name => $h_val ) {
            $resp->header( $h_name, (string) $h_val );
        }
        return $resp;
    }

    private static function attach_diag( $request, array $payload, $operation, $path, $stage, $http_status = 200, $memory_status = '', $duplicate = false ) {
        $trace_id = class_exists( 'SA_Diagnostic_Logger' ) ? SA_Diagnostic_Logger::extract_trace_id( $request ) : '';
        $err_code = (string) ( $payload['error_code'] ?? '' );
        $steps = [ 'wp_received', 'auth_verified', $stage, 'response_sent' ];
        $payload['auth_status'] = 'accepted';
        $payload['diagnostic_trace'] = [
            'trace_id'           => $trace_id,
            'auth_status'        => 'accepted',
            'stage'              => $stage,
            'engine'             => '',
            'fallback_triggered' => false,
            'error_code'         => $err_code,
            'memory_status'      => $memory_status,
            'duplicate_blocked'  => (bool) $duplicate,
            'empty_reply'        => false,
            'steps'              => $steps,
        ];
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            $ok_flag = isset( $payload['ok'] ) ? (bool) $payload['ok'] : ( $http_status < 400 );
            $anomalies = [];
            if ( ! $ok_flag && 200 === (int) $http_status ) {
                $anomalies[] = 'HTTP_200_LOGICAL_FAILURE';
            }
            if ( 'failed' === $memory_status ) {
                $anomalies[] = 'MEMORY_RETRIEVAL_FAILED';
            }
            if ( $duplicate ) {
                $anomalies[] = 'DUPLICATE_MESSAGE_OR_REPLY';
            }
            SA_Diagnostic_Logger::log_event( [
                'trace_id'          => $trace_id,
                'operation'         => $operation,
                'method'            => 'GET' === strtoupper( $operation ) ? 'GET' : 'POST',
                'path'              => $path,
                'http_status'       => (int) $http_status,
                'auth_state'        => 'SERVER_ACCEPTED',
                'stage'             => $stage,
                'error_code'        => $err_code,
                'short_description' => (string) ( $payload['error'] ?? $payload['message'] ?? ( $ok_flag ? 'تم تنفيذ العملية بنجاح' : 'تعذر إتمام العملية' ) ),
                'outcome'           => $ok_flag ? ( $duplicate ? 'UNKNOWN' : 'SUCCESS' ) : 'FAILURE',
                'anomalies'         => $anomalies,
                'steps'             => $steps,
            ] );
        }
        return $payload;
    }

    // -------------------------------------------------------------------------
    // 1. Capabilities Endpoint (GET /whatsapp/assistant/capabilities)
    // -------------------------------------------------------------------------

    public static function capabilities( $request = null ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }

        $cs = class_exists( 'SA_Customer_Service_Settings' ) ? SA_Customer_Service_Settings::get_config() : [];
        $knowledge_enabled = (bool) self::enabled( 'knowledge_enabled' );
        $memory_enabled = (bool) self::enabled( 'memory_sync_enabled' );
        $has_registration = class_exists( 'SA_WhatsApp_Registration' );
        $has_magic_login = class_exists( 'SA_WhatsApp_Magic_Link' );
        $account_actions_enabled = (bool) ( $has_registration || $has_magic_login );
        $store_name = function_exists( 'get_bloginfo' )
            ? trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) )
            : '';

        $card_tpl = self::resolve_card_template();
        $rules_state = self::read_rules_state();
        $payload = self::attach_diag( $request, [
            'ok'                      => true,
            'integration'             => 'automate_smart_cooperation',
            'version'                 => defined( 'MBA_VERSION' ) ? MBA_VERSION : '6.5.7',
            'store_name'              => $store_name,
            // Boolean capability flags expected directly by AutoMate SmartAdvisorClient:
            'knowledge'               => $knowledge_enabled,
            'knowledge_enabled'       => $knowledge_enabled,
            'memory'                  => $memory_enabled,
            'memory_enabled'          => $memory_enabled,
            'account_actions'         => $account_actions_enabled,
            'account_actions_enabled' => $account_actions_enabled,
            'consent_required'        => true,
            'rules_sync'              => true,
            'rules_count'             => count( $rules_state['rules'] ),
            'rules_revision'          => (int) $rules_state['revision'],
            'active_context_sync'     => true,
            'reply_quality_grounding' => true,
            'quality_telemetry'       => true,
            'qtm_api_version'         => '1.1',
            'structured_questions'    => true,
            'native_tool_calling'     => true,
            'multi_product_images'    => true,
            'card_template'           => $card_tpl,
            // Descriptive metadata:
            'conversation_owner'      => 'automate_ai',
            'live_history_storage'    => false,
            'durable_memory'          => $memory_enabled,
            'knowledge_lookup'        => $knowledge_enabled,
            'account_actions_detail'  => [
                'registration' => $has_registration,
                'magic_login'  => $has_magic_login,
            ],
            'supported_domains'       => self::SUPPORTED_DOMAINS,
            'skills'                  => [
                'product_search'    => ! isset( $cs['skills']['product_search'] ) || ! empty( $cs['skills']['product_search'] ),
                'offers_discounts'  => ! isset( $cs['skills']['offers_discounts'] ) || ! empty( $cs['skills']['offers_discounts'] ),
                'store_policies'    => true,
                'store_location'    => true,
                'customer_projects' => $memory_enabled,
            ],
            'memory_contract'         => [
                'summary_only'              => true,
                'multi_domain'              => true,
                'keyed_by'                  => 'customer_key',
                'max_bytes'                 => self::MAX_MEMORY_BYTES,
                'requires_customer_consent' => true,
            ],
        ], 'sa_capabilities', '/wp-json/smart-advisor/v1/whatsapp/assistant/capabilities', 'auth_verified', 200 );

        return self::respond( $payload, 200 );
    }

    private static function resolve_card_template() {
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

    private static function normalize_products_with_template( array $products, array $tpl ) {
        if ( class_exists( 'SA_Customer_Service_Settings' ) && method_exists( 'SA_Customer_Service_Settings', 'apply_card_template_to_products' ) ) {
            return SA_Customer_Service_Settings::apply_card_template_to_products( $products, $tpl );
        }
        $limit = max( 1, min( 5, (int) ( $tpl['max_products'] ?? 3 ) ) );
        return array_slice( $products, 0, $limit );
    }

    private static function normalize_category_card_with_template( $card, array $tpl ) {
        if ( empty( $tpl['show_category_card'] ) || ! is_array( $card ) ) {
            return null;
        }
        if ( empty( $tpl['show_category_image'] ) ) {
            $card['image'] = '';
        }
        if ( empty( $tpl['show_category_count'] ) ) {
            unset( $card['product_count'] );
        }
        if ( ! empty( $tpl['category_cta_label'] ) ) {
            $card['cta_label'] = sanitize_text_field( (string) $tpl['category_cta_label'] );
        }
        return $card;
    }

    // -------------------------------------------------------------------------
    // 2. Durable Multi-Domain Memory Endpoint (POST /whatsapp/assistant/memory)
    // -------------------------------------------------------------------------

    public static function memory( $request ) {
        if ( ! self::enabled( 'memory_sync_enabled' ) ) {
            return new WP_Error( 'sa_memory_disabled', 'مزامنة الذاكرة غير مفعّلة.', [ 'status' => 403 ] );
        }
        self::ensure_schema();

        $action = sanitize_key( (string) $request->get_param( 'action' ) );
        if ( '' === $action ) {
            $action = 'get';
        }
        if ( ! in_array( $action, [ 'get', 'save', 'delete' ], true ) ) {
            return new WP_Error( 'sa_memory_invalid_action', 'عملية الذاكرة غير مدعومة.', [ 'status' => 400 ] );
        }

        // Strict guard: never accept raw chat transcripts/histories.
        foreach ( [ 'messages', 'turns', 'history', 'chat_log', 'transcript' ] as $forbidden ) {
            if ( null !== $request->get_param( $forbidden ) ) {
                return new WP_Error( 'sa_raw_history_forbidden', 'لا يُسمح بتخزين سجل المحادثات الخام في الذاكرة الدائمة.', [ 'status' => 400 ] );
            }
        }

        $identity = self::resolve_identity( $request );
        if ( is_wp_error( $identity ) ) {
            return $identity;
        }
        $customer_key = $identity['customer_key'];
        $phone        = $identity['phone'];
        $user_id      = $identity['user_id'];
        $domain_param = self::normalize_domain_filter( $request->get_param( 'domain' ) );

        // Delete is a privacy operation: allowed even after consent revocation.
        if ( 'delete' === $action ) {
            $deleted = self::delete_customer_memory( $customer_key, $user_id, $domain_param );
            if ( false === $deleted ) {
                return new WP_Error( 'sa_memory_delete_failed', 'تعذر حذف خلاصة الذاكرة.', [ 'status' => 500 ] );
            }
            $remaining = self::read_domain_memory( $customer_key, $user_id, 'all' );
            return self::respond( [
                'ok'               => true,
                'success'          => true,
                'deleted'          => true,
                'domain'           => $domain_param ?: 'all',
                'consent_required' => false,
                'revision'         => (int) ( $remaining['revision'] ?? 0 ),
                'memory'           => $remaining['memory'],
            ], 200 );
        }

        // Respect WordPress-level consent revocation when linked to a registered account.
        if ( self::is_wp_consent_revoked( $user_id ) ) {
            return self::respond( [
                'ok'               => false,
                'found'            => true,
                'consent_required' => true,
                'revision'         => 0,
                'memory'           => null,
                'error'            => 'تم سحب موافقة حفظ التفضيلات من ملف العميل.',
            ], 200 );
        }

        $current_state = self::read_domain_memory( $customer_key, $user_id, $domain_param ?: 'all' );
        $current_revision = (int) $current_state['revision'];

        if ( 'save' === $action ) {
            $consent_confirmed = self::has_save_consent( $request, $user_id, $current_state['consent_granted'] );
            if ( ! $consent_confirmed ) {
                return self::respond( [
                    'ok'               => false,
                    'found'            => $current_state['found'],
                    'consent_required' => true,
                    'revision'         => $current_revision,
                    'memory'           => null,
                    'error'            => 'موافقة العميل مطلوبة قبل حفظ الذاكرة الدائمة.',
                ], 200 );
            }

            $raw_memory = $request->get_param( 'memory' );
            if ( ! is_array( $raw_memory ) ) {
                return new WP_Error( 'sa_memory_invalid', 'صيغة الذاكرة غير صالحة.', [ 'status' => 400 ] );
            }
            foreach ( [ 'messages', 'turns', 'history', 'chat_log', 'transcript' ] as $forbidden ) {
                if ( array_key_exists( $forbidden, $raw_memory ) ) {
                    return new WP_Error( 'sa_raw_history_forbidden', 'لا يُسمح بتخزين سجل المحادثات الخام في الذاكرة الدائمة.', [ 'status' => 400 ] );
                }
            }

            $event_id = self::resolve_event_id( $request );
            if ( '' !== $event_id && self::is_duplicate_event( $customer_key, $event_id, $current_state['last_event_id'] ) ) {
                return self::respond( [
                    'ok'               => true,
                    'success'          => true,
                    'duplicate'        => true,
                    'consent_required' => false,
                    'revision'         => $current_revision,
                    'memory'           => $current_state['memory'],
                ], 200, true );
            }

            $incoming_revision = absint( $request->get_param( 'revision' ) );
            if ( $current_revision > 0 && $incoming_revision > 0 && $incoming_revision <= $current_revision ) {
                return self::respond( [
                    'ok'               => false,
                    'conflict'         => true,
                    'consent_required' => false,
                    'revision'         => $current_revision,
                    'memory'           => $current_state['memory'],
                    'error'            => 'تعارض في نسخة الذاكرة: توجد نسخة أحدث على الخادم.',
                ], 409 );
            }

            $default_domain = ( '' !== $domain_param && 'all' !== $domain_param ) ? $domain_param : 'general';
            $parsed = self::sanitize_and_partition_memory( $raw_memory, $default_domain );
            if ( is_wp_error( $parsed ) ) {
                return $parsed;
            }

            $new_revision = $incoming_revision > $current_revision ? $incoming_revision : ( $current_revision + 1 );
            $saved = self::persist_domain_memory(
                $customer_key,
                $user_id,
                $phone,
                $parsed,
                $new_revision,
                $event_id
            );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }

            $after = self::read_domain_memory( $customer_key, $user_id, $domain_param ?: 'all' );
            return self::respond( [
                'ok'               => true,
                'success'          => true,
                'saved'            => true,
                'consent_required' => false,
                'revision'         => (int) $after['revision'],
                'updated_at'       => $saved['updated_at'],
                'memory'           => $after['memory'],
            ], 200 );
        }

        // Action = "get": return memory only when consent exists or legacy WP account consented.
        $has_read_consent = $current_state['consent_granted'] || self::has_wp_consent( $user_id );
        if ( $current_state['found'] && ! $has_read_consent ) {
            return self::respond( [
                'ok'               => false,
                'found'            => true,
                'consent_required' => true,
                'revision'         => $current_revision,
                'memory'           => null,
                'error'            => 'موافقة العميل مطلوبة لقراءة الذاكرة الدائمة.',
            ], 200 );
        }

        if ( ! $current_state['found'] && null === $current_state['memory'] ) {
            return self::respond( self::attach_diag( $request, [
                'ok'               => true,
                'found'            => false,
                'consent_required' => false,
                'revision'         => 0,
                'memory'           => null,
            ], 'sa_memory_get', '/wp-json/smart-advisor/v1/whatsapp/assistant/memory', 'context_memory_loaded', 200, 'not_found' ), 200 );
        }

        return self::respond( self::attach_diag( $request, [
            'ok'               => true,
            'found'            => true,
            'consent_required' => false,
            'revision'         => $current_revision,
            'memory'           => $current_state['memory'],
        ], 'sa_memory_get', '/wp-json/smart-advisor/v1/whatsapp/assistant/memory', 'context_memory_loaded', 200, 'loaded' ), 200 );
    }

    // -------------------------------------------------------------------------
    // 3. Store Knowledge & Verified Catalog Endpoint (POST /assistant/knowledge)
    // -------------------------------------------------------------------------

    public static function knowledge( $request ) {
        if ( ! self::enabled( 'knowledge_enabled' ) ) {
            return new WP_Error( 'sa_knowledge_disabled', 'توفير معرفة المتجر غير مفعّل.', [ 'status' => 403 ] );
        }

        $intent     = self::normalize_knowledge_intent( (string) $request->get_param( 'intent' ) );
        $query      = sanitize_text_field( (string) $request->get_param( 'query' ) );
        $limit      = max( 1, min( 8, absint( $request->get_param( 'limit' ) ?: 5 ) ) );
        $is_group   = (bool) rest_sanitize_boolean( $request->get_param( 'is_group' ) );
        $product_id = absint( $request->get_param( 'product_id' ) );
        $raw_pids   = $request->get_param( 'product_ids' );
        $product_ids = is_array( $raw_pids )
            ? array_values( array_unique( array_filter( array_map( 'absint', $raw_pids ) ) ) )
            : [];
        $tool_name  = sanitize_key( (string) $request->get_param( 'tool_name' ) );
        $incoming_ctx = is_array( $request->get_param( 'active_context' ) ) ? $request->get_param( 'active_context' ) : [];
        $raw_exclude = $request->get_param( 'exclude_ids' );
        $exclude_ids = is_array( $raw_exclude )
            ? array_values( array_unique( array_filter( array_map( 'absint', $raw_exclude ) ) ) )
            : [];
        if ( ! empty( $exclude_ids ) ) {
            $existing_shown = is_array( $incoming_ctx['shown_product_ids'] ?? null ) ? $incoming_ctx['shown_product_ids'] : [];
            $incoming_ctx['shown_product_ids'] = array_values( array_unique( array_merge( array_map( 'absint', $existing_shown ), $exclude_ids ) ) );
        }
        $store_name = function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : '';

        $wa_config = self::config();
        $cs = class_exists( 'SA_Customer_Service_Settings' ) ? SA_Customer_Service_Settings::get_config() : [];
        $card_tpl = self::resolve_card_template();
        $tpl_limit = max( 1, min( 5, (int) ( $card_tpl['max_products'] ?? 3 ) ) );

        if ( in_array( $intent, [ 'product_search', 'product_details', 'product_images', 'MORE_PRODUCTS', 'PRODUCT_COMPARE', 'CATEGORY_BROWSE', 'CATEGORY_LINK' ], true ) && ( empty( $wa_config['skills']['product_search'] ) || ( isset( $cs['skills']['product_search'] ) && empty( $cs['skills']['product_search'] ) ) ) ) {
            return new WP_Error( 'sa_product_search_forbidden', 'مهارة البحث عن المنتجات غير مفعّلة.', [ 'status' => 403 ] );
        }
        if ( 'offers' === $intent && ( empty( $wa_config['skills']['offers'] ) || ( isset( $cs['skills']['offers_discounts'] ) && empty( $cs['skills']['offers_discounts'] ) ) ) ) {
            return new WP_Error( 'sa_offers_forbidden', 'مهارة العروض غير مفعّلة.', [ 'status' => 403 ] );
        }

        // Direct O(1) WooCommerce product lookup for get_product_details / get_product_images / compare_products tool calls.
        $target_ids = [];
        if ( $product_id > 0 ) {
            $target_ids[] = $product_id;
        }
        foreach ( $product_ids as $pid_item ) {
            if ( $pid_item > 0 && ! in_array( $pid_item, $target_ids, true ) ) {
                $target_ids[] = $pid_item;
            }
        }
        if ( ! empty( $target_ids ) && function_exists( 'wc_get_product' ) ) {
            $direct_items = [];
            foreach ( array_slice( $target_ids, 0, $limit ) as $tid ) {
                $wc_item = wc_get_product( $tid );
                if ( ! $wc_item || ! is_object( $wc_item ) ) {
                    continue;
                }
                if ( method_exists( $wc_item, 'is_visible' ) && ! $wc_item->is_visible() ) {
                    continue;
                }
                $enriched = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'enrich_product_card' ) )
                    ? Service_Smart_Search::enrich_product_card( $wc_item )
                    : null;
                if ( is_array( $enriched ) ) {
                    $direct_items[] = $enriched;
                }
            }
            if ( ! empty( $direct_items ) ) {
                $direct_items = self::normalize_products_with_template( $direct_items, $card_tpl );
                $summary = self::build_knowledge_summary( $intent, [], $direct_items );
                $direct_payload = self::attach_diag( $request, [
                    'ok'                     => true,
                    'source'                 => 'smart_advisor_woocommerce',
                    'store_name'             => $store_name,
                    'intent'                 => $intent,
                    'tool_name'              => $tool_name,
                    'summary'                => $summary,
                    'facts'                  => [],
                    'categories'             => [],
                    'product_found'          => true,
                    'exact_product_matched'  => ( 1 === count( $direct_items ) ),
                    'selected_product_id'    => (int) ( $direct_items[0]['id'] ?? 0 ),
                    'active_context'         => ! empty( $incoming_ctx ) ? $incoming_ctx : null,
                    'items'                  => $direct_items,
                    'products'               => $direct_items,
                    'card_template'          => $card_tpl,
                    'has_verified_data'      => true,
                    'instruction'            => 'هذه بيانات منتجات موثوقة مباشرة من WooCommerce مع روابطها وصورها. صغ الرد النهائي بدقة في AutoMate AI.',
                ], 'sa_knowledge_direct', '/wp-json/smart-advisor/v1/whatsapp/assistant/knowledge', 'context_memory_loaded', 200 );
                return self::respond( $direct_payload, 200 );
            }
        }

        // Category intent & multi-turn disambiguation for Orchestrator (AutoMate AI).
        // Run category intent engine on catalog/category intents, or on general only if query carries catalog cues.
        $should_run_cat_intent = in_array( $intent, [ 'CATEGORY_BROWSE', 'CATEGORY_LINK', 'product_search', 'product_details', 'product_images', 'MORE_PRODUCTS', 'PRODUCT_COMPARE' ], true )
            || ( 'general' === $intent && ! preg_match( '/(?:عنوان|موقع|ساعات|دوام|توصيل|شحن|استرجاع|استبدال|رقم|هاتف|سياس)/u', $query ) );
        if ( '' !== $query && $should_run_cat_intent && class_exists( 'SA_Category_Intent_Service' ) && SA_Category_Intent_Service::is_available() ) {
            $cat_res = SA_Category_Intent_Service::process_turn( $query, $incoming_ctx, $wa_config );
            if ( is_array( $cat_res ) && ! empty( $cat_res['handled'] ) ) {
                $cat_intent = (string) ( $cat_res['intent'] ?? $intent );
                $is_cat_only = in_array( $cat_intent, [ SA_Category_Intent_Service::INTENT_CATEGORY_BROWSE, SA_Category_Intent_Service::INTENT_CATEGORY_LINK ], true );

                $categories = [];
                $cat_facts  = [];
                if ( ! empty( $cat_res['category_url'] ) && ! empty( $cat_res['category_id'] ) ) {
                    $categories[] = [
                        'id'                   => (int) $cat_res['category_id'],
                        'name'                 => (string) ( $cat_res['category_name'] ?? '' ),
                        'url'                  => (string) $cat_res['category_url'],
                        'parent_id'            => $cat_res['parent_category_id'] ?? null,
                        'parent_name'          => $cat_res['parent_category_name'] ?? null,
                        'category_path'        => $cat_res['category_path'] ?? null,
                        'category_level'       => (int) ( $cat_res['category_level'] ?? 0 ),
                        'product_type'         => $cat_res['product_type'],
                        'gender'               => $cat_res['gender'],
                    ];
                    if ( ! empty( $cat_res['parent_category_name'] ) ) {
                        $cat_facts[] = 'التصنيف الفرعي المناسب: ' . (string) $cat_res['category_name'] . ' (ضمن ' . (string) $cat_res['parent_category_name'] . ')';
                    } else {
                        $cat_facts[] = 'التصنيف المناسب: ' . (string) $cat_res['category_name'];
                    }
                    $cat_facts[] = 'رابط التصنيف الموثوق: ' . (string) $cat_res['category_url'];
                } elseif ( ! empty( $cat_res['clarification_needed'] ) && ! empty( $cat_res['candidates'] ) ) {
                    $cand_names = array_map( function( $c ) {
                        return (string) ( $c['name'] ?? '' );
                    }, (array) $cat_res['candidates'] );
                    $cat_facts[] = 'تصنيفات مرشحة للتوضيح: ' . implode( '، ', array_filter( $cand_names ) );
                }

                // For CATEGORY_BROWSE / CATEGORY_LINK: NEVER dump unsolicited product lists!
                $items = $is_cat_only ? [] : self::normalize_products_with_template( array_slice( (array) ( $cat_res['products'] ?? [] ), 0, min( $limit, $tpl_limit ) ), $card_tpl );
                $is_product_not_found = ! empty( $cat_res['product_not_found'] );
                $is_exact_product     = ! empty( $cat_res['exact_product_matched'] );
                $requested_prod_name  = (string) ( $cat_res['requested_product'] ?? $cat_res['requested_product_name'] ?? '' );
                $prod_availability    = (string) ( $cat_res['product_availability'] ?? '' );
                $prod_found           = array_key_exists( 'product_found', $cat_res ) ? $cat_res['product_found'] : null;
                $alternatives         = $is_cat_only ? [] : self::normalize_products_with_template( array_slice( (array) ( $cat_res['alternatives'] ?? [] ), 0, min( $limit, $tpl_limit ) ), $card_tpl );
                if ( 'out_of_stock' === $prod_availability && '' !== $requested_prod_name ) {
                    array_unshift( $cat_facts, 'المنتج المطلوب موجود في المتجر ولكنه منتهي من المخزون حالياً: ' . $requested_prod_name );
                } elseif ( $is_product_not_found && '' !== $requested_prod_name ) {
                    array_unshift( $cat_facts, 'المنتج المطلوب غير متوفر حالياً في المتجر: ' . $requested_prod_name );
                }
                $summary = ! empty( $cat_facts )
                    ? implode( ' | ', $cat_facts )
                    : (string) ( $cat_res['reply'] ?? '' );

                $instruction = $is_cat_only
                    ? ( ! empty( $cat_res['clarification_needed'] )
                        ? 'توجد عدة تصنيفات محتملة. اسأل العميل سؤالاً توضيحياً واحداً بالخيارات المؤكدة فقط دون اختراع روابط.'
                        : 'طلب العميل تصنيفاً أو تصنيفاً فرعياً. أرسل رابط التصنيف الموثوق المحدد مع سؤال واحد مناسب دون سرد قائمة منتجات، وصغ الرد النهائي في AutoMate AI.' )
                    : ( 'out_of_stock' === $prod_availability
                        ? ( 'المنتج المحدد (' . ( '' !== $requested_prod_name ? $requested_prod_name : 'المنتج المطلوب' ) . ') موجود في المتجر ولكنه منتهي من المخزون حالياً. وضّح ذلك بلباقة، ثم أرسل رابط التصنيف الموثوق في سطر مستقل و' . ( ! empty( $alternatives ) ? 'اقترح البدائل المتوفرة (حتى 3 منتجات بروابطها وسبب ترشيحها)' : 'ادعُ العميل لتصفح القسم' ) . ' دون حذف أو اختراع أي رابط.' )
                        : ( $is_product_not_found
                            ? ( 'لم يتوفر المنتج المحدد (' . ( '' !== $requested_prod_name ? $requested_prod_name : 'المنتج المطلوب' ) . ') في المتجر حالياً. اعتذر بلباقة واذكر عدم توفره، ثم أرسل رابط التصنيف الموثوق في سطر مستقل و' . ( ! empty( $alternatives ) ? 'اقترح المنتجات البديلة المتوفرة (حتى 3 منتجات بروابطها وسبب ترشيحها)' : 'ادعُ العميل لتصفح القسم' ) . ' دون حذف أو اختراع أي رابط.' )
                            : ( $is_exact_product && ! empty( $items )
                                ? 'تم العثور على المنتج المحدد المطلوب ومتوفر في المتجر. اعرض بطاقة المنتج المؤكد بسعره وتفاصيله ورابطه الموثوق، وصغ الرد النهائي في AutoMate AI.'
                                : ( ! empty( $items )
                                    ? 'هذه بيانات منتجات موثوقة (حتى 3 منتجات بروابطها). أرسل أسماء وروابط جميع المنتجات المؤكدة المعروضة (حتى 3 روابط منتجات) مع رابط التصنيف الموثوق إن وُجد دون اختصار أو اختراع روابط، وصغ الرد النهائي في AutoMate AI.'
                                    : 'هذه بيانات متجر موثوقة. لا تخترع حقائق أو أسعاراً أو روابط غير موجودة، وصغ الرد النهائي في AutoMate AI.' ) ) ) );

                $cat_question = ( ! empty( $cat_res['clarification_needed'] ) && ! empty( $cat_res['candidates'] ) && class_exists( 'SA_QTM_Channel_Adapter' ) )
                    ? SA_QTM_Channel_Adapter::build_clarification_question_from_candidates( (array) $cat_res['candidates'], (string) ( $cat_res['reply'] ?? '' ) )
                    : null;
                $norm_cat_card = self::normalize_category_card_with_template( $cat_res['category_card'] ?? null, $card_tpl );
                $knowledge_payload = [
                    'ok'                     => true,
                    'source'                 => 'smart_advisor_woocommerce',
                    'store_name'             => $store_name,
                    'intent'                 => $cat_intent,
                    'summary'                => $summary,
                    'facts'                  => $cat_facts,
                    'categories'             => $categories,
                    'candidate_categories'   => (array) ( $cat_res['candidates'] ?? [] ),
                    'clarification_needed'   => ! empty( $cat_res['clarification_needed'] ),
                    'question'               => $cat_question,
                    'matched_via_synonym'    => ! empty( $cat_res['matched_via_synonym'] ),
                    'fallback_to_parent'     => ! empty( $cat_res['fallback_to_parent'] ),
                    'product_not_found'      => $is_product_not_found,
                    'product_found'          => $prod_found,
                    'product_availability'   => $prod_availability,
                    'exact_product_matched'  => $is_exact_product,
                    'requested_product'      => $requested_prod_name,
                    'requested_product_name' => $requested_prod_name,
                    'requested_product_id'   => $cat_res['requested_product_id'] ?? null,
                    'selected_product_id'    => $cat_res['selected_product_id'] ?? null,
                    'category_card'          => $norm_cat_card,
                    'show_category_card'     => null !== $norm_cat_card && ( ! empty( $cat_res['show_category_card'] ) || ! empty( $cat_res['category_card'] ) ),
                    'search_stage'           => (string) ( $cat_res['search_stage'] ?? '' ),
                    'clarifying_question'    => (string) ( $cat_res['clarifying_question'] ?? '' ),
                    'medical_safety_applied' => ! empty( $cat_res['medical_safety_applied'] ),
                    'category_image'         => empty( $card_tpl['show_category_image'] ) ? '' : (string) ( $cat_res['category_image'] ?? '' ),
                    'category_id'            => $cat_res['category_id'],
                    'category_name'          => $cat_res['category_name'],
                    'category_url'           => $cat_res['category_url'],
                    'parent_category_id'     => $cat_res['parent_category_id'] ?? null,
                    'parent_category_name'   => $cat_res['parent_category_name'] ?? null,
                    'category_path'          => $cat_res['category_path'] ?? null,
                    'category_level'         => (int) ( $cat_res['category_level'] ?? 0 ),
                    'product_type'           => $cat_res['product_type'],
                    'gender'                 => $cat_res['gender'],
                    'filters'                => $cat_res['filters'],
                    'alternatives'           => $alternatives,
                    'alternatives_count'     => (int) ( $cat_res['alternatives_count'] ?? count( $alternatives ) ),
                    'recommendation_reason'  => (string) ( $cat_res['recommendation_reason'] ?? '' ),
                    'sort_options'           => (array) ( $cat_res['sort_options'] ?? [ 'relevance', 'price_asc', 'rating_desc', 'sales_desc', 'newest' ] ),
                    'display_options'        => (array) ( $cat_res['display_options'] ?? [ 'cards', 'compact_list', 'text' ] ),
                    'active_sort'            => (string) ( $cat_res['active_sort'] ?? 'relevance' ),
                    'display_mode'           => (string) ( $cat_res['display_mode'] ?? 'cards' ),
                    'context_updated'        => (bool) $cat_res['context_updated'],
                    'active_context'         => $cat_res['active_context'] ?? null,
                    'items'                  => $items,
                    'products'               => $items,
                    'card_template'          => $card_tpl,
                    'has_verified_data'      => ! empty( $categories ) || ! empty( $items ) || ! empty( $cat_res['clarification_needed'] ),
                    'suggested_reply'        => (string) ( $cat_res['reply'] ?? '' ),
                    'instruction'            => $instruction,
                ];
                if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
                    $knowledge_payload = SA_QTM_Channel_Adapter::decorate_payload( $knowledge_payload, [
                        'conversation_id' => SA_QTM_Channel_Adapter::opaque_conversation_id( (string) $request->get_param( 'customer_key' ) ),
                        'context_out'     => [
                            'type'  => $cat_res['product_type'] ?? null,
                            'known' => is_array( $cat_res['filters'] ?? null ) ? $cat_res['filters'] : [],
                        ],
                        'extra'           => [
                            'category_id'  => $cat_res['category_id'] ?? null,
                            'category_url' => $cat_res['category_url'] ?? null,
                            'question'     => $cat_question,
                        ],
                    ] );
                }
                return self::respond( $knowledge_payload, 200 );
            }
        }

        $facts = [];
        if ( in_array( $intent, [ 'store_info', 'store_location', 'shipping_policy', 'returns_policy', 'general' ], true ) ) {
            $facts = self::collect_store_facts( $intent, $cs );
        }

        $products = [];
        $extra_category_card = null;
        $extra_search_meta   = [];
        $can_search_products = in_array( $intent, [ 'product_search', 'product_details', 'product_images', 'MORE_PRODUCTS', 'PRODUCT_COMPARE', 'offers' ], true );
        if ( $can_search_products && function_exists( 'wc_get_products' ) ) {
            if ( in_array( $intent, [ 'product_search', 'product_details', 'product_images' ], true ) && '' !== trim( (string) $query ) && class_exists( 'SA_Unified_Product_Search' ) ) {
                $u_auto = SA_Unified_Product_Search::search( $query, $incoming_ctx, $wa_config );
                if ( is_array( $u_auto ) && ! empty( $u_auto['handled'] ) && ( ! empty( $u_auto['products'] ) || ! empty( $u_auto['category_card'] ) ) ) {
                    $products            = (array) ( $u_auto['products'] ?? [] );
                    $extra_category_card = $u_auto['category_card'] ?? null;
                    $incoming_ctx        = is_array( $u_auto['active_context'] ?? null ) ? $u_auto['active_context'] : $incoming_ctx;
                    $extra_search_meta   = [
                        'search_stage'           => (string) ( $u_auto['search_stage'] ?? '' ),
                        'clarifying_question'    => (string) ( $u_auto['clarifying_question'] ?? '' ),
                        'medical_safety_applied' => ! empty( $u_auto['medical_safety_applied'] ),
                        'suggested_reply'        => (string) ( $u_auto['reply'] ?? '' ),
                        'category_id'            => $u_auto['category_id'] ?? null,
                        'category_name'          => $u_auto['category_name'] ?? null,
                        'category_url'           => $u_auto['category_url'] ?? null,
                    ];
                }
            }
            if ( empty( $products ) ) {
                $customer_hints = [];
                if ( ! $is_group && self::enabled( 'memory_sync_enabled' ) ) {
                    $ck = self::sanitize_customer_key( (string) $request->get_param( 'customer_key' ) );
                    if ( '' !== $ck ) {
                        $customer_hints = self::read_personalization_hints( $ck );
                    }
                }
                $products = self::find_verified_products( $intent, $query, $limit, $customer_hints, $exclude_ids, $incoming_ctx );
            }
        }

        $products = self::normalize_products_with_template( $products, $card_tpl );
        $norm_extra_cat = self::normalize_category_card_with_template( $extra_category_card, $card_tpl );
        $summary = ! empty( $extra_search_meta['suggested_reply'] )
            ? $extra_search_meta['suggested_reply']
            : self::build_knowledge_summary( $intent, $facts, $products );
        $has_verified = ! empty( $facts ) || ! empty( $products ) || ! empty( $norm_extra_cat );

        $fallback_payload = self::attach_diag( $request, array_merge( [
            'ok'                 => true,
            'source'             => 'smart_advisor_woocommerce',
            'store_name'         => $store_name,
            'intent'             => $intent,
            'summary'            => $summary,
            'facts'              => array_values( $facts ),
            'categories'         => $norm_extra_cat ? [ $norm_extra_cat ] : [],
            'category_card'      => $norm_extra_cat,
            'show_category_card' => is_array( $norm_extra_cat ),
            'active_context'     => ! empty( $incoming_ctx ) ? $incoming_ctx : null,
            'items'              => $products,
            'products'           => $products,
            'card_template'      => $card_tpl,
            'has_verified_data'  => $has_verified,
            'instruction'        => 'هذه بيانات متجر موثوقة. لا تخترع حقائق أو أسعاراً غير موجودة، وصغ الرد النهائي في AutoMate AI.',
        ], $extra_search_meta ), 'sa_knowledge', '/wp-json/smart-advisor/v1/whatsapp/assistant/knowledge', 'context_memory_loaded', 200 );
        if ( class_exists( 'SA_QTM_Channel_Adapter' ) ) {
            $fallback_payload = SA_QTM_Channel_Adapter::decorate_payload( $fallback_payload, [
                'conversation_id' => SA_QTM_Channel_Adapter::opaque_conversation_id( (string) $request->get_param( 'customer_key' ) ),
                'context_out'     => [
                    'type'  => $incoming_ctx['product_type'] ?? null,
                    'known' => is_array( $incoming_ctx['filters'] ?? null ) ? $incoming_ctx['filters'] : [],
                ],
            ] );
        }
        return self::respond( $fallback_payload, 200 );
    }

    // -------------------------------------------------------------------------
    // 4. Account Actions Endpoint (POST /whatsapp/assistant/account-action)
    // -------------------------------------------------------------------------

    /** Execute account operations only; AutoMate composes the customer-facing wording. */
    public static function account_action( $request ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }
        self::ensure_schema();

        if ( class_exists( 'SA_WhatsApp_Inbox' ) && SA_WhatsApp_Inbox::detect_is_group( $request ) ) {
            return self::respond( [
                'ok'              => false,
                'success'         => false,
                'status'          => 'group_not_allowed',
                'account_created' => false,
                'link_created'    => false,
                'message'         => 'لحماية خصوصية حسابك، لا يمكن تنفيذ إجراءات الحساب داخل المجموعات.',
            ], 403 );
        }

        $action       = sanitize_key( (string) $request->get_param( 'action' ) );
        $customer_key = self::sanitize_customer_key( (string) $request->get_param( 'customer_key' ) );
        $sender       = sanitize_text_field( (string) $request->get_param( 'sender' ) );
        $raw_phone    = (string) $request->get_param( 'phone' );
        $name         = sanitize_text_field( (string) $request->get_param( 'name' ) );
        $email        = sanitize_email( (string) $request->get_param( 'email' ) );

        $phone = self::extract_phone_digits( $raw_phone );
        if ( '' === $phone && '' !== $customer_key && 0 === strpos( $customer_key, 'phone:' ) ) {
            $phone = self::extract_phone_digits( substr( $customer_key, 6 ) );
        }
        if ( '' === $phone && '' !== $sender ) {
            $sender_digits = self::extract_phone_digits( $sender );
            if ( strlen( $sender_digits ) >= 7 && strlen( $sender_digits ) <= 15 ) {
                $phone = $sender_digits;
            }
        }

        if ( ! in_array( $action, [ 'register', 'magic_login' ], true ) ) {
            return new WP_Error( 'sa_account_invalid_action', 'عملية الحساب غير مدعومة.', [ 'status' => 400 ] );
        }

        $min_digits = ( 'magic_login' === $action ) ? 7 : 9;
        if ( strlen( $phone ) < $min_digits || strlen( $phone ) > 15 ) {
            return self::respond( [
                'ok'              => false,
                'success'         => false,
                'action'          => $action,
                'status'          => 'phone_required',
                'account_created' => false,
                'link_created'    => false,
                'message'         => 'يرجى تزويدنا برقم جوال صحيح (9 أرقام على الأقل) لإتمام طلب الحساب.',
            ], 200 );
        }

        if ( class_exists( 'SA_WhatsApp_Inbox' ) ) {
            $ownership = SA_WhatsApp_Inbox::verify_sender_phone_ownership( $request, $phone, self::config() );
            if ( empty( $ownership['allowed'] ) ) {
                return self::respond( [
                    'ok'              => false,
                    'success'         => false,
                    'action'          => $action,
                    'status'          => 'ownership_verification_failed',
                    'account_created' => false,
                    'link_created'    => false,
                    'message'         => 'تعذر التحقق من ملكية رقم الهاتف لهذا الطلب.',
                ], 403 );
            }
        }

        // Action idempotency (Idempotency-Key / X-Message-ID / event_id / message_id)
        $idem_key = self::resolve_action_idempotency_key( $request );
        $lock_id = 0;
        $owner_token = '';
        $lock_closed = false;

        if ( '' !== $idem_key && class_exists( 'SA_WhatsApp_Inbox' ) ) {
            $actor_seed = '' !== $customer_key ? $customer_key : ( '' !== $sender ? $sender : $phone );
            $acq = SA_WhatsApp_Inbox::acquire_action( 'automate_account_' . $action, $idem_key, SA_WhatsApp_Inbox::hash_value( $actor_seed ) );
            if ( 'replay' === $acq['outcome'] || 'failed_permanent' === $acq['outcome'] ) {
                return SA_WhatsApp_Inbox::replay_response_from_row( $acq['row'] );
            }
            if ( 'in_flight' === $acq['outcome'] ) {
                return self::respond(
                    [ 'ok' => false, 'error' => 'طلب الحساب قيد التنفيذ حالياً.', 'status' => 'processing' ],
                    409,
                    false,
                    [ 'Retry-After' => (int) ( $acq['retry_after'] ?? 5 ) ]
                );
            }
            if ( 'db_error' === $acq['outcome'] ) {
                return new WP_Error( 'sa_account_inbox_error', 'الخدمة غير متاحة مؤقتاً.', [ 'status' => 503 ] );
            }
            if ( 'acquired' === $acq['outcome'] ) {
                $lock_id     = (int) $acq['id'];
                $owner_token = (string) $acq['owner_token'];
            }
        }

        $finish_ok = function( $payload, $status = 200 ) use ( &$lock_closed, $lock_id, $owner_token, $request ) {
            $lock_closed = true;
            $payload = self::attach_diag( $request, $payload, 'sa_account_action', '/wp-json/smart-advisor/v1/whatsapp/assistant/account-action', 'reply_composed', $status );
            if ( $lock_id > 0 && '' !== $owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::complete_action( $lock_id, $owner_token, $payload, $status );
            }
            return self::respond( $payload, $status );
        };

        $finish_err = function( $inbox_status, $msg, $payload, $status = 503 ) use ( &$lock_closed, $lock_id, $owner_token, $request ) {
            $lock_closed = true;
            $payload = self::attach_diag( $request, $payload, 'sa_account_action', '/wp-json/smart-advisor/v1/whatsapp/assistant/account-action', 'wp_received', $status );
            if ( $lock_id > 0 && '' !== $owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::fail_action( $lock_id, $owner_token, $inbox_status, $msg, $payload, $status );
            }
            return self::respond( $payload, $status );
        };

        try {
            $rate_identity = '' !== $sender ? $sender : ( '' !== $customer_key ? $customer_key : $phone );
            if ( ! class_exists( 'SA_WhatsApp_Magic_Link' ) || ! SA_WhatsApp_Magic_Link::check_rate_limit( 'automate_' . $action . '_' . md5( $rate_identity ) ) ) {
                return $finish_err( 'RETRYABLE', 'rate_limited', [ 'ok' => false, 'error' => 'تجاوزت حد محاولات الحساب. حاول لاحقاً.' ], 429 );
            }

            if ( 'magic_login' === $action ) {
                $uid = SA_WhatsApp_Magic_Link::find_user_by_phone( $phone );
                if ( ! $uid ) {
                    return $finish_ok( [
                        'ok'              => false,
                        'success'         => false,
                        'action'          => $action,
                        'status'          => 'account_not_found',
                        'account_created' => false,
                        'link_created'    => false,
                        'message'         => 'لم نجد حساباً مسجلاً بهذا الرقم في المتجر.',
                    ], 200 );
                }
                if ( class_exists( 'SA_WhatsApp_Registration' ) && SA_WhatsApp_Registration::is_pending( $uid ) ) {
                    $url = SA_WhatsApp_Registration::generate_setup_link( $uid );
                    $safe_url = esc_url_raw( $url );
                    return $finish_ok( [
                        'ok'                  => '' !== $safe_url,
                        'success'             => '' !== $safe_url,
                        'action'              => $action,
                        'status'              => 'activation_required',
                        'account_created'     => false,
                        'link_created'        => '' !== $safe_url,
                        'login_url'           => $safe_url,
                        'ephemeral_login_url' => $safe_url,
                        'url'                 => $safe_url,
                        'message'             => 'الحساب بانتظار التفعيل وتعيين كلمة المرور أولاً (صالح لمدة 24 ساعة).',
                        'expires_in_seconds'  => 86400,
                        'single_use'          => true,
                    ], 200 );
                }
                if ( ! SA_WhatsApp_Magic_Link::is_user_eligible( $uid ) ) {
                    return $finish_ok( [
                        'ok'              => false,
                        'success'         => false,
                        'action'          => $action,
                        'status'          => 'account_ineligible',
                        'account_created' => false,
                        'link_created'    => false,
                        'message'         => 'تعذر إنشاء رابط دخول لهذا الحساب عبر واتساب.',
                    ], 200 );
                }
                $url = SA_WhatsApp_Magic_Link::generate_token( $uid );
                if ( ! $url ) {
                    return $finish_err( 'RETRYABLE', 'magic_link_failed', [ 'ok' => false, 'error' => 'تعذر إنشاء رابط الدخول.' ], 500 );
                }
                $safe_url = esc_url_raw( $url );
                return $finish_ok( [
                    'ok'                  => true,
                    'success'             => true,
                    'action'              => $action,
                    'status'              => 'link_created',
                    'account_created'     => false,
                    'link_created'        => true,
                    'login_url'           => $safe_url,
                    'magic_link'          => $safe_url,
                    'ephemeral_login_url' => $safe_url,
                    'url'                 => $safe_url,
                    'message'             => 'تم إنشاء رابط الدخول السريع المؤقت بنجاح (صالح لمدة 10 دقائق وللاستخدام مرة واحدة).',
                    'expires_in_seconds'  => SA_WhatsApp_Magic_Link::TOKEN_TTL,
                    'single_use'          => true,
                ], 200 );
            }

            if ( ! class_exists( 'SA_WhatsApp_Registration' ) ) {
                return $finish_err( 'RETRYABLE', 'registration_unavailable', [ 'ok' => false, 'error' => 'التسجيل غير متاح حالياً.' ], 503 );
            }

            list( $uid, $is_new, $error ) = SA_WhatsApp_Registration::find_or_create( $phone );
            if ( $is_new && $uid ) {
                if ( '' !== $name && function_exists( 'update_user_meta' ) ) {
                    update_user_meta( $uid, 'first_name', $name );
                }
                if ( '' !== $email && is_email( $email ) && ! email_exists( $email ) && function_exists( 'wp_update_user' ) ) {
                    wp_update_user( [ 'ID' => $uid, 'user_email' => $email ] );
                }
                $url = SA_WhatsApp_Registration::generate_setup_link( $uid );
                $safe_url = esc_url_raw( $url );
                return $finish_ok( [
                    'ok'                  => true,
                    'success'             => true,
                    'action'              => $action,
                    'status'              => 'account_created',
                    'account_created'     => true,
                    'link_created'        => '' !== $safe_url,
                    'login_url'           => $safe_url,
                    'magic_link'          => $safe_url,
                    'ephemeral_login_url' => $safe_url,
                    'url'                 => $safe_url,
                    'message'             => 'تم إنشاء حسابك في المتجر وإعداد رابط التفعيل وتعيين كلمة المرور (صالح لمدة 24 ساعة).',
                    'expires_in_seconds'  => 86400,
                    'single_use'          => true,
                ], 200 );
            }

            if ( 'exists' === $error && $uid && SA_WhatsApp_Registration::is_pending( $uid ) ) {
                $url = SA_WhatsApp_Registration::generate_setup_link( $uid );
                $safe_url = esc_url_raw( $url );
                return $finish_ok( [
                    'ok'                  => '' !== $safe_url,
                    'success'             => '' !== $safe_url,
                    'action'              => $action,
                    'status'              => 'activation_required',
                    'account_created'     => false,
                    'link_created'        => '' !== $safe_url,
                    'login_url'           => $safe_url,
                    'ephemeral_login_url' => $safe_url,
                    'url'                 => $safe_url,
                    'message'             => 'تم تجهيز رابط تفعيل حسابك وتعيين كلمة المرور (صالح لمدة 24 ساعة).',
                    'expires_in_seconds'  => 86400,
                    'single_use'          => true,
                ], 200 );
            }

            if ( 'exists' === $error ) {
                return $finish_ok( [
                    'ok'              => true,
                    'success'         => true,
                    'action'          => $action,
                    'status'          => 'account_exists',
                    'account_created' => false,
                    'link_created'    => false,
                    'message'         => 'هذا الرقم مسجل مسبقاً في المتجر. يمكنك طلب رابط دخول سريع لحسابك.',
                ], 200 );
            }

            return $finish_ok( [
                'ok'              => false,
                'success'         => false,
                'action'          => $action,
                'status'          => 'registration_failed',
                'account_created' => false,
                'link_created'    => false,
                'error_code'      => sanitize_key( (string) $error ),
                'message'         => is_string( $error ) && '' !== $error ? sanitize_text_field( $error ) : 'تعذر إنشاء الحساب حالياً.',
            ], 200 );
        } catch ( Throwable $e ) {
            if ( ! $lock_closed && $lock_id > 0 && '' !== $owner_token && class_exists( 'SA_WhatsApp_Inbox' ) ) {
                SA_WhatsApp_Inbox::fail_action( $lock_id, $owner_token, 'RETRYABLE', $e->getMessage(), null, 503 );
            }
            return new WP_Error( 'sa_account_action_error', 'حدث خطأ مؤقت أثناء تنفيذ طلب الحساب.', [ 'status' => 503 ] );
        }
    }

    private static function resolve_action_idempotency_key( $request ) {
        $candidates = [
            method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'Idempotency-Key' ) : '',
            method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-Message-ID' ) : '',
            method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-SA-Message-ID' ) : '',
            (string) $request->get_param( 'event_id' ),
            (string) $request->get_param( 'message_id' ),
        ];
        foreach ( $candidates as $raw ) {
            $clean = class_exists( 'SA_WhatsApp_Inbox' ) ? SA_WhatsApp_Inbox::normalize_message_id( $raw ) : trim( $raw );
            if ( '' !== $clean ) {
                return $clean;
            }
        }
        return '';
    }

    // =========================================================================
    // Identity & Domain Memory Internals
    // =========================================================================

    private static function extract_phone_digits( $raw ) {
        return preg_replace( '/[^0-9]/', '', (string) $raw );
    }

    private static function sanitize_customer_key( $raw ) {
        $value = trim( (string) $raw );
        if ( '' === $value ) {
            return '';
        }
        if ( 0 === stripos( $value, 'phone:' ) ) {
            $digits = self::extract_phone_digits( substr( $value, 6 ) );
            return '' !== $digits ? 'phone:' . substr( $digits, 0, 32 ) : '';
        }
        $value = preg_replace( '/\s+/u', '_', $value );
        $value = preg_replace( '/[^\p{L}\p{N}:_\.\-]/u', '', $value );
        if ( function_exists( 'mb_strtolower' ) ) {
            $value = mb_strtolower( $value, 'UTF-8' );
        } else {
            $value = strtolower( $value );
        }
        return substr( $value, 0, 191 );
    }

    private static function resolve_identity( $request ) {
        $customer_key = self::sanitize_customer_key( (string) $request->get_param( 'customer_key' ) );
        $phone        = self::extract_phone_digits( (string) $request->get_param( 'phone' ) );
        $sender       = sanitize_text_field( (string) $request->get_param( 'sender' ) );

        if ( '' === $phone && '' !== $customer_key && 0 === strpos( $customer_key, 'phone:' ) ) {
            $phone = self::extract_phone_digits( substr( $customer_key, 6 ) );
        }
        if ( '' === $phone && '' !== $sender ) {
            $sender_digits = self::extract_phone_digits( $sender );
            if ( strlen( $sender_digits ) >= 6 ) {
                $phone = $sender_digits;
            }
        }
        if ( '' === $customer_key ) {
            if ( '' !== $phone ) {
                $customer_key = 'phone:' . $phone;
            } elseif ( '' !== $sender ) {
                $customer_key = 'sender:' . self::sanitize_customer_key( $sender );
            }
        }
        if ( '' === $customer_key ) {
            return new WP_Error( 'sa_memory_missing_customer_key', 'معرّف العميل (customer_key) مطلوب.', [ 'status' => 400 ] );
        }

        $user_id = 0;
        if ( '' !== $phone && strlen( $phone ) >= 6 && class_exists( 'SA_WhatsApp_Magic_Link' ) ) {
            $user_id = absint( SA_WhatsApp_Magic_Link::find_user_by_phone( $phone ) );
        }
        if ( ! $user_id ) {
            global $wpdb;
            $mem_table = $wpdb->prefix . 'sa_automate_memories';
            $linked = $wpdb->get_var( $wpdb->prepare(
                "SELECT user_id FROM {$mem_table} WHERE customer_key=%s AND user_id IS NOT NULL AND user_id > 0 LIMIT 1",
                $customer_key
            ) );
            if ( $linked ) {
                $user_id = absint( $linked );
            }
        }

        return [
            'customer_key' => $customer_key,
            'phone'        => $phone,
            'user_id'      => $user_id,
        ];
    }

    private static function normalize_domain_filter( $raw ) {
        $domain = sanitize_key( (string) $raw );
        if ( '' === $domain || 'all' === $domain ) {
            return $domain;
        }
        return in_array( $domain, self::SUPPORTED_DOMAINS, true ) ? $domain : 'general';
    }

    private static function is_wp_consent_revoked( $user_id ) {
        if ( ! $user_id ) {
            return false;
        }
        global $wpdb;
        $status = $wpdb->get_var( $wpdb->prepare(
            "SELECT consent_status FROM {$wpdb->prefix}sa_customer_profiles WHERE user_id=%d LIMIT 1",
            absint( $user_id )
        ) );
        return 'revoked' === $status;
    }

    private static function has_wp_consent( $user_id ) {
        return $user_id && class_exists( 'SA_Customer_Behavior' ) && SA_Customer_Behavior::has_consent( $user_id );
    }

    private static function has_save_consent( $request, $user_id, $stored_consent ) {
        if ( self::is_wp_consent_revoked( $user_id ) ) {
            return false;
        }
        $param = $request->get_param( 'consent_confirmed' );
        if ( null !== $param ) {
            return (bool) rest_sanitize_boolean( $param );
        }
        return (bool) ( $stored_consent || self::has_wp_consent( $user_id ) );
    }

    private static function resolve_event_id( $request ) {
        $event_id = (string) $request->get_param( 'event_id' );
        if ( '' === trim( $event_id ) ) {
            $event_id = (string) $request->get_header( 'Idempotency-Key' );
        }
        $event_id = preg_replace( '/[^a-zA-Z0-9_\-:.]/', '', trim( $event_id ) );
        return substr( $event_id, 0, 100 );
    }

    private static function is_duplicate_event( $customer_key, $event_id, $last_event_id ) {
        if ( '' === $event_id ) {
            return false;
        }
        if ( '' !== $last_event_id && hash_equals( $last_event_id, $event_id ) ) {
            return true;
        }
        global $wpdb;
        $events_table = $wpdb->prefix . 'sa_automate_memory_events';
        $found = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$events_table} WHERE customer_key=%s AND event_id=%s LIMIT 1",
            $customer_key,
            $event_id
        ) );
        return ! empty( $found );
    }

    /**
     * Classify a preference / interest / constraint text into a supported domain.
     * Respects explicit "[domain] text" or "domain: text" prefixes when present.
     */
    public static function classify_item_domain( $text, $fallback = 'general' ) {
        $text = trim( (string) $text );
        if ( '' === $text ) {
            return $fallback;
        }

        if ( preg_match( '/^\[([a-z_]+)\]\s*(.+)$/u', $text, $m ) ) {
            $candidate = sanitize_key( $m[1] );
            if ( in_array( $candidate, self::SUPPORTED_DOMAINS, true ) ) {
                return $candidate;
            }
        }

        $norm = self::normalize_ar_text( $text );
        foreach ( self::domain_keywords() as $domain => $keywords ) {
            foreach ( $keywords as $kw ) {
                if ( false !== strpos( $norm, self::normalize_ar_text( $kw ) ) ) {
                    return $domain;
                }
            }
        }

        return in_array( $fallback, self::SUPPORTED_DOMAINS, true ) ? $fallback : 'general';
    }

    private static function strip_domain_prefix( $text ) {
        $text = trim( (string) $text );
        if ( preg_match( '/^\[([a-z_]+)\]\s*(.+)$/u', $text, $m ) ) {
            $candidate = sanitize_key( $m[1] );
            if ( in_array( $candidate, self::SUPPORTED_DOMAINS, true ) ) {
                return trim( $m[2] );
            }
        }
        return $text;
    }

    private static function sanitize_text_item( $value ) {
        $clean = sanitize_text_field( (string) $value );
        $clean = trim( preg_replace( '/\s+/u', ' ', $clean ) );
        if ( '' === $clean ) {
            return '';
        }
        if ( function_exists( 'mb_substr' ) ) {
            return mb_substr( $clean, 0, self::MAX_ITEM_LENGTH, 'UTF-8' );
        }
        return substr( $clean, 0, self::MAX_ITEM_LENGTH );
    }

    /**
     * Parse both flat arrays (AutoMate AI's List<String>) and keyed domain maps,
     * partitioning items cleanly into domain buckets while enforcing size caps.
     */
    private static function sanitize_and_partition_memory( $raw, $default_domain = 'general' ) {
        $buckets = [];
        $make_bucket = function() {
            return [
                'summary'     => '',
                'preferences' => [],
                'interests'   => [],
                'constraints' => [],
            ];
        };

        $summary = '';
        if ( isset( $raw['summary'] ) && is_string( $raw['summary'] ) ) {
            $summary = trim( sanitize_textarea_field( $raw['summary'] ) );
        }
        if ( '' !== $summary ) {
            $sum_domain = self::classify_item_domain( $summary, $default_domain );
            $buckets[ $sum_domain ] = $buckets[ $sum_domain ] ?? $make_bucket();
            $buckets[ $sum_domain ]['summary'] = self::strip_domain_prefix( $summary );
        }

        // Optional explicit per-domain payload inside memory['domains']
        if ( ! empty( $raw['domains'] ) && is_array( $raw['domains'] ) ) {
            foreach ( $raw['domains'] as $dom_key => $dom_payload ) {
                $dom = self::normalize_domain_filter( $dom_key );
                if ( '' === $dom || 'all' === $dom || ! is_array( $dom_payload ) ) {
                    continue;
                }
                $buckets[ $dom ] = $buckets[ $dom ] ?? $make_bucket();
                if ( isset( $dom_payload['summary'] ) && is_string( $dom_payload['summary'] ) ) {
                    $ds = trim( sanitize_textarea_field( $dom_payload['summary'] ) );
                    if ( '' !== $ds ) {
                        $buckets[ $dom ]['summary'] = $ds;
                    }
                }
                foreach ( [ 'preferences', 'interests', 'constraints' ] as $field ) {
                    if ( empty( $dom_payload[ $field ] ) || ! is_array( $dom_payload[ $field ] ) ) {
                        continue;
                    }
                    foreach ( array_slice( $dom_payload[ $field ], 0, self::MAX_ITEMS_PER_LIST ) as $val ) {
                        if ( ! is_scalar( $val ) ) continue;
                        $clean = self::sanitize_text_item( $val );
                        if ( '' !== $clean && ! in_array( $clean, $buckets[ $dom ][ $field ], true ) ) {
                            $buckets[ $dom ][ $field ][] = $clean;
                        }
                    }
                }
            }
        }

        // Flat lists OR associative key=>value items from AutoMate AI / external callers
        foreach ( [ 'preferences', 'interests', 'constraints' ] as $field ) {
            if ( empty( $raw[ $field ] ) || ! is_array( $raw[ $field ] ) ) {
                continue;
            }
            foreach ( array_slice( $raw[ $field ], 0, self::MAX_ITEMS_PER_LIST, true ) as $k => $v ) {
                if ( is_int( $k ) ) {
                    // Indexed List<String> from AutoMate AI
                    if ( ! is_scalar( $v ) ) continue;
                    $item = self::sanitize_text_item( $v );
                    if ( '' === $item ) continue;
                    $dom = self::classify_item_domain( $item, $default_domain );
                    $item = self::strip_domain_prefix( $item );
                    $buckets[ $dom ] = $buckets[ $dom ] ?? $make_bucket();
                    if ( ! in_array( $item, $buckets[ $dom ][ $field ], true ) ) {
                        $buckets[ $dom ][ $field ][] = $item;
                    }
                } elseif ( is_string( $k ) ) {
                    $key_clean = sanitize_key( $k );
                    if ( '' === $key_clean ) continue;
                    $dom_hint = in_array( $key_clean, self::SUPPORTED_DOMAINS, true ) ? $key_clean : $default_domain;
                    if ( is_array( $v ) ) {
                        foreach ( array_slice( $v, 0, 15 ) as $sub ) {
                            if ( ! is_scalar( $sub ) ) continue;
                            $text = in_array( $key_clean, self::SUPPORTED_DOMAINS, true )
                                ? self::sanitize_text_item( $sub )
                                : self::sanitize_text_item( $key_clean . ': ' . (string) $sub );
                            if ( '' === $text ) continue;
                            $dom = self::classify_item_domain( $text, $dom_hint );
                            $text = self::strip_domain_prefix( $text );
                            $buckets[ $dom ] = $buckets[ $dom ] ?? $make_bucket();
                            if ( ! in_array( $text, $buckets[ $dom ][ $field ], true ) ) {
                                $buckets[ $dom ][ $field ][] = $text;
                            }
                        }
                    } elseif ( is_scalar( $v ) ) {
                        $text = self::sanitize_text_item( $key_clean . ': ' . (string) $v );
                        if ( '' === $text ) continue;
                        $dom = self::classify_item_domain( $text, $dom_hint );
                        $text = self::strip_domain_prefix( $text );
                        $buckets[ $dom ] = $buckets[ $dom ] ?? $make_bucket();
                        if ( ! in_array( $text, $buckets[ $dom ][ $field ], true ) ) {
                            $buckets[ $dom ][ $field ][] = $text;
                        }
                    }
                }
            }
        }

        if ( empty( $buckets ) ) {
            $buckets[ $default_domain ] = $make_bucket();
        }

        $confirmed = ! array_key_exists( 'confirmed', $raw ) || ! empty( $raw['confirmed'] );
        $payload = [
            'domains'   => $buckets,
            'confirmed' => $confirmed,
        ];

        $encoded = wp_json_encode( $payload );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_MEMORY_BYTES ) {
            return new WP_Error( 'sa_memory_too_large', 'ملخص الذاكرة يتجاوز الحجم المسموح.', [ 'status' => 413 ] );
        }

        return $payload;
    }

    private static function persist_domain_memory( $customer_key, $user_id, $phone, $parsed, $new_revision, $event_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sa_automate_memories';
        $events_table = $wpdb->prefix . 'sa_automate_memory_events';
        $now = current_time( 'mysql', true );
        $confirmed = ! empty( $parsed['confirmed'] ) ? 1 : 0;

        // Read existing rows so domains are merged cleanly without destroying other domains.
        $existing_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE customer_key=%s",
            $customer_key
        ), ARRAY_A );
        $existing_by_domain = [];
        foreach ( (array) $existing_rows as $row ) {
            $existing_by_domain[ (string) $row['domain'] ] = $row;
        }

        foreach ( $parsed['domains'] as $domain => $incoming ) {
            $prev = $existing_by_domain[ $domain ] ?? null;
            $merged_prefs = self::merge_unique_strings(
                self::decode_json_list( $prev['preferences_json'] ?? '' ),
                $incoming['preferences'] ?? []
            );
            $merged_interests = self::merge_unique_strings(
                self::decode_json_list( $prev['interests_json'] ?? '' ),
                $incoming['interests'] ?? []
            );
            $merged_constraints = self::merge_unique_strings(
                self::decode_json_list( $prev['constraints_json'] ?? '' ),
                $incoming['constraints'] ?? []
            );
            $new_summary = trim( (string) ( $incoming['summary'] ?? '' ) );
            $prev_summary = trim( (string) ( $prev['summary'] ?? '' ) );
            $merged_summary = '' !== $new_summary ? $new_summary : $prev_summary;

            $data = [
                'customer_key'     => $customer_key,
                'domain'           => $domain,
                'user_id'          => $user_id > 0 ? $user_id : ( ! empty( $prev['user_id'] ) ? absint( $prev['user_id'] ) : 0 ),
                'phone'            => '' !== $phone ? $phone : (string) ( $prev['phone'] ?? '' ),
                'summary'          => $merged_summary,
                'preferences_json' => wp_json_encode( $merged_prefs ),
                'interests_json'   => wp_json_encode( $merged_interests ),
                'constraints_json' => wp_json_encode( $merged_constraints ),
                'is_confirmed'     => $confirmed,
                'consent_granted'  => 1,
                'revision'         => $new_revision,
                'last_event_id'    => $event_id,
                'updated_at'       => $now,
            ];

            if ( $prev ) {
                $ok = $wpdb->update(
                    $table,
                    $data,
                    [ 'id' => absint( $prev['id'] ) ],
                    [ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ],
                    [ '%d' ]
                );
            } else {
                $data['created_at'] = $now;
                $ok = $wpdb->insert(
                    $table,
                    $data,
                    [ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' ]
                );
            }
            if ( false === $ok ) {
                return new WP_Error( 'sa_memory_save_failed', 'تعذر حفظ خلاصة التفضيلات.', [ 'status' => 500 ] );
            }
        }

        // Keep existing untouched domains bumped to latest revision/user_id link if customer phone resolved.
        if ( ! empty( $existing_by_domain ) ) {
            $touched = array_keys( $parsed['domains'] );
            foreach ( $existing_by_domain as $dom => $prev ) {
                if ( in_array( $dom, $touched, true ) ) {
                    continue;
                }
                $wpdb->update(
                    $table,
                    [
                        'user_id'         => $user_id > 0 ? $user_id : ( ! empty( $prev['user_id'] ) ? absint( $prev['user_id'] ) : 0 ),
                        'phone'           => '' !== $phone ? $phone : (string) ( $prev['phone'] ?? '' ),
                        'consent_granted' => 1,
                        'revision'        => $new_revision,
                        'last_event_id'   => $event_id,
                        'updated_at'      => $now,
                    ],
                    [ 'id' => absint( $prev['id'] ) ],
                    [ '%d', '%s', '%d', '%d', '%s', '%s' ],
                    [ '%d' ]
                );
            }
        }

        if ( '' !== $event_id ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$events_table} (customer_key, event_id, revision, created_at) VALUES (%s, %s, %d, %s)",
                $customer_key,
                $event_id,
                $new_revision,
                $now
            ) );
        }

        // Optional mirror into sa_customer_preferences for registered consented WooCommerce users.
        if ( $user_id > 0 && self::has_wp_consent( $user_id ) ) {
            $unified = self::read_domain_memory( $customer_key, $user_id, 'all' );
            if ( is_array( $unified['memory'] ) ) {
                $prefs_table = $wpdb->prefix . 'sa_customer_preferences';
                $legacy_blob = wp_json_encode( $unified['memory'] + [ 'revision' => $new_revision, 'last_event_id' => $event_id ] );
                if ( is_string( $legacy_blob ) && strlen( $legacy_blob ) <= self::MAX_MEMORY_BYTES ) {
                    $wpdb->replace( $prefs_table, [
                        'user_id'          => $user_id,
                        'preference_key'   => self::MEMORY_KEY,
                        'preference_value' => $legacy_blob,
                        'source'           => 'automate',
                        'is_confirmed'     => $confirmed,
                        'updated_at'       => $now,
                    ], [ '%d', '%s', '%s', '%s', '%d', '%s' ] );
                }
            }
        }

        return [ 'updated_at' => $now ];
    }

    private static function read_domain_memory( $customer_key, $user_id, $domain_filter = 'all' ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sa_automate_memories';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE customer_key=%s ORDER BY updated_at DESC",
            $customer_key
        ), ARRAY_A );

        // Fallback bootstrap from legacy sa_customer_preferences if linked WP account exists.
        if ( empty( $rows ) && $user_id > 0 && self::has_wp_consent( $user_id ) ) {
            $legacy = self::read_legacy_wp_memory( $user_id );
            if ( null !== $legacy ) {
                return $legacy;
            }
            return [
                'found'           => false,
                'consent_granted' => true,
                'revision'        => 0,
                'last_event_id'   => '',
                'memory'          => null,
            ];
        }

        if ( empty( $rows ) ) {
            return [
                'found'           => false,
                'consent_granted' => false,
                'revision'        => 0,
                'last_event_id'   => '',
                'memory'          => null,
            ];
        }

        $max_revision = 0;
        $consent_granted = false;
        $confirmed = false;
        $last_event_id = '';
        $summary_parts = [];
        $all_prefs = [];
        $all_interests = [];
        $all_constraints = [];
        $domains_map = [];

        foreach ( $rows as $row ) {
            $rev = absint( $row['revision'] ?? 0 );
            if ( $rev > $max_revision ) {
                $max_revision = $rev;
                $last_event_id = (string) ( $row['last_event_id'] ?? '' );
            }
            if ( ! empty( $row['consent_granted'] ) ) {
                $consent_granted = true;
            }
            if ( ! empty( $row['is_confirmed'] ) ) {
                $confirmed = true;
            }

            $dom = (string) ( $row['domain'] ?? 'general' );
            if ( '' !== $domain_filter && 'all' !== $domain_filter && $dom !== $domain_filter ) {
                continue;
            }

            $sum = trim( (string) ( $row['summary'] ?? '' ) );
            $prefs = self::decode_json_list( $row['preferences_json'] ?? '' );
            $ints  = self::decode_json_list( $row['interests_json'] ?? '' );
            $cons  = self::decode_json_list( $row['constraints_json'] ?? '' );

            if ( '' !== $sum && ! in_array( $sum, $summary_parts, true ) ) {
                $summary_parts[] = $sum;
            }
            $all_prefs = self::merge_unique_strings( $all_prefs, $prefs, self::MAX_ITEMS_PER_LIST );
            $all_interests = self::merge_unique_strings( $all_interests, $ints, self::MAX_ITEMS_PER_LIST );
            $all_constraints = self::merge_unique_strings( $all_constraints, $cons, self::MAX_ITEMS_PER_LIST );

            $domains_map[ $dom ] = [
                'summary'     => $sum,
                'preferences' => $prefs,
                'interests'   => $ints,
                'constraints' => $cons,
                'updated_at'  => (string) ( $row['updated_at'] ?? '' ),
            ];
        }

        $combined_summary = implode( ' | ', $summary_parts );
        if ( '' === $combined_summary && empty( $all_prefs ) && empty( $all_interests ) && empty( $all_constraints ) ) {
            return [
                'found'           => true,
                'consent_granted' => $consent_granted,
                'revision'        => $max_revision,
                'last_event_id'   => $last_event_id,
                'memory'          => null,
            ];
        }

        return [
            'found'           => true,
            'consent_granted' => $consent_granted,
            'revision'        => $max_revision,
            'last_event_id'   => $last_event_id,
            'memory'          => [
                'summary'     => $combined_summary,
                'preferences' => $all_prefs,
                'interests'   => $all_interests,
                'constraints' => $all_constraints,
                'confirmed'   => $confirmed,
                'domains'     => $domains_map,
            ],
        ];
    }

    private static function read_legacy_wp_memory( $user_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sa_customer_preferences';
        $raw = $wpdb->get_var( $wpdb->prepare(
            "SELECT preference_value FROM {$table} WHERE user_id=%d AND preference_key=%s LIMIT 1",
            absint( $user_id ),
            self::MEMORY_KEY
        ) );
        if ( ! is_string( $raw ) || '' === $raw ) {
            return null;
        }
        $data = json_decode( $raw, true );
        if ( ! is_array( $data ) ) {
            return null;
        }

        $to_strings = function( $arr ) {
            $out = [];
            foreach ( (array) $arr as $k => $v ) {
                if ( is_int( $k ) && is_scalar( $v ) ) {
                    $s = self::sanitize_text_item( $v );
                    if ( '' !== $s ) $out[] = $s;
                } elseif ( is_string( $k ) ) {
                    if ( is_array( $v ) ) {
                        foreach ( $v as $sub ) {
                            if ( is_scalar( $sub ) ) $out[] = self::sanitize_text_item( $k . ': ' . $sub );
                        }
                    } elseif ( is_scalar( $v ) ) {
                        $out[] = self::sanitize_text_item( $k . ': ' . $v );
                    }
                }
            }
            return array_values( array_unique( array_filter( $out ) ) );
        };

        $revision = absint( $data['revision'] ?? 1 );
        return [
            'found'           => true,
            'consent_granted' => true,
            'revision'        => $revision,
            'last_event_id'   => (string) ( $data['last_event_id'] ?? '' ),
            'memory'          => [
                'summary'     => sanitize_textarea_field( (string) ( $data['summary'] ?? '' ) ),
                'preferences' => $to_strings( $data['preferences'] ?? [] ),
                'interests'   => $to_strings( $data['interests'] ?? [] ),
                'constraints' => $to_strings( $data['constraints'] ?? [] ),
                'confirmed'   => ! empty( $data['confirmed'] ),
            ],
        ];
    }

    private static function delete_customer_memory( $customer_key, $user_id, $domain_param ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sa_automate_memories';
        $events_table = $wpdb->prefix . 'sa_automate_memory_events';

        if ( '' !== $domain_param && 'all' !== $domain_param ) {
            $res = $wpdb->delete( $table, [ 'customer_key' => $customer_key, 'domain' => $domain_param ], [ '%s', '%s' ] );
            return false !== $res;
        }

        $res = $wpdb->delete( $table, [ 'customer_key' => $customer_key ], [ '%s' ] );
        $wpdb->delete( $events_table, [ 'customer_key' => $customer_key ], [ '%s' ] );
        if ( $user_id > 0 ) {
            $wpdb->delete(
                $wpdb->prefix . 'sa_customer_preferences',
                [ 'user_id' => $user_id, 'preference_key' => self::MEMORY_KEY ],
                [ '%d', '%s' ]
            );
        }
        return false !== $res;
    }

    private static function decode_json_list( $raw ) {
        if ( ! is_string( $raw ) || '' === $raw ) {
            return [];
        }
        $decoded = json_decode( $raw, true );
        if ( ! is_array( $decoded ) ) {
            return [];
        }
        $out = [];
        foreach ( $decoded as $item ) {
            if ( is_scalar( $item ) ) {
                $s = self::sanitize_text_item( $item );
                if ( '' !== $s && ! in_array( $s, $out, true ) ) {
                    $out[] = $s;
                }
            }
        }
        return $out;
    }

    private static function merge_unique_strings( $existing, $incoming, $max = 20 ) {
        $merged = [];
        $seen_norm = [];
        foreach ( array_merge( (array) $existing, (array) $incoming ) as $item ) {
            $clean = self::sanitize_text_item( $item );
            if ( '' === $clean ) continue;
            $norm = self::normalize_ar_text( $clean );
            if ( isset( $seen_norm[ $norm ] ) ) continue;
            $seen_norm[ $norm ] = true;
            $merged[] = $clean;
        }
        if ( count( $merged ) > $max ) {
            $merged = array_slice( $merged, -$max );
        }
        return $merged;
    }

    private static function read_personalization_hints( $customer_key ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sa_automate_memories';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT preferences_json, interests_json, consent_granted, user_id FROM {$table} WHERE customer_key=%s",
            $customer_key
        ), ARRAY_A );
        if ( empty( $rows ) ) {
            return [];
        }
        $hints = [];
        foreach ( $rows as $row ) {
            if ( empty( $row['consent_granted'] ) ) {
                return [];
            }
            if ( ! empty( $row['user_id'] ) && self::is_wp_consent_revoked( absint( $row['user_id'] ) ) ) {
                return [];
            }
            $hints = array_merge(
                $hints,
                self::decode_json_list( $row['preferences_json'] ?? '' ),
                self::decode_json_list( $row['interests_json'] ?? '' )
            );
        }
        return array_values( array_unique( $hints ) );
    }

    // =========================================================================
    // Knowledge & Catalog Lookup Helpers
    // =========================================================================

    private static function normalize_knowledge_intent( $raw ) {
        $clean = sanitize_key( (string) $raw );
        $aliases = [
            'category_browse'    => 'CATEGORY_BROWSE',
            'browse_categories'  => 'CATEGORY_BROWSE',
            'category_link'      => 'CATEGORY_LINK',
            'more_products'      => 'MORE_PRODUCTS',
            'product_compare'    => 'PRODUCT_COMPARE',
            'compare_products'   => 'PRODUCT_COMPARE',
            'search_products'    => 'product_search',
            'get_product_details'=> 'product_details',
            'get_product_images' => 'product_images',
            'get_offers'         => 'offers',
            'get_store_info'     => 'store_info',
        ];
        if ( isset( $aliases[ $clean ] ) ) {
            return $aliases[ $clean ];
        }
        $supported = [ 'product_search', 'product_details', 'product_images', 'offers', 'store_info', 'store_location', 'shipping_policy', 'returns_policy', 'general' ];
        return in_array( $clean, $supported, true ) ? $clean : 'general';
    }

    private static function collect_store_facts( $intent, $cs ) {
        $facts = [];
        $composer_facts = class_exists( 'SA_Customer_Service_Composer' ) ? SA_Customer_Service_Composer::store_facts() : [];

        $merged = [
            'store_context'   => trim( wp_strip_all_tags( (string) ( $cs['store_context'] ?? ( $composer_facts['store_context'] ?? '' ) ) ) ),
            'store_address'   => trim( wp_strip_all_tags( (string) ( $cs['store_address'] ?? '' ) ) ),
            'store_hours'     => trim( wp_strip_all_tags( (string) ( $cs['store_hours'] ?? '' ) ) ),
            'store_phone'     => trim( wp_strip_all_tags( (string) ( $cs['store_phone'] ?? '' ) ) ),
            'store_map_url'   => trim( wp_strip_all_tags( (string) ( $cs['store_map_url'] ?? '' ) ) ),
            'shipping_policy' => trim( wp_strip_all_tags( (string) ( ! empty( $cs['shipping_policy'] ) ? $cs['shipping_policy'] : ( $composer_facts['shipping_policy'] ?? '' ) ) ) ),
            'returns_policy'  => trim( wp_strip_all_tags( (string) ( ! empty( $cs['returns_policy'] ) ? $cs['returns_policy'] : ( $composer_facts['returns_policy'] ?? '' ) ) ) ),
        ];

        $labels = [
            'store_context'   => 'نبذة عن المتجر',
            'store_address'   => 'عنوان المتجر',
            'store_hours'     => 'ساعات العمل',
            'store_phone'     => 'رقم التواصل',
            'store_map_url'   => 'رابط الخريطة',
            'shipping_policy' => 'سياسة الشحن والتوصيل',
            'returns_policy'  => 'سياسة الاسترجاع والاستبدال',
        ];

        $allowed_keys = array_keys( $labels );
        if ( 'store_location' === $intent ) {
            $allowed_keys = [ 'store_address', 'store_hours', 'store_phone', 'store_map_url', 'store_context' ];
        } elseif ( 'shipping_policy' === $intent ) {
            $allowed_keys = [ 'shipping_policy', 'store_hours', 'store_phone' ];
        } elseif ( 'returns_policy' === $intent ) {
            $allowed_keys = [ 'returns_policy', 'store_phone' ];
        }

        foreach ( $allowed_keys as $k ) {
            if ( '' !== $merged[ $k ] ) {
                $facts[] = $labels[ $k ] . ': ' . $merged[ $k ];
            }
        }
        return $facts;
    }

    private static function find_verified_products( $intent, $query, $limit, $customer_hints = [], $exclude_ids = [], $active_ctx = [] ) {
        $args = [
            'status'       => 'publish',
            'limit'        => max( $limit * 3, 12 ),
            'return'       => 'objects',
            'stock_status' => 'instock',
        ];
        $ctx_cat_id = is_array( $active_ctx ) ? absint( $active_ctx['category_id'] ?? 0 ) : 0;
        if ( $ctx_cat_id > 0 && function_exists( 'get_term_by' ) ) {
            $term = get_term_by( 'id', $ctx_cat_id, 'product_cat' );
            if ( $term && ! is_wp_error( $term ) && ! empty( $term->slug ) ) {
                $args['category'] = [ $term->slug ];
            }
        }
        if ( 'offers' === $intent ) {
            $args['on_sale'] = true;
            $args['orderby'] = 'date';
            $args['order']   = 'DESC';
        } elseif ( '' !== $query ) {
            $args['s'] = $query;
        }

        $found = wc_get_products( $args );

        // Retry without category constraint if scoped search yielded empty results.
        if ( empty( $found ) && ! empty( $args['category'] ) ) {
            unset( $args['category'] );
            $found = wc_get_products( $args );
        }

        // Fallback keyword token matching if WooCommerce exact string search returned nothing.
        if ( empty( $found ) && '' !== $query && 'offers' !== $intent ) {
            $norm_query = self::normalize_ar_text( $query );
            $tokens = array_values( array_filter( preg_split( '/\s+/u', $norm_query ), function( $t ) {
                $len = function_exists( 'mb_strlen' ) ? mb_strlen( $t, 'UTF-8' ) : strlen( $t );
                return $len >= 2;
            } ) );
            $expanded = [];
            foreach ( array_slice( $tokens, 0, 4 ) as $token ) {
                $expanded[] = $token;
                $stripped = preg_replace( '/^(?:ال|و|ب|ل|ك|ف)/u', '', $token );
                if ( '' !== $stripped && $stripped !== $token && ( function_exists( 'mb_strlen' ) ? mb_strlen( $stripped, 'UTF-8' ) : strlen( $stripped ) ) >= 2 ) {
                    $expanded[] = $stripped;
                }
            }
            foreach ( array_slice( array_values( array_unique( $expanded ) ), 0, 4 ) as $token ) {
                $partial = wc_get_products( [
                    'status'       => 'publish',
                    'limit'        => 10,
                    'return'       => 'objects',
                    'stock_status' => 'instock',
                    's'            => $token,
                ] );
                if ( ! empty( $partial ) ) {
                    $found = array_merge( (array) $found, (array) $partial );
                }
            }
        }

        $candidate_ids = [];
        foreach ( (array) $found as $fp ) {
            if ( is_object( $fp ) && method_exists( $fp, 'get_id' ) ) {
                $candidate_ids[] = (int) $fp->get_id();
            }
        }
        $candidate_ids = array_values( array_unique( array_filter( $candidate_ids ) ) );
        if ( ! empty( $candidate_ids ) ) {
            if ( function_exists( 'update_meta_cache' ) ) {
                update_meta_cache( 'post', $candidate_ids );
            }
            if ( function_exists( 'update_object_term_cache' ) ) {
                update_object_term_cache( $candidate_ids, 'product' );
            }
        }

        $products = [];
        $seen_ids = [];
        $exclude_lookup = ! empty( $exclude_ids ) ? array_flip( array_map( 'absint', $exclude_ids ) ) : [];
        foreach ( (array) $found as $p ) {
            if ( ! $p || ! method_exists( $p, 'get_id' ) ) continue;
            $pid = (int) $p->get_id();
            if ( isset( $seen_ids[ $pid ] ) || isset( $exclude_lookup[ $pid ] ) ) continue;
            if ( ! $p->is_visible() || ! $p->is_purchasable() || ! $p->is_in_stock() ) continue;
            if ( 'offers' === $intent && ! $p->is_on_sale() ) continue;

            if ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'enrich_product_card' ) ) {
                $item = Service_Smart_Search::enrich_product_card( $p );
                if ( ! is_array( $item ) || (float) ( $item['price_numeric'] ?? 0 ) <= 0 ) {
                    continue;
                }
                $seen_ids[ $pid ] = true;
                $products[] = $item;
                continue;
            }

            $price_num = (float) $p->get_price();
            if ( $price_num <= 0 ) continue;
            $seen_ids[ $pid ] = true;
            $img_bundle = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) )
                ? Service_Smart_Search::resolve_product_image_urls( $p, 'large' )
                : null;
            if ( is_array( $img_bundle ) ) {
                $image_url  = (string) ( $img_bundle['primary'] ?? '' );
                $image_urls = (array) ( $img_bundle['images'] ?? [] );
            } else {
                $image_id   = method_exists( $p, 'get_image_id' ) ? (int) $p->get_image_id() : 0;
                $image_url  = ( $image_id > 0 && function_exists( 'wp_get_attachment_image_url' ) )
                    ? esc_url_raw( (string) wp_get_attachment_image_url( $image_id, 'large' ) )
                    : '';
                $image_urls = '' !== $image_url ? [ $image_url ] : [];
            }
            $products[] = [
                'id'                => $pid,
                'product_id'        => $pid,
                'name'              => $p->get_name(),
                'price'             => wp_strip_all_tags( $p->get_price_html() ),
                'price_numeric'     => $price_num,
                'regular_price'     => (string) $p->get_regular_price(),
                'currency'          => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
                'url'               => esc_url_raw( get_permalink( $pid ) ),
                'image'             => $image_url,
                'images'            => $image_urls,
                'stock_status'      => $p->get_stock_status(),
                'in_stock'          => true,
                'on_sale'           => (bool) $p->is_on_sale(),
                'short_description' => wp_strip_all_tags( $p->get_short_description() ),
            ];
        }

        // Soft personalization ranking using verified customer memory hints (never filters out catalog results).
        if ( ! empty( $customer_hints ) && count( $products ) > 1 ) {
            usort( $products, function( $a, $b ) use ( $customer_hints ) {
                $sa = self::score_product_with_hints( $a, $customer_hints );
                $sb = self::score_product_with_hints( $b, $customer_hints );
                return $sb <=> $sa;
            } );
        }

        return array_slice( $products, 0, $limit );
    }

    private static function score_product_with_hints( $product, $hints ) {
        $blob = self::normalize_ar_text( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['short_description'] ?? '' ) );
        $score = 0;
        foreach ( $hints as $hint ) {
            $h = self::normalize_ar_text( $hint );
            if ( '' !== $h && false !== strpos( $blob, $h ) ) {
                $score += 10;
            }
        }
        return $score;
    }

    private static function build_knowledge_summary( $intent, $facts, $products ) {
        $parts = [];
        if ( ! empty( $products ) ) {
            $names = [];
            foreach ( array_slice( $products, 0, 3 ) as $p ) {
                $names[] = $p['name'] . ( '' !== $p['price'] ? ' (' . $p['price'] . ')' : '' );
            }
            $label = ( 'offers' === $intent ) ? 'العروض المتاحة: ' : 'المنتجات المطابقة المتوفرة: ';
            $parts[] = $label . implode( '، ', $names );
        }
        if ( ! empty( $facts ) ) {
            $parts[] = implode( ' | ', array_slice( $facts, 0, 3 ) );
        }
        return implode( "\n", $parts );
    }

    private static function normalize_ar_text( $text ) {
        $text = (string) $text;
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $text = str_replace( [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ـ' ], [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', '' ], $text );
        $text = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    // -------------------------------------------------------------------------
    // Auto-Reply Rule Sync Endpoints (/whatsapp/assistant/rules)
    // -------------------------------------------------------------------------

    const RULES_OPTION_KEY = 'sa_automate_auto_reply_rules_state';
    const MAX_SYNC_RULES = 200;

    private static function read_rules_state() {
        $raw = get_option( self::RULES_OPTION_KEY, [] );
        if ( ! is_array( $raw ) ) {
            $raw = [];
        }
        return [
            'revision'      => max( 0, (int) ( $raw['revision'] ?? 0 ) ),
            'updated_at'    => max( 0, (int) ( $raw['updated_at'] ?? 0 ) ),
            'last_event_id' => (string) ( $raw['last_event_id'] ?? '' ),
            'rules'         => is_array( $raw['rules'] ?? null ) ? array_values( $raw['rules'] ) : [],
        ];
    }

    const MAX_REGEX_LENGTH = 200;

    public static function validate_regex_pattern( $pattern ) {
        $pattern = (string) $pattern;
        if ( '' === trim( $pattern ) ) {
            return 'يرجى إدخال نمط تعبير نمطي (REGEX) غير فارغ.';
        }
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $pattern, 'UTF-8' ) : strlen( $pattern );
        if ( $len > self::MAX_REGEX_LENGTH ) {
            return 'التعبير النمطي طويل جداً (الحد الأقصى ' . self::MAX_REGEX_LENGTH . ' حرفاً).';
        }
        if ( preg_match( '/\((?:[^()]*[+*][^()]*)+\)\s*[+*{]/', $pattern ) ) {
            return 'التعبير النمطي يحتوي على تكرار متداخل قد يسبب بطئاً شديداً (Catastrophic Backtracking).';
        }
        $escaped = str_replace( '/', '\\/', $pattern );
        $test = @preg_match( '/' . $escaped . '/u', '' );
        if ( false === $test ) {
            return 'صيغة التعبير النمطي (REGEX) غير صالحة.';
        }
        return '';
    }

    private static function sanitize_rule_item( $raw, &$error_msg = null ) {
        $error_msg = null;
        if ( ! is_array( $raw ) ) {
            $error_msg = 'بيانات القاعدة غير صالحة.';
            return null;
        }
        $keyword = trim( sanitize_textarea_field( (string) ( $raw['keyword'] ?? '' ) ) );
        $reply_text = trim( sanitize_textarea_field( (string) ( $raw['reply_text'] ?? $raw['replyText'] ?? '' ) ) );
        $raw_img = trim( (string) ( $raw['image_uri'] ?? $raw['imageUri'] ?? '' ) );
        $image_uri = '';
        if ( '' !== $raw_img ) {
            $clean_url = esc_url_raw( $raw_img, [ 'https', 'http' ] );
            if ( '' !== $clean_url && preg_match( '#^https?://#i', $clean_url ) ) {
                $image_uri = $clean_url;
            }
        }
        if ( '' === $keyword || ( '' === $reply_text && '' === $image_uri ) ) {
            $error_msg = 'يرجى إدخال الكلمة المفتاحية ونص الرد بشكل صحيح.';
            return null;
        }

        $match_raw = strtoupper( sanitize_key( (string) ( $raw['match_type'] ?? $raw['matchType'] ?? 'CONTAINS' ) ) );
        $allowed_match = [ 'CONTAINS', 'EXACT', 'STARTS_WITH', 'REGEX' ];
        $match_type = in_array( $match_raw, $allowed_match, true ) ? $match_raw : 'CONTAINS';

        if ( 'REGEX' === $match_type ) {
            $regex_err = self::validate_regex_pattern( $keyword );
            if ( '' !== $regex_err ) {
                $error_msg = $regex_err;
                return null;
            }
        }

        $reply_raw = strtoupper( sanitize_key( (string) ( $raw['reply_type'] ?? $raw['replyType'] ?? 'TEXT' ) ) );
        $allowed_reply = [ 'TEXT', 'IMAGE', 'BOTH' ];
        $reply_type = in_array( $reply_raw, $allowed_reply, true ) ? $reply_raw : 'TEXT';

        $remote_id = sanitize_text_field( (string) ( $raw['remote_id'] ?? $raw['remoteId'] ?? '' ) );
        if ( '' === $remote_id || ! preg_match( '/^[A-Za-z0-9_.:-]{1,80}$/', $remote_id ) ) {
            $remote_id = 'rule_' . substr( hash( 'sha256', $match_type . '|' . strtolower( $keyword ) ), 0, 16 );
        }

        $priority = (int) ( $raw['priority'] ?? 0 );
        $priority = max( -1000, min( 10000, $priority ) );
        $is_enabled = array_key_exists( 'is_enabled', $raw )
            ? (bool) $raw['is_enabled']
            : ( array_key_exists( 'isEnabled', $raw ) ? (bool) $raw['isEnabled'] : true );

        $template_title = sanitize_text_field( (string) ( $raw['template_title'] ?? $raw['templateTitle'] ?? '' ) );
        $updated_at = (int) ( $raw['updated_at'] ?? $raw['updatedAt'] ?? ( time() * 1000 ) );
        if ( $updated_at > 0 && $updated_at < 10000000000 ) {
            $updated_at = $updated_at * 1000;
        }

        return [
            'remote_id'      => $remote_id,
            'keyword'        => function_exists( 'mb_substr' ) ? mb_substr( $keyword, 0, 500, 'UTF-8' ) : substr( $keyword, 0, 500 ),
            'reply_text'     => function_exists( 'mb_substr' ) ? mb_substr( $reply_text, 0, 4000, 'UTF-8' ) : substr( $reply_text, 0, 4000 ),
            'match_type'     => $match_type,
            'is_enabled'     => $is_enabled,
            'priority'       => $priority,
            'reply_type'     => $reply_type,
            'image_uri'      => '' !== $image_uri ? $image_uri : null,
            'template_title' => '' !== $template_title ? $template_title : null,
            'updated_at'     => max( 0, $updated_at ),
        ];
    }

    public static function get_rules( $request = null ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }
        $state = self::read_rules_state();
        $store_name = function_exists( 'get_bloginfo' )
            ? trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) )
            : '';
        $payload = self::attach_diag( $request, [
            'ok'         => true,
            'store_name' => $store_name,
            'revision'   => $state['revision'],
            'updated_at' => $state['updated_at'],
            'rules'      => $state['rules'],
        ], 'sa_rules_pull', '/wp-json/smart-advisor/v1/whatsapp/assistant/rules', 'auth_verified', 200 );

        return self::respond( $payload, 200 );
    }

    public static function sync_rules( $request ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }

        $state = self::read_rules_state();
        $idem_key = method_exists( $request, 'get_header' ) ? trim( (string) $request->get_header( 'Idempotency-Key' ) ) : '';
        if ( '' !== $idem_key && $idem_key === $state['last_event_id'] ) {
            return self::respond( [
                'ok'         => true,
                'duplicate'  => true,
                'revision'   => $state['revision'],
                'updated_at' => $state['updated_at'],
                'rules'      => $state['rules'],
            ], 200, true );
        }

        $expected_rev = absint( $request->get_param( 'expected_revision' ) );
        if ( $state['revision'] > 0 && $expected_rev > 0 && $expected_rev !== $state['revision'] ) {
            return self::respond( [
                'ok'         => false,
                'conflict'   => true,
                'revision'   => $state['revision'],
                'updated_at' => $state['updated_at'],
                'rules'      => $state['rules'],
                'error'      => 'تعارض في نسخة القواعد على الخادم.',
            ], 409 );
        }

        $raw_rules = $request->get_param( 'rules' );
        if ( ! is_array( $raw_rules ) ) {
            return new WP_Error( 'sa_rules_invalid', 'قائمة القواعد مطلوبة بصيغة مصفوفة.', [ 'status' => 400 ] );
        }

        $sanitized = [];
        foreach ( array_slice( $raw_rules, 0, self::MAX_SYNC_RULES ) as $item ) {
            $clean = self::sanitize_rule_item( $item );
            if ( null !== $clean ) {
                $sanitized[ $clean['remote_id'] ] = $clean;
            }
        }

        $replace_all = $request->get_param( 'replace_all' );
        $should_replace = ( null === $replace_all ) || filter_var( $replace_all, FILTER_VALIDATE_BOOLEAN );
        if ( ! $should_replace ) {
            $merged = [];
            foreach ( $state['rules'] as $existing ) {
                if ( isset( $existing['remote_id'] ) ) {
                    $merged[ $existing['remote_id'] ] = $existing;
                }
            }
            foreach ( $sanitized as $rid => $clean ) {
                $merged[ $rid ] = $clean;
            }
            $final_rules = array_values( array_slice( $merged, 0, self::MAX_SYNC_RULES ) );
        } else {
            $final_rules = array_values( $sanitized );
        }

        $new_revision = $state['revision'] + 1;
        $now_ms = time() * 1000;
        $new_state = [
            'revision'      => $new_revision,
            'updated_at'    => $now_ms,
            'last_event_id' => $idem_key,
            'rules'         => $final_rules,
        ];
        update_option( self::RULES_OPTION_KEY, $new_state, false );

        $payload = self::attach_diag( $request, [
            'ok'         => true,
            'revision'   => $new_revision,
            'updated_at' => $now_ms,
            'rules'      => $final_rules,
        ], 'sa_rules_push', '/wp-json/smart-advisor/v1/whatsapp/assistant/rules', 'auth_verified', 200 );

        return self::respond( $payload, 200 );
    }

    public static function delete_rule( $request ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }

        $rule_id = sanitize_text_field( (string) $request->get_param( 'rule_id' ) );
        $state = self::read_rules_state();
        $remaining = array_values( array_filter( $state['rules'], function( $item ) use ( $rule_id ) {
            return (string) ( $item['remote_id'] ?? '' ) !== $rule_id;
        } ) );

        $new_revision = $state['revision'] + 1;
        $now_ms = time() * 1000;
        update_option( self::RULES_OPTION_KEY, [
            'revision'      => $new_revision,
            'updated_at'    => $now_ms,
            'last_event_id' => $state['last_event_id'],
            'rules'         => $remaining,
        ], false );

        return self::respond( [
            'ok'         => true,
            'deleted_id' => $rule_id,
            'revision'   => $new_revision,
            'updated_at' => $now_ms,
            'rules'      => $remaining,
        ], 200 );
    }

    // -------------------------------------------------------------------------
    // Quality & Anti-Duplication Telemetry (/whatsapp/assistant/quality-telemetry)
    // Stores aggregate counters only (no customer PII or chat contents).
    // -------------------------------------------------------------------------

    const TELEMETRY_OPTION_KEY = 'sa_automate_quality_telemetry';

    private static function read_telemetry_state() {
        $raw = get_option( self::TELEMETRY_OPTION_KEY, [] );
        if ( ! is_array( $raw ) ) {
            $raw = [];
        }
        return [
            'total_messages'           => max( 0, (int) ( $raw['total_messages'] ?? 0 ) ),
            'total_replies'            => max( 0, (int) ( $raw['total_replies'] ?? 0 ) ),
            'success_rate_percent'     => max( 0.0, min( 100.0, (float) ( $raw['success_rate_percent'] ?? 0.0 ) ) ),
            'duplicates_prevented'     => max( 0, (int) ( $raw['duplicates_prevented'] ?? 0 ) ),
            'ununderstood_suppressed'  => max( 0, (int) ( $raw['ununderstood_suppressed'] ?? 0 ) ),
            'verified_store_replies'   => max( 0, (int) ( $raw['verified_store_replies'] ?? 0 ) ),
            'avg_quality_score'        => max( 0, min( 100, (int) ( $raw['avg_quality_score'] ?? 0 ) ) ),
            'period'                   => sanitize_key( (string) ( $raw['period'] ?? 'all' ) ),
            'app_version'              => sanitize_text_field( (string) ( $raw['app_version'] ?? '' ) ),
            'updated_at'               => max( 0, (int) ( $raw['updated_at'] ?? 0 ) ),
        ];
    }

    public static function get_quality_telemetry( $request = null ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }
        $state = self::read_telemetry_state();
        $payload = self::attach_diag( $request, [
            'ok'        => true,
            'telemetry' => $state,
        ], 'sa_quality_telemetry_get', '/wp-json/smart-advisor/v1/whatsapp/assistant/quality-telemetry', 'auth_verified', 200 );

        return self::respond( $payload, 200 );
    }

    public static function record_quality_telemetry( $request ) {
        if ( ! self::enabled( 'integration_enabled' ) ) {
            return new WP_Error( 'sa_automate_integration_disabled', 'تكامل AutoMate AI غير مفعّل.', [ 'status' => 403 ] );
        }

        $now_ms = time() * 1000;
        $sanitized = [
            'total_messages'          => max( 0, (int) $request->get_param( 'total_messages' ) ),
            'total_replies'           => max( 0, (int) $request->get_param( 'total_replies' ) ),
            'success_rate_percent'    => max( 0.0, min( 100.0, (float) $request->get_param( 'success_rate_percent' ) ) ),
            'duplicates_prevented'    => max( 0, (int) $request->get_param( 'duplicates_prevented' ) ),
            'ununderstood_suppressed' => max( 0, (int) $request->get_param( 'ununderstood_suppressed' ) ),
            'verified_store_replies'  => max( 0, (int) $request->get_param( 'verified_store_replies' ) ),
            'avg_quality_score'       => max( 0, min( 100, (int) $request->get_param( 'avg_quality_score' ) ) ),
            'period'                  => sanitize_key( (string) ( $request->get_param( 'period' ) ?? 'all' ) ),
            'app_version'             => sanitize_text_field( (string) ( $request->get_param( 'app_version' ) ?? '' ) ),
            'updated_at'              => $now_ms,
        ];

        update_option( self::TELEMETRY_OPTION_KEY, $sanitized, false );

        $payload = self::attach_diag( $request, [
            'ok'        => true,
            'telemetry' => $sanitized,
        ], 'sa_quality_telemetry_push', '/wp-json/smart-advisor/v1/whatsapp/assistant/quality-telemetry', 'auth_verified', 200 );

        return self::respond( $payload, 200 );
    }

    // -------------------------------------------------------------------------
    // Admin Dashboard Helpers (Phase 4 - called by SA_WhatsApp_Settings)
    // -------------------------------------------------------------------------

    public static function get_rules_state_for_admin() {
        return self::read_rules_state();
    }

    public static function get_telemetry_state_for_admin() {
        return self::read_telemetry_state();
    }

    private static function specificity_weight( $match_type ) {
        switch ( strtoupper( (string) $match_type ) ) {
            case 'EXACT':
                return 4;
            case 'REGEX':
                return 3;
            case 'STARTS_WITH':
                return 2;
            default:
                return 1;
        }
    }

    public static function sort_rules_execution_order( array $rules ) {
        usort( $rules, function( $a, $b ) {
            $pa = (int) ( $a['priority'] ?? 0 );
            $pb = (int) ( $b['priority'] ?? 0 );
            if ( $pa !== $pb ) {
                return ( $pb <=> $pa );
            }
            $ua = (int) ( $a['updated_at'] ?? 0 );
            $ub = (int) ( $b['updated_at'] ?? 0 );
            if ( $ua !== $ub ) {
                return ( $ub <=> $ua );
            }
            return strcmp( (string) ( $a['remote_id'] ?? '' ), (string) ( $b['remote_id'] ?? '' ) );
        } );
        return array_values( $rules );
    }

    public static function get_rules_sorted_for_admin() {
        $state = self::read_rules_state();
        return self::sort_rules_execution_order( $state['rules'] );
    }

    public static function detect_rule_priority_conflicts( array $rules ) {
        $enabled = array_values( array_filter( $rules, function( $r ) {
            return ! empty( $r['is_enabled'] );
        } ) );
        if ( count( $enabled ) < 2 ) {
            return [];
        }

        $warnings = [];
        $by_prio = [];
        foreach ( $enabled as $r ) {
            $prio = (int) ( $r['priority'] ?? 0 );
            $by_prio[ $prio ][] = (string) ( $r['keyword'] ?? '' );
        }
        foreach ( $by_prio as $prio => $keywords ) {
            if ( count( $keywords ) > 1 ) {
                $warnings[] = [
                    'type'    => 'duplicate_priority',
                    'message' => sprintf(
                        'تساوي الأولوية (%d) بين القواعد: %s — ترتيب التنفيذ يعتمد على وقت التحديث.',
                        (int) $prio,
                        implode( '، ', array_slice( $keywords, 0, 5 ) )
                    ),
                ];
            }
        }

        $count = count( $enabled );
        for ( $i = 0; $i < $count; $i++ ) {
            $a = $enabled[ $i ];
            $type_a = strtoupper( (string) ( $a['match_type'] ?? 'CONTAINS' ) );
            if ( 'CONTAINS' !== $type_a && 'STARTS_WITH' !== $type_a ) {
                continue;
            }
            $kw_a = self::normalize_ar_text( (string) ( $a['keyword'] ?? '' ) );
            if ( '' === $kw_a ) {
                continue;
            }
            $prio_a = (int) ( $a['priority'] ?? 0 );
            $len_a = function_exists( 'mb_strlen' ) ? mb_strlen( $kw_a, 'UTF-8' ) : strlen( $kw_a );

            for ( $j = 0; $j < $count; $j++ ) {
                if ( $i === $j ) {
                    continue;
                }
                $b = $enabled[ $j ];
                $kw_b = self::normalize_ar_text( (string) ( $b['keyword'] ?? '' ) );
                if ( '' === $kw_b ) {
                    continue;
                }
                $prio_b = (int) ( $b['priority'] ?? 0 );
                if ( $prio_a < $prio_b ) {
                    continue;
                }
                $type_b = strtoupper( (string) ( $b['match_type'] ?? 'CONTAINS' ) );
                $len_b = function_exists( 'mb_strlen' ) ? mb_strlen( $kw_b, 'UTF-8' ) : strlen( $kw_b );
                $b_is_more_specific = ( 'EXACT' === $type_b ) || ( $len_b > $len_a );
                if ( ! $b_is_more_specific ) {
                    continue;
                }
                $shadows = ( 'CONTAINS' === $type_a && false !== strpos( $kw_b, $kw_a ) )
                    || ( 'STARTS_WITH' === $type_a && 0 === strpos( $kw_b, $kw_a ) );
                if ( $shadows ) {
                    $warnings[] = [
                        'type'    => 'shadowing',
                        'message' => sprintf(
                            'القاعدة العامة «%s» (%s، أولوية %d) تسبق أو تتساوى مع القاعدة الأخص «%s» (%s، أولوية %d) وقد تحجبها عن التنفيذ.',
                            (string) ( $a['keyword'] ?? '' ),
                            $type_a,
                            $prio_a,
                            (string) ( $b['keyword'] ?? '' ),
                            $type_b,
                            $prio_b
                        ),
                    ];
                }
            }
        }

        return $warnings;
    }

    public static function admin_upsert_rule( array $input ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
        }
        $err_msg = null;
        $clean = self::sanitize_rule_item( $input, $err_msg );
        if ( null === $clean ) {
            return [ 'ok' => false, 'message' => $err_msg ? $err_msg : 'يرجى إدخال الكلمة المفتاحية ونص الرد بشكل صحيح.' ];
        }

        $state = self::read_rules_state();
        $by_id = [];
        foreach ( $state['rules'] as $existing ) {
            if ( isset( $existing['remote_id'] ) ) {
                $by_id[ $existing['remote_id'] ] = $existing;
            }
        }
        $is_update = isset( $by_id[ $clean['remote_id'] ] );
        if ( ! $is_update && count( $by_id ) >= self::MAX_SYNC_RULES ) {
            return [ 'ok' => false, 'message' => 'تم الوصول إلى الحد الأقصى لعدد القواعد المزامَنة (' . self::MAX_SYNC_RULES . ').' ];
        }

        $clean['updated_at'] = time() * 1000;
        $by_id[ $clean['remote_id'] ] = $clean;
        $saved_rules = array_values( $by_id );
        $new_revision = $state['revision'] + 1;
        update_option( self::RULES_OPTION_KEY, [
            'revision'      => $new_revision,
            'updated_at'    => $clean['updated_at'],
            'last_event_id' => $state['last_event_id'],
            'rules'         => $saved_rules,
        ], false );

        $warnings = self::detect_rule_priority_conflicts( $saved_rules );
        $msg = $is_update
            ? 'تم تحديث القاعدة في ووردبريس بنجاح (النسخة ' . $new_revision . ').'
            : 'تمت إضافة القاعدة إلى ووردبريس بنجاح (النسخة ' . $new_revision . ').';
        if ( ! empty( $warnings ) ) {
            $msg .= ' تنبيه: تم رصد تعارض أو تساوٍ في الأولويات (' . count( $warnings ) . ')؛ يمكنك مراجعته أو استخدام زر ضبط الأولويات تلقائياً.';
        }

        return [
            'ok'       => true,
            'message'  => $msg,
            'warnings' => $warnings,
        ];
    }

    public static function admin_auto_fix_rule_priorities() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
        }
        $state = self::read_rules_state();
        $rules = $state['rules'];
        if ( empty( $rules ) ) {
            return [ 'ok' => false, 'message' => 'لا توجد قواعد لضبط أولوياتها.' ];
        }

        usort( $rules, function( $a, $b ) {
            $en_a = ! empty( $a['is_enabled'] ) ? 1 : 0;
            $en_b = ! empty( $b['is_enabled'] ) ? 1 : 0;
            if ( $en_a !== $en_b ) {
                return ( $en_b <=> $en_a );
            }
            $spec_a = self::specificity_weight( $a['match_type'] ?? 'CONTAINS' );
            $spec_b = self::specificity_weight( $b['match_type'] ?? 'CONTAINS' );
            if ( $spec_a !== $spec_b ) {
                return ( $spec_b <=> $spec_a );
            }
            $kw_a = self::normalize_ar_text( (string) ( $a['keyword'] ?? '' ) );
            $kw_b = self::normalize_ar_text( (string) ( $b['keyword'] ?? '' ) );
            $len_a = function_exists( 'mb_strlen' ) ? mb_strlen( $kw_a, 'UTF-8' ) : strlen( $kw_a );
            $len_b = function_exists( 'mb_strlen' ) ? mb_strlen( $kw_b, 'UTF-8' ) : strlen( $kw_b );
            if ( $len_a !== $len_b ) {
                return ( $len_b <=> $len_a );
            }
            $pa = (int) ( $a['priority'] ?? 0 );
            $pb = (int) ( $b['priority'] ?? 0 );
            if ( $pa !== $pb ) {
                return ( $pb <=> $pa );
            }
            return strcmp( (string) ( $a['remote_id'] ?? '' ), (string) ( $b['remote_id'] ?? '' ) );
        } );

        $now_ms = time() * 1000;
        $total = count( $rules );
        $current_prio = min( 10000, $total * 10 );
        foreach ( $rules as $idx => $item ) {
            $rules[ $idx ]['priority'] = $current_prio;
            $rules[ $idx ]['updated_at'] = $now_ms;
            $current_prio -= 10;
        }

        $new_revision = $state['revision'] + 1;
        update_option( self::RULES_OPTION_KEY, [
            'revision'      => $new_revision,
            'updated_at'    => $now_ms,
            'last_event_id' => $state['last_event_id'],
            'rules'         => array_values( $rules ),
        ], false );

        return [
            'ok'       => true,
            'message'  => 'تم ضبط أولويات القواعد تلقائياً بترتيب الأخص فالأنسب ثم الأعم (النسخة ' . $new_revision . ').',
            'warnings' => self::detect_rule_priority_conflicts( $rules ),
        ];
    }

    public static function admin_toggle_rule( $rule_id, $enabled ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
        }
        $clean_id = sanitize_text_field( (string) $rule_id );
        $state = self::read_rules_state();
        $found = false;
        $now_ms = time() * 1000;
        $updated_rules = [];
        foreach ( $state['rules'] as $item ) {
            if ( (string) ( $item['remote_id'] ?? '' ) === $clean_id ) {
                $item['is_enabled'] = (bool) $enabled;
                $item['updated_at'] = $now_ms;
                $found = true;
            }
            $updated_rules[] = $item;
        }
        if ( ! $found ) {
            return [ 'ok' => false, 'message' => 'لم يتم العثور على القاعدة المطلوبة.' ];
        }
        $new_revision = $state['revision'] + 1;
        update_option( self::RULES_OPTION_KEY, [
            'revision'      => $new_revision,
            'updated_at'    => $now_ms,
            'last_event_id' => $state['last_event_id'],
            'rules'         => $updated_rules,
        ], false );

        return [
            'ok'      => true,
            'message' => $enabled
                ? 'تم تفعيل القاعدة (النسخة ' . $new_revision . ').'
                : 'تم تعطيل القاعدة (النسخة ' . $new_revision . ').',
        ];
    }

    public static function admin_delete_rule( $rule_id ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
        }
        $clean_id = sanitize_text_field( (string) $rule_id );
        $state = self::read_rules_state();
        $remaining = array_values( array_filter( $state['rules'], function( $item ) use ( $clean_id ) {
            return (string) ( $item['remote_id'] ?? '' ) !== $clean_id;
        } ) );
        if ( count( $remaining ) === count( $state['rules'] ) ) {
            return [ 'ok' => false, 'message' => 'القاعدة غير موجودة.' ];
        }
        $now_ms = time() * 1000;
        $new_revision = $state['revision'] + 1;
        update_option( self::RULES_OPTION_KEY, [
            'revision'      => $new_revision,
            'updated_at'    => $now_ms,
            'last_event_id' => $state['last_event_id'],
            'rules'         => $remaining,
        ], false );

        return [
            'ok'      => true,
            'message' => 'تم حذف القاعدة بنجاح (النسخة ' . $new_revision . ').',
        ];
    }

    public static function admin_reset_telemetry() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
        }
        delete_option( self::TELEMETRY_OPTION_KEY );
        return [
            'ok'      => true,
            'message' => 'تمت إعادة ضبط عدادات الجودة بنجاح.',
        ];
    }
}
