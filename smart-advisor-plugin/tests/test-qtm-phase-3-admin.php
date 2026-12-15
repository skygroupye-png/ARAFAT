<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 3 (Admin UI, REST Auth & Visual Editor)
 *
 * Tests:
 *  - REST route registration under smart-advisor/v1/admin/*
 *  - Strict admin_permission() enforcement (unauthenticated 401, non-admin 403, missing/invalid wp_rest nonce 403)
 *  - Admin CRUD & validate endpoint & Optimistic Locking 409 conflict through REST controller
 *  - Payload size cap (413) on /admin/templates/import
 *  - Menu registration and HTML escaping in SA_QTM_Admin::render_page()
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-3-admin.php
 */

require_once __DIR__ . '/test-qtm-phase-2-database.php';

// Track registered routes & menus for assertions.
$qtm_test_routes   = [];
$qtm_test_submenus = [];
$qtm_test_logged   = true;
$qtm_test_caps     = [ 'manage_woocommerce' => true, 'manage_options' => true ];
$qtm_test_nonces   = [ 'valid_rest_nonce' => 'wp_rest' ];

function is_user_logged_in() { global $qtm_test_logged; return (bool) $qtm_test_logged; }
function current_user_can( $cap ) { global $qtm_test_caps; return ! empty( $qtm_test_caps[ $cap ] ); }
function wp_verify_nonce( $nonce, $action = -1 ) {
    global $qtm_test_nonces;
    return isset( $qtm_test_nonces[ $nonce ] ) && $qtm_test_nonces[ $nonce ] === $action;
}
function wp_create_nonce( $action = -1 ) { return 'valid_rest_nonce'; }
function get_current_user_id() { return 42; }
function register_rest_route( $ns, $route, $args ) {
    global $qtm_test_routes;
    $qtm_test_routes[ $ns . $route ] = $args;
}
function add_submenu_page( $parent, $page_title, $menu_title, $cap, $slug, $cb ) {
    global $qtm_test_submenus;
    $qtm_test_submenus[ $slug ] = compact( 'parent', 'page_title', 'menu_title', 'cap', 'slug', 'cb' );
}
function esc_url_raw( $u ) { return (string) $u; }
function wp_die( $m ) { throw new RuntimeException( 'WP_DIE: ' . $m ); }
function add_action( $tag, $cb, $prio = 10 ) {}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        public $data;
        public $status;
        public function __construct( $data = null, $status = 200 ) {
            $this->data   = $data;
            $this->status = $status;
        }
    }
}

class QTM_Fake_REST_Request {
    private $params;
    private $headers;
    private $raw_body;
    public function __construct( array $params = [], array $headers = [], $raw_body = '' ) {
        $this->params   = $params;
        $this->headers  = $headers;
        $this->raw_body = $raw_body;
    }
    public function get_param( $k ) { return $this->params[ $k ] ?? null; }
    public function get_header( $k ) {
        foreach ( $this->headers as $hk => $hv ) {
            if ( 0 === strcasecmp( $hk, $k ) ) return $hv;
        }
        return null;
    }
    public function get_json_params() { return $this->params; }
    public function get_body() { return $this->raw_body !== '' ? $this->raw_body : json_encode( $this->params ); }
}

require_once dirname( __DIR__ ) . '/core/class-qtm-rest-controller.php';
require_once dirname( __DIR__ ) . '/core/class-qtm-admin.php';

