<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 10:
 * Meta Webhook Raw GET Verification Challenge (rest_pre_serve_request) &
 * Encrypted Verify Token Management (wp-config.php Precedence + AES-256-GCM DB Fallback).
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase10-webhook-verify-token.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'sa-phase10-auth-key-material-2026' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
    define( 'SECURE_AUTH_KEY', 'sa-phase10-secure-auth-key-material-2026' );
}
if ( ! defined( 'AUTH_SALT' ) ) {
    define( 'AUTH_SALT', 'sa-phase10-auth-salt-material-2026' );
}
if ( ! defined( 'SECURE_AUTH_SALT' ) ) {
    define( 'SECURE_AUTH_SALT', 'sa-phase10-secure-auth-salt-material-2026' );
}

// Intentionally do NOT define SA_META_WA_VERIFY_TOKEN at startup so we test DB fallback first.

$sa_test_options         = [];
$sa_test_option_autoload = [];
$sa_test_user_meta       = [];
$sa_test_transients      = [];
$sa_test_settings_errors = [];
$sa_test_http_posts      = [];
$sa_test_filters         = [];
$sa_test_headers_sent_log = [];
$sa_test_status_code     = 0;
$sa_test_can_manage      = true;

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
        private $headers = [];
        private $params  = [];
        private $body    = '';
        public function __construct( $method = 'GET', $route = '/smart-advisor/v1/meta-whatsapp/webhook' ) {
            $this->method = strtoupper( (string) $method );
            $this->route  = (string) $route;
        }
        public function get_method() { return $this->method; }
        public function get_route() { return $this->route; }
        public function set_route( $r ) { $this->route = (string) $r; }
        public function set_header( $k, $v ) { $this->headers[ strtolower( $k ) ] = $v; }
        public function get_header( $k ) { return $this->headers[ strtolower( $k ) ] ?? ''; }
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
    function current_user_can( $cap ) {
        global $sa_test_can_manage;
        return 'manage_options' === $cap && (bool) $sa_test_can_manage;
    }
    function get_current_user_id() { return 1; }
    function check_admin_referer( $a, $b ) { return true; }
    function add_action( $tag, $cb, $p = 10, $args = 1 ) {}
    function add_filter( $tag, $cb, $p = 10, $args = 1 ) {
        global $sa_test_filters;
        $sa_test_filters[ $tag ][] = [ 'cb' => $cb, 'p' => $p, 'args' => $args ];
    }
    function apply_filters( $tag, $value ) {
        global $sa_test_filters;
        $args = func_get_args();
        array_shift( $args );
        if ( empty( $sa_test_filters[ $tag ] ) ) {
            return $value;
        }
        foreach ( $sa_test_filters[ $tag ] as $entry ) {
            $args[0] = $value;
            $value   = call_user_func_array( $entry['cb'], array_slice( $args, 0, max( 1, (int) $entry['args'] ) ) );
        }
        return $value;
    }
    function has_filter( $tag, $cb = false ) { return false; }
    function remove_filter( $tag, $cb, $p = 10 ) { return true; }
    function register_setting( $grp, $opt, $args = [] ) {}
    function add_submenu_page( $p, $pt, $mt, $c, $sl, $cb ) {}
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( $ts, $rec, $hook ) { return true; }
    function register_rest_route( $ns, $route, $args ) {}
    function status_header( $code ) {
        global $sa_test_status_code;
        $sa_test_status_code = (int) $code;
    }
    function absint( $v ) { return abs( (int) $v ); }
    function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
    function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
    function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
    function esc_url_raw( $u ) { return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: ''; }
    function checked( $c, $cur = true, $echo = true ) {
        $r = ( (string) $c === (string) $cur ) ? ' checked="checked"' : '';
        if ( $echo ) echo $r;
        return $r;
    }
    function selected( $s, $cur = true, $echo = true ) {
        $r = ( (string) $s === (string) $cur ) ? ' selected="selected"' : '';
        if ( $echo ) echo $r;
        return $r;
    }
    function disabled( $d, $cur = true, $echo = true ) {
        $r = ( (bool) $d === (bool) $cur ) ? ' disabled="disabled"' : '';
        if ( $echo ) echo $r;
        return $r;
    }
    function settings_fields( $grp ) { echo '<input type="hidden" name="option_page" value="' . esc_attr( $grp ) . '">'; }
    function submit_button( $text = 'Save' ) { echo '<button type="submit">' . esc_html( $text ) . '</button>'; }
    function wp_create_nonce( $action = -1 ) { return 'nonce_' . md5( (string) $action ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 32 ) ), 0, (int) $len ); }
    function wp_timezone() { return new DateTimeZone( 'Asia/Riyadh' ); }
    function wp_parse_args( $args, $defaults ) { return array_merge( (array) $defaults, (array) $args ); }
    function rest_url( $path = '' ) { return 'https://www.777736225.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://www.777736225.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = '' ) { return 'متجر أفتح يا سمسم'; }
    function add_settings_error( $setting, $code, $message, $type = 'error' ) {
        global $sa_test_settings_errors;
        $sa_test_settings_errors[] = [ 'setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type ];
    }
    function settings_errors() {}
    function get_option( $k, $default = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_test_options, $sa_test_option_autoload;
        $sa_test_options[ $k ]         = $v;
        $sa_test_option_autoload[ $k ] = ( null === $autoload ) ? true : (bool) $autoload;
        return true;
    }
    function delete_option( $k ) {
        global $sa_test_options, $sa_test_option_autoload;
        unset( $sa_test_options[ $k ], $sa_test_option_autoload[ $k ] );
        return true;
    }
    function update_user_meta( $uid, $k, $v ) {
        global $sa_test_user_meta;
        $sa_test_user_meta[ $uid ][ $k ] = $v;
        return true;
    }
    function get_user_meta( $uid, $k, $single = false ) {
        global $sa_test_user_meta;
        return $sa_test_user_meta[ $uid ][ $k ] ?? '';
    }
    function delete_user_meta( $uid, $k ) {
        global $sa_test_user_meta;
        unset( $sa_test_user_meta[ $uid ][ $k ] );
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
    function delete_transient( $k ) {
        global $sa_test_transients;
        unset( $sa_test_transients[ $k ] );
        return true;
    }
    function wp_remote_post( $url, $args = [] ) {
        global $sa_test_http_posts;
        $sa_test_http_posts[] = [ 'url' => $url, 'headers' => $args['headers'] ?? [], 'body' => $args['body'] ?? '' ];
        return [ 'response' => [ 'code' => 200 ], 'body' => '{"messages":[{"id":"wamid.out.p10"}]}' ];
    }
    function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 200 ); }
    function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
}

