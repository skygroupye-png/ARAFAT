(function () {
    'use strict';

    var cfg = window.SA_QTM_CONFIG || {};
    var restRoot = String(cfg.restRoot || '/wp-json/smart-advisor/v1/');
    var nonce = String(cfg.nonce || '');

    var state = {
        templates: [],
        wcCategories: [],
        wcAttributes: [],
        selectedId: 0,
        questions: [],
        simSessionId: 'sim_' + Date.now(),
        simHistory: [],
        simAnswers: {},
        genDraft: null
    };

    function $(sel, root) {
        return (root || document).querySelector(sel);
    }

    function $$(sel, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(sel));
    }

    function esc(val) {
        return String(val == null ? '' : val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showNotice(msg, isError) {
        var box = $('#sa-qtm-notice');
        if (!box) return;
        box.textContent = String(msg || '');
        box.className = 'sa-qtm-notice ' + (isError ? 'is-error' : 'is-success');
        box.hidden = !msg;
    }

    function api(path, options) {
        var opts = options || {};
        var headers = Object.assign({
            'Content-Type': 'application/json',
            'X-WP-Nonce': nonce
        }, opts.headers || {});

        return fetch(restRoot + path.replace(/^\/+/, ''), Object.assign({}, opts, {
            headers: headers,
            credentials: 'same-origin'
        })).then(function (res) {
            return res.json().catch(function () {
                return {};
            }).then(function (data) {
                if (!res.ok) {
                    var err = new Error((data && data.message) || ('HTTP ' + res.status));
                    err.status = res.status;
                    err.data = data && data.data ? data.data : data;
                    throw err;
                }
                return data;
            });
        });
    }

    function switchTab(tabName) {
        $$('.sa-qtm-tabs .nav-tab').forEach(function (el) {
            el.classList.toggle('nav-tab-active', el.getAttribute('data-tab') === tabName);
        });
        $$('.sa-qtm-panel').forEach(function (panel) {
            panel.classList.toggle('is-active', panel.getAttribute('data-panel') === tabName);
        });
    }

    function renderStats(stats) {
        if (!stats) return;
        var map = {
            total_templates: stats.total_templates,
            active_templates: stats.active_templates,
            disabled_templates: stats.disabled_templates,
            total_questions: stats.total_questions,
            conditional_questions: stats.conditional_questions,
            pending_suggestions: stats.pending_suggestions,
            templates_need_review: stats.templates_need_review,
            wc_sync: stats.woocommerce_sync
                ? (stats.woocommerce_sync.valid + ' سليم / ' + (stats.woocommerce_sync.missing + stats.woocommerce_sync.changed) + ' تنبيه')
                : '-'
        };
        Object.keys(map).forEach(function (k) {
            var el = $('#sa-qtm-stats-grid [data-stat="' + k + '"]');
            if (el) el.textContent = String(map[k] != null ? map[k] : '-');
        });
    }

    function renderOverviewTable() {
        var tbody = $('#sa-qtm-overview-table tbody');
        if (!tbody) return;
        if (!state.templates.length) {
            tbody.innerHTML = '<tr><td colspan="8">لا توجد قوالب محفوظة حالياً.</td></tr>';
            return;
        }
        tbody.innerHTML = state.templates.map(function (t, idx) {
            var data = t.decoded_data || {};
            var kws = (data.keywords || []).slice(0, 6).join('، ');
            var qCount = (data.critical_questions || []).length;
            var bindings = t.bindings || [];
            var issues = bindings.filter(function (b) { return b.sync_status !== 'valid'; }).length;
            var wcBadge = issues > 0
                ? '<span class="sa-qtm-badge is-warn">يحتاج مراجعة (' + issues + ')</span>'
                : '<span class="sa-qtm-badge is-ok">متطابق</span>';
            var statusLabel = t.status === 'active'
                ? '<span class="sa-qtm-badge is-ok">مفعّل</span>'
                : (t.status === 'draft' ? '<span class="sa-qtm-badge is-warn">مسودة</span>' : '<span class="sa-qtm-badge is-err">معطّل</span>');

            return '<tr data-id="' + esc(t.id) + '">' +
                '<td><strong>' + esc(t.priority) + '</strong> ' +
                '<button type="button" class="button button-small sa-qtm-move-up" ' + (idx === 0 ? 'disabled' : '') + ' title="أعلى">↑</button> ' +
                '<button type="button" class="button button-small sa-qtm-move-down" ' + (idx === state.templates.length - 1 ? 'disabled' : '') + ' title="أسفل">↓</button></td>' +
                '<td><strong>' + esc(t.name) + '</strong><br><code>' + esc(t.template_key) + '</code></td>' +
                '<td>' + esc(kws) + '</td>' +
                '<td>' + esc(qCount) + '</td>' +
                '<td>' + wcBadge + '</td>' +
                '<td>v' + esc(t.current_version) + '</td>' +
                '<td>' + statusLabel + '</td>' +
                '<td>' +
                '<button type="button" class="button button-small sa-qtm-edit-tpl">تحرير</button> ' +
                '<button type="button" class="button button-small sa-qtm-toggle-tpl">' + (t.status === 'active' ? 'تعطيل' : 'تفعيل') + '</button>' +
                '</td></tr>';
        }).join('');
    }

    function renderSidebarList() {
        var list = $('#sa-qtm-tpl-list');
        if (list) {
            list.innerHTML = state.templates.map(function (t) {
                var selected = Number(t.id) === Number(state.selectedId) ? 'is-selected' : '';
                return '<li><button type="button" class="' + selected + '" data-id="' + esc(t.id) + '">' +
                    '<span>' + esc(t.name) + '</span>' +
                    '<small>v' + esc(t.current_version) + '</small>' +
                    '</button></li>';
            }).join('');
        }

        var genSelect = $('#sa-qtm-gen-target-id');
        if (genSelect) {
            var currentVal = genSelect.value;
            genSelect.innerHTML = '<option value="">-- اختر قالباً --</option>' +
                state.templates.map(function (t) {
                    return '<option value="' + esc(t.id) + '">' + esc(t.name) + ' (' + esc(t.template_key) + ')</option>';
                }).join('');
            if (currentVal) genSelect.value = currentVal;
        }
    }

    function renderCategorySelects() {
        var optsHtml = state.wcCategories.map(function (c) {
            var prefix = c.level ? new Array(c.level + 1).join('— ') : '';
            return '<option value="' + esc(c.id) + '">' + esc(prefix + c.name + ' (#' + c.id + ', ' + (c.count || 0) + ')') + '</option>';
        }).join('');

        var tplCat = $('#sa-qtm-tpl-categories');
        var genCat = $('#sa-qtm-gen-categories');
        if (tplCat) tplCat.innerHTML = optsHtml;
        if (genCat) genCat.innerHTML = optsHtml;
    }

    function selectCategoryIds(selectEl, ids) {
        if (!selectEl) return;
        var set = {};
        (ids || []).forEach(function (id) { set[String(id)] = true; });
        Array.prototype.slice.call(selectEl.options).forEach(function (opt) {
            opt.selected = !!set[String(opt.value)];
        });
    }

    function getSelectedCategoryIds(selectEl) {
        if (!selectEl) return [];
        return Array.prototype.slice.call(selectEl.selectedOptions).map(function (o) {
            return parseInt(o.value, 10);
        }).filter(function (n) { return n > 0; });
    }

    function formatOptionsForTextarea(options) {
        return (options || []).map(function (o) {
            if (o && typeof o === 'object') {
                return o.value === o.label ? o.label : (o.value + '|' + o.label);
            }
            return String(o || '');
        }).join('\n');
    }

    function parseOptionsFromTextarea(text) {
        return String(text || '').split(/\r?\n/).map(function (line) {
            return line.trim();
        }).filter(Boolean).map(function (line) {
            var idx = line.indexOf('|');
            if (idx > 0) {
                return {
                    value: line.slice(0, idx).trim(),
                    label: line.slice(idx + 1).trim() || line.slice(0, idx).trim()
                };
            }
            return line;
        });
    }

    function renderQuestionsEditor() {
        var container = $('#sa-qtm-questions-list');
        if (!container) return;
        if (!state.questions.length) {
            container.innerHTML = '<p class="description">لا توجد أسئلة بعد. اضغط "+ إضافة سؤال" لإضافة أول سؤال.</p>';
            return;
        }
        var types = ['text', 'single_select', 'multi_select', 'number', 'price_range', 'yes_no', 'diplomatic_budget'];
        container.innerHTML = state.questions.map(function (q, idx) {
            var dep = q.depends_on || {};
            var val = q.validation || {};
            return '<div class="sa-qtm-q-card" data-q-index="' + idx + '">' +
                '<div class="sa-qtm-q-head">' +
                '<strong>سؤال #' + (idx + 1) + ': <code>' + esc(q.key || 'new_question') + '</code></strong>' +
                '<div class="sa-qtm-q-actions">' +
                '<button type="button" class="button button-small sa-qtm-q-up" ' + (idx === 0 ? 'disabled' : '') + '>↑</button>' +
                '<button type="button" class="button button-small sa-qtm-q-down" ' + (idx === state.questions.length - 1 ? 'disabled' : '') + '>↓</button>' +
                '<button type="button" class="button button-small button-link-delete sa-qtm-q-remove">حذف</button>' +
                '</div></div>' +
                '<div class="sa-qtm-grid-2">' +
                '<label>مفتاح السؤال (key)<input type="text" class="sa-q-key" dir="ltr" value="' + esc(q.key || '') + '"></label>' +
                '<label>نوع السؤال (type)<select class="sa-q-type">' +
                types.map(function (tp) {
                    return '<option value="' + tp + '"' + (q.type === tp ? ' selected' : '') + '>' + tp + '</option>';
                }).join('') +
                '</select></label>' +
                '</div>' +
                '<label>نص السؤال<input type="text" class="sa-q-ask" value="' + esc(q.ask || '') + '"></label>' +
                '<div class="sa-qtm-grid-2">' +
                '<label>الخيارات (سطر لكل خيار، اختياري value|label)<textarea class="sa-q-options" rows="3">' + esc(formatOptionsForTextarea(q.options)) + '</textarea></label>' +
                '<div>' +
                '<label>مفتاح الاعتماد الشرطي (depends_on.key)<input type="text" class="sa-q-dep-key" dir="ltr" value="' + esc(dep.key || '') + '"></label>' +
                '<label>قيم التفعيل الشرطي (مفصولة بفاصلة)<input type="text" class="sa-q-dep-values" value="' + esc((dep.values || []).join(', ')) + '"></label>' +
                '</div></div>' +
                '<div class="sa-qtm-grid-2">' +
                '<label>ربط سمة WooCommerce (filter_by)<input type="text" class="sa-q-filterby" dir="ltr" placeholder="pa_size" value="' + esc(q.filter_by || '') + '"></label>' +
                '<label>مرادفات السمة (attribute_aliases، مفصولة بفاصلة)<input type="text" class="sa-q-aliases" value="' + esc((q.attribute_aliases || []).join(', ')) + '"></label>' +
                '</div>' +
                '<div class="sa-qtm-grid-2">' +
                '<label>الحد الأدنى/الأقصى (min, max) أو نمط Regex<input type="text" class="sa-q-pattern" dir="ltr" placeholder="اختياري pattern" value="' + esc(val.pattern || '') + '"></label>' +
                '<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center">' +
                '<label class="sa-qtm-checkbox"><input type="checkbox" class="sa-q-enabled" ' + (q.enabled !== false ? 'checked' : '') + '> مفعّل</label>' +
                '<label class="sa-qtm-checkbox"><input type="checkbox" class="sa-q-required" ' + (q.required !== false ? 'checked' : '') + '> إلزامي</label>' +
                '<label class="sa-qtm-checkbox"><input type="checkbox" class="sa-q-search" ' + (q.affects_search !== false ? 'checked' : '') + '> يؤثر على البحث</label>' +
                '<label class="sa-qtm-checkbox"><input type="checkbox" class="sa-q-rec" ' + (q.affects_recommendation !== false ? 'checked' : '') + '> يؤثر على التوصية</label>' +
                '</div></div></div>';
        }).join('');
    }

    function collectQuestionsFromDom() {
        return $$('#sa-qtm-questions-list .sa-qtm-q-card').map(function (card, idx) {
            var depKey = $('.sa-q-dep-key', card).value.trim();
            var depVals = $('.sa-q-dep-values', card).value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
            var aliases = $('.sa-q-aliases', card).value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
            var pattern = $('.sa-q-pattern', card).value.trim();
            var obj = {
                key: $('.sa-q-key', card).value.trim(),
                ask: $('.sa-q-ask', card).value.trim(),
                type: $('.sa-q-type', card).value,
                options: parseOptionsFromTextarea($('.sa-q-options', card).value),
                order: (idx + 1) * 10,
                enabled: $('.sa-q-enabled', card).checked,
                required: $('.sa-q-required', card).checked,
                affects_search: $('.sa-q-search', card).checked,
                affects_recommendation: $('.sa-q-rec', card).checked,
                filter_by: $('.sa-q-filterby', card).value.trim(),
                attribute_aliases: aliases
            };
            if (depKey) {
                obj.depends_on = { key: depKey, operator: 'in', values: depVals };
            }
            if (pattern) {
                obj.validation = { pattern: pattern };
            }
            return obj;
        });
    }

    function collectEditorPayload() {
        state.questions = collectQuestionsFromDom();
        var kws = $('#sa-qtm-tpl-keywords').value.split(/[,،]/).map(function (s) { return s.trim(); }).filter(Boolean);
        var sw = $('#sa-qtm-tpl-stopwhen').value.split(/[,،]/).map(function (s) { return s.trim(); }).filter(Boolean);
        return {
            id: parseInt($('#sa-qtm-tpl-id').value || '0', 10),
            current_version: parseInt($('#sa-qtm-tpl-version').value || '1', 10),
            template_key: $('#sa-qtm-tpl-key').value.trim(),
            name: $('#sa-qtm-tpl-name').value.trim(),
            description: $('#sa-qtm-tpl-desc').value.trim(),
            status: $('#sa-qtm-tpl-status').value,
            priority: parseInt($('#sa-qtm-tpl-priority').value || '100', 10),
            change_summary: $('#sa-qtm-change-summary').value.trim(),
            template_data: {
                template_key: $('#sa-qtm-tpl-key').value.trim(),
                keywords: kws,
                multi_category: $('#sa-qtm-tpl-multicat').checked,
                category_ids: getSelectedCategoryIds($('#sa-qtm-tpl-categories')),
                max_questions: parseInt($('#sa-qtm-tpl-maxq').value || '3', 10),
                stop_when: sw,
                critical_questions: state.questions
            }
        };
    }

    function loadTemplateIntoEditor(tpl) {
        if (!tpl) return;
        state.selectedId = Number(tpl.id || 0);
        var data = tpl.decoded_data || {};
        $('#sa-qtm-tpl-id').value = String(tpl.id || '');
        $('#sa-qtm-tpl-version').value = String(tpl.current_version || 1);
        $('#sa-qtm-editor-title').textContent = 'تحرير: ' + (tpl.name || tpl.template_key || 'قالب جديد');
        $('#sa-qtm-version-badge').textContent = 'v' + String(tpl.current_version || 1);
        $('#sa-qtm-tpl-key').value = tpl.template_key || '';
        $('#sa-qtm-tpl-key').disabled = !!tpl.id;
        $('#sa-qtm-tpl-name').value = tpl.name || '';
        $('#sa-qtm-tpl-status').value = tpl.status || 'active';
        $('#sa-qtm-tpl-priority').value = String(tpl.priority || 100);
        $('#sa-qtm-tpl-maxq').value = String(data.max_questions || 3);
        $('#sa-qtm-tpl-stopwhen').value = (data.stop_when || []).join(', ');
        $('#sa-qtm-tpl-desc').value = tpl.description || '';
        $('#sa-qtm-tpl-keywords').value = (data.keywords || []).join('، ');
        $('#sa-qtm-tpl-multicat').checked = !!data.multi_category;
        selectCategoryIds($('#sa-qtm-tpl-categories'), data.category_ids || []);
        $('#sa-qtm-change-summary').value = '';
        $('#sa-qtm-conflict-box').hidden = true;

        state.questions = JSON.parse(JSON.stringify(data.critical_questions || []));
        renderQuestionsEditor();
        renderSidebarList();
        if (tpl.id) {
            loadVersions(tpl.id);
        } else {
            $('#sa-qtm-versions-list').innerHTML = '';
        }
    }

    function loadVersions(templateId) {
        api('admin/templates/' + templateId + '/versions').then(function (res) {
            var box = $('#sa-qtm-versions-list');
            var list = res.versions || [];
            if (!list.length) {
                box.innerHTML = '<p class="description">لا يوجد سجل إصدارات.</p>';
                return;
            }
            box.innerHTML = list.map(function (v) {
                return '<div class="sa-qtm-version-item">' +
                    '<div><strong>v' + esc(v.version_number) + '</strong> (' + esc(v.change_source) + ') — ' +
                    esc(v.change_summary || 'تحديث') + ' <small>' + esc(v.created_at) + '</small></div>' +
                    '<button type="button" class="button button-small sa-qtm-restore-ver" data-ver="' + esc(v.version_number) + '">استعادة هذا الإصدار</button>' +
                    '</div>';
            }).join('');
        }).catch(function () {});
    }

    function renderSuggestions(items) {
        var tbody = $('#sa-qtm-suggestions-table tbody');
        if (!tbody) return;
        if (!items || !items.length) {
            tbody.innerHTML = '<tr><td colspan="6">لا توجد اقتراحات مكتشفة حتى الآن.</td></tr>';
            return;
        }
        var tplOpts = '<option value="0">-- القالب الافتراضي --</option>' +
            state.templates.map(function (t) {
                return '<option value="' + esc(t.id) + '">' + esc(t.name) + '</option>';
            }).join('');

        tbody.innerHTML = items.map(function (s) {
            var qd = s.question_data || {};
            var isDone = s.status !== 'pending' && s.status !== 'approved';
            return '<tr data-sid="' + esc(s.id) + '">' +
                '<td><code>' + esc(s.intent_key) + '</code></td>' +
                '<td><strong>' + esc(qd.ask || '') + '</strong><br><small>' + esc((qd.options || []).join('، ')) + '</small></td>' +
                '<td><select class="sa-qtm-sug-tpl">' + tplOpts + '</select></td>' +
                '<td>' + esc(s.unique_conversations) + ' محادثة / ' + esc(s.occurrence_count) + ' مرة</td>' +
                '<td><span class="sa-qtm-badge">' + esc(s.status) + '</span></td>' +
                '<td>' + (isDone ? 'تمت المراجعة' :
                    '<button type="button" class="button button-small sa-qtm-sug-approve">موافقة</button> ' +
                    '<button type="button" class="button button-small button-primary sa-qtm-sug-apply">تطبيق على القالب</button> ' +
                    '<button type="button" class="button button-small button-link-delete sa-qtm-sug-reject">رفض</button>'
                ) + '</td></tr>';
        }).join('');

        items.forEach(function (s) {
            var row = $('#sa-qtm-suggestions-table tr[data-sid="' + s.id + '"]');
            var sel = row && $('.sa-qtm-sug-tpl', row);
            if (sel && s.template_id) sel.value = String(s.template_id);
        });
    }

    function loadAll() {
        return Promise.all([
            api('admin/templates'),
            api('admin/woocommerce/categories').catch(function () { return { categories: [] }; }),
            api('admin/suggestions').catch(function () { return { suggestions: [] }; }),
            api('admin/templates/settings').catch(function () { return { settings: cfg.settings || {} }; })
        ]).then(function (results) {
            var tplRes = results[0];
            state.templates = tplRes.templates || [];
            state.wcCategories = (results[1] && results[1].categories) || [];
            renderStats(tplRes.stats);
            renderOverviewTable();
            renderCategorySelects();
            renderSidebarList();
            renderSuggestions((results[2] && results[2].suggestions) || []);

            var st = (results[3] && results[3].settings) || {};
            $('#sa-qtm-set-enabled').checked = !!st.enabled;
            $('#sa-qtm-set-dyn-enabled').checked = !!st.dynamic_questions_enabled;
            $('#sa-qtm-set-timeout').value = String(st.ai_timeout_seconds || 3);
            $('#sa-qtm-set-maxdyn').value = String(st.max_dynamic_questions_per_session != null ? st.max_dynamic_questions_per_session : 2);
            $('#sa-qtm-set-conf').value = String(st.dynamic_confidence_threshold || 0.65);
            $('#sa-qtm-set-learn-enabled').checked = !!st.learning_enabled;
            $('#sa-qtm-set-min-uniq').value = String(st.learning_min_unique_conversations || 5);

            var current = state.templates.find(function (t) { return Number(t.id) === Number(state.selectedId); }) || state.templates[0];
            if (current) {
                loadTemplateIntoEditor(current);
            }
        }).catch(function (err) {
            showNotice(err.message || 'فشل تحميل بيانات القوالب.', true);
        });
    }

    function bindEvents() {
        $$('.sa-qtm-tabs .nav-tab').forEach(function (tab) {
            tab.addEventListener('click', function (e) {
                e.preventDefault();
                switchTab(tab.getAttribute('data-tab'));
            });
        });

        $('#sa-qtm-new-tpl-btn').addEventListener('click', function () {
            loadTemplateIntoEditor({
                id: 0,
                current_version: 1,
                template_key: '',
                name: 'قالب جديد',
                status: 'draft',
                priority: 100,
                decoded_data: {
                    keywords: [],
                    category_ids: [],
                    max_questions: 3,
                    stop_when: [],
                    critical_questions: []
                }
            });
            switchTab('editor');
        });

        $('#sa-qtm-sync-wc-btn').addEventListener('click', function () {
            showNotice('جارٍ مزامنة تصنيفات وسمات WooCommerce...');
            api('admin/woocommerce/sync', { method: 'POST', body: '{}' }).then(function () {
                showNotice('تمت مزامنة WooCommerce وفحص جميع القوالب بنجاح.');
                return loadAll();
            }).catch(function (err) {
                showNotice(err.message, true);
            });
        });

        $('#sa-qtm-tpl-list').addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-id]');
            if (!btn) return;
            var tpl = state.templates.find(function (t) { return Number(t.id) === Number(btn.getAttribute('data-id')); });
            if (tpl) loadTemplateIntoEditor(tpl);
        });

        $('#sa-qtm-overview-table').addEventListener('click', function (e) {
            var tr = e.target.closest('tr[data-id]');
            if (!tr) return;
            var id = Number(tr.getAttribute('data-id'));
            var idx = state.templates.findIndex(function (t) { return Number(t.id) === id; });
            if (idx < 0) return;

            if (e.target.classList.contains('sa-qtm-edit-tpl')) {
                loadTemplateIntoEditor(state.templates[idx]);
                switchTab('editor');
            } else if (e.target.classList.contains('sa-qtm-move-up') && idx > 0) {
                var idsUp = state.templates.map(function (t) { return t.id; });
                var tmp = idsUp[idx - 1];
                idsUp[idx - 1] = idsUp[idx];
                idsUp[idx] = tmp;
                api('admin/templates/reorder', { method: 'POST', body: JSON.stringify({ ordered_ids: idsUp }) })
                    .then(loadAll).then(function () { showNotice('تم تحديث أولوية القوالب.'); });
            } else if (e.target.classList.contains('sa-qtm-move-down') && idx < state.templates.length - 1) {
                var idsDn = state.templates.map(function (t) { return t.id; });
                var tmpDn = idsDn[idx + 1];
                idsDn[idx + 1] = idsDn[idx];
                idsDn[idx] = tmpDn;
                api('admin/templates/reorder', { method: 'POST', body: JSON.stringify({ ordered_ids: idsDn }) })
                    .then(loadAll).then(function () { showNotice('تم تحديث أولوية القوالب.'); });
            } else if (e.target.classList.contains('sa-qtm-toggle-tpl')) {
                var t = state.templates[idx];
                var nextStatus = t.status === 'active' ? 'disabled' : 'active';
                api('admin/templates/' + id, {
                    method: 'PUT',
                    body: JSON.stringify({
                        current_version: t.current_version,
                        status: nextStatus,
                        change_summary: 'تغيير الحالة إلى ' + nextStatus
                    })
                }).then(loadAll).then(function () {
                    showNotice('تم تحديث حالة القالب.');
                }).catch(function (err) { showNotice(err.message, true); });
            }
        });

        $('#sa-qtm-add-question-btn').addEventListener('click', function () {
            state.questions = collectQuestionsFromDom();
            state.questions.push({
                key: 'question_' + (state.questions.length + 1),
                ask: '',
                type: 'single_select',
                options: [],
                enabled: true,
                required: true,
                affects_search: true,
                affects_recommendation: true
            });
            renderQuestionsEditor();
        });

        $('#sa-qtm-questions-list').addEventListener('click', function (e) {
            var card = e.target.closest('.sa-qtm-q-card');
            if (!card) return;
            var idx = Number(card.getAttribute('data-q-index'));
            state.questions = collectQuestionsFromDom();
            if (e.target.classList.contains('sa-qtm-q-remove')) {
                state.questions.splice(idx, 1);
                renderQuestionsEditor();
            } else if (e.target.classList.contains('sa-qtm-q-up') && idx > 0) {
                var up = state.questions[idx - 1];
                state.questions[idx - 1] = state.questions[idx];
                state.questions[idx] = up;
                renderQuestionsEditor();
            } else if (e.target.classList.contains('sa-qtm-q-down') && idx < state.questions.length - 1) {
                var dn = state.questions[idx + 1];
                state.questions[idx + 1] = state.questions[idx];
                state.questions[idx] = dn;
                renderQuestionsEditor();
            }
        });

        $('#sa-qtm-validate-tpl-btn').addEventListener('click', function () {
            var payload = collectEditorPayload();
            api('admin/templates/validate', {
                method: 'POST',
                body: JSON.stringify({ template_data: payload.template_data })
            }).then(function (res) {
                if (res.valid) {
                    var msg = 'القالب صالح بالكامل.';
                    if (res.warnings && res.warnings.length) msg += ' تحذيرات: ' + res.warnings.join(' | ');
                    showNotice(msg, false);
                } else {
                    showNotice('أخطاء التحقق: ' + (res.errors || []).join(' | '), true);
                }
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-save-tpl-btn').addEventListener('click', function () {
            var payload = collectEditorPayload();
            var isNew = !payload.id;
            var path = isNew ? 'admin/templates' : ('admin/templates/' + payload.id);
            var method = isNew ? 'POST' : 'PUT';
            api(path, { method: method, body: JSON.stringify(payload) }).then(function (res) {
                $('#sa-qtm-conflict-box').hidden = true;
                showNotice('تم حفظ القالب بنجاح (الإصدار v' + res.template.current_version + ').');
                state.selectedId = Number(res.template.id);
                return loadAll();
            }).catch(function (err) {
                if (err.status === 409 && err.data && err.data.diff) {
                    var box = $('#sa-qtm-conflict-box');
                    box.innerHTML = '<strong>تعارض حفظ متزامن (409):</strong> ' + esc(err.message) +
                        '<pre dir="ltr">' + esc(JSON.stringify(err.data.diff, null, 2)) + '</pre>' +
                        '<button type="button" class="button" id="sa-qtm-reload-latest-btn">تحديث أحدث نسخة من الخادم</button>';
                    box.hidden = false;
                    var btn = $('#sa-qtm-reload-latest-btn');
                    if (btn) btn.addEventListener('click', function () { loadAll(); });
                }
                showNotice(err.message, true);
            });
        });

        $('#sa-qtm-clone-tpl-btn').addEventListener('click', function () {
            var payload = collectEditorPayload();
            var newKey = prompt('أدخل معرف القالب المنسوخ (بالإنجليزية بدون مسافات):', (payload.template_key || 'template') + '_copy');
            if (!newKey) return;
            payload.id = 0;
            payload.template_key = newKey.trim();
            payload.template_data.template_key = newKey.trim();
            payload.name = (payload.name || newKey) + ' (نسخة)';
            payload.status = 'draft';
            payload.change_summary = 'نسخ من القالب ' + ($('#sa-qtm-tpl-key').value || '');
            api('admin/templates', { method: 'POST', body: JSON.stringify(payload) }).then(function (res) {
                state.selectedId = Number(res.template.id);
                showNotice('تم نسخ القالب كمسودة.');
                return loadAll();
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-delete-tpl-btn').addEventListener('click', function () {
            var id = parseInt($('#sa-qtm-tpl-id').value || '0', 10);
            if (!id) return;
            if (!confirm('هل أنت متأكد من حذف هذا القالب؟')) return;
            api('admin/templates/' + id, { method: 'DELETE' }).then(function () {
                state.selectedId = 0;
                showNotice('تم حذف القالب.');
                return loadAll();
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-versions-list').addEventListener('click', function (e) {
            var btn = e.target.closest('.sa-qtm-restore-ver');
            if (!btn) return;
            var id = parseInt($('#sa-qtm-tpl-id').value || '0', 10);
            var targetVer = parseInt(btn.getAttribute('data-ver') || '0', 10);
            var curVer = parseInt($('#sa-qtm-tpl-version').value || '1', 10);
            api('admin/templates/' + id + '/restore', {
                method: 'POST',
                body: JSON.stringify({ target_version: targetVer, expected_current_version: curVer })
            }).then(function (res) {
                showNotice('تمت استعادة الإصدار v' + targetVer + ' إلى إصدار نشط جديد v' + res.template.current_version + '.');
                return loadAll();
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-run-gen-btn').addEventListener('click', function () {
            var payload = {
                mode: $('#sa-qtm-gen-mode').value,
                target_template_id: parseInt($('#sa-qtm-gen-target-id').value || '0', 10),
                category_ids: getSelectedCategoryIds($('#sa-qtm-gen-categories')),
                admin_prompt: $('#sa-qtm-gen-prompt').value.trim()
            };
            showNotice('جارٍ تشغيل مولد القوالب المعزول (12 خطوة تحقق)...');
            api('admin/templates/generate', { method: 'POST', body: JSON.stringify(payload) }).then(function (res) {
                var prev = res.preview || {};
                state.genDraft = prev;
                $('#sa-qtm-gen-preview').hidden = false;
                $('#sa-qtm-gen-checks').innerHTML = '<p><strong>نتائج الفحص:</strong> ' +
                    esc((prev.warnings || []).join(' | ') || 'لا توجد تحذيرات') + '</p>' +
                    (prev.diff ? ('<pre dir="ltr">' + esc(JSON.stringify(prev.diff, null, 2)) + '</pre>') : '');
                $('#sa-qtm-gen-json').value = JSON.stringify(prev.candidate || {}, null, 2);
                showNotice('تم توليد المعاينة. راجعها ثم اضغط "اعتماد وحفظ القالب".');
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-approve-gen-btn').addEventListener('click', function () {
            var parsed;
            try {
                parsed = JSON.parse($('#sa-qtm-gen-json').value);
            } catch (e) {
                showNotice('صيغة JSON المعدّلة غير صالحة.', true);
                return;
            }
            var body = {
                mode: $('#sa-qtm-gen-mode').value,
                target_template_id: parseInt($('#sa-qtm-gen-target-id').value || '0', 10),
                base_version: (state.genDraft && state.genDraft.base_version) || 0,
                candidate: parsed
            };
            api('admin/templates/approve', { method: 'POST', body: JSON.stringify(body) }).then(function (res) {
                state.selectedId = Number(res.template.id);
                $('#sa-qtm-gen-preview').hidden = true;
                showNotice('تم اعتماد وحفظ القالب المولّد بنجاح.');
                return loadAll();
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-suggestions-table').addEventListener('click', function (e) {
            var tr = e.target.closest('tr[data-sid]');
            if (!tr) return;
            var sid = Number(tr.getAttribute('data-sid'));
            if (e.target.classList.contains('sa-qtm-sug-approve')) {
                api('admin/suggestions/' + sid + '/approve', { method: 'POST', body: '{}' }).then(loadAll);
            } else if (e.target.classList.contains('sa-qtm-sug-reject')) {
                api('admin/suggestions/' + sid + '/reject', { method: 'POST', body: '{}' }).then(loadAll);
            } else if (e.target.classList.contains('sa-qtm-sug-apply')) {
                var sel = $('.sa-qtm-sug-tpl', tr);
                api('admin/suggestions/' + sid + '/apply', {
                    method: 'POST',
                    body: JSON.stringify({ template_id: sel ? parseInt(sel.value || '0', 10) : 0 })
                }).then(function () {
                    showNotice('تمت إضافة السؤال المعتمد إلى القالب.');
                    return loadAll();
                }).catch(function (err) { showNotice(err.message, true); });
            }
        });

        $('#sa-qtm-sim-send-btn').addEventListener('click', function () {
            var msg = $('#sa-qtm-sim-input').value.trim();
            if (!msg) return;
            $('#sa-qtm-sim-input').value = '';
            state.simHistory.push({ role: 'user', text: msg });
            var allowLlmEl = $('#sa-qtm-sim-llm');
            api('admin/simulator', {
                method: 'POST',
                body: JSON.stringify({
                    session_id: state.simSessionId,
                    message: msg,
                    known_answers: state.simAnswers,
                    allow_llm: allowLlmEl ? !!allowLlmEl.checked : false
                })
            }).then(function (res) {
                var sim = res.simulation || {};
                if (sim.updated_answers) state.simAnswers = sim.updated_answers;
                state.simHistory.push({ role: 'bot', text: sim.reply_text || sim.question_text || 'تم تنفيذ البحث المحاكى.' });
                $('#sa-qtm-sim-chat').innerHTML = state.simHistory.map(function (m) {
                    return '<div class="sa-qtm-sim-msg ' + (m.role === 'user' ? 'is-user' : 'is-bot') + '">' +
                        '<strong>' + (m.role === 'user' ? 'العميل:' : 'المستشار:') + '</strong> ' + esc(m.text) + '</div>';
                }).join('');
                $('#sa-qtm-sim-diag').innerHTML = '<pre>' + esc(JSON.stringify(sim.diagnostics || sim, null, 2)) + '</pre>';

                var previewBox = $('#sa-qtm-sim-wa-preview');
                if (previewBox && sim.whatsapp_preview) {
                    var wpPrev = sim.whatsapp_preview;
                    var agentInfo = sim.agent_core || {};
                    var html = '<h3>معاينة الوكيل الهجين وبطاقات الواتساب</h3>' +
                        '<p><strong>النية:</strong> <code>' + esc(agentInfo.intent || '-') + '</code> | ' +
                        '<strong>الأداة:</strong> <code>' + esc(agentInfo.tool || '-') + '</code> | ' +
                        '<strong>المحرك:</strong> <code>' + esc(agentInfo.engine_used || '-') + '</code> | ' +
                        '<strong>بطاقات Cloud API:</strong> ' + esc(String(wpPrev.cards_count || 0)) + '</p>';
                    if (Array.isArray(wpPrev.products) && wpPrev.products.length) {
                        html += '<div style="display:flex; gap:10px; flex-wrap:wrap; margin:10px 0;">' + wpPrev.products.map(function (p) {
                            var imgTag = p.image ? ('<img src="' + esc(p.image) + '" alt="" style="width:52px;height:52px;object-fit:cover;border-radius:4px;">') : '';
                            return '<div style="display:flex;gap:8px;align-items:center;border:1px solid #dcdcde;padding:8px;border-radius:6px;background:#fff;max-width:260px;">' +
                                imgTag +
                                '<div style="font-size:12px;"><strong>' + esc(p.name || p.title || '') + '</strong>' +
                                (p.price_formatted || p.price ? '<div>' + esc(String(p.price_formatted || p.price)) + '</div>' : '') +
                                '</div></div>';
                        }).join('') + '</div>';
                    }
                    if (wpPrev.manual_text) {
                        html += '<p><strong>النص النظيف للوضع المجاني (Output Guard):</strong></p>' +
                            '<pre style="white-space:pre-wrap;background:#f6f7f7;padding:10px;border-radius:4px;">' + esc(wpPrev.manual_text) + '</pre>';
                    }
                    previewBox.innerHTML = html;
                    previewBox.hidden = false;
                }
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-sim-reset-btn').addEventListener('click', function () {
            state.simSessionId = 'sim_' + Date.now();
            state.simHistory = [];
            state.simAnswers = {};
            $('#sa-qtm-sim-chat').innerHTML = '';
            $('#sa-qtm-sim-diag').innerHTML = '';
            var previewBox = $('#sa-qtm-sim-wa-preview');
            if (previewBox) {
                previewBox.innerHTML = '';
                previewBox.hidden = true;
            }
        });

        $('#sa-qtm-export-all-btn').addEventListener('click', function () {
            api('admin/templates/export').then(function (res) {
                $('#sa-qtm-import-json').value = JSON.stringify(res.export || {}, null, 2);
                showNotice('تم تجهيز ملف JSON للتصدير.');
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-import-btn').addEventListener('click', function () {
            var parsed;
            try {
                parsed = JSON.parse($('#sa-qtm-import-json').value);
            } catch (e) {
                showNotice('صيغة JSON للاستيراد غير صالحة.', true);
                return;
            }
            parsed.mode = $('#sa-qtm-import-mode').value;
            api('admin/templates/import', { method: 'POST', body: JSON.stringify(parsed) }).then(function (res) {
                showNotice('تم الاستيراد بنجاح: ' + JSON.stringify(res.result || {}));
                return loadAll();
            }).catch(function (err) { showNotice(err.message, true); });
        });

        $('#sa-qtm-save-settings-btn').addEventListener('click', function () {
            var body = {
                enabled: $('#sa-qtm-set-enabled').checked,
                dynamic_questions_enabled: $('#sa-qtm-set-dyn-enabled').checked,
                ai_timeout_seconds: Math.min(3, Math.max(1, parseInt($('#sa-qtm-set-timeout').value || '3', 10))),
                max_dynamic_questions_per_session: parseInt($('#sa-qtm-set-maxdyn').value || '2', 10),
                dynamic_confidence_threshold: parseFloat($('#sa-qtm-set-conf').value || '0.65'),
                learning_enabled: $('#sa-qtm-set-learn-enabled').checked,
                learning_min_unique_conversations: parseInt($('#sa-qtm-set-min-uniq').value || '5', 10)
            };
            api('admin/templates/settings', { method: 'POST', body: JSON.stringify(body) }).then(function () {
                showNotice('تم حفظ إعدادات مدير القوالب بنجاح.');
            }).catch(function (err) { showNotice(err.message, true); });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!$('.sa-qtm-wrap')) return;
        bindEvents();
        loadAll();
    });
})();
