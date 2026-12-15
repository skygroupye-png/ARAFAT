<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 6:
 * Audit Regressions, Outbox Replay Recovery, UNCERTAIN Handling,
 * Multi-Card Partial Failure Resume, Log Secret Redaction,
 * and Arabic Dialect / Kitchen Budget NLU + Real Catalog Search.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase6-audit-regressions.php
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
if ( ! defined( 'SA_META_WA_VERIFY_TOKEN' ) ) {
    define( 'SA_META_WA_VERIFY_TOKEN', 'verify_token_700' );
}
if ( ! defined( 'SA_META_WA_APP_SECRET' ) ) {
    define( 'SA_META_WA_APP_SECRET', 'app_secret_700' );
}
if ( ! defined( 'SA_META_WA_ACCESS_TOKEN' ) ) {
    define( 'SA_META_WA_ACCESS_TOKEN', 'access_token_700' );
}
if ( ! defined( 'SA_META_WA_PHONE_NUMBER_ID' ) ) {
    define( 'SA_META_WA_PHONE_NUMBER_ID', '100200300400' );
}
if ( ! defined( 'SA_META_WA_GRAPH_VERSION' ) ) {
    define( 'SA_META_WA_GRAPH_VERSION', 'v23.0' );
}

$sa_test_options       = [];
$sa_test_transients    = [];
$sa_test_http_posts    = [];
$sa_test_http_queue    = [];
$sa_test_reply_mock    = null;
$sa_test_reply_calls   = 0;
$sa_test_llm_calls     = 0;
$sa_test_wc_products   = [];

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
    function is_admin() { return true; }
    function current_user_can( $cap ) { return 'manage_options' === $cap; }
    function check_admin_referer( $a, $b ) { return true; }
    function wp_unslash( $v ) { return $v; }
    function add_action( $tag, $cb, $p = 10, $args = 1 ) {}
    function add_filter( $tag, $cb, $p = 10, $args = 1 ) {}
    function register_rest_route( $ns, $route, $args ) {}
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( $ts, $rec, $hook ) { return true; }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
    function esc_url_raw( $u ) { return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: ''; }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 32 ) ), 0, (int) $len ); }
    function wp_timezone() { return new DateTimeZone( 'Asia/Riyadh' ); }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function home_url( $path = '' ) { return 'https://shop.example.com' . $path; }
    function rest_url( $path = '' ) { return 'https://shop.example.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://shop.example.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = 'name' ) { return 'متجر المنزل الحديث'; }
    function get_woocommerce_currency() { return 'SAR'; }
    function wp_parse_args( $args, $defaults ) { return array_merge( (array) $defaults, (array) $args ); }
    function get_option( $k, $default = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_test_options;
        $sa_test_options[ $k ] = $v;
        return true;
    }
    function delete_option( $k ) {
        global $sa_test_options;
        unset( $sa_test_options[ $k ] );
        return true;
    }
    function set_transient( $k, $v, $exp = 0 ) {
        global $sa_test_transients;
        $sa_test_transients[ $k ] = $v;
        return true;
    }
    function get_transient( $k ) {
        global $sa_test_transients;
        return $sa_test_transients[ $k ] ?? false;
    }
    function delete_transient( $k ) {
        global $sa_test_transients;
        unset( $sa_test_transients[ $k ] );
        return true;
    }
    function wp_remote_post( $url, $args = [] ) {
        global $sa_test_http_posts, $sa_test_http_queue;
        $sa_test_http_posts[] = [
            'url'  => $url,
            'body' => json_decode( (string) ( $args['body'] ?? '' ), true ),
        ];
        if ( ! empty( $sa_test_http_queue ) ) {
            return array_shift( $sa_test_http_queue );
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [ 'messages' => [ [ 'id' => 'wamid.p6.ok.' . count( $sa_test_http_posts ) ] ] ] ),
        ];
    }
    function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
    function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
    function get_current_user_id() { return 1; }
    function apply_filters( $tag, $value ) { return $value; }
    function do_action( $tag, ...$args ) {}
    function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) { return ''; }
    function wc_placeholder_img_src( $size = 'woocommerce_thumbnail' ) { return 'https://shop.example.com/wp-content/uploads/placeholder.jpg'; }
    function get_post_meta( $post_id, $key = '', $single = false ) { return $single ? '' : []; }
    function get_the_terms( $post_id, $taxonomy ) { return []; }
    function get_terms( $args = [] ) { return []; }
    function get_term( $term_id, $taxonomy = '' ) { return null; }
    function wp_get_post_terms( $post_id, $taxonomy = 'post_tag', $args = [] ) { return []; }
    function wc_attribute_label( $name ) { return (string) $name; }
}

if ( ! class_exists( 'WooCommerce' ) ) {
    class WooCommerce {}
}

class SA_Phase6_Mock_Product {
    private $id;
    private $name;
    private $price;
    private $short_desc;
    private $url;
    private $stock;
    public function __construct( $id, $name, $price, $short_desc = '', $stock = true ) {
        $this->id         = (int) $id;
        $this->name       = (string) $name;
        $this->price      = (string) $price;
        $this->short_desc = (string) $short_desc;
        $this->url        = 'https://shop.example.com/product/' . $this->id;
        $this->stock      = (bool) $stock;
    }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_status() { return 'publish'; }
    public function is_visible() { return true; }
    public function is_purchasable() { return true; }
    public function is_in_stock() { return $this->stock; }
    public function get_price() { return $this->price; }
    public function get_regular_price() { return $this->price; }
    public function is_on_sale() { return false; }
    public function get_date_created() { return null; }
    public function get_price_html() { return $this->price . ' ر.س'; }
    public function get_short_description() { return $this->short_desc; }
    public function get_description() { return $this->short_desc; }
    public function get_image_id() { return 0; }
    public function get_sku() { return 'SKU-' . $this->id; }
    public function get_stock_status() { return $this->stock ? 'instock' : 'outofstock'; }
    public function get_average_rating() { return 4.7; }
    public function get_rating_count() { return 12; }
    public function get_total_sales() { return 25; }
    public function get_attributes() { return []; }
    public function get_attribute( $key ) { return ''; }
    public function get_type() { return 'simple'; }
    public function get_parent_id() { return 0; }
    public function get_children() { return []; }
    public function get_category_ids() { return []; }
    public function is_type( $t ) { return 'simple' === $t; }
}

