<?php
// C:\xampp\htdocs\sh-ornate-admin\reports.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Safe column inspection for schema resilience (`title`/`name`, `sku`/`sku_code`, `stock_qty`/`sale_stock`, `views_count`)
$prodCols  = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
$rbCols    = $pdo->query("SHOW COLUMNS FROM `rental_bookings`")->fetchAll(PDO::FETCH_COLUMN);
$allTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

$titleCol  = in_array('title', $prodCols, true) ? 'title' : 'name';
$skuCol    = in_array('sku', $prodCols, true) ? 'sku' : 'sku_code';
$stockCol  = in_array('stock_qty', $prodCols, true) ? 'stock_qty' : (in_array('sale_stock', $prodCols, true) ? 'sale_stock' : '0');
$viewsExpr = in_array('views_count', $prodCols, true) ? 'COALESCE(p.views_count, 0)' : '0';
$typeExpr  = in_array('listing_type', $prodCols, true) ? "COALESCE(p.listing_type, 'rental')" : "'rental'";

$rbChargeCol = in_array('rental_charge', $rbCols, true) ? 'rental_charge' : (in_array('total_rent', $rbCols, true) ? 'total_rent' : (in_array('total_amount', $rbCols, true) ? 'total_amount' : '0'));
$rbPayCol    = in_array('payment_status', $rbCols, true) ? "rb.payment_status = 'paid'" : "rb.booking_status NOT IN ('cancelled')";

// Check how `rental_bookings` links to `products` (directly via product_id or via product_units)
$rbJoinClause = "LEFT JOIN rental_bookings rb ON p.id = rb.product_id";
if (!in_array('product_id', $rbCols, true) && in_array('product_units', $allTables, true)) {
    $unitFk = in_array('physical_unit_id', $rbCols, true) ? 'physical_unit_id' : (in_array('unit_id', $rbCols, true) ? 'unit_id' : '');
    if ($unitFk !== '') {
        $rbJoinClause = "LEFT JOIN product_units pu ON pu.product_id = p.id LEFT JOIN rental_bookings rb ON rb.`$unitFk` = pu.id";
    }
}

