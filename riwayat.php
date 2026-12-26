<?php
// riwayat.php - Riwayat Transaksi HalimPay (Kompatibel PHP 7.x, Asia/Jakarta)
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/api.php';

$sessUid = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
if ($sessUid <= 0) {
    header('Location: login-daftar.php');
    exit;
}

$_SESSION['halimpay_aktivitas_seen_at'] = time();

$hasPdo     = (!empty($dbReady) && ($pdo instanceof PDO));
$dbErrorMsg = '';
$allRows    = [];
$rows       = [];
$logoUrl    = '';

$rawStatus    = strtoupper(trim((string)($_GET['status'] ?? '')));
$allowed      = ['ALL', 'SUKSES', 'PENDING', 'GAGAL'];
$statusFilter = in_array($rawStatus, $allowed, true) ? $rawStatus : 'SUKSES';

// Default tampilan awal: Hari Ini ('today')
$allowedPeriods = ['today', 'yesterday', '7d', '30d', 'all'];
$rawPeriod      = strtolower(trim((string)($_GET['period'] ?? '')));
$periodFilter   = in_array($rawPeriod, $allowedPeriods, true) ? $rawPeriod : 'today';

// Filter berdasarkan tanggal spesifik (YYYY-MM-DD)
$dateFilter = trim((string)($_GET['date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $dateFilter = '';
}

$search = trim((string)($_GET['q'] ?? ''));

$perPage = 7;
$page    = max(1, (int)($_GET['page'] ?? 1));

function hpRiwayatColSet(PDO $pdo, $table)
{
    $set  = [];
    $cols = [
        'id', 'trx_code', 'ref_id', 'user_id', 'category',
        'sku', 'product_name', 'target_number', 'target',
        'base_price', 'sell_price', 'price',
        'payment_method', 'payment_status', 'is_refunded',
        'status', 'trx_status', 'serial_number', 'sn',
        'raw_response', 'created_at', 'updated_at',
    ];
    foreach ($cols as $c) {
        try {
            if (hpColumnExists($pdo, $table, $c)) {
                $set[$c] = true;
            }
        } catch (Throwable $e) {
            // Abaikan kolom yang tidak tersedia
        }
    }
    return $set;
}

function hpRiwayatFormatRupiah($amount)
{
    return 'Rp ' . number_format((int)$amount, 0, ',', '.');
}

function hpRiwayatNormalizeStatus($rawStatus, $sn = '', $rc = '')
{
    $s       = strtoupper(trim((string)$rawStatus));
    $snClean = trim((string)$sn);
    $code    = trim((string)$rc);

    if ($code === '00' || $code === '0') {
        return 'SUKSES';
    }
    if (in_array($code, [
        '02', '06', '07', '14', '40', '41', '42', '43', '44', '45', '47', '49',
        '50', '51', '52', '53', '54', '55', '56', '57', '58', '59', '60', '61',
        '62', '63', '64', '65', '66', '67', '68', '69', '70', '71', '72', '73',
        '74', '83', '84', '85', '86'
    ], true)) {
        return 'GAGAL';
    }

    if ($s === '00' || $s === '0' || preg_match('/\b(SUKSES|SUCCESS|OK|BERHASIL|DONE|COMPLETED|SELESAI|PAID|SETTLED)\b/', $s)) {
        return 'SUKSES';
    }
    if (in_array($s, ['02', '06', '07', '14', '40'], true) || preg_match('/\b(GAGAL|FAILED|FAIL|ERROR|BATAL|REFUND|CANCELLED|CANCELED|EXPIRED)\b/', $s)) {
        return 'GAGAL';
    }
    if ($s === 'PENDING' && $snClean !== '' && strpos($snClean, 'Ref:') !== false) {
        return 'SUKSES';
    }
    return 'PENDING';
}

function hpRiwayatStatusMeta($status, $sn = '')
{
    $norm = hpRiwayatNormalizeStatus($status, $sn);
    if ($norm === 'SUKSES') {
        return [
            'label'  => 'SUKSES',
            'badge'  => 'bg-emerald-50 text-emerald-700 border-emerald-200',
            'text'   => 'text-emerald-700',
            'border' => 'border-l-emerald-500',
        ];
    }
    if ($norm === 'GAGAL') {
        return [
            'label'  => 'GAGAL',
            'badge'  => 'bg-rose-50 text-rose-700 border-rose-200',
            'text'   => 'text-rose-700',
            'border' => 'border-l-rose-500',
        ];
    }
    return [
        'label'  => 'PENDING',
        'badge'  => 'bg-amber-50 text-amber-700 border-amber-200',
        'text'   => 'text-amber-700',
        'border' => 'border-l-amber-500',
    ];
}

function hpRiwayatGetLogoUrl(PDO $pdo)
{
    try {
        if (hpColumnExists($pdo, 'digiflazz_config', 'logo_url')) {
            $stmt = $pdo->query("SELECT logo_url FROM digiflazz_config WHERE logo_url IS NOT NULL AND TRIM(logo_url) != '' ORDER BY id DESC LIMIT 1");
            $val  = $stmt ? trim((string)$stmt->fetchColumn()) : '';
            if ($val !== '' && preg_match('#^(https?://|/|\./)?[A-Za-z0-9._/-]+(\?.*)?$#', $val)) {
                return $val;
            }
        }
    } catch (Throwable $e) {
        // Abaikan jika gagal mengambil logo_url
    }
    return '';
}

function hpRiwayatPageUrl($targetPage, $statusFilter, $periodFilter, $dateFilter, $search)
{
    $params = [
        'status' => $statusFilter,
        'period' => $periodFilter,
        'page'   => max(1, (int)$targetPage),
    ];
    if ($dateFilter !== '') $params['date'] = $dateFilter;
    if ($search !== '')     $params['q']    = $search;
    return 'riwayat.php?' . http_build_query($params);
}

if ($hasPdo) {
    try {
        $logoUrl = hpRiwayatGetLogoUrl($pdo);

        try {
            hpEnsureColumn($pdo, 'halimpay_transactions', 'is_refunded', 'TINYINT(1) NOT NULL DEFAULT 0');
        } catch (Throwable $e) {
            error_log('HalimPay ensure is_refunded column error: ' . $e->getMessage());
        }

        $cols = hpRiwayatColSet($pdo, 'halimpay_transactions');
        if (empty($cols)) {
            hpEnsureTables($pdo);
            try {
                hpEnsureColumn($pdo, 'halimpay_transactions', 'is_refunded', 'TINYINT(1) NOT NULL DEFAULT 0');
            } catch (Throwable $e) {}
            $cols = hpRiwayatColSet($pdo, 'halimpay_transactions');
        }

        $hasIsRefundedCol = isset($cols['is_refunded']);

        $selectList = [];
        foreach (array_keys($cols) as $c) {
            if ($c !== 'raw_response') {
                $selectList[] = "`{$c}`";
            }
        }
        $selectSql = !empty($selectList) ? implode(', ', $selectList) : '*';

        $sql    = "SELECT {$selectSql} FROM halimpay_transactions WHERE user_id = :uid";
        $params = [':uid' => $sessUid];

        if (isset($cols['created_at'])) {
            if ($dateFilter !== '') {
                $sql .= " AND DATE(created_at) = :tgl";
                $params[':tgl'] = $dateFilter;
            } elseif ($periodFilter === 'today') {
                $sql .= " AND DATE(created_at) = CURDATE()";
            } elseif ($periodFilter === 'yesterday') {
                $sql .= " AND DATE(created_at) = (CURDATE() - INTERVAL 1 DAY)";
            } elseif ($periodFilter === '7d') {
                $sql .= " AND created_at >= (NOW() - INTERVAL 7 DAY)";
            } elseif ($periodFilter === '30d') {
                $sql .= " AND created_at >= (NOW() - INTERVAL 30 DAY)";
            }
        }

        if ($search !== '') {
            $likeCols = [];
            foreach (['trx_code', 'ref_id', 'target', 'target_number', 'product_name', 'sku', 'sn', 'serial_number'] as $lc) {
                if (isset($cols[$lc])) {
                    $likeCols[] = "`{$lc}` LIKE :q";
                }
            }
            if (!empty($likeCols)) {
                $sql .= " AND (" . implode(' OR ', $likeCols) . ")";
                $params[':q'] = '%' . $search . '%';
            }
        }

        $orderCol = isset($cols['id']) ? 'id' : (isset($cols['created_at']) ? 'created_at' : 'trx_code');
        $sql .= " ORDER BY `{$orderCol}` DESC LIMIT 500";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $nowTs = time();
        foreach ($rawRows as $r) {
            $codeVal    = (string)($r['trx_code'] ?? '');
            $targetVal  = !empty($r['target']) ? (string)$r['target'] : (string)($r['target_number'] ?? '');
            $snVal      = trim(!empty($r['sn']) ? (string)$r['sn'] : (string)($r['serial_number'] ?? ''));
            $catVal     = (string)($r['category'] ?? '');
            $created    = (string)($r['created_at'] ?? '');
            $payMethod  = strtoupper(trim((string)($r['payment_method'] ?? 'SALDO')));
            $payStatus  = strtoupper(trim((string)($r['payment_status'] ?? 'PAID')));
            $isRefunded = $hasIsRefundedCol ? ((int)($r['is_refunded'] ?? 0) === 1) : false;

            $priceVal = 0;
            if (isset($r['sell_price']) && (int)$r['sell_price'] > 0) {
                $priceVal = (int)$r['sell_price'];
            } elseif (isset($r['price']) && (int)$r['price'] > 0) {
                $priceVal = (int)$r['price'];
            } elseif (isset($r['base_price'])) {
                $priceVal = (int)$r['base_price'];
            }

            $st1 = hpRiwayatNormalizeStatus($r['status'] ?? '', $snVal);
            $st2 = isset($r['trx_status']) ? hpRiwayatNormalizeStatus($r['trx_status'], $snVal) : 'PENDING';
            if ($st1 === 'GAGAL' || $st2 === 'GAGAL') {
                $normStatus = 'GAGAL';
            } elseif ($st1 === 'SUKSES' || $st2 === 'SUKSES') {
                $normStatus = 'SUKSES';
            } else {
                $normStatus = 'PENDING';
            }

            $canPayQris = false;
            $expiresTs  = 0;
            $isExpired  = false;

            if ($payMethod === 'QRIS' && $payStatus !== 'PAID' && $normStatus === 'PENDING') {
                $createdTs = $created !== '' ? (strtotime($created) ?: 0) : 0;
                $expiresTs = $createdTs > 0 ? ($createdTs + 24 * 3600) : 0;
                $remSec    = $expiresTs > 0 ? max(0, $expiresTs - $nowTs) : 0;

                if ($expiresTs > 0 && $remSec <= 0) {
                    $isExpired  = true;
                    $normStatus = 'GAGAL';
                    $payStatus  = 'EXPIRED';

                    if ($codeVal !== '') {
                        try {
                            $sets = [];
                            if (isset($cols['status']))         $sets[] = "`status` = 'GAGAL'";
                            if (isset($cols['trx_status']))     $sets[] = "`trx_status` = 'GAGAL'";
                            if (isset($cols['payment_status'])) $sets[] = "`payment_status` = 'EXPIRED'";
                            if (isset($cols['updated_at']))     $sets[] = "`updated_at` = NOW()";
                            if (!empty($sets)) {
                                $cancelCond = isset($cols['status'])
                                    ? " AND UPPER(TRIM(`status`)) = 'PENDING'"
                                    : '';
                                $pdo->prepare("UPDATE halimpay_transactions SET " . implode(', ', $sets) . " WHERE trx_code = :code AND user_id = :uid{$cancelCond}")
                                    ->execute([':code' => $codeVal, ':uid' => $sessUid]);
                            }
                        } catch (Throwable $cancelErr) {
                            error_log('HalimPay auto-cancel expired QRIS error: ' . $cancelErr->getMessage());
                        }
                    }
                } else {
                    $canPayQris = true;
                }
            }

            if (
                $hasIsRefundedCol
                && !$isRefunded
                && $normStatus === 'GAGAL'
                && $payMethod === 'QRIS'
                && $payStatus === 'PAID'
                && $priceVal > 0
                && $codeVal !== ''
            ) {
                try {
                    $pdo->beginTransaction();
                    $markStmt = $pdo->prepare("
                        UPDATE halimpay_transactions
                        SET `is_refunded` = 1, `updated_at` = NOW()
                        WHERE trx_code = :code
                          AND user_id = :uid
                          AND `is_refunded` = 0
                          AND UPPER(TRIM(`payment_method`)) = 'QRIS'
                          AND UPPER(TRIM(`payment_status`)) = 'PAID'
                    ");
                    $markStmt->execute([':code' => $codeVal, ':uid' => $sessUid]);
                    if ($markStmt->rowCount() > 0) {
                        $pdo->prepare("UPDATE halimpay_users SET balance = balance + :amt WHERE id = :uid")
                            ->execute([':amt' => $priceVal, ':uid' => $sessUid]);
                        $isRefunded = true;
                    }
                    $pdo->commit();
                } catch (Throwable $refErr) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('HalimPay auto-refund QRIS error: ' . $refErr->getMessage());
                }
            }

            if ($statusFilter !== 'ALL' && $normStatus !== $statusFilter) {
                continue;
            }

            $showRefundedToBalance = (
                $normStatus === 'GAGAL'
                && $priceVal > 0
                && (
                    $payMethod === 'SALDO'
                    || ($payMethod === 'QRIS' && $payStatus === 'PAID' && $isRefunded)
                )
            );

            $allRows[] = [
                'trx_code'               => $codeVal,
                'ref_id'                 => (string)($r['ref_id'] ?? ''),
                'category'               => $catVal,
                'sku'                    => (string)($r['sku'] ?? ''),
                'product_name'           => (string)($r['product_name'] ?? ''),
                'target'                 => $targetVal,
                'sell_price'             => $priceVal,
                'payment_method'         => $payMethod,
                'payment_status'         => $payStatus,
                'can_pay_qris'           => $canPayQris,
                'expires_ts'             => $expiresTs,
                'is_expired'             => $isExpired,
                'is_refunded_to_balance' => $showRefundedToBalance,
                'status'                 => $normStatus,
                'sn'                     => $snVal,
                'created_at'             => $created,
                'updated_at'             => (string)($r['updated_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        error_log('HalimPay riwayat error: ' . $e->getMessage());
        $dbErrorMsg = 'Gagal memuat riwayat transaksi: ' . $e->getMessage();
    }
} else {
    $dbErrorMsg = 'Koneksi database belum tersedia.';
}

$totalCount   = count($allRows);
$totalNominal = 0;
foreach ($allRows as $r) {
    $totalNominal += (int)$r['sell_price'];
}

$totalPages = max(1, (int)ceil($totalCount / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;
$rows   = array_slice($allRows, $offset, $perPage);

$pendingCodes = [];
foreach ($rows as $r) {
    if ($r['status'] === 'PENDING' && $r['trx_code'] !== '') {
        $pendingCodes[] = $r['trx_code'];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Riwayat Transaksi Pembelian — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --hp-mono: 'JetBrains Mono', 'Courier New', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      --hp-brand: #047857;
      --hp-brand-dark: #065f46;
      --hp-brand-soft: #ecfdf5;
    }
    html, body, button, input, select, a, div, span, p, h1, h2, h3, table, th, td {
      font-family: var(--hp-mono) !important;
      font-variant-numeric: tabular-nums;
    }
    body { background-color: #f1f5f9; color: #0f172a; }
    @media print {
      body > *:not(#receiptModal) { display: none !important; }
      #receiptModal {
        position: static !important;
        background: #fff !important;
        padding: 0 !important;
        display: block !important;
      }
      .hp-receipt-actions, .hp-receipt-close { display: none !important; }
      .hp-receipt-card {
        box-shadow: none !important;
        border: none !important;
        max-width: 100% !important;
        padding: 0 !important;
      }
    }
  </style>
</head>
<body class="min-h-screen pb-12">
  <!-- Header + Tombol Hamburger -->
  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
      <div class="min-w-0 flex items-center gap-2.5 flex-1">
        <?php if ($logoUrl !== ''): ?>
          <img
            src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>"
            alt="Logo HalimPay"
            class="w-9 h-9 rounded-lg object-contain shrink-0"
            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
          />
        <?php endif; ?>
        <div class="<?= $logoUrl !== '' ? 'hidden' : 'flex' ?> w-9 h-9 rounded-lg bg-emerald-700 text-white items-center justify-center font-extrabold text-sm shrink-0">
          HP
        </div>
        <div class="min-w-0">
          <div class="flex items-center gap-1.5 flex-wrap">
            <span class="text-xs font-extrabold text-emerald-700">HalimPay</span>
            <span class="text-slate-300">•</span>
            <h1 class="text-sm sm:text-base font-extrabold text-slate-900 leading-tight truncate">Riwayat Transaksi</h1>
          </div>
          <p class="text-[11px] text-slate-500 leading-tight mt-0.5">Sinkronisasi otomatis • WIB</p>
        </div>
      </div>

      <button
        type="button"
        id="hamburgerBtn"
        aria-label="Buka Menu"
        onclick="openSideMenu()"
        class="w-10 h-10 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-800 flex items-center justify-center shrink-0 transition"
      >
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
        </svg>
      </button>
    </div>
  </header>

  <!-- Drawer Menu Hamburger (Hanya index.php, depositsaldo.php, profil.php) -->
  <div id="sideMenuOverlay" class="fixed inset-0 z-50 hidden">
    <div onclick="closeSideMenu()" class="absolute inset-0 bg-slate-950/50 backdrop-blur-[1px]"></div>
    <aside class="relative ml-auto w-72 max-w-[82vw] h-full bg-white shadow-2xl border-l border-slate-200 flex flex-col">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <span class="text-base font-extrabold">
          <span class="text-emerald-700">Halim</span><span class="text-amber-500">Pay</span>
        </span>
        <button
          type="button"
          onclick="closeSideMenu()"
          aria-label="Tutup Menu"
          class="w-8 h-8 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-600 flex items-center justify-center text-lg leading-none"
        >&times;</button>
      </div>
      <nav class="p-4 space-y-2 text-xs font-bold">
        <a href="index.php" class="flex items-center gap-3 px-4 py-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 hover:border-emerald-200 hover:text-emerald-800 text-slate-800 transition">
          <svg class="w-4 h-4 shrink-0 text-emerald-700" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5L12 3l9 7.5V20a1 1 0 01-1 1h-5.5v-6.5h-5V21H4a1 1 0 01-1-1v-9.5z" />
          </svg>
          <span>Beranda</span>
        </a>
        <a href="depositsaldo.php" class="flex items-center gap-3 px-4 py-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 hover:border-emerald-200 hover:text-emerald-800 text-slate-800 transition">
          <svg class="w-4 h-4 shrink-0 text-emerald-700" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
          </svg>
          <span>Deposit Saldo</span>
        </a>
        <a href="profil.php" class="flex items-center gap-3 px-4 py-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 hover:border-emerald-200 hover:text-emerald-800 text-slate-800 transition">
          <svg class="w-4 h-4 shrink-0 text-emerald-700" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 7.5a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.5 20.25a7.5 7.5 0 0115 0" />
          </svg>
          <span>Profil</span>
        </a>
      </nav>
    </aside>
  </div>

  <main class="max-w-6xl mx-auto px-4 sm:px-6 pt-5 space-y-4">
    <?php if ($dbErrorMsg !== ''): ?>
      <div class="rounded-2xl bg-rose-50 border border-rose-300 text-rose-900 px-4 py-3 text-xs font-bold break-all">
        <?= htmlspecialchars($dbErrorMsg, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <!-- Ringkasan -->
    <section class="grid grid-cols-2 gap-3">
      <div class="bg-white rounded-2xl border border-slate-200 border-l-4 border-l-sky-500 p-4 shadow-sm flex items-center justify-between gap-2">
        <div class="min-w-0">
          <p class="text-[10px] sm:text-[11px] text-slate-500 uppercase font-bold">Jumlah Transaksi</p>
          <p id="summaryCount" class="text-lg sm:text-xl font-extrabold text-sky-700 mt-1"><?= number_format($totalCount, 0, ',', '.') ?></p>
        </div>
        <span class="hidden sm:inline-flex items-center justify-center w-10 h-10 rounded-full bg-sky-50 text-sky-700 text-[10px] font-extrabold shrink-0">TRX</span>
      </div>
      <div class="bg-white rounded-2xl border border-slate-200 border-l-4 border-l-emerald-500 p-4 shadow-sm flex items-center justify-between gap-2">
        <div class="min-w-0">
          <p class="text-[10px] sm:text-[11px] text-slate-500 uppercase font-bold">Total Nominal</p>
          <p id="summaryNominal" class="text-lg sm:text-xl font-extrabold text-emerald-700 mt-1 truncate"><?= htmlspecialchars(hpRiwayatFormatRupiah($totalNominal), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <span class="hidden sm:inline-flex items-center justify-center w-10 h-10 rounded-full bg-emerald-50 text-emerald-700 text-[10px] font-extrabold shrink-0">Rp</span>
      </div>
    </section>

    <!-- Filter Otomatis (Default Hari Ini + Kemarin, 7 Hari, 30 Hari, Semua + Tanggal) -->
    <form id="filterForm" method="GET" action="riwayat.php" class="bg-white rounded-2xl border border-slate-200 p-3.5 shadow-sm space-y-3">
      <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>" />
      <input type="hidden" name="page" id="pageInput" value="1" />

      <div class="flex flex-wrap items-center gap-2 text-xs font-bold">
        <?php foreach (['SUKSES' => 'Sukses', 'PENDING' => 'Pending', 'GAGAL' => 'Gagal', 'ALL' => 'Semua'] as $k => $label): ?>
          <button
            type="button"
            onclick="selectStatus('<?= $k ?>')"
            class="px-3 py-1.5 rounded-xl border transition <?= $statusFilter === $k ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' ?>"
          ><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></button>
        <?php endforeach; ?>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
        <select
          name="period"
          id="periodSelect"
          onchange="onPeriodChange()"
          class="sm:col-span-3 px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs font-semibold text-slate-800"
        >
          <option value="today" <?= $periodFilter === 'today' ? 'selected' : '' ?>>Hari Ini</option>
          <option value="yesterday" <?= $periodFilter === 'yesterday' ? 'selected' : '' ?>>Kemarin</option>
          <option value="7d" <?= $periodFilter === '7d' ? 'selected' : '' ?>>7 Hari Terakhir</option>
          <option value="30d" <?= $periodFilter === '30d' ? 'selected' : '' ?>>30 Hari Terakhir</option>
          <option value="all" <?= $periodFilter === 'all' ? 'selected' : '' ?>>Semua Waktu</option>
        </select>

        <div class="sm:col-span-3 relative flex items-center">
          <input
            type="date"
            name="date"
            id="dateInput"
            value="<?= htmlspecialchars($dateFilter, ENT_QUOTES, 'UTF-8') ?>"
            onchange="onDateChange()"
            title="Filter berdasarkan tanggal"
            class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs font-semibold text-slate-800"
          />
          <?php if ($dateFilter !== ''): ?>
            <button
              type="button"
              onclick="clearDateFilter()"
              title="Hapus tanggal"
              class="absolute right-2 text-slate-400 hover:text-rose-600 font-bold text-sm leading-none bg-slate-50 pl-1"
            >&times;</button>
          <?php endif; ?>
        </div>

        <input
          type="text"
          name="q"
          id="searchInput"
          value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
          placeholder="Cari TRX ID, Ref, Tujuan, Produk, SN..."
          oninput="onSearchInput()"
          class="sm:col-span-6 px-3.5 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs text-slate-900"
        />
      </div>
    </form>

    <!-- Daftar Transaksi (7 Data per Halaman, Model Box/Card) -->
    <section id="trxGrid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
      <?php if (empty($rows)): ?>
        <div class="col-span-full bg-white rounded-2xl border border-slate-200 p-8 text-center text-xs text-slate-500 shadow-sm">
          Belum ada transaksi untuk filter ini.
        </div>
      <?php else: ?>
        <?php foreach ($rows as $r): ?>
          <?php
            $code       = $r['trx_code'];
            $ref        = $r['ref_id'];
            $prod       = $r['product_name'];
            $sku        = $r['sku'];
            $target     = $r['target'];
            $price      = (int)$r['sell_price'];
            $sn         = $r['sn'];
            $created    = $r['created_at'];
            $payMethod  = $r['payment_method'];
            $payStatus  = $r['payment_status'];
            $canPayQris = !empty($r['can_pay_qris']);
            $expiresTs  = (int)($r['expires_ts'] ?? 0);
            $isExpired  = !empty($r['is_expired']) || ($payStatus === 'EXPIRED');
            $isRefunded = !empty($r['is_refunded_to_balance']);
            $meta       = hpRiwayatStatusMeta($r['status'], $sn);
            $payloadJson = htmlspecialchars(json_encode([
                'trx_code'       => $code,
                'ref_id'         => $ref,
                'product_name'   => $prod,
                'sku'            => $sku,
                'target'         => $target,
                'sell_price'     => $price,
                'payment_method' => $payMethod,
                'payment_status' => $payStatus,
                'refunded'       => $isRefunded,
                'status'         => $meta['label'],
                'sn'             => $sn !== '' ? $sn : '-',
                'created_at'     => $created,
            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
          ?>
          <article
            data-trx="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>"
            data-ref="<?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?>"
            data-price="<?= $price ?>"
            data-pay-method="<?= htmlspecialchars($payMethod, ENT_QUOTES, 'UTF-8') ?>"
            data-pay-status="<?= htmlspecialchars($payStatus, ENT_QUOTES, 'UTF-8') ?>"
            class="trx-card bg-white rounded-2xl border border-slate-200 border-l-4 <?= $meta['border'] ?> p-4 shadow-sm hover:shadow-md transition flex flex-col justify-between gap-3"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="text-[10px] text-slate-400 font-semibold uppercase tracking-wide">
                  <?= htmlspecialchars($created, ENT_QUOTES, 'UTF-8') ?>
                </div>
                <h3 class="text-xs sm:text-sm font-extrabold text-slate-900 mt-0.5 leading-snug">
                  <?= htmlspecialchars($prod, ENT_QUOTES, 'UTF-8') ?>
                </h3>
                <div class="text-[10px] text-slate-500 mt-0.5">
                  <?= htmlspecialchars($sku, ENT_QUOTES, 'UTF-8') ?> • Via <?= htmlspecialchars($payMethod, ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
              <span class="hp-status-badge inline-flex items-center px-2.5 py-1 rounded-full border text-[10px] font-extrabold shrink-0 <?= $meta['badge'] ?>">
                <?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?>
              </span>
            </div>

            <div class="space-y-2">
              <div class="flex items-baseline justify-between gap-2">
                <span class="text-base font-extrabold text-emerald-700 whitespace-nowrap">
                  <?= htmlspecialchars(hpRiwayatFormatRupiah($price), ENT_QUOTES, 'UTF-8') ?>
                </span>
                <span class="text-xs font-bold text-slate-800 truncate" title="<?= htmlspecialchars($target, ENT_QUOTES, 'UTF-8') ?>">
                  <?= htmlspecialchars($target, ENT_QUOTES, 'UTF-8') ?>
                </span>
              </div>

              <div class="bg-slate-50 border border-slate-100 rounded-xl px-3 py-2 text-[11px] space-y-1">
                <div class="flex justify-between gap-2">
                  <span class="text-slate-400 shrink-0">TRX ID</span>
                  <span class="font-bold text-slate-700 truncate"><?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <?php if ($ref !== '' && $ref !== $code): ?>
                  <div class="flex justify-between gap-2">
                    <span class="text-slate-400 shrink-0">REF ID</span>
                    <span class="font-semibold text-slate-600 truncate"><?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?></span>
                  </div>
                <?php endif; ?>
                <div class="flex justify-between gap-2 items-start">
                  <span class="text-slate-400 shrink-0">SN</span>
                  <span class="hp-sn-cell font-semibold text-slate-700 text-right break-all leading-tight"><?= htmlspecialchars($sn !== '' ? $sn : '-', ENT_QUOTES, 'UTF-8') ?></span>
                </div>
              </div>

              <div class="hp-status-note empty:hidden">
                <?php if ($canPayQris): ?>
                  <div class="text-[10px] text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1 font-semibold flex items-center justify-between">
                    <span>Belum dibayar</span>
                    <span class="pending-countdown font-extrabold" data-expires="<?= $expiresTs ?>">--:--:--</span>
                  </div>
                <?php elseif ($isExpired): ?>
                  <div class="text-[10px] text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-2.5 py-1 font-semibold">
                    QRIS Kedaluwarsa
                  </div>
                <?php elseif ($isRefunded): ?>
                  <div class="text-[10px] text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-2.5 py-1 font-semibold">
                    <?= $payMethod === 'QRIS' ? 'QRIS masuk ke saldo' : 'Saldo dikembalikan' ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>

            <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
              <?php if ($canPayQris): ?>
                <a
                  href="api.php?action=pay_qris&amp;trx_code=<?= urlencode($code) ?>"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="flex-1 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-xs text-center transition"
                >
                  Bayar QRIS
                </a>
              <?php endif; ?>
              <button
                type="button"
                data-receipt="<?= $payloadJson ?>"
                onclick="openReceiptFromBtn(this)"
                class="<?= $canPayQris ? 'flex-1' : 'w-full' ?> py-2 rounded-xl border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 font-bold text-xs transition"
              >
                Lihat Struk
              </button>
            </div>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>

    <!-- Paginasi Prev / Next (7 data per halaman) -->
    <?php if ($totalPages > 1): ?>
      <nav aria-label="Paginasi Riwayat" class="bg-white rounded-2xl border border-slate-200 px-4 py-3 shadow-sm flex items-center justify-between gap-2 text-xs font-bold">
        <?php if ($page > 1): ?>
          <a
            href="<?= htmlspecialchars(hpRiwayatPageUrl($page - 1, $statusFilter, $periodFilter, $dateFilter, $search), ENT_QUOTES, 'UTF-8') ?>"
            class="px-4 py-2 rounded-xl border border-slate-300 bg-slate-50 hover:bg-slate-100 text-slate-800 transition"
          >
            &larr; Prev
          </a>
        <?php else: ?>
          <span class="px-4 py-2 rounded-xl border border-slate-200 bg-slate-50 text-slate-300 cursor-not-allowed">
            &larr; Prev
          </span>
        <?php endif; ?>

        <span class="text-slate-600 text-center">
          Hal <span class="text-slate-900 font-extrabold"><?= $page ?></span> / <?= $totalPages ?>
          <span class="hidden sm:inline text-slate-400"> (<?= count($rows) ?> dari <?= $totalCount ?>)</span>
        </span>

        <?php if ($page < $totalPages): ?>
          <a
            href="<?= htmlspecialchars(hpRiwayatPageUrl($page + 1, $statusFilter, $periodFilter, $dateFilter, $search), ENT_QUOTES, 'UTF-8') ?>"
            class="px-4 py-2 rounded-xl border border-emerald-700 bg-emerald-700 hover:bg-emerald-800 text-white transition"
          >
            Next &rarr;
          </a>
        <?php else: ?>
          <span class="px-4 py-2 rounded-xl border border-slate-200 bg-slate-50 text-slate-300 cursor-not-allowed">
            Next &rarr;
          </span>
        <?php endif; ?>
      </nav>
    <?php endif; ?>
  </main>

  <!-- Modal Struk (Desain ala Indomaret) -->
  <div id="receiptModal" class="fixed inset-0 z-50 bg-slate-950/60 hidden items-center justify-center p-4 overflow-y-auto">
    <div class="hp-receipt-card bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-xl space-y-3.5 my-auto">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 hp-receipt-close">
        <h2 class="text-sm font-extrabold text-slate-800">Detail Struk Transaksi</h2>
        <button type="button" onclick="closeReceiptModal()" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>

      <div class="bg-white rounded-2xl px-4 py-5 space-y-3.5">
        <div class="flex flex-col items-center text-center space-y-1">
          <div class="w-16 h-16 flex items-center justify-center mb-1">
            <img
              id="receiptLogoImg"
              src=""
              alt="Logo HalimPay"
              class="max-w-full max-h-full object-contain hidden"
            />
            <svg id="receiptLogoFallback" viewBox="0 0 36 36" class="w-12 h-12" aria-hidden="true">
              <rect width="36" height="36" rx="8" fill="#047857"/>
              <path d="M10 9h4v8h8V9h4v18h-4v-6h-8v6h-4V9z" fill="#ffffff"/>
            </svg>
          </div>
          <div class="text-xl font-extrabold tracking-tight leading-tight">
            <span class="text-emerald-700">Halim</span><span class="text-amber-500">Pay</span>
          </div>
          <div class="text-xs font-extrabold text-slate-900 tracking-[0.18em] uppercase">Struk Transaksi</div>
          <div id="receiptTrxCodeTop" class="text-[11px] font-bold text-amber-600 tracking-wider">-</div>
        </div>

        <hr class="border-dashed border-slate-300" />

        <div id="receiptBody" class="border border-dashed border-slate-300 rounded-2xl p-4 text-xs space-y-2 bg-white"></div>

        <hr class="border-dashed border-slate-300" />

        <div class="text-center space-y-1 pt-1">
          <div class="text-sm font-extrabold">
            <span class="text-emerald-700">Halim</span><span class="text-amber-500">Pay</span>
          </div>
          <p class="text-[11px] text-slate-600 leading-relaxed">
            Terima kasih atas kepercayaannya. Ditunggu next order-nya!
          </p>
        </div>
      </div>

      <div class="hp-receipt-actions bg-slate-50 border border-slate-200 rounded-xl p-3 space-y-1.5">
        <label for="receiptSellPriceInput" class="block text-[11px] font-bold text-slate-600 uppercase">
          Harga Jual (Struk / Share / ESC-POS)
        </label>
        <div class="flex items-center gap-2">
          <div class="relative flex-1">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-bold text-slate-500">Rp</span>
            <input
              type="number"
              id="receiptSellPriceInput"
              min="0"
              step="100"
              inputmode="numeric"
              oninput="onReceiptSellPriceChange(this.value)"
              class="w-full pl-9 pr-3 py-2 rounded-lg border border-emerald-300 bg-white text-xs font-extrabold text-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500"
              placeholder="0"
            />
          </div>
          <button
            type="button"
            onclick="resetReceiptSellPrice()"
            class="px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-100 text-slate-700 text-[11px] font-bold transition shrink-0"
          >
            Reset
          </button>
        </div>
      </div>

      <p id="receiptShareStatus" class="text-[11px] text-emerald-700 font-semibold text-center min-h-[16px] hp-receipt-actions"></p>

      <div class="grid grid-cols-2 gap-2 hp-receipt-actions">
        <button
          type="button"
          id="btnSharePng"
          onclick="shareReceiptPng()"
          class="py-2.5 px-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition"
        >
          Share PNG
        </button>
        <button
          type="button"
          id="btnPrintEscPos"
          onclick="printReceiptEscPos()"
          class="py-2.5 px-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white font-bold text-xs transition"
        >
          Cetak ESC/POS
        </button>
        <button
          type="button"
          onclick="window.print()"
          class="py-2.5 px-2 rounded-xl border border-emerald-300 bg-emerald-50 hover:bg-emerald-100 text-emerald-900 font-bold text-xs transition"
        >
          Cetak Biasa
        </button>
        <button
          type="button"
          onclick="closeReceiptModal()"
          class="py-2.5 px-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs transition"
        >
          Tutup
        </button>
      </div>
    </div>
  </div>

  <script>
    const ACTIVE_STATUS_FILTER = <?= json_encode($statusFilter, JSON_UNESCAPED_UNICODE) ?>;
    const PENDING_CODES        = <?= json_encode(array_values(array_unique($pendingCodes)), JSON_UNESCAPED_UNICODE) ?>;
    const HALIMPAY_LOGO_URL    = <?= json_encode($logoUrl, JSON_UNESCAPED_UNICODE) ?>;

    let currentReceiptData = null;
    let searchDebounceTimer = null;

    function submitFilterForm() {
      const form = document.getElementById('filterForm');
      const pageInput = document.getElementById('pageInput');
      if (pageInput) pageInput.value = '1';
      if (form) form.submit();
    }

    function selectStatus(st) {
      const statusInput = document.getElementById('statusInput');
      if (statusInput) statusInput.value = st;
      submitFilterForm();
    }

    function onPeriodChange() {
      const dateInput = document.getElementById('dateInput');
      if (dateInput) dateInput.value = '';
      submitFilterForm();
    }

    function onDateChange() {
      const periodSelect = document.getElementById('periodSelect');
      const dateInput = document.getElementById('dateInput');
      if (dateInput && dateInput.value !== '' && periodSelect) {
        periodSelect.value = 'all';
      }
      submitFilterForm();
    }

    function clearDateFilter() {
      const dateInput = document.getElementById('dateInput');
      if (dateInput) dateInput.value = '';
      submitFilterForm();
    }

    function onSearchInput() {
      if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
      searchDebounceTimer = setTimeout(() => {
        submitFilterForm();
      }, 450);
    }

    function openSideMenu() {
      const el = document.getElementById('sideMenuOverlay');
      if (el) el.classList.remove('hidden');
      document.body.style.overflow = 'hidden';
    }

    function closeSideMenu() {
      const el = document.getElementById('sideMenuOverlay');
      if (el) el.classList.add('hidden');
      document.body.style.overflow = '';
    }

    let btDevice = null;
    let btCharacteristic = null;
    const BT_SERVICES = [
      '000018f0-0000-1000-8000-00805f9b34fb',
      '49535343-fe7d-4ae5-8fa9-9fafd205e455',
      '0000ff00-0000-1000-8000-00805f9b34fb',
      'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
      '0000fee7-0000-1000-8000-00805f9b34fb'
    ];
    const BT_LAST_NAME_KEY = 'halimpay_bt_printer_name';

    function esc(v) {
      return String(v ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    }

    function asciiClean(str) {
      return String(str || '-')
        .replace(/[^\x20-\x7E]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
    }

    function parseReceiptSnAndRef(rawSn, rawRefId, trxCode) {
      const clean = String(rawSn || '-').replace(/\s+/g, ' ').trim();
      let displayRef = '';
      let snPart = clean !== '' ? clean : '-';
      let tokenPart = '';

      if (clean && clean !== '-') {
        const refMatch = clean.match(/(?:^|\/|\s)Ref\s*:\s*([^\/,\s]+)/i);
        if (refMatch) {
          displayRef = refMatch[1].trim();
          snPart = clean
            .replace(/(?:^|\/|\s)Ref\s*:\s*[^\/,\s]+,?/i, '')
            .replace(/[\/,\s]+$/g, '')
            .trim() || '-';
        }

        const parts = snPart.split('/').map(s => s.trim()).filter(Boolean);
        if (parts.length >= 2 && /^[\d\s-]{16,25}$/.test(parts[0])) {
          tokenPart = parts[0];
          snPart = parts.slice(1).join(' / ');
        }
      }

      if (!displayRef && rawRefId && rawRefId !== trxCode) {
        displayRef = rawRefId;
      }

      return {
        ref: displayRef,
        sn: snPart || '-',
        token: tokenPart
      };
    }

    function formatRemainingHms(sec) {
      if (sec <= 0) return '00:00:00';
      const h = Math.floor(sec / 3600);
      const m = Math.floor((sec % 3600) / 60);
      const s = sec % 60;
      return [h, m, s].map(n => String(n).padStart(2, '0')).join(':');
    }

    function tickCountdowns() {
      const nowSec = Math.floor(Date.now() / 1000);
      let needReload = false;
      document.querySelectorAll('.pending-countdown').forEach(el => {
        const exp = Number(el.getAttribute('data-expires') || 0);
        if (exp <= 0) return;
        const rem = Math.max(0, exp - nowSec);
        el.textContent = formatRemainingHms(rem);
        if (rem <= 0) {
          needReload = true;
        }
      });
      if (needReload) {
        window.location.reload();
      }
    }

    function normalizeClientStatus(raw, rc = '', sn = '') {
      const s       = String(raw ?? '').trim().toUpperCase();
      const code    = String(rc ?? '').trim();
      const snClean = String(sn ?? '').trim();

      if (code === '00' || code === '0') return 'SUKSES';
      if (['02', '06', '07', '14', '40', '41', '42', '43', '44', '45', '47', '49', '50', '51', '52', '53', '54', '55', '56', '57', '58', '59', '60', '61', '62', '63', '64', '65', '66', '67', '68', '69', '70', '71', '72', '73', '74', '83', '84', '85', '86'].includes(code)) {
        return 'GAGAL';
      }
      if (s === '00' || s === '0' || /\b(SUKSES|SUCCESS|OK|BERHASIL|DONE|COMPLETED|SELESAI|PAID|SETTLED)\b/.test(s)) {
        return 'SUKSES';
      }
      if (['02', '06', '07', '14', '40'].includes(s) || /\b(GAGAL|FAILED|FAIL|ERROR|BATAL|REFUND|CANCELLED|CANCELED|EXPIRED)\b/.test(s)) {
        return 'GAGAL';
      }
      if (s === 'PENDING' && snClean !== '' && snClean.includes('Ref:')) {
        return 'SUKSES';
      }
      return 'PENDING';
    }

    function badgeClassForStatus(st) {
      if (st === 'SUKSES') return 'hp-status-badge inline-flex items-center px-2.5 py-1 rounded-full border text-[10px] font-extrabold shrink-0 bg-emerald-50 text-emerald-700 border-emerald-200';
      if (st === 'GAGAL')  return 'hp-status-badge inline-flex items-center px-2.5 py-1 rounded-full border text-[10px] font-extrabold shrink-0 bg-rose-50 text-rose-700 border-rose-200';
      return 'hp-status-badge inline-flex items-center px-2.5 py-1 rounded-full border text-[10px] font-extrabold shrink-0 bg-amber-50 text-amber-700 border-amber-200';
    }

    function cardBorderClassForStatus(st) {
      if (st === 'SUKSES') return 'border-l-emerald-500';
      if (st === 'GAGAL')  return 'border-l-rose-500';
      return 'border-l-amber-500';
    }

    function statusTextClass(st) {
      if (st === 'SUKSES') return 'text-emerald-700';
      if (st === 'GAGAL')  return 'text-rose-700';
      return 'text-amber-700';
    }

    function renderReceiptModalBody() {
      if (!currentReceiptData) return;
      const parsed = parseReceiptSnAndRef(
        currentReceiptData.sn,
        currentReceiptData.ref_id,
        currentReceiptData.trx_code
      );

      const topTrx = document.getElementById('receiptTrxCodeTop');
      if (topTrx) topTrx.textContent = currentReceiptData.trx_code || '-';

      const refRow = parsed.ref
        ? `<div class="flex justify-between gap-2"><span class="text-slate-500">REF ID</span><span class="font-semibold text-right text-slate-900 break-all">${esc(parsed.ref)}</span></div>`
        : '';

      const refundNote = currentReceiptData.refunded
        ? `<div class="flex justify-between gap-2"><span class="text-slate-500">REFUND</span><span class="font-bold text-emerald-700 text-right">${currentReceiptData.payment_method === 'QRIS' ? 'Masuk ke Saldo' : 'Dikembalikan'}</span></div>`
        : '';

      const tokenBlock = parsed.token
        ? `<div class="mt-2 pt-2 border-t border-dashed border-emerald-200">
             <div class="text-[10px] font-bold text-slate-500 uppercase tracking-wide mb-0.5">Token</div>
             <div class="font-extrabold text-emerald-900 break-all tracking-wider">${esc(parsed.token)}</div>
           </div>`
        : '';

      document.getElementById('receiptBody').innerHTML = `
        <div class="flex justify-between gap-2"><span class="text-slate-500">WAKTU</span><span class="font-semibold text-slate-900 text-right">${esc(currentReceiptData.created_at)}</span></div>
        ${refRow}
        <div class="flex justify-between gap-2"><span class="text-slate-500">METODE</span><span class="font-semibold text-slate-900 text-right">${esc(currentReceiptData.payment_method || 'SALDO')}</span></div>
        <div class="flex justify-between gap-2"><span class="text-slate-500">PRODUK</span><span class="font-semibold text-slate-900 text-right">${esc(currentReceiptData.product_name)}</span></div>
        <div class="flex justify-between gap-2"><span class="text-slate-500">TUJUAN</span><span class="font-bold text-slate-900 text-right">${esc(currentReceiptData.target)}</span></div>
        <div class="flex justify-between gap-2"><span class="text-slate-500">STATUS</span><span class="font-bold ${statusTextClass(currentReceiptData.status)}">${esc(currentReceiptData.status)}</span></div>
        ${refundNote}
        <div class="pt-2">
          <div class="bg-emerald-50/70 border border-emerald-200 rounded-xl px-3 py-2.5 text-left">
            <div class="text-[10px] font-bold text-slate-500 uppercase tracking-wide mb-1">Serial Number (SN) / Token</div>
            <div class="font-extrabold text-slate-900 break-all leading-relaxed">${esc(parsed.sn)}</div>
            ${tokenBlock}
          </div>
        </div>
        <div class="flex justify-between gap-2 pt-3 mt-1 border-t border-dashed border-slate-200 text-sm font-extrabold">
          <span class="text-slate-800">TOTAL BAYAR</span>
          <span class="text-slate-900">Rp ${Number(currentReceiptData.sell_price || 0).toLocaleString('id-ID')}</span>
        </div>
      `;
    }

    function applyReceiptLogo() {
      const imgEl = document.getElementById('receiptLogoImg');
      const fbEl  = document.getElementById('receiptLogoFallback');
      if (!imgEl || !fbEl) return;

      if (!HALIMPAY_LOGO_URL) {
        imgEl.classList.add('hidden');
        fbEl.classList.remove('hidden');
        return;
      }

      imgEl.crossOrigin = 'anonymous';
      imgEl.onload = () => {
        imgEl.classList.remove('hidden');
        fbEl.classList.add('hidden');
      };
      imgEl.onerror = () => {
        imgEl.classList.add('hidden');
        fbEl.classList.remove('hidden');
      };
      imgEl.src = HALIMPAY_LOGO_URL;
    }

    function openReceiptFromBtn(btn) {
      let data = null;
      try { data = JSON.parse(btn.getAttribute('data-receipt') || '{}'); } catch (e) { return; }
      const card          = btn.closest('.trx-card');
      const liveStatus    = (card?.querySelector('.hp-status-badge')?.textContent || data.status || 'PENDING').trim().toUpperCase();
      const liveSn        = (card?.querySelector('.hp-sn-cell')?.textContent || data.sn || '-').trim();
      const baseSellPrice = Number(data.sell_price || 0);

      currentReceiptData = {
        trx_code:            data.trx_code || '',
        ref_id:              data.ref_id || '',
        product_name:        data.product_name || '',
        sku:                 data.sku || '',
        target:              data.target || '',
        sell_price:          baseSellPrice,
        original_sell_price: baseSellPrice,
        payment_method:      data.payment_method || 'SALDO',
        payment_status:      data.payment_status || 'PAID',
        refunded:            Boolean(data.refunded),
        status:              liveStatus,
        sn:                  liveSn,
        created_at:          data.created_at || '',
      };

      const priceInput = document.getElementById('receiptSellPriceInput');
      if (priceInput) priceInput.value = baseSellPrice;

      applyReceiptLogo();
      const statusEl = document.getElementById('receiptShareStatus');
      if (statusEl) statusEl.textContent = '';

      renderReceiptModalBody();
      const modal = document.getElementById('receiptModal');
      modal.classList.remove('hidden');
      modal.classList.add('flex');
    }

    function onReceiptSellPriceChange(val) {
      if (!currentReceiptData) return;
      const num = parseInt(String(val || '').replace(/[^\d]/g, ''), 10);
      currentReceiptData.sell_price = Number.isFinite(num) && num >= 0 ? num : 0;
      renderReceiptModalBody();
    }

    function resetReceiptSellPrice() {
      if (!currentReceiptData) return;
      const orig = Number(currentReceiptData.original_sell_price || 0);
      currentReceiptData.sell_price = orig;
      const priceInput = document.getElementById('receiptSellPriceInput');
      if (priceInput) priceInput.value = orig;
      renderReceiptModalBody();
    }

    function closeReceiptModal() {
      const modal = document.getElementById('receiptModal');
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }

    function escPosLineKV(label, value, width = 32) {
      const l = asciiClean(label);
      const v = asciiClean(value);
      const space = width - l.length - v.length;
      if (space >= 1) {
        return l + ' '.repeat(space) + v + '\n';
      }
      let out = l + ':\n';
      for (let i = 0; i < v.length; i += width) {
        out += v.slice(i, i + width) + '\n';
      }
      return out;
    }

    function buildEscPosBytes(d) {
      const W = 32;
      const sep = '-'.repeat(W) + '\n';
      const encoder = new TextEncoder();
      const chunks = [];

      const push = (arr) => chunks.push(new Uint8Array(arr));
      const text = (str) => chunks.push(encoder.encode(str));

      const parsed = parseReceiptSnAndRef(d.sn, d.ref_id, d.trx_code);

      push([0x1B, 0x40]);
      push([0x1B, 0x45, 0x01]);
      push([0x1B, 0x47, 0x01]);

      push([0x1B, 0x61, 0x01]);
      push([0x1D, 0x21, 0x11]);
      text('HalimPay\n');
      push([0x1D, 0x21, 0x00]);
      text('STRUK TRANSAKSI\n');
      text(asciiClean(d.trx_code || '-') + '\n');
      text(sep);

      push([0x1B, 0x61, 0x00]);
      text(escPosLineKV('WAKTU', d.created_at || '-', W));
      if (parsed.ref) {
        text(escPosLineKV('REF ID', parsed.ref, W));
      }
      text(escPosLineKV('METODE', d.payment_method || 'SALDO', W));
      text(escPosLineKV('PRODUK', d.product_name || '-', W));
      text(escPosLineKV('TUJUAN', d.target || '-', W));
      text(escPosLineKV('STATUS', d.status || '-', W));
      if (d.refunded) {
        text(escPosLineKV('REFUND', d.payment_method === 'QRIS' ? 'Masuk ke Saldo' : 'Dikembalikan', W));
      }
      text(sep);

      const snClean = asciiClean(parsed.sn || '-');
      text('SN:\n');
      for (let i = 0; i < snClean.length; i += W) {
        text(snClean.slice(i, i + W) + '\n');
      }

      if (parsed.token) {
        const tokClean = asciiClean(parsed.token);
        text('\n');
        text('TOKEN:\n');
        for (let i = 0; i < tokClean.length; i += W) {
          text(tokClean.slice(i, i + W) + '\n');
        }
      }
      text(sep);

      push([0x1D, 0x21, 0x01]);
      const totalStr = 'Rp ' + Number(d.sell_price || 0).toLocaleString('id-ID');
      text(escPosLineKV('TOTAL BAYAR', totalStr, W));
      push([0x1D, 0x21, 0x00]);
      text(sep);

      push([0x1B, 0x61, 0x01]);
      text('HalimPay\n');
      text('Terima kasih atas\n');
      text('kepercayaannya.\n');
      text('Ditunggu next order-nya!\n');
      text('\n\n\n');

      push([0x1B, 0x45, 0x00]);
      push([0x1B, 0x47, 0x00]);
      push([0x1D, 0x56, 0x41, 0x03]);

      const totalLen = chunks.reduce((sum, c) => sum + c.length, 0);
      const merged = new Uint8Array(totalLen);
      let offset = 0;
      for (const c of chunks) {
        merged.set(c, offset);
        offset += c.length;
      }
      return merged;
    }

    async function findWritableCharacteristic(server) {
      for (const uuid of BT_SERVICES) {
        try {
          const service = await server.getPrimaryService(uuid);
          const chars = await service.getCharacteristics();
          const writable = chars.find(c => c.properties.write || c.properties.writeWithoutResponse);
          if (writable) return writable;
        } catch (e) {}
      }
      const allServices = await server.getPrimaryServices();
      for (const service of allServices) {
        const chars = await service.getCharacteristics();
        const writable = chars.find(c => c.properties.write || c.properties.writeWithoutResponse);
        if (writable) return writable;
      }
      throw new Error('Characteristic write tidak ditemukan.');
    }

    async function connectBtPrinter(statusEl) {
      if (!navigator.bluetooth) {
        throw new Error('Browser tidak mendukung Web Bluetooth. Gunakan Chrome/Edge Android.');
      }

      if (btDevice && btDevice.gatt && btDevice.gatt.connected && btCharacteristic) {
        return btCharacteristic;
      }

      if (!btDevice && navigator.bluetooth.getDevices) {
        try {
          const lastName = localStorage.getItem(BT_LAST_NAME_KEY) || '';
          const devices = await navigator.bluetooth.getDevices();
          const matched = devices.find(d => !lastName || d.name === lastName);
          if (matched) {
            if (statusEl) statusEl.textContent = 'Menyambung ulang ke ' + (matched.name || 'printer') + '...';
            const server = await matched.gatt.connect();
            btDevice = matched;
            btCharacteristic = await findWritableCharacteristic(server);
            return btCharacteristic;
          }
        } catch (e) {}
      }

      if (statusEl) statusEl.textContent = 'Pilih printer thermal Bluetooth...';
      const device = await navigator.bluetooth.requestDevice({
        acceptAllDevices: true,
        optionalServices: BT_SERVICES
      });

      device.addEventListener('gattserverdisconnected', () => {
        btCharacteristic = null;
      });

      const server = await device.gatt.connect();
      btDevice = device;
      btCharacteristic = await findWritableCharacteristic(server);
      if (device.name) {
        try { localStorage.setItem(BT_LAST_NAME_KEY, device.name); } catch (e) {}
      }
      return btCharacteristic;
    }

    async function writeEscPosChunks(char, bytes) {
      const CHUNK_SIZE = 100;
      for (let i = 0; i < bytes.length; i += CHUNK_SIZE) {
        const slice = bytes.slice(i, i + CHUNK_SIZE);
        if (char.properties.writeWithoutResponse) {
          await char.writeValueWithoutResponse(slice);
        } else {
          await char.writeValue(slice);
        }
        await new Promise(r => setTimeout(r, 25));
      }
    }

    async function printReceiptEscPos() {
      if (!currentReceiptData) return;
      const statusEl = document.getElementById('receiptShareStatus');
      const btn = document.getElementById('btnPrintEscPos');

      if (btn) btn.disabled = true;
      try {
        const char = await connectBtPrinter(statusEl);
        if (statusEl) statusEl.textContent = 'Mengirim struk ke printer...';
        const bytes = buildEscPosBytes(currentReceiptData);
        await writeEscPosChunks(char, bytes);
        if (statusEl) statusEl.textContent = 'Struk berhasil dicetak ke printer thermal.';
      } catch (err) {
        if (err && err.name === 'NotFoundError') {
          if (statusEl) statusEl.textContent = 'Pemilihan printer dibatalkan.';
        } else {
          if (statusEl) statusEl.textContent = 'Gagal cetak ESC/POS: ' + (err?.message || err);
        }
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    function buildPoliteShareText() {
      return 'Terima kasih atas kepercayaannya, ditunggu next order berikutnya ya!';
    }

    function loadLogoImageForCanvas() {
      return new Promise((resolve) => {
        if (!HALIMPAY_LOGO_URL) return resolve(null);
        const img = new Image();
        img.crossOrigin = 'anonymous';
        const timer = setTimeout(() => resolve(null), 2500);
        img.onload = () => {
          clearTimeout(timer);
          resolve(img);
        };
        img.onerror = () => {
          clearTimeout(timer);
          resolve(null);
        };
        img.src = HALIMPAY_LOGO_URL;
      });
    }

    function drawRoundedRect(ctx, x, y, w, h, r) {
      ctx.beginPath();
      ctx.moveTo(x + r, y);
      ctx.arcTo(x + w, y, x + w, y + h, r);
      ctx.arcTo(x + w, y + h, x, y + h, r);
      ctx.arcTo(x, y + h, x, y, r);
      ctx.arcTo(x, y, x + w, y, r);
      ctx.closePath();
    }

    function wrapText(ctx, text, maxWidth) {
      const words = String(text || '-').split(/\s+/);
      const lines = [];
      let line = '';
      for (const word of words) {
        const test = line ? line + ' ' + word : word;
        if (ctx.measureText(test).width > maxWidth && line) {
          lines.push(line);
          line = word;
        } else {
          line = test;
        }
      }
      if (line) lines.push(line);
      return lines;
    }

    function wrapChars(ctx, text, maxWidth) {
      const str = String(text || '-');
      const lines = [];
      let line = '';
      for (const ch of str) {
        const test = line + ch;
        if (ctx.measureText(test).width > maxWidth && line) {
          lines.push(line);
          line = ch;
        } else {
          line = test;
        }
      }
      if (line) lines.push(line);
      return lines;
    }

    async function renderReceiptPngBlob(d) {
      const width = 720;
      const boxX = 36;
      const boxW = width - boxX * 2;
      const padX = boxX + 28;
      const parsed = parseReceiptSnAndRef(d.sn, d.ref_id, d.trx_code);

      const rows = [
        ['WAKTU', d.created_at || '-'],
      ];
      if (parsed.ref) {
        rows.push(['REF ID', parsed.ref]);
      }
      rows.push(
        ['METODE', d.payment_method || 'SALDO'],
        ['PRODUK', d.product_name || '-'],
        ['TUJUAN', d.target || '-'],
        ['STATUS', d.status || '-']
      );
      if (d.refunded) {
        rows.push(['REFUND', d.payment_method === 'QRIS' ? 'Masuk ke Saldo' : 'Dikembalikan']);
      }

      const measureCanvas = document.createElement('canvas');
      const mCtx = measureCanvas.getContext('2d');
      mCtx.font = 'bold 20px monospace';

      let rowsHeight = 0;
      const rowMetrics = rows.map(([label, val]) => {
        const lines = wrapText(mCtx, val, 390);
        const h = Math.max(36, lines.length * 28 + 10);
        rowsHeight += h;
        return { label, val, lines, h };
      });

      const snLines = wrapChars(mCtx, parsed.sn || '-', boxW - 96);
      const tokenLines = parsed.token ? wrapChars(mCtx, parsed.token, boxW - 96) : [];
      const snBoxH = 44 + Math.max(1, snLines.length) * 28 + (tokenLines.length ? (38 + tokenLines.length * 28) : 0) + 18;

      const headerH = 260;
      const boxPadTop = 28;
      const totalH = 74;
      const boxH = boxPadTop + rowsHeight + 14 + snBoxH + 22 + totalH;
      const footerH = 128;
      const height = headerH + 28 + boxH + 34 + footerH;

      const canvas = document.createElement('canvas');
      const ctx = canvas.getContext('2d');
      canvas.width = width;
      canvas.height = height;

      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, width, height);

      const logoImg = await loadLogoImageForCanvas();
      const logoSize = 96;
      const logoX = (width - logoSize) / 2;
      const logoY = 34;
      if (logoImg && logoImg.naturalWidth > 0 && logoImg.naturalHeight > 0) {
        try {
          const ratio = Math.min(logoSize / logoImg.naturalWidth, logoSize / logoImg.naturalHeight);
          const drawW = logoImg.naturalWidth * ratio;
          const drawH = logoImg.naturalHeight * ratio;
          ctx.drawImage(logoImg, (width - drawW) / 2, logoY + (logoSize - drawH) / 2, drawW, drawH);
        } catch (e) {}
      } else {
        drawRoundedRect(ctx, logoX, logoY, logoSize, logoSize, 18);
        ctx.fillStyle = '#047857';
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.font = 'bold 40px monospace';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('HP', width / 2, logoY + logoSize / 2 + 2);
      }

      ctx.textBaseline = 'alphabetic';
      ctx.font = 'bold 38px monospace';
      const wHalim = ctx.measureText('Halim').width;
      const wPay = ctx.measureText('Pay').width;
      const startBrandX = (width - (wHalim + wPay)) / 2;
      ctx.textAlign = 'left';
      ctx.fillStyle = '#047857';
      ctx.fillText('Halim', startBrandX, 174);
      ctx.fillStyle = '#d97706';
      ctx.fillText('Pay', startBrandX + wHalim, 174);

      ctx.textAlign = 'center';
      ctx.fillStyle = '#0f172a';
      ctx.font = 'bold 21px monospace';
      ctx.fillText('STRUK TRANSAKSI', width / 2, 208);

      ctx.fillStyle = '#d97706';
      ctx.font = 'bold 18px monospace';
      ctx.fillText(d.trx_code || '-', width / 2, 238);

      ctx.setLineDash([7, 7]);
      ctx.strokeStyle = '#cbd5e1';
      ctx.lineWidth = 2;
      ctx.beginPath();
      ctx.moveTo(boxX, headerH);
      ctx.lineTo(width - boxX, headerH);
      ctx.stroke();
      ctx.setLineDash([]);

      const boxY = headerH + 28;
      ctx.setLineDash([7, 6]);
      drawRoundedRect(ctx, boxX, boxY, boxW, boxH, 20);
      ctx.strokeStyle = '#cbd5e1';
      ctx.lineWidth = 2;
      ctx.stroke();
      ctx.setLineDash([]);

      let y = boxY + boxPadTop + 20;
      for (const item of rowMetrics) {
        ctx.fillStyle = '#64748b';
        ctx.font = '600 18px monospace';
        ctx.textAlign = 'left';
        ctx.fillText(item.label, padX, y);

        ctx.font = 'bold 20px monospace';
        ctx.textAlign = 'right';
        ctx.fillStyle = item.label === 'STATUS'
          ? (item.val === 'SUKSES' ? '#047857' : (item.val === 'GAGAL' ? '#be123c' : '#b45309'))
          : (item.label === 'REFUND' ? '#047857' : '#0f172a');

        item.lines.forEach((line, idx) => {
          ctx.fillText(line, width - padX, y + idx * 28);
        });
        y += item.h;
      }

      const snBoxX = padX;
      const snBoxY = y - 6;
      const snBoxW = width - padX * 2;
      drawRoundedRect(ctx, snBoxX, snBoxY, snBoxW, snBoxH, 14);
      ctx.fillStyle = '#f0fdf4';
      ctx.fill();
      ctx.lineWidth = 1.5;
      ctx.strokeStyle = '#a7f3d0';
      ctx.stroke();

      let sy = snBoxY + 28;
      ctx.textAlign = 'left';
      ctx.fillStyle = '#64748b';
      ctx.font = 'bold 15px monospace';
      ctx.fillText('SERIAL NUMBER (SN) / TOKEN', snBoxX + 18, sy);

      sy += 30;
      ctx.fillStyle = '#0f172a';
      ctx.font = 'bold 19px monospace';
      snLines.forEach((line) => {
        ctx.fillText(line, snBoxX + 18, sy);
        sy += 28;
      });

      if (tokenLines.length) {
        sy += 4;
        ctx.fillStyle = '#64748b';
        ctx.font = 'bold 14px monospace';
        ctx.fillText('TOKEN', snBoxX + 18, sy);
        sy += 28;
        ctx.fillStyle = '#065f46';
        ctx.font = 'bold 19px monospace';
        tokenLines.forEach((line) => {
          ctx.fillText(line, snBoxX + 18, sy);
          sy += 28;
        });
      }

      const totalLineY = boxY + boxH - 28;
      ctx.setLineDash([5, 5]);
      ctx.strokeStyle = '#e2e8f0';
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.moveTo(padX, totalLineY - 34);
      ctx.lineTo(width - padX, totalLineY - 34);
      ctx.stroke();
      ctx.setLineDash([]);

      ctx.textAlign = 'left';
      ctx.fillStyle = '#1e293b';
      ctx.font = 'bold 22px monospace';
      ctx.fillText('TOTAL BAYAR', padX, totalLineY);
      ctx.textAlign = 'right';
      ctx.fillStyle = '#0f172a';
      ctx.fillText('Rp ' + Number(d.sell_price || 0).toLocaleString('id-ID'), width - padX, totalLineY);

      const sepBottomY = boxY + boxH + 28;
      ctx.setLineDash([7, 7]);
      ctx.strokeStyle = '#cbd5e1';
      ctx.lineWidth = 2;
      ctx.beginPath();
      ctx.moveTo(boxX, sepBottomY);
      ctx.lineTo(width - boxX, sepBottomY);
      ctx.stroke();
      ctx.setLineDash([]);

      const fy = sepBottomY + 42;
      ctx.font = 'bold 28px monospace';
      const fwHalim = ctx.measureText('Halim').width;
      const fwPay = ctx.measureText('Pay').width;
      const fStartX = (width - (fwHalim + fwPay)) / 2;
      ctx.textAlign = 'left';
      ctx.fillStyle = '#047857';
      ctx.fillText('Halim', fStartX, fy);
      ctx.fillStyle = '#d97706';
      ctx.fillText('Pay', fStartX + fwHalim, fy);

      ctx.textAlign = 'center';
      ctx.fillStyle = '#475569';
      ctx.font = '600 17px monospace';
      ctx.fillText('Terima kasih atas kepercayaannya.', width / 2, fy + 34);
      ctx.fillText('Ditunggu next order-nya!', width / 2, fy + 58);

      return new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
    }

    async function shareReceiptPng() {
      if (!currentReceiptData) return;
      const statusEl = document.getElementById('receiptShareStatus');
      const btn      = document.getElementById('btnSharePng');
      const textMsg  = buildPoliteShareText();
      const fileName = `struk-halimpay-${(currentReceiptData.trx_code || 'transaksi').replace(/[^a-zA-Z0-9_-]/g, '')}.png`;

      if (btn) btn.disabled = true;
      if (statusEl) statusEl.textContent = 'Menyiapkan gambar PNG...';

      try {
        const blob = await renderReceiptPngBlob(currentReceiptData);
        if (!blob) throw new Error('Gagal membuat PNG');

        const file = new File([blob], fileName, { type: 'image/png' });
        if (navigator.canShare && navigator.canShare({ files: [file] })) {
          await navigator.share({
            title: 'Struk HalimPay',
            text: textMsg,
            files: [file],
          });
          if (statusEl) statusEl.textContent = 'Struk PNG berhasil dibagikan.';
        } else {
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = fileName;
          document.body.appendChild(a);
          a.click();
          a.remove();
          setTimeout(() => URL.revokeObjectURL(url), 1500);

          try { await navigator.clipboard?.writeText(textMsg); } catch (e) {}
          if (statusEl) statusEl.textContent = 'PNG diunduh & ucapan sopan disalin ke clipboard.';
        }
      } catch (err) {
        if (statusEl) statusEl.textContent = 'Gagal membagikan PNG. Silakan coba Cetak.';
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    let isSyncing = false;
    let pendingTimer = null;

    async function syncPendingBatch() {
      if (isSyncing) return true;
      const pendingCards = Array.from(document.querySelectorAll('#trxGrid .trx-card[data-trx]')).filter(c => {
        const st = (c.querySelector('.hp-status-badge')?.textContent || '').trim().toUpperCase();
        return st === 'PENDING';
      });
      if (pendingCards.length === 0) return false;

      isSyncing = true;
      let stillPending = false;

      try {
        for (let i = 0; i < pendingCards.length; i++) {
          const card  = pendingCards[i];
          const code  = card.getAttribute('data-trx') || '';
          const refId = card.getAttribute('data-ref') || code;
          if (!code) continue;

          try {
            const qs = new URLSearchParams({
              action: 'check_status',
              trx_code: code,
              ref_id: refId,
              _t: Date.now()
            });
            const res = await fetch(`api.php?${qs.toString()}`, {
              cache: 'no-store',
              headers: { 'Cache-Control': 'no-cache' }
            });
            if (!res.ok) { stillPending = true; continue; }

            const data = await res.json();
            if (!data) { stillPending = true; continue; }

            const nextSn     = String(data.sn || data.serial_number || '').trim();
            const rawSt      = data.trx_status || data.status_trx || (typeof data.status === 'string' ? data.status : 'PENDING');
            const nextSt     = normalizeClientStatus(rawSt, data.rc || '', nextSn);
            const payMethod  = String(data.payment_method || card.getAttribute('data-pay-method') || 'SALDO').toUpperCase();
            const payStatus  = String(data.payment_status || card.getAttribute('data-pay-status') || 'PAID').toUpperCase();
            const rowPrice   = Number(card.getAttribute('data-price') || 0);
            const isRefunded = (nextSt === 'GAGAL' && rowPrice > 0 && (payMethod === 'SALDO' || (payMethod === 'QRIS' && payStatus === 'PAID')));

            card.setAttribute('data-pay-method', payMethod);
            card.setAttribute('data-pay-status', payStatus);

            card.classList.remove('border-l-emerald-500', 'border-l-rose-500', 'border-l-amber-500');
            card.classList.add(cardBorderClassForStatus(nextSt));

            const badge = card.querySelector('.hp-status-badge');
            if (badge) {
              badge.textContent = nextSt;
              badge.className = badgeClassForStatus(nextSt);
            }

            const noteEl = card.querySelector('.hp-status-note');
            if (noteEl && isRefunded) {
              noteEl.innerHTML = `<div class="text-[10px] text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-2.5 py-1 font-semibold">${payMethod === 'QRIS' ? 'QRIS masuk ke saldo' : 'Saldo dikembalikan'}</div>`;
            }

            const snCell = card.querySelector('.hp-sn-cell');
            if (snCell && nextSn !== '') {
              snCell.textContent = nextSn;
            }

            const receiptBtn = card.querySelector('button[data-receipt]');
            if (receiptBtn) {
              try {
                const parsed = JSON.parse(receiptBtn.getAttribute('data-receipt') || '{}');
                parsed.status = nextSt;
                parsed.payment_method = payMethod;
                parsed.payment_status = payStatus;
                parsed.refunded = isRefunded;
                if (nextSn !== '') parsed.sn = nextSn;
                receiptBtn.setAttribute('data-receipt', JSON.stringify(parsed));
              } catch (e) {}
            }

            if (currentReceiptData && currentReceiptData.trx_code === code) {
              currentReceiptData.status = nextSt;
              currentReceiptData.payment_method = payMethod;
              currentReceiptData.payment_status = payStatus;
              currentReceiptData.refunded = isRefunded;
              if (nextSn !== '') currentReceiptData.sn = nextSn;
              renderReceiptModalBody();
            }

            if (nextSt === 'PENDING') {
              stillPending = true;
            } else if (ACTIVE_STATUS_FILTER !== 'ALL' && ACTIVE_STATUS_FILTER !== nextSt) {
              card.remove();
            }
          } catch (e) {
            stillPending = true;
          }
        }
      } finally {
        isSyncing = false;
      }
      return stillPending;
    }

    async function pollPendingLoop(attempt = 1) {
      if (pendingTimer) clearTimeout(pendingTimer);
      const still = await syncPendingBatch();
      if (still) {
        const delay = attempt <= 4 ? 5000 : (attempt <= 12 ? 10000 : 30000);
        pendingTimer = setTimeout(() => pollPendingLoop(attempt + 1), delay);
      }
    }

    tickCountdowns();
    setInterval(tickCountdowns, 1000);

    if (PENDING_CODES.length > 0) {
      pendingTimer = setTimeout(() => pollPendingLoop(1), 1000);
    }

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') {
        pollPendingLoop(1);
      }
    });
    window.addEventListener('online', () => {
      pollPendingLoop(1);
    });
    window.addEventListener('pageshow', (event) => {
      if (event.persisted) {
        window.location.reload();
      }
    });
  </script>
</body>
</html>
