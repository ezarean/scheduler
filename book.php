<?php
/** Booking page: /book/{slug} (or book.php?slug=...) */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$event = SlotService::findEvent(input('slug', '', 'get'));
if ($event === null) {
    abort(404, 'This meeting type does not exist or is no longer available.');
}
$hostUser = Database::fetch('SELECT id, name, username, job_title, avatar_path FROM users WHERE id = ?', [(int) $event['user_id']]);
$host     = (string) ($hostUser['name'] ?? 'Host');

$pageTitle = $event['title'];
$wide      = true;
$allowEmbed = true;
$publicCsrf = true;
require APP_DIR . '/views/public_header.php';
?>
<div class="mx-auto max-w-5xl overflow-clip rounded-3xl border border-slate-200/80 bg-white shadow-xl shadow-slate-200/60 lg:grid lg:grid-cols-[340px_minmax(0,1fr)]">
    <!-- Left: event details -->
    <aside data-event-aside class="relative border-b border-slate-100 px-5 pb-4 pt-5 sm:p-8 lg:border-b-0 lg:border-r">
        <span class="absolute inset-x-0 top-0 h-1.5 lg:inset-y-0 lg:left-0 lg:right-auto lg:h-auto lg:w-1.5" style="background: <?= e($event['color']) ?>"></span>
        <a href="<?= e(with_embed(url())) ?>" class="mb-3 inline-flex min-h-[44px] items-center gap-1.5 text-sm font-medium text-slate-500 transition sm:mb-6 sm:min-h-0 hover:text-slate-900">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            All meeting types
        </a>
        <a href="<?= e(with_embed($hostUser && $hostUser['username'] ? user_url($hostUser['username']) : url())) ?>" class="flex items-center gap-3">
            <?= avatar_html($hostUser, 'h-11 w-11 text-sm') ?>
            <span class="min-w-0">
                <span class="block text-sm font-semibold text-slate-700"><?= e($host) ?></span>
                <?php if (!empty($hostUser['job_title'])): ?><span class="block truncate text-xs text-slate-500"><?= e($hostUser['job_title']) ?></span><?php endif; ?>
            </span>
        </a>
        <h1 class="mt-3 text-xl sm:mt-4 sm:text-2xl font-bold tracking-tight text-slate-900"><?= e($event['title']) ?></h1>
        <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-2 text-sm sm:mt-5 sm:block sm:space-y-3 font-medium text-slate-600">
            <li class="flex items-center gap-3">
                <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <?= e(fmt_duration((int) $event['duration_minutes'])) ?>
            </li>
            <?php $place = $event['location'] ?: meeting_label((int) $event['auto_meet']); if ($place !== ''): ?>
            <li class="flex items-start gap-3">
                <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
                <span class="break-words"><?= e($place) ?></span>
            </li>
            <?php endif; ?>
            <?php if ((int) $event['requires_confirmation'] === 1): ?>
            <li class="flex items-center gap-3">
                <svg class="h-5 w-5 flex-none text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                Requires confirmation
            </li>
            <?php endif; ?>
        </ul>
        <?php if ($event['description']): ?>
            <div class="mt-3 line-clamp-3 whitespace-pre-line text-sm sm:mt-6 sm:line-clamp-none sm:border-t sm:border-slate-100 sm:pt-6 leading-relaxed text-slate-600"><?= e($event['description']) ?></div>
        <?php endif; ?>
    </aside>

    <!-- Right: calendar → slots → form -->
    <div class="p-3 sm:p-8">
        <?php
        $widget = [
            'mode'        => 'book',
            'heading'     => $event['title'],
            'slug'        => $event['slug'],
            'durationMin' => (int) $event['duration_minutes'],
            'submitUrl'   => url('api/create-booking.php'),
            'questions'   => BookingService::questions($event),
        ];
        require APP_DIR . '/views/booking_widget.php';
        ?>
    </div>
</div>
<?php
$scripts = ['js/booking.js'];
require APP_DIR . '/views/public_footer.php';
