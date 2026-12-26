<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$tz       = host_tz();
$dayStart = new DateTimeImmutable('today', $tz);
$dayEnd   = $dayStart->modify('+1 day');
$todayFrom = db_dt($dayStart);
$todayTo   = db_dt($dayEnd);

$scope = scope_user_id(true);               // staff: own; Super Admin: whole team or ?user=
$uf    = $scope ? ' AND b.user_id = ' . (int) $scope : '';
$sel   = BookingService::SELECT;

$stats = [
    'today'     => (int) Database::value("SELECT COUNT(*) FROM bookings b WHERE b.status IN ('pending','confirmed') AND b.start_utc >= ? AND b.start_utc < ?{$uf}", [$todayFrom, $todayTo]),
    'upcoming'  => (int) Database::value("SELECT COUNT(*) FROM bookings b WHERE b.status IN ('pending','confirmed') AND b.start_utc > UTC_TIMESTAMP(){$uf}"),
    'pending'   => (int) Database::value("SELECT COUNT(*) FROM bookings b WHERE b.status = 'pending' AND b.start_utc > UTC_TIMESTAMP(){$uf}"),
    'cancelled' => (int) Database::value("SELECT COUNT(*) FROM bookings b WHERE b.status = 'cancelled' AND b.updated_at >= (UTC_TIMESTAMP() - INTERVAL 30 DAY){$uf}"),
];

$today       = Database::fetchAll("{$sel} WHERE b.status IN ('pending','confirmed') AND b.start_utc >= ? AND b.start_utc < ?{$uf} ORDER BY b.start_utc", [$todayFrom, $todayTo]);
$upcoming    = Database::fetchAll("{$sel} WHERE b.status IN ('pending','confirmed') AND b.start_utc >= ?{$uf} ORDER BY b.start_utc LIMIT 6", [$todayTo]);
$pendingList = Database::fetchAll("{$sel} WHERE b.status = 'pending' AND b.start_utc > UTC_TIMESTAMP(){$uf} ORDER BY b.start_utc LIMIT 5");
$events      = Database::fetchAll('SELECT id, title, slug, color, duration_minutes, is_active FROM event_types' . ($scope ? ' WHERE user_id = ' . (int) $scope : '') . ' ORDER BY sort_order, title');
$rulesCount  = (int) Database::value('SELECT COUNT(*) FROM availability_rules WHERE user_id = ?', [(int) Auth::id()]);
$me          = Auth::user();
$teamView    = Auth::isAdmin() && $scope === null && count(team_users()) > 1;

$host         = (string) ($me['name'] ?? 'there');
$hour         = (int) (new DateTimeImmutable('now', $tz))->format('G');
$greeting     = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$pageTitle    = $greeting . ', ' . explode(' ', $host)[0];
$pageSubtitle = (new DateTimeImmutable('now', $tz))->format('l, F j') . ' · ' . timezone_label($tz->getName());
$active       = 'dashboard';
$myPage = !empty($me['username']) ? user_url($me['username']) : url();
$headerActions = user_filter_html($scope) . '<button type="button" class="btn btn-secondary" data-copy="' . e($myPage) . '">'
    . '<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244"/></svg>Copy booking link</button>'
    . '<a class="btn btn-primary" href="' . e(url('admin/event-types.php', ['action' => 'new'])) . '">+ New event type</a>';

/** One compact booking row for dashboard lists. */
function dash_row(array $b, bool $showDate = false): string
{
    global $teamView;
    $html = '<a href="' . e(url('admin/bookings.php', ['view' => (int) $b['id']])) . '" class="flex items-center gap-4 rounded-xl px-3 py-3 transition hover:bg-slate-50">'
          . '<div class="w-20 flex-none text-sm">'
          . ($showDate ? '<p class="text-xs font-semibold uppercase text-slate-400">' . e(in_tz($b['start_utc'])->format('D, M j')) . '</p>' : '')
          . '<p class="font-semibold text-slate-900">' . e(fmt_time($b['start_utc'])) . '</p></div>'
          . '<span class="h-9 w-1 flex-none rounded-full" style="background:' . e($b['color'] ?? '#94a3b8') . '"></span>'
          . '<div class="min-w-0 flex-1"><p class="truncate text-sm font-semibold text-slate-900">' . e($b['client_name']) . '</p>'
          . '<p class="truncate text-xs text-slate-500">' . e($b['event_title']) . ' · ' . e(fmt_duration((int) $b['duration_minutes'])) . ($teamView ? ' · with ' . e((string) $b['host_name']) : '') . '</p></div>'
          . status_badge($b['status']) . '</a>';
    return $html;
}

require APP_DIR . '/views/admin_header.php';
?>

