<?php
/**
 * Connected calendars, five ways:
 *   Google (OAuth, two-way) · Microsoft 365 / Outlook (OAuth, two-way) · Apple iCloud (CalDAV, two-way) ·
 *   iCal URL (read-only) · uploaded .ics file
 * Busy events can block booking slots and appear on the admin calendar.
 * Everyone manages only their own connections; all credentials are encrypted at rest.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$self = 'admin/calendars.php';
$uid  = (int) Auth::id();

/** Own calendar row or 404 (feeds are private to their owner). */
function own_calendar(int $id, int $uid): array
{
    $row = Database::fetch('SELECT * FROM external_calendars WHERE id = ? AND user_id = ?', [$id, $uid]);
    if (!$row) {
        abort(404, 'Calendar not found.');
    }
    return $row;
}

/** Own account row or 404. */
function own_account(int $id, int $uid): array
{
    $row = Database::fetch('SELECT * FROM calendar_accounts WHERE id = ? AND user_id = ?', [$id, $uid]);
    if (!$row) {
        abort(404, 'Account not found.');
    }
    return $row;
}

/** Read an uploaded .ics file (never stored on disk by us). Returns [content, file name]. */
function uploaded_ics(): array
{
    $f   = $_FILES['ics'] ?? null;
    $err = is_array($f) && !is_array($f['error']) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('The file is too large (max 5 MB).');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
        throw new InvalidArgumentException('Choose an .ics file first.');
    }
    if (strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION)) !== 'ics') {
        throw new InvalidArgumentException('Only .ics calendar files can be imported.');
    }
    if (filesize($f['tmp_name']) > HttpClient::MAX_BYTES) {
        throw new InvalidArgumentException('The file is too large (max 5 MB).');
    }
    $ics = (string) file_get_contents($f['tmp_name']);
    if (!str_contains(substr($ics, 0, 4096), 'BEGIN:VCALENDAR')) {
        throw new InvalidArgumentException('This is not a calendar file. In your calendar app, use Export to create an .ics file.');
    }
    return [$ics, clean_line(pathinfo((string) $f['name'], PATHINFO_FILENAME), 100)];
}

/** Sync an account's active calendars. @return array{0:int, 1:int} [ok, failed] */
function sync_account(int $accountId, bool $onlyNew = false): array
{
    $ok = $bad = 0;
    $start = time();
    foreach (Database::fetchAll('SELECT * FROM external_calendars WHERE account_id = ? AND is_active = 1' . ($onlyNew ? ' AND last_success_at IS NULL' : ''), [$accountId]) as $cal) {
        if (time() - $start > 40) {
            break;   // the cron job does the rest
        }
        CalendarSync::sync($cal)['ok'] ? $ok++ : $bad++;
    }
    return [$ok, $bad];
}

