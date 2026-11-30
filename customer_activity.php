<?php
// C:\xampp\htdocs\sh-ornate-admin\customer_activity.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Ensure `customer_activity_logs` table exists
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `customer_activity_logs` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `customer_id` INT(11) DEFAULT NULL,
        `customer_name` VARCHAR(150) DEFAULT NULL,
        `customer_phone` VARCHAR(40) DEFAULT NULL,
        `session_id` VARCHAR(120) NOT NULL,
        `action_type` VARCHAR(50) NOT NULL,
        `product_id` INT(11) DEFAULT NULL,
        `product_title` VARCHAR(220) DEFAULT NULL,
        `mode` VARCHAR(20) DEFAULT NULL,
        `quantity` INT(11) DEFAULT NULL,
        `amount` DECIMAL(10,2) DEFAULT NULL,
        `details` TEXT DEFAULT NULL,
        `checkout_status` VARCHAR(40) DEFAULT NULL,
        `page_url` VARCHAR(255) DEFAULT NULL,
        `ip_address` VARCHAR(45) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_act_cust` (`customer_id`),
        KEY `idx_act_prod` (`product_id`),
        KEY `idx_act_type` (`action_type`),
        KEY `idx_act_sess` (`session_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Handle bulk or single delete
$toastData = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_groups'])) {
    $rawIds = (array)($_POST['group_event_ids'] ?? []);
    $allIds = [];
    foreach ($rawIds as $csv) {
        foreach (explode(',', (string)$csv) as $idStr) {
            $id = (int)$idStr;
            if ($id > 0) $allIds[] = $id;
        }
    }
    $allIds = array_values(array_unique($allIds));
    if (!empty($allIds)) {
        $in = implode(',', array_fill(0, count($allIds), '?'));
        $pdo->prepare("DELETE FROM customer_activity_logs WHERE id IN ($in)")->execute($allIds);
        $toastData = ['type' => 'success', 'text' => 'Selected customer activity cycle(s) deleted.'];
    }
}

// Dynamically inspect `customers` and `products` columns
$custCols = [];
try { $custCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}

$prodCols = [];
try { $prodCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}

$custNameParts = ["NULLIF(a.customer_name, '')"];
if (in_array('full_name', $custCols, true)) $custNameParts[] = "NULLIF(c.full_name, '')";
if (in_array('name', $custCols, true))      $custNameParts[] = "NULLIF(c.name, '')";
$custNameParts[] = "'Guest Visitor'";
$custNameExpr = "COALESCE(" . implode(', ', $custNameParts) . ")";

$custPhoneParts = ["NULLIF(a.customer_phone, '')"];
if (in_array('phone', $custCols, true))    $custPhoneParts[] = "NULLIF(c.phone, '')";
if (in_array('mobile', $custCols, true))   $custPhoneParts[] = "NULLIF(c.mobile, '')";
if (in_array('whatsapp', $custCols, true)) $custPhoneParts[] = "NULLIF(c.whatsapp, '')";
$custPhoneParts[] = "''";
$custPhoneExpr = "COALESCE(" . implode(', ', $custPhoneParts) . ")";

$prodTitleParts = ["NULLIF(a.product_title, '')"];
if (in_array('title', $prodCols, true)) $prodTitleParts[] = "NULLIF(p.title, '')";
if (in_array('name', $prodCols, true))  $prodTitleParts[] = "NULLIF(p.name, '')";
$prodTitleParts[] = "''";
$prodTitleExpr = "COALESCE(" . implode(', ', $prodTitleParts) . ")";

$prodSkuExpr = in_array('sku', $prodCols, true)
    ? "p.sku"
    : (in_array('sku_code', $prodCols, true) ? "p.sku_code" : "''");

// Initial URL params for client-side live filtering & pagination
$initSearch   = trim((string)($_GET['q'] ?? ''));
$initStatus   = trim((string)($_GET['status'] ?? 'all'));
$initVisitor  = trim((string)($_GET['visitor'] ?? 'all'));
$initPerPage  = max(5, min(100, (int)($_GET['limit'] ?? 15)));
$initPage     = max(1, (int)($_GET['page'] ?? 1));

// Fetch raw events in chronological order
$sql = "
    SELECT a.*,
           $custNameExpr  AS resolved_name,
           $custPhoneExpr AS resolved_phone,
           $prodTitleExpr AS resolved_product,
           $prodSkuExpr   AS product_sku
    FROM customer_activity_logs a
    LEFT JOIN customers c ON a.customer_id = c.id
    LEFT JOIN products p ON a.product_id = p.id
    ORDER BY a.id ASC
    LIMIT 2000
";
$rawEvents = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

function formatSingleStep(array $ev): array
{
    $t    = $ev['action_type'];
    $qty  = (int)($ev['quantity'] ?? 1);
    $det  = trim((string)($ev['details'] ?? ''));
    $time = date('d M Y, h:i A', strtotime($ev['created_at']));

    return match ($t) {
        'check_availability' => [
            'title' => 'Checked Date Availability',
            'desc'  => $det !== '' ? $det : 'Checked rental calendar dates for this product',
            'icon'  => 'bi-calendar-check-fill',
            'color' => 'bg-indigo-100 text-indigo-700 border-indigo-200',
            'time'  => $time,
        ],
        'add_to_cart' => [
            'title' => "Added to Cart (Qty: $qty)",
            'desc'  => $det !== '' ? $det : "Added $qty item(s) to shopping bag",
            'icon'  => 'bi-bag-plus-fill',
            'color' => 'bg-emerald-100 text-emerald-700 border-emerald-200',
            'time'  => $time,
        ],
        'update_cart_qty' => [
            'title' => "Changed Quantity to $qty",
            'desc'  => $det !== '' ? $det : "Updated cart quantity to $qty",
            'icon'  => 'bi-123',
            'color' => 'bg-sky-100 text-sky-700 border-sky-200',
            'time'  => $time,
        ],
        'update_cart_dates' => [
            'title' => 'Changed Rental Dates in Cart',
            'desc'  => $det !== '' ? $det : 'Updated selected rental dates',
            'icon'  => 'bi-calendar-range',
            'color' => 'bg-cyan-100 text-cyan-700 border-cyan-200',
            'time'  => $time,
        ],
        'remove_from_cart' => [
            'title' => 'Removed Product from Cart',
            'desc'  => $det !== '' ? $det : 'Removed this item from their cart',
            'icon'  => 'bi-trash3-fill',
            'color' => 'bg-rose-100 text-rose-700 border-rose-200',
            'time'  => $time,
        ],
        'clear_cart' => [
            'title' => 'Cleared Entire Cart',
            'desc'  => $det !== '' ? $det : 'Emptied all items from shopping bag',
            'icon'  => 'bi-x-circle-fill',
            'color' => 'bg-rose-100 text-rose-700 border-rose-200',
            'time'  => $time,
        ],
        'checkout_started' => [
            'title' => 'Went to Checkout — Did Not Pay',
            'desc'  => $det !== '' ? $det : 'Opened checkout without completing payment',
            'icon'  => 'bi-exclamation-triangle-fill',
            'color' => 'bg-amber-100 text-amber-800 border-amber-300',
            'time'  => $time,
        ],
        default => [
            'title' => ucwords(str_replace('_', ' ', $t)),
            'desc'  => $det !== '' ? $det : 'Customer action recorded',
            'icon'  => 'bi-activity',
            'color' => 'bg-slate-100 text-slate-700 border-slate-200',
            'time'  => $time,
        ],
    };
}