<?php if (Auth::isAdmin() && (is_file(ROOT_DIR . '/install.php') || is_file(ROOT_DIR . '/upgrade.php') || is_file(ROOT_DIR . '/upgrade_v3.php'))): ?>
<div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
    <strong>Security:</strong> please delete <?= implode(' and ', array_map(static fn ($f) => '<code>' . $f . '</code>', array_filter(['install.php', 'upgrade.php', 'upgrade_v3.php'], static fn ($f) => is_file(ROOT_DIR . '/' . $f)))) ?> from your server (they are locked, but should not stay online).
</div>
<?php endif; ?>
<?php if (!TwoFactor::isEnabled($me) && Prefs::get((int) $me['id'], 'hide_2fa_banner') !== '1'): ?>
<div class="mb-6 flex flex-col gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-soft sm:flex-row sm:items-center" data-2fa-banner>
    <span class="grid h-10 w-10 flex-none place-items-center rounded-xl bg-brand-50 text-brand-600"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z"/></svg></span>
    <div class="flex-1"><p class="text-sm font-semibold text-slate-900">Recommended: Enable 2FA to protect your account</p><p class="text-sm text-slate-500">A code from your phone keeps others out, even if they know your password.</p></div>
    <div class="flex flex-none items-center gap-2">
        <a href="<?= e(url('admin/security.php')) ?>" class="btn btn-primary btn-sm">Set Up 2FA</a>
        <form method="post" action="<?= e(url('admin/security.php')) ?>"><?= Csrf::field() ?><input type="hidden" name="action" value="dismiss_banner"><button class="btn btn-ghost btn-sm">Dismiss</button></form>
    </div>
</div>
<?php endif; ?>
<?php if (!$rulesCount || !$events): ?>
<div class="mb-6 flex flex-col gap-3 rounded-2xl border border-brand-200 bg-brand-50 p-5 sm:flex-row sm:items-center">
    <div class="flex-1">
        <p class="text-sm font-semibold text-brand-900">Finish setting up</p>
        <p class="text-sm text-brand-800"><?= !$events ? 'Create your first event type' : 'Set your weekly hours' ?> so clients can start booking.</p>
    </div>
    <a href="<?= e(url(!$events ? 'admin/event-types.php?action=new' : 'admin/availability.php')) ?>" class="btn btn-primary"><?= !$events ? 'Create event type' : 'Set availability' ?></a>
</div>
<?php endif; ?>

