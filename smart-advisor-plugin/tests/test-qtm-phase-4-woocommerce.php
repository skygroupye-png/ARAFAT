<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 4 (WooCommerce Reader & Availability Verification)
 *
 * Tests:
 *  - Dynamic reading of product_cat hierarchy (level, path, is_leaf) & pa_* attributes
 *  - Transient cache usage and reset on catalog changes
 *  - Leaf-over-parent preference when both parent and descendant categories are present
 *  - Non-destructive binding sync (marks missing/changed without deleting admin questions)
 *  - Availability pre-check distinguishing available / out_of_stock_only / no_matching_products / medical_blocked
 *
 * Run on PHP 7.4+:
 *   php tests/test-qtm-phase-4-woocommerce.php
 */

require_once __DIR__ . '/test-qtm-phase-2-database.php';

$qtm_wc_terms = [
    'product_cat' => [
        (object) [ 'term_id' => 10, 'name' => 'العناية بالبشرة', 'slug' => 'skincare', 'parent' => 0, 'count' => 25, 'description' => '' ],
        (object) [ 'term_id' => 11, 'name' => 'واقيات الشمس', 'slug' => 'sunscreen', 'parent' => 10, 'count' => 8, 'description' => '' ],
        (object) [ 'term_id' => 12, 'name' => 'الإلكترونيات', 'slug' => 'electronics', 'parent' => 0, 'count' => 15, 'description' => '' ],
    ],
    'pa_skin_type' => [
        (object) [ 'term_id' => 101, 'name' => 'دهنية', 'slug' => 'oily', 'count' => 5 ],
        (object) [ 'term_id' => 102, 'name' => 'حساسة', 'slug' => 'sensitive', 'count' => 3 ],
    ],
];

function get_terms( $args ) {
    global $qtm_wc_terms;
    $tax = $args['taxonomy'] ?? '';
    return $qtm_wc_terms[ $tax ] ?? [];
}
function wc_get_attribute_taxonomies() {
    return [
        (object) [ 'attribute_name' => 'skin_type', 'attribute_label' => 'نوع البشرة' ],
    ];
}
function add_action( $hook, $cb, $prio = 10 ) {}

require_once dirname( __DIR__ ) . '/services/class-qtm-woocommerce-reader.php';

function assert_p4( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "[FAIL] $msg\n" );
        exit( 1 );
    }
    echo "[PASS] $msg\n";
}

// 1. Category hierarchy & leaf detection
$cats = SA_QTM_WooCommerce_Reader::get_categories( true );
assert_p4( 3 === count( $cats ), 'Reads all 3 WC categories' );
$sun = null;
foreach ( $cats as $c ) {
    if ( 11 === $c['id'] ) $sun = $c;
}
assert_p4( $sun && true === $sun['is_leaf'] && 1 === $sun['level'] && false !== strpos( $sun['path'], '>' ), 'Builds hierarchy level, path, and is_leaf flag' );

// 2. Leaf-over-parent preference
$preferred = SA_QTM_WooCommerce_Reader::prefer_leaf_categories( [ 10, 11 ] );
assert_p4( [ 11 ] === $preferred, 'Prefers leaf category (11) over broad parent (10)' );

// 3. Attributes read
$attrs = SA_QTM_WooCommerce_Reader::get_attributes_with_values( true );
assert_p4( 1 === count( $attrs ) && 'pa_skin_type' === $attrs[0]['taxonomy'] && 2 === count( $attrs[0]['values'] ), 'Reads pa_skin_type taxonomy and values' );

