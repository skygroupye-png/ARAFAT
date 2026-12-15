# تقرير المرحلة الأولى: الفحص المعماري وبوابة الاعتماد — SA Question Template Manager

**التاريخ:** 2026-11-26  
**الحالة:** مكتمل — **بانتظار اعتماد المعمارية من المسؤول قبل تعديل أي كود أو إنشاء جداول أو مسارات REST جديدة** (التزاماً بالبندين `2` و`B.1` و`B.8` من `SPEC.md`).  
**تغييرات الكود/قاعدة البيانات في هذه المرحلة:** `0` ملفات معدلة (فحص قراءة فقط).

---

## 1. ملخص تنفيذي وحالة بيئة التشغيل والاختبار

- **إضافة WordPress (`smart-advisor-plugin` v6.5.7):** تمت مراجعة الملف الرئيسي `smart-advisor.php` وجميع ملفات `core/` (9 ملفات) و`services/` (18 ملفاً) وإعدادات `config/question-templates.json` وواجهة الدردشة (`assets/js/chat.js`, `assets/css/chat.css`) وملفات الاختبار (`tests/` — 31 ملفاً).
- **تطبيق Android (`AutoMate AI`):** تمت مراجعة طبقات الشبكة والمنسّق والبطاقات والإرسال (`SmartAdvisorClient.kt`, `SmartAdvisorResponseParser.kt`, `SmartCollaborationCoordinator.kt`, `UnifiedSmartReplyService.kt`, `ProductMessage.kt`, `ResponseType.kt`, `ReplyDispatcher.kt`).
- **حالة أدوات الفحص في حاوية العمل الحالية:** يتوفر `node` (`/usr/local/bin/node`) و`gradle` (`/opt/gradle/gradle-9.3.1/bin/gradle`)، بينما **أداة `php` CLI غير مثبتة في هذه الحاوية** (`which php` لم يرجع مساراً). وعليه لم تُنفّذ اختبارات PHP التنفيذية آلياً في هذه المرحلة (فحص ثابت ومعماري فقط، وسيُصرّح بدقة بأي اختبار لم يُنفّذ في المراحل اللاحقة التزاماً بـ `B.8`).

---

## 2. خريطة الملفات والكلاسات والجداول والخيارات ومسارات REST الحالية

### 2.1 الملفات والكلاسات الأساسية في إضافة WordPress (`smart-advisor-plugin/`)

