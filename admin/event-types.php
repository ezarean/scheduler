<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
Auth::requireLogin();

$userId  = (int) Auth::id();
$isAdmin = Auth::isAdmin();
$self   = 'admin/event-types.php';

$defaults = [
    'title' => '', 'slug' => '', 'description' => '', 'location' => '', 'color' => '#4F46E5',
    'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
    'slot_interval_minutes' => '', 'min_notice_minutes' => 240, 'max_days_ahead' => 60,
    'requires_confirmation' => 0, 'auto_meet' => 0, 'is_active' => 1, 'sort_order' => 0,
    'availability_mode' => 'default', 'questions' => '[]',
];

/** Validate the form; returns [data, errors]. */
function event_form_data(array $in, ?int $id): array
{
    $e = [];
    $d = [];
    $d['title'] = clean_line((string) ($in['title'] ?? ''), 150);
    if (mb_strlen($d['title']) < 2) $e['title'] = 'Enter a title.';

    $d['slug'] = strtolower(trim((string) ($in['slug'] ?? '')));
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?$/', $d['slug'])) {
        $e['slug'] = 'Use lowercase letters, numbers and hyphens (e.g. 30min or intro-call).';
    } elseif (Database::value('SELECT id FROM event_types WHERE slug = ? AND id <> ?', [$d['slug'], $id ?? 0])) {
        $e['slug'] = 'This link is already used by another event type.';
    }

    $d['description'] = trim(mb_substr(str_replace("\r\n", "\n", (string) ($in['description'] ?? '')), 0, 5000));
    $d['location']    = clean_line((string) ($in['location'] ?? ''), 255);
    $d['color']       = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($in['color'] ?? '')) ? strtoupper($in['color']) : '#4F46E5';

    $int = static function (string $key, int $min, int $max, string $msg) use ($in, &$e): int {
        $v = filter_var($in[$key] ?? null, FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) { $e[$key] = $msg; return $min; }
        return $v;
    };
    $d['duration_minutes']      = $int('duration_minutes', 5, 720, 'Duration must be 5–720 minutes.');
    $d['buffer_before_minutes'] = $int('buffer_before_minutes', 0, 240, '0–240 minutes.');
    $d['buffer_after_minutes']  = $int('buffer_after_minutes', 0, 240, '0–240 minutes.');
    $d['max_days_ahead']        = $int('max_days_ahead', 1, 730, '1–730 days.');
    $d['sort_order']            = $int('sort_order', -999, 999, 'Number between -999 and 999.');

    $interval = trim((string) ($in['slot_interval_minutes'] ?? ''));
    if ($interval === '') {
        $d['slot_interval_minutes'] = null;
    } else {
        $d['slot_interval_minutes'] = $int('slot_interval_minutes', 5, 720, '5–720 minutes, or leave empty.');
    }

    $unit = ['minutes' => 1, 'hours' => 60, 'days' => 1440][$in['min_notice_unit'] ?? 'hours'] ?? 60;
    $amount = filter_var($in['min_notice_amount'] ?? 0, FILTER_VALIDATE_FLOAT);
    if ($amount === false || $amount < 0 || $amount * $unit > 525600) {
        $e['min_notice_minutes'] = 'Enter a valid notice period.';
        $amount = 0;
    }
    $d['min_notice_minutes']    = (int) round($amount * $unit);
    $d['requires_confirmation'] = !empty($in['requires_confirmation']) ? 1 : 0;
    $d['auto_meet']             = in_array((int) ($in['auto_meet'] ?? 0), [1, 2], true) ? (int) $in['auto_meet'] : 0;
    $d['is_active']             = !empty($in['is_active']) ? 1 : 0;
    $d['availability_mode']     = ($in['availability_mode'] ?? '') === 'custom' ? 'custom' : 'default';

    // Intake questions (JSON from the builder)
    $raw = json_decode((string) ($in['questions_json'] ?? '[]'), true);
    $questions = [];
    $ids = [];
    foreach (is_array($raw) ? array_slice($raw, 0, 10) : [] as $q) {
        if (!is_array($q)) continue;
        $label = clean_line((string) ($q['label'] ?? ''), 200);
        $type  = in_array($q['type'] ?? '', ['text', 'textarea', 'select'], true) ? $q['type'] : 'text';
        if ($label === '') {
            $e['questions'] = 'Every question needs a label.';
            continue;
        }
        $opts = [];
        foreach (array_slice((array) ($q['options'] ?? []), 0, 20) as $o) {
            $o = clean_line((string) $o, 100);
            if ($o !== '' && !in_array($o, $opts, true)) $opts[] = $o;
        }
        if ($type === 'select' && count($opts) < 2) {
            $e['questions'] = "Dropdown \"{$label}\" needs at least two options (one per line).";
        }
        $id = preg_match('/^q[a-z0-9]{1,15}$/', (string) ($q['id'] ?? '')) && !isset($ids[$q['id']]) ? $q['id'] : 'q' . bin2hex(random_bytes(4));
        $ids[$id] = true;
        $questions[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => !empty($q['required']), 'options' => $type === 'select' ? $opts : []];
    }
    $d['questions'] = $questions ? json_encode($questions, JSON_UNESCAPED_UNICODE) : null;

    return [$d, $e];
}

