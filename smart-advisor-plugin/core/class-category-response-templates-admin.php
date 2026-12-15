<?php
/** Admin UI for AI-generated WooCommerce category response templates. */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Category_Response_Templates_Admin {

    const MENU_SLUG = 'sa-category-response-templates';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ], 27 );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function add_menu() {
        add_submenu_page( 'smart-advisor', 'قوالب ردود التصنيفات', 'قوالب ردود التصنيفات', 'manage_options', self::MENU_SLUG, [ __CLASS__, 'render' ] );
    }

    public static function register_routes() {
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/generate', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'generate' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/save', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'save' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/generate-one', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'generate_one' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/save-one', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'save_one' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/save-settings', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'save_settings' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates', [
            'methods' => 'GET', 'callback' => [ __CLASS__, 'get_saved' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
    }

    public static function permission( $request = null ) {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            return new WP_Error( 'sa_category_templates_forbidden', 'ليست لديك صلاحية إدارة القوالب.', [ 'status' => 403 ] );
        }
        $nonce = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-WP-Nonce' ) : '';
        return ( '' !== $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) ? true : new WP_Error( 'sa_category_templates_nonce', 'رمز الحماية غير صالح.', [ 'status' => 403 ] );
    }

    public static function generate( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::generate_preview( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'preview' => $res ], 200 );
    }

    public static function save( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $templates = is_array( $body['templates'] ?? null ) ? $body['templates'] : [];
        $res = SA_Category_Response_Template_Generator::save( $templates );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'saved' => $res ], 200 );
    }

    public static function generate_one( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::generate_category_card( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'card' => $res ], 200 );
    }

    public static function save_one( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::save_category_card( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'card' => $res ], 200 );
    }

    public static function save_settings( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $msg  = is_array( $body ) ? (string) ( $body['nearest_category_message'] ?? '' ) : '';
        $res  = SA_Category_Response_Template_Generator::save_nearest_category_message( $msg );
        return new WP_REST_Response( [ 'ok' => true, 'settings' => $res ], 200 );
    }

    public static function get_saved() {
        return new WP_REST_Response( [ 'ok' => true, 'saved' => SA_Category_Response_Template_Generator::get_saved() ], 200 );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'ليست لديك صلاحية إدارة القوالب.' );
        $root       = esc_url_raw( rest_url( 'smart-advisor/v1/admin/category-response-templates' ) );
        $nonce      = wp_create_nonce( 'wp_rest' );
        $saved      = SA_Category_Response_Template_Generator::get_saved();
        $cards      = is_array( $saved['categories'] ?? null ) ? $saved['categories'] : [];
        $categories = SA_Category_Response_Template_Generator::categories();
        $dir        = class_exists( 'SA_Admin_I18n' ) ? SA_Admin_I18n::dir() : 'rtl';
        $default_nearest = SA_Category_Response_Template_Generator::default_nearest_category_message();
        $nearest_msg     = SA_Category_Response_Template_Generator::get_nearest_category_message();
        ?>
        <div class="wrap sa-admin-wrap" dir="<?php echo esc_attr( $dir ); ?>">
            <header class="sa-header">
                <div class="sa-header-brand">
                    <h1>📂 قوالب ردود التصنيفات والمرادفات</h1>
                    <p>تخصيص الكلمات المفتاحية، المرادفات، وصف التصنيف، وقوالب الرد لكل فئة — مع بقاء السلوك الافتراضي القديم مفعّلاً لأي فئة غير مفعّلة.</p>
                </div>
                <div class="sa-header-actions">
                    <?php if ( class_exists( 'SA_Admin_I18n' ) ) { SA_Admin_I18n::render_switcher( self::MENU_SLUG ); } ?>
                    <a class="sa-btn sa-btn-ghost sa-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-search-products' ) ); ?>">🔍 البحث والمنتجات</a>
                    <a class="sa-btn sa-btn-ghost sa-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>">🤖 خدمة العملاء AI</a>
                    <a class="sa-btn sa-btn-ghost sa-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-question-templates' ) ); ?>">💡 الأسئلة الذكية</a>
                </div>
            </header>

            <div class="sa-alert sa-alert-info" style="justify-content:space-between;flex-wrap:wrap">
                <div>
                    <strong>🎴 قالب عرض بطاقات المنتجات والتصنيفات الموحد</strong> (الصور، عدد الصور، وأزرار عرض المنتج / أضف إلى السلة)
                    — يُدار مركزياً من قسم خدمة العملاء AI ولا تُختلق منه أي بيانات منتجات.
                </div>
                <a class="sa-btn sa-btn-secondary sa-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service#sa-card-template-card' ) ); ?>">فتح إعدادات عرض البطاقات</a>
            </div>

            <section class="sa-card" id="sa-nearest-category-card">
                <div class="sa-card-header">
                    <h2><span>🧭</span> رسالة التصنيف الأقرب (عند تعذّر تطابق التصنيف مباشرة)</h2>
                    <span class="sa-badge sa-badge-info">توافق خلفي 100%</span>
                </div>
                <div class="sa-card-body">
                    <div class="sa-field">
                        <label for="sa-nearest-category-msg">نص الرسالة المستخدم عند الانتقال لتصنيف أقرب</label>
                        <textarea id="sa-nearest-category-msg" rows="2" maxlength="500"><?php echo esc_textarea( $nearest_msg ); ?></textarea>
                        <div class="sa-hint">
                            المتغيرات المسموحة فقط:
                            <button type="button" class="sa-var-chip sa-insert-nearest-var" data-var="{requested_category}">{requested_category}</button>
                            <button type="button" class="sa-var-chip sa-insert-nearest-var" data-var="{matched_category}">{matched_category}</button>
                            — إذا تُركت افتراضية يظهر النص الموروث: «<?php echo esc_html( $default_nearest ); ?>»
                        </div>
                    </div>
                    <div class="sa-alert sa-alert-neutral" style="margin-top:8px">
                        <div>
                            <strong>معاينة حية:</strong>
                            <div id="sa-nearest-preview" style="margin-top:4px;font-weight:500"></div>
                        </div>
                    </div>
                    <div class="sa-btn-group" style="margin-top:12px">
                        <button type="button" class="sa-btn sa-btn-primary" id="sa-nearest-msg-save">💾 حفظ رسالة التصنيف الأقرب</button>
                        <button type="button" class="sa-btn sa-btn-secondary" id="sa-nearest-msg-reset">↺ استعادة النص الافتراضي</button>
                        <span id="sa-nearest-msg-status" class="sa-hint" aria-live="polite"></span>
                    </div>
                </div>
            </section>

            <div class="sa-search-toolbar">
                <input id="sa-category-search" type="search" placeholder="ابحث عن تصنيف WooCommerce...">
                <button type="button" class="sa-btn sa-btn-secondary sa-btn-sm" id="sa-category-search-btn">🔍 بحث عن تصنيف</button>
                <button type="button" class="sa-btn sa-btn-ghost sa-btn-sm" id="sa-category-search-clear">إظهار الكل</button>
            </div>

            <div id="sa-category-cards">
            <?php foreach ( $categories as $cat ) :
                $id          = (int) $cat['id'];
                $old         = is_array( $cards[ $id ] ?? null ) ? $cards[ $id ] : [];
                $is_enabled  = ! empty( $old['enabled'] );
                $indent_px   = min( 60, (int) ( ( $cat['depth'] ?? 0 ) * 22 ) );
            ?>
                <section class="sa-card sa-category-card" data-category-id="<?php echo esc_attr( $id ); ?>" data-category-name="<?php echo esc_attr( $cat['name'] ); ?>">
                    <div class="sa-card-header" style="padding-inline-start:<?php echo esc_attr( $indent_px + 20 ); ?>px">
                        <h2>
                            <?php echo ( ( $cat['depth'] ?? 0 ) > 0 ? '↳ ' : '📂 ' ); ?>
                            <?php echo esc_html( $cat['name'] ); ?>
                            <span class="sa-badge sa-badge-neutral"><?php echo (int) ( $cat['count'] ?? 0 ); ?> منتج</span>
                        </h2>
                        <label class="sa-toggle-chip">
                            <input type="checkbox" class="sa-cat-enabled" value="1" <?php checked( $is_enabled ); ?>>
                            <span>تفعيل القالب والمرادفات لهذه الفئة</span>
                        </label>
                    </div>
                    <div class="sa-card-body">
                        <div class="sa-cat-grid">
                            <div class="sa-field">
                                <label>القناة المستهدفة</label>
                                <input class="sa-cat-channel" type="text" value="<?php echo esc_attr( $old['channel'] ?? 'WhatsApp' ); ?>" placeholder="WhatsApp">
                            </div>
                            <div class="sa-field">
                                <label>نبرة الرد</label>
                                <select class="sa-cat-tone">
                                    <option <?php selected( $old['tone'] ?? '', 'احترافية' ); ?>>احترافية</option>
                                    <option <?php selected( $old['tone'] ?? '', 'ودية' ); ?>>ودية</option>
                                    <option <?php selected( $old['tone'] ?? '', 'مختصرة' ); ?>>مختصرة</option>
                                    <option <?php selected( $old['tone'] ?? '', 'فاخرة' ); ?>>فاخرة</option>
                                </select>
                            </div>
                            <div class="sa-field">
                                <label>الميزانية التوجيهية</label>
                                <input class="sa-cat-budget" type="text" value="<?php echo esc_attr( $old['budget'] ?? '300' ); ?>" placeholder="مثال: 300">
                            </div>
                            <div class="sa-field sa-cat-grid-full">
                                <label>وصف مختصر عن نوع المنتجات (لتوليد قالب أدق)</label>
                                <textarea class="sa-cat-brief" rows="3" placeholder="قدم وصفاً موجزاً عن نوع المنتجات دون ذكر أسعار أو مخزون مختلق..."><?php echo esc_textarea( $old['brief'] ?? '' ); ?></textarea>
                            </div>
                            <div class="sa-field sa-cat-grid-full">
                                <label>الكلمات المفتاحية (مفصولة بفاصلة)</label>
                                <input class="sa-cat-keywords" type="text" value="<?php echo esc_attr( $old['keywords'] ?? '' ); ?>" placeholder="مثال: عطر، عطور، عطورات">
                            </div>
                            <div class="sa-field sa-cat-grid-full">
                                <label>مرادفات البحث المرتبطة بالتصنيف (تُربط بمحرك البحث الحالي فقط عند التفعيل)</label>
                                <input class="sa-cat-synonyms" type="text" value="<?php echo esc_attr( $old['synonyms'] ?? '' ); ?>" placeholder="مثال: برفان، برفيوم، بارفان، روائح">
                            </div>
                        </div>

                        <div class="sa-btn-group" style="margin-top:12px">
                            <button type="button" class="sa-btn sa-btn-primary sa-cat-generate">✨ توليد معاينة</button>
                            <button type="button" class="sa-btn sa-btn-secondary sa-cat-save">💾 حفظ بطاقة التصنيف</button>
                            <span class="sa-cat-status sa-hint" aria-live="polite"></span>
                        </div>

                        <div class="sa-cat-result" style="display:<?php echo ! empty( $old ) ? 'block' : 'none'; ?>;border-top:1px solid var(--sa-border);margin-top:14px;padding-top:14px">
                            <div class="sa-field">
                                <label>وصف التصنيف المخصص</label>
                                <textarea class="sa-cat-description" rows="2"><?php echo esc_textarea( $old['description'] ?? '' ); ?></textarea>
                            </div>
                            <div class="sa-field">
                                <label>أسئلة مساعدة داخل التصنيف (كل سؤال في سطر)</label>
                                <textarea class="sa-cat-prompts" rows="3"><?php echo esc_textarea( implode( "\n", (array) ( $old['prompts'] ?? [] ) ) ); ?></textarea>
                            </div>
                            <div class="sa-field">
                                <label>قالب الرد عند تفعيل الفئة (تُجلب المنتجات والأسعار من WooCommerce دائماً)</label>
                                <textarea class="sa-cat-response" rows="4"><?php echo esc_textarea( $old['response_template'] ?? '' ); ?></textarea>
                                <span class="sa-hint">المتغيرات المسموحة: {category_name}، {product_count}، {products_list}، {category_url}، {active_filters}، {budget}، {store_name}.</span>
                            </div>
                        </div>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
            <?php if ( empty( $categories ) ) : ?>
                <div class="sa-alert sa-alert-warning">لا توجد تصنيفات WooCommerce لعرضها حالياً.</div>
            <?php endif; ?>
        </div>
        <script>
        (function(){
            const root = <?php echo wp_json_encode( $root ); ?>;
            const nonce = <?php echo wp_json_encode( $nonce ); ?>;
            const defaultNearest = <?php echo wp_json_encode( $default_nearest ); ?>;

            async function call(url, body) {
                const r = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                    body: JSON.stringify(body)
                });
                const d = await r.json();
                if (!r.ok) throw new Error(d.message || 'تعذر تنفيذ العملية');
                return d;
            }

            const nearestInput = document.getElementById('sa-nearest-category-msg');
            const nearestPreview = document.getElementById('sa-nearest-preview');
            const nearestStatus = document.getElementById('sa-nearest-msg-status');
            function updateNearestPreview() {
                if (!nearestInput || !nearestPreview) return;
                const txt = (nearestInput.value || defaultNearest)
                    .replace(/\{requested_category\}/g, 'عطر')
                    .replace(/\{matched_category\}/g, 'عطور');
                nearestPreview.textContent = txt;
            }
            if (nearestInput) {
                nearestInput.addEventListener('input', updateNearestPreview);
                updateNearestPreview();
            }
            document.querySelectorAll('.sa-insert-nearest-var').forEach(function(btn) {
                btn.onclick = function() {
                    if (!nearestInput) return;
                    const token = btn.dataset.var || '';
                    const pos = nearestInput.selectionStart || nearestInput.value.length;
                    nearestInput.value = nearestInput.value.slice(0, pos) + token + nearestInput.value.slice(pos);
                    updateNearestPreview();
                };
            });
            const nearestSaveBtn = document.getElementById('sa-nearest-msg-save');
            if (nearestSaveBtn) {
                nearestSaveBtn.onclick = async function() {
                    this.disabled = true;
                    nearestStatus.textContent = ' جارٍ الحفظ...';
                    try {
                        const res = await call(root + '/save-settings', {
                            nearest_category_message: nearestInput ? nearestInput.value : ''
                        });
                        if (res.settings && res.settings.nearest_category_message && nearestInput) {
                            nearestInput.value = res.settings.nearest_category_message;
                            updateNearestPreview();
                        }
                        nearestStatus.textContent = ' تم حفظ رسالة التصنيف الأقرب 💾';
                    } catch (e) {
                        nearestStatus.textContent = ' خطأ: ' + e.message;
                    } finally {
                        this.disabled = false;
                    }
                };
            }
            const nearestResetBtn = document.getElementById('sa-nearest-msg-reset');
            if (nearestResetBtn) {
                nearestResetBtn.onclick = function() {
                    if (nearestInput) {
                        nearestInput.value = defaultNearest;
                        updateNearestPreview();
                        nearestStatus.textContent = ' تم استرجاع النص الافتراضي؛ اضغط حفظ لتثبيته.';
                    }
                };
            }

            document.querySelectorAll('.sa-category-card').forEach(function(card) {
                const q = s => card.querySelector(s);
                const payload = () => ({
                    category_id: card.dataset.categoryId,
                    enabled: q('.sa-cat-enabled') && q('.sa-cat-enabled').checked ? 1 : 0,
                    channel: q('.sa-cat-channel').value,
                    tone: q('.sa-cat-tone').value,
                    budget: q('.sa-cat-budget').value,
                    brief: q('.sa-cat-brief').value,
                    keywords: q('.sa-cat-keywords').value,
                    synonyms: q('.sa-cat-synonyms') ? q('.sa-cat-synonyms').value : ''
                });
                q('.sa-cat-generate').onclick = async function() {
                    this.disabled = true;
                    q('.sa-cat-status').textContent = ' جارٍ التوليد...';
                    try {
                        const d = await call(root + '/generate-one', payload()), c = d.card;
                        q('.sa-cat-keywords').value = c.generated_keywords || q('.sa-cat-keywords').value;
                        q('.sa-cat-description').value = c.description;
                        q('.sa-cat-prompts').value = (c.prompts || []).join('\n');
                        q('.sa-cat-response').value = c.response_template;
                        q('.sa-cat-result').style.display = 'block';
                        q('.sa-cat-status').textContent = ' تمت المعاينة؛ راجع الحقول ثم فعّل القالب واضغط حفظ إذا رغبت.';
                    } catch (e) {
                        q('.sa-cat-status').textContent = ' خطأ: ' + e.message;
                    } finally {
                        this.disabled = false;
                    }
                };
                q('.sa-cat-save').onclick = async function() {
                    this.disabled = true;
                    q('.sa-cat-status').textContent = ' جارٍ الحفظ...';
                    try {
                        const p = payload();
                        p.category_name = card.dataset.categoryName || '';
                        p.description = q('.sa-cat-description').value;
                        p.prompts = q('.sa-cat-prompts').value.split('\n').filter(Boolean);
                        p.response_template = q('.sa-cat-response').value;
                        await call(root + '/save-one', p);
                        q('.sa-cat-status').textContent = ' تم الحفظ بنجاح 💾';
                    } catch (e) {
                        q('.sa-cat-status').textContent = ' خطأ: ' + e.message;
                    } finally {
                        this.disabled = false;
                    }
                };
            });

            const search = q => {
                const term = (q || '').trim().toLocaleLowerCase();
                document.querySelectorAll('.sa-category-card').forEach(function(card) {
                    const name = (card.dataset.categoryName || '').toLocaleLowerCase();
                    const syn = ((card.querySelector('.sa-cat-synonyms') || {}).value || '').toLocaleLowerCase();
                    const kw = ((card.querySelector('.sa-cat-keywords') || {}).value || '').toLocaleLowerCase();
                    card.style.display = (!term || name.indexOf(term) > -1 || syn.indexOf(term) > -1 || kw.indexOf(term) > -1) ? 'block' : 'none';
                });
            };
            document.getElementById('sa-category-search-btn').onclick = function() {
                search(document.getElementById('sa-category-search').value);
            };
            document.getElementById('sa-category-search').onkeydown = function(e) {
                if (e.key === 'Enter') { e.preventDefault(); search(this.value); }
            };
            document.getElementById('sa-category-search-clear').onclick = function() {
                document.getElementById('sa-category-search').value = '';
                search('');
            };
        })();
        </script>
        <?php
    }

}
