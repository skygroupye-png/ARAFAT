<?php
/**
 * Smart Advisor - Question Template Manager Admin & Simulator REST Controller
 *
 * Exposes /wp-json/smart-advisor/v1/admin/* endpoints strictly gated behind
 * manage_woocommerce / manage_options and WordPress REST Nonce verification.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_REST_Controller {

    const NAMESPACE_V1 = 'smart-advisor/v1';
    const MAX_IMPORT_BYTES = 524288; // 512 KB cap to prevent DoS via oversized JSON

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function admin_permission( $request = null ) {
        if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
            return new WP_Error( 'sa_qtm_unauthorized', 'يتطلب تسجيل الدخول كمسؤول.', [ 'status' => 401 ] );
        }
        $allowed = ( function_exists( 'current_user_can' ) && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) );
        if ( ! $allowed ) {
            return new WP_Error( 'sa_qtm_forbidden', 'ليست لديك صلاحية إدارة قوالب الأسئلة الذكية.', [ 'status' => 403 ] );
        }
        // Require valid REST Nonce for browser admin requests (X-WP-Nonce or _wpnonce).
        if ( function_exists( 'wp_verify_nonce' ) && is_object( $request ) && method_exists( $request, 'get_header' ) ) {
            $nonce = (string) $request->get_header( 'X-WP-Nonce' );
            if ( '' === $nonce && method_exists( $request, 'get_param' ) ) {
                $nonce = (string) $request->get_param( '_wpnonce' );
            }
            if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
                return new WP_Error( 'sa_qtm_invalid_nonce', 'رمز الحماية (REST Nonce) مفقود أو منتهي الصلاحية.', [ 'status' => 403 ] );
            }
        }
        return true;
    }

    public static function register_routes() {
        if ( ! function_exists( 'register_rest_route' ) ) {
            return;
        }

        // Templates collection
        register_rest_route( self::NAMESPACE_V1, '/admin/templates', [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'list_templates' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'create_template' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
        ] );

        // Single template CRUD
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'get_template' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ __CLASS__, 'update_template' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ __CLASS__, 'delete_template' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/admin/templates/reorder', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'reorder_templates' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/admin/templates/validate', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'validate_template' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/admin/templates/(?P<id>\d+)/versions', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'get_versions' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/admin/templates/(?P<id>\d+)/restore', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'restore_version' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE_V1, '/admin/templates/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'get_settings' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'save_settings' ],
                'permission_callback' => [ __CLASS__, 'admin_permission' ],
            ],
        ] );

        // AI Template Generator endpoints (Phase 5)
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/generate', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'generate_template_preview' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/preview', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'preview_template_diff' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/approve', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'approve_generated_template' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        // Export / Import endpoints (Phase 9)
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/export', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'export_templates' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/templates/import', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'import_templates' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        // Learning suggestions endpoints (Phase 8)
        register_rest_route( self::NAMESPACE_V1, '/admin/suggestions', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'list_suggestions' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/suggestions/(?P<id>\d+)/approve', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'approve_suggestion' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/suggestions/(?P<id>\d+)/reject', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'reject_suggestion' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/suggestions/(?P<id>\d+)/apply', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'apply_suggestion' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        // WooCommerce auto-reader & sync endpoints (Phase 4)
        register_rest_route( self::NAMESPACE_V1, '/admin/woocommerce/categories', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'wc_categories' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/woocommerce/attributes', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'wc_attributes' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
        register_rest_route( self::NAMESPACE_V1, '/admin/woocommerce/sync', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'wc_sync' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );

        // Simulator endpoint (Phase 9)
        register_rest_route( self::NAMESPACE_V1, '/admin/simulator', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'simulate_conversation' ],
            'permission_callback' => [ __CLASS__, 'admin_permission' ],
        ] );
    }

    public static function list_templates( $request ) {
        $status    = sanitize_key( (string) $request->get_param( 'status' ) );
        $templates = SA_QTM_Repository::list_templates( [ 'status' => $status ] );
        $bindings  = SA_QTM_Repository::get_template_bindings();
        $by_tpl    = [];
        foreach ( $bindings as $b ) {
            $tid = (int) ( $b['template_id'] ?? 0 );
            $by_tpl[ $tid ][] = $b;
        }
        $stats = self::compute_dashboard_stats( $templates, $bindings );

        foreach ( $templates as &$tpl ) {
            $tpl['bindings'] = $by_tpl[ $tpl['id'] ] ?? [];
        }
        unset( $tpl );

        return new WP_REST_Response( [
            'ok'        => true,
            'stats'     => $stats,
            'templates' => $templates,
        ], 200 );
    }

    public static function get_template( $request ) {
        $id  = absint( $request->get_param( 'id' ) );
        $tpl = SA_QTM_Repository::get_template( $id );
        if ( ! $tpl ) {
            return new WP_Error( 'sa_qtm_not_found', 'القالب غير موجود.', [ 'status' => 404 ] );
        }
        $tpl['bindings'] = SA_QTM_Repository::get_template_bindings( $id );
        return new WP_REST_Response( [ 'ok' => true, 'template' => $tpl ], 200 );
    }

    public static function create_template( $request ) {
        $body = self::json_body( $request );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_Repository::create_template( $body, $user, 'manual', sanitize_text_field( (string) ( $body['change_summary'] ?? 'إنشاء قالب من المحرر' ) ) );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && ! empty( $res['id'] ) ) {
            SA_QTM_WooCommerce_Reader::sync_template_bindings( (int) $res['id'] );
        }
        return new WP_REST_Response( [ 'ok' => true, 'template' => SA_QTM_Repository::get_template( (int) $res['id'] ) ], 201 );
    }

    public static function update_template( $request ) {
        $id               = absint( $request->get_param( 'id' ) );
        $body             = self::json_body( $request );
        $expected_version = absint( $body['current_version'] ?? $body['expected_version'] ?? 0 );
        $user             = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $summary          = sanitize_text_field( (string) ( $body['change_summary'] ?? 'تعديل من المحرر المرئي' ) );

        $res = SA_QTM_Repository::update_template_with_lock( $id, $body, $expected_version, $user, 'manual', $summary );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            SA_QTM_WooCommerce_Reader::sync_template_bindings( $id );
        }
        return new WP_REST_Response( [ 'ok' => true, 'template' => SA_QTM_Repository::get_template( $id ) ], 200 );
    }

    public static function delete_template( $request ) {
        $id = absint( $request->get_param( 'id' ) );
        if ( ! SA_QTM_Repository::get_template( $id ) ) {
            return new WP_Error( 'sa_qtm_not_found', 'القالب غير موجود.', [ 'status' => 404 ] );
        }
        $ok = SA_QTM_Repository::delete_template( $id );
        return new WP_REST_Response( [ 'ok' => (bool) $ok, 'deleted_id' => $id ], 200 );
    }

    public static function reorder_templates( $request ) {
        $body = self::json_body( $request );
        $ids  = array_values( array_filter( array_map( 'absint', (array) ( $body['ordered_ids'] ?? [] ) ) ) );
        SA_QTM_Repository::reorder_priorities( $ids );
        return new WP_REST_Response( [ 'ok' => true, 'ordered_ids' => $ids ], 200 );
    }

    public static function validate_template( $request ) {
        $body = self::json_body( $request );
        $raw  = isset( $body['template_data'] ) && is_array( $body['template_data'] ) ? $body['template_data'] : $body;
        $val  = SA_QTM_Repository::validate_template_payload( $raw, true );
        return new WP_REST_Response( [
            'ok'       => $val['valid'],
            'valid'    => $val['valid'],
            'errors'   => $val['errors'],
            'warnings' => $val['warnings'],
            'sanitized'=> $val['sanitized'],
        ], 200 );
    }

    public static function get_versions( $request ) {
        $id       = absint( $request->get_param( 'id' ) );
        $versions = SA_QTM_Repository::get_versions( $id );
        return new WP_REST_Response( [ 'ok' => true, 'versions' => $versions ], 200 );
    }

    public static function restore_version( $request ) {
        $id              = absint( $request->get_param( 'id' ) );
        $body            = self::json_body( $request );
        $target_version  = absint( $body['target_version'] ?? 0 );
        $expected_curr   = absint( $body['expected_current_version'] ?? $body['current_version'] ?? 0 );
        $user            = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;

        $res = SA_QTM_Repository::restore_version( $id, $target_version, $expected_curr, $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'template' => $res ], 200 );
    }

    public static function get_settings( $request ) {
        return new WP_REST_Response( [ 'ok' => true, 'settings' => SA_QTM_Repository::get_settings() ], 200 );
    }

    public static function save_settings( $request ) {
        $body = self::json_body( $request );
        $res  = SA_QTM_Repository::update_settings( $body );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'settings' => $res ], 200 );
    }

    public static function generate_template_preview( $request ) {
        if ( ! class_exists( 'SA_QTM_AI_Generator' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'مولد القوالب غير محمل.', [ 'status' => 501 ] );
        }
        $body = self::json_body( $request );
        $res  = SA_QTM_AI_Generator::generate_preview( $body );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'preview' => $res ], 200 );
    }

    public static function preview_template_diff( $request ) {
        $body      = self::json_body( $request );
        $tid       = absint( $body['template_id'] ?? 0 );
        $candidate = is_array( $body['template_data'] ?? null ) ? $body['template_data'] : [];
        $current   = $tid > 0 ? SA_QTM_Repository::get_template( $tid ) : null;
        $from_data = $current ? $current['decoded_data'] : [];
        return new WP_REST_Response( [
            'ok'           => true,
            'base_version' => $current ? (int) $current['current_version'] : 0,
            'diff'         => SA_QTM_Repository::compute_diff( $from_data, $candidate ),
        ], 200 );
    }

    public static function approve_generated_template( $request ) {
        if ( ! class_exists( 'SA_QTM_AI_Generator' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'مولد القوالب غير محمل.', [ 'status' => 501 ] );
        }
        $body = self::json_body( $request );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_AI_Generator::approve_and_save( $body, $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'template' => $res ], 200 );
    }

    public static function export_templates( $request ) {
        $id = absint( $request->get_param( 'id' ) );
        if ( class_exists( 'SA_QTM_Portability' ) ) {
            $payload = SA_QTM_Portability::export_payload( $id );
            return new WP_REST_Response( [ 'ok' => true, 'export' => $payload ], 200 );
        }
        $templates = $id > 0 ? array_filter( [ SA_QTM_Repository::get_template( $id ) ] ) : SA_QTM_Repository::list_templates();
        return new WP_REST_Response( [ 'ok' => true, 'export' => [ 'schema_version' => '2.1.0', 'templates' => array_values( $templates ) ] ], 200 );
    }

    public static function import_templates( $request ) {
        $raw = method_exists( $request, 'get_body' ) ? (string) $request->get_body() : '';
        if ( strlen( $raw ) > self::MAX_IMPORT_BYTES ) {
            return new WP_Error( 'sa_qtm_import_too_large', 'حجم ملف الاستيراد يتجاوز الحد المسموح (512 كيلوبايت).', [ 'status' => 413 ] );
        }
        if ( ! class_exists( 'SA_QTM_Portability' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'وحدة الاستيراد والتصدير غير محملة.', [ 'status' => 501 ] );
        }
        $body = self::json_body( $request );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_Portability::import_payload( $body, $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'result' => $res ], 200 );
    }

    public static function list_suggestions( $request ) {
        $status     = sanitize_key( (string) $request->get_param( 'status' ) );
        $settings   = SA_QTM_Repository::get_settings();
        $min_unique = null !== $request->get_param( 'min_unique' )
            ? absint( $request->get_param( 'min_unique' ) )
            : ( ( '' === $status || 'pending' === $status ) ? (int) ( $settings['learning_min_unique_conversations'] ?? 1 ) : 0 );
        $items = SA_QTM_Repository::list_suggestions( $status, $min_unique );
        return new WP_REST_Response( [
            'ok'         => true,
            'min_unique' => $min_unique,
            'suggestions'=> $items,
        ], 200 );
    }

    public static function approve_suggestion( $request ) {
        $id   = absint( $request->get_param( 'id' ) );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_Repository::review_suggestion( $id, 'approved', $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'suggestion' => $res ], 200 );
    }

    public static function reject_suggestion( $request ) {
        $id   = absint( $request->get_param( 'id' ) );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_Repository::review_suggestion( $id, 'rejected', $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'suggestion' => $res ], 200 );
    }

    public static function apply_suggestion( $request ) {
        if ( ! class_exists( 'SA_QTM_Learning_Service' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'خدمة التعلم غير محملة.', [ 'status' => 501 ] );
        }
        $id   = absint( $request->get_param( 'id' ) );
        $body = self::json_body( $request );
        $user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
        $res  = SA_QTM_Learning_Service::apply_suggestion_to_template( $id, $body, $user );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return new WP_REST_Response( [ 'ok' => true, 'applied' => $res ], 200 );
    }

    public static function wc_categories( $request ) {
        if ( ! class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            return new WP_REST_Response( [ 'ok' => true, 'categories' => [] ], 200 );
        }
        return new WP_REST_Response( [ 'ok' => true, 'categories' => SA_QTM_WooCommerce_Reader::get_categories() ], 200 );
    }

    public static function wc_attributes( $request ) {
        if ( ! class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            return new WP_REST_Response( [ 'ok' => true, 'attributes' => [] ], 200 );
        }
        return new WP_REST_Response( [ 'ok' => true, 'attributes' => SA_QTM_WooCommerce_Reader::get_attributes_with_values() ], 200 );
    }

    public static function wc_sync( $request ) {
        if ( ! class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'قارئ WooCommerce غير محمل.', [ 'status' => 501 ] );
        }
        $body = self::json_body( $request );
        $tid  = absint( $body['template_id'] ?? 0 );
        $res  = $tid > 0 ? SA_QTM_WooCommerce_Reader::sync_template_bindings( $tid ) : SA_QTM_WooCommerce_Reader::sync_all_templates();
        return new WP_REST_Response( [ 'ok' => true, 'sync' => $res ], 200 );
    }

    public static function simulate_conversation( $request ) {
        if ( ! class_exists( 'SA_QTM_Simulator' ) ) {
            return new WP_Error( 'sa_qtm_not_ready', 'محاكي القوالب غير محمل.', [ 'status' => 501 ] );
        }
        $body = self::json_body( $request );
        $res  = SA_QTM_Simulator::run_turn( $body );
        return new WP_REST_Response( [ 'ok' => true, 'simulation' => $res ], 200 );
    }

    private static function compute_dashboard_stats( array $templates, array $bindings ) {
        $active_count      = 0;
        $disabled_count    = 0;
        $total_questions   = 0;
        $conditional_count = 0;
        $needs_review      = 0;

        foreach ( $templates as $t ) {
            if ( ( $t['status'] ?? '' ) === 'active' ) {
                $active_count++;
            } else {
                $disabled_count++;
            }
            $qs = (array) ( $t['decoded_data']['critical_questions'] ?? [] );
            $total_questions += count( $qs );
            foreach ( $qs as $q ) {
                if ( ! empty( $q['depends_on'] ) ) {
                    $conditional_count++;
                }
            }
        }

        $sync_counts = [ 'valid' => 0, 'missing' => 0, 'changed' => 0 ];
        $flagged_tpls = [];
        foreach ( $bindings as $b ) {
            $st = (string) ( $b['sync_status'] ?? 'valid' );
            if ( isset( $sync_counts[ $st ] ) ) {
                $sync_counts[ $st ]++;
            }
            if ( 'valid' !== $st ) {
                $flagged_tpls[ (int) ( $b['template_id'] ?? 0 ) ] = true;
            }
        }
        $needs_review = count( $flagged_tpls );

        $pending_suggestions = count( SA_QTM_Repository::list_suggestions( 'pending', 0 ) );

        return [
            'total_templates'       => count( $templates ),
            'active_templates'      => $active_count,
            'disabled_templates'    => $disabled_count,
            'total_questions'       => $total_questions,
            'conditional_questions' => $conditional_count,
            'pending_suggestions'   => $pending_suggestions,
            'templates_need_review' => $needs_review,
            'woocommerce_sync'      => $sync_counts,
        ];
    }

    private static function json_body( $request ) {
        if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
            $params = $request->get_json_params();
            if ( is_array( $params ) ) {
                return $params;
            }
        }
        return [];
    }
}
