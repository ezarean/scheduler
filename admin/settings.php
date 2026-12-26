<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireAdmin();   // site-wide settings: Super Admins only

$self = 'admin/settings.php';

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $anchor = '';

    switch ($action) {
        case 'general':
            $anchor = '#general';
            $site = clean_line(input('site_name'), 100);
            $tz   = input('timezone');
            if ($site === '') { flash('error', 'Site name is required.'); break; }
            if (!valid_timezone($tz)) { flash('error', 'Choose a valid timezone.'); break; }
            setting_set('site_name', $site);
            setting_set('timezone', $tz);
            setting_set('time_format', input('time_format') === '24h' ? '24h' : '12h');
            setting_set('week_start', input('week_start') === '1' ? '1' : '0');
            setting_set('embed_allowed', !empty($_POST['embed_allowed']));
            flash('success', 'General settings saved.');
            break;

        case 'branding':
            $anchor = '#branding';
            $color = strtoupper(input('brand_color'));
            if (!preg_match('/^#[0-9A-F]{6}$/', $color)) { flash('error', 'Choose a valid brand color (e.g. #4F46E5).'); break; }
            if (Uploads::present('logo')) {
                try {
                    $path = Uploads::storeImage($_FILES['logo'], 'logos', 600, 200, false);
                    Uploads::delete(setting('logo_path'));
                    setting_set('logo_path', $path);
                } catch (InvalidArgumentException $e) {
                    flash('error', 'Logo: ' . $e->getMessage());
                    break;
                }
            } elseif (!empty($_POST['remove_logo'])) {
                Uploads::delete(setting('logo_path'));
                setting_set('logo_path', '');
            }
            setting_set('brand_color', $color);
            setting_set('pwa_short_name', clean_line(input('pwa_short_name'), 12));
            setting_set('header_title', clean_line(input('header_title'), 120));
            setting_set('header_subtitle', mb_substr(trim(str_replace("\r\n", "\n", input('header_subtitle'))), 0, 500));
            flash('success', 'Branding saved.');
            break;

        case 'notifications':
            $anchor = '#notifications';
            $team = input('admin_notify_email');
            if ($team !== '' && !valid_email($team)) { flash('error', 'Team copy email is invalid.'); break; }
            setting_set('send_client_emails', !empty($_POST['send_client_emails']));
            setting_set('send_admin_emails', !empty($_POST['send_admin_emails']));
            setting_set('admin_notify_email', $team !== '' ? valid_email($team) : '');
            flash('success', 'Notification settings saved.');
            break;

        case 'email':
            $anchor = '#email';
            $from = valid_email(input('mail_from_email'));
            if ($from === null) { flash('error', 'Enter a valid sender email.'); break; }
            $transport = input('mail_transport') === 'mail' ? 'mail' : 'smtp';
            $host = input('smtp_host');
            $port = (int) input('smtp_port');
            $enc  = in_array(input('smtp_encryption'), ['tls', 'ssl', 'none'], true) ? input('smtp_encryption') : 'ssl';
            if ($transport === 'smtp') {
                if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) { flash('error', 'Enter a valid SMTP host, e.g. mail.example.com'); break; }
                if ($port < 1 || $port > 65535) { flash('error', 'Enter a valid SMTP port.'); break; }
            }
            setting_set('mail_transport', $transport);
            setting_set('mail_from_email', $from);
            setting_set('mail_from_name', clean_line(input('mail_from_name'), 100));
            setting_set('smtp_host', $host);
            setting_set('smtp_port', $port ?: 465);
            setting_set('smtp_encryption', $enc);
            setting_set('smtp_username', clean_line(input('smtp_username'), 190));
            setting_set('smtp_timeout', max(5, min(60, (int) input('smtp_timeout') ?: 15)));
            setting_set('smtp_verify_peer', !empty($_POST['smtp_verify_peer']));
            setting_set('smtp_fallback_to_mail', !empty($_POST['smtp_fallback_to_mail']));
            setting_set('mail_use_f_param', !empty($_POST['mail_use_f_param']));
            $pw = (string) ($_POST['smtp_password'] ?? '');
            if (!empty($_POST['smtp_password_clear'])) {
                setting_set('smtp_password_enc', '');
            } elseif ($pw !== '') {
                setting_set('smtp_password_enc', encrypt_secret($pw));
            }
            flash('success', 'Email delivery settings saved. Run the test below to check them.');
            break;

        case 'test_email':
            $anchor = '#email-test';
            $to = valid_email(input('test_to')) ?? (string) (Auth::user()['email'] ?? '');
            $mailer = Mailer::fromSettings();
            $ok = $mailer->send([
                'to'      => $to,
                'subject' => 'Test email from ' . setting('site_name', 'your scheduler'),
                'html'    => Mailer::layout('It works! 🎉', '<p>Your scheduler can send email. Booking confirmations, reminders and calendar invites will be delivered like this one.</p>'
                    . Mailer::detailsTable(['Method' => setting('mail_transport') === 'smtp' ? 'SMTP (' . setting('smtp_host') . ':' . setting('smtp_port') . ')' : 'PHP mail()', 'Sent' => fmt_range(new DateTimeImmutable(), new DateTimeImmutable())])),
            ]);
            $_SESSION['mail_test'] = [
                'ok' => $ok, 'to' => $to, 'transport' => $mailer->usedTransport(), 'error' => $mailer->lastError(),
                'steps' => $mailer->steps(), 'transcript' => array_slice($mailer->transcript(), -60),
            ];
            flash($ok ? 'success' : 'error', $ok ? "Test email sent to {$to} via {$mailer->usedTransport()}. Check the inbox (and spam folder)." : 'The test email could not be sent. The diagnostic below shows where it failed.');
            break;

        case 'google':
            $anchor = '#google';
            $cid = trim(input('google_client_id'));
            if ($cid !== '' && !preg_match('/^[A-Za-z0-9._-]{10,200}\.apps\.googleusercontent\.com$/', $cid)) {
                flash('error', 'That is not a Google Client ID. It ends in .apps.googleusercontent.com.');
                break;
            }
            $secret = trim((string) ($_POST['google_client_secret'] ?? ''));
            setting_set('google_client_id', $cid);
            if ($cid === '') {
                setting_set('google_client_secret_enc', '');
            } elseif ($secret !== '') {
                setting_set('google_client_secret_enc', encrypt_secret($secret));
            }
            flash('success', $cid === '' ? 'Google sign-in removed.' : (GoogleCalendarService::isConfigured() ? 'Google is set up. Everyone can now use "Connect with Google" in Connected calendars.' : 'Client ID saved. Add the Client Secret too.'));
            break;

        case 'microsoft':
            $anchor = '#microsoft';
            $cid    = strtolower(trim(input('ms_client_id')));
            $tenant = strtolower(trim(input('ms_tenant_id'))) ?: 'common';
            $secret = trim((string) ($_POST['ms_client_secret'] ?? ''));
            $guid   = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';
            if ($cid !== '' && !preg_match($guid, $cid)) {
                flash('error', 'That is not an Application (client) ID. It looks like 1a2b3c4d-1111-2222-3333-444455556666.');
                break;
            }
            if (!MicrosoftCalendarService::validTenant($tenant)) {
                flash('error', 'Tenant must be common, organizations, consumers, or your Directory (tenant) ID.');
                break;
            }
            if (preg_match($guid, $secret)) {
                flash('error', 'That is the Secret ID. Copy the text in the "Value" column instead (it is only shown right after you create the secret).');
                break;
            }
            setting_set('ms_client_id', $cid);
            setting_set('ms_tenant_id', $tenant);
            if ($cid === '') {
                setting_set('ms_client_secret_enc', '');
            } elseif ($secret !== '') {
                setting_set('ms_client_secret_enc', encrypt_secret($secret));
            }
            flash('success', $cid === '' ? 'Microsoft sign-in removed.' : (MicrosoftCalendarService::isConfigured() ? 'Microsoft is set up. Everyone can now use "Connect with Microsoft" in Connected calendars.' : 'Client ID saved. Add the Client Secret too.'));
            break;

        case 'security':
            $anchor = '#security';
            $require = !empty($_POST['require_2fa_admins']);
            if ($require && Auth::user()['totp_enabled_at'] === null) {
                flash('error', 'Set up 2FA for your own account first (Security in the menu).');
                break;
            }
            setting_set('require_2fa_admins', $require);
            flash('success', $require ? 'Super Admins now need 2FA. Those without it are asked to set it up at their next page view.' : '2FA is optional for everyone.');
            break;

        case 'cron_token':
            $anchor = '#reminders';
            $t = random_token(32);
            setting_set('cron_token_hash', token_hash($t));
            setting_set('cron_token_enc', encrypt_secret($t));
            flash('success', 'New cron URL created. Update your cron job if it used the old URL.');
            break;

        case 'protection':
            $anchor = '#protection';
            setting_set('booking_rate_limit', max(1, min(1000, (int) input('booking_rate_limit'))));
            setting_set('booking_rate_window', max(60, min(86400, (int) input('booking_rate_window_minutes') * 60)));
            flash('success', 'Spam protection saved.');
            break;
    }
    redirect($self . $anchor);
}

