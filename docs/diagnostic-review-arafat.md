# مراجعة وإصلاحات: الردود الفارغة وأخطاء NewAPI بين Android وWordPress

**الخلاصة:** لم يظهر فقدان لحقل الرد بين Android وWordPress. نُفذت إصلاحات تشخيصية تفصل `skip_reply` المقصود عن الفراغ الشاذ، وتفصل قبول بدء dispatch عن تأكيد التسليم، وتضيف سياق Gateway منقحاً دون تشغيل fallback عام على HTTP 400. اجتاز Phase 11 واختبار تشخيصات 6.5.7؛ تعثر Phase 9 في حالة اختبار لاحقة، ولم يبدأ اختبار Android لغياب SDK.

المراجعة الأصلية على commit `023d91c969b86a30c873a96cf7f145e64e4db87b`. نُفذت التعديلات على الفرع `fix/diagnostic-empty-reply-and-dispatch` دون تغيير قاعدة بيانات WordPress أو REST API أو منطق WhatsApp/Telegram أو إضافة مسار إرسال. اختُبرت ملفات PHP محلياً دون قاعدة WordPress فعلية.

## 1. الردود الفارغة وhandoff

### Android يرسل `reply` إلى نقطة WordPress نفسها التي تعيد هذا الحقل

`SmartAdvisorClient.endpoint()` يوجه إلى `/wp-json/smart-advisor/v1/whatsapp/reply`، و`send()` ينفذ POST ثم يسجل نتيجة HTTP عبر `DiagnosticNetworkRecorder` مع `expectReplyPayload=true`. جسم الطلب يتضمن الرسالة والمرسل وبيانات السياق عند توفرها. [1]

في الاستجابة، ينتقي `SmartAdvisorResponseParser.parseReplyEndpoint()` النص من `reply` أو `suggested_reply`، من الجذر أو من `data`، مع بدائل مثل `text` و`message`. WordPress يعيد `reply` في الوضع المعتاد، ويضع الرد المقترح في `suggested_reply` عند `orchestrator_mode`. لذلك لا أرى اختلاف اسم حقل يفسر ضياع النص بين هذين الطرفين، ولا يظهر في بناء JSON مسار إسقاط لنص موجود. [2] [3]

### `handoff_paused_silent` نتيجة حالة handoff سابقة، والصمت مقصود

ينفذ WordPress الشرط عند وجود `sender_hash` صالح وعندما تعيد `is_sender_handoff_paused(sender_hash)` قيمة صحيحة. عندها يضيف `handoff_paused_silent` ويعيد `ok: true`, و`status: handoff_paused`, و`reply: ""`, و`skip_reply: true`, و`handoff_pause_active: true`. هذه استجابة صامتة مقصودة للرسائل اللاحقة في المحادثة، وليست نصاً محذوفاً أثناء JSON. [4]

تخزن مهلة الإيقاف في transient مرتبط بهاش المرسل. مدتها الافتراضية يوم واحد، ويستطيع مرشح `sa_wa_handoff_pause_ttl` تغييرها مع حد أدنى قدره 60 ثانية. [5]

لا يلزم أن يكون العميل قد طلب التحويل صراحة. تفعيل الحالة يحصل كذلك بعد prefilter يصنف الرسالة `handoff`، أو عند عدم العثور على المنتج من دون بدائل أو رابط فئة، أو عبر مسارات العنوان/الحديث وخدمة العملاء، أو عند انتهاء مسار البحث بلا جواب أو سؤال توضيحي. لذلك يمكن لتصنيف آلي أن يفعّل الصمت للرسائل التالية. اختبار Phase 9 يثبت هذا النمط عملياً في السيناريوهات المكتوبة: طلب منتج غير موجود أو إشعار حوالة ينتج رداً أولياً موجهاً للفريق، ثم تُسكت المتابعات. [6] [7] [8] [9] [10]

**الطرف والشرط:** WordPress يقرر handoff ويحفظ المهلة لكل `sender_hash`؛ Android ينفذ لاحقاً ما تسمح به الاستجابة. **أصغر إصلاح مقترح:** إبقاء الصمت المقصود، لكن جعل سبب التفعيل ومدة الإيقاف جزءاً واضحاً من التشخيص، والتأكد أن الواجهة تميز `skip_reply` عن عطل الرد الفارغ. إذا كان المطلوب حصره في التحويل الصريح، فالأصغر تغيير شروط ضبط المهلة لا تغيير parser أو إضافة مسار إرسال.

