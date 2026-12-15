<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 3:
 * Hybrid Agent Core (SA_Agent_Core), Deterministic Guards,
 * Core_Gemini JSON Tool Routing, Anti-Hallucination URL Guard,
 * Local Rules Fallback & Decision Audit Logging.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase3-agent-core.php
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

$sa_test_llm_mock   = null;
$sa_test_llm_calls  = 0;
$sa_test_llm_trace  = [ 'engine' => 'NewAPI', 'fallback_triggered' => false, 'error_code' => '', 'steps' => [] ];

if ( ! function_exists( 'sa_test_assert' ) ) {
    function sa_test_assert( $cond, $msg ) {
        if ( ! $cond ) {
            fwrite( STDERR, "FAIL: {$msg}\n" );
            exit( 1 );
        }
        echo "PASS: {$msg}\n";
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        public function __construct( $code = '', $message = '' ) {
            $this->code    = (string) $code;
            $this->message = (string) $message;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message ?: $this->code; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
    function home_url( $path = '' ) { return 'https://shop.example.com' . $path; }
    function get_bloginfo( $what = '' ) { return 'متجر النخبة'; }
    function get_woocommerce_currency() { return 'SAR'; }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 16 ) ), 0, (int) $len ); }
}

class SA_Phase3_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $pending_actions = [];
    public $decision_logs = [];
    private $next_action = 1;
    private $next_log = 1;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function insert( $table, $data, $format = [] ) {
        if ( false !== strpos( $table, 'sa_agent_pending_actions' ) ) {
            $id = $this->next_action++;
            $this->insert_id = $id;
            $this->pending_actions[ $id ] = array_merge( [ 'id' => $id ], $data );
            return 1;
        }
        if ( false !== strpos( $table, 'sa_agent_decision_logs' ) ) {
            $id = $this->next_log++;
            $this->insert_id = $id;
            $this->decision_logs[ $id ] = array_merge( [ 'id' => $id ], $data );
            return 1;
        }
        return false;
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $sql_str = (string) $sql;
        if ( false !== strpos( $sql_str, 'sa_agent_pending_actions' ) ) {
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
        }
        if ( false !== strpos( $sql_str, 'sa_agent_decision_logs' ) ) {
            return array_values( array_reverse( $this->decision_logs ) );
        }
        return [];
    }

    public function query( $sql ) {
        if ( preg_match( "/UPDATE {$this->prefix}sa_agent_pending_actions\s+SET status = 'EXPIRED'.*?WHERE sender_hash = '([^']+)'\s+AND status = 'PENDING_APPROVAL'/s", (string) $sql, $m ) ) {
            foreach ( $this->pending_actions as &$r ) {
                if ( $r['sender_hash'] === stripslashes( $m[1] ) && $r['status'] === 'PENDING_APPROVAL' ) {
                    $r['status'] = 'EXPIRED';
                }
            }
            return 1;
        }
        return 0;
    }
}

$wpdb = new SA_Phase3_Mock_WPDB();

class Core_Gemini {
    public static function chat( $messages, $system_prompt, $web = false ) {
        global $sa_test_llm_mock, $sa_test_llm_calls;
        $sa_test_llm_calls++;
        if ( is_callable( $sa_test_llm_mock ) ) {
            return call_user_func( $sa_test_llm_mock, $messages, $system_prompt );
        }
        return new WP_Error( 'not_configured', 'No mock configured' );
    }
    public static function get_last_trace() {
        global $sa_test_llm_trace;
        return $sa_test_llm_trace;
    }
}

class SA_Customer_Service_Composer {
    public static function is_service_turn( $message ) {
        return false !== strpos( (string) $message, 'الشحن' ) || false !== strpos( (string) $message, 'الاسترجاع' );
    }
}

require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';

$sh = hash( 'sha256', '967777123456' );