// ---------------------------------------------------------------------
// POST actions
// ---------------------------------------------------------------------
$errors = [];
$form   = null;

if (is_post()) {
    Csrf::validate();
    $action = input('action');
    $id     = (int) input('id');
    $existing = null;
    if ($id) {
        $existing = Database::fetch('SELECT * FROM event_types WHERE id = ?', [$id]);
        if (!$existing) {
            abort(404, 'Event type not found.');
        }
        Auth::authorizeOwner((int) $existing['user_id']);   // staff: own records only
    }

    if ($action === 'save') {
        [$data, $errors] = event_form_data($_POST, $id ?: null);

        // Owner: Super Admins may assign any team member; staff always own it.
        $ownerId = $existing ? (int) $existing['user_id'] : $userId;
        if ($isAdmin && isset(team_users()[(int) input('user_id')])) {
            $ownerId = (int) input('user_id');
        }
        $data['user_id'] = $ownerId;

        [$ruleRows, $ruleErrors] = parse_weekly_rules($_POST['ev_rules'] ?? []);
        if ($data['availability_mode'] === 'custom') {
            if ($ruleErrors) {
                $errors['schedule'] = implode(' ', $ruleErrors);
            } elseif (!$ruleRows) {
                $errors['schedule'] = 'Add at least one time block, or choose "Use default hours".';
            }
        }

        if (!$errors) {
            $savedId = Database::transaction(function () use ($id, $data, $ruleRows): int {
                if ($id) {
                    Database::update('event_types', $data, 'id = :id', ['id' => $id]);
                } else {
                    $id = Database::insert('event_types', $data);
                }
                if ($data['availability_mode'] === 'custom') {
                    Database::execute('DELETE FROM event_availability_rules WHERE event_type_id = ?', [$id]);
                    foreach ($ruleRows as [$dow, $st, $en]) {
                        Database::insert('event_availability_rules', ['event_type_id' => $id, 'day_of_week' => $dow, 'start_time' => $st, 'end_time' => $en]);
                    }
                }
                return $id;
            });
            flash('success', $id ? 'Event type updated.' : 'Event type created. Copy the link and share it!');
            redirect($self);
        }
        $form = $data + ['id' => $id, '_rules' => $ruleRows];
    } elseif ($action === 'quick' && $existing) {
        // Quick controls from the calendar slide-over: buffers + minimum notice.
        $clamp = static fn (string $k, int $max): int => max(0, min($max, (int) input($k)));
        Database::update('event_types', [
            'buffer_before_minutes' => $clamp('buffer_before', 240),
            'buffer_after_minutes'  => $clamp('buffer_after', 240),
            'min_notice_minutes'    => $clamp('min_notice', 60 * 24 * 30),
        ], 'id = :id', ['id' => $id]);
        flash('success', "“{$existing['title']}” updated: buffers and notice apply to new bookings right away.");
        $back = (string) input('return');
        redirect(is_internal_url($back) ? $back : $self);
    } elseif ($action === 'toggle' && $existing) {
        Database::execute('UPDATE event_types SET is_active = 1 - is_active WHERE id = ?', [$id]);
        flash('success', 'Visibility updated.');
        redirect($self);
    } elseif ($action === 'duplicate' && $existing) {
        $src = $existing;
        unset($src['id'], $src['created_at'], $src['updated_at']);
        $base = substr($src['slug'], 0, 70) . '-copy';
        $slug = $base;
        for ($n = 2; Database::value('SELECT id FROM event_types WHERE slug = ?', [$slug]); $n++) {
            $slug = $base . '-' . $n;
        }
        $src['slug']      = substr($slug, 0, 80);
        $src['title']     = mb_substr($src['title'] . ' (copy)', 0, 150);
        $src['is_active'] = 0;
        Database::transaction(function () use ($src, $id): void {
            $newId = Database::insert('event_types', $src);
            Database::execute(
                'INSERT INTO event_availability_rules (event_type_id, day_of_week, start_time, end_time)
                 SELECT ?, day_of_week, start_time, end_time FROM event_availability_rules WHERE event_type_id = ?',
                [$newId, $id]
            );
        });
        flash('success', 'Duplicated as an inactive copy.');
        redirect($self);
    } elseif ($action === 'delete' && $existing) {
        Database::execute('DELETE FROM event_types WHERE id = ?', [$id]);
        flash('success', 'Event type deleted. Existing bookings were kept.');
        redirect($self);
    }
}

