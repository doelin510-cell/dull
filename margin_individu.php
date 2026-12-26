<?php
// margin_individu.php - Pengaturan Margin Bertingkat per Kategori (Dropdown) HalimPay (Khusus Admin, PHP 7.x)
ini_set('display_errors', '0');
error_reporting(E_ALL);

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

$dbReadyFlag = !empty($dbReady);
$sessUid     = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole    = strtolower(trim(isset($_SESSION['halimpay_user_role']) ? (string)$_SESSION['halimpay_user_role'] : ''));
$sessName    = trim(isset($_SESSION['halimpay_user_name']) ? (string)$_SESSION['halimpay_user_name'] : '');
$currentUser = null;

if ($dbReadyFlag && ($pdo instanceof PDO) && $sessUid > 0) {
    try {
        $uStmt = $pdo->prepare("SELECT id, name, identifier, role FROM halimpay_users WHERE id = :id LIMIT 1");
        $uStmt->execute([':id' => $sessUid]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            $dbRole = strtolower(trim(isset($uRow['role']) ? (string)$uRow['role'] : ''));
            if ($dbRole === '' && $sessRole !== '') $uRow['role'] = $sessRole;
            $currentUser = $uRow;
        } elseif ($sessName !== '' || $sessRole !== '') {
            $currentUser = [
                'id'   => $sessUid,
                'name' => $sessName !== '' ? $sessName : 'Member',
                'role' => $sessRole !== '' ? $sessRole : 'user'
            ];
        }
    } catch (Throwable $e) {
        $currentUser = null;
    }
}

$resolvedRole = strtolower(trim(is_array($currentUser) && !empty($currentUser['role']) ? (string)$currentUser['role'] : $sessRole));
$isAdmin      = ($sessUid > 0 && $resolvedRole === 'admin');

if (!$isAdmin) {
    $_SESSION['halimpay_login_notice'] = 'Halaman Margin Individu khusus untuk Admin.';
    $_SESSION['halimpay_redirect_after_login'] = 'margin_individu.php';
    header('Location: login-daftar.php?notice=admin_only');
    exit;
}

