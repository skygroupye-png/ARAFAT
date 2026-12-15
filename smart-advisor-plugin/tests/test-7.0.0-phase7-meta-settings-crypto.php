<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 7:
 * Meta WhatsApp Cloud API Settings UI, AES-256-GCM + HKDF Secret Encryption,
 * autoload=false Storage, wp-config.php Precedence vs DB Fallback,
 * Blank Preservation, Rotation, Independent Deletion, Read-Only Connection Test,
 * Capability/Nonce/Validation Guards, and Zero-Leak Redaction.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase7-meta-settings-crypto.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'sa-phase7-auth-key-material-2026' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
    define( 'SECURE_AUTH_KEY', 'sa-phase7-secure-auth-key-material-2026' );
}
if ( ! defined( 'AUTH_SALT' ) ) {
    define( 'AUTH_SALT', 'sa-phase7-auth-salt-material-2026' );
}
if ( ! defined( 'SECURE_AUTH_SALT' ) ) {
    define( 'SECURE_AUTH_SALT', 'sa-phase7-secure-auth-salt-material-2026' );
}
// Legacy Verify Token is migrated once into encrypted DB storage; DB becomes its settings source.
if ( ! defined( 'SA_META_WA_VERIFY_TOKEN' ) ) {
    define( 'SA_META_WA_VERIFY_TOKEN', 'verify_token_phase7_unchanged' );
}

$sa_test_options         = [];
$sa_test_option_autoload = [];
$sa_test_user_meta       = [];
$sa_test_transients      = [];
$sa_test_settings_errors = [];
$sa_test_http_posts      = [];
$sa_test_http_gets       = [];
$sa_test_http_get_queue  = [];
$sa_test_can_manage      = true;
$sa_test_ajax_valid      = true;

class SA_Phase7_Ajax_Exit extends RuntimeException {
    public $ok;
    public $data;
    public $status;
    public function __construct( $ok, $data, $status = 200 ) {
        parent::__construct( 'ajax_exit' );
        $this->ok     = (bool) $ok;
        $this->data   = $data;
        $this->status = (int) $status;
    }
}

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
        public function __construct( $method = 'GET', $route = '' ) {
            $this->method = $method;
            $this->route  = $route;
        }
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
    function check_ajax_referer( $action, $query_arg = false ) {
        global $sa_test_ajax_valid;
        if ( ! $sa_test_ajax_valid ) {
            throw new SA_Phase7_Ajax_Exit( false, [ 'message' => 'invalid_nonce' ], 403 );
        }
        return 1;
    }
    function wp_send_json_success( $data = null, $status_code = 200 ) {
        throw new SA_Phase7_Ajax_Exit( true, $data, $status_code ?: 200 );
    }
    function wp_send_json_error( $data = null, $status_code = 400 ) {
        throw new SA_Phase7_Ajax_Exit( false, $data, $status_code ?: 400 );
    }
    function add_action( $tag, $cb, $p = 10, $args = 1 ) {}
    function add_filter( $tag, $cb, $p = 10, $args = 1 ) {}
    function has_filter( $tag, $cb = false ) { return false; }
    function remove_filter( $tag, $cb, $p = 10 ) { return true; }
    function register_setting( $grp, $opt, $args = [] ) {}
    function add_submenu_page( $p, $pt, $mt, $c, $sl, $cb ) {}
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( $ts, $rec, $hook ) { return true; }
    function register_rest_route( $ns, $route, $args ) {}
    function absint( $v ) { return abs( (int) $v ); }
    function wp_unslash( $v ) { return $v; }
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
    function rest_url( $path = '' ) { return 'https://shop.example.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://shop.example.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = '' ) { return 'متجر التجربة'; }
    function add_settings_error( $setting, $code, $message, $type = 'error' ) {
        global $sa_test_settings_errors;
        $sa_test_settings_errors[] = [
            'setting' => $setting,
            'code'    => $code,
            'message' => $message,
            'type'    => $type,
        ];
    }
    function settings_errors() {}
    function get_option( $k, $default = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $default;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_test_options, $sa_test_option_autoload;
        $sa_test_options[ $k ]         = $v;
        $sa_test_option_autoload[ $k ] = $autoload;
        return true;
    }
    function delete_option( $k ) {
        global $sa_test_options, $sa_test_option_autoload;
        unset( $sa_test_options[ $k ], $sa_test_option_autoload[ $k ] );
        return true;
    }
    function get_user_meta( $uid, $k, $single = false ) {
        global $sa_test_user_meta;
        $v = $sa_test_user_meta[ $uid ][ $k ] ?? '';
        return $single ? $v : [ $v ];
    }
    function update_user_meta( $uid, $k, $v ) {
        global $sa_test_user_meta;
        $sa_test_user_meta[ $uid ][ $k ] = $v;
        return true;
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
    function wp_remote_get( $url, $args = [] ) {
        global $sa_test_http_gets, $sa_test_http_get_queue;
        $sa_test_http_gets[] = [
            'url'     => $url,
            'headers' => $args['headers'] ?? [],
        ];
        if ( ! empty( $sa_test_http_get_queue ) ) {
            return array_shift( $sa_test_http_get_queue );
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [
                'id'                   => '998877665544',
                'display_phone_number' => '+967 777 123 456',
                'verified_name'        => 'Smart Store',
                'quality_rating'       => 'GREEN',
            ] ),
        ];
    }
    function wp_remote_post( $url, $args = [] ) {
        global $sa_test_http_posts;
        $sa_test_http_posts[] = [
            'url'     => $url,
            'headers' => $args['headers'] ?? [],
            'body'    => json_decode( (string) ( $args['body'] ?? '' ), true ),
        ];
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [ 'messages' => [ [ 'id' => 'wamid.p7.' . count( $sa_test_http_posts ) ] ] ] ),
        ];
    }
    function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
    function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
}