// ---------------------------------------------------------------------
// Which view?
// ---------------------------------------------------------------------
$viewAction = input('action', '', 'get');
if ($form === null && $viewAction === 'edit') {
    $row = Database::fetch('SELECT * FROM event_types WHERE id = ?', [(int) input('id', '0', 'get')]);
    if (!$row) {
        flash('error', 'Event type not found.');
        redirect($self);
    }
    Auth::authorizeOwner((int) $row['user_id']);
    $form = $row;
} elseif ($form === null && $viewAction === 'new') {
    $form = $defaults + ['id' => 0, 'user_id' => $isAdmin && ($u = scope_user_id(false)) ? $u : $userId];
}

$active = 'event-types';

// =====================================================================
// FORM VIEW
// =====================================================================
if ($form !== null):
    $isEdit = !empty($form['id']);
    $notice = (int) $form['min_notice_minutes'];
    [$noticeAmount, $noticeUnit] = $notice % 1440 === 0 && $notice > 0 ? [$notice / 1440, 'days']
        : ($notice % 60 === 0 ? [$notice / 60, 'hours'] : [$notice, 'minutes']);
    $err = static fn (string $k) => isset($errors[$k]) ? '<p class="mt-1.5 text-xs font-medium text-rose-600">' . e($errors[$k]) . '</p>' : '';
    $cls = static fn (string $k) => 'field' . (isset($errors[$k]) ? ' is-invalid' : '');
    $pageTitle = $isEdit ? 'Edit event type' : 'New event type';
    $headerActions = '<a href="' . e(url($self)) . '" class="btn btn-secondary">Cancel</a>';
    require APP_DIR . '/views/admin_header.php';
    $swatches = ['#4F46E5', '#0EA5E9', '#10B981', '#F59E0B', '#EF4444', '#EC4899', '#8B5CF6', '#14B8A6', '#64748B'];
