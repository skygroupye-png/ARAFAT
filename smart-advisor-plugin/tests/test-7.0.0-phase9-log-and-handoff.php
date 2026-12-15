<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 9:
 * Live Production Log Regressions (متجر أفتح يا سمسم), Noise & Call Link Filtering,
 * Ancestor Gender Leakage, Acne vs Anti-Wrinkle Separation, Joined Prefix Splitting,
 * Delivery Address vs Store Location Guard, Deictic Placeholders,
 * Human-Like Phrasing, and One-Time Store-Named Handoff Silence.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase9-log-and-handoff.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MBA_SANDBOX_PATH' ) ) {
    define( 'MBA_SANDBOX_PATH', dirname( __DIR__ ) . '/' );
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
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}

$sa_p9_options    = [];
$sa_p9_transients = [];
$sa_p9_terms      = [];
$sa_p9_term_meta  = [];
$sa_p9_images     = [];
$sa_p9_products   = [];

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
        private $data;
        public function __construct( $code = '', $message = '', $data = [] ) {
            $this->code    = (string) $code;
            $this->message = (string) $message;
            $this->data    = (array) $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message ?: $this->code; }
        public function get_error_data() { return $this->data; }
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
        private $headers = [];
        public function __construct( $data = null, $status = 200, $headers = [] ) {
            $this->data    = $data;
            $this->status  = (int) $status;
            $this->headers = (array) $headers;
        }
        public function header( $k, $v ) { $this->headers[ $k ] = $v; }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
        public function get_headers() { return $this->headers; }
    }
}

class SA_P9_Mock_WPDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $insert_id = 0;
    public $rl_counts = [];
    public $inbox = [];
    private $next_inbox_id = 1;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function query( $sql ) {
        if ( false !== strpos( $sql, 'wp_options' ) && preg_match( "/VALUES\s*\('([^']+)'/u", $sql, $m ) ) {
            $key = $m[1];
            if ( false !== strpos( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
                $this->rl_counts[ $key ] = (int) ( $this->rl_counts[ $key ] ?? 0 ) + 1;
            } elseif ( ! isset( $this->rl_counts[ $key ] ) ) {
                $this->rl_counts[ $key ] = '1';
            }
            return 1;
        }
        return 1;
    }

    public function get_var( $sql ) {
        if ( preg_match( "/option_name = '([^']+)'/u", $sql, $m ) ) {
            return (string) ( $this->rl_counts[ $m[1] ] ?? 1 );
        }
        if ( false !== strpos( $sql, 'SHOW TABLES' ) ) {
            return '';
        }
        return '0';
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        return null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        return [];
    }

    public function insert( $table, $data, $format = null ) {
        $this->insert_id = $this->next_inbox_id++;
        $this->inbox[ $this->insert_id ] = $data;
        return 1;
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        return 1;
    }
}