**اختبار إعادة الإنتاج والنتيجة المتوقعة:** أعد سيناريو Phase 9 لطلب منتج غير موجود ثم أرسل رسالة متابعة من `sender_hash` نفسه. المتوقع: الرد الأول يوضح handoff؛ المتابعة تعيد `skip_reply=true` و`reply=""` بلا dispatch إلى WhatsApp؛ ويسجل التشخيص أنها حالة صمت مقصودة، لا `EMPTY_REPLY` شاذة. أضف حالة ضابطة لمرسل مختلف، ويجب ألا يرث مهلة المرسل الأول. [9] [10]

### WordPress يسجل `reply_composed` و`response_sent` حتى عندما لا يوجد رد نصي

الإغلاق الطبيعي `finish_complete` يضيف `reply_composed` و`response_sent` دون اختبار وجود نص. يحسب `empty_reply` من النص والمنتجات، ثم يمنع إضافة anomaly `EMPTY_REPLY` إذا كان `skip_reply` فعالاً. لكنه لا يغير أسماء المرحلتين، ويسجل outcome `UNKNOWN` إذا كان الرد فارغاً. لذلك نعم، يسجل WordPress `response_sent` مع `reply: ""` في handoff الصامت؛ المقصود هنا اكتمال وإرجاع استجابة REST، وليس إرسال رسالة إلى العميل في WhatsApp. كما أن `reply_composed` مضلل إذا لم يُنشأ أي نص. [3]

على Android، `parseServerTrace()` يقرأ `diagnostic_trace.empty_reply` ولا يقرأ `skip_reply` كاستثناء. بعدها يضيف `EMPTY_REPLY` لأي `empty_reply=true`، ويصنفها `UNKNOWN` مع فئة `REPLY_ANOMALY`. النتيجة أن الصمت المقصود قد يظهر كشذوذ على Android رغم أن WordPress تعمد عدم إنشاء هذا الـanomaly في سجله. [11] [12]

**الطرف والمشكلة:** تعريف مرحلة WordPress لا يميز اكتمال HTTP عن إنشاء نص؛ وAndroid يفسر مؤشر الفراغ دون مراعاة نية الصمت. **أصغر إصلاح مقترح:** فصل `response_sent` إلى حدث HTTP response مكتمل، وعدم إضافة `reply_composed` إلا عند نص أو payload رد قابل للإرسال. مرر دلالة `skip_reply` في trace أو تعامل معها Android كحالة intentional no-reply؛ لا تسجلها `EMPTY_REPLY`.

**اختبار إعادة الإنتاج والنتيجة المتوقعة:** أرسل طلباً يعيد `status=handoff_paused`, `skip_reply=true`, `reply=""`, و`diagnostic_trace.empty_reply=true`. المتوقع ألا ينتج Android dispatch أو anomaly `EMPTY_REPLY`، مع بقاء تسجيل اكتمال HTTP. أرسل بدلاً منه `ok=true`, `reply=""` بلا `skip_reply`; المتوقع `UNKNOWN` مع `EMPTY_REPLY`.

### توجد فجوة في كشف الرد الفارغ في مسار Android الحي

في `SmartAdvisorClient.send()` يمرر التطبيق `expectReplyPayload=true` لكنه لا يمرر `analyzedOutcome`. شرط `DiagnosticNetworkRecorder` الذي يكشف الفراغ من محتوى JSON يتطلب وجود `analyzedOutcome`. لذلك لا يعمل في هذا المسار المباشر. يبقى الكشف معتمداً على `diagnostic_trace.empty_reply` المرسل من WordPress؛ والاستجابة الفارغة تماماً أو JSON مثل `{}` قد تسجل `SUCCESS` إذا لم تتضمن مؤشرات فشل أخرى. [1] [11] [12]

