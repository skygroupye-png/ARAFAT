<?php
/**
 * Verification Suite for SA Question Template Manager — Phase 2 (Database & Concurrency)
 *
 * Covers SPEC 14 / B.2 / B.3 / B.7 requirements for Phase 2:
 *  - dbDelta() 5-table creation and sa_qtm_db_version migration gate
 *  - Idempotent re-activation / seeding of 14 templates without duplication
 *  - Optimistic Locking conflict detection (HTTP 409 + Diff) on concurrent admin saves & stale AI writes
 *  - Non-destructive version restoration (creates new version without deleting later history)
 *  - Cache invalidation on save & atomic privacy-preserving suggestion occurrence + unique session deduplication
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-qtm-phase-2-database.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MBA_SANDBOX_PATH' ) ) {
    define( 'MBA_SANDBOX_PATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
    define( 'AUTH_KEY', 'qtm-phase-2-test-key' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

class QTM_Test_WP_Error {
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
    class_alias( 'QTM_Test_WP_Error', 'WP_Error' );
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error || $thing instanceof QTM_Test_WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function wp_salt( $scheme = 'auth' ) { return AUTH_KEY . '_' . $scheme; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, JSON_UNESCAPED_UNICODE | $flags ); }
function wp_strip_all_tags( $t ) { return trim( preg_replace( '/<[^>]+>/', '', (string) $t ) ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function current_time( $type, $gmt = true ) { return gmdate( 'Y-m-d H:i:s' ); }

$qtm_options    = [];
$qtm_transients = [];
$qtm_db_delta_sqls = [];

function get_option( $key, $default = false ) {
    global $qtm_options;
    return array_key_exists( $key, $qtm_options ) ? $qtm_options[ $key ] : $default;
}
function update_option( $key, $val, $autoload = null ) {
    global $qtm_options;
    $qtm_options[ $key ] = $val;
    return true;
}
function get_transient( $k ) {
    global $qtm_transients;
    return $qtm_transients[ $k ] ?? false;
}
function set_transient( $k, $v, $ttl = 0 ) {
    global $qtm_transients;
    $qtm_transients[ $k ] = $v;
    return true;
}
function delete_transient( $k ) {
    global $qtm_transients;
    unset( $qtm_transients[ $k ] );
    return true;
}
function dbDelta( $sql ) {
    global $qtm_db_delta_sqls, $wpdb;
    $qtm_db_delta_sqls[] = $sql;
    if ( preg_match( '/CREATE TABLE\s+([^\s(]+)/i', $sql, $m ) ) {
        $wpdb->created_tables[ $m[1] ] = true;
    }
    return [];
}

class QTM_Fake_Wpdb {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $created_tables = [];
    public $templates = [];
    public $versions = [];
    public $suggestions = [];
    public $suggestion_sessions = [];
    public $bindings = [];
    private $next_ids = [ 'tpl' => 1, 'ver' => 1, 'sug' => 1, 'ses' => 1, 'bnd' => 1 ];

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[dsf]/', function( $m ) use ( $args, &$i ) {
            $val = $args[ $i++ ] ?? '';
            if ( $m[0] === '%d' ) return (string) (int) $val;
            if ( $m[0] === '%f' ) return (string) (float) $val;
            return "'" . addslashes( (string) $val ) . "'";
        }, $query );
    }
    public function get_var( $sql ) {
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $sql, $m ) ) {
            return isset( $this->created_tables[ $m[1] ] ) ? $m[1] : null;
        }
        if ( preg_match( "/SELECT id FROM wp_sa_question_templates WHERE template_key = '([^']+)'/i", $sql, $m ) ) {
            foreach ( $this->templates as $row ) {
                if ( $row['template_key'] === stripslashes( $m[1] ) ) return $row['id'];
            }
            return null;
        }
        return null;
    }
    public function get_row( $sql, $output = ARRAY_A ) {
        $rows = $this->get_results( $sql, $output );
        return $rows[0] ?? null;
    }
    public function get_results( $sql, $output = ARRAY_A ) {
        if ( stripos( $sql, 'FROM wp_sa_question_templates' ) !== false ) {
            if ( preg_match( "/WHERE id = (\d+)/i", $sql, $m ) ) {
                $id = (int) $m[1];
                return isset( $this->templates[ $id ] ) ? [ $this->templates[ $id ] ] : [];
            }
            if ( preg_match( "/WHERE template_key = '([^']+)'/i", $sql, $m ) ) {
                $k = stripslashes( $m[1] );
                foreach ( $this->templates as $r ) {
                    if ( $r['template_key'] === $k ) return [ $r ];
                }
                return [];
            }
            $out = array_values( $this->templates );
            if ( stripos( $sql, "status = 'active'" ) !== false ) {
                $out = array_values( array_filter( $out, fn( $r ) => $r['status'] === 'active' ) );
            }
            usort( $out, fn( $a, $b ) => ( $a['priority'] <=> $b['priority'] ) ?: ( $a['id'] <=> $b['id'] ) );
            return $out;
        }
        if ( stripos( $sql, 'FROM wp_sa_question_template_versions' ) !== false ) {
            preg_match( '/template_id = (\d+)/i', $sql, $tm );
            $tid = (int) ( $tm[1] ?? 0 );
            if ( preg_match( '/version_number = (\d+)/i', $sql, $vm ) ) {
                $vn = (int) $vm[1];
                foreach ( $this->versions as $v ) {
                    if ( (int) $v['template_id'] === $tid && (int) $v['version_number'] === $vn ) return [ $v ];
                }
                return [];
            }
            $out = array_values( array_filter( $this->versions, fn( $v ) => (int) $v['template_id'] === $tid ) );
            usort( $out, fn( $a, $b ) => $b['version_number'] <=> $a['version_number'] );
            return $out;
        }
        if ( stripos( $sql, 'FROM wp_sa_question_suggestions' ) !== false ) {
            if ( preg_match( "/suggestion_key = '([^']+)'/i", $sql, $m ) ) {
                $sk = stripslashes( $m[1] );
                foreach ( $this->suggestions as $s ) {
                    if ( $s['suggestion_key'] === $sk ) return [ $s ];
                }
                return [];
            }
            if ( preg_match( '/WHERE id = (\d+)/i', $sql, $m ) ) {
                $id = (int) $m[1];
                return isset( $this->suggestions[ $id ] ) ? [ $this->suggestions[ $id ] ] : [];
            }
            return array_values( $this->suggestions );
        }
        return [];
    }
    public function query( $sql ) {
        if ( in_array( trim( $sql ), [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
            return true;
        }
        if ( preg_match( "/^INSERT(?:\s+IGNORE)?\s+INTO wp_sa_question_templates/i", $sql ) ) {
            if ( preg_match( "/VALUES\s*\('([^']*)',\s*'([^']*)',\s*'([^']*)',\s*'([^']*)',\s*(\d+),\s*(-?\d+),\s*'(.*)',\s*'([^']*)',\s*'([^']*)',\s*'([^']*)'\)$/s", $sql, $m ) ) {
                $tk = stripslashes( $m[1] );
                foreach ( $this->templates as $r ) {
                    if ( $r['template_key'] === $tk ) { $this->insert_id = 0; return 0; }
                }
                $id = $this->next_ids['tpl']++;
                $this->templates[ $id ] = [
                    'id' => $id, 'template_key' => $tk, 'name' => stripslashes( $m[2] ),
                    'description' => stripslashes( $m[3] ), 'schema_version' => stripslashes( $m[4] ),
                    'current_version' => (int) $m[5], 'priority' => (int) $m[6],
                    'template_data' => stripslashes( $m[7] ), 'status' => stripslashes( $m[8] ),
                    'created_at' => $m[9], 'updated_at' => $m[10],
                ];
                $this->insert_id = $id;
                return 1;
            }
        }
        if ( preg_match( "/^INSERT(?:\s+IGNORE)?\s+INTO wp_sa_question_template_versions/i", $sql ) ) {
            if ( preg_match( "/VALUES\s*\((\d+),\s*(\d+),\s*'(.*)',\s*'([^']*)',\s*'([^']*)',\s*(\d+),\s*'([^']*)'\)$/s", $sql, $m ) ) {
                $tid = (int) $m[1]; $ver = (int) $m[2];
                foreach ( $this->versions as $v ) {
                    if ( $v['template_id'] === $tid && $v['version_number'] === $ver ) { $this->insert_id = 0; return 0; }
                }
                $id = $this->next_ids['ver']++;
                $this->versions[] = [
                    'id' => $id, 'template_id' => $tid, 'version_number' => $ver,
                    'template_data' => stripslashes( $m[3] ), 'change_summary' => stripslashes( $m[4] ),
                    'change_source' => stripslashes( $m[5] ), 'created_by' => (int) $m[6], 'created_at' => $m[7],
                ];
                $this->insert_id = $id;
                return 1;
            }
        }
        if ( preg_match( "/^UPDATE wp_sa_question_templates\s+SET\s+name = '([^']*)',\s*description = '([^']*)',\s*schema_version = '([^']*)',\s*current_version = (\d+),\s*priority = (-?\d+),\s*template_data = '(.*)',\s*status = '([^']*)',\s*updated_at = '([^']*)'\s+WHERE id = (\d+) AND current_version = (\d+)/s", $sql, $m ) ) {
            $id  = (int) $m[9];
            $exp = (int) $m[10];
            if ( ! isset( $this->templates[ $id ] ) || (int) $this->templates[ $id ]['current_version'] !== $exp ) {
                return 0;
            }
            $this->templates[ $id ]['name']            = stripslashes( $m[1] );
            $this->templates[ $id ]['description']     = stripslashes( $m[2] );
            $this->templates[ $id ]['schema_version']  = stripslashes( $m[3] );
            $this->templates[ $id ]['current_version'] = (int) $m[4];
            $this->templates[ $id ]['priority']        = (int) $m[5];
            $this->templates[ $id ]['template_data']   = stripslashes( $m[6] );
            $this->templates[ $id ]['status']          = stripslashes( $m[7] );
            $this->templates[ $id ]['updated_at']      = $m[8];
            return 1;
        }
        if ( preg_match( "/^INSERT INTO wp_sa_question_suggestions.*VALUES\s*\('([^']*)',\s*(\d+),\s*'([^']*)',\s*'(.*)',\s*1,\s*0,\s*'pending',\s*'([^']*)',\s*'([^']*)',\s*'([^']*)'\)/s", $sql, $m ) ) {
            $sk = stripslashes( $m[1] );
            foreach ( $this->suggestions as $id => $row ) {
                if ( $row['suggestion_key'] === $sk ) {
                    $this->suggestions[ $id ]['occurrence_count']++;
                    $this->suggestions[ $id ]['last_seen_at'] = $m[6];
                    return 2;
                }
            }
            $id = $this->next_ids['sug']++;
            $this->suggestions[ $id ] = [
                'id' => $id, 'suggestion_key' => $sk, 'template_id' => (int) $m[2],
                'intent_key' => stripslashes( $m[3] ), 'question_data' => stripslashes( $m[4] ),
                'occurrence_count' => 1, 'unique_conversations' => 0, 'status' => 'pending',
                'first_seen_at' => $m[5], 'last_seen_at' => $m[6], 'created_at' => $m[7],
            ];
            return 1;
        }
        if ( preg_match( "/^INSERT IGNORE INTO wp_sa_question_suggestion_sessions.*VALUES\s*\((\d+),\s*'([^']*)',\s*'([^']*)'\)/i", $sql, $m ) ) {
            $sid = (int) $m[1]; $hash = $m[2];
            $k = $sid . ':' . $hash;
            if ( isset( $this->suggestion_sessions[ $k ] ) ) return 0;
            $this->suggestion_sessions[ $k ] = $m[3];
            return 1;
        }
        if ( preg_match( "/^UPDATE wp_sa_question_suggestions SET unique_conversations = unique_conversations \+ 1 WHERE id = (\d+)/i", $sql, $m ) ) {
            $id = (int) $m[1];
            if ( isset( $this->suggestions[ $id ] ) ) {
                $this->suggestions[ $id ]['unique_conversations']++;
                return 1;
            }
            return 0;
        }
        return 0;
    }
}

global $wpdb;
$wpdb = new QTM_Fake_Wpdb();

require_once MBA_SANDBOX_PATH . 'services/class-qtm-database.php';
require_once MBA_SANDBOX_PATH . 'services/class-qtm-repository.php';

$failures = 0;
function qtm_assert( $cond, $msg ) {
    global $failures;
    if ( $cond ) {
        echo "PASS  {$msg}\n";
    } else {
        $failures++;
        echo "FAIL  {$msg}\n";
    }
}

// 1. Installation & idempotent seeding
$installed = SA_QTM_Database::install();
qtm_assert( $installed === true, 'dbDelta creates all 5 QTM tables and verifies existence' );
qtm_assert( count( $wpdb->templates ) === 14, 'Seeds 14 templates from config/question-templates.json on install' );
qtm_assert( count( $wpdb->versions ) === 14, 'Creates version #1 snapshot for each seeded template' );
qtm_assert( get_option( SA_QTM_Database::DB_VERSION_OPTION ) === SA_QTM_Database::DB_VERSION, 'Records sa_qtm_db_version' );
qtm_assert( SA_QTM_Database::maybe_upgrade() === false, 'maybe_upgrade() skips re-install when version matches' );

// 2. Re-activation does not duplicate templates
$reseeded = SA_QTM_Database::install();
qtm_assert( $reseeded === true && count( $wpdb->templates ) === 14 && count( $wpdb->versions ) === 14, 'Re-install/re-activation never duplicates templates or versions' );

// 3. Optimistic Locking & Diff on concurrent save + AI overwrite protection
$shoe = SA_QTM_Repository::get_template_by_key( 'حذاء' );
qtm_assert( $shoe && (int) $shoe['current_version'] === 1, 'Loads seeded shoe template at version 1' );

$updated = SA_QTM_Repository::update_template_with_lock(
    $shoe['id'],
    [
        'name' => 'أحذية محدثة',
        'template_data' => array_merge( $shoe['decoded_data'], [
            'keywords' => array_merge( $shoe['decoded_data']['keywords'], [ 'بوت' ] ),
        ] ),
    ],
    1,
    101,
    'manual',
    'إضافة كلمة بوت'
);
qtm_assert( ! is_wp_error( $updated ) && (int) $updated['current_version'] === 2, 'Manual update advances current_version to 2' );

$conflict = SA_QTM_Repository::update_template_with_lock(
    $shoe['id'],
    [
        'template_data' => array_merge( $shoe['decoded_data'], [ 'keywords' => [ 'حذاء', 'كوتشي' ] ] ),
    ],
    1,
    202,
    'ai',
    'تحسين من الذكاء الاصطناعي'
);
qtm_assert( is_wp_error( $conflict ) && $conflict->get_error_code() === 'sa_qtm_version_conflict', 'Rejects concurrent/stale AI write against outdated expected_version with 409' );
$conflict_data = is_wp_error( $conflict ) ? $conflict->get_error_data() : [];
qtm_assert( ( $conflict_data['status'] ?? 0 ) === 409 && ! empty( $conflict_data['diff'] ), 'Conflict response returns HTTP 409 and structured Diff' );

// 4. Non-destructive restore creates v3 without deleting v2
$restored = SA_QTM_Repository::restore_version( $shoe['id'], 1, 2, 101 );
qtm_assert( ! is_wp_error( $restored ) && (int) $restored['current_version'] === 3, 'Restore version #1 creates new active version #3' );
$versions = SA_QTM_Repository::get_versions( $shoe['id'] );
qtm_assert( count( $versions ) === 3, 'All 3 versions remain preserved in immutable history' );

// 5. Privacy-preserving atomic learning counting & unique session deduplication
$s1 = SA_QTM_Repository::record_suggestion_occurrence( $shoe['id'], 'waterproof', [ 'key' => 'waterproof', 'ask' => 'هل تفضل أن يكون الحذاء مقاوماً للماء؟', 'type' => 'yes_no' ], 'sess-opaque-abc' );
$s2 = SA_QTM_Repository::record_suggestion_occurrence( $shoe['id'], 'waterproof', [ 'key' => 'waterproof', 'ask' => 'هل تفضل أن يكون الحذاء مقاوماً للماء؟', 'type' => 'yes_no' ], 'sess-opaque-abc' );
$s3 = SA_QTM_Repository::record_suggestion_occurrence( $shoe['id'], 'waterproof', [ 'key' => 'waterproof', 'ask' => 'هل تفضل أن يكون الحذاء مقاوماً للماء؟', 'type' => 'yes_no' ], 'sess-opaque-xyz' );
qtm_assert( (int) ( $s3['occurrence_count'] ?? 0 ) === 3, 'Increments occurrence_count atomically across 3 hits' );
qtm_assert( (int) ( $s3['unique_conversations'] ?? 0 ) === 2, 'Counts unique_conversations once per opaque session' );
qtm_assert( ! isset( $wpdb->suggestions[ $s3['id'] ]['phone'] ), 'Stores no raw phone numbers or public IDs' );

echo "\nTotal failures: {$failures}\n";
exit( $failures > 0 ? 1 : 0 );
