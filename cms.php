<?php
// C:\xampp\htdocs\sh-ornate-admin\cms.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Ensure upload directories exist
$uploadDir = __DIR__ . '/uploads/cms/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// Ensure cms_pages table exists safely
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `cms_pages` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `slug` VARCHAR(100) NOT NULL,
        `title` VARCHAR(255) NOT NULL,
        `image_url` VARCHAR(255) NULL DEFAULT NULL,
        `content` MEDIUMTEXT NULL,
        `updated_by` INT(11) NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_slug` (`slug`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Ensure cms_faqs table exists safely
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `cms_faqs` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `category` VARCHAR(100) NOT NULL DEFAULT 'General',
        `question` VARCHAR(500) NOT NULL,
        `answer` MEDIUMTEXT NOT NULL,
        `image_url` VARCHAR(255) NULL DEFAULT NULL,
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `updated_by` INT(11) NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Auto-add `image_url` column if upgrading existing tables
try {
    $pageCols = $pdo->query("SHOW COLUMNS FROM `cms_pages`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('image_url', $pageCols, true)) {
        $pdo->exec("ALTER TABLE `cms_pages` ADD COLUMN `image_url` VARCHAR(255) NULL DEFAULT NULL AFTER `title`");
    }
    $faqCols = $pdo->query("SHOW COLUMNS FROM `cms_faqs`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('image_url', $faqCols, true)) {
        $pdo->exec("ALTER TABLE `cms_faqs` ADD COLUMN `image_url` VARCHAR(255) NULL DEFAULT NULL AFTER `answer`");
    }
} catch (Throwable $e) {
}

// Helper: Handle CMS Image Upload
function handleCmsImageUpload(string $fieldName, string $prefix, string $uploadDir, string $fallbackUrl = ''): string
{
    if (!empty($_FILES[$fieldName]['name']) && $_FILES[$fieldName]['error'] === UPLOAD_ERR_OK) {
        $ext     = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $allowed, true)) {
            $newName = $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES[$fieldName]['tmp_name'], $uploadDir . $newName)) {
                return 'uploads/cms/' . $newName;
            }
        }
    }
    return $fallbackUrl;
}

$toastMessage = '';
$toastType    = 'success';

// ============================================================
// 1. CMS PAGES HANDLERS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_page'])) {
    $title     = trim($_POST['title'] ?? '');
    $rawSlug   = trim($_POST['slug'] ?? '');
    $slug      = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $rawSlug !== '' ? $rawSlug : $title), '-'));
    $content   = $_POST['content'] ?? '';
    $imagePath = handleCmsImageUpload('page_image', 'page', $uploadDir, '');

    if ($title !== '' && $slug !== '') {
        try {
            $stmt = $pdo->prepare("INSERT INTO cms_pages (slug, title, image_url, content, updated_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$slug, $title, $imagePath, $content, $adminId]);
            logAdminAction($pdo, $adminId, 'CMS_PAGE_CREATED', "Created CMS page /$slug ($title)");
            $toastMessage = "Page \"$title\" (/$slug) created.";
            $toastType    = 'success';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $toastMessage = "Slug \"/$slug\" already exists. Please choose a different slug.";
                $toastType    = 'danger';
            } else {
                throw $e;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_page'])) {
    $pageId      = (int)($_POST['page_id'] ?? 0);
    $title       = trim($_POST['title'] ?? '');
    $rawSlug     = trim($_POST['slug'] ?? '');
    $slug        = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $rawSlug !== '' ? $rawSlug : $title), '-'));
    $content     = $_POST['content'] ?? '';
    $existingImg = trim($_POST['existing_image'] ?? '');
    $removeImg   = isset($_POST['remove_image']) && $_POST['remove_image'] === '1';
    $imagePath   = handleCmsImageUpload('page_image', 'page', $uploadDir, $removeImg ? '' : $existingImg);

    if ($pageId > 0 && $title !== '' && $slug !== '') {
        try {
            $pdo->prepare("UPDATE cms_pages SET slug = ?, title = ?, image_url = ?, content = ?, updated_by = ? WHERE id = ?")
                ->execute([$slug, $title, $imagePath, $content, $adminId, $pageId]);
            logAdminAction($pdo, $adminId, 'CMS_PAGE_UPDATED', "Updated CMS page ID #$pageId ($title)");
            $toastMessage = "\"$title\" page updated.";
            $toastType    = 'success';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $toastMessage = "Slug \"/$slug\" already exists. Please choose a different slug.";
                $toastType    = 'danger';
            } else {
                throw $e;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_page'])) {
    $pageId = (int)($_POST['page_id'] ?? 0);
    if ($pageId > 0) {
        $pdo->prepare("DELETE FROM cms_pages WHERE id = ?")->execute([$pageId]);
        logAdminAction($pdo, $adminId, 'CMS_PAGE_DELETED', "Deleted CMS page ID #$pageId");
        $toastMessage = "Page deleted permanently.";
        $toastType    = 'danger';
    }
}

// ============================================================
// 2. CMS FAQS HANDLERS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_faq'])) {
    $category  = trim($_POST['category'] ?? 'General') ?: 'General';
    $question  = trim($_POST['question'] ?? '');
    $answer    = trim($_POST['answer'] ?? '');
    $sortOrder = (int)($_POST['sort_order'] ?? 0);
    $isActive  = isset($_POST['is_active']) ? 1 : 0;
    $imagePath = handleCmsImageUpload('faq_image', 'faq', $uploadDir, '');

    if ($question !== '' && $answer !== '') {
        $stmt = $pdo->prepare("INSERT INTO cms_faqs (category, question, answer, image_url, sort_order, is_active, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$category, $question, $answer, $imagePath, $sortOrder, $isActive, $adminId]);
        logAdminAction($pdo, $adminId, 'CMS_FAQ_CREATED', "Created FAQ: $question");
        $toastMessage = "FAQ added successfully.";
        $toastType    = 'success';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_faq'])) {
    $faqId       = (int)($_POST['faq_id'] ?? 0);
    $category    = trim($_POST['category'] ?? 'General') ?: 'General';
    $question    = trim($_POST['question'] ?? '');
    $answer      = trim($_POST['answer'] ?? '');
    $sortOrder   = (int)($_POST['sort_order'] ?? 0);
    $isActive    = isset($_POST['is_active']) ? 1 : 0;
    $existingImg = trim($_POST['existing_image'] ?? '');
    $removeImg   = isset($_POST['remove_image']) && $_POST['remove_image'] === '1';
    $imagePath   = handleCmsImageUpload('faq_image', 'faq', $uploadDir, $removeImg ? '' : $existingImg);

    if ($faqId > 0 && $question !== '' && $answer !== '') {
        $pdo->prepare("UPDATE cms_faqs SET category = ?, question = ?, answer = ?, image_url = ?, sort_order = ?, is_active = ?, updated_by = ? WHERE id = ?")
            ->execute([$category, $question, $answer, $imagePath, $sortOrder, $isActive, $adminId, $faqId]);
        logAdminAction($pdo, $adminId, 'CMS_FAQ_UPDATED', "Updated FAQ ID #$faqId");
        $toastMessage = "FAQ updated successfully.";
        $toastType    = 'success';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_faq'])) {
    $faqId = (int)($_POST['faq_id'] ?? 0);
    if ($faqId > 0) {
        $pdo->prepare("DELETE FROM cms_faqs WHERE id = ?")->execute([$faqId]);
        logAdminAction($pdo, $adminId, 'CMS_FAQ_DELETED', "Deleted FAQ ID #$faqId");
        $toastMessage = "FAQ deleted permanently.";
        $toastType    = 'danger';
    }
}

// Track active tab across POST reloads
$activeCmsTab = (($_POST['active_tab'] ?? $_GET['tab'] ?? 'pages') === 'faqs') ? 'faqs' : 'pages';

// FETCH DATA
$pages = $pdo->query("SELECT * FROM cms_pages ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$faqs  = $pdo->query("SELECT * FROM cms_faqs ORDER BY sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);

// Distinct FAQ categories for filter
$faqCategories = array_values(array_unique(array_filter(array_map(fn($f) => trim((string)$f['category']), $faqs))));
sort($faqCategories);

require_once __DIR__ . '/includes/header.php';
?>
<style>
    @keyframes modalBackdropFade {
        from { opacity: 0; }
        to   { opacity: 1; }
    }
    @keyframes modalCardPop {
        from { opacity: 0; transform: translateY(12px) scale(0.96); }
        to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    .cms-modal-overlay:not(.hidden) {
        animation: modalBackdropFade 0.18s ease-out forwards;
    }
    .cms-modal-overlay:not(.hidden) > div {
        animation: modalCardPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }
</style>

<!-- CENTERED PAGES / FAQ SEGMENTED SWITCH -->
<div class="mb-5">
    <div class="w-full max-w-md mx-auto grid grid-cols-2 p-1.5 rounded-2xl bg-[#E9EEF3] border border-slate-200/80 gap-1.5">
        <button type="button" id="tabBtnPages" onclick="switchCmsTab('pages')"
            class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all <?= $activeCmsTab === 'pages' ? 'bg-white text-peacockBlue shadow-sm' : 'text-slate-600 hover:text-peacockBlue' ?>">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
            <span>Pages (<span id="tabBadgePages"><?= count($pages) ?></span>)</span>
        </button>

        <button type="button" id="tabBtnFaqs" onclick="switchCmsTab('faqs')"
            class="flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all <?= $activeCmsTab === 'faqs' ? 'bg-white text-peacockGreen shadow-sm' : 'text-slate-600 hover:text-peacockGreen' ?>">
            <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
            <span>FAQ (<span id="tabBadgeFaqs"><?= count($faqs) ?></span>)</span>
        </button>
    </div>
</div>

<!-- ===================================================================== -->
<!-- TAB PANEL 1: WEBSITE PAGES & POLICY LIST (SINGLE ROW, NO CONTENT)     -->
<!-- ===================================================================== -->
<div id="panelPages" class="<?= $activeCmsTab === 'pages' ? '' : 'hidden' ?> bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden">
    <div class="px-4 sm:px-6 py-4 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between gap-2">
        <div class="min-w-0">
            <div class="flex items-center gap-2">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockBlue shrink-0"></span>
                <h2 class="text-sm sm:text-base font-bold text-peacockBlue truncate">Pages & Policies</h2>
                <span id="pagesFilteredCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($pages) ?>)</span>
            </div>
            <p class="hidden sm:block text-[11px] text-slate-500 mt-0.5">Manage About, Rental Terms, Refund & Privacy pages</p>
        </div>

        <button type="button" onclick="openAddPageModal()"
            class="inline-flex items-center gap-1.5 bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold px-3.5 sm:px-4 py-2.5 rounded-xl shadow-xs transition shrink-0">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
            </svg>
            <span>Add Page</span>
        </button>
    </div>

    <!-- Search & Per-Page Controls -->
    <div class="p-3.5 sm:px-6 bg-slate-50/60 border-b border-slate-100 grid grid-cols-12 gap-2.5 text-xs">
        <div class="col-span-8 sm:col-span-9 lg:col-span-10 relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="pagesSearchInput" oninput="applyCmsFilters('pages', true)"
                placeholder="Search page title or /slug..."
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockBlue">
        </div>
        <div class="col-span-4 sm:col-span-3 lg:col-span-2">
            <select id="pagesPerPage" onchange="applyCmsFilters('pages', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockBlue">
                <option value="10" selected>Show 10</option>
                <option value="25">Show 25</option>
                <option value="50">Show 50</option>
                <option value="100">Show 100</option>
            </select>
        </div>
    </div>

    <!-- Pages Single-Row List (All Devices) -->
    <div id="pagesList" class="divide-y divide-slate-100">
        <?php foreach ($pages as $pg):
            $pgImg = trim((string)($pg['image_url'] ?? ''));
            $updatedStr = !empty($pg['updated_at']) ? date('d M Y', strtotime($pg['updated_at'])) : '—';
        ?>
            <div data-search="<?= htmlspecialchars(strtolower($pg['title'] . ' ' . $pg['slug'])) ?>"
                class="cms-page-row px-4 sm:px-6 py-3 flex items-center justify-between gap-3 hover:bg-slate-50/80 transition text-xs">

                <!-- Left: Banner Thumbnail + Title + Slug -->
                <div class="flex items-center gap-3 min-w-0 flex-1">
                    <?php if ($pgImg !== ''): ?>
                        <img src="<?= htmlspecialchars($pgImg) ?>" alt=""
                            class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl object-cover border border-slate-200 shrink-0">
                    <?php else: ?>
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-sky-50 border border-sky-100 text-peacockBlue flex items-center justify-center shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                        </div>
                    <?php endif; ?>

                    <div class="min-w-0 flex-1">
                        <div class="font-bold text-slate-800 text-[13px] truncate">
                            <?= htmlspecialchars($pg['title']) ?>
                        </div>
                        <div class="flex items-center gap-2 text-[11px] text-slate-400 mt-0.5 truncate">
                            <span class="font-mono text-peacockBlue bg-sky-50/80 px-1.5 py-0.5 rounded">/<?= htmlspecialchars($pg['slug']) ?></span>
                            <span class="hidden sm:inline">• Updated <?= $updatedStr ?></span>
                        </div>
                    </div>
                </div>

                <!-- Right: Edit & Delete Icon Buttons -->
                <div class="flex items-center gap-1.5 shrink-0">
                    <button type="button"
                        title="Edit Page"
                        onclick='openEditPageModal(<?= json_encode($pg, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                        class="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-600 hover:text-peacockBlue hover:border-peacockBlue/40 hover:bg-sky-50/50 font-semibold transition">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                        </svg>
                        <span class="hidden sm:inline text-[11px]">Edit</span>
                    </button>

                    <button type="button"
                        title="Delete Page"
                        onclick="openDeleteCmsModal('page', <?= (int)$pg['id'] ?>, '<?= htmlspecialchars(addslashes($pg['title'])) ?>')"
                        class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div id="pagesEmptyState" class="<?= empty($pages) ? '' : 'hidden' ?> py-12 px-4 text-center text-xs text-slate-400">
        No pages found. Click <strong>+ Add Page</strong> above to create your first website page.
    </div>

    <!-- Pages Pagination Bar -->
    <div id="pagesPaginationBar" class="px-4 sm:px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div id="pagesPageInfo" class="text-slate-500 font-medium">Showing 0–0 of 0</div>
        <div id="pagesPageButtons" class="flex flex-wrap items-center gap-1"></div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- TAB PANEL 2: FAQ MANAGER (SINGLE ROW LIST + POPUP EDIT/DELETE)        -->
<!-- ===================================================================== -->
<div id="panelFaqs" class="<?= $activeCmsTab === 'faqs' ? '' : 'hidden' ?> bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden">
    <div class="px-4 sm:px-6 py-4 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between gap-2">
        <div class="min-w-0">
            <div class="flex items-center gap-2">
                <span class="w-2.5 h-2.5 rounded-full bg-peacockGreen shrink-0"></span>
                <h2 class="text-sm sm:text-base font-bold text-peacockGreen truncate">Frequently Asked Questions</h2>
                <span id="faqsFilteredCount" class="text-[11px] text-slate-500 font-medium shrink-0">(<?= count($faqs) ?>)</span>
            </div>
            <p class="hidden sm:block text-[11px] text-slate-500 mt-0.5">Manage rental, deposit, shipping & customisation FAQs</p>
        </div>

        <button type="button" onclick="openAddFaqModal()"
            class="inline-flex items-center gap-1.5 bg-peacockGreen hover:bg-peacockBlue text-white text-xs font-semibold px-3.5 sm:px-4 py-2.5 rounded-xl shadow-xs transition shrink-0">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
            </svg>
            <span>Add FAQ</span>
        </button>
    </div>

    <!-- Search, Category, Status & Per-Page Filters -->
    <div class="p-3.5 sm:px-6 bg-slate-50/60 border-b border-slate-100 grid grid-cols-12 gap-2.5 text-xs">
        <div class="col-span-12 sm:col-span-5 relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input type="search" id="faqsSearchInput" oninput="applyCmsFilters('faqs', true)"
                placeholder="Search question or category..."
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
        </div>

        <div class="col-span-5 sm:col-span-3">
            <select id="faqsCatFilter" onchange="applyCmsFilters('faqs', true)"
                class="w-full px-2.5 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">All Categories</option>
                <?php foreach ($faqCategories as $fCat): ?>
                    <option value="<?= htmlspecialchars(strtolower($fCat)) ?>"><?= htmlspecialchars($fCat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-span-3 sm:col-span-2">
            <select id="faqsStatusFilter" onchange="applyCmsFilters('faqs', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white focus:outline-none focus:border-peacockGreen">
                <option value="">Status</option>
                <option value="1">Visible</option>
                <option value="0">Hidden</option>
            </select>
        </div>

        <div class="col-span-4 sm:col-span-2">
            <select id="faqsPerPage" onchange="applyCmsFilters('faqs', true)"
                class="w-full px-2 py-2 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 focus:outline-none focus:border-peacockGreen">
                <option value="10" selected>Show 10</option>
                <option value="25">Show 25</option>
                <option value="50">Show 50</option>
                <option value="100">Show 100</option>
            </select>
        </div>
    </div>

    <!-- FAQs Single-Row List -->
    <div id="faqsList" class="divide-y divide-slate-100">
        <?php foreach ($faqs as $faq):
            $faqImg = trim((string)($faq['image_url'] ?? ''));
            $isVis  = (int)$faq['is_active'] === 1;
        ?>
            <div data-search="<?= htmlspecialchars(strtolower($faq['question'] . ' ' . $faq['answer'] . ' ' . $faq['category'])) ?>"
                data-cat="<?= htmlspecialchars(strtolower(trim((string)$faq['category']))) ?>"
                data-status="<?= (int)$faq['is_active'] ?>"
                class="cms-faq-row px-4 sm:px-6 py-3 flex items-center justify-between gap-3 hover:bg-slate-50/80 transition text-xs <?= $isVis ? '' : 'bg-slate-50/50' ?>">

                <!-- Left: Optional Image + Question + Category & Order -->
                <div class="flex items-center gap-3 min-w-0 flex-1">
                    <?php if ($faqImg !== ''): ?>
                        <img src="<?= htmlspecialchars($faqImg) ?>" alt=""
                            class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl object-cover border border-slate-200 shrink-0">
                    <?php else: ?>
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-teal-50 border border-teal-100 text-peacockGreen flex items-center justify-center font-bold text-xs shrink-0">
                            ?
                        </div>
                    <?php endif; ?>

                    <div class="min-w-0 flex-1">
                        <div class="font-bold text-[13px] truncate <?= $isVis ? 'text-slate-800' : 'text-slate-400 line-through' ?>">
                            <?= htmlspecialchars($faq['question']) ?>
                        </div>
                        <div class="flex items-center gap-1.5 text-[11px] text-slate-400 mt-0.5 truncate">
                            <span class="px-1.5 py-0.5 rounded bg-teal-50 text-peacockGreen font-semibold text-[10px]">
                                <?= htmlspecialchars($faq['category']) ?>
                            </span>
                            <span>• Order #<?= (int)$faq['sort_order'] ?></span>
                            <span class="hidden sm:inline">• <?= $isVis ? '<span class="text-emerald-600 font-semibold">Visible</span>' : '<span class="text-slate-400">Hidden</span>' ?></span>
                        </div>
                    </div>
                </div>

                <!-- Right: Edit & Delete Buttons -->
                <div class="flex items-center gap-1.5 shrink-0">
                    <button type="button"
                        title="Edit FAQ"
                        onclick='openEditFaqModal(<?= json_encode($faq, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                        class="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-600 hover:text-peacockGreen hover:border-peacockGreen/40 hover:bg-teal-50/50 font-semibold transition">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                        </svg>
                        <span class="hidden sm:inline text-[11px]">Edit</span>
                    </button>

                    <button type="button"
                        title="Delete FAQ"
                        onclick="openDeleteCmsModal('faq', <?= (int)$faq['id'] ?>, '<?= htmlspecialchars(addslashes($faq['question'])) ?>')"
                        class="p-2 rounded-lg border border-red-100 bg-red-50/70 text-red-600 hover:bg-red-100 transition">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div id="faqsEmptyState" class="<?= empty($faqs) ? '' : 'hidden' ?> py-12 px-4 text-center text-xs text-slate-400">
        No FAQs match your filters. Click <strong>+ Add FAQ</strong> above to add one.
    </div>

    <!-- FAQs Pagination Bar -->
    <div id="faqsPaginationBar" class="px-4 sm:px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div id="faqsPageInfo" class="text-slate-500 font-medium">Showing 0–0 of 0</div>
        <div id="faqsPageButtons" class="flex flex-wrap items-center gap-1"></div>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 1: ADD NEW PAGE (WITH IMAGE UPLOAD)                             -->
<!-- ===================================================================== -->
<div id="addPageModal" class="hidden cms-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="bg-white w-full max-w-lg rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex justify-between items-center shrink-0">
            <h3 class="text-sm sm:text-base font-bold text-peacockBlue">Add Website / Policy Page</h3>
            <button type="button" onclick="closeCmsModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="active_tab" value="pages">

            <!-- Image Upload Dropzone -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Page Banner / Cover Image (Optional)</label>
                <div id="addPageDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockBlue rounded-xl h-28 text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                    <input type="file" name="page_image" id="addPageFileInput" accept="image/*" class="hidden">
                    <div id="addPageDropEmpty" class="px-3 py-2 flex items-center justify-center gap-2.5">
                        <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockBlue shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                        </div>
                        <div class="text-left">
                            <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockBlue underline">browse</span></p>
                            <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                        </div>
                    </div>
                    <div id="addPageDropPreview" class="hidden absolute inset-0">
                        <img id="addPagePreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                        <div class="absolute inset-x-0 bottom-0 py-1 px-2.5 bg-black/75 flex items-center justify-between text-[9px] text-white">
                            <span>Tap to replace</span>
                            <button type="button" onclick="clearCmsImageUpload(event, 'addPage')" class="text-red-300 hover:text-white font-bold">Remove</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Page Title *</label>
                    <input type="text" name="title" required placeholder="e.g., Rental Terms & Policy"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">URL Slug *</label>
                    <input type="text" name="slug" required placeholder="e.g., rental-terms"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 font-mono focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Page Content</label>
                <textarea name="content" rows="5" placeholder="Write page or policy content here..."
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue"></textarea>
            </div>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeCmsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="add_page" class="flex-1 sm:flex-none bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-5 py-2.5 rounded-xl transition">Create Page</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 2: EDIT PAGE (WITH IMAGE UPLOAD & CONTENT EDITOR)               -->
<!-- ===================================================================== -->
<div id="editPageModal" class="hidden cms-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="bg-white w-full max-w-lg rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex justify-between items-center shrink-0">
            <h3 class="text-sm sm:text-base font-bold text-peacockBlue">Edit Website / Policy Page</h3>
            <button type="button" onclick="closeCmsModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="active_tab" value="pages">
            <input type="hidden" name="page_id" id="editPageId">
            <input type="hidden" name="existing_image" id="editPageExistingImage">
            <input type="hidden" name="remove_image" id="editPageRemoveImage" value="0">

            <!-- Image Upload Dropzone -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Page Banner / Cover Image (Optional)</label>
                <div id="editPageDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockBlue rounded-xl h-28 text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                    <input type="file" name="page_image" id="editPageFileInput" accept="image/*" class="hidden">
                    <div id="editPageDropEmpty" class="px-3 py-2 flex items-center justify-center gap-2.5">
                        <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockBlue shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                        </div>
                        <div class="text-left">
                            <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockBlue underline">browse</span></p>
                            <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                        </div>
                    </div>
                    <div id="editPageDropPreview" class="hidden absolute inset-0">
                        <img id="editPagePreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                        <div class="absolute inset-x-0 bottom-0 py-1 px-2.5 bg-black/75 flex items-center justify-between text-[9px] text-white">
                            <span>Tap to replace</span>
                            <button type="button" onclick="clearCmsImageUpload(event, 'editPage')" class="text-red-300 hover:text-white font-bold">Remove</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Page Title *</label>
                    <input type="text" name="title" id="editPageTitle" required
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 font-semibold text-slate-800 focus:outline-none focus:border-peacockBlue">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">URL Slug *</label>
                    <input type="text" name="slug" id="editPageSlug" required
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 font-mono focus:outline-none focus:border-peacockBlue">
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Page Content</label>
                <textarea name="content" id="editPageContent" rows="6"
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 text-slate-700 leading-relaxed focus:outline-none focus:border-peacockBlue"></textarea>
            </div>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeCmsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="edit_page" class="flex-1 sm:flex-none bg-peacockBlue hover:bg-peacockGreen text-white font-semibold px-5 py-2.5 rounded-xl transition">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 3: ADD NEW FAQ (WITH IMAGE UPLOAD)                              -->
<!-- ===================================================================== -->
<div id="addFaqModal" class="hidden cms-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="bg-white w-full max-w-lg rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex justify-between items-center shrink-0">
            <h3 class="text-sm sm:text-base font-bold text-peacockGreen">Add New FAQ</h3>
            <button type="button" onclick="closeCmsModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="active_tab" value="faqs">

            <!-- Image Upload Dropzone -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Reference Image / Guide Photo (Optional)</label>
                <div id="addFaqDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockGreen rounded-xl h-28 text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                    <input type="file" name="faq_image" id="addFaqFileInput" accept="image/*" class="hidden">
                    <div id="addFaqDropEmpty" class="px-3 py-2 flex items-center justify-center gap-2.5">
                        <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockGreen shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                        </div>
                        <div class="text-left">
                            <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockGreen underline">browse</span></p>
                            <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                        </div>
                    </div>
                    <div id="addFaqDropPreview" class="hidden absolute inset-0">
                        <img id="addFaqPreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                        <div class="absolute inset-x-0 bottom-0 py-1 px-2.5 bg-black/75 flex items-center justify-between text-[9px] text-white">
                            <span>Tap to replace</span>
                            <button type="button" onclick="clearCmsImageUpload(event, 'addFaq')" class="text-red-300 hover:text-white font-bold">Remove</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-3 gap-3">
                <div class="col-span-2">
                    <label class="block font-semibold text-slate-700 mb-1">Category *</label>
                    <input type="text" name="category" value="Rentals" list="faqCategorySuggestions" required
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                    <datalist id="faqCategorySuggestions">
                        <option value="Rentals">
                        <option value="Security Deposit">
                        <option value="Delivery & Returns">
                        <option value="Customisation">
                        <option value="Selling & Purchases">
                    </datalist>
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Sort Order</label>
                    <input type="number" name="sort_order" value="0"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Question *</label>
                <input type="text" name="question" required placeholder="e.g., How is the security deposit refunded?"
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Answer *</label>
                <textarea name="answer" rows="4" required placeholder="Write clear, helpful answer..."
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen"></textarea>
            </div>

            <label class="inline-flex items-center gap-2 cursor-pointer select-none font-semibold text-slate-700">
                <input type="checkbox" name="is_active" value="1" checked class="rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen">
                <span>Publish immediately on storefront</span>
            </label>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeCmsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="add_faq" class="flex-1 sm:flex-none bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2.5 rounded-xl transition">Save FAQ</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 4: EDIT FAQ (WITH IMAGE UPLOAD)                                 -->
<!-- ===================================================================== -->
<div id="editFaqModal" class="hidden cms-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-3 sm:p-4">
    <div class="bg-white w-full max-w-lg rounded-2xl shadow-2xl border border-slate-200 overflow-hidden max-h-[90vh] flex flex-col">
        <div class="px-4 sm:px-6 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex justify-between items-center shrink-0">
            <h3 class="text-sm sm:text-base font-bold text-peacockGreen">Edit FAQ</h3>
            <button type="button" onclick="closeCmsModals()" class="w-7 h-7 rounded-lg hover:bg-slate-200/70 text-slate-500 grid place-items-center text-sm font-bold">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data" class="preserve-scroll p-4 sm:p-6 overflow-y-auto space-y-3.5 text-xs">
            <input type="hidden" name="active_tab" value="faqs">
            <input type="hidden" name="faq_id" id="editFaqId">
            <input type="hidden" name="existing_image" id="editFaqExistingImage">
            <input type="hidden" name="remove_image" id="editFaqRemoveImage" value="0">

            <!-- Image Upload Dropzone -->
            <div>
                <label class="block font-semibold text-slate-700 mb-1">Reference Image / Guide Photo (Optional)</label>
                <div id="editFaqDropZone"
                    class="relative border-2 border-dashed border-slate-300 hover:border-peacockGreen rounded-xl h-28 text-center cursor-pointer transition bg-slate-50/70 flex items-center justify-center overflow-hidden">
                    <input type="file" name="faq_image" id="editFaqFileInput" accept="image/*" class="hidden">
                    <div id="editFaqDropEmpty" class="px-3 py-2 flex items-center justify-center gap-2.5">
                        <div class="w-8 h-8 rounded-full bg-white shadow-2xs border border-slate-200 flex items-center justify-center text-peacockGreen shrink-0">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                        </div>
                        <div class="text-left">
                            <p class="font-semibold text-slate-700 text-[11px]">Drop image or <span class="text-peacockGreen underline">browse</span></p>
                            <p class="text-[10px] text-slate-400">JPG, PNG, WEBP</p>
                        </div>
                    </div>
                    <div id="editFaqDropPreview" class="hidden absolute inset-0">
                        <img id="editFaqPreviewImg" src="" alt="Preview" class="w-full h-full object-contain bg-white p-1.5">
                        <div class="absolute inset-x-0 bottom-0 py-1 px-2.5 bg-black/75 flex items-center justify-between text-[9px] text-white">
                            <span>Tap to replace</span>
                            <button type="button" onclick="clearCmsImageUpload(event, 'editFaq')" class="text-red-300 hover:text-white font-bold">Remove</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-3 gap-3">
                <div class="col-span-2">
                    <label class="block font-semibold text-slate-700 mb-1">Category *</label>
                    <input type="text" name="category" id="editFaqCategory" list="faqCategorySuggestions" required
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Sort Order</label>
                    <input type="number" name="sort_order" id="editFaqSortOrder"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Question *</label>
                <input type="text" name="question" id="editFaqQuestion" required
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 font-semibold text-slate-800 focus:outline-none focus:border-peacockGreen">
            </div>

            <div>
                <label class="block font-semibold text-slate-700 mb-1">Answer *</label>
                <textarea name="answer" id="editFaqAnswer" rows="4" required
                    class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen"></textarea>
            </div>

            <label class="inline-flex items-center gap-2 cursor-pointer select-none font-semibold text-slate-700">
                <input type="checkbox" name="is_active" id="editFaqIsActive" value="1" class="rounded border-slate-300 text-peacockGreen focus:ring-peacockGreen">
                <span>Visible on storefront</span>
            </label>

            <div class="pt-3 border-t flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeCmsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>
                <button type="submit" name="edit_faq" class="flex-1 sm:flex-none bg-peacockGreen hover:bg-peacockBlue text-white font-semibold px-5 py-2.5 rounded-xl transition">Update FAQ</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================================================================== -->
<!-- MODAL 5: DELETE CONFIRMATION POPUP (PAGES & FAQS)                     -->
<!-- ===================================================================== -->
<div id="deleteCmsModal" class="hidden cms-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
    <div class="bg-white w-full max-w-md rounded-2xl shadow-2xl border border-slate-200 overflow-hidden p-6 text-center">
        <div class="w-12 h-12 rounded-full bg-red-50 text-red-600 flex items-center justify-center mx-auto mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </div>
        <h3 id="delCmsHeading" class="text-base font-bold text-slate-800">Delete Page?</h3>
        <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
            Are you sure you want to permanently delete <strong id="delCmsTitle" class="text-slate-800"></strong>? This action cannot be undone.
        </p>

        <form method="POST" class="preserve-scroll mt-5 flex items-center justify-center gap-3 text-xs">
            <input type="hidden" name="active_tab" id="delCmsActiveTab" value="pages">
            <input type="hidden" name="page_id" id="delCmsPageId" value="">
            <input type="hidden" name="faq_id" id="delCmsFaqId" value="">

            <button type="button" onclick="closeCmsModals()"
                class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-semibold transition">
                Cancel
            </button>
            <button type="submit" id="delCmsSubmitBtn" name="delete_page"
                class="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold shadow-xs transition">
                Yes, Delete
            </button>
        </form>
    </div>
</div>

<!-- FLOATING TOAST -->
<?php if ($toastMessage !== ''): ?>
<div id="cmsToast" class="fixed top-20 sm:top-24 right-4 sm:right-8 z-50 flex items-center gap-3 border shadow-lg rounded-2xl px-4 py-3 text-xs font-semibold max-w-[calc(100vw-2rem)] sm:max-w-sm
    <?= $toastType === 'danger' ? 'bg-red-50 border-red-300 text-red-900' : 'bg-emerald-50 border-emerald-300 text-emerald-950' ?>">
    <span><?= htmlspecialchars($toastMessage) ?></span>
    <button type="button" onclick="document.getElementById('cmsToast').remove()" class="opacity-60 hover:opacity-100">✕</button>
</div>
<script>setTimeout(() => { const t = document.getElementById('cmsToast'); if (t) t.remove(); }, 3500);</script>
<?php endif; ?>

<script>
const cmsPaginationState = {
    pages: { page: 1 },
    faqs:  { page: 1 }
};

function switchCmsTab(tab) {
    const isPages = tab === 'pages';
    document.getElementById('panelPages').classList.toggle('hidden', !isPages);
    document.getElementById('panelFaqs').classList.toggle('hidden', isPages);

    const pBtn = document.getElementById('tabBtnPages');
    const fBtn = document.getElementById('tabBtnFaqs');

    if (isPages) {
        pBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all bg-white text-peacockBlue shadow-sm';
        fBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all text-slate-600 hover:text-peacockGreen';
    } else {
        fBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all bg-white text-peacockGreen shadow-sm';
        pBtn.className = 'flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-xs font-bold transition-all text-slate-600 hover:text-peacockBlue';
    }
}

/* ============================================================
   IMAGE UPLOAD DROPZONE HELPER
   ============================================================ */
function bindCmsImageDrop(prefix) {
    const zone  = document.getElementById(prefix + 'DropZone');
    const input = document.getElementById(prefix + 'FileInput');
    const img   = document.getElementById(prefix + 'PreviewImg');
    const prev  = document.getElementById(prefix + 'DropPreview');
    const empty = document.getElementById(prefix + 'DropEmpty');
    if (!zone || !input || !img || !prev || !empty) return;

    input.addEventListener('click', e => e.stopPropagation());
    zone.addEventListener('click', () => input.click());

    const showFile = file => {
        if (!file || (file.type && !file.type.startsWith('image/'))) return;
        const remFlag = document.getElementById(prefix + 'RemoveImage');
        if (remFlag) remFlag.value = '0';

        img.src = URL.createObjectURL(file);
        prev.classList.remove('hidden');
        empty.classList.add('hidden');
    };

    input.addEventListener('change', () => {
        if (input.files && input.files[0]) showFile(input.files[0]);
    });

    ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, e => {
        e.preventDefault();
        zone.classList.add('border-peacockBlue', 'bg-slate-100/70');
    }));
    ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, e => {
        e.preventDefault();
        zone.classList.remove('border-peacockBlue', 'bg-slate-100/70');
    }));

    zone.addEventListener('drop', e => {
        const f = e.dataTransfer?.files?.[0];
        if (f) {
            const dt = new DataTransfer();
            dt.items.add(f);
            input.files = dt.files;
            showFile(f);
        }
    });
}

function setCmsImagePreview(prefix, imageUrl) {
    const input   = document.getElementById(prefix + 'FileInput');
    const img     = document.getElementById(prefix + 'PreviewImg');
    const prev    = document.getElementById(prefix + 'DropPreview');
    const empty   = document.getElementById(prefix + 'DropEmpty');
    const remFlag = document.getElementById(prefix + 'RemoveImage');

    if (input) input.value = '';
    if (remFlag) remFlag.value = '0';

    if (imageUrl) {
        img.src = imageUrl;
        prev.classList.remove('hidden');
        empty.classList.add('hidden');
    } else {
        img.src = '';
        prev.classList.add('hidden');
        empty.classList.remove('hidden');
    }
}

function clearCmsImageUpload(e, prefix) {
    e.stopPropagation();
    setCmsImagePreview(prefix, '');
    const remFlag = document.getElementById(prefix + 'RemoveImage');
    if (remFlag) remFlag.value = '1';
}

/* ============================================================
   FILTERS & PAGINATION
   ============================================================ */
function applyCmsFilters(type, resetPage = false) {
    if (resetPage) cmsPaginationState[type].page = 1;

    const isPages = type === 'pages';
    const search  = (document.getElementById(isPages ? 'pagesSearchInput' : 'faqsSearchInput')?.value || '').toLowerCase().trim();
    const cat     = isPages ? '' : (document.getElementById('faqsCatFilter')?.value || '');
    const status  = isPages ? '' : (document.getElementById('faqsStatusFilter')?.value || '');
    const perPage = parseInt(document.getElementById(isPages ? 'pagesPerPage' : 'faqsPerPage')?.value || '10', 10);

    const rows    = Array.from(document.querySelectorAll(isPages ? '.cms-page-row' : '.cms-faq-row'));
    const visible = [];

    rows.forEach(row => {
        const matchesSearch = !search || (row.dataset.search || '').includes(search);
        const matchesCat    = !cat || (row.dataset.cat || '') === cat;
        const matchesStatus = status === '' || (row.dataset.status || '') === status;

        const ok = matchesSearch && matchesCat && matchesStatus;
        row.classList.toggle('hidden', !ok);
        if (ok) visible.push(row);
    });

    const total   = visible.length;
    const maxPage = Math.max(1, Math.ceil(total / perPage));
    if (cmsPaginationState[type].page > maxPage) cmsPaginationState[type].page = maxPage;

    const page  = cmsPaginationState[type].page;
    const start = (page - 1) * perPage;
    const end   = start + perPage;

    visible.forEach((row, idx) => {
        row.style.display = (idx >= start && idx < end) ? '' : 'none';
    });

    document.getElementById(isPages ? 'pagesFilteredCount' : 'faqsFilteredCount').textContent = `(${total})`;
    document.getElementById(isPages ? 'pagesPageInfo' : 'faqsPageInfo').textContent =
        total === 0 ? 'Showing 0–0 of 0' : `Showing ${start + 1}–${Math.min(end, total)} of ${total}`;

    const emptyEl = document.getElementById(isPages ? 'pagesEmptyState' : 'faqsEmptyState');
    const listEl  = document.getElementById(isPages ? 'pagesList' : 'faqsList');
    if (emptyEl) emptyEl.classList.toggle('hidden', total > 0);
    if (listEl) listEl.classList.toggle('hidden', total === 0);

    const btnWrap = document.getElementById(isPages ? 'pagesPageButtons' : 'faqsPageButtons');
    if (!btnWrap) return;
    btnWrap.innerHTML = '';

    if (total <= perPage) return;

    const activeCls = isPages
        ? 'bg-peacockBlue text-white border-peacockBlue'
        : 'bg-peacockGreen text-white border-peacockGreen';

    const prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.textContent = '‹';
    prevBtn.disabled = page === 1;
    prevBtn.className = 'min-w-[28px] px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 text-xs font-semibold disabled:opacity-40 hover:bg-slate-50';
    prevBtn.onclick = () => { cmsPaginationState[type].page = page - 1; applyCmsFilters(type, false); };
    btnWrap.appendChild(prevBtn);

    for (let p = 1; p <= maxPage; p++) {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = p;
        b.className = `min-w-[28px] px-2 py-1 rounded-lg border text-xs font-semibold ${p === page ? activeCls : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'}`;
        b.onclick = () => { cmsPaginationState[type].page = p; applyCmsFilters(type, false); };
        btnWrap.appendChild(b);
    }

    const nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.textContent = '›';
    nextBtn.disabled = page === maxPage;
    nextBtn.className = 'min-w-[28px] px-2 py-1 rounded-lg border border-slate-200 bg-white text-slate-600 text-xs font-semibold disabled:opacity-40 hover:bg-slate-50';
    nextBtn.onclick = () => { cmsPaginationState[type].page = page + 1; applyCmsFilters(type, false); };
    btnWrap.appendChild(nextBtn);
}

