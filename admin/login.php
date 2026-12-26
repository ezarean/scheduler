<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$next = input('next', '', 'get') ?: input('next');
if (Auth::check()) {
    redirect(safe_next($next));
}

$error = null;
$email = '';
$lockedText = static function (): string {
    $mins = max(1, (int) ceil(Auth::lockoutRemaining() / 60));
    return "Too many failed attempts. Please try again in {$mins} minute" . ($mins > 1 ? 's' : '') . '.';
};

if (is_post()) {
    Csrf::validate();
    if (input('step') === 'cancel') {
        Auth::cancelPending();
        redirect('admin/login.php');
    }
    if (input('step') === '2fa') {
        // Password was right; still NOT signed in until this code is accepted.
        switch (Auth::completeTwoFactor(input('code'))) {
            case 'ok':
                redirect(safe_next($next));
            case 'locked':
                $error = 'Too many wrong codes. Please sign in again in 15 minutes.';
                break;
            case 'expired':
                $error = 'The sign-in took too long. Please enter your password again.';
                break;
            default:
                $error = 'That code is not valid. Each code works only once, so wait for a new one if you just used it.';
        }
    } else {
        $email  = input('email');
        $result = Auth::attempt($email, (string) ($_POST['password'] ?? ''), !empty($_POST['remember']));
        if ($result === 'ok') {
            redirect(safe_next($next));
        }
        if ($result === '2fa') {
            redirect('admin/login.php' . ($next !== '' ? '?next=' . rawurlencode($next) : ''));
        }
        $error = $result === 'locked' ? $lockedText() : 'Incorrect email or password.';
    }
}
$pending     = Auth::pendingUser() !== null;
$useRecovery = $pending && (input('recovery', '', 'get') === '1' || input('recovery') === '1');

$pageTitle = 'Sign in';
$noIndex   = true;
require APP_DIR . '/views/head.php';
?>
<div class="pointer-events-none fixed inset-0 -z-10 bg-[radial-gradient(ellipse_at_top,_#e0e7ff_0%,_transparent_55%)]"></div>
<main class="flex min-h-full items-center justify-center px-4 py-12">
    <div class="w-full max-w-sm">
        <div class="mb-8 text-center">
            <span class="mx-auto grid h-12 w-12 place-items-center rounded-2xl bg-brand-600 text-white shadow-lg shadow-brand-600/30">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
            </span>
            <h1 class="mt-5 text-2xl font-bold tracking-tight"><?= $pending ? 'Enter your code' : 'Welcome back' ?></h1>
            <p class="mt-1 text-sm text-slate-500"><?= $pending ? ($useRecovery ? 'Use one of the recovery codes you saved.' : 'Open your authenticator app for the 6-digit code.') : 'Sign in to ' . e(setting('site_name', 'Scheduler')) ?></p>
        </div>
        <div class="card p-6 shadow-xl shadow-slate-200/60 sm:p-8">
            <?= flash_html() ?>
            <?php if ($error): ?>
                <div class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700" role="alert"><?= e($error) ?></div>
            <?php endif; ?>
            <?php if ($pending): $nextQ = $next !== '' ? ['next' => $next] : []; ?>
            <form method="post" class="space-y-4">
                <?= Csrf::field() ?>
                <input type="hidden" name="step" value="2fa">
                <input type="hidden" name="next" value="<?= e($next) ?>">
                <?php if ($useRecovery): ?><input type="hidden" name="recovery" value="1"><?php endif; ?>
                <div>
                    <label class="field-label" for="code"><?= $useRecovery ? 'Recovery code' : '6-digit code' ?></label>
                    <input class="field text-center font-mono text-lg tracking-widest" id="code" name="code" autocomplete="<?= $useRecovery ? 'off' : 'one-time-code' ?>" <?= $useRecovery ? 'maxlength="14" placeholder="XXXXX-XXXXX" autocapitalize="characters" spellcheck="false"' : 'inputmode="numeric" maxlength="7"' ?> required autofocus>
                </div>
                <button class="btn btn-primary w-full py-3">Verify</button>
            </form>
            <div class="mt-5 flex items-center justify-between text-sm">
                <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/login.php', $nextQ + ($useRecovery ? [] : ['recovery' => '1']))) ?>"><?= $useRecovery ? 'Use the app instead' : 'Use a recovery code' ?></a>
                <form method="post"><?= Csrf::field() ?><input type="hidden" name="step" value="cancel"><button class="text-slate-500 hover:text-slate-800">Cancel</button></form>
            </div>
            <?php else: ?>
            <form method="post" class="space-y-4">
                <?= Csrf::field() ?>
                <input type="hidden" name="next" value="<?= e($next) ?>">
                <div>
                    <label class="field-label" for="email">Email</label>
                    <input class="field" id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="username" required autofocus>
                </div>
                <div>
                    <label class="field-label" for="password">Password</label>
                    <input class="field" id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <label class="flex min-h-[44px] items-center gap-3 text-sm text-slate-600"><input type="checkbox" name="remember" value="1" class="h-5 w-5" <?= !empty($_POST['remember']) ? 'checked' : '' ?>> Keep me signed in on this device for 30 days</label>
                <button class="btn btn-primary w-full py-3">Sign in</button>
            </form>
            <?php endif; ?>
        </div>
        <p class="mt-6 text-center text-xs text-slate-400"><a class="hover:text-slate-600" href="<?= e(url()) ?>">← Back to booking page</a></p>
    </div>
</main>
<?php require APP_DIR . '/views/install_prompt.php'; require APP_DIR . '/views/pwa_script.php'; ?>
</body>
</html>
