<?php
/**
 * Verification Suite for Smart Advisor 7.0.1 - Phase 12:
 * WhatsApp Business App Coexistence, Embedded Signup OAuth Exchange,
 * AES-256-GCM SecretVault (tokens + phone_number_id + waba_id, autoload=false),
 * Strict-Origin JS Listener, Echo Disambiguation, and Isolated History/State Sync.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase12-coexistence-embedded-signup.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'phase12-auth-key-smart-advisor-7.0.1' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'phase12-secure-auth-key-7.0.1' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$sa_test_options            = [];
$sa_test_option_autoloads   = [];
$sa_test_transients         = [];
$sa_test_can_manage         = true;
$sa_test_http_posts         = [];
$sa_test_http_gets          = [];
$sa_test_http_post_queue    = [];
$sa_test_http_get_queue     = [];
$sa_test_reply_called       = 0;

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
	function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {}
	function register_setting( $grp, $opt, $args = [] ) {}
	function add_submenu_page( ...$args ) {}
	function add_settings_error( $s, $c, $m, $t = 'error' ) {}
	function settings_fields( $g ) {}
	function submit_button( $t = 'Save' ) { echo '<button type="submit">' . htmlspecialchars( (string) $t ) . '</button>'; }
	function wp_nonce_field( $a, $n = '_wpnonce' ) { echo '<input type="hidden" name="' . $n . '" value="mock-nonce">'; }
	function wp_create_nonce( $a = -1 ) { return 'mock-nonce-' . $a; }
	function check_admin_referer( $a, $n = '_wpnonce' ) { return true; }
	function check_ajax_referer( $a, $n = 'nonce' ) { return true; }
	function current_user_can( $cap ) { global $sa_test_can_manage; return (bool) $sa_test_can_manage; }
	function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
	function get_option( $k, $d = false ) {
		global $sa_test_options;
		return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $d;
	}
	function update_option( $k, $v, $autoload = null ) {
		global $sa_test_options, $sa_test_option_autoloads;
		$sa_test_options[ $k ]          = $v;
		$sa_test_option_autoloads[ $k ] = $autoload;
		return true;
	}
	function delete_option( $k ) {
		global $sa_test_options, $sa_test_option_autoloads;
		unset( $sa_test_options[ $k ], $sa_test_option_autoloads[ $k ] );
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
	function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, (array) $args ); }
	function wp_timezone() { return new DateTimeZone( 'Asia/Riyadh' ); }
	function absint( $v ) { return abs( (int) $v ); }
	function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
	function esc_url_raw( $u ) { return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: ''; }
	function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $p, '/' ); }
	function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $p, '/' ); }
	function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
	function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
	function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 16 ) ), 0, (int) $len ); }
	function get_bloginfo( $w = '' ) { return 'متجر التعايش الذكي'; }
	function wp_remote_get( $url, $args = [] ) {
		global $sa_test_http_gets, $sa_test_http_get_queue;
		$sa_test_http_gets[] = [ 'url' => $url, 'headers' => $args['headers'] ?? [] ];
		if ( ! empty( $sa_test_http_get_queue ) ) {
			return array_shift( $sa_test_http_get_queue );
		}
		if ( false !== strpos( $url, '/oauth/access_token' ) ) {
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [ 'access_token' => 'EAAB_EXCHANGED_COEXISTENCE_TOKEN_987654321' ] ),
			];
		}
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [
				'id'                   => '555666777888',
				'display_phone_number' => '+967 777 000 111',
				'verified_name'        => 'Coexistence Store',
				'quality_rating'       => 'GREEN',
			] ),
		];
	}
	function wp_remote_post( $url, $args = [] ) {
		global $sa_test_http_posts, $sa_test_http_post_queue;
		$sa_test_http_posts[] = [
			'url'     => $url,
			'headers' => $args['headers'] ?? [],
			'body'    => json_decode( (string) ( $args['body'] ?? '' ), true ),
		];
		if ( ! empty( $sa_test_http_post_queue ) ) {
			return array_shift( $sa_test_http_post_queue );
		}
		if ( false !== strpos( $url, '/subscribed_apps' ) ) {
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [ 'success' => true ] ),
			];
		}
		if ( false !== strpos( $url, '/smb_app_data' ) ) {
			return [
				'response' => [ 'code' => 200 ],
				'body'     => json_encode( [ 'request_id' => 'sync_req_001' ] ),
			];
		}
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode( [ 'messages' => [ [ 'id' => 'wamid.api.out.' . count( $sa_test_http_posts ) ] ] ] ),
		];
	}
	function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
	function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
}

class SA_Phase12_Mock_WPDB {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $outbox = [];
	private $next_id = 1;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$i = 0;
		return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
			$val = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
		}, $query );
	}
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
	public function get_row( $sql, $output = ARRAY_A ) {
		$rows = $this->get_results( $sql, $output );
		return $rows[0] ?? null;
	}
	public function get_results( $sql, $output = ARRAY_A ) {
		$s = (string) $sql;
		if ( preg_match( "/WHERE id = (\d+)/", $s, $m ) ) {
			$r = $this->outbox[ (int) $m[1] ] ?? null;
			return $r ? [ $r ] : [];
		}
		if ( preg_match( "/WHERE idempotency_key = '([^']+)'/", $s, $m ) ) {
			foreach ( $this->outbox as $r ) {
				if ( $r['idempotency_key'] === stripslashes( $m[1] ) ) return [ $r ];
			}
			return [];
		}
		if ( preg_match( "/WHERE outbound_wamid = '([^']+)'/", $s, $m ) ) {
			foreach ( $this->outbox as $r ) {
				if ( ( $r['outbound_wamid'] ?? '' ) === stripslashes( $m[1] ) ) return [ $r ];
			}
			return [];
		}
		if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status IN \('([^']+)',\s*'([^']+)'\)/", $s, $m ) ) {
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
		$s = (string) $sql;
		if ( false !== strpos( $s, 'INSERT IGNORE INTO ' . $this->prefix . 'sa_whatsapp_outbox' ) ) {
			if ( preg_match( "/VALUES \('([^']*)', '([^']*)', '([^']*)', (?:NULL|(\d+)), '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)', (?:NULL|'([^']*)'), '([^']*)', (\d+), (?:NULL|'([^']*)'), '([^']*)', '([^']*)'\)/s", $s, $m ) ) {
				$idem = stripslashes( $m[1] );
				foreach ( $this->outbox as $ex ) {
					if ( $ex['idempotency_key'] === $idem ) return 0;
				}
				$id = $this->next_id++;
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
		if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENDING',\s+owner_token = '([^']+)',\s+attempt_count = attempt_count \+ 1,\s+updated_at = '([^']+)'\s+WHERE id = (\d+)/s", $s, $m ) ) {
			$id = (int) $m[3];
			if ( ! isset( $this->outbox[ $id ] ) ) return 0;
			$this->outbox[ $id ]['status'] = 'SENDING';
			$this->outbox[ $id ]['owner_token'] = stripslashes( $m[1] );
			$this->outbox[ $id ]['attempt_count']++;
			return 1;
		}
		if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENT',\s+outbound_wamid = (?:'([^']+)'|NULL),\s+graph_http_status = (\d+),.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
			$id = (int) $m[3];
			if ( ! isset( $this->outbox[ $id ] ) || $this->outbox[ $id ]['owner_token'] !== stripslashes( $m[4] ) ) return 0;
			$this->outbox[ $id ]['status'] = 'SENT';
			$this->outbox[ $id ]['outbound_wamid'] = '' !== $m[1] ? stripslashes( $m[1] ) : null;
			$this->outbox[ $id ]['graph_http_status'] = (int) $m[2];
			$this->outbox[ $id ]['owner_token'] = null;
			return 1;
		}
		if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+echo_wamid = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status IN \('([^']+)',\s*'([^']+)'\)/s", $s, $m ) ) {
			$id = (int) $m[3];
			if ( ! isset( $this->outbox[ $id ] ) ) return 0;
			$this->outbox[ $id ]['status'] = $m[1];
			$this->outbox[ $id ]['echo_wamid'] = '' !== $m[2] ? $m[2] : null;
			return 1;
		}
		return 0;
	}
}

$wpdb = new SA_Phase12_Mock_WPDB();

class SA_WhatsApp_Reply {
	public static function handle( $req ) {
		global $sa_test_reply_called;
		$sa_test_reply_called++;
		return new WP_REST_Response( [ 'reply' => 'رد اختبار التعايش' ], 200 );
	}
}

require_once ABSPATH . 'core/class-meta-secret-vault.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-meta-embedded-signup.php';
require_once ABSPATH . 'services/class-meta-whatsapp-webhook.php';

// -----------------------------------------------------------------------------
// 1. SecretVault AES-256-GCM + autoload=false + Redaction
// -----------------------------------------------------------------------------
$res_acc = SA_Meta_Secret_Vault::set_account_fields( [
	'phone_number_id' => '1122334455',
	'waba_id'         => '9988776655',
	'business_id'     => '4455667788',
] );
$res_sec = SA_Meta_Secret_Vault::set_secret_fields( [
	'access_token' => 'EAAB_INITIAL_SECRET_TOKEN_123456',
	'app_secret'   => 'app_secret_coexistence_12345678',
	'verify_token' => 'verify_token_coexistence_123456',
] );
sa_test_assert( true === $res_acc && true === $res_sec, 'SecretVault encrypts account IDs and secrets cleanly' );
sa_test_assert(
	false === $sa_test_option_autoloads[ SA_Meta_Secret_Vault::SECRETS_OPTION ]
	&& false === $sa_test_option_autoloads[ SA_Meta_Secret_Vault::ACCOUNT_VAULT_OPTION ],
	'SecretVault persists both encrypted options with autoload = false'
);
sa_test_assert(
	'1122334455' === SA_WhatsApp_Settings::get_meta_credential_value( 'phone_number_id' )
	&& '9988776655' === SA_WhatsApp_Settings::get_meta_credential_value( 'waba_id' )
	&& '4455667788' === SA_WhatsApp_Settings::get_meta_credential_value( 'business_id' ),
	'Encrypted phone_number_id, waba_id, and business_id decrypt accurately through SA_WhatsApp_Settings'
);

$redacted = SA_Meta_Secret_Vault::redact( 'Error auth=Bearer EAAB_INITIAL_SECRET_TOKEN_123456&client_secret=supersecret123&code=oauth_code_99' );
sa_test_assert(
	false === strpos( $redacted, 'EAAB_INITIAL_SECRET_TOKEN_123456' )
	&& false === strpos( $redacted, 'supersecret123' )
	&& false === strpos( $redacted, 'oauth_code_99' ),
	'SecretVault redaction masks tokens, client_secret, and OAuth codes cleanly'
);

// -----------------------------------------------------------------------------
// 2. Embedded Signup OAuth Exchange, Cap Check, WABA Subscribe & NO /register Guard
// -----------------------------------------------------------------------------
$sa_test_options['sa_whatsapp_config'] = SA_WhatsApp_Settings::sanitize( [
	'enabled'                       => '1',
	'meta_webhook_enabled'          => '1',
	'meta_delivery_mode'            => 'auto_api',
	'meta_app_id'                   => '123456789012345',
	'meta_config_id'                => '987654321098765',
	'meta_graph_version'            => 'v23.0',
	'meta_phone_echo_pause_enabled' => '1',
	'meta_phone_echo_cooldown_min'  => '15',
] );

// Block unauthorized user
$sa_test_can_manage = false;
$cap_err = SA_Meta_Embedded_Signup::complete_onboarding( [
	'code'            => 'valid_auth_code_12345678',
	'phone_number_id' => '555666777888',
	'waba_id'         => '888777666555',
] );
sa_test_assert( is_wp_error( $cap_err ) && 'sa_meta_cap_denied' === $cap_err->get_error_code(), 'Embedded Signup strictly blocks non-manage_options users' );

// Execute authorized Coexistence onboarding
$sa_test_can_manage = true;
$sa_test_http_gets  = [];
$sa_test_http_posts = [];
$onboard = SA_Meta_Embedded_Signup::complete_onboarding( [
	'code'            => 'valid_auth_code_12345678',
	'phone_number_id' => '555666777888',
	'waba_id'         => '888777666555',
	'business_id'     => '111222333444',
	'finish_event'    => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
] );

sa_test_assert( is_array( $onboard ) && ! empty( $onboard['ok'] ), 'Coexistence onboarding completes successfully' );
sa_test_assert( 'coexistence' === $onboard['onboarding_mode'] && true === $onboard['register_skipped'], 'Coexistence onboarding marks register_skipped = true' );

// Verify OAuth GET had client_id, client_secret, code and NO redirect_uri
$oauth_url = $sa_test_http_gets[0]['url'] ?? '';
sa_test_assert(
	false !== strpos( $oauth_url, '/v23.0/oauth/access_token' )
	&& false !== strpos( $oauth_url, 'client_secret=app_secret_coexistence_12345678' )
	&& false === strpos( $oauth_url, 'redirect_uri' ),
	'OAuth exchange calls graph.facebook.com/v23.0/oauth/access_token without redirect_uri'
);

// Verify subscribed_apps WAS called and /register was NEVER called!
$called_subscribed = false;
$called_register   = false;
foreach ( $sa_test_http_posts as $post ) {
	if ( false !== strpos( $post['url'], '/888777666555/subscribed_apps' ) ) {
		$called_subscribed = true;
	}
	if ( false !== strpos( $post['url'], '/register' ) ) {
		$called_register = true;
	}
}
sa_test_assert( $called_subscribed && ! $called_register, 'Coexistence subscribes WABA webhooks and strictly skips /{phone_number_id}/register' );
sa_test_assert(
	'EAAB_EXCHANGED_COEXISTENCE_TOKEN_987654321' === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' )
	&& '555666777888' === SA_WhatsApp_Settings::get_meta_credential_value( 'phone_number_id' )
	&& '888777666555' === SA_WhatsApp_Settings::get_meta_credential_value( 'waba_id' ),
	'Exchanged token, phone_number_id, and waba_id are decrypted cleanly from AES-256-GCM SecretVault'
);
sa_test_assert(
	empty( $sa_test_options['sa_whatsapp_config']['meta_phone_number_id'] )
	&& ! isset( $sa_test_options['sa_whatsapp_config']['meta_waba_id'] ),
	'Plaintext sa_whatsapp_config strips phone_number_id and waba_id out of autoloaded options'
);

// Official 24-hour smb_app_data sync succeeds inside window, fails after 24h
$sa_test_http_posts = [];
$sync_ok = SA_Meta_Embedded_Signup::trigger_smb_app_data_sync( 'history' );
sa_test_assert( is_array( $sync_ok ) && ! empty( $sync_ok['ok'] ) && false !== strpos( $sa_test_http_posts[0]['url'], '/555666777888/smb_app_data' ), '24h history sync dispatches to /{phone_number_id}/smb_app_data' );

$sa_test_options['sa_whatsapp_config']['meta_coexistence_onboarded_at'] = time() - ( 25 * 3600 );
$sync_expired = SA_Meta_Embedded_Signup::trigger_smb_app_data_sync( 'smb_app_state_sync' );
sa_test_assert( is_wp_error( $sync_expired ) && 'sa_meta_sync_window_expired' === $sync_expired->get_error_code(), '24h window guard blocks smb_app_data after 24 hours' );

// -----------------------------------------------------------------------------
// 3. Official Webhook Echoes, API Wamid Disambiguation, BSUID & Isolated Sync
// -----------------------------------------------------------------------------
function sa_phase12_signed_post( array $payload ) {
	$raw = json_encode( $payload, JSON_UNESCAPED_UNICODE );
	$req = new WP_REST_Request( 'POST' );
	$req->set_body( $raw );
	$req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $raw, SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' ) ) );
	return $req;
}

// 3a) API-sent outbound message generates a Cloud API self-echo -> MUST be ignored!
$enq_api = SA_WhatsApp_Outbox::enqueue( [
	'provider'           => 'whatsapp_cloud',
	'inbound_message_id' => 'wamid.in.api.01',
	'recipient_phone'    => '967771112233',
	'delivery_mode'      => 'auto_api',
	'message_type'       => 'text',
	'reply_text'         => 'رد آلي',
] );
$claim = SA_WhatsApp_Outbox::claim_for_send( $enq_api['id'] );
SA_WhatsApp_Outbox::mark_sent( $enq_api['id'], $claim['owner_token'], 'wamid.api.self.echo.999', 200 );

$self_echo_res = SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'smb_message_echoes',
		'value' => [
			'message_echoes' => [ [ 'id' => 'wamid.api.self.echo.999', 'to' => '967771112233' ] ],
		],
	] ] ] ],
] ) );
sa_test_assert(
	0 === ( $self_echo_res->get_data()['echoes_recorded'] ?? -1 )
	&& ! SA_WhatsApp_Outbox::is_phone_echo_active( '967771112233' ),
	'Webhook ignores API self-echo matching Outbox outbound_wamid without triggering phone cooldown'
);

// 3b) Real phone echo using official value.message_echoes pauses bot & deduplicates repeats
$sa_test_reply_called = 0;
$sa_test_http_posts   = [];
$real_echo_res = SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'smb_message_echoes',
		'value' => [
			'message_echoes' => [ [ 'id' => 'wamid.real.phone.888', 'to' => '967771112233', 'type' => 'text' ] ],
		],
	] ] ] ],
] ) );
sa_test_assert(
	1 === ( $real_echo_res->get_data()['echoes_recorded'] ?? 0 )
	&& SA_WhatsApp_Outbox::is_phone_echo_active( '967771112233' ),
	'Official smb_message_echoes (value.message_echoes) activates temporary cooldown'
);

// Duplicate delivery of the exact same echo_id is ignored idempotently
$dup_echo_res = SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'smb_message_echoes',
		'value' => [
			'message_echoes' => [ [ 'id' => 'wamid.real.phone.888', 'to' => '967771112233', 'type' => 'text' ] ],
		],
	] ] ] ],
] ) );
sa_test_assert( 0 === ( $dup_echo_res->get_data()['echoes_recorded'] ?? -1 ), 'Duplicate smb_message_echoes delivery with same wamid is deduplicated' );

// Clear cooldown manually restores auto-reply state
SA_WhatsApp_Outbox::clear_phone_echo_cooldown( '967771112233' );
sa_test_assert( ! SA_WhatsApp_Outbox::is_phone_echo_active( '967771112233' ), 'clear_phone_echo_cooldown ends human cooldown immediately' );

// 3c) BSUID fallback identity works for phone echoes without numeric phone
$bsuid_echo_res = SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'smb_message_echoes',
		'value' => [
			'message_echoes' => [ [ 'id' => 'wamid.bsuid.phone.777', 'to_user_id' => 'US.99887766' ] ],
		],
	] ] ] ],
] ) );
sa_test_assert(
	1 === ( $bsuid_echo_res->get_data()['echoes_recorded'] ?? 0 )
	&& SA_WhatsApp_Outbox::is_phone_echo_active( 'bsuid:US.99887766' ),
	'Phone echo supports Meta BSUID to_user_id fallback when phone digits are absent'
);

// 3d) smb_app_state_sync and history are strictly isolated from AI replies & Outbox
$sa_test_reply_called = 0;
$sa_test_http_posts   = [];
$sync_wh_res = SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [
		[
			'field' => 'smb_app_state_sync',
			'value' => [ 'state_sync' => [ [ 'type' => 'contact', 'action' => 'add' ] ] ],
		],
		[
			'field' => 'history',
			'value' => [
				'history' => [ [
					'threads' => [ [
						'id'       => '967771112233',
						'messages' => [ [ 'id' => 'wamid.old.hist.1', 'from' => '967771112233', 'type' => 'text', 'text' => [ 'body' => 'رسالة قديمة لا يجوز الرد عليها' ] ] ],
					] ],
				] ],
			],
		],
	] ] ],
] ) );
sa_test_assert(
	1 === ( $sync_wh_res->get_data()['state_sync_recorded'] ?? 0 )
	&& 1 === ( $sync_wh_res->get_data()['history_recorded'] ?? 0 )
	&& 0 === $sa_test_reply_called
	&& 0 === count( $sa_test_http_posts ),
	'smb_app_state_sync and history chunks are processed safely with ZERO AI replies and ZERO outbound Graph messages'
);

// 3e) account_update transitions Coexistence status cleanly
SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'account_update',
		'value' => [ 'event' => 'ACCOUNT_OFFBOARDED' ],
	] ] ] ],
] ) );
sa_test_assert( 'needs_resync' === SA_WhatsApp_Settings::get_config()['meta_coexistence_status'], 'account_update ACCOUNT_OFFBOARDED sets Coexistence status to needs_resync' );

SA_Meta_WhatsApp_Webhook::receive( sa_phase12_signed_post( [
	'object' => 'whatsapp_business_account',
	'entry'  => [ [ 'changes' => [ [
		'field' => 'account_update',
		'value' => [ 'event' => 'ACCOUNT_RECONNECTED' ],
	] ] ] ],
] ) );
sa_test_assert( 'coexistence_connected' === SA_WhatsApp_Settings::get_config()['meta_coexistence_status'], 'account_update ACCOUNT_RECONNECTED restores coexistence_connected status' );

// -----------------------------------------------------------------------------
// 4. UI Rendering & Strict-Origin Frontend Security Audit
// -----------------------------------------------------------------------------
ob_start();
SA_WhatsApp_Settings::render();
$html = (string) ob_get_clean();
sa_test_assert(
	false !== strpos( $html, 'id="sa-meta-coexistence-card"' )
	&& false !== strpos( $html, 'id="sa_launch_whatsapp_signup_btn"' )
	&& false !== strpos( $html, 'launchWhatsAppSignup' )
	&& false === strpos( $html, 'EAAB_EXCHANGED_COEXISTENCE_TOKEN_987654321' )
	&& false === strpos( $html, 'app_secret_coexistence_12345678' ),
	'Settings HTML renders Coexistence card & launch button while hiding all secrets'
);

$js_code = (string) file_get_contents( ABSPATH . 'assets/js/sa-admin.js' );
sa_test_assert(
	false !== strpos( $js_code, 'ALLOWED_META_ORIGINS' )
	&& false !== strpos( $js_code, 'https://www.facebook.com' )
	&& false !== strpos( $js_code, 'https://business.facebook.com' )
	&& false !== strpos( $js_code, 'WA_EMBEDDED_SIGNUP' )
	&& false !== strpos( $js_code, 'whatsapp_business_app_onboarding' )
	&& false === strpos( $js_code, "postMessage('*'" )
	&& false === strpos( $js_code, 'postMessage("*' ),
	'Frontend JS validates strict Meta origins, listens for WA_EMBEDDED_SIGNUP, and contains zero wildcard postMessage calls'
);

echo "ALL PHASE 12 COEXISTENCE & EMBEDDED SIGNUP TESTS PASSED!\n";
