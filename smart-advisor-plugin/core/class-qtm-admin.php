<?php
/**
 * Smart Advisor - Question Template Manager Admin Page
 *
 * Registers the "مدير قوالب الأسئلة الذكية" admin submenu inside Smart Advisor
 * and mounts the Overview Dashboard, Visual Question Editor, WooCommerce Sync,
 * AI Generator, Learning Queue, Simulator, and Import/Export/Versioning UI.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Admin {

    const MENU_SLUG = 'sa-question-templates';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ], 25 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
    }

    public static function add_menu() {
        if ( ! function_exists( 'add_submenu_page' ) ) {
            return;
        }
        $cap = ( function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' ) )
            ? 'manage_woocommerce'
            : 'manage_options';

        add_submenu_page(
            'smart-advisor',
            'مدير قوالب الأسئلة الذكية',
            'قوالب الأسئلة الذكية',
            $cap,
            self::MENU_SLUG,
            [ __CLASS__, 'render_page' ]
        );
    }

    public static function enqueue_assets( $hook_suffix ) {
        if ( false === strpos( (string) $hook_suffix, self::MENU_SLUG ) ) {
            return;
        }
        $version = defined( 'MBA_VERSION' ) ? MBA_VERSION : '6.5.7';
        $base    = defined( 'MBA_SANDBOX_URL' ) ? MBA_SANDBOX_URL : plugin_dir_url( dirname( __DIR__ ) . '/smart-advisor.php' );

        wp_enqueue_style( 'sa-qtm-admin', $base . 'assets/css/qtm-admin.css', [], $version );
        wp_enqueue_script( 'sa-qtm-admin', $base . 'assets/js/qtm-admin.js', [], $version, true );
        wp_localize_script( 'sa-qtm-admin', 'SA_QTM_CONFIG', [
            'restRoot' => esc_url_raw( rest_url( 'smart-advisor/v1/' ) ),
            'nonce'    => wp_create_nonce( 'wp_rest' ),
            'settings' => SA_QTM_Repository::get_settings(),
        ] );
    }

    public static function render_page() {
        if ( ! function_exists( 'current_user_can' ) || ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) ) {
            wp_die( 'ليست لديك صلاحية إدارة قوالب الأسئلة الذكية.' );
        }
        ?>
        <div class="wrap sa-qtm-wrap" dir="rtl">
            <header class="sa-qtm-header">
                <div>
                    <h1>مدير قوالب الأسئلة الذكية — SA Question Template Manager</h1>
                    <p class="description">إدارة قوالب أسئلة البحث، الربط الحي مع تصنيفات وسمات WooCommerce، التوليد بالذكاء الاصطناعي، المراجعة البشرية للتعلم، والمحاكاة الفورية.</p>
                </div>
                <div class="sa-qtm-header-actions">
                    <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-search-products' ) ); ?>">🔍 البحث والمنتجات</a>
                    <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-category-response-templates' ) ); ?>">📂 قوالب التصنيفات</a>
                    <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>">🤖 خدمة العملاء AI</a>
                    <button type="button" class="button button-secondary" id="sa-qtm-sync-wc-btn">مزامنة WooCommerce</button>
                    <button type="button" class="button button-primary" id="sa-qtm-new-tpl-btn">+ قالب جديد</button>
                </div>
            </header>
            <div class="sa-qtm-notice" style="margin-bottom:14px;">
                <strong>ℹ️ فصل المسؤوليات:</strong> تدير هذه الصفحة <strong>أسئلة تضييق البحث التفاعلية</strong> (مرتبطة بمحرك البحث وسمات WooCommerce) ولا تغيّر شخصية AI أو قوالب ردود التصنيفات أو قيود منع الإرسال.
            </div>

            <nav class="nav-tab-wrapper sa-qtm-tabs" aria-label="أقسام مدير القوالب">
                <a href="#overview" class="nav-tab nav-tab-active" data-tab="overview">النظرة العامة</a>
                <a href="#editor" class="nav-tab" data-tab="editor">القوالب والمحرر المرئي</a>
                <a href="#generator" class="nav-tab" data-tab="generator">مولد القوالب AI</a>
                <a href="#learning" class="nav-tab" data-tab="learning">اقتراحات التعلم</a>
                <a href="#simulator" class="nav-tab" data-tab="simulator">محاكي المحادثة</a>
                <a href="#portability" class="nav-tab" data-tab="portability">الاستيراد والتصدير والإعدادات</a>
            </nav>

            <div id="sa-qtm-notice" class="sa-qtm-notice" hidden></div>

            <!-- 1. Overview Dashboard -->
            <section class="sa-qtm-panel is-active" data-panel="overview">
                <div class="sa-qtm-stats-grid" id="sa-qtm-stats-grid">
                    <div class="sa-qtm-stat-card"><span>إجمالي القوالب</span><strong data-stat="total_templates">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>القوالب المفعّلة</span><strong data-stat="active_templates">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>القوالب المعطلة</span><strong data-stat="disabled_templates">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>إجمالي الأسئلة</span><strong data-stat="total_questions">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>الأسئلة الشرطية</span><strong data-stat="conditional_questions">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>اقتراحات بانتظار المراجعة</span><strong data-stat="pending_suggestions">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>قوالب تحتاج مراجعة</span><strong data-stat="templates_need_review">-</strong></div>
                    <div class="sa-qtm-stat-card"><span>توافق WooCommerce</span><strong data-stat="wc_sync">-</strong></div>
                </div>
                <h2>جميع القوالب (الترتيب حسب الأولوية)</h2>
                <div class="sa-table-wrap">
                    <table class="widefat striped sa-qtm-table" id="sa-qtm-overview-table">
                        <thead>
                            <tr>
                                <th>الأولوية</th>
                                <th>المعرف والاسم</th>
                                <th>الكلمات المفتاحية</th>
                                <th>الأسئلة</th>
                                <th>حالة WooCommerce</th>
                                <th>الإصدار</th>
                                <th>الحالة</th>
                                <th>إجراءات</th>
                            </tr>
                        </thead>
                        <tbody><tr><td colspan="8">جارٍ التحميل...</td></tr></tbody>
                    </table>
                </div>
            </section>

            <!-- 2. Templates Management & Visual Question Editor -->
            <section class="sa-qtm-panel" data-panel="editor">
                <div class="sa-qtm-editor-layout">
                    <aside class="sa-qtm-sidebar">
                        <h3>قائمة القوالب</h3>
                        <ul id="sa-qtm-tpl-list"></ul>
                    </aside>
                    <main class="sa-qtm-editor-main" id="sa-qtm-editor-main">
                        <div class="sa-qtm-form-header">
                            <h2 id="sa-qtm-editor-title">تحرير القالب</h2>
                            <span class="sa-qtm-badge" id="sa-qtm-version-badge">v1</span>
                        </div>
                        <input type="hidden" id="sa-qtm-tpl-id" value="">
                        <input type="hidden" id="sa-qtm-tpl-version" value="1">
                        <div class="sa-qtm-grid-2">
                            <label>معرف القالب (template_key)<input type="text" id="sa-qtm-tpl-key"></label>
                            <label>اسم القالب<input type="text" id="sa-qtm-tpl-name"></label>
                            <label>الحالة
                                <select id="sa-qtm-tpl-status">
                                    <option value="active">مفعّل (active)</option>
                                    <option value="draft">مسودة (draft)</option>
                                    <option value="disabled">معطّل (disabled)</option>
                                </select>
                            </label>
                            <label>الأولوية (الأصغر أولاً عند تداخل الكلمات)<input type="number" id="sa-qtm-tpl-priority" min="1" max="9999" value="100"></label>
                            <label>الحد الأقصى للأسئلة (max_questions)<input type="number" id="sa-qtm-tpl-maxq" min="1" max="10" value="3"></label>
                            <label>حقول التوقف (stop_when — مفصولة بفاصلة)<input type="text" id="sa-qtm-tpl-stopwhen" dir="ltr" placeholder="gender, budget"></label>
                        </div>
                        <label class="sa-qtm-full">وصف القالب<input type="text" id="sa-qtm-tpl-desc"></label>
                        <label class="sa-qtm-full">الكلمات المفتاحية والمرادفات واللهجات (مفصولة بفاصلة)<input type="text" id="sa-qtm-tpl-keywords"></label>
                        <label class="sa-qtm-full">تصنيفات WooCommerce المرتبطة
                            <select id="sa-qtm-tpl-categories" multiple size="5"></select>
                        </label>
                        <label class="sa-qtm-checkbox"><input type="checkbox" id="sa-qtm-tpl-multicat"> متعدد التصنيفات (مثل الهدايا)</label>

                        <hr>
                        <div class="sa-qtm-row-between">
                            <h3>محرر الأسئلة المرئي</h3>
                            <button type="button" class="button" id="sa-qtm-add-question-btn">+ إضافة سؤال</button>
                        </div>
                        <div id="sa-qtm-questions-list" class="sa-qtm-questions-list"></div>

                        <div class="sa-qtm-editor-footer">
                            <input type="text" id="sa-qtm-change-summary" placeholder="ملخص التعديل لسجل الإصدارات">
                            <button type="button" class="button button-primary" id="sa-qtm-save-tpl-btn">حفظ القالب (مع فحص التزامن)</button>
                            <button type="button" class="button" id="sa-qtm-validate-tpl-btn">تحقق من الصحة</button>
                            <button type="button" class="button" id="sa-qtm-clone-tpl-btn">نسخ القالب</button>
                            <button type="button" class="button button-link-delete" id="sa-qtm-delete-tpl-btn">حذف القالب</button>
                        </div>

                        <div id="sa-qtm-conflict-box" class="sa-qtm-conflict-box" hidden></div>

                        <hr>
                        <h3>سجل الإصدارات والاستعادة الآمنة</h3>
                        <div id="sa-qtm-versions-list"></div>
                    </main>
                </div>
            </section>

            <!-- 3. AI Template Generator -->
            <section class="sa-qtm-panel" data-panel="generator">
                <h2>مولد وتحسين القوالب بالذكاء الاصطناعي (معزول عن محادثات العملاء)</h2>
                <div class="sa-qtm-grid-2">
                    <label>وضع التشغيل
                        <select id="sa-qtm-gen-mode">
                            <option value="create">إنشاء قالب جديد</option>
                            <option value="improve">تحسين قالب حالي</option>
                        </select>
                    </label>
                    <label>القالب المستهدف (عند التحسين)
                        <select id="sa-qtm-gen-target-id"><option value="">-- اختر --</option></select>
                    </label>
                    <label>تصنيفات WooCommerce (متعدد)
                        <select id="sa-qtm-gen-categories" multiple size="5"></select>
                    </label>
                    <label>وصف المسؤول ومتطلبات المتجر
                        <textarea id="sa-qtm-gen-prompt" rows="5" placeholder="مثال: أنشئ قالباً ذكياً لبيع الساعات الذكية يميز بين المقاس ونظام التشغيل والميزانية."></textarea>
                    </label>
                </div>
                <p><button type="button" class="button button-primary" id="sa-qtm-run-gen-btn">توليد ومعاينة (12 خطوة تحقق)</button></p>
                <div id="sa-qtm-gen-preview" hidden>
                    <h3>معاينة القالب المولّد والفروقات (بانتظار اعتمادك)</h3>
                    <div id="sa-qtm-gen-checks"></div>
                    <textarea id="sa-qtm-gen-json" rows="14" dir="ltr" class="sa-qtm-code"></textarea>
                    <p>
                        <button type="button" class="button button-primary" id="sa-qtm-approve-gen-btn">اعتماد وحفظ القالب</button>
                    </p>
                </div>
            </section>

            <!-- 4. Continuous Learning Suggestions -->
            <section class="sa-qtm-panel" data-panel="learning">
                <h2>اقتراحات الأسئلة المكتشفة بالتعلم المستمر</h2>
                <p class="description">تظهر الاحتياجات المتكررة بصيغة مجردة خالية من بيانات العملاء الشخصية، ولا تُعدّل القوالب إلا بعد موافقة المسؤول الصريحة.</p>
                <div class="sa-table-wrap">
                    <table class="widefat striped" id="sa-qtm-suggestions-table">
                        <thead>
                            <tr>
                                <th>الاحتياج المجرد</th>
                                <th>السؤال المقترح</th>
                                <th>القالب المرتبط</th>
                                <th>المحادثات الفريدة / التكرار</th>
                                <th>الحالة</th>
                                <th>المراجعة</th>
                            </tr>
                        </thead>
                        <tbody><tr><td colspan="6">جارٍ التحميل...</td></tr></tbody>
                    </table>
                </div>
            </section>

            <!-- 5. Template & Unified Agent Simulator -->
            <section class="sa-qtm-panel" data-panel="simulator">
                <h2>المحاكي الموحد للقوالب ونواة الوكيل وبطاقات الواتساب (معزول تماماً)</h2>
                <div class="sa-qtm-sim-controls">
                    <textarea id="sa-qtm-sim-input" rows="2" placeholder="اكتب رسالة عميل (مثال: قارن بين سماعة برو وسماعة ميني أو ابحث عن كريم للبشرة الدهنية)"></textarea>
                    <div>
                        <label style="margin-left:10px; font-size:13px;"><input type="checkbox" id="sa-qtm-sim-llm"> تفعيل التوجيه بالذكاء الاصطناعي (Core_Gemini)</label>
                        <button type="button" class="button button-primary" id="sa-qtm-sim-send-btn">تشغيل المحاكاة</button>
                        <button type="button" class="button" id="sa-qtm-sim-reset-btn">تصفير الجلسة</button>
                    </div>
                </div>
                <div class="sa-qtm-grid-2">
                    <div id="sa-qtm-sim-chat" class="sa-qtm-sim-box"></div>
                    <div id="sa-qtm-sim-diag" class="sa-qtm-sim-box" dir="ltr"></div>
                </div>
                <div id="sa-qtm-sim-wa-preview" class="sa-qtm-card" style="margin-top:14px;" hidden></div>
            </section>

            <!-- 6. Import/Export & Engine Settings -->
            <section class="sa-qtm-panel" data-panel="portability">
                <div class="sa-qtm-grid-2">
                    <div class="sa-qtm-card">
                        <h3>التصدير والاستيراد بصيغة JSON</h3>
                        <p>
                            <button type="button" class="button" id="sa-qtm-export-all-btn">تصدير جميع القوالب JSON</button>
                        </p>
                        <label>وضع الاستيراد
                            <select id="sa-qtm-import-mode">
                                <option value="merge">دمج ذكي (إنشاء أو تحديث)</option>
                                <option value="create_only">إضافة القوالب الجديدة فقط</option>
                                <option value="replace">استبدال القوالب المطابقة (مع حفظ الإصدار)</option>
                            </select>
                        </label>
                        <textarea id="sa-qtm-import-json" rows="10" dir="ltr" class="sa-qtm-code" placeholder="الصق JSON القوالب هنا..."></textarea>
                        <p><button type="button" class="button button-primary" id="sa-qtm-import-btn">استيراد والتحقق الأمني</button></p>
                    </div>
                    <div class="sa-qtm-card">
                        <h3>إعدادات الأسئلة الديناميكية والتعلم والمهلة</h3>
                        <label class="sa-qtm-checkbox"><input type="checkbox" id="sa-qtm-set-enabled"> تفعيل مدير القوالب من قاعدة البيانات</label>
                        <label class="sa-qtm-checkbox"><input type="checkbox" id="sa-qtm-set-dyn-enabled"> تفعيل الأسئلة الديناميكية للاحتياجات غير المغطاة</label>
                        <label>مهلة توليد السؤال الديناميكي بالثواني (الحد الأقصى 3 ثوانٍ)<input type="number" id="sa-qtm-set-timeout" min="1" max="3" value="3"></label>
                        <label>الحد الأقصى للأسئلة الديناميكية لكل محادثة<input type="number" id="sa-qtm-set-maxdyn" min="0" max="5" value="2"></label>
                        <label>عتبة الثقة المطلوبة (0.10 - 0.99)<input type="number" id="sa-qtm-set-conf" min="0.1" max="0.99" step="0.05" value="0.65"></label>
                        <label class="sa-qtm-checkbox"><input type="checkbox" id="sa-qtm-set-learn-enabled"> تفعيل اكتشاف اقتراحات التعلم المستمر</label>
                        <label>الحد الأدنى للمحادثات الفريدة لظهور الاقتراح<input type="number" id="sa-qtm-set-min-uniq" min="1" max="1000" value="5"></label>
                        <p><button type="button" class="button button-primary" id="sa-qtm-save-settings-btn">حفظ الإعدادات</button></p>
                    </div>
                </div>
            </section>
        </div>
        <?php
    }
}