class SA_Customer_Service_Settings {
    public static function get_config() {
        return [ 'enabled' => 1 ];
    }
}

class SA_WhatsApp_Reply {
    public static function handle( $req ) {
        return new WP_REST_Response( [ 'reply' => 'أهلاً بك!' ], 200 );
    }
}

class SA_Phase7_Mock_WPDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $insert_id = 0;
    public $outbox = [];
    private $next_id = 1;

    public function get_col_charset( $table, $col ) { return 'utf8mb4'; }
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
        $s = (string) $sql;
        if ( preg_match( "/WHERE id = (\d+)/", $s, $m ) ) {
            $id = (int) $m[1];
            return isset( $this->outbox[ $id ] ) ? [ $this->outbox[ $id ] ] : [];
        }
        if ( preg_match( "/WHERE idempotency_key = '([^']+)'/", $s, $m ) ) {
            foreach ( $this->outbox as $r ) {
                if ( $r['idempotency_key'] === stripslashes( $m[1] ) ) return [ $r ];
            }
            return [];
        }
        return [];
    }
    public function query( $sql ) {
        $s = (string) $sql;
        if ( false !== strpos( $s, 'INSERT IGNORE INTO ' . $this->prefix . 'sa_whatsapp_outbox' ) ) {
            if ( preg_match( "/VALUES \('([^']*)', '([^']*)', '([^']*)', (?:NULL|(\d+)), '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)', (?:NULL|'([^']*)'), '([^']*)', (\d+), (?:NULL|'([^']*)'), '([^']*)', '([^']*)'\)/s", $s, $m ) ) {
                $idem = stripslashes( $m[1] );
                foreach ( $this->outbox as $r ) {
                    if ( $r['idempotency_key'] === $idem ) return 0;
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
            $this->outbox[ $id ]['status']      = 'SENDING';
            $this->outbox[ $id ]['owner_token'] = stripslashes( $m[1] );
            $this->outbox[ $id ]['attempt_count']++;
            return 1;
        }
        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENT',\s+outbound_wamid = (?:'([^']+)'|NULL),\s+graph_http_status = (\d+),.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) || $this->outbox[ $id ]['owner_token'] !== stripslashes( $m[4] ) ) return 0;
            $this->outbox[ $id ]['status']         = 'SENT';
            $this->outbox[ $id ]['outbound_wamid'] = '' !== $m[1] ? stripslashes( $m[1] ) : null;
            $this->outbox[ $id ]['owner_token']    = null;
            return 1;
        }
        return 0;
    }
}

$wpdb = new SA_Phase7_Mock_WPDB();

require_once ABSPATH . 'core/class-settings.php';
require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-meta-whatsapp-webhook.php';

