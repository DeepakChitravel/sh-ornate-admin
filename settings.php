<?php
// C:\xampp\htdocs\sh-ornate-admin\settings.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// 1. Ensure `site_settings`, `system_settings`, and `delivery_pincodes` tables exist safely
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `site_settings` (
            `setting_key` VARCHAR(100) NOT NULL,
            `setting_value` TEXT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`setting_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `system_settings` (
            `setting_key` VARCHAR(80) PRIMARY KEY,
            `setting_value` VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `delivery_pincodes` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `state_code` VARCHAR(10) NOT NULL,
            `state_name` VARCHAR(80) NOT NULL,
            `pincode` VARCHAR(10) NOT NULL UNIQUE,
            `description` VARCHAR(255) NOT NULL DEFAULT '',
            `shipping_charge` DECIMAL(10,2) NOT NULL DEFAULT 150.00,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
}

// Ensure banner & asset upload directories exist
$bannerUploadDir = __DIR__ . '/uploads/banners/';
if (!is_dir($bannerUploadDir)) {
    @mkdir($bannerUploadDir, 0775, true);
}
$fontUploadDir = __DIR__ . '/uploads/fonts/';
if (!is_dir($fontUploadDir)) {
    @mkdir($fontUploadDir, 0775, true);
}
// Default 3 Banners JSON structure
$defaultBanners = [
    [
        'id'       => 1,
        'title'    => 'Where Every Occasion Becomes an Expression of Elegance.',
        'subtitle' => 'Curated artificial jewellery for weddings, festivals and every special moment.',
        'cta_text' => 'Explore Rentals',
        'cta_link' => 'rent.php?mode=rent',
        'image'    => '',
        'active'   => 1
    ],
    [
        'id'       => 2,
        'title'    => 'Royal Bridal & Temple Jewellery Edit',
        'subtitle' => 'Handcrafted heirloom-inspired sets available for rent and outright purchase.',
        'cta_text' => 'Shop Collection',
        'cta_link' => 'rent.php?mode=sale',
        'image'    => '',
        'active'   => 1
    ],
    [
        'id'       => 3,
        'title'    => 'Exclusive Offers & Complimentary Gifts',
        'subtitle' => 'Unlock curated bridal gifts on eligible rental and purchase orders.',
        'cta_text' => 'View Offers',
        'cta_link' => 'offers.php',
        'image'    => '',
        'active'   => 1
    ]
];

// Clean, non-duplicated default settings
$defaults = [
    // --- 1. Business & Store Identity ---
    'business_name'          => 'SH ORNATE',
    'store_tagline'          => 'Beyond Adornment',
    'company_logo'           => 'uploads/logo.png',
    'favicon'                => 'uploads/favicon.ico',
    'business_email'         => 'care@shornate.com',
    'contact_number'         => '+91 98765 43210',
    'whatsapp_number'        => '919876543210',
    'business_address'       => 'Bengaluru, Karnataka, India',
    'business_city'          => 'Bengaluru',
    'business_state'         => 'Karnataka',
    'business_country'       => 'India',
    'business_pincode'       => '560001',
    'gstin_number'           => '',
    'business_reg_number'    => '',
    'website_url'            => 'https://shornate.com',
    'store_currency'         => 'INR',
    'store_timezone'         => 'Asia/Kolkata',
    'date_format'            => 'DD-MM-YYYY',
    'time_format'            => '12 Hours',

    // --- 2. Color Customization ---
    'header_bg_color'        => '#063C37',
    'header_text_color'      => '#FFFDF9',
    'footer_bg_color'        => '#063C37',
    'footer_text_color'      => '#F5EFE6',
    'product_bg_color'       => '#FFFFFF',
    'product_text_color'     => '#1E293B',
    'site_bg_color'          => '#FFFDF9',
    'site_text_color'        => '#1E293B',
    'button_bg_color'        => '#07564C',
    'button_text_color'      => '#FFFFFF',
    'color_primary'          => '#063C37',
    'color_secondary'        => '#07564C',
    'color_gold'             => '#C59638',
    'color_bg'               => '#FFFDF9',
    // --- 2B. Font Customization ---
    'font_heading'                   => 'Cormorant Garamond',
    'font_body'                      => 'Plus Jakarta Sans',
    'font_scale'                     => '100',
    'custom_heading_font_file'       => '',
    'custom_body_font_file'          => '',
    'heading_font_list'              => json_encode([
        ['name' => 'Cormorant Garamond', 'type' => 'google', 'file' => ''],
        ['name' => 'Playfair Display',   'type' => 'google', 'file' => ''],
        ['name' => 'Cinzel',             'type' => 'google', 'file' => ''],
        ['name' => 'Lora',               'type' => 'google', 'file' => ''],
    ]),
    'body_font_list'                 => json_encode([
        ['name' => 'Plus Jakarta Sans',  'type' => 'google', 'file' => ''],
        ['name' => 'Inter',              'type' => 'google', 'file' => ''],
        ['name' => 'Poppins',            'type' => 'google', 'file' => ''],
        ['name' => 'Montserrat',         'type' => 'google', 'file' => ''],
    ]),

    // --- 9. GST, Tax & Invoicing ---
    'gst_enabled'                    => '1',
    'tax_inclusive_pricing'          => '1',
    'sale_gst_percentage'            => '3',
    'sale_hsn_code'                  => '7117',
    'rental_gst_percentage'          => '18',
    'rental_sac_code'                => '9973',
    'invoice_prefix'                 => 'SHO-',



    // --- Extended Delivery & Checkout Rules ---
    'reverse_pickup_fee'             => '150',
    'store_pickup_enabled'           => '1',
    'home_trial_enabled'             => '0',
    'home_trial_fee'                 => '299',
    'cod_available_for_rental'       => '0',
    'cod_max_order_limit'            => '5000',

    // --- Legal Policy Links ---
    'rental_terms_url'               => 'rental-terms.php',
    'return_refund_policy_url'       => 'refund-policy.php',
    'privacy_policy_url'             => 'privacy-policy.php',

    // --- 3. Homepage 3 Banners ---
    'home_banners'           => json_encode($defaultBanners, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),

    // --- 4. Delivery & Logistics ---
    // --- 4. Delivery & Logistics ---
    'delivery_fee'           => '150',
    'free_delivery_above'    => '2999',
    'weight_slabs'           => '[]',
    'distance_slabs'         => '[]',


    // --- 6. Social & WhatsApp ---
    'social_instagram'       => 'https://instagram.com/shornate',
    'social_facebook'        => 'https://facebook.com/shornate',
    'social_youtube'         => '',
    'social_pinterest'       => '',
    'whatsapp_prefill'       => 'Hello SH ORNATE! I would like to enquire about jewellery availability.',

    // --- 7. Payment Gateways ---
    'razorpay_enabled'       => '1',
    'razorpay_key_id'        => '',
    'razorpay_key_secret'    => '',
    'upi_enabled'            => '1',
    'upi_id'                 => '',
    'upi_merchant_name'      => 'SH ORNATE',
    'cod_enabled'            => '1',

    // --- 8. Storefront Controls & SEO ---
    'maintenance_mode'       => '0',
    'low_stock_threshold'    => '2',
    'notify_new_order'       => '1',
    'seo_meta_description'   => 'Curated artificial & bridal jewellery for rent and purchase in Bengaluru — SH ORNATE.',
];

// Seed missing default keys
$seedStmt = $pdo->prepare("INSERT IGNORE INTO `site_settings` (`setting_key`, `setting_value`) VALUES (?, ?)");
foreach ($defaults as $k => $v) {
    $seedStmt->execute([$k, $v]);
}

// Import existing values from `system_settings` if present
try {
    $legacy = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $syncUpsert = $pdo->prepare("
        INSERT INTO `site_settings` (`setting_key`, `setting_value`)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE `setting_value` = IF(`setting_value` = '' OR `setting_value` IS NULL, VALUES(`setting_value`), `setting_value`)
    ");
    foreach ($legacy as $lk => $lv) {
        if (array_key_exists($lk, $defaults) && $lv !== '') {
            $syncUpsert->execute([$lk, $lv]);
        }
    }
} catch (Throwable $e) {
}

// Helper: Resolve admin/website image URL for preview
function resolveBannerPreviewUrl(?string $path): string
{
    $path = trim((string)$path);
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    $clean = ltrim(str_replace('\\', '/', $path), '/');
    if (file_exists(__DIR__ . '/' . $clean)) {
        return $clean;
    }
    if (file_exists(__DIR__ . '/../sh-ornate-website/' . $clean)) {
        return '/sh-ornate-website/' . $clean;
    }
    return $clean;
}

$indianStates = [
    'AN' => 'Andaman and Nicobar Islands',
    'AP' => 'Andhra Pradesh',
    'AR' => 'Arunachal Pradesh',
    'AS' => 'Assam',
    'BR' => 'Bihar',
    'CH' => 'Chandigarh',
    'CG' => 'Chhattisgarh',
    'DN' => 'Dadra and Nagar Haveli and Daman and Diu',
    'DL' => 'Delhi',
    'GA' => 'Goa',
    'GJ' => 'Gujarat',
    'HR' => 'Haryana',
    'HP' => 'Himachal Pradesh',
    'JK' => 'Jammu and Kashmir',
    'JH' => 'Jharkhand',
    'KA' => 'Karnataka',
    'KL' => 'Kerala',
    'LA' => 'Ladakh',
    'LD' => 'Lakshadweep',
    'MP' => 'Madhya Pradesh',
    'MH' => 'Maharashtra',
    'MN' => 'Manipur',
    'ML' => 'Meghalaya',
    'MZ' => 'Mizoram',
    'NL' => 'Nagaland',
    'OD' => 'Odisha',
    'PY' => 'Puducherry',
    'PB' => 'Punjab',
    'RJ' => 'Rajasthan',
    'SK' => 'Sikkim',
    'TN' => 'Tamil Nadu',
    'TS' => 'Telangana',
    'TR' => 'Tripura',
    'UP' => 'Uttar Pradesh',
    'UK' => 'Uttarakhand',
    'WB' => 'West Bengal',
];

// Helper: Fetch directly from Official India Post API (https://api.postalpincode.in)
function fetchIndiaPostApi(string $endpoint): array
{
    $url = 'https://api.postalpincode.in/' . ltrim($endpoint, '/');
    $raw = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (SH-Ornate-Admin)'
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 12]]);
        $raw = @file_get_contents($url, false, $ctx);
    }

    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded[0]['Status']) || $decoded[0]['Status'] !== 'Success') {
        return [];
    }
    return $decoded[0]['PostOffice'] ?? [];
}

// 3. Handle AJAX Pincode Operations
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pincode_ajax_action'])) {
    header('Content-Type: application/json');
    $act = $_POST['pincode_ajax_action'];

    try {
        if ($act === 'fetch_gov_api') {
            $stateCode = strtoupper(trim((string)($_POST['state_code'] ?? 'TN')));
            $stateName = $indianStates[$stateCode] ?? 'Tamil Nadu';
            $query     = trim((string)($_POST['query'] ?? ''));

            if ($query !== '') {
                if (preg_match('/^\d{6}$/', $query)) {
                    $rawOffices = fetchIndiaPostApi('pincode/' . $query);
                } else {
                    $rawOffices = fetchIndiaPostApi('postoffice/' . rawurlencode($query));
                }
            } else {
                $rawOffices = fetchIndiaPostApi('postoffice/' . rawurlencode($stateName));
            }

            $byPin = [];
            foreach ($rawOffices as $po) {
                $poState = trim((string)($po['State'] ?? ''));
                $pin     = trim((string)($po['Pincode'] ?? ''));
                if ($pin === '' || strlen($pin) !== 6) continue;

                if (!preg_match('/^\d{6}$/', $query) && strcasecmp($poState, $stateName) !== 0) {
                    continue;
                }

                $district = trim((string)($po['District'] ?? ''));
                $name     = trim((string)($po['Name'] ?? ''));
                $block    = trim((string)($po['Block'] ?? ''));

                if (!isset($byPin[$pin])) {
                    $areaParts = array_unique(array_filter([$district, $name, ($block !== 'NA' ? $block : '')]));
                    $byPin[$pin] = [
                        'pincode'     => $pin,
                        'state_name'  => $poState ?: $stateName,
                        'district'    => $district,
                        'description' => implode(' - ', array_slice($areaParts, 0, 2)),
                    ];
                }
            }

            ksort($byPin);
            echo json_encode([
                'ok'      => true,
                'state'   => $stateName,
                'count'   => count($byPin),
                'records' => array_values($byPin)
            ]);
            exit;
        }

        if ($act === 'bulk_import') {
            $stateCode = strtoupper(trim((string)($_POST['state_code'] ?? 'TN')));
            $stateName = $indianStates[$stateCode] ?? 'Tamil Nadu';
            $charge    = max(0, (float)($_POST['shipping_charge'] ?? 150));
            $items     = json_decode((string)($_POST['items'] ?? '[]'), true);

            if (!is_array($items) || count($items) === 0) {
                echo json_encode(['ok' => false, 'message' => 'No pincodes selected to import.']);
                exit;
            }

            $stmt = $pdo->prepare("
                INSERT INTO `delivery_pincodes` (`state_code`, `state_name`, `pincode`, `description`, `shipping_charge`, `is_active`)
                VALUES (?, ?, ?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE
                    `state_code` = VALUES(`state_code`),
                    `state_name` = VALUES(`state_name`),
                    `description` = VALUES(`description`),
                    `shipping_charge` = VALUES(`shipping_charge`),
                    `is_active` = 1
            ");

            $saved = 0;
            foreach ($items as $it) {
                $pin  = preg_replace('/\D/', '', (string)($it['pincode'] ?? ''));
                $desc = trim((string)($it['description'] ?? ''));
                if (strlen($pin) === 6) {
                    $stmt->execute([$stateCode, $stateName, $pin, $desc, $charge]);
                    $saved++;
                }
            }

            echo json_encode(['ok' => true, 'message' => "$saved pincodes saved for $stateName."]);
            exit;
        }

        if ($act === 'add') {
            $stateCode = strtoupper(trim((string)($_POST['state_code'] ?? 'TN')));
            $stateName = $indianStates[$stateCode] ?? 'Tamil Nadu';
            $pincode   = preg_replace('/\D/', '', (string)($_POST['pincode'] ?? ''));
            $desc      = trim((string)($_POST['description'] ?? ''));
            $charge    = max(0, (float)($_POST['shipping_charge'] ?? 150));
            $active    = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;

            if (strlen($pincode) !== 6) {
                echo json_encode(['ok' => false, 'message' => 'Enter a valid 6-digit Indian pincode.']);
                exit;
            }

            if ($desc === '') {
                $gov = fetchIndiaPostApi('pincode/' . $pincode);
                if (!empty($gov[0])) {
                    $desc = trim(($gov[0]['District'] ?? '') . ' - ' . ($gov[0]['Name'] ?? ''));
                    if (!empty($gov[0]['State'])) {
                        $stateName = $gov[0]['State'];
                        $foundCode = array_search($stateName, $indianStates, true);
                        if ($foundCode !== false) $stateCode = $foundCode;
                    }
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO `delivery_pincodes` (`state_code`, `state_name`, `pincode`, `description`, `shipping_charge`, `is_active`)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    `state_code` = VALUES(`state_code`),
                    `state_name` = VALUES(`state_name`),
                    `description` = VALUES(`description`),
                    `shipping_charge` = VALUES(`shipping_charge`),
                    `is_active` = VALUES(`is_active`)
            ");
            $stmt->execute([$stateCode, $stateName, $pincode, $desc, $charge, $active]);
            $rowId = (int)$pdo->lastInsertId();
            if ($rowId === 0) {
                $idStmt = $pdo->prepare("SELECT `id` FROM `delivery_pincodes` WHERE `pincode` = ? LIMIT 1");
                $idStmt->execute([$pincode]);
                $rowId = (int)$idStmt->fetchColumn();
            }

            echo json_encode([
                'ok'      => true,
                'message' => "Pincode $pincode ($desc) saved under $stateName.",
                'record'  => [
                    'id'              => $rowId,
                    'state_code'      => $stateCode,
                    'state_name'      => $stateName,
                    'pincode'         => $pincode,
                    'description'     => $desc,
                    'shipping_charge' => $charge,
                    'is_active'       => $active
                ]
            ]);
            exit;
        }

        if ($act === 'update_row') {
            $id     = (int)($_POST['id'] ?? 0);
            $desc   = trim((string)($_POST['description'] ?? ''));
            $charge = max(0, (float)($_POST['shipping_charge'] ?? 0));
            $active = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;

            $stmt = $pdo->prepare("UPDATE `delivery_pincodes` SET `description` = ?, `shipping_charge` = ?, `is_active` = ? WHERE `id` = ?");
            $stmt->execute([$desc, $charge, $active, $id]);
            echo json_encode(['ok' => true, 'message' => 'Pincode updated.']);
            exit;
        }

        if ($act === 'toggle') {
            $id     = (int)($_POST['id'] ?? 0);
            $active = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;
            $stmt   = $pdo->prepare("UPDATE `delivery_pincodes` SET `is_active` = ? WHERE `id` = ?");
            $stmt->execute([$active, $id]);
            echo json_encode(['ok' => true, 'message' => $active ? 'Delivery enabled for pincode.' : 'Delivery disabled for pincode.']);
            exit;
        }

        if ($act === 'delete') {
            $id   = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("DELETE FROM `delivery_pincodes` WHERE `id` = ?");
            $stmt->execute([$id]);
            echo json_encode(['ok' => true, 'message' => 'Pincode removed.']);
            exit;
        }
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => 'Error: ' . $e->getMessage()]);
        exit;
    }
}

// 3B. Handle AJAX Save for Delivery Rules, Weight Slabs & State-to-State Distance Slabs (keeps popup open)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delivery_ajax_action'])) {
    header('Content-Type: application/json');
    $dAct = $_POST['delivery_ajax_action'];
    $upsertSite = $pdo->prepare("
        INSERT INTO `site_settings` (`setting_key`, `setting_value`)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
    ");

    try {
        if ($dAct === 'save_weight_slabs') {
            $wMins    = $_POST['weight_slab_min'] ?? [];
            $wMaxs    = $_POST['weight_slab_max'] ?? [];
            $wUnits   = $_POST['weight_slab_unit'] ?? [];
            $wCharges = $_POST['weight_slab_charge'] ?? [];
            $cleanW   = [];

            foreach ($wMins as $idx => $minVal) {
                $unit   = ($wUnits[$idx] ?? 'gm') === 'kg' ? 'kg' : 'gm';
                $factor = $unit === 'kg' ? 1000 : 1;
                $minRaw = max(0, (float)$minVal);
                $maxRaw = max($minRaw, (float)($wMaxs[$idx] ?? 0));
                $chg    = max(0, (float)($wCharges[$idx] ?? 0));

                if ($maxRaw > 0) {
                    $cleanW[] = [
                        'min_val' => $minRaw,
                        'max_val' => $maxRaw,
                        'unit'    => $unit,
                        'min_g'   => (int)round($minRaw * $factor),
                        'max_g'   => (int)round($maxRaw * $factor),
                        'charge'  => $chg,
                    ];
                }
            }
            usort($cleanW, fn($a, $b) => $a['min_g'] <=> $b['min_g']);
            $upsertSite->execute(['weight_slabs', json_encode($cleanW, JSON_UNESCAPED_UNICODE)]);
            logAdminAction($pdo, $adminId, 'SETTINGS_UPDATED', 'Updated Weight-Based Shipping Slabs');
            echo json_encode(['ok' => true, 'message' => 'Weight-based shipping slabs saved.']);
            exit;
        }

        if ($dAct === 'save_distance_slabs') {
            $fromStates = $_POST['dist_from_state'] ?? [];
            $toStates   = $_POST['dist_to_state'] ?? [];
            $wMins      = $_POST['dist_weight_min'] ?? [];
            $wMaxs      = $_POST['dist_weight_max'] ?? [];
            $wUnits     = $_POST['dist_weight_unit'] ?? [];
            $dCharges   = $_POST['dist_slab_charge'] ?? [];
            $cleanD     = [];

            foreach ($fromStates as $idx => $fCodeRaw) {
                $fCode  = strtoupper(trim((string)$fCodeRaw));
                $tCode  = strtoupper(trim((string)($toStates[$idx] ?? '')));
                $unit   = ($wUnits[$idx] ?? 'gm') === 'kg' ? 'kg' : 'gm';
                $factor = $unit === 'kg' ? 1000 : 1;
                $minRaw = max(0, (float)($wMins[$idx] ?? 0));
                $maxRaw = max($minRaw, (float)($wMaxs[$idx] ?? 0));
                $chg    = max(0, (float)($dCharges[$idx] ?? 0));

                if ($fCode !== '' && $tCode !== '') {
                    $cleanD[] = [
                        'from_state' => $fCode,
                        'to_state'   => $tCode,
                        'min_val'    => $minRaw,
                        'max_val'    => $maxRaw,
                        'unit'       => $unit,
                        'min_g'      => (int)round($minRaw * $factor),
                        'max_g'      => (int)round($maxRaw * $factor),
                        'charge'     => $chg,
                    ];
                }
            }
            $upsertSite->execute(['distance_slabs', json_encode($cleanD, JSON_UNESCAPED_UNICODE)]);
            logAdminAction($pdo, $adminId, 'SETTINGS_UPDATED', 'Updated State-to-State Distance Shipping Slabs');
            echo json_encode(['ok' => true, 'message' => 'State-to-state shipping slabs saved.']);
            exit;
        }

        if ($dAct === 'save_delivery_rules') {
            $fee  = max(0, (float)($_POST['delivery_fee'] ?? 150));
            $free = max(0, (float)($_POST['free_delivery_above'] ?? 2999));
            $upsertSite->execute(['delivery_fee', (string)$fee]);
            $upsertSite->execute(['free_delivery_above', (string)$free]);
            logAdminAction($pdo, $adminId, 'SETTINGS_UPDATED', 'Updated Default Shipping & Free Delivery Rules');
            echo json_encode(['ok' => true, 'message' => 'Default shipping & free delivery rules saved.']);
            exit;
        }
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => 'Error: ' . $e->getMessage()]);
        exit;
    }
}

// 4. Handle Standard Settings Form Save (with strict File Size & Type Validation)
$toastMessage = '';
$toastType    = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    $sectionLabel = trim($_POST['section_label'] ?? 'Settings');
    $upsertSite = $pdo->prepare("
        INSERT INTO `site_settings` (`setting_key`, `setting_value`)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
    ");

    if (isset($_POST['save_banners_form'])) {
        $slots       = $_POST['banner_slot'] ?? [];
        $titles      = $_POST['banner_title'] ?? [];
        $subtitles   = $_POST['banner_subtitle'] ?? [];
        $ctaTexts    = $_POST['banner_cta_text'] ?? [];
        $ctaLinks    = $_POST['banner_cta_link'] ?? [];
        $existingImg = $_POST['banner_existing_image'] ?? [];
        $removeFlags = $_POST['banner_remove_image'] ?? [];
        $activeFlags = $_POST['banner_active'] ?? [];
        $allowedExt  = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $maxBannerBytes = 10 * 1024 * 1024; // 10 MB limit
        $finalBanners = [];
        $uploadErr    = '';

        foreach ($slots as $orderIdx => $slotIdRaw) {
            $slotId  = (int)$slotIdRaw;
            $imgPath = trim((string)($existingImg[$slotId] ?? ''));

            if (!empty($removeFlags[$slotId]) && $removeFlags[$slotId] === '1') {
                $imgPath = '';
            }

            if (
                isset($_FILES['banner_file']['name'][$slotId]) &&
                $_FILES['banner_file']['error'][$slotId] === UPLOAD_ERR_OK &&
                is_uploaded_file($_FILES['banner_file']['tmp_name'][$slotId])
            ) {
                if ($_FILES['banner_file']['size'][$slotId] > $maxBannerBytes) {
                    $uploadErr = "Banner #$slotId image exceeds 10 MB limit.";
                } else {
                    $origName = $_FILES['banner_file']['name'][$slotId];
                    $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    if (in_array($ext, $allowedExt, true)) {
                        $newFileName = 'banner_slot' . $slotId . '_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
                        $destPath    = $bannerUploadDir . $newFileName;
                        if (move_uploaded_file($_FILES['banner_file']['tmp_name'][$slotId], $destPath)) {
                            $imgPath = 'uploads/banners/' . $newFileName;
                        }
                    } else {
                        $uploadErr = "Banner #$slotId must be JPG, PNG, WEBP, or GIF.";
                    }
                }
            }

            $finalBanners[] = [
                'id'       => $orderIdx + 1,
                'title'    => trim((string)($titles[$slotId] ?? '')),
                'subtitle' => trim((string)($subtitles[$slotId] ?? '')),
                'cta_text' => trim((string)($ctaTexts[$slotId] ?? 'Explore')),
                'cta_link' => trim((string)($ctaLinks[$slotId] ?? 'rent.php')),
                'image'    => $imgPath,
                'active'   => isset($activeFlags[$slotId]) ? 1 : 0,
            ];
        }

        while (count($finalBanners) < 3) {
            $idx = count($finalBanners);
            $finalBanners[] = $defaultBanners[$idx];
        }
        $finalBanners = array_slice($finalBanners, 0, 3);

        $jsonBanners = json_encode($finalBanners, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $upsertSite->execute(['home_banners', $jsonBanners]);

        logAdminAction($pdo, $adminId, 'SETTINGS_UPDATED', 'Updated Homepage 3-Banner Slider');
        if ($uploadErr !== '') {
            $toastMessage = $uploadErr;
            $toastType    = 'error';
        } else {
            $toastMessage = 'Homepage 3 Banners updated successfully.';
        }
    } else {
        $postedKeys   = $_POST['settings'] ?? [];
        $checkboxKeys = $_POST['checkbox_keys'] ?? [];

        // Handle Logo (Max 2MB) & Favicon (Max 512KB) Uploads
        $assetUploadDir = __DIR__ . '/uploads/';
        if (!is_dir($assetUploadDir)) {
            @mkdir($assetUploadDir, 0775, true);
        }

        $uploadErr = '';

        if (isset($_FILES['company_logo_file']) && $_FILES['company_logo_file']['error'] === UPLOAD_ERR_OK) {
            if ($_FILES['company_logo_file']['size'] > 2 * 1024 * 1024) {
                $uploadErr = 'Company Logo exceeds maximum allowed size of 2 MB.';
            } else {
                $origName = $_FILES['company_logo_file']['name'];
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'svg'], true)) {
                    $newFileName = 'logo_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
                    $destPath = $assetUploadDir . $newFileName;
                    if (move_uploaded_file($_FILES['company_logo_file']['tmp_name'], $destPath)) {
                        $postedKeys['company_logo'] = 'uploads/' . $newFileName;
                    }
                } else {
                    $uploadErr = 'Invalid logo format. Allowed: PNG, JPG, WEBP, SVG.';
                }
            }
        } elseif (isset($_POST['remove_company_logo']) && $_POST['remove_company_logo'] === '1') {
            $postedKeys['company_logo'] = '';
        }

        if (isset($_FILES['favicon_file']) && $_FILES['favicon_file']['error'] === UPLOAD_ERR_OK) {
            if ($_FILES['favicon_file']['size'] > 512 * 1024) {
                $uploadErr = 'Favicon exceeds maximum allowed size of 512 KB.';
            } else {
                $origName = $_FILES['favicon_file']['name'];
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (in_array($ext, ['ico', 'png', 'jpg', 'jpeg', 'webp'], true)) {
                    $newFileName = 'favicon_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
                    $destPath = $assetUploadDir . $newFileName;
                    if (move_uploaded_file($_FILES['favicon_file']['tmp_name'], $destPath)) {
                        $postedKeys['favicon'] = 'uploads/' . $newFileName;
                    }
                } else {
                    $uploadErr = 'Invalid favicon format. Allowed: ICO, PNG, WEBP.';
                }
            }
        } elseif (isset($_POST['remove_favicon']) && $_POST['remove_favicon'] === '1') {
            $postedKeys['favicon'] = '';
        }

        // Handle Font Lists & Custom Font File Uploads
        $allowedFontExt = ['woff2', 'woff', 'ttf', 'otf'];
        foreach (['heading', 'body'] as $role) {
            $listKey      = $role . '_font_list';
            $activeKey    = 'font_' . $role;
            $fileKey      = 'custom_' . $role . '_font_file';
            $fileInput    = 'custom_font_' . $role;

            $fontList = json_decode((string)($_POST[$listKey . '_json'] ?? '[]'), true);
            if (!is_array($fontList) || count($fontList) === 0) {
                $fontList = json_decode($defaults[$listKey], true);
            }

            $selectedName = trim((string)($_POST[$activeKey] ?? ''));
            $selectedFile = '';

            if (isset($_FILES[$fileInput]) && $_FILES[$fileInput]['error'] === UPLOAD_ERR_OK) {
                if ($_FILES[$fileInput]['size'] > 5 * 1024 * 1024) {
                    $uploadErr = ucfirst($role) . ' font file exceeds 5 MB limit.';
                } else {
                    $ext = strtolower(pathinfo($_FILES[$fileInput]['name'], PATHINFO_EXTENSION));
                    if (in_array($ext, $allowedFontExt, true)) {
                        $cleanBase = preg_replace('/[^a-zA-Z0-9 _-]/', '', pathinfo($_FILES[$fileInput]['name'], PATHINFO_FILENAME));
                        $cleanBase = trim($cleanBase) ?: 'Custom ' . ucfirst($role);
                        $safeSlug  = preg_replace('/[^a-zA-Z0-9_-]/', '_', $cleanBase);
                        $newFontName = $safeSlug . '_' . time() . '.' . $ext;

                        if (move_uploaded_file($_FILES[$fileInput]['tmp_name'], $fontUploadDir . $newFontName)) {
                            $relPath = 'uploads/fonts/' . $newFontName;
                            $selectedName = $cleanBase;
                            $selectedFile = $relPath;

                            $replaced = false;
                            foreach ($fontList as &$item) {
                                if (strcasecmp($item['name'], $cleanBase) === 0) {
                                    $item['type'] = 'upload';
                                    $item['file'] = $relPath;
                                    $replaced = true;
                                    break;
                                }
                            }
                            unset($item);
                            if (!$replaced) {
                                $fontList[] = ['name' => $cleanBase, 'type' => 'upload', 'file' => $relPath];
                            }
                        }
                    } else {
                        $uploadErr = 'Invalid font format. Allowed: WOFF2, WOFF, TTF, OTF.';
                    }
                }
            } else {
                foreach ($fontList as $item) {
                    if ($item['name'] === $selectedName && ($item['type'] ?? '') === 'upload') {
                        $selectedFile = $item['file'] ?? '';
                        break;
                    }
                }
            }

            if ($selectedName === '' && !empty($fontList[0]['name'])) {
                $selectedName = $fontList[0]['name'];
            }

            $postedKeys[$listKey]   = json_encode(array_values($fontList), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $postedKeys[$activeKey] = $selectedName;
            $postedKeys[$fileKey]   = $selectedFile;
        }

        $upsertSys = $pdo->prepare("
            INSERT INTO `system_settings` (`setting_key`, `setting_value`)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ");

        $paymentMirrorKeys = [
            'razorpay_enabled',
            'razorpay_key_id',
            'razorpay_key_secret',
            'upi_enabled',
            'upi_id',
            'upi_merchant_name',
            'cod_enabled'
        ];

        foreach ($postedKeys as $key => $val) {
            if (array_key_exists($key, $defaults)) {
                $cleanVal = trim((string)$val);
                $upsertSite->execute([$key, $cleanVal]);
                if (in_array($key, $paymentMirrorKeys, true)) {
                    $upsertSys->execute([$key, mb_substr($cleanVal, 0, 255)]);
                }
            }
        }

        if (isset($postedKeys['header_bg_color'])) {
            $upsertSite->execute(['color_primary', trim((string)$postedKeys['header_bg_color'])]);
        }
        if (isset($postedKeys['button_bg_color'])) {
            $upsertSite->execute(['color_secondary', trim((string)$postedKeys['button_bg_color'])]);
        }
        if (isset($postedKeys['site_bg_color'])) {
            $upsertSite->execute(['color_bg', trim((string)$postedKeys['site_bg_color'])]);
        }

        foreach ($checkboxKeys as $cbKey) {
            if (array_key_exists($cbKey, $defaults) && !isset($postedKeys[$cbKey])) {
                $upsertSite->execute([$cbKey, '0']);
                if (in_array($cbKey, $paymentMirrorKeys, true)) {
                    $upsertSys->execute([$cbKey, '0']);
                }
            }
        }

        logAdminAction($pdo, $adminId, 'SETTINGS_UPDATED', "Updated $sectionLabel");
        if ($uploadErr !== '') {
            $toastMessage = $uploadErr;
            $toastType    = 'error';
        } else {
            $toastMessage = "$sectionLabel saved successfully.";
        }
    }
}
// 5. Load Current Settings & Saved Pincodes
$current = $defaults;
try {
    $rows = $pdo->query("SELECT `setting_key`, `setting_value` FROM `site_settings`")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($rows as $k => $v) {
        $current[$k] = $v;
    }
} catch (Throwable $e) {
}

$allPincodes = [];
try {
    $allPincodes = $pdo->query("SELECT * FROM `delivery_pincodes` ORDER BY `id` DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$activePincodeCount = 0;
$savedPinSet = [];
foreach ($allPincodes as $pRow) {
    if ((int)$pRow['is_active'] === 1) $activePincodeCount++;
    $savedPinSet[$pRow['pincode']] = true;
}

$banners = json_decode((string)$current['home_banners'], true);
if (!is_array($banners) || count($banners) === 0) {
    $banners = $defaultBanners;
}
while (count($banners) < 3) {
    $banners[] = $defaultBanners[count($banners)];
}
$banners = array_slice($banners, 0, 3);

$activeBannerCount = 0;
foreach ($banners as $b) {
    if (!empty($b['active'])) $activeBannerCount++;
}

$rzpEnabled = $current['razorpay_enabled'] === '1';
$upiEnabled = $current['upi_enabled'] === '1';
$codEnabled = $current['cod_enabled'] === '1';
$activeGatewayCount = ($rzpEnabled ? 1 : 0) + ($upiEnabled ? 1 : 0) + ($codEnabled ? 1 : 0);

require_once __DIR__ . '/includes/header.php';
?>

<style>
    <?php
    $savedHeadingList = json_decode((string)($current['heading_font_list'] ?? $defaults['heading_font_list']), true) ?: [];
    $savedBodyList    = json_decode((string)($current['body_font_list'] ?? $defaults['body_font_list']), true) ?: [];
    foreach (array_merge($savedHeadingList, $savedBodyList) as $fItem):
        if (($fItem['type'] ?? '') === 'upload' && !empty($fItem['file'])):
    ?>@font-face {
        font-family: '<?= htmlspecialchars($fItem['name'], ENT_QUOTES) ?>';
        src: url('<?= htmlspecialchars($fItem['file'], ENT_QUOTES) ?>');
        font-display: swap;
    }

    <?php
        endif;
    endforeach;
    ?>.settings-card-tile {
        transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
    }

    .settings-card-tile:hover {
        transform: translateY(-2px);
        box-shadow: 0 12px 26px -12px rgba(6, 60, 55, 0.22);
        border-color: #C59638;
    }

    .banner-dropzone.drag-over {
        border-color: #063C37 !important;
        background-color: #EEF7F5 !important;
    }

    .banner-sort-item.dragging {
        opacity: 0.55;
        border-color: #C59638 !important;
        box-shadow: 0 10px 25px -8px rgba(0, 0, 0, 0.2);
    }

    .india-state-node {
        cursor: pointer;
        transition: all 0.2s ease;
    }

    .india-state-node:hover {
        filter: brightness(1.08);
        transform: translateY(-1px);
    }

    .india-state-node.selected {
        stroke: #C59638;
        stroke-width: 3px;
    }
</style>

<!-- Page Header -->
<div class="flex flex-wrap items-center justify-between gap-3 mb-5 sm:mb-6">
    <div>
        <h1 class="text-lg sm:text-2xl font-bold text-slate-800">Settings</h1>
        <p class="text-xs text-slate-500 mt-0.5">Select a category box to configure your store.</p>
    </div>
    <a href="/sh-ornate-website/" target="_blank" rel="noopener"
        class="inline-flex items-center gap-1.5 px-3.5 sm:px-4 py-2 sm:py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold shadow-xs transition">
        <span>Preview Storefront</span>
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
        </svg>
    </a>
</div>

<!-- ===================================================================== -->
<!-- CLEAN MINIMALIST SETTINGS BOXES (FULLY RESPONSIVE GRID)               -->
<!-- ===================================================================== -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4">

    <!-- BOX 1: GENERAL & BRAND -->
    <button type="button" onclick="openSettingsModal('modal-general')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#F2F8FB] text-peacockBlue flex items-center justify-center shrink-0 group-hover:bg-peacockBlue group-hover:text-champagneGold transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">General &amp; Brand</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-semibold truncate max-w-[140px]">
                    <?= htmlspecialchars($current['business_name']) ?>
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 2: COLOR CUSTOMIZATION -->
    <button type="button" onclick="openSettingsModal('modal-colors')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#FAF8F2] text-amber-800 flex items-center justify-center shrink-0 group-hover:bg-champagneGold group-hover:text-slate-900 transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Color Customization</h2>
                <div class="flex items-center gap-1 mt-1.5">
                    <span class="w-3.5 h-3.5 rounded-full border border-slate-300" style="background: <?= htmlspecialchars($current['header_bg_color']) ?>"></span>
                    <span class="w-3.5 h-3.5 rounded-full border border-slate-300" style="background: <?= htmlspecialchars($current['footer_bg_color']) ?>"></span>
                    <span class="w-3.5 h-3.5 rounded-full border border-slate-300" style="background: <?= htmlspecialchars($current['product_bg_color']) ?>"></span>
                    <span class="w-3.5 h-3.5 rounded-full border border-slate-300" style="background: <?= htmlspecialchars($current['site_bg_color']) ?>"></span>
                    <span class="w-3.5 h-3.5 rounded-full border border-slate-300" style="background: <?= htmlspecialchars($current['button_bg_color']) ?>"></span>
                </div>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 3: STOREFRONT BANNERS (3) -->
    <button type="button" onclick="openSettingsModal('modal-banners')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-amber-50 text-amber-800 flex items-center justify-center shrink-0 group-hover:bg-peacockBlue group-hover:text-champagneGold transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Storefront Banners</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-amber-50 text-amber-800 text-[10px] font-bold">
                    <?= $activeBannerCount ?>/3 Active
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 4: PAYMENT GATEWAYS -->
    <button type="button" onclick="openSettingsModal('modal-payments')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#F4FBF9] text-peacockGreen flex items-center justify-center shrink-0 group-hover:bg-peacockGreen group-hover:text-white transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Payment Gateways</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 text-[10px] font-bold">
                    <?= $activeGatewayCount ?> Enabled
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 5: DELIVERY & LOGISTICS -->
    <button type="button" onclick="openSettingsModal('modal-delivery')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#F4FBF9] text-peacockGreen flex items-center justify-center shrink-0 group-hover:bg-peacockGreen group-hover:text-white transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Delivery &amp; Pincodes</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-teal-50 text-teal-800 text-[10px] font-bold">
                    <?= $activePincodeCount ?> Saved • Fetch &amp; Manual
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>



    <!-- BOX 7: SOCIAL & WHATSAPP -->
    <button type="button" onclick="openSettingsModal('modal-social')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0 group-hover:bg-emerald-600 group-hover:text-white transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Social &amp; WhatsApp</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-800 text-[10px] font-bold">
                    Links &amp; Desk
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 8: STOREFRONT CONTROLS -->
    <!-- BOX 9: FONT & TYPOGRAPHY -->
    <button type="button" onclick="openSettingsModal('modal-fonts')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#FAF8F2] text-amber-800 flex items-center justify-center shrink-0 group-hover:bg-peacockBlue group-hover:text-champagneGold transition font-serif font-bold text-base">
                Aa
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Font &amp; Typography</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-semibold truncate max-w-[140px]">
                    <?= htmlspecialchars($current['font_heading']) ?>
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

    <!-- BOX 10: TAX & GST INVOICING -->
    <button type="button" onclick="openSettingsModal('modal-tax')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-[#F2F8FB] text-peacockBlue flex items-center justify-center shrink-0 group-hover:bg-peacockBlue group-hover:text-champagneGold transition font-bold text-sm">
                %
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">GST &amp; Tax Rules</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md bg-sky-50 text-sky-800 text-[10px] font-bold">
                    Sale <?= (int)$current['sale_gst_percentage'] ?>% • Rent <?= (int)$current['rental_gst_percentage'] ?>%
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>
    <button type="button" onclick="openSettingsModal('modal-controls')"
        class="settings-card-tile text-left bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-2xs flex items-center justify-between gap-3 group">
        <div class="flex items-center gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-slate-100 text-slate-800 flex items-center justify-center shrink-0 group-hover:bg-slate-800 group-hover:text-champagneGold transition">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                </svg>
            </div>
            <div class="min-w-0">
                <h2 class="text-sm font-bold text-slate-800 group-hover:text-peacockBlue transition truncate">Storefront Controls</h2>
                <span class="inline-block mt-1 px-2 py-0.5 rounded-md <?= $current['maintenance_mode'] === '1' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-50 text-emerald-700' ?> text-[10px] font-bold">
                    <?= $current['maintenance_mode'] === '1' ? 'Maintenance' : 'Live' ?>
                </span>
            </div>
        </div>
        <span class="text-slate-400 group-hover:text-peacockBlue font-bold text-sm shrink-0">→</span>
    </button>

</div>

<!-- ===================================================================== -->
<!-- MODAL POPUP BACKDROP & CONTAINER                                      -->
<!-- ===================================================================== -->
<div id="settingsModalBackdrop"
    onclick="if(event.target === this) closeAllSettingsModals()"
    class="fixed inset-0 lg:pl-64 pt-14 sm:pt-16 z-40 hidden bg-slate-950/60 backdrop-blur-xs p-2.5 sm:p-6 overflow-y-auto flex items-start sm:items-center justify-center">

    <!-- =============================================================== -->
    <!-- POPUP 1: GENERAL & BRAND SETTINGS (DEDUPLICATED + SIZE GUIDES)  -->
    <!-- =============================================================== -->
    <div id="modal-general" class="settings-modal-panel hidden w-full max-w-4xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" enctype="multipart/form-data" onsubmit="return validateGeneralSettings(this);" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="General & Brand Settings">

            <div class="px-4 sm:px-5 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between shrink-0">
                <div>
                    <h2 class="text-sm sm:text-base font-bold text-peacockBlue">General &amp; Brand Settings</h2>
                    <p class="text-[11px] text-slate-500 hidden sm:block">Company profile, logo, contact desk &amp; localization</p>
                </div>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold transition">✕</button>
            </div>

            <div class="p-4 sm:p-5 space-y-5 text-xs overflow-y-auto flex-1">

                <!-- Brand Identity & Website -->
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3.5">
                    <div class="sm:col-span-4">
                        <label class="block font-semibold text-slate-700 mb-1">Business / Brand Name <span class="text-rose-500">*</span></label>
                        <input type="text" name="settings[business_name]" value="<?= htmlspecialchars($current['business_name'] ?? '') ?>" required
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block font-semibold text-slate-700 mb-1">Brand Tagline</label>
                        <input type="text" name="settings[store_tagline]" value="<?= htmlspecialchars($current['store_tagline'] ?? '') ?>" placeholder="Beyond Adornment"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block font-semibold text-slate-700 mb-1">Website URL</label>
                        <input type="url" name="settings[website_url]" value="<?= htmlspecialchars($current['website_url'] ?? '') ?>" placeholder="https://shornate.com"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>

                <!-- Logo, Favicon (with explicit size specs) & Tax/Reg Numbers -->
                <div class="grid grid-cols-1 md:grid-cols-12 gap-3.5 items-stretch">
                    <?php
                    $logoPreview = resolveBannerPreviewUrl($current['company_logo'] ?? '');
                    $favPreview  = resolveBannerPreviewUrl($current['favicon'] ?? '');
                    ?>
                    <div class="md:col-span-5 flex flex-col">
                        <div class="flex items-center justify-between mb-1">
                            <label class="font-semibold text-slate-700">Company Logo</label>
                            <span id="fileSizeBadge_logo" class="text-[10px] font-medium text-slate-400">400×120 px • Max 2 MB</span>
                        </div>
                        <div id="dropzone_logo" onclick="document.getElementById('logoFile').click()"
                            ondragover="handleImgDragOver(event, 'logo')" ondragleave="handleImgDragLeave(event, 'logo')" ondrop="handleImgFileDrop(event, 'logo')"
                            class="relative h-28 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/50 hover:border-peacockBlue cursor-pointer overflow-hidden flex flex-col items-center justify-center text-center p-2.5 transition">
                            <input type="file" id="logoFile" name="company_logo_file" accept="image/jpeg,image/png,image/webp,image/svg+xml" onchange="handleImgFileInput(this, 'logo', 2)" class="hidden">
                            <input type="hidden" name="remove_company_logo" id="removeLogo" value="0">

                            <img id="previewImg_logo" src="<?= htmlspecialchars($logoPreview) ?>" alt="Logo"
                                class="<?= $logoPreview !== '' ? '' : 'hidden' ?> max-h-full max-w-full object-contain p-1.5">

                            <div id="placeholder_logo" class="<?= $logoPreview !== '' ? 'hidden' : '' ?> flex flex-col items-center justify-center pointer-events-none">
                                <p class="font-bold text-slate-700 text-[11px]">Drop Logo or Browse</p>
                                <p class="text-[10px] text-slate-400 mt-0.5">Recommended: 400×120 px (PNG, SVG, WEBP • Max 2 MB)</p>
                            </div>

                            <div id="imgActions_logo" class="<?= $logoPreview !== '' ? '' : 'hidden' ?> absolute bottom-1.5 right-1.5 z-10 flex items-center gap-1">
                                <span class="px-2 py-0.5 rounded-md bg-black/70 text-white text-[10px] font-semibold">Replace</span>
                                <button type="button" onclick="event.stopPropagation(); clearImg('logo')" class="px-2 py-0.5 rounded-md bg-rose-600 hover:bg-rose-700 text-white text-[10px] font-semibold">✕</button>
                            </div>
                        </div>
                    </div>

                    <div class="md:col-span-3 flex flex-col">
                        <div class="flex items-center justify-between mb-1">
                            <label class="font-semibold text-slate-700">Favicon</label>
                            <span id="fileSizeBadge_favicon" class="text-[10px] font-medium text-slate-400">32×32 px • 512 KB</span>
                        </div>
                        <div id="dropzone_favicon" onclick="document.getElementById('faviconFile').click()"
                            ondragover="handleImgDragOver(event, 'favicon')" ondragleave="handleImgDragLeave(event, 'favicon')" ondrop="handleImgFileDrop(event, 'favicon')"
                            class="relative h-28 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/50 hover:border-peacockBlue cursor-pointer overflow-hidden flex flex-col items-center justify-center text-center p-2 transition">
                            <input type="file" id="faviconFile" name="favicon_file" accept="image/x-icon,image/png,image/jpeg,image/webp" onchange="handleImgFileInput(this, 'favicon', 0.5)" class="hidden">
                            <input type="hidden" name="remove_favicon" id="removeFavicon" value="0">

                            <img id="previewImg_favicon" src="<?= htmlspecialchars($favPreview) ?>" alt="Favicon"
                                class="<?= $favPreview !== '' ? '' : 'hidden' ?> w-12 h-12 object-contain">

                            <div id="placeholder_favicon" class="<?= $favPreview !== '' ? 'hidden' : '' ?> flex flex-col items-center justify-center pointer-events-none">
                                <p class="font-bold text-slate-700 text-[10px]">Drop Favicon</p>
                                <p class="text-[9px] text-slate-400 mt-0.5">32×32 or 64×64 px<br>ICO / PNG (Max 512 KB)</p>
                            </div>

                            <div id="imgActions_favicon" class="<?= $favPreview !== '' ? '' : 'hidden' ?> absolute bottom-1.5 right-1.5 z-10">
                                <button type="button" onclick="event.stopPropagation(); clearImg('favicon')" class="px-1.5 py-0.5 rounded-md bg-rose-600 hover:bg-rose-700 text-white text-[9px] font-semibold">✕</button>
                            </div>
                        </div>
                    </div>

                    <div class="md:col-span-4 flex flex-col justify-between space-y-2.5">
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Business Reg. No.</label>
                            <input type="text" name="settings[business_reg_number]" value="<?= htmlspecialchars($current['business_reg_number'] ?? '') ?>" placeholder="Optional"
                                class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">GSTIN Number</label>
                            <input type="text" name="settings[gstin_number]" value="<?= htmlspecialchars($current['gstin_number'] ?? '') ?>"
                                pattern="^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$" title="Valid 15-character GSTIN" placeholder="29XXXXX0000X1Z5"
                                class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono uppercase focus:outline-none focus:border-peacockBlue">
                        </div>
                    </div>
                </div>

                <!-- Primary Contact Details (Single Clean Set) -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Support Email <span class="text-rose-500">*</span></label>
                        <input type="email" name="settings[business_email]" value="<?= htmlspecialchars($current['business_email'] ?? '') ?>" required
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Contact Phone <span class="text-rose-500">*</span></label>
                        <input type="tel" name="settings[contact_number]" value="<?= htmlspecialchars($current['contact_number'] ?? '') ?>" required
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">WhatsApp Number (91...) <span class="text-rose-500">*</span></label>
                        <input type="text" name="settings[whatsapp_number]" value="<?= htmlspecialchars($current['whatsapp_number'] ?? '') ?>" required
                            pattern="^91\d{10}$" title="Must be 91 followed by 10 digits" placeholder="919876543210"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 font-mono focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>

                <!-- Store / Office Address -->
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Store / Office Address <span class="text-rose-500">*</span></label>
                    <textarea name="settings[business_address]" rows="2" required
                        class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue"><?= htmlspecialchars($current['business_address'] ?? '') ?></textarea>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">City</label>
                        <input type="text" name="settings[business_city]" value="<?= htmlspecialchars($current['business_city'] ?? '') ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">State</label>
                        <input type="text" name="settings[business_state]" value="<?= htmlspecialchars($current['business_state'] ?? '') ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Country</label>
                        <input type="text" name="settings[business_country]" value="<?= htmlspecialchars($current['business_country'] ?? 'India') ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">PIN Code</label>
                        <input type="text" name="settings[business_pincode]" value="<?= htmlspecialchars($current['business_pincode'] ?? '') ?>" pattern="\d{6}" maxlength="6"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono focus:outline-none focus:border-peacockBlue">
                    </div>
                </div>

                <!-- Localization -->
                <div class="pt-3 border-t border-slate-100">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-2.5">Regional &amp; Format Settings</div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Currency</label>
                            <select name="settings[store_currency]" class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue bg-white">
                                <option value="INR" <?= ($current['store_currency'] ?? 'INR') === 'INR' ? 'selected' : '' ?>>INR (₹)</option>
                                <option value="USD" <?= ($current['store_currency'] ?? 'INR') === 'USD' ? 'selected' : '' ?>>USD ($)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Timezone</label>
                            <select name="settings[store_timezone]" class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue bg-white">
                                <option value="Asia/Kolkata" <?= ($current['store_timezone'] ?? 'Asia/Kolkata') === 'Asia/Kolkata' ? 'selected' : '' ?>>Asia/Kolkata (IST)</option>
                                <option value="UTC" <?= ($current['store_timezone'] ?? 'Asia/Kolkata') === 'UTC' ? 'selected' : '' ?>>UTC</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Date Format</label>
                            <select name="settings[date_format]" class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue bg-white">
                                <option value="DD-MM-YYYY" <?= ($current['date_format'] ?? 'DD-MM-YYYY') === 'DD-MM-YYYY' ? 'selected' : '' ?>>DD-MM-YYYY</option>
                                <option value="MM-DD-YYYY" <?= ($current['date_format'] ?? 'DD-MM-YYYY') === 'MM-DD-YYYY' ? 'selected' : '' ?>>MM-DD-YYYY</option>
                                <option value="YYYY-MM-DD" <?= ($current['date_format'] ?? 'DD-MM-YYYY') === 'YYYY-MM-DD' ? 'selected' : '' ?>>YYYY-MM-DD</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Time Format</label>
                            <select name="settings[time_format]" class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue bg-white">
                                <option value="12 Hours" <?= ($current['time_format'] ?? '12 Hours') === '12 Hours' ? 'selected' : '' ?>>12 Hours</option>
                                <option value="24 Hours" <?= ($current['time_format'] ?? '12 Hours') === '24 Hours' ? 'selected' : '' ?>>24 Hours</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Save Button Footer -->
            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100 transition">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold shadow-sm transition flex items-center justify-center gap-1.5">
                    <span>✓</span>
                    <span>Save Settings</span>
                </button>
            </div>
        </form>
    </div>

    <!-- =============================================================== -->
    <!-- POPUP 2: 10-POINT STOREFRONT COLOR CUSTOMIZATION                -->
    <!-- =============================================================== -->
    <div id="modal-colors" class="settings-modal-panel hidden w-full max-w-3xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="Color Customization">

            <div class="px-4 sm:px-5 py-3.5 bg-[#FAF8F2] border-b border-amber-200/70 flex items-center justify-between gap-2 shrink-0">
                <h2 class="text-sm sm:text-base font-bold text-slate-800">Color Customization</h2>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="resetDefaultColors()"
                        class="px-2.5 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 text-[11px] font-semibold transition">
                        Reset Defaults
                    </button>
                    <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
                </div>
            </div>

            <div class="p-4 sm:p-5 space-y-5 text-xs overflow-y-auto flex-1">
                <?php
                $colorGroups = [
                    [
                        'title' => 'Header Colors',
                        'items' => [
                            ['key' => 'header_bg_color',   'label' => 'Header Background'],
                            ['key' => 'header_text_color', 'label' => 'Header Text'],
                        ]
                    ],
                    [
                        'title' => 'Footer Colors',
                        'items' => [
                            ['key' => 'footer_bg_color',   'label' => 'Footer Background'],
                            ['key' => 'footer_text_color', 'label' => 'Footer Text'],
                        ]
                    ],
                    [
                        'title' => 'Product Card Colors',
                        'items' => [
                            ['key' => 'product_bg_color',   'label' => 'Card Background'],
                            ['key' => 'product_text_color', 'label' => 'Card Text'],
                        ]
                    ],
                    [
                        'title' => 'Overall Site Colors',
                        'items' => [
                            ['key' => 'site_bg_color',   'label' => 'Page Background'],
                            ['key' => 'site_text_color', 'label' => 'Body Text'],
                        ]
                    ],
                    [
                        'title' => 'Button Colors',
                        'items' => [
                            ['key' => 'button_bg_color',   'label' => 'Button Background'],
                            ['key' => 'button_text_color', 'label' => 'Button Text'],
                        ]
                    ],
                ];
                ?>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <?php foreach ($colorGroups as $grp): ?>
                        <div class="p-3.5 rounded-2xl border border-slate-200/90 bg-slate-50/50 space-y-2.5">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500"><?= $grp['title'] ?></div>
                            <?php foreach ($grp['items'] as $cf):
                                $ck = $cf['key'];
                                $cv = $current[$ck];
                            ?>
                                <div class="flex items-center justify-between gap-2 bg-white p-2.5 rounded-xl border border-slate-200/80">
                                    <div class="min-w-0">
                                        <p class="font-semibold text-slate-700 truncate"><?= $cf['label'] ?></p>
                                        <input type="text" id="hex_<?= $ck ?>" name="settings[<?= $ck ?>]" value="<?= htmlspecialchars($cv) ?>"
                                            maxlength="7"
                                            oninput="syncColorFromHex('<?= $ck ?>')"
                                            class="mt-1 w-24 font-mono text-[11px] uppercase border border-slate-200 bg-slate-50 rounded-lg px-2 py-1 focus:outline-none focus:border-peacockBlue">
                                    </div>
                                    <input type="color" id="picker_<?= $ck ?>" value="<?= htmlspecialchars($cv) ?>"
                                        oninput="syncColorFromPicker('<?= $ck ?>')"
                                        class="w-10 h-10 rounded-xl border border-slate-200 cursor-pointer bg-transparent shrink-0">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="rounded-2xl border border-slate-200 overflow-hidden shadow-2xs">
                    <div id="previewHeader"
                        style="background-color: <?= htmlspecialchars($current['header_bg_color']) ?>; color: <?= htmlspecialchars($current['header_text_color']) ?>;"
                        class="px-4 py-2.5 flex items-center justify-between text-[11px] font-semibold transition-colors">
                        <span class="tracking-wider font-bold">SH ORNATE</span>
                        <div class="flex items-center gap-3 opacity-90 text-[10px]">
                            <span>Home</span>
                            <span>Sale</span>
                            <span>Rent</span>
                        </div>
                    </div>

                    <div id="previewSiteBody"
                        style="background-color: <?= htmlspecialchars($current['site_bg_color']) ?>; color: <?= htmlspecialchars($current['site_text_color']) ?>;"
                        class="p-4 flex flex-col sm:flex-row items-center justify-between gap-4 transition-colors">
                        <div class="space-y-1 text-center sm:text-left">
                            <p class="font-bold text-xs">Explore Our Collections</p>
                            <p class="text-[11px] opacity-80">Overall site background &amp; body text preview.</p>
                        </div>

                        <div id="previewProductCard"
                            style="background-color: <?= htmlspecialchars($current['product_bg_color']) ?>; color: <?= htmlspecialchars($current['product_text_color']) ?>;"
                            class="w-full sm:w-52 rounded-xl border border-slate-200/80 p-3 shadow-2xs transition-colors">
                            <div class="text-[11px] font-bold">Kundan Bridal Set</div>
                            <div class="text-[10px] opacity-80 mt-0.5">₹1,499 / 3 Days</div>
                            <div id="previewActionBtn"
                                style="background-color: <?= htmlspecialchars($current['button_bg_color']) ?>; color: <?= htmlspecialchars($current['button_text_color']) ?>;"
                                class="mt-2 inline-block px-3 py-1 rounded-md text-[10px] font-semibold transition-colors">
                                Rent Now
                            </div>
                        </div>
                    </div>

                    <div id="previewFooter"
                        style="background-color: <?= htmlspecialchars($current['footer_bg_color']) ?>; color: <?= htmlspecialchars($current['footer_text_color']) ?>;"
                        class="px-4 py-2.5 flex items-center justify-between text-[10px] transition-colors">
                        <span class="font-semibold">© SH ORNATE</span>
                        <span class="opacity-85">Policies • Contact</span>
                    </div>
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save Colors</button>
            </div>
        </form>
    </div>

    <!-- =============================================================== -->
    <!-- POPUP 3: 3 HOMEPAGE BANNERS (WITH IMAGE SIZE SPECS & PREVIEW)   -->
    <!-- =============================================================== -->
    <div id="modal-banners" class="settings-modal-panel hidden w-full max-w-4xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" enctype="multipart/form-data" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="save_banners_form" value="1">
            <input type="hidden" name="section_label" value="Homepage 3 Banners">

            <div class="px-4 sm:px-5 py-3.5 bg-[#FAF8F2] border-b border-amber-200/70 flex items-center justify-between gap-3 shrink-0">
                <div>
                    <h2 class="text-sm sm:text-base font-bold text-slate-800">Storefront Banners (3 Slides)</h2>
                    <p class="text-[11px] text-slate-500">Recommended size: <strong>1920 × 720 px</strong> (16:6 / 16:9 ratio • Max <strong>10 MB</strong> per banner)</p>
                </div>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold shrink-0">✕</button>
            </div>

            <div id="bannerSortableList" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1">
                <?php foreach ($banners as $idx => $b):
                    $slot       = $idx + 1;
                    $imgRel     = (string)($b['image'] ?? '');
                    $previewUrl = resolveBannerPreviewUrl($imgRel);
                    $isActive   = !empty($b['active']);
                ?>
                    <div class="banner-sort-item rounded-2xl border border-slate-200 bg-slate-50/60 p-3.5 sm:p-4 transition"
                        draggable="true"
                        data-slot="<?= $slot ?>">
                        <input type="hidden" name="banner_slot[]" value="<?= $slot ?>">
                        <input type="hidden" name="banner_existing_image[<?= $slot ?>]" id="bannerExisting_<?= $slot ?>" value="<?= htmlspecialchars($imgRel) ?>">
                        <input type="hidden" name="banner_remove_image[<?= $slot ?>]" id="bannerRemove_<?= $slot ?>" value="0">

                        <div class="flex flex-wrap items-center justify-between gap-2 pb-3 mb-3 border-b border-slate-200/80">
                            <div class="flex items-center gap-2 cursor-grab active:cursor-grabbing select-none">
                                <span class="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-500 grid place-items-center" title="Drag to reorder">⋮⋮</span>
                                <span class="banner-order-badge px-2.5 py-1 rounded-lg bg-peacockBlue text-champagneGold font-bold text-[11px]">
                                    Banner #<?= $slot ?>
                                </span>
                                <span id="bannerSizeMeta_<?= $slot ?>" class="text-[10px] font-medium text-slate-400">1920×720 px • Max 10 MB</span>
                            </div>

                            <div class="flex items-center gap-2">
                                <button type="button" onclick="moveBannerCard(this, -1)" title="Move Up"
                                    class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 grid place-items-center font-bold">↑</button>
                                <button type="button" onclick="moveBannerCard(this, 1)" title="Move Down"
                                    class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 grid place-items-center font-bold">↓</button>

                                <label class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white border border-slate-200 cursor-pointer ml-1">
                                    <input type="checkbox" name="banner_active[<?= $slot ?>]" value="1" <?= $isActive ? 'checked' : '' ?> class="accent-peacockGreen rounded">
                                    <span class="font-semibold text-slate-700">Active</span>
                                </label>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-center">
                            <div class="md:col-span-5">
                                <div id="dropzone_<?= $slot ?>"
                                    onclick="document.getElementById('bannerFile_<?= $slot ?>').click()"
                                    ondragover="handleBannerDragOver(event, <?= $slot ?>)"
                                    ondragleave="handleBannerDragLeave(event, <?= $slot ?>)"
                                    ondrop="handleBannerFileDrop(event, <?= $slot ?>)"
                                    class="banner-dropzone relative aspect-[16/9] rounded-xl border-2 border-dashed border-slate-300 bg-white hover:border-peacockBlue cursor-pointer overflow-hidden flex flex-col items-center justify-center text-center p-3 transition">

                                    <input type="file"
                                        id="bannerFile_<?= $slot ?>"
                                        name="banner_file[<?= $slot ?>]"
                                        accept="image/jpeg,image/png,image/webp,image/gif"
                                        onchange="handleBannerFileInput(this, <?= $slot ?>)"
                                        class="hidden">

                                    <img id="bannerPreviewImg_<?= $slot ?>"
                                        src="<?= htmlspecialchars($previewUrl) ?>"
                                        alt="Banner <?= $slot ?>"
                                        class="<?= $previewUrl !== '' ? '' : 'hidden' ?> absolute inset-0 w-full h-full object-cover">

                                    <div id="bannerPlaceholder_<?= $slot ?>"
                                        class="<?= $previewUrl !== '' ? 'hidden' : '' ?> flex flex-col items-center justify-center pointer-events-none">
                                        <div class="w-9 h-9 rounded-full bg-teal-50 text-peacockGreen grid place-items-center mb-1.5">
                                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                                            </svg>
                                        </div>
                                        <p class="font-bold text-slate-700 text-[11px]">Drop Banner Image or Browse</p>
                                        <p class="text-[10px] text-slate-400 mt-0.5">1920×720 px • JPG, PNG, WEBP (Max 10 MB)</p>
                                    </div>

                                    <div id="bannerImgActions_<?= $slot ?>"
                                        class="<?= $previewUrl !== '' ? '' : 'hidden' ?> absolute bottom-2 right-2 z-10 flex items-center gap-1.5">
                                        <span class="px-2 py-1 rounded-md bg-black/70 text-white text-[10px] font-semibold backdrop-blur-xs">Replace</span>
                                        <button type="button"
                                            onclick="event.stopPropagation(); clearBannerImage(<?= $slot ?>)"
                                            class="px-2 py-1 rounded-md bg-rose-600/90 hover:bg-rose-700 text-white text-[10px] font-semibold">
                                            Remove
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div class="md:col-span-7 space-y-2.5">
                                <div>
                                    <label class="block font-semibold text-slate-700 mb-1">Banner Heading</label>
                                    <input type="text" name="banner_title[<?= $slot ?>]" value="<?= htmlspecialchars($b['title'] ?? '') ?>"
                                        class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                                </div>

                                <div>
                                    <label class="block font-semibold text-slate-700 mb-1">Subtitle</label>
                                    <input type="text" name="banner_subtitle[<?= $slot ?>]" value="<?= htmlspecialchars($b['subtitle'] ?? '') ?>"
                                        class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                    <div>
                                        <label class="block font-semibold text-slate-700 mb-1">Button Label</label>
                                        <input type="text" name="banner_cta_text[<?= $slot ?>]" value="<?= htmlspecialchars($b['cta_text'] ?? '') ?>"
                                            class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue">
                                    </div>
                                    <div>
                                        <label class="block font-semibold text-slate-700 mb-1">Button Target URL</label>
                                        <input type="text" name="banner_cta_link[<?= $slot ?>]" value="<?= htmlspecialchars($b['cta_link'] ?? '') ?>"
                                            class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 font-mono text-[11px] focus:outline-none focus:border-peacockBlue">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save All 3 Banners</button>
            </div>
        </form>
    </div>

    <!-- =============================================================== -->
    <!-- POPUP 4: PAYMENT GATEWAYS                                       -->
    <!-- =============================================================== -->
    <div id="modal-payments" class="settings-modal-panel hidden w-full max-w-4xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="Payment Gateways">
            <input type="hidden" name="checkbox_keys[]" value="razorpay_enabled">
            <input type="hidden" name="checkbox_keys[]" value="upi_enabled">
            <input type="hidden" name="checkbox_keys[]" value="cod_enabled">
            <input type="hidden" name="checkbox_keys[]" value="cod_available_for_rental">

            <div class="px-4 sm:px-5 py-3.5 bg-[#FAF8F2] border-b border-amber-200/70 flex items-center justify-between shrink-0">
                <h2 class="text-sm sm:text-base font-bold text-slate-800">Payment Gateways</h2>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
            </div>

            <div class="p-4 sm:p-5 grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-5 items-start text-xs overflow-y-auto flex-1">
                <div class="space-y-4">
                    <div class="p-4 rounded-xl border border-slate-200/90 bg-slate-50/40 space-y-3.5">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-slate-800 text-xs">Razorpay Payment Gateway</span>
                            <label class="relative inline-flex items-center cursor-pointer">
                                <input type="checkbox" name="settings[razorpay_enabled]" value="1" <?= $rzpEnabled ? 'checked' : '' ?>
                                    onchange="toggleMethodSection('razorpayBody', this.checked)" class="sr-only peer">
                                <div class="w-10 h-5 bg-slate-300 rounded-full peer peer-checked:bg-peacockBlue after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:after:translate-x-5"></div>
                            </label>
                        </div>

                        <div id="razorpayBody" class="space-y-3 pt-2.5 border-t border-slate-200/70 <?= $rzpEnabled ? '' : 'opacity-50' ?>">
                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Razorpay Key ID</label>
                                <input type="text" name="settings[razorpay_key_id]" value="<?= htmlspecialchars($current['razorpay_key_id']) ?>"
                                    placeholder="rzp_live_xxxxxxxxxxxxxx"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2.5 font-mono text-xs focus:outline-none focus:border-peacockBlue">
                            </div>

                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Razorpay Key Secret</label>
                                <div class="relative">
                                    <input type="password" name="settings[razorpay_key_secret]" id="rzpSecretInput" value="<?= htmlspecialchars($current['razorpay_key_secret']) ?>"
                                        placeholder="Enter Razorpay Key Secret"
                                        class="w-full border border-slate-200 bg-white rounded-xl pl-3 pr-16 py-2.5 font-mono text-xs focus:outline-none focus:border-peacockBlue">
                                    <button type="button" onclick="toggleSecretField('rzpSecretInput', this)"
                                        class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-peacockBlue hover:underline">
                                        Show
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="p-4 rounded-xl border border-slate-200/90 bg-slate-50/40 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-slate-800 text-xs">Cash on Delivery (COD)</span>
                            <label class="relative inline-flex items-center cursor-pointer">
                                <input type="checkbox" name="settings[cod_enabled]" value="1" <?= $codEnabled ? 'checked' : '' ?> class="sr-only peer">
                                <div class="w-10 h-5 bg-slate-300 rounded-full peer peer-checked:bg-amber-600 after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:after:translate-x-5"></div>
                            </label>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-2.5 border-t border-slate-200/70">
                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Max COD Order Limit (₹)</label>
                                <input type="number" name="settings[cod_max_order_limit]" min="0" value="<?= htmlspecialchars($current['cod_max_order_limit']) ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 text-xs">
                            </div>
                            <label class="flex items-center justify-between p-2.5 rounded-xl bg-white border border-slate-200 cursor-pointer self-end">
                                <span class="font-semibold text-slate-700 text-[11px]">Allow COD on Rentals</span>
                                <input type="checkbox" name="settings[cod_available_for_rental]" value="1" <?= $current['cod_available_for_rental'] === '1' ? 'checked' : '' ?> class="accent-amber-600 rounded">
                            </label>
                        </div>
                    </div>
                </div>

                <div class="p-4 rounded-xl border border-slate-200/90 bg-slate-50/40 space-y-3.5">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-slate-800 text-xs">Direct UPI Payment</span>
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" name="settings[upi_enabled]" value="1" <?= $upiEnabled ? 'checked' : '' ?>
                                onchange="toggleMethodSection('upiBody', this.checked)" class="sr-only peer">
                            <div class="w-10 h-5 bg-slate-300 rounded-full peer peer-checked:bg-peacockGreen after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:after:translate-x-5"></div>
                        </label>
                    </div>

                    <div id="upiBody" class="space-y-3.5 pt-2.5 border-t border-slate-200/70 <?= $upiEnabled ? '' : 'opacity-50' ?>">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Business UPI ID (VPA)</label>
                                <input type="text" name="settings[upi_id]" id="upiIdInput" value="<?= htmlspecialchars($current['upi_id']) ?>"
                                    oninput="updateLiveUpiQr()"
                                    placeholder="shornate@okicici"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2.5 font-mono text-xs focus:outline-none focus:border-peacockGreen">
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Payee Display Name</label>
                                <input type="text" name="settings[upi_merchant_name]" id="upiNameInput" value="<?= htmlspecialchars($current['upi_merchant_name']) ?>"
                                    oninput="updateLiveUpiQr()"
                                    placeholder="SH ORNATE"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2.5 text-xs focus:outline-none focus:border-peacockGreen">
                            </div>
                        </div>

                        <div class="p-3.5 rounded-xl bg-[#F4FBF9] border border-teal-100 flex flex-col sm:flex-row items-center gap-3.5 text-center sm:text-left">
                            <div id="upiQrBox" class="w-24 h-24 rounded-xl bg-white border border-slate-200 flex items-center justify-center p-1.5 shrink-0 shadow-2xs">
                                <img id="upiQrImg" src="" alt="UPI QR" class="w-full h-full object-contain hidden">
                                <span id="upiQrPlaceholder" class="text-[10px] text-slate-400 text-center px-2">Enter UPI ID to generate QR</span>
                            </div>
                            <div class="min-w-0 flex-1 space-y-1 w-full">
                                <div class="text-[11px] font-bold text-peacockGreen">Auto-Generated UPI QR</div>
                                <div id="upiPreviewPayee" class="text-xs font-semibold text-slate-800 truncate"><?= htmlspecialchars($current['upi_merchant_name'] ?: 'SH ORNATE') ?></div>
                                <div id="upiPreviewVpa" class="font-mono text-[11px] text-slate-500 truncate"><?= htmlspecialchars($current['upi_id'] ?: 'Not set yet') ?></div>
                                <div id="upiPreviewLink" class="font-mono text-[10px] text-slate-400 truncate"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save Payment Settings</button>
            </div>
        </form>
    </div>

<!-- =============================================================== -->
    <!-- POPUP 5: STATE MAP + LIVE INDIA POST FETCH + SLABS              -->
    <!-- =============================================================== -->
    <div id="modal-delivery" class="settings-modal-panel hidden w-full max-w-5xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <div class="px-4 sm:px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between shrink-0">
            <div>
                <h2 class="text-sm sm:text-base font-bold text-peacockGreen">State Map &amp; Pincode Delivery Manager</h2>
                <p class="text-[11px] text-slate-500 hidden sm:block">Select a state to fetch official pincodes via India Post API, configure slabs, or add manually.</p>
            </div>
            <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
        </div>

        <div class="p-4 sm:p-5 grid grid-cols-1 lg:grid-cols-12 gap-4 text-xs overflow-y-auto flex-1">
            <!-- LEFT: STATE DROPDOWN + SEPARATE WEIGHT SLABS + SEPARATE DISTANCE SLABS + DEFAULT RULES -->
            <div class="lg:col-span-5 space-y-3.5">
                <div class="p-3.5 rounded-2xl border border-slate-200 bg-slate-50/70 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <label for="deliveryStateSelect" class="font-bold text-slate-700 text-xs">Select State / UT</label>
                        <span id="selectedStateBadge" class="px-2.5 py-0.5 rounded-full bg-peacockBlue text-champagneGold font-bold text-[11px]">
                            Tamil Nadu (TN)
                        </span>
                    </div>

                    <select id="deliveryStateSelect" onchange="selectDeliveryState(this.value)"
                        class="w-full border border-slate-300 bg-white rounded-xl px-3 py-2.5 text-xs font-semibold text-slate-800 focus:outline-none focus:border-peacockBlue cursor-pointer">
                        <option value="ALL">All Saved States</option>
                        <?php foreach ($indianStates as $sCode => $sName): ?>
                            <option value="<?= $sCode ?>" <?= $sCode === 'TN' ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sName) ?> (<?= $sCode ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php
                $weightSlabs   = json_decode((string)($current['weight_slabs'] ?? '[]'), true) ?: [];
                $distanceSlabs = json_decode((string)($current['distance_slabs'] ?? '[]'), true) ?: [];
                ?>

                <!-- 1. WEIGHT-BASED SHIPPING SLABS (SEPARATE SAVE, STAYS OPEN) -->
                <div class="p-3.5 rounded-2xl border border-slate-200 bg-white space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-slate-800">Weight-Based Shipping Slabs</span>
                        <button type="button" onclick="addWeightSlabRow()"
                            class="px-2.5 py-1 rounded-lg bg-teal-50 hover:bg-teal-100 text-peacockGreen font-bold text-[10px] transition">
                            + Add Slab
                        </button>
                    </div>

                    <div class="rounded-xl border border-slate-200 overflow-x-auto">
                        <table class="w-full text-left border-collapse text-[11px]">
                            <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 border-b border-slate-200">
                                <tr>
                                    <th class="py-1.5 px-2">Min</th>
                                    <th class="py-1.5 px-2">Max</th>
                                    <th class="py-1.5 px-1.5 w-16">Unit</th>
                                    <th class="py-1.5 px-2">Fee (₹)</th>
                                    <th class="py-1.5 px-1 w-6"></th>
                                </tr>
                            </thead>
                            <tbody id="weightSlabsBody" class="divide-y divide-slate-100">
                                <?php if (empty($weightSlabs)): ?>
                                    <tr id="emptyWeightSlabRow">
                                        <td colspan="5" class="py-3 px-2 text-center text-slate-400 text-[11px]">
                                            No weight slabs added. Click <strong>+ Add Slab</strong> to add.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                                <?php foreach ($weightSlabs as $ws):
                                    $wUnit = ($ws['unit'] ?? 'gm') === 'kg' ? 'kg' : 'gm';
                                    $wMin  = $ws['min_val'] ?? ($ws['min_g'] ?? 0);
                                    $wMax  = $ws['max_val'] ?? ($ws['max_g'] ?? 0);
                                ?>
                                    <tr>
                                        <td class="p-1.5">
                                            <input type="number" name="weight_slab_min[]" min="0" step="any" value="<?= htmlspecialchars((string)$wMin) ?>"
                                                class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono">
                                        </td>
                                        <td class="p-1.5">
                                            <input type="number" name="weight_slab_max[]" min="0" step="any" value="<?= htmlspecialchars((string)$wMax) ?>"
                                                class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono">
                                        </td>
                                        <td class="p-1.5">
                                            <select name="weight_slab_unit[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white font-semibold">
                                                <option value="gm" <?= $wUnit === 'gm' ? 'selected' : '' ?>>gm</option>
                                                <option value="kg" <?= $wUnit === 'kg' ? 'selected' : '' ?>>kg</option>
                                            </select>
                                        </td>
                                        <td class="p-1.5">
                                            <input type="number" name="weight_slab_charge[]" min="0" step="1" value="<?= (float)$ws['charge'] ?>"
                                                class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono font-semibold text-peacockBlue">
                                        </td>
                                        <td class="p-1.5 text-center">
                                            <button type="button" onclick="removeWeightSlabRow(this)" class="text-rose-500 hover:text-rose-700 font-bold">✕</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="flex justify-end">
                        <button type="button" onclick="saveWeightSlabsAjax(this)"
                            class="px-3.5 py-1.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white font-semibold transition">
                            Save
                        </button>
                    </div>
                </div>

                <!-- 2. DISTANCE / STATE-TO-STATE + WEIGHT SLABS (SEPARATE SAVE, STAYS OPEN) -->
                <div class="p-3.5 rounded-2xl border border-slate-200 bg-white space-y-2.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <span class="font-bold text-slate-800 block">Distance / State Route Slabs</span>
                        </div>
                        <button type="button" onclick="addDistanceSlabRow()"
                            class="px-2.5 py-1 rounded-lg bg-sky-50 hover:bg-sky-100 text-peacockBlue font-bold text-[10px] transition">
                            + Add Route
                        </button>
                    </div>

                    <div class="rounded-xl border border-slate-200 overflow-x-auto">
                        <table class="w-full min-w-[420px] text-left border-collapse text-[11px]">
                            <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 border-b border-slate-200">
                                <tr>
                                    <th class="py-1.5 px-1.5">From State</th>
                                    <th class="py-1.5 px-1.5">To State</th>
                                    <th class="py-1.5 px-1.5 w-14">Min Wt</th>
                                    <th class="py-1.5 px-1.5 w-14">Max Wt</th>
                                    <th class="py-1.5 px-1 w-14">Unit</th>
                                    <th class="py-1.5 px-1.5 w-16">Fee (₹)</th>
                                    <th class="py-1.5 px-1 w-6"></th>
                                </tr>
                            </thead>
                            <tbody id="distanceSlabsBody" class="divide-y divide-slate-100">
                                <?php if (empty($distanceSlabs)): ?>
                                    <tr id="emptyDistanceSlabRow">
                                        <td colspan="7" class="py-3 px-2 text-center text-slate-400 text-[11px]">
                                            No state-to-state routes added. Click <strong>+ Add Route</strong> to add.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                                <?php foreach ($distanceSlabs as $ds):
                                    $fromSt = $ds['from_state'] ?? 'TN';
                                    $toSt   = $ds['to_state'] ?? 'KL';
                                    $dUnit  = ($ds['unit'] ?? 'gm') === 'kg' ? 'kg' : 'gm';
                                    $dMin   = $ds['min_val'] ?? ($ds['min_g'] ?? 0);
                                    $dMax   = $ds['max_val'] ?? ($ds['max_g'] ?? 0);
                                ?>
                                    <tr>
                                        <td class="p-1">
                                            <select name="dist_from_state[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white">
                                                <?php foreach ($indianStates as $sc => $sn): ?>
                                                    <option value="<?= $sc ?>" <?= $sc === $fromSt ? 'selected' : '' ?>><?= htmlspecialchars($sn) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="p-1">
                                            <select name="dist_to_state[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white">
                                                <?php foreach ($indianStates as $sc => $sn): ?>
                                                    <option value="<?= $sc ?>" <?= $sc === $toSt ? 'selected' : '' ?>><?= htmlspecialchars($sn) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td class="p-1">
                                            <input type="number" name="dist_weight_min[]" min="0" step="any" value="<?= htmlspecialchars((string)$dMin) ?>"
                                                class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono">
                                        </td>
                                        <td class="p-1">
                                            <input type="number" name="dist_weight_max[]" min="0" step="any" value="<?= htmlspecialchars((string)$dMax) ?>"
                                                class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono">
                                        </td>
                                        <td class="p-1">
                                            <select name="dist_weight_unit[]" class="w-full border border-slate-200 rounded-lg px-1 py-1 bg-white font-semibold">
                                                <option value="gm" <?= $dUnit === 'gm' ? 'selected' : '' ?>>gm</option>
                                                <option value="kg" <?= $dUnit === 'kg' ? 'selected' : '' ?>>kg</option>
                                            </select>
                                        </td>
                                        <td class="p-1">
                                            <input type="number" name="dist_slab_charge[]" min="0" step="1" value="<?= (float)$ds['charge'] ?>"
                                                class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono font-semibold text-peacockBlue">
                                        </td>
                                        <td class="p-1 text-center">
                                            <button type="button" onclick="removeDistanceSlabRow(this)" class="text-rose-500 hover:text-rose-700 font-bold">✕</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="flex justify-end">
                        <button type="button" onclick="saveDistanceSlabsAjax(this)"
                            class="px-3.5 py-1.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white font-semibold transition">
                            Save
                        </button>
                    </div>
                </div>

                <!-- 3. GENERAL DELIVERY THRESHOLDS (CLEANED, STAYS OPEN ON SAVE) -->
                <div class="p-3.5 rounded-2xl border border-slate-200 bg-white space-y-2.5">
                    <div class="font-bold text-slate-800">Default Shipping &amp; Free Delivery Rules</div>
                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Default Charge (₹)</label>
                            <input type="number" id="globalDeliveryFee" min="0" value="<?= htmlspecialchars($current['delivery_fee']) ?>"
                                class="w-full border border-slate-200 rounded-xl px-3 py-1.5">
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Free Above (₹)</label>
                            <input type="number" id="globalFreeDeliveryAbove" min="0" value="<?= htmlspecialchars($current['free_delivery_above']) ?>"
                                class="w-full border border-slate-200 rounded-xl px-3 py-1.5">
                        </div>
                    </div>

                    <div class="flex justify-end pt-1">
                        <button type="button" onclick="saveDeliveryRulesAjax(this)"
                            class="px-3.5 py-1.5 rounded-xl bg-peacockGreen hover:bg-peacockBlue text-white font-semibold transition">
                            Save
                        </button>
                    </div>
                </div>
            </div>

            <!-- RIGHT: LIVE INDIA POST API + MANUAL ADD + SAVED PINCODES -->
            <div class="lg:col-span-7 space-y-3.5">

                <!-- 1. MANUAL PINCODE ADD BAR -->
                <div class="p-3.5 rounded-2xl border border-amber-200/80 bg-[#FAF8F2] space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-1">
                        <span class="font-bold text-slate-800 text-xs">Manual Pincode Entry (<span id="manualStateLabel">Tamil Nadu</span>)</span>
                        <span class="text-[10px] text-slate-500">Leave description blank to auto-detect</span>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-12 gap-2">
                        <div class="col-span-1 sm:col-span-3">
                            <input type="text" id="manualPinInput" maxlength="6" placeholder="6-digit PIN"
                                oninput="this.value=this.value.replace(/\D/g,'')"
                                class="w-full border border-slate-200 bg-white rounded-xl px-2.5 py-2 font-mono text-xs focus:outline-none focus:border-peacockBlue">
                        </div>
                        <div class="col-span-1 sm:col-span-2">
                            <div class="relative">
                                <span class="absolute left-2 top-1/2 -translate-y-1/2 text-slate-400 font-bold">₹</span>
                                <input type="number" id="manualChargeInput" min="0" value="<?= (int)$current['delivery_fee'] ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl pl-5 pr-1.5 py-2 text-xs font-semibold">
                            </div>
                        </div>
                        <div class="col-span-2 sm:col-span-5">
                            <input type="text" id="manualDescInput" placeholder="Area / City Description (optional)"
                                class="w-full border border-slate-200 bg-white rounded-xl px-2.5 py-2 text-xs focus:outline-none focus:border-peacockBlue">
                        </div>
                        <div class="col-span-2 sm:col-span-2">
                            <button type="button" onclick="addManualPincode()"
                                class="w-full py-2 px-2 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white font-bold transition">
                                + Add
                            </button>
                        </div>
                    </div>
                </div>

                <!-- 2. LIVE INDIA POST GOV API SEARCH & FETCH BOX -->
                <div class="p-3.5 rounded-2xl border border-teal-200 bg-[#F4FBF9] space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="px-2 py-0.5 rounded-md bg-peacockBlue text-champagneGold font-bold text-[10px]">INDIA POST API</span>
                            <span class="font-bold text-peacockGreen">Fetch in <span id="govApiStateTitle">Tamil Nadu</span></span>
                        </div>
                        <span id="govApiCountBadge" class="text-[11px] font-semibold text-slate-600">Loading...</span>
                    </div>

                    <div class="grid grid-cols-12 gap-2">
                        <div class="col-span-7 sm:col-span-7">
                            <input type="text" id="govApiSearchInput"
                                onkeydown="if(event.key==='Enter'){event.preventDefault(); fetchGovPincodes();}"
                                placeholder="City/district or 6-digit PIN..."
                                class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 text-xs focus:outline-none focus:border-peacockBlue">
                        </div>
                        <div class="col-span-5 sm:col-span-2">
                            <div class="relative">
                                <span class="absolute left-2 top-1/2 -translate-y-1/2 text-slate-400 font-bold">₹</span>
                                <input type="number" id="bulkImportCharge" min="0" value="<?= (int)$current['delivery_fee'] ?>"
                                    title="Shipping charge for fetched pincodes"
                                    class="w-full border border-slate-200 bg-white rounded-xl pl-5 pr-1.5 py-2 text-xs font-semibold">
                            </div>
                        </div>
                        <div class="col-span-12 sm:col-span-3">
                            <button type="button" onclick="fetchGovPincodes()"
                                class="w-full py-2 px-3 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white font-bold transition">
                                Fetch
                            </button>
                        </div>
                    </div>
                    <!-- Live Fetched India Post Pincodes Results -->
                    <div id="govApiResultsContainer" class="max-h-36 overflow-y-auto rounded-xl border border-teal-100 bg-white divide-y divide-slate-100">
                        <div class="p-3 text-center text-slate-400 text-xs">Fetching official India Post records...</div>
                    </div>
                </div>

                <!-- 3. SAVED / CONFIGURED PINCODES IN YOUR STORE -->
                <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden">
                    <div class="px-4 py-2.5 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                        <div class="font-bold text-slate-800">
                            Saved Store Pincodes (<span id="visiblePinCount">0</span>)
                        </div>
                        <input type="text" id="pincodeSearchInput" oninput="filterPincodeTable()"
                            placeholder="Filter saved pincodes..."
                            class="border border-slate-200 bg-white rounded-xl px-3 py-1 text-xs w-full sm:w-44 focus:outline-none focus:border-peacockBlue">
                    </div>

                    <div class="overflow-x-auto max-h-[240px] overflow-y-auto">
                        <table class="w-full min-w-[540px] text-left border-collapse">
                            <thead class="bg-slate-50 text-[10px] uppercase text-slate-500 border-b border-slate-200 sticky top-0 z-10">
                                <tr>
                                    <th class="py-2 px-3">Pincode</th>
                                    <th class="py-2 px-3">Area Description</th>
                                    <th class="py-2 px-3 w-24">Shipping (₹)</th>
                                    <th class="py-2 px-3 text-center">Delivery</th>
                                    <th class="py-2 px-3 text-right">Remove</th>
                                </tr>
                            </thead>
                            <tbody id="pincodeTableBody" class="divide-y divide-slate-100 text-xs">
                                <?php if (empty($allPincodes)): ?>
                                    <tr id="emptySavedRow">
                                        <td colspan="5" class="py-5 text-center text-slate-400">
                                            No pincodes saved yet. Add one manually or fetch from India Post above.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                                <?php foreach ($allPincodes as $pin):
                                    $pid     = (int)$pin['id'];
                                    $pActive = (int)$pin['is_active'] === 1;
                                ?>
                                    <tr class="pincode-row hover:bg-slate-50/80 transition <?= $pActive ? '' : 'bg-rose-50/40' ?>"
                                        data-id="<?= $pid ?>"
                                        data-state="<?= htmlspecialchars($pin['state_code']) ?>"
                                        data-search="<?= strtolower(htmlspecialchars($pin['pincode'] . ' ' . $pin['description'] . ' ' . $pin['state_name'])) ?>">
                                        <td class="py-2 px-3 font-mono font-bold text-slate-800">
                                            <?= htmlspecialchars($pin['pincode']) ?>
                                            <span class="block text-[10px] font-sans font-normal text-slate-400"><?= htmlspecialchars($pin['state_code']) ?></span>
                                        </td>
                                        <td class="py-2 px-3">
                                            <input type="text" id="pinDesc_<?= $pid ?>" value="<?= htmlspecialchars($pin['description']) ?>"
                                                onchange="savePincodeRow(<?= $pid ?>)"
                                                class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs focus:outline-none focus:border-peacockBlue">
                                        </td>
                                        <td class="py-2 px-3">
                                            <input type="number" id="pinCharge_<?= $pid ?>" min="0" step="1" value="<?= (float)$pin['shipping_charge'] ?>"
                                                onchange="savePincodeRow(<?= $pid ?>)"
                                                class="w-20 border border-slate-200 rounded-lg px-2 py-1 font-mono text-xs focus:outline-none focus:border-peacockBlue">
                                        </td>
                                        <td class="py-2 px-3 text-center">
                                            <label class="inline-flex items-center gap-1 cursor-pointer">
                                                <input type="checkbox" id="pinActive_<?= $pid ?>" <?= $pActive ? 'checked' : '' ?>
                                                    onchange="togglePincodeStatus(<?= $pid ?>, this.checked)"
                                                    class="w-3.5 h-3.5 accent-peacockGreen rounded">
                                                <span id="pinStatusBadge_<?= $pid ?>"
                                                    class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $pActive ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-700' ?>">
                                                    <?= $pActive ? 'Deliverable' : 'Disabled' ?>
                                                </span>
                                            </label>
                                        </td>
                                        <td class="py-2 px-3 text-right whitespace-nowrap">
                                            <button type="button" onclick="deletePincodeRow(<?= $pid ?>)"
                                                class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-[11px] font-bold" title="Delete">
                                                ✕
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- =============================================================== -->
    <!-- POPUP 7: SOCIAL MEDIA & WHATSAPP DESK                           -->
    <!-- =============================================================== -->
    <div id="modal-social" class="settings-modal-panel hidden w-full max-w-2xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="Social Media Links">

            <div class="px-4 sm:px-5 py-3.5 bg-[#F4FBF9] border-b border-teal-100 flex items-center justify-between shrink-0">
                <h2 class="text-sm sm:text-base font-bold text-peacockGreen">Social Media &amp; WhatsApp Desk</h2>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
            </div>

            <div class="p-4 sm:p-5 space-y-3.5 text-xs overflow-y-auto flex-1">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Instagram URL</label>
                        <input type="url" name="settings[social_instagram]" value="<?= htmlspecialchars($current['social_instagram']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Facebook URL</label>
                        <input type="url" name="settings[social_facebook]" value="<?= htmlspecialchars($current['social_facebook']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">YouTube Channel URL</label>
                        <input type="url" name="settings[social_youtube]" value="<?= htmlspecialchars($current['social_youtube']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Pinterest Lookbook URL</label>
                        <input type="url" name="settings[social_pinterest]" value="<?= htmlspecialchars($current['social_pinterest']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Default WhatsApp Enquiry Message</label>
                    <input type="text" name="settings[whatsapp_prefill]" value="<?= htmlspecialchars($current['whatsapp_prefill']) ?>"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockGreen">
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockGreen hover:bg-peacockBlue text-white text-xs font-semibold transition">Save Social Links</button>
            </div>
        </form>
    </div>

    <!-- =============================================================== -->
    <!-- POPUP 8: STOREFRONT CONTROLS & SEO                              -->
    <!-- =============================================================== -->
    <div id="modal-controls" class="settings-modal-panel hidden w-full max-w-2xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="Storefront Controls & Alerts">
            <input type="hidden" name="checkbox_keys[]" value="maintenance_mode">
            <input type="hidden" name="checkbox_keys[]" value="notify_new_order">

            <div class="px-4 sm:px-5 py-3.5 bg-[#F8FAFC] border-b border-slate-200/80 flex items-center justify-between shrink-0">
                <h2 class="text-sm sm:text-base font-bold text-slate-800">Storefront Controls &amp; SEO</h2>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
            </div>

            <div class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="flex items-center justify-between p-3.5 rounded-xl bg-amber-50/60 border border-amber-200/80 cursor-pointer">
                        <div>
                            <span class="block font-semibold text-slate-800">Maintenance Mode</span>
                            <span class="text-[10px] text-slate-500">Pause public storefront browsing</span>
                        </div>
                        <input type="checkbox" name="settings[maintenance_mode]" value="1"
                            <?= $current['maintenance_mode'] === '1' ? 'checked' : '' ?>
                            class="w-4 h-4 accent-amber-600 rounded">
                    </label>

                    <label class="flex items-center justify-between p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 cursor-pointer">
                        <div>
                            <span class="block font-semibold text-slate-800">New Order &amp; Enquiry Alerts</span>
                            <span class="text-[10px] text-slate-500">Show bell alerts in admin console</span>
                        </div>
                        <input type="checkbox" name="settings[notify_new_order]" value="1"
                            <?= $current['notify_new_order'] === '1' ? 'checked' : '' ?>
                            class="w-4 h-4 accent-peacockBlue rounded">
                    </label>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Low Inventory Alert Threshold (Units)</label>
                    <input type="number" name="settings[low_stock_threshold]" min="0" max="50" value="<?= htmlspecialchars($current['low_stock_threshold']) ?>"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2.5 focus:outline-none focus:border-peacockBlue">
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Homepage SEO Meta Description</label>
                    <textarea name="settings[seo_meta_description]" rows="2"
                        class="w-full border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-peacockBlue"><?= htmlspecialchars($current['seo_meta_description']) ?></textarea>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 border-t border-slate-100">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Rental Terms URL</label>
                        <input type="text" name="settings[rental_terms_url]" value="<?= htmlspecialchars($current['rental_terms_url']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono text-[11px]">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Return &amp; Refund URL</label>
                        <input type="text" name="settings[return_refund_policy_url]" value="<?= htmlspecialchars($current['return_refund_policy_url']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono text-[11px]">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Privacy Policy URL</label>
                        <input type="text" name="settings[privacy_policy_url]" value="<?= htmlspecialchars($current['privacy_policy_url']) ?>"
                            class="w-full border border-slate-200 rounded-xl px-3 py-2 font-mono text-[11px]">
                    </div>
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save Controls</button>
            </div>
        </form>
    </div>
    <!-- =============================================================== -->
    <!-- POPUP 9: FONT & TYPOGRAPHY CUSTOMIZATION                        -->
    <!-- =============================================================== -->
    <div id="modal-fonts" class="settings-modal-panel hidden w-full max-w-3xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" enctype="multipart/form-data" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="Font & Typography">

            <div class="px-4 sm:px-5 py-3.5 bg-[#FAF8F2] border-b border-amber-200/70 flex items-center justify-between gap-2 shrink-0">
                <div>
                    <h2 class="text-sm sm:text-base font-bold text-slate-800">Font &amp; Typography</h2>
                </div>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
            </div>

            <div class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1">
                <?php
                $curHeading    = $current['font_heading'] ?? 'Cormorant Garamond';
                $curBody       = $current['font_body'] ?? 'Plus Jakarta Sans';
                $curScale      = (int)($current['font_scale'] ?? 100);
                if ($curScale < 80 || $curScale > 130) $curScale = 100;
                $headingListJson = $current['heading_font_list'] ?? $defaults['heading_font_list'];
                $bodyListJson    = $current['body_font_list'] ?? $defaults['body_font_list'];
                ?>

                <input type="hidden" name="heading_font_list_json" id="headingFontListJson" value="<?= htmlspecialchars($headingListJson) ?>">
                <input type="hidden" name="body_font_list_json" id="bodyFontListJson" value="<?= htmlspecialchars($bodyListJson) ?>">

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <!-- 1. HEADING FONT -->
                    <div class="p-3.5 rounded-2xl border border-slate-200 bg-slate-50/50 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-slate-800">1. Heading Font</span>
                            <button type="button" onclick="resetFontListToDefaults('heading')" class="text-[10px] font-semibold text-slate-500 hover:text-peacockBlue underline">Reset 4 Defaults</button>
                        </div>

                        <div>
                            <div class="flex items-center gap-1.5">
                                <select id="selectFont_heading" name="font_heading" onchange="handleFontDropdownChange('heading')"
                                    class="w-full border border-slate-200 rounded-xl px-3 py-2 bg-white font-semibold text-slate-800 focus:outline-none focus:border-peacockBlue">
                                </select>
                                <button type="button" onclick="removeSelectedFontFromDropdown('heading')" title="Remove selected font from list"
                                    class="px-2.5 py-2 rounded-xl border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold shrink-0 transition">
                                    🗑
                                </button>
                            </div>
                        </div>

                        <div class="pt-2 border-t border-slate-200/70">
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-semibold text-slate-600">Upload Fonts</label>
                                <a href="https://fonts.google.com/" target="_blank" rel="noopener noreferrer"
                                    class="text-[10px] font-semibold text-peacockBlue hover:underline">
                                    Download Google Fonts ↗
                                </a>
                            </div>
                            <input type="file" id="uploadFont_heading" name="custom_font_heading" accept=".woff2,.woff,.ttf,.otf"
                                onchange="handleCustomFontUpload(this, 'heading')"
                                class="w-full text-[11px] text-slate-600 file:mr-2.5 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-peacockBlue file:text-white hover:file:bg-peacockGreen cursor-pointer">
                        </div>
                    </div>

                    <!-- 2. BODY FONT -->
                    <div class="p-3.5 rounded-2xl border border-slate-200 bg-slate-50/50 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-slate-800">2. Body Font</span>
                            <button type="button" onclick="resetFontListToDefaults('body')" class="text-[10px] font-semibold text-slate-500 hover:text-peacockBlue underline">Reset 4 Defaults</button>
                        </div>

                        <div>
                            <div class="flex items-center gap-1.5">
                                <select id="selectFont_body" name="font_body" onchange="handleFontDropdownChange('body')"
                                    class="w-full border border-slate-200 rounded-xl px-3 py-2 bg-white font-semibold text-slate-800 focus:outline-none focus:border-peacockBlue">
                                </select>
                                <button type="button" onclick="removeSelectedFontFromDropdown('body')" title="Remove selected font from list"
                                    class="px-2.5 py-2 rounded-xl border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold shrink-0 transition">
                                    🗑
                                </button>
                            </div>
                        </div>

                        <div class="pt-2 border-t border-slate-200/70">
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-semibold text-slate-600">Upload Fonts</label>
                                <a href="https://fonts.google.com/" target="_blank" rel="noopener noreferrer"
                                    class="text-[10px] font-semibold text-peacockBlue hover:underline">
                                    Download Google Fonts ↗
                                </a>
                            </div>
                            <input type="file" id="uploadFont_body" name="custom_font_body" accept=".woff2,.woff,.ttf,.otf"
                                onchange="handleCustomFontUpload(this, 'body')"
                                class="w-full text-[11px] text-slate-600 file:mr-2.5 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-peacockBlue file:text-white hover:file:bg-peacockGreen cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- VOLUME-STYLE TEXT SCALE SLIDER (MIN 80% - MAX 130%) -->
                <div class="p-3.5 rounded-2xl border border-slate-200 bg-slate-50/40 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-slate-800">Base Storefront Text Scale</span>
                        <span id="fontScaleValueBadge" class="px-2.5 py-0.5 rounded-full bg-peacockBlue text-champagneGold font-mono font-bold text-[11px]">
                            <?= $curScale ?>%
                        </span>
                    </div>
                    <div class="flex items-center gap-3">
                        <button type="button" onclick="stepFontScale(-5)" class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 font-bold text-slate-700 grid place-items-center shrink-0" title="Decrease">−</button>
                        <span class="text-[10px] font-bold text-slate-400 uppercase shrink-0">Min 80%</span>
                        <input type="range" id="rangeFontScale" name="settings[font_scale]" min="80" max="130" step="1" value="<?= $curScale ?>"
                            oninput="updateLiveFontPreview()"
                            class="w-full h-2 bg-slate-200 rounded-lg appearance-none cursor-pointer accent-peacockBlue">
                        <span class="text-[10px] font-bold text-slate-400 uppercase shrink-0">Max 130%</span>
                        <button type="button" onclick="stepFontScale(5)" class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 font-bold text-slate-700 grid place-items-center shrink-0" title="Increase">+</button>
                    </div>
                </div>

                <!-- LIVE PREVIEW -->
                <div class="p-5 rounded-2xl border border-slate-200 bg-[#FFFDF9] space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] uppercase tracking-widest text-amber-700 font-bold">Live Typography Preview</span>
                        <a href="https://fonts.google.com" target="_blank" rel="noopener" class="text-[10px] font-semibold text-peacockBlue hover:underline">Browse Google Fonts ↗</a>
                    </div>
                    <h3 id="previewHeadingText" class="text-2xl font-bold text-[#063C37] leading-snug">
                        Royal Bridal &amp; Temple Jewellery Edit
                    </h3>
                    <p id="previewBodyText" class="text-xs text-slate-600 leading-relaxed">
                        Handcrafted heirloom-inspired Kundan and Nakshi sets curated for weddings, engagements, and festive celebrations. Available for flexible rentals or outright purchase.
                    </p>
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save Typography</button>
            </div>
        </form>
    </div>
    <!-- =============================================================== -->
    <!-- POPUP 10: GST, TAX & INVOICING SETTINGS                         -->
    <!-- =============================================================== -->
    <div id="modal-tax" class="settings-modal-panel hidden w-full max-w-2xl bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden my-auto flex flex-col max-h-[88vh]">
        <form method="POST" class="flex flex-col min-h-0 overflow-hidden">
            <input type="hidden" name="save_settings" value="1">
            <input type="hidden" name="section_label" value="GST & Tax Rules">
            <input type="hidden" name="checkbox_keys[]" value="gst_enabled">
            <input type="hidden" name="checkbox_keys[]" value="tax_inclusive_pricing">

            <div class="px-4 sm:px-5 py-3.5 bg-[#F2F8FB] border-b border-sky-100 flex items-center justify-between shrink-0">
                <div>
                    <h2 class="text-sm sm:text-base font-bold text-peacockBlue">GST, HSN/SAC &amp; Invoicing Rules</h2>
                    <p class="text-[11px] text-slate-500">Separate Indian GST compliance for Jewellery Sales vs Rentals</p>
                </div>
                <button type="button" onclick="closeAllSettingsModals()" class="w-8 h-8 rounded-lg hover:bg-slate-200/70 text-slate-600 grid place-items-center text-sm font-bold">✕</button>
            </div>

            <div class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="flex items-center justify-between p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 cursor-pointer">
                        <span class="font-semibold text-slate-800">Enable GST Billing</span>
                        <input type="checkbox" name="settings[gst_enabled]" value="1" <?= $current['gst_enabled'] === '1' ? 'checked' : '' ?> class="w-4 h-4 accent-peacockBlue rounded">
                    </label>
                    <label class="flex items-center justify-between p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 cursor-pointer">
                        <span class="font-semibold text-slate-800">Prices Include GST (Inclusive)</span>
                        <input type="checkbox" name="settings[tax_inclusive_pricing]" value="1" <?= $current['tax_inclusive_pricing'] === '1' ? 'checked' : '' ?> class="w-4 h-4 accent-peacockBlue rounded">
                    </label>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="p-3.5 rounded-xl border border-slate-200 bg-slate-50/40 space-y-2.5">
                        <div class="font-bold text-slate-800">Outright Jewellery Sale</div>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Sale GST (%)</label>
                                <input type="number" step="0.01" name="settings[sale_gst_percentage]" value="<?= htmlspecialchars($current['sale_gst_percentage']) ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2">
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">HSN Code</label>
                                <input type="text" name="settings[sale_hsn_code]" value="<?= htmlspecialchars($current['sale_hsn_code']) ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 font-mono">
                            </div>
                        </div>
                    </div>

                    <div class="p-3.5 rounded-xl border border-slate-200 bg-slate-50/40 space-y-2.5">
                        <div class="font-bold text-slate-800">Jewellery Rental Service</div>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Rental GST (%)</label>
                                <input type="number" step="0.01" name="settings[rental_gst_percentage]" value="<?= htmlspecialchars($current['rental_gst_percentage']) ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2">
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">SAC Code</label>
                                <input type="text" name="settings[rental_sac_code]" value="<?= htmlspecialchars($current['rental_sac_code']) ?>"
                                    class="w-full border border-slate-200 bg-white rounded-xl px-3 py-2 font-mono">
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Invoice Number Prefix</label>
                    <input type="text" name="settings[invoice_prefix]" value="<?= htmlspecialchars($current['invoice_prefix']) ?>" placeholder="SHO-"
                        class="w-full sm:w-56 border border-slate-200 rounded-xl px-3 py-2 font-mono uppercase">
                </div>
            </div>

            <div class="px-4 sm:px-5 py-3.5 bg-slate-50 border-t border-slate-200/80 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeAllSettingsModals()" class="flex-1 sm:flex-none px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold hover:bg-slate-100">Cancel</button>
                <button type="submit" class="flex-1 sm:flex-none px-5 py-2.5 rounded-xl bg-peacockBlue hover:bg-peacockGreen text-white text-xs font-semibold transition">Save Tax Rules</button>
            </div>
        </form>
    </div>
</div>

<!-- FLOATING TOAST CONTAINER -->
<div id="toastContainer" class="fixed top-20 right-4 sm:right-8 z-50 space-y-2 max-w-[calc(100vw-2rem)] sm:max-w-sm"></div>

<script>
    const STATE_NAMES = <?= json_encode($indianStates) ?>;
    const SAVED_PINS = <?= json_encode($savedPinSet) ?>;
    let currentSelectedState = 'TN';
    let lastFetchedGovRecords = [];

    function formatBytes(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(0) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    }

    // ================= STATE MAP, MANUAL ADD & INDIA POST LIVE API =================
    function selectDeliveryState(stateCode) {
        currentSelectedState = stateCode;

        const dropdown = document.getElementById('deliveryStateSelect');
        if (dropdown && dropdown.value !== stateCode) {
            dropdown.value = stateCode;
        }

        const activeStateName = stateCode === 'ALL' ? 'Tamil Nadu' : (STATE_NAMES[stateCode] || stateCode);
        const label = stateCode === 'ALL' ? 'All Saved States' : `${activeStateName} (${stateCode})`;

        const badge = document.getElementById('selectedStateBadge');
        const apiTitle = document.getElementById('govApiStateTitle');
        const manualLbl = document.getElementById('manualStateLabel');

        if (badge) badge.textContent = label;
        if (apiTitle) apiTitle.textContent = activeStateName;
        if (manualLbl) manualLbl.textContent = activeStateName;

        const searchEl = document.getElementById('govApiSearchInput');
        if (searchEl) searchEl.value = '';

        filterPincodeTable();
        fetchGovPincodes();
    }

    async function addManualPincode() {
        const stateCode = currentSelectedState === 'ALL' ? 'TN' : currentSelectedState;
        const pinEl = document.getElementById('manualPinInput');
        const descEl = document.getElementById('manualDescInput');
        const chargeEl = document.getElementById('manualChargeInput');

        const pincode = (pinEl?.value || '').trim();
        const desc = (descEl?.value || '').trim();
        const charge = chargeEl?.value || '150';

        if (pincode.length !== 6) {
            showToast('Please enter a valid 6-digit pincode.', 'error');
            pinEl?.focus();
            return;
        }

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'add');
        fd.append('state_code', stateCode);
        fd.append('pincode', pincode);
        fd.append('description', desc);
        fd.append('shipping_charge', charge);
        fd.append('is_active', '1');

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        if (data.ok && data.record) {
            SAVED_PINS[data.record.pincode] = true;
            if (pinEl) pinEl.value = '';
            if (descEl) descEl.value = '';
            showToast(data.message);
            appendOrUpdateSavedRow(data.record);
        } else {
            showToast(data.message || 'Could not add pincode.', 'error');
        }
    }

    async function fetchGovPincodes() {
        const stateCode = currentSelectedState === 'ALL' ? 'TN' : currentSelectedState;
        const query = document.getElementById('govApiSearchInput')?.value.trim() || '';
        const box = document.getElementById('govApiResultsContainer');
        const countLbl = document.getElementById('govApiCountBadge');

        if (box) {
            box.innerHTML = `<div class="p-3 text-center text-slate-500 text-xs animate-pulse">Fetching live India Post pincodes for ${STATE_NAMES[stateCode] || stateCode}...</div>`;
        }
        if (countLbl) countLbl.textContent = 'Fetching...';

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'fetch_gov_api');
        fd.append('state_code', stateCode);
        fd.append('query', query);

        try {
            const res = await fetch('settings.php', {
                method: 'POST',
                body: fd
            });
            const data = await res.json();

            lastFetchedGovRecords = data.records || [];
            if (countLbl) countLbl.textContent = `${lastFetchedGovRecords.length} Pincodes Found`;

            if (!data.ok || lastFetchedGovRecords.length === 0) {
                box.innerHTML = `<div class="p-3 text-center text-slate-400 text-xs">No pincodes found for "${query}" in ${STATE_NAMES[stateCode] || stateCode}. Enter a city/district name or 6-digit PIN above.</div>`;
                return;
            }

            box.innerHTML = lastFetchedGovRecords.map(rec => {
                const isAdded = !!SAVED_PINS[rec.pincode];
                const safeDesc = rec.description.replace(/"/g, '&quot;').replace(/'/g, "\\'");
                return `
                <div class="flex items-center justify-between gap-2 px-3 py-1.5 hover:bg-slate-50 text-xs">
                    <div class="min-w-0">
                        <span class="font-mono font-bold text-peacockBlue">${rec.pincode}</span>
                        <span class="text-slate-700 font-medium ml-2">${rec.description}</span>
                    </div>
                    <button type="button"
                            onclick="importSingleGovPin('${rec.pincode}', '${safeDesc}', this)"
                            class="shrink-0 px-2.5 py-1 rounded-lg text-[11px] font-semibold transition ${isAdded ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-peacockGreen hover:bg-peacockBlue text-white'}">
                        ${isAdded ? '✓ Saved' : '+ Add'}
                    </button>
                </div>
            `;
            }).join('');
        } catch (err) {
            if (box) box.innerHTML = `<div class="p-3 text-center text-rose-500 text-xs">Unable to reach India Post API right now.</div>`;
        }
    }

    async function importSingleGovPin(pincode, description, btnEl) {
        const stateCode = currentSelectedState === 'ALL' ? 'TN' : currentSelectedState;
        const charge = document.getElementById('bulkImportCharge')?.value || '150';

        if (btnEl) {
            btnEl.disabled = true;
            btnEl.textContent = 'Saving...';
        }

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'add');
        fd.append('state_code', stateCode);
        fd.append('pincode', pincode);
        fd.append('description', description);
        fd.append('shipping_charge', charge);
        fd.append('is_active', '1');

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        if (data.ok && data.record) {
            SAVED_PINS[pincode] = true;
            if (btnEl) {
                btnEl.textContent = '✓ Saved';
                btnEl.className = 'shrink-0 px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200';
            }
            showToast(data.message);
            appendOrUpdateSavedRow(data.record);
        } else {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.textContent = '+ Add';
            }
            showToast(data.message || 'Failed to save pincode.', 'error');
        }
    }

    async function bulkImportGovPincodes() {
        if (lastFetchedGovRecords.length === 0) {
            showToast('No fetched pincodes to import.', 'error');
            return;
        }
        const stateCode = currentSelectedState === 'ALL' ? 'TN' : currentSelectedState;
        const charge = document.getElementById('bulkImportCharge')?.value || '150';

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'bulk_import');
        fd.append('state_code', stateCode);
        fd.append('shipping_charge', charge);
        fd.append('items', JSON.stringify(lastFetchedGovRecords));

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        if (data.ok) {
            showToast(data.message);
            setTimeout(() => location.reload(), 700);
        } else {
            showToast(data.message || 'Bulk import failed.', 'error');
        }
    }

    function appendOrUpdateSavedRow(rec) {
        document.getElementById('emptySavedRow')?.remove();
        const tbody = document.getElementById('pincodeTableBody');
        if (!tbody) return;

        const existing = tbody.querySelector(`tr[data-id="${rec.id}"]`);
        if (existing) {
            const dInp = document.getElementById('pinDesc_' + rec.id);
            const cInp = document.getElementById('pinCharge_' + rec.id);
            if (dInp) dInp.value = rec.description;
            if (cInp) cInp.value = rec.shipping_charge;
            existing.setAttribute('data-state', rec.state_code);
            existing.setAttribute('data-search', `${rec.pincode} ${rec.description} ${rec.state_name}`.toLowerCase());
            filterPincodeTable();
            return;
        }

        const tr = document.createElement('tr');
        tr.className = 'pincode-row hover:bg-slate-50/80 transition bg-emerald-50/30';
        tr.setAttribute('data-id', rec.id);
        tr.setAttribute('data-state', rec.state_code);
        tr.setAttribute('data-search', `${rec.pincode} ${rec.description} ${rec.state_name}`.toLowerCase());
tr.innerHTML = `
        <td class="py-2 px-3 font-mono font-bold text-slate-800">
            ${rec.pincode}
            <span class="block text-[10px] font-sans font-normal text-slate-400">${rec.state_code}</span>
        </td>
        <td class="py-2 px-3">
            <input type="text" id="pinDesc_${rec.id}" value="${rec.description.replace(/"/g, '&quot;')}"
                   onchange="savePincodeRow(${rec.id})"
                   class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs focus:outline-none focus:border-peacockBlue">
        </td>
        <td class="py-2 px-3">
            <input type="number" id="pinCharge_${rec.id}" min="0" step="1" value="${rec.shipping_charge}"
                   onchange="savePincodeRow(${rec.id})"
                   class="w-20 border border-slate-200 rounded-lg px-2 py-1 font-mono text-xs focus:outline-none focus:border-peacockBlue">
        </td>
        <td class="py-2 px-3 text-center">
            <label class="inline-flex items-center gap-1 cursor-pointer">
                <input type="checkbox" id="pinActive_${rec.id}" checked
                       onchange="togglePincodeStatus(${rec.id}, this.checked)"
                       class="w-3.5 h-3.5 accent-peacockGreen rounded">
                <span id="pinStatusBadge_${rec.id}"
                      class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">
                    Deliverable
                </span>
            </label>
        </td>
        <td class="py-2 px-3 text-right whitespace-nowrap">
            <button type="button" onclick="deletePincodeRow(${rec.id})"
                    class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-[11px] font-bold" title="Delete">
                ✕
            </button>
        </td>
    `;
        tbody.prepend(tr);
        filterPincodeTable();
    }

    function filterPincodeTable() {
        const query = (document.getElementById('pincodeSearchInput')?.value || '').trim().toLowerCase();
        let visibleCount = 0;

        document.querySelectorAll('#pincodeTableBody .pincode-row').forEach(row => {
            const rowState = row.getAttribute('data-state');
            const rowSearch = row.getAttribute('data-search') || '';
            const stateMatch = (currentSelectedState === 'ALL' || rowState === currentSelectedState);
            const searchMatch = (query === '' || rowSearch.includes(query));

            if (stateMatch && searchMatch) {
                row.classList.remove('hidden');
                visibleCount++;
            } else {
                row.classList.add('hidden');
            }
        });

        const countEl = document.getElementById('visiblePinCount');
        if (countEl) countEl.textContent = visibleCount;
    }

    async function savePincodeRow(id) {
        const desc = document.getElementById('pinDesc_' + id)?.value.trim() || '';
        const charge = document.getElementById('pinCharge_' + id)?.value || '0';
        const active = document.getElementById('pinActive_' + id)?.checked ? '1' : '0';

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'update_row');
        fd.append('id', id);
        fd.append('description', desc);
        fd.append('shipping_charge', charge);
        fd.append('is_active', active);

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        showToast(data.message || 'Updated', data.ok ? 'success' : 'error');
    }

    async function togglePincodeStatus(id, isChecked) {
        const badge = document.getElementById('pinStatusBadge_' + id);
        const row = badge?.closest('tr');
        if (badge) {
            badge.textContent = isChecked ? 'Deliverable' : 'Disabled';
            badge.className = isChecked ?
                'px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800' :
                'px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-700';
        }
        if (row) {
            row.classList.toggle('bg-rose-50/40', !isChecked);
        }

        const fd = new FormData();
        fd.append('pincode_ajax_action', 'toggle');
        fd.append('id', id);
        fd.append('is_active', isChecked ? '1' : '0');

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        showToast(data.message || 'Status updated', data.ok ? 'success' : 'error');
    }

    async function deletePincodeRow(id) {
        if (!confirm('Remove this pincode permanently?')) return;
        const fd = new FormData();
        fd.append('pincode_ajax_action', 'delete');
        fd.append('id', id);

        const res = await fetch('settings.php', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        if (data.ok) {
            document.querySelector(`tr[data-id="${id}"]`)?.remove();
            filterPincodeTable();
            showToast(data.message);
        }
    }

    // ================= MODAL POPUP CONTROLS =================
    function openSettingsModal(modalId) {
        const backdrop = document.getElementById('settingsModalBackdrop');
        document.querySelectorAll('.settings-modal-panel').forEach(p => p.classList.add('hidden'));
        const target = document.getElementById(modalId);
        if (backdrop && target) {
            backdrop.classList.remove('hidden');
            target.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
            if (modalId === 'modal-delivery') {
                selectDeliveryState(currentSelectedState);
            }
            if (modalId === 'modal-payments') {
                updateLiveUpiQr();
            }
            if (modalId === 'modal-fonts') {
                renderFontDropdown('heading');
                renderFontDropdown('body');
                updateLiveFontPreview();
            }
        }
    }

    let customHeadingFontActive = false;
    let customBodyFontActive = false;

    const DEFAULT_FONT_LISTS = {
        heading: [{
                name: 'Cormorant Garamond',
                type: 'google',
                file: ''
            },
            {
                name: 'Playfair Display',
                type: 'google',
                file: ''
            },
            {
                name: 'Cinzel',
                type: 'google',
                file: ''
            },
            {
                name: 'Lora',
                type: 'google',
                file: ''
            }
        ],
        body: [{
                name: 'Plus Jakarta Sans',
                type: 'google',
                file: ''
            },
            {
                name: 'Inter',
                type: 'google',
                file: ''
            },
            {
                name: 'Poppins',
                type: 'google',
                file: ''
            },
            {
                name: 'Montserrat',
                type: 'google',
                file: ''
            }
        ]
    };

    let fontListsState = {
        heading: JSON.parse(document.getElementById('headingFontListJson')?.value || '[]'),
        body: JSON.parse(document.getElementById('bodyFontListJson')?.value || '[]')
    };
    let activeFontsState = {
        heading: <?= json_encode($curHeading) ?>,
        body: <?= json_encode($curBody) ?>
    };
    let sessionBlobFonts = {};

    function renderFontDropdown(role) {
        const selectEl = document.getElementById('selectFont_' + role);
        const hiddenJsonEl = document.getElementById(role + 'FontListJson');
        if (!selectEl) return;

        let list = fontListsState[role];
        if (!Array.isArray(list) || list.length === 0) {
            list = JSON.parse(JSON.stringify(DEFAULT_FONT_LISTS[role]));
            fontListsState[role] = list;
        }

        if (hiddenJsonEl) {
            hiddenJsonEl.value = JSON.stringify(list);
        }

        const currentVal = activeFontsState[role] || list[0].name;
        selectEl.innerHTML = '';

        list.forEach(item => {
            const opt = document.createElement('option');
            opt.value = item.name;
            opt.textContent = item.type === 'upload' ? `${item.name} (Uploaded)` : item.name;
            if (item.name === currentVal) opt.selected = true;
            selectEl.appendChild(opt);
        });
    }

    function handleFontDropdownChange(role) {
        const selectEl = document.getElementById('selectFont_' + role);
        if (!selectEl) return;
        activeFontsState[role] = selectEl.value;
        updateLiveFontPreview();
    }

    function removeSelectedFontFromDropdown(role) {
        const selectEl = document.getElementById('selectFont_' + role);
        if (!selectEl) return;

        if (fontListsState[role].length <= 1) {
            showToast('At least one font must remain in the dropdown.', 'error');
            return;
        }

        const toRemove = selectEl.value;
        fontListsState[role] = fontListsState[role].filter(f => f.name !== toRemove);
        activeFontsState[role] = fontListsState[role][0].name;

        const fileInp = document.getElementById('uploadFont_' + role);
        if (fileInp) fileInp.value = '';

        renderFontDropdown(role);
        updateLiveFontPreview();
        showToast(`Removed "${toRemove}" from dropdown.`);
    }

    function resetFontListToDefaults(role) {
        fontListsState[role] = JSON.parse(JSON.stringify(DEFAULT_FONT_LISTS[role]));
        activeFontsState[role] = fontListsState[role][0].name;
        renderFontDropdown(role);
        updateLiveFontPreview();
        showToast(`Restored 4 default ${role} fonts.`);
    }

    function handleCustomFontUpload(inputEl, role) {
        const file = inputEl.files?.[0];
        if (!file) return;

        const cleanName = file.name.replace(/\.[^/.]+$/, '').replace(/[^a-zA-Z0-9 _-]/g, ' ').trim() || ('Custom ' + role);
        const blobUrl = URL.createObjectURL(file);

        const fontFace = new FontFace(cleanName, `url(${blobUrl})`);
        fontFace.load().then((loadedFace) => {
            document.fonts.add(loadedFace);
            sessionBlobFonts[cleanName] = true;

            const existingIdx = fontListsState[role].findIndex(f => f.name.toLowerCase() === cleanName.toLowerCase());
            if (existingIdx >= 0) {
                fontListsState[role][existingIdx].type = 'upload';
            } else {
                fontListsState[role].push({
                    name: cleanName,
                    type: 'upload',
                    file: ''
                });
            }

            activeFontsState[role] = cleanName;
            renderFontDropdown(role);
            updateLiveFontPreview();
            showToast(`Added "${cleanName}" to dropdown & preview!`);
        }).catch(() => {
            showToast('Invalid font file. Please upload a valid WOFF2, WOFF, TTF, or OTF file.', 'error');
        });
    }

    function stepFontScale(delta) {
        const slider = document.getElementById('rangeFontScale');
        if (!slider) return;
        const next = Math.min(130, Math.max(80, parseInt(slider.value || '100', 10) + delta));
        slider.value = next;
        updateLiveFontPreview();
    }

    function updateLiveFontPreview() {
        const headingFont = activeFontsState.heading || 'Cormorant Garamond';
        const bodyFont = activeFontsState.body || 'Plus Jakarta Sans';
        const scale = parseInt(document.getElementById('rangeFontScale')?.value || '100', 10);

        const badge = document.getElementById('fontScaleValueBadge');
        if (badge) badge.textContent = `${scale}%`;

        const googleFamilies = [];
        const hItem = fontListsState.heading.find(f => f.name === headingFont);
        const bItem = fontListsState.body.find(f => f.name === bodyFont);

        if ((!hItem || hItem.type === 'google') && !sessionBlobFonts[headingFont]) {
            googleFamilies.push(`family=${encodeURIComponent(headingFont)}:wght@400;600;700`);
        }
        if ((!bItem || bItem.type === 'google') && !sessionBlobFonts[bodyFont]) {
            googleFamilies.push(`family=${encodeURIComponent(bodyFont)}:wght@400;500;600`);
        }

        if (googleFamilies.length > 0) {
            let linkEl = document.getElementById('dynamic-google-fonts-preview');
            if (!linkEl) {
                linkEl = document.createElement('link');
                linkEl.id = 'dynamic-google-fonts-preview';
                linkEl.rel = 'stylesheet';
                document.head.appendChild(linkEl);
            }
            linkEl.href = `https://fonts.googleapis.com/css2?${googleFamilies.join('&')}&display=swap`;
        }

        const hPreview = document.getElementById('previewHeadingText');
        const bPreview = document.getElementById('previewBodyText');

        if (hPreview) {
            hPreview.style.fontFamily = `'${headingFont}', serif`;
            hPreview.style.fontSize = `${(24 * scale) / 100}px`;
        }
        if (bPreview) {
            bPreview.style.fontFamily = `'${bodyFont}', sans-serif`;
            bPreview.style.fontSize = `${(12 * scale) / 100}px`;
        }
    }

    function closeAllSettingsModals() {
        const backdrop = document.getElementById('settingsModalBackdrop');
        document.querySelectorAll('.settings-modal-panel').forEach(p => p.classList.add('hidden'));
        if (backdrop) backdrop.classList.add('hidden');
        document.body.style.overflow = '';
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeAllSettingsModals();
    });

    // ================= 3 BANNERS: DRAG & DROP FILE UPLOAD (MAX 2MB) =================
    function handleBannerDragOver(e, slot) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + slot)?.classList.add('drag-over');
    }

    function handleBannerDragLeave(e, slot) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + slot)?.classList.remove('drag-over');
    }

    async function handleBannerFileDrop(e, slot) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + slot)?.classList.remove('drag-over');

        const fileInput = document.getElementById('bannerFile_' + slot);
        if (!fileInput) return;

        // 1. Standard OS file drop (from File Explorer / Desktop)
        const files = e.dataTransfer?.files;
        if (files && files.length > 0) {
            const dt = new DataTransfer();
            dt.items.add(files[0]);
            fileInput.files = dt.files;
            previewSelectedBanner(files[0], slot);
            return;
        }

        // 2. Web / External App drop (e.g. dragged from ChatGPT or another browser tab)
        let imgUrl = '';
        const htmlData = e.dataTransfer?.getData('text/html');
        if (htmlData) {
            const doc = new DOMParser().parseFromString(htmlData, 'text/html');
            const imgEl = doc.querySelector('img');
            if (imgEl?.src) imgUrl = imgEl.src;
        }
        if (!imgUrl) {
            imgUrl = (e.dataTransfer?.getData('text/uri-list') || e.dataTransfer?.getData('text/plain') || '').trim();
        }

        if (!imgUrl) {
            showToast('Could not read dropped image. Try saving it to your PC first.', 'error');
            return;
        }

        try {
            showToast('Importing dropped image...', 'success');
            const res = await fetch(imgUrl);
            if (!res.ok) throw new Error('Fetch blocked by CORS');
            const blob = await res.blob();

            if (!blob.type.startsWith('image/')) {
                showToast('Dropped item is not a valid image.', 'error');
                return;
            }

            const ext = (blob.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
            const file = new File([blob], `dropped_banner_${slot}.${ext}`, {
                type: blob.type
            });

            const dt = new DataTransfer();
            dt.items.add(file);
            fileInput.files = dt.files;
            previewSelectedBanner(file, slot);
        } catch (err) {
            // Fallback if ChatGPT's CDN blocks direct browser fetch (CORS)
            showToast('This app blocks direct drag-and-drop (CORS). Right-click → Save Image, then upload.', 'error');
        }
    }

    function handleBannerFileInput(inputEl, slot) {
        if (inputEl.files && inputEl.files[0]) {
            previewSelectedBanner(inputEl.files[0], slot);
        }
    }

    function previewSelectedBanner(file, slot) {
        if (!file.type.startsWith('image/')) {
            showToast('Please upload a valid image file (JPG, PNG, or WEBP).', 'error');
            return;
        }
        if (file.size > 10 * 1024 * 1024) {
            showToast(`Banner #${slot} is ${formatBytes(file.size)}. Maximum allowed size is 10 MB.`, 'error');
            const fileInput = document.getElementById('bannerFile_' + slot);
            if (fileInput) fileInput.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = function(ev) {
            const img = document.getElementById('bannerPreviewImg_' + slot);
            const ph = document.getElementById('bannerPlaceholder_' + slot);
            const act = document.getElementById('bannerImgActions_' + slot);
            const rem = document.getElementById('bannerRemove_' + slot);
            const meta = document.getElementById('bannerSizeMeta_' + slot);

            if (img) {
                img.src = ev.target.result;
                img.classList.remove('hidden');
            }
            if (ph) ph.classList.add('hidden');
            if (act) act.classList.remove('hidden');
            if (rem) rem.value = '0';
            if (meta) meta.textContent = `Selected: ${formatBytes(file.size)} (Max 10 MB)`;
        };
        reader.readAsDataURL(file);
    }

    function clearBannerImage(slot) {
        const fileInput = document.getElementById('bannerFile_' + slot);
        const img = document.getElementById('bannerPreviewImg_' + slot);
        const ph = document.getElementById('bannerPlaceholder_' + slot);
        const act = document.getElementById('bannerImgActions_' + slot);
        const rem = document.getElementById('bannerRemove_' + slot);
        const meta = document.getElementById('bannerSizeMeta_' + slot);

        if (fileInput) fileInput.value = '';
        if (img) {
            img.src = '';
            img.classList.add('hidden');
        }
        if (ph) ph.classList.remove('hidden');
        if (act) act.classList.add('hidden');
        if (rem) rem.value = '1';
        if (meta) meta.textContent = '1920×720 px • Max 10 MB';
    }

    function initBannerDragReorder() {
        const list = document.getElementById('bannerSortableList');
        if (!list) return;

        let draggedEl = null;

        list.querySelectorAll('.banner-sort-item').forEach(item => {
            item.addEventListener('dragstart', (e) => {
                if (e.target.closest('input, textarea, button')) {
                    e.preventDefault();
                    return;
                }
                draggedEl = item;
                item.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
            });

            item.addEventListener('dragend', () => {
                item.classList.remove('dragging');
                draggedEl = null;
                refreshBannerOrderNumbers();
            });

            item.addEventListener('dragover', (e) => {
                if (!draggedEl || draggedEl === item) return;
                e.preventDefault();
                const rect = item.getBoundingClientRect();
                const offset = e.clientY - rect.top;
                if (offset > rect.height / 2) {
                    item.after(draggedEl);
                } else {
                    item.before(draggedEl);
                }
            });
        });
    }

    function moveBannerCard(btn, direction) {
        const card = btn.closest('.banner-sort-item');
        const list = document.getElementById('bannerSortableList');
        if (!card || !list) return;

        if (direction === -1 && card.previousElementSibling) {
            card.previousElementSibling.before(card);
        } else if (direction === 1 && card.nextElementSibling) {
            card.nextElementSibling.after(card);
        }
        refreshBannerOrderNumbers();
    }

    function refreshBannerOrderNumbers() {
        document.querySelectorAll('#bannerSortableList .banner-sort-item').forEach((card, idx) => {
            const badge = card.querySelector('.banner-order-badge');
            if (badge) badge.textContent = 'Banner #' + (idx + 1);
        });
    }

    // ================= COLOR CUSTOMIZATION HELPERS =================
    function syncColorFromPicker(key) {
        const picker = document.getElementById('picker_' + key);
        const hex = document.getElementById('hex_' + key);
        if (picker && hex) {
            hex.value = picker.value.toUpperCase();
            updateThemePreview();
        }
    }

    function syncColorFromHex(key) {
        const picker = document.getElementById('picker_' + key);
        const hex = document.getElementById('hex_' + key);
        if (picker && hex && /^#[0-9A-Fa-f]{6}$/.test(hex.value.trim())) {
            picker.value = hex.value.trim().toUpperCase();
            updateThemePreview();
        }
    }

    function updateThemePreview() {
        const headerBg = document.getElementById('hex_header_bg_color')?.value || '#063C37';
        const headerText = document.getElementById('hex_header_text_color')?.value || '#FFFDF9';
        const footerBg = document.getElementById('hex_footer_bg_color')?.value || '#063C37';
        const footerText = document.getElementById('hex_footer_text_color')?.value || '#F5EFE6';
        const prodBg = document.getElementById('hex_product_bg_color')?.value || '#FFFFFF';
        const prodText = document.getElementById('hex_product_text_color')?.value || '#1E293B';
        const siteBg = document.getElementById('hex_site_bg_color')?.value || '#FFFDF9';
        const siteText = document.getElementById('hex_site_text_color')?.value || '#1E293B';
        const btnBg = document.getElementById('hex_button_bg_color')?.value || '#07564C';
        const btnText = document.getElementById('hex_button_text_color')?.value || '#FFFFFF';

        const pHeader = document.getElementById('previewHeader');
        const pFooter = document.getElementById('previewFooter');
        const pProd = document.getElementById('previewProductCard');
        const pSite = document.getElementById('previewSiteBody');
        const pBtn = document.getElementById('previewActionBtn');

        if (pHeader) {
            pHeader.style.backgroundColor = headerBg;
            pHeader.style.color = headerText;
        }
        if (pFooter) {
            pFooter.style.backgroundColor = footerBg;
            pFooter.style.color = footerText;
        }
        if (pProd) {
            pProd.style.backgroundColor = prodBg;
            pProd.style.color = prodText;
        }
        if (pSite) {
            pSite.style.backgroundColor = siteBg;
            pSite.style.color = siteText;
        }
        if (pBtn) {
            pBtn.style.backgroundColor = btnBg;
            pBtn.style.color = btnText;
        }
    }

    function resetDefaultColors() {
        const defaults = {
            header_bg_color: '#063C37',
            header_text_color: '#FFFDF9',
            footer_bg_color: '#063C37',
            footer_text_color: '#F5EFE6',
            product_bg_color: '#FFFFFF',
            product_text_color: '#1E293B',
            site_bg_color: '#FFFDF9',
            site_text_color: '#1E293B',
            button_bg_color: '#07564C',
            button_text_color: '#FFFFFF'
        };
        Object.entries(defaults).forEach(([k, val]) => {
            const picker = document.getElementById('picker_' + k);
            const hex = document.getElementById('hex_' + k);
            if (picker) picker.value = val;
            if (hex) hex.value = val;
        });
        updateThemePreview();
    }

    // ================= PAYMENT HELPERS =================
    function toggleSecretField(id, btn) {
        const inp = document.getElementById(id);
        if (!inp) return;
        if (inp.type === 'password') {
            inp.type = 'text';
            btn.textContent = 'Hide';
        } else {
            inp.type = 'password';
            btn.textContent = 'Show';
        }
    }

    function toggleMethodSection(sectionId, isEnabled) {
        const box = document.getElementById(sectionId);
        if (box) box.classList.toggle('opacity-50', !isEnabled);
    }

    function updateLiveUpiQr() {
        const vpa = document.getElementById('upiIdInput')?.value.trim() || '';
        const payee = document.getElementById('upiNameInput')?.value.trim() || 'SH ORNATE';
        const qrImg = document.getElementById('upiQrImg');
        const placeholder = document.getElementById('upiQrPlaceholder');
        const payeeLbl = document.getElementById('upiPreviewPayee');
        const vpaLbl = document.getElementById('upiPreviewVpa');
        const linkLbl = document.getElementById('upiPreviewLink');

        if (payeeLbl) payeeLbl.textContent = payee;
        if (vpaLbl) vpaLbl.textContent = vpa || 'Not set yet';

        if (vpa !== '' && vpa.includes('@')) {
            const upiUri = `upi://pay?pa=${encodeURIComponent(vpa)}&pn=${encodeURIComponent(payee)}&cu=INR`;
            if (linkLbl) linkLbl.textContent = upiUri;
            if (qrImg) {
                qrImg.src = `https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=${encodeURIComponent(upiUri)}`;
                qrImg.classList.remove('hidden');
            }
            if (placeholder) placeholder.classList.add('hidden');
        } else {
            if (linkLbl) linkLbl.textContent = '';
            if (qrImg) {
                qrImg.src = '';
                qrImg.classList.add('hidden');
            }
            if (placeholder) placeholder.classList.remove('hidden');
        }
    }

    function showToast(message, type = 'success') {
        const container = document.getElementById('toastContainer');
        const isErr = type === 'error';
        container.innerHTML = `
        <div id="toastNotification"
             class="flex items-center gap-3 border ${isErr ? 'bg-rose-50 border-rose-300 text-rose-950' : 'bg-emerald-50 border-emerald-300 text-emerald-950'} shadow-lg rounded-2xl px-4 py-3 transition-all duration-300">
            <div class="w-8 h-8 rounded-xl ${isErr ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700'} flex items-center justify-center shrink-0">
                ${isErr ? '!' : '✓'}
            </div>
            <div class="text-xs font-semibold pr-2">${message}</div>
            <button type="button" onclick="this.parentElement.remove()" class="opacity-60 hover:opacity-100 text-xs ml-auto">✕</button>
        </div>
    `;
        setTimeout(() => {
            const t = document.getElementById('toastNotification');
            if (t) t.remove();
        }, 3500);
    }

    function validateGeneralSettings(form) {
        const waInput = form.querySelector('input[name="settings[whatsapp_number]"]');
        if (waInput) {
            const cleanWa = waInput.value.replace(/\D/g, '');
            waInput.value = cleanWa;
            if (!/^91\d{10}$/.test(cleanWa)) {
                showToast('WhatsApp Number must start with 91 followed by 10 digits (e.g. 919876543210).', 'error');
                waInput.focus();
                return false;
            }
        }
        const gstInput = form.querySelector('input[name="settings[gstin_number]"]');
        if (gstInput && gstInput.value.trim() !== '') {
            gstInput.value = gstInput.value.trim().toUpperCase();
        }
        return true;
    }

    // ================= LOGO & FAVICON UPLOAD HELPERS (WITH SIZE VALIDATION) =================
    function handleImgDragOver(e, type) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + type)?.classList.add('drag-over');
    }

    function handleImgDragLeave(e, type) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + type)?.classList.remove('drag-over');
    }

    function handleImgFileDrop(e, type) {
        e.preventDefault();
        e.stopPropagation();
        document.getElementById('dropzone_' + type)?.classList.remove('drag-over');
        const files = e.dataTransfer?.files;
        if (!files || files.length === 0) return;
        const fileInput = document.getElementById(type === 'logo' ? 'logoFile' : 'faviconFile');
        const maxMb = type === 'logo' ? 2 : 0.5;
        if (fileInput) {
            const dt = new DataTransfer();
            dt.items.add(files[0]);
            fileInput.files = dt.files;
            previewSelectedImg(files[0], type, maxMb);
        }
    }

    function handleImgFileInput(inputEl, type, maxMb = 2) {
        if (inputEl.files && inputEl.files[0]) {
            previewSelectedImg(inputEl.files[0], type, maxMb);
        }
    }

    function previewSelectedImg(file, type, maxMb = 2) {
        if (!file.type.startsWith('image/')) {
            showToast('Please upload a valid image file.', 'error');
            return;
        }
        const maxBytes = maxMb * 1024 * 1024;
        if (file.size > maxBytes) {
            const label = type === 'logo' ? 'Company Logo' : 'Favicon';
            const limitLabel = maxMb >= 1 ? `${maxMb} MB` : `${Math.round(maxMb * 1024)} KB`;
            showToast(`${label} (${formatBytes(file.size)}) exceeds maximum allowed size of ${limitLabel}.`, 'error');
            const fileInput = document.getElementById(type === 'logo' ? 'logoFile' : 'faviconFile');
            if (fileInput) fileInput.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = function(ev) {
            const img = document.getElementById('previewImg_' + type);
            const ph = document.getElementById('placeholder_' + type);
            const act = document.getElementById('imgActions_' + type);
            const rem = document.getElementById(type === 'logo' ? 'removeLogo' : 'removeFavicon');
            const badge = document.getElementById('fileSizeBadge_' + type);

            if (img) {
                img.src = ev.target.result;
                img.classList.remove('hidden');
            }
            if (ph) ph.classList.add('hidden');
            if (act) act.classList.remove('hidden');
            if (rem) rem.value = '0';
            if (badge) badge.textContent = `Selected: ${formatBytes(file.size)}`;
        };
        reader.readAsDataURL(file);
    }

    function clearImg(type) {
        const fileInput = document.getElementById(type === 'logo' ? 'logoFile' : 'faviconFile');
        const img = document.getElementById('previewImg_' + type);
        const ph = document.getElementById('placeholder_' + type);
        const act = document.getElementById('imgActions_' + type);
        const rem = document.getElementById(type === 'logo' ? 'removeLogo' : 'removeFavicon');
        const badge = document.getElementById('fileSizeBadge_' + type);

        if (fileInput) fileInput.value = '';
        if (img) {
            img.src = '';
            img.classList.add('hidden');
        }
        if (ph) ph.classList.remove('hidden');
        if (act) act.classList.add('hidden');
        if (rem) rem.value = '1';
        if (badge) badge.textContent = type === 'logo' ? '400×120 px • Max 2 MB' : '32×32 px • 512 KB';
    }

    window.addEventListener('DOMContentLoaded', () => {
        initBannerDragReorder();
        <?php if ($toastMessage !== ''): ?>
            showToast(<?= json_encode($toastMessage) ?>, <?= json_encode($toastType) ?>);
        <?php endif; ?>
    });

function buildStateOptionsHtml(selectedCode = 'TN') {
        return Object.entries(STATE_NAMES)
            .map(([code, name]) => `<option value="${code}" ${code === selectedCode ? 'selected' : ''}>${name}</option>`)
            .join('');
    }

    function addWeightSlabRow() {
        const tbody = document.getElementById('weightSlabsBody');
        if (!tbody) return;
        document.getElementById('emptyWeightSlabRow')?.remove();

        const maxInputs = tbody.querySelectorAll('input[name="weight_slab_max[]"]');
        const unitSelects = tbody.querySelectorAll('select[name="weight_slab_unit[]"]');
        const lastUnit = unitSelects.length > 0 ? unitSelects[unitSelects.length - 1].value : 'gm';
        const lastMax = maxInputs.length > 0 ? parseFloat(maxInputs[maxInputs.length - 1].value || '0') : 0;
        const nextMin = lastMax > 0 ? (lastUnit === 'kg' ? lastMax : lastMax + 1) : 0;
        const nextMax = lastUnit === 'kg' ? (nextMin + 1) : (nextMin + 500);

        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="p-1.5"><input type="number" name="weight_slab_min[]" min="0" step="any" value="${nextMin}" class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono"></td>
            <td class="p-1.5"><input type="number" name="weight_slab_max[]" min="0" step="any" value="${nextMax}" class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono"></td>
            <td class="p-1.5">
                <select name="weight_slab_unit[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white font-semibold">
                    <option value="gm" ${lastUnit === 'gm' ? 'selected' : ''}>gm</option>
                    <option value="kg" ${lastUnit === 'kg' ? 'selected' : ''}>kg</option>
                </select>
            </td>
            <td class="p-1.5"><input type="number" name="weight_slab_charge[]" min="0" step="1" value="150" class="w-full border border-slate-200 rounded-lg px-2 py-1 font-mono font-semibold text-peacockBlue"></td>
            <td class="p-1.5 text-center"><button type="button" onclick="removeWeightSlabRow(this)" class="text-rose-500 hover:text-rose-700 font-bold">✕</button></td>
        `;
        tbody.appendChild(tr);
    }

    function removeWeightSlabRow(btn) {
        const tbody = document.getElementById('weightSlabsBody');
        btn.closest('tr')?.remove();
        if (tbody && tbody.querySelectorAll('tr').length === 0) {
            tbody.innerHTML = `<tr id="emptyWeightSlabRow"><td colspan="5" class="py-3 px-2 text-center text-slate-400 text-[11px]">No weight slabs added. Click <strong>+ Add Slab</strong> to add.</td></tr>`;
        }
    }

    function addDistanceSlabRow() {
        const tbody = document.getElementById('distanceSlabsBody');
        if (!tbody) return;
        document.getElementById('emptyDistanceSlabRow')?.remove();

        const fromDefault = currentSelectedState === 'ALL' ? 'TN' : currentSelectedState;
        const toDefault = fromDefault === 'KL' ? 'TN' : 'KL';

        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="p-1">
                <select name="dist_from_state[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white">
                    ${buildStateOptionsHtml(fromDefault)}
                </select>
            </td>
            <td class="p-1">
                <select name="dist_to_state[]" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 bg-white">
                    ${buildStateOptionsHtml(toDefault)}
                </select>
            </td>
            <td class="p-1"><input type="number" name="dist_weight_min[]" min="0" step="any" value="0" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono"></td>
            <td class="p-1"><input type="number" name="dist_weight_max[]" min="0" step="any" value="500" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono"></td>
            <td class="p-1">
                <select name="dist_weight_unit[]" class="w-full border border-slate-200 rounded-lg px-1 py-1 bg-white font-semibold">
                    <option value="gm" selected>gm</option>
                    <option value="kg">kg</option>
                </select>
            </td>
            <td class="p-1"><input type="number" name="dist_slab_charge[]" min="0" step="1" value="180" class="w-full border border-slate-200 rounded-lg px-1.5 py-1 font-mono font-semibold text-peacockBlue"></td>
            <td class="p-1 text-center"><button type="button" onclick="removeDistanceSlabRow(this)" class="text-rose-500 hover:text-rose-700 font-bold">✕</button></td>
        `;
        tbody.appendChild(tr);
    }

    function removeDistanceSlabRow(btn) {
        const tbody = document.getElementById('distanceSlabsBody');
        btn.closest('tr')?.remove();
        if (tbody && tbody.querySelectorAll('tr').length === 0) {
            tbody.innerHTML = `<tr id="emptyDistanceSlabRow"><td colspan="7" class="py-3 px-2 text-center text-slate-400 text-[11px]">No state-to-state routes added. Click <strong>+ Add Route</strong> to add.</td></tr>`;
        }
    }

    async function saveWeightSlabsAjax(btn) {
        const origText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Saving...';

        const fd = new FormData();
        fd.append('delivery_ajax_action', 'save_weight_slabs');

        document.querySelectorAll('#weightSlabsBody tr').forEach(tr => {
            const minInp = tr.querySelector('input[name="weight_slab_min[]"]');
            const maxInp = tr.querySelector('input[name="weight_slab_max[]"]');
            const unitSel = tr.querySelector('select[name="weight_slab_unit[]"]');
            const chgInp = tr.querySelector('input[name="weight_slab_charge[]"]');
            if (minInp && maxInp && unitSel && chgInp) {
                fd.append('weight_slab_min[]', minInp.value);
                fd.append('weight_slab_max[]', maxInp.value);
                fd.append('weight_slab_unit[]', unitSel.value);
                fd.append('weight_slab_charge[]', chgInp.value);
            }
        });

        try {
            const res = await fetch('settings.php', { method: 'POST', body: fd });
            const data = await res.json();
            showToast(data.message || 'Weight slabs saved.', data.ok ? 'success' : 'error');
        } catch (e) {
            showToast('Failed to save weight slabs.', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = origText;
        }
    }

    async function saveDistanceSlabsAjax(btn) {
        const origText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Saving...';

        const fd = new FormData();
        fd.append('delivery_ajax_action', 'save_distance_slabs');

        document.querySelectorAll('#distanceSlabsBody tr').forEach(tr => {
            const fromSel = tr.querySelector('select[name="dist_from_state[]"]');
            const toSel = tr.querySelector('select[name="dist_to_state[]"]');
            const minInp = tr.querySelector('input[name="dist_weight_min[]"]');
            const maxInp = tr.querySelector('input[name="dist_weight_max[]"]');
            const unitSel = tr.querySelector('select[name="dist_weight_unit[]"]');
            const chgInp = tr.querySelector('input[name="dist_slab_charge[]"]');
            if (fromSel && toSel && minInp && maxInp && unitSel && chgInp) {
                fd.append('dist_from_state[]', fromSel.value);
                fd.append('dist_to_state[]', toSel.value);
                fd.append('dist_weight_min[]', minInp.value);
                fd.append('dist_weight_max[]', maxInp.value);
                fd.append('dist_weight_unit[]', unitSel.value);
                fd.append('dist_slab_charge[]', chgInp.value);
            }
        });

        try {
            const res = await fetch('settings.php', { method: 'POST', body: fd });
            const data = await res.json();
            showToast(data.message || 'Distance slabs saved.', data.ok ? 'success' : 'error');
        } catch (e) {
            showToast('Failed to save distance slabs.', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = origText;
        }
    }

    async function saveDeliveryRulesAjax(btn) {
        const origText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Saving...';

        const fd = new FormData();
        fd.append('delivery_ajax_action', 'save_delivery_rules');
        fd.append('delivery_fee', document.getElementById('globalDeliveryFee')?.value || '150');
        fd.append('free_delivery_above', document.getElementById('globalFreeDeliveryAbove')?.value || '2999');

        try {
            const res = await fetch('settings.php', { method: 'POST', body: fd });
            const data = await res.json();
            showToast(data.message || 'Rules saved.', data.ok ? 'success' : 'error');
        } catch (e) {
            showToast('Failed to save delivery rules.', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = origText;
        }
    }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>