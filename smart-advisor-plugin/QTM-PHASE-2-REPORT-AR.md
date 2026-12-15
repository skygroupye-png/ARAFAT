# تقرير المرحلة الثانية: مخطط قاعدة البيانات والترحيل والتخزين — SA Question Template Manager

**التاريخ:** 2026-11-26  
**الحالة:** مكتمل برمجياً (جاهز للمراجعة والانتقال للمرحلة الثالثة)

---

## 1. الملفات المُنشأة والمعدّلة وسبب كل تغيير

| الملف | الإجراء | سبب التعديل / الوظيفة |
|---|---|---|
| `services/class-qtm-database.php` | **جديد** | إنشاء جداول القوالب عبر `dbDelta()` ببادئة `{$wpdb->prefix}sa_` وبدون Foreign Keys، وتقييد الترحيل بخيار `sa_qtm_db_version = '1.0.0'`، وتهيئة الإعدادات الافتراضية `sa_qtm_settings` (بحد مهلة `3` ثوانٍ)، والبذر التلقائي المتكرر-الآمن (Idempotent) للقوالب الـ 14 من `config/question-templates.json` مع الإصدار `1` دون استبدال أو تكرار أي بيانات موجودة، ودالة تنظيف بصمات الجلسات المنتهية `purge_expired_suggestion_sessions()`. |
| `services/class-qtm-repository.php` | **جديد** | طبقة المستودع والتخزين المؤقت (`sa_qtm_runtime_templates_v1` مع إبطال فوري عند الحفظ)، التحقق والتنقيح الصارم لبيانات القوالب (منع تكرار المفاتيح، كشف الحلقات الشرطية، وتحذير/منع تعليق `stop_when` على فروع `depends_on`)، **التحكم المتفائل بالتزامن (`Optimistic Locking`)** عبر `UPDATE ... WHERE id = %d AND current_version = %d` داخل Transaction وإرجاع HTTP `409` مع `Diff`، سجل إصدارات غير قابل للحذف مع استعادة غير تدميرية تنشئ إصداراً نشطاً جديداً، وحماية مهام AI من الكتابة فوق تعديلات يدوية أحدث، وتسجيل ذري لاقتراحات التعلم ببصمة جلسة مشفرة بـ HMAC-SHA256. |
| `smart-advisor.php` | **معدّل** | تحميل `class-qtm-database.php` و`class-qtm-repository.php`، واستدعاء `SA_QTM_Database::install()` عند التفعيل، و`SA_QTM_Database::maybe_upgrade()` في `plugins_loaded`، وتنظيف بصمات جلسات التعلم في مهمة `sa_refresh_customer_prefs` الساعية. |
| `services/class-conversation-analyzer.php` | **معدّل** | ربط `get_templates()` بـ `SA_QTM_Repository::get_runtime_templates()` مع الإبقاء التام على `config/question-templates.json` كاحتياط تلقائي إذا كانت القاعدة غير محملة أو معطلة، وإضافة `reset_templates_cache()`. |
| `tests/test-qtm-phase-2-database.php` | **جديد** | حزمة اختبارات معزولة تغطي: إنشاء الجداول الـ 5 بـ `dbDelta()`، عدم التكرار عند إعادة التفعيل، بوابة `sa_qtm_db_version`، تضارب الحفظ المتزامن وحماية مهام AI (`409 + Diff`)، الاستعادة غير التدميرية للإصدارات، والعدّ الذري للاقتراحات مع عزل المحادثات الفريدة دون بيانات شخصية. |

---

## 2. الجداول المنشأة في قاعدة البيانات (`{$wpdb->prefix}sa_*`)

1. **`wp_sa_question_templates`**: القوالب النشطة والمسودات والمعطلة (`template_key` `UNIQUE`، `current_version`، `priority`، `template_data`، `status`).
2. **`wp_sa_question_template_versions`**: سجل الإصدارات الكامل غير القابل للحذف (`UNIQUE(template_id, version_number)`، `change_source`: `manual`/`ai`/`import`/`restore`، `created_by`).
3. **`wp_sa_question_suggestions`**: اقتراحات الأسئلة الجديدة (`suggestion_key` `UNIQUE`، `occurrence_count`، `unique_conversations`، `status`: `pending`/`approved`/`rejected`/`applied`).
4. **`wp_sa_question_suggestion_sessions`**: بصمات الجلسات غير القابلة للعكس (`HMAC-SHA256`، `UNIQUE(suggestion_id, session_hash)`) لمنع تكرار احتساب المحادثة الفريدة تحت التزامن ودون تخزين أي أرقام هواتف أو معرفات عملاء عامة.
5. **`wp_sa_question_template_bindings`**: ربط القوالب والأسئلة بمعرفات WooCommerce الفعلية (`term_id` / `attribute_slug`) وحالة المزامنة (`valid`/`missing`/`changed`).

---

## 3. التوثيق الصريح للاختبارات والوضع الحالي

- **الاختبارات غير المنفذة محلياً:** نظراً لعدم توفر أداة `php` CLI داخل حاوية العمل الحالية (`which php` لم يُرجع مساراً)، **لم يتم تشغيل `tests/test-qtm-phase-2-database.php` أو الاختبارات السابقة على مفسر PHP هنا**، وتم التحقق المعماري والثابت من التوافق وبنية الاستعلامات يدوياً. يجب تشغيل `php tests/test-qtm-phase-2-database.php` على بيئة PHP 7.4+ للتأكد التنفيذي الكامل.
- **المشكلات/المتطلبات المتبقية للمراحل التالية:** لم تُضف واجهة الإدارة والـ REST API بعد (مقرر في المرحلة الثالثة والمرحلة العاشرة).

---

**التالي حسب الخطة:** **المرحلة الثالثة — صفحة إدارة القوالب والمحرر المرئي (`SA Question Template Manager` Admin UI & Visual Editor)**. هل نبدأ في تنفيذ المرحلة الثالثة؟