?>
<?php if ($errors): ?><div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">Please fix the highlighted fields.</div><?php endif; ?>
<form method="post" class="grid gap-6 lg:grid-cols-3">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">

    <div class="space-y-6 lg:col-span-2">
        <section class="card p-6">
            <h2 class="text-base font-semibold">Details</h2>
            <div class="mt-5 grid gap-5">
                <div>
                    <label class="field-label" for="title">Title</label>
                    <input id="title" name="title" class="<?= $cls('title') ?>" value="<?= e($form['title']) ?>" maxlength="150" placeholder="30 Minute Consultation" data-slug-source required>
                    <?= $err('title') ?>
                </div>
                <div>
                    <label class="field-label" for="slug">Booking link</label>
                    <div class="flex overflow-hidden rounded-xl border <?= isset($errors['slug']) ? 'border-rose-300' : 'border-slate-200' ?> bg-white shadow-sm focus-within:border-brand-500 focus-within:ring-4 focus-within:ring-brand-100">
                        <span class="hidden select-none items-center border-r border-slate-200 bg-slate-50 px-3 text-sm text-slate-500 sm:flex"><?= e(rtrim(preg_replace('#^https?://#', '', booking_url('x')), 'x')) ?></span>
                        <input id="slug" name="slug" class="min-w-0 flex-1 border-0 px-3 py-2.5 text-sm focus:outline-none focus:ring-0" value="<?= e($form['slug']) ?>" maxlength="80" placeholder="30min" data-slug-target required>
                    </div>
                    <?= $err('slug') ?>
                </div>
                <div>
                    <label class="field-label" for="description">Description <span class="font-normal text-slate-400">(shown on the booking page)</span></label>
                    <textarea id="description" name="description" rows="4" class="field" maxlength="5000"><?= e($form['description']) ?></textarea>
                </div>
                <div>
                    <label class="field-label" for="location">Location or meeting link</label>
                    <input id="location" name="location" class="field" value="<?= e($form['location']) ?>" maxlength="255" placeholder="Zoom: https://zoom.us/j/… · Phone call · 123 Main St">
                    <p class="field-hint">Included in confirmation emails and calendar invites.</p>
                </div>
                <div>
                    <span class="field-label">Color</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <?php foreach ($swatches as $sw): ?>
                            <button type="button" data-swatch="<?= $sw ?>" data-swatch-target="#color" class="h-8 w-8 rounded-full ring-slate-900 ring-offset-2 transition hover:scale-110" style="background: <?= $sw ?>" aria-label="Color <?= $sw ?>"></button>
                        <?php endforeach; ?>
                        <input type="color" id="color" name="color" value="<?= e($form['color']) ?>" data-color-input class="h-8 w-12 cursor-pointer rounded-lg border border-slate-200 bg-white p-0.5">
                    </div>
                </div>
            </div>
        </section>

        <section class="card p-6">
            <h2 class="text-base font-semibold">Timing</h2>
            <div class="mt-5 grid gap-5 sm:grid-cols-2">
                <div>
                    <label class="field-label" for="duration_minutes">Duration (minutes)</label>
                    <input id="duration_minutes" name="duration_minutes" type="number" min="5" max="720" step="5" class="<?= $cls('duration_minutes') ?>" value="<?= e($form['duration_minutes']) ?>" list="durations" required>
                    <datalist id="durations"><option value="15"><option value="30"><option value="45"><option value="60"><option value="90"><option value="120"></datalist>
                    <?= $err('duration_minutes') ?>
                </div>
                <div>
                    <label class="field-label" for="slot_interval_minutes">Start times every (minutes)</label>
                    <input id="slot_interval_minutes" name="slot_interval_minutes" type="number" min="5" max="720" step="5" class="<?= $cls('slot_interval_minutes') ?>" value="<?= e($form['slot_interval_minutes'] ?? '') ?>" placeholder="Same as duration">
                    <p class="field-hint">E.g. 15 offers 9:00, 9:15, 9:30… Leave empty to use the duration.</p>
                    <?= $err('slot_interval_minutes') ?>
                </div>
                <div>
                    <label class="field-label" for="buffer_before_minutes">Buffer before (minutes)</label>
                    <input id="buffer_before_minutes" name="buffer_before_minutes" type="number" min="0" max="240" step="5" class="<?= $cls('buffer_before_minutes') ?>" value="<?= e($form['buffer_before_minutes']) ?>">
                    <?= $err('buffer_before_minutes') ?>
                </div>
                <div>
                    <label class="field-label" for="buffer_after_minutes">Buffer after (minutes)</label>
                    <input id="buffer_after_minutes" name="buffer_after_minutes" type="number" min="0" max="240" step="5" class="<?= $cls('buffer_after_minutes') ?>" value="<?= e($form['buffer_after_minutes']) ?>">
                    <p class="field-hint">Keeps free time around meetings.</p>
                    <?= $err('buffer_after_minutes') ?>
                </div>
                <div>
                    <label class="field-label" for="min_notice_amount">Minimum notice</label>
                    <div class="flex gap-2">
                        <input id="min_notice_amount" name="min_notice_amount" type="number" min="0" step="any" class="<?= $cls('min_notice_minutes') ?>" value="<?= e((string) $noticeAmount) ?>">
                        <select name="min_notice_unit" class="field w-32">
                            <?php foreach (['minutes', 'hours', 'days'] as $u): ?><option value="<?= $u ?>" <?= $u === $noticeUnit ? 'selected' : '' ?>><?= ucfirst($u) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <p class="field-hint">Clients can't book sooner than this.</p>
                    <?= $err('min_notice_minutes') ?>
                </div>
                <div>
                    <label class="field-label" for="max_days_ahead">Bookable up to (days ahead)</label>
                    <input id="max_days_ahead" name="max_days_ahead" type="number" min="1" max="730" class="<?= $cls('max_days_ahead') ?>" value="<?= e($form['max_days_ahead']) ?>">
                    <?= $err('max_days_ahead') ?>
                </div>
            </div>
        </section>

        <section class="card p-6 scroll-mt-8" id="schedule">
            <h2 class="text-base font-semibold">Availability</h2>
            <p class="mt-1 text-xs text-slate-500">Vacations, busy windows and bookings of <em>all</em> event types always block time.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <?php foreach (['default' => ['Use default hours', 'Follows the weekly hours in Availability.'], 'custom' => ['Custom hours for this event', 'E.g. quick calls only on Mon–Wed mornings.']] as $val => [$lbl, $hint]): ?>
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3.5 transition has-[:checked]:border-brand-500 has-[:checked]:ring-4 has-[:checked]:ring-brand-100">
                    <input type="radio" name="availability_mode" value="<?= $val ?>" class="mt-0.5" <?= ($form['availability_mode'] ?? 'default') === $val ? 'checked' : '' ?>>
                    <span><span class="block text-sm font-medium"><?= $lbl ?></span><span class="text-xs text-slate-500"><?= $hint ?></span></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?= $err('schedule') ?>
            <div data-custom-schedule class="mt-5 overflow-hidden rounded-xl border border-slate-200">
                <?php
                if (isset($form['_rules'])) {
                    $wbRules = weekly_rules_for_form(array_map(static fn ($r) => ['day_of_week' => $r[0], 'start_time' => $r[1], 'end_time' => $r[2]], $form['_rules']));
                } elseif (!empty($form['id'])) {
                    $wbRules = weekly_rules_for_form(Database::fetchAll('SELECT day_of_week, start_time, end_time FROM event_availability_rules WHERE event_type_id = ? ORDER BY start_time', [(int) $form['id']]));
                } else {
                    $wbRules = [];
                }
                if (!$wbRules) {
                    // Start from the owner's default hours as a template.
                    $wbRules = weekly_rules_for_form(Database::fetchAll('SELECT day_of_week, start_time, end_time FROM availability_rules WHERE user_id = ? ORDER BY start_time', [(int) ($form['user_id'] ?? $userId)]));
                }
                $wbPrefix = 'ev_rules';
                require APP_DIR . '/views/weekly_builder.php';
                ?>
            </div>
        </section>

        <section class="card p-6" data-questions>
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold">Intake questions</h2>
                    <p class="mt-1 text-xs text-slate-500">Extra questions on the booking form. Answers appear in emails, the booking details and the CSV export.</p>
                </div>
                <button type="button" data-q-add class="btn btn-secondary btn-sm flex-none">+ Add question</button>
            </div>
            <input type="hidden" name="questions_json" value="<?= e((string) ($form['questions'] ?? '[]') ?: '[]') ?>">
            <p data-q-empty class="mt-4 rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-500">No extra questions. Name, email, phone and notes are always asked.</p>
            <div data-q-list class="mt-4 space-y-3"></div>
            <?= $err('questions') ?>
            <template data-q-template>
                <div data-q class="rounded-xl border border-slate-200 bg-slate-50/50 p-4">
                    <div class="flex flex-col gap-3 sm:flex-row">
                        <input data-q-label class="field flex-1" placeholder="Question, e.g. What would you like to discuss?" maxlength="200">
                        <select data-q-type class="field sm:w-40">
                            <option value="text">Short text</option>
                            <option value="textarea">Paragraph</option>
                            <option value="select">Dropdown</option>
                        </select>
                    </div>
                    <div data-q-options-wrap class="mt-3 hidden">
                        <textarea data-q-options rows="3" class="field" placeholder="One option per line"></textarea>
                    </div>
                    <div class="mt-3 flex items-center justify-between">
                        <label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" data-q-required> Required</label>
                        <div class="flex gap-1">
                            <button type="button" data-q-up class="btn btn-ghost btn-sm" aria-label="Move up">↑</button>
                            <button type="button" data-q-down class="btn btn-ghost btn-sm" aria-label="Move down">↓</button>
                            <button type="button" data-q-remove class="btn btn-ghost btn-sm text-rose-600">Remove</button>
                        </div>
                    </div>
                </div>
            </template>
        </section>
    </div>

    <div class="space-y-6">
        <?php if ($isAdmin && count(team_users()) > 1): ?>
        <section class="card p-5">
            <label class="field-label" for="user_id">Host</label>
            <select id="user_id" name="user_id" class="field">
                <?php foreach (team_users() as $tid => $tu): ?><option value="<?= $tid ?>" <?= (int) ($form['user_id'] ?? $userId) === $tid ? 'selected' : '' ?>><?= e($tu['name']) ?><?= $tu['is_active'] ? '' : ' (inactive)' ?></option><?php endforeach; ?>
            </select>
            <p class="field-hint">Whose calendar this event books into.</p>
        </section>
        <?php endif; ?>
        <section class="card divide-y divide-slate-100">
            <label class="flex items-start justify-between gap-4 p-5">
                <span><span class="block text-sm font-semibold">Active</span><span class="text-xs text-slate-500">Visible on your booking page.</span></span>
                <span class="switch"><input type="checkbox" name="is_active" value="1" <?= $form['is_active'] ? 'checked' : '' ?>><span></span></span>
            </label>
            <label class="flex items-start justify-between gap-4 p-5">
                <span><span class="block text-sm font-semibold">Require confirmation</span><span class="text-xs text-slate-500">New bookings stay "pending" until you approve them.</span></span>
                <span class="switch"><input type="checkbox" name="requires_confirmation" value="1" <?= $form['requires_confirmation'] ? 'checked' : '' ?>><span></span></span>
            </label>
            <div class="p-5">
                <label class="field-label" for="auto_meet">Video meeting link</label>
                <select id="auto_meet" name="auto_meet" class="field">
                    <?php foreach ([0 => 'None', 1 => 'Google Meet', 2 => 'Microsoft Teams'] as $k => $t): ?><option value="<?= $k ?>" <?= (int) $form['auto_meet'] === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
                </select>
                <p class="field-hint">Each confirmed booking gets its own link, shown as the location and in the emails.</p>
                <?php $calLink = '<a class="font-semibold underline" href="' . e(url('admin/calendars.php')) . '">Connected calendars</a>';
                foreach ([1 => 'Google', 2 => 'Microsoft 365'] as $k => $t): $problem = CalendarAccounts::meetingProblem((int) ($form['user_id'] ?? $userId), $k); if ($problem === '') continue; ?>
                <p class="mt-2 text-xs <?= (int) $form['auto_meet'] === $k ? 'text-amber-700' : 'text-slate-500' ?>"><?= $problem === 'plan'
                    ? 'Teams: the connected Microsoft account can\'t create Teams meetings. That needs a work or school account with Teams.'
                    : meeting_label($k) . ' needs a connected ' . $t . ' account that receives bookings: ' . $calLink . '.' ?></p>
                <?php endforeach; ?>
            </div>
            <div class="p-5">
                <label class="field-label" for="sort_order">Sort order</label>
                <input id="sort_order" name="sort_order" type="number" min="-999" max="999" class="<?= $cls('sort_order') ?>" value="<?= e($form['sort_order']) ?>">
                <p class="field-hint">Lower numbers appear first.</p>
            </div>
        </section>
        <div class="flex gap-3 lg:flex-col">
            <button class="btn btn-primary flex-1 py-3"><?= $isEdit ? 'Save changes' : 'Create event type' ?></button>
            <a href="<?= e(url($self)) ?>" class="btn btn-secondary flex-1 py-3">Cancel</a>
        </div>
    </div>
