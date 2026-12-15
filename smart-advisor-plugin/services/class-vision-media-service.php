<?php
/**
 * Smart Advisor - Vision Media Service (Qwen 2.5 VL)
 *
 * Implements two store-ready visual flows without Meta Cloud API:
 *  1) Feature 1 — Visual Product Search:
 *     - Analyses transient product image in memory via Core_Gemini::analyze_image()
 *     - NEVER writes product-search images to server disk (zero disk storage)
 *     - Queries live WooCommerce catalog & returns verified product/category cards
 *
 *  2) Feature 3 — Transfer Receipt OCR & Protected Storage:
 *     - Extracts structured fields (provider, amount, currency, reference, date, sender)
 *     - Stores receipt images ONLY in a locked private directory
 *       (`uploads/sa-receipts-private/`) protected with `.htaccess`, `index.php`, `web.config`
 *     - Serves receipt images exclusively to authenticated admins (`manage_options`)
 *       via nonce-checked AJAX handler, and auto-purges expired files via cron
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Vision_Media_Service {

	const MAX_IMAGE_BYTES       = 2097152; // 2 MB decoded cap.
	const PRIVATE_DIR_NAME      = 'sa-receipts-private';
	const RECEIPTS_OPTION       = 'sa_protected_receipt_records';
	const MAX_STORED_RECORDS    = 200;
	const DEFAULT_RETENTION_DAY = 14;

	/**
	 * Register cron & admin-only AJAX handlers.
	 */
	public static function init() {
		add_action( 'wp_ajax_sa_view_receipt', [ __CLASS__, 'ajax_view_receipt' ] );
		add_action( 'wp_ajax_sa_delete_receipt', [ __CLASS__, 'ajax_delete_receipt' ] );
		add_action( 'wp_ajax_sa_purge_receipts', [ __CLASS__, 'ajax_purge_receipts' ] );
	}

	/**
	 * Process a storefront chat image turn (Product Search OR Transfer Receipt).
	 *
	 * @param array $params {
	 *     image_data, mime_type, caption, media_mode ('auto'|'product'|'receipt'),
	 *     order_id, conversation_state, known_context
	 * }
	 * @return array|WP_Error
	 */
	public static function process_chat_media( array $params ) {
		$caption    = sanitize_textarea_field( (string) ( $params['caption'] ?? '' ) );
		$media_mode = sanitize_key( (string) ( $params['media_mode'] ?? 'auto' ) );
		if ( ! in_array( $media_mode, [ 'auto', 'product', 'receipt' ], true ) ) {
			$media_mode = 'auto';
		}
		$order_id_hint = absint( $params['order_id'] ?? 0 );
		$conv_state    = is_array( $params['conversation_state'] ?? null ) ? $params['conversation_state'] : [];
		$known_ctx     = is_array( $params['known_context'] ?? null ) ? $params['known_context'] : [];

		$decoded = self::decode_and_validate_image(
			(string) ( $params['image_data'] ?? '' ),
			(string) ( $params['mime_type'] ?? '' )
		);
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		$base64 = $decoded['base64'];
		$mime   = $decoded['mime'];
		$binary = $decoded['binary'];

		if ( ! class_exists( 'Core_Gemini' ) || ! method_exists( 'Core_Gemini', 'analyze_image' ) ) {
			return new WP_Error( 'vision_unavailable', 'خدمة تحليل الصور غير مفعلة حالياً.' );
		}

		$prompts  = self::build_vision_prompts( $media_mode, $caption, $order_id_hint );
		$raw_json = Core_Gemini::analyze_image( $base64, $mime, $prompts['user'], $prompts['system'] );
		if ( is_wp_error( $raw_json ) ) {
			return $raw_json;
		}

		$parsed = self::parse_vision_json( (string) $raw_json );
		$kind   = self::resolve_effective_kind( $media_mode, $parsed, $caption );

		if ( 'receipt' === $kind ) {
			return self::handle_receipt_flow( $binary, $mime, $parsed, $caption, $order_id_hint, $known_ctx, $conv_state );
		}

		// Feature 1: Zero disk storage — release binary right away and search WooCommerce.
		unset( $binary, $base64, $decoded );
		return self::handle_product_search_flow( $parsed, $caption, $known_ctx, $conv_state );
	}

	/**
	 * Decode base64/data-URI payload and strictly verify real image bytes (JPEG/PNG/WebP).
	 *
	 * @return array{binary:string,base64:string,mime:string,ext:string}|WP_Error
	 */
	public static function decode_and_validate_image( $raw_input, $hint_mime = '' ) {
		$raw_input = trim( (string) $raw_input );
		$mime      = strtolower( trim( (string) $hint_mime ) );

		if ( preg_match( '/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/is', $raw_input, $m ) ) {
			$mime      = strtolower( $m[1] );
			$raw_input = $m[2];
		}

		if ( 'image/jpg' === $mime ) {
			$mime = 'image/jpeg';
		}

		$clean_b64 = preg_replace( '/\s+/', '', $raw_input );
		if ( ! is_string( $clean_b64 ) || '' === $clean_b64 ) {
			return new WP_Error( 'empty_image', 'لم يتم استلام بيانات الصورة.' );
		}

		// Quick pre-decode ceiling check to guard memory (~2.8MB base64 for 2MB binary).
		if ( strlen( $clean_b64 ) > 2900000 ) {
			return new WP_Error( 'image_too_large', 'حجم الصورة يتجاوز الحد المسموح (2 ميجابايت).' );
		}

		$binary = base64_decode( $clean_b64, true );
		if ( false === $binary || strlen( $binary ) < 32 ) {
			return new WP_Error( 'invalid_image_data', 'ملف الصورة غير صالح أو تالف.' );
		}
		if ( strlen( $binary ) > self::MAX_IMAGE_BYTES ) {
			return new WP_Error( 'image_too_large', 'حجم الصورة يتجاوز الحد المسموح (2 ميجابايت).' );
		}

		$detected_mime = self::detect_real_image_mime( $binary );
		$ext_map       = [
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		];
		if ( '' === $detected_mime || ! isset( $ext_map[ $detected_mime ] ) ) {
			return new WP_Error( 'unsupported_image_type', 'يرجى إرسال صورة بصيغة JPG أو PNG أو WebP فقط.' );
		}

		return [
			'binary' => $binary,
			'base64' => base64_encode( $binary ),
			'mime'   => $detected_mime,
			'ext'    => $ext_map[ $detected_mime ],
		];
	}

	/**
	 * Sniff binary magic bytes + getimagesizefromstring to prevent spoofed uploads.
	 */
	private static function detect_real_image_mime( $binary ) {
		if ( function_exists( 'getimagesizefromstring' ) ) {
			$info = @getimagesizefromstring( $binary );
			if ( is_array( $info ) && ! empty( $info['mime'] ) ) {
				$m = strtolower( (string) $info['mime'] );
				if ( in_array( $m, [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
					return $m;
				}
				return '';
			}
		}
		// Magic byte fallback when GD/exif image helpers are absent.
		if ( "\xFF\xD8\xFF" === substr( $binary, 0, 3 ) ) {
			return 'image/jpeg';
		}
		if ( "\x89PNG\r\n\x1A\n" === substr( $binary, 0, 8 ) ) {
			return 'image/png';
		}
		if ( 'RIFF' === substr( $binary, 0, 4 ) && 'WEBP' === substr( $binary, 8, 4 ) ) {
			return 'image/webp';
		}
		return '';
	}

	/**
	 * Build compact deterministic JSON prompt tailored for Qwen 2.5 VL (3B).
	 */
	private static function build_vision_prompts( $media_mode, $caption, $order_id_hint ) {
		$system = 'أنت مساعد رؤية لمتجر إلكتروني. حلّل الصورة وأعد JSON صالحاً فقط بدون أي نص أو شرح خارج JSON.'
			. "\nالقالب المطلوب:\n"
			. '{"kind":"product|receipt|unclear",'
			. '"product":{"query_ar":"","category":"","keywords":[],"color":"","brand":"","style":""},'
			. '"receipt":{"provider":"","amount":"","currency":"","reference":"","date":"","sender_name":"","confidence":"high|medium|low"},'
			. '"reply_summary":""}';

		$hints = [];
		if ( 'product' === $media_mode ) {
			$hints[] = 'المستخدم أرسل هذه الصورة للبحث عن منتج مشابه في المتجر (kind = "product").';
		} elseif ( 'receipt' === $media_mode ) {
			$hints[] = 'المستخدم أرسل هذه الصورة كإيصال/سند تحويل بنكي أو محفظة إلكترونية (kind = "receipt"). اقرأ المبلغ والعملة واسم البنك/المحفظة ورقم العملية المرجعي والتاريخ واسم المحوّل بدقة.';
		} else {
			$hints[] = 'حدّد أولاً نوع الصورة: "product" إذا كانت صورة منتج، أو "receipt" إذا كانت إيصال/حوالة مالية، أو "unclear" إذا كانت غير واضحة.';
		}

		if ( '' !== $caption ) {
			$hints[] = 'رسالة العميل المرفقة: ' . $caption;
		}
		if ( $order_id_hint > 0 ) {
			$hints[] = 'رقم الطلب المذكور: ' . $order_id_hint;
		}

		$hints[] = 'اكتب query_ar و keywords بالعربية الواضحة لتناسب البحث في متجر عربي (ومع اسم الماركة بالإنجليزية إن ظهر على المنتج). أعد JSON فقط.';

		return [
			'system' => $system,
			'user'   => implode( "\n", $hints ),
		];
	}

	/**
	 * Robust JSON extractor for VLM responses (handles code fences or prose around JSON).
	 */
	public static function parse_vision_json( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return [ 'kind' => 'unclear', 'reply_summary' => '' ];
		}

		if ( class_exists( 'SA_Agent_Core' ) && method_exists( 'SA_Agent_Core', 'parse_json_response' ) ) {
			$decoded = SA_Agent_Core::parse_json_response( $raw );
			if ( is_array( $decoded ) && ! empty( $decoded ) ) {
				return $decoded;
			}
		}

		$clean = preg_replace( '/^```(?:json)?\s*|\s*```$/im', '', $raw );
		$data  = json_decode( trim( (string) $clean ), true );
		if ( is_array( $data ) ) {
			return $data;
		}

		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$data = json_decode( $m[0], true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return [
			'kind'          => 'unclear',
			'product'       => [ 'query_ar' => sanitize_text_field( self::utf8_cut( $raw, 120 ) ) ],
			'reply_summary' => sanitize_text_field( self::utf8_cut( $raw, 220 ) ),
		];
	}

	private static function resolve_effective_kind( $media_mode, array $parsed, $caption ) {
		if ( 'product' === $media_mode || 'receipt' === $media_mode ) {
			return $media_mode;
		}
		$kind = strtolower( trim( (string) ( $parsed['kind'] ?? '' ) ) );
		if ( 'receipt' === $kind ) {
			return 'receipt';
		}
		if ( 'product' === $kind ) {
			return 'product';
		}
		// Heuristic safety fallback if VL omitted `kind`
		$rcpt = is_array( $parsed['receipt'] ?? null ) ? $parsed['receipt'] : [];
		$has_receipt_signals = ! empty( $rcpt['amount'] ) || ! empty( $rcpt['reference'] ) || ! empty( $rcpt['provider'] );
		if ( $has_receipt_signals || preg_match( '/(?:ايصال|إيصال|سند|حوالة|حولت|تحويل|دفع|طلب\s*#?\d+)/iu', $caption ) ) {
			return 'receipt';
		}
		return 'product';
	}

	// =========================================================================
	// FEATURE 1: Product Search from Image (ZERO server disk writes)
	// =========================================================================

	private static function handle_product_search_flow( array $parsed, $caption, array $known_ctx, array $conv_state ) {
		$pinfo    = is_array( $parsed['product'] ?? null ) ? $parsed['product'] : [];
		$query_ar = sanitize_text_field( (string) ( $pinfo['query_ar'] ?? '' ) );
		$category = sanitize_text_field( (string) ( $pinfo['category'] ?? '' ) );
		$color    = sanitize_text_field( (string) ( $pinfo['color'] ?? '' ) );
		$brand    = sanitize_text_field( (string) ( $pinfo['brand'] ?? '' ) );
		$style    = sanitize_text_field( (string) ( $pinfo['style'] ?? '' ) );
		$keywords = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $pinfo['keywords'] ?? [] ) ) ) ) );

		$search_terms = array_values( array_unique( array_filter( array_merge(
			[ $caption, $query_ar, $category, $brand ],
			array_slice( $keywords, 0, 5 )
		) ) ) );

		$combined_query = trim( implode( ' ', array_filter( [ $caption, $query_ar ] ) ) );
		if ( '' === $combined_query && ! empty( $search_terms ) ) {
			$combined_query = implode( ' ', array_slice( $search_terms, 0, 3 ) );
		}

		$collected_products = [];
		$category_card      = null;
		$seen_ids           = [];
		$cat_reply          = '';

		// 1) Try Hierarchical Category Intent + Unified Product Search first when available.
		if ( '' !== $combined_query && class_exists( 'SA_Category_Intent_Service' ) && SA_Category_Intent_Service::is_available() ) {
			$web_active_ctx = is_array( $conv_state['active_context'] ?? null ) ? $conv_state['active_context'] : [];
			$web_config     = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
			$cat_res        = SA_Category_Intent_Service::process_turn( $combined_query, $web_active_ctx, $web_config );
			if ( is_array( $cat_res ) && ! empty( $cat_res['handled'] ) ) {
				foreach ( array_merge( (array) ( $cat_res['products'] ?? [] ), (array) ( $cat_res['alternatives'] ?? [] ) ) as $item ) {
					$pid = absint( $item['id'] ?? 0 );
					if ( $pid > 0 && ! isset( $seen_ids[ $pid ] ) ) {
						$seen_ids[ $pid ]     = true;
						$collected_products[] = $item;
					}
				}
				if ( ! empty( $cat_res['category_card'] ) && is_array( $cat_res['category_card'] ) ) {
					$category_card = $cat_res['category_card'];
				}
				if ( ! empty( $cat_res['reply'] ) && is_string( $cat_res['reply'] ) ) {
					$cat_reply = $cat_res['reply'];
				}
				if ( ! empty( $cat_res['active_context'] ) && is_array( $cat_res['active_context'] ) ) {
					$conv_state['active_context'] = $cat_res['active_context'];
				}
			}
		}

		// 2) Supplement using Unified Product Search if needed.
		if ( count( $collected_products ) < 3 && '' !== $combined_query && class_exists( 'SA_Agent_Core' ) && class_exists( 'SA_Unified_Product_Search' ) ) {
			$active_ctx = is_array( $conv_state['active_context'] ?? null ) ? $conv_state['active_context'] : [];
			$need       = SA_Agent_Core::analyze_need( [
				'message'        => $combined_query,
				'active_context' => $active_ctx,
			] );
			$u_res = SA_Unified_Product_Search::search( $need, $active_ctx );
			if ( is_array( $u_res ) && ! empty( $u_res['handled'] ) ) {
				foreach ( array_merge( (array) ( $u_res['products'] ?? [] ), (array) ( $u_res['alternatives'] ?? [] ) ) as $item ) {
					$pid = absint( $item['id'] ?? 0 );
					if ( $pid > 0 && ! isset( $seen_ids[ $pid ] ) ) {
						$seen_ids[ $pid ]     = true;
						$collected_products[] = $item;
					}
				}
				if ( null === $category_card && ! empty( $u_res['category_card'] ) ) {
					$category_card = $u_res['category_card'];
				}
			}
		}

		// 3) Supplement directly by extracted visual keywords via Service_Smart_Search::find_by_name_contains.
		if ( count( $collected_products ) < 3 && class_exists( 'Service_Smart_Search' ) ) {
			$search_known = [
				'synonym_terms' => $search_terms,
				'color'         => $color,
				'brand'         => $brand,
				'style'         => $style,
			];
			foreach ( $search_terms as $term ) {
				if ( count( $collected_products ) >= 6 ) {
					break;
				}
				$hits = Service_Smart_Search::find_by_name_contains( $term, 6, $search_known );
				foreach ( (array) $hits as $item ) {
					$pid = absint( $item['id'] ?? 0 );
					if ( $pid > 0 && ! isset( $seen_ids[ $pid ] ) ) {
						$seen_ids[ $pid ]     = true;
						$collected_products[] = $item;
					}
				}
			}
		}

		$top_products = array_slice( $collected_products, 0, 3 );
		$product_ids  = [];
		foreach ( $top_products as $p ) {
			$pid = absint( $p['id'] ?? 0 );
			if ( $pid > 0 ) {
				$product_ids[] = $pid;
			}
		}
		if ( ! empty( $product_ids ) ) {
			$conv_state['last_product_ids'] = $product_ids;
		}

		$detected_parts = array_filter( [
			$query_ar ?: $category,
			'' !== $brand ? 'العلامة: ' . $brand : '',
			'' !== $color ? 'اللون: ' . $color : '',
		] );
		$vision_label = ! empty( $detected_parts )
			? implode( ' — ', $detected_parts )
			: sanitize_text_field( (string) ( $parsed['reply_summary'] ?? 'المنتج الظاهر في الصورة' ) );

		if ( ! empty( $top_products ) ) {
			$reply = '🔍 تم تحليل الصورة: **' . $vision_label . '**' . "\n\n"
				. 'إليك أقرب المنتجات المتوفرة لدينا في المتجر حالياً:';
		} elseif ( null !== $category_card && ! empty( $cat_reply ) ) {
			$reply = '🔍 تم تحليل الصورة: **' . $vision_label . '**' . "\n\n" . $cat_reply;
		} else {
			$reply = '🔍 تعرّفت من الصورة على: **' . $vision_label . '**' . "\n\n"
				. 'لم أجد منتجاً مطابقاً بنفس المواصفات في المخزون حالياً. اكتب لي اسم الصنف أو الميزانية المطلوبة وسأرشح لك أقرب البدائل.';
		}

		return [
			'kind'               => 'product',
			'reply'              => $reply,
			'raw_products'       => $top_products,
			'category_card'      => $category_card,
			'known_context'      => $known_ctx,
			'conversation_state' => $conv_state,
			'vision_meta'        => [
				'mode'     => 'product',
				'stored'   => false,
				'query'    => $query_ar,
				'keywords' => $keywords,
			],
		];
	}

	// =========================================================================
	// FEATURE 3: Transfer Receipt OCR & Protected Private Storage (Option A)
	// =========================================================================

	private static function handle_receipt_flow( $binary, $mime, array $parsed, $caption, $order_id_hint, array $known_ctx, array $conv_state ) {
		$rcpt      = is_array( $parsed['receipt'] ?? null ) ? $parsed['receipt'] : [];
		$provider  = sanitize_text_field( (string) ( $rcpt['provider'] ?? '' ) );
		$amount    = sanitize_text_field( (string) ( $rcpt['amount'] ?? '' ) );
		$currency  = sanitize_text_field( (string) ( $rcpt['currency'] ?? '' ) );
		$reference = sanitize_text_field( (string) ( $rcpt['reference'] ?? '' ) );
		$date      = sanitize_text_field( (string) ( $rcpt['date'] ?? '' ) );
		$sender    = sanitize_text_field( (string) ( $rcpt['sender_name'] ?? '' ) );
		$conf      = sanitize_key( (string) ( $rcpt['confidence'] ?? 'medium' ) );
		if ( ! in_array( $conf, [ 'high', 'medium', 'low' ], true ) ) {
			$conf = 'medium';
		}

		if ( $order_id_hint <= 0 && '' !== $caption && preg_match( '/(?:طلب|order|#)\s*[:#]?\s*(\d{1,10})/iu', $caption, $om ) ) {
			$order_id_hint = absint( $om[1] );
		}

		$ocr_data = [
			'provider'    => $provider,
			'amount'      => $amount,
			'currency'    => $currency,
			'reference'   => $reference,
			'date'        => $date,
			'sender_name' => $sender,
			'confidence'  => $conf,
		];

		$ext    = ( 'image/png' === $mime ) ? 'png' : ( ( 'image/webp' === $mime ) ? 'webp' : 'jpg' );
		$saved  = self::save_protected_receipt_file( $binary, $mime, $ext, $ocr_data, $order_id_hint, $caption );
		unset( $binary );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$retention_days = self::get_retention_days();

		$lines   = [ '🧾 **تم استلام صورة الإيصال وحفظها في الأرشيف المحمي للمراجعة**' ];
		$details = [];
		if ( '' !== $provider )  $details[] = '• الجهة / البنك: ' . $provider;
		if ( '' !== $amount )    $details[] = '• المبلغ: ' . trim( $amount . ' ' . $currency );
		if ( '' !== $reference ) $details[] = '• رقم العملية: ' . $reference;
		if ( '' !== $date )      $details[] = '• التاريخ: ' . $date;
		if ( '' !== $sender )    $details[] = '• اسم المحوّل: ' . $sender;

		if ( ! empty( $details ) ) {
			$lines[] = implode( "\n", $details );
		} else {
			$lines[] = 'لم تتضح بعض تفاصيل النص في الصورة بوضوح تام، لكنها وصلت لإدارة المتجر للمراجعة اليدوية.';
		}

		if ( ! empty( $saved['order_linked'] ) && ! empty( $saved['order_id'] ) ) {
			$lines[] = '✅ تم ربط الإيصال تلقائياً بملاحظات طلبك رقم **#' . (int) $saved['order_id'] . '**.';
		} elseif ( $order_id_hint > 0 ) {
			$lines[] = '📌 تم تسجيل رقم الطلب المشار إليه (#' . (int) $order_id_hint . ') ليطابقه المشرف عند المراجعة.';
		} else {
			$lines[] = '💡 إذا أردت، اكتب لنا رقم طلبك الآن لنضيفه لملاحظات المراجعة.';
		}

		$lines[] = '🔒 الصورة محفوظة بصلاحية مشرف فقط وتُحذف تلقائياً بعد ' . (int) $retention_days . ' يوماً.';

		return [
			'kind'               => 'receipt',
			'reply'              => implode( "\n\n", $lines ),
			'raw_products'       => [],
			'category_card'      => null,
			'known_context'      => $known_ctx,
			'conversation_state' => $conv_state,
			'vision_meta'        => [
				'mode'           => 'receipt',
				'stored'         => true,
				'receipt_id'     => $saved['receipt_id'],
				'retention_days' => $retention_days,
				'order_linked'   => ! empty( $saved['order_linked'] ),
				'ocr'            => $ocr_data,
			],
		];
	}

	/**
	 * Ensure `wp-content/uploads/sa-receipts-private` exists and is completely
	 * blocked from direct HTTP access (Apache, LiteSpeed, Nginx hints, IIS).
	 *
	 * @return string|WP_Error
	 */
	public static function ensure_protected_directory() {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return new WP_Error( 'uploads_unavailable', 'مجلد التحميلات غير متاح.' );
		}
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'uploads_unavailable', 'تعذر الوصول إلى مسار التحميلات في ووردبريس.' );
		}

		$dir = rtrim( (string) $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . self::PRIVATE_DIR_NAME;
		if ( ! is_dir( $dir ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $dir );
			} else {
				@mkdir( $dir, 0750, true );
			}
		}
		if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			return new WP_Error( 'receipt_dir_unwritable', 'تعذر الكتابة في مجلد الإيصالات المحمي.' );
		}

		$htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$ht_rules = "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<FilesMatch \".*\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n</FilesMatch>\n";
			@file_put_contents( $htaccess, $ht_rules );
		}

		$index_php = $dir . DIRECTORY_SEPARATOR . 'index.php';
		if ( ! file_exists( $index_php ) ) {
			@file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		$web_config = $dir . DIRECTORY_SEPARATOR . 'web.config';
		if ( ! file_exists( $web_config ) ) {
			$wc_rules = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
			@file_put_contents( $web_config, $wc_rules );
		}

		return $dir;
	}

	/**
	 * Persist verified receipt image bytes in private directory + record metadata.
	 */
	private static function save_protected_receipt_file( $binary, $mime, $ext, array $ocr_data, $order_id_hint, $caption ) {
		$dir = self::ensure_protected_directory();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$rand       = function_exists( 'wp_generate_password' )
			? strtolower( wp_generate_password( 16, false, false ) )
			: bin2hex( random_bytes( 8 ) );
		$rand       = preg_replace( '/[^a-z0-9]/', '', (string) $rand );
		$receipt_id = 'sa-rcpt-' . gmdate( 'Ymd-His' ) . '-' . $rand;
		$filename   = $receipt_id . '.' . $ext;
		$filepath   = $dir . DIRECTORY_SEPARATOR . $filename;

		$written = @file_put_contents( $filepath, $binary );
		if ( false === $written || $written <= 0 ) {
			return new WP_Error( 'receipt_write_failed', 'تعذر حفظ صورة الإيصال على الخادم.' );
		}
		@chmod( $filepath, 0640 );

		$now            = time();
		$retention_days = self::get_retention_days();
		$expires_at     = $now + ( $retention_days * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) );
		$user_id        = is_user_logged_in() ? (int) get_current_user_id() : 0;

		// Safe WooCommerce order linking (verified ownership only!).
		$linked_order_id = 0;
		$order_linked    = false;
		if ( function_exists( 'wc_get_order' ) ) {
			$candidate_order = null;
			if ( $order_id_hint > 0 ) {
				$maybe = wc_get_order( $order_id_hint );
				if ( $maybe && self::can_attach_receipt_to_order( $maybe, $user_id ) ) {
					$candidate_order = $maybe;
				}
			} elseif ( $user_id > 0 && function_exists( 'wc_get_orders' ) ) {
				$recent = wc_get_orders( [
					'customer_id' => $user_id,
					'status'      => [ 'wc-pending', 'wc-on-hold', 'pending', 'on-hold' ],
					'limit'       => 1,
					'orderby'     => 'date',
					'order'       => 'DESC',
				] );
				if ( ! empty( $recent ) && is_object( $recent[0] ) ) {
					$candidate_order = $recent[0];
				}
			}

			if ( $candidate_order && is_object( $candidate_order ) && method_exists( $candidate_order, 'get_id' ) ) {
				$linked_order_id = (int) $candidate_order->get_id();
				$order_linked    = true;
				$note_parts      = [ '[Smart Advisor OCR — إيصال تحويل محمي]' ];
				$note_parts[]    = 'معرّف الإيصال: ' . $receipt_id;
				if ( '' !== $ocr_data['provider'] )  $note_parts[] = 'الجهة: ' . $ocr_data['provider'];
				if ( '' !== $ocr_data['amount'] )    $note_parts[] = 'المبلغ: ' . trim( $ocr_data['amount'] . ' ' . $ocr_data['currency'] );
				if ( '' !== $ocr_data['reference'] ) $note_parts[] = 'المرجع: ' . $ocr_data['reference'];
				if ( '' !== $ocr_data['date'] )      $note_parts[] = 'التاريخ: ' . $ocr_data['date'];
				if ( '' !== $ocr_data['sender_name'] ) $note_parts[] = 'المحوّل: ' . $ocr_data['sender_name'];
				$note_parts[] = 'عرض الإيصال من لوحة Smart Advisor (يُحذف تلقائياً بعد ' . $retention_days . ' يوماً).';

				if ( method_exists( $candidate_order, 'add_order_note' ) ) {
					$candidate_order->add_order_note( implode( "\n", $note_parts ), 0, false );
				}
				if ( method_exists( $candidate_order, 'update_meta_data' ) ) {
					$candidate_order->update_meta_data( '_sa_receipt_id', $receipt_id );
					$candidate_order->update_meta_data( '_sa_receipt_ocr', $ocr_data );
					if ( method_exists( $candidate_order, 'save' ) ) {
						$candidate_order->save();
					}
				}
			}
		}

		$records = self::get_receipt_records();
		array_unshift( $records, [
			'id'               => $receipt_id,
			'file_name'        => $filename,
			'mime'             => $mime,
			'size'             => (int) $written,
			'created_at'       => $now,
			'expires_at'       => $expires_at,
			'user_id'          => $user_id,
			'order_id'         => $linked_order_id,
			'order_linked'     => $order_linked,
			'claimed_order_id' => $order_linked ? $linked_order_id : $order_id_hint,
			'caption'          => self::utf8_cut( sanitize_text_field( $caption ), 140 ),
			'ocr'              => $ocr_data,
		] );
		$records = array_slice( $records, 0, self::MAX_STORED_RECORDS );
		self::save_receipt_records( $records );

		return [
			'receipt_id'   => $receipt_id,
			'order_id'     => $linked_order_id,
			'order_linked' => $order_linked,
		];
	}

	/**
	 * Strictly verify current actor owns the WooCommerce order before linking a receipt note.
	 */
	private static function can_attach_receipt_to_order( $order, $user_id ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$order_user_id = method_exists( $order, 'get_user_id' ) ? (int) $order->get_user_id() : 0;
		if ( $user_id > 0 && $order_user_id === $user_id ) {
			return true;
		}
		if ( function_exists( 'WC' ) && WC() && WC()->session && method_exists( WC()->session, 'get' ) ) {
			$awaiting = absint( WC()->session->get( 'order_awaiting_payment', 0 ) );
			if ( $awaiting > 0 && method_exists( $order, 'get_id' ) && (int) $order->get_id() === $awaiting ) {
				return true;
			}
		}
		return false;
	}

	public static function get_retention_days() {
		$days = class_exists( 'SA_Settings' )
			? absint( SA_Settings::get( 'receipt_retention_days', self::DEFAULT_RETENTION_DAY ) )
			: self::DEFAULT_RETENTION_DAY;
		if ( $days < 1 ) {
			return self::DEFAULT_RETENTION_DAY;
		}
		return min( 90, $days );
	}

	public static function get_receipt_records() {
		$raw = get_option( self::RECEIPTS_OPTION, [] );
		return is_array( $raw ) ? $raw : [];
	}

	private static function save_receipt_records( array $records ) {
		update_option( self::RECEIPTS_OPTION, array_values( $records ), false );
	}

	/**
	 * Scheduled cleanup: purge expired private receipt files + metadata.
	 * Hooked into `sa_refresh_customer_prefs` hourly cron.
	 */
	public static function purge_expired_receipts( $force_all = false ) {
		$upload = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : [];
		$dir    = ! empty( $upload['basedir'] )
			? rtrim( (string) $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . self::PRIVATE_DIR_NAME
			: '';

		$now     = time();
		$records = self::get_receipt_records();
		$kept    = [];
		$purged  = 0;

		foreach ( $records as $rec ) {
			if ( ! is_array( $rec ) ) {
				continue;
			}
			$exp       = (int) ( $rec['expires_at'] ?? 0 );
			$is_expire = $force_all || ( $exp > 0 && $exp <= $now );
			$file_name = basename( (string) ( $rec['file_name'] ?? '' ) );

			if ( $is_expire ) {
				if ( '' !== $dir && '' !== $file_name ) {
					$path = $dir . DIRECTORY_SEPARATOR . $file_name;
					if ( is_file( $path ) ) {
						@unlink( $path );
					}
				}
				$purged++;
				continue;
			}

			// Drop record if file already vanished on disk.
			if ( '' !== $dir && '' !== $file_name && ! is_file( $dir . DIRECTORY_SEPARATOR . $file_name ) ) {
				continue;
			}
			$kept[] = $rec;
		}

		// Also sweep orphaned receipt files inside private dir past retention window.
		if ( '' !== $dir && is_dir( $dir ) ) {
			$max_age = self::get_retention_days() * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );
			$files   = @glob( $dir . DIRECTORY_SEPARATOR . 'sa-rcpt-*.*' );
			if ( is_array( $files ) ) {
				foreach ( $files as $fpath ) {
					if ( ! is_file( $fpath ) ) {
						continue;
					}
					$mtime = @filemtime( $fpath );
					if ( $force_all || ( $mtime && ( $now - $mtime ) > $max_age ) ) {
						@unlink( $fpath );
						$purged++;
					}
				}
			}
		}

		self::save_receipt_records( $kept );
		return $purged;
	}

	/**
	 * Admin-only AJAX image streamer for private receipt files.
	 */
	public static function ajax_view_receipt() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'غير مصرح بالوصول.', '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'sa_receipt_admin', 'nonce' );

		$receipt_id = sanitize_key( (string) ( $_GET['receipt_id'] ?? '' ) );
		if ( '' === $receipt_id || ! preg_match( '/^sa-rcpt-[a-z0-9\-]+$/', $receipt_id ) ) {
			wp_die( 'معرّف غير صالح.', '', [ 'response' => 400 ] );
		}

		$found = null;
		foreach ( self::get_receipt_records() as $rec ) {
			if ( is_array( $rec ) && ( $rec['id'] ?? '' ) === $receipt_id ) {
				$found = $rec;
				break;
			}
		}
		if ( ! $found ) {
			wp_die( 'الإيصال غير موجود أو انتهت مدة حفظه.', '', [ 'response' => 404 ] );
		}

		$upload = wp_upload_dir();
		$dir    = rtrim( (string) ( $upload['basedir'] ?? '' ), '/\\' ) . DIRECTORY_SEPARATOR . self::PRIVATE_DIR_NAME;
		$file   = basename( (string) ( $found['file_name'] ?? '' ) );
		$path   = $dir . DIRECTORY_SEPARATOR . $file;

		$real_dir  = realpath( $dir );
		$real_file = realpath( $path );
		if ( ! $real_dir || ! $real_file || 0 !== strpos( $real_file, $real_dir . DIRECTORY_SEPARATOR ) || ! is_readable( $real_file ) ) {
			wp_die( 'ملف الإيصال غير متوفر.', '', [ 'response' => 404 ] );
		}

		$mime = in_array( (string) ( $found['mime'] ?? '' ), [ 'image/jpeg', 'image/png', 'image/webp' ], true )
			? (string) $found['mime']
			: 'image/jpeg';

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: inline; filename="' . $file . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . (string) filesize( $real_file ) );
		readfile( $real_file );
		exit;
	}

	/**
	 * Admin-only delete single protected receipt.
	 */
	public static function ajax_delete_receipt() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'غير مصرح' ], 403 );
		}
		check_ajax_referer( 'sa_receipt_admin', 'nonce' );

		$receipt_id = sanitize_key( (string) ( $_POST['receipt_id'] ?? '' ) );
		if ( '' === $receipt_id ) {
			wp_send_json_error( [ 'message' => 'معرّف مفقود' ], 400 );
		}

		$upload = wp_upload_dir();
		$dir    = rtrim( (string) ( $upload['basedir'] ?? '' ), '/\\' ) . DIRECTORY_SEPARATOR . self::PRIVATE_DIR_NAME;
		$kept   = [];
		foreach ( self::get_receipt_records() as $rec ) {
			if ( ! is_array( $rec ) ) continue;
			if ( ( $rec['id'] ?? '' ) === $receipt_id ) {
				$file = basename( (string) ( $rec['file_name'] ?? '' ) );
				if ( '' !== $file && is_file( $dir . DIRECTORY_SEPARATOR . $file ) ) {
					@unlink( $dir . DIRECTORY_SEPARATOR . $file );
				}
				continue;
			}
			$kept[] = $rec;
		}
		self::save_receipt_records( $kept );
		wp_send_json_success( [ 'deleted' => true ] );
	}

	/**
	 * Admin-only manual trigger to purge expired receipts immediately.
	 */
	public static function ajax_purge_receipts() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'غير مصرح' ], 403 );
		}
		check_ajax_referer( 'sa_receipt_admin', 'nonce' );
		$count = self::purge_expired_receipts( false );
		wp_send_json_success( [ 'purged' => (int) $count ] );
	}

	private static function utf8_cut( $text, $len ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, (int) $len, 'UTF-8' ) : substr( $text, 0, (int) $len );
	}
}
