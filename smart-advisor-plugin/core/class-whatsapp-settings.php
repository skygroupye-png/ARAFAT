<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'SA_Meta_Secret_Vault' ) && is_readable( __DIR__ . '/class-meta-secret-vault.php' ) ) {
    require_once __DIR__ . '/class-meta-secret-vault.php';
}
if ( ! class_exists( 'SA_Meta_Embedded_Signup' ) && is_readable( dirname( __DIR__ ) . '/services/class-meta-embedded-signup.php' ) ) {
    require_once dirname( __DIR__ ) . '/services/class-meta-embedded-signup.php';
}

class SA_WhatsApp_Settings {
    const OPTION                     = 'sa_whatsapp_config';
    const SECRETS_OPTION             = 'sa_whatsapp_meta_secrets';
    const ACCOUNT_VAULT_OPTION       = 'sa_whatsapp_account_vault';
    const VERIFY_TOKEN_MIGRATION_OPTION = 'sa_meta_verify_token_migrated_v1';
    const DEFAULT_META_GRAPH_VERSION = 'v23.0';

    private static function t( $ar, $en ) {
        if ( ! class_exists( 'SA_Admin_I18n' ) && is_readable( __DIR__ . '/class-admin-i18n.php' ) ) {
            require_once __DIR__ . '/class-admin-i18n.php';
        }
        return class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::t( $ar, $en ) : (string) $ar;
    }

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 45 );
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
        add_action( 'init', [ __CLASS__, 'migrate_legacy_verify_token' ], 1 );
        add_action( 'wp_ajax_sa_test_meta_connection', [ __CLASS__, 'ajax_test_meta_connection' ] );
        add_filter( 'option_page_capability_sa_whatsapp_group', [ __CLASS__, 'required_capability' ] );
    }

    public static function required_capability() {
        return 'manage_options';
    }

    public static function defaults() {
        return [
            'enabled'        => 1,
            'integration_enabled' => 1,
            'memory_sync_enabled' => 1,
            'knowledge_enabled' => 1,
            'bot_name'       => 'مساعد المتجر',
            'memory_minutes' => 15,
            'reply_mode'     => 'single_link',
            'whatsapp_number'            => '',
            'strict_sender_phone'        => 0,
            'inbox_retention_days'       => 14,
            'meta_webhook_enabled'       => 1,
            'meta_delivery_mode'         => 'auto_api',
            'hybrid_day_start'           => '09:00',
            'hybrid_day_end'             => '21:00',
            'meta_send_product_cards'       => 1,
            'meta_phone_echo_pause_enabled' => 1,
            'meta_phone_echo_cooldown_min'  => 15,
            'meta_phone_number_id'          => '',
            'meta_app_id'                   => '',
            'meta_config_id'                => '',
            'meta_onboarding_mode'          => 'none',
            'meta_coexistence_status'       => 'not_connected',
            'meta_coexistence_onboarded_at' => 0,
            'meta_last_mobile_activity_at'  => 0,
            'meta_graph_version'            => self::DEFAULT_META_GRAPH_VERSION,
            'agent_core_enabled'            => 1,
            'link_request_message'  => 'لربط حسابك بالواتساب، أرسل رقم جوالك المسجل في المتجر (مثال: 777123456).

🔒 يُستخدم فقط لإنشاء رابط دخول مؤقت لمدة 10 دقائق.',
            'magic_link_msg'        => "✅ رابط الدخول إلى حسابك:\n\n{link}\n\n⏱️ صالح 10 دقائق ويُستخدم مرة واحدة.",
            'skills'         => [ 'greeting' => 1, 'product_search' => 1, 'offers' => 1 ],
            'max_history'    => 4,
            'reply_templates' => [
                'welcome' => "أهلاً بك! أنا {bot_name} من {store_name} 🌹",
                'products_intro' => 'وجدت لك هذه المنتجات:',
                'products_outro' => 'هل تريد تفاصيل أكثر أو مقارنة المنتجات؟',
                'no_products' => 'لم أجد منتجات مطابقة لطلبك حالياً. جرّب تغيير كلمات البحث أو أخبرني بما تبحث عنه.',
                'offers_intro' => 'هذه بعض العروض المتاحة حالياً:',
                'no_offers' => 'لا توجد منتجات عليها عروض ومتاحة للشراء حالياً.',
                'ask_clarification' => 'هل يمكنك توضيح طلبك أكثر حتى أساعدك بشكل أدق؟',
                'search_disabled' => 'البحث عن المنتجات غير متاح حالياً. يمكنك التواصل مع فريق المتجر للمساعدة.',
                'offers_disabled' => 'خدمة العروض والخصومات غير متاحة حالياً.',
                'service_error' => 'عذراً، أواجه مشكلة مؤقتة في الخدمة. حاول مرة أخرى بعد قليل.',
                'registration_success' => "✅ تم إنشاء حسابك بنجاح!\n\n🔐 لتفعيل الحساب وتعيين كلمة المرور، اضغط هنا:\n\n{link}\n\n⏱️ الرابط صالح 24 ساعة.",
                'registration_exists' => "ℹ️ هذا الرقم مسجل مسبقاً.\n\nللدخول، استخدم: اربط حسابي {phone}",
                'registration_error' => '❌ تعذر إنشاء الحساب: {error}',
                'login_link_intro' => '🔗 جاري ربط رقمك {phone} بحسابك...',
                'new_account_intro' => '🆕 جاري تسجيل حساب جديد على رقمك {phone}...',
                'link_request' => "لربط حسابك بالواتساب، أرسل رقم جوالك المسجل في المتجر (مثال: 777123456).\n\n🔒 يُستخدم فقط لإنشاء رابط دخول مؤقت لمدة 10 دقائق.",
                'magic_link' => "✅ رابط الدخول إلى حسابك:\n\n{link}\n\n⏱️ صالح 10 دقائق ويُستخدم مرة واحدة.",
            ],
        ];
    }

    public static function get_config() {
        $saved = get_option( self::OPTION, [] );
        $config = wp_parse_args( is_array($saved) ? $saved : [], self::defaults() );
        if ( isset($saved['skills']) && is_array($saved['skills']) ) {
            $config['skills'] = wp_parse_args( $saved['skills'], self::defaults()['skills'] );
        }
        // Conversational templates are intentionally not loaded: AutoMate AI owns wording.
        $config['reply_templates'] = self::defaults()['reply_templates'];
        // Secrets and encrypted account identifiers must never be attached to plaintext get_config().
        unset(
            $config['meta_access_token'],
            $config['meta_app_secret'],
            $config['meta_verify_token'],
            $config['meta_waba_id'],
            $config['meta_business_id'],
            $config['clear_meta_access_token'],
            $config['clear_meta_app_secret'],
            $config['clear_meta_verify_token']
        );
        return $config;
    }

    public static function menu() {
        $label = self::t( 'إعدادات الواتساب', 'WhatsApp Settings' );
        add_submenu_page( 'smart-advisor', $label, $label, 'manage_options', 'sa-whatsapp', [ __CLASS__, 'render' ] );
    }

    public static function register() {
        register_setting( 'sa_whatsapp_group', self::OPTION, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
    }

    public static function has_wp_config_constant( $const_name ) {
        return defined( $const_name ) && '' !== trim( (string) constant( $const_name ) );
    }

    /**
     * Derive a 256-bit encryption key deterministically from WordPress cryptographic keys/salts using HKDF-SHA256.
     *
     * @return string|WP_Error 32-byte binary key
     */
    private static function derive_meta_crypto_key() {
        $parts        = [];
        $placeholders = [ 'put your unique phrase here', 'changeme', 'replace-me' ];
        $wp_consts    = [
            'AUTH_KEY',
            'SECURE_AUTH_KEY',
            'LOGGED_IN_KEY',
            'NONCE_KEY',
            'AUTH_SALT',
            'SECURE_AUTH_SALT',
            'LOGGED_IN_SALT',
            'NONCE_SALT',
        ];
        foreach ( $wp_consts as $const ) {
            if ( defined( $const ) ) {
                $val = (string) constant( $const );
                if ( '' !== trim( $val ) && ! in_array( strtolower( trim( $val ) ), $placeholders, true ) ) {
                    $parts[] = $const . '=' . $val;
                }
            }
        }
        if ( empty( $parts ) && function_exists( 'wp_salt' ) ) {
            $s1 = (string) wp_salt( 'auth' );
            $s2 = (string) wp_salt( 'secure_auth' );
            if ( '' !== trim( $s1 ) ) {
                $parts[] = 'wp_salt_auth=' . $s1;
            }
            if ( '' !== trim( $s2 ) ) {
                $parts[] = 'wp_salt_secure=' . $s2;
            }
        }
        if ( empty( $parts ) ) {
            return new WP_Error( 'sa_meta_missing_master_key', 'لا تتوفر مفاتيح WordPress (AUTH_KEY / salts) اللازمة لاشتقاق مفتاح التشفير.' );
        }

        $ikm  = implode( '|', $parts );
        $salt = 'sa_whatsapp_meta_secrets_salt_v1';
        $info = 'smart-advisor:meta-wa-secrets:aes-256-gcm:v1';

        if ( function_exists( 'hash_hkdf' ) ) {
            $derived = hash_hkdf( 'sha256', $ikm, 32, $info, $salt );
            if ( is_string( $derived ) && 32 === strlen( $derived ) ) {
                return $derived;
            }
        }

        // Pure-PHP RFC 5869 HKDF-SHA256 fallback (no extra extensions required).
        $prk = hash_hmac( 'sha256', $ikm, $salt, true );
        $t1  = hash_hmac( 'sha256', $info . "\x01", $prk, true );
        return substr( $t1, 0, 32 );
    }

    /**
     * Check whether authenticated AES-256-GCM encryption is supported on this PHP runtime.
     */
    public static function is_aes_256_gcm_supported() {
        return SA_Meta_Secret_Vault::is_aes_256_gcm_supported();
    }

    /**
     * Encrypt a Meta secret or account identifier with AES-256-GCM and AAD bound to the field name.
     *
     * @param string $plaintext
     * @param string $field_key 'access_token'|'app_secret'|'verify_token'|'phone_number_id'|'waba_id'|'business_id'
     * @return array|WP_Error
     */
    public static function encrypt_meta_secret( $plaintext, $field_key ) {
        return SA_Meta_Secret_Vault::encrypt( $plaintext, $field_key );
    }

    /**
     * Decrypt a stored Meta secret or account envelope and verify authentication tag + AAD.
     *
     * @param mixed  $envelope
     * @param string $field_key
     * @return string|WP_Error
     */
    public static function decrypt_meta_secret( $envelope, $field_key ) {
        return SA_Meta_Secret_Vault::decrypt( $envelope, $field_key );
    }

    private static function get_stored_meta_secrets() {
        return SA_Meta_Secret_Vault::get_stored_secrets();
    }

    private static function save_stored_meta_secrets( array $secrets ) {
        return SA_Meta_Secret_Vault::save_stored_secrets( $secrets );
    }

    /**
     * One-time migration of the effective legacy Verify Token from wp-config.php
     * into encrypted database storage. After successful migration, the database
     * is the sole source for Verify Token; the legacy constant is ignored.
     *
     * This preserves the currently active token during the transition and allows
     * administrators to rotate or clear it from the settings screen afterwards.
     */
    public static function migrate_legacy_verify_token() {
        if ( get_option( self::VERIFY_TOKEN_MIGRATION_OPTION, false ) ) {
            return true;
        }

        $secrets = self::get_stored_meta_secrets();
        if ( self::has_wp_config_constant( 'SA_META_WA_VERIFY_TOKEN' ) ) {
            $legacy_value = trim( (string) constant( 'SA_META_WA_VERIFY_TOKEN' ) );
            // A previous request may have completed the encrypted write but failed
            // to persist the migration marker. Detect that case without rotating
            // the ciphertext on every subsequent request.
            if ( isset( $secrets['verify_token'] ) && is_array( $secrets['verify_token'] ) ) {
                $existing_plain = self::decrypt_meta_secret( $secrets['verify_token'], 'verify_token' );
                if ( is_string( $existing_plain ) && hash_equals( $legacy_value, $existing_plain ) ) {
                    update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
                    return true;
                }
            }
            $encrypted   = self::encrypt_meta_secret( $legacy_value, 'verify_token' );
            if ( is_wp_error( $encrypted ) ) {
                return false;
            }
            // Preserve the credential that was active before this upgrade.
            $secrets['verify_token'] = $encrypted;
            if ( ! self::save_stored_meta_secrets( $secrets ) ) {
                return false;
            }
            $check = self::decrypt_meta_secret( $encrypted, 'verify_token' );
            if ( ! is_string( $check ) || ! hash_equals( $legacy_value, $check ) ) {
                return false;
            }
            update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
            return true;
        }

        // If a database token already exists, mark the source transition complete.
        if ( isset( $secrets['verify_token'] ) && is_array( $secrets['verify_token'] ) ) {
            $check = self::decrypt_meta_secret( $secrets['verify_token'], 'verify_token' );
            if ( is_string( $check ) && '' !== $check ) {
                update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
                return true;
            }
        }

        // Do not mark complete when nothing is configured; a constant may be
        // added later and should still be eligible for one-time migration.
        return false;
    }

    /**
     * Resolve a single Meta WhatsApp setting. Verify Token uses encrypted DB
     * storage after one-time migration; other credentials retain wp-config priority.
     * NOTE: Internal server-side use only; never pass secret values into HTML/REST/logs.
     *
     * @param string $field 'phone_number_id'|'graph_version'|'access_token'|'app_secret'|'verify_token'
     * @return array{value:string,configured:bool,source:string,source_label:string,db_saved:bool,decrypt_error:bool}
     */
    public static function resolve_meta_credential( $field ) {
        $field      = sanitize_key( (string) $field );
        $const_map  = SA_Meta_Secret_Vault::get_constant_map();
        $const_name = $const_map[ $field ] ?? '';

        $raw_cfg       = get_option( self::OPTION, [] );
        $raw_cfg       = is_array( $raw_cfg ) ? $raw_cfg : [];
        $raw_secrets   = self::get_stored_meta_secrets();
        $raw_acc_vault = SA_Meta_Secret_Vault::get_stored_account_vault();

        $db_saved = false;
        if ( in_array( $field, SA_Meta_Secret_Vault::ACCOUNT_FIELDS, true ) ) {
            $vault_has = isset( $raw_acc_vault[ $field ] ) && is_array( $raw_acc_vault[ $field ] );
            $cfg_has   = ( 'phone_number_id' === $field ) && '' !== trim( (string) ( $raw_cfg['meta_phone_number_id'] ?? '' ) );
            $db_saved  = $vault_has || $cfg_has;
        } elseif ( 'app_id' === $field ) {
            $db_saved = '' !== trim( (string) ( $raw_cfg['meta_app_id'] ?? '' ) );
        } elseif ( 'config_id' === $field ) {
            $db_saved = '' !== trim( (string) ( $raw_cfg['meta_config_id'] ?? '' ) );
        } elseif ( 'graph_version' === $field ) {
            $db_saved = '' !== trim( (string) ( $raw_cfg['meta_graph_version'] ?? '' ) );
        } elseif ( in_array( $field, SA_Meta_Secret_Vault::SECRET_FIELDS, true ) ) {
            $db_saved = isset( $raw_secrets[ $field ] ) && is_array( $raw_secrets[ $field ] );
        }

        if ( 'verify_token' === $field ) {
            self::migrate_legacy_verify_token();
            $raw_secrets = self::get_stored_meta_secrets();
            $db_saved    = isset( $raw_secrets['verify_token'] ) && is_array( $raw_secrets['verify_token'] );
        }

        // Verify Token is settings-managed after migration; all other credentials keep wp-config.php priority.
        if ( 'verify_token' !== $field && '' !== $const_name && self::has_wp_config_constant( $const_name ) ) {
            return [
                'value'         => trim( (string) constant( $const_name ) ),
                'configured'    => true,
                'source'        => 'wp-config',
                'source_label'  => 'wp-config.php',
                'db_saved'      => $db_saved,
                'decrypt_error' => false,
            ];
        }

        // Encrypted account identifiers (phone_number_id, waba_id, business_id) via AES-256-GCM SecretVault.
        if ( in_array( $field, SA_Meta_Secret_Vault::ACCOUNT_FIELDS, true ) ) {
            if ( isset( $raw_acc_vault[ $field ] ) && is_array( $raw_acc_vault[ $field ] ) ) {
                $plain_acc = self::decrypt_meta_secret( $raw_acc_vault[ $field ], $field );
                if ( is_string( $plain_acc ) && '' !== $plain_acc ) {
                    return [
                        'value'         => $plain_acc,
                        'configured'    => true,
                        'source'        => 'database',
                        'source_label'  => self::t( 'قاعدة البيانات', 'Database' ),
                        'db_saved'      => true,
                        'decrypt_error' => false,
                    ];
                }
                return [
                    'value'         => '',
                    'configured'    => false,
                    'source'        => 'database',
                    'source_label'  => self::t( 'قاعدة البيانات (تعذر فك التشفير)', 'Database (Decryption Failed)' ),
                    'db_saved'      => true,
                    'decrypt_error' => true,
                ];
            }
            if ( 'phone_number_id' === $field ) {
                $legacy_pid = trim( (string) ( $raw_cfg['meta_phone_number_id'] ?? '' ) );
                if ( '' !== $legacy_pid ) {
                    return [
                        'value'         => $legacy_pid,
                        'configured'    => true,
                        'source'        => 'database',
                        'source_label'  => self::t( 'قاعدة البيانات', 'Database' ),
                        'db_saved'      => true,
                        'decrypt_error' => false,
                    ];
                }
            }
            return [
                'value'         => '',
                'configured'    => false,
                'source'        => 'none',
                'source_label'  => self::t( 'غير مضبوط', 'Not Configured' ),
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        if ( in_array( $field, [ 'app_id', 'config_id' ], true ) ) {
            $opt_key = 'meta_' . $field;
            $val     = trim( (string) ( $raw_cfg[ $opt_key ] ?? '' ) );
            if ( '' !== $val ) {
                return [
                    'value'         => $val,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => self::t( 'قاعدة البيانات', 'Database' ),
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => '',
                'configured'    => false,
                'source'        => 'none',
                'source_label'  => self::t( 'غير مضبوط', 'Not Configured' ),
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        if ( 'graph_version' === $field ) {
            $ver = trim( (string) ( $raw_cfg['meta_graph_version'] ?? '' ) );
            if ( '' !== $ver && preg_match( '/^v[0-9]+\.[0-9]+$/', $ver ) ) {
                return [
                    'value'         => $ver,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => self::t( 'قاعدة البيانات', 'Database' ),
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => self::DEFAULT_META_GRAPH_VERSION,
                'configured'    => true,
                'source'        => 'default',
                'source_label'  => self::t( 'الافتراضي (' . self::DEFAULT_META_GRAPH_VERSION . ')', 'Default (' . self::DEFAULT_META_GRAPH_VERSION . ')' ),
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        if ( in_array( $field, [ 'access_token', 'app_secret', 'verify_token' ], true ) && $db_saved ) {
            $plain = self::decrypt_meta_secret( $raw_secrets[ $field ], $field );
            if ( is_string( $plain ) && '' !== $plain ) {
                return [
                    'value'         => $plain,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => self::t( 'قاعدة البيانات', 'Database' ),
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => '',
                'configured'    => false,
                'source'        => 'database',
                'source_label'  => self::t( 'قاعدة البيانات (تعذر فك التشفير)', 'Database (Decryption Failed)' ),
                'db_saved'      => true,
                'decrypt_error' => true,
            ];
        }

        // If the one-time migration cannot complete (for example, crypto support
        // is temporarily unavailable), keep the legacy constant active so Meta
        // verification does not break during deployment. The settings field stays editable.
        if (
            'verify_token' === $field
            && ! get_option( self::VERIFY_TOKEN_MIGRATION_OPTION, false )
            && self::has_wp_config_constant( 'SA_META_WA_VERIFY_TOKEN' )
        ) {
            return [
                'value'         => trim( (string) constant( 'SA_META_WA_VERIFY_TOKEN' ) ),
                'configured'    => true,
                'source'        => 'wp-config-fallback',
                'source_label'  => self::t( 'wp-config.php (مؤقتاً حتى نجاح النقل)', 'wp-config.php (Temporary Fallback)' ),
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        return [
            'value'         => '',
            'configured'    => false,
            'source'        => 'none',
            'source_label'  => self::t( 'غير مضبوط', 'Not Configured' ),
            'db_saved'      => false,
            'decrypt_error' => false,
        ];
    }

    /**
     * Server-side helper returning only the active credential value with fallback default.
     */
    public static function get_meta_credential_value( $field, $default = '' ) {
        $resolved = self::resolve_meta_credential( $field );
        return ( '' !== $resolved['value'] ) ? $resolved['value'] : $default;
    }

    /**
     * Safe status metadata (never includes any secret values) for Admin UI and diagnostics.
     */
    /**
     * Safe status metadata (never includes any secret values) for Admin UI and diagnostics.
     */
    public static function get_meta_credentials_status() {
        $out = [];
        foreach ( [ 'phone_number_id', 'waba_id', 'business_id', 'app_id', 'config_id', 'access_token', 'app_secret', 'graph_version', 'verify_token' ] as $field ) {
            $res = self::resolve_meta_credential( $field );
            unset( $res['value'] );
            $out[ $field ] = $res;
        }
        return $out;
    }

    /**
     * Redact any Meta access tokens, app secrets, or Authorization bearers from logs/errors/responses.
     */
    public static function redact_secrets( $text ) {
        return SA_Meta_Secret_Vault::redact( $text );
    }

    public static function sanitize( $input ) {
        $defaults = self::defaults();
        $old      = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) {
            $old = [];
        }
        if ( ! is_array( $input ) ) {
            return wp_parse_args( $old, $defaults );
        }

        $is_form_submit = ! empty( $input['_sa_form_submit'] );
        $base           = wp_parse_args( $old, $defaults );
        $out            = $defaults;

        foreach ( [ 'enabled', 'integration_enabled', 'memory_sync_enabled', 'knowledge_enabled', 'strict_sender_phone', 'meta_webhook_enabled', 'meta_send_product_cards', 'meta_phone_echo_pause_enabled', 'agent_core_enabled' ] as $bool_key ) {
            if ( $is_form_submit ) {
                $out[ $bool_key ] = ! empty( $input[ $bool_key ] ) ? 1 : 0;
            } elseif ( array_key_exists( $bool_key, $input ) ) {
                $out[ $bool_key ] = ! empty( $input[ $bool_key ] ) ? 1 : 0;
            } else {
                $out[ $bool_key ] = ! empty( $base[ $bool_key ] ) ? 1 : 0;
            }
        }

        // Preserve server-managed Coexistence telemetry fields when form saves other sections.
        foreach ( [ 'meta_onboarding_mode', 'meta_coexistence_status' ] as $str_state_key ) {
            $out[ $str_state_key ] = sanitize_key( (string) ( $base[ $str_state_key ] ?? $defaults[ $str_state_key ] ) );
        }
        foreach ( [ 'meta_coexistence_onboarded_at', 'meta_last_mobile_activity_at' ] as $ts_state_key ) {
            $out[ $ts_state_key ] = absint( $base[ $ts_state_key ] ?? 0 );
        }

        $valid_delivery = [ 'auto_api', 'draft_only', 'schedule_hybrid' ];
        $cand_delivery  = sanitize_key( (string) ( $input['meta_delivery_mode'] ?? $base['meta_delivery_mode'] ) );
        $out['meta_delivery_mode'] = in_array( $cand_delivery, $valid_delivery, true ) ? $cand_delivery : 'auto_api';

        foreach ( [ 'hybrid_day_start', 'hybrid_day_end' ] as $time_key ) {
            $cand_t = trim( (string) ( $input[ $time_key ] ?? $base[ $time_key ] ) );
            $out[ $time_key ] = preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $cand_t ) ? $cand_t : $defaults[ $time_key ];
        }
        $out['meta_phone_echo_cooldown_min'] = max( 1, min( 120, absint( $input['meta_phone_echo_cooldown_min'] ?? $base['meta_phone_echo_cooldown_min'] ) ) );

        $has_meta_input = array_key_exists( 'meta_phone_number_id', $input )
            || array_key_exists( 'meta_waba_id', $input )
            || array_key_exists( 'meta_app_id', $input )
            || array_key_exists( 'meta_config_id', $input )
            || array_key_exists( 'meta_graph_version', $input )
            || array_key_exists( 'meta_access_token', $input )
            || array_key_exists( 'meta_app_secret', $input )
            || array_key_exists( 'meta_verify_token', $input )
            || ! empty( $input['clear_meta_access_token'] )
            || ! empty( $input['clear_meta_app_secret'] )
            || ! empty( $input['clear_meta_verify_token'] );

        $can_manage = ! function_exists( 'current_user_can' ) || current_user_can( 'manage_options' );
        if ( $has_meta_input && ! $can_manage ) {
            if ( function_exists( 'add_settings_error' ) ) {
                add_settings_error( self::OPTION, 'sa_meta_cap_denied', self::t( 'صلاحيات غير كافية لتعديل إعدادات Meta WhatsApp Cloud API.', 'Insufficient permissions to modify Meta WhatsApp Cloud API settings.' ), 'error' );
            }
            $out['meta_phone_number_id'] = '';
            $out['meta_app_id']          = (string) ( $base['meta_app_id'] ?? '' );
            $out['meta_config_id']       = (string) ( $base['meta_config_id'] ?? '' );
            $out['meta_graph_version']   = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
        } else {
            // 1) Meta Phone Number ID (encrypted via AES-256-GCM in SA_Meta_Secret_Vault; never left plaintext in config option).
            $account_patch = [];
            if ( ! self::has_wp_config_constant( 'SA_META_WA_PHONE_NUMBER_ID' ) && array_key_exists( 'meta_phone_number_id', $input ) ) {
                $raw_pid = trim( sanitize_text_field( (string) $input['meta_phone_number_id'] ) );
                if ( '' === $raw_pid ) {
                    $account_patch['phone_number_id'] = '';
                } elseif ( preg_match( '/^[0-9]{5,32}$/', $raw_pid ) ) {
                    $account_patch['phone_number_id'] = $raw_pid;
                } else {
                    if ( function_exists( 'add_settings_error' ) ) {
                        add_settings_error( self::OPTION, 'invalid_meta_phone_id', self::t( 'رقم تعريف الهاتف (Phone Number ID) غير صالح؛ يجب أن يتكون من 5 إلى 32 رقماً إنجليزياً فقط.', 'Invalid Phone Number ID; it must contain 5 to 32 digits only.' ), 'error' );
                    }
                }
            }
            if ( ! self::has_wp_config_constant( 'SA_META_WA_WABA_ID' ) && array_key_exists( 'meta_waba_id', $input ) ) {
                $raw_waba = trim( sanitize_text_field( (string) $input['meta_waba_id'] ) );
                if ( '' === $raw_waba ) {
                    $account_patch['waba_id'] = '';
                } elseif ( preg_match( '/^[0-9]{5,32}$/', $raw_waba ) ) {
                    $account_patch['waba_id'] = $raw_waba;
                } elseif ( function_exists( 'add_settings_error' ) ) {
                    add_settings_error( self::OPTION, 'invalid_meta_waba_id', self::t( 'معرّف WABA ID غير صالح؛ يجب أن يتكون من 5 إلى 32 رقماً إنجليزياً فقط.', 'Invalid WABA ID; it must contain 5 to 32 digits only.' ), 'error' );
                }
            }
            if ( ! empty( $account_patch ) ) {
                $acc_res = SA_Meta_Secret_Vault::set_account_fields( $account_patch );
                if ( is_wp_error( $acc_res ) && function_exists( 'add_settings_error' ) ) {
                    add_settings_error( self::OPTION, 'encrypt_account_vault_failed', $acc_res->get_error_message(), 'error' );
                }
            }
            $out['meta_phone_number_id'] = '';

            // 1b) Public Meta Embedded Signup App ID & Config ID
            foreach ( [ 'app_id' => 'SA_META_WA_APP_ID', 'config_id' => 'SA_META_WA_CONFIG_ID' ] as $pub_key => $pub_const ) {
                $opt_k = 'meta_' . $pub_key;
                if ( ! self::has_wp_config_constant( $pub_const ) && array_key_exists( $opt_k, $input ) ) {
                    $raw_v = trim( sanitize_text_field( (string) $input[ $opt_k ] ) );
                    if ( '' === $raw_v ) {
                        $out[ $opt_k ] = '';
                    } elseif ( preg_match( '/^[0-9]{5,32}$/', $raw_v ) ) {
                        $out[ $opt_k ] = $raw_v;
                    } else {
                        if ( function_exists( 'add_settings_error' ) ) {
                            add_settings_error( self::OPTION, 'invalid_meta_' . $pub_key, self::t( 'معرف Meta غير صالح (أرقام فقط).', 'Invalid numeric Meta identifier.' ), 'error' );
                        }
                        $out[ $opt_k ] = (string) ( $base[ $opt_k ] ?? '' );
                    }
                } else {
                    $out[ $opt_k ] = (string) ( $base[ $opt_k ] ?? '' );
                }
            }

            // 2) Meta Graph API Version (e.g., v23.0)
            if ( ! self::has_wp_config_constant( 'SA_META_WA_GRAPH_VERSION' ) && array_key_exists( 'meta_graph_version', $input ) ) {
                $raw_ver = trim( sanitize_text_field( (string) $input['meta_graph_version'] ) );
                if ( '' === $raw_ver ) {
                    $out['meta_graph_version'] = self::DEFAULT_META_GRAPH_VERSION;
                } elseif ( preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/', $raw_ver ) ) {
                    $out['meta_graph_version'] = $raw_ver;
                } else {
                    if ( function_exists( 'add_settings_error' ) ) {
                        add_settings_error( self::OPTION, 'invalid_meta_graph_version', self::t( 'إصدار Graph API غير صالح. استخدم الصيغة القياسية مثل v23.0.', 'Invalid Graph API Version. Use standard format such as v23.0.' ), 'error' );
                    }
                    $out['meta_graph_version'] = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
                }
            } else {
                $out['meta_graph_version'] = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
            }

            // 3) Encrypted Meta Secrets (stored separately in SECRETS_OPTION with autoload=false; never in sa_whatsapp_config)
            if ( $has_meta_input ) {
                $secrets        = self::get_stored_meta_secrets();
                $secrets_dirty  = false;
                $secret_specs   = [
                    'access_token' => [
                        'input'     => 'meta_access_token',
                        'clear'     => 'clear_meta_access_token',
                        'const'     => 'SA_META_WA_ACCESS_TOKEN',
                        'label'     => 'Access Token',
                        'min_len'   => 10,
                    ],
                    'app_secret' => [
                        'input'     => 'meta_app_secret',
                        'clear'     => 'clear_meta_app_secret',
                        'const'     => 'SA_META_WA_APP_SECRET',
                        'label'     => 'App Secret',
                        'min_len'   => 8,
                    ],
                    'verify_token' => [
                        'input'     => 'meta_verify_token',
                        'clear'     => 'clear_meta_verify_token',
                        'const'     => 'SA_META_WA_VERIFY_TOKEN',
                        'label'     => 'Verify Token',
                        'min_len'   => 4,
                    ],
                ];

                foreach ( $secret_specs as $s_key => $spec ) {
                    if ( ! empty( $input[ $spec['clear'] ] ) ) {
                        if ( isset( $secrets[ $s_key ] ) ) {
                            unset( $secrets[ $s_key ] );
                            $secrets_dirty = true;
                        }
                        continue;
                    }
                    $field_is_editable = ( 'verify_token' === $s_key ) || ! self::has_wp_config_constant( $spec['const'] );
                    if ( $field_is_editable && array_key_exists( $spec['input'], $input ) ) {
                        $raw_val    = function_exists( 'wp_unslash' ) ? wp_unslash( (string) $input[ $spec['input'] ] ) : (string) $input[ $spec['input'] ];
                        $raw_secret = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', $raw_val ) );
                        if ( '' === $raw_secret ) {
                            // Leave blank to preserve existing encrypted secret.
                            continue;
                        }
                        if ( strlen( $raw_secret ) < $spec['min_len'] || strlen( $raw_secret ) > 2048 ) {
                            if ( function_exists( 'add_settings_error' ) ) {
                                $err_tpl = self::t( 'قيمة %s غير صالحة (الطول المطلوب %d إلى 2048 حرفاً).', 'Invalid %s value (must be %d to 2048 characters).' );
                                add_settings_error( self::OPTION, 'invalid_' . $s_key, sprintf( $err_tpl, $spec['label'], $spec['min_len'] ), 'error' );
                            }
                            continue;
                        }
                        $encrypted = self::encrypt_meta_secret( $raw_secret, $s_key );
                        if ( is_wp_error( $encrypted ) ) {
                            if ( function_exists( 'add_settings_error' ) ) {
                                add_settings_error( self::OPTION, 'encrypt_failed_' . $s_key, $encrypted->get_error_message(), 'error' );
                            }
                            continue;
                        }
                        $secrets[ $s_key ] = $encrypted;
                        $secrets_dirty     = true;
                    }
                }

                if ( $secrets_dirty ) {
                    self::save_stored_meta_secrets( $secrets );
                }
            }
        }

        $out['bot_name']             = sanitize_text_field( $input['bot_name'] ?? $base['bot_name'] );
        $out['memory_minutes']       = max( 0, min( 1440, absint( $input['memory_minutes'] ?? $base['memory_minutes'] ) ) );
        $has_wa_number               = $is_form_submit || array_key_exists( 'whatsapp_number', $input );
        $raw_wa_number               = $has_wa_number ? ( $input['whatsapp_number'] ?? '' ) : $base['whatsapp_number'];
        $out['whatsapp_number']      = preg_replace( '/[^0-9]/', '', sanitize_text_field( $raw_wa_number ) );
        $out['inbox_retention_days'] = max( 1, min( 90, absint( $input['inbox_retention_days'] ?? $base['inbox_retention_days'] ) ) );

        $link_req_raw                = array_key_exists( 'link_request_message', $input ) ? $input['link_request_message'] : $base['link_request_message'];
        $out['link_request_message'] = sanitize_textarea_field( $link_req_raw );
        if ( '' === $out['link_request_message'] ) {
            $out['link_request_message'] = $defaults['link_request_message'];
        }

        $magic_raw             = array_key_exists( 'magic_link_msg', $input ) ? $input['magic_link_msg'] : $base['magic_link_msg'];
        $out['magic_link_msg'] = sanitize_textarea_field( $magic_raw );
        if ( '' === $out['magic_link_msg'] ) {
            $out['magic_link_msg'] = $defaults['magic_link_msg'];
        }

        if ( $has_wa_number ) {
            if ( '' !== $out['whatsapp_number'] ) {
                update_option( 'sa_whatsapp_business_number', $out['whatsapp_number'], false );
            } else {
                delete_option( 'sa_whatsapp_business_number' );
            }
        }

        $out['max_history'] = max( 1, min( 20, absint( $input['max_history'] ?? $base['max_history'] ) ) );
        $valid_modes        = [ 'text_only', 'single_link', 'multi_link' ];
        $candidate_mode     = $input['reply_mode'] ?? $base['reply_mode'];
        $out['reply_mode']  = in_array( $candidate_mode, $valid_modes, true ) ? $candidate_mode : 'single_link';

        // No editable WhatsApp reply templates: AutoMate AI composes customer-facing messages.
        $out['reply_templates'] = self::defaults()['reply_templates'];

        $base_skills   = wp_parse_args( is_array( $old['skills'] ?? null ) ? $old['skills'] : [], $defaults['skills'] );
        $input_skills  = isset( $input['skills'] ) && is_array( $input['skills'] ) ? $input['skills'] : null;
        $out['skills'] = [];
        foreach ( array_keys( $defaults['skills'] ) as $sk ) {
            if ( $is_form_submit ) {
                $out['skills'][ $sk ] = ( null !== $input_skills && ! empty( $input_skills[ $sk ] ) ) ? 1 : 0;
            } elseif ( null !== $input_skills && array_key_exists( $sk, $input_skills ) ) {
                $out['skills'][ $sk ] = ! empty( $input_skills[ $sk ] ) ? 1 : 0;
            } else {
                $out['skills'][ $sk ] = ! empty( $base_skills[ $sk ] ) ? 1 : 0;
            }
        }

        if ( ! empty( $input['generate_new_key'] ) ) {
            $new_key = 'SA_WA_' . wp_generate_password( 56, false, false );
            $secret  = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt( 'auth' );
            update_option( 'sa_whatsapp_api_key_hash', hash_hmac( 'sha256', $new_key, $secret ), false );
            update_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal', $new_key );
        }

        // Explicitly guarantee no secret fields ever enter sa_whatsapp_config.
        unset(
            $out['meta_access_token'],
            $out['meta_app_secret'],
            $out['meta_verify_token'],
            $out['clear_meta_access_token'],
            $out['clear_meta_app_secret'],
            $out['clear_meta_verify_token']
        );

        if ( class_exists( 'SA_Settings' ) ) {
            $out = SA_Settings::ensure_db_storable( $out );
            SA_Settings::record_pending_write( self::OPTION, $out );
        }

        return $out;
    }

    const META_TEST_TRANSIENT = 'sa_meta_last_conn_test_v1';
    const WH_DIAG_TRANSIENT   = 'sa_meta_wh_diag_v1';

    private static function save_last_meta_connection_test( array $res ) {
        if ( ! function_exists( 'set_transient' ) ) {
            return;
        }
        $safe = [
            'ok'                   => ! empty( $res['ok'] ),
            'http_status'          => (int) ( $res['http_status'] ?? 0 ),
            'graph_version'        => sanitize_text_field( (string) ( $res['graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION ) ),
            'verified_name'        => sanitize_text_field( (string) ( $res['verified_name'] ?? '' ) ),
            'display_phone_number' => sanitize_text_field( (string) ( $res['display_phone_number'] ?? '' ) ),
            'quality_rating'       => sanitize_text_field( (string) ( $res['quality_rating'] ?? '' ) ),
            'message'              => self::redact_secrets( sanitize_text_field( (string) ( $res['message'] ?? '' ) ) ),
            'sources'              => is_array( $res['sources'] ?? null ) ? array_map( 'sanitize_text_field', $res['sources'] ) : [],
            'tested_at'            => (int) ( $res['tested_at'] ?? time() ),
        ];
        $ttl = defined( 'DAY_IN_SECONDS' ) ? ( 7 * DAY_IN_SECONDS ) : 604800;
        set_transient( self::META_TEST_TRANSIENT, $safe, $ttl );
    }

    public static function get_last_meta_connection_test() {
        if ( ! function_exists( 'get_transient' ) ) {
            return null;
        }
        $raw = get_transient( self::META_TEST_TRANSIENT );
        return is_array( $raw ) ? $raw : null;
    }

    public static function get_webhook_telemetry_summary() {
        $diag = function_exists( 'get_transient' ) ? get_transient( self::WH_DIAG_TRANSIENT ) : false;
        $diag = is_array( $diag ) ? $diag : [];

        // Fallback enrichment from existing SA_Diagnostic_Logger ring buffer (secret-redacted).
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            $events = SA_Diagnostic_Logger::get_events();
            foreach ( $events as $ev ) {
                $op = (string) ( $ev['operation'] ?? '' );
                if ( empty( $diag['get_verify'] ) && 'wp_meta_webhook_verify' === $op ) {
                    $diag['get_verify'] = [
                        'ok'          => 'SUCCESS' === strtoupper( (string) ( $ev['outcome'] ?? '' ) ),
                        'http_status' => (int) ( $ev['http_status'] ?? 0 ),
                        'at'          => (int) ( $ev['timestamp'] ?? 0 ),
                        'summary'     => (string) ( $ev['short_description'] ?? '' ),
                    ];
                }
                if ( empty( $diag['post_sig'] ) && 'wp_meta_webhook_signature' === $op ) {
                    $diag['post_sig'] = [
                        'ok'          => 'SUCCESS' === strtoupper( (string) ( $ev['outcome'] ?? '' ) ),
                        'http_status' => (int) ( $ev['http_status'] ?? 0 ),
                        'at'          => (int) ( $ev['timestamp'] ?? 0 ),
                        'summary'     => (string) ( $ev['short_description'] ?? '' ),
                    ];
                }
                if ( empty( $diag['last_error'] ) && 'FAILURE' === strtoupper( (string) ( $ev['outcome'] ?? '' ) ) && 0 === strpos( $op, 'wp_meta_' ) ) {
                    $diag['last_error'] = [
                        'ok'          => false,
                        'http_status' => (int) ( $ev['http_status'] ?? 0 ),
                        'at'          => (int) ( $ev['timestamp'] ?? 0 ),
                        'summary'     => (string) ( $ev['short_description'] ?? '' ),
                    ];
                }
            }
        }
        return $diag;
    }

    /**
     * Read-only Meta Graph API connectivity test (GET /{phone_number_id}); never sends any customer message.
     *
     * @return array{ok:bool,http_status:int,message:string,sources:array,graph_version?:string,verified_name?:string,display_phone_number?:string,quality_rating?:string,tested_at?:int}
     */
    public static function test_meta_connection() {
        $pid = self::resolve_meta_credential( 'phone_number_id' );
        $tok = self::resolve_meta_credential( 'access_token' );
        $sec = self::resolve_meta_credential( 'app_secret' );
        $ver = self::resolve_meta_credential( 'graph_version' );
        $vt  = self::resolve_meta_credential( 'verify_token' );

        $graph_version = preg_match( '/^v[0-9]+\.[0-9]+$/', $ver['value'] ) ? $ver['value'] : self::DEFAULT_META_GRAPH_VERSION;
        $sources = [
            'phone_number_id' => $pid['source_label'],
            'access_token'    => $tok['source_label'],
            'app_secret'      => $sec['source_label'],
            'graph_version'   => $ver['source_label'],
            'verify_token'    => $vt['source_label'],
        ];

        $finish = function( array $payload ) {
            $payload['tested_at'] = time();
            self::save_last_meta_connection_test( $payload );
            return $payload;
        };

        if ( ! empty( $tok['decrypt_error'] ) ) {
            return $finish( [
                'ok'            => false,
                'http_status'   => 500,
                'graph_version' => $graph_version,
                'message'       => self::t(
                    'تعذر فك تشفير Access Token المحفوظ في قاعدة البيانات (ربما تغيرت مفاتيح WordPress). يرجى إعادة إدخاله.',
                    'Unable to decrypt stored Access Token from database (WordPress salts may have changed). Please re-enter it.'
                ),
                'sources'       => $sources,
            ] );
        }
        if ( '' === $pid['value'] ) {
            return $finish( [
                'ok'            => false,
                'http_status'   => 400,
                'graph_version' => $graph_version,
                'message'       => self::t( 'رقم تعريف الهاتف (Phone Number ID) غير مضبوط.', 'Phone Number ID is not configured.' ),
                'sources'       => $sources,
            ] );
        }
        if ( '' === $tok['value'] ) {
            return $finish( [
                'ok'            => false,
                'http_status'   => 400,
                'graph_version' => $graph_version,
                'message'       => self::t( 'Access Token غير مضبوط.', 'Access Token is not configured.' ),
                'sources'       => $sources,
            ] );
        }

        if ( ! function_exists( 'wp_remote_get' ) ) {
            return $finish( [
                'ok'            => false,
                'http_status'   => 500,
                'graph_version' => $graph_version,
                'message'       => self::t( 'دالة الاتصال HTTP غير متوفرة.', 'WordPress HTTP API is unavailable.' ),
                'sources'       => $sources,
            ] );
        }

        $url = 'https://graph.facebook.com/' . $graph_version . '/' . rawurlencode( $pid['value'] ) . '?fields=id,display_phone_number,verified_name,quality_rating';
        $response = wp_remote_get( $url, [
            'timeout' => 12,
            'headers' => [
                'Authorization' => 'Bearer ' . $tok['value'],
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            return $finish( [
                'ok'            => false,
                'http_status'   => 502,
                'graph_version' => $graph_version,
                'message'       => self::t( 'خطأ شبكة: ', 'Network error: ' ) . self::redact_secrets( $response->get_error_message() ),
                'sources'       => $sources,
            ] );
        }

        $status  = (int) wp_remote_retrieve_response_code( $response );
        $body    = (string) wp_remote_retrieve_body( $response );
        $decoded = json_decode( $body, true );

        if ( $status >= 200 && $status < 300 && is_array( $decoded ) && ! empty( $decoded['id'] ) ) {
            $verified_name = sanitize_text_field( (string) ( $decoded['verified_name'] ?? '' ) );
            $display_phone = sanitize_text_field( (string) ( $decoded['display_phone_number'] ?? '' ) );
            $quality       = sanitize_text_field( (string) ( $decoded['quality_rating'] ?? '' ) );
            $sec_note      = $sec['configured']
                ? "App Secret: {$sec['source_label']}"
                : self::t(
                    'تنبيه: App Secret غير مضبوط بعد (مطلوب للتحقق من توقيع Webhook الوارد)',
                    'Warning: App Secret is not configured yet (required for inbound Webhook HMAC signature verification)'
                );

            $parts = [ self::t( "متصل بنجاح (HTTP {$status}، {$graph_version})", "Connected successfully (HTTP {$status}, {$graph_version})" ) ];
            if ( '' !== $verified_name ) {
                $parts[] = self::t( "الاسم الموثق: {$verified_name}", "Verified Name: {$verified_name}" );
            }
            if ( '' !== $display_phone ) {
                $parts[] = self::t( "الرقم الظاهر: {$display_phone}", "Display Phone Number: {$display_phone}" );
            }
            if ( '' !== $quality ) {
                $parts[] = self::t( "الجودة: {$quality}", "Quality Rating: {$quality}" );
            }
            $parts[] = self::t( "مصدر Token: {$tok['source_label']}", "Token Source: {$tok['source_label']}" );
            $parts[] = $sec_note;

            return $finish( [
                'ok'                   => true,
                'http_status'          => $status,
                'graph_version'        => $graph_version,
                'verified_name'        => $verified_name,
                'display_phone_number' => $display_phone,
                'quality_rating'       => $quality,
                'message'              => implode( ' | ', $parts ),
                'sources'              => $sources,
            ] );
        }

        $g_code = $decoded['error']['code'] ?? $status;
        $g_msg  = $decoded['error']['message'] ?? self::t( 'فشل التحقق من Meta Graph API.', 'Meta Graph API verification failed.' );
        return $finish( [
            'ok'            => false,
            'http_status'   => $status ?: 502,
            'graph_version' => $graph_version,
            'message'       => self::redact_secrets( trim( self::t( "HTTP {$status} (رمز {$g_code}): {$g_msg}", "HTTP {$status} (code {$g_code}): {$g_msg}" ) ) ),
            'sources'       => $sources,
        ] );
    }

    /**
     * AJAX handler for Meta Connection test button (read-only Graph GET, never sends messages or exposes secrets).
     */
    public static function ajax_test_meta_connection() {
        check_ajax_referer( 'sa_test_meta_connection', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => self::t( 'صلاحيات غير كافية.', 'Insufficient permissions.' ) ], 403 );
        }
        $res = self::test_meta_connection();
        $payload = [
            'message'              => $res['message'],
            'sources'              => $res['sources'],
            'http_status'          => (int) ( $res['http_status'] ?? 0 ),
            'graph_version'        => (string) ( $res['graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION ),
            'verified_name'        => (string) ( $res['verified_name'] ?? '' ),
            'display_phone_number' => (string) ( $res['display_phone_number'] ?? '' ),
            'quality_rating'       => (string) ( $res['quality_rating'] ?? '' ),
            'tested_at'            => (int) ( $res['tested_at'] ?? time() ),
        ];
        if ( ! empty( $res['ok'] ) ) {
            wp_send_json_success( $payload );
        }
        wp_send_json_error( $payload, 400 );
    }

    /**
     * Safely update whitelisted Meta delivery controls directly without triggering full form sanitize() side effects or double sanitization.
     */
    public static function update_meta_controls( array $patch ) {
        $old = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) {
            $old = [];
        }
        $merged = wp_parse_args( $old, self::defaults() );

        if ( array_key_exists( 'meta_delivery_mode', $patch ) ) {
            $mode = sanitize_key( (string) $patch['meta_delivery_mode'] );
            if ( in_array( $mode, [ 'auto_api', 'draft_only', 'schedule_hybrid' ], true ) ) {
                $merged['meta_delivery_mode'] = $mode;
            }
        }
        if ( array_key_exists( 'meta_webhook_enabled', $patch ) ) {
            $merged['meta_webhook_enabled'] = ! empty( $patch['meta_webhook_enabled'] ) ? 1 : 0;
        }

        if ( class_exists( 'SA_Settings' ) ) {
            $merged = SA_Settings::ensure_db_storable( $merged );
        }

        $filter_tag = 'sanitize_option_' . self::OPTION;
        $had_filter = function_exists( 'has_filter' ) ? has_filter( $filter_tag, [ __CLASS__, 'sanitize' ] ) : false;
        if ( false !== $had_filter && function_exists( 'remove_filter' ) ) {
            remove_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }
        $saved = update_option( self::OPTION, $merged, false );
        if ( false !== $had_filter && function_exists( 'add_filter' ) ) {
            add_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }

        return $saved;
    }

    /**
     * Safely update server-managed Coexistence state and timestamps without overwriting user form fields.
     *
     * @param array<string,mixed> $patch Allowed keys: meta_onboarding_mode, meta_coexistence_status, meta_coexistence_onboarded_at, meta_last_mobile_activity_at.
     * @return bool
     */
    public static function update_coexistence_state( array $patch ) {
        $old = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) {
            $old = [];
        }
        $merged = wp_parse_args( $old, self::defaults() );

        if ( array_key_exists( 'meta_onboarding_mode', $patch ) ) {
            $mode = sanitize_key( (string) $patch['meta_onboarding_mode'] );
            if ( in_array( $mode, [ 'none', 'manual', 'coexistence', 'embedded_signup' ], true ) ) {
                $merged['meta_onboarding_mode'] = $mode;
            }
        }
        if ( array_key_exists( 'meta_coexistence_status', $patch ) ) {
            $st = sanitize_key( (string) $patch['meta_coexistence_status'] );
            if ( in_array( $st, [ 'not_connected', 'manual_ready', 'coexistence_connected', 'needs_resync', 'mobile_inactive_warning', 'token_or_permission_error', 'offboarded' ], true ) ) {
                $merged['meta_coexistence_status'] = $st;
            }
        }
        if ( array_key_exists( 'meta_coexistence_onboarded_at', $patch ) ) {
            $merged['meta_coexistence_onboarded_at'] = absint( $patch['meta_coexistence_onboarded_at'] );
        }
        if ( array_key_exists( 'meta_last_mobile_activity_at', $patch ) ) {
            $merged['meta_last_mobile_activity_at'] = absint( $patch['meta_last_mobile_activity_at'] );
        }

        if ( class_exists( 'SA_Settings' ) ) {
            $merged = SA_Settings::ensure_db_storable( $merged );
        }

        $filter_tag = 'sanitize_option_' . self::OPTION;
        $had_filter = function_exists( 'has_filter' ) ? has_filter( $filter_tag, [ __CLASS__, 'sanitize' ] ) : false;
        if ( false !== $had_filter && function_exists( 'remove_filter' ) ) {
            remove_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }
        $saved = update_option( self::OPTION, $merged, false );
        if ( false !== $had_filter && function_exists( 'add_filter' ) ) {
            add_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }

        return (bool) $saved;
    }

    /**
     * Resolve effective outbound delivery mode ('auto_api' vs 'draft_only') honoring scheduled day/night hybrid windows.
     */
    public static function resolve_effective_delivery_mode( $config = null, $now_ts = null ) {
        $cfg  = is_array( $config ) ? $config : self::get_config();
        $mode = sanitize_key( (string) ( $cfg['meta_delivery_mode'] ?? 'auto_api' ) );
        if ( 'draft_only' === $mode ) {
            return 'draft_only';
        }
        if ( 'schedule_hybrid' !== $mode ) {
            return 'auto_api';
        }

        $start = (string) ( $cfg['hybrid_day_start'] ?? '09:00' );
        $end   = (string) ( $cfg['hybrid_day_end'] ?? '21:00' );
        $ts    = null !== $now_ts ? (int) $now_ts : time();

        if ( function_exists( 'wp_timezone' ) ) {
            $dt = new DateTimeImmutable( '@' . $ts );
            $hm = $dt->setTimezone( wp_timezone() )->format( 'H:i' );
        } else {
            $hm = gmdate( 'H:i', $ts );
        }

        $in_day_window = ( $start <= $end )
            ? ( $hm >= $start && $hm < $end )
            : ( $hm >= $start || $hm < $end );

        return $in_day_window ? 'draft_only' : 'auto_api';
    }

    private static function handle_automate_admin_actions() {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
            return null;
        }
        if ( empty( $_POST['sa_automate_action'] ) ) {
            return null;
        }
        check_admin_referer( 'sa_automate_admin_action', 'sa_automate_nonce' );
        if ( ! class_exists( 'SA_AutoMate_Integration' ) ) {
            return [ 'ok' => false, 'message' => self::t( 'وحدة تكامل AutoMate AI غير محملة.', 'AutoMate AI integration module is not loaded.' ) ];
        }

        $action = sanitize_key( (string) wp_unslash( $_POST['sa_automate_action'] ) );
        if ( 'upsert_rule' === $action ) {
            $remote_id  = isset( $_POST['rule_remote_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['rule_remote_id'] ) ) : '';
            $keyword    = isset( $_POST['rule_keyword'] ) ? (string) wp_unslash( $_POST['rule_keyword'] ) : '';
            $reply_text = isset( $_POST['rule_reply_text'] ) ? (string) wp_unslash( $_POST['rule_reply_text'] ) : '';
            $match_type = isset( $_POST['rule_match_type'] ) ? (string) wp_unslash( $_POST['rule_match_type'] ) : 'CONTAINS';
            $priority   = isset( $_POST['rule_priority'] ) ? intval( wp_unslash( $_POST['rule_priority'] ) ) : 0;
            $is_enabled = ! empty( $_POST['rule_is_enabled'] );
            return SA_AutoMate_Integration::admin_upsert_rule( [
                'remote_id'  => $remote_id,
                'keyword'    => $keyword,
                'reply_text' => $reply_text,
                'match_type' => $match_type,
                'priority'   => $priority,
                'is_enabled' => $is_enabled,
                'reply_type' => 'TEXT',
            ] );
        }
        if ( 'auto_fix_priorities' === $action ) {
            return SA_AutoMate_Integration::admin_auto_fix_rule_priorities();
        }
        if ( 'toggle_rule' === $action ) {
            $rule_id = isset( $_POST['rule_id'] ) ? (string) wp_unslash( $_POST['rule_id'] ) : '';
            $enabled = ! empty( $_POST['target_enabled'] );
            return SA_AutoMate_Integration::admin_toggle_rule( $rule_id, $enabled );
        }
        if ( 'delete_rule' === $action ) {
            $rule_id = isset( $_POST['rule_id'] ) ? (string) wp_unslash( $_POST['rule_id'] ) : '';
            return SA_AutoMate_Integration::admin_delete_rule( $rule_id );
        }
        if ( 'reset_telemetry' === $action ) {
            return SA_AutoMate_Integration::admin_reset_telemetry();
        }
        return [ 'ok' => false, 'message' => self::t( 'إجراء غير معروف.', 'Unknown action.' ) ];
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $active_tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'settings';
        if ( ! in_array( $active_tab, [ 'settings', 'outbox_agent', 'automate_dashboard' ], true ) ) {
            $active_tab = 'settings';
        }
        $automate_notice = self::handle_automate_admin_actions();
        if ( null !== $automate_notice ) {
            $active_tab = 'automate_dashboard';
        }
        $outbox_notice = ( 'outbox_agent' === $active_tab && class_exists( 'SA_WhatsApp_Outbox_Admin' ) )
            ? SA_WhatsApp_Outbox_Admin::consume_notice()
            : null;

        $c       = self::get_config();
        $has_key = (string) get_option( 'sa_whatsapp_api_key_hash', '' ) !== '';

        $new_key_msg = get_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal', true );
        if ( $new_key_msg ) delete_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal' );
        $dir = class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::dir() : 'rtl';
        $t   = [ __CLASS__, 't' ];
        ?>
        <div class="wrap sa-admin-wrap" dir="<?php echo esc_attr( $dir ); ?>">
            <div class="sa-page-header">
                <div class="sa-page-title-row">
                    <h1 class="sa-page-title">📱 <?php echo esc_html( $t( 'مركز إدارة WhatsApp Cloud API والوكيل الذكي', 'WhatsApp Cloud API & AI Agent Control Center' ) ); ?></h1>
                    <p class="sa-page-subtitle"><?php echo esc_html( $t( 'إعداد آمن لربط Meta المباشر، وWebhook، وقنوات الرد التلقائي والمسودات دون تغيير البنية التشغيلية.', 'Secure setup for Meta WhatsApp Cloud API, Webhook verification, and hybrid automated/draft reply delivery.' ) ); ?></p>
                </div>
                <div class="sa-header-links">
                    <?php if ( class_exists( 'SA_Admin_I18n' ) ) { SA_Admin_I18n::render_switcher( 'sa-whatsapp' ); } ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor' ) ); ?>" class="sa-btn sa-btn--sm">🤖 <?php echo esc_html( $t( 'محرك الذكاء', 'AI Engine' ) ); ?></a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>" class="sa-btn sa-btn--sm">💬 <?php echo esc_html( $t( 'شخصية الوكيل', 'AI Agent Persona' ) ); ?></a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor-diagnostics' ) ); ?>" class="sa-btn sa-btn--sm">🩺 <?php echo esc_html( $t( 'سجل التشخيص', 'Diagnostics' ) ); ?></a>
                </div>
            </div>

            <nav class="sa-tabs" aria-label="<?php echo esc_attr( $t( 'تبويبات الواتساب والوكيل', 'WhatsApp & Agent Tabs' ) ); ?>">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=settings' ) ); ?>" class="sa-tab <?php echo 'settings' === $active_tab ? 'is-active' : ''; ?>">⚙️ <?php echo esc_html( $t( 'إعدادات Cloud API والربط', 'Cloud API & Connection' ) ); ?></a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' ) ); ?>" class="sa-tab <?php echo 'outbox_agent' === $active_tab ? 'is-active' : ''; ?>">📬 <?php echo esc_html( $t( 'مركز الردود والوارد (Outbox & Inbox)', 'Message Delivery (Outbox & Inbox)' ) ); ?></a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=automate_dashboard' ) ); ?>" class="sa-tab <?php echo 'automate_dashboard' === $active_tab ? 'is-active' : ''; ?>">📊 <?php echo esc_html( $t( 'لوحة AutoMate AI', 'AutoMate AI Dashboard' ) ); ?></a>
            </nav>

            <?php if ( 'outbox_agent' === $active_tab ) : ?>
                <?php
                if ( class_exists( 'SA_WhatsApp_Outbox_Admin' ) ) {
                    SA_WhatsApp_Outbox_Admin::render_tab( $outbox_notice );
                } else {
                    echo '<div class="sa-alert sa-alert--danger">' . esc_html( $t( 'تعذر تحميل وحدة Outbox & Agent.', 'Unable to load Outbox & Agent module.' ) ) . '</div>';
                }
                ?>
            <?php elseif ( 'automate_dashboard' === $active_tab ) : ?>
                <?php self::render_automate_dashboard( $automate_notice ); ?>
            <?php else : ?>
            <?php
            if ( class_exists( 'SA_Settings' ) ) {
                SA_Settings::render_save_notices( $t( '✅ تم حفظ إعدادات الواتساب والتحقق من تخزينها بنجاح.', '✅ WhatsApp settings saved and verified in database.' ) );
            } elseif ( function_exists( 'settings_errors' ) ) {
                settings_errors();
            }
            ?>
            <?php if ( $new_key_msg ) : ?>
                <div class="sa-alert sa-alert--success">
                    <strong><?php echo esc_html( $t( 'تم توليد مفتاح REST API الجديد بنجاح! انسخه الآن (لن يظهر مرة أخرى بعد تحديث الصفحة):', 'New REST API Key generated! Copy it now (it will not be shown again after reload):' ) ); ?></strong>
                    <div class="sa-code-box">
                        <code id="sa-new-wa-key-val"><?php echo esc_html( $new_key_msg ); ?></code>
                        <button type="button" class="sa-btn sa-btn--sm sa-copy-btn" data-copy-target="sa-new-wa-key-val">📋 <?php echo esc_html( $t( 'نسخ المفتاح', 'Copy Key' ) ); ?></button>
                    </div>
                </div>
            <?php endif; ?>

            <?php
            $meta_status     = self::get_meta_credentials_status();
            $pid_stat        = $meta_status['phone_number_id'];
            $waba_stat       = $meta_status['waba_id'];
            $app_id_stat     = $meta_status['app_id'];
            $config_id_stat  = $meta_status['config_id'];
            $tok_stat        = $meta_status['access_token'];
            $sec_stat        = $meta_status['app_secret'];
            $ver_stat        = $meta_status['graph_version'];
            $vt_stat         = $meta_status['verify_token'];
            $crypto_ok       = self::is_aes_256_gcm_supported();

            $pid_is_const       = ( 'wp-config' === $pid_stat['source'] );
            $waba_is_const      = ( 'wp-config' === $waba_stat['source'] );
            $app_id_is_const    = ( 'wp-config' === $app_id_stat['source'] );
            $config_id_is_const = ( 'wp-config' === $config_id_stat['source'] );
            $tok_is_const       = ( 'wp-config' === $tok_stat['source'] );
            $sec_is_const       = ( 'wp-config' === $sec_stat['source'] );
            $ver_is_const       = ( 'wp-config' === $ver_stat['source'] );

            $pid_display_val       = $pid_is_const ? '' : self::get_meta_credential_value( 'phone_number_id' );
            $waba_display_val      = $waba_is_const ? '' : self::get_meta_credential_value( 'waba_id' );
            $app_id_display_val    = $app_id_is_const ? '' : self::get_meta_credential_value( 'app_id' );
            $config_id_display_val = $config_id_is_const ? '' : self::get_meta_credential_value( 'config_id' );
            $coex_summary          = class_exists( 'SA_Meta_Embedded_Signup' )
                ? SA_Meta_Embedded_Signup::get_status_summary()
                : [ 'code' => 'not_connected', 'label' => $t( 'غير مربوط', 'Not Connected' ), 'desc' => '', 'css_class' => 'is-neutral', 'sync_window_open' => false, 'days_since_mobile' => null ];

            $webhook_url     = rest_url( 'smart-advisor/v1/meta-whatsapp/webhook' );
            $reply_api_url   = rest_url( 'smart-advisor/v1/whatsapp/reply' );
            $last_meta_test  = self::get_last_meta_connection_test();
            $wh_diag         = self::get_webhook_telemetry_summary();
            $outbox_tel      = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::get_latest_send_telemetry() : [ 'latest_send' => null, 'latest_error' => null ];
            $effective_mode  = self::resolve_effective_delivery_mode( $c );
            $wa_enabled      = ! empty( $c['enabled'] );
            $wh_enabled      = ! empty( $c['meta_webhook_enabled'] );
            $creds_ready     = $pid_stat['configured'] && $tok_stat['configured'] && empty( $tok_stat['decrypt_error'] );
            $sec_ready       = $sec_stat['configured'] && empty( $sec_stat['decrypt_error'] );
            $vt_ready        = $vt_stat['configured'] && empty( $vt_stat['decrypt_error'] );

            $fmt_ts = static function( $ts ) use ( $t ) {
                $val = absint( $ts );
                if ( ! $val ) {
                    return $t( 'لم يُسجل بعد', 'Not recorded yet' );
                }
                return function_exists( 'date_i18n' ) ? date_i18n( 'Y-m-d H:i', $val ) : gmdate( 'Y-m-d H:i', $val );
            };

            // Truthful Meta Connection tile (never fabricate "connected")
            if ( ! $creds_ready ) {
                $meta_tile_cls   = 'is-warning';
                $meta_tile_state = $t( 'بيانات ناقصة', 'Incomplete Credentials' );
                $meta_tile_desc  = $t( 'أكمل Phone Number ID وAccess Token ثم اختبر الاتصال.', 'Provide Phone Number ID and Access Token, then run Meta Connection test.' );
            } elseif ( is_array( $last_meta_test ) && ! empty( $last_meta_test['ok'] ) ) {
                $meta_tile_cls   = 'is-success';
                $http_s          = (int) ( $last_meta_test['http_status'] ?? 200 );
                $meta_tile_state = $t( "متصل وموثق (HTTP {$http_s})", "Connected & Verified (HTTP {$http_s})" );
                $meta_tile_desc  = ( ! empty( $last_meta_test['verified_name'] ) ? $last_meta_test['verified_name'] . ' — ' : '' )
                    . ( ! empty( $last_meta_test['display_phone_number'] ) ? $last_meta_test['display_phone_number'] : $t( 'تم التحقق', 'Verified' ) );
            } elseif ( is_array( $last_meta_test ) && empty( $last_meta_test['ok'] ) ) {
                $meta_tile_cls   = 'is-danger';
                $http_s          = (int) ( $last_meta_test['http_status'] ?? 0 );
                $meta_tile_state = $t( "فشل آخر اختبار (HTTP {$http_s})", "Last Test Failed (HTTP {$http_s})" );
                $meta_tile_desc  = (string) ( $last_meta_test['message'] ?? $t( 'راجع البيانات وأعد الاختبار.', 'Check credentials and re-test.' ) );
            } else {
                $meta_tile_cls   = 'is-primary';
                $meta_tile_state = $t( 'جاهز للفحص — لم يُختبر بعد', 'Ready — Not Tested Yet' );
                $meta_tile_desc  = $t( 'اضغط «اختبار اتصال Meta» بالأسفل للتحقق الفعلي.', 'Click "Test Meta Connection" below to verify live credentials.' );
            }

            $get_v   = $wh_diag['get_verify'] ?? null;
            $post_s  = $wh_diag['post_sig'] ?? null;
            $inb_ev  = $wh_diag['last_inbound'] ?? null;
            $wh_err  = $wh_diag['last_error'] ?? null;
            $ob_send = $outbox_tel['latest_send'] ?? null;
            $ob_err  = $outbox_tel['latest_error'] ?? null;

            $ai_cfg        = get_option( 'sa_config', [] );
            $ai_tests      = class_exists( 'SA_Settings' ) ? SA_Settings::get_last_provider_tests() : [];
            $cs_cfg        = class_exists( 'SA_Customer_Service_Settings' ) ? SA_Customer_Service_Settings::get_config() : [];
            $ai_configured = ! empty( $ai_cfg['gateway_url'] ) || ! empty( $ai_cfg['ollama_url'] ) || ! empty( $ai_cfg['api_key'] ) || ( defined( 'SA_GEMINI_API_KEY' ) && SA_GEMINI_API_KEY );
            $ai_tested_ok  = false;
            foreach ( (array) $ai_tests as $t_res ) {
                if ( ! empty( $t_res['ok'] ) ) {
                    $ai_tested_ok = true;
                    break;
                }
            }
            $has_traffic = ! empty( $inb_ev ) || ! empty( $ob_send );

            $badge_html = function( array $st ) use ( $t ) {
                if ( ! empty( $st['decrypt_error'] ) ) {
                    return '<span class="sa-badge sa-badge--danger">⚠️ ' . esc_html( $t( 'قاعدة البيانات (تعذر فك التشفير)', 'Database (Decryption Failed)' ) ) . '</span>';
                }
                if ( 'wp-config' === $st['source'] ) {
                    return '<span class="sa-badge sa-badge--success">🔒 ' . esc_html( $t( 'المصدر: wp-config.php', 'Source: wp-config.php' ) ) . '</span>';
                }
                if ( 'wp-config-fallback' === $st['source'] ) {
                    return '<span class="sa-badge sa-badge--warning">⚠️ ' . esc_html( $t( 'مصدر مؤقت: wp-config.php — تعذر إتمام النقل', 'Temporary: wp-config.php — migration pending' ) ) . '</span>';
                }
                if ( 'database' === $st['source'] ) {
                    return '<span class="sa-badge sa-badge--primary">🗄️ ' . esc_html( $t( 'المصدر: قاعدة البيانات', 'Source: Database' ) ) . '</span>';
                }
                if ( 'default' === $st['source'] ) {
                    return '<span class="sa-badge sa-badge--neutral">⚙️ ' . esc_html( $t( 'المصدر: الافتراضي (' . self::DEFAULT_META_GRAPH_VERSION . ')', 'Source: Default (' . self::DEFAULT_META_GRAPH_VERSION . ')' ) ) . '</span>';
                }
                return '<span class="sa-badge sa-badge--warning">❌ ' . esc_html( $t( 'غير مضبوط', 'Not Configured' ) ) . '</span>';
            };
            ?>

            <!-- 1. Connection Status Dashboard -->
            <section class="sa-card" aria-label="<?php echo esc_attr( $t( 'لوحة حالة الاتصال', 'Meta Connection & Webhook Status' ) ); ?>">
                <div class="sa-card-head">
                    <div class="sa-card-title-group">
                        <h2 class="sa-card-title">📡 <?php echo esc_html( $t( 'لوحة حالة الاتصال والتشغيل الفعلي', 'Meta Connection & Operational Status' ) ); ?></h2>
                        <p class="sa-card-desc"><?php echo esc_html( $t( 'تعرض هذه اللوحة الحالات المُتحقق منها فعلياً من الإعدادات، نتائج الفحص، وسجلات Webhook وOutbox.', 'Displays verified connection state, live Graph API diagnostics, Webhook verification telemetry, and Outbox delivery status.' ) ); ?></p>
                    </div>
                    <div class="sa-btn-row">
                        <button type="button" id="sa-wizard-show-btn" class="sa-btn sa-btn--sm" style="display:none;">🧭 <?php echo esc_html( $t( 'إظهار معالج الإعداد', 'Show Setup Guide' ) ); ?></button>
                        <a href="#sa-meta-test-section" class="sa-btn sa-btn--sm sa-btn--primary">⚡ <?php echo esc_html( $t( 'الانتقال لاختبار Meta', 'Jump to Meta Test' ) ); ?></a>
                    </div>
                </div>

                <div class="sa-status-grid">
                    <div class="sa-stat-tile <?php echo esc_attr( $meta_tile_cls ); ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'اتصال Meta Cloud API', 'Meta Connection' ) ); ?></span>
                        <span class="sa-stat-val"><?php echo esc_html( $meta_tile_state ); ?></span>
                        <span class="sa-stat-meta"><?php echo esc_html( $meta_tile_desc ); ?></span>
                    </div>

                    <div class="sa-stat-tile <?php echo ( $wa_enabled && $wh_enabled && $sec_ready && $vt_ready ) ? 'is-success' : 'is-warning'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'بوابة Webhook المباشرة', 'Webhook Status' ) ); ?></span>
                        <span class="sa-stat-val"><?php echo ( $wa_enabled && $wh_enabled ) ? esc_html( $t( '🟢 البوابة مفعّلة', '🟢 Gateway Active' ) ) : esc_html( $t( '⏸️ البوابة متوقفة', '⏸️ Gateway Paused' ) ); ?></span>
                        <span class="sa-stat-meta">
                            Verify Token: <?php echo esc_html( $vt_ready ? $t( 'مضبوط', 'Configured' ) : $t( 'ناقص', 'Missing' ) ); ?> |
                            App Secret: <?php echo esc_html( $sec_ready ? $t( 'مضبوط', 'Configured' ) : $t( 'ناقص', 'Missing' ) ); ?>
                        </span>
                    </div>

                    <div class="sa-stat-tile <?php echo is_array( $get_v ) ? ( ! empty( $get_v['ok'] ) ? 'is-success' : 'is-danger' ) : 'is-neutral'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'تحقق Webhook GET (Verify)', 'Webhook GET Verify' ) ); ?></span>
                        <span class="sa-stat-val">
                            <?php echo is_array( $get_v ) ? ( ! empty( $get_v['ok'] ) ? esc_html( $t( '✅ ناجح (200)', '✅ Verified (200)' ) ) : esc_html( $t( '❌ مرفوض (' . (int) $get_v['http_status'] . ')', '❌ Rejected (' . (int) $get_v['http_status'] . ')' ) ) ) : esc_html( $t( '⏳ لم يُختبر من Meta', '⏳ Awaiting Meta Verify' ) ); ?>
                        </span>
                        <span class="sa-stat-meta"><?php echo is_array( $get_v ) ? esc_html( $fmt_ts( $get_v['at'] ?? 0 ) . ' — ' . ( $get_v['summary'] ?? '' ) ) : esc_html( $t( 'ينتظر طلب Verify من Meta Developers.', 'Waiting for GET challenge from Meta Developers.' ) ); ?></span>
                    </div>

                    <div class="sa-stat-tile <?php echo is_array( $post_s ) ? ( ! empty( $post_s['ok'] ) ? 'is-success' : 'is-danger' ) : 'is-neutral'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'استقبال وتوقيع POST (HMAC)', 'Webhook POST Signature (HMAC)' ) ); ?></span>
                        <span class="sa-stat-val">
                            <?php echo is_array( $post_s ) ? ( ! empty( $post_s['ok'] ) ? esc_html( $t( '🔐 توقيع سليم (200)', '🔐 Valid Signature (200)' ) ) : esc_html( $t( '⚠️ رفض (' . (int) $post_s['http_status'] . ')', '⚠️ Rejected (' . (int) $post_s['http_status'] . ')' ) ) ) : esc_html( $t( '⏳ لا توجد أحداث POST', '⏳ No POST Events Yet' ) ); ?>
                        </span>
                        <span class="sa-stat-meta">
                            <?php
                            if ( is_array( $inb_ev ) ) {
                                echo esc_html( $t( 'آخر استقبال: ', 'Last inbound: ' ) . $fmt_ts( $inb_ev['at'] ?? 0 ) . ' (' . ( $inb_ev['summary'] ?? '' ) . ')' );
                            } elseif ( is_array( $post_s ) ) {
                                echo esc_html( $fmt_ts( $post_s['at'] ?? 0 ) . ' — ' . ( $post_s['summary'] ?? '' ) );
                            } else {
                                echo esc_html( $t( 'يُفحص X-Hub-Signature-256 تلقائياً عند وصول أحداث.', 'Validates X-Hub-Signature-256 automatically on incoming events.' ) );
                            }
                            ?>
                        </span>
                    </div>

                    <div class="sa-stat-tile <?php echo 'draft_only' === $effective_mode ? 'is-warning' : 'is-primary'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'حالة الإرسال الحالية', 'Message Delivery Mode' ) ); ?></span>
                        <span class="sa-stat-val"><?php echo 'draft_only' === $effective_mode ? esc_html( $t( '📋 وضع المسودة (مجاني)', '📋 Draft Mode (Manual)' ) ) : esc_html( $t( '⚡ إرسال آلي (Cloud API)', '⚡ Auto Send (Cloud API)' ) ); ?></span>
                        <span class="sa-stat-meta">
                            <?php
                            if ( is_array( $ob_send ) ) {
                                echo esc_html( $t( 'آخر إرسال #', 'Last Outbox #' ) . (int) $ob_send['id'] . ' (' . (string) $ob_send['status'] . '): ' . (string) ( $ob_send['sent_at'] ?: $ob_send['updated_at'] ) );
                            } else {
                                echo esc_html( $t( 'لم يتم تسجيل إرسال عبر Outbox بعد.', 'No Outbox dispatches recorded yet.' ) );
                            }
                            ?>
                        </span>
                    </div>

                    <div class="sa-stat-tile <?php echo is_array( $last_meta_test ) ? ( ! empty( $last_meta_test['ok'] ) ? 'is-success' : 'is-danger' ) : 'is-neutral'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'آخر اختبار اتصال Meta', 'Last Meta Connection Test' ) ); ?></span>
                        <span class="sa-stat-val"><?php echo is_array( $last_meta_test ) ? esc_html( $fmt_ts( $last_meta_test['tested_at'] ?? 0 ) ) : esc_html( $t( 'لم يُجرَ بعد', 'Not Run Yet' ) ); ?></span>
                        <span class="sa-stat-meta">
                            <?php echo is_array( $last_meta_test ) ? esc_html( 'Graph ' . ( $last_meta_test['graph_version'] ?? '' ) . ' | ' . $t( 'جودة: ', 'Quality: ' ) . ( $last_meta_test['quality_rating'] ?: '—' ) ) : esc_html( $t( 'استخدم زر الاختبار لتحديث الحالة.', 'Use Test Meta Connection button to update.' ) ); ?>
                        </span>
                    </div>

                    <div class="sa-stat-tile <?php echo ( is_array( $ob_err ) || is_array( $wh_err ) ) ? 'is-danger' : 'is-success'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'آخر خطأ مسجّل', 'Last Recorded Error' ) ); ?></span>
                        <span class="sa-stat-val">
                            <?php
                            if ( is_array( $ob_err ) ) {
                                echo esc_html( 'Outbox #' . (int) $ob_err['id'] . ' (' . (string) $ob_err['status'] . ')' );
                            } elseif ( is_array( $wh_err ) ) {
                                echo esc_html( 'Webhook HTTP ' . (int) ( $wh_err['http_status'] ?? 0 ) );
                            } else {
                                echo esc_html( $t( 'لا توجد أخطاء حديثة', 'No Recent Errors' ) );
                            }
                            ?>
                        </span>
                        <span class="sa-stat-meta">
                            <?php
                            if ( is_array( $ob_err ) ) {
                                echo esc_html( SA_WhatsApp_Outbox_Admin::redact_sensitive_text( (string) ( $ob_err['last_error'] ?? '' ) ) );
                            } elseif ( is_array( $wh_err ) ) {
                                echo esc_html( (string) ( $wh_err['summary'] ?? '' ) . ' — ' . $fmt_ts( $wh_err['at'] ?? 0 ) );
                            } else {
                                echo esc_html( $t( 'السجل خالٍ من أعطال الإرسال أو التوقيع المسجلة.', 'No delivery or signature errors logged.' ) );
                            }
                            ?>
                        </span>
                    </div>

                    <div class="sa-stat-tile <?php echo $crypto_ok ? 'is-success' : 'is-warning'; ?>">
                        <span class="sa-stat-label"><?php echo esc_html( $t( 'حماية الأسرار والتشفير', 'Secret Encryption' ) ); ?></span>
                        <span class="sa-stat-val"><?php echo $crypto_ok ? esc_html( $t( '🛡️ AES-256-GCM نشط', '🛡️ AES-256-GCM Active' ) ) : esc_html( $t( '⚠️ تشفير غير متاح', '⚠️ Encryption Unavailable' ) ); ?></span>
                        <span class="sa-stat-meta"><?php echo esc_html( $t( 'تُخزن الأسرار مشفّرة (autoload=false) ولا تُرسل للمتصفح.', 'Secrets are encrypted at rest (autoload=false) and never sent to browser.' ) ); ?></span>
                    </div>
                </div>
            </section>

            <!-- 2. Optional Skippable Guided Setup Wizard -->
            <section id="sa-setup-wizard" class="sa-card" aria-label="<?php echo esc_attr( $t( 'معالج الإعداد الإرشادي', 'Guided Setup Checklist' ) ); ?>">
                <div class="sa-card-head">
                    <div class="sa-card-title-group">
                        <h2 class="sa-card-title">🧭 <?php echo esc_html( $t( 'دليل الإعداد خطوة بخطوة (اختياري)', 'Step-by-Step Setup Checklist (Optional)' ) ); ?></h2>
                        <p class="sa-card-desc"><?php echo esc_html( $t( 'يتابع جاهزية كل مرحلة من البيانات المحفوظة فعلياً دون الكتابة فوق أي إعدادات سابقة.', 'Tracks live readiness from saved configuration without overwriting existing values.' ) ); ?></p>
                    </div>
                    <button type="button" id="sa-wizard-skip-btn" class="sa-btn sa-btn--sm"><?php echo esc_html( $t( 'تخطي وإخفاء الدليل', 'Hide Checklist' ) ); ?></button>
                </div>
                <div class="sa-wizard-steps">
                    <a href="#sa-meta-credentials-card" class="sa-wizard-step <?php echo ( $pid_stat['configured'] && $tok_stat['configured'] ) ? 'is-done' : 'is-warn'; ?>">
                        <span class="sa-wizard-num">1</span>
                        <div><strong><?php echo esc_html( $t( 'بيانات Meta والرقم', 'Meta Credentials' ) ); ?></strong><div class="sa-help">Phone Number ID &amp; Access Token</div></div>
                    </a>
                    <a href="#sa-meta-credentials-card" class="sa-wizard-step <?php echo $sec_ready ? 'is-done' : 'is-warn'; ?>">
                        <span class="sa-wizard-num">2</span>
                        <div><strong><?php echo esc_html( $t( 'توقيع الأمان (App Secret)', 'Security Signature (App Secret)' ) ); ?></strong><div class="sa-help"><?php echo esc_html( $t( 'للتحقق من رسائل Meta الواردة', 'Verifies X-Hub-Signature-256' ) ); ?></div></div>
                    </a>
                    <a href="#sa-webhook-section" class="sa-wizard-step <?php echo ( $vt_ready && is_array( $get_v ) && ! empty( $get_v['ok'] ) ) ? 'is-done' : ( $vt_ready ? '' : 'is-warn' ); ?>">
                        <span class="sa-wizard-num">3</span>
                        <div><strong><?php echo esc_html( $t( 'تجهيز Webhook', 'Configure Webhook' ) ); ?></strong><div class="sa-help">Callback URL &amp; Verify Token</div></div>
                    </a>
                    <a href="#sa-meta-test-section" class="sa-wizard-step <?php echo ( is_array( $last_meta_test ) && ! empty( $last_meta_test['ok'] ) ) ? 'is-done' : ''; ?>">
                        <span class="sa-wizard-num">4</span>
                        <div><strong><?php echo esc_html( $t( 'اختبار اتصال Meta', 'Test Meta Connection' ) ); ?></strong><div class="sa-help"><?php echo esc_html( $t( 'فحص قراءة آمن من Graph API', 'Read-only Graph API check' ) ); ?></div></div>
                    </a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor' ) ); ?>" class="sa-wizard-step <?php echo ( $ai_configured && $ai_tested_ok ) ? 'is-done' : ( $ai_configured ? '' : 'is-warn' ); ?>">
                        <span class="sa-wizard-num">5</span>
                        <div><strong><?php echo esc_html( $t( 'مزود الذكاء الاصطناعي', 'AI Engine Providers' ) ); ?></strong><div class="sa-help">Gateway → Ollama → Gemini</div></div>
                    </a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>" class="sa-wizard-step <?php echo ! empty( $cs_cfg['enabled'] ) ? 'is-done' : 'is-warn'; ?>">
                        <span class="sa-wizard-num">6</span>
                        <div><strong><?php echo esc_html( $t( 'شخصية الوكيل والسياسات', 'AI Agent Persona' ) ); ?></strong><div class="sa-help"><?php echo esc_html( $t( 'تجربة الرد داخل لوحة التحكم', 'Internal safe reply preview' ) ); ?></div></div>
                    </a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' ) ); ?>" class="sa-wizard-step <?php echo $has_traffic ? 'is-done' : ''; ?>">
                        <span class="sa-wizard-num">7</span>
                        <div><strong><?php echo esc_html( $t( 'الإرسال والاستقبال', 'Message Delivery' ) ); ?></strong><div class="sa-help"><?php echo esc_html( $t( 'مراقبة Inbox وOutbox', 'Monitor Inbox & Outbox logs' ) ); ?></div></div>
                    </a>
                </div>
            </section>

            <form method="post" action="options.php" class="sa-form-stack">
                <?php settings_fields( 'sa_whatsapp_group' ); ?>
                <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_sa_form_submit]" value="1">

                <!-- 2b. Meta Embedded Signup & WhatsApp Business App Coexistence -->
                <section id="sa-meta-coexistence-card" class="sa-card sa-coexistence-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">🤝 <?php echo esc_html( $t( 'الربط بالتعايش عبر Meta Embedded Signup', 'WhatsApp Business App Coexistence (Embedded Signup)' ) ); ?></h2>
                            <p class="sa-card-desc">
                                <?php echo $t(
                                    'اربط رقم WhatsApp Business الحالي على هاتفك مباشرة مع Cloud API دون فصل تطبيق الهاتف، مع تبادل الرمز في الخادم وتشفير جميع المفاتيح بمعيار <code>AES-256-GCM</code>.',
                                    'Connect your existing WhatsApp Business mobile app number to Cloud API without disconnecting the phone app. Token exchange runs server-side and stores credentials encrypted via <code>AES-256-GCM</code>.'
                                ); ?>
                            </p>
                        </div>
                        <span class="sa-stat-pill <?php echo esc_attr( $coex_summary['css_class'] ); ?>" id="sa_coexistence_status_badge">
                            <?php echo esc_html( $coex_summary['label'] ); ?>
                        </span>
                    </div>

                    <div class="sa-coexistence-meta-row">
                        <div class="sa-coexistence-desc">
                            <p style="margin:0 0 6px 0;"><strong><?php echo esc_html( $coex_summary['desc'] ); ?></strong></p>
                            <p class="sa-help" style="margin:0;">
                                <?php echo esc_html( $t( 'آخر نشاط مرصود من تطبيق الهاتف:', 'Last mobile app activity:' ) ); ?>
                                <strong><?php echo esc_html( $fmt_ts( $c['meta_last_mobile_activity_at'] ?? 0 ) ); ?></strong>
                                <?php if ( null !== $coex_summary['days_since_mobile'] ) : ?>
                                    (<?php echo esc_html( sprintf( $t( 'منذ %d يوم — حد Meta هو 14 يوماً', '%d day(s) ago — Meta 14-day rule' ), (int) $coex_summary['days_since_mobile'] ) ); ?>)
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="sa-btn-row">
                            <button type="button"
                                    id="sa_launch_whatsapp_signup_btn"
                                    class="sa-btn sa-btn--primary sa-connect-meta-btn"
                                    data-app-id="<?php echo esc_attr( SA_WhatsApp_Settings::get_meta_credential_value( 'app_id' ) ); ?>"
                                    data-config-id="<?php echo esc_attr( SA_WhatsApp_Settings::get_meta_credential_value( 'config_id' ) ); ?>"
                                    data-graph-version="<?php echo esc_attr( SA_WhatsApp_Settings::get_meta_credential_value( 'graph_version', self::DEFAULT_META_GRAPH_VERSION ) ); ?>"
                                    data-ajax-url="<?php echo esc_attr( admin_url( 'admin-ajax.php' ) ); ?>"
                                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'sa_meta_embedded_signup' ) ); ?>"
                                    data-sync-nonce="<?php echo esc_attr( wp_create_nonce( 'sa_meta_coexistence_sync' ) ); ?>"
                                    onclick="if (typeof window.launchWhatsAppSignup === 'function') { window.launchWhatsAppSignup(); } else { var b = document.getElementById('sa_embedded_signup_result'); if (b) { b.style.color = '#b91c1c'; b.textContent = '⚠️ <?php echo esc_js( $t( 'لم يتم تحميل ملف سا-أدمن المحدّث (sa-admin.js) بعد أو لا يزال مخزناً في الكاش؛ اضغط Ctrl+F5 وامسح كاش الموقع/المتصفح ثم أعد المحاولة.', 'Updated sa-admin.js script is cached or blocked. Press Ctrl+F5 and clear cache, then retry.' ) ); ?>'; } }"
                                    <?php disabled( ! ( $app_id_stat['configured'] && $config_id_stat['configured'] && $sec_ready && $crypto_ok ) ); ?>>
                                🔗 <?php echo esc_html( $t( 'ربط WhatsApp Business بالتعايش (Connect with Meta)', 'Connect WhatsApp Business App (Coexistence)' ) ); ?>
                            </button>
                            <?php if ( ! empty( $coex_summary['sync_window_open'] ) ) : ?>
                                <button type="button" class="sa-btn sa-btn--sm sa-coexistence-sync-btn" data-sync-type="history">🕘 <?php echo esc_html( $t( 'مزامنة سجل المحادثات (24 ساعة)', 'Sync Chat History (24h Window)' ) ); ?></button>
                                <button type="button" class="sa-btn sa-btn--sm sa-coexistence-sync-btn" data-sync-type="smb_app_state_sync">👥 <?php echo esc_html( $t( 'مزامنة جهات الاتصال', 'Sync Contacts' ) ); ?></button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div id="sa_embedded_signup_result" class="sa-help" aria-live="polite" style="margin:10px 0 12px 0;font-weight:600;min-height:20px;"></div>

                    <div class="sa-two-col">
                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_app_id">Meta App ID</label>
                                <?php echo $badge_html( $app_id_stat ); ?>
                            </div>
                            <input id="sa_meta_app_id" type="text" inputmode="numeric" pattern="[0-9]{5,32}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_app_id]" value="<?php echo esc_attr( $app_id_display_val ); ?>" placeholder="<?php echo esc_attr( $app_id_is_const ? $t( 'مُعرَّف عبر wp-config.php', 'Defined via wp-config.php' ) : '123456789012345' ); ?>" class="regular-text" dir="ltr" <?php disabled( $app_id_is_const ); ?>>
                            <p class="sa-help"><?php echo esc_html( $t( 'معرف التطبيق العام لتشغيل Facebook JS SDK (لا يُمرر App Secret إلى المتصفح أبداً).', 'Public Meta App ID for Facebook JS SDK (App Secret is never sent to browser).' ) ); ?></p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_config_id">Embedded Signup Config ID</label>
                                <?php echo $badge_html( $config_id_stat ); ?>
                            </div>
                            <input id="sa_meta_config_id" type="text" inputmode="numeric" pattern="[0-9]{5,32}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_config_id]" value="<?php echo esc_attr( $config_id_display_val ); ?>" placeholder="<?php echo esc_attr( $config_id_is_const ? $t( 'مُعرَّف عبر wp-config.php', 'Defined via wp-config.php' ) : '987654321098765' ); ?>" class="regular-text" dir="ltr" <?php disabled( $config_id_is_const ); ?>>
                            <p class="sa-help"><?php echo esc_html( $t( 'معرف التهيئة من Meta Developers > Facebook Login for Business (وضع Coexistence / whatsapp_business_app_onboarding).', 'Configuration ID from Meta Developers > Facebook Login for Business (Coexistence / whatsapp_business_app_onboarding).' ) ); ?></p>
                        </div>
                    </div>

                    <?php if ( ! ( $app_id_stat['configured'] && $config_id_stat['configured'] && $sec_ready ) ) : ?>
                        <div class="sa-alert sa-alert--warning" style="margin-top:10px;">
                            ℹ️ <?php echo esc_html( $t( 'لتفعيل زر «Connect with Meta»، احفظ أولاً Meta App ID وConfig ID وApp Secret (أو عرّفها عبر wp-config.php).', 'To enable "Connect with Meta", save Meta App ID, Config ID, and App Secret first (or define them via wp-config.php).' ) ); ?>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- 3. Meta WhatsApp Cloud API Credentials -->
                <section id="sa-meta-credentials-card" class="sa-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">🔐 <?php echo esc_html( $t( 'إعدادات Meta WhatsApp Cloud API', 'Meta WhatsApp Cloud API Settings' ) ); ?></h2>
                            <p class="sa-card-desc">
                                <?php echo $t(
                                    'تُعطى الأولوية لثوابت <code>wp-config.php</code> عند تعريفها، وتُحفظ الأسرار ومعرّفات الحسابات في قاعدة البيانات مشفرة بـ <code>AES-256-GCM</code> (<code>autoload = false</code>) دون إرسال الأسرار للمتصفح.',
                                    'Constants defined in <code>wp-config.php</code> take precedence. Secrets and account IDs are encrypted with <code>AES-256-GCM</code> (<code>autoload = false</code>); secrets are never echoed to HTML.'
                                ); ?>
                            </p>
                        </div>
                        <span class="sa-badge sa-badge--neutral"><?php echo esc_html( $t( 'المعرّف المعتمد: Phone Number ID', 'Primary Identifier: Phone Number ID' ) ); ?></span>
                    </div>

                    <?php if ( ! $crypto_ok ) : ?>
                        <div class="sa-alert sa-alert--warning">⚠️ <?php echo $t( 'امتداد AES-256-GCM غير متاح في بيئة PHP الحالية؛ لن يتم حفظ الأسرار في قاعدة البيانات ويمكنك استخدام ثوابت <code>wp-config.php</code> بدلاً منها.', 'AES-256-GCM extension is unavailable in this PHP runtime; secrets cannot be stored in DB and must be set via <code>wp-config.php</code> constants.' ); ?></div>
                    <?php endif; ?>

                    <div class="sa-two-col">
                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_phone_number_id">Phone Number ID</label>
                                <?php echo $badge_html( $pid_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_phone_number_id" type="text" inputmode="numeric" pattern="[0-9]{5,32}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_phone_number_id]" value="<?php echo esc_attr( $pid_display_val ); ?>" placeholder="<?php echo esc_attr( $pid_is_const ? $t( 'مُعرَّف عبر wp-config.php', 'Defined via wp-config.php' ) : $t( 'مثال: 100200300400500', 'e.g. 100200300400500' ) ); ?>" class="regular-text" dir="ltr" <?php disabled( $pid_is_const ); ?>>
                                <?php if ( ! $pid_is_const && '' !== $pid_display_val ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-copy-btn" data-copy-target="sa_meta_phone_number_id">📋 <?php echo esc_html( $t( 'نسخ', 'Copy' ) ); ?></button>
                                <?php endif; ?>
                            </div>
                            <p class="sa-help">
                                <?php echo esc_html( $t( 'معرّف رقم الهاتف من لوحة Meta Developers (يُحفظ مشفراً بـ AES-256-GCM في SecretVault).', 'Phone Number ID from Meta Developers (encrypted at rest via AES-256-GCM SecretVault).' ) ); ?>
                                <?php if ( $pid_is_const ) : ?> <?php echo $t( 'تُطبّق قيمة <code>SA_META_WA_PHONE_NUMBER_ID</code> تلقائياً.', '<code>SA_META_WA_PHONE_NUMBER_ID</code> is active.' ); ?><?php endif; ?>
                            </p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_waba_id">WABA ID</label>
                                <?php echo $badge_html( $waba_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_waba_id" type="text" inputmode="numeric" pattern="[0-9]{5,32}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_waba_id]" value="<?php echo esc_attr( $waba_display_val ); ?>" placeholder="<?php echo esc_attr( $waba_is_const ? $t( 'مُعرَّف عبر wp-config.php', 'Defined via wp-config.php' ) : $t( 'يُملأ تلقائياً عند الربط بالتعايش...', 'Populated automatically by Embedded Signup...' ) ); ?>" class="regular-text" dir="ltr" <?php disabled( $waba_is_const ); ?>>
                            </div>
                            <p class="sa-help"><?php echo esc_html( $t( 'معرّف حساب واتساب للأعمال (يُحفظ مشفراً بـ AES-256-GCM لاشتراك الـ Webhooks).', 'WhatsApp Business Account ID (encrypted via AES-256-GCM for WABA webhook subscription).' ) ); ?></p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_graph_version">Graph API Version</label>
                                <?php echo $badge_html( $ver_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_graph_version" type="text" pattern="v[0-9]{1,2}\.[0-9]{1,2}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_graph_version]" value="<?php echo esc_attr( $ver_is_const ? '' : (string) ( $c['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION ) ); ?>" placeholder="<?php echo esc_attr( $ver_is_const ? $t( 'مُعرَّف عبر wp-config.php', 'Defined via wp-config.php' ) : self::DEFAULT_META_GRAPH_VERSION ); ?>" dir="ltr" style="max-width:180px;" <?php disabled( $ver_is_const ); ?>>
                            </div>
                            <p class="sa-help"><?php echo $t( 'إصدار واجهة Graph API القياسي (مثل <code>v23.0</code> أو <code>v27.0</code>).', 'Standard Meta Graph API version (e.g., <code>v23.0</code> or <code>v27.0</code>).' ); ?></p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_access_token">Access Token</label>
                                <?php echo $badge_html( $tok_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_access_token" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_access_token]" value="" placeholder="<?php echo esc_attr( $tok_stat['db_saved'] ? $t( 'محفوظ — اتركه فارغاً للإبقاء عليه', 'Saved — leave blank to keep current' ) : $t( 'أدخل System User Permanent Token...', 'Enter System User Permanent Token...' ) ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password" <?php disabled( $tok_is_const ); ?>>
                            </div>
                            <div class="sa-btn-row">
                                <?php if ( ! $tok_is_const ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-meta-toggle-secret" data-target="sa_meta_access_token"><?php echo esc_html( $t( 'إظهار', 'Show' ) ); ?></button>
                                <?php endif; ?>
                                <?php if ( ! $tok_is_const && $tok_stat['db_saved'] ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-meta-change-secret" data-target="sa_meta_access_token"><?php echo esc_html( $t( 'تغيير Access Token', 'Change Access Token' ) ); ?></button>
                                    <label class="sa-help" style="display:inline-flex;align-items:center;gap:6px;color:#b91c1c;cursor:pointer;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_access_token]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_access_token">
                                        <?php echo esc_html( $t( 'حذف Access Token المحفوظ', 'Delete Saved Access Token' ) ); ?>
                                    </label>
                                <?php elseif ( $tok_is_const && $tok_stat['db_saved'] ) : ?>
                                    <label class="sa-help" style="display:inline-flex;align-items:center;gap:6px;color:#b91c1c;cursor:pointer;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_access_token]" value="1">
                                        <?php echo esc_html( $t( 'حذف النسخة الاحتياطية في قاعدة البيانات', 'Delete DB Backup Copy' ) ); ?>
                                    </label>
                                <?php endif; ?>
                            </div>
                            <p class="sa-help">
                                <?php if ( $tok_is_const ) : ?>
                                    <?php echo $t( 'يُستخدم حالياً ثابت <code>SA_META_WA_ACCESS_TOKEN</code> من <code>wp-config.php</code>.', 'Currently managed via <code>SA_META_WA_ACCESS_TOKEN</code> in <code>wp-config.php</code>.' ); ?>
                                <?php elseif ( ! empty( $tok_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ <?php echo esc_html( $t( 'تعذر فك تشفير القيمة المحفوظة (ربما تغيرت مفاتيح WordPress). أدخل Token جديداً أو احذفه.', 'Unable to decrypt saved Access Token (salts may have changed). Enter a new token or delete it.' ) ); ?>
                                <?php elseif ( $tok_stat['db_saved'] ) : ?>
                                    ✅ <?php echo esc_html( $t( 'محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false) ولا يُرسل للمتصفح أبداً. زر الإظهار يعرض النص الجديد الذي تكتبه فقط.', 'Encrypted and stored in DB (AES-256-GCM, autoload=false); never sent to browser. Show only reveals newly typed input.' ) ); ?>
                                <?php else : ?>
                                    <?php echo esc_html( $t( 'يُنصح باستخدام System User Permanent Token من Meta Business Manager.', 'Recommended: System User Permanent Token from Meta Business Manager.' ) ); ?>
                                <?php endif; ?>
                            </p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_app_secret">App Secret</label>
                                <?php echo $badge_html( $sec_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_app_secret" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_app_secret]" value="" placeholder="<?php echo esc_attr( $sec_stat['db_saved'] ? $t( 'محفوظ — اتركه فارغاً للإبقاء عليه', 'Saved — leave blank to keep current' ) : $t( 'أدخل App Secret من إعدادات تطبيق Meta...', 'Enter App Secret from Meta App Settings...' ) ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password" <?php disabled( $sec_is_const ); ?>>
                            </div>
                            <div class="sa-btn-row">
                                <?php if ( ! $sec_is_const ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-meta-toggle-secret" data-target="sa_meta_app_secret"><?php echo esc_html( $t( 'إظهار', 'Show' ) ); ?></button>
                                <?php endif; ?>
                                <?php if ( ! $sec_is_const && $sec_stat['db_saved'] ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-meta-change-secret" data-target="sa_meta_app_secret"><?php echo esc_html( $t( 'تغيير App Secret', 'Change App Secret' ) ); ?></button>
                                    <label class="sa-help" style="display:inline-flex;align-items:center;gap:6px;color:#b91c1c;cursor:pointer;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_app_secret]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_app_secret">
                                        <?php echo esc_html( $t( 'حذف App Secret المحفوظ', 'Delete Saved App Secret' ) ); ?>
                                    </label>
                                <?php elseif ( $sec_is_const && $sec_stat['db_saved'] ) : ?>
                                    <label class="sa-help" style="display:inline-flex;align-items:center;gap:6px;color:#b91c1c;cursor:pointer;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_app_secret]" value="1">
                                        <?php echo esc_html( $t( 'حذف النسخة الاحتياطية في قاعدة البيانات', 'Delete DB Backup Copy' ) ); ?>
                                    </label>
                                <?php endif; ?>
                            </div>
                            <p class="sa-help">
                                <?php if ( $sec_is_const ) : ?>
                                    <?php echo $t( 'يُستخدم حالياً ثابت <code>SA_META_WA_APP_SECRET</code> من <code>wp-config.php</code> للتحقق من توقيع Webhook.', 'Currently managed via <code>SA_META_WA_APP_SECRET</code> in <code>wp-config.php</code>.' ); ?>
                                <?php elseif ( ! empty( $sec_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ <?php echo esc_html( $t( 'تعذر فك تشفير App Secret المحفوظ. أدخل قيمة جديدة أو احذفه.', 'Unable to decrypt saved App Secret. Enter a new value or delete it.' ) ); ?>
                                <?php elseif ( $sec_stat['db_saved'] ) : ?>
                                    ✅ <?php echo esc_html( $t( 'محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false) ولا يُرسل للمتصفح أبداً.', 'Encrypted and stored in DB (AES-256-GCM, autoload=false); never sent to browser.' ) ); ?>
                                <?php else : ?>
                                    <?php echo $t( 'مطلوب للتحقق من ترويسة <code>X-Hub-Signature-256</code> في إشعارات Webhook الواردة.', 'Required to validate <code>X-Hub-Signature-256</code> on inbound Webhook payloads.' ); ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>

                    <!-- Interactive Meta Connection Test Panel -->
                    <div id="sa-meta-test-section" class="sa-test-panel <?php echo is_array( $last_meta_test ) ? ( ! empty( $last_meta_test['ok'] ) ? 'is-success' : 'is-error' ) : ''; ?>">
                        <div class="sa-btn-row" style="justify-content:space-between;">
                            <div class="sa-btn-row">
                                <button type="button" id="sa_test_meta_btn" class="sa-btn sa-btn--primary" data-nonce="<?php echo esc_attr( wp_create_nonce( 'sa_test_meta_connection' ) ); ?>" data-ajaxurl="<?php echo esc_attr( admin_url( 'admin-ajax.php' ) ); ?>"><?php echo esc_html( $t( 'اختبار اتصال Meta', 'Test Meta Connection' ) ); ?></button>
                                <span id="sa_test_meta_result" style="font-weight:700;font-size:13px;" aria-live="polite">
                                    <?php
                                    if ( is_array( $last_meta_test ) && ! empty( $last_meta_test['message'] ) ) {
                                        echo ( ! empty( $last_meta_test['ok'] ) ? '✅ ' : '❌ ' ) . esc_html( (string) $last_meta_test['message'] );
                                    } else {
                                        echo esc_html( $t( 'اضغط للاختبار الفوري للقيم المحفوظة (قراءة فقط — لا يرسل رسائل عملاء).', 'Click to test saved credentials (read-only Graph API call; sends no customer messages).' ) );
                                    }
                                    ?>
                                </span>
                            </div>
                        </div>
                        <div class="sa-test-kv-grid">
                            <div class="sa-kv-box"><div class="sa-kv-k">HTTP Status</div><div class="sa-kv-v" id="sa_meta_kv_http"><?php echo ! empty( $last_meta_test['http_status'] ) ? esc_html( 'HTTP ' . (int) $last_meta_test['http_status'] ) : '—'; ?></div></div>
                            <div class="sa-kv-box"><div class="sa-kv-k">Graph Version</div><div class="sa-kv-v" id="sa_meta_kv_graph"><?php echo esc_html( (string) ( $last_meta_test['graph_version'] ?? ( $ver_stat['value'] ?: self::DEFAULT_META_GRAPH_VERSION ) ) ); ?></div></div>
                            <div class="sa-kv-box"><div class="sa-kv-k">Verified Name</div><div class="sa-kv-v" id="sa_meta_kv_name"><?php echo esc_html( (string) ( $last_meta_test['verified_name'] ?? '—' ) ?: '—' ); ?></div></div>
                            <div class="sa-kv-box"><div class="sa-kv-k">Display Phone Number</div><div class="sa-kv-v" id="sa_meta_kv_phone" dir="ltr"><?php echo esc_html( (string) ( $last_meta_test['display_phone_number'] ?? '—' ) ?: '—' ); ?></div></div>
                            <div class="sa-kv-box"><div class="sa-kv-k">Quality Rating</div><div class="sa-kv-v" id="sa_meta_kv_quality"><?php echo esc_html( (string) ( $last_meta_test['quality_rating'] ?? '—' ) ?: '—' ); ?></div></div>
                            <div class="sa-kv-box"><div class="sa-kv-k"><?php echo esc_html( $t( 'وقت الاختبار', 'Tested At' ) ); ?></div><div class="sa-kv-v" id="sa_meta_kv_time"><?php echo is_array( $last_meta_test ) ? esc_html( $fmt_ts( $last_meta_test['tested_at'] ?? 0 ) ) : '—'; ?></div></div>
                        </div>
                    </div>
                </section>

                <!-- 4. Dedicated Webhook Section -->
                <section id="sa-webhook-section" class="sa-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">🔗 <?php echo esc_html( $t( 'إعدادات Webhook واستقبال الأحداث من Meta', 'Webhook Status & Meta Event Verification' ) ); ?></h2>
                            <p class="sa-card-desc">
                                <?php echo $t(
                                    'يتحقق Meta من Webhook بطريقتين: طلب <code>GET</code> عبر <strong>Verify Token</strong>، ثم طلبات <code>POST</code> الواردة الموقّعة عبر <strong>App Secret</strong>.',
                                    'Meta verifies webhooks in two stages: <code>GET</code> challenge via <strong>Verify Token</strong>, followed by signed <code>POST</code> events via <strong>App Secret</strong>.'
                                ); ?>
                            </p>
                        </div>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor-diagnostics' ) ); ?>" class="sa-btn sa-btn--sm">🩺 <?php echo esc_html( $t( 'عرض أحداث Webhook في السجل', 'View Webhook Diagnostics' ) ); ?></a>
                    </div>

                    <div class="sa-form-stack">
                        <div class="sa-field">
                            <div class="sa-field-top">
                                <span class="sa-field-label"><?php echo esc_html( $t( 'Callback URL (عنوان الاستدعاء الثابت)', 'Callback URL (Fixed REST Endpoint)' ) ); ?></span>
                                <span class="sa-badge sa-badge--primary"><?php echo esc_html( $t( 'REST Endpoint ثابت', 'Static REST Endpoint' ) ); ?></span>
                            </div>
                            <div class="sa-code-box">
                                <code id="sa-meta-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
                                <button type="button" class="sa-btn sa-btn--sm sa-copy-btn" data-copy-target="sa-meta-webhook-url">📋 <?php echo esc_html( $t( 'نسخ الرابط', 'Copy URL' ) ); ?></button>
                            </div>
                            <p class="sa-help"><?php echo $t( 'انسخ هذا الرابط كما هو في Meta Developers &gt; WhatsApp &gt; Configuration &gt; Webhook (وتأكد من تفعيل اشتراك <code>messages</code> و<code>smb_message_echoes</code>).', 'Copy this URL into Meta Developers &gt; WhatsApp &gt; Configuration &gt; Webhook and subscribe to <code>messages</code> and <code>smb_message_echoes</code>.' ); ?></p>
                        </div>

                        <div class="sa-field">
                            <div class="sa-field-top">
                                <label class="sa-field-label" for="sa_meta_verify_token">Verify Token (Webhook)</label>
                                <?php echo $badge_html( $vt_stat ); ?>
                            </div>
                            <div class="sa-input-row">
                                <input id="sa_meta_verify_token" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_verify_token]" value="" placeholder="<?php echo esc_attr( $vt_stat['db_saved'] ? $t( 'محفوظ — اتركه فارغاً للإبقاء عليه', 'Saved — leave blank to keep current' ) : $t( 'أدخل نفس Verify Token المسجل في Meta...', 'Enter the Verify Token configured in Meta...' ) ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password">
                            </div>
                            <div class="sa-btn-row">
                                <button type="button" class="sa-btn sa-btn--sm sa-meta-toggle-secret" data-target="sa_meta_verify_token"><?php echo esc_html( $t( 'إظهار', 'Show' ) ); ?></button>
                                <button type="button" class="sa-btn sa-btn--sm" id="sa-meta-generate-verify-token">🎲 <?php echo esc_html( $t( 'توليد رمز قوي', 'Generate Strong Token' ) ); ?></button>
                                <button type="button" class="sa-btn sa-btn--sm" id="sa-meta-copy-verify-token">📋 <?php echo esc_html( $t( 'نسخ الرمز المكتوب', 'Copy Typed Token' ) ); ?></button>
                                <?php if ( $vt_stat['db_saved'] ) : ?>
                                    <button type="button" class="sa-btn sa-btn--sm sa-meta-change-secret" data-target="sa_meta_verify_token"><?php echo esc_html( $t( 'تغيير Verify Token', 'Change Verify Token' ) ); ?></button>
                                    <label class="sa-help" style="display:inline-flex;align-items:center;gap:6px;color:#b91c1c;cursor:pointer;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_verify_token]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_verify_token">
                                        <?php echo esc_html( $t( 'حذف Verify Token المحفوظ', 'Delete Saved Verify Token' ) ); ?>
                                    </label>
                                <?php endif; ?>
                            </div>
                            <p class="sa-help">
                                <?php if ( 'wp-config-fallback' === $vt_stat['source'] ) : ?>
                                    ⚠️ <?php echo $t( 'الرمز الحالي يعمل مؤقتاً من <code>wp-config.php</code> لأن نقله المشفّر لم يكتمل. أدخل الرمز الحالي هنا واحفظه لإتمام النقل.', 'Currently active via temporary <code>wp-config.php</code> fallback. Enter and save the token here to complete encrypted migration.' ); ?>
                                <?php elseif ( ! empty( $vt_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ <?php echo esc_html( $t( 'تعذر فك تشفير Verify Token المحفوظ. أدخل القيمة من جديد أو احذفه.', 'Unable to decrypt saved Verify Token. Re-enter a new value or delete it.' ) ); ?>
                                <?php elseif ( $vt_stat['db_saved'] ) : ?>
                                    ✅ <?php echo esc_html( $t( 'محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false). لا يُرسل الرمز المحفوظ إلى المتصفح؛ اترك الحقل فارغاً للإبقاء عليه، أو ولّد رمزاً جديداً ثم انسخه قبل الحفظ.', 'Encrypted in DB (AES-256-GCM, autoload=false) and never sent to browser. Leave blank to keep, or generate a new token and copy it before saving.' ) ); ?>
                                <?php else : ?>
                                    <?php echo esc_html( $t( 'أدخل رمز التحقق الذي ستستخدمه في Meta Developers > WhatsApp > Configuration، أو ولّد رمزاً قوياً من الزر أعلاه ثم احفظ الإعدادات.', 'Enter the Verify Token for Meta Developers > WhatsApp > Configuration, or generate a strong token above and save settings.' ) ); ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                </section>

                <!-- 5. Operational Delivery & Coexistence Settings -->
                <section class="sa-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">⚡ <?php echo esc_html( $t( 'التشغيل العام وبوابة التسليم الهجين', 'Message Delivery & Hybrid Coexistence Controls' ) ); ?></h2>
                            <p class="sa-card-desc"><?php echo esc_html( $t( 'تحكم في تفعيل القناة، وضع الإرسال الآلي مقابل المسودات المجانية، وبطاقات المنتجات التفاعلية.', 'Configure channel activation, automated Cloud API vs. draft delivery mode, and interactive product cards.' ) ); ?></p>
                        </div>
                    </div>

                    <div class="sa-two-col">
                        <div class="sa-field">
                            <span class="sa-field-label"><?php echo esc_html( $t( 'تفعيل قنوات الرد', 'Channel Activation' ) ); ?></span>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked( $c['enabled'], 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'تفعيل نظام الواتساب بالكامل', 'Enable WhatsApp System' ) ); ?></strong><br><span class="sa-help"><?php echo esc_html( $t( 'المفتاح العام لتشغيل استجابة الواتساب.', 'Master switch for WhatsApp AI response handling.' ) ); ?></span></span>
                            </label>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[meta_webhook_enabled]" value="1" <?php checked( $c['meta_webhook_enabled'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'تفعيل بوابة Meta Cloud API المباشرة', 'Enable Direct Meta Cloud API Gateway' ) ); ?></strong><br><span class="sa-help"><?php echo esc_html( $t( 'السماح بالرد عبر نقطة Webhook المباشرة (مستقل عن AutoMate).', 'Allow automated replies through the direct Meta Webhook endpoint.' ) ); ?></span></span>
                            </label>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[meta_send_product_cards]" value="1" <?php checked( $c['meta_send_product_cards'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'إرسال بطاقات المنتجات بالصور والأزرار', 'Send Rich Product Cards (Image & CTA Button)' ) ); ?></strong><br><span class="sa-help"><?php echo esc_html( $t( 'إرسال بطاقة صورة + سعر + زر عرض المنتج عبر Cloud API عند توفر منتجات.', 'Send interactive product cards with image, price, and URL CTA via Cloud API.' ) ); ?></span></span>
                            </label>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[agent_core_enabled]" value="1" <?php checked( $c['agent_core_enabled'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'تفعيل نواة الوكيل الهجين (Agent Core)', 'Enable Hybrid AI Agent Core' ) ); ?></strong><br><span class="sa-help"><?php echo esc_html( $t( 'توجيه النوايا المعقدة ومقارنة المنتجات مع المسار الاحتياطي المحلي.', 'Routes complex intents and product comparisons with deterministic WooCommerce tools.' ) ); ?></span></span>
                            </label>
                        </div>

                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa_wa_bot_name"><?php echo esc_html( $t( 'اسم البوت', 'Assistant Display Name' ) ); ?></label>
                                <input id="sa_wa_bot_name" type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[bot_name]" value="<?php echo esc_attr( $c['bot_name'] ); ?>">
                            </div>

                            <div class="sa-field">
                                <label class="sa-field-label" for="sa_wa_biz_number"><?php echo esc_html( $t( 'رقم الواتساب لاستقبال الرسائل (بدون +)', 'Business WhatsApp Number (without +)' ) ); ?></label>
                                <input id="sa_wa_biz_number" type="tel" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[whatsapp_number]" value="<?php echo esc_attr( $c['whatsapp_number'] ); ?>" placeholder="967777123456" dir="ltr">
                                <p class="sa-help"><?php echo esc_html( $t( 'يُستخدم لحماية صدى الرقم ومنع الرد التلقائي على رسائل المتجر نفسه.', 'Used for echo-loop protection so the bot never replies to your own outbound business messages.' ) ); ?></p>
                            </div>

                            <div class="sa-field">
                                <label class="sa-field-label" for="sa_wa_delivery_mode"><?php echo esc_html( $t( 'وضع التسليم والرد', 'Message Delivery Mode' ) ); ?></label>
                                <select id="sa_wa_delivery_mode" class="sa-select-full" name="<?php echo esc_attr( self::OPTION ); ?>[meta_delivery_mode]">
                                    <option value="auto_api" <?php selected( $c['meta_delivery_mode'] ?? 'auto_api', 'auto_api' ); ?>><?php echo esc_html( $t( 'آلي فوري عبر API (مع بطاقات وصور وأزرار)', 'Auto Instant via Cloud API (with product cards & buttons)' ) ); ?></option>
                                    <option value="draft_only" <?php selected( $c['meta_delivery_mode'] ?? 'auto_api', 'draft_only' ); ?>><?php echo esc_html( $t( 'مسودة مجانية فقط (تُجهز في Outbox للنسخ والرد من هاتفك)', 'Draft Only (saved in Outbox for manual copy & reply)' ) ); ?></option>
                                    <option value="schedule_hybrid" <?php selected( $c['meta_delivery_mode'] ?? 'auto_api', 'schedule_hybrid' ); ?>><?php echo esc_html( $t( 'هجين مجدول (مسودة مجانية نهاراً + إرسال آلي ليلاً وخارج الدوام)', 'Scheduled Hybrid (Drafts during business hours + Auto API after hours)' ) ); ?></option>
                                </select>
                                <p class="sa-help"><?php echo $t( 'في الوضع الهجين أو المسودة، يلتقط النظام صدى ردك من الهاتف (<code>smb_message_echoes</code>) ليغلق المسودة تلقائياً.', 'In Hybrid or Draft mode, business phone replies (<code>smb_message_echoes</code>) automatically close pending drafts.' ); ?></p>
                            </div>

                            <div class="sa-field">
                                <span class="sa-field-label"><?php echo esc_html( $t( 'ساعات الدوام للوضع الهجين', 'Hybrid Mode Business Hours' ) ); ?></span>
                                <div class="sa-input-row">
                                    <span><?php echo esc_html( $t( 'من', 'From' ) ); ?></span>
                                    <input type="time" name="<?php echo esc_attr( self::OPTION ); ?>[hybrid_day_start]" value="<?php echo esc_attr( $c['hybrid_day_start'] ?? '09:00' ); ?>">
                                    <span><?php echo esc_html( $t( 'إلى', 'To' ) ); ?></span>
                                    <input type="time" name="<?php echo esc_attr( self::OPTION ); ?>[hybrid_day_end]" value="<?php echo esc_attr( $c['hybrid_day_end'] ?? '21:00' ); ?>">
                                </div>
                                <p class="sa-help"><?php echo esc_html( $t( 'بتوقيت WordPress: داخل هذه الساعات تُحفظ الردود كمسودة، وخارجها تُرسل آلياً عبر API.', 'WordPress timezone: replies are held as drafts inside this window and sent via Cloud API outside it.' ) ); ?></p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- 6. Skills & AutoMate AI Cooperation -->
                <div class="sa-two-col">
                    <section class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">🧩 <?php echo esc_html( $t( 'المهارات المسموحة وتنسيق الروابط', 'Allowed Skills & Link Formatting' ) ); ?></h2>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <span class="sa-field-label"><?php echo esc_html( $t( 'مهارات الرد التلقائي', 'Automated Reply Skills' ) ); ?></span>
                                <div class="sa-check-grid">
                                    <label class="sa-check-item"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][greeting]" value="1" <?php checked( $c['skills']['greeting'], 1 ); ?>> <span><?php echo esc_html( $t( 'التحية والترحيب', 'Greeting & Welcome' ) ); ?></span></label>
                                    <label class="sa-check-item"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][product_search]" value="1" <?php checked( $c['skills']['product_search'], 1 ); ?>> <span><?php echo esc_html( $t( 'البحث عن منتجات', 'Product Search' ) ); ?></span></label>
                                    <label class="sa-check-item"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][offers]" value="1" <?php checked( $c['skills']['offers'], 1 ); ?>> <span><?php echo esc_html( $t( 'العروض والتخفيضات', 'Offers & Discounts' ) ); ?></span></label>
                                </div>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa_wa_reply_mode"><?php echo esc_html( $t( 'طريقة إرسال الروابط النصية', 'Text Link Formatting' ) ); ?></label>
                                <select id="sa_wa_reply_mode" class="sa-select-full" name="<?php echo esc_attr( self::OPTION ); ?>[reply_mode]">
                                    <option value="text_only" <?php selected( $c['reply_mode'], 'text_only' ); ?>><?php echo esc_html( $t( 'نص فقط', 'Text Only' ) ); ?></option>
                                    <option value="single_link" <?php selected( $c['reply_mode'], 'single_link' ); ?>><?php echo esc_html( $t( 'رابط واحد فقط (الأفضل للصورة)', 'Single Link (Best for Preview)' ) ); ?></option>
                                    <option value="multi_link" <?php selected( $c['reply_mode'], 'multi_link' ); ?>><?php echo esc_html( $t( 'روابط متعددة', 'Multiple Links' ) ); ?></option>
                                </select>
                            </div>
                        </div>
                    </section>

                    <section class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">🤝 <?php echo esc_html( $t( 'التعاون مع AutoMate AI والذاكرة', 'AutoMate AI Cooperation & Memory' ) ); ?></h2>
                                <p class="sa-card-desc"><?php echo esc_html( $t( 'الإضافة توفر بيانات WooCommerce وخلاصة الذاكرة الدائمة بموافقة العميل فقط، ولا تحفظ سجل المحادثة الحي في هذا المسار.', 'Provides verified WooCommerce catalog data and consent-scoped memory sync to AutoMate AI without storing live chat logs here.' ) ); ?></p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[integration_enabled]" value="1" <?php checked( $c['integration_enabled'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'تفعيل واجهات التعاون مع AutoMate AI', 'Enable AutoMate AI Cooperation Endpoints' ) ); ?></strong></span>
                            </label>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[memory_sync_enabled]" value="1" <?php checked( $c['memory_sync_enabled'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'مزامنة خلاصة ذاكرة العميل (بموافقة العميل فقط)', 'Customer Memory Summary Sync (Consent Required)' ) ); ?></strong></span>
                            </label>
                            <label class="sa-check-item">
                                <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[knowledge_enabled]" value="1" <?php checked( $c['knowledge_enabled'] ?? 1, 1 ); ?>>
                                <span><strong><?php echo esc_html( $t( 'السماح باسترجاع معرفة المتجر والمنتجات والسياسات', 'Allow Store Knowledge & Product Catalog Retrieval' ) ); ?></strong></span>
                            </label>
                        </div>
                    </section>
                </div>

                <!-- 7. Collapsible Advanced Technical Settings -->
                <details class="sa-accordion">
                    <summary>🛠️ <?php echo esc_html( $t( 'إعدادات متقدمة (مفتاح REST API، التبريد، الاحتفاظ، وروابط التكامل)', 'Advanced Technical Settings (REST API Key, Cooldown, Retention, Endpoints)' ) ); ?></summary>
                    <div class="sa-accordion-body">
                        <div class="sa-two-col">
                            <div class="sa-form-stack">
                                <div class="sa-field">
                                    <span class="sa-field-label" style="margin-bottom:4px;">🛡️ <?php echo esc_html( $t( 'إدارة المحادثات ومنع الرد (Echo & Freeze Rules)', 'Conversation Management & Freeze Rules' ) ); ?></span>
                                    <label class="sa-check-item" style="margin-bottom:8px;">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[meta_phone_echo_pause_enabled]" value="1" <?php checked( $c['meta_phone_echo_pause_enabled'] ?? 1, 1 ); ?>>
                                        <span><strong><?php echo esc_html( $t( 'تجميد الرد الآلي مؤقتاً عند التدخل اليدوي من الهاتف (smb_message_echoes)', 'Pause AI Auto-Replies During Mobile Echo Cooldown' ) ); ?></strong></span>
                                    </label>
                                    <label class="sa-field-label" for="sa_wa_echo_cd"><?php echo esc_html( $t( 'مهلة التوقف بعد ردك من الهاتف (دقائق)', 'Phone Echo Cooldown (Minutes)' ) ); ?></label>
                                    <input id="sa_wa_echo_cd" type="number" min="1" max="120" name="<?php echo esc_attr( self::OPTION ); ?>[meta_phone_echo_cooldown_min]" value="<?php echo esc_attr( $c['meta_phone_echo_cooldown_min'] ?? 15 ); ?>" style="max-width:140px;">
                                    <p class="sa-help"><?php echo esc_html( $t( 'عندما ترد من تطبيق واتساب للأعمال على هاتفك، تتحول ردود الوكيل لنفس العميل إلى مسودة لمدة هذه الدقائق كي لا يقاطعك. في تطبيق AutoMate AI أيضاً تُجمَّد المحادثة مستقلاً بالمدة المحددة لكل تطبيق ومحادثة.', 'When a human agent replies from WhatsApp Business app, AI replies to that customer switch to drafts during this cooldown. AutoMate AI also freezes per conversation independently.' ) ); ?></p>
                                </div>

                                <div class="sa-field">
                                    <label class="sa-field-label" for="sa_wa_retention"><?php echo esc_html( $t( 'مدة الاحتفاظ بسجل منع التكرار Inbox/Outbox (أيام)', 'Inbox/Outbox Idempotency Retention (Days)' ) ); ?></label>
                                    <input id="sa_wa_retention" type="number" min="1" max="90" name="<?php echo esc_attr( self::OPTION ); ?>[inbox_retention_days]" value="<?php echo esc_attr( $c['inbox_retention_days'] ?? 14 ); ?>" style="max-width:140px;">
                                </div>

                                <label class="sa-check-item">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[strict_sender_phone]" value="1" <?php checked( $c['strict_sender_phone'] ?? 0, 1 ); ?>>
                                    <span><strong><?php echo esc_html( $t( 'التحقق الصارم من ملكية الرقم', 'Strict Sender Phone Ownership Verification' ) ); ?></strong><br><span class="sa-help"><?php echo esc_html( $t( 'منع طلبات التسجيل أو رابط الدخول إذا لم ترسل البوابة رقم المرسل الموثق.', 'Block registration or magic-link requests unless verified sender phone is provided by gateway.' ) ); ?></span></span>
                                </label>
                            </div>

                            <div class="sa-form-stack">
                                <div class="sa-field">
                                    <div class="sa-field-top">
                                        <span class="sa-field-label"><?php echo esc_html( $t( 'مفتاح الأمان لواجهة REST الخارجية (X-SA-API-Key)', 'External REST API Security Key (X-SA-API-Key)' ) ); ?></span>
                                        <span class="sa-badge <?php echo $has_key ? 'sa-badge--success' : 'sa-badge--danger'; ?>">
                                            <?php echo $has_key ? esc_html( $t( '✅ المفتاح مُعد', '✅ Key Configured' ) ) : esc_html( $t( '❌ لا يوجد مفتاح', '❌ Not Configured' ) ); ?>
                                        </span>
                                    </div>
                                    <label class="sa-check-item">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[generate_new_key]" value="1">
                                        <span><?php echo esc_html( $t( 'توليد مفتاح جديد عند الحفظ (يُبطل المفتاح القديم فوراً)', 'Generate new key on save (immediately revokes previous key)' ) ); ?></span>
                                    </label>
                                    <p class="sa-help"><?php echo $t( 'يُستخدم فقط مع نقطة التكامل الخارجية <code>/whatsapp/reply</code> وتكامل AutoMate AI؛ ولا يطلبه Webhook Meta المباشر.', 'Used only by external <code>/whatsapp/reply</code> and AutoMate AI endpoints; not required for direct Meta Webhook.' ); ?></p>
                                </div>

                                <div class="sa-field">
                                    <span class="sa-field-label"><?php echo esc_html( $t( 'نقاط REST المتاحة للتكامل', 'Integration REST API Endpoints' ) ); ?></span>
                                    <div class="sa-code-box"><code><?php echo esc_html( $reply_api_url ); ?></code><button type="button" class="sa-btn sa-btn--sm sa-copy-btn" data-copy-text="<?php echo esc_attr( $reply_api_url ); ?>"><?php echo esc_html( $t( 'نسخ', 'Copy' ) ); ?></button></div>
                                    <p class="sa-help" dir="ltr" style="text-align:inherit;">
                                        Knowledge: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/knowledge' ) ); ?></code><br>
                                        Memory: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/memory' ) ); ?></code><br>
                                        Capabilities: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/capabilities' ) ); ?></code><br>
                                        Rules: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/rules' ) ); ?></code><br>
                                        Telemetry: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/quality-telemetry' ) ); ?></code>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </details>

                <div class="sa-save-bar">
                    <span class="sa-help"><?php echo esc_html( $t( 'سيتم التحقق التلقائي من حفظ الإعدادات في قاعدة البيانات عند الإرسال.', 'All saved settings are verified against database persistence on submit.' ) ); ?></span>
                    <?php submit_button( $t( '💾 حفظ إعدادات الواتساب', '💾 Save WhatsApp Settings' ) ); ?>
                </div>
            </form>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_automate_dashboard( $notice = null ) {
        $t = [ __CLASS__, 't' ];
        if ( ! class_exists( 'SA_AutoMate_Integration' ) ) {
            echo '<div class="sa-alert sa-alert--danger">' . esc_html( $t( 'تعذر تحميل بيانات تكامل AutoMate AI.', 'Unable to load AutoMate AI integration data.' ) ) . '</div>';
            return;
        }
        $telemetry   = SA_AutoMate_Integration::get_telemetry_state_for_admin();
        $rules_state = SA_AutoMate_Integration::get_rules_state_for_admin();
        $rules       = SA_AutoMate_Integration::get_rules_sorted_for_admin();
        $conflicts   = SA_AutoMate_Integration::detect_rule_priority_conflicts( $rules );
        $form_action = admin_url( 'admin.php?page=sa-whatsapp&tab=automate_dashboard' );
        $updated_ts  = (int) ( $telemetry['updated_at'] ?? 0 );
        $updated_str = $updated_ts > 0 ? date_i18n( 'Y-m-d H:i', (int) floor( $updated_ts / 1000 ) ) : $t( 'لم تتم المزامنة بعد', 'Not synced yet' );
        ?>
        <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
            <div class="sa-alert <?php echo ! empty( $notice['ok'] ) ? 'sa-alert--success' : 'sa-alert--danger'; ?>">
                <?php echo esc_html( (string) $notice['message'] ); ?>
            </div>
        <?php endif; ?>

        <div class="sa-alert sa-alert--info" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
            <span>⚙️ <strong><?php echo esc_html( $t( 'نطاق القواعد البرمجية:', 'Programmatic Rules Scope:' ) ); ?></strong> <?php echo esc_html( $t( 'الأولوية الرقمية الأعلى تُنفَّذ أولاً في كلٍّ من ووردبريس وتطبيق AutoMate AI. القواعد هنا برمجية ولا تخضع للتعليمات المخصصة اللغوية.', 'Higher numeric priority executes first in both WordPress and AutoMate AI. Rules here are deterministic and independent from Custom Instructions.' ) ); ?></span>
            <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>"><?php echo esc_html( $t( '← التعليمات المخصصة', '← Custom Instructions' ) ); ?></a>
        </div>

        <section class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title">🛡️ <?php echo esc_html( $t( 'مؤشرات الجودة ومنع التكرار المرسلة من AutoMate AI', 'AutoMate AI Quality & Anti-Duplicate Telemetry' ) ); ?></h2>
                    <p class="sa-card-desc">
                        <?php echo esc_html( $t( 'آخر تحديث:', 'Last updated:' ) ); ?> <strong><?php echo esc_html( $updated_str ); ?></strong>
                        <?php if ( ! empty( $telemetry['app_version'] ) ) : ?>
                            | <?php echo esc_html( $t( 'إصدار التطبيق:', 'App version:' ) ); ?> <code><?php echo esc_html( $telemetry['app_version'] ); ?></code>
                        <?php endif; ?>
                    </p>
                </div>
                <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                    <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                    <input type="hidden" name="sa_automate_action" value="reset_telemetry">
                    <button type="submit" class="sa-btn sa-btn--sm sa-btn--danger-outline" onclick="return confirm('<?php echo esc_attr( $t( 'هل تريد تصفير عدادات الجودة؟', 'Reset quality telemetry counters?' ) ); ?>');"><?php echo esc_html( $t( 'إعادة ضبط المؤشرات', 'Reset Counters' ) ); ?></button>
                </form>
            </div>
            <div class="sa-status-grid">
                <div class="sa-stat-tile is-neutral"><span class="sa-stat-label"><?php echo esc_html( $t( 'إجمالي الرسائل', 'Total Messages' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['total_messages'] ); ?></span></div>
                <div class="sa-stat-tile is-primary"><span class="sa-stat-label"><?php echo esc_html( $t( 'الردود الناجحة', 'Successful Replies' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['total_replies'] ); ?></span></div>
                <div class="sa-stat-tile is-primary"><span class="sa-stat-label"><?php echo esc_html( $t( 'متوسط جودة الرد', 'Average Quality Score' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['avg_quality_score'] ); ?>%</span></div>
                <div class="sa-stat-tile is-success"><span class="sa-stat-label"><?php echo esc_html( $t( 'منع التكرار / التبريد', 'Duplicates Prevented / Cooldown' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['duplicates_prevented'] ); ?></span></div>
                <div class="sa-stat-tile is-danger"><span class="sa-stat-label"><?php echo esc_html( $t( 'كتم غير المفهوم', 'Unclear Messages Suppressed' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['ununderstood_suppressed'] ); ?></span></div>
                <div class="sa-stat-tile is-success"><span class="sa-stat-label"><?php echo esc_html( $t( 'ردود بيانات المتجر الموثقة', 'Verified Store Replies' ) ); ?></span><span class="sa-stat-val sa-stat-val--lg"><?php echo esc_html( (string) $telemetry['verified_store_replies'] ); ?></span></div>
            </div>
        </section>

        <section class="sa-card" id="sa_rule_editor_card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title" id="sa_rule_form_title">➕ <?php echo esc_html( $t( 'إضافة أو تحديث قاعدة رد تلقائي', 'Add or Update Auto-Reply Rule' ) ); ?></h2>
                    <p class="sa-card-desc"><?php echo esc_html( $t( 'النسخة الحالية على الخادم:', 'Server Revision:' ) ); ?> <strong>#<?php echo esc_html( (string) $rules_state['revision'] ); ?></strong> | <?php echo esc_html( $t( 'العدد:', 'Total:' ) ); ?> <strong><?php echo esc_html( (string) count( $rules ) ); ?></strong></p>
                </div>
            </div>
            <form method="post" action="<?php echo esc_url( $form_action ); ?>" class="sa-form-stack" id="sa_automate_rule_form">
                <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                <input type="hidden" name="sa_automate_action" value="upsert_rule">
                <input type="hidden" id="sa_rule_remote_id" name="rule_remote_id" value="">
                <div class="sa-two-col">
                    <div class="sa-field">
                        <label class="sa-field-label" for="sa_rule_keyword"><?php echo esc_html( $t( 'الكلمة المفتاحية / النمط', 'Keyword / Pattern' ) ); ?></label>
                        <input id="sa_rule_keyword" type="text" name="rule_keyword" class="regular-text" required placeholder="<?php echo esc_attr( $t( 'مثال: الشحن أو الأسعار', 'e.g. shipping or pricing' ) ); ?>">
                        <p class="sa-help"><?php echo esc_html( $t( 'عند اختيار REGEX يتم التحقق من سلامة التعبير النمطي ومنع التكرارات المتداخلة الخطيرة تلقائياً (حد أقصى 200 حرف).', 'When REGEX is selected, syntax and nested catastrophic quantifiers are validated automatically (max 200 chars).' ) ); ?></p>
                    </div>
                    <div class="sa-field">
                        <label class="sa-field-label" for="sa_rule_match_type"><?php echo esc_html( $t( 'نوع المطابقة', 'Match Type' ) ); ?></label>
                        <select id="sa_rule_match_type" class="sa-select-full" name="rule_match_type">
                            <option value="CONTAINS"><?php echo esc_html( $t( 'يحتوي (CONTAINS)', 'Contains (CONTAINS)' ) ); ?></option>
                            <option value="EXACT"><?php echo esc_html( $t( 'مطابق تماماً (EXACT)', 'Exact Match (EXACT)' ) ); ?></option>
                            <option value="STARTS_WITH"><?php echo esc_html( $t( 'يبدأ بـ (STARTS_WITH)', 'Starts With (STARTS_WITH)' ) ); ?></option>
                            <option value="REGEX"><?php echo esc_html( $t( 'تعبير نمطي (REGEX)', 'Regex (REGEX)' ) ); ?></option>
                        </select>
                    </div>
                </div>
                <div class="sa-field">
                    <label class="sa-field-label" for="sa_rule_reply_text"><?php echo esc_html( $t( 'نص الرد', 'Reply Text' ) ); ?></label>
                    <textarea id="sa_rule_reply_text" name="rule_reply_text" rows="3" class="large-text" required placeholder="<?php echo esc_attr( $t( 'اكتب نص الرد التلقائي المناسب للعملاء...', 'Enter customer auto-reply message...' ) ); ?>"></textarea>
                </div>
                <div class="sa-two-col">
                    <div class="sa-field">
                        <label class="sa-field-label" for="sa_rule_priority"><?php echo esc_html( $t( 'الأولوية الرقمية (الأعلى يُنفَّذ أولاً)', 'Numeric Priority (Higher Runs First)' ) ); ?></label>
                        <input id="sa_rule_priority" type="number" name="rule_priority" value="0" min="-1000" max="10000" style="max-width:160px;">
                        <p class="sa-help"><?php echo esc_html( $t( 'مثال: 100 يُنفّذ قبل 50، و50 قبل 0. يُنصح بإعطاء القواعد الأخص (EXACT) أولوية أعلى من القواعد العامة (CONTAINS).', 'Example: 100 runs before 50, and 50 before 0. Give specific EXACT rules higher priority than broad CONTAINS rules.' ) ); ?></p>
                    </div>
                    <div class="sa-field" style="justify-content:center;">
                        <label class="sa-check-item"><input type="checkbox" id="sa_rule_is_enabled" name="rule_is_enabled" value="1" checked> <span><?php echo esc_html( $t( 'مفعّلة للمزامنة', 'Enabled for Sync' ) ); ?></span></label>
                    </div>
                </div>
                <div class="sa-save-bar">
                    <button type="button" id="sa_rule_cancel_edit_btn" class="sa-btn sa-btn--sm" style="display:none;"><?php echo esc_html( $t( 'إلغاء التعديل والرجوع للإضافة', 'Cancel Edit' ) ); ?></button>
                    <?php submit_button( $t( 'حفظ القاعدة ومزامنة النسخة', 'Save Rule & Sync Revision' ) ); ?>
                </div>
            </form>
        </section>

        <?php if ( ! empty( $conflicts ) ) : ?>
            <div class="sa-alert sa-alert--warning" style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;">
                <div>
                    <strong>⚠️ <?php echo esc_html( $t( 'تحذير تعارض أو تساوي الأولويات (يُسمح بالحفظ، راجع ترتيب التنفيذ أدناه):', 'Priority Conflict / Tie Warning (Saving Allowed — Review Execution Order):' ) ); ?></strong>
                    <ul style="margin:6px 0 0 18px;list-style:disc;">
                        <?php foreach ( array_slice( $conflicts, 0, 8 ) as $cw ) : ?>
                            <li><?php echo esc_html( (string) ( $cw['message'] ?? '' ) ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                    <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                    <input type="hidden" name="sa_automate_action" value="auto_fix_priorities">
                    <button type="submit" class="sa-btn sa-btn--sm"><?php echo esc_html( $t( '⚡ ضبط الأولويات تلقائياً', '⚡ Auto-Fix Priorities' ) ); ?></button>
                </form>
            </div>
        <?php endif; ?>

        <section class="sa-card">
            <div class="sa-card-head">
                <div class="sa-card-title-group">
                    <h2 class="sa-card-title">📋 <?php echo esc_html( $t( 'القواعد المزامَنة وترتيب التنفيذ الفعلي', 'Synced Rules & Actual Execution Order' ) ); ?> (<?php echo esc_html( (string) count( $rules ) ); ?>)</h2>
                    <p class="sa-card-desc"><?php echo esc_html( $t( 'يتم الترتيب من #1 (الأول تنفيذاً) إلى الأسفل حسب الأولوية التنازلية (DESC).', 'Ordered from #1 (first executed) downward by descending priority.' ) ); ?></p>
                </div>
            </div>
            <?php if ( empty( $rules ) ) : ?>
                <p class="sa-help"><?php echo esc_html( $t( 'لا توجد قواعد مزامَنة حالياً. أضف قاعدة أعلاه أو قم بدفع القواعد من تطبيق AutoMate AI.', 'No synced rules found. Add a rule above or push rules from AutoMate AI.' ) ); ?></p>
            <?php else : ?>
                <div class="sa-table-wrap">
                    <table class="sa-table sa-responsive-table">
                        <thead>
                            <tr>
                                <th><?php echo esc_html( $t( 'ترتيب التنفيذ', 'Execution Order' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'الكلمة المفتاحية', 'Keyword' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'المطابقة', 'Match Type' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'نص الرد', 'Reply Text' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'الأولوية', 'Priority' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'الحالة', 'Status' ) ); ?></th>
                                <th><?php echo esc_html( $t( 'إجراءات', 'Actions' ) ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $exec_rank = 0;
                            foreach ( $rules as $rule ) :
                                $rid        = (string) ( $rule['remote_id'] ?? '' );
                                $is_enabled = ! empty( $rule['is_enabled'] );
                                if ( $is_enabled ) {
                                    $exec_rank++;
                                }
                                $edit_payload = wp_json_encode( [
                                    'remote_id'  => $rid,
                                    'keyword'    => (string) ( $rule['keyword'] ?? '' ),
                                    'match_type' => (string) ( $rule['match_type'] ?? 'CONTAINS' ),
                                    'reply_text' => (string) ( $rule['reply_text'] ?? '' ),
                                    'priority'   => (int) ( $rule['priority'] ?? 0 ),
                                    'is_enabled' => $is_enabled,
                                ] );
                                ?>
                                <tr>
                                    <td data-label="<?php echo esc_attr( $t( 'ترتيب التنفيذ', 'Execution Order' ) ); ?>">
                                        <?php if ( $is_enabled ) : ?>
                                            <span class="sa-rank-pill">#<?php echo esc_html( (string) $exec_rank ); ?></span>
                                        <?php else : ?>
                                            <span class="sa-badge sa-badge--neutral">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?php echo esc_attr( $t( 'الكلمة المفتاحية', 'Keyword' ) ); ?>"><strong><?php echo esc_html( (string) ( $rule['keyword'] ?? '' ) ); ?></strong></td>
                                    <td data-label="<?php echo esc_attr( $t( 'المطابقة', 'Match Type' ) ); ?>"><code><?php echo esc_html( (string) ( $rule['match_type'] ?? 'CONTAINS' ) ); ?></code></td>
                                    <td data-label="<?php echo esc_attr( $t( 'نص الرد', 'Reply Text' ) ); ?>" style="white-space:pre-wrap;"><?php echo esc_html( (string) ( $rule['reply_text'] ?? '' ) ); ?></td>
                                    <td data-label="<?php echo esc_attr( $t( 'الأولوية', 'Priority' ) ); ?>"><strong><?php echo esc_html( (string) ( $rule['priority'] ?? 0 ) ); ?></strong></td>
                                    <td data-label="<?php echo esc_attr( $t( 'الحالة', 'Status' ) ); ?>">
                                        <span class="sa-badge <?php echo $is_enabled ? 'sa-badge--success' : 'sa-badge--neutral'; ?>">
                                            <?php echo $is_enabled ? esc_html( $t( '✅ مفعّلة', '✅ Enabled' ) ) : esc_html( $t( '⏸️ معطّلة', '⏸️ Disabled' ) ); ?>
                                        </span>
                                    </td>
                                    <td data-label="<?php echo esc_attr( $t( 'إجراءات', 'Actions' ) ); ?>">
                                        <div class="sa-btn-row">
                                            <button type="button" class="sa-btn sa-btn--sm sa-edit-rule-btn" data-rule="<?php echo esc_attr( $edit_payload ?: '{}' ); ?>"><?php echo esc_html( $t( 'تعديل', 'Edit' ) ); ?></button>
                                            <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                                                <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                                                <input type="hidden" name="sa_automate_action" value="toggle_rule">
                                                <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rid ); ?>">
                                                <input type="hidden" name="target_enabled" value="<?php echo $is_enabled ? '0' : '1'; ?>">
                                                <button type="submit" class="sa-btn sa-btn--sm"><?php echo $is_enabled ? esc_html( $t( 'تعطيل', 'Disable' ) ) : esc_html( $t( 'تفعيل', 'Enable' ) ); ?></button>
                                            </form>
                                            <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                                                <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                                                <input type="hidden" name="sa_automate_action" value="delete_rule">
                                                <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rid ); ?>">
                                                <button type="submit" class="sa-btn sa-btn--sm sa-btn--danger-outline" onclick="return confirm('<?php echo esc_attr( $t( 'حذف هذه القاعدة؟', 'Delete this rule?' ) ); ?>');"><?php echo esc_html( $t( 'حذف', 'Delete' ) ); ?></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }
}
