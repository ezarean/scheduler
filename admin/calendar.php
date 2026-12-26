<?php
/**
 * Unified calendar: agenda (default on phones) / month / week / day.
 * Internal bookings (color-coded by status), blocked time, and events from
 * connected Google / Outlook / iCloud calendars, with source filters.
 * Other people's external events are shown as "Busy" (titles stay private).
 * Click a booking → slide-over with details + quick actions.
 * Click an empty day → add a vacation, busy window or custom hours.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$tz        = host_tz();                       // viewer's timezone
$scope     = scope_user_id(true);             // staff: own; admin: ?user= or all
$viewParam = input('view', '', 'get');
$isPhone   = ($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '') === '?1' || preg_match('/iPhone|iPod|Android.+Mobile/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) === 1;
$view      = in_array($viewParam, ['agenda', 'month', 'week', 'day'], true) ? $viewParam : ($isPhone ? 'agenda' : 'month');
const AGENDA_DAYS = 30;
$dateParam = input('date', '', 'get');
$anchor    = DateTimeImmutable::createFromFormat('!Y-m-d', $dateParam, $tz) ?: new DateTimeImmutable('today', $tz);
$weekStart = setting_int('week_start', 0);
$today     = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
$hour12    = setting('time_format', '12h') !== '24h';

/** Start of the week containing $d. */
$startOfWeek = static function (DateTimeImmutable $d) use ($weekStart): DateTimeImmutable {
    $diff = ((int) $d->format('w') - $weekStart + 7) % 7;
    return $d->modify("-{$diff} days")->setTime(0, 0);
};

// ---- visible range -----------------------------------------------------
if ($view === 'month') {
    $first = $anchor->modify('first day of this month')->setTime(0, 0);
    $from  = $startOfWeek($first);
    $last  = $anchor->modify('last day of this month')->setTime(0, 0);
    $to    = $startOfWeek($last)->modify('+7 days');
    $title = $anchor->format('F Y');
    $prev  = $first->modify('-1 month');
    $next  = $first->modify('+1 month');
} elseif ($view === 'agenda') {
    $from  = $anchor->setTime(0, 0);
    $to    = $from->modify('+' . AGENDA_DAYS . ' days');
    $title = $from->format('M j') . ' – ' . $to->modify('-1 day')->format('M j');
    $prev  = $from->modify('-' . AGENDA_DAYS . ' days');
    $next  = $to;
} elseif ($view === 'week') {
    $from  = $startOfWeek($anchor);
    $to    = $from->modify('+7 days');
    $title = $from->format('M j') . ' – ' . $to->modify('-1 day')->format($from->format('M') === $to->modify('-1 day')->format('M') ? 'j, Y' : 'M j, Y');
    $prev  = $from->modify('-7 days');
    $next  = $from->modify('+7 days');
} else {
    $from  = $anchor->setTime(0, 0);
    $to    = $from->modify('+1 day');
    $title = $from->format('D, M j, Y');
    $prev  = $from->modify('-1 day');
    $next  = $from->modify('+1 day');
}

// ---- data ---------------------------------------------------------------
$uf = $scope ? ' AND b.user_id = ' . (int) $scope : '';
$rows = Database::fetchAll(
    BookingService::SELECT . " WHERE b.status IN ('pending','confirmed','cancelled') AND b.start_utc < ? AND b.end_utc > ?{$uf} ORDER BY b.start_utc",
    [db_dt($to), db_dt($from)]
);

$byDay   = [];   // 'Y-m-d' => [booking...]
$panel   = [];   // id => details for the slide-over
$showHost = Auth::isAdmin() && $scope === null && count(team_users()) > 1;
$etIds = array_values(array_unique(array_filter(array_map(static fn ($r) => (int) $r['event_type_id'], $rows))));
$etInfo = $etIds ? array_column(Database::fetchAll(
    'SELECT id, title, user_id, buffer_before_minutes, buffer_after_minutes, min_notice_minutes FROM event_types WHERE id IN (' . implode(',', $etIds) . ')'
), null, 'id') : [];
$selfUrl = (string) ($_SERVER['REQUEST_URI'] ?? '');
foreach ($rows as $b) {
    $s = in_tz($b['start_utc'], $tz);
    $e = in_tz($b['end_utc'], $tz);
    $byDay[$s->format('Y-m-d')][] = $b + ['_s' => $s, '_e' => $e];

    $links  = calendar_links(array_merge($b, ['client_timezone' => $tz->getName()]), null);
    $live   = in_array($b['status'], ['pending', 'confirmed'], true);
    $future = strtotime($b['end_utc'] . ' UTC') > time();
    $panel[(int) $b['id']] = [
        'id'       => (int) $b['id'],
        'status'   => $b['status'],
        'client'   => $b['client_name'],
        'email'    => $b['client_email'],
        'phone'    => (string) $b['client_phone'],
        'event'    => $b['event_title'],
        'color'    => $b['color'] ?? '#94a3b8',
        'host'     => (string) $b['host_name'],
        'when'     => fmt_range($b['start_utc'], $b['end_utc'], $tz),
        'clientWhen' => $b['client_timezone'] !== $tz->getName() ? fmt_range($b['start_utc'], $b['end_utc'], $b['client_timezone']) : '',
        'tzAbbr'     => $s->format('T'),
        'tzName'     => timezone_label($tz->getName()),
        'clientTz'   => $b['client_timezone'] !== $tz->getName() && valid_timezone((string) $b['client_timezone'])
            ? in_tz($b['start_utc'], $b['client_timezone'])->format('T') . ' · ' . str_replace('_', ' ', (string) $b['client_timezone']) : '',
        'tune'       => ($et = $etInfo[(int) $b['event_type_id']] ?? null) && Auth::canAccessUser((int) $et['user_id']) ? [
            'id'     => (int) $et['id'],
            'title'  => $et['title'],
            'before' => (int) $et['buffer_before_minutes'],
            'after'  => (int) $et['buffer_after_minutes'],
            'notice' => (int) $et['min_notice_minutes'],
        ] : null,
        'location' => (string) ($b['location'] ?? ''),
        'notes'    => (string) $b['client_notes'],
        'answers'  => booking_answers($b),
        'cancelReason' => (string) $b['cancel_reason'],
        'showHost'      => $showHost,
        'canConfirm'    => $b['status'] === 'pending',
        'canCancel'     => $live,
        'canReschedule' => $live && $future && !empty($b['event_slug']),
        'urls' => [
            'view'       => url('admin/bookings.php', ['view' => $b['id']]),
            'ics'        => url('admin/bookings.php', ['ics' => $b['id']]),
            'google'     => $links['google'],
            'outlook'    => $links['outlook'],
            'office365'  => $links['office365'],
            'reschedule' => url('admin/bookings.php', ['reschedule' => $b['id']]),
        ],
    ];
}