// 4. Non-destructive binding sync when category deleted or renamed
$tpl = SA_QTM_Repository::create_template( [
    'template_key'       => 'sunscreen_sync',
    'name'               => 'واقيات الشمس',
    'category_ids'       => [ 11, 999 ], // 999 missing!
    'keywords'           => [ 'واقي شمس' ],
    'critical_questions' => [
        [ 'key' => 'skin_type', 'ask' => 'ما نوع بشرتك؟', 'type' => 'single_select', 'filter_by' => 'pa_skin_type', 'options' => [ 'دهنية', 'جافة' ] ],
        [ 'key' => 'spf', 'ask' => 'ما عامل الحماية؟', 'type' => 'single_select', 'filter_by' => 'pa_missing_attr', 'options' => [ 'SPF50' ] ],
    ],
] );
$sync = SA_QTM_WooCommerce_Reader::sync_template_bindings( $tpl['id'] );
assert_p4( 2 === $sync['summary']['valid'] && 2 === $sync['summary']['missing'], 'Sync detects valid (cat 11 + pa_skin_type) and missing (cat 999 + pa_missing_attr)' );

$after = SA_QTM_Repository::get_template( $tpl['id'] );
assert_p4( 2 === count( $after['decoded_data']['critical_questions'] ), 'Sync NEVER deletes admin questions even when bindings are missing' );

// Rename category 11 -> detects 'changed' on subsequent sync
$qtm_wc_terms['product_cat'][1]->name = 'كريمات الوقاية من الشمس';
SA_QTM_WooCommerce_Reader::reset_cache();
$sync2 = SA_QTM_WooCommerce_Reader::sync_template_bindings( $tpl['id'] );
assert_p4( 1 === $sync2['summary']['changed'], 'Sync detects renamed category as changed without breaking questions' );

// 5. Availability pre-check (available vs out_of_stock_only vs no_matching_products vs medical_blocked)
$sample_products = [
    [ 'id' => 1, 'name' => 'واقي شمس للبشرة الدهنية SPF 50', 'description' => 'مناسب للبشرة الدهنية وخفيف الوزن', 'is_in_stock' => true, 'price_numeric' => 95, 'attributes_flat' => [ 'دهنية' ] ],
    [ 'id' => 2, 'name' => 'واقي شمس للبشرة الحساسة', 'description' => 'لطيف على البشرة الحساسة', 'is_in_stock' => false, 'price_numeric' => 110, 'attributes_flat' => [ 'حساسة' ] ],
];

$avail = SA_QTM_WooCommerce_Reader::verify_requirement_availability(
    [ 'ask' => 'هل تفضلين تركيبة مناسبة للبشرة الدهنية؟', 'options' => [ 'دهنية' ], 'category_ids' => [ 11 ] ],
    [ 'products' => $sample_products ]
);
assert_p4( 'available' === $avail['status'] && true === $avail['can_ask'], 'Availability returns available for in-stock matching attribute' );

$oos = SA_QTM_WooCommerce_Reader::verify_requirement_availability(
    [ 'ask' => 'هل بشرتك حساسة؟', 'options' => [ 'حساسة' ], 'category_ids' => [ 11 ] ],
    [ 'products' => $sample_products ]
);
assert_p4( 'out_of_stock_only' === $oos['status'] && false === $oos['can_ask'], 'Availability blocks question when matching products are out of stock only' );

$missing_spec = SA_QTM_WooCommerce_Reader::verify_requirement_availability(
    [ 'ask' => 'هل تحتاج معدل تحديث 120Hz؟', 'options' => [ '120Hz' ], 'category_ids' => [ 11 ] ],
    [ 'products' => $sample_products ]
);
assert_p4( 'no_matching_products' === $missing_spec['status'] && false === $missing_spec['can_ask'], 'Availability blocks asking about attributes absent from store' );

$med = SA_QTM_WooCommerce_Reader::verify_requirement_availability(
    [ 'ask' => 'هل تبحث عن منتج يعالج حب الشباب نهائياً؟', 'options' => [ 'نعم' ], 'category_ids' => [ 11 ] ],
    [ 'products' => $sample_products ]
);
assert_p4( 'medical_blocked' === $med['status'] && false === $med['can_ask'], 'Blocks unverified medical/therapeutic claims' );

echo "\nALL PHASE 4 TESTS PASSED.\n";
