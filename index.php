<?php
// index.php - Frontend HalimPay (Mobile-First, Kompatibel PHP 7.x / 8.x, Asia/Jakarta)
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/api.php';

$hasPdo                   = (!empty($dbReady) && ($pdo instanceof PDO));
$logoFile                 = 'logo-halimpay.png';
$apiMode                  = 'development';
$apiMargin                = 0;
$globalMarginRaw          = 0;
$globalMarginEnabled      = true;
$hasApiCreds              = false;
$tableNotice              = '';
$currentUser              = null;
$walletBalance            = 0;
$walletPoints             = 0;
$initialDbProductsGrouped = null;
$dbProductTotal           = 0;

$defaultCategoriesMeta = [
    ['id' => 'pulsa',   'name' => 'Pulsa',      'icon' => '📱', 'label' => 'Nomor HP Tujuan',          'placeholder' => '081234567890',    'helper' => 'Masukkan nomor HP aktif tanpa spasi.'],
    ['id' => 'data',    'name' => 'Paket Data', 'icon' => '🌐', 'label' => 'Nomor HP Tujuan',          'placeholder' => '081234567890',    'helper' => 'Kuota internet dikirim otomatis ke nomor tujuan.'],
    ['id' => 'pln',     'name' => 'Token PLN',  'icon' => '⚡', 'label' => 'ID Pelanggan / No. Meter', 'placeholder' => '14234567890',     'helper' => 'Masukkan 11–12 digit nomor meter / ID pelanggan PLN.'],
    ['id' => 'ewallet', 'name' => 'E-Wallet',   'icon' => '💳', 'label' => 'Nomor HP E-Wallet',        'placeholder' => '081234567890',    'helper' => 'Pastikan nomor terdaftar pada aplikasi E-Wallet.'],
    ['id' => 'game',    'name' => 'Game',       'icon' => '🎮', 'label' => 'User ID / Zone ID',        'placeholder' => '12345678 (1234)', 'helper' => 'Masukkan User ID dan Zone ID sesuai akun game.'],
    ['id' => 'pasca',   'name' => 'Tagihan',    'icon' => '🧾', 'label' => 'Nomor Pelanggan',          'placeholder' => '538712345678',    'helper' => 'Masukkan nomor pelanggan tagihan bulanan.'],
];

$defaultOperatorsMeta = [
    ['cat_key' => 'pulsa',   'code' => 'TELKOMSEL_PULSA', 'name' => 'Telkomsel',      'icon' => '🔴', 'prefixes' => ['0811','0812','0813','0821','0822','0823','0851','0852','0853']],
    ['cat_key' => 'pulsa',   'code' => 'INDOSAT_PULSA',   'name' => 'Indosat',        'icon' => '🟡', 'prefixes' => ['0814','0815','0816','0855','0856','0857','0858']],
    ['cat_key' => 'pulsa',   'code' => 'XL_PULSA',        'name' => 'XL Axiata',      'icon' => '🔵', 'prefixes' => ['0817','0818','0819','0859','0877','0878']],
    ['cat_key' => 'pulsa',   'code' => 'AXIS_PULSA',      'name' => 'AXIS',           'icon' => '🟣', 'prefixes' => ['0831','0832','0833','0838']],
    ['cat_key' => 'pulsa',   'code' => 'TRI_PULSA',       'name' => 'Tri (3)',        'icon' => '⚫', 'prefixes' => ['0895','0896','0897','0898','0899']],
    ['cat_key' => 'pulsa',   'code' => 'SMARTFREN_PULSA', 'name' => 'Smartfren',      'icon' => '🩷', 'prefixes' => ['0881','0882','0883','0884','0885','0886','0887','0888','0889']],

    ['cat_key' => 'data',    'code' => 'TELKOMSEL_DATA',  'name' => 'Telkomsel',      'icon' => '🔴', 'prefixes' => ['0811','0812','0813','0821','0822','0823','0851','0852','0853']],
    ['cat_key' => 'data',    'code' => 'INDOSAT_DATA',    'name' => 'Indosat',        'icon' => '🟡', 'prefixes' => ['0814','0815','0816','0855','0856','0857','0858']],
    ['cat_key' => 'data',    'code' => 'XL_DATA',         'name' => 'XL Axiata',      'icon' => '🔵', 'prefixes' => ['0817','0818','0819','0859','0877','0878']],
    ['cat_key' => 'data',    'code' => 'AXIS_DATA',       'name' => 'AXIS',           'icon' => '🟣', 'prefixes' => ['0831','0832','0833','0838']],
    ['cat_key' => 'data',    'code' => 'TRI_DATA',        'name' => 'Tri (3)',        'icon' => '⚫', 'prefixes' => ['0895','0896','0897','0898','0899']],
    ['cat_key' => 'data',    'code' => 'SMARTFREN_DATA',  'name' => 'Smartfren',      'icon' => '🩷', 'prefixes' => ['0881','0882','0883','0884','0885','0886','0887','0888','0889']],

    ['cat_key' => 'ewallet', 'code' => 'DANA',            'name' => 'DANA',           'icon' => '💙', 'prefixes' => []],
    ['cat_key' => 'ewallet', 'code' => 'SHOPEEPAY',       'name' => 'ShopeePay',      'icon' => '🧡', 'prefixes' => []],
    ['cat_key' => 'ewallet', 'code' => 'GOPAY',           'name' => 'GoPay',          'icon' => '💚', 'prefixes' => []],
    ['cat_key' => 'ewallet', 'code' => 'OVO',             'name' => 'OVO',            'icon' => '💜', 'prefixes' => []],
    ['cat_key' => 'ewallet', 'code' => 'LINKAJA',         'name' => 'LinkAja',        'icon' => '❤️', 'prefixes' => []],

    ['cat_key' => 'pln',     'code' => 'PLN_TOKEN',       'name' => 'Token PLN',      'icon' => '⚡', 'prefixes' => []],
    ['cat_key' => 'pln',     'code' => 'PLN_TAGIHAN',     'name' => 'Tagihan PLN',    'icon' => '🔌', 'prefixes' => []],

    ['cat_key' => 'game',    'code' => 'FREE_FIRE',       'name' => 'Free Fire',      'icon' => '🔥', 'prefixes' => []],
    ['cat_key' => 'game',    'code' => 'MOBILE_LEGENDS',  'name' => 'Mobile Legends', 'icon' => '⚔️', 'prefixes' => []],
    ['cat_key' => 'game',    'code' => 'PUBG_MOBILE',     'name' => 'PUBG Mobile',    'icon' => '🎯', 'prefixes' => []],

    ['cat_key' => 'pasca',   'code' => 'TELKOM',          'name' => 'Telkom',         'icon' => '📞', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'PLN_PASCA',       'name' => 'PLN',            'icon' => '💡', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'PULSA_PASCA',     'name' => 'Pulsa Pasca',    'icon' => '📱', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'PGN',             'name' => 'PGN',            'icon' => '🔥', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'PDAM',            'name' => 'Air PDAM',       'icon' => '💧', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'PBB',             'name' => 'PBB',            'icon' => '🏠', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'MULTIFINANCE',    'name' => 'Multifinance',   'icon' => '🧾', 'prefixes' => []],
    ['cat_key' => 'pasca',   'code' => 'BPJS_KES',        'name' => 'BPJS',           'icon' => '🏥', 'prefixes' => []],
];

$defaultAdsSlides = [
    [
        ['img' => 'promo-1.jpg', 'tag' => '24 JAM',    'title' => 'Top-Up Tanpa Henti', 'grad' => 'from-emerald-800 to-teal-950',  'href' => '?cat=pulsa'],
        ['img' => 'promo-5.jpg', 'tag' => 'MURAH',     'title' => 'Harga Bersahabat',   'grad' => 'from-sky-800 to-indigo-950',    'href' => '?cat=data'],
    ],
    [
        ['img' => 'promo-2.jpg', 'tag' => 'PLN',       'title' => 'Token Kilat Masuk',  'grad' => 'from-amber-600 to-orange-900',  'href' => '?cat=pln'],
        ['img' => 'promo-6.jpg', 'tag' => 'PASTI ADA', 'title' => 'Stok Selalu Ready',  'grad' => 'from-emerald-700 to-slate-900', 'href' => '?cat=pln'],
    ],
    [
        ['img' => 'promo-3.jpg', 'tag' => 'E-WALLET',  'title' => 'Saldo Instan 24J',   'grad' => 'from-cyan-700 to-blue-950',     'href' => '?cat=ewallet'],
        ['img' => 'promo-7.jpg', 'tag' => 'HEMAT',     'title' => 'Biaya Admin Ringan', 'grad' => 'from-violet-800 to-slate-950',  'href' => '?cat=ewallet'],
    ],
    [
        ['img' => 'promo-4.jpg', 'tag' => 'GAME',      'title' => 'Diamond & Voucher',  'grad' => 'from-rose-700 to-slate-950',    'href' => '?cat=game'],
        ['img' => 'promo-8.jpg', 'tag' => 'TAGIHAN',   'title' => 'Bayar Sekali Klik',  'grad' => 'from-slate-800 to-emerald-950', 'href' => '?cat=pasca'],
    ],
];

$defaultNewsItems = [
    ['badge' => '24 JAM', 'date' => 'Hari ini', 'title' => 'Layanan Top-Up & Token PLN Lancar', 'desc' => 'Proses otomatis nonstop. Pastikan nomor atau ID meter sudah benar sebelum bayar.'],
    ['badge' => 'PROMO',  'date' => 'Info',     'title' => 'Harga Bersaing & Poin Loyalitas',  'desc' => 'Setiap transaksi sukses berkesempatan menambah poin pada akun HalimPay Anda.'],
    ['badge' => 'TIPS',   'date' => 'Panduan',  'title' => 'Cek Riwayat & SN Secara Berkala',  'desc' => 'Token listrik dan nomor seri transaksi bisa dicek ulang di menu Aktivitas.'],
];

function hpExtractNominalNumberForSort($name, $sku)
{
    $cleanName = trim((string)$name);

    if (preg_match('/\b(\d{1,3}(?:[.,]\d{3})+)\b/u', $cleanName, $m)) {
        return (int)preg_replace('/[.,]/', '', $m[1]);
    }
    if (preg_match('/\b(\d+)\s*(rb|k)\b/iu', $cleanName . ' ' . (string)$sku, $m)) {
        return (int)$m[1] * 1000;
    }
    if (preg_match('/\b(\d{4,})\b/u', $cleanName, $m)) {
        return (int)$m[1];
    }
    if (preg_match('/\b(\d+)\b/u', $cleanName, $m)) {
        return (int)$m[1];
    }
    return PHP_INT_MAX;
}

function hpIsMasaAktifText($rawCat, $name, $desc, $sku)
{
    $hay = strtolower(trim((string)$rawCat . ' ' . (string)$name . ' ' . (string)$desc . ' ' . (string)$sku));
    return (
        strpos($hay, 'masa aktif') !== false ||
        strpos($hay, 'masaaktif') !== false ||
        strpos($hay, 'active period') !== false
    );
}

function hpSortProductsAsc(array &$items)
{
    usort($items, function (array $a, array $b) {
        $na = hpExtractNominalNumberForSort(isset($a['name']) ? $a['name'] : '', isset($a['sku']) ? $a['sku'] : '');
        $nb = hpExtractNominalNumberForSort(isset($b['name']) ? $b['name'] : '', isset($b['sku']) ? $b['sku'] : '');
        if ($na !== $nb) {
            return $na <=> $nb;
        }

        $finalA = isset($a['price']) ? (int)$a['price'] : 0;
        $finalB = isset($b['price']) ? (int)$b['price'] : 0;
        if ($finalA !== $finalB) {
            return $finalA <=> $finalB;
        }

        $cmpName = strcmp(isset($a['name']) ? (string)$a['name'] : '', isset($b['name']) ? (string)$b['name'] : '');
        if ($cmpName !== 0) {
            return $cmpName;
        }
        return strcmp(isset($a['sku']) ? (string)$a['sku'] : '', isset($b['sku']) ? (string)$b['sku'] : '');
    });
}

function hpLoadGlobalMarginState(array $cfg, &$rawMarginOut, &$enabledOut)
{
    $rawMarginOut = isset($cfg['margin']) ? (int)$cfg['margin'] : 0;
    $enabledOut   = isset($cfg['margin_enabled']) ? (bool)$cfg['margin_enabled'] : true;
    return $enabledOut ? $rawMarginOut : 0;
}

function hpLoadCustomIconsAndProducts(PDO $pdo, array &$categoriesMeta, array &$operatorsMeta, &$groupedOut, &$totalOut, array $cfg = [])
{
    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_icons'")->fetchColumn()) {
        $rows  = $pdo->query("SELECT cat_key, label_name, icon_path FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $byKey = [];
        foreach ($rows as $r) {
            $k = strtolower(trim((string)$r['cat_key']));
            if ($k !== '') {
                $byKey[$k] = $r;
            }
        }
        $existingIds = [];
        foreach ($categoriesMeta as &$cat) {
            $k = strtolower((string)$cat['id']);
            $existingIds[$k] = true;
            if (isset($byKey[$k])) {
                if (trim((string)$byKey[$k]['label_name']) !== '') {
                    $cat['name'] = (string)$byKey[$k]['label_name'];
                }
                if (trim((string)$byKey[$k]['icon_path']) !== '') {
                    $cat['icon'] = trim((string)$byKey[$k]['icon_path']);
                }
            }
        }
        unset($cat);

        foreach ($byKey as $k => $r) {
            if (isset($existingIds[$k])) {
                continue;
            }
            $labelVal    = trim((string)$r['label_name']);
            $iconVal     = trim((string)$r['icon_path']);
            $isMasaAktif = ($k === 'masaaktif');
            $categoriesMeta[] = [
                'id'          => $k,
                'name'        => $labelVal !== '' ? $labelVal : strtoupper($k),
                'icon'        => $iconVal !== '' ? $iconVal : ($isMasaAktif ? '⏳' : '📦'),
                'label'       => $isMasaAktif ? 'Nomor HP Tujuan' : 'ID / Nomor Tujuan',
                'placeholder' => $isMasaAktif ? '081234567890' : 'Masukkan nomor / ID tujuan',
                'helper'      => $isMasaAktif ? 'Masukkan nomor HP aktif untuk perpanjangan masa aktif.' : 'Pastikan nomor atau ID tujuan sesuai layanan.',
            ];
        }
    }

    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_operator_icons'")->fetchColumn()) {
        $hasCatCol = hpColumnExists($pdo, 'halimpay_operator_icons', 'cat_key');
        $sql       = $hasCatCol
            ? "SELECT cat_key, operator_code, display_name, prefixes, icon_path FROM halimpay_operator_icons ORDER BY id ASC"
            : "SELECT 'pulsa' AS cat_key, operator_code, display_name, prefixes, icon_path FROM halimpay_operator_icons ORDER BY id ASC";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        if ($hasCatCol && !empty($rows)) {
            $customList = [];
            $seenKeys   = [];
            foreach ($rows as $r) {
                $ck       = strtolower(trim((string)($r['cat_key'] ?? 'pulsa'))) ?: 'pulsa';
                $dispName = trim((string)($r['display_name'] ?? ''));
                if (strcasecmp($dispName, 'There') === 0) {
                    $dispName = 'Tri (3)';
                }
                $dedupKey = $ck . '|' . strtolower($dispName);
                if ($dispName === '' || isset($seenKeys[$dedupKey])) {
                    continue;
                }
                $seenKeys[$dedupKey] = true;

                $prefRaw = trim((string)($r['prefixes'] ?? ''));
                $parts   = $prefRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $prefRaw)))) : [];
                $iconVal = trim((string)($r['icon_path'] ?? ''));
                $customList[] = [
                    'cat_key'  => $ck,
                    'code'     => strtoupper(trim((string)($r['operator_code'] ?? ''))),
                    'name'     => $dispName,
                    'icon'     => $iconVal !== '' ? $iconVal : '💳',
                    'prefixes' => $parts,
                ];
            }
            $operatorsMeta = $customList;
        }
    }

    $catRules = hpLoadCategoryMarginRules($pdo);

    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_products'")->fetchColumn()) {
        $hasBasePriceCol   = hpColumnExists($pdo, 'halimpay_products', 'base_price');
        $hasAdminMarginCol = hpColumnExists($pdo, 'halimpay_products', 'admin_margin');
        $hasTypeCol        = hpColumnExists($pdo, 'halimpay_products', 'type');
        $hasSubCatCol      = hpColumnExists($pdo, 'halimpay_products', 'sub_category');
        $hasCutOffStartCol = hpColumnExists($pdo, 'halimpay_products', 'start_cut_off');
        $hasCutOffEndCol   = hpColumnExists($pdo, 'halimpay_products', 'end_cut_off');

        $fields = ['sku', 'cat_key', 'category_raw', 'brand', 'name', 'description', 'sell_price'];
        if ($hasBasePriceCol)   $fields[] = 'base_price';
        if ($hasAdminMarginCol) $fields[] = 'admin_margin';
        if ($hasTypeCol)        $fields[] = 'type';
        if ($hasSubCatCol)      $fields[] = 'sub_category';
        if ($hasCutOffStartCol) $fields[] = 'start_cut_off';
        if ($hasCutOffEndCol)   $fields[] = 'end_cut_off';

        $prodRows = $pdo->query("SELECT " . implode(', ', $fields) . " FROM halimpay_products WHERE status IN ('active', 'aktif', '1', '') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $totalOut = count($prodRows);
        if ($totalOut > 0) {
            $grouped = [];
            foreach ($categoriesMeta as $cat) {
                $grouped[strtolower((string)$cat['id'])] = [];
            }
            $hasMasaAktifCat = isset($grouped['masaaktif']);

            foreach ($prodRows as $p) {
                $skuVal   = (string)$p['sku'];
                $rawCat   = (string)($p['category_raw'] ?? '');
                $brandVal = (string)($p['brand'] ?? '');
                $nameVal  = (string)($p['name'] ?? '');
                $descVal  = (string)($p['description'] ?? '');
                $ck       = strtolower(trim((string)($p['cat_key'] ?? '')));

                $subLabel = '';
                if ($hasSubCatCol && trim((string)($p['sub_category'] ?? '')) !== '') {
                    $subLabel = trim((string)$p['sub_category']);
                } elseif ($hasTypeCol && trim((string)($p['type'] ?? '')) !== '') {
                    $subLabel = trim((string)$p['type']);
                }

                if ($hasMasaAktifCat && ($ck === 'masaaktif' || hpIsMasaAktifText($rawCat, $nameVal, $descVal, $skuVal))) {
                    $ck = 'masaaktif';
                } elseif ($ck === '') {
                    $ck = hpMapCategory($rawCat !== '' ? $rawCat : ($nameVal . ' ' . $skuVal));
                }

                if (!isset($grouped[$ck])) {
                    $grouped[$ck] = [];
                }

                $rawSell      = (int)($p['sell_price'] ?? 0);
                $basePrice    = $hasBasePriceCol ? (int)($p['base_price'] ?? 0) : 0;
                $customMargin = ($hasAdminMarginCol && isset($p['admin_margin']) && $p['admin_margin'] !== null && $p['admin_margin'] !== '')
                    ? (int)$p['admin_margin']
                    : null;

                $sellPrice = hpComputeFinalSellPrice($basePrice, $customMargin, $cfg, $rawSell, $ck, $catRules);
                if ($basePrice <= 0) {
                    $basePrice = $sellPrice;
                }
                $effMargin = max(0, $sellPrice - $basePrice);

                $grouped[$ck][] = [
                    'sku'           => $skuVal,
                    'cat_key'       => $ck,
                    'category'      => $rawCat !== '' ? $rawCat : $ck,
                    'brand'         => $brandVal,
                    'name'          => $nameVal,
                    'desc'          => $descVal,
                    'sub_category'  => $subLabel !== '' ? $subLabel : 'Umum',
                    'base_price'    => $basePrice,
                    'admin_margin'  => $effMargin,
                    'margin_source' => !empty($cfg['margin_enabled']) ? 'global' : (isset($catRules[$ck]) ? 'kategori' : 'produk'),
                    'sell_price'    => $sellPrice,
                    'price'         => $sellPrice,
                    'start_cut_off' => $hasCutOffStartCol ? trim((string)($p['start_cut_off'] ?? '')) : '',
                    'end_cut_off'   => $hasCutOffEndCol ? trim((string)($p['end_cut_off'] ?? '')) : '',
                ];
            }
            foreach ($grouped as &$catItems) {
                hpSortProductsAsc($catItems);
            }
            unset($catItems);
            $groupedOut = $grouped;
        }
    }
}