$overrides = [];
foreach (Database::fetchAll(
    'SELECT bd.*, u.name AS owner_name FROM blocked_dates bd JOIN users u ON u.id = bd.user_id
      WHERE bd.`date` >= ? AND bd.`date` < ?' . ($scope ? ' AND bd.user_id = ' . (int) $scope : '') . ' ORDER BY bd.start_time',
    [$from->format('Y-m-d'), $to->format('Y-m-d')]
) as $o) {
    $overrides[$o['date']][] = $o;
}

// ---- external calendar events ---------------------------------------
$extByDay  = [];   // 'Y-m-d' => timed items (clipped per day)
$extAllDay = [];   // 'Y-m-d' => all-day items
$extPanel  = [];
$srcSeen   = [];
$me        = (int) Auth::id();
$extRows = Database::fetchAll(
    "SELECT ee.id, ee.summary, ee.location, ee.start_utc, ee.end_utc, ee.all_day, ee.is_busy,
            c.label AS cal_label, c.color AS cal_color, c.provider, c.block_conflicts, c.user_id AS owner_id,
            u.name AS owner_name, u.timezone AS owner_tz
       FROM external_events ee
       JOIN external_calendars c ON c.id = ee.calendar_id
       JOIN users u ON u.id = c.user_id
      WHERE c.is_active = 1 AND c.show_on_calendar = 1 AND ee.start_utc < ? AND ee.end_utc > ?"
      . ($scope ? ' AND c.user_id = ' . (int) $scope : '') . '
      ORDER BY ee.all_day DESC, ee.start_utc LIMIT 3000',
    [db_dt($to), db_dt($from)]
);
$providerNames = calendar_providers();
foreach ($extRows as $x) {
    $mine  = (int) $x['owner_id'] === $me;
    $xTitle = $mine ? ($x['summary'] !== '' ? $x['summary'] : '(No title)') : 'Busy';
    $label  = ($showHost && !$mine ? $x['owner_name'] . ': ' : '') . $xTitle;
    $prov  = isset($providerNames[$x['provider']]) ? $x['provider'] : 'other';
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $x['cal_color']) ? $x['cal_color'] : '#64748B';
    $key   = 'x' . $x['id'];
    $srcSeen[$prov] = true;
    $item  = ['_key' => $key, '_label' => $label, '_prov' => $prov, '_color' => $color, '_free' => !$x['is_busy']];

    if ($x['all_day']) {
        $otz = user_tz(['timezone' => $x['owner_tz']]);
        $sd  = in_tz($x['start_utc'], $otz);
        $ed  = in_tz($x['end_utc'], $otz);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $sd->format('Y-m-d'), $tz);
        $endYmd = max($ed->format('Y-m-d'), $day->modify('+1 day')->format('Y-m-d'));
        for ($i = 0; $day->format('Y-m-d') < $endYmd && $i < 62; $day = $day->modify('+1 day'), $i++) {
            $extAllDay[$day->format('Y-m-d')][] = $item;
        }
        $lastDay = (new DateTimeImmutable($endYmd))->modify('-1 day');
        $when = $sd->format('D, M j') . ($lastDay->format('Y-m-d') !== $sd->format('Y-m-d') ? ' – ' . $lastDay->format('D, M j') : '') . ' · all day';
    } else {
        $sx = in_tz($x['start_utc'], $tz);
        $ex = in_tz($x['end_utc'], $tz);
        if ($ex <= $sx) {
            $ex = $sx->modify('+15 minutes');
        }
        for ($day = $sx->setTime(0, 0), $i = 0; $day < $ex && $i < 62; $day = $day->modify('+1 day'), $i++) {
            $next = $day->modify('+1 day');
            $extByDay[$day->format('Y-m-d')][] = $item + ['_s' => max($sx, $day), '_e' => min($ex, $next)];
        }
        $when = fmt_range($x['start_utc'], $x['end_utc'], $tz);
    }
    $extPanel[$key] = [
        'title'    => $xTitle,
        'mine'     => $mine,
        'calendar' => $mine || Auth::isAdmin() ? $x['cal_label'] : '',
        'provider' => $providerNames[$prov][0],
        'color'    => $color,
        'owner'    => $showHost || !$mine ? $x['owner_name'] : '',
        'when'     => $when,
        'tz'       => $x['all_day'] ? '' : timezone_label($tz->getName()),
        'location' => $mine ? (string) $x['location'] : '',
        'blocks'   => $x['is_busy'] && $x['block_conflicts'],
        'free'     => !$x['is_busy'],
        'manage'   => $mine ? url('admin/calendars.php') : '',
    ];
}
ksort($srcSeen);

