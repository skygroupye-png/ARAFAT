<?php
/**
 * Verification Suite for Smart Advisor - Phase 1:
 * Multi-Word Product Search & Product Name Understanding.
 *
 * Verifies all 7 mandatory scenarios:
 *  1. اشتي عطر فهرنهايت.
 *  2. ابحث لي عن عطر فهرنهايت الأصلي.
 *  3. أريد عطر فهرنهايت.
 *  4. اشتي جوال سامسونج S25.
 *  5. أريد شاحن آيفون 16.
 *  6. عندكم ساعة كاسيو؟
 *  7. اشتي عطر.
 *
 * Also verifies:
 *  - Cleaned compound phrase is searched first and preserves full Arabic product words
 *  - Quality adjectives (الأصلي / الجديد) boost ranking without making matches fail when absent
 *  - Service_Smart_Search::fetch_by_type_tags() never strips 's' and dumps whole category for specific queries
 *  - Descriptions, product attributes, and variable child variation attributes are searchable
 *  - Sub-type separation (charger vs phone, phone vs silicone case, Casio vs non-Casio watches)
 *  - Missing categories still perform specific catalog lookup without unrelated product dumping
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.5-phase1-multiword-product-search.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MBA_SANDBOX_PATH' ) ) {
    define( 'MBA_SANDBOX_PATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-phase1' );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

$sa_p1_options    = [];
$sa_p1_transients = [];
$sa_p1_terms      = [];
$sa_p1_term_meta  = [];
$sa_p1_images     = [];
$sa_p1_products   = [];
$sa_p1_query_log  = [];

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

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_P1_Mock_Attribute {
    private $name;
    private $options;
    public function __construct( $name, array $options ) {
        $this->name    = (string) $name;
        $this->options = $options;
    }
    public function get_name() { return $this->name; }
    public function get_options() { return $this->options; }
}

class SA_P1_Mock_Product {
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
    private $attributes;
    private $type;
    private $children;
    private $parent_id;
    private $sku;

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
        $this->rating     = (float) ( $opts['rating'] ?? 4.7 );
        $this->sales      = (int) ( $opts['sales'] ?? 20 );
        $this->attributes = (array) ( $opts['attributes'] ?? [] );
        $this->type       = (string) ( $opts['type'] ?? 'simple' );
        $this->children   = array_map( 'intval', (array) ( $opts['children'] ?? [] ) );
        $this->parent_id  = (int) ( $opts['parent_id'] ?? 0 );
        $this->sku        = array_key_exists( 'sku', $opts ) ? (string) $opts['sku'] : ( 'SKU-' . $this->id );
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
    public function get_sku() { return $this->sku; }
    public function get_stock_status() { return $this->stock ? 'instock' : 'outofstock'; }
    public function get_average_rating() { return $this->rating; }
    public function get_rating_count() { return 10; }
    public function get_total_sales() { return $this->sales; }
    public function get_type() { return $this->type; }
    public function is_type( $t ) { return $this->type === $t; }
    public function get_parent_id() { return $this->parent_id; }
    public function get_children() { return $this->children; }
    public function get_category_ids() { return $this->cat_ids; }
    public function get_tag_ids() { return []; }
    public function get_tags() { return $this->tags; }
    public function get_mock_tags() { return $this->tags; }

    public function get_attribute( $key ) {
        foreach ( $this->attributes as $k => $vals ) {
            if ( $k === $key ) {
                return is_array( $vals ) ? implode( ', ', $vals ) : (string) $vals;
            }
        }
        return '';
    }

    public function get_attributes() {
        $objs = [];
        foreach ( $this->attributes as $k => $vals ) {
            if ( 'variation' === $this->type ) {
                $objs[ $k ] = is_array( $vals ) ? implode( ' ', $vals ) : (string) $vals;
            } else {
                $objs[] = new SA_P1_Mock_Attribute( $k, (array) $vals );
            }
        }
        return $objs;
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
    function absint( $v ) {
        if ( is_object( $v ) ) {
            if ( isset( $v->id ) ) {
                $v = $v->id;
            } elseif ( isset( $v->term_id ) ) {
                $v = $v->term_id;
            } else {
                return 0;
            }
        }
        return abs( (int) $v );
    }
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
        global $sa_p1_options;
        return array_key_exists( $k, $sa_p1_options ) ? $sa_p1_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_p1_options;
        $sa_p1_options[ $k ] = $v;
        return true;
    }
    function delete_option( $k ) {
        global $sa_p1_options;
        unset( $sa_p1_options[ $k ] );
        return true;
    }
    function set_transient( $k, $v, $exp = 0 ) {
        global $sa_p1_transients;
        $sa_p1_transients[ $k ] = $v;
        return true;
    }
    function get_transient( $k ) {
        global $sa_p1_transients;
        return $sa_p1_transients[ $k ] ?? false;
    }
    function delete_transient( $k ) {
        global $sa_p1_transients;
        unset( $sa_p1_transients[ $k ] );
        return true;
    }
    function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
        global $sa_p1_images;
        return $sa_p1_images[ (int) $id ] ?? '';
    }
    function get_term_meta( $term_id, $key = '', $single = false ) {
        global $sa_p1_term_meta;
        if ( '' === $key ) {
            return $sa_p1_term_meta[ (int) $term_id ] ?? [];
        }
        return $sa_p1_term_meta[ (int) $term_id ][ $key ] ?? ( $single ? '' : [] );
    }
    function get_terms( $args = [] ) {
        global $sa_p1_terms;
        return array_values( $sa_p1_terms );
    }
    function get_term( $term_id, $taxonomy = '' ) {
        global $sa_p1_terms;
        return $sa_p1_terms[ (int) $term_id ] ?? null;
    }
    function get_term_by( $field, $value, $taxonomy = '' ) {
        global $sa_p1_terms;
        foreach ( $sa_p1_terms as $term ) {
            if ( 'slug' === $field && $term->slug === $value ) return $term;
            if ( 'name' === $field && $term->name === $value ) return $term;
            if ( 'id' === $field && (int) $term->term_id === (int) $value ) return $term;
        }
        return false;
    }
    function get_term_link( $term, $taxonomy = 'product_cat' ) {
        global $sa_p1_terms;
        $obj = is_object( $term ) ? $term : ( $sa_p1_terms[ (int) $term ] ?? null );
        if ( ! $obj || empty( $obj->slug ) ) {
            return new WP_Error( 'invalid_term', 'Invalid term' );
        }
        return 'https://shop.example.com/product-category/' . $obj->slug . '/';
    }
    function get_the_terms( $post_id, $taxonomy ) {
        global $sa_p1_products, $sa_p1_terms;
        $p = $sa_p1_products[ (int) $post_id ] ?? null;
        if ( ! $p ) return [];
        if ( 'product_cat' === $taxonomy ) {
            $out = [];
            foreach ( $p->get_category_ids() as $cid ) {
                if ( isset( $sa_p1_terms[ $cid ] ) ) {
                    $out[] = $sa_p1_terms[ $cid ];
                }
            }
            return $out;
        }
        return [];
    }
    function wp_get_post_terms( $post_id, $taxonomy = 'post_tag', $args = [] ) {
        global $sa_p1_products;
        $p = $sa_p1_products[ (int) $post_id ] ?? null;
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
        global $sa_p1_products;
        $p = $sa_p1_products[ (int) $id ] ?? null;
        if ( $p && method_exists( $p, 'get_slug' ) ) {
            return 'https://shop.example.com/product/' . $p->get_slug() . '/';
        }
        return 'https://shop.example.com/product/p-' . absint( $id ) . '/';
    }
    function get_posts( $args = [] ) {
        global $sa_p1_products, $sa_p1_terms, $sa_p1_query_log;
        $exclude = array_map( 'intval', (array) ( $args['post__not_in'] ?? [] ) );
        $s       = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $limit   = (int) ( $args['posts_per_page'] ?? 50 );
        $tax_ids = [];
        $sa_p1_query_log[] = [ 'fn' => 'get_posts', 's' => $s, 'tax' => $args['tax_query'] ?? null ];

        if ( ! empty( $args['tax_query'] ) && is_array( $args['tax_query'] ) ) {
            foreach ( $args['tax_query'] as $tq ) {
                if ( is_array( $tq ) && ! empty( $tq['terms'] ) ) {
                    $roots = array_map( 'intval', (array) $tq['terms'] );
                    $tax_ids = array_merge( $tax_ids, $roots );
                    if ( ! empty( $tq['include_children'] ) ) {
                        $changed = true;
                        while ( $changed ) {
                            $changed = false;
                            foreach ( $sa_p1_terms as $tid => $term ) {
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
        foreach ( $sa_p1_products as $p ) {
            if ( 'variation' === $p->get_type() ) continue;
            $pid = $p->get_id();
            if ( in_array( $pid, $exclude, true ) ) continue;
            if ( ! empty( $tax_ids ) && empty( array_intersect( $tax_ids, $p->get_category_ids() ) ) ) continue;
            if ( '' !== $s ) {
                $attr_text = [];
                foreach ( $p->get_attributes() as $a ) {
                    if ( is_object( $a ) && method_exists( $a, 'get_options' ) ) {
                        $attr_text[] = implode( ' ', $a->get_options() );
                    }
                }
                $blob = mb_strtolower(
                    $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' .
                    implode( ' ', $p->get_mock_tags() ) . ' ' . implode( ' ', $attr_text ),
                    'UTF-8'
                );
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
        global $sa_p1_products;
        return $sa_p1_products[ (int) $id ] ?? null;
    }
    function wc_get_products( $args = [] ) {
        global $sa_p1_products, $sa_p1_query_log;
        $s       = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $limit   = (int) ( $args['limit'] ?? 50 );
        $stock_f = (string) ( $args['stock_status'] ?? '' );
        $cats    = (array) ( $args['category'] ?? [] );
        $sa_p1_query_log[] = [ 'fn' => 'wc_get_products', 's' => $s, 'category' => $cats ];
        $out     = [];
        foreach ( $sa_p1_products as $p ) {
            if ( 'variation' === $p->get_type() ) continue;
            if ( 'instock' === $stock_f && ! $p->is_in_stock() ) continue;
            if ( '' !== $s ) {
                $attr_text = [];
                foreach ( $p->get_attributes() as $a ) {
                    if ( is_object( $a ) && method_exists( $a, 'get_options' ) ) {
                        $attr_text[] = implode( ' ', $a->get_options() );
                    }
                }
                $blob = mb_strtolower(
                    $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' .
                    implode( ' ', $p->get_mock_tags() ) . ' ' . implode( ' ', $attr_text ),
                    'UTF-8'
                );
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

// Seed Store Catalog
$sa_p1_images = [
    1 => 'https://shop.example.com/wp-content/uploads/cat-perfumes.jpg',
    2 => 'https://shop.example.com/wp-content/uploads/cat-phones.jpg',
    3 => 'https://shop.example.com/wp-content/uploads/cat-accessories.jpg',
    10 => 'https://shop.example.com/wp-content/uploads/prod-img.jpg',
];

$sa_p1_terms = [
    10 => (object) [ 'term_id' => 10, 'name' => 'العطور', 'slug' => 'perfumes', 'parent' => 0, 'count' => 4 ],
    20 => (object) [ 'term_id' => 20, 'name' => 'الجوالات والهواتف', 'slug' => 'phones', 'parent' => 0, 'count' => 3 ],
    30 => (object) [ 'term_id' => 30, 'name' => 'الشواحن والاكسسوارات', 'slug' => 'chargers-accessories', 'parent' => 0, 'count' => 3 ],
    // Note: Intentionally omit 'الساعات' category initially so Q6 tests catalog-only lookup!
];

$sa_p1_term_meta = [
    10 => [ 'thumbnail_id' => 1 ],
    20 => [ 'thumbnail_id' => 2 ],
    30 => [ 'thumbnail_id' => 3 ],
];

$sa_p1_products = [
    // Perfumes
    101 => new SA_P1_Mock_Product( 101, 'عطر ديور فهرنهايت أو دو تواليت', 'dior-fahrenheit', 420, [ 10 ], [
        'image_id'   => 10,
        'short_desc' => 'عطر رجالي فاخر برائحة كلاسيكية',
        'desc'       => 'عطر ديور فهرنهايت Dior Fahrenheit بعبوة 100 مل بثبات عالٍ.',
        'tags'       => [ 'عطر', 'فهرنهايت', 'ديور' ],
        'attributes' => [ 'الماركة' => [ 'Dior', 'ديور' ], 'التركيز' => [ 'أو دو تواليت' ] ],
        'sales'      => 120,
    ] ),
    102 => new SA_P1_Mock_Product( 102, 'عطر فهرنهايت الأصلي للرجال 100 مل', 'fahrenheit-authentic', 480, [ 10 ], [
        'image_id'   => 10,
        'short_desc' => 'إصدار فرنسي فاخر',
        'desc'       => 'عطر فهرنهايت الأصلي بضمان المصدر والثبات الممتاز.',
        'tags'       => [ 'عطر', 'فهرنهايت', 'أصلي' ],
        'sales'      => 80,
    ] ),
    103 => new SA_P1_Mock_Product( 103, 'عطر عود ملكي فاخر', 'royal-oud', 290, [ 10 ], [
        'image_id' => 10,
        'tags'     => [ 'عطر', 'عود' ],
    ] ),
    104 => new SA_P1_Mock_Product( 104, 'عطر مسك الطهارة', 'musk-perfume', 150, [ 10 ], [
        'image_id' => 10,
        'tags'     => [ 'عطر', 'مسك' ],
    ] ),

    // Phones & Silicone cases
    201 => new SA_P1_Mock_Product( 201, 'جوال سامسونج جالكسي S25 الترا 256 جيجا', 'samsung-galaxy-s25-ultra', 3999, [ 20 ], [
        'image_id'   => 10,
        'short_desc' => 'أحدث هاتف سامسونج الرائد',
        'desc'       => 'هاتف Samsung Galaxy S25 Ultra بمعالج قوي وكاميرا احترافية.',
        'tags'       => [ 'جوال', 'سامسونج', 's25' ],
        'attributes' => [ 'الماركة' => [ 'Samsung', 'سامسونج' ], 'الموديل' => [ 'S25 Ultra' ] ],
        'sales'      => 95,
    ] ),
    202 => new SA_P1_Mock_Product( 202, 'جوال سامسونج جالكسي S24', 'samsung-galaxy-s24', 2800, [ 20 ], [
        'image_id' => 10,
        'tags'     => [ 'جوال', 'سامسونج', 's24' ],
    ] ),
    203 => new SA_P1_Mock_Product( 203, 'كفر حماية سيليكون سامسونج S25', 'samsung-s25-case', 45, [ 30 ], [
        'image_id' => 10,
        'tags'     => [ 'كفر', 'حماية', 'سامسونج', 's25' ],
    ] ),

    // Phone vs Charger for iPhone 16
    204 => new SA_P1_Mock_Product( 204, 'جوال آيفون 16 برو ماكس 256 جيجا', 'iphone-16-pro-max', 4899, [ 20 ], [
        'image_id' => 10,
        'tags'     => [ 'جوال', 'ايفون', '16' ],
    ] ),
    301 => new SA_P1_Mock_Product( 301, 'شاحن أبل الأصلي السريع لجوال آيفون 16 بقوة 30 واط', 'apple-iphone-16-charger', 135, [ 30 ], [
        'image_id'   => 10,
        'short_desc' => 'شاحن جداري USB-C سريع',
        'desc'       => 'شاحن آيفون 16 يدعم الشحن السريع عبر منفذ Type-C لجميع إصدارات iPhone 16.',
        'tags'       => [ 'شاحن', 'ايفون', '16', 'iphone' ],
        'attributes' => [ 'الماركة' => [ 'Apple', 'ابل' ], 'التوافق' => [ 'iPhone 16' ] ],
        'sales'      => 150,
    ] ),

    // Variable product match in description & variation attributes (no category needed)
    401 => new SA_P1_Mock_Product( 401, 'ساعة كلاسيك فاخرة للرجال', 'casio-variable-watch', 340, [], [
        'image_id'   => 10,
        'type'       => 'variable',
        'children'   => [ 402 ],
        'desc'       => 'ساعة كاسيو أصلية مقاومة للماء Casio Watch بتصميم ستانلس ستيل أنيق.',
        'tags'       => [ 'ساعة' ],
    ] ),
    402 => new SA_P1_Mock_Product( 402, 'ساعة كلاسيك فاخرة - كاسيو', 'casio-variable-watch-var', 340, [], [
        'type'       => 'variation',
        'parent_id'  => 401,
        'attributes' => [ 'pa_brand' => 'Casio كاسيو' ],
    ] ),
    403 => new SA_P1_Mock_Product( 403, 'ساعة يد سيتيزن كلاسيك', 'citizen-watch', 520, [], [
        'image_id' => 10,
        'desc'     => 'ساعة سيتيزن رجالية بتصميم أنيق.',
        'tags'     => [ 'ساعة', 'سيتيزن' ],
    ] ),
    // Unrelated description-spam & duplicate-SKU fixtures
    501 => new SA_P1_Mock_Product( 501, 'ستاند مكتب معدني دوار', 'metal-desk-stand', 75, [ 30 ], [
        'image_id' => 10,
        'desc'     => 'متوافق مع جوال سامسونج S25 وآيفون 16.',
        'tags'     => [ 'ستاند' ],
    ] ),
    502 => new SA_P1_Mock_Product( 502, 'معطر جو للغرف', 'room-air-freshener', 60, [ 10 ], [
        'image_id' => 10,
        'desc'     => 'مستوحى من عطر فهرنهايت الأصلي للمنزل والسيارة.',
        'tags'     => [ 'معطر' ],
    ] ),
    503 => new SA_P1_Mock_Product( 503, 'عطر ديور فهرنهايت أو دو تواليت', 'dior-fahrenheit-dup', 420, [ 10 ], [
        'image_id' => 10,
        'sku'      => 'SKU-101',
    ] ),
];

$sa_p1_options['sa_whatsapp_settings'] = [
    'enabled'              => 1,
    'reply_mode'           => 'multi_link',
    'memory_minutes'       => 30,
    'max_history'          => 6,
    'skills'               => [ 'product_search' => 1, 'offers' => 1, 'greeting' => 1 ],
    'send_product_cards'   => 1,
];
$sa_p1_options['sa_settings'] = [
    'enabled'              => 1,
    'display_to_guests'    => 1,
    'display_to_logged_in' => 1,
    'max_products'         => 3,
];
$sa_p1_options['sa_customer_service_settings'] = [
    'skills' => [ 'product_search' => 1, 'offers_discounts' => 1, 'greeting' => 1 ],
];

require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-customer-service-settings.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-conversation-analyzer.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-category-intent-service.php';
require_once ABSPATH . 'services/class-whatsapp-reply.php';

$cfg = SA_WhatsApp_Settings::get_config();

// -----------------------------------------------------------------------------
// Mandatory Test 1: «اشتي عطر فهرنهايت.»
// -----------------------------------------------------------------------------
$sa_p1_query_log = [];
$r1 = SA_Category_Intent_Service::process_turn( 'اشتي عطر فهرنهايت.', [], $cfg );
sa_test_assert( ! empty( $r1['handled'] ), 'Q1 handled' );
sa_test_assert( ! empty( $r1['products'] ), 'Q1 returns Fahrenheit products' );
foreach ( $r1['products'] as $p ) {
    sa_test_assert( false !== mb_stripos( $p['name'], 'فهرنهايت', 0, 'UTF-8' ), 'Q1 only returns Fahrenheit perfumes (got: ' . $p['name'] . ')' );
}
$r1_catalog_dumps = array_filter( $sa_p1_query_log, function( $q ) {
    return 'wc_get_products' === $q['fn'] && '' === $q['s'] && empty( $q['category'] );
} );
sa_test_assert( empty( $r1_catalog_dumps ), 'Q1 does NOT fire extra unscoped catalog dump when targeted search matches' );

// -----------------------------------------------------------------------------
// Mandatory Test 2: «ابحث لي عن عطر فهرنهايت الأصلي.» (soft modifier boosts, does NOT exclude Dior Fahrenheit)
// -----------------------------------------------------------------------------
$r2 = SA_Category_Intent_Service::process_turn( 'ابحث لي عن عطر فهرنهايت الأصلي.', [], $cfg );
sa_test_assert( ! empty( $r2['handled'] ) && ! empty( $r2['products'] ), 'Q2 returns Fahrenheit results' );
sa_test_assert( count( $r2['products'] ) >= 2, 'Q2 includes both الأصلي (102) and base Fahrenheit (101)' );
sa_test_assert( 102 === (int) $r2['products'][0]['id'], 'Q2 ranks item 102 with الأصلي first' );

// -----------------------------------------------------------------------------
// Mandatory Test 3: «أريد عطر فهرنهايت.»
// -----------------------------------------------------------------------------
$r3 = SA_Category_Intent_Service::process_turn( 'أريد عطر فهرنهايت.', [], $cfg );
sa_test_assert( ! empty( $r3['handled'] ) && ! empty( $r3['products'] ), 'Q3 returns Fahrenheit perfumes' );
foreach ( $r3['products'] as $p ) {
    sa_test_assert( false !== mb_stripos( $p['name'], 'فهرنهايت', 0, 'UTF-8' ), 'Q3 excludes non-Fahrenheit perfumes' );
}

// -----------------------------------------------------------------------------
// Mandatory Test 4: «اشتي جوال سامسونج S25.» (must match S25 Ultra, skip S24, S25 silicone case, and metal desk stand!)
// -----------------------------------------------------------------------------
$r4 = SA_Category_Intent_Service::process_turn( 'اشتي جوال سامسونج S25.', [], $cfg );
sa_test_assert( ! empty( $r4['handled'] ) && ! empty( $r4['products'] ), 'Q4 returns S25 phone' );
$r4_ids = array_map( function( $p ) { return (int) $p['id']; }, $r4['products'] );
sa_test_assert( in_array( 201, $r4_ids, true ), 'Q4 finds Samsung Galaxy S25 Ultra (201)' );
sa_test_assert( ! in_array( 202, $r4_ids, true ), 'Q4 never matches Samsung S24 (202)' );
sa_test_assert( ! in_array( 203, $r4_ids, true ), 'Q4 excludes S25 silicone case (203) when phone is requested' );
sa_test_assert( ! in_array( 501, $r4_ids, true ), 'Q4 excludes unrelated desk stand (501) mentioning S25 only in description' );

// -----------------------------------------------------------------------------
// Mandatory Test 5: «أريد شاحن آيفون 16.» (must match charger 301, NEVER iPhone 16 phone 204 or desk stand 501!)
// -----------------------------------------------------------------------------
$r5 = SA_Category_Intent_Service::process_turn( 'أريد شاحن آيفون 16.', [], $cfg );
sa_test_assert( ! empty( $r5['handled'] ) && ! empty( $r5['products'] ), 'Q5 returns iPhone 16 charger' );
$r5_ids = array_map( function( $p ) { return (int) $p['id']; }, $r5['products'] );
sa_test_assert( in_array( 301, $r5_ids, true ), 'Q5 finds iPhone 16 charger (301)' );
sa_test_assert( ! in_array( 204, $r5_ids, true ), 'Q5 must NEVER return iPhone 16 Pro Max phone (204)' );
sa_test_assert( ! in_array( 501, $r5_ids, true ), 'Q5 must NEVER return desk stand (501)' );

// -----------------------------------------------------------------------------
// Mandatory Test 6: «عندكم ساعة كاسيو؟» (no الساعات category; found via desc & child variation attrs, excludes Citizen 403)
// -----------------------------------------------------------------------------
$r6 = SA_Category_Intent_Service::process_turn( 'عندكم ساعة كاسيو؟', [], $cfg );
sa_test_assert( ! empty( $r6['handled'] ) && ! empty( $r6['products'] ), 'Q6 finds Casio watch even when Watches category is missing' );
$r6_ids = array_map( function( $p ) { return (int) $p['id']; }, $r6['products'] );
sa_test_assert( in_array( 401, $r6_ids, true ), 'Q6 matches variable Casio watch (401) via description/variation attribute' );
sa_test_assert( ! in_array( 403, $r6_ids, true ), 'Q6 excludes non-Casio Citizen watch (403)' );

// -----------------------------------------------------------------------------
// Mandatory Test 7: «اشتي عطر.» (must stay CATEGORY_BROWSE with real category URL & NO product list)
// -----------------------------------------------------------------------------
$r7 = SA_Category_Intent_Service::process_turn( 'اشتي عطر.', [], $cfg );
sa_test_assert( ! empty( $r7['handled'] ), 'Q7 handled' );
sa_test_assert( SA_Category_Intent_Service::INTENT_CATEGORY_BROWSE === ( $r7['intent'] ?? '' ), 'Q7 stays INTENT_CATEGORY_BROWSE' );
sa_test_assert( empty( $r7['products'] ), 'Q7 does NOT dump product list for bare category browse' );
sa_test_assert( false !== strpos( (string) ( $r7['category_url'] ?? '' ), '/product-category/perfumes/' ), 'Q7 includes real perfumes category link' );

// -----------------------------------------------------------------------------
// Regression Checks:
//  - fetch_by_type_tags() never strips 's' and dumps whole category on specific unmatched query
//  - find_by_name_contains() preserves soft modifiers as ranking boosts, deduplicates SKUs, and ranks title hits above description hits
//  - Missing specific product does NOT fall back to general category items
// -----------------------------------------------------------------------------
$missing = SA_Category_Intent_Service::process_turn( 'اشتي عطر سوفاج ديور', [], $cfg );
sa_test_assert( ! empty( $missing['handled'] ), 'Unmatched specific product query handled cleanly' );
sa_test_assert( empty( $missing['products'] ), 'Unmatched specific product must NOT dump Oud or Musk perfumes' );
sa_test_assert( ! empty( $missing['product_not_found'] ), 'Unmatched specific product marks product_not_found=true' );

$ss_missing = Service_Smart_Search::find( 'perfumes', [], 'عطر سوفاج ديور', 10 );
sa_test_assert( is_array( $ss_missing ) && empty( $ss_missing ), 'Service_Smart_Search::find never strips s to dump all perfumes for عطر سوفاج ديور' );

$ss_name = Service_Smart_Search::find_by_name_contains( 'ابحث لي عن عطر فهرنهايت الأصلي', 10 );
sa_test_assert( ! empty( $ss_name ), 'Service_Smart_Search::find_by_name_contains matches cleaned compound phrase' );
sa_test_assert( 102 === (int) $ss_name[0]['id'], 'Service_Smart_Search::find_by_name_contains ranks الأصلي match (102) first' );
$ss_ids = array_map( function( $p ) { return (int) $p['id']; }, $ss_name );
sa_test_assert( count( array_keys( array_intersect( $ss_ids, [ 101, 503 ] ) ) ) <= 1, 'Service_Smart_Search::find_by_name_contains deduplicates duplicate SKU products (101 vs 503)' );
sa_test_assert( ! in_array( 502, $ss_ids, true ), 'Description-only room freshener (502) MUST NOT appear in find_by_name_contains results' );

// -----------------------------------------------------------------------------
// Arabic & Unicode Word-Boundary Verification (Phase 1 Fix - 7 Mandatory Cases):
// -----------------------------------------------------------------------------
$cis_blob_method = new ReflectionMethod( 'SA_Category_Intent_Service', 'product_blob_contains_token' );
$cis_blob_method->setAccessible( true );
$ss_blob_method = new ReflectionMethod( 'Service_Smart_Search', 'blob_contains_term' );
$ss_blob_method->setAccessible( true );
$cis_spec_method = new ReflectionMethod( 'SA_Category_Intent_Service', 'find_specific_product_matches' );
$cis_spec_method->setAccessible( true );
$wa_kw_method = new ReflectionMethod( 'SA_WhatsApp_Reply', 'search_catalog_by_keyword' );
$wa_kw_method->setAccessible( true );

// 1. "عطر" must NOT match "معطر" / "عطري" / "تعطير", while matching "عطر" & "العطر"
sa_test_assert( false === $cis_blob_method->invoke( null, 'معطر جو للغرف', 'عطر' ), 'Boundary 1a: product_blob_contains_token rejects "عطر" inside "معطر"' );
sa_test_assert( false === $ss_blob_method->invoke( null, 'معطر جو للغرف', 'عطر' ), 'Boundary 1b: Service_Smart_Search::blob_contains_term rejects "عطر" inside "معطر"' );
sa_test_assert( false === $ss_blob_method->invoke( null, 'عطري مميز تعطير للغرف', 'عطر' ), 'Boundary 1c: rejects "عطر" inside "عطري" and "تعطير"' );
sa_test_assert( true === $cis_blob_method->invoke( null, 'العطر الاصلي للرجال', 'عطر' ), 'Boundary 1d: allows Arabic definite prefix "العطر" for "عطر"' );
sa_test_assert( true === $ss_blob_method->invoke( null, 'عطر، فهرنهايت!', 'عطر' ), 'Boundary 1e: handles Arabic punctuation around "عطر"' );

// 2. "فهرنهايت" matches real Fahrenheit perfume names (101, 102)
sa_test_assert( true === $cis_blob_method->invoke( null, 'عطر ديور فهرنهايت أو دو تواليت', 'فهرنهايت' ), 'Boundary 2a: "فهرنهايت" matches item 101 title' );
sa_test_assert( true === $cis_blob_method->invoke( null, 'عطر فهرنهايت الاصلي للرجال', 'فهرنهايت' ), 'Boundary 2b: "فهرنهايت" matches item 102 title' );

// 3. Item 502 (mentioning "عطر فهرنهايت" only in description) is NEVER returned across all 3 services
$r1_ids = array_map( function( $p ) { return (int) $p['id']; }, (array) ( $r1['products'] ?? [] ) );
$r2_ids = array_map( function( $p ) { return (int) $p['id']; }, (array) ( $r2['products'] ?? [] ) );
$r3_ids = array_map( function( $p ) { return (int) $p['id']; }, (array) ( $r3['products'] ?? [] ) );
sa_test_assert( ! in_array( 502, $r1_ids, true ) && ! in_array( 502, $r2_ids, true ) && ! in_array( 502, $r3_ids, true ), 'Boundary 3a: Q1/Q2/Q3 never include item 502' );

$spec_check = $cis_spec_method->invoke( null, [ 'فهرنهايت' ], 'عطر فهرنهايت', [ 'term_id' => 10, 'slug' => 'perfumes' ], null, [ 'clean_name' => 'عطر فهرنهايت' ] );
$spec_in_ids = array_map( function( $p ) { return (int) $p['id']; }, (array) ( $spec_check['in_stock'] ?? [] ) );
sa_test_assert( ! in_array( 502, $spec_in_ids, true ), 'Boundary 3b: find_specific_product_matches excludes description-only item 502' );

$ss_q1 = Service_Smart_Search::find_by_name_contains( 'اشتي عطر فهرنهايت', 10 );
$ss_q1_ids = array_map( function( $p ) { return (int) $p['id']; }, $ss_q1 );
sa_test_assert( ! in_array( 502, $ss_q1_ids, true ), 'Boundary 3c: find_by_name_contains excludes item 502 for "اشتي عطر فهرنهايت"' );

$wa_q1 = $wa_kw_method->invoke( null, 'اشتي عطر فهرنهايت', [], 5 );
$wa_q1_ids = array_map( function( $p ) { return (int) $p['id']; }, (array) $wa_q1 );
sa_test_assert( ! in_array( 502, $wa_q1_ids, true ), 'Boundary 3d: SA_WhatsApp_Reply::search_catalog_by_keyword excludes item 502' );

// 4. Valid Fahrenheit perfumes (101 & 102) remain intact
sa_test_assert( in_array( 101, $spec_in_ids, true ) && in_array( 102, $spec_in_ids, true ), 'Boundary 4a: find_specific_product_matches retains 101 and 102' );
sa_test_assert( in_array( 101, $ss_q1_ids, true ) && in_array( 102, $ss_q1_ids, true ), 'Boundary 4b: find_by_name_contains retains 101 and 102' );

// 5. Model-number boundaries (S25, S24, 16)
sa_test_assert( true === $ss_blob_method->invoke( null, 'جوال سامسونج جالكسي s25 الترا', 's25' ), 'Boundary 5a: matches standalone S25' );
sa_test_assert( false === $ss_blob_method->invoke( null, 'جوال سامسونج جالكسي s250', 's25' ), 'Boundary 5b: rejects S25 inside S250' );
sa_test_assert( false === $ss_blob_method->invoke( null, 'جوال سامسونج جالكسي s24', 's25' ), 'Boundary 5c: rejects S24 for S25' );
sa_test_assert( false === $ss_blob_method->invoke( null, 'شاحن بقوه 160 واط اصدار 2016', '16' ), 'Boundary 5d: rejects 16 inside 160 or 2016' );

// 6. Bilingual synonym & brand aliases (Samsung, Apple, Fahrenheit)
sa_test_assert( true === $cis_blob_method->invoke( null, 'dior fahrenheit eau de toilette', 'فهرنهايت' ), 'Boundary 6a: فهرنهايت matches Fahrenheit' );
sa_test_assert( true === $cis_blob_method->invoke( null, 'samsung galaxy s25 ultra', 'سامسونج' ), 'Boundary 6b: سامسونج matches Samsung' );
sa_test_assert( true === $cis_blob_method->invoke( null, 'apple fast usb-c charger', 'ابل' ), 'Boundary 6c: ابل matches Apple' );

// 7. Soft modifiers ("الأصلي" / "الجديد") keep 102 ranked ahead of 101 without losing 101
sa_test_assert( 102 === (int) $ss_name[0]['id'] && in_array( 101, $ss_ids, true ), 'Boundary 7: soft modifier الأصلي ranks 102 before 101 without dropping 101' );

$need_s25 = SA_Agent_Core::analyze_need( [ 'message' => 'اشتي جوال سامسونج S25' ] );
sa_test_assert( 'samsung' === $need_s25['specs']['brand'], 'SA_Agent_Core detects samsung brand' );
sa_test_assert( false !== mb_stripos( $need_s25['search_keywords'], 's25', 0, 'UTF-8' ), 'SA_Agent_Core preserves S25 token in search_keywords' );

$need_charger = SA_Agent_Core::analyze_need( [ 'message' => 'أريد شاحن آيفون 16' ] );
sa_test_assert( 'apple' === $need_charger['specs']['brand'], 'SA_Agent_Core detects apple brand for iPhone 16 charger' );
sa_test_assert( false !== mb_stripos( $need_charger['search_keywords'], '16', 0, 'UTF-8' ), 'SA_Agent_Core preserves numeric model token 16' );

echo "\nALL PHASE 1 TESTS PASSED!\n";
