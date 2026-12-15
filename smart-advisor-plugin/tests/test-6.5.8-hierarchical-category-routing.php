<?php
/**
 * Verification Suite for Smart Advisor 6.5.8:
 * Hierarchical WooCommerce Category Routing System (Parent -> Child -> Specialized Sub-Category),
 * Arabic/English Morphology & Synonyms, Parent->Child Context Narrowing across WhatsApp & Web Chat,
 * Ambiguous Overlapping Category Clarification, Priority 4 Direct Product Fallback,
 * Dynamic Categories Without Code Edits, No Invented Links, and Anti-Duplication.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-6.5.8-hierarchical-category-routing.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'test-auth-key-smart-advisor-6.5.8' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

class SA_Test_WP_Error_658 {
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
    class_alias( 'SA_Test_WP_Error_658', 'WP_Error' );
}

class SA_Test_REST_Request_658 {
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
    class_alias( 'SA_Test_REST_Request_658', 'WP_REST_Request' );
}

class SA_Test_REST_Response_658 {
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
    class_alias( 'SA_Test_REST_Response_658', 'WP_REST_Response' );
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_Mock_DateTime_658 {
    private $ts;
    public function __construct( $ts ) { $this->ts = (int) $ts; }
    public function getTimestamp() { return $this->ts; }
}

class SA_Mock_Attribute_658 {
    private $name;
    private $options;
    public function __construct( $name, array $options ) {
        $this->name    = $name;
        $this->options = $options;
    }
    public function get_name() { return $this->name; }
    public function get_options() { return $this->options; }
}

class SA_Mock_Product_658 {
    private $d;
    public function __construct( array $data ) { $this->d = $data; }
    public function get_id() { return (int) $this->d['id']; }
    public function get_name() { return (string) $this->d['name']; }
    public function get_slug() { return (string) ( $this->d['slug'] ?? 'product-' . $this->d['id'] ); }
    public function get_price() { return (string) $this->d['price']; }
    public function get_regular_price() { return (string) ( $this->d['regular_price'] ?? $this->d['price'] ); }
    public function get_price_html() { return $this->d['price'] . ' ريال'; }
    public function get_short_description() { return (string) ( $this->d['short_description'] ?? '' ); }
    public function get_image_id() { return (int) ( $this->d['image_id'] ?? 0 ); }
    public function get_date_created() { return new SA_Mock_DateTime_658( $this->d['date_ts'] ?? 1700000000 ); }
    public function get_sku() { return (string) ( $this->d['sku'] ?? 'SKU-' . $this->d['id'] ); }
    public function get_average_rating() { return (float) ( $this->d['rating'] ?? 4.7 ); }
    public function get_rating_count() { return (int) ( $this->d['rating_count'] ?? 12 ); }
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
            $objs[] = new SA_Mock_Attribute_658( $k, (array) $vals );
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

function is_wp_error( $thing ) { return $thing instanceof WP_Error || $thing instanceof SA_Test_WP_Error_658; }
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
function get_bloginfo( $show = '' ) { return 'متجر المفروشات والأحذية'; }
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
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
    $id = (int) $id;
    return $id > 0 ? "https://shop.example.test/wp-content/uploads/img-{$id}.jpg" : '';
}
function wc_placeholder_img_src() { return 'https://shop.example.test/placeholder.png'; }
function get_woocommerce_currency() { return 'ر.س'; }
function wc_attribute_label( $name ) {
    $map = [ 'pa_color' => 'اللون', 'pa_size' => 'المقاس', 'pa_brand' => 'العلامة التجارية', 'color' => 'اللون', 'size' => 'المقاس' ];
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
function sa_test_expand_cat_ids_658( array $term_ids, $include_children ) {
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
            $tids = sa_test_expand_cat_ids_658( (array) ( $clause['terms'] ?? [] ), ! empty( $clause['include_children'] ) );
            $allowed_cat_ids = array_merge( $allowed_cat_ids, $tids );
        }
    }
    $s_needle = trim( (string) ( $args['s'] ?? '' ) );
    $out = [];
    foreach ( $sa_test_products as $p ) {
        if ( 'publish' !== $p->get_status() ) continue;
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
        $target_cat_ids = sa_test_expand_cat_ids_658( $target_cat_ids, true );
    }
    $s_needle = trim( (string) ( $args['s'] ?? '' ) );
    $out = [];
    foreach ( $sa_test_products as $p ) {
        if ( ( $args['status'] ?? 'publish' ) !== $p->get_status() ) continue;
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

class SA_Mock_WPDB_658 {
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
$wpdb = new SA_Mock_WPDB_658();

class Service_Conversation_Analyzer {
    public static function sanitize_conversation_state( $state ) { return is_array( $state ) ? $state : []; }
    public static function analyze( $message, $history = [], $known_context = [], $state = [] ) {
        return [ 'action' => 'chitchat', 'reply_text' => 'أهلاً بك! كيف أساعدك؟', 'type' => null, 'known' => [] ];
    }
    public static function recover_type_from_history( $h ) { return null; }
}
class SA_Customer_Service_Settings {
    public static function get_config() {
        return [ 'enabled' => 1, 'skills' => [ 'product_search' => 1, 'offers_discounts' => 1 ], 'store_context' => 'متجر شامل للمفروشات والأحذية.' ];
    }
}
class SA_WhatsApp_Settings {
    public static function get_config() {
        return [
            'enabled' => 1, 'integration_enabled' => 1, 'knowledge_enabled' => 1,
            'memory_sync_enabled' => 1, 'memory_minutes' => 30, 'max_history' => 6,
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

function seed_hierarchical_catalog( $include_specialized_medical_pillow = true ) {
    global $sa_test_terms, $sa_test_products;
    SA_Taxonomy_Tree_Resolver::reset_cache();
    $sa_test_terms = [
        // Bedding hierarchy: المفروشات (60) -> المخدات (61), شراشف (63), ألحفة (64)
        60 => (object) [ 'term_id' => 60, 'name' => 'المفروشات',     'slug' => 'bedding',         'parent' => 0,  'count' => 8 ],
        61 => (object) [ 'term_id' => 61, 'name' => 'المخدات',       'slug' => 'pillows',         'parent' => 60, 'count' => 4 ],
        63 => (object) [ 'term_id' => 63, 'name' => 'شراشف',         'slug' => 'sheets',          'parent' => 60, 'count' => 2 ],
        64 => (object) [ 'term_id' => 64, 'name' => 'ألحفة',         'slug' => 'quilts',          'parent' => 60, 'count' => 2 ],
        // Shoes hierarchy: أحذية (10) -> أحذية رياضية (13) & أحذية رجالية (11)
        10 => (object) [ 'term_id' => 10, 'name' => 'أحذية',         'slug' => 'shoes',           'parent' => 0,  'count' => 4 ],
        11 => (object) [ 'term_id' => 11, 'name' => 'أحذية رجالية',  'slug' => 'mens-shoes',      'parent' => 10, 'count' => 2 ],
        13 => (object) [ 'term_id' => 13, 'name' => 'أحذية رياضية',  'slug' => 'sport-shoes',     'parent' => 10, 'count' => 2 ],
        // Overlapping travel accessories vs bedding travel cushions (disambiguation test)
        70 => (object) [ 'term_id' => 70, 'name' => 'السفر',         'slug' => 'travel',          'parent' => 0,  'count' => 2 ],
        71 => (object) [ 'term_id' => 71, 'name' => 'مستلزمات السفر','slug' => 'travel-gear',     'parent' => 70, 'count' => 2 ],
        72 => (object) [ 'term_id' => 72, 'name' => 'حقائب السفر',   'slug' => 'travel-bags',     'parent' => 70, 'count' => 2 ],
    ];
    if ( $include_specialized_medical_pillow ) {
        $sa_test_terms[62] = (object) [ 'term_id' => 62, 'name' => 'مخدات طبية', 'slug' => 'medical-pillows', 'parent' => 61, 'count' => 2 ];
    }

    $sa_test_products = [
        601 => new SA_Mock_Product_658( [
            'id' => 601, 'name' => 'مخدة طبية ميموري فوم للرقبة', 'slug' => 'medical-memory-pillow',
            'price' => 145, 'cat_ids' => $include_specialized_medical_pillow ? [ 60, 61, 62 ] : [ 60, 61 ],
            'in_stock' => true, 'short_description' => 'مخدة طبية مريحة لدعم الرقبة والفقرات',
        ] ),
        602 => new SA_Mock_Product_658( [
            'id' => 602, 'name' => 'مخدة فندقية قطن ناعمة', 'slug' => 'hotel-cotton-pillow',
            'price' => 95, 'cat_ids' => [ 60, 61 ],
            'in_stock' => true, 'short_description' => 'مخدة فندقية فاخرة من القطن الطبيعي',
        ] ),
        631 => new SA_Mock_Product_658( [
            'id' => 631, 'name' => 'شرشف سرير مطاط قطني نفرين', 'slug' => 'cotton-bedsheet',
            'price' => 120, 'cat_ids' => [ 60, 63 ],
            'in_stock' => true, 'short_description' => 'طقم شرشف وملايات قطن 100%',
        ] ),
        641 => new SA_Mock_Product_658( [
            'id' => 641, 'name' => 'طقم لحاف فندقي صيفي', 'slug' => 'summer-quilt',
            'price' => 280, 'cat_ids' => [ 60, 64 ],
            'in_stock' => true, 'short_description' => 'لحاف فندقي مريح',
        ] ),
        131 => new SA_Mock_Product_658( [
            'id' => 131, 'name' => 'حذاء رياضي كوتشي للجري', 'slug' => 'running-sneaker',
            'price' => 210, 'cat_ids' => [ 10, 13 ],
            'in_stock' => true, 'short_description' => 'كوتشي خفيف مريح للمشي والرياضة',
        ] ),
        711 => new SA_Mock_Product_658( [
            'id' => 711, 'name' => 'منظم جوازات وملحقات السفر', 'slug' => 'travel-organizer',
            'price' => 65, 'cat_ids' => [ 70, 71 ], 'in_stock' => true,
        ] ),
        721 => new SA_Mock_Product_658( [
            'id' => 721, 'name' => 'حقيبة سفر ترولي 24 بوصة', 'slug' => 'travel-trolley-24',
            'price' => 350, 'cat_ids' => [ 70, 72 ], 'in_stock' => true,
        ] ),
    ];
}

$api_key = 'sa_test_secret_658';
$sa_test_options[ SA_WhatsApp_Reply::OPTION_KEY_HASH ] = hash_hmac( 'sha256', $api_key, wp_salt( 'auth' ) );
$results = [];
function sa_assert_658( $name, $cond, $detail = '' ) {
    global $results;
    $results[] = [ 'name' => $name, 'ok' => (bool) $cond, 'detail' => $detail ];
}
function send_wa_658( $sender, $msg, $msg_id ) {
    global $api_key;
    return SA_WhatsApp_Reply::handle( new WP_REST_Request(
        [ 'sender' => $sender, 'message' => $msg, 'message_id' => $msg_id ],
        [ 'X-SA-API-Key' => $api_key ]
    ) );
}

seed_hierarchical_catalog( true );

// 1. Direct sub-category request: "أريد مخدة" -> child المخدات (61) directly + narrowing question
$r1 = send_wa_658( '967777200001', 'أريد مخدة', 'h-1' )->get_data();
sa_assert_658(
    '1. Direct sub-category "أريد مخدة" selects child المخدات over parent المفروشات with 1 narrowing question',
    SA_Category_Intent_Service::INTENT_CATEGORY_BROWSE === ( $r1['intent'] ?? '' )
    && 61 === (int) ( $r1['category_id'] ?? 0 )
    && 60 === (int) ( $r1['parent_category_id'] ?? 0 )
    && 'المفروشات ← المخدات' === ( $r1['category_path'] ?? '' )
    && 'https://shop.example.test/product-category/pillows/' === ( $r1['category_url'] ?? '' )
    && false !== strpos( $r1['reply'], 'https://shop.example.test/product-category/pillows/' )
    && false !== strpos( $r1['reply'], 'طبية' )
);

// 2. Parent -> child transition across WhatsApp turns ("هل عندكم مفروشات؟" -> "مخدات")
$r2a = send_wa_658( '967777200002', 'هل عندكم مفروشات؟', 'h-2a' )->get_data();
$r2b = send_wa_658( '967777200002', 'مخدات', 'h-2b' )->get_data();
sa_assert_658(
    '2. Parent -> Child narrowing ("هل عندكم مفروشات؟" -> "مخدات") preserves context and narrows URL',
    60 === (int) ( $r2a['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/bedding/' === ( $r2a['category_url'] ?? '' )
    && 61 === (int) ( $r2b['category_id'] ?? 0 )
    && 60 === (int) ( $r2b['parent_category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/pillows/' === ( $r2b['category_url'] ?? '' )
);

// 3a. Scenario 3 WITH specialized category ("أريد مخدة طبية" -> grandchild 62 مخدات طبية)
$r3a = send_wa_658( '967777200003', 'أريد مخدة طبية', 'h-3a' )->get_data();
sa_assert_658(
    '3a. Specialized request "أريد مخدة طبية" resolves grandchild مخدات طبية when it exists',
    SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r3a['intent'] ?? '' )
    && 62 === (int) ( $r3a['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/medical-pillows/' === ( $r3a['category_url'] ?? '' )
    && ! empty( $r3a['products'] )
);

// 3b. Scenario 3 WITHOUT specialized category -> falls back cleanly to المخدات (61) & finds matching medical products
seed_hierarchical_catalog( false );
$r3b = send_wa_658( '967777200004', 'أريد مخدة طبية', 'h-3b' )->get_data();
sa_assert_658(
    '3b. Specialized request without grandchild category falls back cleanly to المخدات (61) with matching product search',
    SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r3b['intent'] ?? '' )
    && 61 === (int) ( $r3b['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/pillows/' === ( $r3b['category_url'] ?? '' )
    && ! empty( $r3b['products'] )
    && 601 === (int) ( $r3b['products'][0]['id'] ?? 0 )
    && false === strpos( $r3b['reply'], 'medical-pillows' )
);

// 4. Synonyms, Plurals, Dialects & Typos ("وسائد", "شراشف", "كوتشي", typo "مخدا")
$r_syn1 = send_wa_658( '967777200005', 'أبغى وسائد', 'h-4a' )->get_data();
$r_syn2 = send_wa_658( '967777200006', 'عندكم شراشف؟', 'h-4b' )->get_data();
$r_syn3 = send_wa_658( '967777200007', 'أريد كوتشي', 'h-4c' )->get_data();
$r_typo = send_wa_658( '967777200008', 'اشتي مخدا', 'h-4d' )->get_data();
sa_assert_658(
    '4. Synonyms, plurals, dialects and typos resolve exact sub-categories',
    61 === (int) ( $r_syn1['category_id'] ?? 0 )
    && 63 === (int) ( $r_syn2['category_id'] ?? 0 )
    && 13 === (int) ( $r_syn3['category_id'] ?? 0 )
    && 61 === (int) ( $r_typo['category_id'] ?? 0 )
);

// 5. Dynamically added new WooCommerce category without code edits ("قهوة" -> "إسبريسو")
$sa_test_terms[80] = (object) [ 'term_id' => 80, 'name' => 'قهوة',     'slug' => 'coffee',   'parent' => 0,  'count' => 3 ];
$sa_test_terms[81] = (object) [ 'term_id' => 81, 'name' => 'إسبريسو', 'slug' => 'espresso', 'parent' => 80, 'count' => 2 ];
$sa_test_products[811] = new SA_Mock_Product_658( [
    'id' => 811, 'name' => 'حبوب إسبريسو إيطالية', 'slug' => 'italian-espresso', 'price' => 75, 'cat_ids' => [ 80, 81 ], 'in_stock' => true,
] );
SA_Taxonomy_Tree_Resolver::reset_cache();
$r_dyn = send_wa_658( '967777200009', 'أريد إسبريسو', 'h-5' )->get_data();
sa_assert_658(
    '5. Dynamically created WooCommerce sub-category works automatically without code changes',
    81 === (int) ( $r_dyn['category_id'] ?? 0 )
    && 80 === (int) ( $r_dyn['parent_category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/espresso/' === ( $r_dyn['category_url'] ?? '' )
);

// 6. Ambiguous / overlapping competing categories -> asks 1 clarifying question, resolves on follow-up
$r_amb1 = send_wa_658( '967777200010', 'أبحث عن مستلزمات السفر وحقائب السفر', 'h-6a' )->get_data();
$r_amb2 = send_wa_658( '967777200010', 'حقائب السفر', 'h-6b' )->get_data();
sa_assert_658(
    '6. Close competing categories trigger single clarifying question with no guessed URL, then resolve chosen option',
    ! empty( $r_amb1['clarification_needed'] )
    && null === ( $r_amb1['category_url'] ?? null )
    && false === strpos( $r_amb1['reply'], 'http' )
    && false !== strpos( $r_amb1['reply'], '؟' )
    && 72 === (int) ( $r_amb2['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/travel-bags/' === ( $r_amb2['category_url'] ?? '' )
);

// 7. Non-existent category NEVER invents links & Priority 4 falls back to direct matching product if present
$r_none = send_wa_658( '967777200011', 'عندكم دراجات نارية؟', 'h-7a' )->get_data();
$sa_test_products[901] = new SA_Mock_Product_658( [
    'id' => 901, 'name' => 'فلتر تكييف منزلي أصل', 'slug' => 'ac-filter-pro', 'price' => 85, 'cat_ids' => [], 'in_stock' => true,
] );
$r_p4 = send_wa_658( '967777200012', 'أريد فلتر تكييف', 'h-7b' )->get_data();
sa_assert_658(
    '7. Non-existent category invents zero links while unmatched product hits Priority 4 direct product fallback',
    null === ( $r_none['category_url'] ?? null )
    && false === strpos( $r_none['reply'], 'http' )
    && SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r_p4['intent'] ?? '' )
    && ! empty( $r_p4['products'] )
    && 901 === (int) ( $r_p4['products'][0]['id'] ?? 0 )
);

// 8. Site Web Chat Core_Chat_Controller multi-turn context continuity (parent -> child)
$wc1 = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message' => 'هل عندكم مفروشات؟',
    'history' => [],
] ) )->get_data();
$wc2 = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message'            => 'مخدات',
    'known_context'      => $wc1['known_context'] ?? [],
    'conversation_state' => $wc1['conversation_state'] ?? [],
] ) )->get_data();
sa_assert_658(
    '8. Web Chat Core_Chat_Controller handles parent->child narrowing via conversation_state',
    60 === (int) ( $wc1['category_id'] ?? 0 )
    && 61 === (int) ( $wc2['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/pillows/' === ( $wc2['category_url'] ?? '' )
);

// 9. Anti-duplication on repeated WhatsApp turns
$r_rep1 = send_wa_658( '967777200013', 'أريد مخدة', 'h-9a' )->get_data();
$r_rep2 = send_wa_658( '967777200013', 'أريد مخدة', 'h-9b' )->get_data();
sa_assert_658(
    '9. Consecutive identical category turns produce varied non-duplicated wording',
    $r_rep1['reply'] !== $r_rep2['reply']
    && false !== strpos( $r_rep2['reply'], 'https://shop.example.test/product-category/pillows/' )
);

// 10a. Synonym category + 3 product links: "أريد واقي شمس" without "واقي شمس" category resolves "الحماية من الشمس" + 3 product links
$sa_test_terms[90] = (object) [ 'term_id' => 90, 'name' => 'مستحضرات التجميل', 'slug' => 'cosmetics',      'parent' => 0,  'count' => 6 ];
$sa_test_terms[91] = (object) [ 'term_id' => 91, 'name' => 'العناية بالبشرة',   'slug' => 'skincare',       'parent' => 90, 'count' => 5 ];
$sa_test_terms[92] = (object) [ 'term_id' => 92, 'name' => 'الحماية من الشمس', 'slug' => 'sun-protection', 'parent' => 91, 'count' => 3 ];
$sa_test_products[921] = new SA_Mock_Product_658( [
    'id' => 921, 'name' => 'كريم الحماية من الشمس SPF 50', 'slug' => 'sun-protection-spf50',
    'price' => 89, 'cat_ids' => [ 90, 91, 92 ], 'in_stock' => true,
    'short_description' => 'حماية عالية من أشعة الشمس بدون أثر دهني',
] );
$sa_test_products[922] = new SA_Mock_Product_658( [
    'id' => 922, 'name' => 'لوشن صن بلوك مقاوم للماء', 'slug' => 'waterproof-sunblock',
    'price' => 110, 'cat_ids' => [ 90, 91, 92 ], 'in_stock' => true,
    'short_description' => 'صن بلوك للبشرة الحساسة SPF 50',
] );
$sa_test_products[923] = new SA_Mock_Product_658( [
    'id' => 923, 'name' => 'واقي شمس خفيف للبشرة الدهنية', 'slug' => 'light-sunscreen-gel',
    'price' => 95, 'cat_ids' => [ 90, 91, 92 ], 'in_stock' => true,
    'short_description' => 'واقي شمس جل سريع الامتصاص',
] );
SA_Taxonomy_Tree_Resolver::reset_cache();
$r_sun1 = send_wa_658( '967777200014', 'أريد واقي شمس', 'h-10a' )->get_data();
sa_assert_658(
    '10a. "أريد واقي شمس" resolves synonym category "الحماية من الشمس" with category URL + 3 verified product links',
    SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r_sun1['intent'] ?? '' )
    && ! empty( $r_sun1['matched_via_synonym'] )
    && 92 === (int) ( $r_sun1['category_id'] ?? 0 )
    && 'https://shop.example.test/product-category/sun-protection/' === ( $r_sun1['category_url'] ?? '' )
    && 3 === count( $r_sun1['products'] ?? [] )
    && false !== strpos( $r_sun1['reply'], 'https://shop.example.test/product-category/sun-protection/' )
    && false !== strpos( $r_sun1['reply'], 'https://shop.example.test/product/sun-protection-spf50/' )
    && false !== strpos( $r_sun1['reply'], 'https://shop.example.test/product/waterproof-sunblock/' )
    && false !== strpos( $r_sun1['reply'], 'https://shop.example.test/product/light-sunscreen-gel/' )
);

// 10b. Synonym Priority 4 fallback: when NO sun/skincare category exists at all, expand synonym search directly to 3 products with zero invented category URL
seed_hierarchical_catalog( false );
$sa_test_products[931] = new SA_Mock_Product_658( [
    'id' => 931, 'name' => 'كريم الحماية من الشمس اليومي', 'slug' => 'daily-sun-care',
    'price' => 79, 'cat_ids' => [], 'in_stock' => true,
] );
$sa_test_products[932] = new SA_Mock_Product_658( [
    'id' => 932, 'name' => 'صن بلوك سائل SPF 50', 'slug' => 'fluid-sunblock-50',
    'price' => 99, 'cat_ids' => [], 'in_stock' => true,
] );
$sa_test_products[933] = new SA_Mock_Product_658( [
    'id' => 933, 'name' => 'جل Sun Protection للبشرة الحساسة', 'slug' => 'sensitive-sunscreen',
    'price' => 88, 'cat_ids' => [], 'in_stock' => true,
] );
SA_Taxonomy_Tree_Resolver::reset_cache();
$r_sun2 = send_wa_658( '967777200015', 'عندكم واقي شمس؟', 'h-10b' )->get_data();
sa_assert_658(
    '10b. Without any skincare/sun category, "عندكم واقي شمس؟" hits Priority 4 synonym product search with 3 product links and zero category links',
    SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r_sun2['intent'] ?? '' )
    && null === ( $r_sun2['category_url'] ?? null )
    && 3 === count( $r_sun2['products'] ?? [] )
    && false === strpos( $r_sun2['reply'], 'product-category/' )
    && false !== strpos( $r_sun2['reply'], 'https://shop.example.test/product/daily-sun-care/' )
    && false !== strpos( $r_sun2['reply'], 'https://shop.example.test/product/fluid-sunblock-50/' )
    && false !== strpos( $r_sun2['reply'], 'https://shop.example.test/product/sensitive-sunscreen/' )
);

// 11a. Specific product search FOUND: "اشتي عطر فهرنهايت" -> single product card with image & URL
seed_hierarchical_catalog( false );
global $sa_test_term_meta;
$sa_test_terms[100] = (object) [ 'term_id' => 100, 'name' => 'العطور',       'slug' => 'perfumes',     'parent' => 0,   'count' => 5 ];
$sa_test_terms[101] = (object) [ 'term_id' => 101, 'name' => 'عطور رجالية', 'slug' => 'mens-perfumes','parent' => 100, 'count' => 4 ];
$sa_test_term_meta[100] = [ 'thumbnail_id' => 5000 ];
$sa_test_term_meta[101] = [ 'thumbnail_id' => 5001 ];
$sa_test_products[1001] = new SA_Mock_Product_658( [
    'id' => 1001, 'name' => 'عطر ديور فهرنهايت او دو تواليت 100مل', 'slug' => 'dior-fahrenheit-edt',
    'price' => 420, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 5101,
    'short_description' => 'عطر رجالي كلاسيكي فاخر برائحة الجلد والبنفسج',
] );
$sa_test_products[1002] = new SA_Mock_Product_658( [
    'id' => 1002, 'name' => 'عطر ديور سوفاج او دو بارفان', 'slug' => 'dior-sauvage-edp',
    'price' => 460, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 5102,
] );
$sa_test_products[1003] = new SA_Mock_Product_658( [
    'id' => 1003, 'name' => 'عطر شانيل بلو دي شانيل', 'slug' => 'bleu-de-chanel',
    'price' => 510, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 5103,
] );
$sa_test_products[1004] = new SA_Mock_Product_658( [
    'id' => 1004, 'name' => 'عطر توم فورد عود وود', 'slug' => 'tom-ford-oud-wood',
    'price' => 790, 'cat_ids' => [ 100, 101 ], 'in_stock' => true, 'image_id' => 5104,
] );
$sa_test_products[1005] = new SA_Mock_Product_658( [
    'id' => 1005, 'name' => 'عطر كريد أفينتوس 100مل', 'slug' => 'creed-aventus-100ml',
    'price' => 980, 'cat_ids' => [ 100, 101 ], 'in_stock' => false, 'image_id' => 5105,
] );
SA_Taxonomy_Tree_Resolver::reset_cache();

$r_spec_found = send_wa_658( '967777200016', 'اشتي عطر فهرنهايت', 'h-11a' )->get_data();
$wc_spec_found = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message' => 'اشتي عطر فهرنهايت',
    'history' => [],
] ) )->get_data();
sa_assert_658(
    '11a. Specific product "اشتي عطر فهرنهايت" returns single exact product card with image and suppresses category_card in web chat',
    SA_Category_Intent_Service::INTENT_PRODUCT_SEARCH === ( $r_spec_found['intent'] ?? '' )
    && ! empty( $r_spec_found['exact_product_matched'] )
    && empty( $r_spec_found['product_not_found'] )
    && 1001 === (int) ( $r_spec_found['selected_product_id'] ?? 0 )
    && 1 === count( $r_spec_found['products'] ?? [] )
    && 'https://shop.example.test/wp-content/uploads/img-5101.jpg' === ( $r_spec_found['products'][0]['image'] ?? '' )
    && empty( $wc_spec_found['category_card'] )
    && 1001 === (int) ( $wc_spec_found['selected_product_id'] ?? 0 )
);

// 11b. Specific product NOT FOUND (missing + out-of-stock) -> category card + up to 3 in-stock alternatives
$r_spec_miss = send_wa_658( '967777200017', 'اشتي عطر جيفنشي جنتلمان', 'h-11b-miss' )->get_data();
$r_spec_oos  = send_wa_658( '967777200018', 'اشتي عطر كريد أفينتوس', 'h-11b-oos' )->get_data();
$wc_spec_miss = Core_Chat_Controller::handle( new WP_REST_Request( [
    'message' => 'اشتي عطر جيفنشي جنتلمان',
    'history' => [],
] ) )->get_data();
sa_assert_658(
    '11b. Unfound/OOS specific product sends unavailable notice + category card + up to 3 in-stock alternatives across WhatsApp and Web Chat',
    ! empty( $r_spec_miss['product_not_found'] )
    && empty( $r_spec_miss['exact_product_matched'] )
    && ! empty( $r_spec_miss['category_card'] )
    && 'https://shop.example.test/product-category/mens-perfumes/' === ( $r_spec_miss['category_card']['url'] ?? '' )
    && 'https://shop.example.test/wp-content/uploads/img-5001.jpg' === ( $r_spec_miss['category_card']['image'] ?? '' )
    && 3 === count( $r_spec_miss['products'] ?? [] )
    && ! empty( $r_spec_miss['products'][0]['is_alternative'] )
    && false !== strpos( $r_spec_miss['reply'], 'غير متوفر' )
    && false !== strpos( $r_spec_miss['reply'], 'https://shop.example.test/product-category/mens-perfumes/' )
    && ! empty( $r_spec_oos['product_not_found'] )
    && ! empty( $wc_spec_miss['product_not_found'] )
    && ! empty( $wc_spec_miss['category_card'] )
    && 3 === count( $wc_spec_miss['products'] ?? [] )
    && ! empty( $wc_spec_miss['products'][0]['is_alternative'] )
);

$failed = 0;
foreach ( $results as $r ) {
    echo ( $r['ok'] ? '[PASS] ' : '[FAIL] ' ) . $r['name'] . ( '' !== $r['detail'] ? ' — ' . $r['detail'] : '' ) . "\n";
    if ( ! $r['ok'] ) $failed++;
}
echo "\nTotal: " . count( $results ) . " assertions, Failed: {$failed}\n";
exit( $failed > 0 ? 1 : 0 );
