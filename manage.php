<?php
/** Client self-service: /manage/{token} — view, reschedule or cancel. */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');

$token   = input('token', '', 'get');
guard_token_guessing();
$booking = BookingService::findByToken($token);
if ($booking === null) {
    note_bad_token();
    abort(404, 'This link is invalid. Please use the most recent link from your emails.');
}
$self = manage_url($token);

$isLive  = in_array($booking['status'], ['pending', 'confirmed'], true);
$isPast  = strtotime($booking['start_utc'] . ' UTC') <= time();
$canEdit = $isLive && !$isPast;

// ---- Cancel ----------------------------------------------------------
if (is_post()) {
    Csrf::validatePublic();
    if (!$canEdit) {
        flash('error', 'This booking can no longer be changed.');
        redirect($self);
    }
    if (!rate_limit('manage-cancel', 10, 3600)) {
        flash('error', 'Too many attempts. Please try again later.');
        redirect($self);
    }
    try {
        BookingService::cancel((int) $booking['id'], 'client', input('reason'));
        flash('success', 'Your meeting has been cancelled. A confirmation email is on its way.');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$tz     = (string) $booking['client_timezone'];
$host   = (string) ($booking['host_name'] ?? 'Host');
$mode   = $canEdit ? input('action', '', 'get') : '';
$canRebook = !empty($booking['event_slug']) && (int) ($booking['event_active'] ?? 0) === 1;

$pageTitle = 'Manage booking';
$noIndex   = true;
$wide      = $mode === 'reschedule';
$publicCsrf = true;
require APP_DIR . '/views/public_header.php';
?>
<?php if ($mode === 'reschedule'): ?>
<div class="mx-auto max-w-5xl overflow-clip rounded-3xl border border-slate-200/80 bg-white shadow-xl shadow-slate-200/60 lg:grid lg:grid-cols-[320px_minmax(0,1fr)]">
    <aside data-event-aside class="border-b border-slate-100 p-6 sm:p-8 lg:border-b-0 lg:border-r">
        <a href="<?= e($self) ?>" class="mb-6 inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-900">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            Back
        </a>
        <p class="text-sm font-medium text-slate-500"><?= e($host) ?></p>
        <h1 class="mt-1 text-2xl font-bold tracking-tight"><?= e($booking['event_title']) ?></h1>
        <p class="mt-1 text-sm text-slate-500"><?= e(fmt_duration((int) $booking['duration_minutes'])) ?></p>
        <div class="mt-6 rounded-xl bg-slate-50 p-4 text-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Current time</p>
            <p class="mt-1 font-medium text-slate-500 line-through decoration-slate-300"><?= e(fmt_range($booking['start_utc'], $booking['end_utc'], $tz)) ?></p>
        </div>
    </aside>
    <div class="p-3 sm:p-8">
        <?php
        $widget = [
            'mode'        => 'reschedule',
            'slug'        => $booking['event_slug'],
            'token'       => $token,
            'durationMin' => (int) $booking['duration_minutes'],
            'submitUrl'   => url('api/reschedule.php'),
            'title'       => 'Pick a new date & time',
            'presetTz'    => $tz,
        ];
        require APP_DIR . '/views/booking_widget.php';
        ?>
    </div>
</div>
<?php else: ?>
<div class="mx-auto max-w-xl rounded-3xl border border-slate-200/80 bg-white p-6 shadow-xl shadow-slate-200/60 sm:p-10">
    <div class="flex items-center justify-between gap-3">
        <h1 class="text-xl font-bold tracking-tight">Your booking</h1>
        <?= status_badge($isPast && $isLive ? 'confirmed' : $booking['status']) ?>
    </div>

    <div class="mt-6 rounded-2xl border border-slate-100 bg-slate-50/70 p-5">
        <p class="font-semibold text-slate-900"><?= e($booking['event_title']) ?> <span class="font-normal text-slate-500">with <?= e($host) ?></span></p>
        <p class="mt-2 text-sm font-medium <?= $isLive ? 'text-slate-700' : 'text-slate-400 line-through' ?>"><?= e(fmt_range($booking['start_utc'], $booking['end_utc'], $tz)) ?></p>
        <?php if (!empty($booking['location'])): ?><p class="mt-1 text-sm text-slate-500"><?= location_html($booking['location']) ?></p><?php endif; ?>
    </div>

    <?php if ($booking['status'] === 'cancelled'): ?>
        <p class="mt-6 text-sm text-slate-600">This meeting was cancelled<?= $booking['cancelled_by'] === 'admin' ? ' by ' . e($host) : '' ?>.</p>
        <?php if ($booking['cancel_reason']): ?><p class="mt-2 rounded-xl border-l-4 border-slate-200 bg-slate-50 px-4 py-2 text-sm italic text-slate-500"><?= nl2br(e($booking['cancel_reason'])) ?></p><?php endif; ?>
        <p class="mt-4 text-xs text-slate-500">Still in your calendar? <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('confirmed.php', ['token' => $token, 'download' => 'ics'])) ?>">Download the cancellation (.ics)</a> to remove it.</p>
        <?php if ($canRebook): ?><a href="<?= e(booking_url($booking['event_slug'])) ?>" class="bw-primary mt-6 w-full">Book a new time</a><?php endif; ?>
    <?php elseif ($booking['status'] === 'rescheduled'): ?>
        <p class="mt-6 text-sm text-slate-600">This booking was moved to a new time. Please use the link in your most recent email to manage it.</p>
    <?php elseif ($isPast): ?>
        <p class="mt-6 text-sm text-slate-600">This meeting has already taken place.</p>
        <?php if ($canRebook): ?><a href="<?= e(booking_url($booking['event_slug'])) ?>" class="bw-primary mt-6 w-full">Book again</a><?php endif; ?>
    <?php else: ?>
        <div class="mt-6 grid gap-3 sm:grid-cols-2">
            <?php if ($canRebook): ?>
            <a href="<?= e(manage_url($token, ['action' => 'reschedule'])) ?>" class="bw-primary">Reschedule</a>
            <?php endif; ?>
            <button type="button" onclick="document.getElementById('cancelBox').classList.toggle('hidden')" class="inline-flex items-center justify-center rounded-xl border border-rose-200 bg-white px-4 py-3 text-sm font-semibold text-rose-600 transition hover:bg-rose-50 <?= $canRebook ? '' : 'sm:col-span-2' ?>">Cancel meeting</button>
        </div>
        <form id="cancelBox" method="post" action="<?= e($self) ?>" class="mt-5 hidden rounded-2xl border border-rose-100 bg-rose-50/50 p-5">
            <?= Csrf::field() ?>
            <label class="block">
                <span class="mb-1.5 block text-sm font-medium text-slate-700">Reason for cancelling <span class="font-normal text-slate-400">(optional)</span></span>
                <textarea name="reason" rows="3" maxlength="500" class="bw-input" placeholder="Let <?= e($host) ?> know why…"></textarea>
            </label>
            <button class="mt-4 w-full rounded-xl bg-rose-600 px-4 py-3 text-sm font-semibold text-white transition hover:bg-rose-700">Yes, cancel this meeting</button>
        </form>
        <div class="mt-6 border-t border-slate-100 pt-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Add to your calendar</p>
            <?php $links = calendar_links($booking, $token); require APP_DIR . '/views/calendar_buttons.php'; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php
$scripts = $mode === 'reschedule' ? ['js/booking.js'] : [];
require APP_DIR . '/views/public_footer.php';
