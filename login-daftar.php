<?php
// login-daftar.php - Halaman Login, Daftar Akun & Kode Referral HalimPay (Kompatibel PHP 7.x)
ini_set('display_errors', '0');
error_reporting(E_ALL);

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

$logoFile = 'logo-halimpay.png';
$message = '';
$messageType = 'info';
$currentUser = null;
$referralCount = 0;

function ensureUsersTableLoginPage(PDO $pdo)
{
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

    $colsStmt = $pdo->query("SHOW COLUMNS FROM halimpay_users");
    $cols = [];
    while ($col = $colsStmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($col['Field'])) {
            $cols[strtolower((string)$col['Field'])] = true;
        }
    }
    if (!isset($cols['role'])) {
        $pdo->exec("ALTER TABLE halimpay_users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'user' AFTER password_hash");
    }
    if (!isset($cols['balance'])) {
        $pdo->exec("ALTER TABLE halimpay_users ADD COLUMN balance BIGINT NOT NULL DEFAULT 0 AFTER referred_by_code");
    }
    if (!isset($cols['points'])) {
        $pdo->exec("ALTER TABLE halimpay_users ADD COLUMN points INT NOT NULL DEFAULT 0 AFTER balance");
    }
}

function generateReferralCodeLoginPage(PDO $pdo)
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 20; $i++) {
        $code = 'HP';
        for ($j = 0; $j < 6; $j++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $stmt = $pdo->prepare("SELECT id FROM halimpay_users WHERE referral_code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        if (!$stmt->fetch()) {
            return $code;
        }
    }
    return 'HP' . strtoupper(bin2hex(random_bytes(3)));
}

