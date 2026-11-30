<?php
// C:\xampp\htdocs\sh-ornate-admin\occasions.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// 1. Ensure required columns (`image`, `color_code`, `sort_order`, `type`) exist safely on `categories`
try {
    $cols = $pdo->query("SHOW COLUMNS FROM `categories`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('image', $cols, true)) {
        $pdo->exec("ALTER TABLE `categories` ADD COLUMN `image` VARCHAR(255) NULL DEFAULT NULL AFTER `name`");
    }
    if (!in_array('color_code', $cols, true)) {
        $pdo->exec("ALTER TABLE `categories` ADD COLUMN `color_code` VARCHAR(32) NULL DEFAULT NULL AFTER `image`");
    }
    if (!in_array('sort_order', $cols, true)) {
        $pdo->exec("ALTER TABLE `categories` ADD COLUMN `sort_order` INT(11) NOT NULL DEFAULT 0");
    }
} catch (Throwable $e) {
}

// Ensure `jewellery_type_id`, `style` & `colour` exist on `products` safely so linked counts work cleanly
$hasJewelleryTypeCol = false;
$hasStyleCol         = false;
$hasColourCol        = false;
try {
    $prodCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('jewellery_type_id', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `jewellery_type_id` INT(11) NULL DEFAULT NULL");
    }
    $hasJewelleryTypeCol = true;

    if (!in_array('style', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `style` VARCHAR(100) NULL DEFAULT NULL");
    }
    $hasStyleCol = true;

    if (!in_array('colour', $prodCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `colour` VARCHAR(100) NULL DEFAULT NULL");
    }
    $hasColourCol = true;
} catch (Throwable $e) {
}

// Helper: Normalize valid attribute types
function normalizeAttributeType(string $raw): string
{
    if ($raw === 'jewellery_type') return 'jewellery_type';
    if ($raw === 'style') return 'style';
    if ($raw === 'colour') return 'colour';
    return 'occasion';
}

function getAttributeLabel(string $type): string
{
    if ($type === 'jewellery_type') return 'Jewellery Type';
    if ($type === 'style') return 'Jewellery Style';
    if ($type === 'colour') return 'Jewellery Colour';
    return 'Occasion';
}

// Helper: Normalize hex or special multi-colour token
function normalizeColorCode(string $raw): string
{
    $val = strtoupper(trim($raw));
    if ($val === 'MULTI') {
        return 'MULTI';
    }
    if (preg_match('/^#[0-9A-F]{6}$/', $val)) {
        return $val;
    }
    if (preg_match('/^[0-9A-F]{6}$/', $val)) {
        return '#' . $val;
    }
    return '#D4AF37';
}

// Helper: Upload image into `uploads/occassions/`, `uploads/jewellery-types/`, `uploads/styles/`, or `uploads/colours/`
function uploadEntryImage(?array $file, string $type): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
        return null;
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    if (!isset($allowed[$mime])) {
        return null;
    }
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        return null;
    }

    if ($type === 'jewellery_type') {
        $relDir = 'uploads/jewellery-types';
        $prefix = 'jtype_';
    } elseif ($type === 'style') {
        $relDir = 'uploads/styles';
        $prefix = 'style_';
    } elseif ($type === 'colour') {
        $relDir = 'uploads/colours';
        $prefix = 'colour_';
    } else {
        $relDir = 'uploads/occassions';
        $prefix = 'occ_';
    }

    $absDir = __DIR__ . '/' . $relDir;
    if (!is_dir($absDir)) {
        @mkdir($absDir, 0775, true);
    }

    $filename = $prefix . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $destPath = $absDir . '/' . $filename;

    if (move_uploaded_file($file['tmp_name'], $destPath)) {
        return $relDir . '/' . $filename;
    }
    return null;
}

// Helper: Remove old image file safely
function deleteEntryImageFile(?string $relPath): void
{
    $relPath = trim((string)$relPath);
    if ($relPath === '' || preg_match('#^https?://#i', $relPath)) {
        return;
    }
    $fullPath = __DIR__ . '/' . ltrim(str_replace('\\', '/', $relPath), '/');
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

// 2. AJAX: INSTANT ENABLE / DISABLE TOGGLE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['item_id'] ?? 0);
    $st = (int)($_POST['new_status'] ?? 0);

    if ($id > 0) {
        $pdo->prepare("UPDATE categories SET status = ? WHERE id = ? AND type IN ('occasion', 'jewellery_type', 'style', 'colour')")
            ->execute([$st, $id]);
        logAdminAction($pdo, $adminId, 'ATTRIBUTE_STATUS_TOGGLED', "Item #$id set to " . ($st ? 'Enabled' : 'Disabled'));
        echo json_encode([
            'ok'         => true,
            'new_status' => $st,
            'message'    => $st === 1
                ? 'Enabled and visible on storefront.'
                : 'Disabled and hidden from storefront.',
            'type'       => $st === 1 ? 'success' : 'danger'
        ]);
    } else {
        echo json_encode(['ok' => false]);
    }
    exit;
}

// 3. AJAX: DRAG & DROP ROW REORDERING
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_reorder'])) {
    header('Content-Type: application/json');
    $itemType = normalizeAttributeType((string)($_POST['item_type'] ?? 'occasion'));
    $orderIds = $_POST['order'] ?? [];

    if (is_array($orderIds) && count($orderIds) > 0) {
        $upd = $pdo->prepare("UPDATE categories SET sort_order = ? WHERE id = ? AND type = ?");
        foreach ($orderIds as $pos => $rawId) {
            $id = (int)$rawId;
            if ($id > 0) {
                $upd->execute([$pos + 1, $id, $itemType]);
            }
        }
        $label = getAttributeLabel($itemType) . 's';
        logAdminAction($pdo, $adminId, 'ATTRIBUTE_REORDERED', "Reordered $label list");
        echo json_encode([
            'ok'      => true,
            'message' => "$label display order updated.",
            'type'    => 'info'
        ]);
    } else {
        echo json_encode(['ok' => false]);
    }
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Restore flash message after PRG redirect
$toastMessage = $_SESSION['occ_toast_message'] ?? '';
$toastType    = $_SESSION['occ_toast_type'] ?? 'success';

unset($_SESSION['occ_toast_message'], $_SESSION['occ_toast_type']);

function occasionRedirect(string $message, string $type = 'success'): void
{
    $_SESSION['occ_toast_message'] = $message;
    $_SESSION['occ_toast_type']    = $type;

    header('Location: occasions.php', true, 303);
    exit;
}

// 4. ADD OCCASION, JEWELLERY TYPE, STYLE OR COLOUR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_item'])) {
    $name      = trim($_POST['name'] ?? '');
    $itemType  = normalizeAttributeType((string)($_POST['item_type'] ?? 'occasion'));
    $label     = getAttributeLabel($itemType);
    $colorCode = $itemType === 'colour' ? normalizeColorCode((string)($_POST['color_code'] ?? '#D4AF37')) : null;

    if ($name !== '') {
        $imagePath = ($itemType !== 'colour') ? uploadEntryImage($_FILES['item_image'] ?? null, $itemType) : null;

        $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM categories WHERE type = ?");
        $maxStmt->execute([$itemType]);
        $nextOrder = (int)$maxStmt->fetchColumn();

        $stmt = $pdo->prepare("INSERT INTO categories (name, image, color_code, section, type, status, sort_order) VALUES (?, ?, ?, 'all', ?, 1, ?)");
        $stmt->execute([$name, $imagePath, $colorCode, $itemType, $nextOrder]);

        logAdminAction($pdo, $adminId, 'ATTRIBUTE_CREATED', "Added [$label]: $name" . ($colorCode ? " ($colorCode)" : ''));
        occasionRedirect("$label \"$name\" added successfully.", 'success');
    }

    occasionRedirect('Please enter a valid name.', 'danger');
}

// 5. EDIT OCCASION, JEWELLERY TYPE, STYLE OR COLOUR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_item'])) {
    $id          = (int)($_POST['item_id'] ?? 0);
    $name        = trim($_POST['name'] ?? '');
    $itemType    = normalizeAttributeType((string)($_POST['item_type'] ?? 'occasion'));
    $removeImage = ($_POST['remove_image'] ?? '0') === '1';
    $label       = getAttributeLabel($itemType);
    $colorCode   = $itemType === 'colour' ? normalizeColorCode((string)($_POST['color_code'] ?? '#D4AF37')) : null;

    if ($id > 0 && $name !== '') {
        $curStmt = $pdo->prepare("SELECT image FROM categories WHERE id = ? AND type IN ('occasion', 'jewellery_type', 'style', 'colour') LIMIT 1");
        $curStmt->execute([$id]);
        $oldImage = $curStmt->fetchColumn() ?: null;

        if ($itemType === 'colour') {
            deleteEntryImageFile($oldImage);
            $finalImage = null;
        } else {
            $newUpload  = uploadEntryImage($_FILES['item_image'] ?? null, $itemType);
            $finalImage = $oldImage;

            if ($newUpload !== null) {
                deleteEntryImageFile($oldImage);
                $finalImage = $newUpload;
            } elseif ($removeImage) {
                deleteEntryImageFile($oldImage);
                $finalImage = null;
            }
        }

        $pdo->prepare("UPDATE categories SET name = ?, image = ?, color_code = ?, type = ? WHERE id = ?")
            ->execute([$name, $finalImage, $colorCode, $itemType, $id]);

        logAdminAction($pdo, $adminId, 'ATTRIBUTE_UPDATED', "Updated $label #$id to $name");
        occasionRedirect("$label \"$name\" updated successfully.", 'info');
    }

    occasionRedirect('Please enter a valid name.', 'danger');
}

