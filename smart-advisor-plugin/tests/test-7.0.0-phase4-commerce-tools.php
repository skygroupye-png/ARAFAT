<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 4:
 * Verified WooCommerce Commerce Tools, Safe WhatsApp Cart Staging,
 * Permission Guard Approval/Rejection, Single-Use Signed Cart Link,
 * Order Ownership Enforcement & Group Chat Blocking.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase4-commerce-tools.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-7.0.0' );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

$sa_test_usermeta = [];
$sa_test_filters  = [];

if ( ! function_exists( 'sa_test_assert' ) ) {
    function sa_test_assert( $cond, $msg ) {
        if ( ! $cond ) {
            fwrite( STDERR, "FAIL: {$msg}\n" );
            exit( 1 );
        }
        echo "PASS: {$msg}\n";
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
    function add_action( $tag, $cb, $prio = 10 ) {}
    function home_url( $path = '' ) { return 'https://shop.example.com' . $path; }
    function wc_get_cart_url() { return 'https://shop.example.com/cart/'; }
    function add_query_arg( $args, $url ) {
        $sep = false === strpos( $url, '?' ) ? '?' : '&';
        return $url . $sep . http_build_query( $args );
    }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 32 ) ), 0, (int) $len ); }
    function update_user_meta( $uid, $k, $v ) {
        global $sa_test_usermeta;
        $sa_test_usermeta[ $uid ][ $k ] = $v;
        return true;
    }
    function get_user_meta( $uid, $k, $single = false ) {
        global $sa_test_usermeta;
        return $sa_test_usermeta[ $uid ][ $k ] ?? '';
    }
    function delete_user_meta( $uid, $k ) {
        global $sa_test_usermeta;
        unset( $sa_test_usermeta[ $uid ][ $k ] );
        return true;
    }
}

class SA_Phase4_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $pending_actions = [];
    private $next_action = 1;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function insert( $table, $data, $format = [] ) {
        $id = $this->next_action++;
        $this->insert_id = $id;
        $this->pending_actions[ $id ] = array_merge( [ 'id' => $id, 'decision_source' => '', 'execution_result' => null ], $data );
        return 1;
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $sql_str = (string) $sql;
        if ( preg_match( "/WHERE action_token = '([^']+)'/", $sql_str, $m ) ) {
            foreach ( $this->pending_actions as $r ) {
                if ( $r['action_token'] === stripslashes( $m[1] ) ) return [ $r ];
            }
        }
        if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status = '([^']+)'/", $sql_str, $m ) ) {
            $sh = stripslashes( $m[1] );
            $st = stripslashes( $m[2] );
            foreach ( array_reverse( $this->pending_actions, true ) as $r ) {
                if ( $r['sender_hash'] === $sh && $r['status'] === $st ) return [ $r ];
            }
        }
        return [];
    }

    public function query( $sql ) {
        $sql_str = (string) $sql;
        if ( preg_match( "/UPDATE {$this->prefix}sa_agent_pending_actions\s+SET status = 'EXPIRED'.*?WHERE sender_hash = '([^']+)'\s+AND status = 'PENDING_APPROVAL'/s", $sql_str, $m ) ) {
            foreach ( $this->pending_actions as &$r ) {
                if ( $r['sender_hash'] === stripslashes( $m[1] ) && $r['status'] === 'PENDING_APPROVAL' ) $r['status'] = 'EXPIRED';
            }
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_agent_pending_actions\s+SET status = '([^']+)',\s+decision_source = '([^']*)',\s+execution_result = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status = 'PENDING_APPROVAL'/s", $sql_str, $m ) ) {
            $id = (int) $m[4];
            if ( ! isset( $this->pending_actions[ $id ] ) || $this->pending_actions[ $id ]['status'] !== 'PENDING_APPROVAL' ) return 0;
            $this->pending_actions[ $id ]['status'] = $m[1];
            $this->pending_actions[ $id ]['decision_source'] = $m[2];
            $this->pending_actions[ $id ]['execution_result'] = '' !== $m[3] ? stripslashes( $m[3] ) : null;
            return 1;
        }
        return 0;
    }
}

