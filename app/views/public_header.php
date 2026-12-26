<?php
/**
 * Public page shell (top). Variables: $pageTitle, $wide (bool),
 * $allowEmbed (bool: page may be framed by other sites), $publicCsrf (bool)
 */
frame_headers(!empty($allowEmbed));
$embed = !empty($allowEmbed) && embed_mode();
require __DIR__ . '/head.php';
?>
<?php if (!$embed): ?>
<div class="pointer-events-none fixed inset-x-0 top-0 -z-10 h-[420px] bg-[radial-gradient(ellipse_at_top,_rgb(var(--brand-100))_0%,_transparent_60%)]"></div>
<header class="mx-auto flex max-w-6xl items-center justify-between px-4 pt-6 sm:px-6">
    <a href="<?= e(url()) ?>" class="flex items-center gap-2.5 rounded-lg focus:outline-none focus-visible:ring-4 focus-visible:ring-brand-100">
        <?php if ($logo = logo_url()): ?>
            <img src="<?= e($logo) ?>" alt="<?= e(setting('site_name', 'Book a Meeting')) ?>" class="h-9 w-auto max-w-[180px] object-contain">
        <?php else: ?>
        <span class="grid h-9 w-9 place-items-center rounded-xl bg-brand-600 text-white shadow-lg shadow-brand-600/25">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
        </span>
        <span class="text-sm font-semibold text-slate-900"><?= e(setting('site_name', 'Book a Meeting')) ?></span>
        <?php endif; ?>
    </a>
</header>
<?php endif; ?>
<main class="mx-auto w-full <?= !empty($wide) ? 'max-w-6xl' : 'max-w-3xl' ?> <?= $embed ? 'px-2 py-2 sm:px-4 sm:py-4' : 'px-4 py-8 sm:px-6 sm:py-12' ?>">
    <?= flash_html() ?>
