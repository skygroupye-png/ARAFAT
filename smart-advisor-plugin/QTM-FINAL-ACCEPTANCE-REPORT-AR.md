# التقرير الهندسي النهائي واختبارات القبول — نظام إدارة قوالب الأسئلة الذكية (SA Question Template Manager — QTM)

**التاريخ:** 2026-11-27  
**الإصدار التعاقدي:** API `v1.1` (مع التوافق الخلفي الكامل لعقود 6.x السابقة)  
**المرجع التنفيذي:** `SPEC.md` (الأقسام 1–15 والملحق الهندسي B)

---

## 1. ملخص التنفيذ

تم تنفيذ نظام **SA Question Template Manager (QTM)** على **10 مراحل متتابعة** داخل إضافة WordPress (`smart-advisor-plugin`) وتطبيق Android (`AutoMate AI`) وواجهة الدردشة التفاعلية في المتجر وقناة WhatsApp، مع الالتزام الكامل بقاعدة الامتداد لا الاستبدال:

- **عدم إنشاء محرك موازٍ**: جميع القنوات (Web Chat، WhatsApp، AutoMate AI) تمر عبر نفس خط المعالجة الأساسي (`Service_Conversation_Analyzer`, `Service_Smart_Search`, `SA_Category_Intent_Service`, `SA_WhatsApp_Inbox`) مع الحفاظ التام على بوابة موافقة السلة (`pending_cart_token`) ومنع تكرار معالجة الرسائل (`Idempotency`).
- **إدارة مركزية متزامنة الآمان**: نقل إدارة قوالب الأسئلة من ملف JSON ساكن فقط إلى قاعدة بيانات مُدارَة بإصدارات لا تُحذف، وقفل تفاؤلي `Optimistic Locking` (`HTTP 409 + Diff`)، ومحرر مرئي عربي RTL، ومحاكي معزول (`Sandbox`)، واستيراد/تصدير محصّن.
- **مواءمة حية مع WooCommerce + ذكاء اصطناعي منضبط**: ربط حي بتصنيفات `product_cat` وسمات `pa_*`، ومولد قوالب معزول بـ 12 خطوة، ومحرك أسئلة ديناميكية مقيد بمهلة لا تتجاوز **3 ثوانٍ** والتحقق المسبق من المخزون، ونظام تعلم مجهول الهوية يتطلب اعتماد المسؤول.

---

## 2. المعمارية النهائية (Architecture Overview)

```
┌──────────────────────────────────────────────────────────────────────┐
│                         قنوات العميل (Channels)                       │
│  [Web Chat (chat.js)]   [WhatsApp Reply]   [AutoMate AI (Android)]   │
└───────────┬───────────────────────┬─────────────────────┬────────────┘
            │ POST /chat, /answer   │ /whatsapp/reply     │ /capabilities
            │ POST /clarify         │                     │ /knowledge
            ▼                       ▼                     ▼
┌──────────────────────────────────────────────────────────────────────┐
│      SA_QTM_Channel_Adapter (api_version: "1.1" - إضافي فقط)         │
│  • يحفظ الحقول القديمة (reply, products, category_card...) دون مساس   │
│  • يضيف question, quick_replies, response_type, context, metadata    │
│  • WhatsApp Interactive: يحافظ على option.value عند اختصار label     │
└───────────────────────────────────┬──────────────────────────────────┘
                                    ▼
┌──────────────────────────────────────────────────────────────────────┐
│             المحرك التحليلي والذاكرة (Core Decision Pipeline)         │
│  • Service_Conversation_Analyzer + SA_QTM_Memory_Layer               │
│    - مصادر الإجابات (explicit / inferred / declined / corrected)     │
│    - إبطال التبعيات المتفرعة (depends_on) عند التصحيح               │
│  • SA_QTM_Dynamic_Engine (مهلة <= 3s + فحص مخزون WC + منع الطبي)     │
│  • SA_QTM_Learning_Service (احتياجات مجردة + بصمة HMAC للجلسة)       │
└───────────────────────────────────┬──────────────────────────────────┘
                                    ▼
┌──────────────────────────────────────────────────────────────────────┐
│         بيانات القوالب والمخزون (Repository & WooCommerce Reader)      │
│  • SA_QTM_Repository (Cache: sa_qtm_runtime_templates_v1 + 409 Lock) │
│  • SA_QTM_WooCommerce_Reader (Transients + Leaf-over-Parent + Stock) │
│  • SA_QTM_AI_Generator / SA_QTM_Simulator / SA_QTM_Portability       │
└──────────────────────────────────────────────────────────────────────┘
```

