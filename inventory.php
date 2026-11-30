<?php
// C:\xampp\htdocs\sh-ornate-admin\inventory.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Ensure upload directory exists
$uploadDir = __DIR__ . '/uploads/products/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// Helper: Handle Unit Image Upload
function handleUnitImageUpload(string $fieldName, string $uploadDir, string $fallbackUrl = ''): string {
    if (!empty($_FILES[$fieldName]['name']) && $_FILES[$fieldName]['error'] === UPLOAD_ERR_OK) {
        $ext     = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $allowed, true)) {
            $newName = 'unit_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES[$fieldName]['tmp_name'], $uploadDir . $newName)) {
                return 'uploads/products/' . $newName;
            }
        }
    }
    return $fallbackUrl;
}

// Ensure product_units table & custom name/image columns exist
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `product_units` (
      `id` INT(11) NOT NULL AUTO_INCREMENT,
      `product_id` INT(11) NOT NULL,
      `unit_code` VARCHAR(50) NOT NULL,
      `unit_name` VARCHAR(255) NULL,
      `unit_image` VARCHAR(255) NULL,
      `condition_status` ENUM('Good', 'Needs Polishing', 'Damaged', 'Under Repair') NOT NULL DEFAULT 'Good',
      `cleanliness_status` ENUM('Clean & Ready', 'Sanitizing', 'Needs Cleaning') NOT NULL DEFAULT 'Clean & Ready',
      `notes` TEXT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uk_unit_code` (`unit_code`),
      KEY `idx_product_id` (`product_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pdo->exec("
    ALTER TABLE `product_units`
        ADD COLUMN IF NOT EXISTS `unit_name` VARCHAR(255) NULL AFTER `unit_code`,
        ADD COLUMN IF NOT EXISTS `unit_image` VARCHAR(255) NULL AFTER `unit_name`
");

$toastData = null;

// 1. BULK ADD PHYSICAL SETS (e.g., Add 4 Sets -> SKU-U01 .. SKU-U04)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_units'])) {
    $productId      = (int)($_POST['product_id'] ?? 0);
    $qtyToAdd       = max(1, min(50, (int)($_POST['unit_qty'] ?? 1)));
    $customUnitName = trim($_POST['unit_name'] ?? '');
    $initNotes      = trim($_POST['notes'] ?? '');

    if ($productId > 0) {
        $prodStmt = $pdo->prepare("SELECT id, sku, title, image_url FROM products WHERE id = ?");
        $prodStmt->execute([$productId]);
        $prod = $prodStmt->fetch();

        if ($prod) {
            $baseSku       = !empty($prod['sku']) ? $prod['sku'] : ('SHO-' . str_pad((string)$prod['id'], 4, '0', STR_PAD_LEFT));
            $parentTitle   = $prod['title'] ?? 'Jewellery Set';
            $unitImagePath = handleUnitImageUpload('unit_image', $uploadDir, $prod['image_url'] ?? '');
            $existingCount = (int)$pdo->query("SELECT COUNT(*) FROM product_units WHERE product_id = $productId")->fetchColumn();

            $insertStmt = $pdo->prepare("
                INSERT INTO product_units (product_id, unit_code, unit_name, unit_image, condition_status, cleanliness_status, notes)
                VALUES (?, ?, ?, ?, 'Good', 'Clean & Ready', ?)
            ");

            $created = 0;
            $seq     = $existingCount + 1;
            while ($created < $qtyToAdd) {
                $unitCode = $baseSku . '-U' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
                $check    = $pdo->prepare("SELECT id FROM product_units WHERE unit_code = ?");
                $check->execute([$unitCode]);
                if (!$check->fetch()) {
                    $finalName = $customUnitName !== ''
                        ? ($qtyToAdd > 1 ? $customUnitName . ' #' . $seq : $customUnitName)
                        : ($parentTitle . ' - Set ' . $seq);

                    $insertStmt->execute([$productId, $unitCode, $finalName, $unitImagePath, $initNotes]);
                    $created++;
                }
                $seq++;
            }

            // Sync stock_qty on parent product
            $totalUnits = (int)$pdo->query("SELECT COUNT(*) FROM product_units WHERE product_id = $productId")->fetchColumn();
            $pdo->prepare("UPDATE products SET stock_qty = ? WHERE id = ?")->execute([$totalUnits, $productId]);

            if (function_exists('logAdminAction')) {
                logAdminAction($pdo, $adminId ?? 0, 'UNITS_ADDED', "Added $qtyToAdd physical sets for {$parentTitle} ($baseSku)");
            }
            $toastData = ['type' => 'success', 'text' => "$qtyToAdd physical set(s) generated for {$parentTitle}."];
        }
    }
}

// 2. UPDATE SINGLE PHYSICAL UNIT (CUSTOM NAME, PHOTO, STATUS & NOTES)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_unit'])) {
    $unitId        = (int)($_POST['unit_id'] ?? 0);
    $unitName      = trim($_POST['unit_name'] ?? '');
    $existingImage = trim($_POST['existing_unit_image'] ?? '');
    $unitImage     = handleUnitImageUpload('unit_image', $uploadDir, $existingImage);
    $cleanStatus   = $_POST['cleanliness_status'] ?? 'Clean & Ready';
    $condStatus    = $_POST['condition_status'] ?? 'Good';
    $notes         = trim($_POST['notes'] ?? '');

    if ($unitId > 0) {
        $stmt = $pdo->prepare("
            UPDATE product_units
            SET unit_name = ?, unit_image = ?, cleanliness_status = ?, condition_status = ?, notes = ?
            WHERE id = ?
        ");
        $stmt->execute([$unitName, $unitImage, $cleanStatus, $condStatus, $notes, $unitId]);
        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'UNIT_UPDATED', "Updated Unit #$unitId ($cleanStatus / $condStatus)");
        }
        $toastData = ['type' => 'success', 'text' => 'Physical set updated successfully.'];
    }
}

// 3. DELETE SINGLE PHYSICAL UNIT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_unit'])) {
    $unitId    = (int)($_POST['unit_id'] ?? 0);
    $productId = (int)($_POST['product_id'] ?? 0);

    if ($unitId > 0) {
        $pdo->prepare("DELETE FROM product_units WHERE id = ?")->execute([$unitId]);
        if ($productId > 0) {
            $totalUnits = (int)$pdo->query("SELECT COUNT(*) FROM product_units WHERE product_id = $productId")->fetchColumn();
            $pdo->prepare("UPDATE products SET stock_qty = ? WHERE id = ?")->execute([$totalUnits, $productId]);
        }
        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'UNIT_DELETED', "Removed Unit #$unitId");
        }
        $toastData = ['type' => 'success', 'text' => 'Physical set deleted permanently.'];
    }
}

// 4. BULK DELETE PHYSICAL UNITS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_units'])) {
    $selectedIds  = $_POST['selected_units'] ?? [];
    $deletedCount = 0;
    $affectedProducts = [];

    if (is_array($selectedIds) && !empty($selectedIds)) {
        try {
            $pdo->beginTransaction();
            $findStmt = $pdo->prepare("SELECT product_id FROM product_units WHERE id = ?");
            $delStmt  = $pdo->prepare("DELETE FROM product_units WHERE id = ?");

            foreach ($selectedIds as $rawId) {
                $uid = (int)$rawId;
                if ($uid <= 0) continue;
                $findStmt->execute([$uid]);
                $pid = (int)$findStmt->fetchColumn();
                $delStmt->execute([$uid]);
                if ($delStmt->rowCount() > 0) {
                    $deletedCount++;
                    if ($pid > 0) $affectedProducts[$pid] = true;
                }
            }

            foreach (array_keys($affectedProducts) as $pid) {
                $totalUnits = (int)$pdo->query("SELECT COUNT(*) FROM product_units WHERE product_id = $pid")->fetchColumn();
                $pdo->prepare("UPDATE products SET stock_qty = ? WHERE id = ?")->execute([$totalUnits, $pid]);
            }

            $pdo->commit();
            if ($deletedCount > 0) {
                if (function_exists('logAdminAction')) {
                    logAdminAction($pdo, $adminId ?? 0, 'BULK_UNITS_DELETED', "Bulk deleted $deletedCount physical sets");
                }
                $toastData = ['type' => 'success', 'text' => "$deletedCount selected physical set(s) deleted."];
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $toastData = ['type' => 'error', 'text' => 'Bulk delete failed: ' . $e->getMessage()];
        }
    }
}

