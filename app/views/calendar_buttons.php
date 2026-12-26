<?php
/**
 * "Add to calendar" buttons. Variables: $links from calendar_links(), $compact (bool, optional)
 * @var array $links
 */
$btn = 'inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50';
?>
<div class="mt-3 grid gap-2 <?= !empty($compact) ? 'grid-cols-2' : 'grid-cols-2 sm:grid-cols-4' ?>">
    <a href="<?= e($links['google']) ?>" target="_blank" rel="noopener noreferrer" class="<?= $btn ?>">
        <svg class="h-4 w-4 flex-none" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M22 12.2c0-.7-.1-1.4-.2-2H12v3.8h5.6a4.8 4.8 0 01-2.1 3.1v2.6h3.4c2-1.8 3.1-4.5 3.1-7.5z"/><path fill="#34A853" d="M12 22c2.8 0 5.2-.9 6.9-2.5l-3.4-2.6c-.9.6-2.1 1-3.5 1-2.7 0-5-1.8-5.8-4.3H2.7v2.7A10 10 0 0012 22z"/><path fill="#FBBC05" d="M6.2 13.6a6 6 0 010-3.8V7.1H2.7a10 10 0 000 9.2l3.5-2.7z"/><path fill="#EA4335" d="M12 6c1.5 0 2.9.5 4 1.5l3-3A10 10 0 002.7 7.1l3.5 2.7C7 7.8 9.3 6 12 6z"/></svg>
        Google
    </a>
    <a href="<?= e($links['outlook']) ?>" target="_blank" rel="noopener noreferrer" class="<?= $btn ?>" title="Outlook.com / Hotmail">
        <svg class="h-4 w-4 flex-none" viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="12" height="14" rx="2" fill="#0A64AD"/><path fill="#fff" d="M8 8.5c-1.7 0-2.8 1.4-2.8 3.5s1.1 3.5 2.8 3.5 2.8-1.4 2.8-3.5S9.7 8.5 8 8.5zm0 5.6c-.8 0-1.3-.8-1.3-2.1S7.2 9.9 8 9.9s1.3.8 1.3 2.1-.5 2.1-1.3 2.1z"/><path fill="#28A8EA" d="M14 8h7a1 1 0 011 1v7a1 1 0 01-1 1h-7z"/></svg>
        Outlook
    </a>
    <a href="<?= e($links['office365']) ?>" target="_blank" rel="noopener noreferrer" class="<?= $btn ?>" title="Microsoft 365 / work or school account">
        <svg class="h-4 w-4 flex-none" viewBox="0 0 24 24" aria-hidden="true"><path fill="#F25022" d="M3 3h8.5v8.5H3z"/><path fill="#7FBA00" d="M12.5 3H21v8.5h-8.5z"/><path fill="#00A4EF" d="M3 12.5h8.5V21H3z"/><path fill="#FFB900" d="M12.5 12.5H21V21h-8.5z"/></svg>
        Office 365
    </a>
    <?php if (!empty($links['ics'])): ?>
    <a href="<?= e($links['ics']) ?>" class="<?= $btn ?>" title="Apple Calendar, Outlook desktop and others (.ics)">
        <svg class="h-4 w-4 flex-none" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.37 12.6c-.02-2.2 1.8-3.26 1.88-3.31a4.04 4.04 0 00-3.18-1.72c-1.35-.14-2.64.8-3.33.8-.69 0-1.74-.78-2.87-.76a4.24 4.24 0 00-3.58 2.18c-1.53 2.65-.39 6.57 1.1 8.72.73 1.05 1.6 2.23 2.73 2.19 1.1-.05 1.51-.71 2.84-.71 1.32 0 1.7.71 2.86.69 1.18-.02 1.93-1.07 2.65-2.13a9.3 9.3 0 001.2-2.47 3.83 3.83 0 01-2.3-3.48zM14.2 6.12a3.8 3.8 0 00.88-2.75 3.9 3.9 0 00-2.54 1.31 3.64 3.64 0 00-.9 2.65 3.22 3.22 0 002.56-1.21z"/></svg>
        Apple / .ics
    </a>
    <?php endif; ?>
</div>