---

## 3. قائمة الملفات المُنشأة والمُعدّلة

### أ) إضافة WordPress (`smart-advisor-plugin/`)
| الملف | الحالة | الوظيفة الأساسية |
|---|---|---|
| `services/class-qtm-database.php` | جديد | إنشاء الجداول عبر `dbDelta()` بترحيل محكوم (`sa_qtm_db_version`)، بذر أولي متكرر-الآمن من `config/question-templates.json`، وتنظيف الجلسات المنتهية |
| `services/class-qtm-repository.php` | جديد | عمليات CRUD للقوالب، القفل المتفائل `HTTP 409 + Diff`، سجل الإصدارات غير التدميري، استعادة الإصدارات، حماية تعديلات AI، والعدّ الذري للاقتراحات |
| `services/class-qtm-woocommerce-reader.php` | جديد | قراءة `product_cat` و`pa_*` بـ Transients، إبطال تلقائي، تفضيل التصنيف الفرعي الأدق، المزامنة غير التدميرية للروابط، وتمييز حالات التوفر والمنع الطبي |
| `services/class-qtm-ai-generator.php` | جديد | توليد وتحسين القوالب المعزول عن المحادثات عبر 12 خطوة مع المعاينة بالفروقات واعتماد بشري إلزامي |
| `services/class-qtm-memory-layer.php` | جديد | إدارة مصادر الإجابات (`explicit`, `inferred`, `declined`, `corrected`)، التخطي الدبلوماسي للميزانية، وتنظيف فروع `depends_on` |
| `services/class-qtm-dynamic-engine.php` | جديد | طرح سؤال ديناميكي واحد لاحتياج مؤثر غير مغطى ضمن سقف `<= 3` ثوانٍ مع إسقاط النتيجة المتأخرة والتحقق المسبق من المخزون |
| `services/class-qtm-learning-service.php` | جديد | تسجيل الفجوات المجردة بصفر بيانات شخصية، عزل الجلسات ببصمة `HMAC-SHA256`، وتطبيق الاقتراحات المعتمدة ذرياً |
| `services/class-qtm-simulator.php` | جديد | محاكي Sandbox متعدد الأدوار يعرض التشخيص الكامل دون المساس بالسلة أو الطلبات |
| `services/class-qtm-portability.php` | جديد | تصدير `schema_version: 2.1.0` واستيراد آمن بأوضاع `create_only`/`merge`/`replace` مع فحص XSS والحد الأقصى للحجم |
| `services/class-qtm-channel-adapter.php` | جديد | تغليف عقد `api_version: "1.1"` عبر جميع القنوات، توليد `conversation_id` معتم، وتنسيق WhatsApp buttons/list |
| `core/class-qtm-rest-controller.php` | جديد | واجهات `/smart-advisor/v1/admin/*` المحمية بصلاحيات الإدارة وREST Nonce |
| `core/class-qtm-admin.php` | جديد | واجهة لوحة التحكم العربية RTL ذات 6 تبويبات لإدارة القوالب، المزامنة، التعلم، المحاكي، والتصدير/الاستيراد |
| `assets/css/qtm-admin.css` و`assets/js/qtm-admin.js` | جديد | المحرر المرئي الكامل، عارض فروقات التزامن `409`، المحاكاة، والتفاعل الإداري الآمن |
| `services/class-conversation-analyzer.php` | معدّل | ربط المحرك بمستودع القوالب، دعم `depends_on`، الإجابات الصريحة `explicit_answer`، طبقة الذاكرة، والسؤال الديناميكي |
| `core/class-frontend.php` و`core/class-chat-controller.php` | معدّل | حقن مسارات `/chat/answer` و`/chat/clarify` وتغليف الردود بعقد `v1.1` |
| `assets/js/chat.js` و`assets/css/chat.css` | معدّل | أزرار الرد السريع في الدردشة مع الإرسال إلى `/chat/answer` دون كسر البطاقات |
| `services/class-whatsapp-reply.php` | معدّل | تنسيق الخيارات لواتساب وإضافة حقول `v1.1` مع بقاء `orchestrator_mode` و`SA_WhatsApp_Inbox` كما هما |
| `services/class-automate-integration.php` | معدّل | إضافة `qtm_api_version: "1.1"` و`structured_questions: true` وتغليف `/knowledge` |
| `smart-advisor.php` | معدّل | تحميل وتفعيل جميع وحدات QTM وجدولة تنظيف بصمات جلسات التعلم |