if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $id ) {
        return 'https://shop.example.com/product/' . absint( $id );
    }
}
if ( ! function_exists( 'get_posts' ) ) {
    function get_posts( $args = [] ) {
        global $sa_test_wc_products;
        $s = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $ids = [];
        foreach ( $sa_test_wc_products as $p ) {
            if ( '' === $s || false !== mb_stripos( $p->get_name() . ' ' . $p->get_short_description(), $s, 0, 'UTF-8' ) ) {
                $ids[] = $p->get_id();
            }
        }
        return $ids;
    }
}
if ( ! function_exists( 'wc_get_product' ) ) {
    function wc_get_product( $id ) {
        global $sa_test_wc_products;
        foreach ( $sa_test_wc_products as $p ) {
            if ( (int) $p->get_id() === (int) $id ) {
                return $p;
            }
        }
        return null;
    }
}
if ( ! function_exists( 'wc_get_products' ) ) {
    function wc_get_products( $args = [] ) {
        global $sa_test_wc_products;
        $s = isset( $args['s'] ) ? mb_strtolower( trim( (string) $args['s'] ), 'UTF-8' ) : '';
        $matched = [];
        foreach ( $sa_test_wc_products as $p ) {
            if ( '' === $s || false !== mb_stripos( $p->get_name() . ' ' . $p->get_short_description(), $s, 0, 'UTF-8' ) ) {
                $matched[] = $p;
            }
        }
        return $matched;
    }
}

