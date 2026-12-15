<?php
/**
 * Verification Suite for Smart Advisor 7.0.3:
 * Unified Store-Wide Product & Category Card Display Template.
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.3-unified-card-template.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$sa_test_options = [];

if ( ! function_exists( 'sa_test_assert' ) ) {
    function sa_test_assert( $cond, $msg ) {
        if ( ! $cond ) {
            fwrite( STDERR, "FAIL: {$msg}\n" );
            exit( 1 );
        }
        echo "PASS: {$msg}\n";
    }
}

if ( ! function_exists( 'get_option' ) ) {
    function get_option( $k, $d = false ) {
        global $sa_test_options;
        return array_key_exists( $k, $sa_test_options ) ? $sa_test_options[ $k ] : $d;
    }
    function update_option( $k, $v, $autoload = null ) {
        global $sa_test_options;
        $sa_test_options[ $k ] = $v;
        return true;
    }
    function wp_parse_args( $args, $defaults = [] ) {
        return array_merge( (array) $defaults, (array) $args );
    }
    function sanitize_text_field( $s ) {
        return trim( strip_tags( (string) $s ) );
    }
    function sanitize_textarea_field( $s ) {
        return trim( strip_tags( (string) $s ) );
    }
    function sanitize_key( $k ) {
        return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) );
    }
    function esc_url_raw( $u ) {
        return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: '';
    }
    function get_bloginfo( $what = '' ) {
        return 'متجر التجربة الذكي';
    }
    function is_admin() {
        return false;
    }
    function add_action( $hook, $cb, $prio = 10 ) {}
}

require_once ABSPATH . 'core/class-customer-service-settings.php';
require_once ABSPATH . 'services/class-whatsapp-card-builder.php';

// 1. Test defaults & sanitization boundaries
$defaults = SA_Customer_Service_Settings::default_card_template();
sa_test_assert( 1 === (int) $defaults['show_product_images'], 'Default show_product_images is 1' );
sa_test_assert( 2 === (int) $defaults['images_per_product'], 'Default images_per_product is 2' );
sa_test_assert( 3 === (int) $defaults['max_products'], 'Default max_products is 3' );
sa_test_assert( 'both' === $defaults['product_cta_mode'], 'Default product_cta_mode is both' );
sa_test_assert( 'عرض المنتج' === $defaults['view_product_label'], 'Default view_product_label set' );
sa_test_assert( 'أضف إلى السلة' === $defaults['add_to_cart_label'], 'Default add_to_cart_label set' );
sa_test_assert( 1 === (int) $defaults['show_category_card'], 'Default show_category_card is 1' );

$sanitized = SA_Customer_Service_Settings::sanitize_card_template( [
    'show_product_images' => 1,
    'images_per_product'  => 99,
    'max_products'        => 0,
    'product_cta_mode'    => 'invalid_mode',
    'view_product_label'  => '   ',
    'add_to_cart_label'   => 'اطلب الآن',
    'show_category_card'  => 0,
    'show_category_image' => 0,
    'show_category_count' => 0,
    'category_cta_label'  => 'تصفح القسم',
] );
sa_test_assert( 4 === $sanitized['images_per_product'], 'images_per_product clamped to max 4' );
sa_test_assert( 1 === $sanitized['max_products'], 'max_products clamped to min 1' );
sa_test_assert( 'both' === $sanitized['product_cta_mode'], 'invalid CTA mode falls back to both' );
sa_test_assert( 'عرض المنتج' === $sanitized['view_product_label'], 'blank view label falls back to default' );
sa_test_assert( 'اطلب الآن' === $sanitized['add_to_cart_label'], 'custom cart label preserved' );
sa_test_assert( 0 === $sanitized['show_category_card'], 'show_category_card 0 preserved' );
sa_test_assert( 0 === $sanitized['show_category_count'], 'show_category_count 0 preserved' );

// 2. Test apply_card_template_to_products multi-image capping and hiding
$raw_products = [
    [
        'id'     => 10,
        'name'   => 'سماعة لاسلكية',
        'price'  => '199 ر.س',
        'url'    => 'https://store.example.test/p/10',
        'image'  => 'https://store.example.test/img/10-1.jpg',
        'images' => [
            'https://store.example.test/img/10-1.jpg',
            'https://store.example.test/img/10-2.jpg',
            'https://store.example.test/img/10-3.jpg',
        ],
    ],
    [
        'id'     => 11,
        'name'   => 'شاحن سريع',
        'price'  => '89 ر.س',
        'url'    => 'https://store.example.test/p/11',
        'image'  => 'https://store.example.test/img/11-1.jpg',
        'images' => [ 'https://store.example.test/img/11-1.jpg' ],
    ],
    [
        'id'     => 12,
        'name'   => 'كابل مضفر',
        'price'  => '49 ر.س',
        'url'    => 'https://store.example.test/p/12',
        'image'  => 'https://store.example.test/img/12-1.jpg',
    ],
];

$tpl_2imgs_max2 = SA_Customer_Service_Settings::sanitize_card_template( [
    'show_product_images' => 1,
    'images_per_product'  => 2,
    'max_products'        => 2,
] );
$applied_2 = SA_Customer_Service_Settings::apply_card_template_to_products( $raw_products, $tpl_2imgs_max2 );
sa_test_assert( 2 === count( $applied_2 ), 'max_products=2 caps returned products to 2' );
sa_test_assert( 2 === count( $applied_2[0]['images'] ), 'images_per_product=2 deduplicates and caps images to 2' );
sa_test_assert( 'https://store.example.test/img/10-2.jpg' === $applied_2[0]['images'][1], 'second image preserved' );

$tpl_no_imgs = SA_Customer_Service_Settings::sanitize_card_template( [
    'show_product_images' => 0,
    'max_products'        => 3,
] );
$applied_no_imgs = SA_Customer_Service_Settings::apply_card_template_to_products( $raw_products, $tpl_no_imgs );
sa_test_assert( '' === $applied_no_imgs[0]['image'], 'show_product_images=0 clears image' );
sa_test_assert( [] === $applied_no_imgs[0]['images'], 'show_product_images=0 clears images array' );

// 3. Test WhatsApp Card Builder with multi-image Cloud API messages + CTA modes
$cloud_msgs = SA_WhatsApp_Card_Builder::build_cloud_api_messages(
    '201001234567',
    [
        'reply'        => 'هذه السماعة مناسبة لك جداً.',
        'products'     => [ $raw_products[0] ],
        'card_template'=> [
            'show_product_images' => 1,
            'images_per_product'  => 2,
            'max_products'        => 3,
            'product_cta_mode'    => 'both',
            'view_product_label'  => 'عرض المنتج',
            'add_to_cart_label'   => 'أضف إلى السلة',
            'show_category_card'  => 1,
            'show_category_image' => 1,
            'show_category_count' => 1,
            'category_cta_label'  => 'عرض التصنيف',
        ],
    ]
);
// 1 text + 2 unique product images = 3 Cloud API payloads
sa_test_assert( 3 === count( $cloud_msgs ), 'Cloud API builds AI reply + 2 product image payloads when images_per_product=2' );
sa_test_assert( false !== mb_strpos( $cloud_msgs[0]['text']['body'], 'عرض المنتج:' ), 'Cloud API text contains view_product_label' );
sa_test_assert( false !== mb_strpos( $cloud_msgs[0]['text']['body'], 'أضف إلى السلة' ), 'Cloud API text contains add_to_cart_label hint in both mode' );
sa_test_assert( 'https://store.example.test/img/10-2.jpg' === $cloud_msgs[2]['image']['link'], 'Second Cloud API image matches 2nd product image' );

// Single product view_product only + no images + no category card
$cloud_no_imgs = SA_WhatsApp_Card_Builder::build_cloud_api_messages(
    '201001234567',
    [
        'reply'         => 'المنتج متوفر.',
        'products'      => [ $raw_products[0] ],
        'category_card' => [
            'title'         => 'سماعات',
            'url'           => 'https://store.example.test/cat/audio',
            'image'         => 'https://store.example.test/cat.jpg',
            'product_count' => 12,
        ],
        'card_template' => [
            'show_product_images' => 0,
            'product_cta_mode'    => 'view_product',
            'show_category_card'  => 0,
        ],
    ]
);
sa_test_assert( 1 === count( $cloud_no_imgs ), 'show_product_images=0 and show_category_card=0 emit text payload only' );
sa_test_assert( false === mb_strpos( $cloud_no_imgs[0]['text']['body'], 'أضف إلى السلة' ), 'view_product mode omits add_to_cart hint' );
sa_test_assert( false === mb_strpos( $cloud_no_imgs[0]['text']['body'], '12 منتج' ), 'show_category_card=0 omits category card details' );

// Category count hidden & category image hidden
$cloud_cat_text_only = SA_WhatsApp_Card_Builder::build_cloud_api_messages(
    '201001234567',
    [
        'reply'         => 'إليك قسم السماعات.',
        'category_card' => [
            'title'         => 'سماعات',
            'url'           => 'https://store.example.test/cat/audio',
            'image'         => 'https://store.example.test/cat.jpg',
            'product_count' => 12,
        ],
        'card_template' => [
            'show_category_card'  => 1,
            'show_category_image' => 0,
            'show_category_count' => 0,
            'category_cta_label'  => 'افتح القسم',
        ],
    ]
);
sa_test_assert( 1 === count( $cloud_cat_text_only ), 'show_category_image=0 skips category image payload' );
sa_test_assert( false === mb_strpos( $cloud_cat_text_only[0]['text']['body'], '12 منتج' ), 'show_category_count=0 omits count' );
sa_test_assert( false !== mb_strpos( $cloud_cat_text_only[0]['text']['body'], 'افتح القسم:' ), 'custom category_cta_label included' );

echo "ALL 7.0.3 UNIFIED CARD TEMPLATE TESTS PASSED.\n";
exit( 0 );