</form>
<?php
    require APP_DIR . '/views/admin_footer.php';
    exit;
endif;

// =====================================================================
// LIST VIEW
// =====================================================================
$scope  = scope_user_id(true);
$events = Database::fetchAll(
    "SELECT et.*, u.name AS owner_name, u.avatar_path, u.is_active AS owner_active,
            (SELECT COUNT(*) FROM bookings b WHERE b.event_type_id = et.id AND b.status IN ('pending','confirmed') AND b.start_utc > UTC_TIMESTAMP()) AS upcoming
       FROM event_types et JOIN users u ON u.id = et.user_id" . ($scope ? ' WHERE et.user_id = ?' : '') . '
      ORDER BY u.name, et.sort_order, et.title',
    $scope ? [$scope] : []
);
$pageTitle     = 'Event types';
$pageSubtitle  = 'The kinds of meetings people can book with you.';
$headerActions = user_filter_html($scope) . '<a class="btn btn-primary" href="' . e(url($self, array_filter(['action' => 'new', 'user' => $scope]))) . '">+ New event type</a>';
require APP_DIR . '/views/admin_header.php';
?>
<?php if (!$events): ?>
    <div class="card flex flex-col items-center px-6 py-16 text-center">
        <span class="grid h-14 w-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
            <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
        </span>
        <h2 class="mt-4 text-base font-semibold">Create your first event type</h2>
        <p class="mt-1 max-w-sm text-sm text-slate-500">For example a "15 minute intro call" or a "60 minute consultation".</p>
        <a class="btn btn-primary mt-6" href="<?= e(url($self, ['action' => 'new'])) ?>">+ New event type</a>
    </div>
