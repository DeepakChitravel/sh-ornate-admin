<?php
// C:\xampp\htdocs\sh-ornate-admin\categories.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Ensure `image` column exists in `categories` table safely
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM `categories` LIKE 'image'")->fetch();
    if (!$colCheck) {
        $pdo->exec("ALTER TABLE `categories` ADD COLUMN `image` VARCHAR(255) NULL AFTER `name`");
    }
} catch (Throwable $e) {
}

// Helper to handle category image upload into uploads/categories/
function uploadCategoryImage(?array $file): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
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

    $relDir = 'uploads/categories';
    $absDir = __DIR__ . '/' . $relDir;
    if (!is_dir($absDir)) {
        mkdir($absDir, 0775, true);
    }

    $filename = 'cat_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $destPath = $absDir . '/' . $filename;

    if (move_uploaded_file($file['tmp_name'], $destPath)) {
        return $relDir . '/' . $filename;
    }
    return null;
}

// 0. AJAX ENABLE / DISABLE TOGGLE (NO PAGE RELOAD)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['cat_id'] ?? 0);
    $st = (int)($_POST['new_status'] ?? 0);

    if ($id > 0) {
        $pdo->prepare("UPDATE categories SET status = ? WHERE id = ?")->execute([$st, $id]);
        logAdminAction($pdo, $adminId, 'CATEGORY_STATUS_TOGGLED', "Category #$id set to " . ($st ? 'Enabled' : 'Disabled'));
        echo json_encode([
            'ok'         => true,
            'new_status' => $st,
            'message'    => $st === 1
                ? 'Category enabled and active on storefront.'
                : 'Category disabled and hidden from storefront.',
            'type'       => $st === 1 ? 'success' : 'danger'
        ]);
    } else {
        echo json_encode(['ok' => false]);
    }
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Restore flash message after redirect
$toastMessage = $_SESSION['cat_toast_message'] ?? '';
$toastType    = $_SESSION['cat_toast_type'] ?? 'success';

unset($_SESSION['cat_toast_message'], $_SESSION['cat_toast_type']);

function categoryRedirect(string $message, string $type = 'success'): void
{
    $_SESSION['cat_toast_message'] = $message;
    $_SESSION['cat_toast_type']    = $type;

    header('Location: categories.php', true, 303);
    exit;
}

// 1. ADD CATEGORY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_category'])) {
    $name      = trim($_POST['name'] ?? '');
    $section   = ($_POST['section'] ?? 'rental') === 'sale' ? 'sale' : 'rental';
    $imagePath = uploadCategoryImage($_FILES['category_image'] ?? null);

    if ($name !== '') {
        $stmt = $pdo->prepare("
            INSERT INTO categories (name, image, section, type, status)
            VALUES (?, ?, ?, 'category', 1)
        ");
        $stmt->execute([$name, $imagePath, $section]);

        logAdminAction($pdo, $adminId, 'CATEGORY_CREATED', "Added [$section] category: $name");

        categoryRedirect(
            "Added \"$name\" to " . ($section === 'rental' ? 'Jewellery Rentals' : 'Jewellery Selling') . "."
        );
    }

    categoryRedirect('Please enter a category name.', 'danger');
}

// 2. EDIT CATEGORY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_category'])) {
    $id          = (int)($_POST['cat_id'] ?? 0);
    $name        = trim($_POST['name'] ?? '');
    $removeImage = ($_POST['remove_image'] ?? '0') === '1';

    if ($id > 0 && $name !== '') {
        $currStmt = $pdo->prepare("SELECT image FROM categories WHERE id = ?");
        $currStmt->execute([$id]);
        $oldImage = $currStmt->fetchColumn() ?: null;

        $newUpload  = uploadCategoryImage($_FILES['category_image'] ?? null);
        $finalImage = $oldImage;

        if ($newUpload !== null) {
            if ($oldImage && file_exists(__DIR__ . '/' . ltrim($oldImage, '/'))) {
                @unlink(__DIR__ . '/' . ltrim($oldImage, '/'));
            }
            $finalImage = $newUpload;
        } elseif ($removeImage) {
            if ($oldImage && file_exists(__DIR__ . '/' . ltrim($oldImage, '/'))) {
                @unlink(__DIR__ . '/' . ltrim($oldImage, '/'));
            }
            $finalImage = null;
        }

        // Keep the category's existing rental/selling section unchanged.
        $pdo->prepare("UPDATE categories SET name = ?, image = ? WHERE id = ?")
            ->execute([$name, $finalImage, $id]);

        logAdminAction($pdo, $adminId, 'CATEGORY_UPDATED', "Updated Category #$id to $name");

        categoryRedirect("Category \"$name\" updated successfully.", 'info');
    }

    categoryRedirect('Please enter a valid category name.', 'danger');
}

