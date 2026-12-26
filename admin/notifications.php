<?php
/**
 * Notification & reminder center.
 *  - Everyone: activity feed (bell), personal email + push alerts (Telegram / webhook)
 *  - Super Admin: client emails per event, reminder intervals, team-wide push,
 *    email templates with placeholders
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$self    = 'admin/notifications.php';
$uid     = (int) Auth::id();
$isAdmin = Auth::isAdmin();

// Bell item click → mark read and go.
if (($open = (int) input('open', '0', 'get')) > 0) {
    $target = Inbox::open($uid, $open);
    redirect($target && is_internal_url($target) ? $target : $self);
}

/** Validate + encrypt a webhook URL ('' clears). Throws on unsafe URLs. */
function webhook_enc(string $url): string
{
    if ($url === '') {
        return '';
    }
    $url = HttpClient::normalizeUrl($url);
    HttpClient::resolveSafe((string) parse_url($url, PHP_URL_HOST));
    return encrypt_secret($url);
}

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $anchor = '';
    try {
        switch ($action) {
            case 'mark_all_read':
                $n = Inbox::markAllRead($uid);
                flash('success', $n ? "Marked {$n} notification(s) as read." : 'Nothing unread.');
                $back = $_SERVER['HTTP_REFERER'] ?? '';
                redirect(is_internal_url($back) ? $back : $self);

            case 'my_alerts':
            case 'test_my_push':           // "Send test" also saves the form first
                $anchor = '#mine';
                foreach (array_keys(Push::EVENTS) as $ev) {
                    Prefs::set($uid, 'alert_email_' . $ev, !empty($_POST['email'][$ev]));
                    Prefs::set($uid, 'push_' . $ev, !empty($_POST['push'][$ev]));
                }
                $tok  = trim((string) ($_POST['telegram_token'] ?? ''));
                $chat = trim((string) ($_POST['telegram_chat_id'] ?? ''));
                if (!empty($_POST['telegram_clear'])) {
                    Prefs::set($uid, 'telegram_token_enc', '');
                    Prefs::set($uid, 'telegram_chat_id', '');
                } else {
                    if ($tok !== '') {
                        if (!Push::validTelegramToken($tok)) throw new InvalidArgumentException('That does not look like a Telegram bot token (format 123456:ABC…).');
                        Prefs::set($uid, 'telegram_token_enc', encrypt_secret($tok));
                    }
                    if ($chat !== '' && !Push::validChatId($chat)) throw new InvalidArgumentException('Chat ID must be a number (e.g. 123456789 or -100…) or @channelname.');
                    Prefs::set($uid, 'telegram_chat_id', $chat);
                }
                $hook = trim((string) ($_POST['webhook_url'] ?? ''));
                if (!empty($_POST['webhook_clear'])) {
                    Prefs::set($uid, 'webhook_url_enc', '');
                } elseif ($hook !== '') {
                    Prefs::set($uid, 'webhook_url_enc', webhook_enc($hook));
                }
                if ($action === 'test_my_push') {
                    push_result_flash(Push::test(Prefs::get($uid, 'telegram_token_enc'), Prefs::get($uid, 'telegram_chat_id'), Prefs::get($uid, 'webhook_url_enc')));
                } else {
                    flash('success', 'Your alert preferences were saved.');
                }
                break;

            case 'client_emails':
                Auth::requireAdmin();
                $anchor = '#clients';
                foreach (array_keys(Push::EVENTS) as $ev) {
                    setting_set('notify_client_' . $ev, !empty($_POST['client'][$ev]));
                }
                setting_set('send_admin_emails', !empty($_POST['send_admin_emails']));
                $team = input('admin_notify_email');
                if ($team !== '' && !valid_email($team)) throw new InvalidArgumentException('Team copy email is invalid.');
                setting_set('admin_notify_email', $team !== '' ? valid_email($team) : '');
                flash('success', 'Email notification settings saved.');
                break;

            case 'reminders':
                Auth::requireAdmin();
                $anchor = '#reminders';
                $list = array_map('intval', (array) ($_POST['offsets'] ?? []));
                $custom = (int) input('custom_value');
                if ($custom > 0) {
                    $list[] = $custom * (['minutes' => 1, 'hours' => 60, 'days' => 1440][input('custom_unit')] ?? 60);
                }
                $list = array_values(array_unique(array_filter($list, static fn ($v) => $v >= 5 && $v <= 20160)));
                rsort($list);
                if (count($list) > 6) throw new InvalidArgumentException('Choose at most 6 reminder times.');
                setting_set('reminder_offsets', implode(',', $list));
                flash('success', $list ? 'Reminders: ' . implode(', ', array_map(static fn ($o) => fmt_offset($o) . ' before', $list)) . '.' : 'Reminders turned off.');
                break;

            case 'team_push':
            case 'test_team_push':
                Auth::requireAdmin();
                $anchor = '#team';
                $events = array_values(array_intersect(array_keys(Push::EVENTS), (array) ($_POST['events'] ?? [])));
                setting_set('team_push_events', implode(',', $events));
                $tok  = trim((string) ($_POST['telegram_token'] ?? ''));
                $chat = trim((string) ($_POST['telegram_chat_id'] ?? ''));
                if (!empty($_POST['telegram_clear'])) {
                    setting_set('team_telegram_token_enc', '');
                    setting_set('team_telegram_chat_id', '');
                } else {
                    if ($tok !== '') {
                        if (!Push::validTelegramToken($tok)) throw new InvalidArgumentException('That does not look like a Telegram bot token (format 123456:ABC…).');
                        setting_set('team_telegram_token_enc', encrypt_secret($tok));
                    }
                    if ($chat !== '' && !Push::validChatId($chat)) throw new InvalidArgumentException('Chat ID must be a number (e.g. 123456789 or -100…) or @channelname.');
                    setting_set('team_telegram_chat_id', $chat);
                }
                $hook = trim((string) ($_POST['webhook_url'] ?? ''));
                if (!empty($_POST['webhook_clear'])) {
                    setting_set('team_webhook_url_enc', '');
                } elseif ($hook !== '') {
                    setting_set('team_webhook_url_enc', webhook_enc($hook));
                }
                if ($action === 'test_team_push') {
                    push_result_flash(Push::test(setting('team_telegram_token_enc'), setting('team_telegram_chat_id'), setting('team_webhook_url_enc')));
                } else {
                    flash('success', 'Team push settings saved.');
                }
                break;

            case 'templates':
                Auth::requireAdmin();
                $anchor = '#templates';
                foreach (array_keys(Templates::TYPES) as $t) {
                    if (!empty($_POST['reset'][$t])) {
                        setting_set("tpl_{$t}_subject", '');
                        setting_set("tpl_{$t}_intro", '');
                        continue;
                    }
                    $subj  = clean_line((string) ($_POST['subject'][$t] ?? ''), 200);
                    $intro = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['intro'][$t] ?? ''))), 0, 2000);
                    // Store only if it differs from the default (so future default updates still apply).
                    setting_set("tpl_{$t}_subject", $subj === Templates::TYPES[$t][1] ? '' : $subj);
                    setting_set("tpl_{$t}_intro", $intro === Templates::TYPES[$t][2] ? '' : $intro);
                }
                flash('success', 'Email templates saved.');
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self . $anchor);
}

