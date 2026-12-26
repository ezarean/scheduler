<?php
/** One-click subscribe buttons for a private feed. Variable: $feedUrl (string) */
$feedWebcal  = (string) preg_replace('#^https?://#', 'webcal://', $feedUrl);
$feedOutlook = '/calendar/0/addfromweb/?url=' . rawurlencode($feedUrl) . '&name=' . rawurlencode((string) setting('site_name', 'Bookings'));
?>
<div class="flex flex-wrap gap-2">
    <a class="btn btn-secondary btn-sm" href="<?= e($feedWebcal) ?>"><?= provider_icon('apple') ?>Subscribe in Apple Calendar</a>
    <a class="btn btn-secondary btn-sm" href="https://calendar.google.com/calendar/render?cid=<?= e(rawurlencode($feedWebcal)) ?>" target="_blank" rel="noopener noreferrer"><?= provider_icon('google') ?>Add feed to Google Calendar</a>
    <a class="btn btn-secondary btn-sm" href="https://outlook.live.com<?= e($feedOutlook) ?>" target="_blank" rel="noopener noreferrer"><?= provider_icon('microsoft') ?>Add feed to Outlook</a>
</div>
<p class="mt-2 text-xs text-slate-500">Outlook with a work or school account: <a class="font-semibold text-brand-600 hover:underline" href="https://outlook.office.com<?= e($feedOutlook) ?>" target="_blank" rel="noopener noreferrer">use this link</a>.</p>