// Group events into cycles per Customer + Product.
// Confirmed orders (`order_placed` or completed checkout) close and exclude the cycle.
$groupedJourneys = [];
$cycleCounter    = [];

foreach ($rawEvents as $ev) {
    $custKey = ((int)($ev['customer_id'] ?? 0) > 0)
        ? 'cust_' . (int)$ev['customer_id']
        : 'sess_' . (string)$ev['session_id'];
    $prodKey = ((int)($ev['product_id'] ?? 0) > 0)
        ? 'prod_' . (int)$ev['product_id']
        : 'bag';

    $baseKey = $custKey . '__' . $prodKey;

    if (!isset($cycleCounter[$baseKey])) {
        $cycleCounter[$baseKey] = 1;
    }

    $episodeNum = $cycleCounter[$baseKey];
    $groupKey   = $baseKey . '__ep_' . $episodeNum;

    $isOrderConfirmed = ($ev['action_type'] === 'order_placed')
        || ($ev['action_type'] === 'checkout_started' && ($ev['checkout_status'] ?? '') === 'completed');

    if ($isOrderConfirmed) {
        if (isset($groupedJourneys[$groupKey])) {
            $groupedJourneys[$groupKey]['is_confirmed_order'] = true;
        }
        $cycleCounter[$baseKey]++;
        continue;
    }

    if (!isset($groupedJourneys[$groupKey])) {
        $groupedJourneys[$groupKey] = [
            'group_key'          => $groupKey,
            'episode_num'        => $episodeNum,
            'customer_id'        => (int)($ev['customer_id'] ?? 0),
            'resolved_name'      => $ev['resolved_name'] ?: 'Guest Visitor',
            'resolved_phone'     => $ev['resolved_phone'] ?: '',
            'session_id'         => $ev['session_id'],
            'product_id'         => (int)($ev['product_id'] ?? 0),
            'resolved_product'   => $ev['resolved_product'] ?: 'Full Shopping Bag / Checkout',
            'product_sku'        => $ev['product_sku'] ?: '',
            'latest_action'      => $ev['action_type'],
            'checkout_status'    => $ev['checkout_status'] ?? '',
            'latest_qty'         => (int)($ev['quantity'] ?? 0),
            'latest_amount'      => (float)($ev['amount'] ?? 0),
            'last_updated'       => $ev['created_at'],
            'last_id'            => (int)$ev['id'],
            'event_ids'          => [],
            'steps'              => [],
            'action_types'       => [],
            'is_confirmed_order' => false,
        ];
    }

    if ($ev['resolved_name'] && $ev['resolved_name'] !== 'Guest Visitor') {
        $groupedJourneys[$groupKey]['resolved_name'] = $ev['resolved_name'];
    }
    if (!empty($ev['resolved_phone'])) {
        $groupedJourneys[$groupKey]['resolved_phone'] = $ev['resolved_phone'];
    }
    if (!empty($ev['resolved_product'])) {
        $groupedJourneys[$groupKey]['resolved_product'] = $ev['resolved_product'];
    }

    $groupedJourneys[$groupKey]['latest_action']   = $ev['action_type'];
    $groupedJourneys[$groupKey]['checkout_status'] = $ev['checkout_status'] ?? '';
    if (!empty($ev['quantity'])) {
        $groupedJourneys[$groupKey]['latest_qty'] = (int)$ev['quantity'];
    }
    if ($ev['action_type'] === 'remove_from_cart' || $ev['action_type'] === 'clear_cart') {
        $groupedJourneys[$groupKey]['latest_qty'] = 0;
    }
    if (!empty($ev['amount']) && (float)$ev['amount'] > 0) {
        $groupedJourneys[$groupKey]['latest_amount'] = (float)$ev['amount'];
    }

    $groupedJourneys[$groupKey]['last_updated']   = $ev['created_at'];
    $groupedJourneys[$groupKey]['last_id']        = (int)$ev['id'];
    $groupedJourneys[$groupKey]['event_ids'][]    = (int)$ev['id'];
    $groupedJourneys[$groupKey]['action_types'][] = $ev['action_type'];
    $groupedJourneys[$groupKey]['steps'][]        = formatSingleStep($ev);

    if (in_array($ev['action_type'], ['remove_from_cart', 'clear_cart'], true)) {
        $cycleCounter[$baseKey]++;
    }
}

$groupedJourneys = array_values(array_filter(
    $groupedJourneys,
    fn(array $g): bool => empty($g['is_confirmed_order']) && !empty($g['steps'])
));

usort($groupedJourneys, fn($a, $b) => $b['last_id'] <=> $a['last_id']);

// KPI Summary Metrics
$totalCount          = count($groupedJourneys);
$unpaidCheckoutCount = 0;
$inCartCount         = 0;
$availChecksCount    = 0;
$removedCartCount    = 0;

