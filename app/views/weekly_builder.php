<?php
/**
 * Weekly hours builder (driven by admin.js).
 * Variables: $wbRules ([dow => [[start, end], ...]]), $wbPrefix (input name prefix, e.g. 'rules')
 */
$wbDays  = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$wbStart = setting_int('week_start', 0);
$order   = array_map(static fn ($i) => ($i + $wbStart) % 7, range(0, 6));
$rules   = $wbRules;
$days    = $wbDays;
?>
<div data-availability="<?= e($wbPrefix) ?>">
        <div class="divide-y divide-slate-100">
            <?php foreach ($order as $dow): $dayRules = $rules[$dow] ?? []; ?>
            <div class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start" data-day data-dow="<?= $dow ?>">
                <label class="flex w-36 flex-none items-center gap-3 pt-1.5">
                    <span class="switch"><input type="checkbox" data-day-toggle <?= $dayRules ? 'checked' : '' ?>><span></span></span>
                    <span class="text-sm font-semibold text-slate-800"><?= e($days[$dow]) ?></span>
                </label>
                <div class="flex-1">
                    <p data-unavailable class="pt-2 text-sm text-slate-400">Unavailable</p>
                    <div data-ranges class="space-y-2">
                        <?php foreach ($dayRules as $i => [$s, $e]): ?>
                        <div class="flex items-center gap-2" data-range>
                            <input type="time" step="300" class="field w-32" name="<?= e($wbPrefix) ?>[<?= $dow ?>][<?= $i ?>][start]" value="<?= e($s) ?>" data-start required>
                            <span class="text-slate-400">–</span>
                            <input type="time" step="300" class="field w-32" name="<?= e($wbPrefix) ?>[<?= $dow ?>][<?= $i ?>][end]" value="<?= e($e) ?>" data-end required>
                            <button type="button" class="btn btn-ghost btn-sm text-slate-400 hover:text-rose-600" data-remove aria-label="Remove">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="flex flex-none gap-1 sm:pt-0.5">
                    <button type="button" data-add class="btn btn-ghost btn-sm" title="Add a time block">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                        <span class="sm:hidden">Add block</span>
                    </button>
                    <button type="button" data-copy-all class="btn btn-ghost btn-sm" title="Copy these hours to all working days">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 01-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 011.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 00-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 01-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 00-3.375-3.375h-1.5a1.125 1.125 0 01-1.125-1.125v-1.5a3.375 3.375 0 00-3.375-3.375H9.75"/></svg>
                        <span class="sm:hidden">Copy to all</span>
                    </button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
<template data-range-template>
    <div class="flex items-center gap-2" data-range>
        <input type="time" step="300" class="field w-32" data-start required>
        <span class="text-slate-400">–</span>
        <input type="time" step="300" class="field w-32" data-end required>
        <button type="button" class="btn btn-ghost btn-sm text-slate-400 hover:text-rose-600" data-remove aria-label="Remove">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>
</template>
</div>
