<?php
/**
 * Smart Advisor - Category Intent & WooCommerce Category Link Service
 *
 * Classifies customer conversational intents (CATEGORY_BROWSE, CATEGORY_LINK,
 * PRODUCT_SEARCH, PRODUCT_FILTER, PRODUCT_DETAILS, MORE_PRODUCTS, PRODUCT_COMPARE),
 * resolves real WooCommerce parent/child categories using get_terms(),
 * get_term_link(), get_term_by(), and wc_get_products(), composes varied natural
 * Arabic category responses without listing unsolicited products, and maintains
 * leak-free multi-turn search/category context.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Category_Intent_Service {

    const INTENT_CATEGORY_BROWSE = 'CATEGORY_BROWSE';
    const INTENT_CATEGORY_LINK   = 'CATEGORY_LINK';
    const INTENT_PRODUCT_SEARCH  = 'PRODUCT_SEARCH';
    const INTENT_PRODUCT_FILTER  = 'PRODUCT_FILTER';
    const INTENT_PRODUCT_DETAILS = 'PRODUCT_DETAILS';
    const INTENT_MORE_PRODUCTS   = 'MORE_PRODUCTS';
    const INTENT_PRODUCT_COMPARE = 'PRODUCT_COMPARE';

    /**
     * Canonical product types with domain key and Arabic/English synonyms.
     */
    private static function category_definitions() {
        return [
            'حذاء' => [
                'domain'   => 'shoes',
                'label'    => 'الأحذية',
                'keywords' => [ 'حذاء', 'احذية', 'احذيه', 'الأحذية', 'الاحذية', 'جزمة', 'جزمه', 'جزم', 'شوز', 'شوزات', 'كوتشي', 'سنيكرز', 'صندل', 'صنادل', 'شبشب', 'حذا', 'بوت', 'shoes', 'shoe', 'sneakers' ],
            ],
            'عطر' => [
                'domain'   => 'perfumes',
                'label'    => 'العطور',
                'keywords' => [ 'عطر', 'عطور', 'عطورات', 'العطور', 'برفان', 'برفيوم', 'مسك', 'عود', 'رائحة', 'رائحه', 'perfume', 'perfumes', 'fragrance' ],
            ],
            'مستحضرات تجميل' => [
                'domain'   => 'beauty',
                'label'    => 'مستحضرات التجميل والعناية',
                'keywords' => [ 'مستحضرات تجميل', 'مستحضرات التجميل', 'مستحضرات', 'تجميل', 'مكياج', 'ميكاج', 'ميك اب', 'عناية بالبشرة', 'عنايه بالبشره', 'بشرة', 'بشره', 'عناية بالشعر', 'سيروم', 'كريم', 'غسول', 'مرطب', 'واقي شمس', 'cosmetics', 'beauty', 'makeup', 'skincare' ],
            ],
            'أجهزة مطبخ' => [
                'domain'   => 'kitchen',
                'label'    => 'أجهزة ومستلزمات المطبخ',
                'keywords' => [ 'اجهزة مطبخ', 'أجهزة مطبخ', 'اجهزه مطبخ', 'اجهزة المطبخ', 'أجهزة المطبخ', 'ادوات مطبخ', 'أدوات مطبخ', 'مطبخ', 'المطبخ', 'اواني', 'أواني', 'خلاط', 'قلاية', 'قلايه', 'غلاية', 'غلايه', 'فرن', 'مفرمة', 'مفرمه', 'ادوات منزلية', 'أدوات منزلية', 'اجهزة منزلية', 'أجهزة منزلية', 'kitchen', 'appliances' ],
            ],
            'ملابس' => [
                'domain'   => 'fashion',
                'label'    => 'الملابس والأزياء',
                'keywords' => [ 'ملابس', 'الملابس', 'ازياء', 'أزياء', 'فستان', 'فساتين', 'قميص', 'قمصان', 'بنطلون', 'بنطلونات', 'جاكيت', 'عباية', 'عبايه', 'عبايات', 'بلوزة', 'بلوزه', 'بيجامة', 'بيجامه', 'تيشيرت', 'ثوب', 'طقم', 'clothing', 'fashion', 'apparel' ],
            ],
            'لحاف' => [
                'domain'   => 'bedding',
                'label'    => 'المفروشات والألحفة',
                'keywords' => [ 'لحاف', 'الحفة', 'ألحفة', 'لحافات', 'مفروشات', 'المفروشات', 'بطانية', 'بطانيه', 'بطانيات', 'ملاية', 'ملايه', 'ملايات', 'شرشف', 'شراشف', 'سجاد', 'وسادة', 'وساده', 'وسائد', 'مخدة', 'مخده', 'bedding', 'quilt', 'comforter' ],
            ],
            'ساعة' => [
                'domain'   => 'watches',
                'label'    => 'الساعات',
                'keywords' => [ 'ساعة', 'ساعه', 'ساعات', 'الساعات', 'ساعة يد', 'ساعه يد', 'watch', 'watches' ],
            ],
            'حقيبة' => [
                'domain'   => 'bags',
                'label'    => 'الحقائب',
                'keywords' => [ 'حقيبة', 'حقيبه', 'حقائب', 'الحقائب', 'شنطة', 'شنطه', 'شنط', 'bag', 'bags' ],
            ],
            'إلكترونيات' => [
                'domain'   => 'electronics',
                'label'    => 'الإلكترونيات',
                'keywords' => [ 'الكترونيات', 'إلكترونيات', 'جوال', 'جوالات', 'هاتف', 'هواتف', 'لابتوب', 'كمبيوتر', 'سماعة', 'سماعه', 'سماعات', 'شاحن', 'باور بانك', 'electronics' ],
            ],
            'هدايا' => [
                'domain'   => 'gifts',
                'label'    => 'الهدايا',
                'keywords' => [ 'هدية', 'هديه', 'هدايا', 'الهدايا', 'gift', 'gifts' ],
            ],
        ];
    }

    private static function gender_keywords() {
        return [
            'رجالي'   => [ 'رجالي', 'رجاليه', 'رجالية', 'رجال', 'للرجال', 'شبابي', 'ولادي', 'men', 'mens' ],
            'نسائي'   => [ 'نسائي', 'نسائيه', 'نسائية', 'نساء', 'للنساء', 'حريمي', 'بناتي', 'سيدات', 'women', 'womens', 'ladies' ],
            'أطفال'   => [ 'اطفال', 'اطفالي', 'للاطفال', 'أطفال', 'طفل', 'طفله', 'طفلة', 'بيبي', 'رضيع', 'kids', 'children' ],
            'للجنسين' => [ 'للجنسين', 'جنسين', 'unisex' ],
        ];
    }

    private static function style_keywords() {
        return [
            'رياضي'     => [ 'رياضي', 'رياضيه', 'رياضية', 'سبورت', 'جري', 'مشي', 'sport', 'sports', 'running' ],
            'رسمي'      => [ 'رسمي', 'رسميه', 'رسمية', 'كلاسيك', 'سهره', 'سهرة', 'formal', 'classic' ],
            'كاجول'     => [ 'كاجول', 'كاجوال', 'يومي', 'يوميه', 'يومية', 'عملي', 'عمليه', 'casual', 'daily' ],
            'طبي'       => [ 'طبي', 'طبيه', 'طبية', 'مريح', 'مريحه', 'مريحة', 'تقويمي', 'تقويميه', 'فوم', 'ميموري', 'ميموري فوم', 'orthopedic', 'comfort', 'memory foam' ],
            'فندقي'     => [ 'فندقي', 'فندقيه', 'فندقية', 'فاخر', 'فاخره', 'hotel', 'luxury' ],
            'قطن'       => [ 'قطن', 'قطني', 'قطنيه', 'قطنية', 'cotton' ],
            'صيفي'      => [ 'صيفي', 'صيفيه', 'صيفية', 'summer' ],
            'شتوي'      => [ 'شتوي', 'شتويه', 'شتوية', 'winter' ],
            'شرقي'      => [ 'شرقي', 'شرقيه', 'شرقية', 'عود', 'عنبر', 'مسك', 'oriental' ],
            'أوتوماتيك' => [ 'اوتوماتيك', 'أوتوماتيك', 'automatic' ],
            'كوارتز'    => [ 'كوارتز', 'quartz' ],
            'ذكية'      => [ 'ذكيه', 'ذكية', 'سمارت', 'smart' ],
        ];
    }

    private static function color_keywords() {
        return [
            'أسود'  => [ 'اسود', 'أسود', 'سوداء', 'اسوداء', 'black' ],
            'أبيض'  => [ 'ابيض', 'أبيض', 'بيضاء', 'white' ],
            'بني'   => [ 'بني', 'بنيه', 'بنية', 'عسلي', 'جملي', 'brown', 'tan' ],
            'أزرق'  => [ 'ازرق', 'أزرق', 'زرقاء', 'كحلي', 'سماوي', 'blue', 'navy' ],
            'أحمر'  => [ 'احمر', 'أحمر', 'حمراء', 'عنابي', 'نبيتي', 'red', 'burgundy' ],
            'أخضر'  => [ 'اخضر', 'أخضر', 'خضراء', 'زيتي', 'green', 'olive' ],
            'رمادي' => [ 'رمادي', 'رماديه', 'رمادية', 'رصاصي', 'سيلفر', 'فضي', 'gray', 'grey', 'silver' ],
            'بيج'   => [ 'بيج', 'سكري', 'كريمي', 'اوف وايت', 'beige', 'cream' ],
            'ذهبي'  => [ 'ذهبي', 'ذهبيه', 'ذهبية', 'gold' ],
            'وردي'  => [ 'وردي', 'ورديه', 'وردية', 'زهري', 'بينك', 'pink' ],
        ];
    }

    private static function brand_keywords() {
        return [
            'skechers' => [ 'سكيتشرز', 'سكيتشرس', 'سكتشرز', 'skechers', 'sketcher' ],
            'nike'     => [ 'نايك', 'نايكي', 'nike' ],
            'adidas'   => [ 'اديداس', 'أديداس', 'adidas' ],
            'puma'     => [ 'بوما', 'puma' ],
            'casio'    => [ 'كاسيو', 'casio' ],
            'samsung'  => [ 'سامسونج', 'جالكسي', 'samsung', 'galaxy' ],
            'apple'    => [ 'ايفون', 'أيفون', 'ابل', 'iphone', 'apple' ],
        ];
    }

    /**
     * Check whether WooCommerce taxonomy APIs are loaded (supports live WP + test harness).
     */
    public static function is_available() {
        return function_exists( 'get_terms' ) && function_exists( 'get_term_link' );
    }

    public static function empty_context() {
        return [
            'product_type'         => null,
            'gender'               => null,
            'category_id'          => null,
            'category_name'        => null,
            'category_url'         => null,
            'category_image'       => '',
            'parent_category_id'   => null,
            'parent_category_name' => null,
            'category_path'        => null,
            'category_level'       => 0,
            'concept_key'          => null,
            'narrowing_hint'       => null,
            'ambiguous_candidates' => [],
            'clarification_needed' => false,
            'last_reply_hash'      => null,
            'domain'               => null,
            'filters'              => [],
            'shown_product_ids'    => [],
            'last_product_ids'     => [],
            'candidate_product_ids'=> [],
            'last_need_profile'    => null,
            'requested_product'    => null,
            'requested_product_id' => null,
            'product_found'        => null,
            'product_availability' => null,
            'recommendation_reason'=> null,
            'sort_by'              => 'relevance',
            'display_mode'         => 'cards',
            'last_result_mode'     => null,
            'last_intent'          => null,
            'context_updated_at'   => 0,
        ];
    }

    public static function sanitize_context( $ctx ) {
        $empty = self::empty_context();
        if ( ! is_array( $ctx ) ) {
            return $empty;
        }
        $out = $empty;
        foreach ( [
            'product_type', 'gender', 'category_name', 'category_url', 'category_image',
            'parent_category_name', 'category_path', 'concept_key', 'narrowing_hint',
            'last_reply_hash', 'domain', 'last_intent', 'requested_product',
            'product_availability', 'recommendation_reason', 'sort_by', 'display_mode', 'last_result_mode',
        ] as $sk ) {
            if ( isset( $ctx[ $sk ] ) && is_scalar( $ctx[ $sk ] ) ) {
                $val = trim( (string) $ctx[ $sk ] );
                $out[ $sk ] = '' !== $val ? $val : ( 'category_image' === $sk ? '' : null );
            }
        }
        if ( empty( $out['sort_by'] ) || ! in_array( $out['sort_by'], [ 'relevance', 'price_asc', 'price_desc', 'rating_desc', 'sales_desc', 'newest' ], true ) ) {
            $out['sort_by'] = 'relevance';
        }
        if ( empty( $out['display_mode'] ) || ! in_array( $out['display_mode'], [ 'cards', 'compact_list', 'text' ], true ) ) {
            $out['display_mode'] = 'cards';
        }
        if ( array_key_exists( 'product_found', $ctx ) && null !== $ctx['product_found'] ) {
            $out['product_found'] = (bool) $ctx['product_found'];
        }
        foreach ( [ 'category_id', 'parent_category_id', 'requested_product_id' ] as $ik ) {
            if ( isset( $ctx[ $ik ] ) && is_numeric( $ctx[ $ik ] ) && (int) $ctx[ $ik ] > 0 ) {
                $out[ $ik ] = (int) $ctx[ $ik ];
            }
        }
        if ( isset( $ctx['category_level'] ) && is_numeric( $ctx['category_level'] ) ) {
            $out['category_level'] = max( 0, (int) $ctx['category_level'] );
        }
        if ( isset( $ctx['context_updated_at'] ) && is_numeric( $ctx['context_updated_at'] ) ) {
            $out['context_updated_at'] = max( 0, (int) $ctx['context_updated_at'] );
        }
        $out['clarification_needed'] = ! empty( $ctx['clarification_needed'] );
        if ( is_array( $ctx['ambiguous_candidates'] ?? null ) ) {
            $cands = [];
            foreach ( array_slice( $ctx['ambiguous_candidates'], 0, 4 ) as $cand ) {
                if ( is_array( $cand ) && ! empty( $cand['term_id'] ) && ! empty( $cand['name'] ) ) {
                    $cands[] = [
                        'term_id'     => (int) $cand['term_id'],
                        'name'        => (string) $cand['name'],
                        'parent_id'   => (int) ( $cand['parent_id'] ?? 0 ),
                        'parent_name' => (string) ( $cand['parent_name'] ?? '' ),
                        'url'         => (string) ( $cand['url'] ?? '' ),
                        'image'       => (string) ( $cand['image'] ?? '' ),
                        'domain'      => (string) ( $cand['domain'] ?? 'general' ),
                    ];
                }
            }
            $out['ambiguous_candidates'] = $cands;
        }
        if ( is_array( $ctx['filters'] ?? null ) ) {
            foreach ( $ctx['filters'] as $fk => $fv ) {
                if ( is_string( $fk ) && is_scalar( $fv ) && '' !== trim( (string) $fv ) ) {
                    $out['filters'][ $fk ] = is_numeric( $fv ) && in_array( $fk, [ 'budget_max' ], true ) ? (float) $fv : trim( (string) $fv );
                }
            }
        }
        foreach ( [ 'shown_product_ids', 'last_product_ids', 'candidate_product_ids' ] as $lk ) {
            if ( is_array( $ctx[ $lk ] ?? null ) ) {
                $clean_ids = [];
                foreach ( array_slice( $ctx[ $lk ], 0, 60 ) as $id ) {
                    $id = (int) $id;
                    if ( $id > 0 && ! in_array( $id, $clean_ids, true ) ) {
                        $clean_ids[] = $id;
                    }
                }
                $out[ $lk ] = $clean_ids;
            }
        }
        if ( is_array( $ctx['last_need_profile'] ?? null ) ) {
            $np = $ctx['last_need_profile'];
            $clean_np = [
                'intent_type'     => isset( $np['intent_type'] ) && is_scalar( $np['intent_type'] ) ? trim( (string) $np['intent_type'] ) : 'product_search',
                'product_name'    => isset( $np['product_name'] ) && is_scalar( $np['product_name'] ) ? trim( (string) $np['product_name'] ) : '',
                'product_type'    => isset( $np['product_type'] ) && is_scalar( $np['product_type'] ) ? trim( (string) $np['product_type'] ) : '',
                'purpose'         => isset( $np['purpose'] ) && is_scalar( $np['purpose'] ) ? trim( (string) $np['purpose'] ) : '',
                'budget_max'      => ( isset( $np['budget_max'] ) && is_numeric( $np['budget_max'] ) && (float) $np['budget_max'] > 0 ) ? (float) $np['budget_max'] : null,
                'sort_by'         => isset( $np['sort_by'] ) && is_scalar( $np['sort_by'] ) ? trim( (string) $np['sort_by'] ) : 'relevance',
                'category_hint'   => isset( $np['category_hint'] ) && is_scalar( $np['category_hint'] ) ? trim( (string) $np['category_hint'] ) : '',
                'search_keywords' => isset( $np['search_keywords'] ) && is_scalar( $np['search_keywords'] ) ? trim( (string) $np['search_keywords'] ) : '',
                'raw_message'     => isset( $np['raw_message'] ) && is_scalar( $np['raw_message'] ) ? trim( (string) $np['raw_message'] ) : '',
                'is_vague_need'   => ! empty( $np['is_vague_need'] ),
                'clarifying_question' => isset( $np['clarifying_question'] ) && is_scalar( $np['clarifying_question'] ) ? trim( (string) $np['clarifying_question'] ) : '',
                'specs'           => [],
                'suitability_rules' => [],
            ];
            if ( is_array( $np['specs'] ?? null ) ) {
                foreach ( $np['specs'] as $sk => $sv ) {
                    if ( is_string( $sk ) ) {
                        if ( is_array( $sv ) ) {
                            $clean_np['specs'][ $sk ] = array_values( array_filter( array_map( 'strval', $sv ) ) );
                        } elseif ( is_scalar( $sv ) ) {
                            $clean_np['specs'][ $sk ] = is_bool( $sv ) ? $sv : trim( (string) $sv );
                        }
                    }
                }
            }
            if ( is_array( $np['suitability_rules'] ?? null ) ) {
                foreach ( $np['suitability_rules'] as $rk => $rv ) {
                    if ( is_string( $rk ) ) {
                        if ( is_array( $rv ) ) {
                            $clean_np['suitability_rules'][ $rk ] = array_values( array_filter( array_map( 'strval', $rv ) ) );
                        } elseif ( is_scalar( $rv ) ) {
                            $clean_np['suitability_rules'][ $rk ] = is_bool( $rv ) ? $rv : trim( (string) $rv );
                        }
                    }
                }
            }
            $out['last_need_profile'] = $clean_np;
        }
        return $out;
    }

    /**
     * Normalize Arabic/English text for robust matching (strips tashkeel, tatweel, normalizes alef/teh/yeh).
     */
    public static function normalize_ar( $text ) {
        $text = (string) $text;
        $digits = [
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ];
        $text = strtr( $text, $digits );
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $text = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $text );
        $text = str_replace(
            [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ؤ', 'ئ', 'ـ' ],
            [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', 'و', 'ي', '' ],
            $text
        );
        $text = preg_replace( '/[؟?!.,،؛:"\'()\[\]{}🔗👟😊🌹✨💄🏠👗🛏️⌚👜📱🧴]+/u', ' ', $text );
        $text = (string) preg_replace( '/(?:(?<=^)|(?<=\s))(تبيعون|تبيعو|معاكم|عندكم)(?=[\x{0621}-\x{064A}]{4,})/u', '$1 ', $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    /**
     * Handle an inbound message cleanly when it falls into category/product intent domain.
     *
     * Returns null when the turn should be delegated to the existing general analyzer
     * (e.g. pure greetings, chitchat, bridal/kitchen cart commands, general Q&A).
     *
     * @param string $message
     * @param array  $active_context
     * @param array  $config WhatsApp settings config
     * @return array|null
     */
    public static function process_turn( $message, $active_context = [], $config = [] ) {
        if ( ! self::is_available() ) {
            return null;
        }
        self::ensure_tree_resolver_loaded();
        $has_batch = class_exists( 'SA_Taxonomy_Tree_Resolver' ) && method_exists( 'SA_Taxonomy_Tree_Resolver', 'begin_avail_batch' );
        if ( $has_batch ) {
            SA_Taxonomy_Tree_Resolver::begin_avail_batch();
        }
        try {
            return self::process_turn_inner( $message, $active_context, $config );
        } finally {
            if ( $has_batch ) {
                SA_Taxonomy_Tree_Resolver::end_avail_batch();
            }
        }
    }

    private static function process_turn_inner( $message, $active_context = [], $config = [] ) {
        $ctx = self::sanitize_context( $active_context );
        // Isolate & expire stale session context according to configured memory TTL.
        $ttl_minutes = ! empty( $config['memory_minutes'] ) ? max( 1, (int) $config['memory_minutes'] ) : 30;
        if ( ! empty( $ctx['context_updated_at'] ) && ( time() - (int) $ctx['context_updated_at'] ) > ( $ttl_minutes * 60 ) ) {
            $ctx = self::empty_context();
        }
        $raw_message = trim( (string) $message );
        $norm = self::normalize_ar( $raw_message );
        if ( '' === $norm ) {
            return null;
        }

        // Strip WhatsApp call log prefix and Meta Click-to-WhatsApp ad boilerplate before any signal or context extraction.
        $cleaned_raw = trim( (string) preg_replace(
            '/(?:🔗?\s*مكالمة\s+(?:فيديو|صوتية)\s+عبر\s+واتساب\s*(?:\|\s*)?(?:https?:\/\/call\.whatsapp\.com\/\S+)?\s*(?:\|\s*)?|¡?hola!?\s*quiero\s+m[aá]s\s+informaci[oó]n|hello!?\s*i\s*want\s*more\s*info|مرحب[ااً]!?[.,،؛]*\s*(?:هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)|هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)/iu',
            ' ',
            $raw_message
        ) );
        // Strip leading greeting prefix ONLY when real shopping/inquiry text follows it (preserve standalone greetings for defer_to_legacy_flow).
        $without_lead_greet = trim( (string) preg_replace(
            '/^(?:السلام\s+عليكم(?:\s+ورحمة\s+الله(?:\s+وبركاته)?)?|سلام\s+عليكم(?:\s+ورحمة\s+الله(?:\s+وبركاته)?)?|مرحب[ااً]|أهلاً(?:\s+وسهلاً)?|اهلا(?:\s+وسهلا)?|هلا(?:\s+والله)?|صباح\s+الخير|مساء\s+الخير|ألو+|الوو+|ألوه|متجر\s+أفتح\s+يا\s+سمسم|متجر\s+افتح\s+يا\s+سمسم|يا\s*غالي)[\s,!،؟?\n]+(?=\S)/iu',
            '',
            $cleaned_raw
        ) );
        if ( '' !== $without_lead_greet && '' !== $cleaned_raw && $without_lead_greet !== $cleaned_raw ) {
            // Only adopt stripped text if there is substantive content left; otherwise keep greeting intact.
            if ( self::str_len( self::normalize_ar( $without_lead_greet ) ) >= 2 ) {
                $cleaned_raw = $without_lead_greet;
            }
        }
        $cleaned_raw = trim( (string) preg_replace( '/\s+/u', ' ', $cleaned_raw ) );
        $raw_message = $cleaned_raw;
        $norm = self::normalize_ar( $raw_message );
        if ( '' === $norm || ! preg_match( '/[\p{L}\p{N}]/u', $norm ) ) {
            return null;
        }

        // Let specialized non-category flows (greetings, offers, cart plans, bridal kit, currency, CS) run normally.
        if ( self::should_defer_to_legacy_flow( $raw_message, $norm ) ) {
            return null;
        }

        // 1) Explicit CATEGORY_LINK request (highest priority — even right after a product list!).
        if ( self::is_explicit_category_link_request( $norm ) ) {
            return self::handle_category_link_turn( $raw_message, $norm, $ctx );
        }

        // 2) PRODUCT_COMPARE
        if ( self::is_compare_request( $norm ) ) {
            return self::handle_compare_turn( $ctx );
        }

        // 3) MORE_PRODUCTS
        if ( self::is_more_products_request( $norm ) ) {
            return self::handle_more_products_turn( $ctx, $config );
        }

        // 4) PRODUCT_DETAILS
        if ( self::is_product_details_request( $norm, $ctx ) ) {
            return self::handle_product_details_turn( $raw_message, $norm, $ctx );
        }

        // 4.2) Saved-results follow-up sorting / display switching ("أرخص واحد", "الأعلى تقييماً", "الأكثر مبيعاً", "وريني المشابه", "اعرضه كقائمة")
        // Operates strictly on saved session candidate/shown IDs with LIVE WC price/stock re-hydration and ZERO exclude_ids stripping!
        if ( self::has_active_results_for_followup( $ctx ) ) {
            $followup = self::detect_saved_results_followup( $norm );
            if ( null !== $followup ) {
                return self::handle_saved_results_followup_turn( $followup, $ctx, $config );
            }
        }

        // 4.3) Generic product-browse phrasing without a category/product ("اعرض المنتجات", "معكم منتجات مقاربة")
        if ( preg_match( '/^(?:و\s*)?(?:اعرض|عرض|ارسل|وريني|معكم|عندكم|هل\s+يوجد|ايش|وش)\s+(?:ال)?منتجات(?:\s+(?:مقاربه|قريبه|مشابهه|جديده|متوفره))?(?:\s+عندكم)?$/u', $norm ) ) {
            $clarify_ctx = $ctx;
            $clarify_ctx['clarification_needed'] = true;
            $clarify_ctx['last_intent'] = self::INTENT_CATEGORY_BROWSE;
            return self::make_result(
                self::INTENT_CATEGORY_BROWSE,
                'بكل سرور! ما القسم أو نوع المنتجات التي تبحث عنها تحديداً (مثل: عطور، أحذية، مستلزمات عناية، أدوات منزلية) لأرسل لك الخيارات المتاحة؟',
                $clarify_ctx,
                false,
                [],
                [ 'clarification_needed' => true ]
            );
        }

        // 4.5) Follow-up selection after an ambiguous multi-category clarification prompt
        if ( ! empty( $ctx['ambiguous_candidates'] ) ) {
            $picked_candidate = self::match_ambiguous_candidate( $norm, $ctx['ambiguous_candidates'] );
            if ( null !== $picked_candidate ) {
                $next_ctx = self::apply_term_to_context( self::empty_context(), $picked_candidate );
                $next_ctx['product_type']   = $picked_candidate['name'];
                $next_ctx['domain']         = $picked_candidate['domain'] ?: 'general';
                $next_ctx['filters']        = self::extract_filters( $raw_message, $norm );
                $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'];

                if ( ! empty( $next_ctx['filters'] ) && empty( $picked_candidate['child_categories'] ) ) {
                    return self::execute_product_search_turn( self::INTENT_PRODUCT_SEARCH, $raw_message, $next_ctx, $config, true );
                }
                return self::build_category_browse_result( self::INTENT_CATEGORY_BROWSE, $next_ctx );
            }
        }

        // Extract category, gender, and product-level filters using hierarchical taxonomy resolution.
        $extracted = self::extract_signals( $raw_message, $norm, $ctx );

        // 4.8) Ambiguous competing sub-categories -> ask 1 clarifying question using real store options only
        if ( 'ambiguous' === ( $extracted['resolution_status'] ?? '' ) && count( $extracted['candidates'] ?? [] ) >= 2 ) {
            return self::build_ambiguous_category_result( $extracted['candidates'], $ctx );
        }

        // 4.9) Intent-First Hybrid Search Layer (SA_Agent_Core::analyze_need + SA_Unified_Product_Search)
        self::ensure_agent_core_loaded();
        self::ensure_unified_search_loaded();
        if ( class_exists( 'SA_Agent_Core' ) && class_exists( 'SA_Unified_Product_Search' ) ) {
            $need_profile = SA_Agent_Core::analyze_need( [
                'message'        => $raw_message,
                'active_context' => $ctx,
            ] );
            if ( SA_Unified_Product_Search::should_handle_turn( $need_profile, $extracted, $ctx ) ) {
                $pre_spec = self::extract_specific_product_request( $raw_message, $norm, $extracted, empty( $extracted['resolved_term'] ) );
                // Keep named-product requests on the strict product-match
                // path. The unified broad search is appropriate for needs and
                // recommendations, but can re-introduce description-only items.
                $is_bare_specific = ! empty( $pre_spec['tokens'] );
                if ( ! $is_bare_specific ) {
                    $unified_res = SA_Unified_Product_Search::search( $need_profile, $ctx, $config );
                    if ( is_array( $unified_res ) && ! empty( $unified_res['handled'] ) ) {
                        return $unified_res;
                    }
                }
            }
        }

        // 5) Category mentioned in message -> distinguish SPECIFIC_PRODUCT vs PRODUCT_SEARCH vs CATEGORY_BROWSE (supporting parent -> sub-category narrowing).
        if ( null !== $extracted['product_type'] || null !== $extracted['resolved_term'] ) {
            $new_type   = $extracted['product_type'] ?: ( $extracted['resolved_term']['name'] ?? null );
            $new_gender = $extracted['gender'];
            $term       = $extracted['resolved_term'];

            $new_cat_id   = isset( $term['term_id'] ) ? (int) $term['term_id'] : null;
            $prev_cat_id  = isset( $ctx['category_id'] ) ? (int) $ctx['category_id'] : null;
            $new_domain   = $extracted['domain'] ?: ( $term['domain'] ?? 'general' );
            $prev_domain  = $ctx['domain'] ?? null;

            $same_cat = ( null !== $prev_cat_id && null !== $new_cat_id && $prev_cat_id === $new_cat_id );
            $is_narrowing = false;
            if ( null !== $prev_cat_id && null !== $new_cat_id && $prev_cat_id !== $new_cat_id ) {
                // Moving from parent -> child ("مفروشات" -> "مخدات") or sibling refinement within same domain
                if ( (int) ( $term['parent_id'] ?? 0 ) === $prev_cat_id || ( null !== $prev_domain && $prev_domain === $new_domain ) ) {
                    $is_narrowing = true;
                }
            }

            $same_type = ( null !== $ctx['product_type'] && null !== $new_type && self::normalize_ar( $ctx['product_type'] ) === self::normalize_ar( $new_type ) );
            $is_switch = ! $same_type && ! $same_cat && ! $is_narrowing;

            // Changing gender (e.g. رجالي -> نسائي) switches product set cleanly.
            if ( null !== $ctx['gender'] && null !== $new_gender && $ctx['gender'] !== $new_gender ) {
                $is_switch = true;
            }

            $next_ctx = $is_switch ? self::empty_context() : $ctx;
            $next_ctx['ambiguous_candidates'] = [];
            $next_ctx['clarification_needed'] = false;
            $next_ctx['last_reply_hash']      = $ctx['last_reply_hash'];
            $next_ctx['product_type']         = $new_type;
            $next_ctx['gender']               = $new_gender ?: ( $is_switch ? null : $ctx['gender'] );

            if ( ! $is_switch && null === $new_gender && null !== $next_ctx['gender'] ) {
                $preserved_term = self::resolve_category( $new_type, $next_ctx['gender'], $norm, $ctx );
                if ( null !== $preserved_term ) {
                    $term = $preserved_term;
                }
            }

            $next_ctx = self::apply_term_to_context( $next_ctx, $term );
            $next_ctx['domain']         = $new_domain;
            $next_ctx['concept_key']    = $extracted['concept_key'] ?? null;
            $next_ctx['narrowing_hint'] = $extracted['narrowing_hint'] ?? null;

            if ( $is_switch || $is_narrowing ) {
                $next_ctx['filters']               = $is_narrowing
                    ? array_merge( array_diff_key( $ctx['filters'], [ 'style' => true ] ), $extracted['filters'] )
                    : $extracted['filters'];
                $next_ctx['shown_product_ids']     = [];
                $next_ctx['last_product_ids']      = [];
                $next_ctx['candidate_product_ids'] = [];
            } else {
                $next_ctx['filters']               = array_merge( $ctx['filters'], $extracted['filters'] );
                $next_ctx['shown_product_ids']     = [];
            }

            $is_synonym_or_parent_product_fallback = ! empty( $extracted['matched_via_synonym'] )
                || ( ! empty( $extracted['fallback_to_parent'] ) && ! empty( $extracted['prefer_products_on_parent_fallback'] ) );

            $specific_req = self::extract_specific_product_request( $raw_message, $norm, $extracted, null === $term );
            if ( ! empty( $specific_req['tokens'] ) ) {
                $spec_matches = self::find_specific_product_matches(
                    $specific_req['tokens'],
                    $specific_req['requested_name'],
                    $term,
                    $next_ctx['gender'],
                    $specific_req
                );
                if ( ! empty( $spec_matches['in_stock'] ) ) {
                    return self::build_specific_product_found_result(
                        $spec_matches['in_stock'][0],
                        $specific_req['requested_name'],
                        $term,
                        $next_ctx,
                        $ctx
                    );
                }
                $oob_id  = (int) ( $spec_matches['oob_id'] ?? 0 );
                $oob_obj = ! empty( $spec_matches['oob'][0] ) ? $spec_matches['oob'][0] : null;
                if ( $oob_id > 0 && is_array( $oob_obj ) && empty( $next_ctx['category_url'] ) && ! empty( $oob_obj['category_ids'] ) && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                    $inferred_oob_term = SA_Taxonomy_Tree_Resolver::infer_best_category_for_product_ids( $oob_obj['category_ids'], $next_ctx['gender'] );
                    if ( null !== $inferred_oob_term ) {
                        $term = $inferred_oob_term;
                        $next_ctx = self::apply_term_to_context( $next_ctx, $term );
                    }
                }
                if ( $oob_id > 0 || ( null !== $term && ! empty( $next_ctx['category_url'] ) ) ) {
                    return self::build_specific_product_not_found_result(
                        $specific_req['requested_name'],
                        $term,
                        $oob_id,
                        $next_ctx,
                        $ctx,
                        $config,
                        [
                            'availability'     => $oob_id > 0 ? 'out_of_stock' : 'not_found',
                            'oob_product'      => $oob_obj,
                            'specific_tokens'  => $specific_req['tokens'],
                        ]
                    );
                }
            }

            if ( ! empty( $extracted['filters'] ) || $is_synonym_or_parent_product_fallback ) {
                // Specific product specs, synonym category fallback ("واقي شمس" -> "الحماية من الشمس"),
                // or specific item falling back to a broad parent -> PRODUCT_SEARCH with up to 3 product links + category link.
                return self::execute_product_search_turn(
                    self::INTENT_PRODUCT_SEARCH,
                    $raw_message,
                    $next_ctx,
                    $config,
                    true,
                    [
                        'synonym_terms'         => (array) ( $extracted['synonym_terms'] ?? [] ),
                        'strict_synonym_filter' => ! empty( $extracted['fallback_to_parent'] ),
                        'matched_via_synonym'   => ! empty( $extracted['matched_via_synonym'] ),
                        'fallback_to_parent'    => ! empty( $extracted['fallback_to_parent'] ),
                        'force_multi_link'      => $is_synonym_or_parent_product_fallback,
                        'requested_label'       => (string) ( $extracted['product_type'] ?? '' ),
                    ]
                );
            }

            // General category or sub-category request -> CATEGORY_BROWSE (real sub-category link + tailored narrowing question, NO product list!).
            return self::build_category_browse_result( self::INTENT_CATEGORY_BROWSE, $next_ctx, $term );
        }

        // 6) Follow-up filter / gender refinement on active context -> PRODUCT_FILTER
        if ( ( ! empty( $extracted['filters'] ) || null !== $extracted['gender'] ) && self::has_active_context( $ctx ) ) {
            $next_ctx = $ctx;
            $gender_changed = ( null !== $extracted['gender'] && $extracted['gender'] !== $ctx['gender'] );
            if ( null !== $extracted['gender'] ) {
                $next_ctx['gender'] = $extracted['gender'];
                // Re-resolve gender-specific WooCommerce subcategory if available.
                $re_term = self::resolve_category( $next_ctx['product_type'] ?? ( $next_ctx['category_name'] ?? '' ), $next_ctx['gender'], null, $next_ctx );
                if ( null !== $re_term ) {
                    $next_ctx = self::apply_term_to_context( $next_ctx, $re_term );
                }
            }
            $next_ctx['filters']           = array_merge( $ctx['filters'], $extracted['filters'] );
            $next_ctx['shown_product_ids'] = []; // Filters changed: start fresh product pagination.

            if ( empty( $next_ctx['filters'] ) && $gender_changed && empty( $ctx['last_product_ids'] ) ) {
                return self::build_category_browse_result( self::INTENT_CATEGORY_BROWSE, $next_ctx );
            }

            return self::execute_product_search_turn( self::INTENT_PRODUCT_FILTER, $raw_message, $next_ctx, $config, true );
        }

        // 7) Bare filter word sent with NO active context and NO product noun (e.g. bare "أسود") -> ask 1 clarifying question.
        // If customer named a product type + brand/filter even without a matching WC category (e.g. "عندكم ساعة كاسيو؟"),
        // fall through to Section 7.5 specific catalog lookup instead of trapping as a bare filter.
        if ( ! empty( $extracted['filters'] ) && ! self::has_active_context( $ctx ) && empty( $extracted['product_type'] ) ) {
            $filter_desc = self::describe_filters( $extracted['filters'] );
            return self::make_result(
                self::INTENT_PRODUCT_FILTER,
                'بكل سرور! أي نوع من المنتجات تبحث عنه تحديداً' . ( '' !== $filter_desc ? ' (' . $filter_desc . ')' : '' ) . ' حتى أساعدك؟',
                $ctx,
                false
            );
        }

        // Guard against non-shopping chatter, delivery addresses, polite acks, and pure greetings
        // before attempting Section 7.5 (unnamed product lookup) or Section 8 (direct catalog fallback).
        self::ensure_tree_resolver_loaded();
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' )
            && method_exists( 'SA_Taxonomy_Tree_Resolver', 'is_non_shopping_chatter_or_address' )
            && SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( $raw_message, $norm ) ) {
            return null;
        }

        // 7.5) Specific named product lookup even when customer did NOT state explicit category name (e.g. "اشتي فهرنهايت", "عندكم ساعة كاسيو؟")
        $unnamed_req = self::extract_specific_product_request( $raw_message, $norm, $extracted, true );
        if ( ! empty( $unnamed_req['tokens'] ) ) {
            $spec_matches = self::find_specific_product_matches(
                $unnamed_req['tokens'],
                $unnamed_req['requested_name'],
                null,
                $extracted['gender'],
                $unnamed_req
            );
            if ( ! empty( $spec_matches['in_stock'] ) ) {
                $matched_prod = $spec_matches['in_stock'][0];
                $inferred_term = ( ! empty( $matched_prod['category_ids'] ) && class_exists( 'SA_Taxonomy_Tree_Resolver' ) )
                    ? SA_Taxonomy_Tree_Resolver::infer_best_category_for_product_ids( $matched_prod['category_ids'], $extracted['gender'] )
                    : null;
                $next_ctx = self::apply_term_to_context( self::empty_context(), $inferred_term );
                $next_ctx['product_type']    = $inferred_term['name'] ?? $unnamed_req['requested_name'];
                $next_ctx['domain']          = $inferred_term['domain'] ?? 'general';
                $next_ctx['gender']          = $extracted['gender'];
                $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'];
                return self::build_specific_product_found_result(
                    $matched_prod,
                    $unnamed_req['requested_name'],
                    $inferred_term,
                    $next_ctx,
                    $ctx
                );
            }

            $oob_id  = (int) ( $spec_matches['oob_id'] ?? 0 );
            $oob_obj = ! empty( $spec_matches['oob'][0] ) ? $spec_matches['oob'][0] : null;
            if ( $oob_id > 0 ) {
                $inferred_term = ( ! empty( $oob_obj['category_ids'] ) && class_exists( 'SA_Taxonomy_Tree_Resolver' ) )
                    ? SA_Taxonomy_Tree_Resolver::infer_best_category_for_product_ids( $oob_obj['category_ids'], $extracted['gender'] )
                    : null;
                $next_ctx = self::apply_term_to_context( self::empty_context(), $inferred_term );
                $next_ctx['product_type']    = $inferred_term['name'] ?? ( $oob_obj['category_label'] ?? $unnamed_req['requested_name'] );
                $next_ctx['domain']          = $inferred_term['domain'] ?? 'general';
                $next_ctx['gender']          = $extracted['gender'];
                $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'];
                return self::build_specific_product_not_found_result(
                    $unnamed_req['requested_name'],
                    $inferred_term,
                    $oob_id,
                    $next_ctx,
                    $ctx,
                    $config,
                    [
                        'availability'     => 'out_of_stock',
                        'oob_product'      => $oob_obj,
                        'specific_tokens'  => $unnamed_req['tokens'],
                    ]
                );
            }

            // Not found in WC catalog: try inferring real WC category from product name/brand clues/similarity
            self::ensure_tree_resolver_loaded();
            if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                $inferred_info = SA_Taxonomy_Tree_Resolver::infer_category_from_text_signals(
                    $unnamed_req['requested_name'],
                    $unnamed_req['tokens'],
                    $extracted['gender']
                );
                if ( is_array( $inferred_info ) && ! empty( $inferred_info['term']['url'] ) ) {
                    $inferred_term = $inferred_info['term'];
                    $next_ctx = self::apply_term_to_context( self::empty_context(), $inferred_term );
                    $next_ctx['product_type']    = $inferred_term['name'] ?? null;
                    $next_ctx['domain']          = $inferred_info['domain'] ?? ( $inferred_term['domain'] ?? 'general' );
                    $next_ctx['gender']          = $extracted['gender'];
                    $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'];
                    return self::build_specific_product_not_found_result(
                        $unnamed_req['requested_name'],
                        $inferred_term,
                        0,
                        $next_ctx,
                        $ctx,
                        $config,
                        [
                            'availability'     => 'not_found',
                            'specific_tokens'  => $unnamed_req['tokens'],
                            'inferred_via'     => $inferred_info['inferred_via'] ?? '',
                        ]
                    );
                }
            }
        }

        // 8) Priority 4: Direct product search fallback (including semantic synonyms) when no category fits, otherwise honest clarification (NEVER invent URLs!).
        $shopping_candidate = self::extract_unknown_shopping_candidate( $norm );
        $direct_needle = $shopping_candidate ?: self::strip_shopping_lead_words( $norm );
        if ( '' !== $direct_needle ) {
            self::ensure_tree_resolver_loaded();
            $fallback_synonyms = ! empty( $extracted['synonym_terms'] )
                ? (array) $extracted['synonym_terms']
                : ( class_exists( 'SA_Taxonomy_Tree_Resolver' )
                    ? SA_Taxonomy_Tree_Resolver::get_synonym_pool( $direct_needle . ' ' . $raw_message )
                    : [] );
            $direct_products = self::find_direct_products_for_unmatched_query( $direct_needle, $raw_message, $fallback_synonyms, (array) ( $extracted['filters'] ?? [] ) );
            if ( ! empty( $direct_products ) ) {
                return self::build_direct_product_fallback_result( $direct_needle, $direct_products, $ctx, $config );
            }
        }
        if ( null !== $shopping_candidate ) {
            return self::build_unknown_category_result( $shopping_candidate, $ctx, self::INTENT_CATEGORY_BROWSE );
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // Intent Detectors
    // -------------------------------------------------------------------------

    private static function should_defer_to_legacy_flow( $raw_message, $norm ) {
        // Explicit offers / discounts queries belong to the offers handler ("العروض", "بكم العرض").
        if ( preg_match( '/(?:عروض|خصومات|تخفيضات|التخفيض|الخصم|فيه خصم|عندكم خصم|عرض خاص|sale|discount|offer)/iu', $norm )
            || preg_match( '/(?:^|\s)(?:ال)?عرض(?:\s|$)/iu', $norm ) ) {
            return true;
        }
        // Pure greetings (short greeting without category nouns).
        $greetings = [
            'صباح الخير', 'صباح النور', 'مساء الخير', 'مساء النور', 'مرحبا', 'اهلا', 'اهلا وسهلا',
            'السلام عليكم ورحمه الله وبركاته', 'السلام عليكم ورحمه الله', 'السلام عليكم',
            'سلام عليكم ورحمه الله وبركاته', 'سلام عليكم ورحمه الله', 'سلام عليكم',
            'وعليكم السلام', 'سلام', 'هاي', 'hello', 'hi', 'كيف الحال', 'كيف حالك', 'شلونك',
            'الو', 'الوو', 'الووو', 'الوه',
        ];
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $norm, 'UTF-8' ) : strlen( $norm );
        if ( $len <= 65 ) {
            foreach ( $greetings as $g ) {
                if ( $norm === self::normalize_ar( $g ) ) {
                    return true;
                }
            }
        }
        // Bridal / Kitchen Cart planning flows.
        if ( class_exists( 'Service_Conversation_Analyzer' ) && method_exists( 'Service_Conversation_Analyzer', 'is_bridal_beauty_query' ) ) {
            if ( Service_Conversation_Analyzer::is_bridal_beauty_query( $raw_message ) ) {
                return true;
            }
        }
        if ( preg_match( '/(?:اعمل سله|سله المشتريات|تخطيط لشراء|خطط لي|اقترح سله|اضف هذه المنتجات|اضفها للسله)/iu', $norm ) ) {
            return true;
        }
        // Currency / exchange-rate questions ("السعر عملة جديد ولا قديم") belong to CS composer, never recency/newest filter.
        if ( self::is_currency_question( $norm ) ) {
            return true;
        }
        // Store location queries belong to Address / CS composer, never product search.
        if ( preg_match( '/^(?:موقعكم|عنوانكم|وين\s*موقعكم|فين\s*موقعكم)(?:\s+(?:فين|وين))?$/u', $norm ) ) {
            return true;
        }
        // Customer-service policy / shipping / handoff queries (without product category requests).
        if ( class_exists( 'SA_Customer_Service_Composer' ) && method_exists( 'SA_Customer_Service_Composer', 'is_service_turn' ) ) {
            if ( SA_Customer_Service_Composer::is_service_turn( $raw_message ) ) {
                return true;
            }
        }
        return false;
    }

    private static function is_currency_question( $norm ) {
        return (bool) preg_match( '/(?:عمل[ةه]|جديد\s*(?:ولا|او|ام)\s*قديم|قديم\s*(?:ولا|او|ام)\s*جديد|بالقديم|بالجديد|سعر\s*الصرف)/u', (string) $norm );
    }

    public static function is_explicit_category_link_request( $norm ) {
        if ( preg_match( '/(?:تصنيف|قسم|فئه)/iu', $norm ) ) {
            // Exclude "قسم خدمة العملاء" / handoff phrases if any.
            if ( preg_match( '/(?:ارسل|أرسل|اعطني|ابعت|ابعث|هات|وين|فين|ابي|ابغى|اريد|اشتي|رابط|تصفح|شوف|عرض|افتح|مشاهده)?\s*(?:لي\s*)?(?:رابط\s*)?(?:ال)?(?:تصنيف|قسم|فئه)/iu', $norm ) ) {
                return true;
            }
        }
        if ( preg_match( '/^(?:رابط|لينك)\s+(?:ال)?(?:احذيه|عطور|ملابس|مفروشات|ساعات|حقائب|مطبخ|تجميل)/iu', $norm ) ) {
            return true;
        }
        return false;
    }

    public static function is_compare_request( $norm ) {
        return (bool) preg_match( '/(?:قارن|مقارنه|الفرق بين|ايهما افضل|compare)/iu', $norm );
    }

    public static function is_more_products_request( $norm ) {
        return (bool) preg_match( '/(?:ارسل المزيد|اعرض المزيد|عرض المزيد|المزيد من|مزيد من|^المزيد$|منتجات اخرى|منتجات اضافيه|خيارات اخرى|خيارات ثانيه|^غيرها$|^غيرهم$|بدائل اخرى|show more|more products)/iu', $norm );
    }

    public static function is_product_details_request( $norm, $ctx ) {
        if ( preg_match( '/(?:كم سعر|بكم (?:هذا|هذه|هو|هي|الاول|الثاني|الثالث|الحذاء|العطر|الساعه|المنتج)|سعر (?:هذا|هذه|المنتج|الاول|الثاني|الثالث|الحذاء|العطر)|تفاصيل (?:هذا|هذه|المنتج|الاول|الثاني|الثالث|الحذاء|العطر)?|مواصفاته|مواصفات هذا|هل (?:هو|هذا|المنتج|الاول|الثاني|الثالث) متوفر|وش مقاساته|مقاساته|الوانه|رابط (?:هذا )?المنتج)/iu', $norm ) ) {
            // If user has active shown products OR used demonstrative ("هذا/الاول/السعر"), handle as PRODUCT_DETAILS.
            if ( ! empty( $ctx['last_product_ids'] ) || preg_match( '/(?:هذا|هذه|الاول|الثاني|الثالث|مقاساته|الوانه|مواصفاته|سعره)/iu', $norm ) ) {
                return true;
            }
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // Signal Extraction & WooCommerce Category Resolution
    // -------------------------------------------------------------------------

    public static function extract_signals( $raw_message, $norm = null, $ctx = [] ) {
        self::ensure_tree_resolver_loaded();
        $norm = null === $norm ? self::normalize_ar( $raw_message ) : $norm;
        $candidate_norm = self::strip_leading_conjunction_if_needed( $norm );

        $gender  = self::extract_gender( $candidate_norm );
        $filters = self::extract_filters( $raw_message, $candidate_norm );

        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $res = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( $candidate_norm, $ctx, $gender, $filters );
            $analysis = $res['analysis'] ?? [];
            $primary  = $analysis['primary_concept'] ?? null;
            $term     = $res['term'] ?? null;

            $matched_type   = $primary['product_type'] ?? ( $term['name'] ?? null );
            $matched_domain = $primary['domain'] ?? ( $term['domain'] ?? null );

            // Fall back cleanly if text matches a term directly without hitting concept lexicon
            if ( null === $matched_type && null !== $term ) {
                $matched_type   = $term['name'];
                $matched_domain = self::infer_domain_from_text( $term['name'] );
            }

            $concept_defs = method_exists( 'SA_Taxonomy_Tree_Resolver', 'concept_definitions' )
                ? SA_Taxonomy_Tree_Resolver::concept_definitions()
                : [];
            $primary_key = (string) ( $primary['concept_key'] ?? '' );
            $prefer_products_on_parent = ! empty( $concept_defs[ $primary_key ]['prefer_products_on_parent_fallback'] );

            return [
                'product_type'                       => $matched_type,
                'domain'                             => $matched_domain,
                'gender'                             => $gender,
                'filters'                            => $filters,
                'resolved_term'                      => $term,
                'resolution_status'                  => $res['status'] ?? ( null !== $term ? 'resolved' : 'none' ),
                'candidates'                         => $res['candidates'] ?? [],
                'concept_key'                        => $primary['concept_key'] ?? null,
                'narrowing_hint'                     => $primary['narrowing_hint'] ?? null,
                'matched_qualifier_category'         => ! empty( $res['matched_qualifier_category'] ),
                'fallback_to_parent'                 => ! empty( $res['fallback_to_parent'] ),
                'matched_via_synonym'                => ! empty( $res['matched_via_synonym'] ),
                'synonym_terms'                      => (array) ( $res['synonym_terms'] ?? [] ),
                'prefer_products_on_parent_fallback' => $prefer_products_on_parent,
            ];
        }

        // Legacy fallback when resolver class is unavailable
        $matched_type   = null;
        $matched_domain = null;
        $best_len       = 0;

        foreach ( self::category_definitions() as $type_slug => $def ) {
            foreach ( $def['keywords'] as $kw ) {
                $k = self::normalize_ar( $kw );
                if ( '' === $k ) continue;
                if ( self::contains_term( $candidate_norm, $k ) ) {
                    $k_len = self::str_len( $k );
                    if ( $k_len > $best_len ) {
                        $best_len       = $k_len;
                        $matched_type   = $type_slug;
                        $matched_domain = $def['domain'];
                    }
                }
            }
        }

        $resolved_term = self::resolve_category( $matched_type ?: $candidate_norm, $gender, $candidate_norm, $ctx );
        if ( null === $matched_type && null !== $resolved_term ) {
            $matched_type   = $resolved_term['name'];
            $matched_domain = self::infer_domain_from_text( $resolved_term['name'] );
        }

        return [
            'product_type'                       => $matched_type,
            'domain'                             => $matched_domain,
            'gender'                             => $gender,
            'filters'                            => $filters,
            'resolved_term'                      => $resolved_term,
            'resolution_status'                  => null !== $resolved_term ? 'resolved' : 'none',
            'candidates'                         => $resolved_term ? [ $resolved_term ] : [],
            'concept_key'                        => null,
            'narrowing_hint'                     => null,
            'matched_qualifier_category'         => false,
            'fallback_to_parent'                 => false,
            'matched_via_synonym'                => false,
            'synonym_terms'                      => [],
            'prefer_products_on_parent_fallback' => false,
        ];
    }

    private static function strip_leading_conjunction_if_needed( $norm ) {
        // Handle Arabic conjunctions like "وعطر رجالي" or "و حذاء" without breaking words starting with و (like وسادة).
        if ( preg_match( '/^و\s+(.+)$/u', $norm, $m ) ) {
            return trim( $m[1] );
        }
        if ( preg_match( '/^و(\p{L}+.*)$/u', $norm, $m ) ) {
            $rest = trim( $m[1] );
            // Strip "و" if remainder matches a known category keyword, gender, filter, or live WC term.
            foreach ( self::category_definitions() as $def ) {
                foreach ( $def['keywords'] as $kw ) {
                    if ( self::contains_term( $rest, self::normalize_ar( $kw ) ) ) {
                        return $rest;
                    }
                }
            }
            foreach ( self::get_all_product_categories() as $term ) {
                $tn = self::normalize_ar( $term->name );
                if ( '' !== $tn && self::contains_term( $rest, $tn ) ) {
                    return $rest;
                }
            }
        }
        return $norm;
    }

    private static function extract_gender( $norm ) {
        foreach ( self::gender_keywords() as $canon => $aliases ) {
            foreach ( $aliases as $alias ) {
                if ( self::contains_term( $norm, self::normalize_ar( $alias ) ) ) {
                    return $canon;
                }
            }
        }
        return null;
    }

    private static function extract_filters( $raw_message, $norm ) {
        $filters = [];

        foreach ( self::style_keywords() as $canon => $aliases ) {
            foreach ( $aliases as $alias ) {
                if ( self::contains_term( $norm, self::normalize_ar( $alias ) ) ) {
                    $filters['style'] = $canon;
                    break 2;
                }
            }
        }

        foreach ( self::color_keywords() as $canon => $aliases ) {
            foreach ( $aliases as $alias ) {
                if ( self::contains_term( $norm, self::normalize_ar( $alias ) ) ) {
                    $filters['color'] = $canon;
                    break 2;
                }
            }
        }

        foreach ( self::brand_keywords() as $canon => $aliases ) {
            foreach ( $aliases as $alias ) {
                if ( self::contains_term( $norm, self::normalize_ar( $alias ) ) ) {
                    $filters['brand'] = $canon;
                    break 2;
                }
            }
        }

        // Numeric size (e.g. "مقاس 42", "نمرة 41", "قياس 43", or standalone "42").
        if ( preg_match( '/(?:مقاس|نمره|قياس|سايز|size)\s*[:\-]?\s*(\d{2})/iu', $norm, $m ) ) {
            $n = (int) $m[1];
            if ( $n >= 24 && $n <= 52 ) {
                $filters['size'] = (string) $n;
            }
        } elseif ( preg_match( '/^(?:مقاس\s*)?(XXL|XL|XS|S|M|L)$/iu', trim( $norm ), $m ) ) {
            $filters['size'] = strtoupper( $m[1] );
        } elseif ( preg_match( '/(?:مقاس|سايز)\s+(XXL|XL|XS|S|M|L)(?:\s|$)/iu', $norm, $m ) ) {
            $filters['size'] = strtoupper( $m[1] );
        } elseif ( preg_match( '/^(\d{2})$/', trim( $norm ), $m ) ) {
            $n = (int) $m[1];
            if ( $n >= 24 && $n <= 52 ) {
                $filters['size'] = (string) $n;
            }
        }

        // Bedding sizes
        if ( self::contains_term( $norm, 'نفرين' ) ) {
            $filters['size'] = 'نفرين';
        } elseif ( self::contains_term( $norm, 'نفر' ) ) {
            $filters['size'] = 'نفر';
        }

        // Budget / price limit ("تحت 200", "أقل من 150", "بحدود 100", "ما يتجاوز 300", "ميزانية 300")
        if ( preg_match( '/(?:تحت|اقل من|دون|بحدود|في حدود|لا يتجاوز|ما يتجاوز|لا يزيد عن|ما يزيد عن|حتي|حتى|ميزانيه|ميزانيتي|بسعر لا يتجاوز|بسعر)\s*[:\-]?\s*(\d+(?:\.\d+)?)/iu', $norm, $m ) ) {
            $cap = (float) $m[1];
            if ( $cap > 0 ) {
                $filters['budget_max'] = $cap;
            }
        }

        if ( ! self::is_currency_question( $norm ) && preg_match( '/(?:الاحدث|احدث موديل|موديل احدث|جديد)/iu', $norm ) ) {
            $filters['recency'] = 'newest';
            $filters['sort_by'] = 'newest';
        }
        if ( preg_match( '/(?:ارخص|الارخص|رخيص|اقتصادي|اقل سعر)/iu', $norm ) ) {
            $filters['budget_sort'] = 'price_asc';
            $filters['sort_by']     = 'price_asc';
        } elseif ( preg_match( '/(?:اغلي|الاغلي|اعلي سعر)/iu', $norm ) ) {
            $filters['budget_sort'] = 'price_desc';
            $filters['sort_by']     = 'price_desc';
        } elseif ( preg_match( '/(?:الاعلي تقييما|اعلي تقييم|افضل تقييم|الافضل تقييما)/iu', $norm ) ) {
            $filters['sort_by'] = 'rating_desc';
        } elseif ( preg_match( '/(?:الاكثر مبيعا|اكثر مبيعا|الاكثر طلبا|الاشهر)/iu', $norm ) ) {
            $filters['sort_by'] = 'sales_desc';
        }

        return $filters;
    }

    /**
     * Resolve the best matching real WooCommerce product_cat term using get_terms(),
     * get_term_by(), get_term_link(), and verified product availability via wc_get_products().
     *
     * @param string      $query_or_type
     * @param string|null $gender
     * @param string|null $full_norm
     * @return array|null
     */
    public static function resolve_category( $query_or_type, $gender = null, $full_norm = null, $active_context = [] ) {
        self::ensure_tree_resolver_loaded();
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $hierarchical = SA_Taxonomy_Tree_Resolver::resolve_hierarchical(
                null !== $full_norm && '' !== trim( (string) $full_norm ) ? $full_norm : $query_or_type,
                $active_context,
                $gender,
                []
            );
            if ( ! empty( $hierarchical['term'] ) ) {
                return $hierarchical['term'];
            }
        }

        $terms = self::get_all_product_categories();
        if ( empty( $terms ) ) {
            return null;
        }

        $q_norm = self::normalize_ar( $query_or_type );
        $text_norm = null !== $full_norm ? self::normalize_ar( $full_norm ) : $q_norm;

        // Collect candidate synonyms for the requested type (if it matches a known definition).
        $synonyms = [];
        $domain   = null;
        foreach ( self::category_definitions() as $type_slug => $def ) {
            if ( self::normalize_ar( $type_slug ) === $q_norm ) {
                $synonyms = $def['keywords'];
                $domain   = $def['domain'];
                break;
            }
            foreach ( $def['keywords'] as $kw ) {
                if ( self::normalize_ar( $kw ) === $q_norm || ( '' !== $q_norm && self::contains_term( $q_norm, self::normalize_ar( $kw ) ) ) ) {
                    $synonyms = $def['keywords'];
                    $domain   = $def['domain'];
                    break 2;
                }
            }
        }
        if ( empty( $synonyms ) && '' !== $q_norm ) {
            $synonyms = [ $q_norm ];
        }

        // Direct get_term_by lookup check if exact slug or name exists.
        if ( function_exists( 'get_term_by' ) && '' !== trim( (string) $query_or_type ) ) {
            foreach ( [ 'name', 'slug' ] as $field ) {
                $direct = get_term_by( $field, trim( (string) $query_or_type ), 'product_cat' );
                if ( is_object( $direct ) && ! empty( $direct->term_id ) && ! in_array( $direct, $terms, true ) ) {
                    $terms[] = $direct;
                }
            }
        }

        $scored = [];
        foreach ( $terms as $term ) {
            if ( ! is_object( $term ) || empty( $term->term_id ) ) {
                continue;
            }
            $slug = (string) ( $term->slug ?? '' );
            $name_norm = self::normalize_ar( (string) ( $term->name ?? '' ) );
            if ( 'uncategorized' === $slug || 'غير مصنف' === $name_norm || '' === $name_norm ) {
                continue;
            }

            $score = 0;

            // 1) Direct overlap with user text or category synonyms.
            foreach ( $synonyms as $syn ) {
                $sn = self::normalize_ar( $syn );
                if ( '' === $sn ) continue;
                if ( $name_norm === $sn ) {
                    $score += 120;
                } elseif ( self::contains_term( $name_norm, $sn ) || self::contains_term( $sn, $name_norm ) ) {
                    $score += 75;
                }
            }

            if ( '' !== $text_norm ) {
                if ( $name_norm === $text_norm ) {
                    $score += 150;
                } elseif ( self::contains_term( $text_norm, $name_norm ) ) {
                    $score += 90;
                } else {
                    // Token overlap for compound names like "أجهزة المطبخ" vs "أجهزة مطبخ".
                    $term_tokens = self::significant_tokens( $name_norm );
                    $text_tokens = self::significant_tokens( $text_norm );
                    if ( ! empty( $term_tokens ) && ! empty( $text_tokens ) ) {
                        $overlap = count( array_intersect( $term_tokens, $text_tokens ) );
                        if ( $overlap === count( $term_tokens ) ) {
                            $score += 85;
                        } elseif ( $overlap > 0 && count( $term_tokens ) <= 3 ) {
                            // Require domain/noun match, not just generic word "رجالي"/"أجهزة".
                            $non_generic = array_diff( array_intersect( $term_tokens, $text_tokens ), [ 'رجالي', 'رجاليه', 'نسائي', 'نسائيه', 'اطفال' ] );
                            if ( ! empty( $non_generic ) ) {
                                $score += 45 * count( $non_generic );
                            }
                        }
                    }
                }
            }

            if ( $score <= 0 ) {
                continue;
            }

            // 2) Gender specificity scoring: reward exact subcategory match, penalize opposite gender!
            $term_gender = self::extract_gender( $name_norm . ' ' . $slug );
            if ( null !== $gender ) {
                if ( $term_gender === $gender ) {
                    $score += 110;
                } elseif ( null !== $term_gender && $term_gender !== 'للجنسين' && $term_gender !== $gender ) {
                    $score -= 500;
                }
            } elseif ( null !== $term_gender ) {
                // User did not specify gender -> prefer parent/general category over a gender-specific child.
                $score -= 15;
            }

            // 3) Child category specificity bonus when gender or specific subtopic matches.
            if ( ! empty( $term->parent ) && $score >= 80 ) {
                $score += 20;
            }

            if ( $score > 0 ) {
                $scored[] = [ 'term' => $term, 'score' => $score ];
            }
        }

        if ( empty( $scored ) ) {
            return null;
        }

        usort( $scored, function( $a, $b ) {
            if ( $a['score'] !== $b['score'] ) {
                return $b['score'] <=> $a['score'];
            }
            return (int) ( $b['term']->count ?? 0 ) <=> (int) ( $a['term']->count ?? 0 );
        } );

        // Verify real link via get_term_link() and verify published/available products via wc_get_products().
        foreach ( $scored as $candidate ) {
            $term = $candidate['term'];
            $link = get_term_link( $term, 'product_cat' );
            if ( is_wp_error( $link ) || ! is_string( $link ) || '' === trim( $link ) ) {
                continue;
            }
            $product_count = self::count_available_products_in_category( $term );
            if ( $product_count <= 0 && count( $scored ) > 1 ) {
                // Skip completely empty subcategories if a parent/sibling category has products.
                continue;
            }
            if ( $product_count <= 0 ) {
                return null;
            }

            $parent_name = '';
            if ( ! empty( $term->parent ) && function_exists( 'get_term' ) ) {
                $parent_obj = get_term( (int) $term->parent, 'product_cat' );
                if ( is_object( $parent_obj ) && ! is_wp_error( $parent_obj ) && ! empty( $parent_obj->name ) ) {
                    $parent_name = (string) $parent_obj->name;
                }
            }

            return [
                'term_id'       => (int) $term->term_id,
                'name'          => (string) $term->name,
                'slug'          => (string) ( $term->slug ?? '' ),
                'parent_id'     => (int) ( $term->parent ?? 0 ),
                'parent_name'   => $parent_name,
                'url'           => esc_url_raw( $link ),
                'product_count' => $product_count,
                'domain'        => $domain ?: self::infer_domain_from_text( (string) $term->name ),
            ];
        }

        return null;
    }

    private static function get_all_product_categories() {
        if ( ! function_exists( 'get_terms' ) ) {
            return [];
        }
        $terms = get_terms( [
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
        ] );
        if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
            return [];
        }
        return $terms;
    }

    private static function count_available_products_in_category( $term ) {
        $slug = (string) ( $term->slug ?? '' );
        if ( function_exists( 'wc_get_products' ) && '' !== $slug ) {
            $args = [
                'status'       => 'publish',
                'visibility'   => 'visible',
                'limit'        => 20,
                'return'       => 'ids',
                'category'     => [ $slug ],
                'stock_status' => 'instock',
            ];
            $products = wc_get_products( $args );
            if ( is_array( $products ) ) {
                $available = 0;
                foreach ( $products as $p ) {
                    if ( is_numeric( $p ) ) {
                        if ( (int) $p > 0 ) {
                            $available++;
                        }
                    } elseif ( is_object( $p ) ) {
                        if ( method_exists( $p, 'is_visible' ) && ! $p->is_visible() ) continue;
                        if ( method_exists( $p, 'is_in_stock' ) && ! $p->is_in_stock() ) continue;
                        $available++;
                    }
                }
                if ( $available > 0 ) {
                    return $available;
                }
            }
        }
        return max( 0, (int) ( $term->count ?? 0 ) );
    }

    // -------------------------------------------------------------------------
    // Turn Handlers
    // -------------------------------------------------------------------------

    private static function handle_category_link_turn( $raw_message, $norm, $ctx ) {
        // Strip the command words ("أرسل تصنيف", "رابط قسم", etc.) to isolate the requested category name.
        $cleaned = preg_replace( '/^(?:ارسل|أرسل|اعطني|أعطني|هات|ابعت|ابعث|وين|فين|ابي|أبي|ابغى|أبغى|اريد|أريد|اشتي)?\s*(?:لي\s*)?(?:رابط\s*)?(?:ال)?(?:تصنيف|قسم|فئه|لينك)\s*/iu', '', $norm );
        $cleaned = trim( (string) $cleaned );

        if ( '' !== $cleaned && ! in_array( $cleaned, [ 'الحالي', 'نفسه', 'هذا' ], true ) ) {
            $extracted = self::extract_signals( $cleaned, $cleaned, $ctx );
            $term = $extracted['resolved_term'];
            $new_type = $extracted['product_type'] ?: ( $term['name'] ?? null );

            if ( null === $term ) {
                return self::build_unknown_category_result( $cleaned, $ctx, self::INTENT_CATEGORY_LINK );
            }

            $next_ctx = self::apply_term_to_context( self::empty_context(), $term );
            $next_ctx['product_type']   = $new_type;
            $next_ctx['gender']         = $extracted['gender'];
            $next_ctx['domain']         = $extracted['domain'] ?: $term['domain'];
            $next_ctx['concept_key']    = $extracted['concept_key'] ?? null;
            $next_ctx['narrowing_hint'] = $extracted['narrowing_hint'] ?? null;
            $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'] ?? null;

            return self::build_category_browse_result( self::INTENT_CATEGORY_LINK, $next_ctx );
        }

        // No category named in message -> return active category link if available.
        if ( ! empty( $ctx['category_url'] ) && ! empty( $ctx['category_id'] ) ) {
            return self::build_category_browse_result( self::INTENT_CATEGORY_LINK, $ctx );
        }

        return self::build_unknown_category_result( '', $ctx, self::INTENT_CATEGORY_LINK );
    }

    private static function build_category_browse_result( $intent, $ctx, $term = null ) {
        if ( empty( $ctx['category_url'] ) || empty( $ctx['category_id'] ) ) {
            return self::build_unknown_category_result( (string) ( $ctx['product_type'] ?? '' ), $ctx, $intent );
        }

        $reply = self::compose_category_reply( $intent, $ctx );
        $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
        $ctx['last_intent']     = $intent;
        $ctx['last_reply_hash'] = md5( $reply );

        $cat_card = self::format_category_card( $term, $ctx );

        return self::make_result( $intent, $reply, $ctx, true, [], [
            'category_image' => is_array( $cat_card ) ? (string) ( $cat_card['image'] ?? '' ) : (string) ( $ctx['category_image'] ?? '' ),
            'category_card'  => $cat_card,
        ] );
    }

    private static function compose_category_reply( $intent, $ctx ) {
        $cat_name    = (string) ( $ctx['category_name'] ?? 'القسم المطلوب' );
        $parent_name = (string) ( $ctx['parent_category_name'] ?? '' );
        $cat_id      = (int) ( $ctx['category_id'] ?? 0 );
        $cat_url     = (string) ( $ctx['category_url'] ?? '' );
        $domain      = (string) ( $ctx['domain'] ?? 'general' );
        $gender      = (string) ( $ctx['gender'] ?? '' );

        $display_name = $cat_name;
        if ( '' !== $parent_name && false === mb_stripos( $cat_name, $parent_name, 0, 'UTF-8' ) ) {
            $display_name = $cat_name . ' (ضمن ' . $parent_name . ')';
        }

        $copy = self::domain_copy_profile( $domain, $gender, $display_name );

        // Prefer real child sub-categories question if this category has sub-branches;
        // otherwise use sub-concept tailored narrowing question (e.g. "هل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟").
        $spec_question = $copy['spec_question'];
        if ( $cat_id > 0 && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $children = SA_Taxonomy_Tree_Resolver::get_child_categories( $cat_id, true );
            if ( count( $children ) >= 2 ) {
                $child_names = array_slice( array_map( function( $c ) { return $c['name']; }, $children ), 0, 3 );
                $spec_question = 'هل تفضل ' . implode( ' أم ', $child_names ) . '؟';
            } elseif ( ! empty( $ctx['narrowing_hint'] ) ) {
                $spec_question = (string) $ctx['narrowing_hint'];
            }
        } elseif ( ! empty( $ctx['narrowing_hint'] ) ) {
            $spec_question = (string) $ctx['narrowing_hint'];
        }

        if ( self::INTENT_CATEGORY_LINK === $intent ) {
            return implode( "\n\n", [
                $copy['link_greeting'],
                $copy['link_intro'] . "\n🔗 " . $cat_url,
                $copy['link_followup'],
            ] );
        }

        $custom_intro = ( $cat_id > 0 && class_exists( 'SA_Category_Response_Template_Generator' ) && method_exists( 'SA_Category_Response_Template_Generator', 'render_enabled_category_intro' ) )
            ? SA_Category_Response_Template_Generator::render_enabled_category_intro( $cat_id, [
                'category_name' => $cat_name,
                'product_count' => (int) ( $ctx['product_count'] ?? 0 ),
                'category_url'  => $cat_url,
                'budget'        => (string) ( $ctx['filters']['budget_max'] ?? '' ),
            ] )
            : '';

        if ( '' !== $custom_intro ) {
            return implode( "\n\n", [
                $custom_intro,
                '🔗 ' . $cat_url,
                $spec_question,
            ] );
        }

        return implode( "\n\n", [
            $copy['greeting'],
            $copy['browse_intro'] . "\n🔗 " . $cat_url,
            $copy['helper_offer'] . "\n\n" . $spec_question,
        ] );
    }

    private static function domain_copy_profile( $domain, $gender, $cat_name ) {
        $gender_note = '';
        if ( '' !== $gender && ! self::contains_term( self::normalize_ar( $cat_name ), self::normalize_ar( $gender ) ) ) {
            $gender_note = ' (' . $gender . ')';
        }
        $display = $cat_name . $gender_note;

        switch ( $domain ) {
            case 'shoes':
                $emoji = ( 'نسائي' === $gender ) ? '👠✨' : '👟😊';
                return [
                    'greeting'      => 'بكل سرور ' . $emoji,
                    'browse_intro'  => 'يمكنكم مشاهدة مجموعة ' . $display . ' عبر الرابط التالي:',
                    'helper_offer'  => 'وإذا كنتم تبحثون عن حذاء بمواصفات معينة، يسعدني ترشيح الأنسب لكم مباشرة.',
                    'spec_question' => 'هل تفضلون حذاءً رياضياً أم رسمياً، وهل لديكم لون أو مقاس محدد؟',
                    'link_greeting' => 'تفضلوا رابط القسم المطلوب ' . $emoji,
                    'link_intro'    => 'رابط تصنيف ' . $display . ':',
                    'link_followup' => 'وإذا أحببتم تصفية الأحذية حسب النوع أو اللون أو المقاس، أخبروني وسأساعدكم فوراً 🌹',
                ];

            case 'perfumes':
                return [
                    'greeting'      => 'يسعدني ذلك بكل تأكيد ✨🌹',
                    'browse_intro'  => 'يمكنكم تصفح تشكيلة ' . $display . ' من خلال الرابط التالي:',
                    'helper_offer'  => 'كما يمكنني مساعدتكم في اختيار العطر الأنسب لذوقكم وميزانيتكم.',
                    'spec_question' => 'هل تفضلون العطور الشرقية والعود أم الروائح الهادئة والمنعشة؟',
                    'link_greeting' => 'بكل سرور ✨🧴',
                    'link_intro'    => 'هذا هو رابط تصنيف ' . $display . ':',
                    'link_followup' => 'أخبروني بنوع الرائحة أو الميزانية المناسبة إذا رغبتم بترشيحات مخصصة 🌹',
                ];

            case 'beauty':
                return [
                    'greeting'      => 'أهلاً بكم بكل سرور 💄✨',
                    'browse_intro'  => 'تصفحوا منتجات قسم ' . $display . ' عبر الرابط التالي:',
                    'helper_offer'  => 'يسعدني مساعدتكم في اختيار المنتجات المناسبة لاحتياجكم بدقة.',
                    'spec_question' => 'هل تبحثون عن منتجات للعناية بالبشرة أم الشعر أم المكياج؟',
                    'link_greeting' => 'تفضلوا رابط القسم 💄✨',
                    'link_intro'    => 'يمكنكم زيارة تصنيف ' . $display . ' من هنا:',
                    'link_followup' => 'إذا أردتم ترشيحاً حسب نوع البشرة أو الغرض المطلوب فأنا جاهز للمساعدة 😊',
                ];

            case 'kitchen':
                return [
                    'greeting'      => 'حياكم الله بكل سرور 🍳🏠',
                    'browse_intro'  => 'تجدون جميع خيارات ' . $display . ' في الرابط التالي:',
                    'helper_offer'  => 'وإذا كنتم تبحثون عن جهاز أو أداة بمواصفات محددة يمكنني ترشيح الأفضل لكم.',
                    'spec_question' => 'ما الجهاز أو الغرض الذي تحتاجونه تحديداً في المطبخ، وما الميزانية التقريبية؟',
                    'link_greeting' => 'بكل سرور 🏠✨',
                    'link_intro'    => 'إليكم رابط تصنيف ' . $display . ':',
                    'link_followup' => 'أخبروني بالجهاز المطلوب إذا أردتم مقارنة أو ترشيح منتجات متوفرة حالياً 😊',
                ];

            case 'fashion':
                $emoji = ( 'نسائي' === $gender ) ? '👗✨' : '👔😊';
                return [
                    'greeting'      => 'بكل ترحيب ' . $emoji,
                    'browse_intro'  => 'يمكنكم استعراض تشكيلة ' . $display . ' عبر الرابط التالي:',
                    'helper_offer'  => 'يسرني مساعدتكم في الوصول للقطعة والمقاس المناسبين بسرعة.',
                    'spec_question' => 'ما نوع القطعة التي تبحثون عنها حالياً، وما المقاس أو اللون المفضل؟',
                    'link_greeting' => 'تفضلوا رابط القسم ' . $emoji,
                    'link_intro'    => 'رابط تصنيف ' . $display . ':',
                    'link_followup' => 'أخبروني بالنوع أو اللون أو المقاس وسأرشح لكم الخيارات المتاحة 🌹',
                ];

            case 'bedding':
                return [
                    'greeting'      => 'بكل سرور واهتمام 🛏️✨',
                    'browse_intro'  => 'يمكنكم الاطلاع على تشكيلة ' . $display . ' عبر الرابط التالي:',
                    'helper_offer'  => 'وإذا أردتم تحديد مواصفات معينة، سأساعدكم في اختيار الأنسب لغرفتكم.',
                    'spec_question' => 'هل تبحثون عن مقاس نفر أم نفرين، وهل تفضلون لوناً أو خامة محددة؟',
                    'link_greeting' => 'تفضلوا الرابط 🛏️😊',
                    'link_intro'    => 'رابط قسم ' . $display . ':',
                    'link_followup' => 'يسعدني مساعدتكم إذا أردتم البحث حسب المقاس أو اللون 🌹',
                ];

            default:
                return [
                    'greeting'      => 'يسعدني مساعدتكم 🌟😊',
                    'browse_intro'  => 'يمكنكم مشاهدة جميع منتجات ' . $display . ' عبر الرابط التالي:',
                    'helper_offer'  => 'وإذا كنتم تبحثون عن مواصفات معينة يمكنني ترشيح الخيارات الأنسب لكم.',
                    'spec_question' => 'هل لديكم مواصفات أو لون أو ميزانية محددة تبحثون عنها داخل هذا القسم؟',
                    'link_greeting' => 'تفضلوا رابط القسم المطلوب 🔗😊',
                    'link_intro'    => 'رابط تصنيف ' . $display . ':',
                    'link_followup' => 'أخبروني إذا رغبتم في البحث عن منتج بمواصفات محددة داخل التصنيف 🌹',
                ];
        }
    }

    private static function build_unknown_category_result( $candidate, $ctx, $intent ) {
        $available = [];
        foreach ( self::get_all_product_categories() as $term ) {
            if ( ! is_object( $term ) || empty( $term->name ) ) continue;
            $slug = (string) ( $term->slug ?? '' );
            $nn   = self::normalize_ar( $term->name );
            if ( 'uncategorized' === $slug || 'غير مصنف' === $nn ) continue;
            if ( 0 === (int) ( $term->parent ?? 0 ) && self::count_available_products_in_category( $term ) > 0 ) {
                $available[] = (string) $term->name;
            }
            if ( count( $available ) >= 4 ) break;
        }

        $next_ctx = $ctx;
        $next_ctx['last_intent'] = $intent;

        $store_name = function_exists( 'get_bloginfo' ) ? trim( sanitize_text_field( (string) get_bloginfo( 'name' ) ) ) : '';
        $team_label = '' !== $store_name ? 'فريق ' . $store_name : 'فريق المتجر';

        if ( ! empty( $available ) ) {
            $reply = 'أهلاً بك! يسعدني مساعدتك 🌸 لم يتبين لي قسم مطابق تماماً لطلبك، لكن يمكنك تصفح أقسامنا المتوفرة مثل: ' . implode( '، ', $available ) . " — أو أخبرني باسم المنتج مباشرة وسيسعد {$team_label} بخدمتك.";
        } else {
            $reply = "أهلاً بك! لم يتضح لي اسم المنتج أو القسم المطلوب تماماً، يمكنك كتابته بشكل أوضح وسيتابع معك {$team_label} إذا احتجت أي مساعدة.";
        }

        $res = self::make_result( $intent, $reply, $next_ctx, false );
        // Clarifying non-existent category MUST NEVER guess/return a category URL or ID.
        $res['category_id']   = null;
        $res['category_name'] = null;
        $res['category_url']  = null;
        return $res;
    }

    private static function execute_product_search_turn( $intent, $raw_message, $ctx, $config, $context_updated, $options = [] ) {
        if ( empty( $config['skills']['product_search'] ) && ! empty( $config ) ) {
            return self::make_result( $intent, 'البحث عن المنتجات غير متاح حالياً.', $ctx, false );
        }
        if ( ! class_exists( 'Service_Smart_Search' ) ) {
            return self::make_result( $intent, 'خدمة البحث عن المنتجات غير متاحة حالياً.', $ctx, false );
        }

        $options = is_array( $options ) ? $options : [];
        $search_args = array_merge( $ctx['filters'], [
            'category_id'           => $ctx['category_id'],
            'product_type'          => $ctx['product_type'],
            'gender'                => $ctx['gender'],
            'exclude_ids'           => $ctx['shown_product_ids'],
            'synonym_terms'         => (array) ( $options['synonym_terms'] ?? [] ),
            'strict_synonym_filter' => ! empty( $options['strict_synonym_filter'] ),
        ] );

        $search_res = Service_Smart_Search::find_with_category_filters( $search_args, $raw_message, 10 );
        $products   = $search_res['products'] ?? [];
        $exact      = ! empty( $search_res['exact_match'] );
        $norm_search_message = self::normalize_ar( (string) $raw_message );
        if ( preg_match_all( '/(?<![\p{L}\p{N}])(?:[a-z]+\d+|\d+[a-z]+|\d{2,})(?![\p{L}\p{N}])/iu', $norm_search_message, $search_model_matches ) ) {
            $search_model_terms = array_map( [ __CLASS__, 'normalize_ar' ], (array) $search_model_matches[0] );
            $products = array_values( array_filter( (array) $products, function( $product ) use ( $search_model_terms ) {
                $identity = self::normalize_ar( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['sku'] ?? '' ) );
                foreach ( $search_model_terms as $model_term ) {
                    if ( self::contains_term( $identity, $model_term ) ) {
                        return true;
                    }
                }
                return false;
            } ) );
        }

        // Catalog-wide synonym rescue if a parent/synonym fallback yielded 0 inside strict category scope
        if ( empty( $products ) && ! empty( $options['synonym_terms'] ) ) {
            $needle = (string) ( $options['requested_label'] ?: $raw_message );
            $products = self::find_direct_products_for_unmatched_query( $needle, $raw_message, (array) $options['synonym_terms'] );
            $rescue_terms = [];
            $rescue_stop = [
                'اشتي', 'اريد', 'ابغى', 'ابغي', 'ابي', 'بدي', 'ودي', 'عايز', 'عاوز',
                'ابحث', 'بحث', 'عندكم', 'معاكم', 'عن', 'لي', 'لك', 'من', 'في', 'علي',
                'اصلي', 'اصليه', 'الاصلي', 'الاصليه', 'جديد', 'جديده', 'الجديد', 'الجديده',
            ];
            $rescue_category_terms = array_values( array_filter( [
                self::normalize_ar( (string) ( $ctx['product_type'] ?? '' ) ),
                self::normalize_ar( (string) ( $ctx['category_name'] ?? '' ) ),
            ] ) );
            foreach ( preg_split( '/\s+/u', self::normalize_ar( (string) $raw_message ), -1, PREG_SPLIT_NO_EMPTY ) as $rescue_term ) {
                if ( self::str_len( $rescue_term ) >= 3
                    && ! in_array( $rescue_term, $rescue_stop, true )
                    && ! in_array( $rescue_term, $rescue_category_terms, true ) ) {
                    $rescue_terms[] = $rescue_term;
                }
            }
            $rescue_terms = array_values( array_unique( $rescue_terms ) );
            if ( ! empty( $rescue_terms ) && empty( $ctx['filters']['brand'] ) && ! empty( $products ) ) {
                $products = array_values( array_filter( (array) $products, function( $product ) use ( $rescue_terms ) {
                    $identity = self::normalize_ar( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['sku'] ?? '' ) );
                    foreach ( $rescue_terms as $rescue_term ) {
                        if ( ! self::contains_term( $identity, $rescue_term ) ) {
                            return false;
                        }
                    }
                    return true;
                } ) );
            }
            // Preserve model boundaries even in the catalog-wide rescue path.
            $norm_rescue_query = self::normalize_ar( (string) $raw_message );
            if ( preg_match_all( '/(?<![\p{L}\p{N}])(?:[a-z]+\d+|\d+[a-z]+|\d{2,})(?![\p{L}\p{N}])/iu', $norm_rescue_query, $model_matches ) ) {
                $model_terms = array_map( [ __CLASS__, 'normalize_ar' ], (array) $model_matches[0] );
                $products = array_values( array_filter( (array) $products, function( $product ) use ( $model_terms ) {
                    $identity = self::normalize_ar( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['sku'] ?? '' ) );
                    foreach ( $model_terms as $model_term ) {
                        if ( self::contains_term( $identity, $model_term ) ) {
                            return true;
                        }
                    }
                    return false;
                } ) );
            }
        }

        if ( ! empty( $ctx['filters']['brand'] ) && ! empty( $products ) ) {
            $brand = self::normalize_ar( (string) $ctx['filters']['brand'] );
            $brand_aliases = [ $brand ];
            $brand_map = [
                'casio' => [ 'casio', 'كاسيو' ],
                'samsung' => [ 'samsung', 'سامسونج', 'جالكسي', 'galaxy' ],
                'apple' => [ 'apple', 'iphone', 'ايفون', 'ابل' ],
            ];
            if ( isset( $brand_map[ $brand ] ) ) {
                $brand_aliases = $brand_map[ $brand ];
            }
            $products = array_values( array_filter( $products, function( $product ) use ( $brand_aliases ) {
                $brand_blob = self::normalize_ar(
                    (string) ( $product['name'] ?? '' ) . ' ' .
                    (string) ( $product['short_description'] ?? '' ) . ' ' .
                    (string) ( $product['description'] ?? '' ) . ' ' .
                    implode( ' ', (array) ( $product['tags'] ?? [] ) )
                );
                foreach ( $brand_aliases as $alias ) {
                    if ( self::contains_term( $brand_blob, self::normalize_ar( $alias ) ) ) {
                        return true;
                    }
                }
                return false;
            } ) );
        }

        $soft_query_terms = [];
        $norm_soft_query = self::normalize_ar( (string) $raw_message );
        foreach ( [ 'اصلي', 'اصليه', 'جديد', 'جديده' ] as $soft_query_term ) {
            if ( self::contains_term( $norm_soft_query, $soft_query_term ) ) {
                $soft_query_terms[] = $soft_query_term;
            }
        }
        if ( ! empty( $soft_query_terms ) && count( $products ) > 1 ) {
            usort( $products, function( $a, $b ) use ( $soft_query_terms ) {
                $a_blob = self::normalize_ar( (string) ( $a['name'] ?? '' ) );
                $b_blob = self::normalize_ar( (string) ( $b['name'] ?? '' ) );
                $a_hit = 0;
                $b_hit = 0;
                foreach ( $soft_query_terms as $soft_query_term ) {
                    $a_hit += self::contains_term( $a_blob, $soft_query_term ) ? 1 : 0;
                    $b_hit += self::contains_term( $b_blob, $soft_query_term ) ? 1 : 0;
                }
                return $b_hit <=> $a_hit;
            } );
        }

        if ( empty( $products ) ) {
            $filter_summary = self::describe_filters( $ctx['filters'] );
            $cat_label      = (string) ( $ctx['category_name'] ?? $ctx['product_type'] ?? 'هذا القسم' );
            $link_line      = ! empty( $ctx['category_url'] ) ? "\n\n🔗 تصفح كامل قسم {$cat_label}: " . $ctx['category_url'] : '';
            $reply = 'لم أجد حالياً منتجات متوفرة في ' . $cat_label
                . ( '' !== $filter_summary ? ' مطابقة لـ (' . $filter_summary . ')' : '' )
                . '. هل ترغب في تجربة مواصفات أخرى؟'
                . $link_line;
            $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
            $ctx['last_product_ids'] = [];
            $ctx['last_intent']      = $intent;
            $ctx['last_reply_hash']  = md5( $reply );
            return self::make_result( $intent, $reply, $ctx, $context_updated, [], [
                'matched_via_synonym' => ! empty( $options['matched_via_synonym'] ),
                'fallback_to_parent'  => ! empty( $options['fallback_to_parent'] ),
                'product_not_found'   => ! empty( $options['matched_via_synonym'] ),
            ] );
        }

        $candidate_ids = [];
        foreach ( $products as $cp ) {
            $cid = (int) ( $cp['id'] ?? 0 );
            if ( $cid > 0 && ! in_array( $cid, $candidate_ids, true ) ) {
                $candidate_ids[] = $cid;
            }
            if ( count( $candidate_ids ) >= 12 ) {
                break;
            }
        }
        $listed = array_slice( $products, 0, 3 );
        $shown_now = [];
        foreach ( $listed as $p ) {
            $pid = (int) ( $p['id'] ?? 0 );
            if ( $pid > 0 ) {
                $shown_now[] = $pid;
                if ( ! in_array( $pid, $ctx['shown_product_ids'], true ) ) {
                    $ctx['shown_product_ids'][] = $pid;
                }
            }
        }
        $ctx['last_product_ids']      = $shown_now;
        $ctx['candidate_product_ids'] = ! empty( $candidate_ids ) ? $candidate_ids : $shown_now;
        $ctx['last_result_mode']      = 'search';
        $ctx['sort_by']               = (string) ( $ctx['filters']['sort_by'] ?? $ctx['sort_by'] ?? 'relevance' );
        $ctx['last_intent']           = $intent;

        $reply = self::format_product_list_reply( $listed, $ctx, $config, $exact, count( $products ) > count( $listed ), false, $options );
        $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
        $ctx['last_reply_hash']  = md5( $reply );
        return self::make_result( $intent, $reply, $ctx, $context_updated, $listed, [
            'matched_via_synonym'   => ! empty( $options['matched_via_synonym'] ),
            'fallback_to_parent'    => ! empty( $options['fallback_to_parent'] ),
            'recommendation_reason' => ! empty( $listed[0]['recommendation_reasons'] ) ? implode( '، ', (array) $listed[0]['recommendation_reasons'] ) : '',
            'active_sort'           => $ctx['sort_by'],
            'display_mode'          => $ctx['display_mode'],
        ] );
    }

    private static function handle_more_products_turn( $ctx, $config ) {
        if ( ! self::has_active_context( $ctx ) ) {
            return self::make_result(
                self::INTENT_MORE_PRODUCTS,
                'أخبرني أولاً بنوع المنتج أو التصنيف الذي تبحث عنه وسأعرض لك الخيارات المتاحة.',
                $ctx,
                false,
                []
            );
        }

        if ( ! empty( $ctx['last_need_profile'] ) ) {
            self::ensure_unified_search_loaded();
            if ( class_exists( 'SA_Unified_Product_Search' ) ) {
                return SA_Unified_Product_Search::continue_more( $ctx, $config );
            }
        }

        if ( ! class_exists( 'Service_Smart_Search' ) ) {
            return self::make_result( self::INTENT_MORE_PRODUCTS, 'خدمة البحث غير متاحة حالياً.', $ctx, false, [] );
        }

        $ctx_avail   = (string) ( $ctx['product_availability'] ?? '' );
        $is_alt_mode = ( 'alternatives' === ( $ctx['last_result_mode'] ?? '' ) || in_array( $ctx_avail, [ 'out_of_stock', 'not_found' ], true ) );

        // If we already have saved candidate IDs (e.g. from category alternatives), paginate unshown saved candidates first via live hydration.
        $products = [];
        $exact_match = false;
        if ( ! empty( $ctx['candidate_product_ids'] ) && method_exists( 'Service_Smart_Search', 'hydrate_and_sort_saved_products' ) ) {
            $remaining_ids = array_values( array_diff(
                array_map( 'intval', (array) $ctx['candidate_product_ids'] ),
                array_map( 'intval', (array) ( $ctx['shown_product_ids'] ?? [] ) )
            ) );
            if ( ! empty( $remaining_ids ) ) {
                $products = Service_Smart_Search::hydrate_and_sort_saved_products(
                    $remaining_ids,
                    (string) ( $ctx['sort_by'] ?? 'relevance' ),
                    [
                        'mark_alternative'  => $is_alt_mode,
                        'requested_product' => (string) ( $ctx['requested_product'] ?? '' ),
                    ]
                );
            }
        }

        if ( empty( $products ) && ! $is_alt_mode ) {
            $search_args = array_merge( $ctx['filters'], [
                'category_id'  => $ctx['category_id'],
                'product_type' => $ctx['product_type'],
                'gender'       => $ctx['gender'],
                'exclude_ids'  => $ctx['shown_product_ids'],
            ] );

            $search_res  = Service_Smart_Search::find_with_category_filters( $search_args, '', 10 );
            $products    = $search_res['products'] ?? [];
            $exact_match = ! empty( $search_res['exact_match'] );

            // Enforce strict exclusion of all already-shown product IDs.
            if ( ! empty( $ctx['shown_product_ids'] ) ) {
                $products = Service_Smart_Search::exclude_ids( $products, $ctx['shown_product_ids'] );
            }
        }

        if ( empty( $products ) ) {
            $link_hint = ! empty( $ctx['category_url'] )
                ? "\n\n🔗 يمكنك تصفح القسم كاملاً عبر الرابط: " . $ctx['category_url']
                : '';
            $reply = 'لا توجد منتجات إضافية مطابقة لبحثك الحالي غير التي عرضتها لك.' . $link_hint . "\nهل تود تعديل المواصفات أو البحث في قسم آخر؟";
            $ctx['last_intent'] = self::INTENT_MORE_PRODUCTS;
            return self::make_result( self::INTENT_MORE_PRODUCTS, $reply, $ctx, false, [] );
        }

        $listed = array_slice( $products, 0, 3 );
        $new_ids = [];
        foreach ( $listed as $p ) {
            $pid = (int) ( $p['id'] ?? 0 );
            if ( $pid > 0 ) {
                $new_ids[] = $pid;
                if ( ! in_array( $pid, $ctx['shown_product_ids'], true ) ) {
                    $ctx['shown_product_ids'][] = $pid;
                }
            }
        }
        $ctx['last_product_ids'] = $new_ids;
        $ctx['last_intent']      = self::INTENT_MORE_PRODUCTS;

        $reply = self::format_product_list_reply( $listed, $ctx, $config, $exact_match, count( $products ) > count( $listed ), true );
        $extra = [];
        if ( $is_alt_mode ) {
            $extra['product_not_found'] = true;
            $extra['alternatives']      = $listed;
        }
        return self::make_result( self::INTENT_MORE_PRODUCTS, $reply, $ctx, true, $listed, $extra );
    }

    private static function handle_compare_turn( $ctx ) {
        $ids = $ctx['last_product_ids'] ?? [];
        if ( count( $ids ) < 2 || ! class_exists( 'Service_Smart_Search' ) ) {
            $ctx['last_intent'] = self::INTENT_PRODUCT_COMPARE;
            return self::make_result(
                self::INTENT_PRODUCT_COMPARE,
                'للمقارنة أحتاج إلى عرض منتجين على الأقل من بحثك الحالي أولاً. أخبرني بما تبحث عنه لأعرض لك الخيارات ثم نقارن بينها.',
                $ctx,
                false,
                []
            );
        }

        $products = Service_Smart_Search::compare_products( $ids, 3 );
        $rows     = Service_Smart_Search::comparison_summary( $products );
        if ( count( $rows ) < 2 ) {
            $ctx['last_intent'] = self::INTENT_PRODUCT_COMPARE;
            return self::make_result(
                self::INTENT_PRODUCT_COMPARE,
                'لم تتوفر بيانات كافية لمنتجين على الأقل للمقارنة حالياً. هل تود رؤية خيارات أخرى؟',
                $ctx,
                false,
                []
            );
        }

        $lines = [ '📊 *مقارنة المنتجات المختارة:*' ];
        foreach ( $rows as $idx => $item ) {
            $parts = [
                ( $idx + 1 ) . ') *' . $item['name'] . '*',
                'السعر: ' . ( '' !== $item['price'] ? $item['price'] : 'غير محدد' ),
                'الحالة: ' . $item['stock'],
            ];
            if ( ! empty( $item['brand'] ) ) $parts[] = 'العلامة: ' . $item['brand'];
            if ( ! empty( $item['attributes'] ) ) $parts[] = implode( '، ', $item['attributes'] );
            if ( (float) $item['rating'] > 0 ) $parts[] = 'التقييم: ' . number_format( (float) $item['rating'], 1 );
            $lines[] = implode( "\n", $parts );
        }
        $lines[] = 'أيّاً منها تفضل حسب السعر أو المواصفات؟';

        $ctx['last_intent'] = self::INTENT_PRODUCT_COMPARE;
        return self::make_result( self::INTENT_PRODUCT_COMPARE, implode( "\n\n", $lines ), $ctx, false, $products );
    }

    private static function handle_product_details_turn( $raw_message, $norm, $ctx ) {
        $ids = $ctx['last_product_ids'] ?? [];
        if ( empty( $ids ) || ! function_exists( 'wc_get_product' ) ) {
            $ctx['last_intent'] = self::INTENT_PRODUCT_DETAILS;
            return self::make_result(
                self::INTENT_PRODUCT_DETAILS,
                'أي منتج تقصده تحديداً؟ اذكر اسمه أو اطلب عرض المنتجات أولاً لأعطيك سعره ومواصفاته الكاملة.',
                $ctx,
                false,
                []
            );
        }

        $target_idx = 0;
        if ( preg_match( '/(?:الثاني|ثاني|رقم\s*2|\b2\b)/iu', $norm ) && isset( $ids[1] ) ) {
            $target_idx = 1;
        } elseif ( preg_match( '/(?:الثالث|ثالث|رقم\s*3|\b3\b)/iu', $norm ) && isset( $ids[2] ) ) {
            $target_idx = 2;
        }

        $target_id = (int) ( $ids[ $target_idx ] ?? $ids[0] );
        $product   = wc_get_product( $target_id );
        if ( ! $product || ( method_exists( $product, 'is_visible' ) && ! $product->is_visible() ) ) {
            return self::make_result(
                self::INTENT_PRODUCT_DETAILS,
                'تعذر الوصول لبيانات هذا المنتج حالياً في المتجر.',
                $ctx,
                false,
                []
            );
        }

        $name     = (string) $product->get_name();
        $price    = wp_strip_all_tags( (string) $product->get_price_html() );
        if ( '' === trim( $price ) ) {
            $num = (float) $product->get_price();
            $curr = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
            $price = $num > 0 ? trim( $num . ' ' . $curr ) : 'غير محدد';
        }
        $in_stock = method_exists( $product, 'is_in_stock' ) ? $product->is_in_stock() : true;
        $desc     = trim( wp_strip_all_tags( (string) $product->get_short_description() ) );
        $url      = function_exists( 'get_permalink' ) ? esc_url_raw( (string) get_permalink( $target_id ) ) : '';

        $attr_lines = [];
        if ( method_exists( $product, 'get_attributes' ) ) {
            foreach ( (array) $product->get_attributes() as $attr ) {
                if ( ! is_object( $attr ) || ! method_exists( $attr, 'get_options' ) ) continue;
                $label = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $attr->get_name() ) : $attr->get_name();
                $vals  = [];
                foreach ( (array) $attr->get_options() as $opt ) {
                    if ( is_numeric( $opt ) && function_exists( 'get_term' ) ) {
                        $t = get_term( (int) $opt );
                        $vals[] = ( $t && ! is_wp_error( $t ) ) ? $t->name : (string) $opt;
                    } else {
                        $vals[] = (string) $opt;
                    }
                }
                if ( $vals ) {
                    $attr_lines[] = $label . ': ' . implode( '، ', array_unique( $vals ) );
                }
            }
        }

        $lines = [
            '🔎 *' . $name . '*',
            '💰 السعر: ' . $price,
            '📦 التوفر: ' . ( $in_stock ? 'متوفر حالياً' : 'غير متوفر حالياً' ),
        ];
        if ( $attr_lines ) $lines[] = '✨ المواصفات: ' . implode( ' | ', $attr_lines );
        if ( '' !== $desc ) $lines[] = $desc;
        if ( '' !== $url ) $lines[] = '🔗 ' . $url;
        $lines[] = 'هل ترغب في مقارنته مع منتج آخر أم عرض المزيد؟';

        $img_bundle  = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) )
            ? Service_Smart_Search::resolve_product_image_urls( $product, 'large' )
            : [ 'primary' => '', 'images' => [] ];
        $image_url   = $img_bundle['primary'];
        $pricing     = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_effective_prices' ) )
            ? Service_Smart_Search::resolve_effective_prices( $product )
            : [ 'price_numeric' => (float) $product->get_price(), 'price_formatted' => $price, 'currency' => ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ) ];
        $price_num   = $pricing['price_numeric'];
        $currency    = $pricing['currency'];

        $ctx['last_intent'] = self::INTENT_PRODUCT_DETAILS;
        return self::make_result(
            self::INTENT_PRODUCT_DETAILS,
            implode( "\n", $lines ),
            $ctx,
            false,
            [
                [
                    'id'                => $target_id,
                    'name'              => $name,
                    'price'             => '' !== $price ? $price : $pricing['price_formatted'],
                    'price_numeric'     => $price_num,
                    'currency'          => $currency,
                    'short_description' => $desc,
                    'image'             => $image_url,
                    'images'            => $img_bundle['images'],
                    'url'               => $url,
                ],
            ]
        );
    }

    private static function format_product_list_reply( $listed, $ctx, $config, $exact_match, $has_more, $is_more_page = false, $options = [] ) {
        $options         = is_array( $options ) ? $options : [];
        $reply_mode      = $config['reply_mode'] ?? 'single_link';
        $force_multi     = ! empty( $options['force_multi_link'] );
        $send_all_links  = ( 'multi_link' === $reply_mode ) || $force_multi;
        $matched_syn     = ! empty( $options['matched_via_synonym'] );
        $parent_fallback = ! empty( $options['fallback_to_parent'] );
        $direct_fallback = ! empty( $options['direct_fallback'] );
        $requested_label = trim( (string) ( $options['requested_label'] ?? $ctx['product_type'] ?? '' ) );
        $filter_desc     = self::describe_filters( $ctx['filters'] );
        $cat_label       = (string) ( $ctx['category_name'] ?? $ctx['product_type'] ?? 'المنتجات' );

        $cat_id       = (int) ( $ctx['category_id'] ?? 0 );
        $custom_intro = ( ! $is_more_page && $cat_id > 0 && class_exists( 'SA_Category_Response_Template_Generator' ) && method_exists( 'SA_Category_Response_Template_Generator', 'render_enabled_category_intro' ) )
            ? SA_Category_Response_Template_Generator::render_enabled_category_intro( $cat_id, [
                'category_name'  => $cat_label,
                'product_count'  => count( $listed ),
                'category_url'   => (string) ( $ctx['category_url'] ?? '' ),
                'active_filters' => $filter_desc,
                'budget'         => (string) ( $ctx['filters']['budget_max'] ?? '' ),
            ] )
            : '';

        if ( $is_more_page ) {
            $intro = 'إليك منتجات إضافية في ' . $cat_label . ( '' !== $filter_desc ? ' (' . $filter_desc . ')' : '' ) . ':';
        } elseif ( $direct_fallback ) {
            $intro = 'بحثنا لك عن «' . ( '' !== $requested_label ? $requested_label : $cat_label ) . '» وما يطابقه في المتجر، وإليك أبرز الخيارات المتوفرة:';
        } elseif ( ( $matched_syn || $parent_fallback ) && '' !== $requested_label && self::normalize_ar( $cat_label ) !== self::normalize_ar( $requested_label ) ) {
            $intro = ( class_exists( 'SA_Category_Response_Template_Generator' ) && method_exists( 'SA_Category_Response_Template_Generator', 'render_nearest_category_message' ) )
                ? SA_Category_Response_Template_Generator::render_nearest_category_message( $requested_label, $cat_label )
                : ( 'لم يتوفر تصنيف باسم «' . $requested_label . '» مباشرة، ولكن وجدنا لك الأقرب تحت «' . $cat_label . '» مع أبرز الخيارات المتوفرة:' );
        } elseif ( '' !== $custom_intro ) {
            $intro = $custom_intro;
        } elseif ( $exact_match ) {
            $intro = 'إليك أبرز الخيارات المتوفرة في ' . $cat_label . ( '' !== $filter_desc ? ' (' . $filter_desc . ')' : '' ) . ':';
        } else {
            $intro = 'أقرب الخيارات المتوفرة في ' . $cat_label . ( '' !== $filter_desc ? ' (مع مراعاة: ' . $filter_desc . ')' : '' ) . ':';
        }

        $lines = [ $intro ];
        $first = true;
        foreach ( $listed as $p ) {
            $name  = (string) ( $p['name'] ?? 'منتج' );
            $price = (string) ( $p['price'] ?? '' );
            $url   = esc_url_raw( rawurldecode( (string) ( $p['url'] ?? '' ) ) );

            $line = '• ' . $name;
            if ( '' !== $price ) {
                $line .= ' — ' . $price;
            }
            if ( $send_all_links ) {
                if ( '' !== $url ) {
                    $line .= "\n" . $url;
                }
            } elseif ( 'single_link' === $reply_mode ) {
                if ( $first && '' !== $url ) {
                    $line .= "\n" . $url;
                    $first = false;
                }
            }
            $lines[] = $line;
        }

        if ( count( $listed ) >= 2 && $has_more ) {
            $lines[] = 'يمكنك كتابة «أرسل المزيد» لخيارات إضافية، أو «قارن بينها» للمقارنة، أو تحديد صفة جديدة.';
        } elseif ( count( $listed ) >= 2 ) {
            $lines[] = 'يمكنك كتابة «قارن بينها» لمقارنتها أو السؤال عن تفاصيل أي منتج.';
        } else {
            $lines[] = 'هل ترغب في تفاصيل أكثر أو تعديل شروط البحث؟';
        }

        if ( ! $is_more_page && ! empty( $ctx['category_url'] ) && ! empty( $ctx['category_name'] ) ) {
            $lines[] = '🔗 رابط تصنيف ' . $ctx['category_name'] . ': ' . $ctx['category_url'];
        }

        return implode( "\n\n", $lines );
    }

    // -------------------------------------------------------------------------
    // Hierarchical & Anti-Duplication Helpers
    // -------------------------------------------------------------------------

    private static function make_result( $intent, $reply, $ctx, $context_updated, $products = [], $extra = [] ) {
        $ctx['context_updated_at'] = time();
        $extra = is_array( $extra ) ? $extra : [];

        $normalized_products = array_values( array_map( [ __CLASS__, 'normalize_contract_product' ], (array) $products ) );
        $raw_alternatives = array_key_exists( 'alternatives', $extra ) && is_array( $extra['alternatives'] )
            ? $extra['alternatives']
            : null;
        if ( null === $raw_alternatives ) {
            $raw_alternatives = ! empty( $extra['product_not_found'] ) ? $normalized_products : [];
        } else {
            $raw_alternatives = array_values( array_map( [ __CLASS__, 'normalize_contract_product' ], $raw_alternatives ) );
        }

        $requested_product = (string) ( $extra['requested_product'] ?? $extra['requested_product_name'] ?? $ctx['requested_product'] ?? '' );
        $availability      = (string) ( $extra['product_availability'] ?? $ctx['product_availability'] ?? '' );
        if ( '' === $availability ) {
            if ( ! empty( $extra['exact_product_matched'] ) ) {
                $availability = 'in_stock';
            } elseif ( ! empty( $extra['product_not_found'] ) ) {
                $availability = 'not_found';
            }
        }
        $product_found = array_key_exists( 'product_found', $extra )
            ? $extra['product_found']
            : ( '' !== $availability ? ( 'not_found' !== $availability ) : ( ! empty( $extra['exact_product_matched'] ) ? true : null ) );

        $category_card  = $extra['category_card'] ?? null;
        $category_image = (string) ( $extra['category_image'] ?? ( is_array( $category_card ) ? ( $category_card['image'] ?? '' ) : ( $ctx['category_image'] ?? '' ) ) );

        $base = [
            'handled'              => true,
            'intent'               => $intent,
            'reply'                => $reply,
            'category_id'          => $ctx['category_id'] ?? null,
            'category_name'        => $ctx['category_name'] ?? null,
            'category_url'         => $ctx['category_url'] ?? null,
            'category_image'       => $category_image,
            'parent_category_id'   => $ctx['parent_category_id'] ?? null,
            'parent_category_name' => $ctx['parent_category_name'] ?? null,
            'category_path'        => $ctx['category_path'] ?? null,
            'category_level'       => (int) ( $ctx['category_level'] ?? 0 ),
            'clarification_needed' => ! empty( $ctx['clarification_needed'] ),
            'candidates'           => $ctx['ambiguous_candidates'] ?? [],
            'product_type'         => $ctx['product_type'] ?? null,
            'gender'               => $ctx['gender'] ?? null,
            'filters'              => $ctx['filters'] ?? [],
            'requested_product'    => $requested_product,
            'requested_product_name' => $requested_product,
            'product_found'        => $product_found,
            'product_availability' => $availability,
            'alternatives'         => $raw_alternatives,
            'alternatives_count'   => count( $raw_alternatives ),
            'recommendation_reason'=> (string) ( $extra['recommendation_reason'] ?? $ctx['recommendation_reason'] ?? '' ),
            'sort_options'         => [ 'relevance', 'price_asc', 'rating_desc', 'sales_desc', 'newest' ],
            'display_options'      => [ 'cards', 'compact_list', 'text' ],
            'active_sort'          => (string) ( $extra['active_sort'] ?? $ctx['sort_by'] ?? 'relevance' ),
            'display_mode'         => (string) ( $extra['display_mode'] ?? $ctx['display_mode'] ?? 'cards' ),
            'context_updated'      => (bool) $context_updated,
            'active_context'       => $ctx,
            'products'             => $normalized_products,
        ];
        if ( ! empty( $extra ) ) {
            foreach ( $extra as $k => $v ) {
                if ( in_array( $k, [ 'alternatives', 'alternatives_count', 'products' ], true ) ) {
                    continue;
                }
                $base[ $k ] = $v;
            }
        }
        return $base;
    }

    private static function normalize_contract_product( $p ) {
        if ( ! is_array( $p ) ) {
            return $p;
        }
        $pid = absint( $p['product_id'] ?? $p['id'] ?? 0 );
        $in_stock = array_key_exists( 'in_stock', $p )
            ? (bool) $p['in_stock']
            : ( array_key_exists( 'is_in_stock', $p ) ? (bool) $p['is_in_stock'] : true );
        $p['id']              = $pid;
        $p['product_id']      = $pid;
        $p['in_stock']        = $in_stock;
        $p['stock_status']    = (string) ( $p['stock_status'] ?? ( $in_stock ? 'instock' : 'outofstock' ) );
        $p['relevance_score'] = isset( $p['relevance_score'] ) ? (int) $p['relevance_score'] : (int) ( $p['alternative_score'] ?? $p['recommendation_score'] ?? 0 );
        $p['is_alternative']  = ! empty( $p['is_alternative'] ) || ! empty( $p['alternative_for'] );
        $p['alternative_reasons'] = array_values( array_filter( (array) ( $p['alternative_reasons'] ?? [] ), 'is_scalar' ) );
        return $p;
    }

    private static function apply_term_to_context( $ctx, $term ) {
        if ( ! is_array( $term ) ) {
            $ctx['category_id']          = null;
            $ctx['category_name']        = null;
            $ctx['category_url']         = null;
            $ctx['category_image']       = '';
            $ctx['parent_category_id']   = null;
            $ctx['parent_category_name'] = null;
            $ctx['category_path']        = null;
            $ctx['category_level']       = 0;
            return $ctx;
        }
        $ctx['category_id']          = isset( $term['term_id'] ) ? (int) $term['term_id'] : null;
        $ctx['category_name']        = $term['name'] ?? null;
        $ctx['category_url']         = $term['url'] ?? null;
        $ctx['category_image']       = (string) ( $term['image'] ?? '' );
        $pid                         = isset( $term['parent_id'] ) ? (int) $term['parent_id'] : 0;
        $ctx['parent_category_id']   = $pid > 0 ? $pid : null;
        $ctx['parent_category_name'] = ! empty( $term['parent_name'] ) ? (string) $term['parent_name'] : null;
        $ctx['category_path']        = ! empty( $term['category_path'] ) ? (string) $term['category_path'] : ( $term['name'] ?? null );
        $ctx['category_level']       = (int) ( $term['category_level'] ?? ( $pid > 0 ? 1 : 0 ) );
        return $ctx;
    }

    private static function build_ambiguous_category_result( $candidates, $ctx ) {
        $labels = [];
        foreach ( array_slice( $candidates, 0, 4 ) as $c ) {
            $lbl = (string) ( $c['name'] ?? '' );
            if ( ! empty( $c['parent_name'] ) ) {
                $lbl .= ' (ضمن ' . $c['parent_name'] . ')';
            }
            if ( '' !== $lbl ) {
                $labels[] = $lbl;
            }
        }
        $next_ctx = $ctx;
        $next_ctx['ambiguous_candidates'] = array_slice( $candidates, 0, 4 );
        $next_ctx['clarification_needed'] = true;
        $next_ctx['category_id']          = null;
        $next_ctx['category_name']        = null;
        $next_ctx['category_url']         = null;
        $next_ctx['last_intent']          = self::INTENT_CATEGORY_BROWSE;

        $reply = 'تتوفر عدة تصنيفات قريبة من طلبك: ' . implode( '، ', $labels ) . '. أيّاً منها تقصد تحديداً لأرسل لك الرابط المناسب؟';
        $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
        $next_ctx['last_reply_hash'] = md5( $reply );

        return self::make_result( self::INTENT_CATEGORY_BROWSE, $reply, $next_ctx, true );
    }

    private static function match_ambiguous_candidate( $norm, $candidates ) {
        if ( preg_match( '/^(?:1|الاول|الأول)$/iu', $norm ) && isset( $candidates[0] ) ) {
            return $candidates[0];
        }
        if ( preg_match( '/^(?:2|الثاني)$/iu', $norm ) && isset( $candidates[1] ) ) {
            return $candidates[1];
        }
        if ( preg_match( '/^(?:3|الثالث)$/iu', $norm ) && isset( $candidates[2] ) ) {
            return $candidates[2];
        }
        if ( preg_match( '/^(?:4|الرابع)$/iu', $norm ) && isset( $candidates[3] ) ) {
            return $candidates[3];
        }

        $best = null;
        $best_score = 0;
        foreach ( $candidates as $cand ) {
            $cn = self::normalize_ar( (string) ( $cand['name'] ?? '' ) );
            $pn = self::normalize_ar( (string) ( $cand['parent_name'] ?? '' ) );
            if ( '' === $cn ) continue;
            $s = 0;
            if ( $cn === $norm ) {
                $s += 100;
            } elseif ( self::contains_term( $norm, $cn ) || self::contains_term( $cn, $norm ) ) {
                $s += 70;
            } elseif ( '' !== $pn && self::contains_term( $norm, $pn ) ) {
                $s += 50;
            } else {
                foreach ( preg_split( '/\s+/u', $norm ) as $tok ) {
                    if ( self::str_len( $tok ) >= 3 && self::contains_term( $cn . ' ' . $pn, $tok ) ) {
                        $s += 40;
                    }
                }
            }
            if ( $s > $best_score ) {
                $best_score = $s;
                $best = $cand;
            }
        }
        return $best_score >= 40 ? $best : null;
    }

    private static function strip_shopping_lead_words( $norm ) {
        $stripped = preg_replace( '/^(?:و\s*)?(?:ابحث\s+لي\s+عن|أبحث\s+لي\s+عن|ابحث\s+عن|أبحث\s+عن|اشتي|ابغى|ابغي|ابي|بدي|ودي|عايز|عاوز|اريد|عندكم|معاكم|هل يوجد عندكم|هل يوجد|تبيعون|تبيعو|متوفر عندكم|ارسل لي|ارسل)\s+/iu', '', $norm );
        return trim( (string) $stripped );
    }

    private static function find_direct_products_for_unmatched_query( $needle, $raw_message, $synonym_terms = [], $filters = [] ) {
        $needle = trim( (string) $needle );
        if ( '' === $needle ) {
            return [];
        }
        self::ensure_tree_resolver_loaded();
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' )
            && method_exists( 'SA_Taxonomy_Tree_Resolver', 'is_non_shopping_chatter_or_address' )
            && SA_Taxonomy_Tree_Resolver::is_non_shopping_chatter_or_address( $raw_message, $needle ) ) {
            return [];
        }

        $budget_max = ( isset( $filters['budget_max'] ) && is_numeric( $filters['budget_max'] ) && (float) $filters['budget_max'] > 0 )
            ? (float) $filters['budget_max']
            : null;

        $noise_terms = [
            'علي', 'الي', 'من', 'عن', 'في', 'مع', 'هذا', 'هذه', 'هذي', 'يعني', 'انتبه',
            'صوره', 'صور', 'بالطبيعه', 'طبيعه', 'حقيقه', 'ممكن', 'سمحت', 'طيب', 'شكرا',
            'سلام', 'سلامه', 'كبير', 'كبيره', 'صغير', 'صغيره', 'صغار', 'طويل', 'عريض',
            'جوار', 'شارع', 'حاره', 'جسر', 'غير', 'رئيك', 'رايك', 'اسيت', 'منكم',
            'شيء', 'شئ', 'شي', 'حاجه', 'غرض', 'اغراض', 'اغراضي', 'بحدود', 'حدود', 'تحت', 'اقل', 'ميزانيه', 'ريال', 'رس',
            'hola', 'quiero', 'mas', 'informacion', 'more', 'info', 'photo', 'picture',
        ];
        $needle_tokens = array_values( array_diff(
            preg_split( '/\s+/u', self::normalize_ar( $needle ), -1, PREG_SPLIT_NO_EMPTY ),
            array_merge( $noise_terms, [ 'اصلي', 'اصليه', 'الاصلي', 'الاصليه', 'جديد', 'جديده', 'الجديد', 'الجديده', 'لي', 'عن' ] )
        ) );
        $needle_tokens = array_values( array_filter( $needle_tokens, function( $t ) {
            return ! preg_match( '/^\d+(?:\.\d+)?$/', (string) $t ) || preg_match( '/^\d{1,3}$/', (string) $t );
        } ) );
        $has_substantive_token = false;
        foreach ( $needle_tokens as $nt ) {
            if ( self::str_len( $nt ) >= 3 || preg_match( '/^(?:\d{1,3}|[a-z]+\d+|\d+[a-z]+)$/i', (string) $nt ) ) {
                $has_substantive_token = true;
                break;
            }
        }
        if ( ! $has_substantive_token && empty( $synonym_terms ) ) {
            return [];
        }

        if ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'find_by_name_contains' ) ) {
            $clean_needle = ! empty( $needle_tokens ) ? implode( ' ', $needle_tokens ) : $needle;
            $found = Service_Smart_Search::find_by_name_contains( $clean_needle, 5, [
                'synonym_terms' => (array) $synonym_terms,
                'budget_max'    => $budget_max,
                'budget_sort'   => $filters['budget_sort'] ?? null,
            ] );
            if ( ! empty( $found ) ) {
                return $found;
            }
        }
        if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'get_permalink' ) ) {
            return [];
        }
        $variants = array_merge( [ implode( ' ', $needle_tokens ) ], $needle_tokens, (array) $synonym_terms );
        $bilingual = self::bilingual_token_aliases_map();
        foreach ( $needle_tokens as $tk ) {
            $tk_norm = self::normalize_ar( (string) $tk );
            if ( isset( $bilingual[ $tk_norm ] ) ) {
                $variants = array_merge( $variants, $bilingual[ $tk_norm ] );
            }
            if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                $variants = array_merge( $variants, SA_Taxonomy_Tree_Resolver::stem_variants( $tk ) );
            }
        }
        $variants = array_values( array_unique( array_diff( array_filter( array_map( function( $v ) {
            return self::normalize_ar( (string) $v );
        }, $variants ) ), $noise_terms ) ) );
        if ( empty( $variants ) ) {
            return [];
        }
        $all = wc_get_products( [
            'status'       => 'publish',
            'limit'        => 60,
            'return'       => 'objects',
            'stock_status' => 'instock',
        ] );
        if ( ! is_array( $all ) ) {
            return [];
        }
        $matched   = [];
        $seen_keys = [];
        foreach ( $all as $p ) {
            if ( ! is_object( $p ) ) continue;
            if ( method_exists( $p, 'is_type' ) && $p->is_type( 'variation' ) ) continue;
            if ( method_exists( $p, 'is_visible' ) && ! $p->is_visible() ) continue;
            if ( method_exists( $p, 'is_in_stock' ) && ! $p->is_in_stock() ) continue;
            $pprice = method_exists( $p, 'get_price' ) ? (float) $p->get_price() : 0.0;
            if ( $pprice <= 0 || ( null !== $budget_max && $pprice > $budget_max ) ) {
                continue;
            }
            $pname = self::normalize_ar( (string) $p->get_name() );
            $psku  = method_exists( $p, 'get_sku' ) ? trim( (string) $p->get_sku() ) : '';
            $dkey  = '' !== $psku ? ( 'sku:' . strtolower( $psku ) ) : ( 'name:' . $pname );
            if ( isset( $seen_keys[ $dkey ] ) ) {
                continue;
            }
            $pdesc = self::normalize_ar(
                ( method_exists( $p, 'get_short_description' ) ? (string) $p->get_short_description() : '' )
                . ' ' . ( method_exists( $p, 'get_description' ) ? wp_strip_all_tags( (string) $p->get_description() ) : '' )
            );
            $hit_score  = 0;
            $title_hits = 0;
            foreach ( $variants as $v ) {
                if ( '' === $v || ( self::str_len( $v ) < 3 && ! preg_match( '/^\d{1,3}$/', $v ) ) ) {
                    continue;
                }
                if ( self::contains_term( $pname, $v ) ) {
                    $hit_score += ( false !== strpos( $v, ' ' ) ? 140 : 70 );
                    $title_hits++;
                } elseif ( self::contains_term( $pdesc, $v ) ) {
                    $hit_score += ( false !== strpos( $v, ' ' ) ? 45 : 20 );
                }
            }
            if ( count( $needle_tokens ) >= 2 && 0 === $title_hits ) {
                continue;
            }
            if ( $hit_score > 0 ) {
                $seen_keys[ $dkey ] = true;
                if ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'enrich_product_card' ) ) {
                    $item = Service_Smart_Search::enrich_product_card( $p );
                    if ( is_array( $item ) ) {
                        $item['_hit_score'] = $hit_score;
                        $matched[] = $item;
                        continue;
                    }
                }
                $pid = (int) $p->get_id();
                $pricing = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_effective_prices' ) )
                    ? Service_Smart_Search::resolve_effective_prices( $p )
                    : [ 'price_numeric' => $pprice, 'price_formatted' => '', 'currency' => '' ];
                $price = wp_strip_all_tags( (string) $p->get_price_html() );
                if ( '' === trim( $price ) ) {
                    $price = $pricing['price_formatted'];
                }
                $img_bundle = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) )
                    ? Service_Smart_Search::resolve_product_image_urls( $p, 'large' )
                    : [ 'primary' => '', 'images' => [] ];
                $matched[] = [
                    'id'                => $pid,
                    'name'              => (string) $p->get_name(),
                    'price'             => $price,
                    'price_numeric'     => $pricing['price_numeric'],
                    'currency'          => $pricing['currency'] ?: ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
                    'short_description' => trim( wp_strip_all_tags( (string) $p->get_short_description() ) ),
                    'image'             => $img_bundle['primary'],
                    'images'            => $img_bundle['images'],
                    'url'               => esc_url_raw( (string) get_permalink( $pid ) ),
                    '_hit_score'        => $hit_score,
                ];
            }
        }
        usort( $matched, function( $a, $b ) {
            return (int) ( $b['_hit_score'] ?? 0 ) <=> (int) ( $a['_hit_score'] ?? 0 );
        } );
        foreach ( $matched as &$m ) {
            unset( $m['_hit_score'] );
        }
        unset( $m );
        return array_slice( $matched, 0, 5 );
    }

    private static function build_direct_product_fallback_result( $needle, $products, $ctx, $config ) {
        $next_ctx = self::empty_context();
        $next_ctx['product_type']    = $needle;
        $next_ctx['last_reply_hash'] = $ctx['last_reply_hash'] ?? null;

        $listed = array_slice( $products, 0, 3 );
        $ids = [];
        foreach ( $listed as $p ) {
            $pid = (int) ( $p['id'] ?? 0 );
            if ( $pid > 0 ) {
                $ids[] = $pid;
                $next_ctx['shown_product_ids'][] = $pid;
            }
        }
        $next_ctx['last_product_ids'] = $ids;
        $next_ctx['last_intent']      = self::INTENT_PRODUCT_SEARCH;

        $single_exact = ( 1 === count( $listed ) );
        if ( $single_exact ) {
            $top = $listed[0];
            $reply = self::format_single_product_found_reply( $top );
            $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
            $next_ctx['last_reply_hash'] = md5( $reply );
            return self::make_result( self::INTENT_PRODUCT_SEARCH, $reply, $next_ctx, true, [ $top ], [
                'selected_product_id'    => (int) ( $top['id'] ?? 0 ),
                'exact_product_matched'  => true,
                'product_not_found'      => false,
                'requested_product_name' => $needle,
                'category_card'          => null,
                'matched_via_synonym'    => true,
            ] );
        }

        $reply = self::format_product_list_reply(
            $listed,
            $next_ctx,
            $config,
            true,
            count( $products ) > count( $listed ),
            false,
            [
                'force_multi_link' => true,
                'direct_fallback'  => true,
                'requested_label'  => $needle,
            ]
        );
        $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
        $next_ctx['last_reply_hash'] = md5( $reply );

        return self::make_result( self::INTENT_PRODUCT_SEARCH, $reply, $next_ctx, true, $listed, [
            'matched_via_synonym' => true,
        ] );
    }

    // -------------------------------------------------------------------------
    // Specific Named Product Detection & Found / Category+Alternatives Fallback
    // -------------------------------------------------------------------------

    private static function soft_modifier_tokens() {
        return [
            'اصلي', 'اصليه', 'الاصلي', 'الاصليه',
            'جديد', 'جديده', 'الجديد', 'الجديده',
            'مميز', 'مميزه', 'فاخر', 'فاخره', 'ممتاز', 'ممتازه',
        ];
    }

    private static function bilingual_token_aliases_map() {
        return [
            'فهرنهايت' => [ 'fahrenheit' ],
            'fahrenheit' => [ 'فهرنهايت' ],
            'ديور' => [ 'dior' ],
            'dior' => [ 'ديور' ],
            'شانيل' => [ 'chanel' ],
            'chanel' => [ 'شانيل' ],
            'سوفاج' => [ 'sauvage' ],
            'sauvage' => [ 'سوفاج' ],
            'افينتوس' => [ 'aventus' ],
            'aventus' => [ 'افينتوس' ],
            'كريد' => [ 'creed' ],
            'creed' => [ 'كريد' ],
            'سامسونج' => [ 'samsung', 'galaxy' ],
            'samsung' => [ 'سامسونج', 'جالكسي' ],
            'جالكسي' => [ 'galaxy', 'samsung' ],
            'galaxy' => [ 'جالكسي', 'سامسونج' ],
            'ايفون' => [ 'iphone', 'apple' ],
            'iphone' => [ 'ايفون' ],
            'ابل' => [ 'apple', 'iphone' ],
            'apple' => [ 'ابل', 'ايفون' ],
            'كاسيو' => [ 'casio' ],
            'casio' => [ 'كاسيو' ],
            'انكر' => [ 'anker' ],
            'anker' => [ 'انكر' ],
            'سوني' => [ 'sony' ],
            'sony' => [ 'سوني' ],
            'شاومي' => [ 'xiaomi' ],
            'xiaomi' => [ 'شاومي' ],
            'هواوي' => [ 'huawei' ],
            'huawei' => [ 'هواوي' ],
            'نايك' => [ 'nike' ],
            'nike' => [ 'نايك' ],
            'اديداس' => [ 'adidas' ],
            'adidas' => [ 'اديداس' ],
            'سكيتشرز' => [ 'skechers' ],
            'skechers' => [ 'سكيتشرز' ],
            'شاحن' => [ 'charger', 'chargers', 'شواحن' ],
            'شواحن' => [ 'charger', 'chargers', 'شاحن' ],
            'charger' => [ 'شاحن', 'شواحن' ],
            'ساعه' => [ 'watch', 'watches', 'ساعات' ],
            'ساعات' => [ 'watch', 'watches', 'ساعه' ],
            'watch' => [ 'ساعه', 'ساعات' ],
            'جوال' => [ 'phone', 'smartphone', 'موبايل', 'هاتف', 'جوالات' ],
            'phone' => [ 'جوال', 'هاتف', 'موبايل' ],
        ];
    }

    private static function extract_specific_product_request( $raw_message, $norm, $extracted, $allow_brand_when_no_term = false ) {
        $empty = [
            'tokens'          => [],
            'requested_name'  => '',
            'clean_name'      => '',
            'soft_modifiers'  => [],
            'required_tokens' => [],
            'subject_kind'    => '',
        ];
        // Strip Meta Click-to-WhatsApp Spanish/English/Arabic boilerplate and media captions before extracting product tokens.
        $sanitized_norm = trim( (string) preg_replace( '/(?:¡?hola!?\s*quiero\s+m[aá]s\s+informaci[oó]n|hello!?\s*i\s*want\s*more\s*info|مرحب[ااً]!?[.,،؛]*\s*(?:هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)|هل\s+يمكنني\s+الحصول\s+عل[ىي]\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)/iu', ' ', $norm ) );
        $clean_norm = self::strip_leading_conjunction_if_needed( $sanitized_norm );
        $raw_tokens = preg_split( '/\s+/u', $clean_norm, -1, PREG_SPLIT_NO_EMPTY );
        if ( empty( $raw_tokens ) ) {
            return $empty;
        }

        $explained = [
            'في', 'من', 'علي', 'على', 'عن', 'و', 'ال', 'مع', 'ل', 'ام', 'او', 'ولا', 'هل', 'لي', 'لك', 'كم', 'بكم', 'بكام',
            'اشتي', 'ابغي', 'ابغى', 'ابي', 'بدي', 'اريد', 'عايز', 'عاوز', 'ودي', 'ابحث', 'بحث', 'عندكم', 'لديكم', 'معكم', 'لكم',
            'يوجد', 'متوفر', 'متوفرة', 'متوفره', 'متاح', 'متاحة', 'متاحه', 'موجود', 'موجوده', 'موجودة',
            'تبيعون', 'تبيعو', 'ارسل', 'اعطني', 'عطني', 'ابعت', 'ابعث', 'هات', 'وين', 'فين', 'شوف',
            'اشتري', 'شراء', 'ارغب', 'ممكن', 'لو', 'سمحت', 'سمحتم', 'فضلك', 'بليز', 'متجر', 'بالمتجر',
            'محل', 'حاليا', 'يا', 'اخي', 'اختي', 'بس', 'فقط', 'طيب', 'اذا', 'تكرمت', 'ما', 'لا',
            'اسم', 'منتج', 'منتجات', 'نوع', 'موديل', 'ماركه', 'ماركة', 'رابط', 'لينك', 'تصنيف', 'قسم', 'فئه',
            'شيء', 'شئ', 'شي', 'حاجه', 'غرض', 'اغراض', 'اغراضي', 'يرتب', 'رتب', 'ترتيب', 'لترتيب', 'ينظم', 'نظم', 'تنظيم', 'لتنظيم', 'تخزين',
            'افضل', 'احسن', 'مناسب', 'مناسبه', 'عملي', 'عمليه', 'كويس', 'زين', 'حدود', 'يتجاوز', 'يزيد',
            'هذا', 'هذه', 'هذي', 'هو', 'هي', 'تصفح', 'عرض', 'اعرض', 'مشاهده', 'مواصفات', 'تفاصيل',
            'صوره', 'صور', 'صوؤ', 'صوور', 'بالطبيعه', 'طبيعه', 'حقيقه', 'فعليه', 'فيديو',
            'مرحبا', 'يمكنني', 'الحصول', 'حصول', 'مزيد', 'معلومات', 'حول', 'موقعكم',
            'نفس', 'مثل', 'مقارب', 'مقاربه', 'قريب', 'قريبه', 'مشابه', 'مشابهه',
            'غالي', 'ياغالي', 'تسطيع', 'تستطيع', 'الان', 'الرد', 'يمك', 'يمكن', 'احصل', 'زال',
            'وش', 'ايش', 'شنو', 'منتضر', 'منتظر', 'ردك', 'سمسم', 'افتح', 'سابر', 'اوكيه', 'اوكي',
            'السلام', 'سلام', 'عليكم', 'ورحمه', 'الله', 'وبركاته', 'الو', 'الوو', 'الوه', 'هيه',
            'عمله', 'عملة', 'قديم', 'يرجع', 'رجوع', 'نرجع', 'ترجيع', 'استرجاع', 'استبدال', 'ناسب', 'طلب', 'الطلب',
            'hola', 'quiero', 'mas', 'informacion', 'info', 'more', 'hello', 'photo', 'picture',
        ];
        $explained_phrases = [];

        foreach ( self::gender_keywords() as $aliases ) {
            foreach ( $aliases as $a ) {
                $explained[] = self::normalize_ar( $a );
            }
        }
        $filters = is_array( $extracted['filters'] ?? null ) ? $extracted['filters'] : [];
        if ( ! empty( $filters['style'] ) ) {
            foreach ( (array) ( self::style_keywords()[ $filters['style'] ] ?? [ $filters['style'] ] ) as $a ) {
                $explained[] = self::normalize_ar( $a );
            }
        }
        if ( ! empty( $filters['color'] ) ) {
            foreach ( (array) ( self::color_keywords()[ $filters['color'] ] ?? [ $filters['color'] ] ) as $a ) {
                $explained[] = self::normalize_ar( $a );
            }
        }
        if ( ! empty( $filters['size'] ) ) {
            $explained = array_merge( $explained, [ 'مقاس', 'نمره', 'قياس', 'سايز', 'size', self::normalize_ar( (string) $filters['size'] ) ] );
        }
        if ( ! empty( $filters['budget_max'] ) ) {
            $explained = array_merge( $explained, [ 'تحت', 'اقل', 'بحدود', 'يتجاوز', 'حتي', 'حتى', 'ميزانيه', 'بسعر', 'سعر', 'ريال', 'ر.س', 'دولار', (string) $filters['budget_max'], (string) (int) $filters['budget_max'] ] );
        }
        if ( ! empty( $filters['recency'] ) ) {
            $explained = array_merge( $explained, [ 'احدث', 'الاحدث', 'موديل', 'جديد', 'جديده' ] );
        }
        if ( ! empty( $filters['budget_sort'] ) ) {
            $explained = array_merge( $explained, [ 'ارخص', 'الارخص', 'رخيص', 'اقتصادي', 'اقتصاديه' ] );
        }

        // Category / concept terms matched for this turn
        $term = is_array( $extracted['resolved_term'] ?? null ) ? $extracted['resolved_term'] : null;
        if ( null !== $term ) {
            $explained_phrases[] = self::normalize_ar( (string) ( $term['name'] ?? '' ) );
            $explained_phrases[] = self::normalize_ar( (string) ( $term['slug'] ?? '' ) );
            $explained_phrases[] = self::normalize_ar( (string) ( $term['parent_name'] ?? '' ) );
            $explained_phrases[] = self::normalize_ar( (string) ( $term['category_path'] ?? '' ) );
        }
        if ( ! empty( $extracted['product_type'] ) ) {
            $explained_phrases[] = self::normalize_ar( (string) $extracted['product_type'] );
        }
        foreach ( (array) ( $extracted['synonym_terms'] ?? [] ) as $st ) {
            $explained_phrases[] = self::normalize_ar( (string) $st );
        }

        // Do not mark every concept/category lexicon keyword as explained:
        // product names such as "فهرنهايت" can also be lexicon keywords, and
        // must remain core product terms instead of degrading into a category
        // browse that may return unrelated products.

        foreach ( $explained_phrases as $phrase ) {
            foreach ( preg_split( '/[\s\-_\/←]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY ) as $pt ) {
                $explained[] = $pt;
            }
        }

        $explained_set = [];
        foreach ( $explained as $w ) {
            $w = self::normalize_ar( $w );
            if ( '' === $w ) continue;
            $explained_set[ $w ] = true;
            $no_al = preg_replace( '/^(?:ال|لل|وال|بال)/u', '', $w );
            if ( '' !== $no_al ) {
                $explained_set[ $no_al ] = true;
            }
            if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $w ) as $sv ) {
                    $explained_set[ $sv ] = true;
                }
            }
        }

        $soft_set = array_flip( self::soft_modifier_tokens() );

        // Also recognize brand filter aliases separately: a bare brand filter ("حذاء نايك") stays a brand filter,
        // whereas extra specific model tokens ("حذاء نايك اير ماكس") trigger specific product lookup with brand included.
        $brand_alias_set = [];
        if ( ! empty( $filters['brand'] ) ) {
            foreach ( (array) ( self::brand_keywords()[ $filters['brand'] ] ?? [ $filters['brand'] ] ) as $ba ) {
                $bn = self::normalize_ar( $ba );
                if ( '' !== $bn ) {
                    $brand_alias_set[ $bn ] = true;
                    $brand_alias_set[ preg_replace( '/^ال/u', '', $bn ) ] = true;
                }
            }
        }

        // Distinguishing accessory nouns (must remain mandatory when query asks e.g. "شاحن آيفون 16" so a phone doesn't match)
        $accessory_nouns = [ 'شاحن', 'شواحن', 'charger', 'كفر', 'جراب', 'سماعه', 'سماعات', 'كيبل', 'حامي', 'لاصق', 'اسكرين', 'باور' ];
        $phone_nouns     = [ 'جوال', 'جوالات', 'موبايل', 'هاتف', 'هواتف', 'phone', 'smartphone' ];
        $found_accessories = [];
        $has_phone_noun    = false;
        foreach ( $raw_tokens as $rt ) {
            $rn = preg_replace( '/^(?:ال|لل|وال|بال)/u', '', self::normalize_ar( $rt ) );
            if ( in_array( $rn, $accessory_nouns, true ) ) {
                $found_accessories[] = $rn;
            }
            if ( in_array( $rn, $phone_nouns, true ) ) {
                $has_phone_noun = true;
            }
        }
        $found_accessories = array_values( array_unique( $found_accessories ) );
        $subject_kind      = ( $has_phone_noun && empty( $found_accessories ) ) ? 'phone' : '';

        $soft_modifiers      = [];
        $residual_non_brand  = [];
        $residual_with_brand = [];
        $clean_phrase_tokens = [];

        foreach ( $raw_tokens as $tok ) {
            $tn = self::normalize_ar( $tok );
            $no_al = preg_replace( '/^(?:ال|لل|وال|بال)/u', '', $tn );
            if ( '' === $no_al || ( self::str_len( $no_al ) < 2 && ! preg_match( '/^\d+$/', $no_al ) ) ) {
                continue;
            }
            // Quality adjectives ("الأصلي", "أصلي", "الجديد") boost ranking instead of blocking match.
            if ( isset( $soft_set[ $tn ] ) || isset( $soft_set[ $no_al ] ) ) {
                $soft_modifiers[] = $no_al;
                continue;
            }
            if ( ! in_array( $tn, [ 'في', 'من', 'علي', 'على', 'عن', 'و', 'ال', 'مع', 'ل', 'ام', 'او', 'هل', 'لي', 'لك', 'اشتي', 'ابغي', 'ابغى', 'ابي', 'بدي', 'اريد', 'عايز', 'عاوز', 'ودي', 'ابحث', 'بحث', 'عندكم', 'لديكم', 'معكم', 'لكم', 'يوجد', 'متوفر', 'تبيعون', 'تبيعو', 'ارسل', 'اعطني', 'عطني', 'ممكن', 'لو', 'سمحت', 'بليز' ], true ) ) {
                $clean_phrase_tokens[] = $tn;
            }
            if ( isset( $explained_set[ $tn ] ) || isset( $explained_set[ $no_al ] ) ) {
                continue;
            }
            // Also guard against typos of resolved category/concept tokens (e.g., "مخدا" vs "مخده")
            $fuzzy_explained = false;
            if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && self::str_len( $no_al ) >= 4 ) {
                foreach ( array_keys( $explained_set ) as $ew ) {
                    $elen = self::str_len( $ew );
                    if ( $elen >= 4 && abs( $elen - self::str_len( $no_al ) ) <= 1 ) {
                        if ( SA_Taxonomy_Tree_Resolver::utf8_levenshtein( $no_al, $ew ) <= 1 ) {
                            $fuzzy_explained = true;
                            break;
                        }
                    }
                }
            }
            if ( $fuzzy_explained ) {
                continue;
            }
            $residual_with_brand[] = $no_al;
            if ( ! isset( $brand_alias_set[ $tn ] ) && ! isset( $brand_alias_set[ $no_al ] ) ) {
                $residual_non_brand[] = $no_al;
            }
        }

        // Treat named brand + type (e.g., "ساعة كاسيو") as specific lookup ONLY when no category resolved ($term === null) and caller allows it.
        $residual_tokens = ! empty( $residual_non_brand )
            ? array_values( array_unique( $residual_with_brand ) )
            : ( ( $allow_brand_when_no_term && null === $term && ! empty( $residual_with_brand ) )
                ? array_values( array_unique( $residual_with_brand ) )
                : [] );

        if ( empty( $residual_tokens ) ) {
            return $empty;
        }

        $required_tokens = [];
        foreach ( $residual_tokens as $rtok ) {
            if ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $rtok ) ) {
                $required_tokens[] = $rtok;
            }
        }
        // Preserve distinguishing accessory noun ("شاحن" in "شاحن آيفون 16") whenever specific tokens are present.
        if ( ! empty( $found_accessories ) ) {
            foreach ( $found_accessories as $acc ) {
                if ( ! in_array( $acc, $residual_tokens, true ) ) {
                    array_unshift( $residual_tokens, $acc );
                }
                $required_tokens[] = $acc;
            }
        }
        $residual_tokens = array_values( array_unique( $residual_tokens ) );
        $required_tokens = array_values( array_unique( $required_tokens ) );
        $soft_modifiers  = array_values( array_unique( $soft_modifiers ) );

        // Preserve readable requested product label for customer-facing reply
        $display = trim( (string) $raw_message );
        $display = preg_replace( '/^(?:و\s*)?(?:أبحث\s+لي\s+عن|ابحث\s+لي\s+عن|أبحث\s+عن|ابحث\s+عن|اشتي|أبغى|ابغى|ابغي|أبي|ابي|أريد|اريد|بدي|ودي|عايز|عاوز|هل عندكم|عندكم|معاكم|هل يوجد|يوجد|هل يتوفر|متوفر عندكم|متوفر|تبيعون|تبيعو|أرسل لي|ارسل لي|أرسل|ارسل|أعطني|عطني|ممكن|لو سمحت)\s+/iu', '', $display );
        $display = preg_replace( '/^(?:اسم\s+منتج|منتج)\s+/iu', '', trim( (string) $display ) );
        $display = trim( (string) preg_replace( '/[؟?!.,،؛]+$/u', '', trim( (string) $display ) ) );
        if ( '' === $display ) {
            $display = implode( ' ', $residual_tokens );
        }
        $clean_name = trim( implode( ' ', $clean_phrase_tokens ) );
        if ( '' === $clean_name ) {
            $clean_name = self::normalize_ar( $display );
        }

        return [
            'tokens'          => $residual_tokens,
            'requested_name'  => $display,
            'clean_name'      => $clean_name,
            'soft_modifiers'  => $soft_modifiers,
            'required_tokens' => $required_tokens,
            'subject_kind'    => $subject_kind,
        ];
    }

    private static function find_specific_product_matches( $specific_tokens, $requested_name, $term = null, $gender = null, $spec_meta = [] ) {
        $result = [ 'in_stock' => [], 'oob' => [], 'oob_id' => 0 ];
        if ( empty( $specific_tokens ) || ! function_exists( 'wc_get_products' ) ) {
            return $result;
        }

        $spec_meta       = is_array( $spec_meta ) ? $spec_meta : [];
        $clean_name      = trim( (string) ( $spec_meta['clean_name'] ?? '' ) );
        $soft_modifiers  = array_values( array_filter( (array) ( $spec_meta['soft_modifiers'] ?? [] ) ) );
        $required_tokens = array_values( array_filter( (array) ( $spec_meta['required_tokens'] ?? [] ) ) );
        $subject_kind    = (string) ( $spec_meta['subject_kind'] ?? '' );

        $candidates_by_id = [];
        $collect = function( $list ) use ( &$candidates_by_id ) {
            foreach ( (array) $list as $obj ) {
                if ( is_object( $obj ) && method_exists( $obj, 'get_id' ) ) {
                    if ( method_exists( $obj, 'is_type' ) && $obj->is_type( 'variation' ) && method_exists( $obj, 'get_parent_id' ) ) {
                        $parent_id = (int) $obj->get_parent_id();
                        if ( $parent_id > 0 && function_exists( 'wc_get_product' ) ) {
                            $parent_obj = wc_get_product( $parent_id );
                            if ( is_object( $parent_obj ) ) {
                                $obj = $parent_obj;
                            }
                        }
                    }
                    $pid = (int) $obj->get_id();
                    if ( $pid > 0 && ! isset( $candidates_by_id[ $pid ] ) ) {
                        $candidates_by_id[ $pid ] = $obj;
                    }
                }
            }
        };

        // 1) Targeted scoped category + cleaned compound phrase search FIRST (split tokens only if needed).
        if ( is_array( $term ) && ! empty( $term['slug'] ) ) {
            $collect( wc_get_products( [
                'status'   => 'publish',
                'limit'    => 40,
                'return'   => 'objects',
                'category' => [ (string) $term['slug'] ],
            ] ) );
        }

        $spec_phrase = implode( ' ', $specific_tokens );
        if ( function_exists( 'get_posts' ) ) {
            $compound_queries = array_values( array_unique( array_filter( [ $clean_name, $spec_phrase ] ) ) );
            $token_queries    = array_values( array_diff( array_slice( $specific_tokens, 0, 3 ), $compound_queries ) );

            $run_post_search = function( $sq ) use ( &$collect ) {
                $ids = get_posts( [
                    'post_type'      => 'product',
                    'post_status'    => 'publish',
                    'posts_per_page' => 25,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                    's'              => $sq,
                ] );
                if ( is_array( $ids ) && function_exists( 'wc_get_product' ) ) {
                    foreach ( $ids as $id ) {
                        $wc = wc_get_product( (int) $id );
                        if ( $wc ) $collect( [ $wc ] );
                    }
                }
            };

            foreach ( $compound_queries as $sq ) {
                $run_post_search( $sq );
            }
            // Only expand to single-token SQL searches when compound phrases found fewer than 3 candidates.
            if ( count( $candidates_by_id ) < 3 ) {
                foreach ( array_slice( $token_queries, 0, 2 ) as $sq ) {
                    $run_post_search( $sq );
                    if ( count( $candidates_by_id ) >= 5 ) {
                        break;
                    }
                }
            }
        }
        // 2) Only run bounded catalog fallback when targeted category/search queries found ZERO candidates.
        if ( empty( $candidates_by_id ) ) {
            $collect( wc_get_products( [
                'status' => 'publish',
                'limit'  => 30,
                'return' => 'objects',
            ] ) );
        }

        // Warm postmeta & taxonomy term caches in 2 batch queries instead of per-product N+1 queries.
        $candidate_ids = array_keys( $candidates_by_id );
        if ( ! empty( $candidate_ids ) ) {
            if ( function_exists( 'update_meta_cache' ) ) {
                update_meta_cache( 'post', $candidate_ids );
            }
            if ( function_exists( 'update_object_term_cache' ) ) {
                update_object_term_cache( $candidate_ids, 'product' );
            }
        }

        $req_norm     = self::normalize_ar( $requested_name );
        $clean_tokens = '' !== $clean_name
            ? array_values( array_unique( array_filter( preg_split( '/\s+/u', self::normalize_ar( $clean_name ), -1, PREG_SPLIT_NO_EMPTY ) ) ) )
            : [];
        $min_required = count( $specific_tokens ) <= 2
            ? count( $specific_tokens )
            : max( 2, (int) ceil( count( $specific_tokens ) * 0.75 ) );

        $in_stock  = [];
        $oob       = [];
        $seen_keys = [];
        $target_cat_id = is_array( $term ) ? (int) ( $term['term_id'] ?? 0 ) : 0;

        foreach ( $candidates_by_id as $pid => $wc ) {
            if ( method_exists( $wc, 'is_visible' ) && ! $wc->is_visible() ) {
                continue;
            }

            // Lightweight pre-match on core WC fields, full description & product attributes (using warmed caches).
            $raw_name        = method_exists( $wc, 'get_name' ) ? (string) $wc->get_name() : '';
            $slug_norm       = method_exists( $wc, 'get_slug' ) ? self::normalize_ar( str_replace( [ '-', '_' ], ' ', (string) $wc->get_slug() ) ) : '';
            $name_norm       = self::normalize_ar( $raw_name );
            $sku_norm        = method_exists( $wc, 'get_sku' ) ? self::normalize_ar( (string) $wc->get_sku() ) : '';
            $short_desc_norm = method_exists( $wc, 'get_short_description' ) ? self::normalize_ar( wp_strip_all_tags( (string) $wc->get_short_description() ) ) : '';
            $full_desc_raw   = method_exists( $wc, 'get_description' ) ? wp_strip_all_tags( (string) $wc->get_description() ) : '';
            if ( self::str_len( $full_desc_raw ) > 1500 ) {
                $full_desc_raw = function_exists( 'mb_substr' ) ? mb_substr( $full_desc_raw, 0, 1500, 'UTF-8' ) : substr( $full_desc_raw, 0, 1500 );
            }
            $desc_norm = trim( $short_desc_norm . ' ' . self::normalize_ar( $full_desc_raw ) );

            $raw_brand = '';
            if ( method_exists( $wc, 'get_attribute' ) ) {
                foreach ( [ 'pa_brand', 'brand', 'العلامة' ] as $bk ) {
                    $bv = $wc->get_attribute( $bk );
                    if ( is_string( $bv ) && '' !== trim( $bv ) ) {
                        $raw_brand = trim( $bv );
                        break;
                    }
                }
            }
            $brand_norm = self::normalize_ar( $raw_brand );

            // Collect custom & taxonomy attributes into lightweight normalized text.
            $attr_parts = [];
            if ( method_exists( $wc, 'get_attributes' ) ) {
                foreach ( (array) $wc->get_attributes() as $attr ) {
                    if ( ! is_object( $attr ) || ! method_exists( $attr, 'get_options' ) ) {
                        continue;
                    }
                    $attr_parts[] = (string) ( method_exists( $attr, 'get_name' ) ? $attr->get_name() : '' );
                    foreach ( (array) $attr->get_options() as $opt ) {
                        if ( is_numeric( $opt ) && function_exists( 'get_term' ) ) {
                            $t = get_term( (int) $opt );
                            if ( $t && ! is_wp_error( $t ) && ! empty( $t->name ) ) {
                                $attr_parts[] = (string) $t->name;
                            }
                        } elseif ( is_scalar( $opt ) ) {
                            $attr_parts[] = (string) $opt;
                        }
                    }
                }
            }
            $attrs_norm = self::normalize_ar( implode( ' ', $attr_parts ) );

            $tags_list = [];
            if ( function_exists( 'get_the_terms' ) ) {
                $tag_terms = get_the_terms( $pid, 'product_tag' );
                if ( ! is_wp_error( $tag_terms ) && is_array( $tag_terms ) ) {
                    foreach ( $tag_terms as $tag ) {
                        if ( is_object( $tag ) && ! empty( $tag->name ) ) {
                            $tags_list[] = (string) $tag->name;
                        }
                    }
                }
            }
            $tags_norm = self::normalize_ar( implode( ' ', $tags_list ) );
            $fk_norm   = function_exists( 'get_post_meta' ) ? self::normalize_ar( trim( (string) get_post_meta( $pid, 'rank_math_focus_keyword', true ) ) ) : '';

            // When customer asked specifically for a phone (not an accessory), skip obvious phone cases/chargers/screen protectors/watches/tablets.
            if ( 'phone' === $subject_kind ) {
                $is_accessory_title = (bool) preg_match( '/(?:^|\s)(?:كفر|جراب|شاحن|شواحن|كيبل|حامي|لاصق|اسكرين|سماعه|سماعات|باور|ستاند|حامل|charger|case|cover|protector|stand)(?:\s|$)/u', $name_norm );
                $has_phone_title    = (bool) preg_match( '/(?:^|\s)(?:جوال|هاتف|موبايل|phone|smartphone)(?:\s|$)/u', $name_norm );
                if ( $is_accessory_title && ! $has_phone_title ) {
                    continue;
                }
            }

            $primary_blob = trim( $name_norm . ' ' . $slug_norm . ' ' . $brand_norm . ' ' . $sku_norm . ' ' . $tags_norm . ' ' . $fk_norm );
            $full_blob    = trim( $primary_blob . ' ' . $desc_norm . ' ' . $attrs_norm );
            if ( '' === $full_blob ) {
                continue;
            }

            $name_blob = trim( $name_norm . ' ' . $slug_norm . ' ' . $brand_norm . ' ' . $sku_norm );

            // Lazy-check bounded variable product child variation attributes ONLY if parent already shares signal/category.
            $evaluate_tokens = function( $blob ) use ( $specific_tokens, $required_tokens, $name_blob ) {
                $mc = 0;
                $nh = 0;
                $req_missed = false;
                foreach ( $specific_tokens as $tok ) {
                    $hit = self::product_blob_contains_token( $blob, $tok );
                    if ( ! $hit && ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $tok ) || in_array( $tok, $required_tokens, true ) ) ) {
                        $req_missed = true;
                    }
                    if ( $hit ) {
                        $mc++;
                        if ( self::product_blob_contains_token( $name_blob, $tok ) ) {
                            $nh++;
                        }
                    }
                }
                return [ $mc, $nh, $req_missed ];
            };

            list( $matched_count, $name_hits, $mandatory_missed ) = $evaluate_tokens( $full_blob );
            if ( ( $mandatory_missed || $matched_count < count( $specific_tokens ) )
                && ( $matched_count >= 1 || $target_cat_id > 0 || count( $specific_tokens ) <= 1 )
                && method_exists( $wc, 'is_type' ) && $wc->is_type( 'variable' )
                && method_exists( $wc, 'get_children' ) && function_exists( 'wc_get_product' ) ) {
                $var_parts = [];
                foreach ( array_slice( (array) $wc->get_children(), 0, 5 ) as $vid ) {
                    $var = wc_get_product( (int) $vid );
                    if ( $var && method_exists( $var, 'get_attributes' ) ) {
                        foreach ( (array) $var->get_attributes() as $vk => $vv ) {
                            if ( is_scalar( $vv ) && '' !== trim( (string) $vv ) ) {
                                $var_parts[] = (string) $vk . ' ' . (string) $vv;
                            }
                        }
                    }
                }
                if ( ! empty( $var_parts ) ) {
                    $full_blob .= ' ' . self::normalize_ar( implode( ' ', $var_parts ) );
                    list( $matched_count, $name_hits, $mandatory_missed ) = $evaluate_tokens( $full_blob );
                }
            }

            if ( $mandatory_missed || $matched_count < $min_required ) {
                continue;
            }
            // A description-only hit is not sufficient for a specific product
            // request. Keep the flexible partial-token matching, but require
            // at least one explicit request token in the product identity.
            if ( ! empty( $specific_tokens ) && 0 === $name_hits ) {
                continue;
            }
            $identity_hits = 0;
            foreach ( $clean_tokens as $ct ) {
                if ( self::product_blob_contains_token( $name_blob, $ct ) ) {
                    $identity_hits++;
                }
            }
            // Prevent multi-word queries from matching unrelated items whose title/brand/slug/SKU contain ZERO requested tokens.
            if ( ( count( $specific_tokens ) >= 2 && 0 === $name_hits ) || ( count( $clean_tokens ) >= 2 && 0 === $identity_hits ) ) {
                continue;
            }

            // Enrich ONLY candidates that actually matched the product query.
            $data = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'enrich_product_card' ) )
                ? Service_Smart_Search::enrich_product_card( $wc )
                : null;
            if ( ! is_array( $data ) ) {
                $img_bundle = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' ) )
                    ? Service_Smart_Search::resolve_product_image_urls( $wc, 'large' )
                    : [ 'primary' => '', 'images' => [] ];
                $pricing = ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_effective_prices' ) )
                    ? Service_Smart_Search::resolve_effective_prices( $wc )
                    : [ 'price_numeric' => (float) $wc->get_price(), 'price_formatted' => '', 'currency' => '' ];
                $wc_in_stock = method_exists( $wc, 'is_in_stock' ) ? (bool) $wc->is_in_stock() : true;
                $raw_price_html = wp_strip_all_tags( (string) $wc->get_price_html() );
                $data = [
                    'id'                => $pid,
                    'product_id'        => $pid,
                    'name'              => $raw_name,
                    'price'             => '' !== trim( $raw_price_html ) ? $raw_price_html : $pricing['price_formatted'],
                    'price_numeric'     => $pricing['price_numeric'],
                    'currency'          => $pricing['currency'] ?: ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
                    'short_description' => trim( wp_strip_all_tags( (string) $wc->get_short_description() ) ),
                    'image'             => $img_bundle['primary'],
                    'images'            => $img_bundle['images'],
                    'url'               => function_exists( 'get_permalink' ) ? esc_url_raw( (string) get_permalink( $pid ) ) : '',
                    'sku'               => method_exists( $wc, 'get_sku' ) ? (string) $wc->get_sku() : '',
                    'brand'             => $raw_brand,
                    'tags'              => $tags_list,
                    'category_ids'      => method_exists( $wc, 'get_category_ids' ) ? array_map( 'intval', (array) $wc->get_category_ids() ) : [],
                    'stock_status'      => $wc_in_stock ? 'instock' : 'outofstock',
                    'in_stock'          => $wc_in_stock,
                    'is_visible'        => true,
                    'is_purchasable'    => method_exists( $wc, 'is_purchasable' ) ? (bool) $wc->is_purchasable() : true,
                    'is_in_stock'       => $wc_in_stock,
                ];
            } else {
                $name_norm = self::normalize_ar( (string) ( $data['name'] ?? $raw_name ) );
            }

            // Deduplicate across merged query pools by SKU (when non-empty) or normalized title.
            $dedup_sku  = trim( (string) ( $data['sku'] ?? '' ) );
            $dedup_key  = '' !== $dedup_sku ? ( 'sku:' . strtolower( $dedup_sku ) ) : ( 'name:' . $name_norm );
            if ( isset( $seen_keys[ $dedup_key ] ) ) {
                continue;
            }
            $seen_keys[ $dedup_key ] = true;

            $score = $matched_count * 120 + $name_hits * 220 + $identity_hits * 80;
            if ( $name_hits === count( $specific_tokens ) ) {
                $score += 300;
            }
            if ( '' !== $clean_name && self::contains_term( $name_norm, $clean_name ) ) {
                $score += 650;
            }
            if ( '' !== $spec_phrase && self::contains_term( $name_norm, $spec_phrase ) ) {
                $score += 500;
            }
            if ( '' !== $req_norm && self::contains_term( $name_norm, $req_norm ) ) {
                $score += 300;
            }
            // Quality adjectives (e.g. "الأصلي", "الجديد") boost ranking instead of excluding valid matches.
            foreach ( $soft_modifiers as $sm ) {
                if ( self::product_blob_contains_token( $full_blob, $sm ) ) {
                    $score += 220;
                }
            }
            if ( $target_cat_id > 0 && in_array( $target_cat_id, array_map( 'intval', (array) ( $data['category_ids'] ?? [] ) ), true ) ) {
                $score += 150;
            }
            $data['_spec_score'] = $score;
            $data['relevance_score'] = $score;

            $available = ! empty( $data['is_purchasable'] ) && ! empty( $data['is_in_stock'] ) && (float) ( $data['price_numeric'] ?? 0 ) > 0;
            if ( $available ) {
                $in_stock[] = $data;
            } else {
                $oob[] = $data;
            }
        }

        usort( $in_stock, function( $a, $b ) {
            return (int) ( $b['_spec_score'] ?? 0 ) <=> (int) ( $a['_spec_score'] ?? 0 );
        } );
        usort( $oob, function( $a, $b ) {
            return (int) ( $b['_spec_score'] ?? 0 ) <=> (int) ( $a['_spec_score'] ?? 0 );
        } );

        foreach ( $in_stock as &$item ) {
            unset( $item['_spec_score'] );
        }
        unset( $item );
        foreach ( $oob as &$oitem ) {
            unset( $oitem['_spec_score'] );
        }
        unset( $oitem );

        $result['in_stock'] = $in_stock;
        $result['oob']      = $oob;
        $result['oob_id']   = ! empty( $oob[0]['id'] ) ? (int) $oob[0]['id'] : 0;
        return $result;
    }

    private static function product_blob_contains_token( $blob, $token ) {
        $blob  = trim( (string) $blob );
        $token = self::normalize_ar( (string) $token );
        if ( '' === $blob || '' === $token ) {
            return false;
        }
        if ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $token ) ) {
            return (bool) preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $token, '/' ) . '(?![\p{L}\p{N}])/iu', $blob );
        }
        if ( self::contains_term( $blob, $token ) ) {
            return true;
        }
        $aliases = self::bilingual_token_aliases_map();
        if ( isset( $aliases[ $token ] ) ) {
            foreach ( $aliases[ $token ] as $alias ) {
                $an = self::normalize_ar( $alias );
                if ( '' !== $an && self::contains_term( $blob, $an ) ) {
                    return true;
                }
            }
        }
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $token ) as $sv ) {
                if ( self::str_len( $sv ) >= 3 && self::contains_term( $blob, $sv ) ) {
                    return true;
                }
            }
            if ( self::str_len( $token ) >= 5 ) {
                $t_pref = function_exists( 'mb_substr' ) ? mb_substr( $token, 0, 2, 'UTF-8' ) : substr( $token, 0, 2 );
                foreach ( preg_split( '/[\s\p{P}\p{S}_]+/u', $blob, -1, PREG_SPLIT_NO_EMPTY ) as $bw ) {
                    $blen = self::str_len( $bw );
                    if ( $blen >= 5 && abs( $blen - self::str_len( $token ) ) <= 1 ) {
                        $b_pref = function_exists( 'mb_substr' ) ? mb_substr( $bw, 0, 2, 'UTF-8' ) : substr( $bw, 0, 2 );
                        if ( $b_pref === $t_pref && SA_Taxonomy_Tree_Resolver::utf8_levenshtein( $bw, $token ) <= 1 ) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    private static function format_single_product_found_reply( $product ) {
        $name  = (string) ( $product['name'] ?? 'المنتج المطلوب' );
        $price = trim( (string) ( $product['price'] ?? '' ) );
        $desc  = trim( (string) ( $product['short_description'] ?? '' ) );
        $url   = esc_url_raw( rawurldecode( (string) ( $product['url'] ?? '' ) ) );

        $lines = [ 'نعم، يتوفر لدينا «' . $name . '» حالياً ✨' ];
        $details = [];
        if ( '' !== $price ) {
            $details[] = '• السعر: ' . $price;
        }
        if ( '' !== $desc ) {
            $short = function_exists( 'mb_substr' ) ? mb_substr( $desc, 0, 140, 'UTF-8' ) : substr( $desc, 0, 140 );
            $details[] = '• الوصف: ' . $short . ( self::str_len( $desc ) > 140 ? '…' : '' );
        }
        if ( ! empty( $details ) ) {
            $lines[] = implode( "\n", $details );
        }
        if ( '' !== $url ) {
            $lines[] = '🔗 ' . $url;
        }
        return implode( "\n\n", $lines );
    }

    private static function build_specific_product_found_result( $product, $requested_name, $term, $next_ctx, $prev_ctx ) {
        $pid = (int) ( $product['id'] ?? 0 );
        if ( $pid > 0 && ! in_array( $pid, $next_ctx['shown_product_ids'], true ) ) {
            $next_ctx['shown_product_ids'][] = $pid;
        }
        $next_ctx['last_product_ids']      = $pid > 0 ? [ $pid ] : [];
        $next_ctx['candidate_product_ids'] = $pid > 0 ? [ $pid ] : [];
        $next_ctx['requested_product']     = $requested_name;
        $next_ctx['requested_product_id']  = $pid > 0 ? $pid : null;
        $next_ctx['product_found']         = true;
        $next_ctx['product_availability']  = 'in_stock';
        $next_ctx['last_result_mode']      = 'specific_found';
        $next_ctx['recommendation_reason'] = 'تطابق مباشر مع المنتج المطلوب وهو متوفر للشراء الآن.';
        $next_ctx['last_intent']           = self::INTENT_PRODUCT_SEARCH;

        $reply = self::format_single_product_found_reply( $product );
        $reply = self::ensure_non_duplicate_reply( $reply, $prev_ctx );
        $next_ctx['last_reply_hash'] = md5( $reply );

        $cat_card = self::format_category_card( $term, $next_ctx );

        return self::make_result( self::INTENT_PRODUCT_SEARCH, $reply, $next_ctx, true, [ $product ], [
            'selected_product_id'    => $pid > 0 ? $pid : null,
            'requested_product_id'   => $pid > 0 ? $pid : null,
            'exact_product_matched'  => true,
            'product_found'          => true,
            'product_availability'   => 'in_stock',
            'product_not_found'      => false,
            'requested_product'      => $requested_name,
            'requested_product_name' => $requested_name,
            'category_image'         => is_array( $cat_card ) ? (string) ( $cat_card['image'] ?? '' ) : (string) ( $next_ctx['category_image'] ?? '' ),
            'category_card'          => $cat_card,
            'alternatives'           => [],
            'recommendation_reason'  => $next_ctx['recommendation_reason'],
        ] );
    }

    private static function build_specific_product_not_found_result( $requested_name, $term, $oob_product_id, $next_ctx, $prev_ctx, $config, $opts = [] ) {
        $opts         = is_array( $opts ) ? $opts : [];
        $availability = (string) ( $opts['availability'] ?? ( $oob_product_id > 0 ? 'out_of_stock' : 'not_found' ) );
        $product_found = ( 'out_of_stock' === $availability );
        $oob_product  = is_array( $opts['oob_product'] ?? null ) ? $opts['oob_product'] : null;

        $alternatives = [];
        $seen_ids     = [];
        $cat_name     = (string) ( $next_ctx['category_name'] ?? 'القسم المناسب' );
        $cat_url      = (string) ( $next_ctx['category_url'] ?? '' );
        $cat_id       = (int) ( $next_ctx['category_id'] ?? 0 );

        $allow_alternatives = ! class_exists( 'SA_Search_Settings_Admin' ) || SA_Search_Settings_Admin::is_enabled( 'alternatives_fallback_enabled', true );

        if ( $allow_alternatives && $oob_product_id > 0 && class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'find_alternatives_for_product' ) ) {
            // Pull up to 8 candidates so follow-ups ("أرخص واحد", "الأعلى تقييماً", "الأكثر مبيعاً") can re-rank without cross-category leakage.
            foreach ( (array) Service_Smart_Search::find_alternatives_for_product( $oob_product_id, 8, [
                'category_id' => $cat_id,
                'gender'      => $next_ctx['gender'],
            ] ) as $alt ) {
                $aid = (int) ( $alt['id'] ?? 0 );
                if ( $aid > 0 && ! isset( $seen_ids[ $aid ] ) ) {
                    $seen_ids[ $aid ] = true;
                    $alternatives[]   = $alt;
                }
            }
        } elseif ( $allow_alternatives && $cat_id > 0 && class_exists( 'Service_Smart_Search' ) ) {
            $virtual_ref = [
                'name'         => $requested_name,
                'tokens'       => (array) ( $opts['specific_tokens'] ?? [] ),
                'product_type' => (string) ( $next_ctx['product_type'] ?? '' ),
                'gender'       => (string) ( $next_ctx['gender'] ?? '' ),
                'brand'        => (string) ( $next_ctx['filters']['brand'] ?? '' ),
                'category_ids' => [ $cat_id ],
            ];
            if ( method_exists( 'Service_Smart_Search', 'find_alternatives_for_category_request' ) ) {
                $ranked_alts = (array) Service_Smart_Search::find_alternatives_for_category_request( $cat_id, $virtual_ref, 8, [
                    'product_type' => $next_ctx['product_type'],
                    'gender'       => $next_ctx['gender'],
                    'brand'        => $next_ctx['filters']['brand'] ?? '',
                    'exclude_ids'  => array_keys( $seen_ids ),
                ] );
                foreach ( $ranked_alts as $cand ) {
                    $cid = (int) ( $cand['id'] ?? 0 );
                    if ( $cid > 0 && ! isset( $seen_ids[ $cid ] ) ) {
                        $seen_ids[ $cid ] = true;
                        $alternatives[]   = $cand;
                    }
                }
            }
        }

        // Strict No-Cross-Category Rule: NEVER fill empty alternatives with products from unrelated categories!
        $candidate_ids = [];
        foreach ( $alternatives as $cand_alt ) {
            $caid = (int) ( $cand_alt['id'] ?? 0 );
            if ( $caid > 0 && ! in_array( $caid, $candidate_ids, true ) ) {
                $candidate_ids[] = $caid;
            }
        }
        $alternatives = array_slice( $alternatives, 0, 3 );
        $shown_now = [];
        foreach ( $alternatives as &$alt ) {
            $aid = (int) ( $alt['id'] ?? 0 );
            if ( $aid > 0 ) {
                $shown_now[] = $aid;
                if ( ! in_array( $aid, $next_ctx['shown_product_ids'], true ) ) {
                    $next_ctx['shown_product_ids'][] = $aid;
                }
            }
            $alt['is_alternative']  = true;
            $alt['alternative_for'] = $requested_name;
            $reasons = is_array( $alt['alternative_reasons'] ?? null ) ? $alt['alternative_reasons'] : [];
            if ( empty( $reasons ) ) {
                $reasons[] = 'متوفر حالياً في تصنيف ' . $cat_name;
            }
            $alt['alternative_reasons'] = array_values( array_unique( $reasons ) );
        }
        unset( $alt );

        $reason_summary = '';
        if ( ! empty( $alternatives[0]['alternative_reasons'] ) ) {
            $reason_summary = implode( '، ', (array) $alternatives[0]['alternative_reasons'] );
        } elseif ( '' !== $cat_url ) {
            $reason_summary = 'اقتراح التصنيف المرتبط فعلياً (' . $cat_name . ')' . ( empty( $alternatives ) ? ' لعدم توفر بدائل متاحة في المخزون حالياً' : '' );
        }

        $next_ctx['last_product_ids']      = $shown_now;
        $next_ctx['candidate_product_ids'] = ! empty( $candidate_ids ) ? $candidate_ids : $shown_now;
        $next_ctx['requested_product']     = $requested_name;
        $next_ctx['requested_product_id']  = $oob_product_id > 0 ? $oob_product_id : null;
        $next_ctx['product_found']         = $product_found;
        $next_ctx['product_availability']  = $availability;
        $next_ctx['recommendation_reason'] = $reason_summary;
        $next_ctx['last_result_mode']      = 'alternatives';
        $next_ctx['sort_by']               = 'relevance';
        $next_ctx['last_intent']           = self::INTENT_PRODUCT_SEARCH;

        $display_requested = ( 'out_of_stock' === $availability && ! empty( $oob_product['name'] ) )
            ? (string) $oob_product['name']
            : $requested_name;

        $store_name = function_exists( 'get_bloginfo' ) ? trim( sanitize_text_field( (string) get_bloginfo( 'name' ) ) ) : '';
        $team_label = '' !== $store_name ? 'فريق ' . $store_name : 'فريق المتجر';

        if ( 'out_of_stock' === $availability ) {
            $headline = 'نعتذر منك، منتج «' . $display_requested . '» نفد من المخزون وغير متوفر حالياً في المتجر.';
        } elseif ( '' === $cat_url && empty( $alternatives ) ) {
            $headline = 'أهلاً بك، بحثنا عن «' . $requested_name . "» وهو غير متوفر حالياً في قوائمنا الإلكترونية. سيتحقق {$team_label} من توفره ويرد عليك في أقرب وقت.";
        } else {
            $headline = 'أهلاً بك، بحثنا عن «' . $requested_name . '» وهو غير متوفر حالياً لدينا' . ( ! empty( $alternatives ) ? '، لكن يسعدنا ترشيح خيارات قريبة قد تعجبك:' : '.' );
        }

        $lines = [ $headline ];
        if ( '' !== $cat_url ) {
            $lines[] = "📂 تصفح تصنيف {$cat_name}:\n{$cat_url}";
        }
        if ( ! empty( $alternatives ) ) {
            $lines[] = "إليك أبرز البدائل المتوفرة في {$cat_name}:";
            foreach ( $alternatives as $p ) {
                $name   = (string) ( $p['name'] ?? 'منتج' );
                $price  = trim( (string) ( $p['price'] ?? '' ) );
                $url    = esc_url_raw( rawurldecode( (string) ( $p['url'] ?? '' ) ) );
                $r_text = ! empty( $p['alternative_reasons'] ) ? ' (' . implode( '، ', (array) $p['alternative_reasons'] ) . ')' : '';
                $line   = '• ' . $name . ( '' !== $price ? ' — ' . $price : '' ) . $r_text;
                if ( '' !== $url ) {
                    $line .= "\n" . $url;
                }
                $lines[] = $line;
            }
            $lines[] = 'يمكنك طلب: «أرخص واحد» أو «الأعلى تقييماً» أو «الأكثر مبيعاً» أو «وريني المشابه».';
        } elseif ( '' !== $cat_url ) {
            $lines[] = "لا توجد بدائل متوفرة في هذا التصنيف حالياً، ويمكنك متابعة جديد القسم عبر الرابط أعلاه أو انتظار تأكيد {$team_label}.";
        }

        $reply = implode( "\n\n", $lines );
        $reply = self::ensure_non_duplicate_reply( $reply, $prev_ctx );
        $next_ctx['last_reply_hash'] = md5( $reply );

        $cat_card = self::format_category_card( $term, $next_ctx );

        return self::make_result( self::INTENT_PRODUCT_SEARCH, $reply, $next_ctx, true, $alternatives, [
            'selected_product_id'    => null,
            'requested_product_id'   => $oob_product_id > 0 ? $oob_product_id : null,
            'exact_product_matched'  => false,
            'product_found'          => $product_found,
            'product_availability'   => $availability,
            'product_not_found'      => true,
            'requested_product'      => $requested_name,
            'requested_product_name' => $requested_name,
            'category_image'         => is_array( $cat_card ) ? (string) ( $cat_card['image'] ?? '' ) : (string) ( $next_ctx['category_image'] ?? '' ),
            'category_card'          => $cat_card,
            'alternatives'           => $alternatives,
            'recommendation_reason'  => $reason_summary,
        ] );
    }

    // -------------------------------------------------------------------------
    // Follow-up Sorting & Display Modes on Saved Session Results
    // -------------------------------------------------------------------------

    private static function has_active_results_for_followup( $ctx ) {
        return ! empty( $ctx['candidate_product_ids'] ) || ! empty( $ctx['last_product_ids'] );
    }

    private static function detect_saved_results_followup( $norm ) {
        // Explicit sort follow-ups
        if ( preg_match( '/^(?:وريني\s*|اعرض(?:\s+لي)?\s*|ابغى\s*|ابي\s*|اشتي\s*|هات\s*)?(?:ال)?(?:ارخص(?:\s+واحد|\s+منهم|\s+سعرا)?|اقل\s+سعرا?)(?:\s+منهم)?$/iu', $norm ) ) {
            return [ 'sort_by' => 'price_asc', 'label' => 'الأرخص سعراً' ];
        }
        if ( preg_match( '/^(?:وريني\s*|اعرض(?:\s+لي)?\s*|ابغى\s*|ابي\s*|هات\s*)?(?:ال)?(?:اغلي(?:\s+واحد)?|اعلي\s+سعرا?)$/iu', $norm ) ) {
            return [ 'sort_by' => 'price_desc', 'label' => 'الأعلى سعراً' ];
        }
        if ( preg_match( '/^(?:وريني\s*|اعرض(?:\s+لي)?\s*|ابغى\s*|ابي\s*|هات\s*)?(?:ال)?(?:اعلي\s+تقييما?|افضل\s+تقييما?|الافضل\s+تقييما|احسن\s+تقييم)$/iu', $norm ) ) {
            return [ 'sort_by' => 'rating_desc', 'label' => 'الأعلى تقييماً' ];
        }
        if ( preg_match( '/^(?:وريني\s*|اعرض(?:\s+لي)?\s*|ابغى\s*|ابي\s*|هات\s*)?(?:ال)?(?:اكثر\s+مبيعا?|اكثر\s+طلبا|الاشهر)$/iu', $norm ) ) {
            return [ 'sort_by' => 'sales_desc', 'label' => 'الأكثر مبيعاً' ];
        }
        if ( preg_match( '/^(?:وريني\s*|اعرض(?:\s+لي)?\s*|ابغى\s*|ابي\s*|هات\s*)?(?:ال)?(?:احدث(?:\s+واحد)?|اجدد)$/iu', $norm ) ) {
            return [ 'sort_by' => 'newest', 'label' => 'الأحدث' ];
        }
        if ( preg_match( '/^(?:وريني\s+|اريني\s+|اعرض(?:\s+لي)?\s+)?(?:ال)?(?:مشابه|مشابهه|اقرب(?:\s+لطلبي)?|اكثر\s+تشابها|اكثر\s+صله|بدائل\s+مشابهه)$/iu', $norm ) ) {
            return [ 'sort_by' => 'relevance', 'label' => 'الأقرب لطلبك' ];
        }
        // Display mode toggles without re-searching catalog
        if ( preg_match( '/^(?:اعرض(?:ه|ها|هم)?|عرض|خليه|اجعله)?\s*(?:ك)?(?:قائمه|قائمه نصيه|بدون صور|نصوص)$/iu', $norm ) ) {
            return [ 'display_mode' => 'compact_list', 'label' => 'عرض كقائمة' ];
        }
        if ( preg_match( '/^(?:اعرض(?:ه|ها|هم)?|عرض|خليه|اجعله)?\s*(?:ك)?(?:بطاقات|كروت|بالصور)$/iu', $norm ) ) {
            return [ 'display_mode' => 'cards', 'label' => 'عرض كبطاقات' ];
        }
        return null;
    }

    private static function handle_saved_results_followup_turn( $followup, $ctx, $config ) {
        $sort_by      = (string) ( $followup['sort_by'] ?? $ctx['sort_by'] ?? 'relevance' );
        $display_mode = (string) ( $followup['display_mode'] ?? $ctx['display_mode'] ?? 'cards' );
        $label        = (string) ( $followup['label'] ?? 'النتائج المرتبة' );

        $saved_ids = ! empty( $ctx['candidate_product_ids'] ) ? $ctx['candidate_product_ids'] : $ctx['last_product_ids'];
        if ( empty( $saved_ids ) || ! class_exists( 'Service_Smart_Search' ) || ! method_exists( 'Service_Smart_Search', 'hydrate_and_sort_saved_products' ) ) {
            $ctx['last_intent'] = self::INTENT_PRODUCT_FILTER;
            return self::make_result(
                self::INTENT_PRODUCT_FILTER,
                'أخبرني أولاً باسم المنتج أو التصنيف المطلوب لأعرض لك الخيارات المتاحة.',
                $ctx,
                false
            );
        }

        $ctx_avail   = (string) ( $ctx['product_availability'] ?? '' );
        $is_alt_mode = ( 'alternatives' === ( $ctx['last_result_mode'] ?? '' ) || in_array( $ctx_avail, [ 'out_of_stock', 'not_found' ], true ) );
        $virtual_ref = $is_alt_mode ? [
            'name'         => (string) ( $ctx['requested_product'] ?? '' ),
            'product_type' => (string) ( $ctx['product_type'] ?? '' ),
            'gender'       => (string) ( $ctx['gender'] ?? '' ),
            'brand'        => (string) ( $ctx['filters']['brand'] ?? '' ),
            'category_ids' => ! empty( $ctx['category_id'] ) ? [ (int) $ctx['category_id'] ] : [],
        ] : null;

        // Re-hydrate LIVE WooCommerce stock/prices on saved results WITHOUT excluding them!
        $hydrated = Service_Smart_Search::hydrate_and_sort_saved_products( $saved_ids, $sort_by, [
            'mark_alternative'  => $is_alt_mode,
            'requested_product' => (string) ( $ctx['requested_product'] ?? '' ),
            'reference'         => $virtual_ref,
        ] );

        if ( empty( $hydrated ) ) {
            $cat_url  = (string) ( $ctx['category_url'] ?? '' );
            $cat_name = (string) ( $ctx['category_name'] ?? 'التصنيف' );
            $msg = 'المنتجات السابقة لم تعد متوفرة في المخزون حالياً.'
                . ( '' !== $cat_url ? "\n\n📂 يمكنك تصفح تصنيف {$cat_name}: {$cat_url}" : '' );
            return self::make_result( self::INTENT_PRODUCT_FILTER, $msg, $ctx, false, [] );
        }

        $listed = array_slice( $hydrated, 0, 3 );
        $shown_ids = array_values( array_filter( array_map( function( $p ) {
            return (int) ( $p['id'] ?? 0 );
        }, $listed ) ) );

        $next_ctx = $ctx;
        $next_ctx['sort_by']          = $sort_by;
        $next_ctx['display_mode']     = $display_mode;
        $next_ctx['last_product_ids'] = $shown_ids;
        $next_ctx['last_intent']      = self::INTENT_PRODUCT_FILTER;

        $term = null;
        self::ensure_tree_resolver_loaded();
        if ( ! empty( $next_ctx['category_id'] ) && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $term = SA_Taxonomy_Tree_Resolver::resolve_term_by_id( (int) $next_ctx['category_id'] );
        }
        $cat_card = self::format_category_card( $term, $next_ctx );

        $cat_name = (string) ( $next_ctx['category_name'] ?? $next_ctx['product_type'] ?? 'النتائج الحالية' );
        $req_prod = (string) ( $next_ctx['requested_product'] ?? '' );
        $header   = ( '' !== $req_prod && $is_alt_mode )
            ? "إليك الخيارات البديلة لـ «{$req_prod}» مرتبة حسب ({$label}):"
            : "إليك الخيارات المتوفرة في «{$cat_name}» مرتبة حسب ({$label}):";

        $lines = [ $header ];
        foreach ( $listed as $p ) {
            $name  = (string) ( $p['name'] ?? 'منتج' );
            $price = trim( (string) ( $p['price'] ?? '' ) );
            $url   = esc_url_raw( rawurldecode( (string) ( $p['url'] ?? '' ) ) );
            $meta_bits = [];
            if ( 'rating_desc' === $sort_by && ! empty( $p['average_rating'] ) ) {
                $meta_bits[] = 'التقييم: ' . number_format( (float) $p['average_rating'], 1 ) . '/5';
            }
            if ( 'sales_desc' === $sort_by && ! empty( $p['total_sales'] ) ) {
                $meta_bits[] = 'المبيعات: ' . (int) $p['total_sales'];
            }
            $suffix = ! empty( $meta_bits ) ? ' (' . implode( '، ', $meta_bits ) . ')' : '';
            $line = '• ' . $name . ( '' !== $price ? ' — ' . $price : '' ) . $suffix;
            if ( 'compact_list' !== $display_mode && '' !== $url ) {
                $line .= "\n" . $url;
            }
            $lines[] = $line;
        }
        if ( ! empty( $next_ctx['category_url'] ) ) {
            $lines[] = '🔗 رابط التصنيف: ' . $next_ctx['category_url'];
        }

        $reply = implode( "\n\n", $lines );
        $reply = self::ensure_non_duplicate_reply( $reply, $ctx );
        $next_ctx['last_reply_hash'] = md5( $reply );

        $avail = (string) ( $next_ctx['product_availability'] ?? '' );
        $extra = [
            'requested_product'      => $req_prod,
            'requested_product_name' => $req_prod,
            'product_found'          => $next_ctx['product_found'],
            'product_availability'   => $avail,
            'product_not_found'      => $is_alt_mode,
            'exact_product_matched'  => ( 'in_stock' === $avail ),
            'category_card'          => $cat_card,
            'category_image'         => is_array( $cat_card ) ? (string) ( $cat_card['image'] ?? '' ) : (string) ( $next_ctx['category_image'] ?? '' ),
            'alternatives'           => $is_alt_mode ? $listed : [],
            'recommendation_reason'  => 'ترتيب النتائج المحفوظة حسب: ' . $label,
            'active_sort'            => $sort_by,
            'display_mode'           => $display_mode,
        ];

        return self::make_result( self::INTENT_PRODUCT_FILTER, $reply, $next_ctx, true, $listed, $extra );
    }

    private static function format_category_card( $term, $ctx, array $opts = [] ) {
        $url = (string) ( $ctx['category_url'] ?? ( is_array( $term ) ? ( $term['url'] ?? '' ) : '' ) );
        $title = (string) ( $ctx['category_name'] ?? ( is_array( $term ) ? ( $term['name'] ?? '' ) : '' ) );
        if ( '' === $url || '' === $title ) {
            return null;
        }
        $cat_id = (int) ( $ctx['category_id'] ?? ( is_array( $term ) ? ( $term['term_id'] ?? 0 ) : 0 ) );
        $image  = is_array( $term ) && ! empty( $term['image'] )
            ? (string) $term['image']
            : (string) ( $ctx['category_image'] ?? '' );

        self::ensure_tree_resolver_loaded();
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            if ( '' !== $image && ! SA_Taxonomy_Tree_Resolver::is_valid_custom_term_image_url( $image ) ) {
                $image = '';
            }
            if ( '' === $image && $cat_id > 0 ) {
                $ancestor_ids = [];
                if ( is_array( $term ) && ! empty( $term['ancestor_ids'] ) ) {
                    $ancestor_ids = (array) $term['ancestor_ids'];
                } else {
                    $tree = SA_Taxonomy_Tree_Resolver::build_tree();
                    if ( isset( $tree[ $cat_id ]['ancestor_ids'] ) ) {
                        $ancestor_ids = (array) $tree[ $cat_id ]['ancestor_ids'];
                    }
                }
                $image = SA_Taxonomy_Tree_Resolver::resolve_term_image( $cat_id, $ancestor_ids, 'large' );
            }
        } elseif ( '' === $image && $cat_id > 0 && function_exists( 'get_term_meta' ) && function_exists( 'wp_get_attachment_image_url' ) ) {
            $thumb_id = (int) get_term_meta( $cat_id, 'thumbnail_id', true );
            if ( $thumb_id > 0 ) {
                $thumb_url = wp_get_attachment_image_url( $thumb_id, 'large' );
                if ( is_string( $thumb_url ) && '' !== trim( $thumb_url ) ) {
                    $image = esc_url_raw( $thumb_url );
                }
            }
        }

        $prod_count = is_array( $term ) ? (int) ( $term['product_count'] ?? 0 ) : 0;
        if ( $prod_count <= 0 && $cat_id > 0 && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $tree = SA_Taxonomy_Tree_Resolver::build_tree();
            if ( isset( $tree[ $cat_id ] ) ) {
                $prod_count = (int) SA_Taxonomy_Tree_Resolver::get_node_available_count( $tree[ $cat_id ], $tree );
            }
        }

        $cta_label = ! empty( $opts['cta_label'] ) ? (string) $opts['cta_label'] : 'عرض التصنيف';

        return [
            'type'          => 'category_card',
            'id'            => $cat_id,
            'category_id'   => $cat_id,
            'title'         => $title,
            'subtitle'      => (string) ( $ctx['category_path'] ?? $title ),
            'parent_name'   => (string) ( $ctx['parent_category_name'] ?? '' ),
            'url'           => $url,
            'image'         => $image,
            'product_count' => $prod_count,
            'cta_label'     => $cta_label,
        ];
    }

    private static function ensure_non_duplicate_reply( $reply, $ctx ) {
        $prev_hash = (string) ( $ctx['last_reply_hash'] ?? '' );
        if ( '' !== $prev_hash && md5( $reply ) === $prev_hash ) {
            return "إليك تفاصيل أوضح لطلبك:\n\n" . $reply;
        }
        return $reply;
    }

    private static function ensure_tree_resolver_loaded() {
        if ( ! class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $path = __DIR__ . '/class-taxonomy-tree-resolver.php';
            if ( is_readable( $path ) ) {
                require_once $path;
            }
        }
    }

    private static function ensure_agent_core_loaded() {
        if ( ! class_exists( 'SA_Agent_Core' ) ) {
            $path = __DIR__ . '/class-agent-core.php';
            if ( is_readable( $path ) ) {
                require_once $path;
            }
        }
    }

    private static function ensure_unified_search_loaded() {
        if ( ! class_exists( 'SA_Unified_Product_Search' ) ) {
            $path = __DIR__ . '/class-unified-product-search.php';
            if ( is_readable( $path ) ) {
                require_once $path;
            }
        }
    }

    private static function has_active_context( $ctx ) {
        return ! empty( $ctx['product_type'] ) || ! empty( $ctx['category_id'] ) || ! empty( $ctx['last_product_ids'] );
    }

    private static function describe_filters( $filters ) {
        $parts = [];
        if ( ! empty( $filters['style'] ) ) $parts[] = $filters['style'];
        if ( ! empty( $filters['color'] ) ) $parts[] = 'لون ' . $filters['color'];
        if ( ! empty( $filters['size'] ) )  $parts[] = 'مقاس ' . $filters['size'];
        if ( ! empty( $filters['brand'] ) ) $parts[] = $filters['brand'];
        if ( ! empty( $filters['budget_max'] ) ) $parts[] = 'حتى ' . $filters['budget_max'];
        if ( ! empty( $filters['recency'] ) ) $parts[] = 'الأحدث';
        return implode( '، ', $parts );
    }

    private static function extract_unknown_shopping_candidate( $norm ) {
        if ( preg_match( '/^(?:و\s*)?(?:ابحث\s+لي\s+عن|أبحث\s+لي\s+عن|ابحث\s+عن|أبحث\s+عن|اشتي|ابغى|ابغي|ابي|بدي|ودي|عايز|عاوز|اريد|عندكم|معاكم|هل يوجد|تبيعون|تبيعو|متوفر عندكم|ارسل لي|ارسل)\s+(.+)$/iu', $norm, $m ) ) {
            $cand = trim( $m[1] );
            // Ignore account/greeting/service/deictic/chatter/generic words.
            if ( preg_match( '/^(?:تسجيل|اربط|حساب|دخول|موظف|المزيد|مساعده|نفس\s+(?:هذا|هذه|هذي)|مثل\s+(?:هذا|هذه|هذي)|منتجات(?:\s+(?:مقاربه|قريبه|مشابهه))?|ما\s+زال\s+متوفر|من\s+فين\s+.*|لا\s+تسطيع.*|لا\s+تستطيع.*|يا\s*غالي|غالي)$/iu', $cand ) ) {
                return null;
            }
            return self::str_len( $cand ) >= 2 ? $cand : null;
        }
        return null;
    }

    private static function has_direct_product_matches( $needle ) {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return false;
        }
        $clean = trim( (string) $needle );
        if ( '' === $clean ) {
            return false;
        }
        $found = wc_get_products( [
            'status'       => 'publish',
            'limit'        => 1,
            'return'       => 'ids',
            's'            => $clean,
            'stock_status' => 'instock',
        ] );
        return ! empty( $found );
    }

    private static function infer_domain_from_text( $text ) {
        $norm = self::normalize_ar( $text );
        foreach ( self::category_definitions() as $def ) {
            foreach ( $def['keywords'] as $kw ) {
                if ( self::contains_term( $norm, self::normalize_ar( $kw ) ) ) {
                    return $def['domain'];
                }
            }
        }
        return 'general';
    }

    private static function contains_term( $haystack, $needle ) {
        $haystack = trim( (string) $haystack );
        $needle   = trim( (string) $needle );
        if ( '' === $haystack || '' === $needle ) {
            return false;
        }
        if ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $needle ) ) {
            return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $needle, '/' ) . '(?![\p{L}\p{N}])/iu', $haystack );
        }
        $parts = preg_split( '/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY );
        if ( empty( $parts ) ) {
            return false;
        }
        $part_patterns = [];
        foreach ( $parts as $part ) {
            $is_ar     = 1 === preg_match( '/^\p{Arabic}+$/u', $part );
            $len       = self::str_len( $part );
            $starts_al = ( 0 === strpos( $part, 'ال' ) );
            if ( $is_ar && $starts_al && $len >= 5 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( substr( $part, 4 ), '/' );
            } elseif ( $is_ar && ! $starts_al && $len >= 2 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( $part, '/' );
            } else {
                $part_patterns[] = preg_quote( $part, '/' );
            }
        }
        // Use Unicode letter/digit boundaries instead of \b so Arabic words, punctuation, and "ال" prefix work without partial matches ("معطر" != "عطر").
        return 1 === preg_match( '/(?<![\p{L}\p{N}])' . implode( '[\s\p{P}\p{S}_]+', $part_patterns ) . '(?![\p{L}\p{N}])/iu', $haystack );
    }

    private static function significant_tokens( $norm ) {
        $stop = [ 'في', 'من', 'على', 'عن', 'و', 'ال', 'مع', 'ل', 'ام', 'او' ];
        $raw  = preg_split( '/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY );
        $out  = [];
        foreach ( (array) $raw as $tok ) {
            $tok = preg_replace( '/^ال/u', '', $tok );
            if ( '' === $tok || in_array( $tok, $stop, true ) || self::str_len( $tok ) < 2 ) {
                continue;
            }
            $out[] = $tok;
        }
        return array_values( array_unique( $out ) );
    }

    private static function str_len( $s ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
    }
}
