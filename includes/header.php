<?php
// C:\xampp\htdocs\sh-ornate-admin\includes\header.php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

// Ensure `admin_notifications` schema supports customer_name & customer_phone
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `admin_notifications` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `admin_id` INT(11) NOT NULL DEFAULT 1,
            `type` VARCHAR(50) DEFAULT 'general',
            `title` VARCHAR(180) NOT NULL,
            `message` TEXT NOT NULL,
            `customer_name` VARCHAR(120) DEFAULT NULL,
            `customer_phone` VARCHAR(30) DEFAULT NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_admin_unread` (`admin_id`, `is_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $nCols = $pdo->query("SHOW COLUMNS FROM `admin_notifications`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('customer_name', $nCols, true)) {
        $pdo->exec("ALTER TABLE `admin_notifications` ADD COLUMN `customer_name` VARCHAR(120) DEFAULT NULL");
    }
    if (!in_array('customer_phone', $nCols, true)) {
        $pdo->exec("ALTER TABLE `admin_notifications` ADD COLUMN `customer_phone` VARCHAR(30) DEFAULT NULL");
    }
} catch (Throwable $e) {}

// Handle AJAX Notification Actions (Dismiss Single / Dismiss All / Live Poll)
if (isset($_GET['ajax_notif_action'])) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json');
    $nAction = $_GET['ajax_notif_action'];

    if ($nAction === 'dismiss') {
        $nid = (int)($_POST['id'] ?? 0);
        if ($nid > 0) {
            $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE id = ? AND admin_id = ?")
                ->execute([$nid, $adminId]);
        }
    } elseif ($nAction === 'dismiss_all') {
        $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE admin_id = ? AND is_read = 0")
            ->execute([$adminId]);
    }

    $cStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_notifications WHERE admin_id = ? AND is_read = 0");
    $cStmt->execute([$adminId]);
    $cnt = (int)$cStmt->fetchColumn();

    $lStmt = $pdo->prepare("SELECT id, title, message, customer_name, customer_phone, created_at FROM admin_notifications WHERE admin_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $lStmt->execute([$adminId]);
    $items = $lStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'ok'           => true,
        'unread_count' => $cnt,
        'items'        => $items,
    ]);
    exit;
}

// Fetch unread count & active (undismissed) alerts for this admin
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_notifications WHERE admin_id = ? AND is_read = 0");
$unreadStmt->execute([$adminId]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$recentAlertsStmt = $pdo->prepare("SELECT * FROM admin_notifications WHERE admin_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
$recentAlertsStmt->execute([$adminId]);
$recentAlerts = $recentAlertsStmt->fetchAll(PDO::FETCH_ASSOC);

// Generate Admin Initials for Avatar
function collect_initials(string $name): string
{
    $parts = explode(' ', trim($name));
    return strtoupper(substr($parts[0], 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
}
$initials = collect_initials($adminName);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SH ORNATE – Admin Panel</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                    },
                    colors: {
                        peacockBlue: '#0B4F6C',
                        peacockGreen: '#0E6B5C',
                        champagneGold: '#D4AF37',
                        ivoryBg: '#FAF8F2',
                    }
                }
            }
        }
    </script>
</head>

