<?php
// C:\xampp\htdocs\sh-ornate-admin\sales.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Helper: Find first matching column name from a table
function detectTableColumn(array $cols, array $candidates): ?string {
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) {
            return $c;
        }
    }
    return null;
}

// Helper: Normalize collation across UNION ALL branches to prevent Error 1271
function uCol(string $expr): string {
    return "CONVERT(($expr) USING utf8mb4) COLLATE utf8mb4_unicode_ci";
}

// Ensure product_units supports 'In Use' & 'Sold' lifecycle states
try {
    $pdo->exec("
        ALTER TABLE `product_units`
            MODIFY COLUMN `cleanliness_status` ENUM('Clean & Ready', 'In Use', 'Sanitizing', 'Needs Cleaning', 'Sold') NOT NULL DEFAULT 'Clean & Ready'
    ");
} catch (Throwable $e) {}

// Ensure sales_orders tracks whether stock was already deducted
try {
    $pdo->exec("ALTER TABLE `sales_orders` ADD COLUMN IF NOT EXISTS `stock_deducted` TINYINT(1) NOT NULL DEFAULT 0");
} catch (Throwable $e) {}

// Safely detect product title column (`title` vs `name`) and rental_bookings columns
$prodCols      = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
$prodTitleCol  = in_array('title', $prodCols, true) ? 'title' : 'name';

$rbCols        = $pdo->query("SHOW COLUMNS FROM `rental_bookings`")->fetchAll(PDO::FETCH_COLUMN);
$rbBookingCol  = detectTableColumn($rbCols, ['booking_number', 'order_number', 'rental_code', 'booking_code']);
$rbStatusCol   = detectTableColumn($rbCols, ['booking_status', 'rental_status', 'order_status', 'status']) ?? 'booking_status';
$rbPayStatCol  = detectTableColumn($rbCols, ['payment_status', 'pay_status']);
$rbPayMethCol  = detectTableColumn($rbCols, ['payment_method', 'payment_mode']);
$rbTxnCol      = detectTableColumn($rbCols, ['razorpay_payment_id', 'transaction_id', 'payment_id', 'txn_id']);
$rbTotalCol    = detectTableColumn($rbCols, ['rental_charge', 'total_amount', 'rental_amount', 'rent_amount', 'grand_total', 'amount', 'subtotal', 'total_rent']);
$rbDepositCol  = detectTableColumn($rbCols, ['security_deposit', 'deposit_amount', 'deposit', 'refundable_deposit']);
$rbSourceCol   = detectTableColumn($rbCols, ['booking_source', 'source']);
$rbAddrCol     = detectTableColumn($rbCols, ['delivery_address', 'shipping_address', 'address']);
$rbUnitCol     = detectTableColumn($rbCols, ['physical_unit_id', 'unit_id', 'product_unit_id']);
$rbCreatedCol  = detectTableColumn($rbCols, ['created_at', 'booked_at', 'start_date']) ?? 'id';
$hasBlockedCol = in_array('blocked_until', $rbCols, true);

// Detect physical units table (`product_units` vs `physical_units`)
$unitTable   = 'product_units';
$unitCodeCol = 'unit_code';
try {
    $uCols = $pdo->query("SHOW COLUMNS FROM `product_units`")->fetchAll(PDO::FETCH_COLUMN);
    $unitCodeCol = in_array('unit_code', $uCols, true) ? 'unit_code' : 'unique_unit_code';
} catch (Throwable $e) {
    $unitTable   = 'physical_units';
    $unitCodeCol = 'unique_unit_code';
}

// Safe SQL expressions (respects per-booking `blocked_until` when adjusted by Admin)
$rChargeSqlExpr  = $rbTotalCol   ? "COALESCE(rb.`$rbTotalCol`, 0)"   : "0";
$rDepositSqlExpr = $rbDepositCol ? "COALESCE(rb.`$rbDepositCol`, 0)" : "0";
$rTotalSqlExpr   = "($rChargeSqlExpr + $rDepositSqlExpr)";
$rCreatedSqlExpr = $rbCreatedCol === 'id' ? "NOW()" : "rb.`$rbCreatedCol`";
$rBufferExpr     = "COALESCE(p.buffer_days, 2)";
$rNextFreeExpr   = $hasBlockedCol
    ? "DATE_ADD(COALESCE(rb.blocked_until, DATE_ADD(rb.end_date, INTERVAL $rBufferExpr DAY)), INTERVAL 1 DAY)"
    : "DATE_ADD(rb.end_date, INTERVAL ($rBufferExpr + 1) DAY)";
$rEffBufferExpr  = $hasBlockedCol
    ? "GREATEST(0, DATEDIFF(COALESCE(rb.blocked_until, DATE_ADD(rb.end_date, INTERVAL $rBufferExpr DAY)), rb.end_date))"
    : "$rBufferExpr";

$toastData = null;

/**
 * Sync physical unit state in `product_units` whenever a rental booking changes status
 */
function syncRentalPhysicalUnit(PDO $pdo, int $bookingId, string $newStatus, ?string $rbUnitCol): void {
    $bStmt = $pdo->prepare("SELECT * FROM rental_bookings WHERE id = ?");
    $bStmt->execute([$bookingId]);
    $booking = $bStmt->fetch(PDO::FETCH_ASSOC);
    if (!$booking) return;

    $productId = (int)($booking['product_id'] ?? 0);
    $unitId    = $rbUnitCol ? (int)($booking[$rbUnitCol] ?? 0) : 0;

    // 1. Dispatched / Active -> Auto-assign a Ready physical unit if missing & mark "In Use"
    if (in_array($newStatus, ['dispatched', 'active'], true)) {
        if ($unitId <= 0 && $productId > 0) {
            $findUnit = $pdo->prepare("
                SELECT id FROM product_units
                WHERE product_id = ?
                  AND cleanliness_status = 'Clean & Ready'
                  AND condition_status = 'Good'
                ORDER BY id ASC
                LIMIT 1
            ");
            $findUnit->execute([$productId]);
            $unitId = (int)$findUnit->fetchColumn();

            if ($unitId > 0 && $rbUnitCol) {
                $pdo->prepare("UPDATE rental_bookings SET `$rbUnitCol` = ? WHERE id = ?")->execute([$unitId, $bookingId]);
            }
        }
        if ($unitId > 0) {
            $pdo->prepare("UPDATE product_units SET cleanliness_status = 'In Use' WHERE id = ?")->execute([$unitId]);
        }
    }
    // 2. Returned Pending Inspection -> Mark unit "Needs Cleaning" so Inventory blocks it for inspection
    elseif ($newStatus === 'returned_pending_inspection') {
        if ($unitId > 0) {
            $pdo->prepare("UPDATE product_units SET cleanliness_status = 'Needs Cleaning' WHERE id = ?")->execute([$unitId]);
        }
    }
    // 3. Completed -> Release unit back to "Clean & Ready" (if not Damaged/Under Repair)
    elseif ($newStatus === 'completed') {
        if ($unitId > 0) {
            $pdo->prepare("
                UPDATE product_units
                SET cleanliness_status = 'Clean & Ready'
                WHERE id = ? AND condition_status IN ('Good', 'Needs Polishing')
            ")->execute([$unitId]);
        }
    }
    // 4. Cancelled -> If unit was held "In Use" for this booking, release it
    elseif ($newStatus === 'cancelled') {
        if ($unitId > 0) {
            $pdo->prepare("
                UPDATE product_units
                SET cleanliness_status = 'Clean & Ready'
                WHERE id = ? AND cleanliness_status = 'In Use'
            ")->execute([$unitId]);
        }
    }
}

/**
 * Sync product stock_qty whenever a selling order is confirmed/shipped/delivered or cancelled/refunded
 */
function syncSellingOrderStock(PDO $pdo, int $orderId, string $orderStatus, string $payStatus): void {
    $oStmt = $pdo->prepare("SELECT id, COALESCE(stock_deducted, 0) AS stock_deducted FROM sales_orders WHERE id = ?");
    $oStmt->execute([$orderId]);
    $ord = $oStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ord) return;

    $alreadyDeducted = ((int)$ord['stock_deducted'] === 1);
    $isCommitted     = (in_array($orderStatus, ['confirmed', 'processing', 'shipped', 'delivered'], true) || $payStatus === 'paid')
                       && !in_array($orderStatus, ['cancelled'], true)
                       && !in_array($payStatus, ['refunded', 'failed'], true);

    $itemsStmt = $pdo->prepare("SELECT product_id, quantity FROM sales_order_items WHERE sales_order_id = ?");
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($isCommitted && !$alreadyDeducted) {
        foreach ($items as $it) {
            $pid = (int)$it['product_id'];
            $qty = max(1, (int)$it['quantity']);
            $pdo->prepare("UPDATE products SET stock_qty = GREATEST(0, COALESCE(stock_qty, 0) - ?) WHERE id = ?")->execute([$qty, $pid]);
        }
        $pdo->prepare("UPDATE sales_orders SET stock_deducted = 1 WHERE id = ?")->execute([$orderId]);
    } elseif (!$isCommitted && $alreadyDeducted) {
        foreach ($items as $it) {
            $pid = (int)$it['product_id'];
            $qty = max(1, (int)$it['quantity']);
            $pdo->prepare("UPDATE products SET stock_qty = COALESCE(stock_qty, 0) + ? WHERE id = ?")->execute([$qty, $pid]);
        }
        $pdo->prepare("UPDATE sales_orders SET stock_deducted = 0 WHERE id = ?")->execute([$orderId]);
    }
}

// Helper to delete one order/rental safely
function deleteUnifiedOrder(PDO $pdo, string $kind, int $id, ?string $rbUnitCol = null): bool {
    if ($id <= 0) return false;
    if ($kind === 'rental') {
        syncRentalPhysicalUnit($pdo, $id, 'cancelled', $rbUnitCol);
        try {
            $pdo->prepare("DELETE FROM rental_change_requests WHERE rental_booking_id = ?")->execute([$id]);
        } catch (Throwable $e) {}
        $stmt = $pdo->prepare("DELETE FROM rental_bookings WHERE id = ?");
        return $stmt->execute([$id]) && $stmt->rowCount() > 0;
    } elseif ($kind === 'sale') {
        syncSellingOrderStock($pdo, $id, 'cancelled', 'refunded');
        try {
            $pdo->prepare("DELETE FROM sales_order_items WHERE sales_order_id = ?")->execute([$id]);
        } catch (Throwable $e) {}
        $stmt = $pdo->prepare("DELETE FROM sales_orders WHERE id = ?");
        return $stmt->execute([$id]) && $stmt->rowCount() > 0;
    }
    return false;
}

// =========================================================================
// 1. INDIVIDUAL DELETE
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_single'])) {
    $delKind = trim((string)($_POST['del_kind'] ?? ''));
    $delId   = (int)($_POST['del_id'] ?? 0);

    try {
        $pdo->beginTransaction();
        $deleted = deleteUnifiedOrder($pdo, $delKind, $delId, $rbUnitCol);
        $pdo->commit();

        if ($deleted) {
            if (function_exists('logAdminAction')) {
                logAdminAction($pdo, $adminId ?? 0, 'ORDER_DELETED', "Deleted $delKind #$delId");
            }
            $toastData = ['type' => 'success', 'text' => 'Order deleted & inventory synced successfully.'];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $toastData = ['type' => 'error', 'text' => 'Unable to delete order: ' . $e->getMessage()];
    }
}

// =========================================================================
// 2. BULK DELETE
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    $selectedKeys = $_POST['selected_orders'] ?? [];
    $deletedCount = 0;

    if (is_array($selectedKeys) && !empty($selectedKeys)) {
        try {
            $pdo->beginTransaction();
            foreach ($selectedKeys as $key) {
                $partsKey = explode(':', (string)$key, 2);
                if (count($partsKey) === 2) {
                    $k = $partsKey[0];
                    $i = (int)$partsKey[1];
                    if (deleteUnifiedOrder($pdo, $k, $i, $rbUnitCol)) {
                        $deletedCount++;
                    }
                }
            }
            $pdo->commit();

            if ($deletedCount > 0) {
                if (function_exists('logAdminAction')) {
                    logAdminAction($pdo, $adminId ?? 0, 'BULK_ORDER_DELETED', "Bulk deleted $deletedCount orders");
                }
                $toastData = ['type' => 'success', 'text' => "$deletedCount selected order(s) deleted & inventory synced."];
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $toastData = ['type' => 'error', 'text' => 'Bulk delete failed: ' . $e->getMessage()];
        }
    }
}

// =========================================================================
// 3. UPDATE ORDER / RENTAL FROM MODAL POPUP (SYNCS INVENTORY & STOCK)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_modal_order'])) {
    $kind       = trim((string)($_POST['modal_kind'] ?? ''));
    $recordId   = (int)($_POST['modal_id'] ?? 0);
    $newStatus  = trim((string)($_POST['modal_order_status'] ?? ''));
    $newPayStat = trim((string)($_POST['modal_payment_status'] ?? ''));
    $newPayMeth = strtoupper(trim((string)($_POST['modal_payment_method'] ?? '')));

    if ($kind === 'sale' && $recordId > 0) {
        $allowedOrderStatuses = ['pending_payment', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];
        $allowedPayStatuses   = ['pending', 'paid', 'failed', 'refunded'];

        if (!in_array($newStatus, $allowedOrderStatuses, true)) $newStatus = 'pending_payment';
        if (!in_array($newPayStat, $allowedPayStatuses, true)) $newPayStat = 'pending';

        if ($newPayMeth !== '') {
            $stmt = $pdo->prepare("UPDATE sales_orders SET order_status = ?, payment_status = ?, payment_method = ? WHERE id = ?");
            $stmt->execute([$newStatus, $newPayStat, $newPayMeth, $recordId]);
        } else {
            $stmt = $pdo->prepare("UPDATE sales_orders SET order_status = ?, payment_status = ? WHERE id = ?");
            $stmt->execute([$newStatus, $newPayStat, $recordId]);
        }

        // Sync product stock_qty automatically
        syncSellingOrderStock($pdo, $recordId, $newStatus, $newPayStat);

        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'SALES_ORDER_UPDATED', "Sales Order #$recordId updated to $newStatus ($newPayStat)");
        }
        $toastData = [
            'type' => 'success',
            'text' => 'Selling order updated to ' . strtoupper(str_replace('_', ' ', $newStatus)) . ' & stock synced.'
        ];
    } elseif ($kind === 'rental' && $recordId > 0) {
        $allowedRentalStatuses = ['pending_payment', 'confirmed', 'dispatched', 'active', 'returned_pending_inspection', 'completed', 'cancelled'];
        $allowedPayStatuses    = ['pending', 'paid', 'failed', 'partially_refunded', 'refunded'];

        if (!in_array($newStatus, $allowedRentalStatuses, true)) $newStatus = 'confirmed';
        if (!in_array($newPayStat, $allowedPayStatuses, true)) $newPayStat = 'pending';

        if ($newPayStat === 'paid' && $newStatus === 'pending_payment') {
            $newStatus = 'confirmed';
        }
        if (in_array($newPayStat, ['refunded', 'failed'], true) && in_array($newStatus, ['pending_payment', 'confirmed'], true)) {
            $newStatus = 'cancelled';
        }

        $customBufferDays = max(0, min(15, (int)($_POST['modal_buffer_days'] ?? 2)));

        $sets      = ["`$rbStatusCol` = ?"];
        $paramsUpd = [$newStatus];

        if ($rbPayStatCol) {
            $sets[]      = "`$rbPayStatCol` = ?";
            $paramsUpd[] = $newPayStat;
        }
        if ($rbPayMethCol && $newPayMeth !== '') {
            $sets[]      = "`$rbPayMethCol` = ?";
            $paramsUpd[] = $newPayMeth;
        }
        if ($hasBlockedCol) {
            $sets[]      = "`blocked_until` = DATE_ADD(`end_date`, INTERVAL ? DAY)";
            $paramsUpd[] = $customBufferDays;
        }
        $paramsUpd[] = $recordId;

        $stmt = $pdo->prepare("UPDATE rental_bookings SET " . implode(', ', $sets) . " WHERE id = ?");
        $stmt->execute($paramsUpd);

        // Sync Physical Unit in `product_units` (`In Use` / `Needs Cleaning` / `Clean & Ready`)
        syncRentalPhysicalUnit($pdo, $recordId, $newStatus, $rbUnitCol);

        if (function_exists('logAdminAction')) {
            logAdminAction($pdo, $adminId ?? 0, 'RENTAL_ORDER_UPDATED', "Rental Booking #$recordId updated to $newStatus ($newPayStat, buffer={$customBufferDays}d)");
        }
        $toastData = [
            'type' => 'success',
            'text' => 'Rental updated to ' . strtoupper(str_replace('_', ' ', $newStatus)) . ' & physical inventory synced.'
        ];
    }
}

