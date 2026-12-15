<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 2:
 * Rich WhatsApp Product Cards, Output Guard, Meta Cloud API Bridge,
 * Replay & Kill-Switch Protection, Hybrid Day/Night Mode & Phone Echoes.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase2-webhook-cards-hybrid.php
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

$sa_test_options    = [];
$sa_test_transients = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [];
$sa_test_reply_mock = null;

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
        private $method;
        private $route;
        private $params = [];
        private $headers = [];
        private $body = '';
        public function __construct( $method = 'GET', $route = '' ) {
            $this->method = $method;
            $this->route  = $route;
        }
        public function set_param( $k, $v ) { $this->params[ $k ] = $v; }
        public function get_param( $k ) { return $this->params[ $k ] ?? null; }
        public function set_header( $k, $v ) { $this->headers[ strtolower( $k ) ] = $v; }
        public function get_header( $k ) { return $this->headers[ strtolower( $k ) ] ?? ''; }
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
    function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
    function add_action( $hook, $cb, $prio = 10 ) {}
    function get_option( $k, $d = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $d;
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
    function get_transient( $k ) {
        global $sa_test_transients;
        return $sa_test_transients[ $k ] ?? false;
    }
    function set_transient( $k, $v, $exp = 0 ) {
        global $sa_test_transients;
        $sa_test_transients[ $k ] = $v;
        return true;
    }
    function wp_parse_args( $args, $defaults = [] ) {
        return array_merge( (array) $defaults, (array) $args );
    }
    function wp_timezone() {
        return new DateTimeZone( 'Asia/Riyadh' ); // UTC+3
    }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function esc_url_raw( $u ) { return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: ''; }
    function get_bloginfo( $what = '' ) { return 'متجر التجربة الذكي'; }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 16 ) ), 0, (int) $len ); }
    function wp_remote_post( $url, $args = [] ) {
        global $sa_test_http_posts, $sa_test_http_queue;
        $sa_test_http_posts[] = [
            'url'     => $url,
            'headers' => $args['headers'] ?? [],
            'body'    => json_decode( (string) ( $args['body'] ?? '' ), true ),
        ];
        if ( ! empty( $sa_test_http_queue ) ) {
            return array_shift( $sa_test_http_queue );
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [
                'messaging_product' => 'whatsapp',
                'messages'          => [ [ 'id' => 'wamid.mock.out.' . count( $sa_test_http_posts ) ] ],
            ] ),
        ];
    }
    function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
    function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
}

