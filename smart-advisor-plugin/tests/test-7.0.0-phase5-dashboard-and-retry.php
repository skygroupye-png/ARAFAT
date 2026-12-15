<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 5:
 * Outbox Admin Dashboard & Quick Hybrid Toggles,
 * Background Retry & Cron Dispatcher, Phone Echo Deferral,
 * and Unified Simulator (Agent Core + WhatsApp Card Preview).
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase5-dashboard-and-retry.php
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

if ( ! function_exists( 'sa_test_assert' ) ) {
    function sa_test_assert( $cond, $msg ) {
        if ( ! $cond ) {
            fwrite( STDERR, "FAIL: {$msg}\n" );
            exit( 1 );
        }
        echo "PASS: {$msg}\n";
    }
}

if ( ! function_exists( 'is_admin' ) ) {
    function is_admin() { return true; }
    function current_user_can( $cap ) { return 'manage_options' === $cap; }
    function check_admin_referer( $a, $b ) { return true; }
    function wp_unslash( $v ) { return $v; }
    function add_action( $tag, $cb, $p = 10, $args = 1 ) {}
    function add_filter( $tag, $cb, $p = 10, $args = 1 ) {}
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( $ts, $rec, $hook ) { return true; }
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 32 ) ), 0, (int) $len ); }
    function wp_timezone() { return new DateTimeZone( 'Asia/Riyadh' ); }
    function home_url( $path = '' ) { return 'https://shop.example.com' . $path; }
    function rest_url( $path = '' ) { return 'https://shop.example.com/wp-json/' . ltrim( $path, '/' ); }
    function admin_url( $path = '' ) { return 'https://shop.example.com/wp-admin/' . ltrim( $path, '/' ); }
    function get_bloginfo( $what = 'name' ) { return 'متجر النخبة'; }
    function wp_parse_args( $args, $defaults ) { return array_merge( (array) $defaults, (array) $args ); }
    function is_wp_error( $v ) { return $v instanceof WP_Error; }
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
    function set_transient( $k, $v, $exp ) {
        global $sa_test_transients;
        $sa_test_transients[ $k ] = [ 'val' => $v, 'exp' => time() + (int) $exp ];
        return true;
    }
    function get_transient( $k ) {
        global $sa_test_transients;
        if ( ! isset( $sa_test_transients[ $k ] ) ) return false;
        if ( $sa_test_transients[ $k ]['exp'] < time() ) {
            unset( $sa_test_transients[ $k ] );
            return false;
        }
        return $sa_test_transients[ $k ]['val'];
    }
    function wp_remote_post( $url, $args = [] ) {
        global $sa_test_http_posts, $sa_test_http_queue;
        $sa_test_http_posts[] = [ 'url' => $url, 'body' => json_decode( (string) ( $args['body'] ?? '' ), true ) ];
        if ( ! empty( $sa_test_http_queue ) ) {
            return array_shift( $sa_test_http_queue );
        }
        return [
            'response' => [ 'code' => 200 ],
            'body'     => json_encode( [ 'messages' => [ [ 'id' => 'wamid.phase5.' . count( $sa_test_http_posts ) ] ] ] ),
        ];
    }
    function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
    function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $msg;
        public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->msg = $m; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->msg ?: $this->code; }
    }
}