يوجد محلل منفصل `ResponseOutcomeAnalyzer` يصنف جسم HTTP 200 الفارغ كـ`WARNING`، لكنه لا يستخدم في `SmartAdvisorClient.send()` الحي. بعد ذلك، إذا لم يجد `NotificationCoordinator` نصاً أو منتجاً أو بطاقة قابلة للإرسال، فإنه يضع idempotency على completed ويرجع `WEBHOOK_NO_REPLY` من دون استدعاء dispatcher أو تسجيل `EMPTY_REPLY`. بالتالي قد يغيب التشخيص حتى عندما لا ترسل Android أي رد فعلي. [13] [14]

**أصغر إصلاح مقترح:** في فرع `WEBHOOK_NO_REPLY` سجّل trace مرتبطاً بنفس traceId وHTTP status، مع نتيجة تميز intentional `skip_reply` عن استجابة ناقصة غير مقصودة. أو استخدم محلل الاستجابة في مسار `send()` المباشر ثم احتفظ بمعلومة `skip_reply` عند تصنيف الفراغ. لا ترسل محتوى فارغاً.

**اختبار إعادة الإنتاج والنتيجة المتوقعة:** عبر fake transport، اختبر جسم HTTP 200 فارغاً، و`{"ok":true,"reply":""}`, وhandoff مع `skip_reply=true`, ورداً نصياً صالحاً، وحالة منتجات صالحة بلا نص. المتوقع: لا dispatch للحالتين الفارغتين؛ anomaly للفراغ غير المقصود فقط؛ لا anomaly للصمت المقصود؛ ولا تصنيف المنتج الصالح كفراغ.

## 2. أخطاء NewAPI وfallback

### مصدر `bad_request` هو رمز HTTP الذي أعادته خدمة Gateway، لا استجابة REST الخاصة بـWordPress

عند اختيار Gateway، يبني `Core_Gemini::chat_gateway()` POST إلى `gateway_url` باستخدام نموذج الإعداد `model`، ومصفوفة `messages`، و`temperature`، وأدوات اختيارية. يأخذ كود HTTP الفعلي من استجابة `wp_remote_post`. كل 4xx عدا 401/403 و404 و429 يصنفه `classify_http_error()` على أنه `bad_request`. لذلك الكود يثبت أن الطرف الذي أعاد 400 هو Gateway المضبوط في WordPress. لا يحدد وحده هل رفض Gateway اسم النموذج أو صيغة الطلب أو وسيطاً أو شرطاً خاصاً بخدمة NewAPI. لا يوجد سجل التشغيل المرفق الذي يحتوي نص خطأ المزود لتعيين السبب المحدد. [15] [16] [25]

السلسلة الافتراضية هي Gateway ثم Ollama ثم Gemini. لكنها تتوقف مباشرةً عند `auth_error` أو `bad_request` استناداً إلى فرضية أن إعادة الطلب إلى مزود آخر لن تغير طلباً مشوهاً. هذا يفسر عدم تجربة fallback بعد 400. لكنه لا يثبت أن كل 400 غير قابل للمعالجة: خطأ نموذج خاص بالبوابة قد يكون قابلاً للتجاوز بمزود مختلف، بينما جسم طلب غير صالح لجميع المزودين لا ينبغي إعادة إرساله كما هو. لا يصح تفعيل إعادة محاولة عامة لكل `bad_request` قبل التحقق من تفاصيله. [15] [16]

اختبار Phase 11 يغطي fallback عند خطأ شبكة على Gateway إلى Gemini Direct، ولا يغطي HTTP 400 أو تمييز رموز أخطاء المزود. [17]

**الطرف والشرط:** تصنيف HTTP والقرار بإيقاف السلسلة في WordPress؛ سبب الرفض الأولي صادر عن Gateway/NewAPI أو توافق الطلب معه. **أصغر إصلاح مقترح:** تسجيل حقول مزود آمنة ومنتقاة مثل `error.code`, `error.type`, `error.param` إضافة إلى HTTP status، ثم تعريف فئات retry صريحة. اسم نموذج غير مدعوم خاص بالبوابة يمكن السماح له بـfallback فقط إذا كان المزود التالي يقبل الطلب المكافئ؛ أما خطأ صياغة مشترك أو إعداد اعتماد غير صالح فيبقى فشلاً بلا إعادة محاولة.