foreach ($groupedJourneys as &$g) {
    $la = $g['latest_action'];
    if ($la === 'checkout_started') {
        $unpaidCheckoutCount++;
        $g['status_key'] = 'unpaid_checkout';
    } elseif (in_array($la, ['add_to_cart', 'update_cart_qty', 'update_cart_dates'], true)) {
        $inCartCount++;
        $g['status_key'] = 'in_cart';
    } elseif ($la === 'check_availability') {
        $availChecksCount++;
        $g['status_key'] = 'check_availability';
    } elseif (in_array($la, ['remove_from_cart', 'clear_cart'], true)) {
        $removedCartCount++;
        $g['status_key'] = 'remove_from_cart';
    } else {
        $g['status_key'] = 'other';
    }

    $hasPhone = (trim((string)$g['resolved_phone']) !== '');
    $g['visitor_key'] = ($g['customer_id'] > 0 || $hasPhone) ? 'registered' : 'guest';
}
unset($g);

function getJourneyStatusBadge(array $g): array
{
    $la = $g['latest_action'];
    if ($la === 'remove_from_cart' || $la === 'clear_cart') {
        $wasAdded = in_array('add_to_cart', $g['action_types'], true);
        return [
            $wasAdded ? 'Added → Removed' : 'Removed from Cart',
            'bg-rose-50 text-rose-700 border border-rose-200/80',
            'bg-rose-100 text-rose-700',
            'bi-trash3-fill'
        ];
    }
    if ($la === 'checkout_started') {
        return [
            'Checkout — Not Paid',
            'bg-amber-50 text-amber-800 border border-amber-200/80',
            'bg-amber-100 text-amber-800',
            'bi-exclamation-triangle-fill'
        ];
    }
    if (in_array($la, ['add_to_cart', 'update_cart_qty', 'update_cart_dates'], true)) {
        return [
            'In Cart (Qty ' . max(1, $g['latest_qty']) . ')',
            'bg-emerald-50 text-emerald-700 border border-emerald-200/80',
            'bg-teal-50 text-peacockGreen',
            'bi-bag-plus-fill'
        ];
    }
    if ($la === 'check_availability') {
        return [
            'Checked Availability',
            'bg-indigo-50 text-indigo-700 border border-indigo-200/80',
            'bg-indigo-50 text-indigo-700',
            'bi-calendar-check-fill'
        ];
    }
    return [
        ucwords(str_replace('_', ' ', $la)),
        'bg-slate-100 text-slate-700 border border-slate-200',
        'bg-slate-100 text-slate-700',
        'bi-activity'
    ];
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
#journeyModal:not(.hidden),
#confirmDeleteActModal:not(.hidden),
#mobileActFilterModal:not(.hidden) {
    animation: modalBackdropFade 0.18s ease-out forwards;
}
#journeyModal:not(.hidden) > div,
#confirmDeleteActModal:not(.hidden) > div,
#mobileActFilterModal:not(.hidden) > div {
    animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>

<!-- TOP-RIGHT FLOATING TOAST CONTAINER -->
<div id="adminToastContainer" class="fixed top-5 right-5 z-[9999] flex flex-col gap-2.5 max-w-sm w-full pointer-events-none"></div>