class SA_Phase5_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $rows = [];
    private $next_id = 1;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $val : "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function insert( $table, $data, $format = [] ) {
        foreach ( $this->rows as $r ) {
            if ( $r['idempotency_key'] === ( $data['idempotency_key'] ?? '' ) ) {
                return false;
            }
        }
        $id = $this->next_id++;
        $this->insert_id = $id;
        $this->rows[ $id ] = array_merge( [
            'id' => $id, 'outbound_wamid' => null, 'echo_wamid' => null, 'owner_token' => null,
            'attempt_count' => 0, 'max_attempts' => 3, 'next_attempt_at' => null,
            'graph_http_status' => null, 'last_error' => null,
            'sent_at' => null, 'delivered_at' => null, 'read_at' => null,
        ], $data );
        return 1;
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $s = (string) $sql;
        if ( preg_match( "/WHERE id = (\d+)/", $s, $m ) ) {
            $id = (int) $m[1];
            return isset( $this->rows[ $id ] ) ? [ $this->rows[ $id ] ] : [];
        }
        if ( preg_match( "/WHERE idempotency_key = '([^']+)'/", $s, $m ) ) {
            foreach ( $this->rows as $r ) {
                if ( $r['idempotency_key'] === stripslashes( $m[1] ) ) return [ $r ];
            }
            return [];
        }
        if ( preg_match( "/WHERE status = 'SENDING' AND updated_at <= '([^']+)'/", $s, $m ) ) {
            $cutoff = stripslashes( $m[1] );
            $out = [];
            foreach ( $this->rows as $r ) {
                if ( 'SENDING' === $r['status'] && (string) ( $r['updated_at'] ?? '' ) <= $cutoff ) {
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
            foreach ( $counts as $st => $cnt ) {
                $out[] = [ 'status' => $st, 'cnt' => $cnt ];
            }
            return $out;
        }
        return array_values( $this->rows );
    }

    public function query( $sql ) {
        $s = (string) $sql;
        // enqueue (INSERT IGNORE INTO wp_sa_whatsapp_outbox)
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
        // claim_for_send (supports $allow_draft via presence of 'DRAFT_READY' in IN clause)
        if ( preg_match( "/SET status = 'SENDING',\s*owner_token = '([^']+)',\s*attempt_count = attempt_count \+ 1.*?WHERE id = (\d+)/s", $s, $m ) ) {
            $tok         = stripslashes( $m[1] );
            $id          = (int) $m[2];
            $allow_draft = false !== strpos( $s, "'DRAFT_READY'" );
            $allowed     = $allow_draft ? [ 'QUEUED', 'DRAFT_READY', 'FAILED', 'PARTIAL_FAILED' ] : [ 'QUEUED', 'FAILED', 'PARTIAL_FAILED' ];
            if ( ! isset( $this->rows[ $id ] ) || ! in_array( $this->rows[ $id ]['status'], $allowed, true ) ) {
                return 0;
            }
            $this->rows[ $id ]['status'] = 'SENDING';
            $this->rows[ $id ]['owner_token'] = $tok;
            $this->rows[ $id ]['attempt_count']++;
            return 1;
        }
        // mark_sent
        if ( preg_match( "/SET status = 'SENT'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id  = (int) $m[1];
            $tok = stripslashes( $m[2] );
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== $tok ) return 0;
            if ( preg_match( "/outbound_wamid = '([^']+)'/", $s, $wm ) ) {
                $this->rows[ $id ]['outbound_wamid'] = stripslashes( $wm[1] );
            }
            $this->rows[ $id ]['status'] = 'SENT';
            $this->rows[ $id ]['owner_token'] = null;
            return 1;
        }
        // mark_failed
        if ( preg_match( "/SET status = 'FAILED'.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $s, $m ) ) {
            $id  = (int) $m[1];
            $tok = stripslashes( $m[2] );
            if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['owner_token'] !== $tok ) return 0;
            $this->rows[ $id ]['status'] = 'FAILED';
            $this->rows[ $id ]['owner_token'] = null;
            if ( preg_match( "/last_error = '([^']*)'/", $s, $em ) ) {
                $this->rows[ $id ]['last_error'] = stripslashes( $em[1] );
            }
            if ( preg_match( "/next_attempt_at = '([^']+)'/", $s, $nm ) ) {
                $this->rows[ $id ]['next_attempt_at'] = stripslashes( $nm[1] );
            }
            return 1;
        }
        // promote_draft_to_queued
        if ( preg_match( "/SET status = 'QUEUED',\s*next_attempt_at = '([^']+)'.*?WHERE id = (\d+)\s+AND status = 'DRAFT_READY'/s", $s, $m ) ) {
            $id = (int) $m[2];
            if ( ! isset( $this->rows[ $id ] ) || 'DRAFT_READY' !== $this->rows[ $id ]['status'] ) return 0;
            $this->rows[ $id ]['status'] = 'QUEUED';
            $this->rows[ $id ]['next_attempt_at'] = stripslashes( $m[1] );
            return 1;
        }
        // prepare_for_immediate_retry / requeue_failed (simulate MySQL returning 0 when row is already QUEUED with same values)
        if ( preg_match( "/SET status = 'QUEUED',\s*max_attempts = (\d+),\s*next_attempt_at = '([^']+)'.*?WHERE id = (\d+)\s+AND status IN \('FAILED', 'PARTIAL_FAILED', 'QUEUED'\)/s", $s, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->rows[ $id ] ) || ! in_array( $this->rows[ $id ]['status'], [ 'FAILED', 'PARTIAL_FAILED', 'QUEUED' ], true ) ) return 0;
            $was_queued = ( 'QUEUED' === $this->rows[ $id ]['status'] ) && ( (int) $this->rows[ $id ]['max_attempts'] === (int) $m[1] );
            $this->rows[ $id ]['status'] = 'QUEUED';
            $this->rows[ $id ]['max_attempts'] = (int) $m[1];
            $this->rows[ $id ]['next_attempt_at'] = stripslashes( $m[2] );
            $this->rows[ $id ]['owner_token'] = null;
            return $was_queued ? 0 : 1;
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

$wpdb = new SA_Phase5_Mock_WPDB();

// Minimal stub for Service_Conversation_Analyzer used by SA_QTM_Simulator
class Service_Conversation_Analyzer {
    public static function sanitize_conversation_state( $s ) { return is_array( $s ) ? $s : []; }
    public static function get_templates() { return [ 'types' => [] ]; }
    public static function analyze( $msg, $hist, $known, $state ) {
        return [
            'action'             => 'chitchat',
            'type'               => null,
            'known'              => $known['known'] ?? [],
            'memory'             => [ 'answers' => [], 'declined_keys' => [] ],
            'conversation_state' => $state,
            'reply_text'         => '',
        ];
    }
}

require_once ABSPATH . 'core/class-whatsapp-settings.php';
require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';
require_once ABSPATH . 'services/class-agent-store.php';
require_once ABSPATH . 'services/class-agent-core.php';
require_once ABSPATH . 'services/class-meta-whatsapp-webhook.php';
require_once ABSPATH . 'core/class-whatsapp-outbox-admin.php';
require_once ABSPATH . 'services/class-qtm-simulator.php';

echo "--- Phase 5 Tests: Outbox Admin Dashboard, Retry Queue & Unified Simulator ---\n";

// 1) Quick Mode Switcher & Kill Switch via SA_WhatsApp_Outbox_Admin::execute_action (side-effect-free)
$r_mode = SA_WhatsApp_Outbox_Admin::execute_action( 'set_delivery_mode', [
    'target_mode' => 'draft_only',
] );
sa_test_assert( ! empty( $r_mode['ok'] ), 'Quick mode switch to draft_only succeeds' );
sa_test_assert( 'draft_only' === SA_WhatsApp_Settings::resolve_effective_delivery_mode(), 'Effective mode resolves to draft_only' );

// 2) Enqueue DRAFT_READY + QUEUED + FAILED(exhausted) rows
$draft = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'in_p5_draft',
    'recipient_phone'    => '967777111222',
    'delivery_mode'      => 'draft_only',
    'status'             => SA_WhatsApp_Outbox::STATUS_DRAFT_READY,
    'reply_text'         => 'مسودة جاهزة',
    'payload'            => [
        'cloud_messages' => [ SA_WhatsApp_Card_Builder::text_payload( '967777111222', 'مسودة جاهزة' ) ],
        'manual_text'    => 'مسودة جاهزة',
    ],
] );
$queued_due = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'in_p5_queued',
    'recipient_phone'    => '967777333444',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'رسالة من الطابور',
    'payload'            => [
        'cloud_messages' => [ SA_WhatsApp_Card_Builder::text_payload( '967777333444', 'رسالة من الطابور' ) ],
    ],
] );
$queued_retry = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'in_p5_queued_retry',
    'recipient_phone'    => '967777444555',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'إعادة إرسال لطابور قائم',
] );
$draft2 = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'in_p5_cancel',
    'recipient_phone'    => '967777555666',
    'delivery_mode'      => 'draft_only',
    'status'             => SA_WhatsApp_Outbox::STATUS_DRAFT_READY,
    'reply_text'         => 'مسودة للإغلاق',
] );