**اختبارات إعادة الإنتاج والنتيجة المتوقعة:** اجعل Gateway يعيد 400 مع `error.code=model_not_supported` وآخر مع رمز يصف malformed request. المتوقع ألا يعاد كل 400 آلياً؛ الأول يصل إلى fallback فقط إذا كان المسار البديل قادراً على معالجة الطلب بعد تحويله، مع وسم `PRIMARY_ENGINE_FAILED`. الثاني يتوقف ويظل `FAILURE` مع سبب منقح. أضف 404 و429 و500 كضوابط للتأكد من بقاء التصنيفات الحالية.

### `gateway_failed_bad_request` خطوة ديناميكية، لكن تفاصيل 400 لا تُحفظ كاملة

لا توجد سلسلة مصدر ثابتة حرفياً باسم `gateway_failed_bad_request`. يبني `Core_Gemini::chat()` خطوة التشخيص بدمج اسم المزود ورمز الخطأ (`$step . '_failed_' . $code`)، فتنتج هذه القيمة عند `step=gateway` و`code=bad_request`. ويضيف `engine_response_received` عند استلام نتيجة صالحة فقط؛ أي أنه لا يثبت وجود استجابة ناجحة من NewAPI في محاولة انتهت بـ400. [15] [26]

يحفظ `chat_gateway()` نص `error.message` فقط من جسم Gateway؛ ولا يحتفظ بجسم الاستجابة الخام أو `error.code/type/param` كاملين. ثم ينقح النص ويقصه سجل الأحداث إلى 220 حرفاً. تنقيح المفاتيح والتوكنات المعروفة والهاتف والبريد مفيد لتقليل كشف الأسرار، لكنه لا يعوض فقدان رمز السبب المنظم، ولا يسمح بتشخيص 400 بدقة. [18] [25]

**أصغر إصلاح مقترح:** إضافة قائمة سماح لحقول خطأ رمزية غير حساسة مع status، مع إبقاء النص المنقح والمختصر. لا تحفظ جسم Gateway الخام أو محتوى الرسائل. اختبر أن `error.code` يبقى ظاهراً، وأن بيانات مفتاح تجريبي أو bearer token أو بريد وهاتف تظل منقحة.

### خطأ المحرك قد يتزامن مع نجاح الطلب النهائي

عند `bad_request`، يسجل `Core_Gemini::chat()` فشل محرك WordPress، ثم يعيد `WP_Error` من دون تشغيل fallback. لكن `Service_Conversation_Analyzer::analyze()` يعتبر أي نتيجة غير نصية صالحة غياباً لنتيجة LLM، ثم يكمل `keyword_fallback` والسياق المعروف، أو يرجع رد chitchat محلياً. عند عدم فشل هذا المسار، يعيد endpoint رداً من WordPress بحالة HTTP 200. في هذه الحالة المحرك فشل، لكن معالجة الطلب أو الرد المحلي قد ينجحان. [15] [19]

`build_diag_trace()` يضم خطوات `Core_Gemini` ورمز خطئه إلى trace النهائي، لكن `DiagnosticNetworkRecorder` على Android لا يعتبر `traceSummary.errorCode=bad_request` وحده فشلاً منطقياً. يتحدد outcome أساساً من أعلام `ok/success/status` أو `analyzedOutcome` أو `empty_reply`. وبما أن طلب Smart Advisor الحي لا يمرر `analyzedOutcome`، يمكن أن يسجل Android `SUCCESS` لاستجابة HTTP 200 محلية صالحة، مع وجود `bad_request` في trace. هذا نجاح لنتيجة المسار الأعلى، وليس نجاحاً لمحرك NewAPI. [11] [12] [26]

`sa_internal_temporary_error` ليس رمزاً بديلاً عن 400. يظهر في catch الخاص باستثناء `Throwable` داخل endpoint، ويعيد WordPress معه 503. أما خطأ Gateway المعتاد فيعود كـ`WP_Error` ويعالج داخل محلل المحادثة، لا عبر هذا catch. [20]

**أصغر إصلاح مقترح:** احتفظ بنجاح/فشل كل مرحلة مستقلاً: `engine_outcome`, `reply_generation_outcome`, `http_outcome`. عند نجاح الرد المحلي بعد فشل NewAPI، يجوز أن يبقى outcome الطلب النهائي ناجحاً، لكن يجب أن يبقى فشل المحرك و`PRIMARY_ENGINE_FAILED` ظاهرين حتى Android. لا تجعل Android يساوي HTTP 200 بنجاح محرك.