class SA_Phase6_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $rows = [];
    public $pending_actions = [];
    public $decision_logs = [];
    private $next_id = 1;
    private $next_pa = 1;
    private $next_dl = 1;

    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function insert( $table, $data, $format = [] ) {
        if ( false !== strpos( $table, 'sa_agent_pending_actions' ) ) {
            $id = $this->next_pa++;
            $this->insert_id = $id;
            $this->pending_actions[ $id ] = array_merge( [ 'id' => $id ], $data );
            return 1;
        }
        if ( false !== strpos( $table, 'sa_agent_decision_logs' ) ) {
            $id = $this->next_dl++;
            $this->insert_id = $id;
            $this->decision_logs[ $id ] = array_merge( [ 'id' => $id ], $data );
            return 1;
        }
        return false;
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $s = (string) $sql;
        if ( false !== strpos( $s, 'sa_agent_pending_actions' ) ) {
            if ( preg_match( "/WHERE action_token = '([^']+)'/", $s, $m ) ) {
                foreach ( $this->pending_actions as $r ) {
                    if ( $r['action_token'] === stripslashes( $m[1] ) ) return [ $r ];
                }
                return [];
            }
            if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status = '([^']+)'/", $s, $m ) ) {
                $sh = stripslashes( $m[1] );
                $st = stripslashes( $m[2] );
                foreach ( array_reverse( $this->pending_actions, true ) as $r ) {
                    if ( $r['sender_hash'] === $sh && $r['status'] === $st ) return [ $r ];
                }
                return [];
            }
            return [];
        }
        if ( preg_match( "/WHERE id = (\d+)/", $s, $m ) ) {
            $id = (int) $m[1];
            return isset( $this->rows[ $id ] ) ? [ $this->rows[ $id ] ] : [];
        }
        if ( preg_match( "/WHERE idempotency_key = '([^']+)'/", $s, $m ) ) {
            $k = stripslashes( $m[1] );
            foreach ( $this->rows as $r ) {
                if ( $r['idempotency_key'] === $k ) return [ $r ];
            }
            return [];
        }
        if ( preg_match( "/WHERE outbound_wamid = '([^']+)'/", $s, $m ) ) {
            $w = stripslashes( $m[1] );
            foreach ( $this->rows as $r ) {
                if ( ( $r['outbound_wamid'] ?? '' ) === $w ) return [ $r ];
            }
            return [];
        }
        if ( preg_match( "/WHERE payload_json LIKE '%([^%]+)%'/", $s, $m ) ) {
            $needle = stripslashes( $m[1] );
            $out = [];
            foreach ( array_reverse( $this->rows, true ) as $r ) {
                if ( false !== strpos( (string) ( $r['payload_json'] ?? '' ), $needle ) ) {
                    $out[] = $r;
                }
            }
            return $out;
        }
        if ( preg_match( "/WHERE status = 'SENDING' AND updated_at <= '([^']+)'/", $s, $m ) ) {
            $cutoff = stripslashes( $m[1] );
            $out = [];
            foreach ( $this->rows as $r ) {
                if ( 'SENDING' === $r['status'] && (string) $r['updated_at'] <= $cutoff ) {
                    $out[] = $r;
                }
            }
            return $out;
        }
        if ( false !== strpos( $s, 'WHERE (' ) && false !== strpos( $s, 'next_attempt_at' ) ) {
            $now = gmdate( 'Y-m-d H:i:s', time() );
            $out = [];
            foreach ( $this->rows as $r ) {
                $ok_status = ( 'QUEUED' === $r['status'] ) || ( in_array( $r['status'], [ 'FAILED', 'PARTIAL_FAILED' ], true ) && (int) $r['attempt_count'] < (int) $r['max_attempts'] );
                $ok_due    = ( null === $r['next_attempt_at'] || $r['next_attempt_at'] <= $now );
                if ( $ok_status && $ok_due ) $out[] = $r;
            }
            return $out;
        }
        if ( false !== strpos( $s, 'GROUP BY status' ) ) {
            $counts = [];
            foreach ( $this->rows as $r ) {
                $st = $r['status'];
                $counts[ $st ] = ( $counts[ $st ] ?? 0 ) + 1;
            }
            $out = [];
            foreach ( $counts as $st => $cnt ) $out[] = [ 'status' => $st, 'cnt' => $cnt ];
            return $out;
        }
        return array_values( $this->rows );
    }

    public function query( $sql ) {
        $s = (string) $sql;
        if ( false !== strpos( $s, 'INSERT IGNORE INTO ' . $this->prefix . 'sa_whatsapp_outbox' ) ) {
            if ( preg_match( "/VALUES \('([^']*)', '([^']*)', '([^']*)', (?:NULL|(\d+)), '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)', (?:NULL|'([^']*)'), '([^']*)', (\d+), (?:NULL|'([^']*)'), '([^']*)', '([^']*)'\)/s", $s, $m ) ) {
                $idem = stripslashes( $m[1] );
                foreach ( $this->rows as $existing ) {
                    if ( $existing['idempotency_key'] === $idem ) return 0;
                }
                $id = $this->next_id++;
                $this->insert_id = $id;
                $this->rows[ $id ] = [
                    'id' => $id, 'idempotency_key' => $idem, 'provider' => stripslashes( $m[2] ),
                    'inbound_message_id' => stripslashes( $m[3] ), 'inbox_id' => '' !== $m[4] ? (int) $m[4] : null,
                    'recipient_phone' => stripslashes( $m[5] ), 'sender_hash' => stripslashes( $m[6] ),
                    'delivery_mode' => stripslashes( $m[7] ), 'message_type' => stripslashes( $m[8] ),
                    'reply_text' => stripslashes( $m[9] ), 'payload_json' => '' !== $m[10] ? stripslashes( $m[10] ) : null,
                    'status' => stripslashes( $m[11] ), 'owner_token' => null, 'outbound_wamid' => null,
                    'echo_wamid' => null, 'attempt_count' => 0, 'max_attempts' => (int) $m[12],
                    'next_attempt_at' => '' !== $m[13] ? stripslashes( $m[13] ) : null,
                    'last_error' => null, 'graph_http_status' => null,
                    'sent_at' => null, 'delivered_at' => null, 'read_at' => null,
                    'created_at' => stripslashes( $m[14] ), 'updated_at' => stripslashes( $m[15] ),
                ];
                return 1;
            }
        }
        // payload_json update from apply_status_webhook
        if ( preg_match( "/SET payload_json = '([^']*)',\s*updated_at = '([^']*)'\s*WHERE id = (\d+)/s", $s, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->rows[ $id ] ) ) return 0;
            $this->rows[ $id ]['payload_json'] = stripslashes( $m[1] );
            $this->rows[ $id ]['updated_at'] = stripslashes( $m[2] );
            return 1;
        }
        // claim_for_send
        if ( preg_match( "/SET status = 'SENDING',\s*owner_token = '([^']+)',\s*attempt_count = attempt_count \+ 1.*?WHERE id = (\d+)/s", $s, $m ) ) {
            $id = (int) $m[2];
            $allow_draft = false !== strpos( $s, "'DRAFT_READY'" );
            $allowed = $allow_draft ? [ 'QUEUED', 'DRAFT_READY', 'FAILED', 'PARTIAL_FAILED' ] : [ 'QUEUED', 'FAILED', 'PARTIAL_FAILED' ];
            if ( ! isset( $this->rows[ $id ] ) || ! in_array( $this->rows[ $id ]['status'], $allowed, true ) ) return 0;
            $this->rows[ $id ]['status'] = 'SENDING';
            $this->rows[ $id ]['owner_token'] = stripslashes( $m[1] );
            $this->rows[ $id ]['attempt_count']++;
            return 1;
        }
        // reconcile_stale_sending_locks -> UNCERTAIN
        if ( preg_match( "/SET status = 'UNCERTAIN',\s*owner_token = NULL,\s*next_attempt_at = NULL,\s*last_error = '([^']*)',\s*payload_json = '([^']*)',\s*updated_at = '([^']*)'\s*WHERE id = (\d+)\s+AND status = 'SENDING'\s+AND updated_at <= '([^']*)'/s", $s, $m ) ) {
            $id = (int) $m[4];
            if ( ! isset( $this->rows[ $id ] ) || 'SENDING' !== $this->rows[ $id ]['status'] || (string) $this->rows[ $id ]['updated_at'] > stripslashes( $m[5] ) ) return 0;
            $this->rows[ $id ]['status'] = 'UNCERTAIN';
            $this->rows[ $id ]['owner_token'] = null;
            $this->rows[ $id ]['next_attempt_at'] = null;
            $this->rows[ $id ]['last_error'] = stripslashes( $m[1] );
            $this->rows[ $id ]['payload_json'] = stripslashes( $m[2] );
            $this->rows[ $id ]['updated_at'] = stripslashes( $m[3] );
            return 1;
        }
        // mark_sent
        if ( preg_match( "/SET status = 'SENT'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== stripslashes( $m[2] ) ) return 0;
            if ( preg_match( "/outbound_wamid = '([^']+)'/", $s, $wm ) ) $this->rows[ $id ]['outbound_wamid'] = stripslashes( $wm[1] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            $this->rows[ $id ]['status'] = 'SENT';
            $this->rows[ $id ]['owner_token'] = null;
            $this->rows[ $id ]['last_error'] = null;
            return 1;
        }
        // mark_partial_failed
        if ( preg_match( "/SET status = 'PARTIAL_FAILED'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== stripslashes( $m[2] ) ) return 0;
            if ( preg_match( "/outbound_wamid = '([^']+)'/", $s, $wm ) ) $this->rows[ $id ]['outbound_wamid'] = stripslashes( $wm[1] );
            if ( preg_match( "/last_error = '([^']*)'/", $s, $em ) ) $this->rows[ $id ]['last_error'] = stripslashes( $em[1] );
            if ( preg_match( "/next_attempt_at = '([^']+)'/", $s, $nm ) ) $this->rows[ $id ]['next_attempt_at'] = stripslashes( $nm[1] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            $this->rows[ $id ]['status'] = 'PARTIAL_FAILED';
            $this->rows[ $id ]['owner_token'] = null;
            return 1;
        }
        // mark_uncertain
        if ( preg_match( "/SET status = 'UNCERTAIN'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== stripslashes( $m[2] ) ) return 0;
            if ( preg_match( "/outbound_wamid = '([^']+)'/", $s, $wm ) ) $this->rows[ $id ]['outbound_wamid'] = stripslashes( $wm[1] );
            if ( preg_match( "/last_error = '([^']*)'/", $s, $em ) ) $this->rows[ $id ]['last_error'] = stripslashes( $em[1] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            $this->rows[ $id ]['status'] = 'UNCERTAIN';
            $this->rows[ $id ]['owner_token'] = null;
            $this->rows[ $id ]['next_attempt_at'] = null;
            return 1;
        }
        // mark_failed
        if ( preg_match( "/SET status = 'FAILED'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== stripslashes( $m[2] ) ) return 0;
            $this->rows[ $id ]['status'] = 'FAILED';
            $this->rows[ $id ]['owner_token'] = null;
            if ( preg_match( "/last_error = '([^']*)'/", $s, $em ) ) $this->rows[ $id ]['last_error'] = stripslashes( $em[1] );
            if ( preg_match( "/next_attempt_at = '([^']+)'/", $s, $nm ) ) $this->rows[ $id ]['next_attempt_at'] = stripslashes( $nm[1] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            return 1;
        }
        // confirm_uncertain_sent
        if ( preg_match( "/SET status = 'SENT'.*?WHERE id = (\d+)\s+AND status = 'UNCERTAIN'/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || 'UNCERTAIN' !== $this->rows[ $id ]['status'] ) return 0;
            if ( preg_match( "/outbound_wamid = '([^']+)'/", $s, $wm ) ) $this->rows[ $id ]['outbound_wamid'] = stripslashes( $wm[1] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            $this->rows[ $id ]['status'] = 'SENT';
            $this->rows[ $id ]['last_error'] = null;
            return 1;
        }
        // force_retry_uncertain
        if ( preg_match( "/SET status = 'QUEUED',\s*max_attempts = (\d+),\s*next_attempt_at = '([^']+)'.*?WHERE id = (\d+)\s+AND status = 'UNCERTAIN'/s", $s, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->rows[ $id ] ) || 'UNCERTAIN' !== $this->rows[ $id ]['status'] ) return 0;
            $this->rows[ $id ]['status'] = 'QUEUED';
            $this->rows[ $id ]['max_attempts'] = (int) $m[1];
            $this->rows[ $id ]['next_attempt_at'] = stripslashes( $m[2] );
            if ( preg_match( "/payload_json = '([^']*)'/", $s, $pm ) ) $this->rows[ $id ]['payload_json'] = stripslashes( $pm[1] );
            return 1;
        }
        // prepare_for_immediate_retry
        if ( preg_match( "/SET status = 'QUEUED',\s*max_attempts = (\d+),\s*next_attempt_at = '([^']+)'.*?WHERE id = (\d+)\s+AND status IN \('FAILED', 'PARTIAL_FAILED', 'QUEUED'\)/s", $s, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->rows[ $id ] ) || ! in_array( $this->rows[ $id ]['status'], [ 'FAILED', 'PARTIAL_FAILED', 'QUEUED' ], true ) ) return 0;
            $this->rows[ $id ]['status'] = 'QUEUED';
            $this->rows[ $id ]['max_attempts'] = (int) $m[1];
            $this->rows[ $id ]['next_attempt_at'] = stripslashes( $m[2] );
            $this->rows[ $id ]['owner_token'] = null;
            return 1;
        }
        // apply_status_webhook main row update
        if ( preg_match( "/SET status = '([^']+)',\s+sent_at = (?:'([^']*)'|NULL),\s+delivered_at = (?:'([^']*)'|NULL),\s+read_at = (?:'([^']*)'|NULL),\s+last_error = (?:'([^']*)'|NULL),\s+updated_at = '([^']*)'\s+WHERE id = (\d+)/s", $s, $m ) ) {
            $id = (int) $m[7];
            if ( ! isset( $this->rows[ $id ] ) ) return 0;
            $this->rows[ $id ]['status'] = $m[1];
            $this->rows[ $id ]['sent_at'] = '' !== $m[2] ? $m[2] : null;
            $this->rows[ $id ]['delivered_at'] = '' !== $m[3] ? $m[3] : null;
            $this->rows[ $id ]['read_at'] = '' !== $m[4] ? $m[4] : null;
            $this->rows[ $id ]['last_error'] = '' !== $m[5] ? $m[5] : null;
            $this->rows[ $id ]['updated_at'] = stripslashes( $m[6] );
            return 1;
        }
        // cancel_row
        if ( preg_match( "/SET status = 'CANCELLED'.*?WHERE id = (\d+)\s+AND status IN \('DRAFT_READY', 'QUEUED', 'FAILED', 'PARTIAL_FAILED', 'UNCERTAIN'\)/s", $s, $m ) ) {
            $id = (int) $m[1];
            if ( ! isset( $this->rows[ $id ] ) || ! in_array( $this->rows[ $id ]['status'], [ 'DRAFT_READY', 'QUEUED', 'FAILED', 'PARTIAL_FAILED', 'UNCERTAIN' ], true ) ) return 0;
            $this->rows[ $id ]['status'] = 'CANCELLED';
            return 1;
        }
        return 0;
    }
}

$wpdb = new SA_Phase6_Mock_WPDB();

// Stubs required by SA_Meta_WhatsApp_Webhook, Core_Gemini, SA_WhatsApp_Reply
class Core_Settings {
    public static function get( $k, $default = '' ) { return $default; }
}
class SA_Customer_Service_Settings {
    public static function get_config() {
        return [
            'enabled' => 1,
            'skills'  => [ 'product_search' => 1, 'offers_discounts' => 1, 'greeting' => 1 ],
        ];
    }
}
class SA_WhatsApp_Reply {
    public static function handle( $request ) {
        global $sa_test_reply_mock, $sa_test_reply_calls;
        $sa_test_reply_calls++;
        if ( is_callable( $sa_test_reply_mock ) ) {
            return call_user_func( $sa_test_reply_mock, $request );
        }
        return new WP_REST_Response( [ 'reply' => 'أهلاً بك!' ], 200 );
    }
}

require_once ABSPATH . 'core/class-gemini.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-taxonomy-tree-resolver.php';
require_once ABSPATH . 'services/class-smart-search.php';
require_once ABSPATH . 'services/class-meta-whatsapp-webhook.php';
require_once ABSPATH . 'core/class-whatsapp-outbox-admin.php';

function sa_p6_signed_webhook( array $payload ) {
    $json = json_encode( $payload, JSON_UNESCAPED_UNICODE );
    $req  = new WP_REST_Request();
    $req->set_body( $json );
    $req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $json, SA_META_WA_APP_SECRET ) );
    return $req;
}

echo "--- Phase 6 Tests: Audit Regressions (Replay Recovery, UNCERTAIN, Partial Cards, Redaction, Arabic NLU) ---\n";

$sa_test_options['sa_whatsapp_config'] = [
    'enabled'              => 1,
    'meta_webhook_enabled' => 1,
    'meta_delivery_mode'   => 'draft_only',
    'reply_mode'           => 'multi_link',
    'agent_core_enabled'   => 1,
];

// -----------------------------------------------------------------------------
// 1) Replay Recovery + Uniqueness Without Model Re-Invocation
// -----------------------------------------------------------------------------
$sa_test_reply_mock = function() {
    return new WP_REST_Response( [
        'reply' => 'رد محفوظ مسبقاً من Inbox عند الانقطاع',
    ], 200, [ 'Idempotency-Replayed' => 'true' ] );
};
$replay_payload = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.p6.replay.draft', 'from' => '967777100200', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
];
$res1 = SA_Meta_WhatsApp_Webhook::receive( sa_p6_signed_webhook( $replay_payload ) );
$row1 = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.p6.replay.draft' );
sa_test_assert( $row1 && 'DRAFT_READY' === $row1['status'] && false !== strpos( $row1['reply_text'], 'رد محفوظ مسبقاً' ), 'Idempotency-Replayed recovers missing Outbox row cleanly in draft_only' );
sa_test_assert( 0 === count( $sa_test_http_posts ), 'Draft recovery does not send outbound Graph message' );

// Second replay for same wamid must reuse unique key and NOT create a second row
SA_Meta_WhatsApp_Webhook::receive( sa_p6_signed_webhook( $replay_payload ) );
sa_test_assert( 1 === count( $wpdb->rows ), 'Second replay does not duplicate Outbox record' );

// Auto-mode replay recovery dispatches once without overwriting unique record
$sa_test_options['sa_whatsapp_config']['meta_delivery_mode'] = 'auto_api';
$auto_replay = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.p6.replay.auto', 'from' => '967777100201', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
];
SA_Meta_WhatsApp_Webhook::receive( sa_p6_signed_webhook( $auto_replay ) );
$row_auto = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.p6.replay.auto' );
sa_test_assert( $row_auto && 'SENT' === $row_auto['status'] && 1 === count( $sa_test_http_posts ), 'Auto-mode replay recovery sends exactly once' );

// -----------------------------------------------------------------------------
// 2) UNCERTAIN Handling, Lock Expiry & Admin Review
// -----------------------------------------------------------------------------
// 2a) Network timeout -> UNCERTAIN (blocked from cron/retry)
$sa_test_http_queue[] = new WP_Error( 'http_request_failed', 'Operation timed out after 15000 ms' );
$enq_to = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'wamid.p6.timeout',
    'recipient_phone'    => '967777200300',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'اختبار مهلة الاتصال',
    'payload'            => [ 'cloud_messages' => [ SA_WhatsApp_Card_Builder::text_payload( '967777200300', 'اختبار مهلة الاتصال' ) ] ],
] );
$disp_to = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $enq_to['id'] );
$row_to  = SA_WhatsApp_Outbox::get_by_id( $enq_to['id'] );
$to_meta = json_decode( (string) ( $row_to['payload_json'] ?? '' ), true )['uncertain_meta'] ?? [];
sa_test_assert( ! empty( $disp_to['uncertain'] ) && SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $row_to['status'], 'Network timeout transitions Outbox row to UNCERTAIN (not FAILED)' );
sa_test_assert( 'wamid.p6.timeout' === ( $to_meta['inbound_message_id'] ?? '' ) && 1 === (int) ( $to_meta['attempt_count'] ?? 0 ) && ! empty( $to_meta['attempted_at'] ), 'UNCERTAIN stores inbound_message_id, attempt_count, and attempted_at' );