// Helper mimicking WordPress options.php save cycle (sanitize_callback -> update_option with autoload=false).
function sa_phase7_submit_form( array $fields ) {
    global $sa_test_options, $sa_test_settings_errors;
    $sa_test_settings_errors = [];
    $payload = array_merge( [ '_sa_form_submit' => 1, 'enabled' => 1, 'meta_webhook_enabled' => 1 ], $fields );
    $clean   = SA_WhatsApp_Settings::sanitize( $payload );
    update_option( SA_WhatsApp_Settings::OPTION, $clean, false );
    return $clean;
}

// -----------------------------------------------------------------------------
// 1. AES-256-GCM Support, Encryption, Decryption, AAD & Tamper Detection
// -----------------------------------------------------------------------------
sa_test_assert(
    SA_WhatsApp_Settings::is_aes_256_gcm_supported(),
    'AES-256-GCM cryptographic primitive is available in PHP runtime'
);

$secret_tok = 'EAABsbCS1iHgBAPhase7SecretTokenXYZ987654321';
$secret_app = 'appsec_phase7_abcdef1234567890';

$enc_tok = SA_WhatsApp_Settings::encrypt_meta_secret( $secret_tok, 'access_token' );
sa_test_assert(
    is_array( $enc_tok ) && 1 === ( $enc_tok['v'] ?? 0 ) && false !== strpos( (string) ( $enc_tok['alg'] ?? '' ), 'aes-256-gcm' ),
    'encrypt_meta_secret produces AES-256-GCM versioned envelope'
);
sa_test_assert(
    false === strpos( json_encode( $enc_tok ), $secret_tok ),
    'Encrypted envelope contains zero plaintext token'
);
sa_test_assert(
    $secret_tok === SA_WhatsApp_Settings::decrypt_meta_secret( $enc_tok, 'access_token' ),
    'decrypt_meta_secret faithfully recovers original plaintext for access_token'
);
sa_test_assert(
    is_wp_error( SA_WhatsApp_Settings::decrypt_meta_secret( $enc_tok, 'app_secret' ) ),
    'AAD binding prevents ciphertext from decrypting under a different field name'
);

$tampered_tok       = $enc_tok;
$tampered_tok['ct'] = base64_encode( strrev( base64_decode( $enc_tok['ct'] ) ) );
sa_test_assert(
    is_wp_error( SA_WhatsApp_Settings::decrypt_meta_secret( $tampered_tok, 'access_token' ) ),
    'GCM authentication tag rejects tampered ciphertext'
);

// -----------------------------------------------------------------------------
// 2. Validation & Capability Checks on Save
// -----------------------------------------------------------------------------
$sa_test_can_manage = false;
sa_phase7_submit_form( [
    'meta_phone_number_id' => '998877665544',
    'meta_access_token'    => $secret_tok,
    'meta_app_secret'      => $secret_app,
] );
sa_test_assert(
    ! empty( $sa_test_settings_errors ) && 'sa_meta_cap_denied' === $sa_test_settings_errors[0]['code'],
    'Unauthorized user (!manage_options) is blocked from modifying Meta Cloud API credentials'
);
sa_test_assert(
    empty( $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ] ),
    'Blocked save writes no encrypted secrets'
);

$sa_test_can_manage = true;
sa_phase7_submit_form( [
    'meta_phone_number_id' => 'invalid-letters!',
    'meta_graph_version'   => '999',
    'meta_access_token'    => 'short',
    'meta_app_secret'      => 'bad',
] );
$err_codes = array_column( $sa_test_settings_errors, 'code' );
sa_test_assert(
    in_array( 'invalid_meta_phone_id', $err_codes, true )
    && in_array( 'invalid_meta_graph_version', $err_codes, true )
    && in_array( 'invalid_access_token', $err_codes, true )
    && in_array( 'invalid_app_secret', $err_codes, true ),
    'Input validation catches malformed Phone ID, Graph Version, and short secrets'
);