**اختبار إعادة الإنتاج والنتيجة المتوقعة:** أعطِ Gateway 400 ثم تحقق أن trace الداخلي يسجل `bad_request` و`FALLBACK_NOT_TRIGGERED`. اجعل المحلل المحلي ينتج رداً صالحاً. المتوقع أن تسجل WordPress نجاح الرد المحلي وفشل NewAPI في مرحلتين منفصلتين، وأن يستقبل Android الإشارة المرحلية بدلاً من عرض نجاح غير مشروط للمحرك.

### مسار NewAPI في Android منفصل عن Gateway في WordPress

`AIReplyEngine.runCollaborationTurn()` يرسل للمحرك الأساسي ثم يوقف عند fallback إذا كان `settings.fallbackEnabled=false`؛ وإذا كان مفعلاً، يجرب المحرك الاحتياطي بعد فشل أو استجابة غير صالحة. هذا مسار محلي منفصل عن استدعاء `SmartAdvisorClient` لنقطة WordPress. لا ينبغي تفسير fallback الذي لا يعمل في أحد المسارين على أنه فشل في الآخر. [21]

## 3. معنى SUCCESS وFAILURE وUNKNOWN وتسليم الرد

في Android، `SUCCESS`, `FAILURE`, و`UNKNOWN` قيم outcome. أما `REPLY_ANOMALY` فهي category وليست outcome؛ و`EMPTY_REPLY` و`HTTP_200_LOGICAL_FAILURE` قيم anomalies. [22]

في WordPress، `finish_complete()` يصنف الرد النهائي بناءً على `ok` ووجود رد/منتجات؛ لا يشترط نجاح المحرك. `Core_Gemini` يحتفظ بسجل منفصل لفشل المحرك أو نجاحه بعد fallback. لذلك يلزم فصل نجاح HTTP عن نجاح المحرك وإنشاء الرد. [3] [15]

يوجد فصل جزئي لحالة الإرسال في Android: `ReplyDispatcher` يعيد `Sent` بعد نجاح استدعاء `RemoteInput` أو إرسال `PendingIntent`؛ وفي مسار Accessibility يضيف الرد إلى طابور ثم يعد الإرسال handoff. هذا يعني قبول/بدء إجراء الإرسال داخل Android، ولا يثبت أن WhatsApp عرض الرسالة أو سلمها للطرف الآخر. [23]

مع ذلك، يسجل `NotificationCoordinator.handleExternalSendOutcome()` حالة `Sent` كـ`SUCCESS` في `STAGE_12_REPLY_DISPLAYED_TO_USER` مع وصف أن الرد أُرسل للمستخدم. هذا أقوى من الدليل المتاح. أما `FailedConfirmed` فيسجل `FAILURE`، و`DeliveryUnknown` يسجل `UNKNOWN`، وهذان التفريقان مناسبان. [23] [27]

**أصغر إصلاح مقترح:** سمِّ حدث `Sent` بوضوح كـ`dispatch_accepted` أو `accessibility_handoff_started`، ولا تسجل `reply_displayed_to_user` إلا عند وجود إشارة فعلية تؤكد العرض. إذا لم تتوفر إشارة تأكيد من التطبيق الهدف، فليكن outcome لهذه المرحلة `UNKNOWN` أو نجاحاً لمرحلة dispatch فقط، لا نجاح تسليم.

**اختبار إعادة الإنتاج والنتيجة المتوقعة:** اختبر نجاح `RemoteInput`, ونجاح بدء `PendingIntent`, وفشل مؤكد، ونتيجة مبهمة. المتوقع أن يسجل الأولان نجاح dispatch فقط؛ `FailedConfirmed` يبقى `FAILURE`؛ و`DeliveryUnknown` يبقى `UNKNOWN`. لا تظهر أي من الحالات الثلاث كدليل على قراءة أو تسليم مؤكد للعميل.

## 4. الإصلاحات المنفذة والتحقق

تصف الأقسام السابقة السلوك عند المراجعة على commit الأساس. يوضح هذا القسم تغييرات الفرع ونتائج تشغيلها. لم يُغيّر أي تغيير قاعدة بيانات WordPress أو REST API أو منطق إرسال القنوات.

### Android: التفريق بين الفراغ الشاذ و`skip_reply`

