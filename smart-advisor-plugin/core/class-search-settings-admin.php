<?php
/**
 * Smart Advisor - Search & Products Settings Admin Page
 *
 * Dedicated control page separating programmatic search, Arabic normalization,
 * WooCommerce taxonomy resolution, and synonym rules from Customer Service AI wording.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Search_Settings_Admin {

    const MENU_SLUG = 'sa-search-products';
    const OPTION    = 'sa_search_config';

    private static function t( $ar, $en ) {
        if ( ! class_exists( 'SA_Admin_I18n' ) && is_readable( __DIR__ . '/class-admin-i18n.php' ) ) {
            require_once __DIR__ . '/class-admin-i18n.php';
        }
        return class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::t( $ar, $en ) : (string) $ar;
    }

    private static function dir() {
        if ( ! class_exists( 'SA_Admin_I18n' ) && is_readable( __DIR__ . '/class-admin-i18n.php' ) ) {
            require_once __DIR__ . '/class-admin-i18n.php';
        }
        return class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::dir() : 'rtl';
    }

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ], 24 );
        add_action( 'admin_post_sa_save_search_settings', [ __CLASS__, 'save' ] );
    }

    public static function add_menu() {
        if ( ! function_exists( 'add_submenu_page' ) ) {
            return;
        }
        $cap = ( function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) )
            ? 'manage_woocommerce'
            : 'manage_options';

        add_submenu_page(
            'smart-advisor',
            self::t( 'البحث والمنتجات', 'Search & Products' ),
            self::t( 'البحث والمنتجات', 'Search & Products' ),
            $cap,
            self::MENU_SLUG,
            [ __CLASS__, 'render' ]
        );
    }

    public static function defaults() {
        return [
            'synonym_matching_enabled'          => 1,
            'nearest_category_fallback_enabled' => 1,
            'alternatives_fallback_enabled'     => 1,
            'apply_enabled_category_templates'  => 1,
        ];
    }

    public static function sanitize( $input ) {
        $in = is_array( $input ) ? $input : [];
        return [
            'synonym_matching_enabled'          => ! empty( $in['synonym_matching_enabled'] ) ? 1 : 0,
            'nearest_category_fallback_enabled' => ! empty( $in['nearest_category_fallback_enabled'] ) ? 1 : 0,
            'alternatives_fallback_enabled'     => ! empty( $in['alternatives_fallback_enabled'] ) ? 1 : 0,
            'apply_enabled_category_templates'  => ! empty( $in['apply_enabled_category_templates'] ) ? 1 : 0,
        ];
    }

    public static function get_config() {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        return wp_parse_args( $saved, self::defaults() );
    }

    public static function is_enabled( $key, $default = true ) {
        $cfg = self::get_config();
        if ( ! array_key_exists( $key, $cfg ) ) {
            return (bool) $default;
        }
        return ! empty( $cfg[ $key ] );
    }

    public static function save() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html( self::t( 'غير مصرح لك.', 'Unauthorized.' ) ) );
        }
        check_admin_referer( 'sa_save_search_settings' );

        $in    = isset( $_POST['sa_search'] ) && is_array( $_POST['sa_search'] ) ? wp_unslash( $_POST['sa_search'] ) : [];
        $clean = self::sanitize( $in );
        if ( class_exists( 'SA_Settings' ) ) {
            $clean = SA_Settings::ensure_db_storable( $clean );
        }
        update_option( self::OPTION, $clean, false );

        if ( class_exists( 'SA_Settings' ) ) {
            SA_Settings::clear_option_cache( self::OPTION );
            $persisted = SA_Settings::verify_persisted( self::OPTION, $clean );
        } else {
            $persisted = ( get_option( self::OPTION ) === $clean );
        }

        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && method_exists( 'SA_Taxonomy_Tree_Resolver', 'reset_cache' ) ) {
            SA_Taxonomy_Tree_Resolver::reset_cache();
        }

        $status_arg = $persisted ? [ 'updated' => '1' ] : [ 'save_error' => '1' ];
        wp_safe_redirect( add_query_arg( array_merge( [ 'page' => self::MENU_SLUG ], $status_arg ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html( self::t( 'غير مصرح لك.', 'Unauthorized.' ) ) );
        }

        $c   = self::get_config();
        $dir = self::dir();

        $prod_count = 0;
        if ( function_exists( 'wp_count_posts' ) ) {
            $counts = wp_count_posts( 'product' );
            $prod_count = is_object( $counts ) && isset( $counts->publish ) ? (int) $counts->publish : 0;
        }
        $cat_count = 0;
        if ( function_exists( 'wp_count_terms' ) ) {
            $t_count = wp_count_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
            if ( ! is_wp_error( $t_count ) ) {
                $cat_count = (int) $t_count;
            }
        }
        $enabled_tpl_count = 0;
        if ( class_exists( 'SA_Category_Response_Template_Generator' ) ) {
            $saved_tpls = SA_Category_Response_Template_Generator::get_saved();
            foreach ( (array) ( $saved_tpls['categories'] ?? [] ) as $card ) {
                if ( is_array( $card ) && ! empty( $card['enabled'] ) ) {
                    $enabled_tpl_count++;
                }
            }
        }
        ?>
        <div class="wrap sa-admin-wrap" dir="<?php echo esc_attr( $dir ); ?>">
            <div class="sa-page-header">
                <div class="sa-page-title-row">
                    <h1 class="sa-page-title">
                        <?php echo esc_html( self::t( '🔎 البحث والمنتجات والمرادفات البرمجية', '🔎 Search, Products & Taxonomy Rules' ) ); ?>
                        <span class="sa-badge sa-badge--primary"><?php echo esc_html( self::t( 'قواعد برمجية حقيقية', 'Programmatic Logic' ) ); ?></span>
                    </h1>
                    <p class="sa-page-subtitle"><?php echo esc_html( self::t( 'تنظيم إعدادات محرك البحث (Service_Smart_Search و SA_Taxonomy_Tree_Resolver) وتطبيع العربية وربط المرادفات ببيانات WooCommerce الفعلية.', 'Organizes live WooCommerce search controls (Service_Smart_Search & SA_Taxonomy_Tree_Resolver), Arabic normalization, and category synonym resolution.' ) ); ?></p>
                </div>
                <div class="sa-header-links">
                    <?php if ( class_exists( 'SA_Admin_I18n' ) ) { SA_Admin_I18n::render_switcher( self::MENU_SLUG ); } ?>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-category-response-templates' ) ); ?>"><?php echo esc_html( self::t( '📂 قوالب ردود التصنيفات', '📂 Category Templates' ) ); ?></a>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-question-templates' ) ); ?>"><?php echo esc_html( self::t( '❓ قوالب الأسئلة الذكية', '❓ Smart Question Templates' ) ); ?></a>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>"><?php echo esc_html( self::t( '🤖 خدمة العملاء AI', '🤖 Customer Service AI' ) ); ?></a>
                </div>
            </div>

            <?php if ( isset( $_GET['save_error'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><strong><?php echo esc_html( self::t( 'تعذر حفظ إعدادات البحث والمنتجات.', 'Failed to persist Search & Products settings.' ) ); ?></strong></p></div>
            <?php elseif ( isset( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html( self::t( '✅ تم حفظ إعدادات البحث والمنتجات وتحديث ذاكرة التصنيفات بنجاح.', '✅ Search & Products settings saved and taxonomy cache refreshed.' ) ); ?></p></div>
            <?php endif; ?>

            <div class="sa-alert sa-alert--info">
                <strong><?php echo esc_html( self::t( '📌 فصل المسؤوليات: البحث البرمجي مقابل التعليمات النصية', '📌 Separation of Concerns: Programmatic Search vs. Custom Instructions' ) ); ?></strong>
                <span><?php echo esc_html( self::t( 'جميع خيارات هذه الصفحة تؤثر مباشرة على محرك البحث وربط تصنيفات WooCommerce الحقيقية. أما التعليمات المخصصة في «خدمة العملاء AI» فتتحكم في النبرة والصياغة اللغوية للرد فقط ولا تغيّر نتائج البحث أو الأسعار أو المخزون.', 'Options on this page govern actual WooCommerce catalog lookup and taxonomy resolution. Custom Instructions in Customer Service AI control phrasing and tone only—never search logic, prices, or stock.' ) ); ?></span>
            </div>

            <div class="sa-status-grid">
                <div class="sa-stat-tile is-primary">
                    <div class="sa-stat-label"><?php echo esc_html( self::t( 'المنتجات المنشورة (WooCommerce)', 'Published Products (WooCommerce)' ) ); ?></div>
                    <div class="sa-stat-val sa-stat-val--lg"><?php echo (int) $prod_count; ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( self::t( 'المصدر الحصري للأسعار والمخزون والروابط', 'Exclusive source of prices, stock & URLs' ) ); ?></div>
                </div>
                <div class="sa-stat-tile is-purple">
                    <div class="sa-stat-label"><?php echo esc_html( self::t( 'تصنيفات المتجر (product_cat)', 'Store Categories (product_cat)' ) ); ?></div>
                    <div class="sa-stat-val sa-stat-val--lg"><?php echo (int) $cat_count; ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( self::t( 'قوالب التصنيفات المفعّلة:', 'Enabled category templates:' ) ); ?> <strong><?php echo (int) $enabled_tpl_count; ?></strong></div>
                </div>
                <div class="sa-stat-tile is-success">
                    <div class="sa-stat-label"><?php echo esc_html( self::t( 'تطبيع الكلمات العربية', 'Arabic Morphology Normalization' ) ); ?></div>
                    <div class="sa-stat-val"><?php echo esc_html( self::t( 'مفعّل برمجياً', 'Active in Engine' ) ); ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( self::t( 'الهمزات (أ/إ/آ ← ا)، التاء المربوطة (ة ← ه)، الألف المقصورة (ى ← ي)، التشكيل والمسافات', 'Hamza, Taa Marbuta, Alef Maqsura, diacritics & spaces' ) ); ?></div>
                </div>
                <div class="sa-stat-tile is-success">
                    <div class="sa-stat-label"><?php echo esc_html( self::t( 'حماية عدم الاختلاق', 'Zero-Fabrication Guard' ) ); ?></div>
                    <div class="sa-stat-val"><?php echo esc_html( self::t( 'صارم (غير قابل للتعطيل)', 'Strict (Always Enforced)' ) ); ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( self::t( 'التشابه اللغوي لا يُعد تطابقاً مؤكداً ولا تُخترع أسعار أو منتجات', 'Similarity never implies exact product match; zero invented data' ) ); ?></div>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="sa_save_search_settings">
                <?php wp_nonce_field( 'sa_save_search_settings' ); ?>

                <div class="sa-two-col">
                    <section class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">⚙️ <?php echo esc_html( self::t( 'ضوابط البحث والمرادفات والبدائل', 'Search, Synonyms & Alternatives Controls' ) ); ?></h2>
                                <p class="sa-card-desc"><?php echo esc_html( self::t( 'إعدادات تشغيلية مباشرة تحافظ على سلوك الإضافة الحالي عند تفعيلها افتراضياً دون إنشاء محرك بحث موازٍ.', 'Operational switches preserving default behavior while linking category templates/synonyms cleanly to the existing search engine.' ) ); ?></p>
                            </div>
                        </div>

                        <div class="sa-form-stack">
                            <label class="sa-check-item">
                                <input type="checkbox" name="sa_search[synonym_matching_enabled]" value="1" <?php checked( $c['synonym_matching_enabled'], 1 ); ?>>
                                <span>
                                    <strong><?php echo esc_html( self::t( 'مطابقة المرادفات المدمجة والمخصّصة', 'Enable Core & Custom Category Synonym Matching' ) ); ?></strong><br>
                                    <small class="sa-help"><?php echo esc_html( self::t( 'يربط مرادفات SA_Taxonomy_Tree_Resolver ومعجم المرادفات في قوالب التصنيفات المفعّلة لاكتشاف التصنيف الصحيح دون تجاوز مواصفات المنتج.', 'Links core resolver synonyms and enabled Category Templates synonyms strictly for category discovery—never faking exact product matches.' ) ); ?></small>
                                </span>
                            </label>

                            <label class="sa-check-item">
                                <input type="checkbox" name="sa_search[nearest_category_fallback_enabled]" value="1" <?php checked( $c['nearest_category_fallback_enabled'], 1 ); ?>>
                                <span>
                                    <strong><?php echo esc_html( self::t( 'تفعيل البحث عن التصنيف الأقرب عند عدم وجود تصنيف مطابق حرفياً', 'Enable Nearest Category Fallback' ) ); ?></strong><br>
                                    <small class="sa-help"><?php echo esc_html( self::t( 'مثال: توجيه طلب «عطر» إلى التصنيف الأقرب «عطور» باستخدام صياغة التصنيف الأقرب القابلة للتحرير في قوالب ردود التصنيفات.', 'Example: Maps a query like "عطر" to closest verified WooCommerce category "عطور" using the editable nearest-category message.' ) ); ?></small>
                                </span>
                            </label>

                            <label class="sa-check-item">
                                <input type="checkbox" name="sa_search[alternatives_fallback_enabled]" value="1" <?php checked( $c['alternatives_fallback_enabled'], 1 ); ?>>
                                <span>
                                    <strong><?php echo esc_html( self::t( 'اقتراح المنتجات البديلة المتوفرة عند تعذر التطابق الحرفي', 'Suggest Available In-Category Alternative Products' ) ); ?></strong><br>
                                    <small class="sa-help"><?php echo esc_html( self::t( 'يعرض منتجات متاحة في المخزون وبسعر فعلي كخيارات قريبة ومُعلّمة بوضوح كبدائل دون تسرّب من تصنيفات غير مرتبطة.', 'Suggests in-stock verified products inside the matched branch clearly labeled as alternatives.' ) ); ?></small>
                                </span>
                            </label>

                            <label class="sa-check-item">
                                <input type="checkbox" name="sa_search[apply_enabled_category_templates]" value="1" <?php checked( $c['apply_enabled_category_templates'], 1 ); ?>>
                                <span>
                                    <strong><?php echo esc_html( self::t( 'تطبيق قوالب ردود التصنيفات المفعّلة فقط', 'Apply Explicitly Enabled Category Response Templates' ) ); ?></strong><br>
                                    <small class="sa-help"><?php echo esc_html( self::t( 'لا تُطبَّق إلا البطاقات التي فعّلها المدير يدوياً في «قوالب ردود التصنيفات»؛ تبقى باقي التصنيفات بالسلوك الافتراضي التلقائي.', 'Only category templates explicitly enabled by admin are applied; all other categories keep default behavior.' ) ); ?></small>
                                </span>
                            </label>
                        </div>
                    </section>

                    <section class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">🧬 <?php echo esc_html( self::t( 'مكونات المحرك النشطة وثوابت التطبيع', 'Active Search Components & Normalization Invariants' ) ); ?></h2>
                                <p class="sa-card-desc"><?php echo esc_html( self::t( 'مرجع برمجي مباشر للملفات المسؤولة عن البحث والفلترة (لا يتأثر بتعليمات الشخصية النصية).', 'Read-only architectural map of search modules unaffected by persona prompts.' ) ); ?></p>
                            </div>
                        </div>

                        <div class="sa-test-kv-grid" style="margin-top:0;">
                            <div class="sa-kv-box">
                                <div class="sa-kv-k"><?php echo esc_html( self::t( 'محرك البحث الأساسي', 'Core Product Engine' ) ); ?></div>
                                <div class="sa-kv-v" dir="ltr">Service_Smart_Search</div>
                            </div>
                            <div class="sa-kv-box">
                                <div class="sa-kv-k"><?php echo esc_html( self::t( 'محلل شجرة التصنيفات والعربية', 'Taxonomy & Arabic Resolver' ) ); ?></div>
                                <div class="sa-kv-v" dir="ltr">SA_Taxonomy_Tree_Resolver</div>
                            </div>
                            <div class="sa-kv-box">
                                <div class="sa-kv-k"><?php echo esc_html( self::t( 'البحث الهجين المتعدد المراحل', 'Hybrid Intent Pipeline' ) ); ?></div>
                                <div class="sa-kv-v" dir="ltr">SA_Unified_Product_Search</div>
                            </div>
                        </div>

                        <div class="sa-field" style="margin-top:12px;">
                            <span class="sa-field-label"><?php echo esc_html( self::t( 'قواعد تطبيع النصوص العربية النشطة تلقائياً', 'Active Arabic Normalization Rules' ) ); ?></span>
                            <ul style="margin:6px 18px 0;padding:0;font-size:12.5px;color:var(--sa-text-muted);line-height:1.7;">
                                <li><?php echo esc_html( self::t( 'توحيد الهمزات: أ / إ / آ / ٱ ← ا', 'Hamza unification: أ / إ / آ / ٱ → ا' ) ); ?></li>
                                <li><?php echo esc_html( self::t( 'توحيد التاء المربوطة والألف المقصورة: ة ← ه ، ى ← ي', 'Taa Marbuta & Alef Maqsura: ة → ه, ى → ي' ) ); ?></li>
                                <li><?php echo esc_html( self::t( 'إزالة التشكيل والتطويل (ـ) وتطبيع المسافات المتكررة وفصل بوادئ الاستفسار (عندكم / تبيعو)', 'Stripping diacritics/tatweel, normalizing whitespace, and splitting joined inquiry prefixes' ) ); ?></li>
                                <li><?php echo esc_html( self::t( 'حماية عدم الاختلاق: كل منتج وسعر ومخزون ورابط يُجلب حصراً من كائنات WooCommerce المنشورة والمتوفرة', 'Strict WooCommerce grounding: prices, stock, and permalinks are read directly from live objects' ) ); ?></li>
                            </ul>
                        </div>

                        <div class="sa-btn-row" style="margin-top:12px;">
                            <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-category-response-templates' ) ); ?>"><?php echo esc_html( self::t( '✏️ تعديل المرادفات ورسالة التصنيف الأقرب', '✏️ Edit Category Synonyms & Nearest Message' ) ); ?></a>
                            <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-question-templates#simulator' ) ); ?>"><?php echo esc_html( self::t( '🧪 محاكاة البحث في المحاكي', '🧪 Test Search in Simulator' ) ); ?></a>
                        </div>
                    </section>
                </div>

                <div class="sa-save-bar">
                    <span class="sa-help"><?php echo esc_html( self::t( 'يتم التحقق من حفظ الإعدادات في قاعدة البيانات وتصفية الذاكرة المؤقتة لشجرة التصنيفات فوراً.', 'Settings persistence is verified and the taxonomy tree cache is cleared on save.' ) ); ?></span>
                    <?php submit_button( self::t( '💾 حفظ إعدادات البحث والمنتجات', '💾 Save Search & Products Settings' ) ); ?>
                </div>
            </form>
        </div>
        <?php
    }
}