$wpdb = new SA_Phase4_Mock_WPDB();

class SA_Phase4_Mock_Product {
    private $id;
    private $name;
    private $price;
    private $stock;
    public function __construct( $id, $name, $price, $stock = true ) {
        $this->id = $id; $this->name = $name; $this->price = $price; $this->stock = $stock;
    }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_status() { return 'publish'; }
    public function is_visible() { return true; }
    public function is_purchasable() { return true; }
    public function is_in_stock() { return $this->stock; }
    public function get_price() { return $this->price; }
    public function get_price_html() { return $this->price . ' ر.س'; }
}

class SA_Phase4_Mock_Order {
    private $id;
    private $cid;
    private $status;
    private $total;
    public function __construct( $id, $cid, $status, $total ) {
        $this->id = $id; $this->cid = $cid; $this->status = $status; $this->total = $total;
    }
    public function get_id() { return $this->id; }
    public function get_order_number() { return (string) $this->id; }
    public function get_customer_id() { return $this->cid; }
    public function get_status() { return $this->status; }
    public function get_formatted_order_total() { return $this->total . ' ر.س'; }
    public function get_item_count() { return 2; }
}

$sa_mock_products = [
    101 => new SA_Phase4_Mock_Product( 101, 'خلاط كهربائي برو', '350', true ),
    102 => new SA_Phase4_Mock_Product( 102, 'عجانة غير متوفرة', '900', false ),
];
$sa_mock_orders = [
    5001 => new SA_Phase4_Mock_Order( 5001, 42, 'processing', '380' ),
    9999 => new SA_Phase4_Mock_Order( 9999, 888, 'completed', '1200' ), // belongs to different user!
];

function wc_get_product( $id ) {
    global $sa_mock_products;
    return $sa_mock_products[ (int) $id ] ?? null;
}
function wc_get_products( $args ) {
    global $sa_mock_products;
    return [ $sa_mock_products[101] ];
}
function wc_get_order( $id ) {
    global $sa_mock_orders;
    return $sa_mock_orders[ (int) $id ] ?? null;
}
function wc_get_orders( $args ) {
    global $sa_mock_orders;
    $cid = (int) ( $args['customer_id'] ?? 0 );
    $out = [];
    foreach ( $sa_mock_orders as $o ) {
        if ( $o->get_customer_id() === $cid ) $out[] = $o;
    }
    return $out;
}

class SA_WhatsApp_Inbox {
    public static function verify_sender_phone_ownership( $req, $phone, $cfg = [] ) {
        return [ 'allowed' => '967777111222' === preg_replace( '/[^0-9]/', '', (string) $phone ) ];
    }
}

class SA_WhatsApp_Magic_Link {
    public static function find_user_by_phone( $phone ) {
        return '967777111222' === preg_replace( '/[^0-9]/', '', (string) $phone ) ? 42 : 0;
    }
    public static function is_user_eligible( $uid ) {
        return 42 === (int) $uid || 888 === (int) $uid;
    }
}

class MockReq4 {
    private $params = [];
    public function __construct( $p = [] ) { $this->params = $p; }
    public function get_param( $k ) { return $this->params[ $k ] ?? null; }
}

require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-agent-commerce-tools.php';

$sh  = hash( 'sha256', '967777111222' );
$req = new MockReq4( [ 'phone' => '967777111222' ] );
$ctx = [
    'sender'         => '967777111222',
    'sender_hash'    => $sh,
    'is_group'       => false,
    'active_context' => [ 'last_product_ids' => [ 101 ] ],
    'config'         => [],
];

// -----------------------------------------------------------------------------
// 1. Cart Staging Creates PENDING_APPROVAL + Interactive Buttons (No Mutation)
// -----------------------------------------------------------------------------
$stage = SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_CART,
    'search_query' => 'أضف خلاط للسلة',
    'trace_id'     => 'tr_cart_1',
], $req, $ctx );

