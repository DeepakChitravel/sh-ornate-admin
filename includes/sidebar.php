<?php
// C:\xampp\htdocs\sh-ornate-admin\includes\sidebar.php
$currentPage = basename($_SERVER['PHP_SELF']);

/**
 * Compute newly arrived counts for Sidebar items (Rental Bookings, Sales Orders, Customers, Customisations, Returns)
 * Automatically marks the currently visited page as seen up to its latest ID.
 */
$sidebarNewCounts = [
    'rentals.php'        => 0,
    'sales.php'          => 0,
    'customers.php'      => 0,
    'customisations.php' => 0,
    'returns.php'        => 0,
];

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `admin_sidebar_seen` (
                `admin_id` INT(11) NOT NULL,
                `section_key` VARCHAR(60) NOT NULL,
                `last_seen_id` INT(11) NOT NULL DEFAULT 0,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`admin_id`, `section_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $currAdminId = (int)($adminId ?? $_SESSION['admin_id'] ?? 1);

        // Map sidebar pages to their primary tables
        $sectionTableMap = [
            'rentals.php'        => ['rental_bookings', 'rental_orders', 'rentals'],
            'sales.php'          => ['sales_orders', 'orders'],
            'customers.php'      => ['customers'],
            'customisations.php' => ['custom_requests', 'customisations', 'custom_orders'],
            'returns.php'        => ['rental_returns', 'returns'],
        ];

        $seenRows = $pdo->prepare("SELECT section_key, last_seen_id FROM `admin_sidebar_seen` WHERE admin_id = ?");
        $seenRows->execute([$currAdminId]);
        $seenMap = $seenRows->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($sectionTableMap as $pageFile => $candidateTables) {
            $resolvedTable = null;
            foreach ($candidateTables as $tbl) {
                if ($pdo->query("SHOW TABLES LIKE '$tbl'")->fetchColumn()) {
                    $resolvedTable = $tbl;
                    break;
                }
            }
            if (!$resolvedTable) continue;

            $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `$resolvedTable`")->fetchColumn();

            // First-time baseline initialization so existing historical rows don't flood as "new"
            if (!isset($seenMap[$pageFile])) {
                $initSeen = ($currentPage === $pageFile) ? $maxId : max(0, $maxId - 1);
                // If table has rows created today, show today's rows on initial setup
                $cols = $pdo->query("SHOW COLUMNS FROM `$resolvedTable`")->fetchAll(PDO::FETCH_COLUMN);
                if ($currentPage !== $pageFile && in_array('created_at', $cols, true)) {
                    $minTodayId = $pdo->query("SELECT MIN(id) FROM `$resolvedTable` WHERE DATE(created_at) = CURDATE()")->fetchColumn();
                    if ($minTodayId !== false && $minTodayId !== null) {
                        $initSeen = max(0, (int)$minTodayId - 1);
                    } else {
                        $initSeen = $maxId;
                    }
                }
                $pdo->prepare("INSERT INTO `admin_sidebar_seen` (admin_id, section_key, last_seen_id) VALUES (?, ?, ?)")
                    ->execute([$currAdminId, $pageFile, $initSeen]);
                $seenMap[$pageFile] = $initSeen;
            }

            // If Admin is currently viewing this page, update `last_seen_id` to `maxId`
            if ($currentPage === $pageFile) {
                if ($maxId > (int)$seenMap[$pageFile]) {
                    $pdo->prepare("UPDATE `admin_sidebar_seen` SET last_seen_id = ? WHERE admin_id = ? AND section_key = ?")
                        ->execute([$maxId, $currAdminId, $pageFile]);
                }
                $sidebarNewCounts[$pageFile] = 0;
            } else {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `$resolvedTable` WHERE id > ?");
                $cntStmt->execute([(int)$seenMap[$pageFile]]);
                $sidebarNewCounts[$pageFile] = (int)$cntStmt->fetchColumn();
            }
        }
    } catch (Throwable $e) {}
}

$menuItems = [
    [
        'file'  => 'index.php',
        'label' => 'Dashboard',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>'
    ],
    [
        'file'  => 'categories.php',
        'label' => 'Categories',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/>'
    ],
    [
        'file'  => 'occasions.php',
        'label' => 'Attributes & Filters',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/>'
    ],
    [
        'file'  => 'products.php',
        'label' => 'Jewellery Catalogue',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 3l3.09 6.26L22 10.27l-5 4.87 1.18 6.88L12 18.77l-6.18 3.25L7 15.14 2 10.27l6.91-1.01L12 3z"/>'
    ],
    [
        'file'  => 'inventory.php',
        'label' => 'Physical Units',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>'
    ],
    [
        'file'  => 'rentals.php',
        'label' => 'Rental Calendar',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>'
    ],
    [
        'file'  => 'sales.php',
        'label' => 'Sales Orders',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z"/>'
    ],
    [
        'file'  => 'customer_activity.php',
        'label' => 'Customer Activity',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/>'
    ],
    [
        'file'  => 'promotions.php',
        'label' => 'Offers & Gifts',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 8v13m0-13V6a2 2 0 112 2h-2zm0 0V5.5A2.5 2.5 0 109.5 8H12zm-7 4h14M5 12a2 2 0 110-4h14a2 2 0 110 4M5 12v7a2 2 0 002 2h10a2 2 0 002-2v-7"/>'
    ],
    [
        'file'  => 'customers.php',
        'label' => 'Customers',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>'
    ],
    [
        'file'  => 'cms.php',
        'label' => 'CMS & Reviews',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"/>'
    ],
    [
        'file'  => 'reports.php',
        'label' => 'Reports',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>'
    ],
    [
        'file'  => 'settings.php',
        'label' => 'Settings',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>'
    ],
];
?>

<aside id="adminSidebar"
       class="fixed inset-y-0 left-0 z-50 w-64 bg-[#F8FAFC] border-r border-slate-200/80 flex flex-col shrink-0 h-screen overflow-y-auto transform -translate-x-full transition-transform duration-200 ease-in-out lg:sticky lg:top-0 lg:translate-x-0 lg:z-40">
    <!-- Brand Header + Mobile Close Button -->
    <div class="sticky top-0 z-10 bg-[#F8FAFC]/95 backdrop-blur-xs h-16 sm:h-20 px-6 flex items-center justify-between gap-3 border-b border-slate-200/50 lg:border-none shrink-0">
        <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-peacockBlue flex items-center justify-center shadow-sm shrink-0">
                <span class="text-champagneGold font-serif font-bold text-base">SH</span>
            </div>
            <div>
                <span class="block text-base font-bold tracking-wider text-peacockBlue leading-none">SH ORNATE</span>
                <span class="block text-[10px] tracking-[0.2em] text-peacockGreen font-semibold uppercase mt-1">Beyond Adornment</span>
            </div>
        </div>

        <button type="button" onclick="toggleAdminSidebar(false)"
                aria-label="Close Navigation"
                class="lg:hidden p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 transition">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
            </svg>
        </button>
    </div>

    <!-- Navigation Menu -->
    <nav class="mt-2 pb-6 space-y-0.5 pr-3">
        <?php foreach ($menuItems as $item):
            $isActive = ($currentPage === $item['file']);
            $newBadgeCount = $sidebarNewCounts[$item['file']] ?? 0;
        ?>
            <a href="<?= $item['file'] ?>"
               class="group flex items-center justify-between gap-2 px-6 py-2.5 text-[13px] transition-all relative
                      <?= $isActive
                          ? 'border-l-4 border-peacockBlue bg-white text-peacockBlue font-semibold shadow-[0_2px_10px_rgba(11,79,108,0.05)] rounded-r-xl'
                          : 'border-l-4 border-transparent text-slate-400 hover:text-peacockBlue hover:bg-white/60 font-medium rounded-r-xl' ?>">
                <span class="flex items-center gap-3.5 min-w-0">
                    <svg class="w-[18px] h-[18px] shrink-0 <?= $isActive ? 'text-peacockBlue' : 'text-slate-400 group-hover:text-peacockBlue' ?>"
                         fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <?= $item['icon'] ?>
                    </svg>
                    <span class="truncate"><?= $item['label'] ?></span>
                </span>

                <?php if ($newBadgeCount > 0): ?>
                    <span class="shrink-0 inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-600 text-white shadow-2xs">
                        +<?= $newBadgeCount ?> New
                    </span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>