// OPTIONAL INITIAL URL FILTERS
$filterProductId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
$initSearch      = trim((string)($_GET['q'] ?? ''));
$initClean       = trim((string)($_GET['clean'] ?? ''));
$initReady       = trim((string)($_GET['ready'] ?? ''));
$initPerPage     = max(5, min(100, (int)($_GET['limit'] ?? 15)));
$initPage        = max(1, (int)($_GET['page'] ?? 1));

// FETCH ALL RENTAL PRODUCTS FOR PARENT SEARCH & FILTER DROPDOWNS
$rentalProducts = $pdo->query("
    SELECT id, sku, title, stock_qty, image_url
    FROM products
    WHERE listing_type = 'rental'
    ORDER BY title ASC
")->fetchAll(PDO::FETCH_ASSOC);

// FETCH ALL PHYSICAL UNITS (CLIENT-SIDE FILTERING & PAGINATION FOR ZERO RELOAD)
$sql = "
    SELECT pu.*,
           COALESCE(NULLIF(pu.unit_name, ''), p.title, 'Untitled Jewellery') AS display_name,
           COALESCE(p.title, 'Untitled Jewellery') AS parent_title,
           COALESCE(p.sku, CONCAT('SHO-', LPAD(p.id, 4, '0'))) AS product_sku,
           p.description AS set_components,
           COALESCE(NULLIF(pu.unit_image, ''), p.image_url) AS display_image
    FROM product_units pu
    INNER JOIN products p ON pu.product_id = p.id
    ORDER BY p.id DESC, pu.unit_code ASC
";
$units = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// KPI COUNTS
$totalUnitsCount = count($units);
$readyUnitsCount = 0;
$sanitizingCount = 0;
$blockedCount    = 0;
foreach ($units as $uRow) {
    $isR = ($uRow['cleanliness_status'] === 'Clean & Ready' && $uRow['condition_status'] === 'Good');
    if ($isR) $readyUnitsCount++;
    else $blockedCount++;
    if ($uRow['cleanliness_status'] === 'Sanitizing') $sanitizingCount++;
}

require_once __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

<style>
@keyframes toastSlideIn {
    from { opacity: 0; transform: translateX(30px); }
    to   { opacity: 1; transform: translateX(0); }
}
@keyframes modalBackdropFade {
    from { opacity: 0; }
    to   { opacity: 1; }
}
@keyframes modalCardPop {
    from { opacity: 0; transform: translateY(14px) scale(0.96); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.animate-toast-in {
    animation: toastSlideIn 0.25s ease-out forwards;
}
#addUnitsModal:not(.hidden),
#editUnitModal:not(.hidden),
#deleteUnitConfirmModal:not(.hidden),
#mobileInvFilterModal:not(.hidden) {
    animation: modalBackdropFade 0.18s ease-out forwards;
}
#addUnitsModal:not(.hidden) > div,
#editUnitModal:not(.hidden) > div,
#deleteUnitConfirmModal:not(.hidden) > div,
#mobileInvFilterModal:not(.hidden) > div {
    animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
.drop-zone-active {
    border-color: #0F766E !important;
    background-color: #F0FDFA !important;
}
</style>

<!-- TOP-RIGHT FLOATING TOAST CONTAINER -->
<div id="adminToastContainer" class="fixed top-5 right-5 z-[9999] flex flex-col gap-2.5 max-w-sm w-full pointer-events-none"></div>

<div class="space-y-4">
    <!-- PAGE HEADER & ACTIONS -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-lg sm:text-xl font-bold text-slate-800">Physical Inventory & Readiness</h1>
            <p class="text-xs text-slate-500 mt-0.5">Track each individual jewellery box/set, custom set photo, cleaning state, and damage notes before dispatch.</p>
        </div>

        <div class="flex items-center gap-2">
            <button type="button" onclick="openAddUnitsModal(invFilterState.productId)"
                    class="inline-flex items-center gap-1.5 bg-peacockGreen hover:bg-peacockBlue text-white text-xs font-semibold px-4 py-2.5 rounded-xl shadow-xs transition cursor-pointer">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                <span>Add Physical Sets</span>
            </button>
        </div>
    </div>

    <!-- COMPACT KPI SUMMARY CARDS -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3">
        <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Total Physical Sets</span>
            <div class="text-lg sm:text-xl font-bold text-slate-800 mt-0.5"><?= number_format($totalUnitsCount) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 rounded-xl border border-teal-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Ready to Rent</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5"><?= number_format($readyUnitsCount) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 rounded-xl border border-amber-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Sanitizing</span>
            <div class="text-lg sm:text-xl font-bold text-amber-600 mt-0.5"><?= number_format($sanitizingCount) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 rounded-xl border border-rose-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Blocked / Needs Care</span>
            <div class="text-lg sm:text-xl font-bold text-rose-600 mt-0.5"><?= number_format($blockedCount) ?></div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MAIN PHYSICAL UNITS CONTAINER                                         -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <!-- CARD HEADER BAR -->
        <div class="px-4 sm:px-6 py-3 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <h3 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Physical Jewellery Sets</h3>
                <span id="invVisibleCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= $totalUnitsCount ?> sets)</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- BULK DELETE BUTTON -->
                <button type="button" id="bulkDeleteUnitsBtn" onclick="openBulkDeleteUnitsConfirmModal()"
                        class="hidden items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                    <span class="hidden sm:inline">Delete</span>
                    <span>(<span id="selectedUnitsCount">0</span>)</span>
                </button>

                <!-- MOBILE SEARCH BUTTON (< lg) -->
                <button type="button" onclick="toggleMobileInvSearch()"
                    title="Search Sets"
                    class="lg:hidden w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </button>

                <!-- MOBILE FILTER BUTTON (< lg) -->
                <button type="button" onclick="openMobileInvFilterModal()"
                    title="Filter Sets"
                    class="lg:hidden relative w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span id="mobileInvFilterBadge" class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold items-center justify-center">0</span>
                </button>

                <!-- LIVE RESET FILTERS BUTTON -->
                <button type="button" id="resetInvFiltersBtn" onclick="resetAllInvFilters()"
                    class="hidden items-center gap-1 text-xs font-semibold text-rose-700 hover:underline px-2 cursor-pointer">
                    <i class="bi bi-x-circle"></i> Reset
                </button>
            </div>
        </div>

        <!-- MOBILE EXPANDABLE AUTO-SEARCH BAR (< lg ONLY) -->
        <div id="mobileInvSearchBar" class="<?= $initSearch !== '' ? '' : 'hidden' ?> lg:hidden px-4 py-2 bg-slate-50 border-b border-slate-200/80">
            <div class="relative flex items-center">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input type="search" id="mobileInvSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                    oninput="syncAndFilterInv('q', this.value)"
                    placeholder="Search Unit ID, Set Name, Parent Jewellery, Notes..."
                    class="w-full pl-9 pr-8 py-1.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                <button type="button" id="mobileInvSearchClearBtn" onclick="syncAndFilterInv('q', '')"
                    class="<?= $initSearch !== '' ? '' : 'hidden' ?> absolute right-2.5 top-1/2 -translate-y-1/2 w-5 h-5 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
            </div>
        </div>

        <!-- DESKTOP AUTO-FILTER BAR (STRICTLY HIDDEN ON MOBILE) -->
        <div class="hidden lg:block px-6 py-3 bg-slate-50/60 border-b border-slate-100">
            <div class="grid grid-cols-12 gap-2.5 text-xs">
                <!-- Search Input -->
                <div class="col-span-3 relative">
                    <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                    <input type="text" id="desktopInvSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                        oninput="syncAndFilterInv('q', this.value)"
                        placeholder="Search Unit ID, Set Name, Notes..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                </div>

                <!-- Searchable Parent Jewellery Filter -->
                <div class="col-span-3 relative" id="desktopParentFilterWrap">
                    <button type="button" onclick="toggleParentDropdown('desktop')"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-left flex items-center justify-between gap-2 focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <span id="desktopParentFilterLabel" class="truncate text-slate-700 font-medium">All Parent Jewellery</span>
                        <i class="bi bi-chevron-down text-[10px] text-slate-400 shrink-0"></i>
                    </button>

                    <div id="desktopParentFilterMenu" class="hidden absolute left-0 right-0 mt-1.5 bg-white rounded-xl shadow-xl border border-slate-200 z-40 overflow-hidden">
                        <div class="p-2 border-b border-slate-100 bg-slate-50">
                            <input type="text" id="desktopParentSearchBox" oninput="filterParentOptionList('desktop', this.value)"
                                placeholder="Type parent name or SKU..."
                                class="w-full px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                        </div>
                        <div id="desktopParentOptions" class="max-h-56 overflow-y-auto divide-y divide-slate-50">
                            <button type="button" data-search="all parent jewellery" onclick="selectParentFilter('desktop', 0, 'All Parent Jewellery')"
                                class="parent-opt-desktop w-full px-3 py-2 text-left text-xs font-semibold text-peacockGreen hover:bg-teal-50/70 transition cursor-pointer">
                                All Parent Jewellery
                            </button>
                            <?php foreach ($rentalProducts as $rp):
                                $rpSku = $rp['sku'] ?: ('SHO-' . $rp['id']);
                                $rpLabel = $rp['title'] . ' (' . $rpSku . ')';
                            ?>
                                <button type="button"
                                    data-search="<?= htmlspecialchars(strtolower($rpLabel), ENT_QUOTES, 'UTF-8') ?>"
                                    onclick="selectParentFilter('desktop', <?= (int)$rp['id'] ?>, <?= htmlspecialchars(json_encode($rpLabel), ENT_QUOTES, 'UTF-8') ?>)"
                                    class="parent-opt-desktop w-full px-3 py-2 text-left text-xs text-slate-700 hover:bg-slate-50 transition truncate cursor-pointer">
                                    <?= htmlspecialchars($rp['title']) ?> <span class="text-slate-400 font-mono text-[10px]">(<?= htmlspecialchars($rpSku) ?>)</span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Cleaning Status Filter -->
                <div class="col-span-2">
                    <select id="desktopInvCleanSelect" onchange="syncAndFilterInv('clean', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="">All Cleaning States</option>
                        <option value="Clean & Ready" <?= $initClean === 'Clean & Ready' ? 'selected' : '' ?>>Clean & Ready</option>
                        <option value="Sanitizing" <?= $initClean === 'Sanitizing' ? 'selected' : '' ?>>Sanitizing</option>
                        <option value="Needs Cleaning" <?= $initClean === 'Needs Cleaning' ? 'selected' : '' ?>>Needs Cleaning</option>
                    </select>
                </div>

                <!-- Readiness Gate Filter -->
                <div class="col-span-2">
                    <select id="desktopInvReadySelect" onchange="syncAndFilterInv('ready', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="">All Readiness Gates</option>
                        <option value="ready" <?= $initReady === 'ready' ? 'selected' : '' ?>>Ready to Rent</option>
                        <option value="blocked" <?= $initReady === 'blocked' ? 'selected' : '' ?>>Blocked / Needs Care</option>
                    </select>
                </div>

                <!-- Items Per Page -->
                <div class="col-span-2">
                    <select id="desktopInvLimitSelect" onchange="syncAndFilterInv('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>" <?= $initPerPage === $lim ? 'selected' : '' ?>>Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- HIDDEN SINGLE DELETE FORM -->
        <form id="singleDeleteUnitForm" method="POST" action="inventory.php" class="hidden">
            <input type="hidden" name="delete_unit" value="1">
            <input type="hidden" name="unit_id" id="singleDelUnitId">
            <input type="hidden" name="product_id" id="singleDelUnitProdId">
        </form>

        <!-- HIDDEN BULK DELETE FORM -->
        <form id="bulkDeleteUnitsForm" method="POST" action="inventory.php" class="hidden">
            <input type="hidden" name="bulk_delete_units" value="1">
            <div id="bulkDeleteUnitsInputs"></div>
        </form>

        <!-- MOBILE SINGLE-ROW LIST (< md) -->
        <div id="invMobileList" class="md:hidden divide-y divide-slate-100">
            <?php foreach ($units as $idx => $u):
                $isReady = ($u['cleanliness_status'] === 'Clean & Ready' && $u['condition_status'] === 'Good');
                $jsonUnit = htmlspecialchars(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                $searchHaystack = strtolower(
                    ($u['unit_code'] ?? '') . ' ' .
                    ($u['display_name'] ?? '') . ' ' .
                    ($u['parent_title'] ?? '') . ' ' .
                    ($u['product_sku'] ?? '') . ' ' .
                    ($u['condition_status'] ?? '') . ' ' .
                    ($u['notes'] ?? '')
                );
            ?>
                <div data-idx="<?= $idx ?>"
                     data-product-id="<?= (int)$u['product_id'] ?>"
                     data-clean="<?= htmlspecialchars($u['cleanliness_status']) ?>"
                     data-ready="<?= $isReady ? 'ready' : 'blocked' ?>"
                     data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                     class="inv-unit-item px-3 py-2.5 flex items-center gap-2.5 text-xs">
                    <input type="checkbox" value="<?= (int)$u['id'] ?>"
                           class="unit-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen shrink-0">

                    <?php if (!empty($u['display_image'])): ?>
                        <img src="<?= htmlspecialchars($u['display_image']) ?>" alt=""
                             class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0"
                             onclick='openEditUnitModal(<?= $jsonUnit ?>)'>
                    <?php else: ?>
                        <div class="w-10 h-10 rounded-xl bg-teal-50 text-peacockGreen flex items-center justify-center font-bold text-xs shrink-0"
                             onclick='openEditUnitModal(<?= $jsonUnit ?>)'>SH</div>
                    <?php endif; ?>

                    <div class="min-w-0 flex-1" onclick='openEditUnitModal(<?= $jsonUnit ?>)'>
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-800 font-mono font-bold text-[10px] shrink-0">
                                <?= htmlspecialchars($u['unit_code']) ?>
                            </span>
                            <span class="font-bold text-slate-800 truncate"><?= htmlspecialchars($u['display_name']) ?></span>
                        </div>
                        <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                            <span class="font-semibold <?= $isReady ? 'text-peacockGreen' : 'text-rose-600' ?>">
                                <?= $isReady ? 'Ready' : 'Blocked' ?>
                            </span>
                            <span>•</span>
                            <span><?= htmlspecialchars($u['cleanliness_status']) ?></span>
                            <span>•</span>
                            <span class="truncate"><?= htmlspecialchars($u['parent_title']) ?></span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button" onclick='openEditUnitModal(<?= $jsonUnit ?>)'
                                title="Inspect / Update"
                                class="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                            </svg>
                        </button>
                        <button type="button" onclick="openSingleDeleteUnitConfirmModal(<?= (int)$u['id'] ?>, <?= (int)$u['product_id'] ?>, '<?= htmlspecialchars(addslashes($u['unit_code'])) ?>')"
                                title="Delete Set"
                                class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                            </svg>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- DESKTOP & TABLET TABLE VIEW (md+) -->
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/70">
                        <th class="py-3.5 pl-6 pr-2 w-10">
                            <input type="checkbox" id="selectAllUnitsCheckbox"
                                   class="w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer"
                                   title="Select All on This Page">
                        </th>
                        <th class="py-3.5 px-3">Unique Unit ID</th>
                        <th class="py-3.5 px-3">Jewellery Set & Components</th>
                        <th class="py-3.5 px-3">Cleaning Status</th>
                        <th class="py-3.5 px-3">Readiness Gate</th>
                        <th class="py-3.5 px-3">Condition / Damage Notes</th>
                        <th class="py-3.5 pl-3 pr-6 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($units as $idx => $u):
                        $isReady = ($u['cleanliness_status'] === 'Clean & Ready' && $u['condition_status'] === 'Good');
                        $cleanBadge = match($u['cleanliness_status']) {
                            'Clean & Ready'  => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                            'Sanitizing'     => 'bg-amber-50 text-amber-700 border-amber-200',
                            default          => 'bg-red-50 text-red-700 border-red-200',
                        };
                        $jsonUnit = htmlspecialchars(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                        $searchHaystack = strtolower(
                            ($u['unit_code'] ?? '') . ' ' .
                            ($u['display_name'] ?? '') . ' ' .
                            ($u['parent_title'] ?? '') . ' ' .
                            ($u['product_sku'] ?? '') . ' ' .
                            ($u['condition_status'] ?? '') . ' ' .
                            ($u['notes'] ?? '')
                        );
                    ?>
                    <tr data-idx="<?= $idx ?>"
                        data-product-id="<?= (int)$u['product_id'] ?>"
                        data-clean="<?= htmlspecialchars($u['cleanliness_status']) ?>"
                        data-ready="<?= $isReady ? 'ready' : 'blocked' ?>"
                        data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                        class="inv-unit-row hover:bg-slate-50/80 transition">
                        <td class="py-3.5 pl-6 pr-2 align-middle">
                            <input type="checkbox" value="<?= (int)$u['id'] ?>"
                                   class="unit-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer">
                        </td>

                        <!-- Unique Unit ID -->
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-800 font-mono font-bold text-[11px]">
                                <?= htmlspecialchars($u['unit_code']) ?>
                            </span>
                        </td>

                        <!-- Jewellery Set & Components -->
                        <td class="py-3.5 px-3 max-w-xs">
                            <div class="flex items-center gap-3">
                                <?php if (!empty($u['display_image'])): ?>
                                    <img src="<?= htmlspecialchars($u['display_image']) ?>" alt=""
                                         class="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0">
                                <?php else: ?>
                                    <div class="w-11 h-11 rounded-xl bg-teal-50 text-peacockGreen flex items-center justify-center font-bold text-xs shrink-0">SH</div>
                                <?php endif; ?>
                                <div>
                                    <div class="font-semibold text-slate-800 text-[13px]"><?= htmlspecialchars($u['display_name']) ?></div>
                                    <?php if ($u['display_name'] !== $u['parent_title']): ?>
                                        <div class="text-[10px] font-medium text-peacockGreen">Parent: <?= htmlspecialchars($u['parent_title']) ?></div>
                                    <?php endif; ?>
                                    <div class="text-[11px] text-slate-400 line-clamp-1">
                                        <?= strip_tags($u['set_components'] ?: 'Standard complete jewellery set') ?>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <!-- Cleaning Status -->
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $cleanBadge ?>">
                                <?= htmlspecialchars($u['cleanliness_status']) ?>
                            </span>
                        </td>

                        <!-- Readiness Gate -->
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <?php if ($isReady): ?>
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-teal-50 text-peacockGreen font-bold text-[11px]">
                                    <span class="w-2 h-2 rounded-full bg-peacockGreen"></span>
                                    Ready to Rent
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-rose-50 text-rose-600 font-bold text-[11px]">
                                    <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                                    Blocked (<?= htmlspecialchars($u['condition_status']) ?>)
                                </span>
                            <?php endif; ?>
                        </td>

                        <!-- Condition / Damage Notes -->
                        <td class="py-3.5 px-3 max-w-xs">
                            <span class="font-medium text-slate-700"><?= htmlspecialchars($u['condition_status']) ?></span>
                            <?php if (!empty($u['notes'])): ?>
                                <span class="block text-[11px] text-slate-400 truncate"><?= htmlspecialchars($u['notes']) ?></span>
                            <?php else: ?>
                                <span class="block text-[11px] text-slate-400">No damage notes</span>
                            <?php endif; ?>
                        </td>

                        <!-- Action -->
                        <td class="py-3.5 pl-3 pr-6 text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button"
                                        onclick='openEditUnitModal(<?= $jsonUnit ?>)'
                                        class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 hover:border-peacockBlue hover:text-peacockBlue font-semibold text-[11px] transition cursor-pointer">
                                    Inspect / Update
                                </button>
                                <button type="button"
                                        onclick="openSingleDeleteUnitConfirmModal(<?= (int)$u['id'] ?>, <?= (int)$u['product_id'] ?>, '<?= htmlspecialchars(addslashes($u['unit_code'])) ?>')"
                                        title="Remove Set"
                                        class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition cursor-pointer">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                    </svg>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- EMPTY STATE -->
        <div id="invEmptyState" class="<?= empty($units) ? '' : 'hidden' ?> py-12 px-4 text-center text-slate-400 text-xs">
            <i class="bi bi-box-seam text-2xl text-slate-300 block mb-1.5"></i>
            No physical sets found matching your filter. Click <strong>+ Add Physical Sets</strong> above to generate unit IDs.
        </div>

        <!-- LIVE CLIENT-SIDE PAGINATION BAR -->
        <div id="invPaginationBar" class="hidden px-4 sm:px-6 py-3 bg-slate-50/70 border-t border-slate-100 flex-wrap items-center justify-between gap-3 text-xs">
            <span id="invPaginationInfo" class="text-slate-500 font-medium"></span>
            <div id="invPaginationButtons" class="flex flex-wrap items-center gap-1"></div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: DELETE CONFIRMATION (SINGLE & BULK — NO BROWSER ALERT)   -->
<!-- ===================================================================== -->
<div id="deleteUnitConfirmModal" class="hidden fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 id="delUnitConfirmHeading" class="text-base font-bold text-slate-800">Delete Physical Set?</h3>
        <p id="delUnitConfirmBody" class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to permanently remove this physical jewellery set? Stock count on the parent product will be updated automatically.
        </p>
        <div class="mt-5 flex items-center justify-center gap-3 text-xs">
            <button type="button" onclick="closeDeleteUnitConfirmModal()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition cursor-pointer">
                Cancel
            </button>
            <button type="button" id="delUnitConfirmProceedBtn"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition cursor-pointer">
                Yes, Delete
            </button>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MOBILE AUTO-FILTER DRAWER / POPUP (< lg ONLY)                         -->
<!-- ===================================================================== -->
<div id="mobileInvFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div class="px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockGreen" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 class="text-sm font-bold text-peacockGreen">Filter Physical Sets (Auto-Applied)</h3>
            </div>
            <button type="button" onclick="closeMobileInvFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <!-- Searchable Parent Jewellery Filter (Mobile) -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Parent Jewellery Set</label>
                <input type="text" id="mobileParentSearchBox" oninput="filterParentOptionList('mobile', this.value)"
                    placeholder="Search parent name or SKU..."
                    class="w-full px-3 py-2 rounded-t-xl border border-slate-200 bg-slate-50 text-xs focus:outline-none focus:border-peacockGreen">
                <div class="max-h-36 overflow-y-auto border border-t-0 border-slate-200 rounded-b-xl divide-y divide-slate-100 bg-white">
                    <button type="button" data-search="all parent jewellery" onclick="selectParentFilter('mobile', 0, 'All Parent Jewellery')"
                        class="parent-opt-mobile w-full px-3 py-2 text-left text-xs font-semibold text-peacockGreen hover:bg-teal-50/70">
                        All Parent Jewellery
                    </button>
                    <?php foreach ($rentalProducts as $rp):
                        $rpSku = $rp['sku'] ?: ('SHO-' . $rp['id']);
                        $rpLabel = $rp['title'] . ' (' . $rpSku . ')';
                    ?>
                        <button type="button"
                            data-search="<?= htmlspecialchars(strtolower($rpLabel), ENT_QUOTES, 'UTF-8') ?>"
                            onclick="selectParentFilter('mobile', <?= (int)$rp['id'] ?>, <?= htmlspecialchars(json_encode($rpLabel), ENT_QUOTES, 'UTF-8') ?>)"
                            class="parent-opt-mobile w-full px-3 py-2 text-left text-xs text-slate-700 hover:bg-slate-50 truncate">
                            <?= htmlspecialchars($rp['title']) ?> (<?= htmlspecialchars($rpSku) ?>)
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Cleaning Status</label>
                    <select id="mobileInvCleanSelect" onchange="syncAndFilterInv('clean', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All States</option>
                        <option value="Clean & Ready">Clean & Ready</option>
                        <option value="Sanitizing">Sanitizing</option>
                        <option value="Needs Cleaning">Needs Cleaning</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Readiness Gate</label>
                    <select id="mobileInvReadySelect" onchange="syncAndFilterInv('ready', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All Gates</option>
                        <option value="ready">Ready to Rent</option>
                        <option value="blocked">Blocked / Needs Care</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                <select id="mobileInvLimitSelect" onchange="syncAndFilterInv('perPage', parseInt(this.value, 10))"
                    class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                    <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                        <option value="<?= $lim ?>">Show <?= $lim ?> / page</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center gap-2.5">
                <button type="button" onclick="resetAllInvFilters(); closeMobileInvFilterModal();"
                    class="flex-1 text-center py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                    Reset All
                </button>
                <button type="button" onclick="closeMobileInvFilterModal()"
                    class="flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition">
                    Done
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 1: ADD PHYSICAL SETS (WITH SEARCHABLE PARENT & DRAG-DROP IMAGE) -->
<!-- ===================================================================== -->
<div id="addUnitsModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[92vh] flex flex-col">
        <div class="px-6 py-4 bg-[#F4FBF9] border-b border-teal-100 flex justify-between items-center shrink-0">
            <h3 class="text-base font-bold text-peacockGreen">Add Physical Jewellery Sets</h3>
            <button type="button" onclick="closeUnitModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold cursor-pointer">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="p-6 overflow-y-auto space-y-4 text-xs" onsubmit="return validateAddUnitForm()">
            <!-- Searchable Parent Jewellery Selector -->
            <div class="relative">
                <label class="block font-semibold text-slate-700 mb-1">Select Rental Jewellery (Parent) *</label>
                <input type="hidden" name="product_id" id="addUnitProductId" required>

                <button type="button" onclick="toggleModalParentPicker()"
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white text-left flex items-center justify-between gap-2 focus:outline-none focus:border-peacockGreen cursor-pointer">
                    <span id="modalParentSelectedLabel" class="truncate text-slate-400">-- Search & Choose Jewellery Set --</span>
                    <i class="bi bi-search text-xs text-slate-400 shrink-0"></i>
                </button>

                <div id="modalParentPickerDropdown" class="hidden absolute left-0 right-0 mt-1.5 bg-white rounded-xl shadow-2xl border border-slate-200 z-50 overflow-hidden">
                    <div class="p-2 bg-slate-50 border-b border-slate-100">
                        <input type="text" id="modalParentSearchInput" oninput="filterModalParentList(this.value)"
                            placeholder="Type jewellery title or SKU..."
                            class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                    </div>
                    <div id="modalParentOptionList" class="max-h-48 overflow-y-auto divide-y divide-slate-100">
                        <?php foreach ($rentalProducts as $rp):
                            $rpSku = $rp['sku'] ?: ('SHO-' . $rp['id']);
                            $rpDisplay = $rp['title'] . ' (' . $rpSku . ')';
                        ?>
                            <button type="button"
                                data-id="<?= (int)$rp['id'] ?>"
                                data-label="<?= htmlspecialchars($rpDisplay, ENT_QUOTES, 'UTF-8') ?>"
                                data-search="<?= htmlspecialchars(strtolower($rpDisplay), ENT_QUOTES, 'UTF-8') ?>"
                                onclick="pickModalParentProduct(<?= (int)$rp['id'] ?>, <?= htmlspecialchars(json_encode($rpDisplay), ENT_QUOTES, 'UTF-8') ?>)"
                                class="modal-parent-opt w-full px-3.5 py-2.5 text-left text-xs hover:bg-teal-50/70 transition flex items-center justify-between gap-2 cursor-pointer">
                                <span class="font-semibold text-slate-800 truncate"><?= htmlspecialchars($rp['title']) ?></span>
                                <span class="text-[10px] font-mono text-peacockGreen bg-teal-50 px-1.5 py-0.5 rounded shrink-0"><?= htmlspecialchars($rpSku) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">How Many Sets? *</label>
                    <input type="number" name="unit_qty" value="1" min="1" max="50" required
                           class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Set Name (Optional)</label>
                    <input type="text" name="unit_name" placeholder="e.g., Ruby Kemp Set"
                           class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
            </div>

            <!-- Drag & Drop Custom Set Photo -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Custom Set Photo (Optional)</label>
                <div id="addDropZone"
                     onclick="document.getElementById('addUnitImageInput').click()"
                     ondragover="handleZoneDragOver(event, 'addDropZone')"
                     ondragleave="handleZoneDragLeave(event, 'addDropZone')"
                     ondrop="handleZoneDrop(event, 'addDropZone', 'addUnitImageInput', 'addUnitPreviewWrap', 'addUnitPreviewImg')"
                     class="border-2 border-dashed border-slate-200 hover:border-peacockGreen rounded-xl p-4 text-center cursor-pointer transition bg-slate-50/60">
                    <input type="file" name="unit_image" id="addUnitImageInput" accept="image/*" class="hidden"
                           onchange="previewDroppedFile(this, 'addUnitPreviewWrap', 'addUnitPreviewImg')">
                    <div id="addUnitPreviewWrap" class="hidden mb-2 flex flex-col items-center">
                        <img id="addUnitPreviewImg" src="" alt="" class="w-16 h-16 rounded-xl object-cover border border-slate-200 shadow-xs">
                        <button type="button" onclick="clearUnitFileInput(event, 'addUnitImageInput', 'addUnitPreviewWrap', 'addUnitPreviewImg')"
                            class="mt-1 text-[10px] text-rose-600 font-semibold hover:underline">Remove photo</button>
                    </div>
                    <i class="bi bi-cloud-arrow-up text-xl text-peacockGreen block"></i>
                    <p class="text-[11px] font-semibold text-slate-700 mt-1">Drag & drop set photo here, or <span class="text-peacockGreen underline">browse</span></p>
                    <p class="text-[10px] text-slate-400 mt-0.5">JPG, PNG, WEBP supported (falls back to parent photo if empty)</p>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Box / Component Notes (Optional)</label>
                <input type="text" name="notes" placeholder="e.g., Box includes choker, jhumkas, tikka & extra dori"
                       class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
            </div>

            <div class="pt-3 border-t border-slate-100 flex justify-end gap-2.5">
                <button type="button" onclick="closeUnitModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold cursor-pointer">Cancel</button>
                <button type="submit" name="add_units" class="bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2 rounded-xl transition cursor-pointer">Generate Sets</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 2: INSPECT / UPDATE SINGLE UNIT (DRAG-DROP PHOTO, STATUS, NOTES)-->
<!-- ===================================================================== -->
<div id="editUnitModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[92vh] flex flex-col">
        <div class="px-6 py-4 bg-[#F2F8FB] border-b border-sky-100 flex justify-between items-center shrink-0">
            <h3 class="text-base font-bold text-peacockBlue">Inspect Physical Set: <span id="editUnitCodeLabel" class="font-mono"></span></h3>
            <button type="button" onclick="closeUnitModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold cursor-pointer">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="p-6 overflow-y-auto space-y-4 text-xs">
            <input type="hidden" name="unit_id" id="editUnitId">
            <input type="hidden" name="existing_unit_image" id="editUnitExistingImg">

            <!-- Drag & Drop Replace Set Photo -->
            <div id="editDropZone"
                 onclick="document.getElementById('editUnitImageInput').click()"
                 ondragover="handleZoneDragOver(event, 'editDropZone')"
                 ondragleave="handleZoneDragLeave(event, 'editDropZone')"
                 ondrop="handleZoneDrop(event, 'editDropZone', 'editUnitImageInput', 'editUnitPreviewWrap', 'editUnitPreviewImg')"
                 class="flex items-center gap-3.5 p-3.5 rounded-xl bg-slate-50 border-2 border-dashed border-slate-200 hover:border-peacockBlue cursor-pointer transition">
                <input type="file" name="unit_image" id="editUnitImageInput" accept="image/*" class="hidden"
                       onchange="previewDroppedFile(this, 'editUnitPreviewWrap', 'editUnitPreviewImg')">
                <div id="editUnitPreviewWrap" class="shrink-0 hidden">
                    <img id="editUnitPreviewImg" src="" alt="" class="w-16 h-16 rounded-xl object-cover border border-slate-200 shadow-xs">
                </div>
                <div class="flex-1 min-w-0">
                    <span class="block font-bold text-slate-700">Drag & Drop Physical Set Photo</span>
                    <span class="block text-[11px] text-slate-500 mt-0.5">Drop a new photo here or <span class="text-peacockBlue font-semibold underline">click to browse</span></span>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Physical Set Name</label>
                <input type="text" name="unit_name" id="editUnitName" required placeholder="e.g., Necklace Set - Gold Finish"
                       class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Cleaning Status</label>
                    <select name="cleanliness_status" id="editUnitClean"
                            class="w-full border border-slate-200 rounded-xl px-2.5 py-2.5 focus:outline-none focus:border-peacockBlue">
                        <option value="Clean & Ready">Clean & Ready</option>
                        <option value="Sanitizing">Sanitizing</option>
                        <option value="Needs Cleaning">Needs Cleaning</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Physical Condition</label>
                    <select name="condition_status" id="editUnitCond"
                            class="w-full border border-slate-200 rounded-xl px-2.5 py-2.5 focus:outline-none focus:border-peacockBlue">
                        <option value="Good">Good (Ready)</option>
                        <option value="Needs Polishing">Needs Polishing</option>
                        <option value="Damaged">Damaged</option>
                        <option value="Under Repair">Under Repair</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Condition / Damage / Missing Component Notes</label>
                <textarea name="notes" id="editUnitNotes" rows="3" placeholder="e.g., Left jhumka screw tightened, all stones intact..."
                          class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue"></textarea>
            </div>

            <div class="pt-3 border-t border-slate-100 flex justify-end gap-2.5">
                <button type="button" onclick="closeUnitModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold cursor-pointer">Cancel</button>
                <button type="submit" name="update_unit" class="bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-5 py-2 rounded-xl transition cursor-pointer">Save Inspection</button>
            </div>
        </form>
    </div>
</div>

<script>
// =========================================================================
// TOP-RIGHT TOAST NOTIFICATION HELPER
// =========================================================================
function showAdminToast(message, type = 'success') {
    const container = document.getElementById('adminToastContainer');
    if (!container || !message) return;

    const isError = (type === 'error');
    const toast = document.createElement('div');
    toast.className = `pointer-events-auto animate-toast-in flex items-start gap-3 p-4 rounded-xl shadow-xl border text-xs sm:text-sm font-medium ${
        isError
            ? 'bg-rose-600 text-white border-rose-700'
            : 'bg-emerald-700 text-white border-emerald-800'
    }`;

    const iconSvg = isError
        ? `<svg class="w-5 h-5 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`
        : `<svg class="w-5 h-5 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>`;

    toast.innerHTML = `
        ${iconSvg}
        <div class="flex-1 leading-snug">${message}</div>
        <button type="button" class="text-white/80 hover:text-white ml-1 shrink-0" aria-label="Dismiss">
            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
    `;

    const dismiss = () => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(20px)';
        toast.style.transition = 'all 0.2s ease';
        setTimeout(() => toast.remove(), 200);
    };

    toast.querySelector('button').addEventListener('click', dismiss);
    container.appendChild(toast);
    setTimeout(dismiss, 4500);
}

<?php if ($toastData !== null): ?>
document.addEventListener('DOMContentLoaded', function () {
    showAdminToast(<?= json_encode($toastData['text']) ?>, <?= json_encode($toastData['type']) ?>);
});
<?php endif; ?>

// =========================================================================
// UNIFIED AUTO-FILTER + PARENT SEARCH + LIVE PAGINATION (NO RELOAD)
// =========================================================================
const invFilterState = {
    q: <?= json_encode($initSearch) ?>,
    productId: <?= (int)$filterProductId ?>,
    clean: <?= json_encode($initClean) ?>,
    ready: <?= json_encode($initReady) ?>,
    perPage: <?= (int)$initPerPage ?>,
    page: <?= (int)$initPage ?>
};

function syncAndFilterInv(key, val) {
    invFilterState[key] = val;
    if (key !== 'page') {
        invFilterState.page = 1;
    }

    const dSearch = document.getElementById('desktopInvSearchInput');
    const mSearch = document.getElementById('mobileInvSearchInput');
    const mClear  = document.getElementById('mobileInvSearchClearBtn');
    if (dSearch && dSearch.value !== invFilterState.q) dSearch.value = invFilterState.q;
    if (mSearch && mSearch.value !== invFilterState.q) mSearch.value = invFilterState.q;
    if (mClear) mClear.classList.toggle('hidden', !invFilterState.q);

    const dClean = document.getElementById('desktopInvCleanSelect');
    const mClean = document.getElementById('mobileInvCleanSelect');
    if (dClean) dClean.value = invFilterState.clean;
    if (mClean) mClean.value = invFilterState.clean;

    const dReady = document.getElementById('desktopInvReadySelect');
    const mReady = document.getElementById('mobileInvReadySelect');
    if (dReady) dReady.value = invFilterState.ready;
    if (mReady) mReady.value = invFilterState.ready;

    const dLim = document.getElementById('desktopInvLimitSelect');
    const mLim = document.getElementById('mobileInvLimitSelect');
    if (dLim) dLim.value = String(invFilterState.perPage);
    if (mLim) mLim.value = String(invFilterState.perPage);

    applyInvFiltersAndPagination();
}

function resetAllInvFilters() {
    invFilterState.q = '';
    invFilterState.productId = 0;
    invFilterState.clean = '';
    invFilterState.ready = '';
    invFilterState.page = 1;
    const lbl = document.getElementById('desktopParentFilterLabel');
    if (lbl) lbl.textContent = 'All Parent Jewellery';
    syncAndFilterInv('page', 1);
}

// Searchable Parent Dropdown Helpers (Filter Bar)
function toggleParentDropdown(scope) {
    const menu = document.getElementById(scope + 'ParentFilterMenu');
    const inp  = document.getElementById(scope + 'ParentSearchBox');
    if (!menu) return;
    const isHidden = menu.classList.contains('hidden');
    menu.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) {
        inp.value = '';
        filterParentOptionList(scope, '');
        setTimeout(() => inp.focus(), 30);
    }
}

function filterParentOptionList(scope, query) {
    const q = (query || '').trim().toLowerCase();
    document.querySelectorAll('.parent-opt-' + scope).forEach(btn => {
        const hay = btn.dataset.search || '';
        btn.classList.toggle('hidden', q !== '' && !hay.includes(q));
    });
}

function selectParentFilter(scope, productId, label) {
    const lbl = document.getElementById('desktopParentFilterLabel');
    if (lbl) lbl.textContent = label;
    document.getElementById('desktopParentFilterMenu')?.classList.add('hidden');
    syncAndFilterInv('productId', productId);
}

// Close desktop parent dropdown on outside click
document.addEventListener('click', function (e) {
    const wrap = document.getElementById('desktopParentFilterWrap');
    const menu = document.getElementById('desktopParentFilterMenu');
    if (wrap && menu && !wrap.contains(e.target)) {
        menu.classList.add('hidden');
    }
});

function goToInvPage(targetPage) {
    invFilterState.page = Math.max(1, targetPage);
    applyInvFiltersAndPagination();
}

function applyInvFiltersAndPagination() {
    const qLower = (invFilterState.q || '').trim().toLowerCase();
    const pid    = parseInt(invFilterState.productId || 0, 10);
    const clean  = invFilterState.clean || '';
    const ready  = invFilterState.ready || '';

    const desktopRows = Array.from(document.querySelectorAll('.inv-unit-row'));
    const mobileItems = Array.from(document.querySelectorAll('.inv-unit-item'));

    const matchingIndices = [];
    desktopRows.forEach(row => {
        const idx      = row.dataset.idx;
        const prodOk   = (!pid || parseInt(row.dataset.productId || '0', 10) === pid);
        const cleanOk  = (!clean || (row.dataset.clean || '') === clean);
        const readyOk  = (!ready || (row.dataset.ready || '') === ready);
        const searchOk = (!qLower || (row.dataset.search || '').includes(qLower));

        if (prodOk && cleanOk && readyOk && searchOk) {
            matchingIndices.push(idx);
        }
    });

    const totalMatched = matchingIndices.length;
    const perPage      = invFilterState.perPage;
    const totalPages   = Math.max(1, Math.ceil(totalMatched / perPage));
    if (invFilterState.page > totalPages) {
        invFilterState.page = totalPages;
    }

    const startIdx = (invFilterState.page - 1) * perPage;
    const endIdx   = startIdx + perPage;
    const pageSet  = new Set(matchingIndices.slice(startIdx, endIdx));

    desktopRows.forEach(row => {
        const show = pageSet.has(row.dataset.idx);
        row.classList.toggle('hidden', !show);
        if (!show) {
            const cb = row.querySelector('.unit-checkbox');
            if (cb) cb.checked = false;
        }
    });

    mobileItems.forEach(item => {
        const show = pageSet.has(item.dataset.idx);
        item.classList.toggle('hidden', !show);
        if (!show) {
            const cb = item.querySelector('.unit-checkbox');
            if (cb) cb.checked = false;
        }
    });

    // Update header count & empty state
    const cntEl = document.getElementById('invVisibleCount');
    const empty = document.getElementById('invEmptyState');
    if (cntEl) cntEl.textContent = `(${totalMatched} sets)`;
    if (empty) empty.classList.toggle('hidden', totalMatched > 0);

    // Update mobile filter badge & Reset button visibility
    let activeCount = 0;
    if (pid > 0) activeCount++;
    if (clean) activeCount++;
    if (ready) activeCount++;

    const badgeEl = document.getElementById('mobileInvFilterBadge');
    if (badgeEl) {
        badgeEl.textContent = String(activeCount);
        badgeEl.classList.toggle('hidden', activeCount === 0);
        badgeEl.classList.toggle('flex', activeCount > 0);
    }

    const hasAnyFilter = Boolean(qLower || pid > 0 || clean || ready);
    const resetBtn = document.getElementById('resetInvFiltersBtn');
    if (resetBtn) {
        resetBtn.classList.toggle('hidden', !hasAnyFilter);
        resetBtn.classList.toggle('inline-flex', hasAnyFilter);
    }

    renderInvPagination(totalMatched, totalPages, startIdx, endIdx);
    updateBulkDeleteUnitsState();

    // Update URL cleanly without reloading page
    try {
        const url = new URL(window.location.href);
        if (pid <= 0) url.searchParams.delete('product_id'); else url.searchParams.set('product_id', String(pid));
        if (!invFilterState.q) url.searchParams.delete('q'); else url.searchParams.set('q', invFilterState.q);
        if (!clean) url.searchParams.delete('clean'); else url.searchParams.set('clean', clean);
        if (!ready) url.searchParams.delete('ready'); else url.searchParams.set('ready', ready);
        if (perPage === 15) url.searchParams.delete('limit'); else url.searchParams.set('limit', String(perPage));
        if (invFilterState.page === 1) url.searchParams.delete('page'); else url.searchParams.set('page', String(invFilterState.page));
        window.history.replaceState({}, '', url.toString());
    } catch (e) {}
}

function renderInvPagination(totalMatched, totalPages, startIdx, endIdx) {
    const bar  = document.getElementById('invPaginationBar');
    const info = document.getElementById('invPaginationInfo');
    const btns = document.getElementById('invPaginationButtons');
    if (!bar || !info || !btns) return;

    if (totalMatched === 0) {
        bar.classList.add('hidden');
        bar.classList.remove('flex');
        return;
    }

    bar.classList.remove('hidden');
    bar.classList.add('flex');

    const showingFrom = startIdx + 1;
    const showingTo   = Math.min(totalMatched, endIdx);
    const curPage     = invFilterState.page;

    info.innerHTML = `Showing <b>${showingFrom}–${showingTo}</b> of <b>${totalMatched}</b> sets (Page <b>${curPage}</b> of <b>${totalPages}</b>)`;

    if (totalPages <= 1) {
        btns.innerHTML = '';
        return;
    }

    let html = '';
    if (curPage > 1) {
        html += `<button type="button" onclick="goToInvPage(${curPage - 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">&laquo; Prev</button>`;
    }

    const startPg = Math.max(1, curPage - 2);
    const endPg   = Math.min(totalPages, curPage + 2);
    for (let p = startPg; p <= endPg; p++) {
        const activeCls = (p === curPage)
            ? 'bg-peacockGreen text-white border-peacockGreen'
            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';
        html += `<button type="button" onclick="goToInvPage(${p})" class="min-w-[28px] text-center px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer ${activeCls}">${p}</button>`;
    }

    if (curPage < totalPages) {
        html += `<button type="button" onclick="goToInvPage(${curPage + 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">Next &raquo;</button>`;
    }

    btns.innerHTML = html;
}

// =========================================================================
// CUSTOM DELETE CONFIRMATION POPUP MODAL (SINGLE & BULK)
// =========================================================================
function openSingleDeleteUnitConfirmModal(unitId, productId, unitCode) {
    const modal = document.getElementById('deleteUnitConfirmModal');
    const heading = document.getElementById('delUnitConfirmHeading');
    const body = document.getElementById('delUnitConfirmBody');
    const proceedBtn = document.getElementById('delUnitConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = 'Delete Physical Set?';
    body.innerHTML = `Are you sure you want to permanently remove physical set <strong class="text-slate-800 font-mono">${unitCode}</strong>? Parent stock count will be synced automatically.`;

    proceedBtn.onclick = function () {
        document.getElementById('singleDelUnitId').value     = unitId;
        document.getElementById('singleDelUnitProdId').value = productId;
        document.getElementById('singleDeleteUnitForm').submit();
    };

    modal.classList.remove('hidden');
}

function openBulkDeleteUnitsConfirmModal() {
    const checked = getVisibleCheckedUnits();
    if (checked.length === 0) return;

    const modal = document.getElementById('deleteUnitConfirmModal');
    const heading = document.getElementById('delUnitConfirmHeading');
    const body = document.getElementById('delUnitConfirmBody');
    const proceedBtn = document.getElementById('delUnitConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = `Delete ${checked.length} Selected Set(s)?`;
    body.innerHTML = `Are you sure you want to permanently remove <strong class="text-slate-800">${checked.length} selected physical set(s)</strong>? Parent product stock counts will update automatically.`;

    proceedBtn.onclick = function () {
        const container = document.getElementById('bulkDeleteUnitsInputs');
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'selected_units[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        document.getElementById('bulkDeleteUnitsForm').submit();
    };

    modal.classList.remove('hidden');
}

function closeDeleteUnitConfirmModal() {
    document.getElementById('deleteUnitConfirmModal')?.classList.add('hidden');
}

document.getElementById('deleteUnitConfirmModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeDeleteUnitConfirmModal();
});

// =========================================================================
// CHECKBOX SELECTION STATE (VISIBLE ROWS ONLY)
// =========================================================================
const selectAllUnitsCb   = document.getElementById('selectAllUnitsCheckbox');
const unitCheckboxes     = document.querySelectorAll('.unit-checkbox');
const bulkDeleteUnitsBtn = document.getElementById('bulkDeleteUnitsBtn');
const selectedUnitsCount = document.getElementById('selectedUnitsCount');

function getVisibleCheckedUnits() {
    const seen = new Set();
    return Array.from(document.querySelectorAll('.unit-checkbox:checked')).filter(cb => {
        const parent = cb.closest('.inv-unit-row, .inv-unit-item');
        if (!parent || parent.classList.contains('hidden')) return false;
        if (seen.has(cb.value)) return false;
        seen.add(cb.value);
        return true;
    });
}

function updateBulkDeleteUnitsState() {
    const checked = getVisibleCheckedUnits();
    const count   = checked.length;
    if (selectedUnitsCount) selectedUnitsCount.textContent = count;

    if (bulkDeleteUnitsBtn) {
        if (count > 0) {
            bulkDeleteUnitsBtn.classList.remove('hidden');
            bulkDeleteUnitsBtn.classList.add('inline-flex');
        } else {
            bulkDeleteUnitsBtn.classList.add('hidden');
            bulkDeleteUnitsBtn.classList.remove('inline-flex');
        }
    }

    const visibleDesktopCbs = Array.from(document.querySelectorAll('.inv-unit-row:not(.hidden) .unit-checkbox'));
    if (selectAllUnitsCb) {
        selectAllUnitsCb.checked = visibleDesktopCbs.length > 0 && visibleDesktopCbs.every(cb => cb.checked);
    }
}

if (selectAllUnitsCb) {
    selectAllUnitsCb.addEventListener('change', function () {
        document.querySelectorAll('.inv-unit-row:not(.hidden) .unit-checkbox').forEach(cb => {
            cb.checked = selectAllUnitsCb.checked;
        });
        updateBulkDeleteUnitsState();
    });
}

unitCheckboxes.forEach(cb => {
    cb.addEventListener('change', updateBulkDeleteUnitsState);
});

// =========================================================================
// SEARCHABLE PARENT DROPDOWN INSIDE "ADD PHYSICAL SETS" MODAL
// =========================================================================
function toggleModalParentPicker() {
    const dd  = document.getElementById('modalParentPickerDropdown');
    const inp = document.getElementById('modalParentSearchInput');
    if (!dd) return;
    const isHidden = dd.classList.contains('hidden');
    dd.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) {
        inp.value = '';
        filterModalParentList('');
        setTimeout(() => inp.focus(), 30);
    }
}

function filterModalParentList(query) {
    const q = (query || '').trim().toLowerCase();
    document.querySelectorAll('.modal-parent-opt').forEach(btn => {
        const hay = btn.dataset.search || '';
        btn.classList.toggle('hidden', q !== '' && !hay.includes(q));
    });
}

function pickModalParentProduct(id, label) {
    document.getElementById('addUnitProductId').value = String(id);
    const lbl = document.getElementById('modalParentSelectedLabel');
    lbl.textContent = label;
    lbl.classList.remove('text-slate-400');
    lbl.classList.add('text-slate-800', 'font-semibold');
    document.getElementById('modalParentPickerDropdown')?.classList.add('hidden');
}

function validateAddUnitForm() {
    const pid = parseInt(document.getElementById('addUnitProductId')?.value || '0', 10);
    if (pid <= 0) {
        showAdminToast('Please select a parent rental jewellery set first.', 'error');
        toggleModalParentPicker();
        return false;
    }
    return true;
}

// =========================================================================
// DRAG & DROP IMAGE UPLOAD HANDLERS
// =========================================================================
function handleZoneDragOver(e, zoneId) {
    e.preventDefault();
    e.stopPropagation();
    document.getElementById(zoneId)?.classList.add('drop-zone-active');
}

function handleZoneDragLeave(e, zoneId) {
    e.preventDefault();
    e.stopPropagation();
    document.getElementById(zoneId)?.classList.remove('drop-zone-active');
}

function handleZoneDrop(e, zoneId, inputId, wrapId, imgId) {
    e.preventDefault();
    e.stopPropagation();
    document.getElementById(zoneId)?.classList.remove('drop-zone-active');

    const files = e.dataTransfer?.files;
    if (!files || !files.length) return;
    const file = files[0];
    if (!file.type.startsWith('image/')) {
        showAdminToast('Please drop a valid image file (JPG, PNG, WEBP).', 'error');
        return;
    }

    const inputEl = document.getElementById(inputId);
    if (inputEl) {
        const dt = new DataTransfer();
        dt.items.add(file);
        inputEl.files = dt.files;
        previewDroppedFile(inputEl, wrapId, imgId);
    }
}

function previewDroppedFile(input, wrapId, imgId) {
    const wrap = document.getElementById(wrapId);
    const img  = document.getElementById(imgId);
    if (input.files && input.files[0] && input.files[0].type.startsWith('image/')) {
        const reader = new FileReader();
        reader.onload = ev => {
            if (img) img.src = ev.target.result;
            if (wrap) wrap.classList.remove('hidden');
        };
        reader.readAsDataURL(input.files[0]);
    }
}

function clearUnitFileInput(e, inputId, wrapId, imgId) {
    e.stopPropagation();
    const inp  = document.getElementById(inputId);
    const wrap = document.getElementById(wrapId);
    const img  = document.getElementById(imgId);
    if (inp) inp.value = '';
    if (img) img.src = '';
    if (wrap) wrap.classList.add('hidden');
}

// =========================================================================
// MOBILE SEARCH, FILTER DRAWER & MODALS OPEN/CLOSE
// =========================================================================
function toggleMobileInvSearch() {
    const bar = document.getElementById('mobileInvSearchBar');
    const inp = document.getElementById('mobileInvSearchInput');
    if (!bar) return;
    const isHidden = bar.classList.contains('hidden');
    bar.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) setTimeout(() => inp.focus(), 40);
}

function openMobileInvFilterModal() {
    document.getElementById('mobileInvFilterModal')?.classList.remove('hidden');
}

function closeMobileInvFilterModal() {
    document.getElementById('mobileInvFilterModal')?.classList.add('hidden');
}

document.getElementById('mobileInvFilterModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMobileInvFilterModal();
});