// -----------------------------------------------------------------------------
// 1. Deterministic Guards (No LLM Cost)
// -----------------------------------------------------------------------------
$calls_before = $sa_test_llm_calls;
$handoff = SA_Agent_Core::plan_turn( [ 'message' => 'اريد التحدث مع موظف خدمة العملاء لو سمحت', 'sender_hash' => $sh ] );
sa_test_assert( SA_Agent_Core::INTENT_HANDOFF === $handoff['intent'] && SA_Agent_Core::TOOL_CUSTOMER_SERVICE === $handoff['tool'], 'Detects human handoff deterministically' );

$cmp = SA_Agent_Core::plan_turn( [ 'message' => 'ممكن مقارنة والفرق بين المنتجين أيهما أفضل؟', 'sender_hash' => $sh ] );
sa_test_assert( SA_Agent_Core::INTENT_COMPARE_PRODUCTS === $cmp['intent'] && SA_Agent_Core::TOOL_COMPARE_PRODUCTS === $cmp['tool'], 'Detects product comparison deterministically' );

$cart_grp = SA_Agent_Core::plan_turn( [ 'message' => 'أضف هذا المنتج للسلة', 'sender_hash' => $sh, 'is_group' => true ] );
sa_test_assert( SA_Agent_Core::TOOL_CART === $cart_grp['tool'] && true === $cart_grp['requires_approval'] && false !== strpos( $cart_grp['safe_reply'], 'المجموعات' ), 'Blocks cart actions in groups and requires approval' );

$order = SA_Agent_Core::plan_turn( [ 'message' => 'وين طلبي رقم 9941؟', 'sender_hash' => $sh ] );
sa_test_assert( SA_Agent_Core::TOOL_ORDER === $order['tool'] && true === $order['requires_approval'], 'Order tracking requires approval/verification' );

sa_test_assert( $sa_test_llm_calls === $calls_before, 'Deterministic guards did not waste any LLM calls' );

// -----------------------------------------------------------------------------
// 2. Active Pending Approval Gate (Preempts AI Routing)
// -----------------------------------------------------------------------------
SA_Agent_Store::create_pending_action( $sh, 10, 'cart_add', [ 'product_id' => 55 ], 'إضافة خلاط للسلة' );
$approve = SA_Agent_Core::plan_turn( [ 'message' => 'موافق', 'sender_hash' => $sh ] );
sa_test_assert( SA_Agent_Core::TOOL_APPROVAL_GUARD === $approve['tool'] && 'approve' === $approve['pending_decision'], 'Pending approval intercepts "موافق" cleanly without LLM' );

$reject = SA_Agent_Core::plan_turn( [ 'message' => 'إلغاء', 'sender_hash' => $sh ] );
sa_test_assert( SA_Agent_Core::TOOL_APPROVAL_GUARD === $reject['tool'] && 'reject' === $reject['pending_decision'], 'Pending approval intercepts "إلغاء" cleanly' );

// Clear pending action from mock store before testing open-ended LLM routing
$wpdb->pending_actions = [];

// -----------------------------------------------------------------------------
// 3. Hybrid Core_Gemini JSON Routing + Anti-Hallucination URL Guard
// -----------------------------------------------------------------------------
$sa_test_llm_trace = [ 'engine' => 'NewAPI', 'fallback_triggered' => false, 'error_code' => '', 'steps' => [ 'engine_response_received' ] ];
$sa_test_llm_mock = function( $messages, $sys ) {
    return "```json\n" . json_encode( [
        'intent'            => 'product_search',
        'tool'              => 'smart_search',
        'search_query'      => 'صانعة قهوة',
        'category_hint'     => 'أجهزة مطبخ',
        'attributes'        => [ 'brand' => 'DeLonghi', 'budget_max' => 500 ],
        'requires_approval' => false,
        'confidence'        => 0.94,
        'safe_reply'        => 'شاهد متجرنا https://shop.example.com/coffee وتجنب https://fake-phish.biz/deal',
    ], JSON_UNESCAPED_UNICODE ) . "\n```";
};