// Ensure WP-Cron claim_for_send($draft, false) CANNOT touch DRAFT_READY
$cron_draft_claim = SA_WhatsApp_Outbox::claim_for_send( $draft['id'] );
sa_test_assert( empty( $cron_draft_claim['claimed'] ), 'Default claim_for_send refuses DRAFT_READY' );

// 3) Admin Send Now atomically transitions DRAFT_READY -> SENDING -> SENT & blocks duplicate click
$r_send = SA_WhatsApp_Outbox_Admin::execute_action( 'send_now', [
    'outbox_id' => $draft['id'],
] );
sa_test_assert( ! empty( $r_send['ok'] ), 'Admin Send Now atomically sends DRAFT_READY via API' );
$row_draft = SA_WhatsApp_Outbox::get_by_id( $draft['id'] );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_SENT === ( $row_draft['status'] ?? '' ), 'Draft transitioned to SENT after Send Now' );
$r_send_dup = SA_WhatsApp_Outbox_Admin::execute_action( 'send_now', [
    'outbox_id' => $draft['id'],
] );
sa_test_assert( empty( $r_send_dup['ok'] ), 'Second Send Now click cannot double-send SENT row' );

// 4) Admin Mark Closed cancels open draft
$r_close = SA_WhatsApp_Outbox_Admin::execute_action( 'mark_closed', [
    'outbox_id' => $draft2['id'],
] );
sa_test_assert( ! empty( $r_close['ok'] ), 'Admin Mark Closed succeeds' );
$row_draft2 = SA_WhatsApp_Outbox::get_by_id( $draft2['id'] );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_CANCELLED === ( $row_draft2['status'] ?? '' ), 'Draft transitioned to CANCELLED' );