function loadLoggedInUser(PDO $pdo, $userId)
{
    $userId = (int)$userId;
    if ($userId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare("
        SELECT id, name, identifier, role, referral_code, referred_by_code, balance, points
        FROM halimpay_users
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

$reqMethod = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : 'GET');

if (!empty($dbReady) && ($pdo instanceof PDO)) {
    try {
        ensureUsersTableLoginPage($pdo);

        $hasCfgTbl = (bool)$pdo->query("SHOW TABLES LIKE 'digiflazz_config'")->fetchColumn();
        if ($hasCfgTbl) {
            $cfgRow = $pdo->query("SELECT logo_url FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (is_array($cfgRow)) {
                $cfgLogo = trim(isset($cfgRow['logo_url']) ? (string)$cfgRow['logo_url'] : '');
                if ($cfgLogo !== '') {
                    $logoFile = $cfgLogo;
                }
            }
        }

        if (isset($_GET['logout']) && (string)$_GET['logout'] === '1') {
            $_SESSION = [];
            session_destroy();
            session_start();
            $message = 'Anda berhasil keluar dari akun.';
            $messageType = 'success';
        }

        if ($reqMethod === 'POST') {
            $mode = strtolower(trim(isset($_POST['form_mode']) ? (string)$_POST['form_mode'] : 'login'));

            if ($mode === 'register') {
                $name       = trim(isset($_POST['name']) ? (string)$_POST['name'] : '');
                $identifier = strtolower(trim(isset($_POST['identifier']) ? (string)$_POST['identifier'] : ''));
                $password   = isset($_POST['password']) ? (string)$_POST['password'] : '';
                $refInput   = strtoupper(trim(isset($_POST['referral_code']) ? (string)$_POST['referral_code'] : ''));

                if ($name === '' || $identifier === '' || $password === '') {
                    $message = 'Nama, No. HP / Email / Username, dan password wajib diisi.';
                    $messageType = 'error';
                } elseif (strlen($password) < 6) {
                    $message = 'Password minimal 6 karakter.';
                    $messageType = 'error';
                } else {
                    $cek = $pdo->prepare("SELECT id FROM halimpay_users WHERE identifier = :id LIMIT 1");
                    $cek->execute([':id' => $identifier]);
                    if ($cek->fetch()) {
                        $message = 'Akun / No. HP / Email tersebut sudah terdaftar.';
                        $messageType = 'error';
                    } else {
                        $validRef = null;
                        if ($refInput !== '') {
                            $refCek = $pdo->prepare("SELECT referral_code FROM halimpay_users WHERE referral_code = :ref LIMIT 1");
                            $refCek->execute([':ref' => $refInput]);
                            $refRow = $refCek->fetch(PDO::FETCH_ASSOC);
                            if (!is_array($refRow)) {
                                $message = 'Kode referral tidak ditemukan. Kosongkan jika tidak punya.';
                                $messageType = 'error';
                            } else {
                                $validRef = (string)$refRow['referral_code'];
                            }
                        }

                        if ($messageType !== 'error') {
                            $myRef = generateReferralCodeLoginPage($pdo);
                            $hash  = password_hash($password, PASSWORD_DEFAULT);
                            $ins = $pdo->prepare("
                                INSERT INTO halimpay_users (name, identifier, password_hash, role, referral_code, referred_by_code)
                                VALUES (:name, :identifier, :password_hash, 'user', :referral_code, :referred_by_code)
                            ");
                            $ins->execute([
                                ':name'             => $name,
                                ':identifier'       => $identifier,
                                ':password_hash'    => $hash,
                                ':referral_code'    => $myRef,
                                ':referred_by_code' => $validRef,
                            ]);

                            $newUid = (int)$pdo->lastInsertId();
                            session_regenerate_id(true);
                            $_SESSION['halimpay_user_id']   = $newUid;
                            $_SESSION['halimpay_user_name'] = $name;
                            $_SESSION['halimpay_user_role'] = 'user';
                            $message = 'Akun berhasil dibuat. Kode referral Anda: ' . $myRef;
                            $messageType = 'success';
                        }
                    }
                }
            } else {
                $identifier = strtolower(trim(isset($_POST['identifier']) ? (string)$_POST['identifier'] : ''));
                $password   = isset($_POST['password']) ? (string)$_POST['password'] : '';

                if ($identifier === '' || $password === '') {
                    $message = 'No. HP / Email / Username dan password wajib diisi.';
                    $messageType = 'error';
                } else {
                    $stmt = $pdo->prepare("
                        SELECT id, name, role, password_hash
                        FROM halimpay_users
                        WHERE identifier = :identifier
                        LIMIT 1
                    ");
                    $stmt->execute([':identifier' => $identifier]);
                    $u = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!is_array($u) || !password_verify($password, isset($u['password_hash']) ? (string)$u['password_hash'] : '')) {
                        $message = 'Akun atau password salah.';
                        $messageType = 'error';
                    } else {
                        $roleVal = strtolower(trim(isset($u['role']) ? (string)$u['role'] : 'user'));
                        if ($roleVal === '') {
                            $roleVal = 'user';
                        }

                        session_regenerate_id(true);
                        $_SESSION['halimpay_user_id']      = (int)$u['id'];
                        $_SESSION['halimpay_user_name']    = isset($u['name']) ? (string)$u['name'] : '';
                        $_SESSION['halimpay_user_role']    = $roleVal;
                        $_SESSION['halimpay_last_activity'] = time();

                        if ($roleVal === 'admin') {
                            header('Location: adminpanel.php');
                        } else {
                            header('Location: index.php');
                        }
                        exit;
                    }
                }
            }
        }

        $sessUserId = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
        $currentUser = loadLoggedInUser($pdo, $sessUserId);
        if (is_array($currentUser) && !empty($currentUser['referral_code'])) {
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM halimpay_users WHERE referred_by_code = :ref");
            $cntStmt->execute([':ref' => (string)$currentUser['referral_code']]);
            $referralCount = (int)$cntStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $message = 'Terjadi kesalahan database: ' . $e->getMessage();
        $messageType = 'error';
    }
} else {
    $message = 'Koneksi database gagal: ' . (isset($dbError) ? (string)$dbError : 'Tidak diketahui');
    $messageType = 'error';
}

$isLoggedInAdmin = is_array($currentUser) && strtolower(trim(isset($currentUser['role']) ? (string)$currentUser['role'] : '')) === 'admin';

$userInitials = 'HP';
if (is_array($currentUser) && !empty($currentUser['name'])) {
    $parts = preg_split('/\s+/', trim((string)$currentUser['name']));
    $first = strtoupper(substr($parts[0], 0, 1));
    $second = isset($parts[1]) ? strtoupper(substr($parts[1], 0, 1)) : (strlen($parts[0]) > 1 ? strtoupper(substr($parts[0], 1, 1)) : '');
    $userInitials = $first . $second;
}

$alertStyle = 'bg-amber-50 border-amber-200 text-amber-900';
if ($messageType === 'success') {
    $alertStyle = 'bg-emerald-50 border-emerald-200 text-emerald-800';
} elseif ($messageType === 'error') {
    $alertStyle = 'bg-rose-50 border-rose-200 text-rose-800';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Masuk &amp; Daftar — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    body, button, input, select, textarea {
      font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      letter-spacing: -0.01em;
    }
    body {
      background: radial-gradient(circle at top left, #ecfdf5 0%, #f1f5f9 45%, #e2e8f0 100%);
      color: #0f172a;
    }
    .font-mono-num {
      font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-variant-numeric: tabular-nums;
      letter-spacing: -0.02em;
    }
    .brand-wordmark {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-weight: 800;
      letter-spacing: -0.03em;
    }

    /* Animasi Halus & Efek Visual */
    @keyframes fadeSlideUp {
      from { opacity: 0; transform: translateY(14px) scale(0.98); }
      to { opacity: 1; transform: translateY(0) scale(1); }
    }
    @keyframes glossSweep {
      0% { transform: translateX(-140%) skewX(-20deg); opacity: 0; }
      20% { opacity: 0.55; }
      55% { opacity: 0.55; }
      100% { transform: translateX(260%) skewX(-20deg); opacity: 0; }
    }
    @keyframes softPulse {
      0%, 100% { transform: scale(1); opacity: 0.9; }
      50% { transform: scale(1.12); opacity: 1; }
    }

    .anim-card {
      animation: fadeSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }
    .anim-item-1 { opacity: 0; animation: fadeSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1) 0.08s forwards; }
    .anim-item-2 { opacity: 0; animation: fadeSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1) 0.16s forwards; }
    .anim-item-3 { opacity: 0; animation: fadeSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1) 0.24s forwards; }
    .anim-item-4 { opacity: 0; animation: fadeSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1) 0.32s forwards; }

    .gloss-box {
      position: relative;
      overflow: hidden;
    }
    .gloss-box::after {
      content: "";
      position: absolute;
      inset: 0;
      width: 45%;
      background: linear-gradient(90deg, rgba(255,255,255,0) 0%, rgba(255,255,255,0.22) 50%, rgba(255,255,255,0) 100%);
      pointer-events: none;
      animation: glossSweep 4.5s ease-in-out infinite;
    }
    .status-dot {
      animation: softPulse 2.2s ease-in-out infinite;
    }
    .hover-lift {
      transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.2s ease, border-color 0.2s ease;
    }
    .hover-lift:hover {
      transform: translateY(-2px);
      box-shadow: 0 10px 24px -8px rgba(15, 23, 42, 0.12);
    }
  </style>
</head>
<body class="min-h-screen flex items-center justify-center px-4 py-8">
  <div class="anim-card w-full max-w-md bg-white/95 backdrop-blur-md rounded-3xl border border-slate-200/90 shadow-xl shadow-slate-900/5 overflow-hidden">

    <!-- Header -->
    <div class="px-6 pt-6 pb-5 border-b border-slate-100 relative">
      <a href="<?= $isLoggedInAdmin ? 'adminpanel.php' : 'index.php' ?>" class="inline-flex items-center gap-1.5 absolute right-5 top-5 px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-xs font-bold text-slate-700 transition">
        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/>
        </svg>
        <?= $isLoggedInAdmin ? 'Panel Admin' : 'Beranda' ?>
      </a>

      <div class="flex flex-col items-center justify-center text-center">
        <a href="index.php" class="inline-flex items-center justify-center mb-2">
          <img
            src="<?= htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8') ?>"
            alt="HalimPay"
            class="h-16 w-auto max-w-[210px] object-contain transition-transform duration-300 hover:scale-105"
            onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-block';"
          />
          <span class="hidden brand-wordmark text-2xl"><span class="text-[#166534]">Halim</span><span class="text-[#e7a725]">Pay</span></span>
        </a>
        <h1 class="brand-wordmark text-2xl leading-none">
          <span class="text-[#166534]">Halim</span><span class="text-[#e7a725]">Pay</span>
        </h1>
        <p id="cardSubtitle" class="text-xs text-slate-500 mt-1.5">
          <?= is_array($currentUser) ? 'Profil Akun &amp; Kode Referral' : 'Masuk ke akun Anda untuk bertransaksi' ?>
        </p>
      </div>
    </div>

    <div class="p-6 space-y-4">
      <?php if ($message !== ''): ?>
        <div class="anim-item-1 border rounded-2xl px-4 py-3 text-xs font-semibold flex items-center gap-2.5 <?= $alertStyle ?>">
          <span class="w-2 h-2 rounded-full bg-current shrink-0"></span>
          <span><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      <?php endif; ?>

      <?php if (is_array($currentUser)): ?>
        <!-- Banner Profil Pengguna -->
        <div class="anim-item-1 gloss-box rounded-2xl p-4 bg-gradient-to-br from-emerald-800 via-emerald-700 to-teal-800 text-white shadow-lg shadow-emerald-900/15 relative">
          <div class="flex items-center gap-3.5 relative z-10">
            <div class="relative shrink-0">
              <div class="w-14 h-14 rounded-2xl bg-white/15 border border-white/30 backdrop-blur-xs flex items-center justify-center font-mono-num text-lg font-extrabold tracking-wide shadow-inner">
                <?= htmlspecialchars($userInitials, ENT_QUOTES, 'UTF-8') ?>
              </div>
              <span title="Online" class="status-dot absolute -bottom-0.5 -right-0.5 w-3.5 h-3.5 rounded-full bg-emerald-300 border-2 border-emerald-800"></span>
            </div>

            <div class="min-w-0 flex-1">
              <div class="flex items-center gap-2 flex-wrap">
                <p class="text-base font-extrabold leading-tight truncate">
                  <?= htmlspecialchars((string)$currentUser['name'], ENT_QUOTES, 'UTF-8') ?>
                </p>
                <span class="font-mono-num uppercase text-[9px] font-bold px-2 py-0.5 rounded-full <?= $isLoggedInAdmin ? 'bg-amber-400 text-slate-950' : 'bg-white/20 text-emerald-50 border border-white/25' ?>">
                  <?= htmlspecialchars(isset($currentUser['role']) ? (string)$currentUser['role'] : 'user', ENT_QUOTES, 'UTF-8') ?>
                </span>
              </div>
              <p class="font-mono-num text-[11px] text-emerald-100/90 mt-1 truncate">
                <?= htmlspecialchars((string)$currentUser['identifier'], ENT_QUOTES, 'UTF-8') ?>
              </p>
            </div>
          </div>
        </div>

        <!-- Kartu Statistik Saldo & Poin -->
        <div class="anim-item-2 grid grid-cols-2 gap-3">
          <div class="hover-lift bg-slate-50 border border-slate-200/80 rounded-2xl p-3.5 flex flex-col justify-between">
            <div class="flex items-center justify-between gap-2 mb-1.5">
              <span class="text-[11px] font-semibold text-slate-500">Saldo Dompet</span>
              <span class="w-7 h-7 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5A2.5 2.5 0 0 1 5.5 5h13A2.5 2.5 0 0 1 21 7.5v9a2.5 2.5 0 0 1-2.5 2.5h-13A2.5 2.5 0 0 1 3 16.5v-9Z"/>
                  <path stroke-linecap="round" stroke-linejoin="round" d="M16 12h2"/>
                </svg>
              </span>
            </div>
            <p class="font-mono-num text-sm sm:text-base font-extrabold text-slate-900">
              Rp <?= number_format(isset($currentUser['balance']) ? (int)$currentUser['balance'] : 0, 0, ',', '.') ?>
            </p>
          </div>

          <div class="hover-lift bg-slate-50 border border-slate-200/80 rounded-2xl p-3.5 flex flex-col justify-between">
            <div class="flex items-center justify-between gap-2 mb-1.5">
              <span class="text-[11px] font-semibold text-slate-500">Poin Loyalitas</span>
              <span class="w-7 h-7 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor">
                  <path d="M12 2.25l2.89 5.86 6.47.94-4.68 4.56 1.1 6.44L12 17.01l-5.78 3.04 1.1-6.44L2.64 9.05l6.47-.94L12 2.25z"/>
                </svg>
              </span>
            </div>
            <p class="font-mono-num text-sm sm:text-base font-extrabold text-emerald-700">
              <?= number_format(isset($currentUser['points']) ? (int)$currentUser['points'] : 0, 0, ',', '.') ?> pts
            </p>
          </div>
        </div>

        <!-- Kartu Kode Referral -->
        <div class="anim-item-3 rounded-2xl border border-dashed border-emerald-300 bg-emerald-50/50 p-4 space-y-2.5">
          <div class="flex items-center justify-between gap-2">
            <span class="text-[10px] font-extrabold uppercase tracking-wider text-emerald-800">Kode Referral Anda</span>
            <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-600">
              <svg class="w-3.5 h-3.5 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
              </svg>
              <strong class="font-mono-num text-emerald-700"><?= $referralCount ?></strong> teman
            </span>
          </div>

          <div class="flex items-center justify-between gap-2 bg-white border border-emerald-200/80 rounded-xl px-3.5 py-2.5 shadow-2xs">
            <span id="myRefCode" class="font-mono-num text-sm font-extrabold tracking-widest text-emerald-800 select-all">
              <?= htmlspecialchars((string)$currentUser['referral_code'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <button
              type="button"
              id="btnCopyRef"
              onclick="copyMyRef()"
              class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 active:scale-95 text-white font-bold text-[11px] transition-all"
            >
              <svg id="copyIcon" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                <rect x="9" y="9" width="13" height="13" rx="2"/>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
              </svg>
              <span id="copyText">Salin</span>
            </button>
          </div>
          <p class="text-[11px] text-slate-500 leading-relaxed">
            Bagikan kode ini ke teman saat mendaftar akun baru di HalimPay.
          </p>
        </div>

        <!-- Tombol Aksi -->
        <div class="anim-item-4 grid <?= $isLoggedInAdmin ? 'grid-cols-3' : 'grid-cols-2' ?> gap-2.5 pt-1">
          <?php if ($isLoggedInAdmin): ?>
            <a href="adminpanel.php" class="hover-lift flex items-center justify-center gap-1.5 py-2.5 px-2 rounded-xl bg-amber-400 hover:bg-amber-500 text-slate-950 font-bold text-xs transition active:scale-95">
              Panel Admin
            </a>
          <?php endif; ?>
          <a href="index.php" class="hover-lift gloss-box flex items-center justify-center gap-1.5 py-2.5 px-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition active:scale-95">
            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M13 2L3 14h7l-1 8 10-12h-7l1-8z"/>
            </svg>
            Transaksi
          </a>
          <a href="login-daftar.php?logout=1" class="hover-lift flex items-center justify-center gap-1.5 py-2.5 px-2 rounded-xl border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs transition active:scale-95">
            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>
            </svg>
            Keluar
          </a>
        </div>
      <?php else: ?>
        <!-- Form Login -->
        <form id="formLogin" method="POST" action="" class="space-y-4">
          <input type="hidden" name="form_mode" value="login" />
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">No. HP / Email / Username</label>
            <input
              type="text"
              name="identifier"
              required
              placeholder="081234567890 atau admin"
              class="w-full font-mono-num text-sm text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">Password</label>
            <input
              type="password"
              name="password"
              required
              placeholder="••••••••"
              class="w-full font-mono-num text-sm text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>

          <button
            type="submit"
            class="gloss-box w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 active:scale-[0.98] text-white font-bold text-sm transition shadow-sm"
          >
            Masuk
          </button>

          <div class="pt-3 border-t border-slate-100 text-center space-y-2">
            <p class="text-xs text-slate-500">Belum punya akun HalimPay?</p>
            <button
              type="button"
              onclick="toggleMode('register')"
              class="w-full py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs transition"
            >
              Daftar Akun Baru
            </button>
          </div>
        </form>

        <!-- Form Daftar -->
        <form id="formRegister" method="POST" action="" class="space-y-3.5 hidden">
          <input type="hidden" name="form_mode" value="register" />
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Nama Lengkap</label>
            <input
              type="text"
              name="name"
              required
              placeholder="Nama Anda"
              class="w-full text-sm text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">No. HP / Email / Username</label>
            <input
              type="text"
              name="identifier"
              required
              placeholder="081234567890"
              class="w-full font-mono-num text-sm text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Password (min. 6 karakter)</label>
            <input
              type="password"
              name="password"
              required
              minlength="6"
              placeholder="••••••••"
              class="w-full font-mono-num text-sm text-slate-900 placeholder:text-slate-400 bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider text-emerald-800 mb-1">Kode Referral Teman (Opsional)</label>
            <input
              type="text"
              name="referral_code"
              placeholder="Contoh: HP8X4K2M"
              class="w-full font-mono-num text-sm uppercase text-slate-900 placeholder:text-slate-400 bg-emerald-50/50 border border-emerald-200 rounded-xl px-4 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600 transition"
            />
          </div>

          <button
            type="submit"
            class="gloss-box w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 active:scale-[0.98] text-white font-bold text-sm transition shadow-sm"
          >
            Daftar &amp; Buat Kode Referral
          </button>

          <div class="pt-2 text-center">
            <button
              type="button"
              onclick="toggleMode('login')"
              class="text-xs font-bold text-slate-600 hover:text-slate-900 transition"
            >
              Sudah punya akun? Kembali ke Login
            </button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <!-- Toast Notifikasi Salin -->
  <div id="copyToast" class="fixed bottom-6 left-1/2 -translate-x-1/2 z-50 px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold shadow-lg opacity-0 pointer-events-none translate-y-2 transition-all duration-200">
    Kode referral disalin!
  </div>

  <script>
    function toggleMode(mode) {
      const isLogin = mode === 'login';
      const loginForm = document.getElementById('formLogin');
      const regForm = document.getElementById('formRegister');
      const subtitle = document.getElementById('cardSubtitle');
      if (!loginForm || !regForm) return;
      loginForm.classList.toggle('hidden', !isLogin);
      regForm.classList.toggle('hidden', isLogin);
      if (subtitle) {
        subtitle.textContent = isLogin
          ? 'Masuk ke akun Anda untuk bertransaksi'
          : 'Buat akun baru dan dapatkan kode referral';
      }
    }

    function showCopyFeedback() {
      const btn = document.getElementById('btnCopyRef');
      const txt = document.getElementById('copyText');
      const toast = document.getElementById('copyToast');

      if (txt) txt.textContent = 'Tersalin!';
      if (btn) btn.classList.replace('bg-emerald-700', 'bg-slate-900');

      if (toast) {
        toast.classList.remove('opacity-0', 'translate-y-2', 'pointer-events-none');
        toast.classList.add('opacity-100', 'translate-y-0');
      }

      clearTimeout(window.__hpCopyTimer);
      window.__hpCopyTimer = setTimeout(() => {
        if (txt) txt.textContent = 'Salin';
        if (btn) btn.classList.replace('bg-slate-900', 'bg-emerald-700');
        if (toast) {
          toast.classList.add('opacity-0', 'translate-y-2', 'pointer-events-none');
          toast.classList.remove('opacity-100', 'translate-y-0');
        }
      }, 2000);
    }

    function copyMyRef() {
      const el = document.getElementById('myRefCode');
      if (!el) return;
      const code = el.textContent.trim();
      if (!code) return;

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(code).then(showCopyFeedback).catch(() => {
          fallbackCopy(code);
        });
      } else {
        fallbackCopy(code);
      }
    }

    function fallbackCopy(text) {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); } catch (e) {}
      document.body.removeChild(ta);
      showCopyFeedback();
    }
  </script>
</body>
</html>
