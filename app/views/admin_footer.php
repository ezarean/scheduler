<?php /** Admin shell (bottom). Variables: $scripts (string[] extra asset paths) */ ?>
        </main>
    </div>
</div>
<!-- Bottom navigation (phones) -->
<nav class="bottom-nav md:hidden" aria-label="Main">
    <?php
    foreach (['dashboard' => 'Home', 'calendar' => 'Calendar', 'bookings' => 'Bookings', 'event-types' => 'Events'] as $tabKey => $tabLabel):
        [, $tabHref, $tabIcon] = $nav[$tabKey]; $tabOn = ($active ?? '') === $tabKey; ?>
    <a href="<?= e(url($tabHref)) ?>" class="bottom-tab <?= $tabOn ? 'is-on' : '' ?>" <?= $tabOn ? 'aria-current="page"' : '' ?>>
        <span class="relative">
            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $tabIcon ?>"/></svg>
            <?php if ($tabKey === 'bookings' && $pendingCount > 0): ?><span class="absolute -right-2.5 -top-1 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-white ring-2 ring-white" aria-label="<?= $pendingCount ?> pending"><?= $pendingCount > 99 ? '99+' : $pendingCount ?></span><?php endif; ?>
        </span>
        <span><?= e($tabLabel) ?></span>
    </a>
    <?php endforeach; ?>
    <?php $tabMore = !in_array($active ?? '', ['dashboard', 'calendar', 'bookings', 'event-types'], true); ?>
    <button type="button" data-sidebar-open class="bottom-tab <?= $tabMore ? 'is-on' : '' ?>" aria-label="More: all sections">
        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
        <span>More</span>
    </button>
</nav>
<?php require __DIR__ . '/install_prompt.php'; ?>
<!-- Share / embed dialog (opened by any [data-share] button) -->
<dialog id="shareDialog" class="modal">
    <div class="p-6">
        <div class="flex items-start justify-between gap-4">
            <div><h3 class="text-base font-semibold">Share booking link</h3><p data-share-title class="text-sm text-slate-500"></p></div>
            <button type="button" class="btn btn-ghost btn-sm -mr-2" data-dialog-close aria-label="Close">✕</button>
        </div>
        <label class="field-label mt-5" for="shareUrl">Direct link</label>
        <div class="flex gap-2"><input id="shareUrl" readonly class="field min-w-0 flex-1 bg-slate-50 font-mono text-xs" onclick="this.select()"><button type="button" class="btn btn-primary btn-sm" data-copy="#shareUrl">Copy</button></div>
        <div class="mt-3 flex flex-wrap gap-2 text-xs">
            <a data-share-open target="_blank" rel="noopener" class="btn btn-secondary btn-sm">Open page ↗</a>
            <a data-share-mail class="btn btn-secondary btn-sm">Send by email</a>
        </div>
        <label class="field-label mt-6" for="shareEmbed">Embed on your website</label>
        <textarea id="shareEmbed" readonly rows="5" class="field font-mono text-[11px] leading-relaxed" onclick="this.select()"></textarea>
        <div class="mt-2 flex items-center justify-between gap-3">
            <p class="text-xs text-slate-500">Paste into any HTML page, WordPress "Custom HTML" block, Wix or Squarespace embed.</p>
            <button type="button" class="btn btn-secondary btn-sm flex-none" data-copy="#shareEmbed" data-copy-msg="Embed code copied">Copy code</button>
        </div>
        <?php if (!setting_bool('embed_allowed', true)): ?><p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">Embedding is switched off in Settings → General, so the iframe will not load on other sites.</p><?php endif; ?>
    </div>
</dialog>
<div id="toast" class="admin-toast pointer-events-none fixed bottom-6 left-1/2 z-[60] -translate-x-1/2 translate-y-4 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-medium text-white opacity-0 shadow-lg transition-all duration-300"></div>
<script src="<?= e(asset('js/admin.js')) ?>" defer></script>
<?php require __DIR__ . '/pwa_script.php'; ?>
<?php foreach ($scripts ?? [] as $src): ?>
<script src="<?= e(asset($src)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
