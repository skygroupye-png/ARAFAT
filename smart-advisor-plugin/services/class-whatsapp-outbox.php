<?php
/**
 * Smart Advisor - Independent WhatsApp Outbox & Coexistence Delivery Layer
 * Version: 7.0.0
 *
 * Separates reply decision generation from outbound delivery so every reply is:
 *  - Deduplicated via deterministic idempotency keys
 *  - Tracked across QUEUED -> SENDING -> SENT -> DELIVERED -> READ / FAILED
 *  - Compatible with Hybrid Free/Paid WhatsApp Coexistence (DRAFT_READY & smb_message_echoes)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Outbox {

    const TABLE_OUTBOX = 'sa_whatsapp_outbox';

    const STATUS_QUEUED              = 'QUEUED';
    const STATUS_DRAFT_READY         = 'DRAFT_READY';
    const STATUS_SENDING             = 'SENDING';
    const STATUS_SENT                = 'SENT';
    const STATUS_DELIVERED           = 'DELIVERED';
    const STATUS_READ                = 'READ';
    const STATUS_PARTIAL_FAILED      = 'PARTIAL_FAILED';
    const STATUS_FAILED              = 'FAILED';
    const STATUS_UNCERTAIN           = 'UNCERTAIN';
    const STATUS_SENT_VIA_PHONE_ECHO = 'SENT_VIA_PHONE_ECHO';
    const STATUS_SUPERSEDED_BY_PHONE = 'SUPERSEDED_BY_PHONE';
    const STATUS_CANCELLED           = 'CANCELLED';

    const MODE_AUTO_API        = 'auto_api';
    const MODE_DRAFT_ONLY      = 'draft_only';
    const MODE_SCHEDULE_HYBRID = 'schedule_hybrid';

    const DEFAULT_RETENTION_DAYS = 14;
    const SENDING_LEASE_SECONDS  = 45;

    /**
     * Build a deterministic idempotency key for outbound messages.
     */
    public static function build_idempotency_key( $provider, $inbound_message_id = '', $explicit_key = '' ) {
        $provider = substr( sanitize_key( (string) $provider ) ?: 'whatsapp_cloud', 0, 40 );
        $explicit = trim( (string) $explicit_key );
        if ( '' !== $explicit ) {
            return substr( preg_replace( '/\s+/', '', $explicit ), 0, 191 );
        }
        $inbound = trim( (string) $inbound_message_id );
        if ( '' !== $inbound ) {
            $clean_id = preg_replace( '/\s+/', '', $inbound );
            $raw = $provider . ':' . $clean_id;
            if ( strlen( $raw ) <= 191 ) {
                return $raw;
            }
            return $provider . ':h:' . hash( 'sha256', $clean_id );
        }
        return 'manual:' . self::generate_token();
    }

    /**
     * Normalize phone identifier into consistent sender hash matching SA_WhatsApp_Inbox.
     */
    public static function hash_sender( $phone_or_sender ) {
        if ( class_exists( 'SA_WhatsApp_Inbox' ) && method_exists( 'SA_WhatsApp_Inbox', 'hash_value' ) ) {
            return SA_WhatsApp_Inbox::hash_value( $phone_or_sender );
        }
        $secret = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_salt';
        return hash_hmac( 'sha256', strtolower( trim( (string) $phone_or_sender ) ), $secret );
    }

    /**
     * Enqueue a reply in the independent Outbox table idempotently.
     *
     * @param array $args
     * @return array{outcome:string,id:int,row:array|null}
     */
    public static function enqueue( array $args ) {
        if ( class_exists( 'SA_Customer_Database' ) ) {
            SA_Customer_Database::maybe_upgrade();
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;

        $provider           = substr( sanitize_key( (string) ( $args['provider'] ?? 'whatsapp_cloud' ) ) ?: 'whatsapp_cloud', 0, 40 );
        $inbound_message_id = substr( trim( (string) ( $args['inbound_message_id'] ?? '' ) ), 0, 191 );
        $idempotency_key    = self::build_idempotency_key( $provider, $inbound_message_id, (string) ( $args['idempotency_key'] ?? '' ) );
        $recipient_phone    = substr( preg_replace( '/[^0-9+]/', '', (string) ( $args['recipient_phone'] ?? '' ) ), 0, 32 );
        $sender_hash        = trim( (string) ( $args['sender_hash'] ?? '' ) );
        if ( '' === $sender_hash && '' !== $recipient_phone ) {
            $sender_hash = self::hash_sender( preg_replace( '/[^0-9]/', '', $recipient_phone ) );
        }
        $sender_hash = substr( $sender_hash, 0, 64 );

        $delivery_mode = sanitize_key( (string) ( $args['delivery_mode'] ?? self::MODE_AUTO_API ) );
        if ( ! in_array( $delivery_mode, [ self::MODE_AUTO_API, self::MODE_DRAFT_ONLY, self::MODE_SCHEDULE_HYBRID ], true ) ) {
            $delivery_mode = self::MODE_AUTO_API;
        }

        $message_type = sanitize_key( (string) ( $args['message_type'] ?? 'text' ) ) ?: 'text';
        $message_type = substr( $message_type, 0, 30 );
        $reply_text   = (string) ( $args['reply_text'] ?? '' );
        $payload_json = isset( $args['payload'] ) ? wp_json_encode( $args['payload'] ) : ( isset( $args['payload_json'] ) ? (string) $args['payload_json'] : null );

        $initial_status = (string) ( $args['status'] ?? ( self::MODE_DRAFT_ONLY === $delivery_mode ? self::STATUS_DRAFT_READY : self::STATUS_QUEUED ) );
        if ( ! self::is_valid_status( $initial_status ) ) {
            $initial_status = self::STATUS_QUEUED;
        }

        $inbox_id     = isset( $args['inbox_id'] ) && $args['inbox_id'] ? absint( $args['inbox_id'] ) : 0;
        $max_attempts = max( 1, min( 10, absint( $args['max_attempts'] ?? 3 ) ) );
        $now_ts       = time();
        $now          = gmdate( 'Y-m-d H:i:s', $now_ts );
        $next_attempt = isset( $args['next_attempt_at'] ) ? (string) $args['next_attempt_at'] : ( self::STATUS_QUEUED === $initial_status ? $now : null );

        $inbox_sql        = $inbox_id > 0 ? '%d' : 'NULL';
        $payload_sql      = null !== $payload_json ? '%s' : 'NULL';
        $next_attempt_sql = ( is_string( $next_attempt ) && '' !== $next_attempt ) ? '%s' : 'NULL';

        $params = [
            $idempotency_key,
            $provider,
            $inbound_message_id,
        ];
        if ( $inbox_id > 0 ) {
            $params[] = $inbox_id;
        }
        $params[] = $recipient_phone;
        $params[] = $sender_hash;
        $params[] = $delivery_mode;
        $params[] = $message_type;
        $params[] = $reply_text;
        if ( null !== $payload_json ) {
            $params[] = (string) $payload_json;
        }
        $params[] = $initial_status;
        $params[] = $max_attempts;
        if ( is_string( $next_attempt ) && '' !== $next_attempt ) {
            $params[] = $next_attempt;
        }
        $params[] = $now;
        $params[] = $now;

        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$table}
             (idempotency_key, provider, inbound_message_id, inbox_id, recipient_phone, sender_hash, delivery_mode, message_type, reply_text, payload_json, status, max_attempts, next_attempt_at, created_at, updated_at)
             VALUES (%s, %s, %s, {$inbox_sql}, %s, %s, %s, %s, %s, {$payload_sql}, %s, %d, {$next_attempt_sql}, %s, %s)",
            $params
        ) );

        if ( false === $inserted ) {
            return [ 'outcome' => 'db_error', 'id' => 0, 'row' => null ];
        }

        $row = self::get_by_idempotency_key( $idempotency_key );
        if ( 1 === (int) $inserted ) {
            return [
                'outcome' => 'created',
                'id'      => $row ? (int) $row['id'] : (int) $wpdb->insert_id,
                'row'     => $row,
            ];
        }

        return [
            'outcome' => 'existing',
            'id'      => $row ? (int) $row['id'] : 0,
            'row'     => $row,
        ];
    }

    /**
     * Atomically claim an Outbox record for delivery (prevents duplicate sends across concurrent workers).
     *
     * @param int  $outbox_id
     * @param bool $allow_draft Set true ONLY for explicit Admin "Send Now" so DRAFT_READY transitions atomically to SENDING.
     * @return array{claimed:bool,owner_token?:string,row?:array,reason?:string}
     */
    public static function claim_for_send( $outbox_id, $allow_draft = false ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return [ 'claimed' => false, 'reason' => 'invalid_id' ];
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $row   = self::get_by_id( $outbox_id );
        if ( ! $row ) {
            return [ 'claimed' => false, 'reason' => 'not_found' ];
        }

        $status = (string) ( $row['status'] ?? '' );
        $blocked_statuses = [
            self::STATUS_SENDING,
            self::STATUS_SENT,
            self::STATUS_DELIVERED,
            self::STATUS_READ,
            self::STATUS_UNCERTAIN,
            self::STATUS_SENT_VIA_PHONE_ECHO,
            self::STATUS_SUPERSEDED_BY_PHONE,
            self::STATUS_CANCELLED,
        ];
        if ( ! $allow_draft ) {
            $blocked_statuses[] = self::STATUS_DRAFT_READY;
        }
        if ( in_array( $status, $blocked_statuses, true ) ) {
            $reason = self::STATUS_UNCERTAIN === $status
                ? 'uncertain_requires_review'
                : ( self::STATUS_SENDING === $status ? 'already_sending' : 'terminal_or_draft' );
            return [ 'claimed' => false, 'reason' => $reason, 'row' => $row ];
        }

        $now_ts      = time();
        $now         = gmdate( 'Y-m-d H:i:s', $now_ts );
        $owner_token = self::generate_token();

        $queued_cond = $allow_draft ? 'status IN (%s, %s)' : 'status = %s';
        $params = [
            self::STATUS_SENDING,
            $owner_token,
            $now,
            $outbox_id,
            self::STATUS_QUEUED,
        ];
        if ( $allow_draft ) {
            $params[] = self::STATUS_DRAFT_READY;
        }
        $params[] = self::STATUS_FAILED;
        $params[] = self::STATUS_PARTIAL_FAILED;
        $params[] = $now;

        // Note: Stale SENDING locks are NEVER auto-reclaimed/re-sent because Meta Cloud API
        // /messages lacks automatic idempotency on timeout; stale locks reconcile to UNCERTAIN.
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 owner_token = %s,
                 attempt_count = attempt_count + 1,
                 updated_at = %s
             WHERE id = %d
               AND (
                    {$queued_cond}
                    OR (status IN (%s, %s) AND attempt_count < max_attempts AND (next_attempt_at IS NULL OR next_attempt_at <= %s))
               )",
            $params
        ) );

        if ( 1 !== (int) $updated ) {
            return [ 'claimed' => false, 'reason' => 'already_claimed_or_not_ready', 'row' => self::get_by_id( $outbox_id ) ];
        }

        return [
            'claimed'     => true,
            'owner_token' => $owner_token,
            'row'         => self::get_by_id( $outbox_id ),
        ];
    }

    /**
     * Reconcile expired SENDING locks into UNCERTAIN instead of blindly auto-resending.
     *
     * @param int $lease_seconds
     * @return int Number of rows transitioned to UNCERTAIN.
     */
    public static function reconcile_stale_sending_locks( $lease_seconds = self::SENDING_LEASE_SECONDS ) {
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_OUTBOX;
        $lease  = max( 10, (int) $lease_seconds );
        $now_ts = time();
        $now    = gmdate( 'Y-m-d H:i:s', $now_ts );
        $cutoff = gmdate( 'Y-m-d H:i:s', $now_ts - $lease );

        $stale_rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = %s AND updated_at <= %s ORDER BY id ASC LIMIT 50",
            self::STATUS_SENDING,
            $cutoff
        ), ARRAY_A );

        if ( empty( $stale_rows ) ) {
            return 0;
        }

        $count = 0;
        $err   = 'انتهت مهلة قفل الإرسال دون تأكيد استجابة Meta؛ نُقلت الحالة إلى UNCERTAIN لمنع الإرسال المكرر.';
        foreach ( $stale_rows as $row ) {
            $id = absint( $row['id'] ?? 0 );
            if ( ! $id ) {
                continue;
            }
            $decoded = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
            $decoded = is_array( $decoded ) ? $decoded : [];
            $decoded['uncertain_meta'] = [
                'inbound_message_id'  => (string) ( $row['inbound_message_id'] ?? '' ),
                'attempt_count'       => (int) ( $row['attempt_count'] ?? 1 ),
                'attempted_at'        => (string) ( $row['updated_at'] ?? $now ),
                'reconciled_at'       => $now,
                'reason'              => 'sending_lease_expired',
                'previous_updated_at' => (string) ( $row['updated_at'] ?? '' ),
            ];
            $pjson = wp_json_encode( $decoded );

            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE {$table}
                 SET status = %s,
                     owner_token = NULL,
                     next_attempt_at = NULL,
                     last_error = %s,
                     payload_json = %s,
                     updated_at = %s
                 WHERE id = %d
                   AND status = %s
                   AND updated_at <= %s",
                self::STATUS_UNCERTAIN,
                $err,
                (string) $pjson,
                $now,
                $id,
                self::STATUS_SENDING,
                $cutoff
            ) );
            if ( 1 === (int) $updated ) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Mark claimed Outbox row as SENT and persist Meta outbound wamid (and optional payload_json).
     */
    public static function mark_sent( $outbox_id, $owner_token, $outbound_wamid = '', $http_status = 200, $payload_json = null ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id || '' === (string) $owner_token ) {
            return false;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $now   = gmdate( 'Y-m-d H:i:s', time() );
        $wamid = substr( sanitize_text_field( (string) $outbound_wamid ), 0, 191 );

        $wamid_sql = '' !== $wamid ? '%s' : 'NULL';
        $params    = [ self::STATUS_SENT ];
        if ( '' !== $wamid ) {
            $params[] = $wamid;
        }
        $params[] = (int) $http_status;
        $params[] = $now;
        $params[] = $now;
        $payload_sql = '';
        if ( null !== $payload_json ) {
            $payload_sql = ', payload_json = %s';
            $params[] = (string) $payload_json;
        }
        $params[] = $outbox_id;
        $params[] = (string) $owner_token;
        $params[] = self::STATUS_SENDING;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 outbound_wamid = {$wamid_sql},
                 graph_http_status = %d,
                 owner_token = NULL,
                 last_error = NULL,
                 next_attempt_at = NULL,
                 sent_at = %s,
                 updated_at = %s{$payload_sql}
             WHERE id = %d
               AND owner_token = %s
               AND status = %s",
            $params
        ) );

        return 1 === (int) $updated;
    }

    /**
     * Mark claimed Outbox row as FAILED with optional retry schedule (and optional payload_json).
     */
    public static function mark_failed( $outbox_id, $owner_token, $error_message = '', $http_status = null, $retry_delay_seconds = 60, $payload_json = null ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id || '' === (string) $owner_token ) {
            return false;
        }
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_OUTBOX;
        $now_ts = time();
        $now    = gmdate( 'Y-m-d H:i:s', $now_ts );
        $next_at = null !== $retry_delay_seconds && $retry_delay_seconds > 0
            ? gmdate( 'Y-m-d H:i:s', $now_ts + min( 3600, (int) $retry_delay_seconds ) )
            : null;
        $clean_error = substr( sanitize_text_field( (string) $error_message ), 0, 500 );
        $http_sql    = null === $http_status ? 'NULL' : '%d';
        $next_at_sql = ( is_string( $next_at ) && '' !== $next_at ) ? '%s' : 'NULL';

        $params = [ self::STATUS_FAILED ];
        if ( null !== $http_status ) {
            $params[] = (int) $http_status;
        }
        $params[] = $clean_error;
        if ( is_string( $next_at ) && '' !== $next_at ) {
            $params[] = $next_at;
        }
        $params[] = $now;
        $payload_sql = '';
        if ( null !== $payload_json ) {
            $payload_sql = ', payload_json = %s';
            $params[] = (string) $payload_json;
        }
        $params[] = $outbox_id;
        $params[] = (string) $owner_token;
        $params[] = self::STATUS_SENDING;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 graph_http_status = {$http_sql},
                 owner_token = NULL,
                 last_error = %s,
                 next_attempt_at = {$next_at_sql},
                 updated_at = %s{$payload_sql}
             WHERE id = %d
               AND owner_token = %s
               AND status = %s",
            $params
        ) );

        return 1 === (int) $updated;
    }

    /**
     * Mark claimed Outbox row as PARTIAL_FAILED when some messages in a batch succeeded and others failed.
     * Preserves primary_wamid and per-message delivery_results so retries skip already-sent cards.
     */
    public static function mark_partial_failed( $outbox_id, $owner_token, $primary_wamid = '', $error_message = '', $http_status = null, $retry_delay_seconds = 60, $payload_json = null ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id || '' === (string) $owner_token ) {
            return false;
        }
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_OUTBOX;
        $now_ts = time();
        $now    = gmdate( 'Y-m-d H:i:s', $now_ts );
        $next_at = null !== $retry_delay_seconds && $retry_delay_seconds > 0
            ? gmdate( 'Y-m-d H:i:s', $now_ts + min( 3600, (int) $retry_delay_seconds ) )
            : null;
        $clean_error = substr( sanitize_text_field( (string) $error_message ), 0, 500 );
        $wamid       = substr( sanitize_text_field( (string) $primary_wamid ), 0, 191 );
        $wamid_sql   = '' !== $wamid ? '%s' : 'outbound_wamid';
        $http_sql    = null === $http_status ? 'NULL' : '%d';
        $next_at_sql = ( is_string( $next_at ) && '' !== $next_at ) ? '%s' : 'NULL';

        $params = [ self::STATUS_PARTIAL_FAILED ];
        if ( '' !== $wamid ) {
            $params[] = $wamid;
        }
        if ( null !== $http_status ) {
            $params[] = (int) $http_status;
        }
        $params[] = $clean_error;
        if ( is_string( $next_at ) && '' !== $next_at ) {
            $params[] = $next_at;
        }
        $params[] = $now;
        $params[] = $now;
        $payload_sql = '';
        if ( null !== $payload_json ) {
            $payload_sql = ', payload_json = %s';
            $params[] = (string) $payload_json;
        }
        $params[] = $outbox_id;
        $params[] = (string) $owner_token;
        $params[] = self::STATUS_SENDING;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 outbound_wamid = {$wamid_sql},
                 graph_http_status = {$http_sql},
                 owner_token = NULL,
                 last_error = %s,
                 next_attempt_at = {$next_at_sql},
                 sent_at = COALESCE(sent_at, %s),
                 updated_at = %s{$payload_sql}
             WHERE id = %d
               AND owner_token = %s
               AND status = %s",
            $params
        ) );

        return 1 === (int) $updated;
    }

    /**
     * Mark claimed Outbox row as UNCERTAIN when Meta delivery outcome cannot be verified
     * (e.g., network timeout, 5xx ambiguity, or 200 OK without wamid). Auto-retry is blocked.
     */
    public static function mark_uncertain( $outbox_id, $owner_token, $error_message = '', $http_status = null, $outbound_wamid = '', $payload_json = null ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id || '' === (string) $owner_token ) {
            return false;
        }
        global $wpdb;
        $table       = $wpdb->prefix . self::TABLE_OUTBOX;
        $now         = gmdate( 'Y-m-d H:i:s', time() );
        $clean_error = substr( sanitize_text_field( (string) $error_message ), 0, 500 );
        $wamid       = substr( sanitize_text_field( (string) $outbound_wamid ), 0, 191 );
        $wamid_sql   = '' !== $wamid ? '%s' : 'outbound_wamid';
        $http_sql    = null === $http_status ? 'NULL' : '%d';

        $params = [ self::STATUS_UNCERTAIN ];
        if ( '' !== $wamid ) {
            $params[] = $wamid;
        }
        if ( null !== $http_status ) {
            $params[] = (int) $http_status;
        }
        $params[] = $clean_error;
        $params[] = $now;
        $payload_sql = '';
        if ( null !== $payload_json ) {
            $payload_sql = ', payload_json = %s';
            $params[] = (string) $payload_json;
        }
        $params[] = $outbox_id;
        $params[] = (string) $owner_token;
        $params[] = self::STATUS_SENDING;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 outbound_wamid = {$wamid_sql},
                 graph_http_status = {$http_sql},
                 owner_token = NULL,
                 last_error = %s,
                 next_attempt_at = NULL,
                 updated_at = %s{$payload_sql}
             WHERE id = %d
               AND owner_token = %s
               AND status = %s",
            $params
        ) );

        return 1 === (int) $updated;
    }

    /**
     * Promote a DRAFT_READY row to QUEUED when merchant approves sending or hybrid grace period expires.
     */
    public static function promote_draft_to_queued( $outbox_id ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return false;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $now   = gmdate( 'Y-m-d H:i:s', time() );
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 next_attempt_at = %s,
                 updated_at = %s
             WHERE id = %d
               AND status = %s",
            self::STATUS_QUEUED,
            $now,
            $now,
            $outbox_id,
            self::STATUS_DRAFT_READY
        ) );
        return 1 === (int) $updated;
    }

    /**
     * Prepare a FAILED, PARTIAL_FAILED, or QUEUED Outbox row for immediate manual retry.
     * Strictly rejects UNCERTAIN rows so they require explicit admin review.
     */
    public static function prepare_for_immediate_retry( $outbox_id ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return false;
        }
        $row = self::get_by_id( $outbox_id );
        if ( ! $row ) {
            return false;
        }
        $cur = (string) ( $row['status'] ?? '' );
        if ( ! in_array( $cur, [ self::STATUS_FAILED, self::STATUS_PARTIAL_FAILED, self::STATUS_QUEUED ], true ) ) {
            return false;
        }
        global $wpdb;
        $table        = $wpdb->prefix . self::TABLE_OUTBOX;
        $now          = gmdate( 'Y-m-d H:i:s', time() );
        $attempts     = (int) ( $row['attempt_count'] ?? 0 );
        $max_attempts = max( 1, (int) ( $row['max_attempts'] ?? 3 ) );
        $new_max      = ( $attempts >= $max_attempts ) ? ( $attempts + 1 ) : $max_attempts;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 max_attempts = %d,
                 next_attempt_at = %s,
                 owner_token = NULL,
                 updated_at = %s
             WHERE id = %d
               AND status IN (%s, %s, %s)",
            self::STATUS_QUEUED,
            $new_max,
            $now,
            $now,
            $outbox_id,
            self::STATUS_FAILED,
            self::STATUS_PARTIAL_FAILED,
            self::STATUS_QUEUED
        ) );

        if ( false === $updated ) {
            return false;
        }
        if ( self::STATUS_QUEUED === $cur ) {
            return true;
        }
        return 1 === (int) $updated;
    }

    /**
     * Backward-compatible alias for prepare_for_immediate_retry().
     */
    public static function requeue_failed( $outbox_id ) {
        return self::prepare_for_immediate_retry( $outbox_id );
    }

    /**
     * Explicit admin review action: confirm an UNCERTAIN row was delivered (e.g. checked on WhatsApp/Meta).
     */
    public static function confirm_uncertain_sent( $outbox_id, $manual_wamid = '' ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return false;
        }
        $row = self::get_by_id( $outbox_id );
        if ( ! $row || self::STATUS_UNCERTAIN !== (string) ( $row['status'] ?? '' ) ) {
            return false;
        }
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE_OUTBOX;
        $now     = gmdate( 'Y-m-d H:i:s', time() );
        $wamid   = substr( sanitize_text_field( (string) $manual_wamid ), 0, 191 );
        $decoded = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
        $decoded = is_array( $decoded ) ? $decoded : [];
        if ( ! isset( $decoded['uncertain_meta'] ) || ! is_array( $decoded['uncertain_meta'] ) ) {
            $decoded['uncertain_meta'] = [];
        }
        $decoded['uncertain_meta']['resolved_by'] = 'admin_confirm_sent';
        $decoded['uncertain_meta']['resolved_at'] = $now;
        $pjson = wp_json_encode( $decoded );

        $wamid_sql = '' !== $wamid ? '%s' : 'outbound_wamid';
        $params    = [ self::STATUS_SENT ];
        if ( '' !== $wamid ) {
            $params[] = $wamid;
        }
        $params[] = $now;
        $params[] = $now;
        $params[] = (string) $pjson;
        $params[] = $outbox_id;
        $params[] = self::STATUS_UNCERTAIN;

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 outbound_wamid = {$wamid_sql},
                 owner_token = NULL,
                 last_error = NULL,
                 next_attempt_at = NULL,
                 sent_at = COALESCE(sent_at, %s),
                 updated_at = %s,
                 payload_json = %s
             WHERE id = %d
               AND status = %s",
            $params
        ) );
        return 1 === (int) $updated;
    }

    /**
     * Explicit admin review action: manually requeue an UNCERTAIN row after verifying it was not sent.
     */
    public static function force_retry_uncertain( $outbox_id ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return false;
        }
        $row = self::get_by_id( $outbox_id );
        if ( ! $row || self::STATUS_UNCERTAIN !== (string) ( $row['status'] ?? '' ) ) {
            return false;
        }
        global $wpdb;
        $table        = $wpdb->prefix . self::TABLE_OUTBOX;
        $now          = gmdate( 'Y-m-d H:i:s', time() );
        $attempts     = (int) ( $row['attempt_count'] ?? 0 );
        $max_attempts = max( 1, (int) ( $row['max_attempts'] ?? 3 ) );
        $new_max      = ( $attempts >= $max_attempts ) ? ( $attempts + 1 ) : $max_attempts;

        $decoded = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
        $decoded = is_array( $decoded ) ? $decoded : [];
        if ( ! isset( $decoded['uncertain_meta'] ) || ! is_array( $decoded['uncertain_meta'] ) ) {
            $decoded['uncertain_meta'] = [];
        }
        $decoded['uncertain_meta']['resolved_by'] = 'admin_force_retry';
        $decoded['uncertain_meta']['resolved_at'] = $now;
        $pjson = wp_json_encode( $decoded );

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 max_attempts = %d,
                 next_attempt_at = %s,
                 owner_token = NULL,
                 payload_json = %s,
                 updated_at = %s
             WHERE id = %d
               AND status = %s",
            self::STATUS_QUEUED,
            $new_max,
            $now,
            (string) $pjson,
            $now,
            $outbox_id,
            self::STATUS_UNCERTAIN
        ) );
        return 1 === (int) $updated;
    }

    /**
     * Manually close/cancel an open DRAFT_READY, QUEUED, FAILED, PARTIAL_FAILED, or UNCERTAIN row.
     */
    public static function cancel_row( $outbox_id ) {
        $outbox_id = absint( $outbox_id );
        if ( ! $outbox_id ) {
            return false;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $now   = gmdate( 'Y-m-d H:i:s', time() );
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 owner_token = NULL,
                 next_attempt_at = NULL,
                 updated_at = %s
             WHERE id = %d
               AND status IN (%s, %s, %s, %s, %s)",
            self::STATUS_CANCELLED,
            $now,
            $outbox_id,
            self::STATUS_DRAFT_READY,
            self::STATUS_QUEUED,
            self::STATUS_FAILED,
            self::STATUS_PARTIAL_FAILED,
            self::STATUS_UNCERTAIN
        ) );
        return 1 === (int) $updated;
    }

    /**
     * Apply Meta Graph status webhook progression (sent -> delivered -> read / failed) using outbound_wamid.
     * Progression is monotonic so delayed older webhooks cannot downgrade DELIVERED/READ.
     */
    public static function apply_status_webhook( $wamid, $meta_status, $timestamp = null, $error_summary = '' ) {
        $wamid = substr( trim( (string) $wamid ), 0, 191 );
        if ( '' === $wamid ) {
            return false;
        }
        $row = self::get_by_wamid( $wamid );
        if ( ! $row ) {
            return false;
        }

        $target_map = [
            'sent'      => self::STATUS_SENT,
            'delivered' => self::STATUS_DELIVERED,
            'read'      => self::STATUS_READ,
            'failed'    => self::STATUS_FAILED,
        ];
        $key = sanitize_key( (string) $meta_status );
        if ( ! isset( $target_map[ $key ] ) ) {
            return false;
        }
        $target = $target_map[ $key ];

        $rank = [
            self::STATUS_QUEUED         => 1,
            self::STATUS_SENDING        => 2,
            self::STATUS_UNCERTAIN      => 2,
            self::STATUS_PARTIAL_FAILED => 2,
            self::STATUS_SENT           => 3,
            self::STATUS_FAILED         => 3,
            self::STATUS_DELIVERED      => 4,
            self::STATUS_READ           => 5,
        ];
        $current = (string) ( $row['status'] ?? '' );

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $ts    = ( is_numeric( $timestamp ) && (int) $timestamp > 0 ) ? gmdate( 'Y-m-d H:i:s', (int) $timestamp ) : gmdate( 'Y-m-d H:i:s', time() );
        $now   = gmdate( 'Y-m-d H:i:s', time() );

        // Update per-message delivery_results inside payload_json if present.
        $decoded         = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
        $payload_updated = false;
        $has_unfinished  = false;
        if ( is_array( $decoded ) && ! empty( $decoded['delivery_results'] ) && is_array( $decoded['delivery_results'] ) ) {
            foreach ( $decoded['delivery_results'] as &$dr ) {
                if ( is_array( $dr ) && (string) ( $dr['wamid'] ?? '' ) === $wamid ) {
                    $dr['delivery_status']     = $key;
                    $dr['delivery_updated_at'] = $ts;
                    if ( 'failed' === $key ) {
                        $dr['status'] = 'failed';
                        if ( '' !== trim( (string) $error_summary ) ) {
                            $dr['error'] = substr( sanitize_text_field( (string) $error_summary ), 0, 200 );
                        }
                    }
                    $payload_updated = true;
                }
                $item_status = (string) ( $dr['status'] ?? '' );
                if ( in_array( $item_status, [ 'failed', 'pending', 'uncertain' ], true ) ) {
                    $has_unfinished = true;
                }
            }
            unset( $dr );
        }

        if ( $payload_updated ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET payload_json = %s, updated_at = %s WHERE id = %d",
                (string) wp_json_encode( $decoded ),
                $now,
                (int) $row['id']
            ) );
        }

        // Preserve PARTIAL_FAILED row status if other cards in the batch are still failed/pending.
        if ( self::STATUS_PARTIAL_FAILED === $current && $has_unfinished && self::STATUS_FAILED !== $target ) {
            $target = self::STATUS_PARTIAL_FAILED;
        }

        $cur_rank = $rank[ $current ] ?? 0;
        $new_rank = $rank[ $target ] ?? 0;

        if ( $new_rank < $cur_rank ) {
            return $payload_updated;
        }
        if ( $target === $current && self::STATUS_FAILED !== $target && self::STATUS_PARTIAL_FAILED !== $target ) {
            return true;
        }

        $sent_at      = $row['sent_at'] ?? null;
        $delivered_at = $row['delivered_at'] ?? null;
        $read_at      = $row['read_at'] ?? null;
        $last_error   = $row['last_error'] ?? null;

        if ( self::STATUS_SENT === $target && empty( $sent_at ) ) {
            $sent_at = $ts;
        } elseif ( self::STATUS_DELIVERED === $target ) {
            if ( empty( $sent_at ) ) { $sent_at = $ts; }
            if ( empty( $delivered_at ) ) { $delivered_at = $ts; }
        } elseif ( self::STATUS_READ === $target ) {
            if ( empty( $sent_at ) ) { $sent_at = $ts; }
            if ( empty( $delivered_at ) ) { $delivered_at = $ts; }
            if ( empty( $read_at ) ) { $read_at = $ts; }
        } elseif ( ( self::STATUS_FAILED === $target || self::STATUS_PARTIAL_FAILED === $target ) && '' !== trim( (string) $error_summary ) ) {
            $last_error = substr( sanitize_text_field( (string) $error_summary ), 0, 500 );
        }
        if ( self::STATUS_UNCERTAIN === $current && in_array( $target, [ self::STATUS_SENT, self::STATUS_DELIVERED, self::STATUS_READ ], true ) ) {
            $last_error = null;
        }

        $sent_has      = is_string( $sent_at ) && '' !== $sent_at;
        $deliv_has     = is_string( $delivered_at ) && '' !== $delivered_at;
        $read_has      = is_string( $read_at ) && '' !== $read_at;
        $error_has     = is_string( $last_error ) && '' !== $last_error;

        $sent_sql      = $sent_has ? '%s' : 'NULL';
        $delivered_sql = $deliv_has ? '%s' : 'NULL';
        $read_sql      = $read_has ? '%s' : 'NULL';
        $error_sql     = $error_has ? '%s' : 'NULL';

        $params = [ $target ];
        if ( $sent_has ) { $params[] = $sent_at; }
        if ( $deliv_has ) { $params[] = $delivered_at; }
        if ( $read_has ) { $params[] = $read_at; }
        if ( $error_has ) { $params[] = $last_error; }
        $params[] = $now;
        $params[] = (int) $row['id'];

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table}
             SET status = %s,
                 sent_at = {$sent_sql},
                 delivered_at = {$delivered_sql},
                 read_at = {$read_sql},
                 last_error = {$error_sql},
                 updated_at = %s
             WHERE id = %d",
            $params
        ) );

        return false !== $updated;
    }

	/**
	 * Normalize recipient identifier (phone digits primary; BSUID fallback for Meta Coexistence echoes).
	 *
	 * @param string $recipient_or_bsuid Phone number or bsuid: prefixed user ID.
	 * @return string Empty string if invalid.
	 */
	private static function normalize_recipient_identity( $recipient_or_bsuid ) {
		$raw = trim( (string) $recipient_or_bsuid );
		if ( '' === $raw ) {
			return '';
		}
		if ( 0 === stripos( $raw, 'bsuid:' ) ) {
			$clean = strtolower( preg_replace( '/[^a-zA-Z0-9._\-]/', '', substr( $raw, 6 ) ) );
			return '' !== $clean ? 'bsuid:' . substr( $clean, 0, 120 ) : '';
		}
		$digits = preg_replace( '/[^0-9]/', '', $raw );
		if ( '' !== $digits ) {
			return $digits;
		}
		$bsuid = strtolower( preg_replace( '/[^a-zA-Z0-9._\-]/', '', $raw ) );
		return '' !== $bsuid ? 'bsuid:' . substr( $bsuid, 0, 120 ) : '';
	}

	/**
	 * Record that merchant replied manually from WhatsApp Business app (smb_message_echoes).
	 * Closes open DRAFT_READY / QUEUED items for this recipient and marks human-echo cooldown active.
	 */
	public static function mark_phone_echo( $recipient_phone, $echo_wamid = '', $window_minutes = 30, $cooldown_seconds = 900, $activate_cooldown = true ) {
		$identity = self::normalize_recipient_identity( $recipient_phone );
		if ( '' === $identity ) {
			return [ 'closed_count' => 0, 'resolved_id' => 0 ];
		}
		$sender_hash = self::hash_sender( $identity );

		// Mark human-echo cooldown so bot pauses auto-replies while merchant is actively handling chat from phone.
		if ( $activate_cooldown ) {
			$ttl = max( 60, min( 7200, (int) $cooldown_seconds ) );
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'sa_wa_phone_echo_' . substr( $sender_hash, 0, 32 ), time() + $ttl, $ttl );
			}
		}

		global $wpdb;
		$table  = $wpdb->prefix . self::TABLE_OUTBOX;
		$now    = gmdate( 'Y-m-d H:i:s', time() );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $window_minutes ) * 60 ) );
		$wamid  = substr( sanitize_text_field( (string) $echo_wamid ), 0, 191 );

		$open_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, status FROM {$table}
			 WHERE sender_hash = %s
			   AND status IN (%s, %s)
			   AND updated_at >= %s
			 ORDER BY id DESC
			 LIMIT 10",
			$sender_hash,
			self::STATUS_DRAFT_READY,
			self::STATUS_QUEUED,
			$cutoff
		), ARRAY_A );

		if ( ! $open_rows ) {
			return [ 'closed_count' => 0, 'resolved_id' => 0 ];
		}

		$closed = 0;
		$resolved_id = 0;
		$echo_wamid_sql = '' !== $wamid ? '%s' : 'NULL';
		foreach ( $open_rows as $idx => $open ) {
			$id = (int) $open['id'];
			$new_status = ( 0 === $idx ) ? self::STATUS_SENT_VIA_PHONE_ECHO : self::STATUS_SUPERSEDED_BY_PHONE;
			$params = [ $new_status ];
			if ( '' !== $wamid ) {
				$params[] = $wamid;
			}
			$params[] = $now;
			$params[] = $now;
			$params[] = $id;
			$params[] = self::STATUS_DRAFT_READY;
			$params[] = self::STATUS_QUEUED;

			$res = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s,
				     echo_wamid = {$echo_wamid_sql},
				     sent_at = COALESCE(sent_at, %s),
				     updated_at = %s
				 WHERE id = %d
				   AND status IN (%s, %s)",
				$params
			) );
			if ( 1 === (int) $res ) {
				$closed++;
				if ( 0 === $resolved_id ) {
					$resolved_id = $id;
				}
			}
		}

		return [ 'closed_count' => $closed, 'resolved_id' => $resolved_id ];
	}

	/**
	 * Check whether the merchant recently replied directly from phone for this recipient.
	 */
	public static function is_phone_echo_active( $recipient_phone ) {
		return self::get_phone_echo_cooldown_remaining( $recipient_phone ) > 0;
	}

	/**
	 * Return remaining seconds for an active phone-echo cooldown (0 when inactive).
	 */
	public static function get_phone_echo_cooldown_remaining( $recipient_phone ) {
		$identity = self::normalize_recipient_identity( $recipient_phone );
		if ( '' === $identity || ! function_exists( 'get_transient' ) ) {
			return 0;
		}
		$sender_hash = self::hash_sender( $identity );
		$until       = get_transient( 'sa_wa_phone_echo_' . substr( $sender_hash, 0, 32 ) );
		if ( ! is_numeric( $until ) ) {
			return 0;
		}
		return max( 0, (int) $until - time() );
	}

	/**
	 * Manually clear an active phone-echo cooldown so automated replies resume immediately.
	 */
	public static function clear_phone_echo_cooldown( $recipient_phone ) {
		$identity = self::normalize_recipient_identity( $recipient_phone );
		if ( '' === $identity ) {
			return false;
		}
		$sender_hash = self::hash_sender( $identity );
		$key         = 'sa_wa_phone_echo_' . substr( $sender_hash, 0, 32 );
		if ( function_exists( 'delete_transient' ) ) {
			return (bool) delete_transient( $key );
		}
		if ( function_exists( 'set_transient' ) ) {
			return (bool) set_transient( $key, 0, 1 );
		}
		return false;
	}

    /**
     * Fetch Outbox rows ready for scheduled background retry or hybrid delay dispatch.
     * Strictly excludes UNCERTAIN and SENDING rows so ambiguous deliveries never auto-resend.
     */
    public static function get_due_queued( $limit = 20 ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $now   = gmdate( 'Y-m-d H:i:s', time() );
        $limit = max( 1, min( 100, absint( $limit ) ) );
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE (
                status = %s
                OR (status IN (%s, %s) AND attempt_count < max_attempts)
             )
               AND (next_attempt_at IS NULL OR next_attempt_at <= %s)
             ORDER BY id ASC
             LIMIT %d",
            self::STATUS_QUEUED,
            self::STATUS_FAILED,
            self::STATUS_PARTIAL_FAILED,
            $now,
            $limit
        ), ARRAY_A );
    }

    public static function list_recent( $limit = 50, $status = '', $search = '', $date_from = '', $date_to = '' ) {
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_OUTBOX;
        $limit  = max( 1, min( 200, absint( $limit ) ) );
        $status = strtoupper( trim( (string) $status ) );
        $where  = [];
        $params = [];

        if ( '' !== $status && self::is_valid_status( $status ) ) {
            $where[]  = 'status = %s';
            $params[] = $status;
        }
        $search = trim( sanitize_text_field( (string) $search ) );
        if ( '' !== $search ) {
            $like = '%' . ( method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $search ) : addcslashes( $search, '_%\\' ) ) . '%';
            $where[]  = '(CAST(id AS CHAR) LIKE %s OR inbound_message_id LIKE %s OR outbound_wamid LIKE %s OR message_type LIKE %s OR status LIKE %s OR last_error LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date_from ) ) {
            $where[]  = 'created_at >= %s';
            $params[] = $date_from . ' 00:00:00';
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date_to ) ) {
            $where[]  = 'created_at <= %s';
            $params[] = $date_to . ' 23:59:59';
        }

        if ( empty( $where ) ) {
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
                $limit
            ), ARRAY_A );
        }
        if ( 1 === count( $where ) && '' !== $status && self::is_valid_status( $status ) && '' === $search && '' === $date_from && '' === $date_to ) {
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
                $status,
                $limit
            ), ARRAY_A );
        }

        $where_sql = 'WHERE ' . implode( ' AND ', $where );
        $params[]  = $limit;
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} {$where_sql} ORDER BY id DESC LIMIT %d",
            $params
        ), ARRAY_A );
    }

    public static function get_stats() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $rows  = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );
        $out   = [];
        foreach ( $rows as $r ) {
            $out[ (string) $r['status'] ] = (int) $r['cnt'];
        }
        return $out;
    }

    /**
     * Read-only latest send and latest failure summary for status dashboard cards.
     */
    public static function get_latest_send_telemetry() {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) ) {
            return [ 'latest_send' => null, 'latest_error' => null ];
        }
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $latest_send = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, status, graph_http_status, sent_at, delivered_at, updated_at FROM {$table} WHERE status IN (%s, %s, %s) ORDER BY id DESC LIMIT 1",
            self::STATUS_SENT,
            self::STATUS_DELIVERED,
            self::STATUS_READ
        ), ARRAY_A );
        $latest_error = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, status, graph_http_status, last_error, updated_at FROM {$table} WHERE status IN (%s, %s, %s) AND last_error IS NOT NULL AND last_error <> '' ORDER BY id DESC LIMIT 1",
            self::STATUS_FAILED,
            self::STATUS_PARTIAL_FAILED,
            self::STATUS_UNCERTAIN
        ), ARRAY_A );
        return [
            'latest_send'  => is_array( $latest_send ) ? $latest_send : null,
            'latest_error' => is_array( $latest_error ) ? $latest_error : null,
        ];
    }

    public static function get_by_id( $id ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", absint( $id ) ), ARRAY_A );
    }

    public static function get_by_idempotency_key( $idempotency_key ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE idempotency_key = %s LIMIT 1", (string) $idempotency_key ), ARRAY_A );
    }

    public static function get_by_wamid( $wamid ) {
        $wamid = trim( (string) $wamid );
        if ( '' === $wamid ) {
            return null;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_OUTBOX;
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE outbound_wamid = %s LIMIT 1", $wamid ), ARRAY_A );
        if ( is_array( $row ) ) {
            return $row;
        }
        $like = '%' . ( method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $wamid ) : addcslashes( $wamid, '_%\\' ) ) . '%';
        $candidates = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE payload_json LIKE %s ORDER BY id DESC LIMIT 20",
            $like
        ), ARRAY_A );
        foreach ( $candidates as $cand ) {
            $decoded = json_decode( (string) ( $cand['payload_json'] ?? '' ), true );
            if ( ! is_array( $decoded ) ) {
                continue;
            }
            if ( ! empty( $decoded['wamids'] ) && is_array( $decoded['wamids'] ) && in_array( $wamid, $decoded['wamids'], true ) ) {
                return $cand;
            }
            if ( ! empty( $decoded['delivery_results'] ) && is_array( $decoded['delivery_results'] ) ) {
                foreach ( $decoded['delivery_results'] as $dr ) {
                    if ( is_array( $dr ) && (string) ( $dr['wamid'] ?? '' ) === $wamid ) {
                        return $cand;
                    }
                }
            }
        }
        return null;
    }

    public static function purge_old_records( $retention_days = null ) {
        if ( null === $retention_days && class_exists( 'SA_WhatsApp_Settings' ) ) {
            $cfg = SA_WhatsApp_Settings::get_config();
            $retention_days = absint( $cfg['inbox_retention_days'] ?? self::DEFAULT_RETENTION_DAYS );
        }
        $days   = max( 1, min( 90, absint( $retention_days ?: self::DEFAULT_RETENTION_DAYS ) ) );
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_OUTBOX;

        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$table}
             WHERE status IN (%s, %s, %s, %s, %s, %s, %s)
               AND updated_at < %s
             LIMIT 500",
            self::STATUS_SENT,
            self::STATUS_DELIVERED,
            self::STATUS_READ,
            self::STATUS_FAILED,
            self::STATUS_SENT_VIA_PHONE_ECHO,
            self::STATUS_SUPERSEDED_BY_PHONE,
            self::STATUS_CANCELLED,
            $cutoff
        ) );
    }

    public static function is_valid_status( $status ) {
        return in_array( (string) $status, [
            self::STATUS_QUEUED,
            self::STATUS_DRAFT_READY,
            self::STATUS_SENDING,
            self::STATUS_SENT,
            self::STATUS_DELIVERED,
            self::STATUS_READ,
            self::STATUS_PARTIAL_FAILED,
            self::STATUS_FAILED,
            self::STATUS_UNCERTAIN,
            self::STATUS_SENT_VIA_PHONE_ECHO,
            self::STATUS_SUPERSEDED_BY_PHONE,
            self::STATUS_CANCELLED,
        ], true );
    }

    private static function generate_token() {
        try {
            return bin2hex( random_bytes( 16 ) );
        } catch ( Exception $e ) {
            return substr( md5( wp_generate_password( 32, true, true ) . microtime( true ) ), 0, 32 );
        }
    }
}
