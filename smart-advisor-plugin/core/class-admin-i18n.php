<?php
/**
 * Smart Advisor Admin Bilingual Support (Arabic Default + Full English for Meta App Review)
 *
 * Security & Persistence Guarantees:
 *  - Per-admin-user preference stored safely in wp_usermeta (`sa_admin_ui_lang`), never altering plugin options or DB schemas.
 *  - Dedicated PRG POST handler on `admin_init` protected by `manage_options` capability and WP Nonce verification.
 *  - Default language is always Arabic ('ar') when no preference is stored.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Admin_I18n {

    const USER_META_KEY = 'sa_admin_ui_lang';
    const NONCE_ACTION  = 'sa_switch_admin_lang';
    const NONCE_FIELD   = 'sa_switch_lang_nonce';

    public static function init() {
        if ( function_exists( 'add_action' ) ) {
            add_action( 'admin_init', [ __CLASS__, 'handle_switch_post' ], 5 );
        }
    }

    /**
     * Get current admin user's active UI language ('ar' default or 'en').
     *
     * @return string 'ar'|'en'
     */
    public static function get_lang() {
        if ( function_exists( 'get_current_user_id' ) && function_exists( 'get_user_meta' ) ) {
            $uid = (int) get_current_user_id();
            if ( $uid > 0 ) {
                $saved = get_user_meta( $uid, self::USER_META_KEY, true );
                if ( 'en' === $saved ) {
                    return 'en';
                }
            }
        }
        return 'ar';
    }

    public static function is_en() {
        return 'en' === self::get_lang();
    }

    public static function dir() {
        return self::is_en() ? 'ltr' : 'rtl';
    }

    /**
     * Return Arabic (default) or English string based on current admin user's preference.
     *
     * @param string $ar
     * @param string $en
     * @return string
     */
    public static function t( $ar, $en ) {
        return self::is_en() ? (string) $en : (string) $ar;
    }

    /**
     * Handle language switch POST cleanly via PRG without modifying any plugin settings or DB records.
     */
    public static function handle_switch_post() {
        if ( ! function_exists( 'is_admin' ) || ! is_admin() ) {
            return;
        }
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
        if ( 'POST' !== $method || empty( $_POST['sa_switch_lang_action'] ) ) {
            return;
        }

        check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

        $raw_lang    = isset( $_POST['sa_target_lang'] ) ? sanitize_key( (string) wp_unslash( $_POST['sa_target_lang'] ) ) : 'ar';
        $target_lang = in_array( $raw_lang, [ 'ar', 'en' ], true ) ? $raw_lang : 'ar';

        $uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( $uid > 0 && function_exists( 'update_user_meta' ) ) {
            update_user_meta( $uid, self::USER_META_KEY, $target_lang );
        }

        $allowed_pages = [ 'smart-advisor', 'sa-whatsapp', 'sa-customer-service', 'smart-advisor-diagnostics', 'sa-search-products', 'sa-category-response-templates', 'sa-question-templates' ];
        $page          = isset( $_POST['sa_return_page'] ) ? sanitize_key( (string) wp_unslash( $_POST['sa_return_page'] ) ) : '';
        if ( ! in_array( $page, $allowed_pages, true ) ) {
            $page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : 'sa-whatsapp';
        }
        if ( ! in_array( $page, $allowed_pages, true ) ) {
            $page = 'sa-whatsapp';
        }

        $args = [ 'page' => $page ];

        $tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : '';
        if ( in_array( $tab, [ 'settings', 'outbox_agent', 'automate_dashboard' ], true ) ) {
            $args['tab'] = $tab;
        }
        if ( ! empty( $_GET['outbox_status'] ) ) {
            $args['outbox_status'] = strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) );
        }
        if ( ! empty( $_GET['wa_view'] ) ) {
            $wa_view = sanitize_key( (string) wp_unslash( $_GET['wa_view'] ) );
            if ( in_array( $wa_view, [ 'all', 'outbox', 'inbox', 'decisions' ], true ) && 'all' !== $wa_view ) {
                $args['wa_view'] = $wa_view;
            }
        }
        if ( ! empty( $_GET['wa_q'] ) ) {
            $args['wa_q'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_q'] ) );
        }
        if ( ! empty( $_GET['wa_from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) wp_unslash( $_GET['wa_from'] ) ) ) {
            $args['wa_from'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_from'] ) );
        }
        if ( ! empty( $_GET['wa_to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) wp_unslash( $_GET['wa_to'] ) ) ) {
            $args['wa_to'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_to'] ) );
        }
        if ( ! empty( $_GET['outcome'] ) ) {
            $outcome = strtolower( sanitize_key( (string) wp_unslash( $_GET['outcome'] ) ) );
            if ( in_array( $outcome, [ 'failure', 'unknown', 'success' ], true ) ) {
                $args['outcome'] = $outcome;
            }
        }

        $redirect_url = add_query_arg( $args, admin_url( 'admin.php' ) );
        if ( function_exists( 'wp_safe_redirect' ) ) {
            wp_safe_redirect( $redirect_url );
            exit;
        }
    }

    /**
     * Render the compact العربية / English segmented language switcher (safe standalone POST form).
     *
     * @param string $return_page Current Smart Advisor admin page slug
     */
    public static function render_switcher( $return_page = 'sa-whatsapp' ) {
        $lang        = self::get_lang();
        $return_page = sanitize_key( (string) $return_page );
        $action_url  = '';
        if ( function_exists( 'admin_url' ) ) {
            $args = [ 'page' => $return_page ];
            if ( ! empty( $_GET['tab'] ) ) {
                $args['tab'] = sanitize_key( (string) wp_unslash( $_GET['tab'] ) );
            }
            if ( ! empty( $_GET['outbox_status'] ) ) {
                $args['outbox_status'] = strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) );
            }
            if ( ! empty( $_GET['wa_view'] ) ) {
                $args['wa_view'] = sanitize_key( (string) wp_unslash( $_GET['wa_view'] ) );
            }
            if ( ! empty( $_GET['wa_q'] ) ) {
                $args['wa_q'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_q'] ) );
            }
            if ( ! empty( $_GET['wa_from'] ) ) {
                $args['wa_from'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_from'] ) );
            }
            if ( ! empty( $_GET['wa_to'] ) ) {
                $args['wa_to'] = sanitize_text_field( (string) wp_unslash( $_GET['wa_to'] ) );
            }
            if ( ! empty( $_GET['outcome'] ) ) {
                $args['outcome'] = strtolower( sanitize_key( (string) wp_unslash( $_GET['outcome'] ) ) );
            }
            $action_url = add_query_arg( $args, admin_url( 'admin.php' ) );
        }
        ?>
        <form method="post" action="<?php echo esc_url( $action_url ); ?>" class="sa-lang-switch" role="group" aria-label="<?php echo esc_attr( self::t( 'تبديل لغة الواجهة', 'Switch UI Language' ) ); ?>">
            <?php if ( function_exists( 'wp_nonce_field' ) ) { wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); } ?>
            <input type="hidden" name="sa_switch_lang_action" value="1">
            <input type="hidden" name="sa_return_page" value="<?php echo esc_attr( $return_page ); ?>">
            <button type="submit" name="sa_target_lang" value="ar" class="sa-lang-btn <?php echo 'ar' === $lang ? 'is-active' : ''; ?>" aria-pressed="<?php echo 'ar' === $lang ? 'true' : 'false'; ?>">
                العربية
            </button>
            <button type="submit" name="sa_target_lang" value="en" class="sa-lang-btn <?php echo 'en' === $lang ? 'is-active' : ''; ?>" aria-pressed="<?php echo 'en' === $lang ? 'true' : 'false'; ?>">
                English
            </button>
        </form>
        <?php
    }

    /**
     * Localized strings passed safely to sa-admin.js via wp_localize_script().
     *
     * @return array<string,string>
     */
    public static function get_js_strings() {
        return [
            'lang'                => self::get_lang(),
            'locale'              => self::is_en() ? 'en-US' : 'ar-EG',
            'copied'              => self::t( '✅ تم النسخ', '✅ Copied' ),
            'show'                => self::t( 'إظهار', 'Show' ),
            'hide'                => self::t( 'إخفاء', 'Hide' ),
            'crypto_unsupported'  => self::t( 'المتصفح لا يدعم التوليد العشوائي الآمن.', 'Your browser does not support secure random generation (Web Crypto).' ),
            'verify_enter_first'  => self::t( 'أدخل أو ولّد الرمز أولاً. الرمز المحفوظ لا يُعرض تلقائياً.', 'Enter or generate a Verify Token first. Stored tokens are never exposed in HTML.' ),
            'secret_placeholder'  => self::t( 'أدخل القيمة الجديدة ثم اضغط حفظ الإعدادات...', 'Enter new value and click Save Settings...' ),
            'meta_testing'        => self::t( '⏳ جارٍ اختبار الاتصال بـ Meta Graph API (قراءة فقط)...', '⏳ Testing Meta Graph API connection (read-only)...' ),
            'meta_ok_fallback'    => self::t( 'تم الاتصال بنجاح', 'Connected successfully' ),
            'meta_err_fallback'   => self::t( 'فشل الاتصال', 'Connection failed' ),
            'server_err'          => self::t( 'تعذر الاتصال بالخادم', 'Unable to reach server' ),
            'ai_testing'          => self::t( '⏳ جارٍ الاختبار...', '⏳ Testing...' ),
            'ai_ok_fallback'      => self::t( 'يعمل', 'Working' ),
            'ai_err_fallback'     => self::t( 'خطأ', 'Error' ),
            'network_err'         => self::t( 'خطأ شبكة', 'Network error' ),
            'cs_empty_q'          => self::t( 'اكتب سؤالاً للاختبار أولاً.', 'Please enter a test message first.' ),
            'cs_testing'          => self::t( '⏳ جارٍ الاختبار الداخلي الآمن...', '⏳ Running safe internal preview...' ),
            'cs_test_failed'      => self::t( 'تعذر الاختبار', 'Test failed' ),
            'cs_done_prefix'      => self::t( '✅ اكتمل الاختبار (المسار: ', '✅ Preview complete (path: ' ),
            'cs_done_suffix'      => ')',
            'modal_default_title'       => self::t( 'تفاصيل الرسالة', 'Message Details' ),
            'es_missing_cfg'            => self::t( 'يرجى حفظ Meta App ID وEmbedded Signup Config ID قبل بدء الربط.', 'Please save Meta App ID and Embedded Signup Config ID before launching signup.' ),
            'es_loading_sdk'            => self::t( '⏳ جارٍ تحميل Meta Facebook SDK الآمن...', '⏳ Loading official Meta Facebook SDK...' ),
            'es_sdk_failed'             => self::t( 'تعذر تحميل Facebook SDK من connect.facebook.net.', 'Failed to load Facebook SDK from connect.facebook.net.' ),
            'es_popup_open'             => self::t( '🔐 نافذة Meta مفتوحة — أكمل خطوات ربط WhatsApp Business App...', '🔐 Meta popup opened — complete WhatsApp Business App onboarding...' ),
            'es_cancelled'              => self::t( 'تم إلغاء عملية الربط من نافذة Meta.', 'Embedded Signup was cancelled.' ),
            'es_exchanging'             => self::t( '⏳ تم استلام رمز التفويض؛ جارٍ التبادل الآمن على الخادم والتشفير (AES-256-GCM)...', '⏳ Authorization code received; completing secure server-side exchange & AES-256-GCM encryption...' ),
            'es_connected_reload'       => self::t( '✅ تم الربط بالتعايش بنجاح! جارٍ تحديث حالة اللوحة...', '✅ Coexistence connected successfully! Refreshing dashboard status...' ),
            'es_exchange_failed'        => self::t( 'فشل إتمام تبادل الرمز أو الربط مع Meta.', 'Failed completing Meta OAuth exchange or onboarding.' ),
            'es_syncing'                => self::t( '⏳ جارٍ إرسال طلب المزامنة إلى Meta...', '⏳ Submitting Coexistence sync request...' ),
            'es_https_required'         => self::t( 'يتطلب Meta Facebook SDK فتح لوحة التحكم عبر رابط HTTPS لتشغيل نافذة الربط.', 'Meta Facebook SDK requires HTTPS on WordPress admin to open Embedded Signup.' ),
            'es_save_first'             => self::t( 'لقد عدّلت Meta App ID أو Config ID — اضغط «حفظ إعدادات الواتساب» بالأسفل أولاً ثم اضغط زر الربط.', 'You edited Meta App ID or Config ID — save WhatsApp settings below first, then click Connect.' ),
            'ci_saving'                 => self::t( '⏳ جارٍ حفظ التعليمات المخصصة...', '⏳ Saving custom instructions...' ),
            'ci_saved'                  => self::t( '✅ تم حفظ التعليمات المخصصة وتطبيقها على المساعد.', '✅ Custom instructions saved and applied.' ),
            'ci_save_failed'            => self::t( 'تعذر حفظ التعليمات المخصصة.', 'Failed to save custom instructions.' ),
            'ci_reset_applied'          => self::t( 'تمت استعادة القالب الافتراضي. اضغط «حفظ التغييرات» لتأكيد الحفظ.', 'Default store template loaded. Click "Save changes" to apply.' ),
            'ci_file_loaded'            => self::t( 'تم تحميل محتوى الملف. راجعه ثم اضغط «حفظ التغييرات».', 'File content loaded. Review and click "Save changes".' ),
            'ci_file_invalid_type'      => self::t( 'يرجى اختيار ملف نصي فقط (.txt أو .md).', 'Please select a plain text file (.txt or .md).' ),
            'ci_file_too_large'         => self::t( 'حجم الملف كبير جداً (الحد الأقصى 64 كيلوبايت).', 'File is too large (max 64 KB).' ),
            'ci_file_truncated'         => self::t( 'تم اقتطاع النص عند الحد الأقصى المسموح (4000 حرف). راجعه ثم احفظ.', 'Text was trimmed to the 4000-character limit. Review before saving.' ),
        ];
    }
}
