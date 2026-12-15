<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 6 (Dynamic Questions Engine)
 *
 * Tests:
 *  - Dynamic question emitted (max 1) for high-impact uncovered need ("آثار الحبوب") when in-stock WC match exists
 *  - Dynamic question blocked if matching WooCommerce products are absent or out of stock only
 *  - Dynamic question blocked if it implies a medical/therapeutic claim
 *  - Timeout (>3s ceiling) or failure silently discards dynamic question and proceeds to search cleanly
 *  - Never repeats previously asked dynamic question and respects max_dynamic_questions_per_session
 *  - Generic `depends_on` activation in next_required_question_meta()
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-6-dynamic.php
 */

require_once __DIR__ . '/test-qtm-phase-4-woocommerce.php';

$qtm_dyn_mock = null;
function apply_filters( $tag, $value, ...$args ) {
    global $qtm_dyn_mock;
    if ( 'sa_qtm_dynamic_question_override' === $tag ) {
        if ( is_callable( $qtm_dyn_mock ) ) {
            return call_user_func_array( $qtm_dyn_mock, $args );
        }
        return $qtm_dyn_mock;
    }
    return $value;
}
function add_filter( $tag, $cb, $prio = 10 ) {}
function remove_filter( $tag, $cb, $prio = 10 ) {}

require_once dirname( __DIR__ ) . '/services/class-qtm-memory-layer.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-dynamic-engine.php';

function assert_p6( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

SA_QTM_Repository::update_settings( [
    'enabled'                           => true,
    'dynamic_questions_enabled'         => true,
    'ai_timeout_seconds'                => 3,
    'max_dynamic_questions_per_session' => 2,
    'dynamic_confidence_threshold'      => 0.65,
] );

$tpl_def = [
    '_db_id'             => 1,
    'category_ids'       => [ 11 ],
    'critical_questions' => [
        [ 'key' => 'skin_type', 'ask' => 'ما نوع بشرتك؟', 'type' => 'single_select', 'options' => [ 'دهنية', 'جافة' ] ],
        [
            'key'        => 'oily_spf_finish',
            'ask'        => 'هل تفضلين لمسة مات غير لامعة؟',
            'type'       => 'single_select',
            'options'    => [ 'مات', 'طبيعي' ],
            'depends_on' => [ 'key' => 'skin_type', 'operator' => 'in', 'values' => [ 'دهنية' ] ],
        ],
    ],
    'stop_when' => [ 'skin_type' ],
];

$products_ok = [
    [ 'id' => 1, 'name' => 'واقي شمس مات خالي من الزيوت للبشرة الدهنية', 'description' => 'مناسب للبشرة الدهنية المعرضة لآثار الحبوب oil free matte', 'is_in_stock' => true, 'price_numeric' => 85, 'attributes_flat' => [ 'مات', 'خالي من الزيوت' ] ],
];

// 1. Generic depends_on question activation check
$next_q = Service_Conversation_Analyzer::next_required_question_meta( $tpl_def, [ 'skin_type' => 'دهنية' ], [] );
assert_p6( is_array( $next_q ) && 'oily_spf_finish' === $next_q['question_key'], 'Generic depends_on triggers child question when parent matches' );

$skip_q = Service_Conversation_Analyzer::next_required_question_meta( $tpl_def, [ 'skin_type' => 'جافة' ], [] );
assert_p6( null === $skip_q, 'Generic depends_on skips child question when parent condition is false' );

// 2. Dynamic question succeeds ONLY when grounded in real in-stock WC products
$qtm_dyn_mock = [
    'question_key' => 'acne_marks_finish',
    'intent_key'   => 'acne_marks_finish',
    'ask'          => 'هل تفضلين تركيبة خالي من الزيوت (مات) لا تسد المسام؟ سؤال ثانٍ؟',
    'input_type'   => 'single_select',
    'options'      => [ 'خالي من الزيوت', 'مات' ],
    'confidence'   => 0.90,
];

$dyn = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'بشرتي دهنية وأعاني من آثار الحبوب، عندكم واقي شمس؟',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [ 'skin_type' => 'دهنية', 'oily_spf_finish' => 'مات' ],
    'memory'     => [ 'dynamic_questions_asked' => 0, 'asked_dynamic_keys' => [] ],
    'session_id' => 'sess_1',
    'wc_context' => [ 'products' => $products_ok ],
] );

assert_p6( is_array( $dyn ) && true === $dyn['is_dynamic'], 'Dynamic engine returns grounded dynamic question' );
assert_p6( false === strpos( $dyn['ask'], 'سؤال ثانٍ؟' ), 'Enforces strictly ONE question mark per dynamic turn' );

// 3. Dynamic question blocked when store products lack the requested feature
$dyn_no_match = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'بشرتي دهنية وأعاني من آثار الحبوب',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [ 'skin_type' => 'دهنية' ],
    'memory'     => [],
    'wc_context' => [ 'products' => [ [ 'id' => 9, 'name' => 'مرطب عام', 'description' => 'ترطيب عادي بدون تفاصيل', 'is_in_stock' => true, 'price_numeric' => 50, 'attributes_flat' => [ 'عادي' ] ] ] ],
] );
assert_p6( null === $dyn_no_match, 'Blocks dynamic question when no WC product supports the attribute/feature' );

// 4. Blocks medical claim inside dynamic question output
$qtm_dyn_mock['ask'] = 'هل تبحث عن واقي شمس يعالج حب الشباب نهائياً؟';
$dyn_med = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'بشرتي دهنية وأعاني من آثار الحبوب',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [ 'skin_type' => 'دهنية' ],
    'memory'     => [],
    'wc_context' => [ 'products' => $products_ok ],
] );
assert_p6( null === $dyn_med, 'Blocks dynamic question containing unverified medical/therapeutic claim' );

// 5. Blocks repetition & enforces session max dynamic question cap
$qtm_dyn_mock['ask'] = 'هل تفضلين خالي من الزيوت؟';
$dyn_repeat = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'عندي آثار الحبوب',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [],
    'memory'     => [ 'dynamic_questions_asked' => 1, 'asked_dynamic_keys' => [ 'acne_marks_finish' ] ],
    'wc_context' => [ 'products' => $products_ok ],
] );
assert_p6( null === $dyn_repeat, 'Never repeats an already asked dynamic question key' );

$dyn_capped = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'عندي آثار الحبوب',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [],
    'memory'     => [ 'dynamic_questions_asked' => 2, 'asked_dynamic_keys' => [] ],
    'wc_context' => [ 'products' => $products_ok ],
] );
assert_p6( null === $dyn_capped, 'Respects max_dynamic_questions_per_session cap' );

// 6. Enforces hard <= 3s ceiling even if AI callback stalls (>3s)
SA_QTM_Repository::update_settings( [ 'ai_timeout_seconds' => 1 ] );
$qtm_dyn_mock = function() {
    usleep( 1150000 ); // 1.15s > 1s configured timeout
    return [
        'question_key' => 'acne_marks_finish',
        'ask'          => 'هل تفضلين خالي من الزيوت؟',
        'confidence'   => 0.95,
    ];
};
$dyn_late = SA_QTM_Dynamic_Engine::evaluate( [
    'message'    => 'أعاني من آثار الحبوب',
    'type_slug'  => 'sunscreen',
    'type_def'   => $tpl_def,
    'known'      => [],
    'memory'     => [],
    'wc_context' => [ 'products' => $products_ok ],
] );
assert_p6( null === $dyn_late, 'Discards late dynamic AI response exceeding timeout ceiling cleanly' );

echo "\nALL PHASE 6 TESTS PASSED.\n";
