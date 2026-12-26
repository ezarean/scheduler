<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireAdmin();

$self = 'admin/users.php';
$me   = (int) Auth::id();

/** Would this change leave the site without an active Super Admin? */
function removes_last_admin(array $before, array $after): bool
{
    $wasActiveAdmin = $before['role'] === 'admin' && (int) $before['is_active'] === 1;
    $isActiveAdmin  = $after['role'] === 'admin' && (int) $after['is_active'] === 1;
    return $wasActiveAdmin && !$isActiveAdmin && UserService::activeAdminCount() <= 1;
}

$errors = [];
$form   = null;

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $id     = (int) input('id');
    $target = $id ? Database::fetch('SELECT * FROM users WHERE id = ?', [$id]) : null;
    if ($id && !$target) {
        abort(404, 'User not found.');
    }

    if ($action === 'save') {
        [$data, $errors] = UserService::validate($_POST, $id ?: null, true);
        if ($target && $id === $me && (int) $data['is_active'] === 0) {
            $errors['is_active'] = 'You cannot deactivate your own account.';
        }
        if ($target && !$errors && removes_last_admin($target, $data)) {
            $errors['role'] = 'At least one active Super Admin is required.';
        }
        $password = null;
        if (!$target) {
            if (input('password_mode') === 'manual') {
                $password = (string) ($_POST['password'] ?? '');
                if ($p = Auth::passwordProblem($password)) {
                    $errors['password'] = $p;
                }
            } else {
                $password = UserService::generatePassword();
            }
        }

        if (!$errors) {
            if ($target) {
                Database::update('users', $data, 'id = :id', ['id' => $id]);
                flash('success', "{$data['name']} updated.");
            } else {
                $data['password_hash'] = Auth::hash($password);
                $newId = Database::insert('users', $data);
                UserService::regenerateFeed($newId);
                $_SESSION['new_credentials'] = ['name' => $data['name'], 'email' => $data['email'], 'password' => $password, 'login' => url('admin/login.php')];
                flash('success', "{$data['name']} was added. Share the sign-in details below; they are shown only once.");
            }
            redirect($self);
        }
        $form = $data + ['id' => $id, 'password_mode' => input('password_mode', 'generate')];
    } elseif ($action === 'toggle' && $target) {
        $after = ['role' => $target['role'], 'is_active' => (int) $target['is_active'] === 1 ? 0 : 1];
        if ($id === $me) {
            flash('error', 'You cannot deactivate your own account.');
        } elseif (removes_last_admin($target, $after)) {
            flash('error', 'At least one active Super Admin is required.');
        } else {
            Database::update('users', ['is_active' => $after['is_active']], 'id = :id', ['id' => $id]);
            flash('success', $after['is_active'] ? "{$target['name']} can sign in again." : "{$target['name']} was deactivated. Their booking pages are offline; existing bookings are kept.");
        }
        redirect($self);
    } elseif ($action === 'reset_password' && $target) {
        $password = input('password_mode') === 'manual' ? (string) ($_POST['password'] ?? '') : UserService::generatePassword();
        if ($p = Auth::passwordProblem($password)) {
            flash('error', $p);
            redirect($self);
        }
        Database::update('users', ['password_hash' => Auth::hash($password)], 'id = :id', ['id' => $id]);
        if ($id === (int) Auth::id()) {
            Auth::refreshPasswordSignature($id);
        }
        Database::execute('DELETE FROM login_attempts WHERE email = ?', [$target['email']]);
        $_SESSION['new_credentials'] = ['name' => $target['name'], 'email' => $target['email'], 'password' => $password, 'login' => url('admin/login.php')];
        flash('success', "Password reset for {$target['name']}.");
        redirect($self);
    } elseif ($action === 'reset_2fa' && $target && $id !== $me) {   // own 2FA: Security page, with password + code
        TwoFactor::disable($id, true);
        flash('success', "2FA is off for {$target['name']}. They were told by email and can set it up again.");
        redirect($self);
    }
}

$view = input('action', '', 'get');
if ($form === null && $view === 'edit') {
    $form = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) input('id', '0', 'get')]);
    if (!$form) {
        flash('error', 'User not found.');
        redirect($self);
    }
} elseif ($form === null && $view === 'new') {
    $form = ['id' => 0, 'name' => '', 'email' => '', 'username' => '', 'job_title' => '', 'bio' => '', 'timezone' => '', 'role' => 'staff', 'is_active' => 1, 'password_mode' => 'generate'];
}

$active = 'users';