| الفئة | الملف | الكلاس | الوظيفة الفعلية الحالية |
|---|---|---|---|
| نقطة الدخول | `smart-advisor.php` | `Smart_Advisor_Plugin` | تحميل 27 ملفاً في `core/` و`services/`، التحقق من WooCommerce، هوكات التفعيل والترقية `maybe_upgrade()`، إضافة جدول `wp_schedule_single_event` لتحديث الأسعار عند حفظ المنتج. |
| القوالب المدمجة | `config/question-templates.json` | — | ملف JSON (مخطط `v2.0.0` / سجل `v2.1.0`) يحوي 14 نوع منتج: `عطر`, `ساعة`, `حذاء`, `حقيبة`, `مفروشات`, `جهاز_كهربائي`, `أدوات_منزلية`, `أزياء`, `العناية_بالبشرة`, `أطفال`, `هدية`, `عناية_شخصية`, `سيارات`, `مثاقب`. |
| الإعدادات والأمان والـ AI | `core/class-settings.php` | `SA_Settings` (`Core_Settings`) | قائمة `smart-advisor`، خيار `sa_config` (مزودو AI، أزرار الواجهة)، دالة `ensure_db_storable()` للتحقق الآمن من حجم/ترميز الحفظ في `wp_options`. |
| مزودو AI | `core/class-gemini.php` | `Core_Gemini` | تنفيذ `chat()` بسلسلة: `gateway` (NewAPI) ← `ollama` (`qwen2.5:1.5b`) ← `gemini` المباشر، مع `sa_ai_http_timeout` (افتراضي 20 ثانية) وCircuit Breaker لمدة 60 ثانية في Transients. |
| الأمان | `core/class-security.php` | `Core_Security` | التحقق من الصلاحيات وREST Nonce وتعقيم المدخلات. |
| التشخيص | `core/class-diagnostic-logger.php` | `SA_Diagnostic_Logger` | صفحة إدارية `smart-advisor-diagnostics`، خيار `sa_diagnostic_events_v1` (آخر 100 حدث منقّح)، ومسار `GET/DELETE /diagnostics` (`manage_options`). |
| الواجهة الأمامية | `core/class-frontend.php`, `assets/js/chat.js`, `assets/css/chat.css` | `SA_Frontend` | ودجت الدردشة (`POST /chat`, `GET /session`)، عرض `category_card` و`products` و`alternatives`، حفظ الجلسة في `sessionStorage` (`sa_chat_state`) والمفضلة في `localStorage` (`sa_wishlist`). |
| أنواع المشاريع (منفصلة) | `core/class-project-type-settings.php` | `SA_Project_Type_Settings` | صفحة فرعية `sa-project-types`، خيار `sa_project_type_configs`: إدارة خطط المشاريع (`bridal_beauty`, `home_furnishing`, `wedding`, مخصصة) وربط مجموعاتها بـ `product_cat` وباني أسئلة للمشاريع فقط (وليس لقوالب بحث المنتجات الدردشية). |
| إعدادات CS وWA | `core/class-customer-service-settings.php`, `core/class-whatsapp-settings.php` | `SA_Customer_Service_Settings`, `SA_WhatsApp_Settings` | خيارا `sa_customer_service_config` و`sa_whatsapp_config`، مفتاح `sa_whatsapp_api_key_hash` ورقم المتجر. |
| متحكم الويب | `core/class-chat-controller.php` | `Core_Chat_Controller` | مسارا `POST /chat` و`GET /session`، Rate Limit ذري (15/دقيقة)، توكن موافقة السلة المؤقت `pending_cart_token` (`sa_cart_approval_*`)، دمج `project_id` وملف العميل. |
| تحليل المحادثة | `services/class-conversation-analyzer.php` | `Service_Conversation_Analyzer` | القارئ الفعلي الوحيد لـ `question-templates.json` via `get_templates()`؛ استخراج `known` وتحديد السؤال التالي `next_required_question()` و`keyword_fallback()` و`recommend()`. |
| البحث الذكي | `services/class-smart-search.php` | `Service_Smart_Search` | `find()` (يعتمد على `get_templates()` و`attribute_aliases`)، و`find_with_category_filters()`، و`find_alternatives_for_product()`، و`find_alternatives_for_category_request()`، و`hydrate_and_sort_saved_products()`، والتحقق الحي من المخزون والسعر (`wc_get_product`). |
| نية التصنيفات والشجرة | `services/class-taxonomy-tree-resolver.php`, `services/class-category-intent-service.php` | `SA_Taxonomy_Tree_Resolver`, `SA_Category_Intent_Service` | كاش شجرة التصنيفات (`sa_taxonomy_tree_structure_v1` TTL 3600s مع إبطال عند التعديل)، تصنيف هرمي (Root/Parent/Leaf)، استخراج اسم المنتج المحدد، الفصل بين `in_stock` و`out_of_stock` و`not_found`، بطاقة التصنيف والبدائل. |
| تكامل WhatsApp | `services/class-whatsapp-reply.php`, `services/class-whatsapp-inbox.php` | `SA_WhatsApp_Reply`, `SA_WhatsApp_Inbox` | مسار `POST /whatsapp/reply` بمصادقة `X-SA-API-Key`، سجل `sa_whatsapp_inbox` للـ Idempotency (Lease/Replay/Conflict 409/Delivery Unknown)، ذاكرة `sa_wa_ctx_<hmac>` (Transient). |
| تكامل AutoMate AI | `services/class-automate-integration.php` | `SA_AutoMate_Integration` | مسارات `/whatsapp/assistant/{capabilities, knowledge, memory, account-action, rules, quality-telemetry}`، قفل تفاؤلي بسيط للذاكرة `revision`، خيارات القواعد والقياسات (`sa_automate_auto_reply_rules_state`, `sa_automate_quality_telemetry`). |
| بقية الخدمات | `class-customer-database.php`, `class-customer-intelligence.php`, `class-customer-profile.php`, `class-customer-behavior.php`, `class-customer-service-composer.php`, `class-advisor-skills.php`, `class-kitchen-cart.php`, `class-project-planner.php`, `class-project-progress.php`, `class-whatsapp-magic-link.php`, `class-whatsapp-registration.php` | متعددة | قاعدة بيانات العملاء والمشاريع والسلة وروابط الدخول السريعة وتوصيات المهارات. |