<body class="bg-white text-slate-800 font-sans antialiased">

    <div class="min-h-screen flex">
        <!-- Mobile Backdrop Overlay -->
        <div id="sidebarBackdrop"
            onclick="toggleAdminSidebar(false)"
            class="hidden fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-xs lg:hidden transition-opacity"></div>

        <!-- Sticky & Responsive Left Sidebar -->
        <?php require_once __DIR__ . '/sidebar.php'; ?>

        <!-- Right Workspace (Sticky Header + Main Canvas) -->
        <div class="flex-1 flex flex-col min-w-0 bg-white">

            <!-- Sticky Top Header Bar -->
            <header class="sticky top-0 z-30 bg-white/95 backdrop-blur-xs border-b border-slate-100">
                <div class="h-16 sm:h-20 px-3 sm:px-8 flex items-center justify-between gap-2 sm:gap-6">

                    <!-- Left: Mobile Menu Button + Search Bar -->
                    <div class="flex items-center gap-2 sm:gap-4 flex-1 min-w-0 max-w-xl">
                        <button type="button" onclick="toggleAdminSidebar(true)"
                            aria-label="Open Navigation"
                            class="lg:hidden p-2 rounded-xl border border-slate-200 text-peacockBlue hover:bg-slate-50 shrink-0 transition">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                        </button>

                        <!-- Desktop & Tablet Inline Search Bar -->
                        <form action="rentals.php" method="GET" class="hidden sm:block relative w-full min-w-0">
                            <span class="absolute inset-y-0 left-4 flex items-center text-slate-400">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </span>
                            <input type="text" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
                                placeholder="Search booking ID, SKU, customer..."
                                class="w-full bg-[#F3F5F8] text-xs text-slate-700 placeholder-slate-400 rounded-full pl-11 pr-5 py-3 focus:outline-none focus:ring-2 focus:ring-peacockBlue/20 transition">
                        </form>
                    </div>

                    <!-- Right Actions: Mobile Search Icon, Visit Website, Notification Bell, Admin Profile -->
                    <div class="flex items-center gap-1.5 sm:gap-3.5 shrink-0">

                        <!-- Mobile Search Icon Button -->
                        <button type="button"
                            id="mobileSearchToggleBtn"
                            onclick="toggleMobileSearch()"
                            aria-label="Search"
                            class="sm:hidden p-2 rounded-full bg-slate-100/80 text-peacockBlue hover:bg-slate-200/70 transition">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </button>

                        <!-- Visit Storefront Link -->
                        <a href="/sh-ornate-website/" target="_blank" rel="noopener"
                            title="Open Customer Storefront"
                            class="inline-flex items-center gap-1.5 p-2 sm:px-3 sm:py-1.5 rounded-full bg-[#F2F8FB] hover:bg-peacockBlue text-peacockBlue hover:text-white border border-sky-100 text-xs font-semibold transition">
                            <svg class="w-4 h-4 sm:w-3.5 sm:h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                            </svg>
                            <span class="hidden sm:inline">Visit Website</span>
                        </a>

                        <!-- Notification Bell + Numeric Counter + Dropdown -->
                        <div class="relative">
                            <button type="button" id="notifBellBtn"
                                onclick="document.getElementById('notifDropdown').classList.toggle('hidden')"
                                aria-label="Notifications"
                                class="relative p-2 rounded-full bg-[#F2F8FB] sm:bg-transparent text-peacockBlue hover:bg-slate-100 transition focus:outline-none inline-flex items-center justify-center">
                                <svg class="w-[19px] h-[19px] sm:w-5 sm:h-5" viewBox="0 0 20 20" fill="currentColor">
                                    <path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z" />
                                </svg>
                                <span id="notifCountBadge"
                                    class="<?= $unreadCount > 0 ? '' : 'hidden' ?> absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-red-600 text-white text-[10px] font-bold flex items-center justify-center ring-2 ring-white shadow-xs">
                                    <?= $unreadCount > 9 ? '9+' : $unreadCount ?>
                                </span>
                            </button>

                            <!-- Notification Dropdown -->
                            <div id="notifDropdown" class="hidden fixed inset-x-3 top-[68px] sm:absolute sm:inset-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-96 bg-white rounded-2xl shadow-xl border border-slate-100 py-3 z-50">
                                <div class="px-4 pb-2.5 border-b border-slate-100 flex justify-between items-center">
                                    <span id="notifDropdownHeaderCount" class="text-xs font-bold text-peacockBlue">
                                        Notifications (<?= $unreadCount ?>)
                                    </span>
                                    <button type="button" id="dismissAllNotifsBtn" onclick="dismissAllNotifications()"
                                        class="<?= $unreadCount > 0 ? '' : 'hidden' ?> text-[11px] font-semibold text-peacockGreen hover:underline">
                                        Dismiss All
                                    </button>
                                </div>
                                <div id="notifDropdownList" class="max-h-80 overflow-y-auto divide-y divide-slate-100">
                                    <?php if (empty($recentAlerts)): ?>
                                        <p class="px-4 py-6 text-xs text-slate-400 text-center">No new notifications.</p>
                                    <?php else: ?>
                                        <?php foreach ($recentAlerts as $al):
                                            $cName  = trim((string)($al['customer_name'] ?? ''));
                                            $cPhone = trim((string)($al['customer_phone'] ?? ''));
                                        ?>
                                            <div id="notif-item-<?= (int)$al['id'] ?>" class="px-4 py-3 hover:bg-slate-50/90 transition flex items-start justify-between gap-2.5">
                                                <div class="min-w-0 flex-1">
                                                    <p class="text-xs font-bold text-peacockBlue"><?= htmlspecialchars($al['title']) ?></p>
                                                    <?php if ($cName !== '' || $cPhone !== ''): ?>
                                                        <div class="mt-1 space-y-0.5 text-[11px] text-slate-700">
                                                            <?php if ($cName !== ''): ?>
                                                                <p><span class="text-slate-400">Name:</span> <strong><?= htmlspecialchars($cName) ?></strong></p>
                                                            <?php endif; ?>
                                                            <?php if ($cPhone !== ''): ?>
                                                                <p><span class="text-slate-400">Mobile:</span>
                                                                    <a href="tel:<?= htmlspecialchars($cPhone) ?>" class="font-mono font-semibold text-peacockGreen hover:underline"><?= htmlspecialchars($cPhone) ?></a>
                                                                </p>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <p class="text-[11px] text-slate-600 mt-0.5 line-clamp-2"><?= htmlspecialchars($al['message']) ?></p>
                                                    <?php endif; ?>
                                                    <span class="block text-[10px] text-slate-400 mt-1"><?= date('d M, h:i A', strtotime($al['created_at'])) ?></span>
                                                </div>

                                                <button type="button"
                                                    onclick="dismissSingleNotification(<?= (int)$al['id'] ?>)"
                                                    class="shrink-0 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-red-50 hover:border-red-200 hover:text-red-600 text-[11px] font-semibold text-slate-500 transition">
                                                    Dismiss
                                                </button>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Admin Profile Chip -->
                        <div class="flex items-center gap-1.5 sm:gap-3 pl-1.5 sm:pl-2.5 border-l border-slate-100">
                            <div class="w-8 h-8 sm:w-9 sm:h-9 rounded-full bg-gradient-to-tr from-peacockBlue to-peacockGreen text-champagneGold font-bold text-[11px] sm:text-xs flex items-center justify-center shadow-sm shrink-0">
                                <?= htmlspecialchars($initials ?: 'AD') ?>
                            </div>
                            <div class="hidden md:block leading-tight">
                                <p class="text-xs font-bold text-slate-800"><?= htmlspecialchars($adminName) ?></p>
                                <p class="text-[11px] text-slate-400 capitalize"><?= str_replace('_', ' ', $adminRole) ?></p>
                            </div>
                            <a href="logout.php" title="Logout" class="p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 transition">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                                </svg>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Expandable Mobile Search Bar -->
                <div id="mobileSearchDrawer" class="<?= !empty($_GET['q']) ? '' : 'hidden' ?> sm:hidden px-3 pb-3 pt-1 border-t border-slate-100 bg-white">
                    <form action="rentals.php" method="GET" class="relative flex items-center gap-2">
                        <div class="relative flex-1">
                            <span class="absolute inset-y-0 left-3.5 flex items-center text-slate-400">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </span>
                            <input type="text" id="mobileSearchInput" name="q" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
                                placeholder="Search booking ID, SKU, customer..."
                                class="w-full bg-[#F3F5F8] text-xs text-slate-700 placeholder-slate-400 rounded-full pl-10 pr-4 py-2.5 focus:outline-none focus:ring-2 focus:ring-peacockBlue/20 transition">
                        </div>
                        <button type="button" onclick="toggleMobileSearch(false)"
                            aria-label="Close Search"
                            class="p-2 rounded-full text-slate-400 hover:text-slate-600 hover:bg-slate-100 shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </form>
                </div>
            </header>

            <script>
                function toggleAdminSidebar(open) {
                    const sidebar = document.getElementById('adminSidebar');
                    const backdrop = document.getElementById('sidebarBackdrop');
                    if (!sidebar || !backdrop) return;

                    if (open) {
                        sidebar.classList.remove('-translate-x-full');
                        backdrop.classList.remove('hidden');
                        document.body.classList.add('overflow-hidden', 'lg:overflow-auto');
                    } else {
                        sidebar.classList.add('-translate-x-full');
                        backdrop.classList.add('hidden');
                        document.body.classList.remove('overflow-hidden', 'lg:overflow-auto');
                    }
                }

                function toggleMobileSearch(forceState) {
                    const drawer = document.getElementById('mobileSearchDrawer');
                    const input = document.getElementById('mobileSearchInput');
                    if (!drawer) return;

                    const shouldOpen = typeof forceState === 'boolean' ?
                        forceState :
                        drawer.classList.contains('hidden');

                    if (shouldOpen) {
                        drawer.classList.remove('hidden');
                        if (input) setTimeout(() => input.focus(), 50);
                    } else {
                        drawer.classList.add('hidden');
                    }
                }

                function escHtml(str) {
                    return String(str ?? '').replace(/[&<>"']/g, m => ({
                        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
                    }[m]));
                }

                function renderNotificationUI(data) {
                    const count = Number(data.unread_count || 0);
                    const badge = document.getElementById('notifCountBadge');
                    const headerCount = document.getElementById('notifDropdownHeaderCount');
                    const dismissAllBtn = document.getElementById('dismissAllNotifsBtn');
                    const listEl = document.getElementById('notifDropdownList');

                    if (badge) {
                        badge.textContent = count > 9 ? '9+' : String(count);
                        badge.classList.toggle('hidden', count <= 0);
                    }
                    if (headerCount) {
                        headerCount.textContent = `Notifications (${count})`;
                    }
                    if (dismissAllBtn) {
                        dismissAllBtn.classList.toggle('hidden', count <= 0);
                    }
                    if (!listEl || !Array.isArray(data.items)) return;

                    if (data.items.length === 0) {
                        listEl.innerHTML = '<p class="px-4 py-6 text-xs text-slate-400 text-center">No new notifications.</p>';
                        return;
                    }

                    listEl.innerHTML = data.items.map(al => {
                        const cName = (al.customer_name || '').trim();
                        const cPhone = (al.customer_phone || '').trim();
                        const detailsHtml = (cName || cPhone)
                            ? `<div class="mt-1 space-y-0.5 text-[11px] text-slate-700">
                                ${cName ? `<p><span class="text-slate-400">Name:</span> <strong>${escHtml(cName)}</strong></p>` : ''}
                                ${cPhone ? `<p><span class="text-slate-400">Mobile:</span> <a href="tel:${escHtml(cPhone)}" class="font-mono font-semibold text-peacockGreen hover:underline">${escHtml(cPhone)}</a></p>` : ''}
                               </div>`
                            : `<p class="text-[11px] text-slate-600 mt-0.5 line-clamp-2">${escHtml(al.message)}</p>`;

                        return `
                            <div id="notif-item-${al.id}" class="px-4 py-3 hover:bg-slate-50/90 transition flex items-start justify-between gap-2.5">
                                <div class="min-w-0 flex-1">
                                    <p class="text-xs font-bold text-peacockBlue">${escHtml(al.title)}</p>
                                    ${detailsHtml}
                                    <span class="block text-[10px] text-slate-400 mt-1">${escHtml(al.created_at)}</span>
                                </div>
                                <button type="button" onclick="dismissSingleNotification(${al.id})"
                                    class="shrink-0 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-red-50 hover:border-red-200 hover:text-red-600 text-[11px] font-semibold text-slate-500 transition">
                                    Dismiss
                                </button>
                            </div>
                        `;
                    }).join('');
                }

                async function dismissSingleNotification(id) {
                    const fd = new FormData();
                    fd.append('id', String(id));
                    const res = await fetch('?ajax_notif_action=dismiss', { method: 'POST', body: fd });
                    const data = await res.json();
                    if (data.ok) renderNotificationUI(data);
                }

                async function dismissAllNotifications() {
                    const res = await fetch('?ajax_notif_action=dismiss_all', { method: 'POST' });
                    const data = await res.json();
                    if (data.ok) renderNotificationUI(data);
                }

                // Poll every 15 seconds for newly logged-in customers
                setInterval(async () => {
                    try {
                        const res = await fetch('?ajax_notif_action=poll');
                        const data = await res.json();
                        if (data.ok) renderNotificationUI(data);
                    } catch (e) {}
                }, 15000);

                // Close notification dropdown when clicking outside
                document.addEventListener('click', function(e) {
                    const dropdown = document.getElementById('notifDropdown');
                    const bellBtn = document.getElementById('notifBellBtn');
                    if (dropdown && bellBtn && !dropdown.contains(e.target) && !bellBtn.contains(e.target)) {
                        dropdown.classList.add('hidden');
                    }
                });
            </script>

            <!-- Main Page Content Container -->
            <main class="flex-1 px-4 sm:px-8 pt-6 pb-10 min-w-0">