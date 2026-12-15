<?php
/**
 * Smart Advisor - Hierarchical WooCommerce Taxonomy Tree & Arabic Linguistic Resolver
 *
 * Dynamically discovers WooCommerce product_cat trees (parent -> child -> specialized sub-child),
 * normalizes Arabic/English morphology (singular/plural, synonyms, dialects, typos),
 * applies strict 4-tier priority resolution with confidence & ambiguity detection,
 * and ensures all category URLs and product counts come strictly from real WooCommerce data.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Taxonomy_Tree_Resolver {

    const MIN_CONFIDENCE_SCORE = 85;
    const AMBIGUITY_MARGIN     = 35;
    const TRANSIENT_TREE_KEY   = 'sa_taxonomy_tree_structure_v1';
    const TRANSIENT_TREE_TTL   = 3600;

    /**
     * Request-scoped tree cache (invalidated when terms change).
     *
     * @var array|null
     */
    private static $cached_tree = null;
    private static $cached_hash = '';
    private static $hooks_registered = false;
    private static $avail_cache = [];
    private static $avail_batch_depth = 0;

    public static function reset_request_avail_cache() {
        self::$avail_cache = [];
    }

    public static function begin_avail_batch() {
        if ( 0 === self::$avail_batch_depth ) {
            self::$avail_cache = [];
        }
        self::$avail_batch_depth++;
    }

    public static function end_avail_batch() {
        if ( self::$avail_batch_depth > 0 ) {
            self::$avail_batch_depth--;
        }
        if ( 0 === self::$avail_batch_depth ) {
            self::$avail_cache = [];
        }
    }

    public static function init_cache_hooks() {
        if ( self::$hooks_registered || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_registered = true;
        foreach ( [
            'created_product_cat',
            'edited_product_cat',
            'delete_product_cat',
            'save_post_product',
            'woocommerce_update_product',
            'woocommerce_delete_product',
            'woocommerce_trash_product',
        ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'reset_cache' ], 20 );
        }
    }

    public static function reset_cache() {
        self::$cached_tree = null;
        self::$cached_hash = '';
        self::$avail_cache = [];
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::TRANSIENT_TREE_KEY );
        }
    }

    /**
     * Normalize Arabic and English text cleanly without losing semantic structure.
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
        $text = preg_replace( '/[؟?!.,،؛:"\'()\[\]{}\/\\\\\-_🔗👟😊🌹✨💄🏠👗🛏️⌚👜📱🧴📊🔎💰📦]+/u', ' ', $text );
        $text = self::split_joined_prefixes( $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    /**
     * Separate common dialectal inquiry verbs glued directly to a product/noun token (e.g. "تبيعومستلزمات" -> "تبيعو مستلزمات").
     */
    public static function split_joined_prefixes( $text ) {
        return (string) preg_replace(
            '/(?:(?<=^)|(?<=\s))(تبيعون|تبيعو|معاكم|عندكم)(?=[\x{0621}-\x{064A}]{4,})/u',
            '$1 ',
            (string) $text
        );
    }

    /**
     * Concept catalog separating specific sub-category concepts from broad parent domains.
     *
     * @return array<string, array>
     */
    public static function concept_definitions() {
        return [
            // --- Bedding & Home Textile Sub-Concepts ---
            'bedding_pillow' => [
                'domain'         => 'bedding',
                'product_type'   => 'مخدة',
                'is_broad'       => false,
                'keywords'       => [
                    'مخده', 'مخدات', 'وساده', 'وسائد', 'وسايد', 'وساد',
                    'تكايه', 'تكايات', 'كوشن', 'كوشنات', 'مسند', 'مساند',
                    'مخدا', 'وساداه', 'pillow', 'pillows', 'cushion', 'cushions',
                ],
                'narrowing_hint' => 'هل تفضل مخدة طبية أم فندقية أم للاستخدام اليومي؟',
            ],
            'bedding_sheet' => [
                'domain'         => 'bedding',
                'product_type'   => 'شرشف',
                'is_broad'       => false,
                'keywords'       => [
                    'شرشف', 'شراشف', 'ملايه', 'ملايات', 'غطاء سرير', 'طقم سرير',
                    'تلبيسه سرير', 'شرشف مطاط', 'شراشف مطاط', 'sheet', 'sheets', 'bedsheet',
                ],
                'narrowing_hint' => 'هل تبحث عن شرشف مطاط أم طقم ملايات، وما مقاس السرير (نفر أم نفرين)؟',
            ],
            'bedding_quilt' => [
                'domain'         => 'bedding',
                'product_type'   => 'لحاف',
                'is_broad'       => false,
                'keywords'       => [
                    'لحاف', 'الحاف', 'اللحاف', 'الحفه', 'لحافات', 'مفرش', 'مفارش', 'كوفرته', 'كوفرتات',
                    'دوفية', 'دوفيه', 'quilt', 'comforter', 'duvet',
                ],
                'narrowing_hint' => 'هل تبحث عن لحاف نفر أم نفرين، وهل تفضل خامة قطن أم فندقية؟',
            ],
            'bedding_blanket' => [
                'domain'         => 'bedding',
                'product_type'   => 'بطانية',
                'is_broad'       => false,
                'keywords'       => [
                    'بطانيه', 'بطانيات', 'دفايه', 'دفايات', 'شال سرير', 'ثرو',
                    'blanket', 'blankets', 'throw',
                ],
                'narrowing_hint' => 'هل تبحث عن بطانية شتوية ثقيلة أم خفيفة، وبأي مقاس (نفر أم نفرين)؟',
            ],
            'bedding_carpet' => [
                'domain'         => 'bedding',
                'product_type'   => 'سجاد',
                'is_broad'       => false,
                'keywords'       => [
                    'سجاد', 'سجاده', 'سجادات', 'موكيت', 'زوليه', 'زوالي', 'زل',
                    'دواسه', 'دواسات', 'carpet', 'carpets', 'rug', 'rugs',
                ],
                'narrowing_hint' => 'ما مقاس أو لون السجاد الذي يناسب مساحتك؟',
            ],
            'bedding_mattress' => [
                'domain'         => 'bedding',
                'product_type'   => 'مرتبة',
                'is_broad'       => false,
                'keywords'       => [
                    'مرتبه', 'مراتب', 'فرشه', 'فرشات', 'لباد', 'توبير', 'دوشك',
                    'mattress', 'mattresses', 'topper',
                ],
                'narrowing_hint' => 'ما مقاس المرتبة المطلوب (نفر أم نفرين)، وهل تفضلها طبية أم فندقية؟',
            ],
            'bedding_curtain' => [
                'domain'         => 'bedding',
                'product_type'   => 'ستائر',
                'is_broad'       => false,
                'keywords'       => [
                    'ستاره', 'ستائر', 'ستاير', 'بلاك اوت', 'curtain', 'curtains',
                ],
                'narrowing_hint' => 'هل تبحث عن ستائر بلاك أوت أم شفافة، وما اللون أو المقاس المناسب؟',
            ],
            'bedding_parent' => [
                'domain'         => 'bedding',
                'product_type'   => 'مفروشات',
                'is_broad'       => true,
                'keywords'       => [
                    'مفروشات', 'المفروشات', 'مستلزمات النوم', 'مستلزمات السرير', 'بياضات',
                    'bedding', 'home textiles',
                ],
                'narrowing_hint' => 'ما نوع المفروشات الذي تبحث عنه (لحاف، مخدات، شراشف، أم بطانيات)؟',
            ],

            // --- Shoes Sub-Concepts ---
            'shoes_sport' => [
                'domain'         => 'shoes',
                'product_type'   => 'حذاء رياضي',
                'is_broad'       => false,
                'keywords'       => [
                    'كوتشي', 'كوتشيات', 'كوتش', 'سنيكرز', 'سنيكر', 'حذاء رياضي',
                    'احذيه رياضيه', 'جزمه رياضيه', 'جزم رياضيه', 'رياضي', 'سبورت',
                    'sneaker', 'sneakers', 'running shoes', 'sport shoes',
                ],
                'narrowing_hint' => 'ما المقاس أو اللون المفضل للحذاء الرياضي؟',
            ],
            'shoes_sandal' => [
                'domain'         => 'shoes',
                'product_type'   => 'صندل',
                'is_broad'       => false,
                'keywords'       => [ 'صندل', 'صنادل', 'شحاطه', 'شحاطات', 'sandal', 'sandals' ],
                'narrowing_hint' => 'هل تفضل صندل رجالي أم نسائي، وما مقاسك؟',
            ],
            'shoes_slipper' => [
                'domain'         => 'shoes',
                'product_type'   => 'شبشب',
                'is_broad'       => false,
                'keywords'       => [ 'شبشب', 'شباشب', 'سليبر', 'سلبر', 'زنوبه', 'slipper', 'slippers' ],
                'narrowing_hint' => 'ما المقاس أو اللون المطلوب؟',
            ],
            'shoes_boot' => [
                'domain'         => 'shoes',
                'product_type'   => 'بوت',
                'is_broad'       => false,
                'keywords'       => [ 'بوت', 'ابوات', 'هاف بوت', 'boot', 'boots' ],
                'narrowing_hint' => 'ما اللون والمقاس الذي تفضله؟',
            ],
            'shoes_parent' => [
                'domain'         => 'shoes',
                'product_type'   => 'حذاء',
                'is_broad'       => true,
                'keywords'       => [
                    'حذاء', 'احذيه', 'احذية', 'جزمه', 'جزم', 'شوز', 'شوزات', 'حذا',
                    'shoes', 'shoe', 'footwear',
                ],
                'narrowing_hint' => 'هل تفضلون حذاءً رياضياً أم رسمياً، وهل لديكم لون أو مقاس محدد؟',
            ],

            // --- Perfumes ---
            'perfumes_oud' => [
                'domain'         => 'perfumes',
                'product_type'   => 'عود ومخلطات',
                'is_broad'       => false,
                'keywords'       => [ 'عود', 'مخلط', 'مخلطات', 'دهن عود', 'بخور', 'مسك', 'عنبر', 'oud', 'musk' ],
                'narrowing_hint' => 'هل تفضل دهن عود أم عطور بخاخ، وما الميزانية المناسبة؟',
            ],
            'perfumes_parent' => [
                'domain'         => 'perfumes',
                'product_type'   => 'عطر',
                'is_broad'       => true,
                'keywords'       => [ 'عطر', 'عطور', 'عطورات', 'برفان', 'برفيوم', 'رائحه', 'perfume', 'perfumes', 'fragrance' ],
                'narrowing_hint' => 'هل تفضلون العطور الشرقية والعود أم الروائح الهادئة والمنعشة؟',
            ],

            // --- Beauty ---
            'beauty_sunscreen' => [
                'domain'                           => 'beauty',
                'product_type'                     => 'واقي شمس',
                'is_broad'                         => false,
                'prefer_products_on_parent_fallback' => true,
                'keywords'                         => [
                    'واقي شمس', 'واقي الشمس', 'واقيات الشمس', 'واقي للشمس',
                    'الحمايه من الشمس', 'حمايه من الشمس', 'العنايه بالشمس', 'ضد الشمس', 'حمايه الشمس',
                    'كريم شمس', 'لوشن شمس', 'صن بلوك', 'صن سكرين', 'سن بلوك', 'سن سكرين',
                    'sunscreen', 'sun screen', 'sunblock', 'sun block', 'sun protection', 'sun care', 'spf', 'spf50', 'spf 50', 'uv protection',
                ],
                'narrowing_hint'                   => 'هل تفضلين واقي شمس للبشرة الدهنية أم الجافة أم الحساسة، وما درجة الحماية المطلوبة؟',
            ],
            'beauty_skincare' => [
                'domain'         => 'beauty',
                'product_type'   => 'العناية بالبشرة',
                'is_broad'       => false,
                'keywords'       => [ 'بشره', 'عنايه بالبشره', 'سيروم', 'سيرومات', 'كريم', 'كريمات', 'غسول', 'مرطب', 'مرطبات', 'تونر', 'مقشر', 'skincare', 'serum', 'cream', 'cleanser', 'moisturizer' ],
                'narrowing_hint' => 'ما نوع بشرتك أو الغرض المطلوب (ترطيب، تنظيف، تفتيح)؟',
            ],
            'beauty_hair' => [
                'domain'         => 'beauty',
                'product_type'   => 'العناية بالشعر',
                'is_broad'       => false,
                'keywords'       => [ 'شعر', 'عنايه بالشعر', 'شامبو', 'شامبوهات', 'بلسم', 'زيت شعر', 'haircare', 'shampoo' ],
                'narrowing_hint' => 'ما نوع شعرك أو المشكلة التي تبحثين عن حل لها؟',
            ],
            'beauty_makeup' => [
                'domain'         => 'beauty',
                'product_type'   => 'مكياج',
                'is_broad'       => false,
                'keywords'       => [ 'مكياج', 'ميكاج', 'ميك اب', 'ميكب', 'روج', 'ارواج', 'ماسكرا', 'فاونديشن', 'makeup' ],
                'narrowing_hint' => 'أي منتج مكياج تبحثين عنه تحديداً؟',
            ],
            'beauty_parent' => [
                'domain'         => 'beauty',
                'product_type'   => 'مستحضرات تجميل',
                'is_broad'       => true,
                'keywords'       => [ 'مستحضرات تجميل', 'مستحضرات', 'تجميل', 'cosmetics', 'beauty' ],
                'narrowing_hint' => 'هل تبحثون عن منتجات للعناية بالبشرة أم الشعر أم المكياج؟',
            ],

            // --- Kitchen & Home Appliances ---
            'kitchen_fryer' => [
                'domain'         => 'kitchen',
                'product_type'   => 'قلاية',
                'is_broad'       => false,
                'keywords'       => [ 'قلايه', 'قلايات', 'قلايه هوائيه', 'air fryer', 'fryer' ],
                'narrowing_hint' => 'ما السعة المطلوبة باللتر أو الميزانية التقريبية؟',
            ],
            'kitchen_blender' => [
                'domain'         => 'kitchen',
                'product_type'   => 'خلاط',
                'is_broad'       => false,
                'keywords'       => [ 'خلاط', 'خلاطات', 'عصاره', 'عصارات', 'blender', 'juicer' ],
                'narrowing_hint' => 'هل تبحث عن خلاط فواكه أم محضرة طعام متعددة الاستخدام؟',
            ],
            'kitchen_kettle' => [
                'domain'         => 'kitchen',
                'product_type'   => 'غلاية',
                'is_broad'       => false,
                'keywords'       => [ 'غلايه', 'غلايات', 'كتل', 'kettle' ],
                'narrowing_hint' => 'هل تفضل غلاية ستانلس أم زجاج، وما السعة المطلوبة؟',
            ],
            'kitchen_organizer' => [
                'domain'                           => 'kitchen',
                'product_type'                     => 'منظم مطبخ',
                'is_broad'                         => false,
                'prefer_products_on_parent_fallback' => true,
                'keywords'                         => [
                    'منظم مطبخ', 'منظمات مطبخ', 'منظمات المطبخ', 'منظم ادراج', 'منظم بهارات',
                    'منظم صحون', 'منظم ثلاجه', 'ترتيب المطبخ', 'تنظيم المطبخ', 'تخزين المطبخ',
                    'يرتب المطبخ', 'يرتب اغراضي', 'منظم', 'منظمات', 'ترتيب', 'تنظيم', 'تخزين',
                    'رف مطبخ', 'رفوف مطبخ', 'سله مطبخ', 'حافظات مطبخ', 'حافظات طعام',
                    'kitchen organizer', 'kitchen storage', 'organizer', 'spice rack',
                ],
                'narrowing_hint'                   => 'هل تبحث عن منظم بهارات أم رف تخزين أم منظم أدراج المطبخ؟',
            ],
            'kitchen_parent' => [
                'domain'         => 'kitchen',
                'product_type'   => 'أجهزة مطبخ',
                'is_broad'       => true,
                'keywords'       => [ 'اجهزه مطبخ', 'ادوات مطبخ', 'مطبخ', 'اواني', 'فرن', 'مفرمه', 'ادوات منزليه', 'اجهزه منزليه', 'مستلزمات منزليه', 'kitchen', 'appliances' ],
                'narrowing_hint' => 'ما الجهاز أو الغرض الذي تحتاجونه تحديداً في المطبخ، وما الميزانية التقريبية؟',
            ],

            // --- Fashion ---
            'fashion_dress' => [
                'domain'         => 'fashion',
                'product_type'   => 'فستان',
                'is_broad'       => false,
                'keywords'       => [ 'فستان', 'فساتين', 'dress', 'dresses' ],
                'narrowing_hint' => 'هل تبحثين عن فستان سهرة أم يومي، وما المقاس المطلوب؟',
            ],
            'fashion_abaya' => [
                'domain'         => 'fashion',
                'product_type'   => 'عباية',
                'is_broad'       => false,
                'keywords'       => [ 'عبايه', 'عبايات', 'abaya', 'abayas' ],
                'narrowing_hint' => 'ما القصة أو المقاس واللون المفضل للعباية؟',
            ],
            'fashion_shirt' => [
                'domain'         => 'fashion',
                'product_type'   => 'قميص',
                'is_broad'       => false,
                'keywords'       => [ 'قميص', 'قمصان', 'تيشيرت', 'تيشيرتات', 'بلوزه', 'بلوزات', 'shirt', 'tshirt' ],
                'narrowing_hint' => 'ما المقاس واللون المفضل؟',
            ],
            'fashion_pants' => [
                'domain'         => 'fashion',
                'product_type'   => 'بنطلون',
                'is_broad'       => false,
                'keywords'       => [ 'بنطلون', 'بنطلونات', 'بناطيل', 'جينز', 'pants', 'jeans' ],
                'narrowing_hint' => 'ما المقاس واللون المفضل؟',
            ],
            'fashion_shapewear' => [
                'domain'         => 'fashion',
                'product_type'   => 'مشد',
                'is_broad'       => false,
                'keywords'       => [ 'مشد', 'مشدات', 'كورسيه', 'كورسيهات', 'نحت الجسم', 'shapewear', 'corset' ],
                'narrowing_hint' => 'هل تبحثين عن مشد للجسم كامل أم للبطن والخصر، وما المقاس المطلوب؟',
            ],
            'fashion_parent' => [
                'domain'         => 'fashion',
                'product_type'   => 'ملابس',
                'is_broad'       => true,
                'keywords'       => [ 'ملابس', 'ازياء', 'جاكيت', 'بيجامه', 'ثوب', 'طقم', 'clothing', 'fashion', 'apparel' ],
                'narrowing_hint' => 'ما نوع القطعة التي تبحثون عنها حالياً، وما المقاس أو اللون المفضل؟',
            ],

            // --- Watches, Bags, Electronics, Gifts ---
            'watches_smart' => [
                'domain'         => 'watches',
                'product_type'   => 'ساعة ذكية',
                'is_broad'       => false,
                'keywords'       => [ 'ساعه ذكيه', 'ساعات ذكيه', 'سمارت واتش', 'smart watch', 'smartwatch' ],
                'narrowing_hint' => 'هل تبحث عن ساعة ذكية للرياضة أم للمكالمات، وما الميزانية؟',
            ],
            'watches_parent' => [
                'domain'         => 'watches',
                'product_type'   => 'ساعة',
                'is_broad'       => true,
                'keywords'       => [ 'ساعه', 'ساعات', 'ساعه يد', 'watch', 'watches' ],
                'narrowing_hint' => 'هل تفضل ساعة رجالي أم نسائي أم ذكية، وما الميزانية التقريبية؟',
            ],
            'bags_travel' => [
                'domain'         => 'bags',
                'product_type'   => 'شنطة سفر',
                'is_broad'       => false,
                'keywords'       => [ 'شنطه سفر', 'شنط سفر', 'حقيبه سفر', 'حقائب سفر', 'luggage', 'travel bag' ],
                'narrowing_hint' => 'ما الحجم المطلوب أو هل تفضل طقم حقائب سفر؟',
            ],
            'bags_parent' => [
                'domain'         => 'bags',
                'product_type'   => 'حقيبة',
                'is_broad'       => true,
                'keywords'       => [ 'حقيبه', 'حقائب', 'شنطه', 'شنط', 'bag', 'bags' ],
                'narrowing_hint' => 'لأي استخدام تحتاج الحقيبة (نسائية، سفر، لابتوب، أم مدرسية)؟',
            ],
            'electronics_audio' => [
                'domain'         => 'electronics',
                'product_type'   => 'سماعات',
                'is_broad'       => false,
                'keywords'       => [ 'سماعه', 'سماعات', 'ايربودز', 'هيدفون', 'earbuds', 'headphones' ],
                'narrowing_hint' => 'هل تفضل سماعات لاسلكية أم سلكية، وما الميزانية؟',
            ],
            'electronics_phone' => [
                'domain'         => 'electronics',
                'product_type'   => 'جوالات',
                'is_broad'       => false,
                'keywords'       => [ 'جوال', 'جوالات', 'موبايل', 'موبايلات', 'هاتف', 'هواتف', 'تلفون', 'phone', 'smartphone' ],
                'narrowing_hint' => 'ما العلامة التجارية أو السعة التخزينية والميزانية المطلوبة؟',
            ],
            'electronics_charger' => [
                'domain'         => 'electronics',
                'product_type'   => 'شاحن',
                'is_broad'       => false,
                'keywords'       => [ 'شاحن', 'شواحن', 'شاحن سريع', 'كيبل شحن', 'ادابتر', 'charger', 'chargers' ],
                'narrowing_hint' => 'هل تبحث عن شاحن لجوال معين أو بقدرة شحن محددة (مثل سريع أو لاسلكي)؟',
            ],
            'electronics_parent' => [
                'domain'         => 'electronics',
                'product_type'   => 'إلكترونيات',
                'is_broad'       => true,
                'keywords'       => [ 'الكترونيات', 'لابتوب', 'كمبيوتر', 'باور بانك', 'electronics' ],
                'narrowing_hint' => 'ما الجهاز الإلكتروني أو الملحق الذي تبحث عنه تحديداً؟',
            ],
            'gifts_parent' => [
                'domain'         => 'gifts',
                'product_type'   => 'هدايا',
                'is_broad'       => true,
                'keywords'       => [ 'هديه', 'هدايا', 'gift', 'gifts' ],
                'narrowing_hint' => 'لمن الهدية وما الميزانية التقريبية المناسبة لك؟',
            ],
        ];
    }

    /**
     * Qualifier dictionary for specialized child categories & product narrowing.
     */
    public static function qualifier_definitions() {
        return [
            'طبي'    => [ 'طبي', 'طبيه', 'مريح', 'مريحه', 'تقويمي', 'تقويميه', 'فوم', 'ميموري', 'orthopedic', 'medical', 'memory foam' ],
            'فندقي'  => [ 'فندقي', 'فندقيه', 'فاخر', 'فاخره', 'قطن', 'قطني', 'قطنيه', 'ساتان', 'hotel', 'luxury' ],
            'يومي'   => [ 'يومي', 'يوميه', 'عادي', 'عاديه', 'عملي', 'عمليه', 'daily' ],
            'رياضي'  => [ 'رياضي', 'رياضيه', 'سبورت', 'جري', 'مشي', 'sport', 'sports', 'running' ],
            'رسمي'   => [ 'رسمي', 'رسميه', 'كلاسيك', 'سهره', 'formal', 'classic' ],
            'كاجول'  => [ 'كاجول', 'كاجوال', 'casual' ],
            'صيفي'   => [ 'صيفي', 'صيفيه', 'خفيف', 'خفيفه', 'summer' ],
            'شتوي'   => [ 'شتوي', 'شتويه', 'ثقيل', 'ثقيله', 'winter' ],
            'أطفال'  => [ 'اطفال', 'للاطفال', 'اطفالي', 'بيبي', 'kids', 'children' ],
            'رجالي'  => [ 'رجالي', 'رجاليه', 'للرجال', 'رجال', 'men', 'mens' ],
            'نسائي'  => [ 'نسائي', 'نسائيه', 'للنساء', 'نساء', 'حريمي', 'بناتي', 'women', 'womens', 'ladies' ],
            'سفر'    => [ 'سفر', 'للسفر', 'رقبه', 'للرقبه', 'travel', 'neck' ],
            'ذكية'   => [ 'ذكيه', 'سمارت', 'smart' ],
        ];
    }

    /**
     * Generate Arabic morphological variants (al- prefix, feminine/plural stems) for a token.
     *
     * @return string[]
     */
    public static function stem_variants( $token ) {
        $t = self::normalize_ar( $token );
        if ( '' === $t ) {
            return [];
        }
        $variants = [ $t ];

        // Strip common prefixes (ال, لل, وال, بال) safely when word remains >= 2 chars.
        $base = $t;
        foreach ( [ 'وال', 'بال', 'كال', 'فال', 'لل', 'ال' ] as $pref ) {
            if ( 0 === strpos( $base, $pref ) && self::str_len( $base ) > self::str_len( $pref ) + 1 ) {
                $stripped = substr( $base, strlen( $pref ) );
                if ( '' !== $stripped ) {
                    $variants[] = $stripped;
                    $base = $stripped;
                }
                break;
            }
        }

        // Handle feminine singular ("ه") <-> plural ("ات"): مخده <-> مخدات, بطانيه <-> بطانيات
        foreach ( array_unique( $variants ) as $v ) {
            $len = self::str_len( $v );
            if ( $len >= 3 && self::ends_with( $v, 'ه' ) ) {
                $stem = self::mb_sub( $v, 0, $len - 1 );
                $variants[] = $stem;
                $variants[] = $stem . 'ات';
            }
            if ( $len >= 4 && self::ends_with( $v, 'ات' ) ) {
                $stem = self::mb_sub( $v, 0, $len - 2 );
                $variants[] = $stem;
                $variants[] = $stem . 'ه';
            }
            if ( $len >= 4 && self::ends_with( $v, 'ي' ) ) {
                $variants[] = $v . 'ات';
                $variants[] = $v . 'ه';
            }
            // Broken plural patterns covered lightly: وسائد -> وساد/وساده, شراشف -> شرشف, حقائب -> حقيبه
            $irregular = [
                'وسائد' => [ 'وساد', 'وساده', 'مخده', 'مخدات' ],
                'وسايد' => [ 'وساد', 'وساده', 'مخده', 'مخدات' ],
                'وساده' => [ 'وسائد', 'وسايد', 'مخده', 'مخدات' ],
                'شراشف' => [ 'شرشف', 'ملايه', 'ملايات' ],
                'شرشف'  => [ 'شراشف', 'ملايه', 'ملايات' ],
                'مفارش' => [ 'مفرش', 'لحاف', 'الحفه' ],
                'مفرش'  => [ 'مفارش', 'لحاف', 'الحفه' ],
                'الحفه' => [ 'لحاف', 'الحاف', 'لحافات' ],
                'لحاف'  => [ 'الحفه', 'الحاف', 'لحافات' ],
                'الحاف' => [ 'لحاف', 'الحفه', 'مفرش' ],
                'اللحاف'=> [ 'لحاف', 'الحفه', 'مفرش' ],
                'حقائب' => [ 'حقيبه', 'شنطه', 'شنط' ],
                'حقيبه' => [ 'حقائب', 'شنطه', 'شنط' ],
                'شنط'   => [ 'شنطه', 'حقيبه', 'حقائب' ],
                'احذيه' => [ 'حذاء', 'جزمه', 'جزم', 'شوز' ],
                'حذاء'  => [ 'احذيه', 'جزمه', 'جزم', 'شوز' ],
                'جزم'   => [ 'جزمه', 'حذاء', 'احذيه' ],
                'عطور'  => [ 'عطر', 'عطورات' ],
                'عطر'   => [ 'عطور', 'عطورات' ],
                'فساتين'=> [ 'فستان' ],
                'فستان' => [ 'فساتين' ],
                'قمصان' => [ 'قميص' ],
                'قميص'  => [ 'قمصان' ],
                'بناطيل'=> [ 'بنطلون', 'بنطلونات' ],
                'بنطلون'=> [ 'بناطيل', 'بنطلونات' ],
                'ستائر' => [ 'ستاره', 'ستاير' ],
                'ستاير' => [ 'ستاره', 'ستائر' ],
                'ستاره' => [ 'ستائر', 'ستاير' ],
                'مراتب' => [ 'مرتبه', 'فرشه' ],
                'مرتبه' => [ 'مراتب', 'فرشه' ],
            ];
            if ( isset( $irregular[ $v ] ) ) {
                $variants = array_merge( $variants, $irregular[ $v ] );
            }
        }

        // Remove common plural English 's'
        if ( preg_match( '/^[a-z]{4,}s$/', $base ) ) {
            $variants[] = substr( $base, 0, -1 );
        }

        return array_values( array_unique( array_filter( $variants ) ) );
    }

    /**
     * Tokenize text into normalized tokens plus their morphological stems.
     *
     * @return string[]
     */
    public static function significant_tokens( $norm ) {
        $stop = [
            'في', 'من', 'الي', 'علي', 'عن', 'و', 'ال', 'مع', 'ل', 'لي', 'لك', 'ام', 'او', 'هل',
            'اريد', 'ابي', 'ابغي', 'اشتي', 'عايز', 'عوز', 'بدي', 'ودي', 'ممكن', 'عندكم', 'معاكم', 'فيه', 'يوجد',
            'تبيعون', 'تبيعو', 'متوفر', 'ابحث', 'رابط', 'تصنيف', 'قسم', 'فئه', 'ارسلي', 'ارسل', 'اعطني',
            'لو', 'سمحت', 'لو سمحت', 'بليز', 'شوف', 'افضل', 'احسن', 'نوع',
            'اصلي', 'اصليه', 'جديد', 'جديده', 'مميز', 'فاخر', 'ممتاز',
        ];
        $raw = preg_split( '/\s+/u', self::normalize_ar( $norm ), -1, PREG_SPLIT_NO_EMPTY );
        $out = [];
        foreach ( (array) $raw as $tok ) {
            if ( 0 === strpos( $tok, 'ال' ) && self::str_len( $tok ) > 3 ) {
                $tok = preg_replace( '/^ال/u', '', $tok );
            }
            if ( '' === $tok || in_array( $tok, $stop, true ) || self::str_len( $tok ) < 2 ) {
                continue;
            }
            $out[] = $tok;
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Build the full WooCommerce product_cat hierarchy automatically from get_terms().
     *
     * @return array<int, array>
     */
    public static function build_tree() {
        if ( ! function_exists( 'get_terms' ) || ! function_exists( 'get_term_link' ) ) {
            return [];
        }
        self::init_cache_hooks();
        $terms = get_terms( [
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
        ] );
        if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
            return [];
        }

        // Fingerprint to avoid stale cache across requests or unit tests that mutate globals.
        $sig_parts = [];
        $raw_by_id = [];
        foreach ( $terms as $t ) {
            if ( is_object( $t ) && ! empty( $t->term_id ) ) {
                $tid = (int) $t->term_id;
                $raw_by_id[ $tid ] = $t;
                $sig_parts[] = $tid . ':' . (int) ( $t->parent ?? 0 ) . ':' . (string) ( $t->name ?? '' ) . ':' . (int) ( $t->count ?? 0 );
            }
        }
        $hash = md5( implode( '|', $sig_parts ) );
        if ( null !== self::$cached_tree && self::$cached_hash === $hash ) {
            return self::$cached_tree;
        }

        // Read static taxonomy structure from WP Transient when fingerprint matches.
        // Stock availability ('available_count') is ALWAYS kept null here so stock & prices are never cached stale.
        if ( function_exists( 'get_transient' ) ) {
            $stored = get_transient( self::TRANSIENT_TREE_KEY );
            if ( is_array( $stored ) && ( $stored['hash'] ?? '' ) === $hash && is_array( $stored['nodes'] ?? null ) ) {
                $hydrated = $stored['nodes'];
                foreach ( $hydrated as $tid => &$hnode ) {
                    $hnode['term']            = $raw_by_id[ (int) $tid ] ?? null;
                    $hnode['available_count'] = null;
                }
                unset( $hnode );
                self::$cached_tree = $hydrated;
                self::$cached_hash = $hash;
                return $hydrated;
            }
        }

        $raw_map = [];
        $children_map = [];
        foreach ( $terms as $t ) {
            if ( ! is_object( $t ) || empty( $t->term_id ) ) {
                continue;
            }
            $tid = (int) $t->term_id;
            $slug = (string) ( $t->slug ?? '' );
            $name_norm = self::normalize_ar( (string) ( $t->name ?? '' ) );
            if ( 'uncategorized' === $slug || 'غير مصنف' === $name_norm || '' === $name_norm ) {
                continue;
            }
            $pid = (int) ( $t->parent ?? 0 );
            $raw_map[ $tid ] = $t;
            if ( $pid > 0 ) {
                if ( ! isset( $children_map[ $pid ] ) ) {
                    $children_map[ $pid ] = [];
                }
                $children_map[ $pid ][] = $tid;
            }
        }

        $nodes = [];
        foreach ( $raw_map as $tid => $term ) {
            $link = get_term_link( $term, 'product_cat' );
            if ( is_wp_error( $link ) || ! is_string( $link ) || '' === trim( $link ) ) {
                continue;
            }

            // Build ancestor chain (root -> ... -> immediate parent) safely guarding cycles.
            $ancestors = [];
            $seen = [ $tid => true ];
            $cur_parent = (int) ( $term->parent ?? 0 );
            while ( $cur_parent > 0 && isset( $raw_map[ $cur_parent ] ) && ! isset( $seen[ $cur_parent ] ) ) {
                $seen[ $cur_parent ] = true;
                $p_obj = $raw_map[ $cur_parent ];
                array_unshift( $ancestors, [
                    'term_id' => $cur_parent,
                    'name'    => (string) $p_obj->name,
                    'slug'    => (string) ( $p_obj->slug ?? '' ),
                ] );
                $cur_parent = (int) ( $p_obj->parent ?? 0 );
            }

            $parent_id   = (int) ( $term->parent ?? 0 );
            $parent_name = ( $parent_id > 0 && isset( $raw_map[ $parent_id ] ) ) ? (string) $raw_map[ $parent_id ]->name : '';
            $path_names  = array_map( function( $a ) { return $a['name']; }, $ancestors );
            $path_names[] = (string) $term->name;

            $name_norm   = self::normalize_ar( (string) $term->name );
            $tokens      = self::significant_tokens( $name_norm );
            $stems       = [];
            foreach ( $tokens as $tk ) {
                $stems = array_merge( $stems, self::stem_variants( $tk ) );
            }
            $stems = array_values( array_unique( $stems ) );

            $nodes[ $tid ] = [
                'term_id'          => $tid,
                'term'             => $term,
                'name'             => (string) $term->name,
                'name_norm'        => $name_norm,
                'slug'             => (string) ( $term->slug ?? '' ),
                'slug_norm'        => self::normalize_ar( str_replace( [ '-', '_' ], ' ', (string) ( $term->slug ?? '' ) ) ),
                'parent_id'        => $parent_id,
                'parent_name'      => $parent_name,
                'ancestors'        => $ancestors,
                'ancestor_ids'     => array_map( function( $a ) { return (int) $a['term_id']; }, $ancestors ),
                'children_ids'     => $children_map[ $tid ] ?? [],
                'depth'            => count( $ancestors ),
                'path'             => implode( ' ← ', $path_names ),
                'path_norm'        => self::normalize_ar( implode( ' ', $path_names ) ),
                'tokens'           => $tokens,
                'stems'            => $stems,
                'url'              => esc_url_raw( $link ),
                'direct_count'     => max( 0, (int) ( $term->count ?? 0 ) ),
                'available_count'  => null, // lazily verified on high candidates
                'domain'           => self::infer_domain_from_node( $name_norm, $path_names ),
            ];
        }

        self::$cached_tree = $nodes;
        self::$cached_hash = $hash;

        if ( function_exists( 'set_transient' ) ) {
            $cacheable = $nodes;
            foreach ( $cacheable as &$cnode ) {
                unset( $cnode['term'] );
                $cnode['available_count'] = null;
            }
            unset( $cnode );
            set_transient( self::TRANSIENT_TREE_KEY, [ 'hash' => $hash, 'nodes' => $cacheable ], self::TRANSIENT_TREE_TTL );
        }

        return $nodes;
    }

    /**
     * Get direct verified child categories of a node (that exist and have valid links/products).
     *
     * @return array<int, array>
     */
    public static function get_child_categories( $parent_id, $require_available = true ) {
        $tree = self::build_tree();
        $parent_id = (int) $parent_id;
        if ( $parent_id <= 0 || ! isset( $tree[ $parent_id ] ) ) {
            return [];
        }
        $out = [];
        foreach ( $tree[ $parent_id ]['children_ids'] as $cid ) {
            if ( ! isset( $tree[ $cid ] ) ) {
                continue;
            }
            if ( $require_available ) {
                $cnt = self::get_node_available_count( $tree[ $cid ], $tree );
                if ( $cnt <= 0 ) {
                    continue;
                }
            }
            $out[] = self::format_public_term( $tree[ $cid ], $tree );
        }
        return $out;
    }

    /**
     * Get all descendant term IDs of a node (recursive, cycle-safe).
     *
     * @return int[]
     */
    public static function get_descendant_ids( $parent_id, $tree = null ) {
        $tree = is_array( $tree ) ? $tree : self::build_tree();
        $parent_id = (int) $parent_id;
        $out = [];
        $queue = $tree[ $parent_id ]['children_ids'] ?? [];
        $seen = [ $parent_id => true ];
        while ( ! empty( $queue ) ) {
            $cid = (int) array_shift( $queue );
            if ( isset( $seen[ $cid ] ) || ! isset( $tree[ $cid ] ) ) {
                continue;
            }
            $seen[ $cid ] = true;
            $out[] = $cid;
            foreach ( $tree[ $cid ]['children_ids'] as $gc ) {
                $queue[] = $gc;
            }
        }
        return $out;
    }

    /**
     * Analyze customer message signals: specific concepts, broad concepts, qualifiers, stems, and gender.
     */
    public static function analyze_query( $raw_message, $norm = null, $gender = null, $filters = [] ) {
        $norm = null === $norm ? self::normalize_ar( $raw_message ) : self::normalize_ar( $norm );
        $tokens = self::significant_tokens( $norm );
        $token_stems = [];
        foreach ( $tokens as $tok ) {
            $token_stems = array_merge( $token_stems, self::stem_variants( $tok ) );
        }
        $token_stems = array_values( array_unique( $token_stems ) );

        $specific_matches = [];
        $broad_matches    = [];

        foreach ( self::concept_definitions() as $key => $def ) {
            $best_hit_len = 0;
            $hit_exact    = false;
            foreach ( $def['keywords'] as $kw ) {
                $k = self::normalize_ar( $kw );
                if ( '' === $k ) continue;

                if ( self::contains_term( $norm, $k ) ) {
                    $best_hit_len = max( $best_hit_len, self::str_len( $k ) );
                    $hit_exact = true;
                } else {
                    // Check stem & bounded typo tolerance per concept keyword (single words).
                    if ( false === strpos( $k, ' ' ) ) {
                        $kw_stems = self::stem_variants( $k );
                        if ( ! empty( array_intersect( $token_stems, $kw_stems ) ) ) {
                            $best_hit_len = max( $best_hit_len, self::str_len( $k ) );
                        } elseif ( self::fuzzy_token_matches( $tokens, $k ) ) {
                            $best_hit_len = max( $best_hit_len, max( 2, self::str_len( $k ) - 1 ) );
                        }
                    }
                }
            }

            if ( $best_hit_len > 0 ) {
                $entry = [
                    'concept_key'    => $key,
                    'domain'         => $def['domain'],
                    'product_type'   => $def['product_type'],
                    'is_broad'       => ! empty( $def['is_broad'] ),
                    'keywords'       => $def['keywords'],
                    'narrowing_hint' => $def['narrowing_hint'],
                    'score'          => $best_hit_len + ( $hit_exact ? 5 : 0 ) + ( empty( $def['is_broad'] ) ? 10 : 0 ),
                ];
                if ( ! empty( $def['is_broad'] ) ) {
                    $broad_matches[] = $entry;
                } else {
                    $specific_matches[] = $entry;
                }
            }
        }

        usort( $specific_matches, function( $a, $b ) { return $b['score'] <=> $a['score']; } );
        usort( $broad_matches, function( $a, $b ) { return $b['score'] <=> $a['score']; } );

        // Primary concept: specific sub-concept ALWAYS takes precedence over broad parent when present!
        $primary = ! empty( $specific_matches ) ? $specific_matches[0] : ( ! empty( $broad_matches ) ? $broad_matches[0] : null );

        // Collect all active qualifiers from message + gender + filters['style']
        $qualifiers = [];
        if ( ! empty( $filters['style'] ) ) {
            $qualifiers[] = (string) $filters['style'];
        }
        if ( null !== $gender && '' !== $gender ) {
            $qualifiers[] = (string) $gender;
        }
        foreach ( self::qualifier_definitions() as $q_canon => $q_aliases ) {
            foreach ( $q_aliases as $qa ) {
                $qn = self::normalize_ar( $qa );
                if ( self::contains_term( $norm, $qn ) || ! empty( array_intersect( $token_stems, self::stem_variants( $qn ) ) ) ) {
                    if ( ! in_array( $q_canon, $qualifiers, true ) ) {
                        $qualifiers[] = $q_canon;
                    }
                    break;
                }
            }
        }

        return [
            'norm'             => $norm,
            'tokens'           => $tokens,
            'stems'            => $token_stems,
            'primary_concept'  => $primary,
            'specific_matches' => $specific_matches,
            'broad_matches'    => $broad_matches,
            'has_specific'     => ! empty( $specific_matches ),
            'qualifiers'       => array_values( array_unique( $qualifiers ) ),
        ];
    }

    /**
     * Collect normalized synonym phrases & stem tokens for a query using the concept lexicon.
     * Useful when an exact category is missing and category/product search expands via synonyms.
     *
     * @param string     $raw_message
     * @param array|null $analysis
     * @return string[]
     */
    public static function get_synonym_pool( $raw_message, $analysis = null ) {
        $analysis = is_array( $analysis ) ? $analysis : self::analyze_query( $raw_message );
        $pool = [];

        $norm = (string) ( $analysis['norm'] ?? self::normalize_ar( $raw_message ) );
        if ( '' !== $norm ) {
            $pool[] = $norm;
        }

        $concepts = [];
        if ( ! empty( $analysis['specific_matches'] ) ) {
            $concepts = $analysis['specific_matches'];
        } elseif ( ! empty( $analysis['primary_concept'] ) ) {
            $concepts = [ $analysis['primary_concept'] ];
        } elseif ( ! empty( $analysis['broad_matches'] ) ) {
            $concepts = $analysis['broad_matches'];
        }

        foreach ( $concepts as $concept ) {
            foreach ( (array) ( $concept['keywords'] ?? [] ) as $kw ) {
                $kn = self::normalize_ar( $kw );
                if ( '' === $kn ) {
                    continue;
                }
                $pool[] = $kn;
                if ( false === strpos( $kn, ' ' ) ) {
                    foreach ( self::stem_variants( $kn ) as $sv ) {
                        if ( self::str_len( $sv ) >= 3 ) {
                            $pool[] = $sv;
                        }
                    }
                }
            }
        }

        foreach ( (array) ( $analysis['tokens'] ?? [] ) as $tok ) {
            foreach ( self::stem_variants( $tok ) as $sv ) {
                if ( self::str_len( $sv ) >= 3 ) {
                    $pool[] = $sv;
                }
            }
        }

        return array_values( array_unique( array_filter( $pool ) ) );
    }

    /**
     * Resolve the best WooCommerce category node according to strict 4-tier priority rules:
     *   1. Specific child / sub-category matching user intent (and active parent context if narrowing)
     *   2. Deeper specialized sub-category matching qualifiers (e.g. "مخدات طبية")
     *      (or flag ambiguity if multiple close sub-categories exist)
     *   3. Parent category when no specialized child exists in store
     *   4. None -> caller proceeds to direct product search / honest clarification
     *
     * @return array{
     *   status: string, // 'resolved'|'ambiguous'|'none'
     *   term: array|null,
     *   candidates: array,
     *   analysis: array,
     *   matched_qualifier_category: bool,
     *   fallback_to_parent: bool
     * }
     */
    public static function resolve_hierarchical( $raw_message, $active_context = [], $gender = null, $filters = [] ) {
        if ( 0 === self::$avail_batch_depth ) {
            self::reset_request_avail_cache();
        }
        $synonym_enabled          = ! class_exists( 'SA_Search_Settings_Admin' ) || SA_Search_Settings_Admin::is_enabled( 'synonym_matching_enabled', true );
        $nearest_fallback_enabled = ! class_exists( 'SA_Search_Settings_Admin' ) || SA_Search_Settings_Admin::is_enabled( 'nearest_category_fallback_enabled', true );
        $enabled_cat_terms        = ( $synonym_enabled && class_exists( 'SA_Category_Response_Template_Generator' ) && method_exists( 'SA_Category_Response_Template_Generator', 'get_all_enabled_category_terms' ) )
            ? SA_Category_Response_Template_Generator::get_all_enabled_category_terms()
            : [];

        $tree = self::build_tree();
        $analysis = self::analyze_query( $raw_message, null, $gender, $filters );
        $synonym_pool = $synonym_enabled ? self::get_synonym_pool( $raw_message, $analysis ) : [];

        if ( empty( $tree ) ) {
            return [
                'status'                     => 'none',
                'term'                       => null,
                'candidates'                 => [],
                'analysis'                   => $analysis,
                'matched_qualifier_category' => false,
                'fallback_to_parent'         => false,
                'matched_via_synonym'        => false,
                'synonym_terms'              => $synonym_pool,
            ];
        }

        if ( self::is_non_shopping_chatter_or_address( $raw_message, $analysis['norm'] ?? null, $analysis ) ) {
            return [
                'status'                     => 'none',
                'term'                       => null,
                'candidates'                 => [],
                'analysis'                   => $analysis,
                'matched_qualifier_category' => false,
                'fallback_to_parent'         => false,
                'matched_via_synonym'        => false,
                'synonym_terms'              => [],
            ];
        }

        $active_cat_id    = (int) ( $active_context['category_id'] ?? 0 );
        $active_parent_id = (int) ( $active_context['parent_category_id'] ?? 0 );
        $primary          = $analysis['primary_concept'];
        $qualifiers       = $analysis['qualifiers'];
        $tokens           = $analysis['tokens'];
        $stems            = $analysis['stems'];
        $norm             = $analysis['norm'];

        // Generic modifiers (gender, container words) and qualifier tokens that do not alter core noun identity.
        $generic_modifiers = [ 'رجالي', 'رجاليه', 'للرجال', 'رجال', 'نسائي', 'نسائيه', 'للنساء', 'نساء', 'حريمي', 'بناتي', 'اطفال', 'للاطفال', 'للجنسين', 'متجر', 'قسم', 'تصنيف', 'منتج', 'منتجات', 'اشياء', 'اغراض' ];
        $qual_token_pool = [];
        $qual_aliases_map_all = self::qualifier_definitions();
        foreach ( $qualifiers as $q_canon ) {
            foreach ( ( $qual_aliases_map_all[ $q_canon ] ?? [ $q_canon ] ) as $qa ) {
                $qn = self::normalize_ar( $qa );
                if ( '' !== $qn ) {
                    $qual_token_pool = array_merge( $qual_token_pool, self::stem_variants( $qn ) );
                }
            }
        }
        $core_query_tokens = array_values( array_diff( $tokens, $generic_modifiers, $qual_token_pool ) );
        if ( empty( $core_query_tokens ) ) {
            $core_query_tokens = array_values( array_diff( $tokens, $generic_modifiers ) );
        }

        // Collect keyword pool for primary concept (specific sub-concept OR broad parent).
        $concept_stems = [];
        if ( $synonym_enabled && null !== $primary ) {
            foreach ( $primary['keywords'] as $kw ) {
                $kn = self::normalize_ar( $kw );
                if ( '' !== $kn ) {
                    $concept_stems[] = $kn;
                    if ( false === strpos( $kn, ' ' ) ) {
                        $concept_stems = array_merge( $concept_stems, self::stem_variants( $kn ) );
                    }
                }
            }
            $concept_stems = array_values( array_unique( $concept_stems ) );
        }

        $scored = [];
        foreach ( $tree as $tid => $node ) {
            $score = 0;
            $direct_node_hit = false;
            $direct_literal_hit = false;
            $matched_via_synonym = false;
            $matched_qual_on_node = false;
            $broad_parent_fallback_hit = false;

            $node_name = $node['name_norm'];
            $node_slug = $node['slug_norm'];
            $non_generic_node_tokens = array_values( array_diff( $node['tokens'], $generic_modifiers ) );
            $non_generic_node_stems  = array_values( array_diff( $node['stems'], $generic_modifiers ) );

            // A) Exact full-name or full-phrase match on node name
            if ( '' !== $norm && ( $node_name === $norm || $node_slug === $norm ) ) {
                $score += 340;
                $direct_node_hit = true;
                $direct_literal_hit = true;
            } elseif ( '' !== $norm && self::contains_term( $norm, $node_name ) ) {
                $score += 240;
                $direct_node_hit = true;
                $direct_literal_hit = true;
            }

            // B) Morphological / token / fuzzy match directly against this node's own name & slug
            $non_product_adjectives_and_noise = [
                'صغير', 'صغيره', 'صغار', 'كبير', 'كبيره', 'كبار', 'سلام', 'سلامه',
                'طويل', 'طويله', 'عريض', 'عريضه', 'جديد', 'جديده', 'قديم', 'قديمه',
                'جميل', 'جميله', 'رائع', 'ممتاز', 'عادي', 'عاديه', 'رئيسي', 'رئيسيه',
                'خاص', 'خاصه', 'عام', 'عامه', 'اخر', 'اخري', 'متوسط', 'متوسطه',
                'منتج', 'منتجات', 'مقارب', 'مقاربه', 'قريب', 'قريبه', 'مشابه', 'مشابهه',
                'مناسب', 'مناسبه', 'اخيره', 'حديثه',
            ];
            if ( ! empty( $tokens ) && ! empty( $node['stems'] ) ) {
                $stem_overlap = array_intersect( $stems, $non_generic_node_stems );
                if ( ! empty( $stem_overlap ) ) {
                    // Check how many node tokens actually matched directly via stems
                    $matched_node_token_count = 0;
                    $matched_non_adj_count    = 0;
                    foreach ( $non_generic_node_tokens as $nt ) {
                        if ( ! empty( array_intersect( $stems, self::stem_variants( $nt ) ) ) ) {
                            $matched_node_token_count++;
                            if ( ! in_array( $nt, $non_product_adjectives_and_noise, true ) ) {
                                $matched_non_adj_count++;
                            }
                        }
                    }
                    $node_den = max( 1, count( $non_generic_node_tokens ) );
                    $coverage = $matched_node_token_count / $node_den;
                    $full_node_covered = ( $matched_node_token_count >= count( $non_generic_node_tokens ) );
                    $core_query_covered = ( count( $core_query_tokens ) <= 1 ) || ( $matched_node_token_count >= count( $core_query_tokens ) );

                    if ( null === $primary && 0 === $matched_non_adj_count ) {
                        // Standalone modifier/adjective overlap without any product noun ("صغير" -> "بناتي صغار", "سلام" -> "أدوات السلامة"): keep well below MIN_CONFIDENCE_SCORE.
                        $score += 45;
                    } elseif ( $full_node_covered && $core_query_covered ) {
                        $score += (int) round( 180 + ( 80 * min( 1.0, $coverage ) ) );
                        $direct_node_hit = true;
                        $direct_literal_hit = true;
                    } else {
                        // Partial overlap only (e.g. "شمس" in "واقي شمس" vs "الحماية من الشمس"): reward modestly without claiming direct literal match.
                        $score += (int) round( 90 + ( 60 * min( 1.0, $coverage ) ) );
                        if ( empty( $core_query_tokens ) ) {
                            $direct_node_hit = true;
                        }
                    }
                } else {
                    // Check bounded typo tolerance between user tokens and node tokens
                    foreach ( $non_generic_node_tokens as $nt ) {
                        if ( in_array( $nt, $non_product_adjectives_and_noise, true ) ) {
                            continue;
                        }
                        if ( self::str_len( $nt ) >= 5 && self::fuzzy_token_matches( $tokens, $nt ) ) {
                            $score += 145;
                            $direct_node_hit = true;
                            if ( count( $non_generic_node_tokens ) <= 1 ) {
                                $direct_literal_hit = true;
                            }
                            break;
                        }
                    }
                }
            }

            // C) Concept match (synonyms + dialects):
            // Distinguish direct literal match vs synonym category resolution vs broad parent fallback!
            if ( ! empty( $concept_stems ) ) {
                $node_matches_concept = false;
                if ( in_array( $node_name, $concept_stems, true ) ) {
                    $node_matches_concept = true;
                    $score += 240;
                    $direct_node_hit = true;
                } elseif ( ! empty( array_intersect( $node['stems'], $concept_stems ) ) ) {
                    $node_matches_concept = true;
                    $score += 210;
                    $direct_node_hit = true;
                } else {
                    foreach ( $concept_stems as $cs ) {
                        if ( false !== strpos( $cs, ' ' ) && self::contains_term( $node_name, $cs ) ) {
                            $node_matches_concept = true;
                            $score += 205;
                            $direct_node_hit = true;
                            break;
                        }
                    }
                }

                if ( $node_matches_concept && ! $direct_literal_hit ) {
                    $matched_via_synonym = true;
                }

                // If user asked for a specific sub-item (e.g. "مخدة" or "واقي شمس") belonging to a domain,
                // score root broad parent (95) or intermediate skincare parent (105) as fallback when direct & synonym nodes are absent.
                if ( $nearest_fallback_enabled && ! $node_matches_concept && null !== $primary && ! empty( $primary['domain'] ) && $node['domain'] === $primary['domain'] ) {
                    $is_skincare_intermediate = ( 'beauty' === $primary['domain'] && false !== strpos( $node_name, 'بشره' ) );
                    if ( 0 === $node['depth'] || $is_skincare_intermediate ) {
                        $score += $is_skincare_intermediate ? 110 : 95;
                        $broad_parent_fallback_hit = true;
                    }
                }
            }

            // C.2) Admin-configured enabled category card keywords & synonyms (never active for disabled cards).
            if ( ! empty( $enabled_cat_terms[ $tid ] ) && '' !== $norm ) {
                $custom_hit = false;
                $matched_custom_terms = [];
                foreach ( (array) $enabled_cat_terms[ $tid ] as $ct ) {
                    $cn = self::normalize_ar( $ct );
                    if ( '' === $cn || self::str_len( $cn ) < 2 ) {
                        continue;
                    }
                    $ct_hit = false;
                    if ( $norm === $cn || self::contains_term( $norm, $cn ) ) {
                        $ct_hit = true;
                    } elseif ( false === strpos( $cn, ' ' ) && ! empty( array_intersect( $stems, self::stem_variants( $cn ) ) ) ) {
                        $ct_hit = true;
                    }
                    if ( $ct_hit ) {
                        $custom_hit = true;
                        $matched_custom_terms[] = $cn;
                    }
                }
                if ( $custom_hit ) {
                    $score += 215;
                    $direct_node_hit = true;
                    if ( ! $direct_literal_hit ) {
                        $matched_via_synonym = true;
                    }
                    foreach ( $matched_custom_terms as $mct ) {
                        if ( ! in_array( $mct, $synonym_pool, true ) ) {
                            $synonym_pool[] = $mct;
                        }
                    }
                }
            }

            // D) Qualifier matching (e.g. "طبي" on "مخدات طبية", or "رجالي" on "أحذية رجالية")
            if ( ! empty( $qualifiers ) ) {
                $qual_aliases_map = self::qualifier_definitions();
                foreach ( $qualifiers as $q ) {
                    if ( 'رجالي' === $q || 'نسائي' === $q || 'أطفال' === $q ) {
                        continue; // Gender scored with strict guard below
                    }
                    $q_list = $qual_aliases_map[ $q ] ?? [ $q ];
                    $q_stems = [];
                    foreach ( $q_list as $qa ) {
                        $q_stems = array_merge( $q_stems, self::stem_variants( $qa ) );
                    }
                    if ( ! empty( array_intersect( $node['stems'], array_unique( $q_stems ) ) ) || self::contains_term( $node_name, self::normalize_ar( $q ) ) ) {
                        // Reward qualifier ONLY strongly when node also shares the domain/concept or is under an active matching ancestor
                        if ( $direct_node_hit || ( null !== $primary && $node['domain'] === $primary['domain'] ) || ( $active_cat_id > 0 && in_array( $active_cat_id, $node['ancestor_ids'], true ) ) ) {
                            $score += 185;
                            $matched_qual_on_node = true;
                        } else {
                            // Weak standalone qualifier match without noun context
                            $score += 65;
                        }
                    }
                }
            }

            // If user requested a specific sub-category explicitly AND this node is just an ancestor
            // of another matching node (or broad parent), do NOT let the broad parent steal depth bonuses.
            if ( $score <= 0 ) {
                continue;
            }

            // Guard acne / blemish inquiries from matching anti-wrinkle / anti-aging categories
            $wants_acne_only = (bool) preg_match( '/(?:حب الشباب|حبوب|بثور|رؤوس سوداء|acne|pimples|blemish)/u', $norm )
                && ! preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', $norm );
            if ( $wants_acne_only && preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', $node['path_norm'] . ' ' . $node_slug ) ) {
                $score -= 400;
            }

            // E) Gender scoring & opposite-gender guard (checks full ancestor path_norm + slug so parent gender is inherited)
            $node_gender = self::extract_node_gender( ( $node['path_norm'] ?? $node_name ) . ' ' . $node_slug );
            if ( null !== $gender ) {
                if ( $node_gender === $gender ) {
                    $score += 125;
                } elseif ( null !== $node_gender && 'للجنسين' !== $node_gender && $node_gender !== $gender ) {
                    $score -= 500;
                }
            } elseif ( null !== $node_gender ) {
                // User didn't mention gender: keep non-gendered parent ahead of gendered children (stronger than +40 depth bonus)
                $score -= 60;
            }

            // F) Hierarchical depth & active context narrowing bonus
            if ( $direct_node_hit ) {
                if ( $node['depth'] > 0 ) {
                    // Deeper specialized categories beat broad parents when they directly match
                    $score += ( 40 * min( 3, $node['depth'] ) );
                }
                // Context narrowing boost: e.g. previous turn was "المفروشات" (60) and now customer says "مخدات"
                if ( $active_cat_id > 0 && in_array( $active_cat_id, $node['ancestor_ids'], true ) ) {
                    $score += 115;
                } elseif ( $active_parent_id > 0 && in_array( $active_parent_id, $node['ancestor_ids'], true ) ) {
                    $score += 55;
                }
            }

            // Penalize if customer asked a broad parent term ONLY (e.g. "هل عندكم مفروشات؟") and node is a child
            // that didn't match the broad parent word directly
            if ( null !== $primary && ! empty( $primary['is_broad'] ) && ! $direct_node_hit && $node['depth'] > 0 ) {
                $score -= 60;
            }

            if ( $score < self::MIN_CONFIDENCE_SCORE ) {
                continue;
            }

            // Verify node actually has published in-stock products (directly or in descendants)
            $avail = self::get_node_available_count( $node, $tree );
            if ( $avail <= 0 ) {
                continue;
            }

            $scored[] = [
                'node'                 => $node,
                'score'                => $score,
                'avail'                => $avail,
                'direct_node_hit'      => $direct_node_hit,
                'direct_literal_hit'   => $direct_literal_hit,
                'matched_via_synonym'  => $matched_via_synonym,
                'matched_qualifier'    => $matched_qual_on_node,
                'broad_parent_fallback'=> $broad_parent_fallback_hit,
            ];
        }

        if ( empty( $scored ) ) {
            return [
                'status'                     => 'none',
                'term'                       => null,
                'candidates'                 => [],
                'analysis'                   => $analysis,
                'matched_qualifier_category' => false,
                'fallback_to_parent'         => false,
                'matched_via_synonym'        => false,
                'synonym_terms'              => $synonym_pool,
            ];
        }

        usort( $scored, function( $a, $b ) {
            if ( $a['score'] !== $b['score'] ) {
                return $b['score'] <=> $a['score'];
            }
            if ( $a['node']['depth'] !== $b['node']['depth'] ) {
                return $b['node']['depth'] <=> $a['node']['depth'];
            }
            return $b['avail'] <=> $a['avail'];
        } );

        $top = $scored[0];

        // Ambiguity Check: Multiple distinct, closely scored categories where neither is an ancestor of the other
        $close_competitors = [ $top ];
        foreach ( array_slice( $scored, 1, 5 ) as $cand ) {
            if ( ( $top['score'] - $cand['score'] ) <= self::AMBIGUITY_MARGIN ) {
                $tid_a = (int) $top['node']['term_id'];
                $tid_b = (int) $cand['node']['term_id'];
                $is_parent_child = in_array( $tid_a, $cand['node']['ancestor_ids'], true )
                    || in_array( $tid_b, $top['node']['ancestor_ids'], true );
                if ( ! $is_parent_child ) {
                    $close_competitors[] = $cand;
                }
            }
        }

        // Only trigger ambiguity when there are 2+ sibling/overlapping candidates AND top didn't win by exact full name match
        $top_exact_full = ( $top['node']['name_norm'] === $norm );
        if ( count( $close_competitors ) >= 2 && ! $top_exact_full ) {
            $formatted_cands = [];
            foreach ( array_slice( $close_competitors, 0, 4 ) as $c ) {
                $formatted_cands[] = self::format_public_term( $c['node'], $tree );
            }
            return [
                'status'                     => 'ambiguous',
                'term'                       => self::format_public_term( $top['node'], $tree ),
                'candidates'                 => $formatted_cands,
                'analysis'                   => $analysis,
                'matched_qualifier_category' => false,
                'fallback_to_parent'         => false,
                'matched_via_synonym'        => false,
                'synonym_terms'              => $synonym_pool,
            ];
        }

        return [
            'status'                     => 'resolved',
            'term'                       => self::format_public_term( $top['node'], $tree ),
            'candidates'                 => [ self::format_public_term( $top['node'], $tree ) ],
            'analysis'                   => $analysis,
            'matched_qualifier_category' => ! empty( $top['matched_qualifier'] ),
            'fallback_to_parent'         => ! empty( $top['broad_parent_fallback'] ),
            'matched_via_synonym'        => ! empty( $top['matched_via_synonym'] ),
            'synonym_terms'              => $synonym_pool,
        ];
    }

    /**
     * Check whether a resolved category image URL is genuine (non-empty and non-placeholder).
     */
    public static function is_valid_custom_term_image_url( $url ) {
        if ( ! is_string( $url ) ) {
            return false;
        }
        $clean = trim( $url );
        if ( '' === $clean || ! filter_var( $clean, FILTER_VALIDATE_URL ) ) {
            return false;
        }
        $lower = strtolower( $clean );
        $blocked = [
            'woocommerce-placeholder',
            '/placeholder.',
            'placeholder.png',
            'placeholder.jpg',
            'placeholder.jpeg',
            'placeholder.webp',
            'no-image',
            'no_image',
            'default-product',
        ];
        foreach ( $blocked as $marker ) {
            if ( false !== strpos( $lower, $marker ) ) {
                return false;
            }
        }
        if ( function_exists( 'wc_placeholder_img_src' ) ) {
            $wc_ph = trim( (string) wc_placeholder_img_src() );
            if ( '' !== $wc_ph && 0 === strcasecmp( $clean, $wc_ph ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve custom WooCommerce category image (thumbnail_id or custom category meta keys).
     * Checks the category itself first, then walks ancestor_ids closest-to-root if child has no custom image.
     * Never fabricates or returns placeholder URLs.
     */
    public static function resolve_term_image( $term_id, array $ancestor_ids = [], $preferred_size = 'large' ) {
        $term_id = (int) $term_id;
        if ( $term_id <= 0 || ! function_exists( 'get_term_meta' ) ) {
            return '';
        }

        $candidate_ids = [ $term_id ];
        if ( ! empty( $ancestor_ids ) ) {
            foreach ( array_reverse( array_map( 'intval', $ancestor_ids ) ) as $aid ) {
                if ( $aid > 0 && ! in_array( $aid, $candidate_ids, true ) ) {
                    $candidate_ids[] = $aid;
                }
            }
        }

        $meta_keys = [
            'thumbnail_id',
            'category_image',
            'cat_image',
            'banner_id',
            'image_id',
            'header_image',
            'sa_category_image',
        ];

        foreach ( $candidate_ids as $cid ) {
            foreach ( $meta_keys as $mkey ) {
                $raw = get_term_meta( $cid, $mkey, true );
                if ( is_array( $raw ) ) {
                    $raw = $raw['id'] ?? $raw['url'] ?? '';
                }
                if ( is_numeric( $raw ) && (int) $raw > 0 ) {
                    $att_id = (int) $raw;
                    $url = '';
                    if ( function_exists( 'wp_get_attachment_image_url' ) ) {
                        $url = (string) (
                            wp_get_attachment_image_url( $att_id, $preferred_size )
                            ?: wp_get_attachment_image_url( $att_id, 'medium' )
                            ?: wp_get_attachment_image_url( $att_id, 'full' )
                        );
                    }
                    if ( '' === $url && function_exists( 'wp_get_attachment_url' ) ) {
                        $url = (string) wp_get_attachment_url( $att_id );
                    }
                    if ( self::is_valid_custom_term_image_url( $url ) ) {
                        return esc_url_raw( $url );
                    }
                } elseif ( is_string( $raw ) && self::is_valid_custom_term_image_url( $raw ) ) {
                    return esc_url_raw( trim( $raw ) );
                }
            }
        }

        return '';
    }

    /**
     * Format a tree node into the unified public term metadata array.
     */
    public static function format_public_term( $node, $tree = null ) {
        $tree = is_array( $tree ) ? $tree : self::build_tree();
        $avail = self::get_node_available_count( $node, $tree );
        $children = [];
        foreach ( $node['children_ids'] as $cid ) {
            if ( isset( $tree[ $cid ] ) && self::get_node_available_count( $tree[ $cid ], $tree ) > 0 ) {
                $children[] = [
                    'term_id' => (int) $tree[ $cid ]['term_id'],
                    'name'    => (string) $tree[ $cid ]['name'],
                    'url'     => (string) $tree[ $cid ]['url'],
                ];
            }
        }
        $image = self::resolve_term_image(
            (int) $node['term_id'],
            (array) ( $node['ancestor_ids'] ?? [] ),
            'large'
        );
        return [
            'term_id'            => (int) $node['term_id'],
            'name'               => (string) $node['name'],
            'slug'               => (string) $node['slug'],
            'parent_id'          => (int) $node['parent_id'],
            'parent_name'        => (string) $node['parent_name'],
            'category_path'      => (string) $node['path'],
            'category_level'     => (int) $node['depth'],
            'is_subcategory'     => $node['parent_id'] > 0,
            'url'                => (string) $node['url'],
            'image'              => $image,
            'product_count'      => $avail,
            'domain'             => (string) $node['domain'],
            'child_categories'   => $children,
        ];
    }

    /**
     * Compute real in-stock published product count for a node (including descendants).
     */
    public static function get_node_available_count( &$node, $tree ) {
        $tid = (int) ( $node['term_id'] ?? 0 );
        if ( $tid > 0 && array_key_exists( $tid, self::$avail_cache ) ) {
            $node['available_count'] = self::$avail_cache[ $tid ];
            return (int) $node['available_count'];
        }
        $tr_key = ( $tid > 0 && function_exists( 'get_transient' ) ) ? ( 'sa_cat_avail_cnt_v1_' . $tid ) : '';
        if ( '' !== $tr_key ) {
            $cached_cnt = get_transient( $tr_key );
            if ( false !== $cached_cnt && is_numeric( $cached_cnt ) ) {
                $node['available_count'] = (int) $cached_cnt;
                self::$avail_cache[ $tid ] = (int) $cached_cnt;
                return (int) $cached_cnt;
            }
        }
        if ( null !== $node['available_count'] ) {
            return (int) $node['available_count'];
        }
        $slugs = [ (string) $node['slug'] ];
        foreach ( self::get_descendant_ids( $node['term_id'], $tree ) as $did ) {
            if ( ! empty( $tree[ $did ]['slug'] ) ) {
                $slugs[] = (string) $tree[ $did ]['slug'];
            }
        }
        $slugs = array_values( array_unique( array_filter( $slugs ) ) );

        $available = 0;
        if ( function_exists( 'wc_get_products' ) && ! empty( $slugs ) ) {
            $products = wc_get_products( [
                'status'       => 'publish',
                'visibility'   => 'visible',
                'limit'        => 25,
                'return'       => 'ids',
                'category'     => $slugs,
                'stock_status' => 'instock',
            ] );
            if ( is_array( $products ) ) {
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
            }
        } else {
            $available = max( 0, (int) $node['direct_count'] );
        }

        if ( $available <= 0 && (int) $node['direct_count'] > 0 && ! function_exists( 'wc_get_products' ) ) {
            $available = (int) $node['direct_count'];
        }
        $node['available_count'] = $available;
        if ( $tid > 0 ) {
            self::$avail_cache[ $tid ] = $available;
            if ( '' !== $tr_key && function_exists( 'set_transient' ) ) {
                set_transient( $tr_key, $available, 180 );
            }
        }
        return $available;
    }

    /**
     * List top-level or active store categories that actually have available products.
     */
    public static function get_available_store_categories( $limit = 5 ) {
        $tree = self::build_tree();
        $out = [];
        foreach ( $tree as $node ) {
            if ( 0 === (int) $node['parent_id'] && self::get_node_available_count( $node, $tree ) > 0 ) {
                $out[] = (string) $node['name'];
                if ( count( $out ) >= $limit ) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Resolve public category metadata for a known WooCommerce term_id.
     */
    public static function resolve_term_by_id( $term_id ) {
        $term_id = (int) $term_id;
        if ( $term_id <= 0 ) {
            return null;
        }
        $tree = self::build_tree();
        if ( empty( $tree[ $term_id ] ) ) {
            return null;
        }
        return self::format_public_term( $tree[ $term_id ], $tree );
    }

    /**
     * Pick the deepest, most specific verified WooCommerce category among a product's term IDs.
     * Prefers subcategories with available in-stock alternatives over broad parents.
     */
    public static function infer_best_category_for_product_ids( $term_ids, $gender = null ) {
        if ( 0 === self::$avail_batch_depth ) {
            self::reset_request_avail_cache();
        }
        $term_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $term_ids ) ) ) );
        if ( empty( $term_ids ) ) {
            return null;
        }
        $tree = self::build_tree();
        $scored = [];
        foreach ( $term_ids as $tid ) {
            if ( empty( $tree[ $tid ] ) ) {
                continue;
            }
            $node  = $tree[ $tid ];
            $avail = self::get_node_available_count( $node, $tree );
            $score = 100 + ( (int) $node['depth'] * 50 );
            if ( $avail > 0 ) {
                $score += 60;
            }
            $node_gender = self::extract_node_gender( ( $node['path_norm'] ?? $node['name_norm'] ) . ' ' . $node['slug_norm'] );
            if ( null !== $gender ) {
                if ( $node_gender === $gender ) {
                    $score += 80;
                } elseif ( null !== $node_gender && 'للجنسين' !== $node_gender && $node_gender !== $gender ) {
                    $score -= 200;
                }
            }
            $scored[] = [ 'node' => $node, 'score' => $score, 'avail' => $avail ];
        }
        if ( empty( $scored ) ) {
            return null;
        }
        usort( $scored, function( $a, $b ) {
            if ( $a['score'] !== $b['score'] ) {
                return $b['score'] <=> $a['score'];
            }
            if ( $a['node']['depth'] !== $b['node']['depth'] ) {
                return $b['node']['depth'] <=> $a['node']['depth'];
            }
            return $b['avail'] <=> $a['avail'];
        } );
        return self::format_public_term( $scored[0]['node'], $tree );
    }

    /**
     * Product-domain clue dictionary used ONLY to map an uncategorized product query
     * (e.g. "اشتي فهرنهايت" or "سوفاج" or "اير ماكس") to an EXISTING real store domain/category.
     * Never creates synthetic categories or fake URLs.
     */
    private static function domain_product_clues() {
        return [
            'perfumes' => [
                'فهرنهايت', 'fahrenheit', 'سوفاج', 'sauvage', 'ديور', 'dior', 'شانيل', 'chanel',
                'بلو دي شانيل', 'bleu de chanel', 'كريد', 'creed', 'افينتوس', 'أفينتوس', 'aventus',
                'توم فورد', 'tom ford', 'عود وود', 'oud wood', 'جيفنشي', 'givenchy', 'جنتلمان', 'gentleman',
                'فرزاتشي', 'فيرزاتشي', 'versace', 'ارماني', 'أرماني', 'armani', 'ايف سان لوران', 'ysl',
                'باكو رابان', 'paco rabanne', 'انفكتوس', 'invictus', 'ون مليون', 'one million',
                'بلاك اوبيوم', 'black opium', 'جود جيرل', 'good girl', 'بوس', 'hugo boss',
                'لافي اي بيل', 'la vie est belle', 'كوكو مدموزيل', 'coco mademoiselle',
                'كارولينا هيريرا', 'carolina herrera', 'مانسيرا', 'mancera', 'مونتال', 'montale',
                'أمواج', 'امواج', 'amouage', 'لطافة', 'lattafa', 'رصاصي', 'rasasi', 'العربية للعود', 'عبدالصمد',
                'بارفان', 'تواليت', 'او دو', 'برفيوم', 'parfum', 'eau de', 'edt', 'edp',
            ],
            'shoes' => [
                'نايك', 'نايكي', 'nike', 'اديداس', 'أديداس', 'adidas', 'سكيتشرز', 'سكيتشرس', 'skechers',
                'بوما', 'puma', 'ريبوك', 'reebok', 'نيو بالانس', 'new balance', 'اسيكس', 'asics',
                'اير ماكس', 'air max', 'جوردن', 'air jordan', 'jordan', 'الترا بوست', 'ultraboost',
                'سوبر ستار', 'superstar', 'كونفرس', 'converse', 'فانز', 'vans',
            ],
            'watches' => [
                'كاسيو', 'casio', 'جي شوك', 'g-shock', 'g shock', 'سيكو', 'seiko', 'سيتيزن', 'citizen',
                'رولكس', 'rolex', 'اوميغا', 'omega', 'تيسوت', 'tissot', 'فوسيل', 'fossil',
                'ابل واتش', 'apple watch', 'امازفيت', 'amazfit', 'مي باند', 'mi band', 'كرونوغراف', 'chronograph',
            ],
            'beauty' => [
                'لوريال', 'loreal', 'لاروش', 'la roche', 'سيرافي', 'cerave', 'فيشي', 'vichy',
                'نيتروجينا', 'neutrogena', 'ذا اورديناري', 'the ordinary', 'نياسيناميد', 'niacinamide',
                'هيالورونيك', 'hyaluronic', 'فيتامين سي', 'ريتينول', 'retinol', 'مايبيلين', 'maybelline',
                'ماك', 'sephora', 'سيفورا', 'هدى بيوتي', 'huda beauty', 'موسكينو',
            ],
            'electronics' => [
                'ايفون', 'أيفون', 'iphone', 'سامسونج', 'samsung', 'جالكسي', 'galaxy', 's25', 's24',
                'شاومي', 'xiaomi', 'هواوي', 'huawei', 'ريدمي', 'redmi', 'انكر', 'anker', 'بيلكن', 'belkin',
                'شاحن', 'شواحن', 'charger', 'جوال', 'جوالات', 'سوني', 'sony', 'جي بي ال', 'jbl', 'ماك بوك', 'macbook', 'ايباد', 'ipad', 'بلايستيشن', 'playstation',
            ],
        ];
    }

    /**
     * Infer a real existing WooCommerce category from a specific product query
     * even when the customer did not mention the category name explicitly (e.g. "اشتي فهرنهايت").
     * Strictly returns only verified categories that exist in build_tree() with products/valid URLs.
     */
    public static function infer_category_from_text_signals( $raw_text, $tokens = [], $gender = null ) {
        if ( 0 === self::$avail_batch_depth ) {
            self::reset_request_avail_cache();
        }
        $tree = self::build_tree();
        if ( empty( $tree ) ) {
            return null;
        }

        $norm = self::normalize_ar( (string) $raw_text );
        $all_tokens = array_values( array_unique( array_filter( array_merge(
            self::significant_tokens( $norm ),
            array_map( [ __CLASS__, 'normalize_ar' ], (array) $tokens )
        ) ) ) );

        // 1) Check direct token/stem overlap against real WC category nodes first.
        $best_direct = null;
        $best_direct_score = 0;
        foreach ( $tree as $node ) {
            $overlap = array_intersect( $all_tokens, (array) $node['stems'] );
            if ( ! empty( $overlap ) ) {
                $avail = self::get_node_available_count( $node, $tree );
                if ( $avail <= 0 ) {
                    continue;
                }
                $score = count( $overlap ) * 100 + ( (int) $node['depth'] * 25 );
                if ( $score > $best_direct_score ) {
                    $best_direct_score = $score;
                    $best_direct = $node;
                }
            }
        }
        if ( null !== $best_direct ) {
            return [
                'term'              => self::format_public_term( $best_direct, $tree ),
                'domain'            => $best_direct['domain'],
                'inferred_via'      => 'taxonomy_tokens',
                'confidence'        => 'high',
            ];
        }

        // 2) Infer domain from well-known product brand/model clues and match ONLY if store has a category in that domain!
        $matched_domain = null;
        $matched_clue   = '';
        foreach ( self::domain_product_clues() as $domain => $clues ) {
            foreach ( $clues as $clue ) {
                $cn = self::normalize_ar( $clue );
                if ( '' !== $cn && ( self::contains_term( $norm, $cn ) || in_array( $cn, $all_tokens, true ) ) ) {
                    $matched_domain = $domain;
                    $matched_clue   = $clue;
                    break 2;
                }
            }
        }

        // 3) Also check existing catalog product tags/names/brands to infer category when clue dictionary doesn't cover a store-specific brand
        if ( null === $matched_domain && ! empty( $all_tokens ) && function_exists( 'wc_get_products' ) ) {
            $sample_entries = function_exists( 'get_transient' ) ? get_transient( 'sa_cat_signal_sample_v1' ) : false;
            if ( ! is_array( $sample_entries ) ) {
                $sample = wc_get_products( [
                    'status' => 'publish',
                    'limit'  => 30,
                    'return' => 'objects',
                ] );
                if ( is_array( $sample ) && function_exists( 'update_object_term_cache' ) ) {
                    $sample_ids = [];
                    foreach ( $sample as $sp ) {
                        if ( is_object( $sp ) && method_exists( $sp, 'get_id' ) ) {
                            $spid = (int) $sp->get_id();
                            if ( $spid > 0 ) {
                                $sample_ids[] = $spid;
                            }
                        }
                    }
                    if ( ! empty( $sample_ids ) ) {
                        update_object_term_cache( $sample_ids, 'product' );
                    }
                }
                $sample_entries = [];
                foreach ( (array) $sample as $prod ) {
                    if ( ! is_object( $prod ) || ! method_exists( $prod, 'get_name' ) ) {
                        continue;
                    }
                    $pname = self::normalize_ar( (string) $prod->get_name() );
                    $brand_attr = method_exists( $prod, 'get_attribute' ) ? self::normalize_ar( (string) $prod->get_attribute( 'pa_brand' ) ) : '';
                    $cids = method_exists( $prod, 'get_category_ids' ) ? array_map( 'intval', (array) $prod->get_category_ids() ) : [];
                    $sample_entries[] = [
                        'blob' => trim( $pname . ' ' . $brand_attr ),
                        'cids' => $cids,
                    ];
                }
                if ( function_exists( 'set_transient' ) && ! empty( $sample_entries ) ) {
                    set_transient( 'sa_cat_signal_sample_v1', $sample_entries, 180 );
                }
            }
            $cat_vote = [];
            foreach ( $sample_entries as $entry ) {
                $pblob = (string) ( $entry['blob'] ?? '' );
                if ( '' === $pblob ) {
                    continue;
                }
                $hits = 0;
                foreach ( $all_tokens as $tk ) {
                    if ( self::str_len( $tk ) >= 3 && false !== strpos( $pblob, $tk ) ) {
                        $hits++;
                    }
                }
                if ( $hits > 0 ) {
                    foreach ( (array) ( $entry['cids'] ?? [] ) as $cid ) {
                        $cid = (int) $cid;
                        if ( isset( $tree[ $cid ] ) ) {
                            $cat_vote[ $cid ] = ( $cat_vote[ $cid ] ?? 0 ) + $hits;
                        }
                    }
                }
            }
            if ( ! empty( $cat_vote ) ) {
                arsort( $cat_vote );
                $top_cid = (int) array_key_first( $cat_vote );
                $inferred = self::infer_best_category_for_product_ids( array_keys( $cat_vote ), $gender );
                if ( null !== $inferred ) {
                    return [
                        'term'         => $inferred,
                        'domain'       => $inferred['domain'] ?? 'general',
                        'inferred_via' => 'catalog_similarity',
                        'confidence'   => 'medium',
                    ];
                }
            }
        }

        if ( null !== $matched_domain ) {
            $domain_candidates = [];
            foreach ( $tree as $node ) {
                if ( $node['domain'] !== $matched_domain ) {
                    continue;
                }
                $avail = self::get_node_available_count( $node, $tree );
                if ( $avail <= 0 ) {
                    continue;
                }
                $score = 100 + ( (int) $node['depth'] * 30 );
                $node_gender = self::extract_node_gender( ( $node['path_norm'] ?? $node['name_norm'] ) . ' ' . $node['slug_norm'] );
                if ( null !== $gender ) {
                    if ( $node_gender === $gender ) {
                        $score += 90;
                    } elseif ( null !== $node_gender && 'للجنسين' !== $node_gender && $node_gender !== $gender ) {
                        $score -= 200;
                    }
                } elseif ( null !== $node_gender ) {
                    $score -= 15; // Prefer general domain category when no gender stated
                }
                $domain_candidates[] = [ 'node' => $node, 'score' => $score, 'avail' => $avail ];
            }
            if ( ! empty( $domain_candidates ) ) {
                usort( $domain_candidates, function( $a, $b ) {
                    if ( $a['score'] !== $b['score'] ) {
                        return $b['score'] <=> $a['score'];
                    }
                    return $b['avail'] <=> $a['avail'];
                } );
                return [
                    'term'         => self::format_public_term( $domain_candidates[0]['node'], $tree ),
                    'domain'       => $matched_domain,
                    'inferred_via' => 'domain_clue:' . $matched_clue,
                    'confidence'   => 'high',
                ];
            }
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // Linguistic & Utility Helpers
    // -------------------------------------------------------------------------

    private static function infer_domain_from_node( $name_norm, $path_names ) {
        $blob = self::normalize_ar( $name_norm . ' ' . implode( ' ', $path_names ) );
        foreach ( self::concept_definitions() as $def ) {
            foreach ( $def['keywords'] as $kw ) {
                $kn = self::normalize_ar( $kw );
                if ( '' !== $kn && self::contains_term( $blob, $kn ) ) {
                    return $def['domain'];
                }
            }
        }
        return 'general';
    }

    private static function extract_node_gender( $text ) {
        $norm = self::normalize_ar( $text );
        $map = [
            'رجالي'   => [ 'رجالي', 'رجاليه', 'للرجال', 'رجال', 'men', 'mens' ],
            'نسائي'   => [ 'نسائي', 'نسائيه', 'للنساء', 'نساء', 'حريمي', 'بناتي', 'women', 'womens', 'ladies' ],
            'أطفال'   => [ 'اطفال', 'للاطفال', 'بيبي', 'kids', 'children' ],
            'للجنسين' => [ 'للجنسين', 'unisex' ],
        ];
        foreach ( $map as $g => $aliases ) {
            foreach ( $aliases as $a ) {
                if ( self::contains_term( $norm, self::normalize_ar( $a ) ) ) {
                    return $g;
                }
            }
        }
        return null;
    }

    public static function is_non_shopping_chatter_or_address( $raw_message, $norm = null, $analysis = null ) {
        $raw  = trim( (string) $raw_message );
        $norm = null === $norm ? self::normalize_ar( $raw ) : self::normalize_ar( (string) $norm );
        if ( '' === $norm ) {
            return true;
        }

        // Pure WhatsApp media / call links / OTP / Meta test / Meta ad privacy / bank card SMS / automated bank IVR noise.
        if ( preg_match( '/(?:verification code|تم إرسال .*صورة|تم إرسال ملصق|رسالة صوتية|رساله صوتيه|تفاعل بالرمز|جارٍ التحقق من رسائل جديدة|جارٍ حذف الدردشة|في انتظار هذه الرسالة|بدأت هذه الدردشة من إعلان على meta|مشاركة البيانات للأنشطة المتعلقة بالعملاء|this chat started from an ad on meta|الإدخال غير صالح|الادخال غير صالح|رقم السؤال من الخيارات|kuraimi|call\.whatsapp\.com|مكالمة\s+(?:فيديو|صوتية)\s+عبر\s+واتساب|welcome and congratulations|whatsapp business platform|تم\s+خصم\s+.*?(?:مقابل\s+تغذية\s+بطاقة|رصيدك|\*\*\*\d{4}))/iu', $raw ) ) {
            return true;
        }

        // Customer bank remittance / payment transfer notices (never search "أودع" as product).
        if ( preg_match( '/(?:اودع\/|اودع\s+لك|لحسابك|رسلت\s+الفلوس|حولت\s+الفلوس|حولت\s+المبلغ|الفلوس\s+ناقصه|ناقصه\s+الفلوس)/u', $norm ) ) {
            return true;
        }

        // Strip common Meta click-to-WhatsApp greetings (Spanish, English, Arabic) without product intent.
        $stripped_meta = trim( (string) preg_replace( '/(?:¡?hola!?\s*quiero\s+m[aá]s\s+informaci[oó]n|hello!?\s*i\s*want\s*more\s*info|مرحبا[!.,،؛]*\s*هل\s+يمكنني\s+الحصول\s+علي\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?|هل\s+يمكنني\s+الحصول\s+علي\s+مزيد\s+من\s+المعلومات\s+حول\s+هذا[؟?]?)/iu', '', $norm ) );
        if ( '' === $stripped_meta || ! preg_match( '/[\p{L}\p{N}]/u', $stripped_meta ) ) {
            return true;
        }

        // Deictic photo/referent placeholders ("📷 هل يوجد عندكم نفس هذه", "📷 عندك مثل هذا") with no product noun.
        if ( preg_match( '/^(?:📷\s*)?(?:هل\s*)?(?:يوجد|متوفر|عندكم|عندك)?\s*(?:عندكم\s*|عندك\s*)?(?:نفس|مثل)\s+(?:هذا|هذه|هذي|ذا)(?:\s*(?:المنتج|الصوره))?$/u', trim( $stripped_meta ) ) ) {
            return true;
        }

        // External websites & customer delivery address sharing ("على هذا العنوان", "الموقع . شارع ثمانية حزيز") without store-inquiry intent.
        if ( preg_match( '/(?:علي هذا العنوان|على هذا العنوان|الموقع الرسمي|علي اكسبرس|aliexpress)/u', $stripped_meta ) ) {
            return true;
        }
        $has_shopping_lead = (bool) preg_match( '/(?:^|\s)(?:اشتي|ابغي|ابغى|ابي|اريد|عايز|عندكم|متوفر|تبيعون|تبيعو|بكم|سعر|رابط|لينك|صوره|صور|صوؤ|مقاس|لون)(?:\s|$)/u', $stripped_meta );
        if ( ! $has_shopping_lead && preg_match( '/(?:^|\s)(?:شارع|حاره|جوار|بجوار|امام|خلف|جسر|تقاطع|منطقه|حي|مدينه|عماره|شقه|دور|شملان|خولان|السبعين|الستين|الزبيري|حده|التحرير|حزيز|اربعون)(?:\s|$)/u', $stripped_meta ) ) {
            return true;
        }

        // Order quantity confirmations ("خلاص قد با اخذ نفرين", "خلاص هذا واحد اخترته") & polite acks ("طيب شكرا", "طيب اخي").
        if ( preg_match( '/^(?:خلاص\s*)?(?:قد\s+با\s*اخذ|با\s*اخذ|باخذ|اخذ|هذا|هذه)?\s*(?:واحد|اثنين|ثلاثه|نفر|نفرين|حبه|حبتين|قطعه|قطعتين)?(?:\s*اخترته)?$/u', $stripped_meta ) ) {
            return true;
        }
        if ( preg_match( '/^(?:طيب|تمام|ماشي|اوكيه?|سابر|حاضر|ابشر|شكرا+|مشكور|ممتاز|يعطيك\s+العافيه|الله\s+يسلمك|تسلم|حياك|الو+|الوه+|يا\s*اخي|اخي|اختي|يا\s*غالي|ياغالي)(?:\s+(?:طيب|تمام|شكرا+|مشكور|اخي|اختي|والله|غالي))*$/u', $stripped_meta ) ) {
            return true;
        }

        // If any specific or broad product concept matched via literal/stem (excluding noisy fuzzy hits), keep shopping turn alive.
        $has_concept = is_array( $analysis ) && ! empty( $analysis['primary_concept'] );
        if ( ! $has_concept ) {
            // Common conversational complaints, meta waiting phrases, screenshot chatter, greetings, and fragmentary interjections.
            if ( preg_match( '/(?:لا\s*تربش|تربش\s+الدنيا|تغير\s+رئ?يك|انتبه\s+تغير|معرفتك\s+كبيره|راح\s+تلقي|متجر\s+طويل\s+عريض|كلمت\s+تعشا+ء?|صباح\s+الخير|مساء\s+الخير|يعني\s+هذا\s+صغير|موقعكم\s+فين|موقعكم\s+وين|وين\s+موقعكم|فين\s+موقعكم|(?:لا\s*تسطيع|لا\s*تستطيع)\s+الان\s+الرد|من\s+فين\s+(?:يمك|يمكن|قدر|اقدر)\s+احصل|(?:انا\s*)?(?:منتضر|منتظر)\s+ردك|(?:هل\s*)?ما\s*زال\s+متوفر|^(?:هذا|هذه|هذي)\s+(?:ايش|وش|شنو)$|^(?:ايش|وش|شنو)\s+(?:هذا|هذه|هذي)$|اذا\s+عجبنا\s+المنتج\s+نطلب\s+اكثر|^(?:يعني\s+)?كم\s+ايام$|^(?:متجر\s*)?افتح\s+يا\s+سمسم$|^السلام\s+عليكم\s+ورحمه\s+الله(?:\s+وبركاته)?$)/u', $stripped_meta ) ) {
                return true;
            }
            $tokens = preg_split( '/\s+/u', $stripped_meta, -1, PREG_SPLIT_NO_EMPTY );
            $chatter_single_words = [
                'اسيت', 'منكم', 'عنكم', 'معكم', 'عندي', 'معي', 'عندك', 'انته', 'انت', 'انا',
                'نحن', 'هم', 'هو', 'هي', 'هذا', 'هذه', 'هنا', 'هناك', 'كذا', 'كده', 'يعني',
                'والله', 'فعلا', 'صحيح', 'طبعا', 'ايوه', 'نعم', 'لا', 'ايه', 'متي', 'ومتي', 'من',
                'غالي', 'ياغالي', 'سابر', 'اوكيه', 'اوكي', 'الو', 'الوه',
            ];
            if ( 1 === count( $tokens ) && ( in_array( $tokens[0], $chatter_single_words, true ) || self::str_len( $tokens[0] ) <= 2 ) ) {
                return true;
            }
        }

        return false;
    }

    private static function fuzzy_token_matches( $tokens, $target ) {
        $target = self::normalize_ar( $target );
        $t_len = self::str_len( $target );
        if ( $t_len < 5 ) {
            return false;
        }
        $skip_tokens = [
            'مشد', 'مشدات', 'جوار', 'تغير', 'رئيك', 'رايك', 'صغير', 'صغيره', 'صغار',
            'كبير', 'كبيره', 'كبار', 'شارع', 'حاره', 'شملان', 'خولان', 'سلام', 'سلامه',
            'طويل', 'عريض', 'يعني', 'انتبه', 'معرفتك', 'اسيت', 'منكم', 'تعشاء',
        ];
        $max_dist = $t_len >= 7 ? 2 : 1;
        $weak_letters = [ 'ا', 'و', 'ي', 'ه' ];
        foreach ( $tokens as $tok ) {
            $tok = self::normalize_ar( $tok );
            if ( in_array( $tok, $skip_tokens, true ) ) {
                continue;
            }
            $len = self::str_len( $tok );
            if ( $len < 5 || abs( $len - $t_len ) > $max_dist ) {
                continue;
            }
            $dist = self::utf8_levenshtein( $tok, $target );
            if ( $dist > $max_dist ) {
                continue;
            }
            // Prevent short Arabic 3-root consonant swaps (e.g. "مشدات" vs "مخدات"):
            // Require either >= 6 chars with shared 2-char prefix, exact char transposition (e.g. "مرواح"/"مراوح"),
            // or a difference confined to weak/vowel letters.
            $same_prefix2 = ( self::mb_sub( $tok, 0, 2 ) === self::mb_sub( $target, 0, 2 ) );
            $chars_tok    = preg_split( '//u', $tok, -1, PREG_SPLIT_NO_EMPTY );
            $chars_tgt    = preg_split( '//u', $target, -1, PREG_SPLIT_NO_EMPTY );
            $sorted_tok   = $chars_tok;
            $sorted_tgt   = $chars_tgt;
            sort( $sorted_tok );
            sort( $sorted_tgt );
            $is_transposition = ( $sorted_tok === $sorted_tgt );

            if ( $is_transposition || ( $t_len >= 6 && $same_prefix2 ) ) {
                return true;
            }
            if ( 1 === $dist && $len === $t_len ) {
                $non_weak_diff = false;
                for ( $i = 0; $i < $len; $i++ ) {
                    if ( ( $chars_tok[ $i ] ?? '' ) !== ( $chars_tgt[ $i ] ?? '' ) ) {
                        if ( ! in_array( $chars_tok[ $i ] ?? '', $weak_letters, true ) || ! in_array( $chars_tgt[ $i ] ?? '', $weak_letters, true ) ) {
                            $non_weak_diff = true;
                            break;
                        }
                    }
                }
                if ( ! $non_weak_diff ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * UTF-8 character-level Levenshtein distance (safe for multi-byte Arabic characters).
     */
    public static function utf8_levenshtein( $a, $b ) {
        $chars_a = preg_split( '//u', (string) $a, -1, PREG_SPLIT_NO_EMPTY );
        $chars_b = preg_split( '//u', (string) $b, -1, PREG_SPLIT_NO_EMPTY );
        $len_a = count( $chars_a );
        $len_b = count( $chars_b );
        if ( 0 === $len_a ) return $len_b;
        if ( 0 === $len_b ) return $len_a;

        $prev = range( 0, $len_b );
        for ( $i = 1; $i <= $len_a; $i++ ) {
            $curr = [ $i ];
            for ( $j = 1; $j <= $len_b; $j++ ) {
                $cost = ( $chars_a[ $i - 1 ] === $chars_b[ $j - 1 ] ) ? 0 : 1;
                $curr[ $j ] = min(
                    $curr[ $j - 1 ] + 1,
                    $prev[ $j ] + 1,
                    $prev[ $j - 1 ] + $cost
                );
            }
            $prev = $curr;
        }
        return (int) $prev[ $len_b ];
    }

    public static function contains_term( $haystack, $needle ) {
        if ( '' === $haystack || '' === $needle ) {
            return false;
        }
        $escaped = preg_quote( $needle, '/' );
        return (bool) preg_match( '/(?:^|\s)(?:ال|لل|وال|بال)?' . $escaped . '(?:\s|$)/u', $haystack );
    }

    public static function str_len( $s ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
    }

    private static function ends_with( $haystack, $suffix ) {
        $hlen = self::str_len( $haystack );
        $slen = self::str_len( $suffix );
        if ( $slen > $hlen ) return false;
        return self::mb_sub( $haystack, $hlen - $slen, $slen ) === $suffix;
    }

    private static function mb_sub( $s, $start, $len ) {
        return function_exists( 'mb_substr' ) ? mb_substr( (string) $s, $start, $len, 'UTF-8' ) : substr( (string) $s, $start, $len );
    }
}
