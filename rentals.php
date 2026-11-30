<?php
// C:\xampp\htdocs\sh-ornate-admin\rentals.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Helper: Detect first existing column in a table
function detectRentalCalCol(array $cols, array $candidates): ?string {
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) {
            return $c;
        }
    }
    return null;
}

// Detect dynamic schema columns safely
$prodCols     = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
$prodTitleCol = in_array('title', $prodCols, true) ? 'title' : 'name';

$rbCols       = $pdo->query("SHOW COLUMNS FROM `rental_bookings`")->fetchAll(PDO::FETCH_COLUMN);
$rbStatusCol  = detectRentalCalCol($rbCols, ['booking_status', 'rental_status', 'status']) ?? 'booking_status';
$rbTotalCol   = detectRentalCalCol($rbCols, ['rental_charge', 'total_amount', 'rental_amount', 'rent_amount', 'amount', 'subtotal']);
$rbDepositCol = detectRentalCalCol($rbCols, ['security_deposit', 'deposit_amount', 'deposit']);
$rbPayStatCol = detectRentalCalCol($rbCols, ['payment_status']);
$rbPayMethCol = detectRentalCalCol($rbCols, ['payment_method']);
$rbBlockedCol = detectRentalCalCol($rbCols, ['blocked_until']);

// Detect physical units table (`physical_units` vs `product_units`)
$unitTable   = 'physical_units';
$unitCodeCol = 'unique_unit_code';
try {
    $uCols       = $pdo->query("SHOW COLUMNS FROM `physical_units`")->fetchAll(PDO::FETCH_COLUMN);
    $unitCodeCol = in_array('unique_unit_code', $uCols, true) ? 'unique_unit_code' : 'unit_code';
} catch (Throwable $e) {
    $unitTable   = 'product_units';
    $unitCodeCol = 'unit_code';
}

// =========================================================================
// 1. MONTH / YEAR PARAMETERS (NO-RELOAD AJAX OR INITIAL LOAD)
// =========================================================================
$curYear  = isset($_GET['year']) ? max(2020, min(2040, (int)$_GET['year'])) : (int)date('Y');
$curMonth = isset($_GET['month']) ? max(1, min(12, (int)$_GET['month'])) : (int)date('n');