// Assert get_due_queued, claim_for_send, and prepare_for_immediate_retry NEVER touch UNCERTAIN
$due_ids = array_column( SA_WhatsApp_Outbox::get_due_queued( 50 ), 'id' );
sa_test_assert( ! in_array( $row_to['id'], $due_ids, true ), 'get_due_queued strictly excludes UNCERTAIN rows' );
$claim_unc = SA_WhatsApp_Outbox::claim_for_send( $row_to['id'] );
sa_test_assert( empty( $claim_unc['claimed'] ) && 'uncertain_requires_review' === ( $claim_unc['reason'] ?? '' ), 'claim_for_send blocks UNCERTAIN rows' );
sa_test_assert( ! SA_WhatsApp_Outbox::prepare_for_immediate_retry( $row_to['id'] ), 'prepare_for_immediate_retry rejects UNCERTAIN until admin reviews' );

// 2b) Stale SENDING lock reconciles to UNCERTAIN (never auto-resends)
$enq_stale = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'wamid.p6.stale',
    'recipient_phone'    => '967777200301',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'قفل منتهي المهلة',
] );
$wpdb->rows[ $enq_stale['id'] ]['status']     = SA_WhatsApp_Outbox::STATUS_SENDING;
$wpdb->rows[ $enq_stale['id'] ]['updated_at'] = gmdate( 'Y-m-d H:i:s', time() - 120 );
$reconciled = SA_WhatsApp_Outbox::reconcile_stale_sending_locks( 45 );
$row_stale  = SA_WhatsApp_Outbox::get_by_id( $enq_stale['id'] );
sa_test_assert( 1 === $reconciled && SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $row_stale['status'], 'Expired SENDING lock reconciles to UNCERTAIN instead of blindly re-sending' );