في `DiagnosticNetworkRecorder.recordHttpResult()`، أصبح كشف الفراغ المتوقع مستقلاً عن وجود `analyzedOutcome`. الجسم الفارغ وJSON بلا نص أو حمولة رد قابلة للإرسال يسجلان `UNKNOWN` مع `EMPTY_REPLY` وفئة `REPLY_ANOMALY`. إذا أرسل WordPress `skip_reply=true`، لا يضيف Android `EMPTY_REPLY`، ويسجل أن النتيجة غير معروفة في `STAGE_PIPELINE`. تُعامل المنتجات والبطاقة والسؤال التفاعلي كحمولة رد غير نصية صالحة.

أضاف `DiagnosticModels.kt` المرحلة `STAGE_13_REPLY_DISPATCH_ACCEPTED`. غيّر `NotificationCoordinator.handleExternalSendOutcome()` تسجيل `ReplyDispatcher.Sent` إلى هذه المرحلة، ووصفها بأنها قبول بدء محلي لا إثبات تسليم. بقيت نتيجتا `FailedConfirmed` و`DeliveryUnknown` ضمن مرحلتي الفشل/المجهول الحاليتين.

أضيف إلى `DiagnosticSystemSuiteTest` اختبار للجسم الفارغ و`reply:""` و`skip_reply:true` ورد نصي صالح ورد منتجات بلا نص. لم يبدأ Gradle الاختبار لأن Android SDK غير متوفر: لم يُضبط `ANDROID_HOME` أو `ANDROID_SDK_ROOT`، وفشل تحديد تبعيات `:app:testDebugUnitTest` لغياب SDK.

### WordPress: وسم الرد المقصود الفارغ

في `SA_WhatsApp_Reply` داخل closure `finish_complete()`، لا يضاف `reply_composed` إلا عند وجود نص أو منتجات أو بطاقة أو سؤال/حمولة تفاعلية. يبقى `response_sent` للدلالة على اكتمال استجابة REST فقط. إذا لم توجد حمولة وكان `skip_reply=true`، لا يسجل الحدث `EMPTY_REPLY`، ويكون outcome هو `UNKNOWN` وstage هي `reply_returned_to_app`.

أضيف إلى `test-6.5.7-diagnostics.php` سيناريو إشعار نظام مع `skip_reply`، ويتحقق من غياب `reply_composed` و`EMPTY_REPLY` ومن outcome `UNKNOWN`. نجح الاختبار.

### Gateway: metadata منقحة مع إبقاء قرار 400 كما هو

في `Core_Gemini::chat_gateway()`، يحفظ الخطأ HTTP status وحقول `type` و`code` و`param` بعد تقييدها وتنقيح القيم المشابهة للأسرار. يظل `Core_Gemini::chat()` يوقف سلسلة المزودين عند `bad_request`؛ لم أضف إعادة fallback عامة لـ400. يثبت اختبار Phase 11 أن رمز `model_not_found` و`param=model` يظهران في metadata المنقحة، وأن المفتاح لا يظهر في الرسالة، وأن طلباً احتياطياً لا ينطلق.

### النتائج الفعلية

| الاختبار | النتيجة |
|---|---|
| `php -l` على ملفات PHP المصدر والاختبارات المعدلة | ناجح لكل الملفات الخمسة |
| `test-7.0.0-phase11-provider-fallback.php` | ناجح، بما في ذلك اختبار HTTP 400 الجديد |
| `test-6.5.7-diagnostics.php` | ناجح، بما في ذلك حالة `skip_reply` الجديدة |
| `test-7.0.0-phase9-log-and-handoff.php` | غير ناجح بالكامل؛ مرّت الحالات حتى بداية اختبار المنتج غير الموجود، ثم فشل التوقع عند السطر 563 بأن «معاكم يدات اتاري قديم» يفعّل handoff. عملت اختبارات الصمت السابقة. لم يعطِ المحرك في هذا harness استجابة نجاح لهذه الحالة، ولم تُعدّل قاعدة handoff لإخفاء الفشل. |
| `:app:testDebugUnitTest --tests com.example.DiagnosticSystemSuiteTest` | لم يبدأ: Gradle لم يجد Android SDK. |
| `git diff --check` | ناجح؛ لا توجد مسافات/علامات patch غير صالحة. |