// =====================================================================
// FORM
// =====================================================================
if ($form !== null):
    $isEdit = !empty($form['id']);
    $err = static fn (string $k) => isset($errors[$k]) ? '<p class="mt-1.5 text-xs font-medium text-rose-600">' . e($errors[$k]) . '</p>' : '';
    $pageTitle = $isEdit ? 'Edit team member' : 'Add team member';
    $headerActions = '<a href="' . e(url($self)) . '" class="btn btn-secondary">Cancel</a>';
    require APP_DIR . '/views/admin_header.php';
?>
<form method="post" class="grid gap-6 lg:grid-cols-3">
    <?= Csrf::field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
    <section class="card p-6 lg:col-span-2">
        <div class="grid gap-5 sm:grid-cols-2">
            <div><label class="field-label" for="name">Name</label><input id="name" name="name" class="field" value="<?= e($form['name']) ?>" required data-username-source><?= $err('name') ?></div>
            <div><label class="field-label" for="email">Email (sign-in)</label><input id="email" name="email" type="email" class="field" value="<?= e($form['email']) ?>" required><?= $err('email') ?></div>
            <div><label class="field-label" for="username">Username</label><input id="username" name="username" class="field" value="<?= e($form['username']) ?>" pattern="[a-z0-9-]{3,60}" required data-username-target><p class="field-hint">Public page: <?= e(preg_replace('#^https?://#', '', rtrim(user_url('x'), 'x'))) ?>username</p><?= $err('username') ?></div>
            <div><label class="field-label" for="job_title">Job title</label><input id="job_title" name="job_title" class="field" value="<?= e((string) $form['job_title']) ?>" maxlength="120"></div>
            <div class="sm:col-span-2">
                <label class="field-label" for="timezone">Timezone</label>
                <select id="timezone" name="timezone" class="field"><option value="">Site default (<?= e(site_tz()->getName()) ?>)</option><?= timezone_select_options((string) $form['timezone']) ?></select>
                <?= $err('timezone') ?>
            </div>
            <div class="sm:col-span-2"><label class="field-label" for="bio">Bio</label><textarea id="bio" name="bio" rows="3" class="field" maxlength="2000"><?= e((string) $form['bio']) ?></textarea></div>
        </div>
    </section>
    <div class="space-y-6">
        <section class="card p-6">
            <h2 class="text-sm font-semibold">Role</h2>
            <div class="mt-3 grid gap-2">
                <?php foreach (['staff' => ['Host / staff', 'Manages only their own event types, hours and bookings.'], 'admin' => ['Super Admin', 'Full access: all users, bookings, branding and email settings.']] as $val => [$lbl, $hint]): ?>
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 transition has-[:checked]:border-brand-500 has-[:checked]:ring-4 has-[:checked]:ring-brand-100">
                    <input type="radio" name="role" value="<?= $val ?>" class="mt-0.5" <?= $form['role'] === $val ? 'checked' : '' ?>>
                    <span><span class="block text-sm font-medium"><?= $lbl ?></span><span class="text-xs text-slate-500"><?= $hint ?></span></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?= $err('role') ?>
            <label class="mt-4 flex items-center justify-between gap-3 text-sm font-medium">Active (can sign in)
                <span class="switch"><input type="checkbox" name="is_active" value="1" <?= (int) $form['is_active'] ? 'checked' : '' ?>><span></span></span>
            </label>
            <?= $err('is_active') ?>
        </section>
        <?php if (!$isEdit): ?>
        <section class="card p-6">
            <h2 class="text-sm font-semibold">Password</h2>
            <label class="mt-3 flex items-center gap-2 text-sm"><input type="radio" name="password_mode" value="generate" <?= ($form['password_mode'] ?? 'generate') !== 'manual' ? 'checked' : '' ?>> Generate a temporary password</label>
            <label class="mt-2 flex items-center gap-2 text-sm"><input type="radio" name="password_mode" value="manual" <?= ($form['password_mode'] ?? '') === 'manual' ? 'checked' : '' ?>> Set one now</label>
            <input name="password" type="text" class="field mt-3 font-mono" placeholder="At least 10 characters" autocomplete="off">
            <?= $err('password') ?>
            <p class="field-hint">You'll see the sign-in details once after saving. Ask them to change it in My profile.</p>
        </section>
        <?php endif; ?>
        <button class="btn btn-primary w-full py-3"><?= $isEdit ? 'Save changes' : 'Add team member' ?></button>
    </div>
</form>
<?php
    require APP_DIR . '/views/admin_footer.php';
    exit;
endif;

// =====================================================================
// LIST
// =====================================================================
$users = Database::fetchAll(
    "SELECT u.*,
            (SELECT COUNT(*) FROM event_types et WHERE et.user_id = u.id AND et.is_active = 1) AS events,
            (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status IN ('pending','confirmed') AND b.start_utc > UTC_TIMESTAMP()) AS upcoming
       FROM users u ORDER BY u.is_active DESC, u.role = 'admin' DESC, u.name"
);
$creds = $_SESSION['new_credentials'] ?? null;
unset($_SESSION['new_credentials']);