// 2c) Admin Confirm Sent resolves UNCERTAIN manually; Force Retry requeues UNCERTAIN manually
$r_conf = SA_WhatsApp_Outbox_Admin::execute_action( 'confirm_uncertain_sent', [
    'outbox_id'    => $row_to['id'],
    'manual_wamid' => 'wamid.manual.verified.1',
] );
sa_test_assert( ! empty( $r_conf['ok'] ) && SA_WhatsApp_Outbox::STATUS_SENT === SA_WhatsApp_Outbox::get_by_id( $row_to['id'] )['status'], 'Admin confirm_uncertain_sent resolves UNCERTAIN to SENT with wamid' );

// Webhook resolution of UNCERTAIN if wamid was saved (e.g., partial/2xx-empty or webhook arrival)
$wpdb->rows[ $row_stale['id'] ]['outbound_wamid'] = 'wamid.recovered.late';
sa_test_assert( SA_WhatsApp_Outbox::apply_status_webhook( 'wamid.recovered.late', 'delivered', time() ), 'Status webhook resolves UNCERTAIN -> DELIVERED when wamid arrives' );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_DELIVERED === SA_WhatsApp_Outbox::get_by_id( $row_stale['id'] )['status'], 'UNCERTAIN promoted to DELIVERED via Meta webhook' );

