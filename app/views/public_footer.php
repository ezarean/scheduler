<?php /** Public page shell (bottom). Variables: $scripts (string[] asset paths) */ ?>
</main>
<?php if (!empty($embed)): ?>
<script>
/* Tell the host page how tall we are so its <iframe> can grow (see Share → Embed). */
(function () {
    if (window.parent === window) return;
    var last = 0;
    function post() {
        var h = Math.ceil(document.documentElement.scrollHeight);
        if (Math.abs(h - last) > 2) { last = h; window.parent.postMessage({ schedulerHeight: h }, '*'); }
    }
    window.addEventListener('load', post);
    if ('ResizeObserver' in window) new ResizeObserver(post).observe(document.body);
    setInterval(post, 1000);
})();
</script>
<?php else: ?>
<footer class="pb-10 text-center text-xs text-slate-400">
    <?= e(setting('site_name', 'Book a Meeting')) ?> · Times shown in your local timezone
</footer>
<?php endif; ?>
<?php if (empty($embed)) require __DIR__ . '/pwa_script.php'; ?>
<?php foreach ($scripts ?? [] as $src): ?>
<script src="<?= e(asset($src)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