/* ============================================================
   MODALS: ADD / EDIT / DELETE
   ============================================================ */
function openAddPageModal() {
    setCmsImagePreview('addPage', '');
    document.getElementById('addPageModal').classList.remove('hidden');
}

function openEditPageModal(pg) {
    if (!pg) return;
    document.getElementById('editPageId').value            = pg.id;
    document.getElementById('editPageTitle').value         = pg.title || '';
    document.getElementById('editPageSlug').value          = pg.slug || '';
    document.getElementById('editPageContent').value       = pg.content || '';
    document.getElementById('editPageExistingImage').value = pg.image_url || '';
    setCmsImagePreview('editPage', pg.image_url || '');
    document.getElementById('editPageModal').classList.remove('hidden');
}

function openAddFaqModal() {
    setCmsImagePreview('addFaq', '');
    document.getElementById('addFaqModal').classList.remove('hidden');
}

function openEditFaqModal(faq) {
    if (!faq) return;
    document.getElementById('editFaqId').value            = faq.id;
    document.getElementById('editFaqCategory').value      = faq.category || 'General';
    document.getElementById('editFaqSortOrder').value     = faq.sort_order || 0;
    document.getElementById('editFaqQuestion').value      = faq.question || '';
    document.getElementById('editFaqAnswer').value        = faq.answer || '';
    document.getElementById('editFaqIsActive').checked    = parseInt(faq.is_active, 10) === 1;
    document.getElementById('editFaqExistingImage').value = faq.image_url || '';
    setCmsImagePreview('editFaq', faq.image_url || '');
    document.getElementById('editFaqModal').classList.remove('hidden');
}