// Admin force_retry_uncertain test on a fresh 2xx-no-wamid UNCERTAIN row
$sa_test_http_queue[] = [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messaging_product' => 'whatsapp' ] ) ];
$enq_no_id = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'wamid.p6.nowamid',
    'recipient_phone'    => '967777200302',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'استجابة 200 بدون wamid',
    'payload'            => [ 'cloud_messages' => [ SA_WhatsApp_Card_Builder::text_payload( '967777200302', 'استجابة 200 بدون wamid' ) ] ],
] );
SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $enq_no_id['id'] );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === SA_WhatsApp_Outbox::get_by_id( $enq_no_id['id'] )['status'], 'HTTP 200 without wamid becomes UNCERTAIN' );
$posts_before_force = count( $sa_test_http_posts );
$r_force = SA_WhatsApp_Outbox_Admin::execute_action( 'force_retry_uncertain', [ 'outbox_id' => $enq_no_id['id'] ] );
sa_test_assert( ! empty( $r_force['ok'] ) && SA_WhatsApp_Outbox::STATUS_SENT === SA_WhatsApp_Outbox::get_by_id( $enq_no_id['id'] )['status'] && count( $sa_test_http_posts ) === $posts_before_force + 1, 'Admin force_retry_uncertain explicitly re-dispatches UNCERTAIN row' );

// -----------------------------------------------------------------------------
// 3) Multi-Card Partial Failure Tracking & Zero-Duplicate Retry
// -----------------------------------------------------------------------------
$cards_products = [
    [ 'id' => 11, 'name' => 'منظم بهارات دوار', 'price' => '120 ر.س', 'url' => 'https://shop.example.com/p/11', 'image' => 'https://cdn.example.com/11.jpg' ],
    [ 'id' => 12, 'name' => 'رف مطبخ ثلاثي', 'price' => '210 ر.س', 'url' => 'https://shop.example.com/p/12', 'image' => 'https://cdn.example.com/12.jpg' ],
    [ 'id' => 13, 'name' => 'سلة تخزين معدنية', 'price' => '180 ر.س', 'url' => 'https://shop.example.com/p/13', 'image' => 'https://cdn.example.com/13.jpg' ],
];
$batch_messages = SA_WhatsApp_Card_Builder::build_messages( '967777300400', 'منتجات المطبخ:', $cards_products, [ 'meta_send_product_cards' => 1 ] );
sa_test_assert( 4 === count( $batch_messages ), 'Builds 1 intro text + 3 product CTA cards' );