### 2.2 الجداول الحالية في قاعدة البيانات (12 جدولاً في `SA_Customer_Database`، الإصدار `sa_customer_db_version = '1.5.0'`)

1. `{$wpdb->prefix}sa_customer_profiles` (بيانات الموافقة والملف)
2. `{$wpdb->prefix}sa_customer_searches` (تاريخ البحث عند الموافقة)
3. `{$wpdb->prefix}sa_customer_sizes` (المقاسات المحفوظة للعميل)
4. `{$wpdb->prefix}sa_customer_preferences` (تفضيلات العميل ومصدرها `user`/`inferred`)
5. `{$wpdb->prefix}sa_conversation_summaries` (ملخصات المحادثة المعتمدة)
6. `{$wpdb->prefix}sa_customer_projects` (مشاريع العملاء)
7. `{$wpdb->prefix}sa_customer_events` (أحداث المشاهدة والمفضلة والشراء)
8. `{$wpdb->prefix}sa_project_progress` (تقدم خطوات المشاريع)
9. `{$wpdb->prefix}sa_automate_memories` (ذاكرة AutoMate متعددة المجالات + `revision`)
10. `{$wpdb->prefix}sa_automate_memory_events` (تتبع أحداث الذاكرة)
11. `{$wpdb->prefix}sa_whatsapp_inbox` (جدول Idempotency لرسائل WhatsApp مع `status`, `lease_expires_at`, `response_json`)
12. `{$wpdb->prefix}sa_action_idempotency` (منع تكرار إجراءات السلة/الحساب عبر القنوات)

**النتيجة المعمارية:** لا يوجد أي جدول حالي مخصص لتخزين **قوالب أسئلة البحث عن المنتجات** أو **سجل إصداراتها** أو **ربطها المباشر بمعرفات WooCommerce** أو **اقتراحات الأسئلة الديناميكية المجمّعة**.

### 2.3 الخيارات (`wp_options`) وTransients الحالية

- **`wp_options`:** `sa_config`, `sa_whatsapp_config`, `sa_whatsapp_api_key_hash`, `sa_whatsapp_business_number`, `sa_project_type_configs`, `sa_customer_service_config`, `sa_customer_db_version`, `sa_diagnostic_events_v1`, `sa_automate_auto_reply_rules_state`, `sa_automate_quality_telemetry`, `sa_smart_advisor_account_endpoint_rewrite_version`.
- **`Transients` وذاكرة التشغيل:**
  - `sa_taxonomy_tree_structure_v1`: شجرة تصنيفات WooCommerce الفعلية (TTL 3600 ثانية، تُبطل تلقائياً عند `created_product_cat` / `edited_product_cat` / `delete_product_cat` / `save_post_product`).
  - `sa_wa_ctx_<hmac>`: سياق محادثة WhatsApp حسب رقم/مفتاح المحادثة.
  - `sa_cart_approval_<sha256>`: توكن تأكيد السلة ذو الاستخدام الواحد (10 دقائق + قفل `add_option`).
  - `sa_cb_<provider>` و`sa_cb_<provider>_count`: قاطع الدائرة لمزودي الذكاء الاصطناعي (60 ثانية).
  - `sa_rl_*` و`sa_wa_rl_*`: محدد المعدل الذري في `wp_options`.

### 2.4 مسارات REST API الحالية (`/wp-json/smart-advisor/v1/`)

- **الدردشة (الموقع):** `POST /chat`, `GET /session` (`Core_Chat_Controller`) — مصادقة `X-WP-Nonce: wp_rest` + تحديد معدل 15/دقيقة.
- **WhatsApp:** `POST /whatsapp/reply` (`SA_WhatsApp_Reply`) — مصادقة `X-SA-API-Key` (HMAC مقارنة آمنة) + Idempotency عبر `SA_WhatsApp_Inbox`.
- **AutoMate AI (Android):**
  - `GET /whatsapp/assistant/capabilities`
  - `POST /whatsapp/assistant/knowledge`
  - `POST /whatsapp/assistant/memory`
  - `POST /whatsapp/assistant/account-action`
  - `GET/POST /whatsapp/assistant/rules` و`DELETE /whatsapp/assistant/rules/{rule_id}`
  - `GET/POST /whatsapp/assistant/quality-telemetry`
