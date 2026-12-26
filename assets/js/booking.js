/**
 * Booking widget: month calendar → time slots → details / confirm.
 * Phones get one step at a time (Date → Time → Details → Confirm) with a sticky
 * summary, and the phone's Back button moves between steps.
 * Vanilla JS, no dependencies. Config comes from #booking-widget[data-config].
 */
(function () {
    'use strict';

    var root = document.getElementById('booking-widget');
    if (!root) return;

    var cfg = JSON.parse(root.dataset.config);
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf = csrfMeta ? csrfMeta.content : '';

    var $ = function (sel) { return root.querySelector(sel); };
    var el = {
        pick: $('[data-step="pick"]'),
        form: $('[data-step="form"]'),
        monthLabel: $('[data-month-label]'),
        prev: $('[data-prev-month]'),
        next: $('[data-next-month]'),
        weekdays: $('[data-weekdays]'),
        days: $('[data-days]'),
        noDays: $('[data-no-days]'),
        calMsg: $('[data-cal-msg]'),
        jumpNext: $('[data-jump-next]'),
        tz: $('[data-tz]'),
        slotsPanel: $('[data-slots-panel]'),
        slotsLabel: $('[data-slots-label]'),
        slots: $('[data-slots]'),
        back: $('[data-back]'),
        chosen: $('[data-chosen]'),
        theForm: $('[data-form]'),
        error: $('[data-error]'),
        submit: $('[data-submit]'),
        spinner: $('[data-spinner]'),
        summaryText: $('[data-summary-text]'),
        stepCount: $('[data-step-count]'),
        progress: $('[data-progress]'),
        stepBack: $('[data-step-back]'),
        review: $('[data-review]'),
        formTitle: $('[data-form-title]'),
        submitLabel: $('[data-submit-label]')
    };

    // ------------------------------------------------------------------
    // Steps. root[data-at] is the single source of truth; app.css decides
    // what each step shows on a phone.
    // ------------------------------------------------------------------
    var phone = window.matchMedia('(max-width: 767px)');
    var STEPS = cfg.mode === 'book' ? ['date', 'time', 'details', 'confirm'] : ['date', 'time', 'confirm'];
    var STEP_NAMES = { date: 'Date', time: 'Time', details: 'Details', confirm: 'Confirm' };
    var submitText = el.submitLabel ? el.submitLabel.textContent : '';
    var embedded = window.self !== window.top;
    var pushed = 0;

    STEPS.forEach(function () { el.progress.appendChild(document.createElement('span')); });

    function at() { return root.dataset.at || 'date'; }

    function setStep(step, opts) {
        opts = opts || {};
        if (step !== 'date' && !selectedDate) step = 'date';
        if ((step === 'details' || step === 'confirm') && !selectedSlot) step = selectedDate ? 'time' : 'date';
        var before = at();
        root.dataset.at = step;
        document.documentElement.dataset.bwAt = step;       // lets the page hide the event intro after step 1

        var onForm = step === 'details' || step === 'confirm';
        el.pick.classList.toggle('hidden', onForm);
        el.form.classList.toggle('hidden', !onForm);
        if (cfg.mode === 'book') {
            el.formTitle.textContent = step === 'confirm' ? 'Check and confirm' : 'Enter your details';
            el.submitLabel.textContent = step === 'details' && phone.matches ? 'Continue' : submitText;
            if (step === 'confirm') renderReview();
        }

        var i = STEPS.indexOf(step);
        el.stepCount.textContent = (i + 1) + ' of ' + STEPS.length;
        Array.prototype.forEach.call(el.progress.children, function (bar, n) { bar.classList.toggle('is-done', n <= i); });
        el.stepBack.classList.toggle('invisible', i === 0);
        el.summaryText.textContent = onForm ? slotText(true)
            : (step === 'time' ? fmtLongDate(selectedDate) : 'Choose a date');

        if (step === before) return;
        if (phone.matches) {
            if (opts.push && !embedded && window.history.pushState) { history.pushState({ bw: step }, ''); pushed++; }
            var card = root.parentNode;
            var top = window.scrollY + card.getBoundingClientRect().top - (parseInt(getComputedStyle(root).getPropertyValue('--bw-top'), 10) || 0);
            window.scrollTo({ top: Math.max(0, top), behavior: 'auto' });
        } else if (onForm) {
            root.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function stepBack() {
        if (pushed > 0) { history.back(); return; }         // popstate does the rest
        setStep(STEPS[Math.max(0, STEPS.indexOf(at()) - 1)]);
    }
    el.stepBack.addEventListener('click', stepBack);
    window.addEventListener('popstate', function (e) {
        if (!phone.matches && !(e.state && e.state.bw)) return;
        pushed = Math.max(0, pushed - 1);
        hideError();
        setStep(e.state && e.state.bw ? e.state.bw : 'date');
    });
    if (phone.addEventListener) phone.addEventListener('change', function () { setStep(at()); });

    function shortDate(ymd) {
        var p = ymd.split('-');
        return new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' }).format(new Date(Date.UTC(+p[0], +p[1] - 1, +p[2], 12)));
    }
    function slotText(short) {
        var end = new Date(new Date(selectedSlot).getTime() + cfg.duration * 60000).toISOString();
        var day = fmtLongDate(selectedDate);
        return short ? shortDate(selectedDate) + ' · ' + fmtTime(selectedSlot) + ' – ' + fmtTime(end)
            : fmtTime(selectedSlot) + ' – ' + fmtTime(end) + ', ' + day + ' (' + tzName() + ')';
    }

    function renderReview() {
        var val = function (n) { return el.theForm.querySelector('[name="' + n + '"]').value.trim(); };
        var rows = [['When', slotText(true)], ['Time zone', tzName()], ['Name', val('name')], ['Email', val('email')]];
        if (val('phone')) rows.push(['Phone', val('phone')]);
        el.review.innerHTML = '';
        rows.forEach(function (r) {
            var wrap = document.createElement('div');
            var dt = document.createElement('dt'); dt.textContent = r[0];
            var dd = document.createElement('dd'); dd.textContent = r[1];
            wrap.appendChild(dt); wrap.appendChild(dd); el.review.appendChild(wrap);
        });
    }

    // ------------------------------------------------------------------
    // Timezone
    // ------------------------------------------------------------------
    function hasTz(tz) {
        return !!tz && !!el.tz.querySelector('option[value="' + tz.replace(/"/g, '') + '"]');
    }
    var detected = '';
    try { detected = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { /* old browser */ }
    var tz = hasTz(cfg.presetTz) ? cfg.presetTz : (hasTz(detected) ? detected : cfg.hostTz);
    el.tz.value = tz;

    function partsInTz(date, zone) {
        var out = {};
        new Intl.DateTimeFormat('en-US', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' })
            .formatToParts(date).forEach(function (p) { out[p.type] = p.value; });
        return { y: +out.year, m: +out.month, d: +out.day };
    }
    function fmtTime(iso) {
        return new Intl.DateTimeFormat('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit', hour12: cfg.hour12 }).format(new Date(iso));
    }
    function fmtLongDate(ymd) {
        var p = ymd.split('-');
        var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2], 12));
        return new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }).format(d);
    }
    function tzName() {
        try {
            var parts = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'long' }).formatToParts(new Date());
            var n = parts.find(function (p) { return p.type === 'timeZoneName'; });
            return n ? n.value : tz;
        } catch (e) { return tz; }
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------
    var today = partsInTz(new Date(), tz);
    var view = { y: today.y, m: today.m };
    var openDays = new Set();
    var maxDate = null;
    var selectedDate = null;
    var selectedSlot = null;
    var autoAdvanced = 0;
    var cache = {};
    var reqId = 0;

    function extraParams() {
        var q = '';
        if (cfg.token) q += '&token=' + encodeURIComponent(cfg.token);
        if (cfg.bookingId) q += '&booking_id=' + encodeURIComponent(cfg.bookingId);
        return q;
    }

    function getJSON(url) {
        return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (d) { d._status = r.status; return d; }); });
    }

    // ------------------------------------------------------------------
    // Calendar
    // ------------------------------------------------------------------
    var weekdayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    el.weekdays.innerHTML = '';
    for (var i = 0; i < 7; i++) {
        var w = document.createElement('div');
        w.textContent = weekdayNames[(i + cfg.weekStart) % 7];
        el.weekdays.appendChild(w);
    }

    function renderCalendar(loading) {
        var first = new Date(Date.UTC(view.y, view.m - 1, 1));
        el.monthLabel.textContent = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'long', year: 'numeric' }).format(first);
        var daysInMonth = new Date(Date.UTC(view.y, view.m, 0)).getUTCDate();
        var offset = (first.getUTCDay() - cfg.weekStart + 7) % 7;

        el.days.innerHTML = '';
        for (var b = 0; b < offset; b++) el.days.appendChild(document.createElement('div'));

        for (var d = 1; d <= daysInMonth; d++) {
            var ymd = view.y + '-' + pad(view.m) + '-' + pad(d);
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'bw-day';
            btn.textContent = d;
            btn.dataset.date = ymd;
            var isOpen = !loading && openDays.has(ymd);
            if (loading) btn.classList.add('is-loading');
            if (isOpen) {
                btn.classList.add('is-open');
                btn.setAttribute('aria-label', fmtLongDate(ymd) + ', times available');
            } else {
                btn.disabled = true;
            }
            if (ymd === selectedDate) btn.classList.add('is-selected');
            if (view.y === today.y && view.m === today.m && d === today.d) btn.classList.add('is-today');
            el.days.appendChild(btn);
        }

        el.prev.disabled = view.y < today.y || (view.y === today.y && view.m <= today.m);
        var nextFirst = view.y + '-' + pad(view.m) + '-' + pad(daysInMonth);
        el.next.disabled = !!maxDate && nextFirst >= maxDate;
    }

    function loadMonth() {
        var key = tz + '|' + view.y + '-' + view.m;
        var id = ++reqId;
        el.noDays.classList.add('hidden');
        el.calMsg.classList.add('hidden');

        var apply = function (data) {
            if (id !== reqId) return;
            if (!data.ok) { showSlotsMessage(data.error || 'Could not load availability.'); renderCalendar(false); return; }
            cache[key] = data;
            openDays = new Set(data.days);
            maxDate = data.max_date || null;
            renderCalendar(false);

            if (!data.days.length) {
                var canGoNext = !el.next.disabled;
                if (canGoNext && autoAdvanced < 2 && !selectedDate) { autoAdvanced++; shiftMonth(1); return; }
                el.noDays.classList.remove('hidden');
                el.jumpNext.classList.toggle('hidden', !canGoNext);
            }
        };

        if (cache[key]) { apply(cache[key]); return; }
        renderCalendar(true);
        getJSON(cfg.daysUrl + '?slug=' + encodeURIComponent(cfg.slug) + '&year=' + view.y + '&month=' + view.m + '&tz=' + encodeURIComponent(tz) + extraParams())
            .then(apply)
            .catch(function () { if (id === reqId) { renderCalendar(false); showSlotsMessage('Network error. Please check your connection.'); } });
    }

    function shiftMonth(delta) {
        view.m += delta;
        if (view.m > 12) { view.m = 1; view.y++; }
        if (view.m < 1) { view.m = 12; view.y--; }
        loadMonth();
    }

    el.prev.addEventListener('click', function () { autoAdvanced = 99; shiftMonth(-1); });
    el.next.addEventListener('click', function () { autoAdvanced = 99; shiftMonth(1); });
    el.jumpNext.addEventListener('click', function () { autoAdvanced = 99; shiftMonth(1); });

    el.days.addEventListener('click', function (e) {
        var btn = e.target.closest('.bw-day.is-open');
        if (!btn) return;
        selectedDate = btn.dataset.date;
        selectedSlot = null;
        el.days.querySelectorAll('.is-selected').forEach(function (x) { x.classList.remove('is-selected'); });
        btn.classList.add('is-selected');
        loadSlots();
        setStep('time', { push: true });
    });

    el.tz.addEventListener('change', function () {
        tz = el.tz.value;
        today = partsInTz(new Date(), tz);
        selectedDate = null;
        selectedSlot = null;
        el.slots.innerHTML = '';
        el.slotsLabel.innerHTML = '<span class="font-normal text-slate-400">Pick a day</span>';
        setStep('date');
        loadMonth();
    });

    // ------------------------------------------------------------------
    // Slots
    // ------------------------------------------------------------------
    function showSlotsMessage(msg) {
        if (at() === 'date') { el.calMsg.textContent = msg; el.calMsg.classList.remove('hidden'); }   // the times panel is hidden on phones here
        el.slotsPanel.classList.remove('hidden');
        el.slots.innerHTML = '';
        var p = document.createElement('p');
        p.className = 'rounded-xl bg-slate-50 px-3 py-3 text-sm text-slate-500';
        p.textContent = msg;
        el.slots.appendChild(p);
    }

    function loadSlots() {
        el.slotsPanel.classList.remove('hidden');
        el.slotsLabel.textContent = fmtLongDate(selectedDate).replace(/, \d{4}$/, '');
        el.slots.innerHTML = '';
        for (var s = 0; s < 5; s++) {
            var sk = document.createElement('div');
            sk.className = 'h-11 rounded-xl bw-day is-loading';
            sk.style.aspectRatio = 'auto';
            sk.style.maxHeight = 'none';
            el.slots.appendChild(sk);
        }
        var date = selectedDate;
        getJSON(cfg.slotsUrl + '?slug=' + encodeURIComponent(cfg.slug) + '&date=' + date + '&tz=' + encodeURIComponent(tz) + extraParams())
            .then(function (data) {
                if (date !== selectedDate) return;
                if (!data.ok) { showSlotsMessage(data.error || 'Could not load times.'); return; }
                renderSlots(data.slots);
            })
            .catch(function () { showSlotsMessage('Network error. Please try again.'); });
    }

    function renderSlots(slots) {
        el.slots.innerHTML = '';
        if (!slots.length) { showSlotsMessage('No times left on this day. Please pick another date.'); return; }
        slots.forEach(function (iso) {
            var row = document.createElement('div');
            row.className = 'bw-slot-row';
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'bw-slot';
            b.textContent = fmtTime(iso);
            b.dataset.start = iso;
            row.appendChild(b);
            el.slots.appendChild(row);
        });
    }

    el.slots.addEventListener('click', function (e) {
        var next = e.target.closest('.bw-next');
        if (next) { goToForm(); return; }
        var b = e.target.closest('.bw-slot');
        if (!b) return;
        el.slots.querySelectorAll('.bw-next').forEach(function (x) { x.remove(); });
        el.slots.querySelectorAll('.is-picked').forEach(function (x) { x.classList.remove('is-picked'); });
        b.classList.add('is-picked');
        selectedSlot = b.dataset.start;
        if (phone.matches) { goToForm(); return; }          // one tap on phones, no extra "Next"
        var n = document.createElement('button');
        n.type = 'button';
        n.className = 'bw-next';
        n.textContent = 'Next';
        b.parentNode.appendChild(n);
        n.focus();
    });

    // ------------------------------------------------------------------
    // Step 2
    // ------------------------------------------------------------------
    function goToForm() {
        if (!selectedSlot) return;
        el.chosen.innerHTML = '';
        el.chosen.insertAdjacentHTML('afterbegin', '<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>');
        el.chosen.appendChild(document.createTextNode(slotText(false)));
        hideError();
        setStep(cfg.mode === 'book' ? 'details' : 'confirm', { push: true });
        var first = el.theForm.querySelector('input[name="name"]');
        if (first && !phone.matches) setTimeout(function () { first.focus(); }, 60);   // no surprise keyboard on phones
    }

    el.back.addEventListener('click', function () {
        setStep('time');
    });

    function showError(msg) { el.error.textContent = msg; el.error.classList.remove('hidden'); }
    function hideError() { el.error.classList.add('hidden'); }
    function busy(on) {
        el.submit.disabled = on;
        el.spinner.classList.toggle('hidden', !on);
    }

    el.theForm.addEventListener('input', function (e) {
        if (e.target.classList.contains('is-invalid')) { e.target.classList.remove('is-invalid'); hideError(); }
    });

    el.theForm.addEventListener('submit', function (e) {
        e.preventDefault();
        hideError();

        var payload = { slug: cfg.slug, start: selectedSlot, timezone: tz };
        if (cfg.mode === 'book') {
            var fd = new FormData(el.theForm);
            var ok = true;
            ['name', 'email'].forEach(function (f) {
                var input = el.theForm.querySelector('[name="' + f + '"]');
                var bad = !input.value.trim() || (f === 'email' && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(input.value.trim()));
                input.classList.toggle('is-invalid', bad);
                if (bad && ok) { input.focus(); ok = false; }
            });
            if (!ok) { showError('Please fill in your name and a valid email.'); return; }
            var missing = null;
            el.theForm.querySelectorAll('[data-required]').forEach(function (input) {
                var bad = !input.value.trim();
                input.classList.toggle('is-invalid', bad);
                if (bad && !missing) missing = input;
            });
            if (missing) { missing.focus(); showError('Please answer the required questions.'); return; }
            if (phone.matches && at() === 'details') {
                if (document.activeElement) document.activeElement.blur();
                setStep('confirm', { push: true });
                return;
            }
            payload.answers = {};
            fd.forEach(function (v, k) {
                var m = /^answers\[(.+)\]$/.exec(k);
                if (m) payload.answers[m[1]] = v; else payload[k] = v;
            });
        } else {
            if (cfg.token) payload.token = cfg.token;
            if (cfg.bookingId) payload.booking_id = cfg.bookingId;
        }

        busy(true);
        fetch(cfg.submitUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(payload)
        })
            .then(function (r) { return r.json().then(function (d) { d._status = r.status; return d; }); })
            .then(function (data) {
                if (data.ok && data.redirect) {
                    var dest = data.redirect;
                    if (/[?&]embed=1(&|$)/.test(window.location.search)) dest += (dest.indexOf('?') === -1 ? '?' : '&') + 'embed=1';
                    window.location.href = dest; return;
                }
                busy(false);
                showError(data.error || 'Something went wrong. Please try again.');
                if (data._status === 409) {
                    // Slot taken: refresh availability so the user sees reality.
                    cache = {};
                    loadMonth();
                    if (selectedDate) loadSlots();
                    setTimeout(function () { selectedSlot = null; setStep('time'); }, 1800);
                } else if (data._status === 422 && at() === 'confirm' && cfg.mode === 'book') {
                    setStep('details');                      // something in the form needs fixing
                }
            })
            .catch(function () { busy(false); showError('Network error. Your booking was not sent. Please try again.'); });
    });

    setStep('date');
    loadMonth();
})();
