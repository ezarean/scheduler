<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$self = 'admin/profile.php';
$uid  = (int) Auth::id();
$me   = Database::fetch('SELECT * FROM users WHERE id = ?', [$uid]);

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $anchor = '';

    switch ($action) {
        case 'profile':
            $anchor = '#profile';
            [$data, $errors] = UserService::validate($_POST + ['email' => $me['email']], $uid);
            unset($data['email']);
            if ($errors) {
                foreach ($errors as $msg) {
                    flash('error', $msg);
                }
                with_old_input($_POST);
                break;
            }
            if (Uploads::present('avatar')) {
                try {
                    $path = Uploads::storeImage($_FILES['avatar'], 'avatars', 400, 400, true);
                    Uploads::delete($me['avatar_path']);
                    $data['avatar_path'] = $path;
                } catch (InvalidArgumentException $e) {
                    flash('error', 'Photo: ' . $e->getMessage());
                    break;
                }
            } elseif (!empty($_POST['remove_avatar'])) {
                Uploads::delete($me['avatar_path']);
                $data['avatar_path'] = null;
            }
            Database::update('users', $data, 'id = :id', ['id' => $uid]);
            flash('success', 'Profile saved.');
            break;

        case 'email':
            $anchor = '#account';
            $email = valid_email(input('email'));
            if ($email === null) {
                flash('error', 'Enter a valid email.');
            } elseif (Database::value('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $uid])) {
                flash('error', 'Another account already uses this email.');
            } elseif ($problem = Auth::confirmPassword($uid, (string) ($_POST['current_password'] ?? ''))) {
                flash('error', $problem);
            } else {
                Database::update('users', ['email' => $email], 'id = :id', ['id' => $uid]);
                flash('success', 'Sign-in email updated.');
            }
            break;

        case 'password':
            $anchor = '#account';
            $new = (string) ($_POST['new_password'] ?? '');
            if (!hash_equals($new, (string) ($_POST['new_password_confirm'] ?? ''))) {
                flash('error', 'New passwords do not match.');
                break;
            }
            $problem = Auth::changePassword($uid, (string) ($_POST['current_password'] ?? ''), $new);
            flash($problem ? 'error' : 'success', $problem ?? 'Password changed.');
            break;

        case 'feed':
            $anchor = '#feed';
            UserService::regenerateFeed($uid);
            flash('success', 'New personal feed URL created. Any old URL has stopped working.');
            break;
    }
    redirect($self . $anchor);
}

