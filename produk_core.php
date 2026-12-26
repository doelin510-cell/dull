<?php
// produk_core.php - Inti Autentikasi Admin, Helper DB, & Layout Sidebar Produk HalimPay
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

$sessionLifetime = 60 * 60 * 24 * 7; // 7 hari
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/db_config.php';

// 1. Autentikasi Admin
$dbReadyFlag = !empty($dbReady);
$sessUid     = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole    = strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? '')));
$sessName    = trim((string)($_SESSION['halimpay_user_name'] ?? ''));
$currentUser = null;

if ($dbReadyFlag && ($pdo instanceof PDO) && $sessUid > 0) {
    try {
        $uStmt = $pdo->prepare("SELECT id, name, identifier, role, balance, points FROM halimpay_users WHERE id = :id LIMIT 1");
        $uStmt->execute([':id' => $sessUid]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            $dbRole = strtolower(trim((string)($uRow['role'] ?? '')));
            if ($dbRole === '' && $sessRole !== '') $uRow['role'] = $sessRole;
            $currentUser = $uRow;
        } elseif ($sessName !== '' || $sessRole !== '') {
            $currentUser = [
                'id'   => $sessUid,
                'name' => $sessName !== '' ? $sessName : 'Member',
                'role' => $sessRole !== '' ? $sessRole : 'user',
            ];
        }
    } catch (Throwable $e) {
        $currentUser = null;
    }
}

$resolvedRole = strtolower(trim(is_array($currentUser) && !empty($currentUser['role']) ? (string)$currentUser['role'] : $sessRole));
$isAdmin      = ($sessUid > 0 && $resolvedRole === 'admin');