class SA_WhatsApp_Reply {
    public static function handle( $request ) {
        return new WP_REST_Response( [
            'reply'     => 'أهلاً بك! كيف نقدر نخدمك اليوم؟',
            'intent'    => 'GREETING',
            'flow_step' => 'start',
            'products'  => [],
        ], 200 );
    }
}

class SA_WhatsApp_Outbox {
    const MODE_AUTO_API = 'auto_api';
    const MODE_DRAFT_ONLY = 'draft_only';
    const MODE_SCHEDULE_HYBRID = 'schedule_hybrid';
    const STATUS_QUEUED = 'QUEUED';
    const STATUS_DRAFT_READY = 'DRAFT_READY';
    private static $rows = [];
    private static $next = 1;
    public static function is_phone_echo_active( $p ) { return false; }
    public static function get_by_idempotency_key( $k ) {
        foreach ( self::$rows as $r ) { if ( $r['idempotency_key'] === $k ) return $r; }
        return null;
    }
    public static function enqueue( array $d ) {
        $id = self::$next++;
        $row = array_merge( [ 'id' => $id, 'attempt_count' => 0 ], $d );
        self::$rows[ $id ] = $row;
        return [ 'ok' => true, 'id' => $id, 'duplicate' => false, 'row' => $row ];
    }
    public static function resolve_delivery_mode( $c ) { return self::MODE_AUTO_API; }
    public static function claim_for_send( $id ) {
        return [ 'claimed' => true, 'row' => self::$rows[ $id ] ?? null ];
    }
    public static function mark_sent( $id, $wamid, $extra = [] ) {}
}

