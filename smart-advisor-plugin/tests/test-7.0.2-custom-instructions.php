<?php
/**
 * Lightweight regression test suite for Smart Advisor 7.0.2 Custom Instructions.
 */
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

if ( ! function_exists( 'get_option' ) ) {
    $GLOBALS['sa_test_options'] = [];
    function get_option( $key, $default = false ) {
        return $GLOBALS['sa_test_options'][ $key ] ?? $default;
    }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $key, $val, $autoload = null ) {
        $GLOBALS['sa_test_options'][ $key ] = $val;
        return true;
    }
}
if ( ! function_exists( 'wp_parse_args' ) ) {
    function wp_parse_args( $args, $defaults = [] ) {
        return array_merge( $defaults, (array) $args );
    }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $str ) {
        return trim( strip_tags( (string) $str ) );
    }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $str ) {
        return trim( preg_replace( '/[\r\n]+/', ' ', strip_tags( (string) $str ) ) );
    }
}

require_once __DIR__ . '/../core/class-customer-service-settings.php';

function sa_ci_assert( $condition, $message ) {
    echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $message . "\n";
    if ( ! $condition ) {
        $GLOBALS['sa_ci_failed'] = true;
    }
}

// 1. Default preset exists and is specialized for the WooCommerce store.
$defaults = SA_Customer_Service_Settings::get_config();
sa_ci_assert(
    isset( $defaults['custom_instructions'] )
    && false !== strpos( $defaults['custom_instructions'], 'شخصية مساعد متجر أفتح يا سمسم' )
    && false !== strpos( $defaults['custom_instructions'], 'WooCommerce' ),
    '1. Default custom_instructions WooCommerce store preset is included in defaults'
);

// 2. Sanitization strips HTML tags, normalizes newlines, and enforces 4000 char cap.
$long_dirty = str_repeat( "س", 4500 ) . "\r\n<script>alert(1)</script>";
$sanitized  = SA_Customer_Service_Settings::sanitize_custom_instructions( $long_dirty );
$len        = function_exists( 'mb_strlen' ) ? mb_strlen( $sanitized, 'UTF-8' ) : strlen( $sanitized );
sa_ci_assert(
    4000 === $len && false === strpos( $sanitized, '<script>' ),
    '2. sanitize_custom_instructions enforces 4000 char cap and strips HTML tags'
);

// 3. get_prompt_rules( true ) enforces strict priority order: 1 Security -> 2 WooCommerce -> 3 Policies -> 4 Custom -> 5 Persona.
$GLOBALS['sa_test_options'][ SA_Customer_Service_Settings::OPTION ] = [
    'enabled'             => 1,
    'assistant_name'      => 'مساعد الاختبار',
    'shipping_policy'     => 'التوصيل خلال 48 ساعة.',
    'custom_instructions' => "- رحب بالعميل باختصار دائماً.",
];
$rules = SA_Customer_Service_Settings::get_prompt_rules();
$p1    = strpos( $rules, '1. تعليمات النظام والأمان' );
$p2    = strpos( $rules, '2. قواعد WooCommerce' );
$p3    = strpos( $rules, '3. سياسات ومعلومات المتجر المعتمدة' );
$p4    = strpos( $rules, '4. التعليمات المخصصة من المدير' );
$p5    = strpos( $rules, '5. شخصية المساعد ونبرة الرد' );
sa_ci_assert(
    false !== $p1 && false !== $p2 && false !== $p3 && false !== $p4 && false !== $p5
    && $p1 < $p2 && $p2 < $p3 && $p3 < $p4 && $p4 < $p5
    && false !== strpos( $rules, 'رحب بالعميل باختصار دائماً' ),
    '3. get_prompt_rules() follows exact priority order (1 Security -> 2 WooCommerce -> 3 Policies -> 4 Custom -> 5 Persona)'
);

// 4. get_prompt_rules( false ) isolates Conversation Analyzer from free-form custom instructions.
$rules_no_custom = SA_Customer_Service_Settings::get_prompt_rules( false );
sa_ci_assert(
    false === strpos( $rules_no_custom, '4. التعليمات المخصصة من المدير' )
    && false === strpos( $rules_no_custom, 'رحب بالعميل باختصار دائماً' )
    && false !== strpos( $rules_no_custom, '1. تعليمات النظام والأمان' ),
    '4. get_prompt_rules(false) keeps Conversation Analyzer product-search classification isolated'
);

// 5. Empty custom_instructions omits section 4 cleanly.
$GLOBALS['sa_test_options'][ SA_Customer_Service_Settings::OPTION ] = [
    'enabled'             => 1,
    'custom_instructions' => '',
];
$rules_empty = SA_Customer_Service_Settings::get_prompt_rules();
sa_ci_assert(
    false === strpos( $rules_empty, '4. التعليمات المخصصة من المدير' ),
    '5. Empty custom_instructions omits section 4 cleanly'
);

if ( ! empty( $GLOBALS['sa_ci_failed'] ) ) {
    exit( 1 );
}
echo "All Custom Instructions checks passed\n";