$feedUrl = UserService::feedUrl($me);
$pageTitle    = 'My profile';
$pageSubtitle = 'How clients see you, plus your sign-in details and personal calendar feed.';
$active       = 'profile';
$headerActions = $me['username'] ? '<a class="btn btn-secondary" target="_blank" rel="noopener" href="' . e(user_url($me['username'])) . '">View my public page ↗</a>' : '';
require APP_DIR . '/views/admin_header.php';
?>
<div class="grid gap-8 xl:grid-cols-3">
    <form method="post" enctype="multipart/form-data" id="profile" class="card scroll-mt-8 xl:col-span-2">
        <?= Csrf::field() ?><input type="hidden" name="action" value="profile">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= Uploads::MAX_BYTES ?>">
        <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Public profile</h2></div>
        <div class="grid gap-5 p-6 sm:grid-cols-2">
            <div class="flex items-center gap-5 sm:col-span-2">
                <div data-avatar-preview><?= avatar_html($me, 'h-20 w-20 text-2xl') ?></div>
                <div class="space-y-2">
                    <label class="btn btn-secondary btn-sm cursor-pointer">
                        <input type="file" name="avatar" accept="image/png,image/jpeg,image/webp,image/gif" class="sr-only" data-image-input="[data-avatar-preview]">
                        Upload photo
                    </label>
                    <?php if ($me['avatar_path']): ?>
                    <label class="flex items-center gap-2 text-xs text-slate-500"><input type="checkbox" name="remove_avatar" value="1"> Remove photo</label>
                    <?php endif; ?>
                    <p class="text-xs text-slate-500">PNG, JPG, WebP or GIF · max 2 MB · cropped to a square</p>
                </div>
            </div>
            <div><label class="field-label" for="name">Display name</label><input id="name" name="name" class="field" value="<?= e(old('name', $me['name'])) ?>" maxlength="100" required></div>
            <div><label class="field-label" for="job_title">Job title</label><input id="job_title" name="job_title" class="field" value="<?= e(old('job_title', (string) $me['job_title'])) ?>" maxlength="120" placeholder="e.g. Senior Consultant"></div>
            <div class="sm:col-span-2">
                <label class="field-label" for="username">Username</label>
                <div class="flex overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm focus-within:border-brand-500 focus-within:ring-4 focus-within:ring-brand-100">
                    <span class="hidden select-none items-center border-r border-slate-200 bg-slate-50 px-3 text-sm text-slate-500 sm:flex"><?= e(preg_replace('#^https?://#', '', rtrim(user_url('x'), 'x'))) ?></span>
                    <input id="username" name="username" class="min-w-0 flex-1 border-0 px-3 py-2.5 text-sm focus:outline-none" value="<?= e(old('username', (string) $me['username'])) ?>" maxlength="60" pattern="[a-z0-9-]{3,60}" required>
                </div>
                <p class="field-hint">Your personal booking page that lists only your meeting types.</p>
            </div>
            <div class="sm:col-span-2"><label class="field-label" for="bio">Bio</label><textarea id="bio" name="bio" rows="4" maxlength="2000" class="field" placeholder="A short introduction shown on your public page."><?= e(old('bio', (string) $me['bio'])) ?></textarea></div>
            <div class="sm:col-span-2">
                <label class="field-label" for="timezone">Your timezone</label>
                <select id="timezone" name="timezone" class="field">
                    <option value="">Use the site default (<?= e(site_tz()->getName()) ?>)</option>
                    <?= timezone_select_options((string) $me['timezone']) ?>
                </select>
                <p class="field-hint">Your weekly hours, overrides and admin views use this timezone. Daylight saving is automatic.</p>
            </div>
        </div>
        <div class="flex justify-end border-t border-slate-100 px-6 py-4"><button class="btn btn-primary">Save profile</button></div>
    </form>

    <div class="space-y-8">
        <section id="feed" class="card scroll-mt-8">
            <div class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold">My calendar feed</h2>
                <p class="mt-0.5 text-xs text-slate-500">Your pending and confirmed bookings in Apple, Google or Outlook calendar.</p>
            </div>
            <div class="p-6">
                <?php if ($feedUrl): ?>
                <div class="flex gap-2">
                    <input id="feedUrl" readonly value="<?= e($feedUrl) ?>" class="field min-w-0 flex-1 bg-slate-50 font-mono text-[11px]" onclick="this.select()">
                    <button type="button" class="btn btn-secondary btn-sm" data-copy="#feedUrl" data-copy-msg="Feed URL copied">Copy</button>
                </div>
                <p class="mt-2 text-xs text-amber-700">Private: anyone with this link can see your bookings.</p>
                <div class="mt-4"><?php require APP_DIR . '/views/feed_buttons.php'; ?></div>
                <p class="mt-3 text-xs text-slate-500">Google and Outlook refresh subscribed feeds only every few hours, sometimes once a day. For instant updates, connect your account in <a class="font-semibold text-brand-600 hover:underline" href="<?= e(url('admin/calendars.php')) ?>">Connected calendars</a>.</p>
                <?php else: ?>
                <p class="text-sm text-slate-500">No feed yet.</p>
                <?php endif; ?>
                <form method="post" class="mt-5" <?= $feedUrl ? 'data-confirm="Create a new feed URL? The current one stops working immediately."' : '' ?>>
                    <?= Csrf::field() ?><input type="hidden" name="action" value="feed">
                    <button class="btn <?= $feedUrl ? 'btn-danger' : 'btn-primary' ?> btn-sm"><?= $feedUrl ? 'Regenerate URL' : 'Create my feed URL' ?></button>
                </form>
            </div>
        </section>

        <section id="account" class="card scroll-mt-8">
            <div class="border-b border-slate-100 px-6 py-4"><h2 class="text-base font-semibold">Sign-in</h2></div>
            <form method="post" class="space-y-4 p-6">
                <?= Csrf::field() ?><input type="hidden" name="action" value="email">
                <div><label class="field-label" for="email">Email</label><input id="email" name="email" type="email" class="field" value="<?= e($me['email']) ?>" required></div>
                <div><label class="field-label" for="cp1">Current password</label><input id="cp1" name="current_password" type="password" class="field" autocomplete="current-password" required></div>
                <button class="btn btn-secondary w-full">Update email</button>
            </form>
            <form method="post" class="space-y-4 border-t border-slate-100 p-6">
                <?= Csrf::field() ?><input type="hidden" name="action" value="password">
                <div><label class="field-label" for="cp2">Current password</label><input id="cp2" name="current_password" type="password" class="field" autocomplete="current-password" required></div>
                <div><label class="field-label" for="np">New password</label><input id="np" name="new_password" type="password" minlength="10" maxlength="72" class="field" autocomplete="new-password" required></div>
                <div><label class="field-label" for="np2">Confirm new password</label><input id="np2" name="new_password_confirm" type="password" class="field" autocomplete="new-password" required></div>
                <button class="btn btn-primary w-full">Change password</button>
            </form>
            <div class="flex items-center justify-between gap-3 border-t border-slate-100 p-6 text-sm"><span>Two-factor authentication: <strong><?= TwoFactor::isEnabled($me) ? 'on' : 'off' ?></strong></span><a class="btn btn-secondary btn-sm" href="<?= e(url('admin/security.php')) ?>"><?= TwoFactor::isEnabled($me) ? 'Manage' : 'Set up 2FA' ?></a></div>
        </section>
    </div>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
