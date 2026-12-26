<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

// Staff: themselves. Super Admin: any team member (?user=ID).
$userId = (int) scope_user_id(false);
$owner  = team_users()[$userId] ?? Auth::user();
$tz     = user_tz($owner);              // overrides are wall-clock dates/times of the owner
$qs     = Auth::isAdmin() && $userId !== Auth::id() ? ['user' => $userId] : [];
$self   = 'admin/blocked-dates.php' . ($qs ? '?' . http_build_query($qs) : '');
// After adding from the calendar, go back there.
$returnTo = input('return') === 'calendar' ? url('admin/calendar.php', array_filter(['user' => $qs['user'] ?? null, 'view' => input('cal_view'), 'date' => input('date_from')])) : null;

if (is_post()) {
    Csrf::validate();
    $action = input('action');

    if ($action === 'add') {
        $from   = DateTimeImmutable::createFromFormat('!Y-m-d', input('date_from'), $tz);
        $toRaw  = input('date_to');
        $to     = $toRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw, $tz) : $from;
        $kind   = input('kind');
        $reason = clean_line(input('reason'), 255);

        $err = null;
        if (!$from || !$to || $from->format('Y-m-d') !== input('date_from')) {
            $err = 'Choose a valid date.';
        } elseif ($to < $from) {
            $err = 'The end date must be on or after the start date.';
        } elseif ($from->diff($to)->days > 365) {
            $err = 'A range can cover at most one year.';
        } elseif (!in_array($kind, ['off', 'busy', 'custom'], true)) {
            $err = 'Choose what kind of override this is.';
        }

        $start = $end = null;
        if (!$err && $kind !== 'off') {
            $s = input('start_time');
            $e = input('end_time');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $s) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $e)) {
                $err = 'Enter start and end times.';
            } else {
                $start = substr($s, 0, 5) . ':00';
                $end   = substr($e, 0, 5) === '23:59' ? '24:00:00' : substr($e, 0, 5) . ':00';
                if ($end <= $start) {
                    $err = 'The end time must be after the start time.';
                }
            }
        }

        if ($err) {
            flash('error', $err);
            with_old_input($_POST);
            redirect($returnTo ?? $self);
        }

        $count = 0;
        Database::transaction(function () use ($from, $to, $kind, $start, $end, $reason, $userId, &$count): void {
            for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                Database::insert('blocked_dates', [
                    'user_id'    => $userId,
                    'date'       => $d->format('Y-m-d'),
                    'type'       => $kind === 'custom' ? 'custom' : 'blocked',
                    'start_time' => $start,
                    'end_time'   => $end,
                    'reason'     => $reason !== '' ? $reason : null,
                ]);
                $count++;
            }
        });

        // Warn about existing bookings that now fall in blocked time.
        $rangeStart = $from->setTime(0, 0);
        $rangeEnd   = $to->modify('+1 day')->setTime(0, 0);
        if ($kind !== 'custom') {
            $clash = (int) Database::value(
                "SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status IN ('pending','confirmed') AND start_utc < ? AND end_utc > ?",
                [$userId, db_dt($rangeEnd), db_dt($rangeStart)]
            );
            if ($clash > 0) {
                flash('warning', "Heads up: there are {$clash} existing booking(s) in this period. They are not cancelled automatically. Review them in Bookings.");
            }
        }
        flash('success', ($count === 1 ? 'Override added' : "Override added to {$count} days") . ($userId !== Auth::id() ? ' for ' . $owner['name'] : '') . '.');
        redirect($returnTo ?? $self);
    }

    if ($action === 'delete') {
        Database::execute('DELETE FROM blocked_dates WHERE id = ? AND user_id = ?', [(int) input('id'), $userId]);
        flash('success', 'Override removed.');
        redirect(input('return') === 'calendar' ? (string) $returnTo : url('admin/blocked-dates.php', $qs + (input('past') ? ['past' => 1] : [])));
    }

}

$showPast = input('past', '', 'get') === '1';
$today    = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
$rows = Database::fetchAll(
    'SELECT * FROM blocked_dates WHERE user_id = ? AND `date` ' . ($showPast ? '<' : '>=') . ' ? ORDER BY `date` ' . ($showPast ? 'DESC' : 'ASC') . ', start_time LIMIT 500',
    [$userId, $today]
);
$grouped = [];
foreach ($rows as $r) {
    $grouped[$r['date']][] = $r;
}

$fmtT = static function (?string $t): string {
    if ($t === null) return '';
    if (str_starts_with($t, '24:')) return setting('time_format', '12h') === '24h' ? '24:00' : 'Midnight';
    $dt = DateTimeImmutable::createFromFormat('H:i:s', $t);
    return $dt ? $dt->format(setting('time_format', '12h') === '24h' ? 'H:i' : 'g:i A') : $t;
};