// Queue responses: msg0 OK, msg1 OK, msg2 HTTP 400 (deterministic failure); msg3 remains pending
$sa_test_http_queue = [
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.batch.0' ] ] ] ) ],
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.batch.1' ] ] ] ) ],
    [ 'response' => [ 'code' => 400 ], 'body' => json_encode( [ 'error' => [ 'message' => 'Invalid image URL on card 2' ] ] ) ],
];
$enq_batch = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'wamid.p6.batch',
    'recipient_phone'    => '967777300400',
    'delivery_mode'      => 'auto_api',
    'message_type'       => 'interactive_cards',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'منتجات المطبخ:',
    'payload'            => [ 'cloud_messages' => $batch_messages ],
] );
$posts_before_batch = count( $sa_test_http_posts );
$batch_res1 = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $enq_batch['id'] );
$row_batch  = SA_WhatsApp_Outbox::get_by_id( $enq_batch['id'] );
$p_batch    = json_decode( (string) ( $row_batch['payload_json'] ?? '' ), true );
sa_test_assert( ( count( $sa_test_http_posts ) - $posts_before_batch ) === 3, 'Batch halts immediately at failed card 2 without sending card 3' );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED === $row_batch['status'], 'Partial batch failure is marked PARTIAL_FAILED (NEVER SENT)' );
sa_test_assert( 'wamid.batch.0' === $row_batch['outbound_wamid'] && [ 'wamid.batch.0', 'wamid.batch.1' ] === ( $p_batch['wamids'] ?? [] ), 'Saves primary & per-card wamids for succeeded messages' );
sa_test_assert( 'sent' === ( $p_batch['delivery_results'][0]['status'] ?? '' ) && 'sent' === ( $p_batch['delivery_results'][1]['status'] ?? '' ) && 'failed' === ( $p_batch['delivery_results'][2]['status'] ?? '' ) && 'pending' === ( $p_batch['delivery_results'][3]['status'] ?? '' ), 'Records exact per-message status (sent/sent/failed/pending)' );

// Secondary wamid webhook receipt updates delivery_results[1] while keeping row PARTIAL_FAILED
sa_test_assert( SA_WhatsApp_Outbox::apply_status_webhook( 'wamid.batch.1', 'delivered', time() ), 'Webhook matches secondary card wamid.batch.1 inside payload_json' );
$row_batch_mid = SA_WhatsApp_Outbox::get_by_id( $enq_batch['id'] );
$p_batch_mid   = json_decode( (string) $row_batch_mid['payload_json'], true );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED === $row_batch_mid['status'] && 'delivered' === ( $p_batch_mid['delivery_results'][1]['delivery_status'] ?? '' ), 'Secondary wamid receipt updates item status without falsely marking row DELIVERED' );

// Retry sends ONLY msg2 & msg3 (2 HTTP calls), skipping already-sent msg0 & msg1!
$sa_test_http_queue = [
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.batch.2' ] ] ] ) ],
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.batch.3' ] ] ] ) ],
];
$posts_before_retry = count( $sa_test_http_posts );
$r_batch_retry = SA_WhatsApp_Outbox_Admin::execute_action( 'retry_now', [ 'outbox_id' => $enq_batch['id'] ] );
$sent_bodies   = array_slice( $sa_test_http_posts, $posts_before_retry );
$row_batch_ok  = SA_WhatsApp_Outbox::get_by_id( $enq_batch['id'] );
$p_batch_ok    = json_decode( (string) $row_batch_ok['payload_json'], true );
sa_test_assert( ! empty( $r_batch_retry['ok'] ) && 2 === count( $sent_bodies ), 'Partial retry dispatches ONLY the 2 unfinished messages (skips 2 already-sent messages)' );
sa_test_assert( false !== strpos( json_encode( $sent_bodies[0]['body'], JSON_UNESCAPED_UNICODE ), 'رف مطبخ ثلاثي' ), 'First retried card preserves card #2 order & product content' );
sa_test_assert( false !== strpos( json_encode( $sent_bodies[1]['body'], JSON_UNESCAPED_UNICODE ), 'سلة تخزين معدنية' ), 'Second retried card preserves card #3 order & product content' );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_SENT === $row_batch_ok['status'] && 4 === count( $p_batch_ok['wamids'] ?? [] ), 'Completing remaining cards promotes PARTIAL_FAILED -> SENT with all 4 wamids' );

// -----------------------------------------------------------------------------
// 4) Secret Redaction in Core_Gemini Logs
// -----------------------------------------------------------------------------
$leaky = 'HTTP 401 Authorization: Bearer sk-secretToken1234567890 & key=AIzaSyDummySecretKey12345678901234 & EAAGDummyMetaToken1234567890';
$redacted = Core_Gemini::redact_error_text( $leaky );
sa_test_assert( false === strpos( $redacted, 'sk-secretToken' ) && false === strpos( $redacted, 'AIzaSyDummy' ) && false === strpos( $redacted, 'EAAGDummyMetaToken' ), 'Core_Gemini::redact_error_text strips API keys, Bearer tokens, and Meta tokens' );