// Reuse Phase 1 Mock WPDB cleanly without running Phase 1 assertions.
class SA_Phase2_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $outbox = [];
    private $next_outbox = 1;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $sql_str = (string) $sql;
        if ( preg_match( "/WHERE id = (\d+)/", $sql_str, $m ) ) {
            $r = $this->outbox[ (int) $m[1] ] ?? null;
            return $r ? [ $r ] : [];
        }
        if ( preg_match( "/WHERE idempotency_key = '([^']+)'/", $sql_str, $m ) ) {
            foreach ( $this->outbox as $r ) {
                if ( $r['idempotency_key'] === stripslashes( $m[1] ) ) return [ $r ];
            }
            return [];
        }
        if ( preg_match( "/WHERE outbound_wamid = '([^']+)'/", $sql_str, $m ) ) {
            foreach ( $this->outbox as $r ) {
                if ( ( $r['outbound_wamid'] ?? '' ) === stripslashes( $m[1] ) ) return [ $r ];
            }
            return [];
        }
        if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status IN \('([^']+)',\s*'([^']+)'\)/", $sql_str, $m ) ) {
            $sh = stripslashes( $m[1] );
            $matched = [];
            foreach ( array_reverse( $this->outbox, true ) as $r ) {
                if ( $r['sender_hash'] === $sh && in_array( $r['status'], [ $m[2], $m[3] ], true ) ) {
                    $matched[] = $r;
                }
            }
            return $matched;
        }
        return [];
    }

    public function query( $sql ) {
        $sql_str = (string) $sql;
        if ( false !== strpos( $sql_str, 'INSERT IGNORE INTO ' . $this->prefix . 'sa_whatsapp_outbox' ) ) {
            if ( preg_match( "/VALUES \('([^']*)', '([^']*)', '([^']*)', (?:NULL|(\d+)), '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)', (?:NULL|'([^']*)'), '([^']*)', (\d+), (?:NULL|'([^']*)'), '([^']*)', '([^']*)'\)/s", $sql_str, $m ) ) {
                $idem = stripslashes( $m[1] );
                foreach ( $this->outbox as $existing ) {
                    if ( $existing['idempotency_key'] === $idem ) return 0;
                }
                $id = $this->next_outbox++;
                $this->insert_id = $id;
                $this->outbox[ $id ] = [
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
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET payload_json = '([^']*)',\s+updated_at = '([^']*)'\s+WHERE id = (\d+)/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $this->outbox[ $id ]['payload_json'] = stripslashes( $m[1] );
            $this->outbox[ $id ]['updated_at'] = stripslashes( $m[2] );
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENDING',\s+owner_token = '([^']+)',\s+attempt_count = attempt_count \+ 1,\s+updated_at = '([^']+)'\s+WHERE id = (\d+)/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) || ! in_array( $this->outbox[ $id ]['status'], [ 'QUEUED', 'FAILED', 'PARTIAL_FAILED' ], true ) ) return 0;
            $this->outbox[ $id ]['status'] = 'SENDING';
            $this->outbox[ $id ]['owner_token'] = stripslashes( $m[1] );
            $this->outbox[ $id ]['attempt_count']++;
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENT',\s+outbound_wamid = (?:'([^']+)'|NULL),\s+graph_http_status = (\d+),.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) || $this->outbox[ $id ]['owner_token'] !== stripslashes( $m[4] ) ) return 0;
            $this->outbox[ $id ]['status'] = 'SENT';
            $this->outbox[ $id ]['outbound_wamid'] = '' !== $m[1] ? stripslashes( $m[1] ) : null;
            $this->outbox[ $id ]['graph_http_status'] = (int) $m[2];
            $this->outbox[ $id ]['owner_token'] = null;
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'FAILED',\s+graph_http_status = (?:NULL|(\d+)),\s+owner_token = NULL,\s+last_error = '([^']*)',.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) || $this->outbox[ $id ]['owner_token'] !== stripslashes( $m[4] ) ) return 0;
            $this->outbox[ $id ]['status'] = 'FAILED';
            $this->outbox[ $id ]['graph_http_status'] = '' !== $m[1] ? (int) $m[1] : null;
            $this->outbox[ $id ]['last_error'] = stripslashes( $m[2] );
            $this->outbox[ $id ]['owner_token'] = null;
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+sent_at = (?:'([^']*)'|NULL),\s+delivered_at = (?:'([^']*)'|NULL),\s+read_at = (?:'([^']*)'|NULL),\s+last_error = (?:'([^']*)'|NULL),\s+updated_at = '([^']*)'\s+WHERE id = (\d+)/s", $sql_str, $m ) ) {
            $id = (int) $m[7];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $this->outbox[ $id ]['status'] = $m[1];
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+echo_wamid = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status IN \('([^']+)',\s*'([^']+)'\)/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $this->outbox[ $id ]['status'] = $m[1];
            $this->outbox[ $id ]['echo_wamid'] = '' !== $m[2] ? $m[2] : null;
            return 1;
        }
        return 0;
    }
}

$wpdb = new SA_Phase2_Mock_WPDB();

class SA_Customer_Service_Settings {
    public static function get_config() {
        global $sa_test_options;
        return [ 'enabled' => $sa_test_options['_cs_enabled'] ?? 1 ];
    }
}

class SA_WhatsApp_Reply {
    public static function handle( $request ) {
        global $sa_test_reply_mock;
        if ( is_callable( $sa_test_reply_mock ) ) {
            return call_user_func( $sa_test_reply_mock, $request );
        }
        return new WP_REST_Response( [ 'reply' => 'أهلاً بك!' ], 200 );
    }
}

