<?php
/** Public host page: /u/{username} — one team member's active event types. */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$username = strtolower(input('username', '', 'get'));
$host = valid_username($username)
    ? Database::fetch('SELECT id, name, username, job_title, bio, avatar_path FROM users WHERE username = ? AND is_active = 1', [$username])
    : null;
if ($host === null) {
    abort(404, 'This page does not exist.');
}

$events = Database::fetchAll('SELECT * FROM event_types WHERE user_id = ? AND is_active = 1 ORDER BY sort_order, title', [(int) $host['id']]);
$hosts  = [(int) $host['id'] => $host];

$pageTitle = $host['name'];
$wide      = true;
$allowEmbed = true;
$publicCsrf = true;
require APP_DIR . '/views/public_header.php';
?>
<section class="mx-auto max-w-2xl text-center">
    <div class="mx-auto w-fit rounded-full ring-4 ring-white shadow-xl shadow-brand-600/20"><?= avatar_html($host, 'h-24 w-24 text-3xl') ?></div>
    <h1 class="mt-6 text-3xl font-bold tracking-tight text-slate-900"><?= e($host['name']) ?></h1>
    <?php if ($host['job_title']): ?><p class="mt-2 text-sm font-medium text-brand-700"><?= e($host['job_title']) ?></p><?php endif; ?>
    <?php if ($host['bio']): ?><p class="mx-auto mt-4 max-w-xl whitespace-pre-line text-base leading-relaxed text-slate-500"><?= e($host['bio']) ?></p><?php endif; ?>
</section>

<?php if (!$events): ?>
    <div class="mx-auto mt-12 max-w-md rounded-2xl border border-dashed border-slate-300 bg-white/60 p-10 text-center">
        <p class="text-sm font-medium text-slate-700"><?= e($host['name']) ?> has no open meeting types right now.</p>
        <a href="<?= e(with_embed(url())) ?>" class="mt-3 inline-block text-sm font-semibold text-brand-600 hover:underline">See everyone →</a>
    </div>
<?php else: ?>
    <div class="mt-12"><?php $showHost = false; require APP_DIR . '/views/event_cards.php'; ?></div>
<?php endif; ?>
<?php require APP_DIR . '/views/public_footer.php'; ?>
