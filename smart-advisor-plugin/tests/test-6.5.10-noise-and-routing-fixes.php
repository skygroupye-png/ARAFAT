<?php
/**
 * Verification Suite for Smart Advisor 6.5.10:
 * Regression tests for production WhatsApp log fixes:
 * - "مشدات للنساء" must NOT fuzzy-route to "مخدات" / "مخدات طبية"
 * - "شارع خولان جوار جسر العمري" must NOT fuzzy-route to "جوالات"
 * - "شملان حارة السلام" must NOT partial-route to "أدوات السلامة"
 * - "انتبة تغير رئيك" must NOT fuzzy-route to "حقائب صغيرة"
 * - "يعني هذا صغير" must NOT route to "بناتي صغار"
 * - "عرفات مساء الخير" must NOT substring-match "مساج" in Service_Conversation_Analyzer
 * - "بكم العرض" defers cleanly to offers handler
 * - Non-shopping chatter & Meta greeting never leak unrelated catalog fallback ("محول طاقة")
 *
 * Run on PHP 7.4+:
 *   php tests/test-6.5.10-noise-and-routing-fixes.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-6.5.10' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_Test_Product_6510 {
    private $d;
    public function __construct( array $d ) { $this->d = $d; }
    public function get_id() { return (int) $this->d['id']; }
    public function get_name() { return (string) $this->d['name']; }
    public function get_slug() { return (string) ( $this->d['slug'] ?? 'item-' . $this->d['id'] ); }
    public function get_price() { return (string) ( $this->d['price'] ?? '5000' ); }
    public function get_regular_price() { return $this->get_price(); }
    public function get_price_html() { return $this->get_price() . ' ر.ي'; }
    public function get_short_description() { return (string) ( $this->d['short_description'] ?? '' ); }
    public function get_image_id() { return 0; }
    public function get_sku() { return 'SKU-' . $this->d['id']; }
    public function is_visible() { return true; }
    public function is_purchasable() { return true; }
    public function is_in_stock() { return true; }
    public function is_on_sale() { return ! empty( $this->d['on_sale'] ); }
    public function get_category_ids() { return (array) ( $this->d['category_ids'] ?? [] ); }
}

$sa_6510_terms = [
    10 => (object) [ 'term_id' => 10, 'name' => 'المفروشات',        'slug' => 'bedding',         'parent' => 0,  'count' => 10 ],
    11 => (object) [ 'term_id' => 11, 'name' => 'مخدات طبية',       'slug' => 'medical-pillows', 'parent' => 10, 'count' => 4 ],
    20 => (object) [ 'term_id' => 20, 'name' => 'جوالات',           'slug' => 'phones',          'parent' => 0,  'count' => 5 ],
    30 => (object) [ 'term_id' => 30, 'name' => 'حقائب صغيرة',      'slug' => 'small-bags',      'parent' => 0,  'count' => 5 ],
    40 => (object) [ 'term_id' => 40, 'name' => 'ملابس أطفال',      'slug' => 'kids',            'parent' => 0,  'count' => 6 ],
    41 => (object) [ 'term_id' => 41, 'name' => 'بناتي صغار',       'slug' => 'young-girls',     'parent' => 40, 'count' => 3 ],
    50 => (object) [ 'term_id' => 50, 'name' => 'أدوات السلامة',     'slug' => 'safety-tools',    'parent' => 0,  'count' => 3 ],
    60 => (object) [ 'term_id' => 60, 'name' => 'أزياء نسائية',     'slug' => 'women-fashion',   'parent' => 0,  'count' => 8 ],
    61 => (object) [ 'term_id' => 61, 'name' => 'مشدات نسائية',     'slug' => 'shapewear-women', 'parent' => 60, 'count' => 4 ],
];

$sa_6510_products = [
    new SA_Test_Product_6510( [ 'id' => 101, 'name' => 'محول طاقة AC/DC 220V', 'short_description' => 'محول كهربائي متعدد الاستخدام على تيار مباشر', 'price' => '3500', 'category_ids' => [ 50 ], 'on_sale' => true ] ),
    new SA_Test_Product_6510( [ 'id' => 102, 'name' => 'مشد كورسيه نسائي لنحت الخصر', 'short_description' => 'مشد مريح للنساء', 'price' => '7500', 'category_ids' => [ 61 ], 'on_sale' => true ] ),
    new SA_Test_Product_6510( [ 'id' => 103, 'name' => 'مخدة طبية فوم', 'short_description' => 'وسادة طبية مريحة', 'price' => '6000', 'category_ids' => [ 11 ] ] ),
];

if ( ! function_exists( 'get_terms' ) ) {
    function get_terms( $args = [] ) {
        global $sa_6510_terms;
        if ( isset( $args['parent'] ) ) {
            return array_values( array_filter( $sa_6510_terms, function( $t ) use ( $args ) {
                return (int) $t->parent === (int) $args['parent'];
            } ) );
        }
        return array_values( $sa_6510_terms );
    }
}
if ( ! function_exists( 'get_term' ) ) {
    function get_term( $id ) {
        global $sa_6510_terms;
        return $sa_6510_terms[ (int) $id ] ?? null;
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
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $k, $default = false ) { return $default; }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $k ) { return false; }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $k, $v, $ttl = 0 ) { return true; }
}
if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $k ) { return true; }
}
if ( ! function_exists( 'wc_get_products' ) ) {
    function wc_get_products( $args = [] ) {
        global $sa_6510_products, $sa_6510_terms;
        $cats = (array) ( $args['category'] ?? [] );
        $out = [];
        foreach ( $sa_6510_products as $p ) {
            if ( ! empty( $cats ) ) {
                $ok = false;
                foreach ( $p->get_category_ids() as $cid ) {
                    $slug = $sa_6510_terms[ $cid ]->slug ?? '';
                    if ( in_array( $slug, $cats, true ) ) {
                        $ok = true;
                        break;
                    }
                }
                if ( ! $ok ) continue;
            }
            $out[] = ( ( $args['return'] ?? 'objects' ) === 'ids' ) ? $p->get_id() : $p;
        }
        return $out;
    }
}
if ( ! function_exists( 'wc_get_product' ) ) {
    function wc_get_product( $id ) {
        global $sa_6510_products;
        foreach ( $sa_6510_products as $p ) {
            if ( $p->get_id() === (int) $id ) return $p;
        }
        return null;
    }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $n ) { return abs( (int) $n ); }
}

require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-conversation-analyzer.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-category-intent-service.php';

$failures = 0;
function assert_6510( $cond, $msg ) {
    global $failures;
    if ( $cond ) {
        echo "PASS  {$msg}\n";
    } else {
        $failures++;
        echo "FAIL  {$msg}\n";
    }
}

// 1. "مشدات للنساء" resolves to shapewear (61), NEVER مخدات طبية (11)
$r_shapewear = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( 'مشدات للنساء' );
assert_6510(
    ( $r_shapewear['term']['term_id'] ?? 0 ) === 61,
    'مشدات للنساء resolves to مشدات نسائية (61) instead of مخدات'
);

// 2. Delivery addresses must NOT trigger جوالات or أدوات السلامة or catalog fallback
$r_addr1 = SA_Category_Intent_Service::process_turn( 'شارع خولان جوار جسر العمري' );
assert_6510( null === $r_addr1, 'Address "شارع خولان جوار جسر العمري" returns null instead of جوالات or random product' );

$r_addr2 = SA_Category_Intent_Service::process_turn( 'شملان حارة السلام' );
assert_6510( null === $r_addr2, 'Address "شملان حارة السلام" returns null instead of أدوات السلامة' );

// 3. Chatter / complaints must NOT match "حقائب صغيرة" or "بناتي صغار" or "محول طاقة"
$r_chat1 = SA_Category_Intent_Service::process_turn( 'انتبة تغير رئيك' );
assert_6510( null === $r_chat1, 'Chatter "انتبة تغير رئيك" returns null instead of حقائب صغيرة' );

$r_chat2 = SA_Category_Intent_Service::process_turn( 'يعني هذا صغير' );
assert_6510( null === $r_chat2, 'Chatter "يعني هذا صغير" returns null instead of بناتي صغار' );

$r_chat3 = SA_Category_Intent_Service::process_turn( 'معرفتك كبيره راح تلقى' );
assert_6510( null === $r_chat3, 'Chatter "معرفتك كبيره راح تلقى" returns null instead of random catalog fallback' );

$r_chat4 = SA_Category_Intent_Service::process_turn( 'اسيت' );
assert_6510( null === $r_chat4, 'Fragment "اسيت" returns null' );

$r_chat5 = SA_Category_Intent_Service::process_turn( "¡Hola! Quiero más información\nممكن صوره على الطبيعه" );
assert_6510( null === $r_chat5, 'Meta greeting + generic photo request without product name does not return محول طاقة' );

// 4. "بكم العرض" defers cleanly to offers flow (returns null from category intent)
$r_offer = SA_Category_Intent_Service::process_turn( 'بكم العرض' );
assert_6510( null === $r_offer, '"بكم العرض" defers to legacy offers handler' );

// 5. "عرفات مساء الخير" must NOT substring-match "مساج" in Service_Conversation_Analyzer
$ref = new ReflectionMethod( 'Service_Conversation_Analyzer', 'match_type_in_text' );
$ref->setAccessible( true );
$templates = json_decode( file_get_contents( ABSPATH . 'config/question-templates.json' ), true );
$matched_type = $ref->invoke( null, 'عرفات مساء الخير', $templates['types'] ?? [] );
assert_6510( null === $matched_type, '"عرفات مساء الخير" does not falsely match massage or any product type via substring' );

if ( $failures > 0 ) {
    echo "\n{$failures} failing assertion(s)\n";
    exit( 1 );
}
echo "\nAll 6.5.10 checks passed\n";
exit( 0 );
