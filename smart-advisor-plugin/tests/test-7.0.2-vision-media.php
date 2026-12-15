<?php
/**
 * Verification Suite for Smart Advisor 7.0.2:
 * - Option 2 Smart Vision Routing (`ollama_vision_model`, default `qwen2.5vl:3b`)
 * - Feature 1: Visual Product Search (zero server disk writes)
 * - Feature 3: Transfer Receipt OCR + Protected Private Storage + Auto-Purge
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.2-vision-media.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MBA_VERSION' ) ) {
	define( 'MBA_VERSION', '7.0.2' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

$tmp_uploads = sys_get_temp_dir() . '/sa_vision_test_' . getmypid();
@mkdir( $tmp_uploads, 0755, true );

class SA_Vision_WP_Error {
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
}
if ( ! class_exists( 'WP_Error' ) ) {
	class_alias( 'SA_Vision_WP_Error', 'WP_Error' );
}

$sa_test_options    = [];
$sa_test_transients = [];
$sa_test_cache      = [];
$sa_test_http_posts = [];
$sa_test_http_queue = [];
$sa_test_actions    = [];
$sa_test_filters    = [];

function is_wp_error( $t ) { return $t instanceof WP_Error || $t instanceof SA_Vision_WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return str_replace( "\r\n", "\n", trim( strip_tags( (string) $s ) ) ); }
function sanitize_hex_color( $c ) { return preg_match( '/^#[a-f0-9]{6}$/i', (string) $c ) ? $c : ''; }
function esc_url_raw( $u ) { return filter_var( $u, FILTER_VALIDATE_URL ) ? $u : ''; }
function wp_unslash( $v ) { return $v; }
function wp_json_encode( $d, $o = 0 ) { return json_encode( $d, $o ); }
function wp_parse_url( $u, $c = -1 ) { return -1 === $c ? parse_url( $u ) : parse_url( $u, $c ); }
function wp_generate_password( $len = 12, $s = false, $e = false ) { return substr( str_repeat( 'a1b2c3d4', 4 ), 0, (int) $len ); }
function wp_mkdir_p( $target ) { return is_dir( $target ) || @mkdir( $target, 0755, true ); }
function wp_upload_dir() { global $tmp_uploads; return [ 'basedir' => $tmp_uploads, 'error' => false ]; }
function add_action( $t, $cb, $p = 10 ) { global $sa_test_actions; $sa_test_actions[ $t ][] = $cb; }
function do_action( $t, ...$args ) {}
function add_filter( $t, $cb, $p = 10 ) {}
function apply_filters( $t, $v ) { return $v; }
function register_setting( ...$a ) {}
function add_settings_error( ...$a ) {}
function wp_cache_delete( $k, $g = '' ) { return true; }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function current_user_can( $cap ) { return false; }
function get_option( $n, $d = false ) { global $sa_test_options; return array_key_exists( $n, $sa_test_options ) ? $sa_test_options[ $n ] : $d; }
function update_option( $n, $v, $a = null ) { global $sa_test_options; $sa_test_options[ $n ] = $v; return true; }
function get_transient( $k ) { global $sa_test_transients; return array_key_exists( $k, $sa_test_transients ) ? $sa_test_transients[ $k ] : false; }
function set_transient( $k, $v, $e = 0 ) { global $sa_test_transients; $sa_test_transients[ $k ] = $v; return true; }
function delete_transient( $k ) { global $sa_test_transients; unset( $sa_test_transients[ $k ] ); return true; }
function wp_remote_post( $url, $args = [] ) {
	global $sa_test_http_posts, $sa_test_http_queue;
	$sa_test_http_posts[] = [ 'url' => $url, 'args' => $args ];
	return ! empty( $sa_test_http_queue ) ? array_shift( $sa_test_http_queue ) : new WP_Error( 'empty', 'no mock' );
}
function wp_remote_retrieve_response_code( $r ) { return (int) ( $r['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $r ) { return (string) ( $r['body'] ?? '' ); }

require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-gemini.php';
require_once ABSPATH . 'services/class-vision-media-service.php';

function sa702_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
}

echo "--- Smart Advisor 7.0.2 Vision & Protected Receipts Tests ---\n";

// 1) Sanitize preserves ollama_vision_model + gateway_vision_model & clamps receipt_retention_days
$san = SA_Settings::sanitize( [
	'provider'               => 'gateway',
	'ollama_url'             => 'http://127.0.0.1:11434/v1/chat/completions',
	'ollama_model'           => 'qwen2.5:1.5b',
	'ollama_vision_model'    => 'qwen2.5vl:3b',
	'gateway_vision_model'   => 'smart-image',
	'receipt_retention_days' => '21',
] );
sa702_assert( 'qwen2.5vl:3b' === $san['ollama_vision_model'], 'Vision model sanitized cleanly' );
sa702_assert( 'smart-image' === $san['gateway_vision_model'], 'Gateway vision model sanitized cleanly' );
sa702_assert( 21 === $san['receipt_retention_days'], 'Retention days sanitized cleanly' );

$san_default_gw_vision = SA_Settings::sanitize( [ 'provider' => 'gateway' ] );
sa702_assert( 'smart-image' === $san_default_gw_vision['gateway_vision_model'], 'Gateway vision model defaults to smart-image' );

$sa_test_options[ SA_Settings::OPTION ] = $san;
sa702_assert( 'qwen2.5vl:3b' === Core_Gemini::get_vision_model(), 'Core_Gemini::get_vision_model returns configured model' );
sa702_assert( 'smart-image' === Core_Gemini::get_gateway_vision_model(), 'Core_Gemini::get_gateway_vision_model returns smart-image' );

// 2) Feature 1 Product Search routes to Ollama vision model and writes ZERO disk files
$sample_png_b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$sa_test_http_posts = [];
$sa_test_http_queue = [
	[
		'response' => [ 'code' => 200 ],
		'body'     => json_encode( [
			'choices' => [ [ 'message' => [ 'content' => json_encode( [
				'kind'          => 'product',
				'product'       => [ 'query_ar' => 'ساعة يد جلد أسود', 'category' => 'ساعات', 'keywords' => [ 'ساعة', 'جلد' ], 'color' => 'أسود', 'brand' => '', 'style' => '' ],
				'reply_summary' => 'ساعة يد كلاسيكية سوداء',
			] ) ] ] ],
		] ),
	],
];

$prod_res = SA_Vision_Media_Service::process_chat_media( [
	'image_data' => 'data:image/png;base64,' . $sample_png_b64,
	'media_mode' => 'product',
] );
sa702_assert( ! is_wp_error( $prod_res ) && 'product' === ( $prod_res['kind'] ?? '' ), 'Feature 1 classified as product' );
sa702_assert( false === ( $prod_res['vision_meta']['stored'] ?? true ), 'Feature 1 marks stored = false' );
sa702_assert( ! is_dir( $tmp_uploads . '/sa-receipts-private' ), 'Feature 1 creates ZERO files or directories' );

$posted_body = json_decode( $sa_test_http_posts[0]['args']['body'] ?? '', true );
sa702_assert( 'qwen2.5vl:3b' === ( $posted_body['model'] ?? '' ), 'Vision call routed to qwen2.5vl:3b instead of 1.5b' );

// 3) Feature 3 Receipt OCR writes to locked directory with .htaccess, index.php, web.config and honors expiry purge
$sa_test_http_posts = [];
$sa_test_http_queue = [
	[
		'response' => [ 'code' => 200 ],
		'body'     => json_encode( [
			'choices' => [ [ 'message' => [ 'content' => json_encode( [
				'kind'    => 'receipt',
				'receipt' => [
					'provider'    => 'الكريمي',
					'amount'      => '15000',
					'currency'    => 'YER',
					'reference'   => 'REF998811',
					'date'        => '2026-12-08',
					'sender_name' => 'أحمد علي',
					'confidence'  => 'high',
				],
			] ) ] ] ],
		] ),
	],
];

$rcpt_res = SA_Vision_Media_Service::process_chat_media( [
	'image_data' => 'data:image/png;base64,' . $sample_png_b64,
	'media_mode' => 'auto',
] );
sa702_assert( ! is_wp_error( $rcpt_res ) && 'receipt' === ( $rcpt_res['kind'] ?? '' ), 'Feature 3 auto-detected receipt' );
sa702_assert( true === ( $rcpt_res['vision_meta']['stored'] ?? false ), 'Feature 3 stored protected receipt' );
sa702_assert( file_exists( $tmp_uploads . '/sa-receipts-private/.htaccess' ), '.htaccess lock created' );
sa702_assert( file_exists( $tmp_uploads . '/sa-receipts-private/index.php' ), 'index.php lock created' );
sa702_assert( file_exists( $tmp_uploads . '/sa-receipts-private/web.config' ), 'web.config lock created' );

$records = SA_Vision_Media_Service::get_receipt_records();
sa702_assert( 1 === count( $records ) && 'REF998811' === ( $records[0]['ocr']['reference'] ?? '' ), 'Receipt OCR stored cleanly' );

$purged = SA_Vision_Media_Service::purge_expired_receipts( true );
sa702_assert( $purged >= 1 && 0 === count( SA_Vision_Media_Service::get_receipt_records() ), 'Purge clears receipt files and index' );

// 4) Vision chain respects exact fallback order: Ollama/Qwen (qwen2.5vl:3b) -> NewAPI Gateway (smart-image) -> Gemini Direct
$sa_test_options[ SA_Settings::OPTION ] = SA_Settings::sanitize( [
	'provider'               => 'gateway',
	'gateway_url'            => 'https://gw.example.com/v1/chat/completions',
	'gateway_key'            => 'sk-gw-test',
	'model'                  => 'smart-advisor',
	'gateway_vision_model'   => 'smart-image',
	'ollama_url'             => 'http://127.0.0.1:11434/v1/chat/completions',
	'ollama_model'           => 'qwen2.5:1.5b',
	'ollama_vision_model'    => 'qwen2.5vl:3b',
	'api_key'                => 'AIzaTestVisionGemini123',
	'receipt_retention_days' => '14',
] );
Core_Gemini::reset_all_circuits();
$sa_test_http_posts = [];
$sa_test_http_queue = [
	new WP_Error( 'http_request_failed', 'Ollama timeout' ),
	new WP_Error( 'http_request_failed', 'Gateway timeout' ),
	[
		'response' => [ 'code' => 200 ],
		'body'     => json_encode( [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => '{"kind":"product","product":{"query_ar":"حذاء رياضي"}}' ] ] ] ] ] ] ),
	],
];
$order_res = Core_Gemini::analyze_image( $sample_png_b64, 'image/png', 'صف المنتج' );
sa702_assert( ! is_wp_error( $order_res ) && 3 === count( $sa_test_http_posts ), 'Vision calls all 3 providers in fallback chain when earlier steps fail' );
sa702_assert( false !== strpos( $sa_test_http_posts[0]['url'], '127.0.0.1:11434' ), '1st Vision attempt hits Ollama/Qwen (qwen2.5vl:3b)' );
sa702_assert( false !== strpos( $sa_test_http_posts[1]['url'], 'gw.example.com' ), '2nd Vision attempt hits NewAPI Gateway backup' );
$gw_vision_body = json_decode( $sa_test_http_posts[1]['args']['body'] ?? '', true );
sa702_assert( 'smart-image' === ( $gw_vision_body['model'] ?? '' ), 'Gateway backup uses dedicated gateway_vision_model (smart-image) instead of smart-advisor' );
sa702_assert( false !== strpos( $sa_test_http_posts[2]['url'], 'generativelanguage.googleapis.com' ), '3rd Vision attempt hits Gemini Direct' );

// 5) When qwen2.5vl:3b fails and Gateway succeeds, Gateway Vision returns result cleanly with smart-image
Core_Gemini::reset_all_circuits();
$sa_test_http_posts = [];
$sa_test_http_queue = [
	new WP_Error( 'http_request_failed', 'Ollama unavailable' ),
	[
		'response' => [ 'code' => 200 ],
		'body'     => json_encode( [
			'choices' => [ [ 'message' => [ 'content' => '{"kind":"product","product":{"query_ar":"حقيبة جلد"}}' ] ] ],
		] ),
	],
];
$gw_fallback_res = Core_Gemini::analyze_image( $sample_png_b64, 'image/png', 'صف المنتج' );
sa702_assert( ! is_wp_error( $gw_fallback_res ) && 2 === count( $sa_test_http_posts ), 'Stops at Gateway Vision backup when qwen2.5vl:3b fails and Gateway succeeds' );
$gw_trace = Core_Gemini::get_last_trace();
sa702_assert( 'smart-image' === ( $gw_trace['engine'] ?? '' ) && ! empty( $gw_trace['fallback_triggered'] ), 'Trace records smart-image and fallback_triggered = true' );

echo "PASS: All Smart Advisor 7.0.2 Vision & Protected Receipts checks passed.\n";
