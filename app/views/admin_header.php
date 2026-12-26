<?php
/**
 * Admin shell (top): responsive sidebar + top bar.
 * Variables: $pageTitle (string), $active (nav key), $headerActions (raw HTML, optional)
 */
$noIndex = true;
require __DIR__ . '/head.php';

$adminUser    = Auth::user();
$isSuper      = Auth::isAdmin();
$pendingCount = (int) Database::value(
    "SELECT COUNT(*) FROM bookings WHERE status = 'pending' AND start_utc > UTC_TIMESTAMP()" . ($isSuper ? '' : ' AND user_id = ?'),
    $isSuper ? [] : [Auth::id()]
);
$nav = [
    'dashboard'    => ['Dashboard',     'admin/',                  'M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z'],
    'bookings'     => ['Bookings',      'admin/bookings.php',      'M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM3.75 12h.007v.008H3.75V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm-.375 5.25h.007v.008H3.75v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z'],
    'calendar'     => ['Calendar',      'admin/calendar.php',      'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5M7.5 12.75h3v3h-3v-3z'],
    'calendars'    => ['Connected calendars', 'admin/calendars.php', 'M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5'],
    'event-types'  => ['Event types',   'admin/event-types.php',   'M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z M6 6h.008v.008H6V6z'],
    'availability' => ['Availability',  'admin/availability.php',  'M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z'],
    'blocked'      => ['Date overrides','admin/blocked-dates.php', 'M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636'],
    'notifications' => ['Notifications', 'admin/notifications.php', 'M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0'],
    'profile'      => ['My profile',    'admin/profile.php',       'M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z'],
    'security'     => ['Security',      'admin/security.php',      'M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z'],
    'users'        => ['Team members',  'admin/users.php',         'M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z'],
    'settings'     => ['Settings',      'admin/settings.php',      'M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z M15 12a3 3 0 11-6 0 3 3 0 016 0z'],
];
if (!$isSuper) {
    unset($nav['users'], $nav['settings']);  // Super Admin only
}
$bellCount = Inbox::unreadCount((int) Auth::id());
$bellItems = Inbox::latest((int) Auth::id(), 6);
$bell = static function (string $align) use ($bellCount, $bellItems): string {
    ob_start(); ?>
    <div class="menu">
        <button type="button" data-menu-trigger class="relative rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-800" aria-label="Notifications (<?= $bellCount ?> unread)">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"/></svg>
            <?php if ($bellCount): ?><span class="absolute -right-0.5 -top-0.5 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white ring-2 ring-white"><?= $bellCount > 99 ? '99+' : $bellCount ?></span><?php endif; ?>
        </button>
        <div class="menu-panel hidden w-80 p-0 <?= $align ?>">
            <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                <p class="text-sm font-semibold">Notifications</p>
                <?php if ($bellCount): ?><form method="post" action="<?= e(url('admin/notifications.php')) ?>"><?= Csrf::field() ?><input type="hidden" name="action" value="mark_all_read"><button class="text-xs font-semibold text-brand-600 hover:underline">Mark all as read</button></form><?php endif; ?>
            </div>
            <div class="max-h-80 overflow-y-auto">
                <?php foreach ($bellItems as $n): ?>
                <a href="<?= e(url('admin/notifications.php', ['open' => $n['id']])) ?>" class="flex gap-3 border-b border-slate-50 px-4 py-3 text-left transition hover:bg-slate-50 <?= $n['is_read'] ? '' : 'bg-brand-50/50' ?>">
                    <span class="mt-1.5 h-2 w-2 flex-none rounded-full <?= $n['is_read'] ? 'bg-slate-200' : (in_array($n['type'], ['sync_error', 'security'], true) ? 'bg-amber-500' : ($n['type'] === 'booking_cancelled' ? 'bg-rose-500' : 'bg-brand-600')) ?>"></span>
                    <span class="min-w-0 flex-1"><span class="block truncate text-[13px] font-medium text-slate-800"><?= e($n['title']) ?></span><span class="block truncate text-xs text-slate-500"><?= e($n['body']) ?></span></span>
                    <span class="flex-none text-[11px] text-slate-400"><?= e(time_ago($n['created_at'])) ?></span>
                </a>
                <?php endforeach; ?>
                <?php if (!$bellItems): ?><p class="px-4 py-8 text-center text-sm text-slate-500">You're all caught up.</p><?php endif; ?>
            </div>
            <a href="<?= e(url('admin/notifications.php')) ?>" class="block rounded-b-[.85rem] px-4 py-2.5 text-center text-xs font-semibold text-slate-600 hover:bg-slate-50">View all activity →</a>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
};
$active = $active ?? '';
?>
<div class="min-h-full lg:flex">
    <!-- Mobile top bar -->
    <div class="admin-topbar sticky top-0 z-30 flex items-center justify-between border-b border-slate-200 bg-white/90 px-4 py-3 backdrop-blur lg:hidden">
        <button type="button" data-sidebar-open class="-ml-1 rounded-lg p-2 text-slate-600 hover:bg-slate-100" aria-label="Open menu">
            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <span class="truncate text-sm font-semibold"><?= e($pageTitle ?? 'Admin') ?></span>
        <div class="flex items-center"><?= $bell('right-0') ?>
        <a href="<?= e(url()) ?>" target="_blank" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100" aria-label="View booking page">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/></svg>
        </a></div>
    </div>

    <!-- Sidebar -->
    <div data-sidebar-backdrop class="fixed inset-0 z-40 hidden bg-slate-900/40 backdrop-blur-sm lg:hidden"></div>
    <aside data-sidebar class="fixed inset-y-0 left-0 z-50 flex w-72 -translate-x-full flex-col border-r border-slate-200 bg-white transition-transform duration-300 lg:sticky lg:top-0 lg:h-screen lg:w-64 lg:translate-x-0">
        <div class="flex items-center gap-2.5 px-5 py-5">
            <?php if ($logo = logo_url()): ?>
            <img src="<?= e($logo) ?>" alt="" class="h-9 w-9 flex-none rounded-xl object-contain">
            <?php else: ?>
            <span class="grid h-9 w-9 flex-none place-items-center rounded-xl bg-brand-600 text-white shadow-lg shadow-brand-600/25">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
            </span>
            <?php endif; ?>
            <div class="min-w-0">
                <p class="truncate text-sm font-semibold"><?= e(setting('site_name', 'Scheduler')) ?></p>
                <p class="text-xs text-slate-500"><?= $isSuper ? 'Super Admin' : 'Host' ?></p>
            </div>
            <div class="ml-auto hidden lg:block"><?= $bell('left-0') ?></div>
        </div>
        <nav class="flex-1 space-y-1 overflow-y-auto px-3 py-2">
            <?php foreach ($nav as $navKey => [$navLabel, $navHref, $navIcon]): $navOn = $navKey === $active; ?>
            <a href="<?= e(url($navHref)) ?>" class="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition <?= $navOn ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900' ?>">
                <svg class="h-5 w-5 flex-none <?= $navOn ? 'text-brand-600' : 'text-slate-400 group-hover:text-slate-600' ?>" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $navIcon ?>"/></svg>
                <span class="flex-1"><?= e($navLabel) ?></span>
                <?php if ($navKey === 'bookings' && $pendingCount > 0): ?>
                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-700"><?= $pendingCount ?></span>
                <?php endif; ?>
            </a>
            <?php endforeach; ?>
            <a href="<?= e(!empty($adminUser['username']) ? user_url($adminUser['username']) : url()) ?>" target="_blank" rel="noopener" class="group mt-4 flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-slate-600 transition hover:bg-slate-50 hover:text-slate-900">
                <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/></svg>
                View booking page
            </a>
            <button type="button" data-install class="hidden w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-slate-600 transition hover:bg-slate-50 hover:text-slate-900">
                <svg class="h-5 w-5 flex-none text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3.75v10.5m0 0l-3.75-3.75M12 14.25l3.75-3.75M4.5 16.5v1.875A1.875 1.875 0 006.375 20.25h11.25a1.875 1.875 0 001.875-1.875V16.5"/></svg>
                Install app
            </button>
        </nav>
        <div class="border-t border-slate-100 p-4">
            <div class="flex items-center gap-3">
                <a href="<?= e(url('admin/profile.php')) ?>" class="flex-none"><?= avatar_html($adminUser, 'h-9 w-9 text-xs') ?></a>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium"><?= e($adminUser['name'] ?? '') ?></p>
                    <p class="truncate text-xs text-slate-500"><?= e($adminUser['email'] ?? '') ?></p>
                </div>
                <form method="post" action="<?= e(url('admin/logout.php')) ?>">
                    <?= Csrf::field() ?>
                    <button class="rounded-lg p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-700" title="Sign out" aria-label="Sign out">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75"/></svg>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Content -->
    <div class="min-w-0 flex-1">
        <main class="admin-main mx-auto max-w-6xl px-4 py-6 sm:px-6 lg:px-10 lg:py-10">
            <div class="mb-5 flex flex-col gap-4 sm:mb-8 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900"><?= e($pageTitle ?? '') ?></h1>
                    <?php if (!empty($pageSubtitle)): ?><p class="mt-1 text-sm text-slate-500"><?= e($pageSubtitle) ?></p><?php endif; ?>
                </div>
                <?php if (!empty($headerActions)): ?><div class="flex flex-wrap gap-2"><?= $headerActions ?></div><?php endif; ?>
            </div>
            <?= flash_html() ?>
