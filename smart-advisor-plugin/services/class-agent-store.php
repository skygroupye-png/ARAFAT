<?php
/**
 * Smart Advisor - Agent Approval & Decision Audit Store
 * Version: 7.0.0
 *
 * Manages:
 *  - Pending sensitive agent actions waiting for explicit customer approval (sa_agent_pending_actions)
 *  - Structured agent decision telemetry & reasoning traces (sa_agent_decision_logs)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Agent_Store {

    const TABLE_PENDING_ACTIONS = 'sa_agent_pending_actions';
    const TABLE_DECISION_LOGS   = 'sa_agent_decision_logs';

    const ACTION_PENDING  = 'PENDING_APPROVAL';
    const ACTION_APPROVED = 'APPROVED_EXECUTED';
    const ACTION_REJECTED = 'REJECTED';
    const ACTION_EXPIRED  = 'EXPIRED';
    const ACTION_FAILED   = 'FAILED';

    const DEFAULT_ACTION_TTL_SECONDS = 600;
    const DEFAULT_RETENTION_DAYS     = 14;

    /**
     * Store a pending sensitive action awaiting explicit customer confirmation.
     */
    public static function create_pending_action( $sender_hash, $user_id, $action_type, array $payload, $summary_text, $ttl_seconds = self::DEFAULT_ACTION_TTL_SECONDS, $idempotency_key = '' ) {
        if ( class_exists( 'SA_Customer_Database' ) ) {
            SA_Customer_Database::maybe_upgrade();
        }
        global $wpdb;
        $table       = $wpdb->prefix . self::TABLE_PENDING_ACTIONS;
        $sender_hash = substr( trim( (string) $sender_hash ), 0, 64 );
        $action_type = substr( sanitize_key( (string) $action_type ) ?: 'cart_add', 0, 40 );
        if ( '' === $sender_hash ) {
            return null;
        }

        // Expire older still-pending actions for the same sender so confirmation stays unambiguous.
        $now_ts = time();
        $now    = gmdate( 'Y-m-d H:i:s', $now_ts );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 resolved_at = %s,
                 updated_at = %s
             WHERE sender_hash = %s
               AND status = %s",
            self::ACTION_EXPIRED,
            $now,
            $now,
            $sender_hash,
            self::ACTION_PENDING
        ) );

        $token      = self::generate_token();
        $ttl        = max( 60, min( 3600, absint( $ttl_seconds ) ) );
        $expires_at = gmdate( 'Y-m-d H:i:s', $now_ts + $ttl );

        $inserted = $wpdb->insert(
            $table,
            [
                'action_token'    => $token,
                'sender_hash'     => $sender_hash,
                'user_id'         => $user_id ? absint( $user_id ) : null,
                'action_type'     => $action_type,
                'action_payload'  => wp_json_encode( $payload ),
                'summary_text'    => sanitize_textarea_field( (string) $summary_text ),
                'status'          => self::ACTION_PENDING,
                'idempotency_key' => substr( sanitize_text_field( (string) $idempotency_key ), 0, 191 ),
                'expires_at'      => $expires_at,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
            [ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        if ( false === $inserted ) {
            return null;
        }

        return self::get_action_by_token( $token );
    }

    /**
     * Get currently active (unexpired, unconsumed) pending action for a sender.
     */
    public static function get_active_pending_action( $sender_hash ) {
        $sender_hash = substr( trim( (string) $sender_hash ), 0, 64 );
        if ( '' === $sender_hash ) {
            return null;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_PENDING_ACTIONS;
        $now   = gmdate( 'Y-m-d H:i:s', time() );

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE sender_hash = %s
               AND status = %s
               AND expires_at >= %s
             ORDER BY id DESC
             LIMIT 1",
            $sender_hash,
            self::ACTION_PENDING,
            $now
        ), ARRAY_A );

        if ( ! is_array( $row ) ) {
            return null;
        }
        $decoded = json_decode( (string) ( $row['action_payload'] ?? '' ), true );
        $row['payload'] = is_array( $decoded ) ? $decoded : [];
        return $row;
    }

    /**
     * Atomically consume a pending action (prevents double-execution on retries/concurrent replies).
     */
    public static function resolve_pending_action( $action_id, $new_status, $decision_source = 'customer_text', $execution_result = null ) {
        $action_id = absint( $action_id );
        if ( ! $action_id ) {
            return false;
        }
        if ( ! in_array( $new_status, [ self::ACTION_APPROVED, self::ACTION_REJECTED, self::ACTION_EXPIRED, self::ACTION_FAILED ], true ) ) {
            return false;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_PENDING_ACTIONS;
        $now   = gmdate( 'Y-m-d H:i:s', time() );
        $encoded_result = null === $execution_result ? null : wp_json_encode( $execution_result );
        $result_sql     = null !== $encoded_result ? '%s' : 'NULL';
        $params         = [
            $new_status,
            substr( sanitize_key( (string) $decision_source ), 0, 40 ),
        ];
        if ( null !== $encoded_result ) {
            $params[] = (string) $encoded_result;
        }
        $params[] = $now;
        $params[] = $now;
        $params[] = $action_id;
        $params[] = self::ACTION_PENDING;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 decision_source = %s,
                 execution_result = {$result_sql},
                 resolved_at = %s,
                 updated_at = %s
             WHERE id = %d
               AND status = %s",
            $params
        ) );

        return 1 === (int) $updated;
    }

    public static function get_action_by_token( $token ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_PENDING_ACTIONS;
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE action_token = %s LIMIT 1", (string) $token ), ARRAY_A );
        if ( is_array( $row ) ) {
            $decoded = json_decode( (string) ( $row['action_payload'] ?? '' ), true );
            $row['payload'] = is_array( $decoded ) ? $decoded : [];
        }
        return $row;
    }

    /**
     * Record a structured agent decision audit entry (non-blocking).
     */
    public static function record_decision( array $entry ) {
        if ( class_exists( 'SA_Customer_Database' ) ) {
            SA_Customer_Database::maybe_upgrade();
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_DECISION_LOGS;
        $now   = gmdate( 'Y-m-d H:i:s', time() );

        $meta = $entry['decision_meta'] ?? null;
        $meta_json = null === $meta ? null : ( is_string( $meta ) ? $meta : wp_json_encode( $meta ) );

        $inserted = $wpdb->insert(
            $table,
            [
                'trace_id'           => substr( sanitize_text_field( (string) ( $entry['trace_id'] ?? '' ) ), 0, 64 ),
                'provider'           => substr( sanitize_key( (string) ( $entry['provider'] ?? 'whatsapp_cloud' ) ), 0, 40 ),
                'inbound_message_id' => substr( sanitize_text_field( (string) ( $entry['inbound_message_id'] ?? '' ) ), 0, 191 ),
                'sender_hash'        => substr( sanitize_text_field( (string) ( $entry['sender_hash'] ?? '' ) ), 0, 64 ),
                'user_id'            => ! empty( $entry['user_id'] ) ? absint( $entry['user_id'] ) : null,
                'intent'             => substr( sanitize_key( (string) ( $entry['intent'] ?? '' ) ), 0, 60 ),
                'selected_tool'      => substr( sanitize_key( (string) ( $entry['selected_tool'] ?? '' ) ), 0, 60 ),
                'engine_used'        => substr( sanitize_key( (string) ( $entry['engine_used'] ?? '' ) ), 0, 40 ),
                'fallback_triggered' => ! empty( $entry['fallback_triggered'] ) ? 1 : 0,
                'delivery_mode'      => substr( sanitize_key( (string) ( $entry['delivery_mode'] ?? 'auto_api' ) ), 0, 30 ),
                'approval_required'  => ! empty( $entry['approval_required'] ) ? 1 : 0,
                'outcome'            => substr( strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $entry['outcome'] ?? 'SUCCESS' ) ) ), 0, 30 ) ?: 'SUCCESS',
                'latency_ms'         => absint( $entry['latency_ms'] ?? 0 ),
                'request_excerpt'    => ( function_exists( 'mb_substr' ) ? mb_substr( sanitize_text_field( (string) ( $entry['request_excerpt'] ?? '' ) ), 0, 200, 'UTF-8' ) : substr( sanitize_text_field( (string) ( $entry['request_excerpt'] ?? '' ) ), 0, 200 ) ),
                'decision_meta'      => $meta_json,
                'created_at'         => $now,
            ],
            [ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s' ]
        );

        return false !== $inserted ? (int) $wpdb->insert_id : 0;
    }

    public static function list_recent_decisions( $limit = 50, $intent = '' ) {
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_DECISION_LOGS;
        $limit  = max( 1, min( 200, absint( $limit ) ) );
        $intent = sanitize_key( (string) $intent );
        if ( '' !== $intent ) {
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE intent = %s ORDER BY id DESC LIMIT %d",
                $intent,
                $limit
            ), ARRAY_A );
        }
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
            $limit
        ), ARRAY_A );
    }

    public static function purge_old_records( $retention_days = null ) {
        if ( null === $retention_days && class_exists( 'SA_WhatsApp_Settings' ) ) {
            $cfg = SA_WhatsApp_Settings::get_config();
            $retention_days = absint( $cfg['inbox_retention_days'] ?? self::DEFAULT_RETENTION_DAYS );
        }
        $days   = max( 1, min( 90, absint( $retention_days ?: self::DEFAULT_RETENTION_DAYS ) ) );
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
        $now    = gmdate( 'Y-m-d H:i:s', time() );

        global $wpdb;
        $actions_table = $wpdb->prefix . self::TABLE_PENDING_ACTIONS;
        $logs_table    = $wpdb->prefix . self::TABLE_DECISION_LOGS;

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$actions_table}
             SET status = %s, resolved_at = %s, updated_at = %s
             WHERE status = %s AND expires_at < %s
             LIMIT 200",
            self::ACTION_EXPIRED,
            $now,
            $now,
            self::ACTION_PENDING,
            $cutoff
        ) );

        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$actions_table}
             WHERE status IN (%s, %s, %s, %s)
               AND updated_at < %s
             LIMIT 500",
            self::ACTION_APPROVED,
            self::ACTION_REJECTED,
            self::ACTION_EXPIRED,
            self::ACTION_FAILED,
            $cutoff
        ) );

        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$logs_table} WHERE created_at < %s LIMIT 500",
            $cutoff
        ) );
    }

    private static function generate_token() {
        try {
            return bin2hex( random_bytes( 16 ) );
        } catch ( Exception $e ) {
            return substr( md5( wp_generate_password( 32, true, true ) . microtime( true ) ), 0, 32 );
        }
    }
}