$fmtClock = static fn (DateTimeImmutable $d): string => $d->format($hour12 ? ($d->format('i') === '00' ? 'ga' : 'g:ia') : 'H:i');
$fmtTime  = static function (?string $t) use ($hour12): string {
    if ($t === null) return '';
    if (str_starts_with($t, '24:')) return $hour12 ? '12am' : '24:00';
    $d = DateTimeImmutable::createFromFormat('H:i:s', $t);
    return $d ? $d->format($hour12 ? ($d->format('i') === '00' ? 'ga' : 'g:ia') : 'H:i') : $t;
};
$overrideLabel = static function (array $o) use ($fmtTime, $showHost): array {
    $who = $showHost ? $o['owner_name'] . ': ' : '';
    if ($o['type'] === 'blocked' && $o['start_time'] === null) {
        return [$who . 'Unavailable', 'bg-slate-200/70 text-slate-600'];
    }
    if ($o['type'] === 'custom') {
        return [$who . 'Custom ' . $fmtTime($o['start_time']) . '–' . $fmtTime($o['end_time']), 'bg-emerald-50 text-emerald-700'];
    }
    return [$who . 'Busy ' . $fmtTime($o['start_time']) . '–' . $fmtTime($o['end_time']), 'bg-amber-50 text-amber-700'];
};
$statusClass = [
    'confirmed' => 'border-emerald-500 bg-emerald-50 text-emerald-900 hover:bg-emerald-100',
    'pending'   => 'border-amber-500 bg-amber-50 text-amber-900 hover:bg-amber-100',
    'cancelled' => 'border-rose-400 bg-rose-50 text-rose-700 line-through decoration-rose-300 hover:bg-rose-100',
];

$calUrl = static fn (array $over) => url('admin/calendar.php', array_filter(array_merge(['view' => $view, 'date' => $anchor->format('Y-m-d'), 'user' => Auth::isAdmin() ? $scope : null], $over), static fn ($v) => $v !== null && $v !== ''));