function sync_flash(array $cal, array $r): void
{
    $r['ok']
        ? flash('success', "“{$cal['label']}” synced: {$r['count']} event" . ($r['count'] === 1 ? '' : 's') . ' in the next months.')
        : flash('error', "“{$cal['label']}” could not be synced: {$r['error']}");
}

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $id     = (int) input('id');
    $providers = calendar_providers();

    // ---- Apple iCloud ----
    if ($action === 'apple_connect') {
        try {
            $email = valid_email(input('apple_email'));
            if ($email === null) {
                throw new InvalidArgumentException('Enter the email address of your Apple ID.');
            }
            $secret = CalDavService::secret($email, CalDavService::normalizeAppPassword((string) ($_POST['apple_password'] ?? '')));
            $home   = CalDavService::discover(['secret_enc' => $secret]);   // proves the sign-in works before anything is saved
            $acc    = CalendarAccounts::find(CalendarAccounts::save($uid, 'caldav', $email, ['secret_enc' => $secret, 'home_url' => $home]));
            $n      = CalendarAccounts::refreshCalendars($acc);
            sync_account((int) $acc['id']);
            flash('success', "iCloud connected: {$n} calendar(s) found. Check below which ones block your time and where bookings go.");
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', $e->getMessage());
            with_old_input(['apple_email' => input('apple_email')]);
            redirect($self . '#add-apple');
        }
        redirect($self);
    }

    // ---- Google, Microsoft and Apple accounts ----
    if (str_starts_with($action, 'account_')) {
        $acc = own_account($id, $uid);
        try {
            switch ($action) {
                case 'account_save':
                    foreach (Database::fetchAll('SELECT id FROM external_calendars WHERE account_id = ?', [$id]) as $c) {
                        $block = !empty($_POST['block'][$c['id']]) ? 1 : 0;
                        $show  = !empty($_POST['show'][$c['id']]) ? 1 : 0;
                        Database::execute('UPDATE external_calendars SET block_conflicts = ?, show_on_calendar = ?, is_active = ? WHERE id = ?', [$block, $show, $block | $show, (int) $c['id']]);
                    }
                    CalendarAccounts::setTarget($acc, (int) input('target'));
                    [, $bad] = sync_account($id, true);
                    flash($bad ? 'warning' : 'success', $bad ? 'Saved, but some calendars could not be read (see below).' : 'Calendar choices saved.');
                    break;
                case 'account_test':
                    CalendarAccounts::test($acc);
                    flash('success', 'Connection works: ' . CalendarAccounts::name($acc['method']) . ' accepted the sign-in.');
                    break;
                case 'account_sync':
                    CalendarAccounts::refreshCalendars($acc);
                    [$ok, $bad] = sync_account($id);
                    $push = CalendarPush::retryDue(20);
                    flash($bad || $push['failed'] ? 'warning' : 'success', "{$ok} calendar(s) synced" . ($bad ? ", {$bad} failed" : '') . ($push['done'] ? ", {$push['done']} booking(s) written" : '') . '.');
                    break;
                case 'account_push':
                    CalendarPush::queueUpcoming($acc);
                    $push = CalendarPush::retryDue(25);
                    $left = (int) Database::value("SELECT COUNT(*) FROM booking_sync WHERE account_id = ? AND status = 'pending'", [$id]);
                    flash($push['failed'] ? 'warning' : 'success', $left ? "{$push['done']} booking(s) added; {$left} more follow with the next cron run." : 'Your upcoming bookings are in this calendar.');
                    break;
                case 'account_disconnect':
                    CalendarAccounts::disconnect($acc);
                    flash('success', 'Disconnected. Saved sign-in and cached events were deleted; events already in your calendar stay there.' . ($acc['method'] === 'microsoft' ? ' To remove the app at Microsoft too, open myapps.microsoft.com (work) or account.live.com/consent/Manage (personal).' : ''));
                    break;
            }
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect($self);
    }

    // ---- .ics upload ----
    if ($action === 'upload' || $action === 'replace') {
        try {
            [$ics, $name] = uploaded_ics();
            $hash = token_hash('upload|' . $ics);
            if (Database::value('SELECT id FROM external_calendars WHERE user_id = ? AND url_hash = ?', [$uid, $hash])) {
                throw new InvalidArgumentException('You already imported this file.');
            }
            if ($action === 'replace') {
                $cal = own_calendar($id, $uid);
                if ($cal['method'] !== 'upload') abort(404, 'Calendar not found.');
                Database::update('external_calendars', ['url_hash' => $hash, 'url_hint' => $name . '.ics'], 'id = :id', ['id' => $id]);
            } else {
                if ((int) Database::value('SELECT COUNT(*) FROM external_calendars WHERE user_id = ? AND account_id IS NULL', [$uid]) >= CalendarSync::MAX_PER_USER) {
                    throw new InvalidArgumentException('You can add up to ' . CalendarSync::MAX_PER_USER . ' links and files.');
                }
                $id = Database::insert('external_calendars', [
                    'user_id' => $uid, 'method' => 'upload', 'provider' => 'other', 'url_enc' => '', 'url_hash' => $hash, 'url_hint' => $name . '.ics',
                    'label' => clean_line(input('label'), 100) ?: ($name ?: 'Imported file'),
                    'color' => preg_match('/^#[0-9a-fA-F]{6}$/', input('color')) ? strtoupper(input('color')) : '#64748B',
                    'block_conflicts' => !empty($_POST['block_conflicts']) ? 1 : 0, 'show_on_calendar' => !empty($_POST['show_on_calendar']) ? 1 : 0,
                ]);
            }
            $n = CalendarSync::importFile(own_calendar($id, $uid), $ics);
            flash($n ? 'success' : 'warning', $n ? "Imported {$n} event(s) from {$name}.ics." : 'The file was read, but it has no events from the last month or the next two years.');
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect($self . '#add-upload');
        }
        redirect($self);
    }
    if ($action === 'test') {
        $cal = own_calendar($id, $uid);
        try {
            CalendarSync::download(decrypt_secret($cal['url_enc']));
            flash('success', "Connection works: “{$cal['label']}” returned a calendar.");
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', "“{$cal['label']}”: {$e->getMessage()}");
        }
        redirect($self);
    }

    if ($action === 'add' || $action === 'update') {
        $existing = $action === 'update' ? own_calendar($id, $uid) : null;
        if ($existing && $existing['account_id'] !== null) abort(404, 'Calendar not found.');
        if ($existing && $existing['method'] === 'upload') $_POST['url'] = '';
        $label    = clean_line(input('label'), 100);
        $color    = preg_match('/^#[0-9a-fA-F]{6}$/', input('color')) ? strtoupper(input('color')) : '#64748B';
        $rawUrl   = input('url');
        $data = [
            'label'            => $label !== '' ? $label : 'My calendar',
            'color'            => $color,
            'block_conflicts'  => !empty($_POST['block_conflicts']) ? 1 : 0,
            'show_on_calendar' => !empty($_POST['show_on_calendar']) ? 1 : 0,
        ];
        try {
            if ($rawUrl !== '' || !$existing) {
                $url  = CalendarSync::normalize($rawUrl);
                $hash = token_hash(strtolower($url));
                if (Database::value('SELECT id FROM external_calendars WHERE user_id = ? AND url_hash = ? AND id <> ?', [$uid, $hash, $id])) {
                    throw new InvalidArgumentException('This calendar is already connected.');
                }
                $data += ['url_enc' => encrypt_secret($url), 'url_hash' => $hash, 'url_hint' => CalendarSync::hint($url)];
            }
            $prov = input('provider');
            $data['provider'] = isset($providers[$prov]) && $prov !== 'auto' ? $prov : CalendarSync::detectProvider($rawUrl !== '' ? $rawUrl : 'x');
            if ($existing && $prov === 'auto') {
                $data['provider'] = $existing['provider'];
            }
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash('error', $e->getMessage());
            with_old_input($_POST);
            redirect($self . ($existing ? '' : '#add-ics'));
        }

        if ($existing) {
            Database::update('external_calendars', $data, 'id = :id', ['id' => $id]);
            $cal = own_calendar($id, $uid);
            if (isset($data['url_enc'])) {
                sync_flash($cal, CalendarSync::sync($cal));
            } else {
                flash('success', 'Calendar settings saved.');
            }
        } else {
            if ((int) Database::value('SELECT COUNT(*) FROM external_calendars WHERE user_id = ? AND account_id IS NULL', [$uid]) >= CalendarSync::MAX_PER_USER) {
                flash('error', 'You can connect up to ' . CalendarSync::MAX_PER_USER . ' calendars.');
                redirect($self);
            }
            $newId = Database::insert('external_calendars', $data + ['user_id' => $uid]);
            sync_flash(own_calendar($newId, $uid), CalendarSync::sync(own_calendar($newId, $uid)));
        }
        redirect($self);
    }

    if ($action === 'sync') {
        $cal = own_calendar($id, $uid);
        sync_flash($cal, CalendarSync::sync($cal));
        redirect($self);
    }
    if ($action === 'sync_all') {
        $ok = $bad = 0;
        foreach (Database::fetchAll('SELECT * FROM external_calendars WHERE user_id = ? AND is_active = 1 AND method <> ?', [$uid, 'upload']) as $cal) {
            CalendarSync::sync($cal)['ok'] ? $ok++ : $bad++;
        }
        flash($bad ? 'warning' : 'success', "{$ok} calendar(s) synced" . ($bad ? ", {$bad} failed (see below)" : '') . '.');
        redirect($self);
    }
    if (in_array($action, ['toggle_block', 'toggle_show', 'toggle_active'], true)) {
        if (own_calendar($id, $uid)['account_id'] !== null) abort(404, 'Calendar not found.');   // set in the account card
        $col = ['toggle_block' => 'block_conflicts', 'toggle_show' => 'show_on_calendar', 'toggle_active' => 'is_active'][$action];
        Database::execute("UPDATE external_calendars SET `{$col}` = 1 - `{$col}` WHERE id = ?", [$id]);
        flash('success', 'Saved.');
        redirect($self);
    }
    if ($action === 'delete') {
        $cal = own_calendar($id, $uid);
        if ($cal['account_id'] !== null) abort(404, 'Calendar not found.');
        Database::execute('DELETE FROM external_calendars WHERE id = ?', [$id]);   // cached events cascade
        flash('success', "“{$cal['label']}” disconnected and its cached events removed.");
        redirect($self);
    }
}

