/**
 * Smart Advisor Admin UI Interactions (v7.0.1 - Bilingual AR/EN)
 * Security rule: Never reads or caches stored server secrets; toggle/copy on secret inputs
 * operates strictly on newly typed unsaved administrator input or public non-secret URLs.
 */
(function () {
    'use strict';

    var I18N = window.SA_ADMIN_I18N || {};
    function tr(key, fallback) {
        return (I18N && typeof I18N[key] === 'string' && I18N[key].length > 0) ? I18N[key] : fallback;
    }

    function copyText(text, triggerBtn) {
        if (!text) return;
        var orig = triggerBtn ? triggerBtn.textContent : '';
        var markDone = function () {
            if (!triggerBtn) return;
            triggerBtn.textContent = tr('copied', '✅ تم النسخ');
            setTimeout(function () {
                triggerBtn.textContent = orig;
            }, 1600);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(markDone).catch(function () {
                fallbackCopy(text, markDone);
            });
        } else {
            fallbackCopy(text, markDone);
        }
    }

    function fallbackCopy(text, onSuccess) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            if (document.execCommand('copy') && onSuccess) {
                onSuccess();
            }
        } catch (err) {
            // ignore
        }
        document.body.removeChild(ta);
    }

    // 1. Unified Copy buttons (public values & unsaved input drafts)
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-copy-btn, .sa-copy-draft-btn');
        if (!btn) return;

        var directText = btn.getAttribute('data-copy-text');
        if (directText) {
            copyText(directText, btn);
            return;
        }

        var targetId = btn.getAttribute('data-copy-target') || btn.getAttribute('data-target');
        var el = targetId ? document.getElementById(targetId) : null;
        if (!el) return;

        var val = (el.value !== undefined) ? el.value : el.textContent;
        if (!val) {
            var emptyMsg = btn.getAttribute('data-empty-msg');
            if (emptyMsg) {
                window.alert(emptyMsg);
            }
            return;
        }
        copyText(val, btn);
    });

    // 2. Secret input show/hide (only newly typed text — server never renders secrets)
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-meta-toggle-secret');
        if (!btn) return;
        var targetId = btn.getAttribute('data-target');
        var input = targetId ? document.getElementById(targetId) : null;
        if (!input) return;
        var reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        btn.textContent = reveal ? tr('hide', 'إخفاء') : tr('show', 'إظهار');
        btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
    });

    // 3. Generate strong Verify Token (client CSPRNG, not saved until form submit)
    document.addEventListener('click', function (e) {
        var genBtn = e.target.closest('#sa-meta-generate-verify-token');
        if (!genBtn) return;
        var verifyInput = document.getElementById('sa_meta_verify_token');
        if (!verifyInput) return;
        if (!window.crypto || !window.crypto.getRandomValues) {
            window.alert(tr('crypto_unsupported', 'المتصفح لا يدعم التوليد العشوائي الآمن.'));
            return;
        }
        var bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);
        var token = Array.prototype.map.call(bytes, function (b) {
            return b.toString(16).padStart(2, '0');
        }).join('');
        verifyInput.value = token;
        verifyInput.type = 'text';
        verifyInput.focus();
    });

    // 4. Copy typed Verify Token
    document.addEventListener('click', function (e) {
        var copyVerify = e.target.closest('#sa-meta-copy-verify-token');
        if (!copyVerify) return;
        var verifyInput = document.getElementById('sa_meta_verify_token');
        if (!verifyInput) return;
        if (!verifyInput.value) {
            window.alert(tr('verify_enter_first', 'أدخل أو ولّد الرمز أولاً. الرمز المحفوظ لا يُعرض تلقائياً.'));
            return;
        }
        copyText(verifyInput.value, copyVerify);
    });

    // 5. Change / Clear secret field coordination
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sa-meta-change-secret');
        if (!btn) return;
        var targetId = btn.getAttribute('data-target');
        var inp = targetId ? document.getElementById(targetId) : null;
        if (!inp) return;
        var clr = document.querySelector('.sa-meta-clear-secret[data-target="' + targetId + '"]');
        if (clr) clr.checked = false;
        inp.placeholder = tr('secret_placeholder', 'أدخل القيمة الجديدة ثم اضغط حفظ الإعدادات...');
        inp.focus();
    });

    document.addEventListener('change', function (e) {
        var chk = e.target.closest('.sa-meta-clear-secret');
        if (!chk) return;
        var targetId = chk.getAttribute('data-target');
        var inp = targetId ? document.getElementById(targetId) : null;
        if (inp && chk.checked) {
            inp.value = '';
        }
    });

    // 6. Interactive Meta Connection Test (with double-click lock & structured card)
    var metaBtn = document.getElementById('sa_test_meta_btn');
    var metaRes = document.getElementById('sa_test_meta_result');
    var metaPanel = document.getElementById('sa_test_meta_panel') || document.getElementById('sa-meta-test-section');
    if (metaBtn && metaRes) {
        metaBtn.addEventListener('click', async function () {
            if (metaBtn.disabled) return;
            var nonce = metaBtn.getAttribute('data-nonce') || '';
            var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : metaBtn.getAttribute('data-ajaxurl');
            if (!endpoint) return;

            metaBtn.disabled = true;
            if (metaPanel) {
                metaPanel.classList.remove('is-success', 'is-error');
                metaPanel.classList.add('is-loading');
            }
            metaRes.textContent = tr('meta_testing', '⏳ جارٍ اختبار الاتصال بـ Meta Graph API (قراءة فقط)...');

            try {
                var res = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: new URLSearchParams({ action: 'sa_test_meta_connection', nonce: nonce })
                });
                var json = await res.json();
                var d = (json && json.data) ? json.data : {};

                if (json && json.success) {
                    if (metaPanel) {
                        metaPanel.classList.remove('is-loading', 'is-error');
                        metaPanel.classList.add('is-success');
                    }
                    metaRes.textContent = '✅ ' + (d.message || tr('meta_ok_fallback', 'تم الاتصال بنجاح'));
                } else {
                    if (metaPanel) {
                        metaPanel.classList.remove('is-loading', 'is-success');
                        metaPanel.classList.add('is-error');
                    }
                    metaRes.textContent = '❌ ' + (d.message || tr('meta_err_fallback', 'فشل الاتصال'));
                }

                // Update structured telemetry boxes safely via textContent
                var setTxt = function (id, val) {
                    var node = document.getElementById(id);
                    if (node) node.textContent = val || '—';
                };
                setTxt('sa_meta_kv_http', d.http_status ? ('HTTP ' + d.http_status) : '—');
                setTxt('sa_meta_kv_graph', d.graph_version || '—');
                setTxt('sa_meta_kv_name', d.verified_name || '—');
                setTxt('sa_meta_kv_phone', d.display_phone_number || '—');
                setTxt('sa_meta_kv_quality', d.quality_rating || '—');
                setTxt('sa_meta_kv_time', new Date().toLocaleTimeString(tr('locale', 'ar-EG')));
            } catch (err) {
                if (metaPanel) {
                    metaPanel.classList.remove('is-loading', 'is-success');
                    metaPanel.classList.add('is-error');
                }
                metaRes.textContent = '❌ ' + (err && err.message ? err.message : tr('server_err', 'تعذر الاتصال بالخادم'));
            } finally {
                metaBtn.disabled = false;
            }
        });
    }

    // 7. AI Provider Tests (Smart Advisor Settings)
    document.addEventListener('click', async function (e) {
        var btn = e.target.closest('.sa-test-btn');
        if (!btn || btn.disabled) return;
        var provider = btn.getAttribute('data-provider');
        var nonce = btn.getAttribute('data-nonce') || (window.SA_ADMIN_NONCES && window.SA_ADMIN_NONCES.testProvider) || '';
        var result = document.getElementById('sa-test-' + provider);
        var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : '';
        if (!result || !endpoint) return;

        btn.disabled = true;
        result.textContent = tr('ai_testing', '⏳ جارٍ الاختبار...');
        result.className = 'sa-test-result sa-badge sa-badge--primary';

        try {
            var res = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: new URLSearchParams({ action: 'sa_test_provider', provider: provider, nonce: nonce })
            });
            var data = await res.json();
            if (data && data.success) {
                result.textContent = '✅ ' + (data.data && data.data.message ? data.data.message : tr('ai_ok_fallback', 'يعمل'));
                result.className = 'sa-test-result sa-badge sa-badge--success';
            } else {
                result.textContent = '❌ ' + (data && data.data && data.data.message ? data.data.message : tr('ai_err_fallback', 'خطأ'));
                result.className = 'sa-test-result sa-badge sa-badge--danger';
            }
        } catch (err) {
            result.textContent = '❌ ' + (err && err.message ? err.message : tr('network_err', 'خطأ شبكة'));
            result.className = 'sa-test-result sa-badge sa-badge--danger';
        } finally {
            btn.disabled = false;
        }
    });

    // 8. Chat symbol quick presets
    document.addEventListener('click', function (e) {
        var preset = e.target.closest('.sa-symbol-preset');
        if (!preset) return;
        var symInput = document.getElementById('sa_symbol');
        if (symInput) {
            symInput.value = preset.getAttribute('data-val') || 'دردشة';
            symInput.focus();
        }
    });

    // 9. Customer Service quick-test questions & non-destructive preview
    document.addEventListener('click', function (e) {
        var chip = e.target.closest('.sa-cs-quick-q');
        if (!chip) return;
        var inp = document.getElementById('sa-cs-test-input');
        if (inp) {
            inp.value = chip.getAttribute('data-q') || chip.textContent || '';
            inp.focus();
        }
    });

    var csTestBtn = document.getElementById('sa-cs-test');
    if (csTestBtn) {
        csTestBtn.addEventListener('click', async function () {
            if (csTestBtn.disabled) return;
            var inp = document.getElementById('sa-cs-test-input');
            var status = document.getElementById('sa-cs-test-status');
            var out = document.getElementById('sa-cs-test-output');
            var q = inp ? inp.value.trim() : '';
            if (!q) {
                if (status) status.textContent = tr('cs_empty_q', 'اكتب سؤالاً للاختبار أولاً.');
                return;
            }
            var nonce = csTestBtn.getAttribute('data-nonce') || '';
            var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : '';
            if (!endpoint) return;

            csTestBtn.disabled = true;
            if (status) status.textContent = tr('cs_testing', '⏳ جارٍ الاختبار الداخلي الآمن...');
            if (out) out.style.display = 'none';

            try {
                var r = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: new URLSearchParams({ action: 'sa_test_customer_service', nonce: nonce, message: q })
                });
                var d = await r.json();
                if (!d || !d.success) {
                    throw new Error(d && d.data && d.data.message ? d.data.message : tr('cs_test_failed', 'تعذر الاختبار'));
                }
                if (out) {
                    out.textContent = d.data.reply || '';
                    out.style.display = 'block';
                }
                if (status) {
                    status.textContent = tr('cs_done_prefix', '✅ اكتمل الاختبار (المسار: ') + (d.data.path || 'customer_service') + tr('cs_done_suffix', ').');
                }
            } catch (err) {
                if (status) status.textContent = '❌ ' + (err && err.message ? err.message : tr('cs_test_failed', 'تعذر الاختبار'));
            } finally {
                csTestBtn.disabled = false;
            }
        });
    }

    // 10. Outbox / Inbox Details Drawer (XSS-safe textContent population)
    var modal = document.getElementById('sa-detail-modal');
    function closeDetailModal() {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.addEventListener('click', function (e) {
        var openBtn = e.target.closest('.sa-open-detail-btn');
        if (openBtn && modal) {
            var raw = openBtn.getAttribute('data-detail') || '{}';
            var info = {};
            try { info = JSON.parse(raw); } catch (err) { info = {}; }
            var setField = function (id, val) {
                var el = document.getElementById(id);
                if (el) el.textContent = (val !== undefined && val !== null && val !== '') ? String(val) : '—';
            };
            setField('sa-md-title', info.title || tr('modal_default_title', 'تفاصيل الرسالة'));
            setField('sa-md-id', info.id);
            setField('sa-md-direction', info.direction);
            setField('sa-md-status', info.status);
            setField('sa-md-phone', info.phone);
            setField('sa-md-msg-id', info.message_id);
            setField('sa-md-wamid', info.wamid);
            setField('sa-md-path', info.path);
            setField('sa-md-time', info.created_at);
            setField('sa-md-error', info.error);
            setField('sa-md-body', info.body);

            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            return;
        }

        if (e.target.closest('.sa-modal-close') || e.target === modal) {
            closeDetailModal();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) {
            closeDetailModal();
        }
    });

    // 11. Setup Wizard skip / reopen toggle (session-only UI preference)
    var wizardEl = document.getElementById('sa-setup-wizard');
    var wizardSkip = document.getElementById('sa-wizard-skip-btn');
    var wizardShow = document.getElementById('sa-wizard-show-btn');
    if (wizardEl) {
        try {
            if (window.sessionStorage && sessionStorage.getItem('sa_wizard_hidden') === '1') {
                wizardEl.style.display = 'none';
                if (wizardShow) wizardShow.style.display = 'inline-flex';
            }
        } catch (err) {}
        if (wizardSkip) {
            wizardSkip.addEventListener('click', function () {
                wizardEl.style.display = 'none';
                if (wizardShow) wizardShow.style.display = 'inline-flex';
                try { if (window.sessionStorage) sessionStorage.setItem('sa_wizard_hidden', '1'); } catch (err) {}
            });
        }
        if (wizardShow) {
            wizardShow.addEventListener('click', function () {
                wizardEl.style.display = 'block';
                wizardShow.style.display = 'none';
                try { if (window.sessionStorage) sessionStorage.removeItem('sa_wizard_hidden'); } catch (err) {}
            });
        }
    }

    // 12. Meta Embedded Signup & WhatsApp Business App Coexistence
    var ALLOWED_META_ORIGINS = [
        'https://www.facebook.com',
        'https://web.facebook.com',
        'https://business.facebook.com',
        'https://m.facebook.com'
    ];
    var esState = {
        sdkLoaded: false,
        sdkAppId: '',
        sdkPromise: null,
        sessionInfo: null,
        authCode: '',
        exchanging: false,
        launching: false
    };

    function getEsConfig() {
        var localized = (window.SA_META_EMBEDDED_SIGNUP && typeof window.SA_META_EMBEDDED_SIGNUP === 'object')
            ? window.SA_META_EMBEDDED_SIGNUP
            : {};
        var btn = document.getElementById('sa_launch_whatsapp_signup_btn');
        var appId = String(localized.appId || (btn ? btn.getAttribute('data-app-id') || '' : '')).replace(/[^0-9]/g, '');
        var configId = String(localized.configId || (btn ? btn.getAttribute('data-config-id') || '' : '')).replace(/[^0-9]/g, '');
        var graphVersion = String(localized.graphVersion || (btn ? btn.getAttribute('data-graph-version') || '' : '') || 'v23.0').trim();
        var ajaxUrl = String(localized.ajaxUrl || (btn ? btn.getAttribute('data-ajax-url') || '' : '') || (typeof ajaxurl !== 'undefined' ? ajaxurl : ''));
        var nonce = String(localized.nonce || (btn ? btn.getAttribute('data-nonce') || '' : ''));
        var syncNonce = String(localized.syncNonce || (btn ? btn.getAttribute('data-sync-nonce') || '' : ''));
        var sdkUrl = String(localized.sdkUrl || 'https://connect.facebook.net/en_US/sdk.js');
        return {
            appId: appId,
            configId: configId,
            graphVersion: graphVersion || 'v23.0',
            ajaxUrl: ajaxUrl,
            nonce: nonce,
            syncNonce: syncNonce,
            sdkUrl: sdkUrl
        };
    }

    function setEmbeddedSignupStatus(msg, tone) {
        var box = document.getElementById('sa_embedded_signup_result');
        if (!box) return;
        box.textContent = msg || '';
        box.style.color = tone === 'error'
            ? '#b91c1c'
            : (tone === 'success' ? '#15803d' : '#1d4ed8');
    }

    function maybeCompleteEmbeddedSignup() {
        var esCfg = getEsConfig();
        if (!esCfg || esState.exchanging || !esState.authCode || !esState.sessionInfo) {
            return;
        }
        var info = esState.sessionInfo;
        if (!info.phone_number_id || !info.waba_id) {
            return;
        }
        var endpoint = esCfg.ajaxUrl;
        if (!endpoint) {
            setEmbeddedSignupStatus('❌ ' + tr('server_err', 'تعذر تحديد رابط admin-ajax.php'), 'error');
            return;
        }

        esState.exchanging = true;
        var launchBtn = document.getElementById('sa_launch_whatsapp_signup_btn');
        if (launchBtn) launchBtn.disabled = true;
        setEmbeddedSignupStatus(tr('es_exchanging', '⏳ تم استلام رمز التفويض؛ جارٍ التبادل الآمن على الخادم والتشفير (AES-256-GCM)...'), 'info');

        var body = new URLSearchParams({
            action: 'sa_meta_embedded_signup_exchange',
            nonce: esCfg.nonce || '',
            code: esState.authCode,
            phone_number_id: String(info.phone_number_id),
            waba_id: String(info.waba_id),
            business_id: String(info.business_id || ''),
            finish_event: String(info.finish_event || 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING')
        });

        fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body
        })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (json && json.success) {
                    setEmbeddedSignupStatus(
                        (json.data && json.data.message) ? json.data.message : tr('es_connected_reload', '✅ تم الربط بالتعايش بنجاح!'),
                        'success'
                    );
                    setTimeout(function () {
                        window.location.reload();
                    }, 1300);
                } else {
                    var errMsg = (json && json.data && json.data.message) ? json.data.message : tr('es_exchange_failed', 'فشل إتمام تبادل الرمز أو الربط مع Meta.');
                    setEmbeddedSignupStatus('❌ ' + errMsg, 'error');
                }
            })
            .catch(function (err) {
                setEmbeddedSignupStatus('❌ ' + (err && err.message ? err.message : tr('server_err', 'تعذر الاتصال بالخادم')), 'error');
            })
            .finally(function () {
                esState.exchanging = false;
                esState.authCode = '';
                esState.sessionInfo = null;
                if (launchBtn) launchBtn.disabled = false;
            });
    }

    // Strict origin-validated listener for Meta WA_EMBEDDED_SIGNUP postMessage events (never '*').
    window.addEventListener('message', function (event) {
        if (!event || ALLOWED_META_ORIGINS.indexOf(event.origin) === -1) {
            return;
        }
        var payload = null;
        try {
            payload = (typeof event.data === 'string') ? JSON.parse(event.data) : event.data;
        } catch (err) {
            return;
        }
        if (!payload || payload.type !== 'WA_EMBEDDED_SIGNUP') {
            return;
        }

        if (payload.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || payload.event === 'FINISH') {
            var d = payload.data || {};
            esState.sessionInfo = {
                phone_number_id: String(d.phone_number_id || '').replace(/[^0-9]/g, ''),
                waba_id: String(d.waba_id || '').replace(/[^0-9]/g, ''),
                business_id: String(d.business_id || '').replace(/[^0-9]/g, ''),
                finish_event: String(payload.event)
            };
            maybeCompleteEmbeddedSignup();
        } else if (payload.event === 'CANCEL') {
            esState.authCode = '';
            esState.sessionInfo = null;
            setEmbeddedSignupStatus('⚠️ ' + tr('es_cancelled', 'تم إلغاء عملية الربط من نافذة Meta.'), 'error');
        } else if (payload.event === 'ERROR') {
            esState.authCode = '';
            esState.sessionInfo = null;
            var msg = (payload.data && payload.data.error_message) ? String(payload.data.error_message) : tr('es_exchange_failed', 'حدث خطأ أثناء الربط من Meta.');
            setEmbeddedSignupStatus('❌ ' + msg, 'error');
        }
    });

    function initFacebookSdkInstance(appId, graphVersion) {
        if (!window.FB || typeof window.FB.init !== 'function') {
            return false;
        }
        if (!esState.sdkLoaded || esState.sdkAppId !== String(appId)) {
            window.FB.init({
                appId: String(appId),
                cookie: false,
                status: false,
                autoLogAppEvents: false,
                xfbml: false,
                version: String(graphVersion || 'v23.0')
            });
            esState.sdkLoaded = true;
            esState.sdkAppId = String(appId);
        }
        return true;
    }

    function loadFacebookSdk(appId, graphVersion, sdkUrl) {
        if (window.FB && initFacebookSdkInstance(appId, graphVersion)) {
            return Promise.resolve(window.FB);
        }
        if (esState.sdkPromise) {
            return esState.sdkPromise;
        }
        esState.sdkPromise = new Promise(function (resolve, reject) {
            var settled = false;
            var timer = setTimeout(function () {
                if (settled) return;
                settled = true;
                esState.sdkPromise = null;
                reject(new Error(tr('es_sdk_failed', 'تعذر تحميل Facebook SDK (connect.facebook.net) — تأكد من عدم حجبه عبر مانع الإعلانات أو حماية الخصوصية.')));
            }, 12000);

            function finishOk() {
                if (settled) return;
                clearTimeout(timer);
                try {
                    if (!initFacebookSdkInstance(appId, graphVersion)) {
                        throw new Error('FB.init unavailable');
                    }
                    settled = true;
                    resolve(window.FB);
                } catch (err) {
                    settled = true;
                    esState.sdkPromise = null;
                    reject(err);
                }
            }

            function finishErr() {
                if (settled) return;
                clearTimeout(timer);
                settled = true;
                esState.sdkPromise = null;
                reject(new Error(tr('es_sdk_failed', 'تعذر تحميل Facebook SDK من connect.facebook.net.')));
            }

            if (window.FB) {
                finishOk();
                return;
            }

            var prevAsyncInit = (typeof window.fbAsyncInit === 'function') ? window.fbAsyncInit : null;
            window.fbAsyncInit = function () {
                if (prevAsyncInit) {
                    try { prevAsyncInit(); } catch (e) {}
                }
                finishOk();
            };

            var existingTag = document.getElementById('facebook-jssdk');
            if (existingTag && existingTag.parentNode) {
                existingTag.parentNode.removeChild(existingTag);
            }

            var js = document.createElement('script');
            js.id = 'facebook-jssdk';
            js.async = true;
            js.defer = true;
            js.crossOrigin = 'anonymous';
            js.src = sdkUrl || 'https://connect.facebook.net/en_US/sdk.js';
            js.onload = function () {
                if (window.FB && !settled) {
                    finishOk();
                }
            };
            js.onerror = finishErr;
            (document.head || document.body || document.documentElement).appendChild(js);
        });
        return esState.sdkPromise;
    }

    function openMetaLoginPopup(FB, cfg) {
        if (!FB || typeof FB.login !== 'function') {
            setEmbeddedSignupStatus('❌ ' + tr('es_sdk_failed', 'تعذر تهيئة FB.login من Facebook SDK.'), 'error');
            return;
        }
        setEmbeddedSignupStatus(tr('es_popup_open', '🔐 نافذة Meta مفتوحة — أكمل خطوات ربط WhatsApp Business App...'), 'info');
        try {
            FB.login(
                function (response) {
                    if (response && response.authResponse && response.authResponse.code) {
                        esState.authCode = String(response.authResponse.code);
                        maybeCompleteEmbeddedSignup();
                    } else {
                        setEmbeddedSignupStatus('⚠️ ' + tr('es_cancelled', 'تم إلغاء عملية الربط من نافذة Meta أو حجب المتصفح النافذة المنبثقة (اسمح بالنوافذ المنبثقة لهذا الموقع وأعد المحاولة).'), 'error');
                    }
                },
                {
                    config_id: String(cfg.configId),
                    response_type: 'code',
                    override_default_response_type: true,
                    extras: {
                        setup: {},
                        featureType: 'whatsapp_business_app_onboarding',
                        sessionInfoVersion: '3'
                    }
                }
            );
        } catch (err) {
            setEmbeddedSignupStatus('❌ ' + (err && err.message ? err.message : tr('es_sdk_failed', 'تعذر فتح نافذة Meta.')), 'error');
        }
    }

    function launchWhatsAppSignup() {
        if (esState.launching) {
            return;
        }
        var btn = document.getElementById('sa_launch_whatsapp_signup_btn');
        if (btn && btn.disabled) {
            return;
        }

        if (window.location && window.location.protocol !== 'https:' &&
            window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
            setEmbeddedSignupStatus('⚠️ ' + tr('es_https_required', 'يتطلب Meta Facebook SDK فتح لوحة التحكم عبر رابط HTTPS لتشغيل نافذة الربط.'), 'error');
            return;
        }

        var esCfg = getEsConfig();
        if (!esCfg.appId || !esCfg.configId) {
            setEmbeddedSignupStatus('⚠️ ' + tr('es_missing_cfg', 'يرجى حفظ Meta App ID وEmbedded Signup Config ID قبل بدء الربط.'), 'error');
            return;
        }

        var appInp = document.getElementById('sa_meta_app_id');
        var cfgInp = document.getElementById('sa_meta_config_id');
        if ((appInp && appInp.value.trim() && appInp.value.replace(/[^0-9]/g, '') !== esCfg.appId) ||
            (cfgInp && cfgInp.value.trim() && cfgInp.value.replace(/[^0-9]/g, '') !== esCfg.configId)) {
            setEmbeddedSignupStatus('⚠️ ' + tr('es_save_first', 'لقد عدّلت Meta App ID أو Config ID — اضغط «حفظ إعدادات الواتساب» بالأسفل أولاً ثم اضغط زر الربط.'), 'error');
            return;
        }

        esState.authCode = '';
        esState.sessionInfo = null;

        // If Facebook SDK is already loaded, invoke FB.login synchronously inside the click gesture so popups are never blocked.
        if (window.FB && initFacebookSdkInstance(esCfg.appId, esCfg.graphVersion)) {
            openMetaLoginPopup(window.FB, esCfg);
            return;
        }

        esState.launching = true;
        setEmbeddedSignupStatus(tr('es_loading_sdk', '⏳ جارٍ تحميل Meta Facebook SDK الآمن...'), 'info');

        loadFacebookSdk(esCfg.appId, esCfg.graphVersion, esCfg.sdkUrl)
            .then(function (FB) {
                esState.launching = false;
                openMetaLoginPopup(FB, esCfg);
            })
            .catch(function (err) {
                esState.launching = false;
                setEmbeddedSignupStatus('❌ ' + (err && err.message ? err.message : tr('es_sdk_failed', 'تعذر تحميل Facebook SDK.')), 'error');
            });
    }

    // Expose globally and preload SDK silently on the WhatsApp settings page so clicks invoke FB.login synchronously.
    window.launchWhatsAppSignup = launchWhatsAppSignup;

    (function preloadMetaSdkIfConfigured() {
        var signupBtn = document.getElementById('sa_launch_whatsapp_signup_btn');
        if (!signupBtn || signupBtn.disabled) return;
        var cfg = getEsConfig();
        if (!cfg.appId || !cfg.configId) return;
        if (window.location && window.location.protocol !== 'https:' &&
            window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
            return;
        }
        setTimeout(function () {
            loadFacebookSdk(cfg.appId, cfg.graphVersion, cfg.sdkUrl).catch(function () {});
        }, 50);
    })();

    document.addEventListener('click', function (e) {
        var syncBtn = e.target.closest('.sa-coexistence-sync-btn');
        if (!syncBtn) return;
        var esCfg = getEsConfig();
        if (!esCfg || syncBtn.disabled) return;

        var syncType = syncBtn.getAttribute('data-sync-type') || 'history';
        var endpoint = esCfg.ajaxUrl || (typeof ajaxurl !== 'undefined' ? ajaxurl : '');
        if (!endpoint) return;

        syncBtn.disabled = true;
        setEmbeddedSignupStatus(tr('es_syncing', '⏳ جارٍ إرسال طلب المزامنة إلى Meta...'), 'info');

        fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({
                action: 'sa_meta_coexistence_sync',
                nonce: esCfg.syncNonce || '',
                sync_type: syncType
            })
        })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (json && json.success) {
                    setEmbeddedSignupStatus('✅ ' + ((json.data && json.data.message) ? json.data.message : tr('meta_ok_fallback', 'تم الإرسال')), 'success');
                } else {
                    setEmbeddedSignupStatus('❌ ' + ((json && json.data && json.data.message) ? json.data.message : tr('es_exchange_failed', 'تعذر المزامنة')), 'error');
                }
            })
            .catch(function (err) {
                setEmbeddedSignupStatus('❌ ' + (err && err.message ? err.message : tr('server_err', 'تعذر الاتصال بالخادم')), 'error');
            })
            .finally(function () {
                syncBtn.disabled = false;
            });
    });

    // 13. Custom Instructions Modal (Customer Service AI)
    var ciModal = document.getElementById('sa-ci-modal');
    if (ciModal) {
        var ciOpenBtn = document.getElementById('sa-ci-open-btn');
        var ciTextarea = document.getElementById('sa-ci-textarea');
        var ciHidden = document.getElementById('sa-cs-custom-instructions-hidden');
        var ciPreview = document.getElementById('sa-ci-preview');
        var ciCountBadge = document.getElementById('sa-ci-count-badge');
        var ciCharCount = document.getElementById('sa-ci-char-count');
        var ciStatus = document.getElementById('sa-ci-status');
        var ciResetBtn = document.getElementById('sa-ci-reset-btn');
        var ciSaveBtn = document.getElementById('sa-ci-save-btn');
        var ciLoadBtn = document.getElementById('sa-ci-load-file-btn');
        var ciFileInput = document.getElementById('sa-ci-file-input');
        var ciMaxLen = ciTextarea ? (parseInt(ciTextarea.getAttribute('maxlength') || '4000', 10) || 4000) : 4000;
        var ciSavedValue = ciHidden ? ciHidden.value : (ciTextarea ? ciTextarea.value : '');
        var ciSaving = false;

        function setCiStatus(msg, tone) {
            if (!ciStatus) return;
            ciStatus.textContent = msg || '';
            ciStatus.style.color = tone === 'error'
                ? '#b91c1c'
                : (tone === 'success' ? '#15803d' : '#475569');
        }

        function updateCiCounters() {
            if (!ciTextarea) return;
            var val = ciTextarea.value || '';
            if (ciCharCount) {
                ciCharCount.textContent = String(val.length) + ' / ' + String(ciMaxLen);
            }
            if (ciSaveBtn) {
                ciSaveBtn.disabled = ciSaving || (val === ciSavedValue);
            }
        }

        function syncSavedUi(newVal) {
            ciSavedValue = newVal;
            if (ciHidden) ciHidden.value = newVal;
            if (ciTextarea) ciTextarea.value = newVal;
            if (ciPreview) {
                var emptyTxt = ciSaveBtn ? (ciSaveBtn.getAttribute('data-empty-preview') || '') : '';
                ciPreview.textContent = newVal.trim().length > 0 ? newVal : emptyTxt;
            }
            if (ciCountBadge) {
                ciCountBadge.textContent = String(newVal.length) + ' / ' + String(ciMaxLen);
            }
            updateCiCounters();
        }

        function openCiModal() {
            if (ciTextarea) {
                ciTextarea.value = ciSavedValue;
            }
            setCiStatus('', 'info');
            updateCiCounters();
            ciModal.classList.add('is-open');
            ciModal.setAttribute('aria-hidden', 'false');
            if (ciTextarea) {
                setTimeout(function () { ciTextarea.focus(); }, 30);
            }
        }

        function closeCiModal() {
            if (ciSaving) return;
            if (ciTextarea) {
                ciTextarea.value = ciSavedValue;
            }
            setCiStatus('', 'info');
            updateCiCounters();
            ciModal.classList.remove('is-open');
            ciModal.setAttribute('aria-hidden', 'true');
        }

        if (ciOpenBtn) {
            ciOpenBtn.addEventListener('click', openCiModal);
        }

        ciModal.addEventListener('click', function (e) {
            if (e.target === ciModal || e.target.closest('.sa-ci-close')) {
                closeCiModal();
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && ciModal.classList.contains('is-open')) {
                closeCiModal();
            }
        });

        if (ciTextarea) {
            ciTextarea.addEventListener('input', function () {
                setCiStatus('', 'info');
                updateCiCounters();
            });
        }

        if (ciResetBtn && ciTextarea) {
            ciResetBtn.addEventListener('click', function () {
                var defVal = ciResetBtn.getAttribute('data-default') || '';
                ciTextarea.value = defVal;
                setCiStatus(tr('ci_reset_applied', 'تمت استعادة القالب الافتراضي. اضغط «حفظ التغييرات» لتأكيد الحفظ.'), 'info');
                updateCiCounters();
                ciTextarea.focus();
            });
        }

        if (ciLoadBtn && ciFileInput && ciTextarea) {
            ciLoadBtn.addEventListener('click', function () {
                ciFileInput.value = '';
                ciFileInput.click();
            });

            ciFileInput.addEventListener('change', function () {
                var file = ciFileInput.files && ciFileInput.files[0];
                if (!file) return;
                var nameLower = String(file.name || '').toLowerCase();
                var isTextType = (file.type && file.type.indexOf('text/') === 0) || /\.(txt|md)$/.test(nameLower);
                if (!isTextType) {
                    setCiStatus('⚠️ ' + tr('ci_file_invalid_type', 'يرجى اختيار ملف نصي فقط (.txt أو .md).'), 'error');
                    return;
                }
                if (file.size > 65536) {
                    setCiStatus('⚠️ ' + tr('ci_file_too_large', 'حجم الملف كبير جداً (الحد الأقصى 64 كيلوبايت).'), 'error');
                    return;
                }
                var reader = new FileReader();
                reader.onload = function () {
                    var content = String(reader.result || '').replace(/\r\n?/g, '\n').trim();
                    var wasTruncated = content.length > ciMaxLen;
                    if (wasTruncated) {
                        content = content.slice(0, ciMaxLen);
                    }
                    ciTextarea.value = content;
                    updateCiCounters();
                    setCiStatus(
                        wasTruncated
                            ? '⚠️ ' + tr('ci_file_truncated', 'تم اقتطاع النص عند الحد الأقصى المسموح (4000 حرف). راجعه ثم احفظ.')
                            : '✅ ' + tr('ci_file_loaded', 'تم تحميل محتوى الملف. راجعه ثم اضغط «حفظ التغييرات».'),
                        wasTruncated ? 'error' : 'success'
                    );
                    ciTextarea.focus();
                };
                reader.onerror = function () {
                    setCiStatus('❌ ' + tr('ci_save_failed', 'تعذر قراءة الملف المحدد.'), 'error');
                };
                reader.readAsText(file, 'UTF-8');
            });
        }

        if (ciSaveBtn && ciTextarea) {
            ciSaveBtn.addEventListener('click', async function () {
                if (ciSaving || ciSaveBtn.disabled) return;
                var endpoint = (typeof ajaxurl !== 'undefined') ? ajaxurl : '';
                var nonce = ciSaveBtn.getAttribute('data-nonce') || '';
                if (!endpoint || !nonce) return;

                ciSaving = true;
                updateCiCounters();
                setCiStatus(tr('ci_saving', '⏳ جارٍ حفظ التعليمات المخصصة...'), 'info');

                try {
                    var res = await fetch(endpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: new URLSearchParams({
                            action: 'sa_save_custom_instructions',
                            nonce: nonce,
                            custom_instructions: ciTextarea.value
                        })
                    });
                    var json = await res.json();
                    if (!json || !json.success) {
                        throw new Error((json && json.data && json.data.message) ? json.data.message : tr('ci_save_failed', 'تعذر حفظ التعليمات المخصصة.'));
                    }
                    var persistedText = (json.data && typeof json.data.custom_instructions === 'string')
                        ? json.data.custom_instructions
                        : ciTextarea.value;
                    syncSavedUi(persistedText);
                    setCiStatus((json.data && json.data.message) ? json.data.message : tr('ci_saved', '✅ تم حفظ التعليمات المخصصة وتطبيقها على المساعد.'), 'success');
                    setTimeout(function () {
                        if (!ciSaving) {
                            closeCiModal();
                        }
                    }, 700);
                } catch (err) {
                    setCiStatus('❌ ' + (err && err.message ? err.message : tr('ci_save_failed', 'تعذر حفظ التعليمات المخصصة.')), 'error');
                } finally {
                    ciSaving = false;
                    updateCiCounters();
                }
            });
        }
    }

    // -------------------------------------------------------------------------
    // AutoMate Rule Editor (Edit Existing Rule / Reset Form)
    // -------------------------------------------------------------------------
    var ruleForm = document.getElementById('sa_automate_rule_form');
    if (ruleForm) {
        var ridInput = document.getElementById('sa_rule_remote_id');
        var kwInput = document.getElementById('sa_rule_keyword');
        var mtSelect = document.getElementById('sa_rule_match_type');
        var replyInput = document.getElementById('sa_rule_reply_text');
        var prioInput = document.getElementById('sa_rule_priority');
        var enabledCheck = document.getElementById('sa_rule_is_enabled');
        var cancelEditBtn = document.getElementById('sa_rule_cancel_edit_btn');
        var formTitle = document.getElementById('sa_rule_form_title');
        var defaultTitle = formTitle ? formTitle.textContent : '';

        document.querySelectorAll('.sa-edit-rule-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var raw = btn.getAttribute('data-rule') || '{}';
                var rule;
                try { rule = JSON.parse(raw); } catch (e) { rule = {}; }
                if (ridInput) ridInput.value = rule.remote_id || '';
                if (kwInput) kwInput.value = rule.keyword || '';
                if (mtSelect && rule.match_type) mtSelect.value = rule.match_type;
                if (replyInput) replyInput.value = rule.reply_text || '';
                if (prioInput) prioInput.value = String(typeof rule.priority === 'number' ? rule.priority : 0);
                if (enabledCheck) enabledCheck.checked = rule.is_enabled !== false;
                if (cancelEditBtn) cancelEditBtn.style.display = 'inline-flex';
                if (formTitle) formTitle.textContent = '✏️ ' + tr('rule_edit_heading', 'تعديل قاعدة رد تلقائي');
                var card = document.getElementById('sa_rule_editor_card') || ruleForm;
                card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                if (kwInput) kwInput.focus();
            });
        });

        if (cancelEditBtn) {
            cancelEditBtn.addEventListener('click', function () {
                ruleForm.reset();
                if (ridInput) ridInput.value = '';
                if (enabledCheck) enabledCheck.checked = true;
                if (prioInput) prioInput.value = '0';
                cancelEditBtn.style.display = 'none';
                if (formTitle && defaultTitle) formTitle.textContent = defaultTitle;
            });
        }
    }
})();