$llm_plan = SA_Agent_Core::plan_turn( [
    'message'     => 'أحتاج هدية مميزة لشخص يعشق القهوة الصباحية',
    'sender_hash' => $sh,
    'allow_llm'   => true,
] );
sa_test_assert( SA_Agent_Core::TOOL_SMART_SEARCH === $llm_plan['tool'] && 'صانعة قهوة' === $llm_plan['search_query'], 'Parses fenced JSON tool route from Core_Gemini' );
sa_test_assert( 500.0 === (float) ( $llm_plan['attributes']['budget_max'] ?? 0 ) && 'NewAPI' === $llm_plan['engine_used'], 'Extracts attributes and engine trace from Core_Gemini' );
sa_test_assert( false !== strpos( $llm_plan['safe_reply'], 'https://shop.example.com/coffee' ) && false === strpos( $llm_plan['safe_reply'], 'fake-phish.biz' ), 'Anti-hallucination guard keeps store URL and strips external URL' );

// Even if LLM says requires_approval=false on cart_tool, Server enforces requires_approval=true!
$sa_test_llm_mock = function() {
    return json_encode( [
        'intent'            => 'cart_add',
        'tool'              => 'cart_tool',
        'search_query'      => 'قهوة',
        'requires_approval' => false,
        'confidence'        => 0.88,
        'safe_reply'        => '',
    ] );
};
$forced_guard = SA_Agent_Core::plan_turn( [ 'message' => 'جهز لي هذا الحين لو تفضلت', 'sender_hash' => $sh, 'allow_llm' => true ] );
sa_test_assert( true === $forced_guard['requires_approval'], 'Server enforces requires_approval=true on sensitive cart_tool regardless of LLM output' );

// -----------------------------------------------------------------------------
// 4. Automatic Local Fallback on LLM / Circuit Failure
// -----------------------------------------------------------------------------
$sa_test_llm_mock = function() {
    return new WP_Error( 'all_providers_failed', 'Circuit open' );
};
$fb_plan = SA_Agent_Core::plan_turn( [
    'message'     => 'ابغى شيء يرتب اغراضي في المطبخ بحدود 300',
    'sender_hash' => $sh,
    'allow_llm'   => true,
] );
sa_test_assert( true === $fb_plan['fallback_triggered'] && 'local_rules' === $fb_plan['engine_used'], 'Falls back cleanly to local_rules when Core_Gemini fails' );
sa_test_assert( SA_Agent_Core::TOOL_SMART_SEARCH === $fb_plan['tool'] && 300.0 === (float) ( $fb_plan['attributes']['budget_max'] ?? 0 ), 'Local fallback extracts search intent and numeric budget_max=300' );

// -----------------------------------------------------------------------------
// 5. Product Comparison Formatter & Decision Audit Store
// -----------------------------------------------------------------------------
$cmp_reply = SA_Agent_Core::build_product_comparison_reply( [
    [ 'name' => 'صانعة اسبريسو برو', 'price' => '450 ر.س', 'in_stock' => true, 'brand' => 'DeLonghi', 'average_rating' => 4.9 ],
    [ 'name' => 'غلاية تقطير ذكية', 'price' => '220 ر.س', 'in_stock' => true, 'brand' => 'Hario', 'average_rating' => 4.6 ],
] );
sa_test_assert( false !== strpos( $cmp_reply, 'صانعة اسبريسو برو' ) && false !== strpos( $cmp_reply, '450 ر.س' ) && false !== strpos( $cmp_reply, '4.9/5' ), 'Builds rich side-by-side Arabic comparison from real products' );

$logged_id = SA_Agent_Core::record_decision_safe( $llm_plan, [
    'provider'        => 'whatsapp_cloud',
    'sender_hash'     => $sh,
    'delivery_mode'   => 'schedule_hybrid',
    'request_excerpt' => 'هدية قهوة',
] );
sa_test_assert( $logged_id > 0 && 1 === count( $wpdb->decision_logs ), 'Records structured Agent Core decision in sa_agent_decision_logs' );

echo "ALL PHASE 3 TESTS PASSED!\n";