$cals = Database::fetchAll('SELECT * FROM external_calendars WHERE user_id = ? AND account_id IS NULL ORDER BY created_at', [$uid]);
$accounts = CalendarAccounts::forUser($uid);
$accountCals = [];
foreach (Database::fetchAll('SELECT * FROM external_calendars WHERE user_id = ? AND account_id IS NOT NULL ORDER BY can_write DESC, id', [$uid]) as $c) {
    $accountCals[(int) $c['account_id']][] = $c;
}
$waiting = array_column(Database::fetchAll("SELECT account_id, COUNT(*) AS n FROM booking_sync WHERE user_id = ? AND status IN ('pending', 'failed') GROUP BY account_id", [$uid]), 'n', 'account_id');
$feedUrl = UserService::feedUrl(Database::fetch('SELECT feed_token_enc FROM users WHERE id = ?', [$uid]) ?? []);
$statusBadge = static function (string $state): string {
    [$text, $cls] = [
        'connected' => ['Connected', 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'],
        'expired'   => ['Token Expired', 'bg-amber-50 text-amber-800 ring-amber-600/30'],
        'error'     => ['Sync Error', 'bg-rose-50 text-rose-700 ring-rose-600/20'],
        'imported'  => ['Imported', 'bg-slate-100 text-slate-600 ring-slate-500/20'],
        'waiting'   => ['Not synced yet', 'bg-slate-100 text-slate-600 ring-slate-500/20'],
    ][$state];
    return '<span class="flex-none rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset ' . $cls . '">' . $text . '</span>';
};
$team = Auth::isAdmin()
    ? Database::fetchAll('SELECT c.id, c.label, c.provider, c.last_status, c.last_synced_at, c.last_success_at, c.event_count, c.last_error, u.name AS owner
                            FROM external_calendars c JOIN users u ON u.id = c.user_id WHERE c.user_id <> ? AND c.is_active = 1 ORDER BY u.name, c.label', [$uid])
    : [];
$providers = calendar_providers();
$swatches  = ['#4285F4', '#0A64AD', '#111827', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#64748B'];

$pageTitle     = 'Connected calendars';
$pageSubtitle  = 'Busy times from your own calendars disappear from your booking page, and new bookings can go straight into them.';
$active        = 'calendars';
$headerActions = $cals || $accounts ? '<form method="post">' . Csrf::field() . '<input type="hidden" name="action" value="sync_all"><button class="btn btn-secondary"><svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99"/></svg>Sync all now</button></form>' : '';
require APP_DIR . '/views/admin_header.php';
?>
<div class="grid gap-8 xl:grid-cols-5">
    <div class="space-y-6 xl:col-span-3">
        <?php if (!$cals && !$accounts): ?>
        <div class="card flex flex-col items-center px-6 py-12 text-center">
            <div class="flex gap-3"><?= provider_icon('google', 'h-8 w-8') ?><?= provider_icon('microsoft', 'h-8 w-8') ?><?= provider_icon('apple', 'h-8 w-8') ?></div>
            <h2 class="mt-5 text-base font-semibold">No calendars connected yet</h2>
            <p class="mt-1 max-w-sm text-sm text-slate-500">Choose a method below. Google, Microsoft and iCloud can also receive your new bookings.</p>
        </div>
        <?php endif; ?>

        <?php foreach ($accounts as $a): $isOauth = $a['method'] !== 'caldav'; $list = $accountCals[(int) $a['id']] ?? []; $aid = (int) $a['id']; ?>
        <article class="card overflow-hidden" data-account="<?= $aid ?>">
            <div class="flex items-start gap-4 p-5">
                <span class="mt-0.5 grid h-10 w-10 flex-none place-items-center rounded-xl bg-slate-50 ring-1 ring-slate-200"><?= provider_icon(CalendarAccounts::provider($a['method']), 'h-5 w-5') ?></span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2"><h2 class="text-base font-semibold"><?= ['google' => 'Google Calendar', 'microsoft' => 'Microsoft 365 / Outlook', 'caldav' => 'Apple iCloud'][$a['method']] ?></h2><?= $statusBadge($a['status']) ?><span class="text-xs text-slate-500">Two-way</span></div>
                    <p class="mt-0.5 truncate text-sm text-slate-500"><?= e(CalendarAccounts::email($a)) ?></p>
                    <?php if ($a['status'] !== 'connected' && $a['last_error']): ?><p class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800"><?= e($a['last_error']) ?></p><?php endif; ?>
                    <?php if (!empty($waiting[$aid])): ?><p class="mt-2 text-xs text-amber-700"><?= (int) $waiting[$aid] ?> booking(s) still waiting to be written here. They are retried automatically.</p><?php endif; ?>
                </div>
            </div>
            <form method="post" class="border-t border-slate-100">
                <?= Csrf::field() ?><input type="hidden" name="action" value="account_save"><input type="hidden" name="id" value="<?= $aid ?>">
                <ul class="divide-y divide-slate-100">
                    <?php foreach ($list as $c): $cid = (int) $c['id']; ?>
                    <li class="flex flex-wrap items-center gap-x-5 gap-y-2 px-5 py-3 text-sm">
                        <span class="flex min-w-0 basis-full items-center gap-2 sm:flex-1 sm:basis-auto"><span class="h-2.5 w-2.5 flex-none rounded-full" style="background: <?= e($c['color']) ?>"></span><span class="min-w-0"><span class="block truncate font-medium text-slate-800"><?= e($c['label']) ?></span>
                            <?php if ($c['is_active'] && $c['last_status'] === 'error'): ?><span class="block text-xs text-rose-700"><?= e($c['last_error']) ?><?= $c['last_success_at'] ? ' Using the last good copy from ' . e(time_ago($c['last_success_at'])) . '.' : '' ?></span>
                            <?php elseif ($c['is_active'] && $c['last_success_at']): ?><span class="block text-xs text-slate-500"><?= (int) $c['event_count'] ?> event<?= (int) $c['event_count'] === 1 ? '' : 's' ?> · <?= e(time_ago($c['last_success_at'])) ?></span><?php endif; ?></span></span>
                        <label class="flex min-h-[32px] items-center gap-2 text-slate-700"><input type="checkbox" name="block[<?= $cid ?>]" value="1" <?= $c['block_conflicts'] ? 'checked' : '' ?>> Block busy times</label>
                        <label class="flex min-h-[32px] items-center gap-2 text-slate-700"><input type="checkbox" name="show[<?= $cid ?>]" value="1" <?= $c['show_on_calendar'] ? 'checked' : '' ?>> Show</label>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <div class="flex flex-wrap items-end gap-3 border-t border-slate-100 bg-slate-50/60 px-5 py-4">
                    <div class="min-w-[14rem] flex-1">
                        <label class="field-label" for="target<?= $aid ?>">Add new bookings to</label>
                        <select id="target<?= $aid ?>" name="target" class="field">
                            <option value="0">Don't add bookings (read-only)</option>
                            <?php foreach ($list as $c): if (!$c['can_write']) continue; ?><option value="<?= (int) $c['id'] ?>" <?= (int) $a['push_calendar_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <button class="btn btn-primary">Save choices</button>
                </div>
            </form>
            <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3">
                <?php $act = static fn (string $name, string $label, string $confirm = '', string $cls = 'btn-secondary'): string => '<form method="post"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . Csrf::field() . '<input type="hidden" name="action" value="' . $name . '"><input type="hidden" name="id" value="' . $aid . '"><button class="btn ' . $cls . ' btn-sm">' . $label . '</button></form>'; ?>
                <?php if ($a['status'] === 'expired'): ?>
                    <?php if ($isOauth): ?><form method="post" action="<?= e(url('admin/oauth-' . $a['method'] . '.php')) ?>"><?= Csrf::field() ?><input type="hidden" name="account_id" value="<?= $aid ?>"><button class="btn btn-primary btn-sm">Reconnect</button></form>
                    <?php else: ?><a href="#add-apple" class="btn btn-primary btn-sm">Reconnect</a><?php endif; ?>
                <?php endif; ?>
                <?= $act('account_test', 'Test connection') ?><?= $act('account_sync', 'Sync now') ?>
                <?php if ($a['push_calendar_id']): ?><?= $act('account_push', 'Add upcoming bookings', 'Copy your upcoming confirmed bookings into this calendar? If you already subscribe to your booking feed there, you would see them twice.') ?><?php endif; ?>
                <span class="ml-auto"><?= $act('account_disconnect', 'Disconnect', 'Disconnect this account? The saved sign-in is deleted. Events already in your calendar stay there.', 'btn-ghost text-rose-600') ?></span>
            </div>
        </article>
        <?php endforeach; ?>

        <?php foreach ($cals as $c):
            $isFile = $c['method'] === 'upload';
            $ok = $c['last_status'] === 'ok';
            $err = $c['last_status'] === 'error';
            $stale = $err && $c['last_success_at'] !== null;
        ?>
        <article class="card overflow-hidden <?= $c['is_active'] ? '' : 'opacity-60' ?>">
            <div class="flex items-start gap-4 p-5">
                <span class="mt-0.5 grid h-10 w-10 flex-none place-items-center rounded-xl bg-slate-50 ring-1 ring-slate-200"><?= provider_icon($c['provider'], 'h-5 w-5') ?></span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="h-2.5 w-2.5 rounded-full" style="background: <?= e($c['color']) ?>"></span>
                        <h2 class="truncate text-base font-semibold"><?= e($c['label']) ?></h2>
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600"><?= $isFile ? 'Uploaded file' : e($providers[$c['provider']][0] ?? 'Other') . ' · read-only' ?></span>
                        <?= $statusBadge($isFile ? 'imported' : ($ok ? 'connected' : ($err ? 'error' : 'waiting'))) ?>
                        <?php if (!$c['is_active']): ?><?= status_badge('inactive') ?><?php endif; ?>
                    </div>
                    <p class="mt-0.5 truncate font-mono text-xs text-slate-400"><?= e($c['url_hint']) ?></p>
                    <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                        <?php if ($ok): ?>
                            <span class="inline-flex items-center gap-1 font-medium text-emerald-700"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span><?= $isFile ? 'Imported' : 'Synced' ?> <?= e(time_ago($c['last_success_at'])) ?></span>
                            <span class="text-slate-500"><?= (int) $c['event_count'] ?> upcoming event<?= (int) $c['event_count'] === 1 ? '' : 's' ?></span>
                        <?php elseif ($err): ?>
                            <span class="inline-flex items-center gap-1 font-medium text-rose-700"><span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>Sync failed <?= e(time_ago($c['last_synced_at'])) ?></span>
                            <?php if ($stale): ?><span class="text-amber-700">Using the last good copy from <?= e(time_ago($c['last_success_at'])) ?></span><?php endif; ?>
                        <?php else: ?>
                            <span class="text-slate-500">Not synced yet</span>
                        <?php endif; ?>
                    </p>
                    <?php if ($c['last_error']): ?>
                        <p class="mt-2 rounded-lg <?= $err ? 'bg-rose-50 text-rose-800' : 'bg-slate-50 text-slate-600' ?> px-3 py-2 text-xs"><?= e($c['last_error']) ?></p>
                    <?php endif; ?>
                </div>
                <div class="flex flex-none flex-col gap-2 sm:flex-row">
                <?php if ($isFile): ?>
                <form method="post" enctype="multipart/form-data"><?= Csrf::field() ?><input type="hidden" name="action" value="replace"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <label class="btn btn-secondary btn-sm cursor-pointer">Replace file<input type="file" name="ics" accept=".ics,text/calendar" class="sr-only" onchange="this.form.submit()"></label>
                </form>
                <?php else: foreach (['test' => 'Test connection', 'sync' => 'Sync now'] as $act2 => $lbl2): ?>
                <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="<?= $act2 ?>"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-secondary btn-sm w-full"><?= $lbl2 ?></button></form>
                <?php endforeach; endif; ?>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-x-6 gap-y-3 border-t border-slate-100 bg-slate-50/60 px-5 py-3 text-sm">
                <?php foreach ([['toggle_block', 'block_conflicts', 'Block busy times'], ['toggle_show', 'show_on_calendar', 'Show on admin calendar'], ['toggle_active', 'is_active', 'Active']] as [$act, $col, $lbl]): ?>
                <form method="post" class="flex items-center gap-2">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="<?= $act ?>"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <label class="switch"><input type="checkbox" <?= $c[$col] ? 'checked' : '' ?> onchange="this.form.submit()" aria-label="<?= e($lbl) ?>"><span></span></label>
                    <span class="text-slate-700"><?= e($lbl) ?></span>
                </form>
                <?php endforeach; ?>
                <div class="ml-auto flex gap-1">
                    <button type="button" class="btn btn-ghost btn-sm" data-dialog-open="editCal" data-id="<?= (int) $c['id'] ?>" data-label="<?= e($c['label']) ?>" data-color="<?= e($c['color']) ?>" data-provider="<?= e($c['provider']) ?>" data-block="<?= (int) $c['block_conflicts'] ?>" data-show="<?= (int) $c['show_on_calendar'] ?>">Edit</button>
                    <form method="post" data-confirm="Disconnect “<?= e($c['label']) ?>”? Its cached events are removed; your real calendar is not touched."><?= Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-ghost btn-sm text-rose-600">Remove</button></form>
                </div>
            </div>
        </article>
        <?php endforeach; ?>

        <!-- Add: choose a method -->
        <section class="card overflow-hidden" data-tabs>
            <h2 class="px-6 pt-6 text-base font-semibold">Connect a calendar</h2>
            <div class="mt-4 grid grid-cols-2 gap-2 px-6 sm:grid-cols-3" role="tablist" aria-label="Connection method">
                <?php foreach ([['google', 'google', 'Google', 'OAuth · two-way'], ['microsoft', 'microsoft', 'Microsoft 365 / Outlook', 'OAuth · two-way'], ['apple', 'apple', 'Apple iCloud', 'CalDAV · two-way'], ['ics', 'other', 'iCal URL', 'Google, Apple, Outlook · read-only'], ['upload', '', 'Upload .ics', 'One-time import']] as $i => [$key, $ico, $name, $sub]): ?>
                <button type="button" role="tab" id="tab-<?= $key ?>" aria-controls="add-<?= $key ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" class="method-tab">
                    <?= $ico !== '' ? provider_icon($ico, 'h-5 w-5') : '<svg class="h-5 w-5 flex-none text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L8 8m4-4l4 4M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2"/></svg>' ?>
                    <span class="block text-sm font-semibold"><?= $name ?></span><span class="block text-[11px] font-normal text-slate-500"><?= $sub ?></span>
                </button>
                <?php endforeach; ?>
            </div>

            <div role="tabpanel" id="add-google" aria-labelledby="tab-google" class="p-6">
                <p class="text-sm text-slate-600">New, moved and cancelled bookings update your Google Calendar right away, your busy times block bookings, and event types can create a Google Meet link for every meeting.</p>
                <?php if (GoogleCalendarService::isConfigured()): ?>
                <form method="post" action="<?= e(url('admin/oauth-google.php')) ?>" class="mt-5"><?= Csrf::field() ?><button class="btn btn-secondary"><?= provider_icon('google', 'h-5 w-5') ?>Connect with Google</button></form>
                <p class="field-hint mt-3">On Google's page, tick both calendar boxes. If Google says the app isn't verified, choose Advanced → Go to <?= e((string) (parse_url((string) config('base_url'), PHP_URL_HOST) ?: 'this site')) ?>: it's your own app.</p>
                <?php elseif (Auth::isAdmin()): ?>
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Google needs a one-time setup first (about 10 minutes). <a class="font-semibold underline" href="<?= e(url('admin/settings.php')) ?>#google">Open Settings → Google Calendar</a></div>
                <?php else: ?>
                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">Your Super Admin has to set up Google first. Until then, use the iCal URL tab.</div>
                <?php endif; ?>
            </div>

            <div role="tabpanel" id="add-microsoft" aria-labelledby="tab-microsoft" class="hidden p-6">
                <p class="text-sm text-slate-600">New, moved and cancelled bookings update your Outlook calendar right away and your busy times block bookings. Work and school accounts can also create a Microsoft Teams link for every meeting.</p>
                <?php if (MicrosoftCalendarService::isConfigured()): ?>
                <form method="post" action="<?= e(url('admin/oauth-microsoft.php')) ?>" class="mt-5"><?= Csrf::field() ?><button class="btn btn-secondary"><?= provider_icon('microsoft', 'h-5 w-5') ?>Connect with Microsoft</button></form>
                <p class="field-hint mt-3">Works with Microsoft 365, Outlook.com and Hotmail. If Microsoft says you need admin approval, your organization's administrator has to approve the app once.</p>
                <?php elseif (Auth::isAdmin()): ?>
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Microsoft needs a one-time setup first (about 10 minutes). <a class="font-semibold underline" href="<?= e(url('admin/settings.php')) ?>#microsoft">Open Settings → Microsoft 365</a></div>
                <?php else: ?>
                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">Your Super Admin has to set up Microsoft first. Until then, use the iCal URL tab.</div>
                <?php endif; ?>
            </div>

            <div role="tabpanel" id="add-apple" aria-labelledby="tab-apple" class="hidden p-6">
                <p class="text-sm text-slate-600">New, moved and cancelled bookings update your iCloud calendar, and your busy times block bookings.</p>
                <ol class="mt-4 space-y-2.5 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">
                    <?php foreach (['Open <a class="font-semibold text-brand-600 hover:underline" href="https://account.apple.com" target="_blank" rel="noopener noreferrer">account.apple.com</a> and sign in. Your Apple ID needs two-factor authentication.', 'Go to <strong>Sign-In and Security → App-Specific Passwords</strong> and click <strong>+</strong>. Name it "Scheduler".', 'Copy the password Apple shows (like <code>abcd-efgh-ijkl-mnop</code>) and paste it here.'] as $i => $step): ?>
                    <li class="flex gap-3"><span class="grid h-6 w-6 flex-none place-items-center rounded-full bg-brand-50 text-xs font-bold text-brand-700"><?= $i + 1 ?></span><span><?= $step ?></span></li>
                    <?php endforeach; ?>
                </ol>
                <form method="post" class="mt-5 grid gap-4 sm:grid-cols-2">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="apple_connect">
                    <div><label class="field-label" for="apple_email">Apple ID email</label><input id="apple_email" name="apple_email" type="email" class="field" value="<?= e(old('apple_email')) ?>" required autocomplete="off"></div>
                    <div><label class="field-label" for="apple_password">App-specific password</label><input id="apple_password" name="apple_password" type="password" class="field font-mono" required autocomplete="off" placeholder="abcd-efgh-ijkl-mnop"></div>
                    <p class="field-hint sm:col-span-2">Never enter your normal Apple password. Both fields are stored encrypted and only sent to Apple. You can revoke the password at any time on the same page.</p>
                    <div class="sm:col-span-2"><button class="btn btn-primary">Connect iCloud</button></div>
                </form>
            </div>

            <div role="tabpanel" id="add-ics" aria-labelledby="tab-ics" class="hidden">
            <form method="post" class="p-6" id="add">
            <?= Csrf::field() ?><input type="hidden" name="action" value="add">
            <p class="text-sm text-slate-600">Works with Google, Outlook, iCloud and most other calendars. Read-only: nothing is written to your calendar. The guides on this page show where to find the link.</p>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label class="field-label" for="url">Secret iCal / .ics address</label>
                    <input id="url" name="url" class="field font-mono text-xs" value="<?= e(old('url')) ?>" placeholder="https://calendar.google.com/calendar/ical/…/private-…/basic.ics" required autocomplete="off" spellcheck="false" data-provider-detect>
                    <p class="field-hint">webcal:// links work too. Stored encrypted; only a short hint is ever shown.</p>
                </div>
                <div><label class="field-label" for="label">Label</label><input id="label" name="label" class="field" value="<?= e(old('label')) ?>" maxlength="100" placeholder="Work, Personal…"></div>
                <div>
                    <label class="field-label" for="provider">Provider</label>
                    <select id="provider" name="provider" class="field">
                        <option value="auto">Detect automatically</option>
                        <?php foreach ($providers as $k => [$name]): ?><option value="<?= $k ?>"><?= e($name) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <span class="field-label">Color on the admin calendar</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <?php foreach ($swatches as $sw): ?><button type="button" data-swatch="<?= $sw ?>" data-swatch-target="#color" class="h-7 w-7 rounded-full ring-slate-900 ring-offset-2 transition hover:scale-110" style="background: <?= $sw ?>" aria-label="Color <?= $sw ?>"></button><?php endforeach; ?>
                        <input type="color" id="color" name="color" value="<?= e(old('color', '#4285F4')) ?>" data-color-input class="h-7 w-10 cursor-pointer rounded-lg border border-slate-200 bg-white p-0.5">
                    </div>
                </div>
                <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="checkbox" name="block_conflicts" value="1" checked class="mt-0.5"><span><span class="block font-medium">Check for conflicts</span><span class="text-xs text-slate-500">Busy events hide overlapping booking times.</span></span></label>
                <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="checkbox" name="show_on_calendar" value="1" checked class="mt-0.5"><span><span class="block font-medium">Show on admin calendar</span><span class="text-xs text-slate-500">Next to your bookings, with a provider badge.</span></span></label>
            </div>
            <button class="btn btn-primary mt-6">Connect &amp; sync</button>
        </form>
            </div>

            <div role="tabpanel" id="add-upload" aria-labelledby="tab-upload" class="hidden p-6">
                <p class="text-sm text-slate-600">Import the events of an exported calendar file once. Good for a holiday list or a calendar without a link. It does not update by itself.</p>
                <form method="post" enctype="multipart/form-data" class="mt-5 grid gap-4 sm:grid-cols-2">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="upload"><input type="hidden" name="MAX_FILE_SIZE" value="<?= HttpClient::MAX_BYTES ?>">
                    <div class="sm:col-span-2"><label class="field-label" for="ics">Calendar file (.ics, max 5 MB)</label><input id="ics" name="ics" type="file" accept=".ics,text/calendar" required class="field file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-sm file:font-medium"></div>
                    <div><label class="field-label" for="u_label">Label</label><input id="u_label" name="label" class="field" maxlength="100" placeholder="File name if empty"></div>
                    <div><label class="field-label" for="u_color">Color</label><input id="u_color" name="color" type="color" value="#64748B" class="h-10 w-full cursor-pointer rounded-xl border border-slate-200 bg-white p-1"></div>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="block_conflicts" value="1" checked> Block busy times</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="show_on_calendar" value="1" checked> Show on admin calendar</label>
                    <div class="sm:col-span-2"><button class="btn btn-primary">Import file</button></div>
                </form>
            </div>
        </section>

        <!-- Our feed, the other direction -->
        <section class="card p-6">
            <h2 class="text-base font-semibold">See your bookings in another calendar app</h2>
            <p class="mb-4 mt-1 text-sm text-slate-500">Subscribe to your private feed. You don't need this for an account that already receives bookings above.</p>
            <?php if ($feedUrl): require APP_DIR . '/views/feed_buttons.php'; ?>
            <p class="mt-3 text-xs text-slate-500">Google and Outlook refresh feeds only every few hours, sometimes once a day. The link is private; manage it in <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/profile.php')) ?>#feed">My profile</a>.</p>
            <?php else: ?><a class="btn btn-secondary btn-sm" href="<?= e(url('admin/profile.php')) ?>#feed">Create my feed URL</a><?php endif; ?>
        </section>

        <?php if ($team): ?>
        <section class="card">
            <div class="border-b border-slate-100 px-5 py-4"><h2 class="text-base font-semibold">Team calendars</h2><p class="text-xs text-slate-500">Sync status only. Each member manages their own feeds.</p></div>
            <div class="divide-y divide-slate-100 text-sm">
                <?php foreach ($team as $t): ?>
                <div class="flex items-center gap-3 px-5 py-3">
                    <?= provider_icon($t['provider']) ?>
                    <span class="min-w-0 flex-1 truncate"><strong class="font-medium"><?= e($t['owner']) ?></strong> · <?= e($t['label']) ?></span>
                    <span class="text-xs <?= $t['last_status'] === 'error' ? 'text-rose-600' : 'text-slate-500' ?>" title="<?= e((string) $t['last_error']) ?>"><?= $t['last_status'] === 'error' ? 'Failing' : ($t['last_status'] === 'ok' ? 'OK · ' . (int) $t['event_count'] . ' event' . ((int) $t['event_count'] === 1 ? '' : 's') : 'Not synced') ?> · <?= e(time_ago($t['last_synced_at'])) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <!-- Guide -->
    <aside class="space-y-4 xl:col-span-2">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-400">Where to find your iCal link</h2>
        <?php
        $guides = [
            'google' => ['Google Calendar', [
                'On a computer, open <a class="font-semibold text-brand-600 hover:underline" href="https://calendar.google.com/calendar/r/settings" target="_blank" rel="noopener">Google Calendar → ⚙ Settings</a>.',
                'Under <strong>Settings for my calendars</strong>, click your calendar → <strong>Integrate calendar</strong>.',
                'Copy <strong>Secret address in iCal format</strong> (ends in <code>basic.ics</code>) and paste it here.',
            ]],
            'microsoft' => ['Microsoft Outlook / Office 365', [
                'Open <a class="font-semibold text-brand-600 hover:underline" href="https://outlook.office.com/calendar/options/calendar/SharedCalendars" target="_blank" rel="noopener">Outlook on the web → ⚙ Settings → Calendar → Shared calendars</a> (Outlook.com: same path).',
                'Under <strong>Publish a calendar</strong>, pick the calendar and <strong>Can view all details</strong> (or "Can view when I\'m busy") → <strong>Publish</strong>.',
                'Copy the <strong>ICS</strong> link (not HTML) and paste it here.',
            ]],
            'apple' => ['Apple iCloud', [
                'On iPhone/iPad: <strong>Calendar app → Calendars</strong> → tap ⓘ next to the calendar. On Mac: right-click the calendar → <strong>Share Calendar</strong>.',
                'Turn on <strong>Public Calendar</strong> and tap <strong>Share Link…</strong> → Copy.',
                'Paste the <code>webcal://p…-caldav.icloud.com/…</code> link here (webcal is fine).',
            ]],
        ];
        foreach ($guides as $key => [$title, $steps]): ?>
        <details class="card group p-5">
            <summary class="flex cursor-pointer list-none items-center gap-3 text-sm font-semibold">
                <?= provider_icon($key, 'h-5 w-5') ?><span class="flex-1"><?= e($title) ?></span>
                <svg class="h-4 w-4 text-slate-400 transition group-open:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
            </summary>
            <ol class="mt-4 space-y-3 text-sm text-slate-600">
                <?php foreach ($steps as $i => $step): ?>
                <li class="flex gap-3"><span class="grid h-6 w-6 flex-none place-items-center rounded-full bg-brand-50 text-xs font-bold text-brand-700"><?= $i + 1 ?></span><span><?= $step /* static, trusted markup */ ?></span></li>
                <?php endforeach; ?>
            </ol>
        </details>
        <?php endforeach; ?>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 text-xs leading-relaxed text-slate-500">
            <p class="font-semibold text-slate-700">Good to know</p>
            <ul class="mt-2 list-disc space-y-1 pl-4">
                <li>Calendars refresh every <?= setting_int('sync_interval_minutes', 15) ?> minutes via the cron job, or instantly with <strong>Sync now</strong>. Google itself may take a few minutes to publish changes.</li>
                <li>Events marked <em>Free</em> (or "Show as: Free") never block bookings.</li>
                <li>If a feed can't be reached, the last good copy keeps blocking your busy times.</li>
                <li>Treat these links like passwords: anyone with them can read your calendar.</li>
                <li>If you move a booking inside Google Calendar, Outlook or Apple Calendar, the new time is blocked too, but the client isn't told. Reschedule it here instead.</li>
            </ul>
        </div>
    </aside>
</div>

<!-- Edit dialog -->
<dialog id="editCal" class="modal">
    <form method="post" class="p-6">
        <?= Csrf::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" data-fill="id">
        <h3 class="text-base font-semibold">Edit calendar</h3>
        <div class="mt-4 space-y-4">
            <div><label class="field-label" for="e_label">Label</label><input id="e_label" name="label" class="field" maxlength="100" data-fill="label"></div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="field-label" for="e_provider">Provider</label><select id="e_provider" name="provider" class="field" data-fill="provider"><?php foreach ($providers as $k => [$name]): ?><option value="<?= $k ?>"><?= e($name) ?></option><?php endforeach; ?></select></div>
                <div><label class="field-label" for="e_color">Color</label><input type="color" id="e_color" name="color" class="h-10 w-full cursor-pointer rounded-xl border border-slate-200 bg-white p-1" data-fill="color"></div>
            </div>
            <div><label class="field-label" for="e_url">New URL <span class="font-normal text-slate-400">(leave empty to keep)</span></label><input id="e_url" name="url" class="field font-mono text-xs" autocomplete="off"></div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="block_conflicts" value="1" data-fill-check="block"> Check for conflicts</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="show_on_calendar" value="1" data-fill-check="show"> Show on admin calendar</label>
        </div>
        <div class="mt-6 flex justify-end gap-2"><button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form>
</dialog>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