// 6. DELETE OCCASION, JEWELLERY TYPE, STYLE OR COLOUR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_item'])) {
    $id = (int)($_POST['item_id'] ?? 0);
    if ($id > 0) {
        $curStmt = $pdo->prepare("SELECT name, image, type FROM categories WHERE id = ? AND type IN ('occasion', 'jewellery_type', 'style', 'colour') LIMIT 1");
        $curStmt->execute([$id]);
        $row = $curStmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            occasionRedirect('Entry not found.', 'danger');
        }

        $itemName = $row['name'];
        $label    = getAttributeLabel((string)$row['type']);

        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
        deleteEntryImageFile($row['image'] ?? null);

        logAdminAction($pdo, $adminId, 'ATTRIBUTE_DELETED', "Deleted $label #$id: $itemName");
        occasionRedirect('"' . $itemName . '" deleted successfully.', 'success');
    }

    occasionRedirect('Invalid entry.', 'danger');
}

// 7. FETCH OCCASIONS, JEWELLERY TYPES, STYLES & COLOURS
$occasions = $pdo->query("
    SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.occasion_id = c.id) AS product_count
    FROM categories c
    WHERE c.type = 'occasion'
    ORDER BY c.sort_order ASC, c.id ASC
")->fetchAll();

$jTypeCountSql = $hasJewelleryTypeCol
    ? "(SELECT COUNT(*) FROM products p WHERE p.jewellery_type_id = c.id)"
    : "0";

