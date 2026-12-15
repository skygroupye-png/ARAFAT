<?php
/**
 * Smart Advisor - Direct Meta WhatsApp Cloud API bridge (v7.0.0)
 *
 * Features:
 *  - Verified GET challenge & HMAC-SHA256 POST signature verification
 *  - Global & channel-specific plugin kill switches
 *  - Idempotency-Replayed header & independent SA_WhatsApp_Outbox deduplication
 *  - Rich Product Image + CTA Cards, Interactive Buttons/Lists & auto-downgrade fallback
 *  - Hybrid Coexistence delivery: Day Draft / Night Auto + smb_message_echoes tracking
 *  - Delivery status receipt handling (sent -> delivered -> read / failed)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'SA_Meta_Secret_Vault' ) && is_readable( dirname( __DIR__ ) . '/core/class-meta-secret-vault.php' ) ) {
	require_once dirname( __DIR__ ) . '/core/class-meta-secret-vault.php';
}
if ( ! class_exists( 'SA_Meta_Embedded_Signup' ) && is_readable( __DIR__ . '/class-meta-embedded-signup.php' ) ) {
	require_once __DIR__ . '/class-meta-embedded-signup.php';
}

class SA_Meta_WhatsApp_Webhook {
    const REST_NAMESPACE = 'smart-advisor/v1';
    const REST_ROUTE     = '/meta-whatsapp/webhook';

    const CRON_HOOK      = 'sa_meta_outbox_retry_cron';

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'rest_pre_serve_request', [ __CLASS__, 'serve_raw_verify_challenge' ], 99, 4 );
        add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_schedule' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'cron_dispatch_due_outbox' ] );
        if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 120, 'sa_every_two_minutes', self::CRON_HOOK );
        }
    }

    public static function register_cron_schedule( $schedules ) {
        if ( ! is_array( $schedules ) ) {
            $schedules = [];
        }
        if ( ! isset( $schedules['sa_every_two_minutes'] ) ) {
            $schedules['sa_every_two_minutes'] = [
                'interval' => 120,
                'display'  => 'Every 2 Minutes (Smart Advisor Outbox)',
            ];
        }
        return $schedules;
    }

    public static function cron_dispatch_due_outbox() {
        return self::dispatch_due_outbox( 15 );
    }

    /**
     * Process due QUEUED and retry-eligible FAILED rows from Outbox safely.
     */
    public static function dispatch_due_outbox( $limit = 15 ) {
        if ( ! self::is_webhook_enabled() ) {
            return [
                'skipped'        => true,
                'reason'         => 'webhook_disabled',
                'dispatched'     => 0,
                'sent'           => 0,
                'failed'         => 0,
                'paused_by_echo' => 0,
            ];
        }
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return [
                'skipped'        => true,
                'reason'         => 'outbox_unavailable',
                'dispatched'     => 0,
                'sent'           => 0,
                'failed'         => 0,
                'paused_by_echo' => 0,
            ];
        }

        $reconciled         = SA_WhatsApp_Outbox::reconcile_stale_sending_locks();
        $rows               = SA_WhatsApp_Outbox::get_due_queued( $limit );
        $wa_cfg             = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $echo_pause_enabled = ! array_key_exists( 'meta_phone_echo_pause_enabled', $wa_cfg ) || ! empty( $wa_cfg['meta_phone_echo_pause_enabled'] );
        $dispatched         = 0;
        $sent               = 0;
        $failed             = 0;
        $uncertain          = 0;
        $paused_by_echo     = 0;

        foreach ( $rows as $row ) {
            $id        = absint( $row['id'] ?? 0 );
            $recipient = (string) ( $row['recipient_phone'] ?? '' );
            if ( ! $id ) {
                continue;
            }
            if ( $echo_pause_enabled && '' !== $recipient && SA_WhatsApp_Outbox::is_phone_echo_active( $recipient ) ) {
                $paused_by_echo++;
                continue;
            }
            $dispatched++;
            $res = self::dispatch_outbox_row( $id );
            if ( ! empty( $res['ok'] ) ) {
                $sent++;
            } elseif ( ! empty( $res['uncertain'] ) ) {
                $uncertain++;
            } else {
                $failed++;
            }
        }

        return [
            'skipped'          => false,
            'reconciled_stale' => $reconciled,
            'dispatched'       => $dispatched,
            'sent'             => $sent,
            'failed'           => $failed,
            'uncertain'        => $uncertain,
            'paused_by_echo'   => $paused_by_echo,
        ];
    }

    public static function register_routes() {
        register_rest_route( self::REST_NAMESPACE, self::REST_ROUTE, [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'verify' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'receive' ],
                'permission_callback' => '__return_true',
            ],
        ] );
    }

    private static function constant( $name, $default = '' ) {
        return defined( $name ) ? trim( (string) constant( $name ) ) : $default;
    }

    /**
     * Resolve Meta credential honoring strict precedence: wp-config.php constant -> encrypted/saved DB fallback -> default.
     */
    private static function resolve_credential( $field, $const_name, $default = '' ) {
        // Verify Token is settings-managed after the one-time encrypted migration.
        // Return even an empty value so clearing it in settings cannot reactivate
        // the legacy wp-config.php constant behind the administrator's back.
        if ( 'verify_token' === $field && class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'get_meta_credential_value' ) ) {
            return SA_WhatsApp_Settings::get_meta_credential_value( $field, $default );
        }
        if ( defined( $const_name ) ) {
            $const_val = trim( (string) constant( $const_name ) );
            if ( '' !== $const_val ) {
                return $const_val;
            }
        }
        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'get_meta_credential_value' ) ) {
            return SA_WhatsApp_Settings::get_meta_credential_value( $field, $default );
        }
        return $default;
    }

    /**
     * Enforce plugin kill-switches so admin toggles immediately govern Cloud API auto-replies.
     */
    public static function is_webhook_enabled() {
        $wa_cfg = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [ 'enabled' => 1, 'meta_webhook_enabled' => 1 ];
        if ( empty( $wa_cfg['enabled'] ) || empty( $wa_cfg['meta_webhook_enabled'] ) ) {
            return false;
        }
        if ( class_exists( 'SA_Customer_Service_Settings' ) ) {
            $cs_cfg = SA_Customer_Service_Settings::get_config();
            if ( empty( $cs_cfg['enabled'] ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Serve Meta Webhook GET verification hub.challenge as raw plain text (no JSON quotes)
     * strictly for GET /smart-advisor/v1/meta-whatsapp/webhook with 200 text/plain response.
     */
    public static function serve_raw_verify_challenge( $served, $result, $request, $server = null ) {
        if ( $served ) {
            return true;
        }
        if ( ! is_object( $request ) || ! is_object( $result ) ) {
            return $served;
        }
        $method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : '';
        $route  = method_exists( $request, 'get_route' ) ? '/' . trim( (string) $request->get_route(), '/' ) : '';
        $target = '/' . trim( self::REST_NAMESPACE . self::REST_ROUTE, '/' );
        if ( 'GET' !== $method || $target !== $route ) {
            return $served;
        }
        if ( ! method_exists( $result, 'get_status' ) || ! method_exists( $result, 'get_data' ) ) {
            return $served;
        }
        if ( 200 !== (int) $result->get_status() ) {
            return $served;
        }
        $headers = method_exists( $result, 'get_headers' ) ? (array) $result->get_headers() : [];
        $ct      = '';
        foreach ( $headers as $hk => $hv ) {
            if ( 0 === strcasecmp( (string) $hk, 'Content-Type' ) ) {
                $ct = (string) $hv;
                break;
            }
        }
        if ( '' === $ct || false === stripos( $ct, 'text/plain' ) ) {
            return $served;
        }
        $data = $result->get_data();
        if ( ! is_scalar( $data ) ) {
            return $served;
        }
        if ( ! headers_sent() ) {
            if ( function_exists( 'status_header' ) ) {
                status_header( 200 );
            }
            header( 'Content-Type: text/plain; charset=utf-8', true );
        }
        echo (string) $data;
        return true;
    }

    const WH_DIAG_TRANSIENT = 'sa_meta_wh_diag_v1';

    private static function record_webhook_telemetry( $slot, $ok, $http_status, $summary = '', array $extra = [] ) {
        if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
            return;
        }
        $diag = get_transient( self::WH_DIAG_TRANSIENT );
        if ( ! is_array( $diag ) ) {
            $diag = [];
        }
        $clean_summary = (string) $summary;
        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'redact_secrets' ) ) {
            $clean_summary = SA_WhatsApp_Settings::redact_secrets( $clean_summary );
        }
        if ( class_exists( 'SA_Diagnostic_Logger' ) && method_exists( 'SA_Diagnostic_Logger', 'redact_text' ) ) {
            $clean_summary = SA_Diagnostic_Logger::redact_text( $clean_summary );
        }
        $entry = array_merge( [
            'ok'          => (bool) $ok,
            'http_status' => (int) $http_status,
            'at'          => time(),
            'summary'     => substr( sanitize_text_field( $clean_summary ), 0, 180 ),
        ], $extra );
        $diag[ sanitize_key( (string) $slot ) ] = $entry;
        if ( ! $ok ) {
            $diag['last_error'] = $entry;
        }
        $ttl = defined( 'DAY_IN_SECONDS' ) ? ( 30 * DAY_IN_SECONDS ) : 2592000;
        set_transient( self::WH_DIAG_TRANSIENT, $diag, $ttl );
    }

    public static function verify( $request ) {
        $expected  = self::resolve_credential( 'verify_token', 'SA_META_WA_VERIFY_TOKEN' );
        $mode      = (string) $request->get_param( 'hub_mode' );
        $token     = (string) $request->get_param( 'hub_verify_token' );
        $challenge = (string) $request->get_param( 'hub_challenge' );
        // WordPress may normalize dotted query keys differently; support Meta's literal names too.
        if ( '' === $mode ) $mode = (string) $request->get_param( 'hub.mode' );
        if ( '' === $token ) $token = (string) $request->get_param( 'hub.verify_token' );
        if ( '' === $challenge ) $challenge = (string) $request->get_param( 'hub.challenge' );
        // Fallback to raw $_GET (after wp_unslash) if REST parameter normalization omitted dotted/underscored keys.
        if ( '' === $mode && isset( $_GET['hub_mode'] ) ) {
            $mode = (string) ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['hub_mode'] ) : $_GET['hub_mode'] );
        }
        if ( '' === $token && isset( $_GET['hub_verify_token'] ) ) {
            $token = (string) ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['hub_verify_token'] ) : $_GET['hub_verify_token'] );
        }
        if ( '' === $challenge && isset( $_GET['hub_challenge'] ) ) {
            $challenge = (string) ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['hub_challenge'] ) : $_GET['hub_challenge'] );
        }

        if ( '' === $expected || 'subscribe' !== $mode || '' === $challenge || ! hash_equals( $expected, $token ) ) {
            if ( '' === $expected ) {
                $reason = 'Verify Token غير مضبوط';
            } elseif ( 'subscribe' !== $mode ) {
                $reason = 'hub.mode غير صالح';
            } elseif ( '' === $challenge ) {
                $reason = 'معامل hub.challenge مفقود أو فارغ';
            } else {
                $reason = 'فشل مطابقة Verify Token';
            }
            self::record_webhook_telemetry( 'get_verify', false, 403, $reason );
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'operation'         => 'wp_meta_webhook_verify',
                    'method'            => 'GET',
                    'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                    'http_status'       => 403,
                    'auth_state'        => 'VERIFY_TOKEN_FAILED',
                    'stage'             => 'webhook_get_verify',
                    'error_code'        => 'verify_failed',
                    'short_description' => $reason,
                    'outcome'           => 'FAILURE',
                ] );
            }
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Webhook verification failed.' ], 403 );
        }
        self::record_webhook_telemetry( 'get_verify', true, 200, 'تم التحقق من Webhook GET بنجاح' );
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_webhook_verify',
                'method'            => 'GET',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'VERIFY_TOKEN_OK',
                'stage'             => 'webhook_get_verify',
                'error_code'        => '',
                'short_description' => 'تم التحقق من Webhook GET بنجاح',
                'outcome'           => 'SUCCESS',
            ] );
        }
        return new WP_REST_Response( $challenge, 200, [ 'Content-Type' => 'text/plain; charset=utf-8' ] );
    }

    public static function receive( $request ) {
        $app_secret = self::resolve_credential( 'app_secret', 'SA_META_WA_APP_SECRET' );
        if ( '' === $app_secret ) {
            self::record_webhook_telemetry( 'post_sig', false, 503, 'App Secret غير مضبوط في الإعدادات' );
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Webhook secret is not configured.' ], 503 );
        }
        $raw                = (string) $request->get_body();
        $signature          = (string) $request->get_header( 'X-Hub-Signature-256' );
        $expected_signature = 'sha256=' . hash_hmac( 'sha256', $raw, $app_secret );
        if ( '' === $signature || ! hash_equals( $expected_signature, $signature ) ) {
            self::record_webhook_telemetry( 'post_sig', false, 403, 'فشل التحقق من توقيع X-Hub-Signature-256' );
            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'operation'         => 'wp_meta_webhook_signature',
                    'method'            => 'POST',
                    'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                    'http_status'       => 403,
                    'auth_state'        => 'HMAC_FAILED',
                    'stage'             => 'webhook_post_signature',
                    'error_code'        => 'invalid_signature',
                    'short_description' => 'رفض طلب POST بسبب عدم تطابق توقيع X-Hub-Signature-256',
                    'outcome'           => 'FAILURE',
                ] );
            }
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Invalid webhook signature.' ], 403 );
        }

        self::record_webhook_telemetry( 'post_sig', true, 200, 'توقيع X-Hub-Signature-256 سليم' );

        $payload = json_decode( $raw, true );
        if ( ! is_array( $payload ) || 'whatsapp_business_account' !== ( $payload['object'] ?? '' ) ) {
            return new WP_REST_Response( [ 'ok' => true, 'ignored' => true ], 200 );
        }

        $processed                = 0;
        $statuses_updated         = 0;
        $echoes_recorded          = 0;
        $state_sync_recorded      = 0;
        $history_recorded         = 0;
        $account_updates_recorded = 0;
        $wa_cfg                   = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $webhook_enabled          = self::is_webhook_enabled();

        foreach ( (array) ( $payload['entry'] ?? [] ) as $entry ) {
            foreach ( (array) ( $entry['changes'] ?? [] ) as $change ) {
                $field = sanitize_key( (string) ( $change['field'] ?? '' ) );
                $value = is_array( $change['value'] ?? null ) ? $change['value'] : [];

                // Coexistence: mobile contact/app state synchronization (isolated from AI & Outbox).
                if ( 'smb_app_state_sync' === $field || ( '' === $field && ! empty( $value['state_sync'] ) && is_array( $value['state_sync'] ) ) ) {
                    if ( self::process_smb_app_state_sync( $value ) ) {
                        $state_sync_recorded++;
                    }
                    if ( 'smb_app_state_sync' === $field ) {
                        continue;
                    }
                }

                // Coexistence: historical chat sync chunks (strictly isolated from AI replies & Outbox!).
                if ( 'history' === $field || ( '' === $field && ! empty( $value['history'] ) && is_array( $value['history'] ) ) ) {
                    if ( self::process_coexistence_history( $value ) ) {
                        $history_recorded++;
                    }
                    if ( 'history' === $field ) {
                        continue;
                    }
                }

                // Coexistence & WABA lifecycle updates (PARTNER_APP_INSTALLED, ACCOUNT_OFFBOARDED, etc.).
                if ( 'account_update' === $field || ( '' === $field && ! empty( $value['event'] ) && empty( $value['messages'] ) && empty( $value['statuses'] ) ) ) {
                    if ( self::process_account_update( $value ) ) {
                        $account_updates_recorded++;
                    }
                    if ( 'account_update' === $field ) {
                        continue;
                    }
                }

                // 1) Process delivery status receipts (sent -> delivered -> read / failed).
                foreach ( (array) ( $value['statuses'] ?? [] ) as $st ) {
                    if ( is_array( $st ) && self::process_status_receipt( $st ) ) {
                        $statuses_updated++;
                    }
                }

                // 2) Process Coexistence phone echoes (supports both official value.message_echoes & legacy value.smb_message_echoes).
                $raw_echoes = [];
                if ( ! empty( $value['message_echoes'] ) && is_array( $value['message_echoes'] ) ) {
                    $raw_echoes = array_merge( $raw_echoes, $value['message_echoes'] );
                }
                if ( ! empty( $value['smb_message_echoes'] ) && is_array( $value['smb_message_echoes'] ) ) {
                    $raw_echoes = array_merge( $raw_echoes, $value['smb_message_echoes'] );
                }
                foreach ( $raw_echoes as $echo ) {
                    if ( is_array( $echo ) && self::process_phone_echo( $echo, $value, $wa_cfg ) ) {
                        $echoes_recorded++;
                    }
                }

                // 3) Process inbound customer messages (only for messages/default change field & when kill-switches allow).
                if ( '' !== $field && 'messages' !== $field ) {
                    continue;
                }
                if ( ! $webhook_enabled ) {
                    continue;
                }
                foreach ( (array) ( $value['messages'] ?? [] ) as $message ) {
                    if ( ! is_array( $message ) ) {
                        continue;
                    }
                    $result = self::process_message( $message, $value, $wa_cfg );
                    if ( is_wp_error( $result ) ) {
                        self::record_webhook_telemetry( 'last_inbound', false, 500, 'تعذر معالجة رسالة واردة (' . $result->get_error_code() . ')' );
                        return new WP_REST_Response( [ 'ok' => false, 'error' => $result->get_error_code() ], 500 );
                    }
                    $processed++;
                }
            }
        }

        if ( $processed > 0 || $statuses_updated > 0 || $echoes_recorded > 0 || $state_sync_recorded > 0 || $history_recorded > 0 || $account_updates_recorded > 0 ) {
            self::record_webhook_telemetry(
                'last_inbound',
                true,
                200,
                sprintf(
                    'رسائل: %d | حالات: %d | صدى الهاتف: %d | مزامنة: %d',
                    $processed,
                    $statuses_updated,
                    $echoes_recorded,
                    $state_sync_recorded + $history_recorded + $account_updates_recorded
                ),
                [
                    'processed'                => $processed,
                    'statuses_updated'         => $statuses_updated,
                    'echoes_recorded'          => $echoes_recorded,
                    'state_sync_recorded'      => $state_sync_recorded,
                    'history_recorded'         => $history_recorded,
                    'account_updates_recorded' => $account_updates_recorded,
                ]
            );
        }

        return new WP_REST_Response( [
            'ok'                       => true,
            'disabled'                 => ! $webhook_enabled,
            'processed'                => $processed,
            'statuses_updated'         => $statuses_updated,
            'echoes_recorded'          => $echoes_recorded,
            'state_sync_recorded'      => $state_sync_recorded,
            'history_recorded'         => $history_recorded,
            'account_updates_recorded' => $account_updates_recorded,
        ], 200 );
    }

    private static function process_status_receipt( array $st ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return false;
        }
        $wamid  = sanitize_text_field( (string) ( $st['id'] ?? '' ) );
        $status = sanitize_key( (string) ( $st['status'] ?? '' ) );
        $ts     = isset( $st['timestamp'] ) ? $st['timestamp'] : null;
        if ( '' === $wamid || '' === $status ) {
            return false;
        }
        $err_summary = '';
        if ( ! empty( $st['errors'][0] ) && is_array( $st['errors'][0] ) ) {
            $ecode = $st['errors'][0]['code'] ?? '';
            $emsg  = $st['errors'][0]['title'] ?? $st['errors'][0]['message'] ?? '';
            $err_summary = trim( ( '' !== (string) $ecode ? "[{$ecode}] " : '' ) . (string) $emsg );
        }
        return SA_WhatsApp_Outbox::apply_status_webhook( $wamid, $status, $ts, $err_summary );
    }

    private static function process_phone_echo( array $echo, array $value, array $wa_cfg ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return false;
        }
        $echo_id = sanitize_text_field( (string) ( $echo['id'] ?? '' ) );

        // Disambiguate Cloud API self-echoes: ignore if wamid matches an outbound message sent by Smart Advisor API.
        if ( '' !== $echo_id && SA_WhatsApp_Outbox::get_by_wamid( $echo_id ) ) {
            return false;
        }

        // Deduplicate identical echo webhook deliveries by wamid.
        if ( '' !== $echo_id && function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
            $dedup_key = 'sa_wa_echo_seen_' . substr( hash( 'sha256', $echo_id ), 0, 32 );
            if ( get_transient( $dedup_key ) ) {
                return false;
            }
            set_transient( $dedup_key, 1, 3600 );
        }

        $recipient = preg_replace( '/[^0-9]/', '', (string) ( $echo['to'] ?? $echo['recipient'] ?? '' ) );
        if ( '' === $recipient ) {
            $bsuid = sanitize_text_field( (string) ( $echo['to_user_id'] ?? $echo['recipient_user_id'] ?? '' ) );
            if ( '' !== $bsuid ) {
                $recipient = 'bsuid:' . $bsuid;
            }
        }
        if ( '' === $recipient ) {
            return false;
        }

        // Record mobile app activity so 14-day Coexistence inactivity monitor stays accurate.
        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'update_coexistence_state' ) ) {
            SA_WhatsApp_Settings::update_coexistence_state( [
                'meta_last_mobile_activity_at' => time(),
            ] );
        }

        $pause_enabled = ! array_key_exists( 'meta_phone_echo_pause_enabled', $wa_cfg ) || ! empty( $wa_cfg['meta_phone_echo_pause_enabled'] );
        $cooldown_min  = max( 1, min( 120, absint( $wa_cfg['meta_phone_echo_cooldown_min'] ?? 15 ) ) );
        $res           = SA_WhatsApp_Outbox::mark_phone_echo( $recipient, $echo_id, 30, $cooldown_min * 60, $pause_enabled );

        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_phone_echo',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'coexistence_echo',
                'error_code'        => '',
                'short_description' => sprintf(
                    'تم رصد رد التاجر من الهاتف وإغلاق %d مسودة (%s)',
                    (int) $res['closed_count'],
                    $pause_enabled ? 'التجميد المؤقت نشط' : 'بدون تجميد'
                ),
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'smb_message_echoes', 'outbox_closed_' . (int) $res['closed_count'] ],
            ] );
        }
        return true;
    }

    /**
     * Handle Meta Coexistence smb_app_state_sync webhooks without exposing PII or triggering AI/Outbox.
     */
    private static function process_smb_app_state_sync( array $value ) {
        $items = is_array( $value['state_sync'] ?? null ) ? $value['state_sync'] : [];
        $count = count( $items );
        if ( 0 === $count ) {
            return false;
        }
        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'update_coexistence_state' ) ) {
            SA_WhatsApp_Settings::update_coexistence_state( [
                'meta_last_mobile_activity_at' => time(),
            ] );
        }
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_smb_app_state_sync',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'coexistence_state_sync',
                'error_code'        => '',
                'short_description' => sprintf( 'استلام تحديث مزامنة جهات الاتصال/حالة التطبيق من Meta (%d عنصر)', $count ),
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'smb_app_state_sync', 'isolated_no_ai' ],
            ] );
        }
        return true;
    }

    /**
     * Handle Meta Coexistence history sync webhooks strictly isolated from AI replies & Outbox.
     */
    private static function process_coexistence_history( array $value ) {
        $chunks       = is_array( $value['history'] ?? null ) ? $value['history'] : [];
        $thread_count = 0;
        $msg_count    = 0;
        foreach ( $chunks as $chunk ) {
            if ( ! is_array( $chunk ) ) {
                continue;
            }
            $threads = is_array( $chunk['threads'] ?? null ) ? $chunk['threads'] : [];
            $thread_count += count( $threads );
            foreach ( $threads as $thread ) {
                if ( is_array( $thread ) && is_array( $thread['messages'] ?? null ) ) {
                    $msg_count += count( $thread['messages'] );
                }
            }
        }
        if ( empty( $chunks ) ) {
            return false;
        }
        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'update_coexistence_state' ) ) {
            SA_WhatsApp_Settings::update_coexistence_state( [
                'meta_last_mobile_activity_at' => time(),
            ] );
        }
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_coexistence_history',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'coexistence_history',
                'error_code'        => '',
                'short_description' => sprintf( 'استلام حزمة مزامنة سجل المحادثات (%d محادثة / %d رسالة) بمعزل تام عن الرد الآلي', $thread_count, $msg_count ),
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'coexistence_history', 'isolated_no_ai_no_outbox' ],
            ] );
        }
        return true;
    }

    /**
     * Handle Meta Coexistence & WABA account_update lifecycle events (offboarding / install / reconnect).
     */
    private static function process_account_update( array $value ) {
        $event = strtoupper( sanitize_key( (string) ( $value['event'] ?? '' ) ) );
        if ( '' === $event ) {
            return false;
        }

        $state_patch = [];
        if ( in_array( $event, [ 'ACCOUNT_OFFBOARDED', 'PARTNER_APP_UNINSTALLED', 'PARTNER_REMOVED' ], true ) ) {
            $state_patch['meta_coexistence_status'] = 'needs_resync';
        } elseif ( in_array( $event, [ 'PARTNER_APP_INSTALLED', 'ACCOUNT_RECONNECTED' ], true ) ) {
            $state_patch['meta_coexistence_status']      = 'coexistence_connected';
            $state_patch['meta_last_mobile_activity_at'] = time();
        }

        if ( ! empty( $state_patch ) && class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'update_coexistence_state' ) ) {
            SA_WhatsApp_Settings::update_coexistence_state( $state_patch );
        }

        self::record_webhook_telemetry(
            'last_account_update',
            ! in_array( $event, [ 'ACCOUNT_OFFBOARDED', 'PARTNER_APP_UNINSTALLED', 'PARTNER_REMOVED' ], true ),
            200,
            'account_update: ' . $event,
            [ 'event' => $event ]
        );

        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_account_update',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'coexistence_account_update',
                'error_code'        => '',
                'short_description' => 'استلام إشعار حالة حساب Meta WABA: ' . $event,
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'account_update', strtolower( $event ) ],
            ] );
        }
        return true;
    }

    private static function process_message( array $message, array $value, array $wa_cfg ) {
        $id   = sanitize_text_field( (string) ( $message['id'] ?? '' ) );
        $from = preg_replace( '/[^0-9]/', '', (string) ( $message['from'] ?? '' ) );
        $type = sanitize_key( (string) ( $message['type'] ?? '' ) );
        if ( '' === $id || '' === $from ) {
            return new WP_Error( 'sa_meta_missing_identity' );
        }

        // Extra echo guard: never reply if inbound sender matches configured business phone.
        $biz_phone = preg_replace( '/[^0-9]/', '', (string) ( $wa_cfg['whatsapp_number'] ?? '' ) );
        if ( '' !== $biz_phone && $from === $biz_phone ) {
            return true;
        }

        // Track 24-hour customer service window timestamp.
        self::touch_customer_window( $from );

        $interactive_reply_id = '';
        $body = '';
        if ( 'text' === $type ) {
            $body = (string) ( $message['text']['body'] ?? '' );
        } elseif ( 'button' === $type ) {
            $body = (string) ( $message['button']['text'] ?? '' );
        } elseif ( 'interactive' === $type ) {
            $interactive = is_array( $message['interactive'] ?? null ) ? $message['interactive'] : [];
            if ( ! empty( $interactive['button_reply'] ) ) {
                $body = (string) ( $interactive['button_reply']['title'] ?? $interactive['button_reply']['id'] ?? '' );
                $interactive_reply_id = sanitize_text_field( (string) ( $interactive['button_reply']['id'] ?? '' ) );
            } elseif ( ! empty( $interactive['list_reply'] ) ) {
                $body = (string) ( $interactive['list_reply']['title'] ?? $interactive['list_reply']['id'] ?? '' );
                $interactive_reply_id = sanitize_text_field( (string) ( $interactive['list_reply']['id'] ?? '' ) );
            }
        } elseif ( in_array( $type, [ 'image', 'document', 'video', 'audio' ], true ) ) {
            $body = trim( (string) ( $message[ $type ]['caption'] ?? '' ) );
            if ( '' === $body ) {
                return self::handle_captionless_media( $id, $from, $type, $wa_cfg );
            }
        } else {
            return true;
        }

        if ( '' === trim( $body ) ) {
            return true;
        }

        $internal = new WP_REST_Request( 'POST', '/' . self::REST_NAMESPACE . '/whatsapp/reply' );
        $internal->set_param( 'provider', 'whatsapp_cloud' );
        $internal->set_param( 'message_id', $id );
        $internal->set_param( 'sender', $from );
        $internal->set_param( 'phone', $from );
        $internal->set_param( 'message', $body );
        $internal->set_param( 'channel', 'whatsapp' );
        if ( '' !== $interactive_reply_id ) {
            $internal->set_param( 'interactive_reply_id', $interactive_reply_id );
        }

        $reply_response = SA_WhatsApp_Reply::handle( $internal );
        if ( is_wp_error( $reply_response ) ) {
            return $reply_response;
        }

        $http_status = ( is_object( $reply_response ) && method_exists( $reply_response, 'get_status' ) )
            ? (int) $reply_response->get_status()
            : 200;

        // If Inbox lock is currently held in-flight by another worker, check if Outbox exists;
        // otherwise return WP_Error so Meta retries once the short lock resolves.
        if ( 409 === $http_status ) {
            if ( class_exists( 'SA_WhatsApp_Outbox' ) ) {
                $existing_inflight = SA_WhatsApp_Outbox::get_by_idempotency_key(
                    SA_WhatsApp_Outbox::build_idempotency_key( 'whatsapp_cloud', $id )
                );
                if ( is_array( $existing_inflight ) ) {
                    return true;
                }
            }
            return new WP_Error( 'sa_meta_reply_in_flight', 'Message is currently being processed.' );
        }
        if ( $http_status >= 400 ) {
            return new WP_Error( 'sa_meta_reply_error', 'HTTP ' . $http_status );
        }

        $data = is_object( $reply_response ) && method_exists( $reply_response, 'get_data' ) ? $reply_response->get_data() : [];
        if ( ! is_array( $data ) ) {
            return new WP_Error( 'sa_meta_invalid_reply_payload' );
        }
        if ( ! empty( $data['skip_reply'] ) || ! empty( $data['skip_resend'] ) ) {
            return true;
        }

        $reply = (string) ( $data['reply'] ?? '' );
        if ( '' === trim( $reply ) ) {
            $reply = (string) ( $data['suggested_reply'] ?? '' );
        }
        $products      = ! empty( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : ( ! empty( $data['alternatives'] ) && is_array( $data['alternatives'] ) ? $data['alternatives'] : [] );
        $category_card = is_array( $data['category_card'] ?? null ) ? $data['category_card'] : null;

        if ( '' === trim( $reply ) && empty( $products ) && empty( $category_card ) ) {
            return true;
        }

        // Inbox replay recovery: if Inbox cached the reply but the worker died before creating Outbox,
        // recover the Outbox row strictly from the cached response without re-invoking AI.
        if ( self::is_replayed_response( $reply_response ) ) {
            if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
                return true;
            }
            $idem_key = SA_WhatsApp_Outbox::build_idempotency_key( 'whatsapp_cloud', $id );
            $existing = SA_WhatsApp_Outbox::get_by_idempotency_key( $idem_key );
            if ( is_array( $existing ) ) {
                $existing_status = (string) ( $existing['status'] ?? '' );
                $effective_mode  = class_exists( 'SA_WhatsApp_Settings' )
                    ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $wa_cfg )
                    : SA_WhatsApp_Outbox::MODE_AUTO_API;
                $echo_pause_enabled = ! array_key_exists( 'meta_phone_echo_pause_enabled', $wa_cfg ) || ! empty( $wa_cfg['meta_phone_echo_pause_enabled'] );
                $echo_paused        = $echo_pause_enabled && SA_WhatsApp_Outbox::is_phone_echo_active( $from );
                if ( SA_WhatsApp_Outbox::STATUS_QUEUED === $existing_status
                    && SA_WhatsApp_Outbox::MODE_DRAFT_ONLY !== $effective_mode
                    && ! $echo_paused ) {
                    self::dispatch_outbox_row( (int) $existing['id'] );
                }
                return true;
            }

            if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                SA_Diagnostic_Logger::log_event( [
                    'operation'         => 'wp_meta_replay_outbox_recovery',
                    'method'            => 'POST',
                    'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                    'http_status'       => 200,
                    'auth_state'        => 'HMAC_VERIFIED',
                    'stage'             => 'outbox_recovery',
                    'error_code'        => 'replay_missing_outbox',
                    'short_description' => 'استرجاع وإنشاء سجل Outbox من رد Inbox المخزن عند تكرار Webhook بدون إعادة استدعاء النموذج',
                    'outcome'           => 'SUCCESS',
                    'steps'             => [ 'idempotency_replayed', 'outbox_recovered_from_inbox' ],
                ] );
            }
            return self::queue_and_maybe_deliver( $id, $from, $reply, $data, $wa_cfg );
        }

        return self::queue_and_maybe_deliver( $id, $from, $reply, $data, $wa_cfg );
    }

    /**
     * Handle customer sending an image/document/audio without caption instead of dropping silently.
     */
    private static function handle_captionless_media( $msg_id, $from, $media_type, array $wa_cfg ) {
        $sender_hash  = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $from ) : hash( 'sha256', $from );
        $throttle_key = 'sa_wa_media_ack_' . substr( $sender_hash, 0, 32 );
        if ( function_exists( 'get_transient' ) && get_transient( $throttle_key ) ) {
            return true;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( $throttle_key, 1, 90 );
        }

        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_media_inbound',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'captionless_media',
                'error_code'        => 'media_without_caption',
                'short_description' => 'استلام مرفق (' . $media_type . ') بدون نص وإرسال طلب توضيح لطيف',
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'media_' . $media_type, 'clarification_queued' ],
            ] );
        }

        $clarify = 'أهلاً بك! استلمنا المرفق بنجاح. فضلاً اكتب اسم المنتج أو التفاصيل التي تبحث عنها لنزودك بالسعر والخيارات المتاحة فوراً.';
        return self::queue_and_maybe_deliver( $msg_id, $from, $clarify, [ 'intent' => 'MEDIA_CLARIFICATION' ], $wa_cfg );
    }

    /**
     * Build both Cloud API rich payloads & Manual Phone Output Guard text, enqueue in Outbox, and dispatch if mode is auto_api.
     */
    private static function queue_and_maybe_deliver( $inbound_id, $from, $reply, array $data, array $wa_cfg ) {
        $effective_mode = class_exists( 'SA_WhatsApp_Settings' )
            ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $wa_cfg )
            : 'auto_api';

        // If merchant replied manually from phone recently, pause auto-send and save as FREE DRAFT instead.
        $echo_pause_enabled = ! array_key_exists( 'meta_phone_echo_pause_enabled', $wa_cfg ) || ! empty( $wa_cfg['meta_phone_echo_pause_enabled'] );
        $echo_paused        = $echo_pause_enabled && class_exists( 'SA_WhatsApp_Outbox' ) && SA_WhatsApp_Outbox::is_phone_echo_active( $from );
        if ( $echo_paused ) {
            $effective_mode = SA_WhatsApp_Outbox::MODE_DRAFT_ONLY;
        }

        $products           = ! empty( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : ( ! empty( $data['alternatives'] ) && is_array( $data['alternatives'] ) ? $data['alternatives'] : [] );
        $category_card      = is_array( $data['category_card'] ?? null ) ? $data['category_card'] : null;
        $interactive        = is_array( $data['whatsapp_interactive'] ?? null ) ? $data['whatsapp_interactive'] : null;
        $send_product_cards = array_key_exists( 'meta_send_product_cards', $wa_cfg ) ? ! empty( $wa_cfg['meta_send_product_cards'] ) : true;
        $store_name         = (string) ( $data['store_name'] ?? ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '' ) );
        $card_tpl           = class_exists( 'SA_WhatsApp_Card_Builder' )
            ? SA_WhatsApp_Card_Builder::resolve_card_template( [ 'card_template' => $data['card_template'] ?? [] ] )
            : [];
        $max_cards          = max( 1, min( 5, (int) ( $card_tpl['max_products'] ?? 3 ) ) );

        $cloud_messages = class_exists( 'SA_WhatsApp_Card_Builder' )
            ? SA_WhatsApp_Card_Builder::build_cloud_api_messages( $from, $reply, $data, [
                'store_name'         => $store_name,
                'send_product_cards' => $send_product_cards,
                'card_template'      => $card_tpl,
            ] )
            : [ [ 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $from, 'type' => 'text', 'text' => [ 'preview_url' => true, 'body' => $reply ] ] ];

        $manual_text = class_exists( 'SA_WhatsApp_Card_Builder' )
            ? SA_WhatsApp_Card_Builder::format_for_manual_app( $reply, $interactive, $products, $category_card, [ 'card_template' => $card_tpl ] )
            : $reply;

        $primary_type = (string) ( $cloud_messages[0]['type'] ?? 'text' );
        if ( ! empty( $products ) && $send_product_cards ) {
            $primary_type = 'product_cards';
        } elseif ( $category_card && $send_product_cards && ( empty( $card_tpl ) || ! empty( $card_tpl['show_category_card'] ) ) ) {
            $primary_type = 'category_card';
        }

        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            // Emergency fallback if Outbox service is unavailable.
            if ( 'draft_only' === $effective_mode ) {
                return true;
            }
            $dispatch = self::send_graph_messages( $cloud_messages );
            return ! empty( $dispatch['ok'] ) ? true : new WP_Error( 'sa_meta_graph_rejected', (string) ( $dispatch['error'] ?? 'Meta Graph API rejected the message.' ) );
        }

        $is_draft = ( SA_WhatsApp_Outbox::MODE_DRAFT_ONLY === $effective_mode );
        $enq = SA_WhatsApp_Outbox::enqueue( [
            'provider'           => 'whatsapp_cloud',
            'inbound_message_id' => $inbound_id,
            'recipient_phone'    => $from,
            'delivery_mode'      => $effective_mode,
            'message_type'       => $primary_type,
            'reply_text'         => $manual_text,
            'status'             => $is_draft ? SA_WhatsApp_Outbox::STATUS_DRAFT_READY : SA_WhatsApp_Outbox::STATUS_QUEUED,
            'payload'            => [
                'cloud_messages' => $cloud_messages,
                'manual_text'    => $manual_text,
                'raw_reply'      => $reply,
                'products'       => array_slice( $products, 0, $max_cards ),
                'category_card'  => ( ! empty( $card_tpl ) && empty( $card_tpl['show_category_card'] ) ) ? null : $category_card,
                'card_template'  => $card_tpl,
                'intent'         => (string) ( $data['intent'] ?? '' ),
                'echo_paused'    => $echo_paused,
            ],
        ] );

        if ( 'db_error' === ( $enq['outcome'] ?? '' ) || empty( $enq['id'] ) ) {
            return new WP_Error( 'sa_outbox_db_error' );
        }

        if ( 'existing' === ( $enq['outcome'] ?? '' ) ) {
            $cur_status = (string) ( $enq['row']['status'] ?? '' );
            if ( in_array( $cur_status, [
                SA_WhatsApp_Outbox::STATUS_SENT,
                SA_WhatsApp_Outbox::STATUS_DELIVERED,
                SA_WhatsApp_Outbox::STATUS_READ,
                SA_WhatsApp_Outbox::STATUS_SENDING,
                SA_WhatsApp_Outbox::STATUS_UNCERTAIN,
                SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED,
                SA_WhatsApp_Outbox::STATUS_FAILED,
                SA_WhatsApp_Outbox::STATUS_CANCELLED,
                SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO,
                SA_WhatsApp_Outbox::STATUS_SUPERSEDED_BY_PHONE,
                SA_WhatsApp_Outbox::STATUS_DRAFT_READY,
            ], true ) ) {
                return true;
            }
        }

        if ( $is_draft ) {
            return true;
        }

        $send_res = self::dispatch_outbox_row( (int) $enq['id'] );
        // Outbox owns retries once queued safely; return true to Meta so batch webhooks don't replay other messages.
        if ( empty( $send_res['ok'] ) && class_exists( 'SA_Diagnostic_Logger' ) ) {
            $outcome_label = ! empty( $send_res['uncertain'] )
                ? 'UNCERTAIN'
                : ( ! empty( $send_res['partial'] ) ? 'PARTIAL_FAILED' : 'FAILED' );
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_outbox_send',
                'method'            => 'POST',
                'path'              => 'graph.facebook.com/messages',
                'http_status'       => (int) ( $send_res['http_status'] ?? 500 ),
                'auth_state'        => 'BEARER_TOKEN',
                'stage'             => 'outbox_dispatch',
                'error_code'        => (string) ( $send_res['error_code'] ?? 'graph_send_failed' ),
                'short_description' => (string) ( $send_res['error'] ?? 'فشل إرسال الرد عبر Meta Cloud API' ),
                'outcome'           => $outcome_label,
                'steps'             => [ 'outbox_claimed', 'graph_api_' . strtolower( $outcome_label ) ],
            ] );
        }
        return true;
    }

    /**
     * Claim and deliver a single Outbox row via Meta Cloud API (also callable from Admin "Send Now" or cron retry).
     *
     * @param int  $outbox_id
     * @param bool $allow_draft True ONLY for explicit Admin "Send Now" to transition DRAFT_READY -> SENDING atomically.
     */
    public static function dispatch_outbox_row( $outbox_id, $allow_draft = false ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return [ 'ok' => false, 'error_code' => 'outbox_unavailable', 'error' => 'Outbox service unavailable.' ];
        }
        $claim = SA_WhatsApp_Outbox::claim_for_send( $outbox_id, (bool) $allow_draft );
        if ( empty( $claim['claimed'] ) || empty( $claim['row'] ) ) {
            return [ 'ok' => false, 'error_code' => (string) ( $claim['reason'] ?? 'not_claimed' ), 'error' => 'الرسالة قيد الإرسال بالفعل أو تمت معالجتها مسبقاً.' ];
        }

        $row           = $claim['row'];
        $owner_token   = (string) $claim['owner_token'];
        $decoded       = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
        $decoded       = is_array( $decoded ) ? $decoded : [];
        $cloud_msgs    = is_array( $decoded['cloud_messages'] ?? null ) ? $decoded['cloud_messages'] : [];
        $prior_results = is_array( $decoded['delivery_results'] ?? null ) ? $decoded['delivery_results'] : [];
        $recipient     = (string) ( $row['recipient_phone'] ?? '' );

        if ( empty( $cloud_msgs ) && '' !== trim( (string) ( $row['reply_text'] ?? '' ) ) ) {
            $cloud_msgs = [
                class_exists( 'SA_WhatsApp_Card_Builder' )
                    ? SA_WhatsApp_Card_Builder::text_payload( $recipient, (string) $row['reply_text'] )
                    : [ 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $recipient, 'type' => 'text', 'text' => [ 'preview_url' => true, 'body' => (string) $row['reply_text'] ] ],
            ];
        }

        $res = self::send_graph_messages( $cloud_msgs, $prior_results );
        if ( isset( $res['delivery_results'] ) && is_array( $res['delivery_results'] ) ) {
            $decoded['delivery_results'] = $res['delivery_results'];
        }
        if ( isset( $res['wamids'] ) && is_array( $res['wamids'] ) ) {
            $decoded['wamids'] = $res['wamids'];
        }

        if ( ! empty( $res['ok'] ) ) {
            unset( $decoded['uncertain_meta'] );
            SA_WhatsApp_Outbox::mark_sent(
                (int) $row['id'],
                $owner_token,
                (string) ( $res['primary_wamid'] ?? '' ),
                (int) ( $res['http_status'] ?? 200 ),
                wp_json_encode( $decoded )
            );
            return $res;
        }

        if ( ! empty( $res['uncertain'] ) ) {
            $decoded['uncertain_meta'] = [
                'inbound_message_id' => (string) ( $row['inbound_message_id'] ?? '' ),
                'attempt_count'      => (int) ( $row['attempt_count'] ?? 1 ),
                'attempted_at'       => gmdate( 'Y-m-d H:i:s', time() ),
                'reason'             => (string) ( $res['error_code'] ?? 'uncertain_outcome' ),
                'sent_count'         => (int) ( $res['sent_count'] ?? 0 ),
                'total_count'        => (int) ( $res['total_count'] ?? count( $cloud_msgs ) ),
                'primary_wamid'      => (string) ( $res['primary_wamid'] ?? '' ),
                'note'               => 'Meta Cloud API /messages does not provide automatic idempotency keys across timeouts; auto-retry is blocked pending admin review or status webhook.',
            ];
            SA_WhatsApp_Outbox::mark_uncertain(
                (int) $row['id'],
                $owner_token,
                (string) ( $res['error'] ?? 'تعذر تأكيد نتيجة الإرسال عبر Meta Cloud API.' ),
                isset( $res['http_status'] ) ? (int) $res['http_status'] : null,
                (string) ( $res['primary_wamid'] ?? '' ),
                wp_json_encode( $decoded )
            );
            return $res;
        }

        $attempt = max( 1, (int) ( $row['attempt_count'] ?? 1 ) );
        $backoff = min( 900, 60 * (int) pow( 2, min( 4, $attempt - 1 ) ) );

        if ( ! empty( $res['partial'] ) ) {
            SA_WhatsApp_Outbox::mark_partial_failed(
                (int) $row['id'],
                $owner_token,
                (string) ( $res['primary_wamid'] ?? '' ),
                (string) ( $res['error'] ?? 'Partial batch delivery failure' ),
                isset( $res['http_status'] ) ? (int) $res['http_status'] : null,
                $backoff,
                wp_json_encode( $decoded )
            );
            return $res;
        }

        SA_WhatsApp_Outbox::mark_failed(
            (int) $row['id'],
            $owner_token,
            (string) ( $res['error'] ?? 'Graph API send failed' ),
            isset( $res['http_status'] ) ? (int) $res['http_status'] : null,
            $backoff,
            wp_json_encode( $decoded )
        );
        return $res;
    }

    /**
     * Post one or more Graph API message payloads with per-message result tracking,
     * card-order preservation, retry skipping of already-sent cards, and safe fallback on deterministic rejections.
     */
    private static function send_graph_messages( array $messages, array $prior_results = [] ) {
        $messages = array_values( $messages );
        $total    = count( $messages );
        if ( 0 === $total ) {
            return [
                'ok'               => false,
                'uncertain'        => false,
                'partial'          => false,
                'http_status'      => 400,
                'error_code'       => 'empty_messages',
                'error'            => 'No messages to send.',
                'sent_count'       => 0,
                'total_count'      => 0,
                'primary_wamid'    => '',
                'wamids'           => [],
                'delivery_results' => [],
            ];
        }

        $results     = [];
        $wamids      = [];
        $last_status = 200;
        $sent_count  = 0;
        $now         = gmdate( 'Y-m-d H:i:s', time() );

        foreach ( $messages as $idx => $msg_payload ) {
            $prior = isset( $prior_results[ $idx ] ) && is_array( $prior_results[ $idx ] ) ? $prior_results[ $idx ] : null;
            if ( $prior && 'sent' === (string) ( $prior['status'] ?? '' ) && '' !== (string) ( $prior['wamid'] ?? '' ) ) {
                $results[ $idx ] = $prior;
                $wamids[]        = (string) $prior['wamid'];
                $sent_count++;
                continue;
            }

            $res         = self::post_graph_message( $msg_payload );
            $last_status = (int) ( $res['http_status'] ?? 500 );
            $downgraded  = false;

            // Only downgrade deterministic rejections (never uncertain timeouts/5xx, which could double-send).
            if ( empty( $res['ok'] ) && empty( $res['uncertain'] ) && class_exists( 'SA_WhatsApp_Card_Builder' ) ) {
                $downgraded_payload = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $msg_payload );
                if ( is_array( $downgraded_payload ) ) {
                    $retry_res = self::post_graph_message( $downgraded_payload );
                    if ( empty( $retry_res['ok'] ) && empty( $retry_res['uncertain'] ) && 'text' !== ( $downgraded_payload['type'] ?? '' ) ) {
                        $plain_downgraded = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $downgraded_payload );
                        if ( is_array( $plain_downgraded ) ) {
                            $retry_res = self::post_graph_message( $plain_downgraded );
                        }
                    }
                    if ( ! empty( $retry_res['ok'] ) || ! empty( $retry_res['uncertain'] ) ) {
                        $res         = $retry_res;
                        $last_status = (int) ( $retry_res['http_status'] ?? $last_status );
                        $downgraded  = ! empty( $retry_res['ok'] );
                    }
                }
            }

            $msg_type = (string) ( $msg_payload['type'] ?? 'text' );
            if ( ! empty( $res['ok'] ) ) {
                $wamid = (string) ( $res['wamid'] ?? '' );
                if ( '' !== $wamid ) {
                    $wamids[] = $wamid;
                }
                $sent_count++;
                $results[ $idx ] = [
                    'index'        => $idx,
                    'type'         => $msg_type,
                    'status'       => 'sent',
                    'wamid'        => $wamid,
                    'http_status'  => $last_status,
                    'error_code'   => '',
                    'error'        => '',
                    'downgraded'   => $downgraded,
                    'attempted_at' => $now,
                ];
                continue;
            }

            $is_uncertain    = ! empty( $res['uncertain'] );
            $item_status     = $is_uncertain ? 'uncertain' : 'failed';
            $results[ $idx ] = [
                'index'        => $idx,
                'type'         => $msg_type,
                'status'       => $item_status,
                'wamid'        => '',
                'http_status'  => $last_status,
                'error_code'   => (string) ( $res['error_code'] ?? 'graph_error' ),
                'error'        => (string) ( $res['error'] ?? '' ),
                'downgraded'   => false,
                'attempted_at' => $now,
            ];

            // Preserve card order: mark remaining unsent messages as pending and halt immediately.
            for ( $j = $idx + 1; $j < $total; $j++ ) {
                $later_prior = isset( $prior_results[ $j ] ) && is_array( $prior_results[ $j ] ) ? $prior_results[ $j ] : null;
                if ( $later_prior && 'sent' === (string) ( $later_prior['status'] ?? '' ) && '' !== (string) ( $later_prior['wamid'] ?? '' ) ) {
                    $results[ $j ] = $later_prior;
                    $wamids[]      = (string) $later_prior['wamid'];
                    $sent_count++;
                } else {
                    $results[ $j ] = [
                        'index'        => $j,
                        'type'         => (string) ( $messages[ $j ]['type'] ?? 'text' ),
                        'status'       => 'pending',
                        'wamid'        => '',
                        'http_status'  => 0,
                        'error_code'   => '',
                        'error'        => '',
                        'downgraded'   => false,
                        'attempted_at' => '',
                    ];
                }
            }

            ksort( $results );
            return [
                'ok'               => false,
                'uncertain'        => $is_uncertain,
                'partial'          => ( $sent_count > 0 && $sent_count < $total ),
                'http_status'      => $last_status,
                'error_code'       => (string) ( $res['error_code'] ?? 'graph_send_failed' ),
                'error'            => sprintf(
                    '[%d/%d] %s',
                    $idx + 1,
                    $total,
                    (string) ( $res['error'] ?? 'Graph API send failed' )
                ),
                'sent_count'       => $sent_count,
                'total_count'      => $total,
                'primary_wamid'    => $wamids[0] ?? '',
                'wamids'           => $wamids,
                'delivery_results' => array_values( $results ),
            ];
        }

        ksort( $results );
        return [
            'ok'               => true,
            'uncertain'        => false,
            'partial'          => false,
            'http_status'      => $last_status,
            'sent_count'       => $sent_count,
            'total_count'      => $total,
            'primary_wamid'    => $wamids[0] ?? '',
            'wamids'           => $wamids,
            'delivery_results' => array_values( $results ),
        ];
    }

    private static function post_graph_message( array $body_payload ) {
        $token    = self::resolve_credential( 'access_token', 'SA_META_WA_ACCESS_TOKEN' );
        $phone_id = self::resolve_credential( 'phone_number_id', 'SA_META_WA_PHONE_NUMBER_ID' );
        $version  = self::resolve_credential( 'graph_version', 'SA_META_WA_GRAPH_VERSION', 'v23.0' );
        if ( '' === $token || '' === $phone_id || ! preg_match( '/^v[0-9]+\.[0-9]+$/', $version ) ) {
            return [ 'ok' => false, 'uncertain' => false, 'http_status' => 503, 'error_code' => 'sa_meta_send_not_configured', 'error' => 'Meta API credentials not configured.' ];
        }

        $url = 'https://graph.facebook.com/' . $version . '/' . rawurlencode( $phone_id ) . '/messages';
        $response = wp_remote_post( $url, [
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $body_payload ),
        ] );

        if ( is_wp_error( $response ) ) {
            $err_msg = $response->get_error_message();
            if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'redact_secrets' ) ) {
                $err_msg = SA_WhatsApp_Settings::redact_secrets( $err_msg );
            }
            return [
                'ok'          => false,
                'uncertain'   => true,
                'http_status' => 502,
                'error_code'  => 'sa_meta_graph_transport_error',
                'error'       => $err_msg,
            ];
        }

        $status   = (int) wp_remote_retrieve_response_code( $response );
        $raw_body = (string) wp_remote_retrieve_body( $response );
        $decoded  = json_decode( $raw_body, true );

        if ( $status < 200 || $status >= 300 ) {
            $g_code       = $decoded['error']['code'] ?? $status;
            $g_sub        = $decoded['error']['error_subcode'] ?? '';
            $g_msg        = $decoded['error']['message'] ?? 'Meta Graph API rejected the message.';
            $full_err     = trim( "Graph {$g_code}" . ( '' !== (string) $g_sub ? ".{$g_sub}" : '' ) . ": {$g_msg}" );
            if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'redact_secrets' ) ) {
                $full_err = SA_WhatsApp_Settings::redact_secrets( $full_err );
            }
            $is_uncertain = ( 0 === $status || 408 === $status || $status >= 500 );
            return [
                'ok'          => false,
                'uncertain'   => $is_uncertain,
                'http_status' => $status,
                'error_code'  => 'sa_meta_graph_rejected_' . sanitize_key( (string) $g_code ),
                'error'       => $full_err,
            ];
        }

        $wamid = '';
        if ( ! empty( $decoded['messages'][0]['id'] ) ) {
            $wamid = sanitize_text_field( (string) $decoded['messages'][0]['id'] );
        }
        if ( '' === $wamid ) {
            return [
                'ok'          => false,
                'uncertain'   => true,
                'http_status' => $status,
                'error_code'  => 'sa_meta_missing_wamid',
                'error'       => 'استجابة Meta 2xx لم تتضمن معرف wamid؛ الحالة غير مؤكدة لمنع التكرار.',
            ];
        }

        return [
            'ok'          => true,
            'uncertain'   => false,
            'http_status' => $status,
            'wamid'       => $wamid,
        ];
    }

    private static function is_replayed_response( $reply_response ) {
        if ( ! is_object( $reply_response ) || ! method_exists( $reply_response, 'get_headers' ) ) {
            return false;
        }
        $headers = (array) $reply_response->get_headers();
        foreach ( $headers as $k => $v ) {
            if ( 'idempotency-replayed' === strtolower( (string) $k ) && 'true' === strtolower( trim( (string) $v ) ) ) {
                return true;
            }
        }
        return false;
    }

    private static function touch_customer_window( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        if ( '' === $digits || ! function_exists( 'set_transient' ) ) {
            return;
        }
        $hash = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $digits ) : hash( 'sha256', $digits );
        set_transient( 'sa_wa_last_inbound_' . substr( $hash, 0, 32 ), time(), 48 * 3600 );
    }

    public static function is_within_24h_window( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        if ( '' === $digits || ! function_exists( 'get_transient' ) ) {
            return false;
        }
        $hash = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $digits ) : hash( 'sha256', $digits );
        $ts   = get_transient( 'sa_wa_last_inbound_' . substr( $hash, 0, 32 ) );
        return is_numeric( $ts ) && ( time() - (int) $ts ) <= 86400;
    }
}