// -----------------------------------------------------------------------------
// 3. Valid DB Save, autoload=false, Config Isolation, and Fallback Resolution
// -----------------------------------------------------------------------------
$saved_cfg = sa_phase7_submit_form( [
    'meta_phone_number_id' => '998877665544',
    'meta_graph_version'   => 'v22.0',
    'meta_access_token'    => $secret_tok,
    'meta_app_secret'      => $secret_app,
] );
sa_test_assert( empty( $sa_test_settings_errors ), 'Valid Meta settings save with zero validation errors' );
sa_test_assert(
    false === ( $sa_test_option_autoload[ SA_WhatsApp_Settings::SECRETS_OPTION ] ?? null ),
    'Meta secrets option is strictly saved with autoload = false'
);
sa_test_assert(
    ! isset( $saved_cfg['meta_access_token'] ) && ! isset( $saved_cfg['meta_app_secret'] )
    && ! isset( SA_WhatsApp_Settings::get_config()['meta_access_token'] )
    && ! isset( SA_WhatsApp_Settings::get_config()['meta_app_secret'] ),
    'Public sa_whatsapp_config and get_config() never store or return secrets'
);
sa_test_assert(
    false === strpos( serialize( $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ] ), $secret_tok )
    && false === strpos( serialize( $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ] ), $secret_app ),
    'Database secrets storage holds only ciphertext, never plaintext secrets'
);

$r_pid = SA_WhatsApp_Settings::resolve_meta_credential( 'phone_number_id' );
$r_tok = SA_WhatsApp_Settings::resolve_meta_credential( 'access_token' );
$r_sec = SA_WhatsApp_Settings::resolve_meta_credential( 'app_secret' );
$r_ver = SA_WhatsApp_Settings::resolve_meta_credential( 'graph_version' );
$r_vt  = SA_WhatsApp_Settings::resolve_meta_credential( 'verify_token' );

sa_test_assert(
    'database' === $r_pid['source'] && '998877665544' === $r_pid['value']
    && 'database' === $r_tok['source'] && $secret_tok === $r_tok['value']
    && 'database' === $r_sec['source'] && $secret_app === $r_sec['value']
    && 'database' === $r_ver['source'] && 'v22.0' === $r_ver['value'],
    'DB fallback resolves Phone ID, Graph Version, and decrypted secrets accurately when wp-config constants are absent'
);
sa_test_assert(
    'database' === $r_vt['source'] && 'verify_token_phase7_unchanged' === $r_vt['value']
    && true === $r_vt['db_saved']
    && ! empty( $sa_test_options[ SA_WhatsApp_Settings::VERIFY_TOKEN_MIGRATION_OPTION ] ),
    'Legacy wp-config Verify Token is migrated to encrypted DB and becomes settings-managed'
);

$rotated_verify = 'verify_token_rotated_from_settings_2026';
sa_phase7_submit_form( [ 'meta_verify_token' => $rotated_verify ] );
$r_vt_rotated = SA_WhatsApp_Settings::resolve_meta_credential( 'verify_token' );
sa_test_assert(
    'database' === $r_vt_rotated['source'] && $rotated_verify === $r_vt_rotated['value'],
    'Verify Token can be rotated from settings even while legacy wp-config constant remains defined'
);
$verify_get = new WP_REST_Request( 'GET' );
$verify_get->set_param( 'hub_mode', 'subscribe' );
$verify_get->set_param( 'hub_verify_token', $rotated_verify );
$verify_get->set_param( 'hub_challenge', 'sa701challenge' );
$verify_response = SA_Meta_WhatsApp_Webhook::verify( $verify_get );
sa_test_assert(
    200 === $verify_response->get_status() && 'sa701challenge' === $verify_response->get_data(),
    'Meta GET verification uses the newly saved encrypted settings token and returns raw challenge data'
);

$safe_status = SA_WhatsApp_Settings::get_meta_credentials_status();
sa_test_assert(
    ! isset( $safe_status['access_token']['value'] ) && ! isset( $safe_status['app_secret']['value'] )
    && true === $safe_status['access_token']['db_saved'] && 'database' === $safe_status['access_token']['source'],
    'get_meta_credentials_status() exposes metadata & source only, never secret values'
);

// -----------------------------------------------------------------------------
// 4. End-to-End Webhook & Read-Only Connection Test Using DB Fallback + Redaction
// -----------------------------------------------------------------------------
$raw_webhook_body = json_encode( [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.db.fallback.1', 'from' => '967777123456', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
], JSON_UNESCAPED_UNICODE );
$db_signed_req = new WP_REST_Request();
$db_signed_req->set_body( $raw_webhook_body );
$db_signed_req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $raw_webhook_body, $secret_app ) );

