<?php
// C:\xampp\htdocs\sh-ornate-admin\index.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Mark all notifications as read if requested
if (isset($_GET['mark_read']) && $_GET['mark_read'] === '1') {
    $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE admin_id = ?")->execute([$adminId]);
    header('Location: index.php');
    exit;
}

// 1. FINANCIAL & OPERATIONAL KPIs (Separating Revenue vs Held Security Deposits)
$totalSalesRev = (float)$pdo->query("SELECT COALESCE(SUM(total_amount), 0) FROM sales_orders WHERE payment_status = 'paid'")->fetchColumn();
$totalRentalRev = (float)$pdo->query("SELECT COALESCE(SUM(rental_charge), 0) FROM rental_bookings WHERE payment_status = 'paid'")->fetchColumn();
$heldDeposits = (float)$pdo->query("SELECT COALESCE(SUM(security_deposit - deposit_refunded - damage_deduction), 0) FROM rental_bookings WHERE payment_status = 'paid' AND booking_status != 'completed'")->fetchColumn();
$totalDepositsCollected = (float)$pdo->query("SELECT COALESCE(SUM(security_deposit), 0) FROM rental_bookings WHERE payment_status = 'paid'")->fetchColumn();

$activeRentalsCount = (int)$pdo->query("SELECT COUNT(*) FROM rental_bookings WHERE booking_status IN ('confirmed', 'dispatched', 'active')")->fetchColumn();
$overdueCount = (int)$pdo->query("SELECT COUNT(*) FROM rental_bookings WHERE booking_status IN ('dispatched', 'active') AND end_date < CURDATE()")->fetchColumn();
$pendingInspections = (int)$pdo->query("SELECT COUNT(*) FROM rental_bookings WHERE booking_status = 'returned_pending_inspection'")->fetchColumn();

$totalUnits = (int)$pdo->query("SELECT COUNT(*) FROM physical_units")->fetchColumn();
$readyUnits = (int)$pdo->query("SELECT COUNT(*) FROM physical_units WHERE readiness_status = 'ready' AND cleaning_status = 'clean'")->fetchColumn();
$readyPct   = $totalUnits > 0 ? round(($readyUnits / $totalUnits) * 100) : 100;

