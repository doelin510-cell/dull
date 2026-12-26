<?php
// heroiklan.php - CRUD 4 Box Iklan Bergantian HalimPay (Kompatibel PHP 7.x, Asia/Jakarta)
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/api.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$sessUid  = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;
$sessRole = strtolower(trim(isset($_SESSION['halimpay_user_role']) ? (string)$_SESSION['halimpay_user_role'] : ''));

$hasPdo = (!empty($dbReady) && ($pdo instanceof PDO));
$isAdmin = false;

if ($hasPdo && $sessUid > 0) {
    try {
        $stmt = $pdo->prepare("SELECT id, name, role FROM halimpay_users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $sessUid]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($u) && strtolower(trim((string)$u['role'])) === 'admin') {
            $isAdmin = true;
        }
    } catch (Throwable $e) {
        $isAdmin = ($sessRole === 'admin');
    }
} elseif ($sessRole === 'admin' && $sessUid > 0) {
    $isAdmin = true;
}

if (!$isAdmin) {
    header('Location: login-daftar.php');
    exit;
}

if (empty($_SESSION['hp_csrf_iklan'])) {
    $_SESSION['hp_csrf_iklan'] = bin2hex(random_bytes(16));
}
$csrfToken = $_SESSION['hp_csrf_iklan'];