// =========================================================================
// INITIAL URL PARAMETERS (FOR DEEP-LINKING / BOOKMARKS)
// =========================================================================
$activeType   = strtolower(trim((string)($_GET['type'] ?? 'all')));
if (!in_array($activeType, ['all', 'rental', 'sale'], true)) {
    $activeType = 'all';
}
$search       = trim((string)($_GET['q'] ?? ''));
$filterMethod = strtoupper(trim((string)($_GET['pay_method'] ?? '')));
$filterPay    = strtolower(trim((string)($_GET['pay_status'] ?? '')));
$filterStatus = strtolower(trim((string)($_GET['status'] ?? '')));
$perPage      = max(5, min(100, (int)($_GET['limit'] ?? 15)));
$page         = max(1, (int)($_GET['page'] ?? 1));

// -------------------------------------------------------------------------
// BUILD UNIFIED QUERY
// -------------------------------------------------------------------------
$parts = [];

// PART A: RENTAL BOOKINGS
$rBookExpr  = $rbBookingCol ? "COALESCE(NULLIF(rb.`$rbBookingCol`, ''), CONCAT('RNT-', LPAD(rb.id, 4, '0')))" : "CONCAT('RNT-', LPAD(rb.id, 4, '0'))";
$rStatExpr  = in_array($rbStatusCol, $rbCols, true) ? "COALESCE(rb.`$rbStatusCol`, 'confirmed')" : "'confirmed'";
$rPayExpr   = $rbPayStatCol ? "COALESCE(rb.`$rbPayStatCol`, 'pending')" : "'paid'";
$rMethExpr  = $rbPayMethCol ? "COALESCE(rb.`$rbPayMethCol`, 'ONLINE')" : "'ONLINE'";
$rTxnExpr   = $rbTxnCol ? "COALESCE(rb.`$rbTxnCol`, '')" : "''";
$rSrcExpr   = $rbSourceCol ? "COALESCE(rb.`$rbSourceCol`, 'website')" : "'website'";
$rAddrExpr  = $rbAddrCol ? "COALESCE(rb.`$rbAddrCol`, '')" : "''";
$rUnitJoin  = $rbUnitCol ? "LEFT JOIN `$unitTable` pu ON rb.`$rbUnitCol` = pu.id" : "";
$rUnitCode  = $rbUnitCol ? "COALESCE(pu.`$unitCodeCol`, '')" : "''";

$rItemsExpr = "CONCAT(
    COALESCE(p.`$prodTitleCol`, 'Jewellery Set'),
    IF(COALESCE(p.sku, '') != '', CONCAT(' (', p.sku, ')'), ''),
    IF($rUnitCode != '', CONCAT(' [Unit: ', $rUnitCode, ']'), '')
)";

