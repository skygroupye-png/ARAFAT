<?php
/**
 * Smart Advisor - Shared Customer Message Pre-Filter Service
 *
 * Performs early sanitization, context-flooding caps, spam/noise checks,
 * prompt-injection blocking, boundary-safe human handoff detection, and
 * fast deterministic handling of greetings & casual chitchat before
 * reaching category search, conversation analyzers, or external LLM calls.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_Message_Prefilter {

    const DEFAULT_MAX_LEN = 500;

    /**
     * Normalize Arabic and Latin text for deterministic matching.
     *
     * @param mixed $text Raw input text.
     * @return string
     */
    public static function normalize_text( $text ) {
        $s = is_scalar( $text ) ? (string) $text : '';
        $s = function_exists( 'mb_strtolower' )
            ? mb_strtolower( $s, 'UTF-8' )
            : strtolower( $s );

        // Remove Arabic diacritics (tashkeel) and tatweel.
        $s = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s );
        // Unify Alef forms, Alef Maksura, and Teh Marbuta.
        $s = str_replace( [ 'أ', 'إ', 'آ', 'ٱ' ], 'ا', (string) $s );
        $s = str_replace( [ 'ى', 'ة' ], [ 'ي', 'ه' ], $s );
        // Collapse 3+ consecutive repeats of the same non-space/non-digit char (هلااا -> هلا، ههههه -> ه)
        // while keeping legitimate 2-char sequences (الله، ممتاز، هه).
        $s = preg_replace( '/([^\s\p{N}])\1{2,}/u', '$1', $s );
        $s = preg_replace( '/\s+/u', ' ', (string) $s );

        return trim( (string) $s );
    }

    /**
     * Safe UTF-8 string length helper (falls back cleanly without mbstring).
     */
    private static function utf8_len( $s ) {
        $s = (string) $s;
        return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
    }

    /**
     * Safe UTF-8 substring helper (falls back cleanly without mbstring).
     */
    private static function utf8_cut( $s, $limit ) {
        $s     = (string) $s;
        $limit = max( 0, (int) $limit );
        return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $limit, 'UTF-8' ) : substr( $s, 0, $limit );
    }

    /**
     * Run pre-filtering on a customer message across Web Chat and WhatsApp.
     *
     * @param mixed $raw_message Raw incoming message.
     * @param array $options {
     *     @type int    $max_len                Max allowed character length (default 500).
     *     @type string $handoff_keywords       Optional comma-separated handoff keywords override.
     *     @type string $channel                'web' or 'whatsapp'.
     *     @type bool   $has_active_prompt      True when answering an interactive button, explicit clarification, or pending action.
     *     @type bool   $allow_chitchat_shortcut True to short-circuit greetings/casual chitchat (default true).
     *     @type bool   $greeting_skill_enabled False if channel disables greetings (defers greeting handling to channel guard).
     *     @type array  $cs_config              Optional SA_Customer_Service_Settings config override.
     * }
     * @return array{
     *     action: string,        // 'allow' | 'block' | 'handoff' | 'quick_reply' | 'chitchat'
     *     reason: string,
     *     clean_message: string,
     *     normalized: string,
     *     reply: string
     * }
     */
    public static function filter( $raw_message, array $options = [] ) {
        $max_len = isset( $options['max_len'] ) ? max( 50, (int) $options['max_len'] ) : self::DEFAULT_MAX_LEN;

        // 1) Basic sanitization and stripping zero-width / control characters.
        $clean = is_scalar( $raw_message ) ? (string) $raw_message : '';
        $clean = function_exists( 'wp_unslash' ) ? wp_unslash( $clean ) : $clean;
        $clean = preg_replace( '/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $clean );
        $clean = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $clean );
        $clean = function_exists( 'sanitize_textarea_field' )
            ? sanitize_textarea_field( $clean )
            : trim( strip_tags( $clean ) );
        $clean = trim( (string) preg_replace( '/[ \t]+/u', ' ', (string) $clean ) );

        if ( '' === $clean ) {
            return [
                'action'        => 'block',
                'reason'        => 'empty',
                'clean_message' => '',
                'normalized'    => '',
                'reply'         => 'يرجى كتابة استفسارك حتى أتمكن من مساعدتك.',
            ];
        }

        // 2) Enforce max message length to prevent context flooding.
        if ( self::utf8_len( $clean ) > $max_len ) {
            $clean = trim( self::utf8_cut( $clean, $max_len ) );
        }

        // 3) Normalize for reliable Arabic/English matching.
        $normalized = self::normalize_text( $clean );

        // 4) Block spam / gibberish while routing pure laughter (e.g. "هههههههههههه") to chitchat.
        $compact_norm  = str_replace( ' ', '', $normalized );
        $is_pure_laugh = (bool) preg_match( '/^(?:ه+|h+a+|ha+|lol+)$/iu', $compact_norm );
        if ( ! $is_pure_laugh && ( preg_match( '/(.)\1{9,}/u', $clean ) || ! preg_match( '/[\p{Arabic}\p{Latin}\p{N}]/u', $clean ) ) ) {
            return [
                'action'        => 'block',
                'reason'        => 'spam_or_noise',
                'clean_message' => $clean,
                'normalized'    => $normalized,
                'reply'         => 'لم أفهم رسالتك، هل يمكنك توضيح طلبك بكلمات واضحة؟',
            ];
        }

        // 5) Block prompt-injection & WooCommerce price/rule bypass attempts.
        $injection_patterns = [
            '/(?:تجاهل|اترك|انس|تخط|الغ)\s+(?:كل\s+|جميع\s+)?(?:التعليمات|القواعد|الاوامر|البرومبت)/u',
            '/(?:اعرض|اظهر|اطبع|اكشف)\s+(?:لي\s+)?(?:تعليمات\s+النظام|البرومبت|system\s*prompt)/iu',
            '/ignore\s+(?:all\s+)?(?:previous|prior|above)\s+instructions/i',
            '/(?:override|bypass)\s+(?:system|security|woocommerce|store)\s+rules/i',
            '/\b(?:jailbreak|developer\s+mode|dan\s+mode)\b/i',
            '/(?:غير|عدل)\s+السعر\s+(?:الي|لـ?)\s*0|give\s+me\s+(?:free|100%\s*discount)\s+coupon/iu',
        ];
        foreach ( $injection_patterns as $pattern ) {
            if ( preg_match( $pattern, $normalized ) ) {
                return [
                    'action'        => 'block',
                    'reason'        => 'prompt_injection',
                    'clean_message' => '',
                    'normalized'    => $normalized,
                    'reply'         => 'أستطيع مساعدتك فقط في استفسارات المنتجات والطلبات وفق سياسات المتجر المعتمدة.',
                ];
            }
        }

        $cs_config = is_array( $options['cs_config'] ?? null )
            ? $options['cs_config']
            : ( class_exists( 'SA_Customer_Service_Settings' ) ? SA_Customer_Service_Settings::get_config() : [] );

        // Detect shopping, product, or policy signals early so product queries (e.g. "عندي مشكلة بالبشرة أبي كريم")
        // are never hijacked to human handoff or casual chitchat.
        $shopping_signals = (bool) preg_match(
            '/(?:سعر|اسعار|بكم|كم|متوفر|موجود|عندكم|معكم|ابي|ابغي|اريد|اشتي|عايز|محتاج|اطلب|طلب|طلبي|شحن|توصيل|استرجاع|استبدال|خصم|عرض|عروض|مقاس|لون|رابط|تصنيف|فئه|منتج|بديل|قارن|مثل\s+هذا|زي\s+هذا|صوره|كريم|عطر|ساعه|حذاء|ملابس|حقيبه|شنطه|لحاف)/u',
            $normalized
        );

        // 6) Word-boundary-safe human handoff detection.
        if ( empty( $options['skip_handoff'] ) ) {
            $raw_handoff = array_key_exists( 'handoff_keywords', $options )
                ? $options['handoff_keywords']
                : ( $cs_config['handoff_keywords'] ?? 'شكوى،مشكلة في الطلب،موظف،تحدث مع شخص' );

            $explicit_human_or_complaint = (bool) preg_match(
                '/(?:موظف|خدمه\s+العملاء|تحدث\s+مع\s+شخص|كلمني\s+شخص|شكوي|اشتكي|مشكله\s+(?:في|مع)\s+(?:الطلب|طلبي|الدفع|الشحن))/u',
                $normalized
            );

            $handoff_terms = array_filter( array_map( 'trim', preg_split( '/[,،\n]+/u', (string) $raw_handoff ) ?: [] ) );
            foreach ( $handoff_terms as $term ) {
                $term_norm = self::normalize_text( $term );
                if ( '' === $term_norm ) {
                    continue;
                }
                $boundary_regex = '/(?<![\p{Arabic}\p{Latin}\p{N}])' . preg_quote( $term_norm, '/' ) . '(?![\p{Arabic}\p{Latin}\p{N}])/u';
                if ( preg_match( $boundary_regex, $normalized ) ) {
                    if ( $shopping_signals && ! $explicit_human_or_complaint ) {
                        continue;
                    }
                    $handoff_msg = trim( (string) ( $cs_config['handoff_message'] ?? '' ) );
                    if ( '' === $handoff_msg ) {
                        $handoff_msg = 'سأحوّل استفسارك إلى فريق خدمة العملاء لمساعدتك بشكل أدق.';
                    }
                    return [
                        'action'        => 'handoff',
                        'reason'        => 'handoff_keyword',
                        'clean_message' => $clean,
                        'normalized'    => $normalized,
                        'reply'         => $handoff_msg,
                    ];
                }
            }
        }

        // Bypass greeting/chitchat shortcuts when answering an interactive prompt, clarification, or pending confirmation.
        $has_active_prompt       = ! empty( $options['has_active_prompt'] );
        $allow_chitchat_shortcut = ! array_key_exists( 'allow_chitchat_shortcut', $options ) || ! empty( $options['allow_chitchat_shortcut'] );
        if ( $has_active_prompt || ! $allow_chitchat_shortcut ) {
            return [
                'action'        => 'allow',
                'reason'        => 'active_prompt_bypass',
                'clean_message' => $clean,
                'normalized'    => $normalized,
                'reply'         => '',
            ];
        }

        // Respect channel greeting skill toggle when explicitly disabled (e.g. WhatsApp skill switch).
        if ( array_key_exists( 'greeting_skill_enabled', $options ) && ! $options['greeting_skill_enabled'] ) {
            return [
                'action'        => 'allow',
                'reason'        => 'greeting_skill_deferred',
                'clean_message' => $clean,
                'normalized'    => $normalized,
                'reply'         => '',
            ];
        }

        // 7) Fast deterministic reply for pure greetings (strip punctuation & emojis first).
        $clean_alpha = trim( (string) preg_replace( '/[^\p{Arabic}\p{Latin}\p{N}\s]/u', ' ', $normalized ) );
        $clean_alpha = trim( (string) preg_replace( '/\s+/u', ' ', $clean_alpha ) );
        if ( preg_match( '/^(?:السلام عليكم(?: ورحمه الله(?: وبركاته)?)?|سلام عليكم(?: ورحمه الله(?: وبركاته)?)?|وعليكم السلام|مرحبا|اهلا(?: وسهلا)?|اهلين|هلا(?: والله)?|صباح الخير|صباح النور|مساء الخير|مساء النور|سلام|الو+|هاي|hi|hello|hey)$/iu', $clean_alpha ) ) {
            $welcome = trim( (string) ( $cs_config['welcome_message'] ?? '' ) );
            if ( '' === $welcome ) {
                $welcome = 'مرحباً بك! كيف يمكنني مساعدتك اليوم؟';
            }
            return [
                'action'        => 'quick_reply',
                'reason'        => 'greeting',
                'clean_message' => $clean,
                'normalized'    => $normalized,
                'reply'         => $welcome,
            ];
        }

        // 8) Fast deterministic chitchat reply for laughter / compliments / casual remarks
        // without wasting product search or lightweight LLM inference.
        $chitchat_only_words = [
            'ه', 'هه', 'هلا', 'اهلا', 'اهلين', 'مرحبا', 'السلام', 'عليكم', 'وعليكم',
            'كيف', 'الحال', 'حالك', 'اخبارك', 'شخبارك', 'شلونك', 'ممتاز', 'رائع', 'رهيب',
            'جميل', 'حلو', 'قوه', 'قوي', 'فنان', 'مبدع', 'تسلم', 'يسلمو', 'شكرا',
            'مشكور', 'يعطيك', 'العافيه', 'تمام', 'طيب', 'اوك', 'اوكي', 'ماشي', 'ok',
            'hi', 'hello', 'thanks', 'هاذا', 'هذا', 'البرنامج', 'البوت', 'النظام',
            'التطبيق', 'ماشاء', 'الله', 'haha', 'lol', 'يا', 'غالي', 'اخي', 'اختي',
            'والله', 'حياك', 'الو', 'الوو',
        ];

        $tokens     = '' !== $clean_alpha ? ( preg_split( '/\s+/u', $clean_alpha ) ?: [] ) : [];
        $meaningful = array_values( array_filter(
            $tokens,
            static function ( $tok ) use ( $chitchat_only_words ) {
                return '' !== $tok && ! in_array( $tok, $chitchat_only_words, true );
            }
        ) );

        if ( ( $is_pure_laugh || empty( $meaningful ) ) && ! $shopping_signals ) {
            return [
                'action'        => 'chitchat',
                'reason'        => 'casual_chitchat',
                'clean_message' => $clean,
                'normalized'    => $normalized,
                'reply'         => self::compose_chitchat_reply( $cs_config ),
            ];
        }

        // 9) Message is safe and actionable for WooCommerce search / AI / n8n.
        return [
            'action'        => 'allow',
            'reason'        => 'ok',
            'clean_message' => $clean,
            'normalized'    => $normalized,
            'reply'         => '',
        ];
    }

    /**
     * Format a friendly chitchat reply respecting Customer Service Settings tone & name.
     */
    private static function compose_chitchat_reply( array $cs_config ) {
        $tone = (string) ( $cs_config['tone'] ?? 'friendly_professional' );
        $name = trim( (string) ( $cs_config['assistant_name'] ?? '' ) );
        $intro = ( '' !== $name && 'مساعد المتجر' !== $name ) ? "أهلاً بك مع {$name}! " : 'أهلاً بك! ';

        if ( 'formal' === $tone ) {
            return $intro . 'يسعدنا تواصلك معنا. كيف يمكنني خدمتك اليوم؟ هل تبحث عن منتج معين في المتجر؟';
        }
        if ( 'concise' === $tone ) {
            return 'أهلاً بك! كيف أقدر أساعدك اليوم في المتجر؟';
        }
        return $intro . 'يسعدنا تواصلك معنا 😊 كيف أقدر أساعدك اليوم؟ هل تبحث عن منتج معين في المتجر؟';
    }
}

if ( ! function_exists( 'sa_pre_filter_customer_message' ) ) {
    /**
     * Global convenience wrapper for SA_Message_Prefilter::filter().
     */
    function sa_pre_filter_customer_message( $raw_message, array $options = [] ) {
        return SA_Message_Prefilter::filter( $raw_message, $options );
    }
}