- **الملف والمشاريع والمهارات والتشخيص:** `/profile`, `/profile/consent`, `/profile/preferences`, `/profile/preferences/{key}`, `/profile/projects`, `/profile/projects/{id}`, `/profile/projects/{id}/progress`, `/profile/projects/{id}/plan`, `/profile/projects/{id}/outputs`, `/profile/insights`, `/recommendations`, `/events/wishlist`, `/skills/complementary-products`, `/skills/project-followups`, `/skills/offers`, `/diagnostics`.

---

## 3. تتبع مسار تحميل `question-templates.json` وانتقال الإجابات للبحث

### 3.1 القراءة والاستدعاء الفعليان
1. **المحمّل الوحيد:** `Service_Conversation_Analyzer::get_templates()` (`services/class-conversation-analyzer.php:30-46`) يقرأ مباشرةً من `MBA_SANDBOX_PATH . 'config/question-templates.json'` مع كاش `private static $templates` بالطلب نفسه فقط.
2. **المستهلكات الفعلية:**
   - `Service_Conversation_Analyzer::analyze()` (يبني System Prompt لـ AI من `types` و`critical_questions` و`stop_when`, يطبّق `extract_known_from_message()`, `filter_known()`, `canonicalize_choice()`, `next_required_question()`, و`keyword_fallback()`).
   - `Service_Smart_Search::find()` (`services/class-smart-search.php:20-21`) يقرأ `multi_category`, `fallback_tags`, `keywords` ويمرّر `$def['critical_questions']` إلى `apply_attribute_filters()` للاستفادة من `filter_by = 'attribute'` و`attribute_aliases`.
3. **أين يُستدعى `Service_Conversation_Analyzer`؟**
   - في الويب (`Core_Chat_Controller::handle_inner()`, سطر 581) وفي واتساب (`SA_WhatsApp_Reply::handle()`, سطر 768) **فقط إذا لم يحسم** `SA_Customer_Service_Composer` أو `SA_Category_Intent_Service::process_turn()` الطلب.
   - **فجوة مهمة مكتشفة:** عندما يستقبل `SA_Category_Intent_Service::process_turn()` طلباً عاماً لتصنيف مثل «أبغى أحذية» أو «أحتاج عطر»، فإنه يُعيد `CATEGORY_BROWSE` مع سؤال `narrowing_hint` عام مبرمج داخل `SA_Taxonomy_Tree_Resolver::concept_definitions()`، **ولا يمر عبر أسئلة القالب التخصصية أو الأسئلة الشرطية (`depends_on`) ولا الأسئلة الديناميكية**. كما أن `SA_AutoMate_Integration::knowledge()` يستدعي `SA_Category_Intent_Service` ولا يستفيد بعد من قوالب الأسئلة المنظمة أو حقل `question` البنيوي.

### 3.2 نقاط الضعف والحالات المبرمجة يدوياً (`Hardcoded`) في المحرك الحالي
- يوجد منطق مبرمج يدوياً في `Service_Conversation_Analyzer::next_required_question()` (الأسطر 569–614) لحالات مثل `budget`/`price`, `size`/`brand`, `kit=bridal`, وحقول التجميل (`need`, `skin_type`, `skin_tone`, `hair_type`, `purpose`) — هذه تحتاج لتجريدها تدريجياً لتعمل كقواعد قالب قياسية دون كسر التوافق الخلفي مع الاختبارات القائمة (`test-5.5-intent.php`, `test-5.5.1-beauty-plan.php`, `test-5.7.2-answer-driven-search.php`).
- بنية الذاكرة في الطلب الحالي (`known_context.known`) تحفظ قيماً خاماً فقط ولا تميز مصدر/حالة الإجابة (`explicit`, `inferred`, `not_provided`, `declined`, `corrected`).

---

## 4. مصفوفة إعادة الاستخدام مقابل التطوير الجديد