<!-- Metrics -->
<div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
    <?php
    $cards = [
        ['Today', $stats['today'], 'meetings today', 'text-brand-600 bg-brand-50', 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5', 'admin/bookings.php?tab=upcoming'],
        ['Upcoming', $stats['upcoming'], 'scheduled ahead', 'text-sky-600 bg-sky-50', 'M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z', 'admin/bookings.php?tab=upcoming'],
        ['Pending', $stats['pending'], 'awaiting approval', 'text-amber-600 bg-amber-50', 'M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z', 'admin/bookings.php?tab=pending'],
        ['Cancelled', $stats['cancelled'], 'in the last 30 days', 'text-rose-600 bg-rose-50', 'M9.75 9.75l4.5 4.5m0-4.5l-4.5 4.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z', 'admin/bookings.php?tab=cancelled'],
    ];
    foreach ($cards as [$label, $value, $hint, $tone, $icon, $href]): ?>
    <a href="<?= e(url($href)) ?>" class="card group p-5 transition hover:-translate-y-0.5 hover:shadow-soft">
        <div class="flex items-center justify-between">
            <p class="text-sm font-medium text-slate-500"><?= e($label) ?></p>
            <span class="grid h-9 w-9 place-items-center rounded-xl <?= $tone ?>">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $icon ?>"/></svg>
            </span>
        </div>
        <p class="mt-3 text-3xl font-bold tracking-tight text-slate-900"><?= $value ?></p>
        <p class="mt-1 text-xs text-slate-500"><?= e($hint) ?></p>
    </a>
    <?php endforeach; ?>
</div>

<div class="mt-8 grid gap-6 lg:grid-cols-3">
    <div class="space-y-6 lg:col-span-2">
        <?php if ($pendingList): ?>
        <section class="card border-amber-200 p-5">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-base font-semibold">Needs your approval</h2>
                <a class="text-sm font-medium text-brand-600 hover:underline" href="<?= e(url('admin/bookings.php?tab=pending')) ?>">View all</a>
            </div>
            <div class="-mx-3 divide-y divide-slate-100">
                <?php foreach ($pendingList as $b) echo dash_row($b, true); ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="card p-5">
            <h2 class="mb-3 text-base font-semibold">Today's schedule</h2>
            <?php if (!$today): ?>
                <div class="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-500">No meetings today. Enjoy the focus time ✨</div>
            <?php else: ?>
                <div class="-mx-3 divide-y divide-slate-100"><?php foreach ($today as $b) echo dash_row($b); ?></div>
            <?php endif; ?>
        </section>

        <section class="card p-5">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-base font-semibold">Coming up</h2>
                <a class="text-sm font-medium text-brand-600 hover:underline" href="<?= e(url('admin/bookings.php')) ?>">All bookings</a>
            </div>
            <?php if (!$upcoming): ?>
                <div class="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm text-slate-500">Nothing scheduled yet. Share your booking link to get started.</div>
            <?php else: ?>
                <div class="-mx-3 divide-y divide-slate-100"><?php foreach ($upcoming as $b) echo dash_row($b, true); ?></div>
            <?php endif; ?>
        </section>
    </div>

    <div class="space-y-6">
        <section class="card p-5">
            <h2 class="text-base font-semibold">Your booking page</h2>
            <p class="mt-1 text-xs text-slate-500">Share this link so clients can pick any of your meeting types.</p>
            <div class="mt-3 flex gap-2">
                <input id="mainLink" readonly value="<?= e($myPage) ?>" class="field min-w-0 flex-1 bg-slate-50 font-mono text-xs">
                <button class="btn btn-secondary btn-sm" data-copy="#mainLink">Copy</button>
            </div>
            <button type="button" class="mt-3 inline-flex items-center gap-1.5 text-xs font-semibold text-brand-600 hover:underline" data-share="<?= e($myPage) ?>" data-share-title="<?= e($adminUserName ?? (Auth::user()['name'] ?? 'My booking page')) ?>">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 6.75L22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3l-4.5 16.5"/></svg>Share &amp; embed on your website</button>
        </section>

        <section class="card p-5">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-base font-semibold">Event types</h2>
                <a class="text-sm font-medium text-brand-600 hover:underline" href="<?= e(url('admin/event-types.php')) ?>">Manage</a>
            </div>
            <ul class="space-y-1">
                <?php foreach ($events as $ev): ?>
                <li class="flex items-center gap-3 rounded-xl px-2 py-2 hover:bg-slate-50">
                    <span class="h-2.5 w-2.5 flex-none rounded-full" style="background: <?= e($ev['color']) ?>"></span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium <?= $ev['is_active'] ? 'text-slate-800' : 'text-slate-400' ?>"><?= e($ev['title']) ?></p>
                        <p class="text-xs text-slate-400"><?= e(fmt_duration((int) $ev['duration_minutes'])) ?><?= $ev['is_active'] ? '' : ' · inactive' ?></p>
                    </div>
                    <?php if ($ev['is_active']): ?>
                    <button class="btn btn-ghost btn-sm" data-copy="<?= e(booking_url($ev['slug'])) ?>" title="Copy link">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.666 3.888A2.25 2.25 0 0013.5 2.25h-3c-1.03 0-1.9.693-2.166 1.638m7.332 0c.055.194.084.4.084.612v0a.75.75 0 01-.75.75H9a.75.75 0 01-.75-.75v0c0-.212.03-.418.084-.612m7.332 0c.646.049 1.288.11 1.927.184 1.1.128 1.907 1.077 1.907 2.185V19.5a2.25 2.25 0 01-2.25 2.25H6.75A2.25 2.25 0 014.5 19.5V6.257c0-1.108.806-2.057 1.907-2.185a48.208 48.208 0 011.927-.184"/></svg>
                    </button>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
                <?php if (!$events): ?><li class="text-sm text-slate-500">No event types yet.</li><?php endif; ?>
            </ul>
        </section>

        <section class="card p-5">
            <h2 class="text-base font-semibold">Quick links</h2>
            <div class="mt-3 grid gap-2 text-sm">
                <a class="flex items-center justify-between rounded-xl border border-slate-100 px-3 py-2.5 font-medium text-slate-700 hover:border-slate-200 hover:bg-slate-50" href="<?= e(url('admin/availability.php')) ?>">Edit weekly hours <span class="text-slate-400">→</span></a>
                <a class="flex items-center justify-between rounded-xl border border-slate-100 px-3 py-2.5 font-medium text-slate-700 hover:border-slate-200 hover:bg-slate-50" href="<?= e(url('admin/blocked-dates.php')) ?>">Block a vacation <span class="text-slate-400">→</span></a>
                <a class="flex items-center justify-between rounded-xl border border-slate-100 px-3 py-2.5 font-medium text-slate-700 hover:border-slate-200 hover:bg-slate-50" href="<?= e(url('admin/calendar.php')) ?>">Open calendar <span class="text-slate-400">→</span></a>
                <a class="flex items-center justify-between rounded-xl border border-slate-100 px-3 py-2.5 font-medium text-slate-700 hover:border-slate-200 hover:bg-slate-50" href="<?= e(url('admin/profile.php#feed')) ?>">My calendar feed <span class="text-slate-400">→</span></a>
            </div>
        </section>
    </div>
</div>

<?php require APP_DIR . '/views/admin_footer.php'; ?>
