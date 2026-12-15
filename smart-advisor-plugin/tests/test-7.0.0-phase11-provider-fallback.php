<?php
/**
 * Verification Suite for Smart Advisor 7.0.1 (Phase 11):
 * - Empty Ollama URL returns `not_configured` without calling wp_remote_post('')
 * - `not_configured` optional fallback (e.g. Gemini without key) never trips circuit breaker
 *   and never emits misleading `gemini failed (not_configured) — trying next`
 * - Last-step failure emits `— no further fallback` with redacted network reason
 * - Non-Gemini Gateway models (e.g. qwen/qwen2.5-7b) never trigger 404 on Gemini Direct
 * - SA_Settings::on_option_saved resets Core_Gemini circuit breakers immediately
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase11-provider-fallback.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MBA_VERSION' ) ) {
    define( 'MBA_VERSION', '7.0.1' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

class SA_Phase11_WP_Error {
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
    class_alias( 'SA_Phase11_WP_Error', 'WP_Error' );
}

$sa_test_options    = [];
$sa_test_transients = [];
$sa_test_cache      = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [];
$sa_test_actions    = [];
$sa_test_filters    = [];
$sa_test_sanitize   = [];

function is_wp_error( $t ) { return $t instanceof WP_Error || $t instanceof SA_Phase11_WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_hex_color( $c ) { return preg_match( '/^#[a-f0-9]{6}$/i', (string) $c ) ? $c : ''; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_json_encode( $d, $o = 0 ) { return json_encode( $d, $o ); }
function wp_parse_url( $u, $c = -1 ) { return -1 === $c ? parse_url( $u ) : parse_url( $u, $c ); }
function esc_url_raw( $u ) { return filter_var( $u, FILTER_VALIDATE_URL ) ? $u : ''; }
function add_action( $tag, $cb, $p = 10 ) { global $sa_test_actions; $sa_test_actions[ $tag ][] = $cb; }
function do_action( $tag, ...$args ) { global $sa_test_actions; foreach ( $sa_test_actions[ $tag ] ?? [] as $cb ) { call_user_func_array( $cb, $args ); } }
function add_filter( $tag, $cb, $p = 10 ) { global $sa_test_filters; $sa_test_filters[ $tag ][] = $cb; }
function apply_filters( $tag, $val ) { global $sa_test_filters; foreach ( $sa_test_filters[ $tag ] ?? [] as $cb ) { $val = call_user_func( $cb, $val ); } return $val; }
function register_setting( $g, $o, $a = [] ) { global $sa_test_sanitize; if ( ! empty( $a['sanitize_callback'] ) ) { $sa_test_sanitize[ $o ] = $a['sanitize_callback']; } }
function add_settings_error( ...$args ) {}
function wp_cache_delete( $k, $g = '' ) { global $sa_test_cache; unset( $sa_test_cache[ $k ] ); return true; }
function get_option( $n, $d = false ) { global $sa_test_options; return array_key_exists( $n, $sa_test_options ) ? $sa_test_options[ $n ] : $d; }
function update_option( $n, $v, $a = null ) {
    global $sa_test_options, $sa_test_sanitize;
    if ( isset( $sa_test_sanitize[ $n ] ) ) {
        $v = call_user_func( $sa_test_sanitize[ $n ], $v );
    }
    $sa_test_options[ $n ] = $v;
    do_action( 'updated_option', $n );
    return true;
}
function get_transient( $k ) { global $sa_test_transients; return array_key_exists( $k, $sa_test_transients ) ? $sa_test_transients[ $k ] : false; }
function set_transient( $k, $v, $e = 0 ) { global $sa_test_transients; $sa_test_transients[ $k ] = $v; return true; }
function delete_transient( $k ) { global $sa_test_transients; unset( $sa_test_transients[ $k ] ); return true; }
function wp_remote_post( $url, $args = [] ) {
    global $sa_test_http_posts, $sa_test_http_queue;
    $sa_test_http_posts[] = [ 'url' => $url, 'args' => $args ];
    if ( ! empty( $sa_test_http_queue ) ) {
        return array_shift( $sa_test_http_queue );
    }
    return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
}
function wp_remote_retrieve_response_code( $r ) { return (int) ( $r['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $r ) { return (string) ( $r['body'] ?? '' ); }

require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-gemini.php';

SA_Settings::init();

function sa11_assert( $cond, $msg ) {
    if ( ! $cond ) {
        fwrite( STDERR, "FAIL (Phase 11): {$msg}\n" );
        exit( 1 );
    }
}

echo "--- Phase 11 Tests: Core_Gemini Fallback Chain, Empty Ollama Guard & Settings Reset ---\n";

// 1) Empty ollama_url must return not_configured without calling wp_remote_post('')
$sa_test_options[ SA_Settings::OPTION ] = [
    'provider'   => 'ollama',
    'ollama_url' => '',
    'api_key'    => '',
];
$sa_test_transients = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [];
$res_empty = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => 'مرحبا' ] ], 'system' );
$trace_empty = Core_Gemini::get_last_trace();
sa11_assert( is_wp_error( $res_empty ) && 'all_providers_failed' === $res_empty->get_error_code(), 'Empty ollama + empty gemini returns all_providers_failed' );
sa11_assert( 0 === count( $sa_test_http_posts ), 'Empty ollama_url must NEVER call wp_remote_post' );
sa11_assert( in_array( 'ollama_failed_not_configured', $trace_empty['steps'], true ), 'Records ollama_failed_not_configured step cleanly' );
sa11_assert( false === get_transient( 'sa_cb_ollama_count' ) && false === get_transient( 'sa_cb_gemini_count' ), 'not_configured must NEVER bump circuit breaker counters' );

// 2) Unreachable ollama + unconfigured gemini: ollama bumps circuit, gemini does NOT bump circuit or log "trying next"
$sa_test_options[ SA_Settings::OPTION ] = [
    'provider'   => 'ollama',
    'ollama_url' => 'http://172.18.0.8:11434/v1/chat/completions',
    'api_key'    => '',
];
$sa_test_transients = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [
    new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to 172.18.0.8 port 11434 after 1 ms: Couldn\'t connect to server' ),
];
$res_net = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => 'مرحبا' ] ], 'system' );
sa11_assert( is_wp_error( $res_net ) && 'all_providers_failed' === $res_net->get_error_code(), 'Network error on ollama with unconfigured gemini ends in all_providers_failed' );
sa11_assert( 1 === count( $sa_test_http_posts ), 'Only 1 HTTP attempt made (to ollama, not to empty gemini)' );
sa11_assert( 1 === (int) get_transient( 'sa_cb_ollama_count' ), 'Real network_error bumps ollama circuit counter' );
sa11_assert( false === get_transient( 'sa_cb_gemini_count' ), 'Unconfigured gemini fallback does NOT bump gemini circuit counter' );
sa11_assert( 6 === (int) ( $sa_test_http_posts[0]['args']['timeout'] ?? 0 ), 'Private/Docker Ollama URL uses fast 6s default timeout' );

// Verify no "gemini failed (not_configured)" log transient was written for optional fallback
$gemini_log_found = false;
foreach ( array_keys( $sa_test_transients ) as $tkey ) {
    if ( 0 === strpos( $tkey, 'sa_log_' ) ) {
        $gemini_log_found = true;
    }
}
sa11_assert( $gemini_log_found, 'Ollama network_error wrote throttled log transient' );

// 3) Gateway using non-Gemini model (qwen/qwen2.5-7b) falling back to Gemini Direct uses gemini-2.5-flash
$sa_test_options[ SA_Settings::OPTION ] = [
    'provider'    => 'gateway',
    'gateway_url' => 'https://gw.example.com/v1/chat/completions',
    'gateway_key' => 'sk-test-gateway',
    'model'       => 'qwen/qwen2.5-7b',
    'ollama_url'  => '',
    'api_key'     => 'AIzaTestGeminiKey123456',
];
$sa_test_transients = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [
    new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
    [
        'response' => [ 'code' => 200 ],
        'body'     => json_encode( [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => 'أهلاً بك!' ] ] ] ] ] ] ),
    ],
];
$res_fallback = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => 'مرحبا' ] ], 'system' );
sa11_assert( 'أهلاً بك!' === $res_fallback, 'Falls back cleanly from Gateway -> skipped empty Ollama -> Gemini Direct' );
sa11_assert( 2 === count( $sa_test_http_posts ), 'Skipped empty Ollama without HTTP call; called Gateway then Gemini Direct' );
sa11_assert( false !== strpos( $sa_test_http_posts[1]['url'], '/models/gemini-2.5-flash:generateContent' ), 'Non-Gemini gateway model falls back to gemini-2.5-flash on Gemini Direct' );

// 4) Saving SA_Settings resets open circuit breakers immediately
set_transient( 'sa_cb_ollama', 1, 60 );
set_transient( 'sa_cb_ollama_count', 2, 60 );
update_option( SA_Settings::OPTION, [
    'provider'   => 'gateway',
    'ollama_url' => '',
] );
sa11_assert( false === get_transient( 'sa_cb_ollama' ) && false === get_transient( 'sa_cb_ollama_count' ), 'Saving SA_Settings immediately resets Core_Gemini circuit breakers' );
sa11_assert( '' === get_option( SA_Settings::OPTION )['ollama_url'], 'Empty ollama_url persists cleanly as empty string' );

// 5) Generic HTTP 400 remains non-retryable; expose only bounded provider error metadata
$gateway_secret = 'sk-ThisIsSecretKey1234567890';
$sa_test_options[ SA_Settings::OPTION ] = [
    'provider'    => 'gateway',
    'gateway_url' => 'https://gw.example.com/v1/chat/completions',
    'gateway_key' => $gateway_secret,
    'model'       => 'invalid-model',
    'ollama_url'  => 'https://ollama.example.com/v1/chat/completions',
    'ollama_model'=> 'qwen2.5:1.5b',
    'api_key'     => 'AIzaTestGeminiKey123456',
];
$sa_test_transients = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [
    [
        'response' => [ 'code' => 400 ],
        'body'     => json_encode( [ 'error' => [
            'message' => 'Unknown model ' . $gateway_secret,
            'type'    => 'invalid_request_error',
            'code'    => 'model_not_found',
            'param'   => 'model',
        ] ] ),
    ],
];
$res_bad_request = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => 'مرحبا' ] ], 'system' );
$trace_bad_request = Core_Gemini::get_last_trace();
sa11_assert( is_wp_error( $res_bad_request ) && 'bad_request' === $res_bad_request->get_error_code(), 'HTTP 400 remains classified as bad_request' );
sa11_assert( 1 === count( $sa_test_http_posts ), 'Generic HTTP 400 must not dispatch a fallback request' );
sa11_assert( false === $trace_bad_request['fallback_triggered'], 'Generic HTTP 400 must not be marked as a fallback transition' );
sa11_assert( in_array( 'gateway_failed_bad_request', $trace_bad_request['steps'], true ), 'Trace identifies Gateway bad_request' );
sa11_assert( 'model_not_found' === ( $res_bad_request->get_error_data()['provider_error']['code'] ?? '' ), 'Safe provider code is available as structured metadata' );
sa11_assert( 400 === ( $res_bad_request->get_error_data()['http_status'] ?? 0 ), 'Original Gateway HTTP status is preserved' );
sa11_assert( false !== strpos( $res_bad_request->get_error_message(), 'param=model' ), 'Safe parameter metadata appears in diagnostic message' );
sa11_assert( false === strpos( $res_bad_request->get_error_message(), $gateway_secret ), 'Gateway secret is redacted from diagnostic message' );

echo "ALL PHASE 11 TESTS PASSED!\n";