// 4b) Admin Retry Now works cleanly even for a QUEUED row where SQL affected_rows is 0
$r_retry_queued = SA_WhatsApp_Outbox_Admin::execute_action( 'retry_now', [
    'outbox_id' => $queued_retry['id'],
] );
sa_test_assert( ! empty( $r_retry_queued['ok'] ), 'Admin Retry Now succeeds for already-QUEUED row despite 0 MySQL changed rows' );

// 5) Kill switch prevents dispatch_due_outbox
SA_WhatsApp_Outbox_Admin::execute_action( 'toggle_meta_webhook', [ 'target_enabled' => 0 ] );
$skip_res = SA_Meta_WhatsApp_Webhook::dispatch_due_outbox( 10 );
sa_test_assert( ! empty( $skip_res['skipped'] ) && 'webhook_disabled' === $skip_res['reason'], 'Cron dispatcher respects Meta kill-switch' );

// Re-enable webhook & test phone echo pause + dispatch
SA_WhatsApp_Outbox_Admin::execute_action( 'toggle_meta_webhook', [ 'target_enabled' => 1 ] );
SA_WhatsApp_Outbox::mark_phone_echo( '967777333444', 'echo_p5', 30, 900 );
$paused_res = SA_Meta_WhatsApp_Webhook::dispatch_due_outbox( 10 );
sa_test_assert( 1 === (int) $paused_res['paused_by_echo'] && 0 === (int) $paused_res['dispatched'], 'Cron dispatcher defers row when phone echo cooldown active' );

