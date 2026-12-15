<?php
/**
 * Smart Advisor - Hybrid Agent Core & Safe Prompt Router (v7.0.0)
 *
 * Central orchestrator that executes AFTER noise filtering & Inbox idempotency:
 *  1) Checks active pending approvals (Permission Guard preparation for Cart/Orders)
 *  2) Applies zero-latency deterministic guards for clear intents (Handoff, Offers, Compare, Cart, Orders, Policy)
 *  3) Uses Core_Gemini (NewAPI -> Ollama -> Gemini) with strict JSON Tool Selection & Safe-Reply rules
 *  4) Falls back deterministically to local Arabic heuristics on LLM failure/circuit-open
 *  5) Records structured audit traces in SA_Agent_Store
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Agent_Core {

    const INTENT_PENDING_CONFIRM  = 'pending_confirm';
    const INTENT_PENDING_REJECT   = 'pending_reject';
    const INTENT_PRODUCT_SEARCH   = 'product_search';
    const INTENT_RECOMMENDATION   = 'recommendation';
    const INTENT_CATEGORY_BROWSE  = 'category_browse';
    const INTENT_MORE_PRODUCTS    = 'more_products';
    const INTENT_COMPARE_PRODUCTS = 'compare_products';
    const INTENT_OFFERS           = 'offers';
    const INTENT_CUSTOMER_SERVICE = 'customer_service';
    const INTENT_HANDOFF          = 'handoff';
    const INTENT_CART_ADD         = 'cart_add';
    const INTENT_ORDER_LOOKUP     = 'order_lookup';
    const INTENT_GREETING         = 'greeting';
    const INTENT_CLARIFY          = 'clarify';

    const TOOL_NONE             = 'none';
    const TOOL_APPROVAL_GUARD   = 'approval_guard';
    const TOOL_SMART_SEARCH     = 'smart_search';
    const TOOL_CATEGORY_PIPELINE = 'category_pipeline';
    const TOOL_COMPARE_PRODUCTS = 'compare_products';
    const TOOL_OFFERS           = 'offers_tool';
    const TOOL_CUSTOMER_SERVICE = 'customer_service_tool';
    const TOOL_CART             = 'cart_tool';
    const TOOL_ORDER            = 'order_tool';

    public static function allowed_intents() {
        return [
            self::INTENT_PENDING_CONFIRM,
            self::INTENT_PENDING_REJECT,
            self::INTENT_PRODUCT_SEARCH,
            self::INTENT_RECOMMENDATION,
            self::INTENT_CATEGORY_BROWSE,
            self::INTENT_MORE_PRODUCTS,
            self::INTENT_COMPARE_PRODUCTS,
            self::INTENT_OFFERS,
            self::INTENT_CUSTOMER_SERVICE,
            self::INTENT_HANDOFF,
            self::INTENT_CART_ADD,
            self::INTENT_ORDER_LOOKUP,
            self::INTENT_GREETING,
            self::INTENT_CLARIFY,
        ];
    }

    public static function allowed_tools() {
        return [
            self::TOOL_NONE,
            self::TOOL_APPROVAL_GUARD,
            self::TOOL_SMART_SEARCH,
            self::TOOL_CATEGORY_PIPELINE,
            self::TOOL_COMPARE_PRODUCTS,
            self::TOOL_OFFERS,
            self::TOOL_CUSTOMER_SERVICE,
            self::TOOL_CART,
            self::TOOL_ORDER,
        ];
    }

    /**
     * Plan a single customer turn using Hybrid Routing (Guards -> Core_Gemini JSON -> Local Fallback).
     *
     * @param array $input
     * @return array
     */
    public static function plan_turn( array $input ) {
        $start_ms    = (int) round( microtime( true ) * 1000 );
        $message     = trim( (string) ( $input['message'] ?? '' ) );
        $interactive_reply_id = sanitize_text_field( (string) ( $input['interactive_reply_id'] ?? '' ) );
        $sender_hash = trim( (string) ( $input['sender_hash'] ?? '' ) );
        $history     = is_array( $input['history'] ?? null ) ? $input['history'] : [];
        $active_ctx  = is_array( $input['active_context'] ?? null ) ? $input['active_context'] : [];
        $known_ctx   = is_array( $input['known_context'] ?? null ) ? $input['known_context'] : [];
        $conv_state  = is_array( $input['conversation_state'] ?? null ) ? $input['conversation_state'] : [];
        $trace_id    = trim( (string) ( $input['trace_id'] ?? '' ) ) ?: self::generate_trace_id();
        $allow_llm   = array_key_exists( 'allow_llm', $input ) ? ! empty( $input['allow_llm'] ) : true;
        $is_group    = ! empty( $input['is_group'] );

        // 1) Active Pending Action Gate (must run before any AI routing)
        if ( '' !== $sender_hash && class_exists( 'SA_Agent_Store' ) ) {
            $pending = SA_Agent_Store::get_active_pending_action( $sender_hash );
            if ( is_array( $pending ) ) {
                $decision = self::detect_pending_decision( $message, $interactive_reply_id );
                if ( '' !== $decision ) {
                    $intent = ( 'approve' === $decision ) ? self::INTENT_PENDING_CONFIRM : self::INTENT_PENDING_REJECT;
                    return self::finalize_plan( [
                        'trace_id'          => $trace_id,
                        'intent'            => $intent,
                        'tool'              => self::TOOL_APPROVAL_GUARD,
                        'requires_approval' => true,
                        'pending_action'    => $pending,
                        'pending_decision'  => $decision,
                        'confidence'        => 1.0,
                        'engine_used'       => 'local_guard',
                        'source'            => 'pending_guard',
                    ], $start_ms );
                }
            }
        }

        $need_profile = self::analyze_need( [
            'message'            => $message,
            'active_context'     => $active_ctx,
            'known_context'      => $known_ctx,
            'conversation_state' => $conv_state,
        ] );

        // 2) Deterministic Fast-Path Rules (zero latency & zero token cost for clear intents)
        $deterministic = self::detect_deterministic_intent( $message, $active_ctx, $known_ctx, $conv_state, $is_group );
        if ( is_array( $deterministic ) ) {
            $deterministic['trace_id']     = $trace_id;
            $deterministic['need_profile'] = $need_profile;
            return self::finalize_plan( $deterministic, $start_ms );
        }

        // 3) Hybrid LLM Router via Core_Gemini (NewAPI -> Ollama -> Gemini)
        if ( $allow_llm && class_exists( 'Core_Gemini' ) ) {
            $system_prompt = self::build_agent_system_prompt( $active_ctx, $known_ctx, $conv_state );
            $llm_messages  = self::build_llm_messages( $history, $message );
            $raw           = Core_Gemini::chat( $llm_messages, $system_prompt );
            $gem_trace     = method_exists( 'Core_Gemini', 'get_last_trace' ) ? Core_Gemini::get_last_trace() : [];

            if ( is_string( $raw ) && ! is_wp_error( $raw ) ) {
                $parsed = self::parse_json_response( $raw );
                if ( is_array( $parsed ) ) {
                    $validated = self::validate_llm_plan( $parsed, $message, $gem_trace, $trace_id, $is_group, $need_profile );
                    if ( is_array( $validated ) ) {
                        return self::finalize_plan( $validated, $start_ms );
                    }
                }
            }

            // LLM failed / circuit open / malformed JSON -> Seamless local fallback
            $fb = self::local_classify_fallback( $message, $active_ctx, $known_ctx, true, $trace_id, $need_profile );
            return self::finalize_plan( $fb, $start_ms );
        }

        // 4) Local-only fallback when LLM router disabled
        $local = self::local_classify_fallback( $message, $active_ctx, $known_ctx, false, $trace_id, $need_profile );
        return self::finalize_plan( $local, $start_ms );
    }

    /**
     * Detect approve/reject confirmation phrases for active pending actions.
     */
    public static function detect_pending_decision( $message, $interactive_reply_id = '' ) {
        $interactive_reply_id = sanitize_key( (string) $interactive_reply_id );
        if ( 'sa_cart_approve' === $interactive_reply_id ) { return 'approve'; }
        if ( in_array( $interactive_reply_id, [ 'sa_cart_cancel', 'sa_cart_reject' ], true ) ) { return 'reject'; }

        $norm = self::normalize_ar( $message );
        $len  = self::utf8_len( $norm );
        if ( '' === $norm || $len > 45 ) {
            return '';
        }

        $approve_words = [
            'نعم', 'ايوه', 'ايوا', 'موافق', 'اكيد', 'اكد', 'تاكيد', 'اعتمد', 'نفذ', 'تم', 'ممتاز',
            'yes', 'ok', 'okay', 'confirm', 'approve', '1',
        ];
        foreach ( $approve_words as $w ) {
            if ( $norm === self::normalize_ar( $w ) ) {
                return 'approve';
            }
        }
        if ( preg_match( '/^(?:نعم|ايوه|ايوا|موافق|اكيد|اكد|اعتمد)\s+(?:موافق|اكد|تاكيد|اعتمد|تم|اضف|نفذ|ارسل|اكمل|الطلب|السله|السلة)$/u', $norm ) ) {
            return 'approve';
        }

        $reject_words = [
            'لا', 'لالا', 'الغاء', 'الغي', 'الغيها', 'تراجع', 'ارفض', 'رفض', 'بلاش', 'ما ابغى', 'ما اريد',
            'no', 'cancel', 'reject', 'stop', '2',
        ];
        foreach ( $reject_words as $w ) {
            if ( $norm === self::normalize_ar( $w ) ) {
                return 'reject';
            }
        }
        return '';
    }

    /**
     * Fast deterministic intent classifier for unambiguous requests.
     */
    private static function detect_deterministic_intent( $message, array $active_ctx, array $known_ctx, array $conv_state, $is_group ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return [
                'intent'      => self::INTENT_CLARIFY,
                'tool'        => self::TOOL_NONE,
                'confidence'  => 1.0,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
                'safe_reply'  => 'أهلاً بك! كيف يمكنني مساعدتك اليوم؟ يمكنك كتابة اسم المنتج أو القسم المطلوب.',
            ];
        }

        // Handoff to human support (MSA + Gulf/Egyptian/Levantine/Yemeni dialects)
        if ( preg_match( '/(?:اريد موظف|ابغى موظف|ابغي موظف|ابي موظف|اشتي موظف|بدي موظف|عايز موظف|اكلم موظف|كلمني موظف|تحويل لموظف|حولني لموظف|موظف خدمه|موظف خدمة|تحدث مع شخص|التحدث مع موظف|خدمه العملاء|خدمة العملاء|دعم بشري|مندوب المبيعات|اريد تقديم شكوى|تقديم شكوى|شكوى)/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_HANDOFF,
                'tool'        => self::TOOL_CUSTOMER_SERVICE,
                'confidence'  => 0.98,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Product comparison (MSA + dialects)
        if ( preg_match( '/(?:قارن|مقارنه|مقارنة|الفرق بين|وش الفرق|ايش الفرق|شو الفرق|ايه الفرق|ما الفرق|ايهما افضل|أيهما أفضل|اي واحد افضل|ايهم افضل|ايش الاحسن|وش الاحسن|compare)/u', $norm ) ) {
            return [
                'intent'       => self::INTENT_COMPARE_PRODUCTS,
                'tool'         => self::TOOL_COMPARE_PRODUCTS,
                'search_query' => $message,
                'confidence'   => 0.95,
                'engine_used'  => 'local_guard',
                'source'       => 'deterministic_rule',
            ];
        }

        // Offers & discounts
        if ( preg_match( '/(?:عروض|خصومات|تخفيضات|التخفيض|الخصم|فيه خصم|عندكم خصم|عرض خاص|sale|discount|offers?)/u', $norm )
            || preg_match( '/(?:^|\s)(?:ال)?عرض(?:\s|[؟?!.,]|$)/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_OFFERS,
                'tool'        => self::TOOL_OFFERS,
                'confidence'  => 0.95,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Sensitive Cart Action (requires customer confirmation & blocked in groups)
        if ( preg_match( '/(?:اضف.{0,18}للسله|اضف.{0,18}للسلة|اضف.{0,18}الى السله|اضف.{0,18}الي السلة|حط.{0,14}في السله|حط.{0,14}في السلة|اعمل سله|اعمل سلة|اريد شراء|اريد طلب|اطلب.{0,12}هذا|احجز لي|سله المشتريات|سلة المشتريات|add to cart)/u', $norm ) ) {
            return [
                'intent'            => self::INTENT_CART_ADD,
                'tool'              => self::TOOL_CART,
                'search_query'      => $message,
                'requires_approval' => true,
                'confidence'        => 0.92,
                'engine_used'       => 'local_guard',
                'source'            => 'deterministic_rule',
                'safe_reply'        => $is_group ? 'لحماية حسابك، لا يمكن إدارة السلة داخل المجموعات. تواصل معي في محادثة خاصة.' : '',
            ];
        }

        // Sensitive Order Tracking (requires verified identity)
        if ( preg_match( '/(?:تتبع طلب|تتبع الطلب|حاله طلبي|حالة طلبي|حاله الطلب|حالة الطلب|وين طلبي|اين طلبي|طلبي رقم|order status|track order)/u', $norm ) ) {
            return [
                'intent'            => self::INTENT_ORDER_LOOKUP,
                'tool'              => self::TOOL_ORDER,
                'search_query'      => $message,
                'requires_approval' => true,
                'confidence'        => 0.94,
                'engine_used'       => 'local_guard',
                'source'            => 'deterministic_rule',
                'safe_reply'        => $is_group ? 'لحماية خصوصيتك، لا يمكن عرض تفاصيل الطلبات في المجموعات. راسلني في محادثة خاصة.' : '',
            ];
        }

        // Short greeting (MSA + Arabic dialects, including compound greetings like "هلا والله صباح النور" or "السلام عليكم ورحمه الله وبركاته")
        $greet_atom = '(?:السلام عليكم ورحمه الله وبركاته|السلام عليكم ورحمه الله|سلام عليكم ورحمه الله وبركاته|سلام عليكم ورحمه الله|السلام عليكم|سلام عليكم|وعليكم السلام|مرحبا بكم|مرحبا|اهلا وسهلا|اهلا|اهلين|مراحب|هلا والله|يا هلا|هلا|حيالله|الله يسعدك|صباح الخير|صباح النور|صبحكم الله بالخير|مساء الخير|مساء النور|مساكم الله بالخير|كيف الحال|كيف حالك|شلونك|ازيك|عامل ايه|الوو+|الوه?|الو|هاي|سلام|hi|hello)';
        if ( self::utf8_len( $norm ) <= 65 && preg_match( '/^' . $greet_atom . '(?:\s+' . $greet_atom . ')?$/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_GREETING,
                'tool'        => self::TOOL_NONE,
                'confidence'  => 0.98,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Customer Service policies (shipping, returns, currency, store address)
        if ( class_exists( 'SA_Customer_Service_Composer' ) && SA_Customer_Service_Composer::is_service_turn( $message ) ) {
            return [
                'intent'      => self::INTENT_CUSTOMER_SERVICE,
                'tool'        => self::TOOL_CUSTOMER_SERVICE,
                'confidence'  => 0.92,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        return null;
    }

    /**
     * Build strict JSON prompt for Hybrid Agent Tool Routing.
     */
    public static function build_agent_system_prompt( array $active_ctx = [], array $known_ctx = [], array $conv_state = [] ) {
        $store_name = function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : 'المتجر';
        $currency   = function_exists( 'get_woocommerce_currency' ) ? trim( (string) get_woocommerce_currency() ) : '';
        $ctx_type   = sanitize_text_field( (string) ( $active_ctx['product_type'] ?? $known_ctx['type'] ?? '' ) );
        $has_last   = ! empty( $active_ctx['last_product_ids'] ) || ! empty( $conv_state['last_product_ids'] );

        $ctx_hint = "اسم المتجر: {$store_name}";
        if ( '' !== $currency ) {
            $ctx_hint .= " | العملة المعتمدة: {$currency}";
        }
        if ( '' !== $ctx_type ) {
            $ctx_hint .= " | سياق التصنيف الحالي: {$ctx_type}";
        }
        if ( $has_last ) {
            $ctx_hint .= " | يوجد منتجات معروضة سابقاً في المحادثة";
        }

        $custom_hint = '';
        if ( class_exists( 'SA_Customer_Service_Settings' ) ) {
            $cs_cfg = SA_Customer_Service_Settings::get_config();
            if ( ! empty( $cs_cfg['enabled'] ) ) {
                $ci = trim( (string) ( $cs_cfg['custom_instructions'] ?? '' ) );
                if ( '' !== $ci ) {
                    $ci_excerpt  = function_exists( 'mb_substr' ) ? mb_substr( $ci, 0, 1200, 'UTF-8' ) : substr( $ci, 0, 1200 );
                    $custom_hint = "\n\nتعليمات المتجر المخصصة (تُطبق على أسلوب safe_reply والردود دون تجاوز قواعد الأمان أو صيغة JSON):\n" . $ci_excerpt;
                }
            }
        }

        return <<<PROMPT
أنت نواة التوجيه الذكي (Agent Core) لمتجر WooCommerce عربي. مهمتك فهم نية العميل واختيار الأداة المناسبة بدقة بدون اختلاق أي معلومات.

سياق المتجر والجلسة:
{$ctx_hint}

الأدوات المتاحة:
- smart_search: البحث عن منتجات في المتجر حسب الاسم أو الحاجة أو المواصفات أو الميزانية.
- category_pipeline: تصفح أقسام/تصنيفات المتجر أو التصفية داخل قسم.
- compare_products: مقارنة المنتجات المعروضة أو منتجات محددة.
- offers_tool: عرض التخفيضات والعروض الحقيقية المتاحة.
- customer_service_tool: سياسات الشحن، التوصيل، الاسترجاع، الفروع، وطرق الدفع أو تحويل لموظف.
- cart_tool: طلب إضافة منتج للسلة أو تجهيز سلة شراء (يتطلب موافقة العميل).
- order_tool: الاستعلام عن حالة طلب مسجل (يتطلب تحققاً من الحساب).
- none: للتحية أو عند حاجة العميل لتوضيح طلبه فقط.

قواعد الأمان الصارمة:
1. لا تخترع أبداً أسعاراً، نسب خصم، روابط منتجات، حالة توفر، أو حالة طلب.
2. إذا اختلط السؤال بين التصفح والبحث عن منتج، وجّه للأداة الأنسب واستخرج search_query موجزاً بالعربية.
3. للعمليات الحساسة (cart_tool / order_tool) اجعل requires_approval = true دائماً.
4. حقل safe_reply يُستخدم فقط للتحية أو طلب التوضيح بلباقة وبالعربية، واتركه فارغاً "" عندما تكون الأداة ستجلب بيانات من المتجر.{$custom_hint}

أعد JSON صحيحاً فقط بدون أي نص خارجه:
{"intent":"product_search|compare_products|offers|customer_service|handoff|cart_add|order_lookup|greeting|clarify","tool":"smart_search|category_pipeline|compare_products|offers_tool|customer_service_tool|cart_tool|order_tool|none","search_query":"","category_hint":"","attributes":{"brand":"","color":"","size":"","gender":"","budget_max":null},"requires_approval":false,"confidence":0.9,"safe_reply":""}
PROMPT;
    }

    private static function build_llm_messages( array $history, $message ) {
        $msgs = [];
        foreach ( array_slice( $history, -6 ) as $h ) {
            if ( ! is_array( $h ) || empty( $h['content'] ) ) {
                continue;
            }
            $role = ( 'assistant' === ( $h['role'] ?? '' ) ) ? 'assistant' : 'user';
            $msgs[] = [ 'role' => $role, 'content' => self::utf8_substr( (string) $h['content'], 0, 300 ) ];
        }
        $msgs[] = [ 'role' => 'user', 'content' => (string) $message ];
        return $msgs;
    }

    /**
     * Validate and sanitize structured JSON output from Core_Gemini.
     */
    private static function validate_llm_plan( array $parsed, $original_message, array $gem_trace, $trace_id, $is_group, array $need_profile = [] ) {
        $intent = sanitize_key( (string) ( $parsed['intent'] ?? '' ) );
        $tool   = sanitize_key( (string) ( $parsed['tool'] ?? '' ) );

        if ( ! in_array( $intent, self::allowed_intents(), true ) || ! in_array( $tool, self::allowed_tools(), true ) ) {
            return null;
        }

        // Enforce mandatory Permission Guard for sensitive operations regardless of LLM output.
        $requires_approval = ! empty( $parsed['requires_approval'] )
            || in_array( $intent, [ self::INTENT_CART_ADD, self::INTENT_ORDER_LOOKUP ], true )
            || in_array( $tool, [ self::TOOL_CART, self::TOOL_ORDER ], true );

        $attrs_raw  = is_array( $parsed['attributes'] ?? null ) ? $parsed['attributes'] : [];
        $need_specs = is_array( $need_profile['specs'] ?? null ) ? $need_profile['specs'] : [];
        // Deterministic constraints from the customer's message are authoritative.
        $attributes = [
            'brand'      => sanitize_text_field( (string) ( ! empty( $need_specs['brand'] ) ? $need_specs['brand'] : ( $attrs_raw['brand'] ?? '' ) ) ),
            'color'      => sanitize_text_field( (string) ( ! empty( $need_specs['color'] ) ? $need_specs['color'] : ( $attrs_raw['color'] ?? '' ) ) ),
            'size'       => sanitize_text_field( (string) ( ! empty( $need_specs['size'] ) ? $need_specs['size'] : ( $attrs_raw['size'] ?? '' ) ) ),
            'gender'     => sanitize_text_field( (string) ( ! empty( $need_specs['gender'] ) ? $need_specs['gender'] : ( $attrs_raw['gender'] ?? '' ) ) ),
            'budget_max' => ( null !== ( $need_profile['budget_max'] ?? null ) && (float) $need_profile['budget_max'] > 0 )
                ? (float) $need_profile['budget_max']
                : ( ( isset( $attrs_raw['budget_max'] ) && is_numeric( $attrs_raw['budget_max'] ) && (float) $attrs_raw['budget_max'] > 0 ) ? (float) $attrs_raw['budget_max'] : null ),
        ];

        $safe_reply = self::sanitize_safe_reply( (string) ( $parsed['safe_reply'] ?? '' ) );
        if ( $is_group && $requires_approval ) {
            $safe_reply = 'لحماية خصوصية حسابك، لا يمكن تنفيذ عمليات السلة أو الطلبات في المجموعات. راسلني في محادثة خاصة.';
        }

        $confidence = isset( $parsed['confidence'] ) && is_numeric( $parsed['confidence'] )
            ? max( 0.0, min( 1.0, (float) $parsed['confidence'] ) )
            : 0.8;

        // Merge LLM hints with deterministic safety need profile (suitability guards are never relaxed by LLM).
        if ( empty( $need_profile ) ) {
            $need_profile = self::analyze_need( [ 'message' => $original_message ] );
        }
        $llm_hint = sanitize_text_field( (string) ( $parsed['category_hint'] ?? '' ) );
        if ( '' !== $llm_hint && empty( $need_profile['category_hint'] ) ) {
            $need_profile['category_hint'] = $llm_hint;
        }
        foreach ( [ 'brand', 'color', 'size', 'gender' ] as $sk ) {
            if ( '' !== $attributes[ $sk ] && empty( $need_profile['specs'][ $sk ] ) ) {
                $need_profile['specs'][ $sk ] = $attributes[ $sk ];
            }
        }
        if ( null !== $attributes['budget_max'] && null === ( $need_profile['budget_max'] ?? null ) ) {
            $need_profile['budget_max'] = $attributes['budget_max'];
        }

        return [
            'trace_id'           => $trace_id,
            'intent'             => $intent,
            'tool'               => $tool,
            'search_query'       => sanitize_text_field( (string) ( $parsed['search_query'] ?? $original_message ) ),
            'category_hint'      => $llm_hint ?: (string) ( $need_profile['category_hint'] ?? '' ),
            'attributes'         => $attributes,
            'need_profile'       => $need_profile,
            'requires_approval'  => $requires_approval,
            'confidence'         => $confidence,
            'engine_used'        => (string) ( $gem_trace['engine'] ?? 'Core_Gemini' ),
            'fallback_triggered' => ! empty( $gem_trace['fallback_triggered'] ),
            'safe_reply'         => $safe_reply,
            'source'             => 'llm_router',
        ];
    }

    /**
     * Local deterministic fallback classifier when Core_Gemini is unavailable or returns invalid JSON.
     */
    public static function local_classify_fallback( $message, array $active_ctx = [], array $known_ctx = [], $fallback_triggered = true, $trace_id = '', array $need_profile = [] ) {
        $norm       = self::normalize_ar( $message );
        $need       = ! empty( $need_profile ) ? $need_profile : self::analyze_need( [
            'message'        => $message,
            'active_context' => $active_ctx,
            'known_context'  => $known_ctx,
        ] );
        $budget_max = $need['budget_max'];
        $keywords   = '' !== (string) ( $need['search_keywords'] ?? '' )
            ? (string) $need['search_keywords']
            : self::extract_search_keywords( $message );

        $has_search_signal = (bool) preg_match(
            '/(?:ابحث|بحث|عندكم|لديكم|متوفر|يوجد|تبيعون|بكم|بكام|كم سعر|سعره|سعر|اريد|ابغي|ابغى|ابي|اشتي|بدي|عايز|عاوز|ودي|احتاج|افضل|رشح|اقترح|تنصحني|تنصحوني|انصحني|ينصح|توصي|توصيه|مناسب|مناسبه|مواصفات|مقاس|لون|ماركه|موديل|بديل|منتج|منتجات|شيء|شي|حاجه|غرض|اغراض|يرتب|ترتيب|ينظم|تنظيم|منظم|تخزين|مطبخ|هدايا|هديه|ساعه|حذاء|صندل|شبشب|كوتشي|عطر|مفروشات|ملابس|شنطه|حقيبه|سماعه|كريم|بشره|بشرتي|دهنيه|جافه|حبوب|بثور|غسول|سيروم|مرطب|واقي|شعر)/u',
            $norm
        );

        if ( ! empty( $need['is_more_request'] ) ) {
            return [
                'trace_id'           => $trace_id ?: self::generate_trace_id(),
                'intent'             => self::INTENT_PRODUCT_SEARCH,
                'tool'               => self::TOOL_SMART_SEARCH,
                'search_query'       => (string) ( $active_ctx['product_type'] ?? $known_ctx['type'] ?? $keywords ),
                'category_hint'      => sanitize_text_field( (string) ( $active_ctx['category_name'] ?? $active_ctx['product_type'] ?? $known_ctx['type'] ?? '' ) ),
                'attributes'         => array_filter( [
                    'budget_max' => $active_ctx['filters']['budget_max'] ?? $budget_max,
                    'gender'     => $need['specs']['gender'] ?? '',
                    'style'      => $need['specs']['style'] ?? '',
                    'color'      => $need['specs']['color'] ?? '',
                    'size'       => $need['specs']['size'] ?? '',
                    'brand'      => $need['specs']['brand'] ?? '',
                ], static function ( $value ) { return null !== $value && '' !== (string) $value; } ),
                'need_profile'       => $need,
                'requires_approval'  => false,
                'confidence'         => 0.9,
                'engine_used'        => 'local_rules',
                'fallback_triggered' => (bool) $fallback_triggered,
                'safe_reply'         => '',
                'source'             => 'local_fallback',
            ];
        }

        // Price inquiry, dialect need, or explicit budget paired with at least one content word signals search
        if ( ! $has_search_signal && ( null !== $budget_max || ! empty( $need['purpose'] ) || ! empty( $need['is_vague_need'] ) ) && ( '' !== $keywords || '' !== (string) $need['category_hint'] ) ) {
            $has_search_signal = true;
        }

        if ( $has_search_signal || ! empty( $active_ctx['product_type'] ) || ! empty( $known_ctx['type'] ) ) {
            $search_query = '' !== $keywords ? $keywords : sanitize_text_field( $message );
            $attrs_out    = [ 'budget_max' => $budget_max ];
            foreach ( [ 'gender', 'style', 'color', 'size', 'brand' ] as $sk ) {
                if ( ! empty( $need['specs'][ $sk ] ) ) {
                    $attrs_out[ $sk ] = $need['specs'][ $sk ];
                }
            }
            return [
                'trace_id'           => $trace_id ?: self::generate_trace_id(),
                'intent'             => self::INTENT_PRODUCT_SEARCH,
                'tool'               => self::TOOL_SMART_SEARCH,
                'search_query'       => $search_query,
                'category_hint'      => sanitize_text_field( (string) ( $need['category_hint'] ?: ( $active_ctx['product_type'] ?? $known_ctx['type'] ?? '' ) ) ),
                'attributes'         => $attrs_out,
                'need_profile'       => $need,
                'requires_approval'  => false,
                'confidence'         => null !== $budget_max ? 0.88 : ( '' !== (string) $need['purpose'] ? 0.86 : 0.78 ),
                'engine_used'        => 'local_rules',
                'fallback_triggered' => (bool) $fallback_triggered,
                'safe_reply'         => '',
                'source'             => 'local_fallback',
            ];
        }

        return [
            'trace_id'           => $trace_id ?: self::generate_trace_id(),
            'intent'             => self::INTENT_CLARIFY,
            'tool'               => self::TOOL_NONE,
            'search_query'       => '',
            'category_hint'      => '',
            'attributes'         => [],
            'need_profile'       => $need,
            'requires_approval'  => false,
            'confidence'         => 0.5,
            'engine_used'        => 'local_rules',
            'fallback_triggered' => (bool) $fallback_triggered,
            'safe_reply'         => 'أهلاً بك! يسعدنا خدمتك 🌸 اكتب لي اسم المنتج أو القسم الذي تبحث عنه (أو اكتب *عروض* لمشاهدة التخفيضات الحالية) وسأساعدك بكل سرور.',
            'source'             => 'local_fallback',
        ];
    }

    /**
     * Intent-First Need & Constraint Analyzer (SA_Agent_Core).
     * Extracts structured intent, product type, purpose/use-case, specs, budget,
     * Arabic/Yemeni dialects, suitability guardrails, and clarifying questions
     * BEFORE running catalog keyword/semantic queries.
     *
     * @param array $input
     * @return array
     */
    public static function analyze_need( array $input ) {
        $raw_message = trim( (string) ( $input['message'] ?? '' ) );
        $active_ctx  = is_array( $input['active_context'] ?? null ) ? $input['active_context'] : [];
        $known_ctx   = is_array( $input['known_context'] ?? null ) ? $input['known_context'] : [];
        $norm        = self::normalize_ar( $raw_message );

        $budget_max      = self::extract_budget_max( $raw_message );
        $search_keywords = self::extract_search_keywords( $raw_message );

        // 1) Dialect signals (especially Yemeni, Gulf, Egyptian, Levantine)
        $dialect_signals = [];
        $dialect_lexicon = [
            'اشتي'           => 'أريد',
            'ابغى'           => 'أريد',
            'ابغي'           => 'أريد',
            'ابي'            => 'أريد',
            'عايز'           => 'أريد',
            'عاوز'           => 'أريد',
            'بدي'            => 'أريد',
            'ودي'            => 'أريد',
            'بحدود'          => 'الحد الأقصى للميزانية',
            'رخيص'           => 'سعر منخفض / اقتصادي',
            'للاستخدام اليومي' => 'استخدام يومي عملي',
        ];
        foreach ( $dialect_lexicon as $d_term => $meaning ) {
            $dn = self::normalize_ar( $d_term );
            if ( '' !== $dn && false !== strpos( $norm, $dn ) ) {
                $dialect_signals[ $d_term ] = $meaning;
            }
        }

        // 2) Continue / More products request
        $is_more_request = (bool) preg_match( '/(?:ارسل المزيد|اعرض المزيد|عرض المزيد|المزيد من|مزيد من|^المزيد$|منتجات اخرى|منتجات اضافيه|خيارات اخرى|خيارات ثانيه|^غيرها$|^غيرهم$|بدائل اخرى|هات غيرها|وريني غيرها|show more|more products)/iu', $norm );

        // 3) Extract gender, specs, skin profile, daily use, sort preference
        $gender = '';
        if ( preg_match( '/(?:^|\s)(?:ال)?(?:رجالي|رجاليه|رجال|للرجال|شبابي|ولادي|mens?)(?:\s|$)/u', $norm ) ) {
            $gender = 'رجالي';
        } elseif ( preg_match( '/(?:^|\s)(?:ال)?(?:نسائي|نسائيه|نساء|للنساء|حريمي|بناتي|سيدات|womens?|ladies)(?:\s|$)/u', $norm ) ) {
            $gender = 'نسائي';
        } elseif ( preg_match( '/(?:^|\s)(?:ال)?(?:اطفال|اطفالي|للاطفال|طفل|طفله|بيبي|kids|children)(?:\s|$)/u', $norm ) ) {
            $gender = 'أطفال';
        }

        $style = '';
        $style_map = [
            'رياضي'     => '/(?:رياضي|رياضيه|سبورت|جري|مشي|sport|running)/u',
            'رسمي'      => '/(?:رسمي|رسميه|كلاسيك|سهره|formal|classic)/u',
            'يومي'      => '/(?:للاستخدام اليومي|استخدام يومي|يومي|يوميه|عملي|عمليه|كاجول|كاجوال|casual|daily)/u',
            'طبي'       => '/(?:طبي|طبيه|مريح|مريحه|ميموري|تقويمي|orthopedic|comfort)/u',
            'فندقي'     => '/(?:فندقي|فندقيه|فاخر|hotel)/u',
            'قطن'       => '/(?:قطن|قطني|قطنيه|cotton)/u',
        ];
        foreach ( $style_map as $canon => $rx ) {
            if ( preg_match( $rx, $norm ) ) {
                $style = $canon;
                break;
            }
        }

        $color = '';
        $color_map = [
            'أسود'  => '/(?:^|\s)(?:اسود|سوداء|black)(?:\s|$)/u',
            'أبيض'  => '/(?:^|\s)(?:ابيض|بيضاء|white)(?:\s|$)/u',
            'بني'   => '/(?:^|\s)(?:بني|بنيه|عسلي|جملي|brown|tan)(?:\s|$)/u',
            'أزرق'  => '/(?:^|\s)(?:ازرق|زرقاء|كحلي|سماوي|blue|navy)(?:\s|$)/u',
            'أحمر'  => '/(?:^|\s)(?:احمر|حمراء|عنابي|red)(?:\s|$)/u',
            'أخضر'  => '/(?:^|\s)(?:اخضر|خضراء|زيتي|green)(?:\s|$)/u',
            'رمادي' => '/(?:^|\s)(?:رمادي|رصاصي|فضي|gray|grey|silver)(?:\s|$)/u',
            'بيج'   => '/(?:^|\s)(?:بيج|سكري|كريمي|beige|cream)(?:\s|$)/u',
            'ذهبي'  => '/(?:^|\s)(?:ذهبي|ذهبيه|gold)(?:\s|$)/u',
            'وردي'  => '/(?:^|\s)(?:وردي|ورديه|زهري|بينك|pink)(?:\s|$)/u',
        ];
        foreach ( $color_map as $canon => $rx ) {
            if ( preg_match( $rx, $norm ) ) {
                $color = $canon;
                break;
            }
        }

        $size = '';
        if ( preg_match( '/(?:مقاس|نمره|قياس|سايز|size)\s*[:\-]?\s*(\d{2})/iu', $norm, $sm ) ) {
            $size = (string) $sm[1];
        } elseif ( preg_match( '/(?:^|\s)(نفرين|نفر|XXL|XL|XS|S|M|L)(?:\s|$)/iu', $norm, $sm ) ) {
            $size = strtoupper( (string) $sm[1] );
        }

        $brand = '';
        $brand_map = [
            'skechers' => '/(?:سكيتشرز|سكيتشرس|سكتشرز|skechers)/u',
            'nike'     => '/(?:نايك|نايكي|nike)/u',
            'adidas'   => '/(?:اديداس|adidas)/u',
            'puma'     => '/(?:بوما|puma)/u',
            'casio'    => '/(?:كاسيو|casio)/u',
            'samsung'  => '/(?:سامسونج|جالكسي|samsung|galaxy)/u',
            'apple'    => '/(?:ايفون|أيفون|ابل|iphone|apple)/u',
        ];
        foreach ( $brand_map as $canon => $rx ) {
            if ( preg_match( $rx, $norm ) ) {
                $brand = $canon;
                break;
            }
        }

        $skin_type = '';
        if ( preg_match( '/(?:بشره\s*دهنيه|بشرتي\s*دهنيه|للبشره\s*الدهنيه|وجهي\s*دهني|دهنيه|oily\s*skin)/u', $norm ) ) {
            $skin_type = 'oily';
        } elseif ( preg_match( '/(?:بشره\s*جافه|بشرتي\s*جافه|للبشره\s*الجافه|جافه|dry\s*skin)/u', $norm ) ) {
            $skin_type = 'dry';
        } elseif ( preg_match( '/(?:بشره\s*حساسه|بشرتي\s*حساسه|حساسه|sensitive\s*skin)/u', $norm ) ) {
            $skin_type = 'sensitive';
        } elseif ( preg_match( '/(?:بشره\s*مختلطه|بشرتي\s*مختلطه|مختلطه|combination\s*skin)/u', $norm ) ) {
            $skin_type = 'combination';
        }

        $skin_concerns = [];
        if ( preg_match( '/(?:حبوب|حب الشباب|بثور|حبه|رؤوس سوداء|مسام|افرازات دهنيه|اثار الحبوب|acne|pimples|blemish)/u', $norm ) ) {
            $skin_concerns[] = 'acne';
        }
        if ( preg_match( '/(?:تصبغات|بقع|تفتيح|اسمرار|نضاره)/u', $norm ) ) {
            $skin_concerns[] = 'pigmentation';
        }
        if ( preg_match( '/(?:جفاف|ترطيب|تقشر)/u', $norm ) ) {
            $skin_concerns[] = 'hydration';
        }

        $daily_use   = (bool) preg_match( '/(?:للاستخدام اليومي|استخدام يومي|لليوم|يومي|يوميه|عملي|عمليه)/u', $norm );
        $budget_tier = preg_match( '/(?:رخيص|ارخص|اقل سعر|اقتصادي|سعر مناسب|ميزانيه محدوده)/u', $norm ) ? 'low' : '';
        $sort_by     = 'relevance';
        if ( preg_match( '/(?:ارخص|الارخص|اقل سعر|رخيص)/u', $norm ) ) {
            $sort_by = 'price_asc';
        } elseif ( preg_match( '/(?:اغلي|اعلي سعر)/u', $norm ) ) {
            $sort_by = 'price_desc';
        } elseif ( preg_match( '/(?:اعلي تقييم|افضل تقييم)/u', $norm ) ) {
            $sort_by = 'rating_desc';
        } elseif ( preg_match( '/(?:احدث|اجدد)/u', $norm ) ) {
            $sort_by = 'newest';
        }

        // 4) Product type, category hint & semantic purpose detection
        $product_type  = '';
        $product_name  = '';
        $category_hint = '';
        $purpose       = '';

        $has_kitchen_word = (bool) preg_match( '/(?:مطبخ|المطبخ|اواني|اطبخ|طهي|طبخ|بهارات|ثلاجه|مواعين|kitchen)/u', $norm );
        $has_org_word     = (bool) preg_match( '/(?:يرتب|رتب|ترتيب|لترتيب|ينظم|نظم|تنظيم|لتنظيم|منظم|منظمات|تخزين|لتخزين|لتوزيع|ارفف|رفوف|رف|ادراج|سله|سلال|حافظات|علب|اغراض|اغراضي|organizer|storage)/u', $norm );
        $is_unknown_name  = (bool) preg_match( '/(?:لا اعرف اسمه|ما اعرف اسمه|مااعرف اسمه|نسيت اسمه|مدري اسمه|وش اسمه|ايش اسمه|ما اعرف نوعه|غير محدد|لا اعلم اسمه)/u', $norm );
        $has_advice_ask   = (bool) preg_match( '/(?:تنصحني|تنصحوني|انصحني|بماذا تنصح|ما تنصحني|وش تنصحني|ايش تنصحني|رشح لي|اقترح لي|وش يناسب|ايش يناسب|ايش الافضل|وش الافضل|مناسب ل)/u', $norm );

        if ( '' !== $skin_type && in_array( 'acne', $skin_concerns, true ) ) {
            $purpose       = 'skincare_oily_acne';
            $product_type  = 'منتجات العناية بالبشرة';
            $category_hint = 'العناية بالبشرة';
        } elseif ( '' !== $skin_type || ! empty( $skin_concerns ) ) {
            $purpose       = 'oily' === $skin_type ? 'skincare_oily' : ( 'dry' === $skin_type ? 'skincare_dry' : 'skincare_general' );
            $product_type  = 'منتجات العناية بالبشرة';
            $category_hint = 'العناية بالبشرة';
        } elseif ( $has_kitchen_word && $has_org_word ) {
            $purpose       = 'kitchen_organization';
            $product_type  = 'منظم مطبخ';
            $category_hint = 'منظمات المطبخ';
        } elseif ( $has_kitchen_word ) {
            $purpose       = $is_unknown_name ? 'kitchen_general' : 'kitchen_use';
            $category_hint = 'المطبخ';
            if ( preg_match( '/(?:قلايه|قلاية)/u', $norm ) ) {
                $product_type = 'قلاية';
            } elseif ( preg_match( '/(?:خلاط|عصاره)/u', $norm ) ) {
                $product_type = 'خلاط';
            } elseif ( preg_match( '/(?:غلايه|كتل)/u', $norm ) ) {
                $product_type = 'غلاية';
            }
        } elseif ( preg_match( '/(?:صندل|صنادل|شحاطه|شحاطات|sandal)/u', $norm ) ) {
            $product_type  = 'صندل';
            $category_hint = ( 'رجالي' === $gender ) ? 'صنادل رجالية' : ( ( 'نسائي' === $gender ) ? 'صنادل نسائية' : 'صنادل' );
            $purpose       = $daily_use ? 'daily_wear' : 'footwear_sandal';
        } elseif ( preg_match( '/(?:شبشب|شباشب|سليبر|زنوبه|slipper)/u', $norm ) ) {
            $product_type  = 'شبشب';
            $category_hint = ( 'رجالي' === $gender ) ? 'أحذية رجالية' : 'أحذية';
            $purpose       = $daily_use ? 'daily_wear' : 'footwear_slipper';
        } elseif ( preg_match( '/(?:كوتشي|سنيكرز|حذاء رياضي|sneaker)/u', $norm ) ) {
            $product_type  = 'حذاء رياضي';
            $category_hint = 'أحذية رياضية';
            $purpose       = 'sport';
        } elseif ( preg_match( '/(?:حذاء|احذيه|جزمه|جزم|شوز|shoes?)/u', $norm ) ) {
            $product_type  = 'حذاء';
            $category_hint = ( 'رجالي' === $gender ) ? 'أحذية رجالية' : ( ( 'نسائي' === $gender ) ? 'أحذية نسائية' : 'أحذية' );
            $purpose       = $daily_use ? 'daily_wear' : '';
        } elseif ( preg_match( '/(?:واقي شمس|صن بلوك|الحمايه من الشمس|sunscreen|sunblock)/u', $norm ) ) {
            $product_type  = 'واقي شمس';
            $category_hint = 'الحماية من الشمس';
            $purpose       = 'sun_protection';
        } elseif ( preg_match( '/(?:عطر|عطور|برفان|عود|مسك|perfume)/u', $norm ) ) {
            $product_type  = 'عطر';
            $category_hint = ( 'رجالي' === $gender ) ? 'عطور رجالية' : ( ( 'نسائي' === $gender ) ? 'عطور نسائية' : 'العطور' );
        } elseif ( preg_match( '/(?:شاحن|شواحن|charger)/u', $norm ) ) {
            $product_type  = 'شاحن';
            $category_hint = 'شواحن';
        } elseif ( preg_match( '/(?:جوال|جوالات|موبايل|هاتف|هواتف|phone|smartphone)/u', $norm ) ) {
            $product_type  = 'جوالات';
            $category_hint = 'جوالات';
        } elseif ( preg_match( '/(?:ساعه|ساعات|watch)/u', $norm ) ) {
            $product_type  = 'ساعة';
            $category_hint = 'الساعات';
        } elseif ( preg_match( '/(?:مخده|مخدات|وساده|وسائد|مخدا)/u', $norm ) ) {
            $product_type  = 'مخدة';
            $category_hint = 'المخدات';
        } elseif ( preg_match( '/(?:لحاف|الحاف|اللحاف|مفرش|بطانيه|شرشف|مفروشات)/u', $norm ) ) {
            $product_type  = 'مفروشات';
            $category_hint = 'المفروشات';
        } elseif ( preg_match( '/(?:هديه|هدايا|تقديم هديه|gift)/u', $norm ) ) {
            $purpose       = 'gift';
            $category_hint = 'هدايا';
        }

        // Preserve context on follow-up if needed
        if ( '' === $category_hint && ! empty( $active_ctx['category_name'] ) && ( $is_more_request || null !== $budget_max || '' !== $style || '' !== $color || '' !== $size ) ) {
            $category_hint = (string) $active_ctx['category_name'];
        }
        if ( '' === $product_type && ! empty( $active_ctx['product_type'] ) && ( $is_more_request || null !== $budget_max || '' !== $style || '' !== $color || '' !== $size ) ) {
            $product_type = (string) $active_ctx['product_type'];
        }

        // 5) Intent Type Classification
        $intent_type = 'product_search';
        if ( $is_more_request ) {
            $intent_type = 'more_products';
        } elseif ( preg_match( '/(?:قارن|مقارنه|الفرق بين|وش الفرق|ايهما افضل|compare)/u', $norm ) ) {
            $intent_type = 'compare';
        } elseif ( preg_match( '/(?:تصفح|ارسل رابط تصنيف|رابط تصنيف|رابط قسم|اقسام|تصنيفات)/u', $norm ) ) {
            $intent_type = 'category_browse';
        } elseif ( $has_advice_ask || '' !== $skin_type || ! empty( $skin_concerns ) || $is_unknown_name ) {
            $intent_type = 'recommendation';
        } elseif ( preg_match( '/^(?:كم سعر|تفاصيل|مواصفات|هل متوفر|هل يوجد فرق|كيف يستخدم)/u', $norm ) ) {
            $intent_type = 'inquiry';
        }

        // 6) Missing Info & Clarifying Question (when truly vague/ambiguous)
        $missing_info        = [];
        $clarifying_question = '';
        $is_vague_need       = false;

        if ( $is_unknown_name || preg_match( '/^(?:و\s*)?(?:اشتي|ابغى|ابي|اريد|احتاج)\s+(?:شيئا|شيء|شي|حاجه|غرض)(?:\s+ل(?:ل)?(?:مطبخ|غرفه|منزل|بيت))?(?:\s+لكن\s+لا\s+اعرف\s+اسمه)?$/u', $norm ) ) {
            $is_vague_need = true;
            $missing_info[] = 'product_type';
            $missing_info[] = 'use_case';
            if ( $has_kitchen_word ) {
                $clarifying_question = 'أبشر! هل تقصدين أداة لترتيب وتنظيم المطبخ (مثل منظم بهارات أو رف تخزين)، أم للطبخ والتحضير، أم للتقديم؟';
            } else {
                $clarifying_question = 'أبشر! هل يمكنك إخباري بالغرض أو الاستخدام المطلوب أو اسم القسم الأقرب لأساعدك بالخيار المناسب؟';
            }
        } elseif ( 'oily' === $skin_type && empty( $skin_concerns ) ) {
            $missing_info[] = 'skin_concern';
            $clarifying_question = 'هل تفضلين غسولاً يومياً لتنظيم الدهون أم مرطباً خفيفاً خالياً من الزيوت أم واقي شمس؟';
        }

        // 7) Suitability & Safety Guardrails
        $suitability_rules = [
            'strict_gender'           => $gender,
            'require_facial_skincare' => ( '' !== $skin_type || ! empty( $skin_concerns ) ),
            'block_hair_body_oils'    => ( 'oily' === $skin_type || in_array( 'acne', $skin_concerns, true ) ),
            'medical_safety_guard'    => ( ! empty( $skin_concerns ) || '' !== $skin_type || (bool) preg_match( '/(?:علاج|التهاب|حساسيه|اكزيما|طفح|جرح|طبي|مرض)/u', $norm ) ),
            'require_kitchen_org'     => ( 'kitchen_organization' === $purpose ),
        ];

        $product_name = ( '' !== $product_type && ! $is_vague_need ) ? $product_type : '';

        return [
            'raw_message'         => $raw_message,
            'normalized_message'  => $norm,
            'intent_type'         => $intent_type,
            'product_name'        => $product_name,
            'product_type'        => $product_type,
            'purpose'             => $purpose,
            'specs'               => [
                'gender'        => $gender,
                'style'         => $style,
                'color'         => $color,
                'size'          => $size,
                'brand'         => $brand,
                'skin_type'     => $skin_type,
                'skin_concerns' => $skin_concerns,
                'daily_use'     => $daily_use,
                'budget_tier'   => $budget_tier,
            ],
            'budget_max'          => $budget_max,
            'sort_by'             => $sort_by,
            'category_hint'       => $category_hint,
            'dialect_signals'     => $dialect_signals,
            'suitability_rules'   => $suitability_rules,
            'search_keywords'     => $search_keywords,
            'is_more_request'     => $is_more_request,
            'is_vague_need'       => $is_vague_need,
            'missing_info'        => $missing_info,
            'clarifying_question' => $clarifying_question,
            'confidence'          => $is_vague_need ? 0.65 : ( '' !== $purpose || '' !== $product_type ? 0.92 : 0.72 ),
        ];
    }

    /**
     * Extract numeric maximum budget constraint from Arabic/English phrases cleanly.
     * Supports Arabic-Indic (٠-٩) & Persian (۰-۹) digits and dialect phrasing.
     *
     * @param string $message
     * @return float|null
     */
    public static function extract_budget_max( $message ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return null;
        }
        // Explicitly support "من 100 الى 300" / "بين 100 و 300"
        if ( preg_match( '/(?:من|بين)\s*(\d+(?:\.\d+)?)\s*(?:الى|الي|حتي|حتى|و|\-)\s*(\d+(?:\.\d+)?)/u', $norm, $rm ) ) {
            $hi = (float) $rm[2];
            if ( $hi > 0 ) {
                return $hi;
            }
        }
        $pattern = '/(?:تحت|اقل من|دون|بحدود|في حدود|علي حدود|على حدود|ميزانيه|ميزانيتي|لا يتجاوز|ما يتجاوز|لا تتجاوز|ما تتجاوز|لا يزيد عن|ما يزيد عن|حد اقصي|بحد اقصي|بحد اقصى|حتي|حتى|بسعر لا يتجاوز|بسعر)\s*[:\-]?\s*(\d+(?:\.\d+)?)/u';
        if ( preg_match( $pattern, $norm, $m ) ) {
            $val = (float) $m[1];
            return $val > 0 ? $val : null;
        }
        return null;
    }

    /**
     * Extract meaningful catalog search keywords from a colloquial Arabic query
     * without stripping semantic meaning (e.g. "يرتب اغراضي في المطبخ" -> retains kitchen/organizer cues).
     *
     * @param string $message
     * @return string
     */
    public static function extract_search_keywords( $message ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return '';
        }
        // Strip budget phrase first so price digits do not pollute product name search
        $clean = preg_replace(
            '/(?:من|بين)\s*\d+(?:\.\d+)?\s*(?:الى|الي|حتي|حتى|و|\-)\s*\d+(?:\.\d+)?|(?:تحت|اقل من|دون|بحدود|في حدود|ميزانيه|ميزانيتي|لا يتجاوز|ما يتجاوز|لا يزيد عن|ما يزيد عن|حد اقصي|بحد اقصي|حتي|حتى|بسعر لا يتجاوز|بسعر)\s*[:\-]?\s*\d+(?:\.\d+)?\s*(?:ريال|ر\.?س|رس|درهم|دولار|جنيه|دينار)?/u',
            ' ',
            $norm
        );
        $stopwords = [
            'ابغي', 'ابغى', 'ابي', 'اشتي', 'بدي', 'عايز', 'عاوز', 'ودي', 'اريد', 'ابحث', 'بحث',
            'عن', 'في', 'من', 'علي', 'على', 'الي', 'إلى', 'مع', 'و', 'او', 'ام', 'هل', 'لي', 'لك',
            'عندكم', 'لديكم', 'متوفر', 'يوجد', 'تبيعون', 'تبيعو', 'ممكن', 'لو', 'سمحت', 'فضلك',
            'بكم', 'بكام', 'كم', 'سعر', 'سعره', 'اسعار', 'شيء', 'شئ', 'شي', 'حاجه', 'غرض', 'اغراض', 'اغراضي',
            'حق', 'حقت', 'حقين', 'بتاع', 'تبع', 'اللي', 'الي', 'عشان', 'علشان', 'لجل', 'لاجل',
            'ريال', 'رس', 'درهم', 'دولار', 'جنيه', 'دينار', 'ممتاز', 'كويس', 'زين', 'حلو',
            'الاصلي', 'اصلي', 'اصليه', 'الاصليه',
        ];
        $soft_when_multi = [ 'جديد', 'الجديد', 'جديده', 'الجديده' ];
        $stop_map = array_flip( $stopwords );
        $tokens   = preg_split( '/\s+/u', trim( (string) $clean ), -1, PREG_SPLIT_NO_EMPTY );
        $kept     = [];
        $count    = count( $tokens );
        foreach ( $tokens as $idx => $tok ) {
            if ( isset( $stop_map[ $tok ] ) ) {
                continue;
            }
            if ( $count > 1 && in_array( $tok, $soft_when_multi, true ) ) {
                continue;
            }
            // Keep short/2-3 digit model numbers (e.g. "16" in "آيفون 16") when alongside product/brand tokens,
            // while still ignoring standalone or decimal currency figures after budget stripping.
            if ( preg_match( '/^\d+(?:\.\d+)?$/', $tok ) ) {
                $is_model_number = ( 1 === preg_match( '/^\d{1,3}$/', $tok ) && ( $idx > 0 || $count > 1 ) );
                if ( ! $is_model_number ) {
                    continue;
                }
            }
            $kept[] = $tok;
        }
        return trim( implode( ' ', $kept ) );
    }

    /**
     * Format side-by-side Arabic comparison for 2..3 real WooCommerce products.
     */
    public static function build_product_comparison_reply( array $products ) {
        $items = array_values( array_filter( array_slice( $products, 0, 3 ), function( $p ) {
            return is_array( $p ) && ! empty( $p['name'] );
        } ) );

        if ( count( $items ) < 2 ) {
            return 'لمقارنة المنتجات، يرجى البحث عن منتجات أو اختيار منتجين على الأقل أولاً.';
        }

        $lines = [ '⚖️ *مقارنة سريعة بين المنتجات المتاحة:*' ];
        foreach ( $items as $idx => $p ) {
            $num     = $idx + 1;
            $name    = sanitize_text_field( (string) $p['name'] );
            $price   = sanitize_text_field( (string) ( $p['price'] ?? 'غير محدد' ) );
            $brand   = sanitize_text_field( (string) ( $p['brand'] ?? '' ) );
            $rating  = isset( $p['average_rating'] ) && (float) $p['average_rating'] > 0 ? number_format( (float) $p['average_rating'], 1 ) . '/5' : '';
            $stock   = array_key_exists( 'in_stock', $p )
                ? ( ! empty( $p['in_stock'] ) ? 'متوفر' : 'غير متوفر' )
                : ( ( ( $p['stock_status'] ?? 'instock' ) !== 'outofstock' ) ? 'متوفر' : 'غير متوفر' );

            $row = "{$num}) *{$name}*\n   💰 السعر: {$price} | 📦 التوفر: {$stock}";
            if ( '' !== $brand ) {
                $row .= " | 🏷️ {$brand}";
            }
            if ( '' !== $rating ) {
                $row .= " | ⭐ {$rating}";
            }
            $lines[] = $row;
        }
        $lines[] = 'أي خيار يناسبك أكثر لأعرض لك تفاصيله أو أجهزه لك؟';

        return implode( "\n\n", $lines );
    }

    /**
     * Strip HTML and hallucinated non-store URLs from AI-generated safe replies.
     */
    public static function sanitize_safe_reply( $text ) {
        $clean = trim( strip_tags( (string) $text ) );
        if ( '' === $clean ) {
            return '';
        }
        $clean = preg_replace( '/\*\*(.+?)\*\*/u', '*$1*', $clean );

        $site_host = '';
        if ( function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ) {
            $site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        }

        // Remove external/hallucinated URLs not belonging to this store.
        $clean = preg_replace_callback( '#https?://[^\s<>()]+#i', function( $m ) use ( $site_host ) {
            $url = $m[0];
            if ( '' === $site_host ) {
                return '';
            }
            $host = function_exists( 'wp_parse_url' ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
            $same = ( $host === $site_host || $host === 'www.' . $site_host || 'www.' . $host === $site_host );
            return $same ? $url : '';
        }, $clean );

        return trim( preg_replace( "/[ \t]{2,}/u", ' ', (string) $clean ) );
    }

    /**
     * Non-blocking audit logging into SA_Agent_Store.
     */
    public static function record_decision_safe( array $plan, array $meta = [] ) {
        if ( ! class_exists( 'SA_Agent_Store' ) ) {
            return 0;
        }
        return SA_Agent_Store::record_decision( [
            'trace_id'           => (string) ( $plan['trace_id'] ?? '' ),
            'provider'           => (string) ( $meta['provider'] ?? 'whatsapp_cloud' ),
            'inbound_message_id' => (string) ( $meta['inbound_message_id'] ?? '' ),
            'sender_hash'        => (string) ( $meta['sender_hash'] ?? '' ),
            'user_id'            => ! empty( $meta['user_id'] ) ? absint( $meta['user_id'] ) : null,
            'intent'             => (string) ( $plan['intent'] ?? '' ),
            'selected_tool'      => (string) ( $plan['tool'] ?? '' ),
            'engine_used'        => (string) ( $plan['engine_used'] ?? 'local_guard' ),
            'fallback_triggered' => ! empty( $plan['fallback_triggered'] ),
            'delivery_mode'      => (string) ( $meta['delivery_mode'] ?? 'auto_api' ),
            'approval_required'  => ! empty( $plan['requires_approval'] ),
            'outcome'            => (string) ( $meta['outcome'] ?? 'SUCCESS' ),
            'latency_ms'         => (int) ( $plan['latency_ms'] ?? 0 ),
            'request_excerpt'    => (string) ( $meta['request_excerpt'] ?? '' ),
            'decision_meta'      => [
                'source'        => (string) ( $plan['source'] ?? '' ),
                'confidence'    => (float) ( $plan['confidence'] ?? 0.0 ),
                'search_query'  => (string) ( $plan['search_query'] ?? '' ),
                'category_hint' => (string) ( $plan['category_hint'] ?? '' ),
                'attributes'    => $plan['attributes'] ?? [],
            ],
        ] );
    }

    private static function finalize_plan( array $plan, $start_ms ) {
        $now_ms = (int) round( microtime( true ) * 1000 );
        return array_merge( [
            'trace_id'           => '',
            'intent'             => self::INTENT_CLARIFY,
            'tool'               => self::TOOL_NONE,
            'search_query'       => '',
            'category_hint'      => '',
            'attributes'         => [],
            'need_profile'       => [],
            'requires_approval'  => false,
            'pending_action'     => null,
            'pending_decision'   => '',
            'confidence'         => 0.8,
            'engine_used'        => 'local_guard',
            'fallback_triggered' => false,
            'safe_reply'         => '',
            'latency_ms'         => max( 0, $now_ms - (int) $start_ms ),
            'source'             => 'deterministic_rule',
        ], $plan );
    }

    public static function parse_json_response( $raw ) {
        $raw  = trim( (string) $raw );
        $data = json_decode( $raw, true );
        if ( is_array( $data ) ) {
            return $data;
        }
        if ( preg_match( '/```(?:json)?\s*(.*?)\s*```/s', $raw, $m ) ) {
            $data = json_decode( trim( $m[1] ), true );
            if ( is_array( $data ) ) {
                return $data;
            }
        }
        $start = strpos( $raw, '{' );
        $end   = strrpos( $raw, '}' );
        if ( false !== $start && false !== $end && $end > $start ) {
            $data = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
            if ( is_array( $data ) ) {
                return $data;
            }
        }
        return null;
    }

    public static function normalize_ar( $text ) {
        $s = trim( strip_tags( (string) $text ) );
        $digits = [
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ];
        $s = strtr( $s, $digits );
        $s = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s );
        $s = str_replace(
            [ 'أ', 'إ', 'آ', 'ٱ', 'ة', 'ى', 'ؤ', 'ئ' ],
            [ 'ا', 'ا', 'ا', 'ا', 'ه', 'ي', 'و', 'ي' ],
            $s
        );
        $s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
        // Preserve numeric thousands separators before punctuation cleanup.
        $s = (string) preg_replace( '/(?<=\d)[,\x{066C}](?=\d)/u', '', $s );
        $s = preg_replace( '/[؟?!.,،؛:"\'()\[\]{}\/\\\\]+/u', ' ', (string) $s );
        $s = (string) preg_replace( '/(?:(?<=^)|(?<=\s))(تبيعون|تبيعو|معاكم|عندكم)(?=[\x{0621}-\x{064A}]{4,})/u', '$1 ', $s );
        return trim( preg_replace( '/\s+/u', ' ', (string) $s ) );
    }

    private static function utf8_len( $str ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $str, 'UTF-8' ) : strlen( (string) $str );
    }

    private static function utf8_substr( $str, $start, $len ) {
        return function_exists( 'mb_substr' ) ? mb_substr( (string) $str, $start, $len, 'UTF-8' ) : substr( (string) $str, $start, $len );
    }

    private static function generate_trace_id() {
        try {
            return 'ag_' . bin2hex( random_bytes( 8 ) );
        } catch ( Exception $e ) {
            return 'ag_' . substr( md5( uniqid( 'sa', true ) ), 0, 16 );
        }
    }
}