| المكوّن | القرار | التبرير المعماري |
|---|---|---|
| `SA_Customer_Database` | **إعادة استخدام/توسيع** (مع خيار `sa_qtm_db_version`) | يحتوي نمط `dbDelta()`، `charset_collate`، وأنماط الإدخال الآمنة؛ لا توجد جداول قوالب ضمن الـ 12 جدولاً الحالية. |
| `SA_Taxonomy_Tree_Resolver` & `SA_Category_Intent_Service` | **إعادة استخدام وتكامل** | يوفر قراءة WooCommerce بالكاش (`sa_taxonomy_tree_structure_v1`) وإبطاله الفوري والفصل بين `in_stock` و`out_of_stock` و`not_found` والبدائل؛ سنربطه بقارئ القوالب والربط عبر `term_id` بدلاً من الأسماء النصية فقط. |
| `Service_Smart_Search` | **إعادة استخدام وتوسيع** | يوفر التحقق الحي من السعر والمخزون (`wc_get_product`) وترتيب الميزانية والصفات؛ نوسعه ليقرأ `attribute_aliases` وحالة التوفر من القالب النشط في قاعدة البيانات بدلاً من JSON الثابت فقط. |
| `SA_Project_Type_Settings` | **إبقاءه كما هو + مشاركة تجربة المحرر فقط** | مصمم لـ *خطط المشاريع* (`sa_project_type_configs`) ومجموعات متعددة ولا يملك `versioning`/`optimistic locking`/`bindings`/`WooCommerce attribute sync`؛ دمجه قسرياً سيكسر `SA_Project_Planner`. |
| `Core_Gemini` & `SA_Diagnostic_Logger` | **إعادة استخدام مباشرة** | `Core_Gemini::chat()` يدعم `gateway -> ollama -> gemini` وفلتر `sa_ai_http_timeout` (نستغله لفرض مهلة `3s` للأسئلة الديناميكية)؛ و`SA_Diagnostic_Logger` يسجل الأخطاء بدون كشف المفاتيح أو بيانات العملاء. |
| `SA_WhatsApp_Inbox` & `sa_action_idempotency` | **إعادة استخدام دون مساس** | تضمن منع التكرار وقفل السلة (`pending_cart_token`). |
| `SA_Settings::ensure_db_storable()` | **إعادة استخدام مباشرة** | ضمان سلامة الترميز وحجم البيانات في خيارات الإضافة. |

---

## 5. المخطط النهائي المقترح لقاعدة البيانات وعقد API

### 5.1 الجداول الجديدة الموصى بإنشائها (تحت `sa_qtm_db_version` وتعمل بـ `dbDelta()`)

إضافةً إلى الجداول الأربعة المرجعية في البند `3.2` من `SPEC.md` (بدون Foreign Keys لتوافق MySQL/MariaDB وببادئة `{$wpdb->prefix}sa_`):

1. **`{$wpdb->prefix}sa_question_templates`**:
   - الأعمدة المرجعية كاملة (`id`, `template_key` `UNIQUE`, `name`, `description`, `schema_version`, `current_version`, `template_data`, `status`, `created_at`, `updated_at`) + عمود `priority INT NOT NULL DEFAULT 100` (مطلوب في البند 4 لإعادة ترتيب أولوية القوالب عند تداخل الكلمات المفتاحية دون فتح كل JSON).
2. **`{$wpdb->prefix}sa_question_template_versions`**:
   - مطابقة للجدول المرجعي (`id`, `template_id`, `version_number` مع `UNIQUE KEY template_version (template_id, version_number)`, `template_data`, `change_summary`, `change_source`, `created_by`, `created_at`). يدعم Optimistic Locking والاستعادة غير التدميرية.
