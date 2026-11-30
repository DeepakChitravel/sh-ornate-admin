<?php
// C:\xampp\htdocs\sh-ornate-admin\promotions.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// =========================================================================
// 1. AUTO-UPGRADE `promotions` SCHEMA SAFELY (BACKWARD COMPATIBLE)
// =========================================================================
$existingCols = $pdo->query("SHOW COLUMNS FROM `promotions`")->fetchAll(PDO::FETCH_COLUMN);

$alterColumns = [
    'offer_type'         => "ADD COLUMN `offer_type` VARCHAR(40) NOT NULL DEFAULT 'complimentary_gift' AFTER `applicable_to`",
    'product_scope'      => "ADD COLUMN `product_scope` VARCHAR(20) NOT NULL DEFAULT 'all' AFTER `offer_type`",
    'target_product_ids' => "ADD COLUMN `target_product_ids` TEXT NULL AFTER `product_scope`",
    'banner_image'       => "ADD COLUMN `banner_image` VARCHAR(255) NULL AFTER `target_product_ids`",
    'min_qty'            => "ADD COLUMN `min_qty` INT NOT NULL DEFAULT 1 AFTER `min_order_amount`",
    'discount_type'      => "ADD COLUMN `discount_type` VARCHAR(20) NOT NULL DEFAULT 'percentage' AFTER `min_qty`",
    'discount_value'     => "ADD COLUMN `discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `discount_type`",
    'max_discount_cap'   => "ADD COLUMN `max_discount_cap` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `discount_value`",
    'is_active'          => "ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `gift_unit_cost`",
    'valid_until'        => "ADD COLUMN `valid_until` DATE NULL AFTER `is_active`"
];

foreach ($alterColumns as $col => $ddl) {
    if (!in_array($col, $existingCols, true)) {
        try {
            $pdo->exec("ALTER TABLE `promotions` $ddl");
        } catch (Throwable $e) {
            // Ignore if already altered concurrently
        }
    }
}