$sa_test_http_posts = [];
$wh_res = SA_Meta_WhatsApp_Webhook::receive( $db_signed_req );
sa_test_assert(
    200 === $wh_res->get_status() && 1 === ( $wh_res->get_data()['processed'] ?? 0 ),
    'Webhook HMAC verification and Cloud API outbound post succeed using DB fallback credentials'
);
sa_test_assert(
    1 === count( $sa_test_http_posts )
    && false !== strpos( $sa_test_http_posts[0]['url'], '/v22.0/998877665544/messages' )
    && ( 'Bearer ' . $secret_tok ) === ( $sa_test_http_posts[0]['headers']['Authorization'] ?? '' ),
    'Cloud API post targets DB Graph Version, DB Phone Number ID, and DB decrypted Access Token'
);

// Connection test: read-only GET, zero /messages POSTs, and error redaction
$sa_test_http_gets  = [];
$sa_test_http_posts = [];
$conn_ok = SA_WhatsApp_Settings::test_meta_connection();
sa_test_assert(
    ! empty( $conn_ok['ok'] ) && 200 === $conn_ok['http_status']
    && 1 === count( $sa_test_http_gets ) && 0 === count( $sa_test_http_posts )
    && false !== strpos( $sa_test_http_gets[0]['url'], 'https://graph.facebook.com/v22.0/998877665544?fields=' ),
    'test_meta_connection executes read-only GET Graph endpoint and sends zero outbound messages'
);
sa_test_assert(
    false === strpos( json_encode( $conn_ok, JSON_UNESCAPED_UNICODE ), $secret_tok ),
    'Successful connection test response never echoes secret token'
);

$sa_test_http_get_queue = [
    new WP_Error( 'http_fail', 'cURL error with Bearer ' . $secret_tok . ' and secret ' . $secret_app ),
];
$conn_err = SA_WhatsApp_Settings::test_meta_connection();
sa_test_assert(
    empty( $conn_err['ok'] )
    && false === strpos( $conn_err['message'], $secret_tok )
    && false === strpos( $conn_err['message'], $secret_app ),
    'Failed connection test redacts Access Token and App Secret from error messages'
);

// AJAX handler capability + JSON success verification
$sa_test_can_manage = false;
$caught = null;
try {
    SA_WhatsApp_Settings::ajax_test_meta_connection();
} catch ( SA_Phase7_Ajax_Exit $ex ) {
    $caught = $ex;
}
sa_test_assert( $caught && false === $caught->ok && 403 === $caught->status, 'AJAX connection test blocks non-manage_options user with 403' );

$sa_test_can_manage = true;
$caught = null;
try {
    SA_WhatsApp_Settings::ajax_test_meta_connection();
} catch ( SA_Phase7_Ajax_Exit $ex ) {
    $caught = $ex;
}
sa_test_assert(
    $caught && true === $caught->ok
    && false === strpos( json_encode( $caught->data, JSON_UNESCAPED_UNICODE ), $secret_tok ),
    'AJAX connection test returns sanitized success JSON without leaking secrets'
);

// -----------------------------------------------------------------------------
// 5. Rendered HTML Never Leaks Secrets & Shows Required Placeholders/Controls
// -----------------------------------------------------------------------------
ob_start();
SA_WhatsApp_Settings::render();
$rendered_html = (string) ob_get_clean();

sa_test_assert(
    false !== strpos( $rendered_html, 'إعدادات Meta WhatsApp Cloud API' )
    && false !== strpos( $rendered_html, 'محفوظ — اتركه فارغاً للإبقاء عليه' )
    && false !== strpos( $rendered_html, 'اختبار اتصال Meta' )
    && false !== strpos( $rendered_html, 'تغيير Access Token' )
    && false !== strpos( $rendered_html, 'حذف Access Token المحفوظ' )
    && false !== strpos( $rendered_html, 'قاعدة البيانات' )
    && false !== strpos( $rendered_html, 'wp-config.php' ),
    'Rendered settings page displays Meta Cloud API section, placeholders, change/delete actions, connection button, and source badges'
);
$verify_input_match = [];
$verify_input_enabled = preg_match( '/<input id="sa_meta_verify_token"([^>]*)>/', $rendered_html, $verify_input_match )
    && false === strpos( $verify_input_match[1], 'disabled' );