require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-meta-whatsapp-webhook.php';

// -----------------------------------------------------------------------------
// 1. Hybrid Schedule Resolution Tests (Asia/Riyadh = UTC+3)
// -----------------------------------------------------------------------------
$noon_riyadh_utc  = strtotime( '2026-06-01 09:00:00 UTC' ); // 12:00 Riyadh (daytime)
$night_riyadh_utc = strtotime( '2026-06-01 20:00:00 UTC' ); // 23:00 Riyadh (nighttime)

$hybrid_cfg = [
    'meta_delivery_mode' => 'schedule_hybrid',
    'hybrid_day_start'   => '09:00',
    'hybrid_day_end'     => '21:00',
];
sa_test_assert(
    'draft_only' === SA_WhatsApp_Settings::resolve_effective_delivery_mode( $hybrid_cfg, $noon_riyadh_utc ),
    'Hybrid mode resolves daytime 12:00 to free draft_only'
);
sa_test_assert(
    'auto_api' === SA_WhatsApp_Settings::resolve_effective_delivery_mode( $hybrid_cfg, $night_riyadh_utc ),
    'Hybrid mode resolves nighttime 23:00 to paid auto_api'
);
$wrap_cfg = [ 'meta_delivery_mode' => 'schedule_hybrid', 'hybrid_day_start' => '22:00', 'hybrid_day_end' => '06:00' ];
sa_test_assert(
    'draft_only' === SA_WhatsApp_Settings::resolve_effective_delivery_mode( $wrap_cfg, $night_riyadh_utc ),
    'Hybrid overnight schedule wraps past midnight cleanly'
);

// -----------------------------------------------------------------------------
// 2. Rich Product Card Builder & Output Guard Tests
// -----------------------------------------------------------------------------
$sample_products = [
    [
        'name'              => 'طباخة كهربائية 4 عيون ألماني',
        'price'             => '1450 ر.س',
        'in_stock'          => true,
        'brand'             => 'Bosch',
        'average_rating'    => 4.8,
        'rating_count'      => 19,
        'short_description' => 'سطح سيراميك مقاوم للحرارة مع قفل أمان للأطفال',
        'url'               => 'https://shop.example.com/product/bosch-cooktop/',
        'image'             => 'https://cdn.example.com/images/cooktop.jpg',
    ],
    [
        'name'     => 'فرن بلت إن غاز 90 سم',
        'price'    => '2100 ر.س',
        'in_stock' => false,
        'image'    => 'https://cdn.example.com/images/oven.jpg',
        'url'      => '',
    ],
];

$cloud_msgs = SA_WhatsApp_Card_Builder::build_cloud_api_messages(
    '967777123456',
    "وجدت لك أفضل الخيارات:\n• طباخة كهربائية 4 عيون ألماني - 1450 ر.س",
    [ 'products' => $sample_products, 'store_name' => 'متجر النخبة' ],
    [ 'store_name' => 'متجر النخبة', 'send_product_cards' => true ]
);
sa_test_assert( 3 === count( $cloud_msgs ), 'Builds 1 intro message + 2 product cards' );
sa_test_assert( 'text' === $cloud_msgs[0]['type'], 'Lead message is concise text intro' );
sa_test_assert( 'interactive' === $cloud_msgs[1]['type'] && 'cta_url' === $cloud_msgs[1]['interactive']['type'], 'Product with image+URL builds interactive cta_url card' );
sa_test_assert( 'https://cdn.example.com/images/cooktop.jpg' === ( $cloud_msgs[1]['interactive']['header']['image']['link'] ?? '' ), 'Product card attaches CDN image header' );
sa_test_assert( 'عرض المنتج' === ( $cloud_msgs[1]['interactive']['action']['parameters']['display_text'] ?? '' ), 'Product card uses Arabic CTA button' );
sa_test_assert( 'image' === $cloud_msgs[2]['type'], 'Product with image only builds image caption card' );