try {
    $pdo->exec("
        ALTER TABLE `promotions`
        MODIFY `gift_category` VARCHAR(50) NULL DEFAULT 'none',
        MODIFY `gift_name` VARCHAR(255) NULL DEFAULT '',
        MODIFY `gift_brand` VARCHAR(100) NULL DEFAULT '',
        MODIFY `gift_design_color` VARCHAR(100) NULL DEFAULT '',
        MODIFY `gift_stock` INT NOT NULL DEFAULT 0,
        MODIFY `gift_unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00
    ");
} catch (Throwable $e) {
}

// Helper to resolve image path cleanly across admin/website folders
function resolvePromoProductThumb(?string $path): ?string
{
    $path = trim((string)$path);
    if ($path === '') return null;
    if (preg_match('#^https?://#i', $path)) return $path;
    $clean = ltrim(str_replace('\\', '/', $path), '/');
    if (defined('ADMIN_URL') && file_exists(__DIR__ . '/' . $clean)) return ADMIN_URL . '/' . $clean;
    if (defined('SITE_URL') && file_exists(__DIR__ . '/../sh-ornate-website/' . $clean)) return SITE_URL . '/' . $clean;
    if (file_exists(__DIR__ . '/' . $clean)) return $clean;
    if (file_exists(__DIR__ . '/../sh-ornate-website/' . $clean)) return '../sh-ornate-website/' . $clean;
    return $clean;
}

// Helper to handle drag & drop promotion banner/offer image upload
function handlePromoImageUpload(string $fieldName, ?string $existingPath = null): array
{
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => $existingPath];
    }

    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Image upload failed. Please try another file.'];
    }

    $tmpName = $_FILES[$fieldName]['tmp_name'];
    $size    = (int)$_FILES[$fieldName]['size'];
    if ($size > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Image size must be under 5 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($tmpName);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Only JPG, PNG, WEBP, or GIF images are allowed.'];
    }

    $uploadDir = __DIR__ . '/uploads/promotions';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }

    $fileName = 'promo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $destFull = $uploadDir . '/' . $fileName;
    $relPath  = 'uploads/promotions/' . $fileName;

    if (!move_uploaded_file($tmpName, $destFull)) {
        return ['ok' => false, 'error' => 'Unable to save uploaded image on server.'];
    }

    // Remove old file if replacing
    if (!empty($existingPath) && strpos($existingPath, 'uploads/promotions/') === 0) {
        $oldFull = __DIR__ . '/' . ltrim($existingPath, '/');
        if (is_file($oldFull)) @unlink($oldFull);
    }

    return ['ok' => true, 'path' => $relPath];
}

// Detect product title, mode & image columns and load active products
$prodCols     = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
$prodTitleCol = in_array('title', $prodCols, true) ? 'title' : 'name';
$prodModeCol  = in_array('listing_type', $prodCols, true)
    ? 'listing_type'
    : (in_array('listing_mode', $prodCols, true) ? 'listing_mode' : (in_array('product_type', $prodCols, true) ? 'product_type' : null));

$prodImgCol = null;
foreach (['image_url', 'primary_image', 'image'] as $cand) {
    if (in_array($cand, $prodCols, true)) {
        $prodImgCol = $cand;
        break;
    }
}

$prodSql = "SELECT id, `$prodTitleCol` AS title, COALESCE(sku, CONCAT('SHO-', LPAD(id, 4, '0'))) AS sku"
         . ($prodModeCol ? ", `$prodModeCol` AS mode" : ", 'both' AS mode")
         . ($prodImgCol  ? ", `$prodImgCol` AS raw_image" : ", NULL AS raw_image")
         . " FROM products ORDER BY `$prodTitleCol` ASC";
$allProducts = $pdo->query($prodSql)->fetchAll(PDO::FETCH_ASSOC);

$productLookup = [];
foreach ($allProducts as &$p) {
    $p['thumb_url'] = resolvePromoProductThumb($p['raw_image'] ?? '');
    $productLookup[(int)$p['id']] = $p;
}
unset($p);

$toastData = null;

// =========================================================================
// 2. CREATE OR UPDATE OFFER / PROMOTION (FROM UNIFIED CREATE/EDIT MODAL)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['add_promo']) || isset($_POST['update_promo']))) {
    $isEdit         = isset($_POST['update_promo']);
    $editPromoId    = $isEdit ? (int)($_POST['promo_id'] ?? 0) : 0;
    $title          = trim((string)($_POST['title'] ?? ''));
    $applicableTo   = in_array($_POST['applicable_to'] ?? '', ['rental', 'sale', 'both'], true) ? $_POST['applicable_to'] : 'both';
    $offerType      = in_array($_POST['offer_type'] ?? '', ['buy_x_get_discount', 'percentage_discount', 'flat_discount', 'complimentary_gift'], true)
                        ? $_POST['offer_type'] : 'buy_x_get_discount';
    $productScope   = ($_POST['product_scope'] ?? 'all') === 'specific' ? 'specific' : 'all';

    $selectedIds    = [];
    if ($productScope === 'specific' && !empty($_POST['target_products']) && is_array($_POST['target_products'])) {
        foreach ($_POST['target_products'] as $pid) {
            $pidInt = (int)$pid;
            if ($pidInt > 0) $selectedIds[] = $pidInt;
        }
        $selectedIds = array_values(array_unique($selectedIds));
    }

    $existingPromo = null;
    if ($isEdit && $editPromoId > 0) {
        $chkStmt = $pdo->prepare("SELECT * FROM promotions WHERE id = ?");
        $chkStmt->execute([$editPromoId]);
        $existingPromo = $chkStmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($isEdit && !$existingPromo) {
        $toastData = ['type' => 'error', 'text' => 'Offer not found for editing.'];
    } elseif ($title === '') {
        $toastData = ['type' => 'error', 'text' => 'Offer title is required.'];
    } elseif ($productScope === 'specific' && empty($selectedIds)) {
        $toastData = ['type' => 'error', 'text' => 'Please select at least one product when Specific Products scope is chosen.'];
    } else {
        $oldImagePath = $existingPromo['banner_image'] ?? null;
        if (isset($_POST['remove_banner_image']) && $_POST['remove_banner_image'] === '1') {
            if (!empty($oldImagePath) && strpos($oldImagePath, 'uploads/promotions/') === 0) {
                $oldFull = __DIR__ . '/' . ltrim($oldImagePath, '/');
                if (is_file($oldFull)) @unlink($oldFull);
            }
            $oldImagePath = null;
        }

        $uploadRes = handlePromoImageUpload('banner_image', $oldImagePath);
        if (!$uploadRes['ok']) {
            $toastData = ['type' => 'error', 'text' => $uploadRes['error']];
        } else {
            $bannerImagePath = $uploadRes['path'];
            $targetJson      = $productScope === 'specific' ? json_encode($selectedIds) : null;
            $minOrderAmount  = max(0, (float)($_POST['min_order_amount'] ?? 0));
            $minQty          = max(1, (int)($_POST['min_qty'] ?? 1));
            $discountType    = ($_POST['discount_type'] ?? 'percentage') === 'flat' ? 'flat' : 'percentage';
            $discountValue   = max(0, (float)($_POST['discount_value'] ?? 0));
            $maxDiscountCap  = max(0, (float)($_POST['max_discount_cap'] ?? 0));
            $validUntil      = !empty($_POST['valid_until']) ? $_POST['valid_until'] : null;

            if ($offerType === 'percentage_discount') {
                $discountType = 'percentage';
                $minQty = 1;
            } elseif ($offerType === 'flat_discount') {
                $discountType = 'flat';
                $minQty = 1;
            } elseif ($offerType === 'complimentary_gift') {
                $discountValue = 0;
                $maxDiscountCap = 0;
            }

            $giftCategory = $offerType === 'complimentary_gift' ? ($_POST['gift_category'] ?? 'makeup_kit') : 'none';
            $giftName     = $offerType === 'complimentary_gift' ? trim((string)($_POST['gift_name'] ?? '')) : '';
            $giftBrand    = $offerType === 'complimentary_gift' ? trim((string)($_POST['gift_brand'] ?? '')) : '';
            $giftColor    = $offerType === 'complimentary_gift' ? trim((string)($_POST['gift_design_color'] ?? '')) : '';
            $giftStock    = $offerType === 'complimentary_gift' ? max(0, (int)($_POST['gift_stock'] ?? 0)) : 0;
            $giftCost     = $offerType === 'complimentary_gift' ? max(0, (float)($_POST['gift_unit_cost'] ?? 0)) : 0.0;

            if ($isEdit) {
                $stmt = $pdo->prepare("
                    UPDATE promotions SET
                        title = ?, applicable_to = ?, offer_type = ?, product_scope = ?, target_product_ids = ?, banner_image = ?,
                        min_order_amount = ?, min_qty = ?, discount_type = ?, discount_value = ?, max_discount_cap = ?,
                        gift_category = ?, gift_name = ?, gift_brand = ?, gift_design_color = ?, gift_stock = ?, gift_unit_cost = ?,
                        valid_until = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $title, $applicableTo, $offerType, $productScope, $targetJson, $bannerImagePath,
                    $minOrderAmount, $minQty, $discountType, $discountValue, $maxDiscountCap,
                    $giftCategory, $giftName, $giftBrand, $giftColor, $giftStock, $giftCost,
                    $validUntil, $editPromoId
                ]);

                if (function_exists('logAdminAction')) {
                    logAdminAction($pdo, $adminId ?? 0, 'PROMOTION_UPDATED', "Updated offer #$editPromoId: $title");
                }
                $toastData = ['type' => 'success', 'text' => "Offer \"$title\" updated successfully."];
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO promotions (
                        title, applicable_to, offer_type, product_scope, target_product_ids, banner_image,
                        min_order_amount, min_qty, discount_type, discount_value, max_discount_cap,
                        gift_category, gift_name, gift_brand, gift_design_color, gift_stock, gift_unit_cost,
                        is_active, valid_until
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([
                    $title, $applicableTo, $offerType, $productScope, $targetJson, $bannerImagePath,
                    $minOrderAmount, $minQty, $discountType, $discountValue, $maxDiscountCap,
                    $giftCategory, $giftName, $giftBrand, $giftColor, $giftStock, $giftCost,
                    $validUntil
                ]);

                if (function_exists('logAdminAction')) {
                    logAdminAction($pdo, $adminId ?? 0, 'PROMOTION_CREATED', "Added offer: $title");
                }
                $toastData = ['type' => 'success', 'text' => "Offer \"$title\" created and activated."];
            }
        }
    }
}

// =========================================================================
// 3. TOGGLE STATUS, SINGLE DELETE & BULK DELETE PROMOTIONS
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_promo'])) {
    $promoId = (int)($_POST['promo_id'] ?? 0);
    if ($promoId > 0) {
        $pdo->prepare("UPDATE promotions SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?")->execute([$promoId]);
        $toastData = ['type' => 'success', 'text' => 'Offer status updated.'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_promo'])) {
    $promoId = (int)($_POST['promo_id'] ?? 0);
    if ($promoId > 0) {
        $imgRow = $pdo->prepare("SELECT banner_image FROM promotions WHERE id = ?");
        $imgRow->execute([$promoId]);
        $oldImg = $imgRow->fetchColumn();
        if (!empty($oldImg) && strpos($oldImg, 'uploads/promotions/') === 0) {
            $oldFull = __DIR__ . '/' . ltrim($oldImg, '/');
            if (is_file($oldFull)) @unlink($oldFull);
        }

        $pdo->prepare("DELETE FROM promotions WHERE id = ?")->execute([$promoId]);
        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'PROMOTION_DELETED', "Deleted offer #$promoId");
        }
        $toastData = ['type' => 'success', 'text' => 'Promotional offer deleted permanently.'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_promos'])) {
    $ids   = $_POST['selected_promos'] ?? [];
    $count = 0;
    if (is_array($ids)) {
        $imgStmt = $pdo->prepare("SELECT banner_image FROM promotions WHERE id = ?");
        $delStmt = $pdo->prepare("DELETE FROM promotions WHERE id = ?");
        foreach ($ids as $rawId) {
            $pid = (int)$rawId;
            if ($pid <= 0) continue;

            $imgStmt->execute([$pid]);
            $oldImg = $imgStmt->fetchColumn();
            if (!empty($oldImg) && strpos($oldImg, 'uploads/promotions/') === 0) {
                $oldFull = __DIR__ . '/' . ltrim($oldImg, '/');
                if (is_file($oldFull)) @unlink($oldFull);
            }

            $delStmt->execute([$pid]);
            if ($delStmt->rowCount() > 0) $count++;
        }
        if ($count > 0) {
            if (function_exists('logAdminAction')) {
                logAdminAction($pdo, $adminId ?? 0, 'BULK_PROMOS_DELETED', "Bulk deleted $count promotional offers");
            }
            $toastData = ['type' => 'success', 'text' => "$count selected offer(s) deleted."];
        }
    }
}

// INITIAL URL FILTERS (CLIENT-SIDE FILTERING & PAGINATION FOR ZERO RELOAD)
$initSearch  = trim((string)($_GET['q'] ?? ''));
$initChannel = trim((string)($_GET['channel'] ?? ''));
$initScope   = trim((string)($_GET['scope'] ?? ''));
$initStatus  = trim((string)($_GET['status'] ?? ''));
$initPerPage = max(5, min(100, (int)($_GET['limit'] ?? 15)));
$initPage    = max(1, (int)($_GET['page'] ?? 1));

$promos = $pdo->query("SELECT * FROM promotions ORDER BY is_active DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);

// KPI COUNTS
$totalPromosCount  = count($promos);
$activePromosCount = 0;
$specificCount     = 0;
$giftPromosCount   = 0;
foreach ($promos as $prRow) {
    if ((int)($prRow['is_active'] ?? 1) === 1) $activePromosCount++;
    if (($prRow['product_scope'] ?? 'all') === 'specific') $specificCount++;
    if (($prRow['offer_type'] ?? 'complimentary_gift') === 'complimentary_gift') $giftPromosCount++;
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
#createPromoModal:not(.hidden),
#deletePromoConfirmModal:not(.hidden),
#mobilePromoFilterModal:not(.hidden) {
    animation: modalBackdropFade 0.18s ease-out forwards;
}
#createPromoModal:not(.hidden) > div,
#deletePromoConfirmModal:not(.hidden) > div,
#mobilePromoFilterModal:not(.hidden) > div {
    animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>

<!-- TOP-RIGHT FLOATING TOAST CONTAINER -->
<div id="adminToastContainer" class="fixed top-5 right-5 z-[9999] flex flex-col gap-2.5 max-w-sm w-full pointer-events-none"></div>

<div class="space-y-4">
    <!-- PAGE HEADER & ACTIONS (MATCHES INVENTORY.PHP) -->
    <div class="flex flex-wrap items-center justify-between gap-3">

        <div class="flex items-center gap-2">
            <button type="button" onclick="openCreatePromoModal()"
                    class="inline-flex items-center gap-1.5 bg-peacockGreen hover:bg-peacockBlue text-white text-xs font-semibold px-4 py-2.5 rounded-xl shadow-xs transition cursor-pointer">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                <span>Create Jewellery Offer</span>
            </button>
        </div>
    </div>

    <!-- COMPACT KPI SUMMARY CARDS (MATCHES INVENTORY.PHP) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3">
        <div onclick="resetAllPromoFilters()"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/80 shadow-xs cursor-pointer hover:border-peacockBlue/50 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Total Offers</span>
            <div class="text-lg sm:text-xl font-bold text-slate-800 mt-0.5"><?= number_format($totalPromosCount) ?></div>
        </div>
        <div onclick="syncAndFilterPromo('status', 'active')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-teal-200/80 shadow-xs cursor-pointer hover:border-peacockGreen transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Active Offers</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5"><?= number_format($activePromosCount) ?></div>
        </div>
        <div onclick="syncAndFilterPromo('scope', 'specific')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-amber-200/80 shadow-xs cursor-pointer hover:border-amber-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Product-Specific</span>
            <div class="text-lg sm:text-xl font-bold text-amber-600 mt-0.5"><?= number_format($specificCount) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 rounded-xl border border-sky-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Free Gift Offers</span>
            <div class="text-lg sm:text-xl font-bold text-peacockBlue mt-0.5"><?= number_format($giftPromosCount) ?></div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MAIN PROMOTIONS CONTAINER (EXACT SAME PATTERN AS INVENTORY.PHP)       -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <!-- CARD HEADER BAR -->
        <div class="px-4 sm:px-6 py-3 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <h3 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Active &amp; Scheduled Offers</h3>
                <span id="promoVisibleCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= $totalPromosCount ?> offers)</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- BULK DELETE BUTTON -->
                <button type="button" id="bulkDeletePromosBtn" onclick="openBulkDeletePromosConfirmModal()"
                        class="hidden items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                    <span class="hidden sm:inline">Delete</span>
                    <span>(<span id="selectedPromosCount">0</span>)</span>
                </button>

                <!-- MOBILE SEARCH BUTTON (< lg) -->
                <button type="button" onclick="toggleMobilePromoSearch()"
                    title="Search Offers"
                    class="lg:hidden w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </button>

                <!-- MOBILE FILTER BUTTON (< lg) -->
                <button type="button" onclick="openMobilePromoFilterModal()"
                    title="Filter Offers"
                    class="lg:hidden relative w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span id="mobilePromoFilterBadge" class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold items-center justify-center">0</span>
                </button>

                <!-- LIVE RESET FILTERS BUTTON -->
                <button type="button" id="resetPromoFiltersBtn" onclick="resetAllPromoFilters()"
                    class="hidden items-center gap-1 text-xs font-semibold text-rose-700 hover:underline px-2 cursor-pointer">
                    <i class="bi bi-x-circle"></i> Reset
                </button>
            </div>
        </div>

        <!-- MOBILE EXPANDABLE AUTO-SEARCH BAR (< lg ONLY) -->
        <div id="mobilePromoSearchBar" class="<?= $initSearch !== '' ? '' : 'hidden' ?> lg:hidden px-4 py-2 bg-slate-50 border-b border-slate-200/80">
            <div class="relative flex items-center">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input type="search" id="mobilePromoSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                    oninput="syncAndFilterPromo('q', this.value)"
                    placeholder="Search offer title, targeted jewellery, gift..."
                    class="w-full pl-9 pr-8 py-1.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                <button type="button" id="mobilePromoSearchClearBtn" onclick="syncAndFilterPromo('q', '')"
                    class="<?= $initSearch !== '' ? '' : 'hidden' ?> absolute right-2.5 top-1/2 -translate-y-1/2 w-5 h-5 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
            </div>
        </div>

        <!-- DESKTOP AUTO-FILTER BAR (STRICTLY HIDDEN ON MOBILE) -->
        <div class="hidden lg:block px-6 py-3 bg-slate-50/60 border-b border-slate-100">
            <div class="grid grid-cols-12 gap-2.5 text-xs">
                <!-- Search Input -->
                <div class="col-span-4 relative">
                    <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                    <input type="text" id="desktopPromoSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                        oninput="syncAndFilterPromo('q', this.value)"
                        placeholder="Search offer title, targeted jewellery, gift..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                </div>

                <!-- Channel Filter -->
                <div class="col-span-2">
                    <select id="desktopPromoChannelSelect" onchange="syncAndFilterPromo('channel', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="">All Channels</option>
                        <option value="both"   <?= $initChannel === 'both' ? 'selected' : '' ?>>Rentals &amp; Sales</option>
                        <option value="rental" <?= $initChannel === 'rental' ? 'selected' : '' ?>>Rental Only</option>
                        <option value="sale"   <?= $initChannel === 'sale' ? 'selected' : '' ?>>Sales Only</option>
                    </select>
                </div>

                <!-- Scope Filter -->
                <div class="col-span-2">
                    <select id="desktopPromoScopeSelect" onchange="syncAndFilterPromo('scope', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="">All Scopes</option>
                        <option value="all"      <?= $initScope === 'all' ? 'selected' : '' ?>>All Products</option>
                        <option value="specific" <?= $initScope === 'specific' ? 'selected' : '' ?>>Specific Products</option>
                    </select>
                </div>

                <!-- Status Filter -->
                <div class="col-span-2">
                    <select id="desktopPromoStatusSelect" onchange="syncAndFilterPromo('status', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $initStatus === 'active' ? 'selected' : '' ?>>Active Only</option>
                        <option value="paused" <?= $initStatus === 'paused' ? 'selected' : '' ?>>Paused Only</option>
                    </select>
                </div>

                <!-- Items Per Page -->
                <div class="col-span-2">
                    <select id="desktopPromoLimitSelect" onchange="syncAndFilterPromo('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>" <?= $initPerPage === $lim ? 'selected' : '' ?>>Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- HIDDEN SINGLE DELETE FORM -->
        <form id="singleDeletePromoForm" method="POST" action="promotions.php" class="hidden">
            <input type="hidden" name="delete_promo" value="1">
            <input type="hidden" name="promo_id" id="singleDelPromoId">
        </form>

        <!-- HIDDEN BULK DELETE FORM -->
        <form id="bulkDeletePromosForm" method="POST" action="promotions.php" class="hidden">
            <input type="hidden" name="bulk_delete_promos" value="1">
            <div id="bulkDeletePromosInputs"></div>
        </form>

        <!-- ================================================================= -->
        <!-- MOBILE SINGLE-ROW LIST (< md) — MATCHES INVENTORY.PHP             -->
        <!-- ================================================================= -->
        <div id="promoMobileList" class="md:hidden divide-y divide-slate-100">
            <?php foreach ($promos as $idx => $pr):
                $oType    = $pr['offer_type'] ?? 'complimentary_gift';
                $pScope   = $pr['product_scope'] ?? 'all';
                $isActive = (int)($pr['is_active'] ?? 1) === 1;
                $minQty   = (int)($pr['min_qty'] ?? 1);
                $minSpend = (float)($pr['min_order_amount'] ?? 0);
                $dType    = $pr['discount_type'] ?? 'percentage';
                $dVal     = (float)($pr['discount_value'] ?? 0);

                $targetIds = [];
                $targetItems = [];
                if ($pScope === 'specific' && !empty($pr['target_product_ids'])) {
                    $decoded = json_decode((string)$pr['target_product_ids'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $tid) {
                            $tidInt = (int)$tid;
                            $targetIds[] = $tidInt;
                            if (isset($productLookup[$tidInt])) {
                                $targetItems[] = $productLookup[$tidInt];
                            }
                        }
                    }
                }

                $bannerThumb = resolvePromoProductThumb($pr['banner_image'] ?? '');
                $firstThumb  = $bannerThumb ?: (!empty($targetItems[0]['thumb_url']) ? $targetItems[0]['thumb_url'] : null);
                $rewardShort = ($oType === 'complimentary_gift')
                    ? ('Free: ' . ($pr['gift_name'] ?: 'Gift'))
                    : ($dType === 'flat' ? '₹' . number_format($dVal, 0) . ' Off' : rtrim(rtrim(number_format($dVal, 2), '0'), '.') . '% Off');

                $editPayload = htmlspecialchars(json_encode([
                    'id'                 => (int)$pr['id'],
                    'title'              => $pr['title'] ?? '',
                    'applicable_to'      => $pr['applicable_to'] ?? 'both',
                    'offer_type'         => $oType,
                    'product_scope'      => $pScope,
                    'target_product_ids' => $targetIds,
                    'banner_image_url'   => $bannerThumb ?? '',
                    'min_qty'            => $minQty,
                    'min_order_amount'   => $minSpend,
                    'discount_type'      => $dType,
                    'discount_value'     => $dVal,
                    'max_discount_cap'   => (float)($pr['max_discount_cap'] ?? 0),
                    'gift_category'      => $pr['gift_category'] ?? 'makeup_kit',
                    'gift_name'          => $pr['gift_name'] ?? '',
                    'gift_brand'         => $pr['gift_brand'] ?? '',
                    'gift_design_color'  => $pr['gift_design_color'] ?? '',
                    'gift_stock'         => (int)($pr['gift_stock'] ?? 10),
                    'gift_unit_cost'     => (float)($pr['gift_unit_cost'] ?? 0),
                    'valid_until'        => $pr['valid_until'] ?? '',
                ]), ENT_QUOTES, 'UTF-8');

                $searchHaystack = strtolower(
                    ($pr['title'] ?? '') . ' ' .
                    ($pr['applicable_to'] ?? '') . ' ' .
                    $pScope . ' ' .
                    ($pr['gift_name'] ?? '') . ' ' .
                    implode(' ', array_column($targetItems, 'title')) . ' ' .
                    implode(' ', array_column($targetItems, 'sku'))
                );
            ?>
                <div data-idx="<?= $idx ?>"
                     data-channel="<?= htmlspecialchars($pr['applicable_to']) ?>"
                     data-scope="<?= htmlspecialchars($pScope) ?>"
                     data-status="<?= $isActive ? 'active' : 'paused' ?>"
                     data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                     class="promo-mobile-item px-3 py-2.5 flex items-center gap-2.5 text-xs <?= !$isActive ? 'opacity-65 bg-slate-50/60' : '' ?>">
                    <input type="checkbox" value="<?= (int)$pr['id'] ?>"
                           class="promo-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen shrink-0">

                    <?php if ($firstThumb): ?>
                        <img src="<?= htmlspecialchars($firstThumb) ?>" alt=""
                             class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0">
                    <?php else: ?>
                        <div class="w-10 h-10 rounded-xl <?= $pScope === 'all' ? 'bg-indigo-50 text-indigo-700' : 'bg-amber-50 text-amber-800' ?> flex items-center justify-center font-bold text-xs shrink-0">
                            <i class="bi <?= $pScope === 'all' ? 'bi-stars' : 'bi-gem' ?>"></i>
                        </div>
                    <?php endif; ?>

                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 font-bold text-[10px] shrink-0">
                                <?= htmlspecialchars($rewardShort) ?>
                            </span>
                            <span class="font-bold text-slate-800 truncate"><?= htmlspecialchars($pr['title']) ?></span>
                        </div>
                        <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                            <span class="font-semibold <?= $pScope === 'all' ? 'text-indigo-700' : 'text-amber-800' ?>">
                                <?= $pScope === 'all' ? 'All Products' : (count($targetItems) . ' Specific') ?>
                            </span>
                            <span>•</span>
                            <span class="uppercase"><?= $pr['applicable_to'] === 'both' ? 'Rent+Sale' : htmlspecialchars($pr['applicable_to']) ?></span>
                            <span>•</span>
                            <span><?= $minSpend > 0 ? 'Min ₹' . number_format($minSpend) : 'No min' ?></span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1 shrink-0">
                        <form method="POST" class="inline">
                            <input type="hidden" name="promo_id" value="<?= (int)$pr['id'] ?>">
                            <button type="submit" name="toggle_promo"
                                    class="px-2 py-1 rounded-lg text-[10px] font-bold <?= $isActive ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700' ?>">
                                <?= $isActive ? 'Active' : 'Paused' ?>
                            </button>
                        </form>
                        <button type="button"
                                data-promo="<?= $editPayload ?>"
                                onclick="openEditPromoModal(this)"
                                title="Edit Offer"
                                class="p-1.5 rounded-lg border border-sky-100 bg-[#F2F8FB] text-peacockBlue hover:bg-peacockBlue hover:text-white transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                            </svg>
                        </button>
                        <button type="button"
                                onclick="openSingleDeletePromoConfirmModal(<?= (int)$pr['id'] ?>, '<?= htmlspecialchars(addslashes($pr['title'])) ?>')"
                                title="Delete Offer"
                                class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                            </svg>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- ================================================================= -->
        <!-- DESKTOP & TABLET TABLE VIEW (md+) WITH PRODUCT IMAGE + NAME       -->
        <!-- ================================================================= -->
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/70">
                        <th class="py-3.5 pl-6 pr-2 w-10">
                            <input type="checkbox" id="selectAllPromosCheckbox"
                                   class="w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer"
                                   title="Select All on This Page">
                        </th>
                        <th class="py-3.5 px-3">Offer &amp; Channel</th>
                        <th class="py-3.5 px-3">Applicable Jewellery (Product Image + Name)</th>
                        <th class="py-3.5 px-3">Rule &amp; Reward</th>
                        <th class="py-3.5 px-3">Status</th>
                        <th class="py-3.5 pl-3 pr-6 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($promos as $idx => $pr):
                        $oType    = $pr['offer_type'] ?? 'complimentary_gift';
                        $pScope   = $pr['product_scope'] ?? 'all';
                        $isActive = (int)($pr['is_active'] ?? 1) === 1;
                        $minQty   = (int)($pr['min_qty'] ?? 1);
                        $minSpend = (float)($pr['min_order_amount'] ?? 0);
                        $dType    = $pr['discount_type'] ?? 'percentage';
                        $dVal     = (float)($pr['discount_value'] ?? 0);
                        $dCap     = (float)($pr['max_discount_cap'] ?? 0);

                        $targetIds = [];
                        $targetItems = [];
                        if ($pScope === 'specific' && !empty($pr['target_product_ids'])) {
                            $decoded = json_decode((string)$pr['target_product_ids'], true);
                            if (is_array($decoded)) {
                                foreach ($decoded as $tid) {
                                    $tidInt = (int)$tid;
                                    $targetIds[] = $tidInt;
                                    if (isset($productLookup[$tidInt])) {
                                        $targetItems[] = $productLookup[$tidInt];
                                    }
                                }
                            }
                        }

                        $bannerThumb = resolvePromoProductThumb($pr['banner_image'] ?? '');
                        $editPayload = htmlspecialchars(json_encode([
                            'id'                 => (int)$pr['id'],
                            'title'              => $pr['title'] ?? '',
                            'applicable_to'      => $pr['applicable_to'] ?? 'both',
                            'offer_type'         => $oType,
                            'product_scope'      => $pScope,
                            'target_product_ids' => $targetIds,
                            'banner_image_url'   => $bannerThumb ?? '',
                            'min_qty'            => $minQty,
                            'min_order_amount'   => $minSpend,
                            'discount_type'      => $dType,
                            'discount_value'     => $dVal,
                            'max_discount_cap'   => $dCap,
                            'gift_category'      => $pr['gift_category'] ?? 'makeup_kit',
                            'gift_name'          => $pr['gift_name'] ?? '',
                            'gift_brand'         => $pr['gift_brand'] ?? '',
                            'gift_design_color'  => $pr['gift_design_color'] ?? '',
                            'gift_stock'         => (int)($pr['gift_stock'] ?? 10),
                            'gift_unit_cost'     => (float)($pr['gift_unit_cost'] ?? 0),
                            'valid_until'        => $pr['valid_until'] ?? '',
                        ]), ENT_QUOTES, 'UTF-8');

                        $searchHaystack = strtolower(
                            ($pr['title'] ?? '') . ' ' .
                            ($pr['applicable_to'] ?? '') . ' ' .
                            $pScope . ' ' .
                            ($pr['gift_name'] ?? '') . ' ' .
                            implode(' ', array_column($targetItems, 'title')) . ' ' .
                            implode(' ', array_column($targetItems, 'sku'))
                        );
                    ?>
                    <tr data-idx="<?= $idx ?>"
                        data-channel="<?= htmlspecialchars($pr['applicable_to']) ?>"
                        data-scope="<?= htmlspecialchars($pScope) ?>"
                        data-status="<?= $isActive ? 'active' : 'paused' ?>"
                        data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                        class="promo-desktop-row hover:bg-slate-50/80 transition <?= !$isActive ? 'opacity-65 bg-slate-50/60' : '' ?>">
                        <td class="py-3.5 pl-6 pr-2 align-middle">
                            <input type="checkbox" value="<?= (int)$pr['id'] ?>"
                                   class="promo-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer">
                        </td>

                        <!-- Offer & Channel (with optional offer banner thumbnail) -->
                        <td class="py-3.5 px-3 align-middle">
                            <div class="flex items-center gap-3">
                                <?php if ($bannerThumb): ?>
                                    <img src="<?= htmlspecialchars($bannerThumb) ?>" alt=""
                                         class="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0 bg-slate-50">
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <div class="font-bold text-peacockBlue text-[13px]"><?= htmlspecialchars($pr['title']) ?></div>
                                    <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                        <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-semibold text-[10px] uppercase">
                                            <?= $pr['applicable_to'] === 'both' ? 'Rentals + Sales' : htmlspecialchars($pr['applicable_to']) ?>
                                        </span>
                                        <?php if (!empty($pr['valid_until'])): ?>
                                            <span class="text-[10px] text-slate-400">Ends <?= date('d M Y', strtotime($pr['valid_until'])) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <!-- Applicable Jewellery (All Products vs Specific Products with Image + Name) -->
                        <td class="py-3.5 px-3 align-middle max-w-sm">
                            <?php if ($pScope === 'all'): ?>
                                <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-indigo-50/80 border border-indigo-200/80 text-indigo-800">
                                    <span class="w-6 h-6 rounded-lg bg-indigo-600 text-white grid place-items-center text-[11px] shrink-0">
                                        <i class="bi bi-stars"></i>
                                    </span>
                                    <div>
                                        <span class="font-bold text-[11px] block">All Jewellery Products</span>
                                        <span class="text-[10px] text-indigo-600">Storewide catalogue rule</span>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="space-y-1.5">
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold">
                                        <?= count($targetItems) ?> Specific Product<?= count($targetItems) === 1 ? '' : 's' ?>
                                    </span>
                                    <div class="flex flex-wrap gap-1.5">
                                        <?php foreach (array_slice($targetItems, 0, 3) as $tProd): ?>
                                            <div class="inline-flex items-center gap-2 pr-2.5 pl-1 py-1 rounded-xl border border-slate-200 bg-white shadow-2xs max-w-[200px]">
                                                <?php if (!empty($tProd['thumb_url'])): ?>
                                                    <img src="<?= htmlspecialchars($tProd['thumb_url']) ?>" alt=""
                                                         class="w-7 h-7 rounded-lg object-cover border border-slate-100 shrink-0">
                                                <?php else: ?>
                                                    <div class="w-7 h-7 rounded-lg bg-teal-50 text-peacockGreen font-bold text-[10px] grid place-items-center shrink-0">SH</div>
                                                <?php endif; ?>
                                                <div class="min-w-0">
                                                    <p class="font-semibold text-slate-800 text-[11px] truncate"><?= htmlspecialchars($tProd['title']) ?></p>
                                                    <p class="text-[9px] font-mono text-slate-400 truncate"><?= htmlspecialchars($tProd['sku']) ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (count($targetItems) > 3): ?>
                                            <span class="inline-flex items-center px-2.5 py-1 rounded-xl bg-slate-100 text-slate-600 font-semibold text-[10px]">
                                                +<?= count($targetItems) - 3 ?> more
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </td>

                        <!-- Rule & Reward -->
                        <td class="py-3.5 px-3 align-middle">
                            <?php if ($oType === 'complimentary_gift'): ?>
                                <span class="px-2 py-0.5 rounded bg-teal-50 text-peacockGreen font-bold text-[10px] uppercase">Free Gift</span>
                                <div class="font-semibold text-slate-800 mt-1"><?= htmlspecialchars($pr['gift_name']) ?></div>
                                <div class="text-[11px] text-slate-500">
                                    Min ₹<?= number_format($minSpend) ?> • <?= (int)$pr['gift_stock'] ?> in stock
                                </div>
                            <?php else: ?>
                                <div class="font-bold text-emerald-700 text-xs">
                                    <?php if ($oType === 'buy_x_get_discount'): ?>
                                        Buy <?= $minQty ?>+ Jewels →
                                    <?php endif; ?>
                                    <?= $dType === 'flat' ? '₹' . number_format($dVal, 0) . ' Flat Off' : rtrim(rtrim(number_format($dVal, 2), '0'), '.') . '% Off' ?>
                                </div>
                                <div class="text-[11px] text-slate-500 mt-0.5">
                                    <?= $minSpend > 0 ? 'Min Spend ₹' . number_format($minSpend) : 'No min spend' ?>
                                    <?= ($dType === 'percentage' && $dCap > 0) ? ' • Max ₹' . number_format($dCap) : '' ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <!-- Status Toggle -->
                        <td class="py-3.5 px-3 align-middle whitespace-nowrap">
                            <form method="POST" class="inline">
                                <input type="hidden" name="promo_id" value="<?= (int)$pr['id'] ?>">
                                <button type="submit" name="toggle_promo"
                                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold transition cursor-pointer <?= $isActive ? 'bg-teal-50 text-peacockGreen border border-teal-200 hover:bg-teal-100' : 'bg-slate-100 text-slate-600 border border-slate-200 hover:bg-slate-200' ?>">
                                    <span class="w-2 h-2 rounded-full <?= $isActive ? 'bg-peacockGreen' : 'bg-slate-400' ?>"></span>
                                    <?= $isActive ? 'Active' : 'Paused' ?>
                                </button>
                            </form>
                        </td>

                        <!-- Action: Edit & Delete -->
                        <td class="py-3.5 pl-3 pr-6 text-right align-middle whitespace-nowrap">
                            <div class="inline-flex items-center justify-end gap-1.5">
                                <button type="button"
                                        data-promo="<?= $editPayload ?>"
                                        onclick="openEditPromoModal(this)"
                                        title="Edit Offer"
                                        class="p-1.5 rounded-lg border border-sky-100 bg-[#F2F8FB] text-peacockBlue hover:bg-peacockBlue hover:text-white transition cursor-pointer">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                    </svg>
                                </button>
                                <button type="button"
                                        onclick="openSingleDeletePromoConfirmModal(<?= (int)$pr['id'] ?>, '<?= htmlspecialchars(addslashes($pr['title'])) ?>')"
                                        title="Remove Offer"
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
        <div id="promoEmptyState" class="<?= empty($promos) ? '' : 'hidden' ?> py-12 px-4 text-center text-slate-400 text-xs">
            <i class="bi bi-tag text-2xl text-slate-300 block mb-1.5"></i>
            No promotional offers found matching your filter. Click <strong>+ Create Jewellery Offer</strong> above to add one.
        </div>

        <!-- LIVE CLIENT-SIDE PAGINATION BAR -->
        <div id="promoPaginationBar" class="hidden px-4 sm:px-6 py-3 bg-slate-50/70 border-t border-slate-100 flex-wrap items-center justify-between gap-3 text-xs">
            <span id="promoPaginationInfo" class="text-slate-500 font-medium"></span>
            <div id="promoPaginationButtons" class="flex flex-wrap items-center gap-1"></div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: CREATE & EDIT JEWELLERY OFFER (WITH DRAG & DROP UPLOAD)  -->
<!-- ===================================================================== -->
<div id="createPromoModal" class="hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full sm:max-w-xl rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[92vh] flex flex-col">
        <!-- Modal Header -->
        <div class="px-5 sm:px-6 py-4 bg-[#F4FBF9] border-b border-teal-100 flex justify-between items-center shrink-0">
            <div>
                <h3 id="promoModalTitle" class="text-base font-bold text-peacockGreen">Create Jewellery Offer</h3>
                <p class="text-[11px] text-slate-500">All thresholds exclude refundable security deposits.</p>
            </div>
            <button type="button" onclick="closeCreatePromoModal()"
                    class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold cursor-pointer">✕</button>
        </div>

        <!-- Modal Body Form -->
        <form method="POST" enctype="multipart/form-data" onsubmit="return validateCreatePromoForm()" class="p-5 sm:p-6 overflow-y-auto space-y-4 text-xs">
            <input type="hidden" name="promo_id" id="editPromoIdInput" value="">
            <input type="hidden" name="remove_banner_image" id="removeBannerImageInput" value="0">

            <!-- Offer Title -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Offer Title / Banner Label *</label>
                <input type="text" name="title" id="promoTitleInput" placeholder="e.g. Buy 2 Bridal Sets & Get 10% Off" required
                       class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
            </div>

            <!-- DRAG & DROP OFFER BANNER / THUMBNAIL UPLOAD -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Offer Banner / Promo Image <span class="text-slate-400 font-normal">(Optional)</span></label>
                <div id="promoDropzone"
                     ondragover="handlePromoDragOver(event)"
                     ondragleave="handlePromoDragLeave(event)"
                     ondrop="handlePromoDrop(event)"
                     onclick="document.getElementById('promoBannerFileInput').click()"
                     class="relative border-2 border-dashed border-slate-300 hover:border-peacockGreen rounded-2xl p-4 bg-slate-50/70 hover:bg-teal-50/30 transition cursor-pointer text-center">
                    <input type="file" name="banner_image" id="promoBannerFileInput" accept="image/jpeg,image/png,image/webp,image/gif"
                           onchange="handlePromoFileSelect(this.files)" class="hidden">

                    <!-- Empty Dropzone Prompt -->
                    <div id="promoDropzonePlaceholder" class="space-y-1.5 py-1">
                        <div class="w-10 h-10 rounded-xl bg-teal-50 text-peacockGreen mx-auto grid place-items-center">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                            </svg>
                        </div>
                        <p class="font-semibold text-slate-700">Drag &amp; drop offer image here, or <span class="text-peacockGreen underline">browse file</span></p>
                        <p class="text-[10px] text-slate-400">Supports JPG, PNG, WEBP, GIF (Max 5 MB)</p>
                    </div>

                    <!-- Live Image Preview Container -->
                    <div id="promoDropzonePreviewWrap" class="hidden items-center gap-3 text-left">
                        <img id="promoDropzonePreviewImg" src="" alt="Preview"
                             class="w-16 h-16 rounded-xl object-cover border border-slate-200 bg-white shrink-0">
                        <div class="min-w-0 flex-1">
                            <p id="promoDropzoneFileName" class="font-bold text-slate-800 truncate">Selected Image</p>
                            <p class="text-[10px] text-slate-500 mt-0.5">Click or drop another image to replace</p>
                        </div>
                        <button type="button" onclick="clearPromoBannerImage(event)"
                                class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 font-semibold text-[11px] shrink-0 cursor-pointer">
                            Remove
                        </button>
                    </div>
                </div>
            </div>

            <!-- Offer Rule Type & Applicable Channel -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Offer Rule Type *</label>
                    <select name="offer_type" id="offerTypeSelect" onchange="toggleOfferFields()"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="buy_x_get_discount">Buy X Jewels, Get Off (Bundle)</option>
                        <option value="percentage_discount">Percentage Discount (%)</option>
                        <option value="flat_discount">Flat Discount (₹ Off)</option>
                        <option value="complimentary_gift">Free Complimentary Gift</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Applicable Channel *</label>
                    <select name="applicable_to" id="applicableToSelect"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="both">Both (Rentals &amp; Sales)</option>
                        <option value="sale">Selling Orders Only</option>
                        <option value="rental">Rental Bookings Only</option>
                    </select>
                </div>
            </div>

            <!-- PRODUCT SCOPE: ALL PRODUCTS VS SPECIFIC PRODUCTS (WITH IMAGE + NAME) -->
            <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/90 space-y-3">
                <div class="flex items-center justify-between">
                    <label class="font-bold text-slate-700">Applicable Jewellery Scope *</label>
                    <span id="selectedTargetBadge" class="hidden px-2 py-0.5 rounded-full bg-peacockGreen text-white text-[10px] font-bold">0 Selected</span>
                </div>

                <div class="grid grid-cols-2 gap-2.5">
                    <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-white cursor-pointer font-semibold hover:border-peacockGreen transition">
                        <input type="radio" name="product_scope" id="scopeAllRadio" value="all" checked onchange="toggleProductPicker()" class="text-peacockGreen focus:ring-peacockGreen">
                        <i class="bi bi-stars text-indigo-600"></i>
                        <span>All Products</span>
                    </label>
                    <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-white cursor-pointer font-semibold hover:border-peacockGreen transition">
                        <input type="radio" name="product_scope" id="scopeSpecificRadio" value="specific" onchange="toggleProductPicker()" class="text-peacockGreen focus:ring-peacockGreen">
                        <i class="bi bi-gem text-amber-600"></i>
                        <span>Specific Products</span>
                    </label>
                </div>

                <!-- Specific Product Multi-Select Picker (Product Image + Product Name + SKU) -->
                <div id="specificProductBox" class="hidden pt-1 space-y-2">
                    <div class="relative">
                        <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        <input type="text" id="prodSearchInput" oninput="filterProductChecklist()"
                               placeholder="Search jewellery name or SKU..."
                               class="w-full border border-slate-200 rounded-xl pl-9 pr-3 py-2 bg-white focus:outline-none focus:border-peacockGreen">
                    </div>

                    <div id="prodChecklist" class="max-h-56 overflow-y-auto border border-slate-200 rounded-xl bg-white divide-y divide-slate-100">
                        <?php if (empty($allProducts)): ?>
                            <div class="p-4 text-slate-400 text-center">No products found in catalogue.</div>
                        <?php else: ?>
                            <?php foreach ($allProducts as $prod):
                                $pSearch = strtolower(($prod['title'] ?? '') . ' ' . ($prod['sku'] ?? ''));
                            ?>
                                <label data-search="<?= htmlspecialchars($pSearch, ENT_QUOTES, 'UTF-8') ?>"
                                       class="prod-item flex items-center justify-between gap-2.5 px-3 py-2 hover:bg-teal-50/50 cursor-pointer transition">
                                    <div class="flex items-center gap-2.5 min-w-0 flex-1">
                                        <input type="checkbox" name="target_products[]" value="<?= (int)$prod['id'] ?>"
                                               onchange="updateSelectedTargetCount()"
                                               class="target-prod-cb w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen shrink-0">

                                        <?php if (!empty($prod['thumb_url'])): ?>
                                            <img src="<?= htmlspecialchars($prod['thumb_url']) ?>" alt=""
                                                 class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0 bg-slate-50">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-teal-50 text-peacockGreen flex items-center justify-center font-bold text-xs shrink-0">SH</div>
                                        <?php endif; ?>

                                        <div class="min-w-0 flex-1">
                                            <p class="font-semibold text-slate-800 truncate"><?= htmlspecialchars($prod['title']) ?></p>
                                            <p class="text-[10px] font-mono text-slate-400 truncate"><?= htmlspecialchars($prod['sku']) ?> • <?= ucfirst(htmlspecialchars($prod['mode'])) ?></p>
                                        </div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <p class="text-[11px] text-slate-500">Offer applies only when cart contains one or more of the selected jewellery items.</p>
                </div>
            </div>

            <!-- CONDITION THRESHOLDS (MIN QTY + MIN SPEND) -->
            <div class="grid grid-cols-2 gap-3">
                <div id="minQtyWrap">
                    <label class="block font-semibold text-slate-700 mb-1">Min Jewels Qty (Buy X)</label>
                    <input type="number" min="1" name="min_qty" id="minQtyInput" value="2"
                           class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Min Order Spend (₹)</label>
                    <input type="number" step="0.01" min="0" name="min_order_amount" id="minOrderAmountInput" value="0"
                           class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
            </div>

            <!-- DISCOUNT FIELDS (FOR BUY X GET OFF / % OFF / FLAT ₹ OFF) -->
            <div id="discountFieldsBox" class="p-3.5 rounded-2xl bg-[#F2F8FB] border border-sky-200/80 space-y-3">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div id="discountTypeWrap">
                        <label class="block font-semibold text-slate-700 mb-1">Reward Type</label>
                        <select name="discount_type" id="discountTypeSelect" onchange="updateDiscountLabel()"
                                class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-peacockBlue cursor-pointer">
                            <option value="percentage">Percentage (% Off)</option>
                            <option value="flat">Flat Amount (₹ Off)</option>
                        </select>
                    </div>
                    <div>
                        <label id="discountValueLabel" class="block font-semibold text-slate-700 mb-1">Discount Value (%) *</label>
                        <input type="number" step="0.01" min="0" name="discount_value" id="discountValueInput" value="10"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>
                <div id="maxCapWrap">
                    <label class="block font-semibold text-slate-700 mb-1">Max Discount Cap (₹) <span class="text-slate-400 font-normal">(0 = no limit)</span></label>
                    <input type="number" step="0.01" min="0" name="max_discount_cap" id="maxDiscountCapInput" value="0"
                           class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <!-- COMPLIMENTARY GIFT FIELDS -->
            <div id="giftFieldsBox" class="hidden p-3.5 rounded-2xl bg-teal-50/60 border border-teal-200/80 space-y-3">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Gift Category</label>
                        <select name="gift_category" id="giftCategorySelect" class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                            <option value="makeup_kit">Makeup / Vanity Kit</option>
                            <option value="jewellery">Complimentary Jewellery Piece</option>
                            <option value="packaging">Premium Bridal Box</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Gift Product Name</label>
                        <input type="text" name="gift_name" id="giftNameInput" placeholder="Luxury Bridal Lip & Eye Kit"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Brand</label>
                        <input type="text" name="gift_brand" id="giftBrandInput" placeholder="MAC / Lakme / SH"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Design / Shade</label>
                        <input type="text" name="gift_design_color" id="giftColorInput" placeholder="Ruby Gold"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Gift Stock Qty</label>
                        <input type="number" name="gift_stock" id="giftStockInput" value="10"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Unit Cost (₹)</label>
                        <input type="number" step="0.01" name="gift_unit_cost" id="giftCostInput" value="0"
                               class="w-full border border-slate-200 rounded-xl px-3 py-2.5 bg-white">
                    </div>
                </div>
            </div>

            <!-- Optional Expiry Date -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Valid Until <span class="text-slate-400 font-normal">(Optional)</span></label>
                <input type="date" name="valid_until" id="validUntilInput" class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
            </div>

            <!-- Modal Footer Buttons -->
            <div class="pt-3 border-t border-slate-100 flex justify-end gap-2.5">
                <button type="button" onclick="closeCreatePromoModal()"
                        class="px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold cursor-pointer">
                    Cancel
                </button>
                <button type="submit" name="add_promo" id="promoModalSubmitBtn"
                        class="bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2.5 rounded-xl transition shadow-xs cursor-pointer">
                    Save &amp; Activate Offer
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MOBILE AUTO-FILTER DRAWER / POPUP (< lg ONLY) — MATCHES INVENTORY.PHP -->
<!-- ===================================================================== -->
<div id="mobilePromoFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div class="px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockGreen" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 class="text-sm font-bold text-peacockGreen">Filter Offers (Auto-Applied)</h3>
            </div>
            <button type="button" onclick="closeMobilePromoFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Channel</label>
                    <select id="mobilePromoChannelSelect" onchange="syncAndFilterPromo('channel', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All Channels</option>
                        <option value="both">Rentals &amp; Sales</option>
                        <option value="rental">Rental Only</option>
                        <option value="sale">Sales Only</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Product Scope</label>
                    <select id="mobilePromoScopeSelect" onchange="syncAndFilterPromo('scope', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All Scopes</option>
                        <option value="all">All Products</option>
                        <option value="specific">Specific Products</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Offer Status</label>
                    <select id="mobilePromoStatusSelect" onchange="syncAndFilterPromo('status', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All Statuses</option>
                        <option value="active">Active Only</option>
                        <option value="paused">Paused Only</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                    <select id="mobilePromoLimitSelect" onchange="syncAndFilterPromo('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>">Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center gap-2.5">
                <button type="button" onclick="resetAllPromoFilters(); closeMobilePromoFilterModal();"
                    class="flex-1 text-center py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                    Reset All
                </button>
                <button type="button" onclick="closeMobilePromoFilterModal()"
                    class="flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition">
                    Done
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: DELETE CONFIRMATION (SINGLE & BULK — NO BROWSER ALERT)   -->
<!-- ===================================================================== -->
<div id="deletePromoConfirmModal" class="hidden fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 id="delPromoConfirmHeading" class="text-base font-bold text-slate-800">Delete Promotional Offer?</h3>
        <p id="delPromoConfirmBody" class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to permanently remove this promotional offer?
        </p>
        <div class="mt-5 flex items-center justify-center gap-3 text-xs">
            <button type="button" onclick="closeDeletePromoConfirmModal()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition cursor-pointer">
                Cancel
            </button>
            <button type="button" id="delPromoConfirmProceedBtn"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition cursor-pointer">
                Yes, Delete
            </button>
        </div>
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
// DRAG & DROP IMAGE UPLOAD HANDLERS
// =========================================================================
function setPromoDropzonePreview(src, labelText = 'Selected Image') {
    const placeholder = document.getElementById('promoDropzonePlaceholder');
    const previewWrap = document.getElementById('promoDropzonePreviewWrap');
    const previewImg  = document.getElementById('promoDropzonePreviewImg');
    const fileNameEl  = document.getElementById('promoDropzoneFileName');

    if (src) {
        previewImg.src = src;
        fileNameEl.textContent = labelText;
        placeholder.classList.add('hidden');
        previewWrap.classList.remove('hidden');
        previewWrap.classList.add('flex');
    } else {
        previewImg.src = '';
        fileNameEl.textContent = 'Selected Image';
        previewWrap.classList.add('hidden');
        previewWrap.classList.remove('flex');
        placeholder.classList.remove('hidden');
    }
}

function handlePromoDragOver(e) {
    e.preventDefault();
    e.stopPropagation();
    const dz = document.getElementById('promoDropzone');
    dz?.classList.add('border-peacockGreen', 'bg-teal-50/60');
}

function handlePromoDragLeave(e) {
    e.preventDefault();
    e.stopPropagation();
    const dz = document.getElementById('promoDropzone');
    dz?.classList.remove('border-peacockGreen', 'bg-teal-50/60');
}

function handlePromoDrop(e) {
    e.preventDefault();
    e.stopPropagation();
    const dz = document.getElementById('promoDropzone');
    dz?.classList.remove('border-peacockGreen', 'bg-teal-50/60');

    const files = e.dataTransfer?.files;
    if (!files || !files.length) return;

    const fileInput = document.getElementById('promoBannerFileInput');
    try {
        const dt = new DataTransfer();
        dt.items.add(files[0]);
        fileInput.files = dt.files;
    } catch (err) {}

    handlePromoFileSelect(files);
}

function handlePromoFileSelect(files) {
    if (!files || !files.length) return;
    const file = files[0];
    if (!file.type.startsWith('image/')) {
        showAdminToast('Please drop or select a valid image file (JPG, PNG, WEBP, GIF).', 'error');
        return;
    }
    if (file.size > 5 * 1024 * 1024) {
        showAdminToast('Image size must be under 5 MB.', 'error');
        return;
    }

    document.getElementById('removeBannerImageInput').value = '0';
    const reader = new FileReader();
    reader.onload = function (ev) {
        setPromoDropzonePreview(ev.target.result, file.name);
    };
    reader.readAsDataURL(file);
}

function clearPromoBannerImage(e) {
    if (e) e.stopPropagation();
    const fileInput = document.getElementById('promoBannerFileInput');
    if (fileInput) fileInput.value = '';
    document.getElementById('removeBannerImageInput').value = '1';
    setPromoDropzonePreview('');
}

// =========================================================================
// CREATE & EDIT PROMO POPUP MODAL + SPECIFIC PRODUCT PICKER
// =========================================================================
const createPromoModal = document.getElementById('createPromoModal');

function openCreatePromoModal() {
    document.getElementById('promoModalTitle').textContent = 'Create Jewellery Offer';
    document.getElementById('editPromoIdInput').value = '';
    document.getElementById('removeBannerImageInput').value = '0';

    const submitBtn = document.getElementById('promoModalSubmitBtn');
    submitBtn.name = 'add_promo';
    submitBtn.textContent = 'Save & Activate Offer';

    document.getElementById('promoTitleInput').value = '';
    document.getElementById('offerTypeSelect').value = 'buy_x_get_discount';
    document.getElementById('applicableToSelect').value = 'both';
    document.getElementById('scopeAllRadio').checked = true;
    document.getElementById('scopeSpecificRadio').checked = false;

    document.querySelectorAll('.target-prod-cb').forEach(cb => { cb.checked = false; });
    document.getElementById('prodSearchInput').value = '';
    filterProductChecklist();

    document.getElementById('minQtyInput').value = '2';
    document.getElementById('minOrderAmountInput').value = '0';
    document.getElementById('discountTypeSelect').value = 'percentage';
    document.getElementById('discountValueInput').value = '10';
    document.getElementById('maxDiscountCapInput').value = '0';

    document.getElementById('giftCategorySelect').value = 'makeup_kit';
    document.getElementById('giftNameInput').value = '';
    document.getElementById('giftBrandInput').value = '';
    document.getElementById('giftColorInput').value = '';
    document.getElementById('giftStockInput').value = '10';
    document.getElementById('giftCostInput').value = '0';
    document.getElementById('validUntilInput').value = '';

    const fileInput = document.getElementById('promoBannerFileInput');
    if (fileInput) fileInput.value = '';
    setPromoDropzonePreview('');

    toggleOfferFields();
    toggleProductPicker();
    createPromoModal?.classList.remove('hidden');
}

function openEditPromoModal(btn) {
    const raw = btn.getAttribute('data-promo');
    if (!raw) return;
    const data = JSON.parse(raw);

    document.getElementById('promoModalTitle').textContent = 'Edit Jewellery Offer';
    document.getElementById('editPromoIdInput').value = data.id || '';
    document.getElementById('removeBannerImageInput').value = '0';

    const submitBtn = document.getElementById('promoModalSubmitBtn');
    submitBtn.name = 'update_promo';
    submitBtn.textContent = 'Update Offer';

    document.getElementById('promoTitleInput').value = data.title || '';
    document.getElementById('offerTypeSelect').value = data.offer_type || 'buy_x_get_discount';
    document.getElementById('applicableToSelect').value = data.applicable_to || 'both';

    const isSpecific = (data.product_scope === 'specific');
    document.getElementById('scopeAllRadio').checked = !isSpecific;
    document.getElementById('scopeSpecificRadio').checked = isSpecific;

    const targetSet = new Set((data.target_product_ids || []).map(Number));
    document.querySelectorAll('.target-prod-cb').forEach(cb => {
        cb.checked = targetSet.has(Number(cb.value));
    });
    document.getElementById('prodSearchInput').value = '';
    filterProductChecklist();

    document.getElementById('minQtyInput').value = data.min_qty || 1;
    document.getElementById('minOrderAmountInput').value = data.min_order_amount ?? 0;
    document.getElementById('discountTypeSelect').value = data.discount_type || 'percentage';
    document.getElementById('discountValueInput').value = data.discount_value ?? 0;
    document.getElementById('maxDiscountCapInput').value = data.max_discount_cap ?? 0;

    document.getElementById('giftCategorySelect').value = (data.gift_category && data.gift_category !== 'none') ? data.gift_category : 'makeup_kit';
    document.getElementById('giftNameInput').value = data.gift_name || '';
    document.getElementById('giftBrandInput').value = data.gift_brand || '';
    document.getElementById('giftColorInput').value = data.gift_design_color || '';
    document.getElementById('giftStockInput').value = data.gift_stock ?? 10;
    document.getElementById('giftCostInput').value = data.gift_unit_cost ?? 0;
    document.getElementById('validUntilInput').value = data.valid_until || '';

    const fileInput = document.getElementById('promoBannerFileInput');
    if (fileInput) fileInput.value = '';
    if (data.banner_image_url) {
        setPromoDropzonePreview(data.banner_image_url, 'Current Offer Banner');
    } else {
        setPromoDropzonePreview('');
    }

    toggleOfferFields();
    toggleProductPicker();
    createPromoModal?.classList.remove('hidden');
}

function closeCreatePromoModal() {
    createPromoModal?.classList.add('hidden');
}

createPromoModal?.addEventListener('click', function (e) {
    if (e.target === this) closeCreatePromoModal();
});

function toggleOfferFields() {
    const type             = document.getElementById('offerTypeSelect').value;
    const minQtyWrap       = document.getElementById('minQtyWrap');
    const minQtyInput      = document.getElementById('minQtyInput');
    const discountBox      = document.getElementById('discountFieldsBox');
    const discountTypeWrap = document.getElementById('discountTypeWrap');
    const discountTypeSel  = document.getElementById('discountTypeSelect');
    const maxCapWrap       = document.getElementById('maxCapWrap');
    const giftBox          = document.getElementById('giftFieldsBox');

    if (type === 'complimentary_gift') {
        discountBox.classList.add('hidden');
        giftBox.classList.remove('hidden');
        minQtyWrap.classList.add('hidden');
        minQtyInput.value = 1;
    } else {
        giftBox.classList.add('hidden');
        discountBox.classList.remove('hidden');

        if (type === 'buy_x_get_discount') {
            minQtyWrap.classList.remove('hidden');
            if (Number(minQtyInput.value) < 2) minQtyInput.value = 2;
            discountTypeWrap.classList.remove('hidden');
        } else {
            minQtyWrap.classList.add('hidden');
            minQtyInput.value = 1;
            discountTypeWrap.classList.add('hidden');
            discountTypeSel.value = (type === 'flat_discount') ? 'flat' : 'percentage';
        }
        updateDiscountLabel();
    }
}

function updateDiscountLabel() {
    const dType   = document.getElementById('discountTypeSelect').value;
    const label   = document.getElementById('discountValueLabel');
    const capWrap = document.getElementById('maxCapWrap');
    if (dType === 'flat') {
        label.textContent = 'Discount Amount (₹) *';
        capWrap.classList.add('hidden');
    } else {
        label.textContent = 'Discount Percentage (%) *';
        capWrap.classList.remove('hidden');
    }
}

function toggleProductPicker() {
    const checkedRadio = document.querySelector('input[name="product_scope"]:checked');
    const scope = checkedRadio ? checkedRadio.value : 'all';
    const box   = document.getElementById('specificProductBox');
    const badge = document.getElementById('selectedTargetBadge');

    if (scope === 'specific') {
        box.classList.remove('hidden');
        updateSelectedTargetCount();
    } else {
        box.classList.add('hidden');
        badge?.classList.add('hidden');
    }
}

function filterProductChecklist() {
    const q = (document.getElementById('prodSearchInput').value || '').trim().toLowerCase();
    document.querySelectorAll('#prodChecklist .prod-item').forEach(item => {
        const hay = item.dataset.search || item.textContent.toLowerCase();
        item.classList.toggle('hidden', q !== '' && !hay.includes(q));
    });
}

function updateSelectedTargetCount() {
    const count = document.querySelectorAll('.target-prod-cb:checked').length;
    const badge = document.getElementById('selectedTargetBadge');
    if (!badge) return;
    badge.textContent = `${count} Selected`;
    badge.classList.toggle('hidden', count === 0);
}

function validateCreatePromoForm() {
    const scope = document.querySelector('input[name="product_scope"]:checked')?.value || 'all';
    if (scope === 'specific') {
        const count = document.querySelectorAll('.target-prod-cb:checked').length;
        if (count === 0) {
            showAdminToast('Please select at least one jewellery product for Specific Products scope.', 'error');
            return false;
        }
    }
    return true;
}

// =========================================================================
// UNIFIED AUTO-FILTER + LIVE SEARCH + CLIENT-SIDE PAGINATION (ZERO RELOAD)
// =========================================================================
const promoFilterState = {
    q: <?= json_encode($initSearch) ?>,
    channel: <?= json_encode($initChannel) ?>,
    scope: <?= json_encode($initScope) ?>,
    status: <?= json_encode($initStatus) ?>,
    perPage: <?= (int)$initPerPage ?>,
    page: <?= (int)$initPage ?>
};

function syncAndFilterPromo(key, val) {
    promoFilterState[key] = val;
    if (key !== 'page') {
        promoFilterState.page = 1;
    }

    const dSearch = document.getElementById('desktopPromoSearchInput');
    const mSearch = document.getElementById('mobilePromoSearchInput');
    const mClear  = document.getElementById('mobilePromoSearchClearBtn');
    if (dSearch && dSearch.value !== promoFilterState.q) dSearch.value = promoFilterState.q;
    if (mSearch && mSearch.value !== promoFilterState.q) mSearch.value = promoFilterState.q;
    if (mClear) mClear.classList.toggle('hidden', !promoFilterState.q);

    const dChan = document.getElementById('desktopPromoChannelSelect');
    const mChan = document.getElementById('mobilePromoChannelSelect');
    if (dChan) dChan.value = promoFilterState.channel;
    if (mChan) mChan.value = promoFilterState.channel;

    const dScope = document.getElementById('desktopPromoScopeSelect');
    const mScope = document.getElementById('mobilePromoScopeSelect');
    if (dScope) dScope.value = promoFilterState.scope;
    if (mScope) mScope.value = promoFilterState.scope;

    const dStat = document.getElementById('desktopPromoStatusSelect');
    const mStat = document.getElementById('mobilePromoStatusSelect');
    if (dStat) dStat.value = promoFilterState.status;
    if (mStat) mStat.value = promoFilterState.status;

    const dLim = document.getElementById('desktopPromoLimitSelect');
    const mLim = document.getElementById('mobilePromoLimitSelect');
    if (dLim) dLim.value = String(promoFilterState.perPage);
    if (mLim) mLim.value = String(promoFilterState.perPage);

    applyPromoFiltersAndPagination();
}

function resetAllPromoFilters() {
    promoFilterState.q       = '';
    promoFilterState.channel = '';
    promoFilterState.scope   = '';
    promoFilterState.status  = '';
    promoFilterState.page    = 1;
    syncAndFilterPromo('page', 1);
}

function goToPromoPage(targetPage) {
    promoFilterState.page = Math.max(1, targetPage);
    applyPromoFiltersAndPagination();
}

function applyPromoFiltersAndPagination() {
    const qLower  = (promoFilterState.q || '').trim().toLowerCase();
    const channel = promoFilterState.channel || '';
    const scope   = promoFilterState.scope || '';
    const status  = promoFilterState.status || '';

    const desktopRows = Array.from(document.querySelectorAll('.promo-desktop-row'));
    const mobileItems = Array.from(document.querySelectorAll('.promo-mobile-item'));

    const matchingIndices = [];
    desktopRows.forEach(row => {
        const idx      = row.dataset.idx;
        const chanOk   = (!channel || (row.dataset.channel || '') === channel);
        const scopeOk  = (!scope   || (row.dataset.scope || '') === scope);
        const statOk   = (!status  || (row.dataset.status || '') === status);
        const searchOk = (!qLower  || (row.dataset.search || '').includes(qLower));

        if (chanOk && scopeOk && statOk && searchOk) {
            matchingIndices.push(idx);
        }
    });

    const totalMatched = matchingIndices.length;
    const perPage      = promoFilterState.perPage;
    const totalPages   = Math.max(1, Math.ceil(totalMatched / perPage));
    if (promoFilterState.page > totalPages) {
        promoFilterState.page = totalPages;
    }

    const startIdx = (promoFilterState.page - 1) * perPage;
    const endIdx   = startIdx + perPage;
    const pageSet  = new Set(matchingIndices.slice(startIdx, endIdx));

    desktopRows.forEach(row => {
        const show = pageSet.has(row.dataset.idx);
        row.classList.toggle('hidden', !show);
        if (!show) {
            const cb = row.querySelector('.promo-checkbox');
            if (cb) cb.checked = false;
        }
    });

    mobileItems.forEach(item => {
        const show = pageSet.has(item.dataset.idx);
        item.classList.toggle('hidden', !show);
        if (!show) {
            const cb = item.querySelector('.promo-checkbox');
            if (cb) cb.checked = false;
        }
    });

    const cntEl = document.getElementById('promoVisibleCount');
    const empty = document.getElementById('promoEmptyState');
    if (cntEl) cntEl.textContent = `(${totalMatched} offers)`;
    if (empty) empty.classList.toggle('hidden', totalMatched > 0);

    let activeCount = 0;
    if (channel) activeCount++;
    if (scope) activeCount++;
    if (status) activeCount++;

    const badgeEl = document.getElementById('mobilePromoFilterBadge');
    if (badgeEl) {
        badgeEl.textContent = String(activeCount);
        badgeEl.classList.toggle('hidden', activeCount === 0);
        badgeEl.classList.toggle('flex', activeCount > 0);
    }

    const hasAnyFilter = Boolean(qLower || channel || scope || status);
    const resetBtn = document.getElementById('resetPromoFiltersBtn');
    if (resetBtn) {
        resetBtn.classList.toggle('hidden', !hasAnyFilter);
        resetBtn.classList.toggle('inline-flex', hasAnyFilter);
    }

    renderPromoPagination(totalMatched, totalPages, startIdx, endIdx);
    updateBulkDeletePromosState();

    try {
        const url = new URL(window.location.href);
        if (!promoFilterState.q) url.searchParams.delete('q'); else url.searchParams.set('q', promoFilterState.q);
        if (!channel) url.searchParams.delete('channel'); else url.searchParams.set('channel', channel);
        if (!scope) url.searchParams.delete('scope'); else url.searchParams.set('scope', scope);
        if (!status) url.searchParams.delete('status'); else url.searchParams.set('status', status);
        if (perPage === 15) url.searchParams.delete('limit'); else url.searchParams.set('limit', String(perPage));
        if (promoFilterState.page === 1) url.searchParams.delete('page'); else url.searchParams.set('page', String(promoFilterState.page));
        window.history.replaceState({}, '', url.toString());
    } catch (e) {}
}

function renderPromoPagination(totalMatched, totalPages, startIdx, endIdx) {
    const bar  = document.getElementById('promoPaginationBar');
    const info = document.getElementById('promoPaginationInfo');
    const btns = document.getElementById('promoPaginationButtons');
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
    const curPage     = promoFilterState.page;

    info.innerHTML = `Showing <b>${showingFrom}–${showingTo}</b> of <b>${totalMatched}</b> offers (Page <b>${curPage}</b> of <b>${totalPages}</b>)`;

    if (totalPages <= 1) {
        btns.innerHTML = '';
        return;
    }

    let html = '';
    if (curPage > 1) {
        html += `<button type="button" onclick="goToPromoPage(${curPage - 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">&laquo; Prev</button>`;
    }

    const startPg = Math.max(1, curPage - 2);
    const endPg   = Math.min(totalPages, curPage + 2);
    for (let p = startPg; p <= endPg; p++) {
        const activeCls = (p === curPage)
            ? 'bg-peacockGreen text-white border-peacockGreen'
            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';
        html += `<button type="button" onclick="goToPromoPage(${p})" class="min-w-[28px] text-center px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer ${activeCls}">${p}</button>`;
    }

    if (curPage < totalPages) {
        html += `<button type="button" onclick="goToPromoPage(${curPage + 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">Next &raquo;</button>`;
    }

    btns.innerHTML = html;
}

// =========================================================================
// CUSTOM DELETE CONFIRMATION POPUP MODAL (SINGLE & BULK)
// =========================================================================
function openSingleDeletePromoConfirmModal(promoId, promoTitle) {
    const modal      = document.getElementById('deletePromoConfirmModal');
    const heading    = document.getElementById('delPromoConfirmHeading');
    const body       = document.getElementById('delPromoConfirmBody');
    const proceedBtn = document.getElementById('delPromoConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = 'Delete Promotional Offer?';
    body.innerHTML = `Are you sure you want to permanently delete <strong class="text-slate-800">${promoTitle}</strong>?`;

    proceedBtn.onclick = function () {
        document.getElementById('singleDelPromoId').value = promoId;
        document.getElementById('singleDeletePromoForm').submit();
    };
    modal.classList.remove('hidden');
}

function openBulkDeletePromosConfirmModal() {
    const checked = getVisibleCheckedPromos();
    if (checked.length === 0) return;

    const modal      = document.getElementById('deletePromoConfirmModal');
    const heading    = document.getElementById('delPromoConfirmHeading');
    const body       = document.getElementById('delPromoConfirmBody');
    const proceedBtn = document.getElementById('delPromoConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = `Delete ${checked.length} Selected Offer(s)?`;
    body.innerHTML = `Are you sure you want to permanently remove <strong class="text-slate-800">${checked.length} selected offer(s)</strong>?`;

    proceedBtn.onclick = function () {
        const container = document.getElementById('bulkDeletePromosInputs');
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'selected_promos[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        document.getElementById('bulkDeletePromosForm').submit();
    };
    modal.classList.remove('hidden');
}

function closeDeletePromoConfirmModal() {
    document.getElementById('deletePromoConfirmModal')?.classList.add('hidden');
}

document.getElementById('deletePromoConfirmModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeDeletePromoConfirmModal();
});

// =========================================================================
// CHECKBOX SELECTION STATE (VISIBLE ROWS ONLY)
// =========================================================================
const selectAllPromosCb   = document.getElementById('selectAllPromosCheckbox');
const promoCheckboxes     = document.querySelectorAll('.promo-checkbox');
const bulkDeletePromosBtn = document.getElementById('bulkDeletePromosBtn');
const selectedPromosCount = document.getElementById('selectedPromosCount');

function getVisibleCheckedPromos() {
    const seen = new Set();
    return Array.from(document.querySelectorAll('.promo-checkbox:checked')).filter(cb => {
        const parent = cb.closest('.promo-desktop-row, .promo-mobile-item');
        if (!parent || parent.classList.contains('hidden')) return false;
        if (seen.has(cb.value)) return false;
        seen.add(cb.value);
        return true;
    });
}

function updateBulkDeletePromosState() {
    const checked = getVisibleCheckedPromos();
    const count   = checked.length;
    if (selectedPromosCount) selectedPromosCount.textContent = count;

    if (bulkDeletePromosBtn) {
        if (count > 0) {
            bulkDeletePromosBtn.classList.remove('hidden');
            bulkDeletePromosBtn.classList.add('inline-flex');
        } else {
            bulkDeletePromosBtn.classList.add('hidden');
            bulkDeletePromosBtn.classList.remove('inline-flex');
        }
    }

    const visibleDesktopCbs = Array.from(document.querySelectorAll('.promo-desktop-row:not(.hidden) .promo-checkbox'));
    if (selectAllPromosCb) {
        selectAllPromosCb.checked = visibleDesktopCbs.length > 0 && visibleDesktopCbs.every(cb => cb.checked);
    }
}

if (selectAllPromosCb) {
    selectAllPromosCb.addEventListener('change', function () {
        document.querySelectorAll('.promo-desktop-row:not(.hidden) .promo-checkbox').forEach(cb => {
            cb.checked = selectAllPromosCb.checked;
        });
        updateBulkDeletePromosState();
    });
}

promoCheckboxes.forEach(cb => cb.addEventListener('change', updateBulkDeletePromosState));

// =========================================================================
// MOBILE SEARCH TOGGLE & FILTER DRAWER
// =========================================================================
function toggleMobilePromoSearch() {
    const bar = document.getElementById('mobilePromoSearchBar');
    const inp = document.getElementById('mobilePromoSearchInput');
    if (!bar) return;
    const isHidden = bar.classList.contains('hidden');
    bar.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) setTimeout(() => inp.focus(), 40);
}

function openMobilePromoFilterModal() {
    document.getElementById('mobilePromoFilterModal')?.classList.remove('hidden');
}

function closeMobilePromoFilterModal() {
    document.getElementById('mobilePromoFilterModal')?.classList.add('hidden');
}

document.getElementById('mobilePromoFilterModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMobilePromoFilterModal();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeCreatePromoModal();
        closeDeletePromoConfirmModal();
        closeMobilePromoFilterModal();
    }
});

// Initialize on load
document.addEventListener('DOMContentLoaded', function () {
    toggleOfferFields();
    toggleProductPicker();
    applyPromoFiltersAndPagination();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>