function openDeleteCmsModal(type, id, title) {
    const isPage = type === 'page';
    document.getElementById('delCmsHeading').textContent   = isPage ? 'Delete Page?' : 'Delete FAQ?';
    document.getElementById('delCmsTitle').textContent     = title;
    document.getElementById('delCmsActiveTab').value       = isPage ? 'pages' : 'faqs';
    document.getElementById('delCmsPageId').value          = isPage ? id : '';
    document.getElementById('delCmsFaqId').value           = isPage ? '' : id;
    document.getElementById('delCmsSubmitBtn').name        = isPage ? 'delete_page' : 'delete_faq';
    document.getElementById('deleteCmsModal').classList.remove('hidden');
}

function closeCmsModals() {
    ['addPageModal', 'editPageModal', 'addFaqModal', 'editFaqModal', 'deleteCmsModal'].forEach(id => {
        document.getElementById(id)?.classList.add('hidden');
    });
}

['addPageModal', 'editPageModal', 'addFaqModal', 'editFaqModal', 'deleteCmsModal'].forEach(id => {
    document.getElementById(id)?.addEventListener('click', e => {
        if (e.target.id === id) closeCmsModals();
    });
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeCmsModals();
});

document.querySelectorAll('form.preserve-scroll').forEach(form => {
    form.addEventListener('submit', () => {
        sessionStorage.setItem('sh_cms_scrollY', window.scrollY);
    });
});

window.addEventListener('DOMContentLoaded', () => {
    ['addPage', 'editPage', 'addFaq', 'editFaq'].forEach(bindCmsImageDrop);

    applyCmsFilters('pages', true);
    applyCmsFilters('faqs', true);

    const savedY = sessionStorage.getItem('sh_cms_scrollY');
    if (savedY !== null) {
        window.scrollTo(0, parseInt(savedY, 10));
        sessionStorage.removeItem('sh_cms_scrollY');
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>