$parts[] = "
    SELECT
        " . uCol("'rental'") . " AS order_kind,
        rb.id AS id,
        " . uCol($rBookExpr) . " AS order_number,
        " . uCol($rSrcExpr) . " AS booking_source,
        $rCreatedSqlExpr AS created_at,
        " . uCol("COALESCE(c.full_name, 'Guest Customer')") . " AS full_name,
        " . uCol("COALESCE(c.phone, '-')") . " AS phone,
        " . uCol($rAddrExpr) . " AS delivery_address,
        " . uCol($rItemsExpr) . " AS items_summary,
        rb.start_date AS start_date,
        rb.end_date AS end_date,
        $rEffBufferExpr AS booking_buffer_days,
        $rBufferExpr AS default_buffer_days,
        $rChargeSqlExpr AS rental_charge,
        $rTotalSqlExpr AS total_amount,
        $rDepositSqlExpr AS security_deposit,
        " . uCol($rMethExpr) . " AS payment_method,
        " . uCol($rTxnExpr) . " AS txn_ref,
        " . uCol($rPayExpr) . " AS payment_status,
        " . uCol($rStatExpr) . " AS order_status,
        CASE
            WHEN LOWER($rPayExpr) IN ('refunded', 'failed') THEN 'available'
            WHEN LOWER($rStatExpr) IN ('completed', 'cancelled', 'returned_pending_inspection') THEN 'available'
            WHEN LOWER($rPayExpr) = 'paid' OR LOWER($rStatExpr) IN ('dispatched', 'active') THEN 'rented'
            ELSE 'pending'
        END AS unit_availability_status,
        $rNextFreeExpr AS next_available_date
    FROM rental_bookings rb
    LEFT JOIN customers c ON rb.customer_id = c.id
    LEFT JOIN products p ON rb.product_id = p.id
    $rUnitJoin
";

// PART B: SELLING ORDERS
$sItemsSub = "(
    SELECT GROUP_CONCAT(CONCAT(p.`$prodTitleCol`, ' (', COALESCE(p.sku, ''), ') x', soi.quantity) SEPARATOR ', ')
    FROM sales_order_items soi
    JOIN products p ON soi.product_id = p.id
    WHERE soi.sales_order_id = so.id
)";

$parts[] = "
    SELECT
        " . uCol("'sale'") . " AS order_kind,
        so.id AS id,
        " . uCol("COALESCE(so.order_number, CONCAT('ORD-', LPAD(so.id, 4, '0')))") . " AS order_number,
        " . uCol("COALESCE(so.booking_source, 'website')") . " AS booking_source,
        so.created_at AS created_at,
        " . uCol("COALESCE(c.full_name, 'Guest Customer')") . " AS full_name,
        " . uCol("COALESCE(c.phone, '-')") . " AS phone,
        " . uCol("COALESCE(NULLIF(so.delivery_address, ''), so.shipping_address, '')") . " AS delivery_address,
        " . uCol("COALESCE($sItemsSub, '-')") . " AS items_summary,
        NULL AS start_date,
        NULL AS end_date,
        0 AS booking_buffer_days,
        0 AS default_buffer_days,
        0 AS rental_charge,
        COALESCE(so.total_amount, 0) AS total_amount,
        0 AS security_deposit,
        " . uCol("COALESCE(so.payment_method, 'ONLINE')") . " AS payment_method,
        " . uCol("COALESCE(NULLIF(so.razorpay_payment_id, ''), so.transaction_id, '')") . " AS txn_ref,
        " . uCol("COALESCE(so.payment_status, 'pending')") . " AS payment_status,
        " . uCol("COALESCE(so.order_status, 'pending_payment')") . " AS order_status,
        'na' AS unit_availability_status,
        NULL AS next_available_date
    FROM sales_orders so
    LEFT JOIN customers c ON so.customer_id = c.id
";

$unionSql  = implode("\nUNION ALL\n", $parts);
$finalStmt = $pdo->query("
    SELECT * FROM ($unionSql) AS combined_orders
    ORDER BY created_at DESC, id DESC
");
$orders = $finalStmt->fetchAll(PDO::FETCH_ASSOC);

// =========================================================================
// KPI SUMMARY
// =========================================================================
$stats = [
    'total_rentals' => 0,
    'total_sales'   => 0,
    'paid_orders'   => 0,
    'revenue'       => 0.0,
    'currently_rented_units' => 0
];
try {
    $sRow = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN LOWER(COALESCE(payment_status,'')) = 'paid' THEN 1 ELSE 0 END) AS paid_cnt,
            COALESCE(SUM(CASE WHEN LOWER(COALESCE(payment_status,'')) = 'paid' THEN total_amount ELSE 0 END), 0) AS paid_rev
        FROM sales_orders
    ")->fetch();

    $rStatusCheck   = in_array($rbStatusCol, $rbCols, true)
        ? "LOWER(COALESCE(`$rbStatusCol`,'')) IN ('confirmed','dispatched','active','returned_pending_inspection','completed')"
        : "1=1";
    $rPayCond       = $rbPayStatCol ? "LOWER(COALESCE(`$rbPayStatCol`,'')) = 'paid'" : $rStatusCheck;
    $rChargeColExpr = $rbTotalCol   ? "COALESCE(`$rbTotalCol`, 0)"   : "0";
    $rDepColExpr    = $rbDepositCol ? "COALESCE(`$rbDepositCol`, 0)" : "0";
    $rRevExpr       = "($rChargeColExpr + $rDepColExpr)";

    $rRow = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN $rPayCond THEN 1 ELSE 0 END) AS paid_cnt,
            COALESCE(SUM(CASE WHEN $rPayCond THEN $rRevExpr ELSE 0 END), 0) AS paid_rev
        FROM rental_bookings
    ")->fetch();

    $activeEndCond = $hasBlockedCol ? "COALESCE(blocked_until, end_date) >= CURDATE()" : "end_date >= CURDATE()";
    $rActiveCheck  = in_array($rbStatusCol, $rbCols, true)
        ? "LOWER(COALESCE(`$rbStatusCol`,'')) NOT IN ('completed','cancelled','returned_pending_inspection') AND (($rPayCond) OR LOWER(COALESCE(`$rbStatusCol`,'')) IN ('dispatched','active')) AND $activeEndCond"
        : "1=0";

    $rentedUnitsRow = $pdo->query("SELECT COUNT(*) AS cnt FROM rental_bookings WHERE $rActiveCheck")->fetch();

    $stats['total_rentals'] = (int)($rRow['total'] ?? 0);
    $stats['total_sales']   = (int)($sRow['total'] ?? 0);
    $stats['paid_orders']   = (int)($sRow['paid_cnt'] ?? 0) + (int)($rRow['paid_cnt'] ?? 0);
    $stats['revenue']       = (float)($sRow['paid_rev'] ?? 0) + (float)($rRow['paid_rev'] ?? 0);
    $stats['currently_rented_units'] = (int)($rentedUnitsRow['cnt'] ?? 0);
} catch (Throwable $e) {}

function renderOrderKindBadge(string $kind): string
{
    if ($kind === 'rental') {
        return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-teal-50 text-peacockGreen border border-teal-200 text-[10px] font-bold uppercase"><span class="w-1.5 h-1.5 rounded-full bg-peacockGreen"></span> Rental</span>';
    }
    return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-sky-50 text-peacockBlue border border-sky-200 text-[10px] font-bold uppercase"><span class="w-1.5 h-1.5 rounded-full bg-peacockBlue"></span> Selling</span>';
}

function renderAvailabilityBadge(string $status, ?string $nextDate, int $bufDays = 2): string {
    if ($status === 'rented' && $nextDate) {
        $date = date('d M Y', strtotime($nextDate));
        return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-bold"><i class="bi bi-clock-history"></i> In Use / Rented (Free: ' . $date . ' • ' . $bufDays . 'd buf)</span>';
    }
    if ($status === 'available') {
        return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-bold"><i class="bi bi-check-circle-fill"></i> Available</span>';
    }
    return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-bold"><i class="bi bi-hourglass-split"></i> Unpaid / Not Blocked</span>';
}

function renderPaymentMethodBadge(?string $method): string
{
    $m = strtoupper(trim((string)$method));
    if ($m === 'RAZORPAY') {
        return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200 text-[11px] font-bold"><i class="bi bi-shield-lock-fill"></i> RAZORPAY</span>';
    }
    if ($m === 'UPI') {
        return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-teal-50 text-teal-700 border border-teal-200 text-[11px] font-bold"><i class="bi bi-qr-code-scan"></i> UPI / QR</span>';
    }
    if ($m === 'COD') {
        return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 text-[11px] font-bold"><i class="bi bi-cash-stack"></i> COD</span>';
    }
    return '<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[11px] font-bold">' . htmlspecialchars($m !== '' ? $m : 'ONLINE') . '</span>';
}

function renderPaymentStatusBadge(?string $status): string
{
    $s = strtolower(trim((string)$status));
    if ($s === 'paid') {
        return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-bold uppercase"><span class="w-1.5 h-1.5 rounded-full bg-emerald-600"></span> Paid</span>';
    }
    if ($s === 'partially_refunded' || $s === 'partial') {
        return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-sky-100 text-sky-800 text-[10px] font-bold uppercase">' . htmlspecialchars(str_replace('_', ' ', $s)) . '</span>';
    }
    if ($s === 'failed' || $s === 'refunded') {
        return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[10px] font-bold uppercase">' . htmlspecialchars($s) . '</span>';
    }
    return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold uppercase">Pending</span>';
}

function renderOrderStatusBadge(?string $status): string
{
    $s = strtolower(trim((string)$status));
    $label = ucwords(str_replace('_', ' ', $s !== '' ? $s : 'pending'));
    if (in_array($s, ['confirmed', 'delivered', 'completed'], true)) {
        return '<span class="inline-flex items-center px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200 text-[11px] font-semibold">' . htmlspecialchars($label) . '</span>';
    }
    if (in_array($s, ['active', 'dispatched', 'shipped', 'processing'], true)) {
        return '<span class="inline-flex items-center px-2 py-0.5 rounded-md bg-sky-50 text-sky-700 border border-sky-200 text-[11px] font-semibold">' . htmlspecialchars($label) . '</span>';
    }
    if ($s === 'cancelled') {
        return '<span class="inline-flex items-center px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 border border-rose-200 text-[11px] font-semibold">' . htmlspecialchars($label) . '</span>';
    }
    return '<span class="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200 text-[11px] font-semibold">' . htmlspecialchars($label) . '</span>';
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
    from { opacity: 0; transform: translateY(12px) scale(0.96); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.animate-toast-in {
    animation: toastSlideIn 0.25s ease-out forwards;
}
#orderDetailModal:not(.hidden),
#mobileSalesFilterModal:not(.hidden),
#deleteOrderConfirmModal:not(.hidden) {
    animation: modalBackdropFade 0.18s ease-out forwards;
}
#orderDetailModal:not(.hidden) > div,
#mobileSalesFilterModal:not(.hidden) > div,
#deleteOrderConfirmModal:not(.hidden) > div {
    animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}