require_once dirname( __DIR__ ) . '/core/class-whatsapp-settings.php';
require_once dirname( __DIR__ ) . '/services/class-meta-whatsapp-webhook.php';

SA_Meta_WhatsApp_Webhook::init();

function sa_p10_submit_form( array $fields ) {
    global $sa_test_settings_errors;
    $sa_test_settings_errors = [];
    $payload                 = array_merge( [ '_sa_form_submit' => '1', 'enabled' => '1', 'meta_webhook_enabled' => '1' ], $fields );
    $sanitized               = SA_WhatsApp_Settings::sanitize( $payload );
    update_option( SA_WhatsApp_Settings::OPTION, $sanitized );
    return $sanitized;
}

// -----------------------------------------------------------------------------
// 1. Default Unconfigured Verify Token Does NOT Auto-Generate Anything
// -----------------------------------------------------------------------------
$vt_init = SA_WhatsApp_Settings::resolve_meta_credential( 'verify_token' );
sa_test_assert(
    'none' === $vt_init['source'] && '' === $vt_init['value'] && false === $vt_init['configured'],
    'Verify Token is not auto-generated or pre-populated when unconfigured'
);

$unconfigured_get = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$unconfigured_get->set_param( 'hub.mode', 'subscribe' );
$unconfigured_get->set_param( 'hub.verify_token', 'anything' );
$unconfigured_get->set_param( 'hub.challenge', '1158201444' );
sa_test_assert(
    403 === SA_Meta_WhatsApp_Webhook::verify( $unconfigured_get )->get_status(),
    'Webhook rejects verification when neither wp-config nor DB Verify Token is set'
);

// -----------------------------------------------------------------------------
// 2. AES-256-GCM Encrypted DB Fallback for Verify Token + Raw Challenge Output
// -----------------------------------------------------------------------------
$db_verify_token = 'my_existing_meta_verify_token_2026';
$db_app_secret   = 'meta_app_secret_db_fallback_999';
$db_access_token = 'EAAB_DB_TOKEN_PHASE10_1234567890';

$saved = sa_p10_submit_form( [
    'meta_phone_number_id' => '100200300400500',
    'meta_graph_version'   => 'v23.0',
    'meta_access_token'    => $db_access_token,
    'meta_app_secret'      => $db_app_secret,
    'meta_verify_token'    => $db_verify_token,
] );
sa_test_assert( empty( $sa_test_settings_errors ), 'Verify Token saves without validation error' );
sa_test_assert(
    false === ( $sa_test_option_autoload[ SA_WhatsApp_Settings::SECRETS_OPTION ] ?? null ),
    'Encrypted secrets including verify_token saved with autoload = false'
);
sa_test_assert(
    ! isset( $saved['meta_verify_token'] ) && ! isset( SA_WhatsApp_Settings::get_config()['meta_verify_token'] ),
    'Public sa_whatsapp_config and get_config() never store or expose meta_verify_token'
);
sa_test_assert(
    false === strpos( serialize( $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ] ), $db_verify_token ),
    'Database secrets storage holds only ciphertext for verify_token, never plaintext'
);

// AAD binding check: verify_token ciphertext must fail decryption under app_secret or access_token AAD
$vt_env = $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ]['verify_token'] ?? [];
sa_test_assert(
    is_wp_error( SA_WhatsApp_Settings::decrypt_meta_secret( $vt_env, 'app_secret' ) )
    && $db_verify_token === SA_WhatsApp_Settings::decrypt_meta_secret( $vt_env, 'verify_token' ),
    'AES-256-GCM AAD cryptographically binds verify_token to verify_token field only'
);

$vt_db_res = SA_WhatsApp_Settings::resolve_meta_credential( 'verify_token' );
sa_test_assert(
    'database' === $vt_db_res['source'] && $db_verify_token === $vt_db_res['value'],
    'DB Verify Token decrypts accurately when SA_META_WA_VERIFY_TOKEN constant is absent'
);

