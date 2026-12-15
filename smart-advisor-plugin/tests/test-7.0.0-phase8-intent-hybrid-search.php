<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 8:
 * Intent-First Hybrid Search (Stages A -> B -> C),
 * Yemeni/Gulf Dialect NLU, Strict Budget & Suitability Guardrails,
 * Skincare Medical-Safety Blocking (e.g. زيت السعد),
 * Closest Specific Subcategory Card, Zero-Repeat Pagination,
 * and Cross-Channel Parity (Web Chat, WhatsApp Cloud/Manual, AutoMate AI).
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase8-intent-hybrid-search.php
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
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

$sa_p8_options    = [];
$sa_p8_transients = [];
$sa_p8_terms      = [];
$sa_p8_term_meta  = [];
$sa_p8_images     = [];
$sa_p8_products   = [];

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

if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {
        private $headers = [];
        private $params  = [];
        private $body    = '';
        public function set_header( $k, $v ) { $this->headers[ strtolower( $k ) ] = $v; }
        public function get_header( $k ) { return $this->headers[ strtolower( $k ) ] ?? null; }
        public function set_param( $k, $v ) { $this->params[ $k ] = $v; }
        public function get_param( $k ) { return $this->params[ $k ] ?? null; }
        public function set_body( $b ) { $this->body = (string) $b; }
        public function get_body() { return $this->body; }
    }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        private $status;
        private $headers;
        public function __construct( $data = null, $status = 200, $headers = [] ) {
            $this->data    = $data;
            $this->status  = (int) $status;
            $this->headers = (array) $headers;
        }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
        public function get_headers() { return $this->headers; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $v ) { return $v instanceof WP_Error; }
    function is_admin() { return false; }
    function is_user_logged_in() { return false; }
    function current_user_can( $cap ) { return 'manage_options' === $cap; }
    function wp_verify_nonce( $nonce, $action ) { return true; }
    function wp_create_nonce( $action ) { return 'mock_nonce'; }
    function add_action( $tag, $cb, $p = 10, $args = 1 ) {}
    function add_filter( $tag, $cb, $p = 10, $args = 1 ) {}
    function register_rest_route( $ns, $route, $args ) {}
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( $ts, $rec, $hook ) { return true; }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function rest_sanitize_boolean( $b ) { return filter_var( $b, FILTER_VALIDATE_BOOLEAN ); }
    function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
    function esc_url_raw( $u ) { return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: ''; }
    function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
    function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_timezone() { return new DateTimeZone( 'Asia/Riyadh' ); }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function home_url( $path = '' ) { return 'https://shop.example.com' . $path; }
    function rest_url( $path = '' ) { return 'https://shop.example.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://shop.example.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = 'name' ) { return 'متجر التميز'; }
    function get_woocommerce_currency() { return 'SAR'; }
    function wp_parse_args( $args, $defaults ) { return array_merge( (array) $defaults, (array) $args ); }
    function apply_filters( $tag, $value ) { return $value; }
    function do_action( $tag, ...$args ) {}
    function get_current_user_id() { return 0; }
    function wc_placeholder_img_src( $size = 'woocommerce_thumbnail' ) { return 'https://shop.example.com/wp-content/uploads/woocommerce-placeholder.png'; }
    function wc_attribute_label( $name ) { return (string) $name; }
    function get_option( $k, $default = false ) {
        global $sa_p8_options;
        return array_key_exists( $k, $sa_p8_options ) ? $sa_p8_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_p8_options;
        $sa_p8_options[ $k ] = $v;
        return true;
    }
    function delete_option( $k ) {
        global $sa_p8_options;
        unset( $sa_p8_options[ $k ] );
        return true;
    }
    function set_transient( $k, $v, $exp = 0 ) {
        global $sa_p8_transients;
        $sa_p8_transients[ $k ] = $v;
        return true;
    }
    function get_transient( $k ) {
        global $sa_p8_transients;
        return $sa_p8_transients[ $k ] ?? false;
    }
    function delete_transient( $k ) {
        global $sa_p8_transients;
        unset( $sa_p8_transients[ $k ] );
        return true;
    }
    function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
        global $sa_p8_images;
        return $sa_p8_images[ (int) $id ] ?? '';
    }
    function get_term_meta( $term_id, $key = '', $single = false ) {
        global $sa_p8_term_meta;
        if ( '' === $key ) {
            return $sa_p8_term_meta[ (int) $term_id ] ?? [];
        }
        return $sa_p8_term_meta[ (int) $term_id ][ $key ] ?? ( $single ? '' : [] );
    }
    function get_terms( $args = [] ) {
        global $sa_p8_terms;
        return array_values( $sa_p8_terms );
    }
    function get_term( $term_id, $taxonomy = '' ) {
        global $sa_p8_terms;
        return $sa_p8_terms[ (int) $term_id ] ?? null;
    }
    function get_term_link( $term, $taxonomy = 'product_cat' ) {
        global $sa_p8_terms;
        $obj = is_object( $term ) ? $term : ( $sa_p8_terms[ (int) $term ] ?? null );
        if ( ! $obj || empty( $obj->slug ) ) {
            return new WP_Error( 'invalid_term', 'Invalid term' );
        }
        return 'https://shop.example.com/product-category/' . $obj->slug . '/';
    }
    function get_the_terms( $post_id, $taxonomy ) {
        global $sa_p8_products, $sa_p8_terms;
        $p = $sa_p8_products[ (int) $post_id ] ?? null;
        if ( ! $p ) return [];
        if ( 'product_cat' === $taxonomy ) {
            $out = [];
            foreach ( $p->get_category_ids() as $cid ) {
                if ( isset( $sa_p8_terms[ $cid ] ) ) {
                    $out[] = $sa_p8_terms[ $cid ];
                }
            }
            return $out;
        }
        return [];
    }
    function wp_get_post_terms( $post_id, $taxonomy = 'post_tag', $args = [] ) {
        global $sa_p8_products;
        $p = $sa_p8_products[ (int) $post_id ] ?? null;
        if ( ! $p ) return [];
        $tags = method_exists( $p, 'get_mock_tags' ) ? $p->get_mock_tags() : [];
        if ( isset( $args['fields'] ) && 'names' === $args['fields'] ) {
            return $tags;
        }
        return array_map( function( $t ) {
            return (object) [ 'name' => $t ];
        }, $tags );
    }
    function get_post_meta( $post_id, $key = '', $single = false ) { return $single ? '' : []; }
    function get_permalink( $id ) {
        global $sa_p8_products;
        $p = $sa_p8_products[ (int) $id ] ?? null;
        if ( $p && method_exists( $p, 'get_slug' ) ) {
            return 'https://shop.example.com/product/' . $p->get_slug() . '/';
        }
        return 'https://shop.example.com/product/p-' . absint( $id ) . '/';
    }
    function get_posts( $args = [] ) {
        global $sa_p8_products, $sa_p8_terms;
        $exclude = array_map( 'intval', (array) ( $args['post__not_in'] ?? [] ) );
        $s       = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $limit   = (int) ( $args['posts_per_page'] ?? 50 );
        $tax_ids = [];

        if ( ! empty( $args['tax_query'] ) && is_array( $args['tax_query'] ) ) {
            foreach ( $args['tax_query'] as $tq ) {
                if ( is_array( $tq ) && ! empty( $tq['terms'] ) ) {
                    $roots = array_map( 'intval', (array) $tq['terms'] );
                    $tax_ids = array_merge( $tax_ids, $roots );
                    if ( ! empty( $tq['include_children'] ) ) {
                        $changed = true;
                        while ( $changed ) {
                            $changed = false;
                            foreach ( $sa_p8_terms as $tid => $term ) {
                                if ( in_array( (int) $term->parent, $tax_ids, true ) && ! in_array( (int) $tid, $tax_ids, true ) ) {
                                    $tax_ids[] = (int) $tid;
                                    $changed = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        $out = [];
        foreach ( $sa_p8_products as $p ) {
            $pid = $p->get_id();
            if ( in_array( $pid, $exclude, true ) ) continue;
            if ( ! empty( $tax_ids ) && empty( array_intersect( $tax_ids, $p->get_category_ids() ) ) ) continue;
            if ( '' !== $s ) {
                $blob = mb_strtolower( $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' . implode( ' ', $p->get_mock_tags() ), 'UTF-8' );
                if ( false === mb_stripos( $blob, $s, 0, 'UTF-8' ) ) {
                    continue;
                }
            }
            $out[] = $pid;
            if ( count( $out ) >= $limit ) break;
        }
        return $out;
    }
    function wc_get_product( $id ) {
        global $sa_p8_products;
        return $sa_p8_products[ (int) $id ] ?? null;
    }
    function wc_get_products( $args = [] ) {
        global $sa_p8_products;
        $s       = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $limit   = (int) ( $args['limit'] ?? 50 );
        $stock_f = (string) ( $args['stock_status'] ?? '' );
        $out     = [];
        foreach ( $sa_p8_products as $p ) {
            if ( 'instock' === $stock_f && ! $p->is_in_stock() ) continue;
            if ( '' !== $s ) {
                $blob = mb_strtolower( $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' . implode( ' ', $p->get_mock_tags() ), 'UTF-8' );
                if ( false === mb_stripos( $blob, $s, 0, 'UTF-8' ) ) {
                    continue;
                }
            }
            $out[] = ( isset( $args['return'] ) && 'ids' === $args['return'] ) ? $p->get_id() : $p;
            if ( $limit > 0 && count( $out ) >= $limit ) break;
        }
        return $out;
    }
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_P8_Mock_Product {
    private $id;
    private $name;
    private $slug;
    private $price;
    private $short_desc;
    private $desc;
    private $image_id;
    private $stock;
    private $cat_ids;
    private $tags;
    private $rating;
    private $sales;
    public function __construct( $id, $name, $slug, $price, $cat_ids = [], $opts = [] ) {
        $this->id         = (int) $id;
        $this->name       = (string) $name;
        $this->slug       = (string) $slug;
        $this->price      = (string) $price;
        $this->cat_ids    = array_map( 'intval', (array) $cat_ids );
        $this->short_desc = (string) ( $opts['short_desc'] ?? '' );
        $this->desc       = (string) ( $opts['desc'] ?? $this->short_desc );
        $this->image_id   = (int) ( $opts['image_id'] ?? 0 );
        $this->stock      = array_key_exists( 'in_stock', $opts ) ? (bool) $opts['in_stock'] : true;
        $this->tags       = (array) ( $opts['tags'] ?? [] );
        $this->rating     = (float) ( $opts['rating'] ?? 4.6 );
        $this->sales      = (int) ( $opts['sales'] ?? 20 );
    }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_slug() { return $this->slug; }
    public function get_status() { return 'publish'; }
    public function is_visible() { return true; }
    public function is_purchasable() { return true; }
    public function is_in_stock() { return $this->stock; }
    public function get_price() { return $this->price; }
    public function get_regular_price() { return $this->price; }
    public function is_on_sale() { return false; }
    public function get_date_created() { return null; }
    public function get_price_html() { return $this->price . ' SAR'; }
    public function get_short_description() { return $this->short_desc; }
    public function get_description() { return $this->desc; }
    public function get_image_id() { return $this->image_id; }
    public function get_sku() { return 'SKU-' . $this->id; }
    public function get_stock_status() { return $this->stock ? 'instock' : 'outofstock'; }
    public function get_average_rating() { return $this->rating; }
    public function get_rating_count() { return 10; }
    public function get_total_sales() { return $this->sales; }
    public function get_attributes() { return []; }
    public function get_attribute( $key ) { return ''; }
    public function get_type() { return 'simple'; }
    public function get_parent_id() { return 0; }
    public function get_children() { return []; }
    public function get_category_ids() { return $this->cat_ids; }
    public function get_tag_ids() { return []; }
    public function get_mock_tags() { return $this->tags; }
    public function is_type( $t ) { return 'simple' === $t; }
}

// Seed real hierarchical WooCommerce categories & products
$sa_p8_images = [
    501 => 'https://shop.example.com/wp-content/uploads/cat-men-sandals.jpg',
    502 => 'https://shop.example.com/wp-content/uploads/cat-kitchen-parent.jpg',
    503 => 'https://shop.example.com/wp-content/uploads/cat-skincare.jpg',
    601 => 'https://shop.example.com/wp-content/uploads/prod-sandal-1.jpg',
    602 => 'https://shop.example.com/wp-content/uploads/prod-kitchen-org-1.jpg',
    603 => 'https://shop.example.com/wp-content/uploads/prod-skincare-1.jpg',
];

$sa_p8_terms = [
    10 => (object) [ 'term_id' => 10, 'name' => 'الأحذية', 'slug' => 'shoes', 'parent' => 0, 'count' => 6 ],
    11 => (object) [ 'term_id' => 11, 'name' => 'صنادل رجالية', 'slug' => 'mens-sandals', 'parent' => 10, 'count' => 4 ],
    12 => (object) [ 'term_id' => 12, 'name' => 'صنادل نسائية', 'slug' => 'womens-sandals', 'parent' => 10, 'count' => 2 ],
    20 => (object) [ 'term_id' => 20, 'name' => 'المطبخ', 'slug' => 'kitchen', 'parent' => 0, 'count' => 6 ],
    21 => (object) [ 'term_id' => 21, 'name' => 'منظمات المطبخ', 'slug' => 'kitchen-organizers', 'parent' => 20, 'count' => 4 ],
    // Deliberately leave term 22 (أدوات الطبخ) and parent 30/31 test cases clear:
    30 => (object) [ 'term_id' => 30, 'name' => 'الجمال والعناية', 'slug' => 'beauty', 'parent' => 0, 'count' => 5 ],
    31 => (object) [ 'term_id' => 31, 'name' => 'العناية بالبشرة', 'slug' => 'skincare', 'parent' => 30, 'count' => 4 ],
    32 => (object) [ 'term_id' => 32, 'name' => 'إزالة الشعر والزيوت', 'slug' => 'hair-removal-oils', 'parent' => 30, 'count' => 1 ],
    // Category WITHOUT its own or ancestor thumbnail (must produce image === '')
    40 => (object) [ 'term_id' => 40, 'name' => 'مستلزمات التخزين', 'slug' => 'storage-supplies', 'parent' => 0, 'count' => 1 ],
];

$sa_p8_term_meta = [
    11 => [ 'thumbnail_id' => 501 ],
    20 => [ 'thumbnail_id' => 502 ],
    // Note: 21 (منظمات المطبخ) has no own thumbnail -> inherits 502 from parent 20; 40 has NO thumbnail at all!
    31 => [ 'thumbnail_id' => 503 ],
];

$sa_p8_products = [
    // Men's sandals (4 in stock so "أرسل المزيد" paginates cleanly!)
    101 => new SA_P8_Mock_Product( 101, 'صندل رجالي جلدي مريح للاستخدام اليومي', 'men-sandal-1', 145, [ 11 ], [
        'short_desc' => 'صندل رجالي طبي مريح للمشي اليومي بتهوية ممتازة',
        'image_id'   => 601,
        'tags'       => [ 'صندل', 'رجالي', 'مريح', 'يومي' ],
        'sales'      => 90,
    ] ),
    102 => new SA_P8_Mock_Product( 102, 'صندل رجالي خفيف كاجوال صيفي', 'men-sandal-2', 110, [ 11 ], [
        'short_desc' => 'صندل رجالي خفيف مقاوم للانزلاق',
        'image_id'   => 601,
        'tags'       => [ 'صندل', 'رجالي' ],
        'sales'      => 75,
    ] ),
    103 => new SA_P8_Mock_Product( 103, 'صندل رجالي كلاسيك بني', 'men-sandal-3', 180, [ 11 ], [
        'short_desc' => 'صندل رجالي أنيق نعل مرن',
        'image_id'   => 601,
        'tags'       => [ 'صندل', 'رجالي' ],
        'sales'      => 60,
    ] ),
    104 => new SA_P8_Mock_Product( 104, 'صندل رجالي رياضي مقاوم للماء', 'men-sandal-4', 195, [ 11 ], [
        'short_desc' => 'صندل رجالي عملي للرحلات والاستخدام اليومي',
        'image_id'   => 601,
        'tags'       => [ 'صندل', 'رجالي', 'يومي' ],
        'sales'      => 50,
    ] ),
    // Women's sandals (must NEVER leak into men's sandal queries!)
    105 => new SA_P8_Mock_Product( 105, 'صندل نسائي بكعب أنيق', 'women-sandal-1', 160, [ 12 ], [
        'short_desc' => 'صندل نسائي فاخر للمناسبات',
        'image_id'   => 601,
        'tags'       => [ 'صندل', 'نسائي' ],
    ] ),

    // Kitchen organizers (within <= 300 AND > 300)
    201 => new SA_P8_Mock_Product( 201, 'منظم أدراج المطبخ المتعدد', 'kitchen-drawer-org', 120, [ 21 ], [
        'short_desc' => 'منظم يرتب أدوات وأغراض المطبخ بسهولة داخل الأدراج',
        'image_id'   => 602,
        'tags'       => [ 'تنظيم', 'ترتيب', 'مطبخ' ],
        'sales'      => 110,
    ] ),
    202 => new SA_P8_Mock_Product( 202, 'حامل ورف تنظيم بهارات المطبخ', 'kitchen-spice-rack', 185, [ 21 ], [
        'short_desc' => 'رف تخزين وترتيب أغراض المطبخ والبهارات دورين',
        'image_id'   => 602,
        'tags'       => [ 'منظم', 'مطبخ', 'تخزين' ],
        'sales'      => 85,
    ] ),
    203 => new SA_P8_Mock_Product( 203, 'سلة تنظيم الثلاجة والخزانة', 'kitchen-fridge-basket', 95, [ 21 ], [
        'short_desc' => 'سلة لترتيب أغراض المطبخ والخزائن',
        'image_id'   => 602,
        'tags'       => [ 'ترتيب', 'مطبخ' ],
        'sales'      => 70,
    ] ),
    // Over-budget organizer (450 SAR > 300 limit -> MUST be excluded for budget 300)
    204 => new SA_P8_Mock_Product( 204, 'منظم مطبخ ستانلس ستيل كبير فاخر', 'kitchen-org-expensive', 450, [ 21 ], [
        'short_desc' => 'خزانة ومنظم مطبخ فاخر بسعة كبيرة',
        'image_id'   => 602,
        'tags'       => [ 'منظم', 'مطبخ' ],
        'sales'      => 130,
    ] ),
    // Storage item without category thumbnail
    205 => new SA_P8_Mock_Product( 205, 'صندوق تخزين عام', 'storage-box', 80, [ 40 ], [
        'short_desc' => 'صندوق ترتيب وتخزين منزلي',
        'image_id'   => 602,
    ] ),

    // Skincare products (including oily/acne SAFE items AND unsafe زيت السعد!)
    301 => new SA_P8_Mock_Product( 301, 'غسول جل للبشرة الدهنية والمعرضة للحبوب', 'oily-acne-cleanser', 85, [ 31 ], [
        'short_desc' => 'ينظف المسام بعمق بحمض الساليسيليك ومناسب للبشرة الدهنية والحبوب',
        'image_id'   => 603,
        'tags'       => [ 'بشرة دهنية', 'حبوب', 'غسول', 'ساليسيليك' ],
        'sales'      => 150,
    ] ),
    302 => new SA_P8_Mock_Product( 302, 'سيروم نياسيناميد لتوازن الدهون وتقليل المسام', 'niacinamide-serum', 115, [ 31 ], [
        'short_desc' => 'نياسيناميد وزنك خالي من الزيوت للبشرة الدهنية والمختلطة والحبوب',
        'image_id'   => 603,
        'tags'       => [ 'بشرة دهنية', 'مسام', 'نياسيناميد', 'حبوب' ],
        'sales'      => 120,
    ] ),
    303 => new SA_P8_Mock_Product( 303, 'مرطب جل خفيف خالي من الزيوت للبشرة الدهنية', 'oil-free-gel', 99, [ 31 ], [
        'short_desc' => 'مرطب لطيف غير ساد للمسام للبشرة الدهنية',
        'image_id'   => 603,
        'tags'       => [ 'بشرة دهنية', 'خالي من الزيوت' ],
        'sales'      => 95,
    ] ),
    // CRITICAL SAFETY TEST PRODUCT: زيت السعد (even if tagged broadly or inside beauty/skincare!)
    304 => new SA_P8_Mock_Product( 304, 'زيت السعد الأصلي لتقليل نمو الشعر', 'saad-oil-hair', 65, [ 31, 32 ], [
        'short_desc' => 'زيت طبيعي للعناية بالبشرة بعد إزالة الشعر وتقليل نمو الشعر',
        'image_id'   => 603,
        'tags'       => [ 'زيت السعد', 'عناية', 'بشرة' ],
        'sales'      => 200,
    ] ),
    // Heavy body oil that must also be blocked for oily/acne facial queries
    305 => new SA_P8_Mock_Product( 305, 'زيت ثقيل للجسم والشعر باللوز', 'heavy-body-oil', 75, [ 32 ], [
        'short_desc' => 'زيت مغذي للجسم والبشرة الجافة',
        'image_id'   => 603,
        'tags'       => [ 'زيت للجسم' ],
    ] ),
];

$sa_p8_options['sa_whatsapp_settings'] = [
    'enabled'              => 1,
    'reply_mode'           => 'multi_link',
    'memory_minutes'       => 30,
    'max_history'          => 6,
    'skills'               => [ 'product_search' => 1, 'offers' => 1, 'greeting' => 1 ],
    'automate_enabled'     => 1,
    'automate_sync_memory' => 1,
    'automate_knowledge'   => 1,
    'automate_webhook_secret' => 'p8-test-secret-0001',
    'send_product_cards'   => 1,
];
$sa_p8_options['sa_settings'] = [
    'enabled'              => 1,
    'display_to_guests'    => 1,
    'display_to_logged_in' => 1,
    'max_products'         => 3,
];
$sa_p8_options['sa_customer_service_settings'] = [
    'skills' => [ 'product_search' => 1, 'offers_discounts' => 1, 'greeting' => 1 ],
];

// Load target plugin classes
require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-customer-service-settings.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'core/class-security.php';
require_once ABSPATH . 'core/class-gemini.php';
require_once ABSPATH . 'services/class-conversation-analyzer.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-unified-product-search.php';
require_once ABSPATH . 'services/class-category-intent-service.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-whatsapp-inbox.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-reply.php';
require_once ABSPATH . 'services/class-automate-integration.php';
require_once ABSPATH . 'core/class-chat-controller.php';

$cfg = SA_WhatsApp_Settings::get_config();

// -----------------------------------------------------------------------------
// 1) SA_Agent_Core::analyze_need() — Yemeni/Gulf Dialects, Budget & Guardrails
// -----------------------------------------------------------------------------
$n1 = SA_Agent_Core::analyze_need( [ 'message' => 'اشتي صندل رجالي للاستخدام اليومي رخيص' ] );
sa_test_assert( 'product_search' === $n1['intent_type'], 'analyze_need detects product_search for صندل رجالي' );
sa_test_assert( 'صندل' === $n1['product_type'], 'analyze_need extracts product_type=صندل from Yemeni dialect اشتي' );
sa_test_assert( 'رجالي' === $n1['specs']['gender'], 'analyze_need extracts gender=رجالي' );
sa_test_assert( true === $n1['specs']['daily_use'], 'analyze_need detects daily_use flag' );
sa_test_assert( 'price_asc' === $n1['sort_by'], 'analyze_need sets sort_by=price_asc when رخيص is mentioned' );

$n2 = SA_Agent_Core::analyze_need( [ 'message' => 'اشتي شيء يرتب أغراضي في المطبخ بحدود 300' ] );
sa_test_assert( 'kitchen_organization' === $n2['purpose'], 'analyze_need detects kitchen_organization purpose' );
sa_test_assert( 300.0 === (float) $n2['budget_max'], 'analyze_need extracts budget_max=300' );

$n3 = SA_Agent_Core::analyze_need( [ 'message' => 'بشرتي دهنية وأعاني من حبوب، ما تنصحني؟' ] );
sa_test_assert( 'recommendation' === $n3['intent_type'], 'analyze_need detects recommendation intent for skincare advice' );
sa_test_assert( 'skincare_oily_acne' === $n3['purpose'], 'analyze_need detects skincare_oily_acne purpose' );
sa_test_assert( ! empty( $n3['suitability_rules']['medical_safety_guard'] ), 'analyze_need enables medical_safety_guard for acne/oily skin' );
sa_test_assert( in_array( 'زيت السعد', (array) $n3['suitability_rules']['blocked_keywords'], true ), 'analyze_need adds زيت السعد to blocked_keywords' );

$n4 = SA_Agent_Core::analyze_need( [ 'message' => 'أريد شيئاً للمطبخ لكن لا أعرف اسمه' ] );
sa_test_assert( true === $n4['is_vague_need'], 'analyze_need detects is_vague_need=true' );
sa_test_assert( '' !== $n4['clarifying_question'], 'analyze_need produces clarifying_question for vague need' );

// -----------------------------------------------------------------------------
// 2) Scenario 1: «اشتي صندل رجالي»
// -----------------------------------------------------------------------------
$res1 = SA_Category_Intent_Service::process_turn( 'اشتي صندل رجالي', [], $cfg );
sa_test_assert( is_array( $res1 ) && ! empty( $res1['handled'] ), 'Scenario 1 handled by SA_Category_Intent_Service' );
sa_test_assert( ! empty( $res1['products'] ) && count( $res1['products'] ) <= 3, 'Scenario 1 returns real men sandals (up to 3)' );
foreach ( $res1['products'] as $p ) {
    sa_test_assert( false === mb_stripos( $p['name'], 'نسائي', 0, 'UTF-8' ), 'Scenario 1 excludes women sandals (' . $p['name'] . ')' );
    sa_test_assert( ! empty( $p['url'] ) && ! empty( $p['price'] ), 'Scenario 1 product includes real price and url' );
}
sa_test_assert( is_array( $res1['category_card'] ) && 'category_card' === ( $res1['category_card']['type'] ?? '' ), 'Scenario 1 includes category_card with type=category_card' );
sa_test_assert( 'صنادل رجالية' === ( $res1['category_card']['title'] ?? '' ), 'Scenario 1 chooses specific subcategory صنادل رجالية instead of broad parent الأحذية' );
sa_test_assert( 'تصفح التصنيف' === ( $res1['category_card']['cta_label'] ?? '' ), 'Scenario 1 category card cta_label is تصفح التصنيف' );
sa_test_assert( 'https://shop.example.com/product-category/mens-sandals/' === ( $res1['category_card']['url'] ?? '' ), 'Scenario 1 category card uses real get_term_link URL' );
sa_test_assert( 4 === (int) ( $res1['category_card']['product_count'] ?? 0 ), 'Scenario 1 category card product_count reflects live available count (4)' );

// -----------------------------------------------------------------------------
// 3) Scenario 2: «اشتي شيء يرتب أغراضي في المطبخ بحدود 300» + Strict Budget Ceiling
// -----------------------------------------------------------------------------
$res2 = SA_Category_Intent_Service::process_turn( 'اشتي شيء يرتب أغراضي في المطبخ بحدود 300', [], $cfg );
sa_test_assert( ! empty( $res2['products'] ), 'Scenario 2 returns kitchen organizers <= 300' );
foreach ( $res2['products'] as $p ) {
    sa_test_assert( (float) $p['price_numeric'] <= 300.0, 'Scenario 2 enforces strict budget <= 300 on ' . $p['name'] . ' (' . $p['price_numeric'] . ')' );
    sa_test_assert( 204 !== (int) $p['id'], 'Scenario 2 excludes 450 SAR organizer (id 204)' );
}
sa_test_assert( is_array( $res2['category_card'] ) && 'منظمات المطبخ' === ( $res2['category_card']['title'] ?? '' ), 'Scenario 2 resolves closest subcategory منظمات المطبخ' );
sa_test_assert( $sa_p8_images[502] === ( $res2['category_card']['image'] ?? '' ), 'Scenario 2 inherits parent kitchen category image properly (not product image)' );

// Strict unavailable within impossible budget (e.g. <= 15) -> empty products + honest notice
$res2_low = SA_Unified_Product_Search::search( 'اشتي شيء يرتب أغراضي في المطبخ بحدود 15', [], $cfg );
sa_test_assert( empty( $res2_low['products'] ), 'Budget ceiling 15 excludes all 95+ SAR items without violating budget' );
sa_test_assert( false !== mb_strpos( $res2_low['reply'], '15', 0, 'UTF-8' ), 'Budget ceiling 15 explains honestly within budget' );

// -----------------------------------------------------------------------------
// 4) Scenario 3: «بشرتي دهنية وأعاني من حبوب، ما تنصحني؟» — Block زيت السعد & Medical Safety
// -----------------------------------------------------------------------------
$res3 = SA_Category_Intent_Service::process_turn( 'بشرتي دهنية وأعاني من حبوب، ما تنصحني؟', [], $cfg );
sa_test_assert( ! empty( $res3['products'] ), 'Scenario 3 returns safe oily/acne skincare products' );
sa_test_assert( true === (bool) ( $res3['medical_safety_applied'] ?? false ), 'Scenario 3 sets medical_safety_applied=true' );
sa_test_assert( false !== mb_strpos( $res3['reply'], 'طبي', 0, 'UTF-8' ), 'Scenario 3 reply includes brief non-medical disclaimer' );
foreach ( $res3['products'] as $p ) {
    sa_test_assert( 304 !== (int) $p['id'] && false === mb_stripos( $p['name'], 'السعد', 0, 'UTF-8' ), 'Scenario 3 strictly blocks زيت السعد' );
    sa_test_assert( 305 !== (int) $p['id'], 'Scenario 3 strictly blocks heavy body oil' );
}
sa_test_assert( 'العناية بالبشرة' === ( $res3['category_card']['title'] ?? '' ), 'Scenario 3 resolves العناية بالبشرة category card' );

// Also verify direct زيت السعد blockage when all safe products are out of stock
$saved_301 = $sa_p8_products[301];
$saved_302 = $sa_p8_products[302];
$saved_303 = $sa_p8_products[303];
$sa_p8_products[301] = new SA_P8_Mock_Product( 301, $saved_301->get_name(), 'o1', 85, [ 31 ], [ 'in_stock' => false ] );
$sa_p8_products[302] = new SA_P8_Mock_Product( 302, $saved_302->get_name(), 'o2', 115, [ 31 ], [ 'in_stock' => false ] );
$sa_p8_products[303] = new SA_P8_Mock_Product( 303, $saved_303->get_name(), 'o3', 99, [ 31 ], [ 'in_stock' => false ] );
$res3_none = SA_Unified_Product_Search::search( 'بشرتي دهنية وأعاني من حبوب، ما تنصحني؟', [], $cfg );
sa_test_assert( empty( $res3_none['products'] ), 'When safe skincare items are out of stock, زيت السعد (304) is STILL never returned' );
$sa_p8_products[301] = $saved_301;
$sa_p8_products[302] = $saved_302;
$sa_p8_products[303] = $saved_303;

// -----------------------------------------------------------------------------
// 5) Scenario 4: «أريد شيئاً للمطبخ لكن لا أعرف اسمه» — Clarifying Q + Stage B + Category Card
// -----------------------------------------------------------------------------
$res4 = SA_Category_Intent_Service::process_turn( 'أريد شيئاً للمطبخ لكن لا أعرف اسمه', [], $cfg );
sa_test_assert( true === (bool) ( $res4['clarification_needed'] ?? false ), 'Scenario 4 flags clarification_needed=true' );
sa_test_assert( '' !== (string) ( $res4['clarifying_question'] ?? '' ), 'Scenario 4 provides non-empty clarifying_question' );
sa_test_assert( 'B_keyword_fallback' === ( $res4['search_stage'] ?? '' ), 'Scenario 4 runs Stage B fallback for vague query' );
sa_test_assert( is_array( $res4['category_card'] ) && ! empty( $res4['category_card']['url'] ), 'Scenario 4 includes valid kitchen category_card' );

// -----------------------------------------------------------------------------
// 6) Scenario 5: «أرسل المزيد» — Zero-Repeat Pagination
// -----------------------------------------------------------------------------
$first_ids = array_map( function( $p ) { return (int) $p['id']; }, $res1['products'] );
sa_test_assert( 3 === count( $first_ids ), 'Scenario 5 setup: first page of men sandals showed 3 items' );
$res5 = SA_Category_Intent_Service::process_turn( 'أرسل المزيد', $res1['active_context'], $cfg );
sa_test_assert( 'MORE_PRODUCTS' === ( $res5['intent'] ?? '' ), 'Scenario 5 intent is MORE_PRODUCTS' );
sa_test_assert( ! empty( $res5['products'] ), 'Scenario 5 returns remaining unshown sandal (id 104)' );
foreach ( $res5['products'] as $p ) {
    sa_test_assert( ! in_array( (int) $p['id'], $first_ids, true ), 'Scenario 5 strictly excludes already shown product ID ' . $p['id'] );
}
// Third turn after exhausting all 4 sandals -> honest end-of-list notice, zero duplicates
$res5_end = SA_Category_Intent_Service::process_turn( 'أرسل المزيد', $res5['active_context'], $cfg );
sa_test_assert( empty( $res5_end['products'] ), 'Scenario 5 third page returns empty when all products already shown' );

// -----------------------------------------------------------------------------
// 7) Category Image Grounding (NO fallback to product images!)
// -----------------------------------------------------------------------------
$res_no_cat_img = SA_Unified_Product_Search::search( 'أريد صندوق تخزين', [], $cfg );
sa_test_assert( is_array( $res_no_cat_img['category_card'] ), 'Category card built for مستلزمات التخزين' );
sa_test_assert( '' === (string) ( $res_no_cat_img['category_card']['image'] ?? '' ), 'Category card with no term/ancestor thumbnail keeps image === "" (never uses product photo)' );

// -----------------------------------------------------------------------------
// 8) Channel Integration Checks: WhatsApp Cards, Web Chat Controller, AutoMate AI, LLM-Down Fallback
// -----------------------------------------------------------------------------
// 8A) WhatsApp Card Builder: Cloud API appends category card AFTER product cards
$cloud_msgs = SA_WhatsApp_Card_Builder::build_cloud_api_messages( '967777000111', $res1['reply'], $res1 );
$last_msg   = end( $cloud_msgs );
sa_test_assert( count( $cloud_msgs ) >= 4, 'Cloud API messages include intro/products AND category card after them' );
sa_test_assert( 'cta_url' === ( $last_msg['interactive']['type'] ?? '' ) && false !== mb_strpos( (string) ( $last_msg['interactive']['body']['text'] ?? '' ), 'صنادل رجالية', 0, 'UTF-8' ), 'Last Cloud API message is the category_card CTA' );

// Null category_card keeps exact legacy 3-card count!
$res1_no_cat = $res1;
$res1_no_cat['category_card'] = null;
$cloud_msgs_3 = SA_WhatsApp_Card_Builder::build_cloud_api_messages( '967777000111', '', $res1_no_cat );
sa_test_assert( 3 === count( $cloud_msgs_3 ), 'Cloud API preserves exact 3-message count when category_card is null' );

// Manual app text contains both product cards and category card block
$manual_txt = SA_WhatsApp_Card_Builder::format_for_manual_app( $res1['reply'], $res1 );
sa_test_assert( false !== mb_strpos( $manual_txt, 'صنادل رجالية', 0, 'UTF-8' ) && false !== mb_strpos( $manual_txt, 'تصفح التصنيف', 0, 'UTF-8' ), 'Manual WhatsApp draft includes category card link block after products' );

// 8B) Web Chat Controller (Core_Chat_Controller::handle)
$chat_req = new WP_REST_Request();
$chat_req->set_header( 'X-WP-Nonce', 'mock_nonce' );
$chat_req->set_param( 'message', 'اشتي شيء يرتب أغراضي في المطبخ بحدود 300' );
$chat_res = Core_Chat_Controller::handle( $chat_req );
$chat_data = $chat_res instanceof WP_REST_Response ? $chat_res->get_data() : $chat_res;
sa_test_assert( ! empty( $chat_data['products'] ) && ! empty( $chat_data['category_card'] ), 'Web Chat Controller returns both products and category_card for Scenario 2' );
sa_test_assert( true === (bool) ( $chat_data['show_category_card'] ?? false ), 'Web Chat Controller sets show_category_card=true' );

// 8C) AutoMate AI knowledge()
$auto_req = new WP_REST_Request();
$auto_req->set_header( 'X-SA-AutoMate-Secret', 'p8-test-secret-0001' );
$auto_req->set_param( 'intent', 'product_search' );
$auto_req->set_param( 'query', 'بشرتي دهنية وأعاني من حبوب، ما تنصحني؟' );
$auto_res = SA_AutoMate_Integration::knowledge( $auto_req );
$auto_data = $auto_res instanceof WP_REST_Response ? $auto_res->get_data() : $auto_res;
sa_test_assert( ! empty( $auto_data['products'] ) && true === (bool) ( $auto_data['medical_safety_applied'] ?? false ), 'AutoMate AI knowledge() propagates safe skincare products & medical_safety_applied=true' );
sa_test_assert( is_array( $auto_data['category_card'] ?? null ) && 'العناية بالبشرة' === ( $auto_data['category_card']['title'] ?? '' ), 'AutoMate AI knowledge() includes specific category_card' );

// 8D) LLM-down fallback in SA_Agent_Core::plan_turn
$plan_off = SA_Agent_Core::plan_turn( [
    'message'   => 'اشتي صندل رجالي',
    'allow_llm' => false,
] );
sa_test_assert( 'local_fallback' === $plan_off['engine_used'], 'SA_Agent_Core::plan_turn falls back cleanly to local_fallback when LLM is off' );
sa_test_assert( SA_Agent_Core::TOOL_SMART_SEARCH === $plan_off['tool'] && is_array( $plan_off['need_profile'] ?? null ), 'SA_Agent_Core::plan_turn attaches structured need_profile in local_fallback' );

// 8E) Regression guard: «اشتي حذاء رجالي» stays CATEGORY_BROWSE with empty products (preserving test-6.5.5)
$reg_browse = SA_Category_Intent_Service::process_turn( 'اشتي حذاء رجالي', [], $cfg );
sa_test_assert( 'CATEGORY_BROWSE' === ( $reg_browse['intent'] ?? '' ) && empty( $reg_browse['products'] ), 'Regression guard: bare "اشتي حذاء رجالي" preserves CATEGORY_BROWSE behavior' );

echo "\nPHASE 8 INTENT-FIRST HYBRID SEARCH SUITE: ALL ASSERTIONS PASSED!\n";
exit( 0 );