// Interactive Reply Buttons & Fallback Downgrade
$btn_msgs = SA_WhatsApp_Card_Builder::build_cloud_api_messages(
    '967777123456',
    'هل تفضل الغاز أم الكهرباء؟',
    [
        'whatsapp_interactive' => [
            'type'    => 'button',
            'body'    => 'اختر نوع الطاقة المناسب لمطبخك:',
            'buttons' => [
                [ 'id' => 'fuel_gas', 'title' => 'غاز طبيعي بالكامل' ],
                [ 'id' => 'fuel_elec', 'title' => 'كهرباء / سيراميك حديث جداً مع ضمان ممتد' ],
            ],
        ],
    ]
);
sa_test_assert( 'interactive' === $btn_msgs[0]['type'] && 'button' === $btn_msgs[0]['interactive']['type'], 'Interactive buttons built properly' );
sa_test_assert( mb_strlen( $btn_msgs[0]['interactive']['action']['buttons'][1]['reply']['title'], 'UTF-8' ) <= 20, 'Button title truncated cleanly to <= 20 UTF-8 chars' );

$downgrade_1 = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $cloud_msgs[1] );
sa_test_assert( is_array( $downgrade_1 ) && empty( $downgrade_1['interactive']['header'] ) && 'cta_url' === $downgrade_1['interactive']['type'], 'Step 1 downgrade removes failing image header while keeping CTA button' );
$downgrade_2 = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $downgrade_1 );
sa_test_assert( is_array( $downgrade_2 ) && 'text' === $downgrade_2['type'] && true === $downgrade_2['text']['preview_url'], 'Step 2 downgrade produces plain text with link preview enabled' );

$manual_draft = SA_WhatsApp_Card_Builder::format_for_manual_app(
    '**أهلاً بك!** إليك الخيارات المتاحة:',
    [ 'type' => 'button', 'buttons' => [ [ 'title' => 'غاز' ], [ 'title' => 'كهرباء' ] ] ],
    $sample_products
);
sa_test_assert( false !== strpos( $manual_draft, '*أهلاً بك!*' ) && false !== strpos( $manual_draft, '🖼️ الصورة: https://cdn.example.com/images/cooktop.jpg' ) && false !== strpos( $manual_draft, '1. غاز' ), 'Output Guard formats bold, product images/links, and numbered options for manual WhatsApp' );

// -----------------------------------------------------------------------------
// 3. Kill Switch & Webhook Verification Tests
// -----------------------------------------------------------------------------
$verify_req = new WP_REST_Request( 'GET' );
$verify_req->set_param( 'hub.mode', 'subscribe' );
$verify_req->set_param( 'hub.verify_token', 'verify_token_700' );
$verify_req->set_param( 'hub.challenge', '12345_challenge' );
$verify_res = SA_Meta_WhatsApp_Webhook::verify( $verify_req );
sa_test_assert( 200 === $verify_res->get_status() && '12345_challenge' === $verify_res->get_data(), 'Webhook GET challenge succeeds' );

$sa_test_options['sa_whatsapp_config'] = [ 'enabled' => 1, 'meta_webhook_enabled' => 0 ];
sa_test_assert( ! SA_Meta_WhatsApp_Webhook::is_webhook_enabled(), 'Meta webhook kill switch disables webhook immediately' );
$sa_test_options['sa_whatsapp_config'] = [ 'enabled' => 1, 'meta_webhook_enabled' => 1, 'meta_delivery_mode' => 'auto_api', 'meta_send_product_cards' => 1, 'meta_phone_echo_cooldown_min' => 15 ];

// Helper to create HMAC-signed Meta webhook POST request
function sa_make_signed_post( array $payload ) {
    $raw = json_encode( $payload, JSON_UNESCAPED_UNICODE );
    $req = new WP_REST_Request( 'POST' );
    $req->set_body( $raw );
    $req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $raw, SA_META_WA_APP_SECRET ) );
    return $req;
}

