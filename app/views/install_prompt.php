<?php /** "Install app" banner (admin + sign-in). Shown and hidden by assets/js/pwa.js. */ ?>
<div id="installPrompt" class="install-prompt hidden" data-mode="native" role="region" aria-label="Install app">
    <img src="<?= e(asset('icons/icon-192x192.png')) ?>" alt="" width="44" height="44" class="h-11 w-11 flex-none rounded-xl">
    <div class="min-w-0 flex-1">
        <p class="text-sm font-semibold text-slate-900">Install <?= e(app_short_name()) ?></p>
        <p data-if="native" class="text-xs text-slate-500">Open your bookings from the home screen, full screen.</p>
        <p data-if="ios" class="text-xs leading-relaxed text-slate-500">Tap <svg class="inline h-4 w-4 align-[-3px] text-slate-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15V3m0 0L8 7m4-4l4 4M7 11H6a2 2 0 00-2 2v6a2 2 0 002 2h12a2 2 0 002-2v-6a2 2 0 00-2-2h-1"/></svg> <strong class="text-slate-700">Share</strong>, then <strong class="text-slate-700">Add to Home Screen</strong>.</p>
    </div>
    <button type="button" data-install-now data-if="native" class="btn btn-primary btn-sm flex-none">Install</button>
    <button type="button" data-install-dismiss class="grid h-11 w-11 flex-none place-items-center rounded-lg text-slate-400 hover:text-slate-700" aria-label="Not now">
        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M6 18L18 6M6 6l12 12"/></svg>
    </button>
</div>