// Status and redaction checks
$status_meta = SA_WhatsApp_Settings::get_meta_credentials_status();
sa_test_assert(
    ! isset( $status_meta['verify_token']['value'] ) && true === $status_meta['verify_token']['db_saved'],
    'get_meta_credentials_status() never exposes verify_token value'
);
sa_test_assert(
    false === strpos( SA_WhatsApp_Settings::redact_secrets( 'Bad token ' . $db_verify_token ), $db_verify_token ),
    'redact_secrets() redacts verify_token if present in error/log strings'
);

// Rendered HTML never leaks verify_token plaintext or ciphertext
ob_start();
SA_WhatsApp_Settings::render();
$html_db = (string) ob_get_clean();
sa_test_assert(
    false !== strpos( $html_db, 'sa_meta_verify_token' )
    && false !== strpos( $html_db, 'تغيير Verify Token' )
    && false !== strpos( $html_db, 'حذف Verify Token المحفوظ' )
    && false === strpos( $html_db, $db_verify_token )
    && false === strpos( $html_db, (string) ( $vt_env['ct'] ?? '' ) ),
    'Rendered settings form shows Verify Token controls without leaking secret or ciphertext'
);

// Blank input preserves DB verify_token
$cipher_vt_before = $vt_env['ct'];
sa_p10_submit_form( [
    'meta_phone_number_id' => '100200300400500',
    'meta_graph_version'   => 'v23.0',
    'meta_verify_token'    => '',
] );
sa_test_assert(
    $cipher_vt_before === $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ]['verify_token']['ct']
    && $db_verify_token === SA_WhatsApp_Settings::get_meta_credential_value( 'verify_token' ),
    'Blank Verify Token field preserves existing encrypted DB secret untouched'
);

// -----------------------------------------------------------------------------
// 3. Meta GET Webhook Verification + Raw Challenge via rest_pre_serve_request
// -----------------------------------------------------------------------------
$verify_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$verify_req->set_param( 'hub.mode', 'subscribe' );
$verify_req->set_param( 'hub.verify_token', $db_verify_token );
$verify_req->set_param( 'hub.challenge', '1158201444' );
$verify_res = SA_Meta_WhatsApp_Webhook::verify( $verify_req );

sa_test_assert(
    200 === $verify_res->get_status()
    && '1158201444' === $verify_res->get_data()
    && 'text/plain; charset=utf-8' === ( $verify_res->get_headers()['Content-Type'] ?? '' ),
    'Webhook GET verify() returns 200, text/plain Content-Type, and matching challenge via DB Verify Token'
);

ob_start();
$served_get = apply_filters( 'rest_pre_serve_request', false, $verify_res, $verify_req, null );
$raw_out    = (string) ob_get_clean();
sa_test_assert(
    true === $served_get && '1158201444' === $raw_out && false === strpos( $raw_out, '"' ),
    'rest_pre_serve_request outputs raw unquoted challenge string (no wp_json_encode quotes)'
);

// Underscored parameters (PHP dot-to-underscore $_GET normalization) also succeed
$verify_req_under = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$verify_req_under->set_param( 'hub_mode', 'subscribe' );
$verify_req_under->set_param( 'hub_verify_token', $db_verify_token );
$verify_req_under->set_param( 'hub_challenge', '987654321' );
$verify_res_under = SA_Meta_WhatsApp_Webhook::verify( $verify_req_under );
ob_start();
$served_under = apply_filters( 'rest_pre_serve_request', false, $verify_res_under, $verify_req_under, null );
$raw_under    = (string) ob_get_clean();
sa_test_assert(
    200 === $verify_res_under->get_status() && true === $served_under && '987654321' === $raw_under,
    'Webhook GET verify supports underscored hub_verify_token and echoes raw challenge'
);