// Bad signature rejection
$bad_req = new WP_REST_Request( 'POST' );
$bad_req->set_body( '{"object":"whatsapp_business_account"}' );
$bad_req->set_header( 'X-Hub-Signature-256', 'sha256=invalid' );
sa_test_assert( 403 === SA_Meta_WhatsApp_Webhook::receive( $bad_req )->get_status(), 'Rejects invalid HMAC signature with 403' );

// -----------------------------------------------------------------------------
// 4. End-to-End Auto API Delivery + Graph Fallback + Status Progression
// -----------------------------------------------------------------------------
$sa_test_reply_mock = function( $req ) use ( $sample_products ) {
    return new WP_REST_Response( [
        'reply'      => 'إليك الطباخة المطلوبة:',
        'products'   => [ $sample_products[0] ],
        'store_name' => 'متجر النخبة',
        'intent'     => 'product_search',
    ], 200 );
};

// Simulate Meta rejecting image header on the 2nd POST (the product card), succeeding on downgraded CTA!
$sa_test_http_queue = [
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.lead.01' ] ] ] ) ],
    [ 'response' => [ 'code' => 400 ], 'body' => json_encode( [ 'error' => [ 'code' => 131053, 'message' => 'Media download error' ] ] ) ],
    [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'messages' => [ [ 'id' => 'wamid.card.downgraded.01' ] ] ] ) ],
];
$sa_test_http_posts = [];

$inbound_msg = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [
        'changes' => [ [
            'value' => [
                'messages' => [ [
                    'id'   => 'wamid.in.500',
                    'from' => '967777123456',
                    'type' => 'text',
                    'text' => [ 'body' => 'ابغى طباخة 4 عيون' ],
                ] ],
            ],
        ] ],
    ] ],
];
$res = SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $inbound_msg ) );
sa_test_assert( 200 === $res->get_status() && 1 === ( $res->get_data()['processed'] ?? 0 ), 'Webhook processes inbound customer text cleanly' );
sa_test_assert( 3 === count( $sa_test_http_posts ), 'Sends lead text + attempts card + auto-downgrades after Graph 131053' );
sa_test_assert( ! empty( $sa_test_http_posts[1]['body']['interactive']['header']['image']['link'] ) && empty( $sa_test_http_posts[2]['body']['interactive']['header'] ), 'Auto-downgrade strips failing image header on retry' );

// Verify Outbox persisted wamid.lead.01 and status webhook upgrades SENT -> READ
$outbox_row = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.in.500' );
sa_test_assert( $outbox_row && 'SENT' === $outbox_row['status'] && 'wamid.lead.01' === $outbox_row['outbound_wamid'], 'Outbox records SENT status & primary wamid' );

$status_webhook = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [
        'changes' => [ [
            'value' => [
                'statuses' => [ [
                    'id'        => 'wamid.lead.01',
                    'status'    => 'read',
                    'timestamp' => time(),
                ] ],
            ],
        ] ],
    ] ],
];
$st_res = SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $status_webhook ) );
sa_test_assert( 1 === ( $st_res->get_data()['statuses_updated'] ?? 0 ), 'Webhook processes Meta status receipt' );
sa_test_assert( 'READ' === SA_WhatsApp_Outbox::get_by_id( $outbox_row['id'] )['status'], 'Outbox status upgraded monotonically to READ' );

// -----------------------------------------------------------------------------
// 5. Idempotency-Replayed: Blocks Duplicate Send When Outbox Exists,
//    AND Recovers Missing Outbox Record Without Re-invoking AI When Interrupted Before Enqueue
// -----------------------------------------------------------------------------
$post_count_before = count( $sa_test_http_posts );
$sa_test_reply_mock = function( $req ) {
    return new WP_REST_Response( [ 'reply' => 'تكرار' ], 200, [ 'Idempotency-Replayed' => 'true' ] );
};
$dup_msg = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.in.500', 'from' => '967777123456', 'type' => 'text', 'text' => [ 'body' => 'خلاط' ] ] ],
    ] ] ] ] ],
];
SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $dup_msg ) );
sa_test_assert( count( $sa_test_http_posts ) === $post_count_before, 'Idempotency-Replayed: true strictly blocks duplicate send when Outbox row already exists' );

