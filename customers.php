<?php
// C:\xampp\htdocs\sh-ornate-admin\customers.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Inspect `customers` columns safely so queries never fail on missing optional columns
$custCols = [];
try {
    $custCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

$hasDeletionCol = in_array('deletion_requested', $custCols, true);
$hasCityCol     = in_array('city', $custCols, true);
$hasAddressCol  = in_array('address', $custCols, true);

// Detect rental & sales table names dynamically
$tables = [];
try {
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

$rentalTable     = in_array('rental_bookings', $tables, true) ? 'rental_bookings' : (in_array('rentals', $tables, true) ? 'rentals' : null);
$salesTable      = in_array('sales_orders', $tables, true)    ? 'sales_orders'    : (in_array('orders', $tables, true)  ? 'orders'  : null);
$salesItemsTable = in_array('sales_order_items', $tables, true) ? 'sales_order_items' : (in_array('order_items', $tables, true) ? 'order_items' : null);
$unitsTable      = in_array('physical_units', $tables, true)  ? 'physical_units'  : (in_array('product_units', $tables, true) ? 'product_units' : null);

function resolveAdminProductThumb(?string $path): ?string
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

// =========================================================================
// AJAX: FETCH FULL CUSTOMER ORDER & RENTAL HISTORY (WITH FULL PRODUCT DETAILS)
// =========================================================================
if (isset($_GET['ajax_history'])) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json');
    $cid = (int)($_GET['customer_id'] ?? 0);

    $cStmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? LIMIT 1");
    $cStmt->execute([$cid]);
    $cust = $cStmt->fetch(PDO::FETCH_ASSOC);

    if (!$cust) {
        echo json_encode(['ok' => false, 'message' => 'Customer not found.']);
        exit;
    }

    unset($cust['password_hash']);

    $prodCols = [];
    try {
        $prodCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {}

    $pTitleExpr = in_array('title', $prodCols, true) ? 'p.title' : (in_array('name', $prodCols, true) ? 'p.name' : "CONCAT('Product #', p.id)");
    $pSkuExpr   = in_array('sku', $prodCols, true)   ? 'p.sku'   : (in_array('sku_code', $prodCols, true) ? 'p.sku_code' : "CONCAT('SH-', p.id)");
    $pImgCol    = null;
    foreach (['image_url', 'primary_image', 'image'] as $cand) {
        if (in_array($cand, $prodCols, true)) {
            $pImgCol = "p.`$cand`";
            break;
        }
    }
    $pImgExpr = $pImgCol ?: "NULL";

    // 1. FETCH RENTALS WITH FULL PRODUCT + PHYSICAL UNIT DETAILS
    $rentals = [];
    if ($rentalTable !== null) {
        try {
            $rCols         = $pdo->query("SHOW COLUMNS FROM `$rentalTable`")->fetchAll(PDO::FETCH_COLUMN);
            $hasDirectProd = in_array('product_id', $rCols, true);
            $hasUnitCol    = in_array('physical_unit_id', $rCols, true);

            if ($hasDirectProd && $hasUnitCol && $unitsTable !== null) {
                $uCols     = $pdo->query("SHOW COLUMNS FROM `$unitsTable`")->fetchAll(PDO::FETCH_COLUMN);
                $uCodeExpr = in_array('unit_code', $uCols, true) ? 'pu.unit_code' : (in_array('serial_number', $uCols, true) ? 'pu.serial_number' : 'NULL');
                $uNameExpr = in_array('unit_name', $uCols, true) ? 'pu.unit_name' : (in_array('name', $uCols, true) ? 'pu.name' : 'NULL');

                $sql = "
                    SELECT rb.*,
                           COALESCE($pTitleExpr, p2_title) AS product_title,
                           COALESCE($pSkuExpr, p2_sku)     AS product_sku,
                           COALESCE($pImgExpr, p2_img)     AS product_image,
                           $uCodeExpr AS unit_code,
                           $uNameExpr AS unit_name
                    FROM `$rentalTable` rb
                    LEFT JOIN products p ON rb.product_id = p.id
                    LEFT JOIN `$unitsTable` pu ON rb.physical_unit_id = pu.id
                    LEFT JOIN (
                        SELECT id,
                               $pTitleExpr AS p2_title,
                               $pSkuExpr   AS p2_sku,
                               $pImgExpr   AS p2_img
                        FROM products p
                    ) p2 ON pu.product_id = p2.id
                    WHERE rb.customer_id = ?
                    ORDER BY rb.id DESC
                    LIMIT 100
                ";
                $rStmt = $pdo->prepare($sql);
                $rStmt->execute([$cid]);
                $rentals = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($hasDirectProd) {
                $sql = "
                    SELECT rb.*,
                           $pTitleExpr AS product_title,
                           $pSkuExpr   AS product_sku,
                           $pImgExpr   AS product_image
                    FROM `$rentalTable` rb
                    LEFT JOIN products p ON rb.product_id = p.id
                    WHERE rb.customer_id = ?
                    ORDER BY rb.id DESC
                    LIMIT 100
                ";
                $rStmt = $pdo->prepare($sql);
                $rStmt->execute([$cid]);
                $rentals = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($hasUnitCol && $unitsTable !== null) {
                $sql = "
                    SELECT rb.*,
                           $pTitleExpr AS product_title,
                           $pSkuExpr   AS product_sku,
                           $pImgExpr   AS product_image
                    FROM `$rentalTable` rb
                    LEFT JOIN `$unitsTable` pu ON rb.physical_unit_id = pu.id
                    LEFT JOIN products p ON pu.product_id = p.id
                    WHERE rb.customer_id = ?
                    ORDER BY rb.id DESC
                    LIMIT 100
                ";
                $rStmt = $pdo->prepare($sql);
                $rStmt->execute([$cid]);
                $rentals = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $rStmt = $pdo->prepare("SELECT * FROM `$rentalTable` WHERE customer_id = ? ORDER BY id DESC LIMIT 100");
                $rStmt->execute([$cid]);
                $rentals = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            try {
                $rStmt = $pdo->prepare("SELECT * FROM `$rentalTable` WHERE customer_id = ? ORDER BY id DESC LIMIT 100");
                $rStmt->execute([$cid]);
                $rentals = $rStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {}
        }

        foreach ($rentals as &$rRow) {
            $rRow['product_image_url'] = resolveAdminProductThumb($rRow['product_image'] ?? '');
            $rentChg = (float)($rRow['rental_charge'] ?? $rRow['rent_amount'] ?? $rRow['amount'] ?? 0);
            $depAmt  = (float)($rRow['security_deposit'] ?? $rRow['deposit_amount'] ?? 0);
            $lateFee = (float)($rRow['late_fee_charged'] ?? 0);
            $dmgDed  = (float)($rRow['damage_deduction'] ?? 0);
            $calcTot = isset($rRow['total_amount']) && (float)$rRow['total_amount'] > 0
                ? (float)$rRow['total_amount']
                : ($rentChg + $depAmt + $lateFee + $dmgDed);
            $rRow['computed_rent']    = $rentChg;
            $rRow['computed_deposit'] = $depAmt;
            $rRow['computed_total']   = $calcTot;
        }
        unset($rRow);
    }

    // 2. FETCH SALES ORDERS + LINE ITEMS (`sales_order_items` / `products`)
    $sales = [];
    if ($salesTable !== null) {
        try {
            $sCols = $pdo->query("SHOW COLUMNS FROM `$salesTable`")->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('product_id', $sCols, true)) {
                $sStmt = $pdo->prepare("
                    SELECT so.*,
                           $pTitleExpr AS product_title,
                           $pSkuExpr   AS product_sku,
                           $pImgExpr   AS product_image
                    FROM `$salesTable` so
                    LEFT JOIN products p ON so.product_id = p.id
                    WHERE so.customer_id = ?
                    ORDER BY so.id DESC
                    LIMIT 100
                ");
                $sStmt->execute([$cid]);
                $sales = $sStmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $sStmt = $pdo->prepare("SELECT * FROM `$salesTable` WHERE customer_id = ? ORDER BY id DESC LIMIT 100");
                $sStmt->execute([$cid]);
                $sales = $sStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            try {
                $sStmt = $pdo->prepare("SELECT * FROM `$salesTable` WHERE customer_id = ? ORDER BY id DESC LIMIT 100");
                $sStmt->execute([$cid]);
                $sales = $sStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {}
        }

        $itemsByOrder = [];
        if ($salesItemsTable !== null && !empty($sales)) {
            try {
                $siCols   = $pdo->query("SHOW COLUMNS FROM `$salesItemsTable`")->fetchAll(PDO::FETCH_COLUMN);
                $fkCol    = in_array('sales_order_id', $siCols, true) ? 'sales_order_id' : (in_array('order_id', $siCols, true) ? 'order_id' : null);
                $orderIds = array_map('intval', array_column($sales, 'id'));

                if ($fkCol && !empty($orderIds)) {
                    $inPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
                    $siStmt = $pdo->prepare("
                        SELECT soi.*,
                               $pTitleExpr AS product_title,
                               $pSkuExpr   AS product_sku,
                               $pImgExpr   AS product_image
                        FROM `$salesItemsTable` soi
                        LEFT JOIN products p ON soi.product_id = p.id
                        WHERE soi.`$fkCol` IN ($inPlaceholders)
                        ORDER BY soi.id ASC
                    ");
                    $siStmt->execute($orderIds);
                    foreach ($siStmt->fetchAll(PDO::FETCH_ASSOC) as $itemRow) {
                        $itemRow['product_image_url'] = resolveAdminProductThumb($itemRow['product_image'] ?? '');
                        $oid = (int)$itemRow[$fkCol];
                        $itemsByOrder[$oid][] = $itemRow;
                    }
                }
            } catch (Throwable $e) {}
        }

        foreach ($sales as &$sRow) {
            $oid = (int)$sRow['id'];
            $sRow['items'] = $itemsByOrder[$oid] ?? [];

            if (empty($sRow['items']) && (!empty($sRow['product_title']) || !empty($sRow['product_id']))) {
                $sRow['items'][] = [
                    'product_id'        => $sRow['product_id'] ?? 0,
                    'product_title'     => $sRow['product_title'] ?? ('Product #' . ($sRow['product_id'] ?? '')),
                    'product_sku'       => $sRow['product_sku'] ?? '',
                    'product_image_url' => resolveAdminProductThumb($sRow['product_image'] ?? ''),
                    'quantity'          => (int)($sRow['quantity'] ?? 1),
                    'unit_price'        => (float)($sRow['total_amount'] ?? $sRow['price'] ?? 0),
                    'total_price'       => (float)($sRow['total_amount'] ?? $sRow['price'] ?? 0),
                ];
            }
            $sRow['computed_total'] = (float)($sRow['total_amount'] ?? $sRow['subtotal'] ?? $sRow['amount'] ?? 0);
        }
        unset($sRow);
    }

    echo json_encode([
        'ok'       => true,
        'customer' => $cust,
        'rentals'  => $rentals,
        'sales'    => $sales,
    ]);
    exit;
}

// =========================================================================
// PROCESS SINGLE OR BULK ACCOUNT ANONYMIZATION REQUEST
// =========================================================================
$toastData = null;

function anonymizeCustomerById(PDO $pdo, int $custId, bool $hasAddressCol, bool $hasCityCol, bool $hasDeletionCol): bool
{
    if ($custId <= 0) return false;
    $setParts = [
        "full_name = CONCAT('Deleted User #', id)",
        "email = NULL",
        "phone = CONCAT('DEL-', id)",
        "password_hash = NULL"
    ];
    if ($hasAddressCol)  $setParts[] = "address = NULL";
    if ($hasCityCol)     $setParts[] = "city = NULL";
    if ($hasDeletionCol) $setParts[] = "deletion_requested = 0";

    $stmt = $pdo->prepare("UPDATE customers SET " . implode(', ', $setParts) . " WHERE id = ?");
    $stmt->execute([$custId]);
    return $stmt->rowCount() > 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['anonymize_customer'])) {
    $custId = (int)($_POST['customer_id'] ?? 0);
    if (anonymizeCustomerById($pdo, $custId, $hasAddressCol, $hasCityCol, $hasDeletionCol)) {
        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'CUSTOMER_ACCOUNT_DELETED', "Processed deletion request for Customer #$custId");
        }
        $toastData = ['type' => 'success', 'text' => "Customer #$custId personal data anonymized."];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_anonymize_customers'])) {
    $ids   = $_POST['selected_customers'] ?? [];
    $count = 0;
    if (is_array($ids)) {
        foreach ($ids as $rawId) {
            $cid = (int)$rawId;
            if (anonymizeCustomerById($pdo, $cid, $hasAddressCol, $hasCityCol, $hasDeletionCol)) {
                $count++;
            }
        }
        if ($count > 0) {
            if (function_exists('logAdminAction')) {
                logAdminAction($pdo, $adminId ?? 0, 'BULK_CUSTOMERS_ANONYMIZED', "Bulk anonymized $count customer account(s)");
            }
            $toastData = ['type' => 'success', 'text' => "$count selected customer account(s) anonymized."];
        }
    }
}

// INITIAL URL FILTER PARAMS (CLIENT-SIDE FILTERING & PAGINATION FOR ZERO RELOAD)
$initSearch   = trim((string)($_GET['q'] ?? ''));
$initStatus   = trim((string)($_GET['status'] ?? 'all'));
$initActivity = trim((string)($_GET['activity'] ?? 'all'));
$initPerPage  = max(5, min(100, (int)($_GET['limit'] ?? 15)));
$initPage     = max(1, (int)($_GET['page'] ?? 1));

$salesSubquery  = $salesTable  ? "(SELECT COUNT(*) FROM `$salesTable` so WHERE so.customer_id = c.id)"   : "0";
$rentalSubquery = $rentalTable ? "(SELECT COUNT(*) FROM `$rentalTable` rb WHERE rb.customer_id = c.id)" : "0";

$orderBy = $hasDeletionCol
    ? "COALESCE(c.deletion_requested, 0) DESC, c.created_at DESC"
    : "c.created_at DESC";

$sql = "
    SELECT c.*,
           $salesSubquery AS total_sales,
           $rentalSubquery AS total_rentals
    FROM customers c
    ORDER BY $orderBy
";
$customers = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// KPI Summary Metrics
$totalCount    = count($customers);
$activeCount   = 0;
$repeatCount   = 0;
$deletionCount = 0;
foreach ($customers as $row) {
    $isDel    = str_starts_with((string)$row['phone'], 'DEL-');
    $isDelReq = $hasDeletionCol && !empty($row['deletion_requested']);
    if ($isDelReq) $deletionCount++;
    elseif (!$isDel) $activeCount++;

    if (((int)$row['total_sales'] + (int)$row['total_rentals']) >= 2) {
        $repeatCount++;
    }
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
#historyModal:not(.hidden),
#confirmAnonymizeModal:not(.hidden),
#mobileCustFilterModal:not(.hidden) {
    animation: modalBackdropFade 0.18s ease-out forwards;
}
#historyModal:not(.hidden) > div,
#confirmAnonymizeModal:not(.hidden) > div,
#mobileCustFilterModal:not(.hidden) > div {
    animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>

<!-- TOP-RIGHT FLOATING TOAST CONTAINER -->
<div id="adminToastContainer" class="fixed top-5 right-5 z-[9999] flex flex-col gap-2.5 max-w-sm w-full pointer-events-none"></div>

<div class="space-y-4">
    <!-- PAGE HEADER & QUICK STATS -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <?php if ($deletionCount > 0): ?>
        <button type="button" onclick="syncAndFilterCust('status', 'deletion')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold shadow-xs transition cursor-pointer">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span><?= $deletionCount ?> Deletion Request<?= $deletionCount > 1 ? 's' : '' ?></span>
        </button>
        <?php endif; ?>
    </div>

    <!-- COMPACT KPI SUMMARY CARDS (MATCHING INVENTORY.PHP STYLE) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3">
        <div onclick="syncAndFilterCust('status', 'all'); syncAndFilterCust('activity', 'all');"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/80 shadow-xs cursor-pointer hover:border-peacockBlue/50 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Total Customers</span>
            <div class="text-lg sm:text-xl font-bold text-slate-800 mt-0.5"><?= number_format($totalCount) ?></div>
        </div>
        <div onclick="syncAndFilterCust('status', 'active')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-teal-200/80 shadow-xs cursor-pointer hover:border-peacockGreen transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Active Accounts</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5"><?= number_format($activeCount) ?></div>
        </div>
        <div onclick="syncAndFilterCust('activity', 'repeat')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-amber-200/80 shadow-xs cursor-pointer hover:border-amber-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Repeat Customers (2+)</span>
            <div class="text-lg sm:text-xl font-bold text-amber-600 mt-0.5"><?= number_format($repeatCount) ?></div>
        </div>
        <div onclick="syncAndFilterCust('status', 'deletion')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-rose-200/80 shadow-xs cursor-pointer hover:border-rose-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Deletion Requests</span>
            <div class="text-lg sm:text-xl font-bold text-rose-600 mt-0.5"><?= number_format($deletionCount) ?></div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MAIN CUSTOMERS CONTAINER (MATCHING INVENTORY.PHP RESPONSIVE UX)       -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <!-- CARD HEADER BAR -->
        <div class="px-4 sm:px-6 py-3 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <h3 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Customer Directory</h3>
                <span id="custVisibleCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= $totalCount ?> customers)</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- BULK ANONYMIZE BUTTON -->
                <button type="button" id="bulkAnonymizeCustBtn" onclick="openBulkAnonymizeConfirmModal()"
                        class="hidden items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition cursor-pointer">
                    <i class="bi bi-person-x-fill"></i>
                    <span class="hidden sm:inline">Anonymize</span>
                    <span>(<span id="selectedCustCount">0</span>)</span>
                </button>

                <!-- MOBILE SEARCH ICON BUTTON (< lg) -->
                <button type="button" onclick="toggleMobileCustSearch()"
                    title="Search Customers"
                    class="lg:hidden w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </button>

                <!-- MOBILE FILTER ICON BUTTON + BADGE (< lg) -->
                <button type="button" onclick="openMobileCustFilterModal()"
                    title="Filter Customers"
                    class="lg:hidden relative w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span id="mobileCustFilterBadge" class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold items-center justify-center">0</span>
                </button>

                <!-- LIVE RESET FILTERS BUTTON -->
                <button type="button" id="resetCustFiltersBtn" onclick="resetAllCustFilters()"
                    class="hidden items-center gap-1 text-xs font-semibold text-rose-700 hover:underline px-2 cursor-pointer">
                    <i class="bi bi-x-circle"></i> Reset
                </button>
            </div>
        </div>

        <!-- MOBILE EXPANDABLE AUTO-SEARCH BAR (< lg ONLY) -->
        <div id="mobileCustSearchBar" class="<?= $initSearch !== '' ? '' : 'hidden' ?> lg:hidden px-4 py-2 bg-slate-50 border-b border-slate-200/80">
            <div class="relative flex items-center">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input type="search" id="mobileCustSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                    oninput="syncAndFilterCust('q', this.value)"
                    placeholder="Search name, mobile, email, city, address..."
                    class="w-full pl-9 pr-8 py-1.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                <button type="button" id="mobileCustSearchClearBtn" onclick="syncAndFilterCust('q', '')"
                    class="<?= $initSearch !== '' ? '' : 'hidden' ?> absolute right-2.5 top-1/2 -translate-y-1/2 w-5 h-5 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
            </div>
        </div>

        <!-- DESKTOP AUTO-FILTER BAR (STRICTLY HIDDEN ON MOBILE) -->
        <div class="hidden lg:block px-6 py-3 bg-slate-50/60 border-b border-slate-100">
            <div class="grid grid-cols-12 gap-2.5 text-xs">
                <!-- Live Search Input -->
                <div class="col-span-5 relative">
                    <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                    <input type="text" id="desktopCustSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                        oninput="syncAndFilterCust('q', this.value)"
                        placeholder="Search by name, mobile, email, city or address..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                </div>

                <!-- Account Status Filter -->
                <div class="col-span-3">
                    <select id="desktopCustStatusSelect" onchange="syncAndFilterCust('status', this.value)"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="all"      <?= $initStatus === 'all' ? 'selected' : '' ?>>Status: All Accounts</option>
                        <option value="active"   <?= $initStatus === 'active' ? 'selected' : '' ?>>Active Only</option>
                        <option value="deletion" <?= $initStatus === 'deletion' ? 'selected' : '' ?>>Deletion Requested</option>
                        <option value="deleted"  <?= $initStatus === 'deleted' ? 'selected' : '' ?>>Deleted / Anonymized</option>
                    </select>
                </div>

                <!-- Activity Segment Filter -->
                <div class="col-span-2">
                    <select id="desktopCustActivitySelect" onchange="syncAndFilterCust('activity', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="all"     <?= $initActivity === 'all' ? 'selected' : '' ?>>Activity: All</option>
                        <option value="rentals" <?= $initActivity === 'rentals' ? 'selected' : '' ?>>Has Rentals</option>
                        <option value="sales"   <?= $initActivity === 'sales' ? 'selected' : '' ?>>Has Purchases</option>
                        <option value="repeat"  <?= $initActivity === 'repeat' ? 'selected' : '' ?>>Repeat (2+ Orders)</option>
                        <option value="none"    <?= $initActivity === 'none' ? 'selected' : '' ?>>No Orders Yet</option>
                    </select>
                </div>

                <!-- Items Per Page -->
                <div class="col-span-2">
                    <select id="desktopCustLimitSelect" onchange="syncAndFilterCust('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>" <?= $initPerPage === $lim ? 'selected' : '' ?>>Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- HIDDEN SINGLE ANONYMIZE FORM -->
        <form id="singleAnonymizeCustForm" method="POST" action="customers.php" class="hidden">
            <input type="hidden" name="anonymize_customer" value="1">
            <input type="hidden" name="customer_id" id="singleAnonCustId">
        </form>

        <!-- HIDDEN BULK ANONYMIZE FORM -->
        <form id="bulkAnonymizeCustForm" method="POST" action="customers.php" class="hidden">
            <input type="hidden" name="bulk_anonymize_customers" value="1">
            <div id="bulkAnonymizeCustInputs"></div>
        </form>

        <!-- ================================================================= -->
        <!-- MOBILE SINGLE-ROW COMPACT LIST (< md) — MATCHES INVENTORY.PHP     -->
        <!-- ================================================================= -->
        <div id="custMobileList" class="md:hidden divide-y divide-slate-100">
            <?php foreach ($customers as $idx => $c):
                $isDeleted   = str_starts_with((string)$c['phone'], 'DEL-');
                $isDelReq    = $hasDeletionCol && !empty($c['deletion_requested']);
                $statusKey   = $isDelReq ? 'deletion' : ($isDeleted ? 'deleted' : 'active');
                $rCount      = (int)$c['total_rentals'];
                $sCount      = (int)$c['total_sales'];
                $initials    = strtoupper(substr(trim((string)$c['full_name']), 0, 2) ?: 'CU');
                $searchHay   = strtolower(
                    ($c['full_name'] ?? '') . ' ' .
                    ($c['phone'] ?? '') . ' ' .
                    ($c['email'] ?? '') . ' ' .
                    ($c['city'] ?? '') . ' ' .
                    ($c['address'] ?? '')
                );
            ?>
                <div data-idx="<?= $idx ?>"
                     data-status="<?= $statusKey ?>"
                     data-rentals="<?= $rCount ?>"
                     data-sales="<?= $sCount ?>"
                     data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>"
                     class="cust-mobile-item px-3 py-2.5 flex items-center gap-2.5 text-xs <?= $isDelReq ? 'bg-rose-50/40' : '' ?>">
                    <input type="checkbox" value="<?= (int)$c['id'] ?>"
                           class="cust-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen shrink-0">

                    <div onclick="openCustomerHistory(<?= (int)$c['id'] ?>)"
                         class="w-10 h-10 rounded-xl <?= $isDelReq ? 'bg-rose-100 text-rose-700' : 'bg-teal-50 text-peacockGreen' ?> flex items-center justify-center font-bold text-xs shrink-0 cursor-pointer">
                        <?= htmlspecialchars($initials) ?>
                    </div>

                    <div class="min-w-0 flex-1 cursor-pointer" onclick="openCustomerHistory(<?= (int)$c['id'] ?>)">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="font-bold text-peacockBlue truncate"><?= htmlspecialchars($c['full_name']) ?></span>
                            <?php if ($isDelReq): ?>
                                <span class="px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 font-bold text-[9px] shrink-0">Del Req</span>
                            <?php elseif ($isDeleted): ?>
                                <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-500 font-semibold text-[9px] shrink-0">Anonymized</span>
                            <?php endif; ?>
                        </div>
                        <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                            <span class="font-mono font-medium text-slate-700"><?= htmlspecialchars($c['phone']) ?></span>
                            <span>•</span>
                            <span class="font-semibold text-peacockBlue"><?= $rCount ?> Rent</span>
                            <span>•</span>
                            <span class="font-semibold text-amber-800"><?= $sCount ?> Buy</span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button" onclick="openCustomerHistory(<?= (int)$c['id'] ?>)"
                                title="View Products & History"
                                class="p-1.5 rounded-lg border border-sky-100 bg-[#F2F8FB] text-peacockBlue hover:bg-peacockBlue hover:text-white transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                        </button>
                        <?php if ($isDelReq): ?>
                            <button type="button" onclick="openSingleAnonymizeConfirmModal(<?= (int)$c['id'] ?>, '<?= htmlspecialchars(addslashes($c['full_name'])) ?>')"
                                    title="Approve Deletion"
                                    class="p-1.5 rounded-lg bg-rose-600 text-white">
                                <i class="bi bi-check-lg text-xs"></i>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- ================================================================= -->
        <!-- DESKTOP & TABLET TABLE VIEW (md+)                                 -->
        <!-- ================================================================= -->
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/70">
                        <th class="py-3.5 pl-6 pr-2 w-10">
                            <input type="checkbox" id="selectAllCustCheckbox"
                                   class="w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer"
                                   title="Select All on This Page">
                        </th>
                        <th class="py-3.5 px-3">Customer</th>
                        <th class="py-3.5 px-3">Contact</th>
                        <th class="py-3.5 px-3">City / Address</th>
                        <th class="py-3.5 px-3">Activity</th>
                        <th class="py-3.5 px-3">Account Status</th>
                        <th class="py-3.5 pl-3 pr-6 text-right">History &amp; Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($customers as $idx => $c):
                        $isDeleted = str_starts_with((string)$c['phone'], 'DEL-');
                        $isDelReq  = $hasDeletionCol && !empty($c['deletion_requested']);
                        $statusKey = $isDelReq ? 'deletion' : ($isDeleted ? 'deleted' : 'active');
                        $rCount    = (int)$c['total_rentals'];
                        $sCount    = (int)$c['total_sales'];
                        $searchHay = strtolower(
                            ($c['full_name'] ?? '') . ' ' .
                            ($c['phone'] ?? '') . ' ' .
                            ($c['email'] ?? '') . ' ' .
                            ($c['city'] ?? '') . ' ' .
                            ($c['address'] ?? '')
                        );
                    ?>
                    <tr data-idx="<?= $idx ?>"
                        data-status="<?= $statusKey ?>"
                        data-rentals="<?= $rCount ?>"
                        data-sales="<?= $sCount ?>"
                        data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>"
                        class="cust-desktop-row hover:bg-slate-50/80 transition <?= $isDelReq ? 'bg-rose-50/30' : '' ?>">
                        <td class="py-3.5 pl-6 pr-2 align-middle">
                            <input type="checkbox" value="<?= (int)$c['id'] ?>"
                                   class="cust-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer">
                        </td>

                        <td class="py-3.5 px-3">
                            <p class="font-bold text-peacockBlue text-[13px]"><?= htmlspecialchars($c['full_name']) ?></p>
                            <?php if (!empty($c['created_at'])): ?>
                                <p class="text-[11px] text-slate-400 mt-0.5">Joined <?= date('d M Y', strtotime($c['created_at'])) ?></p>
                            <?php endif; ?>
                        </td>

                        <td class="py-3.5 px-3">
                            <p class="font-mono font-medium text-slate-700"><?= htmlspecialchars($c['phone']) ?></p>
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars($c['email'] ?? '-') ?></p>
                        </td>

                        <td class="py-3.5 px-3 max-w-xs">
                            <p class="font-medium text-slate-700"><?= htmlspecialchars($c['city'] ?? '-') ?></p>
                            <?php if (!empty($c['address'])): ?>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars($c['address']) ?></p>
                            <?php endif; ?>
                        </td>

                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-lg bg-[#F2F8FB] text-peacockBlue font-semibold mr-1">
                                <?= $rCount ?> Rentals
                            </span>
                            <span class="inline-flex items-center px-2.5 py-1 rounded-lg bg-[#FAF8F2] text-amber-800 font-semibold">
                                <?= $sCount ?> Sales
                            </span>
                        </td>

                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <?php if ($isDelReq): ?>
                                <span class="px-2.5 py-1 rounded-full bg-rose-100 text-rose-700 font-bold text-[11px]">Deletion Requested</span>
                            <?php elseif ($isDeleted): ?>
                                <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-500 font-semibold text-[11px]">Anonymized</span>
                            <?php else: ?>
                                <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 font-semibold text-[11px]">Active</span>
                            <?php endif; ?>
                        </td>

                        <td class="py-3.5 pl-3 pr-6 text-right whitespace-nowrap">
                            <div class="inline-flex items-center justify-end gap-2">
                                <button type="button" onclick="openCustomerHistory(<?= (int)$c['id'] ?>)"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-[#E6F2F5] hover:bg-peacockBlue text-peacockBlue hover:text-white font-semibold text-[11px] transition cursor-pointer">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                    </svg>
                                    <span>View Products &amp; History</span>
                                </button>

                                <?php if ($isDelReq): ?>
                                    <button type="button" onclick="openSingleAnonymizeConfirmModal(<?= (int)$c['id'] ?>, '<?= htmlspecialchars(addslashes($c['full_name'])) ?>')"
                                            class="px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-semibold text-[11px] transition cursor-pointer">
                                        Approve Deletion
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- EMPTY STATE -->
        <div id="custEmptyState" class="<?= empty($customers) ? '' : 'hidden' ?> py-12 px-4 text-center text-slate-400 text-xs">
            <i class="bi bi-people text-2xl text-slate-300 block mb-1.5"></i>
            No customers found matching your filters.
            <button type="button" onclick="resetAllCustFilters()" class="text-peacockBlue font-semibold underline ml-1 cursor-pointer">Reset filters</button>
        </div>

        <!-- LIVE CLIENT-SIDE PAGINATION BAR -->
        <div id="custPaginationBar" class="hidden px-4 sm:px-6 py-3 bg-slate-50/70 border-t border-slate-100 flex-wrap items-center justify-between gap-3 text-xs">
            <span id="custPaginationInfo" class="text-slate-500 font-medium"></span>
            <div id="custPaginationButtons" class="flex flex-wrap items-center gap-1"></div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MOBILE AUTO-FILTER DRAWER / POPUP (< lg ONLY) — MATCHES INVENTORY.PHP -->
<!-- ===================================================================== -->
<div id="mobileCustFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div class="px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockGreen" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 class="text-sm font-bold text-peacockGreen">Filter Customers (Auto-Applied)</h3>
            </div>
            <button type="button" onclick="closeMobileCustFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Account Status</label>
                    <select id="mobileCustStatusSelect" onchange="syncAndFilterCust('status', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="all">All Accounts</option>
                        <option value="active">Active Only</option>
                        <option value="deletion">Deletion Req</option>
                        <option value="deleted">Anonymized</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Order Activity</label>
                    <select id="mobileCustActivitySelect" onchange="syncAndFilterCust('activity', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="all">All Activity</option>
                        <option value="rentals">Has Rentals</option>
                        <option value="sales">Has Purchases</option>
                        <option value="repeat">Repeat (2+ Orders)</option>
                        <option value="none">No Orders Yet</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                <select id="mobileCustLimitSelect" onchange="syncAndFilterCust('perPage', parseInt(this.value, 10))"
                    class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                    <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                        <option value="<?= $lim ?>">Show <?= $lim ?> / page</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center gap-2.5">
                <button type="button" onclick="resetAllCustFilters(); closeMobileCustFilterModal();"
                    class="flex-1 text-center py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                    Reset All
                </button>
                <button type="button" onclick="closeMobileCustFilterModal()"
                    class="flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition">
                    Done
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: ANONYMIZE CONFIRMATION (SINGLE & BULK)                   -->
<!-- ===================================================================== -->
<div id="confirmAnonymizeModal" class="hidden fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-rose-50 text-rose-600 flex items-center justify-center mx-auto mb-3">
            <i class="bi bi-person-x-fill text-xl"></i>
        </div>
        <h3 id="anonConfirmHeading" class="text-base font-bold text-slate-800">Anonymize Customer Data?</h3>
        <p id="anonConfirmBody" class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            This will permanently erase personal contact details while retaining historical order accounting records.
        </p>
        <div class="mt-5 flex items-center justify-center gap-3 text-xs">
            <button type="button" onclick="closeAnonymizeConfirmModal()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition cursor-pointer">
                Cancel
            </button>
            <button type="button" id="anonConfirmProceedBtn"
                class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-semibold shadow-xs transition cursor-pointer">
                Yes, Anonymize
            </button>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- RESPONSIVE CUSTOMER HISTORY MODAL (RENTED & BOUGHT JEWELLERY DETAILS)   -->
<!-- ======================================================================= -->
<div id="historyModal"
     class="hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/65 backdrop-blur-xs p-0 sm:p-4">
    <div class="w-full sm:max-w-4xl bg-white rounded-t-3xl sm:rounded-2xl border border-slate-200 shadow-2xl max-h-[92vh] sm:max-h-[88vh] flex flex-col overflow-hidden">

        <!-- Modal Header -->
        <div class="px-4 sm:px-6 py-3.5 sm:py-4 bg-peacockBlue text-white flex items-center justify-between shrink-0">
            <div class="min-w-0 pr-3">
                <h3 id="histCustName" class="text-sm sm:text-base font-bold truncate">Customer History</h3>
                <p id="histCustMeta" class="text-[11px] text-sky-100 truncate mt-0.5">Loading profile...</p>
            </div>
            <button type="button" onclick="closeCustomerHistory()"
                    aria-label="Close"
                    class="w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 flex items-center justify-center text-white shrink-0 transition cursor-pointer">
                ✕
            </button>
        </div>

        <!-- Modal Body -->
        <div id="historyModalBody" class="p-4 sm:p-6 overflow-y-auto space-y-5 sm:space-y-6 text-xs">
            <div class="py-12 text-center text-slate-400">Loading customer activity...</div>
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
// UNIFIED AUTO-FILTER + LIVE SEARCH + CLIENT-SIDE PAGINATION (ZERO RELOAD)
// =========================================================================
const custFilterState = {
    q: <?= json_encode($initSearch) ?>,
    status: <?= json_encode($initStatus) ?>,
    activity: <?= json_encode($initActivity) ?>,
    perPage: <?= (int)$initPerPage ?>,
    page: <?= (int)$initPage ?>
};

function syncAndFilterCust(key, val) {
    custFilterState[key] = val;
    if (key !== 'page') {
        custFilterState.page = 1;
    }

    const dSearch = document.getElementById('desktopCustSearchInput');
    const mSearch = document.getElementById('mobileCustSearchInput');
    const mClear  = document.getElementById('mobileCustSearchClearBtn');
    if (dSearch && dSearch.value !== custFilterState.q) dSearch.value = custFilterState.q;
    if (mSearch && mSearch.value !== custFilterState.q) mSearch.value = custFilterState.q;
    if (mClear) mClear.classList.toggle('hidden', !custFilterState.q);

    const dStat = document.getElementById('desktopCustStatusSelect');
    const mStat = document.getElementById('mobileCustStatusSelect');
    if (dStat) dStat.value = custFilterState.status;
    if (mStat) mStat.value = custFilterState.status;

    const dAct = document.getElementById('desktopCustActivitySelect');
    const mAct = document.getElementById('mobileCustActivitySelect');
    if (dAct) dAct.value = custFilterState.activity;
    if (mAct) mAct.value = custFilterState.activity;

    const dLim = document.getElementById('desktopCustLimitSelect');
    const mLim = document.getElementById('mobileCustLimitSelect');
    if (dLim) dLim.value = String(custFilterState.perPage);
    if (mLim) mLim.value = String(custFilterState.perPage);

    applyCustFiltersAndPagination();
}

function resetAllCustFilters() {
    custFilterState.q        = '';
    custFilterState.status   = 'all';
    custFilterState.activity = 'all';
    custFilterState.page     = 1;
    syncAndFilterCust('page', 1);
}

function goToCustPage(targetPage) {
    custFilterState.page = Math.max(1, targetPage);
    applyCustFiltersAndPagination();
}

function applyCustFiltersAndPagination() {
    const qLower   = (custFilterState.q || '').trim().toLowerCase();
    const status   = custFilterState.status || 'all';
    const activity = custFilterState.activity || 'all';

    const desktopRows = Array.from(document.querySelectorAll('.cust-desktop-row'));
    const mobileItems = Array.from(document.querySelectorAll('.cust-mobile-item'));

    const matchingIndices = [];
    desktopRows.forEach(row => {
        const idx      = row.dataset.idx;
        const rowStat  = row.dataset.status || 'active';
        const rentals  = parseInt(row.dataset.rentals || '0', 10);
        const sales    = parseInt(row.dataset.sales || '0', 10);
        const searchOk = (!qLower || (row.dataset.search || '').includes(qLower));
        const statusOk = (status === 'all' || rowStat === status);

        let activityOk = true;
        if (activity === 'rentals') activityOk = (rentals > 0);
        else if (activity === 'sales') activityOk = (sales > 0);
        else if (activity === 'repeat') activityOk = ((rentals + sales) >= 2);
        else if (activity === 'none') activityOk = ((rentals + sales) === 0);

        if (searchOk && statusOk && activityOk) {
            matchingIndices.push(idx);
        }
    });

    const totalMatched = matchingIndices.length;
    const perPage      = custFilterState.perPage;
    const totalPages   = Math.max(1, Math.ceil(totalMatched / perPage));
    if (custFilterState.page > totalPages) {
        custFilterState.page = totalPages;
    }

    const startIdx = (custFilterState.page - 1) * perPage;
    const endIdx   = startIdx + perPage;
    const pageSet  = new Set(matchingIndices.slice(startIdx, endIdx));

    desktopRows.forEach(row => {
        const show = pageSet.has(row.dataset.idx);
        row.classList.toggle('hidden', !show);
        if (!show) {
            const cb = row.querySelector('.cust-checkbox');
            if (cb) cb.checked = false;
        }
    });

    mobileItems.forEach(item => {
        const show = pageSet.has(item.dataset.idx);
        item.classList.toggle('hidden', !show);
        if (!show) {
            const cb = item.querySelector('.cust-checkbox');
            if (cb) cb.checked = false;
        }
    });

    // Update header count & empty state
    const cntEl = document.getElementById('custVisibleCount');
    const empty = document.getElementById('custEmptyState');
    if (cntEl) cntEl.textContent = `(${totalMatched} customers)`;
    if (empty) empty.classList.toggle('hidden', totalMatched > 0);

    // Update mobile filter badge & Reset button visibility
    let activeFilterCount = 0;
    if (status !== 'all') activeFilterCount++;
    if (activity !== 'all') activeFilterCount++;

    const badgeEl = document.getElementById('mobileCustFilterBadge');
    if (badgeEl) {
        badgeEl.textContent = String(activeFilterCount);
        badgeEl.classList.toggle('hidden', activeFilterCount === 0);
        badgeEl.classList.toggle('flex', activeFilterCount > 0);
    }

    const hasAnyFilter = Boolean(qLower || status !== 'all' || activity !== 'all');
    const resetBtn = document.getElementById('resetCustFiltersBtn');
    if (resetBtn) {
        resetBtn.classList.toggle('hidden', !hasAnyFilter);
        resetBtn.classList.toggle('inline-flex', hasAnyFilter);
    }

    renderCustPagination(totalMatched, totalPages, startIdx, endIdx);
    updateBulkAnonymizeCustState();

    // Update URL cleanly without reloading
    try {
        const url = new URL(window.location.href);
        if (!custFilterState.q) url.searchParams.delete('q'); else url.searchParams.set('q', custFilterState.q);
        if (status === 'all') url.searchParams.delete('status'); else url.searchParams.set('status', status);
        if (activity === 'all') url.searchParams.delete('activity'); else url.searchParams.set('activity', activity);
        if (perPage === 15) url.searchParams.delete('limit'); else url.searchParams.set('limit', String(perPage));
        if (custFilterState.page === 1) url.searchParams.delete('page'); else url.searchParams.set('page', String(custFilterState.page));
        window.history.replaceState({}, '', url.toString());
    } catch (e) {}
}

function renderCustPagination(totalMatched, totalPages, startIdx, endIdx) {
    const bar  = document.getElementById('custPaginationBar');
    const info = document.getElementById('custPaginationInfo');
    const btns = document.getElementById('custPaginationButtons');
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
    const curPage     = custFilterState.page;

    info.innerHTML = `Showing <b>${showingFrom}–${showingTo}</b> of <b>${totalMatched}</b> customers (Page <b>${curPage}</b> of <b>${totalPages}</b>)`;

    if (totalPages <= 1) {
        btns.innerHTML = '';
        return;
    }

    let html = '';
    if (curPage > 1) {
        html += `<button type="button" onclick="goToCustPage(${curPage - 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">&laquo; Prev</button>`;
    }

    const startPg = Math.max(1, curPage - 2);
    const endPg   = Math.min(totalPages, curPage + 2);
    for (let p = startPg; p <= endPg; p++) {
        const activeCls = (p === curPage)
            ? 'bg-peacockGreen text-white border-peacockGreen'
            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';
        html += `<button type="button" onclick="goToCustPage(${p})" class="min-w-[28px] text-center px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer ${activeCls}">${p}</button>`;
    }

    if (curPage < totalPages) {
        html += `<button type="button" onclick="goToCustPage(${curPage + 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">Next &raquo;</button>`;
    }

    btns.innerHTML = html;
}

// =========================================================================
// MOBILE SEARCH TOGGLE & FILTER DRAWER
// =========================================================================
function toggleMobileCustSearch() {
    const bar = document.getElementById('mobileCustSearchBar');
    const inp = document.getElementById('mobileCustSearchInput');
    if (!bar) return;
    const isHidden = bar.classList.contains('hidden');
    bar.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) setTimeout(() => inp.focus(), 40);
}

function openMobileCustFilterModal() {
    document.getElementById('mobileCustFilterModal')?.classList.remove('hidden');
}

function closeMobileCustFilterModal() {
    document.getElementById('mobileCustFilterModal')?.classList.add('hidden');
}

document.getElementById('mobileCustFilterModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMobileCustFilterModal();
});

// =========================================================================
// CHECKBOX SELECTION & CUSTOM ANONYMIZE CONFIRM MODAL
// =========================================================================
const selectAllCustCb      = document.getElementById('selectAllCustCheckbox');
const custCheckboxes       = document.querySelectorAll('.cust-checkbox');
const bulkAnonymizeCustBtn = document.getElementById('bulkAnonymizeCustBtn');
const selectedCustCount    = document.getElementById('selectedCustCount');

function getVisibleCheckedCustomers() {
    const seen = new Set();
    return Array.from(document.querySelectorAll('.cust-checkbox:checked')).filter(cb => {
        const parent = cb.closest('.cust-desktop-row, .cust-mobile-item');
        if (!parent || parent.classList.contains('hidden')) return false;
        if (seen.has(cb.value)) return false;
        seen.add(cb.value);
        return true;
    });
}

function updateBulkAnonymizeCustState() {
    const checked = getVisibleCheckedCustomers();
    const count   = checked.length;
    if (selectedCustCount) selectedCustCount.textContent = count;

    if (bulkAnonymizeCustBtn) {
        if (count > 0) {
            bulkAnonymizeCustBtn.classList.remove('hidden');
            bulkAnonymizeCustBtn.classList.add('inline-flex');
        } else {
            bulkAnonymizeCustBtn.classList.add('hidden');
            bulkAnonymizeCustBtn.classList.remove('inline-flex');
        }
    }

    const visibleDesktopCbs = Array.from(document.querySelectorAll('.cust-desktop-row:not(.hidden) .cust-checkbox'));
    if (selectAllCustCb) {
        selectAllCustCb.checked = visibleDesktopCbs.length > 0 && visibleDesktopCbs.every(cb => cb.checked);
    }
}

if (selectAllCustCb) {
    selectAllCustCb.addEventListener('change', function () {
        document.querySelectorAll('.cust-desktop-row:not(.hidden) .cust-checkbox').forEach(cb => {
            cb.checked = selectAllCustCb.checked;
        });
        updateBulkAnonymizeCustState();
    });
}

custCheckboxes.forEach(cb => cb.addEventListener('change', updateBulkAnonymizeCustState));

function openSingleAnonymizeConfirmModal(custId, custName) {
    const modal      = document.getElementById('confirmAnonymizeModal');
    const heading    = document.getElementById('anonConfirmHeading');
    const body       = document.getElementById('anonConfirmBody');
    const proceedBtn = document.getElementById('anonConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = 'Approve Account Deletion?';
    body.innerHTML = `Are you sure you want to anonymize <strong class="text-slate-800">${escHtml(custName)}</strong>? Personal name, email, phone & address will be erased while preserving order history.`;

    proceedBtn.onclick = function () {
        document.getElementById('singleAnonCustId').value = custId;
        document.getElementById('singleAnonymizeCustForm').submit();
    };
    modal.classList.remove('hidden');
}

function openBulkAnonymizeConfirmModal() {
    const checked = getVisibleCheckedCustomers();
    if (checked.length === 0) return;

    const modal      = document.getElementById('confirmAnonymizeModal');
    const heading    = document.getElementById('anonConfirmHeading');
    const body       = document.getElementById('anonConfirmBody');
    const proceedBtn = document.getElementById('anonConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = `Anonymize ${checked.length} Selected Account(s)?`;
    body.innerHTML = `Are you sure you want to erase personal details for <strong class="text-slate-800">${checked.length} selected customer(s)</strong>?`;

    proceedBtn.onclick = function () {
        const container = document.getElementById('bulkAnonymizeCustInputs');
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'selected_customers[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        document.getElementById('bulkAnonymizeCustForm').submit();
    };
    modal.classList.remove('hidden');
}

function closeAnonymizeConfirmModal() {
    document.getElementById('confirmAnonymizeModal')?.classList.add('hidden');
}

document.getElementById('confirmAnonymizeModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeAnonymizeConfirmModal();
});

// =========================================================================
// CUSTOMER HISTORY MODAL (RENTED & PURCHASED JEWELLERY DETAILS)
// =========================================================================
const historyModal = document.getElementById('historyModal');

function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function formatInr(val) {
    const num = Number(val) || 0;
    return '₹' + num.toLocaleString('en-IN', { maximumFractionDigits: 2 });
}

function statusBadgeHtml(rawStatus) {
    const st = String(rawStatus || 'Pending').trim();
    const low = st.toLowerCase();
    let cls = 'bg-slate-100 text-slate-700';
    if (['paid', 'confirmed', 'completed', 'returned', 'delivered'].includes(low)) {
        cls = 'bg-emerald-50 text-emerald-700 border border-emerald-200/70';
    } else if (['dispatched', 'active', 'in_transit'].includes(low)) {
        cls = 'bg-sky-50 text-peacockBlue border border-sky-200/70';
    } else if (['pending', 'pending_payment', 'awaiting payment'].includes(low)) {
        cls = 'bg-amber-50 text-amber-800 border border-amber-200/70';
    } else if (['cancelled', 'canceled', 'rejected', 'failed'].includes(low)) {
        cls = 'bg-rose-50 text-rose-700 border border-rose-200/70';
    }
    return `<span class="inline-block px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wide ${cls}">${escHtml(st.replace(/_/g, ' '))}</span>`;
}

function thumbHtml(imgUrl, altText) {
    if (imgUrl) {
        return `<img src="${escHtml(imgUrl)}" alt="${escHtml(altText)}" class="w-12 h-12 sm:w-14 sm:h-14 rounded-xl object-cover border border-slate-200 shrink-0 bg-slate-50">`;
    }
    return `<div class="w-12 h-12 sm:w-14 sm:h-14 rounded-xl bg-gradient-to-br from-peacockBlue to-peacockGreen text-champagneGold font-serif font-bold text-xs grid place-items-center shrink-0">SH</div>`;
}

function switchModalFilterTab(tab, btnEl) {
    document.querySelectorAll('.hist-tab-btn').forEach(b => {
        b.classList.remove('bg-peacockBlue', 'text-white');
        b.classList.add('bg-slate-100', 'text-slate-600');
    });
    btnEl.classList.remove('bg-slate-100', 'text-slate-600');
    btnEl.classList.add('bg-peacockBlue', 'text-white');

    const rentalSec = document.getElementById('histRentalsSection');
    const salesSec  = document.getElementById('histSalesSection');
    if (tab === 'all') {
        rentalSec?.classList.remove('hidden');
        salesSec?.classList.remove('hidden');
    } else if (tab === 'rentals') {
        rentalSec?.classList.remove('hidden');
        salesSec?.classList.add('hidden');
    } else if (tab === 'sales') {
        rentalSec?.classList.add('hidden');
        salesSec?.classList.remove('hidden');
    }
}

async function openCustomerHistory(customerId) {
    const body   = document.getElementById('historyModalBody');
    const nameEl = document.getElementById('histCustName');
    const metaEl = document.getElementById('histCustMeta');

    nameEl.textContent = 'Customer History';
    metaEl.textContent = 'Loading profile...';
    body.innerHTML = '<div class="py-12 text-center text-slate-400">Fetching rental &amp; purchase records...</div>';

    historyModal.classList.remove('hidden');
    document.body.classList.add('overflow-hidden');

    try {
        const res  = await fetch(`customers.php?ajax_history=1&customer_id=${customerId}`);
        const data = await res.json();

        if (!data.ok) {
            body.innerHTML = `<div class="py-10 text-center text-rose-600 font-semibold">${escHtml(data.message)}</div>`;
            return;
        }

        const c       = data.customer;
        const rentals = data.rentals || [];
        const sales   = data.sales || [];

        nameEl.textContent = c.full_name || `Customer #${c.id}`;
        metaEl.textContent = [c.phone, c.email, c.city].filter(Boolean).join(' • ');

        let totalSpent = 0;
        rentals.forEach(r => totalSpent += parseFloat(r.computed_total ?? r.total_amount ?? r.rental_charge ?? 0) || 0);
        sales.forEach(s => totalSpent += parseFloat(s.computed_total ?? s.total_amount ?? 0) || 0);

        let html = `
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 sm:gap-3">
                <div class="p-3 sm:p-3.5 rounded-xl bg-[#F2F8FB] border border-sky-100 flex sm:block items-center justify-between">
                    <span class="text-[11px] font-medium text-slate-500">Rented Jewellery</span>
                    <strong class="text-base sm:text-lg font-bold text-peacockBlue block">${rentals.length} Booking${rentals.length === 1 ? '' : 's'}</strong>
                </div>
                <div class="p-3 sm:p-3.5 rounded-xl bg-[#FAF8F2] border border-amber-200/70 flex sm:block items-center justify-between">
                    <span class="text-[11px] font-medium text-slate-500">Purchased Jewellery</span>
                    <strong class="text-base sm:text-lg font-bold text-amber-800 block">${sales.length} Order${sales.length === 1 ? '' : 's'}</strong>
                </div>
                <div class="p-3 sm:p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200/70 flex sm:block items-center justify-between">
                    <span class="text-[11px] font-medium text-slate-500">Total Value</span>
                    <strong class="text-base sm:text-lg font-bold text-emerald-800 block">${formatInr(totalSpent)}</strong>
                </div>
            </div>
        `;

        if (c.address || c.city) {
            html += `
                <div class="p-3 sm:p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 text-slate-600 text-[11px] sm:text-xs">
                    <strong class="text-slate-800">Saved Address:</strong> ${escHtml([c.address, c.city].filter(Boolean).join(', '))}
                </div>
            `;
        }

        html += `
            <div class="flex flex-wrap items-center gap-2 pt-1">
                <button type="button" onclick="switchModalFilterTab('all', this)"
                        class="hist-tab-btn px-3 py-1.5 rounded-full text-[11px] font-semibold bg-peacockBlue text-white transition cursor-pointer">
                    All (${rentals.length + sales.length})
                </button>
                <button type="button" onclick="switchModalFilterTab('rentals', this)"
                        class="hist-tab-btn px-3 py-1.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600 hover:bg-slate-200/70 transition cursor-pointer">
                    Rented Items (${rentals.length})
                </button>
                <button type="button" onclick="switchModalFilterTab('sales', this)"
                        class="hist-tab-btn px-3 py-1.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600 hover:bg-slate-200/70 transition cursor-pointer">
                    Purchased Items (${sales.length})
                </button>
            </div>
        `;

        // 1. RENTED JEWELLERY SECTION
        html += `<div id="histRentalsSection" class="space-y-3">
            <h4 class="font-bold text-xs sm:text-sm text-peacockBlue flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-peacockBlue"></span>
                Rented Jewellery Details (${rentals.length})
            </h4>`;

        if (rentals.length === 0) {
            html += `<p class="p-4 rounded-xl bg-slate-50 text-slate-400 text-center">No rental bookings recorded for this customer.</p>`;
        } else {
            html += `<div class="space-y-3">`;
            rentals.forEach(r => {
                const prodTitle = r.product_title || r.jewellery_name || `Jewellery Set #${r.product_id || r.id}`;
                const prodSku   = r.product_sku ? `SKU: ${escHtml(r.product_sku)}` : '';
                const unitInfo  = [r.unit_code, r.unit_name].filter(Boolean).join(' • ');
                const refCode   = r.booking_number || r.booking_code || `#${r.id}`;
                const sDate     = r.start_date || '-';
                const eDate     = r.end_date || '-';
                const blkUntil  = r.blocked_until ? ` (Buffer till ${escHtml(r.blocked_until)})` : '';
                const rentAmt   = parseFloat(r.computed_rent ?? r.rental_charge ?? 0) || 0;
                const depAmt    = parseFloat(r.computed_deposit ?? r.security_deposit ?? 0) || 0;
                const totAmt    = parseFloat(r.computed_total ?? 0) || 0;
                const bStat     = r.booking_status || r.status || 'Confirmed';
                const pStat     = r.payment_status || 'Pending';
                const notes     = r.inspection_notes || r.notes || '';

                html += `
                    <div class="p-3.5 sm:p-4 rounded-2xl border border-slate-200 bg-white hover:border-peacockBlue/40 transition space-y-3">
                        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                            <div class="flex items-start gap-3 min-w-0">
                                ${thumbHtml(r.product_image_url, prodTitle)}
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="px-2 py-0.5 rounded bg-[#F2F8FB] text-peacockBlue font-mono font-bold text-[10px]">${escHtml(refCode)}</span>
                                        ${prodSku ? `<span class="text-[10px] font-mono text-slate-400">${prodSku}</span>` : ''}
                                    </div>
                                    <p class="font-bold text-slate-800 text-xs sm:text-sm mt-1 break-words">${escHtml(prodTitle)}</p>
                                    ${unitInfo ? `<p class="text-[11px] text-peacockGreen font-medium mt-0.5">Physical Unit: ${escHtml(unitInfo)}</p>` : ''}
                                </div>
                            </div>

                            <div class="flex sm:flex-col items-center sm:items-end justify-between gap-1.5 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-slate-100">
                                <p class="font-bold text-sm text-peacockBlue">${formatInr(totAmt)}</p>
                                <div class="flex flex-wrap items-center gap-1">
                                    ${statusBadgeHtml(bStat)}
                                    ${statusBadgeHtml('Pay: ' + pStat)}
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-2.5 border-t border-slate-100 text-[11px] text-slate-600 bg-slate-50/70 p-2.5 rounded-xl">
                            <div>
                                <span class="text-slate-400 block">Rental Period</span>
                                <strong class="text-slate-800">${escHtml(sDate)} → ${escHtml(eDate)}</strong>
                                <span class="block text-[10px] text-slate-400">${blkUntil}</span>
                            </div>
                            <div>
                                <span class="text-slate-400 block">Rent &amp; Deposit</span>
                                <strong class="text-slate-800">Rent: ${formatInr(rentAmt)}</strong>
                                <span class="block text-[10px] text-slate-500">Deposit: ${formatInr(depAmt)}</span>
                            </div>
                            <div>
                                <span class="text-slate-400 block">Source / Details</span>
                                <strong class="text-slate-800 capitalize">${escHtml(r.booking_source || 'Website')}</strong>
                                ${notes ? `<span class="block text-[10px] text-slate-500 line-clamp-2 mt-0.5">${escHtml(notes)}</span>` : ''}
                            </div>
                        </div>
                    </div>
                `;
            });
            html += `</div>`;
        }
        html += `</div>`;

        // 2. PURCHASED JEWELLERY SECTION
        html += `<div id="histSalesSection" class="space-y-3">
            <h4 class="font-bold text-xs sm:text-sm text-amber-800 flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-amber-600"></span>
                Purchased Jewellery Details (${sales.length})
            </h4>`;

        if (sales.length === 0) {
            html += `<p class="p-4 rounded-xl bg-slate-50 text-slate-400 text-center">No purchase orders recorded for this customer.</p>`;
        } else {
            html += `<div class="space-y-3">`;
            sales.forEach(s => {
                const orderRef  = s.order_number || s.booking_code || `#${s.id}`;
                const orderDate = s.created_at ? escHtml(s.created_at) : '-';
                const oStat     = s.order_status || s.status || 'Confirmed';
                const pStat     = s.payment_status || 'Pending';
                const payMethod = s.payment_method || '-';
                const shipAddr  = s.delivery_address || s.shipping_address || '';
                const totAmt    = parseFloat(s.computed_total ?? s.total_amount ?? 0) || 0;
                const items     = Array.isArray(s.items) ? s.items : [];

                let itemsListHtml = '';
                if (items.length > 0) {
                    itemsListHtml = `<div class="space-y-2">`;
                    items.forEach(it => {
                        const iTitle = it.product_title || `Product #${it.product_id || ''}`;
                        const iSku   = it.product_sku ? `SKU: ${escHtml(it.product_sku)}` : '';
                        const qty    = Number(it.quantity) || 1;
                        const uPrice = parseFloat(it.unit_price ?? it.price ?? 0) || 0;
                        const lTotal = parseFloat(it.total_price ?? (uPrice * qty)) || 0;

                        itemsListHtml += `
                            <div class="flex items-center justify-between gap-3 p-2.5 rounded-xl bg-[#FAF8F2]/80 border border-amber-200/60">
                                <div class="flex items-center gap-3 min-w-0">
                                    ${thumbHtml(it.product_image_url, iTitle)}
                                    <div class="min-w-0">
                                        <p class="font-bold text-slate-800 text-xs sm:text-[13px] break-words">${escHtml(iTitle)}</p>
                                        <p class="text-[11px] text-slate-500 mt-0.5">
                                            ${iSku ? `<span class="font-mono mr-2">${iSku}</span>` : ''}
                                            <span>Qty: <strong>${qty}</strong> × ${formatInr(uPrice)}</span>
                                        </p>
                                    </div>
                                </div>
                                <div class="font-bold text-amber-900 text-xs shrink-0">${formatInr(lTotal)}</div>
                            </div>
                        `;
                    });
                    itemsListHtml += `</div>`;
                } else {
                    itemsListHtml = `<p class="text-[11px] text-slate-500 italic">Order #${escHtml(orderRef)} (Item details not linked)</p>`;
                }

                html += `
                    <div class="p-3.5 sm:p-4 rounded-2xl border border-slate-200 bg-white hover:border-amber-400/60 transition space-y-3">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="px-2 py-0.5 rounded bg-amber-50 text-amber-900 border border-amber-200/70 font-mono font-bold text-[10px]">${escHtml(orderRef)}</span>
                                    <span class="text-[11px] text-slate-400">${orderDate}</span>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center justify-between sm:justify-end gap-2">
                                <div class="flex items-center gap-1">
                                    ${statusBadgeHtml(oStat)}
                                    ${statusBadgeHtml('Pay: ' + pStat)}
                                </div>
                                <strong class="text-sm font-bold text-amber-800">${formatInr(totAmt)}</strong>
                            </div>
                        </div>

                        ${itemsListHtml}

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-2 text-[11px] text-slate-600">
                            <div>
                                <span class="text-slate-400">Payment Mode:</span>
                                <strong class="text-slate-800 uppercase">${escHtml(payMethod)}</strong>
                                ${s.transaction_id ? `<span class="font-mono text-[10px] text-slate-400 block">Txn: ${escHtml(s.transaction_id)}</span>` : ''}
                            </div>
                            ${shipAddr ? `
                            <div>
                                <span class="text-slate-400">Delivery Address:</span>
                                <span class="text-slate-700 font-medium block">${escHtml(shipAddr)}</span>
                            </div>` : ''}
                        </div>
                    </div>
                `;
            });
            html += `</div>`;
        }
        html += `</div>`;

        body.innerHTML = html;
    } catch (err) {
        body.innerHTML = `<div class="py-10 text-center text-rose-600 font-semibold">Failed to load customer history.</div>`;
    }
}

function closeCustomerHistory() {
    historyModal.classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
}

historyModal.addEventListener('click', e => {
    if (e.target === historyModal) closeCustomerHistory();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        if (!historyModal.classList.contains('hidden')) closeCustomerHistory();
        closeAnonymizeConfirmModal();
        closeMobileCustFilterModal();
    }
});

// Initialize filters & pagination on page load
document.addEventListener('DOMContentLoaded', function () {
    applyCustFiltersAndPagination();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>