$wpdb = new SA_P9_Mock_WPDB();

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
    function wp_remote_post( $url, $args = [] ) { return new WP_Error( 'http_request_failed', 'network unavailable in Phase 9 test' ); }
    function home_url( $path = '' ) { return 'https://www.777736225.com' . $path; }
    function rest_url( $path = '' ) { return 'https://www.777736225.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://www.777736225.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = 'name' ) { return 'متجر أفتح يا سمسم'; }
    function get_woocommerce_currency() { return 'YER'; }
    function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, (array) $args ); }
    function apply_filters( $tag, $value ) { return $value; }
    function do_action( $tag, ...$args ) {}
    function get_current_user_id() { return 0; }
    function current_time( $type ) { return gmdate( 'Y-m-d H:i:s' ); }
    function wc_placeholder_img_src( $size = 'woocommerce_thumbnail' ) { return ''; }
    function wc_attribute_label( $name ) { return (string) $name; }
    function get_option( $k, $default = false ) {
        global $sa_p9_options;
        return array_key_exists( $k, $sa_p9_options ) ? $sa_p9_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_p9_options;
        $sa_p9_options[ $k ] = $v;
        return true;
    }
    function delete_option( $k ) {
        global $sa_p9_options;
        unset( $sa_p9_options[ $k ] );
        return true;
    }
    function set_transient( $k, $v, $exp = 0 ) {
        global $sa_p9_transients;
        $sa_p9_transients[ $k ] = $v;
        return true;
    }
    function get_transient( $k ) {
        global $sa_p9_transients;
        return $sa_p9_transients[ $k ] ?? false;
    }
    function delete_transient( $k ) {
        global $sa_p9_transients;
        unset( $sa_p9_transients[ $k ] );
        return true;
    }
    function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
        global $sa_p9_images;
        return $sa_p9_images[ (int) $id ] ?? '';
    }
    function get_term_meta( $term_id, $key = '', $single = false ) {
        global $sa_p9_term_meta;
        if ( '' === $key ) return $sa_p9_term_meta[ (int) $term_id ] ?? [];
        return $sa_p9_term_meta[ (int) $term_id ][ $key ] ?? ( $single ? '' : [] );
    }
    function get_terms( $args = [] ) {
        global $sa_p9_terms;
        return array_values( $sa_p9_terms );
    }
    function get_term( $term_id, $taxonomy = '' ) {
        global $sa_p9_terms;
        return $sa_p9_terms[ (int) $term_id ] ?? null;
    }
    function get_term_link( $term, $taxonomy = 'product_cat' ) {
        global $sa_p9_terms;
        $obj = is_object( $term ) ? $term : ( $sa_p9_terms[ (int) $term ] ?? null );
        if ( ! $obj || empty( $obj->slug ) ) return new WP_Error( 'invalid_term', 'Invalid term' );
        return 'https://www.777736225.com/product-category/' . $obj->slug . '/';
    }
    function get_the_terms( $post_id, $taxonomy ) {
        global $sa_p9_products, $sa_p9_terms;
        $p = $sa_p9_products[ (int) $post_id ] ?? null;
        if ( ! $p || 'product_cat' !== $taxonomy ) return [];
        $out = [];
        foreach ( $p->get_category_ids() as $cid ) {
            if ( isset( $sa_p9_terms[ $cid ] ) ) $out[] = $sa_p9_terms[ $cid ];
        }
        return $out;
    }
    function wp_get_post_terms( $post_id, $taxonomy = 'post_tag', $args = [] ) {
        global $sa_p9_products;
        $p = $sa_p9_products[ (int) $post_id ] ?? null;
        if ( ! $p ) return [];
        $tags = $p->get_mock_tags();
        if ( isset( $args['fields'] ) && 'names' === $args['fields'] ) return $tags;
        return array_map( function( $t ) { return (object) [ 'name' => $t ]; }, $tags );
    }
    function get_post_meta( $post_id, $key = '', $single = false ) { return $single ? '' : []; }
    function get_permalink( $id ) {
        global $sa_p9_products;
        $p = $sa_p9_products[ (int) $id ] ?? null;
        return $p ? 'https://www.777736225.com/product/' . $p->get_slug() . '/' : 'https://www.777736225.com/product/p-' . absint( $id ) . '/';
    }
    function get_posts( $args = [] ) {
        global $sa_p9_products, $sa_p9_terms;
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
                            foreach ( $sa_p9_terms as $tid => $term ) {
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
        foreach ( $sa_p9_products as $p ) {
            $pid = $p->get_id();
            if ( in_array( $pid, $exclude, true ) ) continue;
            if ( ! empty( $tax_ids ) && empty( array_intersect( $tax_ids, $p->get_category_ids() ) ) ) continue;
            if ( '' !== $s ) {
                $blob = mb_strtolower( $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' . implode( ' ', $p->get_mock_tags() ), 'UTF-8' );
                if ( false === mb_stripos( $blob, $s, 0, 'UTF-8' ) ) continue;
            }
            $out[] = $pid;
            if ( count( $out ) >= $limit ) break;
        }
        return $out;
    }
    function wc_get_product( $id ) {
        global $sa_p9_products;
        return $sa_p9_products[ (int) $id ] ?? null;
    }
    function wc_get_products( $args = [] ) {
        global $sa_p9_products;
        $s       = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $limit   = (int) ( $args['limit'] ?? 50 );
        $stock_f = (string) ( $args['stock_status'] ?? '' );
        $out     = [];
        foreach ( $sa_p9_products as $p ) {
            if ( 'instock' === $stock_f && ! $p->is_in_stock() ) continue;
            if ( '' !== $s ) {
                $blob = mb_strtolower( $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() . ' ' . implode( ' ', $p->get_mock_tags() ), 'UTF-8' );
                if ( false === mb_stripos( $blob, $s, 0, 'UTF-8' ) ) continue;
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

class SA_P9_Mock_Product {
    private $id, $name, $slug, $price, $cat_ids, $short_desc, $desc, $image_id, $stock, $tags, $rating, $sales;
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
        $this->sales      = (int) ( $opts['sales'] ?? 25 );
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
    public function get_price_html() { return $this->price . ' YER'; }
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

// Seed realistic catalog mirroring live production failure cases from متجر أفتح يا سمسم
$sa_p9_terms = [
    // Perfumes tree: neutral parent + gendered child whose leaf name doesn't contain gender!
    100 => (object) [ 'term_id' => 100, 'name' => 'عطور', 'slug' => 'perfumes', 'parent' => 0, 'count' => 4 ],
    101 => (object) [ 'term_id' => 101, 'name' => 'عطور رجالية', 'slug' => 'mens-perfumes', 'parent' => 100, 'count' => 2 ],
    102 => (object) [ 'term_id' => 102, 'name' => 'عطر الياسمين', 'slug' => 'jasmine-men', 'parent' => 101, 'count' => 1 ],
    // Skincare tree: acne vs anti-wrinkle
    200 => (object) [ 'term_id' => 200, 'name' => 'العناية بالبشرة', 'slug' => 'skincare', 'parent' => 0, 'count' => 3 ],
    201 => (object) [ 'term_id' => 201, 'name' => 'مكافحة التجاعيد والشيخوخة', 'slug' => 'anti-wrinkle', 'parent' => 200, 'count' => 1 ],
    202 => (object) [ 'term_id' => 202, 'name' => 'علاج حب الشباب', 'slug' => 'acne-care', 'parent' => 200, 'count' => 1 ],
    // Bedding & Home supplies
    300 => (object) [ 'term_id' => 300, 'name' => 'مفروشات', 'slug' => 'bedding', 'parent' => 0, 'count' => 2 ],
    301 => (object) [ 'term_id' => 301, 'name' => 'لحافات', 'slug' => 'quilts', 'parent' => 300, 'count' => 1 ],
    400 => (object) [ 'term_id' => 400, 'name' => 'مستلزمات منزلية', 'slug' => 'home-supplies', 'parent' => 0, 'count' => 1 ],
];

$sa_p9_products = [
    1001 => new SA_P9_Mock_Product( 1001, 'عطر ملكي فخم 100مل', 'royal-perfume', 15000, [ 100 ], [ 'tags' => [ 'عطر', 'عطور' ] ] ),
    1002 => new SA_P9_Mock_Product( 1002, 'عطر رجالي الياسمين الأزرق', 'jasmine-men-p', 12000, [ 102 ], [ 'tags' => [ 'عطر', 'رجالي' ] ] ),
    2001 => new SA_P9_Mock_Product( 2001, 'كريم كولاجين لمكافحة التجاعيد والشيخوخة', 'anti-wrinkle-cream', 9500, [ 201 ], [
        'short_desc' => 'كريم لشد البشرة ومقاومة التجاعيد وعلامات التقدم بالسن',
        'tags'       => [ 'تجاعيد', 'شيخوخة' ],
    ] ),
    2002 => new SA_P9_Mock_Product( 2002, 'جل طبيعي لعلاج حب الشباب والبثور', 'acne-gel', 6500, [ 202 ], [
        'short_desc' => 'جل مخصص لتنقية المسام وعلاج حبوب الوجه',
        'tags'       => [ 'حب الشباب', 'حبوب' ],
    ] ),
    3001 => new SA_P9_Mock_Product( 3001, 'لحاف قطن فاخر فرو ناعم نفرين', 'fur-quilt', 24000, [ 301 ], [
        'short_desc' => 'لحاف شتوي بفرو ناعم ومريح',
        'tags'       => [ 'لحاف', 'فرو' ],
    ] ),
    4001 => new SA_P9_Mock_Product( 4001, 'طقم منظمات مستلزمات منزلية للمطبخ والحمام', 'home-org', 4500, [ 400 ], [
        'short_desc' => 'مستلزمات منزلية عملية لترتيب البيت',
        'tags'       => [ 'مستلزمات', 'منزلية' ],
    ] ),
];

$api_key_plain = 'sa-p9-test-api-key-0001';
$sa_p9_options['sa_whatsapp_api_key_hash'] = hash_hmac( 'sha256', $api_key_plain, AUTH_KEY );
$sa_p9_options['sa_whatsapp_settings'] = [
    'enabled'              => 1,
    'reply_mode'           => 'multi_link',
    'memory_minutes'       => 30,
    'max_history'          => 6,
    'skills'               => [ 'product_search' => 1, 'offers' => 1, 'greeting' => 1 ],
    'automate_enabled'     => 1,
    'send_product_cards'   => 1,
];
$sa_p9_options['sa_settings'] = [
    'enabled'              => 1,
    'display_to_guests'    => 1,
    'display_to_logged_in' => 1,
    'max_products'         => 3,
];
$sa_p9_options['sa_customer_service_settings'] = [
    'enabled'       => 1,
    'store_address' => 'صنعاء - شارع الزبيري',
    'store_hours'   => 'السبت - الخميس 10 صباحاً إلى 11 مساءً',
    'skills'        => [ 'product_search' => 1, 'offers_discounts' => 1, 'greeting' => 1 ],
];

require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-customer-service-settings.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'core/class-security.php';
require_once ABSPATH . 'core/class-gemini.php';
require_once ABSPATH . 'core/class-diagnostic-logger.php';
require_once ABSPATH . 'services/class-conversation-analyzer.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-unified-product-search.php';
require_once ABSPATH . 'services/class-category-intent-service.php';
require_once ABSPATH . 'services/class-customer-service-composer.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-whatsapp-inbox.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-reply.php';

$cfg = SA_WhatsApp_Settings::get_config();

// Helper to invoke SA_WhatsApp_Reply::handle() cleanly
function sa_p9_call_reply( $sender, $message, $msg_id = '' ) {
    global $api_key_plain;
    $req = new WP_REST_Request();
    $req->set_header( 'X-SA-API-Key', $api_key_plain );
    $req->set_param( 'sender', $sender );
    $req->set_param( 'message', $message );
    if ( '' !== $msg_id ) {
        $req->set_param( 'message_id', $msg_id );
    }
    $perm = SA_WhatsApp_Reply::permission( $req );
    sa_test_assert( true === $perm, 'Permission accepted for request: ' . $message );
    $resp = SA_WhatsApp_Reply::handle( $req );
    return $resp->get_data();
}

// -----------------------------------------------------------------------------
// 1) Ancestor Gender Inheritance Guard («اشتي عطر» vs gendered child leaf)
// -----------------------------------------------------------------------------
$res_perfume = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( 'اشتي عطر' );
sa_test_assert( ! empty( $res_perfume['term'] ) && 'عطور' === ( $res_perfume['term']['name'] ?? '' ), 'Un-gendered query "اشتي عطر" stays on neutral parent عطور instead of inheriting gendered child' );

$res_perfume_m = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( 'اشتي عطر رجالي', [], 'رجالي' );
sa_test_assert( ! empty( $res_perfume_m['term'] ) && false !== mb_strpos( (string) ( $res_perfume_m['term']['category_path'] ?? '' ), 'عطور رجالية', 0, 'UTF-8' ), 'Explicit "رجالي" query resolves inside عطور رجالية' );

// -----------------------------------------------------------------------------
// 2) Acne vs Anti-Wrinkle Separation («كريم لحب الشباب» MUST NEVER return anti-wrinkle!)
// -----------------------------------------------------------------------------
$res_acne = SA_Unified_Product_Search::search( 'كريم لحب الشباب', [], $cfg );
sa_test_assert( ! empty( $res_acne['products'] ), 'Acne query finds real acne treatment gel' );
foreach ( $res_acne['products'] as $p ) {
    sa_test_assert( 2001 !== (int) $p['id'] && false === mb_stripos( $p['name'], 'التجاعيد', 0, 'UTF-8' ), 'Acne query strictly excludes anti-wrinkle cream (' . $p['name'] . ')' );
}
sa_test_assert( 'مكافحة التجاعيد والشيخوخة' !== ( $res_acne['category_card']['title'] ?? '' ), 'Acne query never picks anti-wrinkle subcategory card' );

// -----------------------------------------------------------------------------
// 3) Joined Arabic Prefix Splitting («تبيعومستلزمات») & «هيه فروا الحاف» Bedding
// -----------------------------------------------------------------------------
$norm_joined = SA_Taxonomy_Tree_Resolver::normalize_ar( 'تبيعومستلزمات منزلية' );
sa_test_assert( 'تبيعو مستلزمات منزليه' === $norm_joined, 'split_joined_prefixes separates تبيعو + مستلزمات cleanly' );

$res_quilt = SA_Category_Intent_Service::process_turn( 'هيه فروا الحاف', [], $cfg );
sa_test_assert( is_array( $res_quilt ) && ! empty( $res_quilt['handled'] ) && 'bedding' === ( $res_quilt['active_context']['domain'] ?? '' ), '"هيه فروا الحاف" maps cleanly to bedding quilts domain' );

// -----------------------------------------------------------------------------
// 4) Extended Greetings («السلام عليكم ورحمه الله وبركاته», «الوو») & Leading Greeting Strip
// -----------------------------------------------------------------------------
$greet_only = SA_Category_Intent_Service::process_turn( 'السلام عليكم ورحمة الله وبركاته', [], $cfg );
sa_test_assert( null === $greet_only, 'Pure extended greeting defers cleanly to greeting/chitchat flow (never treated as product name)' );

$aloo_only = SA_Category_Intent_Service::process_turn( 'الوو', [], $cfg );
sa_test_assert( null === $aloo_only, 'Colloquial "الوو" defers cleanly to greeting flow' );

$greet_plus_product = SA_Category_Intent_Service::process_turn( "السلام عليكم ورحمة الله وبركاته\nأشتي عطر", [], $cfg );
sa_test_assert( is_array( $greet_plus_product ) && ! empty( $greet_plus_product['handled'] ) && 'عطور' === ( $greet_plus_product['category_name'] ?? '' ), 'Greeting + product request strips greeting and resolves عطور' );

// -----------------------------------------------------------------------------
// 5) Delivery Address vs Store Location & External Sites
// -----------------------------------------------------------------------------
sa_test_assert( false === SA_Customer_Service_Composer::is_service_turn( 'على هذا العنوان' ), 'Delivery confirmation "على هذا العنوان" does NOT falsely trigger store-location FAQ' );
sa_test_assert( false === SA_Customer_Service_Composer::is_service_turn( 'الموقع . شارع ثمانية حزيز' ), 'Customer street "الموقع . شارع ثمانية حزيز" does NOT trigger store-location FAQ' );
sa_test_assert( false === SA_Customer_Service_Composer::is_service_turn( 'الموقع الرسمي' ), '"الموقع الرسمي" does NOT trigger store-location FAQ' );
sa_test_assert( true === SA_Customer_Service_Composer::is_service_turn( 'موقعكم فين' ), 'Genuine store location question "موقعكم فين" still triggers store-location service' );

// -----------------------------------------------------------------------------
// 6) Noise Filtering in SA_WhatsApp_Reply: Meta Test, Call Links, Bank SMS, Deictic Photo
// -----------------------------------------------------------------------------
$d_meta = sa_p9_call_reply( '967770001001', 'Welcome and congratulations!! This message demonstrates your ability to send a WhatsApp message notification from the WhatsApp Business Platform API.', 'wamid.p9.meta1' );
sa_test_assert( ! empty( $d_meta['skip_reply'] ) && 'IGNORED_SYSTEM_NOISE' === ( $d_meta['intent'] ?? '' ), 'Meta Cloud API test message is silently ignored (skip_reply=true)' );

$d_call = sa_p9_call_reply( '967770001002', '🔗 مكالمة صوتية عبر واتساب | https://call.whatsapp.com/voice/abc123', 'wamid.p9.call1' );
sa_test_assert( ! empty( $d_call['skip_reply'] ) && '' === ( $d_call['reply'] ?? '' ), 'Standalone WhatsApp call link is silently ignored' );

$d_bank = sa_p9_call_reply( '967770001003', 'تم خصم مبلغ 5000 ريال مقابل تغذية بطاقة ***4567 رصيدك 12000', 'wamid.p9.bank1' );
sa_test_assert( ! empty( $d_bank['skip_reply'] ) && 'IGNORED_SYSTEM_NOISE' === ( $d_bank['intent'] ?? '' ), 'Bank card deduction SMS is silently ignored' );

$d_call_with_text = sa_p9_call_reply( '967770001004', '🔗 مكالمة فيديو عبر واتساب | https://call.whatsapp.com/video/xyz | اشتي عطر', 'wamid.p9.call2' );
sa_test_assert( empty( $d_call_with_text['skip_reply'] ) && 'عطور' === ( $d_call_with_text['category_name'] ?? '' ), 'Call log prefix stripped when real product inquiry "اشتي عطر" follows' );

$d_deictic = sa_p9_call_reply( '967770001005', '📷 عندك مثل هذا', 'wamid.p9.deic1' );
sa_test_assert( 'CLARIFICATION' === ( $d_deictic['intent'] ?? '' ) && false === mb_strpos( $d_deictic['reply'], 'غير متوفر', 0, 'UTF-8' ), '"📷 عندك مثل هذا" asks naturally for product name without claiming unavailable' );

// -----------------------------------------------------------------------------
// 7) Remittance Notice -> One-Time Store-Named Handoff + Silence Afterward
// -----------------------------------------------------------------------------
$sender_remit = '967770002001';
$d_remit = sa_p9_call_reply( $sender_remit, 'أودع/لحسابك رسلت الفلوس بس ناقصه', 'wamid.p9.rem1' );
sa_test_assert( 'REMITTANCE_HANDOFF' === ( $d_remit['intent'] ?? '' ) && ! empty( $d_remit['handoff_triggered'] ), 'Bank remittance triggers REMITTANCE_HANDOFF once' );
sa_test_assert( false !== mb_strpos( $d_remit['reply'], 'فريق متجر أفتح يا سمسم', 0, 'UTF-8' ), 'Remittance handoff mentions dynamic store team name فريق متجر أفتح يا سمسم' );

$d_remit_next = sa_p9_call_reply( $sender_remit, 'منتظر ردك', 'wamid.p9.rem2' );
sa_test_assert( ! empty( $d_remit_next['skip_reply'] ) && '' === ( $d_remit_next['reply'] ?? '' ) && 'HANDOFF_PAUSED_SILENT' === ( $d_remit_next['intent'] ?? '' ), 'Follow-up after remittance handoff stays completely silent' );

// -----------------------------------------------------------------------------
// 8) Screenshot Bug Flow: Unfound Product («معاكم يدات اتاري قديم») -> ONE Human Handoff, ZERO Repeat Replies
// -----------------------------------------------------------------------------
$sender_atari = '967770003001';
$d_greet = sa_p9_call_reply( $sender_atari, 'الوو', 'wamid.p9.s1' );
sa_test_assert( empty( $d_greet['skip_reply'] ) && ! empty( $d_greet['reply'] ) && empty( $d_greet['handoff_triggered'] ), 'Initial greeting "الوو" receives warm response without locking conversation' );

$d_atari = sa_p9_call_reply( $sender_atari, 'معاكم يدات اتاري قديم', 'wamid.p9.s2' );
sa_test_assert( empty( $d_atari['skip_reply'] ) && ! empty( $d_atari['handoff_triggered'] ), 'Missing item "معاكم يدات اتاري قديم" triggers human handoff exactly once' );
sa_test_assert( false !== mb_strpos( $d_atari['reply'], 'فريق متجر أفتح يا سمسم', 0, 'UTF-8' ), 'Handoff reply uses warm human phrasing naming فريق متجر أفتح يا سمسم' );
sa_test_assert( false === mb_strpos( $d_atari['reply'], 'عذراً، لم نعثر على «معاكم', 0, 'UTF-8' ), 'Handoff reply does NOT echo robotic raw greeting prefix like معاكم' );

$d_follow1 = sa_p9_call_reply( $sender_atari, 'لا تسطيع الان الرد', 'wamid.p9.s3' );
sa_test_assert( ! empty( $d_follow1['skip_reply'] ) && '' === ( $d_follow1['reply'] ?? '' ) && 'HANDOFF_PAUSED_SILENT' === ( $d_follow1['intent'] ?? '' ), 'Follow-up "لا تسطيع الان الرد" stays completely silent (no second reply!)' );

$d_follow2 = sa_p9_call_reply( $sender_atari, 'من فين يمك احصل', 'wamid.p9.s4' );
sa_test_assert( ! empty( $d_follow2['skip_reply'] ) && '' === ( $d_follow2['reply'] ?? '' ), 'Follow-up "من فين يمك احصل" stays completely silent' );

$d_follow3 = sa_p9_call_reply( $sender_atari, 'يا غالي', 'wamid.p9.s5' );
sa_test_assert( ! empty( $d_follow3['skip_reply'] ) && '' === ( $d_follow3['reply'] ?? '' ), 'Follow-up "يا غالي" stays completely silent' );

echo "\nALL PHASE 9 TESTS PASSED!\n";
