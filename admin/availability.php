<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

// Staff: always themselves. Super Admin: any team member (?user=ID).
$userId = (int) scope_user_id(false);
$owner  = team_users()[$userId] ?? Auth::user();
$self   = url('admin/availability.php', Auth::isAdmin() && $userId !== Auth::id() ? ['user' => $userId] : []);

if (is_post()) {
    Csrf::validate();
    [$rows, $errors] = parse_weekly_rules($_POST['rules'] ?? []);
    if ($errors) {
        foreach ($errors as $msg) {
            flash('error', $msg);
        }
        redirect($self);
    }
    Database::transaction(function () use ($rows, $userId): void {
        Database::execute('DELETE FROM availability_rules WHERE user_id = ?', [$userId]);
        foreach ($rows as [$dow, $s, $e]) {
            Database::insert('availability_rules', ['user_id' => $userId, 'day_of_week' => $dow, 'start_time' => $s, 'end_time' => $e]);
        }
    });
    flash('success', 'Weekly hours saved' . ($userId !== Auth::id() ? ' for ' . $owner['name'] : '') . '.');
    redirect($self);
}

$dbRules = Database::fetchAll('SELECT day_of_week, start_time, end_time FROM availability_rules WHERE user_id = ? ORDER BY start_time', [$userId]);
$totalHours = 0;
foreach ($dbRules as $r) {
    $end = str_starts_with($r['end_time'], '24:') ? 86400 : strtotime('1970-01-01 ' . $r['end_time'] . ' UTC');
    $totalHours += ($end - strtotime('1970-01-01 ' . $r['start_time'] . ' UTC')) / 3600;
}
$customEvents = Database::fetchAll("SELECT id, title FROM event_types WHERE user_id = ? AND availability_mode = 'custom' ORDER BY title", [$userId]);

$pageTitle    = 'Availability';
$pageSubtitle = ($userId !== Auth::id() ? $owner['name'] . "'s" : 'Your') . ' default weekly hours, in ' . timezone_label(user_tz($owner)->getName()) . '.';
$active       = 'availability';
$headerActions = user_filter_html($userId, false) . '<a class="btn btn-secondary" href="' . e(url('admin/blocked-dates.php', Auth::isAdmin() ? ['user' => $userId] : [])) . '">Date overrides</a>';
require APP_DIR . '/views/admin_header.php';
?>
<form method="post" action="<?= e($self) ?>" class="grid gap-6 lg:grid-cols-3">
    <?= Csrf::field() ?>
    <section class="card lg:col-span-2">
        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
            <h2 class="text-base font-semibold">Default weekly hours</h2>
            <span class="text-xs font-medium text-slate-500"><?= rtrim(rtrim(number_format($totalHours, 1), '0'), '.') ?> hrs / week</span>
        </div>
        <?php $wbRules = weekly_rules_for_form($dbRules); $wbPrefix = 'rules'; require APP_DIR . '/views/weekly_builder.php'; ?>
        <div class="flex justify-end border-t border-slate-100 px-5 py-4">
            <button class="btn btn-primary">Save hours</button>
        </div>
    </section>

    <aside class="space-y-6">
        <section class="card p-5 text-sm text-slate-600">
            <h2 class="text-base font-semibold text-slate-900">How it works</h2>
            <ul class="mt-3 space-y-2.5">
                <li class="flex gap-2"><span class="text-brand-600">•</span><span>These hours apply to every event type set to <strong>"Use default hours"</strong>.</span></li>
                <li class="flex gap-2"><span class="text-brand-600">•</span><span>Add several blocks per day for breaks, e.g. 09:00–12:00 and 13:00–17:00. <strong>Copy to all</strong> applies a day's hours to every working day.</span></li>
                <li class="flex gap-2"><span class="text-brand-600">•</span><span>An end time of 23:59 means "until midnight". Daylight saving is handled automatically.</span></li>
                <li class="flex gap-2"><span class="text-brand-600">•</span><span>Bookings of <em>any</em> event type block the time for all others, so you're never double-booked.</span></li>
            </ul>
        </section>
        <?php if ($customEvents): ?>
        <section class="card p-5 text-sm">
            <h2 class="text-base font-semibold">Event types with their own hours</h2>
            <ul class="mt-3 space-y-1.5">
                <?php foreach ($customEvents as $ce): ?>
                <li><a class="font-medium text-brand-600 hover:underline" href="<?= e(url('admin/event-types.php', ['action' => 'edit', 'id' => $ce['id']])) ?>#schedule"><?= e($ce['title']) ?> →</a></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
    </aside>
</form>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