$pageTitle    = 'Date overrides';
$pageSubtitle = ($userId !== Auth::id() ? $owner['name'] . ': v' : 'V') . 'acations, busy windows and special hours for specific dates.';
$headerActions = user_filter_html($userId, false, ['past' => $showPast ? '1' : null]) . '<a class="btn btn-secondary" href="' . e(url('admin/calendar.php', $qs)) . '">Calendar view</a>';
$active       = 'blocked';
require APP_DIR . '/views/admin_header.php';
$oldKind = old('kind', 'off');
?>
<div class="grid gap-6 lg:grid-cols-5">
    <form method="post" action="<?= e(url($self)) ?>" class="card h-fit p-6 lg:col-span-2">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="add">
        <h2 class="text-base font-semibold">Add an override</h2>

        <div class="mt-5 grid grid-cols-2 gap-3">
            <div>
                <label class="field-label" for="date_from">From</label>
                <input id="date_from" type="date" name="date_from" min="<?= e($today) ?>" value="<?= e(old('date_from', $today)) ?>" class="field" required>
            </div>
            <div>
                <label class="field-label" for="date_to">To <span class="font-normal text-slate-400">(optional)</span></label>
                <input id="date_to" type="date" name="date_to" min="<?= e($today) ?>" value="<?= e(old('date_to')) ?>" class="field">
            </div>
        </div>

        <fieldset class="mt-5">
            <legend class="field-label">Type</legend>
            <div class="grid gap-2">
                <?php foreach ([
                    'off'    => ['Unavailable all day', 'Vacation, holiday, sick day.'],
                    'busy'   => ['Busy for part of the day', 'Blocks a window; the rest of the day stays open.'],
                    'custom' => ['Custom hours', 'Replaces the default weekly hours on these dates (events with their own hours keep theirs).'],
                ] as $val => [$label, $hint]): ?>
                <label data-kind-card="<?= $val ?>" class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 ring-brand-100 transition hover:border-slate-300">
                    <input type="radio" name="kind" value="<?= $val ?>" class="mt-0.5 text-brand-600 focus:ring-brand-500" <?= $oldKind === $val ? 'checked' : '' ?>>
                    <span><span class="block text-sm font-medium text-slate-800"><?= e($label) ?></span><span class="text-xs text-slate-500"><?= e($hint) ?></span></span>
                </label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <div data-times class="mt-5 grid grid-cols-2 gap-3">
            <div>
                <label class="field-label" for="start_time">From</label>
                <input id="start_time" type="time" step="300" name="start_time" value="<?= e(old('start_time', '09:00')) ?>" class="field">
            </div>
            <div>
                <label class="field-label" for="end_time">Until</label>
                <input id="end_time" type="time" step="300" name="end_time" value="<?= e(old('end_time', '12:00')) ?>" class="field">
            </div>
        </div>

        <div class="mt-5">
            <label class="field-label" for="reason">Note <span class="font-normal text-slate-400">(private)</span></label>
            <input id="reason" name="reason" maxlength="255" value="<?= e(old('reason')) ?>" class="field" placeholder="e.g. Summer vacation">
        </div>
        <p class="mt-4 text-xs text-slate-500">Times are in <?= e(timezone_label($tz->getName())) ?>.</p>
        <button class="btn btn-primary mt-5 w-full">Add override</button>
    </form>

    <section class="lg:col-span-3">
        <div class="mb-3 flex items-center justify-between">
            <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 text-sm font-medium">
                <a href="<?= e(url('admin/blocked-dates.php', $qs)) ?>" class="rounded-lg px-3 py-1.5 <?= !$showPast ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900' ?>">Upcoming</a>
                <a href="<?= e(url('admin/blocked-dates.php', $qs + ['past' => 1])) ?>" class="rounded-lg px-3 py-1.5 <?= $showPast ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900' ?>">Past</a>
            </div>
            <span class="text-xs text-slate-500"><?= count($grouped) ?> date<?= count($grouped) === 1 ? '' : 's' ?></span>
        </div>

        <?php if (!$grouped): ?>
            <div class="card px-6 py-14 text-center">
                <p class="text-sm font-medium text-slate-700"><?= $showPast ? 'No past overrides.' : 'No upcoming overrides.' ?></p>
                <p class="mt-1 text-sm text-slate-500">Your weekly hours apply on every date.</p>
            </div>
        <?php else: ?>
        <div class="card divide-y divide-slate-100">
            <?php foreach ($grouped as $date => $items): $d = new DateTimeImmutable($date, $tz); ?>
            <div class="flex gap-4 px-5 py-4">
                <div class="w-14 flex-none text-center">
                    <p class="text-xs font-semibold uppercase text-slate-400"><?= e($d->format('M')) ?></p>
                    <p class="text-2xl font-bold leading-tight text-slate-900"><?= e($d->format('j')) ?></p>
                    <p class="text-xs text-slate-400"><?= e($d->format('D')) ?></p>
                </div>
                <div class="min-w-0 flex-1 space-y-2">
                    <?php foreach ($items as $it):
                        $isOff = $it['type'] === 'blocked' && $it['start_time'] === null;
                        $label = $isOff ? 'Unavailable all day' : ($it['type'] === 'custom' ? 'Available ' : 'Busy ') . $fmtT($it['start_time']) . ' – ' . $fmtT($it['end_time']);
                        $tone  = $isOff ? 'bg-rose-50 text-rose-700 ring-rose-600/20' : ($it['type'] === 'custom' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20');
                    ?>
                    <div class="flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset <?= $tone ?>"><?= e($label) ?></span>
                            <?php if ($it['reason']): ?><p class="mt-1 truncate text-xs text-slate-500"><?= e($it['reason']) ?></p><?php endif; ?>
                        </div>
                        <form method="post" action="<?= e(url($self)) ?>" data-confirm="Remove this override?">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                            <?php if ($showPast): ?><input type="hidden" name="past" value="1"><?php endif; ?>
                            <button class="btn btn-ghost btn-sm text-slate-400 hover:text-rose-600" aria-label="Remove">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/></svg>
                            </button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