$pageTitle    = 'Calendar';
$pageSubtitle = 'Times in ' . timezone_label($tz->getName()) . ($view === 'agenda' ? '.' : '. Click a booking for details, or an empty day to block time.');
$active       = 'calendar';
$headerActions = user_filter_html($scope, true, ['view' => $view, 'date' => $anchor->format('Y-m-d')]);
require APP_DIR . '/views/admin_header.php';
?>
<?php if ($viewParam === ''): ?>
<script>/* Narrow window without a phone user agent: use the agenda too. */
if (window.matchMedia('(max-width: 767px)').matches && <?= js_value($view) ?> !== 'agenda') { location.replace(<?= js_value($calUrl(['view' => 'agenda'])) ?>); }</script>
<?php endif; ?>
<!-- Toolbar -->
<div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div class="flex items-center gap-2">
        <a href="<?= e($calUrl(['date' => $today])) ?>" class="btn btn-secondary btn-sm">Today</a>
        <div class="flex">
            <a href="<?= e($calUrl(['date' => $prev->format('Y-m-d')])) ?>" class="btn btn-ghost btn-sm" aria-label="Previous">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <a href="<?= e($calUrl(['date' => $next->format('Y-m-d')])) ?>" class="btn btn-ghost btn-sm" aria-label="Next">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
            </a>
        </div>
        <h2 class="text-lg font-semibold text-slate-900"><?= e($title) ?></h2>
    </div>
    <div class="flex items-center gap-3">
        <span class="hidden rounded-full bg-white px-2.5 py-1 text-xs font-medium text-slate-500 ring-1 ring-slate-200 md:inline" title="All times are shown in this timezone"><?= e((new DateTimeImmutable('now', $tz))->format('T')) ?> · <?= e(str_replace('_', ' ', $tz->getName())) ?></span>
        <div class="inline-flex w-full rounded-xl border border-slate-200 bg-white p-1 text-center text-sm font-medium sm:w-auto">
            <?php foreach (['agenda' => 'Agenda', 'month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $v => $lbl): ?>
            <a href="<?= e($calUrl(['view' => $v])) ?>" class="flex-1 rounded-lg px-3 py-2 sm:py-1.5 <?= $view === $v ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900' ?>"><?= $lbl ?></a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Source filters -->
<div class="-mx-4 mb-4 flex items-center gap-2 overflow-x-auto whitespace-nowrap px-4 pb-1 text-xs sm:mx-0 sm:flex-wrap sm:px-0" data-cal-filters>
    <span class="mr-1 font-semibold uppercase tracking-wide text-slate-400">Show</span>
    <?php
    $chips = ['internal' => ['Bookings', '<span class="flex gap-0.5"><span class="h-2.5 w-1.5 rounded-sm bg-emerald-500"></span><span class="h-2.5 w-1.5 rounded-sm bg-amber-500"></span><span class="h-2.5 w-1.5 rounded-sm bg-rose-400"></span></span>']];
    foreach (array_keys($providerNames) as $pk) {
        if (isset($srcSeen[$pk])) $chips[$pk] = [$providerNames[$pk][0], provider_icon($pk, 'h-3.5 w-3.5')];
    }
    $chips['blocked'] = ['Blocked time', '<span class="h-2.5 w-2.5 rounded-sm bg-[repeating-linear-gradient(135deg,#cbd5e1,#cbd5e1_2px,#f1f5f9_2px,#f1f5f9_4px)] ring-1 ring-slate-300"></span>'];
    foreach ($chips as $src => [$lbl, $icon]): ?>
    <label class="cursor-pointer">
        <input type="checkbox" class="peer sr-only" data-cal-filter="<?= $src ?>" checked>
        <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1.5 font-medium text-slate-400 line-through transition peer-checked:border-slate-300 peer-checked:text-slate-700 peer-checked:no-underline peer-focus-visible:ring-4 peer-focus-visible:ring-brand-100"><?= $icon ?><?= e($lbl) ?></span>
    </label>
    <?php endforeach; ?>
    <?php if (!$srcSeen): ?><a href="<?= e(url('admin/calendars.php')) ?>" class="ml-1 font-semibold text-brand-600 hover:underline">+ Connect Google / Outlook / iCloud</a><?php endif; ?>
</div>

<?php
/** External event chip (month cells / all-day row). */
$extChip = static function (array $x, bool $allDay) use ($fmtClock): string {
    $style = $allDay
        ? 'background:' . $x['_color'] . '1f; color:#0f172a; border-left:3px solid ' . $x['_color']
        : 'border-left:3px solid ' . $x['_color'];
    return '<button type="button" data-ext="' . e($x['_key']) . '" data-src="' . e($x['_prov']) . '" class="flex w-full items-center gap-1 truncate rounded-md px-1.5 py-0.5 text-left text-[11px] font-medium text-slate-700 transition hover:bg-slate-100 ' . ($x['_free'] ? 'opacity-60' : '') . '" style="' . $style . '" title="' . e($x['_label']) . '">'
        . provider_icon($x['_prov'], 'h-3 w-3')
        . (!$allDay ? '<span class="flex-none font-semibold">' . e($fmtClock($x['_s'])) . '</span>' : '')
        . '<span class="truncate">' . e($x['_label']) . '</span></button>';
};
$weekdayNames = [];
for ($i = 0; $i < 7; $i++) {
    $weekdayNames[] = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][($i + $weekStart) % 7];
}
?>

<?php if ($view === 'agenda'): ?>
<!-- ================= AGENDA ================= -->
<?php
$statusBar = ['confirmed' => 'bg-emerald-500', 'pending' => 'bg-amber-500', 'cancelled' => 'bg-rose-300'];
$agendaDays = 0;
?>
<div class="space-y-5" data-agenda>
    <?php for ($d = $from; $d < $to; $d = $d->modify('+1 day')):
        $ymd  = $d->format('Y-m-d');
        $list = array_merge(array_map(static fn ($b) => $b + ['_kind' => 'b'], $byDay[$ymd] ?? []), array_map(static fn ($x) => $x + ['_kind' => 'x'], $extByDay[$ymd] ?? []));
        usort($list, static fn ($a, $c) => $a['_s'] <=> $c['_s']);
        $ovs    = $overrides[$ymd] ?? [];
        $allDay = $extAllDay[$ymd] ?? [];
        if (!$list && !$ovs && !$allDay && $ymd !== $today) continue;
        $agendaDays++;
        $rel = $ymd === $today ? 'Today' : ($ymd === (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d') ? 'Tomorrow' : '');
    ?>
    <section data-agenda-day>
        <div class="mb-2 flex items-center gap-2">
            <h3 class="text-sm font-semibold <?= $rel === 'Today' ? 'text-brand-700' : 'text-slate-800' ?>"><?= $rel ? $rel . ' <span class="font-normal text-slate-500">' . e($d->format('D, M j')) . '</span>' : e($d->format('l, M j')) ?></h3>
            <button type="button" data-add-override="<?= $ymd ?>" class="ml-auto min-h-[40px] rounded-lg px-2 text-xs font-semibold text-slate-500 hover:text-slate-900" aria-label="Block time on <?= e($d->format('F j')) ?>">+ Block time</button>
        </div>
        <div class="card divide-y divide-slate-100 overflow-hidden">
            <?php foreach ($ovs as $o): [$lbl] = $overrideLabel($o); ?>
            <div data-src="blocked" class="flex items-center gap-3 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                <span class="h-8 w-1 flex-none rounded-full bg-slate-300"></span>
                <span class="min-w-0 flex-1 truncate"><?= e($lbl . ($o['reason'] ? ' · ' . $o['reason'] : '')) ?></span>
            </div>
            <?php endforeach; ?>
            <?php foreach (array_merge(array_map(static fn ($x) => $x + ['_kind' => 'x', '_all' => true], $allDay), $list) as $it):
                $isB  = $it['_kind'] === 'b';
                $time = !empty($it['_all']) ? 'All day' : $fmtClock($it['_s']);
                $gone = $isB && $it['status'] === 'cancelled'; ?>
            <button type="button" <?= $isB ? 'data-booking="' . (int) $it['id'] . '" data-src="internal"' : 'data-ext="' . e($it['_key']) . '" data-src="' . e($it['_prov']) . '"' ?>
                class="flex min-h-[60px] w-full items-center gap-3 px-4 py-2.5 text-left transition hover:bg-slate-50 active:bg-slate-100 <?= $gone || !empty($it['_free']) ? 'opacity-60' : '' ?>">
                <span class="w-14 flex-none text-sm font-semibold tabular-nums text-slate-900"><?= e($time) ?><?php if (empty($it['_all'])): ?><span class="block text-xs font-normal text-slate-500"><?= e($fmtClock($it['_e'])) ?></span><?php endif; ?></span>
                <span class="h-9 w-1 flex-none rounded-full <?= $isB ? $statusBar[$it['status']] : '' ?>" <?= $isB ? '' : 'style="background:' . e($it['_color']) . '"' ?>></span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-[15px] font-medium text-slate-900 <?= $gone ? 'line-through' : '' ?>"><?= e($isB ? $it['client_name'] : $it['_label']) ?></span>
                    <span class="block truncate text-xs text-slate-500"><?= e($isB ? $it['event_title'] . ($showHost ? ' · ' . $it['host_name'] : '') : $providerNames[$it['_prov']][0] . (!empty($it['_free']) ? ' · Free' : '')) ?></span>
                </span>
                <?php if (!$isB): ?><?= provider_icon($it['_prov'], 'h-4 w-4') ?>
                <?php elseif ($it['status'] !== 'confirmed'): ?><?= status_badge($it['status']) ?><?php endif; ?>
            </button>
            <?php endforeach; ?>
            <?php if (!$list && !$ovs && !$allDay): ?><p class="px-4 py-4 text-sm text-slate-500">Nothing scheduled today.</p><?php endif; ?>
        </div>
    </section>
    <?php endfor; ?>
    <?php if ($agendaDays === 0): ?>
    <div class="card px-6 py-12 text-center"><p class="text-sm font-medium text-slate-700">Nothing scheduled in these <?= AGENDA_DAYS ?> days.</p></div>
    <?php endif; ?>
</div>

<?php elseif ($view === 'month'): ?>
<!-- ================= MONTH ================= -->
<div class="card overflow-hidden">
    <div class="grid grid-cols-7 border-b border-slate-100 bg-slate-50/80 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">
        <?php foreach ($weekdayNames as $wd): ?><div class="py-2.5"><?= $wd ?></div><?php endforeach; ?>
    </div>
    <div class="grid grid-cols-7">
        <?php for ($d = $from; $d < $to; $d = $d->modify('+1 day')):
            $ymd = $d->format('Y-m-d');
            $inMonth = $d->format('m') === $anchor->format('m');
            $items = $byDay[$ymd] ?? [];
            $cell  = array_merge(array_map(static fn ($b) => $b + ['_kind' => 'b'], $items), array_map(static fn ($x) => $x + ['_kind' => 'x'], $extByDay[$ymd] ?? []));
            usort($cell, static fn ($a, $c) => $a['_s'] <=> $c['_s']);
            $ovs = $overrides[$ymd] ?? [];
            $isOff = (bool) array_filter($ovs, static fn ($o) => $o['type'] === 'blocked' && $o['start_time'] === null);
        ?>
        <div class="group relative min-h-[118px] cursor-pointer border-b border-r border-slate-100 p-1.5 transition hover:bg-slate-50/70 <?= $inMonth ? '' : 'bg-slate-50/50' ?> <?= $isOff ? 'bg-[repeating-linear-gradient(135deg,#f8fafc,#f8fafc_6px,#f1f5f9_6px,#f1f5f9_12px)]' : '' ?>"
             data-day-cell="<?= $ymd ?>" data-add-override="<?= $ymd ?>" title="Click to block time on this day">
            <div class="mb-1 flex items-center justify-between">
                <a href="<?= e($calUrl(['view' => 'day', 'date' => $ymd])) ?>" class="grid h-7 w-7 place-items-center rounded-full text-xs font-semibold <?= $ymd === $today ? 'bg-brand-600 text-white' : ($inMonth ? 'text-slate-700 hover:bg-slate-200' : 'text-slate-400 hover:bg-slate-200') ?>"><?= $d->format('j') ?></a>
                <button type="button" data-add-override="<?= $ymd ?>" class="rounded-md px-1.5 text-base leading-none text-slate-300 opacity-0 transition hover:bg-slate-200 hover:text-slate-700 group-hover:opacity-100" title="Block time on this day" aria-label="Add override for <?= $ymd ?>">+</button>
            </div>
            <div class="space-y-1">
                <?php foreach ($ovs as $o): [$lbl, $cls] = $overrideLabel($o); ?>
                    <p data-src="blocked" class="truncate rounded-md px-1.5 py-0.5 text-[10px] font-medium <?= $cls ?>" title="<?= e($lbl . ($o['reason'] ? ' · ' . $o['reason'] : '')) ?>"><?= e($lbl) ?></p>
                <?php endforeach; ?>
                <?php foreach ($extAllDay[$ymd] ?? [] as $x) echo $extChip($x, true); ?>
                <?php foreach (array_slice($cell, 0, 4) as $it): if ($it['_kind'] === 'x') { echo $extChip($it, false); continue; } $b = $it; ?>
                    <button type="button" data-booking="<?= (int) $b['id'] ?>" data-src="internal" class="flex w-full items-center gap-1 truncate rounded-md border-l-[3px] px-1.5 py-0.5 text-left text-[11px] font-medium transition <?= $statusClass[$b['status']] ?>">
                        <span class="flex-none font-semibold"><?= e($fmtClock($b['_s'])) ?></span><span class="truncate"><?= e($b['client_name']) ?></span>
                    </button>
                <?php endforeach; ?>
                <?php if (count($cell) > 4): ?>
                    <a href="<?= e($calUrl(['view' => 'day', 'date' => $ymd])) ?>" class="block px-1.5 text-[11px] font-semibold text-slate-500 hover:text-slate-900">+<?= count($cell) - 4 ?> more</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endfor; ?>
    </div>
</div>

<?php else: ?>
<!-- ================= WEEK / DAY (time grid) ================= -->
<?php
$days = [];
for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
    $days[] = $d;
}
// Visible hours: 7:00–20:00, widened to fit any booking.
$minH = 7;
$maxH = 20;
foreach (array_merge(array_values($byDay), array_values($extByDay)) as $list) {
    foreach ($list as $b) {
        $minH = min($minH, (int) $b['_s']->format('G'));
        $endH = (int) $b['_e']->format('G') + ((int) $b['_e']->format('i') > 0 ? 1 : 0);
        $maxH = max($maxH, $b['_e']->format('Y-m-d') !== $b['_s']->format('Y-m-d') ? 24 : $endH);
    }
}
$hourPx = 52;
$gridH  = ($maxH - $minH) * $hourPx;
?>
<div class="card overflow-hidden">
    <div class="overflow-x-auto">
        <div class="<?= $view === 'week' ? 'min-w-[760px]' : '' ?>">
            <!-- header -->
            <div class="grid border-b border-slate-100 bg-slate-50/80" style="grid-template-columns: 56px repeat(<?= count($days) ?>, minmax(0, 1fr))">
                <div></div>
                <?php foreach ($days as $d): $ymd = $d->format('Y-m-d'); ?>
                <div class="border-l border-slate-100 px-2 py-2 text-center">
                    <a href="<?= e($calUrl(['view' => 'day', 'date' => $ymd])) ?>" class="inline-flex items-center gap-1.5">
                        <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500"><?= $d->format('D') ?></span>
                        <span class="grid h-7 w-7 place-items-center rounded-full text-sm font-semibold <?= $ymd === $today ? 'bg-brand-600 text-white' : 'text-slate-800' ?>"><?= $d->format('j') ?></span>
                    </a>
                    <div class="mt-1 space-y-1">
                        <?php foreach ($overrides[$ymd] ?? [] as $o): [$lbl, $cls] = $overrideLabel($o); ?>
                            <p data-src="blocked" class="truncate rounded-md px-1.5 py-0.5 text-[10px] font-medium <?= $cls ?>" title="<?= e($lbl) ?>"><?= e($lbl) ?></p>
                        <?php endforeach; ?>
                        <?php foreach ($extAllDay[$ymd] ?? [] as $x) echo $extChip($x, true); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <!-- grid -->
            <div class="grid" style="grid-template-columns: 56px repeat(<?= count($days) ?>, minmax(0, 1fr))">
                <div class="relative" style="height: <?= $gridH ?>px">
                    <?php for ($h = $minH; $h < $maxH; $h++): ?>
                    <span class="absolute right-2 -translate-y-1/2 text-[10px] font-medium text-slate-400" style="top: <?= ($h - $minH) * $hourPx ?>px"><?= $h === $minH ? '' : e($hour12 ? (new DateTimeImmutable("2000-01-01 {$h}:00"))->format('ga') : sprintf('%02d:00', $h)) ?></span>
                    <?php endfor; ?>
                </div>
                <?php foreach ($days as $d):
                    $ymd = $d->format('Y-m-d');
                    $items = array_merge(array_map(static fn ($b) => $b + ['_kind' => 'b'], $byDay[$ymd] ?? []), array_map(static fn ($x) => $x + ['_kind' => 'x'], $extByDay[$ymd] ?? []));
                    usort($items, static fn ($a, $c) => [$a['_s'], $c['_e']] <=> [$c['_s'], $a['_e']]);
                    $isOff = (bool) array_filter($overrides[$ymd] ?? [], static fn ($o) => $o['type'] === 'blocked' && $o['start_time'] === null);
                    // Lanes for overlapping bookings.
                    $lanesEnd = [];
                    foreach ($items as $k => $b) {
                        $lane = 0;
                        while (isset($lanesEnd[$lane]) && $lanesEnd[$lane] > $b['_s']->getTimestamp()) {
                            $lane++;
                        }
                        $lanesEnd[$lane] = $b['_e']->getTimestamp();
                        $items[$k]['_lane'] = $lane;
                    }
                    $laneCount = max(1, count($lanesEnd));
                ?>
                <div class="relative cursor-pointer border-l border-slate-100 <?= $isOff ? 'bg-[repeating-linear-gradient(135deg,#f8fafc,#f8fafc_6px,#f1f5f9_6px,#f1f5f9_12px)]' : '' ?>"
                     style="height: <?= $gridH ?>px" data-add-override="<?= $ymd ?>" title="Click to block time on this day">
                    <?php for ($h = $minH; $h < $maxH; $h++): ?>
                    <div class="pointer-events-none absolute inset-x-0 border-t border-slate-100" style="top: <?= ($h - $minH) * $hourPx ?>px"></div>
                    <?php endfor; ?>
                    <?php foreach ($overrides[$ymd] ?? [] as $o): if ($o['start_time'] === null || $o['type'] !== 'blocked') continue;
                        $sMin = (int) substr($o['start_time'], 0, 2) * 60 + (int) substr($o['start_time'], 3, 2);
                        $eMin = str_starts_with($o['end_time'], '24:') ? 1440 : (int) substr($o['end_time'], 0, 2) * 60 + (int) substr($o['end_time'], 3, 2);
                        $top = max(0, ($sMin - $minH * 60) / 60 * $hourPx);
                        $hgt = max(6, (min($eMin, $maxH * 60) - max($sMin, $minH * 60)) / 60 * $hourPx);
                    ?>
                    <div data-src="blocked" class="pointer-events-none absolute inset-x-0 bg-[repeating-linear-gradient(135deg,rgba(245,158,11,.08),rgba(245,158,11,.08)_6px,rgba(245,158,11,.16)_6px,rgba(245,158,11,.16)_12px)]" style="top: <?= $top ?>px; height: <?= $hgt ?>px"></div>
                    <?php endforeach; ?>
                    <?php if ($ymd === $today):
                        $now = new DateTimeImmutable('now', $tz);
                        $nowMin = (int) $now->format('G') * 60 + (int) $now->format('i');
                        if ($nowMin >= $minH * 60 && $nowMin <= $maxH * 60): ?>
                        <div class="pointer-events-none absolute inset-x-0 z-10 border-t-2 border-rose-500" style="top: <?= ($nowMin - $minH * 60) / 60 * $hourPx ?>px"><span class="absolute -left-1 -top-[5px] h-2 w-2 rounded-full bg-rose-500"></span></div>
                    <?php endif; endif; ?>
                    <?php foreach ($items as $b):
                        $sMin = (int) $b['_s']->format('G') * 60 + (int) $b['_s']->format('i');
                        $eMin = $b['_e']->format('Y-m-d') !== $ymd ? 1440 : (int) $b['_e']->format('G') * 60 + (int) $b['_e']->format('i');
                        $top = ($sMin - $minH * 60) / 60 * $hourPx;
                        $hgt = max(22, ($eMin - $sMin) / 60 * $hourPx - 2);
                        $w = 100 / $laneCount;
                        if ($b['_kind'] === 'x'): ?>
                    <button type="button" data-ext="<?= e($b['_key']) ?>" data-src="<?= e($b['_prov']) ?>"
                        class="absolute z-[4] overflow-hidden rounded-lg border-l-[3px] px-2 py-1 text-left text-[11px] leading-tight text-slate-800 shadow-sm ring-1 ring-inset ring-slate-900/5 transition hover:brightness-95 <?= $b['_free'] ? 'opacity-60' : '' ?>"
                        style="top: <?= $top ?>px; height: <?= $hgt ?>px; left: calc(<?= $b['_lane'] * $w ?>% + 2px); width: calc(<?= $w ?>% - 4px); border-left-color: <?= e($b['_color']) ?>; background: <?= e($b['_color']) ?>1f">
                        <span class="flex items-center gap-1 truncate font-semibold"><?= provider_icon($b['_prov'], 'h-3 w-3') ?><span class="truncate"><?= e($b['_label']) ?></span></span>
                        <span class="block truncate opacity-70"><?= e($fmtClock($b['_s']) . '–' . $fmtClock($b['_e'])) ?></span>
                    </button>
                    <?php continue; endif; ?>
                    <button type="button" data-booking="<?= (int) $b['id'] ?>" data-src="internal"
                        class="absolute z-[5] overflow-hidden rounded-lg border-l-[3px] px-2 py-1 text-left text-[11px] leading-tight shadow-sm transition <?= $statusClass[$b['status']] ?>"
                        style="top: <?= $top ?>px; height: <?= $hgt ?>px; left: calc(<?= $b['_lane'] * $w ?>% + 2px); width: calc(<?= $w ?>% - 4px)">
                        <span class="block truncate font-semibold"><?= e($b['client_name']) ?></span>
                        <span class="block truncate opacity-80"><?= e($fmtClock($b['_s']) . '–' . $fmtClock($b['_e'])) ?> · <?= e($b['event_title']) ?></span>
                        <?php if ($showHost && $hgt > 50): ?><span class="block truncate opacity-70">with <?= e((string) $b['host_name']) ?></span><?php endif; ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Data for the slide-over -->
<script type="application/json" id="calendar-data"><?= js_value($panel) ?></script>
<script type="application/json" id="calendar-ext"><?= js_value($extPanel) ?></script>

<!-- Booking slide-over -->
<div data-panel-backdrop class="fixed inset-0 z-40 hidden bg-slate-900/30 backdrop-blur-[1px]"></div>
<aside data-panel class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md translate-x-full flex-col bg-white shadow-2xl transition-transform duration-300" aria-label="Booking details">
    <div class="flex items-start justify-between gap-3 border-b border-slate-100 px-6 py-5">
        <div class="min-w-0">
            <p data-p-status></p>
            <h2 data-p-client class="mt-2 truncate text-lg font-semibold text-slate-900"></h2>
            <p data-p-event class="flex items-center gap-2 text-sm text-slate-500"></p>
        </div>
        <button type="button" data-panel-close class="btn btn-ghost btn-sm -mr-2" aria-label="Close">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>
    <div class="flex-1 space-y-5 overflow-y-auto px-6 py-5 text-sm">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">When</p>
            <p data-p-when class="mt-1 font-medium text-slate-900"></p>
            <div class="mt-2 flex flex-wrap gap-1.5 text-[11px] font-medium">
                <span data-p-tz class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-slate-600" title="Times on this calendar"></span>
                <span data-p-clienttz class="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 text-brand-700" title="Client's local timezone"></span>
            </div>
            <p data-p-clientwhen class="mt-1 text-xs text-slate-500"></p>
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Email</p><a data-p-email class="mt-1 block truncate text-brand-600 hover:underline"></a></div>
            <div><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Phone</p><p data-p-phone class="mt-1 text-slate-700"></p></div>
        </div>
        <div data-p-host-wrap><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Host</p><p data-p-host class="mt-1 text-slate-700"></p></div>
        <div data-p-location-wrap><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Location</p><p data-p-location class="mt-1 break-words text-slate-700"></p></div>
        <div data-p-notes-wrap><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Notes</p><p data-p-notes class="mt-1 whitespace-pre-line rounded-xl bg-slate-50 p-3 text-slate-700"></p></div>
        <div data-p-answers class="space-y-3"></div>
        <div data-p-reason-wrap><p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Cancellation reason</p><p data-p-reason class="mt-1 text-slate-700"></p></div>
        <div class="grid grid-cols-2 gap-2 border-t border-slate-100 pt-5">
            <p class="col-span-2 text-xs font-semibold uppercase tracking-wide text-slate-400">Add to calendar</p>
            <a data-p-google target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">Google Calendar</a>
            <a data-p-outlook target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">Outlook.com</a>
            <a data-p-office365 target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">Office 365</a>
            <a data-p-ics class="btn btn-secondary btn-sm">Apple / .ics</a>
            <a data-p-view class="btn btn-secondary btn-sm col-span-2">Open full details</a>
        </div>
        <form data-p-tune method="post" action="<?= e(url('admin/event-types.php')) ?>" class="hidden rounded-xl border border-slate-200 p-4">
            <?= Csrf::field() ?><input type="hidden" name="action" value="quick"><input type="hidden" name="id" data-p-tune-id><input type="hidden" name="return" value="<?= e($selfUrl) ?>">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Quick settings · <span data-p-tune-title class="normal-case tracking-normal text-slate-600"></span></p>
            <div class="mt-3 grid grid-cols-3 gap-2">
                <label class="block"><span class="mb-1 block text-[11px] font-medium text-slate-500">Buffer before</span><select name="buffer_before" class="field py-1.5 text-xs" data-p-tune-before><?php foreach ([0, 5, 10, 15, 30, 45, 60, 90, 120] as $m): ?><option value="<?= $m ?>"><?= $m ? fmt_offset($m) : 'None' ?></option><?php endforeach; ?></select></label>
                <label class="block"><span class="mb-1 block text-[11px] font-medium text-slate-500">Buffer after</span><select name="buffer_after" class="field py-1.5 text-xs" data-p-tune-after><?php foreach ([0, 5, 10, 15, 30, 45, 60, 90, 120] as $m): ?><option value="<?= $m ?>"><?= $m ? fmt_offset($m) : 'None' ?></option><?php endforeach; ?></select></label>
                <label class="block"><span class="mb-1 block text-[11px] font-medium text-slate-500">Min. notice</span><select name="min_notice" class="field py-1.5 text-xs" data-p-tune-notice><?php foreach ([0, 30, 60, 120, 240, 480, 720, 1440, 2880, 10080] as $m): ?><option value="<?= $m ?>"><?= $m ? fmt_offset($m) : 'None' ?></option><?php endforeach; ?></select></label>
            </div>
            <div class="mt-3 flex items-center justify-between gap-2"><p class="text-[11px] text-slate-400">Applies to new bookings of this event type.</p><button class="btn btn-secondary btn-sm">Save</button></div>
        </form>
        <form data-p-cancel-form method="post" action="<?= e(url('admin/bookings.php')) ?>" class="hidden rounded-xl border border-rose-100 bg-rose-50/50 p-4">
            <?= Csrf::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" data-p-id>
            <label class="block"><span class="field-label">Reason <span class="font-normal text-slate-400">(optional, emailed)</span></span><textarea name="reason" rows="2" maxlength="500" class="field"></textarea></label>
            <label class="mt-3 flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="notify" value="1" checked> Email the client</label>
            <div class="mt-3 flex justify-end gap-2"><button type="button" data-p-cancel-hide class="btn btn-secondary btn-sm">Keep</button><button class="btn btn-danger-solid btn-sm">Cancel booking</button></div>
        </form>
    </div>
    <div class="flex flex-wrap gap-2 border-t border-slate-100 px-6 py-4">
        <form data-p-confirm method="post" action="<?= e(url('admin/bookings.php')) ?>" class="hidden">
            <?= Csrf::field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" data-p-id>
            <button class="btn btn-success btn-sm">Confirm</button>
        </form>
        <a data-p-reschedule class="btn btn-secondary btn-sm hidden">Reschedule</a>
        <button type="button" data-p-cancel class="btn btn-danger btn-sm hidden">Cancel booking</button>
    </div>
</aside>

<!-- External event dialog -->
<dialog id="extDialog" class="modal">
    <div class="p-6">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="flex items-center gap-2 text-xs font-medium text-slate-500"><span data-x-color class="h-2.5 w-2.5 rounded-full"></span><span data-x-provider></span><span data-x-calendar class="truncate"></span></p>
                <h3 data-x-title class="mt-1.5 text-lg font-semibold text-slate-900"></h3>
            </div>
            <button type="button" class="btn btn-ghost btn-sm -mr-2" data-dialog-close aria-label="Close">✕</button>
        </div>
        <dl class="mt-4 space-y-3 text-sm">
            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">When</dt><dd data-x-when class="mt-0.5 font-medium text-slate-800"></dd><dd data-x-tz class="text-xs text-slate-500"></dd></div>
            <div data-x-owner-wrap><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Calendar of</dt><dd data-x-owner class="mt-0.5 text-slate-700"></dd></div>
            <div data-x-location-wrap><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Location</dt><dd data-x-location class="mt-0.5 break-words text-slate-700"></dd></div>
        </dl>
        <p data-x-status class="mt-4 rounded-xl px-3 py-2 text-xs"></p>
        <div class="mt-5 flex justify-end gap-2">
            <a data-x-manage href="#" class="btn btn-secondary btn-sm">Calendar settings</a>
            <button type="button" class="btn btn-primary btn-sm" data-dialog-close>Done</button>
        </div>
    </div>
</dialog>

<!-- Add override dialog -->
<dialog id="overrideDialog" class="modal">
    <form method="post" action="<?= e(url('admin/blocked-dates.php')) ?>" class="p-6">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="return" value="calendar">
        <input type="hidden" name="cal_view" value="<?= e($view) ?>">
        <h3 class="text-base font-semibold">Block time or set custom hours</h3>
        <div class="mt-4 grid grid-cols-2 gap-3">
            <div><label class="field-label" for="od_from">From</label><input id="od_from" type="date" name="date_from" class="field" required data-fill="date"></div>
            <div><label class="field-label" for="od_to">To <span class="font-normal text-slate-400">(optional)</span></label><input id="od_to" type="date" name="date_to" class="field"></div>
        </div>
        <?php if (Auth::isAdmin() && count(team_users()) > 1): ?>
        <div class="mt-4">
            <label class="field-label" for="od_user">For</label>
            <select id="od_user" name="user" class="field">
                <?php foreach (team_users(true) as $tid => $tu): ?><option value="<?= $tid ?>" <?= ($scope ?? Auth::id()) === $tid ? 'selected' : '' ?>><?= e($tu['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <fieldset class="mt-4 grid gap-2">
            <?php foreach (['off' => 'Unavailable all day', 'busy' => 'Busy for part of the day', 'custom' => 'Custom hours (replaces default hours)'] as $val => $lbl): ?>
            <label data-kind-card="<?= $val ?>" class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 px-3 py-2.5 text-sm ring-brand-100 transition">
                <input type="radio" name="kind" value="<?= $val ?>" <?= $val === 'off' ? 'checked' : '' ?>> <?= $lbl ?>
            </label>
            <?php endforeach; ?>
        </fieldset>
        <div data-times class="mt-4 grid grid-cols-2 gap-3">
            <div><label class="field-label" for="od_s">From</label><input id="od_s" type="time" step="300" name="start_time" value="09:00" class="field"></div>
            <div><label class="field-label" for="od_e">Until</label><input id="od_e" type="time" step="300" name="end_time" value="12:00" class="field"></div>
        </div>
        <div class="mt-4"><label class="field-label" for="od_r">Note <span class="font-normal text-slate-400">(private)</span></label><input id="od_r" name="reason" maxlength="255" class="field" placeholder="e.g. Dentist"></div>
        <div class="mt-6 flex justify-end gap-2">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button class="btn btn-primary">Add</button>
        </div>
    </form>
</dialog>
<?php
$scripts = ['js/calendar.js'];
require APP_DIR . '/views/admin_footer.php';