function hpLoadDynamicAdsAndNews(PDO $pdo, array $fallbackAds, array $fallbackNews, array &$adsOut, array &$newsOut)
{
    $adsOut  = $fallbackAds;
    $newsOut = $fallbackNews;

    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_ads'")->fetchColumn()) {
        $rows = $pdo->query("
            SELECT box_slot, tag, title, image_path, target_url, gradient
            FROM halimpay_ads
            WHERE is_active = 1
            ORDER BY box_slot ASC, sort_order ASC, id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $slots = [0 => [], 1 => [], 2 => [], 3 => []];
            foreach ($rows as $r) {
                $slot = max(0, min(3, (int)($r['box_slot'] ?? 0)));
                $slots[$slot][] = [
                    'img'   => trim((string)($r['image_path'] ?? '')),
                    'tag'   => trim((string)($r['tag'] ?? 'PROMO')),
                    'title' => trim((string)($r['title'] ?? '')),
                    'grad'  => trim((string)($r['gradient'] ?? 'from-emerald-800 to-teal-950')),
                    'href'  => trim((string)($r['target_url'] ?? '?cat=pulsa')),
                ];
            }
            for ($i = 0; $i < 4; $i++) {
                if (!empty($slots[$i])) {
                    $adsOut[$i] = $slots[$i];
                }
            }
        }
    }

    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_news'")->fetchColumn()) {
        $rows = $pdo->query("
            SELECT badge, title, content, updated_at
            FROM halimpay_news
            WHERE is_active = 1
            ORDER BY sort_order ASC, id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $mapped = [];
            foreach ($rows as $r) {
                $upd = !empty($r['updated_at']) ? date('d/m', strtotime((string)$r['updated_at'])) : 'Info';
                $mapped[] = [
                    'badge' => trim((string)($r['badge'] ?? 'INFO')),
                    'date'  => $upd,
                    'title' => trim((string)($r['title'] ?? '')),
                    'desc'  => trim((string)($r['content'] ?? '')),
                ];
            }
            $newsOut = $mapped;
        }
    }
}

$sessUid  = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole = strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? '')));
$sessName = trim((string)($_SESSION['halimpay_user_name'] ?? ''));

if ($sessUid > 0) {
    $_SESSION['halimpay_last_activity'] = time();
}

$initialAdsSlides = $defaultAdsSlides;
$initialNewsItems = $defaultNewsItems;