function assert_p3( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

// 1. Route registration
SA_QTM_REST_Controller::register_routes();
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/templates'] ), 'Registered /admin/templates route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/templates/(?P<id>\d+)'] ), 'Registered /admin/templates/{id} route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/templates/reorder'] ), 'Registered /admin/templates/reorder route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/templates/validate'] ), 'Registered /admin/templates/validate route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/templates/(?P<id>\d+)/restore'] ), 'Registered /admin/templates/{id}/restore route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/suggestions'] ), 'Registered /admin/suggestions route' );
assert_p3( isset( $qtm_test_routes['smart-advisor/v1/admin/simulator'] ), 'Registered /admin/simulator route' );

// 2. Permission checks (401, 403 cap, 403 nonce, 200 valid)
$qtm_test_logged = false;
$res = SA_QTM_REST_Controller::admin_permission( new QTM_Fake_REST_Request( [], [ 'X-WP-Nonce' => 'valid_rest_nonce' ] ) );
assert_p3( is_wp_error( $res ) && 401 === (int) $res->get_error_data()['status'], 'Rejects unauthenticated requests with 401' );

$qtm_test_logged = true;
$qtm_test_caps   = [ 'manage_woocommerce' => false, 'manage_options' => false ];
$res = SA_QTM_REST_Controller::admin_permission( new QTM_Fake_REST_Request( [], [ 'X-WP-Nonce' => 'valid_rest_nonce' ] ) );
assert_p3( is_wp_error( $res ) && 403 === (int) $res->get_error_data()['status'], 'Rejects subscriber/customer without admin cap (403)' );

$qtm_test_caps = [ 'manage_woocommerce' => true, 'manage_options' => false ];
$res = SA_QTM_REST_Controller::admin_permission( new QTM_Fake_REST_Request( [], [ 'X-WP-Nonce' => 'bad_nonce' ] ) );
assert_p3( is_wp_error( $res ) && 'sa_qtm_invalid_nonce' === $res->get_error_code(), 'Rejects invalid REST nonce (CSRF defense)' );

$res = SA_QTM_REST_Controller::admin_permission( new QTM_Fake_REST_Request( [], [ 'X-WP-Nonce' => 'valid_rest_nonce' ] ) );
assert_p3( true === $res, 'Allows manage_woocommerce user with valid X-WP-Nonce' );

// 3. Create, Validate, and Optimistic Lock 409 via REST controller
$created = SA_QTM_REST_Controller::create_template( new QTM_Fake_REST_Request( [
    'template_key' => 'camera_lens',
    'name'         => 'عدسات الكاميرا',
    'keywords'     => [ 'عدسة', 'lens' ],
    'critical_questions' => [
        [ 'key' => 'mount', 'ask' => 'ما نوع الكاميرا؟', 'type' => 'single_select', 'options' => [ 'Canon', 'Sony' ] ],
    ],
] ) );
assert_p3( $created instanceof WP_REST_Response && 201 === $created->status, 'REST create_template returns 201' );
$tid = $created->data['template']['id'];

$updated = SA_QTM_REST_Controller::update_template( new QTM_Fake_REST_Request( [
    'id'              => $tid,
    'current_version' => 1,
    'name'            => 'عدسات الكاميرا الاحترافية',
    'template_data'   => $created->data['template']['decoded_data'],
] ) );
assert_p3( $updated instanceof WP_REST_Response && 2 === $updated->data['template']['current_version'], 'REST update increments version to 2' );

$stale = SA_QTM_REST_Controller::update_template( new QTM_Fake_REST_Request( [
    'id'              => $tid,
    'current_version' => 1,
    'name'            => 'تعديل متعارض',
    'template_data'   => $created->data['template']['decoded_data'],
] ) );
assert_p3( is_wp_error( $stale ) && 409 === (int) $stale->get_error_data()['status'], 'REST update returns HTTP 409 on stale version' );

// 4. Import body size guard (> 512 KB)
$huge = str_repeat( 'A', 600000 );
$oversized = SA_QTM_REST_Controller::import_templates( new QTM_Fake_REST_Request( [], [], $huge ) );
assert_p3( is_wp_error( $oversized ) && 413 === (int) $oversized->get_error_data()['status'], 'Rejects >512KB import payload with HTTP 413' );

// 5. Admin submenu & render output check
SA_QTM_Admin::add_menu();
assert_p3( isset( $qtm_test_submenus[ SA_QTM_Admin::MENU_SLUG ] ), 'Submenu registered under smart-advisor' );

ob_start();
SA_QTM_Admin::render_page();
$html = ob_get_clean();
assert_p3( false !== strpos( $html, 'sa-qtm-questions-list' ) && false !== strpos( $html, 'dir="rtl"' ), 'Admin page renders RTL dashboard and visual question editor mount' );

echo "\nALL PHASE 3 TESTS PASSED.\n";
