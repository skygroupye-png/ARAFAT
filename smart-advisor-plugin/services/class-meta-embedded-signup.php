<?php
/**
 * Smart Advisor — Meta Embedded Signup & WhatsApp Business App Coexistence Service
 *
 * Implements:
 *  - Server-side OAuth code -> Access Token exchange (client_secret stays strictly on server).
 *  - Encrypted persistence via AES-256-GCM SecretVault (access_token, phone_number_id, waba_id, business_id).
 *  - WABA webhook subscription via POST /{waba_id}/subscribed_apps.
 *  - Strict Coexistence guard: NEVER invokes POST /{phone_number_id}/register during
 *    FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING so the mobile WhatsApp Business app remains connected.
 *  - Official 24-hour window POST /{phone_number_id}/smb_app_data sync (history & contacts).
 *  - Live Coexistence health & 14-day mobile activity status calculation.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SA_Meta_Embedded_Signup {

	const NONCE_EXCHANGE       = 'sa_meta_embedded_signup';
	const NONCE_SYNC           = 'sa_meta_coexistence_sync';
	const NONCE_CLEAR_COOLDOWN = 'sa_meta_clear_cooldown';
	const FOURTEEN_DAYS_SEC    = 1209600; // 14 * 86400
	const ELEVEN_DAYS_SEC      = 950400;  // Warn after 11 days of mobile inactivity
	const SYNC_WINDOW_SEC      = 86400;   // Official 24h window for smb_app_data

	/**
	 * Register privileged WordPress admin AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_sa_meta_embedded_signup_exchange', [ __CLASS__, 'ajax_exchange_code' ] );
		add_action( 'wp_ajax_sa_meta_coexistence_sync', [ __CLASS__, 'ajax_trigger_sync' ] );
		add_action( 'wp_ajax_sa_meta_clear_echo_cooldown', [ __CLASS__, 'ajax_clear_echo_cooldown' ] );
	}

	private static function t( $ar, $en ) {
		if ( ! class_exists( 'SA_Admin_I18n' ) && is_readable( dirname( __DIR__ ) . '/core/class-admin-i18n.php' ) ) {
			require_once dirname( __DIR__ ) . '/core/class-admin-i18n.php';
		}
		return class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::t( $ar, $en ) : (string) $ar;
	}

	/**
	 * Handle AJAX request after Meta Embedded Signup completes on the frontend.
	 * Security: Strict Nonce check + manage_options capability check + server-side secret resolution.
	 */
	public static function ajax_exchange_code() {
		check_ajax_referer( self::NONCE_EXCHANGE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => self::t( 'صلاحيات غير كافية لتنفيذ الربط مع Meta.', 'Insufficient permissions to connect with Meta.' ) ], 403 );
		}

		$raw_code     = isset( $_POST['code'] ) ? wp_unslash( (string) $_POST['code'] ) : '';
		$code         = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', $raw_code ) );
		$phone_id     = preg_replace( '/[^0-9]/', '', sanitize_text_field( (string) wp_unslash( $_POST['phone_number_id'] ?? '' ) ) );
		$waba_id      = preg_replace( '/[^0-9]/', '', sanitize_text_field( (string) wp_unslash( $_POST['waba_id'] ?? '' ) ) );
		$business_id  = preg_replace( '/[^0-9]/', '', sanitize_text_field( (string) wp_unslash( $_POST['business_id'] ?? '' ) ) );
		$finish_event = strtoupper( sanitize_key( (string) wp_unslash( $_POST['finish_event'] ?? 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' ) ) );

		$result = self::complete_onboarding( [
			'code'            => $code,
			'phone_number_id' => $phone_id,
			'waba_id'         => $waba_id,
			'business_id'     => $business_id,
			'finish_event'    => $finish_event,
		] );

		if ( is_wp_error( $result ) ) {
			$code_str = $result->get_error_code();
			$status   = ( 'sa_meta_cap_denied' === $code_str ) ? 403 : ( ( 0 === strpos( $code_str, 'sa_meta_invalid_' ) || 0 === strpos( $code_str, 'sa_meta_missing_' ) ) ? 400 : 502 );
			wp_send_json_error( [
				'error_code' => $code_str,
				'message'    => self::redact_text( $result->get_error_message() ),
			], $status );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Perform server-side OAuth code exchange, encrypt credentials & IDs in SecretVault,
	 * subscribe the app to the WABA, and NEVER call /register when in Coexistence mode.
	 *
	 * @param array<string,string> $params Onboarding data from JS session + FB.login callback.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function complete_onboarding( array $params ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'sa_meta_cap_denied', self::t( 'صلاحيات غير كافية.', 'Insufficient permissions.' ) );
		}
		if ( ! class_exists( 'SA_WhatsApp_Settings' ) ) {
			return new WP_Error( 'sa_meta_settings_missing', self::t( 'وحدة إعدادات الواتساب غير محملة.', 'WhatsApp Settings module is unavailable.' ) );
		}

		$code            = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', (string) ( $params['code'] ?? '' ) ) );
		$phone_number_id = preg_replace( '/[^0-9]/', '', (string) ( $params['phone_number_id'] ?? '' ) );
		$waba_id         = preg_replace( '/[^0-9]/', '', (string) ( $params['waba_id'] ?? '' ) );
		$business_id     = preg_replace( '/[^0-9]/', '', (string) ( $params['business_id'] ?? '' ) );
		$finish_event    = strtoupper( sanitize_key( (string) ( $params['finish_event'] ?? 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' ) ) );
		$is_coexistence  = ( 'FINISH' !== $finish_event );

		if ( '' === $code || strlen( $code ) < 8 || strlen( $code ) > 2048 ) {
			return new WP_Error( 'sa_meta_invalid_code', self::t( 'رمز التفويض (OAuth Code) مفقود أو غير صالح.', 'OAuth authorization code is missing or invalid.' ) );
		}
		if ( ! preg_match( '/^[0-9]{5,32}$/', $phone_number_id ) ) {
			return new WP_Error( 'sa_meta_invalid_phone_id', self::t( 'معرف رقم الهاتف (Phone Number ID) المستلم من Meta غير صالح.', 'Phone Number ID returned by Meta session is invalid.' ) );
		}
		if ( ! preg_match( '/^[0-9]{5,32}$/', $waba_id ) ) {
			return new WP_Error( 'sa_meta_invalid_waba_id', self::t( 'معرف حساب واتساب للأعمال (WABA ID) المستلم من Meta غير صالح.', 'WABA ID returned by Meta session is invalid.' ) );
		}

		$app_id        = SA_WhatsApp_Settings::get_meta_credential_value( 'app_id' );
		$app_secret    = SA_WhatsApp_Settings::get_meta_credential_value( 'app_secret' );
		$graph_version = SA_WhatsApp_Settings::get_meta_credential_value( 'graph_version', SA_WhatsApp_Settings::DEFAULT_META_GRAPH_VERSION );
		if ( ! preg_match( '/^v[0-9]+\.[0-9]+$/', $graph_version ) ) {
			$graph_version = SA_WhatsApp_Settings::DEFAULT_META_GRAPH_VERSION;
		}

		if ( ! preg_match( '/^[0-9]{5,32}$/', $app_id ) ) {
			return new WP_Error( 'sa_meta_missing_app_id', self::t( 'يرجى حفظ Meta App ID أولاً قبل بدء الربط.', 'Please save Meta App ID before starting Embedded Signup.' ) );
		}
		if ( '' === $app_secret ) {
			return new WP_Error( 'sa_meta_missing_app_secret', self::t( 'يرجى حفظ App Secret أولاً لإتمام تبادل الرمز بأمان على الخادم.', 'Please save App Secret first to complete server-side token exchange securely.' ) );
		}
		if ( ! SA_WhatsApp_Settings::is_aes_256_gcm_supported() ) {
			return new WP_Error( 'sa_meta_crypto_unavailable', self::t( 'امتداد AES-256-GCM غير متاح في PHP؛ تعذر حفظ الأسرار بأمان.', 'AES-256-GCM encryption is unavailable on this PHP runtime.' ) );
		}

		// Prevent silent mismatch if wp-config.php strictly locks access_token or phone_number_id to different values.
		if ( SA_WhatsApp_Settings::has_wp_config_constant( 'SA_META_WA_ACCESS_TOKEN' ) ) {
			return new WP_Error(
				'sa_meta_wpconfig_locked_token',
				self::t(
					'ثابت SA_META_WA_ACCESS_TOKEN مفعّل في wp-config.php ويعطل تحديث التوكن تلقائياً من قاعدة البيانات. أزل الثابت أو حدّثه يدوياً.',
					'SA_META_WA_ACCESS_TOKEN is locked in wp-config.php and overrides database tokens. Remove or update the constant to persist Embedded Signup tokens.'
				)
			);
		}
		if ( SA_WhatsApp_Settings::has_wp_config_constant( 'SA_META_WA_PHONE_NUMBER_ID' ) ) {
			$locked_pid = trim( (string) constant( 'SA_META_WA_PHONE_NUMBER_ID' ) );
			if ( $locked_pid !== $phone_number_id ) {
				return new WP_Error(
					'sa_meta_wpconfig_locked_phone',
					self::t(
						'ثابت SA_META_WA_PHONE_NUMBER_ID في wp-config.php مقفل على رقم آخر ولا يسمح بالكتابة فوقه.',
						'SA_META_WA_PHONE_NUMBER_ID in wp-config.php is locked to a different Phone Number ID.'
					)
				);
			}
		}

		// 1) Server-to-Server OAuth Code Exchange (NO redirect_uri to match FB.login popup code issuance).
		$exchange = self::exchange_code_for_token( $code, $app_id, $app_secret, $graph_version );
		if ( is_wp_error( $exchange ) ) {
			self::log_event( 'wp_meta_embedded_signup_exchange', 502, 'OAUTH_EXCHANGE_FAILED', $exchange->get_error_message(), 'FAILURE' );
			return $exchange;
		}
		$access_token = (string) $exchange['access_token'];

		// 2) Persist access_token + phone_number_id + waba_id + business_id strictly encrypted with AES-256-GCM.
		if ( class_exists( 'SA_Meta_Secret_Vault' ) ) {
			$sec_save = SA_Meta_Secret_Vault::set_secret_fields( [ 'access_token' => $access_token ] );
			if ( is_wp_error( $sec_save ) ) {
				return $sec_save;
			}
			$acc_save = SA_Meta_Secret_Vault::set_account_fields( [
				'phone_number_id' => $phone_number_id,
				'waba_id'         => $waba_id,
				'business_id'     => $business_id,
			] );
			if ( is_wp_error( $acc_save ) ) {
				return $acc_save;
			}
		}

		// 3) Subscribe Meta App to WABA webhooks (messages, smb_message_echoes, smb_app_state_sync, history, account_update).
		$sub_res = self::subscribe_app_to_waba( $waba_id, $access_token, $graph_version );
		$sub_ok  = ! is_wp_error( $sub_res );

		// IMPORTANT COEXISTENCE GUARD:
		// In FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING (Coexistence), NEVER call POST /{phone_number_id}/register,
		// because registering overrides mobile app registration and disconnects the WhatsApp Business app on the phone.
		$register_skipped = $is_coexistence;

		$now    = time();
		$status = $sub_ok ? 'coexistence_connected' : 'needs_resync';
		SA_WhatsApp_Settings::update_coexistence_state( [
			'meta_onboarding_mode'         => $is_coexistence ? 'coexistence' : 'embedded_signup',
			'meta_coexistence_status'      => $status,
			'meta_coexistence_onboarded_at'=> $now,
			'meta_last_mobile_activity_at' => $now,
		] );

		// 4) Run read-only GET verification on the connected Phone Number ID to confirm live phone details.
		$conn = SA_WhatsApp_Settings::test_meta_connection();

		self::log_event(
			'wp_meta_embedded_signup_complete',
			$sub_ok ? 200 : 207,
			$is_coexistence ? 'COEXISTENCE_CONNECTED' : 'EMBEDDED_SIGNUP_CONNECTED',
			$sub_ok
				? 'تم إتمام ربط WhatsApp بالتعايش واشتراك WABA بنجاح (مع تخطي /register للحفاظ على تطبيق الهاتف).'
				: 'تم تبادل التوكن وحفظه مشفراً، لكن تعذر إتمام اشتراك subscribed_apps تلقائياً: ' . $sub_res->get_error_message(),
			$sub_ok ? 'SUCCESS' : 'FAILURE'
		);

		return [
			'ok'                   => true,
			'onboarding_mode'      => $is_coexistence ? 'coexistence' : 'embedded_signup',
			'coexistence_status'   => $status,
			'register_skipped'     => $register_skipped,
			'subscribed'           => $sub_ok,
			'subscription_warning' => $sub_ok ? '' : self::redact_text( $sub_res->get_error_message() ),
			'phone_number_id'      => $phone_number_id,
			'waba_id'              => $waba_id,
			'verified_name'        => (string) ( $conn['verified_name'] ?? '' ),
			'display_phone_number' => (string) ( $conn['display_phone_number'] ?? '' ),
			'quality_rating'       => (string) ( $conn['quality_rating'] ?? '' ),
			'onboarded_at'         => $now,
			'message'              => $sub_ok
				? self::t(
					'تم ربط رقم WhatsApp Business بالتعايش وحفظ المفاتيح مشفرة بـ AES-256-GCM بنجاح دون فصل تطبيق الهاتف.',
					'WhatsApp Business Coexistence connected and credentials encrypted (AES-256-GCM) without disconnecting your mobile app.'
				)
				: self::t(
					'تم حفظ التوكن مشفراً، يرجى مراجعة اشتراك Webhook لـ WABA.',
					'Token saved encrypted, please verify WABA Webhook subscription.'
				),
		];
	}

	/**
	 * Server-to-Server OAuth code exchange against graph.facebook.com.
	 *
	 * @param string $code          Authorization code from FB.login.
	 * @param string $app_id        Meta App ID.
	 * @param string $app_secret    Decrypted Meta App Secret (never leaves server).
	 * @param string $graph_version Graph API version (e.g. v23.0).
	 * @return array{access_token:string}|WP_Error
	 */
	public static function exchange_code_for_token( $code, $app_id, $app_secret, $graph_version ) {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return new WP_Error( 'sa_meta_http_unavailable', self::t( 'واجهة HTTP غير متوفرة في الخادم.', 'WordPress HTTP API is unavailable.' ) );
		}

		$endpoint = 'https://graph.facebook.com/' . rawurlencode( $graph_version ) . '/oauth/access_token';
		$url      = $endpoint . '?' . http_build_query( [
			'client_id'     => $app_id,
			'client_secret' => $app_secret,
			'code'          => $code,
		], '', '&', PHP_QUERY_RFC3986 );

		$response = wp_remote_get( $url, [
			'timeout' => 20,
			'headers' => [
				'Accept' => 'application/json',
			],
		] );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'sa_meta_oauth_transport_error',
				self::t( 'تعذر الاتصال بخادم Meta لتبادل رمز التفويض: ', 'Failed contacting Meta Graph API for token exchange: ' ) . self::redact_text( $response->get_error_message() )
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$body    = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) || empty( $decoded['access_token'] ) ) {
			$g_code = is_array( $decoded ) ? ( $decoded['error']['code'] ?? $status ) : $status;
			$g_msg  = is_array( $decoded ) ? ( $decoded['error']['message'] ?? self::t( 'فشل تبادل رمز التفويض من Meta.', 'Meta OAuth token exchange failed.' ) ) : self::t( 'استجابة غير صالحة من Meta.', 'Invalid Meta response.' );
			return new WP_Error(
				'sa_meta_oauth_rejected',
				self::redact_text( sprintf( 'HTTP %d (%s): %s', $status, (string) $g_code, (string) $g_msg ) )
			);
		}

		$token = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', (string) $decoded['access_token'] ) );
		if ( strlen( $token ) < 10 ) {
			return new WP_Error( 'sa_meta_invalid_exchanged_token', self::t( 'أعادت Meta رمز وصول غير صالح.', 'Meta returned an invalid Access Token.' ) );
		}

		return [ 'access_token' => $token ];
	}

	/**
	 * Subscribe Smart Advisor Meta App to the onboarded WABA's webhooks.
	 *
	 * @param string $waba_id       WhatsApp Business Account ID.
	 * @param string $access_token  Active Business Token.
	 * @param string $graph_version Graph API version.
	 * @return true|WP_Error
	 */
	public static function subscribe_app_to_waba( $waba_id, $access_token, $graph_version ) {
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return new WP_Error( 'sa_meta_http_unavailable', 'HTTP API unavailable.' );
		}

		$url = 'https://graph.facebook.com/' . rawurlencode( $graph_version ) . '/' . rawurlencode( $waba_id ) . '/subscribed_apps';
		$res = wp_remote_post( $url, [
			'timeout' => 15,
			'headers' => [
				'Authorization' => 'Bearer ' . $access_token,
				'Content-Type'  => 'application/json',
			],
			'body'    => '{}',
		] );

		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sa_meta_subscribe_failed', self::redact_text( $res->get_error_message() ) );
		}
		$status  = (int) wp_remote_retrieve_response_code( $res );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $status < 200 || $status >= 300 || empty( $decoded['success'] ) ) {
			$err_msg = is_array( $decoded ) ? ( $decoded['error']['message'] ?? "HTTP {$status}" ) : "HTTP {$status}";
			return new WP_Error( 'sa_meta_subscribe_rejected', self::redact_text( (string) $err_msg ) );
		}
		return true;
	}

	/**
	 * AJAX handler for requesting Coexistence initial sync (history or smb_app_state_sync)
	 * strictly within the official 24-hour window after onboarding.
	 */
	public static function ajax_trigger_sync() {
		check_ajax_referer( self::NONCE_SYNC, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => self::t( 'صلاحيات غير كافية.', 'Insufficient permissions.' ) ], 403 );
		}

		$sync_type = sanitize_key( (string) wp_unslash( $_POST['sync_type'] ?? 'history' ) );
		$res       = self::trigger_smb_app_data_sync( $sync_type );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( [ 'message' => self::redact_text( $res->get_error_message() ) ], 400 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Request Meta Cloud API to synchronize mobile app history or contacts (within 24h window).
	 *
	 * @param string $sync_type 'history' or 'smb_app_state_sync'.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function trigger_smb_app_data_sync( $sync_type = 'history' ) {
		if ( ! in_array( $sync_type, [ 'history', 'smb_app_state_sync' ], true ) ) {
			return new WP_Error( 'sa_meta_invalid_sync_type', self::t( 'نوع المزامنة غير مدعوم.', 'Unsupported sync_type.' ) );
		}
		if ( ! class_exists( 'SA_WhatsApp_Settings' ) ) {
			return new WP_Error( 'sa_meta_settings_missing', 'Settings unavailable.' );
		}

		$cfg          = SA_WhatsApp_Settings::get_config();
		$onboarded_at = absint( $cfg['meta_coexistence_onboarded_at'] ?? 0 );
		if ( 'coexistence' !== ( $cfg['meta_onboarding_mode'] ?? '' ) || $onboarded_at <= 0 ) {
			return new WP_Error( 'sa_meta_not_coexistence', self::t( 'لا يوجد ربط تعايش نشط حالياً.', 'No active Coexistence onboarding found.' ) );
		}
		if ( ( time() - $onboarded_at ) > self::SYNC_WINDOW_SEC ) {
			return new WP_Error(
				'sa_meta_sync_window_expired',
				self::t(
					'انتهت نافذة الـ 24 ساعة الرسمية التي تتيح فيها Meta مزامنة السجل أو جهات الاتصال عبر smb_app_data.',
					'The official 24-hour Meta onboarding window for smb_app_data sync has expired.'
				)
			);
		}

		$phone_id = SA_WhatsApp_Settings::get_meta_credential_value( 'phone_number_id' );
		$token    = SA_WhatsApp_Settings::get_meta_credential_value( 'access_token' );
		$version  = SA_WhatsApp_Settings::get_meta_credential_value( 'graph_version', SA_WhatsApp_Settings::DEFAULT_META_GRAPH_VERSION );
		if ( '' === $phone_id || '' === $token ) {
			return new WP_Error( 'sa_meta_missing_creds', self::t( 'بيانات الاتصال غير مكتملة.', 'Meta credentials incomplete.' ) );
		}

		$url = 'https://graph.facebook.com/' . rawurlencode( $version ) . '/' . rawurlencode( $phone_id ) . '/smb_app_data';
		$res = wp_remote_post( $url, [
			'timeout' => 20,
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( [
				'messaging_product' => 'whatsapp',
				'sync_type'         => $sync_type,
			] ),
		] );

		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sa_meta_sync_http_error', self::redact_text( $res->get_error_message() ) );
		}
		$status  = (int) wp_remote_retrieve_response_code( $res );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $status < 200 || $status >= 300 ) {
			$msg = is_array( $decoded ) ? ( $decoded['error']['message'] ?? "HTTP {$status}" ) : "HTTP {$status}";
			return new WP_Error( 'sa_meta_sync_rejected', self::redact_text( (string) $msg ) );
		}

		return [
			'ok'         => true,
			'sync_type'  => $sync_type,
			'request_id' => sanitize_text_field( (string) ( $decoded['request_id'] ?? '' ) ),
			'message'    => self::t( 'تم إرسال طلب المزامنة إلى Meta بنجاح؛ ستصل البيانات تباعاً عبر Webhook.', 'Sync request submitted to Meta; data will arrive asynchronously via Webhook.' ),
		];
	}

	/**
	 * AJAX handler allowing admin to manually release an active phone-echo cooldown for a customer.
	 */
	public static function ajax_clear_echo_cooldown() {
		check_ajax_referer( self::NONCE_CLEAR_COOLDOWN, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => self::t( 'صلاحيات غير كافية.', 'Insufficient permissions.' ) ], 403 );
		}
		$phone = preg_replace( '/[^0-9]/', '', sanitize_text_field( (string) wp_unslash( $_POST['phone'] ?? '' ) ) );
		if ( '' === $phone || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! method_exists( 'SA_WhatsApp_Outbox', 'clear_phone_echo_cooldown' ) ) {
			wp_send_json_error( [ 'message' => self::t( 'أدخل رقم هاتف صالح لرفع التجميد المؤقت.', 'Provide a valid customer phone number to clear cooldown.' ) ], 400 );
		}
		SA_WhatsApp_Outbox::clear_phone_echo_cooldown( $phone );
		wp_send_json_success( [
			'message' => self::t( 'تم إنهاء فترة التجميد المؤقت للعميل؛ يمكن للوكيل الرد آلياً الآن.', 'Customer human-echo cooldown cleared; automated replies resumed.' ),
		] );
	}

	/**
	 * Compute truthful Coexistence status across the 6 standardized UI states.
	 *
	 * @return array{code:string,label:string,desc:string,css_class:string,sync_window_open:bool,days_since_mobile:int|null}
	 */
	public static function get_status_summary() {
		if ( ! class_exists( 'SA_WhatsApp_Settings' ) ) {
			return [
				'code'             => 'not_connected',
				'label'            => self::t( 'غير مربوط', 'Not Connected' ),
				'desc'             => '',
				'css_class'        => 'is-neutral',
				'sync_window_open' => false,
				'days_since_mobile'=> null,
			];
		}

		$cfg        = SA_WhatsApp_Settings::get_config();
		$pid        = SA_WhatsApp_Settings::resolve_meta_credential( 'phone_number_id' );
		$tok        = SA_WhatsApp_Settings::resolve_meta_credential( 'access_token' );
		$waba       = SA_WhatsApp_Settings::resolve_meta_credential( 'waba_id' );
		$last_test  = SA_WhatsApp_Settings::get_last_meta_connection_test();
		$mode       = (string) ( $cfg['meta_onboarding_mode'] ?? 'none' );
		$raw_state  = (string) ( $cfg['meta_coexistence_status'] ?? 'not_connected' );
		$onboarded  = absint( $cfg['meta_coexistence_onboarded_at'] ?? 0 );
		$last_mob   = absint( $cfg['meta_last_mobile_activity_at'] ?? 0 );
		$now        = time();
		$days_mob   = $last_mob > 0 ? (int) floor( max( 0, $now - $last_mob ) / 86400 ) : null;
		$sync_open  = ( 'coexistence' === $mode && $onboarded > 0 && ( $now - $onboarded ) <= self::SYNC_WINDOW_SEC );

		if ( ! empty( $tok['decrypt_error'] ) || ( is_array( $last_test ) && empty( $last_test['ok'] ) && in_array( (int) ( $last_test['http_status'] ?? 0 ), [ 401, 403 ], true ) ) ) {
			return [
				'code'              => 'token_or_permission_error',
				'label'             => self::t( 'خطأ في التوكن أو الصلاحيات', 'Token / Permission Error' ),
				'desc'              => self::t( 'تعذر التحقق من Access Token أو صلاحيات التطبيق؛ أعد الربط أو حدّث التوكن.', 'Access Token or app permissions failed validation; reconnect or update token.' ),
				'css_class'         => 'is-danger',
				'sync_window_open'  => $sync_open,
				'days_since_mobile' => $days_mob,
			];
		}

		if ( ! $pid['configured'] || ! $tok['configured'] ) {
			return [
				'code'              => 'not_connected',
				'label'             => self::t( 'غير مربوط', 'Not Connected' ),
				'desc'              => self::t( 'استخدم زر التعايش للربط السريع مع تطبيق WhatsApp Business أو أكمل الإعداد اليدوي.', 'Use Coexistence Connect with Meta or complete manual Cloud API credentials.' ),
				'css_class'         => 'is-neutral',
				'sync_window_open'  => false,
				'days_since_mobile' => $days_mob,
			];
		}

		if ( 'coexistence' === $mode ) {
			if ( 'needs_resync' === $raw_state || 'offboarded' === $raw_state ) {
				return [
					'code'              => 'needs_resync',
					'label'             => self::t( 'يحتاج إعادة مزامنة أو تحقق', 'Needs Re-sync / Verification' ),
					'desc'              => self::t( 'أُرسل إشعار تغير حالة الحساب أو لم يكتمل اشتراك WABA؛ أعد الربط أو اختبر الاتصال.', 'Account update/offboarding detected or WABA subscription needs verification.' ),
					'css_class'         => 'is-warning',
					'sync_window_open'  => $sync_open,
					'days_since_mobile' => $days_mob,
				];
			}
			if ( $last_mob > 0 && ( $now - $last_mob ) >= self::ELEVEN_DAYS_SEC ) {
				return [
					'code'              => 'mobile_inactive_warning',
					'label'             => self::t( 'تحذير: لم يُستخدم تطبيق الهاتف منذ فترة', 'Warning: Mobile App Inactive' ),
					'desc'              => self::t( 'تشترط Meta فتح تطبيق WhatsApp Business على الهاتف كل 14 يوماً على الأقل لاستمرار التعايش.', 'Meta requires opening WhatsApp Business mobile app at least once every 14 days to keep Coexistence active.' ),
					'css_class'         => 'is-warning',
					'sync_window_open'  => $sync_open,
					'days_since_mobile' => $days_mob,
				];
			}
			return [
				'code'              => 'coexistence_connected',
				'label'             => self::t( 'ربط بالتعايش متصل', 'Coexistence Connected' ),
				'desc'              => $waba['configured']
					? self::t( 'يعمل تطبيق الهاتف مع Cloud API بتزامن نشط دون فصل الرقم.', 'Mobile app and Cloud API are coexisting in sync.' )
					: self::t( 'متصل؛ يوصى بتحديث WABA ID عند الحاجة.', 'Connected; WABA ID verification recommended.' ),
				'css_class'         => 'is-success',
				'sync_window_open'  => $sync_open,
				'days_since_mobile' => $days_mob,
			];
		}

		return [
			'code'              => 'manual_ready',
			'label'             => self::t( 'ربط يدوي مكتمل', 'Manual Connection Ready' ),
			'desc'              => self::t( 'بيانات Cloud API اليدوية مضبوطة؛ يمكنك الترقية للربط بالتعايش عند دعم الرقم.', 'Manual Cloud API credentials are configured.' ),
			'css_class'         => 'is-primary',
			'sync_window_open'  => false,
			'days_since_mobile' => $days_mob,
		];
	}

	private static function redact_text( $text ) {
		$s = (string) $text;
		if ( class_exists( 'SA_Meta_Secret_Vault' ) ) {
			$s = SA_Meta_Secret_Vault::redact( $s );
		} elseif ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'redact_secrets' ) ) {
			$s = SA_WhatsApp_Settings::redact_secrets( $s );
		}
		return $s;
	}

	private static function log_event( $operation, $http_status, $stage, $desc, $outcome ) {
		if ( ! class_exists( 'SA_Diagnostic_Logger' ) ) {
			return;
		}
		SA_Diagnostic_Logger::log_event( [
			'operation'         => (string) $operation,
			'method'            => 'POST',
			'path'              => '/wp-admin/admin-ajax.php',
			'http_status'       => (int) $http_status,
			'auth_state'        => 'ADMIN_NONCE',
			'stage'             => (string) $stage,
			'error_code'        => 'FAILURE' === $outcome ? (string) $stage : '',
			'short_description' => self::redact_text( (string) $desc ),
			'outcome'           => (string) $outcome,
			'steps'             => [ (string) $operation, strtolower( (string) $stage ) ],
		] );
	}
}
