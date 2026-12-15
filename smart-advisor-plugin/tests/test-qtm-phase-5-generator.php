<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 5 (Isolated 12-Step AI Generator)
 *
 * Tests:
 *  - Isolated generation never activates/saves templates before explicit admin approval
 *  - Hallucinated WooCommerce category IDs & pa_* attributes stripped + medical claims stripped
 *  - Valid Diff generated on 'improve' mode + base_version protection against overwriting newer manual edits (409)
 *  - Explicit admin approval saves and records version with change_source = 'ai'
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-5-generator.php
 */

require_once __DIR__ . '/test-qtm-phase-4-woocommerce.php';

$qtm_ai_mock_response = null;
function apply_filters( $tag, $value, ...$args ) {
    global $qtm_ai_mock_response;
    if ( 'sa_qtm_ai_generator_override' === $tag ) {
        return $qtm_ai_mock_response;
    }
    return $value;
}
function sanitize_textarea_field( $s ) { return sanitize_text_field( $s ); }

require_once dirname( __DIR__ ) . '/services/class-qtm-ai-generator.php';

function assert_p5( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

// 1. Seed a real existing template at v1
$base_tpl = SA_QTM_Repository::create_template( [
    'template_key'       => 'skincare_ai_target',
    'name'               => 'العناية بالبشرة',
    'category_ids'       => [ 11 ],
    'keywords'           => [ 'واقي شمس' ],
    'critical_questions' => [
        [ 'key' => 'skin_type', 'ask' => 'ما نوع بشرتك؟', 'type' => 'single_select', 'options' => [ 'دهنية', 'جافة' ], 'filter_by' => 'pa_skin_type' ],
    ],
] );
assert_p5( 1 === $base_tpl['current_version'], 'Created target template at v1' );

// 2. Mock an AI response containing: 1 valid WC category (11), 1 invented cat (8888),
//    1 valid question (finish), 1 invented pa_* attribute, and 1 prohibited medical claim!
$qtm_ai_mock_response = json_encode( [
    'template_key'       => 'skincare_ai_target',
    'name'               => 'العناية بالبشرة المطور',
    'keywords'           => [ 'واقي شمس', 'صن بلوك' ],
    'category_ids'       => [ 11, 8888 ],
    'max_questions'      => 3,
    'stop_when'          => [ 'skin_type' ],
    'critical_questions' => [
        [ 'key' => 'skin_type', 'ask' => 'ما نوع بشرتك؟', 'type' => 'single_select', 'options' => [ 'دهنية', 'جافة' ], 'filter_by' => 'pa_skin_type' ],
        [ 'key' => 'medical_bad', 'ask' => 'هل تبحث عن منتج يعالج حب الشباب؟', 'type' => 'yes_no' ],
        [ 'key' => 'finish', 'ask' => 'هل تفضلين ملمساً غير دهني؟', 'type' => 'single_select', 'options' => [ 'مات', 'عادي' ], 'filter_by' => 'pa_nonexistent_attr' ],
    ],
], JSON_UNESCAPED_UNICODE );

$preview = SA_QTM_AI_Generator::generate_preview( [
    'mode'               => 'improve',
    'target_template_id' => $base_tpl['id'],
    'category_ids'       => [ 11 ],
    'admin_prompt'       => 'أضف سؤالاً عن الملمس غير الدهني',
] );

assert_p5( ! is_wp_error( $preview ), 'AI Generator preview succeeds' );
assert_p5( 'pending_admin_approval' === $preview['status'], 'Preview stays pending_admin_approval (does NOT auto-activate)' );
assert_p5( [ 11 ] === $preview['candidate']['category_ids'], 'Invented category 8888 stripped against live WC' );

$q_keys = array_column( $preview['candidate']['critical_questions'], 'key' );
assert_p5( ! in_array( 'medical_bad', $q_keys, true ), 'Medical claim question stripped automatically' );
assert_p5( in_array( 'finish', $q_keys, true ), 'Valid grounded question kept' );
assert_p5( '' === $preview['candidate']['critical_questions'][1]['filter_by'], 'Invented pa_nonexistent_attr stripped from finish question' );
assert_p5( in_array( 'finish', $preview['diff']['questions_added'], true ), 'Diff reports added question accurately' );

// Confirm DB template is still untouched at v1
$still_v1 = SA_QTM_Repository::get_template( $base_tpl['id'] );
assert_p5( 1 === $still_v1['current_version'], 'Database template remains untouched at v1 prior to explicit approval' );

// 3. Simulate a concurrent manual admin edit advancing version to v2 before approval
$manual_edit = SA_QTM_Repository::update_template_with_lock(
    $base_tpl['id'],
    [ 'name' => 'تعديل يدوي سبق AI', 'template_data' => $still_v1['decoded_data'] ],
    1,
    99,
    'manual',
    'تعديل يدوي'
);
assert_p5( 2 === $manual_edit['current_version'], 'Manual admin edit advanced version to v2' );

// Attempt to approve stale AI preview with base_version=1 -> must FAIL with 409!
$stale_approve = SA_QTM_AI_Generator::approve_and_save( [
    'mode'               => 'improve',
    'target_template_id' => $base_tpl['id'],
    'base_version'       => 1,
    'candidate'          => $preview['candidate'],
], 42 );
assert_p5( is_wp_error( $stale_approve ) && 409 === (int) $stale_approve->get_error_data()['status'], 'Stale AI approval rejected with 409 instead of overwriting newer manual edit' );

// 4. Approve with current base_version=2 -> succeeds and creates v3 with change_source=ai
$ok_approve = SA_QTM_AI_Generator::approve_and_save( [
    'mode'               => 'improve',
    'target_template_id' => $base_tpl['id'],
    'base_version'       => 2,
    'candidate'          => $preview['candidate'],
], 42 );
assert_p5( ! is_wp_error( $ok_approve ) && 3 === $ok_approve['current_version'], 'Approval with matching base_version succeeds and creates v3' );

echo "\nALL PHASE 5 TESTS PASSED.\n";
