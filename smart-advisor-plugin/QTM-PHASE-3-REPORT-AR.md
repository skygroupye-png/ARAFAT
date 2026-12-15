# تقرير تنفيذ المرحلة 3 — صفحة الإدارة وواجهة REST ومحرر الأسئلة المرئي (Phase 3 Report)

**التاريخ:** 2026-11-26  
**الحالة:** مكتملة (تم إنشاء جميع ملفات الإدارة والـ REST والواجهة المرئية وربطها بالإضافة)

---

## 1. الملفات المُنشأة والمُعدّلة

| المسار | النوع | الغرض |
|---|---|---|
| `core/class-qtm-rest-controller.php` | جديد | نقاط REST الإدارية `/smart-advisor/v1/admin/*` لإدارة القوالب، الأولوية، التحقق، الإصدارات، الاستعادة، التوليد، التعلم، المزامنة، المحاكاة، والاستيراد/التصدير |
| `core/class-qtm-admin.php` | جديد | صفحة `قوالب الأسئلة الذكية` الفرعية تحت قائمة `smart-advisor` بواجهة عربية RTL مقسمة إلى 6 تبويبات |
| `assets/css/qtm-admin.css` | جديد | تنسيقات لوحة التحكم، البطاقات الإحصائية، المحرر المرئي، وصندوق تعارض الحفظ 409 |
| `assets/js/qtm-admin.js` | جديد | منطق التفاعل عبر `fetch` مع `X-WP-Nonce` لبناء وتعديل الأسئلة والاعتمادات الشرطية (`depends_on`)، عرض فروقات التزامن 409، استعادة الإصدارات، والمحاكاة |
| `smart-advisor.php` | معدّل | تحميل وتفعيل `SA_QTM_REST_Controller` و`SA_QTM_Admin` |
| `tests/test-qtm-phase-3-admin.php` | جديد | اختبارات التحقق من الصلاحيات (401/403)، التحقق من REST Nonce، تعارض 409، وحجم الاستيراد الأقصى (413) |

---

## 2. تفاصيل التنفيذ والأمان

1. **الصلاحيات والحماية من CSRF / DoS**:
   - جميع مسارات `/smart-advisor/v1/admin/*` محمية بدالة `SA_QTM_REST_Controller::admin_permission()` التي تتحقق من `is_user_logged_in()` وامتلاك صلاحية `manage_woocommerce` أو `manage_options` بالإضافة إلى التحقق من رمز `wp_rest` في الترويسة `X-WP-Nonce`.
   - حماية مسار الاستيراد `/admin/templates/import` بحد أقصى للحجم (`512 KB` / رمز `413`).
   - استخدام دالة `esc()` في JavaScript وعدم حقن أي HTML خام من المدخلات.

2. **المحرر المرئي الشامل (Visual Question Editor)**:
   - يدعم كل أنواع الأسئلة المطلوبة: `text`, `single_select`, `multi_select`, `number`, `price_range`, `yes_no`, `diplomatic_budget`.
   - يدعم تحرير خصائص السؤال الكاملة: `key`, `ask`, `options`, `depends_on` (`key` + `values`), `affects_search`, `affects_recommendation`, `filter_by`, `attribute_aliases`, `enabled`, `required`, وترتيب الأسئلة.
   - يعرض صندوق تعارض الحفظ المتزامن (`HTTP 409`) مع الفروقات (`diff`) وخيار التحديث من الخادم دون فقدان صامت.
   - يعرض سجل الإصدارات مع زر **استعادة هذا الإصدار** غير التدميري.

---

## 3. حالة الاختبار والتحقق

- **اختبارات PHP**: تم إنشاء `tests/test-qtm-phase-3-admin.php`. نظراً لعدم توفر مترجم `php` CLI في بيئة الحاوية الحالية، **لم يتم تنفيذ الاختبار محلياً** ويجب تشغيله على بيئة PHP 7.4+ الفعلية عبر:
  `php smart-advisor-plugin/tests/test-qtm-phase-3-admin.php`