<div class="space-y-4">
    <!-- COMPACT KPI SUMMARY CARDS (MATCHING CUSTOMERS.PHP STYLE) -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-2.5 sm:gap-3">
        <div onclick="syncAndFilterAct('status', 'all')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/80 shadow-xs cursor-pointer hover:border-peacockBlue/50 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">All Active Cycles</span>
            <div class="text-lg sm:text-xl font-bold text-slate-800 mt-0.5"><?= number_format($totalCount) ?></div>
        </div>
        <div onclick="syncAndFilterAct('status', 'unpaid_checkout')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-amber-200/80 shadow-xs cursor-pointer hover:border-amber-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Checkout — Not Paid</span>
            <div class="text-lg sm:text-xl font-bold text-amber-600 mt-0.5"><?= number_format($unpaidCheckoutCount) ?></div>
        </div>
        <div onclick="syncAndFilterAct('status', 'in_cart')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-teal-200/80 shadow-xs cursor-pointer hover:border-peacockGreen transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Currently in Cart</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5"><?= number_format($inCartCount) ?></div>
        </div>
        <div onclick="syncAndFilterAct('status', 'check_availability')"
             class="bg-white px-3.5 py-2.5 rounded-xl border border-indigo-200/80 shadow-xs cursor-pointer hover:border-indigo-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Checked Availability</span>
            <div class="text-lg sm:text-xl font-bold text-indigo-700 mt-0.5"><?= number_format($availChecksCount) ?></div>
        </div>
        <div onclick="syncAndFilterAct('status', 'remove_from_cart')"
             class="col-span-2 lg:col-span-1 bg-white px-3.5 py-2.5 rounded-xl border border-rose-200/80 shadow-xs cursor-pointer hover:border-rose-400 transition">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Removed from Cart</span>
            <div class="text-lg sm:text-xl font-bold text-rose-600 mt-0.5"><?= number_format($removedCartCount) ?></div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MAIN CUSTOMER ACTIVITY CONTAINER (MATCHING CUSTOMERS.PHP UX)          -->
    <!-- ===================================================================== -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <!-- CARD HEADER BAR -->
        <div class="px-4 sm:px-6 py-3 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <h3 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Customer Activity Tracking</h3>
                <span id="actVisibleCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= $totalCount ?> cycles)</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- BULK DELETE BUTTON -->
                <button type="button" id="bulkDeleteActBtn" onclick="openBulkDeleteActConfirmModal()"
                        class="hidden items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition cursor-pointer">
                    <i class="bi bi-trash3-fill"></i>
                    <span class="hidden sm:inline">Delete</span>
                    <span>(<span id="selectedActCount">0</span>)</span>
                </button>

                <!-- MOBILE SEARCH ICON BUTTON (< lg) -->
                <button type="button" onclick="toggleMobileActSearch()"
                    title="Search Activity"
                    class="lg:hidden w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </button>

                <!-- MOBILE FILTER ICON BUTTON + BADGE (< lg) -->
                <button type="button" onclick="openMobileActFilterModal()"
                    title="Filter Activity"
                    class="lg:hidden relative w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span id="mobileActFilterBadge" class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold items-center justify-center">0</span>
                </button>

                <!-- LIVE RESET FILTERS BUTTON -->
                <button type="button" id="resetActFiltersBtn" onclick="resetAllActFilters()"
                    class="hidden items-center gap-1 text-xs font-semibold text-rose-700 hover:underline px-2 cursor-pointer">
                    <i class="bi bi-x-circle"></i> Reset
                </button>
            </div>
        </div>

        <!-- MOBILE EXPANDABLE AUTO-SEARCH BAR (< lg ONLY) -->
        <div id="mobileActSearchBar" class="<?= $initSearch !== '' ? '' : 'hidden' ?> lg:hidden px-4 py-2 bg-slate-50 border-b border-slate-200/80">
            <div class="relative flex items-center">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input type="search" id="mobileActSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                    oninput="syncAndFilterAct('q', this.value)"
                    placeholder="Search customer, phone, product, SKU..."
                    class="w-full pl-9 pr-8 py-1.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
                <button type="button" id="mobileActSearchClearBtn" onclick="syncAndFilterAct('q', '')"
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
                    <input type="text" id="desktopActSearchInput" value="<?= htmlspecialchars($initSearch) ?>"
                        oninput="syncAndFilterAct('q', this.value)"
                        placeholder="Search by customer, phone, product title or SKU..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                </div>

                <!-- Activity Stage Filter -->
                <div class="col-span-3">
                    <select id="desktopActStatusSelect" onchange="syncAndFilterAct('status', this.value)"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="all"                <?= $initStatus === 'all' ? 'selected' : '' ?>>Stage: All Active Cycles</option>
                        <option value="unpaid_checkout"    <?= $initStatus === 'unpaid_checkout' ? 'selected' : '' ?>>Checkout — Not Paid</option>
                        <option value="in_cart"            <?= $initStatus === 'in_cart' ? 'selected' : '' ?>>Currently in Cart</option>
                        <option value="check_availability" <?= $initStatus === 'check_availability' ? 'selected' : '' ?>>Checked Availability</option>
                        <option value="remove_from_cart"   <?= $initStatus === 'remove_from_cart' ? 'selected' : '' ?>>Removed from Cart</option>
                    </select>
                </div>

                <!-- Visitor Type Filter -->
                <div class="col-span-2">
                    <select id="desktopActVisitorSelect" onchange="syncAndFilterAct('visitor', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <option value="all"        <?= $initVisitor === 'all' ? 'selected' : '' ?>>Visitor: All</option>
                        <option value="registered" <?= $initVisitor === 'registered' ? 'selected' : '' ?>>Named / With Phone</option>
                        <option value="guest"      <?= $initVisitor === 'guest' ? 'selected' : '' ?>>Guest Session</option>
                    </select>
                </div>

                <!-- Items Per Page -->
                <div class="col-span-2">
                    <select id="desktopActLimitSelect" onchange="syncAndFilterAct('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen cursor-pointer">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>" <?= $initPerPage === $lim ? 'selected' : '' ?>>Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- HIDDEN BULK DELETE FORM -->
        <form id="bulkDeleteActForm" method="POST" action="customer_activity.php" class="hidden">
            <input type="hidden" name="delete_groups" value="1">
            <div id="bulkDeleteActInputs"></div>
        </form>

        <!-- ================================================================= -->
        <!-- MOBILE SINGLE-ROW COMPACT LIST (< md) — MATCHES CUSTOMERS.PHP     -->
        <!-- ================================================================= -->
        <div id="actMobileList" class="md:hidden divide-y divide-slate-100">
            <?php foreach ($groupedJourneys as $idx => $g):
                [$badgeLabel, $badgeClass, $avatarClass, $badgeIcon] = getJourneyStatusBadge($g);
                $phoneDigits = preg_replace('/\D+/', '', (string)$g['resolved_phone']);
                $eventCsv    = implode(',', $g['event_ids']);
                $searchHay   = strtolower(
                    ($g['resolved_name'] ?? '') . ' ' .
                    ($g['resolved_phone'] ?? '') . ' ' .
                    ($g['resolved_product'] ?? '') . ' ' .
                    ($g['product_sku'] ?? '')
                );
                $journeyPayload = htmlspecialchars(json_encode([
                    'customer' => $g['resolved_name'],
                    'phone'    => $g['resolved_phone'],
                    'product'  => $g['resolved_product'],
                    'sku'      => $g['product_sku'],
                    'status'   => $badgeLabel,
                    'episode'  => $g['episode_num'],
                    'steps'    => $g['steps'],
                ]), ENT_QUOTES, 'UTF-8');
            ?>
                <div data-idx="<?= $idx ?>"
                     data-status="<?= htmlspecialchars($g['status_key']) ?>"
                     data-visitor="<?= htmlspecialchars($g['visitor_key']) ?>"
                     data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>"
                     class="act-mobile-item px-3 py-2.5 flex items-center gap-2.5 text-xs <?= $g['status_key'] === 'unpaid_checkout' ? 'bg-amber-50/35' : '' ?>">
                    <input type="checkbox" value="<?= htmlspecialchars($eventCsv) ?>"
                           class="act-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen shrink-0">

                    <button type="button"
                            data-journey="<?= $journeyPayload ?>"
                            onclick="openJourneyModal(this)"
                            class="w-10 h-10 rounded-xl <?= $avatarClass ?> flex items-center justify-center text-sm shrink-0">
                        <i class="bi <?= $badgeIcon ?>"></i>
                    </button>

                    <div class="min-w-0 flex-1 cursor-pointer"
                         data-journey="<?= $journeyPayload ?>"
                         onclick="openJourneyModal(this)">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="font-bold text-peacockBlue truncate"><?= htmlspecialchars($g['resolved_name']) ?></span>
                            <?php if ($g['episode_num'] > 1): ?>
                                <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-bold text-[9px] shrink-0">
                                    #<?= (int)$g['episode_num'] ?>
                                </span>
                            <?php endif; ?>
                            <span class="text-[10px] text-slate-400 shrink-0 ml-auto"><?= date('d M', strtotime($g['last_updated'])) ?></span>
                        </div>
                        <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                            <span class="font-medium text-slate-700 truncate"><?= htmlspecialchars($g['resolved_product']) ?></span>
                            <span>•</span>
                            <span class="font-semibold text-peacockGreen shrink-0"><?= count($g['steps']) ?> <?= count($g['steps']) === 1 ? 'Step' : 'Steps' ?></span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button"
                                data-journey="<?= $journeyPayload ?>"
                                onclick="openJourneyModal(this)"
                                title="View Step-by-Step Activity"
                                class="p-1.5 rounded-lg border border-sky-100 bg-[#F2F8FB] text-peacockBlue hover:bg-peacockBlue hover:text-white transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                        </button>

                        <?php if (strlen($phoneDigits) >= 10):
                            $waPhone = strlen($phoneDigits) === 10 ? ('91' . $phoneDigits) : $phoneDigits;
                            $waMsg   = rawurlencode("Hi {$g['resolved_name']}! We noticed you were checking {$g['resolved_product']} on SH ORNATE. Need any help completing your booking?");
                        ?>
                            <a href="https://wa.me/<?= $waPhone ?>?text=<?= $waMsg ?>" target="_blank"
                               title="Follow up on WhatsApp"
                               class="p-1.5 rounded-lg bg-emerald-600 text-white hover:bg-emerald-700 transition">
                                <i class="bi bi-whatsapp text-xs leading-none"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- ================================================================= -->
        <!-- DESKTOP & TABLET TABLE VIEW (md+) — MATCHES CUSTOMERS.PHP         -->
        <!-- ================================================================= -->
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/70">
                        <th class="py-3.5 pl-6 pr-2 w-10">
                            <input type="checkbox" id="selectAllActCheckbox"
                                   class="w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer"
                                   title="Select All on This Page">
                        </th>
                        <th class="py-3.5 px-3">Customer</th>
                        <th class="py-3.5 px-3">Product</th>
                        <th class="py-3.5 px-3">Current Stage</th>
                        <th class="py-3.5 px-3">Steps</th>
                        <th class="py-3.5 px-3">Last Activity</th>
                        <th class="py-3.5 pl-3 pr-6 text-right">Journey &amp; Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($groupedJourneys as $idx => $g):
                        [$badgeLabel, $badgeClass, $avatarClass, $badgeIcon] = getJourneyStatusBadge($g);
                        $phoneDigits = preg_replace('/\D+/', '', (string)$g['resolved_phone']);
                        $lastStep    = end($g['steps']);
                        $eventCsv    = implode(',', $g['event_ids']);
                        $searchHay   = strtolower(
                            ($g['resolved_name'] ?? '') . ' ' .
                            ($g['resolved_phone'] ?? '') . ' ' .
                            ($g['resolved_product'] ?? '') . ' ' .
                            ($g['product_sku'] ?? '')
                        );
                        $journeyPayload = htmlspecialchars(json_encode([
                            'customer' => $g['resolved_name'],
                            'phone'    => $g['resolved_phone'],
                            'product'  => $g['resolved_product'],
                            'sku'      => $g['product_sku'],
                            'status'   => $badgeLabel,
                            'episode'  => $g['episode_num'],
                            'steps'    => $g['steps'],
                        ]), ENT_QUOTES, 'UTF-8');
                    ?>
                    <tr data-idx="<?= $idx ?>"
                        data-status="<?= htmlspecialchars($g['status_key']) ?>"
                        data-visitor="<?= htmlspecialchars($g['visitor_key']) ?>"
                        data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>"
                        class="act-desktop-row hover:bg-slate-50/80 transition <?= $g['status_key'] === 'unpaid_checkout' ? 'bg-amber-50/25' : '' ?>">
                        <td class="py-3.5 pl-6 pr-2 align-middle">
                            <input type="checkbox" value="<?= htmlspecialchars($eventCsv) ?>"
                                   class="act-checkbox w-4 h-4 rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen cursor-pointer">
                        </td>

                        <td class="py-3.5 px-3">
                            <p class="font-bold text-peacockBlue text-[13px]"><?= htmlspecialchars($g['resolved_name']) ?></p>
                            <?php if ($g['resolved_phone'] !== ''): ?>
                                <p class="text-[11px] font-mono text-slate-500 mt-0.5"><?= htmlspecialchars($g['resolved_phone']) ?></p>
                            <?php else: ?>
                                <p class="text-[11px] text-slate-400 mt-0.5">Guest Visitor</p>
                            <?php endif; ?>
                        </td>

                        <td class="py-3.5 px-3 max-w-xs">
                            <div class="flex items-center gap-1.5">
                                <p class="font-semibold text-slate-800 truncate"><?= htmlspecialchars($g['resolved_product']) ?></p>
                                <?php if ($g['episode_num'] > 1): ?>
                                    <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold shrink-0">
                                        Attempt #<?= (int)$g['episode_num'] ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <?php if ($g['product_sku'] !== ''): ?>
                                <p class="text-[11px] font-mono text-slate-400 mt-0.5"><?= htmlspecialchars($g['product_sku']) ?></p>
                            <?php endif; ?>
                        </td>

                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold <?= $badgeClass ?>">
                                <i class="bi <?= $badgeIcon ?>"></i>
                                <span><?= htmlspecialchars($badgeLabel) ?></span>
                            </span>
                            <p class="text-[11px] text-slate-400 mt-1 max-w-[220px] truncate">
                                <?= htmlspecialchars($lastStep['title'] ?? '') ?>
                            </p>
                        </td>

                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-lg bg-[#F2F8FB] text-peacockBlue font-semibold">
                                <?= count($g['steps']) ?> <?= count($g['steps']) === 1 ? 'Step' : 'Steps' ?>
                            </span>
                        </td>

                        <td class="py-3.5 px-3 whitespace-nowrap text-slate-500">
                            <p class="font-semibold text-slate-700"><?= date('d M Y', strtotime($g['last_updated'])) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= date('h:i A', strtotime($g['last_updated'])) ?></p>
                        </td>

                        <td class="py-3.5 pl-3 pr-6 text-right whitespace-nowrap">
                            <div class="inline-flex items-center justify-end gap-2">
                                <button type="button"
                                        data-journey="<?= $journeyPayload ?>"
                                        onclick="openJourneyModal(this)"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-[#E6F2F5] hover:bg-peacockBlue text-peacockBlue hover:text-white font-semibold text-[11px] transition cursor-pointer">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                    </svg>
                                    <span>View Steps</span>
                                </button>

                                <?php if (strlen($phoneDigits) >= 10):
                                    $waPhone = strlen($phoneDigits) === 10 ? ('91' . $phoneDigits) : $phoneDigits;
                                    $waMsg   = rawurlencode("Hi {$g['resolved_name']}! We noticed you were checking {$g['resolved_product']} on SH ORNATE. Need any help completing your booking?");
                                ?>
                                    <a href="https://wa.me/<?= $waPhone ?>?text=<?= $waMsg ?>" target="_blank"
                                       title="Follow up on WhatsApp"
                                       class="inline-flex items-center justify-center w-8 h-8 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs transition">
                                        <i class="bi bi-whatsapp"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- EMPTY STATE -->
        <div id="actEmptyState" class="<?= empty($groupedJourneys) ? '' : 'hidden' ?> py-12 px-4 text-center text-slate-400 text-xs">
            <i class="bi bi-activity text-2xl text-slate-300 block mb-1.5"></i>
            No customer activity cycles found matching your filters.
            <button type="button" onclick="resetAllActFilters()" class="text-peacockBlue font-semibold underline ml-1 cursor-pointer">Reset filters</button>
        </div>

        <!-- LIVE CLIENT-SIDE PAGINATION BAR -->
        <div id="actPaginationBar" class="hidden px-4 sm:px-6 py-3 bg-slate-50/70 border-t border-slate-100 flex-wrap items-center justify-between gap-3 text-xs">
            <span id="actPaginationInfo" class="text-slate-500 font-medium"></span>
            <div id="actPaginationButtons" class="flex flex-wrap items-center gap-1"></div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MOBILE AUTO-FILTER DRAWER / POPUP (< lg ONLY) — MATCHES CUSTOMERS.PHP -->
<!-- ===================================================================== -->
<div id="mobileActFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div class="px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockGreen" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 class="text-sm font-bold text-peacockGreen">Filter Activity (Auto-Applied)</h3>
            </div>
            <button type="button" onclick="closeMobileActFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Activity Stage</label>
                    <select id="mobileActStatusSelect" onchange="syncAndFilterAct('status', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="all">All Active Cycles</option>
                        <option value="unpaid_checkout">Checkout — Not Paid</option>
                        <option value="in_cart">Currently in Cart</option>
                        <option value="check_availability">Checked Availability</option>
                        <option value="remove_from_cart">Removed from Cart</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Visitor Type</label>
                    <select id="mobileActVisitorSelect" onchange="syncAndFilterAct('visitor', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="all">All Visitors</option>
                        <option value="registered">Named / Phone</option>
                        <option value="guest">Guest Session</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                <select id="mobileActLimitSelect" onchange="syncAndFilterAct('perPage', parseInt(this.value, 10))"
                    class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                    <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                        <option value="<?= $lim ?>">Show <?= $lim ?> / page</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center gap-2.5">
                <button type="button" onclick="resetAllActFilters(); closeMobileActFilterModal();"
                    class="flex-1 text-center py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                    Reset All
                </button>
                <button type="button" onclick="closeMobileActFilterModal()"
                    class="flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition">
                    Done
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: BULK DELETE CONFIRMATION                                 -->
<!-- ===================================================================== -->
<div id="confirmDeleteActModal" class="hidden fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-rose-50 text-rose-600 flex items-center justify-center mx-auto mb-3">
            <i class="bi bi-trash3-fill text-xl"></i>
        </div>
        <h3 id="delActConfirmHeading" class="text-base font-bold text-slate-800">Delete Selected Activity?</h3>
        <p id="delActConfirmBody" class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            This will permanently remove the selected customer activity cycle logs.
        </p>
        <div class="mt-5 flex items-center justify-center gap-3 text-xs">
            <button type="button" onclick="closeDeleteActConfirmModal()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition cursor-pointer">
                Cancel
            </button>
            <button type="button" id="delActConfirmProceedBtn"
                class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-semibold shadow-xs transition cursor-pointer">
                Yes, Delete
            </button>
        </div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: STEP-BY-STEP CUSTOMER ACTIVITY TIMELINE                  -->
<!-- ===================================================================== -->
<div id="journeyModal" class="hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/65 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full sm:max-w-lg rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] sm:max-h-[88vh]">
        <div class="px-4 sm:px-6 py-3.5 sm:py-4 bg-peacockBlue text-white flex items-center justify-between shrink-0">
            <div class="min-w-0 pr-3">
                <span id="jmCycleBadge" class="text-[10px] uppercase tracking-widest text-champagneGold font-semibold block">Customer Activity Timeline</span>
                <h3 id="jmCustomerName" class="text-sm sm:text-base font-bold leading-snug mt-0.5 truncate">Customer</h3>
                <p id="jmCustomerPhone" class="text-[11px] text-sky-100 font-mono truncate"></p>
            </div>
            <button type="button" onclick="closeJourneyModal()"
                    aria-label="Close"
                    class="w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 text-white grid place-items-center transition shrink-0 cursor-pointer">
                ✕
            </button>
        </div>

        <div class="px-4 sm:px-6 py-3 bg-slate-50 border-b border-slate-200 flex items-center justify-between gap-3 shrink-0">
            <div class="min-w-0">
                <span class="text-[10px] uppercase font-bold tracking-wider text-slate-400 block">Product / Bag</span>
                <div id="jmProductTitle" class="text-xs sm:text-sm font-bold text-slate-800 truncate"></div>
            </div>
            <span id="jmCurrentStatus" class="shrink-0 px-2.5 py-1 rounded-full text-[11px] font-bold bg-slate-200 text-slate-800"></span>
        </div>

        <div id="jmTimelineBody" class="p-4 sm:p-6 overflow-y-auto space-y-4"></div>

        <div class="px-4 sm:px-6 py-3 bg-slate-50 border-t border-slate-200 flex justify-end shrink-0">
            <button type="button" onclick="closeJourneyModal()"
                    class="w-full sm:w-auto px-5 py-2 rounded-xl bg-slate-800 text-white text-xs font-semibold hover:bg-slate-900 cursor-pointer">
                Close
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
// UNIFIED AUTO-FILTER + LIVE SEARCH + CLIENT-SIDE PAGINATION (ZERO RELOAD)
// =========================================================================
const actFilterState = {
    q: <?= json_encode($initSearch) ?>,
    status: <?= json_encode($initStatus) ?>,
    visitor: <?= json_encode($initVisitor) ?>,
    perPage: <?= (int)$initPerPage ?>,
    page: <?= (int)$initPage ?>
};

function syncAndFilterAct(key, val) {
    actFilterState[key] = val;
    if (key !== 'page') {
        actFilterState.page = 1;
    }

    const dSearch = document.getElementById('desktopActSearchInput');
    const mSearch = document.getElementById('mobileActSearchInput');
    const mClear  = document.getElementById('mobileActSearchClearBtn');
    if (dSearch && dSearch.value !== actFilterState.q) dSearch.value = actFilterState.q;
    if (mSearch && mSearch.value !== actFilterState.q) mSearch.value = actFilterState.q;
    if (mClear) mClear.classList.toggle('hidden', !actFilterState.q);

    const dStat = document.getElementById('desktopActStatusSelect');
    const mStat = document.getElementById('mobileActStatusSelect');
    if (dStat) dStat.value = actFilterState.status;
    if (mStat) mStat.value = actFilterState.status;

    const dVis = document.getElementById('desktopActVisitorSelect');
    const mVis = document.getElementById('mobileActVisitorSelect');
    if (dVis) dVis.value = actFilterState.visitor;
    if (mVis) mVis.value = actFilterState.visitor;

    const dLim = document.getElementById('desktopActLimitSelect');
    const mLim = document.getElementById('mobileActLimitSelect');
    if (dLim) dLim.value = String(actFilterState.perPage);
    if (mLim) mLim.value = String(actFilterState.perPage);

    applyActFiltersAndPagination();
}

function resetAllActFilters() {
    actFilterState.q       = '';
    actFilterState.status  = 'all';
    actFilterState.visitor = 'all';
    actFilterState.page    = 1;
    syncAndFilterAct('page', 1);
}

function goToActPage(targetPage) {
    actFilterState.page = Math.max(1, targetPage);
    applyActFiltersAndPagination();
}

function applyActFiltersAndPagination() {
    const qLower  = (actFilterState.q || '').trim().toLowerCase();
    const status  = actFilterState.status || 'all';
    const visitor = actFilterState.visitor || 'all';

    const desktopRows = Array.from(document.querySelectorAll('.act-desktop-row'));
    const mobileItems = Array.from(document.querySelectorAll('.act-mobile-item'));

    const matchingIndices = [];
    desktopRows.forEach(row => {
        const idx       = row.dataset.idx;
        const rowStat   = row.dataset.status || 'other';
        const rowVis    = row.dataset.visitor || 'guest';
        const searchOk  = (!qLower || (row.dataset.search || '').includes(qLower));
        const statusOk  = (status === 'all' || rowStat === status);
        const visitorOk = (visitor === 'all' || rowVis === visitor);

        if (searchOk && statusOk && visitorOk) {
            matchingIndices.push(idx);
        }
    });

    const totalMatched = matchingIndices.length;
    const perPage      = actFilterState.perPage;
    const totalPages   = Math.max(1, Math.ceil(totalMatched / perPage));
    if (actFilterState.page > totalPages) {
        actFilterState.page = totalPages;
    }

    const startIdx = (actFilterState.page - 1) * perPage;
    const endIdx   = startIdx + perPage;
    const pageSet  = new Set(matchingIndices.slice(startIdx, endIdx));

    desktopRows.forEach(row => {
        const show = pageSet.has(row.dataset.idx);
        row.classList.toggle('hidden', !show);
        if (!show) {
            const cb = row.querySelector('.act-checkbox');
            if (cb) cb.checked = false;
        }
    });

    mobileItems.forEach(item => {
        const show = pageSet.has(item.dataset.idx);
        item.classList.toggle('hidden', !show);
        if (!show) {
            const cb = item.querySelector('.act-checkbox');
            if (cb) cb.checked = false;
        }
    });

    // Update header count & empty state
    const cntEl = document.getElementById('actVisibleCount');
    const empty = document.getElementById('actEmptyState');
    if (cntEl) cntEl.textContent = `(${totalMatched} cycles)`;
    if (empty) empty.classList.toggle('hidden', totalMatched > 0);

    // Update mobile filter badge & Reset button visibility
    let activeFilterCount = 0;
    if (status !== 'all') activeFilterCount++;
    if (visitor !== 'all') activeFilterCount++;

    const badgeEl = document.getElementById('mobileActFilterBadge');
    if (badgeEl) {
        badgeEl.textContent = String(activeFilterCount);
        badgeEl.classList.toggle('hidden', activeFilterCount === 0);
        badgeEl.classList.toggle('flex', activeFilterCount > 0);
    }

    const hasAnyFilter = Boolean(qLower || status !== 'all' || visitor !== 'all');
    const resetBtn = document.getElementById('resetActFiltersBtn');
    if (resetBtn) {
        resetBtn.classList.toggle('hidden', !hasAnyFilter);
        resetBtn.classList.toggle('inline-flex', hasAnyFilter);
    }

    renderActPagination(totalMatched, totalPages, startIdx, endIdx);
    updateBulkDeleteActState();

    // Sync URL state cleanly without reloading
    try {
        const url = new URL(window.location.href);
        if (!actFilterState.q) url.searchParams.delete('q'); else url.searchParams.set('q', actFilterState.q);
        if (status === 'all') url.searchParams.delete('status'); else url.searchParams.set('status', status);
        if (visitor === 'all') url.searchParams.delete('visitor'); else url.searchParams.set('visitor', visitor);
        if (perPage === 15) url.searchParams.delete('limit'); else url.searchParams.set('limit', String(perPage));
        if (actFilterState.page === 1) url.searchParams.delete('page'); else url.searchParams.set('page', String(actFilterState.page));
        window.history.replaceState({}, '', url.toString());
    } catch (e) {}
}

function renderActPagination(totalMatched, totalPages, startIdx, endIdx) {
    const bar  = document.getElementById('actPaginationBar');
    const info = document.getElementById('actPaginationInfo');
    const btns = document.getElementById('actPaginationButtons');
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
    const curPage     = actFilterState.page;

    info.innerHTML = `Showing <b>${showingFrom}–${showingTo}</b> of <b>${totalMatched}</b> cycles (Page <b>${curPage}</b> of <b>${totalPages}</b>)`;

    if (totalPages <= 1) {
        btns.innerHTML = '';
        return;
    }

    let html = '';
    if (curPage > 1) {
        html += `<button type="button" onclick="goToActPage(${curPage - 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">&laquo; Prev</button>`;
    }

    const startPg = Math.max(1, curPage - 2);
    const endPg   = Math.min(totalPages, curPage + 2);
    for (let p = startPg; p <= endPg; p++) {
        const activeCls = (p === curPage)
            ? 'bg-peacockGreen text-white border-peacockGreen'
            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';
        html += `<button type="button" onclick="goToActPage(${p})" class="min-w-[28px] text-center px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer ${activeCls}">${p}</button>`;
    }

    if (curPage < totalPages) {
        html += `<button type="button" onclick="goToActPage(${curPage + 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">Next &raquo;</button>`;
    }

    btns.innerHTML = html;
}

// =========================================================================
// MOBILE SEARCH TOGGLE & FILTER DRAWER
// =========================================================================
function toggleMobileActSearch() {
    const bar = document.getElementById('mobileActSearchBar');
    const inp = document.getElementById('mobileActSearchInput');
    if (!bar) return;
    const isHidden = bar.classList.contains('hidden');
    bar.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) setTimeout(() => inp.focus(), 40);
}

function openMobileActFilterModal() {
    document.getElementById('mobileActFilterModal')?.classList.remove('hidden');
}

function closeMobileActFilterModal() {
    document.getElementById('mobileActFilterModal')?.classList.add('hidden');
}

document.getElementById('mobileActFilterModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMobileActFilterModal();
});