$jewelleryTypes = $pdo->query("
    SELECT c.*, $jTypeCountSql AS product_count
    FROM categories c
    WHERE c.type = 'jewellery_type'
    ORDER BY c.sort_order ASC, c.id ASC
")->fetchAll();

$styleCountSql = $hasStyleCol
    ? "(SELECT COUNT(*) FROM products p WHERE p.style = c.name)"
    : "0";

$jewelleryStyles = $pdo->query("
    SELECT c.*, $styleCountSql AS product_count
    FROM categories c
    WHERE c.type = 'style'
    ORDER BY c.sort_order ASC, c.id ASC
")->fetchAll();

$colourCountSql = $hasColourCol
    ? "(SELECT COUNT(*) FROM products p WHERE p.colour = c.name)"
    : "0";

$jewelleryColours = $pdo->query("
    SELECT c.*, $colourCountSql AS product_count
    FROM categories c
    WHERE c.type = 'colour'
    ORDER BY c.sort_order ASC, c.id ASC
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<style>
    /* ===== SMOOTH POPUP ANIMATION (EXACT MATCH WITH CATEGORIES.PHP) ===== */
    .occ-modal-overlay {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        transition: opacity 0.3s ease, visibility 0.3s ease;
    }

    .occ-modal-overlay.show {
        opacity: 1;
        visibility: visible;
        pointer-events: auto;
    }

    .occ-modal-content {
        opacity: 0;
        transform: scale(0.65) translateY(15px);
        transform-origin: center center;
        transition:
            opacity 0.3s ease,
            transform 0.35s cubic-bezier(0.18, 0.89, 0.32, 1.28);
    }

    .occ-modal-overlay.show .occ-modal-content {
        opacity: 1;
        transform: scale(1) translateY(0);
    }

    /* Prevent background scrolling when popup is open */
    body.occ-modal-open {
        overflow: hidden !important;
        position: fixed;
        width: 100%;
        left: 0;
    }

    @media (max-width: 640px) {
        .occ-modal-content {
            transform: scale(0.85) translateY(20px);
        }

        .occ-modal-overlay.show .occ-modal-content {
            transform: scale(1) translateY(0);
        }
    }

    @keyframes occToastIn {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .sortable-row.dragging-row {
        opacity: 0.55;
        background-color: #f0f9ff !important;
        outline: 1.5px dashed #063C37;
    }

    .dropzone-area.drag-active {
        border-color: #063C37 !important;
        background-color: #eef7f5 !important;
    }

    .multi-colour-swatch {
        background: conic-gradient(from 0deg, #E11D48, #F59E0B, #10B981, #2563EB, #9333EA, #E11D48);
    }
</style>

<!-- Clean Page Header + 4-Way Mobile Switcher -->
<div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 mb-6">

    <!-- MOBILE & TABLET ONLY SWITCHER (Hidden on xl desktop) -->
    <div class="xl:hidden grid grid-cols-2 sm:grid-cols-4 gap-1 p-1 bg-slate-200/80 rounded-xl border border-slate-200 w-full lg:w-auto shrink-0">
        <button type="button" id="mobileTab-occasion" onclick="switchMobileAttributeTab('occasion')"
            class="flex items-center justify-center gap-1.5 py-2 px-2.5 rounded-lg text-[11px] font-bold transition-all bg-white text-peacockGreen shadow-xs">
            <span class="w-2 h-2 rounded-full bg-peacockGreen shrink-0"></span>
            <span class="truncate">Occasions (<?= count($occasions) ?>)</span>
        </button>
        <button type="button" id="mobileTab-jewellery_type" onclick="switchMobileAttributeTab('jewellery_type')"
            class="flex items-center justify-center gap-1.5 py-2 px-2.5 rounded-lg text-[11px] font-bold transition-all text-slate-600 hover:text-slate-800">
            <span class="w-2 h-2 rounded-full bg-peacockBlue shrink-0"></span>
            <span class="truncate">Types (<?= count($jewelleryTypes) ?>)</span>
        </button>
        <button type="button" id="mobileTab-style" onclick="switchMobileAttributeTab('style')"
            class="flex items-center justify-center gap-1.5 py-2 px-2.5 rounded-lg text-[11px] font-bold transition-all text-slate-600 hover:text-slate-800">
            <span class="w-2 h-2 rounded-full bg-amber-600 shrink-0"></span>
            <span class="truncate">Styles (<?= count($jewelleryStyles) ?>)</span>
        </button>
        <button type="button" id="mobileTab-colour" onclick="switchMobileAttributeTab('colour')"
            class="flex items-center justify-center gap-1.5 py-2 px-2.5 rounded-lg text-[11px] font-bold transition-all text-slate-600 hover:text-slate-800">
            <span class="w-2 h-2 rounded-full bg-rose-600 shrink-0"></span>
            <span class="truncate">Colours (<?= count($jewelleryColours) ?>)</span>
        </button>
    </div>
</div>

<!-- ===================================================================== -->
<!-- TOP ROW (50% / 50%): OCCASIONS WE ADORN  |  JEWELLERY TYPES           -->
<!-- ===================================================================== -->
<div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start">

    <!-- LEFT 50%: OCCASIONS WE ADORN -->
    <div id="sectionCard-occasion" class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#F4FBF9] border-b border-teal-100 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-peacockGreen">Occasions</h2>
                    <p class="text-[11px] text-slate-500"><?= count($occasions) ?> Occasions </p>
                </div>
            </div>
            <button type="button" onclick="openAddModal('occasion')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-peacockGreen hover:bg-peacockBlue text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Occasion</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 pr-1 w-14">Order</th>
                        <th class="py-3 px-2">Occasion</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="sortable-occasion" data-type="occasion" class="divide-y divide-slate-100">
                    <?php if (empty($occasions)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">
                                No occasions added yet. Click <strong>+ Add Occasion</strong> above.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($occasions as $idx => $occ):
                            $rawImg = trim((string)($occ['image'] ?? ''));
                            $hasImg = ($rawImg !== '' && is_file(__DIR__ . '/' . ltrim($rawImg, '/')));
                            $imgSrc = $hasImg ? $rawImg : '';
                        ?>
                            <tr id="item-row-<?= (int)$occ['id'] ?>"
                                data-id="<?= (int)$occ['id'] ?>"
                                draggable="true"
                                class="sortable-row hover:bg-slate-50/80 transition <?= $occ['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 pr-1 whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5 cursor-grab active:cursor-grabbing text-slate-400 hover:text-peacockGreen select-none" title="Drag to reorder">
                                        <span class="text-sm leading-none">⋮⋮</span>
                                        <span class="row-index font-mono text-[11px]"><?= $idx + 1 ?></span>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <?php if ($hasImg): ?>
                                            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($occ['name']) ?>"
                                                class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-teal-50/80 border border-teal-100 text-peacockGreen flex items-center justify-center shrink-0">
                                                <svg class="w-4 h-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="min-w-0">
                                            <span id="item-name-<?= (int)$occ['id'] ?>" class="block font-semibold text-[13px] truncate <?= $occ['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($occ['name']) ?>
                                            </span>
                                            <span class="sm:hidden text-[10px] text-slate-400"><?= (int)$occ['product_count'] ?> Items</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$occ['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$occ['id'] ?>"
                                            data-status="<?= (int)$occ['status'] ?>"
                                            data-active-bg="bg-peacockGreen"
                                            data-active-text="text-peacockGreen"
                                            onclick="toggleItemStatus(<?= (int)$occ['id'] ?>)"
                                            title="<?= $occ['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $occ['status'] ? 'bg-peacockGreen' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$occ['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $occ['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$occ['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $occ['status'] ? 'text-peacockGreen' : 'text-slate-400' ?>">
                                            <?= $occ['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button" onclick="moveTableRow(this, -1)" title="Move Up"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↑</button>
                                        <button type="button" onclick="moveTableRow(this, 1)" title="Move Down"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↓</button>

                                        <button type="button"
                                            title="Edit Occasion"
                                            onclick="openEditModal(<?= (int)$occ['id'] ?>, '<?= htmlspecialchars(addslashes($occ['name'])) ?>', 'occasion', '<?= htmlspecialchars(addslashes($imgSrc)) ?>', '')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Occasion"
                                            onclick="openDeleteModal(<?= (int)$occ['id'] ?>, '<?= htmlspecialchars(addslashes($occ['name'])) ?>', 'Occasions We Adorn')"
                                            class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer (5 per page) -->
        <div id="pag-bar-occasion" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-occasion" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-occasion" class="flex items-center gap-1"></div>
        </div>
    </div>

    <!-- RIGHT 50%: JEWELLERY TYPES -->
    <div id="sectionCard-jewellery_type" class="hidden xl:flex bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#F2F8FB] border-b border-sky-100 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-peacockBlue">Jewellery Types</h2>
                    <p class="text-[11px] text-slate-500"><?= count($jewelleryTypes) ?> Types </p>
                </div>
            </div>
            <button type="button" onclick="openAddModal('jewellery_type')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Jewellery Type</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 pr-1 w-14">Order</th>
                        <th class="py-3 px-2">Jewellery Type</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="sortable-jewellery_type" data-type="jewellery_type" class="divide-y divide-slate-100">
                    <?php if (empty($jewelleryTypes)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">
                                No jewellery types yet (e.g., Choker, Haram, Jhumka, Bangles). Click <strong>+ Add Jewellery Type</strong>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($jewelleryTypes as $idx => $jt):
                            $rawImg = trim((string)($jt['image'] ?? ''));
                            $hasImg = ($rawImg !== '' && is_file(__DIR__ . '/' . ltrim($rawImg, '/')));
                            $imgSrc = $hasImg ? $rawImg : '';
                        ?>
                            <tr id="item-row-<?= (int)$jt['id'] ?>"
                                data-id="<?= (int)$jt['id'] ?>"
                                draggable="true"
                                class="sortable-row hover:bg-slate-50/80 transition <?= $jt['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 pr-1 whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5 cursor-grab active:cursor-grabbing text-slate-400 hover:text-peacockBlue select-none" title="Drag to reorder">
                                        <span class="text-sm leading-none">⋮⋮</span>
                                        <span class="row-index font-mono text-[11px]"><?= $idx + 1 ?></span>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <?php if ($hasImg): ?>
                                            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($jt['name']) ?>"
                                                class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-sky-50/80 border border-sky-100 text-peacockBlue flex items-center justify-center shrink-0">
                                                <svg class="w-4 h-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="min-w-0">
                                            <span id="item-name-<?= (int)$jt['id'] ?>" class="block font-semibold text-[13px] truncate <?= $jt['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($jt['name']) ?>
                                            </span>
                                            <span class="sm:hidden text-[10px] text-slate-400"><?= (int)$jt['product_count'] ?> Items</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$jt['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$jt['id'] ?>"
                                            data-status="<?= (int)$jt['status'] ?>"
                                            data-active-bg="bg-peacockBlue"
                                            data-active-text="text-peacockBlue"
                                            onclick="toggleItemStatus(<?= (int)$jt['id'] ?>)"
                                            title="<?= $jt['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $jt['status'] ? 'bg-peacockBlue' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$jt['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $jt['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$jt['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $jt['status'] ? 'text-peacockBlue' : 'text-slate-400' ?>">
                                            <?= $jt['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button" onclick="moveTableRow(this, -1)" title="Move Up"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↑</button>
                                        <button type="button" onclick="moveTableRow(this, 1)" title="Move Down"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↓</button>

                                        <button type="button"
                                            title="Edit Jewellery Type"
                                            onclick="openEditModal(<?= (int)$jt['id'] ?>, '<?= htmlspecialchars(addslashes($jt['name'])) ?>', 'jewellery_type', '<?= htmlspecialchars(addslashes($imgSrc)) ?>', '')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Jewellery Type"
                                            onclick="openDeleteModal(<?= (int)$jt['id'] ?>, '<?= htmlspecialchars(addslashes($jt['name'])) ?>', 'Jewellery Types')"
                                            class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer (5 per page) -->
        <div id="pag-bar-jewellery_type" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-jewellery_type" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-jewellery_type" class="flex items-center gap-1"></div>
        </div>
    </div>

</div>

<!-- ===================================================================== -->
<!-- BOTTOM ROW (50% / 50%): JEWELLERY STYLES  |  JEWELLERY COLOURS        -->
<!-- ===================================================================== -->
<div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start xl:mt-6">

    <!-- LEFT 50%: JEWELLERY STYLES (KUNDAN, TEMPLE, POLKI, AD / CZ...) -->
    <div id="sectionCard-style" class="hidden xl:flex bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#FFFBEB] border-b border-amber-200/70 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-amber-600 shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-amber-900">Jewellery Styles</h2>
                    <p class="text-[11px] text-amber-800/70"><?= count($jewelleryStyles) ?> Styles </p>
                </div>
            </div>
            <button type="button" onclick="openAddModal('style')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Jewellery Style</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 pr-1 w-14">Order</th>
                        <th class="py-3 px-2">Jewellery Style</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="sortable-style" data-type="style" class="divide-y divide-slate-100">
                    <?php if (empty($jewelleryStyles)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">
                                No jewellery styles yet (e.g., Kundan, Temple, Polki, AD / CZ). Click <strong>+ Add Jewellery Style</strong> above.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($jewelleryStyles as $idx => $st):
                            $rawImg = trim((string)($st['image'] ?? ''));
                            $hasImg = ($rawImg !== '' && is_file(__DIR__ . '/' . ltrim($rawImg, '/')));
                            $imgSrc = $hasImg ? $rawImg : '';
                        ?>
                            <tr id="item-row-<?= (int)$st['id'] ?>"
                                data-id="<?= (int)$st['id'] ?>"
                                draggable="true"
                                class="sortable-row hover:bg-slate-50/80 transition <?= $st['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 pr-1 whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5 cursor-grab active:cursor-grabbing text-slate-400 hover:text-amber-700 select-none" title="Drag to reorder">
                                        <span class="text-sm leading-none">⋮⋮</span>
                                        <span class="row-index font-mono text-[11px]"><?= $idx + 1 ?></span>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <?php if ($hasImg): ?>
                                            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($st['name']) ?>"
                                                class="w-10 h-10 rounded-xl object-cover border border-slate-200 shrink-0">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-amber-50 border border-amber-200/70 text-amber-700 flex items-center justify-center shrink-0">
                                                <svg class="w-4 h-4 opacity-80" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z" />
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="min-w-0">
                                            <span id="item-name-<?= (int)$st['id'] ?>" class="block font-semibold text-[13px] truncate <?= $st['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($st['name']) ?>
                                            </span>
                                            <span class="sm:hidden text-[10px] text-slate-400"><?= (int)$st['product_count'] ?> Items</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$st['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$st['id'] ?>"
                                            data-status="<?= (int)$st['status'] ?>"
                                            data-active-bg="bg-amber-600"
                                            data-active-text="text-amber-700"
                                            onclick="toggleItemStatus(<?= (int)$st['id'] ?>)"
                                            title="<?= $st['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $st['status'] ? 'bg-amber-600' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$st['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $st['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$st['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $st['status'] ? 'text-amber-700' : 'text-slate-400' ?>">
                                            <?= $st['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button" onclick="moveTableRow(this, -1)" title="Move Up"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↑</button>
                                        <button type="button" onclick="moveTableRow(this, 1)" title="Move Down"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↓</button>

                                        <button type="button"
                                            title="Edit Jewellery Style"
                                            onclick="openEditModal(<?= (int)$st['id'] ?>, '<?= htmlspecialchars(addslashes($st['name'])) ?>', 'style', '<?= htmlspecialchars(addslashes($imgSrc)) ?>', '')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-amber-700 hover:border-amber-300 hover:bg-amber-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Jewellery Style"
                                            onclick="openDeleteModal(<?= (int)$st['id'] ?>, '<?= htmlspecialchars(addslashes($st['name'])) ?>', 'Jewellery Styles')"
                                            class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer (5 per page) -->
        <div id="pag-bar-style" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-style" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-style" class="flex items-center gap-1"></div>
        </div>
    </div>

    <!-- RIGHT 50%: JEWELLERY COLOURS (WITH COLOUR SWATCH PREVIEW) -->
    <div id="sectionCard-colour" class="hidden xl:flex bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#FDF2F8] border-b border-pink-200/70 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-rose-600 shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-rose-900">Jewellery Colours</h2>
                    <p class="text-[11px] text-rose-800/70"><?= count($jewelleryColours) ?> Colours </p>
                </div>
            </div>
            <button type="button" onclick="openAddModal('colour')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Colour</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 pr-1 w-14">Order</th>
                        <th class="py-3 px-2">Jewellery Colour</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="sortable-colour" data-type="colour" class="divide-y divide-slate-100">
                    <?php if (empty($jewelleryColours)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">
                                No jewellery colours yet (e.g., Ruby Red, Emerald Green, Pearl White, Gold). Click <strong>+ Add Jewellery Colour</strong> above.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($jewelleryColours as $idx => $col):
                            $swatchCode = normalizeColorCode((string)($col['color_code'] ?? '#D4AF37'));
                            $isMulti    = ($swatchCode === 'MULTI');
                        ?>
                            <tr id="item-row-<?= (int)$col['id'] ?>"
                                data-id="<?= (int)$col['id'] ?>"
                                draggable="true"
                                class="sortable-row hover:bg-slate-50/80 transition <?= $col['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 pr-1 whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5 cursor-grab active:cursor-grabbing text-slate-400 hover:text-rose-700 select-none" title="Drag to reorder">
                                        <span class="text-sm leading-none">⋮⋮</span>
                                        <span class="row-index font-mono text-[11px]"><?= $idx + 1 ?></span>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <span class="w-10 h-10 rounded-xl border border-slate-300/80 shadow-inner shrink-0 flex items-center justify-center <?= $isMulti ? 'multi-colour-swatch' : '' ?>"
                                            style="<?= $isMulti ? '' : 'background-color: ' . htmlspecialchars($swatchCode) . ';' ?>"
                                            title="<?= htmlspecialchars($col['name']) ?> (<?= htmlspecialchars($swatchCode) ?>)">
                                        </span>
                                        <div class="min-w-0">
                                            <span id="item-name-<?= (int)$col['id'] ?>" class="block font-semibold text-[13px] truncate <?= $col['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($col['name']) ?>
                                            </span>
                                            <span class="inline-flex items-center gap-1.5 text-[10px] font-mono text-slate-400">
                                                <span><?= $isMulti ? 'Multi-Colour' : htmlspecialchars($swatchCode) ?></span>
                                                <span class="sm:hidden">• <?= (int)$col['product_count'] ?> Items</span>
                                            </span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$col['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$col['id'] ?>"
                                            data-status="<?= (int)$col['status'] ?>"
                                            data-active-bg="bg-rose-600"
                                            data-active-text="text-rose-700"
                                            onclick="toggleItemStatus(<?= (int)$col['id'] ?>)"
                                            title="<?= $col['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $col['status'] ? 'bg-rose-600' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$col['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $col['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$col['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $col['status'] ? 'text-rose-700' : 'text-slate-400' ?>">
                                            <?= $col['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button" onclick="moveTableRow(this, -1)" title="Move Up"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↑</button>
                                        <button type="button" onclick="moveTableRow(this, 1)" title="Move Down"
                                            class="sm:hidden p-1.5 rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 text-[10px] font-bold">↓</button>

                                        <button type="button"
                                            title="Edit Jewellery Colour"
                                            onclick="openEditModal(<?= (int)$col['id'] ?>, '<?= htmlspecialchars(addslashes($col['name'])) ?>', 'colour', '', '<?= htmlspecialchars($swatchCode) ?>')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-rose-700 hover:border-rose-300 hover:bg-rose-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Jewellery Colour"
                                            onclick="openDeleteModal(<?= (int)$col['id'] ?>, '<?= htmlspecialchars(addslashes($col['name'])) ?>', 'Jewellery Colours')"
                                            class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer (5 per page) -->
        <div id="pag-bar-colour" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-colour" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-colour" class="flex items-center gap-1"></div>
        </div>
    </div>

</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: ADD OCCASION / JEWELLERY TYPE / STYLE / COLOUR           -->
<!-- ===================================================================== -->
<div id="addItemModal" class="occ-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-3 sm:p-4 overflow-y-auto">
    <div class="occ-modal-content bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden my-auto">
        <div class="px-5 sm:px-6 py-4 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center">
            <h3 id="addModalTitle" class="text-sm sm:text-base font-bold text-peacockBlue">Add New Entry</h3>
            <button type="button" onclick="closeAllModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-5 sm:p-6 space-y-4 text-xs">
            <input type="hidden" name="item_type" id="addItemType">
            <div>
                <label id="addNameLabel" class="block font-semibold text-slate-700 mb-1">Name *</label>
                <input type="text" name="name" id="addNameInput" required placeholder="e.g., Bridal / Wedding"
                    oninput="syncColorPreviewLabel('add')"
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
            </div>

            <!-- COLOUR PALETTE SECTION (Shown only when Attribute Group = Jewellery Colour) -->
            <div id="addColorSection" class="hidden space-y-3">
                <div class="flex items-center justify-between">
                    <label class="block font-semibold text-slate-700">Choose Colour from Palette *</label>
                    <span id="addColorHexBadge" class="text-[11px] font-mono font-semibold px-2 py-0.5 rounded-md bg-slate-100 text-slate-700">#D4AF37</span>
                </div>

                <!-- Live Chosen Colour Box showing both the shade & colour name -->
                <div id="addColorPreviewCard"
                    class="w-full h-24 rounded-2xl border border-slate-300/80 shadow-inner flex flex-col items-center justify-center p-3 transition-all"
                    style="background-color: #D4AF37;">
                    <span id="addColorPreviewName" class="px-3 py-1 rounded-full bg-white/90 backdrop-blur-sm text-slate-900 font-bold text-xs shadow-xs">
                        Gold
                    </span>
                    <span id="addColorPreviewSub" class="mt-1 px-2 py-0.5 rounded-md bg-black/55 text-white font-mono text-[10px]">
                        #D4AF37
                    </span>
                </div>

                <!-- Quick Jewellery Colour Palette Swatches -->
                <div>
                    <p class="text-[11px] text-slate-500 mb-1.5">Tap a preset jewellery shade or pick a custom colour below:</p>
                    <div id="addPaletteGrid" class="grid grid-cols-5 gap-2"></div>
                </div>

                <!-- Custom Colour Picker + Hex Input -->
                <div class="flex items-center gap-2.5 pt-1">
                    <label class="inline-flex items-center gap-2 px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 cursor-pointer shrink-0">
                        <input type="color" id="addNativeColorPicker" value="#D4AF37"
                            oninput="selectColourSwatch('add', this.value, '', false)"
                            class="w-6 h-6 rounded cursor-pointer border-0 bg-transparent p-0">
                        <span class="font-semibold text-slate-700">Custom Shade</span>
                    </label>
                    <input type="text" name="color_code" id="addColorCodeInput" value="#D4AF37" maxlength="7"
                        oninput="handleHexManualInput('add', this.value)"
                        placeholder="#D4AF37"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono uppercase focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <!-- Drag & Drop Full Image Box (Shown for Occasion, Jewellery Type & Style) -->
            <!-- Drag & Drop Full Image Box (Shown for Occasion, Jewellery Type & Style) -->
            <div id="addImageSection">
                <label class="block font-semibold text-slate-700 mb-1">Cover Image</label>
                <div id="addDropZone"
                    onclick="document.getElementById('addItemImageInput').click()"
                    class="dropzone-area relative w-full h-48 sm:h-52 rounded-2xl border-2 border-dashed border-slate-300 hover:border-peacockBlue bg-slate-50/70 cursor-pointer overflow-hidden flex items-center justify-center transition group">
                    <input type="file" name="item_image" id="addItemImageInput" accept="image/jpeg,image/png,image/webp,image/gif" class="hidden">

                    <div id="addDropPrompt" class="text-center p-4 pointer-events-none">
                        <div class="w-11 h-11 rounded-full bg-peacockBlue/10 text-peacockBlue flex items-center justify-center mx-auto mb-2 group-hover:scale-105 transition">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                        </div>
                        <p class="font-semibold text-slate-700">Drag &amp; drop image here or <span class="text-peacockBlue underline">browse</span></p>
                        <p class="text-[11px] text-slate-400 mt-1">JPG, PNG, WEBP up to 5 MB</p>
                    </div>

                    <!-- Changed to object-contain with bg-white so the full image is visible correctly -->
                    <img id="addDropPreview" src="" alt="Preview"
                        class="hidden absolute inset-0 w-full h-full object-contain bg-white p-2">

                    <div id="addDropOverlay" class="hidden absolute inset-x-0 bottom-0 p-2.5 bg-gradient-to-t from-black/80 to-transparent flex items-center justify-between">
                        <div class="flex flex-col">
                            <span class="text-[11px] text-white font-medium">Click or drop to replace</span>
                            <span id="addImageSize" class="text-[10px] text-white/80 font-mono mt-0.5"></span>
                        </div>
                        <button type="button" onclick="clearDropImage(event, 'add')"
                            class="px-2.5 py-1 rounded-lg bg-red-600 hover:bg-red-700 text-white text-[11px] font-semibold">
                            Remove
                        </button>
                    </div>
                </div>
            </div>

            <div class="pt-3 border-t flex justify-end gap-2.5">
                <button type="button" onclick="closeAllModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="add_item" id="addSubmitBtn" class="bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-5 py-2 rounded-xl transition">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: EDIT OCCASION / JEWELLERY TYPE / STYLE / COLOUR          -->
<!-- ===================================================================== -->
<div id="editItemModal" class="occ-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-3 sm:p-4 overflow-y-auto">
    <div class="occ-modal-content bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden my-auto">
        <div class="px-5 sm:px-6 py-4 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center">
            <h3 id="editModalTitle" class="text-sm sm:text-base font-bold text-peacockBlue">Edit Entry</h3>
            <button type="button" onclick="closeAllModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-5 sm:p-6 space-y-4 text-xs">
            <input type="hidden" name="item_id" id="editItemId">
            <input type="hidden" name="remove_image" id="editRemoveImageFlag" value="0">

            <!-- Hidden input for item_type, set dynamically by the "Edit" button clicked -->
            <input type="hidden" name="item_type" id="editItemType">
            <div>
                <label id="editNameLabel" class="block font-semibold text-slate-700 mb-1">Name *</label>
                <input type="text" name="name" id="editItemName" required
                    oninput="syncColorPreviewLabel('edit')"
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
            </div>

            <!-- COLOUR PALETTE SECTION (Shown only when Attribute Group = Jewellery Colour) -->
            <div id="editColorSection" class="hidden space-y-3">
                <div class="flex items-center justify-between">
                    <label class="block font-semibold text-slate-700">Choose Colour from Palette *</label>
                    <span id="editColorHexBadge" class="text-[11px] font-mono font-semibold px-2 py-0.5 rounded-md bg-slate-100 text-slate-700">#D4AF37</span>
                </div>

                <!-- Live Chosen Colour Box showing both the shade & colour name -->
                <div id="editColorPreviewCard"
                    class="w-full h-24 rounded-2xl border border-slate-300/80 shadow-inner flex flex-col items-center justify-center p-3 transition-all"
                    style="background-color: #D4AF37;">
                    <span id="editColorPreviewName" class="px-3 py-1 rounded-full bg-white/90 backdrop-blur-sm text-slate-900 font-bold text-xs shadow-xs">
                        Gold
                    </span>
                    <span id="editColorPreviewSub" class="mt-1 px-2 py-0.5 rounded-md bg-black/55 text-white font-mono text-[10px]">
                        #D4AF37
                    </span>
                </div>

                <!-- Quick Jewellery Colour Palette Swatches -->
                <div>
                    <p class="text-[11px] text-slate-500 mb-1.5">Tap a preset jewellery shade or pick a custom colour below:</p>
                    <div id="editPaletteGrid" class="grid grid-cols-5 gap-2"></div>
                </div>

                <!-- Custom Colour Picker + Hex Input -->
                <div class="flex items-center gap-2.5 pt-1">
                    <label class="inline-flex items-center gap-2 px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 cursor-pointer shrink-0">
                        <input type="color" id="editNativeColorPicker" value="#D4AF37"
                            oninput="selectColourSwatch('edit', this.value, '', false)"
                            class="w-6 h-6 rounded cursor-pointer border-0 bg-transparent p-0">
                        <span class="font-semibold text-slate-700">Custom Shade</span>
                    </label>
                    <input type="text" name="color_code" id="editColorCodeInput" value="#D4AF37" maxlength="7"
                        oninput="handleHexManualInput('edit', this.value)"
                        placeholder="#D4AF37"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono uppercase focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <!-- Drag & Drop Full Image Box (Shown for Occasion, Jewellery Type & Style) -->
            <!-- Drag & Drop Full Image Box (Shown for Occasion, Jewellery Type & Style) -->
            <div id="editImageSection">
                <label class="block font-semibold text-slate-700 mb-1">Cover Image</label>
                <div id="editDropZone"
                    onclick="document.getElementById('editItemImageInput').click()"
                    class="dropzone-area relative w-full h-48 sm:h-52 rounded-2xl border-2 border-dashed border-slate-300 hover:border-peacockBlue bg-slate-50/70 cursor-pointer overflow-hidden flex items-center justify-center transition group">
                    <input type="file" name="item_image" id="editItemImageInput" accept="image/jpeg,image/png,image/webp,image/gif" class="hidden">

                    <div id="editDropPrompt" class="text-center p-4 pointer-events-none">
                        <div class="w-11 h-11 rounded-full bg-peacockBlue/10 text-peacockBlue flex items-center justify-center mx-auto mb-2 group-hover:scale-105 transition">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                        </div>
                        <p class="font-semibold text-slate-700">Drag &amp; drop image here or <span class="text-peacockBlue underline">browse</span></p>
                        <p class="text-[11px] text-slate-400 mt-1">JPG, PNG, WEBP up to 5 MB</p>
                    </div>

                    <!-- Changed to object-contain with bg-white so the full image is visible correctly -->
                    <img id="editDropPreview" src="" alt="Preview"
                        class="hidden absolute inset-0 w-full h-full object-contain bg-white p-2">

                    <div id="editDropOverlay" class="hidden absolute inset-x-0 bottom-0 p-2.5 bg-gradient-to-t from-black/80 to-transparent flex items-center justify-between">
                        <div class="flex flex-col">
                            <span class="text-[11px] text-white font-medium">Click or drop to replace</span>
                            <span id="editImageSize" class="text-[10px] text-white/80 font-mono mt-0.5"></span>
                        </div>
                        <button type="button" onclick="clearDropImage(event, 'edit')"
                            class="px-2.5 py-1 rounded-lg bg-red-600 hover:bg-red-700 text-white text-[11px] font-semibold">
                            Remove
                        </button>
                    </div>
                </div>
            </div>

            <div class="pt-3 border-t flex justify-end gap-2.5">
                <button type="button" onclick="closeAllModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="edit_item" class="bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2 rounded-xl transition">Update</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- POPUP MODAL: CUSTOM DELETE CONFIRMATION (EXACT MATCH WITH CATEGORIES) -->
<!-- ===================================================================== -->
<div id="deleteItemModal" class="occ-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4">
    <div class="occ-modal-content bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 class="text-base font-bold text-slate-800">Delete Entry?</h3>
        <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to remove <strong id="delItemName" class="text-slate-800"></strong> from <span id="delItemGroup" class="font-medium text-peacockBlue"></span>? Linked jewellery items will remain safe.
        </p>
        <form method="POST" class="preserve-scroll mt-5 flex items-center justify-center gap-3 text-xs">
            <input type="hidden" name="item_id" id="delItemId">
            <button type="button" onclick="closeAllModals()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition">
                Cancel
            </button>
            <button type="submit" name="delete_item"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition">
                Yes, Delete
            </button>
        </form>
    </div>
</div>

<!-- FLOATING TOAST CONTAINER (TOP-RIGHT BELOW HEADER) -->
<div id="toastContainer" class="fixed top-20 right-4 sm:right-8 z-50 space-y-2 max-w-sm"></div>

<script>
    const addItemModal = document.getElementById('addItemModal');
    const editItemModal = document.getElementById('editItemModal');
    const deleteItemModal = document.getElementById('deleteItemModal');
    let toastTimer = null;

    const ITEMS_PER_PAGE = 5;
    const tablePageState = {
        occasion: 1,
        jewellery_type: 1,
        style: 1,
        colour: 1
    };

    // ================= 0. 4-WAY MOBILE ATTRIBUTE SWITCHER =================
    const ATTRIBUTE_TYPES = ['occasion', 'jewellery_type', 'style', 'colour'];
    const MOBILE_TAB_ACTIVE_CLASSES = {
        occasion: 'text-peacockGreen',
        jewellery_type: 'text-peacockBlue',
        style: 'text-amber-700',
        colour: 'text-rose-700'
    };

    function switchMobileAttributeTab(activeType) {
        if (!ATTRIBUTE_TYPES.includes(activeType)) {
            activeType = 'occasion';
        }

        ATTRIBUTE_TYPES.forEach(type => {
            const card = document.getElementById('sectionCard-' + type);
            const btn = document.getElementById('mobileTab-' + type);
            const activeTextClass = MOBILE_TAB_ACTIVE_CLASSES[type];

            if (card) {
                if (type === activeType) {
                    card.classList.remove('hidden');
                    card.classList.add('flex');
                } else {
                    card.classList.add('hidden', 'xl:flex');
                    card.classList.remove('flex');
                }
            }

            if (btn) {
                if (type === activeType) {
                    btn.classList.add('bg-white', activeTextClass, 'shadow-xs');
                    btn.classList.remove('text-slate-600');
                } else {
                    btn.classList.remove('bg-white', activeTextClass, 'shadow-xs');
                    btn.classList.add('text-slate-600');
                }
            }
        });

        sessionStorage.setItem('sh_occ_mobile_tab', activeType);
    }

    // ================= JEWELLERY COLOUR PALETTE PRESETS =================
    const JEWELLERY_COLOUR_PALETTE = [{
            name: 'Gold',
            hex: '#D4AF37'
        },
        {
            name: 'Antique Gold',
            hex: '#9E7B2F'
        },
        {
            name: 'Rose Gold',
            hex: '#E0A39A'
        },
        {
            name: 'Silver',
            hex: '#C4C8CE'
        },
        {
            name: 'Ruby Red',
            hex: '#B91C1C'
        },
        {
            name: 'Maroon',
            hex: '#6B1426'
        },
        {
            name: 'Emerald Green',
            hex: '#047857'
        },
        {
            name: 'Mint Green',
            hex: '#86EFAC'
        },
        {
            name: 'Teal',
            hex: '#0F766E'
        },
        {
            name: 'Sapphire Blue',
            hex: '#1D4ED8'
        },
        {
            name: 'Turquoise',
            hex: '#06B6D4'
        },
        {
            name: 'Pearl White',
            hex: '#F8F6F0'
        },
        {
            name: 'Champagne',
            hex: '#F3E5AB'
        },
        {
            name: 'Peach',
            hex: '#FDBA74'
        },
        {
            name: 'Coral',
            hex: '#FB7185'
        },
        {
            name: 'Pink',
            hex: '#EC4899'
        },
        {
            name: 'Lavender',
            hex: '#C084FC'
        },
        {
            name: 'Copper',
            hex: '#B87333'
        },
        {
            name: 'Black Onyx',
            hex: '#1E293B'
        },
        {
            name: 'Multi-Colour',
            hex: 'MULTI'
        }
    ];

    let lastSuggestedPresetName = {
        add: '',
        edit: ''
    };

    function buildPaletteSwatches(prefix) {
        const grid = document.getElementById(prefix + 'PaletteGrid');
        if (!grid) return;

        grid.innerHTML = JEWELLERY_COLOUR_PALETTE.map(item => {
            const isMulti = item.hex === 'MULTI';
            const styleAttr = isMulti ? '' : `style="background-color: ${item.hex};"`;
            const extraCls = isMulti ? 'multi-colour-swatch' : '';
            return `
            <button type="button"
                    data-hex="${item.hex}"
                    data-name="${item.name}"
                    onclick="selectColourSwatch('${prefix}', '${item.hex}', '${item.name.replace(/'/g, "\\'")}', true)"
                    title="${item.name} (${isMulti ? 'Multi-Colour' : item.hex})"
                    class="palette-swatch-btn group flex flex-col items-center gap-1 p-1.5 rounded-xl border border-slate-200 hover:border-slate-400 bg-white transition text-center">
                <span class="w-6 h-6 rounded-lg border border-slate-300/80 shadow-inner block ${extraCls}" ${styleAttr}></span>
                <span class="text-[9px] leading-tight font-medium text-slate-600 truncate w-full">${item.name}</span>
            </button>
        `;
        }).join('');
    }

    function selectColourSwatch(prefix, hexVal, presetName = '', fillNameIfBlankOrPreset = false) {
        const normalized = (hexVal || '').toUpperCase() === 'MULTI' ?
            'MULTI' :
            (/^#[0-9A-F]{6}$/i.test(hexVal) ? hexVal.toUpperCase() : '#D4AF37');

        const codeInput = document.getElementById(prefix + 'ColorCodeInput');
        const nativeInput = document.getElementById(prefix + 'NativeColorPicker');
        const nameInput = document.getElementById(prefix === 'add' ? 'addNameInput' : 'editItemName');

        if (codeInput) codeInput.value = normalized;
        if (nativeInput && normalized !== 'MULTI') {
            nativeInput.value = normalized;
        }

        if (fillNameIfBlankOrPreset && presetName && nameInput) {
            const curVal = nameInput.value.trim();
            if (curVal === '' || curVal === lastSuggestedPresetName[prefix]) {
                nameInput.value = presetName;
                lastSuggestedPresetName[prefix] = presetName;
            }
        }

        const grid = document.getElementById(prefix + 'PaletteGrid');
        if (grid) {
            grid.querySelectorAll('.palette-swatch-btn').forEach(btn => {
                const matched = btn.dataset.hex === normalized;
                btn.classList.toggle('ring-2', matched);
                btn.classList.toggle('ring-rose-500', matched);
                btn.classList.toggle('border-rose-500', matched);
                btn.classList.toggle('bg-rose-50/60', matched);
            });
        }

        syncColorPreviewLabel(prefix);
    }

    function handleHexManualInput(prefix, rawVal) {
        let clean = rawVal.trim().toUpperCase();
        if (clean === 'MULTI') {
            selectColourSwatch(prefix, 'MULTI', 'Multi-Colour', false);
            return;
        }
        if (clean !== '' && !clean.startsWith('#')) {
            clean = '#' + clean;
        }
        if (/^#[0-9A-F]{6}$/.test(clean)) {
            const matchedPreset = JEWELLERY_COLOUR_PALETTE.find(p => p.hex === clean);
            selectColourSwatch(prefix, clean, matchedPreset ? matchedPreset.name : '', false);
        }
    }

    function syncColorPreviewLabel(prefix) {
        const codeInput = document.getElementById(prefix + 'ColorCodeInput');
        const nameInput = document.getElementById(prefix === 'add' ? 'addNameInput' : 'editItemName');
        const card = document.getElementById(prefix + 'ColorPreviewCard');
        const badge = document.getElementById(prefix + 'ColorHexBadge');
        const nameEl = document.getElementById(prefix + 'ColorPreviewName');
        const subEl = document.getElementById(prefix + 'ColorPreviewSub');

        if (!codeInput || !card) return;

        const hexVal = (codeInput.value || '#D4AF37').toUpperCase();
        const isMulti = hexVal === 'MULTI';

        if (isMulti) {
            card.style.backgroundColor = '';
            card.classList.add('multi-colour-swatch');
        } else {
            card.classList.remove('multi-colour-swatch');
            card.style.backgroundColor = /^#[0-9A-F]{6}$/.test(hexVal) ? hexVal : '#D4AF37';
        }

        const matchedPreset = JEWELLERY_COLOUR_PALETTE.find(p => p.hex === hexVal);
        const typedName = (nameInput?.value || '').trim();
        const displayName = typedName !== '' ? typedName : (matchedPreset ? matchedPreset.name : 'Selected Colour');
        const displayHex = isMulti ? 'Multi-Colour Blend' : hexVal;

        if (badge) badge.textContent = isMulti ? 'MULTI' : hexVal;
        if (nameEl) nameEl.textContent = displayName;
        if (subEl) subEl.textContent = displayHex;
    }

    function toggleModalMediaMode(prefix) {
        const typeVal = document.getElementById(prefix === 'add' ? 'addItemType' : 'editItemType').value;
        const isColour = (typeVal === 'colour');
        const colorSec = document.getElementById(prefix + 'ColorSection');
        const imageSec = document.getElementById(prefix + 'ImageSection');

        if (colorSec) colorSec.classList.toggle('hidden', !isColour);
        if (imageSec) imageSec.classList.toggle('hidden', isColour);

        if (isColour) {
            syncColorPreviewLabel(prefix);
        }
    }

    buildPaletteSwatches('add');
    buildPaletteSwatches('edit');

    // ================= 1. PAGINATION (5 PER PAGE FOR EACH SECTION) =================
    function applySectionPagination(type) {
        const tbody = document.getElementById('sortable-' + type);
        const infoEl = document.getElementById('pag-info-' + type);
        const btnsEl = document.getElementById('pag-btns-' + type);
        const barEl = document.getElementById('pag-bar-' + type);
        if (!tbody || !infoEl || !btnsEl) return;

        const rows = Array.from(tbody.querySelectorAll('tr.sortable-row'));
        const totalItems = rows.length;

        if (totalItems === 0) {
            infoEl.textContent = 'Showing 0–0 of 0';
            btnsEl.innerHTML = '';
            if (barEl) barEl.classList.add('hidden');
            return;
        }

        if (barEl) barEl.classList.remove('hidden');

        const totalPages = Math.max(1, Math.ceil(totalItems / ITEMS_PER_PAGE));
        if (tablePageState[type] > totalPages) tablePageState[type] = totalPages;
        if (tablePageState[type] < 1) tablePageState[type] = 1;

        const currentPage = tablePageState[type];
        const startIdx = (currentPage - 1) * ITEMS_PER_PAGE;
        const endIdx = startIdx + ITEMS_PER_PAGE;

        rows.forEach((row, idx) => {
            const badge = row.querySelector('.row-index');
            if (badge) badge.textContent = idx + 1;
            row.classList.toggle('hidden', idx < startIdx || idx >= endIdx);
        });

        const fromNum = startIdx + 1;
        const toNum = Math.min(endIdx, totalItems);
        infoEl.textContent = `Showing ${fromNum}–${toNum} of ${totalItems}`;

        let activeBtnClass = 'bg-peacockGreen text-white border-peacockGreen';
        if (type === 'jewellery_type') activeBtnClass = 'bg-peacockBlue text-white border-peacockBlue';
        if (type === 'style') activeBtnClass = 'bg-amber-600 text-white border-amber-600';
        if (type === 'colour') activeBtnClass = 'bg-rose-600 text-white border-rose-600';

        let html = `
        <button type="button" onclick="goToSectionPage('${type}', ${currentPage - 1})"
                ${currentPage <= 1 ? 'disabled' : ''}
                class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 font-semibold disabled:opacity-40 hover:bg-slate-50">
            Prev
        </button>
    `;

        for (let p = 1; p <= totalPages; p++) {
            if (totalPages > 5 && p > 1 && p < totalPages && Math.abs(p - currentPage) > 1) {
                if (p === 2 || p === totalPages - 1) {
                    html += `<span class="px-1 text-slate-400">…</span>`;
                }
                continue;
            }
            html += `
            <button type="button" onclick="goToSectionPage('${type}', ${p})"
                    class="min-w-[26px] py-1 px-2 rounded-lg border font-semibold transition ${p === currentPage ? activeBtnClass : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}">
                ${p}
            </button>
        `;
        }

        html += `
        <button type="button" onclick="goToSectionPage('${type}', ${currentPage + 1})"
                ${currentPage >= totalPages ? 'disabled' : ''}
                class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 font-semibold disabled:opacity-40 hover:bg-slate-50">
            Next
        </button>
    `;

        btnsEl.innerHTML = html;
        sessionStorage.setItem('sh_occ_page_' + type, String(currentPage));
    }

    function goToSectionPage(type, page) {
        tablePageState[type] = page;
        applySectionPagination(type);
    }

    // ================= 2. DRAG & DROP IMAGE UPLOAD HANDLERS =================
    function setDropPreview(prefix, srcUrl, fileSizeBytes = 0) {
        const prompt = document.getElementById(prefix + 'DropPrompt');
        const preview = document.getElementById(prefix + 'DropPreview');
        const overlay = document.getElementById(prefix + 'DropOverlay');
        const zone = document.getElementById(prefix + 'DropZone');
        const sizeEl = document.getElementById(prefix + 'ImageSize');

        if (srcUrl) {
            preview.src = srcUrl;
            preview.classList.remove('hidden');
            overlay.classList.remove('hidden');
            prompt.classList.add('hidden');
            zone.classList.remove('border-dashed', 'border-slate-300');
            zone.classList.add('border-solid', 'border-peacockBlue');

            if (sizeEl) {
                if (fileSizeBytes > 0) {
                    const sizeMB = (fileSizeBytes / (1024 * 1024)).toFixed(2);
                    sizeEl.textContent = `Size: ${sizeMB} MB`;
                } else {
                    sizeEl.textContent = 'Existing Image';
                }
            }
        } else {
            preview.src = '';
            preview.classList.add('hidden');
            overlay.classList.add('hidden');
            prompt.classList.remove('hidden');
            zone.classList.add('border-dashed', 'border-slate-300');
            zone.classList.remove('border-solid', 'border-peacockBlue');
            if (sizeEl) sizeEl.textContent = '';
        }
    }

    function clearDropImage(e, prefix) {
        if (e) e.stopPropagation();
        const input = document.getElementById(prefix + 'ItemImageInput');
        if (input) input.value = '';
        setDropPreview(prefix, '');
        if (prefix === 'edit') {
            document.getElementById('editRemoveImageFlag').value = '1';
        }
    }

    function bindImageDropZone(prefix) {
        const zone = document.getElementById(prefix + 'DropZone');
        const input = document.getElementById(prefix + 'ItemImageInput');
        if (!zone || !input) return;

        const handleFile = (file) => {
            if (!file || !file.type.startsWith('image/')) {
                showToast('Please upload a valid image (JPG, PNG, WEBP).', 'danger');
                return;
            }
            const reader = new FileReader();
            reader.onload = (ev) => {
                // Pass file.size here so it can be displayed
                setDropPreview(prefix, ev.target.result, file.size);
                if (prefix === 'edit') {
                    document.getElementById('editRemoveImageFlag').value = '0';
                }
            };
            reader.readAsDataURL(file);
        };

        input.addEventListener('change', () => {
            if (input.files && input.files[0]) {
                handleFile(input.files[0]);
            }
        });

        ['dragenter', 'dragover'].forEach(evtName => {
            zone.addEventListener(evtName, e => {
                e.preventDefault();
                e.stopPropagation();
                zone.classList.add('drag-active');
            });
        });

        ['dragleave', 'drop'].forEach(evtName => {
            zone.addEventListener(evtName, e => {
                e.preventDefault();
                e.stopPropagation();
                zone.classList.remove('drag-active');
            });
        });

        zone.addEventListener('drop', e => {
            const files = e.dataTransfer?.files;
            if (files && files[0]) {
                const dt = new DataTransfer();
                dt.items.add(files[0]);
                input.files = dt.files;
                handleFile(files[0]);
            }
        });
    }

    bindImageDropZone('add');
    bindImageDropZone('edit');

    // ================= 3. DRAG & DROP TABLE ROW REORDERING =================
    function initSortableTable(tbodyId) {
        const tbody = document.getElementById(tbodyId);
        if (!tbody) return;

        let draggedRow = null;

        tbody.querySelectorAll('tr.sortable-row').forEach(row => {
            row.addEventListener('dragstart', e => {
                if (e.target.closest('button, input, select')) {
                    e.preventDefault();
                    return;
                }
                draggedRow = row;
                row.classList.add('dragging-row');
                e.dataTransfer.effectAllowed = 'move';
            });

            row.addEventListener('dragend', () => {
                row.classList.remove('dragging-row');
                draggedRow = null;
                persistRowOrder(tbody);
            });

            row.addEventListener('dragover', e => {
                if (!draggedRow || draggedRow === row) return;
                e.preventDefault();
                const rect = row.getBoundingClientRect();
                const midpoint = rect.top + rect.height / 2;
                if (e.clientY > midpoint) {
                    row.after(draggedRow);
                } else {
                    row.before(draggedRow);
                }
            });
        });
    }

    function moveTableRow(btn, dir) {
        const row = btn.closest('tr.sortable-row');
        const tbody = row?.parentElement;
        if (!row || !tbody) return;

        if (dir === -1 && row.previousElementSibling && row.previousElementSibling.classList.contains('sortable-row')) {
            row.previousElementSibling.before(row);
        } else if (dir === 1 && row.nextElementSibling && row.nextElementSibling.classList.contains('sortable-row')) {
            row.nextElementSibling.after(row);
        }
        persistRowOrder(tbody);
    }

    async function persistRowOrder(tbody) {
        const rows = Array.from(tbody.querySelectorAll('tr.sortable-row'));
        const itemType = tbody.dataset.type || 'occasion';
        const formData = new FormData();
        formData.append('ajax_reorder', '1');
        formData.append('item_type', itemType);

        rows.forEach((r, idx) => {
            const badge = r.querySelector('.row-index');
            if (badge) badge.textContent = idx + 1;
            formData.append('order[]', r.dataset.id);
        });

        applySectionPagination(itemType);

        try {
            const res = await fetch('occasions.php', {
                method: 'POST',
                body: formData
            });
            const data = await res.json();
            if (data.ok) {
                showToast(data.message, data.type || 'info');
            }
        } catch (err) {}
    }

    initSortableTable('sortable-occasion');
    initSortableTable('sortable-jewellery_type');
    initSortableTable('sortable-style');
    initSortableTable('sortable-colour');

    // ================= 4. INSTANT AJAX ENABLE / DISABLE TOGGLE =================
    async function toggleItemStatus(itemId) {
        const btn = document.getElementById('toggle-btn-' + itemId);
        const knob = document.getElementById('toggle-knob-' + itemId);
        const label = document.getElementById('toggle-label-' + itemId);
        const name = document.getElementById('item-name-' + itemId);
        const row = document.getElementById('item-row-' + itemId);

        const currentStatus = parseInt(btn.dataset.status, 10);
        const nextStatus = currentStatus === 1 ? 0 : 1;
        const activeBg = btn.dataset.activeBg;
        const activeText = btn.dataset.activeText;

        const formData = new FormData();
        formData.append('ajax_toggle', '1');
        formData.append('item_id', itemId);
        formData.append('new_status', nextStatus);

        try {
            const res = await fetch('occasions.php', {
                method: 'POST',
                body: formData
            });
            const data = await res.json();

            if (data.ok) {
                btn.dataset.status = nextStatus;
                if (nextStatus === 1) {
                    btn.classList.remove('bg-slate-300');
                    btn.classList.add(activeBg);
                    btn.title = 'Click to Disable';
                    knob.classList.remove('translate-x-0');
                    knob.classList.add('translate-x-4');
                    if (label) {
                        label.textContent = 'Active';
                        label.classList.remove('text-slate-400');
                        label.classList.add(activeText);
                    }
                    name.classList.remove('text-slate-400', 'line-through');
                    name.classList.add('text-slate-800');
                    row.classList.remove('bg-slate-50/40');
                } else {
                    btn.classList.remove(activeBg);
                    btn.classList.add('bg-slate-300');
                    btn.title = 'Click to Enable';
                    knob.classList.remove('translate-x-4');
                    knob.classList.add('translate-x-0');
                    if (label) {
                        label.textContent = 'Off';
                        label.classList.remove(activeText);
                        label.classList.add('text-slate-400');
                    }
                    name.classList.remove('text-slate-800');
                    name.classList.add('text-slate-400', 'line-through');
                    row.classList.add('bg-slate-50/40');
                }
                showToast(data.message, data.type);
            }
        } catch (err) {
            showToast('Failed to update status. Please try again.', 'danger');
        }
    }

    // ================= 5. SMOOTH POPUP MODALS & EXACT TOAST SYSTEM =================
    let occModalScrollPosition = 0;
    let occModalCloseTimer = null;

    function openOccasionModal(modal) {
        clearTimeout(occModalCloseTimer);

        // Lock background scrolling cleanly
        if (!document.body.classList.contains('occ-modal-open')) {
            occModalScrollPosition = window.scrollY;
            document.body.style.top = `-${occModalScrollPosition}px`;
            document.body.classList.add('occ-modal-open');
        }

        // Hide other modals
        [addItemModal, editItemModal, deleteItemModal].forEach(m => {
            m.classList.remove('show');
        });

        modal.classList.add('show');
    }

    function closeAllModals() {
        const activeModal = [addItemModal, editItemModal, deleteItemModal]
            .find(m => m.classList.contains('show'));

        if (!activeModal) return;

        activeModal.classList.remove('show');

        occModalCloseTimer = setTimeout(() => {
            document.body.classList.remove('occ-modal-open');
            document.body.style.top = '';
            window.scrollTo(0, occModalScrollPosition);
        }, 350);
    }

    function updateAddModalLabels() {
        const type = document.getElementById('addItemType').value;
        if (type === 'jewellery_type') {
            document.getElementById('addModalTitle').textContent = 'Add New Jewellery Type';
            document.getElementById('addNameLabel').textContent = 'Jewellery Type Name *';
            document.getElementById('addNameInput').placeholder = 'e.g., Necklace Set / Earrings / Bangles';
            document.getElementById('addSubmitBtn').textContent = 'Save Jewellery Type';
        } else if (type === 'style') {
            document.getElementById('addModalTitle').textContent = 'Add New Jewellery Style';
            document.getElementById('addNameLabel').textContent = 'Jewellery Style Name *';
            document.getElementById('addNameInput').placeholder = 'e.g., Kundan / Temple / Polki / AD / CZ';
            document.getElementById('addSubmitBtn').textContent = 'Save Jewellery Style';
        } else if (type === 'colour') {
            document.getElementById('addModalTitle').textContent = 'Add New Jewellery Colour';
            document.getElementById('addNameLabel').textContent = 'Jewellery Colour Name *';
            document.getElementById('addNameInput').placeholder = 'e.g., Ruby Red / Emerald Green / Pearl White / Gold';
            document.getElementById('addSubmitBtn').textContent = 'Save Jewellery Colour';
        } else {
            document.getElementById('addModalTitle').textContent = 'Add New Occasion';
            document.getElementById('addNameLabel').textContent = 'Occasion Name *';
            document.getElementById('addNameInput').placeholder = 'e.g., Wedding / Reception / Festive';
            document.getElementById('addSubmitBtn').textContent = 'Save Occasion';
        }
        toggleModalMediaMode('add');
    }

    function openAddModal(type = 'occasion') {
        document.getElementById('addItemType').value = type;
        document.getElementById('addNameInput').value = '';
        lastSuggestedPresetName.add = '';
        clearDropImage(null, 'add');
        if (type === 'colour') {
            selectColourSwatch('add', '#D4AF37', 'Gold', true);
        }
        sessionStorage.setItem('sh_occ_mobile_tab', type);
        updateAddModalLabels();
        openOccasionModal(addItemModal);
    }

    function openEditModal(id, name, type, imageUrl = '', colorCode = '#D4AF37') {
        let title = 'Edit Occasion';
        let label = 'Name *';
        if (type === 'jewellery_type') {
            title = 'Edit Jewellery Type';
            label = 'Jewellery Type Name *';
        } else if (type === 'style') {
            title = 'Edit Jewellery Style';
            label = 'Jewellery Style Name *';
        } else if (type === 'colour') {
            title = 'Edit Jewellery Colour';
            label = 'Jewellery Colour Name *';
        }

        document.getElementById('editModalTitle').textContent = title;
        document.getElementById('editNameLabel').textContent = label;
        document.getElementById('editItemId').value = id;
        document.getElementById('editItemName').value = name;
        document.getElementById('editItemType').value = type;
        document.getElementById('editRemoveImageFlag').value = '0';
        document.getElementById('editItemImageInput').value = '';
        lastSuggestedPresetName.edit = name;

        setDropPreview('edit', imageUrl || '');
        selectColourSwatch('edit', colorCode || '#D4AF37', name, false);
        toggleModalMediaMode('edit');
        openOccasionModal(editItemModal);
    }

    function openDeleteModal(id, name, groupLabel) {
        document.getElementById('delItemId').value = id;
        document.getElementById('delItemName').textContent = name;
        document.getElementById('delItemGroup').textContent = groupLabel;
        openOccasionModal(deleteItemModal);
    }

    [addItemModal, editItemModal, deleteItemModal].forEach(m => {
        m.addEventListener('click', e => {
            if (e.target === m) closeAllModals();
        });
    });

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') closeAllModals();
    });

    function escapeToastText(value) {
        return String(value).replace(/[&<>"']/g, char => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[char]);
    }

    function showToast(message, type = 'success') {
        const container = document.getElementById('toastContainer');

        const styles = {
            success: {
                title: 'Saved Successfully',
                bg: '#f0fff2',
                border: '#16b936',
                iconBg: '#16b936',
                icon: '<path d="M5 12l4 4L19 6"/>'
            },
            info: {
                title: 'Did you know?',
                bg: '#eff6ff',
                border: '#3182ee',
                iconBg: '#3182ee',
                icon: '<path d="M12 11v5m0-9h.01"/>'
            },
            warning: {
                title: 'Action Required',
                bg: '#fff9eb',
                border: '#f5a000',
                iconBg: '#f5a000',
                icon: '<path d="M12 8v5m0 3h.01"/>'
            },
            danger: {
                title: 'Error Occurred',
                bg: '#fff0f0',
                border: '#ff3030',
                iconBg: '#ff3030',
                icon: '<path d="M8 8l8 8M16 8l-8 8"/>'
            }
        };

        const style = styles[type] || styles.success;
        const safeMessage = escapeToastText(message);

        container.innerHTML = `
        <div id="toastNotification"
             style="
                display:flex;
                align-items:center;
                gap:8px;
                width:294px;
                max-width:calc(100vw - 32px);
                min-height:50px;
                padding:8px 10px;
                background:${style.bg};
                border:1px solid ${style.border};
                border-radius:11px;
                box-sizing:border-box;
                box-shadow:0 3px 12px rgba(0,0,0,0.04);
                animation:occToastIn .3s ease;
             ">

            <div style="
                width:28px;
                height:28px;
                min-width:28px;
                border-radius:50%;
                background:${style.iconBg};
                display:flex;
                align-items:center;
                justify-content:center;
                color:white;
            ">
                <svg width="18" height="18" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="3" stroke-linecap="round"
                     stroke-linejoin="round">
                    ${style.icon}
                </svg>
            </div>

            <div style="flex:1;min-width:0;">
                <div style="
                    font-size:12px;
                    font-weight:700;
                    color:#172033;
                    line-height:16px;
                ">${style.title}</div>

                <div style="
                    font-size:10px;
                    color:#475569;
                    line-height:13px;
                    margin-top:1px;
                    overflow-wrap:anywhere;
                ">${safeMessage}</div>
            </div>

            <button type="button" onclick="dismissToast()"
                    aria-label="Close notification"
                    style="
                        border:0;
                        background:transparent;
                        color:#64748b;
                        font-size:17px;
                        cursor:pointer;
                        padding:2px;
                        line-height:1;
                        flex-shrink:0;
                    ">×</button>
        </div>
    `;

        clearTimeout(toastTimer);
        toastTimer = setTimeout(dismissToast, 4000);
    }

    function dismissToast() {
        const toast = document.getElementById('toastNotification');

        if (toast) {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(-8px)';
            toast.style.transition = 'all .25s ease';

            setTimeout(() => toast.remove(), 250);
        }
    }

    document.querySelectorAll('form.preserve-scroll').forEach(form => {
        form.addEventListener('submit', () => {
            const scrollPos = document.body.classList.contains('occ-modal-open') ?
                occModalScrollPosition :
                window.scrollY;
            sessionStorage.setItem('sh_occ_scrollY', scrollPos);
        });
    });

    window.addEventListener('DOMContentLoaded', () => {
        const savedTab = sessionStorage.getItem('sh_occ_mobile_tab') || 'occasion';
        switchMobileAttributeTab(savedTab);

        ATTRIBUTE_TYPES.forEach(type => {
            const savedPage = parseInt(sessionStorage.getItem('sh_occ_page_' + type) || '1', 10);
            tablePageState[type] = isNaN(savedPage) ? 1 : savedPage;
            applySectionPagination(type);
        });

        const savedY = sessionStorage.getItem('sh_occ_scrollY');
        if (savedY !== null) {
            window.scrollTo(0, parseInt(savedY, 10));
            sessionStorage.removeItem('sh_occ_scrollY');
        }
        <?php if ($toastMessage !== ''): ?>
            showToast(<?= json_encode($toastMessage) ?>, <?= json_encode($toastType) ?>);
        <?php endif; ?>
    });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>