// Scope guard 1: Failed GET (403) must NOT be intercepted by serve_raw_verify_challenge
$bad_verify_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$bad_verify_req->set_param( 'hub.mode', 'subscribe' );
$bad_verify_req->set_param( 'hub.verify_token', 'wrong_token' );
$bad_verify_req->set_param( 'hub.challenge', '1158201444' );
$bad_verify_res = SA_Meta_WhatsApp_Webhook::verify( $bad_verify_req );
ob_start();
$served_403 = apply_filters( 'rest_pre_serve_request', false, $bad_verify_res, $bad_verify_req, null );
$out_403    = (string) ob_get_clean();
sa_test_assert(
    403 === $bad_verify_res->get_status() && false === $served_403 && '' === $out_403,
    'Failed GET verification (403) is NOT intercepted by raw text handler'
);

// Scope guard 2: GET on OTHER routes must NOT be intercepted even with 200 text/plain
$other_route_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/diagnostics' );
$other_route_res = new WP_REST_Response( 'plain_text_other_route', 200, [ 'Content-Type' => 'text/plain; charset=utf-8' ] );
ob_start();
$served_other = apply_filters( 'rest_pre_serve_request', false, $other_route_res, $other_route_req, null );
$out_other    = (string) ob_get_clean();
sa_test_assert(
    false === $served_other && '' === $out_other,
    'rest_pre_serve_request ignores GET requests to any non-webhook REST route'
);

// Scope guard 3: POST on webhook route + X-Hub-Signature-256 verification remain completely unaffected
$post_body = json_encode( [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.p10.post.1', 'from' => '967777123456', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
], JSON_UNESCAPED_UNICODE );
$post_req_bad = new WP_REST_Request( 'POST', '/smart-advisor/v1/meta-whatsapp/webhook' );
$post_req_bad->set_body( $post_body );
$post_req_bad->set_header( 'X-Hub-Signature-256', 'sha256=invalid_sig' );
sa_test_assert(
    403 === SA_Meta_WhatsApp_Webhook::receive( $post_req_bad )->get_status(),
    'POST webhook continues enforcing X-Hub-Signature-256 (invalid signature rejected 403)'
);

$post_req_ok = new WP_REST_Request( 'POST', '/smart-advisor/v1/meta-whatsapp/webhook' );
$post_req_ok->set_body( $post_body );
$post_req_ok->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $post_body, $db_app_secret ) );
$post_res_ok = SA_Meta_WhatsApp_Webhook::receive( $post_req_ok );
ob_start();
$served_post = apply_filters( 'rest_pre_serve_request', false, $post_res_ok, $post_req_ok, null );
$out_post    = (string) ob_get_clean();
sa_test_assert(
    200 === $post_res_ok->get_status()
    && 1 === ( $post_res_ok->get_data()['processed'] ?? 0 )
    && false === $served_post
    && '' === $out_post,
    'POST webhook processes inbound messages normally and is untouched by rest_pre_serve_request'
);

// -----------------------------------------------------------------------------
// 4. Independent Clear of DB Verify Token Only
// -----------------------------------------------------------------------------
sa_p10_submit_form( [
    'meta_phone_number_id'   => '100200300400500',
    'meta_graph_version'     => 'v23.0',
    'clear_meta_verify_token'=> '1',
] );
sa_test_assert(
    '' === SA_WhatsApp_Settings::get_meta_credential_value( 'verify_token' )
    && $db_app_secret === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' )
    && $db_access_token === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' ),
    'clear_meta_verify_token deletes only verify_token while keeping app_secret and access_token intact'
);

// Re-save DB verify_token so we can verify wp-config.php strictly overrides it
sa_p10_submit_form( [ 'meta_verify_token' => $db_verify_token ] );
sa_test_assert(
    $db_verify_token === SA_WhatsApp_Settings::get_meta_credential_value( 'verify_token' ),
    'Re-saved DB verify_token works before wp-config constant is defined'
);

// -----------------------------------------------------------------------------
// 5. 7.0.1 Verify Token Remains DB-Managed Even If Legacy Constant Exists Later
// -----------------------------------------------------------------------------
define( 'SA_META_WA_VERIFY_TOKEN', 'wp_config_legacy_verify_token_2026' );

$vt_db_managed = SA_WhatsApp_Settings::resolve_meta_credential( 'verify_token' );
sa_test_assert(
    'database' === $vt_db_managed['source']
    && $db_verify_token === $vt_db_managed['value']
    && true === $vt_db_managed['db_saved'],
    '7.0.1 keeps Verify Token DB-managed once migrated/saved even if legacy wp-config constant is defined'
);