// ============================================================
// CSV EXPORT HANDLERS (Clean output buffer before streaming)
// ============================================================
if (isset($_GET['export'])) {
    if (ob_get_level()) {
        ob_end_clean();
    }

    // 1. Export Rental Ledger CSV
    if ($_GET['export'] === 'rentals_csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="sh_ornate_rental_ledger_' . date('Ymd_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
        fputcsv($out, ['Booking No', 'Start Date', 'End Date', 'Rental Revenue (INR)', 'Security Deposit (INR)', 'Late Fee (INR)', 'Damage Deduction (INR)', 'Deposit Refunded (INR)', 'Status']);

        $selectCols = [
            in_array('booking_number', $rbCols, true) ? 'booking_number' : 'id',
            in_array('start_date', $rbCols, true) ? 'start_date' : "''",
            in_array('end_date', $rbCols, true) ? 'end_date' : "''",
            $rbChargeCol,
            in_array('security_deposit', $rbCols, true) ? 'security_deposit' : '0',
            in_array('late_fee_charged', $rbCols, true) ? 'late_fee_charged' : '0',
            in_array('damage_deduction', $rbCols, true) ? 'damage_deduction' : '0',
            in_array('deposit_refunded', $rbCols, true) ? 'deposit_refunded' : '0',
            in_array('booking_status', $rbCols, true) ? 'booking_status' : "''",
        ];

        $stmt = $pdo->query("SELECT " . implode(', ', $selectCols) . " FROM rental_bookings ORDER BY id DESC");
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            fputcsv($out, $row);
        }
        fclose($out);
        exit;
    }

    // 2. Export Product Utilisation & Revenue CSV
    if ($_GET['export'] === 'utilisation_csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="sh_ornate_product_utilisation_' . date('Ymd_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
        fputcsv($out, ['SKU', 'Jewellery Name', 'Listing Type', 'Product Views', 'Available Stock', 'Total Rentals', 'Rental Revenue (INR)']);

        $stmt = $pdo->query("
            SELECT p.`$skuCol` AS sku_code,
                   p.`$titleCol` AS item_name,
                   $typeExpr AS listing_type,
                   $viewsExpr AS views_count,
                   COALESCE(p.`$stockCol`, 0) AS stock_qty,
                   COUNT(DISTINCT rb.id) AS total_rentals,
                   COALESCE(SUM(CASE WHEN $rbPayCol THEN rb.`$rbChargeCol` ELSE 0 END), 0) AS rental_revenue
            FROM products p
            $rbJoinClause
            GROUP BY p.id
            ORDER BY total_rentals DESC, views_count DESC, p.id DESC
        ");
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            fputcsv($out, $row);
        }
        fclose($out);
        exit;
    }
}

// ============================================================
// FETCH PRODUCT UTILISATION, VIEWS & REVENUE
// ============================================================
$utilisation = $pdo->query("
    SELECT p.id,
           p.`$skuCol` AS sku_code,
           p.`$titleCol` AS name,
           $typeExpr AS listing_type,
           $viewsExpr AS views_count,
           COALESCE(p.`$stockCol`, 0) AS sale_stock,
           COUNT(DISTINCT rb.id) AS total_rentals,
           COALESCE(SUM(CASE WHEN $rbPayCol THEN rb.`$rbChargeCol` ELSE 0 END), 0) AS rental_revenue
    FROM products p
    $rbJoinClause
    GROUP BY p.id
    ORDER BY total_rentals DESC, views_count DESC, p.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Summary KPIs
$totalViews   = array_sum(array_map(fn($r) => (int)$r['views_count'], $utilisation));
$totalRentals = array_sum(array_map(fn($r) => (int)$r['total_rentals'], $utilisation));
$totalRevenue = array_sum(array_map(fn($r) => (float)$r['rental_revenue'], $utilisation));

require_once __DIR__ . '/includes/header.php';
?>

<!-- SUMMARY KPI CARDS -->
<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-5">
    <div class="bg-white rounded-2xl border border-slate-200/80 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Catalogue Items</div>
        <div class="text-lg sm:text-xl font-bold text-slate-800 mt-1"><?= number_format(count($utilisation)) ?></div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Total Views</div>
        <div class="text-lg sm:text-xl font-bold text-peacockBlue mt-1"><?= number_format($totalViews) ?></div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Completed / Active Rentals</div>
        <div class="text-lg sm:text-xl font-bold text-slate-800 mt-1"><?= number_format($totalRentals) ?></div>
    </div>

    <div class="bg-white rounded-2xl border border-teal-100 bg-[#F4FBF9]/60 p-3.5 sm:p-4 shadow-2xs">
        <div class="text-[11px] font-semibold text-peacockGreen uppercase tracking-wider">Rental Revenue</div>
        <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-1">₹<?= number_format($totalRevenue, 0) ?></div>
    </div>
</div>

<!-- MAIN REPORT CARD -->
<div class="bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden">
    <!-- Header + CSV Download Actions -->
    <div class="px-4 sm:px-6 py-4 bg-[#F2F8FB] border-b border-sky-100 flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div class="min-w-0">
            <div class="flex items-center gap-2">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
                <h3 class="text-sm sm:text-base font-bold text-peacockBlue truncate">Product Utilisation, Views &amp; Revenue Report</h3>
                <span id="reportFilteredCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($utilisation) ?>)</span>
            </div>
            <p class="text-[11px] text-slate-500 mt-0.5">Rental revenue excludes refundable security deposits.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a href="?export=utilisation_csv"
                class="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 bg-white hover:bg-sky-50 text-peacockBlue border border-sky-200 px-3.5 py-2 rounded-xl text-xs font-semibold shadow-2xs transition">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                <span>Utilisation CSV</span>
            </a>

            <a href="?export=rentals_csv"
                class="flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 bg-peacockGreen hover:bg-peacockBlue text-white px-3.5 py-2 rounded-xl text-xs font-semibold shadow-2xs transition">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                <span>Rental Ledger CSV</span>
            </a>
        </div>
    </div>

    <!-- Search, Type Filter & Per-Page Bar -->
    <div class="p-3.5 sm:px-6 bg-slate-50/60 border-b border-slate-100 grid grid-cols-12 gap-2.5 text-xs">
        <div class="col-span-12 sm:col-span-6 lg:col-span-7 relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="reportSearchInput" oninput="applyReportFilters(true)"
                placeholder="Search SKU or jewellery name..."
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
        </div>

        <div class="col-span-6 sm:col-span-3 lg:col-span-3">
            <select id="reportTypeFilter" onchange="applyReportFilters(true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">All Types</option>
                <option value="rental">Rentals Only</option>
                <option value="sale">Selling Only</option>
            </select>
        </div>

        <div class="col-span-6 sm:col-span-3 lg:col-span-2">
            <select id="reportPerPage" onchange="applyReportFilters(true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockBlue">
                <option value="10" selected>Show 10</option>
                <option value="25">Show 25</option>
                <option value="50">Show 50</option>
                <option value="100">Show 100</option>
            </select>
        </div>
    </div>

    <!-- MOBILE COMPACT LIST (< md) -->
    <div id="reportMobileList" class="md:hidden divide-y divide-slate-100">
        <?php foreach ($utilisation as $row):
            $isSale = ($row['listing_type'] ?? 'rental') === 'sale';
        ?>
            <div class="report-item px-4 py-3 flex items-center justify-between gap-3 text-xs"
                data-search="<?= htmlspecialchars(strtolower(($row['sku_code'] ?? '') . ' ' . ($row['name'] ?? ''))) ?>"
                data-type="<?= htmlspecialchars($row['listing_type'] ?? 'rental') ?>">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-1.5">
                        <span class="font-mono text-[11px] font-bold text-peacockBlue shrink-0"><?= htmlspecialchars($row['sku_code']) ?></span>
                        <span class="px-1.5 py-0.2 rounded text-[9px] font-semibold uppercase <?= $isSale ? 'bg-sky-50 text-peacockBlue' : 'bg-teal-50 text-peacockGreen' ?>">
                            <?= $isSale ? 'Sale' : 'Rental' ?>
                        </span>
                    </div>
                    <div class="font-semibold text-slate-800 truncate mt-0.5"><?= htmlspecialchars($row['name']) ?></div>
                    <div class="flex items-center gap-2 text-[10px] text-slate-500 mt-1">
                        <span><?= (int)$row['views_count'] ?> views</span>
                        <span>•</span>
                        <span><?= (int)$row['sale_stock'] ?> stock</span>
                        <span>•</span>
                        <span class="font-semibold text-slate-700"><?= (int)$row['total_rentals'] ?> rentals</span>
                    </div>
                </div>

                <div class="text-right shrink-0">
                    <div class="text-[10px] text-slate-400">Revenue</div>
                    <div class="font-bold text-peacockGreen text-xs">₹<?= number_format((float)$row['rental_revenue'], 2) ?></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- TABLET & DESKTOP TABLE (>= md) -->
    <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
            <thead>
                <tr class="border-b border-slate-200/80 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                    <th class="py-3.5 pl-6 pr-3">SKU</th>
                    <th class="py-3.5 px-3">Jewellery Name</th>
                    <th class="py-3.5 px-3 text-center">Type</th>
                    <th class="py-3.5 px-3 text-center">Product Views</th>
                    <th class="py-3.5 px-3 text-center">Stock / Sets</th>
                    <th class="py-3.5 px-3 text-center">Total Rentals</th>
                    <th class="py-3.5 pl-3 pr-6 text-right">Rental Revenue (₹)</th>
                </tr>
            </thead>
            <tbody id="reportTableBody" class="divide-y divide-slate-100">
                <?php foreach ($utilisation as $row):
                    $isSale = ($row['listing_type'] ?? 'rental') === 'sale';
                ?>
                    <tr class="report-row hover:bg-slate-50/80 transition"
                        data-search="<?= htmlspecialchars(strtolower(($row['sku_code'] ?? '') . ' ' . ($row['name'] ?? ''))) ?>"
                        data-type="<?= htmlspecialchars($row['listing_type'] ?? 'rental') ?>">
                        <td class="py-3.5 pl-6 pr-3 font-mono font-bold text-peacockBlue whitespace-nowrap">
                            <?= htmlspecialchars($row['sku_code']) ?>
                        </td>
                        <td class="py-3.5 px-3 font-semibold text-slate-800">
                            <?= htmlspecialchars($row['name']) ?>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-semibold uppercase <?= $isSale ? 'bg-sky-50 text-peacockBlue' : 'bg-teal-50 text-peacockGreen' ?>">
                                <?= $isSale ? 'Selling' : 'Rental' ?>
                            </span>
                        </td>
                        <td class="py-3.5 px-3 text-center text-slate-600">
                            <?= number_format((int)$row['views_count']) ?>
                        </td>
                        <td class="py-3.5 px-3 text-center text-slate-600">
                            <?= (int)$row['sale_stock'] ?>
                        </td>
                        <td class="py-3.5 px-3 text-center font-semibold text-slate-800">
                            <?= (int)$row['total_rentals'] ?>
                        </td>
                        <td class="py-3.5 pl-3 pr-6 text-right font-bold text-peacockGreen whitespace-nowrap">
                            ₹<?= number_format((float)$row['rental_revenue'], 2) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div id="reportEmptyState" class="<?= empty($utilisation) ? '' : 'hidden' ?> py-12 px-4 text-center text-xs text-slate-400">
        No report records match your search or filter.
    </div>

    <!-- Pagination Bar -->
    <div id="reportPaginationBar" class="px-4 sm:px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div id="reportPageInfo" class="text-slate-500 font-medium">Showing 0–0 of 0</div>
        <div id="reportPageButtons" class="flex flex-wrap items-center gap-1"></div>
    </div>
</div>

<script>
let reportCurrentPage = 1;

function applyReportFilters(resetPage = false) {
    if (resetPage) reportCurrentPage = 1;

    const search  = (document.getElementById('reportSearchInput')?.value || '').toLowerCase().trim();
    const type    = document.getElementById('reportTypeFilter')?.value || '';
    const perPage = parseInt(document.getElementById('reportPerPage')?.value || '10', 10);

    const isMobile = window.innerWidth < 768;
    const allMobile = Array.from(document.querySelectorAll('.report-item'));
    const allDesktop = Array.from(document.querySelectorAll('.report-row'));

    const filterFn = el => {
        const matchSearch = !search || (el.dataset.search || '').includes(search);
        const matchType   = !type || (el.dataset.type || '') === type;
        return matchSearch && matchType;
    };

    const visibleMobile  = allMobile.filter(filterFn);
    const visibleDesktop = allDesktop.filter(filterFn);

    allMobile.forEach(el => el.classList.toggle('hidden', !visibleMobile.includes(el)));
    allDesktop.forEach(el => el.classList.toggle('hidden', !visibleDesktop.includes(el)));

    const total   = visibleDesktop.length;
    const maxPage = Math.max(1, Math.ceil(total / perPage));
    if (reportCurrentPage > maxPage) reportCurrentPage = maxPage;

    const start = (reportCurrentPage - 1) * perPage;
    const end   = start + perPage;

    visibleMobile.forEach((el, i)  => el.style.display = (i >= start && i < end) ? '' : 'none');
    visibleDesktop.forEach((el, i) => el.style.display = (i >= start && i < end) ? '' : 'none');

    document.getElementById('reportFilteredCount').textContent = `(${total})`;
    document.getElementById('reportPageInfo').textContent =
        total === 0 ? 'Showing 0–0 of 0' : `Showing ${start + 1}–${Math.min(end, total)} of ${total}`;

    document.getElementById('reportEmptyState')?.classList.toggle('hidden', total > 0);

    const btnWrap = document.getElementById('reportPageButtons');
    if (!btnWrap) return;
    btnWrap.innerHTML = '';

    if (total <= perPage) return;

    const prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.textContent = '‹';
    prevBtn.disabled = reportCurrentPage === 1;
    prevBtn.className = 'min-w-[28px] px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 text-xs font-semibold disabled:opacity-40 hover:bg-slate-50';
    prevBtn.onclick = () => { reportCurrentPage--; applyReportFilters(false); };
    btnWrap.appendChild(prevBtn);

    for (let p = 1; p <= maxPage; p++) {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = p;
        b.className = `min-w-[28px] px-2 py-1 rounded-lg border text-xs font-semibold ${p === reportCurrentPage ? 'bg-peacockBlue text-white border-peacockBlue' : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'}`;
        b.onclick = () => { reportCurrentPage = p; applyReportFilters(false); };
        btnWrap.appendChild(b);
    }

    const nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.textContent = '›';
    nextBtn.disabled = reportCurrentPage === maxPage;
    nextBtn.className = 'min-w-[28px] px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 text-xs font-semibold disabled:opacity-40 hover:bg-slate-50';
    nextBtn.onclick = () => { reportCurrentPage++; applyReportFilters(false); };
    btnWrap.appendChild(nextBtn);
}

document.addEventListener('DOMContentLoaded', () => applyReportFilters(true));
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>