<?php
// C:\xampp\htdocs\sh-ornate-admin\products.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Ensure upload directories exist
$uploadDir = __DIR__ . '/uploads/products/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// 0. AUTO-ENSURE REQUIRED COLUMNS & TABLES EXIST
try {
    $prodCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('jewellery_type_id', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `jewellery_type_id` INT(11) NULL DEFAULT NULL AFTER `occasion_id`");
    }
    if (!in_array('style', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `style` VARCHAR(100) NULL DEFAULT NULL AFTER `jewellery_type_id`");
    }
    if (!in_array('colour', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `colour` VARCHAR(100) NULL DEFAULT NULL AFTER `style`");
    }
    if (!in_array('weight_val', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `weight_val` DECIMAL(10,3) NULL DEFAULT NULL AFTER `colour`");
    }
    if (!in_array('weight_unit', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `weight_unit` ENUM('gm','kg') NOT NULL DEFAULT 'gm' AFTER `weight_val`");
    }
    if (!in_array('weight_g', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `weight_g` DECIMAL(12,3) NULL DEFAULT NULL AFTER `weight_unit`");
    }
    if (!in_array('use_custom_gst', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `use_custom_gst` TINYINT(1) NOT NULL DEFAULT 0 AFTER `weight_g`");
    }
    if (!in_array('custom_gst_percent', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `custom_gst_percent` DECIMAL(5,2) NULL DEFAULT NULL AFTER `use_custom_gst`");
    }
} catch (Throwable $e) {
}

// Ensure `image_url` column exists on `products`
$colCheck = $pdo->query("SHOW COLUMNS FROM `products` LIKE 'image_url'")->fetch();
if (!$colCheck) {
    $pdo->exec("ALTER TABLE `products` ADD COLUMN `image_url` VARCHAR(255) NULL DEFAULT NULL");
    $oldImgCol = $pdo->query("SHOW COLUMNS FROM `products` LIKE 'image'")->fetch();
    if ($oldImgCol) {
        $pdo->exec("UPDATE `products` SET `image_url` = `image` WHERE `image_url` IS NULL");
    }
}

// Ensure `product_images` gallery table exists (used right after INSERT on line 542)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `product_images` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `product_id` INT(11) NOT NULL,
        `image_url` VARCHAR(255) NOT NULL,
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        KEY `idx_product_id` (`product_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
// ============================================================
// FETCH STYLE & COLOUR DYNAMICALLY FROM `categories`
// ============================================================
$styleOptions  = [];
$colourOptions = [];

try {
    $styleRows = $pdo->query("
        SELECT name
        FROM categories
        WHERE type = 'style'
        ORDER BY sort_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    $styleOptions = array_values(array_filter(array_map('trim', $styleRows), 'strlen'));

    $colourRows = $pdo->query("
        SELECT name, color_code
        FROM categories
        WHERE type = 'colour'
        ORDER BY sort_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($colourRows as $cRow) {
        $hex = strtoupper(trim((string)($cRow['color_code'] ?? '')));

        if ($hex === 'MULTI') {
            $hexStyle = 'conic-gradient(from 0deg, #F4B41A, #DC2626, #0E8A3E, #F472B6, #F4B41A)';
            $border   = '#94A3B8';
        } elseif (preg_match('/^#[0-9A-F]{6}$/', $hex)) {
            $hexStyle = $hex;
            $border   = '#CBD5E1';
        } else {
            $hexStyle = '#D4AF37';
            $border   = '#CBD5E1';
        }

        $colourOptions[] = [
            'name'   => $cRow['name'],
            'hex'    => $hexStyle,
            'border' => $border,
        ];
    }
} catch (Throwable $e) {
}

// Fetch Global Settings GST rate for UI display
$globalSettingsGst = 3.0;
try {
    $existingTbls = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('settings', $existingTbls, true)) {
        $sCols = $pdo->query("SHOW COLUMNS FROM `settings`")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('gst_percentage', $sCols, true)) {
            $gVal = $pdo->query("SELECT gst_percentage FROM settings LIMIT 1")->fetchColumn();
            if ($gVal !== false && $gVal !== null) $globalSettingsGst = (float)$gVal;
        } elseif (in_array('setting_key', $sCols, true) && in_array('setting_value', $sCols, true)) {
            $gVal = $pdo->query("SELECT setting_value FROM settings WHERE setting_key IN ('gst_percentage','gst_percent','gst','tax_percentage') LIMIT 1")->fetchColumn();
            if ($gVal !== false && $gVal !== null) $globalSettingsGst = (float)$gVal;
        }
    }
} catch (Throwable $e) {
}
// Helper: Handle Single Main Image Upload
function handleProductImageUpload(string $fieldName, string $uploadDir, string $fallbackUrl = ''): string
{
    if (!empty($_FILES[$fieldName]['name']) && $_FILES[$fieldName]['error'] === UPLOAD_ERR_OK) {
        $ext     = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $allowed, true)) {
            $newName = 'prod_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES[$fieldName]['tmp_name'], $uploadDir . $newName)) {
                return 'uploads/products/' . $newName;
            }
        }
    }
    return $fallbackUrl;
}
// Helper: Handle Multiple Additional Images Upload
function handleAdditionalImagesUpload(string $fieldName, string $uploadDir): array
{
    $uploaded = [];
    if (empty($_FILES[$fieldName]['name']) || !is_array($_FILES[$fieldName]['name'])) {
        return $uploaded;
    }
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $count   = count($_FILES[$fieldName]['name']);
    for ($i = 0; $i < $count; $i++) {
        if ($_FILES[$fieldName]['name'][$i] !== '' && $_FILES[$fieldName]['error'][$i] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES[$fieldName]['name'][$i], PATHINFO_EXTENSION));
            if (in_array($ext, $allowed, true)) {
                $newName = 'gallery_' . time() . '_' . $i . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (move_uploaded_file($_FILES[$fieldName]['tmp_name'][$i], $uploadDir . $newName)) {
                    $uploaded[] = 'uploads/products/' . $newName;
                }
            }
        }
    }
    return $uploaded;
}
// Helper: Handle Multi-File Array Upload for Individual Physical Sets
function handleIndexedUnitImageUpload(string $fieldName, int $index, string $uploadDir, string $fallbackUrl = ''): string
{
    if (
        isset($_FILES[$fieldName]['name'][$index]) &&
        $_FILES[$fieldName]['name'][$index] !== '' &&
        $_FILES[$fieldName]['error'][$index] === UPLOAD_ERR_OK
    ) {
        $ext     = strtolower(pathinfo($_FILES[$fieldName]['name'][$index], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $allowed, true)) {
            $newName = 'unit_' . time() . '_' . $index . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (move_uploaded_file($_FILES[$fieldName]['tmp_name'][$index], $uploadDir . $newName)) {
                return 'uploads/products/' . $newName;
            }
        }
    }
    return $fallbackUrl;
}

// Helper: Normalize product row keys
function normalizeProductRow(array $row): array
{
    $row['use_custom_gst']     = (int)($row['use_custom_gst'] ?? 0);
    $row['custom_gst_percent'] = ($row['custom_gst_percent'] !== null && $row['custom_gst_percent'] !== '') ? (float)$row['custom_gst_percent'] : '';
    $row['title']                = $row['title'] ?? $row['name'] ?? 'Untitled Jewellery';
    $row['sku']                  = $row['sku'] ?? $row['product_code'] ?? ('SHO-' . str_pad((string)($row['id'] ?? 0), 4, '0', STR_PAD_LEFT));
    $row['rental_rate_per_day']  = (float)($row['rental_rate_per_day'] ?? $row['rental_price'] ?? 0);
    $row['rental_duration_days'] = max(1, (int)($row['rental_duration_days'] ?? 1));
    $row['security_deposit']     = (float)($row['security_deposit'] ?? $row['deposit'] ?? 0);
    $row['sale_price']           = (float)($row['sale_price'] ?? $row['price'] ?? 0);
    $row['stock_qty']            = (int)($row['stock_qty'] ?? $row['quantity'] ?? 1);
    $row['buffer_days']          = (int)($row['buffer_days'] ?? 2);
    $row['image_url']            = $row['image_url'] ?? $row['image'] ?? '';
    $row['is_active']            = (int)($row['is_active'] ?? $row['status'] ?? 1);
    $row['physical_units']       = (int)($row['physical_units'] ?? 0);
    $row['jewellery_type_id']    = !empty($row['jewellery_type_id']) ? (int)$row['jewellery_type_id'] : null;
    $row['style']                = $row['style'] ?? '';
    $row['colour']               = $row['colour'] ?? '';
    $row['weight_val']           = isset($row['weight_val']) && $row['weight_val'] !== null ? (float)$row['weight_val'] : '';
    $row['weight_unit']          = ($row['weight_unit'] ?? 'gm') === 'kg' ? 'kg' : 'gm';
    $row['weight_g']             = isset($row['weight_g']) && $row['weight_g'] !== null ? (float)$row['weight_g'] : '';
    return $row;
}

// Helper: Human-readable duration label
function formatRentalDurationLabel(int $days): string
{
    if ($days === 1) return '/ day';
    if ($days === 7) return '/ 1 week (7 days)';
    if ($days === 14) return '/ 2 weeks (14 days)';
    return '/ ' . $days . ' days';
}

// ============================================================
// AJAX: FETCH PHYSICAL UNITS FOR A PRODUCT (popup in products.php)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_get_units'])) {
    header('Content-Type: application/json');

    $productId = (int)($_POST['product_id'] ?? 0);
    if ($productId <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Invalid product.']);
        exit;
    }

    try {
        $pStmt = $pdo->prepare("SELECT id, title, sku, stock_qty, image_url FROM products WHERE id = ? LIMIT 1");
        $pStmt->execute([$productId]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            echo json_encode(['ok' => false, 'message' => 'Product not found.']);
            exit;
        }

        $units = [];
        try {
            $uStmt = $pdo->prepare("
                SELECT id, unit_code, unit_name, unit_image,
                       condition_status, cleanliness_status
                FROM product_units
                WHERE product_id = ?
                ORDER BY id ASC
            ");
            $uStmt->execute([$productId]);
            $units = $uStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $units = [];
        }

        $html = '';
        if (empty($units)) {
            $html = '
                <tr>
                    <td colspan="4" class="py-8 text-center text-slate-400 text-xs">
                        No physical sets recorded for this product yet.
                    </td>
                </tr>';
        } else {
            foreach ($units as $u) {
                $imgRaw = trim((string)($u['unit_image'] ?? ''));
                $hasImg = ($imgRaw !== '' && is_file(__DIR__ . '/' . ltrim($imgRaw, '/')));
                $imgSrc = $hasImg ? htmlspecialchars($imgRaw) : '';

                $cond     = htmlspecialchars((string)($u['condition_status'] ?? '—'));
                $clean    = htmlspecialchars((string)($u['cleanliness_status'] ?? '—'));

                $condClass  = stripos($cond, 'good') !== false
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'bg-amber-50 text-amber-700 border-amber-200';
                $cleanClass = stripos($clean, 'clean') !== false
                    ? 'bg-sky-50 text-sky-700 border-sky-200'
                    : 'bg-rose-50 text-rose-700 border-rose-200';

                $imgCell = $hasImg
                    ? '<img src="' . $imgSrc . '" class="w-10 h-10 rounded-lg object-cover border border-slate-200" alt="">'
                    : '<div class="w-10 h-10 rounded-lg bg-slate-100 border border-slate-200 grid place-items-center text-slate-400 text-[10px]">N/A</div>';

                $html .= '
                    <tr class="border-b border-slate-100 hover:bg-slate-50/70">
                        <td class="py-2.5 pl-3 pr-2">' . $imgCell . '</td>
                        <td class="py-2.5 px-2">
                            <div class="font-semibold text-slate-800 text-[12px]">'
                    . htmlspecialchars((string)($u['unit_name'] ?? '—')) . '</div>
                            <div class="font-mono text-[10px] text-slate-400">'
                    . htmlspecialchars((string)($u['unit_code'] ?? '')) . '</div>
                        </td>
                        <td class="py-2.5 px-2 text-center">
                            <span class="inline-block px-2 py-0.5 rounded-md border text-[10px] font-semibold ' . $condClass . '">'
                    . $cond . '</span>
                        </td>
                        <td class="py-2.5 px-2 text-center">
                            <span class="inline-block px-2 py-0.5 rounded-md border text-[10px] font-semibold ' . $cleanClass . '">'
                    . $clean . '</span>
                        </td>
                    </tr>';
            }
        }

        $prodImgRaw = trim((string)($product['image_url'] ?? ''));
        $prodHasImg = ($prodImgRaw !== '' && is_file(__DIR__ . '/' . ltrim($prodImgRaw, '/')));
        $prodImgSrc = $prodHasImg ? htmlspecialchars($prodImgRaw) : '';

        echo json_encode([
            'ok'         => true,
            'title'      => $product['title'],
            'sku'        => $product['sku'],
            'stock_qty'  => (int)$product['stock_qty'],
            'image'      => $prodImgSrc,
            'unit_count' => count($units),
            'html'       => $html,
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => 'Failed to load units.']);
    }
    exit;
}

// 0. AJAX ENABLE / DISABLE TOGGLE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['product_id'] ?? 0);
    $st = (int)($_POST['new_status'] ?? 0);

    if ($id > 0) {
        $pdo->prepare("UPDATE products SET is_active = ? WHERE id = ?")->execute([$st, $id]);
        logAdminAction($pdo, $adminId, 'PRODUCT_STATUS_TOGGLED', "Product #$id set to " . ($st ? 'Active' : 'Inactive'));
        echo json_encode([
            'ok'         => true,
            'new_status' => $st,
            'message'    => $st === 1
                ? 'Item enabled and visible on storefront.'
                : 'Item deactivated and hidden from storefront.',
            'type'       => $st === 1 ? 'success' : 'danger'
        ]);
    } else {
        echo json_encode(['ok' => false]);
    }
    exit;
}

$toastMessage = '';
$toastType    = 'success';

// 1. ADD JEWELLERY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_product'])) {
    $listingType      = ($_POST['listing_type'] ?? 'rental') === 'sale' ? 'sale' : 'rental';
    $title            = trim($_POST['title'] ?? '');
    $sku              = trim($_POST['sku'] ?? '');
    $categoryId       = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $occasionId       = !empty($_POST['occasion_id']) ? (int)$_POST['occasion_id'] : null;
    $jewelleryTypeId  = !empty($_POST['jewellery_type_id']) ? (int)$_POST['jewellery_type_id'] : null;
    $style            = trim($_POST['style'] ?? '') !== '' ? trim($_POST['style']) : null;
    $colour           = trim($_POST['colour'] ?? '') !== '' ? trim($_POST['colour']) : null;
    $weightRaw        = trim((string)($_POST['weight_val'] ?? ''));
    $weightVal        = ($weightRaw !== '' && is_numeric($weightRaw) && (float)$weightRaw > 0) ? round((float)$weightRaw, 3) : null;
    $weightUnit       = ($_POST['weight_unit'] ?? 'gm') === 'kg' ? 'kg' : 'gm';
    $weightGrams      = $weightVal !== null ? round($weightUnit === 'kg' ? $weightVal * 1000 : $weightVal, 3) : null;
    $useCustomGst     = isset($_POST['use_custom_gst']) ? 1 : 0;
    $customGstRaw     = trim((string)($_POST['custom_gst_percent'] ?? ''));
    $customGstPercent = ($useCustomGst === 1 && $customGstRaw !== '' && is_numeric($customGstRaw)) ? round((float)$customGstRaw, 2) : null;
    $description      = trim($_POST['description'] ?? '');
    $rentalRate       = (float)($_POST['rental_rate_per_day'] ?? 0);
    $rentalDuration   = max(1, (int)($_POST['rental_duration_days'] ?? 1));
    $securityDep      = (float)($_POST['security_deposit'] ?? 0);
    $salePrice        = (float)($_POST['sale_price'] ?? 0);
    $stockQty         = max(0, (int)($_POST['stock_qty'] ?? 1));
    $bufferDays       = max(0, (int)($_POST['buffer_days'] ?? 2));
    $imagePath        = handleProductImageUpload('product_image', $uploadDir, trim($_POST['image_url'] ?? ''));

    if ($title !== '' && $sku !== '') {
        try {
            $actualCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);

            $insertData = [
                'listing_type'         => $listingType,
                'category_id'          => $categoryId,
                'occasion_id'          => $occasionId,
                'jewellery_type_id'    => $jewelleryTypeId,
                'style'                => $style,
                'colour'               => $colour,
                'weight_val'           => $weightVal,
                'weight_unit'          => $weightUnit,
                'weight_g'             => $weightGrams,
                'use_custom_gst'       => $useCustomGst,
                'custom_gst_percent'   => $customGstPercent,
                'sku'                  => $sku,
                'sku_code'             => $sku,
                'title'                => $title,
                'name'                 => $title,
                'description'          => $description,
                'rental_rate_per_day'  => $rentalRate,
                'rental_duration_days' => $rentalDuration,
                'security_deposit'     => $securityDep,
                'sale_price'           => $salePrice,
                'stock_qty'            => $stockQty,
                'buffer_days'          => $bufferDays,
                'image_url'            => $imagePath,
                'image'                => $imagePath,
                'is_active'            => 1,
            ];

            // Keep only columns that actually exist in `products`
            $filteredData = array_intersect_key($insertData, array_flip($actualCols));
            $colNames     = array_map(fn($c) => "`$c`", array_keys($filteredData));
            $placeholders = implode(', ', array_fill(0, count($filteredData), '?'));

            $stmt = $pdo->prepare("INSERT INTO `products` (" . implode(', ', $colNames) . ") VALUES ($placeholders)");
            $stmt->execute(array_values($filteredData));
            $newProdId = (int)$pdo->lastInsertId();

            // Save Additional Gallery Images
            $extraImages = handleAdditionalImagesUpload('additional_images', $uploadDir);
            if (!empty($extraImages)) {
                $imgStmt = $pdo->prepare("INSERT INTO product_images (product_id, image_path, is_primary) VALUES (?, ?, 0)");
                foreach ($extraImages as $gPath) {
                    $imgStmt->execute([$newProdId, $gPath]);
                }
            }

            if ($listingType === 'rental' && $stockQty > 0) {
                $unitNames = $_POST['unit_names'] ?? [];
                $unitStmt  = $pdo->prepare("
                    INSERT INTO product_units (product_id, unit_code, unit_name, unit_image, condition_status, cleanliness_status)
                    VALUES (?, ?, ?, ?, 'Good', 'Clean & Ready')
                ");
                for ($i = 0; $i < $stockQty; $i++) {
                    $unitCode  = $sku . '-U' . str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT);
                    $uName     = trim($unitNames[$i] ?? '');
                    $unitName  = $uName !== '' ? $uName : ($title . ' - Set ' . ($i + 1));
                    $unitImage = handleIndexedUnitImageUpload('unit_images', $i, $uploadDir, $imagePath);
                    $unitStmt->execute([$newProdId, $unitCode, $unitName, $unitImage]);
                }
            }

            logAdminAction($pdo, $adminId, 'PRODUCT_CREATED', "Added [$listingType] $title ($sku)");
            $toastMessage = "$title ($sku) added to " . strtoupper($listingType) . " catalogue.";
            $toastType    = 'success';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $toastMessage = "SKU Code \"$sku\" already exists. Please use a unique SKU Code.";
                $toastType    = 'danger';
            } else {
                throw $e;
            }
        }
    }
}

// 2. EDIT JEWELLERY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_product'])) {
    $id               = (int)$_POST['product_id'];
    $listingType      = ($_POST['listing_type'] ?? 'rental') === 'sale' ? 'sale' : 'rental';
    $title            = trim($_POST['title'] ?? '');
    $sku              = trim($_POST['sku'] ?? '');
    $categoryId       = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $occasionId       = !empty($_POST['occasion_id']) ? (int)$_POST['occasion_id'] : null;
    $jewelleryTypeId  = !empty($_POST['jewellery_type_id']) ? (int)$_POST['jewellery_type_id'] : null;
    $style            = trim($_POST['style'] ?? '') !== '' ? trim($_POST['style']) : null;
    $colour           = trim($_POST['colour'] ?? '') !== '' ? trim($_POST['colour']) : null;
    $weightRaw        = trim((string)($_POST['weight_val'] ?? ''));
    $weightVal        = ($weightRaw !== '' && is_numeric($weightRaw) && (float)$weightRaw > 0) ? round((float)$weightRaw, 3) : null;
    $weightUnit       = ($_POST['weight_unit'] ?? 'gm') === 'kg' ? 'kg' : 'gm';
    $weightGrams      = $weightVal !== null ? round($weightUnit === 'kg' ? $weightVal * 1000 : $weightVal, 3) : null;
    $useCustomGst     = isset($_POST['use_custom_gst']) ? 1 : 0;
    $customGstRaw     = trim((string)($_POST['custom_gst_percent'] ?? ''));
    $customGstPercent = ($useCustomGst === 1 && $customGstRaw !== '' && is_numeric($customGstRaw)) ? round((float)$customGstRaw, 2) : null;
    $description      = trim($_POST['description'] ?? '');
    $rentalRate       = (float)($_POST['rental_rate_per_day'] ?? 0);
    $rentalDuration   = max(1, (int)($_POST['rental_duration_days'] ?? 1));
    $securityDep      = (float)($_POST['security_deposit'] ?? 0);
    $salePrice        = (float)($_POST['sale_price'] ?? 0);
    $stockQty         = max(0, (int)($_POST['stock_qty'] ?? 1));
    $bufferDays       = max(0, (int)($_POST['buffer_days'] ?? 2));
    $existingImg      = trim($_POST['existing_image'] ?? '');
    $imagePath        = handleProductImageUpload('product_image', $uploadDir, $existingImg);

    if ($id > 0 && $title !== '' && $sku !== '') {
        try {
            $actualCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);

            $updateData = [
                'listing_type'         => $listingType,
                'category_id'          => $categoryId,
                'occasion_id'          => $occasionId,
                'jewellery_type_id'    => $jewelleryTypeId,
                'style'                => $style,
                'colour'               => $colour,
                'weight_val'           => $weightVal,
                'weight_unit'          => $weightUnit,
                'weight_g'             => $weightGrams,
                'use_custom_gst'       => $useCustomGst,
                'custom_gst_percent'   => $customGstPercent,
                'sku'                  => $sku,
                'sku_code'             => $sku,
                'title'                => $title,
                'name'                 => $title,
                'description'          => $description,
                'rental_rate_per_day'  => $rentalRate,
                'rental_duration_days' => $rentalDuration,
                'security_deposit'     => $securityDep,
                'sale_price'           => $salePrice,
                'stock_qty'            => $stockQty,
                'buffer_days'          => $bufferDays,
                'image_url'            => $imagePath,
                'image'                => $imagePath,
            ];

            $filteredData = array_intersect_key($updateData, array_flip($actualCols));
            $setClauses   = implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($filteredData)));

            $stmt = $pdo->prepare("UPDATE `products` SET $setClauses WHERE `id` = ?");
            $stmt->execute([...array_values($filteredData), $id]);

            // Remove deleted gallery images
            $removedImgIds = array_filter(array_map('intval', explode(',', (string)($_POST['removed_gallery_ids'] ?? ''))));
            if (!empty($removedImgIds)) {
                $in = implode(',', array_fill(0, count($removedImgIds), '?'));
                $pdo->prepare("DELETE FROM product_images WHERE product_id = ? AND id IN ($in)")->execute(array_merge([$id], $removedImgIds));
            }

            // Add new gallery images
            $extraImages = handleAdditionalImagesUpload('additional_images', $uploadDir);
            if (!empty($extraImages)) {
                $imgStmt = $pdo->prepare("INSERT INTO product_images (product_id, image_path, is_primary) VALUES (?, ?, 0)");
                foreach ($extraImages as $gPath) {
                    $imgStmt->execute([$id, $gPath]);
                }
            }

            if ($listingType === 'rental') {
                $unitIds       = $_POST['unit_ids'] ?? [];
                $unitNames     = $_POST['unit_names'] ?? [];
                $existingUImgs = $_POST['existing_unit_images'] ?? [];

                $updUnitStmt = $pdo->prepare("UPDATE product_units SET unit_name = ?, unit_image = ? WHERE id = ? AND product_id = ?");
                $insUnitStmt = $pdo->prepare("
                    INSERT IGNORE INTO product_units (product_id, unit_code, unit_name, unit_image, condition_status, cleanliness_status)
                    VALUES (?, ?, ?, ?, 'Good', 'Clean & Ready')
                ");

                for ($i = 0; $i < $stockQty; $i++) {
                    $uId      = (int)($unitIds[$i] ?? 0);
                    $uNameRaw = trim($unitNames[$i] ?? '');
                    $uName    = $uNameRaw !== '' ? $uNameRaw : ($title . ' - Set ' . ($i + 1));
                    $fallback = trim($existingUImgs[$i] ?? '') !== '' ? trim($existingUImgs[$i]) : $imagePath;
                    $uImg     = handleIndexedUnitImageUpload('unit_images', $i, $uploadDir, $fallback);

                    if ($uId > 0) {
                        $updUnitStmt->execute([$uName, $uImg, $uId, $id]);
                    } else {
                        $unitCode = $sku . '-U' . str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT);
                        $insUnitStmt->execute([$id, $unitCode, $uName, $uImg]);
                    }
                }
            }

            logAdminAction($pdo, $adminId, 'PRODUCT_UPDATED', "Updated Product #$id ($title)");
            $toastMessage = "\"$title\" updated successfully.";
            $toastType    = 'info';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $toastMessage = "SKU Code \"$sku\" already exists. Please use a unique SKU Code.";
                $toastType    = 'danger';
            } else {
                throw $e;
            }
        }
    }
}

// 3. AJAX: CHECK LINKED RENTALS, SALES & UNITS BEFORE DELETE CONFIRMATION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_check_product_deps'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['product_id'] ?? 0);

    $unitCount   = 0;
    $rentalCount = 0;
    $saleCount   = 0;

    if ($id > 0) {
        $existingTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

        // 1. Collect all unit IDs from `product_units` (and `physical_units` if present)
        $unitIds = [];
        foreach (['product_units', 'physical_units'] as $uTbl) {
            if (!in_array($uTbl, $existingTables, true)) continue;
            $uCols = $pdo->query("SHOW COLUMNS FROM `$uTbl`")->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('product_id', $uCols, true)) {
                $stmt = $pdo->prepare("SELECT id FROM `$uTbl` WHERE product_id = ?");
                $stmt->execute([$id]);
                $unitIds = array_merge($unitIds, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            }
        }
        $unitIds   = array_values(array_unique($unitIds));
        $unitCount = count($unitIds);

        // 2. Count linked `rental_bookings` (by physical_unit_id / unit_id / product_id)
        if (in_array('rental_bookings', $existingTables, true)) {
            $rbCols = $pdo->query("SHOW COLUMNS FROM `rental_bookings`")->fetchAll(PDO::FETCH_COLUMN);
            $conds  = [];
            $params = [];

            if (in_array('product_id', $rbCols, true)) {
                $conds[]  = "product_id = ?";
                $params[] = $id;
            }
            if (!empty($unitIds)) {
                $uIn = implode(',', array_fill(0, count($unitIds), '?'));
                foreach (['physical_unit_id', 'unit_id', 'product_unit_id'] as $col) {
                    if (in_array($col, $rbCols, true)) {
                        $conds[] = "`$col` IN ($uIn)";
                        $params  = array_merge($params, $unitIds);
                    }
                }
            }

            if (!empty($conds)) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM `rental_bookings` WHERE " . implode(' OR ', $conds));
                $stmt->execute($params);
                $rentalCount = (int)$stmt->fetchColumn();
            }
        }

        // 3. Count linked sales (`sale_orders`, `sales`, `order_items`, `sale_order_items`)
        foreach (['sales_order_items', 'sales_orders', 'sale_orders', 'sales', 'order_items', 'sale_order_items'] as $sTbl) {
            if (!in_array($sTbl, $existingTables, true)) continue;
            $sCols  = $pdo->query("SHOW COLUMNS FROM `$sTbl`")->fetchAll(PDO::FETCH_COLUMN);
            $conds  = [];
            $params = [];

            if (in_array('product_id', $sCols, true)) {
                $conds[]  = "product_id = ?";
                $params[] = $id;
            }
            if (!empty($unitIds)) {
                $uIn = implode(',', array_fill(0, count($unitIds), '?'));
                foreach (['physical_unit_id', 'unit_id', 'product_unit_id'] as $col) {
                    if (in_array($col, $sCols, true)) {
                        $conds[] = "`$col` IN ($uIn)";
                        $params  = array_merge($params, $unitIds);
                    }
                }
            }

            if (!empty($conds)) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM `$sTbl` WHERE " . implode(' OR ', $conds));
                $stmt->execute($params);
                $saleCount += (int)$stmt->fetchColumn();
            }
        }
    }

    echo json_encode([
        'ok'      => true,
        'units'   => $unitCount,
        'rentals' => $rentalCount,
        'sales'   => $saleCount,
    ]);
    exit;
}

// 4. DELETE JEWELLERY (CASCADE DELETE LINKED RENTALS, SALES & UNITS SAFELY)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_product'])) {
    $id = (int)($_POST['product_id'] ?? 0);
    if ($id > 0) {
        $existingTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        try {
            // A. Gather all unit IDs belonging to this product
            $unitIds = [];
            foreach (['product_units', 'physical_units'] as $uTbl) {
                if (!in_array($uTbl, $existingTables, true)) continue;
                $uCols = $pdo->query("SHOW COLUMNS FROM `$uTbl`")->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('product_id', $uCols, true)) {
                    $stmt = $pdo->prepare("SELECT id FROM `$uTbl` WHERE product_id = ?");
                    $stmt->execute([$id]);
                    $unitIds = array_merge($unitIds, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
                }
            }
            $unitIds = array_values(array_unique($unitIds));

            // B. Delete child records referencing unit_ids or product_id first (exact FK order)
            // Replace the $dependentTables array with:
            $dependentTables = [
                'rental_bookings',
                'sales_order_items',
                'sale_order_items',
                'order_items',
                'sales_orders',
                'sale_orders',
                'sales',
                'customisations',
                'customizations',
                'wishlist',
                'cart_items',
                'product_images',
                'customer_activity_logs'
            ];

            foreach ($dependentTables as $tbl) {
                if (!in_array($tbl, $existingTables, true)) continue;
                $cols = $pdo->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($unitIds)) {
                    $uIn = implode(',', array_fill(0, count($unitIds), '?'));
                    foreach (['physical_unit_id', 'unit_id', 'product_unit_id'] as $col) {
                        if (in_array($col, $cols, true)) {
                            $pdo->prepare("DELETE FROM `$tbl` WHERE `$col` IN ($uIn)")->execute($unitIds);
                        }
                    }
                }
                if (in_array('product_id', $cols, true)) {
                    $pdo->prepare("DELETE FROM `$tbl` WHERE `product_id` = ?")->execute([$id]);
                }
            }

            // C. Delete physical units rows
            foreach (['product_units', 'physical_units'] as $uTbl) {
                if (!in_array($uTbl, $existingTables, true)) continue;
                $uCols = $pdo->query("SHOW COLUMNS FROM `$uTbl`")->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('product_id', $uCols, true)) {
                    $pdo->prepare("DELETE FROM `$uTbl` WHERE `product_id` = ?")->execute([$id]);
                }
            }

            // D. Finally delete the parent product row
            $pdo->prepare("DELETE FROM `products` WHERE `id` = ?")->execute([$id]);

            $pdo->commit();
            logAdminAction($pdo, $adminId, 'PRODUCT_DELETED', "Deleted Product #$id and all linked records");
            $toastMessage = "Item and all linked rental bookings, sales, and sets deleted permanently.";
            $toastType    = 'danger';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

// Check safely if `categories` has an `image` column
$catCols   = $pdo->query("SHOW COLUMNS FROM `categories`")->fetchAll(PDO::FETCH_COLUMN);
$imgSelect = in_array('image', $catCols, true) ? 'COALESCE(image, "") AS image' : '"" AS image';

// FETCH CATEGORIES, OCCASIONS, JEWELLERY TYPES & STYLES (WITH IMAGES)
$rentalCategories = $pdo->query("SELECT id, name, $imgSelect FROM categories WHERE type = 'category' AND section = 'rental' AND status = 1 ORDER BY name ASC")->fetchAll();
$saleCategories   = $pdo->query("SELECT id, name, $imgSelect FROM categories WHERE type = 'category' AND section = 'sale' AND status = 1 ORDER BY name ASC")->fetchAll();
$occasions        = $pdo->query("SELECT id, name, $imgSelect FROM categories WHERE type = 'occasion' AND status = 1 ORDER BY name ASC")->fetchAll();
$jewelleryTypes   = $pdo->query("SELECT id, name, $imgSelect FROM categories WHERE type = 'jewellery_type' AND status = 1 ORDER BY name ASC")->fetchAll();
$styleItems       = $pdo->query("SELECT name AS id, name, $imgSelect FROM categories WHERE type = 'style' ORDER BY sort_order ASC, id ASC")->fetchAll();

// Map colour hex for table badge rendering
$colourHexMap = [];
foreach ($colourOptions as $cOpt) {
    $colourHexMap[$cOpt['name']] = $cOpt;
}

// FETCH ALL UNITS GROUPED BY PRODUCT ID
$unitsByProduct = [];
$allUnitsRows   = $pdo->query("SELECT id, product_id, unit_code, unit_name, unit_image FROM product_units ORDER BY id ASC")->fetchAll();
foreach ($allUnitsRows as $uRow) {
    $unitsByProduct[(int)$uRow['product_id']][] = $uRow;
}

// FETCH GALLERY IMAGES GROUPED BY PRODUCT ID
// FETCH GALLERY IMAGES GROUPED BY PRODUCT ID
$imagesByProduct = [];
try {
    $allGalleryRows = $pdo->query("SELECT id, product_id, image_path AS image_url FROM product_images ORDER BY is_primary DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($allGalleryRows as $gRow) {
        $imagesByProduct[(int)$gRow['product_id']][] = $gRow;
    }
} catch (Throwable $e) {
}

// FETCH RENTAL PRODUCTS & SELLING PRODUCTS
$rawRentals = $pdo->query("
    SELECT p.*, c.name AS category_name, o.name AS occasion_name, jt.name AS jewellery_type_name,
           (SELECT COUNT(*) FROM product_units pu WHERE pu.product_id = p.id) AS physical_units
    FROM products p
    LEFT JOIN categories c  ON p.category_id = c.id
    LEFT JOIN categories o  ON p.occasion_id = o.id
    LEFT JOIN categories jt ON p.jewellery_type_id = jt.id
    WHERE p.listing_type = 'rental'
    ORDER BY p.id DESC
")->fetchAll();
$rentalProducts = array_map(function ($r) use ($unitsByProduct, $imagesByProduct) {
    $r = normalizeProductRow($r);
    $r['units']   = $unitsByProduct[(int)$r['id']] ?? [];
    $r['gallery'] = $imagesByProduct[(int)$r['id']] ?? [];
    return $r;
}, $rawRentals);

$rawSelling = $pdo->query("
    SELECT p.*, c.name AS category_name, o.name AS occasion_name, jt.name AS jewellery_type_name
    FROM products p
    LEFT JOIN categories c  ON p.category_id = c.id
    LEFT JOIN categories o  ON p.occasion_id = o.id
    LEFT JOIN categories jt ON p.jewellery_type_id = jt.id
    WHERE p.listing_type = 'sale'
    ORDER BY p.id DESC
")->fetchAll();
$sellingProducts = array_map(function ($r) use ($imagesByProduct) {
    $r = normalizeProductRow($r);
    $r['gallery'] = $imagesByProduct[(int)$r['id']] ?? [];
    return $r;
}, $rawSelling);

require_once __DIR__ . '/includes/header.php';
$activeCatalogTab = (($_POST['listing_type'] ?? $_GET['tab'] ?? 'rental') === 'sale') ? 'sale' : 'rental';
?>
<style>
    #addDescEditor ul,
    #editDescEditor ul {
        list-style-type: disc;
        padding-left: 1.25rem;
    }

    #addDescEditor ol,
    #editDescEditor ol {
        list-style-type: decimal;
        padding-left: 1.25rem;
    }

    .colour-swatch-active {
        box-shadow: 0 0 0 2px #ffffff, 0 0 0 4px #063C37;
        transform: scale(1.12);
    }

    @keyframes modalBackdropFade {
        from {
            opacity: 0;
        }

        to {
            opacity: 1;
        }
    }

    @keyframes modalCardPop {
        from {
            opacity: 0;
            transform: translateY(12px) scale(0.96);
        }

        to {
            opacity: 1;
            transform: translateY(0) scale(1);
        }
    }

    #addProductModal:not(.hidden),
    #editProductModal:not(.hidden),
    #deleteProdModal:not(.hidden),
    #unitsModal:not(.hidden) {
        animation: modalBackdropFade 0.18s ease-out forwards;
    }

    #addProductModal:not(.hidden)>div,
    #editProductModal:not(.hidden)>div,
    #deleteProdModal:not(.hidden)>div,
    #unitsModal:not(.hidden)>div {
        animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }
</style>
<!-- CENTERED RENTALS / SELLING SEGMENTED SWITCH -->
<div class="mb-5">
    <div class="w-full max-w-md mx-auto grid grid-cols-2 p-1.5 rounded-2xl bg-[#E9EEF3] border border-slate-200/80 gap-1.5">
        <button type="button" id="tabBtnRental" onclick="switchCatalogTab('rental')"
            class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all <?= $activeCatalogTab === 'rental' ? 'bg-white text-peacockGreen shadow-sm' : 'text-slate-600 hover:text-peacockGreen' ?>">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
            <span>Rentals (<span id="tabBadgeRental"><?= count($rentalProducts) ?></span>)</span>
        </button>

        <button type="button" id="tabBtnSale" onclick="switchCatalogTab('sale')"
            class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all <?= $activeCatalogTab === 'sale' ? 'bg-white text-peacockBlue shadow-sm' : 'text-slate-600 hover:text-peacockBlue' ?>">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
            <span>Selling (<span id="tabBadgeSale"><?= count($sellingProducts) ?></span>)</span>
        </button>
    </div>
</div>
<div id="panelRental" class="<?= $activeCatalogTab === 'rental' ? '' : 'hidden' ?> bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
    <div class="px-4 sm:px-6 py-4 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
        <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
            <h2 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Rentals</h2>
            <span id="rentalFilteredCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($rentalProducts) ?> items)</span>
        </div>

        <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
            <!-- MOBILE SEARCH ICON BUTTON (< lg) -->
            <button type="button" id="rentalMobileSearchBtn" onclick="toggleMobileSearch('rental')"
                title="Search Rentals"
                class="lg:hidden w-9 h-9 rounded-xl border border-teal-200 bg-white text-peacockGreen hover:bg-teal-50 grid place-items-center transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
            </button>

            <!-- MOBILE FILTER ICON BUTTON (< lg) -->
            <button type="button" id="rentalMobileFilterBtn" onclick="openMobileFilterModal('rental')"
                title="Filter Rentals"
                class="lg:hidden relative w-9 h-9 rounded-xl border border-teal-200 bg-white text-peacockGreen hover:bg-teal-50 grid place-items-center transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <span id="rentalActiveFilterBadge"
                    class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockGreen text-white text-[9px] font-bold flex items-center justify-center">0</span>
            </button>

            <button type="button" onclick="openAddProductModal('rental')"
                class="inline-flex items-center gap-1.5 bg-peacockGreen hover:bg-peacockBlue text-white text-xs font-semibold px-3.5 sm:px-4 py-2.5 rounded-xl shadow-xs transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Rental</span>
            </button>
        </div>
    </div>

    <!-- MOBILE EXPANDABLE SEARCH BAR (< lg) -->
    <div id="rentalMobileSearchBar" class="hidden lg:hidden px-4 py-2.5 bg-slate-50 border-b border-slate-200/80">
        <div class="relative flex items-center">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="rentalMobileSearchField"
                oninput="syncMobileSearch('rental', this.value)"
                placeholder="Search rental title, SKU, style, colour..."
                class="w-full pl-9 pr-9 py-2 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockGreen">
            <button type="button" onclick="closeMobileSearch('rental')"
                class="absolute right-2.5 w-6 h-6 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
        </div>
    </div>

    <!-- DESKTOP FILTERS (UNCHANGED ON lg+, HIDDEN ON MOBILE) -->
    <div class="hidden lg:grid p-4 sm:px-6 bg-slate-50/60 border-b border-slate-100 lg:grid-cols-12 gap-2.5 text-xs">
        <div class="lg:col-span-3 relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="rentalSearchInput" oninput="applyCatalogFilters('rental', true)"
                placeholder="Search title or SKU..."
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
        </div>

        <div class="lg:col-span-2">
            <select id="rentalCatFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">All Categories</option>
                <?php foreach ($rentalCategories as $rc): ?>
                    <option value="<?= (int)$rc['id'] ?>"><?= htmlspecialchars($rc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-2">
            <select id="rentalJTypeFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Jewellery Type</option>
                <?php foreach ($jewelleryTypes as $jt): ?>
                    <option value="<?= (int)$jt['id'] ?>"><?= htmlspecialchars($jt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="rentalOccFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Occasion</option>
                <?php foreach ($occasions as $oc): ?>
                    <option value="<?= (int)$oc['id'] ?>"><?= htmlspecialchars($oc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="rentalStyleFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Style</option>
                <?php foreach ($styleOptions as $stOpt): ?>
                    <option value="<?= htmlspecialchars($stOpt) ?>"><?= htmlspecialchars($stOpt) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="rentalColourFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Colour</option>
                <?php foreach ($colourOptions as $colOpt): ?>
                    <option value="<?= htmlspecialchars($colOpt['name']) ?>"><?= htmlspecialchars($colOpt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="rentalStatusFilter" onchange="applyCatalogFilters('rental', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Status</option>
                <option value="1">Active</option>
                <option value="0">Off</option>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="rentalPerPage" onchange="applyCatalogFilters('rental', true)" title="Items per page"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                <option value="10" selected>Show 10</option>
                <option value="25">Show 25</option>
                <option value="50">Show 50</option>
                <option value="100">Show 100</option>
            </select>
        </div>
    </div>

    <!-- MOBILE CARD LIST (< md) — SINGLE ROW -->
    <div id="rentalMobileList" class="md:hidden divide-y divide-slate-100">
        <?php foreach ($rentalProducts as $prod):
            $unitCount = max((int)$prod['physical_units'], (int)$prod['stock_qty']);
        ?>
            <div class="catalog-item-rental px-3 py-2.5 flex items-center gap-2.5 text-xs <?= $prod['is_active'] ? '' : 'bg-slate-50/60' ?>"
                data-id="<?= (int)$prod['id'] ?>"
                data-search="<?= htmlspecialchars(strtolower($prod['title'] . ' ' . $prod['sku'] . ' ' . $prod['style'] . ' ' . $prod['colour'])) ?>"
                data-cat="<?= (int)($prod['category_id'] ?? 0) ?>"
                data-jtype="<?= (int)($prod['jewellery_type_id'] ?? 0) ?>"
                data-occ="<?= (int)($prod['occasion_id'] ?? 0) ?>"
                data-style="<?= htmlspecialchars($prod['style']) ?>"
                data-colour="<?= htmlspecialchars($prod['colour']) ?>"
                data-status="<?= (int)$prod['is_active'] ?>">

                <!-- Image -->
                <?php if (!empty($prod['image_url'])): ?>
                    <img src="<?= htmlspecialchars($prod['image_url']) ?>" alt=""
                        class="w-10 h-10 rounded-lg object-cover border border-slate-200 shrink-0">
                <?php else: ?>
                    <div class="w-10 h-10 rounded-lg bg-teal-50 text-peacockGreen flex items-center justify-center font-bold text-[11px] shrink-0">SH</div>
                <?php endif; ?>

                <!-- Title + SKU + Rent/Deposit/Sets inline -->
                <div class="min-w-0 flex-1">
                    <div class="font-bold text-xs text-slate-800 truncate <?= $prod['is_active'] ? '' : 'line-through text-slate-400' ?>">
                        <?= htmlspecialchars($prod['title']) ?>
                    </div>
                    <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                        <span class="font-mono text-slate-400 shrink-0"><?= htmlspecialchars($prod['sku']) ?></span>
                        <span>•</span>
                        <strong class="text-peacockGreen shrink-0">₹<?= number_format((float)$prod['rental_rate_per_day'], 0) ?></strong>
                        <span>•</span>
                        <button type="button" onclick="openUnitsModal(<?= (int)$prod['id'] ?>)"
                            class="font-bold text-peacockGreen underline decoration-peacockGreen/50 underline-offset-2 shrink-0">
                            <?= $unitCount ?> <?= $unitCount === 1 ? 'Set' : 'Sets' ?>
                        </button>
                    </div>
                </div>

                <!-- Status Toggle + Edit/Delete in the same row -->
                <div class="flex items-center gap-1.5 shrink-0">
                    <button type="button"
                        data-toggle-id="<?= (int)$prod['id'] ?>"
                        data-status="<?= (int)$prod['is_active'] ?>"
                        data-active-bg="bg-peacockGreen"
                        data-active-text="text-peacockGreen"
                        onclick="toggleProductStatus(<?= (int)$prod['id'] ?>)"
                        title="<?= $prod['is_active'] ? 'Active' : 'Off' ?>"
                        class="relative inline-flex h-4 w-7 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 <?= $prod['is_active'] ? 'bg-peacockGreen' : 'bg-slate-300' ?>">
                        <span class="toggle-knob pointer-events-none inline-block h-3 w-3 transform rounded-full bg-white shadow-2xs transition duration-200 <?= $prod['is_active'] ? 'translate-x-3' : 'translate-x-0' ?>"></span>
                    </button>

                    <button type="button" onclick='openEditProductModal(<?= json_encode($prod, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                        class="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                        </svg>
                    </button>

                    <button type="button" onclick="openDeleteProdModal(<?= (int)$prod['id'] ?>, '<?= htmlspecialchars(addslashes($prod['title'])) ?>')"
                        class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- TABLET & DESKTOP TABLE (>= md) -->
    <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
            <thead>
                <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                    <th class="py-3.5 pl-6 pr-3">Set / Item</th>
                    <th class="py-3.5 px-3">Rental Package</th>
                    <th class="py-3.5 px-3">Deposit</th>
                    <th class="py-3.5 px-3 text-center">Physical Sets</th>
                    <th class="py-3.5 px-3 text-center">Status</th>
                    <th class="py-3.5 pl-3 pr-6 text-right">Actions</th>
                </tr>
            </thead>
            <tbody id="rentalTableBody" class="divide-y divide-slate-100">
                <?php foreach ($rentalProducts as $prod):
                    $unitCount = max((int)$prod['physical_units'], (int)$prod['stock_qty']);
                ?>
                    <tr id="prod-row-<?= (int)$prod['id'] ?>"
                        class="catalog-row-rental hover:bg-slate-50/80 transition <?= $prod['is_active'] ? '' : 'bg-slate-50/40' ?>"
                        data-id="<?= (int)$prod['id'] ?>"
                        data-search="<?= htmlspecialchars(strtolower($prod['title'] . ' ' . $prod['sku'] . ' ' . $prod['style'] . ' ' . $prod['colour'])) ?>"
                        data-cat="<?= (int)($prod['category_id'] ?? 0) ?>"
                        data-jtype="<?= (int)($prod['jewellery_type_id'] ?? 0) ?>"
                        data-occ="<?= (int)($prod['occasion_id'] ?? 0) ?>"
                        data-style="<?= htmlspecialchars($prod['style']) ?>"
                        data-colour="<?= htmlspecialchars($prod['colour']) ?>"
                        data-status="<?= (int)$prod['is_active'] ?>">
                        <td class="py-3.5 pl-6 pr-3">
                            <div class="flex items-center gap-3">
                                <?php if (!empty($prod['image_url'])): ?>
                                    <img src="<?= htmlspecialchars($prod['image_url']) ?>" alt=""
                                        class="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0">
                                <?php else: ?>
                                    <div class="w-11 h-11 rounded-xl bg-teal-50 text-peacockGreen flex items-center justify-center font-bold text-xs shrink-0">SH</div>
                                <?php endif; ?>
                                <div>
                                    <div id="prod-title-<?= (int)$prod['id'] ?>"
                                        class="font-semibold text-[13px] <?= $prod['is_active'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                        <?= htmlspecialchars($prod['title']) ?>
                                    </div>
                                    <div class="text-[11px] font-mono text-slate-400">SKU: <?= htmlspecialchars($prod['sku']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="py-3.5 px-3">
                            <span class="font-bold text-peacockGreen text-[13px]">₹<?= number_format((float)$prod['rental_rate_per_day'], 0) ?></span>
                            <span class="block text-[10px] font-medium text-slate-400"><?= formatRentalDurationLabel((int)$prod['rental_duration_days']) ?></span>
                        </td>
                        <td class="py-3.5 px-3 font-semibold text-slate-700">
                            ₹<?= number_format((float)$prod['security_deposit'], 0) ?>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <button type="button"
                                onclick="openUnitsModal(<?= (int)$prod['id'] ?>)"
                                title="View physical sets"
                                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md bg-teal-50 hover:bg-teal-100 text-peacockGreen font-semibold text-[11px] underline decoration-peacockGreen/50 underline-offset-2 transition cursor-pointer">
                                <?= $unitCount ?> <?= $unitCount === 1 ? 'Set' : 'Sets' ?>
                            </button>
                            <span class="block text-[10px] text-slate-400 mt-0.5"><?= (int)$prod['buffer_days'] ?>d buffer</span>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <div class="inline-flex items-center justify-center gap-2">
                                <button type="button"
                                    id="toggle-btn-<?= (int)$prod['id'] ?>"
                                    data-toggle-id="<?= (int)$prod['id'] ?>"
                                    data-status="<?= (int)$prod['is_active'] ?>"
                                    data-active-bg="bg-peacockGreen"
                                    data-active-text="text-peacockGreen"
                                    onclick="toggleProductStatus(<?= (int)$prod['id'] ?>)"
                                    title="<?= $prod['is_active'] ? 'Click to Deactivate' : 'Click to Activate' ?>"
                                    class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $prod['is_active'] ? 'bg-peacockGreen' : 'bg-slate-300' ?>">
                                    <span id="toggle-knob-<?= (int)$prod['id'] ?>"
                                        class="toggle-knob pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $prod['is_active'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                </button>
                                <span id="toggle-label-<?= (int)$prod['id'] ?>"
                                    class="toggle-label text-[11px] font-semibold w-10 text-left <?= $prod['is_active'] ? 'text-peacockGreen' : 'text-slate-400' ?>">
                                    <?= $prod['is_active'] ? 'Active' : 'Off' ?>
                                </span>
                            </div>
                        </td>
                        <td class="py-3.5 pl-3 pr-6 text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button"
                                    title="Edit Rental"
                                    onclick='openEditProductModal(<?= json_encode($prod, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                    class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                    </svg>
                                </button>
                                <button type="button"
                                    title="Delete Item"
                                    onclick="openDeleteProdModal(<?= (int)$prod['id'] ?>, '<?= htmlspecialchars(addslashes($prod['title'])) ?>')"
                                    class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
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

    <div id="rentalEmptyState" class="hidden py-12 px-4 text-center text-xs text-slate-400">
        No rental items match your search or filters.
    </div>

    <div id="rentalPaginationBar" class="px-4 sm:px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div id="rentalPageInfo" class="text-slate-500 font-medium">Showing 0–0 of 0</div>
        <div id="rentalPageButtons" class="flex flex-wrap items-center gap-1"></div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- TAB PANEL 2: SELLING                                                  -->
<!-- ===================================================================== -->
<div id="panelSale" class="<?= $activeCatalogTab === 'sale' ? '' : 'hidden' ?> bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
    <div class="px-4 sm:px-6 py-4 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between gap-2">
        <div class="flex items-center gap-2 text-xs text-slate-600 min-w-0">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
            <h2 class="text-sm sm:text-base font-bold text-peacockBlue truncate">Selling</h2>
            <span id="saleFilteredCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($sellingProducts) ?> items)</span>
        </div>

        <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
            <!-- MOBILE SEARCH ICON BUTTON (< lg) -->
            <button type="button" id="saleMobileSearchBtn" onclick="toggleMobileSearch('sale')"
                title="Search Selling Items"
                class="lg:hidden w-9 h-9 rounded-xl border border-sky-200 bg-white text-peacockBlue hover:bg-sky-50 grid place-items-center transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
            </button>

            <!-- MOBILE FILTER ICON BUTTON (< lg) -->
            <button type="button" id="saleMobileFilterBtn" onclick="openMobileFilterModal('sale')"
                title="Filter Selling Items"
                class="lg:hidden relative w-9 h-9 rounded-xl border border-sky-200 bg-white text-peacockBlue hover:bg-sky-50 grid place-items-center transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <span id="saleActiveFilterBadge"
                    class="hidden absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 rounded-full bg-peacockBlue text-white text-[9px] font-bold flex items-center justify-center">0</span>
            </button>

            <button type="button" onclick="openAddProductModal('sale')"
                class="inline-flex items-center gap-1.5 bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold px-3.5 sm:px-4 py-2.5 rounded-xl shadow-xs transition">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Selling</span>
            </button>
        </div>
    </div>

    <!-- MOBILE EXPANDABLE SEARCH BAR (< lg) -->
    <div id="saleMobileSearchBar" class="hidden lg:hidden px-4 py-2.5 bg-slate-50 border-b border-slate-200/80">
        <div class="relative flex items-center">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="saleMobileSearchField"
                oninput="syncMobileSearch('sale', this.value)"
                placeholder="Search selling title, SKU, style, colour..."
                class="w-full pl-9 pr-9 py-2 rounded-xl border border-slate-200 bg-white text-xs focus:outline-none focus:border-peacockBlue">
            <button type="button" onclick="closeMobileSearch('sale')"
                class="absolute right-2.5 w-6 h-6 rounded-lg text-slate-400 hover:text-slate-700 grid place-items-center text-xs font-bold">✕</button>
        </div>
    </div>

    <!-- DESKTOP FILTERS (UNCHANGED ON lg+, HIDDEN ON MOBILE) -->
    <div class="hidden lg:grid p-4 sm:px-6 bg-slate-50/60 border-b border-slate-100 lg:grid-cols-12 gap-2.5 text-xs">
        <div class="lg:col-span-3 relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="saleSearchInput" oninput="applyCatalogFilters('sale', true)"
                placeholder="Search title or SKU..."
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
        </div>

        <div class="lg:col-span-2">
            <select id="saleCatFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">All Categories</option>
                <?php foreach ($saleCategories as $sc): ?>
                    <option value="<?= (int)$sc['id'] ?>"><?= htmlspecialchars($sc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-2">
            <select id="saleJTypeFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">Jewellery Type</option>
                <?php foreach ($jewelleryTypes as $jt): ?>
                    <option value="<?= (int)$jt['id'] ?>"><?= htmlspecialchars($jt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="saleOccFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">Occasion</option>
                <?php foreach ($occasions as $oc): ?>
                    <option value="<?= (int)$oc['id'] ?>"><?= htmlspecialchars($oc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="saleStyleFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">Style</option>
                <?php foreach ($styleOptions as $stOpt): ?>
                    <option value="<?= htmlspecialchars($stOpt) ?>"><?= htmlspecialchars($stOpt) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="saleColourFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">Colour</option>
                <?php foreach ($colourOptions as $colOpt): ?>
                    <option value="<?= htmlspecialchars($colOpt['name']) ?>"><?= htmlspecialchars($colOpt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="saleStatusFilter" onchange="applyCatalogFilters('sale', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
                <option value="">Status</option>
                <option value="1">Active</option>
                <option value="0">Off</option>
            </select>
        </div>

        <div class="lg:col-span-1">
            <select id="salePerPage" onchange="applyCatalogFilters('sale', true)" title="Items per page"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockBlue">
                <option value="10" selected>Show 10</option>
                <option value="25">Show 25</option>
                <option value="50">Show 50</option>
                <option value="100">Show 100</option>
            </select>
        </div>
    </div>

    <!-- SELLING MOBILE — SINGLE ROW -->
    <div id="saleMobileList" class="md:hidden divide-y divide-slate-100">
        <?php foreach ($sellingProducts as $prod): ?>
            <div class="catalog-item-sale px-3 py-2.5 flex items-center gap-2.5 text-xs <?= $prod['is_active'] ? '' : 'bg-slate-50/60' ?>"
                data-id="<?= (int)$prod['id'] ?>"
                data-search="<?= htmlspecialchars(strtolower($prod['title'] . ' ' . $prod['sku'] . ' ' . $prod['style'] . ' ' . $prod['colour'])) ?>"
                data-cat="<?= (int)($prod['category_id'] ?? 0) ?>"
                data-jtype="<?= (int)($prod['jewellery_type_id'] ?? 0) ?>"
                data-occ="<?= (int)($prod['occasion_id'] ?? 0) ?>"
                data-style="<?= htmlspecialchars($prod['style']) ?>"
                data-colour="<?= htmlspecialchars($prod['colour']) ?>"
                data-status="<?= (int)$prod['is_active'] ?>">

                <!-- Image -->
                <?php if (!empty($prod['image_url'])): ?>
                    <img src="<?= htmlspecialchars($prod['image_url']) ?>" alt=""
                        class="w-10 h-10 rounded-lg object-cover border border-slate-200 shrink-0">
                <?php else: ?>
                    <div class="w-10 h-10 rounded-lg bg-sky-50 text-peacockBlue flex items-center justify-center font-bold text-[11px] shrink-0">SH</div>
                <?php endif; ?>

                <!-- Title + SKU + Price/Stock inline -->
                <div class="min-w-0 flex-1">
                    <div class="font-bold text-xs text-slate-800 truncate <?= $prod['is_active'] ? '' : 'line-through text-slate-400' ?>">
                        <?= htmlspecialchars($prod['title']) ?>
                    </div>
                    <div class="flex items-center gap-1.5 text-[10px] text-slate-500 truncate mt-0.5">
                        <span class="font-mono text-slate-400 shrink-0"><?= htmlspecialchars($prod['sku']) ?></span>
                        <span>•</span>
                        <strong class="text-peacockBlue shrink-0">₹<?= number_format((float)$prod['sale_price'], 0) ?></strong>
                        <span>•</span>
                        <span class="text-slate-600 font-semibold shrink-0"><?= (int)$prod['stock_qty'] ?> stock</span>
                    </div>
                </div>

                <!-- Status Toggle + Edit/Delete in the same row -->
                <div class="flex items-center gap-1.5 shrink-0">
                    <button type="button"
                        data-toggle-id="<?= (int)$prod['id'] ?>"
                        data-status="<?= (int)$prod['is_active'] ?>"
                        data-active-bg="bg-peacockBlue"
                        data-active-text="text-peacockBlue"
                        onclick="toggleProductStatus(<?= (int)$prod['id'] ?>)"
                        title="<?= $prod['is_active'] ? 'Active' : 'Off' ?>"
                        class="relative inline-flex h-4 w-7 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 <?= $prod['is_active'] ? 'bg-peacockBlue' : 'bg-slate-300' ?>">
                        <span class="toggle-knob pointer-events-none inline-block h-3 w-3 transform rounded-full bg-white shadow-2xs transition duration-200 <?= $prod['is_active'] ? 'translate-x-3' : 'translate-x-0' ?>"></span>
                    </button>

                    <button type="button" onclick='openEditProductModal(<?= json_encode($prod, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                        class="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                        </svg>
                    </button>

                    <button type="button" onclick="openDeleteProdModal(<?= (int)$prod['id'] ?>, '<?= htmlspecialchars(addslashes($prod['title'])) ?>')"
                        class="p-1.5 rounded-lg border border-red-100 bg-red-50/70 text-red-600">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- SELLING TABLE -->
    <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
            <thead>
                <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                    <th class="py-3.5 pl-6 pr-3">Item</th>
                    <th class="py-3.5 px-3">Selling Price</th>
                    <th class="py-3.5 px-3 text-center">Available Stock</th>
                    <th class="py-3.5 px-3 text-center">Status</th>
                    <th class="py-3.5 pl-3 pr-6 text-right">Actions</th>
                </tr>
            </thead>
            <tbody id="saleTableBody" class="divide-y divide-slate-100">
                <?php foreach ($sellingProducts as $prod): ?>
                    <tr id="prod-row-<?= (int)$prod['id'] ?>"
                        class="catalog-row-sale hover:bg-slate-50/80 transition <?= $prod['is_active'] ? '' : 'bg-slate-50/40' ?>"
                        data-id="<?= (int)$prod['id'] ?>"
                        data-search="<?= htmlspecialchars(strtolower($prod['title'] . ' ' . $prod['sku'] . ' ' . $prod['style'] . ' ' . $prod['colour'])) ?>"
                        data-cat="<?= (int)($prod['category_id'] ?? 0) ?>"
                        data-jtype="<?= (int)($prod['jewellery_type_id'] ?? 0) ?>"
                        data-occ="<?= (int)($prod['occasion_id'] ?? 0) ?>"
                        data-style="<?= htmlspecialchars($prod['style']) ?>"
                        data-colour="<?= htmlspecialchars($prod['colour']) ?>"
                        data-status="<?= (int)$prod['is_active'] ?>">
                        <td class="py-3.5 pl-6 pr-3">
                            <div class="flex items-center gap-3">
                                <?php if (!empty($prod['image_url'])): ?>
                                    <img src="<?= htmlspecialchars($prod['image_url']) ?>" alt=""
                                        class="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0">
                                <?php else: ?>
                                    <div class="w-11 h-11 rounded-xl bg-sky-50 text-peacockBlue flex items-center justify-center font-bold text-xs shrink-0">SH</div>
                                <?php endif; ?>
                                <div>
                                    <div id="prod-title-<?= (int)$prod['id'] ?>"
                                        class="font-semibold text-[13px] <?= $prod['is_active'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                        <?= htmlspecialchars($prod['title']) ?>
                                    </div>
                                    <div class="text-[11px] font-mono text-slate-400">SKU: <?= htmlspecialchars($prod['sku']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="py-3.5 px-3 font-bold text-peacockBlue">
                            ₹<?= number_format((float)$prod['sale_price'], 0) ?>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <span class="px-2.5 py-0.5 rounded-md bg-sky-50 text-peacockBlue font-semibold text-[11px]">
                                <?= (int)$prod['stock_qty'] ?> In Stock
                            </span>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <div class="inline-flex items-center justify-center gap-2">
                                <button type="button"
                                    id="toggle-btn-<?= (int)$prod['id'] ?>"
                                    data-toggle-id="<?= (int)$prod['id'] ?>"
                                    data-status="<?= (int)$prod['is_active'] ?>"
                                    data-active-bg="bg-peacockBlue"
                                    data-active-text="text-peacockBlue"
                                    onclick="toggleProductStatus(<?= (int)$prod['id'] ?>)"
                                    title="<?= $prod['is_active'] ? 'Click to Deactivate' : 'Click to Activate' ?>"
                                    class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $prod['is_active'] ? 'bg-peacockBlue' : 'bg-slate-300' ?>">
                                    <span id="toggle-knob-<?= (int)$prod['id'] ?>"
                                        class="toggle-knob pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $prod['is_active'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                </button>
                                <span id="toggle-label-<?= (int)$prod['id'] ?>"
                                    class="toggle-label text-[11px] font-semibold w-10 text-left <?= $prod['is_active'] ? 'text-peacockBlue' : 'text-slate-400' ?>">
                                    <?= $prod['is_active'] ? 'Active' : 'Off' ?>
                                </span>
                            </div>
                        </td>
                        <td class="py-3.5 pl-3 pr-6 text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button"
                                    title="Edit Selling Item"
                                    onclick='openEditProductModal(<?= json_encode($prod, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                    class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                    </svg>
                                </button>
                                <button type="button"
                                    title="Delete Item"
                                    onclick="openDeleteProdModal(<?= (int)$prod['id'] ?>, '<?= htmlspecialchars(addslashes($prod['title'])) ?>')"
                                    class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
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

    <div id="saleEmptyState" class="hidden py-12 px-4 text-center text-xs text-slate-400">
        No selling items match your search or filters.
    </div>

    <div id="salePaginationBar" class="px-4 sm:px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div id="salePageInfo" class="text-slate-500 font-medium">Showing 0–0 of 0</div>
        <div id="salePageButtons" class="flex flex-wrap items-center gap-1"></div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL 1: ADD ITEM                                               -->
<!-- ===================================================================== -->
<div id="addProductModal" class="hidden prod-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="prod-modal-content bg-white w-full max-w-2xl rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center shrink-0">
            <h3 id="addProdModalTitle" class="text-sm sm:text-base font-bold text-peacockBlue">Add Rental</h3>
            <button type="button" onclick="closeProdModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <form method="POST" enctype="multipart/form-data" onsubmit="return validateAndSyncForm('add')" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="listing_type" id="addListingType" value="rental">

            <!-- ROW 1: MAIN PHOTO + PARENT TITLE & SKU -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Main Photo</label>
                    <div id="addDropZone"
                        class="relative group border-2 border-dashed border-slate-300 hover:border-peacockBlue rounded-xl h-28 sm:h-[106px] text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                        <input type="file" name="product_image" id="addFileInput" accept="image/*" class="hidden">
                        <div id="addDropEmpty" class="px-3 py-2 flex sm:flex-col items-center justify-center gap-2.5 sm:gap-1">
                            <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockBlue shrink-0">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                </svg>
                            </div>
                            <div class="text-left sm:text-center">
                                <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockBlue underline">browse</span></p>
                                <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                            </div>
                        </div>
                        <div id="addDropPreview" class="hidden absolute inset-0">
                            <img id="addPreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                            <div class="absolute inset-x-0 bottom-0 py-1 px-2 bg-black/75 flex items-center justify-between text-[9px] text-white">
                                <span id="addImageSize" class="font-mono"></span>
                                <span>Tap to replace</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ROW 2 (2 FIELDS IN A ROW ON MOBILE): PARENT TITLE + SKU CODE -->
                <div class="grid grid-cols-2 sm:grid-cols-1 gap-2.5 sm:gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Parent Title *</label>
                        <input type="text" name="title" id="addProdTitleInput" oninput="renderUnitInputs('add')" required placeholder="Bridal Choker"
                            class="w-full border border-slate-200 rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">SKU Code *</label>
                        <input type="text" name="sku" id="addProdSkuInput" oninput="renderUnitInputs('add')" required placeholder="sho-kundan-01"
                            class="w-full border border-slate-200 rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>
            </div>
            <!-- ADDITIONAL IMAGES (GALLERY) -->
            <!-- ADDITIONAL IMAGES (GALLERY) -->
            <div id="addGalleryDropZone"
                class="bg-slate-50/80 border-2 border-dashed border-slate-300 hover:border-peacockBlue rounded-xl p-3 space-y-2.5 cursor-pointer transition">
                <div class="flex items-center justify-between">
                    <label class="font-semibold text-slate-700 text-[11px] pointer-events-none">Additional Images (Gallery)</label>
                    <label for="addGalleryInput" onclick="event.stopPropagation()"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:border-peacockBlue text-peacockBlue font-semibold text-[11px] cursor-pointer transition">
                        <span>+ Add Photos</span>
                    </label>
                    <input type="file" name="additional_images[]" id="addGalleryInput" accept="image/*" multiple
                        onchange="handleGalleryFilesSelect('add', this)" class="hidden">
                </div>
                <div id="addGalleryPreviewGrid" class="flex flex-wrap items-center gap-2 min-h-[38px]">
                    <div id="addGalleryEmptyHint" class="w-full py-1.5 flex items-center justify-center gap-2 text-[11px] text-slate-500">
                        <svg class="w-4 h-4 text-peacockBlue shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                        </svg>
                        <span>Drop multiple photos here or <span class="text-peacockBlue font-semibold underline">browse</span></span>
                    </div>
                </div>
            </div>
            <!-- ROW 3 & 4 (2 FIELDS PER ROW ON MOBILE): CATEGORY + TYPE | OCCASION + STYLE -->
            <div class="grid grid-cols-2 sm:grid-cols-2 gap-2.5 sm:gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Category *</label>
                    <div class="relative" id="addCatDropdownWrap">
                        <input type="hidden" name="category_id" id="addCategoryInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('addCatDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="addCatSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="addCatDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Type</label>
                    <div class="relative" id="addJTypeDropdownWrap">
                        <input type="hidden" name="jewellery_type_id" id="addJTypeInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('addJTypeDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="addJTypeSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="addJTypeDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Occasion</label>
                    <div class="relative" id="addOccDropdownWrap">
                        <input type="hidden" name="occasion_id" id="addOccasionInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('addOccDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="addOccSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="addOccDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Style</label>
                    <div class="relative" id="addStyleDropdownWrap">
                        <input type="hidden" name="style" id="addStyleInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('addStyleDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="addStyleSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="addStyleDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>
            </div>

            <!-- ROW 5: JEWELLERY COLOUR + WEIGHT (GM / KG) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 sm:gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Colour</label>
                    <div class="relative" id="addColourDropdownWrap">
                        <input type="hidden" name="colour" id="addColourInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('addColourDropdownMenu')"
                            class="w-full flex items-center justify-between gap-2 border border-slate-200 bg-white rounded-xl px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="addColourSelectedDisplay" class="flex items-center gap-2 min-w-0">
                                <span class="text-slate-400">-- Select Colour --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="addColourDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Weight</label>
                    <div class="flex rounded-xl border border-slate-200 bg-white overflow-hidden focus-within:border-peacockBlue">
                        <input type="number" step="0.001" min="0" name="weight_val" id="addWeightVal" placeholder="e.g. 125.5"
                            class="w-full px-3 py-2 text-xs focus:outline-none">
                        <select name="weight_unit" id="addWeightUnit"
                            class="border-l border-slate-200 bg-slate-50 px-2.5 py-2 text-xs font-semibold text-slate-700 focus:outline-none">
                            <option value="gm" selected>gm</option>
                            <option value="kg">kg</option>
                        </select>
                    </div>
                </div>
            </div>
            <!-- PRODUCT SEPARATE GST OVERRIDE -->
            <div class="bg-amber-50/60 border border-amber-200/80 rounded-xl p-3 space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                        <input type="checkbox" name="use_custom_gst" id="addUseCustomGst" value="1"
                            onchange="toggleCustomGstBox('add')"
                            class="w-4 h-4 rounded border-slate-300 text-peacockBlue focus:ring-peacockBlue">
                        <span class="font-semibold text-slate-800 text-xs">Apply Separate Product GST</span>
                    </label>
                    <span id="addGlobalGstBadge" class="text-[10px] font-semibold px-2 py-0.5 rounded-md bg-white border border-slate-200 text-slate-500">
                        Using Settings GST (<?= rtrim(rtrim(number_format($globalSettingsGst, 2), '0'), '.') ?>%)
                    </span>
                </div>
                <div id="addCustomGstInputWrap" class="hidden pt-1">
                    <label class="block font-semibold text-amber-900 text-[11px] mb-1">Product GST Rate (%) *</label>
                    <div class="relative max-w-[180px]">
                        <input type="number" step="0.01" min="0" max="100" name="custom_gst_percent" id="addCustomGstPercent"
                            placeholder="e.g. 5 or 12"
                            class="w-full border border-amber-300 bg-white rounded-xl pl-3 pr-7 py-1.5 text-xs font-semibold focus:outline-none focus:border-peacockBlue">
                        <span class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 font-bold text-xs">%</span>
                    </div>
                </div>
            </div>
            <!-- RENTAL PRICING & SETS (2 FIELDS PER ROW ON MOBILE) -->
            <div id="addRentalFields" class="bg-[#F4FBF9] p-3 sm:p-4 rounded-xl border border-teal-100 space-y-3">
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5 sm:gap-3">
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Package Rent (₹) *</label>
                        <input type="number" step="0.01" name="rental_rate_per_day" value="0"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Duration *</label>
                        <select id="addDurationPreset" onchange="handleDurationPreset('add')"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                            <option value="1">Per 1 Day</option>
                            <option value="3">3 Days</option>
                            <option value="7">1 Week (7d)</option>
                            <option value="custom">Custom...</option>
                        </select>
                        <input type="number" name="rental_duration_days" id="addDurationDays" value="1" min="1"
                            class="hidden mt-1.5 w-full border border-slate-200 bg-white rounded-xl px-2.5 py-1.5 text-xs focus:outline-none focus:border-peacockGreen"
                            placeholder="Days">
                    </div>
                    <div class="col-span-2 sm:col-span-1">
                        <label class="block font-semibold text-peacockGreen mb-1">Security Deposit (₹) *</label>
                        <input type="number" step="0.01" name="security_deposit" value="0"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2.5 sm:gap-3 pt-2 border-t border-teal-100/80">
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Physical Sets *</label>
                        <input type="number" name="stock_qty" id="addRentalStock" value="2" min="1" max="25"
                            oninput="renderUnitInputs('add')"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Buffer Days</label>
                        <input type="number" name="buffer_days" value="2" min="0"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div class="pt-2 border-t border-teal-100/80">
                    <div class="flex flex-wrap items-center justify-between gap-1 mb-2">
                        <span class="font-bold text-peacockGreen text-[11px]">Individual Physical Sets</span>
                        <span class="text-[10px] text-slate-400">Drop or tap photo box &amp; edit name</span>
                    </div>
                    <div id="addUnitRowsContainer" class="space-y-2"></div>
                </div>
            </div>

            <!-- SELLING PRICING & STOCK (2 FIELDS PER ROW ON MOBILE) -->
            <div id="addSaleFields" class="hidden grid grid-cols-2 gap-2.5 sm:gap-4 bg-[#F2F8FB] p-3 sm:p-4 rounded-xl border border-sky-100">
                <div>
                    <label class="block font-semibold text-peacockBlue mb-1">Selling Price (₹) *</label>
                    <input type="number" step="0.01" name="sale_price" value="0"
                        class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                </div>
                <div>
                    <label class="block font-semibold text-peacockBlue mb-1">Stock Qty *</label>
                    <input type="number" name="stock_qty" id="addSaleStock" value="5" min="0" disabled
                        class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <!-- DESCRIPTION -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Description / Set Contents</label>
                <div class="border border-slate-200 rounded-xl overflow-hidden focus-within:border-peacockBlue">
                    <div class="flex items-center gap-1 px-2 py-1 bg-slate-50 border-b border-slate-200">
                        <button type="button" onclick="execDescCmd('addDescEditor', 'bold')" title="Bold"
                            class="px-2 py-0.5 rounded hover:bg-white font-bold text-slate-700">B</button>
                        <button type="button" onclick="execDescCmd('addDescEditor', 'italic')" title="Italic"
                            class="px-2 py-0.5 rounded hover:bg-white italic font-serif text-slate-700">I</button>
                        <button type="button" onclick="execDescCmd('addDescEditor', 'underline')" title="Underline"
                            class="px-2 py-0.5 rounded hover:bg-white underline text-slate-700">U</button>
                        <span class="w-px h-3.5 bg-slate-200 mx-0.5"></span>
                        <button type="button" onclick="execDescCmd('addDescEditor', 'insertUnorderedList')" title="Bullet List"
                            class="px-2 py-0.5 rounded hover:bg-white text-slate-700">• List</button>
                        <button type="button" onclick="execDescCmd('addDescEditor', 'insertOrderedList')" title="Numbered List"
                            class="px-2 py-0.5 rounded hover:bg-white text-slate-700">1. List</button>
                        <button type="button" onclick="execDescCmd('addDescEditor', 'removeFormat')" title="Clear Formatting"
                            class="ml-auto px-2 py-0.5 rounded hover:bg-white text-[10px] text-slate-400 hover:text-slate-600">Clear</button>
                    </div>
                    <div id="addDescEditor" contenteditable="true"
                        data-placeholder="Includes choker necklace, matching jhumkas, maang tikka..."
                        class="min-h-[68px] max-h-32 overflow-y-auto px-3 py-2 text-xs text-slate-700 focus:outline-none empty:before:content-[attr(data-placeholder)] empty:before:text-slate-400"></div>
                    <input type="hidden" name="description" id="addDescHidden">
                </div>
            </div>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeProdModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="add_product" class="flex-1 sm:flex-none bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-6 py-2.5 rounded-xl transition">Save Item</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL 2: EDIT ITEM                                              -->
<!-- ===================================================================== -->
<div id="editProductModal" class="hidden prod-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="prod-modal-content bg-white w-full max-w-2xl rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center shrink-0">
            <h3 id="editProdModalTitle" class="text-sm sm:text-base font-bold text-peacockBlue">Edit Item</h3>
            <button type="button" onclick="closeProdModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <form method="POST" enctype="multipart/form-data" onsubmit="return validateAndSyncForm('edit')" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="product_id" id="editProdId">
            <input type="hidden" name="listing_type" id="editListingType">
            <input type="hidden" name="existing_image" id="editExistingImage">

            <!-- ROW 1: MAIN PHOTO + 2 FIELDS IN A ROW ON MOBILE (TITLE & SKU) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Main Photo</label>
                    <div id="editDropZone"
                        class="relative group border-2 border-dashed border-slate-300 hover:border-peacockBlue rounded-xl h-28 sm:h-[106px] text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                        <input type="file" name="product_image" id="editFileInput" accept="image/*" class="hidden">
                        <div id="editDropEmpty" class="px-3 py-2 flex sm:flex-col items-center justify-center gap-2.5 sm:gap-1">
                            <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockBlue shrink-0">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                </svg>
                            </div>
                            <div class="text-left sm:text-center">
                                <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockBlue underline">browse</span></p>
                                <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                            </div>
                        </div>
                        <div id="editDropPreview" class="hidden absolute inset-0">
                            <img id="editPreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                            <div class="absolute inset-x-0 bottom-0 py-1 px-2 bg-black/75 flex items-center justify-between text-[9px] text-white">
                                <span id="editImageSize" class="font-mono"></span>
                                <span>Tap to replace</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2 FIELDS IN A ROW ON MOBILE -->
                <div class="grid grid-cols-2 sm:grid-cols-1 gap-2.5 sm:gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Parent Title *</label>
                        <input type="text" name="title" id="editProdTitle" oninput="renderUnitInputs('edit')" required
                            class="w-full border border-slate-200 rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">SKU Code *</label>
                        <input type="text" name="sku" id="editProdSku" oninput="renderUnitInputs('edit')" required
                            class="w-full border border-slate-200 rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>
            </div>
            <!-- ADDITIONAL IMAGES (GALLERY) -->
            <div class="bg-slate-50/80 border border-slate-200/80 rounded-xl p-3 space-y-2">
                <input type="hidden" name="removed_gallery_ids" id="editRemovedGalleryIds" value="">
                <div class="flex items-center justify-between">
                    <label class="font-semibold text-slate-700 text-[11px]">Additional Images (Gallery)</label>
                    <label for="editGalleryInput"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:border-peacockBlue text-peacockBlue font-semibold text-[11px] cursor-pointer transition">
                        <span>+ Add Photos</span>
                    </label>
                    <input type="file" name="additional_images[]" id="editGalleryInput" accept="image/*" multiple
                        onchange="handleGalleryFilesSelect('edit', this)" class="hidden">
                </div>
                <div id="editGalleryPreviewGrid" class="flex flex-wrap gap-2">
                    <p id="editGalleryEmptyHint" class="text-[10px] text-slate-400">No additional photos.</p>
                </div>
            </div>
            <!-- ROW 2 & 3 (2 FIELDS PER ROW ON MOBILE): CATEGORY + TYPE | OCCASION + STYLE -->
            <div class="grid grid-cols-2 gap-2.5 sm:gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Category *</label>
                    <div class="relative" id="editCatDropdownWrap">
                        <input type="hidden" name="category_id" id="editCategoryInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('editCatDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="editCatSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="editCatDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Type</label>
                    <div class="relative" id="editJTypeDropdownWrap">
                        <input type="hidden" name="jewellery_type_id" id="editJTypeInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('editJTypeDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="editJTypeSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="editJTypeDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Occasion</label>
                    <div class="relative" id="editOccDropdownWrap">
                        <input type="hidden" name="occasion_id" id="editOccasionInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('editOccDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="editOccSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="editOccDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Style</label>
                    <div class="relative" id="editStyleDropdownWrap">
                        <input type="hidden" name="style" id="editStyleInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('editStyleDropdownMenu')"
                            class="w-full flex items-center justify-between gap-1.5 border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="editStyleSelectedDisplay" class="flex items-center gap-1.5 min-w-0 truncate">
                                <span class="text-slate-400 truncate">-- Select --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="editStyleDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>
            </div>

            <!-- ROW 4: JEWELLERY COLOUR + WEIGHT (GM / KG) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 sm:gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Colour</label>
                    <div class="relative" id="editColourDropdownWrap">
                        <input type="hidden" name="colour" id="editColourInput" value="">
                        <button type="button" onclick="toggleVisualDropdown('editColourDropdownMenu')"
                            class="w-full flex items-center justify-between gap-2 border border-slate-200 bg-white rounded-xl px-3 py-2 text-left hover:border-peacockBlue focus:outline-none">
                            <span id="editColourSelectedDisplay" class="flex items-center gap-2 min-w-0">
                                <span class="text-slate-400">-- Select Colour --</span>
                            </span>
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                        <div id="editColourDropdownMenu"
                            class="hidden absolute left-0 right-0 mt-1 max-h-52 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-xl z-30 p-1 space-y-0.5"></div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Weight</label>
                    <div class="flex rounded-xl border border-slate-200 bg-white overflow-hidden focus-within:border-peacockBlue">
                        <input type="number" step="0.001" min="0" name="weight_val" id="editWeightVal" placeholder="e.g. 125.5"
                            class="w-full px-3 py-2 text-xs focus:outline-none">
                        <select name="weight_unit" id="editWeightUnit"
                            class="border-l border-slate-200 bg-slate-50 px-2.5 py-2 text-xs font-semibold text-slate-700 focus:outline-none">
                            <option value="gm">gm</option>
                            <option value="kg">kg</option>
                        </select>
                    </div>
                </div>
            </div>
            <!-- PRODUCT SEPARATE GST OVERRIDE -->
            <div class="bg-amber-50/60 border border-amber-200/80 rounded-xl p-3 space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                        <input type="checkbox" name="use_custom_gst" id="editUseCustomGst" value="1"
                            onchange="toggleCustomGstBox('edit')"
                            class="w-4 h-4 rounded border-slate-300 text-peacockBlue focus:ring-peacockBlue">
                        <span class="font-semibold text-slate-800 text-xs">Apply Separate Product GST</span>
                    </label>
                    <span id="editGlobalGstBadge" class="text-[10px] font-semibold px-2 py-0.5 rounded-md bg-white border border-slate-200 text-slate-500">
                        Using Settings GST (<?= rtrim(rtrim(number_format($globalSettingsGst, 2), '0'), '.') ?>%)
                    </span>
                </div>
                <div id="editCustomGstInputWrap" class="hidden pt-1">
                    <label class="block font-semibold text-amber-900 text-[11px] mb-1">Product GST Rate (%) *</label>
                    <div class="relative max-w-[180px]">
                        <input type="number" step="0.01" min="0" max="100" name="custom_gst_percent" id="editCustomGstPercent"
                            placeholder="e.g. 5 or 12"
                            class="w-full border border-amber-300 bg-white rounded-xl pl-3 pr-7 py-1.5 text-xs font-semibold focus:outline-none focus:border-peacockBlue">
                        <span class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 font-bold text-xs">%</span>
                    </div>
                </div>
            </div>
            <!-- RENTAL PRICING & SETS (2 FIELDS PER ROW ON MOBILE) -->
            <div id="editRentalFields" class="bg-[#F4FBF9] p-3 sm:p-4 rounded-xl border border-teal-100 space-y-3">
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5 sm:gap-3">
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Package Rent (₹) *</label>
                        <input type="number" step="0.01" name="rental_rate_per_day" id="editRentalRate"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Duration *</label>
                        <select id="editDurationPreset" onchange="handleDurationPreset('edit')"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                            <option value="1">Per 1 Day</option>
                            <option value="3">3 Days</option>
                            <option value="7">1 Week (7d)</option>
                            <option value="custom">Custom...</option>
                        </select>
                        <input type="number" name="rental_duration_days" id="editDurationDays" value="1" min="1"
                            class="hidden mt-1.5 w-full border border-slate-200 bg-white rounded-xl px-2.5 py-1.5 text-xs focus:outline-none focus:border-peacockGreen"
                            placeholder="Days">
                    </div>
                    <div class="col-span-2 sm:col-span-1">
                        <label class="block font-semibold text-peacockGreen mb-1">Security Deposit (₹) *</label>
                        <input type="number" step="0.01" name="security_deposit" id="editSecurityDep"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2.5 sm:gap-3 pt-2 border-t border-teal-100/80">
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Physical Sets *</label>
                        <input type="number" name="stock_qty" id="editRentalStock" min="1" max="25"
                            oninput="renderUnitInputs('edit')"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                    <div>
                        <label class="block font-semibold text-peacockGreen mb-1">Buffer Days</label>
                        <input type="number" name="buffer_days" id="editBufferDays" min="0"
                            class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div class="pt-2 border-t border-teal-100/80">
                    <div class="flex flex-wrap items-center justify-between gap-1 mb-2">
                        <span class="font-bold text-peacockGreen text-[11px]">Individual Physical Sets</span>
                        <span class="text-[10px] text-slate-400">Edit name &amp; photo</span>
                    </div>
                    <div id="editUnitRowsContainer" class="space-y-2"></div>
                </div>
            </div>

            <!-- SELLING PRICING & STOCK (2 FIELDS PER ROW ON MOBILE) -->
            <div id="editSaleFields" class="hidden grid grid-cols-2 gap-2.5 sm:gap-4 bg-[#F2F8FB] p-3 sm:p-4 rounded-xl border border-sky-100">
                <div>
                    <label class="block font-semibold text-peacockBlue mb-1">Selling Price (₹) *</label>
                    <input type="number" step="0.01" name="sale_price" id="editSalePrice"
                        class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                </div>
                <div>
                    <label class="block font-semibold text-peacockBlue mb-1">Stock Qty *</label>
                    <input type="number" name="stock_qty" id="editSaleStock" min="0"
                        class="w-full border border-slate-200 bg-white rounded-xl px-2.5 sm:px-3 py-2 focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <!-- DESCRIPTION -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Description / Set Contents</label>
                <div class="border border-slate-200 rounded-xl overflow-hidden focus-within:border-peacockBlue">
                    <div class="flex items-center gap-1 px-2 py-1 bg-slate-50 border-b border-slate-200">
                        <button type="button" onclick="execDescCmd('editDescEditor', 'bold')" title="Bold"
                            class="px-2 py-0.5 rounded hover:bg-white font-bold text-slate-700">B</button>
                        <button type="button" onclick="execDescCmd('editDescEditor', 'italic')" title="Italic"
                            class="px-2 py-0.5 rounded hover:bg-white italic font-serif text-slate-700">I</button>
                        <button type="button" onclick="execDescCmd('editDescEditor', 'underline')" title="Underline"
                            class="px-2 py-0.5 rounded hover:bg-white underline text-slate-700">U</button>
                        <span class="w-px h-3.5 bg-slate-200 mx-0.5"></span>
                        <button type="button" onclick="execDescCmd('editDescEditor', 'insertUnorderedList')" title="Bullet List"
                            class="px-2 py-0.5 rounded hover:bg-white text-slate-700">• List</button>
                        <button type="button" onclick="execDescCmd('editDescEditor', 'insertOrderedList')" title="Numbered List"
                            class="px-2 py-0.5 rounded hover:bg-white text-slate-700">1. List</button>
                        <button type="button" onclick="execDescCmd('editDescEditor', 'removeFormat')" title="Clear Formatting"
                            class="ml-auto px-2 py-0.5 rounded hover:bg-white text-[10px] text-slate-400 hover:text-slate-600">Clear</button>
                    </div>
                    <div id="editDescEditor" contenteditable="true"
                        class="min-h-[68px] max-h-32 overflow-y-auto px-3 py-2 text-xs text-slate-700 focus:outline-none"></div>
                    <input type="hidden" name="description" id="editDescHidden">
                </div>
            </div>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeProdModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="edit_product" class="flex-1 sm:flex-none bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-6 py-2.5 rounded-xl transition">Update Item</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL 3: DELETE CONFIRMATION                                    -->
<!-- ===================================================================== -->
<div id="deleteProdModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 class="text-base font-bold text-slate-800">Delete Item?</h3>
        <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to permanently delete <strong id="delProdTitle" class="text-slate-800"></strong>?
        </p>

        <!-- Linked Rentals / Sales / Sets Warning Box -->
        <div id="delProdDepsBox" class="hidden mt-3.5 p-3 rounded-xl bg-amber-50 border border-amber-200 text-left text-xs text-amber-900">
            <div class="font-bold text-amber-800 mb-1">⚠️ Linked records will also be deleted:</div>
            <ul id="delProdDepsList" class="list-disc list-inside text-[11px] text-amber-800 space-y-0.5 pl-1"></ul>
        </div>

        <form method="POST" class="preserve-scroll mt-5 flex items-center justify-center gap-3 text-xs">
            <input type="hidden" name="product_id" id="delProdId">
            <button type="button" onclick="closeProdModals()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition">
                Cancel
            </button>
            <button type="submit" id="delProdSubmitBtn" name="delete_product"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 disabled:opacity-60 text-white font-semibold shadow-xs transition">
                Yes, Delete
            </button>
        </form>
    </div>
</div>

<!-- FLOATING TOAST CONTAINER -->
<div id="toastContainer" class="fixed top-24 right-4 sm:right-8 z-50 space-y-2 max-w-sm"></div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: PHYSICAL SETS / UNITS FOR A PRODUCT                      -->
<!-- ===================================================================== -->
<div id="unitsModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-2xl rounded-2xl shadow-2xl border border-slate-200 overflow-hidden my-auto">
        <div class="px-5 py-4 bg-[#F4FBF9] border-b border-teal-100 flex justify-between items-start gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <img id="unitsModalImg" src="" alt="" class="hidden w-12 h-12 rounded-xl object-cover border border-slate-200 shrink-0">
                <div class="min-w-0">
                    <h3 id="unitsModalTitle" class="text-sm font-bold text-peacockGreen truncate">Physical Sets</h3>
                    <p class="text-[11px] text-slate-500">
                        <span id="unitsModalSku" class="font-mono"></span>
                        &nbsp;•&nbsp;
                        <span id="unitsModalCount">0</span> sets
                    </p>
                </div>
            </div>
            <button type="button" onclick="closeUnitsModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div id="unitsModalBody" class="max-h-[60vh] overflow-y-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead class="sticky top-0 bg-slate-50 border-b border-slate-200 z-10">
                    <tr class="text-[10px] uppercase tracking-wider text-slate-400">
                        <th class="py-2.5 pl-3 pr-2 w-14">Image</th>
                        <th class="py-2.5 px-2">Set Name / Code</th>
                        <th class="py-2.5 px-2 text-center">Condition</th>
                        <th class="py-2.5 px-2 text-center">Cleanliness</th>
                    </tr>
                </thead>
                <tbody id="unitsModalRows">
                    <tr>
                        <td colspan="4" class="py-10 text-center text-slate-400">Loading…</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="px-5 py-3 bg-slate-50/70 border-t border-slate-100 flex justify-end">
            <button type="button" onclick="closeUnitsModal()"
                class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold text-xs hover:bg-white transition">
                Close
            </button>
        </div>
    </div>
</div>
<!-- ===================================================================== -->
<!-- POPUP MODAL: MOBILE FILTER DRAWER / POPUP                             -->
<!-- ===================================================================== -->
<div id="mobileFilterModal" class="hidden lg:hidden fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-xs p-0 sm:p-4">
    <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[85vh] flex flex-col">
        <div id="mobileFilterHeader" class="px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-peacockGreen" id="mobileFilterIcon" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                </svg>
                <h3 id="mobileFilterTitle" class="text-sm font-bold text-peacockGreen">Filter Rentals</h3>
            </div>
            <button type="button" onclick="closeMobileFilterModal()"
                class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 overflow-y-auto space-y-3 text-xs">
            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Category</label>
                    <select id="mFilterCat" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen"></select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Jewellery Type</label>
                    <select id="mFilterJType" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen"></select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Occasion</label>
                    <select id="mFilterOcc" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen"></select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Style</label>
                    <select id="mFilterStyle" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen"></select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Colour</label>
                    <select id="mFilterColour" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen"></select>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Status</label>
                    <select id="mFilterStatus" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                        <option value="">All Status</option>
                        <option value="1">Active</option>
                        <option value="0">Off</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Items Per Page</label>
                <select id="mFilterPerPage" class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                    <option value="10">Show 10</option>
                    <option value="25">Show 25</option>
                    <option value="50">Show 50</option>
                    <option value="100">Show 100</option>
                </select>
            </div>
        </div>

        <div class="px-4 py-3 bg-slate-50 border-t border-slate-100 flex items-center gap-2.5 text-xs">
            <button type="button" onclick="resetMobileFilters()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 font-semibold hover:bg-slate-100 transition">
                Reset All
            </button>
            <button type="button" id="mobileFilterApplyBtn" onclick="applyMobileFilters()"
                class="flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition">
                Apply Filters
            </button>
        </div>
    </div>
</div>
<style>
    #addDescEditor ul,
    #editDescEditor ul {
        list-style-type: disc;
        padding-left: 1.25rem;
    }

    #addDescEditor ol,
    #editDescEditor ol {
        list-style-type: decimal;
        padding-left: 1.25rem;
    }

    .colour-swatch-active {
        box-shadow: 0 0 0 2px #ffffff, 0 0 0 4px #063C37;
        transform: scale(1.12);
    }
</style>

<script>
    /* ============================================================
   SERVER DATA
   ============================================================ */
    const rentalCategories = <?= json_encode($rentalCategories) ?>;
    const saleCategories = <?= json_encode($saleCategories) ?>;
    const occasionsData = <?= json_encode($occasions) ?>;
    const jTypesData = <?= json_encode($jewelleryTypes) ?>;
    const stylesData = <?= json_encode($styleItems) ?>;
    const colourOptionsData = <?= json_encode($colourOptions) ?>;
    const globalSettingsGstRate = <?= json_encode((float)$globalSettingsGst) ?>;
    let galleryFileBuckets = {
        add: [],
        edit: []
    };

    function toggleCustomGstBox(prefix) {
        const chk = document.getElementById(prefix + 'UseCustomGst');
        const wrap = document.getElementById(prefix + 'CustomGstInputWrap');
        const badge = document.getElementById(prefix + 'GlobalGstBadge');
        if (!chk || !wrap || !badge) return;

        if (chk.checked) {
            wrap.classList.remove('hidden');
            badge.textContent = 'Settings GST Ignored';
            badge.className = 'text-[10px] font-semibold px-2 py-0.5 rounded-md bg-amber-100 border border-amber-300 text-amber-900';
        } else {
            wrap.classList.add('hidden');
            badge.textContent = `Using Settings GST (${globalSettingsGstRate}%)`;
            badge.className = 'text-[10px] font-semibold px-2 py-0.5 rounded-md bg-white border border-slate-200 text-slate-500';
        }
    }

    function addGalleryFiles(prefix, fileList) {
        Array.from(fileList || []).forEach(file => {
            if (file.type && file.type.startsWith('image/')) {
                galleryFileBuckets[prefix].push(file);
            }
        });
        syncGalleryFileInput(prefix);
        renderNewGalleryPreviews(prefix);
    }

    function handleGalleryFilesSelect(prefix, inputEl) {
        addGalleryFiles(prefix, inputEl.files);
    }

    function bindGalleryDrop(prefix) {
        const zone = document.getElementById(prefix + 'GalleryDropZone');
        const input = document.getElementById(prefix + 'GalleryInput');
        if (!zone || !input) return;

        input.addEventListener('click', e => e.stopPropagation());
        zone.addEventListener('click', e => {
            if (e.target.closest('button')) return;
            input.click();
        });

        ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, e => {
            e.preventDefault();
            zone.classList.add('border-peacockBlue', 'bg-sky-50/60');
        }));

        ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, e => {
            e.preventDefault();
            zone.classList.remove('border-peacockBlue', 'bg-sky-50/60');
        }));

        zone.addEventListener('drop', e => {
            if (e.dataTransfer?.files?.length) {
                addGalleryFiles(prefix, e.dataTransfer.files);
            }
        });
    }

    function syncGalleryFileInput(prefix) {
        const inputEl = document.getElementById(prefix + 'GalleryInput');
        if (!inputEl) return;
        const dt = new DataTransfer();
        galleryFileBuckets[prefix].forEach(f => dt.items.add(f));
        inputEl.files = dt.files;
    }

    function removeNewGalleryFile(prefix, index) {
        galleryFileBuckets[prefix].splice(index, 1);
        syncGalleryFileInput(prefix);
        renderNewGalleryPreviews(prefix);
    }

    function removeExistingGalleryImage(imgId, btnEl) {
        const hidden = document.getElementById('editRemovedGalleryIds');
        if (hidden) {
            const ids = hidden.value ? hidden.value.split(',') : [];
            if (!ids.includes(String(imgId))) ids.push(String(imgId));
            hidden.value = ids.join(',');
        }
        btnEl.closest('.existing-gallery-thumb')?.remove();
        checkGalleryEmptyHint('edit');
    }

    function checkGalleryEmptyHint(prefix) {
        const grid = document.getElementById(prefix + 'GalleryPreviewGrid');
        const hint = document.getElementById(prefix + 'GalleryEmptyHint');
        if (!grid || !hint) return;
        const hasThumbs = grid.querySelectorAll('.existing-gallery-thumb, .new-gallery-thumb').length > 0;
        hint.classList.toggle('hidden', hasThumbs);
    }

    function renderNewGalleryPreviews(prefix) {
        const grid = document.getElementById(prefix + 'GalleryPreviewGrid');
        if (!grid) return;

        grid.querySelectorAll('.new-gallery-thumb').forEach(el => el.remove());

        galleryFileBuckets[prefix].forEach((file, idx) => {
            const url = URL.createObjectURL(file);
            const card = document.createElement('div');
            card.className = 'new-gallery-thumb relative w-14 h-14 rounded-xl border border-slate-200 bg-white overflow-hidden';
            card.innerHTML = `
                <img src="${url}" class="w-full h-full object-cover" alt="">
                <button type="button" onclick="removeNewGalleryFile('${prefix}', ${idx})"
                    title="Remove photo"
                    class="absolute top-0.5 right-0.5 w-4 h-4 rounded-full bg-red-600 text-white text-[10px] leading-none flex items-center justify-center shadow">✕</button>
            `;
            grid.appendChild(card);
        });

        checkGalleryEmptyHint(prefix);
    }

    function renderExistingGalleryImages(galleryArr) {
        const grid = document.getElementById('editGalleryPreviewGrid');
        if (!grid) return;
        grid.querySelectorAll('.existing-gallery-thumb, .new-gallery-thumb').forEach(el => el.remove());

        (galleryArr || []).forEach(item => {
            const card = document.createElement('div');
            card.className = 'existing-gallery-thumb relative w-14 h-14 rounded-xl border border-slate-200 bg-white overflow-hidden';
            card.innerHTML = `
                <img src="${item.image_url}" class="w-full h-full object-cover" alt="">
                <button type="button" onclick="removeExistingGalleryImage(${item.id}, this)"
                    title="Delete saved photo"
                    class="absolute top-0.5 right-0.5 w-4 h-4 rounded-full bg-red-600 text-white text-[10px] leading-none flex items-center justify-center shadow">✕</button>
            `;
            grid.appendChild(card);
        });

        checkGalleryEmptyHint('edit');
    }
    /* ============================================================
       COLOUR VISUAL DROPDOWN (swatch shown inside the list)
    ============================================================ */
    function buildColourDropdown(menuId, inputId, displayId) {
        const menu = document.getElementById(menuId);
        if (!menu) return;
        menu.innerHTML = colourOptionsData.map((c, i) => {
            const isMulti = (c.hex || '').toString().toLowerCase().startsWith('conic');
            const bgStyle = isMulti ?
                `background: ${c.hex};` :
                `background: ${c.hex};`;
            return `
        <button type="button" onclick="pickColour('${menuId}','${inputId}','${displayId}',${i})"
                class="w-full flex items-center gap-2 px-2 py-1.5 rounded-lg hover:bg-slate-50 text-left text-xs">
            <span class="w-5 h-5 rounded-full shrink-0 border" style="${bgStyle} border-color:${c.border};"></span>
            <span class="text-slate-700 font-medium truncate">${c.name}</span>
        </button>`;
        }).join('');
    }

    function pickColour(menuId, inputId, displayId, idx) {
        const c = colourOptionsData[idx];
        if (!c) return;
        document.getElementById(inputId).value = c.name;
        document.getElementById(displayId).innerHTML =
            `<span class="w-5 h-5 rounded-full shrink-0 border" style="background:${c.hex}; border-color:${c.border};"></span>` +
            `<span class="text-slate-700 font-medium truncate">${c.name}</span>`;
        document.getElementById(menuId).classList.add('hidden');
    }

    function setColourSelection(prefix, name) {
        const input = document.getElementById(prefix + 'ColourInput');
        const display = document.getElementById(prefix + 'ColourSelectedDisplay');
        if (!input || !display) return;
        input.value = name || '';
        if (!name) {
            display.innerHTML = '<span class="text-slate-400">-- Select Colour --</span>';
            return;
        }
        const found = colourOptionsData.find(c => c.name === name);
        const hex = found ? found.hex : '#94a3b8';
        const border = found ? found.border : '#cbd5e1';
        display.innerHTML =
            `<span class="w-5 h-5 rounded-full shrink-0 border" style="background:${hex}; border-color:${border};"></span>` +
            `<span class="text-slate-700 font-medium truncate">${name}${found ? '' : ' (legacy)'}</span>`;
    }

    /* ============================================================
       COLOUR DROPDOWN — live swatch preview  (FIXED)
       ============================================================ */
    function updateColourSelectPreview(prefix) {
        const select = document.getElementById(prefix + 'ColourInput');
        const swatch = document.getElementById(prefix + 'ColourSelectSwatch');
        if (!select || !swatch) return;

        const opt = select.options[select.selectedIndex];
        const hex = opt?.dataset?.hex || '';
        const border = opt?.dataset?.border || '';

        if (!select.value || !hex) {
            swatch.style.background = '#e2e8f0';
            swatch.style.borderColor = '#cbd5e1';
        } else {
            swatch.style.background = hex;
            swatch.style.borderColor = border || '#cbd5e1';
        }
    }

    /* Back-compat shim — some old code may call this */
    function selectJewelleryColour(prefix, colourName) {
        const select = document.getElementById(prefix + 'ColourInput');
        if (select) {
            select.value = colourName || '';
            updateColourSelectPreview(prefix);
        }
    }

    /* ============================================================
       PHYSICAL UNITS POPUP  (FIXED)
       ============================================================ */
    function openUnitsModal(productId) {
        const modal = document.getElementById('unitsModal');
        const rows = document.getElementById('unitsModalRows');
        if (!modal || !rows) return;

        rows.innerHTML = '<tr><td colspan="4" class="py-10 text-center text-slate-400">Loading…</td></tr>';
        modal.classList.remove('hidden');

        const fd = new FormData();
        fd.append('ajax_get_units', '1');
        fd.append('product_id', productId);

        fetch('products.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                if (!data.ok) {
                    rows.innerHTML = '<tr><td colspan="4" class="py-10 text-center text-rose-500">' +
                        (data.message || 'Failed to load units.') + '</td></tr>';
                    return;
                }
                document.getElementById('unitsModalTitle').textContent = data.title || 'Physical Sets';
                document.getElementById('unitsModalSku').textContent = data.sku || '';
                document.getElementById('unitsModalCount').textContent = data.unit_count || 0;

                const imgEl = document.getElementById('unitsModalImg');
                if (data.image) {
                    imgEl.src = data.image;
                    imgEl.classList.remove('hidden');
                } else {
                    imgEl.classList.add('hidden');
                }

                rows.innerHTML = data.html || '<tr><td colspan="4" class="py-10 text-center text-slate-400">No sets recorded.</td></tr>';
            })
            .catch(() => {
                rows.innerHTML = '<tr><td colspan="4" class="py-10 text-center text-rose-500">Network error. Please try again.</td></tr>';
            });
    }

    function closeUnitsModal() {
        const m = document.getElementById('unitsModal');
        if (m) m.classList.add('hidden');
    }

    /* ============================================================
           TAB SWITCHER (MATCHING SOFT GRAY TRACK + WHITE ACTIVE PILL)
           ============================================================ */
    function switchCatalogTab(tab) {
        const isRental = tab === 'rental';
        document.getElementById('panelRental').classList.toggle('hidden', !isRental);
        document.getElementById('panelSale').classList.toggle('hidden', isRental);

        const rBtn = document.getElementById('tabBtnRental');
        const sBtn = document.getElementById('tabBtnSale');

        if (isRental) {
            rBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all bg-white text-peacockGreen shadow-sm';
            sBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all text-slate-600 hover:text-peacockBlue';
        } else {
            sBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all bg-white text-peacockBlue shadow-sm';
            rBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all text-slate-600 hover:text-peacockGreen';
        }
    }

    /* ============================================================
       VISUAL DROPDOWN HELPERS
       ============================================================ */
    function toggleVisualDropdown(menuId) {
        document.querySelectorAll('[id$="DropdownMenu"]').forEach(el => {
            if (el.id !== menuId) el.classList.add('hidden');
        });
        document.getElementById(menuId)?.classList.toggle('hidden');
    }

    document.addEventListener('click', e => {
        if (!e.target.closest('[id$="DropdownWrap"]')) {
            document.querySelectorAll('[id$="DropdownMenu"]').forEach(el => el.classList.add('hidden'));
        }
    });

    /* ============================================================
       FILTERS + PAGINATION
       ============================================================ */
    const filterState = {
        rental: {
            page: 1
        },
        sale: {
            page: 1
        }
    };

    function applyCatalogFilters(type, resetPage) {
        if (resetPage) filterState[type].page = 1;

        const isRental = type === 'rental';
        const container = isRental ? document.getElementById('panelRental') : document.getElementById('panelSale');
        if (!container) return;

        const search = (document.getElementById(isRental ? 'rentalSearchInput' : 'saleSearchInput')?.value || '').toLowerCase().trim();
        const cat = document.getElementById(isRental ? 'rentalCatFilter' : 'saleCatFilter')?.value || '';
        const jtype = document.getElementById(isRental ? 'rentalJTypeFilter' : 'saleJTypeFilter')?.value || '';
        const occ = document.getElementById(isRental ? 'rentalOccFilter' : 'saleOccFilter')?.value || '';
        const style = document.getElementById(isRental ? 'rentalStyleFilter' : 'saleStyleFilter')?.value || '';
        const colour = document.getElementById(isRental ? 'rentalColourFilter' : 'saleColourFilter')?.value || '';
        const status = document.getElementById(isRental ? 'rentalStatusFilter' : 'saleStatusFilter')?.value || '';
        const perPage = parseInt(document.getElementById(isRental ? 'rentalPerPage' : 'salePerPage')?.value || '10', 10);

        const items = container.querySelectorAll(isRental ? '.catalog-row-rental, .catalog-item-rental' : '.catalog-row-sale, .catalog-item-sale');
        let visible = [];

        items.forEach(item => {
            const matches =
                (!search || (item.dataset.search || '').includes(search)) &&
                (!cat || item.dataset.cat === cat) &&
                (!jtype || item.dataset.jtype === jtype) &&
                (!occ || item.dataset.occ === occ) &&
                (!style || item.dataset.style === style) &&
                (!colour || item.dataset.colour === colour) &&
                (status === '' || item.dataset.status === status);

            item.classList.toggle('hidden', !matches);
            if (matches) visible.push(item);
        });

        const total = visible.length;
        const maxPage = Math.max(1, Math.ceil(total / perPage));
        if (filterState[type].page > maxPage) filterState[type].page = maxPage;

        const page = filterState[type].page;
        const start = (page - 1) * perPage;
        const end = start + perPage;

        visible.forEach((item, i) => {
            item.style.display = (i >= start && i < end) ? '' : 'none';
        });

        const infoId = isRental ? 'rentalPageInfo' : 'salePageInfo';
        const btnId = isRental ? 'rentalPageButtons' : 'salePageButtons';
        const cntId = isRental ? 'rentalFilteredCount' : 'saleFilteredCount';
        const emptyId = isRental ? 'rentalEmptyState' : 'saleEmptyState';

        document.getElementById(cntId).textContent = '(' + total + ' items)';
        document.getElementById(infoId).textContent = total === 0 ?
            'Showing 0–0 of 0' :
            `Showing ${start + 1}–${Math.min(end, total)} of ${total}`;

        const empty = document.getElementById(emptyId);
        if (empty) empty.classList.toggle('hidden', total > 0);

        const btnWrap = document.getElementById(btnId);
        if (!btnWrap) return;
        btnWrap.innerHTML = '';

        const activeClass = isRental ? 'bg-peacockGreen text-white border-peacockGreen' : 'bg-peacockBlue text-white border-peacockBlue';

        for (let p = 1; p <= maxPage; p++) {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = p;
            b.className = `min-w-[28px] px-2 py-1 rounded-lg border text-xs font-semibold ${p === page ? activeClass : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'}`;
            b.onclick = () => {
                filterState[type].page = p;
                applyCatalogFilters(type, false);
            };
            btnWrap.appendChild(b);
        }
    }

    /* ============================================================
       TOGGLE PRODUCT STATUS
       ============================================================ */
    async function toggleProductStatus(id) {
        const btns = document.querySelectorAll(`[data-toggle-id="${id}"]`);
        if (!btns.length) return;

        const firstBtn = btns[0];
        const cur = parseInt(firstBtn.dataset.status, 10);
        const next = cur === 1 ? 0 : 1;
        const activeBg = firstBtn.dataset.activeBg || 'bg-peacockGreen';
        const activeText = firstBtn.dataset.activeText || 'text-peacockGreen';

        const fd = new FormData();
        fd.append('ajax_toggle', '1');
        fd.append('product_id', id);
        fd.append('new_status', next);

        try {
            const res = await fetch('products.php', {
                method: 'POST',
                body: fd
            });
            const data = await res.json();
            if (!data.ok) return;

            btns.forEach(btn => {
                btn.dataset.status = next;
                const knob = btn.querySelector('.toggle-knob');
                const isMobile = btn.classList.contains('w-7');
                if (next === 1) {
                    btn.classList.remove('bg-slate-300');
                    btn.classList.add(activeBg);
                    knob?.classList.remove('translate-x-0');
                    knob?.classList.add(isMobile ? 'translate-x-3' : 'translate-x-4');
                } else {
                    btn.classList.remove(activeBg);
                    btn.classList.add('bg-slate-300');
                    knob?.classList.remove(isMobile ? 'translate-x-3' : 'translate-x-4');
                    knob?.classList.add('translate-x-0');
                }
            });

            const lbl = document.getElementById('toggle-label-' + id);
            const name = document.getElementById('prod-title-' + id);
            const row = document.getElementById('prod-row-' + id);

            if (lbl) {
                lbl.textContent = next === 1 ? 'Active' : 'Off';
                lbl.classList.toggle(activeText, next === 1);
                lbl.classList.toggle('text-slate-400', next !== 1);
            }
            if (name) {
                name.classList.toggle('text-slate-800', next === 1);
                name.classList.toggle('text-slate-400', next !== 1);
                name.classList.toggle('line-through', next !== 1);
            }
            if (row) row.classList.toggle('bg-slate-50/40', next !== 1);

            showToast(data.message, data.type);
        } catch (e) {}
    }

    /* ============================================================
       ADD / EDIT / DELETE MODAL OPENERS
       ============================================================ */
    function openAddProductModal(type) {
        const isSale = type === 'sale';

        document.getElementById('addListingType').value = type;
        document.getElementById('addProdModalTitle').textContent = isSale ? 'Add Selling Item' : 'Add Rental';

        document.getElementById('addRentalFields').classList.toggle('hidden', isSale);
        document.getElementById('addSaleFields').classList.toggle('hidden', !isSale);

        const rentalStock = document.getElementById('addRentalStock');
        const saleStock = document.getElementById('addSaleStock');
        if (rentalStock) rentalStock.disabled = isSale;
        if (saleStock) saleStock.disabled = !isSale;

        // reset
        document.getElementById('addProdTitleInput').value = '';
        document.getElementById('addProdSkuInput').value = '';
        document.getElementById('addWeightVal').value = '';
        document.getElementById('addWeightUnit').value = 'gm';
        document.getElementById('addColourInput').value = '';
        document.getElementById('addColourSelectedDisplay').innerHTML = '<span class="text-slate-400">-- Select Colour --</span>';
        buildColourDropdown('addColourDropdownMenu', 'addColourInput', 'addColourSelectedDisplay');
        document.getElementById('addStyleInput').value = '';
        document.getElementById('addCategoryInput').value = '';
        document.getElementById('addJTypeInput').value = '';
        document.getElementById('addOccasionInput').value = '';
        document.getElementById('addCatSelectedDisplay').innerHTML = '<span class="text-slate-400">-- Select --</span>';
        document.getElementById('addJTypeSelectedDisplay').innerHTML = '<span class="text-slate-400">-- Select --</span>';
        document.getElementById('addOccSelectedDisplay').innerHTML = '<span class="text-slate-400">-- Select --</span>';
        document.getElementById('addStyleSelectedDisplay').innerHTML = '<span class="text-slate-400">-- Select --</span>';
        document.getElementById('addUnitRowsContainer').innerHTML = '';
        document.getElementById('addDescEditor').innerHTML = '';

        buildDropdownMenu('addCatDropdownMenu', isSale ? saleCategories : rentalCategories, 'addCategoryInput', 'addCatSelectedDisplay');
        buildDropdownMenu('addJTypeDropdownMenu', jTypesData, 'addJTypeInput', 'addJTypeSelectedDisplay');
        buildDropdownMenu('addOccDropdownMenu', occasionsData, 'addOccasionInput', 'addOccSelectedDisplay');
        buildDropdownMenu('addStyleDropdownMenu', stylesData, 'addStyleInput', 'addStyleSelectedDisplay');
        document.getElementById('addFileInput').value = '';
        document.getElementById('addPreviewImg').src = '';
        document.getElementById('addDropPreview').classList.add('hidden');
        document.getElementById('addDropEmpty').classList.remove('hidden');
        const addSz = document.getElementById('addImageSize');
        if (addSz) addSz.textContent = '';
        galleryFileBuckets.add = [];
        syncGalleryFileInput('add');
        renderNewGalleryPreviews('add');
        document.getElementById('addUseCustomGst').checked = false;
        document.getElementById('addCustomGstPercent').value = '';
        toggleCustomGstBox('add');
        if (!isSale) renderUnitInputs('add');

        document.getElementById('addProductModal').classList.remove('hidden');
    }

    function buildDropdownMenu(menuId, data, inputId, displayId) {
        const menu = document.getElementById(menuId);
        if (!menu) return;
        menu.innerHTML = data.map(item => `
        <button type="button" onclick="pickDropdownItem('${menuId}','${inputId}','${displayId}','${item.id}','${(item.name || '').replace(/'/g, "\\'")}','${item.image || ''}')"
            class="w-full flex items-center gap-2 px-2 py-1.5 rounded-lg hover:bg-slate-50 text-left text-xs">
            ${item.image
                ? `<img src="${item.image}" class="w-6 h-6 rounded-md object-cover border border-slate-200">`
                : `<div class="w-6 h-6 rounded-md bg-slate-100 border border-slate-200"></div>`}
            <span class="text-slate-700 font-medium truncate">${item.name}</span>
        </button>`).join('');
    }

    function pickDropdownItem(menuId, inputId, displayId, id, name, image) {
        document.getElementById(inputId).value = id;
        document.getElementById(displayId).innerHTML = image ?
            `<img src="${image}" class="w-5 h-5 rounded-md object-cover border border-slate-200"><span class="text-slate-700 font-medium truncate">${name}</span>` :
            `<span class="text-slate-700 font-medium truncate">${name}</span>`;
        document.getElementById(menuId).classList.add('hidden');
    }

    function openEditProductModal(prod) {
        if (!prod) return;
        const isSale = prod.listing_type === 'sale';

        document.getElementById('editProdModalTitle').textContent = isSale ? 'Edit Selling Item' : 'Edit Rental';
        document.getElementById('editProdId').value = prod.id;
        document.getElementById('editListingType').value = prod.listing_type || 'rental';
        document.getElementById('editExistingImage').value = prod.image_url || '';
        document.getElementById('editProdTitle').value = prod.title || '';
        document.getElementById('editProdSku').value = prod.sku || '';
        document.getElementById('editWeightVal').value = (prod.weight_val !== null && prod.weight_val !== undefined && prod.weight_val !== '') ? prod.weight_val : '';
        document.getElementById('editWeightUnit').value = prod.weight_unit === 'kg' ? 'kg' : 'gm';
        document.getElementById('editRentalRate').value = prod.rental_rate_per_day || 0;
        document.getElementById('editSecurityDep').value = prod.security_deposit || 0;
        document.getElementById('editRentalStock').value = prod.stock_qty || 1;
        document.getElementById('editBufferDays').value = prod.buffer_days || 2;
        document.getElementById('editSalePrice').value = prod.sale_price || 0;
        document.getElementById('editSaleStock').value = prod.stock_qty || 0;
        document.getElementById('editDescEditor').innerHTML = prod.description || '';
        document.getElementById('editDescHidden').value = prod.description || '';

        // duration preset sync
        const dur = parseInt(prod.rental_duration_days || 1, 10);
        const preset = document.getElementById('editDurationPreset');
        if (['1', '3', '7'].includes(String(dur))) {
            preset.value = String(dur);
            document.getElementById('editDurationDays').classList.add('hidden');
        } else {
            preset.value = 'custom';
            document.getElementById('editDurationDays').classList.remove('hidden');
            document.getElementById('editDurationDays').value = dur;
        }

        // style — visual dropdown with image
        const stObj = stylesData.find(s => String(s.name).toLowerCase() === String(prod.style || '').toLowerCase());
        document.getElementById('editStyleInput').value = prod.style || '';
        document.getElementById('editStyleSelectedDisplay').innerHTML = prod.style ?
            (stObj && stObj.image ?
                `<img src="${stObj.image}" class="w-5 h-5 rounded-md object-cover border border-slate-200"><span class="text-slate-700 font-medium truncate">${prod.style}</span>` :
                `<span class="text-slate-700 font-medium truncate">${prod.style}</span>`) :
            '<span class="text-slate-400">-- Select --</span>';

        // colour — visual dropdown with swatch
        buildColourDropdown('editColourDropdownMenu', 'editColourInput', 'editColourSelectedDisplay');
        setColourSelection('edit', prod.colour || '');

        // category / jtype / occasion — set display
        const cats = isSale ? saleCategories : rentalCategories;
        const cat = cats.find(c => String(c.id) === String(prod.category_id));
        document.getElementById('editCategoryInput').value = prod.category_id || '';
        document.getElementById('editCatSelectedDisplay').innerHTML = cat ?
            (cat.image ?
                `<img src="${cat.image}" class="w-5 h-5 rounded-md object-cover border border-slate-200"><span class="text-slate-700 font-medium truncate">${cat.name}</span>` :
                `<span class="text-slate-700 font-medium truncate">${cat.name}</span>`) :
            '<span class="text-slate-400">-- Select --</span>';

        const jt = jTypesData.find(c => String(c.id) === String(prod.jewellery_type_id));
        document.getElementById('editJTypeInput').value = prod.jewellery_type_id || '';
        document.getElementById('editJTypeSelectedDisplay').innerHTML = jt ?
            (jt.image ?
                `<img src="${jt.image}" class="w-5 h-5 rounded-md object-cover border border-slate-200"><span class="text-slate-700 font-medium truncate">${jt.name}</span>` :
                `<span class="text-slate-700 font-medium truncate">${jt.name}</span>`) :
            '<span class="text-slate-400">-- Select --</span>';

        const oc = occasionsData.find(c => String(c.id) === String(prod.occasion_id));
        document.getElementById('editOccasionInput').value = prod.occasion_id || '';
        document.getElementById('editOccSelectedDisplay').innerHTML = oc ?
            (oc.image ?
                `<img src="${oc.image}" class="w-5 h-5 rounded-md object-cover border border-slate-200"><span class="text-slate-700 font-medium truncate">${oc.name}</span>` :
                `<span class="text-slate-700 font-medium truncate">${oc.name}</span>`) :
            '<span class="text-slate-400">-- Select --</span>';

        // main image preview
        document.getElementById('editFileInput').value = '';
        if (prod.image_url) {
            document.getElementById('editPreviewImg').src = prod.image_url;
            document.getElementById('editDropPreview').classList.remove('hidden');
            document.getElementById('editDropEmpty').classList.add('hidden');
            const sz = document.getElementById('editImageSize');
            if (sz) sz.textContent = 'Existing Image';
        } else {
            document.getElementById('editPreviewImg').src = '';
            document.getElementById('editDropPreview').classList.add('hidden');
            document.getElementById('editDropEmpty').classList.remove('hidden');
            const sz = document.getElementById('editImageSize');
            if (sz) sz.textContent = '';
        }

        // toggle rental / sale field blocks & disable inactive stock_qty input
        document.getElementById('editRentalFields').classList.toggle('hidden', isSale);
        document.getElementById('editSaleFields').classList.toggle('hidden', !isSale);
        document.getElementById('editRentalStock').disabled = isSale;
        document.getElementById('editSaleStock').disabled = !isSale;

        // physical sets with image thumbnails
        document.getElementById('editUnitRowsContainer').innerHTML = '';
        if (!isSale) {
            renderUnitInputs('edit', prod.units || []);
        }

        // build menus
        buildDropdownMenu('editCatDropdownMenu', cats, 'editCategoryInput', 'editCatSelectedDisplay');
        buildDropdownMenu('editJTypeDropdownMenu', jTypesData, 'editJTypeInput', 'editJTypeSelectedDisplay');
        buildDropdownMenu('editOccDropdownMenu', occasionsData, 'editOccasionInput', 'editOccSelectedDisplay');
        buildDropdownMenu('editStyleDropdownMenu', stylesData, 'editStyleInput', 'editStyleSelectedDisplay');
        galleryFileBuckets.edit = [];
        syncGalleryFileInput('edit');
        document.getElementById('editRemovedGalleryIds').value = '';
        renderExistingGalleryImages(prod.gallery || []);

        const hasCustomGst = parseInt(prod.use_custom_gst || 0, 10) === 1;
        document.getElementById('editUseCustomGst').checked = hasCustomGst;
        document.getElementById('editCustomGstPercent').value = (hasCustomGst && prod.custom_gst_percent !== '') ? prod.custom_gst_percent : '';
        toggleCustomGstBox('edit');
        document.getElementById('editProductModal').classList.remove('hidden');
    }

    async function openDeleteProdModal(id, title) {
        const modal = document.getElementById('deleteProdModal');
        const depsBox = document.getElementById('delProdDepsBox');
        const depsList = document.getElementById('delProdDepsList');
        const submitBtn = document.getElementById('delProdSubmitBtn');

        document.getElementById('delProdId').value = id;
        document.getElementById('delProdTitle').textContent = title;

        depsBox.classList.add('hidden');
        depsList.innerHTML = '';
        submitBtn.textContent = 'Checking...';
        submitBtn.disabled = true;

        modal.classList.remove('hidden');

        try {
            const fd = new FormData();
            fd.append('ajax_check_product_deps', '1');
            fd.append('product_id', id);

            const res = await fetch('products.php', {
                method: 'POST',
                body: fd
            });
            const data = await res.json();

            const warnings = [];
            if (data.rentals > 0) warnings.push(`<strong>${data.rentals}</strong> Rental Booking(s)`);
            if (data.sales > 0) warnings.push(`<strong>${data.sales}</strong> Sale Order(s)`);
            if (data.units > 0) warnings.push(`<strong>${data.units}</strong> Physical Set(s)`);

            if (warnings.length > 0) {
                depsList.innerHTML = warnings.map(w => `<li>${w}</li>`).join('');
                depsBox.classList.remove('hidden');
                submitBtn.textContent = 'Yes, Delete All';
            } else {
                submitBtn.textContent = 'Yes, Delete';
            }
        } catch (e) {
            submitBtn.textContent = 'Yes, Delete All';
        } finally {
            submitBtn.disabled = false;
        }
    }

    function closeProdModals() {
        document.getElementById('addProductModal').classList.add('hidden');
        document.getElementById('editProductModal').classList.add('hidden');
        document.getElementById('deleteProdModal').classList.add('hidden');
        // NOTE: unitsModal stays open on purpose; it has its own closeUnitsModal()
    }
    /* ============================================================
       MOBILE SEARCH BAR + FILTER POPUP HELPERS
       ============================================================ */
    let activeMobileFilterType = 'rental';

    function toggleMobileSearch(type) {
        const bar = document.getElementById(type + 'MobileSearchBar');
        const field = document.getElementById(type + 'MobileSearchField');
        const desktopInput = document.getElementById(type === 'rental' ? 'rentalSearchInput' : 'saleSearchInput');
        if (!bar || !field) return;

        const isHidden = bar.classList.contains('hidden');
        if (isHidden) {
            bar.classList.remove('hidden');
            field.value = desktopInput ? desktopInput.value : '';
            setTimeout(() => field.focus(), 40);
        } else {
            closeMobileSearch(type);
        }
    }

    function closeMobileSearch(type) {
        const bar = document.getElementById(type + 'MobileSearchBar');
        const field = document.getElementById(type + 'MobileSearchField');
        const desktopInput = document.getElementById(type === 'rental' ? 'rentalSearchInput' : 'saleSearchInput');
        if (field) field.value = '';
        if (desktopInput) desktopInput.value = '';
        if (bar) bar.classList.add('hidden');
        applyCatalogFilters(type, true);
    }

    function syncMobileSearch(type, val) {
        const desktopInput = document.getElementById(type === 'rental' ? 'rentalSearchInput' : 'saleSearchInput');
        if (desktopInput) desktopInput.value = val;
        applyCatalogFilters(type, true);
    }

    function openMobileFilterModal(type) {
        activeMobileFilterType = type;
        const isRental = type === 'rental';

        // Theme header & button for Rentals vs Selling
        const header = document.getElementById('mobileFilterHeader');
        const title = document.getElementById('mobileFilterTitle');
        const icon = document.getElementById('mobileFilterIcon');
        const applyBtn = document.getElementById('mobileFilterApplyBtn');

        header.className = isRental ?
            'px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between' :
            'px-5 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between';
        title.className = isRental ? 'text-sm font-bold text-peacockGreen' : 'text-sm font-bold text-peacockBlue';
        title.textContent = isRental ? 'Filter Rentals' : 'Filter Selling Items';
        icon.className = isRental ? 'w-4 h-4 text-peacockGreen' : 'w-4 h-4 text-peacockBlue';
        applyBtn.className = isRental ?
            'flex-1 py-2.5 rounded-xl bg-peacockGreen text-white font-semibold shadow-xs transition' :
            'flex-1 py-2.5 rounded-xl bg-peacockBlue text-white font-semibold shadow-xs transition';

        // Clone options & current selected values directly from desktop filter selects
        const map = [
            ['mFilterCat', isRental ? 'rentalCatFilter' : 'saleCatFilter'],
            ['mFilterJType', isRental ? 'rentalJTypeFilter' : 'saleJTypeFilter'],
            ['mFilterOcc', isRental ? 'rentalOccFilter' : 'saleOccFilter'],
            ['mFilterStyle', isRental ? 'rentalStyleFilter' : 'saleStyleFilter'],
            ['mFilterColour', isRental ? 'rentalColourFilter' : 'saleColourFilter'],
            ['mFilterStatus', isRental ? 'rentalStatusFilter' : 'saleStatusFilter'],
            ['mFilterPerPage', isRental ? 'rentalPerPage' : 'salePerPage'],
        ];

        map.forEach(([mId, dId]) => {
            const mEl = document.getElementById(mId);
            const dEl = document.getElementById(dId);
            if (mEl && dEl) {
                mEl.innerHTML = dEl.innerHTML;
                mEl.value = dEl.value;
            }
        });

        document.getElementById('mobileFilterModal').classList.remove('hidden');
    }

    function closeMobileFilterModal() {
        document.getElementById('mobileFilterModal')?.classList.add('hidden');
    }

    function applyMobileFilters() {
        const isRental = activeMobileFilterType === 'rental';
        const map = [
            ['mFilterCat', isRental ? 'rentalCatFilter' : 'saleCatFilter'],
            ['mFilterJType', isRental ? 'rentalJTypeFilter' : 'saleJTypeFilter'],
            ['mFilterOcc', isRental ? 'rentalOccFilter' : 'saleOccFilter'],
            ['mFilterStyle', isRental ? 'rentalStyleFilter' : 'saleStyleFilter'],
            ['mFilterColour', isRental ? 'rentalColourFilter' : 'saleColourFilter'],
            ['mFilterStatus', isRental ? 'rentalStatusFilter' : 'saleStatusFilter'],
            ['mFilterPerPage', isRental ? 'rentalPerPage' : 'salePerPage'],
        ];

        map.forEach(([mId, dId]) => {
            const mEl = document.getElementById(mId);
            const dEl = document.getElementById(dId);
            if (mEl && dEl) dEl.value = mEl.value;
        });

        updateMobileFilterBadge(activeMobileFilterType);
        applyCatalogFilters(activeMobileFilterType, true);
        closeMobileFilterModal();
    }

    function resetMobileFilters() {
        ['mFilterCat', 'mFilterJType', 'mFilterOcc', 'mFilterStyle', 'mFilterColour', 'mFilterStatus'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        const pp = document.getElementById('mFilterPerPage');
        if (pp) pp.value = '10';
        applyMobileFilters();
    }

    function updateMobileFilterBadge(type) {
        const isRental = type === 'rental';
        const ids = isRental ? ['rentalCatFilter', 'rentalJTypeFilter', 'rentalOccFilter', 'rentalStyleFilter', 'rentalColourFilter', 'rentalStatusFilter'] : ['saleCatFilter', 'saleJTypeFilter', 'saleOccFilter', 'saleStyleFilter', 'saleColourFilter', 'saleStatusFilter'];

        const activeCount = ids.reduce((acc, id) => acc + ((document.getElementById(id)?.value || '') !== '' ? 1 : 0), 0);
        const badge = document.getElementById(isRental ? 'rentalActiveFilterBadge' : 'saleActiveFilterBadge');
        if (!badge) return;

        if (activeCount > 0) {
            badge.textContent = activeCount;
            badge.classList.remove('hidden');
        } else {
            badge.classList.add('hidden');
        }
    }
    /* ============================================================
           UNIT ROW RENDERER (2 PER ROW, CLICK & DRAG-DROP PREVIEW BOX)
           ============================================================ */
    function handleUnitFileSelect(boxEl, file) {
        if (!file || !file.type.startsWith('image/')) return;

        const row = boxEl.closest('.unit-input-row');
        if (!row) return;

        const imgEl = row.querySelector('.unit-thumb-img');
        const emptyEl = row.querySelector('.unit-thumb-empty');
        const badgeEl = row.querySelector('.unit-thumb-badge');

        const blobUrl = URL.createObjectURL(file);
        row.dataset.previewSrc = blobUrl;

        if (imgEl) {
            imgEl.src = blobUrl;
            imgEl.classList.remove('hidden');
        }
        if (emptyEl) emptyEl.classList.add('hidden');
        if (badgeEl) badgeEl.classList.remove('hidden');
    }

    function previewUnitRowImage(inputEl) {
        const file = inputEl.files && inputEl.files[0];
        if (file) handleUnitFileSelect(inputEl.closest('.unit-drop-box'), file);
    }

    function handleUnitBoxDrop(e, boxEl) {
        e.preventDefault();
        boxEl.classList.remove('border-peacockGreen', 'bg-teal-50/60');
        const file = e.dataTransfer?.files?.[0];
        if (!file || !file.type.startsWith('image/')) return;

        const input = boxEl.querySelector('input[type="file"]');
        if (input) {
            const dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;
        }
        handleUnitFileSelect(boxEl, file);
    }

    function renderUnitInputs(prefix, existingUnits = []) {
        const stockEl = document.getElementById(prefix === 'add' ? 'addRentalStock' : 'editRentalStock');
        const wrap = document.getElementById(prefix + 'UnitRowsContainer');
        if (!stockEl || !wrap) return;

        // 2 sets in 1 row (1 col on very small phones, 2 cols from sm+ up)
        wrap.className = 'grid grid-cols-1 sm:grid-cols-2 gap-2.5';

        const count = Math.max(1, Math.min(25, parseInt(stockEl.value, 10) || 1));
        const title = (document.getElementById(prefix === 'add' ? 'addProdTitleInput' : 'editProdTitle')?.value || '').trim();
        const sku = (document.getElementById(prefix === 'add' ? 'addProdSkuInput' : 'editProdSku')?.value || '').trim();

        // Preserve already-selected files & previews when title/sku/count updates
        const prevRows = Array.from(wrap.querySelectorAll('.unit-input-row'));
        const savedFiles = prevRows.map(r => r.querySelector('input[type="file"]')?.files || null);

        wrap.innerHTML = '';
        for (let i = 0; i < count; i++) {
            const ex = existingUnits[i] || {};
            const prev = prevRows[i];

            const prevId = prev ? prev.querySelector('input[name="unit_ids[]"]')?.value : '';
            const prevImg = prev ? prev.querySelector('input[name="existing_unit_images[]"]')?.value : '';
            const prevPreview = prev ? (prev.dataset.previewSrc || '') : '';
            const prevName = prev ? prev.querySelector('input[name="unit_names[]"]')?.value : '';

            const unitId = ex.id || prevId || '';
            const defName = ex.unit_name || prevName || (title ? `${title} - Set ${i + 1}` : `Set ${i + 1}`);
            const defCode = ex.unit_code || `${sku || 'SKU'}-U${String(i + 1).padStart(2, '0')}`;
            const storedImg = (ex.unit_image || prevImg || '').trim();
            const displayImg = prevPreview || storedImg;

            wrap.insertAdjacentHTML('beforeend', `
            <div class="unit-input-row flex items-center gap-2.5 p-2 rounded-xl border border-slate-200 bg-white" data-preview-src="${prevPreview}">
                <!-- Clickable & Drag-Drop Preview Box (Replaces Upload Button) -->
                <label title="Click or drop photo for Set ${i + 1}"
                    ondragover="event.preventDefault(); this.classList.add('border-peacockGreen','bg-teal-50/60');"
                    ondragleave="this.classList.remove('border-peacockGreen','bg-teal-50/60');"
                    ondrop="handleUnitBoxDrop(event, this)"
                    class="unit-drop-box relative w-14 h-14 rounded-xl border-2 border-dashed border-slate-300 hover:border-peacockGreen bg-slate-50/80 overflow-hidden shrink-0 flex items-center justify-center cursor-pointer transition group">
                    <input type="file" name="unit_images[]" accept="image/*" onchange="previewUnitRowImage(this)" class="hidden">

                    <img src="${displayImg}" alt=""
                        onerror="this.classList.add('hidden'); this.parentElement.querySelector('.unit-thumb-empty').classList.remove('hidden'); this.parentElement.querySelector('.unit-thumb-badge').classList.add('hidden');"
                        class="unit-thumb-img w-full h-full object-cover ${displayImg ? '' : 'hidden'}">

                    <div class="unit-thumb-empty flex flex-col items-center justify-center text-slate-400 group-hover:text-peacockGreen px-1 text-center ${displayImg ? 'hidden' : ''}">
                        <svg class="w-4 h-4 mb-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                        </svg>
                        <span class="text-[8px] font-semibold leading-tight">Drop / Tap</span>
                    </div>

                    <span class="unit-thumb-badge absolute inset-x-0 bottom-0 bg-black/65 text-white text-[8px] text-center py-0.5 leading-none ${displayImg ? '' : 'hidden'}">
                        Change
                    </span>
                </label>

                <div class="min-w-0 flex-1">
                    <div class="text-[9px] font-mono text-slate-400 truncate mb-0.5">${defCode}</div>
                    <input type="hidden" name="unit_ids[]" value="${unitId}">
                    <input type="hidden" name="existing_unit_images[]" value="${storedImg}">
                    <input type="text" name="unit_names[]" value="${defName.replace(/"/g, '&quot;')}"
                        class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-xs focus:outline-none focus:border-peacockGreen"
                        placeholder="Set ${i + 1} name">
                </div>
            </div>
        `);

            if (savedFiles[i] && savedFiles[i].length > 0) {
                const newFileInput = wrap.lastElementChild.querySelector('input[type="file"]');
                if (newFileInput) newFileInput.files = savedFiles[i];
            }
        }
    }

    /* ============================================================
       DURATION PRESET
       ============================================================ */
    function handleDurationPreset(prefix) {
        const preset = document.getElementById(prefix === 'add' ? 'addDurationPreset' : 'editDurationPreset');
        const input = document.getElementById(prefix === 'add' ? 'addDurationDays' : 'editDurationDays');
        if (!preset || !input) return;

        if (preset.value === 'custom') {
            input.classList.remove('hidden');
        } else {
            input.classList.add('hidden');
            input.value = preset.value;
        }
    }

    /* ============================================================
       DESCRIPTION EDITOR
       ============================================================ */
    function execDescCmd(editorId, cmd) {
        const editor = document.getElementById(editorId);
        if (!editor) return;
        editor.focus();
        document.execCommand(cmd, false, null);
    }

    /* ============================================================
       FORM VALIDATION + HIDDEN SYNC
       ============================================================ */
    function validateAndSyncForm(prefix) {
        const editorId = prefix === 'add' ? 'addDescEditor' : 'editDescEditor';
        const hiddenId = prefix === 'add' ? 'addDescHidden' : 'editDescHidden';
        const editor = document.getElementById(editorId);
        const hidden = document.getElementById(hiddenId);
        if (editor && hidden) hidden.value = editor.innerHTML.trim();

        const title = (document.getElementById(prefix === 'add' ? 'addProdTitleInput' : 'editProdTitle')?.value || '').trim();
        const sku = (document.getElementById(prefix === 'add' ? 'addProdSkuInput' : 'editProdSku')?.value || '').trim();
        if (!title) {
            showToast('Please enter the parent title.', 'danger');
            return false;
        }
        if (!sku) {
            showToast('Please enter the SKU code.', 'danger');
            return false;
        }

        // duration preset sync
        const preset = document.getElementById(prefix === 'add' ? 'addDurationPreset' : 'editDurationPreset');
        const days = document.getElementById(prefix === 'add' ? 'addDurationDays' : 'editDurationDays');
        if (preset && preset.value !== 'custom' && days) days.value = preset.value;

        return true;
    }

    /* ============================================================
           MAIN PHOTO DRAG/DROP + INSTANT PREVIEW (MOBILE & DESKTOP)
           ============================================================ */
    function bindImageDrop(prefix) {
        const zone = document.getElementById(prefix === 'add' ? 'addDropZone' : 'editDropZone');
        const input = document.getElementById(prefix === 'add' ? 'addFileInput' : 'editFileInput');
        const img = document.getElementById(prefix === 'add' ? 'addPreviewImg' : 'editPreviewImg');
        const prev = document.getElementById(prefix === 'add' ? 'addDropPreview' : 'editDropPreview');
        const empty = document.getElementById(prefix === 'add' ? 'addDropEmpty' : 'editDropEmpty');
        if (!zone || !input || !img || !prev || !empty) return;

        input.addEventListener('click', e => e.stopPropagation());
        zone.addEventListener('click', () => input.click());

        const handle = file => {
            if (!file) return;
            if (file.type && !file.type.startsWith('image/')) return;

            const blobUrl = URL.createObjectURL(file);
            img.onload = () => {
                prev.classList.remove('hidden');
                empty.classList.add('hidden');
            };
            img.src = blobUrl;
            prev.classList.remove('hidden');
            empty.classList.add('hidden');

            const sizeEl = document.getElementById(prefix + 'ImageSize');
            if (sizeEl) {
                const kb = file.size / 1024;
                sizeEl.textContent = kb >= 1024 ?
                    (kb / 1024).toFixed(2) + ' MB' :
                    Math.round(kb) + ' KB';
            }
        };

        input.addEventListener('change', () => {
            if (input.files && input.files[0]) handle(input.files[0]);
        });

        ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, e => {
            e.preventDefault();
            zone.classList.add('border-peacockBlue');
        }));
        ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, e => {
            e.preventDefault();
            zone.classList.remove('border-peacockBlue');
        }));

        zone.addEventListener('drop', e => {
            const f = e.dataTransfer?.files?.[0];
            if (f) {
                const dt = new DataTransfer();
                dt.items.add(f);
                input.files = dt.files;
                handle(f);
            }
        });
    }
    /* ============================================================
       TOAST
       ============================================================ */
    function showToast(message, type = 'success') {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const card = type === 'danger' ?
            'bg-red-50 border-red-300 text-red-900' :
            (type === 'info' ?
                'bg-sky-50 border-sky-300 text-slate-800' :
                'bg-emerald-50 border-emerald-300 text-emerald-950');

        const el = document.createElement('div');
        el.className = `flex items-center gap-3 border ${card} shadow-lg rounded-2xl px-4 py-3 text-xs font-semibold transition`;
        el.textContent = message;
        container.appendChild(el);

        setTimeout(() => {
            el.style.opacity = '0';
            setTimeout(() => el.remove(), 300);
        }, 3500);
    }

    /* ============================================================
           INITIALISE
           ============================================================ */
    document.addEventListener('DOMContentLoaded', () => {
        // Bind drag/drop
        // Bind drag/drop
        bindImageDrop('add');
        bindImageDrop('edit');
        bindGalleryDrop('add');
        bindGalleryDrop('edit');
        document.getElementById('mobileFilterModal')?.addEventListener('click', e => {
            if (e.target.id === 'mobileFilterModal') closeMobileFilterModal();
        });

        // Units modal dismiss handlers
        const um = document.getElementById('unitsModal');
        if (um) {
            um.addEventListener('click', e => {
                if (e.target === um) closeUnitsModal();
            });
        }
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') {
                closeUnitsModal();
                closeProdModals();
                closeMobileFilterModal();
            }
        });

        // First paint — build colour dropdowns so swatches appear in list
        buildColourDropdown('addColourDropdownMenu', 'addColourInput', 'addColourSelectedDisplay');
        buildColourDropdown('editColourDropdownMenu', 'editColourInput', 'editColourSelectedDisplay');

        applyCatalogFilters('rental', true);
        applyCatalogFilters('sale', true);

        <?php if ($toastMessage !== ''): ?>
            showToast(<?= json_encode($toastMessage) ?>, <?= json_encode($toastType) ?>);
        <?php endif; ?>
    });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>