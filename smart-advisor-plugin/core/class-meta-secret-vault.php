<?php
/**
 * Smart Advisor — Meta Secret Vault (AES-256-GCM + HKDF-SHA256)
 *
 * Encrypts sensitive WhatsApp Cloud API credentials (access_token, app_secret, verify_token)
 * and account identifiers (phone_number_id, waba_id, business_id) at rest using AES-256-GCM
 * with Additional Authenticated Data (AAD) bound to each field name and autoload = false.
 *
 * Precedence Policy:
 *  - wp-config.php constants ALWAYS take top priority (except settings-managed verify_token after migration).
 *  - Encrypted database storage is used when constants are not defined.
 *  - Secrets are strictly prohibited from being sent to browser JS/HTML or written to debug.log.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SA_Meta_Secret_Vault {

	/**
	 * Encrypted credentials option (autoload = false).
	 */
	const SECRETS_OPTION = 'sa_whatsapp_meta_secrets';

	/**
	 * Encrypted account identifiers option (phone_number_id, waba_id, business_id; autoload = false).
	 */
	const ACCOUNT_VAULT_OPTION = 'sa_whatsapp_account_vault';

	/**
	 * Allowed secret keys stored in SECRETS_OPTION.
	 */
	const SECRET_FIELDS = [ 'access_token', 'app_secret', 'verify_token' ];

	/**
	 * Allowed account identifier keys stored encrypted in ACCOUNT_VAULT_OPTION.
	 */
	const ACCOUNT_FIELDS = [ 'phone_number_id', 'waba_id', 'business_id' ];

	/**
	 * Map of credential fields to their wp-config.php constant overrides.
	 *
	 * @return array<string,string>
	 */
	public static function get_constant_map() {
		return [
			'phone_number_id' => 'SA_META_WA_PHONE_NUMBER_ID',
			'waba_id'         => 'SA_META_WA_WABA_ID',
			'business_id'     => 'SA_META_WA_BUSINESS_ID',
			'app_id'          => 'SA_META_WA_APP_ID',
			'config_id'       => 'SA_META_WA_CONFIG_ID',
			'graph_version'   => 'SA_META_WA_GRAPH_VERSION',
			'access_token'    => 'SA_META_WA_ACCESS_TOKEN',
			'app_secret'      => 'SA_META_WA_APP_SECRET',
			'verify_token'    => 'SA_META_WA_VERIFY_TOKEN',
		];
	}

	/**
	 * Check whether a non-empty wp-config.php constant is defined.
	 *
	 * @param string $const_name Constant name.
	 * @return bool
	 */
	public static function has_wp_config_constant( $const_name ) {
		return '' !== (string) $const_name && defined( $const_name ) && '' !== trim( (string) constant( $const_name ) );
	}

	/**
	 * Check whether AES-256-GCM authenticated encryption is available in the current PHP runtime.
	 *
	 * @return bool
	 */
	public static function is_aes_256_gcm_supported() {
		if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) && function_exists( 'openssl_get_cipher_methods' ) ) {
			$methods = array_map( 'strtolower', (array) openssl_get_cipher_methods( true ) );
			if ( in_array( 'aes-256-gcm', $methods, true ) ) {
				return true;
			}
		}
		if ( function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
			return true;
		}
		return false;
	}

	/**
	 * Derive a deterministic 256-bit key from WordPress security keys/salts using HKDF-SHA256.
	 *
	 * @return string|WP_Error 32-byte binary key on success.
	 */
	private static function derive_crypto_key() {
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

		// Pure-PHP RFC 5869 HKDF-SHA256 fallback.
		$prk = hash_hmac( 'sha256', $ikm, $salt, true );
		$t1  = hash_hmac( 'sha256', $info . "\x01", $prk, true );
		return substr( $t1, 0, 32 );
	}

	/**
	 * Encrypt a credential or account identifier with AES-256-GCM bound to field name via AAD.
	 *
	 * @param string $plaintext Plain value to encrypt.
	 * @param string $field_key Allowed key name.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function encrypt( $plaintext, $field_key ) {
		$plaintext = (string) $plaintext;
		$field_key = sanitize_key( (string) $field_key );
		$allowed   = array_merge( self::SECRET_FIELDS, self::ACCOUNT_FIELDS );

		if ( '' === $plaintext || ! in_array( $field_key, $allowed, true ) ) {
			return new WP_Error( 'sa_meta_invalid_secret_payload', 'بيانات التشفير غير صالحة.' );
		}

		$key = self::derive_crypto_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}

		$aad = 'sa_meta_wa:v1:' . $field_key;

		if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_get_cipher_methods' ) ) {
			$methods = array_map( 'strtolower', (array) openssl_get_cipher_methods( true ) );
			if ( in_array( 'aes-256-gcm', $methods, true ) ) {
				try {
					$iv = random_bytes( 12 );
				} catch ( Exception $e ) {
					return new WP_Error( 'sa_meta_rng_failed', 'تعذر توليد IV عشوائي آمن.' );
				}
				$tag = '';
				$ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16 );
				if ( false === $ct || 16 !== strlen( (string) $tag ) ) {
					return new WP_Error( 'sa_meta_encrypt_failed', 'فشل تشفير السر عبر AES-256-GCM.' );
				}
				return [
					'v'   => 1,
					'alg' => 'aes-256-gcm',
					'iv'  => base64_encode( $iv ),
					'tag' => base64_encode( $tag ),
					'ct'  => base64_encode( $ct ),
					'fp'  => substr( hash( 'sha256', $key ), 0, 8 ),
					'at'  => gmdate( 'Y-m-d H:i:s' ),
				];
			}
		}

		if ( function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
			try {
				$nonce = random_bytes( SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES );
			} catch ( Exception $e ) {
				return new WP_Error( 'sa_meta_rng_failed', 'تعذر توليد Nonce عشوائي آمن.' );
			}
			$combined = sodium_crypto_aead_aes256gcm_encrypt( $plaintext, $aad, $nonce, $key );
			if ( ! is_string( $combined ) || strlen( $combined ) <= 16 ) {
				return new WP_Error( 'sa_meta_encrypt_failed', 'فشل تشفير السر عبر Sodium AES-256-GCM.' );
			}
			$tag = substr( $combined, -16 );
			$ct  = substr( $combined, 0, -16 );
			return [
				'v'   => 1,
				'alg' => 'sodium-aes-256-gcm',
				'iv'  => base64_encode( $nonce ),
				'tag' => base64_encode( $tag ),
				'ct'  => base64_encode( $ct ),
				'fp'  => substr( hash( 'sha256', $key ), 0, 8 ),
				'at'  => gmdate( 'Y-m-d H:i:s' ),
			];
		}

		return new WP_Error( 'sa_meta_crypto_unavailable', 'امتداد AES-256-GCM غير متاح في بيئة PHP الحالية؛ لن يتم حفظ الأسرار كنص صريح.' );
	}

	/**
	 * Decrypt an encrypted envelope and verify GCM authentication tag and AAD binding.
	 *
	 * @param mixed  $envelope  Encrypted array envelope.
	 * @param string $field_key Field key used as AAD.
	 * @return string|WP_Error
	 */
	public static function decrypt( $envelope, $field_key ) {
		$field_key = sanitize_key( (string) $field_key );
		if ( ! is_array( $envelope ) || 1 !== (int) ( $envelope['v'] ?? 0 ) ) {
			return new WP_Error( 'sa_meta_invalid_envelope', 'تنسيق السر المشفر غير صالح.' );
		}
		$alg = (string) ( $envelope['alg'] ?? '' );
		$iv  = base64_decode( (string) ( $envelope['iv'] ?? '' ), true );
		$tag = base64_decode( (string) ( $envelope['tag'] ?? '' ), true );
		$ct  = base64_decode( (string) ( $envelope['ct'] ?? '' ), true );

		if ( false === $iv || false === $tag || false === $ct || 12 !== strlen( $iv ) || 16 !== strlen( $tag ) || '' === $ct ) {
			return new WP_Error( 'sa_meta_corrupted_ciphertext', 'البيانات المشفرة تالفة أو ناقصة.' );
		}

		$key = self::derive_crypto_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$aad = 'sa_meta_wa:v1:' . $field_key;

		if ( 'aes-256-gcm' === $alg && function_exists( 'openssl_decrypt' ) ) {
			$plain = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad );
			if ( false === $plain || '' === $plain ) {
				return new WP_Error( 'sa_meta_decrypt_failed', 'تعذر فك تشفير السر أو تحقق التوقيع.' );
			}
			return (string) $plain;
		}

		if ( 'sodium-aes-256-gcm' === $alg && function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
			$plain = sodium_crypto_aead_aes256gcm_decrypt( $ct . $tag, $aad, $iv, $key );
			if ( false === $plain || '' === $plain ) {
				return new WP_Error( 'sa_meta_decrypt_failed', 'تعذر فك تشفير السر أو تحقق التوقيع.' );
			}
			return (string) $plain;
		}

		return new WP_Error( 'sa_meta_unsupported_alg', 'خوارزمية التشفير غير مدعومة.' );
	}

	/**
	 * Fetch stored encrypted secrets map.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function get_stored_secrets() {
		$raw = get_option( self::SECRETS_OPTION, [] );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * Persist encrypted secrets map with autoload = false.
	 *
	 * @param array<string,mixed> $secrets Encrypted secrets envelopes keyed by field name.
	 * @return bool
	 */
	public static function save_stored_secrets( array $secrets ) {
		$clean = [];
		foreach ( self::SECRET_FIELDS as $k ) {
			if ( isset( $secrets[ $k ] ) && is_array( $secrets[ $k ] ) ) {
				$clean[ $k ] = $secrets[ $k ];
			}
		}
		if ( empty( $clean ) ) {
			$res = delete_option( self::SECRETS_OPTION );
		} else {
			$res = update_option( self::SECRETS_OPTION, $clean, false );
		}
		if ( class_exists( 'SA_Settings' ) && method_exists( 'SA_Settings', 'clear_option_cache' ) ) {
			SA_Settings::clear_option_cache( self::SECRETS_OPTION );
		}
		return (bool) $res;
	}

	/**
	 * Fetch stored encrypted account identifiers map (phone_number_id, waba_id, business_id).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function get_stored_account_vault() {
		$raw = get_option( self::ACCOUNT_VAULT_OPTION, [] );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * Persist encrypted account identifiers with autoload = false.
	 *
	 * @param array<string,mixed> $vault Encrypted envelopes keyed by account field name.
	 * @return bool
	 */
	public static function save_stored_account_vault( array $vault ) {
		$clean = [];
		foreach ( self::ACCOUNT_FIELDS as $k ) {
			if ( isset( $vault[ $k ] ) && is_array( $vault[ $k ] ) ) {
				$clean[ $k ] = $vault[ $k ];
			}
		}
		if ( empty( $clean ) ) {
			$res = delete_option( self::ACCOUNT_VAULT_OPTION );
		} else {
			$res = update_option( self::ACCOUNT_VAULT_OPTION, $clean, false );
		}
		if ( class_exists( 'SA_Settings' ) && method_exists( 'SA_Settings', 'clear_option_cache' ) ) {
			SA_Settings::clear_option_cache( self::ACCOUNT_VAULT_OPTION );
		}
		return (bool) $res;
	}

	/**
	 * Encrypt and save one or more account identifiers (phone_number_id, waba_id, business_id).
	 * Passing empty string removes that field cleanly from the encrypted vault.
	 *
	 * @param array<string,string> $fields Map of field => plain string value.
	 * @return true|WP_Error
	 */
	public static function set_account_fields( array $fields ) {
		$vault = self::get_stored_account_vault();
		$dirty = false;

		foreach ( self::ACCOUNT_FIELDS as $k ) {
			if ( ! array_key_exists( $k, $fields ) ) {
				continue;
			}
			$val = trim( sanitize_text_field( (string) $fields[ $k ] ) );
			if ( '' === $val ) {
				if ( isset( $vault[ $k ] ) ) {
					unset( $vault[ $k ] );
					$dirty = true;
				}
				continue;
			}
			$encrypted = self::encrypt( $val, $k );
			if ( is_wp_error( $encrypted ) ) {
				return $encrypted;
			}
			$vault[ $k ] = $encrypted;
			$dirty       = true;
		}

		if ( $dirty ) {
			self::save_stored_account_vault( $vault );
		}
		return true;
	}

	/**
	 * Encrypt and save one or more secret fields (access_token, app_secret, verify_token).
	 *
	 * @param array<string,string> $fields Map of secret_field => plain string value.
	 * @return true|WP_Error
	 */
	public static function set_secret_fields( array $fields ) {
		$secrets = self::get_stored_secrets();
		$dirty   = false;

		foreach ( self::SECRET_FIELDS as $k ) {
			if ( ! array_key_exists( $k, $fields ) ) {
				continue;
			}
			$val = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', (string) $fields[ $k ] ) );
			if ( '' === $val ) {
				if ( isset( $secrets[ $k ] ) ) {
					unset( $secrets[ $k ] );
					$dirty = true;
				}
				continue;
			}
			$encrypted = self::encrypt( $val, $k );
			if ( is_wp_error( $encrypted ) ) {
				return $encrypted;
			}
			$secrets[ $k ] = $encrypted;
			$dirty         = true;
		}

		if ( $dirty ) {
			self::save_stored_secrets( $secrets );
		}
		return true;
	}

	/**
	 * Redact all secret values and bearer/oauth tokens before any logging or response rendering.
	 *
	 * @param string $text Raw message or log line.
	 * @return string
	 */
	public static function redact( $text ) {
		$s = (string) $text;
		if ( '' === $s ) {
			return '';
		}
		if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
			foreach ( self::SECRET_FIELDS as $secret_field ) {
				$val = SA_WhatsApp_Settings::get_meta_credential_value( $secret_field );
				if ( is_string( $val ) && strlen( $val ) >= 6 ) {
					$s = str_replace( $val, '[REDACTED_' . strtoupper( $secret_field ) . ']', $s );
				}
			}
		}
		$s = (string) preg_replace( '/(Authorization\s*:\s*Bearer\s+|Bearer\s+)[A-Za-z0-9._\-~+\/=]{6,}/i', '$1[REDACTED]', $s );
		$s = (string) preg_replace( '/\bEAA[A-Za-z0-9]{12,}\b/', '[REDACTED_META_TOKEN]', $s );
		$s = (string) preg_replace( '/([?&](?:access_token|client_secret|appsecret_proof|code)=)[^&\s]+/i', '$1[REDACTED]', $s );
		$s = (string) preg_replace( '/("(?:access_token|client_secret|app_secret)"\s*:\s*")[^"]+(")/i', '$1[REDACTED]$2', $s );
		return $s;
	}
}