لم يكتمل تحقق Android، وبقي اختبار Phase 9 الكلي غير ناجح. لذلك هذه النتائج لا تُثبت اكتمال جميع الإصلاحات؛ تسجل فقط الاختبارات التي اجتازت فعلياً والعوائق التي ظهرت.

## المراجع

[1]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/network/smartadvisor/SmartAdvisorClient.kt#L369-L513 "SmartAdvisorClient: عنوان endpoint وإرسال الطلب وتسجيل HTTP"
[2]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/network/smartadvisor/SmartAdvisorResponseParser.kt#L56-L177 "SmartAdvisorResponseParser: قراءة reply وsuggested_reply"
[3]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L436-L479 "SA_WhatsApp_Reply: finish_complete وتسجيل النتيجة"
[4]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L569-L580 "SA_WhatsApp_Reply: handoff_paused_silent"
[5]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L46-L82 "SA_WhatsApp_Reply: تخزين مهلة handoff"
[6]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L836-L879 "SA_WhatsApp_Reply: تصنيف prefilter وتفعيل handoff"
[7]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L945-L963 "SA_WhatsApp_Reply: handoff عند عدم وجود المنتج"
[8]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L1072-L1129 "SA_WhatsApp_Reply: handoff في الحديث وخدمة العملاء"
[9]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L1524-L1549 "SA_WhatsApp_Reply: handoff عند غياب نتائج البحث"
[10]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/tests/test-7.0.0-phase9-log-and-handoff.php#L545-L576 "Phase 9: handoff مرة واحدة ثم الصمت"
[11]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/DiagnosticNetworkRecorder.kt#L101-L191 "DiagnosticNetworkRecorder: outcome وanomaly لنتيجة HTTP"
[12]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/DiagnosticNetworkRecorder.kt#L279-L323 "DiagnosticNetworkRecorder: قراءة empty_reply من trace"
[13]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/network/ResponseOutcomeAnalyzer.kt#L170-L249 "ResponseOutcomeAnalyzer: تحليل جسم HTTP 200 الفارغ"
[14]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/NotificationCoordinator.kt#L737-L752 "NotificationCoordinator: WEBHOOK_NO_REPLY بلا dispatch أو anomaly"
[15]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/core/class-gemini.php#L54-L209 "Core_Gemini::chat: تسلسل المزودين وإيقاف bad_request"
[16]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/core/class-gemini.php#L261-L267 "Core_Gemini: تصنيف HTTP للأخطاء"
[17]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/tests/test-7.0.0-phase11-provider-fallback.php#L149-L182 "Phase 11: fallback عند خطأ شبكة Gateway"
[18]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/core/class-diagnostic-logger.php#L155-L246 "SA_Diagnostic_Logger: التنقيح والتخزين المحدود"
[19]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-conversation-analyzer.php#L287-L346 "Service_Conversation_Analyzer: تجاهل نتيجة LLM غير النصية وfallback المحلي"
[20]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L1651-L1665 "SA_WhatsApp_Reply: sa_internal_temporary_error عند Throwable"
[21]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/network/ai/AIReplyEngine.kt#L257-L358 "AIReplyEngine: مسار fallback المحلي المستقل"
[22]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/DiagnosticModels.kt#L46-L76 "DiagnosticModels: outcomes وcategories وanomalies"
[23]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/ReplyDispatcher.kt#L794-L920 "ReplyDispatcher: Sent بعد قبول الإرسال أو بدء Accessibility"
[24]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/test/java/com/example/DiagnosticSystemSuiteTest.kt#L517-L566 "DiagnosticSystemSuiteTest: رد فارغ وفشل HTTP 200 المنطقي"
[25]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/core/class-gemini.php#L393-L461 "Core_Gemini::chat_gateway: إنشاء الطلب وقراءة خطأ Gateway"
[26]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/smart-advisor-plugin/services/class-whatsapp-reply.php#L144-L160 "SA_WhatsApp_Reply: تجميع trace المحرك في diagnostic_trace"
[27]: https://github.com/skygroupye-png/ARAFAT/blob/023d91c969b86a30c873a96cf7f145e64e4db87b/app/src/main/java/com/example/engine/NotificationCoordinator.kt#L955-L1075 "NotificationCoordinator: تسجيل نتيجة external_reply_dispatch"