// ---------------------------------------------------------------------
$s         = SettingsStore::all();
$user      = Auth::user();
$mailTest  = $_SESSION['mail_test'] ?? null;
unset($_SESSION['mail_test']);
$hasPw     = !empty($s['smtp_password_enc']);
$v         = static fn (string $k, string $d = '') => e(($s[$k] ?? '') !== '' ? $s[$k] : $d);
$isChecked = static fn (string $k, bool $d = false) => (($s[$k] ?? ($d ? '1' : '0')) === '1') ? 'checked' : '';
$transport = ($s['mail_transport'] ?? 'smtp') === 'mail' ? 'mail' : 'smtp';
$preflight = Mailer::preflight();
$cronTok   = decrypt_secret($s['cron_token_enc'] ?? '');
$cronUrl   = $cronTok !== '' ? url('cron.php', ['token' => $cronTok]) : '';
$cronLast  = $s['cron_last_run'] ?? '';

// ---- Health checks ----------------------------------------------------
$ago = static fn (?string $utc): ?int => $utc ? max(0, time() - (int) strtotime($utc . ' UTC')) : null;
$calStats = Database::fetch(
    "SELECT COUNT(*) AS total,
            SUM(last_status = 'error') AS failing,
            SUM(last_success_at IS NOT NULL AND last_success_at < UTC_TIMESTAMP() - INTERVAL 6 HOUR) AS stale,
            SUM(last_status = 'never') AS never
       FROM external_calendars WHERE is_active = 1 AND method <> 'upload'"
) ?: ['total' => 0, 'failing' => 0, 'stale' => 0, 'never' => 0];
$health = [];
$cronAge = $ago($cronLast ?: null);
$health[] = ['Cron job', $cronAge === null ? 'warn' : ($cronAge > 1800 ? ($cronAge > 7200 ? 'fail' : 'warn') : 'ok'),
    $cronAge === null ? 'Never ran: reminders and calendar auto-sync are paused until you add the cron job below.' : 'Last run ' . time_ago($cronLast) . ($cronAge > 1800 ? '. Expected every 15 minutes: check cPanel → Cron Jobs.' : '.'),
    '#reminders'];