function buildCalendarMonthPayload(
    PDO $pdo,
    int $year,
    int $month,
    string $prodTitleCol,
    string $rbStatusCol,
    ?string $rbTotalCol,
    ?string $rbDepositCol,
    ?string $rbPayStatCol,
    ?string $rbPayMethCol,
    ?string $rbBlockedCol,
    string $unitTable,
    string $unitCodeCol
): array {
    $firstDayTs    = mktime(0, 0, 0, $month, 1, $year);
    $daysInMonth   = (int)date('t', $firstDayTs);
    $startWeekday  = (int)date('w', $firstDayTs); // 0 (Sun) - 6 (Sat)
    $monthStartStr = sprintf('%04d-%02d-01', $year, $month);
    $monthEndStr   = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

    $prevTs = strtotime('-1 month', $firstDayTs);
    $nextTs = strtotime('+1 month', $firstDayTs);

    $rChargeExpr  = $rbTotalCol   ? "COALESCE(rb.`$rbTotalCol`, 0)"   : "0";
    $rDepositExpr = $rbDepositCol ? "COALESCE(rb.`$rbDepositCol`, 0)" : "0";
    $rTotalExpr   = "($rChargeExpr + $rDepositExpr)";
    $rPayStatExpr = $rbPayStatCol ? "COALESCE(rb.`$rbPayStatCol`, 'pending')" : "'paid'";
    $rPayMethExpr = $rbPayMethCol ? "COALESCE(rb.`$rbPayMethCol`, 'ONLINE')" : "'ONLINE'";
    $rBlockExpr   = $rbBlockedCol ? "COALESCE(rb.`$rbBlockedCol`, rb.end_date)" : "rb.end_date";

    $monthRentalsStmt = $pdo->prepare("
        SELECT
            rb.id,
            COALESCE(NULLIF(rb.booking_number, ''), CONCAT('RNT-', LPAD(rb.id, 4, '0'))) AS order_number,
            rb.start_date,
            rb.end_date,
            $rBlockExpr AS blocked_until,
            COALESCE(rb.`$rbStatusCol`, 'confirmed') AS status,
            COALESCE(rb.booking_source, 'website') AS source,
            $rChargeExpr AS rental_charge,
            $rDepositExpr AS security_deposit,
            $rTotalExpr AS amount,
            $rPayStatExpr AS payment_status,
            $rPayMethExpr AS payment_method,
            COALESCE(p.`$prodTitleCol`, 'Jewellery Set') AS item_name,
            COALESCE(p.sku, '') AS sku,
            COALESCE(pu.`$unitCodeCol`, '-') AS unit_code,
            COALESCE(c.full_name, 'Guest Customer') AS customer_name,
            COALESCE(c.phone, '-') AS customer_phone
        FROM rental_bookings rb
        LEFT JOIN products p ON rb.product_id = p.id
        LEFT JOIN `$unitTable` pu ON rb.physical_unit_id = pu.id
        LEFT JOIN customers c ON rb.customer_id = c.id
        WHERE LOWER(COALESCE(rb.`$rbStatusCol`, 'confirmed')) NOT IN ('cancelled', 'rejected')
          AND rb.start_date <= ?
          AND $rBlockExpr >= ?
        ORDER BY rb.start_date ASC, rb.id DESC
    ");
    $monthRentalsStmt->execute([$monthEndStr, $monthStartStr]);
    $monthRentals = $monthRentalsStmt->fetchAll(PDO::FETCH_ASSOC);

    $monthSalesStmt = $pdo->prepare("
        SELECT
            so.id,
            COALESCE(NULLIF(so.order_number, ''), CONCAT('ORD-', LPAD(so.id, 4, '0'))) AS order_number,
            DATE(so.created_at) AS order_date,
            so.created_at,
            COALESCE(so.order_status, 'pending_payment') AS status,
            COALESCE(so.booking_source, 'website') AS source,
            COALESCE(so.total_amount, 0) AS amount,
            COALESCE(so.payment_status, 'pending') AS payment_status,
            COALESCE(so.payment_method, 'ONLINE') AS payment_method,
            COALESCE(c.full_name, 'Guest Customer') AS customer_name,
            COALESCE(c.phone, '-') AS customer_phone,
            COALESCE((
                SELECT GROUP_CONCAT(CONCAT(p2.`$prodTitleCol`, ' x', soi.quantity) SEPARATOR ', ')
                FROM sales_order_items soi
                JOIN products p2 ON soi.product_id = p2.id
                WHERE soi.sales_order_id = so.id
            ), 'Jewellery Purchase') AS item_name
        FROM sales_orders so
        LEFT JOIN customers c ON so.customer_id = c.id
        WHERE LOWER(COALESCE(so.order_status, '')) != 'cancelled'
          AND DATE(so.created_at) BETWEEN ? AND ?
        ORDER BY so.created_at DESC
    ");
    $monthSalesStmt->execute([$monthStartStr, $monthEndStr]);
    $monthSales = $monthSalesStmt->fetchAll(PDO::FETCH_ASSOC);

    $calendarDays = [];
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $dateKey = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $calendarDays[$dateKey] = [
            'rentals' => [],
            'sales'   => []
        ];
    }

    foreach ($monthRentals as $r) {
        $sTs = strtotime($r['start_date']);
        $eTs = strtotime($r['end_date']);
        if ($eTs < $sTs) $eTs = $sTs;

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dateKey = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $dayTs   = strtotime($dateKey);
            if ($dayTs >= $sTs && $dayTs <= $eTs) {
                $calendarDays[$dateKey]['rentals'][] = [
                    'kind'             => 'rental',
                    'order_number'     => $r['order_number'],
                    'item_name'        => $r['item_name'],
                    'sku'              => $r['sku'],
                    'unit_code'        => $r['unit_code'],
                    'customer_name'    => $r['customer_name'],
                    'customer_phone'   => $r['customer_phone'],
                    'start_date'       => date('d M Y', strtotime($r['start_date'])),
                    'end_date'         => date('d M Y', strtotime($r['end_date'])),
                    'blocked_until'    => date('d M Y', strtotime($r['blocked_until'])),
                    'rental_charge'    => number_format((float)$r['rental_charge'], 2),
                    'security_deposit' => number_format((float)$r['security_deposit'], 2),
                    'amount'           => number_format((float)$r['amount'], 2),
                    'payment_status'   => strtoupper($r['payment_status']),
                    'payment_method'   => strtoupper($r['payment_method']),
                    'status'           => ucwords(str_replace('_', ' ', $r['status'])),
                    'source'           => ucfirst($r['source'])
                ];
            }
        }
    }

    foreach ($monthSales as $s) {
        $dateKey = $s['order_date'];
        if (isset($calendarDays[$dateKey])) {
            $calendarDays[$dateKey]['sales'][] = [
                'kind'             => 'sale',
                'order_number'     => $s['order_number'],
                'item_name'        => $s['item_name'],
                'sku'              => '',
                'unit_code'        => '',
                'customer_name'    => $s['customer_name'],
                'customer_phone'   => $s['customer_phone'],
                'order_time'       => date('d M Y, h:i A', strtotime($s['created_at'])),
                'rental_charge'    => '0.00',
                'security_deposit' => '0.00',
                'amount'           => number_format((float)$s['amount'], 2),
                'payment_status'   => strtoupper($s['payment_status']),
                'payment_method'   => strtoupper($s['payment_method']),
                'status'           => ucwords(str_replace('_', ' ', $s['status'])),
                'source'           => ucfirst($s['source'])
            ];
        }
    }

    return [
        'year'          => $year,
        'month'         => $month,
        'monthLabel'    => date('F Y', $firstDayTs),
        'daysInMonth'   => $daysInMonth,
        'startWeekday'  => $startWeekday,
        'prevYear'      => (int)date('Y', $prevTs),
        'prevMonth'     => (int)date('n', $prevTs),
        'nextYear'      => (int)date('Y', $nextTs),
        'nextMonth'     => (int)date('n', $nextTs),
        'todayStr'      => date('Y-m-d'),
        'rentalCount'   => count($monthRentals),
        'saleCount'     => count($monthSales),
        'totalCount'    => count($monthRentals) + count($monthSales),
        'days'          => $calendarDays,
    ];
}

