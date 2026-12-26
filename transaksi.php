<?php
// transaksi.php - Panel Admin Manajemen & Update Transaksi HalimPay
// Kompatibel PHP 7.3+ / 8.x, Asia/Jakarta
date_default_timezone_set('Asia/Jakarta');
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/api.php';

$sessUid  = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole = strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? '')));

if ($sessUid <= 0) {
    header('Location: login-daftar.php');
    exit;
}

if ($sessRole !== 'admin') {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>Akses Ditolak</title></head><body style="font-family:monospace;text-align:center;padding:40px;background:#f1f5f9;"><h2>403 — Khusus Admin</h2><p>Anda tidak memiliki izin mengakses halaman ini.</p><a href="index.php">Kembali ke Beranda</a></body></html>';
    exit;
}

if (empty($dbReady) || !($pdo instanceof PDO)) {
    die('Database belum siap.');
}

hpEnsureTables($pdo);
if (!hpColumnExists($pdo, 'halimpay_transactions', 'is_refunded')) {
    $pdo->exec("ALTER TABLE `halimpay_transactions` ADD COLUMN `is_refunded` TINYINT(1) NOT NULL DEFAULT 0");
}

// ============================================================
// PROSES UPDATE DATA TRANSAKSI (POST AJAX)
// ============================================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = strtolower(trim((string)($_POST['action'] ?? '')));

    if ($action === 'update_trx') {
        header('Content-Type: application/json; charset=utf-8');
        $trxId      = (int)($_POST['id'] ?? 0);
        $newStatus  = strtoupper(trim((string)($_POST['status'] ?? 'PENDING')));
        $newPaySt   = strtoupper(trim((string)($_POST['payment_status'] ?? 'PAID')));
        $newPayMeth = strtoupper(trim((string)($_POST['payment_method'] ?? 'SALDO')));
        $newSn      = trim((string)($_POST['sn'] ?? ''));
        $newTarget  = trim((string)($_POST['target'] ?? ''));
        $doRefund   = !empty($_POST['do_refund']) && (string)$_POST['do_refund'] === '1';

        $allowedStatus  = ['PENDING', 'SUKSES', 'GAGAL'];
        $allowedPaySt   = ['PAID', 'UNPAID', 'EXPIRED'];
        $allowedPayMeth = ['SALDO', 'QRIS'];

        if ($trxId <= 0) {
            echo json_encode(['ok' => false, 'message' => 'ID transaksi tidak valid.']);
            exit;
        }
        if (!in_array($newStatus, $allowedStatus, true)) {
            $newStatus = 'PENDING';
        }
        if (!in_array($newPaySt, $allowedPaySt, true)) {
            $newPaySt = 'PAID';
        }
        if (!in_array($newPayMeth, $allowedPayMeth, true)) {
            $newPayMeth = 'SALDO';
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT * FROM halimpay_transactions WHERE id = :id LIMIT 1 FOR UPDATE");
            $stmt->execute([':id' => $trxId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $pdo->rollBack();
                echo json_encode(['ok' => false, 'message' => 'Transaksi tidak ditemukan.']);
                exit;
            }

            $userId       = (int)$row['user_id'];
            $sellPrice    = (int)($row['sell_price'] ?? ($row['price'] ?? 0));
            $alreadyRef   = (int)($row['is_refunded'] ?? 0) === 1;
            $refundedNow  = false;
            $isRefundedDb = $alreadyRef ? 1 : 0;

            if ($doRefund && !$alreadyRef && $sellPrice > 0 && $userId > 0) {
                $pdo->prepare("UPDATE halimpay_users SET balance = balance + :amt WHERE id = :uid")
                    ->execute([':amt' => $sellPrice, ':uid' => $userId]);
                $isRefundedDb = 1;
                $refundedNow  = true;
            }

            $upd = $pdo->prepare("
                UPDATE halimpay_transactions
                SET status         = :status,
                    payment_status = :pay_st,
                    payment_method = :pay_meth,
                    sn             = :sn,
                    serial_number  = :sn2,
                    target_number  = :tgt,
                    target         = :tgt2,
                    is_refunded    = :ref,
                    updated_at     = NOW()
                WHERE id = :id
            ");
            $upd->execute([
                ':status'   => $newStatus,
                ':pay_st'   => $newPaySt,
                ':pay_meth' => $newPayMeth,
                ':sn'       => $newSn,
                ':sn2'      => $newSn,
                ':tgt'      => $newTarget,
                ':tgt2'     => $newTarget,
                ':ref'      => $isRefundedDb,
                ':id'       => $trxId,
            ]);

            $pdo->commit();

            $msg = 'Data transaksi berhasil diperbarui.';
            if ($refundedNow) {
                $msg .= ' Saldo Rp ' . number_format($sellPrice, 0, ',', '.') . ' telah di-refund ke akun user.';
            }

            echo json_encode(['ok' => true, 'message' => $msg]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('transaksi.php update error: ' . $e->getMessage());
            echo json_encode(['ok' => false, 'message' => 'Gagal memperbarui transaksi: ' . $e->getMessage()]);
        }
        exit;
    }
}

// ============================================================
// HELPER PENERJEMAH RAW RESPONSE PROVIDER KE BAHASA JELAS
// ============================================================
function hpFormatRawResponse($raw, $fallbackStatus = 'PENDING')
{
    $rawStr = trim((string)$raw);
    if ($rawStr === '') {
        return [
            'label' => 'Belum ada respon',
            'detail' => 'Menunggu balasan dari provider.',
            'tone' => 'slate',
        ];
    }

    $decoded = json_decode($rawStr, true);
    if (is_array($decoded)) {
        // Ambil objek data jika dibungkus { data: { ... } }
        $d = (isset($decoded['data']) && is_array($decoded['data'])) ? $decoded['data'] : $decoded;

        $msg    = trim((string)($d['message'] ?? ($d['msg'] ?? ($d['ket'] ?? ($d['keterangan'] ?? ($d['desc'] ?? ''))))));
        $status = strtoupper(trim((string)($d['status'] ?? ($decoded['status'] ?? $fallbackStatus))));
        $sn     = trim((string)($d['sn'] ?? ($d['serial_number'] ?? ($d['token'] ?? ''))));
        $rc     = trim((string)($d['rc'] ?? ($decoded['rc'] ?? '')));

        if (strpos($status, 'SUKSES') !== false || strpos($status, 'SUCCESS') !== false || $rc === '00') {
            $label = 'Sukses dari Provider';
            $tone  = 'emerald';
        } elseif (strpos($status, 'GAGAL') !== false || strpos($status, 'FAIL') !== false || strpos($status, 'ERROR') !== false) {
            $label = 'Gagal dari Provider';
            $tone  = 'rose';
        } elseif (strpos($status, 'PENDING') !== false || strpos($status, 'PROCESS') !== false || $rc === '03') {
            $label = 'Sedang Diproses';
            $tone  = 'amber';
        } else {
            $label = $status !== '' ? ('Status: ' . $status) : 'Respon Diterima';
            $tone  = 'slate';
        }

        $parts = [];
        if ($msg !== '') {
            $parts[] = $msg;
        }
        if ($sn !== '') {
            $parts[] = 'SN: ' . $sn;
        }
        if (empty($parts)) {
            $parts[] = 'Respon JSON diterima dari server.';
        }

        return [
            'label'  => $label,
            'detail' => implode(' • ', $parts),
            'tone'   => $tone,
        ];
    }

    // Jika bukan JSON (teks biasa)
    $lower = strtolower($rawStr);
    if (strpos($lower, 'sukses') !== false || strpos($lower, 'success') !== false || strpos($lower, 'berhasil') !== false) {
        $tone  = 'emerald';
        $label = 'Sukses';
    } elseif (strpos($lower, 'gagal') !== false || strpos($lower, 'fail') !== false || strpos($lower, 'error') !== false || strpos($lower, 'tidak cukup') !== false) {
        $tone  = 'rose';
        $label = 'Gagal';
    } elseif (strpos($lower, 'pending') !== false || strpos($lower, 'proses') !== false) {
        $tone  = 'amber';
        $label = 'Diproses';
    } else {
        $tone  = 'slate';
        $label = 'Info Provider';
    }

    $short = function_exists('mb_substr') ? mb_substr($rawStr, 0, 90) : substr($rawStr, 0, 90);
    if (strlen($rawStr) > 90) {
        $short .= '...';
    }

    return [
        'label'  => $label,
        'detail' => $short,
        'tone'   => $tone,
    ];
}

// ============================================================
// DETEKSI NAMA KOLOM MODAL & KATEGORI SECARA OTOMATIS
// ============================================================
$costCol = null;
foreach (['base_price', 'buy_price', 'modal_price', 'cost_price', 'modal', 'harga_modal'] as $c) {
    if (hpColumnExists($pdo, 'halimpay_transactions', $c)) {
        $costCol = $c;
        break;
    }
}

$sellCol = hpColumnExists($pdo, 'halimpay_transactions', 'sell_price') ? 'sell_price' : 'price';

$catCol = null;
foreach (['category', 'kategori', 'product_category', 'type', 'brand'] as $c) {
    if (hpColumnExists($pdo, 'halimpay_transactions', $c)) {
        $catCol = $c;
        break;
    }
}

// ============================================================
// FILTER PERIODE WAKTU (HARI INI, DINI HARI, KEMARIN, 7 HARI, PER TANGGAL)
// ============================================================
$period     = strtolower(trim((string)($_GET['period'] ?? 'today')));
$customDate = trim((string)($_GET['date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $customDate)) {
    $customDate = date('Y-m-d');
}

$allowedPeriods = ['today', 'dini_hari', 'yesterday', '7d', 'date', 'all'];
if (!in_array($period, $allowedPeriods, true)) {
    $period = 'today';
}

$dateWhere  = [];
$dateArgs   = [];
$periodText = 'Semua Waktu';

if ($period === 'today') {
    $todayStr             = date('Y-m-d');
    $dateWhere[]          = 'DATE(created_at) = :d_start';
    $dateArgs[':d_start'] = $todayStr;
    $periodText           = 'Hari Ini (' . date('d/m/Y') . ')';
} elseif ($period === 'dini_hari') {
    $todayStr              = date('Y-m-d');
    $dateWhere[]           = 'created_at >= :dt_start AND created_at <= :dt_end';
    $dateArgs[':dt_start'] = $todayStr . ' 00:00:00';
    $dateArgs[':dt_end']   = $todayStr . ' 05:59:59';
    $periodText            = 'Dini Hari (' . date('d/m/Y') . ' 00:00-05:59)';
} elseif ($period === 'yesterday') {
    $yestStr              = date('Y-m-d', strtotime('-1 day'));
    $dateWhere[]          = 'DATE(created_at) = :d_start';
    $dateArgs[':d_start'] = $yestStr;
    $periodText           = 'Kemarin (' . date('d/m/Y', strtotime('-1 day')) . ')';
} elseif ($period === '7d') {
    $start7                = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
    $end7                  = date('Y-m-d') . ' 23:59:59';
    $dateWhere[]           = 'created_at >= :dt_start AND created_at <= :dt_end';
    $dateArgs[':dt_start'] = $start7;
    $dateArgs[':dt_end']   = $end7;
    $periodText            = '7 Hari Terakhir';
} elseif ($period === 'date') {
    $dateWhere[]          = 'DATE(created_at) = :d_start';
    $dateArgs[':d_start'] = $customDate;
    $periodText           = 'Tanggal ' . date('d/m/Y', strtotime($customDate));
}

$dateWhereSql = !empty($dateWhere) ? ('WHERE ' . implode(' AND ', $dateWhere)) : '';

// ============================================================
// REKAP STATUS & KEUANGAN GLOBAL + PER KATEGORI (SESUAI PERIODE)
// ============================================================
$costExpr = $costCol ? "COALESCE(`{$costCol}`, 0)" : "0";
$sellExpr = "COALESCE(`{$sellCol}`, 0)";

$sumStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(UPPER(TRIM(status)) = 'PENDING') AS cnt_pending,
        SUM(UPPER(TRIM(status)) = 'SUKSES')  AS cnt_sukses,
        SUM(UPPER(TRIM(status)) = 'GAGAL')   AS cnt_gagal,
        SUM(CASE WHEN UPPER(TRIM(status)) = 'SUKSES' THEN {$costExpr} ELSE 0 END) AS total_modal,
        SUM(CASE WHEN UPPER(TRIM(status)) = 'SUKSES' THEN {$sellExpr} ELSE 0 END) AS total_jual
    FROM halimpay_transactions
    {$dateWhereSql}
");
$sumStmt->execute($dateArgs);
$sumRow = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total' => 0, 'cnt_pending' => 0, 'cnt_sukses' => 0, 'cnt_gagal' => 0,
    'total_modal' => 0, 'total_jual' => 0
];

$totalModalGlobal = (int)$sumRow['total_modal'];
$totalJualGlobal  = (int)$sumRow['total_jual'];
$totalLabaGlobal  = $costCol ? ($totalJualGlobal - $totalModalGlobal) : 0;

$catRecap = [
    'Pulsa'      => ['trx' => 0, 'modal' => 0, 'jual' => 0, 'laba' => 0, 'accent' => '#0ea5e9', 'badge' => 'PLS', 'badge_bg' => 'bg-sky-50 text-sky-600'],
    'Paket Data' => ['trx' => 0, 'modal' => 0, 'jual' => 0, 'laba' => 0, 'accent' => '#8b5cf6', 'badge' => 'DTA', 'badge_bg' => 'bg-violet-50 text-violet-600'],
    'Token PLN'  => ['trx' => 0, 'modal' => 0, 'jual' => 0, 'laba' => 0, 'accent' => '#f59e0b', 'badge' => 'PLN', 'badge_bg' => 'bg-amber-50 text-amber-600'],
    'Lainnya'    => ['trx' => 0, 'modal' => 0, 'jual' => 0, 'laba' => 0, 'accent' => '#10b981', 'badge' => 'LNY', 'badge_bg' => 'bg-emerald-50 text-emerald-600'],
];

$catSelect = $catCol ? "`{$catCol}` AS raw_cat" : "'' AS raw_cat";
$catWhere  = !empty($dateWhere)
    ? ('WHERE ' . implode(' AND ', $dateWhere) . " AND UPPER(TRIM(status)) = 'SUKSES'")
    : "WHERE UPPER(TRIM(status)) = 'SUKSES'";

$catStmt = $pdo->prepare("
    SELECT {$catSelect}, product_name, sku, {$costExpr} AS modal, {$sellExpr} AS jual
    FROM halimpay_transactions
    {$catWhere}
");
$catStmt->execute($dateArgs);
$catRows = $catStmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($catRows as $r) {
    $hay = strtolower(trim(($r['raw_cat'] ?? '') . ' ' . ($r['product_name'] ?? '') . ' ' . ($r['sku'] ?? '')));
    if (strpos($hay, 'data') !== false || strpos($hay, 'kuota') !== false || strpos($hay, 'paket') !== false) {
        $key = 'Paket Data';
    } elseif (strpos($hay, 'pln') !== false || strpos($hay, 'token') !== false || strpos($hay, 'listrik') !== false) {
        $key = 'Token PLN';
    } elseif (strpos($hay, 'pulsa') !== false) {
        $key = 'Pulsa';
    } else {
        $key = 'Lainnya';
    }

    $m = (int)$r['modal'];
    $j = (int)$r['jual'];
    $catRecap[$key]['trx']   += 1;
    $catRecap[$key]['modal'] += $m;
    $catRecap[$key]['jual']  += $j;
    $catRecap[$key]['laba']  += $costCol ? ($j - $m) : 0;
}

// ============================================================
// FILTER TABEL, PAGINATION (10 DATA / HALAMAN) & AMBIL DATA
// ============================================================
$filterStatus = strtoupper(trim((string)($_GET['status'] ?? 'SUKSES')));
if ($filterStatus === '') {
    $filterStatus = 'ALL';
}
$filterPaySt  = strtoupper(trim((string)($_GET['pay_status'] ?? '')));
$filterMethod = strtoupper(trim((string)($_GET['method'] ?? '')));
$search       = trim((string)($_GET['q'] ?? ''));

$perPage = 10;
$page    = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;

$where = [];
$args  = [];

if ($period === 'today') {
    $where[]          = 'DATE(t.created_at) = :d_start';
    $args[':d_start'] = date('Y-m-d');
} elseif ($period === 'dini_hari') {
    $todayStr          = date('Y-m-d');
    $where[]           = 't.created_at >= :dt_start AND t.created_at <= :dt_end';
    $args[':dt_start'] = $todayStr . ' 00:00:00';
    $args[':dt_end']   = $todayStr . ' 05:59:59';
} elseif ($period === 'yesterday') {
    $where[]          = 'DATE(t.created_at) = :d_start';
    $args[':d_start'] = date('Y-m-d', strtotime('-1 day'));
} elseif ($period === '7d') {
    $where[]           = 't.created_at >= :dt_start AND t.created_at <= :dt_end';
    $args[':dt_start'] = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
    $args[':dt_end']   = date('Y-m-d') . ' 23:59:59';
} elseif ($period === 'date') {
    $where[]          = 'DATE(t.created_at) = :d_start';
    $args[':d_start'] = $customDate;
}

if (in_array($filterStatus, ['PENDING', 'SUKSES', 'GAGAL'], true)) {
    $where[]     = 'UPPER(TRIM(t.status)) = :st';
    $args[':st'] = $filterStatus;
}
if (in_array($filterPaySt, ['PAID', 'UNPAID', 'EXPIRED'], true)) {
    $where[]     = 'UPPER(TRIM(t.payment_status)) = :ps';
    $args[':ps'] = $filterPaySt;
}
if (in_array($filterMethod, ['SALDO', 'QRIS'], true)) {
    $where[]     = 'UPPER(TRIM(t.payment_method)) = :pm';
    $args[':pm'] = $filterMethod;
}
if ($search !== '') {
    $where[]     = '(t.trx_code LIKE :q OR t.ref_id LIKE :q2 OR t.sku LIKE :q3 OR t.product_name LIKE :q4 OR t.target_number LIKE :q5 OR t.target LIKE :q6)';
    $like        = '%' . $search . '%';
    $args[':q']  = $like;
    $args[':q2'] = $like;
    $args[':q3'] = $like;
    $args[':q4'] = $like;
    $args[':q5'] = $like;
    $args[':q6'] = $like;
}

$whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

$countSql  = "SELECT COUNT(*) FROM halimpay_transactions t {$whereSql}";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($args);
$totalRows  = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT
        t.*,
        u.name AS user_name,
        u.identifier AS user_identifier
    FROM halimpay_transactions t
    LEFT JOIN halimpay_users u ON u.id = t.user_id
    {$whereSql}
    ORDER BY t.id DESC
    LIMIT {$perPage} OFFSET {$offset}
";
$stmt = $pdo->prepare($sql);
$stmt->execute($args);
$transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

function hpBuildUrl($overrides = [])
{
    $params = [
        'period'     => $_GET['period'] ?? 'today',
        'date'       => $_GET['date'] ?? date('Y-m-d'),
        'status'     => $_GET['status'] ?? 'SUKSES',
        'pay_status' => $_GET['pay_status'] ?? '',
        'method'     => $_GET['method'] ?? '',
        'q'          => $_GET['q'] ?? '',
        'page'       => $_GET['page'] ?? 1,
    ];
    foreach ($overrides as $k => $v) {
        $params[$k] = $v;
    }
    if (($params['period'] ?? '') !== 'date') {
        unset($params['date']);
    }
    foreach (['pay_status', 'method', 'q'] as $opt) {
        if ($params[$opt] === '') unset($params[$opt]);
    }
    return 'transaksi.php?' . http_build_query($params);
}

$showFrom = $totalRows > 0 ? ($offset + 1) : 0;
$showTo   = $offset + count($transactions);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Manajemen Transaksi — HalimPay Admin</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --hp-mono: 'JetBrains Mono', 'Courier New', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    }
    html, body, button, input, select, textarea, a, div, span, p, h1, h2, h3, label, table, th, td {
      font-family: var(--hp-mono) !important;
    }
    body { background: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-variant-numeric: tabular-nums; }
    .hp-stat-card {
      position: relative;
      overflow: hidden;
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 1.25rem;
      box-shadow: 0 2px 8px -2px rgba(15, 23, 42, 0.05);
    }
    .hp-stat-bar {
      position: absolute;
      left: 0;
      top: 12px;
      bottom: 12px;
      width: 4px;
      border-radius: 0 4px 4px 0;
    }
    @keyframes hpZoomIn {
      0% { opacity: 0; transform: scale(0.86); }
      100% { opacity: 1; transform: scale(1); }
    }
    .hp-zoom { animation: hpZoomIn 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
  </style>
</head>
<body class="min-h-screen pb-10">

  <!-- Header Rapi dengan Menu Hamburger -->
  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200">
    <div class="max-w-7xl mx-auto px-4 h-16 flex items-center justify-between gap-3">
      <div class="min-w-0">
        <h1 class="text-sm sm:text-base font-extrabold leading-none whitespace-nowrap truncate">
          <span class="text-[#166534]">Transaksi</span> <span class="text-[#e7a725]">Admin</span>
        </h1>
        <p class="text-[10px] sm:text-[11px] text-slate-500 mt-1 truncate">Kelola &amp; rekap transaksi HalimPay</p>
      </div>

      <button
        type="button"
        id="menuToggleBtn"
        onclick="toggleAdminMenu()"
        aria-label="Buka Menu Admin"
        class="shrink-0 w-10 h-10 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 active:scale-95 flex items-center justify-center text-slate-800 transition"
      >
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
        </svg>
      </button>
    </div>

    <!-- Dropdown Menu Hamburger -->
    <div id="adminNavMenu" class="hidden border-t border-slate-200 bg-white shadow-lg">
      <div class="max-w-7xl mx-auto px-4 py-3 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
        <a href="index.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-slate-50 hover:bg-emerald-50 hover:text-emerald-800 border border-slate-200 text-xs font-bold text-slate-800 transition">
          <span>Beranda</span>
          <span class="text-[10px] text-slate-400">index.php</span>
        </a>
        <a href="pengaturan_api.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-200 text-xs font-bold text-amber-900 transition">
          <span>Panel API</span>
          <span class="text-[10px] text-amber-700/70">pengaturan_api.php</span>
        </a>
        <a href="pengaturanproduk.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-slate-50 hover:bg-emerald-50 hover:text-emerald-800 border border-slate-200 text-xs font-bold text-slate-800 transition">
          <span>Pengaturan Produk</span>
          <span class="text-[10px] text-slate-400">pengaturanproduk.php</span>
        </a>
        <a href="settingqrs.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-slate-50 hover:bg-emerald-50 hover:text-emerald-800 border border-slate-200 text-xs font-bold text-slate-800 transition">
          <span>Setting QRIS</span>
          <span class="text-[10px] text-slate-400">settingqrs.php</span>
        </a>
        <a href="heroBerita.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-slate-50 hover:bg-emerald-50 hover:text-emerald-800 border border-slate-200 text-xs font-bold text-slate-800 transition">
          <span>Hero Berita</span>
          <span class="text-[10px] text-slate-400">heroBerita.php</span>
        </a>
        <a href="heroiklan.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-slate-50 hover:bg-emerald-50 hover:text-emerald-800 border border-slate-200 text-xs font-bold text-slate-800 transition">
          <span>Hero Iklan</span>
          <span class="text-[10px] text-slate-400">heroiklan.php</span>
        </a>
      </div>
    </div>
  </header>

  <main class="max-w-7xl mx-auto px-4 pt-5 space-y-5">

    <!-- Filter Periode Box Rekap (Auto-submit tanpa tombol Cek) -->
    <section class="bg-white border border-slate-200 rounded-2xl p-3.5 shadow-sm space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-[11px] font-extrabold uppercase tracking-wider text-slate-700">Filter Periode Rekap</span>
        <span class="text-[10px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 rounded-full">
          <?= htmlspecialchars($periodText, ENT_QUOTES, 'UTF-8') ?>
        </span>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <?php
          $periodTabs = [
            'today'     => 'Hari Ini',
            'dini_hari' => 'Dini Hari',
            'yesterday' => 'Kemarin',
            '7d'        => '7 Hari Terakhir',
            'all'       => 'Semua',
          ];
          foreach ($periodTabs as $pKey => $pLabel):
            $isActive = ($period === $pKey);
        ?>
          <a
            href="<?= htmlspecialchars(hpBuildUrl(['period' => $pKey, 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
            class="px-3 py-1.5 rounded-xl text-[11px] font-bold border transition <?= $isActive ? 'bg-slate-900 text-white border-slate-900' : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border-slate-200' ?>"
          >
            <?= $pLabel ?>
          </a>
        <?php endforeach; ?>

        <form method="GET" class="flex items-center gap-1.5 ml-auto">
          <input type="hidden" name="period" value="date" />
          <input type="hidden" name="status" value="<?= htmlspecialchars($filterStatus, ENT_QUOTES, 'UTF-8') ?>" />
          <?php if ($filterPaySt !== ''): ?><input type="hidden" name="pay_status" value="<?= htmlspecialchars($filterPaySt, ENT_QUOTES, 'UTF-8') ?>" /><?php endif; ?>
          <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" /><?php endif; ?>
          <input
            type="date"
            name="date"
            value="<?= htmlspecialchars($customDate, ENT_QUOTES, 'UTF-8') ?>"
            onchange="if(this.value) this.form.submit()"
            class="text-[11px] px-2.5 py-1.5 rounded-xl border border-slate-300 bg-slate-50 focus:bg-white cursor-pointer"
          />
        </form>
      </div>
    </section>

    <!-- Box Rekap Keuangan & Status -->
    <section class="grid grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="hp-stat-card p-4 pl-5 flex items-start justify-between gap-2">
        <span class="hp-stat-bar bg-emerald-500"></span>
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-wide text-slate-500">Laba Bersih</p>
          <p class="font-mono-num text-lg sm:text-xl font-extrabold text-emerald-600 mt-1 truncate">
            Rp <?= number_format($totalLabaGlobal, 0, ',', '.') ?>
          </p>
          <p class="text-[10px] text-slate-500 mt-1 truncate">Dari <?= (int)$sumRow['cnt_sukses'] ?> TRX Sukses</p>
        </div>
        <span class="shrink-0 w-9 h-9 rounded-full bg-emerald-50 text-emerald-600 text-[10px] font-extrabold flex items-center justify-center">Rp</span>
      </div>

      <div class="hp-stat-card p-4 pl-5 flex items-start justify-between gap-2">
        <span class="hp-stat-bar bg-indigo-500"></span>
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-wide text-slate-500">Total Jual</p>
          <p class="font-mono-num text-lg sm:text-xl font-extrabold text-indigo-600 mt-1 truncate">
            Rp <?= number_format($totalJualGlobal, 0, ',', '.') ?>
          </p>
          <p class="text-[10px] text-slate-500 mt-1 truncate"><?= htmlspecialchars($periodText, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <span class="shrink-0 w-9 h-9 rounded-full bg-indigo-50 text-indigo-600 text-[9px] font-extrabold flex items-center justify-center">JUAL</span>
      </div>

      <div class="hp-stat-card p-4 pl-5 flex items-start justify-between gap-2">
        <span class="hp-stat-bar bg-rose-500"></span>
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-wide text-slate-500">Total Modal</p>
          <p class="font-mono-num text-lg sm:text-xl font-extrabold text-rose-600 mt-1 truncate">
            Rp <?= number_format($totalModalGlobal, 0, ',', '.') ?>
          </p>
          <p class="text-[10px] text-slate-500 mt-1 truncate"><?= $costCol ? 'HPP transaksi sukses' : 'Kolom modal belum ada' ?></p>
        </div>
        <span class="shrink-0 w-9 h-9 rounded-full bg-rose-50 text-rose-600 text-[9px] font-extrabold flex items-center justify-center">MDL</span>
      </div>

      <div class="hp-stat-card p-4 pl-5 flex items-start justify-between gap-2">
        <span class="hp-stat-bar bg-sky-500"></span>
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-wide text-slate-500">Total Transaksi</p>
          <p class="font-mono-num text-lg sm:text-xl font-extrabold text-sky-600 mt-1 truncate">
            <?= (int)$sumRow['total'] ?> Trx
          </p>
          <p class="text-[10px] text-slate-500 mt-1 truncate">
            P:<?= (int)$sumRow['cnt_pending'] ?> &bull; G:<?= (int)$sumRow['cnt_gagal'] ?>
          </p>
        </div>
        <span class="shrink-0 w-9 h-9 rounded-full bg-sky-50 text-sky-600 text-[9px] font-extrabold flex items-center justify-center">TRX</span>
      </div>
    </section>

    <!-- Box Rekap Per Kategori (Pulsa, Paket Data, Token PLN, Lainnya) -->
    <section>
      <div class="flex items-center justify-between mb-2.5 px-1">
        <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-700">Rekap Per Kategori (Sukses)</h2>
        <span class="text-[10px] text-slate-500 font-semibold"><?= htmlspecialchars($periodText, ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <?php foreach ($catRecap as $label => $item): ?>
          <div class="hp-stat-card p-4 pl-5 flex flex-col justify-between gap-2.5">
            <span class="hp-stat-bar" style="background: <?= $item['accent'] ?>;"></span>
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="text-[10px] font-bold uppercase tracking-wide text-slate-500"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></p>
                <p class="font-mono-num text-base font-extrabold text-emerald-600 mt-0.5 truncate">
                  +Rp <?= number_format($item['laba'], 0, ',', '.') ?>
                </p>
                <p class="text-[10px] text-slate-500">Laba bersih</p>
              </div>
              <span class="shrink-0 w-9 h-9 rounded-full text-[9px] font-extrabold flex items-center justify-center <?= $item['badge_bg'] ?>">
                <?= $item['badge'] ?>
              </span>
            </div>
            <div class="pt-2 border-t border-slate-100 grid grid-cols-2 gap-2 text-[10px]">
              <div>
                <span class="text-slate-400 block">Modal</span>
                <b class="font-mono-num text-slate-700">Rp <?= number_format($item['modal'], 0, ',', '.') ?></b>
              </div>
              <div class="text-right">
                <span class="text-slate-400 block">Jual (<?= (int)$item['trx'] ?>x)</span>
                <b class="font-mono-num text-slate-900">Rp <?= number_format($item['jual'], 0, ',', '.') ?></b>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- Filter Tabel (Auto-submit tanpa tombol Cari) -->
    <form method="GET" id="filterForm" class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm grid grid-cols-1 sm:grid-cols-5 gap-2.5">
      <input type="hidden" name="period" value="<?= htmlspecialchars($period, ENT_QUOTES, 'UTF-8') ?>" />
      <?php if ($period === 'date'): ?><input type="hidden" name="date" value="<?= htmlspecialchars($customDate, ENT_QUOTES, 'UTF-8') ?>" /><?php endif; ?>
      <input
        type="text"
        name="q"
        id="searchInput"
        value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
        placeholder="Cari TRX, SKU, Tujuan..."
        autocomplete="off"
        class="sm:col-span-2 text-xs px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30"
      />
      <select name="status" onchange="this.form.submit()" class="text-xs px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 cursor-pointer">
        <option value="SUKSES"  <?= $filterStatus === 'SUKSES'  ? 'selected' : '' ?>>SUKSES</option>
        <option value="PENDING" <?= $filterStatus === 'PENDING' ? 'selected' : '' ?>>PENDING</option>
        <option value="GAGAL"   <?= $filterStatus === 'GAGAL'   ? 'selected' : '' ?>>GAGAL</option>
        <option value="ALL"     <?= $filterStatus === 'ALL'     ? 'selected' : '' ?>>Semua Status</option>
      </select>
      <select name="pay_status" onchange="this.form.submit()" class="text-xs px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 cursor-pointer">
        <option value="">Status Bayar</option>
        <option value="PAID"    <?= $filterPaySt === 'PAID'    ? 'selected' : '' ?>>PAID</option>
        <option value="UNPAID"  <?= $filterPaySt === 'UNPAID'  ? 'selected' : '' ?>>UNPAID</option>
        <option value="EXPIRED" <?= $filterPaySt === 'EXPIRED' ? 'selected' : '' ?>>EXPIRED</option>
      </select>
      <div class="flex">
        <a href="transaksi.php" class="w-full text-center px-3 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold border border-slate-200 transition">Reset</a>
      </div>
    </form>

    <!-- Tabel Transaksi -->
    <div class="bg-white border border-slate-200 rounded-2xl shadow-sm overflow-hidden">
      <div class="px-4 py-2.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between text-[11px] text-slate-600">
        <span>Menampilkan <b class="font-mono-num text-slate-900"><?= $showFrom ?>–<?= $showTo ?></b> dari <b class="font-mono-num text-slate-900"><?= $totalRows ?></b> transaksi</span>
        <span class="font-bold text-emerald-700">Maks. <?= $perPage ?> / halaman</span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-slate-50 border-b border-slate-200 text-[10px] uppercase text-slate-500">
              <th class="p-3 min-w-[200px]">Respon Provider</th>
              <th class="p-3">TRX / Waktu</th>
              <th class="p-3">User</th>
              <th class="p-3">Produk / SKU</th>
              <th class="p-3">Tujuan</th>
              <th class="p-3">Harga</th>
              <th class="p-3">Bayar</th>
              <th class="p-3">Status</th>
              <th class="p-3 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php if (empty($transactions)): ?>
              <tr>
                <td colspan="9" class="p-8 text-center text-slate-500">Belum ada transaksi sesuai filter.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($transactions as $t):
                $st     = strtoupper(trim((string)($t['status'] ?? 'PENDING')));
                $paySt  = strtoupper(trim((string)($t['payment_status'] ?? 'PAID')));
                $payM   = strtoupper(trim((string)($t['payment_method'] ?? 'SALDO')));
                $snVal  = trim((string)($t['sn'] ?: ($t['serial_number'] ?? '')));
                $tgtVal = trim((string)($t['target_number'] ?: ($t['target'] ?? '')));
                $price  = (int)($t['sell_price'] ?? ($t['price'] ?? 0));
                $isRef  = (int)($t['is_refunded'] ?? 0) === 1;

                $respInfo = hpFormatRawResponse($t['raw_response'] ?? '', $st);
                $respToneClass = 'bg-slate-100 text-slate-700 border-slate-200';
                if ($respInfo['tone'] === 'emerald') {
                    $respToneClass = 'bg-emerald-50 text-emerald-800 border-emerald-200';
                } elseif ($respInfo['tone'] === 'rose') {
                    $respToneClass = 'bg-rose-50 text-rose-800 border-rose-200';
                } elseif ($respInfo['tone'] === 'amber') {
                    $respToneClass = 'bg-amber-50 text-amber-800 border-amber-200';
                }

                $stBadge = $st === 'SUKSES'
                    ? 'bg-emerald-100 text-emerald-800 border-emerald-200'
                    : ($st === 'GAGAL' ? 'bg-rose-100 text-rose-800 border-rose-200' : 'bg-amber-100 text-amber-800 border-amber-200');
                $payBadge = $paySt === 'PAID'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : ($paySt === 'EXPIRED' ? 'bg-slate-200 text-slate-600 border-slate-300' : 'bg-amber-50 text-amber-700 border-amber-200');

                $rowJson = htmlspecialchars(json_encode([
                    'id'             => (int)$t['id'],
                    'trx_code'       => (string)$t['trx_code'],
                    'product_name'   => (string)$t['product_name'],
                    'sku'            => (string)$t['sku'],
                    'target'         => $tgtVal,
                    'sell_price'     => $price,
                    'status'         => $st,
                    'payment_method' => $payM,
                    'payment_status' => $paySt,
                    'sn'             => $snVal,
                    'is_refunded'    => $isRef,
                    'raw_response'   => (string)($t['raw_response'] ?? ''),
                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
              ?>
                <tr class="hover:bg-slate-50/80 transition align-top">
                  <!-- Kolom Paling Pertama: Raw Response Bahasa Jelas -->
                  <td class="p-3 min-w-[210px] max-w-[260px]">
                    <span class="inline-block text-[9px] font-extrabold uppercase px-2 py-0.5 rounded border <?= $respToneClass ?> mb-1">
                      <?= htmlspecialchars($respInfo['label'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <p class="text-[10px] text-slate-600 leading-snug break-words">
                      <?= htmlspecialchars($respInfo['detail'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                  </td>
                  <td class="p-3 whitespace-nowrap">
                    <p class="font-bold text-slate-900"><?= htmlspecialchars((string)$t['trx_code'], ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="text-[10px] text-slate-500"><?= htmlspecialchars((string)$t['created_at'], ENT_QUOTES, 'UTF-8') ?></p>
                  </td>
                  <td class="p-3 whitespace-nowrap">
                    <p class="font-semibold text-slate-800"><?= htmlspecialchars((string)($t['user_name'] ?? ('ID #' . $t['user_id'])), ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="text-[10px] text-slate-500"><?= htmlspecialchars((string)($t['user_identifier'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
                  </td>
                  <td class="p-3 max-w-[200px]">
                    <p class="font-bold text-slate-900 truncate"><?= htmlspecialchars((string)$t['product_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="text-[10px] text-slate-500"><?= htmlspecialchars((string)$t['sku'], ENT_QUOTES, 'UTF-8') ?></p>
                  </td>
                  <td class="p-3 font-mono-num font-bold text-emerald-700 whitespace-nowrap"><?= htmlspecialchars($tgtVal, ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="p-3 font-mono-num font-bold whitespace-nowrap">
                    Rp <?= number_format($price, 0, ',', '.') ?>
                    <?php if ($isRef): ?>
                      <span class="block text-[9px] text-rose-600 font-bold">REFUNDED</span>
                    <?php endif; ?>
                  </td>
                  <td class="p-3 whitespace-nowrap">
                    <span class="inline-block text-[10px] font-bold px-2 py-0.5 rounded border <?= $payBadge ?>"><?= htmlspecialchars($payM . ' • ' . $paySt, ENT_QUOTES, 'UTF-8') ?></span>
                  </td>
                  <td class="p-3 whitespace-nowrap">
                    <span class="inline-block text-[10px] font-bold px-2 py-0.5 rounded border <?= $stBadge ?>"><?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?></span>
                  </td>
                  <td class="p-3 text-right whitespace-nowrap">
                    <button
                      type="button"
                      onclick='openEditModal(<?= $rowJson ?>)'
                      class="px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-[11px] font-bold transition"
                    >
                      Edit
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <!-- Pagination Prev / Next -->
      <?php if ($totalPages > 1): ?>
        <div class="px-4 py-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-3">
          <?php if ($page > 1): ?>
            <a
              href="<?= htmlspecialchars(hpBuildUrl(['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>"
              class="px-3.5 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-100 text-xs font-bold text-slate-700 transition"
            >
              &larr; Prev
            </a>
          <?php else: ?>
            <span class="px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-100 text-xs font-bold text-slate-400 cursor-not-allowed">&larr; Prev</span>
          <?php endif; ?>

          <span class="font-mono-num text-xs font-bold text-slate-700">
            Halaman <?= $page ?> / <?= $totalPages ?>
          </span>

          <?php if ($page < $totalPages): ?>
            <a
              href="<?= htmlspecialchars(hpBuildUrl(['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>"
              class="px-3.5 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-100 text-xs font-bold text-slate-700 transition"
            >
              Next &rarr;
            </a>
          <?php else: ?>
            <span class="px-3.5 py-2 rounded-xl border border-slate-200 bg-slate-100 text-xs font-bold text-slate-400 cursor-not-allowed">Next &rarr;</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </main>

  <!-- Modal Edit Transaksi -->
  <div id="editModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-xs hidden items-center justify-center p-4" onclick="if(event.target===this) closeEditModal()">
    <div id="editCard" class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-2xl max-h-[90vh] overflow-y-auto space-y-4">
      <div class="flex items-start justify-between border-b border-slate-100 pb-3">
        <div>
          <h2 class="text-sm font-extrabold text-slate-900">Update Transaksi</h2>
          <p id="editTrxCode" class="text-[11px] font-mono-num text-emerald-700 font-bold">-</p>
        </div>
        <button type="button" onclick="closeEditModal()" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>

      <form id="editForm" onsubmit="submitUpdate(event)" class="space-y-3 text-xs">
        <input type="hidden" id="editId" name="id" />

        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Produk</label>
          <p id="editProductInfo" class="px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 font-bold text-slate-800">-</p>
        </div>

        <div>
          <label for="editTarget" class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Nomor / ID Tujuan</label>
          <input id="editTarget" name="target" type="text" required class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 focus:bg-white font-mono-num font-bold" />
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label for="editStatus" class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Status Transaksi</label>
            <select id="editStatus" name="status" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-bold">
              <option value="PENDING">PENDING</option>
              <option value="SUKSES">SUKSES</option>
              <option value="GAGAL">GAGAL</option>
            </select>
          </div>
          <div>
            <label for="editPayStatus" class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Status Bayar</label>
            <select id="editPayStatus" name="payment_status" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-bold">
              <option value="PAID">PAID</option>
              <option value="UNPAID">UNPAID</option>
              <option value="EXPIRED">EXPIRED</option>
            </select>
          </div>
        </div>

        <div>
          <label for="editPayMethod" class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Metode Pembayaran</label>
          <select id="editPayMethod" name="payment_method" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-bold">
            <option value="SALDO">SALDO</option>
            <option value="QRIS">QRIS</option>
          </select>
        </div>

        <div>
          <label for="editSn" class="block text-[10px] font-bold uppercase text-slate-500 mb-1">SN / Token</label>
          <textarea id="editSn" name="sn" rows="2" placeholder="Masukkan SN atau token PLN..." class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 focus:bg-white font-mono-num"></textarea>
        </div>

        <label id="refundWrap" class="flex items-start gap-2.5 p-3 rounded-xl bg-rose-50 border border-rose-200 cursor-pointer">
          <input type="checkbox" id="editRefund" name="do_refund" value="1" class="mt-0.5 accent-rose-600" />
          <span class="text-[11px] text-rose-900 font-semibold leading-snug">
            Refund saldo <b id="editRefundAmt">Rp 0</b> ke akun user (hanya dapat dilakukan 1x).
          </span>
        </label>

        <div>
          <p class="text-[10px] font-bold uppercase text-slate-500 mb-1">Raw Response Provider</p>
          <pre id="editRawResp" class="max-h-28 overflow-auto p-2.5 rounded-xl bg-slate-900 text-emerald-300 text-[10px] whitespace-pre-wrap break-all">-</pre>
        </div>

        <div class="flex gap-2 pt-2">
          <button type="button" onclick="closeEditModal()" class="w-1/3 py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-bold transition">Batal</button>
          <button type="submit" id="saveBtn" class="w-2/3 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition">Simpan Perubahan</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal Notifikasi -->
  <div id="notifModal" class="fixed inset-0 z-50 bg-slate-950/55 backdrop-blur-xs hidden items-center justify-center p-4" onclick="if(event.target===this) closeNotif()">
    <div id="notifCard" class="bg-white border border-slate-200 w-full max-w-sm rounded-2xl p-5 shadow-2xl text-center space-y-3">
      <div id="notifIcon" class="w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-xl flex items-center justify-center mx-auto">✓</div>
      <h3 id="notifTitle" class="text-sm font-extrabold text-slate-900">Berhasil</h3>
      <p id="notifMsg" class="text-xs text-slate-700 leading-relaxed break-words"></p>
      <button type="button" onclick="closeNotif()" class="w-full py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs transition">Mengerti</button>
    </div>
  </div>

  <script>
    let __reloadOnNotifClose = false;

    function toggleAdminMenu() {
      const menu = document.getElementById('adminNavMenu');
      if (menu) {
        menu.classList.toggle('hidden');
      }
    }

    // Tutup menu hamburger jika klik di luar header
    document.addEventListener('click', function (e) {
      const menu = document.getElementById('adminNavMenu');
      const btn  = document.getElementById('menuToggleBtn');
      if (!menu || !btn || menu.classList.contains('hidden')) return;
      if (!menu.contains(e.target) && !btn.contains(e.target)) {
        menu.classList.add('hidden');
      }
    });

    function openEditModal(row) {
      document.getElementById('editId').value                = row.id;
      document.getElementById('editTrxCode').textContent     = row.trx_code;
      document.getElementById('editProductInfo').textContent = `${row.product_name} (${row.sku})`;
      document.getElementById('editTarget').value            = row.target || '';
      document.getElementById('editStatus').value            = row.status || 'PENDING';
      document.getElementById('editPayStatus').value         = row.payment_status || 'PAID';
      document.getElementById('editPayMethod').value         = row.payment_method || 'SALDO';
      document.getElementById('editSn').value                = row.sn || '';
      document.getElementById('editRefundAmt').textContent   = 'Rp ' + Number(row.sell_price || 0).toLocaleString('id-ID');
      document.getElementById('editRawResp').textContent     = row.raw_response || '-';

      const refundCb   = document.getElementById('editRefund');
      const refundWrap = document.getElementById('refundWrap');
      refundCb.checked = false;
      if (row.is_refunded) {
        refundCb.disabled = true;
        refundWrap.classList.add('opacity-50');
      } else {
        refundCb.disabled = false;
        refundWrap.classList.remove('opacity-50');
      }

      const modal = document.getElementById('editModal');
      const card  = document.getElementById('editCard');
      modal.classList.remove('hidden');
      modal.classList.add('flex');
      card.classList.remove('hp-zoom');
      void card.offsetWidth;
      card.classList.add('hp-zoom');
    }

    function closeEditModal() {
      const modal = document.getElementById('editModal');
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }

    function showNotif(title, msg, isOk = true, reload = false) {
      __reloadOnNotifClose = reload;
      document.getElementById('notifTitle').textContent = title;
      document.getElementById('notifMsg').textContent   = msg;
      const icon = document.getElementById('notifIcon');
      if (isOk) {
        icon.className   = 'w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-xl flex items-center justify-center mx-auto';
        icon.textContent = '✓';
      } else {
        icon.className   = 'w-12 h-12 rounded-full bg-amber-100 text-amber-700 font-extrabold text-xl flex items-center justify-center mx-auto';
        icon.textContent = '!';
      }
      const modal = document.getElementById('notifModal');
      const card  = document.getElementById('notifCard');
      modal.classList.remove('hidden');
      modal.classList.add('flex');
      card.classList.remove('hp-zoom');
      void card.offsetWidth;
      card.classList.add('hp-zoom');
    }

    function closeNotif() {
      const modal = document.getElementById('notifModal');
      modal.classList.add('hidden');
      modal.classList.remove('flex');
      if (__reloadOnNotifClose) {
        window.location.reload();
      }
    }

    async function submitUpdate(e) {
      e.preventDefault();
      const btn = document.getElementById('saveBtn');
      btn.disabled = true;
      btn.textContent = 'Menyimpan...';

      try {
        const fd = new FormData(document.getElementById('editForm'));
        fd.append('action', 'update_trx');
        const res  = await fetch('transaksi.php', { method: 'POST', body: fd });
        const data = await res.json();
        closeEditModal();

        if (data && data.ok) {
          showNotif('Berhasil', data.message || 'Transaksi berhasil diperbarui.', true, true);
        } else {
          showNotif('Gagal', (data && data.message) ? data.message : 'Gagal memperbarui data.', false, false);
        }
      } catch (err) {
        closeEditModal();
        showNotif('Koneksi Gagal', 'Jaringan kurang stabil. Silakan coba beberapa saat lagi.', false, false);
      } finally {
        btn.disabled = false;
        btn.textContent = 'Simpan Perubahan';
      }
    }

    // Auto-submit pencarian setelah berhenti mengetik 500ms
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
      let searchTimer = null;
      searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
          document.getElementById('filterForm').submit();
        }, 500);
      });

      if (searchInput.value.length > 0) {
        searchInput.focus();
        const len = searchInput.value.length;
        searchInput.setSelectionRange(len, len);
      }
    }
  </script>
</body>
</html>
