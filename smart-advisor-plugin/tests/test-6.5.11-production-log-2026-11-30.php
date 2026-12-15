<?php
/**
 * Verification Suite for Smart Advisor 6.5.11:
 * Regression tests for 2026-11-30 production WhatsApp & Facebook Business Suite logs:
 *  1. KuraimiIMB ATM/IVR menus ("حسابي عبر الصراف الآلي") must NOT trigger SA_WhatsApp_Magic_Link.
 *  2. Bank IVR errors, WhatsApp deletion/progress, Meta ad privacy banners, and punctuation-only
 *     strings ("....؟؟", "...", ".") are treated as non-replyable system noise.
 *  3. Meta Click-to-WhatsApp Arabic boilerplate ("مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟")
 *     is stripped cleanly without leaking "حصول" or product searches.
 *  4. Return policy + price question ("كم السعر\nوهل لو الطلب ما ناسب ممكن يرجع لكم") routes to
 *     SA_Customer_Service_Composer rather than missing-product echo.
 *  5. Currency question ("السعر عملة جديد ولا قديم") NEVER sets recency='newest' ("الأحدث"),
 *     defers from category search, and is handled by SA_Customer_Service_Composer.
 *  6. Generic browse ("اعرض المنتجات", "معكم منتجات مقاربة") NEVER matches promotional WooCommerce
 *     categories ("منتجات جديدة", "منتجات الشتاء").
 *  7. Deictic photo placeholder ("📷 هل يوجد عندكم نفس هذه") never triggers "لم نعثر على «هل يوجد عندكم نفس هذه»".
 *
 * Run on PHP 7.4+:
 *   php tests/test-6.5.11-production-log-2026-11-30.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-6.5.11' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

$sa_6511_terms = [
    10 => (object) [ 'term_id' => 10, 'name' => 'منتجات جديدة',   'slug' => 'new-arrivals',   'parent' => 0, 'count' => 12 ],
    11 => (object) [ 'term_id' => 11, 'name' => 'منتجات الشتاء',  'slug' => 'winter-items',   'parent' => 0, 'count' => 8 ],
    20 => (object) [ 'term_id' => 20, 'name' => 'أحذية رياضية',    'slug' => 'sports-shoes',   'parent' => 0, 'count' => 6 ],
];

if ( ! function_exists( 'get_terms' ) ) {
    function get_terms( $args = [] ) {
        global $sa_6511_terms;
        if ( isset( $args['parent'] ) ) {
            return array_values( array_filter( $sa_6511_terms, function( $t ) use ( $args ) {
                return (int) $t->parent === (int) $args['parent'];
            } ) );
        }
        return array_values( $sa_6511_terms );
    }
}
if ( ! function_exists( 'get_term' ) ) {
    function get_term( $id ) {
        global $sa_6511_terms;
        return $sa_6511_terms[ (int) $id ] ?? null;
    }
}
if ( ! function_exists( 'get_term_link' ) ) {
    function get_term_link( $term ) {
        $slug = is_object( $term ) ? $term->slug : 'cat';
        return 'https://example.com/product-category/' . $slug . '/';
    }
}
if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $id ) { return 'https://example.com/product/' . (int) $id . '/'; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $url ) { return (string) $url; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $s ) { return trim( (string) $s ); }
}
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $k, $default = false ) { return $default; }
}
if ( ! function_exists( 'get_pages' ) ) {
    function get_pages( $args = [] ) { return []; }
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
    function get_woocommerce_currency() { return 'YER'; }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $k ) { return false; }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $k, $v, $ttl = 0 ) { return true; }
}
if ( ! function_exists( 'wc_get_products' ) ) {
    function wc_get_products( $args = [] ) { return []; }
}
if ( ! function_exists( 'wc_get_product' ) ) {
    function wc_get_product( $id ) { return null; }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $n ) { return abs( (int) $n ); }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) { return false; }
}

require_once ABSPATH . 'services/class-whatsapp-magic-link.php';
require_once ABSPATH . 'services/class-customer-service-composer.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-conversation-analyzer.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-category-intent-service.php';

$failures = 0;
function assert_6511( $cond, $msg ) {
    global $failures;
    if ( $cond ) {
        echo "PASS  {$msg}\n";
    } else {
        $failures++;
        echo "FAIL  {$msg}\n";
    }
}

// 1. KuraimiIMB automated ATM/IVR menu must NOT trigger magic link flow
$bank_ivr = "الرجاء إدخال رقم السؤال من الخيارات أدناه:\n1. كيفية تفعيل حسابي عبر الصراف الآلي\n2. كيفية التسجيل عبر الإنترنت باستخدام بطاقة الصراف الآلي\n3. الحصول على مفتاح الخدمة من التطبيق الخاص بي\n4. إرسال رسالة نصية لخدمة العملاء لتنشيط حسابي";
assert_6511( false === SA_WhatsApp_Magic_Link::is_link_request( $bank_ivr ), 'Bank ATM IVR menu with حسابي does not trigger magic link' );
assert_6511( true === SA_WhatsApp_Magic_Link::is_link_request( 'اربط حسابي' ), 'Explicit user command "اربط حسابي" still triggers magic link' );

// 2. Non-replyable system noise & punctuation checks
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( '....؟؟' ), 'Punctuation-only "....؟؟" marked non-shopping' );
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( 'بدأت هذه الدردشة من إعلان على Meta. تم تشغيل مشاركة البيانات للأنشطة المتعلقة بالعملاء. <b>إدارة</b>' ), 'Meta privacy banner marked non-shopping' );
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( 'جارٍ حذف الدردشة المحددة...' ), 'WhatsApp delete progress marked non-shopping' );
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( 'عزيزي العميل الإدخال غير صالح. يرجى المحاولة مرة أخرى.' ), 'Bank IVR invalid-input loop marked non-shopping' );
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( 'مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟' ), 'Arabic Meta ad greeting alone marked non-shopping' );
assert_6511( true === SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( '📷 هل يوجد عندكم نفس هذه' ), 'Deictic photo placeholder marked non-shopping' );

// 3. Currency question ("السعر عملة جديد ولا قديم") must NOT set recency=newest
$analyzer_filters = new ReflectionMethod( 'Service_Conversation_Analyzer', 'extract_search_filters' );
$analyzer_filters->setAccessible( true );
$curr_filters_analyzer = $analyzer_filters->invoke( null, 'السعر عملة جديد ولا قديم' );
assert_6511( empty( $curr_filters_analyzer['recency'] ), 'Service_Conversation_Analyzer does not set recency=newest for currency question' );

$cat_signals = SA_Category_Intent_Service::extract_signals( 'السعر عملة جديد ولا قديم' );
assert_6511( empty( $cat_signals['filters']['recency'] ), 'SA_Category_Intent_Service does not set recency=newest for currency question' );
assert_6511( null === SA_Category_Intent_Service::process_turn( 'السعر عملة جديد ولا قديم' ), 'Currency question defers out of SA_Category_Intent_Service' );

// 4. CS Composer handles colloquial return policy and currency deterministically
assert_6511( true === SA_Customer_Service_Composer::is_service_turn( "كم السعر\nوهل لو الطلب ما ناسب ممكن يرجع لكم" ), 'Return-policy multi-line question detected by SA_Customer_Service_Composer' );
$ret_reply = SA_Customer_Service_Composer::compose( "كم السعر\nوهل لو الطلب ما ناسب ممكن يرجع لكم" );
assert_6511( false === strpos( $ret_reply['reply'], 'لم نعثر على' ), 'Return-policy reply never echoes لم نعثر على' );
assert_6511( false !== strpos( $ret_reply['reply'], 'الاسترجاع' ), 'Return-policy reply explains returns' );

assert_6511( true === SA_Customer_Service_Composer::is_service_turn( 'السعر عملة جديد ولا قديم' ), 'Currency question detected by SA_Customer_Service_Composer' );
$curr_reply = SA_Customer_Service_Composer::compose( 'السعر عملة جديد ولا قديم' );
assert_6511( false !== strpos( $curr_reply['reply'], 'YER' ), 'Currency reply uses store WooCommerce currency cleanly' );
assert_6511( false === strpos( $curr_reply['reply'], 'الأحدث' ), 'Currency reply never mentions الأحدث' );

// 5. Generic browse phrases never resolve to "منتجات جديدة" or "منتجات الشتاء"
$r_browse1 = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( 'اعرض المنتجات' );
assert_6511( null === ( $r_browse1['term'] ?? null ), '"اعرض المنتجات" does not match promotional categories' );
$r_browse2 = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( 'معكم منتجات مقاربة' );
assert_6511( null === ( $r_browse2['term'] ?? null ), '"معكم منتجات مقاربة" does not match promotional categories' );

$turn_browse = SA_Category_Intent_Service::process_turn( 'معكم منتجات مقاربة' );
assert_6511( is_array( $turn_browse ) && ! empty( $turn_browse['clarification_needed'] ), '"معكم منتجات مقاربة" returns clarifying question without bogus categories' );

// 6. Deictic photo & Meta + location do NOT leak missing product fallbacks
assert_6511( null === SA_Category_Intent_Service::process_turn( '📷 هل يوجد عندكم نفس هذه' ), 'Deictic photo returns null from category intent' );
assert_6511( null === SA_Category_Intent_Service::process_turn( "مرحبًا! هل يمكنني الحصول على مزيد من المعلومات حول هذا؟\nموقعكم فين" ), 'Meta boilerplate + location defers cleanly' );

if ( $failures > 0 ) {
    echo "\n{$failures} failing assertion(s)\n";
    exit( 1 );
}
echo "\nAll 6.5.11 checks passed\n";
exit( 0 );