// Case B: Reply cached in Inbox, Outbox creation interrupted prior to crash -> webhook replay recovers Outbox cleanly
$sa_test_reply_mock = function( $req ) {
    return new WP_REST_Response( [ 'reply' => 'رد مستعاد من التكرار دون استدعاء النموذج' ], 200, [ 'Idempotency-Replayed' => 'true' ] );
};
$recover_msg = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.in.replay.recover', 'from' => '967777123456', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
];
SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $recover_msg ) );
$recovered_row = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.in.replay.recover' );
sa_test_assert( $recovered_row && 'SENT' === $recovered_row['status'], 'Idempotency-Replayed recovers missing Outbox row and delivers once' );
sa_test_assert( count( $sa_test_http_posts ) === $post_count_before + 1, 'Recovered Outbox row dispatches exactly once via Graph API' );
$post_count_before = count( $sa_test_http_posts );

// -----------------------------------------------------------------------------
// 6. Draft Mode & Coexistence smb_message_echoes Phone Pause
// -----------------------------------------------------------------------------
$sa_test_options['sa_whatsapp_config']['meta_delivery_mode'] = 'draft_only';
$sa_test_reply_mock = function( $req ) use ( $sample_products ) {
    return new WP_REST_Response( [
        'reply'    => 'مواصفات الطباخة:',
        'products' => [ $sample_products[0] ],
    ], 200 );
};
$draft_msg = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.in.draft1', 'from' => '967777888999', 'type' => 'text', 'text' => [ 'body' => 'كم سعرها' ] ] ],
    ] ] ] ] ],
];
SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $draft_msg ) );
sa_test_assert( count( $sa_test_http_posts ) === $post_count_before, 'Draft mode does NOT send paid Graph API messages' );
$draft_row = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.in.draft1' );
sa_test_assert( $draft_row && 'DRAFT_READY' === $draft_row['status'] && false !== strpos( $draft_row['reply_text'], '1450 ر.س' ), 'Draft Outbox stores rich formatted product text for manual copy/paste' );

// Now merchant sends message from phone -> Meta fires smb_message_echoes
$echo_webhook = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'smb_message_echoes' => [ [ 'id' => 'wamid.phone.echo.77', 'to' => '967777888999' ] ],
    ] ] ] ] ],
];
$echo_res = SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $echo_webhook ) );
sa_test_assert( 1 === ( $echo_res->get_data()['echoes_recorded'] ?? 0 ), 'Webhook captures smb_message_echoes from merchant phone' );
sa_test_assert( 'SENT_VIA_PHONE_ECHO' === SA_WhatsApp_Outbox::get_by_id( $draft_row['id'] )['status'], 'Phone echo auto-closes DRAFT_READY to SENT_VIA_PHONE_ECHO' );
sa_test_assert( SA_WhatsApp_Outbox::is_phone_echo_active( '967777888999' ), 'Phone echo activates temporary cooldown for that chat' );

// Switch global mode back to auto_api — customer in phone cooldown STILL gets saved as DRAFT_READY!
$sa_test_options['sa_whatsapp_config']['meta_delivery_mode'] = 'auto_api';
$paused_msg = [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.in.paused', 'from' => '967777888999', 'type' => 'text', 'text' => [ 'body' => 'شكراً لك' ] ] ],
    ] ] ] ] ],
];
SA_Meta_WhatsApp_Webhook::receive( sa_make_signed_post( $paused_msg ) );
sa_test_assert( count( $sa_test_http_posts ) === $post_count_before, 'Active phone echo cooldown prevents bot from interrupting live human chat' );
$paused_row = SA_WhatsApp_Outbox::get_by_idempotency_key( 'whatsapp_cloud:wamid.in.paused' );
sa_test_assert( $paused_row && 'DRAFT_READY' === $paused_row['status'], 'Messages during human cooldown gracefully become DRAFT_READY' );

echo "ALL PHASE 2 TESTS PASSED!\n";
