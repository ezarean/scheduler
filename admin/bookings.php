<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$self = 'admin/bookings.php';

// ---------------------------------------------------------------------
// .ics download (host copy)
// ---------------------------------------------------------------------
if (($icsId = (int) input('ics', '0', 'get')) > 0) {
    $b = BookingService::find($icsId);
    if (!$b) abort(404, 'Booking not found.');
    Auth::authorizeOwner((int) $b['user_id']);
    ics_download(booking_ics($b, 'PUBLISH', 'host'), 'booking-' . in_tz($b['start_utc'])->format('Y-m-d-Hi') . '.ics');
}

// ---------------------------------------------------------------------
// POST actions
// ---------------------------------------------------------------------
if (is_post()) {
    Csrf::validate();
    $id     = (int) input('id');
    $action = input('action');
    $target = BookingService::find($id);
    if ($target === null) {
        abort(404, 'Booking not found.');
    }
    Auth::authorizeOwner((int) $target['user_id']);   // staff: own bookings only
    $back   = input('back') === 'view' ? url($self, ['view' => $id]) : (is_internal_url((string) ($_SERVER['HTTP_REFERER'] ?? '')) ? $_SERVER['HTTP_REFERER'] : url($self));

    try {
        if ($action === 'confirm') {
            BookingService::confirm($id);
            flash('success', 'Booking confirmed.' . (setting_bool('send_client_emails', true) ? ' The client has been emailed.' : ''));
        } elseif ($action === 'cancel') {
            $notify = !empty($_POST['notify']);
            BookingService::cancel($id, 'admin', input('reason'), $notify);
            flash('success', 'Booking cancelled.' . ($notify && setting_bool('send_client_emails', true) ? ' The client has been notified.' : ''));
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirect($back);
}

$active = 'bookings';
$hostTz = host_tz()->getName();

/** Actions dropdown for a booking. */
function booking_actions(array $b, string $self, bool $onDetail = false): string
{
    $live   = in_array($b['status'], ['pending', 'confirmed'], true);
    $future = strtotime($b['end_utc'] . ' UTC') > time();
    $h  = '<div class="menu"><button type="button" data-menu-trigger class="btn btn-secondary btn-sm" aria-label="Actions">';
    $h .= 'Actions <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg></button>';
    $h .= '<div class="menu-panel hidden">';
    if (!$onDetail) {
        $h .= '<a class="menu-item" href="' . e(url($self, ['view' => $b['id']])) . '">View details</a>';
    }
    if ($b['status'] === 'pending') {
        $h .= '<form method="post">' . Csrf::field() . '<input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="' . (int) $b['id'] . '">'
            . ($onDetail ? '<input type="hidden" name="back" value="view">' : '')
            . '<button class="menu-item text-emerald-700">Confirm booking</button></form>';
    }
    if ($live && $future && !empty($b['event_slug'])) {
        $h .= '<a class="menu-item" href="' . e(url($self, ['reschedule' => $b['id']])) . '">Reschedule</a>';
    }
    $h .= '<a class="menu-item" href="' . e(url($self, ['ics' => $b['id']])) . '">Download .ics</a>';
    $hostCopy = array_merge($b, ['client_timezone' => host_tz()->getName()]);
    $h .= '<a class="menu-item" target="_blank" rel="noopener noreferrer" href="' . e(google_calendar_url($hostCopy)) . '">Add to Google Calendar</a>';
    $h .= '<a class="menu-item" target="_blank" rel="noopener noreferrer" href="' . e(outlook_calendar_url($hostCopy)) . '">Add to Outlook.com</a>';
    $h .= '<a class="menu-item" target="_blank" rel="noopener noreferrer" href="' . e(outlook_calendar_url($hostCopy, [], true)) . '">Add to Office 365</a>';
    $h .= '<a class="menu-item" href="mailto:' . e($b['client_email']) . '">Email client</a>';
    if ($live) {
        $h .= '<button type="button" class="menu-item danger" data-dialog-open="cancelDialog" data-id="' . (int) $b['id'] . '" data-client="' . e($b['client_name']) . '" data-when="' . e(fmt_range($b['start_utc'], $b['end_utc'])) . '" data-back="' . ($onDetail ? 'view' : '') . '">Cancel booking</button>';
    }
    return $h . '</div></div>';
}

/** Shared cancel dialog. */
function cancel_dialog(): string
{
    ob_start(); ?>
    <dialog id="cancelDialog" class="modal">
        <form method="post" class="p-6">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="id" data-fill="id">
            <input type="hidden" name="back" data-fill="back">
            <div class="flex items-start gap-4">
                <span class="grid h-10 w-10 flex-none place-items-center rounded-full bg-rose-100 text-rose-600">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/></svg>
                </span>
                <div class="min-w-0">
                    <h3 class="text-base font-semibold">Cancel booking</h3>
                    <p class="mt-1 text-sm text-slate-500"><span data-fill="client" class="font-medium text-slate-700"></span> · <span data-fill="when"></span></p>
                </div>
            </div>
            <label class="mt-5 block">
                <span class="field-label">Reason <span class="font-normal text-slate-400">(optional, included in the email)</span></span>
                <textarea name="reason" rows="3" maxlength="500" class="field" placeholder="Sorry, something came up. Please pick another time."></textarea>
            </label>
            <label class="mt-4 flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="notify" value="1" checked class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                Email the client a cancellation (with calendar update)
            </label>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" class="btn btn-secondary" data-dialog-close>Keep booking</button>
                <button class="btn btn-danger-solid">Cancel booking</button>
            </div>
        </form>
    </dialog>
    <?php
    return (string) ob_get_clean();
}

// =====================================================================
// RESCHEDULE VIEW
// =====================================================================
if (($resId = (int) input('reschedule', '0', 'get')) > 0) {
    $b = BookingService::find($resId);
    if ($b) {
        Auth::authorizeOwner((int) $b['user_id']);
    }
    if (!$b || !in_array($b['status'], ['pending', 'confirmed'], true) || empty($b['event_slug'])) {
        flash('error', 'This booking cannot be rescheduled.');
        redirect($self);
    }
    $pageTitle     = 'Reschedule booking';
    $pageSubtitle  = $b['client_name'] . ' · ' . $b['event_title'];
    $headerActions = '<a class="btn btn-secondary" href="' . e(url($self, ['view' => $b['id']])) . '">Cancel</a>';
    require APP_DIR . '/views/admin_header.php';
    ?>
    <div class="grid gap-6 lg:grid-cols-3">
        <aside data-event-aside class="card h-fit p-5 text-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Current time</p>
            <p class="mt-1 font-medium text-slate-500 line-through decoration-slate-300"><?= e(fmt_range($b['start_utc'], $b['end_utc'])) ?></p>
            <div class="mt-4 rounded-xl bg-brand-50 p-3 text-xs text-brand-800">As an admin you can pick any open slot, even inside the minimum-notice period. The client gets an updated invite automatically.</div>
        </aside>
        <div class="card p-3 sm:p-6 lg:col-span-2">
            <?php
            $widget = [
                'mode'        => 'admin-reschedule',
                'slug'        => $b['event_slug'],
                'bookingId'   => (int) $b['id'],
                'durationMin' => (int) $b['duration_minutes'],
                'submitUrl'   => url('api/reschedule.php'),
                'title'       => 'Pick a new date & time',
                'presetTz'    => $hostTz,
            ];
            require APP_DIR . '/views/booking_widget.php';
            ?>
        </div>
    </div>
    <?php
    $scripts = ['js/booking.js'];
    require APP_DIR . '/views/admin_footer.php';
    exit;
}

// =====================================================================
// DETAIL VIEW
// =====================================================================
if (($viewId = (int) input('view', '0', 'get')) > 0) {
    $b = BookingService::find($viewId);
    if (!$b) {
        flash('error', 'Booking not found.');
        redirect($self);
    }
    Auth::authorizeOwner((int) $b['user_id']);
    $prev = $b['rescheduled_from_id'] ? BookingService::find((int) $b['rescheduled_from_id']) : null;
    $next = Database::fetch('SELECT id, user_id, start_utc, end_utc, status FROM bookings WHERE rescheduled_from_id = ? ORDER BY id DESC LIMIT 1', [$b['id']]);
    // An event type can move to another host: don't show staff the part that is no longer theirs.
    $prev = $prev && Auth::canAccessUser((int) $prev['user_id']) ? $prev : null;
    $next = $next && Auth::canAccessUser((int) $next['user_id']) ? $next : null;
    $answers = booking_answers($b);

    $pageTitle     = $b['client_name'];
    $pageSubtitle  = $b['event_title'] . ' · ' . fmt_duration((int) $b['duration_minutes']);
    $headerActions = '<a class="btn btn-secondary" href="' . e(url($self)) . '">← All bookings</a>' . booking_actions($b, $self, true);
    require APP_DIR . '/views/admin_header.php';
    $clientDiffers = $b['client_timezone'] !== $hostTz;
    ?>
    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card p-6 lg:col-span-2">
            <div class="flex flex-wrap items-center gap-3">
                <?= status_badge($b['status']) ?>
                <?php if ($b['status'] === 'pending'): ?>
                    <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><input type="hidden" name="back" value="view">
                        <button class="btn btn-success btn-sm">Confirm booking</button></form>
                <?php endif; ?>
            </div>
            <dl class="mt-6 grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">When (your time)</dt>
                    <dd class="mt-1 text-lg font-semibold text-slate-900 <?= in_array($b['status'], ['cancelled', 'rescheduled'], true) ? 'line-through decoration-slate-300' : '' ?>"><?= e(fmt_range($b['start_utc'], $b['end_utc'])) ?></dd>
                    <?php if ($clientDiffers): ?><dd class="mt-0.5 text-sm text-slate-500">Client's time: <?= e(fmt_range($b['start_utc'], $b['end_utc'], $b['client_timezone'])) ?></dd><?php endif; ?>
                </div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Email</dt><dd class="mt-1 text-sm"><a class="text-brand-600 hover:underline" href="mailto:<?= e($b['client_email']) ?>"><?= e($b['client_email']) ?></a></dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Phone</dt><dd class="mt-1 text-sm"><?= $b['client_phone'] ? '<a class="text-brand-600 hover:underline" href="tel:' . e(preg_replace('/[^0-9+]/', '', $b['client_phone'])) . '">' . e($b['client_phone']) . '</a>' : '<span class="text-slate-400">—</span>' ?></dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Client timezone</dt><dd class="mt-1 text-sm"><?= e(timezone_label($b['client_timezone'])) ?></dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Location</dt><dd class="mt-1 text-sm break-words"><?= $b['location'] ? location_html($b['location']) : '<span class="text-slate-400">—</span>' ?></dd></div>
                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Notes from client</dt>
                    <dd class="mt-1 whitespace-pre-line rounded-xl bg-slate-50 p-4 text-sm text-slate-700"><?= $b['client_notes'] ? e($b['client_notes']) : '<span class="text-slate-400">No notes.</span>' ?></dd>
                </div>
                <?php foreach ($answers as $a): ?>
                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-400"><?= e($a['label']) ?></dt>
                    <dd class="mt-1 whitespace-pre-line text-sm text-slate-700"><?= $a['answer'] !== '' ? e($a['answer']) : '<span class="text-slate-400">—</span>' ?></dd>
                </div>
                <?php endforeach; ?>
                <?php if (Auth::isAdmin()): ?>
                <div class="sm:col-span-2 flex items-center gap-3 border-t border-slate-100 pt-4">
                    <?= avatar_html(['name' => $b['host_name'], 'avatar_path' => $b['host_avatar']], 'h-8 w-8 text-xs') ?>
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Host</dt><dd class="text-sm font-medium"><?= e((string) $b['host_name']) ?></dd></div>
                </div>
                <?php endif; ?>
                <?php if ($b['status'] === 'cancelled'): ?>
                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-400">Cancelled by <?= e($b['cancelled_by'] ?? '') ?></dt>
                    <dd class="mt-1 text-sm text-slate-700"><?= $b['cancel_reason'] ? nl2br(e($b['cancel_reason'])) : '<span class="text-slate-400">No reason given.</span>' ?></dd>
                </div>
                <?php endif; ?>
            </dl>
        </section>

        <aside class="space-y-6">
            <section class="card p-5">
                <h2 class="text-sm font-semibold">Add to calendar</h2>
                <?php $links = array_merge(calendar_links(array_merge($b, ['client_timezone' => $hostTz])), ['ics' => url($self, ['ics' => $b['id']])]); $compact = true; require APP_DIR . '/views/calendar_buttons.php'; ?>
            </section>
            <section class="card p-5 text-sm">
                <h2 class="text-sm font-semibold">History</h2>
                <ol class="mt-3 space-y-3 border-l border-slate-200 pl-4">
                    <li><p class="font-medium text-slate-700">Booked</p><p class="text-xs text-slate-500"><?= e(fmt_date($b['created_at']) . ', ' . fmt_time($b['created_at'])) ?></p></li>
                    <?php if ($prev): ?>
                    <li><p class="font-medium text-slate-700">Moved from</p><a class="text-xs text-brand-600 hover:underline" href="<?= e(url($self, ['view' => $prev['id']])) ?>"><?= e(fmt_range($prev['start_utc'], $prev['end_utc'])) ?></a></li>
                    <?php endif; ?>
                    <?php if ($next): ?>
                    <li><p class="font-medium text-slate-700">Rescheduled to</p><a class="text-xs text-brand-600 hover:underline" href="<?= e(url($self, ['view' => $next['id']])) ?>"><?= e(fmt_range($next['start_utc'], $next['end_utc'])) ?></a></li>
                    <?php endif; ?>
                    <?php if ($b['updated_at'] !== $b['created_at']): ?>
                    <li><p class="font-medium text-slate-700">Last updated</p><p class="text-xs text-slate-500"><?= e(fmt_date($b['updated_at']) . ', ' . fmt_time($b['updated_at'])) ?></p></li>
                    <?php endif; ?>
                </ol>
                <p class="mt-4 font-mono text-[11px] text-slate-400">Ref <?= e(substr($b['uid'], 0, 8)) ?></p>
            </section>
        </aside>
    </div>
    <?= cancel_dialog() ?>
    <?php
    require APP_DIR . '/views/admin_footer.php';
    exit;
}

// =====================================================================
// LIST VIEW
// =====================================================================
$tabs = [
    'upcoming'    => ['Upcoming',    "b.status IN ('pending','confirmed') AND b.end_utc >= UTC_TIMESTAMP()", 'b.start_utc ASC'],
    'pending'     => ['Pending',     "b.status = 'pending' AND b.end_utc >= UTC_TIMESTAMP()",                'b.start_utc ASC'],
    'past'        => ['Past',        "b.status IN ('pending','confirmed') AND b.end_utc < UTC_TIMESTAMP()",  'b.start_utc DESC'],
    'cancelled'   => ['Cancelled',   "b.status = 'cancelled'",                                               'b.start_utc DESC'],
    'rescheduled' => ['Rescheduled', "b.status = 'rescheduled'",                                             'b.start_utc DESC'],
    'all'         => ['All',         '1 = 1',                                                                'b.start_utc DESC'],
];
$tab = input('tab', 'upcoming', 'get');
if (!isset($tabs[$tab])) $tab = 'upcoming';

$q       = mb_substr(input('q', '', 'get'), 0, 100);
$eventId = (int) input('event', '0', 'get');
$scope   = scope_user_id(true);   // staff: own only; admin: ?user= or all
$page    = max(1, (int) input('page', '1', 'get'));
$perPage = 20;

$where  = [];
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(b.client_name LIKE ? OR b.client_email LIKE ? OR b.event_title LIKE ? OR b.client_phone LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($eventId > 0) {
    $where[]  = 'b.event_type_id = ?';
    $params[] = $eventId;
}
if ($scope !== null) {
    $where[]  = 'b.user_id = ?';
    $params[] = $scope;
}
$filterSql = $where ? ' AND ' . implode(' AND ', $where) : '';

// ---- CSV export (current tab + filters) ----
if (input('export', '', 'get') === 'csv') {
    [, $cond, $orderBy] = $tabs[$tab];
    $rows = Database::fetchAll(BookingService::SELECT . " WHERE {$cond}{$filterSql} ORDER BY {$orderBy} LIMIT 20000", $params);
    $tzName = host_tz()->getName();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bookings-' . $tab . '-' . (new DateTimeImmutable('now', host_tz()))->format('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
    fputcsv($out, ['Reference', 'Status', "Date ({$tzName})", 'Start', 'End', 'Duration (min)', 'Event type', 'Host', 'Client name', 'Client email', 'Client phone', 'Client timezone', 'Notes', 'Answers', 'Location', 'Cancelled by', 'Cancel reason', 'Booked at (UTC)'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_cell', [
            substr($r['uid'], 0, 8), $r['status'],
            in_tz($r['start_utc'])->format('Y-m-d'), in_tz($r['start_utc'])->format('H:i'), in_tz($r['end_utc'])->format('H:i'),
            $r['duration_minutes'], $r['event_title'], $r['host_name'], $r['client_name'], $r['client_email'], $r['client_phone'],
            $r['client_timezone'], $r['client_notes'], booking_answers_text($r), $r['location'], $r['cancelled_by'], $r['cancel_reason'], $r['created_at'],
        ]), ',', '"', '');
    }
    fclose($out);
    exit;
}

$counts = [];
foreach ($tabs as $key => [, $cond]) {
    $counts[$key] = (int) Database::value("SELECT COUNT(*) FROM bookings b WHERE {$cond}{$filterSql}", $params);
}
[$tabLabel, $cond, $orderBy] = $tabs[$tab];
$total  = $counts[$tab];
$pages  = max(1, (int) ceil($total / $perPage));
$page   = min($page, $pages);
$offset = ($page - 1) * $perPage;

$rows = Database::fetchAll(
    BookingService::SELECT . " WHERE {$cond}{$filterSql} ORDER BY {$orderBy} LIMIT {$perPage} OFFSET {$offset}",
    $params
);
$eventsList = Database::fetchAll('SELECT id, title FROM event_types' . ($scope ? ' WHERE user_id = ?' : '') . ' ORDER BY sort_order, title', $scope ? [$scope] : []);
$showHostCol = Auth::isAdmin() && $scope === null && count(team_users()) > 1;

$qs = static fn (array $over) => url('admin/bookings.php', array_filter(array_merge(['tab' => $tab, 'q' => $q, 'event' => $eventId ?: null, 'user' => Auth::isAdmin() ? $scope : null], $over), static fn ($v) => $v !== null && $v !== ''));

$pageTitle     = 'Bookings';
$pageSubtitle  = 'Times shown in ' . timezone_label($hostTz) . '.';
$headerActions = user_filter_html($scope, true, ['tab' => $tab, 'q' => $q, 'event' => $eventId ?: null])
    . '<a class="btn btn-secondary" href="' . e($qs(['export' => 'csv', 'page' => null])) . '"><svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>Export CSV</a>';
require APP_DIR . '/views/admin_header.php';
?>
<div class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200">
    <?php foreach ($tabs as $key => [$label]): $on = $key === $tab; ?>
    <a href="<?= e($qs(['tab' => $key, 'page' => null])) ?>" class="-mb-px flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium transition <?= $on ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800' ?>">
        <?= e($label) ?>
        <span class="rounded-full px-2 py-0.5 text-xs <?= $on ? 'bg-brand-50 text-brand-700' : ($key === 'pending' && $counts[$key] ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500') ?>"><?= $counts[$key] ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form method="get" class="mb-5 flex flex-col gap-3 sm:flex-row">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <?php if (Auth::isAdmin() && $scope): ?><input type="hidden" name="user" value="<?= (int) $scope ?>"><?php endif; ?>
    <div class="relative flex-1">
        <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
        <input name="q" value="<?= e($q) ?>" placeholder="Search name, email, phone or event…" class="field pl-9">
    </div>
    <select name="event" class="field sm:w-56" onchange="this.form.submit()">
        <option value="">All event types</option>
        <?php foreach ($eventsList as $ev): ?><option value="<?= (int) $ev['id'] ?>" <?= $eventId === (int) $ev['id'] ? 'selected' : '' ?>><?= e($ev['title']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-secondary">Search</button>
    <?php if ($q !== '' || $eventId): ?><a class="btn btn-ghost" href="<?= e(url($self, ['tab' => $tab])) ?>">Clear</a><?php endif; ?>
</form>

<?php if (!$rows): ?>
    <div class="card px-6 py-16 text-center">
        <p class="text-sm font-medium text-slate-700">No <?= e(strtolower($tabLabel)) ?> bookings<?= $q !== '' ? ' match your search' : '' ?>.</p>
        <?php if ($tab === 'upcoming' && $q === ''): ?><p class="mt-1 text-sm text-slate-500">Share your booking link and new meetings will appear here.</p><?php endif; ?>
    </div>
<?php else: ?>
<div class="card overflow-visible">
    <!-- Desktop table -->
    <table class="hidden w-full text-left text-sm md:table">
        <thead class="border-b border-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-400">
            <tr><th class="px-5 py-3">When</th><th class="px-5 py-3">Client</th><th class="px-5 py-3">Event</th><?php if ($showHostCol): ?><th class="px-5 py-3">Host</th><?php endif; ?><th class="px-5 py-3">Status</th><th class="px-5 py-3 text-right"></th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            <?php foreach ($rows as $b): ?>
            <tr class="transition hover:bg-slate-50/60">
                <td class="whitespace-nowrap px-5 py-4">
                    <a href="<?= e(url($self, ['view' => $b['id']])) ?>" class="block">
                        <p class="font-semibold text-slate-900"><?= e(in_tz($b['start_utc'])->format('D, M j, Y')) ?></p>
                        <p class="text-xs text-slate-500"><?= e(fmt_time($b['start_utc']) . ' – ' . fmt_time($b['end_utc'])) ?></p>
                    </a>
                </td>
                <td class="max-w-[220px] px-5 py-4">
                    <p class="truncate font-medium text-slate-900"><?= e($b['client_name']) ?></p>
                    <p class="truncate text-xs text-slate-500"><?= e($b['client_email']) ?></p>
                </td>
                <td class="px-5 py-4">
                    <span class="inline-flex items-center gap-2 text-slate-700"><span class="h-2.5 w-2.5 rounded-full" style="background: <?= e($b['color'] ?? '#94a3b8') ?>"></span><?= e($b['event_title']) ?></span>
                </td>
                <?php if ($showHostCol): ?><td class="px-5 py-4"><span class="flex items-center gap-2 text-slate-600"><?= avatar_html(['name' => $b['host_name'], 'avatar_path' => $b['host_avatar']], 'h-6 w-6 text-[10px]') ?><span class="truncate"><?= e((string) $b['host_name']) ?></span></span></td><?php endif; ?>
                <td class="px-5 py-4"><?= status_badge($b['status']) ?></td>
                <td class="px-5 py-4 text-right"><?= booking_actions($b, $self) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <!-- Mobile cards -->
    <div class="divide-y divide-slate-100 md:hidden">
        <?php foreach ($rows as $b): ?>
        <div class="flex items-start gap-3 p-4">
            <span class="mt-1.5 h-2.5 w-2.5 flex-none rounded-full" style="background: <?= e($b['color'] ?? '#94a3b8') ?>"></span>
            <a href="<?= e(url($self, ['view' => $b['id']])) ?>" class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-slate-900"><?= e($b['client_name']) ?></p>
                <p class="text-xs text-slate-500"><?= e(in_tz($b['start_utc'])->format('D, M j') . ' · ' . fmt_time($b['start_utc'])) ?> · <?= e($b['event_title']) ?></p>
                <div class="mt-2"><?= status_badge($b['status']) ?></div>
            </a>
            <?= booking_actions($b, $self) ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($pages > 1): ?>
<div class="mt-5 flex items-center justify-between text-sm">
    <p class="text-slate-500">Showing <?= $offset + 1 ?>–<?= min($offset + $perPage, $total) ?> of <?= $total ?></p>
    <div class="flex gap-2">
        <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?= cancel_dialog() ?>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
