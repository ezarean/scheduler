<?php
/** Grid of bookable event types. Variables: $events (rows), $showHost (bool), $hosts (id => user row) */
?>
<section class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
    <?php foreach ($events as $ev): $evHost = $hosts[(int) $ev['user_id']] ?? null; ?>
    <a href="<?= e(with_embed(booking_url($ev['slug']))) ?>" class="group relative flex flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white p-6 shadow-soft transition duration-200 hover:-translate-y-1 hover:border-slate-300 hover:shadow-xl focus:outline-none focus-visible:ring-4 focus-visible:ring-brand-100">
        <span class="absolute inset-x-0 top-0 h-1.5" style="background: <?= e($ev['color']) ?>"></span>
        <div class="flex items-start justify-between gap-3">
            <h2 class="text-lg font-semibold text-slate-900"><?= e($ev['title']) ?></h2>
            <span class="mt-1 h-3 w-3 flex-none rounded-full" style="background: <?= e($ev['color']) ?>"></span>
        </div>
        <div class="mt-3 flex flex-wrap gap-2 text-xs font-medium text-slate-600">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <?= e(fmt_duration((int) $ev['duration_minutes'])) ?>
            </span>
            <?php $place = $ev['location'] ?: meeting_label((int) ($ev['auto_meet'] ?? 0)); if ($place !== ''): ?>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
                <?= e(mb_strimwidth($place, 0, 40, '…')) ?>
            </span>
            <?php endif; ?>
        </div>
        <?php if ($ev['description']): ?>
            <p class="mt-4 line-clamp-3 text-sm leading-relaxed text-slate-500"><?= e($ev['description']) ?></p>
        <?php endif; ?>
        <div class="mt-auto flex items-center justify-between gap-3 pt-6">
            <?php if (!empty($showHost) && $evHost): ?>
                <span class="flex min-w-0 items-center gap-2 text-xs font-medium text-slate-500"><?= avatar_html($evHost, 'h-6 w-6 text-[10px]') ?><span class="truncate"><?= e($evHost['name']) ?></span></span>
            <?php else: ?><span></span><?php endif; ?>
            <span class="flex-none text-sm font-semibold text-brand-600">See times <span class="inline-block transition group-hover:translate-x-1">→</span></span>
        </div>
    </a>
    <?php endforeach; ?>
</section>