// Clear cooldown transient and run queue dispatch
$sa_test_transients = [];
$run_res = SA_Meta_WhatsApp_Webhook::dispatch_due_outbox( 10 );
sa_test_assert( 1 === (int) $run_res['sent'] && 0 === (int) $run_res['failed'], 'Cron dispatcher dispatches due QUEUED row' );

// 6) Exhausted FAILED row manual retry via prepare_for_immediate_retry + retry_now
$failed_row = SA_WhatsApp_Outbox::enqueue( [
    'inbound_message_id' => 'in_p5_failed',
    'recipient_phone'    => '967777888999',
    'delivery_mode'      => 'auto_api',
    'status'             => SA_WhatsApp_Outbox::STATUS_QUEUED,
    'reply_text'         => 'رسالة لإعادة المحاولة',
    'max_attempts'       => 1,
] );
$claim = SA_WhatsApp_Outbox::claim_for_send( $failed_row['id'] );
SA_WhatsApp_Outbox::mark_failed( $failed_row['id'], $claim['owner_token'], 'Temp 500', 500, 300 );
$r_retry = SA_WhatsApp_Outbox_Admin::execute_action( 'retry_now', [
    'outbox_id' => $failed_row['id'],
] );
sa_test_assert( ! empty( $r_retry['ok'] ), 'Admin Retry Now lifts exhausted max_attempts and resends' );
$row_retried = SA_WhatsApp_Outbox::get_by_id( $failed_row['id'] );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_SENT === ( $row_retried['status'] ?? '' ), 'Retried row becomes SENT' );

// 7) Phone masking & PII redaction helpers
sa_test_assert( '9677*****222' === SA_WhatsApp_Outbox_Admin::mask_phone( '967777111222' ), 'mask_phone masks 12-digit numbers safely' );
sa_test_assert( '77***67' === SA_WhatsApp_Outbox_Admin::mask_phone( '7712367' ), 'mask_phone hides middle digits on 7-digit numbers' );
sa_test_assert( '***4' === SA_WhatsApp_Outbox_Admin::mask_phone( '1234' ), 'mask_phone masks short 4-digit numbers' );
$redacted = SA_WhatsApp_Outbox_Admin::redact_sensitive_text( 'Failed sending to 967777111222 / buyer@example.com' );
sa_test_assert( false === strpos( $redacted, '967777111222' ) && false === strpos( $redacted, 'buyer@example.com' ), 'redact_sensitive_text masks phones and emails in UI logs' );

// 8) Unified Simulator returns Agent Core + WhatsApp Card Preview
$sim = SA_QTM_Simulator::run_turn( [
    'message'    => 'قارن بين سماعة برو وسماعة ميني',
    'allow_llm'  => false,
    'wc_context' => [
        'products' => [
            [
                'id'              => 101,
                'name'            => 'سماعة برو',
                'price_formatted' => '250 ريال',
                'stock_status'    => 'instock',
                'image'           => 'https://cdn.example.com/pro.jpg',
                'url'             => 'https://shop.example.com/product/pro',
            ],
            [
                'id'              => 102,
                'name'            => 'سماعة ميني',
                'price_formatted' => '150 ريال',
                'stock_status'    => 'instock',
                'image'           => 'https://cdn.example.com/mini.jpg',
                'url'             => 'https://shop.example.com/product/mini',
            ],
        ],
    ],
] );
sa_test_assert( ! empty( $sim['sandbox_mode'] ), 'Simulator runs in sandbox mode' );
sa_test_assert( 'compare_products' === ( $sim['agent_core']['intent'] ?? '' ), 'Unified Simulator detects compare_products intent' );
sa_test_assert( (int) ( $sim['whatsapp_preview']['cards_count'] ?? 0 ) === 2, 'Unified Simulator builds 2 WhatsApp product CTA cards' );
sa_test_assert( false !== strpos( (string) ( $sim['whatsapp_preview']['manual_text'] ?? '' ), 'سماعة برو' ), 'Unified Simulator produces clean manual phone text' );

echo "\nALL PHASE 5 TESTS PASSED!\n";
