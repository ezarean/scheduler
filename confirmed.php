<?php
/** Booking confirmation: confirmed.php?token=<manage token>[&download=ics] */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');

$token   = input('token', '', 'get');
guard_token_guessing();
$booking = BookingService::findByToken($token);
if ($booking === null) {
    note_bad_token();
    abort(404, 'We could not find this booking. Please use the link from your confirmation email.');
}
$manageUrl = manage_url($token);
$opts      = ['manage_url' => $manageUrl];
$live      = in_array($booking['status'], ['pending', 'confirmed'], true);

// Apple Calendar / Outlook desktop / other: METHOD:REQUEST adds or updates the
// event; once cancelled, the same link returns METHOD:CANCEL to remove it.
if (input('download', '', 'get') === 'ics') {
    $name = 'meeting-' . in_tz($booking['start_utc'], $booking['client_timezone'])->format('Y-m-d') . ($live ? '' : '-cancelled') . '.ics';
    ics_download($live ? booking_ics($booking, 'REQUEST', 'client', $opts) : booking_ics($booking, 'CANCEL', 'client'), $name);
}
if (!$live) {
    redirect(manage_url($token));
}

$tz          = (string) $booking['client_timezone'];
$pending     = $booking['status'] === 'pending';
$rescheduled = input('rescheduled', '', 'get') === '1';
$host        = (string) ($booking['host_name'] ?? 'Host');
$start       = in_tz($booking['start_utc'], $tz);
$end         = in_tz($booking['end_utc'], $tz);

$pageTitle = $pending ? 'Request sent' : 'Confirmed';
$noIndex   = true;
$allowEmbed = true;
require APP_DIR . '/views/public_header.php';
?>
<div class="mx-auto max-w-xl">
    <div class="rounded-3xl border border-slate-200/80 bg-white p-6 text-center shadow-xl shadow-slate-200/60 sm:p-10">
        <div class="mx-auto grid h-16 w-16 place-items-center rounded-full <?= $pending ? 'bg-amber-100 text-amber-600' : 'bg-emerald-100 text-emerald-600' ?> ring-8 <?= $pending ? 'ring-amber-50' : 'ring-emerald-50' ?>">
            <?php if ($pending): ?>
                <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <?php else: ?>
                <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <?php endif; ?>
        </div>
        <h1 class="mt-6 text-2xl font-bold tracking-tight text-slate-900">
            <?= $pending ? 'Request sent!' : ($rescheduled ? 'Meeting rescheduled' : "You're scheduled") ?>
        </h1>
        <p class="mt-2 text-sm text-slate-500">
            <?= $pending
                ? e($host) . ' will confirm soon. We emailed the details to ' . e($booking['client_email']) . '.'
                : 'A calendar invite has been sent to ' . e($booking['client_email']) . '.' ?>
        </p>

        <div class="mt-8 rounded-2xl border border-slate-100 bg-slate-50/70 p-5 text-left">
            <div class="flex items-start gap-3">
                <span class="mt-1.5 h-3 w-3 flex-none rounded-full" style="background: <?= e($booking['color'] ?? '#4f46e5') ?>"></span>
                <div class="min-w-0">
                    <p class="font-semibold text-slate-900"><?= e($booking['event_title']) ?></p>
                    <p class="text-sm text-slate-500">with <?= e($host) ?></p>
                </div>
            </div>
            <dl class="mt-5 space-y-3 text-sm">
                <div class="flex gap-3">
                    <dt class="sr-only">When</dt>
                    <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
                    <dd class="font-medium text-slate-700">
                        <?= e(fmt_time($start, $tz)) ?> – <?= e(fmt_time($end, $tz)) ?>, <?= e(fmt_date($start, $tz)) ?>
                    </dd>
                </div>
                <div class="flex gap-3">
                    <dt class="sr-only">Timezone</dt>
                    <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9 9 0 100-18 9 9 0 000 18zm0 0c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m-9 9h18"/></svg>
                    <dd class="text-slate-600"><?= e(timezone_label($tz)) ?></dd>
                </div>
                <?php if (!empty($booking['location'])): ?>
                <div class="flex gap-3">
                    <dt class="sr-only">Location</dt>
                    <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
                    <dd class="break-words text-slate-600"><?= location_html($booking['location']) ?></dd>
                </div>
                <?php endif; ?>
            </dl>
            <?php if ($answers = booking_answers($booking)): ?>
            <dl class="mt-5 space-y-2 border-t border-slate-200/70 pt-4 text-sm">
                <?php foreach ($answers as $a): ?>
                <div><dt class="text-xs font-medium text-slate-400"><?= e($a['label']) ?></dt><dd class="whitespace-pre-line text-slate-700"><?= $a['answer'] !== '' ? e($a['answer']) : '—' ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php endif; ?>
        </div>

        <p class="mt-8 text-xs font-semibold uppercase tracking-wide text-slate-400">Add to your calendar</p>
        <?php $links = calendar_links($booking, $token); require APP_DIR . '/views/calendar_buttons.php'; ?>

        <div class="mt-8 border-t border-slate-100 pt-6 text-left">
            <p class="text-sm font-semibold text-slate-800">Need to make a change?</p>
            <p class="mt-1 text-xs text-slate-500">This is your private link to reschedule or cancel. It's also in your email.</p>
            <div class="mt-3 flex gap-2">
                <input id="manageLink" readonly value="<?= e($manageUrl) ?>" class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 font-mono text-xs text-slate-600" onclick="this.select()">
                <button type="button" id="copyManage" class="rounded-xl bg-slate-900 px-4 text-xs font-semibold text-white transition hover:bg-slate-700">Copy</button>
            </div>
            <a href="<?= e($manageUrl) ?>" <?= embed_mode() ? 'target="_blank" rel="noopener"' : '' ?> class="mt-3 inline-flex text-sm font-semibold text-brand-600 hover:underline">Reschedule or cancel →</a>
        </div>
    </div>
</div>
<script>
    document.getElementById('copyManage').addEventListener('click', function () {
        var input = document.getElementById('manageLink'), btn = this;
        input.select();
        (navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.resolve(document.execCommand('copy')))
            .then(function () { btn.textContent = 'Copied ✓'; setTimeout(function () { btn.textContent = 'Copy'; }, 1800); });
    });
</script>
<?php require APP_DIR . '/views/public_footer.php'; ?>