3. **`{$wpdb->prefix}sa_question_suggestions`**:
   - مطابقة للجدول المرجعي (`id`, `suggestion_key` `UNIQUE`, `template_id`, `intent_key`, `question_data`, `occurrence_count`, `unique_conversations`, `status`, `first_seen_at`, `last_seen_at`, `reviewed_by`, `reviewed_at`, `created_at`).
   - **تعديل/إضافة مبررة (للامتثال للبند 9 و`B.3`):** لأن البند `B.3` يلزم بأن *"تُحتسب المحادثة الفريدة مرة واحدة فقط لكل `suggestion_key` داخل الجلسة"* بدون تخزين هواتف أو نصوص محادثات أو معرفات عامة، يُضاف جدول مساعد صغير **`{$wpdb->prefix}sa_question_suggestion_sessions`** (`id`, `suggestion_id`, `session_hash CHAR(64)` بصمة SHA-256 مع Salt الخادم + `created_at` مع `UNIQUE KEY sugg_session (suggestion_id, session_hash)` وTTL تنظيف تلقائي). بهذه الطريقة يكون `INSERT IGNORE` + التحديث الذري لـ `occurrence_count = occurrence_count + 1` و`unique_conversations` دقيقاً 100% تحت التزامن (Concurrency) ودون تسريب أي بيانات شخصية.
4. **`{$wpdb->prefix}sa_question_template_bindings`**:
   - مطابقة للجدول المرجعي (`id`, `template_id`, `binding_type`, `object_id`, `object_slug`, `question_key`, `mapping_data`, `sync_status`, `updated_at`) مع فهرس على `(template_id, sync_status)` و`(binding_type, object_id)`.

- **خيار `wp_options` جديد:** `sa_qtm_db_version` و`sa_qtm_settings` (تفعيل الأسئلة الديناميكية، المهلة الافتراضية `3s`، الحد الأقصى للأسئلة الديناميكية لكل جلسة، عتبة الثقة، عتبة ظهور الاقتراحات).
- **بذر أولي (Migration Idempotent):** استيراد قوالب `config/question-templates.json` الـ 14 عند التثبيت/الترقية الأولى فقط إذا كان الجدول فارغاً عبر `INSERT IGNORE` + `template_version = 1` (`change_source = 'import'`)، مع الإبقاء على `config/question-templates.json` كاحتياط للمقارنة/الاستيراد.

### 5.2 عقد REST API الموحد وخطة التوافق الخلفي (`AutoMate AI` + `WhatsApp` + `Web Chat`)

| المسار الحالي | كيف يتعامل معه `AutoMate AI` و`chat.js` الآن | التطوير المقترح (إضافي / متوافق خلفياً) |
|---|---|---|
| `POST /chat` (وإضافة `POST /chat/answer`, `POST /chat/clarify`) | يقرأ `chat.js`: `reply`, `products`, `alternatives`, `known_context`, `conversation_state`, `category_card`, `product_not_found`. | يمر عبر **نفس المحرك الموحد**؛ إضافة حقول SPEC v1.1 (`api_version: "1.1"`, `response_type`, `message`, `question`, `context`, `actions`, `metadata`) **مع الإبقاء التام** على `reply`, `known_context`, `conversation_state`, `category_card`, `products`, `alternatives`. |
| `POST /whatsapp/reply` | يرسل وافد WhatsApp (`orchestrator_mode` أو الرد المباشر) ويعيد `reply`, `suggested_reply`, `products`, `category_card`, `active_context`. | يضيف `api_version`, `question` (يحوله المحوّل لقائمة خيارات/أزرار نصية أو تفاعلية حسب المزود مع حفظ `option.value` سليماً) دون تغيير سلوك `SA_WhatsApp_Inbox` أو `DELIVERY_UNKNOWN`. |
| `POST /whatsapp/assistant/knowledge` | `SmartAdvisorClient.kt` يقرأ `ok`, `intent`, `products`/`items`, `category_card`, `active_context`, `clarification_needed`, `suggested_reply`, `has_verified_data`. مع `Json { ignoreUnknownKeys = true }`. | إضافة `question` و`response_type` و`context` بشكل إضافي متوافق تماماً مع النسخة الحالية من `SmartAdvisorClient.kt` و`SmartAdvisorResponseParser.kt`؛ ثم في المرحلة 10 توسيع العميل لقراءة `question_key` و`input_type` و`quick_replies` مباشرة (البند `B.6`). |
| مسارات الإدارة الجديدة (`/admin/templates*`, `/admin/suggestions*`, `/admin/woocommerce/*`, `/admin/simulator`) | غير موجودة حالياً. | حماية صارمة بـ `is_user_logged_in() && (current_user_can('manage_woocommerce') \|\| current_user_can('manage_options'))` + تحقق WordPress REST Nonce + Optimistic Locking (`current_version`). |