function push_result_flash(array $r): void
{
    if (!$r) {
        flash('warning', 'Nothing to test yet: save a Telegram bot token + chat ID or a webhook URL first.');
        return;
    }
    foreach ($r as $target => $res) {
        $res === true ? flash('success', "{$target}: test message delivered.") : flash('error', "{$target}: {$res}");
    }
}

// ---------------------------------------------------------------------
$page   = max(1, (int) input('page', '1', 'get'));
$items  = Inbox::latest($uid, 30, ($page - 1) * 30);
$total  = (int) Database::value('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$uid]);
$unread = Inbox::unreadCount($uid);
$prefs  = Prefs::all($uid);
$offsets = reminder_offsets();
$presets = [10080 => '1 week', 2880 => '2 days', 1440 => '24 hours', 720 => '12 hours', 240 => '4 hours', 120 => '2 hours', 60 => '1 hour', 30 => '30 minutes', 15 => '15 minutes'];
$teamEvents = array_map('trim', explode(',', (string) setting('team_push_events', '')));

$pageTitle    = 'Notifications';
$pageSubtitle = 'Alerts, reminders, push notifications and email texts.';
$active       = 'notifications';
require APP_DIR . '/views/admin_header.php';

$sections = ['activity' => 'Activity', 'mine' => 'My alerts'];
if ($isAdmin) {
    $sections += ['clients' => 'Emails', 'reminders' => 'Reminders', 'team' => 'Team push', 'templates' => 'Email templates'];
}
$pushInputs = static function (string $tokenEnc, string $chat, string $hookEnc): void { ?>
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label class="field-label">Telegram bot token</label>
            <input name="telegram_token" type="password" class="field font-mono text-xs" autocomplete="off" placeholder="<?= $tokenEnc ? '•••••• saved (leave empty to keep)' : '123456789:AAE…' ?>">
        </div>
        <div>
            <label class="field-label">Telegram chat ID</label>
            <input name="telegram_chat_id" class="field font-mono text-xs" value="<?= e($chat) ?>" placeholder="123456789 or @mychannel">
        </div>
        <div class="sm:col-span-2">
            <label class="field-label">Webhook URL <span class="font-normal text-slate-400">(Slack, Discord, Zapier, Make, n8n…)</span></label>
            <input name="webhook_url" type="url" class="field font-mono text-xs" autocomplete="off" placeholder="<?= $hookEnc ? '•••••• saved (leave empty to keep)' : 'https://hooks.slack.com/services/…' ?>">
            <p class="field-hint">We POST JSON with <code>text</code> (Slack), <code>content</code> (Discord) and a <code>booking</code> object. Private/local addresses are blocked.</p>
        </div>
        <div class="flex flex-wrap gap-4 text-xs text-slate-500 sm:col-span-2">
            <?php if ($tokenEnc): ?><label class="flex items-center gap-2"><input type="checkbox" name="telegram_clear" value="1"> Remove Telegram</label><?php endif; ?>
            <?php if ($hookEnc): ?><label class="flex items-center gap-2"><input type="checkbox" name="webhook_clear" value="1"> Remove webhook</label><?php endif; ?>
        </div>
    </div>
<?php };
?>
<div class="grid gap-8 lg:grid-cols-[200px_minmax(0,1fr)]">
    <nav class="hidden lg:block">
        <ul class="sticky top-10 space-y-1 text-sm font-medium">
            <?php foreach ($sections as $id => $label): ?><li><a href="#<?= $id ?>" class="block rounded-lg px-3 py-2 text-slate-600 transition hover:bg-white hover:text-slate-900"><?= e($label) ?></a></li><?php endforeach; ?>
        </ul>
    </nav>
    <div class="space-y-8">
        <!-- ACTIVITY -->
        <section id="activity" class="card scroll-mt-8">
            <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div><h2 class="text-base font-semibold">Activity</h2><p class="text-xs text-slate-500"><?= $unread ?> unread</p></div>
                <?php if ($unread): ?><form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="mark_all_read"><button class="btn btn-secondary btn-sm">Mark all as read</button></form><?php endif; ?>
            </div>
            <?php if (!$items): ?>
                <p class="px-6 py-10 text-center text-sm text-slate-500">No activity yet. New bookings, cancellations, reschedules and sync problems will show up here.</p>
            <?php else: ?>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($items as $n): [$tlabel, $tcls] = Inbox::TYPES[$n['type']] ?? ['Update', 'text-slate-600 bg-slate-100']; ?>
                <li>
                    <a href="<?= e(url($self, ['open' => $n['id']])) ?>" class="flex items-start gap-3 px-6 py-3.5 transition hover:bg-slate-50 <?= $n['is_read'] ? '' : 'bg-brand-50/40' ?>">
                        <span class="mt-1.5 h-2 w-2 flex-none rounded-full <?= $n['is_read'] ? 'bg-transparent' : 'bg-brand-600' ?>"></span>
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-2"><span class="rounded-full px-2 py-0.5 text-[11px] font-semibold <?= $tcls ?>"><?= e($tlabel) ?></span><span class="truncate text-sm font-medium text-slate-900"><?= e($n['title']) ?></span></span>
                            <span class="mt-0.5 block truncate text-xs text-slate-500"><?= e($n['body']) ?></span>
                        </span>
                        <span class="flex-none text-xs text-slate-400"><?= e(time_ago($n['created_at'])) ?></span>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($total > 30): ?>
            <div class="flex justify-between border-t border-slate-100 px-6 py-3 text-sm">
                <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e(url($self, ['page' => $page - 1])) ?>#activity">← Newer</a><?php else: ?><span></span><?php endif; ?>
                <?php if ($page * 30 < $total): ?><a class="btn btn-ghost btn-sm" href="<?= e(url($self, ['page' => $page + 1])) ?>#activity">Older →</a><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </section>

        <!-- MY ALERTS -->
        <section id="mine" class="card scroll-mt-8">
            <form method="post">
                <?= Csrf::field() ?><input type="hidden" name="action" value="my_alerts">
                <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">My alerts</h2><p class="text-xs text-slate-500">How you hear about <em>your</em> bookings. The bell always shows everything.</p></div>
                <div class="overflow-x-auto px-6 py-4">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-400"><th class="py-2">When a booking is…</th><th class="py-2 text-center">Email me</th><th class="py-2 text-center">Push (Telegram / webhook)</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach (Push::EVENTS as $ev => $label): ?>
                            <tr>
                                <td class="py-3 font-medium text-slate-700"><?= e(ucfirst(strtolower(str_replace('Booking ', '', $label)))) ?><?= $ev === 'created' ? ' (new)' : '' ?></td>
                                <td class="py-3 text-center"><label class="switch"><input type="checkbox" name="email[<?= $ev ?>]" value="1" <?= ($prefs['alert_email_' . $ev] ?? '1') === '1' ? 'checked' : '' ?> aria-label="Email for <?= e($label) ?>"><span></span></label></td>
                                <td class="py-3 text-center"><label class="switch"><input type="checkbox" name="push[<?= $ev ?>]" value="1" <?= ($prefs['push_' . $ev] ?? '0') === '1' ? 'checked' : '' ?> aria-label="Push for <?= e($label) ?>"><span></span></label></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-slate-100 bg-slate-50/50 p-6">
                    <h3 class="mb-1 text-sm font-semibold">Personal push targets <span class="font-normal text-slate-400">(optional)</span></h3>
                    <p class="mb-4 text-xs text-slate-500">Telegram: message <a class="font-semibold text-brand-600 hover:underline" href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> → /newbot → copy the token. Send any message to your bot, then get your chat ID from <a class="font-semibold text-brand-600 hover:underline" href="https://t.me/userinfobot" target="_blank" rel="noopener">@userinfobot</a>.</p>
                    <?php $pushInputs((string) $prefs['telegram_token_enc'], (string) $prefs['telegram_chat_id'], (string) $prefs['webhook_url_enc']); ?>
                </div>
                <div class="flex flex-row-reverse flex-wrap justify-start gap-2 border-t border-slate-100 px-6 py-4">
                    <button class="btn btn-primary">Save my alerts</button><!-- first in DOM = default for Enter -->
                    <button class="btn btn-secondary" name="action" value="test_my_push">Save &amp; send test notification</button>
                </div>
            </form>
        </section>

        <?php if ($isAdmin): ?>
        <!-- CLIENT EMAILS -->
        <form method="post" id="clients" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="client_emails">
            <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Emails</h2><p class="text-xs text-slate-500">Instant emails for the whole site. Master switches for client/host email are in Settings.</p></div>
            <div class="grid gap-6 p-6 sm:grid-cols-2">
                <div>
                    <p class="mb-3 text-sm font-semibold">Email the client when a booking is…</p>
                    <?php foreach (Push::EVENTS as $ev => $label): ?>
                    <label class="flex items-center justify-between gap-3 py-1.5 text-sm"><span><?= e(ucfirst(strtolower(str_replace('Booking ', '', $label)))) ?><?= $ev === 'created' ? ' (new)' : '' ?></span><span class="switch"><input type="checkbox" name="client[<?= $ev ?>]" value="1" <?= setting_bool('notify_client_' . $ev, true) ? 'checked' : '' ?>><span></span></span></label>
                    <?php endforeach; ?>
                    <?php if (!setting_bool('send_client_emails', true)): ?><p class="mt-2 text-xs text-amber-700">Client emails are switched off entirely in Settings → Notifications.</p><?php endif; ?>
                </div>
                <div>
                    <label class="flex items-center justify-between gap-3 py-1.5 text-sm font-semibold">Email hosts (their own preferences apply)<span class="switch"><input type="checkbox" name="send_admin_emails" value="1" <?= setting_bool('send_admin_emails', true) ? 'checked' : '' ?>><span></span></span></label>
                    <label class="field-label mt-4" for="admin_notify_email">Team copy <span class="font-normal text-slate-400">(optional)</span></label>
                    <input id="admin_notify_email" name="admin_notify_email" type="email" class="field" value="<?= e((string) setting('admin_notify_email', '')) ?>" placeholder="office@example.com">
                    <p class="field-hint">Receives a copy of every new, cancelled and rescheduled booking for all hosts.</p>
                </div>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save</button></div>
        </form>

        <!-- REMINDERS -->
        <form method="post" id="reminders" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="reminders">
            <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Automatic reminders</h2><p class="text-xs text-slate-500">Emailed to clients of confirmed bookings by the cron job. Each reminder is sent once; meetings booked shortly before a reminder time skip it.</p></div>
            <div class="p-6">
                <div class="flex flex-wrap gap-2">
                    <?php foreach ($presets + array_diff_key(array_combine($offsets, array_map('fmt_offset', $offsets)) ?: [], $presets) as $min => $label): ?>
                    <label class="cursor-pointer">
                        <input type="checkbox" name="offsets[]" value="<?= (int) $min ?>" class="peer sr-only" <?= in_array((int) $min, $offsets, true) ? 'checked' : '' ?>>
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3.5 py-1.5 text-sm font-medium text-slate-600 transition peer-checked:border-brand-500 peer-checked:bg-brand-50 peer-checked:text-brand-700 peer-focus-visible:ring-4 peer-focus-visible:ring-brand-100"><?= e($label) ?> before</span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <div class="mt-5 flex flex-wrap items-end gap-2">
                    <div><label class="field-label" for="custom_value">Custom</label><input id="custom_value" name="custom_value" type="number" min="1" max="336" class="field w-24"></div>
                    <select name="custom_unit" class="field w-32" aria-label="Unit"><option value="minutes">minutes</option><option value="hours" selected>hours</option><option value="days">days</option></select>
                    <span class="pb-2.5 text-sm text-slate-500">before</span>
                </div>
                <p class="mt-4 text-xs <?= setting('cron_last_run') ? 'text-slate-500' : 'text-amber-700' ?>"><?= setting('cron_last_run') ? 'Cron last ran ' . e(time_ago(setting('cron_last_run'))) . '.' : 'The cron job has not run yet: set it up in Settings → Reminders, or no reminders will be sent.' ?></p>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save reminders</button></div>
        </form>

        <!-- TEAM PUSH -->
        <section id="team" class="card scroll-mt-8">
            <form method="post">
                <?= Csrf::field() ?><input type="hidden" name="action" value="team_push">
                <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Team-wide push</h2><p class="text-xs text-slate-500">One Telegram chat or webhook that hears about every host's bookings.</p></div>
                <div class="space-y-5 p-6">
                    <div class="flex flex-wrap gap-4 text-sm">
                        <?php foreach (Push::EVENTS as $ev => $label): ?><label class="flex items-center gap-2"><input type="checkbox" name="events[]" value="<?= $ev ?>" <?= in_array($ev, $teamEvents, true) ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?>
                    </div>
                    <?php $pushInputs((string) setting('team_telegram_token_enc', ''), (string) setting('team_telegram_chat_id', ''), (string) setting('team_webhook_url_enc', '')); ?>
                </div>
                <div class="flex flex-row-reverse flex-wrap justify-start gap-2 border-t border-slate-100 px-6 py-4">
                    <button class="btn btn-primary">Save team push</button>
                    <button class="btn btn-secondary" name="action" value="test_team_push">Save &amp; send test notification</button>
                </div>
            </form>
        </section>

        <!-- TEMPLATES -->
        <form method="post" id="templates" class="card scroll-mt-8">
            <?= Csrf::field() ?><input type="hidden" name="action" value="templates">
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">Client email templates</h2>
                <p class="mt-1 text-xs text-slate-500">Edit the subject and opening message. Booking details, calendar buttons and the reschedule link are always added below your text.</p>
                <div class="mt-3 flex flex-wrap gap-1.5">
                    <?php foreach (Templates::PLACEHOLDERS as $ph): ?><button type="button" class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-[11px] text-slate-600 hover:bg-brand-50 hover:text-brand-700" data-copy="{<?= $ph ?>}" data-copy-msg="Copied {<?= $ph ?>}">{<?= $ph ?>}</button><?php endforeach; ?>
                </div>
            </div>
            <div class="divide-y divide-slate-100">
                <?php foreach (Templates::TYPES as $t => [$label, $defSubject, $defIntro]): $custom = setting("tpl_{$t}_subject") !== null || setting("tpl_{$t}_intro") !== null; ?>
                <details class="group px-6 py-4" <?= $custom ? 'open' : '' ?>>
                    <summary class="flex cursor-pointer list-none items-center justify-between text-sm font-semibold">
                        <span><?= e($label) ?> <?= $custom ? '<span class="ml-2 rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-700">Customized</span>' : '' ?></span>
                        <svg class="h-4 w-4 text-slate-400 transition group-open:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                    </summary>
                    <div class="mt-4 space-y-3">
                        <div><label class="field-label">Subject</label><input name="subject[<?= $t ?>]" class="field" maxlength="200" value="<?= e(Templates::raw($t, 'subject')) ?>"></div>
                        <div><label class="field-label">Intro message</label><textarea name="intro[<?= $t ?>]" rows="3" maxlength="2000" class="field"><?= e(Templates::raw($t, 'intro')) ?></textarea></div>
                        <?php if ($custom): ?><label class="flex items-center gap-2 text-xs text-slate-500"><input type="checkbox" name="reset[<?= $t ?>]" value="1"> Reset to the default text</label><?php endif; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </div>
            <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save templates</button></div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