sa_test_assert(
    $verify_input_enabled
    && false !== strpos( $rendered_html, 'sa-meta-generate-verify-token' )
    && false !== strpos( $rendered_html, 'sa-meta-toggle-secret' )
    && false !== strpos( $rendered_html, 'sa-meta-copy-verify-token' ),
    'Verify Token settings field is editable and includes reveal, secure generation, and copy controls'
);
sa_test_assert(
    false === strpos( $rendered_html, $secret_tok )
    && false === strpos( $rendered_html, $secret_app )
    && false === strpos( $rendered_html, $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ]['access_token']['ct'] ),
    'Rendered HTML contains neither plaintext secrets nor encrypted ciphertexts'
);

// -----------------------------------------------------------------------------
// 6. Blank Secret Inputs Preserve Secrets, Key Rotation Updates Safely
// -----------------------------------------------------------------------------
$cipher_before_blank = $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ]['access_token']['ct'];
sa_phase7_submit_form( [
    'meta_phone_number_id' => '998877665544',
    'meta_graph_version'   => 'v22.0',
    'meta_access_token'    => '',
    'meta_app_secret'      => '',
] );
sa_test_assert(
    $cipher_before_blank === $sa_test_options[ SA_WhatsApp_Settings::SECRETS_OPTION ]['access_token']['ct']
    && $secret_tok === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' )
    && $secret_app === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' ),
    'Submitting empty secret fields preserves existing encrypted Access Token & App Secret untouched'
);

$rotated_tok = 'EAABsbCS1iHgBARotatedNewToken1234567890';
sa_phase7_submit_form( [
    'meta_phone_number_id' => '998877665544',
    'meta_graph_version'   => 'v22.0',
    'meta_access_token'    => $rotated_tok,
    'meta_app_secret'      => '',
] );
sa_test_assert(
    $rotated_tok === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' )
    && $secret_app === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' ),
    'Changing Access Token rotates only access_token while preserving app_secret'
);

// -----------------------------------------------------------------------------
// 7. Independent Deletion of Each Secret
// -----------------------------------------------------------------------------
sa_phase7_submit_form( [
    'meta_phone_number_id'    => '998877665544',
    'meta_graph_version'      => 'v22.0',
    'clear_meta_access_token' => '1',
] );
sa_test_assert(
    '' === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' )
    && $secret_app === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' ),
    'clear_meta_access_token removes only access_token while retaining app_secret'
);

sa_phase7_submit_form( [
    'meta_phone_number_id'  => '998877665544',
    'meta_graph_version'    => 'v22.0',
    'clear_meta_app_secret' => '1',
    'clear_meta_verify_token' => '1',
] );
sa_test_assert(
    ! array_key_exists( SA_WhatsApp_Settings::SECRETS_OPTION, $sa_test_options )
    && '' === SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' )
    && '' === SA_WhatsApp_Settings::get_meta_credential_value( 'verify_token' ),
    'Deleting last secret cleanly removes sa_whatsapp_meta_secrets option via delete_option'
);
$cleared_verify_get = new WP_REST_Request( 'GET' );
$cleared_verify_get->set_param( 'hub.mode', 'subscribe' );
$cleared_verify_get->set_param( 'hub.verify_token', 'verify_token_phase7_unchanged' );
$cleared_verify_get->set_param( 'hub.challenge', 'must-not-pass' );
sa_test_assert(
    403 === SA_Meta_WhatsApp_Webhook::verify( $cleared_verify_get )->get_status(),
    'Clearing settings-managed Verify Token does not silently reactivate the legacy wp-config constant'
);

// -----------------------------------------------------------------------------
// 8. wp-config.php Constants Strictly Override DB Values
// -----------------------------------------------------------------------------
// First store DB values again as fallback backup.
sa_phase7_submit_form( [
    'meta_phone_number_id' => '111112222233',
    'meta_graph_version'   => 'v20.0',
    'meta_access_token'    => $rotated_tok,
    'meta_app_secret'      => $secret_app,
] );

// Now simulate constants defined in wp-config.php.
define( 'SA_META_WA_PHONE_NUMBER_ID', '777888999000' );
define( 'SA_META_WA_GRAPH_VERSION', 'v23.0' );
define( 'SA_META_WA_ACCESS_TOKEN', 'EAAB_WP_CONFIG_PRIORITY_TOKEN_123456' );
define( 'SA_META_WA_APP_SECRET', 'wp_config_priority_secret_9876' );