// =========================================================================
// CHECKBOX SELECTION & BULK DELETE CONFIRMATION MODAL
// =========================================================================
const selectAllActCb   = document.getElementById('selectAllActCheckbox');
const actCheckboxes    = document.querySelectorAll('.act-checkbox');
const bulkDeleteActBtn = document.getElementById('bulkDeleteActBtn');
const selectedActCount = document.getElementById('selectedActCount');

function getVisibleCheckedActivity() {
    const seen = new Set();
    return Array.from(document.querySelectorAll('.act-checkbox:checked')).filter(cb => {
        const parent = cb.closest('.act-desktop-row, .act-mobile-item');
        if (!parent || parent.classList.contains('hidden')) return false;
        if (seen.has(cb.value)) return false;
        seen.add(cb.value);
        return true;
    });
}

function updateBulkDeleteActState() {
    const checked = getVisibleCheckedActivity();
    const count   = checked.length;
    if (selectedActCount) selectedActCount.textContent = count;

    if (bulkDeleteActBtn) {
        if (count > 0) {
            bulkDeleteActBtn.classList.remove('hidden');
            bulkDeleteActBtn.classList.add('inline-flex');
        } else {
            bulkDeleteActBtn.classList.add('hidden');
            bulkDeleteActBtn.classList.remove('inline-flex');
        }
    }

    const visibleDesktopCbs = Array.from(document.querySelectorAll('.act-desktop-row:not(.hidden) .act-checkbox'));
    if (selectAllActCb) {
        selectAllActCb.checked = visibleDesktopCbs.length > 0 && visibleDesktopCbs.every(cb => cb.checked);
    }
}

