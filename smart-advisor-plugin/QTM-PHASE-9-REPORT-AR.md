# تقرير تنفيذ المرحلة 9 — محاكي القوالب والاستيراد/التصدير (Phase 9 Report)

**التاريخ:** 2026-11-26  
**الحالة:** مكتملة

---

## 1. الملفات المُنشأة والمُعدّلة

| المسار | النوع | الغرض |
|---|---|---|
| `services/class-qtm-simulator.php` | جديد | محاكي محادثات Sandbox معزول يعرض النية والقالب والمصادر والأسئلة المتخطاة ونتائج البحث دون تعديل السلة أو الطلبات |
| `services/class-qtm-portability.php` | جديد | تصدير JSON بصيغة `2.1.0` واستيراد آمن بأوضاع `create_only` / `merge` / `replace` مع فحص حقن الأكواد |
| `smart-advisor.php` | معدّل | تحميل `SA_QTM_Simulator` و`SA_QTM_Portability` |
| `tests/test-qtm-phase-9-simulator-portability.php` | جديد | اختبارات المحاكاة متعددة الأدوار، التصدير، رفض محاولات حقن XSS، وأوضاع الاستيراد |

---

## 2. تفاصيل التنفيذ

1. **محاكي القوالب (`SA_QTM_Simulator`)**: يعمل بوضع `sandbox_mode: true`، يدعم اختبار القوالب الحية أو المسودات قبل الحفظ، ويمنع تنفيذ عمليات تعديل السلة الفعلية، مع إخراج تشخيص كامل لكل دور (`detected_intent`, `selected_template`, `answers_with_source`, `skipped_questions`, `next_question`, `used_wc_categories`, `used_attributes`).
2. **التصدير والاستيراد الآمن (`SA_QTM_Portability`)**:
   - يدعم تصدير قالب واحد أو جميع القوالب بصيغة موحدة متوافقة مع `schema_version: 2.1.0`.
   - يفحص الاستيراد ضد `<script`, `<?php`, `javascript:`, وسمات أحداث HTML مثل `onload=` / `onerror=` ويرفضها برمز `HTTP 422`.
   - ينشئ إصداراً جديداً غير تدميري عند الدمج (`merge`) أو الاستبدال (`replace`) مع مزامنة روابط WooCommerce.

---

## 3. حالة الاختبار

- تم إنشاء `tests/test-qtm-phase-9-simulator-portability.php`؛ ينتظر التشغيل على بيئة PHP 7.4+ الفعلية نظراً لعدم توفر `php` CLI في الحاوية.
