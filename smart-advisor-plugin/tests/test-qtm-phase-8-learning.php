<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 8 (Continuous Learning)
 *
 * Tests:
 *  - Privacy: zero raw phone/session/message text stored in suggestion or session tables
 *  - Unique-session deduplication threshold (only surfaces actionable suggestions when min_unique met)
 *  - Never auto-activates new question into live templates prior to explicit admin Apply
 *  - Admin Apply creates a new template version safely and rejects duplicate concurrent Apply with 409
 *  - Medical claims blocked from entering suggestions
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-8-learning.php
 */

require_once __DIR__ . '/test-qtm-phase-4-woocommerce.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-learning-service.php';

function assert_p8( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

SA_QTM_Repository::update_settings( [
    'learning_enabled'                  => true,
    'learning_min_unique_conversations' => 2,
] );

$tpl = SA_QTM_Repository::create_template( [
    'template_key'       => 'skincare_learning_target',
    'name'               => 'العناية بالبشرة للتعلم',
    'category_ids'       => [ 11 ],
    'keywords'           => [ 'واقي شمس' ],
    'critical_questions' => [
        [ 'key' => 'skin_type', 'ask' => 'ما نوع بشرتك؟', 'type' => 'single_select', 'options' => [ 'دهنية', 'جافة' ] ],
    ],
    'stop_when'          => [ 'skin_type' ],
] );

// 1. Block medical claim suggestion from entering queue
$med = SA_QTM_Learning_Service::record_uncovered_need(
    $tpl['id'],
    'medical_cure',
    [ 'key' => 'medical_cure', 'ask' => 'هل يعالج حب الشباب؟', 'options' => [ 'نعم' ] ],
    '+966500000111'
);
assert_p8( null === $med, 'Blocks medical claim from entering learning queue' );

// 2. Record two occurrences in the SAME phone session -> unique_conversations must be 1 (below threshold 2)
$raw_phone = '+966551234567';
SA_QTM_Learning_Service::record_uncovered_need(
    $tpl['id'],
    'acne_marks_finish',
    [ 'key' => 'acne_marks_finish', 'ask' => 'هل تفضلين تركيبة مات خالية من الزيوت؟', 'options' => [ 'مات', 'عادي' ] ],
    $raw_phone
);
$s_after_1 = SA_QTM_Learning_Service::record_uncovered_need(
    $tpl['id'],
    'acne_marks_finish',
    [ 'key' => 'acne_marks_finish', 'ask' => 'هل تفضلين تركيبة مات خالية من الزيوت؟', 'options' => [ 'مات', 'عادي' ] ],
    $raw_phone
);
assert_p8( 2 === (int) $s_after_1['occurrence_count'] && 1 === (int) $s_after_1['unique_conversations'], 'Deduplicates repeat occurrences in same session' );
assert_p8( 0 === count( SA_QTM_Learning_Service::get_actionable_suggestions() ), 'Does NOT surface suggestion below min_unique=2 threshold' );

// Verify zero raw phone number leaks into DB records
global $wpdb;
$dump = json_encode( [ $wpdb->suggestions, $wpdb->suggestion_sessions ], JSON_UNESCAPED_UNICODE );
assert_p8( false === strpos( $dump, '966551234567' ), 'Zero raw phone numbers / PII persisted in learning tables' );

// 3. Second unique session crosses threshold -> surfaces in actionable list, template still untouched at v1
SA_QTM_Learning_Service::record_uncovered_need(
    $tpl['id'],
    'acne_marks_finish',
    [ 'key' => 'acne_marks_finish', 'ask' => 'هل تفضلين تركيبة مات خالية من الزيوت؟', 'options' => [ 'مات', 'عادي' ] ],
    '+966559998887'
);
$actionable = SA_QTM_Learning_Service::get_actionable_suggestions();
assert_p8( 1 === count( $actionable ) && 2 === (int) $actionable[0]['unique_conversations'], 'Surfaces suggestion once unique_conversations reaches threshold=2' );

$still_v1 = SA_QTM_Repository::get_template( $tpl['id'] );
assert_p8( 1 === $still_v1['current_version'] && 1 === count( $still_v1['decoded_data']['critical_questions'] ), 'Template remains untouched prior to explicit admin apply' );

// 4. Explicit admin Apply updates template to v2 and marks suggestion applied
$applied = SA_QTM_Learning_Service::apply_suggestion_to_template( $actionable[0]['id'], [ 'template_id' => $tpl['id'] ], 42 );
assert_p8( ! is_wp_error( $applied ) && 2 === $applied['template']['current_version'], 'Admin apply appends question cleanly as template v2' );
assert_p8( 2 === count( $applied['template']['decoded_data']['critical_questions'] ), 'Applied question appears in template critical_questions' );

// 5. Duplicate Apply is rejected with 409
$dup_apply = SA_QTM_Learning_Service::apply_suggestion_to_template( $actionable[0]['id'], [ 'template_id' => $tpl['id'] ], 43 );
assert_p8( is_wp_error( $dup_apply ) && 409 === (int) $dup_apply->get_error_data()['status'], 'Second concurrent apply is rejected with 409' );

echo "\nALL PHASE 8 TESTS PASSED.\n";
