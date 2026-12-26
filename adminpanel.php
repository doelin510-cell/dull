<?php
// paneladmin.php - Panel Admin HalimPay (Kompatibel PHP 7.x / 8.x)
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

$sessionLifetime = 60 * 60 * 24 * 7; // 7 hari
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/db_config.php';

// 1. Validasi Sesi Admin
$sessUid  = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole = strtolower(trim(isset($_SESSION['halimpay_user_role']) ? (string)$_SESSION['halimpay_user_role'] : ''));
$sessName = trim(isset($_SESSION['halimpay_user_name']) ? (string)$_SESSION['halimpay_user_name'] : 'Admin');

$isAdmin = false;
if (!empty($dbReady) && ($pdo instanceof PDO) && $sessUid > 0) {
    try {
        $stmtU = $pdo->prepare("SELECT id, name, role FROM halimpay_users WHERE id = :id LIMIT 1");
        $stmtU->execute([':id' => $sessUid]);
        $uRow = $stmtU->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            $sessName = (string)$uRow['name'];
            $roleVal  = strtolower(trim((string)$uRow['role']));
            $isAdmin  = ($roleVal === 'admin');
        }
    } catch (Throwable $e) {
        $isAdmin = ($sessRole === 'admin');
    }
} elseif ($sessUid > 0 && $sessRole === 'admin') {
    $isAdmin = true;
}

if (!$isAdmin) {
    header('Location: login-daftar.php');
    exit;
}

// 2. Fungsi Pendukung
function ensureAdminTables(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS digiflazz_config (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            username VARCHAR(120) NOT NULL DEFAULT '',
            api_key VARCHAR(255) NOT NULL DEFAULT '',
            production_key VARCHAR(255) NOT NULL DEFAULT '',
            api_mode VARCHAR(20) NOT NULL DEFAULT 'development',
            margin INT NOT NULL DEFAULT 1500,
            logo_url VARCHAR(255) NOT NULL DEFAULT 'logo-halimpay.png',
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_category_icons (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            cat_key VARCHAR(30) NOT NULL UNIQUE,
            label_name VARCHAR(80) NOT NULL DEFAULT '',
            icon_path VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_operator_icons (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            cat_key VARCHAR(30) NOT NULL DEFAULT 'pulsa',
            operator_code VARCHAR(60) NOT NULL DEFAULT '',
            display_name VARCHAR(80) NOT NULL DEFAULT '',
            prefixes VARCHAR(255) NOT NULL DEFAULT '',
            icon_path VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_op_cat (cat_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function loadTransactionStats(PDO $pdo, $period = 'today', $customDate = '')
{
    $stats = [
        'total_pendapatan' => 0,
        'total_transaksi'  => 0,
        'total_modal'      => 0,
        'total_jual'       => 0,
    ];

    $tblCheck = $pdo->query("SHOW TABLES LIKE 'halimpay_transactions'");
    if (!$tblCheck || !$tblCheck->fetchColumn()) {
        return $stats;
    }

    $colsStmt = $pdo->query("SHOW COLUMNS FROM halimpay_transactions");
    $cols = [];
    if ($colsStmt) {
        foreach ($colsStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (!empty($c['Field'])) {
                $cols[strtolower((string)$c['Field'])] = (string)$c['Field'];
            }
        }
    }

    $modalCol = null;
    foreach (['base_price', 'cost_price', 'modal', 'hpp', 'buy_price'] as $cand) {
        if (isset($cols[$cand])) { $modalCol = $cols[$cand]; break; }
    }

    $jualCol = null;
    foreach (['sell_price', 'price', 'amount', 'total_price', 'jual'] as $cand) {
        if (isset($cols[$cand])) { $jualCol = $cols[$cand]; break; }
    }

    $profitCol = null;
    foreach (['profit', 'margin', 'pendapatan', 'fee'] as $cand) {
        if (isset($cols[$cand])) { $profitCol = $cols[$cand]; break; }
    }

    $statusCol = null;
    foreach (['status', 'trx_status', 'state'] as $cand) {
        if (isset($cols[$cand])) { $statusCol = $cols[$cand]; break; }
    }

    $dateCol = null;
    foreach (['created_at', 'trx_date', 'tanggal', 'date', 'waktu', 'updated_at'] as $cand) {
        if (isset($cols[$cand])) { $dateCol = $cols[$cand]; break; }
    }

    $dateWhere = '1=1';
    $params    = [];
    if ($dateCol !== null) {
        $today     = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $weekAgo   = date('Y-m-d', strtotime('-6 days'));

        if ($period === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customDate)) {
            $dateWhere = "DATE(`{$dateCol}`) = :d1";
            $params[':d1'] = $customDate;
        } elseif ($period === 'today') {
            $dateWhere = "DATE(`{$dateCol}`) = :d1";
            $params[':d1'] = $today;
        } elseif ($period === 'yesterday') {
            $dateWhere = "DATE(`{$dateCol}`) = :d1";
            $params[':d1'] = $yesterday;
        } elseif ($period === '7days') {
            $dateWhere = "DATE(`{$dateCol}`) BETWEEN :d1 AND :d2";
            $params[':d1'] = $weekAgo;
            $params[':d2'] = $today;
        }
    }

    $successWhere = $dateWhere;
    if ($statusCol !== null) {
        $successWhere = "({$dateWhere}) AND LOWER(TRIM(`{$statusCol}`)) IN ('sukses','success','berhasil','lunas','paid','done','completed')";
    }

    $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM halimpay_transactions WHERE {$dateWhere}");
    $stmtCnt->execute($params);
    $stats['total_transaksi'] = (int)$stmtCnt->fetchColumn();

    if ($modalCol !== null) {
        $stmtM = $pdo->prepare("SELECT COALESCE(SUM(`{$modalCol}`), 0) FROM halimpay_transactions WHERE {$successWhere}");
        $stmtM->execute($params);
        $stats['total_modal'] = (int)$stmtM->fetchColumn();
    }

    if ($jualCol !== null) {
        $stmtJ = $pdo->prepare("SELECT COALESCE(SUM(`{$jualCol}`), 0) FROM halimpay_transactions WHERE {$successWhere}");
        $stmtJ->execute($params);
        $stats['total_jual'] = (int)$stmtJ->fetchColumn();
    }

    if ($profitCol !== null) {
        $stmtP = $pdo->prepare("SELECT COALESCE(SUM(`{$profitCol}`), 0) FROM halimpay_transactions WHERE {$successWhere}");
        $stmtP->execute($params);
        $stats['total_pendapatan'] = (int)$stmtP->fetchColumn();
    } elseif ($jualCol !== null && $modalCol !== null) {
        $stats['total_pendapatan'] = max(0, (int)$stats['total_jual'] - (int)$stats['total_modal']);
    } elseif ($jualCol !== null) {
        $stats['total_pendapatan'] = (int)$stats['total_jual'];
    }

    return $stats;
}

function fetchDigiflazzBalance($username, $apiKey)
{
    $result = [
        'ok'      => false,
        'deposit' => 0,
        'message' => 'Kredensial API belum lengkap',
    ];

    $username = trim((string)$username);
    $apiKey   = trim((string)$apiKey);
    if ($username === '' || $apiKey === '') {
        return $result;
    }

    if (!function_exists('curl_init')) {
        $result['message'] = 'Ekstensi cURL tidak aktif';
        return $result;
    }

    $payload = json_encode([
        'cmd'      => 'deposit',
        'username' => $username,
        'sign'     => md5($username . $apiKey . 'depo'),
    ]);

    $ch = curl_init('https://api.digiflazz.com/v1/cek-saldo');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 6,
    ]);

    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $err !== '') {
        $result['message'] = 'Gagal terhubung ke server';
        return $result;
    }

    $json = json_decode($raw, true);
    if (!is_array($json) || !isset($json['data']['deposit'])) {
        $msg = isset($json['data']['message']) ? (string)$json['data']['message'] : ('HTTP ' . $code);
        $result['message'] = $msg !== '' ? $msg : 'Respons tidak valid';
        return $result;
    }

    $result['ok']      = true;
    $result['deposit'] = (int)$json['data']['deposit'];
    $result['message'] = 'Digiflazz aktif';
    return $result;
}

// 3. Inisialisasi State & Parameter
$flashSuccess = '';
$flashError   = '';
$logoFile     = 'logo-halimpay.png';
$cfgData      = [
    'username'       => '',
    'api_key'        => '',
    'production_key' => '',
    'api_mode'       => 'development',
    'margin'         => 1500,
    'logo_url'       => 'logo-halimpay.png',
];

$categoryIcons = [];
$operatorIcons = [];
$totalUsers    = 0;
$trxStats      = [
    'total_pendapatan' => 0,
    'total_transaksi'  => 0,
    'total_modal'      => 0,
    'total_jual'       => 0,
];

$openOperatorDropdown = false;
$openCategoryKey      = '';
$activeView           = isset($_GET['view']) ? strtolower(trim((string)$_GET['view'])) : 'dashboard';
if (!in_array($activeView, ['dashboard', 'brand'], true)) {
    $activeView = 'dashboard';
}

$statsPeriod = isset($_GET['period']) ? strtolower(trim((string)$_GET['period'])) : 'today';
$statsDate   = isset($_GET['date']) ? trim((string)$_GET['date']) : date('Y-m-d');
if (!in_array($statsPeriod, ['today', 'yesterday', '7days', 'all', 'custom'], true)) {
    $statsPeriod = 'today';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $statsDate)) {
    $statsDate = date('Y-m-d');
}

