# تقرير تنفيذ المرحلة 4 — القارئ التلقائي لـ WooCommerce والمزامنة والتحقق من التوفر (Phase 4 Report)

**التاريخ:** 2026-11-26  
**الحالة:** مكتملة

---

## 1. الملفات المُنشأة والمُعدّلة

| المسار | النوع | الغرض |
|---|---|---|
| `services/class-qtm-woocommerce-reader.php` | جديد | قراءة تصنيفات `product_cat` وسمات `pa_*` ديناميكياً، التخزين المؤقت Transients وإبطاله التلقائي، تفضيل التصنيفات الفرعية الأدق، المزامنة غير التدميرية، وفحص التوفر الفعلي في المخزون ومنع الادعاءات الطبية |
| `smart-advisor.php` | معدّل | تضمين وتفعيل `SA_QTM_WooCommerce_Reader::init()` |
| `tests/test-qtm-phase-4-woocommerce.php` | جديد | اختبارات شجرة التصنيفات، تفضيل التصنيف الفرعي، المزامنة الآمنة، والتحقق من حالات التوفر ومنع الادعاءات الطبية |

---

## 2. تفاصيل التنفيذ

1. **قراءة التصنيفات والسمات مع الكاش (`Transients`)**:
   - دوال `get_categories()` و`get_attributes_with_values()` تخزّنان البنية في `sa_qtm_wc_categories_v1` و`sa_qtm_wc_attributes_v1` لمدة ساعة، وتُبطَل تلقائياً فور تعديل أي تصنيف أو منتج أو سمة عبر خطافات WooCommerce/WordPress.
2. **تفضيل التصنيف الأدق (Leaf-over-parent)**:
   - دالة `prefer_leaf_categories()` تستبعد التصنيف الأب العام إذا وجد ضمن القائمة تصنيف فرعي أدق تابع له، لتقليل نتائج البحث العشوائية.
3. **المزامنة غير التدميرية (`sync_template_bindings`)**:
   - تفحص تطابق `category_ids` و`filter_by` مع بيانات المتجر الحية وتسجل الحالة (`valid`, `missing`, `changed`) في جدول `sa_question_template_bindings` **دون حذف أي سؤال أنشأه المسؤول**.
4. **التحقق من التوفر الفعلي ومنع الادعاءات الطبية (`verify_requirement_availability`)**:
   - تميّز بوضوح بين: `available`, `out_of_stock_only`, `no_matching_products`, `insufficient_data`, و`medical_blocked` قبل السماح بطرح أي سؤال ديناميكي أو اعتماد مواصفات غير مدعومة في المتجر.

---

## 3. حالة الاختبار

- تم إنشاء `tests/test-qtm-phase-4-woocommerce.php` متوافقاً مع PHP 7.4+؛ لم يتم تشغيله محلياً لعدم توفر `php` CLI في الحاوية.