if (empty($_SESSION['halimpay_csrf_token'])) {
    $_SESSION['halimpay_csrf_token'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['halimpay_csrf_token'];

function getTableCols(PDO $pdo, $tableName)
{
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$tableName);
    if ($safeTable === '') return [];
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$safeTable}`");
    $cols = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['Field'])) $cols[strtolower((string)$row['Field'])] = true;
    }
    return $cols;
}

function normalizeRoundStep($step)
{
    $s = (int)$step;
    return in_array($s, [0, 500, 1000], true) ? $s : 0;
}

function ensureMarginSchema(PDO $pdo)
{
    if ((bool)$pdo->query("SHOW TABLES LIKE 'digiflazz_config'")->fetchColumn()) {
        $cols = getTableCols($pdo, 'digiflazz_config');
        if (!isset($cols['margin_enabled'])) {
            $pdo->exec("ALTER TABLE digiflazz_config ADD COLUMN margin_enabled TINYINT(1) NOT NULL DEFAULT 1");
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_category_margins (
            cat_key VARCHAR(64) NOT NULL PRIMARY KEY,
            margin_value INT NOT NULL DEFAULT 0,
            tier_low INT NOT NULL DEFAULT 800,
            tier_mid INT NOT NULL DEFAULT 1200,
            tier_high INT NOT NULL DEFAULT 2000,
            round_step INT NOT NULL DEFAULT 500,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Tambah kolom tier jika tabel sudah ada dari versi lama
    $cmCols = getTableCols($pdo, 'halimpay_category_margins');
    if (!isset($cmCols['tier_low'])) {
        $pdo->exec("ALTER TABLE halimpay_category_margins ADD COLUMN tier_low INT NOT NULL DEFAULT 800");
    }
    if (!isset($cmCols['tier_mid'])) {
        $pdo->exec("ALTER TABLE halimpay_category_margins ADD COLUMN tier_mid INT NOT NULL DEFAULT 1200");
    }
    if (!isset($cmCols['tier_high'])) {
        $pdo->exec("ALTER TABLE halimpay_category_margins ADD COLUMN tier_high INT NOT NULL DEFAULT 2000");
    }
    if (!isset($cmCols['round_step'])) {
        $pdo->exec("ALTER TABLE halimpay_category_margins ADD COLUMN round_step INT NOT NULL DEFAULT 500");
    }
}

/**
 * Hitung ulang harga produk berdasarkan mode:
 * - Global: semua produk pakai margin global flat
 * - Individu: pakai tier (<10rb, 10rb-30rb, >30rb) & round_step milik masing-masing kategori
 * Jika $onlyCatKey diisi, HANYA produk di kategori tersebut yang di-update.
 */
function recalculatePricesByMode(PDO $pdo, $globalMarginEnabled, $globalMarginRaw, array $catRules, $onlyCatKey = '')
{
    if (!(bool)$pdo->query("SHOW TABLES LIKE 'halimpay_products'")->fetchColumn()) return 0;
    $cols      = getTableCols($pdo, 'halimpay_products');
    $hasBase   = isset($cols['base_price']);
    $hasCustom = isset($cols['admin_margin']);
    $hasSell   = isset($cols['sell_price']);
    $hasPrice  = isset($cols['price']);
    $hasCatKey = isset($cols['cat_key']);
    if (!$hasBase || (!$hasSell && !$hasPrice)) return 0;

    $onlyCatKey   = strtolower(trim((string)$onlyCatKey));
    $selectFields = "id, base_price" . ($hasCatKey ? ", cat_key" : "");

    if ($onlyCatKey !== '' && $hasCatKey) {
        $selStmt = $pdo->prepare("SELECT {$selectFields} FROM halimpay_products WHERE LOWER(TRIM(COALESCE(cat_key, ''))) = :ck");
        $selStmt->execute([':ck' => $onlyCatKey]);
        $rows = $selStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = $pdo->query("SELECT {$selectFields} FROM halimpay_products")->fetchAll(PDO::FETCH_ASSOC);
    }

    $sets = [];
    if ($hasSell)   $sets[] = "sell_price = :val";
    if ($hasPrice)  $sets[] = "price = :val";
    if ($hasCustom) $sets[] = "admin_margin = :m";
    $upd = $pdo->prepare("UPDATE halimpay_products SET " . implode(', ', $sets) . " WHERE id = :id");

    $updated = 0;
    foreach ($rows as $row) {
        $base = max(0, (int)$row['base_price']);
        if ($base <= 0) continue;

        $ck = $hasCatKey ? strtolower(trim((string)$row['cat_key'])) : 'pulsa';

        if ($globalMarginEnabled) {
            $appliedMargin = (int)$globalMarginRaw;
            $sellVal       = max(0, $base + $appliedMargin);
            $dbCustomVal   = null;
        } else {
            $rule      = isset($catRules[$ck]) ? $catRules[$ck] : ['tier_low' => 800, 'tier_mid' => 1200, 'tier_high' => 2000, 'round_step' => 500];
            $tierLow   = (int)$rule['tier_low'];
            $tierMid   = (int)$rule['tier_mid'];
            $tierHigh  = (int)$rule['tier_high'];
            $roundStep = normalizeRoundStep($rule['round_step']);

            if ($base < 10000) {
                $appliedMargin = $tierLow;
            } elseif ($base <= 30000) {
                $appliedMargin = $tierMid;
            } else {
                $appliedMargin = $tierHigh;
            }

            $rawTarget = max(0, $base + $appliedMargin);
            if ($roundStep > 0 && $rawTarget > 0) {
                $sellVal = (int)(ceil($rawTarget / $roundStep) * $roundStep);
            } else {
                $sellVal = $rawTarget;
            }
            $dbCustomVal = $sellVal - $base;
        }

        $params = [':val' => $sellVal, ':id' => (int)$row['id']];
        if ($hasCustom) $params[':m'] = $dbCustomVal;
        $upd->execute($params);
        $updated++;
    }
    return $updated;
}

$apiMode             = 'development';
$globalMarginRaw     = 0;
$globalMarginEnabled = true;
$actionAlert         = null;

$categoriesList = [
    ['id' => 'pulsa',   'name' => 'Pulsa',      'icon' => '📱'],
    ['id' => 'data',    'name' => 'Paket Data', 'icon' => '🌐'],
    ['id' => 'pln',     'name' => 'Token PLN',  'icon' => '⚡'],
    ['id' => 'ewallet', 'name' => 'E-Wallet',   'icon' => '💳'],
    ['id' => 'game',    'name' => 'Game',       'icon' => '🎮'],
    ['id' => 'pasca',   'name' => 'Tagihan',    'icon' => '🧾'],
];

$catRules  = [];
$catCounts = [];
$selectedCat = isset($_GET['cat']) ? strtolower(trim((string)$_GET['cat'])) : 'pulsa';

if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        ensureMarginSchema($pdo);

        if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_icons'")->fetchColumn()) {
            $rows = $pdo->query("SELECT cat_key, label_name, icon_path FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $seen = [];
            foreach ($categoriesList as $c) {
                $seen[strtolower($c['id'])] = true;
            }
            foreach ($rows as $r) {
                $k = strtolower(trim((string)$r['cat_key']));
                if ($k === '' || $k === 'all' || isset($seen[$k])) continue;
                $seen[$k] = true;
                $categoriesList[] = [
                    'id'   => $k,
                    'name' => trim((string)$r['label_name']) !== '' ? (string)$r['label_name'] : strtoupper($k),
                    'icon' => trim((string)$r['icon_path']) !== '' ? (string)$r['icon_path'] : '📦',
                ];
            }
        }

        $cfgRow = $pdo->query("SELECT * FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (is_array($cfgRow)) {
            $globalMarginRaw     = isset($cfgRow['margin']) ? (int)$cfgRow['margin'] : 0;
            $globalMarginEnabled = isset($cfgRow['margin_enabled']) ? ((int)$cfgRow['margin_enabled'] === 1) : true;
            $rawMode             = strtolower(trim(isset($cfgRow['api_mode']) ? (string)$cfgRow['api_mode'] : 'development'));
            $apiMode             = in_array($rawMode, ['development', 'production'], true) ? $rawMode : 'development';
        }

        $mRows = $pdo->query("SELECT cat_key, margin_value, tier_low, tier_mid, tier_high, round_step FROM halimpay_category_margins")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($mRows as $mr) {
            $k = strtolower(trim((string)$mr['cat_key']));
            $catRules[$k] = [
                'tier_low'   => isset($mr['tier_low']) ? (int)$mr['tier_low'] : 800,
                'tier_mid'   => isset($mr['tier_mid']) ? (int)$mr['tier_mid'] : 1200,
                'tier_high'  => isset($mr['tier_high']) ? (int)$mr['tier_high'] : 2000,
                'round_step' => isset($mr['round_step']) ? normalizeRoundStep($mr['round_step']) : 500,
            ];
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postedToken = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
            $action      = isset($_POST['margin_action']) ? trim((string)$_POST['margin_action']) : '';

            if (!hash_equals($csrfToken, $postedToken)) {
                $actionAlert = ['type' => 'error', 'message' => 'Token keamanan tidak valid. Muat ulang halaman.'];
            } elseif ($action === 'switch_mode') {
                $targetMode = isset($_POST['mode']) ? trim((string)$_POST['mode']) : 'global';
                $nextGlobal = ($targetMode === 'global') ? 1 : 0;

                $lastId = (int)$pdo->query("SELECT id FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetchColumn();
                if ($lastId > 0) {
                    $pdo->prepare("UPDATE digiflazz_config SET margin_enabled = :en WHERE id = :id")
                        ->execute([':en' => $nextGlobal, ':id' => $lastId]);
                }
                $globalMarginEnabled = ($nextGlobal === 1);
                $cnt = recalculatePricesByMode($pdo, $globalMarginEnabled, $globalMarginRaw, $catRules);

                $modeText = $globalMarginEnabled ? 'MARGIN GLOBAL' : 'MARGIN INDIVIDU (BERTINGKAT PER KATEGORI)';
                $actionAlert = ['type' => 'success', 'message' => "Mode berhasil diubah ke {$modeText}. {$cnt} produk telah disinkronkan."];
            } elseif ($action === 'save_global_margin') {
                $newGlobal = (int)preg_replace('/[^-\d]/', '', isset($_POST['global_margin']) ? (string)$_POST['global_margin'] : '0');
                $lastId    = (int)$pdo->query("SELECT id FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetchColumn();
                if ($lastId > 0) {
                    $pdo->prepare("UPDATE digiflazz_config SET margin = :m, margin_enabled = 1 WHERE id = :id")
                        ->execute([':m' => $newGlobal, ':id' => $lastId]);
                }
                $globalMarginRaw     = $newGlobal;
                $globalMarginEnabled = true;
                $cnt = recalculatePricesByMode($pdo, true, $globalMarginRaw, $catRules);
                $actionAlert = ['type' => 'success', 'message' => 'Margin Global Rp ' . number_format($newGlobal, 0, ',', '.') . " diaktifkan & diterapkan ke {$cnt} produk."];
            } elseif ($action === 'save_category_rule') {
                $catKey    = strtolower(trim(isset($_POST['cat_key']) ? (string)$_POST['cat_key'] : ''));
                $tierLow   = (int)preg_replace('/[^-\d]/', '', isset($_POST['tier_low']) ? (string)$_POST['tier_low'] : '0');
                $tierMid   = (int)preg_replace('/[^-\d]/', '', isset($_POST['tier_mid']) ? (string)$_POST['tier_mid'] : '0');
                $tierHigh  = (int)preg_replace('/[^-\d]/', '', isset($_POST['tier_high']) ? (string)$_POST['tier_high'] : '0');
                $roundStep = normalizeRoundStep(isset($_POST['round_step']) ? $_POST['round_step'] : 0);

                if ($catKey === '') {
                    $actionAlert = ['type' => 'error', 'message' => 'Pilih kategori terlebih dahulu.'];
                } else {
                    $selectedCat = $catKey;
                    $stmt = $pdo->prepare("
                        INSERT INTO halimpay_category_margins (cat_key, margin_value, tier_low, tier_mid, tier_high, round_step)
                        VALUES (:ck, :mv, :tl, :tm, :th, :rs)
                        ON DUPLICATE KEY UPDATE
                            margin_value = VALUES(margin_value),
                            tier_low     = VALUES(tier_low),
                            tier_mid     = VALUES(tier_mid),
                            tier_high    = VALUES(tier_high),
                            round_step   = VALUES(round_step)
                    ");
                    $stmt->execute([
                        ':ck' => $catKey,
                        ':mv' => $tierLow,
                        ':tl' => $tierLow,
                        ':tm' => $tierMid,
                        ':th' => $tierHigh,
                        ':rs' => $roundStep,
                    ]);

                    $catRules[$catKey] = [
                        'tier_low'   => $tierLow,
                        'tier_mid'   => $tierMid,
                        'tier_high'  => $tierHigh,
                        'round_step' => $roundStep,
                    ];

                    $lastId = (int)$pdo->query("SELECT id FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetchColumn();
                    if ($lastId > 0) {
                        $pdo->prepare("UPDATE digiflazz_config SET margin_enabled = 0 WHERE id = :id")->execute([':id' => $lastId]);
                    }
                    $globalMarginEnabled = false;

                    // Hanya hitung ulang kategori yang dipilih
                    $cnt = recalculatePricesByMode($pdo, false, $globalMarginRaw, $catRules, $catKey);
                    $rLabel = $roundStep > 0 ? ('Bulat ke Rp ' . number_format($roundStep, 0, ',', '.')) : 'Tanpa Pembulatan';
                    $actionAlert = [
                        'type'    => 'success',
                        'message' => 'Aturan kategori ' . strtoupper($catKey) . " disimpan ({$rLabel}). {$cnt} produk di kategori " . strtoupper($catKey) . ' berhasil diperbarui.'
                    ];
                }
            }
        }

        if ((bool)$pdo->query("SHOW TABLES LIKE 'halimpay_products'")->fetchColumn()) {
            $pRows = $pdo->query("SELECT LOWER(TRIM(COALESCE(cat_key, ''))) AS ck, COUNT(*) AS total FROM halimpay_products GROUP BY LOWER(TRIM(COALESCE(cat_key, '')))")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pRows as $pr) {
                $catCounts[$pr['ck']] = (int)$pr['total'];
            }
        }
    } catch (Throwable $e) {
        $actionAlert = ['type' => 'error', 'message' => 'Terjadi kesalahan database: ' . $e->getMessage()];
    }
}

$validCatIds = array_column($categoriesList, 'id');
if (!in_array($selectedCat, $validCatIds, true) && !empty($validCatIds)) {
    $selectedCat = $validCatIds[0];
}

$activeRule = isset($catRules[$selectedCat])
    ? $catRules[$selectedCat]
    : ['tier_low' => 800, 'tier_mid' => 1200, 'tier_high' => 2000, 'round_step' => 500];

$modeLabel = strtoupper($apiMode);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Margin Bertingkat per Kategori — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    html, body { max-width: 100%; overflow-x: hidden; }
    body, button, input, select {
      font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-variant-numeric: tabular-nums;
    }
    body { background-color: #f1f5f9; color: #0f172a; }
  </style>
</head>
<body class="min-h-screen">
  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200/80">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 h-14 sm:h-16 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <a href="produk.php" class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition shrink-0">
          &larr; Kembali ke Produk
        </a>
        <div class="min-w-0">
          <h1 class="text-sm sm:text-base font-extrabold text-slate-900 truncate">Margin Bertingkat per Kategori</h1>
          <p class="text-[11px] text-slate-500 hidden sm:block">Pilih kategori via dropdown, atur margin per rentang harga &amp; pembulatan.</p>
        </div>
      </div>
      <span class="text-[11px] font-bold px-2.5 py-1 rounded-lg <?= $apiMode === 'production' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-600 border border-rose-200' ?>">
        <?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?>
      </span>
    </div>
  </header>

  <main class="max-w-5xl mx-auto px-4 sm:px-6 py-6 space-y-5">
    <?php if (is_array($actionAlert)): ?>
      <div role="alert" class="rounded-2xl px-4 py-3 text-xs font-bold border <?= $actionAlert['type'] === 'success' ? 'bg-emerald-50 border-emerald-300 text-emerald-900' : 'bg-rose-50 border-rose-300 text-rose-900' ?>">
        <?= htmlspecialchars((string)$actionAlert['message'], ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <!-- Saklar Mode Aktif -->
    <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Mode Margin Saat Ini</p>
          <p class="text-lg font-extrabold mt-0.5 <?= $globalMarginEnabled ? 'text-amber-600' : 'text-indigo-700' ?>">
            <?= $globalMarginEnabled ? 'MARGIN GLOBAL AKTIF' : 'MARGIN INDIVIDU (BERTINGKAT) AKTIF' ?>
          </p>
        </div>

        <form method="POST" action="margin_individu.php" class="flex flex-wrap items-center gap-2 shrink-0">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="margin_action" value="switch_mode" />
          <button type="submit" name="mode" value="global" class="px-4 py-2.5 rounded-xl text-xs font-bold border transition <?= $globalMarginEnabled ? 'bg-amber-500 text-white border-amber-500 shadow-sm' : 'bg-white text-slate-700 border-slate-300 hover:bg-amber-50' ?>">
            Aktifkan Global
          </button>
          <button type="submit" name="mode" value="individu" class="px-4 py-2.5 rounded-xl text-xs font-bold border transition <?= !$globalMarginEnabled ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white text-slate-700 border-slate-300 hover:bg-indigo-50' ?>">
            Aktifkan Individu
          </button>
        </form>
      </div>
    </section>

    <!-- Form Dropdown Pilih Kategori + Aturan Bertingkat -->
    <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm space-y-4 <?= !$globalMarginEnabled ? 'ring-2 ring-indigo-500/50' : '' ?>">
      <div class="border-b border-slate-100 pb-3">
        <h2 class="text-base font-extrabold text-slate-900">Atur Margin &amp; Pembulatan per Kategori</h2>
        <p class="text-xs text-slate-500">Pilih kategori dari dropdown. Perubahan hanya diterapkan ke produk pada kategori yang dipilih.</p>
      </div>

      <form method="POST" action="margin_individu.php" class="space-y-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
        <input type="hidden" name="margin_action" value="save_category_rule" />

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="cat_key" class="block text-xs font-extrabold uppercase tracking-wider text-slate-700 mb-1.5">Pilih Kategori</label>
            <select id="cat_key" name="cat_key" onchange="loadCategoryRule(this.value)" class="w-full text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5">
              <?php foreach ($categoriesList as $cat):
                $ck = strtolower($cat['id']);
                $cnt = isset($catCounts[$ck]) ? (int)$catCounts[$ck] : 0;
              ?>
                <option value="<?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedCat === $ck ? 'selected' : '' ?>>
                  <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?> (<?= $cnt ?> produk)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div>
            <label for="round_step" class="block text-xs font-extrabold uppercase tracking-wider text-slate-700 mb-1.5">Pembulatan Harga Jual</label>
            <select id="round_step" name="round_step" class="w-full text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5">
              <option value="0" <?= (int)$activeRule['round_step'] === 0 ? 'selected' : '' ?>>Tanpa Pembulatan (Flat)</option>
              <option value="500" <?= (int)$activeRule['round_step'] === 500 ? 'selected' : '' ?>>Kelipatan Rp 500 (contoh: 6.000, 11.500)</option>
              <option value="1000" <?= (int)$activeRule['round_step'] === 1000 ? 'selected' : '' ?>>Kelipatan Rp 1.000 (contoh: 6.000, 11.000)</option>
            </select>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2">
          <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
            <label for="tier_low" class="block text-[11px] font-extrabold uppercase tracking-wider text-slate-700">
              Harga Server &lt; Rp 10.000
            </label>
            <p class="text-[10px] text-slate-500 mb-2">Contoh: 500 – 1.000</p>
            <input type="number" id="tier_low" name="tier_low" step="1" value="<?= (int)$activeRule['tier_low'] ?>" class="w-full text-sm font-bold bg-white border border-slate-300 rounded-lg px-3 py-2" />
          </div>

          <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
            <label for="tier_mid" class="block text-[11px] font-extrabold uppercase tracking-wider text-slate-700">
              Rp 10.000 – Rp 30.000
            </label>
            <p class="text-[10px] text-slate-500 mb-2">Contoh: 1.000 – 1.500</p>
            <input type="number" id="tier_mid" name="tier_mid" step="1" value="<?= (int)$activeRule['tier_mid'] ?>" class="w-full text-sm font-bold bg-white border border-slate-300 rounded-lg px-3 py-2" />
          </div>

          <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
            <label for="tier_high" class="block text-[11px] font-extrabold uppercase tracking-wider text-slate-700">
              Harga Server &gt; Rp 30.000
            </label>
            <p class="text-[10px] text-slate-500 mb-2">Input manual bebas</p>
            <input type="number" id="tier_high" name="tier_high" step="1" value="<?= (int)$activeRule['tier_high'] ?>" class="w-full text-sm font-bold bg-white border border-slate-300 rounded-lg px-3 py-2" />
          </div>
        </div>

        <div class="pt-2 flex justify-end">
          <button type="submit" class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold transition shadow-sm">
            Terapkan ke Kategori Dipilih
          </button>
        </div>
      </form>
    </section>

    <!-- Tabel Ringkasan Aturan Semua Kategori -->
    <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm space-y-3">
      <h3 class="text-sm font-extrabold text-slate-900">Ringkasan Aturan Tersimpan</h3>
      <div class="overflow-x-auto">
        <table class="w-full text-xs text-left border-collapse">
          <thead>
            <tr class="border-b border-slate-200 text-[10px] uppercase tracking-wider text-slate-500">
              <th class="py-2 pr-3">Kategori</th>
              <th class="py-2 px-3">Produk</th>
              <th class="py-2 px-3">&lt; Rp 10.000</th>
              <th class="py-2 px-3">10rb – 30rb</th>
              <th class="py-2 px-3">&gt; Rp 30.000</th>
              <th class="py-2 pl-3">Pembulatan</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($categoriesList as $cat):
              $ck = strtolower($cat['id']);
              $r  = isset($catRules[$ck]) ? $catRules[$ck] : ['tier_low' => 800, 'tier_mid' => 1200, 'tier_high' => 2000, 'round_step' => 500];
              $cnt = isset($catCounts[$ck]) ? (int)$catCounts[$ck] : 0;
            ?>
              <tr class="hover:bg-slate-50 cursor-pointer" onclick="window.location.href='margin_individu.php?cat=<?= urlencode($ck) ?>'">
                <td class="py-2.5 pr-3 font-bold text-slate-800"><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="py-2.5 px-3 text-slate-500"><?= $cnt ?></td>
                <td class="py-2.5 px-3 font-bold text-indigo-700">+Rp <?= number_format((int)$r['tier_low'], 0, ',', '.') ?></td>
                <td class="py-2.5 px-3 font-bold text-indigo-700">+Rp <?= number_format((int)$r['tier_mid'], 0, ',', '.') ?></td>
                <td class="py-2.5 px-3 font-bold text-indigo-700">+Rp <?= number_format((int)$r['tier_high'], 0, ',', '.') ?></td>
                <td class="py-2.5 pl-3 text-slate-600"><?= (int)$r['round_step'] > 0 ? ('Rp ' . number_format((int)$r['round_step'], 0, ',', '.')) : 'Flat' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Margin Global -->
    <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm <?= $globalMarginEnabled ? 'ring-2 ring-amber-400/60' : 'opacity-90' ?>">
      <form method="POST" action="margin_individu.php" class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
        <input type="hidden" name="margin_action" value="save_global_margin" />
        <div class="flex-1">
          <label for="global_margin" class="block text-xs font-extrabold uppercase tracking-wider text-slate-600 mb-1.5">
            Nominal Margin Global (Rp)
          </label>
          <input type="number" id="global_margin" name="global_margin" step="1" value="<?= (int)$globalMarginRaw ?>" class="w-full sm:w-72 text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5" />
          <p class="text-[11px] text-slate-500 mt-1">Berlaku rata ke semua produk jika Mode Global diaktifkan.</p>
        </div>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition shrink-0">
          Simpan &amp; Gunakan Global
        </button>
      </form>
    </section>
  </main>

  <script>
    var catRulesMap = <?= json_encode($catRules, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    function loadCategoryRule(catKey) {
      var r = catRulesMap[catKey] || { tier_low: 800, tier_mid: 1200, tier_high: 2000, round_step: 500 };
      document.getElementById('tier_low').value   = r.tier_low;
      document.getElementById('tier_mid').value   = r.tier_mid;
      document.getElementById('tier_high').value  = r.tier_high;
      document.getElementById('round_step').value = String(r.round_step);
    }
  </script>
</body>
</html>