$periodLabels = [
    'today'     => 'Hari Ini (' . date('d/m/Y') . ')',
    'yesterday' => 'Kemarin (' . date('d/m/Y', strtotime('-1 day')) . ')',
    '7days'     => '7 Hari Terakhir',
    'all'       => 'Semua Waktu',
    'custom'    => 'Tanggal ' . date('d/m/Y', strtotime($statsDate)),
];
$activePeriodLabel = isset($periodLabels[$statsPeriod]) ? $periodLabels[$statsPeriod] : $periodLabels['today'];

$brandSearch   = trim(isset($_GET['search']) ? (string)$_GET['search'] : '');
$brandProvider = trim(isset($_GET['provider']) ? (string)$_GET['provider'] : '');
$brandPerPage  = (int)(isset($_GET['per_page']) ? $_GET['per_page'] : 10);
if (!in_array($brandPerPage, [10, 25, 50, 100], true)) {
    $brandPerPage = 10;
}

// Rute menu Produk terpisah
$productMenuRoutes = [
    'kategori'  => 'kategori.php',
    'brand'     => 'brand.php',
    'tipe'      => 'tipe.php',
    'produk'    => 'produk.php',
    'paket'     => 'paket.php',
    'flashsale' => 'flashsale.php',
    'voucher'   => 'voucher.php',
];

