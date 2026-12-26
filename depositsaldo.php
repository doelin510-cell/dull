<?php
// depositsaldo.php - Top-Up Saldo, QRIS Dinamis Manual & Auto-Cek Status Pembayaran
ini_set('display_errors', '0');
error_reporting(E_ALL);

date_default_timezone_set('Asia/Jakarta');
session_start();
require_once __DIR__ . '/db_config.php';

$userId    = (int)($_SESSION['halimpay_user_id'] ?? 0);
$bayarRef  = strtoupper(trim((string)($_GET['bayar_qris'] ?? '')));
$isPayView = ($bayarRef !== '');

function syncMysqlTimezone(PDO $pdo): void {
    try { $pdo->exec("SET time_zone = '+07:00'"); } catch (Throwable $ignored) {}
}

function qrisCrc16(string $payload): string {
    $crc = 0xFFFF;
    $len = strlen($payload);
    for ($i = 0; $i < $len; $i++) {
        $crc ^= (ord($payload[$i]) << 8);
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = (($crc & 0x8000) !== 0) ? ((($crc << 1) ^ 0x1021) & 0xFFFF) : (($crc << 1) & 0xFFFF);
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function buildLockedQrisString(string $baseQris, int $amount): string {
    $qris = trim($baseQris);
    if ($qris === '' || $amount <= 0) return $qris;

    $body = $qris;
    if (strlen($qris) >= 8) {
        $tailTagPos = strrpos($qris, '6304');
        if ($tailTagPos !== false && $tailTagPos === strlen($qris) - 8) {
            $body = substr($qris, 0, $tailTagPos);
        }
    }

    $len = strlen($body);
    $idx = 0;
    $tlv = [];
    $validTlv = true;

    while ($idx + 4 <= $len) {
        $tag = substr($body, $idx, 2);
        $valLenStr = substr($body, $idx + 2, 2);
        if (!ctype_digit($valLenStr)) { $validTlv = false; break; }
        $valLen = (int)$valLenStr;
        $valStart = $idx + 4;
        if ($valStart + $valLen > $len) { $validTlv = false; break; }
        $val = substr($body, $valStart, $valLen);
        if ($tag !== '63' && $tag !== '54') {
            if ($tag === '01') $val = '12'; // Dinamis
            $tlv[] = [$tag, $val];
        }
        $idx = $valStart + $valLen;
    }

    if (!$validTlv || empty($tlv)) return $qris;

    $amtStr = (string)$amount;
    $amtLen = str_pad((string)strlen($amtStr), 2, '0', STR_PAD_LEFT);

    $rebuilt = '';
    $inserted54 = false;
    foreach ($tlv as [$t, $v]) {
        if (!$inserted54 && (int)$t >= 58) {
            $rebuilt .= '54' . $amtLen . $amtStr;
            $inserted54 = true;
        }
        $rebuilt .= $t . str_pad((string)strlen($v), 2, '0', STR_PAD_LEFT) . $v;
    }
    if (!$inserted54) {
        $rebuilt .= '54' . $amtLen . $amtStr;
    }

    $toSign = $rebuilt . '6304';
    return $toSign . qrisCrc16($toSign);
}

function ensureDepositTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            identifier VARCHAR(120) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'user',
            referral_code VARCHAR(24) NOT NULL UNIQUE,
            referred_by_code VARCHAR(24) NULL DEFAULT NULL,
            balance BIGINT NOT NULL DEFAULT 0,
            points INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_referred_by (referred_by_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_topups (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            ref_code VARCHAR(40) NOT NULL,
            amount BIGINT NOT NULL,
            points_earned INT NOT NULL DEFAULT 0,
            method VARCHAR(40) NOT NULL DEFAULT 'QRIS',
            status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function loadQrisRow(PDO $pdo): array {
    $cfg = [
        'qris_string' => '',
        'poster_img'  => '',
        'overlay_box' => '{"top":31.5,"left":21.5,"width":57,"height":42.5}',
    ];
    try {
        $row = $pdo->query("SELECT shopee_qris_string, qris_template_image, qris_overlay_box FROM qrssetting WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $cfg['qris_string'] = trim((string)($row['shopee_qris_string'] ?? ''));
            $relImg = ltrim((string)($row['qris_template_image'] ?? ''), '/');
            if ($relImg !== '' && file_exists(__DIR__ . '/' . $relImg)) {
                $cfg['poster_img'] = $relImg;
            }
            if (!empty($row['qris_overlay_box'])) {
                $cfg['overlay_box'] = (string)$row['qris_overlay_box'];
            }
        }
    } catch (Throwable $ignored) {}
    return $cfg;
}

// =========================================================================
// ENDPOINT AJAX CEK STATUS PEMBAYARAN (?check_status=REF_CODE)
// =========================================================================
if (isset($_GET['check_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ref = strtoupper(trim((string)$_GET['check_status']));
    if ($userId <= 0 || $ref === '' || empty($dbReady) || !($pdo instanceof PDO)) {
        echo json_encode(['status' => 'UNKNOWN']);
        exit;
    }
    try {
        $stmt = $pdo->prepare("SELECT status FROM halimpay_topups WHERE ref_code = :ref AND user_id = :uid LIMIT 1");
        $stmt->execute([':ref' => $ref, ':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['status' => strtoupper((string)($row['status'] ?? 'NOT_FOUND'))]);
    } catch (Throwable $e) {
        echo json_encode(['status' => 'ERROR']);
    }
    exit;
}

// =========================================================================
// MODE 2: HALAMAN PEMBAYARAN QRIS (?bayar_qris=REF_CODE)
// =========================================================================
if ($isPayView) {
    $payError   = '';
    $paySuccess = false;
    $payTopup   = null;
    $lockedQris = '';
    $expiresTs  = 0;
    $qrisCfg    = ['qris_string' => '', 'poster_img' => '', 'overlay_box' => '{"top":31.5,"left":21.5,"width":57,"height":42.5}'];

    if ($userId <= 0) {
        $payError = 'Silakan masuk terlebih dahulu untuk melihat halaman pembayaran QRIS.';
    } elseif (empty($dbReady) || !($pdo instanceof PDO)) {
        $payError = 'Koneksi database belum siap.';
    } else {
        try {
            syncMysqlTimezone($pdo);
            ensureDepositTables($pdo);
            $qrisCfg = loadQrisRow($pdo);

            $stmt = $pdo->prepare("
                SELECT ref_code, amount, points_earned, method, status, created_at
                FROM halimpay_topups
                WHERE ref_code = :ref AND user_id = :uid
                LIMIT 1
            ");
            $stmt->execute([':ref' => $bayarRef, ':uid' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $payError = 'Tagihan top-up tidak ditemukan.';
            } else {
                $payTopup  = $row;
                $createdTs = strtotime((string)($row['created_at'] ?? '')) ?: time();
                $expiresTs = $createdTs + (24 * 3600);
                $remSec    = max(0, $expiresTs - time());
                $stUpper   = strtoupper((string)($row['status'] ?? ''));

                if ($stUpper === 'BERHASIL') {
                    $paySuccess = true;
                } elseif ($stUpper !== 'PENDING') {
                    $payError = 'Tagihan ini sudah berstatus ' . $stUpper . '.';
                } elseif ($remSec <= 0) {
                    $payError = 'Batas waktu 24 jam pembayaran QRIS untuk tagihan ini sudah berakhir.';
                } elseif ($qrisCfg['qris_string'] === '') {
                    $payError = 'String QRIS belum diatur di settingqrs.php.';
                } else {
                    $lockedQris = buildLockedQrisString($qrisCfg['qris_string'], (int)$row['amount']);
                }
            }
        } catch (Throwable $e) {
            error_log('depositsaldo pay view error: ' . $e->getMessage());
            $payError = 'Gagal memuat data pembayaran QRIS.';
        }
    }

    $boxArr = json_decode($qrisCfg['overlay_box'], true) ?: ['top' => 31.5, 'left' => 21.5, 'width' => 57, 'height' => 42.5];
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8" />
      <meta name="viewport" content="width=device-width, initial-scale=1.0" />
      <title>Pembayaran QRIS — HalimPay</title>
      <script src="https://cdn.tailwindcss.com"></script>
      <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
      <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
      <style>
        :root { --hp-mono: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace; }
        html, body, button, input, a, div, span, p, h1, h2 { font-family: var(--hp-mono) !important; }
        body { background-color: #f1f5f9; color: #0f172a; }
        .font-mono-num { font-variant-numeric: tabular-nums; }
        @keyframes popCheck {
          0% { transform: scale(0.4); opacity: 0; }
          70% { transform: scale(1.1); opacity: 1; }
          100% { transform: scale(1); opacity: 1; }
        }
        .hp-check-pop { animation: popCheck 0.5s cubic-bezier(0.22, 1, 0.36, 1) forwards; }
        #qrisOverlayQr img, #qrisOverlayQr canvas { width: 100% !important; height: 100% !important; object-fit: contain; display: block; }
      </style>
    </head>
    <body class="antialiased min-h-screen flex items-center justify-center py-6 px-4">
      <div class="w-full max-w-md mx-auto bg-white rounded-2xl border border-slate-200/90 shadow-lg overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div>
            <h1 class="text-xl font-extrabold leading-none">
              <span class="text-[#166534]">Bayar</span> <span class="text-[#e7a725]">QRIS</span>
            </h1>
            <p class="text-[11px] text-slate-500 mt-1">Nominal terkunci &bull; Berlaku 24 jam</p>
          </div>
          <a href="depositsaldo.php" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-xs font-bold text-slate-700">
            Kembali
          </a>
        </div>

        <div class="p-5 space-y-4">
          <?php if ($paySuccess): ?>
            <!-- TAMPILAN SUKSES TERCENTANG -->
            <div class="py-6 px-4 text-center space-y-4">
              <div class="hp-check-pop w-20 h-20 mx-auto rounded-full bg-emerald-100 flex items-center justify-center border-4 border-emerald-200">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                </svg>
              </div>
              <div class="space-y-1">
                <h2 class="text-base font-extrabold text-emerald-700">Pembayaran Berhasil!</h2>
                <p class="text-xs font-bold text-slate-800">Terima kasih atas pembayaran Anda di kami.</p>
                <p class="text-[11px] text-slate-500 pt-1">
                  Kode: <span class="font-bold text-slate-700"><?= htmlspecialchars((string)$payTopup['ref_code'], ENT_QUOTES, 'UTF-8') ?></span><br>
                  Nominal: <span class="font-bold text-emerald-700">Rp <?= number_format((int)$payTopup['amount'], 0, ',', '.') ?></span> (+<?= (int)$payTopup['points_earned'] ?> poin)
                </p>
              </div>
              <a href="depositsaldo.php" class="inline-block w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition">
                Kembali ke Top-Up Saldo
              </a>
            </div>

          <?php elseif ($payError !== ''): ?>
            <div class="bg-amber-50 border border-amber-300 text-amber-900 rounded-2xl p-4 text-xs font-medium space-y-3 text-center">
              <p><?= htmlspecialchars($payError, ENT_QUOTES, 'UTF-8') ?></p>
              <a href="depositsaldo.php" class="inline-block px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs">
                Kembali ke Top-Up Saldo
              </a>
            </div>

          <?php else: ?>
            <div class="bg-slate-50 border border-slate-200/90 rounded-2xl p-4 space-y-2.5">
              <div class="flex items-center justify-between text-xs">
                <span class="text-slate-500">Kode Tagihan</span>
                <span class="font-mono-num font-bold text-slate-900"><?= htmlspecialchars((string)$payTopup['ref_code'], ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <div class="flex items-center justify-between text-xs">
                <span class="text-slate-500">Nominal Terkunci</span>
                <span class="font-mono-num text-base font-extrabold text-emerald-700">Rp <?= number_format((int)$payTopup['amount'], 0, ',', '.') ?></span>
              </div>
              <div class="flex items-center justify-between text-xs pt-2 border-t border-dashed border-slate-200">
                <span class="text-slate-500">Sisa Waktu (24 Jam)</span>
                <span id="countdownText" class="font-mono-num font-extrabold text-amber-700">--:--:--</span>
              </div>
            </div>

            <?php if ($qrisCfg['poster_img'] !== ''): ?>
              <div class="relative w-full max-w-[280px] mx-auto rounded-2xl overflow-hidden bg-white border border-slate-200 shadow-sm">
                <img src="<?= htmlspecialchars($qrisCfg['poster_img'] . '?v=' . time(), ENT_QUOTES, 'UTF-8') ?>" alt="Poster QRIS" class="w-full h-auto block select-none">
                <div class="absolute bg-white p-1 flex items-center justify-center"
                  style="top:<?= (float)$boxArr['top'] ?>%; left:<?= (float)$boxArr['left'] ?>%; width:<?= (float)$boxArr['width'] ?>%; height:<?= (float)$boxArr['height'] ?>%;">
                  <div id="qrisOverlayQr" class="w-full h-full flex items-center justify-center"></div>
                </div>
              </div>
            <?php else: ?>
              <div class="flex justify-center py-2">
                <div id="qrisOverlayQr" class="bg-white p-3 rounded-2xl border border-slate-200 w-52 h-52 flex items-center justify-center shadow-sm"></div>
              </div>
            <?php endif; ?>

            <p class="text-[11px] text-slate-500 text-center leading-relaxed">
              Scan QRIS di atas menggunakan aplikasi pembayaran Anda. Halaman ini otomatis berubah tercentang begitu pembayaran terverifikasi.
            </p>
          <?php endif; ?>
        </div>
      </div>

      <?php if (!$paySuccess && $payError === '' && $lockedQris !== ''): ?>
      <script>
        const LOCKED_QRIS = <?= json_encode($lockedQris, JSON_UNESCAPED_SLASHES) ?>;
        const EXPIRES_TS  = <?= (int)$expiresTs ?>;
        const REF_CODE    = <?= json_encode((string)$payTopup['ref_code']) ?>;

        function formatHms(sec) {
          if (sec <= 0) return '00:00:00';
          const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
          return [h, m, s].map(n => String(n).padStart(2, '0')).join(':');
        }

        function updateTimer() {
          const rem = Math.max(0, EXPIRES_TS - Math.floor(Date.now() / 1000));
          const el = document.getElementById('countdownText');
          if (el) el.textContent = formatHms(rem);
          if (rem <= 0) window.location.reload();
        }

        async function pollPaymentStatus() {
          try {
            const res = await fetch('depositsaldo.php?check_status=' + encodeURIComponent(REF_CODE), { cache: 'no-store' });
            const data = await res.json();
            if (data && (data.status === 'BERHASIL' || data.status === 'EXPIRED' || data.status === 'GAGAL')) {
              window.location.reload();
            }
          } catch (e) {}
        }

        const target = document.getElementById('qrisOverlayQr');
        if (target) {
          target.innerHTML = '';
          new QRCode(target, { text: LOCKED_QRIS, width: 260, height: 260, colorDark: '#000000', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
        }

        updateTimer();
        setInterval(updateTimer, 1000);
        setInterval(pollPaymentStatus, 4000); // Auto-cek tiap 4 detik
      </script>
      <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

// =========================================================================
// MODE 1: HALAMAN UTAMA TOP-UP SALDO
// =========================================================================
$message      = '';
$messageType  = 'info';
$user         = null;
$topupHistory = [];
$newTabPayUrl = '';
$hasQrisBase  = false;

if (empty($_SESSION['depositsaldo_csrf'])) {
    $_SESSION['depositsaldo_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['depositsaldo_csrf'];

if (!empty($_SESSION['depositsaldo_flash']) && is_array($_SESSION['depositsaldo_flash'])) {
    $message      = (string)($_SESSION['depositsaldo_flash']['text'] ?? '');
    $messageType  = (string)($_SESSION['depositsaldo_flash']['type'] ?? 'info');
    $newTabPayUrl = (string)($_SESSION['depositsaldo_flash']['pay_url'] ?? '');
    unset($_SESSION['depositsaldo_flash']);
}

function setFlashAndRedirect(string $text, string $type = 'info', string $payUrl = ''): never {
    $_SESSION['depositsaldo_flash'] = ['text' => $text, 'type' => $type, 'pay_url' => $payUrl];
    header('Location: depositsaldo.php');
    exit;
}

if (!empty($dbReady) && ($pdo instanceof PDO)) {
    try {
        syncMysqlTimezone($pdo);
        ensureDepositTables($pdo);
        $qrisCfg = loadQrisRow($pdo);
        $hasQrisBase = ($qrisCfg['qris_string'] !== '');

        if ($userId > 0) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $postedCsrf = (string)($_POST['csrf_token'] ?? '');
                $amount     = (int)($_POST['amount'] ?? 0);
                $method     = strtoupper(trim((string)($_POST['method'] ?? 'QRIS')));

                if (!hash_equals($csrfToken, $postedCsrf)) {
                    setFlashAndRedirect('Sesi formulir tidak valid. Silakan coba lagi.', 'error');
                }
                if ($method !== 'QRIS') {
                    setFlashAndRedirect('Permintaan anda sedang dalam pengembangan oleh tim.', 'info');
                }
                if (!$hasQrisBase) {
                    setFlashAndRedirect('QRIS belum diatur di settingqrs.php.', 'error');
                }
                if ($amount < 10000 || $amount > 10000000) {
                    setFlashAndRedirect('Nominal top-up harus antara Rp 10.000 sampai Rp 10.000.000.', 'error');
                }

                // Kode unik 3 digit agar webhook & verifikasi manual akurat
                $uniqueCode   = random_int(101, 999);
                $totalPay     = $amount + $uniqueCode;
                $pointsEarned = intdiv($amount, 10000);
                $refCode      = 'TU' . date('YmdHis') . random_int(100, 999);

                $ins = $pdo->prepare("
                    INSERT INTO halimpay_topups (user_id, ref_code, amount, points_earned, method, status)
                    VALUES (:uid, :ref_code, :amount, :points_earned, 'QRIS', 'PENDING')
                ");
                $ins->execute([
                    ':uid'           => $userId,
                    ':ref_code'      => $refCode,
                    ':amount'        => $totalPay,
                    ':points_earned' => $pointsEarned,
                ]);

                $payUrl = 'depositsaldo.php?bayar_qris=' . urlencode($refCode);
                setFlashAndRedirect(
                    'Tagihan QRIS ' . $refCode . ' (Rp ' . number_format($totalPay, 0, ',', '.') . ') berhasil dibuat.',
                    'info',
                    $payUrl
                );
            }

            $uStmt = $pdo->prepare("SELECT id, name, identifier, balance, points FROM halimpay_users WHERE id = :uid LIMIT 1");
            $uStmt->execute([':uid' => $userId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($uRow)) $user = $uRow;

            $hStmt = $pdo->prepare("
                SELECT ref_code, amount, points_earned, method, status, created_at
                FROM halimpay_topups
                WHERE user_id = :uid
                ORDER BY id DESC
                LIMIT 10
            ");
            $hStmt->execute([':uid' => $userId]);
            $rawHistory = $hStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $nowTs = time();
            foreach ($rawHistory as $row) {
                $createdTs = strtotime((string)($row['created_at'] ?? '')) ?: $nowTs;
                $expiresTs = $createdTs + (24 * 3600);
                $remSec    = max(0, $expiresTs - $nowTs);
                $stUpper   = strtoupper(trim((string)($row['status'] ?? 'BERHASIL')));
                $row['expires_ts']    = $expiresTs;
                $row['remaining_sec'] = $remSec;
                $row['can_pay']       = ($stUpper === 'PENDING' && $remSec > 0 && $hasQrisBase);
                $topupHistory[]       = $row;
            }
        }
    } catch (Throwable $e) {
        error_log('depositsaldo load error: ' . $e->getMessage());
        $message = 'Gagal memuat data saldo.';
        $messageType = 'error';
    }
}

$alertStyle = $messageType === 'success' ? 'bg-emerald-50 border-emerald-300 text-emerald-800' : ($messageType === 'error' ? 'bg-rose-50 border-rose-300 text-rose-800' : 'bg-amber-50 border-amber-300 text-amber-900');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Top-Up Saldo — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --hp-mono: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace; }
    html, body, button, input, select, a, div, span, p, h1, label { font-family: var(--hp-mono) !important; }
    body { background-color: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-variant-numeric: tabular-nums; }
  </style>
</head>
<body class="antialiased min-h-screen flex items-center justify-center py-6 px-4">
  <div class="w-full max-w-md mx-auto bg-white rounded-2xl border border-slate-200/90 shadow-lg overflow-hidden">
    <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-extrabold leading-none">
          <span class="text-[#166534]">Top-Up</span> <span class="text-[#e7a725]">Saldo</span>
        </h1>
        <p class="text-[11px] text-slate-500 mt-1">Isi saldo &amp; kumpulkan poin HalimPay</p>
      </div>
      <a href="index.php" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-xs font-bold text-slate-700">
        Beranda
      </a>
    </div>

    <div class="p-5 space-y-4">
      <?php if ($message !== ''): ?>
        <div class="border rounded-2xl px-4 py-3 text-xs font-medium space-y-2 <?= $alertStyle ?>">
          <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
          <?php if ($newTabPayUrl !== ''): ?>
            <a href="<?= htmlspecialchars($newTabPayUrl, ENT_QUOTES, 'UTF-8') ?>" class="inline-block px-3 py-1.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-[11px]">
              Buka Halaman Pembayaran QRIS
            </a>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!is_array($user)): ?>
        <div class="bg-slate-50 border border-slate-200 rounded-2xl p-5 text-center space-y-3">
          <p class="text-xs text-slate-600">Silakan masuk terlebih dahulu untuk melakukan top-up saldo.</p>
          <a href="login-daftar.php" class="inline-block px-4 py-2.5 rounded-xl bg-emerald-700 text-white font-bold text-xs">Ke Halaman Login</a>
        </div>
      <?php else: ?>
        <div class="grid grid-cols-2 divide-x divide-slate-100 bg-white rounded-2xl border border-slate-200/90 shadow-sm">
          <div class="p-4">
            <p class="text-[11px] font-bold uppercase text-slate-500">Saldo Aktif</p>
            <p class="font-mono-num text-lg font-extrabold text-slate-900 mt-0.5 truncate">Rp <?= number_format((int)$user['balance'], 0, ',', '.') ?></p>
          </div>
          <div class="p-4 text-right">
            <p class="text-[11px] font-bold uppercase text-slate-500">Poin Anda</p>
            <p class="font-mono-num text-lg font-extrabold text-emerald-700 mt-0.5 truncate"><?= number_format((int)$user['points'], 0, ',', '.') ?> pts</p>
          </div>
        </div>

        <form method="POST" action="depositsaldo.php" class="space-y-3.5">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="method" value="QRIS">

          <div>
            <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1.5">Nominal Cepat</label>
            <div class="grid grid-cols-3 gap-2">
              <?php foreach ([20000, 50000, 100000, 200000, 500000, 1000000] as $nom): ?>
                <button type="button" onclick="pickAmt(<?= $nom ?>)" class="py-2.5 rounded-xl bg-slate-50 border border-slate-200 hover:border-emerald-500 hover:bg-emerald-50 font-mono-num text-xs font-bold text-slate-800">
                  <?= number_format($nom, 0, ',', '.') ?>
                </button>
              <?php endforeach; ?>
            </div>
          </div>

          <div>
            <label for="amount" class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Nominal Top-Up (Rp)</label>
            <input type="number" id="amount" name="amount" min="10000" max="10000000" step="5000" value="50000" required oninput="calcPts()"
              class="w-full font-mono-num text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30" />
            <p class="text-[11px] text-emerald-700 font-medium mt-1">
              Estimasi poin: <span id="ptsPreview" class="font-bold">+5</span> poin (ditambah 3 digit kode unik)
            </p>
          </div>

          <button type="submit" class="w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm transition">
            Buat Tagihan QRIS
          </button>
        </form>

        <div class="pt-3 border-t border-slate-100">
          <p class="text-[11px] font-bold uppercase text-slate-500 mb-2.5">Riwayat Top-Up Terakhir</p>
          <?php if (empty($topupHistory)): ?>
            <p class="text-xs text-slate-400">Belum ada riwayat top-up.</p>
          <?php else: ?>
            <div class="space-y-2.5 text-xs">
              <?php foreach ($topupHistory as $t): ?>
                <?php
                  $stRaw   = strtoupper(trim((string)($t['status'] ?? '')));
                  $canPay  = !empty($t['can_pay']);
                  $refVal  = (string)$t['ref_code'];
                  $amtVal  = (int)$t['amount'];
                  $badge   = $stRaw === 'BERHASIL' ? 'bg-emerald-100 text-emerald-700' : ($stRaw === 'PENDING' ? 'bg-amber-100 text-amber-800' : 'bg-slate-200 text-slate-600');
                ?>
                <div class="p-3 rounded-2xl bg-slate-50 border border-slate-200 space-y-2">
                  <div class="flex items-center justify-between gap-2">
                    <div>
                      <p class="font-mono-num font-bold text-slate-900"><?= htmlspecialchars($refVal, ENT_QUOTES, 'UTF-8') ?></p>
                      <p class="text-[11px] text-slate-500"><?= htmlspecialchars((string)$t['method'], ENT_QUOTES, 'UTF-8') ?> &bull; +<?= (int)$t['points_earned'] ?> poin</p>
                    </div>
                    <div class="text-right">
                      <p class="font-mono-num font-extrabold text-slate-900">Rp <?= number_format($amtVal, 0, ',', '.') ?></p>
                      <span class="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold <?= $badge ?>"><?= htmlspecialchars($stRaw, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                  </div>
                  <?php if ($stRaw === 'BERHASIL'): ?>
                    <p class="text-[11px] text-emerald-700 font-bold flex items-center gap-1.5 pt-1.5 border-t border-slate-200/70">
                      <span>&#10004;</span> Terima kasih atas pembayaran Anda di kami.
                    </p>
                  <?php elseif ($canPay): ?>
                    <div class="pt-2 border-t border-slate-200/80 flex items-center justify-between gap-2">
                      <span class="text-[11px] text-amber-800">Sisa: <strong class="pending-countdown" data-expires="<?= (int)$t['expires_ts'] ?>">--:--:--</strong></span>
                      <a href="depositsaldo.php?bayar_qris=<?= urlencode($refVal) ?>" class="px-3 py-1.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-[11px]">
                        Lanjutkan Bayar
                      </a>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <script>
    function calcPts() {
      const amt = Math.max(0, parseInt(document.getElementById('amount').value || '0', 10));
      document.getElementById('ptsPreview').textContent = '+' + Math.floor(amt / 10000);
    }
    function pickAmt(v) {
      document.getElementById('amount').value = v;
      calcPts();
    }
    function formatHms(sec) {
      if (sec <= 0) return '00:00:00';
      const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
      return [h, m, s].map(n => String(n).padStart(2, '0')).join(':');
    }
    function tickCountdowns() {
      const nowSec = Math.floor(Date.now() / 1000);
      document.querySelectorAll('.pending-countdown').forEach(el => {
        const exp = Number(el.getAttribute('data-expires') || 0);
        el.textContent = formatHms(Math.max(0, exp - nowSec));
      });
    }
    calcPts();
    tickCountdowns();
    setInterval(tickCountdowns, 1000);
  </script>
</body>
</html>
