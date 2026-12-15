<?php
/**
 * Verification Suite for Smart Advisor 7.0.0 - Phase 1:
 * Schema 1.6.0, Independent WhatsApp Outbox, Coexistence Phone Echoes,
 * Pending Approval Actions & Decision Audit Store.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.0-phase1-outbox-and-store.php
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

$sa_test_options     = [];
$sa_test_transients  = [];
$sa_test_dbdelta_sql = [];

if ( ! function_exists( 'get_option' ) ) {
    function get_option( $k, $d = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $d;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_test_options;
        $sa_test_options[ $k ] = $v;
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
    function absint( $v ) { return abs( (int) $v ); }
    function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
    function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE ); }
    function wp_salt( $s = 'auth' ) { return AUTH_KEY . '_' . $s; }
    function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( 16 ) ), 0, (int) $len ); }
    function dbDelta( $sql ) {
        global $sa_test_dbdelta_sql;
        $sa_test_dbdelta_sql[] = $sql;
        return [];
    }
}

class SA_Phase1_Mock_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $outbox = [];
    public $pending_actions = [];
    public $decision_logs = [];
    private $next_outbox = 1;
    private $next_action = 1;
    private $next_log = 1;

    public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            if ( '%d' === $m[0] ) {
                return (string) (int) $val;
            }
            return "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }

    public function get_var( $sql ) {
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $sql, $m ) ) {
            return $m[1];
        }
        return null;
    }

    public function insert( $table, $data, $format = [] ) {
        if ( false !== strpos( $table, 'sa_agent_pending_actions' ) ) {
            $id = $this->next_action++;
            $this->insert_id = $id;
            $row = array_merge( [ 'id' => $id, 'decision_source' => '', 'execution_result' => null, 'resolved_at' => null ], $data );
            $this->pending_actions[ $id ] = $row;
            return 1;
        }
        if ( false !== strpos( $table, 'sa_agent_decision_logs' ) ) {
            $id = $this->next_log++;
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
        $sql_str = (string) $sql;
        if ( false !== strpos( $sql_str, 'sa_whatsapp_outbox' ) ) {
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
            if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status IN \('([^']+)','([^']+)'\)|WHERE sender_hash = '([^']+)'\s+AND status IN \('([^']+)', '([^']+)'\)/", $sql_str, $m ) ) {
                $sh = stripslashes( $m[1] ?: $m[4] );
                $s1 = $m[2] ?: $m[5];
                $s2 = $m[3] ?: $m[6];
                $matched = [];
                foreach ( array_reverse( $this->outbox, true ) as $r ) {
                    if ( $r['sender_hash'] === $sh && in_array( $r['status'], [ $s1, $s2 ], true ) ) {
                        $matched[] = $r;
                    }
                }
                return $matched;
            }
            if ( false !== strpos( $sql_str, 'GROUP BY status' ) ) {
                $counts = [];
                foreach ( $this->outbox as $r ) {
                    $st = $r['status'];
                    $counts[ $st ] = ( $counts[ $st ] ?? 0 ) + 1;
                }
                $res = [];
                foreach ( $counts as $st => $cnt ) $res[] = [ 'status' => $st, 'cnt' => $cnt ];
                return $res;
            }
        }
        if ( false !== strpos( $sql_str, 'sa_agent_pending_actions' ) ) {
            if ( preg_match( "/WHERE action_token = '([^']+)'/", $sql_str, $m ) ) {
                foreach ( $this->pending_actions as $r ) {
                    if ( $r['action_token'] === stripslashes( $m[1] ) ) return [ $r ];
                }
                return [];
            }
            if ( preg_match( "/WHERE sender_hash = '([^']+)'\s+AND status = '([^']+)'/", $sql_str, $m ) ) {
                $sh = stripslashes( $m[1] );
                $st = stripslashes( $m[2] );
                foreach ( array_reverse( $this->pending_actions, true ) as $r ) {
                    if ( $r['sender_hash'] === $sh && $r['status'] === $st ) return [ $r ];
                }
                return [];
            }
        }
        if ( false !== strpos( $sql_str, 'sa_agent_decision_logs' ) ) {
            return array_values( array_reverse( $this->decision_logs ) );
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

        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENDING',\s+owner_token = '([^']+)',\s+attempt_count = attempt_count \+ 1,\s+updated_at = '([^']+)'\s+WHERE id = (\d+)/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $r = &$this->outbox[ $id ];
            if ( ! in_array( $r['status'], [ 'QUEUED', 'FAILED' ], true ) ) return 0;
            $r['status'] = 'SENDING';
            $r['owner_token'] = stripslashes( $m[1] );
            $r['attempt_count']++;
            $r['updated_at'] = stripslashes( $m[2] );
            return 1;
        }

        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = 'SENT',\s+outbound_wamid = (?:'([^']+)'|NULL),\s+graph_http_status = (\d+),.*?WHERE id = (\d+)\s+AND owner_token = '([^']+)'\s+AND status = 'SENDING'/s", $sql_str, $m ) ) {
            $id = (int) $m[3];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $r = &$this->outbox[ $id ];
            if ( $r['status'] !== 'SENDING' || $r['owner_token'] !== stripslashes( $m[4] ) ) return 0;
            $r['status'] = 'SENT';
            $r['outbound_wamid'] = '' !== $m[1] ? stripslashes( $m[1] ) : null;
            $r['graph_http_status'] = (int) $m[2];
            $r['owner_token'] = null;
            $r['sent_at'] = gmdate( 'Y-m-d H:i:s' );
            return 1;
        }

        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+sent_at = (?:'([^']*)'|NULL),\s+delivered_at = (?:'([^']*)'|NULL),\s+read_at = (?:'([^']*)'|NULL),\s+last_error = (?:'([^']*)'|NULL),\s+updated_at = '([^']*)'\s+WHERE id = (\d+)/s", $sql_str, $m ) ) {
            $id = (int) $m[7];
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $r = &$this->outbox[ $id ];
            $r['status'] = $m[1];
            $r['sent_at'] = '' !== $m[2] ? $m[2] : null;
            $r['delivered_at'] = '' !== $m[3] ? $m[3] : null;
            $r['read_at'] = '' !== $m[4] ? $m[4] : null;
            $r['last_error'] = '' !== $m[5] ? $m[5] : null;
            return 1;
        }

        if ( preg_match( "/UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+echo_wamid = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status IN \('([^']+)','([^']+)'\)|UPDATE {$this->prefix}sa_whatsapp_outbox\s+SET status = '([^']+)',\s+echo_wamid = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status IN \('([^']+)', '([^']+)'\)/s", $sql_str, $m ) ) {
            $st = $m[1] ?: $m[6];
            $ew = '' !== ( $m[2] ?: $m[7] ) ? ( $m[2] ?: $m[7] ) : null;
            $id = (int) ( $m[3] ?: $m[8] );
            if ( ! isset( $this->outbox[ $id ] ) ) return 0;
            $this->outbox[ $id ]['status'] = $st;
            $this->outbox[ $id ]['echo_wamid'] = $ew;
            return 1;
        }

        if ( preg_match( "/UPDATE {$this->prefix}sa_agent_pending_actions\s+SET status = 'EXPIRED'.*?WHERE sender_hash = '([^']+)'\s+AND status = 'PENDING_APPROVAL'/s", $sql_str, $m ) ) {
            foreach ( $this->pending_actions as &$r ) {
                if ( $r['sender_hash'] === stripslashes( $m[1] ) && $r['status'] === 'PENDING_APPROVAL' ) {
                    $r['status'] = 'EXPIRED';
                }
            }
            return 1;
        }

        if ( preg_match( "/UPDATE {$this->prefix}sa_agent_pending_actions\s+SET status = '([^']+)',\s+decision_source = '([^']*)',\s+execution_result = (?:'([^']*)'|NULL),.*?WHERE id = (\d+)\s+AND status = 'PENDING_APPROVAL'/s", $sql_str, $m ) ) {
            $id = (int) $m[4];
            if ( ! isset( $this->pending_actions[ $id ] ) || $this->pending_actions[ $id ]['status'] !== 'PENDING_APPROVAL' ) return 0;
            $this->pending_actions[ $id ]['status'] = $m[1];
            $this->pending_actions[ $id ]['decision_source'] = $m[2];
            $this->pending_actions[ $id ]['execution_result'] = '' !== $m[3] ? stripslashes( $m[3] ) : null;
            return 1;
        }

        return 0;
    }
}

$wpdb = new SA_Phase1_Mock_WPDB();
// Override ABSPATH wp-admin upgrade.php cleanly in test mode:
if ( ! function_exists( 'sa_test_assert' ) ) {
    function sa_test_assert( $cond, $msg ) {
        if ( ! $cond ) {
            fwrite( STDERR, "FAIL: {$msg}\n" );
            exit( 1 );
        }
        echo "PASS: {$msg}\n";
    }
}

require_once ABSPATH . 'services/class-whatsapp-outbox.php';
require_once ABSPATH . 'services/class-agent-store.php';

// 1) Schema constant check (without triggering wp-admin/includes/upgrade.php on mock disk)
$db_src = file_get_contents( ABSPATH . 'services/class-customer-database.php' );
sa_test_assert( false !== strpos( $db_src, "const DB_VERSION = '1.6.0';" ), 'DB_VERSION bumped to 1.6.0' );
sa_test_assert( false !== strpos( $db_src, 'sa_whatsapp_outbox' ), 'sa_whatsapp_outbox schema defined' );
sa_test_assert( false !== strpos( $db_src, 'sa_agent_pending_actions' ), 'sa_agent_pending_actions schema defined' );
sa_test_assert( false !== strpos( $db_src, 'sa_agent_decision_logs' ), 'sa_agent_decision_logs schema defined' );
$sa_test_options['sa_customer_db_version'] = '1.6.0';

// 2) Outbox enqueue idempotency
$first = SA_WhatsApp_Outbox::enqueue( [
    'provider'           => 'whatsapp_cloud',
    'inbound_message_id' => 'wamid.inbound.001',
    'recipient_phone'    => '967777111222',
    'delivery_mode'      => SA_WhatsApp_Outbox::MODE_AUTO_API,
    'reply_text'         => 'سعر المنتج 5000 ريال.',
] );
sa_test_assert( 'created' === $first['outcome'] && $first['id'] > 0, 'First enqueue creates Outbox record' );

$dup = SA_WhatsApp_Outbox::enqueue( [
    'provider'           => 'whatsapp_cloud',
    'inbound_message_id' => 'wamid.inbound.001',
    'recipient_phone'    => '967777111222',
    'delivery_mode'      => SA_WhatsApp_Outbox::MODE_AUTO_API,
    'reply_text'         => 'سعر المنتج 5000 ريال.',
] );
sa_test_assert( 'existing' === $dup['outcome'] && $dup['id'] === $first['id'], 'Duplicate webhook inbound_message_id returns existing Outbox row' );

// 3) Atomic claim & send + status progression without downgrade
$claim = SA_WhatsApp_Outbox::claim_for_send( $first['id'] );
sa_test_assert( ! empty( $claim['claimed'] ), 'Claim for send succeeds once' );
$claim2 = SA_WhatsApp_Outbox::claim_for_send( $first['id'] );
sa_test_assert( empty( $claim2['claimed'] ), 'Concurrent second claim is rejected' );

sa_test_assert( SA_WhatsApp_Outbox::mark_sent( $first['id'], $claim['owner_token'], 'wamid.out.999', 200 ), 'mark_sent stores outbound_wamid' );
sa_test_assert( SA_WhatsApp_Outbox::apply_status_webhook( 'wamid.out.999', 'read', time() ), 'Webhook updates SENT -> READ' );
sa_test_assert( ! SA_WhatsApp_Outbox::apply_status_webhook( 'wamid.out.999', 'sent', time() ), 'Late sent status cannot downgrade READ' );

// 4) Hybrid Draft + Coexistence Phone Echo tracking
$draft = SA_WhatsApp_Outbox::enqueue( [
    'provider'           => 'whatsapp_cloud',
    'inbound_message_id' => 'wamid.inbound.002',
    'recipient_phone'    => '967777333444',
    'delivery_mode'      => SA_WhatsApp_Outbox::MODE_DRAFT_ONLY,
    'reply_text'         => 'مسودة رد للعميل',
] );
sa_test_assert( 'DRAFT_READY' === ( $draft['row']['status'] ?? '' ), 'Draft mode stores DRAFT_READY' );
$echo_res = SA_WhatsApp_Outbox::mark_phone_echo( '967777333444', 'wamid.echo.555' );
sa_test_assert( 1 === $echo_res['closed_count'], 'Phone echo closes open DRAFT_READY record' );
$updated_draft = SA_WhatsApp_Outbox::get_by_id( $draft['id'] );
sa_test_assert( SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO === ( $updated_draft['status'] ?? '' ), 'Draft marked SENT_VIA_PHONE_ECHO' );
sa_test_assert( SA_WhatsApp_Outbox::is_phone_echo_active( '967777333444' ), 'Human echo cooldown active after phone reply' );

// 5) Pending approval single consumption + decision audit log
$sh = SA_WhatsApp_Outbox::hash_sender( '967777333444' );
$act = SA_Agent_Store::create_pending_action( $sh, 42, 'cart_add', [ 'product_id' => 101, 'qty' => 2 ], 'إضافة منتج للسلة' );
sa_test_assert( ! empty( $act['id'] ), 'Pending action created' );
$active = SA_Agent_Store::get_active_pending_action( $sh );
sa_test_assert( $active && $active['id'] === $act['id'], 'Active pending action retrieved' );
sa_test_assert( SA_Agent_Store::resolve_pending_action( $act['id'], SA_Agent_Store::ACTION_APPROVED, 'customer_text', [ 'cart_key' => 'abc' ] ), 'First approval resolves action' );
sa_test_assert( ! SA_Agent_Store::resolve_pending_action( $act['id'], SA_Agent_Store::ACTION_APPROVED, 'customer_text' ), 'Duplicate approval cannot double-execute' );

$log_id = SA_Agent_Store::record_decision( [
    'trace_id'      => 'tr_001',
    'intent'        => 'product_inquiry',
    'selected_tool' => 'smart_search',
    'engine_used'   => 'gateway',
    'delivery_mode' => 'auto_api',
] );
sa_test_assert( $log_id > 0, 'Agent decision audit logged' );

echo "ALL PHASE 1 TESTS PASSED!\n";
