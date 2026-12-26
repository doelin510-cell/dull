<?php
// pengaturan_api.php - Halaman ubah kredensial (Dev & Production API Key), mode, webhook, margin & upload logo HalimPay
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/api.php';

$message     = '';
$messageType = 'info';

if (empty($_SESSION['hp_csrf_token'])) {
    $_SESSION['hp_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['hp_csrf_token'];

$currentConfig = [
    'id'             => null,
    'username'       => '',
    'api_key'        => '',
    'production_key' => '',
    'dev_username'   => '',
    'dev_api_key'    => '',
    'webhook_secret' => '',
    'api_mode'       => 'development',
    'margin'         => 1500,
    'margin_enabled' => true,
    'logo_url'       => 'logo-halimpay.png',
    'updated_at'     => null,
];

function isAdminSession(PDO $pdo)
{
    $uid = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
    if ($uid <= 0) {
        return false;
    }

    try {
        $stmt = $pdo->prepare("SELECT role FROM halimpay_users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && isset($row['role'])) {
            return strtolower(trim((string)$row['role'])) === 'admin';
        }
    } catch (Throwable $e) {
        // Fallback ke session jika tabel belum siap
    }

    return strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? ''))) === 'admin';
}

function sanitizeLogoPath($rawPath, $fallback = 'logo-halimpay.png')
{
    $clean = str_replace('\\', '/', trim((string)$rawPath));
    if ($clean === '' || strpos($clean, '..') !== false) {
        return $fallback;
    }
    if (preg_match('/^(https?:\/\/|data:|javascript:|vbscript:)/i', $clean)) {
        return $fallback;
    }
    $clean = ltrim($clean, '/');
    if ($clean === '' || !preg_match('/^[a-zA-Z0-9._\/-]+$/', $clean)) {
        return $fallback;
    }
    return $clean;
}

function handleLogoUpload(array $file)
{
    if (!isset($file['error']) || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['uploaded' => false, 'path' => null, 'error' => null];
    }

    $errCode = (int)$file['error'];
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['uploaded' => false, 'path' => null, 'error' => 'Upload gagal (kode error ' . $errCode . ').'];
    }

    $maxBytes = 3 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) > $maxBytes) {
        return ['uploaded' => false, 'path' => null, 'error' => 'Ukuran file logo maksimal 3 MB.'];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['uploaded' => false, 'path' => null, 'error' => 'File upload tidak valid.'];
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        return ['uploaded' => false, 'path' => null, 'error' => 'File yang dipilih bukan gambar valid.'];
    }

    $mimeToExt = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];
    $ext = $mimeToExt[$imgInfo['mime']] ?? null;
    if ($ext === null) {
        return ['uploaded' => false, 'path' => null, 'error' => 'Format gambar harus PNG, JPG, WEBP, atau GIF.'];
    }

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        return ['uploaded' => false, 'path' => null, 'error' => 'Folder uploads tidak bisa dibuat.'];
    }

    $suffix   = bin2hex(random_bytes(4));
    $fileName = 'logo-halimpay-' . date('YmdHis') . '-' . $suffix . '.' . $ext;
    $destPath = $uploadDir . '/' . $fileName;

    if (!@move_uploaded_file($tmpName, $destPath)) {
        return ['uploaded' => false, 'path' => null, 'error' => 'Gagal memindahkan file ke folder uploads/.'];
    }

    return ['uploaded' => true, 'path' => 'uploads/' . $fileName, 'error' => null];
}

$isAdmin = false;