$ov_pid = SA_WhatsApp_Settings::resolve_meta_credential( 'phone_number_id' );
$ov_ver = SA_WhatsApp_Settings::resolve_meta_credential( 'graph_version' );
$ov_tok = SA_WhatsApp_Settings::resolve_meta_credential( 'access_token' );
$ov_sec = SA_WhatsApp_Settings::resolve_meta_credential( 'app_secret' );

sa_test_assert(
    'wp-config' === $ov_pid['source'] && '777888999000' === $ov_pid['value'] && true === $ov_pid['db_saved']
    && 'wp-config' === $ov_ver['source'] && 'v23.0' === $ov_ver['value']
    && 'wp-config' === $ov_tok['source'] && 'EAAB_WP_CONFIG_PRIORITY_TOKEN_123456' === $ov_tok['value']
    && 'wp-config' === $ov_sec['source'] && 'wp_config_priority_secret_9876' === $ov_sec['value'],
    'wp-config.php constants take strict precedence over stored DB values'
);

// Webhook signed with old DB secret must be rejected once wp-config.php constant overrides it.
$raw_webhook_body2 = json_encode( [
    'object' => 'whatsapp_business_account',
    'entry'  => [ [ 'changes' => [ [ 'value' => [
        'messages' => [ [ 'id' => 'wamid.wpconfig.priority.2', 'from' => '967777123456', 'type' => 'text', 'text' => [ 'body' => 'مرحبا' ] ] ],
    ] ] ] ] ],
], JSON_UNESCAPED_UNICODE );
$old_sig_req = new WP_REST_Request( 'POST' );
$old_sig_req->set_body( $raw_webhook_body2 );
$old_sig_req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $raw_webhook_body2, $secret_app ) );
sa_test_assert(
    403 === SA_Meta_WhatsApp_Webhook::receive( $old_sig_req )->get_status(),
    'Webhook rejects old DB App Secret once wp-config.php SA_META_WA_APP_SECRET is defined'
);

// Webhook signature + Graph send must now use wp-config.php values over DB values.
$sa_test_http_posts = [];
$wp_cfg_req = new WP_REST_Request( 'POST' );
$wp_cfg_req->set_body( $raw_webhook_body2 );
$wp_cfg_req->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $raw_webhook_body2, 'wp_config_priority_secret_9876' ) );

$ov_wh = SA_Meta_WhatsApp_Webhook::receive( $wp_cfg_req );
sa_test_assert(
    200 === $ov_wh->get_status() && 1 === count( $sa_test_http_posts )
    && false !== strpos( $sa_test_http_posts[0]['url'], '/v23.0/777888999000/messages' )
    && 'Bearer EAAB_WP_CONFIG_PRIORITY_TOKEN_123456' === ( $sa_test_http_posts[0]['headers']['Authorization'] ?? '' ),
    'Webhook verification & Graph API post obey wp-config.php priority over DB backup'
);

ob_start();
SA_WhatsApp_Settings::render();
$const_html = (string) ob_get_clean();
sa_test_assert(
    false !== strpos( $const_html, 'disabled="disabled"' )
    && false !== strpos( $const_html, 'حذف النسخة الاحتياطية في قاعدة البيانات' )
    && false === strpos( $const_html, 'EAAB_WP_CONFIG_PRIORITY_TOKEN_123456' )
    && false === strpos( $const_html, 'wp_config_priority_secret_9876' ),
    'Rendered UI disables wp-config fields, offers DB backup purge, and never exposes wp-config secrets'
);

// Admin can still purge unused DB backup even when wp-config.php constants are active.
sa_phase7_submit_form( [ 'clear_meta_access_token' => '1', 'clear_meta_app_secret' => '1' ] );
sa_test_assert(
    ! array_key_exists( SA_WhatsApp_Settings::SECRETS_OPTION, $sa_test_options )
    && 'EAAB_WP_CONFIG_PRIORITY_TOKEN_123456' === SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' ),
    'Clearing DB backup while wp-config.php is active deletes DB secrets without disrupting wp-config constants'
);

echo "ALL PHASE 7 TESTS PASSED!\n";