$legacy_vt_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$legacy_vt_req->set_param( 'hub.mode', 'subscribe' );
$legacy_vt_req->set_param( 'hub.verify_token', 'wp_config_legacy_verify_token_2026' );
$legacy_vt_req->set_param( 'hub.challenge', '44556677' );
sa_test_assert(
    403 === SA_Meta_WhatsApp_Webhook::verify( $legacy_vt_req )->get_status(),
    'Webhook rejects legacy wp-config Verify Token when encrypted DB Verify Token is active'
);

$active_db_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$active_db_req->set_param( 'hub.mode', 'subscribe' );
$active_db_req->set_param( 'hub.verify_token', $db_verify_token );
$active_db_req->set_param( 'hub.challenge', '44556677' );
$active_db_res = SA_Meta_WhatsApp_Webhook::verify( $active_db_req );
ob_start();
$served_db_final = apply_filters( 'rest_pre_serve_request', false, $active_db_res, $active_db_req, null );
$raw_db_final    = (string) ob_get_clean();
sa_test_assert(
    200 === $active_db_res->get_status() && true === $served_db_final && '44556677' === $raw_db_final,
    'Webhook accepts active encrypted DB Verify Token and serves raw challenge'
);

ob_start();
SA_WhatsApp_Settings::render();
$html_final = (string) ob_get_clean();
$vt_match   = [];
$vt_editable = preg_match( '/<input id="sa_meta_verify_token"([^>]*)>/', $html_final, $vt_match )
    && false === strpos( $vt_match[1], 'disabled' );
sa_test_assert(
    $vt_editable
    && false !== strpos( $html_final, 'sa-meta-generate-verify-token' )
    && false !== strpos( $html_final, 'sa-meta-toggle-secret' )
    && false !== strpos( $html_final, 'sa-meta-copy-verify-token' )
    && false === strpos( $html_final, 'wp_config_legacy_verify_token_2026' )
    && false === strpos( $html_final, $db_verify_token ),
    'Rendered settings keeps Verify Token editable with 7.0.1 controls and never leaks any Verify Token'
);

// -----------------------------------------------------------------------------
// 6. Slashed Special-Character Secret Unslashing + $_GET Fallback + Priority 99
// -----------------------------------------------------------------------------
$registered_serve_prio = null;
foreach ( ( $sa_test_filters['rest_pre_serve_request'] ?? [] ) as $entry ) {
    if ( is_array( $entry['cb'] ) && 'serve_raw_verify_challenge' === ( $entry['cb'][1] ?? '' ) ) {
        $registered_serve_prio = (int) $entry['p'];
    }
}
sa_test_assert( 99 === $registered_serve_prio, 'rest_pre_serve_request filter is registered with priority 99' );

$raw_special_secret = "tok'with\"quotes\\slash";
$slashed_secret     = addslashes( $raw_special_secret );
sa_p10_submit_form( [ 'meta_app_secret' => $slashed_secret ] );
sa_test_assert(
    $raw_special_secret === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' ),
    'SA_WhatsApp_Settings::sanitize() unslashes special-character secrets before AES-256-GCM encryption'
);

$empty_param_req = new WP_REST_Request( 'GET', '/smart-advisor/v1/meta-whatsapp/webhook' );
$_GET['hub_mode']         = 'subscribe';
$_GET['hub_verify_token'] = $db_verify_token;
$_GET['hub_challenge']    = '77889900';
$fallback_get_res = SA_Meta_WhatsApp_Webhook::verify( $empty_param_req );
unset( $_GET['hub_mode'], $_GET['hub_verify_token'], $_GET['hub_challenge'] );
sa_test_assert(
    200 === $fallback_get_res->get_status() && '77889900' === $fallback_get_res->get_data(),
    'Webhook verify() falls back to $_GET hub_* params when WP_REST_Request::get_param() returns empty'
);

echo "ALL PHASE 10 TESTS PASSED!\n";