if (!empty($dbReady) && ($pdo instanceof PDO)) {
    try {
        hpEnsureTables($pdo);
        $loaded                    = hpLoadApiConfig($pdo);
        $currentConfig             = array_merge($currentConfig, $loaded);
        $currentConfig['logo_url'] = sanitizeLogoPath($currentConfig['logo_url']);
        $isAdmin                   = isAdminSession($pdo);
    } catch (Throwable $e) {
        $message     = 'Gagal menyiapkan konfigurasi database: ' . $e->getMessage();
        $messageType = 'error';
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        if (!$isAdmin) {
            $message     = 'Akses ditolak: hanya admin yang dapat mengubah konfigurasi API dan logo.';
            $messageType = 'error';
        } elseif ($postedToken === '' || !hash_equals($csrfToken, $postedToken)) {
            $message     = 'Sesi form tidak valid (CSRF mismatch). Silakan muat ulang halaman.';
            $messageType = 'error';
        } else {
            $username      = trim((string)($_POST['username'] ?? ''));
            $devApiKey     = trim((string)($_POST['api_key'] ?? ''));
            $productionKey = trim((string)($_POST['production_key'] ?? ''));
            $webhookSecret = trim((string)($_POST['webhook_secret'] ?? ''));
            $apiMode       = hpNormalizeApiMode($_POST['api_mode'] ?? 'development');
            $margin        = (int)($_POST['margin'] ?? 0);
            $marginEnabled = isset($_POST['margin_enabled']) ? 1 : 0;
            $logoUrl       = sanitizeLogoPath($_POST['logo_url'] ?? $currentConfig['logo_url'], $currentConfig['logo_url']);

            $uploadResult = handleLogoUpload($_FILES['logo_file'] ?? []);
            $activeKey    = ($apiMode === 'production') ? $productionKey : $devApiKey;

            if ($uploadResult['error'] !== null) {
                $message     = (string)$uploadResult['error'];
                $messageType = 'error';
            } elseif ($username === '') {
                $message     = 'Username Digiflazz wajib diisi.';
                $messageType = 'error';
            } elseif (strlen($webhookSecret) > 100) {
                $message     = 'Webhook Secret maksimal 100 karakter (sesuai ketentuan Digiflazz).';
                $messageType = 'error';
            } elseif ($activeKey === '') {
                $message = ($apiMode === 'production')
                    ? 'Production API Key wajib diisi saat Mode API aktif berada di Production.'
                    : 'API Key (Development / Test) wajib diisi saat Mode API aktif berada di Development.';
                $messageType = 'error';
            } else {
                $oldLogoUrl = (string)$currentConfig['logo_url'];
                if (!empty($uploadResult['uploaded']) && !empty($uploadResult['path'])) {
                    $logoUrl = (string)$uploadResult['path'];
                }

                try {
                    if (!empty($currentConfig['id'])) {
                        $pdo->prepare("
                            UPDATE digiflazz_config
                            SET username = :username,
                                api_key = :api_key,
                                production_key = :production_key,
                                dev_username = :dev_username,
                                dev_api_key = :dev_api_key,
                                webhook_secret = :webhook_secret,
                                api_mode = :api_mode,
                                margin = :margin,
                                margin_enabled = :margin_enabled,
                                logo_url = :logo_url
                            WHERE id = :id
                        ")->execute([
                            ':username'       => $username,
                            ':api_key'        => $activeKey,
                            ':production_key' => $productionKey,
                            ':dev_username'   => $username,
                            ':dev_api_key'    => $devApiKey,
                            ':webhook_secret' => $webhookSecret,
                            ':api_mode'       => $apiMode,
                            ':margin'         => $margin,
                            ':margin_enabled' => $marginEnabled,
                            ':logo_url'       => $logoUrl,
                            ':id'             => (int)$currentConfig['id'],
                        ]);
                    } else {
                        $pdo->prepare("
                            INSERT INTO digiflazz_config
                                (username, api_key, production_key, dev_username, dev_api_key, webhook_secret, api_mode, margin, margin_enabled, logo_url)
                            VALUES
                                (:username, :api_key, :production_key, :dev_username, :dev_api_key, :webhook_secret, :api_mode, :margin, :margin_enabled, :logo_url)
                        ")->execute([
                            ':username'       => $username,
                            ':api_key'        => $activeKey,
                            ':production_key' => $productionKey,
                            ':dev_username'   => $username,
                            ':dev_api_key'    => $devApiKey,
                            ':webhook_secret' => $webhookSecret,
                            ':api_mode'       => $apiMode,
                            ':margin'         => $margin,
                            ':margin_enabled' => $marginEnabled,
                            ':logo_url'       => $logoUrl,
                        ]);
                    }

                    if (!empty($uploadResult['uploaded']) && $oldLogoUrl !== $logoUrl && strpos($oldLogoUrl, 'uploads/') === 0) {
                        $oldFullPath = realpath(__DIR__ . '/' . $oldLogoUrl);
                        $uploadsRoot = realpath(__DIR__ . '/uploads');
                        if ($oldFullPath !== false && $uploadsRoot !== false && strpos($oldFullPath, $uploadsRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFullPath)) {
                            @unlink($oldFullPath);
                        }
                    }

                    $currentConfig = array_merge($currentConfig, hpLoadApiConfig($pdo));
                    $message       = 'Pengaturan API (' . strtoupper($currentConfig['api_mode']) . '), webhook, margin, dan logo berhasil disimpan.';
                    $messageType   = 'success';
                } catch (Throwable $e) {
                    $message     = 'Gagal menyimpan pengaturan ke database: ' . $e->getMessage();
                    $messageType = 'error';
                }
            }
        }
    }
} else {
    $message     = 'Koneksi database gagal: ' . (string)($dbError ?? 'Tidak diketahui');
    $messageType = 'error';
}