// 3. DELETE CATEGORY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_category'])) {
    $id = (int)($_POST['cat_id'] ?? 0);

    if ($id > 0) {
        // Fetch category name and image before deleting
        $currStmt = $pdo->prepare("SELECT name, image FROM categories WHERE id = ?");
        $currStmt->execute([$id]);
        $category = $currStmt->fetch(PDO::FETCH_ASSOC);

        if (!$category) {
            categoryRedirect('Category not found.', 'danger');
        }

        $categoryName = $category['name'];
        $oldImage     = $category['image'];

        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);

        if ($oldImage && file_exists(__DIR__ . '/' . ltrim($oldImage, '/'))) {
            @unlink(__DIR__ . '/' . ltrim($oldImage, '/'));
        }

        logAdminAction($pdo, $adminId, 'CATEGORY_DELETED', "Deleted Category #$id: $categoryName");

        categoryRedirect(
            '"' . $categoryName . '" deleted successfully.',
            'success'
        );
    }

    categoryRedirect('Invalid category.', 'danger');
}

// 4. FETCH ALL RENTAL & SELLING CATEGORIES (Paginated cleanly in JS, 5 per page)
$rentalCategories = $pdo->query("
    SELECT c.*,
        (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
    FROM categories c
    WHERE c.type = 'category' AND c.section = 'rental'
    ORDER BY c.id ASC
")->fetchAll();

$sellingCategories = $pdo->query("
    SELECT c.*,
        (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
    FROM categories c
    WHERE c.type = 'category' AND c.section = 'sale'
    ORDER BY c.id ASC
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<style>
    /* ===== SMOOTH POPUP ANIMATION ===== */
    .cat-modal-overlay {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        transition: opacity 0.3s ease, visibility 0.3s ease;
    }

    .cat-modal-overlay.show {
        opacity: 1;
        visibility: visible;
        pointer-events: auto;
    }

    .cat-modal-content {
        opacity: 0;
        transform: scale(0.65) translateY(15px);
        transform-origin: center center;
        transition:
            opacity 0.3s ease,
            transform 0.35s cubic-bezier(0.18, 0.89, 0.32, 1.28);
    }

    .cat-modal-overlay.show .cat-modal-content {
        opacity: 1;
        transform: scale(1) translateY(0);
    }

    /* Prevent background scrolling */
    body.cat-modal-open {
        overflow: hidden !important;
        position: fixed;
        width: 100%;
        left: 0;
    }

    /* Mobile popup */
    @media (max-width: 640px) {
        .cat-modal-content {
            transform: scale(0.85) translateY(20px);
        }

        .cat-modal-overlay.show .cat-modal-content {
            transform: scale(1) translateY(0);
        }
    }

    @keyframes catToastIn {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    /* Category thumbnail - show complete uploaded image */
    .category-thumb {
        width: 44px;
        height: 44px;
        object-fit: contain;
        object-position: center;
        display: block;
        background: #fff;
        padding: 2px;
    }

    /* Upload preview - preserve original image proportions */
    .category-upload-preview {
        width: 100%;
        height: 180px;
        object-fit: contain;
        object-position: center;
        display: block;
        background: #f8fafc;
        border-radius: 12px;
    }
</style>

<!-- Clean Page Header + Mobile Switcher -->
<div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
    <div>
        <h1 class="text-lg sm:text-xl font-bold text-slate-800">Rental &amp; Selling Categories</h1>
    </div>

    <!-- MOBILE ONLY SWITCHER (Hidden on xl desktop) -->
    <div class="xl:hidden grid grid-cols-2 p-1 bg-slate-200/80 rounded-xl border border-slate-200 w-full sm:w-80 shrink-0">
        <button type="button" id="mobileTabRental" onclick="switchMobileCategoryTab('rental')"
            class="flex items-center justify-center gap-2 py-2 px-3 rounded-lg text-xs font-bold transition-all bg-white text-peacockGreen shadow-xs">
            <span class="w-2 h-2 rounded-full bg-peacockGreen"></span>
            <span>Rental (<?= count($rentalCategories) ?>)</span>
        </button>
        <button type="button" id="mobileTabSale" onclick="switchMobileCategoryTab('sale')"
            class="flex items-center justify-center gap-2 py-2 px-3 rounded-lg text-xs font-bold transition-all text-slate-600 hover:text-slate-800">
            <span class="w-2 h-2 rounded-full bg-peacockBlue"></span>
            <span>Selling (<?= count($sellingCategories) ?>)</span>
        </button>
    </div>
</div>

<!-- 50% RENTAL / 50% SELLING SPLIT GRID -->
<div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start">

    <!-- LEFT 50%: JEWELLERY RENTAL CATEGORIES -->
    <div id="rentalCategoryCard" class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#F4FBF9] border-b border-teal-100 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-peacockGreen">Rental Categories</h2>
                    <p class="text-[11px] text-slate-500"><?= count($rentalCategories) ?> Categories </p>
                </div>
            </div>
            <button type="button" onclick="openAddCatModal('rental')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-peacockGreen hover:bg-peacockBlue text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Rental</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 sm:pl-5 pr-2 w-10">#</th>
                        <th class="py-3 px-2">Category</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 sm:pr-5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="tbody-rental" class="divide-y divide-slate-100">
                    <?php if (empty($rentalCategories)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">No rental categories yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rentalCategories as $idx => $cat): ?>
                            <tr id="cat-row-<?= (int)$cat['id'] ?>" class="cat-pag-row hover:bg-slate-50/80 transition <?= $cat['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 sm:pl-5 pr-2 font-mono text-slate-400 row-index"><?= $idx + 1 ?></td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <?php if (!empty($cat['image'])): ?>
                                            <img
                                                src="<?= htmlspecialchars($cat['image']) ?>"
                                                alt="<?= htmlspecialchars($cat['name']) ?>"
                                                class="category-thumb rounded-xl border border-slate-200 shrink-0"
                                                loading="lazy">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-teal-50/70 border border-teal-100 text-peacockGreen flex items-center justify-center shrink-0">
                                                <svg class="w-4 h-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="min-w-0">
                                            <span id="cat-name-<?= (int)$cat['id'] ?>" class="block font-semibold text-[13px] truncate <?= $cat['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($cat['name']) ?>
                                            </span>
                                            <span class="sm:hidden text-[10px] text-slate-400"><?= (int)$cat['product_count'] ?> Items</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$cat['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$cat['id'] ?>"
                                            data-status="<?= (int)$cat['status'] ?>"
                                            data-active-bg="bg-peacockGreen"
                                            data-active-text="text-peacockGreen"
                                            onclick="toggleCategoryStatus(<?= (int)$cat['id'] ?>)"
                                            title="<?= $cat['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $cat['status'] ? 'bg-peacockGreen' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$cat['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $cat['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$cat['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $cat['status'] ? 'text-peacockGreen' : 'text-slate-400' ?>">
                                            <?= $cat['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 sm:pr-5 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button"
                                            title="Edit Category"
                                            onclick="openEditCatModal(<?= (int)$cat['id'] ?>, '<?= htmlspecialchars(addslashes($cat['name'])) ?>', 'rental', '<?= htmlspecialchars(addslashes($cat['image'] ?? '')) ?>')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Category"
                                            onclick="openDeleteCatModal(<?= (int)$cat['id'] ?>, '<?= htmlspecialchars(addslashes($cat['name'])) ?>', 'Jewellery Rentals')"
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
        <div id="pag-bar-rental" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-rental" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-rental" class="flex items-center gap-1"></div>
        </div>
    </div>

    <!-- RIGHT 50%: JEWELLERY SELLING CATEGORIES -->
    <div id="sellingCategoryCard" class="hidden xl:flex bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden flex-col">
        <div class="px-4 sm:px-5 py-4 bg-[#F2F8FB] border-b border-sky-100 flex flex-wrap justify-between items-center gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
                <div>
                    <h2 class="text-sm font-bold text-peacockBlue">Selling Categories</h2>
                    <p class="text-[11px] text-slate-500"><?= count($sellingCategories) ?> Categories </p>
                </div>
            </div>
            <button type="button" onclick="openAddCatModal('sale')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-[11px] font-semibold shadow-xs transition">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                <span>Add Selling</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-slate-100 text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50/50">
                        <th class="py-3 pl-4 sm:pl-5 pr-2 w-10">#</th>
                        <th class="py-3 px-2">Category</th>
                        <th class="py-3 px-2 text-center hidden sm:table-cell">Items</th>
                        <th class="py-3 px-2 text-center">Status</th>
                        <th class="py-3 pl-2 pr-4 sm:pr-5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="tbody-sale" class="divide-y divide-slate-100">
                    <?php if (empty($sellingCategories)): ?>
                        <tr class="empty-placeholder-row">
                            <td colspan="5" class="py-10 text-center text-slate-400">No selling categories yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($sellingCategories as $idx => $cat): ?>
                            <tr id="cat-row-<?= (int)$cat['id'] ?>" class="cat-pag-row hover:bg-slate-50/80 transition <?= $cat['status'] ? '' : 'bg-slate-50/40' ?>">
                                <td class="py-3.5 pl-4 sm:pl-5 pr-2 font-mono text-slate-400 row-index"><?= $idx + 1 ?></td>
                                <td class="py-3.5 px-2">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <?php if (!empty($cat['image'])): ?>
                                            <img src="<?= htmlspecialchars($cat['image']) ?>" alt="<?= htmlspecialchars($cat['name']) ?>"
                                                class="category-thumb rounded-xl border border-slate-200 shrink-0"
                                                loading="lazy">
                                        <?php else: ?>
                                            <div class="w-10 h-10 rounded-xl bg-sky-50/80 border border-sky-100 text-peacockBlue flex items-center justify-center shrink-0">
                                                <svg class="w-4 h-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="min-w-0">
                                            <span id="cat-name-<?= (int)$cat['id'] ?>" class="block font-semibold text-[13px] truncate <?= $cat['status'] ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                                                <?= htmlspecialchars($cat['name']) ?>
                                            </span>
                                            <span class="sm:hidden text-[10px] text-slate-400"><?= (int)$cat['product_count'] ?> Items</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-2 text-center hidden sm:table-cell">
                                    <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium text-[11px]">
                                        <?= (int)$cat['product_count'] ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-2 text-center">
                                    <div class="inline-flex items-center justify-center gap-1.5">
                                        <button type="button"
                                            id="toggle-btn-<?= (int)$cat['id'] ?>"
                                            data-status="<?= (int)$cat['status'] ?>"
                                            data-active-bg="bg-peacockBlue"
                                            data-active-text="text-peacockBlue"
                                            onclick="toggleCategoryStatus(<?= (int)$cat['id'] ?>)"
                                            title="<?= $cat['status'] ? 'Click to Disable' : 'Click to Enable' ?>"
                                            class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none <?= $cat['status'] ? 'bg-peacockBlue' : 'bg-slate-300' ?>">
                                            <span id="toggle-knob-<?= (int)$cat['id'] ?>"
                                                class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out <?= $cat['status'] ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                                        </button>
                                        <span id="toggle-label-<?= (int)$cat['id'] ?>"
                                            class="hidden md:inline-block text-[11px] font-semibold w-10 text-left <?= $cat['status'] ? 'text-peacockBlue' : 'text-slate-400' ?>">
                                            <?= $cat['status'] ? 'Active' : 'Off' ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-3.5 pl-2 pr-4 sm:pr-5 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button"
                                            title="Edit Category"
                                            onclick="openEditCatModal(<?= (int)$cat['id'] ?>, '<?= htmlspecialchars(addslashes($cat['name'])) ?>', 'sale', '<?= htmlspecialchars(addslashes($cat['image'] ?? '')) ?>')"
                                            class="p-2 rounded-lg border border-slate-200 text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 transition">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button"
                                            title="Delete Category"
                                            onclick="openDeleteCatModal(<?= (int)$cat['id'] ?>, '<?= htmlspecialchars(addslashes($cat['name'])) ?>', 'Jewellery Selling')"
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
        <div id="pag-bar-sale" class="mt-auto px-4 py-3 bg-slate-50/70 border-t border-slate-100 flex items-center justify-between gap-2 text-[11px]">
            <span id="pag-info-sale" class="text-slate-500 font-medium">Showing 0–0 of 0</span>
            <div id="pag-btns-sale" class="flex items-center gap-1"></div>
        </div>
    </div>

</div>

<!-- POPUP MODAL: ADD CATEGORY WITH DRAG & DROP IMAGE -->
<div id="addCatModal" class="cat-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4">
    <div class="cat-modal-content bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden">
        <div class="px-6 py-4 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center">
            <h3 class="text-base font-bold text-peacockBlue">Add New Category</h3>
            <button type="button" onclick="closeCatModals()" class="text-slate-400 hover:text-slate-700">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-6 space-y-4 text-xs">
            <input type="hidden" name="section" id="addCatSection" value="rental">
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Category Name *</label>
                <input type="text" name="name" required placeholder="e.g., Bridal Jewellery" class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
            </div>

            <!-- Drag & Drop Image Upload -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Category Cover Image</label>
                <div id="addDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockBlue bg-slate-50/70 hover:bg-sky-50/40 rounded-2xl p-4 text-center cursor-pointer transition">
                    <input type="file" name="category_image" id="addCatImageInput" accept="image/jpeg,image/png,image/webp,image/gif" class="hidden">

                    <div id="addDropPlaceholder" class="py-3 space-y-1.5">
                        <div class="w-10 h-10 rounded-full bg-white border border-slate-200 text-peacockBlue flex items-center justify-center mx-auto shadow-2xs">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                            </svg>
                        </div>
                        <p class="font-semibold text-slate-700">Drag &amp; drop image here, or <span class="text-peacockBlue underline">browse</span></p>
                        <p class="text-[11px] text-slate-400">JPG, PNG, WEBP up to 5 MB</p>
                    </div>

                    <div id="addDropPreviewWrap" class="hidden relative">
                        <img id="addDropPreviewImg" src="" alt="Preview" class="category-upload-preview border border-slate-200">
                        <p id="addImageSize" class="text-xs text-slate-500 mt-2"></p>
                        <button type="button" onclick="clearDropZone('add', event)"
                            class="mt-2 inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-red-50 text-red-600 hover:bg-red-100 font-semibold text-[11px]">
                            Remove Image
                        </button>
                    </div>
                </div>
            </div>

            <div class="pt-3 border-t flex justify-end gap-3">
                <button type="button" onclick="closeCatModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="add_category" class="bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-5 py-2 rounded-xl transition">Save Category</button>
            </div>
        </form>
    </div>
</div>

<!-- POPUP MODAL: EDIT CATEGORY WITH DRAG & DROP IMAGE -->
<div id="editCatModal" class="cat-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4">
    <div class="cat-modal-content bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden">
        <div class="px-6 py-4 bg-[#F8FAFC] border-b border-slate-200 flex justify-between items-center">
            <h3 class="text-base font-bold text-peacockBlue">Edit Category</h3>
            <button type="button" onclick="closeCatModals()" class="text-slate-400 hover:text-slate-700">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-6 space-y-4 text-xs">
            <input type="hidden" name="cat_id" id="editCatId">
            <input type="hidden" name="remove_image" id="editRemoveImage" value="0">

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Category Name *</label>
                <input type="text" name="name" id="editCatName" required class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
            </div>

            <!-- Drag & Drop Image Upload -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Category Cover Image</label>
                <div id="editDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockBlue bg-slate-50/70 hover:bg-sky-50/40 rounded-2xl p-4 text-center cursor-pointer transition">
                    <input type="file" name="category_image" id="editCatImageInput" accept="image/jpeg,image/png,image/webp,image/gif" class="hidden">

                    <div id="editDropPlaceholder" class="py-3 space-y-1.5">
                        <div class="w-10 h-10 rounded-full bg-white border border-slate-200 text-peacockBlue flex items-center justify-center mx-auto shadow-2xs">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                            </svg>
                        </div>
                        <p class="font-semibold text-slate-700">Drag &amp; drop new image, or <span class="text-peacockBlue underline">browse</span></p>
                        <p class="text-[11px] text-slate-400">JPG, PNG, WEBP up to 5 MB</p>
                    </div>

                    <div id="editDropPreviewWrap" class="hidden relative">
                        <img id="editDropPreviewImg" src="" alt="Preview" class="category-upload-preview border border-slate-200">
                        <p id="editImageSize" class="text-xs text-slate-500 mt-2"></p>
                        <div class="mt-2 flex items-center justify-center gap-2">
                            <span class="px-2.5 py-1 rounded-lg bg-white border border-slate-200 text-slate-600 font-medium text-[11px]">Click or drop to replace</span>
                            <button type="button" onclick="clearDropZone('edit', event)"
                                class="px-2.5 py-1 rounded-lg bg-red-50 text-red-600 hover:bg-red-100 font-semibold text-[11px]">
                                Remove Image
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="pt-3 border-t flex justify-end gap-3">
                <button type="button" onclick="closeCatModals()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="edit_category" class="bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2 rounded-xl transition">Update Category</button>
            </div>
        </form>
    </div>
</div>

<!-- POPUP MODAL: CUSTOM DELETE CONFIRMATION -->
<div id="deleteCatModal" class="cat-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4">
    <div class="cat-modal-content bg-white w-full max-w-sm rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 class="text-base font-bold text-slate-800">Delete Category?</h3>
        <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to remove <strong id="delCatName" class="text-slate-800"></strong> from <span id="delCatSection" class="font-medium text-peacockBlue"></span>? Linked jewellery items will remain safe.
        </p>
        <form method="POST" class="preserve-scroll mt-5 flex items-center justify-center gap-3 text-xs">
            <input type="hidden" name="cat_id" id="delCatId">
            <button type="button" onclick="closeCatModals()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition">
                Cancel
            </button>
            <button type="submit" name="delete_category"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition">
                Yes, Delete
            </button>
        </form>
    </div>
</div>

<!-- FLOATING TOAST CONTAINER (TOP-RIGHT BELOW HEADER) -->
<div id="toastContainer" class="fixed top-20 right-4 sm:right-8 z-50 space-y-2 max-w-sm"></div>

<script>
    const addCatModal    = document.getElementById('addCatModal');
    const editCatModal   = document.getElementById('editCatModal');
    const deleteCatModal = document.getElementById('deleteCatModal');
    let toastTimer       = null;

    // ===== MOBILE CATEGORY SWITCHER =====
    function switchMobileCategoryTab(section) {
        const rentalCard  = document.getElementById('rentalCategoryCard');
        const sellingCard = document.getElementById('sellingCategoryCard');
        const rentalBtn   = document.getElementById('mobileTabRental');
        const saleBtn     = document.getElementById('mobileTabSale');

        if (!rentalCard || !sellingCard || !rentalBtn || !saleBtn) return;

        if (section === 'sale') {
            rentalCard.classList.add('hidden', 'xl:flex');
            rentalCard.classList.remove('flex');

            sellingCard.classList.remove('hidden');
            sellingCard.classList.add('flex');

            saleBtn.classList.add('bg-white', 'text-peacockBlue', 'shadow-xs');
            saleBtn.classList.remove('text-slate-600');

            rentalBtn.classList.remove('bg-white', 'text-peacockGreen', 'shadow-xs');
            rentalBtn.classList.add('text-slate-600');
        } else {
            sellingCard.classList.add('hidden', 'xl:flex');
            sellingCard.classList.remove('flex');

            rentalCard.classList.remove('hidden');
            rentalCard.classList.add('flex');

            rentalBtn.classList.add('bg-white', 'text-peacockGreen', 'shadow-xs');
            rentalBtn.classList.remove('text-slate-600');

            saleBtn.classList.remove('bg-white', 'text-peacockBlue', 'shadow-xs');
            saleBtn.classList.add('text-slate-600');
        }

        sessionStorage.setItem('sh_cat_mobile_tab', section);
    }

    // ===== PAGINATION (5 PER PAGE FOR EACH SECTION, MATCHING OCCASIONS PAGE) =====
    const CAT_ITEMS_PER_PAGE = 5;
    const catPageState = {
        rental: 1,
        sale: 1
    };

    function applyCategoryPagination(section) {
        const tbody  = document.getElementById('tbody-' + section);
        const infoEl = document.getElementById('pag-info-' + section);
        const btnsEl = document.getElementById('pag-btns-' + section);
        const barEl  = document.getElementById('pag-bar-' + section);
        if (!tbody || !infoEl || !btnsEl) return;

        const rows       = Array.from(tbody.querySelectorAll('tr.cat-pag-row'));
        const totalItems = rows.length;

        if (totalItems === 0) {
            infoEl.textContent = 'Showing 0–0 of 0';
            btnsEl.innerHTML   = '';
            if (barEl) barEl.classList.add('hidden');
            return;
        }

        if (barEl) barEl.classList.remove('hidden');

        const totalPages = Math.max(1, Math.ceil(totalItems / CAT_ITEMS_PER_PAGE));
        if (catPageState[section] > totalPages) catPageState[section] = totalPages;
        if (catPageState[section] < 1) catPageState[section] = 1;

        const currentPage = catPageState[section];
        const startIdx    = (currentPage - 1) * CAT_ITEMS_PER_PAGE;
        const endIdx      = startIdx + CAT_ITEMS_PER_PAGE;

        rows.forEach((row, idx) => {
            const badge = row.querySelector('.row-index');
            if (badge) badge.textContent = idx + 1;
            row.classList.toggle('hidden', idx < startIdx || idx >= endIdx);
        });

        const fromNum = startIdx + 1;
        const toNum   = Math.min(endIdx, totalItems);
        infoEl.textContent = `Showing ${fromNum}–${toNum} of ${totalItems}`;

        const activeBtnClass = section === 'sale'
            ? 'bg-peacockBlue text-white border-peacockBlue'
            : 'bg-peacockGreen text-white border-peacockGreen';

        let html = `
            <button type="button" onclick="goToCategoryPage('${section}', ${currentPage - 1})"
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
                <button type="button" onclick="goToCategoryPage('${section}', ${p})"
                        class="min-w-[26px] py-1 px-2 rounded-lg border font-semibold transition ${p === currentPage ? activeBtnClass : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}">
                    ${p}
                </button>
            `;
        }

        html += `
            <button type="button" onclick="goToCategoryPage('${section}', ${currentPage + 1})"
                    ${currentPage >= totalPages ? 'disabled' : ''}
                    class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 font-semibold disabled:opacity-40 hover:bg-slate-50">
                Next
            </button>
        `;

        btnsEl.innerHTML = html;
        sessionStorage.setItem('sh_cat_page_' + section, String(currentPage));
    }

    function goToCategoryPage(section, page) {
        catPageState[section] = page;
        applyCategoryPagination(section);
    }

    // ===== DRAG & DROP IMAGE HANDLER =====
    function setupDropZone(prefix) {
        const zone        = document.getElementById(prefix + 'DropZone');
        const input       = document.getElementById(prefix + 'CatImageInput');
        const placeholder = document.getElementById(prefix + 'DropPlaceholder');
        const previewWrap = document.getElementById(prefix + 'DropPreviewWrap');
        const previewImg  = document.getElementById(prefix + 'DropPreviewImg');

        if (!zone || !input) return;

        zone.addEventListener('click', () => input.click());

        ['dragenter', 'dragover'].forEach(evt => {
            zone.addEventListener(evt, e => {
                e.preventDefault();
                e.stopPropagation();
                zone.classList.add('border-peacockBlue', 'bg-sky-50/70');
            });
        });

        ['dragleave', 'drop'].forEach(evt => {
            zone.addEventListener(evt, e => {
                e.preventDefault();
                e.stopPropagation();
                zone.classList.remove('border-peacockBlue', 'bg-sky-50/70');
            });
        });

        zone.addEventListener('drop', e => {
            const files = e.dataTransfer?.files;

            if (files && files.length > 0) {
                const dt = new DataTransfer();
                dt.items.add(files[0]);
                input.files = dt.files;

                showImageSize(
                    files[0],
                    prefix === 'add' ? 'addImageSize' : 'editImageSize'
                );

                renderFilePreview(files[0]);
            }
        });

        input.addEventListener('change', () => {
            if (input.files && input.files[0]) {
                showImageSize(
                    input.files[0],
                    prefix === 'add' ? 'addImageSize' : 'editImageSize'
                );

                renderFilePreview(input.files[0]);
            }
        });

        function renderFilePreview(file) {
            if (!file.type.startsWith('image/')) {
                showToast('Please upload a valid image file (JPG, PNG, WEBP).', 'danger');
                return;
            }
            const reader = new FileReader();
            reader.onload = ev => {
                previewImg.src = ev.target.result;
                placeholder.classList.add('hidden');
                previewWrap.classList.remove('hidden');
                if (prefix === 'edit') {
                    document.getElementById('editRemoveImage').value = '0';
                }
            };
            reader.readAsDataURL(file);
        }
    }

    function clearDropZone(prefix, e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        const input       = document.getElementById(prefix + 'CatImageInput');
        const placeholder = document.getElementById(prefix + 'DropPlaceholder');
        const previewWrap = document.getElementById(prefix + 'DropPreviewWrap');
        const previewImg  = document.getElementById(prefix + 'DropPreviewImg');

        if (input) input.value = '';
        const sizeElement = document.getElementById(
            prefix === 'add' ? 'addImageSize' : 'editImageSize'
        );

        if (sizeElement) sizeElement.textContent = '';
        if (previewImg) previewImg.src = '';
        if (previewWrap) previewWrap.classList.add('hidden');
        if (placeholder) placeholder.classList.remove('hidden');
        if (prefix === 'edit') {
            document.getElementById('editRemoveImage').value = '1';
        }
    }

    setupDropZone('add');
    setupDropZone('edit');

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

        const style       = styles[type] || styles.success;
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
                animation:catToastIn .3s ease;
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
            toast.style.opacity   = '0';
            toast.style.transform = 'translateY(-8px)';
            toast.style.transition = 'all .25s ease';

            setTimeout(() => toast.remove(), 250);
        }
    }

    // Instant AJAX Enable/Disable without reloading or scrolling the page
    async function toggleCategoryStatus(catId) {
        const btn   = document.getElementById('toggle-btn-' + catId);
        const knob  = document.getElementById('toggle-knob-' + catId);
        const label = document.getElementById('toggle-label-' + catId);
        const name  = document.getElementById('cat-name-' + catId);
        const row   = document.getElementById('cat-row-' + catId);

        const currentStatus = parseInt(btn.dataset.status, 10);
        const nextStatus    = currentStatus === 1 ? 0 : 1;
        const activeBg      = btn.dataset.activeBg;
        const activeText    = btn.dataset.activeText;

        const formData = new FormData();
        formData.append('ajax_toggle', '1');
        formData.append('cat_id', catId);
        formData.append('new_status', nextStatus);

        try {
            const res  = await fetch('categories.php', {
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

    // Save & restore scroll for Add / Edit / Delete modal forms
    document.querySelectorAll('form.preserve-scroll').forEach(form => {
        form.addEventListener('submit', () => {
            sessionStorage.setItem('sh_cat_scrollY', window.scrollY);
        });
    });

    window.addEventListener('DOMContentLoaded', () => {
        // Restore active mobile tab
        const savedTab = sessionStorage.getItem('sh_cat_mobile_tab') || 'rental';
        switchMobileCategoryTab(savedTab);

        // Restore saved page numbers & apply 5-per-page pagination
        const savedRentalPage = parseInt(sessionStorage.getItem('sh_cat_page_rental') || '1', 10);
        const savedSalePage   = parseInt(sessionStorage.getItem('sh_cat_page_sale') || '1', 10);
        catPageState.rental   = isNaN(savedRentalPage) ? 1 : savedRentalPage;
        catPageState.sale     = isNaN(savedSalePage) ? 1 : savedSalePage;

        applyCategoryPagination('rental');
        applyCategoryPagination('sale');

        const savedY = sessionStorage.getItem('sh_cat_scrollY');
        if (savedY !== null) {
            window.scrollTo(0, parseInt(savedY, 10));
            sessionStorage.removeItem('sh_cat_scrollY');
        }
        <?php if ($toastMessage !== ''): ?>
            showToast(<?= json_encode($toastMessage) ?>, <?= json_encode($toastType) ?>);
        <?php endif; ?>
    });

    let catModalScrollPosition = 0;
    let catModalCloseTimer     = null;

    function openCategoryModal(modal) {
        clearTimeout(catModalCloseTimer);

        // Lock background scrolling
        if (!document.body.classList.contains('cat-modal-open')) {
            catModalScrollPosition   = window.scrollY;
            document.body.style.top  = `-${catModalScrollPosition}px`;
            document.body.classList.add('cat-modal-open');
        }

        // Hide other modals
        [addCatModal, editCatModal, deleteCatModal].forEach(m => {
            m.classList.remove('show');
        });

        modal.classList.add('show');
    }

    function openAddCatModal(sec) {
        clearDropZone('add');
        const targetSec = sec === 'sale' ? 'sale' : 'rental';
        document.getElementById('addCatSection').value = targetSec;
        sessionStorage.setItem('sh_cat_mobile_tab', targetSec);
        openCategoryModal(addCatModal);
    }

    function openEditCatModal(id, name, sec, imageUrl = '') {
        document.getElementById('editCatId').value          = id;
        document.getElementById('editCatName').value        = name;
        document.getElementById('editRemoveImage').value    = '0';
        document.getElementById('editCatImageInput').value  = '';

        const placeholder = document.getElementById('editDropPlaceholder');
        const previewWrap = document.getElementById('editDropPreviewWrap');
        const previewImg  = document.getElementById('editDropPreviewImg');

        if (imageUrl && imageUrl.trim() !== '') {
            previewImg.src = imageUrl;
            placeholder.classList.add('hidden');
            previewWrap.classList.remove('hidden');
        } else {
            previewImg.src = '';
            previewWrap.classList.add('hidden');
            placeholder.classList.remove('hidden');
        }

        openCategoryModal(editCatModal);
    }

    function openDeleteCatModal(id, name, sectionLabel) {
        document.getElementById('delCatId').value          = id;
        document.getElementById('delCatName').textContent  = name;
        document.getElementById('delCatSection').textContent = sectionLabel;

        openCategoryModal(deleteCatModal);
    }

    function closeCatModals() {
        const activeModal = [addCatModal, editCatModal, deleteCatModal]
            .find(m => m.classList.contains('show'));

        if (!activeModal) return;

        activeModal.classList.remove('show');

        catModalCloseTimer = setTimeout(() => {
            document.body.classList.remove('cat-modal-open');
            document.body.style.top = '';
            window.scrollTo(0, catModalScrollPosition);
        }, 350);
    }

    [addCatModal, editCatModal, deleteCatModal].forEach(modal => {
        modal.addEventListener('click', e => {
            if (e.target === modal) {
                closeCatModals();
            }
        });
    });

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            closeCatModals();
        }
    });

    function showImageSize(file, elementId) {
        const element = document.getElementById(elementId);

        if (!file) {
            element.textContent = '';
            return;
        }

        const size          = file.size;
        const formattedSize = size >= 1048576
            ? (size / 1048576).toFixed(2) + ' MB'
            : (size / 1024).toFixed(2) + ' KB';

        element.textContent = 'Image size: ' + formattedSize;
    }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>