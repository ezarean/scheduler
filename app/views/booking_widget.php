<?php
/**
 * Calendar → time slots → (details form). Driven by assets/js/booking.js.
 * Desktop: one screen, then the form. Phones: Date → Time → Details → Confirm, one step at a time.
 *
 * @var array $widget mode ('book'|'reschedule'|'admin-reschedule'), slug, token?, bookingId?,
 *                    durationMin, submitUrl, title?, heading?, presetTz?
 */
$tzDefault = $widget['presetTz'] ?? host_tz()->getName();
$config = [
    'mode'       => $widget['mode'],
    'slug'       => $widget['slug'],
    'token'      => $widget['token'] ?? null,
    'bookingId'  => $widget['bookingId'] ?? null,
    'duration'   => (int) $widget['durationMin'],
    'daysUrl'    => url('api/available-days.php'),
    'slotsUrl'   => url('api/slots.php'),
    'submitUrl'  => $widget['submitUrl'],
    'hour12'     => setting('time_format', '12h') !== '24h',
    'weekStart'  => setting_int('week_start', 0),
    'hostTz'     => host_tz()->getName(),
    'presetTz'   => $widget['presetTz'] ?? null,
];
?>
<div id="booking-widget" data-config="<?= e(js_value($config)) ?>" class="relative">

    <!-- Phones: sticky summary with progress. Steps are driven by data-at on #booking-widget. -->
    <div data-summary class="bw-summary md:hidden">
        <div class="flex items-center gap-1">
            <button type="button" data-step-back class="bw-back" aria-label="Previous step">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            </button>
            <div class="min-w-0 flex-1">
                <p data-summary-title class="truncate text-sm font-semibold text-slate-900"><?= e($widget['heading'] ?? ($widget['title'] ?? 'Select a date & time')) ?></p>
                <p data-summary-text class="truncate text-xs text-slate-500" aria-live="polite"></p>
            </div>
            <span data-step-count class="flex-none text-xs font-medium text-slate-500"></span>
        </div>
        <div data-progress class="bw-progress" aria-hidden="true"></div>
    </div>

    <!-- STEP 1: date + time -->
    <section data-step="pick" class="bw-fade">
        <h2 class="hidden text-lg font-semibold text-slate-900 md:block"><?= e($widget['title'] ?? 'Select a date & time') ?></h2>

        <div class="grid gap-6 md:mt-5 md:grid-cols-[minmax(0,1fr)_200px]">
            <div data-cal-col>
                <div class="mb-3 flex items-center justify-between">
                    <p data-month-label class="text-sm font-semibold text-slate-800">&nbsp;</p>
                    <div class="flex gap-1">
                        <button type="button" data-prev-month class="bw-nav" aria-label="Previous month">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                        </button>
                        <button type="button" data-next-month class="bw-nav" aria-label="Next month">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                        </button>
                    </div>
                </div>
                <div data-weekdays class="grid grid-cols-7 pb-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-400"></div>
                <div data-days class="grid grid-cols-7 gap-0.5 md:gap-1" role="grid" aria-label="Calendar"></div>
                <p data-cal-msg class="mt-4 hidden rounded-xl bg-rose-50 px-4 py-3 text-center text-sm text-rose-700 md:!hidden" role="alert"></p>
                <p data-no-days class="mt-4 hidden rounded-xl bg-slate-50 px-4 py-3 text-center text-sm text-slate-500">No open times this month. <button type="button" data-jump-next class="font-semibold text-brand-600 hover:underline">Check next month →</button></p>

                <label class="mt-6 block">
                    <span class="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9.004 9.004 0 008.716-6.747M12 21a9.004 9.004 0 01-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 017.843 4.582M12 3a8.997 8.997 0 00-7.843 4.582m15.686 0A11.953 11.953 0 0112 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0121 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0112 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 013 12c0-1.605.42-3.113 1.157-4.418"/></svg>
                        Time zone
                    </span>
                    <select data-tz class="bw-input">
                        <?= timezone_select_options($tzDefault) ?>
                    </select>
                </label>
            </div>

            <div data-slots-panel class="hidden md:block">
                <p data-slots-label class="mb-3 text-sm font-semibold text-slate-800 md:min-h-[20px]"><span class="text-slate-400 font-normal">Pick a day</span></p>
                <div data-slots class="bw-slots grid grid-cols-2 gap-2 md:flex md:max-h-[420px] md:flex-col md:overflow-y-auto md:pr-1"></div>
            </div>
        </div>
    </section>

    <?php if ($widget['mode'] === 'book'): ?>
    <!-- STEP 2: details -->
    <section data-step="form" class="bw-fade hidden">
        <button type="button" data-back class="mb-4 hidden md:inline-flex items-center gap-1.5 rounded-lg text-sm font-medium text-slate-500 hover:text-slate-900">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            Back
        </button>
        <h2 data-form-title class="text-lg font-semibold text-slate-900">Enter your details</h2>
        <p data-chosen class="mt-2 hidden md:inline-flex items-center gap-2 rounded-lg bg-brand-50 px-3 py-1.5 text-sm font-medium text-brand-700"></p>

        <form data-form class="mt-4 grid gap-4 md:mt-6" novalidate>
            <div data-fields class="grid gap-4">
            <?= honeypot_field() ?>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium text-slate-700">Name <span class="text-rose-500">*</span></span>
                    <input name="name" required maxlength="120" autocomplete="name" class="bw-input">
                </label>
                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium text-slate-700">Email <span class="text-rose-500">*</span></span>
                    <input name="email" type="email" required maxlength="190" autocomplete="email" class="bw-input">
                </label>
            </div>
            <label class="block">
                <span class="mb-1.5 block text-sm font-medium text-slate-700">Phone <span class="font-normal text-slate-400">(optional)</span></span>
                <input name="phone" type="tel" maxlength="40" autocomplete="tel" class="bw-input">
            </label>
            <?php foreach ($widget['questions'] ?? [] as $q): $qid = 'q_' . e($q['id']); $req = !empty($q['required']); ?>
            <label class="block">
                <span class="mb-1.5 block text-sm font-medium text-slate-700"><?= e($q['label']) ?> <?= $req ? '<span class="text-rose-500">*</span>' : '<span class="font-normal text-slate-400">(optional)</span>' ?></span>
                <?php if ($q['type'] === 'textarea'): ?>
                    <textarea id="<?= $qid ?>" name="answers[<?= e($q['id']) ?>]" rows="3" maxlength="2000" class="bw-input resize-y" <?= $req ? 'data-required' : '' ?>></textarea>
                <?php elseif ($q['type'] === 'select'): ?>
                    <select id="<?= $qid ?>" name="answers[<?= e($q['id']) ?>]" class="bw-input" <?= $req ? 'data-required' : '' ?>>
                        <option value="">Choose…</option>
                        <?php foreach ((array) ($q['options'] ?? []) as $opt): ?><option value="<?= e($opt) ?>"><?= e($opt) ?></option><?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input id="<?= $qid ?>" name="answers[<?= e($q['id']) ?>]" maxlength="300" class="bw-input" <?= $req ? 'data-required' : '' ?>>
                <?php endif; ?>
            </label>
            <?php endforeach; ?>
            <label class="block">
                <span class="mb-1.5 block text-sm font-medium text-slate-700">Anything to share before the meeting? <span class="font-normal text-slate-400">(optional)</span></span>
                <textarea name="notes" rows="4" maxlength="2000" class="bw-input resize-y"></textarea>
            </label>
            </div>
            <dl data-review class="bw-review"></dl>
            <p data-error class="hidden rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700" role="alert"></p>
            <button type="submit" data-submit class="bw-primary mt-2 w-full sm:w-auto">
                <svg data-spinner class="hidden h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 00-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                <span data-submit-label>Schedule meeting</span>
            </button>
            <p class="text-xs text-slate-400">You'll get a confirmation email with a calendar invite and a link to reschedule or cancel.</p>
        </form>
    </section>
    <?php else: ?>
    <!-- STEP 2: confirm new time -->
    <section data-step="form" class="bw-fade hidden">
        <button type="button" data-back class="mb-4 hidden md:inline-flex items-center gap-1.5 rounded-lg text-sm font-medium text-slate-500 hover:text-slate-900">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            Back
        </button>
        <h2 class="text-lg font-semibold text-slate-900">Confirm the new time</h2>
        <p data-chosen class="mt-3 hidden md:inline-flex items-center gap-2 rounded-lg bg-brand-50 px-3 py-1.5 text-sm font-medium text-brand-700"></p>
        <form data-form class="mt-6">
            <p data-error class="mb-4 hidden rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700" role="alert"></p>
            <button type="submit" data-submit class="bw-primary w-full md:w-auto">
                <svg data-spinner class="hidden h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 00-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                <span data-submit-label>Reschedule</span>
            </button>
        </form>
    </section>
    <?php endif; ?>
</div>