if (selectAllActCb) {
    selectAllActCb.addEventListener('change', function () {
        document.querySelectorAll('.act-desktop-row:not(.hidden) .act-checkbox').forEach(cb => {
            cb.checked = selectAllActCb.checked;
        });
        updateBulkDeleteActState();
    });
}

actCheckboxes.forEach(cb => cb.addEventListener('change', updateBulkDeleteActState));

function openBulkDeleteActConfirmModal() {
    const checked = getVisibleCheckedActivity();
    if (checked.length === 0) return;

    const modal      = document.getElementById('confirmDeleteActModal');
    const heading    = document.getElementById('delActConfirmHeading');
    const body       = document.getElementById('delActConfirmBody');
    const proceedBtn = document.getElementById('delActConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = `Delete ${checked.length} Activity Cycle(s)?`;
    body.innerHTML = `Are you sure you want to delete <strong class="text-slate-800">${checked.length} selected activity cycle(s)</strong>?`;

    proceedBtn.onclick = function () {
        const container = document.getElementById('bulkDeleteActInputs');
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'group_event_ids[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        document.getElementById('bulkDeleteActForm').submit();
    };
    modal.classList.remove('hidden');
}

function closeDeleteActConfirmModal() {
    document.getElementById('confirmDeleteActModal')?.classList.add('hidden');
}

document.getElementById('confirmDeleteActModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeDeleteActConfirmModal();
});