// -----------------------------------------------------------------------------
// 5) Arabic Normalization, Kitchen Budget Test Case & Multi-Dialect NLU Suite
// -----------------------------------------------------------------------------
// 5a) Exact required test case: "ابغى شيء يرتب اغراضي في المطبخ بحدود 300"
$plan_kitchen = SA_Agent_Core::plan_turn( [
    'message'   => 'ابغى شيء يرتب اغراضي في المطبخ بحدود 300',
    'allow_llm' => false,
] );
sa_test_assert( SA_Agent_Core::INTENT_PRODUCT_SEARCH === $plan_kitchen['intent'], 'Kitchen query classified as product_search' );
sa_test_assert( SA_Agent_Core::TOOL_SMART_SEARCH === $plan_kitchen['tool'], 'Kitchen query selects smart_search tool' );
sa_test_assert( 300.0 === (float) ( $plan_kitchen['attributes']['budget_max'] ?? 0 ), 'Kitchen query extracts budget_max = 300' );

// Seed real mock WooCommerce catalog with in-budget & over-budget kitchen items
$sa_test_wc_products = [
    new SA_Phase6_Mock_Product( 901, 'منظم بهارات المطبخ الدوار 12 قطعة', 145, 'منظم عملي لترتيب البهارات وأغراض المطبخ' ),
    new SA_Phase6_Mock_Product( 902, 'رف تنظيم وتخزين المطبخ 3 أدوار', 270, 'رف تخزين وترتيب أدوات المطبخ' ),
    new SA_Phase6_Mock_Product( 903, 'خزانة تنظيم مطبخ ستانلس فاخرة', 490, 'خزانة كبيرة لترتيب المطبخ' ),
];
$real_matches = Service_Smart_Search::find_by_name_contains( $plan_kitchen['search_query'], 5, [
    'budget_max' => $plan_kitchen['attributes']['budget_max'],
] );
$matched_ids = array_column( $real_matches, 'id' );
sa_test_assert( in_array( 901, $matched_ids, true ) && in_array( 902, $matched_ids, true ), 'Finds real WooCommerce kitchen organizer products via Arabic query' );
sa_test_assert( ! in_array( 903, $matched_ids, true ), 'Strictly excludes over-budget 490 SAR product when budget_max=300' );

// Too-low budget returns empty list (never invents products or prices)
$too_low = Service_Smart_Search::find_by_name_contains( $plan_kitchen['search_query'], 5, [ 'budget_max' => 50 ] );
sa_test_assert( empty( $too_low ), 'Returns empty array without hallucinating products when no real product fits <= 50' );

// 5b) Arabic normalization: Alef/Hamza/Ya/Alef Maqsura/Tashkeel/Spacing/Arabic-Indic numerals without distorting words
$norm_a = SA_Agent_Core::normalize_ar( 'أَبْغَى   مُنَظِّمُ  مَطْبَخٍ   بِحُدُودِ  ٣٠٠   إِلَى  أَعْلَى' );
sa_test_assert( 'ابغي منظم مطبخ بحدود 300 الي اعلي' === $norm_a, 'normalize_ar unifies hamza/alef/ya/alef-maqsura, strips tashkeel, collapses spaces, converts ٣٠٠ -> 300' );

// 5c) Diverse Arabic dialect NLU checks
$dialects = [
    'اشتي منظم للمطبخ ما يتجاوز ٢٥٠' => [ 'intent' => SA_Agent_Core::INTENT_PRODUCT_SEARCH, 'budget' => 250.0 ],
    'عايز حاجة ترتب المطبخ اقل من 200' => [ 'intent' => SA_Agent_Core::INTENT_PRODUCT_SEARCH, 'budget' => 200.0 ],
    'بكم منظم بهارات المطبخ الدوار؟'    => [ 'intent' => SA_Agent_Core::INTENT_PRODUCT_SEARCH, 'budget' => null ],
    'وش الفرق بين المنتجين وايش الاحسن؟' => [ 'intent' => SA_Agent_Core::INTENT_COMPARE_PRODUCTS, 'budget' => null ],
    'ابغى اكلم موظف خدمة العملاء'        => [ 'intent' => SA_Agent_Core::INTENT_HANDOFF, 'budget' => null ],
    'هلا والله صباح النور'               => [ 'intent' => SA_Agent_Core::INTENT_GREETING, 'budget' => null ],
];
foreach ( $dialects as $phrase => $exp ) {
    $pl = SA_Agent_Core::plan_turn( [ 'message' => $phrase, 'allow_llm' => false ] );
    sa_test_assert( $exp['intent'] === $pl['intent'], "Dialect NLU detects '{$exp['intent']}' for: {$phrase}" );
    if ( null !== $exp['budget'] ) {
        sa_test_assert( $exp['budget'] === (float) ( $pl['attributes']['budget_max'] ?? 0 ), "Extracts budget={$exp['budget']} for: {$phrase}" );
    }
}

// 5d) Pending approval confirmation via Arabic phrases
$sh_p6 = SA_WhatsApp_Outbox::hash_sender( '967777900900' );
SA_Agent_Store::create_pending_action( $sh_p6, 77, 'cart_add', [ 'product_id' => 901 ], 'إضافة منظم المطبخ للسلة' );
$pending_ok = SA_Agent_Core::plan_turn( [ 'message' => 'نعم اعتمد', 'sender_hash' => $sh_p6, 'allow_llm' => false ] );
sa_test_assert( SA_Agent_Core::INTENT_PENDING_CONFIRM === $pending_ok['intent'] && 'approve' === $pending_ok['pending_decision'], 'Pending approval accepts "نعم اعتمد" cleanly' );

echo "\nALL PHASE 6 TESTS PASSED!\n";
