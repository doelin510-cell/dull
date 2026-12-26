<?php
// pengaturanproduk.php - Manajemen Ikon Kategori & Operator HalimPay (Khusus Admin, PHP 7.3+ / 8.x)
ini_set('display_errors', '0');
error_reporting(E_ALL);

$sessionLifetime = 60 * 60 * 24 * 7;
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
$sessRole    = strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? '')));

if ($sessUid <= 0 || $sessRole !== 'admin') {
    $_SESSION['halimpay_login_notice'] = 'Halaman Pengaturan Produk khusus untuk Admin.';
    $_SESSION['halimpay_redirect_after_login'] = 'pengaturanproduk.php';
    if (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Akses khusus Admin.']);
        exit;
    }
    header('Location: login-daftar.php?notice=admin_only');
    exit;
}

if (empty($_SESSION['halimpay_csrf_token'])) {
    $_SESSION['halimpay_csrf_token'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['halimpay_csrf_token'];

function ensurePengaturanSchema(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_category_icons (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            cat_key VARCHAR(64) NOT NULL,
            label_name VARCHAR(100) NOT NULL,
            icon_path VARCHAR(255) NOT NULL DEFAULT '📦',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_cat_key (cat_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_operator_icons (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            cat_key VARCHAR(64) NOT NULL DEFAULT 'pulsa',
            operator_code VARCHAR(80) NOT NULL,
            display_name VARCHAR(100) NOT NULL,
            icon_path VARCHAR(255) NOT NULL DEFAULT '💳',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function normalizeKeySlug($raw)
{
    $s = strtolower(trim((string)$raw));
    $s = preg_replace('/[^a-z0-9_]+/', '_', $s);
    return trim((string)$s, '_');
}

function handleIconUpload($fileField, $fallbackValue = '')
{
    if (!isset($_FILES[$fileField]) || !is_array($_FILES[$fileField])) {
        return trim((string)$fallbackValue);
    }
    $f = $_FILES[$fileField];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($f['tmp_name'])) {
        return trim((string)$fallbackValue);
    }

    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    $allowed = ['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif'];
    if (!in_array($ext, $allowed, true)) {
        return trim((string)$fallbackValue);
    }

    $uploadDir = __DIR__ . '/uploads/icons';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    $newName = 'icon_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest    = $uploadDir . '/' . $newName;
    if (@move_uploaded_file($f['tmp_name'], $dest)) {
        return 'uploads/icons/' . $newName;
    }
    return trim((string)$fallbackValue);
}

$logoFile   = 'logo-halimpay.png';
$categories = [];
$operators  = [];

if ($dbReadyFlag && ($pdo instanceof PDO)) {
    ensurePengaturanSchema($pdo);

    try {
        $cfgLogo = $pdo->query("SELECT logo_url FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetchColumn();
        if (is_string($cfgLogo) && trim($cfgLogo) !== '') {
            $logoFile = trim($cfgLogo);
        }
    } catch (Throwable $ignored) {
    }

    // Handle AJAX CRUD
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && (string)$_POST['ajax'] === '1') {
        header('Content-Type: application/json; charset=utf-8');
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $postedToken)) {
            echo json_encode(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.']);
            exit;
        }

        $act = trim((string)($_POST['action'] ?? ''));

        try {
            if ($act === 'save_category') {
                $id        = (int)($_POST['id'] ?? 0);
                $catKey    = normalizeKeySlug($_POST['cat_key'] ?? '');
                $labelName = trim((string)($_POST['label_name'] ?? ''));
                $iconText  = trim((string)($_POST['icon_text'] ?? '📦'));
                $iconPath  = handleIconUpload('icon_file', $iconText !== '' ? $iconText : '📦');

                if ($catKey === '' || $labelName === '') {
                    echo json_encode(['ok' => false, 'message' => 'Key Kategori dan Nama Label wajib diisi.']);
                    exit;
                }

                if ($id > 0) {
                    $stmt = $pdo->prepare("UPDATE halimpay_category_icons SET cat_key = :ck, label_name = :ln, icon_path = :ip WHERE id = :id");
                    $stmt->execute([':ck' => $catKey, ':ln' => $labelName, ':ip' => $iconPath, ':id' => $id]);
                    $msg = 'Kategori berhasil diperbarui.';
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO halimpay_category_icons (cat_key, label_name, icon_path)
                        VALUES (:ck, :ln, :ip)
                        ON DUPLICATE KEY UPDATE label_name = VALUES(label_name), icon_path = VALUES(icon_path)
                    ");
                    $stmt->execute([':ck' => $catKey, ':ln' => $labelName, ':ip' => $iconPath]);
                    $msg = 'Kategori berhasil ditambahkan.';
                }
            } elseif ($act === 'delete_category') {
                $id = (int)($_POST['id'] ?? 0);
                $pdo->prepare("DELETE FROM halimpay_category_icons WHERE id = :id")->execute([':id' => $id]);
                $msg = 'Kategori berhasil dihapus.';
            } elseif ($act === 'save_operator') {
                $id           = (int)($_POST['id'] ?? 0);
                $catKey       = normalizeKeySlug($_POST['cat_key'] ?? 'pulsa');
                $operatorCode = strtoupper(normalizeKeySlug($_POST['operator_code'] ?? ''));
                $displayName  = trim((string)($_POST['display_name'] ?? ''));
                $iconText     = trim((string)($_POST['icon_text'] ?? '💳'));
                $iconPath     = handleIconUpload('icon_file', $iconText !== '' ? $iconText : '💳');

                if ($catKey === '' || $displayName === '') {
                    echo json_encode(['ok' => false, 'message' => 'Kategori dan Nama Operator wajib diisi.']);
                    exit;
                }
                if ($operatorCode === '') {
                    $operatorCode = strtoupper(normalizeKeySlug($displayName . '_' . $catKey));
                }

                if ($id > 0) {
                    $stmt = $pdo->prepare("UPDATE halimpay_operator_icons SET cat_key = :ck, operator_code = :oc, display_name = :dn, icon_path = :ip WHERE id = :id");
                    $stmt->execute([':ck' => $catKey, ':oc' => $operatorCode, ':dn' => $displayName, ':ip' => $iconPath, ':id' => $id]);
                    $msg = 'Operator berhasil diperbarui.';
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO halimpay_operator_icons (cat_key, operator_code, display_name, icon_path)
                        VALUES (:ck, :oc, :dn, :ip)
                    ");
                    $stmt->execute([':ck' => $catKey, ':oc' => $operatorCode, ':dn' => $displayName, ':ip' => $iconPath]);
                    $msg = 'Operator berhasil ditambahkan.';
                }
            } elseif ($act === 'delete_operator') {
                $id = (int)($_POST['id'] ?? 0);
                $pdo->prepare("DELETE FROM halimpay_operator_icons WHERE id = :id")->execute([':id' => $id]);
                $msg = 'Operator berhasil dihapus.';
            } else {
                echo json_encode(['ok' => false, 'message' => 'Aksi tidak dikenali.']);
                exit;
            }

            $categories = $pdo->query("SELECT id, cat_key, label_name, icon_path FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $operators  = $pdo->query("SELECT id, cat_key, operator_code, display_name, icon_path FROM halimpay_operator_icons ORDER BY cat_key ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'ok'         => true,
                'message'    => $msg,
                'categories' => $categories,
                'operators'  => $operators,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'message' => 'Error database: ' . $e->getMessage()]);
            exit;
        }
    }

    $categories = $pdo->query("SELECT id, cat_key, label_name, icon_path FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $operators  = $pdo->query("SELECT id, cat_key, operator_code, display_name, icon_path FROM halimpay_operator_icons ORDER BY cat_key ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Pengaturan Produk &amp; Ikon — HalimPay</title>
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
    @keyframes popIn {
      from { opacity: 0; transform: scale(0.95) translateY(8px); }
      to   { opacity: 1; transform: scale(1) translateY(0); }
    }
    .pop-in { animation: popIn 0.16s ease-out forwards; }
  </style>
</head>
<body class="min-h-screen pb-10">
  <!-- Header -->
  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200/80">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 h-14 sm:h-16 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <a href="produk.php" class="w-9 h-9 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 flex items-center justify-center shrink-0 transition" title="Kembali ke Produk">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M15 19l-7-7 7-7"/></svg>
        </a>
        <div class="min-w-0">
          <h1 class="text-sm sm:text-base font-extrabold text-slate-900 truncate">Pengaturan Produk &amp; Ikon</h1>
          <p class="text-[11px] text-slate-500 hidden sm:block">Kelola kategori layanan dan ikon penyedia secara terstruktur.</p>
        </div>
      </div>

      <a href="index.php" class="flex items-center gap-2 shrink-0">
        <span class="font-extrabold text-sm tracking-tight hidden sm:inline">
          <span class="text-emerald-800">Halim</span><span class="text-amber-500">Pay</span>
        </span>
        <img src="<?= htmlspecialchars($logoFile, ENT_QUOTES, 'UTF-8') ?>" alt="HalimPay" class="h-8 w-auto object-contain rounded-lg" onerror="this.style.display='none'" />
      </a>
    </div>
  </header>

  <main class="max-w-5xl mx-auto px-4 sm:px-6 py-5 space-y-4">
    <!-- Toast / Alert -->
    <div id="alertBox" class="hidden rounded-2xl px-4 py-3 text-xs font-bold border shadow-sm"></div>

    <!-- Bar Tab Navigasi Utama -->
    <div class="bg-white rounded-2xl border border-slate-200/90 p-2 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-2">
      <div class="flex gap-1.5 w-full sm:w-auto">
        <button type="button" id="tabBtnCategories" onclick="switchTab('categories')"
          class="flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-emerald-700 text-white shadow-sm">
          <span>Kategori</span>
          <span id="badgeCatCount" class="px-1.5 py-0.5 rounded-md text-[10px] bg-white/20">0</span>
        </button>
        <button type="button" id="tabBtnOperators" onclick="switchTab('operators')"
          class="flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200">
          <span>Operator</span>
          <span id="badgeOpCount" class="px-1.5 py-0.5 rounded-md text-[10px] bg-slate-200/80 text-slate-700">0</span>
        </button>
      </div>

      <div class="flex items-center gap-2 w-full sm:w-auto">
        <input type="text" id="globalSearch" oninput="renderAll()" placeholder="Cari nama / kode..."
          class="flex-1 sm:w-56 bg-slate-50 border border-slate-200 rounded-xl px-3 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-500" />
        <button type="button" id="btnAddPrimary" onclick="handlePrimaryAdd()"
          class="px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold shrink-0 transition shadow-sm">
          + Kategori
        </button>
      </div>
    </div>

    <!-- PANEL 1: KATEGORI -->
    <section id="panelCategories" class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-sm space-y-4">
      <div class="flex items-center justify-between gap-2 border-b border-slate-100 pb-3">
        <div>
          <h2 class="text-sm font-extrabold text-slate-900">Daftar Kategori Layanan</h2>
          <p class="text-[11px] text-slate-500">Klik <strong>Operator</strong> di kartu untuk langsung melihat grup operatornya.</p>
        </div>
      </div>
      <div id="catListWrap" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3"></div>
    </section>

    <!-- PANEL 2: OPERATOR (DIKELOMPOKKAN PER KATEGORI) -->
    <section id="panelOperators" class="hidden space-y-4">
      <!-- Filter Pill per Kategori -->
      <div class="bg-white rounded-2xl border border-slate-200/90 p-3 shadow-sm">
        <div class="flex items-center gap-2 overflow-x-auto pb-0.5" id="opFilterPills"></div>
      </div>

      <!-- Kontainer Grup Operator -->
      <div id="opGroupsWrap" class="space-y-4"></div>
    </section>
  </main>

  <!-- MODAL: TAMBAH / EDIT KATEGORI -->
  <div id="catModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-2xl pop-in">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
        <h3 id="catModalTitle" class="text-sm font-extrabold text-slate-900">Tambah Kategori</h3>
        <button type="button" onclick="closeModal('catModal')" class="w-8 h-8 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-xs">✕</button>
      </div>
      <form id="catForm" enctype="multipart/form-data" class="space-y-3 text-xs">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
        <input type="hidden" name="ajax" value="1" />
        <input type="hidden" name="action" value="save_category" />
        <input type="hidden" name="id" id="catId" value="0" />

        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Key Kategori (tanpa spasi)</label>
          <input type="text" name="cat_key" id="catKey" placeholder="misal: pulsa" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Nama Tampilan</label>
          <input type="text" name="label_name" id="catLabel" placeholder="misal: Pulsa" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Emoji / Path Ikon</label>
          <input type="text" name="icon_text" id="catIconText" placeholder="📱 atau uploads/icons/..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Upload Gambar (Opsional)</label>
          <input type="file" name="icon_file" id="catIconFile" accept="image/*" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-[11px]" />
        </div>

        <div class="pt-2 flex gap-2">
          <button type="button" onclick="closeModal('catModal')" class="flex-1 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold hover:bg-slate-50">Batal</button>
          <button type="submit" class="flex-1 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition">Simpan</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: TAMBAH / EDIT OPERATOR -->
  <div id="opModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-md rounded-2xl p-5 shadow-2xl pop-in">
      <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
        <h3 id="opModalTitle" class="text-sm font-extrabold text-slate-900">Tambah Operator</h3>
        <button type="button" onclick="closeModal('opModal')" class="w-8 h-8 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold text-xs">✕</button>
      </div>
      <form id="opForm" enctype="multipart/form-data" class="space-y-3 text-xs">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
        <input type="hidden" name="ajax" value="1" />
        <input type="hidden" name="action" value="save_operator" />
        <input type="hidden" name="id" id="opId" value="0" />

        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Pilih Kategori</label>
          <select name="cat_key" id="opCatKey" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold"></select>
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Nama Tampilan</label>
          <input type="text" name="display_name" id="opName" placeholder="misal: Telkomsel" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Kode Operator (Opsional)</label>
          <input type="text" name="operator_code" id="opCode" placeholder="Otomatis jika dikosongkan" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Emoji / Path Ikon</label>
          <input type="text" name="icon_text" id="opIconText" placeholder="🔴 atau uploads/icons/..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2" />
        </div>
        <div>
          <label class="block text-[10px] font-bold uppercase text-slate-500 mb-1">Upload Gambar (Opsional)</label>
          <input type="file" name="icon_file" id="opIconFile" accept="image/*" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-[11px]" />
        </div>

        <div class="pt-2 flex gap-2">
          <button type="button" onclick="closeModal('opModal')" class="flex-1 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold hover:bg-slate-50">Batal</button>
          <button type="submit" class="flex-1 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold transition">Simpan</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: KONFIRMASI HAPUS -->
  <div id="deleteModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-4">
    <div class="bg-white border border-slate-200 w-full max-w-sm rounded-2xl p-5 shadow-2xl pop-in text-center">
      <div class="mx-auto w-12 h-12 rounded-full bg-rose-100 text-rose-600 flex items-center justify-center mb-3 text-xl">🗑️</div>
      <h3 class="text-sm font-extrabold text-slate-900">Hapus Item?</h3>
      <p id="deleteLabel" class="text-xs text-slate-600 mt-1.5">-</p>
      <div class="mt-5 flex gap-2.5">
        <button type="button" onclick="closeModal('deleteModal')" class="flex-1 py-2.5 rounded-xl border border-slate-300 text-slate-700 text-xs font-bold hover:bg-slate-50">Batal</button>
        <button type="button" id="btnConfirmDel" onclick="executeDelete()" class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold">Ya, Hapus</button>
      </div>
    </div>
  </div>

  <script>
    const CSRF = <?= json_encode($csrfToken) ?>;
    let CATEGORIES = <?= json_encode($categories, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    let OPERATORS  = <?= json_encode($operators, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    let activeTab = 'categories';
    let selectedOpCat = 'ALL';
    let pendingDel = { type: '', id: 0 };

    function esc(s) {
      return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function renderIconHtml(val) {
      const v = String(val || '').trim();
      if (v.includes('/') || /\.(png|jpe?g|webp|svg|gif)(\?.*)?$/i.test(v)) {
        return `<img src="${esc(v)}" class="w-9 h-9 object-contain rounded-xl bg-white border border-slate-200 p-0.5 shrink-0" onerror="this.outerHTML='<div class=&quot;w-9 h-9 rounded-xl bg-white border border-slate-200 flex items-center justify-center text-base shrink-0&quot;>📦</div>'" />`;
      }
      return `<div class="w-9 h-9 rounded-xl bg-white border border-slate-200 flex items-center justify-center text-lg shrink-0">${esc(v || '📦')}</div>`;
    }

    function showAlert(type, msg) {
      const el = document.getElementById('alertBox');
      el.className = 'rounded-2xl px-4 py-3 text-xs font-bold border shadow-sm ' + (type === 'error'
        ? 'bg-rose-50 border-rose-300 text-rose-900'
        : 'bg-emerald-50 border-emerald-300 text-emerald-900');
      el.textContent = msg;
      el.classList.remove('hidden');
      setTimeout(() => el.classList.add('hidden'), 4500);
    }

    function openModal(id) {
      const m = document.getElementById(id);
      m.classList.remove('hidden');
      m.classList.add('flex');
    }
    function closeModal(id) {
      const m = document.getElementById(id);
      m.classList.add('hidden');
      m.classList.remove('flex');
      if (id === 'deleteModal') pendingDel = { type: '', id: 0 };
    }

    function switchTab(tab, opCatFilter = null) {
      activeTab = tab;
      if (opCatFilter !== null) selectedOpCat = opCatFilter;

      const btnCat = document.getElementById('tabBtnCategories');
      const btnOp  = document.getElementById('tabBtnOperators');
      const pCat   = document.getElementById('panelCategories');
      const pOp    = document.getElementById('panelOperators');
      const btnAdd = document.getElementById('btnAddPrimary');

      if (tab === 'categories') {
        btnCat.className = 'flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-emerald-700 text-white shadow-sm';
        btnOp.className  = 'flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200';
        pCat.classList.remove('hidden');
        pOp.classList.add('hidden');
        btnAdd.textContent = '+ Kategori';
        btnAdd.className = 'px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold shrink-0 transition shadow-sm';
      } else {
        btnOp.className  = 'flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-indigo-600 text-white shadow-sm';
        btnCat.className = 'flex-1 sm:flex-none px-4 py-2 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200';
        pOp.classList.remove('hidden');
        pCat.classList.add('hidden');
        btnAdd.textContent = '+ Operator';
        btnAdd.className = 'px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold shrink-0 transition shadow-sm';
      }
      renderAll();
    }

    function handlePrimaryAdd() {
      if (activeTab === 'categories') openNewCatModal();
      else openNewOpModal(selectedOpCat !== 'ALL' ? selectedOpCat : '');
    }

    function getCategoryLabel(catKey) {
      const found = CATEGORIES.find(c => String(c.cat_key) === String(catKey));
      return found ? found.label_name : String(catKey).toUpperCase();
    }

    function syncOpCategorySelect(currentVal = '') {
      const sel = document.getElementById('opCatKey');
      const keys = new Set(CATEGORIES.map(c => c.cat_key));
      if (currentVal) keys.add(currentVal);
      if (keys.size === 0) keys.add('pulsa');

      sel.innerHTML = Array.from(keys).map(k => {
        const label = getCategoryLabel(k);
        return `<option value="${esc(k)}">${esc(label)} (${esc(k)})</option>`;
      }).join('');

      if (currentVal) sel.value = currentVal;
    }

    function renderAll() {
      const q = document.getElementById('globalSearch').value.trim().toLowerCase();
      document.getElementById('badgeCatCount').textContent = CATEGORIES.length;
      document.getElementById('badgeOpCount').textContent = OPERATORS.length;

      // Hitung jumlah operator per kategori
      const opCounts = {};
      OPERATORS.forEach(o => {
        opCounts[o.cat_key] = (opCounts[o.cat_key] || 0) + 1;
      });

      // 1. Render Kategori
      const filteredCats = CATEGORIES.filter(c =>
        !q || c.label_name.toLowerCase().includes(q) || c.cat_key.toLowerCase().includes(q)
      );
      const cw = document.getElementById('catListWrap');
      cw.innerHTML = filteredCats.length ? filteredCats.map(c => {
        const cnt = opCounts[c.cat_key] || 0;
        return `
          <div class="rounded-xl border border-slate-200 bg-slate-50/70 hover:bg-white hover:border-emerald-300 transition p-3 flex flex-col justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
              ${renderIconHtml(c.icon_path)}
              <div class="min-w-0">
                <p class="text-xs font-extrabold text-slate-800 truncate">${esc(c.label_name)}</p>
                <p class="text-[10px] text-slate-500 uppercase truncate">key: ${esc(c.cat_key)}</p>
              </div>
            </div>
            <div class="flex items-center justify-between gap-2 pt-2 border-t border-slate-200/70">
              <button type="button" onclick="switchTab('operators', '${esc(c.cat_key)}')" class="text-[10px] font-bold text-indigo-600 hover:underline">
                ${cnt} Operator →
              </button>
              <div class="flex gap-1.5 shrink-0">
                <button type="button" onclick="editCat(${c.id})" class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold hover:bg-amber-100">Ubah</button>
                <button type="button" onclick="askDelete('category', ${c.id}, '${esc(c.label_name)}')" class="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-bold hover:bg-rose-100">Hapus</button>
              </div>
            </div>
          </div>
        `;
      }).join('') : '<p class="text-xs text-slate-400 col-span-full py-6 text-center">Kategori tidak ditemukan.</p>';

      // 2. Render Filter Pills Operator
      const allKeys = Array.from(new Set([
        ...CATEGORIES.map(c => c.cat_key),
        ...OPERATORS.map(o => o.cat_key)
      ]));
      if (selectedOpCat !== 'ALL' && !allKeys.includes(selectedOpCat)) {
        selectedOpCat = 'ALL';
      }

      const pillsWrap = document.getElementById('opFilterPills');
      pillsWrap.innerHTML = [
        `<button type="button" onclick="selectedOpCat='ALL';renderAll();" class="px-3 py-1.5 rounded-xl text-[11px] font-bold whitespace-nowrap transition ${selectedOpCat === 'ALL' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}">Semua (${OPERATORS.length})</button>`,
        ...allKeys.map(k => {
          const isAct = selectedOpCat === k;
          const cnt = opCounts[k] || 0;
          return `<button type="button" onclick="selectedOpCat='${esc(k)}';renderAll();" class="px-3 py-1.5 rounded-xl text-[11px] font-bold whitespace-nowrap transition ${isAct ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}">${esc(getCategoryLabel(k))} (${cnt})</button>`;
        })
      ].join('');

      // 3. Render Grup Operator
      const filteredOps = OPERATORS.filter(o => {
        const matchCat = selectedOpCat === 'ALL' || o.cat_key === selectedOpCat;
        const matchQ = !q || o.display_name.toLowerCase().includes(q) || o.operator_code.toLowerCase().includes(q) || o.cat_key.toLowerCase().includes(q);
        return matchCat && matchQ;
      });

      const grouped = {};
      filteredOps.forEach(o => {
        if (!grouped[o.cat_key]) grouped[o.cat_key] = [];
        grouped[o.cat_key].push(o);
      });

      const groupKeys = Object.keys(grouped);
      const ow = document.getElementById('opGroupsWrap');
      if (!groupKeys.length) {
        ow.innerHTML = `
          <div class="bg-white rounded-2xl border border-slate-200/90 p-8 text-center shadow-sm">
            <p class="text-xs text-slate-400">Belum ada operator pada filter ini.</p>
          </div>
        `;
      } else {
        ow.innerHTML = groupKeys.map(k => `
          <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-sm space-y-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
              <div class="flex items-center gap-2 min-w-0">
                <h3 class="text-xs sm:text-sm font-extrabold text-slate-900 truncate">${esc(getCategoryLabel(k))}</h3>
                <span class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[10px] font-bold">${grouped[k].length} item</span>
              </div>
              <button type="button" onclick="openNewOpModal('${esc(k)}')" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-indigo-50 hover:text-indigo-700 text-slate-600 text-[10px] font-bold transition shrink-0">
                + Tambah di ${esc(k)}
              </button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
              ${grouped[k].map(o => `
                <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 flex items-center justify-between gap-2">
                  <div class="flex items-center gap-2.5 min-w-0">
                    ${renderIconHtml(o.icon_path)}
                    <div class="min-w-0">
                      <p class="text-xs font-extrabold text-slate-800 truncate">${esc(o.display_name)}</p>
                      <p class="text-[10px] text-slate-500 uppercase truncate">${esc(o.operator_code)}</p>
                    </div>
                  </div>
                  <div class="flex gap-1 shrink-0">
                    <button type="button" onclick="editOp(${o.id})" class="px-2 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold hover:bg-amber-100">Ubah</button>
                    <button type="button" onclick="askDelete('operator', ${o.id}, '${esc(o.display_name)}')" class="px-2 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-bold hover:bg-rose-100">Hapus</button>
                  </div>
                </div>
              `).join('')}
            </div>
          </div>
        `).join('');
      }
    }

    // Category Modal
    function openNewCatModal() {
      document.getElementById('catForm').reset();
      document.getElementById('catId').value = '0';
      document.getElementById('catModalTitle').textContent = 'Tambah Kategori Baru';
      openModal('catModal');
    }
    function editCat(id) {
      const c = CATEGORIES.find(x => Number(x.id) === Number(id));
      if (!c) return;
      document.getElementById('catId').value = c.id;
      document.getElementById('catKey').value = c.cat_key;
      document.getElementById('catLabel').value = c.label_name;
      document.getElementById('catIconText').value = c.icon_path;
      document.getElementById('catIconFile').value = '';
      document.getElementById('catModalTitle').textContent = 'Ubah Kategori';
      openModal('catModal');
    }

    // Operator Modal
    function openNewOpModal(presetCatKey = '') {
      document.getElementById('opForm').reset();
      document.getElementById('opId').value = '0';
      syncOpCategorySelect(presetCatKey || (CATEGORIES[0]?.cat_key || 'pulsa'));
      document.getElementById('opModalTitle').textContent = 'Tambah Operator Baru';
      openModal('opModal');
    }
    function editOp(id) {
      const o = OPERATORS.find(x => Number(x.id) === Number(id));
      if (!o) return;
      document.getElementById('opId').value = o.id;
      syncOpCategorySelect(o.cat_key);
      document.getElementById('opCode').value = o.operator_code;
      document.getElementById('opName').value = o.display_name;
      document.getElementById('opIconText').value = o.icon_path;
      document.getElementById('opIconFile').value = '';
      document.getElementById('opModalTitle').textContent = 'Ubah Operator';
      openModal('opModal');
    }

    // Delete Modal
    function askDelete(type, id, name) {
      pendingDel = { type, id };
      document.getElementById('deleteLabel').textContent = `Anda yakin ingin menghapus "${name}"?`;
      openModal('deleteModal');
    }

    async function executeDelete() {
      if (!pendingDel.id) return;
      const fd = new FormData();
      fd.append('csrf_token', CSRF);
      fd.append('ajax', '1');
      fd.append('action', pendingDel.type === 'category' ? 'delete_category' : 'delete_operator');
      fd.append('id', String(pendingDel.id));

      const res = await fetch('pengaturanproduk.php', { method: 'POST', body: fd });
      const d = await res.json();
      closeModal('deleteModal');
      if (!d.ok) {
        showAlert('error', d.message || 'Gagal menghapus.');
        return;
      }
      CATEGORIES = d.categories || [];
      OPERATORS  = d.operators || [];
      renderAll();
      showAlert('success', d.message || 'Berhasil dihapus.');
    }

    document.getElementById('catForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const res = await fetch('pengaturanproduk.php', { method: 'POST', body: fd });
      const d = await res.json();
      if (!d.ok) return showAlert('error', d.message || 'Gagal menyimpan kategori.');
      CATEGORIES = d.categories || [];
      OPERATORS  = d.operators || [];
      closeModal('catModal');
      renderAll();
      showAlert('success', d.message || 'Kategori disimpan.');
    });

    document.getElementById('opForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const res = await fetch('pengaturanproduk.php', { method: 'POST', body: fd });
      const d = await res.json();
      if (!d.ok) return showAlert('error', d.message || 'Gagal menyimpan operator.');
      CATEGORIES = d.categories || [];
      OPERATORS  = d.operators || [];
      closeModal('opModal');
      renderAll();
      showAlert('success', d.message || 'Operator disimpan.');
    });

    renderAll();
  </script>
</body>
</html>
