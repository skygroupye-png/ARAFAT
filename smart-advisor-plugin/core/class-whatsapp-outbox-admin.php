<?php
/**
 * Smart Advisor - WhatsApp Outbox & Hybrid Agent Decisions Admin UI (v7.0.0)
 *
 * Security & Concurrency Hardening:
 *  - Post-Redirect-Get (PRG) on admin_init with manage_options + wp_nonce + wp_safe_redirect
 *  - Side-effect-free mode updates via SA_WhatsApp_Settings::update_meta_controls()
 *  - Single atomic DRAFT_READY -> SENDING claim in dispatch_outbox_row($id, true)
 *  - PII masking/redaction on phone numbers, Meta error summaries, and decision excerpts
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Outbox_Admin {

    const NONCE_ACTION = 'sa_outbox_admin_action';
    const NONCE_FIELD  = 'sa_outbox_nonce';
    const NOTICE_KEY   = 'sa_outbox_notice_';

    private static function t( $ar, $en ) {
        if ( ! class_exists( 'SA_Admin_I18n' ) && is_readable( __DIR__ . '/class-admin-i18n.php' ) ) {
            require_once __DIR__ . '/class-admin-i18n.php';
        }
        return class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::t( $ar, $en ) : (string) $ar;
    }

    public static function init() {
        add_action( 'admin_init', [ __CLASS__, 'handle_post_redirect' ] );
    }

    /**
     * Handle POST submissions cleanly via PRG on admin_init before any output is emitted.
     */
    public static function handle_post_redirect() {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
        if ( 'POST' !== $method || empty( $_POST['sa_outbox_action'] ) ) {
            return;
        }
        $page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
        if ( 'sa-whatsapp' !== $page ) {
            return;
        }

        check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

        $action = sanitize_key( (string) wp_unslash( $_POST['sa_outbox_action'] ) );
        $params = [
            'outbox_id'      => absint( wp_unslash( $_POST['outbox_id'] ?? 0 ) ),
            'target_mode'    => sanitize_key( (string) wp_unslash( $_POST['target_mode'] ?? 'auto_api' ) ),
            'target_enabled' => ! empty( $_POST['target_enabled'] ) ? 1 : 0,
            'manual_wamid'   => sanitize_text_field( (string) wp_unslash( $_POST['manual_wamid'] ?? '' ) ),
        ];

        $result = self::execute_action( $action, $params );
        if ( function_exists( 'set_transient' ) ) {
            $uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
            set_transient( self::NOTICE_KEY . $uid, $result, 45 );
        }

        $filter_status = isset( $_GET['outbox_status'] ) ? strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) ) : '';
        $wa_view       = isset( $_GET['wa_view'] ) ? sanitize_key( (string) wp_unslash( $_GET['wa_view'] ) ) : '';
        $wa_q          = isset( $_GET['wa_q'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['wa_q'] ) ) : '';
        $wa_from       = isset( $_GET['wa_from'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['wa_from'] ) ) : '';
        $wa_to         = isset( $_GET['wa_to'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['wa_to'] ) ) : '';

        $args = [ 'page' => 'sa-whatsapp', 'tab' => 'outbox_agent' ];
        if ( '' !== $filter_status && 'ALL' !== $filter_status ) {
            $args['outbox_status'] = $filter_status;
        }
        if ( in_array( $wa_view, [ 'all', 'outbox', 'inbox', 'decisions' ], true ) && 'all' !== $wa_view ) {
            $args['wa_view'] = $wa_view;
        }
        if ( '' !== $wa_q ) {
            $args['wa_q'] = $wa_q;
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wa_from ) ) {
            $args['wa_from'] = $wa_from;
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wa_to ) ) {
            $args['wa_to'] = $wa_to;
        }
        $redirect_url = add_query_arg( $args, admin_url( 'admin.php' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Consume one-time PRG admin notice stored for the current admin user.
     */
    public static function consume_notice() {
        if ( ! function_exists( 'get_transient' ) ) {
            return null;
        }
        $uid    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $key    = self::NOTICE_KEY . $uid;
        $notice = get_transient( $key );
        if ( false !== $notice && function_exists( 'delete_transient' ) ) {
            delete_transient( $key );
        }
        return is_array( $notice ) ? $notice : null;
    }

    /**
     * Execute an authorized Outbox admin action (must only be called after capability + nonce verification).
     *
     * @param string $action
     * @param array  $params
     * @return array{ok:bool,message:string}
     */
    public static function execute_action( $action, array $params = [] ) {
        $action    = sanitize_key( (string) $action );
        $outbox_id = absint( $params['outbox_id'] ?? 0 );

        if ( 'set_delivery_mode' === $action ) {
            $mode = sanitize_key( (string) ( $params['target_mode'] ?? 'auto_api' ) );
            if ( ! in_array( $mode, [ 'auto_api', 'draft_only', 'schedule_hybrid' ], true ) ) {
                return [ 'ok' => false, 'message' => self::t( 'وضع تسليم غير صالح.', 'Invalid delivery mode.' ) ];
            }
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                SA_WhatsApp_Settings::update_meta_controls( [ 'meta_delivery_mode' => $mode ] );
            }
            $labels = [
                'auto_api'        => self::t( 'آلي فوري عبر Cloud API', 'Instant Auto API (Cloud API)' ),
                'draft_only'      => self::t( 'مسودة مجانية فقط (نسخ من الهاتف)', 'Draft Only (Free phone copy)' ),
                'schedule_hybrid' => self::t( 'هجين مجدول (مسودة نهاراً + آلي ليلاً)', 'Scheduled Hybrid (Day Draft + Night Auto API)' ),
            ];
            return [ 'ok' => true, 'message' => self::t( '✅ تم تغيير وضع الرد إلى: ', '✅ Delivery mode updated to: ' ) . ( $labels[ $mode ] ?? $mode ) ];
        }

        if ( 'toggle_meta_webhook' === $action ) {
            $enable = ! empty( $params['target_enabled'] ) ? 1 : 0;
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                SA_WhatsApp_Settings::update_meta_controls( [ 'meta_webhook_enabled' => $enable ] );
            }
            return [
                'ok'      => true,
                'message' => $enable
                    ? self::t( '✅ تم تشغيل بوابة Meta WhatsApp المباشرة.', '✅ Meta WhatsApp Webhook enabled.' )
                    : self::t( '⏸️ تم إيقاف بوابة Meta WhatsApp المباشرة.', '⏸️ Meta WhatsApp Webhook paused.' ),
            ];
        }

        if ( 'run_retry_queue' === $action ) {
            if ( ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'وحدة بوابة Meta غير محملة.', 'Meta gateway module is not loaded.' ) ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_due_outbox( 20 );
            if ( ! empty( $res['skipped'] ) ) {
                return [ 'ok' => false, 'message' => self::t( '⏸️ تم تخطي المعالجة لأن بوابة Meta متوقفة من الإعدادات.', '⏸️ Queue skipped because Meta Webhook is disabled in settings.' ) ];
            }
            return [
                'ok'      => true,
                'message' => sprintf(
                    self::t(
                        '🔄 تمت معالجة الطابور: %d عنصر (%d أُرسل، %d فشل، %d غير مؤكد، %d مؤجل، %d قفل منتهٍ نُقل للمراجعة).',
                        '🔄 Queue processed: %d items (%d sent, %d failed, %d UNCERTAIN, %d paused by echo, %d stale locks moved to review).'
                    ),
                    (int) $res['dispatched'],
                    (int) $res['sent'],
                    (int) $res['failed'],
                    (int) ( $res['uncertain'] ?? 0 ),
                    (int) $res['paused_by_echo'],
                    (int) ( $res['reconciled_stale'] ?? 0 )
                ),
            ];
        }

        if ( 'send_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'معرف الرسالة أو خدمة الإرسال غير متوفرة.', 'Message ID or dispatch service is unavailable.' ) ];
            }
            // Single atomic transition DRAFT_READY -> SENDING (prevents double-send race with clicks or cron)
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id, true );
            if ( ! empty( $res['ok'] ) ) {
                return [
                    'ok'      => true,
                    'message' => self::t( '🚀 تم إرسال المسودة #' . $outbox_id . ' عبر Meta Cloud API بنجاح.', '🚀 Draft #' . $outbox_id . ' sent via Meta Cloud API.' ),
                ];
            }
            if ( ! empty( $res['uncertain'] ) ) {
                return [
                    'ok'      => false,
                    'message' => self::t(
                        '⚠️ حالة الإرسال #' . $outbox_id . ' غير مؤكدة (UNCERTAIN) وتحتاج مراجعة إدارية قبل أي محاولة جديدة: ',
                        '⚠️ Dispatch #' . $outbox_id . ' status is UNCERTAIN and requires admin review before any retry: '
                    ) . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ),
                ];
            }
            return [
                'ok'      => false,
                'message' => self::t( '❌ تعذر إرسال #' . $outbox_id . ': ', '❌ Failed to send #' . $outbox_id . ': ' ) . self::redact_sensitive_text( (string) ( $res['error'] ?? self::t( 'خطأ غير معروف', 'Unknown error' ) ) ),
            ];
        }

        if ( 'retry_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'معرف الرسالة أو خدمة Outbox غير متوفرة.', 'Message ID or Outbox service unavailable.' ) ];
            }
            $ok = SA_WhatsApp_Outbox::prepare_for_immediate_retry( $outbox_id );
            if ( ! $ok ) {
                return [
                    'ok'      => false,
                    'message' => self::t(
                        'هذه الرسالة ليست بحالة قابلة لإعادة المحاولة (الحالات غير المؤكدة UNCERTAIN تتطلب مراجعة صريحة).',
                        'This message is not in a retryable state (UNCERTAIN rows require explicit admin review).'
                    ),
                ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => self::t( '✅ نجحت إعادة إرسال #' . $outbox_id . ' عبر Cloud API.', '✅ Retry succeeded for #' . $outbox_id . ' via Cloud API.' ) ];
            }
            if ( ! empty( $res['uncertain'] ) ) {
                return [
                    'ok'      => false,
                    'message' => self::t( '⚠️ النتيجة غير مؤكدة لـ #' . $outbox_id . ' (UNCERTAIN): ', '⚠️ Uncertain outcome for #' . $outbox_id . ' (UNCERTAIN): ' ) . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ),
                ];
            }
            if ( ! empty( $res['partial'] ) ) {
                return [
                    'ok'      => false,
                    'message' => self::t(
                        '⚠️ نجاح جزئي لـ #' . $outbox_id . ' (تم حفظ الرسائل الناجحة ولن يُعاد إرسالها): ',
                        '⚠️ Partial success for #' . $outbox_id . ' (completed messages were recorded and will not be resent): '
                    ) . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ),
                ];
            }
            return [
                'ok'      => false,
                'message' => self::t( '❌ فشلت إعادة المحاولة لـ #' . $outbox_id . ': ', '❌ Retry failed for #' . $outbox_id . ': ' ) . self::redact_sensitive_text( (string) ( $res['error'] ?? self::t( 'خطأ غير معروف', 'Unknown error' ) ) ),
            ];
        }

        if ( 'confirm_uncertain_sent' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'معرف الرسالة أو خدمة Outbox غير متوفرة.', 'Message ID or Outbox service unavailable.' ) ];
            }
            $manual_wamid = sanitize_text_field( (string) ( $params['manual_wamid'] ?? '' ) );
            $ok = SA_WhatsApp_Outbox::confirm_uncertain_sent( $outbox_id, $manual_wamid );
            return $ok
                ? [ 'ok' => true, 'message' => self::t( '✅ تم اعتماد العنصر #' . $outbox_id . ' كمرسل (SENT) بعد المراجعة الإدارية.', '✅ Item #' . $outbox_id . ' marked as SENT after admin review.' ) ]
                : [ 'ok' => false, 'message' => self::t( 'تعذر تأكيد هذا العنصر (تأكد أن حالته ما زالت UNCERTAIN).', 'Unable to confirm this item (verify its status is still UNCERTAIN).' ) ];
        }

        if ( 'force_retry_uncertain' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'معرف الرسالة أو خدمة Outbox غير متوفرة.', 'Message ID or Outbox service unavailable.' ) ];
            }
            $ok = SA_WhatsApp_Outbox::force_retry_uncertain( $outbox_id );
            if ( ! $ok ) {
                return [ 'ok' => false, 'message' => self::t( 'تعذر تحويل العنصر #' . $outbox_id . ' لإعادة المحاولة (تأكد أنه بحالة UNCERTAIN).', 'Unable to move item #' . $outbox_id . ' to retry (verify status is UNCERTAIN).' ) ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => self::t( '✅ تم إعادة إرسال الحالة غير المؤكدة #' . $outbox_id . ' بنجاح.', '✅ UNCERTAIN item #' . $outbox_id . ' resent successfully.' ) ];
            }
            return [
                'ok'      => false,
                'message' => self::t( '⚠️ محاولة إعادة الإرسال اليدوية لـ #' . $outbox_id . ' انتهت بنتيجة: ', '⚠️ Manual retry for #' . $outbox_id . ' ended with: ' ) . self::redact_sensitive_text( (string) ( $res['error'] ?? self::t( 'غير مكتمل', 'Incomplete' ) ) ),
            ];
        }

        if ( 'mark_closed' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
                return [ 'ok' => false, 'message' => self::t( 'معرف الرسالة غير صالح.', 'Invalid message ID.' ) ];
            }
            $closed = SA_WhatsApp_Outbox::cancel_row( $outbox_id );
            return $closed
                ? [ 'ok' => true, 'message' => self::t( '✅ تم إغلاق العنصر #' . $outbox_id . ' (لن يُرسل آلياً).', '✅ Item #' . $outbox_id . ' closed (will not auto-send).' ) ]
                : [ 'ok' => false, 'message' => self::t( 'تعذر إغلاق هذا العنصر أو تمت معالجته مسبقاً.', 'Unable to close item or already processed.' ) ];
        }

        return [ 'ok' => false, 'message' => self::t( 'إجراء Outbox غير معروف.', 'Unknown Outbox action.' ) ];
    }

    public static function mask_phone( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        $len    = strlen( $digits );
        if ( 0 === $len ) {
            return '—';
        }
        if ( $len <= 4 ) {
            return str_repeat( '*', max( 2, $len - 1 ) ) . substr( $digits, -1 );
        }
        if ( $len <= 8 ) {
            return substr( $digits, 0, 2 ) . str_repeat( '*', $len - 4 ) . substr( $digits, -2 );
        }
        return substr( $digits, 0, 4 ) . str_repeat( '*', $len - 7 ) . substr( $digits, -3 );
    }

    public static function redact_sensitive_text( $text ) {
        $clean = sanitize_text_field( (string) $text );
        if ( '' === $clean ) {
            return '';
        }
        $clean = preg_replace_callback( '/(?<!\d)\+?[0-9][0-9\-\s]{6,14}[0-9](?!\d)/', function( $m ) {
            return self::mask_phone( $m[0] );
        }, $clean );
        $clean = preg_replace( '/([a-zA-Z0-9._%+\-]{1,2})[a-zA-Z0-9._%+\-]*@([a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', '$1***@$2', (string) $clean );
        return (string) $clean;
    }

    public static function render_tab( $notice = null ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( null === $notice ) {
            $notice = self::consume_notice();
        }

        $cfg            = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $configured     = (string) ( $cfg['meta_delivery_mode'] ?? 'auto_api' );
        $effective      = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $cfg ) : 'auto_api';
        $meta_enabled   = ! empty( $cfg['meta_webhook_enabled'] );
        $retention_days = absint( $cfg['inbox_retention_days'] ?? 14 );
        $filter_status  = isset( $_GET['outbox_status'] ) ? strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) ) : '';
        if ( 'ALL' === $filter_status ) {
            $filter_status = '';
        }
        $wa_view   = isset( $_GET['wa_view'] ) ? sanitize_key( (string) wp_unslash( $_GET['wa_view'] ) ) : 'all';
        if ( ! in_array( $wa_view, [ 'all', 'outbox', 'inbox', 'decisions' ], true ) ) {
            $wa_view = 'all';
        }
        $wa_q      = isset( $_GET['wa_q'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['wa_q'] ) ) ) : '';
        $wa_from   = isset( $_GET['wa_from'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['wa_from'] ) ) ) : '';
        $wa_to     = isset( $_GET['wa_to'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['wa_to'] ) ) ) : '';
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wa_from ) ) {
            $wa_from = '';
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wa_to ) ) {
            $wa_to = '';
        }

        $stats          = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::get_stats() : [];
        $rows           = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::list_recent( 40, $filter_status, $wa_q, $wa_from, $wa_to ) : [];
        $inbox_stats    = ( class_exists( 'SA_WhatsApp_Inbox' ) && method_exists( 'SA_WhatsApp_Inbox', 'get_stats' ) ) ? SA_WhatsApp_Inbox::get_stats() : [];
        $inbox_rows     = ( class_exists( 'SA_WhatsApp_Inbox' ) && method_exists( 'SA_WhatsApp_Inbox', 'list_recent' ) ) ? SA_WhatsApp_Inbox::list_recent( 40, '', $wa_q, $wa_from, $wa_to ) : [];
        $decisions      = class_exists( 'SA_Agent_Store' ) ? SA_Agent_Store::list_recent_decisions( 30 ) : [];
        $send_telemetry = ( class_exists( 'SA_WhatsApp_Outbox' ) && method_exists( 'SA_WhatsApp_Outbox', 'get_latest_send_telemetry' ) )
            ? SA_WhatsApp_Outbox::get_latest_send_telemetry()
            : [ 'latest_send' => null, 'latest_error' => null ];
        $wh_diag        = ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'get_webhook_telemetry_summary' ) )
            ? SA_WhatsApp_Settings::get_webhook_telemetry_summary()
            : [];

        $base_args = [ 'page' => 'sa-whatsapp', 'tab' => 'outbox_agent' ];
        if ( '' !== $filter_status ) {
            $base_args['outbox_status'] = $filter_status;
        }
        if ( 'all' !== $wa_view ) {
            $base_args['wa_view'] = $wa_view;
        }
        if ( '' !== $wa_q ) {
            $base_args['wa_q'] = $wa_q;
        }
        if ( '' !== $wa_from ) {
            $base_args['wa_from'] = $wa_from;
        }
        if ( '' !== $wa_to ) {
            $base_args['wa_to'] = $wa_to;
        }
        $form_url = add_query_arg( $base_args, admin_url( 'admin.php' ) );

        $cnt_drafts    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DRAFT_READY ] ?? 0 );
        $cnt_queued    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_QUEUED ] ?? 0 );
        $cnt_sent      = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DELIVERED ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_READ ] ?? 0 );
        $cnt_echo      = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SUPERSEDED_BY_PHONE ] ?? 0 );
        $cnt_partial   = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED ] ?? 0 );
        $cnt_failed    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_FAILED ] ?? 0 );
        $cnt_uncertain = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_UNCERTAIN ] ?? 0 );

        $inb_completed = (int) ( $inbox_stats['COMPLETED'] ?? 0 );
        $inb_retryable = (int) ( $inbox_stats['RETRYABLE'] ?? 0 ) + (int) ( $inbox_stats['PROCESSING'] ?? 0 );
        $inb_failed    = (int) ( $inbox_stats['FAILED'] ?? 0 );
        $inb_total     = $inb_completed + $inb_retryable + $inb_failed;

        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'get_meta_credentials_status' ) ) {
            $meta_creds_status = SA_WhatsApp_Settings::get_meta_credentials_status();
            $secrets_status    = [
                'Access Token'    => $meta_creds_status['access_token'],
                'Phone Number ID' => $meta_creds_status['phone_number_id'],
                'App Secret'      => $meta_creds_status['app_secret'],
                'Verify Token'    => $meta_creds_status['verify_token'],
            ];
        } else {
            $secrets_status = [
                'Access Token'    => [ 'configured' => defined( 'SA_META_WA_ACCESS_TOKEN' ) && '' !== trim( (string) SA_META_WA_ACCESS_TOKEN ), 'source_label' => 'wp-config.php' ],
                'Phone Number ID' => [ 'configured' => defined( 'SA_META_WA_PHONE_NUMBER_ID' ) && '' !== trim( (string) SA_META_WA_PHONE_NUMBER_ID ), 'source_label' => 'wp-config.php' ],
                'App Secret'      => [ 'configured' => defined( 'SA_META_WA_APP_SECRET' ) && '' !== trim( (string) SA_META_WA_APP_SECRET ), 'source_label' => 'wp-config.php' ],
                'Verify Token'    => [ 'configured' => defined( 'SA_META_WA_VERIFY_TOKEN' ) && '' !== trim( (string) SA_META_WA_VERIFY_TOKEN ), 'source_label' => 'wp-config.php' ],
            ];
        }

        $webhook_url   = rest_url( 'smart-advisor/v1/meta-whatsapp/webhook' );
        $show_outbox   = in_array( $wa_view, [ 'all', 'outbox' ], true );
        $show_inbox    = in_array( $wa_view, [ 'all', 'inbox' ], true );
        $show_decisions = in_array( $wa_view, [ 'all', 'decisions' ], true );
        $get_ok        = isset( $wh_diag['get_verify']['ok'] ) ? ! empty( $wh_diag['get_verify']['ok'] ) : null;
        $post_ok       = isset( $wh_diag['post_sig']['ok'] ) ? ! empty( $wh_diag['post_sig']['ok'] ) : null;
        $last_inbound  = is_array( $wh_diag['last_inbound'] ?? null ) ? $wh_diag['last_inbound'] : [];
        ?>

        <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
            <div class="sa-alert <?php echo ! empty( $notice['ok'] ) ? 'sa-alert--success' : 'sa-alert--danger'; ?>">
                <strong><?php echo esc_html( (string) $notice['message'] ); ?></strong>
            </div>
        <?php endif; ?>

        <!-- Quick Delivery Mode & Meta Webhook Controls -->
        <div class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title"><?php echo esc_html( self::t( '🎛️ التحكم السريع في Message Delivery وبوابة Meta Cloud API', '🎛️ Quick Controls: Message Delivery & Meta Cloud API' ) ); ?></h2>
                    <p class="sa-card-desc">
                        <?php echo esc_html( self::t( 'الوضع المجدول:', 'Configured mode:' ) ); ?> <code><?php echo esc_html( $configured ); ?></code> |
                        <?php echo esc_html( self::t( 'الوضع الفعّال الآن:', 'Effective mode now:' ) ); ?>
                        <span class="sa-badge <?php echo 'draft_only' === $effective ? 'sa-badge--warning' : 'sa-badge--success'; ?>">
                            <?php
                            echo 'draft_only' === $effective
                                ? esc_html( self::t( '📋 مسودة مجانية للنسخ', '📋 Draft Only (Free Copy)' ) )
                                : esc_html( self::t( '⚡ آلي عبر Cloud API', '⚡ Auto Cloud API' ) );
                            ?>
                        </span>
                        <?php if ( 'schedule_hybrid' === $configured ) : ?>
                            <span>(<?php echo esc_html( self::t( 'نافذة النهار:', 'Day window:' ) ); ?> <?php echo esc_html( (string) ( $cfg['hybrid_day_start'] ?? '09:00' ) . ' – ' . ( $cfg['hybrid_day_end'] ?? '21:00' ) ); ?>)</span>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="sa-btn-row">
                    <?php
                    $mode_buttons = [
                        'auto_api'        => self::t( '⚡ آلي فوري (API)', '⚡ Auto Cloud API' ),
                        'draft_only'      => self::t( '📋 مسودة مجانية فقط', '📋 Draft Only' ),
                        'schedule_hybrid' => self::t( '🌗 هجين مجدول', '🌗 Scheduled Hybrid' ),
                    ];
                    foreach ( $mode_buttons as $m_key => $m_label ) :
                        $is_cur = ( $configured === $m_key );
                    ?>
                        <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                            <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                            <input type="hidden" name="sa_outbox_action" value="set_delivery_mode">
                            <input type="hidden" name="target_mode" value="<?php echo esc_attr( $m_key ); ?>">
                            <button type="submit" class="sa-btn sa-btn--sm <?php echo $is_cur ? 'sa-btn--primary' : ''; ?>">
                                <?php echo esc_html( $m_label ); ?>
                            </button>
                        </form>
                    <?php endforeach; ?>

                    <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                        <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                        <input type="hidden" name="sa_outbox_action" value="toggle_meta_webhook">
                        <input type="hidden" name="target_enabled" value="<?php echo $meta_enabled ? '0' : '1'; ?>">
                        <button type="submit" class="sa-btn sa-btn--sm <?php echo $meta_enabled ? 'sa-btn--success' : 'sa-btn--danger-outline'; ?>">
                            <?php
                            echo $meta_enabled
                                ? esc_html( self::t( '🟢 بوابة Meta مفعلة (إيقاف)', '🟢 Webhook Status: Enabled (Pause)' ) )
                                : esc_html( self::t( '🔴 بوابة Meta متوقفة (تشغيل)', '🔴 Webhook Status: Paused (Enable)' ) );
                            ?>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Security & Diagnostics Strip -->
            <div class="sa-pill-row" style="margin-bottom:10px;">
                <span class="sa-badge sa-badge--primary">🔐 AES-256-GCM</span>
                <span class="sa-badge sa-badge--primary">🛡️ Idempotency</span>
                <span class="sa-badge sa-badge--purple">🔍 DELIVERY_UNKNOWN Lock</span>
                <span class="sa-badge sa-badge--neutral">📱 smb_message_echoes</span>
                <?php if ( null !== $get_ok ) : ?>
                    <span class="sa-badge <?php echo $get_ok ? 'sa-badge--success' : 'sa-badge--danger'; ?>">
                        Webhook GET: HTTP <?php echo (int) ( $wh_diag['get_verify']['http_status'] ?? 0 ); ?>
                    </span>
                <?php endif; ?>
                <?php if ( null !== $post_ok ) : ?>
                    <span class="sa-badge <?php echo $post_ok ? 'sa-badge--success' : 'sa-badge--danger'; ?>">
                        Webhook POST Sig: HTTP <?php echo (int) ( $wh_diag['post_sig']['http_status'] ?? 0 ); ?>
                    </span>
                <?php endif; ?>
                <?php if ( ! empty( $last_inbound['at'] ) ) : ?>
                    <span class="sa-badge sa-badge--success">
                        📥 <?php echo esc_html( self::t( 'آخر استقبال:', 'Last Inbound:' ) ); ?> <?php echo esc_html( date_i18n( 'm-d H:i', (int) $last_inbound['at'] ) ); ?>
                        (<?php echo esc_html( self::t( 'رسائل:', 'messages:' ) ); ?> <?php echo (int) ( $last_inbound['processed'] ?? 0 ); ?> | <?php echo esc_html( self::t( 'حالات:', 'statuses:' ) ); ?> <?php echo (int) ( $last_inbound['statuses_updated'] ?? 0 ); ?>)
                    </span>
                <?php endif; ?>
            </div>

            <div class="sa-pill-row" style="margin-bottom:10px;">
                <?php foreach ( $secrets_status as $s_name => $s_info ) :
                    $s_ok  = is_array( $s_info ) ? ! empty( $s_info['configured'] ) : ! empty( $s_info );
                    $s_src = ( is_array( $s_info ) && ! empty( $s_info['source_label'] ) && $s_ok ) ? ' (' . $s_info['source_label'] . ')' : '';
                    ?>
                    <span class="sa-badge <?php echo $s_ok ? 'sa-badge--success' : 'sa-badge--danger'; ?>">
                        <?php echo $s_ok ? '✅' : '❌'; ?> <?php echo esc_html( $s_name . $s_src ); ?>
                    </span>
                <?php endforeach; ?>
            </div>

            <div class="sa-code-box">
                <span id="sa_outbox_wh_url" dir="ltr"><?php echo esc_html( $webhook_url ); ?></span>
                <button type="button" class="sa-btn sa-btn--sm sa-copy-btn" data-copy-target="sa_outbox_wh_url"><?php echo esc_html( self::t( '📋 نسخ رابط Webhook', '📋 Copy Webhook URL' ) ); ?></button>
            </div>
        </div>

        <!-- Outbox & Inbox KPI Summary Tiles -->
        <div class="sa-status-grid">
            <div class="sa-stat-tile is-warning">
                <div class="sa-stat-label"><?php echo esc_html( self::t( 'مسودات جاهزة للنسخ (مجاني)', 'Drafts Ready to Copy (Free)' ) ); ?></div>
                <div class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $cnt_drafts ); ?></div>
                <div class="sa-stat-meta">QUEUED: <?php echo (int) $cnt_queued; ?></div>
            </div>
            <div class="sa-stat-tile is-success">
                <div class="sa-stat-label"><?php echo esc_html( self::t( 'تسليم الرسائل (SENT / DELIVERED / READ)', 'Message Delivery (SENT / DELIVERED / READ)' ) ); ?></div>
                <div class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $cnt_sent ); ?></div>
                <div class="sa-stat-meta"><?php echo esc_html( self::t( 'ردود الهاتف (Echo):', 'Phone Echo Replies:' ) ); ?> <?php echo (int) $cnt_echo; ?></div>
            </div>
            <div class="sa-stat-tile is-danger">
                <div class="sa-stat-label"><?php echo esc_html( self::t( 'فشل الإرسال / غير مؤكدة', 'Failed / UNCERTAIN Delivery' ) ); ?></div>
                <div class="sa-stat-val sa-stat-val--lg"><?php echo (int) ( $cnt_failed + $cnt_partial ); ?> / <?php echo (int) $cnt_uncertain; ?></div>
                <div class="sa-stat-meta">
                    <?php if ( ! empty( $send_telemetry['latest_error']['last_error'] ) ) : ?>
                        <?php echo esc_html( self::t( 'آخر تنبيه:', 'Latest alert:' ) ); ?> <?php echo esc_html( substr( self::redact_sensitive_text( (string) $send_telemetry['latest_error']['last_error'] ), 0, 55 ) ); ?>
                    <?php else : ?>
                        UNCERTAIN / DELIVERY_UNKNOWN: <?php echo (int) $cnt_uncertain; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="sa-stat-tile is-primary">
                <div class="sa-stat-label"><?php echo esc_html( self::t( 'سجل الوارد (Inbox Idempotency)', 'Inbox Idempotency Log' ) ); ?></div>
                <div class="sa-stat-val sa-stat-val--lg"><?php echo (int) $inb_total; ?></div>
                <div class="sa-stat-meta">COMPLETED: <?php echo (int) $inb_completed; ?> | RETRYABLE: <?php echo (int) $inb_retryable; ?> | FAILED: <?php echo (int) $inb_failed; ?></div>
            </div>
        </div>

        <!-- Unified Search & Filter Bar -->
        <div class="sa-card">
            <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="sa-filter-bar">
                <input type="hidden" name="page" value="sa-whatsapp">
                <input type="hidden" name="tab" value="outbox_agent">
                <?php if ( '' !== $filter_status ) : ?>
                    <input type="hidden" name="outbox_status" value="<?php echo esc_attr( $filter_status ); ?>">
                <?php endif; ?>
                <input type="hidden" name="wa_view" value="<?php echo esc_attr( $wa_view ); ?>">

                <div class="sa-filter-inputs">
                    <div>
                        <label class="sa-field-label" for="sa_wa_q" style="display:block;font-size:12px;margin-bottom:4px;"><?php echo esc_html( self::t( 'بحث في الصادر والوارد (ID / wamid / الحالة / الخطأ)', 'Search Outbox & Inbox (ID / wamid / Status / Error)' ) ); ?></label>
                        <input id="sa_wa_q" type="search" name="wa_q" value="<?php echo esc_attr( $wa_q ); ?>" class="regular-text" placeholder="<?php echo esc_attr( self::t( 'ابحث بـ wamid أو #ID أو نوع الرسالة...', 'Search by wamid, #ID, status, or error...' ) ); ?>">
                    </div>
                    <div>
                        <label class="sa-field-label" for="sa_wa_from" style="display:block;font-size:12px;margin-bottom:4px;"><?php echo esc_html( self::t( 'من تاريخ', 'From Date' ) ); ?></label>
                        <input id="sa_wa_from" type="date" name="wa_from" value="<?php echo esc_attr( $wa_from ); ?>" style="width:100%;">
                    </div>
                    <div>
                        <label class="sa-field-label" for="sa_wa_to" style="display:block;font-size:12px;margin-bottom:4px;"><?php echo esc_html( self::t( 'إلى تاريخ', 'To Date' ) ); ?></label>
                        <input id="sa_wa_to" type="date" name="wa_to" value="<?php echo esc_attr( $wa_to ); ?>" style="width:100%;">
                    </div>
                    <div class="sa-btn-row">
                        <button type="submit" class="sa-btn sa-btn--primary"><?php echo esc_html( self::t( '🔍 تصفية', '🔍 Filter' ) ); ?></button>
                        <?php if ( '' !== $wa_q || '' !== $wa_from || '' !== $wa_to || '' !== $filter_status ) : ?>
                            <a class="sa-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' ) ); ?>"><?php echo esc_html( self::t( 'إعادة ضبط', 'Reset' ) ); ?></a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- View Switch Pills (Inbox alongside Outbox) -->
                <div class="sa-pill-row">
                    <?php
                    $view_labels = [
                        'all'       => self::t( 'الكل (الصادر + الوارد + القرارات)', 'All (Outbox + Inbox + Decisions)' ),
                        'outbox'    => self::t( '📬 الصادر فقط (Outbox)', '📬 Outbox Only' ),
                        'inbox'     => self::t( '📥 الوارد فقط (Inbox)', '📥 Inbox Only' ),
                        'decisions' => self::t( '🧠 قرارات الوكيل', '🧠 AI Agent Decisions' ),
                    ];
                    foreach ( $view_labels as $v_key => $v_lbl ) :
                        $v_args            = $base_args;
                        $v_args['wa_view'] = $v_key;
                        $v_url             = add_query_arg( $v_args, admin_url( 'admin.php' ) );
                        ?>
                        <a href="<?php echo esc_url( $v_url ); ?>" class="sa-pill <?php echo $wa_view === $v_key ? 'is-active' : ''; ?>">
                            <?php echo esc_html( $v_lbl ); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </form>

            <!-- Outbox Status Pills + Queue Trigger -->
            <div class="sa-card-head" style="border-bottom:none;margin-bottom:0;padding-bottom:0;">
                <div class="sa-pill-row">
                    <?php
                    $filters = [
                        ''                    => self::t( 'الكل', 'All' ),
                        'DRAFT_READY'         => self::t( 'المسودات الجاهزة (DRAFT_READY: ' . $cnt_drafts . ')', 'DRAFT_READY (' . $cnt_drafts . ')' ),
                        'QUEUED'              => self::t( 'قيد الانتظار (QUEUED: ' . $cnt_queued . ')', 'QUEUED (' . $cnt_queued . ')' ),
                        'UNCERTAIN'           => 'DELIVERY_UNKNOWN / UNCERTAIN (' . $cnt_uncertain . ')',
                        'PARTIAL_FAILED'      => 'PARTIAL_FAILED (' . $cnt_partial . ')',
                        'FAILED'              => 'FAILED (' . $cnt_failed . ')',
                        'SENT'                => 'SENT',
                        'SENT_VIA_PHONE_ECHO' => 'SENT_VIA_PHONE_ECHO',
                    ];
                    foreach ( $filters as $f_key => $f_label ) :
                        $f_args = $base_args;
                        if ( '' !== $f_key ) {
                            $f_args['outbox_status'] = $f_key;
                        } else {
                            unset( $f_args['outbox_status'] );
                        }
                        $f_url     = add_query_arg( $f_args, admin_url( 'admin.php' ) );
                        $is_active = ( $filter_status === $f_key );
                    ?>
                        <a href="<?php echo esc_url( $f_url ); ?>" class="sa-pill <?php echo $is_active ? 'is-active' : ''; ?>">
                            <?php echo esc_html( $f_label ); ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                    <input type="hidden" name="sa_outbox_action" value="run_retry_queue">
                    <button type="submit" class="sa-btn sa-btn--sm"><?php echo esc_html( self::t( '🔄 تشغيل معالجة الطابور (QUEUED/FAILED فقط)', '🔄 Process Retry Queue (QUEUED / FAILED only)' ) ); ?></button>
                </form>
            </div>
        </div>

        <?php if ( $show_outbox ) : ?>
        <!-- Outbox Section -->
        <div class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title"><?php echo esc_html( self::t( '📬 صندوق الردود الصادرة والمسودات (WhatsApp Outbox)', '📬 WhatsApp Outbox & Message Delivery' ) ); ?></h2>
                    <p class="sa-card-desc"><?php echo esc_html( self::t( 'إخفاء تلقائي لأرقام العملاء والبيانات الحساسة. الحالات غير المؤكدة (UNCERTAIN / DELIVERY_UNKNOWN) مقفلة تلقائياً ضد أي إعادة إرسال لتجنب التكرار.', 'Customer phone numbers and sensitive text are redacted. UNCERTAIN / DELIVERY_UNKNOWN records are locked against auto-retry to prevent duplicate messages.' ) ); ?></p>
                </div>
                <span class="sa-badge sa-badge--neutral"><?php echo count( $rows ); ?> <?php echo esc_html( self::t( 'سجل', 'rows' ) ); ?></span>
            </div>

            <?php if ( empty( $rows ) ) : ?>
                <p class="sa-help"><?php echo esc_html( self::t( 'لا توجد رسائل أو مسودات مطابقة لمعايير التصفية الحالية.', 'No Outbox records match your current filter criteria.' ) ); ?></p>
            <?php else : ?>
                <div class="sa-table-wrap">
                    <table class="sa-table sa-responsive-table">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th style="width:155px;"><?php echo esc_html( self::t( 'العميل / النافذة', 'Recipient / 24h Window' ) ); ?></th>
                                <th style="width:185px;"><?php echo esc_html( self::t( 'الحالة والمسار', 'Status & Delivery Path' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'الرد الجاهز (Output Guard) وبطاقات المنتجات', 'Reply Draft (Output Guard) & Product Cards' ) ); ?></th>
                                <th style="width:205px;"><?php echo esc_html( self::t( 'الإجراءات الآمنة', 'Safe Actions' ) ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $rows as $row ) :
                                $oid        = (int) ( $row['id'] ?? 0 );
                                $status     = (string) ( $row['status'] ?? '' );
                                $phone      = (string) ( $row['recipient_phone'] ?? '' );
                                $masked_ph  = self::mask_phone( $phone );
                                $mode       = (string) ( $row['delivery_mode'] ?? 'auto_api' );
                                $payload    = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
                                $payload    = is_array( $payload ) ? $payload : [];
                                $products   = is_array( $payload['products'] ?? null ) ? $payload['products'] : [];
                                $manual_txt = (string) ( $payload['manual_text'] ?? $row['reply_text'] ?? '' );
                                $in_window  = ( '' !== $phone && class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) ? SA_Meta_WhatsApp_Webhook::is_within_24h_window( $phone ) : false;
                                $err_safe   = ! empty( $row['last_error'] ) ? self::redact_sensitive_text( (string) $row['last_error'] ) : '';
                                $wamid      = (string) ( $row['outbound_wamid'] ?? '' );
                                $inb_msg_id = (string) ( $row['inbound_message_id'] ?? '' );
                                $created_at = (string) ( $row['created_at'] ?? '' );

                                $status_badge = 'sa-badge--neutral';
                                if ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_SENT, SA_WhatsApp_Outbox::STATUS_DELIVERED, SA_WhatsApp_Outbox::STATUS_READ ], true ) ) {
                                    $status_badge = 'sa-badge--success';
                                } elseif ( SA_WhatsApp_Outbox::STATUS_DRAFT_READY === $status || SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED === $status ) {
                                    $status_badge = 'sa-badge--warning';
                                } elseif ( SA_WhatsApp_Outbox::STATUS_FAILED === $status ) {
                                    $status_badge = 'sa-badge--danger';
                                } elseif ( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ) {
                                    $status_badge = 'sa-badge--purple';
                                } elseif ( SA_WhatsApp_Outbox::STATUS_QUEUED === $status || SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO === $status ) {
                                    $status_badge = 'sa-badge--primary';
                                }

                                $detail_json = wp_json_encode( [
                                    'title'      => self::t( 'تفاصيل الصادر #', 'Outbox Details #' ) . $oid,
                                    'id'         => '#' . $oid . ' (' . (string) ( $row['message_type'] ?? 'text' ) . ')',
                                    'direction'  => self::t( 'صادر (Outbox)', 'Outbound (Outbox)' ),
                                    'status'     => SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ? 'UNCERTAIN / DELIVERY_UNKNOWN' : $status,
                                    'phone'      => $masked_ph,
                                    'message_id' => $inb_msg_id ?: '—',
                                    'wamid'      => $wamid ?: '—',
                                    'path'       => $mode . ( ! empty( $row['graph_http_status'] ) ? ' | HTTP ' . (int) $row['graph_http_status'] : '' ),
                                    'created_at' => $created_at ?: '—',
                                    'error'      => $err_safe ?: self::t( 'لا يوجد خطأ', 'No error' ),
                                    'body'       => self::redact_sensitive_text( $manual_txt ),
                                ], JSON_UNESCAPED_UNICODE );
                            ?>
                                <tr>
                                    <td data-label="<?php echo esc_attr( self::t( 'المعرف', 'ID' ) ); ?>">
                                        <strong>#<?php echo esc_html( (string) $oid ); ?></strong><br>
                                        <span class="sa-badge sa-badge--neutral"><?php echo esc_html( (string) ( $row['message_type'] ?? 'text' ) ); ?></span>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'العميل / النافذة', 'Recipient / Window' ) ); ?>">
                                        <code dir="ltr"><?php echo esc_html( $masked_ph ); ?></code><br>
                                        <span class="sa-badge <?php echo $in_window ? 'sa-badge--success' : 'sa-badge--warning'; ?>" style="margin-top:4px;">
                                            <?php echo $in_window ? esc_html( self::t( '🟢 نافذة 24س نشطة', '🟢 24h Window Active' ) ) : esc_html( self::t( '⏱️ خارج 24س', '⏱️ Outside 24h' ) ); ?>
                                        </span>
                                        <div class="sa-help" style="margin-top:4px;"><?php echo esc_html( $created_at ); ?></div>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'الحالة والمسار', 'Status & Path' ) ); ?>">
                                        <span class="sa-badge <?php echo esc_attr( $status_badge ); ?>">
                                            <?php echo esc_html( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ? 'DELIVERY_UNKNOWN (UNCERTAIN)' : $status ); ?>
                                        </span>
                                        <div class="sa-help" style="margin-top:4px;"><?php echo esc_html( self::t( 'وضع:', 'Mode:' ) ); ?> <code><?php echo esc_html( $mode ); ?></code></div>
                                        <?php if ( '' !== $wamid ) : ?>
                                            <div class="sa-help" dir="ltr" style="word-break:break-all;">wamid: <code><?php echo esc_html( substr( $wamid, 0, 22 ) ); ?>…</code></div>
                                        <?php endif; ?>
                                        <?php
                                        $delivery_results = is_array( $payload['delivery_results'] ?? null ) ? $payload['delivery_results'] : [];
                                        if ( ! empty( $delivery_results ) ) :
                                            $dr_total = count( $delivery_results );
                                            $dr_sent  = 0;
                                            foreach ( $delivery_results as $dr_item ) {
                                                if ( 'sent' === (string) ( $dr_item['status'] ?? '' ) ) {
                                                    $dr_sent++;
                                                }
                                            }
                                        ?>
                                            <div class="sa-help" style="margin-top:4px;color:var(--sa-text);">
                                                <strong><?php echo esc_html( self::t( 'الرسائل:', 'Messages:' ) ); ?> <?php echo esc_html( $dr_sent . '/' . $dr_total ); ?></strong>
                                                <?php foreach ( $delivery_results as $dr_item ) :
                                                    $dr_idx = (int) ( $dr_item['index'] ?? 0 ) + 1;
                                                    $dr_st  = (string) ( $dr_item['status'] ?? '' );
                                                    $dr_wid = (string) ( $dr_item['wamid'] ?? '' );
                                                ?>
                                                    <div>#<?php echo esc_html( (string) $dr_idx ); ?> (<?php echo esc_html( (string) ( $dr_item['type'] ?? 'msg' ) ); ?>): <?php echo esc_html( $dr_st ); ?><?php if ( '' !== $dr_wid ) : ?> <code><?php echo esc_html( substr( $dr_wid, 0, 12 ) ); ?>…</code><?php endif; ?></div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>

                                        <?php if ( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ) :
                                            $um = is_array( $payload['uncertain_meta'] ?? null ) ? $payload['uncertain_meta'] : [];
                                        ?>
                                            <div class="sa-alert sa-alert--warning" style="margin:6px 0 0 0;padding:8px;font-size:11px;">
                                                <strong><?php echo esc_html( self::t( '🔒 مقفلة ضد الإعادة التلقائية لمنع التكرار', '🔒 Locked against auto-retry to prevent duplicates' ) ); ?></strong>
                                                <span><?php echo esc_html( self::t( 'محاولات:', 'Attempts:' ) ); ?> <?php echo esc_html( (string) ( $um['attempt_count'] ?? $row['attempt_count'] ?? 1 ) ); ?><?php if ( ! empty( $um['attempted_at'] ) ) : ?> | <?php echo esc_html( (string) $um['attempted_at'] ); ?><?php endif; ?></span>
                                            </div>
                                        <?php endif; ?>

                                        <?php if ( '' !== $err_safe ) : ?>
                                            <div style="font-size:11px;color:var(--sa-danger);margin-top:4px;word-break:break-word;"><?php echo esc_html( $err_safe ); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'نص الرد والمنتجات', 'Reply & Products' ) ); ?>">
                                        <div style="display:flex;flex-direction:column;gap:8px;">
                                            <textarea id="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>" readonly rows="3" style="width:100%;max-width:460px;font-size:12px;background:var(--sa-bg);"><?php echo esc_textarea( $manual_txt ); ?></textarea>
                                            <div class="sa-btn-row">
                                                <button type="button" class="sa-btn sa-btn--sm sa-copy-draft-btn" data-target="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>"><?php echo esc_html( self::t( '📋 نسخ للواتساب', '📋 Copy Reply' ) ); ?></button>
                                                <button type="button" class="sa-btn sa-btn--sm sa-open-detail-btn" data-detail="<?php echo esc_attr( (string) $detail_json ); ?>"><?php echo esc_html( self::t( '🔍 تفاصيل', '🔍 Details' ) ); ?></button>
                                            </div>
                                        </div>
                                        <?php if ( ! empty( $products ) ) : ?>
                                            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
                                                <?php foreach ( array_slice( $products, 0, 3 ) as $p ) :
                                                    $p_img   = (string) ( $p['image'] ?? '' );
                                                    $p_title = (string) ( $p['name'] ?? $p['title'] ?? '' );
                                                    $p_price = (string) ( $p['price_formatted'] ?? $p['price'] ?? '' );
                                                    $p_url   = (string) ( $p['url'] ?? '' );
                                                ?>
                                                    <div style="display:flex;align-items:center;gap:6px;border:1px solid var(--sa-border);border-radius:6px;padding:4px 8px;background:#fff;max-width:240px;">
                                                        <?php if ( '' !== $p_img ) : ?>
                                                            <img src="<?php echo esc_url( $p_img ); ?>" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:4px;">
                                                        <?php endif; ?>
                                                        <div style="font-size:11px;line-height:1.35;">
                                                            <strong><?php echo esc_html( $p_title ); ?></strong>
                                                            <?php if ( '' !== $p_price ) : ?><div><?php echo esc_html( $p_price ); ?></div><?php endif; ?>
                                                            <?php if ( '' !== $p_url ) : ?><a href="<?php echo esc_url( $p_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( self::t( 'عرض المنتج', 'View Product' ) ); ?></a><?php endif; ?>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'الإجراءات', 'Actions' ) ); ?>">
                                        <div class="sa-form-stack" style="gap:6px;">
                                            <?php if ( SA_WhatsApp_Outbox::STATUS_DRAFT_READY === $status ) : ?>
                                                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                    <input type="hidden" name="sa_outbox_action" value="send_now">
                                                    <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                    <button type="submit" class="sa-btn sa-btn--sm sa-btn--primary" style="width:100%;"><?php echo esc_html( self::t( '🚀 إرسال الآن عبر API', '🚀 Send via Cloud API' ) ); ?></button>
                                                </form>
                                            <?php elseif ( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ) : ?>
                                                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                    <input type="hidden" name="sa_outbox_action" value="confirm_uncertain_sent">
                                                    <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                    <button type="submit" class="sa-btn sa-btn--sm sa-btn--success" style="width:100%;"><?php echo esc_html( self::t( '✅ اعتماد كمرسلة (SENT)', '✅ Confirm as SENT' ) ); ?></button>
                                                </form>
                                            <?php elseif ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_FAILED, SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED, SA_WhatsApp_Outbox::STATUS_QUEUED ], true ) ) : ?>
                                                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                    <input type="hidden" name="sa_outbox_action" value="retry_now">
                                                    <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                    <button type="submit" class="sa-btn sa-btn--sm" style="width:100%;">
                                                        <?php
                                                        echo SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED === $status
                                                            ? esc_html( self::t( '🔁 استكمال البطاقات المتبقية', '🔁 Resume Remaining Cards' ) )
                                                            : esc_html( self::t( '🔁 إعادة المحاولة الآن', '🔁 Retry Now' ) );
                                                        ?>
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_DRAFT_READY, SA_WhatsApp_Outbox::STATUS_QUEUED, SA_WhatsApp_Outbox::STATUS_FAILED, SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED, SA_WhatsApp_Outbox::STATUS_UNCERTAIN ], true ) ) : ?>
                                                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                    <input type="hidden" name="sa_outbox_action" value="mark_closed">
                                                    <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                    <button type="submit" class="sa-btn sa-btn--sm sa-btn--danger-outline" style="width:100%;"><?php echo esc_html( self::t( '🛑 إغلاق / تم الرد يدوياً', '🛑 Close / Replied Manually' ) ); ?></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ( $show_inbox ) : ?>
        <!-- Inbox Section (Read-only Meta/Idempotency Log, zero unredacted sensitive payloads) -->
        <div class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title"><?php echo esc_html( self::t( '📥 سجل الرسائل الواردة (WhatsApp Inbox & Idempotency)', '📥 WhatsApp Inbox & Idempotency Log' ) ); ?></h2>
                    <p class="sa-card-desc"><?php echo esc_html( self::t( 'يعرض بيانات المعالجة ومنع التكرار لكل رسالة واردة (معرّف الرسالة، القناة، تجزئة المرسل المشفرة، وحالة التنفيذ) دون تخزين أو عرض نص المحادثات الحساسة.', 'Shows processing and deduplication metadata per inbound message (Message ID, channel, hashed sender, and status) without storing or exposing raw sensitive message text.' ) ); ?></p>
                </div>
                <span class="sa-badge sa-badge--neutral"><?php echo count( $inbox_rows ); ?> <?php echo esc_html( self::t( 'سجل', 'rows' ) ); ?></span>
            </div>

            <?php if ( empty( $inbox_rows ) ) : ?>
                <p class="sa-help"><?php echo esc_html( self::t( 'لا توجد رسائل واردة مسجلة مطابقة للتصفية الحالية.', 'No Inbox records match your current filter criteria.' ) ); ?></p>
            <?php else : ?>
                <div class="sa-table-wrap">
                    <table class="sa-table sa-responsive-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th><?php echo esc_html( self::t( 'المزود / القناة', 'Channel / Provider' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'معرّف الرسالة (Message ID)', 'Message ID' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'تجزئة المرسل (Hash)', 'Sender Hash' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'الحالة / HTTP', 'Status / HTTP' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'المحاولات والتفاصيل', 'Attempts & Error' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'التاريخ', 'Created At' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'عرض', 'Inspect' ) ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $inbox_rows as $inb ) :
                                $iid       = (int) ( $inb['id'] ?? 0 );
                                $prov      = (string) ( $inb['provider'] ?? 'generic' );
                                $msg_id    = (string) ( $inb['message_id'] ?? '' );
                                $shash     = (string) ( $inb['sender_hash'] ?? '' );
                                $istatus   = (string) ( $inb['status'] ?? '' );
                                $http_st   = (int) ( $inb['http_status'] ?? 0 );
                                $attempts  = (int) ( $inb['attempt_count'] ?? 1 );
                                $inb_err   = ! empty( $inb['last_error'] ) ? self::redact_sensitive_text( (string) $inb['last_error'] ) : '';
                                $icreated  = (string) ( $inb['created_at'] ?? '' );

                                $inb_badge = 'sa-badge--neutral';
                                if ( 'COMPLETED' === $istatus ) {
                                    $inb_badge = 'sa-badge--success';
                                } elseif ( 'FAILED' === $istatus ) {
                                    $inb_badge = 'sa-badge--danger';
                                } elseif ( 'PROCESSING' === $istatus || 'RETRYABLE' === $istatus ) {
                                    $inb_badge = 'sa-badge--warning';
                                }

                                $inb_detail_json = wp_json_encode( [
                                    'title'      => self::t( 'تفاصيل الوارد #', 'Inbox Details #' ) . $iid,
                                    'id'         => '#' . $iid,
                                    'direction'  => self::t( 'وارد (Inbox)', 'Inbound (Inbox)' ),
                                    'status'     => $istatus . ' (HTTP ' . $http_st . ')',
                                    'phone'      => '' !== $shash ? 'hash:' . substr( $shash, 0, 12 ) . '…' : '—',
                                    'message_id' => $msg_id ?: '—',
                                    'wamid'      => '—',
                                    'path'       => $prov . ' | ' . self::t( 'محاولات: ', 'attempts: ' ) . $attempts,
                                    'created_at' => $icreated ?: '—',
                                    'error'      => $inb_err ?: self::t( 'لا يوجد خطأ', 'No error' ),
                                    'body'       => self::t( 'سجل منع التكرار للوارد — لا يتم عرض محتوى المحادثات الحساسة للحفاظ على الخصوصية.', 'Inbound idempotency record — sensitive conversation text is not exposed for privacy.' ),
                                ], JSON_UNESCAPED_UNICODE );
                            ?>
                                <tr>
                                    <td data-label="#"><strong>#<?php echo (int) $iid; ?></strong></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'المزود', 'Channel' ) ); ?>"><code><?php echo esc_html( $prov ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'معرّف الرسالة', 'Message ID' ) ); ?>"><code dir="ltr"><?php echo esc_html( '' !== $msg_id ? substr( $msg_id, 0, 26 ) . ( strlen( $msg_id ) > 26 ? '…' : '' ) : '—' ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'تجزئة المرسل', 'Sender Hash' ) ); ?>"><code dir="ltr"><?php echo esc_html( '' !== $shash ? substr( $shash, 0, 12 ) . '…' : '—' ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'الحالة', 'Status' ) ); ?>">
                                        <span class="sa-badge <?php echo esc_attr( $inb_badge ); ?>"><?php echo esc_html( $istatus ); ?></span>
                                        <span class="sa-help" dir="ltr">HTTP <?php echo (int) $http_st; ?></span>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'المحاولات والخطأ', 'Attempts' ) ); ?>">
                                        <span><?php echo esc_html( self::t( 'محاولات:', 'Attempts:' ) ); ?> <strong><?php echo (int) $attempts; ?></strong></span>
                                        <?php if ( '' !== $inb_err ) : ?>
                                            <div style="font-size:11px;color:var(--sa-danger);"><?php echo esc_html( $inb_err ); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'التاريخ', 'Created At' ) ); ?>"><span class="sa-help"><?php echo esc_html( $icreated ); ?></span></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'عرض', 'Inspect' ) ); ?>">
                                        <button type="button" class="sa-btn sa-btn--sm sa-open-detail-btn" data-detail="<?php echo esc_attr( (string) $inb_detail_json ); ?>"><?php echo esc_html( self::t( '🔍 تفاصيل', '🔍 Details' ) ); ?></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ( $show_decisions ) : ?>
        <!-- Hybrid Agent Decisions Log -->
        <div class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title"><?php echo esc_html( self::t( '🧠 سجل قرارات نواة الوكيل الهجين (آخر 30 قراراً)', '🧠 AI Agent Status & Hybrid Decisions (Last 30)' ) ); ?></h2>
                    <p class="sa-card-desc"><?php echo esc_html( sprintf( self::t( 'تُخفى الأرقام والبريد تلقائياً عند العرض، وتُحذف السجلات القديمة تلقائياً بعد %d يوماً.', 'Phone numbers and emails are automatically redacted; older records expire automatically after %d days.' ), $retention_days ) ); ?></p>
                </div>
                <span class="sa-badge sa-badge--neutral"><?php echo count( $decisions ); ?> <?php echo esc_html( self::t( 'قرار', 'decisions' ) ); ?></span>
            </div>
            <?php if ( empty( $decisions ) ) : ?>
                <p class="sa-help"><?php echo esc_html( self::t( 'لم تُسجل قرارات للوكيل الهجين بعد.', 'No AI agent decisions recorded yet.' ) ); ?></p>
            <?php else : ?>
                <div class="sa-table-wrap">
                    <table class="sa-table sa-responsive-table">
                        <thead>
                            <tr>
                                <th>Trace</th>
                                <th><?php echo esc_html( self::t( 'النية (Intent)', 'Intent' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'الأداة (Tool)', 'Tool' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'المحرك', 'Engine' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'موافقة العميل', 'Approval' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'النتيجة / الزمن', 'Outcome / Latency' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'مقتطف الطلب (مُنقّح)', 'Request Excerpt (Redacted)' ) ); ?></th>
                                <th><?php echo esc_html( self::t( 'الوقت', 'Timestamp' ) ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $decisions as $d ) : ?>
                                <tr>
                                    <td data-label="Trace"><code style="font-size:11px;"><?php echo esc_html( substr( (string) ( $d['trace_id'] ?? '' ), 0, 14 ) ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'النية', 'Intent' ) ); ?>"><code><?php echo esc_html( (string) ( $d['intent'] ?? '' ) ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'الأداة', 'Tool' ) ); ?>"><code><?php echo esc_html( (string) ( $d['selected_tool'] ?? '' ) ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'المحرك', 'Engine' ) ); ?>">
                                        <?php echo esc_html( (string) ( $d['engine_used'] ?? '' ) ); ?>
                                        <?php if ( ! empty( $d['fallback_triggered'] ) ) : ?>
                                            <span class="sa-badge sa-badge--warning"><?php echo esc_html( self::t( 'احتياطي', 'Fallback' ) ); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?php echo esc_attr( self::t( 'موافقة العميل', 'Approval' ) ); ?>"><?php echo ! empty( $d['approval_required'] ) ? esc_html( self::t( '🔐 نعم', '🔐 Required' ) ) : '—'; ?></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'النتيجة / الزمن', 'Outcome / Latency' ) ); ?>"><?php echo esc_html( (string) ( $d['outcome'] ?? '' ) ); ?> (<?php echo esc_html( (string) ( $d['latency_ms'] ?? 0 ) ); ?>ms)</td>
                                    <td data-label="<?php echo esc_attr( self::t( 'مقتطف الطلب', 'Excerpt' ) ); ?>" style="max-width:260px;"><?php echo esc_html( self::redact_sensitive_text( (string) ( $d['request_excerpt'] ?? '' ) ) ); ?></td>
                                    <td data-label="<?php echo esc_attr( self::t( 'الوقت', 'Timestamp' ) ); ?>"><span class="sa-help"><?php echo esc_html( (string) ( $d['created_at'] ?? '' ) ); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Details Drawer / Modal (XSS-safe textContent populated by sa-admin.js) -->
        <div id="sa-detail-modal" class="sa-modal-backdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="sa-md-title">
            <div class="sa-modal-panel">
                <div class="sa-modal-head">
                    <h3 id="sa-md-title" style="margin:0;font-size:16px;"><?php echo esc_html( self::t( 'تفاصيل الرسالة', 'Message Details' ) ); ?></h3>
                    <button type="button" class="sa-btn sa-btn--sm sa-modal-close" aria-label="<?php echo esc_attr( self::t( 'إغلاق', 'Close' ) ); ?>"><?php echo esc_html( self::t( '✕ إغلاق', '✕ Close' ) ); ?></button>
                </div>
                <div class="sa-modal-body">
                    <div class="sa-test-kv-grid" style="margin-top:0;">
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'المعرّف', 'ID' ) ); ?></div><div class="sa-kv-v" id="sa-md-id">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'الاتجاه', 'Direction' ) ); ?></div><div class="sa-kv-v" id="sa-md-direction">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'الحالة', 'Status' ) ); ?></div><div class="sa-kv-v" id="sa-md-status">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'العميل (مخفي)', 'Recipient (Masked)' ) ); ?></div><div class="sa-kv-v" id="sa-md-phone" dir="ltr">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k">Message ID</div><div class="sa-kv-v" id="sa-md-msg-id" dir="ltr">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k">Outbound WAMID</div><div class="sa-kv-v" id="sa-md-wamid" dir="ltr">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'المسار / HTTP', 'Path / HTTP' ) ); ?></div><div class="sa-kv-v" id="sa-md-path" dir="ltr">—</div></div>
                        <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( self::t( 'التاريخ', 'Created At' ) ); ?></div><div class="sa-kv-v" id="sa-md-time" dir="ltr">—</div></div>
                    </div>
                    <div class="sa-kv-box">
                        <div class="sa-kv-k"><?php echo esc_html( self::t( 'ملخص الخطأ (منقّح)', 'Error Summary (Redacted)' ) ); ?></div>
                        <div class="sa-kv-v" id="sa-md-error">—</div>
                    </div>
                    <div>
                        <div class="sa-kv-k" style="margin-bottom:4px;"><?php echo esc_html( self::t( 'النص / التفاصيل المنقّحة', 'Redacted Body / Details' ) ); ?></div>
                        <pre id="sa-md-body" class="sa-modal-pre">—</pre>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