$pageTitle     = 'Team members';
$pageSubtitle  = 'Each member gets their own booking page, event types, hours and calendar feed.';
$headerActions = '<a class="btn btn-primary" href="' . e(url($self, ['action' => 'new'])) . '">+ Add team member</a>';
require APP_DIR . '/views/admin_header.php';
?>
<?php if ($creds): ?>
<div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-5">
    <p class="text-sm font-semibold text-amber-900">Sign-in details for <?= e($creds['name']) ?> (shown once)</p>
    <pre id="credsBox" class="mt-3 whitespace-pre-wrap rounded-xl bg-white p-4 font-mono text-xs text-slate-800 ring-1 ring-amber-200">Sign in: <?= e($creds['login']) ?>

Email:    <?= e($creds['email']) ?>

Password: <?= e($creds['password']) ?></pre>
    <button type="button" class="btn btn-secondary btn-sm mt-3" data-copy="#credsBox" data-copy-msg="Sign-in details copied">Copy details</button>
</div>
<?php endif; ?>

<div class="card overflow-visible">
    <div class="divide-y divide-slate-100">
        <?php foreach ($users as $u): ?>
        <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center <?= $u['is_active'] ? '' : 'opacity-60' ?>">
            <div class="flex min-w-0 flex-1 items-center gap-4">
                <?= avatar_html($u, 'h-11 w-11 text-sm') ?>
                <div class="min-w-0">
                    <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900">
                        <?= e($u['name']) ?>
                        <?php if ((int) $u['id'] === $me): ?><span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-500">You</span><?php endif; ?>
                        <span class="rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset <?= $u['role'] === 'admin' ? 'bg-brand-50 text-brand-700 ring-brand-600/20' : 'bg-slate-50 text-slate-600 ring-slate-500/20' ?>"><?= $u['role'] === 'admin' ? 'Super Admin' : 'Host' ?></span>
                        <?php if (TwoFactor::isEnabled($u)): ?><span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">2FA</span><?php endif; ?>
                        <?php if (!$u['is_active']): ?><?= status_badge('inactive') ?><?php endif; ?>
                    </p>
                    <p class="truncate text-xs text-slate-500"><?= e($u['email']) ?> · /u/<?= e((string) $u['username']) ?></p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-x-6 gap-y-1 text-xs text-slate-500">
                <span><strong class="text-slate-800"><?= (int) $u['events'] ?></strong> event types</span>
                <span><strong class="text-slate-800"><?= (int) $u['upcoming'] ?></strong> upcoming</span>
                <span><?= $u['last_login_at'] ? 'Last sign-in ' . e(in_tz($u['last_login_at'])->format('M j')) : 'Never signed in' ?></span>
            </div>
            <div class="flex flex-none items-center gap-2">
                <a class="btn btn-secondary btn-sm" href="<?= e(url($self, ['action' => 'edit', 'id' => $u['id']])) ?>">Edit</a>
                <div class="menu">
                    <button type="button" data-menu-trigger class="btn btn-ghost btn-sm" aria-label="More"><svg class="h-5 w-5" fill="currentColor" viewBox="0 0 20 20"><path d="M10 6a2 2 0 110-4 2 2 0 010 4zm0 6a2 2 0 110-4 2 2 0 010 4zm0 6a2 2 0 110-4 2 2 0 010 4z"/></svg></button>
                    <div class="menu-panel hidden">
                        <a class="menu-item" href="<?= e(url('admin/calendar.php', ['user' => $u['id']])) ?>">View calendar</a>
                        <a class="menu-item" href="<?= e(url('admin/availability.php', ['user' => $u['id']])) ?>">Edit their hours</a>
                        <a class="menu-item" href="<?= e(user_url((string) $u['username'])) ?>" target="_blank" rel="noopener">Public page</a>
                        <form method="post" data-confirm="Reset the password for <?= e($u['name']) ?>? A new temporary password will be shown once."><?= Csrf::field() ?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="menu-item">Reset password</button></form>
                        <?php if ((int) $u['id'] !== $me): ?>
                        <?php if (TwoFactor::isEnabled($u)): ?><form method="post" data-confirm="Turn off 2FA for <?= e($u['name']) ?>? Only do this if you are sure the request really comes from them."><?= Csrf::field() ?><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="menu-item">Turn off 2FA (lost phone)</button></form><?php endif; ?>
                        <form method="post" <?= $u['is_active'] ? 'data-confirm="Deactivate ' . e($u['name']) . '? They can no longer sign in and their booking pages go offline. Existing bookings are kept."' : '' ?>><?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="menu-item <?= $u['is_active'] ? 'danger' : '' ?>"><?= $u['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
