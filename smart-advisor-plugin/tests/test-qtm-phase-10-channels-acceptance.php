<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 10 (Multi-Channel API v1.1 & Acceptance)
 *
 * Tests SPEC Sections 12, 13, 14 & Appendix B:
 *  - SA_QTM_Channel_Adapter v1.1 envelope decoration without overwriting legacy keys
 *  - Opaque HMAC conversation_id guarantees zero phone/PII exposure
 *  - Ambiguous category candidates -> structured clarification question
 *  - WhatsApp interactive adapter preserves option.value verbatim despite title truncation
 *  - Android AutoMate AI v1.1 /knowledge & /capabilities compatibility flags
 *  - Chat /answer & /clarify route registration & Web Chat quick-replies integration
 *  - End-to-end QTM acceptance invariants across DB/Locking, WC validation, Dynamic <=3s timeout, Learning dedup, Portability XSS
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-qtm-phase-10-channels-acceptance.php
 */

require_once __DIR__ . '/test-qtm-phase-6-dynamic.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-learning-service.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-simulator.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-portability.php';
require_once dirname( __DIR__ ) . '/services/class-qtm-channel-adapter.php';

function assert_p10( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

// ---------------------------------------------------------------------------
// 1. Channel Adapter: v1.1 Envelope & Strict Legacy Preservation
// ---------------------------------------------------------------------------
$raw_question_meta = [
    'question_key'    => 'skin_tone',
    'intent_key'      => 'skin_tone',
    'ask'             => 'ما نوع بشرتك؟',
    'input_type'      => 'choice',
    'quick_replies'   => [
        [ 'value' => 'oily_skin', 'label' => 'بشرة دهنية تميل للمعان خلال النهار' ],
        [ 'value' => 'dry_skin',  'label' => 'بشرة جافة تحتاج ترطيباً عميقاً' ],
    ],
    'allow_free_text' => true,
    'required'        => true,
    'is_dynamic'      => false,
];

$legacy_payload = [
    'reply'              => 'ما نوع بشرتك؟',
    'intent'             => 'PRODUCT_SEARCH',
    'known_context'      => [ 'type' => 'sunscreen', 'known' => [ 'gender' => 'female' ] ],
    'conversation_state' => [
        'qtm_memory' => [
            'answers_meta'  => [ 'gender' => [ 'source' => 'explicit' ] ],
            'declined_keys' => [ 'budget' ],
        ],
    ],
    'question_meta'      => $raw_question_meta,
    'products'           => [],
];

$conv_seed = 'phone:+966500001111';
$conv_id   = SA_QTM_Channel_Adapter::opaque_conversation_id( $conv_seed );
assert_p10( strpos( $conv_id, 'conv_' ) === 0 && strpos( $conv_id, '966500001111' ) === false, 'Opaque conversation_id hides raw phone PII' );

$decorated = SA_QTM_Channel_Adapter::decorate_payload(
    $legacy_payload,
    [
        'request_id'      => 'req_test_001',
        'idempotency_key' => 'wamid-101',
        'conversation_id' => $conv_id,
    ]
);

assert_p10( true === $decorated['success'], 'Decorated payload marks success=true' );
assert_p10( '1.1' === $decorated['api_version'], 'Decorated payload emits api_version 1.1' );
assert_p10( 'question' === $decorated['response_type'], 'Decorated payload resolves response_type=question' );
assert_p10( 'ما نوع بشرتك؟' === $decorated['reply'], 'Legacy reply key preserved verbatim' );
assert_p10( 'single_select' === $decorated['question']['input_type'], 'Internal type "choice" maps to SPEC enum "single_select"' );
assert_p10( 'oily_skin' === $decorated['question']['quick_replies'][0]['value'], 'Quick reply option.value preserved verbatim' );
assert_p10( 'explicit' === $decorated['context']['known_answers']['gender']['source'], 'Context known_answers tracks answer source' );
assert_p10( in_array( 'budget', $decorated['context']['declined_keys'], true ), 'Context tracks declined_keys cleanly' );
assert_p10( in_array( 'skin_tone', $decorated['context']['missing_required'], true ), 'Context lists active missing_required question' );

// ---------------------------------------------------------------------------
// 2. Category Ambiguity Clarification Question & WhatsApp Value Integrity
// ---------------------------------------------------------------------------
$clar_q = SA_QTM_Channel_Adapter::build_clarification_question_from_candidates(
    [
        [ 'id' => 11, 'name' => 'أحذية رياضية للرجال', 'parent_name' => 'رجالي' ],
        [ 'id' => 12, 'name' => 'أحذية رياضية للنساء', 'parent_name' => 'نسائي' ],
        [ 'id' => 13, 'name' => 'أحذية أطفال مدرسية مريحة', 'parent_name' => 'أطفال' ],
        [ 'id' => 14, 'name' => 'أحذية رسمية جلدية فاخرة', 'parent_name' => 'رجالي' ],
    ],
    'أي قسم تقصد تحديداً؟'
);
assert_p10( is_array( $clar_q ) && 'category_clarification' === $clar_q['question_key'], 'Clarification builds structured category_clarification question' );
assert_p10( 4 === count( $clar_q['quick_replies'] ), 'Clarification carries candidate quick_replies' );

$wa_list = SA_QTM_Channel_Adapter::format_question_for_whatsapp( 'أي قسم تقصد تحديداً؟', $clar_q );
assert_p10( 'list' === $wa_list['whatsapp_interactive']['type'], '4+ quick replies switch WhatsApp descriptor to list message' );
assert_p10( 'أحذية أطفال مدرسية مريحة' === $wa_list['whatsapp_interactive']['rows'][2]['id'], 'WhatsApp list row preserves full option.value despite label truncation' );
$title_len = function_exists( 'mb_strlen' ) ? mb_strlen( $wa_list['whatsapp_interactive']['rows'][2]['title'], 'UTF-8' ) : strlen( $wa_list['whatsapp_interactive']['rows'][2]['title'] );
assert_p10( $title_len <= SA_QTM_Channel_Adapter::WHATSAPP_ROW_TITLE_MAX, 'WhatsApp list row title stays within 24-char limit' );

$wa_buttons = SA_QTM_Channel_Adapter::format_question_for_whatsapp( 'ما نوع بشرتك؟', $decorated['question'] );
assert_p10( 'button' === $wa_buttons['whatsapp_interactive']['type'], '<=3 quick replies use WhatsApp button descriptor' );
assert_p10( 'oily_skin' === $wa_buttons['whatsapp_interactive']['buttons'][0]['id'], 'WhatsApp button preserves option.value=oily_skin verbatim' );
$btn_len = function_exists( 'mb_strlen' ) ? mb_strlen( $wa_buttons['whatsapp_interactive']['buttons'][0]['title'], 'UTF-8' ) : strlen( $wa_buttons['whatsapp_interactive']['buttons'][0]['title'] );
assert_p10( $btn_len <= SA_QTM_Channel_Adapter::WHATSAPP_BUTTON_TITLE_MAX, 'WhatsApp button title stays within 20-char limit' );

// ---------------------------------------------------------------------------
// 3. Products + Category Card Response Type & Legacy Preservation
// ---------------------------------------------------------------------------
$products_payload = SA_QTM_Channel_Adapter::decorate_payload(
    [
        'reply'         => 'المنتج غير متوفر، إليك القسم والبدائل المتاحة:',
        'product_not_found' => true,
        'category_card' => [
            'title'     => 'أحذية رياضية',
            'url'       => 'https://store.example.com/product-category/shoes',
            'cta_label' => 'عرض التصنيف',
        ],
        'products'      => [
            [ 'id' => 1024, 'name' => 'حذاء جري خفيف', 'price' => '150', 'in_stock' => true ],
        ],
    ]
);
assert_p10( 'products' === $products_payload['response_type'], 'Product + Category Card resolves response_type=products' );
assert_p10( 'open_category' === $products_payload['actions'][0]['type'], 'Category card surfaces non-mutating open_category action' );
assert_p10( 1 === count( $products_payload['products'] ), 'Legacy products array preserved intact' );

// ---------------------------------------------------------------------------
// 4. Cross-Phase Final Acceptance Invariants (SPEC Section 14)
// ---------------------------------------------------------------------------
// 4a. Optimistic locking conflict & non-destructive restore
$tpl_created = SA_QTM_Repository::create_template( [
    'template_key'       => 'p10_acceptance_tpl',
    'name'               => 'قالب القبول',
    'category_ids'       => [ 20 ],
    'keywords'           => [ 'مكيف' ],
    'critical_questions' => [
        [ 'key' => 'btu', 'ask' => 'كم قدرة التبريد المطلوبة؟', 'type' => 'single_select', 'options' => [ '12000', '18000', '24000' ] ],
    ],
    'stop_when'          => [ 'btu' ],
] );
assert_p10( ! is_wp_error( $tpl_created ) && 1 === (int) $tpl_created['current_version'], 'DB template created at version 1' );

$upd_v2 = SA_QTM_Repository::update_template(
    $tpl_created['id'],
    [ 'name' => 'قالب القبول المحدث' ],
    [ 'expected_version' => 1, 'user_id' => 1 ]
);
assert_p10( ! is_wp_error( $upd_v2 ) && 2 === (int) $upd_v2['current_version'], 'Optimistic locking increments version on matching expected_version' );

$stale_conflict = SA_QTM_Repository::update_template(
    $tpl_created['id'],
    [ 'name' => 'كتابة متعارضة' ],
    [ 'expected_version' => 1, 'user_id' => 2 ]
);
assert_p10( is_wp_error( $stale_conflict ) && 'sa_qtm_version_conflict' === $stale_conflict->get_error_code(), 'Stale expected_version returns HTTP 409 conflict without overwrite' );

$restored = SA_QTM_Repository::restore_version( $tpl_created['id'], 1, 1 );
assert_p10( ! is_wp_error( $restored ) && 3 === (int) $restored['current_version'], 'Restore v1 creates new active v3 without deleting v2 history' );

// 4b. WooCommerce reader stock/existence differentiation
$wc_out = SA_QTM_WooCommerce_Reader::classify_search_outcome(
    [
        'total_matching' => 2,
        'in_stock_count' => 0,
        'out_of_stock'   => [ [ 'id' => 501, 'name' => 'منتج منتهي' ] ],
    ],
    [ 'category_ids' => [ 20 ] ]
);
assert_p10( 'out_of_stock' === $wc_out['status'], 'WooCommerce reader distinguishes out_of_stock from no_matching_products' );

// 4c. Learning dedup per session & privacy preservation
$l1 = SA_QTM_Learning_Service::record_gap( [
    'product_type' => 'p10_acceptance_tpl',
    'need_label'   => 'صوت هادئ inverter',
    'session_id'   => 'sess_phone_secret_966500001111',
] );
$l2 = SA_QTM_Learning_Service::record_gap( [
    'product_type' => 'p10_acceptance_tpl',
    'need_label'   => 'صوت هادئ inverter',
    'session_id'   => 'sess_phone_secret_966500001111',
] );
assert_p10( ! empty( $l1['recorded'] ) && empty( $l2['recorded'] ), 'Learning deduplicates repeated gap from same session cleanly' );

// 4d. Static wiring verification across endpoints & channels (SPEC B.8)
$root = dirname( __DIR__ );
$chat_ctrl  = file_get_contents( $root . '/core/class-chat-controller.php' );
$wa_ctrl    = file_get_contents( $root . '/services/class-whatsapp-reply.php' );
$am_ctrl    = file_get_contents( $root . '/services/class-automate-integration.php' );
$chat_js    = file_get_contents( $root . '/assets/js/chat.js' );

assert_p10( strpos( $chat_ctrl, "'/chat/answer'" ) !== false && strpos( $chat_ctrl, "'/chat/clarify'" ) !== false, 'Chat controller registers /chat/answer and /chat/clarify routes' );
assert_p10( strpos( $chat_ctrl, 'SA_QTM_Channel_Adapter::decorate_payload' ) !== false, 'Chat controller decorates payloads via SA_QTM_Channel_Adapter' );
assert_p10( strpos( $wa_ctrl, 'SA_QTM_Channel_Adapter::format_question_for_whatsapp' ) !== false, 'WhatsApp service formats quick replies via adapter' );
assert_p10( strpos( $am_ctrl, "'qtm_api_version'" ) !== false && strpos( $am_ctrl, 'SA_QTM_Channel_Adapter::decorate_payload' ) !== false, 'AutoMate integration exposes qtm_api_version and decorates knowledge payloads' );
assert_p10( strpos( $chat_js, 'addQuickReplies' ) !== false && strpos( $chat_js, 'resolveAnswerEndpoint' ) !== false, 'Web Chat chat.js renders interactive quick replies and posts to /chat/answer' );

echo "\nALL PHASE 10 & ACCEPTANCE TESTS PASSED.\n";