$syncLast = $s['sync_last_run'] ?? '';
$accStats = Database::fetch("SELECT COUNT(*) AS total, SUM(status = 'expired') AS expired FROM calendar_accounts") ?: ['total' => 0, 'expired' => 0];
$pushWait = (int) Database::value("SELECT COUNT(*) FROM booking_sync WHERE status IN ('pending', 'failed')");
if ((int) $accStats['total'] > 0) {
    $exp = (int) $accStats['expired'];
    $health[] = ['Two-way calendars', $exp ? 'fail' : ($pushWait ? 'warn' : 'ok'),
        (int) $accStats['total'] . ' account(s) connected' . ($exp ? " · {$exp} need reconnecting" : '') . ($pushWait ? " · {$pushWait} booking(s) waiting to be written" : ' · all bookings written'), url('admin/calendars.php')];
}
if ((int) $calStats['total'] === 0) {
    $health[] = ['Calendar sync', 'info', 'No external calendars connected yet.', url('admin/calendars.php')];
} else {
    $bad = (int) $calStats['failing'];
    $health[] = ['Calendar sync', $bad ? 'fail' : ((int) $calStats['stale'] ? 'warn' : 'ok'),
        (int) $calStats['total'] . ' connected · ' . ($bad ? "{$bad} failing" : 'all OK') . ((int) $calStats['stale'] ? ' · ' . (int) $calStats['stale'] . ' not refreshed for 6 h+' : '')
        . ($syncLast ? ' · auto-sync ' . time_ago($syncLast) : ' · auto-sync has not run'),
        url('admin/calendars.php')];
}
$mailOk  = $s['mail_last_ok_at'] ?? '';
$mailErr = $s['mail_last_error_at'] ?? '';
if ($mailErr !== '' && ($mailOk === '' || strtotime($mailErr) > strtotime($mailOk))) {
    $health[] = ['Email delivery', 'fail', 'Last attempt failed ' . time_ago($mailErr) . ': ' . mb_strimwidth((string) ($s['mail_last_error'] ?? ''), 0, 160, '…'), '#email'];
} elseif ($mailOk !== '') {
    $health[] = ['Email delivery', 'ok', 'Last email sent ' . time_ago($mailOk) . ' via ' . ($s['mail_last_via'] ?? 'SMTP') . '.', '#email'];
} else {
    $health[] = ['Email delivery', 'info', 'No email sent yet. Use "Send test email" below.', '#email'];
}
$health[] = ['Outbound HTTPS', function_exists('curl_init') ? 'ok' : (ini_get('allow_url_fopen') ? 'warn' : 'fail'),
    function_exists('curl_init') ? 'cURL available for calendar feeds and webhooks.' : (ini_get('allow_url_fopen') ? 'cURL missing; using the PHP stream fallback.' : 'Neither cURL nor allow_url_fopen is available: calendar sync and push cannot work.'), null];
$writable = is_writable(STORAGE_DIR) && is_writable(ROOT_DIR . '/uploads');
$health[] = ['Storage & uploads', $writable ? 'ok' : 'fail', $writable ? 'Writable.' : 'app/storage or uploads/ is not writable (set folders to 755).', null];
$health[] = ['PHP / HTTPS', is_https() ? 'ok' : 'warn', 'PHP ' . PHP_VERSION . ' · v' . APP_VERSION . ' · ' . (is_https() ? 'HTTPS' : 'not on HTTPS: enable SSL in cPanel (AutoSSL) for secure cookies'), null];

$pageTitle    = 'Settings';
$pageSubtitle = 'Site-wide settings for the whole team. Personal settings live in My profile.';
$active       = 'settings';
require APP_DIR . '/views/admin_header.php';

