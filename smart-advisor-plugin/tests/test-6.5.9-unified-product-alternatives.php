<?php
/**
 * Verification Suite for Smart Advisor 6.5.9 (WordPress Batch 1):
 * - Separation of 3 product availability states: in_stock / out_of_stock / not_found
 * - Unnamed-category specific product search & automatic real category inference
 * - Strict no-cross-category alternatives (returns verified category only when 0 alternatives exist)
 * - Follow-up sorting & display switching ("أرخص واحد", "الأعلى تقييماً", "الأكثر مبيعاً", "وريني المشابه", "اعرضه كقائمة")
 *   on saved session candidate IDs with live WooCommerce price/stock hydration & TTL expiration
 * - Taxonomy tree Transient caching + invalidation with zero stale price/stock caching
 * - Full backward-compatible JSON contract across WhatsApp Reply, AutoMate Knowledge, and Web Chat Controller
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-6.5.9-unified-product-alternatives.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-6.5.9' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

class SA_Test_WP_Error_659 {
    public $code;
    public $message;
    public $data;
    public function __construct( $code = '', $message = '', $data = '' ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class_alias( 'SA_Test_WP_Error_659', 'WP_Error' );
}

class SA_Test_REST_Request_659 {
    private $params = [];
    private $headers = [];
    private $json = [];
    public function __construct( array $params = [], array $headers = [], array $json = null ) {
        $this->params = $params;
        $this->json   = null === $json ? $params : $json;
        foreach ( $headers as $k => $v ) {
            $this->headers[ strtolower( $k ) ] = $v;
        }
    }
    public function get_param( $key ) {
        return $this->params[ $key ] ?? ( $this->json[ $key ] ?? null );
    }
    public function get_json_params() { return $this->json; }
    public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? ''; }
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
    class_alias( 'SA_Test_REST_Request_659', 'WP_REST_Request' );
}

class SA_Test_REST_Response_659 {
    public $data;
    public $status;
    public $headers = [];
    public function __construct( $data = null, $status = 200 ) {
        $this->data   = $data;
        $this->status = (int) $status;
    }
    public function header( $key, $value ) { $this->headers[ $key ] = (string) $value; }
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function get_headers() { return $this->headers; }
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
    class_alias( 'SA_Test_REST_Response_659', 'WP_REST_Response' );
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_Mock_DateTime_659 {
    private $ts;
    public function __construct( $ts ) { $this->ts = (int) $ts; }
    public function getTimestamp() { return $this->ts; }
}

class SA_Mock_Attribute_659 {
    private $name;
    private $options;
    public function __construct( $name, array $options ) {
        $this->name    = $name;
        $this->options = $options;
    }
    public function get_name() { return $this->name; }
    public function get_options() { return $this->options; }
}

class SA_Mock_Product_659 {
    public $d;
    public function __construct( array $data ) { $this->d = $data; }
    public function get_id() { return (int) $this->d['id']; }
    public function get_name() { return (string) $this->d['name']; }
    public function get_slug() { return (string) ( $this->d['slug'] ?? 'product-' . $this->d['id'] ); }
    public function get_price() { return (string) $this->d['price']; }
    public function get_regular_price() { return (string) ( $this->d['regular_price'] ?? $this->d['price'] ); }
    public function get_price_html() { return $this->d['price'] . ' ريال'; }
    public function get_short_description() { return (string) ( $this->d['short_description'] ?? '' ); }
    public function get_image_id() { return (int) ( $this->d['image_id'] ?? 0 ); }
    public function get_date_created() { return new SA_Mock_DateTime_659( $this->d['date_ts'] ?? 1700000000 ); }
    public function get_sku() { return (string) ( $this->d['sku'] ?? 'SKU-' . $this->d['id'] ); }
    public function get_average_rating() { return (float) ( $this->d['rating'] ?? 4.5 ); }
    public function get_rating_count() { return (int) ( $this->d['rating_count'] ?? 10 ); }
    public function get_type() { return (string) ( $this->d['type'] ?? 'simple' ); }
    public function is_type( $t ) { return $this->get_type() === $t; }
    public function get_children() { return []; }
    public function get_parent_id() { return (int) ( $this->d['parent_id'] ?? 0 ); }
    public function get_stock_status() { return ! empty( $this->d['in_stock'] ) ? 'instock' : 'outofstock'; }
    public function is_visible() { return array_key_exists( 'visible', $this->d ) ? (bool) $this->d['visible'] : true; }
    public function is_purchasable() { return array_key_exists( 'purchasable', $this->d ) ? (bool) $this->d['purchasable'] : true; }
    public function is_in_stock() { return array_key_exists( 'in_stock', $this->d ) ? (bool) $this->d['in_stock'] : true; }
    public function is_on_sale() { return ! empty( $this->d['on_sale'] ); }
    public function get_status() { return (string) ( $this->d['status'] ?? 'publish' ); }
    public function get_attribute( $key ) {
        foreach ( (array) ( $this->d['attributes'] ?? [] ) as $k => $vals ) {
            if ( $k === $key ) {
                return is_array( $vals ) ? implode( ', ', $vals ) : (string) $vals;
            }
        }
        return '';
    }
    public function get_attributes() {
        $objs = [];
        foreach ( (array) ( $this->d['attributes'] ?? [] ) as $k => $vals ) {
            $objs[] = new SA_Mock_Attribute_659( $k, (array) $vals );
        }
        return $objs;
    }
    public function get_category_ids() { return (array) ( $this->d['cat_ids'] ?? [] ); }
    public function get_tags() { return (array) ( $this->d['tags'] ?? [] ); }
}

$sa_test_options    = [];
$sa_test_transients = [];
$sa_test_terms      = [];
$sa_test_products   = [];
$sa_test_post_meta  = [];
$sa_test_term_meta  = [];

function is_wp_error( $thing ) { return $thing instanceof WP_Error || $thing instanceof SA_Test_WP_Error_659; }
function absint( $v ) { return abs( (int) $v ); }
function wp_salt( $scheme = 'auth' ) { return AUTH_KEY . '_' . $scheme; }
function wp_json_encode( $data ) { return json_encode( $data, JSON_UNESCAPED_UNICODE ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_email( $s ) { return trim( (string) $s ); }
function is_email( $s ) { return false !== filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function wp_unslash( $s ) { return $s; }
function esc_url_raw( $u ) { return (string) $u; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function home_url( $path = '/' ) { return 'https://shop.example.test/' . ltrim( (string) $path, '/' ); }
function get_bloginfo( $show = '' ) { return 'متجر التجربة الذكية'; }
function wp_generate_password( $length = 12 ) { return substr( bin2hex( random_bytes( 16 ) ), 0, (int) $length ); }
function add_action( $tag, $cb, $prio = 10 ) {}
function add_filter( $tag, $cb, $prio = 10 ) {}
function register_rest_route( $ns, $route, $args ) {}
function apply_filters( $tag, $val ) { return $val; }
function rest_sanitize_boolean( $val ) { return filter_var( $val, FILTER_VALIDATE_BOOLEAN ); }
function current_time( $type = 'mysql', $gmt = false ) { return gmdate( 'Y-m-d H:i:s' ); }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function get_option( $name, $default = false ) { global $sa_test_options; return $sa_test_options[ $name ] ?? $default; }
function update_option( $name, $val ) { global $sa_test_options; $sa_test_options[ $name ] = $val; return true; }
function get_transient( $key ) { global $sa_test_transients; return $sa_test_transients[ $key ] ?? false; }
function set_transient( $key, $val, $exp = 0 ) { global $sa_test_transients; $sa_test_transients[ $key ] = $val; return true; }
function delete_transient( $key ) { global $sa_test_transients; unset( $sa_test_transients[ $key ] ); return true; }
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
    $id = (int) $id;
    return $id > 0 ? "https://shop.example.test/wp-content/uploads/img-{$id}.jpg" : '';
}
function wc_placeholder_img_src() { return 'https://shop.example.test/placeholder.png'; }
function get_woocommerce_currency() { return 'ر.س'; }
function wc_attribute_label( $name ) {
    $map = [ 'pa_brand' => 'العلامة التجارية', 'pa_color' => 'اللون', 'pa_size' => 'المقاس' ];
    return $map[ $name ] ?? $name;
}
function get_term_meta( $id, $key, $single = false ) {
    global $sa_test_term_meta;
    $v = $sa_test_term_meta[ (int) $id ][ $key ] ?? '';
    return $single ? $v : [ $v ];
}
function get_post_meta( $id, $key, $single = false ) {
    global $sa_test_post_meta;
    $v = $sa_test_post_meta[ (int) $id ][ $key ] ?? '';
    return $single ? $v : [ $v ];
}
function get_permalink( $id ) {
    global $sa_test_products;
    $p = $sa_test_products[ (int) $id ] ?? null;
    return $p ? 'https://shop.example.test/product/' . $p->get_slug() . '/' : '';
}
function get_terms( $args = [] ) {
    global $sa_test_terms;
    if ( 'product_cat' !== ( $args['taxonomy'] ?? 'product_cat' ) ) return [];
    $out = array_values( $sa_test_terms );
    if ( isset( $args['parent'] ) ) {
        $parent = (int) $args['parent'];
        $out = array_values( array_filter( $out, function( $t ) use ( $parent ) { return (int) $t->parent === $parent; } ) );
    }
    if ( 'ids' === ( $args['fields'] ?? '' ) ) {
        return array_map( function( $t ) { return (int) $t->term_id; }, $out );
    }
    return $out;
}
function get_term( $id, $tax = 'product_cat' ) {
    global $sa_test_terms;
    return $sa_test_terms[ (int) $id ] ?? null;
}
function get_term_by( $field, $value, $tax = 'product_cat' ) {
    global $sa_test_terms;
    foreach ( $sa_test_terms as $t ) {
        if ( 'slug' === $field && $t->slug === $value ) return $t;
        if ( 'name' === $field && $t->name === $value ) return $t;
        if ( 'id' === $field && (int) $t->term_id === (int) $value ) return $t;
    }
    return false;
}
function get_term_link( $term, $tax = 'product_cat' ) {
    global $sa_test_terms;
    if ( is_int( $term ) ) $term = $sa_test_terms[ $term ] ?? null;
    if ( ! is_object( $term ) || empty( $term->slug ) ) return new WP_Error( 'invalid_term', 'Invalid term' );
    return 'https://shop.example.test/product-category/' . $term->slug . '/';
}
function get_the_terms( $post_id, $taxonomy ) {
    global $sa_test_products, $sa_test_terms;
    $p = $sa_test_products[ (int) $post_id ] ?? null;
    if ( ! $p || 'product_cat' !== $taxonomy ) return [];
    $res = [];
    foreach ( $p->get_category_ids() as $cid ) {
        if ( isset( $sa_test_terms[ $cid ] ) ) $res[] = $sa_test_terms[ $cid ];
    }
    return $res;
}
function wp_get_post_terms( $post_id, $taxonomy, $args = [] ) {
    $terms = get_the_terms( $post_id, $taxonomy );
    if ( 'ids' === ( $args['fields'] ?? '' ) ) {
        return array_map( function( $t ) { return (int) $t->term_id; }, $terms );
    }
    return $terms;
}
function sa_test_expand_cat_ids_659( array $term_ids, $include_children ) {
    global $sa_test_terms;
    $all = array_map( 'intval', $term_ids );
    if ( ! $include_children ) return $all;
    $added = true;
    while ( $added ) {
        $added = false;
        foreach ( $sa_test_terms as $t ) {
            if ( in_array( (int) $t->parent, $all, true ) && ! in_array( (int) $t->term_id, $all, true ) ) {
                $all[] = (int) $t->term_id;
                $added = true;
            }
        }
    }
    return $all;
}
function get_posts( $args = [] ) {
    global $sa_test_products;
    $allowed_cat_ids = null;
    if ( ! empty( $args['tax_query'] ) && is_array( $args['tax_query'] ) ) {
        $allowed_cat_ids = [];
        foreach ( $args['tax_query'] as $clause ) {
            if ( ! is_array( $clause ) || ( $clause['taxonomy'] ?? '' ) !== 'product_cat' ) continue;
            $tids = sa_test_expand_cat_ids_659( (array) ( $clause['terms'] ?? [] ), ! empty( $clause['include_children'] ) );
            $allowed_cat_ids = array_merge( $allowed_cat_ids, $tids );
        }
    }
    $exclude = array_map( 'intval', (array) ( $args['post__not_in'] ?? [] ) );
    $s_needle = trim( (string) ( $args['s'] ?? '' ) );
    $out = [];
    foreach ( $sa_test_products as $p ) {
        if ( 'publish' !== $p->get_status() ) continue;
        if ( ! empty( $exclude ) && in_array( $p->get_id(), $exclude, true ) ) continue;
        if ( null !== $allowed_cat_ids && ! array_intersect( $allowed_cat_ids, $p->get_category_ids() ) ) continue;
        if ( '' !== $s_needle ) {
            $blob = $p->get_name() . ' ' . $p->get_short_description();
            if ( false === mb_stripos( $blob, $s_needle, 0, 'UTF-8' ) ) continue;
        }
        $out[] = ( 'ids' === ( $args['fields'] ?? '' ) ) ? $p->get_id() : $p;
    }
    return array_slice( $out, 0, (int) ( $args['posts_per_page'] ?? 50 ) );
}
function wc_get_product( $id ) { global $sa_test_products; return $sa_test_products[ (int) $id ] ?? false; }
function wc_get_products( $args = [] ) {
    global $sa_test_products, $sa_test_terms;
    $cat_slugs = (array) ( $args['category'] ?? [] );
    $target_cat_ids = [];
    if ( ! empty( $cat_slugs ) ) {
        foreach ( $sa_test_terms as $t ) {
            if ( in_array( $t->slug, $cat_slugs, true ) ) $target_cat_ids[] = (int) $t->term_id;
        }
        $target_cat_ids = sa_test_expand_cat_ids_659( $target_cat_ids, true );
    }
    $exclude = array_map( 'intval', (array) ( $args['exclude'] ?? [] ) );
    $s_needle = trim( (string) ( $args['s'] ?? '' ) );
    $out = [];
    foreach ( $sa_test_products as $p ) {
        if ( ( $args['status'] ?? 'publish' ) !== $p->get_status() ) continue;
        if ( ! empty( $exclude ) && in_array( $p->get_id(), $exclude, true ) ) continue;
        if ( 'instock' === ( $args['stock_status'] ?? '' ) && ! $p->is_in_stock() ) continue;
        if ( ! empty( $args['on_sale'] ) && ! $p->is_on_sale() ) continue;
        if ( ! empty( $cat_slugs ) && ! array_intersect( $target_cat_ids, $p->get_category_ids() ) ) continue;
        if ( '' !== $s_needle ) {
            $blob = $p->get_name() . ' ' . $p->get_short_description();
            if ( false === mb_stripos( $blob, $s_needle, 0, 'UTF-8' ) ) continue;
        }
        $out[] = ( 'ids' === ( $args['return'] ?? 'objects' ) ) ? $p->get_id() : $p;
    }
    return array_slice( $out, 0, (int) ( $args['limit'] ?? 20 ) );
}

class SA_Mock_WPDB_659 {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $usermeta = 'wp_usermeta';
    public $insert_id = 0;
    public $inbox = [];
    private $next_id = 1;
    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        return [ 'sql' => $sql, 'args' => $args ];
    }
    public function query( $prepared ) {
        global $sa_test_options;
        $sql  = is_array( $prepared ) ? $prepared['sql'] : (string) $prepared;
        $args = is_array( $prepared ) ? $prepared['args'] : [];
        if ( false !== strpos( $sql, "INSERT INTO {$this->options}" ) ) {
            $name = (string) $args[0];
            $sa_test_options[ $name ] = isset( $sa_test_options[ $name ] ) ? (string) ( (int) $sa_test_options[ $name ] + 1 ) : '1';
            return 1;
        }
        if ( false !== strpos( $sql, "INSERT IGNORE INTO {$this->options}" ) ) {
            if ( ! isset( $sa_test_options[ (string) $args[0] ] ) ) $sa_test_options[ (string) $args[0] ] = (string) $args[1];
            return 1;
        }
        if ( false !== strpos( $sql, "INSERT IGNORE INTO {$this->prefix}sa_whatsapp_inbox" ) ) {
            list( $provider, $msg_id, $sender_hash, $owner_token, $status, $now, $now2, $lease ) = $args;
            foreach ( $this->inbox as $r ) {
                if ( $r['provider'] === $provider && $r['message_id'] === $msg_id ) { $this->insert_id = 0; return 0; }
            }
            $id = $this->next_id++;
            $this->inbox[ $id ] = [
                'id' => $id, 'provider' => $provider, 'message_id' => $msg_id, 'sender_hash' => $sender_hash,
                'owner_token' => $owner_token, 'status' => $status, 'response_payload' => null, 'http_status' => 200,
                'created_at' => $now, 'updated_at' => $now2, 'lease_expires_at' => $lease, 'attempt_count' => 1, 'last_error' => null,
            ];
            $this->insert_id = $id;
            return 1;
        }
        if ( false !== strpos( $sql, "UPDATE {$this->prefix}sa_whatsapp_inbox" ) && false !== strpos( $sql, 'response_payload = %s' ) ) {
            list( $status, $payload, $http_status, $now, $id, $owner_token ) = $args;
            if ( ! isset( $this->inbox[ $id ] ) || $this->inbox[ $id ]['owner_token'] !== $owner_token ) return 0;
            $this->inbox[ $id ]['status'] = $status;
            $this->inbox[ $id ]['response_payload'] = $payload;
            $this->inbox[ $id ]['http_status'] = $http_status;
            $this->inbox[ $id ]['owner_token'] = null;
            return 1;
        }
        return 0;
    }
    public function get_row( $prepared, $out = ARRAY_A ) {
        $sql  = is_array( $prepared ) ? $prepared['sql'] : (string) $prepared;
        $args = is_array( $prepared ) ? $prepared['args'] : [];
        if ( false !== strpos( $sql, "FROM {$this->prefix}sa_whatsapp_inbox WHERE provider = %s AND message_id = %s" ) ) {
            foreach ( $this->inbox as $r ) {
                if ( $r['provider'] === $args[0] && $r['message_id'] === $args[1] ) return $r;
            }
        }
        if ( false !== strpos( $sql, "FROM {$this->prefix}sa_whatsapp_inbox WHERE id = %d" ) ) {
            return $this->inbox[ (int) $args[0] ] ?? null;
        }
        return null;
    }
    public function get_var( $prepared ) {
        global $sa_test_options;
        $sql  = is_array( $prepared ) ? $prepared['sql'] : (string) $prepared;
        $args = is_array( $prepared ) ? $prepared['args'] : [];
        if ( false !== strpos( $sql, "FROM {$this->options} WHERE option_name = %s" ) ) {
            return $sa_test_options[ (string) $args[0] ] ?? null;
        }
        return null;
    }
    public function get_results( $prepared, $out = ARRAY_A ) { return []; }
}
$wpdb = new SA_Mock_WPDB_659();

class Service_Conversation_Analyzer {
    public static function sanitize_conversation_state( $state ) { return is_array( $state ) ? $state : []; }
    public static function analyze( $message, $history = [], $known_context = [], $state = [] ) {
        return [ 'action' => 'chitchat', 'reply_text' => 'أهلاً بك! كيف أساعدك؟', 'type' => null, 'known' => [] ];
    }
    public static function recover_type_from_history( $h ) { return null; }
}
class SA_Customer_Service_Settings {
    public static function get_config() {
        return [ 'enabled' => 1, 'skills' => [ 'product_search' => 1, 'offers_discounts' => 1 ], 'store_context' => 'متجر عطور وساعات وأحذية.' ];
    }
}
class SA_WhatsApp_Settings {
    public static function get_config() {
        return [
            'enabled' => 1, 'integration_enabled' => 1, 'knowledge_enabled' => 1,
            'memory_sync_enabled' => 1, 'memory_minutes' => 30, 'max_history' => 8,
            'reply_mode' => 'single_link', 'bot_name' => 'مساعد المتجر',
            'skills' => [ 'offers' => 1, 'greeting' => 1, 'product_search' => 1 ],
            'reply_templates' => [],
        ];
    }
}

require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-whatsapp-inbox.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-category-intent-service.php';
require_once ABSPATH . 'services/class-whatsapp-reply.php';
require_once ABSPATH . 'services/class-automate-integration.php';
require_once ABSPATH . 'core/class-chat-controller.php';

function seed_unified_catalog_659() {
    global $sa_test_terms, $sa_test_products, $sa_test_post_meta, $sa_test_term_meta, $sa_test_transients;
    $sa_test_transients = [];
    SA_Taxonomy_Tree_Resolver::reset_cache();

    $sa_test_terms = [
        // Perfumes branch
        100 => (object) [ 'term_id' => 100, 'name' => 'العطور',       'slug' => 'perfumes',      'parent' => 0,   'count' => 6 ],
        101 => (object) [ 'term_id' => 101, 'name' => 'عطور رجالية', 'slug' => 'mens-perfumes', 'parent' => 100, 'count' => 5 ],
        // Unrelated shoes branch (must NEVER leak into perfume alternatives)
        200 => (object) [ 'term_id' => 200, 'name' => 'الأحذية',       'slug' => 'shoes',         'parent' => 0,   'count' => 2 ],
        // Watches branch whose only item is out of stock (tests empty alternatives strict no-leak rule)
        300 => (object) [ 'term_id' => 300, 'name' => 'ساعات ذكية',  'slug' => 'smart-watches', 'parent' => 0,   'count' => 1 ],
    ];
    $sa_test_term_meta = [
        100 => [ 'thumbnail_id' => 7000 ],
        101 => [ 'thumbnail_id' => 7001 ],
        200 => [ 'thumbnail_id' => 7002 ],
        300 => [ 'thumbnail_id' => 7003 ],
    ];

    $sa_test_products = [
        1001 => new SA_Mock_Product_659( [
            'id' => 1001, 'name' => 'عطر ديور فهرنهايت او دو تواليت', 'slug' => 'dior-fahrenheit',
            'price' => 420, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 8101,
            'rating' => 4.8, 'rating_count' => 25, 'date_ts' => 1700001000,
            'short_description' => 'عطر رجالي كلاسيكي بالجلد والبنفسج',
            'attributes' => [ 'pa_brand' => [ 'Dior' ] ],
        ] ),
        1002 => new SA_Mock_Product_659( [
            'id' => 1002, 'name' => 'عطر كريد أفينتوس 100مل', 'slug' => 'creed-aventus-100ml',
            'price' => 980, 'cat_ids' => [ 100, 101 ], 'in_stock' => false, 'image_id' => 8102,
            'rating' => 4.9, 'rating_count' => 40, 'date_ts' => 1700002000,
            'short_description' => 'عطر رجالي فاخر بنوتات الأناناس والمسك',
            'attributes' => [ 'pa_brand' => [ 'Creed' ] ],
        ] ),
        1003 => new SA_Mock_Product_659( [
            'id' => 1003, 'name' => 'عطر أرماف كلوب دي نوي بديل أفينتوس', 'slug' => 'armaf-club-de-nuit',
            'price' => 165, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 8103,
            'rating' => 4.5, 'rating_count' => 18, 'date_ts' => 1700003000,
            'short_description' => 'عطر رجالي ثابت بفوحان الأناناس والخشب',
        ] ),
        1004 => new SA_Mock_Product_659( [
            'id' => 1004, 'name' => 'عطر شانيل بلو دي شانيل او دو بارفان', 'slug' => 'bleu-de-chanel',
            'price' => 540, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 8104,
            'rating' => 4.95, 'rating_count' => 60, 'date_ts' => 1700004000,
            'short_description' => 'عطر رجالي أنيق يومي وفواح',
            'attributes' => [ 'pa_brand' => [ 'Chanel' ] ],
        ] ),
        1005 => new SA_Mock_Product_659( [
            'id' => 1005, 'name' => 'عطر ديور سوفاج الكسير', 'slug' => 'dior-sauvage-elixir',
            'price' => 620, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 8105,
            'rating' => 4.7, 'rating_count' => 85, 'date_ts' => 1700005000,
            'short_description' => 'عطر رجالي قوي وثابت',
            'attributes' => [ 'pa_brand' => [ 'Dior' ] ],
        ] ),
        2001 => new SA_Mock_Product_659( [
            'id' => 2001, 'name' => 'حذاء رياضي جري خفيف', 'slug' => 'running-shoe-light',
            'price' => 190, 'cat_ids' => [ 200 ], 'in_stock' => true, 'image_id' => 8201,
            'rating' => 4.6, 'rating_count' => 15, 'date_ts' => 1700006000,
        ] ),
        3001 => new SA_Mock_Product_659( [
            'id' => 3001, 'name' => 'ساعة ألترا الذكية 49مم', 'slug' => 'smartwatch-ultra-49',
            'price' => 490, 'cat_ids' => [ 300 ], 'in_stock' => false, 'image_id' => 8301,
        ] ),
    ];
    $sa_test_post_meta = [
        1001 => [ 'total_sales' => 55 ],
        1002 => [ 'total_sales' => 120 ],
        1003 => [ 'total_sales' => 95 ],
        1004 => [ 'total_sales' => 75 ],
        1005 => [ 'total_sales' => 240 ],
        2001 => [ 'total_sales' => 10 ],
    ];
}

$api_key = 'sa_test_secret_659';
$sa_test_options[ SA_WhatsApp_Reply::OPTION_KEY_HASH ] = hash_hmac( 'sha256', $api_key, wp_salt( 'auth' ) );
$results = [];
function sa_assert_659( $name, $cond, $detail = '' ) {
    global $results;
    $results[] = [ 'name' => $name, 'ok' => (bool) $cond, 'detail' => $detail ];
}
function send_wa_659( $sender, $msg, $msg_id ) {
    global $api_key;
    return SA_WhatsApp_Reply::handle( new WP_REST_Request(
        [ 'sender' => $sender, 'message' => $msg, 'message_id' => $msg_id ],
        [ 'X-SA-API-Key' => $api_key ]
    ) );
}

seed_unified_catalog_659();

// 1. in_stock specific product WITH and WITHOUT explicit category word ("اشتي عطر فهرنهايت" & "اشتي فهرنهايت")
$r_in_with_cat = send_wa_659( '967777300001', 'اشتي عطر فهرنهايت', 'u-1a' )->get_data();
$r_in_no_cat   = send_wa_659( '967777300002', 'اشتي فهرنهايت', 'u-1b' )->get_data();
$wc_in         = Core_Chat_Controller::handle( new WP_REST_Request( [ 'message' => 'اشتي فهرنهايت', 'history' => [] ] ) )->get_data();
sa_assert_659(
    '1. in_stock specific product works with or without category name, sets product_availability=in_stock and empty alternatives',
    true === ( $r_in_with_cat['product_found'] ?? null )
    && 'in_stock' === ( $r_in_with_cat['product_availability'] ?? '' )
    && empty( $r_in_with_cat['product_not_found'] )
    && 0 === (int) ( $r_in_with_cat['alternatives_count'] ?? -1 )
    && 1001 === (int) ( $r_in_with_cat['selected_product_id'] ?? 0 )
    && true === ( $r_in_no_cat['product_found'] ?? null )
    && 'in_stock' === ( $r_in_no_cat['product_availability'] ?? '' )
    && 1001 === (int) ( $r_in_no_cat['selected_product_id'] ?? 0 )
    && 'in_stock' === ( $wc_in['product_availability'] ?? '' )
    && empty( $wc_in['category_card'] )
);

// 2. out_of_stock specific product ("اشتي كريد أفينتوس") -> product_found=true, product_availability=out_of_stock, real category card + same-category alternatives
$r_oos = send_wa_659( '967777300003', 'عندكم كريد أفينتوس؟', 'u-2' )->get_data();
$alt_ids_oos = array_map( function( $a ) { return (int) ( $a['id'] ?? 0 ); }, (array) ( $r_oos['alternatives'] ?? [] ) );
sa_assert_659(
    '2. out_of_stock specific product distinguishes product_found=true + out_of_stock + same-category alternatives only',
    true === ( $r_oos['product_found'] ?? null )
    && 'out_of_stock' === ( $r_oos['product_availability'] ?? '' )
    && ! empty( $r_oos['product_not_found'] )
    && 1002 === (int) ( $r_oos['requested_product_id'] ?? 0 )
    && 101 === (int) ( $r_oos['category_id'] ?? 0 )
    && ! empty( $r_oos['category_image'] )
    && 3 === (int) ( $r_oos['alternatives_count'] ?? 0 )
    && ! in_array( 2001, $alt_ids_oos, true )
    && ! empty( $r_oos['alternatives'][0]['alternative_reasons'] )
);

// 3a. not_found specific product -> product_found=false, product_availability=not_found, real category card + same-category alternatives
$r_nf = send_wa_659( '967777300004', 'اشتي عطر جيفنشي جنتلمان', 'u-3a' )->get_data();
$alt_ids_nf = array_map( function( $a ) { return (int) ( $a['id'] ?? 0 ); }, (array) ( $r_nf['alternatives'] ?? [] ) );
sa_assert_659(
    '3a. not_found specific product sets product_found=false + not_found + category_card + same-category alternatives',
    false === ( $r_nf['product_found'] ?? null )
    && 'not_found' === ( $r_nf['product_availability'] ?? '' )
    && ! empty( $r_nf['product_not_found'] )
    && null === ( $r_nf['requested_product_id'] ?? 'bad' )
    && 101 === (int) ( $r_nf['category_id'] ?? 0 )
    && 3 === count( $alt_ids_nf )
    && ! in_array( 2001, $alt_ids_nf, true )
);

// 3b. Empty category strict NO-LEAKAGE: requesting missing smartwatch must return category 300 ONLY (alternatives=[] — NEVER shoes/perfumes!)
$r_noleak = send_wa_659( '967777300005', 'اشتي ساعة ذكية جارمين فينكس', 'u-3b' )->get_data();
sa_assert_659(
    '3b. When matched category has 0 available alternatives, returns verified category only and ZERO unrelated products',
    false === ( $r_noleak['product_found'] ?? null )
    && 'not_found' === ( $r_noleak['product_availability'] ?? '' )
    && 300 === (int) ( $r_noleak['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/smart-watches/' === ( $r_noleak['category_url'] ?? '' )
    && 0 === (int) ( $r_noleak['alternatives_count'] ?? -1 )
    && empty( $r_noleak['products'] )
);

// 4. Multi-turn saved-results follow-ups + live WC price update (NEVER cached prices / NEVER exclude_ids stripping)
$f_cheap = send_wa_659( '967777300004', 'أرخص واحد', 'u-4a' )->get_data();
$f_rated = send_wa_659( '967777300004', 'الأعلى تقييماً', 'u-4b' )->get_data();
$f_sales = send_wa_659( '967777300004', 'الأكثر مبيعاً', 'u-4c' )->get_data();
$f_sim   = send_wa_659( '967777300004', 'وريني المشابه', 'u-4d' )->get_data();
$f_list  = send_wa_659( '967777300004', 'اعرضه كقائمة', 'u-4e' )->get_data();

// Mutate live WC price of 1005 (from 620 -> 99) and re-ask "أرخص واحد" to verify live hydration
$sa_test_products[1005]->d['price'] = 99;
$f_cheap_live = send_wa_659( '967777300004', 'أرخص واحد', 'u-4f' )->get_data();

sa_assert_659(
    '4. Follow-ups sort/switch saved session alternatives accurately and reflect live WC price changes without excluding shown IDs',
    'price_asc' === ( $f_cheap['active_sort'] ?? '' )
    && 1003 === (int) ( $f_cheap['products'][0]['id'] ?? 0 )
    && 'rating_desc' === ( $f_rated['active_sort'] ?? '' )
    && 1004 === (int) ( $f_rated['products'][0]['id'] ?? 0 )
    && 'sales_desc' === ( $f_sales['active_sort'] ?? '' )
    && 1005 === (int) ( $f_sales['products'][0]['id'] ?? 0 )
    && 'relevance' === ( $f_sim['active_sort'] ?? '' )
    && 'compact_list' === ( $f_list['display_mode'] ?? '' )
    && 1005 === (int) ( $f_cheap_live['products'][0]['id'] ?? 0 )
);

// 5. Taxonomy Transient caching + reset_cache() invalidation (static structure cached, available_count === null)
SA_Taxonomy_Tree_Resolver::reset_cache();
$tree1 = SA_Taxonomy_Tree_Resolver::build_tree();
$cached_transient = get_transient( SA_Taxonomy_Tree_Resolver::TRANSIENT_TREE_KEY );
$transient_has_null_stock = false;
if ( is_array( $cached_transient['nodes'][101] ?? null ) ) {
    $transient_has_null_stock = ( null === $cached_transient['nodes'][101]['available_count'] );
}
SA_Taxonomy_Tree_Resolver::reset_cache();
$cleared_transient = get_transient( SA_Taxonomy_Tree_Resolver::TRANSIENT_TREE_KEY );
sa_assert_659(
    '5. Taxonomy tree structure uses WordPress Transient without caching live stock and clears cleanly on reset_cache()',
    is_array( $cached_transient )
    && ! empty( $cached_transient['nodes'] )
    && $transient_has_null_stock
    && false === $cleared_transient
);

// 6. AutoMate Knowledge + Web Chat Controller contract completeness
$kn_res = SA_AutoMate_Integration::knowledge( new WP_REST_Request( [
    'intent' => 'product_search',
    'query'  => 'اشتي عطر كريد أفينتوس',
] ) )->get_data();
$wc_nf = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message' => 'اشتي عطر جيفنشي جنتلمان',
    'history' => [],
] ) )->get_data();
sa_assert_659(
    '6. AutoMate Knowledge and Web Chat Controller expose complete unified Batch 1 contract fields + legacy keys',
    ! empty( $kn_res['ok'] )
    && true === ( $kn_res['product_found'] ?? null )
    && 'out_of_stock' === ( $kn_res['product_availability'] ?? '' )
    && ! empty( $kn_res['alternatives'] )
    && ! empty( $kn_res['sort_options'] )
    && false === ( $wc_nf['product_found'] ?? null )
    && 'not_found' === ( $wc_nf['product_availability'] ?? '' )
    && ! empty( $wc_nf['category_card'] )
    && ! empty( $wc_nf['alternatives'] )
    && ! empty( $wc_nf['products'][0]['product_id'] )
    && 'instock' === ( $wc_nf['products'][0]['stock_status'] ?? '' )
);

// 7. Category link & browse emit visual category_card driven by custom WooCommerce category image (+ ancestor fallback, never placeholder)
$r_cat_link = send_wa_659( '967777300006', 'أرسل رابط تصنيف عطور رجالية', 'u-7a' )->get_data();
$wc_cat_browse = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message' => 'أبي أتصفح العطور',
    'history' => [],
] ) )->get_data();
// Remove child thumbnail and assign custom meta key on another branch to test ancestor inheritance + custom meta resolution
global $sa_test_term_meta;
$sa_test_term_meta[101] = [];
SA_Taxonomy_Tree_Resolver::reset_cache();
$inherited_img = SA_Taxonomy_Tree_Resolver::resolve_term_image( 101, [ 100 ] );
$sa_test_term_meta[200] = [ 'category_image' => 'https://shop.example.test/wp-content/uploads/custom-shoes-banner.jpg' ];
$custom_meta_img = SA_Taxonomy_Tree_Resolver::resolve_term_image( 200, [] );
$sa_test_term_meta[300] = [ 'category_image' => 'https://shop.example.test/placeholder.png' ];
$placeholder_rejected = SA_Taxonomy_Tree_Resolver::resolve_term_image( 300, [] );

sa_assert_659(
    '7. Category link/browse cards emit custom category image, inherit parent image when child lacks one, reject placeholders, and use عرض التصنيف CTA',
    SA_Category_Intent_Service::INTENT_CATEGORY_LINK === ( $r_cat_link['intent'] ?? '' )
    && 'https://shop.example.test/wp-content/uploads/img-7001.jpg' === ( $r_cat_link['category_card']['image'] ?? '' )
    && 'https://shop.example.test/wp-content/uploads/img-7001.jpg' === ( $r_cat_link['category_image'] ?? '' )
    && 'عرض التصنيف' === ( $r_cat_link['category_card']['cta_label'] ?? '' )
    && 'عرض التصنيف' === ( $wc_nf['category_card']['cta_label'] ?? '' )
    && ! empty( $wc_cat_browse['category_card'] )
    && 'https://shop.example.test/wp-content/uploads/img-7000.jpg' === ( $wc_cat_browse['category_card']['image'] ?? '' )
    && 'https://shop.example.test/wp-content/uploads/img-7000.jpg' === $inherited_img
    && 'https://shop.example.test/wp-content/uploads/custom-shoes-banner.jpg' === $custom_meta_img
    && '' === $placeholder_rejected
);

$failed = 0;
foreach ( $results as $r ) {
    echo ( $r['ok'] ? "[PASS] " : "[FAIL] " ) . $r['name'] . "\n";
    if ( ! $r['ok'] ) {
        $failed++;
        if ( '' !== $r['detail'] ) echo "       " . $r['detail'] . "\n";
    }
}
echo "\nSummary: " . ( count( $results ) - $failed ) . "/" . count( $results ) . " passed.\n";
exit( $failed > 0 ? 1 : 0 );
