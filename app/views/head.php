<?php
/**
 * Shared <head>. Variables: $pageTitle (string), $noIndex (bool), $bodyClass (string)
 * @var string $pageTitle
 */
$siteName  = (string) setting('site_name', 'Book a Meeting');
$fullTitle = isset($pageTitle) && $pageTitle !== '' ? $pageTitle . ' · ' . $siteName : $siteName;
?>
<!doctype html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= e($fullTitle) ?></title>
    <?php if (!empty($noIndex)): ?><meta name="robots" content="noindex, nofollow"><?php endif; ?>
    <?= !empty($publicCsrf) ? Csrf::publicMeta() : Csrf::meta() ?>
    <meta name="theme-color" content="<?= e(brand_hex()) ?>">
    <?php if (!embed_mode()): $pwaAdmin = str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/'); ?>
    <link rel="manifest" href="<?= e($pwaAdmin ? url('manifest.php') : url('manifest.php', ['app' => 'booking'])) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= e(asset('icons/apple-touch-icon.png')) ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="<?= e(app_short_name()) ?>">
    <?php endif; ?>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='<?= e(rawurlencode(brand_hex())) ?>'/><path d='M10 8v3M22 8v3M8 13h16M9 10h14a1 1 0 011 1v12a1 1 0 01-1 1H9a1 1 0 01-1-1V11a1 1 0 011-1z' stroke='white' stroke-width='2' fill='none' stroke-linecap='round'/></svg>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?= brand_style_tag() ?>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'Segoe UI', 'sans-serif'] },
                    colors: { brand: Object.fromEntries([50, 100, 200, 500, 600, 700].map(function (k) { return [k, 'rgb(var(--brand-' + k + ') / <alpha-value>)']; })) },
                    boxShadow: { soft: '0 1px 2px rgba(16,24,40,.04), 0 8px 24px -12px rgba(16,24,40,.12)' }
                }
            }
        };
    </script>
</head>
<body class="h-full <?= embed_mode() ? 'bg-transparent is-embed' : 'bg-slate-50' ?> font-sans text-slate-900 antialiased <?= e($bodyClass ?? '') ?>">