---

## 6. المخاطر المحتملة وخطة التخفيف

| الخطر | الأثر | خطة المعالجة المعمارية |
|---|---|---|
| **ازدواجية المنطق بين `SA_Category_Intent_Service` و`Service_Conversation_Analyzer`** | تجاهل أسئلة القوالب عند تطابق تصنيف، أو تضارب النتائج. | جعل `SA_QTM_Engine` طبقة مدمجة داخل المسار المشترك تستدعي `SA_Taxonomy_Tree_Resolver` و`Service_Smart_Search` لاكتشاف المنتجات/التصنيفات وتوليد السؤال التالي (ثابت أو ديناميكي) في نقطة قرار واحدة. |
| **بطء مزود AI (> 3 ثوانٍ) وتعليق طلب العميل أو WhatsApp Webhook** | فشل المهلة أو تكرار الرد (`DELIVERY_UNKNOWN`). | فرض فلتر مهلة `3s` عبر `sa_ai_http_timeout` لطلب السؤال الديناميكي فقط، عدم الانتظار بشكل غير متزامن يكتب على الجلسة بعد الإرسال، وتجاهل أي نتيجة متأخرة مع السير الفوري في المسار الآمن (بحث WooCommerce أو سؤال القالب). |
| **كسر تطبيق `AutoMate AI` (نسخ قديمة أو حالة `orchestrator_mode`)** | فشل تحليل JSON أو تكرار الرد. | جميع الحقول الجديدة إضافية (`additive`)؛ الإبقاء على `reply`, `suggested_reply`, `products`, `category_card`, `active_context` كما هي، والاعتماد على `Json { ignoreUnknownKeys = true }` في `SmartAdvisorClient.kt`. |
| **فقدان تعديلات القالب اليدوية عند حفظ متزامن أو توليد AI** | استبدال تعديلات مسؤول آخر. | تنفيذ Optimistic Locking بالخادم (`UPDATE ... WHERE id = %d AND current_version = %d`) داخل Transaction (إن دُعمت) وإرجاع HTTP `409` مع بيانات `Diff`، وحفظ التعديلات في جدول الإصدارات دائماً قبل أي اعتماد. |
| **حذف تصنيف/سمة من WooCommerce بعد ربط القالب** | تعطل فلاتر البحث دون علم المسؤول. | ربط القالب عبر `term_id` في `sa_question_template_bindings` مع تحديث `sync_status` إلى `missing`/`changed` وعرض تنبيه إداري دون حذف السؤال يدوياً. |
| **غياب `php` CLI في حاوية العمل** | تعذر تشغيل اختبارات PHP محلياً هنا. | كتابة اختبارات PHPUnit/Standalone متوافقة مع بنية `smart-advisor-plugin/tests/` لتشغيلها على بيئة PHP المجهزة، مع التحقق عبر فحوصات البناء الثابتة واختبارات `gradle :app:testDebugUnitTest` لجزء Android، وتوضيح الاختبارات غير المنفذة صراحةً في كل مرحلة. |

---

## 7. خطة النسخ الاحتياطي والتراجع (Rollback) قبل المرحلة الثانية

1. قبل إنشاء الجداول في المرحلة الثانية، يتم توثيق حالة البداية وتصدير نسخة مرجعية من `config/question-templates.json` وخيارات `sa_config` و`sa_project_type_configs`.
2. أي ترحيل جديد سيستخدم `sa_qtm_db_version` بشكل مستقل عن `sa_customer_db_version`، ولا يمس الجداول الـ 12 الحالية ولا يحذف أياً منها عند الترقية أو التراجع.
3. التراجع في حال الطوارئ يتم بتعطيل محرك القوالب عبر `sa_qtm_settings['enabled'] = false` ليعود المحرك بسلاسة إلى سلوك `config/question-templates.json` الافتراضي دون فقدان أي بيانات عملاء أو طلبات.

---

**بوابة الاعتماد:** يرجى مراجعة هذا التقرير المعماري واعتماده (أو إبداء أي ملاحظات عليه) قبل الانتقال إلى **المرحلة الثانية (مخطط قاعدة البيانات والترحيل)**، وذلك تنفيذاً لضوابط `SPEC.md`.