sa_test_assert( is_array( $stage ) && false !== strpos( $stage['reply'], 'هل تؤكد إضافة' ) && ! empty( $stage['whatsapp_interactive']['buttons'] ), 'Cart tool stages PENDING_APPROVAL with interactive WhatsApp buttons' );
sa_test_assert( '' === get_user_meta( 42, SA_Agent_Commerce_Tools::META_CART_HASH, true ), 'Signed cart link is NOT issued before explicit customer approval' );

// -----------------------------------------------------------------------------
// 2. Customer Rejects -> Cancels Action Cleanly
// -----------------------------------------------------------------------------
$pending = SA_Agent_Store::get_active_pending_action( $sh );
$rej_res = SA_Agent_Commerce_Tools::handle_pending_decision( null, [
    'pending_action'   => $pending,
    'pending_decision' => 'reject',
], $req, $ctx );
sa_test_assert( 'PENDING_REJECTED' === ( $rej_res['intent'] ?? '' ) && '' === get_user_meta( 42, SA_Agent_Commerce_Tools::META_CART_HASH, true ), 'Rejection marks REJECTED and leaves user cart untouched' );

// -----------------------------------------------------------------------------
// 3. Customer Re-stages & Approves -> Issues Single-Use Signed Cart Link
// -----------------------------------------------------------------------------
SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_CART,
    'search_query' => 'خلاط',
    'trace_id'     => 'tr_cart_2',
], $req, $ctx );
$pending2 = SA_Agent_Store::get_active_pending_action( $sh );

$app_res = SA_Agent_Commerce_Tools::handle_pending_decision( null, [
    'pending_action'   => $pending2,
    'pending_decision' => 'approve',
], $req, $ctx );
sa_test_assert( 'CART_APPROVED_READY' === ( $app_res['intent'] ?? '' ) && ! empty( $app_res['cart_url'] ) && false !== strpos( $app_res['cart_url'], 'sa_wa_cart=' ), 'Approval atomically issues signed WhatsApp Cart link' );
sa_test_assert( '' !== get_user_meta( 42, SA_Agent_Commerce_Tools::META_CART_HASH, true ), 'Signed cart token hash persisted for user 42' );

// Replay same approval again -> blocked!
$dup_res = SA_Agent_Commerce_Tools::handle_pending_decision( null, [
    'pending_action'   => $pending2,
    'pending_decision' => 'approve',
], $req, $ctx );
sa_test_assert( 'PENDING_ALREADY_CONSUMED' === ( $dup_res['intent'] ?? '' ), 'Duplicate approval blocked cleanly' );

// -----------------------------------------------------------------------------
// 4. Verified Order Lookup + Cross-Customer Isolation + Group Blocking
// -----------------------------------------------------------------------------
$own_order = SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_ORDER,
    'search_query' => 'حالة طلبي #5001',
], $req, $ctx );
sa_test_assert( false !== strpos( $own_order['reply'], '#5001' ) && false !== strpos( $own_order['reply'], 'قيد التجهيز' ), 'Verified customer views own order #5001 status cleanly' );

$other_order = SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_ORDER,
    'search_query' => 'حالة طلبي #9999',
], $req, $ctx );
sa_test_assert( false === strpos( $other_order['reply'], '#9999' ) && false !== strpos( $other_order['reply'], 'لم أجد طلباً' ), 'Customer cannot view another user order #9999' );

$grp_ctx = array_merge( $ctx, [ 'is_group' => true ] );
$grp_block = SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_ORDER,
    'search_query' => 'وين طلبي',
], $req, $grp_ctx );
sa_test_assert( 'GROUP_BLOCKED' === ( $grp_block['intent'] ?? '' ), 'Group chat strictly blocked from order lookups' );

$unverified = SA_Agent_Commerce_Tools::handle_sensitive_tool( null, [
    'tool'         => SA_Agent_Core::TOOL_ORDER,
    'search_query' => 'وين طلبي',
], new MockReq4( [ 'phone' => '967770000000' ] ), array_merge( $ctx, [ 'sender' => '967770000000' ] ) );
sa_test_assert( false !== strpos( $unverified['reply'], 'اربط حسابي' ), 'Unverified phone guided safely to link account first' );

echo "ALL PHASE 4 TESTS PASSED!\n";
