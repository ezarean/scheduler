<?php
/** Account security: two-factor authentication (TOTP) and recovery codes. Own account only. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();
header('Cache-Control: no-store, private');
header('Referrer-Policy: same-origin');   // "no-referrer" would make browsers send "Origin: null" and fail the CSRF check

$self = 'admin/security.php';
$uid  = (int) Auth::id();
$me   = Database::fetch('SELECT * FROM users WHERE id = ?', [$uid]);
$on   = TwoFactor::isEnabled($me);
$must = Auth::isAdmin() && setting_bool('require_2fa_admins', false);

// The new secret waits in the session (encrypted) until one code proves the app has it.
$setup = $_SESSION['totp_setup'] ?? null;
if ($on || !is_array($setup) || time() - (int) $setup['at'] > 900) {
    unset($_SESSION['totp_setup']);
    $setup = null;
}

/** Password + code of the signed-in user. Returns an error or null. */
$reauth = static function () use ($me, $uid): ?string {
    if ($problem = Auth::confirmPassword($uid, (string) ($_POST['current_password'] ?? ''))) {
        return $problem;
    }
    return match (TwoFactor::verify($me, input('code'))) {
        'ok'     => null,
        'locked' => 'Too many wrong codes. Please try again in 15 minutes.',
        default  => 'That code is not valid. Each code works only once: wait for the next one and try again.',
    };
};

if (is_post()) {
    Csrf::validate();
    $error = null;
    switch (input('action')) {
        case 'dismiss_banner':
            Prefs::set($uid, 'hide_2fa_banner', '1');
            redirect('admin/');

        case 'start':
            if (!$on) {
                $_SESSION['totp_setup'] = ['secret' => encrypt_secret(TotpService::generateSecret()), 'at' => time()];
            }
            break;

        case 'cancel_setup':
            unset($_SESSION['totp_setup']);
            break;

        case 'confirm':
            if ($on) {
                break;
            }
            if ($setup === null) {
                $error = 'This setup took longer than 15 minutes. Please start again.';
                break;
            }
            if ($error = Auth::confirmPassword($uid, (string) ($_POST['current_password'] ?? ''))) {
                break;
            }
            $secret = decrypt_secret($setup['secret']);
            $step   = TotpService::verify($secret, (string) preg_replace('/\s+/', '', input('code')));
            if ($step === null) {
                $error = 'That code does not match. Check that your phone sets its time automatically, then enter the current code.';
                break;
            }
            $_SESSION['recovery_codes'] = TwoFactor::enable($uid, $secret, $step);
            unset($_SESSION['totp_setup']);
            Auth::renewSession($uid);   // other devices have to sign in again, with a code
            flash('success', 'Two-factor authentication is on. Save your recovery codes now.');
            break;

        case 'new_codes':
            if ($on && ($error = $reauth()) === null) {
                $_SESSION['recovery_codes'] = TwoFactor::regenerateRecoveryCodes($uid);
                flash('success', 'New recovery codes created. The old ones no longer work.');
            }
            break;

        case 'disable':
            if ($must) {
                $error = 'Two-factor authentication is required for Super Admins on this site (Settings → Security).';
            } elseif ($on && ($error = $reauth()) === null) {
                TwoFactor::disable($uid);
                Auth::renewSession($uid);
                flash('success', 'Two-factor authentication is off.');
            }
            break;
    }
    if ($error !== null) {
        flash('error', $error);
    }
    redirect($self);
}

$codes = $_SESSION['recovery_codes'] ?? null;   // shown once
unset($_SESSION['recovery_codes']);
$left  = $on ? TwoFactor::recoveryCodesLeft($uid) : 0;
$site  = (string) setting('site_name', 'Scheduler');

$pageTitle    = 'Security';
$pageSubtitle = 'Protect your sign-in with a second step.';
$active       = 'security';
require APP_DIR . '/views/admin_header.php';

$confirmFields = static function (string $id): void { ?>
    <div><label class="field-label" for="<?= $id ?>_pw">Current password</label><input id="<?= $id ?>_pw" name="current_password" type="password" class="field" autocomplete="current-password" required></div>
    <div><label class="field-label" for="<?= $id ?>_code">Code from your app, or a recovery code</label><input id="<?= $id ?>_code" name="code" class="field font-mono" autocomplete="one-time-code" maxlength="14" required></div>
<?php };
?>
<div class="max-w-3xl space-y-6">
<?php if ($must && !$on): ?>
<div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Super Admins on this site need two-factor authentication. Set it up here to open the rest of the admin panel.</div>
<?php endif; ?>

<?php if ($codes): ?>
<section class="card border-amber-300 p-6">
    <h2 class="text-base font-semibold">Your recovery codes</h2>
    <p class="mt-1 text-sm text-slate-600">If you lose your phone, each code signs you in once. They are shown <strong>only now</strong>. Keep them in a password manager or on paper, not on your phone.</p>
    <pre id="recoveryCodes" class="mt-4 grid grid-cols-1 gap-x-8 gap-y-1 rounded-xl bg-slate-50 p-5 font-mono text-base tracking-wider ring-1 ring-slate-200 sm:grid-cols-2"><?php foreach ($codes as $c): ?><span><?= e($c) ?>
