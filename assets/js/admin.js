/**
 * Admin UI helpers (vanilla JS): sidebar, copy buttons, menus, dialogs,
 * confirm prompts, slug generator, weekly availability builder, settings toggles.
 */
(function () {
    'use strict';

    // ---------- Toast ----------
    var toastEl = document.getElementById('toast');
    var toastTimer;
    function toast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.remove('opacity-0', 'translate-y-4');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.classList.add('opacity-0', 'translate-y-4'); }, 2000);
    }
    window.adminToast = toast;

    // ---------- Sidebar (mobile) ----------
    var sidebar = document.querySelector('[data-sidebar]');
    var backdrop = document.querySelector('[data-sidebar-backdrop]');
    function setSidebar(open) {
        if (!sidebar) return;
        sidebar.classList.toggle('-translate-x-full', !open);
        backdrop.classList.toggle('hidden', !open);
        document.body.classList.toggle('overflow-hidden', open);
    }
    document.querySelectorAll('[data-sidebar-open]').forEach(function (b) { b.addEventListener('click', function () { setSidebar(true); }); });
    if (backdrop) backdrop.addEventListener('click', function () { setSidebar(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setSidebar(false); });

    // ---------- Phone keyboard: get the bottom bar out of the way ----------
    var typing = 'input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=color]):not([type=file]), textarea';
    document.addEventListener('focusin', function (e) { if (e.target.matches(typing)) document.documentElement.classList.add('kb-open'); });
    document.addEventListener('focusout', function () { document.documentElement.classList.remove('kb-open'); });

    // ---------- Copy to clipboard ----------
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
        var ta = document.createElement('textarea');
        ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
        document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); } finally { ta.remove(); }
        return Promise.resolve();
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-copy]');
        if (!btn) return;
        e.preventDefault();
        var value = btn.dataset.copy;
        if (value.charAt(0) === '#') { var src = document.querySelector(value); value = src ? (src.value || src.textContent) : ''; }
        copyText(value).then(function () { toast(btn.dataset.copyMsg || 'Link copied'); });
    });

    // ---------- Dropdown menus ----------
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-menu-trigger]');
        document.querySelectorAll('.menu-panel').forEach(function (p) {
            if (!trigger || p !== trigger.parentNode.querySelector('.menu-panel')) p.classList.add('hidden');
        });
        if (trigger) {
            e.preventDefault();
            trigger.parentNode.querySelector('.menu-panel').classList.toggle('hidden');
        }
    });

    // ---------- Dialogs ----------
    document.addEventListener('click', function (e) {
        var opener = e.target.closest('[data-dialog-open]');
        if (opener) {
            var dlg = document.getElementById(opener.dataset.dialogOpen);
            if (!dlg) return;
            // Copy data-* fields from the opener into [data-fill] inputs/text.
            Object.keys(opener.dataset).forEach(function (k) {
                var target = dlg.querySelector('[data-fill="' + k + '"]');
                if (!target) return;
                if ('value' in target && target.tagName !== 'SPAN' && target.tagName !== 'P') target.value = opener.dataset[k];
                else target.textContent = opener.dataset[k];
            });
            Object.keys(opener.dataset).forEach(function (k) {
                var box = dlg.querySelector('[data-fill-check="' + k + '"]');
                if (box) box.checked = opener.dataset[k] === '1';
            });
            dlg.showModal();
            var focus = dlg.querySelector('textarea, input:not([type=hidden])');
            if (focus) setTimeout(function () { focus.focus(); }, 30);
        }
        var closer = e.target.closest('[data-dialog-close]');
        if (closer) closer.closest('dialog').close();
    });
    document.querySelectorAll('dialog.modal').forEach(function (d) {
        d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
    });

    // ---------- Tabs (connection methods) ----------
    document.querySelectorAll('[data-tabs]').forEach(function (box) {
        var tabs = Array.prototype.slice.call(box.querySelectorAll('[role="tab"]'));
        function pick(tab, focus) {
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                document.getElementById(t.getAttribute('aria-controls')).classList.toggle('hidden', !on);
            });
            if (focus) tab.focus();
        }
        tabs.forEach(function (t, i) {
            t.addEventListener('click', function () { pick(t); });
            t.addEventListener('keydown', function (e) {
                var step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
                if (step) { e.preventDefault(); pick(tabs[(i + step + tabs.length) % tabs.length], true); }
            });
        });
        function fromHash() {
            var t = tabs.filter(function (x) { return '#' + x.getAttribute('aria-controls') === location.hash; })[0];
            if (t) { pick(t); box.scrollIntoView({ block: 'start' }); }
        }
        pick(tabs[0]);
        fromHash();
        window.addEventListener('hashchange', fromHash);
    });

    // ---------- Share / embed dialog ----------
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-share]');
        if (!btn) return;
        e.preventDefault();
        var dlg = document.getElementById('shareDialog');
        if (!dlg) return;
        var link = btn.dataset.share;
        var title = btn.dataset.shareTitle || '';
        var sep = link.indexOf('?') === -1 ? '?' : '&';
        var id = 'scheduler-' + Math.random().toString(36).slice(2, 8);
        var embed = '<iframe id="' + id + '" src="' + link + sep + 'embed=1" title="' + title.replace(/"/g, '&quot;') + '" style="width:100%;min-height:680px;border:0" loading="lazy"></iframe>\n' +
            '<script>window.addEventListener("message",function(e){var f=document.getElementById("' + id + '");' +
            'if(f&&e.source===f.contentWindow&&e.data&&e.data.schedulerHeight){f.style.height=e.data.schedulerHeight+"px";}});<\/script>';
        dlg.querySelector('#shareUrl').value = link;
        dlg.querySelector('#shareEmbed').value = embed;
        dlg.querySelector('[data-share-title]').textContent = title;
        dlg.querySelector('[data-share-open]').href = link;
        dlg.querySelector('[data-share-mail]').href = 'mailto:?subject=' + encodeURIComponent('Book a time: ' + title) + '&body=' + encodeURIComponent('You can pick a time that works for you here:\n' + link);
        dlg.showModal();
    });

    // ---------- Confirm before submit ----------
    document.addEventListener('submit', function (e) {
        var msg = e.target.dataset.confirm;
        if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
        var btn = e.target.querySelector('[type=submit], button:not([type=button])');
        if (btn && !e.defaultPrevented) setTimeout(function () { btn.disabled = true; btn.classList.add('opacity-70'); }, 0);
    }, true);

    // ---------- Slug generator ----------
    var title = document.querySelector('[data-slug-source]');
    var slug = document.querySelector('[data-slug-target]');
    var preview = document.querySelector('[data-slug-preview]');
    if (title && slug) {
        var touched = slug.value !== '';
        var make = function (s) {
            return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);
        };
        var update = function () { if (preview) preview.textContent = slug.value || 'your-link'; };
        title.addEventListener('input', function () { if (!touched) { slug.value = make(title.value); update(); } });
        slug.addEventListener('input', function () {
            touched = true;
            slug.value = slug.value.toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/-{2,}/g, '-').slice(0, 80);
            update();
        });
        slug.addEventListener('blur', function () { slug.value = slug.value.replace(/^-+|-+$/g, ''); update(); });
        update();
    }

    // ---------- Color swatches ----------
    document.querySelectorAll('[data-swatch]').forEach(function (sw) {
        sw.addEventListener('click', function () {
            var input = document.querySelector(sw.dataset.swatchTarget);
            input.value = sw.dataset.swatch;
            input.dispatchEvent(new Event('input'));
        });
    });
    document.querySelectorAll('[data-color-input]').forEach(function (input) {
        var paint = function () {
            document.querySelectorAll('[data-swatch-target="#' + input.id + '"]').forEach(function (sw) {
                sw.classList.toggle('ring-2', sw.dataset.swatch.toLowerCase() === input.value.toLowerCase());
            });
        };
        input.addEventListener('input', paint);
        paint();
    });

    // ---------- Weekly availability builder(s) ----------
    document.querySelectorAll('[data-availability]').forEach(function (builder) {
        var prefix = builder.dataset.availability || 'rules';
        var tpl = builder.querySelector('[data-range-template]');

        var addRange = function (day, start, end) {
            var list = day.querySelector('[data-ranges]');
            var node = tpl.content.firstElementChild.cloneNode(true);
            var dow = day.dataset.dow;
            var idx = Date.now() + Math.floor(Math.random() * 100000);
            node.querySelector('[data-start]').name = prefix + '[' + dow + '][' + idx + '][start]';
            node.querySelector('[data-end]').name = prefix + '[' + dow + '][' + idx + '][end]';
            node.querySelector('[data-start]').value = start || '09:00';
            node.querySelector('[data-end]').value = end || '17:00';
            list.appendChild(node);
        };
        var syncDay = function (day) {
            var on = day.querySelector('[data-day-toggle]').checked;
            day.querySelector('[data-ranges]').classList.toggle('hidden', !on);
            day.querySelector('[data-unavailable]').classList.toggle('hidden', on);
            day.querySelector('[data-add]').classList.toggle('invisible', !on);
            day.querySelector('[data-copy-all]').classList.toggle('invisible', !on);
            day.querySelectorAll('[data-ranges] input').forEach(function (i) { i.disabled = !on; });
            if (on && !day.querySelector('[data-ranges] [data-range]')) addRange(day);
        };

        builder.querySelectorAll('[data-day]').forEach(function (day) {
            day.querySelector('[data-day-toggle]').addEventListener('change', function () { syncDay(day); });
            day.querySelector('[data-add]').addEventListener('click', function () {
                var last = Array.prototype.slice.call(day.querySelectorAll('[data-end]')).pop();
                var start = last ? last.value : '09:00';
                var h = Math.min(23, parseInt(start.split(':')[0], 10) + 1);
                addRange(day, start, (h < 10 ? '0' : '') + h + ':' + start.split(':')[1]);
            });
            day.querySelector('[data-copy-all]').addEventListener('click', function () {
                var ranges = Array.prototype.map.call(day.querySelectorAll('[data-range]'), function (r) {
                    return [r.querySelector('[data-start]').value, r.querySelector('[data-end]').value];
                });
                builder.querySelectorAll('[data-day]').forEach(function (other) {
                    if (other === day || !other.querySelector('[data-day-toggle]').checked) return;
                    other.querySelector('[data-ranges]').innerHTML = '';
                    ranges.forEach(function (r) { addRange(other, r[0], r[1]); });
                });
                toast('Copied to all working days');
            });
            syncDay(day);
        });
        builder.addEventListener('click', function (e) {
            var rm = e.target.closest('[data-remove]');
            if (!rm) return;
            var day = rm.closest('[data-day]');
            rm.closest('[data-range]').remove();
            if (!day.querySelector('[data-range]')) { day.querySelector('[data-day-toggle]').checked = false; syncDay(day); }
        });
    });

    // ---------- Event type: schedule mode toggle ----------
    var modeRadios = document.querySelectorAll('input[name="availability_mode"]');
    if (modeRadios.length) {
        var customBox = document.querySelector('[data-custom-schedule]');
        var syncMode = function () {
            var custom = document.querySelector('input[name="availability_mode"]:checked').value === 'custom';
            customBox.classList.toggle('hidden', !custom);
            customBox.querySelectorAll('input[type=time]').forEach(function (i) {
                if (!custom) i.disabled = true;
                else i.disabled = !i.closest('[data-day]').querySelector('[data-day-toggle]').checked;
            });
        };
        modeRadios.forEach(function (r) { r.addEventListener('change', syncMode); });
        syncMode();
    }

    // ---------- Event type: intake questions builder ----------
    var qRoot = document.querySelector('[data-questions]');
    if (qRoot) {
        var qInput = qRoot.querySelector('input[name="questions_json"]');
        var qList = qRoot.querySelector('[data-q-list]');
        var qTpl = qRoot.querySelector('[data-q-template]');
        var questions = [];
        try { questions = JSON.parse(qInput.value || '[]') || []; } catch (e) { questions = []; }

        var serialize = function () {
            var out = [];
            qList.querySelectorAll('[data-q]').forEach(function (card) {
                out.push({
                    id: card.dataset.id,
                    label: card.querySelector('[data-q-label]').value.trim(),
                    type: card.querySelector('[data-q-type]').value,
                    required: card.querySelector('[data-q-required]').checked,
                    options: card.querySelector('[data-q-options]').value.split('\n').map(function (o) { return o.trim(); }).filter(Boolean)
                });
            });
            qInput.value = JSON.stringify(out);
            qRoot.querySelector('[data-q-empty]').classList.toggle('hidden', out.length > 0);
            qRoot.querySelector('[data-q-add]').disabled = out.length >= 10;
        };
        var render = function (q) {
            var card = qTpl.content.firstElementChild.cloneNode(true);
            card.dataset.id = q.id || ('q' + Math.random().toString(36).slice(2, 10));
            card.querySelector('[data-q-label]').value = q.label || '';
            card.querySelector('[data-q-type]').value = q.type || 'text';
            card.querySelector('[data-q-required]').checked = !!q.required;
            card.querySelector('[data-q-options]').value = (q.options || []).join('\n');
            var syncType = function () { card.querySelector('[data-q-options-wrap]').classList.toggle('hidden', card.querySelector('[data-q-type]').value !== 'select'); };
            card.querySelector('[data-q-type]').addEventListener('change', function () { syncType(); serialize(); });
            syncType();
            qList.appendChild(card);
        };
        questions.forEach(render);
        qRoot.querySelector('[data-q-add]').addEventListener('click', function () {
            render({ type: 'text' });
            serialize();
            var cards = qList.querySelectorAll('[data-q]');
            cards[cards.length - 1].querySelector('[data-q-label]').focus();
        });
        qList.addEventListener('input', serialize);
        qList.addEventListener('change', serialize);
        qList.addEventListener('click', function (e) {
            var card = e.target.closest('[data-q]');
            if (!card) return;
            if (e.target.closest('[data-q-remove]')) card.remove();
            if (e.target.closest('[data-q-up]') && card.previousElementSibling) qList.insertBefore(card, card.previousElementSibling);
            if (e.target.closest('[data-q-down]') && card.nextElementSibling) qList.insertBefore(card.nextElementSibling, card);
            serialize();
        });
        qRoot.closest('form').addEventListener('submit', serialize);
        serialize();
    }

    // ---------- Username suggestion (new team member) ----------
    var uSrc = document.querySelector('[data-username-source]');
    var uDst = document.querySelector('[data-username-target]');
    if (uSrc && uDst) {
        var uTouched = uDst.value !== '';
        uDst.addEventListener('input', function () { uTouched = true; });
        uSrc.addEventListener('input', function () {
            if (uTouched) return;
            uDst.value = uSrc.value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60);
        });
    }

    // ---------- Live image preview (logo / avatar) ----------
    document.querySelectorAll('[data-image-input]').forEach(function (input) {
        input.addEventListener('change', function () {
            var f = input.files && input.files[0];
            var target = document.querySelector(input.dataset.imageInput);
            if (!f || !target) return;
            if (f.size > 2 * 1024 * 1024) { toast('That image is larger than 2 MB'); input.value = ''; return; }
            var img = document.createElement('img');
            img.className = (target.dataset.previewClass || 'h-20 w-20 rounded-full') + ' object-cover';
            img.src = URL.createObjectURL(f);
            target.innerHTML = '';
            target.appendChild(img);
        });
    });

    // ---------- Brand color live preview ----------
    var brandInput = document.querySelector('[data-brand-color]');
    if (brandInput) {
        var hexText = document.querySelector('[data-brand-hex]');
        var applyBrand = function (hex) {
            if (!/^#[0-9a-f]{6}$/i.test(hex)) return;
            var r = parseInt(hex.substr(1, 2), 16), g = parseInt(hex.substr(3, 2), 16), b = parseInt(hex.substr(5, 2), 16);
            var mix = function (t, to) { return [r, g, b].map(function (c) { return Math.round(c + (to - c) * t); }).join(' '); };
            var root = document.documentElement.style;
            root.setProperty('--brand-50', mix(0.92, 255)); root.setProperty('--brand-100', mix(0.84, 255));
            root.setProperty('--brand-200', mix(0.68, 255)); root.setProperty('--brand-500', mix(0.18, 255));
            root.setProperty('--brand-600', r + ' ' + g + ' ' + b); root.setProperty('--brand-700', mix(0.16, 0));
        };
        brandInput.addEventListener('input', function () { if (hexText) hexText.value = brandInput.value.toUpperCase(); applyBrand(brandInput.value); });
        if (hexText) hexText.addEventListener('input', function () {
            if (/^#[0-9a-f]{6}$/i.test(hexText.value)) { brandInput.value = hexText.value; applyBrand(hexText.value); }
        });
    }

    // ---------- Override type toggles (blocked dates) ----------
    var typeRadios = document.querySelectorAll('input[name="kind"]');
    if (typeRadios.length) {
        var times = document.querySelector('[data-times]');
        var sync = function () {
            var v = document.querySelector('input[name="kind"]:checked').value;
            times.classList.toggle('hidden', v === 'off');
            times.querySelectorAll('input').forEach(function (i) { i.disabled = v === 'off'; });
            document.querySelectorAll('[data-kind-card]').forEach(function (c) {
                c.classList.toggle('border-brand-500', c.dataset.kindCard === v);
                c.classList.toggle('ring-4', c.dataset.kindCard === v);
            });
        };
        typeRadios.forEach(function (r) { r.addEventListener('change', sync); });
        sync();
    }

    // ---------- SMTP fields toggle ----------
    var transport = document.querySelectorAll('input[name="mail_transport"]');
    if (transport.length) {
        var smtpBox = document.querySelector('[data-smtp]');
        var syncT = function () {
            var isSmtp = document.querySelector('input[name="mail_transport"]:checked').value === 'smtp';
            smtpBox.classList.toggle('hidden', !isSmtp);
        };
        transport.forEach(function (r) { r.addEventListener('change', syncT); });
        syncT();

        var enc = document.querySelector('select[name="smtp_encryption"]');
        var port = document.querySelector('input[name="smtp_port"]');
        if (enc && port) enc.addEventListener('change', function () {
            if (['25', '465', '587', ''].indexOf(port.value) !== -1) port.value = { tls: '587', ssl: '465', none: '25' }[enc.value];
        });
    }

    // ---------- Auto-dismiss flash ----------
    document.querySelectorAll('.flash').forEach(function (f) {
        if (f.className.indexOf('emerald') === -1) return;
        setTimeout(function () { f.style.opacity = '0'; setTimeout(function () { f.remove(); }, 300); }, 4500);
    });
})();