$alertClass = 'bg-amber-50 border-amber-300 text-amber-900';
if ($messageType === 'success') $alertClass = 'bg-emerald-50 border-emerald-300 text-emerald-900';
elseif ($messageType === 'error') $alertClass = 'bg-rose-50 border-rose-300 text-rose-900';

$previewLogo   = htmlspecialchars((string)$currentConfig['logo_url'], ENT_QUOTES, 'UTF-8');
$activeMode    = htmlspecialchars((string)$currentConfig['api_mode'], ENT_QUOTES, 'UTF-8');
$modeLabel     = strtoupper((string)$currentConfig['api_mode']);
$marginEnabled = !empty($currentConfig['margin_enabled']);
$adminName     = trim((string)($_SESSION['halimpay_user_name'] ?? 'Admin'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Integrasi API &amp; Logo — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    body, button, input, select, textarea { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
    body { background-color: #f1f5f9; color: #0f172a; }
    .font-mono-num { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-variant-numeric: tabular-nums; }
    .sidebar-scroll::-webkit-scrollbar { width: 5px; }
    .sidebar-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }
  </style>
</head>
<body class="min-h-screen antialiased">

  <div id="drawerBackdrop" onclick="closeAdminDrawer()" class="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-[1px] opacity-0 pointer-events-none transition-opacity duration-200 lg:hidden"></div>

  <div class="min-h-screen flex">
    <!-- Sidebar -->
    <aside id="adminDrawer" aria-label="Navigasi Admin" class="fixed lg:sticky top-0 left-0 z-50 lg:z-20 h-screen w-64 shrink-0 bg-white border-r border-slate-200/90 transform -translate-x-full lg:translate-x-0 transition-transform duration-200 ease-out flex flex-col">
      <div class="h-14 sm:h-16 px-4 border-b border-slate-200/80 flex items-center justify-between gap-2">
        <a href="paneladmin.php" class="flex items-center gap-2 min-w-0">
          <img src="<?= $previewLogo ?>" alt="HalimPay" class="h-7 w-auto object-contain shrink-0" onerror="this.style.display='none'" />
          <span class="font-extrabold text-base tracking-tight leading-none whitespace-nowrap">
            <span class="text-emerald-800">Halim</span><span class="text-amber-500">Pay</span>
          </span>
        </a>
        <button type="button" onclick="closeAdminDrawer()" aria-label="Tutup menu" class="lg:hidden w-8 h-8 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 flex items-center justify-center transition">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
      </div>

      <nav class="flex-1 px-3 py-3.5 space-y-4 overflow-y-auto sidebar-scroll text-[13px]">
        <div>
          <p class="px-2.5 mb-1.5 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase">ADMIN</p>
          <div class="space-y-0.5">
            <a href="paneladmin.php" class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium"><span>Dashboard</span></a>
            <a href="pengaturan_api.php" class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg bg-emerald-50 text-emerald-800 font-bold border border-emerald-200/70"><span>Integrasi API</span></a>
            <a href="produk.php" class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium"><span>Produk / Service</span></a>
            <a href="metode-pembayaran.php" class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-slate-600 hover:bg-slate-100 font-medium"><span>Metode Pembayaran</span></a>
          </div>
        </div>
      </nav>

      <div class="p-3.5 border-t border-slate-200/80 bg-slate-50/70">
        <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Admin Aktif</p>
        <p class="text-xs font-extrabold text-slate-800 truncate mt-0.5"><?= htmlspecialchars($adminName !== '' ? $adminName : 'Tamu', ENT_QUOTES, 'UTF-8') ?></p>
        <p class="font-mono-num text-[11px] font-bold mt-0.5 <?= $activeMode === 'production' ? 'text-emerald-600' : 'text-rose-500' ?>">Mode: <?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
    </aside>

    <!-- Main Area -->
    <div class="flex-1 min-w-0 flex flex-col">
      <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200/80">
        <div class="w-full max-w-5xl mx-auto px-3 sm:px-6 h-14 sm:h-16 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <button type="button" id="btnOpenDrawer" onclick="openAdminDrawer()" aria-label="Buka menu navigasi" class="lg:hidden w-9 h-9 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 flex items-center justify-center shrink-0 transition">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div class="min-w-0">
              <h1 class="text-sm sm:text-base font-extrabold text-slate-900 truncate">Integrasi API &amp; Logo</h1>
              <p class="text-[11px] text-slate-500 truncate hidden sm:block">HalimPay › Admin › Pengaturan API</p>
            </div>
          </div>

          <div class="flex items-center gap-2 shrink-0">
            <span class="font-mono-num text-[11px] font-bold px-2.5 py-1 rounded-lg <?= $activeMode === 'production' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-600 border border-rose-200' ?>"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            <a href="index.php" class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-bold bg-slate-900 hover:bg-slate-800 text-white transition whitespace-nowrap">Ke Kasir</a>
          </div>
        </div>
      </header>

      <main class="w-full max-w-5xl mx-auto px-3 sm:px-6 pt-5 pb-12 space-y-4">
        <?php if (!$isAdmin && !empty($dbReady)): ?>
          <div role="alert" class="rounded-2xl border px-4 py-3 text-xs font-semibold bg-amber-50 border-amber-300 text-amber-900 flex items-center gap-2">
            <span>⚠️</span>
            <span>Anda belum login sebagai <span class="font-mono-num font-bold">admin</span>. Form hanya dapat dilihat dan tombol simpan dinonaktifkan.</span>
          </div>
        <?php endif; ?>

        <?php if ($message !== ''): ?>
          <div role="alert" class="rounded-2xl border px-4 py-3 text-xs font-semibold <?= $alertClass ?>">
            <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
          </div>
        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data" class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />

          <!-- Kolom Kiri: Identitas & Status -->
          <div class="lg:col-span-5 space-y-4">
            <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm space-y-4">
              <div>
                <h2 class="text-sm font-extrabold text-slate-900">Identitas &amp; Logo</h2>
                <p class="text-[11px] text-slate-500 mt-0.5">Unggah logo baru (PNG, JPG, WEBP, GIF, maks 3 MB) atau isi path manual.</p>
              </div>

              <div class="flex items-center gap-4 p-3.5 rounded-xl bg-slate-50 border border-slate-200/80">
                <div class="w-16 h-16 rounded-xl bg-white border border-slate-200 shadow-xs flex items-center justify-center overflow-hidden shrink-0">
                  <img id="headerLogoPreview" src="<?= $previewLogo ?>" alt="Logo HalimPay" class="w-full h-full object-contain p-1" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';" />
                  <span class="hidden w-full h-full items-center justify-center font-mono-num font-extrabold text-xl bg-gradient-to-br from-emerald-600 to-amber-400 text-white">H</span>
                </div>
                <div class="min-w-0">
                  <p class="text-xs font-extrabold text-slate-800">Pratinjau Logo</p>
                  <p class="text-[11px] text-slate-500 truncate mt-0.5 font-mono-num"><?= $previewLogo ?></p>
                </div>
              </div>

              <div>
                <label for="logo_file" class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">Upload dari Galeri</label>
                <input type="file" id="logo_file" name="logo_file" accept="image/png,image/jpeg,image/webp,image/gif" onchange="previewGalleryFile(this)" class="w-full text-xs text-slate-600 bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-emerald-700 file:text-white hover:file:bg-emerald-800 cursor-pointer" />
                <p id="logoFileError" class="hidden text-[11px] font-semibold text-rose-600 mt-1"></p>
              </div>

              <div>
                <label for="logo_url" class="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">Path / URL Logo Aktif</label>
                <input type="text" id="logo_url" name="logo_url" oninput="syncLogoPreview(this.value)" value="<?= $previewLogo ?>" class="w-full font-mono-num text-xs text-slate-800 bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600" />
              </div>
            </section>

            <section class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-sm space-y-3">
              <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Ringkasan Konfigurasi</h2>
              <div class="grid grid-cols-2 gap-2.5 text-xs">
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200/80">
                  <span class="text-[11px] text-slate-500 block">Mode Aktif</span>
                  <span class="font-mono-num font-extrabold <?= $activeMode === 'production' ? 'text-emerald-700' : 'text-rose-600' ?>"><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200/80">
                  <span class="text-[11px] text-slate-500 block">Margin Global</span>
                  <span class="font-mono-num font-extrabold <?= $marginEnabled ? 'text-amber-700' : 'text-slate-400 line-through' ?>">Rp <?= number_format((int)$currentConfig['margin'], 0, ',', '.') ?></span>
                </div>
              </div>
              <?php if (!empty($currentConfig['updated_at'])): ?>
                <p class="text-[11px] text-slate-500 font-mono-num pt-1">
                  Terakhir diubah: <?= htmlspecialchars((string)$currentConfig['updated_at'], ENT_QUOTES, 'UTF-8') ?>
                </p>
              <?php endif; ?>
            </section>
          </div>

          <!-- Kolom Kanan: Kredensial Digiflazz -->
          <div class="lg:col-span-7">
            <section class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-sm space-y-4">
              <div class="border-b border-slate-100 pb-3">
                <h2 class="text-base font-extrabold text-slate-900">Kredensial Digiflazz &amp; Margin</h2>
                <p class="text-xs text-slate-500 mt-0.5">Atur kunci API Development/Production, Webhook Secret, serta margin keuntungan default per produk.</p>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label for="username" class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1.5">Username Digiflazz</label>
                  <input type="text" id="username" name="username" required value="<?= htmlspecialchars((string)$currentConfig['username'], ENT_QUOTES, 'UTF-8') ?>" placeholder="contoh: user123" class="w-full font-mono-num text-sm font-semibold text-slate-900 bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600" />
                </div>

                <div>
                  <label for="api_mode" class="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1.5">Mode API Aktif</label>
                  <select id="api_mode" name="api_mode" class="w-full font-mono-num text-xs sm:text-sm font-bold text-slate-900 bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600">
                    <option value="development" <?= $activeMode === 'development' ? 'selected' : '' ?>>Development (API Key / Dev)</option>
                    <option value="production" <?= $activeMode === 'production' ? 'selected' : '' ?>>Production (Production API Key)</option>
                  </select>
                </div>
              </div>

              <div>
                <div class="flex items-center justify-between mb-1.5">
                  <label for="api_key" class="text-[11px] font-bold uppercase tracking-wider text-slate-600">API Key (Development / Test)</label>
                  <button type="button" onclick="toggleSecret('api_key', this)" class="text-[11px] font-bold text-emerald-700 hover:text-emerald-800">Tampilkan</button>
                </div>
                <input type="password" id="api_key" name="api_key" value="<?= htmlspecialchars((string)$currentConfig['dev_api_key'], ENT_QUOTES, 'UTF-8') ?>" placeholder="dev-xxxxxxxxxxxxxxxx" class="w-full font-mono-num text-sm text-slate-900 bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600" />
              </div>

              <div>
                <div class="flex items-center justify-between mb-1.5">
                  <label for="production_key" class="text-[11px] font-bold uppercase tracking-wider text-amber-700">Production API Key</label>
                  <button type="button" onclick="toggleSecret('production_key', this)" class="text-[11px] font-bold text-amber-700 hover:text-amber-800">Tampilkan</button>
                </div>
                <input type="password" id="production_key" name="production_key" value="<?= htmlspecialchars((string)$currentConfig['production_key'], ENT_QUOTES, 'UTF-8') ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" class="w-full font-mono-num text-sm text-slate-900 bg-amber-50/40 border border-amber-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-amber-500/30 focus:border-amber-500" />
              </div>

              <div>
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                  <label for="webhook_secret" class="text-[11px] font-bold uppercase tracking-wider text-slate-600">Webhook Secret (Opsional)</label>
                  <div class="flex items-center gap-3">
                    <button type="button" onclick="generateWebhookSecret()" class="text-[11px] font-bold text-emerald-700 hover:text-emerald-800">Generate</button>
                    <button type="button" onclick="copySecret('webhook_secret', this)" class="text-[11px] font-bold text-blue-600 hover:text-blue-700">Salin</button>
                    <button type="button" id="toggleWebhookBtn" onclick="toggleSecret('webhook_secret', this)" class="text-[11px] font-bold text-slate-600 hover:text-slate-900">Tampilkan</button>
                  </div>
                </div>
                <input type="password" id="webhook_secret" name="webhook_secret" maxlength="100" oninput="updateSecretCounter()" value="<?= htmlspecialchars((string)$currentConfig['webhook_secret'], ENT_QUOTES, 'UTF-8') ?>" placeholder="rahasia-webhook-digiflazz" class="w-full font-mono-num text-sm text-slate-900 bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600" />
                <div class="flex items-center justify-between gap-2 mt-1">
                  <p class="text-[11px] text-slate-500">Maksimal 100 karakter (sesuai aturan Digiflazz). Pastikan nilainya sama persis dengan di dashboard Digiflazz untuk <span class="font-mono-num font-bold">webhook.php</span>.</p>
                  <span id="webhookSecretCount" class="font-mono-num text-[11px] font-bold text-slate-400 shrink-0">0/100</span>
                </div>
              </div>

              <div class="pt-1 space-y-2.5">
                <div class="flex items-center justify-between gap-3">
                  <label for="margin" class="text-[11px] font-bold uppercase tracking-wider text-slate-600">Margin Keuntungan Global per Produk (Rp)</label>
                  <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                    <input type="checkbox" name="margin_enabled" value="1" <?= $marginEnabled ? 'checked' : '' ?> class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600" />
                    <span class="text-[11px] font-bold text-slate-700">Aktifkan Margin</span>
                  </label>
                </div>
                <div class="relative">
                  <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-xs font-bold text-slate-400 font-mono-num">Rp</span>
                  <input type="number" id="margin" name="margin" step="50" value="<?= (int)$currentConfig['margin'] ?>" class="w-full font-mono-num text-sm font-bold text-emerald-700 bg-slate-50 border border-slate-300 rounded-xl pl-10 pr-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600" />
                </div>
                <p class="text-[11px] text-slate-500">Berlaku untuk produk yang belum memiliki margin individu di halaman <a href="produk.php" class="text-emerald-700 font-bold hover:underline">Produk / Service</a>.</p>
              </div>

              <div class="pt-2 flex flex-col sm:flex-row sm:items-center justify-end gap-2.5 border-t border-slate-100">
                <a href="produk.php" class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl border border-slate-300 text-xs font-bold text-slate-700 hover:bg-slate-50 transition">Kelola Produk</a>
                <button type="submit" <?= !$isAdmin ? 'disabled' : '' ?> class="inline-flex items-center justify-center px-6 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-300 disabled:text-slate-500 disabled:cursor-not-allowed text-white font-bold text-xs sm:text-sm transition shadow-sm">
                  Simpan Pengaturan
                </button>
              </div>
            </section>
          </div>
        </form>
      </main>
    </div>
  </div>

  <script>
    function openAdminDrawer() {
      const drawer = document.getElementById('adminDrawer');
      const backdrop = document.getElementById('drawerBackdrop');
      if (!drawer || !backdrop) return;
      drawer.classList.remove('-translate-x-full');
      backdrop.classList.remove('opacity-0', 'pointer-events-none');
      document.body.style.overflow = 'hidden';
    }

    function closeAdminDrawer() {
      const drawer = document.getElementById('adminDrawer');
      const backdrop = document.getElementById('drawerBackdrop');
      if (!drawer || !backdrop) return;
      drawer.classList.add('-translate-x-full');
      backdrop.classList.add('opacity-0', 'pointer-events-none');
      document.body.style.overflow = '';
    }

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeAdminDrawer();
    });

    function toggleSecret(id, btn) {
      const el = document.getElementById(id);
      if (!el) return;
      const isPass = el.type === 'password';
      el.type = isPass ? 'text' : 'password';
      btn.textContent = isPass ? 'Sembunyikan' : 'Tampilkan';
    }

    function updateSecretCounter() {
      const el = document.getElementById('webhook_secret');
      const counter = document.getElementById('webhookSecretCount');
      if (!el || !counter) return;
      const len = el.value.length;
      counter.textContent = len + '/100';
      counter.className = 'font-mono-num text-[11px] font-bold shrink-0 ' + (len > 100 ? 'text-rose-600' : 'text-slate-400');
    }

    function generateWebhookSecret() {
      const el = document.getElementById('webhook_secret');
      if (!el) return;

      const bytes = new Uint8Array(24);
      window.crypto.getRandomValues(bytes);
      const secret = 'hp_' + Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');

      el.value = secret;
      el.type = 'text';
      const toggleBtn = document.getElementById('toggleWebhookBtn');
      if (toggleBtn) toggleBtn.textContent = 'Sembunyikan';
      updateSecretCounter();
    }

    function copySecret(id, btn) {
      const el = document.getElementById(id);
      if (!el || !el.value) return;

      navigator.clipboard.writeText(el.value).then(() => {
        const oldText = btn.textContent;
        btn.textContent = 'Tersalin!';
        setTimeout(() => { btn.textContent = oldText; }, 1500);
      });
    }

    function showImgPreview(src) {
      const img = document.getElementById('headerLogoPreview');
      const fallback = img.nextElementSibling;
      if (!src) {
        img.style.display = 'none';
        fallback.style.display = 'flex';
        return;
      }
      img.style.display = 'block';
      fallback.style.display = 'none';
      img.src = src;
    }

    function syncLogoPreview(val) {
      showImgPreview((val || '').trim());
    }

    function previewGalleryFile(input) {
      const errEl = document.getElementById('logoFileError');
      const file = input.files && input.files[0];
      if (!file) {
        if (errEl) errEl.classList.add('hidden');
        return;
      }
      const maxBytes = 3 * 1024 * 1024;
      if (file.size > maxBytes) {
        if (errEl) {
          errEl.textContent = 'Ukuran file melebihi 3 MB. Pilih gambar yang lebih kecil.';
          errEl.classList.remove('hidden');
        }
        input.value = '';
        return;
      }
      if (errEl) errEl.classList.add('hidden');
      const r = new FileReader();
      r.onload = e => showImgPreview(e.target.result);
      r.readAsDataURL(file);
    }

    document.addEventListener('DOMContentLoaded', updateSecretCounter);
  </script>
</body>
</html>