function hpIklanEnsureTable(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_ads (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            box_slot TINYINT UNSIGNED NOT NULL DEFAULT 0,
            tag VARCHAR(24) NOT NULL DEFAULT 'PROMO',
            title VARCHAR(120) NOT NULL,
            image_path VARCHAR(255) NOT NULL DEFAULT '',
            target_url VARCHAR(255) NOT NULL DEFAULT '?cat=pulsa',
            gradient VARCHAR(80) NOT NULL DEFAULT 'from-emerald-800 to-teal-950',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_slot_active (box_slot, is_active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function hpIklanJsonOut(array $payload, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function hpHandleAdUpload(array $fileArr)
{
    if (empty($fileArr['name']) || (int)($fileArr['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [true, ''];
    }
    if ((int)$fileArr['error'] !== UPLOAD_ERR_OK) {
        return [false, 'Upload gambar gagal.'];
    }
    if ((int)$fileArr['size'] > 2 * 1024 * 1024) {
        return [false, 'Ukuran gambar maksimal 2MB.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($fileArr['tmp_name']);
    $map   = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];
    if (!isset($map[$mime])) {
        return [false, 'Format gambar harus JPG, PNG, WEBP, atau GIF.'];
    }
    $dir = __DIR__ . '/uploads/iklan';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return [false, 'Folder uploads/iklan tidak bisa dibuat.'];
    }
    $name = 'iklan_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $map[$mime];
    $dest = $dir . '/' . $name;
    if (!@move_uploaded_file($fileArr['tmp_name'], $dest)) {
        return [false, 'Gagal memindahkan file gambar.'];
    }
    return [true, 'uploads/iklan/' . $name];
}

$dbError = '';
try {
    hpIklanEnsureTable($pdo);
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    $token = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
    if (!hash_equals($csrfToken, $token)) {
        hpIklanJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid.'], 403);
    }
    if ($dbError !== '') {
        hpIklanJsonOut(['ok' => false, 'message' => 'Database error: ' . $dbError], 500);
    }

    $action = trim((string)$_POST['ajax_action']);

    try {
        if ($action === 'list') {
            $rows = $pdo->query("SELECT id, box_slot, tag, title, image_path, target_url, gradient, is_active, sort_order, updated_at FROM halimpay_ads ORDER BY box_slot ASC, sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
            hpIklanJsonOut(['ok' => true, 'items' => $rows]);
        }

        if ($action === 'save') {
            $id        = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            $boxSlot   = max(0, min(3, (int)($_POST['box_slot'] ?? 0)));
            $tag       = strtoupper(substr(trim((string)($_POST['tag'] ?? 'PROMO')), 0, 24));
            $title     = substr(trim((string)($_POST['title'] ?? '')), 0, 120);
            $imagePath = trim((string)($_POST['image_path'] ?? ''));
            $targetUrl = trim((string)($_POST['target_url'] ?? '?cat=pulsa'));
            $gradient  = trim((string)($_POST['gradient'] ?? 'from-emerald-800 to-teal-950'));
            $isActive  = (isset($_POST['is_active']) && (string)$_POST['is_active'] === '1') ? 1 : 0;
            $sortOrder = (int)($_POST['sort_order'] ?? 0);

            if ($title === '') {
                hpIklanJsonOut(['ok' => false, 'message' => 'Judul iklan wajib diisi.'], 422);
            }
            if ($tag === '') $tag = 'PROMO';
            if ($targetUrl === '') $targetUrl = '?cat=pulsa';

            if (!empty($_FILES['image_file'])) {
                [$okUp, $upMsg] = hpHandleAdUpload($_FILES['image_file']);
                if (!$okUp) {
                    hpIklanJsonOut(['ok' => false, 'message' => $upMsg], 422);
                }
                if ($upMsg !== '') {
                    $imagePath = $upMsg;
                }
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE halimpay_ads SET box_slot = :slot, tag = :tag, title = :title, image_path = :img, target_url = :url, gradient = :grad, is_active = :active, sort_order = :sort WHERE id = :id");
                $stmt->execute([
                    ':slot'   => $boxSlot,
                    ':tag'    => $tag,
                    ':title'  => $title,
                    ':img'    => $imagePath,
                    ':url'    => $targetUrl,
                    ':grad'   => $gradient,
                    ':active' => $isActive,
                    ':sort'   => $sortOrder,
                    ':id'     => $id,
                ]);
                hpIklanJsonOut(['ok' => true, 'message' => 'Iklan berhasil diperbarui.', 'id' => $id]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO halimpay_ads (box_slot, tag, title, image_path, target_url, gradient, is_active, sort_order) VALUES (:slot, :tag, :title, :img, :url, :grad, :active, :sort)");
                $stmt->execute([
                    ':slot'   => $boxSlot,
                    ':tag'    => $tag,
                    ':title'  => $title,
                    ':img'    => $imagePath,
                    ':url'    => $targetUrl,
                    ':grad'   => $gradient,
                    ':active' => $isActive,
                    ':sort'   => $sortOrder,
                ]);
                hpIklanJsonOut(['ok' => true, 'message' => 'Iklan baru berhasil ditambahkan.', 'id' => (int)$pdo->lastInsertId()]);
            }
        }

        if ($action === 'toggle') {
            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id <= 0) hpIklanJsonOut(['ok' => false, 'message' => 'ID tidak valid.'], 422);
            $pdo->prepare("UPDATE halimpay_ads SET is_active = IF(is_active = 1, 0, 1) WHERE id = :id")->execute([':id' => $id]);
            hpIklanJsonOut(['ok' => true, 'message' => 'Status iklan diperbarui.']);
        }

        if ($action === 'delete') {
            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id <= 0) hpIklanJsonOut(['ok' => false, 'message' => 'ID tidak valid.'], 422);
            $stmt = $pdo->prepare("DELETE FROM halimpay_ads WHERE id = :id");
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) hpIklanJsonOut(['ok' => false, 'message' => 'Data iklan tidak ditemukan.'], 404);
            hpIklanJsonOut(['ok' => true, 'message' => 'Iklan berhasil dihapus.']);
        }

        hpIklanJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    } catch (Throwable $e) {
        hpIklanJsonOut(['ok' => false, 'message' => 'Gagal memproses: ' . $e->getMessage()], 500);
    }
}

$adRows = [];
if ($dbError === '') {
    $adRows = $pdo->query("SELECT id, box_slot, tag, title, image_path, target_url, gradient, is_active, sort_order, updated_at FROM halimpay_ads ORDER BY box_slot ASC, sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>HeroIklan — Kelola 4 Box Iklan HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --hp-mono: 'JetBrains Mono', 'Courier New', ui-monospace, monospace; }
    html, body, button, input, select, textarea { font-family: var(--hp-mono) !important; }
    body { background: #f1f5f9; color: #0f172a; }
    @keyframes popIn { from { opacity: 0; transform: scale(0.95) translateY(6px); } to { opacity: 1; transform: scale(1) translateY(0); } }
    .pop-in { animation: popIn 0.18s ease-out forwards; }
  </style>
</head>
<body class="min-h-screen pb-12">
  <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200">
    <div class="max-w-6xl mx-auto px-4 h-16 flex items-center justify-between gap-3">
      <div class="flex items-center gap-2.5 min-w-0">
        <a href="paneladmin.php" class="text-xs font-bold px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800">&larr; Panel</a>
        <h1 class="text-sm sm:text-base font-extrabold truncate"><span class="text-emerald-800">Hero</span><span class="text-amber-500">Iklan</span></h1>
      </div>
      <div class="flex items-center gap-2">
        <a href="heroBerita.php" class="text-xs font-bold px-3 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-900 border border-emerald-300">HeroBerita</a>
        <a href="index.php" class="text-xs font-bold px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white">Beranda</a>
      </div>
    </div>
  </header>

  <main class="max-w-6xl mx-auto px-4 pt-6 space-y-5">
    <?php if ($dbError !== ''): ?>
      <div class="rounded-2xl bg-rose-50 border border-rose-300 text-rose-900 px-4 py-3 text-xs font-bold"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <!-- Form Tambah / Edit -->
      <section class="lg:col-span-4 bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
        <div class="flex items-center justify-between pb-3 mb-3 border-b border-slate-100">
          <h2 id="formTitle" class="text-xs font-extrabold uppercase tracking-wider text-slate-900">Tambah Iklan</h2>
          <button type="button" onclick="resetForm()" class="text-[11px] font-bold text-emerald-700 hover:underline">Reset</button>
        </div>
        <form id="adForm" onsubmit="submitAdForm(event)" enctype="multipart/form-data" class="space-y-3 text-xs">
          <input type="hidden" id="adId" name="id" value="0" />
          <div class="grid grid-cols-2 gap-2.5">
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Box Slot</label>
              <select id="adSlot" name="box_slot" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600">
                <option value="0">Box 1 (Slot 0)</option>
                <option value="1">Box 2 (Slot 1)</option>
                <option value="2">Box 3 (Slot 2)</option>
                <option value="3">Box 4 (Slot 3)</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Urutan</label>
              <input type="number" id="adSort" name="sort_order" value="0" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600" />
            </div>
          </div>
          <div class="grid grid-cols-2 gap-2.5">
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Tag</label>
              <input type="text" id="adTag" name="tag" value="24 JAM" maxlength="24" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600" />
            </div>
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Tema Warna</label>
              <select id="adGradient" name="gradient" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-2.5 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600">
                <option value="from-emerald-800 to-teal-950">Emerald</option>
                <option value="from-amber-600 to-orange-900">Amber</option>
                <option value="from-cyan-700 to-blue-950">Cyan/Blue</option>
                <option value="from-rose-700 to-slate-950">Rose/Dark</option>
              </select>
            </div>
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Judul Iklan</label>
            <input type="text" id="adTitle" name="title" required maxlength="120" placeholder="Contoh: Top-Up Tanpa Henti" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-semibold focus:bg-white focus:outline-none focus:border-emerald-600" />
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Path / URL Gambar</label>
            <input type="text" id="adImagePath" name="image_path" placeholder="promo-1.jpg atau uploads/iklan/..." class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:border-emerald-600" />
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Upload Gambar (Max 2MB)</label>
            <input type="file" id="adImageFile" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif" class="w-full text-[11px] text-slate-600 file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-slate-900 file:text-white file:font-bold" />
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Link Tujuan</label>
            <input type="text" id="adTargetUrl" name="target_url" value="?cat=pulsa" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:border-emerald-600" />
          </div>
          <label class="flex items-center gap-2 pt-1 cursor-pointer select-none">
            <input type="checkbox" id="adActive" name="is_active" value="1" checked class="w-4 h-4 rounded accent-emerald-700" />
            <span class="font-bold text-slate-700">Aktifkan Rotasi Iklan</span>
          </label>
          <button type="submit" id="saveAdBtn" class="w-full py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-extrabold text-xs transition">
            Simpan Iklan
          </button>
        </form>
      </section>

      <!-- Tabel Daftar Iklan -->
      <section class="lg:col-span-8 bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-4 py-3.5 border-b border-slate-100 flex items-center justify-between gap-2">
          <div>
            <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-900">Daftar Iklan (4 Box)</h2>
            <p class="text-[11px] text-slate-500">Setiap slot bisa punya beberapa gambar yang bergantian</p>
          </div>
          <span id="adCountBadge" class="text-[11px] font-bold px-2.5 py-1 rounded-full bg-slate-100 text-slate-700"><?= count($adRows) ?> Data</span>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                <th class="py-2.5 px-3">Slot</th>
                <th class="py-2.5 px-3">Preview</th>
                <th class="py-2.5 px-3">Detail</th>
                <th class="py-2.5 px-3">Status</th>
                <th class="py-2.5 px-3 text-right">Aksi</th>
              </tr>
            </thead>
            <tbody id="adTableBody" class="divide-y divide-slate-100"></tbody>
          </table>
        </div>
      </section>
    </div>
  </main>

  <!-- Modal Konfirmasi Hapus Kustom -->
  <div id="deleteModal" class="fixed inset-0 z-50 bg-slate-950/65 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="pop-in bg-white border border-slate-200 w-full max-w-sm rounded-2xl p-5 shadow-2xl text-center space-y-4">
      <div class="w-12 h-12 rounded-2xl bg-rose-100 text-rose-700 font-extrabold text-xl flex items-center justify-center mx-auto">!</div>
      <div>
        <h3 class="text-sm font-extrabold text-slate-900">Hapus Iklan Ini?</h3>
        <p id="deleteTargetLabel" class="text-xs text-slate-600 mt-1 break-words">-</p>
      </div>
      <div class="flex gap-2.5">
        <button type="button" onclick="closeDeleteModal()" class="w-1/2 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold text-xs hover:bg-slate-50">Batal</button>
        <button type="button" id="confirmDeleteBtn" onclick="executeDeleteAd()" class="w-1/2 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-xs">Ya, Hapus</button>
      </div>
    </div>
  </div>

  <!-- Modal Notifikasi Kustom -->
  <div id="toastModal" class="fixed inset-0 z-50 bg-slate-950/55 backdrop-blur-xs hidden items-center justify-center p-4">
    <div class="pop-in bg-white border border-slate-200 w-full max-w-xs rounded-2xl p-5 shadow-2xl text-center space-y-3">
      <div id="toastIcon" class="w-11 h-11 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-lg flex items-center justify-center mx-auto">✓</div>
      <p id="toastMessage" class="text-xs font-bold text-slate-800">-</p>
      <button type="button" onclick="closeToastModal()" class="w-full py-2 rounded-xl bg-slate-900 text-white font-bold text-xs">Oke</button>
    </div>
  </div>

  <script>
    const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
    let adData = <?= json_encode($adRows, JSON_UNESCAPED_UNICODE) ?>;
    let pendingDeleteId = 0;

    function esc(s) {
      return String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));
    }

    function showToast(msg, ok = true) {
      const icon = document.getElementById('toastIcon');
      icon.className = ok
        ? 'w-11 h-11 rounded-full bg-emerald-100 text-emerald-700 font-extrabold text-lg flex items-center justify-center mx-auto'
        : 'w-11 h-11 rounded-full bg-rose-100 text-rose-700 font-extrabold text-lg flex items-center justify-center mx-auto';
      icon.textContent = ok ? '✓' : '✕';
      document.getElementById('toastMessage').textContent = msg;
      const m = document.getElementById('toastModal');
      m.classList.remove('hidden'); m.classList.add('flex');
    }

    function closeToastModal() {
      const m = document.getElementById('toastModal');
      m.classList.add('hidden'); m.classList.remove('flex');
    }

    function openDeleteModal(id, title) {
      pendingDeleteId = Number(id || 0);
      document.getElementById('deleteTargetLabel').textContent = title || ('ID #' + pendingDeleteId);
      const m = document.getElementById('deleteModal');
      m.classList.remove('hidden'); m.classList.add('flex');
    }

    function closeDeleteModal() {
      pendingDeleteId = 0;
      const m = document.getElementById('deleteModal');
      m.classList.add('hidden'); m.classList.remove('flex');
    }

    function resetForm() {
      document.getElementById('adId').value = '0';
      document.getElementById('adSlot').value = '0';
      document.getElementById('adSort').value = '0';
      document.getElementById('adTag').value = '24 JAM';
      document.getElementById('adGradient').value = 'from-emerald-800 to-teal-950';
      document.getElementById('adTitle').value = '';
      document.getElementById('adImagePath').value = '';
      document.getElementById('adImageFile').value = '';
      document.getElementById('adTargetUrl').value = '?cat=pulsa';
      document.getElementById('adActive').checked = true;
      document.getElementById('formTitle').textContent = 'Tambah Iklan';
      document.getElementById('saveAdBtn').textContent = 'Simpan Iklan';
    }

    function startEdit(id) {
      const item = adData.find(r => Number(r.id) === Number(id));
      if (!item) return;
      document.getElementById('adId').value = String(item.id);
      document.getElementById('adSlot').value = String(item.box_slot ?? 0);
      document.getElementById('adSort').value = String(item.sort_order ?? 0);
      document.getElementById('adTag').value = item.tag || 'PROMO';
      document.getElementById('adGradient').value = item.gradient || 'from-emerald-800 to-teal-950';
      document.getElementById('adTitle').value = item.title || '';
      document.getElementById('adImagePath').value = item.image_path || '';
      document.getElementById('adImageFile').value = '';
      document.getElementById('adTargetUrl').value = item.target_url || '?cat=pulsa';
      document.getElementById('adActive').checked = Number(item.is_active) === 1;
      document.getElementById('formTitle').textContent = 'Edit Iklan #' + item.id;
      document.getElementById('saveAdBtn').textContent = 'Update Iklan';
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function renderTable() {
      const tbody = document.getElementById('adTableBody');
      document.getElementById('adCountBadge').textContent = adData.length + ' Data';

      if (!adData.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="py-8 px-4 text-center text-slate-400">Belum ada iklan tersimpan.</td></tr>';
        return;
      }

      tbody.innerHTML = adData.map(r => {
        const active = Number(r.is_active) === 1;
        const img = r.image_path ? `<img src="${esc(r.image_path)}" alt="${esc(r.title)}" class="w-16 h-11 object-cover rounded-lg border border-slate-200 bg-slate-100" onerror="this.style.opacity='0.25'">` : `<div class="w-16 h-11 rounded-lg bg-slate-100 border border-slate-200 flex items-center justify-center text-[10px] text-slate-400">NO IMG</div>`;
        return `
          <tr class="hover:bg-slate-50/80 transition">
            <td class="py-3 px-3 font-bold text-slate-700 whitespace-nowrap">Box ${Number(r.box_slot) + 1} <span class="text-[10px] text-slate-400">#${esc(r.sort_order)}</span></td>
            <td class="py-3 px-3">${img}</td>
            <td class="py-3 px-3 max-w-xs">
              <div class="flex items-center gap-1.5">
                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-amber-100 text-amber-900">${esc(r.tag)}</span>
                <span class="font-extrabold text-slate-900 truncate">${esc(r.title)}</span>
              </div>
              <p class="text-[10px] text-slate-500 truncate mt-0.5">${esc(r.image_path || '-')} &rarr; ${esc(r.target_url || '-')}</p>
            </td>
            <td class="py-3 px-3">
              <button type="button" onclick="toggleAd(${Number(r.id)})" class="text-[10px] font-bold px-2.5 py-1 rounded-full border transition ${active ? 'bg-emerald-50 text-emerald-800 border-emerald-300' : 'bg-slate-100 text-slate-500 border-slate-300'}">
                ${active ? 'AKTIF' : 'NONAKTIF'}
              </button>
            </td>
            <td class="py-3 px-3 text-right whitespace-nowrap space-x-1.5">
              <button type="button" onclick="startEdit(${Number(r.id)})" class="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold text-[11px]">Edit</button>
              <button type="button" onclick="openDeleteModal(${Number(r.id)}, ${JSON.stringify(r.title || '')})" class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-[11px]">Hapus</button>
            </td>
          </tr>
        `;
      }).join('');
    }

    async function postFormData(fd) {
      fd.append('csrf_token', CSRF_TOKEN);
      const res = await fetch('heroiklan.php', { method: 'POST', body: fd });
      return res.json();
    }

    async function reloadList() {
      const fd = new FormData();
      fd.append('ajax_action', 'list');
      const data = await postFormData(fd);
      if (data.ok) {
        adData = Array.isArray(data.items) ? data.items : [];
        renderTable();
      }
    }

    async function submitAdForm(e) {
      e.preventDefault();
      const btn = document.getElementById('saveAdBtn');
      btn.disabled = true; btn.textContent = 'Menyimpan...';
      try {
        const fd = new FormData(document.getElementById('adForm'));
        fd.append('ajax_action', 'save');
        fd.set('is_active', document.getElementById('adActive').checked ? '1' : '0');
        const data = await postFormData(fd);
        if (!data.ok) { showToast(data.message || 'Gagal menyimpan.', false); return; }
        resetForm();
        await reloadList();
        showToast(data.message || 'Tersimpan.');
      } catch (err) {
        showToast('Kesalahan jaringan.', false);
      } finally {
        btn.disabled = false;
        btn.textContent = Number(document.getElementById('adId').value) > 0 ? 'Update Iklan' : 'Simpan Iklan';
      }
    }

    async function toggleAd(id) {
      const fd = new FormData();
      fd.append('ajax_action', 'toggle');
      fd.append('id', String(id));
      const data = await postFormData(fd);
      if (data.ok) { await reloadList(); showToast(data.message); }
      else showToast(data.message || 'Gagal mengubah status.', false);
    }

    async function executeDeleteAd() {
      if (!pendingDeleteId) return;
      const btn = document.getElementById('confirmDeleteBtn');
      btn.disabled = true; btn.textContent = 'Menghapus...';
      try {
        const fd = new FormData();
        fd.append('ajax_action', 'delete');
        fd.append('id', String(pendingDeleteId));
        const data = await postFormData(fd);
        closeDeleteModal();
        if (!data.ok) { showToast(data.message || 'Gagal menghapus.', false); return; }
        if (Number(document.getElementById('adId').value) === pendingDeleteId) resetForm();
        await reloadList();
        showToast(data.message || 'Terhapus.');
      } catch (err) {
        closeDeleteModal();
        showToast('Kesalahan jaringan.', false);
      } finally {
        btn.disabled = false; btn.textContent = 'Ya, Hapus';
      }
    }

    renderTable();
  </script>
</body>
</html>
