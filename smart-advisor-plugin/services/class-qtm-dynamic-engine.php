<?php
/**
 * Smart Advisor - QTM Dynamic Questions Engine
 *
 * Generates at most ONE focused clarifying question per turn ONLY when:
 *  1. Dynamic questions are enabled & session dynamic limit is not reached
 *  2. The customer expressed a high-impact uncovered need not already answered/declined
 *  3. WooCommerce real stock & attribute pre-check confirms matching in-stock products exist
 *     (blocks hallucinated/unsupported attributes and any medical/therapeutic claims)
 *  4. Fast AI execution finishes strictly within the <= 3s hard ceiling (any timeout/failure
 *     safely cancels/ignores the late result and proceeds to search cleanly)
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Dynamic_Engine {

    const HARD_MAX_TIMEOUT_SECONDS = 3;

    /**
     * Evaluate whether a single grounded dynamic question should be asked this turn.
     *
     * @param array $args {
     *   @type string $message
     *   @type string $type_slug
     *   @type array  $type_def
     *   @type array  $known
     *   @type array  $memory
     *   @type string $session_id
     *   @type array  $wc_context Optional injected products/context for availability verification
     * }
     * @return array|null Structured question payload or null to proceed directly to search.
     */
    public static function evaluate( array $args ) {
        $settings = class_exists( 'SA_QTM_Repository' ) ? SA_QTM_Repository::get_settings() : [];
        if ( empty( $settings['dynamic_questions_enabled'] ) ) {
            return null;
        }

        $max_dyn = (int) ( $settings['max_dynamic_questions_per_session'] ?? 2 );
        $memory  = class_exists( 'SA_QTM_Memory_Layer' )
            ? SA_QTM_Memory_Layer::sanitize_memory( $args['memory'] ?? [] )
            : ( (array) ( $args['memory'] ?? [] ) );

        if ( $max_dyn <= 0 || (int) ( $memory['dynamic_questions_asked'] ?? 0 ) >= $max_dyn ) {
            return null;
        }

        $message   = trim( (string) ( $args['message'] ?? '' ) );
        $type_def  = is_array( $args['type_def'] ?? null ) ? $args['type_def'] : [];
        $known     = is_array( $args['known'] ?? null ) ? $args['known'] : [];
        $type_slug = (string) ( $args['type_slug'] ?? '' );

        if ( '' === $message ) {
            return null;
        }

        // Detect candidate uncovered high-impact signals from customer message.
        $uncovered = self::detect_uncovered_need( $message, $type_def, $known, $memory );
        if ( ! $uncovered ) {
            return null;
        }

        // Enforce strict <= 3s ceiling on dynamic question generation.
        $timeout_sec = max( 1, min( self::HARD_MAX_TIMEOUT_SECONDS, (int) ( $settings['ai_timeout_seconds'] ?? 3 ) ) );
        $conf_min    = max( 0.1, min( 0.99, (float) ( $settings['dynamic_confidence_threshold'] ?? 0.65 ) ) );
        $started_at  = microtime( true );

        $candidate = self::generate_bounded_question( $uncovered, $type_def, $known, $timeout_sec );
        $elapsed   = microtime( true ) - $started_at;

        // Hard time-limit enforcement: ignore late AI responses even if provider ignored socket timeout.
        if ( $elapsed > (float) $timeout_sec || ! is_array( $candidate ) ) {
            return null;
        }

        $confidence = (float) ( $candidate['confidence'] ?? 0.0 );
        if ( $confidence < $conf_min ) {
            return null;
        }

        $q_key      = sanitize_key( str_replace( '-', '_', (string) ( $candidate['question_key'] ?? $uncovered['intent_key'] ) ) );
        $intent_key = sanitize_key( str_replace( '-', '_', (string) ( $candidate['intent_key'] ?? $uncovered['intent_key'] ) ) );
        $ask        = self::enforce_single_question( (string) ( $candidate['ask'] ?? '' ) );

        if ( '' === $q_key || '' === $ask ) {
            return null;
        }

        // Never repeat previously asked, answered, or declined dynamic concepts.
        $asked = (array) ( $memory['asked_dynamic_keys'] ?? [] );
        if ( in_array( $q_key, $asked, true ) || in_array( $intent_key, $asked, true ) ) {
            return null;
        }
        if ( class_exists( 'SA_QTM_Memory_Layer' ) ) {
            if ( SA_QTM_Memory_Layer::is_answered_or_declined( $q_key, $known, $memory )
                || SA_QTM_Memory_Layer::is_answered_or_declined( $intent_key, $known, $memory ) ) {
                return null;
            }
        }

        // CRITICAL SAFETY GATE: Pre-check WooCommerce stock/attributes & medical claims BEFORE asking!
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            $req = [
                'intent_key'   => $intent_key,
                'ask'          => $ask,
                'options'      => (array) ( $candidate['options'] ?? [] ),
                'keywords'     => (array) ( $uncovered['keywords'] ?? [] ),
                'category_ids' => (array) ( $type_def['category_ids'] ?? [] ),
                'filter_by'    => (string) ( $candidate['filter_by'] ?? '' ),
            ];
            $avail = SA_QTM_WooCommerce_Reader::verify_requirement_availability( $req, (array) ( $args['wc_context'] ?? [] ) );
            if ( empty( $avail['can_ask'] ) ) {
                return null;
            }
        }

        // Feed uncovered abstract intent into Phase 8 Continuous Learning (when enabled & loaded).
        if ( class_exists( 'SA_QTM_Learning_Service' ) ) {
            SA_QTM_Learning_Service::record_uncovered_need(
                (int) ( $type_def['_db_id'] ?? 0 ),
                $intent_key,
                [
                    'key'     => $q_key,
                    'ask'     => $ask,
                    'type'    => (string) ( $candidate['input_type'] ?? 'single_select' ),
                    'options' => (array) ( $candidate['options'] ?? [] ),
                ],
                (string) ( $args['session_id'] ?? '' )
            );
        }

        $quick_replies = [];
        foreach ( array_slice( (array) ( $candidate['options'] ?? [] ), 0, 5 ) as $opt ) {
            $label = trim( sanitize_text_field( is_array( $opt ) ? (string) ( $opt['label'] ?? $opt['value'] ?? '' ) : (string) $opt ) );
            $val   = trim( sanitize_text_field( is_array( $opt ) ? (string) ( $opt['value'] ?? $label ) : (string) $opt ) );
            if ( '' !== $val ) {
                $quick_replies[] = [ 'label' => $label, 'value' => $val ];
            }
        }

        return [
            'question_key'    => $q_key,
            'intent_key'      => $intent_key,
            'template_key'    => $type_slug,
            'ask'             => $ask,
            'input_type'      => ! empty( $quick_replies ) ? (string) ( $candidate['input_type'] ?? 'single_select' ) : 'text',
            'quick_replies'   => $quick_replies,
            'allow_free_text' => true,
            'required'        => false,
            'is_dynamic'      => true,
            'confidence'      => $confidence,
            'reason'          => (string) ( $candidate['reason'] ?? 'احتياج مؤثر غير مغطى في القالب' ),
        ];
    }

    /**
     * Identifies high-impact customer needs not already covered by active template questions.
     */
    public static function detect_uncovered_need( $message, array $type_def, array $known, array $memory ) {
        $norm = self::normalize( $message );
        $existing_keys = [];
        foreach ( (array) ( $type_def['critical_questions'] ?? [] ) as $q ) {
            if ( ! empty( $q['key'] ) ) {
                $existing_keys[ sanitize_key( $q['key'] ) ] = true;
            }
        }

        // High-impact domain nuances commonly requested outside static templates.
        $catalog = [
            'acne_marks_finish' => [
                'patterns' => [ 'اثار الحبوب', 'آثار الحبوب', 'حب الشباب', 'تصبغات', 'بقع', 'مسام', 'لمعان' ],
                'keywords' => [ 'مات', 'خفيف', 'خالي من الزيوت', 'لا يسد المسام', 'oil free', 'matte' ],
                'ask'      => 'هل تفضلين تركيبة خفيفة غير دهنية (Oil-Free) لا تسد المسام أم ترطيب مع حماية؟',
                'options'  => [ 'خالي من الزيوت (مات)', 'ترطيب لطيف' ],
            ],
            'fragrance_sensitivity' => [
                'patterns' => [ 'حساسه جدا', 'اكزيما', 'تهيج', 'تحسس', 'بدون عطر', 'عطور' ],
                'keywords' => [ 'خالي من العطور', 'لطيف', 'حساسة', 'fragrance free', 'sensitive' ],
                'ask'      => 'هل تفضلين أن يكون المنتج خالياً من العطور ومناسباً للبشرة شديدة الحساسية؟',
                'options'  => [ 'خالي من العطور', 'لا يهم' ],
            ],
            'water_resistance' => [
                'patterns' => [ 'بحر', 'سباحه', 'سباحة', 'تعرق', 'مقاوم للماء', 'رياضه في الخارج' ],
                'keywords' => [ 'مقاوم للماء', 'water resistant', 'سباحة' ],
                'ask'      => 'هل تحتاجين أن يكون المنتج مقاوماً للماء والتعرق للاستخدام الخارجي أو السباحة؟',
                'options'  => [ 'نعم مقاوم للماء', 'للاستخدام اليومي العادي' ],
            ],
            'gaming_refresh_rate' => [
                'patterns' => [ '120hz', '144hz', 'العاب', 'ألعاب', 'جيمنج', 'gaming', 'فريمات' ],
                'keywords' => [ '120Hz', '144Hz', 'ألعاب', 'gaming', 'OLED' ],
                'ask'      => 'هل الأولوية لديك لمعدل تحديث شاشة مرتفع (120Hz فأعلى) أم عمر البطارية؟',
                'options'  => [ 'معدل تحديث 120Hz+', 'توازن بين الأداء والبطارية' ],
            ],
            'gift_occasion' => [
                'patterns' => [ 'تغليف', 'هديه ل', 'هدية ل', 'عيد ميلاد', 'مناسبه', 'مناسبة', 'تخرج' ],
                'keywords' => [ 'تغليف', 'طقم هدية', 'هدية' ],
                'ask'      => 'هل ترغب في خيارات جاهزة بتغليف هدايا فاخر أم تفضّل اختيار القطعة مباشرة؟',
                'options'  => [ 'طقم هدايا جاهز', 'منتج فردي مميز' ],
            ],
        ];

        $asked = (array) ( $memory['asked_dynamic_keys'] ?? [] );
        foreach ( $catalog as $intent_key => $def ) {
            if ( isset( $existing_keys[ $intent_key ] ) || in_array( $intent_key, $asked, true ) ) {
                continue;
            }
            if ( class_exists( 'SA_QTM_Memory_Layer' ) && SA_QTM_Memory_Layer::is_answered_or_declined( $intent_key, $known, $memory ) ) {
                continue;
            }
            foreach ( $def['patterns'] as $pat ) {
                $np = self::normalize( $pat );
                if ( '' !== $np && false !== mb_strpos( $norm, $np, 0, 'UTF-8' ) ) {
                    return [
                        'intent_key' => $intent_key,
                        'matched'    => $pat,
                        'keywords'   => $def['keywords'],
                        'fallback_q' => [
                            'question_key' => $intent_key,
                            'intent_key'   => $intent_key,
                            'ask'          => $def['ask'],
                            'input_type'   => 'single_select',
                            'options'      => $def['options'],
                            'confidence'   => 0.85,
                            'reason'       => "تم رصد حاجة غير مغطاة ({$pat}) قد تحسّن دقة الترشيح.",
                        ],
                    ];
                }
            }
        }
        return null;
    }

    private static function generate_bounded_question( array $uncovered, array $type_def, array $known, $timeout_sec ) {
        $override = null;
        if ( function_exists( 'apply_filters' ) ) {
            $override = apply_filters( 'sa_qtm_dynamic_question_override', null, $uncovered, $type_def, $known, $timeout_sec );
        }
        if ( is_array( $override ) ) {
            return $override;
        }
        if ( is_string( $override ) ) {
            $decoded = json_decode( $override, true );
            return is_array( $decoded ) ? $decoded : null;
        }

        if ( ! class_exists( 'Core_Gemini' ) ) {
            return $uncovered['fallback_q'] ?? null;
        }

        // Enforce <= 3s HTTP timeout temporarily and always restore via finally.
        $timeout_filter = function() use ( $timeout_sec ) {
            return $timeout_sec;
        };
        if ( function_exists( 'add_filter' ) ) {
            add_filter( 'sa_ai_http_timeout', $timeout_filter, 999 );
        }

        try {
            $sys = "أنت مولد أسئلة توضيحية سريع لمتجر WooCommerce.\n"
                . "أرجع كائن JSON فقط بسؤال واحد قصير ومحدد بدون أي ادعاء طبي أو علاجي.\n"
                . 'الشكل المطلوب: {"question_key":"...","intent_key":"...","ask":"سؤال واحد؟","input_type":"single_select","options":["خيار 1","خيار 2"],"confidence":0.85}';
            $usr = wp_json_encode( [
                'intent_key'   => $uncovered['intent_key'],
                'matched_need' => $uncovered['matched'],
                'known'        => $known,
                'fallback_ask' => $uncovered['fallback_q']['ask'] ?? '',
            ], JSON_UNESCAPED_UNICODE );

            $raw = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => (string) $usr ] ], $sys, false );
            if ( is_wp_error( $raw ) || ! is_string( $raw ) || '' === trim( $raw ) ) {
                // Fast safe fallback ONLY if provider failed BEFORE any stall.
                return null;
            }
            $decoded = self::decode_json( $raw );
            if ( is_array( $decoded ) && ! empty( $decoded['ask'] ) ) {
                return $decoded;
            }
            return null;
        } finally {
            if ( function_exists( 'remove_filter' ) ) {
                remove_filter( 'sa_ai_http_timeout', $timeout_filter, 999 );
            }
        }
    }

    private static function decode_json( $raw ) {
        $raw = trim( (string) $raw );
        if ( preg_match( '/```(?:json)?\s*([\s\S]*?)```/i', $raw, $m ) ) {
            $raw = trim( $m[1] );
        }
        $decoded = json_decode( $raw, true );
        if ( is_array( $decoded ) ) {
            return $decoded;
        }
        $s = strpos( $raw, '{' );
        $e = strrpos( $raw, '}' );
        if ( false !== $s && false !== $e && $e > $s ) {
            $decoded = json_decode( substr( $raw, $s, $e - $s + 1 ), true );
            return is_array( $decoded ) ? $decoded : null;
        }
        return null;
    }

    private static function enforce_single_question( $text ) {
        $text = trim( wp_strip_all_tags( (string) $text ) );
        if ( preg_match( '/^(.+?[؟?])(?:\s|$)/u', $text, $match ) ) {
            return trim( $match[1] );
        }
        $lines = preg_split( '/[\r\n]+/u', $text );
        return trim( (string) ( $lines[0] ?? $text ) );
    }

    private static function normalize( $text ) {
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && method_exists( 'SA_Taxonomy_Tree_Resolver', 'normalize_ar' ) ) {
            return SA_Taxonomy_Tree_Resolver::normalize_ar( $text );
        }
        $t = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
        $t = str_replace( [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ـ' ], [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', '' ], $t );
        $t = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $t );
        return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
    }
}