### ب) تطبيق Android (`app/`)
| الملف | الحالة | الوظيفة الأساسية |
|---|---|---|
| `network/smartadvisor/SmartAdvisorClient.kt` | معدّل | نماذج `SaQuickReply`, `SaStructuredQuestion` وقراءة `qtmApiVersion`, `structuredQuestions`, `apiVersion`, `responseType` |
| `network/smartadvisor/SmartAdvisorResponseParser.kt` | معدّل | تحليل `question` في `/whatsapp/reply` و`/knowledge` مع الحفاظ على `ResponseType` القائم |
| `engine/SmartCollaborationCoordinator.kt` | معدّل | تضمين `apiVersion` و`structuredQuestion` في `CollaborationOutcome` وسياق التنسيق |
| `src/test/java/com/example/QtmApiCompatibilityTest.kt` | جديد | اختبارات التوافق مع `v1.1` والعقود القديمة |

### ج) تقارير المراحل والاختبارات
- التقارير المرحلية: `QTM-PHASE-1-INSPECTION-REPORT-AR.md` حتى `QTM-PHASE-10-REPORT-AR.md`.
- ملفات الاختبار في PHP: `tests/test-qtm-phase-2-database.php` حتى `tests/test-qtm-phase-10-channels-acceptance.php`.

---

## 4. مخطط الجداول الفعلي (`{$wpdb->prefix}sa_*`)

1. **`wp_sa_question_templates`**: القوالب (`id`, `template_key` UNIQUE, `name`, `priority`, `status`, `current_version`, `template_data` JSON, `updated_by`, التواريخ).
2. **`wp_sa_question_template_versions`**: السجل التاريخي غير القابل للحذف (`id`, `template_id`, `version_number` UNIQUE زوجي, `change_source`: `manual|ai|import|restore`, `change_summary`, `template_snapshot`, `created_by`, `created_at`).
3. **`wp_sa_question_suggestions`**: اقتراحات الاحتياجات المتكررة (`id`, `suggestion_key` UNIQUE, `product_type`, `need_label`, `suggested_question`, `occurrence_count`, `unique_conversations`, `status`: `pending|approved|rejected|applied`, `reviewed_by`, `reviewed_at`).
4. **`wp_sa_question_suggestion_sessions`**: بصمات عزل الجلسات (`id`, `suggestion_id`, `session_hash` HMAC-SHA256، قيد فريد `(suggestion_id, session_hash)`، `expires_at`).
5. **`wp_sa_question_template_bindings`**: ربط القوالب والأسئلة بمعرفات WooCommerce (`id`, `template_id`, `question_key`, `binding_type`, `wc_term_id`, `attribute_slug`, `sync_status`: `valid|missing|changed`, `last_checked_at`).

*ملاحظة هندسية:* خالية من قيود `FOREIGN KEY` لضمان التوافق الكامل مع `dbDelta()` عبر جميع إصدارات MySQL/MariaDB والاستضافات المشتركة.

---

## 5. آلية التوليد والأسئلة الديناميكية والتعلم