// 2. TOP / RECENT JEWELLERY CARDS (Matches 3 Product Cards Row in Mockup)
$showcaseProducts = $pdo->query("
    SELECT p.*,
           (SELECT image_path FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.is_primary DESC, pi.id ASC LIMIT 1) AS thumb,
           (SELECT COUNT(*) FROM physical_units pu WHERE pu.product_id = p.id AND pu.readiness_status = 'ready') AS ready_count
    FROM products p
    WHERE p.is_active = 1
    ORDER BY p.id DESC
    LIMIT 3
")->fetchAll();

// 3. UNIFIED TRANSACTION HISTORY (Sales + Rentals + Refunds)
$transactions = $pdo->query("
    (SELECT so.order_number AS ref_no, c.full_name AS customer_name, 'Jewellery Sale' AS tx_type, so.created_at AS tx_date, so.total_amount AS amount, so.payment_status AS status
     FROM sales_orders so JOIN customers c ON so.customer_id = c.id)
    UNION ALL
    (SELECT rb.booking_number AS ref_no, c.full_name AS customer_name, 'Jewellery Rental' AS tx_type, rb.created_at AS tx_date, (rb.rental_charge + rb.security_deposit) AS amount, rb.payment_status AS status
     FROM rental_bookings rb JOIN customers c ON rb.customer_id = c.id)
    ORDER BY tx_date DESC
    LIMIT 7
")->fetchAll();

// 4. RECENT PAYMENTS FEED (Right Sidebar)
$recentPayments = $pdo->query("
    SELECT * FROM payments ORDER BY created_at DESC LIMIT 2
")->fetchAll();

// 5. DUAL-ADMIN NOTIFICATIONS
$alertsStmt = $pdo->prepare("SELECT * FROM admin_notifications WHERE admin_id = ? ORDER BY created_at DESC LIMIT 6");
$alertsStmt->execute([$adminId]);
$adminAlerts = $alertsStmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<!-- 3-Column Dashboard Layout Matching Reference Mockup -->
<div class="grid grid-cols-1 xl:grid-cols-12 gap-8 items-start">

    <!-- CENTER WORKSPACE (8 Columns) -->
    <div class="xl:col-span-8 space-y-8">

        <!-- Greeting & Quick Carousel Arrows (Matches "Hi, Malino Alex" Row) -->
        <div class="flex flex-wrap justify-between items-center gap-4">
            <div>
                <h1 class="text-xl font-bold text-slate-800 flex items-center gap-2">
                    <span>Hi, <?= htmlspecialchars($adminName) ?></span>
                    <span class="text-xs font-medium px-2.5 py-0.5 rounded-full bg-ivoryBg text-peacockGreen border border-amber-200">
                        SH ORNATE Live
                    </span>
                </h1>
                <p class="text-xs text-slate-400 mt-0.5">
                    Sales Revenue: <strong class="text-peacockBlue">₹<?= number_format($totalSalesRev, 2) ?></strong> •
                    Rental Revenue: <strong class="text-peacockGreen">₹<?= number_format($totalRentalRev, 2) ?></strong>
                </p>
            </div>
            <div class="flex items-center gap-2">
                <a href="products.php" class="text-xs font-semibold text-peacockBlue hover:text-peacockGreen transition flex items-center gap-1">
                    <span>All Jewellery</span>
                    <span>→</span>
                </a>
            </div>
        </div>

        <!-- 3 Featured Jewellery Cards (Matches Product Cards in Mockup) -->
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
            <?php if (empty($showcaseProducts)): ?>
                <div class="sm:col-span-3 bg-[#F8FAFC] border border-dashed border-slate-300 rounded-2xl p-8 text-center">
                    <p class="text-xs text-slate-500">No jewellery sets in catalogue yet.</p>
                    <a href="products.php" class="inline-block mt-3 bg-peacockBlue text-white text-xs font-semibold px-4 py-2 rounded-xl">
                        + Add First Jewellery Set
                    </a>
                </div>
            <?php else: ?>
                <?php foreach ($showcaseProducts as $sp): ?>
                <a href="products.php" class="group block">
                    <div class="bg-[#F4F6F9] rounded-2xl h-44 flex items-center justify-center overflow-hidden p-3 border border-transparent group-hover:border-champagneGold/60 transition">
                        <?php if (!empty($sp['thumb'])): ?>
                            <img src="<?= WEBSITE_URL . '/' . htmlspecialchars($sp['thumb']) ?>"
                                 alt="<?= htmlspecialchars($sp['name']) ?>"
                                 class="w-full h-full object-cover rounded-xl group-hover:scale-105 transition duration-300">
                        <?php else: ?>
                            <div class="text-center">
                                <span class="block font-mono text-xs font-bold text-peacockBlue"><?= htmlspecialchars($sp['sku_code']) ?></span>
                                <span class="text-[10px] text-slate-400">No Image Uploaded</span>
                            </div>
                        <?php endif; ?>
                    </div>
                    <h3 class="font-bold text-xs text-slate-800 mt-3 truncate"><?= htmlspecialchars($sp['name']) ?></h3>
                    <div class="flex justify-between items-center mt-1 text-[11px]">
                        <?php if (in_array($sp['listing_type'], ['rental', 'both'])): ?>
                            <span class="font-bold text-peacockBlue">₹<?= number_format($sp['rental_price_per_day']) ?>/day</span>
                            <span class="text-slate-400"><?= (int)$sp['ready_count'] ?> ready</span>
                        <?php else: ?>
                            <span class="font-bold text-peacockBlue">₹<?= number_format($sp['sale_price']) ?></span>
                            <span class="text-slate-400"><?= (int)$sp['sale_stock'] ?> stock</span>
                        <?php endif; ?>
                    </div>
                </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Transaction History Table (Matches "Transaction history" in Mockup) -->
        <div class="pt-2">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-sm font-bold text-slate-800">Transaction history</h2>
                <a href="payments.php" class="text-[11px] font-semibold text-peacockBlue hover:underline">Full Ledger</a>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="border-b border-slate-100 text-[11px] text-slate-400 font-medium">
                            <th class="py-3">Customer / Ref</th>
                            <th class="py-3">Type</th>
                            <th class="py-3">Date</th>
                            <th class="py-3 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($transactions)): ?>
                            <tr>
                                <td colspan="4" class="py-8 text-center text-slate-400">No sales or rental transactions recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $tx): ?>
                            <tr class="hover:bg-slate-50/70 transition">
                                <td class="py-3.5">
                                    <div class="flex items-center gap-3">
                                        <span class="w-8 h-8 rounded-lg bg-[#EBF3F7] text-peacockBlue flex items-center justify-center shrink-0">
                                            <?php if ($tx['tx_type'] === 'Jewellery Sale'): ?>
                                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z"/>
                                                </svg>
                                            <?php else: ?>
                                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                                </svg>
                                            <?php endif; ?>
                                        </span>
                                        <div>
                                            <span class="font-semibold text-slate-800 block"><?= htmlspecialchars($tx['customer_name']) ?></span>
                                            <span class="text-[10px] font-mono text-slate-400"><?= htmlspecialchars($tx['ref_no']) ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 text-slate-400"><?= $tx['tx_type'] ?></td>
                                <td class="py-3.5 text-slate-400"><?= date('d M Y', strtotime($tx['tx_date'])) ?></td>
                                <td class="py-3.5 text-right font-bold text-slate-800">
                                    ₹<?= number_format($tx['amount'], 2) ?>
                                    <span class="block text-[10px] font-medium uppercase <?= $tx['status']==='paid'?'text-peacockGreen':'text-amber-600' ?>">
                                        <?= $tx['status'] ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Dual-Admin Live Alerts Feed -->
        <div id="alerts" class="bg-[#F8FAFC] rounded-2xl p-5 border border-slate-200/70">
            <div class="flex justify-between items-center mb-3">
                <h3 class="text-xs font-bold uppercase tracking-wider text-peacockBlue">Dual-Admin Live Notifications</h3>
                <a href="?mark_read=1" class="text-[11px] font-semibold text-peacockGreen hover:underline">Mark all read</a>
            </div>
            <div class="divide-y divide-slate-200/60">
                <?php if (empty($adminAlerts)): ?>
                    <p class="py-3 text-xs text-slate-400">All clear! No pending system alerts.</p>
                <?php else: ?>
                    <?php foreach ($adminAlerts as $al): ?>
                    <div class="py-2.5 flex justify-between items-start gap-3">
                        <div class="flex items-start gap-2.5">
                            <span class="w-2 h-2 rounded-full mt-1.5 shrink-0 <?= $al['is_read'] ? 'bg-slate-300' : 'bg-champagneGold' ?>"></span>
                            <div>
                                <p class="text-xs font-semibold text-slate-800"><?= htmlspecialchars($al['title']) ?></p>
                                <p class="text-[11px] text-slate-500"><?= htmlspecialchars($al['message']) ?></p>
                            </div>
                        </div>
                        <span class="text-[10px] text-slate-400 whitespace-nowrap"><?= date('d M, H:i', strtotime($al['created_at'])) ?></span>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- RIGHT SUMMARY & ACTIVITY PANEL (4 Columns — Matches Right Column in Mockup) -->
    <div class="xl:col-span-4 bg-[#F8FAFC] rounded-3xl p-6 border border-slate-200/70 space-y-6">

        <!-- Security Deposit & Escrow Card (Matches Blue Gradient Card in Mockup) -->
        <div>
            <h3 class="text-sm font-bold text-slate-800 mb-3">Deposit Escrow</h3>
            <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-peacockBlue via-[#11698E] to-peacockGreen p-5 text-white shadow-lg">
                <!-- Decorative Circles matching Mockup Card -->
                <div class="absolute -right-6 -bottom-8 w-28 h-28 rounded-full bg-white/10"></div>
                <div class="absolute right-8 -top-6 w-20 h-20 rounded-full bg-champagneGold/20"></div>

                <div class="flex justify-between items-center">
                    <span class="text-xs font-medium text-teal-100">Held Security Deposits</span>
                    <span class="w-6 h-6 rounded-full bg-white/20 flex items-center justify-center text-[10px] font-bold text-champagneGold">₹</span>
                </div>

                <p class="text-2xl font-bold tracking-tight mt-4">
                    ₹<?= number_format($heldDeposits, 2) ?>
                </p>

                <div class="mt-5 flex justify-between items-end text-[10px] text-teal-100">
                    <div>
                        <span class="block uppercase opacity-75">Active Rentals</span>
                        <span class="font-bold text-xs text-white"><?= $activeRentalsCount ?> Sets Out</span>
                    </div>
                    <div class="flex items-center -space-x-1.5">
                        <span class="w-5 h-5 rounded-full bg-champagneGold/90"></span>
                        <span class="w-5 h-5 rounded-full bg-amber-500/80"></span>
                    </div>
                </div>
            </div>

            <!-- Deposit Progress Bar (Matches "Weekly payment limit" bar in Mockup) -->
            <?php
                $heldRatio = $totalDepositsCollected > 0 ? min(100, round(($heldDeposits / $totalDepositsCollected) * 100)) : 0;
            ?>
            <div class="mt-4">
                <div class="w-full bg-slate-200 rounded-full h-1.5 overflow-hidden">
                    <div class="bg-peacockBlue h-1.5 rounded-full" style="width: <?= $heldRatio ?>%"></div>
                </div>
                <div class="flex justify-between text-[11px] mt-1.5">
                    <span class="text-slate-400">Refundable Liability</span>
                    <span class="font-bold text-slate-700">₹<?= number_format($heldDeposits) ?> / ₹<?= number_format($totalDepositsCollected) ?></span>
                </div>
            </div>
        </div>

        <!-- Recent Payments Cards (Matches "Payments" section in Mockup) -->
        <div>
            <h3 class="text-sm font-bold text-slate-800 mb-3">Payments</h3>
            <div class="space-y-3">
                <?php if (empty($recentPayments)): ?>
                    <div class="bg-white p-4 rounded-2xl border border-slate-100 text-xs text-slate-400 text-center">
                        No payment records yet.
                    </div>
                <?php else: ?>
                    <?php foreach ($recentPayments as $rp): ?>
                    <div class="bg-white p-3.5 rounded-2xl shadow-xs border border-slate-100 flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-xl bg-ivoryBg text-peacockBlue flex items-center justify-center font-bold text-xs shrink-0">
                            ₹
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-bold text-slate-800 truncate">
                                <?= $rp['reference_type'] === 'deposit_refund' ? 'Refunded' : 'Received' ?> ₹<?= number_format($rp['amount'], 2) ?>
                            </p>
                            <p class="text-[10px] text-slate-400 mt-0.5">
                                <?= date('d/m/Y H:i', strtotime($rp['created_at'])) ?> • <?= strtoupper($rp['payment_mode']) ?>
                            </p>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Operations Health Progress Bars (Matches "Recent activity" bars in Mockup) -->
        <div>
            <h3 class="text-sm font-bold text-slate-800 mb-3">Operations Status</h3>
            <div class="space-y-4">
                <!-- Ready Units -->
                <div class="flex items-center gap-3">
                    <span class="w-9 h-9 rounded-xl bg-white border border-slate-100 text-peacockGreen flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                        </svg>
                    </span>
                    <div class="flex-1">
                        <div class="flex justify-between text-[11px] mb-1">
                            <span class="font-semibold text-slate-700">Ready Units (<?= $readyUnits ?>/<?= $totalUnits ?>)</span>
                            <span class="text-slate-400"><?= $readyPct ?>%</span>
                        </div>
                        <div class="w-full bg-slate-200 rounded-full h-1.5">
                            <div class="bg-peacockGreen h-1.5 rounded-full" style="width: <?= $readyPct ?>%"></div>
                        </div>
                    </div>
                </div>

                <!-- Pending Return Inspections -->
                <div class="flex items-center gap-3">
                    <span class="w-9 h-9 rounded-xl bg-white border border-slate-100 text-amber-600 flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                        </svg>
                    </span>
                    <div class="flex-1">
                        <div class="flex justify-between text-[11px] mb-1">
                            <span class="font-semibold text-slate-700">Pending Inspections</span>
                            <span class="text-slate-400"><?= $pendingInspections ?> sets</span>
                        </div>
                        <div class="w-full bg-slate-200 rounded-full h-1.5">
                            <div class="bg-champagneGold h-1.5 rounded-full" style="width: <?= min(100, $pendingInspections * 20) ?>%"></div>
                        </div>
                    </div>
                </div>

                <!-- Overdue Returns -->
                <div class="flex items-center gap-3">
                    <span class="w-9 h-9 rounded-xl bg-white border border-slate-100 text-red-600 flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </span>
                    <div class="flex-1">
                        <div class="flex justify-between text-[11px] mb-1">
                            <span class="font-semibold text-slate-700">Overdue Returns</span>
                            <span class="font-bold <?= $overdueCount > 0 ? 'text-red-600' : 'text-slate-400' ?>"><?= $overdueCount ?> overdue</span>
                        </div>
                        <div class="w-full bg-slate-200 rounded-full h-1.5">
                            <div class="bg-red-500 h-1.5 rounded-full" style="width: <?= min(100, $overdueCount * 25) ?>%"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>