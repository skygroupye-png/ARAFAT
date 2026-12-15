<?php
/**
 * Verification Suite for Smart Advisor 7.0.4:
 * - Search & Products settings (SA_Search_Settings_Admin)
 * - Category templates enabled gating (never auto-enabled), synonyms, and {requested_category}/{matched_category} message
 * - AutoMate rule priority conflicts (allow save + warning), descending execution order, auto-fix, remote_id edit, and Regex safety
 *
 * Run on any PHP 7.4+ host:
 *   php tests/test-7.0.4-admin-reorg-and-rules.php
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
    function delete_option( $k ) {
        global $sa_test_options;
        unset( $sa_test_options[ $k ] );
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
    function wp_strip_all_tags( $s ) {
        return trim( strip_tags( (string) $s ) );
    }
    function esc_url_raw( $u, $protocols = null ) {
        return filter_var( trim( (string) $u ), FILTER_SANITIZE_URL ) ?: '';
    }
    function absint( $n ) {
        return abs( (int) $n );
    }
    function current_user_can( $cap ) {
        return true;
    }
    function current_time( $type ) {
        return gmdate( 'Y-m-d H:i:s' );
    }
    function get_bloginfo( $what = '' ) {
        return 'متجر التجربة الذكي';
    }
    function is_admin() {
        return false;
    }
    function add_action( $hook, $cb, $prio = 10 ) {}
}

require_once ABSPATH . 'core/class-search-settings-admin.php';
require_once ABSPATH . 'services/class-category-response-template-generator.php';
require_once ABSPATH . 'services/class-automate-integration.php';

// 1. Search settings defaults & toggles
$search_defaults = SA_Search_Settings_Admin::defaults();
sa_test_assert( 1 === (int) $search_defaults['synonym_matching_enabled'], 'Default synonym_matching_enabled is 1' );
sa_test_assert( 1 === (int) $search_defaults['nearest_category_fallback_enabled'], 'Default nearest_category_fallback_enabled is 1' );
sa_test_assert( 1 === (int) $search_defaults['alternatives_fallback_enabled'], 'Default alternatives_fallback_enabled is 1' );
sa_test_assert( 1 === (int) $search_defaults['apply_enabled_category_templates'], 'Default apply_enabled_category_templates is 1' );

update_option( SA_Search_Settings_Admin::OPTION, SA_Search_Settings_Admin::sanitize( [
    'synonym_matching_enabled'          => 0,
    'nearest_category_fallback_enabled' => 1,
    'alternatives_fallback_enabled'     => 0,
    'apply_enabled_category_templates'  => 1,
] ) );
sa_test_assert( false === SA_Search_Settings_Admin::is_enabled( 'synonym_matching_enabled', true ), 'synonym_matching_enabled respects toggle off' );
sa_test_assert( false === SA_Search_Settings_Admin::is_enabled( 'alternatives_fallback_enabled', true ), 'alternatives_fallback_enabled respects toggle off' );
sa_test_assert( true === SA_Search_Settings_Admin::is_enabled( 'nearest_category_fallback_enabled', true ), 'nearest_category_fallback_enabled respects toggle on' );

// 2. Nearest category message template placeholders & sanitization
$default_nearest = SA_Category_Response_Template_Generator::render_nearest_category_message( 'عطر', 'عطور' );
sa_test_assert( false !== strpos( $default_nearest, '«عطر»' ) && false !== strpos( $default_nearest, '«عطور»' ), 'Default nearest category message renders requested_category and matched_category' );

SA_Category_Response_Template_Generator::save_nearest_category_message(
    'قسم {requested_category} غير متاح حالياً؛ هذه خيارات {matched_category} المتوفرة: {unknown_hack}'
);
$custom_nearest = SA_Category_Response_Template_Generator::render_nearest_category_message( 'مسك', 'العطور الشرقية' );
sa_test_assert( false !== strpos( $custom_nearest, 'مسك' ) && false !== strpos( $custom_nearest, 'العطور الشرقية' ), 'Custom nearest message renders valid variables' );
sa_test_assert( false === strpos( $custom_nearest, '{unknown_hack}' ), 'Unsupported variables stripped during sanitization' );

// 3. Category templates disabled by default and never applied unless enabled=1
SA_Category_Response_Template_Generator::save_category_card( 42, [
    'name'             => 'عطور',
    'keywords'         => 'عطر, برفيوم',
    'synonyms'         => 'فواح, عود',
    'description'      => 'تشكيلة العطور الأصلية',
    'response_template'=> 'مرحباً بك في {category_name}؛ المتوفر: {products_list}',
    'enabled'          => 0,
] );
sa_test_assert( null === SA_Category_Response_Template_Generator::get_enabled_category_card( 42 ), 'Disabled category card is NOT returned as active' );
sa_test_assert( empty( SA_Category_Response_Template_Generator::get_all_enabled_category_terms() ), 'Disabled category card synonyms are NOT injected into search' );
sa_test_assert( '' === SA_Category_Response_Template_Generator::render_enabled_category_intro( 42 ), 'Disabled category card intro is never applied' );

SA_Category_Response_Template_Generator::save_category_card( 42, [
    'name'             => 'عطور',
    'keywords'         => 'عطر, برفيوم',
    'synonyms'         => 'فواح, عود',
    'description'      => 'تشكيلة العطور الأصلية',
    'response_template'=> 'أهلاً بك في قسم {category_name}: {products_list}',
    'enabled'          => 1,
] );
$enabled_terms = SA_Category_Response_Template_Generator::get_all_enabled_category_terms();
sa_test_assert( isset( $enabled_terms[42] ) && in_array( 'عود', $enabled_terms[42], true ), 'Enabled category card injects synonyms into enabled term map' );
$intro = SA_Category_Response_Template_Generator::render_enabled_category_intro( 42, [ 'category_name' => 'عطور' ] );
sa_test_assert( false !== strpos( $intro, 'عطور' ) && false === strpos( $intro, '{products_list}' ), 'Enabled category intro strips {products_list} and never invents products' );

// 4. AutoMate Rules: Regex validation, priority conflicts (save allowed + warning), edit preservation, auto-fix
$unsafe_regex = SA_AutoMate_Integration::admin_upsert_rule( [
    'keyword'    => '(.*)+foo',
    'reply_text' => 'رد',
    'match_type' => 'REGEX',
    'priority'   => 10,
] );
sa_test_assert( empty( $unsafe_regex['ok'] ), 'Unsafe catastrophic-backtracking REGEX rejected' );

$invalid_regex = SA_AutoMate_Integration::admin_upsert_rule( [
    'keyword'    => '[unclosed(',
    'reply_text' => 'رد',
    'match_type' => 'REGEX',
    'priority'   => 10,
] );
sa_test_assert( empty( $invalid_regex['ok'] ), 'Invalid REGEX syntax rejected' );

$r_broad = SA_AutoMate_Integration::admin_upsert_rule( [
    'remote_id'  => 'rule_broad',
    'keyword'    => 'الشحن',
    'reply_text' => 'الشحن العام 3 أيام',
    'match_type' => 'CONTAINS',
    'priority'   => 50,
    'is_enabled' => true,
] );
sa_test_assert( ! empty( $r_broad['ok'] ), 'Broad CONTAINS rule saved' );

$r_exact_conflict = SA_AutoMate_Integration::admin_upsert_rule( [
    'remote_id'  => 'rule_exact',
    'keyword'    => 'الشحن السريع',
    'reply_text' => 'الشحن السريع خلال 24 ساعة',
    'match_type' => 'EXACT',
    'priority'   => 50,
    'is_enabled' => true,
] );
sa_test_assert( ! empty( $r_exact_conflict['ok'] ), 'Conflicting rule saving is ALLOWED with warning' );
sa_test_assert( ! empty( $r_exact_conflict['warnings'] ), 'Conflict warning is returned when broad rule ties/shadows EXACT rule' );

// Edit preserves remote_id cleanly without duplicating
$r_edit = SA_AutoMate_Integration::admin_upsert_rule( [
    'remote_id'  => 'rule_broad',
    'keyword'    => 'الشحن والتوصيل',
    'reply_text' => 'التوصيل لجميع المدن',
    'match_type' => 'CONTAINS',
    'priority'   => 20,
    'is_enabled' => true,
] );
sa_test_assert( ! empty( $r_edit['ok'] ), 'Editing existing rule succeeded' );
$sorted_before = SA_AutoMate_Integration::get_rules_sorted_for_admin();
sa_test_assert( 2 === count( $sorted_before ) && 'rule_exact' === $sorted_before[0]['remote_id'], 'Sorting places higher priority rule_exact (#1) ahead of rule_broad' );

// Auto-fix assigns clean descending spaced priorities (EXACT ahead of CONTAINS)
$fixed = SA_AutoMate_Integration::admin_auto_fix_rule_priorities();
sa_test_assert( ! empty( $fixed['ok'] ) && empty( $fixed['warnings'] ), 'Auto-fix resolves duplicate/shadowing priority conflicts cleanly' );
$sorted_after = SA_AutoMate_Integration::get_rules_sorted_for_admin();
sa_test_assert( 'rule_exact' === $sorted_after[0]['remote_id'] && $sorted_after[0]['priority'] > $sorted_after[1]['priority'], 'Auto-fix places EXACT rule strictly higher priority than CONTAINS rule' );

echo "ALL 7.0.4 WP VERIFICATION ASSERTIONS PASSED!\n";
