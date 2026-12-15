<?php
/**
 * Plugin Name: Smart Advisor – Modular Commerce AI Agent
 * Description: Smart Advisor 7.0.0 Hybrid AI Agent with Meta WhatsApp Cloud API, Coexistence Outbox & Free Drafts, Rich Product Cards, Verified WooCommerce Cart/Order Tools, and AutoMate AI cooperation.
 * Version: 7.0.2
 * Author: Smart Advisor
 * Text Domain: smart-advisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
    add_action( 'admin_notices', function() {
        echo '<div class="notice notice-error"><p>Smart Advisor يتطلب PHP 7.4 أو أحدث.</p></div>';
    } );
    return;
}

if ( ! defined( 'MBA_VERSION' ) ) define( 'MBA_VERSION', '7.0.2' );
if ( ! defined( 'MBA_SANDBOX_PATH' ) ) define( 'MBA_SANDBOX_PATH', plugin_dir_path( __FILE__ ) );
if ( ! defined( 'MBA_SANDBOX_URL' ) ) define( 'MBA_SANDBOX_URL', plugin_dir_url( __FILE__ ) );

$mba_files = [
    'core/class-admin-i18n.php',
    'core/class-settings.php',
    'core/class-project-type-settings.php',
    'core/class-customer-service-settings.php',
    'core/class-meta-secret-vault.php',
    'core/class-whatsapp-settings.php',
    'core/class-whatsapp-outbox-admin.php',
    'core/class-security.php',
    'core/class-diagnostic-logger.php',
    'core/class-gemini.php',
    'services/class-conversation-analyzer.php',
    'services/class-customer-service-composer.php',
    'services/class-message-prefilter.php',
    'services/class-advisor-skills.php',
    'services/class-whatsapp-inbox.php',
    'services/class-whatsapp-outbox.php',
    'services/class-whatsapp-card-builder.php',
    'services/class-agent-store.php',
    'services/class-agent-core.php',
    'services/class-agent-commerce-tools.php',
    'services/class-taxonomy-tree-resolver.php',
    'services/class-unified-product-search.php',
    'services/class-category-intent-service.php',
    'services/class-whatsapp-reply.php',
    'services/class-meta-whatsapp-webhook.php',
    'services/class-meta-embedded-signup.php',
    'services/class-automate-integration.php',
    'services/class-whatsapp-magic-link.php',
    'services/class-whatsapp-registration.php',
    'services/class-smart-search.php',
    'services/class-customer-database.php',
    'services/class-qtm-database.php',
    'services/class-qtm-repository.php',
    'services/class-qtm-woocommerce-reader.php',
    'services/class-qtm-ai-generator.php',
    'services/class-category-response-template-generator.php',
    'services/class-qtm-memory-layer.php',
    'services/class-qtm-dynamic-engine.php',
    'services/class-qtm-learning-service.php',
    'services/class-qtm-simulator.php',
    'services/class-qtm-portability.php',
    'services/class-qtm-channel-adapter.php',
    'services/class-customer-profile.php',
    'services/class-customer-intelligence.php',
    'services/class-customer-behavior.php',
    'services/class-project-planner.php',
    'services/class-project-progress.php',
    'services/class-kitchen-cart.php',
    'services/class-vision-media-service.php',
    'core/class-chat-controller.php',
    'core/class-qtm-rest-controller.php',
    'core/class-qtm-admin.php',
    'core/class-search-settings-admin.php',
    'core/class-category-response-templates-admin.php',
    'core/class-frontend.php',
];

foreach ( $mba_files as $relative ) {
    $path = MBA_SANDBOX_PATH . $relative;
    if ( is_readable( $path ) ) {
        require_once $path;
    } else {
        error_log( '[Smart Advisor] Missing file: ' . $path );
    }
}

function sa_smart_advisor_activate() {
    SA_Customer_Database::install();
    if ( class_exists( 'SA_QTM_Database' ) ) SA_QTM_Database::install();
    add_rewrite_endpoint( 'smart-advisor-profile', EP_ROOT | EP_PAGES );
    flush_rewrite_rules();
    if ( ! wp_next_scheduled( 'sa_refresh_customer_prefs' ) ) {
        wp_schedule_event( time(), 'hourly', 'sa_refresh_customer_prefs' );
    }
    if ( class_exists( 'SA_Meta_WhatsApp_Webhook' ) && ! wp_next_scheduled( SA_Meta_WhatsApp_Webhook::CRON_HOOK ) ) {
        wp_schedule_event( time() + 120, 'sa_every_two_minutes', SA_Meta_WhatsApp_Webhook::CRON_HOOK );
    }
}
register_activation_hook( __FILE__, 'sa_smart_advisor_activate' );

function sa_smart_advisor_deactivate() {
    wp_clear_scheduled_hook( 'sa_refresh_customer_prefs' );
    if ( class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
        wp_clear_scheduled_hook( SA_Meta_WhatsApp_Webhook::CRON_HOOK );
    }
}
register_deactivation_hook( __FILE__, 'sa_smart_advisor_deactivate' );

add_action( 'plugins_loaded', function() {
    if ( class_exists( 'SA_Customer_Database' ) ) SA_Customer_Database::maybe_upgrade();
    if ( class_exists( 'SA_QTM_Database' ) ) SA_QTM_Database::maybe_upgrade();
    if ( class_exists( 'SA_Customer_Profile' ) ) SA_Customer_Profile::init();
    if ( class_exists( 'SA_Customer_Intelligence' ) ) SA_Customer_Intelligence::init();
    if ( class_exists( 'SA_Customer_Behavior' ) ) SA_Customer_Behavior::init();
    if ( class_exists( 'SA_Project_Planner' ) ) SA_Project_Planner::init();
    if ( class_exists( 'SA_Project_Progress' ) ) SA_Project_Progress::init();

    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function() {
            echo '<div class="notice notice-error"><p>Smart Advisor يتطلب تثبيت وتفعيل WooCommerce.</p></div>';
        } );
        return;
    }

    if ( class_exists( 'SA_Admin_I18n' ) ) SA_Admin_I18n::init();
    if ( class_exists( 'SA_Settings' ) ) SA_Settings::init();
    if ( class_exists( 'SA_Diagnostic_Logger' ) ) SA_Diagnostic_Logger::init();
    if ( class_exists( 'SA_Project_Type_Settings' ) ) SA_Project_Type_Settings::init();
    if ( class_exists( 'SA_Customer_Service_Settings' ) ) SA_Customer_Service_Settings::init();
    if ( class_exists( 'SA_WhatsApp_Settings' ) ) SA_WhatsApp_Settings::init();
    if ( class_exists( 'SA_WhatsApp_Outbox_Admin' ) ) SA_WhatsApp_Outbox_Admin::init();
    if ( class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) SA_Meta_WhatsApp_Webhook::init();
    if ( class_exists( 'SA_Meta_Embedded_Signup' ) ) SA_Meta_Embedded_Signup::init();
    if ( class_exists( 'SA_AutoMate_Integration' ) ) SA_AutoMate_Integration::init();
    if ( class_exists( 'SA_WhatsApp_Magic_Link' ) ) SA_WhatsApp_Magic_Link::init();
    if ( class_exists( 'SA_WhatsApp_Registration' ) ) SA_WhatsApp_Registration::init();
    if ( class_exists( 'SA_Agent_Commerce_Tools' ) ) SA_Agent_Commerce_Tools::init();
    if ( class_exists( 'SA_Advisor_Skills' ) ) SA_Advisor_Skills::init();
    if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) SA_QTM_WooCommerce_Reader::init();
    if ( class_exists( 'SA_Vision_Media_Service' ) ) SA_Vision_Media_Service::init();
    if ( class_exists( 'Core_Chat_Controller' ) ) Core_Chat_Controller::init();
    if ( class_exists( 'SA_QTM_REST_Controller' ) ) SA_QTM_REST_Controller::init();
    if ( class_exists( 'SA_QTM_Admin' ) ) SA_QTM_Admin::init();
    if ( class_exists( 'SA_Search_Settings_Admin' ) ) SA_Search_Settings_Admin::init();
    if ( class_exists( 'SA_Category_Response_Templates_Admin' ) ) SA_Category_Response_Templates_Admin::init();
    if ( class_exists( 'SA_Frontend' ) ) SA_Frontend::init();
}, 10 );

add_action( 'sa_refresh_customer_prefs', function() {
    if ( class_exists( 'SA_WhatsApp_Inbox' ) ) {
        SA_WhatsApp_Inbox::purge_old_records();
    }
    if ( class_exists( 'SA_WhatsApp_Outbox' ) ) {
        SA_WhatsApp_Outbox::purge_old_records();
    }
    if ( class_exists( 'SA_Agent_Store' ) ) {
        SA_Agent_Store::purge_old_records();
    }
    if ( class_exists( 'SA_QTM_Database' ) ) {
        SA_QTM_Database::purge_expired_suggestion_sessions();
    }
    if ( class_exists( 'SA_Vision_Media_Service' ) ) {
        SA_Vision_Media_Service::purge_expired_receipts();
    }
}, 20 );
