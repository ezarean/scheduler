<?php
/**
 * Public landing page.
 * One host  → that host's event types.
 * A team    → host cards (each linking to /u/{username}) + all event types.
 */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$hosts = [];
foreach (Database::fetchAll(
    "SELECT u.id, u.name, u.username, u.job_title, u.bio, u.avatar_path,
            (SELECT COUNT(*) FROM event_types et WHERE et.user_id = u.id AND et.is_active = 1) AS events
       FROM users u WHERE u.is_active = 1 ORDER BY u.role = 'admin' DESC, u.name"
) as $h) {
    if ((int) $h['events'] > 0) {
        $hosts[(int) $h['id']] = $h;
    }
}
$events = $hosts ? Database::fetchAll(
    'SELECT et.* FROM event_types et JOIN users u ON u.id = et.user_id
      WHERE et.is_active = 1 AND u.is_active = 1 ORDER BY et.sort_order, et.title'
) : [];

$isTeam   = count($hosts) > 1;
$single   = !$isTeam && $hosts ? reset($hosts) : null;
$title    = setting('header_title') ?? ($single ? $single['name'] : (string) setting('site_name', 'Book a Meeting'));
$subtitle = setting('header_subtitle') ?? ($isTeam
    ? 'Choose who you would like to meet, or pick a meeting type below.'
    : 'Welcome! Pick a meeting type below to see open times and book in seconds.');

$pageTitle = '';
$wide      = true;
$allowEmbed = true;
$publicCsrf = true;
require APP_DIR . '/views/public_header.php';
?>
<section class="mx-auto max-w-2xl text-center">
    <?php if ($single): ?>
        <div class="mx-auto w-fit rounded-full ring-4 ring-white shadow-xl shadow-brand-600/20"><?= avatar_html($single, 'h-20 w-20 text-2xl') ?></div>
    <?php endif; ?>
    <h1 class="mt-6 text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl"><?= e($title) ?></h1>
    <?php if ($single && $single['job_title']): ?><p class="mt-2 text-sm font-medium text-brand-700"><?= e($single['job_title']) ?></p><?php endif; ?>
    <p class="mt-3 whitespace-pre-line text-base text-slate-500"><?= e($subtitle) ?></p>
</section>

<?php if (!$events): ?>
    <div class="mx-auto mt-12 max-w-md rounded-2xl border border-dashed border-slate-300 bg-white/60 p-10 text-center">
        <p class="text-sm font-medium text-slate-700">No meeting types are available right now.</p>
        <p class="mt-1 text-sm text-slate-500">Please check back soon.</p>
    </div>
<?php else: ?>
    <?php if ($isTeam): ?>
    <section class="mt-12">
        <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-400">Our team</h2>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <?php foreach ($hosts as $h): ?>
            <a href="<?= e(with_embed(user_url((string) $h['username']))) ?>" class="group flex items-center gap-4 rounded-2xl border border-slate-200/80 bg-white p-5 shadow-soft transition hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-lg">
                <?= avatar_html($h, 'h-14 w-14 text-lg') ?>
                <div class="min-w-0 flex-1">
                    <p class="truncate font-semibold text-slate-900"><?= e($h['name']) ?></p>
                    <?php if ($h['job_title']): ?><p class="truncate text-sm text-slate-500"><?= e($h['job_title']) ?></p><?php endif; ?>
                    <p class="mt-1 text-xs font-medium text-brand-600"><?= (int) $h['events'] ?> meeting type<?= (int) $h['events'] === 1 ? '' : 's' ?> →</p>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <h2 class="mb-4 mt-12 text-sm font-semibold uppercase tracking-wide text-slate-400">All meeting types</h2>
    <?php else: ?>
    <div class="mt-12"></div>
    <?php endif; ?>
    <?php $showHost = $isTeam; require APP_DIR . '/views/event_cards.php'; ?>
<?php endif; ?>
<?php require APP_DIR . '/views/public_footer.php'; ?>