const addUnitsModal = document.getElementById('addUnitsModal');
const editUnitModal = document.getElementById('editUnitModal');

function openAddUnitsModal(preselectProductId = 0) {
    if (preselectProductId > 0) {
        const matchBtn = document.querySelector(`.modal-parent-opt[data-id="${preselectProductId}"]`);
        if (matchBtn) {
            pickModalParentProduct(preselectProductId, matchBtn.dataset.label);
        }
    }
    addUnitsModal.classList.remove('hidden');
}

function openEditUnitModal(unit) {
    document.getElementById('editUnitId').value              = unit.id;
    document.getElementById('editUnitCodeLabel').textContent = unit.unit_code;
    document.getElementById('editUnitName').value            = unit.display_name || unit.unit_name || '';
    document.getElementById('editUnitExistingImg').value     = unit.unit_image || unit.display_image || '';
    document.getElementById('editUnitClean').value           = unit.cleanliness_status;
    document.getElementById('editUnitCond').value            = unit.condition_status;
    document.getElementById('editUnitNotes').value           = unit.notes || '';
    document.getElementById('editUnitImageInput').value      = '';

    const wrap = document.getElementById('editUnitPreviewWrap');
    const img  = document.getElementById('editUnitPreviewImg');
    const currentImg = unit.display_image || unit.unit_image || '';
    if (currentImg) {
        img.src = currentImg;
        wrap.classList.remove('hidden');
    } else {
        img.src = '';
        wrap.classList.add('hidden');
    }

    editUnitModal.classList.remove('hidden');
}

function closeUnitModals() {
    addUnitsModal.classList.add('hidden');
    editUnitModal.classList.add('hidden');
    document.getElementById('modalParentPickerDropdown')?.classList.add('hidden');
}

[addUnitsModal, editUnitModal].forEach(m => {
    m.addEventListener('click', e => { if (e.target === m) closeUnitModals(); });
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeUnitModals();
        closeDeleteUnitConfirmModal();
        closeMobileInvFilterModal();
    }
});

// Apply initial parent filter & pagination on page load
document.addEventListener('DOMContentLoaded', function () {
    if (invFilterState.productId > 0) {
        const matchBtn = document.querySelector(`.modal-parent-opt[data-id="${invFilterState.productId}"]`);
        if (matchBtn) {
            const lbl = document.getElementById('desktopParentFilterLabel');
            if (lbl) lbl.textContent = matchBtn.dataset.label;
        }
    }
    applyInvFiltersAndPagination();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>