$sections = ['health' => 'Health', 'general' => 'General', 'branding' => 'Branding', 'notifications' => 'Notifications', 'email' => 'Email delivery', 'google' => 'Google Calendar', 'microsoft' => 'Microsoft 365', 'reminders' => 'Cron job', 'security' => 'Security', 'protection' => 'Spam protection'];
$statusIcon = ['ok' => ['✓', 'text-emerald-600 bg-emerald-50'], 'warn' => ['!', 'text-amber-700 bg-amber-50'], 'fail' => ['✗', 'text-rose-600 bg-rose-50'], 'info' => ['i', 'text-slate-500 bg-slate-100']];
?>
<div class="grid gap-8 lg:grid-cols-[200px_minmax(0,1fr)]">
    <nav class="hidden lg:block">
        <ul class="sticky top-10 space-y-1 text-sm font-medium">
            <?php foreach ($sections as $id => $label): ?>
            <li><a href="#<?= $id ?>" class="block rounded-lg px-3 py-2 text-slate-600 transition hover:bg-white hover:text-slate-900"><?= e($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <div class="space-y-8">
        <!-- HEALTH -->
        <section id="health" class="card scroll-mt-8">
            <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">System health</h2>
                <?php $worst = in_array('fail', array_column($health, 1), true) ? 'fail' : (in_array('warn', array_column($health, 1), true) ? 'warn' : 'ok'); ?>
                <span class="rounded-full px-2.5 py-1 text-xs font-semibold <?= $statusIcon[$worst][1] ?>"><?= ['ok' => 'All systems go', 'warn' => 'Needs attention', 'fail' => 'Action required'][$worst] ?></span>
            </div>
            <p id="exposedFiles" class="hidden border-b border-rose-200 bg-rose-50 px-6 py-4 text-sm text-rose-800"><strong>Private files are reachable from the internet.</strong> This server ignores the .htaccess files. Block the folders app/ and sql/ in the server configuration (see "Other web servers" in README.md).</p>
            <script>fetch(<?= js_value(url('sql/schema.sql')) ?>, { method: 'HEAD', cache: 'no-store' }).then(function (r) { if (r.ok) document.getElementById('exposedFiles').classList.remove('hidden'); }).catch(function () {});</script>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($health as [$hLabel, $hState, $hText, $hLink]): ?>
                <li class="flex flex-wrap items-start gap-x-3 gap-y-1 px-6 py-3.5 text-sm sm:flex-nowrap">
                    <span class="grid h-6 w-6 flex-none place-items-center rounded-full text-xs font-bold <?= $statusIcon[$hState][1] ?>"><?= $statusIcon[$hState][0] ?></span>
                    <span class="flex-1 font-medium text-slate-800 sm:w-36 sm:flex-none"><?= e($hLabel) ?></span>
                    <span class="order-last w-full min-w-0 break-words pl-9 text-slate-600 sm:order-none sm:w-auto sm:flex-1 sm:pl-0"><?= e($hText) ?></span>
                    <?php if ($hLink): ?><a href="<?= e($hLink) ?>" class="flex-none text-xs font-semibold text-brand-600 hover:underline">Open</a><?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <!-- GENERAL -->
        <form method="post" id="general" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="general">
            <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">General</h2></div>
            <div class="grid gap-5 p-6 sm:grid-cols-2">
                <div class="sm:col-span-2"><label class="field-label" for="site_name">Brand name / site title</label><input id="site_name" name="site_name" class="field" value="<?= $v('site_name') ?>" maxlength="100" required><p class="field-hint">Browser tab, header and email sender label.</p></div>
                <div class="sm:col-span-2">
                    <label class="field-label" for="timezone">Default timezone</label>
                    <select id="timezone" name="timezone" class="field"><?= timezone_select_options((string) ($s['timezone'] ?? 'America/Los_Angeles')) ?></select>
                    <p class="field-hint">Used for team members who haven't set their own timezone. Daylight saving (PST ↔ PDT) is automatic.</p>
                </div>
                <div>
                    <label class="field-label" for="time_format">Time format</label>
                    <select id="time_format" name="time_format" class="field">
                        <option value="12h" <?= ($s['time_format'] ?? '12h') === '12h' ? 'selected' : '' ?>>12-hour (2:30 PM)</option>
                        <option value="24h" <?= ($s['time_format'] ?? '') === '24h' ? 'selected' : '' ?>>24-hour (14:30)</option>
                    </select>
                </div>
                <div>
                    <label class="field-label" for="week_start">Week starts on</label>
                    <select id="week_start" name="week_start" class="field">
                        <option value="0" <?= ($s['week_start'] ?? '0') === '0' ? 'selected' : '' ?>>Sunday</option>
                        <option value="1" <?= ($s['week_start'] ?? '') === '1' ? 'selected' : '' ?>>Monday</option>
                    </select>
                </div>
                <label class="flex items-start justify-between gap-4 rounded-xl border border-slate-200 p-4 sm:col-span-2">
                    <span><span class="block text-sm font-medium">Allow embedding on other websites</span><span class="text-xs text-slate-500">Lets booking pages load inside an &lt;iframe&gt; (Share → Embed). The admin area can never be embedded.</span></span>
                    <span class="switch"><input type="checkbox" name="embed_allowed" value="1" <?= $isChecked('embed_allowed', true) ?>><span></span></span>
                </label>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
        </form>

        <!-- BRANDING -->
        <form method="post" enctype="multipart/form-data" id="branding" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="branding">
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= Uploads::MAX_BYTES ?>">
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">Branding</h2>
                <p class="mt-0.5 text-xs text-slate-500">Applied to the booking pages, confirmation pages, emails and this admin panel.</p>
            </div>
            <div class="grid gap-6 p-6 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <span class="field-label">Logo</span>
                    <div class="flex flex-wrap items-center gap-5">
                        <div data-logo-preview data-preview-class="h-14 w-auto max-w-[220px] rounded-lg" class="grid h-16 min-w-[120px] place-items-center rounded-xl border border-dashed border-slate-300 bg-slate-50 px-3">
                            <?php if ($logo = logo_url()): ?><img src="<?= e($logo) ?>" alt="Logo" class="h-14 w-auto max-w-[220px] object-contain"><?php else: ?><span class="text-xs text-slate-400">No logo</span><?php endif; ?>
                        </div>
                        <div class="space-y-2">
                            <label class="btn btn-secondary btn-sm cursor-pointer"><input type="file" name="logo" accept="image/png,image/jpeg,image/webp,image/gif" class="sr-only" data-image-input="[data-logo-preview]">Upload logo</label>
                            <?php if (logo_url()): ?><label class="flex items-center gap-2 text-xs text-slate-500"><input type="checkbox" name="remove_logo" value="1"> Remove logo</label><?php endif; ?>
                            <p class="text-xs text-slate-500">PNG with transparency works best · max 2 MB · resized to fit 600×200. SVG is not accepted (security).</p>
                        </div>
                    </div>
                </div>
                <div>
                    <label class="field-label" for="brand_color">Primary brand color</label>
                    <div class="flex items-center gap-3">
                        <input type="color" id="brand_color" name="brand_color" value="<?= e(brand_hex()) ?>" data-brand-color class="h-11 w-16 cursor-pointer rounded-xl border border-slate-200 bg-white p-1">
                        <input type="text" value="<?= e(brand_hex()) ?>" data-brand-hex class="field w-32 font-mono uppercase" maxlength="7" aria-label="Hex color">
                    </div>
                    <p class="field-hint">Preview updates live on this page. Choose a darker shade for readable white text.</p>
                </div>
                <div class="flex items-end gap-2">
                    <span class="btn btn-primary pointer-events-none">Button</span>
                    <span class="rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700">Badge</span>
                    <span class="grid h-9 w-9 place-items-center rounded-full bg-brand-600 text-sm font-bold text-white">5</span>
                </div>
                <div class="sm:col-span-2"><label class="field-label" for="pwa_short_name">App name on the home screen <span class="font-normal text-slate-400">(max 12 characters)</span></label><input id="pwa_short_name" name="pwa_short_name" class="field sm:max-w-xs" value="<?= $v('pwa_short_name') ?>" maxlength="12" placeholder="<?= e(app_short_name()) ?>"><p class="field-hint">Shown under the icon when you install the app. Phones pick up a change the next time the app is installed.</p></div>
                <div class="sm:col-span-2"><label class="field-label" for="header_title">Landing page title</label><input id="header_title" name="header_title" class="field" value="<?= $v('header_title') ?>" maxlength="120" placeholder="Defaults to your name (single host) or the brand name (team)"></div>
                <div class="sm:col-span-2"><label class="field-label" for="header_subtitle">Welcome message</label><textarea id="header_subtitle" name="header_subtitle" rows="2" class="field" maxlength="500" placeholder="Welcome! Pick a meeting type below to see open times and book in seconds."><?= e($s['header_subtitle'] ?? '') ?></textarea></div>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save branding</button></div>
        </form>

        <!-- NOTIFICATIONS -->
        <form method="post" id="notifications" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="notifications">
            <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Notifications</h2><p class="mt-0.5 text-xs text-slate-500">Master switches. Per-event emails, reminders, Telegram/webhooks and email texts are in <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/notifications.php')) ?>">Notifications</a>.</p></div>
            <div class="divide-y divide-slate-100">
                <label class="flex items-start justify-between gap-4 px-6 py-4">
                    <span><span class="block text-sm font-medium">Email clients</span><span class="text-xs text-slate-500">Confirmations, approvals, cancellations, reschedules and reminders, with calendar invites.</span></span>
                    <span class="switch"><input type="checkbox" name="send_client_emails" value="1" <?= $isChecked('send_client_emails', true) ?>><span></span></span>
                </label>
                <label class="flex items-start justify-between gap-4 px-6 py-4">
                    <span><span class="block text-sm font-medium">Email hosts</span><span class="text-xs text-slate-500">Each team member is notified about their own new, cancelled and rescheduled bookings.</span></span>
                    <span class="switch"><input type="checkbox" name="send_admin_emails" value="1" <?= $isChecked('send_admin_emails', true) ?>><span></span></span>
                </label>
            </div>
            <div class="border-t border-slate-100 p-6">
                <label class="field-label" for="admin_notify_email">Team copy <span class="font-normal text-slate-400">(optional)</span></label>
                <input id="admin_notify_email" name="admin_notify_email" type="email" class="field" value="<?= $v('admin_notify_email') ?>" placeholder="e.g. office@example.com">
                <p class="field-hint">Also send a copy of every host notification to this address.</p>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
        </form>

        <!-- EMAIL DELIVERY -->
        <section id="email" class="card scroll-mt-8">
            <form method="post">
                <?= Csrf::field() ?><input type="hidden" name="action" value="email">
                <div class="border-b border-slate-100 px-6 py-4">
                    <h2 class="text-base font-semibold">Email delivery</h2>
                    <p class="mt-0.5 text-xs text-slate-500">How booking emails leave your server.</p>
                </div>

                <div class="m-6 rounded-xl border border-brand-200 bg-brand-50 p-4 text-sm text-slate-700">
                    <p class="font-semibold text-slate-900">Recommended: send through your cPanel mailbox with SMTP</p>
                    <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs leading-relaxed">
                        <li>cPanel → <strong>Email Accounts</strong> → create e.g. <code>no-reply@example.com</code> → <strong>Connect Devices</strong>.</li>
                        <li>Copy the <strong>Outgoing Server</strong> (e.g. <code>mail.example.com</code>) and use port <strong>465 with SSL/TLS</strong> (or 587 with STARTTLS).</li>
                        <li>Username = the full email address; password = that mailbox's password.</li>
                        <li>In cPanel → <strong>Email Deliverability</strong>, make sure <strong>SPF</strong> and <strong>DKIM</strong> show as valid, or emails may land in spam.</li>
                    </ol>
                </div>

                <div class="grid gap-5 px-6 pb-6 sm:grid-cols-2">
                    <div><label class="field-label" for="mail_from_name">Sender name</label><input id="mail_from_name" name="mail_from_name" class="field" value="<?= $v('mail_from_name') ?>" maxlength="100"></div>
                    <div><label class="field-label" for="mail_from_email">Sender email</label><input id="mail_from_email" name="mail_from_email" type="email" class="field" value="<?= $v('mail_from_email') ?>" required><p class="field-hint">Use the SMTP mailbox address (same domain as this site).</p></div>
                    <fieldset class="sm:col-span-2">
                        <legend class="field-label">Send using</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3.5 transition hover:border-slate-300 has-[:checked]:border-brand-500 has-[:checked]:ring-4 has-[:checked]:ring-brand-100">
                                <input type="radio" name="mail_transport" value="smtp" class="mt-0.5" <?= $transport === 'smtp' ? 'checked' : '' ?>>
                                <span><span class="flex items-center gap-2 text-sm font-medium">SMTP server <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-emerald-700 ring-1 ring-inset ring-emerald-600/20">Recommended</span></span><span class="text-xs text-slate-500">Signs in to a real mailbox. Reliable and traceable.</span></span>
                            </label>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3.5 transition hover:border-slate-300 has-[:checked]:border-amber-500 has-[:checked]:ring-4 has-[:checked]:ring-amber-100">
                                <input type="radio" name="mail_transport" value="mail" class="mt-0.5" <?= $transport === 'mail' ? 'checked' : '' ?>>
                                <span><span class="block text-sm font-medium">PHP mail()</span><span class="text-xs text-slate-500">Often fails silently or lands in spam on shared hosting.</span></span>
                            </label>
                        </div>
                        <?php if ($transport === 'mail'): ?>
                        <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800"><strong>Heads up:</strong> PHP mail() only hands the message to the local server; "sent" does not mean delivered. Switch to SMTP for reliable delivery.</p>
                        <?php endif; ?>
                    </fieldset>
                </div>
                <div data-smtp class="grid gap-5 border-t border-slate-100 bg-slate-50/50 p-6 sm:grid-cols-6">
                    <div class="sm:col-span-4"><label class="field-label" for="smtp_host">SMTP host</label><input id="smtp_host" name="smtp_host" class="field" value="<?= $v('smtp_host') ?>" placeholder="mail.example.com"></div>
                    <div class="sm:col-span-2"><label class="field-label" for="smtp_port">Port</label><input id="smtp_port" name="smtp_port" type="number" class="field" value="<?= $v('smtp_port', '465') ?>"></div>
                    <div class="sm:col-span-3">
                        <label class="field-label" for="smtp_encryption">Encryption</label>
                        <select id="smtp_encryption" name="smtp_encryption" class="field">
                            <?php foreach (['ssl' => 'SSL/TLS (port 465)', 'tls' => 'STARTTLS (port 587)', 'none' => 'None (not recommended)'] as $val => $lbl): ?>
                            <option value="<?= $val ?>" <?= ($s['smtp_encryption'] ?? 'ssl') === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sm:col-span-3"><label class="field-label" for="smtp_timeout">Timeout (seconds)</label><input id="smtp_timeout" name="smtp_timeout" type="number" min="5" max="60" class="field" value="<?= $v('smtp_timeout', '15') ?>"></div>
                    <div class="sm:col-span-3"><label class="field-label" for="smtp_username">Username</label><input id="smtp_username" name="smtp_username" class="field" value="<?= $v('smtp_username') ?>" autocomplete="off" placeholder="no-reply@example.com"></div>
                    <div class="sm:col-span-3">
                        <label class="field-label" for="smtp_password">Password</label>
                        <input id="smtp_password" name="smtp_password" type="password" class="field" autocomplete="new-password" placeholder="<?= $hasPw ? '•••••••• (saved, leave empty to keep)' : '' ?>">
                        <?php if ($hasPw): ?><label class="mt-2 flex items-center gap-2 text-xs text-slate-500"><input type="checkbox" name="smtp_password_clear" value="1"> Remove saved password</label><?php endif; ?>
                        <p class="field-hint">Stored encrypted (AES-256-GCM) and never shown again.</p>
                    </div>
                    <div class="space-y-3 sm:col-span-6">
                        <label class="flex items-center gap-3 text-sm"><span class="switch"><input type="checkbox" name="smtp_verify_peer" value="1" <?= $isChecked('smtp_verify_peer', true) ?>><span></span></span> Verify the server's SSL certificate <span class="text-xs text-slate-400">(turn off only if the diagnostic shows a certificate mismatch)</span></label>
                        <label class="flex items-center gap-3 text-sm"><span class="switch"><input type="checkbox" name="smtp_fallback_to_mail" value="1" <?= $isChecked('smtp_fallback_to_mail', true) ?>><span></span></span> If SMTP fails, try PHP mail() instead</label>
                    </div>
                </div>
                <div class="border-t border-slate-100 px-6 py-4">
                    <label class="flex items-center gap-3 text-sm"><span class="switch"><input type="checkbox" name="mail_use_f_param" value="1" <?= $isChecked('mail_use_f_param', true) ?>><span></span></span> Set envelope sender for mail() (-f) <span class="text-xs text-slate-400">(turn off if mail() fails)</span></label>
                </div>
                <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save email settings</button></div>
            </form>

            <!-- Environment checks -->
            <div class="border-t border-slate-100 px-6 py-5">
                <h3 class="text-sm font-semibold">Server checks</h3>
                <ul class="mt-3 space-y-2">
                    <?php foreach ($preflight as $c): [$ic, $cls] = $statusIcon[$c['status']]; ?>
                    <li class="flex items-start gap-3 text-sm">
                        <span class="mt-0.5 grid h-5 w-5 flex-none place-items-center rounded-full text-[11px] font-bold <?= $cls ?>"><?= $ic ?></span>
                        <span class="min-w-0"><span class="font-medium text-slate-800"><?= e($c['label']) ?></span><span class="block break-words text-xs text-slate-500"><?= e($c['detail']) ?></span></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <!-- Test + diagnostic -->
            <form method="post" id="email-test" class="flex scroll-mt-8 flex-col gap-3 border-t border-slate-100 bg-slate-50/70 px-6 py-5 sm:flex-row sm:items-end">
                <?= Csrf::field() ?><input type="hidden" name="action" value="test_email">
                <div class="flex-1">
                    <label class="field-label" for="test_to">Send a test email to</label>
                    <input id="test_to" name="test_to" type="email" class="field" value="<?= e($user['email'] ?? '') ?>">
                </div>
                <button class="btn btn-secondary">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/></svg>
                    Send test &amp; diagnose
                </button>
            </form>
            <?php if ($mailTest): ?>
            <div class="border-t border-slate-100 px-6 py-5">
                <p class="text-sm font-semibold <?= $mailTest['ok'] ? 'text-emerald-700' : 'text-rose-700' ?>">
                    <?= $mailTest['ok'] ? '✓ Sent to ' . e($mailTest['to']) . ' via ' . e($mailTest['transport']) : '✗ Not sent' ?>
                </p>
                <?php if ($mailTest['steps']): ?>
                <ol class="mt-4 space-y-0">
                    <?php foreach ($mailTest['steps'] as $i => $st): $last = $i === count($mailTest['steps']) - 1; ?>
                    <li class="relative flex gap-3 pb-4">
                        <?php if (!$last): ?><span class="absolute left-[11px] top-6 h-full w-px bg-slate-200"></span><?php endif; ?>
                        <span class="relative z-10 grid h-6 w-6 flex-none place-items-center rounded-full text-xs font-bold <?= $st['ok'] ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' ?>"><?= $st['ok'] ? '✓' : '✗' ?></span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-800"><?= e($st['name']) ?> <?php if (!empty($st['ms'])): ?><span class="text-xs font-normal text-slate-400"><?= (int) $st['ms'] ?> ms</span><?php endif; ?></p>
                            <p class="break-words font-mono text-[11px] text-slate-500"><?= e($st['detail']) ?></p>
                            <?php if (!empty($st['hint'])): ?><p class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"><strong>How to fix:</strong> <?= e($st['hint']) ?></p><?php endif; ?>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ol>
                <?php endif; ?>
                <?php if ($mailTest['transcript']): ?>
                <details class="mt-2">
                    <summary class="cursor-pointer text-xs font-medium text-slate-500">Raw SMTP conversation (credentials hidden)</summary>
                    <pre class="mt-2 max-h-72 overflow-auto rounded-xl bg-slate-900 p-4 text-[11px] leading-relaxed text-slate-200"><?= e(implode("\n", $mailTest['transcript'])) ?></pre>
                </details>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>

        <!-- GOOGLE -->
        <section id="google" class="card scroll-mt-8">
            <form method="post">
                <?= Csrf::field() ?><input type="hidden" name="action" value="google">
                <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div><h2 class="text-base font-semibold">Google Calendar sign-in</h2><p class="mt-0.5 text-xs text-slate-500">Optional. Set it up once and every team member gets a "Connect with Google" button.</p></div>
                    <span class="flex-none rounded-full px-2.5 py-1 text-xs font-semibold <?= GoogleCalendarService::isConfigured() ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>"><?= GoogleCalendarService::isConfigured() ? 'Set up' : 'Not set up' ?></span>
                </div>
                <ol class="space-y-3 px-6 pt-5 text-sm text-slate-600">
                    <?php $gl = static fn (string $href, string $t): string => '<a class="font-semibold text-brand-600 hover:underline" target="_blank" rel="noopener noreferrer" href="' . $href . '">' . $t . '</a>';
                    foreach ([
                        'In ' . $gl('https://console.cloud.google.com/projectcreate', 'Google Cloud') . ', create a project, then enable the ' . $gl('https://console.cloud.google.com/apis/library/calendar-json.googleapis.com', 'Google Calendar API') . '.',
                        'Open ' . $gl('https://console.cloud.google.com/auth/overview', 'Google Auth Platform') . ' and fill in the app name and your email. Audience: <strong>Internal</strong> if your team uses Google Workspace, otherwise <strong>External</strong>.',
                        'If you chose External, click <strong>Publish app</strong> under Audience so it says "In production". In "Testing", Google signs everyone out every 7 days.',
                        'Under Clients, create an <strong>OAuth client ID</strong> of type <strong>Web application</strong> and add the redirect address below. Copy the Client ID and Secret here.',
                    ] as $i => $step): ?>
                    <li class="flex gap-3"><span class="grid h-6 w-6 flex-none place-items-center rounded-full bg-brand-50 text-xs font-bold text-brand-700"><?= $i + 1 ?></span><span><?= $step ?></span></li>
                    <?php endforeach; ?>
                </ol>
                <div class="grid gap-5 p-6 sm:grid-cols-2">
                    <div class="sm:col-span-2"><label class="field-label" for="g_redirect">Authorized redirect URI</label>
                        <div class="flex gap-2"><input id="g_redirect" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-xs" value="<?= e(GoogleCalendarService::redirectUri()) ?>" onclick="this.select()"><button type="button" class="btn btn-secondary btn-sm" data-copy="#g_redirect">Copy</button></div>
                        <?php if (!is_https()): ?><p class="field-hint text-amber-700">Google only accepts https:// addresses. Turn on SSL first.</p><?php endif; ?></div>
                    <div class="sm:col-span-2"><label class="field-label" for="google_client_id">Client ID</label><input id="google_client_id" name="google_client_id" class="field font-mono text-xs" value="<?= $v('google_client_id') ?>" placeholder="1234567890-abc.apps.googleusercontent.com" autocomplete="off"></div>
                    <div class="sm:col-span-2"><label class="field-label" for="google_client_secret">Client Secret</label><input id="google_client_secret" name="google_client_secret" type="password" class="field font-mono text-xs" autocomplete="off" placeholder="<?= !empty($s['google_client_secret_enc']) ? '•••••• saved (leave empty to keep)' : 'GOCSPX-…' ?>"><p class="field-hint">Stored encrypted. Clear the Client ID to remove both.</p></div>
                </div>
                <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
            </form>
        </section>

        <!-- MICROSOFT -->
        <section id="microsoft" class="card scroll-mt-8">
            <form method="post">
                <?= Csrf::field() ?><input type="hidden" name="action" value="microsoft">
                <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div><h2 class="text-base font-semibold">Microsoft 365 / Outlook sign-in</h2><p class="mt-0.5 text-xs text-slate-500">Optional. Set it up once and every team member gets a "Connect with Microsoft" button.</p></div>
                    <span class="flex-none rounded-full px-2.5 py-1 text-xs font-semibold <?= MicrosoftCalendarService::isConfigured() ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>"><?= MicrosoftCalendarService::isConfigured() ? 'Set up' : 'Not set up' ?></span>
                </div>
                <ol class="space-y-3 px-6 pt-5 text-sm text-slate-600">
                    <?php foreach ([
                        'Open ' . $gl('https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade', 'Microsoft Entra → App registrations') . ' and click <strong>New registration</strong>. Supported account types: <strong>any organizational directory and personal Microsoft accounts</strong>. (Needs a Microsoft 365 or free Azure account.)',
                        'Redirect URI: choose the platform <strong>Web</strong> (not "Single-page application") and paste the address below.',
                        'API permissions → Add → Microsoft Graph → <strong>Delegated</strong>: tick <code>Calendars.ReadWrite</code> and <code>offline_access</code>. Teams links need no extra permission.',
                        'Certificates &amp; secrets → <strong>New client secret</strong>. Copy its <strong>Value</strong> here, plus the Application (client) ID from the Overview page. Secrets expire (24 months at most), so set yourself a calendar reminder to renew it.',
                    ] as $i => $step): ?>
                    <li class="flex gap-3"><span class="grid h-6 w-6 flex-none place-items-center rounded-full bg-brand-50 text-xs font-bold text-brand-700"><?= $i + 1 ?></span><span><?= $step ?></span></li>
                    <?php endforeach; ?>
                </ol>
                <div class="grid gap-5 p-6 sm:grid-cols-2">
                    <div class="sm:col-span-2"><label class="field-label" for="m_redirect">Redirect URI</label>
                        <div class="flex gap-2"><input id="m_redirect" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-xs" value="<?= e(MicrosoftCalendarService::redirectUri()) ?>" onclick="this.select()"><button type="button" class="btn btn-secondary btn-sm" data-copy="#m_redirect">Copy</button></div>
                        <?php if (!is_https()): ?><p class="field-hint text-amber-700">Microsoft only accepts https:// addresses. Turn on SSL first.</p><?php endif; ?></div>
                    <div class="sm:col-span-2"><label class="field-label" for="ms_client_id">Application (client) ID</label><input id="ms_client_id" name="ms_client_id" class="field font-mono text-xs" value="<?= $v('ms_client_id') ?>" placeholder="1a2b3c4d-1111-2222-3333-444455556666" autocomplete="off"></div>
                    <div><label class="field-label" for="ms_client_secret">Client secret (Value)</label><input id="ms_client_secret" name="ms_client_secret" type="password" class="field font-mono text-xs" autocomplete="off" placeholder="<?= !empty($s['ms_client_secret_enc']) ? '•••••• saved (leave empty to keep)' : 'abc8Q~…' ?>"><p class="field-hint">Stored encrypted. Clear the client ID to remove both.</p></div>
                    <div><label class="field-label" for="ms_tenant_id">Tenant</label><input id="ms_tenant_id" name="ms_tenant_id" class="field font-mono text-xs" value="<?= $v('ms_tenant_id', 'common') ?>" autocomplete="off"><p class="field-hint"><code>common</code> allows work and personal accounts. Enter your Directory (tenant) ID to allow only your organization.</p></div>
                    <?php if (MicrosoftCalendarService::isConfigured() && MicrosoftCalendarService::tenant() !== 'consumers'): ?>
                    <p class="text-xs text-slate-500 sm:col-span-2">Do team members see "Need admin approval"? A Microsoft 365 administrator can <?= $gl(e('https://login.microsoftonline.com/' . (MicrosoftCalendarService::tenant() === 'common' ? 'organizations' : rawurlencode(MicrosoftCalendarService::tenant())) . '/adminconsent?' . http_build_query(['client_id' => MicrosoftCalendarService::clientId(), 'redirect_uri' => url('admin/settings.php')])), 'approve the app for everyone') ?>. Add <code><?= e(url('admin/settings.php')) ?></code> as a second redirect URI first.</p>
                    <?php endif; ?>
                </div>
                <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
            </form>
        </section>

        <!-- REMINDERS -->
        <section id="reminders" class="card scroll-mt-8">
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">Cron job</h2>
                <p class="mt-0.5 text-xs text-slate-500"><code>cron.php</code> sends reminders (<?= ($ro = reminder_offsets()) ? e(implode(', ', array_map('fmt_offset', $ro))) . ' before' : 'currently off' ?>, <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/notifications.php')) ?>#reminders">change</a>) and refreshes connected calendars every <?= setting_int('sync_interval_minutes', 15) ?> minutes.</p>
            </div>
            <div class="space-y-4 p-6 text-sm">
                <p class="flex items-center gap-2"><span class="h-2 w-2 rounded-full <?= $cronLast !== '' && strtotime($cronLast . ' UTC') > time() - 3600 ? 'bg-emerald-500' : 'bg-slate-300' ?>"></span>
                    <?= $cronLast !== '' ? 'Last cron run: ' . e(fmt_date($cronLast) . ', ' . fmt_time($cronLast)) : 'The cron job has not run yet.' ?></p>
                <div>
                    <p class="font-medium">Set up in cPanel → Cron Jobs → "Once Per Fifteen Minutes" (*/15 * * * *), command:</p>
                    <div class="mt-2 flex gap-2"><input id="cronCli" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-[11px]" value="<?= e('php -q ' . ROOT_DIR . '/cron.php >/dev/null 2>&1') ?>"><button type="button" class="btn btn-secondary btn-sm" data-copy="#cronCli" data-copy-msg="Command copied">Copy</button></div>
                </div>
                <?php if ($cronUrl): ?>
                <div>
                    <p class="font-medium">Or, if your host only allows URLs:</p>
                    <div class="mt-2 flex gap-2"><input id="cronUrl" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-[11px]" value="<?= e('curl -fsS "' . $cronUrl . '" >/dev/null') ?>"><button type="button" class="btn btn-secondary btn-sm" data-copy="#cronUrl" data-copy-msg="Command copied">Copy</button></div>
                    <p class="field-hint">This URL contains a secret token. Keep it private.</p>
                </div>
                <?php endif; ?>
                <form method="post" <?= $cronUrl ? 'data-confirm="Create a new cron URL? The current one stops working."' : '' ?>><?= Csrf::field() ?><input type="hidden" name="action" value="cron_token"><button class="btn btn-secondary btn-sm"><?= $cronUrl ? 'Regenerate cron URL' : 'Create cron URL' ?></button></form>
            </div>
        </section>

        <!-- SECURITY -->
        <form method="post" id="security" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="security">
            <?php $adm = Database::fetch("SELECT COUNT(*) AS n, SUM(totp_enabled_at IS NOT NULL) AS with2fa FROM users WHERE role = 'admin' AND is_active = 1"); ?>
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">Security</h2>
                <p class="mt-0.5 text-xs text-slate-500">Everyone can turn on two-factor authentication under <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/security.php')) ?>">Security</a>. <?= (int) $adm['with2fa'] ?> of <?= (int) $adm['n'] ?> Super Admin(s) use it.</p>
            </div>
            <label class="flex items-start justify-between gap-4 p-6">
                <span><span class="block text-sm font-medium">Require 2FA for Super Admins</span><span class="text-xs text-slate-500">Super Admins without it can only open the Security page until they set it up. Hosts can still choose.</span></span>
                <span class="switch"><input type="checkbox" name="require_2fa_admins" value="1" <?= $isChecked('require_2fa_admins') ?>><span></span></span>
            </label>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
        </form>

        <!-- PROTECTION -->
        <form method="post" id="protection" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="protection">
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">Spam protection</h2>
                <p class="mt-0.5 text-xs text-slate-500">A hidden honeypot field and a timing check run automatically. You can also limit booking attempts per visitor.</p>
            </div>
            <div class="grid gap-5 p-6 sm:grid-cols-2">
                <div><label class="field-label" for="booking_rate_limit">Max booking attempts</label><input id="booking_rate_limit" name="booking_rate_limit" type="number" min="1" max="1000" class="field" value="<?= $v('booking_rate_limit', '10') ?>"></div>
                <div><label class="field-label" for="booking_rate_window_minutes">Per (minutes), per IP address</label><input id="booking_rate_window_minutes" name="booking_rate_window_minutes" type="number" min="1" max="1440" class="field" value="<?= (int) round(((int) ($s['booking_rate_window'] ?? 3600)) / 60) ?>"></div>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