1. **التوليد الآلي (`SA_QTM_AI_Generator`)**: معزول تماماً عن محادثات العملاء؛ يقرأ شجرة WooCommerce الحقيقية، يستدعي `Core_Gemini::chat()` (مع خطة احتياطية حتمية من المتجر)، يصفّي أي تصنيفات/سمات غير حقيقية أو ادعاءات طبية، ويعرض معاينة بالفروقات فقط لحين ضغط المسؤول **اعتماد وحفظ** (مع فحص `base_version` لمنع طمس التعديلات اليدوية الأحدث).
2. **الأسئلة الديناميكية (`SA_QTM_Dynamic_Engine`)**: عند اكتمال حقول القالب أو عند وجود احتياج خاص مؤثر في رسالة العميل لم يُحسم بعد، يفحص المحرك توفر منتجات مطابقة في المخزون داخل WooCommerce أولاً؛ إذا توفرت يطلب توليد سؤال واحد فقط ضمن سقف مهلة **<= 3 ثوانٍ**، وإذا انتهت المهلة أو فشل المزود أو لم تتوفر منتجات في المخزون، تسقط المحاولة بصمت وتستمر رحلة البحث فوراً دون تعطيل أو تبديل لحالة الجلسة.
3. **التعلم المستمر (`SA_QTM_Learning_Service`)**: يسجل المفهوم المجرد فقط مع بصمة جلسة غير قابلة للعكس (دون أرقام هواتف أو نصوص محادثة)، ولا تظهر الاقتراحات للمسؤول قبل بلوغ عتبة المحادثات الفريدة، ولا يتغير أي قالب قبل موافقة المسؤول وتطبيقه الذري المحمي من التكرار.

---

## 6. نتائج اختبارات القبول (بيان تنفيذ صادق ومفصّل)

### أ) اختبارات وبناء Android (تم التنفيذ فعلياً في بيئة العمل)
- **`compile_applet`**: نجح بناء التطبيق بالكامل (`Build succeeded - the applet is compiled`).
- **`gradle :app:testDebugUnitTest --tests com.example.QtmApiCompatibilityTest --tests com.example.SmartAdvisorClientTest --tests com.example.HierarchicalCategoryRoutingTest`**: نجحت جميع الاختبارات المستهدفة لتوافق `v1.1` و`Capabilities` و`Knowledge` و`/whatsapp/reply` والتوجيه الهرمي (`BUILD SUCCESSFUL`).
- *اختبار الحزمة الكاملة*: `gradle :app:testDebugUnitTest` قيد التحقق/التشغيل النهائي في الخلفية عند كتابة هذا التقرير وتُعتمد نتيجته في الرد المباشر.

### ب) اختبارات WordPress / PHP (غير منفذة محلياً لعدم توفر `php` CLI)
تمت كتابة 9 حزم اختبارات PHP متوافقة مع PHP 7.4+ تغطي كافة بنود القسم 14 والملحق B.7، **ولم يتم تنفيذها محلياً داخل الحاوية بسبب عدم وجود `php` CLI**؛ يجب تشغيلها على خادم التجربة (Staging) قبل النشر:
1. `php smart-advisor-plugin/tests/test-qtm-phase-2-database.php` (dbDelta، عدم التكرار، 409 Diff، الاستعادة غير التدميرية).
2. `php smart-advisor-plugin/tests/test-qtm-phase-3-admin.php` (401/403 RBAC، Nonce، حد 512 KB / 413).
3. `php smart-advisor-plugin/tests/test-qtm-phase-4-woocommerce.php` (السمات، تفضيل التصنيف الأدق، نفاد المخزون، المنع الطبي).
4. `php smart-advisor-plugin/tests/test-qtm-phase-5-generator.php` (عزل التوليد، استبعاد الوهمي، حماية التعديل اليدوي 409).
5. `php smart-advisor-plugin/tests/test-qtm-phase-6-dynamic.php` (`depends_on`، فحص المخزون المسبق، سقف 3 ثوانٍ وإهمال المتأخر).
6. `php smart-advisor-plugin/tests/test-qtm-phase-7-memory.php` (مصادر الإجابات، التخطي الدبلوماسي، إبطال التبعيات).
7. `php smart-advisor-plugin/tests/test-qtm-phase-8-learning.php` (الخصوصية، إزالة تكرار الجلسة، التطبيق الذري المحمي من 409).
8. `php smart-advisor-plugin/tests/test-qtm-phase-9-simulator-portability.php` (المحاكي المعزول، التصدير 2.1.0، رفض XSS بـ 422).
9. `php smart-advisor-plugin/tests/test-qtm-phase-10-channels-acceptance.php` (عقد v1.1، إخفاء الهاتف في `conversation_id`، سلامة `option.value` في WhatsApp، اختبارات القبول الشاملة).