<?php else: ?>
<div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
    <?php foreach ($events as $ev): ?>
    <article class="card relative flex flex-col overflow-hidden <?= $ev['is_active'] ? '' : 'opacity-75' ?>">
        <span class="absolute inset-x-0 top-0 h-1.5" style="background: <?= e($ev['color']) ?>"></span>
        <div class="flex-1 p-5 pt-6">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="truncate text-base font-semibold"><?= e($ev['title']) ?></h2>
                    <p class="mt-0.5 truncate font-mono text-xs text-slate-400">/<?= e($ev['slug']) ?></p>
                </div>
                <div class="menu">
                    <button type="button" data-menu-trigger class="btn btn-ghost btn-sm -mr-2 -mt-1" aria-label="Actions">
                        <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 20 20"><path d="M10 6a2 2 0 110-4 2 2 0 010 4zm0 6a2 2 0 110-4 2 2 0 010 4zm0 6a2 2 0 110-4 2 2 0 010 4z"/></svg>
                    </button>
                    <div class="menu-panel hidden">
                        <a class="menu-item" href="<?= e(url($self, ['action' => 'edit', 'id' => $ev['id']])) ?>">Edit</a>
                        <a class="menu-item" href="<?= e(booking_url($ev['slug'])) ?>" target="_blank" rel="noopener">Open booking page</a>
                        <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $ev['id'] ?>"><button class="menu-item"><?= $ev['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
                        <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="id" value="<?= (int) $ev['id'] ?>"><button class="menu-item">Duplicate</button></form>
                        <form method="post" data-confirm="Delete “<?= e($ev['title']) ?>”? Existing bookings are kept, but this link will stop working."><?= Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $ev['id'] ?>"><button class="menu-item danger">Delete</button></form>
                    </div>
                </div>
            </div>
            <div class="mt-4 flex flex-wrap gap-2 text-xs font-medium">
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-600"><?= e(fmt_duration((int) $ev['duration_minutes'])) ?></span>
                <?= status_badge($ev['is_active'] ? 'active' : 'inactive') ?>
                <?php if ($ev['auto_meet']): ?><span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-600"><?= e(meeting_label((int) $ev['auto_meet'])) ?></span><?php endif; ?>
                <?php if ($ev['requires_confirmation']): ?><span class="rounded-full bg-amber-50 px-2.5 py-1 text-amber-700 ring-1 ring-inset ring-amber-600/20">Needs approval</span><?php endif; ?>
                <?php if ($ev['availability_mode'] === 'custom'): ?><span class="rounded-full bg-sky-50 px-2.5 py-1 text-sky-700 ring-1 ring-inset ring-sky-600/20">Own hours</span><?php endif; ?>
                <?php if ($n = count(BookingService::questions($ev))): ?><span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-600"><?= $n ?> question<?= $n === 1 ? '' : 's' ?></span><?php endif; ?>
                <?php if ($ev['buffer_before_minutes'] || $ev['buffer_after_minutes']): ?><span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-600">Buffer <?= (int) $ev['buffer_before_minutes'] ?>/<?= (int) $ev['buffer_after_minutes'] ?> min</span><?php endif; ?>
            </div>
            <?php if ($ev['location']): ?><p class="mt-3 truncate text-sm text-slate-500"><?= e($ev['location']) ?></p><?php endif; ?>
            <div class="mt-3 flex items-center justify-between gap-2 text-xs text-slate-400">
                <span><?= (int) $ev['upcoming'] ?> upcoming booking<?= (int) $ev['upcoming'] === 1 ? '' : 's' ?></span>
                <?php if ($isAdmin && $scope === null): ?><span class="flex items-center gap-1.5 truncate"><?= avatar_html(['name' => $ev['owner_name'], 'avatar_path' => $ev['avatar_path']], 'h-5 w-5 text-[9px]') ?><?= e($ev['owner_name']) ?><?= $ev['owner_active'] ? '' : ' (inactive)' ?></span><?php endif; ?>
            </div>
        </div>
        <div class="flex items-center justify-between gap-2 border-t border-slate-100 px-5 py-3">
            <button type="button" class="btn btn-ghost btn-sm -ml-2 text-brand-600" data-copy="<?= e(booking_url($ev['slug'])) ?>">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244"/></svg>
                Copy link
            </button>
            <button type="button" class="btn btn-ghost btn-sm text-slate-600" data-share="<?= e(booking_url($ev['slug'])) ?>" data-share-title="<?= e($ev['title']) ?>" title="Share link or embed on your site">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 6.75L22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3l-4.5 16.5"/></svg>
                Share / embed
            </button>
            <a class="btn btn-secondary btn-sm" href="<?= e(url($self, ['action' => 'edit', 'id' => $ev['id']])) ?>">Edit</a>
        </div>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php require APP_DIR . '/views/admin_footer.php'; ?>