</span><?php endforeach; ?></pre>
    <div class="mt-4 flex flex-wrap gap-2">
        <button type="button" class="btn btn-primary btn-sm" data-copy="#recoveryCodes" data-copy-msg="Recovery codes copied">Copy codes</button>
        <a class="btn btn-secondary btn-sm" download="recovery-codes.txt" href="data:text/plain;charset=utf-8,<?= e(rawurlencode('Recovery codes for ' . $me['email'] . ' at ' . $site . "\r\nEach code works once.\r\n\r\n" . implode("\r\n", $codes) . "\r\n")) ?>">Download .txt</a>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-6 py-4">
        <div><h2 class="text-base font-semibold">Two-factor authentication (2FA)</h2><p class="mt-0.5 text-xs text-slate-500">Works with Google Authenticator, Apple Passwords, 1Password, Authy and similar apps.</p></div>
        <span class="flex-none rounded-full px-2.5 py-1 text-xs font-semibold <?= $on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>"><?= $on ? 'On' : 'Off' ?></span>
    </div>

    <?php if ($on): ?>
    <div class="p-6 text-sm">
        <p class="text-slate-600">On since <?= e(fmt_date($me['totp_enabled_at'])) ?>. You need a code from your app each time you sign in.</p>
        <p class="mt-2 <?= $left < 3 ? 'font-medium text-amber-700' : 'text-slate-600' ?>"><?= $left ?> of <?= TwoFactor::RECOVERY_CODES ?> recovery codes left<?= $left < 3 ? '. Create new ones soon.' : '.' ?></p>
        <details class="mt-5 rounded-xl border border-slate-200"><summary class="cursor-pointer px-4 py-3 font-medium">Create new recovery codes</summary>
            <form method="post" class="grid gap-4 border-t border-slate-100 p-4 sm:grid-cols-2"><?= Csrf::field() ?><input type="hidden" name="action" value="new_codes"><?php $confirmFields('nc'); ?>
                <div class="sm:col-span-2"><button class="btn btn-secondary">Replace my codes</button></div></form>
        </details>
        <?php if (!$must): ?>
        <details class="mt-3 rounded-xl border border-slate-200"><summary class="cursor-pointer px-4 py-3 font-medium text-rose-600">Turn off 2FA</summary>
            <form method="post" class="grid gap-4 border-t border-slate-100 p-4 sm:grid-cols-2"><?= Csrf::field() ?><input type="hidden" name="action" value="disable"><?php $confirmFields('off'); ?>
                <div class="sm:col-span-2"><button class="btn btn-danger">Turn off 2FA</button></div></form>
        </details>
        <?php endif; ?>
    </div>

    <?php elseif ($setup): $secret = decrypt_secret($setup['secret']); ?>
    <div class="grid gap-8 p-6 md:grid-cols-[220px_minmax(0,1fr)]">
        <div>
            <div class="mx-auto w-[220px] overflow-hidden rounded-xl ring-1 ring-slate-200" data-qr><?= QrCode::svg(TotpService::uri($secret, (string) $me['email'], $site), 'QR code for your authenticator app') ?></div>
        </div>
        <div class="min-w-0">
            <p class="text-sm font-semibold">1. Scan the code with your authenticator app</p>
            <p class="mt-1 text-sm text-slate-600">On this phone, or can't scan? <a class="font-semibold text-brand-600 hover:underline" href="<?= e(TotpService::uri($secret, (string) $me['email'], $site)) ?>">Open in your app</a> or enter this key:</p>
            <div class="mt-2 flex gap-2"><input id="totpKey" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-xs" value="<?= e(trim(chunk_split($secret, 4, ' '))) ?>" onclick="this.select()"><button type="button" class="btn btn-secondary btn-sm" data-copy="#totpKey" data-copy-msg="Key copied">Copy</button></div>
            <form method="post" class="mt-6 space-y-4"><?= Csrf::field() ?><input type="hidden" name="action" value="confirm">
                <p class="text-sm font-semibold">2. Confirm</p>
                <div><label class="field-label" for="code">6-digit code from the app</label><input id="code" name="code" class="field font-mono text-lg tracking-[.3em]" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus></div>
                <div><label class="field-label" for="pw">Your password</label><input id="pw" name="current_password" type="password" class="field" autocomplete="current-password" required></div>
                <button class="btn btn-primary w-full">Turn on 2FA</button>
            </form>
            <form method="post" class="mt-2"><?= Csrf::field() ?><input type="hidden" name="action" value="cancel_setup"><button class="btn btn-ghost w-full">Cancel</button></form>
        </div>
    </div>

    <?php else: ?>
    <div class="p-6 text-sm text-slate-600">
        <p>Even if someone learns your password, they can't sign in without your phone. Setup takes about two minutes.</p>
        <form method="post" class="mt-5"><?= Csrf::field() ?><input type="hidden" name="action" value="start"><button class="btn btn-primary">Set up 2FA</button></form>
    </div>
    <?php endif; ?>
</section>

<p class="text-sm text-slate-500">Change your password or sign-in email in <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/profile.php')) ?>#account">My profile</a>. Changing it signs out all your other devices.</p>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