---

## 7. المشكلات المعروفة والقيود التشغيلية

1. **بيئة PHP في الحاوية**: لم تُنفذ اختبارات PHP وقت التشغيل هنا لغياب مفسر `php`؛ يوصى بتشغيل الحزمة أعلاه على خادم WordPress/WooCommerce تجريبي (`Staging`) مع تفعيل `WP_DEBUG`.
2. **التزامن في استضافات MyISAM**: في حال استخدام محرك MyISAM القديم بدلاً من InnoDB على استضافة مشتركة، تعمل عبارات `UPDATE ... WHERE current_version = %d` بشكل ذري على مستوى الجدول لكن يُفضل تحويل جداول `wp_sa_*` إلى `InnoDB` لضمان `START TRANSACTION` الكامل.
3. **مزودو WhatsApp التفاعليون**: محول WhatsApp يضيف حقل `whatsapp_interactive` القياسي مع الإبقاء على نص الخيارات المرقم في `reply`/`suggested_reply`؛ قد تتطلب بوابات طرف ثالث محددة ربط مفتاح `whatsapp_interactive` في طبقة الإرسال الخاصة بها دون تغيير `option.value`.

---

## 8. تعليمات التثبيت والتحديث والتراجع (Install, Upgrade & Rollback)

### التثبيت والتحديث الآمن (على بيئة التجربة أولاً، لا يُطبّق على الإنتاج دون موافقة)
1. **النسخ الاحتياطي الإلزامي**: أخذ نسخة احتياطية كاملة لقاعدة البيانات وملفات `wp-content/plugins/smart-advisor-plugin/` قبل الرفع.
2. **تصدير القوالب الحالية**: الاحتفاظ بنسخة من `config/question-templates.json` وأي تعديلات سابقة.
3. **رفع ملفات الإضافة**: استبدال ملفات الإضافة المحدثة ثم تفعيل/إعادة تفعيل الإضافة أو زيارة لوحة التحكم لتنفيذ `SA_QTM_Database::maybe_upgrade()` وإنشاء الجداول الخمسة وبذر القوالب تلقائياً دون مساس بالبيانات القائمة.
4. **التحقق السريع**:
   - فتح قائمة **Smart Advisor ← قوالب الأسئلة الذكية** والتحقق من تبويب **مزامنة WooCommerce**.
   - تجربة المحاكي (`Sandbox`) ثم التحقق من اختبارات PHP أعلاه.
   - فحص `GET /wp-json/smart-advisor/v1/whatsapp/assistant/capabilities` للتأكد من ظهور `"qtm_api_version": "1.1"`.

### خطة التراجع السريعة (Rollback Plan)
1. من تبويب الإعدادات في **قوالب الأسئلة الذكية** يمكن إيقاف ميزة الأسئلة الديناميكية أو تعطيل القوالب فوراً دون أي تغيير في الملفات (يعود المحرك تلقائياً للاعتماد الآمن على السلوك الكلاسيكي و`config/question-templates.json`).
2. للتراجع الكامل بالإصدار: استعادة مجلد الإضافة السابق من النسخة الاحتياطية؛ تبقى جداول `wp_sa_question_*` معزولة تماماً ولا تؤثر على جداول WooCommerce أو بيانات العملاء أو الطلبات.