$initialPayload = buildCalendarMonthPayload(
    $pdo,
    $curYear,
    $curMonth,
    $prodTitleCol,
    $rbStatusCol,
    $rbTotalCol,
    $rbDepositCol,
    $rbPayStatCol,
    $rbPayMethCol,
    $rbBlockedCol,
    $unitTable,
    $unitCodeCol
);

// AJAX Endpoint for Zero-Reload Month Switching
if (isset($_GET['ajax_month'])) {
    header('Content-Type: application/json');
    echo json_encode($initialPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="max-w-7xl mx-auto px-2 sm:px-4 md:px-6 py-3 sm:py-5 space-y-4 sm:space-y-5">

    <!-- TOP SWITCHER (NO-RELOAD INSTANT CLIENT SWITCHING) -->
    <div class="flex justify-center">
        <div role="tablist" aria-label="Schedule Filter"
             class="grid grid-cols-3 sm:inline-flex items-center w-full sm:w-auto p-1 sm:p-1.5 rounded-2xl bg-white border border-slate-200/90 shadow-xs gap-1">
            <button type="button" id="swBtnAll" onclick="setActiveMode('all')"
                    class="flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all bg-slate-800 text-white shadow-xs">
                <span class="truncate">All Schedule</span>
                <span id="badgeCountAll" class="px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-white/20 text-white">
                    <?= (int)$initialPayload['totalCount'] ?>
                </span>
            </button>

            <button type="button" id="swBtnRental" onclick="setActiveMode('rental')"
                    class="flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all text-slate-500 hover:text-[#0E6B5C]">
                <span id="dotRental" class="w-2 h-2 rounded-full bg-[#0E6B5C] shrink-0"></span>
                <span class="truncate">Rentals</span>
                <span id="badgeCountRental" class="px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-600">
                    <?= (int)$initialPayload['rentalCount'] ?>
                </span>
            </button>

            <button type="button" id="swBtnSale" onclick="setActiveMode('sale')"
                    class="flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all text-slate-500 hover:text-[#0B4F6C]">
                <span id="dotSale" class="w-2 h-2 rounded-full bg-[#0B4F6C] shrink-0"></span>
                <span class="truncate">Selling</span>
                <span id="badgeCountSale" class="px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-600">
                    <?= (int)$initialPayload['saleCount'] ?>
                </span>
            </button>
        </div>
    </div>

    <!-- RESPONSIVE MASTER CALENDAR -->
    <div class="bg-white p-3 sm:p-5 md:p-6 rounded-2xl border border-amber-200 shadow-sm">
        <!-- Calendar Header & Month Navigation -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 sm:mb-5">
            <div>
                <div class="flex items-center gap-2">
                    <h3 id="calMonthHeading" class="text-base sm:text-lg md:text-xl font-bold text-[#0B4F6C]">
                        <?= htmlspecialchars($initialPayload['monthLabel']) ?>
                    </h3>
                    <span id="calLoadingSpinner" class="hidden text-xs text-amber-700 font-semibold animate-pulse">
                        Updating...
                    </span>
                </div>
                <p class="text-[11px] sm:text-xs text-slate-500 mt-0.5">
                    Tap any date pill to inspect full booking &amp; customer details
                </p>
            </div>

            <div class="grid grid-cols-3 sm:flex items-center gap-1.5 sm:gap-2 w-full sm:w-auto">
                <button type="button" onclick="navigateMonth(-1)"
                        class="px-2.5 sm:px-3.5 py-2 sm:py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 active:scale-95 text-xs font-semibold text-slate-700 transition text-center">
                    &laquo; Prev
                </button>
                <button type="button" onclick="navigateToday()"
                        class="px-2.5 sm:px-3.5 py-2 sm:py-1.5 rounded-xl border border-amber-300 bg-amber-50 hover:bg-amber-100 active:scale-95 text-xs font-bold text-amber-900 transition text-center">
                    Today
                </button>
                <button type="button" onclick="navigateMonth(1)"
                        class="px-2.5 sm:px-3.5 py-2 sm:py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 active:scale-95 text-xs font-semibold text-slate-700 transition text-center">
                    Next &raquo;
                </button>
            </div>
        </div>

        <!-- Legend on Mobile -->
        <div class="flex sm:hidden items-center justify-end gap-3 mb-2 text-[10px] font-bold text-slate-600">
            <span class="inline-flex items-center gap-1">
                <span class="w-2.5 h-2.5 rounded-xs bg-[#0E6B5C] inline-block"></span> Rentals
            </span>
            <span class="inline-flex items-center gap-1">
                <span class="w-2.5 h-2.5 rounded-xs bg-[#0B4F6C] inline-block"></span> Selling
            </span>
        </div>

        <!-- Weekday Headers (Responsive Abbreviated on Mobile, Full on Tablet/Desktop) -->
        <div class="grid grid-cols-7 gap-1 sm:gap-1.5 text-center text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5 sm:mb-2">
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg text-rose-600"><span class="sm:hidden">S</span><span class="hidden sm:inline">Sun</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg"><span class="sm:hidden">M</span><span class="hidden sm:inline">Mon</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg"><span class="sm:hidden">T</span><span class="hidden sm:inline">Tue</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg"><span class="sm:hidden">W</span><span class="hidden sm:inline">Wed</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg"><span class="sm:hidden">T</span><span class="hidden sm:inline">Thu</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg"><span class="sm:hidden">F</span><span class="hidden sm:inline">Fri</span></div>
            <div class="py-1.5 sm:py-2 bg-slate-50 rounded-lg text-[#0B4F6C]"><span class="sm:hidden">S</span><span class="hidden sm:inline">Sat</span></div>
        </div>

        <!-- Responsive Calendar Grid (No Horizontal Scroll Needed on Any Screen) -->
        <div id="calendarGridContainer" class="grid grid-cols-7 gap-1 sm:gap-1.5"></div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- RESPONSIVE DATE DETAILS POPUP MODAL -->
<!-- ========================================================================= -->
<div id="dayDetailsModal" class="fixed inset-0 z-50 hidden items-end sm:items-center justify-center bg-slate-900/60 backdrop-blur-xs p-0 sm:p-5">
    <div class="bg-white w-full max-w-3xl rounded-t-2xl sm:rounded-2xl border border-amber-200 shadow-2xl overflow-hidden flex flex-col max-h-[90vh] sm:max-h-[88vh]">
        <div class="px-4 sm:px-5 py-3.5 sm:py-4 bg-slate-50 border-b border-slate-200 flex items-center justify-between gap-3">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h4 id="modalDateTitle" class="text-sm sm:text-lg font-bold text-[#0B4F6C]">Orders on Date</h4>
                    <span id="modalTotalBadge" class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-900 text-[11px] sm:text-xs font-bold">0</span>
                </div>
                <p class="text-[11px] sm:text-xs text-slate-500 mt-0.5">Scheduled bookings &amp; orders for this day</p>
            </div>
            <button type="button" onclick="closeDayModal()" class="w-8 h-8 rounded-full bg-white border border-slate-200 text-slate-500 hover:text-slate-800 flex items-center justify-center shrink-0">
                <i class="bi bi-x-lg text-xs"></i>
            </button>
        </div>

        <!-- Modal Filter Tabs (No Reload) -->
        <div class="px-4 sm:px-5 py-2.5 bg-white border-b border-slate-100 flex items-center gap-1.5 sm:gap-2 text-xs overflow-x-auto">
            <button type="button" id="tabModalAll" onclick="switchModalFilter('all')" class="px-3 py-1.5 rounded-lg font-bold bg-slate-800 text-white shrink-0">All</button>
            <button type="button" id="tabModalRental" onclick="switchModalFilter('rental')" class="px-3 py-1.5 rounded-lg font-bold text-slate-600 hover:bg-slate-100 shrink-0">Rentals (<span id="cntModalRental">0</span>)</button>
            <button type="button" id="tabModalSale" onclick="switchModalFilter('sale')" class="px-3 py-1.5 rounded-lg font-bold text-slate-600 hover:bg-slate-100 shrink-0">Selling (<span id="cntModalSale">0</span>)</button>
        </div>

        <div id="modalBodyList" class="p-3.5 sm:p-5 overflow-y-auto space-y-3 flex-1 bg-slate-50/40"></div>

        <div class="px-4 sm:px-5 py-3 bg-white border-t border-slate-200 flex justify-between items-center text-xs">
            <a href="sales.php" class="font-semibold text-[#0B4F6C] hover:underline">Open Order Manager &rarr;</a>
            <button type="button" onclick="closeDayModal()" class="px-4 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-900 text-white font-semibold">Close</button>
        </div>
    </div>
</div>

<script>
let monthState = <?= json_encode($initialPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let activeMode = 'all'; // 'all' | 'rental' | 'sale'
let currentModalDate = null;
let currentModalFilter = 'all';

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function formatReadableDate(isoDate) {
    const parts = isoDate.split('-');
    const dt = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    return dt.toLocaleDateString('en-IN', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' });
}

// =========================================================================
// TOP SWITCHER: ZERO-RELOAD INSTANT FILTERING
// =========================================================================
function setActiveMode(mode) {
    activeMode = mode;

    const btnAll    = document.getElementById('swBtnAll');
    const btnRental = document.getElementById('swBtnRental');
    const btnSale   = document.getElementById('swBtnSale');

    const badgeAll    = document.getElementById('badgeCountAll');
    const badgeRental = document.getElementById('badgeCountRental');
    const badgeSale   = document.getElementById('badgeCountSale');

    const dotRental = document.getElementById('dotRental');
    const dotSale   = document.getElementById('dotSale');

    // Reset all
    btnAll.className    = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all text-slate-500 hover:text-slate-800';
    btnRental.className = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all text-slate-500 hover:text-[#0E6B5C]';
    btnSale.className   = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all text-slate-500 hover:text-[#0B4F6C]';

    badgeAll.className    = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-600';
    badgeRental.className = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-600';
    badgeSale.className   = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-slate-100 text-slate-600';

    dotRental.className = 'w-2 h-2 rounded-full bg-[#0E6B5C] shrink-0';
    dotSale.className   = 'w-2 h-2 rounded-full bg-[#0B4F6C] shrink-0';

    if (mode === 'all') {
        btnAll.className   = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all bg-slate-800 text-white shadow-xs';
        badgeAll.className = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-white/20 text-white';
    } else if (mode === 'rental') {
        btnRental.className   = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all bg-[#0E6B5C] text-white shadow-xs';
        badgeRental.className = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-white/20 text-white';
        dotRental.className   = 'w-2 h-2 rounded-full bg-white shrink-0';
    } else if (mode === 'sale') {
        btnSale.className   = 'flex items-center justify-center gap-1.5 sm:gap-2 px-2.5 sm:px-6 py-2 rounded-xl text-[11px] sm:text-xs font-bold transition-all bg-[#0B4F6C] text-white shadow-xs';
        badgeSale.className = 'px-1.5 sm:px-2 py-0.5 rounded-full text-[10px] bg-white/20 text-white';
        dotSale.className   = 'w-2 h-2 rounded-full bg-white shrink-0';
    }

    renderCalendarGrid();
}

// =========================================================================
// RESPONSIVE CALENDAR GRID RENDERER
// =========================================================================
function renderCalendarGrid() {
    const grid = document.getElementById('calendarGridContainer');
    if (!grid || !monthState) return;

    document.getElementById('calMonthHeading').textContent  = monthState.monthLabel;
    document.getElementById('badgeCountAll').textContent    = monthState.totalCount;
    document.getElementById('badgeCountRental').textContent = monthState.rentalCount;
    document.getElementById('badgeCountSale').textContent   = monthState.saleCount;

    let html = '';

    // Leading blank cells
    for (let b = 0; b < monthState.startWeekday; b++) {
        html += `<div class="min-h-[68px] sm:min-h-[96px] md:min-h-[110px] rounded-xl bg-slate-50/60 border border-slate-100"></div>`;
    }

    // Month day cells
    for (let day = 1; day <= monthState.daysInMonth; day++) {
        const mm = String(monthState.month).padStart(2, '0');
        const dd = String(day).padStart(2, '0');
        const dateKey = `${monthState.year}-${mm}-${dd}`;
        const dayData = monthState.days[dateKey] || { rentals: [], sales: [] };

        const rCount = dayData.rentals.length;
        const sCount = dayData.sales.length;

        const showRentals = (activeMode === 'all' || activeMode === 'rental') && rCount > 0;
        const showSales   = (activeMode === 'all' || activeMode === 'sale') && sCount > 0;
        const hasItems    = showRentals || showSales;
        const isToday     = (dateKey === monthState.todayStr);

        const cellBorder = isToday
            ? 'border-[#0B4F6C] ring-2 ring-[#0B4F6C]/15 bg-sky-50/25'
            : 'border-slate-200/90 bg-white';
        const cellInteractive = hasItems
            ? 'cursor-pointer hover:border-amber-400 hover:shadow-sm active:bg-amber-50/30'
            : '';

        const dayBadge = isToday
            ? `<span class="text-[10px] sm:text-xs font-bold bg-[#0B4F6C] text-white w-5 h-5 sm:w-6 sm:h-6 rounded-full inline-flex items-center justify-center">${day}</span>`
            : `<span class="text-[11px] sm:text-xs font-bold text-slate-700">${day}</span>`;

        const viewHint = hasItems
            ? `<span class="hidden md:inline text-[10px] text-slate-400 font-medium">View</span>`
            : '';

        let pillsHtml = '';
        if (showRentals) {
            const labelDesktop = `${rCount} ${rCount === 1 ? 'Rental' : 'Rentals'}`;
            const labelMobile  = `${rCount}R`;
            pillsHtml += `
                <button type="button"
                        onclick="event.stopPropagation(); openDayModal('${dateKey}', 'rental')"
                        class="w-full px-1.5 sm:px-2 py-0.5 sm:py-1 rounded-md sm:rounded-lg bg-[#0E6B5C] hover:bg-[#0b564a] text-white text-[10px] sm:text-[11px] font-bold flex items-center justify-center sm:justify-between shadow-2xs transition">
                    <span class="sm:hidden">${labelMobile}</span>
                    <span class="hidden sm:inline truncate">${labelDesktop}</span>
                    <i class="bi bi-chevron-right hidden sm:inline text-[9px]"></i>
                </button>`;
        }
        if (showSales) {
            const labelDesktop = `${sCount} Selling`;
            const labelMobile  = `${sCount}S`;
            pillsHtml += `
                <button type="button"
                        onclick="event.stopPropagation(); openDayModal('${dateKey}', 'sale')"
                        class="w-full px-1.5 sm:px-2 py-0.5 sm:py-1 rounded-md sm:rounded-lg bg-[#0B4F6C] hover:bg-[#093d54] text-white text-[10px] sm:text-[11px] font-bold flex items-center justify-center sm:justify-between shadow-2xs transition">
                    <span class="sm:hidden">${labelMobile}</span>
                    <span class="hidden sm:inline truncate">${labelDesktop}</span>
                    <i class="bi bi-chevron-right hidden sm:inline text-[9px]"></i>
                </button>`;
        }

        html += `
            <div ${hasItems ? `onclick="openDayModal('${dateKey}', '${activeMode}')"` : ''}
                 class="min-h-[68px] sm:min-h-[96px] md:min-h-[110px] p-1 sm:p-2 rounded-xl border transition-all flex flex-col justify-between ${cellBorder} ${cellInteractive}">
                <div class="flex items-center justify-between">
                    ${dayBadge}
                    ${viewHint}
                </div>
                <div class="space-y-1 sm:space-y-1.5 mt-1 sm:mt-2">
                    ${pillsHtml}
                </div>
            </div>`;
    }

    // Trailing blank cells
    const totalCells = monthState.startWeekday + monthState.daysInMonth;
    const trailing   = (7 - (totalCells % 7)) % 7;
    for (let t = 0; t < trailing; t++) {
        html += `<div class="min-h-[68px] sm:min-h-[96px] md:min-h-[110px] rounded-xl bg-slate-50/60 border border-slate-100"></div>`;
    }

    grid.innerHTML = html;
}

// =========================================================================
// ZERO-RELOAD MONTH NAVIGATION (AJAX FETCH + HISTORY UPDATE)
// =========================================================================
async function loadMonthData(year, month) {
    const spinner = document.getElementById('calLoadingSpinner');
    spinner?.classList.remove('hidden');
    try {
        const res = await fetch(`rentals.php?ajax_month=1&year=${year}&month=${month}`);
        if (!res.ok) return;
        monthState = await res.json();
        renderCalendarGrid();

        const url = new URL(window.location.href);
        url.searchParams.set('year', String(year));
        url.searchParams.set('month', String(month));
        window.history.replaceState({}, '', url.toString());
    } catch (err) {
        console.error(err);
    } finally {
        spinner?.classList.add('hidden');
    }
}

function navigateMonth(delta) {
    if (delta < 0) {
        loadMonthData(monthState.prevYear, monthState.prevMonth);
    } else {
        loadMonthData(monthState.nextYear, monthState.nextMonth);
    }
}

function navigateToday() {
    const now = new Date();
    loadMonthData(now.getFullYear(), now.getMonth() + 1);
}

// =========================================================================
// DATE DETAILS MODAL
// =========================================================================
function openDayModal(dateKey, filterMode = 'all') {
    if (!monthState.days || !monthState.days[dateKey]) return;
    currentModalDate = dateKey;
    currentModalFilter = filterMode;

    const dayObj = monthState.days[dateKey];
    document.getElementById('modalDateTitle').textContent = formatReadableDate(dateKey);
    document.getElementById('cntModalRental').textContent = dayObj.rentals.length;
    document.getElementById('cntModalSale').textContent   = dayObj.sales.length;

    renderModalCards();

    const modal = document.getElementById('dayDetailsModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    document.body.style.overflow = 'hidden';
}

function switchModalFilter(mode) {
    currentModalFilter = mode;
    renderModalCards();
}

function renderModalCards() {
    if (!currentModalDate || !monthState.days[currentModalDate]) return;
    const dayObj = monthState.days[currentModalDate];

    const tabs = {
        all: document.getElementById('tabModalAll'),
        rental: document.getElementById('tabModalRental'),
        sale: document.getElementById('tabModalSale')
    };
    Object.keys(tabs).forEach(k => {
        if (k === currentModalFilter) {
            tabs[k].className = k === 'rental'
                ? 'px-3 py-1.5 rounded-lg font-bold bg-[#0E6B5C] text-white shrink-0'
                : (k === 'sale' ? 'px-3 py-1.5 rounded-lg font-bold bg-[#0B4F6C] text-white shrink-0' : 'px-3 py-1.5 rounded-lg font-bold bg-slate-800 text-white shrink-0');
        } else {
            tabs[k].className = 'px-3 py-1.5 rounded-lg font-bold text-slate-600 hover:bg-slate-100 shrink-0';
        }
    });

    let items = [];
    if (currentModalFilter === 'all') {
        items = [...dayObj.rentals, ...dayObj.sales];
    } else if (currentModalFilter === 'rental') {
        items = dayObj.rentals;
    } else {
        items = dayObj.sales;
    }

    document.getElementById('modalTotalBadge').textContent = items.length + (items.length === 1 ? ' Record' : ' Records');

    const container = document.getElementById('modalBodyList');
    if (items.length === 0) {
        container.innerHTML = `<div class="py-10 text-center text-xs text-slate-500 bg-white rounded-xl border border-dashed border-slate-200">No orders found in this category for this date.</div>`;
        return;
    }

    container.innerHTML = items.map(item => {
        const isRental = item.kind === 'rental';
        const badgeHtml = isRental
            ? `<span class="px-2 py-0.5 rounded-full bg-teal-50 text-[#0E6B5C] border border-teal-200 text-[10px] font-bold uppercase">Rental</span>`
            : `<span class="px-2 py-0.5 rounded-full bg-sky-50 text-[#0B4F6C] border border-sky-200 text-[10px] font-bold uppercase">Selling</span>`;

        const scheduleInfo = isRental
            ? `<div class="text-[11px] text-slate-600 mt-1">
                   <span class="font-semibold text-[#0E6B5C]">Event:</span> ${escapeHtml(item.start_date)} → ${escapeHtml(item.end_date)}
                   <span class="text-slate-400 mx-1">•</span>
                   <span class="text-rose-700 font-medium">Blocked till ${escapeHtml(item.blocked_until)}</span>
               </div>`
            : `<div class="text-[11px] text-slate-500 mt-1">Placed: ${escapeHtml(item.order_time)}</div>`;

        const unitTag = (isRental && item.unit_code && item.unit_code !== '-')
            ? `<span class="font-mono text-[10px] bg-slate-100 px-1.5 py-0.5 rounded text-slate-700">${escapeHtml(item.unit_code)}</span>`
            : '';

        const feeBreakdown = isRental
            ? `<div class="text-[10px] text-slate-500">Rent: ₹${escapeHtml(item.rental_charge)} + Dep: ₹${escapeHtml(item.security_deposit)}</div>`
            : '';

        return `
            <div class="p-3.5 sm:p-4 rounded-xl bg-white border ${isRental ? 'border-teal-200/90' : 'border-sky-200/90'} shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="space-y-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
                        <span class="font-bold text-xs sm:text-sm text-[#0B4F6C]">${escapeHtml(item.order_number)}</span>
                        ${badgeHtml}
                        ${unitTag}
                        <span class="text-[10px] sm:text-[11px] text-slate-400">(${escapeHtml(item.source)})</span>
                    </div>
                    <div class="text-xs font-semibold text-slate-800 break-words">${escapeHtml(item.item_name)}</div>
                    <div class="text-xs text-slate-600">
                        Customer: <strong>${escapeHtml(item.customer_name)}</strong> (${escapeHtml(item.customer_phone)})
                    </div>
                    ${scheduleInfo}
                </div>

                <div class="flex sm:block items-center justify-between sm:text-right shrink-0 border-t sm:border-t-0 pt-2 sm:pt-0 border-slate-100">
                    <div>
                        <div class="text-sm font-bold text-slate-900">₹${escapeHtml(item.amount)}</div>
                        ${feeBreakdown}
                    </div>
                    <div class="text-right">
                        <div class="text-[10px] font-bold uppercase sm:mt-1 ${item.payment_status === 'PAID' ? 'text-emerald-700' : 'text-amber-700'}">
                            ${escapeHtml(item.payment_method)} • ${escapeHtml(item.payment_status)}
                        </div>
                        <div class="mt-1">
                            <span class="inline-block px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-semibold">
                                ${escapeHtml(item.status)}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

function closeDayModal() {
    const modal = document.getElementById('dayDetailsModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    document.body.style.overflow = '';
}

document.getElementById('dayDetailsModal').addEventListener('click', function(e) {
    if (e.target === this) closeDayModal();
});

// Initialize grid on first paint
renderCalendarGrid();
</script>

</div></main></div></body></html>