if (!$isAdmin) {
    $noticeMsg = $sessUid > 0
        ? 'Halaman Manajemen Produk khusus untuk Admin.'
        : 'Halaman Manajemen Produk khusus untuk Admin. Silakan login terlebih dahulu.';

    $_SESSION['halimpay_login_notice'] = $noticeMsg;
    $currentScript = basename($_SERVER['SCRIPT_NAME'] ?? 'produk.php');
    $_SESSION['halimpay_redirect_after_login'] = $currentScript . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');

    if ((isset($_GET['ajax_catalog']) && (string)$_GET['ajax_catalog'] === '1') || (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1')) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => $noticeMsg, 'redirect' => 'login-daftar.php?notice=admin_only'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Location: login-daftar.php?notice=admin_only');
    exit;
}

$_SESSION['halimpay_last_activity'] = time();
if (empty($_SESSION['halimpay_csrf_token'])) {
    $_SESSION['halimpay_csrf_token'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['halimpay_csrf_token'];

// 2. Config Default
$logoFile            = 'logo-halimpay.png';
$apiMode             = 'development';
$globalMarginRaw     = 0;
$globalMarginEnabled = true;
$apiMargin           = 0;
$hasApiCreds         = false;
$tableNotice         = '';
$walletBalance       = isset($currentUser['balance']) ? (int)$currentUser['balance'] : 0;
$catalogItems        = [];
$categoriesMeta      = [['id' => 'all', 'name' => 'Semua', 'icon' => '📦']];
$operatorsMeta       = [];

if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        ensureGlobalMarginToggleColumn($pdo);
        $stmtCfg = $pdo->query("SELECT * FROM digiflazz_config ORDER BY id DESC LIMIT 1");
        $cfgRow  = $stmtCfg ? $stmtCfg->fetch(PDO::FETCH_ASSOC) : null;
        if (is_array($cfgRow)) {
            $cfgLogo = trim((string)($cfgRow['logo_url'] ?? ''));
            if ($cfgLogo !== '') $logoFile = $cfgLogo;
            $globalMarginRaw     = isset($cfgRow['margin']) ? (int)$cfgRow['margin'] : 0;
            $globalMarginEnabled = isset($cfgRow['margin_enabled']) ? ((int)$cfgRow['margin_enabled'] === 1) : true;
            $apiMargin           = $globalMarginEnabled ? $globalMarginRaw : 0;
            $rawMode             = strtolower(trim((string)($cfgRow['api_mode'] ?? 'development')));
            $apiMode             = in_array($rawMode, ['development', 'production'], true) ? $rawMode : 'development';
            $userVal             = trim((string)($cfgRow['username'] ?? ''));
            $devVal              = trim((string)($cfgRow['api_key'] ?? ''));
            $prodVal             = trim((string)($cfgRow['production_key'] ?? ''));
            $activeKey           = ($apiMode === 'production') ? ($prodVal !== '' ? $prodVal : $devVal) : ($devVal !== '' ? $devVal : $prodVal);
            $hasApiCreds         = ($userVal !== '' && $activeKey !== '');
        }
    } catch (Throwable $e) {
        $tableNotice = 'Database server sedang mengalami kendala.';
    }
}
$modeLabel = strtoupper($apiMode);

// 3. Helper Functions
function safeJsonForScript($data) {
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    $encoded = json_encode($data, $flags);
    return ($encoded !== false && $encoded !== '') ? $encoded : '[]';
}

function extractNominalForSortPhp($name, $sku) {
    $cleanName = trim((string)$name);
    if (preg_match('/\b(\d{1,3}(?:[.,]\d{3})+)\b/u', $cleanName, $m)) return (int)preg_replace('/[.,]/', '', $m[1]);
    if (preg_match('/\b(\d+)\s*(rb|k)\b/iu', $cleanName . ' ' . (string)$sku, $m)) return (int)$m[1] * 1000;
    if (preg_match('/\b(\d{4,})\b/u', $cleanName, $m)) return (int)$m[1];
    if (preg_match('/\b(\d+)\b/u', $cleanName, $m)) return (int)$m[1];
    return PHP_INT_MAX;
}

function sortCatalogAsc(array &$items) {
    usort($items, function (array $a, array $b) {
        $na = extractNominalForSortPhp($a['name'] ?? '', $a['sku'] ?? '');
        $nb = extractNominalForSortPhp($b['name'] ?? '', $b['sku'] ?? '');
        if ($na !== $nb) return $na <=> $nb;
        $pa = (int)($a['price'] ?? 0);
        $pb = (int)($b['price'] ?? 0);
        if ($pa !== $pb) return $pa <=> $pb;
        $cmpName = strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
        return $cmpName !== 0 ? $cmpName : strcmp((string)($a['sku'] ?? ''), (string)($b['sku'] ?? ''));
    });
}

function getTableColumnsMap(PDO $pdo, $tableName) {
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$tableName);
    if ($safeTable === '') return [];
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$safeTable}`");
    $cols = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['Field'])) $cols[strtolower((string)$row['Field'])] = true;
    }
    return $cols;
}

function ensureGlobalMarginToggleColumn(PDO $pdo) {
    if (!(bool)$pdo->query("SHOW TABLES LIKE 'digiflazz_config'")->fetchColumn()) return;
    $cols = getTableColumnsMap($pdo, 'digiflazz_config');
    if (!isset($cols['margin_enabled'])) {
        $pdo->exec("ALTER TABLE digiflazz_config ADD COLUMN margin_enabled TINYINT(1) NOT NULL DEFAULT 1");
    }
}

function loadCategoryMarginRules(PDO $pdo) {
    $rules = [];
    try {
        if (!(bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_margins'")->fetchColumn()) return $rules;
        $rows = $pdo->query("SELECT cat_key, tier_low, tier_mid, tier_high, round_step FROM halimpay_category_margins")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = strtolower(trim((string)($r['cat_key'] ?? '')));
            if ($k === '') continue;
            $rs = (int)($r['round_step'] ?? 0);
            $rules[$k] = [
                'tier_low'   => (int)($r['tier_low'] ?? 800),
                'tier_mid'   => (int)($r['tier_mid'] ?? 1200),
                'tier_high'  => (int)($r['tier_high'] ?? 2000),
                'round_step' => in_array($rs, [0, 500, 1000], true) ? $rs : 0,
            ];
        }
    } catch (Throwable $ignored) {}
    return $rules;
}

function computeProductPricing($serverPrice, $effectiveGlobalMargin, $customMargin = null, $globalMarginEnabled = true, $catKey = '', array $catRules = []) {
    $serverPrice = max(0, (int)$serverPrice);
    if ($serverPrice <= 0) {
        return ['server_price'=>0,'admin_margin'=>0,'margin_source'=>'global','has_custom_margin'=>false,'customer_before_admin'=>0,'customer_after_admin'=>0];
    }
    if ($globalMarginEnabled) {
        $margin = (int)$effectiveGlobalMargin;
        return ['server_price'=>$serverPrice,'admin_margin'=>$margin,'margin_source'=>'global','has_custom_margin'=>false,'customer_before_admin'=>$serverPrice,'customer_after_admin'=>max(0,$serverPrice+$margin)];
    }
    $ck = strtolower(trim((string)$catKey));
    if ($ck !== '' && isset($catRules[$ck])) {
        $rule = $catRules[$ck];
        $applied = ($serverPrice < 10000) ? (int)$rule['tier_low'] : (($serverPrice <= 30000) ? (int)$rule['tier_mid'] : (int)$rule['tier_high']);
        $rawTarget = max(0, $serverPrice + $applied);
        $roundStep = (int)$rule['round_step'];
        $finalSell = ($roundStep > 0 && $rawTarget > 0) ? (int)(ceil($rawTarget / $roundStep) * $roundStep) : $rawTarget;
        return ['server_price'=>$serverPrice,'admin_margin'=>max(0,$finalSell-$serverPrice),'margin_source'=>'kategori','has_custom_margin'=>true,'customer_before_admin'=>$serverPrice,'customer_after_admin'=>$finalSell];
    }
    $hasCustom = ($customMargin !== null && $customMargin !== '');
    $margin    = $hasCustom ? (int)$customMargin : 0;
    return ['server_price'=>$serverPrice,'admin_margin'=>$margin,'margin_source'=>$hasCustom?'individu':'global','has_custom_margin'=>$hasCustom,'customer_before_admin'=>$serverPrice,'customer_after_admin'=>max(0,$serverPrice+$margin)];
}

function loadCatalogData(PDO $pdo, array &$categoriesMeta, array &$operatorsMeta, $effectiveGlobalMargin = 0, $includeInactive = true, $globalMarginEnabled = true) {
    $effectiveGlobalMargin = (int)$effectiveGlobalMargin;
    $categoriesMeta = [['id' => 'all', 'name' => 'Semua', 'icon' => '📦']];
    $validCatKeys   = [];

    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_icons'")->fetchColumn()) {
        $rows = $pdo->query("SELECT cat_key, label_name, icon_path FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = strtolower(trim((string)($r['cat_key'] ?? '')));
            if ($k === '' || $k === 'all') continue;
            $validCatKeys[] = $k;
            $categoriesMeta[] = ['id'=>$k,'name'=>trim((string)($r['label_name']??''))?:strtoupper($k),'icon'=>trim((string)($r['icon_path']??''))?:'📦'];
        }
    }

    $operatorsMeta = [];
    if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_operator_icons'")->fetchColumn()) {
        $opCols    = getTableColumnsMap($pdo, 'halimpay_operator_icons');
        $sql       = isset($opCols['cat_key'])
            ? "SELECT cat_key, operator_code, display_name, icon_path FROM halimpay_operator_icons ORDER BY cat_key ASC, id ASC"
            : "SELECT 'pulsa' AS cat_key, operator_code, display_name, icon_path FROM halimpay_operator_icons ORDER BY id ASC";
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ck = strtolower(trim((string)($r['cat_key'] ?? '')));
            $dn = trim((string)($r['display_name'] ?? ''));
            if ($ck === '' || $dn === '') continue;
            $operatorsMeta[] = ['cat_key'=>$ck,'code'=>strtoupper(trim((string)($r['operator_code']??''))),'name'=>strcasecmp($dn,'There')===0?'Tri (3)':$dn,'icon'=>trim((string)($r['icon_path']??''))?:'💳'];
        }
    }

    if (!(bool)$pdo->query("SHOW TABLES LIKE 'halimpay_products'")->fetchColumn()) return [];
    $catRules          = loadCategoryMarginRules($pdo);
    $prodCols          = getTableColumnsMap($pdo, 'halimpay_products');
    $hasBasePriceCol   = isset($prodCols['base_price']);
    $hasStatusCol      = isset($prodCols['status']);
    $hasAdminMarginCol = isset($prodCols['admin_margin']);
    $hasTypeCol        = isset($prodCols['type']);
    $hasCutOffStartCol = isset($prodCols['start_cut_off']);
    $hasCutOffEndCol   = isset($prodCols['end_cut_off']);
    $hasSellerNameCol  = isset($prodCols['seller_name']);

    $fieldList = ['sku', 'cat_key', 'category_raw', 'brand', 'name', 'description', 'sell_price'];
    if ($hasBasePriceCol)   $fieldList[] = 'base_price';
    if ($hasAdminMarginCol) $fieldList[] = 'admin_margin';
    if ($hasStatusCol)      $fieldList[] = 'status';
    if ($hasTypeCol)        $fieldList[] = 'type';
    if ($hasCutOffStartCol) $fieldList[] = 'start_cut_off';
    if ($hasCutOffEndCol)   $fieldList[] = 'end_cut_off';
    if ($hasSellerNameCol)  $fieldList[] = 'seller_name';

    $whereClause = ($hasStatusCol && !$includeInactive) ? " WHERE status IN ('active', 'aktif', '1', '')" : '';
    $rows = $pdo->query("SELECT " . implode(', ', $fieldList) . " FROM halimpay_products" . $whereClause . " ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $list = [];
    foreach ($rows as $p) {
        $ck = strtolower(trim((string)($p['cat_key'] ?? '')));
        $rawSell      = (int)($p['sell_price'] ?? 0);
        $serverPrice  = $hasBasePriceCol ? (int)($p['base_price'] ?? 0) : $rawSell;
        $customMargin = ($hasAdminMarginCol && isset($p['admin_margin']) && $p['admin_margin'] !== null && $p['admin_margin'] !== '') ? (int)$p['admin_margin'] : null;
        $pricing      = computeProductPricing($serverPrice, $effectiveGlobalMargin, $customMargin, $globalMarginEnabled, $ck, $catRules);
        $rawStatus    = $hasStatusCol ? strtolower(trim((string)($p['status'] ?? 'active'))) : 'active';
        $normStatus   = in_array($rawStatus, ['inactive', 'nonaktif', '0'], true) ? 'inactive' : 'active';

        $list[] = [
            'sku'                   => (string)$p['sku'],
            'cat_key'               => $ck,
            'category'              => (string)($p['category_raw'] ?? $ck),
            'brand'                 => (string)($p['brand'] ?? ''),
            'seller_name'           => $hasSellerNameCol ? trim((string)($p['seller_name'] ?? '')) : '',
            'type'                  => ($hasTypeCol && trim((string)($p['type'] ?? '')) !== '') ? trim((string)$p['type']) : 'Umum',
            'name'                  => (string)($p['name'] ?? ''),
            'desc'                  => (string)($p['description'] ?? ''),
            'base_price'            => $pricing['server_price'],
            'server_price'          => $pricing['server_price'],
            'admin_margin'          => $pricing['admin_margin'],
            'margin_source'         => $pricing['margin_source'],
            'has_custom_margin'     => $pricing['has_custom_margin'],
            'custom_margin_raw'     => $customMargin,
            'customer_before_admin' => $pricing['customer_before_admin'],
            'customer_after_admin'  => $pricing['customer_after_admin'],
            'sell_price'            => $pricing['customer_after_admin'],
            'price'                 => $pricing['customer_after_admin'],
            'status'                => $normStatus,
            'start_cut_off'         => $hasCutOffStartCol ? trim((string)($p['start_cut_off'] ?? '')) : '',
            'end_cut_off'           => $hasCutOffEndCol ? trim((string)($p['end_cut_off'] ?? '')) : '',
        ];
    }
    sortCatalogAsc($list);
    return $list;
}

// 4. Layout Helper (Nama file disesuaikan dengan isi cPanel Anda)
function renderAdminHeader($pageTitle, $activeKey, $logoFile, $currentUser, $apiMode, $modeLabel) {
    $produkMenu = [
        'kategori'  => ['label' => 'Kategori',         'file' => 'kategori.php'],
        'brand'     => ['label' => 'Brand',            'file' => 'brand.php'],
        'tipe'      => ['label' => 'Tipe',             'file' => 'tipe.php'],
        'produk'    => ['label' => 'Produk / Service', 'file' => 'produk.php'],
        'paket'     => ['label' => 'Paket',            'file' => 'paket.php'],
        'flashsale' => ['label' => 'Flashsale',        'file' => 'flashsale.php'],
        'voucher'   => ['label' => 'Voucher',          'file' => 'voucher.php'],
    ];
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?> — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    html, body { max-width: 100%; overflow-x: hidden; }
    body, button, input, select, textarea { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-variant-numeric: tabular-nums; }
    body { background-color: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-variant-numeric: tabular-nums; }
    .sidebar-scroll::-webkit-scrollbar { width: 5px; }
    .sidebar-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }
    @keyframes modalInOut { from { opacity: 0; transform: translateY(10px) scale(0.95); } to { opacity: 1; transform: translateY(0) scale(1); } }
    .modal-appear { animation: modalInOut 0.18s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
  </style>
</head>
<body class="min-h-screen overflow-x-hidden">
  <div id="drawerBackdrop" onclick="closeAdminDrawer()" class="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-[1px] opacity-0 pointer-events-none transition-opacity duration-200 lg:hidden"></div>
  <div class="min-h-screen flex w-full overflow-x-hidden">
    <aside id="adminDrawer" class="fixed lg:sticky top-0 left-0 z-50 lg:z-20 h-screen w-64 shrink-0 bg-white border-r border-slate-200/90 transform -translate-x-full lg:translate-x-0 transition-transform duration-200 ease-out flex flex-col">
      <div class="h-14 sm:h-16 px-4 border-b border-slate-200/80 flex items-center justify-between gap-2">
        <a href="adminpanel.php" class="flex items-center gap-2 min-w-0">
          <img src="<?= htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8') ?>" alt="HalimPay" class="h-7 w-auto object-contain shrink-0" onerror="this.style.display='none'" />
          <span class="font-extrabold text-base tracking-tight leading-none whitespace-nowrap"><span class="text-emerald-800">Halim</span><span class="text-amber-500">Pay</span></span>
        </a>
        <button type="button" onclick="closeAdminDrawer()" class="lg:hidden w-8 h-8 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 flex items-center justify-center">✕</button>
      </div>

      <nav class="flex-1 px-3 py-3.5 space-y-4 overflow-y-auto sidebar-scroll text-[13px]">
        <div>
          <p class="px-2.5 mb-1.5 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">MAIN</p>
          <div class="space-y-0.5">
            <a href="index.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Dashboard</a>
            <a href="adminpanel.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Panel Admin</a>
            <a href="transaksi.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Transaksi</a>
            <a href="depositsaldo.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Deposit Saldo</a>
            <a href="settingqrs.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Metode Pembayaran</a>
          </div>
        </div>

        <div>
          <button type="button" onclick="const m=document.getElementById('produkSubmenu');const a=document.getElementById('produkArrow');m.classList.toggle('hidden');a.classList.toggle('rotate-180');" class="w-full flex items-center justify-between px-2.5 py-2 rounded-lg text-slate-800 hover:bg-slate-100 font-bold transition">
            <span>Produk</span>
            <span id="produkArrow" class="text-[10px] text-slate-500 transition-transform duration-200">^</span>
          </button>
          <div id="produkSubmenu" class="mt-1 ml-3.5 pl-3 border-l border-slate-200 space-y-0.5">
            <?php foreach ($produkMenu as $k => $m): ?>
              <a href="<?= $m['file'] ?>" class="block px-2.5 py-1.5 rounded-lg text-[13px] transition <?= $activeKey === $k ? 'bg-emerald-50 text-emerald-700 font-bold' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium' ?>">
                <?= htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>

        <div>
          <p class="px-2.5 mb-1.5 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">KONTEN</p>
          <div class="space-y-0.5">
            <a href="heroberita.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Hero Berita</a>
            <a href="heroiklan.php" class="flex items-center px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium">Hero Iklan</a>
          </div>
        </div>

        <div class="pt-1 border-t border-slate-100 space-y-1">
          <a href="pengaturanproduk.php" class="flex items-center justify-between px-2.5 py-2 rounded-lg text-slate-700 hover:bg-slate-100 font-bold text-xs"><span>Kategori &amp; Ikon</span></a>
          <a href="margin_individu.php" class="flex items-center justify-between px-2.5 py-2 rounded-lg text-indigo-700 bg-indigo-50/80 hover:bg-indigo-100 font-bold text-xs">
            <span>Margin Individu</span><span class="text-[10px] px-1.5 py-0.5 rounded bg-indigo-600 text-white">ATUR</span>
          </a>
        </div>
      </nav>

      <div class="p-3.5 border-t border-slate-200/80 bg-slate-50/70">
        <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Admin Aktif</p>
        <p class="text-xs font-extrabold text-slate-800 truncate mt-0.5"><?= htmlspecialchars((string)$currentUser['name'], ENT_QUOTES, 'UTF-8') ?></p>
        <p class="font-mono-num text-[11px] font-bold mt-0.5 <?= $apiMode === 'production' ? 'text-emerald-600' : 'text-rose-500' ?>">Mode: <?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
    </aside>

    <div class="flex-1 min-w-0 w-full flex flex-col overflow-x-hidden">
      <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200/80 w-full">
        <div class="w-full max-w-6xl mx-auto px-3 sm:px-6 h-14 sm:h-16 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <button type="button" onclick="openAdminDrawer()" class="lg:hidden w-9 h-9 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 flex items-center justify-center shrink-0">☰</button>
            <div class="min-w-0">
              <h1 class="text-sm sm:text-base font-extrabold text-slate-900 truncate"><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
              <p class="text-[11px] text-slate-500 truncate hidden sm:block">HalimPay › Produk › <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
          </div>
          <span class="font-mono-num text-[11px] font-bold px-2.5 py-1 rounded-lg <?= $apiMode === 'production' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-600 border border-rose-200' ?>"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </header>
      <main class="w-full max-w-6xl min-w-0 mx-auto px-3 sm:px-6 pt-4 sm:pt-6 pb-12 space-y-4 sm:space-y-5">
    <?php
}

function renderAdminFooter() {
    ?>
      </main>
    </div>
  </div>
  <script>
    function openAdminDrawer() {
      document.getElementById('adminDrawer').classList.remove('-translate-x-full');
      document.getElementById('drawerBackdrop').classList.remove('opacity-0', 'pointer-events-none');
    }
    function closeAdminDrawer() {
      document.getElementById('adminDrawer').classList.add('-translate-x-full');
      document.getElementById('drawerBackdrop').classList.add('opacity-0', 'pointer-events-none');
    }
  </script>
</body>
</html>
    <?php
}