// 4. Proses POST & Load Database
if (!empty($dbReady) && ($pdo instanceof PDO)) {
    try {
        ensureAdminTables($pdo);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $act = isset($_POST['admin_action']) ? trim((string)$_POST['admin_action']) : '';

            if ($act === 'save_quick_config') {
                $newMargin = (int)preg_replace('/\D/', '', isset($_POST['margin']) ? (string)$_POST['margin'] : '0');
                $newMode   = strtolower(trim(isset($_POST['api_mode']) ? (string)$_POST['api_mode'] : 'development'));
                if (!in_array($newMode, ['development', 'production'], true)) {
                    $newMode = 'development';
                }

                $rowExists = $pdo->query("SELECT id FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if ($rowExists) {
                    $stmt = $pdo->prepare("UPDATE digiflazz_config SET margin = :margin, api_mode = :mode WHERE id = :id");
                    $stmt->execute([':margin' => $newMargin, ':mode' => $newMode, ':id' => (int)$rowExists['id']]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO digiflazz_config (margin, api_mode) VALUES (:margin, :mode)");
                    $stmt->execute([':margin' => $newMargin, ':mode' => $newMode]);
                }

                $flashSuccess = 'Margin & mode API berhasil disimpan.';
            } elseif ($act === 'save_operator' || $act === 'add_brand') {
                $openOperatorDropdown = true;
                $catKey = strtolower(trim(isset($_POST['op_cat_key']) ? (string)$_POST['op_cat_key'] : 'pulsa'));
                if ($catKey === '') $catKey = 'pulsa';
                $openCategoryKey = $catKey;

                $opCode   = strtoupper(trim(isset($_POST['operator_code']) ? (string)$_POST['operator_code'] : ''));
                $dispName = trim(isset($_POST['display_name']) ? (string)$_POST['display_name'] : '');
                $prefixes = trim(isset($_POST['prefixes']) ? (string)$_POST['prefixes'] : '');
                $iconPath = trim(isset($_POST['op_icon_path']) ? (string)$_POST['op_icon_path'] : '');

                if ($act === 'add_brand') {
                    $activeView = 'brand';
                    $provider   = trim(isset($_POST['provider_name']) ? (string)$_POST['provider_name'] : 'Digiflazz');
                    $prefixes   = $provider !== '' ? $provider : 'Digiflazz';
                    $opCode     = 'BRAND_' . strtoupper(preg_replace('/[^A-Z0-9_]/', '_', $dispName));
                }

                if ($dispName !== '') {
                    if ($opCode === '') {
                        $opCode = preg_replace('/[^A-Z0-9_]/', '_', strtoupper($catKey . '_' . $dispName));
                    }
                    $stmt = $pdo->prepare("
                        INSERT INTO halimpay_operator_icons (cat_key, operator_code, display_name, prefixes, icon_path)
                        VALUES (:cat_key, :code, :name, :prefixes, :icon)
                    ");
                    $stmt->execute([
                        ':cat_key'  => $catKey,
                        ':code'     => $opCode,
                        ':name'     => $dispName,
                        ':prefixes' => $prefixes,
                        ':icon'     => $iconPath,
                    ]);
                    $flashSuccess = 'Brand / penyedia ' . $dispName . ' berhasil ditambahkan.';
                } else {
                    $flashError = 'Nama brand / penyedia wajib diisi.';
                }
            } elseif ($act === 'delete_operator') {
                $openOperatorDropdown = true;
                $opId = (int)(isset($_POST['op_id']) ? $_POST['op_id'] : 0);
                if ($opId > 0) {
                    $stmtCat = $pdo->prepare("SELECT cat_key FROM halimpay_operator_icons WHERE id = :id LIMIT 1");
                    $stmtCat->execute([':id' => $opId]);
                    $foundCat = $stmtCat->fetchColumn();
                    if ($foundCat !== false) {
                        $openCategoryKey = strtolower(trim((string)$foundCat));
                    }
                    $stmt = $pdo->prepare("DELETE FROM halimpay_operator_icons WHERE id = :id");
                    $stmt->execute([':id' => $opId]);
                    $flashSuccess = 'Penyedia berhasil dihapus.';
                }
            } elseif ($act === 'bulk_brand') {
                $activeView = 'brand';
                $bulkAction = isset($_POST['bulk_action']) ? trim((string)$_POST['bulk_action']) : '';
                $ids = isset($_POST['brand_ids']) && is_array($_POST['brand_ids']) ? array_map('intval', $_POST['brand_ids']) : [];
                $ids = array_values(array_filter($ids, function ($v) { return $v > 0; }));
                if ($bulkAction === 'delete' && !empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $stmt = $pdo->prepare("DELETE FROM halimpay_operator_icons WHERE id IN ({$placeholders})");
                    $stmt->execute($ids);
                    $flashSuccess = count($ids) . ' brand berhasil dihapus.';
                } else {
                    $flashError = 'Pilih aksi bulk dan minimal 1 brand.';
                }
            } elseif ($act === 'delete_all_brands') {
                $activeView = 'brand';
                $pdo->exec("DELETE FROM halimpay_operator_icons");
                $flashSuccess = 'Semua brand berhasil dihapus.';
            }
        }

        $cfgRow = $pdo->query("SELECT * FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (is_array($cfgRow)) {
            $cfgData = array_merge($cfgData, $cfgRow);
            if (!empty($cfgData['logo_url'])) {
                $logoFile = (string)$cfgData['logo_url'];
            }
        }

        $categoryIcons = $pdo->query("SELECT * FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $operatorIcons = $pdo->query("SELECT * FROM halimpay_operator_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $totalUsers    = (int)$pdo->query("SELECT COUNT(*) FROM halimpay_users")->fetchColumn();
        $trxStats      = loadTransactionStats($pdo, $statsPeriod, $statsDate);
    } catch (Throwable $e) {
        $flashError = 'Kesalahan database: ' . $e->getMessage();
    }
}

// 5. Pengelompokan Layanan & Operator
$serviceLabels = [
    'pulsa'   => 'Pulsa',
    'data'    => 'Paket Data',
    'pln'     => 'Token PLN',
    'ewallet' => 'E-Wallet',
    'game'    => 'Game',
    'pasca'   => 'Tagihan Pascabayar',
];

foreach ($categoryIcons as $catRow) {
    $ck = strtolower(trim((string)(isset($catRow['cat_key']) ? $catRow['cat_key'] : '')));
    $ln = trim((string)(isset($catRow['label_name']) ? $catRow['label_name'] : ''));
    if ($ck !== '' && $ln !== '') {
        $serviceLabels[$ck] = $ln;
    }
}

$groupedOperators = [];
foreach ($serviceLabels as $ck => $label) {
    $groupedOperators[$ck] = [];
}

foreach ($operatorIcons as $op) {
    $ck = strtolower(trim((string)(isset($op['cat_key']) ? $op['cat_key'] : 'pulsa')));
    if ($ck === '') $ck = 'pulsa';
    if (!isset($groupedOperators[$ck])) $groupedOperators[$ck] = [];
    if (!isset($serviceLabels[$ck])) $serviceLabels[$ck] = strtoupper($ck);
    $groupedOperators[$ck][] = $op;
}

$providerOptions = [];
foreach ($operatorIcons as $op) {
    $prov = trim((string)(isset($op['prefixes']) ? $op['prefixes'] : ''));
    if ($prov !== '' && !in_array($prov, $providerOptions, true)) {
        $providerOptions[] = $prov;
    }
}
if (!in_array('Digiflazz', $providerOptions, true)) {
    array_unshift($providerOptions, 'Digiflazz');
}

$filteredBrands = array_values(array_filter($operatorIcons, function ($op) use ($brandSearch, $brandProvider) {
    $name = (string)(isset($op['display_name']) ? $op['display_name'] : '');
    $prov = (string)(isset($op['prefixes']) ? $op['prefixes'] : '');
    if ($brandSearch !== '' && stripos($name, $brandSearch) === false && stripos($prov, $brandSearch) === false) {
        return false;
    }
    if ($brandProvider !== '' && strcasecmp($prov, $brandProvider) !== 0) {
        return false;
    }
    return true;
}));
$totalFilteredBrands = count($filteredBrands);
$visibleBrands       = array_slice($filteredBrands, 0, $brandPerPage);

$activeKey = ($cfgData['api_mode'] === 'production')
    ? (trim((string)$cfgData['production_key']) !== '' ? trim((string)$cfgData['production_key']) : trim((string)$cfgData['api_key']))
    : (trim((string)$cfgData['api_key']) !== '' ? trim((string)$cfgData['api_key']) : trim((string)$cfgData['production_key']));
$hasApiCreds = (trim((string)$cfgData['username']) !== '' && $activeKey !== '');
$modeLabel   = strtoupper((string)$cfgData['api_mode']);

$serverBalance = [
    'ok'      => false,
    'deposit' => 0,
    'message' => 'Kredensial API belum lengkap',
];
if ($activeView === 'dashboard' && $hasApiCreds) {
    $serverBalance = fetchDigiflazzBalance($cfgData['username'], $activeKey);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Panel Admin — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    html { scroll-behavior: smooth; }
    body, button, input, select, textarea { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
    body { background: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-variant-numeric: tabular-nums; }

    /* Card Style & Hover Lift */
    .metric-card {
      position: relative;
      overflow: hidden;
      background: #ffffff;
      border-radius: 16px;
      border: 1px solid #e2e8f0;
      box-shadow: 0 4px 14px -10px rgba(15, 23, 42, 0.14);
      transition: transform 0.22s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.22s ease, border-color 0.22s ease;
    }
    .metric-card:hover {
      transform: translateY(-3px);
      box-shadow: 0 14px 28px -12px rgba(15, 23, 42, 0.18);
      border-color: #cbd5e1;
    }
    .metric-card::before {
      content: "";
      position: absolute;
      left: 0; top: 8px; bottom: 8px; width: 4px;
      border-radius: 0 999px 999px 0;
      background: var(--accent, #2563eb);
      transition: width 0.2s ease, top 0.2s ease, bottom 0.2s ease;
    }
    .metric-card:hover::before {
      width: 5px;
      top: 0; bottom: 0;
    }

    /* Animasi Entrance Fade Up */
    @keyframes fadeUp {
      from { opacity: 0; transform: translateY(14px) scale(0.98); }
      to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    .animate-in {
      opacity: 0;
      animation: fadeUp 0.42s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }
    .delay-1 { animation-delay: 0.04s; }
    .delay-2 { animation-delay: 0.08s; }
    .delay-3 { animation-delay: 0.12s; }
    .delay-4 { animation-delay: 0.16s; }
    .delay-5 { animation-delay: 0.20s; }
    .delay-6 { animation-delay: 0.24s; }
    .delay-7 { animation-delay: 0.28s; }
    .delay-8 { animation-delay: 0.32s; }
    .delay-9 { animation-delay: 0.36s; }
    .delay-10 { animation-delay: 0.40s; }

    /* Modal Pop */
    @keyframes modalPop {
      from { opacity: 0; transform: translateY(12px) scale(0.95); }
      to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    .modal-pop { animation: modalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards; }

    /* Dropdown & Sidebar */
    details.dd-box summary { list-style: none; }
    details.dd-box summary::-webkit-details-marker { display: none; }
    details.dd-box[open] > summary .chevron-icon { transform: rotate(180deg); }
    details.dd-box[open] > .dd-content { animation: fadeUp 0.24s ease forwards; }

    .sidebar-scroll::-webkit-scrollbar { width: 5px; }
    .sidebar-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }

    .btn-press { transition: transform 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease; }
    .btn-press:active { transform: scale(0.96); }
  </style>
</head>
<body class="min-h-screen overflow-x-hidden">

  <!-- Backdrop Mobile Drawer -->
  <div id="drawerBackdrop" onclick="closeAdminDrawer()" class="fixed inset-0 z-40 bg-slate-900/45 backdrop-blur-[2px] opacity-0 pointer-events-none transition-opacity duration-300 lg:hidden"></div>

  <div class="min-h-screen flex w-full">
    <!-- Sidebar Drawer -->
    <aside id="adminDrawer" aria-label="Navigasi Admin" class="fixed lg:sticky top-0 left-0 z-50 lg:z-20 h-screen w-64 shrink-0 bg-white border-r border-slate-200/90 shadow-2xl lg:shadow-none transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] flex flex-col">
      <div class="h-16 px-4 border-b border-slate-200/80 flex items-center justify-between gap-2 shrink-0">
        <a href="index.php" class="flex items-center gap-2.5 min-w-0 group">
          <img src="<?= htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8') ?>" alt="HalimPay" class="h-7 w-auto object-contain shrink-0 transition-transform duration-200 group-hover:scale-105" onerror="this.style.display='none'" />
          <span class="font-extrabold text-base tracking-tight leading-none whitespace-nowrap">
            <span class="text-emerald-800">Halim</span><span class="text-amber-500">Pay</span>
          </span>
        </a>
        <button type="button" onclick="closeAdminDrawer()" aria-label="Tutup menu" class="lg:hidden btn-press w-9 h-9 rounded-xl bg-slate-100 hover:bg-rose-50 hover:text-rose-600 text-slate-600 flex items-center justify-center transition">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
      </div>

      <nav class="flex-1 px-3 py-4 space-y-5 overflow-y-auto sidebar-scroll text-[13px]">
        <!-- MAIN -->
        <div>
          <p class="px-2.5 mb-2 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">MAIN</p>
          <div class="space-y-1">
            <a href="index.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-emerald-50 hover:text-emerald-700 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
              <span>Dashboard</span>
            </a>
            <a href="transaksi.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-slate-100 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
              <span>Transaksi</span>
            </a>
            <a href="saldoakun.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-slate-100 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
              <span>Saldo Akun</span>
            </a>
            <a href="settingqrs.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-slate-100 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/></svg>
              <span>Metode Pembayaran</span>
            </a>
          </div>
        </div>

        <!-- PRODUK -->
        <div>
          <p class="px-2.5 mb-2 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">PRODUK</p>
          <details class="dd-box" open>
            <summary class="btn-press cursor-pointer select-none flex items-center justify-between px-3 py-2.5 rounded-xl <?= $activeView === 'brand' ? 'bg-indigo-50 text-indigo-700 font-bold' : 'text-slate-700 hover:bg-slate-100 font-semibold' ?> transition">
              <span class="flex items-center gap-2.5">
                <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                <span>Produk</span>
              </span>
              <svg class="chevron-icon w-3.5 h-3.5 text-slate-400 transition-transform duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 9l-7 7-7-7"/></svg>
            </summary>
            <div class="dd-content mt-1 ml-5 pl-3 border-l-2 border-slate-200 space-y-0.5 text-xs">
              <a href="<?= htmlspecialchars($productMenuRoutes['kategori'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Kategori</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['brand'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg <?= $activeView === 'brand' ? 'text-indigo-700 bg-indigo-50/70 font-bold' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium' ?> transition">Brand</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['tipe'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Tipe</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['produk'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Produk / Service</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['paket'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Paket</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['flashsale'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Flashsale</a>
              <a href="<?= htmlspecialchars($productMenuRoutes['voucher'], ENT_QUOTES, 'UTF-8') ?>" class="block py-1.5 px-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 font-medium transition">Voucher</a>
            </div>
          </details>
        </div>

        <!-- KONTEN & HERO -->
        <div>
          <p class="px-2.5 mb-2 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">KONTEN &amp; HERO</p>
          <div class="space-y-1">
            <a href="heroBerita.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-slate-100 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"/></svg>
              <span>Hero Berita</span>
            </a>
            <a href="heroiklan.php" class="btn-press flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-slate-700 hover:bg-slate-100 font-semibold transition">
              <svg class="w-4 h-4 shrink-0 opacity-75" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              <span>Hero Iklan</span>
            </a>
          </div>
        </div>
      </nav>

      <div class="p-3.5 border-t border-slate-200/80 bg-slate-50/80 shrink-0">
        <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Admin Aktif</p>
        <p class="text-xs font-extrabold text-slate-800 truncate mt-0.5"><?= htmlspecialchars($sessName, ENT_QUOTES, 'UTF-8') ?></p>
        <p class="font-mono-num text-[11px] font-bold mt-0.5 <?= $cfgData['api_mode'] === 'production' ? 'text-emerald-600' : 'text-rose-500' ?>">Mode: <?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
    </aside>

    <!-- Konten Utama -->
    <div class="flex-1 min-w-0 flex flex-col">
      <header class="sticky top-0 z-30 bg-white/90 backdrop-blur-md border-b border-slate-200/80 shadow-xs">
        <div class="w-full max-w-6xl mx-auto px-3 sm:px-6 h-16 flex items-center justify-between gap-3">
          <div class="flex items-center gap-3 min-w-0">
            <!-- Tombol Hamburger Rapi & Tidak Tertutup -->
            <button type="button" id="btnOpenDrawer" onclick="openAdminDrawer()" aria-label="Buka menu navigasi" aria-controls="adminDrawer" aria-expanded="false" class="lg:hidden btn-press w-10 h-10 rounded-xl bg-slate-100 hover:bg-emerald-50 hover:text-emerald-700 hover:border-emerald-200 text-slate-800 border border-slate-200 flex items-center justify-center shrink-0 transition">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div class="min-w-0">
              <h1 class="text-sm sm:text-base font-extrabold text-slate-900 truncate"><?= $activeView === 'brand' ? 'Brand' : 'Panel Admin' ?></h1>
              <p class="text-[11px] text-slate-500 truncate hidden sm:block"><?= $activeView === 'brand' ? 'HalimPay › Produk › Brand' : 'HalimPay › Main › Ringkasan' ?></p>
            </div>
          </div>

          <div class="flex items-center gap-2 shrink-0">
            <button type="button" id="btnSyncServer" onclick="syncPricesFromServer()" <?= $hasApiCreds ? '' : 'disabled' ?> class="btn-press hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-[11px] font-bold border transition <?= $hasApiCreds ? 'bg-slate-900 hover:bg-slate-800 text-white border-slate-900' : 'bg-slate-100 text-slate-400 border-slate-200 cursor-not-allowed' ?>">
              <span id="btnSyncServerLabel">Sync API</span>
            </button>
            <span class="font-mono-num text-[11px] font-bold px-2.5 py-1.5 rounded-xl <?= $cfgData['api_mode'] === 'production' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-600 border border-rose-200' ?>">
              <?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?>
            </span>
          </div>
        </div>
      </header>

      <main class="w-full max-w-6xl mx-auto px-3 sm:px-6 pt-4 sm:pt-6 pb-12 space-y-4 sm:space-y-6">
        <?php if ($flashSuccess !== ''): ?>
          <div class="animate-in metric-card p-3.5 sm:p-4 pl-5 sm:pl-6 text-xs font-bold text-emerald-800" style="--accent: #10b981;"><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($flashError !== ''): ?>
          <div class="animate-in metric-card p-3.5 sm:p-4 pl-5 sm:pl-6 text-xs font-bold text-rose-800" style="--accent: #f43f5e;"><?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <div id="syncAlertBox" class="hidden animate-in metric-card p-3.5 sm:p-4 pl-5 sm:pl-6 text-xs font-bold text-amber-900" style="--accent: #f59e0b;"></div>

        <?php if ($activeView === 'brand'): ?>
          <section class="animate-in bg-white rounded-2xl border border-slate-200 shadow-sm p-4 sm:p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Daftar Brand</h2>
                <p class="text-xs text-slate-500">Kelola brand produk &amp; provider Digiflazz / penyedia tersimpan.</p>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="document.getElementById('modalAddBrand').classList.remove('hidden')" class="btn-press px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold">+ Tambah Brand</button>
                <button type="button" onclick="syncPricesFromServer()" class="btn-press px-3.5 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-bold">Get Brand</button>
                <form method="post" class="inline" onsubmit="return confirm('Hapus semua brand?');">
                  <input type="hidden" name="admin_action" value="delete_all_brands" />
                  <button type="submit" class="btn-press px-3.5 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-xs font-bold">Hapus Semua</button>
                </form>
              </div>
            </div>

            <form method="get" class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-center">
              <input type="hidden" name="view" value="brand" />
              <div class="sm:col-span-4 relative">
                <input type="text" name="search" value="<?= htmlspecialchars($brandSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari nama brand..." class="w-full text-xs bg-white border border-slate-300 rounded-xl px-3 py-2.5 pr-8 focus:outline-none focus:border-indigo-500" />
                <?php if ($brandSearch !== ''): ?><a href="paneladmin.php?view=brand" class="absolute right-2.5 top-2.5 text-slate-400 hover:text-slate-700 text-xs font-bold">&times;</a><?php endif; ?>
              </div>
              <select name="provider" class="sm:col-span-3 text-xs bg-white border border-slate-300 rounded-xl px-3 py-2.5">
                <option value="">Semua Provider</option>
                <?php foreach ($providerOptions as $prov): ?>
                  <option value="<?= htmlspecialchars($prov, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($brandProvider, $prov) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($prov, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
              </select>
              <select name="per_page" class="sm:col-span-2 text-xs bg-white border border-slate-300 rounded-xl px-3 py-2.5">
                <?php foreach ([10, 25, 50, 100] as $pp): ?><option value="<?= $pp ?>" <?= $brandPerPage === $pp ? 'selected' : '' ?>><?= $pp ?></option><?php endforeach; ?>
              </select>
              <select name="bulk_action" form="bulkBrandForm" class="sm:col-span-2 text-xs bg-white border border-slate-300 rounded-xl px-3 py-2.5">
                <option value="">Bulk Action</option>
                <option value="delete">Hapus Terpilih</option>
              </select>
              <button type="submit" class="btn-press sm:col-span-1 py-2.5 px-3 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold">Filter</button>
            </form>

            <form id="bulkBrandForm" method="post">
              <input type="hidden" name="admin_action" value="bulk_brand" />
              <div class="overflow-x-auto border border-slate-200 rounded-xl">
                <table class="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr class="bg-slate-50 border-b border-slate-200 text-slate-500">
                      <th class="py-3 px-3 w-10"><input type="checkbox" onclick="document.querySelectorAll('.brand-chk').forEach(c => c.checked = this.checked)" /></th>
                      <th class="py-3 px-3 font-bold">Nama Brand</th>
                      <th class="py-3 px-3 font-bold">Provider</th>
                      <th class="py-3 px-3 font-bold text-right">Aksi</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-slate-100 bg-white">
                    <?php if (empty($visibleBrands)): ?>
                      <tr><td colspan="4" class="py-6 text-center text-slate-400">Tidak ada brand yang cocok dengan filter.</td></tr>
                    <?php else: ?>
                      <?php foreach ($visibleBrands as $br): ?>
                        <tr class="hover:bg-slate-50/80 transition">
                          <td class="py-3 px-3"><input type="checkbox" name="brand_ids[]" value="<?= (int)$br['id'] ?>" class="brand-chk" /></td>
                          <td class="py-3 px-3 font-semibold text-slate-800"><?= htmlspecialchars((string)$br['display_name'], ENT_QUOTES, 'UTF-8') ?></td>
                          <td class="py-3 px-3"><span class="inline-flex items-center px-2 py-0.5 rounded-md bg-sky-500 text-white text-[11px] font-bold"><?= htmlspecialchars((string)($br['prefixes'] !== '' ? $br['prefixes'] : 'Digiflazz'), ENT_QUOTES, 'UTF-8') ?></span></td>
                          <td class="py-3 px-3 text-right">
                            <button type="button" onclick="deleteSingleBrand(<?= (int)$br['id'] ?>)" aria-label="Hapus brand" class="btn-press inline-flex items-center justify-center w-7 h-7 rounded-lg bg-rose-500 hover:bg-rose-600 text-white">
                              <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </button>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </form>
            <p class="text-xs text-slate-500">Menampilkan <?= count($visibleBrands) ?> dari <?= $totalFilteredBrands ?> data.</p>
          </section>

          <form id="deleteSingleBrandForm" method="post" class="hidden">
            <input type="hidden" name="admin_action" value="delete_operator" />
            <input type="hidden" name="op_id" id="singleBrandId" value="0" />
          </form>

          <div id="modalAddBrand" class="hidden fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4">
            <div class="modal-pop bg-white rounded-2xl border border-slate-200 max-w-md w-full p-5 space-y-4 shadow-2xl">
              <div class="flex items-center justify-between">
                <h3 class="text-sm font-extrabold text-slate-900">Tambah Brand</h3>
                <button type="button" onclick="document.getElementById('modalAddBrand').classList.add('hidden')" class="text-slate-400 hover:text-slate-700 font-bold text-lg">&times;</button>
              </div>
              <form method="post" class="space-y-3">
                <input type="hidden" name="admin_action" value="add_brand" />
                <div>
                  <label class="block text-xs font-bold text-slate-600 mb-1">Kategori Layanan</label>
                  <select name="op_cat_key" class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5">
                    <?php foreach ($serviceLabels as $ck => $label): ?><option value="<?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-bold text-slate-600 mb-1">Nama Brand</label>
                  <input type="text" name="display_name" required placeholder="Contoh: Telkomsel" class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
                </div>
                <div>
                  <label class="block text-xs font-bold text-slate-600 mb-1">Provider</label>
                  <input type="text" name="provider_name" value="Digiflazz" class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
                </div>
                <div class="flex justify-end gap-2 pt-2">
                  <button type="button" onclick="document.getElementById('modalAddBrand').classList.add('hidden')" class="btn-press px-3.5 py-2 rounded-xl bg-slate-100 text-xs font-bold text-slate-700">Batal</button>
                  <button type="submit" class="btn-press px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold">Simpan</button>
                </div>
              </form>
            </div>
          </div>
        <?php else: ?>
          <!-- Bar Filter Tanggal Box Statistik -->
          <div class="animate-in bg-white rounded-2xl border border-slate-200 shadow-sm p-3 sm:p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
              <span class="text-[11px] font-extrabold uppercase tracking-wider text-slate-400 mr-1">Filter:</span>
              <a href="paneladmin.php?period=today" class="btn-press px-3 py-1.5 rounded-xl text-xs font-bold <?= $statsPeriod === 'today' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' ?>">Hari Ini</a>
              <a href="paneladmin.php?period=yesterday" class="btn-press px-3 py-1.5 rounded-xl text-xs font-bold <?= $statsPeriod === 'yesterday' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' ?>">Kemarin</a>
              <a href="paneladmin.php?period=7days" class="btn-press px-3 py-1.5 rounded-xl text-xs font-bold <?= $statsPeriod === '7days' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' ?>">7 Hari</a>
              <a href="paneladmin.php?period=all" class="btn-press px-3 py-1.5 rounded-xl text-xs font-bold <?= $statsPeriod === 'all' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' ?>">Semua</a>
            </div>
            <form method="get" class="flex items-center gap-2">
              <input type="hidden" name="period" value="custom" />
              <input type="date" name="date" value="<?= htmlspecialchars($statsDate, ENT_QUOTES, 'UTF-8') ?>" class="text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-1.5 text-slate-700" />
              <button type="submit" class="btn-press px-3.5 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">Tampilkan</button>
            </form>
          </div>

          <section class="grid grid-cols-2 lg:grid-cols-3 gap-2.5 sm:gap-4">
            <div class="animate-in delay-1 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: <?= $serverBalance['ok'] ? '#0d9488' : '#f43f5e' ?>;">
              <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">SALDO SERVER</p>
                <p class="font-mono-num text-sm sm:text-xl font-extrabold <?= $serverBalance['ok'] ? 'text-teal-600' : 'text-rose-500' ?> mt-1.5 sm:mt-2.5 truncate">
                  <?= $serverBalance['ok'] ? 'Rp ' . number_format((int)$serverBalance['deposit'], 0, ',', '.') : 'Tidak tersedia' ?>
                </p>
                <p class="text-[10px] sm:text-xs text-slate-500 mt-1 truncate"><?= htmlspecialchars((string)$serverBalance['message'], ENT_QUOTES, 'UTF-8') ?></p>
              </div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl <?= $serverBalance['ok'] ? 'bg-teal-50 text-teal-600' : 'bg-rose-50 text-rose-500' ?> flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">SLD</div>
            </div>

            <div class="animate-in delay-2 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #10b981;">
              <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">TOTAL PENDAPATAN</p>
                <p class="font-mono-num text-sm sm:text-xl font-extrabold text-emerald-600 mt-1.5 sm:mt-2.5 truncate">Rp <?= number_format((int)$trxStats['total_pendapatan'], 0, ',', '.') ?></p>
                <p class="text-[10px] sm:text-xs text-slate-500 mt-1 truncate"><?= htmlspecialchars($activePeriodLabel, ENT_QUOTES, 'UTF-8') ?></p>
              </div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">Rp</div>
            </div>

            <div class="animate-in delay-3 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #0ea5e9;">
              <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">TOTAL TRANSAKSI</p>
                <p class="font-mono-num text-sm sm:text-xl font-extrabold text-sky-600 mt-1.5 sm:mt-2.5 truncate"><?= number_format((int)$trxStats['total_transaksi'], 0, ',', '.') ?> Trx</p>
                <p class="text-[10px] sm:text-xs text-slate-500 mt-1 truncate"><?= htmlspecialchars($activePeriodLabel, ENT_QUOTES, 'UTF-8') ?></p>
              </div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">TRX</div>
            </div>

            <div class="animate-in delay-4 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #f43f5e;">
              <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">TOTAL MODAL</p>
                <p class="font-mono-num text-sm sm:text-xl font-extrabold text-rose-500 mt-1.5 sm:mt-2.5 truncate">Rp <?= number_format((int)$trxStats['total_modal'], 0, ',', '.') ?></p>
                <p class="text-[10px] sm:text-xs text-slate-500 mt-1 truncate"><?= htmlspecialchars($activePeriodLabel, ENT_QUOTES, 'UTF-8') ?></p>
              </div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-rose-50 text-rose-500 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">MDL</div>
            </div>

            <div class="animate-in delay-5 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #6366f1;">
              <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">TOTAL JUAL</p>
                <p class="font-mono-num text-sm sm:text-xl font-extrabold text-indigo-600 mt-1.5 sm:mt-2.5 truncate">Rp <?= number_format((int)$trxStats['total_jual'], 0, ',', '.') ?></p>
                <p class="text-[10px] sm:text-xs text-slate-500 mt-1 truncate"><?= htmlspecialchars($activePeriodLabel, ENT_QUOTES, 'UTF-8') ?></p>
              </div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">JUAL</div>
            </div>

            <div class="animate-in delay-6 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #8b5cf6;">
              <div class="min-w-0"><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">ADMIN AKTIF</p><p class="text-sm sm:text-xl font-extrabold text-violet-600 mt-1.5 sm:mt-2.5 truncate"><?= htmlspecialchars($sessName, ENT_QUOTES, 'UTF-8') ?></p><p class="text-[10px] sm:text-xs text-slate-500 mt-1">Sesi login aktif</p></div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">ADM</div>
            </div>

            <div class="animate-in delay-7 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #f59e0b;">
              <div class="min-w-0"><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">MARGIN AKTIF</p><p class="font-mono-num text-sm sm:text-xl font-extrabold text-amber-500 mt-1.5 sm:mt-2.5 truncate">Rp <?= number_format((int)$cfgData['margin'], 0, ',', '.') ?></p><p class="text-[10px] sm:text-xs text-slate-500 mt-1">Margin default per item</p></div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-amber-50 text-amber-500 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">MRG</div>
            </div>

            <div class="animate-in delay-8 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: <?= $cfgData['api_mode'] === 'production' ? '#10b981' : '#f43f5e' ?>;">
              <div class="min-w-0"><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">MODE API</p><p class="font-mono-num text-sm sm:text-xl font-extrabold <?= $cfgData['api_mode'] === 'production' ? 'text-emerald-600' : 'text-rose-500' ?> mt-1.5 sm:mt-2.5 truncate"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></p><p class="text-[10px] sm:text-xs text-slate-500 mt-1"><?= $hasApiCreds ? 'Kredensial siap' : 'Belum lengkap' ?></p></div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl <?= $cfgData['api_mode'] === 'production' ? 'bg-emerald-50 text-emerald-600' : 'bg-rose-50 text-rose-500' ?> flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">API</div>
            </div>

            <div class="animate-in delay-9 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2" style="--accent: #0ea5e9;">
              <div class="min-w-0"><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">TOTAL USER</p><p class="font-mono-num text-sm sm:text-xl font-extrabold text-sky-600 mt-1.5 sm:mt-2.5 truncate"><?= number_format($totalUsers, 0, ',', '.') ?> User</p><p class="text-[10px] sm:text-xs text-slate-500 mt-1">Akun terdaftar</p></div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">USR</div>
            </div>

            <a href="brand.php" class="animate-in delay-10 metric-card p-3.5 sm:p-5 pl-4 sm:pl-6 flex items-start justify-between gap-2 hover:border-emerald-300" style="--accent: #10b981;">
              <div class="min-w-0"><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">PENYEDIA</p><p class="font-mono-num text-sm sm:text-xl font-extrabold text-emerald-600 mt-1.5 sm:mt-2.5 truncate"><?= count($operatorIcons) ?> Item</p><p class="text-[10px] sm:text-xs text-slate-500 mt-1">Kelola daftar brand</p></div>
              <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0 font-mono-num font-bold text-[10px] sm:text-xs">OPR</div>
            </a>
          </section>

          <section id="sec-config" class="animate-in delay-6 metric-card p-4 sm:p-5 pl-5 sm:pl-6 space-y-4" style="--accent: #10b981;">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
              <div><p class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">KONFIGURASI CEPAT</p><h2 class="text-sm sm:text-base font-extrabold text-slate-900 mt-0.5">Margin &amp; Mode API</h2></div>
              <span class="font-mono-num text-[11px] font-bold px-2.5 py-1 rounded-xl bg-slate-100 text-slate-700"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <form method="post" class="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4 items-end">
              <input type="hidden" name="admin_action" value="save_quick_config" />
              <div><label class="block text-xs font-bold text-slate-600 mb-1.5">Margin Keuntungan (Rp)</label><input type="number" name="margin" value="<?= (int)$cfgData['margin'] ?>" class="w-full font-mono-num text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-emerald-500" /></div>
              <div><label class="block text-xs font-bold text-slate-600 mb-1.5">Mode API</label><select name="api_mode" class="w-full text-sm font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-emerald-500"><option value="development" <?= $cfgData['api_mode'] === 'development' ? 'selected' : '' ?>>Development</option><option value="production" <?= $cfgData['api_mode'] === 'production' ? 'selected' : '' ?>>Production</option></select></div>
              <button type="submit" class="btn-press w-full py-2.5 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold shadow-sm">Simpan Pengaturan</button>
            </form>
          </section>

          <section id="sec-operators" class="animate-in delay-7 metric-card p-4 sm:p-5 pl-5 sm:pl-6" style="--accent: #0ea5e9;">
            <details id="operatorsDetails" class="dd-box" <?= $openOperatorDropdown ? 'open' : '' ?>>
              <summary class="cursor-pointer select-none flex flex-col items-center justify-center text-center py-1 rounded-xl hover:bg-slate-50/80 transition">
                <span class="text-[10px] sm:text-[11px] font-extrabold tracking-wider text-slate-500 uppercase">MANAJEMEN PENYEDIA</span>
                <span class="mt-1 inline-flex items-center justify-center gap-2 text-sm sm:text-base font-extrabold text-slate-900">
                  <span>Daftar Penyedia / Operator</span>
                  <span class="font-mono-num text-[11px] font-bold px-2 py-0.5 rounded-full bg-sky-50 text-sky-700 border border-sky-200"><?= count($operatorIcons) ?></span>
                  <svg class="chevron-icon w-4 h-4 text-slate-500 transition-transform duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 9l-7 7-7-7"/></svg>
                </span>
              </summary>

              <div class="dd-content pt-4 mt-3 border-t border-slate-100 space-y-4">
                <form method="post" class="grid grid-cols-1 sm:grid-cols-5 gap-3">
                  <input type="hidden" name="admin_action" value="save_operator" />
                  <select name="op_cat_key" class="text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5">
                    <?php foreach ($serviceLabels as $ck => $label): ?><option value="<?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?>" <?= $openCategoryKey === $ck ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                  </select>
                  <input type="text" name="display_name" required placeholder="Nama Penyedia (mis. by.U)" class="text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
                  <input type="text" name="prefixes" placeholder="Prefix (mis. 0851,0852)" class="font-mono-num text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
                  <input type="text" name="op_icon_path" placeholder="Emoji atau path gambar" class="text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
                  <button type="submit" class="btn-press py-2.5 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">+ Tambah Penyedia</button>
                </form>

                <div class="space-y-2.5">
                  <?php foreach ($groupedOperators as $ck => $items): ?>
                    <?php $catTitle = isset($serviceLabels[$ck]) ? $serviceLabels[$ck] : strtoupper($ck); $isCatOpen = ($openCategoryKey !== '' && $openCategoryKey === $ck); ?>
                    <details class="dd-box rounded-2xl border border-slate-200/90 bg-slate-50/60 overflow-hidden" <?= $isCatOpen ? 'open' : '' ?>>
                      <summary class="cursor-pointer select-none px-4 py-3 flex items-center justify-between gap-2 hover:bg-slate-100/70 transition">
                        <div class="flex items-center gap-2 min-w-0">
                          <span class="text-xs sm:text-sm font-extrabold text-slate-800 truncate"><?= htmlspecialchars($catTitle, ENT_QUOTES, 'UTF-8') ?></span>
                          <span class="font-mono-num text-[10px] font-bold uppercase px-2 py-0.5 rounded-md bg-white text-slate-500 border border-slate-200"><?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                          <span class="font-mono-num text-[11px] font-bold px-2.5 py-0.5 rounded-full <?= count($items) > 0 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-200/70 text-slate-600' ?>"><?= count($items) ?> item</span>
                          <svg class="chevron-icon w-4 h-4 text-slate-500 transition-transform duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 9l-7 7-7-7"/></svg>
                        </div>
                      </summary>
                      <div class="dd-content px-3 sm:px-4 pb-3.5 pt-2 bg-white border-t border-slate-200/70">
                        <div class="overflow-x-auto">
                          <table class="w-full text-left text-xs border-collapse">
                            <thead><tr class="border-b border-slate-200 text-slate-500 uppercase"><th class="py-2 pr-3">Nama</th><th class="py-2 pr-3">Prefix</th><th class="py-2 pr-3">Ikon</th><th class="py-2 text-right">Aksi</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                              <?php if (empty($items)): ?>
                                <tr><td colspan="4" class="py-3.5 text-center text-slate-400">Belum ada penyedia untuk layanan <?= htmlspecialchars($catTitle, ENT_QUOTES, 'UTF-8') ?>.</td></tr>
                              <?php else: ?>
                                <?php foreach ($items as $op): ?>
                                  <tr class="hover:bg-slate-50/70 transition">
                                    <td class="py-2.5 pr-3 font-bold text-slate-900"><?= htmlspecialchars((string)$op['display_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="py-2.5 pr-3 font-mono-num text-slate-600"><?= htmlspecialchars((string)$op['prefixes'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="py-2.5 pr-3"><?= htmlspecialchars((string)$op['icon_path'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="py-2.5 text-right">
                                      <form method="post" class="inline" onsubmit="return confirm('Hapus penyedia ini?');">
                                        <input type="hidden" name="admin_action" value="delete_operator" />
                                        <input type="hidden" name="op_id" value="<?= (int)$op['id'] ?>" />
                                        <button type="submit" class="text-rose-600 hover:underline font-semibold">Hapus</button>
                                      </form>
                                    </td>
                                  </tr>
                                <?php endforeach; ?>
                              <?php endif; ?>
                            </tbody>
                          </table>
                        </div>
                      </div>
                    </details>
                  <?php endforeach; ?>
                </div>
              </div>
            </details>
          </section>
        <?php endif; ?>
      </main>
    </div>
  </div>

  <script>
    function openAdminDrawer() {
      const drawer = document.getElementById('adminDrawer');
      const backdrop = document.getElementById('drawerBackdrop');
      const btn = document.getElementById('btnOpenDrawer');
      if (!drawer || !backdrop) return;
      drawer.classList.remove('-translate-x-full');
      backdrop.classList.remove('opacity-0', 'pointer-events-none');
      if (btn) btn.setAttribute('aria-expanded', 'true');
      document.body.style.overflow = 'hidden';
    }

    function closeAdminDrawer() {
      const drawer = document.getElementById('adminDrawer');
      const backdrop = document.getElementById('drawerBackdrop');
      const btn = document.getElementById('btnOpenDrawer');
      if (!drawer || !backdrop) return;
      drawer.classList.add('-translate-x-full');
      backdrop.classList.add('opacity-0', 'pointer-events-none');
      if (btn) btn.setAttribute('aria-expanded', 'false');
      document.body.style.overflow = '';
    }

    function deleteSingleBrand(id) {
      if (!confirm('Hapus brand ini?')) return;
      document.getElementById('singleBrandId').value = String(id);
      document.getElementById('deleteSingleBrandForm').submit();
    }

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeAdminDrawer();
        const modal = document.getElementById('modalAddBrand');
        if (modal) modal.classList.add('hidden');
      }
    });

    async function syncPricesFromServer() {
      const btn = document.getElementById('btnSyncServer');
      const label = document.getElementById('btnSyncServerLabel');
      const box = document.getElementById('syncAlertBox');
      if (btn && btn.disabled) return;
      if (btn) btn.disabled = true;
      const prevText = label ? label.textContent : 'Sync API';
      if (label) label.textContent = 'Menyinkronkan...';
      try {
        const res = await fetch('api.php?action=pricelist&force=1', { cache: 'no-store' });
        const data = await res.json();
        closeAdminDrawer();
        box.classList.remove('hidden');
        if (!res.ok || !data.status) {
          box.textContent = 'Gagal sync: ' + (data.message || 'Kesalahan server');
        } else {
          box.textContent = 'Sinkronisasi API selesai. Memuat ulang halaman...';
          setTimeout(() => window.location.reload(), 800);
        }
      } catch (err) {
        closeAdminDrawer();
        box.classList.remove('hidden');
        box.textContent = 'Error sinkronisasi: ' + err.message;
      } finally {
        if (btn) btn.disabled = false;
        if (label) label.textContent = prevText;
      }
    }
  </script>
</body>
</html>
