<?php
/**
 * Smart Advisor - Verified WooCommerce Agent Tools & Permission Guard (v7.0.0 - Phase 4)
 *
 * Implements Option C (Hybrid Agent with Strict Permission & Ownership Guards):
 *  - Safe WhatsApp Cart staging (PENDING_APPROVAL -> atomic single consumption -> signed cart activation)
 *  - Ownership-verified WooCommerce Order Lookup (blocked for unverified / group senders)
 *  - Interactive WhatsApp approval buttons (نعم، أضف للسلة / إلغاء)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Agent_Commerce_Tools {

    const META_CART_HASH    = '_sa_wa_cart_token_hash';
    const META_CART_EXP     = '_sa_wa_cart_expires';
    const META_CART_ITEMS   = '_sa_wa_cart_items';
    const CART_TOKEN_TTL    = 86400; // 24 hours

    public static function init() {
        add_filter( 'sa_agent_handle_pending_decision', [ __CLASS__, 'handle_pending_decision' ], 10, 4 );
        add_filter( 'sa_agent_handle_sensitive_tool', [ __CLASS__, 'handle_sensitive_tool' ], 10, 4 );
        add_action( 'template_redirect', [ __CLASS__, 'handle_cart_activation' ], 2 );
    }

    /**
     * Handle customer's approval or rejection for an active PENDING_APPROVAL action.
     */
    public static function handle_pending_decision( $result, array $plan, $request, array $ctx ) {
        if ( null !== $result || ! class_exists( 'SA_Agent_Store' ) ) {
            return $result;
        }
        $action   = is_array( $plan['pending_action'] ?? null ) ? $plan['pending_action'] : null;
        $decision = (string) ( $plan['pending_decision'] ?? '' );
        if ( ! $action || empty( $action['id'] ) || ! in_array( $decision, [ 'approve', 'reject' ], true ) ) {
            return $result;
        }

        if ( ! empty( $ctx['is_group'] ) ) {
            SA_Agent_Store::resolve_pending_action( (int) $action['id'], SA_Agent_Store::ACTION_REJECTED, 'group_blocked' );
            return [
                'reply'  => 'لحماية حسابك، لا يمكن إتمام عمليات السلة داخل المجموعات. راسلني في محادثة خاصة.',
                'intent' => 'PENDING_REJECTED',
            ];
        }

        if ( 'reject' === $decision ) {
            $ok = SA_Agent_Store::resolve_pending_action( (int) $action['id'], SA_Agent_Store::ACTION_REJECTED, 'customer_text' );
            return [
                'reply'  => $ok ? 'تم إلغاء الإجراء ولن تتم إضافة أي منتجات للسلة. كيف أساعدك أيضاً؟' : 'انتهت صلاحية هذا الطلب أو تمت معالجته مسبقاً.',
                'intent' => 'PENDING_REJECTED',
            ];
        }

        // 'approve' === $decision -> atomic consumption before executing cart preparation
        $payload = is_array( $action['payload'] ?? null ) ? $action['payload'] : [];
        $user_id = absint( $action['user_id'] ?? 0 );
        $items   = self::sanitize_cart_items( (array) ( $payload['items'] ?? [] ) );

        if ( empty( $items ) ) {
            SA_Agent_Store::resolve_pending_action( (int) $action['id'], SA_Agent_Store::ACTION_FAILED, 'customer_text', [ 'reason' => 'empty_items' ] );
            return [
                'reply'  => 'تعذر إيجاد المنتجات المطلوبة للإضافة. فضلاً أعد تحديد المنتج.',
                'intent' => 'CART_FAILED',
            ];
        }

        $consumed = SA_Agent_Store::resolve_pending_action(
            (int) $action['id'],
            SA_Agent_Store::ACTION_APPROVED,
            'customer_text',
            [ 'items_count' => count( $items ), 'user_id' => $user_id ]
        );
        if ( ! $consumed ) {
            return [
                'reply'  => 'تم تنفيذ هذا التأكيد مسبقاً أو انتهت صلاحيته.',
                'intent' => 'PENDING_ALREADY_CONSUMED',
            ];
        }

        $cart_url = '';
        if ( $user_id > 0 && class_exists( 'SA_WhatsApp_Magic_Link' ) && SA_WhatsApp_Magic_Link::is_user_eligible( $user_id ) ) {
            $cart_url = self::issue_signed_cart_link( $user_id, $items );
        }

        if ( '' === $cart_url ) {
            // Fallback safe cart URL using WooCommerce ?add-to-cart for single item without auto-login when unlinked
            $first = $items[0];
            $base_cart = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' );
            $cart_url  = add_query_arg( [ 'add-to-cart' => $first['product_id'], 'quantity' => $first['qty'] ], $base_cart );
        }

        $names = [];
        foreach ( $items as $it ) {
            $names[] = '• ' . ( $it['name'] ?: ( 'منتج #' . $it['product_id'] ) ) . ' × ' . $it['qty'];
        }

        $reply = "✅ *تم اعتماد طلبك وتجهيز سلة التسوق بنجاح!*\n\n"
            . implode( "\n", $names )
            . "\n\n🛒 *اضغط هنا لفتح السلة وإتمام الطلب:*\n" . $cart_url;

        return [
            'reply'    => $reply,
            'intent'   => 'CART_APPROVED_READY',
            'cart_url' => $cart_url,
        ];
    }

    /**
     * Handle sensitive Agent Core tools (cart_tool / order_tool) with Permission & Ownership Guards.
     */
    public static function handle_sensitive_tool( $result, array $plan, $request, array $ctx ) {
        if ( null !== $result ) {
            return $result;
        }
        $tool        = (string) ( $plan['tool'] ?? '' );
        $sender      = (string) ( $ctx['sender'] ?? '' );
        $sender_hash = (string) ( $ctx['sender_hash'] ?? '' );
        $is_group    = ! empty( $ctx['is_group'] )
            || false !== strpos( (string) $sender, '@g.us' )
            || ( is_object( $request ) && method_exists( $request, 'get_param' ) && ! empty( $request->get_param( 'is_group' ) ) );

        if ( $is_group ) {
            return [
                'reply'  => 'لحماية خصوصية حسابك، لا يمكن إدارة السلة أو عرض الطلبات في المجموعات. تواصل معي في محادثة خاصة.',
                'intent' => 'GROUP_BLOCKED',
            ];
        }

        $verified_uid = self::resolve_verified_user_id( $request, $sender, $ctx['config'] ?? [] );

        if ( SA_Agent_Core::TOOL_ORDER === $tool ) {
            return self::execute_verified_order_lookup( $verified_uid, (string) ( $plan['search_query'] ?? '' ) );
        }

        if ( SA_Agent_Core::TOOL_CART === $tool ) {
            return self::stage_cart_for_approval( $verified_uid, $sender_hash, $plan, $ctx );
        }

        return $result;
    }

    /**
     * Verify sender phone against WooCommerce customer account cleanly.
     */
    public static function resolve_verified_user_id( $request, $sender, array $config = [] ) {
        $phone = preg_replace( '/[^0-9]/', '', (string) $sender );
        if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
            $p_phone = preg_replace( '/[^0-9]/', '', (string) $request->get_param( 'phone' ) );
            if ( strlen( $p_phone ) >= 9 ) {
                $phone = $p_phone;
            }
        }
        if ( strlen( $phone ) < 9 ) {
            return 0;
        }
        if ( class_exists( 'SA_WhatsApp_Inbox' ) && method_exists( 'SA_WhatsApp_Inbox', 'verify_sender_phone_ownership' ) ) {
            $own = SA_WhatsApp_Inbox::verify_sender_phone_ownership( $request, $phone, $config );
            if ( empty( $own['allowed'] ) ) {
                return 0;
            }
        }
        if ( ! class_exists( 'SA_WhatsApp_Magic_Link' ) ) {
            return 0;
        }
        $uid = SA_WhatsApp_Magic_Link::find_user_by_phone( $phone );
        if ( $uid > 0 && SA_WhatsApp_Magic_Link::is_user_eligible( $uid ) ) {
            return (int) $uid;
        }
        return 0;
    }

    /**
     * Query ONLY orders strictly owned by $verified_uid.
     */
    private static function execute_verified_order_lookup( $verified_uid, $query ) {
        if ( $verified_uid <= 0 ) {
            return [
                'reply' => "🔒 لحماية خصوصية طلباتك، يرجى التحقق أولاً من حسابك.\nأرسل: *اربط حسابي* متبوعاً برقم جوالك المسجل لنعرض لك حالة طلباتك فوراً.",
            ];
        }
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [ 'reply' => 'تعذر الوصول إلى سجل الطلبات حالياً.' ];
        }

        $requested_order_id = 0;
        if ( preg_match( '/#?([0-9]{2,10})/', (string) $query, $m ) ) {
            $requested_order_id = absint( $m[1] );
        }

        if ( $requested_order_id > 0 && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $requested_order_id );
            if ( ! $order || (int) $order->get_customer_id() !== (int) $verified_uid ) {
                return [
                    'reply' => 'لم أجد طلباً بهذا الرقم مرتبطاً بحسابك المسجل على هذا الرقم.',
                ];
            }
            return [ 'reply' => self::format_orders_summary( [ $order ] ) ];
        }

        $orders = (array) wc_get_orders( [
            'customer_id' => $verified_uid,
            'limit'       => 3,
            'orderby'     => 'date',
            'order'       => 'DESC',
            'return'      => 'objects',
        ] );

        if ( empty( $orders ) ) {
            return [
                'reply' => 'لا توجد طلبات مسجلة على حسابك حتى الآن. يمكنك طلب أي منتج وسأجهز لك السلة فوراً!',
            ];
        }

        return [ 'reply' => self::format_orders_summary( $orders ) ];
    }

    /**
     * Stage WooCommerce purchasable item(s) in PENDING_APPROVAL waiting for customer confirmation.
     */
    private static function stage_cart_for_approval( $verified_uid, $sender_hash, array $plan, array $ctx ) {
        if ( ! class_exists( 'SA_Agent_Store' ) || '' === $sender_hash ) {
            return [ 'reply' => 'خدمة تجهيز السلة غير متاحة حالياً.' ];
        }

        $items = self::resolve_target_cart_items( $plan, $ctx );
        if ( empty( $items ) ) {
            return [
                'reply' => 'لتجهيز السلة، يرجى أولاً اختيار أو كتابة اسم المنتج المتوفر الذي ترغب بإضافته.',
            ];
        }

        $summary_lines = [];
        $total_est     = 0.0;
        foreach ( $items as $it ) {
            $total_est += ( (float) $it['price_numeric'] ) * ( (int) $it['qty'] );
            $summary_lines[] = '• *' . $it['name'] . '* — ' . $it['price'] . ' (الكمية: ' . $it['qty'] . ')';
        }

        $summary = "🛒 *هل تؤكد إضافة هذه المنتجات إلى سلتك؟*\n\n"
            . implode( "\n", $summary_lines )
            . "\n\nرد بـ *نعم* للتأكيد أو *إلغاء* للتراجع.";

        SA_Agent_Store::create_pending_action(
            $sender_hash,
            $verified_uid,
            'cart_add',
            [
                'items'         => $items,
                'estimated_sum' => $total_est,
            ],
            $summary,
            600,
            (string) ( $plan['trace_id'] ?? '' )
        );

        return [
            'reply'                => $summary,
            'whatsapp_interactive' => [
                'type'    => 'button',
                'body'    => "🛒 تأكيد الإضافة للسلة:\n" . implode( "\n", $summary_lines ),
                'buttons' => [
                    [ 'id' => 'sa_cart_approve', 'title' => 'نعم، أضف للسلة' ],
                    [ 'id' => 'sa_cart_cancel',  'title' => 'إلغاء' ],
                ],
            ],
        ];
    }

    private static function resolve_target_cart_items( array $plan, array $ctx ) {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return [];
        }
        $candidates = [];
        $last_ids   = array_values( array_filter( array_map( 'absint', array_merge(
            (array) ( $ctx['active_context']['last_product_ids'] ?? [] ),
            (array) ( $ctx['conversation_state']['last_product_ids'] ?? [] )
        ) ) ) );

        $query = trim( (string) ( $plan['search_query'] ?? '' ) );
        // Strip action verbs from query for cleaner catalog matching
        $clean_q = trim( preg_replace( '/(?:أضف|اضف|أضيف|للسلة|للسله|الى السلة|إلى السلة|اريد شراء|أريد شراء|احجز لي|لو سمحت|هذا المنتج)/iu', ' ', $query ) );

        if ( '' !== $clean_q && function_exists( 'wc_get_products' ) ) {
            $found = (array) wc_get_products( [
                'status'       => 'publish',
                'limit'        => 2,
                'return'       => 'objects',
                'stock_status' => 'instock',
                's'            => $clean_q,
            ] );
            foreach ( $found as $p ) {
                $item = self::validate_purchasable_item( $p );
                if ( $item ) {
                    $candidates[] = $item;
                    break;
                }
            }
        }

        if ( empty( $candidates ) && ! empty( $last_ids ) ) {
            $p    = wc_get_product( $last_ids[0] );
            $item = self::validate_purchasable_item( $p );
            if ( $item ) {
                $candidates[] = $item;
            }
        }

        return $candidates;
    }

    private static function validate_purchasable_item( $product ) {
        if ( ! $product || ! is_object( $product ) ) {
            return null;
        }
        if ( 'publish' !== $product->get_status() || ! $product->is_visible() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
            return null;
        }
        $price_num = (float) $product->get_price();
        if ( $price_num <= 0 ) {
            return null;
        }
        return [
            'product_id'    => (int) $product->get_id(),
            'name'          => sanitize_text_field( (string) $product->get_name() ),
            'price'         => wp_strip_all_tags( (string) $product->get_price_html() ),
            'price_numeric' => $price_num,
            'qty'           => 1,
        ];
    }

    private static function sanitize_cart_items( array $items ) {
        $clean = [];
        foreach ( array_slice( $items, 0, 10 ) as $it ) {
            $pid = absint( $it['product_id'] ?? 0 );
            $qty = max( 1, min( 20, absint( $it['qty'] ?? 1 ) ) );
            if ( $pid <= 0 ) {
                continue;
            }
            if ( function_exists( 'wc_get_product' ) ) {
                $valid = self::validate_purchasable_item( wc_get_product( $pid ) );
                if ( ! $valid ) {
                    continue;
                }
                $valid['qty'] = $qty;
                $clean[]      = $valid;
            } else {
                $clean[] = [
                    'product_id' => $pid,
                    'name'       => sanitize_text_field( (string) ( $it['name'] ?? '' ) ),
                    'qty'        => $qty,
                ];
            }
        }
        return $clean;
    }

    public static function issue_signed_cart_link( $user_id, array $items ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || empty( $items ) || ! function_exists( 'update_user_meta' ) ) {
            return '';
        }
        $token  = wp_generate_password( 48, false, false );
        $secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_cart_salt' );
        $hash   = hash_hmac( 'sha256', $token, $secret );

        update_user_meta( $user_id, self::META_CART_HASH, $hash );
        update_user_meta( $user_id, self::META_CART_EXP, time() + self::CART_TOKEN_TTL );
        update_user_meta( $user_id, self::META_CART_ITEMS, wp_json_encode( $items ) );

        $base = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' );
        return add_query_arg( [ 'sa_wa_uid' => $user_id, 'sa_wa_cart' => $token ], $base );
    }

    /**
     * Hydrate verified customer's live WooCommerce session & cart on one-click link arrival.
     */
    public static function handle_cart_activation() {
        if ( empty( $_GET['sa_wa_cart'] ) || empty( $_GET['sa_wa_uid'] ) ) {
            return;
        }
        $user_id = absint( $_GET['sa_wa_uid'] );
        $token   = sanitize_text_field( (string) wp_unslash( $_GET['sa_wa_cart'] ) );
        if ( ! $user_id || '' === $token ) {
            wp_die( 'رابط السلة غير صالح.', 'خطأ', [ 'response' => 400 ] );
        }

        $stored_hash = (string) get_user_meta( $user_id, self::META_CART_HASH, true );
        $expires     = (int) get_user_meta( $user_id, self::META_CART_EXP, true );
        $items_json  = (string) get_user_meta( $user_id, self::META_CART_ITEMS, true );
        $secret      = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_cart_salt' );
        $provided    = hash_hmac( 'sha256', $token, $secret );

        if ( '' === $stored_hash || ! hash_equals( $stored_hash, $provided ) ) {
            wp_die( 'رابط السلة غير صالح أو تم استخدامه مسبقاً.', 'خطأ', [ 'response' => 403 ] );
        }
        if ( $expires < time() ) {
            delete_user_meta( $user_id, self::META_CART_HASH );
            delete_user_meta( $user_id, self::META_CART_EXP );
            delete_user_meta( $user_id, self::META_CART_ITEMS );
            wp_die( 'انتهت صلاحية رابط السلة. اطلب تجهيز السلة من جديد عبر واتساب.', 'انتهت الصلاحية', [ 'response' => 403 ] );
        }
        if ( class_exists( 'SA_WhatsApp_Magic_Link' ) && ! SA_WhatsApp_Magic_Link::is_user_eligible( $user_id ) ) {
            wp_die( 'هذا الحساب غير مؤهل لتفعيل السلة التلقائي.', 'غير مصرح', [ 'response' => 403 ] );
        }

        delete_user_meta( $user_id, self::META_CART_HASH );
        delete_user_meta( $user_id, self::META_CART_EXP );
        delete_user_meta( $user_id, self::META_CART_ITEMS );

        wp_clear_auth_cookie();
        wp_set_current_user( $user_id );
        wp_set_auth_cookie( $user_id, true );

        $items = json_decode( $items_json, true );
        if ( is_array( $items ) && function_exists( 'WC' ) && WC() && WC()->cart ) {
            foreach ( $items as $it ) {
                $pid = absint( $it['product_id'] ?? 0 );
                $qty = max( 1, min( 20, absint( $it['qty'] ?? 1 ) ) );
                if ( $pid > 0 ) {
                    WC()->cart->add_to_cart( $pid, $qty );
                }
            }
            WC()->cart->calculate_totals();
        }

        $redirect = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' );
        wp_safe_redirect( $redirect );
        exit;
    }

    private static function format_orders_summary( array $orders ) {
        $status_labels = [
            'pending'    => 'بانتظار الدفع',
            'processing' => 'قيد التجهيز',
            'on-hold'    => 'معلّق للمراجعة',
            'completed'  => 'مكتمل',
            'cancelled'  => 'ملغي',
            'refunded'   => 'مسترد',
            'failed'     => 'فشل الدفع',
        ];
        $lines = [ '📦 *حالة طلباتك المسجلة:*' ];
        foreach ( $orders as $order ) {
            if ( ! is_object( $order ) ) {
                continue;
            }
            $oid    = method_exists( $order, 'get_order_number' ) ? $order->get_order_number() : $order->get_id();
            $st_key = sanitize_key( (string) $order->get_status() );
            $st_lbl = $status_labels[ $st_key ] ?? $st_key;
            $total  = wp_strip_all_tags( (string) $order->get_formatted_order_total() );
            $count  = method_exists( $order, 'get_item_count' ) ? (int) $order->get_item_count() : 0;
            $lines[] = "• طلب *#{$oid}* — الحالة: *{$st_lbl}*\n  💰 الإجمالي: {$total}" . ( $count > 0 ? " | 🛍️ القطع: {$count}" : '' );
        }
        return implode( "\n\n", $lines );
    }
}
