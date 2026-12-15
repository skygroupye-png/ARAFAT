(function(){
    'use strict';
    if (window.SAFrontendInitialized) return;
    window.SAFrontendInitialized = true;

    var cfg = window.SA_CHAT_CONFIG || {};
    var toggle = document.getElementById('sa-toggle');
    var panel = document.getElementById('sa-panel');
    var closeBtn = document.getElementById('sa-close');
    var msgs = document.getElementById('sa-msgs');
    var form = document.getElementById('sa-form');
    var input = document.getElementById('sa-input');
    var sendBtn = document.getElementById('sa-send');
    var fileInput = document.getElementById('sa-file');
    var attachBtn = document.getElementById('sa-attach');
    var mediaBar = document.getElementById('sa-media-bar');
    var mediaThumb = document.getElementById('sa-media-thumb');
    var mediaClear = document.getElementById('sa-media-clear');
    var mediaOrderInput = document.getElementById('sa-media-order-id');
    var mediaModeBtns = panel ? panel.querySelectorAll('.sa-media-mode-btn') : [];
    var pendingMedia = null; // { dataUri, mimeType, mode }
    var activeMediaMode = 'auto';
    var projectSelect = document.getElementById('sa-chat-project');
    var activeProjectId = '';
    if (projectSelect && cfg.projectsEndpoint) {
        fetch(cfg.projectsEndpoint, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce || '', 'Accept': 'application/json' } })
        .then(function(r){ return r.ok ? r.json() : null; }).then(function(data){
            (data && Array.isArray(data.projects) ? data.projects : []).forEach(function(project){
                var option=document.createElement('option'); option.value=String(project.id); option.textContent=String(project.project_name || 'مشروع'); projectSelect.appendChild(option);
            });
            try { var saved=sessionStorage.getItem('sa_chat_project_id') || ''; if(saved && projectSelect.querySelector('option[value="'+saved+'"]')) projectSelect.value=saved; } catch(e) {}
            activeProjectId=projectSelect.value || '';
        }).catch(function(){});
        projectSelect.addEventListener('change',function(){ activeProjectId=this.value || ''; try{sessionStorage.setItem('sa_chat_project_id',activeProjectId);}catch(e){} });
    }

    if (!toggle || !panel || !closeBtn || !msgs || !form || !input || !sendBtn) return;

    var history = [], uiMessages = [];
    var knownContext = { type: null, known: {} };
    var conversationState = { last_product_ids: [], pending_action: null, pending_question: '', cart_plan: { added_term_ids: [], added_product_ids: [], pending_term: '', failed_term_ids: [] } };
    var MAX_HISTORY = 20, MAX_UI = 50;

    try {
        var stored = sessionStorage.getItem('sa_chat_state');
        if (stored) {
            var parsed = JSON.parse(stored);
            if (parsed && Array.isArray(parsed.history)) {
                history = parsed.history.filter(function(m){
                    return m && (m.role === 'user' || m.role === 'assistant') && typeof m.content === 'string';
                }).slice(-MAX_HISTORY);
            }
            if (parsed && Array.isArray(parsed.ui)) {
                uiMessages = parsed.ui.slice(-MAX_UI);
            }
            if (parsed && parsed.knownContext && typeof parsed.knownContext === 'object') knownContext = { type: parsed.knownContext.type || null, known: parsed.knownContext.known || {} };
            if (parsed && parsed.conversationState && typeof parsed.conversationState === 'object') conversationState = parsed.conversationState;
        }
    } catch(e) { try { sessionStorage.removeItem('sa_chat_state'); } catch(_) {} }

    function saveChatState() {
        try {
            sessionStorage.setItem('sa_chat_state', JSON.stringify({ history: history, ui: uiMessages, knownContext: knownContext, conversationState: conversationState }));
        } catch(e) {}
    }
    var MAX_WISHLIST = 100;
    var dragging = false, moved = false, startX = 0, startY = 0, origX = 0, origY = 0, pointerId = null;
    var requestController = null, requestTimeout = null, REQUEST_TIMEOUT = 45000, MEDIA_TIMEOUT = 65000;

    function safeURL(value) {
        try {
            var url = new URL(String(value || ''), window.location.origin);
            var okProto = url.protocol === 'https:' || (url.protocol === 'http:' && window.location.protocol !== 'https:');
            if (!okProto) return '';
            var okHost = url.host === window.location.host ||
                         url.host === 'www.' + window.location.host ||
                         'www.' + url.host === window.location.host;
            if (!okHost) return '';
            return url.href;
        } catch(e) { return ''; }
    }

    function safeImageURL(value) {
        try {
            var url = new URL(String(value || ''), window.location.origin);
            var okProto = url.protocol === 'https:' || (url.protocol === 'http:' && window.location.protocol !== 'https:');
            return okProto ? url.href : '';
        } catch(e) { return ''; }
    }

    function setPos(x, y) {
        var w = toggle.offsetWidth || 60, h = toggle.offsetHeight || 60;
        x = Math.max(4, Math.min(x, window.innerWidth - w - 4));
        y = Math.max(4, Math.min(y, window.innerHeight - h - 4));
        toggle.style.left = x + 'px'; toggle.style.top = y + 'px';
        toggle.style.right = 'auto'; toggle.style.bottom = 'auto';
        if (panel.classList.contains('open')) placePanel();
    }

    function placePanel() {
        var r = toggle.getBoundingClientRect(), pw = Math.min(370, window.innerWidth - 24), ph = Math.min(530, window.innerHeight - 100);
        panel.style.width = pw + 'px'; panel.style.height = ph + 'px';
        var left = Math.max(12, Math.min(r.right - pw, window.innerWidth - pw - 12));
        panel.style.left = left + 'px'; panel.style.right = 'auto';
        var top = (r.top > ph + 20) ? Math.max(12, r.top - ph - 12) : Math.min(window.innerHeight - ph - 12, r.bottom + 12);
        panel.style.top = Math.max(12, top) + 'px';
    }

    function savePos() {
        var r = toggle.getBoundingClientRect();
        try { localStorage.setItem('sa_icon_pos', JSON.stringify({ x: r.left, y: r.top })); } catch(e) {}
    }

    function initPos() {
        try {
            var p = JSON.parse(localStorage.getItem('sa_icon_pos') || 'null');
            if (p && typeof p.x === 'number' && Number.isFinite(p.x) && typeof p.y === 'number' && Number.isFinite(p.y)) {
                setPos(p.x, p.y); return;
            }
        } catch(e) {}
        var bw = toggle.offsetWidth || 84;
        var bh = toggle.offsetHeight || 48;
        var defaultX = cfg.position === 'bottom-left' ? 24 : Math.max(4, window.innerWidth - bw - 24);
        setPos(defaultX, Math.max(4, window.innerHeight - bh - 24));
    }

    function openPanel() {
        panel.classList.add('open'); panel.setAttribute('aria-hidden', 'false'); toggle.setAttribute('aria-expanded', 'true');
        placePanel(); setTimeout(function(){ input.focus(); }, 80);
    }

    function closePanel() {
        panel.classList.remove('open'); panel.setAttribute('aria-hidden', 'true'); toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
    }

    function addText(role, text) {
        var el = document.createElement('div'); el.className = 'sa-msg ' + role;
        if (typeof text !== 'string') text = String(text || '');
        var parts = text.split('**');
        parts.forEach(function(part, index){
            if (index % 2 === 1) {
                var strong = document.createElement('strong'); strong.textContent = part; el.appendChild(strong);
            } else {
                el.appendChild(document.createTextNode(part));
            }
        });
        msgs.appendChild(el); msgs.scrollTop = msgs.scrollHeight;
        return el;
    }
    if (uiMessages && uiMessages.length) {
        uiMessages.forEach(function(m){
            if (!m || typeof m.content !== 'string') return;
            addText(m.role === 'user' ? 'user' : 'bot', m.content);
        });
    }

    if (!uiMessages.length && cfg.welcomeMessage) {
        addText('bot', String(cfg.welcomeMessage));
        uiMessages.push({ role: 'assistant', content: String(cfg.welcomeMessage) });
        saveChatState();
    }

    function getWishlist() {
        try {
            var list = JSON.parse(localStorage.getItem('sa_wishlist') || '[]');
            return Array.isArray(list) ? list.slice(0, MAX_WISHLIST) : [];
        } catch(e) { return []; }
    }

    function saveWishlist(list) {
        try {
            var unique = [];
            list.forEach(function(item){
                if (!item || !item.id) return;
                var exists = unique.some(function(x){ return String(x.id) === String(item.id); });
                if (!exists) unique.push(item);
            });
            localStorage.setItem('sa_wishlist', JSON.stringify(unique.slice(0, MAX_WISHLIST)));
            window.dispatchEvent(new Event('sa:wishlist-updated'));
            return true;
        } catch(e) { return false; }
    }

    function addToWishlist(product) {
        if (!product || !product.id) return false;
        var list = getWishlist();
        var exists = list.some(function(item){ return String(item.id) === String(product.id); });
        if (exists) return true;
        if (list.length >= MAX_WISHLIST) return false;
        list.push({
            id: product.id,
            name: String(product.name || 'منتج'),
            url: safeURL(product.url),
            image: safeURL(product.image),
            price: String(product.price || '')
        });
        return saveWishlist(list);
    }

    function removeFromWishlist(id) {
        var list = getWishlist().filter(function(item){ return String(item.id) !== String(id); });
        return saveWishlist(list);
    }

    function normalizeCardTemplate(raw) {
        var d = {
            show_product_images: 1,
            images_per_product: 2,
            max_products: 3,
            product_cta_mode: 'both',
            view_product_label: 'عرض المنتج',
            add_to_cart_label: 'أضف إلى السلة',
            show_category_card: 1,
            show_category_image: 1,
            show_category_count: 1,
            category_cta_label: 'عرض التصنيف'
        };
        if (!raw || typeof raw !== 'object') return d;
        var mode = String(raw.product_cta_mode || d.product_cta_mode);
        if (mode !== 'both' && mode !== 'view_product' && mode !== 'add_to_cart') mode = d.product_cta_mode;
        var imgsPerProd = parseInt(raw.images_per_product, 10);
        var maxProds = parseInt(raw.max_products, 10);
        return {
            show_product_images: raw.show_product_images === undefined ? 1 : (raw.show_product_images ? 1 : 0),
            images_per_product: (imgsPerProd >= 1 && imgsPerProd <= 4) ? imgsPerProd : d.images_per_product,
            max_products: (maxProds >= 1 && maxProds <= 5) ? maxProds : d.max_products,
            product_cta_mode: mode,
            view_product_label: String(raw.view_product_label || d.view_product_label).trim() || d.view_product_label,
            add_to_cart_label: String(raw.add_to_cart_label || d.add_to_cart_label).trim() || d.add_to_cart_label,
            show_category_card: raw.show_category_card === undefined ? 1 : (raw.show_category_card ? 1 : 0),
            show_category_image: raw.show_category_image === undefined ? 1 : (raw.show_category_image ? 1 : 0),
            show_category_count: raw.show_category_count === undefined ? 1 : (raw.show_category_count ? 1 : 0),
            category_cta_label: String(raw.category_cta_label || d.category_cta_label).trim() || d.category_cta_label
        };
    }

    var activeCardTemplate = normalizeCardTemplate(cfg.cardTemplate);

    function createStoreCard(spec) {
        var isCategory = spec && spec.cardType === 'category';
        var item = isCategory ? (spec.category || {}) : (spec.product || {});
        var viewMode = (spec && spec.viewMode) || 'cards';
        var tpl = (spec && spec.cardTemplate) || activeCardTemplate;

        var card = document.createElement('div');
        card.className = 'sa-card' + (isCategory ? ' sa-card-category' : (viewMode === 'list' ? ' sa-card-compact' : ''));

        var itemTitle = String(isCategory ? (item.title || item.name || '') : (item.name || ''));
        var itemURL = safeURL(item.url);
        var mediaTarget = card;
        if (itemURL) {
            var link = document.createElement('a');
            link.href = itemURL;
            link.style.cssText = 'display:block;color:inherit;text-decoration:none;';
            card.appendChild(link);
            mediaTarget = link;
        }

        var galleryImages = [];
        if (isCategory) {
            if (tpl.show_category_image) {
                var catImgUrl = safeImageURL(item.image);
                if (catImgUrl) galleryImages.push(catImgUrl);
            }
        } else if (tpl.show_product_images) {
            var rawImgs = [];
            if (item.image) rawImgs.push(item.image);
            if (Array.isArray(item.images)) {
                item.images.forEach(function(u){ rawImgs.push(u); });
            }
            rawImgs.forEach(function(u){
                var cleanU = safeImageURL(u);
                if (cleanU && galleryImages.indexOf(cleanU) === -1 && galleryImages.length < tpl.images_per_product) {
                    galleryImages.push(cleanU);
                }
            });
        }
        var showMediaBlock = isCategory ? !!tpl.show_category_image : !!tpl.show_product_images;
        var primaryImgEl = null;

        function createMediaFallback() {
            var placeholderMedia = document.createElement('div');
            placeholderMedia.className = 'sa-card-media-fallback';
            placeholderMedia.setAttribute('aria-hidden', 'true');
            placeholderMedia.textContent = isCategory ? '📂' : '🛍️';
            return placeholderMedia;
        }
        if (showMediaBlock) {
            if (galleryImages.length) {
                primaryImgEl = document.createElement('img');
                primaryImgEl.src = galleryImages[0];
                primaryImgEl.loading = 'lazy';
                primaryImgEl.alt = itemTitle;
                primaryImgEl.decoding = 'async';
                primaryImgEl.addEventListener('error', function(){
                    if (primaryImgEl.parentNode) {
                        primaryImgEl.parentNode.replaceChild(createMediaFallback(), primaryImgEl);
                    }
                });
                mediaTarget.appendChild(primaryImgEl);
            } else {
                mediaTarget.appendChild(createMediaFallback());
            }
        }

        var info = document.createElement('div');
        info.className = 'sa-card-info';

        if (isCategory) {
            var catBadge = document.createElement('div');
            catBadge.className = 'sa-card-badge';
            catBadge.textContent = spec.productNotFound ? 'التصنيف ذو الصلة' : 'بطاقة التصنيف';
            info.appendChild(catBadge);
        }

        var nameEl = document.createElement('div');
        nameEl.className = 'sa-card-name';
        nameEl.textContent = itemTitle;
        info.appendChild(nameEl);

        if (isCategory) {
            if (item.subtitle && String(item.subtitle) !== itemTitle) {
                var subEl = document.createElement('div');
                subEl.className = 'sa-card-brand';
                subEl.textContent = String(item.subtitle);
                info.appendChild(subEl);
            }
            if (tpl.show_category_count) {
                var countVal = (typeof item.product_count === 'number' && item.product_count > 0) ? item.product_count : 0;
                var countEl = document.createElement('div');
                countEl.className = 'sa-card-price';
                countEl.textContent = countVal > 0 ? (countVal + ' منتج متاح في القسم') : 'قسم متاح في المتجر';
                info.appendChild(countEl);
            }
        } else {
            if (item.is_alternative) {
                var alternative = document.createElement('div');
                alternative.className = 'sa-card-alternative';
                alternative.textContent = 'بديل متاح' + (Array.isArray(item.alternative_reasons) && item.alternative_reasons.length ? ' · ' + item.alternative_reasons.join(' · ') : '');
                info.appendChild(alternative);
            }
            if (item.brand && viewMode !== 'list') {
                var brand = document.createElement('div');
                brand.className = 'sa-card-brand';
                brand.textContent = 'العلامة التجارية: ' + String(item.brand);
                info.appendChild(brand);
            }
            if (Array.isArray(item.attributes) && item.attributes.length && viewMode !== 'list') {
                var attrs = document.createElement('div');
                attrs.className = 'sa-card-attributes';
                attrs.textContent = item.attributes.join(' · ');
                info.appendChild(attrs);
            }
            if (typeof item.in_stock === 'boolean') {
                var stock = document.createElement('div');
                stock.className = 'sa-card-stock';
                stock.textContent = item.in_stock ? 'متوفر' : 'غير متوفر';
                info.appendChild(stock);
            }
            if (typeof item.average_rating === 'number' && item.average_rating > 0 && viewMode !== 'list') {
                var rating = document.createElement('div');
                rating.className = 'sa-card-rating';
                rating.textContent = 'التقييم: ' + item.average_rating.toFixed(1) + (item.rating_count ? ' (' + item.rating_count + ')' : '');
                info.appendChild(rating);
            }
            if (item.price) {
                var price = document.createElement('div');
                price.className = 'sa-card-price';
                price.textContent = String(item.price);
                info.appendChild(price);
            }
        }
        mediaTarget.appendChild(info);

        if (!isCategory && galleryImages.length > 1 && primaryImgEl && viewMode !== 'list') {
            var galleryBar = document.createElement('div');
            galleryBar.className = 'sa-card-gallery';
            galleryBar.setAttribute('role', 'group');
            galleryBar.setAttribute('aria-label', 'صور المنتج');
            galleryImages.forEach(function(gUrl, gIdx){
                var tBtn = document.createElement('button');
                tBtn.type = 'button';
                tBtn.className = 'sa-card-thumb' + (gIdx === 0 ? ' is-active' : '');
                tBtn.setAttribute('aria-label', 'صورة ' + (gIdx + 1) + ' - ' + itemTitle);
                var tImg = document.createElement('img');
                tImg.src = gUrl;
                tImg.alt = itemTitle + ' ' + (gIdx + 1);
                tImg.loading = 'lazy';
                tBtn.appendChild(tImg);
                tBtn.addEventListener('click', function(ev){
                    ev.preventDefault();
                    ev.stopPropagation();
                    primaryImgEl.src = gUrl;
                    var allThumbs = galleryBar.querySelectorAll('.sa-card-thumb');
                    allThumbs.forEach(function(tb){ tb.classList.remove('is-active'); });
                    tBtn.classList.add('is-active');
                });
                galleryBar.appendChild(tBtn);
            });
            card.appendChild(galleryBar);
        }

        var actions = document.createElement('div');
        actions.className = 'sa-card-actions';
        if (isCategory) {
            var rawCta = item.cta_label ? String(item.cta_label).trim() : '';
            var ctaText = rawCta || tpl.category_cta_label || 'عرض التصنيف';
            var catBtn = document.createElement('a');
            catBtn.className = 'sa-btn sa-btn-cart';
            catBtn.href = itemURL || '#';
            catBtn.textContent = ctaText;
            actions.appendChild(catBtn);
        } else {
            var showViewBtn = (tpl.product_cta_mode === 'both' || tpl.product_cta_mode === 'view_product') && !!itemURL;
            var showCartBtn = (tpl.product_cta_mode === 'both' || tpl.product_cta_mode === 'add_to_cart');
            if (showViewBtn) {
                var viewBtn = document.createElement('a');
                viewBtn.className = 'sa-btn sa-btn-view';
                viewBtn.href = itemURL;
                viewBtn.textContent = tpl.view_product_label || 'عرض المنتج';
                actions.appendChild(viewBtn);
            }
            if (showCartBtn) {
                var cartURL = safeURL(item.cart_url);
                if (cartURL) {
                    var cart = document.createElement('a');
                    cart.className = 'sa-btn sa-btn-cart';
                    cart.href = cartURL;
                    cart.textContent = tpl.add_to_cart_label || String(item.cart_label || 'أضف إلى السلة');
                    actions.appendChild(cart);
                } else {
                    var cartActionBtn = document.createElement('button');
                    cartActionBtn.type = 'button';
                    cartActionBtn.className = 'sa-btn sa-btn-cart';
                    cartActionBtn.textContent = tpl.add_to_cart_label || 'أضف إلى السلة';
                    cartActionBtn.addEventListener('click', function(){
                        if (sendBtn.disabled) return;
                        var msgText = 'أضف ' + itemTitle + ' إلى السلة';
                        submitTurn(msgText, { message: msgText, action: 'request_cart_add', product_id: item.id }, cfg.endpoint);
                    });
                    actions.appendChild(cartActionBtn);
                }
            }

            var wish = document.createElement('button');
            wish.className = 'sa-btn sa-btn-wish';
            wish.type = 'button';
            wish.dataset.productId = String(item.id);

            var list = getWishlist();
            var saved = list.some(function(w){ return String(w.id) === String(item.id); });
            wish.classList.toggle('is-saved', saved);
            wish.textContent = saved ? 'في رغباتي' : 'رغباتي';
            wish.setAttribute('aria-pressed', saved ? 'true' : 'false');

            wish.addEventListener('click', function(){
                var current = getWishlist();
                var exists = current.some(function(w){ return String(w.id) === String(item.id); });
                if (exists) {
                    removeFromWishlist(item.id);
                    wish.classList.remove('is-saved');
                    wish.textContent = 'رغباتي';
                    wish.setAttribute('aria-pressed', 'false');
                } else {
                    var success = addToWishlist(item);
                    if (!success) { addText('bot', 'تعذر إضافة المنتج. قد تكون قائمة الرغبات ممتلئة.'); return; }
                    wish.classList.add('is-saved');
                    wish.textContent = 'في رغباتي';
                    wish.setAttribute('aria-pressed', 'true');
                }
            });

            actions.appendChild(wish);
        }
        card.appendChild(actions);
        return card;
    }

    function addCategoryCard(cardData, productNotFound, cardTpl) {
        var tpl = cardTpl || activeCardTemplate;
        if (!tpl.show_category_card) return;
        if (!cardData || !cardData.title) return;
        var cardURL = safeURL(cardData.url);
        if (!cardURL) return;

        var container = document.createElement('div');
        container.className = 'sa-products-container sa-category-container';

        var wrap = document.createElement('div');
        wrap.className = 'sa-products-wrapper sa-category-wrapper';
        wrap.appendChild(createStoreCard({
            cardType: 'category',
            category: cardData,
            productNotFound: !!productNotFound,
            cardTemplate: tpl
        }));

        container.appendChild(wrap);
        msgs.appendChild(container);
        msgs.scrollTop = msgs.scrollHeight;
    }

    function parseNumericPrice(p) {
        if (typeof p.price_numeric === 'number' && isFinite(p.price_numeric) && p.price_numeric > 0) {
            return p.price_numeric;
        }
        var m = String(p.price || '').replace(/,/g, '').match(/\d+(?:\.\d+)?/);
        return m ? parseFloat(m[0]) : Number.MAX_VALUE;
    }

    function addProducts(products, cardTpl) {
        if (!Array.isArray(products) || !products.length) return;
        var tpl = cardTpl || activeCardTemplate;
        var limit = Math.max(1, Math.min(5, tpl.max_products || 3));
        var baseProducts = products.slice(0, limit).filter(function(p){ return p && p.id && p.name; });
        if (!baseProducts.length) return;

        var container = document.createElement('div');
        container.className = 'sa-products-container';

        var viewMode = 'cards';
        var sortByPrice = false;
        var wrap = document.createElement('div');
        wrap.className = 'sa-products-wrapper';

        function renderList() {
            while (wrap.firstChild) wrap.removeChild(wrap.firstChild);
            wrap.className = viewMode === 'list' ? 'sa-products-wrapper sa-view-list' : 'sa-products-wrapper';
            var items = baseProducts.slice();
            if (sortByPrice) {
                items.sort(function(a, b){ return parseNumericPrice(a) - parseNumericPrice(b); });
            } else {
                items.sort(function(a, b){ return (a.is_alternative ? 1 : 0) - (b.is_alternative ? 1 : 0); });
            }

            items.forEach(function(p){
                wrap.appendChild(createStoreCard({
                    cardType: 'product',
                    product: p,
                    viewMode: viewMode,
                    cardTemplate: tpl
                }));
            });
        }

        if (baseProducts.length > 1 || baseProducts.some(function(p){ return !!p.is_alternative; })) {
            var toolbar = document.createElement('div');
            toolbar.className = 'sa-alt-view-bar';

            var btnCards = document.createElement('button');
            btnCards.type = 'button';
            btnCards.className = 'sa-alt-view-btn is-active';
            btnCards.textContent = 'بطاقات';

            var btnList = document.createElement('button');
            btnList.type = 'button';
            btnList.className = 'sa-alt-view-btn';
            btnList.textContent = 'قائمة';

            var btnSort = document.createElement('button');
            btnSort.type = 'button';
            btnSort.className = 'sa-alt-view-btn';
            btnSort.textContent = 'الأقل سعراً';

            btnCards.addEventListener('click', function(){
                viewMode = 'cards';
                btnCards.classList.add('is-active');
                btnList.classList.remove('is-active');
                renderList();
            });
            btnList.addEventListener('click', function(){
                viewMode = 'list';
                btnList.classList.add('is-active');
                btnCards.classList.remove('is-active');
                renderList();
            });
            btnSort.addEventListener('click', function(){
                sortByPrice = !sortByPrice;
                btnSort.classList.toggle('is-active', sortByPrice);
                renderList();
            });

            toolbar.appendChild(btnCards);
            toolbar.appendChild(btnList);
            toolbar.appendChild(btnSort);
            container.appendChild(toolbar);
        }

        renderList();
        if (wrap.children.length) {
            container.appendChild(wrap);
            msgs.appendChild(container);
            msgs.scrollTop = msgs.scrollHeight;
        }
    }

    toggle.addEventListener('pointerdown', function(e){
        if (e.button !== undefined && e.button !== 0) return;
        dragging = true; moved = false; pointerId = e.pointerId; startX = e.clientX; startY = e.clientY;
        var r = toggle.getBoundingClientRect(); origX = r.left; origY = r.top;
        try { toggle.setPointerCapture(e.pointerId); } catch(err) {}
    });

    toggle.addEventListener('pointermove', function(e){
        if (!dragging || e.pointerId !== pointerId) return;
        var dx = e.clientX - startX, dy = e.clientY - startY;
        if (!moved && (Math.abs(dx) > 5 || Math.abs(dy) > 5)) { moved = true; toggle.classList.add('sa-dragging'); }
        if (moved) { e.preventDefault(); setPos(origX + dx, origY + dy); }
    });

    function endDrag(e) {
        if (!dragging || (e.pointerId !== undefined && e.pointerId !== pointerId)) return;
        dragging = false; toggle.classList.remove('sa-dragging');
        if (moved) savePos(); else if (panel.classList.contains('open')) closePanel(); else openPanel();
        moved = false; pointerId = null;
        try { if (e.pointerId !== undefined && toggle.hasPointerCapture(e.pointerId)) toggle.releasePointerCapture(e.pointerId); } catch(err) {}
    }

    toggle.addEventListener('pointerup', endDrag);
    toggle.addEventListener('pointercancel', function(e){ dragging = false; moved = false; pointerId = null; toggle.classList.remove('sa-dragging'); });
    closeBtn.addEventListener('click', closePanel);
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && panel.classList.contains('open')) closePanel(); });

    function addHistory(userMessage, assistantMessage) {
        history.push(
            { role: 'user', content: userMessage },
            { role: 'assistant', content: assistantMessage }
        );
        history = history.slice(-MAX_HISTORY);

        uiMessages.push(
            { role: 'user', content: userMessage },
            { role: 'bot', content: assistantMessage }
        );
        uiMessages = uiMessages.slice(-MAX_UI);
        saveChatState();
    }

    function refreshNonce() {
        if (!cfg.session || !safeURL(cfg.session)) return Promise.resolve(cfg.nonce || '');
        return fetch(cfg.session, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        })
        .then(function(res){ return res.ok ? res.json() : null; })
        .then(function(data){
            if (data && typeof data.nonce === 'string' && data.nonce) cfg.nonce = data.nonce;
            return cfg.nonce || '';
        })
        .catch(function(){ return cfg.nonce || ''; });
    }

    function clearQuickReplies() {
        var existing = msgs.querySelectorAll('.sa-quick-replies');
        if (existing && existing.length) {
            existing.forEach(function(node){ if (node.parentNode) node.parentNode.removeChild(node); });
        }
    }

    function resolveAnswerEndpoint() {
        if (cfg.answerEndpoint && safeURL(cfg.answerEndpoint)) return cfg.answerEndpoint;
        if (cfg.endpoint && /\/chat\/?$/.test(cfg.endpoint)) {
            var derived = cfg.endpoint.replace(/\/chat\/?$/, '/chat/answer');
            if (safeURL(derived)) return derived;
        }
        return cfg.endpoint || '';
    }

    function addQuickReplies(question) {
        if (!question || typeof question !== 'object') return;
        var replies = Array.isArray(question.quick_replies) ? question.quick_replies.slice() : [];
        if (!replies.length && question.input_type === 'yes_no') {
            replies = [{ value: 'yes', label: 'نعم' }, { value: 'no', label: 'لا' }];
        }
        if (!replies.length) return;

        var wrap = document.createElement('div');
        wrap.className = 'sa-quick-replies';
        wrap.setAttribute('role', 'group');
        wrap.setAttribute('aria-label', 'خيارات سريعة');
        if (question.question_key) wrap.dataset.questionKey = String(question.question_key);

        replies.slice(0, 10).forEach(function(opt){
            if (!opt || typeof opt !== 'object') return;
            var optVal = String(opt.value !== undefined ? opt.value : (opt.label || '')).trim();
            var optLabel = String(opt.label !== undefined ? opt.label : optVal).trim();
            if (!optVal && !optLabel) return;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'sa-quick-reply-btn';
            btn.textContent = optLabel || optVal;
            btn.dataset.value = optVal || optLabel;
            btn.addEventListener('click', function(){
                if (sendBtn.disabled) return;
                submitTurn(
                    optLabel || optVal,
                    {
                        question_key: String(question.question_key || ''),
                        value: optVal || optLabel,
                        label: optLabel || optVal,
                        message: optLabel || optVal
                    },
                    resolveAnswerEndpoint()
                );
            });
            wrap.appendChild(btn);
        });

        if (wrap.children.length) {
            msgs.appendChild(wrap);
            msgs.scrollTop = msgs.scrollHeight;
        }
    }

    function postChatPayload(endpointUrl, extraBody) {
        var payload = Object.assign(
            {
                history: history,
                known_context: knownContext,
                conversation_state: conversationState,
                project_id: activeProjectId
            },
            extraBody || {}
        );
        var options = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
            body: JSON.stringify(payload)
        };
        if (requestController) options.signal = requestController.signal;
        return fetch(endpointUrl, options).then(function(res){
            if (!res.ok) { var error = new Error('HTTP_' + res.status); error.status = res.status; throw error; }
            return res.json();
        });
    }

    function sendTurnRequest(endpointUrl, extraBody, timeoutMs) {
        if (!endpointUrl || !safeURL(endpointUrl)) {
            addText('bot', 'عنوان خدمة المستشار غير صالح.');
            return Promise.reject(new Error('INVALID_ENDPOINT'));
        }
        if (typeof AbortController !== 'undefined') {
            requestController = new AbortController();
            requestTimeout = setTimeout(function(){ requestController.abort(); }, timeoutMs || REQUEST_TIMEOUT);
        }

        return postChatPayload(endpointUrl, extraBody)
        .catch(function(err){
            if (err && err.status === 403) {
                return refreshNonce().then(function(){ return postChatPayload(endpointUrl, extraBody); });
            }
            throw err;
        })
        .then(function(data){ if (!data || typeof data !== 'object') throw new Error('INVALID_RESPONSE'); return data; })
        .finally(function(){ if (requestTimeout) { clearTimeout(requestTimeout); requestTimeout = null; } requestController = null; });
    }

    function submitTurn(displayUserText, extraBody, endpointUrl) {
        if (!displayUserText || sendBtn.disabled) return;
        clearQuickReplies();
        addText('user', displayUserText);
        var waiting = addText('bot', cfg.assistantName ? 'يعالج ' + String(cfg.assistantName) + ' رسالتك...' : 'جارٍ معالجة رسالتك...'); waiting.classList.add('typing');
        sendBtn.disabled = true; input.disabled = true;

        sendTurnRequest(endpointUrl || cfg.endpoint, extraBody)
        .then(function(data){
            waiting.remove();
            if (data.error) { addText('bot', 'عذراً: ' + String(data.error)); return; }
            if (data.known_context && typeof data.known_context === 'object') {
                knownContext = { type: data.known_context.type || null, known: data.known_context.known || {} };
            }
            if (data.conversation_state && typeof data.conversation_state === 'object') {
                conversationState = data.conversation_state;
            }
            if (data.card_template && typeof data.card_template === 'object') {
                activeCardTemplate = normalizeCardTemplate(data.card_template);
            }
            var reply = String(data.reply || data.message || 'لا يوجد رد');
            addText('bot', reply);
            var catCard = (data.category_card && typeof data.category_card === 'object') ? data.category_card : null;
            if (!catCard && (data.intent === 'CATEGORY_BROWSE' || data.intent === 'CATEGORY_LINK' || data.product_not_found) && data.category_url && data.category_name) {
                catCard = {
                    type: 'category_card',
                    category_id: data.category_id || 0,
                    title: data.category_name,
                    subtitle: data.category_path || data.parent_category_name || '',
                    url: data.category_url,
                    image: data.category_image || '',
                    product_count: typeof data.alternatives_count === 'number' ? data.alternatives_count : 0,
                    cta_label: activeCardTemplate.category_cta_label || 'عرض التصنيف'
                };
            }
            var displayProducts = (Array.isArray(data.products) && data.products.length)
                ? data.products
                : (Array.isArray(data.alternatives) ? data.alternatives : []);
            if (displayProducts.length) addProducts(displayProducts, activeCardTemplate);
            if (catCard) addCategoryCard(catCard, !!data.product_not_found, activeCardTemplate);
            if (data.question && typeof data.question === 'object') {
                addQuickReplies(data.question);
            }
            addHistory(displayUserText, reply);
        })
        .catch(function(err){
            waiting.remove();
            if (err.name === 'AbortError') addText('bot', 'استغرق الاتصال وقتاً أطول من المتوقع. حاول مرة أخرى.');
            else if (err.status === 429) addText('bot', 'تم تجاوز عدد الطلبات المسموح به. يرجى المحاولة لاحقاً.');
            else if (err.status === 403) addText('bot', 'لا يمكن تنفيذ الطلب حالياً بسبب صلاحيات الوصول.');
            else if (err.status === 400) addText('bot', 'تعذر معالجة الرسالة. يرجى التأكد من محتواها والمحاولة مجدداً.');
            else addText('bot', 'تعذر الاتصال بالخادم. يرجى المحاولة مرة أخرى.');
        })
        .finally(function(){ sendBtn.disabled = false; input.disabled = false; input.focus(); });
    }

    function setPendingMedia(dataUri, mimeType) {
        pendingMedia = { dataUri: dataUri, mimeType: mimeType };
        if (mediaThumb) mediaThumb.src = dataUri;
        if (mediaBar) mediaBar.hidden = false;
        if (attachBtn) attachBtn.classList.add('has-media');
        placePanel();
    }

    function clearPendingMedia() {
        pendingMedia = null;
        if (fileInput) fileInput.value = '';
        if (mediaThumb) mediaThumb.src = '';
        if (mediaBar) mediaBar.hidden = true;
        if (attachBtn) attachBtn.classList.remove('has-media');
        if (mediaOrderInput) mediaOrderInput.value = '';
    }

    function compressImageFile(file) {
        return new Promise(function(resolve, reject){
            if (!file || !/^image\/(jpeg|jpg|png|webp)$/i.test(file.type || '')) {
                reject(new Error('UNSUPPORTED_TYPE'));
                return;
            }
            var maxBytes = cfg.maxImageBytes || 2097152;
            var reader = new FileReader();
            reader.onerror = function(){ reject(new Error('READ_ERROR')); };
            reader.onload = function(){
                var src = String(reader.result || '');
                var img = new Image();
                img.onload = function(){
                    var maxDim = 1024;
                    var w = img.naturalWidth || img.width || 0;
                    var h = img.naturalHeight || img.height || 0;
                    if (!w || !h) { reject(new Error('INVALID_DIM')); return; }
                    var scale = Math.min(1, maxDim / Math.max(w, h));
                    var tw = Math.max(1, Math.round(w * scale));
                    var th = Math.max(1, Math.round(h * scale));
                    var canvas = document.createElement('canvas');
                    canvas.width = tw;
                    canvas.height = th;
                    var ctx = canvas.getContext('2d');
                    if (!ctx) { resolve({ dataUri: src, mimeType: file.type }); return; }
                    ctx.drawImage(img, 0, 0, tw, th);
                    var quality = 0.84;
                    var out = canvas.toDataURL('image/jpeg', quality);
                    while (out.length * 0.75 > maxBytes && quality > 0.45) {
                        quality -= 0.12;
                        out = canvas.toDataURL('image/jpeg', quality);
                    }
                    if (out.length * 0.75 > maxBytes) {
                        reject(new Error('TOO_LARGE'));
                        return;
                    }
                    resolve({ dataUri: out, mimeType: 'image/jpeg' });
                };
                img.onerror = function(){ reject(new Error('DECODE_ERROR')); };
                img.src = src;
            };
            reader.readAsDataURL(file);
        });
    }

    function addMediaUserBubble(dataUri, caption) {
        var el = document.createElement('div');
        el.className = 'sa-msg user';
        var img = document.createElement('img');
        img.className = 'sa-msg-thumb';
        img.src = dataUri;
        img.alt = 'صورة مرفقة';
        el.appendChild(img);
        if (caption) {
            var span = document.createElement('div');
            span.textContent = caption;
            el.appendChild(span);
        }
        msgs.appendChild(el);
        msgs.scrollTop = msgs.scrollHeight;
        return el;
    }

    function handleSelectedFile(file) {
        if (!file || sendBtn.disabled) return;
        compressImageFile(file).then(function(res){
            setPendingMedia(res.dataUri, res.mimeType);
            if (input) input.focus();
        }).catch(function(err){
            var code = err && err.message ? err.message : '';
            if (code === 'UNSUPPORTED_TYPE') addText('bot', 'يرجى اختيار صورة بصيغة JPG أو PNG أو WebP فقط.');
            else if (code === 'TOO_LARGE') addText('bot', 'حجم الصورة كبير جداً. يرجى اختيار صورة أصغر.');
            else addText('bot', 'تعذر قراءة الصورة المختارة. حاول بصورة أخرى.');
        });
    }

    if (attachBtn && fileInput) {
        attachBtn.addEventListener('click', function(){
            if (!sendBtn.disabled) fileInput.click();
        });
        fileInput.addEventListener('change', function(){
            if (fileInput.files && fileInput.files[0]) handleSelectedFile(fileInput.files[0]);
        });
    }
    if (mediaClear) {
        mediaClear.addEventListener('click', clearPendingMedia);
    }
    if (mediaModeBtns && mediaModeBtns.length) {
        mediaModeBtns.forEach(function(btn){
            btn.addEventListener('click', function(){
                activeMediaMode = btn.getAttribute('data-mode') || 'auto';
                mediaModeBtns.forEach(function(b){ b.classList.toggle('is-active', b === btn); });
                if (mediaOrderInput) mediaOrderInput.hidden = (activeMediaMode !== 'receipt');
            });
        });
    }
    input.addEventListener('paste', function(e){
        var items = e.clipboardData && e.clipboardData.items ? e.clipboardData.items : [];
        for (var i = 0; i < items.length; i++) {
            if (items[i].type && items[i].type.indexOf('image/') === 0) {
                var pastedFile = items[i].getAsFile();
                if (pastedFile) {
                    e.preventDefault();
                    handleSelectedFile(pastedFile);
                    break;
                }
            }
        }
    });

    function resolveMediaEndpoint() {
        if (cfg.mediaEndpoint && safeURL(cfg.mediaEndpoint)) return cfg.mediaEndpoint;
        if (cfg.endpoint && /\/chat\/?$/.test(cfg.endpoint)) {
            var derived = cfg.endpoint.replace(/\/chat\/?$/, '/chat/media');
            if (safeURL(derived)) return derived;
        }
        return '';
    }

    function submitMediaTurn(mediaObj, captionText, mode, orderId) {
        var mediaEndpoint = resolveMediaEndpoint();
        if (!mediaEndpoint) {
            addText('bot', 'خدمة تحليل الصور غير مفعّلة حالياً.');
            return;
        }
        clearQuickReplies();
        var modeLabel = mode === 'receipt' ? 'إيصال تحويل' : (mode === 'product' ? 'صورة منتج' : 'صورة');
        var historyText = captionText ? ('[' + modeLabel + '] ' + captionText) : ('[' + modeLabel + ']');
        addMediaUserBubble(mediaObj.dataUri, captionText || (mode === 'receipt' ? 'إيصال تحويل مرفق' : 'ابحث لي عن هذا المنتج'));
        clearPendingMedia();

        var waiting = addText('bot', 'جارٍ تحليل الصورة وقراءة التفاصيل...');
        waiting.classList.add('typing');
        sendBtn.disabled = true; input.disabled = true;
        if (attachBtn) attachBtn.disabled = true;

        sendTurnRequest(mediaEndpoint, {
            image_data: mediaObj.dataUri,
            mime_type: mediaObj.mimeType,
            message: captionText || '',
            media_mode: mode || 'auto',
            order_id: orderId || 0
        }, MEDIA_TIMEOUT)
        .then(function(data){
            waiting.remove();
            if (data.error) { addText('bot', 'عذراً: ' + String(data.error)); return; }
            if (data.known_context && typeof data.known_context === 'object') {
                knownContext = { type: data.known_context.type || null, known: data.known_context.known || {} };
            }
            if (data.conversation_state && typeof data.conversation_state === 'object') {
                conversationState = data.conversation_state;
            }
            if (data.card_template && typeof data.card_template === 'object') {
                activeCardTemplate = normalizeCardTemplate(data.card_template);
            }
            var reply = String(data.reply || data.message || 'تم تحليل الصورة');
            addText('bot', reply);
            var displayProducts = (Array.isArray(data.products) && data.products.length) ? data.products : [];
            if (displayProducts.length) addProducts(displayProducts, activeCardTemplate);
            if (data.category_card && typeof data.category_card === 'object') {
                addCategoryCard(data.category_card, false, activeCardTemplate);
            }
            if (data.question && typeof data.question === 'object') {
                addQuickReplies(data.question);
            }
            addHistory(historyText, reply);
        })
        .catch(function(err){
            waiting.remove();
            if (err.name === 'AbortError') addText('bot', 'استغرق تحليل الصورة وقتاً أطول من المتوقع. حاول مرة أخرى.');
            else if (err.status === 429) addText('bot', 'تم تجاوز عدد الطلبات المسموح به. يرجى المحاولة لاحقاً.');
            else if (err.status === 400) addText('bot', 'صيغة الصورة غير مدعومة أو حجمها كبير.');
            else addText('bot', 'تعذر تحليل الصورة حالياً. تأكد من الاتصال وحاول مجدداً.');
        })
        .finally(function(){
            sendBtn.disabled = false;
            input.disabled = false;
            if (attachBtn) attachBtn.disabled = false;
            input.focus();
        });
    }

    form.addEventListener('submit', function(e){
        e.preventDefault();
        if (sendBtn.disabled) return;
        var message = input.value.trim();
        if (message.length > 500) { addText('bot', 'الرسالة طويلة جداً. الحد الأقصى 500 حرف.'); return; }
        if (pendingMedia) {
            var orderIdVal = (mediaOrderInput && !mediaOrderInput.hidden) ? (parseInt(mediaOrderInput.value, 10) || 0) : 0;
            var mediaCopy = pendingMedia;
            var modeCopy = activeMediaMode;
            input.value = '';
            submitMediaTurn(mediaCopy, message, modeCopy, orderIdVal);
            return;
        }
        if (!message) return;
        input.value = '';
        submitTurn(message, { message: message }, cfg.endpoint);
    });

    window.addEventListener('resize', function(){ var r = toggle.getBoundingClientRect(); setPos(r.left, r.top); });

    window.addEventListener('storage', function(e){
        if (e.key === 'sa_wishlist') {
            var buttons = msgs.querySelectorAll('.sa-btn-wish');
            if (buttons.length) {
                buttons.forEach(function(button){
                    var id = button.dataset.productId;
                    var exists = getWishlist().some(function(item){ return String(item.id) === String(id); });
                    button.classList.toggle('is-saved', exists);
                    button.textContent = exists ? 'في رغباتي' : 'رغباتي';
                    button.setAttribute('aria-pressed', exists ? 'true' : 'false');
                });
            }
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPos, { once: true });
    } else {
        initPos();
    }
})();
