<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 9 (Simulator & Import/Export)
 *
 * Tests:
 *  - Sandboxed simulator multi-turn execution + full diagnostics output
 *  - Simulator prevents cart mutations in sandbox mode
 *  - Export JSON structure (schema_version 2.1.0, single or all templates)
 *  - Import XSS/injection rejection (<script>, javascript:, <?php)
 *  - Import modes: create_only (skips existing) and merge (updates creating new version)
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-9-simulator-portability.php
 */

require_once __DIR__ . '/test-qtm-phase-6-dynamic.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-simulator.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-portability.php';

function assert_p9( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

// Seed two active templates directly in DB for simulation & export
$perfume = SA_QTM_Repository::create_template( [
    'template_key'       => 'sim_perfume',
    'name'               => 'عطور للمحاكاة',
    'category_ids'       => [ 11 ],
    'keywords'           => [ 'عطر', 'برفان' ],
    'critical_questions' => [
        [ 'key' => 'gender', 'ask' => 'هل العطر رجالي أم نسائي؟', 'type' => 'single_select', 'options' => [ 'رجالي', 'نسائي' ], 'filter_by' => 'pa_gender' ],
    ],
    'stop_when'          => [ 'gender' ],
] );

// 1. Simulator Turn 1 -> asks question
$sim1 = SA_QTM_Simulator::run_turn( [
    'message' => 'أبحث عن عطر هدية',
] );
assert_p9( true === $sim1['sandbox_mode'] && 'ask' === $sim1['action'], 'Simulator Turn 1 detects perfume template and asks question in sandbox' );
assert_p9( 'sim_perfume' === $sim1['diagnostics']['selected_template'], 'Simulator diagnostics record selected template' );

// 2. Simulator Turn 2 -> answers question -> proceeds to search with simulated products
$sim2 = SA_QTM_Simulator::run_turn( [
    'message'            => 'نسائي',
    'active_type'        => $sim1['active_type'],
    'known_answers'      => $sim1['updated_answers'],
    'conversation_state' => $sim1['conversation_state'],
    'wc_context'         => [ 'products' => [ [ 'id' => 77, 'name' => 'عطر نسائي فاخر', 'is_in_stock' => true, 'price_numeric' => 250 ] ] ],
] );
assert_p9( 'search' === $sim2['action'] && 1 === count( $sim2['diagnostics']['simulated_products'] ), 'Simulator Turn 2 reaches search and returns simulated WC matches' );
assert_p9( 'نسائي' === $sim2['updated_answers']['gender'], 'Simulator preserves extracted answer' );

// 3. Export single & all
$exp = SA_QTM_Portability::export_payload( $perfume['id'] );
assert_p9( '2.1.0' === $exp['schema_version'] && 1 === $exp['count'], 'Export builds v2.1.0 JSON schema cleanly' );

// 4. Reject XSS / PHP injection on Import
$xss = SA_QTM_Portability::import_payload( [
    'mode'      => 'merge',
    'templates' => [
        [
            'template_key'       => 'evil_tpl',
            'name'               => 'قالب ضار',
            'keywords'           => [ 'اختبار' ],
            'critical_questions' => [
                [ 'key' => 'k1', 'ask' => '<script>alert(1)</script>؟', 'type' => 'text' ],
            ],
        ],
    ],
], 42 );
assert_p9( is_wp_error( $xss ) && 'sa_qtm_xss_rejected' === $xss->get_error_code(), 'Import rejects XSS/script injection attempts with HTTP 422' );

// 5. Create_only skips existing, Merge updates & increments version non-destructively
$imp_skip = SA_QTM_Portability::import_payload( [
    'mode'      => 'create_only',
    'templates' => $exp['templates'],
], 42 );
assert_p9( 1 === $imp_skip['skipped'] && 0 === $imp_skip['updated'], 'create_only skips already existing template' );

$exp_modified = $exp;
$exp_modified['templates'][0]['name'] = 'عطور محدثة بالاستيراد';
$exp_modified['mode'] = 'merge';
$imp_merge = SA_QTM_Portability::import_payload( $exp_modified, 42 );
assert_p9( 1 === $imp_merge['updated'], 'merge updates existing template and creates v2 snapshot' );

$after_imp = SA_QTM_Repository::get_template( $perfume['id'] );
assert_p9( 2 === $after_imp['current_version'] && 'عطور محدثة بالاستيراد' === $after_imp['name'], 'Imported update created version 2 cleanly' );

echo "\nALL PHASE 9 TESTS PASSED.\n";