</style>

<!-- TOP-RIGHT FLOATING TOAST CONTAINER -->
<div id="adminToastContainer" class="fixed top-5 right-5 z-[9999] flex flex-col gap-2.5 max-w-sm w-full pointer-events-none"></div>

<div class="space-y-3">
    <!-- ===================================================================== -->
    <!-- SEGMENTED SWITCHER (INSTANT CLIENT-SIDE SWITCH — NO PAGE RELOAD)      -->
    <!-- ===================================================================== -->
    <div>
        <div class="w-full max-w-lg mx-auto grid grid-cols-3 p-1 rounded-2xl bg-[#E9EEF3] border border-slate-200/80 gap-1">
            <button type="button" id="salesTabAll" onclick="switchOrderTab('all')"
               class="flex items-center justify-center gap-1.5 py-2 px-2 sm:px-3 rounded-xl text-xs font-bold transition-all cursor-pointer <?= $activeType === 'all' ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-600 hover:text-slate-900' ?>">
                <span class="w-2 h-2 rounded-full bg-slate-700 shrink-0"></span>
                <span>All (<?= $stats['total_rentals'] + $stats['total_sales'] ?>)</span>
            </button>

            <button type="button" id="salesTabRental" onclick="switchOrderTab('rental')"
               class="flex items-center justify-center gap-1.5 py-2 px-2 sm:px-3 rounded-xl text-xs font-bold transition-all cursor-pointer <?= $activeType === 'rental' ? 'bg-white text-peacockGreen shadow-sm' : 'text-slate-600 hover:text-peacockGreen' ?>">
                <span class="w-2 h-2 rounded-full bg-peacockGreen shrink-0"></span>
                <span>Rentals (<?= $stats['total_rentals'] ?>)</span>
            </button>

            <button type="button" id="salesTabSale" onclick="switchOrderTab('sale')"
               class="flex items-center justify-center gap-1.5 py-2 px-2 sm:px-3 rounded-xl text-xs font-bold transition-all cursor-pointer <?= $activeType === 'sale' ? 'bg-white text-peacockBlue shadow-sm' : 'text-slate-600 hover:text-peacockBlue' ?>">
                <span class="w-2 h-2 rounded-full bg-peacockBlue shrink-0"></span>
                <span>Selling (<?= $stats['total_sales'] ?>)</span>
            </button>
        </div>
    </div>

    <!-- KPI SUMMARY CARDS -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-2.5 sm:gap-3">
        <div class="bg-white px-3.5 py-2.5 sm:py-3 rounded-xl border border-teal-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Rental Bookings</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5"><?= number_format($stats['total_rentals']) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 sm:py-3 rounded-xl border border-sky-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Selling Orders</span>
            <div class="text-lg sm:text-xl font-bold text-peacockBlue mt-0.5"><?= number_format($stats['total_sales']) ?></div>
        </div>
        <div class="bg-white px-3.5 py-2.5 sm:py-3 rounded-xl border border-rose-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Currently Rented</span>
            <div class="flex items-baseline gap-2 mt-0.5">
                <span class="text-lg sm:text-xl font-bold text-rose-600"><?= number_format($stats['currently_rented_units']) ?></span>
                <span class="text-[10px] text-rose-500 truncate hidden sm:inline">Active blocking dates</span>
            </div>
        </div>
        <div class="bg-white px-3.5 py-2.5 sm:py-3 rounded-xl border border-amber-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Paid Orders</span>
            <div class="text-lg sm:text-xl font-bold text-emerald-700 mt-0.5"><?= number_format($stats['paid_orders']) ?></div>
        </div>
        <div class="col-span-2 lg:col-span-1 bg-white px-3.5 py-2.5 sm:py-3 rounded-xl border border-amber-200/80 shadow-xs">
            <span class="text-[10px] uppercase tracking-wider text-slate-500 font-semibold block">Collected Revenue</span>
            <div class="text-lg sm:text-xl font-bold text-peacockGreen mt-0.5">₹<?= number_format($stats['revenue'], 2) ?></div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MAIN ORDERS CONTAINER                                                 -->
    <!-- ===================================================================== -->
    <?php
        $headerBgClass = $activeType === 'rental'
            ? 'bg-[#F4FBF9] border-teal-100'
            : ($activeType === 'sale' ? 'bg-[#F2F8FB] border-sky-100' : 'bg-slate-50/90 border-slate-200/80');
        $headerTitleClass = $activeType === 'rental'
            ? 'text-peacockGreen'
            : ($activeType === 'sale' ? 'text-peacockBlue' : 'text-slate-800');
        $headerDotClass = $activeType === 'rental'
            ? 'bg-peacockGreen'
            : ($activeType === 'sale' ? 'bg-peacockBlue' : 'bg-slate-700');
    ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <!-- HEADER BAR -->
        <div id="salesCardHeader" class="px-4 sm:px-6 py-3 <?= $headerBgClass ?> border-b flex items-center justify-between gap-2 transition-colors">
            <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
                <span id="salesCardDot" class="w-2.5 h-2.5 rounded-full <?= $headerDotClass ?> shrink-0"></span>
                <h3 id="salesCardTitle" class="text-sm sm:text-base font-bold <?= $headerTitleClass ?> truncate">
                    <?= $activeType === 'rental' ? 'Rental Bookings' : ($activeType === 'sale' ? 'Selling Orders' : 'All Rental & Selling Orders') ?>
                </h3>
                <span id="salesVisibleCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($orders) ?> orders)</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <!-- BULK DELETE BUTTON (APPEARS WHEN ROWS CHECKED) -->
                <button type="button" id="bulkDeleteBtn" onclick="openBulkDeleteConfirmModal()"
                        class="hidden items-center gap-1.5 px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                    <span class="hidden sm:inline">Delete</span>
                    <span>(<span id="selectedCount">0</span>)</span>
                </button>

                <!-- MOBILE SEARCH ICON BUTTON (< lg) -->
                <button type="button" onclick="toggleMobileSalesSearch()"
                    title="Search Orders"
                    class="lg:hidden w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </button>

                <!-- MOBILE FILTER ICON BUTTON (< lg) -->
                <button type="button" onclick="openMobileSalesFilterModal()"
                    title="Filter Orders"
                    class="lg:hidden relative w-8 h-8 rounded-xl border border-slate-200 bg-white text-peacockBlue hover:bg-slate-50 grid place-items-center transition">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span id="mobileFilterBadgeCount" class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold items-center justify-center">0</span>
                </button>

                <!-- LIVE RESET FILTERS BUTTON -->
                <button type="button" id="resetFiltersBtn" onclick="resetAllOrderFilters()"
                    class="hidden items-center gap-1 text-xs font-semibold text-rose-700 hover:underline px-2 cursor-pointer">
                    <i class="bi bi-x-circle"></i> Reset
                </button>
            </div>
        </div>

        <!-- MOBILE EXPANDABLE AUTO-SEARCH BAR (< lg ONLY) -->
        <div id="mobileSalesSearchBar" class="<?= $search !== '' ? '' : 'hidden' ?> lg:hidden px-4 py-2 bg-slate-50 border-b border-slate-200/80">
            <div class="relative flex items-center">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input type="search" id="mobileSalesSearchInput" value="<?= htmlspecialchars($search) ?>"
                    oninput="syncAndFilterOrders('q', this.value)"
                    placeholder="Type to search Order #, Customer, Phone, Payment ID..."
                    class="w-full pl-9 pr-8 py-1.5 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockBlue">
                <button type="button" id="mobileSearchClearBtn" onclick="syncAndFilterOrders('q', '')"
                    class="<?= $search !== '' ? '' : 'hidden' ?> absolute right-2.5 top-1/2 -translate-y-1/2 w-5 h-5 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
            </div>
        </div>

        <!-- DESKTOP AUTO-FILTER BAR (STRICTLY HIDDEN ON MOBILE VIA WRAPPER) -->
        <div class="hidden lg:block px-6 py-3 bg-slate-50/60 border-b border-slate-100">
            <div class="grid grid-cols-12 gap-2.5 text-xs">
                <div class="col-span-4 relative">
                    <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                    <input type="text" id="desktopSearchInput" value="<?= htmlspecialchars($search) ?>"
                        oninput="syncAndFilterOrders('q', this.value)"
                        placeholder="Search Order #, Customer, Phone, Item, Payment ID..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                </div>

                <div class="col-span-2">
                    <select id="desktopPayMethodSelect" onchange="syncAndFilterOrders('payMethod', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue cursor-pointer">
                        <option value="">All Payment Modes</option>
                        <option value="RAZORPAY" <?= $filterMethod === 'RAZORPAY' ? 'selected' : '' ?>>Razorpay</option>
                        <option value="UPI" <?= $filterMethod === 'UPI' ? 'selected' : '' ?>>UPI / QR</option>
                        <option value="COD" <?= $filterMethod === 'COD' ? 'selected' : '' ?>>Cash on Delivery</option>
                    </select>
                </div>

                <div class="col-span-2">
                    <select id="desktopPayStatusSelect" onchange="syncAndFilterOrders('payStatus', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue cursor-pointer">
                        <option value="">All Payment Status</option>
                        <option value="paid" <?= $filterPay === 'paid' ? 'selected' : '' ?>>Paid</option>
                        <option value="pending" <?= $filterPay === 'pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="failed" <?= $filterPay === 'failed' ? 'selected' : '' ?>>Failed</option>
                        <option value="partially_refunded" <?= $filterPay === 'partially_refunded' ? 'selected' : '' ?>>Partially Refunded</option>
                        <option value="refunded" <?= $filterPay === 'refunded' ? 'selected' : '' ?>>Refunded</option>
                    </select>
                </div>

                <div class="col-span-2">
                    <select id="desktopStatusSelect" onchange="syncAndFilterOrders('orderStatus', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue cursor-pointer">
                        <option value="">All Order Status</option>
                        <?php foreach (['pending_payment', 'confirmed', 'processing', 'dispatched', 'active', 'shipped', 'delivered', 'returned_pending_inspection', 'completed', 'cancelled'] as $st): ?>
                            <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-span-2">
                    <select id="desktopLimitSelect" onchange="syncAndFilterOrders('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockBlue cursor-pointer">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>" <?= $perPage === $lim ? 'selected' : '' ?>>Show <?= $lim ?> / page</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- HIDDEN BULK DELETE FORM -->
        <form id="bulkDeleteForm" method="POST" action="sales.php" class="hidden">
            <input type="hidden" name="bulk_delete" value="1">
            <div id="bulkDeleteInputs"></div>
        </form>

        <!-- HIDDEN SINGLE DELETE FORM -->
        <form id="singleDeleteForm" method="POST" action="sales.php" class="hidden">
            <input type="hidden" name="delete_single" value="1">
            <input type="hidden" name="del_kind" id="singleDelKind">
            <input type="hidden" name="del_id" id="singleDelId">
        </form>

        <!-- MOBILE SINGLE-ROW LIST (< md) -->
        <div id="salesMobileList" class="md:hidden divide-y divide-slate-100">
            <?php foreach ($orders as $idx => $o):
                $isRental = ($o['order_kind'] === 'rental');
                $rowKey   = $o['order_kind'] . ':' . (int)$o['id'];
                $jsonData = htmlspecialchars(json_encode($o, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                $payStat  = strtolower(trim((string)($o['payment_status'] ?? 'pending')));
                $payDot   = $payStat === 'paid' ? 'bg-emerald-500' : (in_array($payStat, ['failed', 'refunded'], true) ? 'bg-rose-500' : 'bg-amber-500');
                $searchHaystack = strtolower(
                    ($o['order_number'] ?? '') . ' ' .
                    ($o['full_name'] ?? '') . ' ' .
                    ($o['phone'] ?? '') . ' ' .
                    ($o['items_summary'] ?? '') . ' ' .
                    ($o['txn_ref'] ?? '')
                );
            ?>
                <div data-idx="<?= $idx ?>"
                     data-kind="<?= htmlspecialchars($o['order_kind']) ?>"
                     data-pay-method="<?= htmlspecialchars(strtoupper(trim((string)($o['payment_method'] ?? '')))) ?>"
                     data-pay-status="<?= htmlspecialchars($payStat) ?>"
                     data-order-status="<?= htmlspecialchars(strtolower(trim((string)($o['order_status'] ?? '')))) ?>"
                     data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                     class="sales-order-item px-3 py-2.5 flex items-center gap-2.5 text-xs <?= $isRental ? 'bg-[#F4FBF9]/30' : '' ?>">
                    <input type="checkbox" value="<?= htmlspecialchars($rowKey) ?>"
                           class="order-checkbox w-4 h-4 rounded border-slate-300 text-peacockBlue focus:ring-peacockBlue shrink-0">

                    <div class="min-w-0 flex-1" onclick='openOrderModal(<?= $jsonData ?>)'>
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="font-bold text-peacockBlue truncate"><?= htmlspecialchars($o['order_number']) ?></span>
                            <span class="px-1.5 py-0.2 rounded text-[9px] font-bold uppercase shrink-0 <?= $isRental ? 'bg-teal-50 text-peacockGreen border border-teal-200' : 'bg-sky-50 text-peacockBlue border border-sky-200' ?>">
                                <?= $isRental ? 'Rent' : 'Sale' ?>
                            </span>
                            <span class="w-1.5 h-1.5 rounded-full <?= $payDot ?> shrink-0" title="<?= htmlspecialchars(strtoupper($payStat)) ?>"></span>
                        </div>

                        <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                            <span class="font-semibold text-slate-700 truncate"><?= htmlspecialchars($o['full_name']) ?></span>
                            <span>•</span>
                            <strong class="<?= $isRental ? 'text-peacockGreen' : 'text-peacockBlue' ?> shrink-0">₹<?= number_format((float)$o['total_amount'], 0) ?></strong>
                            <span>•</span>
                            <span class="truncate"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($o['order_status'] ?? 'pending')))) ?></span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button" onclick='openOrderModal(<?= $jsonData ?>)'
                            title="Edit / View Order"
                            class="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                            </svg>
                        </button>

                        <button type="button" onclick="openSingleDeleteConfirmModal('<?= $o['order_kind'] ?>', <?= (int)$o['id'] ?>, '<?= htmlspecialchars(addslashes($o['order_number'])) ?>')"
                            title="Delete Order"
                            class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- TABLET & DESKTOP TABLE VIEW (md+) -->
        <div id="salesDesktopWrap" class="hidden md:block overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-6 pr-2 w-10">
                            <input type="checkbox" id="selectAllCheckbox"
                                   class="w-4 h-4 rounded border-slate-300 text-peacockBlue focus:ring-peacockBlue cursor-pointer"
                                   title="Select All on This Page">
                        </th>
                        <th class="py-3 px-3">Order ID</th>
                        <th class="py-3 px-3">Customer</th>
                        <th class="py-3 px-3">Payment</th>
                        <th class="py-3 px-3">Amount</th>
                        <th class="py-3 px-3">Status</th>
                        <th class="py-3 px-3">Unit Availability</th>
                        <th class="py-3 pl-3 pr-6 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="salesDesktopBody" class="divide-y divide-slate-100">
                    <?php foreach ($orders as $idx => $o):
                        $isRental   = ($o['order_kind'] === 'rental');
                        $rowKey     = $o['order_kind'] . ':' . (int)$o['id'];
                        $jsonData   = htmlspecialchars(json_encode($o, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                        $payStat    = strtolower(trim((string)($o['payment_status'] ?? 'pending')));
                        $searchHaystack = strtolower(
                            ($o['order_number'] ?? '') . ' ' .
                            ($o['full_name'] ?? '') . ' ' .
                            ($o['phone'] ?? '') . ' ' .
                            ($o['items_summary'] ?? '') . ' ' .
                            ($o['txn_ref'] ?? '')
                        );
                    ?>
                        <tr data-idx="<?= $idx ?>"
                            data-kind="<?= htmlspecialchars($o['order_kind']) ?>"
                            data-pay-method="<?= htmlspecialchars(strtoupper(trim((string)($o['payment_method'] ?? '')))) ?>"
                            data-pay-status="<?= htmlspecialchars($payStat) ?>"
                            data-order-status="<?= htmlspecialchars(strtolower(trim((string)($o['order_status'] ?? '')))) ?>"
                            data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>"
                            class="sales-order-row hover:bg-slate-50/80 transition <?= $isRental ? 'bg-[#F4FBF9]/25' : '' ?>">
                            <td class="py-3 pl-6 pr-2 align-middle">
                                <input type="checkbox" value="<?= htmlspecialchars($rowKey) ?>"
                                       class="order-checkbox w-4 h-4 rounded border-slate-300 text-peacockBlue focus:ring-peacockBlue cursor-pointer">
                            </td>

                            <td class="py-3 px-3 align-middle">
                                <button type="button" onclick='openOrderModal(<?= $jsonData ?>)'
                                        class="font-bold text-peacockBlue hover:text-peacockGreen hover:underline text-[13px] text-left block cursor-pointer">
                                    <?= htmlspecialchars($o['order_number']) ?>
                                </button>
                                <div class="flex items-center gap-1.5 mt-1">
                                    <?= renderOrderKindBadge($o['order_kind']) ?>
                                    <span class="text-slate-400 text-[10px]">
                                        <?= date('d M Y, h:i A', strtotime($o['created_at'])) ?>
                                    </span>
                                </div>
                            </td>

                            <td class="py-3 px-3 text-xs align-middle">
                                <div class="font-semibold text-slate-800"><?= htmlspecialchars($o['full_name']) ?></div>
                                <div class="text-slate-500 mt-0.5"><?= htmlspecialchars($o['phone']) ?></div>
                            </td>

                            <td class="py-3 px-3 text-xs align-middle">
                                <?= renderPaymentMethodBadge($o['payment_method'] ?? '') ?>
                            </td>

                            <td class="py-3 px-3 font-bold text-xs text-slate-900 align-middle whitespace-nowrap">
                                <div>₹<?= number_format((float)$o['total_amount'], 2) ?></div>
                                <?php if ($isRental): ?>
                                    <div class="text-[10px] font-normal text-slate-500 mt-0.5">
                                        Rent ₹<?= number_format((float)$o['rental_charge'], 0) ?> + Dep ₹<?= number_format((float)$o['security_deposit'], 0) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td class="py-3 px-3 align-middle">
                                <div class="flex flex-col items-start gap-1">
                                    <?= renderOrderStatusBadge($o['order_status'] ?? 'pending') ?>
                                    <?= renderPaymentStatusBadge($o['payment_status'] ?? 'pending') ?>
                                </div>
                            </td>

                            <td class="py-3 px-3 align-middle">
                                <?php if ($isRental): ?>
                                    <?= renderAvailabilityBadge($o['unit_availability_status'] ?? 'pending', $o['next_available_date'] ?? null, (int)($o['booking_buffer_days'] ?? 2)) ?>
                                <?php else: ?>
                                    <span class="text-[11px] text-slate-400 italic">N/A (Sold)</span>
                                <?php endif; ?>
                            </td>

                            <td class="py-3 pl-3 pr-6 text-right align-middle whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button type="button" onclick='openOrderModal(<?= $jsonData ?>)'
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition cursor-pointer"
                                            title="View Details & Edit Status">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                        </svg>
                                    </button>
                                    <button type="button" onclick="openSingleDeleteConfirmModal('<?= $o['order_kind'] ?>', <?= (int)$o['id'] ?>, '<?= htmlspecialchars(addslashes($o['order_number'])) ?>')"
                                            class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition cursor-pointer"
                                            title="Delete Order">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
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
        <div id="salesEmptyState" class="<?= empty($orders) ? '' : 'hidden' ?> py-10 px-4 text-center text-slate-400 text-xs">
            <i class="bi bi-bag-x text-2xl text-slate-300 block mb-1.5"></i>
            No orders found matching your criteria.
        </div>

        <!-- LIVE PAGINATION BAR -->
        <div id="salesPaginationBar" class="hidden px-4 sm:px-6 py-3 bg-slate-50/70 border-t border-slate-100 flex-wrap items-center justify-between gap-3 text-xs">
            <span id="salesPaginationInfo" class="text-slate-500 font-medium"></span>
            <div id="salesPaginationButtons" class="flex flex-wrap items-center gap-1"></div>
        </div>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteOrderConfirmModal" class="hidden fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 id="delConfirmHeading" class="text-base font-bold text-slate-800">Delete Order?</h3>
        <p id="delConfirmBody" class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to permanently delete this order? This action cannot be undone.
        </p>
        <div class="mt-5 flex items-center justify-center gap-3 text-xs">
            <button type="button" onclick="closeDeleteConfirmModal()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition cursor-pointer">
                Cancel
            </button>
            <button type="button" id="delConfirmProceedBtn"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition cursor-pointer">
                Yes, Delete
            </button>
        </div>
    </div>
</div>

<!-- MOBILE AUTO-FILTER DRAWER / POPUP (< lg ONLY) -->
<div id="mobileSalesFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div class="px-5 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockBlue" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 class="text-sm font-bold text-peacockBlue">Filter Orders (Auto-Applied)</h3>
            </div>
            <button type="button" onclick="closeMobileSalesFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Payment Mode</label>
                    <select id="mobilePayMethodSelect" onchange="syncAndFilterOrders('payMethod', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                        <option value="">All Modes</option>
                        <option value="RAZORPAY">Razorpay</option>
                        <option value="UPI">UPI / QR</option>
                        <option value="COD">Cash on Delivery</option>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Payment Status</label>
                    <select id="mobilePayStatusSelect" onchange="syncAndFilterOrders('payStatus', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                        <option value="">All Status</option>
                        <option value="paid">Paid</option>
                        <option value="pending">Pending</option>
                        <option value="failed">Failed</option>
                        <option value="partially_refunded">Partially Refunded</option>
                        <option value="refunded">Refunded</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Order Status</label>
                    <select id="mobileStatusSelect" onchange="syncAndFilterOrders('orderStatus', this.value)"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                        <option value="">All Order Status</option>
                        <?php foreach (['pending_payment', 'confirmed', 'processing', 'dispatched', 'active', 'shipped', 'delivered', 'returned_pending_inspection', 'completed', 'cancelled'] as $st): ?>
                            <option value="<?= $st ?>"><?= ucwords(str_replace('_', ' ', $st)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                    <select id="mobileLimitSelect" onchange="syncAndFilterOrders('perPage', parseInt(this.value, 10))"
                        class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockBlue">
                        <?php foreach ([10, 15, 25, 50, 100] as $lim): ?>
                            <option value="<?= $lim ?>">Show <?= $lim ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center gap-2.5">
                <button type="button" onclick="resetAllOrderFilters(); closeMobileSalesFilterModal();"
                    class="flex-1 text-center py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                    Reset All
                </button>
                <button type="button" onclick="closeMobileSalesFilterModal()"
                    class="flex-1 py-2.5 rounded-xl bg-peacockBlue text-white font-semibold shadow-xs transition">
                    Done
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ORDER DETAILS & EDIT STATUS POPUP MODAL -->
<div id="orderDetailModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-3 sm:p-4">
    <div class="bg-white w-full max-w-2xl rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between px-4 sm:px-6 py-3.5 bg-[#F8FAFC] border-b border-slate-200 shrink-0">
            <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                    <h3 id="modalOrderNumber" class="text-sm sm:text-base font-bold text-peacockBlue">ORDER #</h3>
                    <span id="modalOrderBadge" class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase"></span>
                </div>
                <p id="modalOrderMeta" class="text-[11px] text-slate-500 mt-0.5 truncate"></p>
            </div>
            <button type="button" onclick="closeOrderModal()" aria-label="Close popup"
                    class="w-8 h-8 rounded-lg flex items-center justify-center text-slate-500 hover:text-slate-900 hover:bg-slate-200/70 transition cursor-pointer shrink-0">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        </div>

        <form method="POST" action="sales.php" class="p-4 sm:p-6 space-y-4 overflow-y-auto text-xs">
            <input type="hidden" name="save_modal_order" value="1">
            <input type="hidden" name="modal_kind" id="modalKindInput">
            <input type="hidden" name="modal_id" id="modalIdInput">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3.5 rounded-xl bg-slate-50 border border-slate-200/80">
                <div>
                    <span class="text-[10px] uppercase tracking-wider text-slate-400 font-bold block mb-1">Customer Details</span>
                    <div id="modalCustName" class="font-bold text-slate-800 text-sm"></div>
                    <div id="modalCustPhone" class="text-slate-600 mt-0.5"></div>
                </div>
                <div>
                    <span class="text-[10px] uppercase tracking-wider text-slate-400 font-bold block mb-1">Delivery Address</span>
                    <div id="modalAddress" class="text-slate-700 leading-relaxed"></div>
                </div>
            </div>

            <div class="p-3.5 rounded-xl border border-slate-200/90 space-y-2">
                <span class="text-[10px] uppercase tracking-wider text-slate-400 font-bold block">Jewellery Items & Schedule</span>
                <div id="modalItems" class="font-semibold text-slate-800 text-xs sm:text-sm"></div>

                <div id="modalRentalDatesBox" class="hidden pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="text-slate-500">Rental Period:</span>
                        <span id="modalRentalDates" class="font-bold text-peacockGreen ml-1"></span>
                    </div>
                    <div id="modalNextFree" class="text-[11px] font-semibold text-rose-600"></div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 p-3.5 rounded-xl bg-amber-50/50 border border-amber-200/80">
                <div>
                    <span class="text-[10px] uppercase text-slate-500 font-semibold block">Total Payable</span>
                    <span id="modalTotalAmount" class="text-sm sm:text-base font-bold text-slate-900"></span>
                </div>
                <div id="modalRentBreakBox">
                    <span class="text-[10px] uppercase text-slate-500 font-semibold block">Rent / Security Deposit</span>
                    <span id="modalRentBreak" class="font-semibold text-slate-700"></span>
                </div>
                <div class="col-span-2 sm:col-span-1">
                    <span class="text-[10px] uppercase text-slate-500 font-semibold block">Transaction / Ref ID</span>
                    <span id="modalTxnRef" class="font-mono text-[11px] text-slate-700 break-all"></span>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5 sm:gap-3 pt-1">
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Order Status</label>
                    <select name="modal_order_status" id="modalOrderStatusSelect"
                            class="w-full px-2.5 sm:px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold focus:outline-none focus:border-peacockBlue">
                    </select>
                </div>

                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Payment Status</label>
                    <select name="modal_payment_status" id="modalPaymentStatusSelect"
                            class="w-full px-2.5 sm:px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold focus:outline-none focus:border-peacockBlue">
                    </select>
                </div>

                <div class="col-span-2 sm:col-span-1">
                    <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Payment Method</label>
                    <select name="modal_payment_method" id="modalPaymentMethodSelect"
                            class="w-full px-2.5 sm:px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold focus:outline-none focus:border-peacockBlue">
                        <option value="RAZORPAY">RAZORPAY</option>
                        <option value="UPI">UPI / QR</option>
                        <option value="COD">COD</option>
                        <option value="ONLINE">ONLINE</option>
                    </select>
                </div>
            </div>

            <div id="modalBufferControlBox" class="hidden p-3.5 rounded-xl bg-teal-50/70 border border-teal-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <span class="font-bold text-peacockGreen block">
                        <i class="bi bi-shield-check"></i> Sanitization Buffer Days (This Booking Only)
                    </span>
                    <span class="text-[11px] text-slate-600">
                        Default product buffer is <b id="modalDefaultBufText">2</b> day(s). Reduce to <b>0</b> or <b>1</b> if returned early to unlock dates on the website calendar.
                    </span>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <input type="number" name="modal_buffer_days" id="modalBufferDaysInput" min="0" max="15" value="2"
                           class="w-20 px-3 py-1.5 rounded-xl border border-teal-300 bg-white font-bold text-center text-sm text-peacockGreen focus:outline-none focus:border-peacockGreen">
                    <span class="text-slate-600 font-semibold">Days</span>
                </div>
            </div>

            <div class="pt-3.5 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2.5">
                <button type="button" id="modalDeleteBtn"
                        class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-rose-50 hover:bg-rose-600 text-rose-700 hover:text-white border border-rose-200 text-xs font-semibold transition cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                    <span>Delete</span>
                </button>

                <div class="flex items-center gap-2 ml-auto">
                    <button type="button" onclick="closeOrderModal()"
                            class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold cursor-pointer">
                        Cancel
                    </button>
                    <button type="submit"
                            class="px-5 py-2 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-bold shadow-xs transition cursor-pointer">
                        Save Changes
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
const salesFilterState = {
    tab: <?= json_encode($activeType) ?>,
    q: <?= json_encode($search) ?>,
    payMethod: <?= json_encode($filterMethod) ?>,
    payStatus: <?= json_encode($filterPay) ?>,
    orderStatus: <?= json_encode($filterStatus) ?>,
    perPage: <?= (int)$perPage ?>,
    page: <?= (int)$page ?>
};

function syncAndFilterOrders(key, val) {
    salesFilterState[key] = val;
    if (key !== 'page') salesFilterState.page = 1;

    const dSearch = document.getElementById('desktopSearchInput');
    const mSearch = document.getElementById('mobileSalesSearchInput');
    const mClear  = document.getElementById('mobileSearchClearBtn');
    if (dSearch && dSearch.value !== salesFilterState.q) dSearch.value = salesFilterState.q;
    if (mSearch && mSearch.value !== salesFilterState.q) mSearch.value = salesFilterState.q;
    if (mClear) mClear.classList.toggle('hidden', !salesFilterState.q);

    const dMeth = document.getElementById('desktopPayMethodSelect');
    const mMeth = document.getElementById('mobilePayMethodSelect');
    if (dMeth) dMeth.value = salesFilterState.payMethod;
    if (mMeth) mMeth.value = salesFilterState.payMethod;

    const dPay = document.getElementById('desktopPayStatusSelect');
    const mPay = document.getElementById('mobilePayStatusSelect');
    if (dPay) dPay.value = salesFilterState.payStatus;
    if (mPay) mPay.value = salesFilterState.payStatus;

    const dStat = document.getElementById('desktopStatusSelect');
    const mStat = document.getElementById('mobileStatusSelect');
    if (dStat) dStat.value = salesFilterState.orderStatus;
    if (mStat) mStat.value = salesFilterState.orderStatus;

    const dLim = document.getElementById('desktopLimitSelect');
    const mLim = document.getElementById('mobileLimitSelect');
    if (dLim) dLim.value = String(salesFilterState.perPage);
    if (mLim) mLim.value = String(salesFilterState.perPage);

    applyOrderFiltersAndPagination();
}

function resetAllOrderFilters() {
    salesFilterState.q = '';
    salesFilterState.payMethod = '';
    salesFilterState.payStatus = '';
    salesFilterState.orderStatus = '';
    salesFilterState.page = 1;
    syncAndFilterOrders('page', 1);
}

function switchOrderTab(tab) {
    salesFilterState.tab = tab;
    salesFilterState.page = 1;

    const tabs = [
        { id: 'salesTabAll',    key: 'all',    activeText: 'text-slate-800',    hoverText: 'hover:text-slate-900' },
        { id: 'salesTabRental', key: 'rental', activeText: 'text-peacockGreen', hoverText: 'hover:text-peacockGreen' },
        { id: 'salesTabSale',   key: 'sale',   activeText: 'text-peacockBlue',  hoverText: 'hover:text-peacockBlue' }
    ];
    tabs.forEach(t => {
        const el = document.getElementById(t.id);
        if (!el) return;
        const isAct = (t.key === tab);
        el.className = `flex items-center justify-center gap-1.5 py-2 px-2 sm:px-3 rounded-xl text-xs font-bold transition-all cursor-pointer ${
            isAct ? `bg-white ${t.activeText} shadow-sm` : `text-slate-600 ${t.hoverText}`
        }`;
    });

    const header = document.getElementById('salesCardHeader');
    const dot    = document.getElementById('salesCardDot');
    const title  = document.getElementById('salesCardTitle');
    if (header && dot && title) {
        if (tab === 'rental') {
            header.className = 'px-4 sm:px-6 py-3 bg-[#F4FBF9] border-teal-100 border-b flex items-center justify-between gap-2 transition-colors';
            dot.className    = 'w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0';
            title.className  = 'text-sm sm:text-base font-bold text-peacockGreen truncate';
            title.textContent = 'Rental Bookings';
        } else if (tab === 'sale') {
            header.className = 'px-4 sm:px-6 py-3 bg-[#F2F8FB] border-sky-100 border-b flex items-center justify-between gap-2 transition-colors';
            dot.className    = 'w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0';
            title.className  = 'text-sm sm:text-base font-bold text-peacockBlue truncate';
            title.textContent = 'Selling Orders';
        } else {
            header.className = 'px-4 sm:px-6 py-3 bg-slate-50/90 border-slate-200/80 border-b flex items-center justify-between gap-2 transition-colors';
            dot.className    = 'w-2.5 h-2.5 rounded-full bg-slate-700 shrink-0';
            title.className  = 'text-sm sm:text-base font-bold text-slate-800 truncate';
            title.textContent = 'All Rental & Selling Orders';
        }
    }

    applyOrderFiltersAndPagination();
}

function goToOrderPage(targetPage) {
    salesFilterState.page = Math.max(1, targetPage);
    applyOrderFiltersAndPagination();
}

function applyOrderFiltersAndPagination() {
    const qLower  = (salesFilterState.q || '').trim().toLowerCase();
    const meth    = (salesFilterState.payMethod || '').toUpperCase();
    const payStat = (salesFilterState.payStatus || '').toLowerCase();
    const ordStat = (salesFilterState.orderStatus || '').toLowerCase();
    const tab     = salesFilterState.tab;

    const desktopRows = Array.from(document.querySelectorAll('.sales-order-row'));
    const mobileItems = Array.from(document.querySelectorAll('.sales-order-item'));

    const matchingIndices = [];
    desktopRows.forEach(row => {
        const idx = row.dataset.idx;
        const kindOk   = (tab === 'all' || row.dataset.kind === tab);
        const methOk   = (!meth || (row.dataset.payMethod || '') === meth);
        const payOk    = (!payStat || (row.dataset.payStatus || '') === payStat);
        const statusOk = (!ordStat || (row.dataset.orderStatus || '') === ordStat);
        const searchOk = (!qLower || (row.dataset.search || '').includes(qLower));

        if (kindOk && methOk && payOk && statusOk && searchOk) {
            matchingIndices.push(idx);
        }
    });

    const totalMatched = matchingIndices.length;
    const perPage      = salesFilterState.perPage;
    const totalPages   = Math.max(1, Math.ceil(totalMatched / perPage));
    if (salesFilterState.page > totalPages) {
        salesFilterState.page = totalPages;
    }

    const startIdx = (salesFilterState.page - 1) * perPage;
    const endIdx   = startIdx + perPage;
    const pageSet  = new Set(matchingIndices.slice(startIdx, endIdx));

    desktopRows.forEach(row => {
        const show = pageSet.has(row.dataset.idx);
        row.classList.toggle('hidden', !show);
        if (!show) {
            const cb = row.querySelector('.order-checkbox');
            if (cb) cb.checked = false;
        }
    });

    mobileItems.forEach(item => {
        const show = pageSet.has(item.dataset.idx);
        item.classList.toggle('hidden', !show);
        if (!show) {
            const cb = item.querySelector('.order-checkbox');
            if (cb) cb.checked = false;
        }
    });

    const cntEl = document.getElementById('salesVisibleCount');
    const empty = document.getElementById('salesEmptyState');
    if (cntEl) cntEl.textContent = `(${totalMatched} orders)`;
    if (empty) empty.classList.toggle('hidden', totalMatched > 0);

    let activeFilterCount = 0;
    if (meth) activeFilterCount++;
    if (payStat) activeFilterCount++;
    if (ordStat) activeFilterCount++;

    const badgeEl = document.getElementById('mobileFilterBadgeCount');
    if (badgeEl) {
        badgeEl.textContent = String(activeFilterCount);
        badgeEl.classList.toggle('hidden', activeFilterCount === 0);
        badgeEl.classList.toggle('flex', activeFilterCount > 0);
    }

    const hasAnyFilter = Boolean(qLower || meth || payStat || ordStat);
    const resetBtn = document.getElementById('resetFiltersBtn');
    if (resetBtn) {
        resetBtn.classList.toggle('hidden', !hasAnyFilter);
        resetBtn.classList.toggle('inline-flex', hasAnyFilter);
    }

    renderLivePagination(totalMatched, totalPages, startIdx, endIdx);
    updateBulkDeleteState();

    try {
        const url = new URL(window.location.href);
        if (tab === 'all') url.searchParams.delete('type'); else url.searchParams.set('type', tab);
        if (!salesFilterState.q) url.searchParams.delete('q'); else url.searchParams.set('q', salesFilterState.q);
        if (!meth) url.searchParams.delete('pay_method'); else url.searchParams.set('pay_method', meth);
        if (!payStat) url.searchParams.delete('pay_status'); else url.searchParams.set('pay_status', payStat);
        if (!ordStat) url.searchParams.delete('status'); else url.searchParams.set('status', ordStat);
        if (perPage === 15) url.searchParams.delete('limit'); else url.searchParams.set('limit', String(perPage));
        if (salesFilterState.page === 1) url.searchParams.delete('page'); else url.searchParams.set('page', String(salesFilterState.page));
        window.history.replaceState({}, '', url.toString());
    } catch (e) {}
}

function renderLivePagination(totalMatched, totalPages, startIdx, endIdx) {
    const bar  = document.getElementById('salesPaginationBar');
    const info = document.getElementById('salesPaginationInfo');
    const btns = document.getElementById('salesPaginationButtons');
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
    const curPage     = salesFilterState.page;

    info.innerHTML = `Showing <b>${showingFrom}–${showingTo}</b> of <b>${totalMatched}</b> orders (Page <b>${curPage}</b> of <b>${totalPages}</b>)`;

    if (totalPages <= 1) {
        btns.innerHTML = '';
        return;
    }

    let html = '';
    if (curPage > 1) {
        html += `<button type="button" onclick="goToOrderPage(${curPage - 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">&laquo; Prev</button>`;
    }

    const startPg = Math.max(1, curPage - 2);
    const endPg   = Math.min(totalPages, curPage + 2);
    for (let p = startPg; p <= endPg; p++) {
        const activeCls = (p === curPage)
            ? 'bg-peacockBlue text-white border-peacockBlue'
            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';
        html += `<button type="button" onclick="goToOrderPage(${p})" class="min-w-[28px] text-center px-2.5 py-1.5 rounded-lg font-semibold border cursor-pointer ${activeCls}">${p}</button>`;
    }

    if (curPage < totalPages) {
        html += `<button type="button" onclick="goToOrderPage(${curPage + 1})" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-600 cursor-pointer">Next &raquo;</button>`;
    }

    btns.innerHTML = html;
}

function openSingleDeleteConfirmModal(kind, id, orderNum) {
    const modal = document.getElementById('deleteOrderConfirmModal');
    const heading = document.getElementById('delConfirmHeading');
    const body = document.getElementById('delConfirmBody');
    const proceedBtn = document.getElementById('delConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = 'Delete Order?';
    body.innerHTML = `Are you sure you want to permanently delete <strong class="text-slate-800">${orderNum}</strong>? This action cannot be undone.`;

    proceedBtn.onclick = function () {
        document.getElementById('singleDelKind').value = kind;
        document.getElementById('singleDelId').value   = id;
        document.getElementById('singleDeleteForm').submit();
    };

    modal.classList.remove('hidden');
}

function openBulkDeleteConfirmModal() {
    const checked = getVisibleCheckedBoxes();
    if (checked.length === 0) return;

    const modal = document.getElementById('deleteOrderConfirmModal');
    const heading = document.getElementById('delConfirmHeading');
    const body = document.getElementById('delConfirmBody');
    const proceedBtn = document.getElementById('delConfirmProceedBtn');
    if (!modal || !proceedBtn) return;

    heading.textContent = `Delete ${checked.length} Selected Order(s)?`;
    body.innerHTML = `Are you sure you want to permanently delete <strong class="text-slate-800">${checked.length} selected order(s)</strong>? This action cannot be undone.`;

    proceedBtn.onclick = function () {
        const container = document.getElementById('bulkDeleteInputs');
        container.innerHTML = '';
        checked.forEach(cb => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = 'selected_orders[]';
            input.value = cb.value;
            container.appendChild(input);
        });
        document.getElementById('bulkDeleteForm').submit();
    };

    modal.classList.remove('hidden');
}

function closeDeleteConfirmModal() {
    document.getElementById('deleteOrderConfirmModal')?.classList.add('hidden');
}

document.getElementById('deleteOrderConfirmModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeDeleteConfirmModal();
});

function toggleMobileSalesSearch() {
    const bar = document.getElementById('mobileSalesSearchBar');
    const inp = document.getElementById('mobileSalesSearchInput');
    if (!bar) return;
    const isHidden = bar.classList.contains('hidden');
    bar.classList.toggle('hidden', !isHidden);
    if (isHidden && inp) setTimeout(() => inp.focus(), 40);
}

function openMobileSalesFilterModal() {
    document.getElementById('mobileSalesFilterModal')?.classList.remove('hidden');
}

function closeMobileSalesFilterModal() {
    document.getElementById('mobileSalesFilterModal')?.classList.add('hidden');
}

document.getElementById('mobileSalesFilterModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMobileSalesFilterModal();
});

function showAdminToast(message, type = 'success') {
    const container = document.getElementById('adminToastContainer');
    if (!container || !message) return;

    const isError = (type === 'error');
    const toast = document.createElement('div');
    toast.className = `pointer-events-auto animate-toast-in flex items-start gap-3 p-4 rounded-xl shadow-xl border text-xs sm:text-sm font-medium ${
        isError ? 'bg-rose-600 text-white border-rose-700' : 'bg-emerald-700 text-white border-emerald-800'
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

const selectAllCb   = document.getElementById('selectAllCheckbox');
const rowCheckboxes = document.querySelectorAll('.order-checkbox');
const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
const selectedCount = document.getElementById('selectedCount');

function getVisibleCheckedBoxes() {
    const seen = new Set();
    return Array.from(document.querySelectorAll('.order-checkbox:checked')).filter(cb => {
        const parent = cb.closest('.sales-order-row, .sales-order-item');
        if (!parent || parent.classList.contains('hidden')) return false;
        if (seen.has(cb.value)) return false;
        seen.add(cb.value);
        return true;
    });
}

function updateBulkDeleteState() {
    const checked = getVisibleCheckedBoxes();
    const count   = checked.length;
    if (selectedCount) selectedCount.textContent = count;

    if (bulkDeleteBtn) {
        if (count > 0) {
            bulkDeleteBtn.classList.remove('hidden');
            bulkDeleteBtn.classList.add('inline-flex');
        } else {
            bulkDeleteBtn.classList.add('hidden');
            bulkDeleteBtn.classList.remove('inline-flex');
        }
    }

    const visibleDesktopCbs = Array.from(document.querySelectorAll('.sales-order-row:not(.hidden) .order-checkbox'));
    if (selectAllCb) {
        selectAllCb.checked = visibleDesktopCbs.length > 0 && visibleDesktopCbs.every(cb => cb.checked);
    }
}

if (selectAllCb) {
    selectAllCb.addEventListener('change', function () {
        document.querySelectorAll('.sales-order-row:not(.hidden) .order-checkbox').forEach(cb => {
            cb.checked = selectAllCb.checked;
        });
        updateBulkDeleteState();
    });
}

rowCheckboxes.forEach(cb => {
    cb.addEventListener('change', updateBulkDeleteState);
});

function formatStatusLabel(str) {
    return (str || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

function openOrderModal(order) {
    const isRental = (order.order_kind === 'rental');

    document.getElementById('modalKindInput').value = order.order_kind;
    document.getElementById('modalIdInput').value   = order.id;

    document.getElementById('modalOrderNumber').textContent = order.order_number || ('#' + order.id);

    const badge = document.getElementById('modalOrderBadge');
    if (isRental) {
        badge.textContent = 'Rental';
        badge.className   = 'px-2.5 py-0.5 rounded-full bg-teal-50 text-peacockGreen border border-teal-200 text-[10px] font-bold uppercase';
    } else {
        badge.textContent = 'Selling';
        badge.className   = 'px-2.5 py-0.5 rounded-full bg-sky-50 text-peacockBlue border border-sky-200 text-[10px] font-bold uppercase';
    }

    document.getElementById('modalOrderMeta').textContent =
        `Source: ${(order.booking_source || 'website').toUpperCase()} • Created: ${order.created_at || '-'}`;

    document.getElementById('modalCustName').textContent  = order.full_name || 'Guest Customer';
    document.getElementById('modalCustPhone').textContent = order.phone || '-';
    document.getElementById('modalAddress').textContent   = order.delivery_address ? order.delivery_address : 'No delivery address provided';
    document.getElementById('modalItems').textContent     = order.items_summary || '-';

    const rentalDatesBox  = document.getElementById('modalRentalDatesBox');
    const rentBreakBox    = document.getElementById('modalRentBreakBox');
    const bufferControlEl = document.getElementById('modalBufferControlBox');

    if (isRental && order.start_date) {
        rentalDatesBox.classList.remove('hidden');
        bufferControlEl.classList.remove('hidden');
        document.getElementById('modalRentalDates').textContent = `${order.start_date} → ${order.end_date}`;
        document.getElementById('modalNextFree').textContent    =
            order.unit_availability_status === 'rented' && order.next_available_date
                ? `Unit In Use (Free from ${order.next_available_date})`
                : `Unit Status: ${(order.unit_availability_status || 'pending').toUpperCase()}`;

        const curBuf = (order.booking_buffer_days !== undefined && order.booking_buffer_days !== null)
            ? parseInt(order.booking_buffer_days, 10)
            : 2;
        const defBuf = (order.default_buffer_days !== undefined && order.default_buffer_days !== null)
            ? parseInt(order.default_buffer_days, 10)
            : 2;
        document.getElementById('modalBufferDaysInput').value = isNaN(curBuf) ? 2 : curBuf;
        document.getElementById('modalDefaultBufText').textContent = isNaN(defBuf) ? 2 : defBuf;
    } else {
        rentalDatesBox.classList.add('hidden');
        bufferControlEl.classList.add('hidden');
    }

    const totalAmt = parseFloat(order.total_amount || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    document.getElementById('modalTotalAmount').textContent = '₹' + totalAmt;

    if (isRental) {
        rentBreakBox.classList.remove('hidden');
        const rentAmt = parseFloat(order.rental_charge || 0).toLocaleString('en-IN');
        const depAmt  = parseFloat(order.security_deposit || 0).toLocaleString('en-IN');
        document.getElementById('modalRentBreak').textContent = `Rent ₹${rentAmt} + Deposit ₹${depAmt}`;
    } else {
        rentBreakBox.classList.add('hidden');
    }

    document.getElementById('modalTxnRef').textContent = order.txn_ref ? order.txn_ref : 'N/A';

    const statusSelect = document.getElementById('modalOrderStatusSelect');
    const statusOptions = isRental
        ? ['pending_payment', 'confirmed', 'dispatched', 'active', 'returned_pending_inspection', 'completed', 'cancelled']
        : ['pending_payment', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];

    statusSelect.innerHTML = '';
    statusOptions.forEach(st => {
        const opt = document.createElement('option');
        opt.value = st;
        opt.textContent = formatStatusLabel(st);
        if ((order.order_status || '').toLowerCase() === st) opt.selected = true;
        statusSelect.appendChild(opt);
    });

    const paySelect = document.getElementById('modalPaymentStatusSelect');
    const payOptions = isRental
        ? ['pending', 'paid', 'failed', 'partially_refunded', 'refunded']
        : ['pending', 'paid', 'failed', 'refunded'];

    paySelect.innerHTML = '';
    payOptions.forEach(ps => {
        const opt = document.createElement('option');
        opt.value = ps;
        opt.textContent = formatStatusLabel(ps);
        if ((order.payment_status || 'pending').toLowerCase() === ps) opt.selected = true;
        paySelect.appendChild(opt);
    });

    const methSelect = document.getElementById('modalPaymentMethodSelect');
    const curMeth = (order.payment_method || 'ONLINE').toUpperCase();
    if (![...methSelect.options].some(o => o.value === curMeth)) {
        const extra = document.createElement('option');
        extra.value = curMeth;
        extra.textContent = curMeth;
        methSelect.appendChild(extra);
    }
    methSelect.value = curMeth;

    document.getElementById('modalDeleteBtn').onclick = function () {
        openSingleDeleteConfirmModal(order.order_kind, order.id, order.order_number);
    };

    const modal = document.getElementById('orderDetailModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}

function closeOrderModal() {
    const modal = document.getElementById('orderDetailModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

document.getElementById('orderDetailModal').addEventListener('click', function (e) {
    if (e.target === this) closeOrderModal();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeDeleteConfirmModal();
        closeOrderModal();
        closeMobileSalesFilterModal();
    }
});

document.addEventListener('DOMContentLoaded', function () {
    switchOrderTab(salesFilterState.tab);
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>