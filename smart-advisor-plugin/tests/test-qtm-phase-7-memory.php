<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 7 (Unified Context & Memory Layer)
 *
 * Tests:
 *  - Tracks provenance source (`explicit`, `inferred`, `declined`, `corrected`) per answer
 *  - Declined questions ("لا أعرف", "مو مهم", "الأفضل") are marked declined and NEVER asked again
 *  - Declining budget applies `sort_override = popularity`
 *  - Customer self-correction updates known value, marks `source = corrected`, and clears stale
 *    conditional child answers whose `depends_on` no longer matches
 *  - Flat `known` scalar map remains intact for Service_Smart_Search
 *  - Session isolation across distinct conversation_state objects
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-7-memory.php
 */

require_once __DIR__ . '/test-qtm-phase-6-dynamic.php';

function assert_p7( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

$type_def = [
    'critical_questions' => [
        [ 'key' => 'gender', 'ask' => 'لمن الهدية؟', 'type' => 'single_select', 'options' => [ 'رجالي', 'نسائي' ] ],
        [
            'key'        => 'scent_notes',
            'ask'        => 'هل تفضل روائح العود أم المنعشة؟',
            'type'       => 'single_select',
            'options'    => [ 'عود', 'منعشة' ],
            'depends_on' => [ 'key' => 'gender', 'operator' => 'in', 'values' => [ 'رجالي' ] ],
        ],
        [ 'key' => 'usage', 'ask' => 'ما مناسبة الاستخدام؟', 'type' => 'single_select', 'options' => [ 'يومي', 'مناسبات' ] ],
    ],
    'stop_when' => [ 'gender', 'usage' ],
];

// 1. Explicit answer provenance
$turn1 = SA_QTM_Memory_Layer::merge_turn(
    [],
    [ 'gender' => 'رجالي', 'scent_notes' => 'عود' ],
    [],
    $type_def,
    'عطر رجالي عود',
    'inferred'
);
assert_p7( 'رجالي' === $turn1['known']['gender'], 'Multi-answer merges flat known cleanly' );
assert_p7( 'inferred' === $turn1['memory']['answers']['gender']['source'], 'Records inferred source metadata' );

// 2. Customer corrects parent answer ("لا، قصدي نسائي") -> overwrites gender AND clears conditional child scent_notes
$turn2 = SA_QTM_Memory_Layer::merge_turn(
    $turn1['known'],
    [ 'gender' => 'نسائي' ],
    $turn1['memory'],
    $type_def,
    'لا، قصدي نسائي',
    'explicit'
);
assert_p7( 'نسائي' === $turn2['known']['gender'], 'Correction overwrites previous value' );
assert_p7( 'corrected' === $turn2['memory']['answers']['gender']['source'], 'Marks answer source as corrected' );
assert_p7( ! isset( $turn2['known']['scent_notes'] ), 'Cascading cleanup invalidates conditional child scent_notes when parent changed' );

// 3. Decline handling ("مو مهم" for usage question)
$mem_after_ask = SA_QTM_Memory_Layer::record_asked_question( $turn2['memory'], 'usage', false );
$turn3 = SA_QTM_Memory_Layer::merge_turn(
    $turn2['known'],
    [],
    $mem_after_ask,
    $type_def,
    'مو مهم، الأفضل برأيك',
    'explicit'
);
assert_p7( in_array( 'usage', $turn3['memory']['declined_keys'], true ), 'Records declined question key' );
assert_p7( 'declined' === $turn3['memory']['answers']['usage']['source'], 'Marks declined source metadata' );
assert_p7( SA_QTM_Memory_Layer::is_answered_or_declined( 'usage', $turn3['known'], $turn3['memory'] ), 'Declined question recognized as handled so it will NEVER repeat' );

// Next required question must return null (all answered or declined, conditional child inactive)
$next = Service_Conversation_Analyzer::next_required_question_meta( $type_def, $turn3['known'], [], $turn3['memory'] );
assert_p7( null === $next, 'Does not repeat declined question and skips inactive conditional branch' );

// 4. Budget decline triggers popularity sort override
$budget_mem = SA_QTM_Memory_Layer::record_asked_question( [], 'budget', false );
$budget_decline = SA_QTM_Memory_Layer::merge_turn( [], [], $budget_mem, $type_def, 'بدون ميزانية محددة، اختار لي الأفضل', 'explicit' );
assert_p7( 'popularity' === $budget_decline['memory']['sort_override'], 'Declining budget switches sort_override to popularity' );

// 5. Sanitization bounds state safely across sessions
$sanitized = Service_Conversation_Analyzer::sanitize_conversation_state( [
    'qtm_memory' => $turn3['memory'],
] );
assert_p7( isset( $sanitized['qtm_memory']['answers']['gender'] ), 'sanitize_conversation_state preserves sanitized qtm_memory per session' );

echo "\nALL PHASE 7 TESTS PASSED.\n";