if ($hasPdo) {
    try {
        hpEnsureTables($pdo);
        $cfg         = hpLoadApiConfig($pdo);
        $logoFile    = $cfg['logo_url'];
        $apiMode     = $cfg['api_mode'];
        $hasApiCreds = $cfg['has_creds'];
        $apiMargin   = hpLoadGlobalMarginState($cfg, $globalMarginRaw, $globalMarginEnabled);

        hpLoadCustomIconsAndProducts($pdo, $defaultCategoriesMeta, $defaultOperatorsMeta, $initialDbProductsGrouped, $dbProductTotal, $cfg);
        hpLoadDynamicAdsAndNews($pdo, $defaultAdsSlides, $defaultNewsItems, $initialAdsSlides, $initialNewsItems);

        if ($sessUid > 0) {
            $uStmt = $pdo->prepare("SELECT id, name, identifier, role, referral_code, balance, points FROM halimpay_users WHERE id = :id LIMIT 1");
            $uStmt->execute([':id' => $sessUid]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($uRow)) {
                $dbRole = strtolower(trim((string)($uRow['role'] ?? '')));
                if ($dbRole === '' && $sessRole !== '') {
                    $uRow['role'] = $sessRole;
                }
                $currentUser   = $uRow;
                $walletBalance = (int)($uRow['balance'] ?? 0);
                $walletPoints  = (int)($uRow['points'] ?? 0);
                $_SESSION['halimpay_user_name'] = (string)$uRow['name'];
                $_SESSION['halimpay_user_role'] = !empty($uRow['role']) ? (string)$uRow['role'] : 'user';
            } elseif ($sessName !== '' || $sessRole !== '') {
                $currentUser = [
                    'id'   => $sessUid,
                    'name' => $sessName !== '' ? $sessName : 'Pengguna',
                    'role' => $sessRole !== '' ? $sessRole : 'user',
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('HalimPay index init error: ' . $e->getMessage());
        $tableNotice = 'HalimPay: Gagal menyiapkan tabel database — ' . $e->getMessage();
    }
} elseif ($sessUid > 0 && ($sessName !== '' || $sessRole !== '')) {
    $currentUser = [
        'id'   => $sessUid,
        'name' => $sessName !== '' ? $sessName : 'Pengguna',
        'role' => $sessRole !== '' ? $sessRole : 'user',
    ];
}

$isLoggedIn   = ($sessUid > 0 || is_array($currentUser));
$resolvedRole = strtolower(trim(
    is_array($currentUser) && !empty($currentUser['role']) ? (string)$currentUser['role'] : $sessRole
));
$isAdmin = ($sessUid > 0 && $resolvedRole === 'admin');
$isStaff = ($sessUid > 0 && in_array($resolvedRole, ['staff', 'staf'], true));
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>HalimPay — Portal Top-Up &amp; Tagihan Instan</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --hp-mono: 'JetBrains Mono', 'Courier New', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    }
    html, body, button, input, select, textarea, a, div, span, p, h1, h2, h3, h4, label, dl, dt, dd {
      font-family: var(--hp-mono) !important;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
    }
    body { background-color: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-family: var(--hp-mono) !important; font-variant-numeric: tabular-nums; }
    .brand-wordmark { font-family: var(--hp-mono) !important; font-weight: 800; letter-spacing: -0.03em; }

    @keyframes fadeSlideUp {
      from { opacity: 0; transform: translateY(10px); }
      to { opacity: 1; transform: translateY(0); }
    }
    @keyframes hpZoomInCenter {
      0% { opacity: 0; transform: scale(0.84); }
      100% { opacity: 1; transform: scale(1); }
    }
    @keyframes hpSoftFloat {
      0%, 100% { transform: translateY(0); }
      50% { transform: translateY(-2px); }
    }
    .modal-appear { animation: fadeSlideUp 0.22s cubic-bezier(0.22, 1, 0.36, 1) forwards; }
    .hp-zoom-appear { animation: hpZoomInCenter 0.24s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
    .hp-soft-enter {
      opacity: 0;
      animation: fadeSlideUp 0.45s cubic-bezier(0.22, 1, 0.36, 1) forwards;
      animation-delay: var(--enter-delay, 0ms);
    }
    .hp-soft-card {
      transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.28s ease, border-color 0.25s ease, background-color 0.25s ease;
    }
    .hp-soft-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 10px 24px -8px rgba(15, 23, 42, 0.10);
    }
    .hp-toa-pulse {
      animation: hpSoftFloat 2.8s ease-in-out infinite;
    }

    @keyframes hpMarqueeSingle {
      0%   { transform: translateX(0%); }
      100% { transform: translateX(-100%); }
    }
    .hp-marquee-single {
      display: inline-block;
      white-space: nowrap;
      padding-left: 100%;
      animation: hpMarqueeSingle 12s linear infinite;
    }
    .hp-marquee-wrap:hover .hp-marquee-single {
      animation-play-state: paused;
    }

    .dana-bottom-nav { box-shadow: 0 -4px 20px rgba(15, 23, 42, 0.08); }
    .dana-pay-fab { background: linear-gradient(180deg, #2596be 0%, #1078c8 100%); box-shadow: 0 6px 14px rgba(16, 120, 200, 0.35), 0 0 0 4px #ffffff; }
    .dana-pay-fab:active { transform: scale(0.95); }

    @keyframes hpPromoFade {
      0% { opacity: 0.35; transform: scale(1.02); }
      100% { opacity: 1; transform: scale(1); }
    }
    .hp-promo-slide-enter {
      animation: hpPromoFade 0.5s ease-out forwards;
    }
    @keyframes hpGlossSweep {
      0% { transform: translateX(-140%) skewX(-20deg); opacity: 0; }
      20% { opacity: 0.65; }
      55% { opacity: 0.65; }
      100% { transform: translateX(260%) skewX(-20deg); opacity: 0; }
    }
    .hp-gloss-card {
      position: relative;
      overflow: hidden;
    }
    .hp-gloss-card::after {
      content: "";
      position: absolute;
      inset: 0;
      width: 50%;
      background: linear-gradient(
        90deg,
        rgba(255, 255, 255, 0) 0%,
        rgba(255, 255, 255, 0.32) 50%,
        rgba(255, 255, 255, 0) 100%
      );
      pointer-events: none;
      animation: hpGlossSweep 4.6s ease-in-out infinite;
      animation-delay: var(--gloss-delay, 0s);
    }
    .hp-gloss-btn {
      position: relative;
      overflow: hidden;
    }
    .hp-gloss-btn::after {
      content: "";
      position: absolute;
      top: 0;
      bottom: 0;
      width: 45%;
      background: linear-gradient(
        90deg,
        rgba(255, 255, 255, 0) 0%,
        rgba(255, 255, 255, 0.25) 50%,
        rgba(255, 255, 255, 0) 100%
      );
      pointer-events: none;
      animation: hpGlossSweep 5.2s ease-in-out infinite;
    }
  </style>
</head>
<body class="min-h-screen pb-28 lg:pb-10">

  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200 transition-all duration-300">
    <div class="max-w-7xl mx-auto px-3 sm:px-6 h-16 flex items-center justify-between gap-2 sm:gap-4">
      <div class="flex items-center gap-2 sm:gap-3 min-w-0">
        <a href="index.php" class="flex items-center gap-2.5 shrink-0 transition hover:opacity-90">
          <img
            src="<?= htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8') ?>"
            alt="HalimPay"
            class="h-11 sm:h-12 w-auto max-w-[130px] sm:max-w-[160px] object-contain"
            onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';"
          />
          <span class="hidden items-center justify-center brand-wordmark text-base sm:text-lg"><span class="text-[#166534]">Halim</span><span class="text-[#e7a725]">Pay</span></span>
          <span class="brand-wordmark text-base sm:text-xl leading-none whitespace-nowrap">
            <span class="text-[#166534]">Halim</span><span class="text-[#e7a725]">Pay</span>
          </span>
        </a>

        <?php if ($isAdmin): ?>
          <a href="pengaturan_api.php" class="hidden md:inline-flex items-center gap-1 text-[11px] font-mono-num font-bold uppercase px-2.5 py-1 rounded-md bg-amber-100 hover:bg-amber-200 text-amber-900 border border-amber-300 transition whitespace-nowrap">
            PANEL ADMIN
          </a>
        <?php elseif ($isStaff): ?>
          <span class="hidden md:inline-flex items-center gap-1 text-[11px] font-mono-num font-bold uppercase px-2.5 py-1 rounded-md bg-sky-100 text-sky-900 border border-sky-300 whitespace-nowrap">
            PANEL STAF
          </span>
        <?php endif; ?>
      </div>

      <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
        <?php if ($isAdmin): ?>
          <a href="pengaturan_api.php" class="hidden lg:inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-semibold bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 transition whitespace-nowrap">
            Pengaturan API
          </a>
        <?php endif; ?>
        <a href="riwayat.php" onclick="handleAktivitasClick()" class="hidden lg:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 transition whitespace-nowrap">
          <span>Riwayat</span>
          <?php if ($isLoggedIn): ?>
            <span id="historyBadgeDesktop" class="hidden font-mono-num px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[11px]"></span>
          <?php endif; ?>
        </a>
        <a href="depositsaldo.php" class="hidden lg:inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-semibold bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 transition whitespace-nowrap">
          Top-Up Saldo
        </a>
        <a href="login-daftar.php" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-900 hover:bg-slate-800 text-white transition whitespace-nowrap max-w-[130px] sm:max-w-[180px] truncate">
          <span class="truncate"><?= is_array($currentUser) ? htmlspecialchars((string)$currentUser['name'], ENT_QUOTES, 'UTF-8') : 'Masuk / Daftar' ?></span>
        </a>
      </div>
    </div>

    <div class="bg-emerald-950 text-emerald-50 border-t border-emerald-900/60">
      <div class="max-w-7xl mx-auto px-3 sm:px-6 h-8 flex items-center gap-2.5 overflow-hidden">
        <span class="hp-toa-pulse inline-flex items-center justify-center w-5 h-5 rounded-full bg-amber-400 text-slate-950 shrink-0" aria-hidden="true" title="Pengumuman">
          <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor">
            <path d="M21.75 4.75a.75.75 0 0 0-1.08-.67L12.1 8.2H6A3.75 3.75 0 0 0 2.25 11.95v.1A3.75 3.75 0 0 0 6 15.8h.66l1.3 3.9a1.5 1.5 0 0 0 1.42 1.05h1.2a1.25 1.25 0 0 0 1.18-1.66L10.6 15.8h1.5l8.57 4.12a.75.75 0 0 0 1.08-.67V4.75ZM6 14.3A2.25 2.25 0 0 1 3.75 12.05v-.1A2.25 2.25 0 0 1 6 9.7h5.25v4.6H6Z"/>
          </svg>
        </span>
        <div class="hp-marquee-wrap flex-1 overflow-hidden">
          <span id="announcementTicker" class="hp-marquee-single text-[11px] sm:text-xs font-medium tracking-wide">
            Top-Up 24 Jam Jalan Terus • Harga dijamin bersahabat &amp; stok pasti ada.
          </span>
        </div>
      </div>
    </div>
  </header>

  <div class="max-w-7xl mx-auto px-4 sm:px-6 pt-5">
    <section class="hp-soft-enter mb-5" style="--enter-delay: 40ms;">
      <div class="hp-gloss-card hp-soft-card bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden" style="--gloss-delay: 0.4s;">
        <div class="grid grid-cols-1 sm:grid-cols-2 divide-y sm:divide-y-0 sm:divide-x divide-slate-100">
          <div class="p-4 sm:p-5 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Saldo Dompet</p>
              <p id="walletBalanceDisplay" class="font-mono-num text-xl sm:text-2xl font-extrabold text-slate-900 mt-0.5 truncate">
                Rp <?= number_format($walletBalance, 0, ',', '.') ?>
              </p>
            </div>
            <a href="depositsaldo.php" class="hp-gloss-btn text-xs font-bold px-3.5 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white transition-all duration-200 active:scale-95 shadow-sm whitespace-nowrap shrink-0">
              + Isi Saldo
            </a>
          </div>

          <div class="p-4 sm:p-5 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Poin Loyalitas</p>
              <p id="walletPointsDisplay" class="font-mono-num text-xl sm:text-2xl font-extrabold text-emerald-700 mt-0.5 truncate">
                <?= number_format($walletPoints, 0, ',', '.') ?> pts
              </p>
            </div>
            <?php if ($isAdmin): ?>
              <a href="pengaturan_api.php" class="text-[11px] font-semibold px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 transition whitespace-nowrap shrink-0">
                Mode Admin • <?= htmlspecialchars(strtoupper($apiMode), ENT_QUOTES, 'UTF-8') ?>
              </a>
            <?php elseif ($isStaff): ?>
              <span class="text-[11px] font-semibold px-2.5 py-1.5 rounded-lg bg-sky-50 text-sky-800 border border-sky-200 whitespace-nowrap shrink-0">
                Mode Staf
              </span>
            <?php elseif ($isLoggedIn): ?>
              <span title="Member Aktif" aria-label="Member Aktif" class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                  <path fill-rule="evenodd" d="M12 1.5a.75.75 0 0 1 .33.076l7.5 3.75A.75.75 0 0 1 20.25 6v5.25c0 5.14-3.368 9.216-7.962 10.678a.75.75 0 0 1-.576 0C7.118 20.466 3.75 16.39 3.75 11.25V6a.75.75 0 0 1 .42-.674l7.5-3.75A.75.75 0 0 1 12 1.5Zm3.53 8.22a.75.75 0 0 0-1.06-1.06l-3.72 3.72-1.22-1.22a.75.75 0 1 0-1.06 1.06l1.75 1.75a.75.75 0 0 0 1.06 0l4.25-4.25Z" clip-rule="evenodd"/>
                </svg>
              </span>
            <?php else: ?>
              <a href="login-daftar.php" class="text-[11px] font-bold px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 transition whitespace-nowrap shrink-0">
                Masuk
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </section>

    <div id="noticeBanner" class="<?= $tableNotice !== '' ? '' : 'hidden ' ?>mb-4 rounded-2xl bg-amber-50 border border-amber-300 text-amber-900 px-4 py-3 text-xs font-medium hp-soft-enter"><?= htmlspecialchars($tableNotice, ENT_QUOTES, 'UTF-8') ?></div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
      <main class="lg:col-span-8 space-y-5">
        <section aria-label="Promo &amp; Iklan" class="hp-soft-enter grid grid-cols-2 sm:grid-cols-4 gap-3" style="--enter-delay: 90ms;">
          <div id="promoBox0" class="hp-gloss-card hp-soft-card relative h-24 sm:h-28 rounded-2xl overflow-hidden border border-slate-200/90 shadow-sm bg-slate-900"></div>
          <div id="promoBox1" class="hp-gloss-card hp-soft-card relative h-24 sm:h-28 rounded-2xl overflow-hidden border border-slate-200/90 shadow-sm bg-slate-900"></div>
          <div id="promoBox2" class="hp-gloss-card hp-soft-card relative h-24 sm:h-28 rounded-2xl overflow-hidden border border-slate-200/90 shadow-sm bg-slate-900"></div>
          <div id="promoBox3" class="hp-gloss-card hp-soft-card relative h-24 sm:h-28 rounded-2xl overflow-hidden border border-slate-200/90 shadow-sm bg-slate-900"></div>
        </section>

        <section aria-label="Berita HalimPay" class="hp-soft-enter lg:hidden bg-white rounded-2xl border border-slate-200/90 p-3.5 shadow-sm" style="--enter-delay: 130ms;">
          <div class="flex items-center justify-between gap-2 mb-2">
            <div class="flex items-center gap-2">
              <span class="inline-block w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span>
              <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-800">Berita &amp; Info</h2>
            </div>
            <div class="flex items-center gap-1">
              <button type="button" onclick="shiftNews(-1)" aria-label="Berita sebelumnya" class="w-6 h-6 rounded-lg border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 transition">&lsaquo;</button>
              <button type="button" onclick="shiftNews(1)" aria-label="Berita berikutnya" class="w-6 h-6 rounded-lg border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 transition">&rsaquo;</button>
              <button type="button" onclick="openNewsDetailModal(newsIndex)" title="Detail berita" aria-label="Detail berita" class="w-6 h-6 rounded-lg border border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100 inline-flex items-center justify-center transition">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M17 7H9M17 7v8"/>
                </svg>
              </button>
            </div>
          </div>
          <div id="newsCardMobile" class="rounded-xl bg-slate-50 border border-slate-200/80 p-3 space-y-1 transition-all duration-300"></div>
        </section>

        <div class="hp-soft-enter bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-sm space-y-4" style="--enter-delay: 160ms;">
          <div>
            <div class="flex items-center justify-between gap-2 mb-1.5">
              <label for="targetNumber" id="inputLabel" class="text-xs font-bold uppercase tracking-wider text-slate-600">
                Nomor HP Tujuan
              </label>
              <span id="operatorBadge" class="hidden font-mono-num text-xs font-bold px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 transition-all"></span>
            </div>
            <div class="relative flex items-center">
              <input
                type="tel"
                id="targetNumber"
                placeholder="081234567890"
                oninput="handleTargetInput(this.value)"
                class="w-full font-mono-num text-base sm:text-lg font-bold text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-3 pr-20 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition-all duration-200"
              />
              <button
                type="button"
                id="clearBtn"
                onclick="clearTarget()"
                class="hidden absolute right-2.5 text-xs font-semibold text-slate-600 hover:text-rose-600 bg-white hover:bg-rose-50 border border-slate-200 px-2.5 py-1 rounded-lg transition"
              >
                Reset
              </button>
            </div>
            <p id="inputHelper" class="text-xs text-slate-500 mt-1.5">Masukkan nomor HP aktif tanpa spasi.</p>
          </div>

          <div>
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-2.5">Kategori Layanan</p>
            <div id="categoryGrid" class="grid grid-cols-3 sm:grid-cols-6 gap-2.5"></div>
          </div>

          <div id="operatorSection" class="pt-3 border-t border-slate-100">
            <div class="flex items-center justify-between mb-2.5">
              <span id="operatorSectionTitle" class="text-xs font-bold uppercase tracking-wider text-slate-500">
                Pilih Penyedia / Operator
              </span>
              <button
                type="button"
                id="resetOperatorBtn"
                onclick="selectOperator('')"
                class="hidden text-xs font-bold text-emerald-700 hover:text-emerald-800 transition"
              >
                Ganti Penyedia
              </button>
            </div>
            <div id="operatorGrid" class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2.5"></div>
          </div>

          <div class="pt-4 border-t border-slate-100">
            <div class="flex items-center justify-between mb-2.5">
              <span class="text-xs font-bold uppercase tracking-wider text-slate-500">Pusat Bantuan</span>
              <span class="text-[10px] font-mono-num font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-full">Respon Cepat</span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <a
                href="https://wa.me/6281234567890?text=Halo%20CS%20HalimPay%2C%20saya%20butuh%20bantuan%20transaksi."
                target="_blank"
                rel="noopener noreferrer"
                class="hp-soft-card flex items-center gap-3 p-3.5 rounded-xl border border-emerald-200/80 bg-emerald-50/50 hover:bg-emerald-50 hover:border-emerald-400"
              >
                <span class="w-10 h-10 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0 shadow-sm">
                  <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5Z"/>
                  </svg>
                </span>
                <div class="min-w-0">
                  <p class="text-xs font-extrabold text-slate-900">Chat WhatsApp CS</p>
                  <p class="text-[11px] text-slate-600 truncate">Bantuan kendala transaksi 24/7</p>
                </div>
              </a>

              <button
                type="button"
                onclick="openModal('helpCenterModal')"
                class="hp-soft-card text-left flex items-center gap-3 p-3.5 rounded-xl border border-sky-200/80 bg-sky-50/50 hover:bg-sky-50 hover:border-sky-400"
              >
                <span class="w-10 h-10 rounded-xl bg-sky-600 text-white flex items-center justify-center shrink-0 shadow-sm">
                  <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="9"/>
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.5 9a2.5 2.5 0 1 1 3.8 2.13c-.8.5-1.3 1.07-1.3 1.87v.5M12 17h.01"/>
                  </svg>
                </span>
                <div class="min-w-0">
                  <p class="text-xs font-extrabold text-slate-900">Panduan &amp; FAQ</p>
                  <p class="text-[11px] text-slate-600 truncate">Cara cek SN, pending &amp; saldo</p>
                </div>
              </button>
            </div>
          </div>
        </div>

        <div id="productSectionCard" class="hidden hp-soft-enter bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-5 shadow-sm space-y-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 id="productSectionTitle" class="text-sm font-extrabold text-slate-900">Daftar Nominal</h2>
              <p class="text-xs text-slate-500">Diurutkan dari nominal terkecil • Klik kotak nominal untuk memilih</p>
            </div>
            <span id="productPageInfo" class="font-mono-num text-xs font-semibold text-slate-500"></span>
          </div>

          <div id="dataSubFilterBar" class="hidden flex flex-wrap gap-1.5 pb-2 border-b border-slate-100"></div>

          <div id="productListContainer" class="grid grid-cols-2 sm:grid-cols-3 gap-2.5 sm:gap-3"></div>
          <div id="productPaginationBar" class="hidden pt-3 border-t border-slate-100 flex items-center justify-between gap-3">
            <button
              type="button"
              id="prevProductPageBtn"
              onclick="changeProductPage(-1)"
              class="px-3.5 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 disabled:pointer-events-none text-xs font-bold text-slate-700 transition"
            >
              &larr; Prev
            </button>
            <span id="productPageIndicator" class="font-mono-num text-xs font-bold text-slate-700">Halaman 1 / 1</span>
            <button
              type="button"
              id="nextProductPageBtn"
              onclick="changeProductPage(1)"
              class="px-3.5 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 disabled:pointer-events-none text-xs font-bold text-slate-700 transition"
            >
              Next &rarr;
            </button>
          </div>
        </div>
      </main>

      <aside class="hidden lg:block lg:col-span-4 sticky top-24 space-y-4">
        <section aria-label="Berita HalimPay" class="hp-soft-enter hp-soft-card bg-white rounded-2xl border border-slate-200/90 p-4 shadow-sm" style="--enter-delay: 180ms;">
          <div class="flex items-center justify-between gap-2 pb-2.5 mb-3 border-b border-slate-100">
            <div class="flex items-center gap-2">
              <span class="inline-block w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span>
              <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-900">Box Berita</h3>
            </div>
            <div class="flex items-center gap-1">
              <button type="button" onclick="shiftNews(-1)" aria-label="Berita sebelumnya" class="w-6 h-6 rounded-lg border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 transition">&lsaquo;</button>
              <button type="button" onclick="shiftNews(1)" aria-label="Berita berikutnya" class="w-6 h-6 rounded-lg border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 transition">&rsaquo;</button>
              <button type="button" onclick="openNewsDetailModal(newsIndex)" title="Detail berita" aria-label="Detail berita" class="w-6 h-6 rounded-lg border border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100 inline-flex items-center justify-center transition">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M17 7H9M17 7v8"/>
                </svg>
              </button>
            </div>
          </div>
          <div id="newsCardDesktop" class="space-y-2.5"></div>
        </section>

        <div class="hp-soft-enter hp-soft-card bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm space-y-4" style="--enter-delay: 230ms;">
          <div class="flex items-center justify-between border-b border-slate-100 pb-3">
            <h3 class="text-sm font-extrabold text-slate-900">Ringkasan Pesanan</h3>
            <span class="text-[11px] font-mono-num px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 font-semibold">
              <?= $isAdmin ? 'Admin • Instan' : ($isStaff ? 'Staf • Instan' : 'Instan') ?>
            </span>
          </div>

          <dl class="space-y-2.5 text-xs">
            <div class="flex justify-between gap-2">
              <dt class="text-slate-500">Layanan</dt>
              <dd id="desktopSummaryCategory" class="font-bold text-slate-800 text-right">Pulsa</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-slate-500">Tujuan</dt>
              <dd id="desktopSummaryTarget" class="font-mono-num font-bold text-slate-800 text-right">-</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-slate-500">Produk</dt>
              <dd id="desktopSelectedName" class="font-bold text-slate-900 text-right">Belum dipilih</dd>
            </div>
            <div class="flex justify-between items-baseline pt-3 border-t border-dashed border-slate-200">
              <dt class="text-xs font-bold text-slate-700">Total Pembayaran</dt>
              <dd id="desktopSelectedPrice" class="font-mono-num text-xl font-extrabold text-emerald-700">Rp 0</dd>
            </div>
          </dl>

          <button
            type="button"
            id="desktopPayBtn"
            onclick="openConfirmModal()"
            disabled
            class="hp-gloss-btn w-full py-3 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-200 disabled:text-slate-400 disabled:cursor-not-allowed text-white font-bold text-sm transition-all duration-200 active:scale-[0.99] shadow-sm"
          >
            Lanjutkan Pembayaran
          </button>
        </div>
      </aside>
    </div>
  </div>

  <div id="checkoutBar" class="lg:hidden fixed bottom-[72px] left-0 right-0 z-30 bg-white/95 backdrop-blur border-t border-slate-200 px-4 py-2.5 shadow-lg transform translate-y-full opacity-0 pointer-events-none transition-all duration-300 ease-out">
    <div class="max-w-3xl mx-auto flex items-center justify-between gap-3">
      <div class="min-w-0">
        <p id="selectedProductName" class="text-xs font-bold text-slate-800 truncate">Belum dipilih</p>
        <p id="selectedProductPrice" class="font-mono-num text-sm font-extrabold text-emerald-700">Rp 0</p>
      </div>
      <button type="button" onclick="openConfirmModal()" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs shrink-0 transition active:scale-95">
        Bayar Sekarang
      </button>
    </div>
  </div>

  <nav aria-label="Navigasi Utama" class="lg:hidden fixed bottom-0 left-0 right-0 z-40 bg-white border-t border-slate-200/90 dana-bottom-nav">
    <div class="max-w-md mx-auto grid grid-cols-5 items-end px-1 pt-1.5 pb-2 text-[11px] font-semibold">
      <a href="index.php" aria-current="page" class="flex flex-col items-center justify-center py-0.5 text-[#1078c8] transition">
        <svg class="w-5 h-5 mb-0.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path d="M12 3.172 3 10.672V20a1 1 0 0 0 1 1h5.5a1 1 0 0 0 1-1v-5h3v5a1 1 0 0 0 1 1H20a1 1 0 0 0 1-1v-9.328l-9-7.5Z"/>
        </svg>
        <span class="leading-tight font-bold">Beranda</span>
      </a>
      <a href="riwayat.php" onclick="handleAktivitasClick()" class="relative flex flex-col items-center justify-center py-0.5 text-slate-500 hover:text-slate-800 transition">
        <?php if ($isLoggedIn): ?>
          <span id="historyBadge" class="hidden font-mono-num text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-amber-400 text-slate-900 leading-tight mb-0.5"></span>
        <?php endif; ?>
        <svg class="w-5 h-5 mb-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M8 4h8a2 2 0 0 1 2 2v14l-3-2-3 2-3-2-3 2V6a2 2 0 0 1 2-2Z"/>
          <path stroke-linecap="round" stroke-linejoin="round" d="M9.5 8.5h5M9.5 12.5h3.5"/>
        </svg>
        <span class="leading-tight">Aktivitas</span>
      </a>
      <button type="button" onclick="handleBottomPayAction()" aria-label="Bayar / PAY" class="flex flex-col items-center justify-center -mt-5 group focus:outline-none">
        <span class="dana-pay-fab hp-gloss-btn w-14 h-14 rounded-full flex flex-col items-center justify-center text-white transition-transform duration-150">
          <svg class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3"/>
            <rect x="7.5" y="7.5" width="3.5" height="3.5" rx="0.6" fill="currentColor" stroke="none"/>
            <rect x="13" y="7.5" width="3.5" height="3.5" rx="0.6" fill="currentColor" stroke="none"/>
            <rect x="7.5" y="13" width="3.5" height="3.5" rx="0.6" fill="currentColor" stroke="none"/>
            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 13.5h3v3h-3z"/>
          </svg>
          <span class="text-[10px] font-extrabold tracking-wide leading-none mt-0.5">PAY</span>
        </span>
      </button>
      <a href="depositsaldo.php" class="flex flex-col items-center justify-center py-0.5 text-slate-500 hover:text-slate-800 transition">
        <svg class="w-5 h-5 mb-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 7.5A2.5 2.5 0 0 1 6.5 5h11A2.5 2.5 0 0 1 20 7.5V9H5.5A1.5 1.5 0 0 0 4 10.5v-3Z"/>
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 10.5A1.5 1.5 0 0 1 5.5 9H19a2 2 0 0 1 2 2v6.5a2 2 0 0 1-2 2H6.5A2.5 2.5 0 0 1 4 17v-6.5Z"/>
          <circle cx="16.5" cy="14.25" r="1.15" fill="currentColor" stroke="none"/>
        </svg>
        <span class="leading-tight">Dompet</span>
      </a>
      <a href="login-daftar.php" class="flex flex-col items-center justify-center py-0.5 text-slate-500 hover:text-slate-800 transition">
        <svg class="w-5 h-5 mb-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
          <circle cx="12" cy="8.5" r="3.5"/>
          <path stroke-linecap="round" stroke-linejoin="round" d="M5.5 19.5a6.5 6.5 0 0 1 13 0"/>
        </svg>
        <span class="leading-tight truncate max-w-[64px]">Saya</span>
      </a>
    </div>
  </nav>

  <!-- Modal Pusat Bantuan / FAQ -->
  <div id="helpCenterModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4" onclick="if(event.target === this) closeModal('helpCenterModal')">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-xl modal-appear max-h-[85vh] flex flex-col">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-3">
        <div>
          <h3 class="text-sm font-extrabold text-slate-900">Pusat Bantuan HalimPay</h3>
          <p class="text-[11px] text-slate-500">Panduan singkat &amp; solusi cepat</p>
        </div>
        <button type="button" onclick="closeModal('helpCenterModal')" aria-label="Tutup" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <div class="overflow-y-auto space-y-2.5 pr-1 flex-1 text-xs">
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3">
          <p class="font-extrabold text-slate-900 mb-1">1. Transaksi Pending?</p>
          <p class="text-slate-600 leading-relaxed">Sistem akan mengecek status secara otomatis. Anda juga bisa menekan tombol <b>Cek Status Sekarang</b> pada struk atau membuka menu <b>Riwayat</b>.</p>
        </div>
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3">
          <p class="font-extrabold text-slate-900 mb-1">2. Token PLN / SN Hilang?</p>
          <p class="text-slate-600 leading-relaxed">Semua nomor seri (SN) dan token listrik tersimpan aman di halaman <b>Aktivitas / Riwayat</b> akun Anda.</p>
        </div>
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3">
          <p class="font-extrabold text-slate-900 mb-1">3. Butuh Bantuan Admin / CS?</p>
          <p class="text-slate-600 leading-relaxed">Sertakan <b>TRX ID</b> dan nomor tujuan saat menghubungi WhatsApp CS agar kendala lebih cepat ditangani.</p>
        </div>
      </div>
      <div class="mt-4 pt-3 border-t border-slate-100 flex gap-2">
        <button type="button" onclick="closeModal('helpCenterModal')" class="w-1/2 py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs transition">Tutup</button>
        <a href="https://wa.me/6281234567890?text=Halo%20CS%20HalimPay%2C%20saya%20butuh%20bantuan." target="_blank" rel="noopener noreferrer" class="w-1/2 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs text-center transition">Hubungi CS</a>
      </div>
    </div>
  </div>

  <!-- Modal Detail Deskripsi Produk -->
  <div id="productDetailModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4" onclick="if(event.target === this) closeModal('productDetailModal')">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-xl modal-appear max-h-[85vh] flex flex-col">
      <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3 mb-3">
        <div class="min-w-0">
          <h3 id="prodDetailName" class="text-sm font-extrabold text-slate-900 leading-snug">-</h3>
          <p id="prodDetailSku" class="font-mono-num text-[11px] text-slate-500 mt-0.5">-</p>
        </div>
        <button type="button" onclick="closeModal('productDetailModal')" aria-label="Tutup" class="text-slate-400 hover:text-slate-700 text-xl leading-none shrink-0">&times;</button>
      </div>

      <div class="overflow-y-auto space-y-3 pr-1 flex-1">
        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5">
          <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">Deskripsi Lengkap</p>
          <p id="prodDetailDesc" class="text-xs text-slate-700 whitespace-pre-line leading-relaxed break-words">-</p>
        </div>
        <div class="flex items-center justify-between px-1">
          <span class="text-xs font-bold text-slate-600">Harga</span>
          <span id="prodDetailPrice" class="font-mono-num text-base font-extrabold text-emerald-700">Rp 0</span>
        </div>
      </div>

      <div class="mt-4 pt-3 border-t border-slate-100 flex gap-2">
        <button type="button" onclick="closeModal('productDetailModal')" class="w-1/2 py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs transition">Tutup</button>
        <button type="button" id="prodDetailSelectBtn" class="w-1/2 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition">Pilih Produk</button>
      </div>
    </div>
  </div>

  <!-- Modal Info Cut Off Produk -->
  <div id="cutOffModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4" onclick="if(event.target === this) closeModal('cutOffModal')">
    <div class="bg-white border border-amber-300 w-full max-w-sm rounded-2xl p-5 shadow-2xl hp-zoom-appear text-center space-y-3.5">
      <div class="w-12 h-12 rounded-full bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto">
        ⏳
      </div>
      <div class="space-y-1">
        <h3 class="text-sm font-extrabold text-slate-900">Produk Sedang Cut Off</h3>
        <p id="cutOffModalProduct" class="text-xs font-bold text-slate-700">-</p>
      </div>
      <div class="rounded-xl bg-amber-50 border border-amber-200 px-3.5 py-2.5 text-xs text-amber-950 space-y-1">
        <p class="text-[11px] font-bold uppercase tracking-wider text-amber-700">Jadwal Pemeliharaan</p>
        <p id="cutOffModalTime" class="font-mono-num text-sm font-extrabold text-amber-900">--:-- – --:-- WIB</p>
      </div>
      <p class="text-[11px] text-slate-600 leading-relaxed">
        Mohon maaf, transaksi untuk produk ini sementara ditutup di HalimPay selama jadwal cut off. Silakan coba kembali setelah jam tersebut selesai.
      </p>
      <button
        type="button"
        onclick="closeModal('cutOffModal')"
        class="w-full py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold text-xs transition active:scale-95"
      >
        Mengerti
      </button>
    </div>
  </div>

  <!-- Modal Detail Berita -->
  <div id="newsDetailModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-lg rounded-2xl p-5 shadow-xl modal-appear max-h-[85vh] flex flex-col">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-3">
        <div>
          <h3 class="text-sm font-extrabold text-slate-900">Detail Berita HalimPay</h3>
          <p id="newsModalMeta" class="text-[11px] text-slate-500 font-mono-num">Menampilkan 5 teratas di beranda</p>
        </div>
        <button type="button" onclick="closeModal('newsDetailModal')" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <div class="flex gap-1.5 mb-3">
        <button type="button" id="newsTabSingle" onclick="switchNewsModalTab('single')" class="px-3 py-1.5 rounded-lg text-xs font-bold bg-emerald-700 text-white transition">Berita Aktif</button>
        <button type="button" id="newsTabAll" onclick="switchNewsModalTab('all')" class="px-3 py-1.5 rounded-lg text-xs font-bold bg-slate-100 text-slate-700 hover:bg-slate-200 transition">Semua Berita</button>
      </div>
      <div id="newsDetailList" class="overflow-y-auto space-y-2.5 pr-1"></div>
    </div>
  </div>

  <!-- Modal Belum Login -->
  <div id="loginRequiredModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-sm rounded-2xl p-5 shadow-xl modal-appear text-center">
      <div class="w-12 h-12 rounded-full bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-3">!</div>
      <h3 class="text-base font-extrabold text-slate-900 mb-1">Akses Dibatasi</h3>
      <p class="text-sm font-medium text-slate-700 mb-5">Mohon maaf anda belum masuk ke akun HalimPay</p>
      <div class="flex gap-2.5">
        <button type="button" onclick="closeModal('loginRequiredModal')" class="w-1/3 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold text-xs hover:bg-slate-50 transition">Tutup</button>
        <a href="login-daftar.php" class="w-2/3 py-2.5 rounded-xl bg-[#1078c8] hover:bg-[#0d65a8] text-white font-bold text-xs text-center transition">Masuk Sekarang</a>
      </div>
    </div>
  </div>

  <!-- Modal Konfirmasi Transaksi -->
  <div id="confirmModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-xl modal-appear">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
        <h3 class="text-base font-extrabold text-slate-900">Konfirmasi Transaksi</h3>
        <button type="button" onclick="closeModal('confirmModal')" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <div class="bg-slate-50 border border-slate-200/80 rounded-xl p-4 space-y-2.5 text-xs mb-4">
        <div class="flex justify-between gap-2"><span class="text-slate-500">Kategori</span><span id="modalCategory" class="font-bold text-slate-800">-</span></div>
        <div class="flex justify-between gap-2"><span class="text-slate-500">Produk</span><span id="modalProduct" class="font-bold text-slate-900 text-right">-</span></div>
        <div class="flex justify-between gap-2"><span class="text-slate-500">Nomor / ID Tujuan</span><span id="modalTarget" class="font-mono-num font-bold text-emerald-700">-</span></div>
        <div class="flex justify-between items-baseline pt-2.5 border-t border-dashed border-slate-300">
          <span class="text-xs font-bold text-slate-700">Total Bayar</span>
          <span id="modalPrice" class="font-mono-num text-base font-extrabold text-emerald-700">Rp 0</span>
        </div>
      </div>

      <div class="mb-4">
        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-2">Pilih Metode Pembayaran</p>
        <div class="grid grid-cols-2 gap-2.5">
          <button
            type="button"
            id="payMethodSaldoBtn"
            onclick="selectPaymentMethod('SALDO')"
            class="p-3 rounded-xl border text-left transition border-emerald-600 bg-emerald-50 ring-1 ring-emerald-600/30"
          >
            <p class="text-xs font-extrabold text-emerald-900">Saldo Dompet</p>
            <p id="modalSaldoHint" class="font-mono-num text-[10px] text-emerald-700 mt-0.5 truncate">Rp 0</p>
          </button>

          <button
            type="button"
            id="payMethodQrisBtn"
            onclick="selectPaymentMethod('QRIS')"
            class="p-3 rounded-xl border text-left transition border-slate-200 bg-white hover:border-emerald-400"
          >
            <p class="text-xs font-extrabold text-slate-800">QRIS Instan</p>
            <p class="text-[10px] text-slate-500 mt-0.5 truncate">Scan &amp; Bayar</p>
          </button>
        </div>
      </div>

      <div class="flex gap-2.5">
        <button type="button" onclick="closeModal('confirmModal')" class="w-1/3 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold text-xs hover:bg-slate-50 transition">Batal</button>
        <button type="button" id="paySubmitBtn" onclick="processOrder()" class="w-2/3 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition">Proses Pembayaran</button>
      </div>
    </div>
  </div>

  <!-- Modal Struk Transaksi -->
  <div id="receiptModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-xl modal-appear">
      <div class="text-center mb-4">
        <div id="rcpIcon" class="w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-2">✓</div>
        <h3 id="rcpTitle" class="text-base font-extrabold text-slate-900">Transaksi Sukses</h3>
        <p class="text-xs text-slate-500">Bukti transaksi HalimPay</p>
      </div>
      <div class="bg-slate-50 border border-dashed border-slate-300 rounded-xl p-3.5 font-mono-num text-xs space-y-1.5 text-slate-700">
        <div class="flex justify-between"><span class="text-slate-400">TRX ID</span><span id="rcpTrxId" class="font-bold text-slate-900">-</span></div>
        <div class="flex justify-between"><span class="text-slate-400">WAKTU</span><span id="rcpDate">-</span></div>
        <div class="flex justify-between"><span class="text-slate-400">TUJUAN</span><span id="rcpTarget" class="font-bold text-emerald-700">-</span></div>
        <div class="flex justify-between"><span class="text-slate-400">PRODUK</span><span id="rcpProduct" class="text-right font-semibold">-</span></div>
        <div class="flex justify-between"><span class="text-slate-400">STATUS</span><span id="rcpStatus" class="font-bold text-emerald-700">SUKSES</span></div>
        <div class="flex justify-between"><span class="text-slate-400">SN/TOKEN</span><span id="rcpSn" class="font-bold text-slate-900 text-right break-all">-</span></div>
        <div class="flex justify-between pt-2 mt-1 border-t border-dashed border-slate-300 text-sm font-extrabold text-emerald-700">
          <span>TOTAL</span><span id="rcpPrice">Rp 0</span>
        </div>
      </div>
      <div id="rcpErrorBox" class="hidden mt-3 rounded-xl bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs font-medium text-rose-800 leading-relaxed text-center"></div>
      <button
        type="button"
        id="rcpCheckBtn"
        onclick="manualCheckReceiptStatus()"
        class="hidden mt-3 w-full py-2 rounded-xl bg-amber-100 hover:bg-amber-200 text-amber-900 border border-amber-300 font-bold text-xs transition"
      >
        Cek Status Sekarang
      </button>
      <div class="mt-4 flex gap-2">
        <a href="riwayat.php" onclick="handleAktivitasClick()" class="w-1/2 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs text-center transition">Lihat Riwayat</a>
        <button type="button" onclick="closeModal('receiptModal')" class="w-1/2 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs transition">Tutup</button>
      </div>
    </div>
  </div>

  <script>
    const IS_LOGGED_IN        = <?= $isLoggedIn ? 'true' : 'false' ?>;
    const USER_ID             = <?= (int)$sessUid ?>;
    const LEGACY_STORAGE_KEY  = 'halimpay_tx_history_v1';
    const STORAGE_KEY         = (IS_LOGGED_IN && USER_ID > 0) ? `halimpay_tx_history_u${USER_ID}` : null;
    const SEEN_KEY            = (IS_LOGGED_IN && USER_ID > 0) ? `halimpay_tx_seen_count_u${USER_ID}` : null;
    const DB_PRODUCT_TOTAL    = <?= (int)$dbProductTotal ?>;
    const INITIAL_DB_PRODUCTS = <?= json_encode($initialDbProductsGrouped, JSON_UNESCAPED_UNICODE) ?>;

    const categories       = <?= json_encode($defaultCategoriesMeta, JSON_UNESCAPED_UNICODE) ?>;
    const operators        = <?= json_encode($defaultOperatorsMeta, JSON_UNESCAPED_UNICODE) ?>;
    const PROMO_BOX_SLIDES = <?= json_encode($initialAdsSlides, JSON_UNESCAPED_UNICODE) ?>;
    const HALIMPAY_NEWS    = <?= json_encode($initialNewsItems, JSON_UNESCAPED_UNICODE) ?>;

    const ANNOUNCEMENT_MESSAGES = [
      'Top-Up 24 Jam Jalan Terus • Harga dijamin bersahabat & stok pasti ada.',
      'Token PLN, Pulsa, Kuota & E-Wallet diproses otomatis hanya dalam hitungan detik.',
      'Pastikan nomor HP atau ID pelanggan sudah benar sebelum menekan tombol bayar.',
      'Kumpulkan Poin Loyalitas dari setiap transaksi sukses di akun HalimPay Anda.',
      'Butuh bantuan transaksi? Gunakan box Pusat Bantuan di bawah penyedia layanan.',
      'Status transaksi pending akan diperbarui otomatis oleh sistem kami.',
      'Simpan TRX ID untuk mempermudah pengecekan ulang atau klaim bantuan CS.',
      'Semua SN dan token listrik tersimpan aman di menu Aktivitas / Riwayat.',
      'Top-up saldo dompet kapan saja agar transaksi harian makin cepat dan praktis.',
      'Terima kasih sudah bertransaksi di HalimPay — cepat, aman, dan terpercaya!'
    ];

    let announcementQueue   = [];
    let lastAnnouncementMsg = '';

    function refillAnnouncementQueue() {
      const pool = [...ANNOUNCEMENT_MESSAGES];
      for (let i = pool.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [pool[i], pool[j]] = [pool[j], pool[i]];
      }
      if (pool.length > 1 && pool[0] === lastAnnouncementMsg) {
        [pool[0], pool[1]] = [pool[1], pool[0]];
      }
      announcementQueue = pool;
    }

    function showNextAnnouncement() {
      const el = document.getElementById('announcementTicker');
      if (!el || ANNOUNCEMENT_MESSAGES.length === 0) return;
      if (announcementQueue.length === 0) {
        refillAnnouncementQueue();
      }
      const nextMsg = announcementQueue.shift();
      lastAnnouncementMsg = nextMsg;
      el.textContent = nextMsg;
    }

    function startAnnouncementRotation() {
      const el = document.getElementById('announcementTicker');
      if (!el || ANNOUNCEMENT_MESSAGES.length === 0) return;
      showNextAnnouncement();
      el.addEventListener('animationiteration', () => {
        showNextAnnouncement();
      });
    }

    const NEWS_VISIBLE_LIMIT = 5;
    let newsModalTab         = 'single';
    let newsModalFocusIdx    = 0;

    const fallbackProducts = {
      pulsa:   [{ sku: 'PULSA5',  name: 'Pulsa 5.000',      desc: 'Layanan otomatis', sub_category: 'Umum', base_price: 5000,  price: 5000,  start_cut_off: '', end_cut_off: '' }],
      data:    [{ sku: 'DATA3GB', name: 'Kuota 3 GB',       desc: 'Layanan otomatis', sub_category: 'Umum', base_price: 14500, price: 14500, start_cut_off: '', end_cut_off: '' }],
      pln:     [{ sku: 'PLN20',   name: 'Token PLN 20.000', desc: 'Layanan otomatis', sub_category: 'Umum', base_price: 20000, price: 20000, start_cut_off: '', end_cut_off: '' }],
      ewallet: [
        { sku: 'DANA20',   name: 'DANA 20.000',      desc: 'Top-Up saldo DANA',      sub_category: 'Umum', base_price: 20755, price: 20755, start_cut_off: '', end_cut_off: '' },
        { sku: 'DANA50',   name: 'DANA 50.000',      desc: 'Top-Up saldo DANA',      sub_category: 'Umum', base_price: 50650, price: 50650, start_cut_off: '', end_cut_off: '' },
        { sku: 'GOPAY50',  name: 'GoPay 50.000',     desc: 'Top-Up saldo GoPay',     sub_category: 'Umum', base_price: 52325, price: 52325, start_cut_off: '', end_cut_off: '' },
        { sku: 'OVO50',    name: 'OVO 50.000',       desc: 'Top-Up saldo OVO',       sub_category: 'Umum', base_price: 51925, price: 51925, start_cut_off: '', end_cut_off: '' },
        { sku: 'SHOPEE50', name: 'ShopeePay 50.000', desc: 'Top-Up saldo ShopeePay', sub_category: 'Umum', base_price: 51000, price: 51000, start_cut_off: '', end_cut_off: '' }
      ],
      game:    [{ sku: 'DM86',    name: '86 Diamonds',      desc: 'Layanan otomatis', sub_category: 'Umum', base_price: 20500, price: 20500, start_cut_off: '', end_cut_off: '' }],
      pasca:   [
        { sku: 'PASCA_TELKOM', name: 'Tagihan Telkom / IndiHome',  desc: 'Pembayaran tagihan bulanan', sub_category: 'Umum', base_price: 0, price: 0, start_cut_off: '', end_cut_off: '' },
        { sku: 'PASCA_PLN',    name: 'Tagihan Listrik Pascabayar', desc: 'Pembayaran tagihan bulanan', sub_category: 'Umum', base_price: 0, price: 0, start_cut_off: '', end_cut_off: '' },
        { sku: 'PASCA_PDAM',   name: 'Tagihan Air PDAM',           desc: 'Pembayaran tagihan bulanan', sub_category: 'Umum', base_price: 0, price: 0, start_cut_off: '', end_cut_off: '' },
        { sku: 'PASCA_BPJS',   name: 'Tagihan BPJS Kesehatan',     desc: 'Pembayaran tagihan bulanan', sub_category: 'Umum', base_price: 0, price: 0, start_cut_off: '', end_cut_off: '' }
      ]
    };

    const PRODUCTS_PER_PAGE = 8;

    let currentUserBalance      = <?= (int)$walletBalance ?>;
    let activeMargin            = Number(<?= (int)$apiMargin ?>);
    let productsByCat           = JSON.parse(JSON.stringify(fallbackProducts));
    let activeCategory          = <?= json_encode(!empty($defaultCategoriesMeta) ? (string)$defaultCategoriesMeta[0]['id'] : 'pulsa', JSON_UNESCAPED_UNICODE) ?>;
    let selectedProduct         = null;
    let detectedOperator        = '';
    let currentFilteredProducts = [];
    let currentProductPage      = 1;
    let selectedDataSubFilter   = 'SEMUA';
    let promoTick               = 0;
    let newsIndex               = 0;
    let __activePollTrx         = null;
    let selectedPaymentMethod   = 'SALDO';
    let __bgQrisTimer           = null;
    let __bgQrisRunning         = false;

    try { localStorage.removeItem(LEGACY_STORAGE_KEY); } catch (e) {}

    let transactions = loadSavedTransactions();

    const formatRupiah = (num) => 'Rp ' + Number(num || 0).toLocaleString('id-ID');

    function escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function getGridItemClass(active) {
      return `hp-soft-card flex flex-col items-center justify-center gap-1.5 px-2 py-3 rounded-xl border text-center min-w-0 ${
        active
          ? 'bg-emerald-50/90 text-emerald-800 border-emerald-600 ring-1 ring-emerald-600/30 shadow-xs'
          : 'bg-white text-slate-700 border-slate-200 hover:border-emerald-300 hover:bg-slate-50'
      }`;
    }

    function formatCutOffTime(t) {
      const m = String(t || '').trim().match(/^(\d{1,2}):(\d{1,2})/);
      if (!m) return String(t || '').trim();
      return `${String(m[1]).padStart(2, '0')}:${String(m[2]).padStart(2, '0')}`;
    }

    function isProductInCutOff(prod) {
      const start = String(prod?.start_cut_off || '').trim();
      const end   = String(prod?.end_cut_off || '').trim();
      if (!start || !end) return false;
      const sm = start.match(/^(\d{1,2}):(\d{1,2})/);
      const em = end.match(/^(\d{1,2}):(\d{1,2})/);
      if (!sm || !em) return false;

      const sMin = Number(sm[1]) * 60 + Number(sm[2]);
      const eMin = Number(em[1]) * 60 + Number(em[2]);
      if (sMin === eMin) return false;

      const now    = new Date();
      const wib    = new Date(now.getTime() + (now.getTimezoneOffset() * 60000) + (7 * 3600000));
      const nowMin = wib.getHours() * 60 + wib.getMinutes();

      return sMin < eMin
        ? (nowMin >= sMin && nowMin <= eMin)
        : (nowMin >= sMin || nowMin <= eMin);
    }

    function openCutOffModal(prod) {
      const prodEl = document.getElementById('cutOffModalProduct');
      const timeEl = document.getElementById('cutOffModalTime');
      const start  = formatCutOffTime(prod?.start_cut_off || '');
      const end    = formatCutOffTime(prod?.end_cut_off || '');
      if (prodEl) prodEl.textContent = prod?.name || 'Produk';
      if (timeEl) timeEl.textContent = `${start || '--:--'} – ${end || '--:--'} WIB`;
      openModal('cutOffModal');
    }

    function selectPaymentMethod(method) {
      selectedPaymentMethod = (method === 'QRIS') ? 'QRIS' : 'SALDO';
      const saldoBtn  = document.getElementById('payMethodSaldoBtn');
      const qrisBtn   = document.getElementById('payMethodQrisBtn');
      const submitBtn = document.getElementById('paySubmitBtn');

      const activeClass   = 'p-3 rounded-xl border text-left transition border-emerald-600 bg-emerald-50 ring-1 ring-emerald-600/30';
      const inactiveClass = 'p-3 rounded-xl border text-left transition border-slate-200 bg-white hover:border-emerald-400';

      if (saldoBtn) {
        saldoBtn.className = selectedPaymentMethod === 'SALDO' ? activeClass : inactiveClass;
        const title = saldoBtn.querySelector('p:first-child');
        if (title) title.className = selectedPaymentMethod === 'SALDO' ? 'text-xs font-extrabold text-emerald-900' : 'text-xs font-extrabold text-slate-800';
      }
      if (qrisBtn) {
        qrisBtn.className = selectedPaymentMethod === 'QRIS' ? activeClass : inactiveClass;
        const title = qrisBtn.querySelector('p:first-child');
        if (title) title.className = selectedPaymentMethod === 'QRIS' ? 'text-xs font-extrabold text-emerald-900' : 'text-xs font-extrabold text-slate-800';
      }
      if (submitBtn && !submitBtn.disabled) {
        submitBtn.textContent = selectedPaymentMethod === 'QRIS' ? 'Bayar via QRIS' : 'Proses Pembayaran';
      }
    }

    function renderPromoBoxes() {
      PROMO_BOX_SLIDES.forEach((slides, boxIdx) => {
        const el = document.getElementById(`promoBox${boxIdx}`);
        if (!el || !Array.isArray(slides) || slides.length === 0) return;
        el.style.setProperty('--gloss-delay', `${boxIdx * 0.75}s`);
        const slide = slides[(promoTick + boxIdx) % slides.length];
        el.innerHTML = `
          <a href="${escapeHtml(slide.href || '#')}" class="block w-full h-full relative bg-gradient-to-br ${escapeHtml(slide.grad || 'from-slate-800 to-slate-950')} hp-promo-slide-enter">
            <img
              src="${escapeHtml(slide.img)}"
              alt="${escapeHtml(slide.title)}"
              class="w-full h-full object-cover opacity-85"
              onerror="this.style.display='none'"
            />
            <div class="absolute inset-0 bg-gradient-to-t from-slate-950/85 via-slate-950/25 to-transparent p-2.5 flex flex-col justify-between">
              <span class="self-start text-[9px] font-mono-num font-bold uppercase px-1.5 py-0.5 rounded bg-amber-400 text-slate-950">${escapeHtml(slide.tag)}</span>
              <span class="text-[11px] sm:text-xs font-extrabold text-white leading-tight drop-shadow">${escapeHtml(slide.title)}</span>
            </div>
          </a>
        `;
      });
    }

    function startPromoRotation() {
      renderPromoBoxes();
      setInterval(() => {
        promoTick = (promoTick + 1) % 1000;
        renderPromoBoxes();
      }, 3600);
    }

    function getVisibleNews() {
      return Array.isArray(HALIMPAY_NEWS) ? HALIMPAY_NEWS.slice(0, NEWS_VISIBLE_LIMIT) : [];
    }

    function renderNewsModalContent() {
      const listEl    = document.getElementById('newsDetailList');
      const metaEl    = document.getElementById('newsModalMeta');
      const tabSingle = document.getElementById('newsTabSingle');
      const tabAll    = document.getElementById('newsTabAll');
      if (!listEl || !Array.isArray(HALIMPAY_NEWS) || HALIMPAY_NEWS.length === 0) return;

      const isAll = newsModalTab === 'all';
      if (tabSingle && tabAll) {
        tabSingle.className = `px-3 py-1.5 rounded-lg text-xs font-bold transition ${!isAll ? 'bg-emerald-700 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'}`;
        tabAll.className    = `px-3 py-1.5 rounded-lg text-xs font-bold transition ${isAll ? 'bg-emerald-700 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'}`;
      }

      const items = isAll ? HALIMPAY_NEWS : [HALIMPAY_NEWS[Math.min(newsModalFocusIdx, HALIMPAY_NEWS.length - 1)]];
      if (metaEl) {
        metaEl.textContent = isAll
          ? `Total ${HALIMPAY_NEWS.length} berita (beranda tampil ${Math.min(NEWS_VISIBLE_LIMIT, HALIMPAY_NEWS.length)})`
          : `Berita #${Math.min(newsModalFocusIdx, HALIMPAY_NEWS.length - 1) + 1} dari ${HALIMPAY_NEWS.length}`;
      }

      listEl.innerHTML = items.map((n, idx) => {
        const isExtra = isAll && idx >= NEWS_VISIBLE_LIMIT;
        return `
          <article class="rounded-xl p-3.5 border ${isExtra ? 'bg-amber-50/40 border-amber-200/80' : 'bg-slate-50 border-slate-200'}">
            <div class="flex items-center justify-between gap-2 text-[10px] font-mono-num mb-1.5">
              <div class="flex items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-emerald-700 text-white font-bold">${escapeHtml(n.badge || 'INFO')}</span>
                ${isExtra ? '<span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 font-bold">LANJUTAN</span>' : ''}
              </div>
              <span class="text-slate-500">${escapeHtml(n.date || '')}</span>
            </div>
            <h4 class="text-xs font-extrabold text-slate-900">${escapeHtml(n.title || '')}</h4>
            <p class="text-xs text-slate-600 mt-1.5 whitespace-pre-line leading-relaxed">${escapeHtml(n.desc || '')}</p>
          </article>
        `;
      }).join('');
    }

    function switchNewsModalTab(tab) {
      newsModalTab = tab === 'all' ? 'all' : 'single';
      renderNewsModalContent();
    }

    function openNewsDetailModal(activeIdx = 0) {
      newsModalFocusIdx = Math.max(0, Number(activeIdx || 0));
      newsModalTab      = 'single';
      renderNewsModalContent();
      openModal('newsDetailModal');
    }

    function renderNewsCards() {
      const visibleNews = getVisibleNews();
      if (visibleNews.length === 0) return;
      newsIndex  = newsIndex % visibleNews.length;
      const item = visibleNews[newsIndex];
      const mob  = document.getElementById('newsCardMobile');
      const desk = document.getElementById('newsCardDesktop');

      if (mob) {
        mob.innerHTML = `
          <div class="flex items-center justify-between gap-2 text-[10px] font-mono-num">
            <span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold">${escapeHtml(item.badge)}</span>
            <button type="button" onclick="openNewsDetailModal(${newsIndex})" class="text-emerald-700 font-bold hover:underline">${escapeHtml(item.date)} &nearr;</button>
          </div>
          <p class="text-xs font-extrabold text-slate-900 mt-1">${escapeHtml(item.title)}</p>
          <p class="text-[11px] text-slate-600 leading-snug">${escapeHtml(item.desc)}</p>
        `;
      }

      if (desk) {
        desk.innerHTML = visibleNews.map((n, i) => {
          const active = i === newsIndex;
          return `
            <div class="rounded-xl p-2.5 border transition-all duration-250 ${active ? 'bg-emerald-50/80 border-emerald-300 shadow-xs' : 'bg-slate-50/70 border-slate-200/70 hover:bg-slate-100/70'}">
              <div class="flex items-center justify-between gap-2 text-[10px] font-mono-num mb-1">
                <button type="button" onclick="newsIndex=${i};renderNewsCards();" class="px-1.5 py-0.5 rounded ${active ? 'bg-emerald-700 text-white' : 'bg-slate-200 text-slate-700'} font-bold transition">${escapeHtml(n.badge)}</button>
                <button type="button" onclick="openNewsDetailModal(${i})" title="Buka detail berita" class="text-slate-500 hover:text-emerald-700 font-bold transition">${escapeHtml(n.date)} &nearr;</button>
              </div>
              <button type="button" onclick="newsIndex=${i};renderNewsCards();" class="w-full text-left">
                <p class="text-xs font-bold text-slate-900">${escapeHtml(n.title)}</p>
                <p class="text-[11px] text-slate-600 line-clamp-2 mt-0.5">${escapeHtml(n.desc)}</p>
              </button>
            </div>
          `;
        }).join('');
      }
    }

    function shiftNews(delta) {
      const visibleNews = getVisibleNews();
      if (visibleNews.length === 0) return;
      newsIndex = (newsIndex + delta + visibleNews.length) % visibleNews.length;
      renderNewsCards();
    }

    function isPhoneCategory(catId) {
      return catId === 'pulsa' || catId === 'data' || catId === 'masaaktif';
    }

    function resolveProductPrices(item, marginOverride = null) {
      const explicitSell  = (item?.sell_price !== undefined && item?.sell_price !== null && Number(item.sell_price) > 0) ? Number(item.sell_price) : null;
      const explicitPrice = (item?.price !== undefined && item?.price !== null && Number(item.price) > 0) ? Number(item.price) : null;
      const explicitBase  = (item?.base_price !== undefined && item?.base_price !== null && Number(item.base_price) > 0) ? Number(item.base_price) : null;

      if (explicitSell !== null) return { base_price: explicitBase ?? explicitSell, price: explicitSell };
      if (explicitPrice !== null) return { base_price: explicitBase ?? explicitPrice, price: explicitPrice };
      if (explicitBase !== null) {
        const itemMargin = (item?.admin_margin !== undefined && item?.admin_margin !== null) ? Number(item.admin_margin) : null;
        const marginVal  = marginOverride !== null ? Number(marginOverride || 0) : (itemMargin !== null ? itemMargin : Number(activeMargin || 0));
        return { base_price: explicitBase, price: Math.max(0, explicitBase + marginVal) };
      }
      return { base_price: 0, price: 0 };
    }

    function getFinalProductPrice(prodOrBasePrice) {
      if (typeof prodOrBasePrice === 'object' && prodOrBasePrice !== null) {
        return Number(resolveProductPrices(prodOrBasePrice).price || 0);
      }
      const num = Number(prodOrBasePrice || 0);
      return num > 0 ? num + Number(activeMargin || 0) : 0;
    }

    function normalizeProductItem(item) {
      const resolved = resolveProductPrices(item);
      return { ...item, base_price: resolved.base_price, sell_price: resolved.price, price: resolved.price };
    }

    function extractNominalForSort(prod) {
      const name = String(prod?.name || '').trim();
      const sku  = String(prod?.sku || '').trim();
      const dotCommaMatch = name.match(/\b(\d{1,3}(?:[.,]\d{3})+)\b/);
      if (dotCommaMatch) return Number(dotCommaMatch[1].replace(/[.,]/g, ''));
      const rbMatch = `${name} ${sku}`.match(/\b(\d+)\s*(rb|k)\b/i);
      if (rbMatch) return Number(rbMatch[1]) * 1000;
      const fourPlusMatch = name.match(/\b(\d{4,})\b/);
      if (fourPlusMatch) return Number(fourPlusMatch[1]);
      const anyNumMatch = name.match(/\b(\d+)\b/);
      if (anyNumMatch) return Number(anyNumMatch[1]);
      return Number.MAX_SAFE_INTEGER;
    }

    function sortProductListAsc(list) {
      return [...list].sort((a, b) => {
        const na = extractNominalForSort(a);
        const nb = extractNominalForSort(b);
        if (na !== nb) return na - nb;
        const pa = getFinalProductPrice(a);
        const pb = getFinalProductPrice(b);
        if (pa !== pb) return pa - pb;
        const cmpName = String(a?.name || '').localeCompare(String(b?.name || ''), 'id');
        if (cmpName !== 0) return cmpName;
        return String(a?.sku || '').localeCompare(String(b?.sku || ''), 'id');
      });
    }

    function renderIconBadge(iconVal, altText, imgClass = 'w-5 h-5 object-contain', emojiClass = 'text-base leading-none') {
      const val = String(iconVal || '').trim();
      if (!val) return `<span class="${emojiClass}">•</span>`;
      if (val.includes('/') || /\.(png|jpe?g|webp|svg|gif)(\?.*)?$/i.test(val)) {
        return `<img src="${escapeHtml(val)}" alt="${escapeHtml(altText)}" class="${imgClass} rounded" onerror="this.style.display='none'">`;
      }
      return `<span class="${emojiClass}">${escapeHtml(val)}</span>`;
    }

    function loadSavedTransactions() {
      if (!IS_LOGGED_IN || !STORAGE_KEY) return [];
      try {
        const raw    = localStorage.getItem(STORAGE_KEY);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed.slice(0, 50) : [];
      } catch (e) {
        return [];
      }
    }

    function saveTransactions() {
      if (!IS_LOGGED_IN || !STORAGE_KEY) return;
      try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(transactions.slice(0, 50)));
      } catch (e) {}
    }

    function getUnreadActivityCount() {
      if (!IS_LOGGED_IN || !SEEN_KEY) return 0;
      const seenCount = Math.max(0, Number(localStorage.getItem(SEEN_KEY) || 0));
      return Math.max(0, transactions.length - seenCount);
    }

    function handleAktivitasClick() {
      if (!IS_LOGGED_IN || !SEEN_KEY) return;
      try {
        localStorage.setItem(SEEN_KEY, String(transactions.length));
      } catch (e) {}
      updateHistoryBadge();
      navigator.sendBeacon?.('api.php?action=mark_aktivitas_seen');
    }

    function buildLocalTrxCode() {
      const chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
      let code = 'TRX';
      for (let i = 0; i < 11; i++) code += chars.charAt(Math.floor(Math.random() * chars.length));
      return code;
    }

    function normalizeTrxStatus(raw, rc = '') {
      if (raw === true || raw === 1 || raw === '1') return 'SUKSES';
      const s    = String(raw ?? '').trim().toUpperCase();
      const code = String(rc ?? '').trim();

      if (code === '00' || code === '0') return 'SUKSES';
      if (['02', '06', '07', '14', '40', '41', '42', '43', '44', '45', '47', '49', '50', '51', '52', '53', '54', '55', '56', '57', '58', '59', '60', '61', '62', '63', '64', '65', '66', '67', '68', '69', '70', '71', '72', '73', '74', '83', '84', '85', '86'].includes(code)) {
        return 'GAGAL';
      }
      if (['SUKSES', 'SUCCESS', 'OK', 'BERHASIL', 'DONE', 'COMPLETED', 'SELESAI', 'PAID', 'SETTLED'].includes(s)) {
        return 'SUKSES';
      }
      if (['GAGAL', 'FAILED', 'FAIL', 'ERROR', 'BATAL', 'REFUND', 'CANCELLED', 'CANCELED', 'EXPIRED'].includes(s)) {
        return 'GAGAL';
      }
      return 'PENDING';
    }

    function extractServerTrxStatus(data) {
      if (!data || typeof data !== 'object') return 'PENDING';
      const nested = (data.data && typeof data.data === 'object') ? data.data : {};
      const txObj  = (data.transaction && typeof data.transaction === 'object') ? data.transaction : {};

      const rawStatus =
        data.trx_status ??
        data.status_trx ??
        txObj.trx_status ??
        txObj.status ??
        nested.trx_status ??
        nested.status ??
        (typeof data.status === 'string' ? data.status : '');

      const rc = data.rc ?? txObj.rc ?? nested.rc ?? '';
      return normalizeTrxStatus(rawStatus, rc);
    }

    function extractServerSn(data, trxStatus) {
      const nested = (data && data.data && typeof data.data === 'object') ? data.data : {};
      const txObj  = (data && data.transaction && typeof data.transaction === 'object') ? data.transaction : {};
      const rawSn  = String(
        data?.sn ??
        data?.serial_number ??
        txObj?.sn ??
        txObj?.serial_number ??
        nested?.sn ??
        nested?.serial_number ??
        ''
      ).trim();

      if (rawSn && rawSn !== '-' && rawSn.toLowerCase() !== 'null') return rawSn;
      if (trxStatus === 'SUKSES') return 'Berhasil (Cek Riwayat)';
      if (trxStatus === 'GAGAL') return '-';
      return 'Menunggu SN';
    }

    function applyReceiptUi(trxCode, nowDisplay, target, productName, trxStatus, snText, finalPrice, errMessage = '') {
      const iconEl   = document.getElementById('rcpIcon');
      const titleEl  = document.getElementById('rcpTitle');
      const statusEl = document.getElementById('rcpStatus');
      const errBoxEl = document.getElementById('rcpErrorBox');
      const checkBtn = document.getElementById('rcpCheckBtn');

      if (iconEl && titleEl) {
        if (trxStatus === 'SUKSES') {
          iconEl.className    = 'w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-2';
          iconEl.textContent  = '✓';
          titleEl.textContent = 'Transaksi Sukses';
        } else if (trxStatus === 'GAGAL') {
          iconEl.className    = 'w-12 h-12 rounded-full bg-rose-100 text-rose-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-2';
          iconEl.textContent  = '✕';
          titleEl.textContent = 'Transaksi Gagal';
        } else {
          iconEl.className    = 'w-12 h-12 rounded-full bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto mb-2';
          iconEl.textContent  = '⏳';
          titleEl.textContent = 'Transaksi Diproses';
        }
      }

      document.getElementById('rcpTrxId').textContent   = trxCode;
      document.getElementById('rcpDate').textContent    = nowDisplay;
      document.getElementById('rcpTarget').textContent  = target;
      document.getElementById('rcpProduct').textContent = productName;
      if (statusEl) {
        statusEl.textContent = trxStatus;
        statusEl.className = trxStatus === 'SUKSES'
          ? 'font-bold text-emerald-700'
          : (trxStatus === 'GAGAL' ? 'font-bold text-rose-700' : 'font-bold text-amber-700');
      }
      document.getElementById('rcpSn').textContent    = snText;
      document.getElementById('rcpPrice').textContent = formatRupiah(finalPrice);

      if (errBoxEl) {
        if (trxStatus === 'GAGAL' && errMessage) {
          errBoxEl.textContent = errMessage;
          errBoxEl.classList.remove('hidden');
        } else {
          errBoxEl.textContent = '';
          errBoxEl.classList.add('hidden');
        }
      }

      if (checkBtn) {
        checkBtn.classList.toggle('hidden', trxStatus !== 'PENDING');
      }
    }

    async function fetchAndUpdateOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, forceCheck = false) {
      const qs = new URLSearchParams({
        action: 'check_status',
        trx_code: trxCode,
        ref_id: refId || trxCode,
        _t: Date.now()
      });
      if (forceCheck) qs.set('force', '1');

      const res = await fetch(`api.php?${qs.toString()}`, {
        cache: 'no-store',
        headers: { 'Cache-Control': 'no-cache' }
      });
      if (!res.ok) return null;

      const chk = await res.json();
      if (!chk || chk.status === false) return null;

      const nextStatus = extractServerTrxStatus(chk);
      const nextSn     = extractServerSn(chk, nextStatus);
      const rawMsg     = (chk && typeof chk.message === 'string') ? chk.message : '';
      const rawRc      = (chk && (chk.rc ?? chk.data?.rc)) ? String(chk.rc ?? chk.data?.rc) : '';
      const errText    = (nextStatus === 'GAGAL') ? formatFriendlyError(rawMsg, res.status, rawRc) : '';

      applyReceiptUi(trxCode, nowDisplay, target, productName, nextStatus, nextSn, finalPrice, errText);

      if (chk.balance !== undefined && chk.balance !== null) {
        currentUserBalance = Number(chk.balance || 0);
        const balEl = document.getElementById('walletBalanceDisplay');
        if (balEl) balEl.textContent = formatRupiah(currentUserBalance);
        const saldoHint = document.getElementById('modalSaldoHint');
        if (saldoHint) saldoHint.textContent = formatRupiah(currentUserBalance);
      }
      if (chk.points !== undefined && chk.points !== null) {
        const ptsEl = document.getElementById('walletPointsDisplay');
        if (ptsEl) ptsEl.textContent = Number(chk.points || 0).toLocaleString('id-ID') + ' pts';
      }

      const idx = transactions.findIndex(t => t.trxId === trxCode || (refId && t.refId === refId));
      if (idx !== -1) {
        transactions[idx].status = nextStatus;
        transactions[idx].sn     = nextSn;
        saveTransactions();
      }

      if (nextStatus === 'GAGAL' && errText) {
        showNotice(errText);
      }

      return nextStatus;
    }

    async function pollOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, attempt = 1) {
      __activePollTrx = { trxCode, refId, nowDisplay, target, productName, finalPrice };
      const modal = document.getElementById('receiptModal');
      if (modal && modal.classList.contains('hidden')) return;
      if (attempt > 20) return;

      const delay = attempt <= 5 ? 3000 : (attempt <= 12 ? 5000 : 10000);
      await new Promise(r => setTimeout(r, delay));
      try {
        const nextStatus = await fetchAndUpdateOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, false);
        if (!nextStatus || nextStatus === 'PENDING') {
          pollOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, attempt + 1);
        }
      } catch (e) {
        if (attempt < 20) {
          pollOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, attempt + 1);
        }
      }
    }

    async function manualCheckReceiptStatus() {
      if (!__activePollTrx) return;
      const btn = document.getElementById('rcpCheckBtn');
      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Mengecek...';
      }
      try {
        const { trxCode, refId, nowDisplay, target, productName, finalPrice } = __activePollTrx;
        await fetchAndUpdateOrderStatus(trxCode, refId, nowDisplay, target, productName, finalPrice, true);
      } catch (e) {
      } finally {
        if (btn) {
          btn.disabled = false;
          btn.textContent = 'Cek Status Sekarang';
        }
      }
    }

    function showNotice(msg) {
      const displayMsg = /halimpay/i.test(String(msg || '')) ? String(msg) : `HalimPay: ${String(msg || '')}`;

      const el = document.getElementById('noticeBanner');
      if (el) {
        el.textContent = displayMsg;
        el.classList.remove('hidden');
      }

      let modal = document.getElementById('floatingNoticeModal');
      if (!modal) {
        modal = document.createElement('div');
        modal.id = 'floatingNoticeModal';
        modal.className = 'fixed inset-0 z-[9999] bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4';
        modal.innerHTML = `
          <div id="floatingNoticeCard" class="bg-white border border-amber-300 w-full max-w-sm rounded-2xl p-5 shadow-2xl text-center space-y-4">
            <div class="w-12 h-12 rounded-full bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto">!</div>
            <div class="space-y-1">
              <h3 class="text-sm font-extrabold text-slate-900">Pemberitahuan HalimPay</h3>
              <p id="floatingNoticeText" class="text-xs font-medium text-slate-700 leading-relaxed break-words"></p>
            </div>
            <button
              type="button"
              onclick="hideNotice()"
              class="w-full py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold text-xs transition active:scale-95"
            >
              Mengerti
            </button>
          </div>
        `;
        modal.addEventListener('click', (e) => {
          if (e.target === modal) hideNotice();
        });
        document.body.appendChild(modal);
      }

      const textEl = document.getElementById('floatingNoticeText');
      if (textEl) textEl.textContent = displayMsg;

      modal.classList.remove('hidden');
      modal.classList.add('flex');

      const cardEl = document.getElementById('floatingNoticeCard');
      if (cardEl) {
        cardEl.classList.remove('hp-zoom-appear');
        void cardEl.offsetWidth;
        cardEl.classList.add('hp-zoom-appear');
      }
    }

    function hideNotice() {
      const el = document.getElementById('noticeBanner');
      if (el) el.classList.add('hidden');
      const modal = document.getElementById('floatingNoticeModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
      }
    }

    function showTopProcessBanner(msg) {
      let bar = document.getElementById('topProcessBanner');
      if (!bar) {
        bar = document.createElement('div');
        bar.id = 'topProcessBanner';
        bar.className = 'fixed top-20 left-0 right-0 z-50 px-4 pointer-events-none flex justify-center';
        bar.innerHTML = `
          <div class="bg-amber-50 border border-amber-300 text-amber-950 px-4 py-2.5 rounded-2xl shadow-lg max-w-md w-full flex items-center gap-2.5 text-xs font-bold hp-zoom-appear">
            <span class="w-4 h-4 rounded-full border-2 border-amber-600 border-t-transparent animate-spin shrink-0"></span>
            <span id="topProcessBannerText" class="leading-snug"></span>
          </div>
        `;
        document.body.appendChild(bar);
      }
      const txt = document.getElementById('topProcessBannerText');
      if (txt) txt.textContent = msg;
      bar.classList.remove('hidden');
    }

    function hideTopProcessBanner() {
      const bar = document.getElementById('topProcessBanner');
      if (bar) bar.classList.add('hidden');
    }

    function formatFriendlyError(rawMsg, httpStatus = 0, rc = '') {
      const msg   = String(rawMsg || '').trim();
      const code  = String(rc || '').trim();
      const lower = msg.toLowerCase();

      const rcMap = {
        '01': 'Koneksi ke server provider sedang timeout. Silakan cek riwayat HalimPay beberapa saat lagi.',
        '02': 'Transaksi gagal diproses oleh operator tujuan. Silakan coba kembali di HalimPay.',
        '40': 'Format permintaan transaksi di HalimPay tidak sesuai. Silakan ulangi dari awal.',
        '41': 'Validasi sistem HalimPay gagal (signature). Silakan hubungi CS HalimPay.',
        '42': 'Transaksi belum dapat diproses oleh sistem HalimPay. Silakan coba beberapa saat lagi.',
        '43': 'Produk yang dipilih tidak ditemukan atau sedang tidak aktif di HalimPay.',
        '44': 'Saldo sistem HalimPay tidak mencukupi. Silakan hubungi CS HalimPay.',
        '45': 'Akses server HalimPay belum terdaftar. Silakan hubungi CS HalimPay.',
        '47': 'Transaksi ditolak karena batas pemakaian tercapai. Silakan coba lagi nanti di HalimPay.',
        '49': 'Kode transaksi (Ref ID) duplikat di HalimPay. Silakan ulangi pemesanan.',
        '50': 'Stok produk sedang kosong atau transaksi masih dalam proses di HalimPay.',
        '51': 'Nomor tujuan yang dimasukkan diblokir atau tidak aktif. Periksa kembali di HalimPay.',
        '52': 'Nomor tujuan tidak sesuai dengan operator produk yang dipilih di HalimPay.',
        '53': 'Produk sedang tidak tersedia di server penyedia HalimPay.',
        '54': 'Nomor tujuan salah atau tidak terdaftar. Silakan periksa kembali di HalimPay.',
        '55': 'Produk sedang mengalami gangguan atau cut off sementara di HalimPay.',
        '58': 'Layanan sedang memasuki jadwal cut off harian. Silakan coba kembali nanti di HalimPay.',
        '60': 'Tagihan sudah lunas atau data pelanggan tidak ditemukan di HalimPay.',
        '62': 'Nomor tujuan sedang dalam masa tenggang atau tidak valid. Cek kembali di HalimPay.'
      };

      let finalMsg = '';

      if (code && rcMap[code]) {
        finalMsg = rcMap[code];
      } else if (lower.includes('failed to fetch') || lower.includes('networkerror') || lower.includes('load failed')) {
        finalMsg = 'Koneksi jaringan Anda sedang kurang stabil. Periksa koneksi internet Anda lalu coba kembali di HalimPay.';
      } else if (httpStatus === 503 || httpStatus === 504 || lower.includes('timeout')) {
        finalMsg = 'Waktu koneksi ke server HalimPay habis. Pastikan jaringan Anda stabil dan coba kembali.';
      } else if (httpStatus === 429) {
        finalMsg = msg || 'Pesanan serupa sedang diproses oleh HalimPay. Mohon tunggu sebentar sebelum mencoba lagi.';
      } else if (lower.includes('saldo') && (lower.includes('kurang') || lower.includes('tidak cukup'))) {
        finalMsg = msg;
      } else if (lower.includes('nomor') && (lower.includes('salah') || lower.includes('tidak valid') || lower.includes('tidak sesuai'))) {
        finalMsg = msg;
      } else if (lower.includes('cut off') || lower.includes('cutoff')) {
        finalMsg = 'Produk sedang dalam jadwal cut off sementara. Silakan coba kembali setelah jadwal selesai di HalimPay.';
      } else if (lower.includes('produk') && (lower.includes('gangguan') || lower.includes('kosong') || lower.includes('tidak aktif'))) {
        finalMsg = msg;
      } else if (msg && !lower.includes('error api') && !lower.includes('syntaxerror') && !lower.includes('json')) {
        finalMsg = msg;
      } else {
        finalMsg = 'Transaksi belum dapat diproses oleh HalimPay saat ini. Silakan coba beberapa saat lagi.';
      }

      if (!/halimpay/i.test(finalMsg)) {
        finalMsg = `HalimPay: ${finalMsg}`;
      }

      return finalMsg;
    }

    function openModal(id) {
      const modal = document.getElementById(id);
      if (!modal) return;
      modal.classList.remove('hidden');
      modal.classList.add('flex');
    }

    function closeModal(id) {
      const modal = document.getElementById(id);
      if (!modal) return;
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }

    function handleBottomPayAction() {
      if (!IS_LOGGED_IN) {
        openModal('loginRequiredModal');
        return;
      }
      window.location.href = 'depositsaldo.php';
    }

    function matchServerProduct(prod) {
      if (!prod || !prod.sku) return null;
      const catItems = Array.isArray(productsByCat[activeCategory]) ? productsByCat[activeCategory] : [];
      return catItems.find(item => String(item.sku).trim() === String(prod.sku).trim())
        || currentFilteredProducts.find(item => String(item.sku).trim() === String(prod.sku).trim())
        || null;
    }

    function matchesMasaAktifItem(prod) {
      const hay = `${prod?.cat_key || ''} ${prod?.category || ''} ${prod?.brand || ''} ${prod?.name || ''} ${prod?.desc || ''} ${prod?.sku || ''}`.toLowerCase();
      return (
        prod?.cat_key === 'masaaktif' ||
        hay.includes('masa aktif') ||
        hay.includes('masaaktif') ||
        hay.includes('active period')
      );
    }

    function initCatalogProducts() {
      const merged = {};
      categories.forEach(c => { merged[c.id] = []; });
      Object.keys(fallbackProducts).forEach(k => {
        if (!merged[k]) merged[k] = [];
      });
      if (INITIAL_DB_PRODUCTS && typeof INITIAL_DB_PRODUCTS === 'object') {
        Object.keys(INITIAL_DB_PRODUCTS).forEach(k => {
          if (!merged[k]) merged[k] = [];
        });
      }

      Object.keys(merged).forEach(k => {
        const dbArr = (INITIAL_DB_PRODUCTS && Array.isArray(INITIAL_DB_PRODUCTS[k])) ? INITIAL_DB_PRODUCTS[k] : [];
        const fbArr = Array.isArray(fallbackProducts[k]) ? fallbackProducts[k] : [];
        const src   = (DB_PRODUCT_TOTAL > 0 && dbArr.length > 0) ? dbArr : fbArr;
        merged[k]   = sortProductListAsc(src.map(normalizeProductItem));
      });
      productsByCat = merged;

      applyUrlPreselection();
      renderCategories();
      renderOperators();
      renderProducts();
      updateCheckoutBar();
    }

    function applyUrlPreselection() {
      const params = new URLSearchParams(window.location.search);
      const qCat   = (params.get('cat') || '').trim().toLowerCase();
      const qSku   = (params.get('sku') || '').trim();

      if (qCat && categories.some(c => c.id === qCat)) {
        activeCategory = qCat;
        const cat = categories.find(c => c.id === qCat);
        if (cat) {
          document.getElementById('inputLabel').textContent     = cat.label || 'ID / Nomor Tujuan';
          document.getElementById('targetNumber').placeholder = cat.placeholder || 'Masukkan nomor / ID tujuan';
          document.getElementById('inputHelper').textContent    = cat.helper || 'Pastikan nomor atau ID tujuan sesuai layanan.';
        }
      }

      if (qSku) {
        const list  = Array.isArray(productsByCat[activeCategory]) ? productsByCat[activeCategory] : [];
        const found = list.find(p => String(p.sku).trim() === qSku);
        if (found) {
          selectedProduct = found;
          const matchedOp = getOperatorsForActiveCategory().find(op => isProductMatchOperator(found, op.code));
          if (matchedOp) {
            detectedOperator = matchedOp.code;
            const badge = document.getElementById('operatorBadge');
            if (badge) {
              badge.textContent = matchedOp.name;
              badge.classList.remove('hidden');
            }
          }
          const idx = getFilteredProducts().findIndex(p => String(p.sku).trim() === qSku);
          if (idx >= 0) {
            currentProductPage = Math.floor(idx / PRODUCTS_PER_PAGE) + 1;
          }
        }
      }

      updateSectionTitle();
    }

    function renderCategories() {
      const grid = document.getElementById('categoryGrid');
      if (!grid) return;

      grid.innerHTML = categories.map(cat => {
        const active = cat.id === activeCategory;
        const iconBg = active ? 'bg-emerald-100/80 border-emerald-200' : 'bg-slate-50 border-slate-100';
        return `
          <button type="button" onclick="selectCategory('${escapeHtml(cat.id)}')" class="${getGridItemClass(active)}">
            <span class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl ${iconBg} border flex items-center justify-center transition shrink-0">
              ${renderIconBadge(cat.icon, cat.name, 'w-5 h-5 sm:w-6 sm:h-6 object-contain', 'text-lg sm:text-xl leading-none')}
            </span>
            <span class="text-[11px] sm:text-xs font-bold leading-tight break-words w-full">${escapeHtml(cat.name)}</span>
          </button>
        `;
      }).join('');
    }

    function getOperatorsForActiveCategory() {
      return operators.filter(op => (op.cat_key || 'pulsa') === activeCategory);
    }

    function renderOperators() {
      const sec      = document.getElementById('operatorSection');
      const grid     = document.getElementById('operatorGrid');
      const resetBtn = document.getElementById('resetOperatorBtn');
      const titleEl  = document.getElementById('operatorSectionTitle');
      const cat      = categories.find(c => c.id === activeCategory);

      if (!sec || !grid) return;
      sec.classList.remove('hidden');

      if (titleEl) {
        titleEl.textContent = activeCategory === 'pasca'
          ? 'Pilih Layanan Tagihan'
          : `Pilih Penyedia ${cat ? cat.name : ''}`;
      }
      if (resetBtn) resetBtn.classList.toggle('hidden', !detectedOperator);

      const seenNames = new Set();
      const catOps = getOperatorsForActiveCategory().filter(op => {
        const key = String(op.name || '').trim().toLowerCase();
        if (!key || seenNames.has(key)) return false;
        seenNames.add(key);
        return true;
      });

      if (catOps.length === 0) {
        grid.className = 'grid grid-cols-1';
        grid.innerHTML = `
          <div class="p-4 rounded-xl border border-slate-200 bg-slate-50/70 text-center">
            <p class="text-xs font-bold text-slate-700">Penyedia untuk kategori ini belum tersedia</p>
          </div>
        `;
        return;
      }

      grid.className = activeCategory === 'pasca'
        ? 'grid grid-cols-2 sm:grid-cols-4 gap-2.5'
        : 'grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2.5';

      grid.innerHTML = catOps.map(op => {
        const active = detectedOperator === op.code;
        return `
          <button type="button" onclick="selectOperator('${escapeHtml(op.code)}')" class="${getGridItemClass(active)}">
            <span class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-slate-50 border border-slate-100 flex items-center justify-center transition shrink-0">
              ${renderIconBadge(op.icon, op.name, 'w-5 h-5 sm:w-6 sm:h-6 object-contain', 'text-lg sm:text-xl leading-none')}
            </span>
            <span class="text-[11px] sm:text-xs font-bold leading-tight break-words w-full">${escapeHtml(op.name)}</span>
          </button>
        `;
      }).join('');
    }

    function selectOperator(opCode) {
      const catOps  = getOperatorsForActiveCategory();
      const validOp = opCode ? catOps.find(o => o.code === opCode) : null;
      detectedOperator      = validOp ? validOp.code : '';
      selectedProduct       = null;
      currentProductPage    = 1;
      selectedDataSubFilter = 'SEMUA';
      updateCheckoutBar();

      const badge = document.getElementById('operatorBadge');
      if (detectedOperator && validOp) {
        badge.textContent = validOp.name;
        badge.classList.remove('hidden');
      } else {
        badge.classList.add('hidden');
      }

      updateSectionTitle();
      renderOperators();
      renderProducts();
    }

    function containsByU(text) {
      const normalized = String(text || '').toLowerCase().replace(/by[\s._-]*u/gi, 'byu');
      return /\bbyu\b/i.test(normalized) || normalized.includes('by.u') || normalized.includes('by-u');
    }

    function containsOtherProvider(hay) {
      return (
        containsByU(hay) ||
        /\bindosat\b|\bim3\b|\bmentari\b|\booredoo\b/i.test(hay) ||
        /\bxl\b|\baxiata\b/i.test(hay) ||
        /\baxis\b/i.test(hay) ||
        /\btri\b|\bthree\b|\b3\s*[\d.,]+|\b3\s*(rb|k)\b/i.test(hay) ||
        /\bsmartfren\b|\bsmart\b/i.test(hay)
      );
    }

    function isProductMatchOperator(prod, opCode) {
      if (!opCode) return true;
      const opObj    = operators.find(o => o.code === opCode && (o.cat_key || 'pulsa') === activeCategory);
      const label    = (opObj ? opObj.name : opCode).toLowerCase().trim();
      const haystack = `${prod.brand || ''} ${prod.name || ''} ${prod.desc || ''} ${prod.sku || ''}`.toLowerCase();

      if (label === 'byu' || label === 'by.u' || label === 'by-u') return containsByU(haystack);
      if (label === 'telkomsel') {
        if (containsOtherProvider(haystack)) return false;
        const hasMarker   = /\btelkomsel\b|\bsimpati\b|\bkartu\s*as\b|\bloop\b/i.test(haystack);
        const hasTtselSku = /^t?sel\d+/i.test(String(prod.sku || '')) || (activeCategory === 'pulsa' && /^s\d+$/i.test(String(prod.sku || '')));
        return hasMarker || hasTtselSku;
      }

      if (activeCategory === 'pln' && (label.includes('token') || label.includes('listrik') || label === 'pln')) {
        if (label.includes('tagihan')) {
          return /tagihan|pasca|bill/i.test(haystack);
        }
        return /pln|token|listrik|prabayar/i.test(haystack) && !/tagihan|pasca/i.test(haystack);
      }

      const keywordsMap = {
        'indosat':      ['indosat', 'im3', 'mentari', 'ooredoo'],
        'xl axiata':    ['xl', 'axiata'],
        'xl':           ['xl', 'axiata'],
        'axis':         ['axis'],
        'tri (3)':      ['tri', 'three', /\b3\b/],
        'tri':          ['tri', 'three', /\b3\b/],
        'there':        ['tri', 'three', /\b3\b/],
        'smartfren':    ['smartfren', 'smart'],
        'dana':         ['dana'],
        'shopeepay':    ['shopee', 'shopeepay'],
        'gopay':        ['gopay', 'go pay', 'go-pay'],
        'ovo':          ['ovo'],
        'linkaja':      ['linkaja', 'link aja'],
        'telkom':       ['telkom', 'indihome', 'speedy'],
        'pln':          ['pln', 'listrik', 'token'],
        'pulsa pasca':  ['pasca', 'halo', 'matrix', 'xplor'],
        'pgn':          ['pgn', 'gas'],
        'air pdam':     ['pdam', 'air'],
        'pbb':          ['pbb', 'pajak'],
        'multifinance': ['multifinance', 'cicilan', 'fif', 'wom', 'baf', 'adira'],
        'bpjs':         ['bpjs', 'kesehatan']
      };

      const keywords = keywordsMap[label] || [label];
      return keywords.some(kw => kw instanceof RegExp ? kw.test(haystack) : (kw === 'xl' ? /\bxl\b/i.test(haystack) : haystack.includes(kw)));
    }

    function extractDataSubCategory(prod) {
      const direct = String(prod?.sub_category || prod?.type || '').trim();
      return direct !== '' ? direct : 'Umum';
    }

    function selectDataSubFilter(label) {
      selectedDataSubFilter = label || 'SEMUA';
      currentProductPage    = 1;
      selectedProduct       = null;
      updateCheckoutBar();
      renderProducts();
    }

    function renderDataSubFilters(baseProducts) {
      const bar = document.getElementById('dataSubFilterBar');
      if (!bar) return;

      if (activeCategory !== 'data' || !detectedOperator || !Array.isArray(baseProducts) || baseProducts.length === 0) {
        bar.classList.add('hidden');
        bar.innerHTML = '';
        return;
      }

      const counts = new Map();
      baseProducts.forEach(prod => {
        const sub = extractDataSubCategory(prod);
        counts.set(sub, (counts.get(sub) || 0) + 1);
      });

      const subLabels = Array.from(counts.keys()).sort((a, b) => {
        if (a.toLowerCase() === 'umum') return -1;
        if (b.toLowerCase() === 'umum') return 1;
        return a.localeCompare(b, 'id');
      });

      if (selectedDataSubFilter !== 'SEMUA' && !counts.has(selectedDataSubFilter)) {
        selectedDataSubFilter = 'SEMUA';
      }

      const chips = ['SEMUA', ...subLabels];
      bar.innerHTML = chips.map(label => {
        const active = selectedDataSubFilter === label;
        const text   = label === 'SEMUA' ? 'Semua' : label;
        const count  = label === 'SEMUA' ? baseProducts.length : counts.get(label);
        return `
          <button
            type="button"
            onclick="selectDataSubFilter('${escapeHtml(label)}')"
            class="px-3 py-1.5 rounded-lg border text-[11px] font-bold transition whitespace-nowrap ${
              active
                ? 'bg-slate-600 text-white border-slate-600 shadow-xs'
                : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100 hover:border-slate-300'
            }"
          >
            ${escapeHtml(text)} <span class="${active ? 'text-slate-200' : 'text-slate-400'} font-mono-num">(${count})</span>
          </button>
        `;
      }).join('');

      bar.classList.remove('hidden');
    }

    function getFilteredProducts(ignoreSubFilter = false) {
      let rawList = Array.isArray(productsByCat[activeCategory]) ? productsByCat[activeCategory] : [];
      if (activeCategory === 'masaaktif' && rawList.length === 0) {
        rawList = Object.values(productsByCat).flat().filter(matchesMasaAktifItem);
      }
      let filtered = rawList.filter(prod => !detectedOperator || isProductMatchOperator(prod, detectedOperator));
      if (!ignoreSubFilter && activeCategory === 'data' && selectedDataSubFilter !== 'SEMUA') {
        filtered = filtered.filter(prod => extractDataSubCategory(prod) === selectedDataSubFilter);
      }
      return sortProductListAsc(filtered);
    }

    function changeProductPage(delta) {
      const totalPages = Math.max(1, Math.ceil(currentFilteredProducts.length / PRODUCTS_PER_PAGE));
      const nextPage   = currentProductPage + Number(delta || 0);
      if (nextPage < 1 || nextPage > totalPages) return;
      currentProductPage = nextPage;
      renderProducts();
      document.getElementById('productSectionCard')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function openProductDetailModal(idx) {
      const prod = currentFilteredProducts[idx];
      if (!prod) return;
      const finalPrice = getFinalProductPrice(prod);
      const priceLabel = finalPrice > 0 ? formatRupiah(finalPrice) : 'Cek Tagihan';
      const descText   = String(prod.desc || '').trim() || 'Tidak ada deskripsi tambahan.';

      document.getElementById('prodDetailName').textContent  = prod.name || '-';
      document.getElementById('prodDetailSku').textContent   = `${prod.brand ? prod.brand + ' · ' : ''}SKU: ${prod.sku || '-'}`;
      document.getElementById('prodDetailDesc').textContent  = descText;
      document.getElementById('prodDetailPrice').textContent = priceLabel;

      const selectBtn = document.getElementById('prodDetailSelectBtn');
      if (selectBtn) {
        selectBtn.onclick = () => {
          closeModal('productDetailModal');
          selectProductByFilteredIndex(idx);
        };
      }

      openModal('productDetailModal');
    }

    function renderProducts() {
      const sectionCard   = document.getElementById('productSectionCard');
      const container     = document.getElementById('productListContainer');
      const paginationBar = document.getElementById('productPaginationBar');
      const pageInfoEl    = document.getElementById('productPageInfo');
      const pageIndEl     = document.getElementById('productPageIndicator');
      const prevBtn       = document.getElementById('prevProductPageBtn');
      const nextBtn       = document.getElementById('nextProductPageBtn');

      if (!container) return;

      if (!detectedOperator) {
        currentFilteredProducts = [];
        currentProductPage      = 1;
        renderDataSubFilters([]);
        if (sectionCard) sectionCard.classList.add('hidden');
        if (paginationBar) paginationBar.classList.add('hidden');
        container.innerHTML = '';
        return;
      }

      if (sectionCard) sectionCard.classList.remove('hidden');
      renderDataSubFilters(getFilteredProducts(true));
      currentFilteredProducts = getFilteredProducts(false);
      container.innerHTML = '';

      if (currentFilteredProducts.length === 0) {
        if (pageInfoEl) pageInfoEl.textContent = '0 produk';
        if (paginationBar) paginationBar.classList.add('hidden');
        container.innerHTML = `
          <div class="col-span-full p-8 rounded-xl border border-slate-200 bg-slate-50/70 text-center">
            <p class="text-sm font-bold text-slate-700">Belum ada nominal untuk penyedia ini</p>
            <p class="text-xs text-slate-500 mt-1">Silakan pilih ikon penyedia atau kategori lain.</p>
          </div>
        `;
        return;
      }

      const totalItems = currentFilteredProducts.length;
      const totalPages = Math.max(1, Math.ceil(totalItems / PRODUCTS_PER_PAGE));
      currentProductPage = Math.max(1, Math.min(currentProductPage, totalPages));

      const startIdx  = (currentProductPage - 1) * PRODUCTS_PER_PAGE;
      const pageItems = currentFilteredProducts.slice(startIdx, startIdx + PRODUCTS_PER_PAGE);

      if (pageInfoEl) {
        pageInfoEl.textContent = `${startIdx + 1}–${startIdx + pageItems.length} / ${totalItems}`;
      }

      const nameCounts = new Map();
      currentFilteredProducts.forEach(p => {
        const k = String(p?.name || '').trim().toLowerCase();
        nameCounts.set(k, (nameCounts.get(k) || 0) + 1);
      });

      pageItems.forEach((prod, offsetIdx) => {
        const idx             = startIdx + offsetIdx;
        const isSelected      = selectedProduct && selectedProduct.sku === prod.sku;
        const inCutOff        = isProductInCutOff(prod);
        const finalPrice      = getFinalProductPrice(prod);
        const isDuplicateName = (nameCounts.get(String(prod?.name || '').trim().toLowerCase()) || 0) > 1;
        const rawDesc         = String(prod.desc || '').trim();
        const rawSubCat       = String(prod.sub_category || '').trim();
        const isLongDesc      = rawDesc.length > 45 || rawDesc.includes('\n');
        const showSubBadge    = rawSubCat !== '' && rawSubCat.toLowerCase() !== 'umum' && rawSubCat.toLowerCase() !== rawDesc.toLowerCase();
        const subLabel        = inCutOff
          ? `Cut off: ${formatCutOffTime(prod.start_cut_off)}–${formatCutOffTime(prod.end_cut_off)} WIB`
          : (isDuplicateName ? prod.sku : rawDesc);
        const priceLabel      = finalPrice > 0 ? formatRupiah(finalPrice) : 'Cek Tagihan';

        const cardStyle = inCutOff
          ? 'bg-amber-50/40 border-amber-200 hover:border-amber-400'
          : (isSelected
              ? 'bg-emerald-50/90 border-emerald-600 ring-2 ring-emerald-600/25 shadow-xs'
              : 'bg-white border-slate-200 hover:border-emerald-400 hover:bg-slate-50/80');

        const badgeStyle = inCutOff
          ? 'bg-amber-100 text-amber-800 border border-amber-300'
          : (isSelected ? 'bg-emerald-700 text-white' : 'bg-slate-100 text-slate-500');

        const box = document.createElement('div');
        box.setAttribute('role', 'button');
        box.setAttribute('tabindex', '0');
        box.className = `hp-soft-card p-3 sm:p-3.5 rounded-xl border text-left flex flex-col justify-between gap-2.5 cursor-pointer min-w-0 ${cardStyle}`;

        box.innerHTML = `
          <div class="min-w-0 space-y-1">
            ${(showSubBadge || isLongDesc) ? `
              <div class="flex flex-wrap items-center justify-between gap-1.5">
                ${showSubBadge
                  ? `<span class="text-[9px] sm:text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 break-words">${escapeHtml(rawSubCat)}</span>`
                  : '<span></span>'}
                ${isLongDesc
                  ? `<button type="button" class="btn-detail-prod text-[10px] font-bold px-2 py-0.5 rounded-md bg-sky-50 hover:bg-sky-100 text-sky-700 border border-sky-200 transition shrink-0">Detail</button>`
                  : ''}
              </div>
            ` : ''}
            <p class="prod-name text-xs sm:text-sm font-extrabold text-slate-900 leading-snug break-words"></p>
            ${subLabel ? `<p class="prod-sub text-[10px] sm:text-[11px] text-slate-500 leading-snug break-words"></p>` : ''}
          </div>
          <div class="pt-2 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1.5 min-w-0">
            <span class="prod-price font-mono-num text-[11px] sm:text-sm font-extrabold break-words ${inCutOff ? 'text-amber-700' : 'text-emerald-700'}"></span>
            <span class="self-start sm:self-auto shrink-0 whitespace-nowrap text-[10px] font-bold uppercase px-2 py-0.5 rounded-md ${badgeStyle}">
              ${inCutOff ? 'Cut Off' : (isSelected ? 'Dipilih' : 'Pilih')}
            </span>
          </div>
        `;

        box.querySelector('.prod-name').textContent  = prod.name;
        const subEl = box.querySelector('.prod-sub');
        if (subEl) subEl.textContent = subLabel;
        box.querySelector('.prod-price').textContent = priceLabel;

        const detailBtn = box.querySelector('.btn-detail-prod');
        if (detailBtn) {
          detailBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            openProductDetailModal(idx);
          });
        }

        box.addEventListener('click', () => selectProductByFilteredIndex(idx));
        box.addEventListener('keydown', (e) => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            selectProductByFilteredIndex(idx);
          }
        });
        container.appendChild(box);
      });

      if (paginationBar) paginationBar.classList.toggle('hidden', totalPages <= 1);
      if (pageIndEl) pageIndEl.textContent = `Halaman ${currentProductPage} / ${totalPages}`;
      if (prevBtn) prevBtn.disabled = currentProductPage <= 1;
      if (nextBtn) nextBtn.disabled = currentProductPage >= totalPages;
    }

    function updateSectionTitle() {
      const cat     = categories.find(c => c.id === activeCategory);
      const titleEl = document.getElementById('productSectionTitle');
      const dCat    = document.getElementById('desktopSummaryCategory');
      if (cat && dCat) dCat.textContent = cat.name;

      if (detectedOperator) {
        const opObj = operators.find(o => o.code === detectedOperator && (o.cat_key || 'pulsa') === activeCategory);
        titleEl.textContent = `Daftar ${cat ? cat.name : ''} • ${opObj ? opObj.name : detectedOperator}`;
      } else {
        titleEl.textContent = `Daftar ${cat ? cat.name : ''}`;
      }
    }

    function selectCategory(catId) {
      const cat = categories.find(c => c.id === catId);
      if (!cat) return;

      activeCategory          = cat.id;
      detectedOperator        = '';
      selectedProduct         = null;
      currentFilteredProducts = [];
      currentProductPage      = 1;
      selectedDataSubFilter   = 'SEMUA';
      updateCheckoutBar();

      document.getElementById('inputLabel').textContent     = cat.label || 'ID / Nomor Tujuan';
      document.getElementById('targetNumber').placeholder = cat.placeholder || 'Masukkan nomor / ID tujuan';
      document.getElementById('inputHelper').textContent    = cat.helper || 'Pastikan nomor atau ID tujuan sesuai layanan.';

      const opBadge = document.getElementById('operatorBadge');
      if (opBadge) {
        opBadge.textContent = '';
        opBadge.classList.add('hidden');
      }

      handleTargetInput(document.getElementById('targetNumber').value, false);
      updateSectionTitle();
      renderCategories();
      renderOperators();
      renderProducts();
    }

    function selectProductByFilteredIndex(idx) {
      const prod = currentFilteredProducts[idx] || null;
      if (prod && isProductInCutOff(prod)) {
        openCutOffModal(prod);
        return;
      }
      selectedProduct = prod;
      renderProducts();
      updateCheckoutBar();
    }

    function updateCheckoutBar() {
      const bar           = document.getElementById('checkoutBar');
      const dName         = document.getElementById('desktopSelectedName');
      const dPrice        = document.getElementById('desktopSelectedPrice');
      const dBtn          = document.getElementById('desktopPayBtn');
      const dTarget       = document.getElementById('desktopSummaryTarget');
      const currentTarget = document.getElementById('targetNumber').value.trim();

      if (dTarget) dTarget.textContent = currentTarget || '-';

      if (selectedProduct) {
        const finalPrice = getFinalProductPrice(selectedProduct);
        const priceLabel = finalPrice > 0 ? formatRupiah(finalPrice) : 'Cek Tagihan';
        document.getElementById('selectedProductName').textContent  = selectedProduct.name;
        document.getElementById('selectedProductPrice').textContent = priceLabel;
        bar.classList.remove('translate-y-full', 'opacity-0', 'pointer-events-none');
        dName.textContent  = selectedProduct.name;
        dPrice.textContent = priceLabel;
        dBtn.disabled      = false;
      } else {
        bar.classList.add('translate-y-full', 'opacity-0', 'pointer-events-none');
        dName.textContent  = 'Belum dipilih';
        dPrice.textContent = 'Rp 0';
        dBtn.disabled      = true;
      }
    }

    function findOperatorCodeByKeyword(keyword) {
      const kw = String(keyword || '').toLowerCase();
      const found = getOperatorsForActiveCategory().find(op => {
        const hay = `${op.name || ''} ${op.code || ''}`.toLowerCase();
        return hay.includes(kw);
      });
      return found ? found.code : '';
    }

    function detectOperator(num) {
      if (!isPhoneCategory(activeCategory)) return '';
      let clean = num.replace(/\D/g, '');
      if (clean.startsWith('62')) clean = '0' + clean.substring(2);
      if (clean.length < 4) return '';

      const prefix = clean.substring(0, 4);
      for (const op of getOperatorsForActiveCategory()) {
        if (Array.isArray(op.prefixes) && op.prefixes.includes(prefix)) return op.code;
      }

      if (/^08(11|12|13|21|22|23|51|52|53)/.test(prefix)) return findOperatorCodeByKeyword('telkomsel');
      if (/^08(14|15|16|55|56|57|58)/.test(prefix)) return findOperatorCodeByKeyword('indosat');
      if (/^08(17|18|19|59|77|78)/.test(prefix)) return findOperatorCodeByKeyword('xl');
      if (/^08(31|32|33|38)/.test(prefix)) return findOperatorCodeByKeyword('axis');
      if (/^08(95|96|97|98|99)/.test(prefix)) return findOperatorCodeByKeyword('tri');
      if (/^08(81|82|83|84|85|86|87|88|89)/.test(prefix)) return findOperatorCodeByKeyword('smartfren');
      return '';
    }

    function handleTargetInput(val, shouldRender = true) {
      const clearBtn = document.getElementById('clearBtn');
      const opBadge  = document.getElementById('operatorBadge');
      clearBtn.classList.toggle('hidden', val.trim().length === 0);

      const prevOperator = detectedOperator;
      if (isPhoneCategory(activeCategory)) {
        const autoOp = detectOperator(val.trim());
        if (autoOp) detectedOperator = autoOp;
        else if (val.trim().length < 4) detectedOperator = '';
      }

      const opObj = operators.find(o => o.code === detectedOperator && (o.cat_key || 'pulsa') === activeCategory);
      opBadge.textContent = opObj ? opObj.name : detectedOperator;
      opBadge.classList.toggle('hidden', !detectedOperator);

      if (prevOperator !== detectedOperator) {
        selectedProduct       = null;
        currentProductPage    = 1;
        selectedDataSubFilter = 'SEMUA';
      }

      updateCheckoutBar();
      updateSectionTitle();
      if (shouldRender) {
        renderOperators();
        renderProducts();
      }
    }

    function clearTarget() {
      const input = document.getElementById('targetNumber');
      input.value = '';
      handleTargetInput('');
      input.focus();
    }

    function openConfirmModal() {
      if (!IS_LOGGED_IN) {
        openModal('loginRequiredModal');
        return;
      }
      const target  = document.getElementById('targetNumber').value.trim();
      const matched = matchServerProduct(selectedProduct);
      if (!target || !matched) {
        showNotice('HalimPay: Lengkapi nomor tujuan dan pilih produk pada kategori aktif terlebih dahulu.');
        document.getElementById('targetNumber').focus();
        return;
      }
      if (isProductInCutOff(matched)) {
        openCutOffModal(matched);
        return;
      }
      selectedProduct  = matched;
      const finalPrice = getFinalProductPrice(matched);
      hideNotice();
      const cat = categories.find(c => c.id === activeCategory);
      document.getElementById('modalCategory').textContent = cat ? cat.name : activeCategory;
      document.getElementById('modalProduct').textContent  = matched.name;
      document.getElementById('modalTarget').textContent   = target;
      document.getElementById('modalPrice').textContent    = finalPrice > 0 ? formatRupiah(finalPrice) : 'Cek Tagihan';
      const saldoHint = document.getElementById('modalSaldoHint');
      if (saldoHint) saldoHint.textContent = formatRupiah(currentUserBalance);
      selectPaymentMethod('SALDO');
      openModal('confirmModal');
    }

    async function processOrder() {
      const btn     = document.getElementById('paySubmitBtn');
      const target  = document.getElementById('targetNumber').value.trim();
      const matched = matchServerProduct(selectedProduct);
      if (!matched || !target) {
        showNotice('HalimPay: Mohon lengkapi nomor tujuan dan pilih produk terlebih dahulu.');
        return;
      }

      if (DB_PRODUCT_TOTAL === 0) {
        closeModal('confirmModal');
        showNotice('HalimPay: Daftar produk sedang diperbarui. Silakan coba beberapa saat lagi.');
        return;
      }

      const finalPrice = getFinalProductPrice(matched);
      btn.disabled     = true;
      btn.textContent  = 'Memproses...';

      const payload = JSON.stringify({
        sku:            matched.sku,
        category:       activeCategory,
        product_name:   matched.name,
        target:         target,
        price:          finalPrice,
        payment_method: selectedPaymentMethod
      });

      const doRequest = async () => {
        const res = await fetch('api.php?action=order', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
          },
          body: payload
        });
        const rawText = await res.text();
        let data = null;
        try {
          data = rawText && rawText.trim() ? JSON.parse(rawText.trim()) : null;
        } catch (e) {
          data = null;
        }
        return { res, data };
      };

      try {
        let result;
        try {
          result = await doRequest();
        } catch (firstErr) {
          showTopProcessBanner('Jaringan kurang stabil, proses HalimPay masih dijalankan...');
          await new Promise(r => setTimeout(r, 2500));
          result = await doRequest();
        } finally {
          hideTopProcessBanner();
        }

        const { res, data } = result;
        closeModal('confirmModal');

        if (res.status === 401) {
          openModal('loginRequiredModal');
          return;
        }

        const rawErrMsg = String((data && data.message) || '').toLowerCase();
        if (data && (data.is_cut_off || rawErrMsg.includes('cut off') || rawErrMsg.includes('cutoff'))) {
          openCutOffModal({
            name:          data.product_name || matched.name,
            start_cut_off: data.start_cut_off || matched.start_cut_off || '23:45',
            end_cut_off:   data.end_cut_off || matched.end_cut_off || '00:15',
          });
          return;
        }

        if (data && data.pay_url) {
          const qrisTrxCode = data.trx_code || data.ref_id || '';
          const qrisRefId   = data.ref_id || qrisTrxCode;

          if (qrisTrxCode) {
            transactions.unshift({
              trxId:    qrisTrxCode,
              refId:    qrisRefId,
              date:     new Date().toISOString(),
              category: activeCategory,
              sku:      matched.sku,
              target,
              product:  matched.name,
              status:   'PENDING',
              sn:       'Menunggu Pembayaran QRIS',
              price:    finalPrice
            });
            transactions = transactions.slice(0, 50);
            saveTransactions();
            updateHistoryBadge();

            if (IS_LOGGED_IN && USER_ID > 0) {
              try {
                const key  = `halimpay_bg_qris_u${USER_ID}`;
                const list = JSON.parse(localStorage.getItem(key) || '[]');
                if (!list.some(item => item.trxCode === qrisTrxCode)) {
                  list.push({ trxCode: qrisTrxCode, refId: qrisRefId });
                  localStorage.setItem(key, JSON.stringify(list.slice(-10)));
                }
              } catch (e) {}
            }
          }

          window.location.href = data.pay_url;
          return;
        }

        if (data && data.balance !== undefined && data.balance !== null) {
          currentUserBalance = Number(data.balance || 0);
          const balEl = document.getElementById('walletBalanceDisplay');
          if (balEl) balEl.textContent = formatRupiah(currentUserBalance);
          const saldoHint = document.getElementById('modalSaldoHint');
          if (saldoHint) saldoHint.textContent = formatRupiah(currentUserBalance);
        }
        if (data && data.points !== undefined && data.points !== null) {
          const ptsEl = document.getElementById('walletPointsDisplay');
          if (ptsEl) ptsEl.textContent = Number(data.points || 0).toLocaleString('id-ID') + ' pts';
        }

        if (!res.ok || !data || data.status === false) {
          const rawMsg = (data && typeof data.message === 'string') ? data.message : '';
          const rawRc  = (data && (data.rc ?? data.data?.rc)) ? String(data.rc ?? data.data?.rc) : '';
          showNotice(formatFriendlyError(rawMsg, res.status, rawRc));
          return;
        }

        const trxCode    = data.trx_code || data.ref_id || buildLocalTrxCode();
        const refIdVal   = data.ref_id || trxCode;
        const trxStatus  = extractServerTrxStatus(data);
        const snText     = extractServerSn(data, trxStatus);
        const nowIso     = new Date().toISOString();
        const nowDisplay = new Date().toLocaleString('id-ID', { dateStyle: 'short', timeStyle: 'short' });
        const rawMsg     = (data && typeof data.message === 'string') ? data.message : '';
        const rawRc      = (data && (data.rc ?? data.data?.rc)) ? String(data.rc ?? data.data?.rc) : '';
        const failText   = (trxStatus === 'GAGAL') ? formatFriendlyError(rawMsg, res.status, rawRc) : '';

        hideNotice();
        __activePollTrx = { trxCode, refId: refIdVal, nowDisplay, target, productName: matched.name, finalPrice };
        applyReceiptUi(trxCode, nowDisplay, target, matched.name, trxStatus, snText, finalPrice, failText);

        transactions.unshift({
          trxId:    trxCode,
          refId:    refIdVal,
          date:     nowIso,
          category: activeCategory,
          sku:      matched.sku,
          target,
          product:  matched.name,
          status:   trxStatus,
          sn:       snText,
          price:    finalPrice
        });
        transactions = transactions.slice(0, 50);
        saveTransactions();
        updateHistoryBadge();
        openModal('receiptModal');

        if (trxStatus === 'GAGAL') {
          showNotice(failText);
        } else if (trxStatus === 'PENDING') {
          pollOrderStatus(trxCode, refIdVal, nowDisplay, target, matched.name, finalPrice, 1);
        }
      } catch (err) {
        hideTopProcessBanner();
        closeModal('confirmModal');
        showNotice(formatFriendlyError(err?.message || '', 0));
      } finally {
        btn.disabled    = false;
        btn.textContent = selectedPaymentMethod === 'QRIS' ? 'Bayar via QRIS' : 'Proses Pembayaran';
      }
    }

    async function runBackgroundQrisSync() {
      if (!IS_LOGGED_IN || USER_ID <= 0 || __bgQrisRunning) return;
      const key = `halimpay_bg_qris_u${USER_ID}`;
      let list = [];
      try {
        list = JSON.parse(localStorage.getItem(key) || '[]');
      } catch (e) {
        list = [];
      }
      if (!Array.isArray(list) || list.length === 0) return;

      __bgQrisRunning = true;
      const remaining = [];

      try {
        for (const item of list) {
          const trxCode = String(item?.trxCode || '').trim();
          const refId   = String(item?.refId || trxCode).trim();
          if (!trxCode) continue;

          try {
            const res = await fetch(
              `api.php?action=check_status&trx_code=${encodeURIComponent(trxCode)}&ref_id=${encodeURIComponent(refId)}&_t=${Date.now()}`,
              { cache: 'no-store' }
            );
            if (!res.ok) {
              remaining.push(item);
              continue;
            }
            const data = await res.json();
            if (!data || data.status === false) {
              remaining.push(item);
              continue;
            }

            if (data.balance !== undefined && data.balance !== null) {
              currentUserBalance = Number(data.balance || 0);
              const balEl = document.getElementById('walletBalanceDisplay');
              if (balEl) balEl.textContent = formatRupiah(currentUserBalance);
              const saldoHint = document.getElementById('modalSaldoHint');
              if (saldoHint) saldoHint.textContent = formatRupiah(currentUserBalance);
            }
            if (data.points !== undefined && data.points !== null) {
              const ptsEl = document.getElementById('walletPointsDisplay');
              if (ptsEl) ptsEl.textContent = Number(data.points || 0).toLocaleString('id-ID') + ' pts';
            }

            const nextSt = extractServerTrxStatus(data);
            const nextSn = extractServerSn(data, nextSt);
            const idx    = transactions.findIndex(t => t.trxId === trxCode || t.refId === refId);
            if (idx !== -1) {
              transactions[idx].status = nextSt;
              transactions[idx].sn     = nextSn;
              saveTransactions();
            }

            if (nextSt === 'PENDING') {
              remaining.push(item);
            } else if (nextSt === 'GAGAL' && String(data.payment_status || '').toUpperCase() === 'PAID') {
              showNotice(`HalimPay: Transaksi QRIS ${trxCode} gagal. Dana otomatis masuk ke saldo dompet Anda.`);
            }
          } catch (e) {
            remaining.push(item);
          }
        }

        try {
          if (remaining.length > 0) {
            localStorage.setItem(key, JSON.stringify(remaining));
          } else {
            localStorage.removeItem(key);
          }
        } catch (e) {}
      } finally {
        __bgQrisRunning = false;
        if (remaining.length > 0) {
          clearTimeout(__bgQrisTimer);
          __bgQrisTimer = setTimeout(runBackgroundQrisSync, 6000);
        }
      }
    }

    function startBackgroundQrisSync() {
      clearTimeout(__bgQrisTimer);
      __bgQrisTimer = setTimeout(runBackgroundQrisSync, 2500);
    }

    function updateHistoryBadge() {
      const count     = getUnreadActivityCount();
      const text      = count > 99 ? '99+' : String(count);
      const badge     = document.getElementById('historyBadge');
      const deskBadge = document.getElementById('historyBadgeDesktop');

      [badge, deskBadge].forEach(el => {
        if (!el) return;
        if (!IS_LOGGED_IN || count <= 0) {
          el.textContent = '';
          el.classList.add('hidden');
        } else {
          el.textContent = text;
          el.classList.remove('hidden');
        }
      });
    }

    updateHistoryBadge();
    startAnnouncementRotation();
    startPromoRotation();
    renderNewsCards();
    setInterval(() => shiftNews(1), 5500);
    initCatalogProducts();

    startBackgroundQrisSync();
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') {
        runBackgroundQrisSync();
      }
    });
    window.addEventListener('online', () => {
      runBackgroundQrisSync();
    });
    window.addEventListener('pageshow', (event) => {
      if (event.persisted) {
        window.location.reload();
      }
    });
  </script>
</body>
</html>