// =========================================================================
// STEP-BY-STEP CUSTOMER ACTIVITY TIMELINE MODAL
// =========================================================================
function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function openJourneyModal(btn) {
    const raw = btn.getAttribute('data-journey');
    if (!raw) return;
    const data = JSON.parse(raw);

    document.getElementById('jmCycleBadge').textContent    = 'Customer Activity Timeline' + (data.episode > 1 ? ' — Attempt #' + data.episode : '');
    document.getElementById('jmCustomerName').textContent  = data.customer || 'Guest Visitor';
    document.getElementById('jmCustomerPhone').textContent = data.phone ? ('Phone: ' + data.phone) : 'Guest Session (Not logged in)';
    document.getElementById('jmProductTitle').textContent  = data.product + (data.sku ? ' (' + data.sku + ')' : '');
    document.getElementById('jmCurrentStatus').textContent = data.status || '';

    const container = document.getElementById('jmTimelineBody');
    const steps     = Array.isArray(data.steps) ? data.steps : [];

    container.innerHTML = steps.map((step, idx) => {
        const isLast = idx === steps.length - 1;
        return `
            <div class="relative flex gap-3 sm:gap-3.5">
                ${!isLast ? '<span class="absolute left-4 top-9 bottom-[-16px] w-0.5 bg-slate-200"></span>' : ''}
                <div class="w-8 h-8 rounded-full border flex items-center justify-center shrink-0 ${escHtml(step.color)}">
                    <i class="bi ${escHtml(step.icon)} text-xs"></i>
                </div>
                <div class="flex-1 min-w-0 bg-slate-50 border border-slate-200/80 rounded-xl p-3">
                    <div class="flex flex-wrap items-center justify-between gap-1">
                        <span class="text-xs font-bold text-slate-900">Step ${idx + 1}: ${escHtml(step.title)}</span>
                        <span class="text-[10px] sm:text-[11px] text-slate-400 font-mono">${escHtml(step.time)}</span>
                    </div>
                    <p class="text-xs text-slate-600 mt-1 break-words">${escHtml(step.desc)}</p>
                </div>
            </div>
        `;
    }).join('');

    document.getElementById('journeyModal').classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
}

function closeJourneyModal() {
    document.getElementById('journeyModal')?.classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
}

document.getElementById('journeyModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeJourneyModal();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeJourneyModal();
        closeDeleteActConfirmModal();
        closeMobileActFilterModal();
    }
});

// Initialize filters & pagination on page load
document.addEventListener('DOMContentLoaded', function () {
    applyActFiltersAndPagination();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>