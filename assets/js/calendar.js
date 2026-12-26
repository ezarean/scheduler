/**
 * Admin calendar: booking slide-over + "block time" dialog.
 * Booking data comes from <script id="calendar-data" type="application/json">.
 * All values are inserted with textContent (never innerHTML) to stay XSS-safe.
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('calendar-data');
    if (!dataEl) return;
    var bookings = JSON.parse(dataEl.textContent || '{}');
    var extEl = document.getElementById('calendar-ext');
    var externals = extEl ? JSON.parse(extEl.textContent || '{}') : {};

    // ---- source filters (remembered per browser when storage is available) ----
    var store = { get: function (k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } },
                  set: function (k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* private mode */ } } };
    var hidden = {};
    try { hidden = JSON.parse(store.get('sched.cal.hidden') || '{}') || {}; } catch (e) { hidden = {}; }
    document.querySelectorAll('[data-cal-filter]').forEach(function (box) {
        var src = box.dataset.calFilter;
        var apply = function () {
            document.documentElement.classList.toggle('cal-hide-' + src, !box.checked);
            // Agenda: drop day headings whose items are all filtered out.
            document.querySelectorAll('[data-agenda-day]').forEach(function (day) {
                var items = Array.prototype.slice.call(day.querySelectorAll('[data-src]'));
                day.classList.remove('hidden');
                day.classList.toggle('hidden', items.length > 0 && !items.some(function (i) { return i.offsetParent !== null; }));
            });
        };
        if (hidden[src]) box.checked = false;
        apply();
        box.addEventListener('change', function () {
            apply();
            if (box.checked) delete hidden[src]; else hidden[src] = 1;
            store.set('sched.cal.hidden', JSON.stringify(hidden));
        });
    });

    var panel = document.querySelector('[data-panel]');
    var backdrop = document.querySelector('[data-panel-backdrop]');
    var q = function (sel) { return panel.querySelector(sel); };
    var show = function (el, on) { el.classList.toggle('hidden', !on); };

    var badge = {
        confirmed: ['Confirmed', 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'bg-emerald-500'],
        pending: ['Pending', 'bg-amber-50 text-amber-700 ring-amber-600/20', 'bg-amber-500'],
        cancelled: ['Cancelled', 'bg-rose-50 text-rose-700 ring-rose-600/20', 'bg-rose-500']
    };

    function openPanel(b) {
        var st = badge[b.status] || badge.confirmed;
        var statusEl = q('[data-p-status]');
        statusEl.innerHTML = '';
        var span = document.createElement('span');
        span.className = 'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ' + st[1];
        var dot = document.createElement('span');
        dot.className = 'h-1.5 w-1.5 rounded-full ' + st[2];
        span.appendChild(dot);
        span.appendChild(document.createTextNode(st[0]));
        statusEl.appendChild(span);

        q('[data-p-client]').textContent = b.client;
        var ev = q('[data-p-event]');
        ev.innerHTML = '';
        var c = document.createElement('span');
        c.className = 'h-2.5 w-2.5 rounded-full';
        c.style.background = /^#[0-9a-f]{6}$/i.test(b.color) ? b.color : '#94a3b8';
        ev.appendChild(c);
        ev.appendChild(document.createTextNode(b.event));

        q('[data-p-when]').textContent = b.when;
        q('[data-p-clientwhen]').textContent = b.clientWhen ? "Client's time: " + b.clientWhen : '';
        q('[data-p-tz]').textContent = '🕒 ' + (b.tzAbbr || '') + ' · ' + (b.tzName || '');
        q('[data-p-clienttz]').textContent = b.clientTz ? 'Client: ' + b.clientTz : '';
        show(q('[data-p-clienttz]'), !!b.clientTz);
        var tune = q('[data-p-tune]');
        show(tune, !!b.tune && b.status !== 'cancelled');
        if (b.tune) {
            q('[data-p-tune-id]').value = b.tune.id;
            q('[data-p-tune-title]').textContent = b.tune.title;
            [['[data-p-tune-before]', b.tune.before], ['[data-p-tune-after]', b.tune.after], ['[data-p-tune-notice]', b.tune.notice]].forEach(function (pair) {
                var sel = q(pair[0]);
                var val = String(pair[1]);
                if (!Array.prototype.some.call(sel.options, function (o) { return o.value === val; })) {
                    var opt = document.createElement('option');
                    opt.value = val; opt.textContent = val + ' min';
                    sel.appendChild(opt);
                }
                sel.value = val;
            });
        }
        var mail = q('[data-p-email]');
        mail.textContent = b.email;
        mail.href = 'mailto:' + b.email;
        q('[data-p-phone]').textContent = b.phone || '—';
        q('[data-p-host]').textContent = b.host;
        show(q('[data-p-host-wrap]'), !!b.showHost);
        q('[data-p-location]').textContent = b.location;
        show(q('[data-p-location-wrap]'), !!b.location);
        q('[data-p-notes]').textContent = b.notes;
        show(q('[data-p-notes-wrap]'), !!b.notes);
        q('[data-p-reason]').textContent = b.cancelReason;
        show(q('[data-p-reason-wrap]'), b.status === 'cancelled' && !!b.cancelReason);

        var ans = q('[data-p-answers]');
        ans.innerHTML = '';
        (b.answers || []).forEach(function (a) {
            var wrap = document.createElement('div');
            var l = document.createElement('p');
            l.className = 'text-xs font-semibold uppercase tracking-wide text-slate-400';
            l.textContent = a.label;
            var v = document.createElement('p');
            v.className = 'mt-1 whitespace-pre-line text-slate-700';
            v.textContent = a.answer || '—';
            wrap.appendChild(l);
            wrap.appendChild(v);
            ans.appendChild(wrap);
        });

        q('[data-p-google]').href = b.urls.google;
        q('[data-p-outlook]').href = b.urls.outlook;
        q('[data-p-office365]').href = b.urls.office365;
        q('[data-p-ics]').href = b.urls.ics;
        q('[data-p-view]').href = b.urls.view;
        q('[data-p-reschedule]').href = b.urls.reschedule;
        panel.querySelectorAll('[data-p-id]').forEach(function (i) { i.value = b.id; });

        show(q('[data-p-confirm]'), b.canConfirm);
        show(q('[data-p-reschedule]'), b.canReschedule);
        show(q('[data-p-cancel]'), b.canCancel);
        show(q('[data-p-cancel-form]'), false);

        panel.classList.remove('translate-x-full');
        backdrop.classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
        setTimeout(function () { q('[data-panel-close]').focus(); }, 50);
    }

    function closePanel() {
        panel.classList.add('translate-x-full');
        backdrop.classList.add('hidden');
        document.body.classList.remove('overflow-hidden');
    }

    q('[data-panel-close]').addEventListener('click', closePanel);
    backdrop.addEventListener('click', closePanel);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closePanel(); });
    q('[data-p-cancel]').addEventListener('click', function () {
        show(q('[data-p-cancel-form]'), true);
        q('[data-p-cancel-form] textarea').focus();
    });
    q('[data-p-cancel-hide]').addEventListener('click', function () { show(q('[data-p-cancel-form]'), false); });

    // ---- external event dialog ----
    var extDlg = document.getElementById('extDialog');
    function openExt(x) {
        var d = function (sel) { return extDlg.querySelector(sel); };
        d('[data-x-color]').style.background = /^#[0-9a-f]{6}$/i.test(x.color) ? x.color : '#64748b';
        d('[data-x-provider]').textContent = x.provider;
        d('[data-x-calendar]').textContent = x.calendar ? '· ' + x.calendar : '';
        d('[data-x-title]').textContent = x.title;
        d('[data-x-when]').textContent = x.when;
        d('[data-x-tz]').textContent = x.tz;
        d('[data-x-owner]').textContent = x.owner;
        show(d('[data-x-owner-wrap]'), !!x.owner);
        d('[data-x-location]').textContent = x.location;
        show(d('[data-x-location-wrap]'), !!x.location);
        var st = d('[data-x-status]');
        if (x.free) { st.textContent = 'Marked as free: this event does not block bookings.'; st.className = 'mt-4 rounded-xl bg-slate-50 px-3 py-2 text-xs text-slate-600'; }
        else if (x.blocks) { st.textContent = 'Busy: overlapping booking times are hidden from clients.'; st.className = 'mt-4 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800'; }
        else { st.textContent = 'Shown for reference only: conflict checking is off for this calendar.'; st.className = 'mt-4 rounded-xl bg-slate-50 px-3 py-2 text-xs text-slate-600'; }
        var m = d('[data-x-manage]');
        m.href = x.manage || '#';
        show(m, !!x.manage);
        extDlg.showModal();
    }

    // ---- clicks ----
    var dialog = document.getElementById('overrideDialog');
    document.addEventListener('click', function (e) {
        var ex = e.target.closest('[data-ext]');
        if (ex) {
            e.stopPropagation();
            var x = externals[ex.dataset.ext];
            if (x && extDlg) openExt(x);
            return;
        }
        var bk = e.target.closest('[data-booking]');
        if (bk) {
            e.stopPropagation();
            var b = bookings[bk.dataset.booking];
            if (b) openPanel(b);
            return;
        }
        var add = e.target.closest('[data-add-override]');
        if (add && dialog && !e.target.closest('a')) {
            var date = add.dataset.addOverride;
            dialog.querySelector('[name="date_from"]').value = date;
            dialog.querySelector('[name="date_to"]').value = '';
            dialog.showModal();
        }
    });
})();
