<?php
// heroBerita.php - CRUD Berita & Info HalimPay (Kompatibel PHP 7.x, Asia/Jakarta)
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

if (empty($_SESSION['hp_csrf_berita'])) {
    $_SESSION['hp_csrf_berita'] = bin2hex(random_bytes(16));
}
$csrfToken = $_SESSION['hp_csrf_berita'];

function hpBeritaEnsureTable(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_news (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            badge VARCHAR(24) NOT NULL DEFAULT 'INFO',
            title VARCHAR(160) NOT NULL,
            content TEXT NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_active_sort (is_active, sort_order, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function hpJsonOut(array $payload, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$dbError = '';
try {
    hpBeritaEnsureTable($pdo);
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

// AJAX CRUD Handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    $token = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
    if (!hash_equals($csrfToken, $token)) {
        hpJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.'], 403);
    }
    if ($dbError !== '') {
        hpJsonOut(['ok' => false, 'message' => 'Database error: ' . $dbError], 500);
    }

    $action = trim((string)$_POST['ajax_action']);

    try {
        if ($action === 'list') {
            $rows = $pdo->query("SELECT id, badge, title, content, is_active, sort_order, updated_at FROM halimpay_news ORDER BY sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
            hpJsonOut(['ok' => true, 'items' => $rows]);
        }

        if ($action === 'save') {
            $id        = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            $badge     = strtoupper(substr(trim((string)($_POST['badge'] ?? 'INFO')), 0, 24));
            $title     = substr(trim((string)($_POST['title'] ?? '')), 0, 160);
            $content   = trim((string)($_POST['content'] ?? ''));
            $isActive  = (isset($_POST['is_active']) && (string)$_POST['is_active'] === '1') ? 1 : 0;
            $sortOrder = (int)($_POST['sort_order'] ?? 0);

            if ($title === '' || $content === '') {
                hpJsonOut(['ok' => false, 'message' => 'Judul dan isi berita wajib diisi.'], 422);
            }
            if ($badge === '') {
                $badge = 'INFO';
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE halimpay_news SET badge = :badge, title = :title, content = :content, is_active = :active, sort_order = :sort WHERE id = :id");
                $stmt->execute([
                    ':badge'   => $badge,
                    ':title'   => $title,
                    ':content' => $content,
                    ':active'  => $isActive,
                    ':sort'    => $sortOrder,
                    ':id'      => $id,
                ]);
                hpJsonOut(['ok' => true, 'message' => 'Berita berhasil diperbarui.', 'id' => $id]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO halimpay_news (badge, title, content, is_active, sort_order) VALUES (:badge, :title, :content, :active, :sort)");
                $stmt->execute([
                    ':badge'   => $badge,
                    ':title'   => $title,
                    ':content' => $content,
                    ':active'  => $isActive,
                    ':sort'    => $sortOrder,
                ]);
                hpJsonOut(['ok' => true, 'message' => 'Berita baru berhasil ditambahkan.', 'id' => (int)$pdo->lastInsertId()]);
            }
        }

        if ($action === 'toggle') {
            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id <= 0) {
                hpJsonOut(['ok' => false, 'message' => 'ID berita tidak valid.'], 422);
            }
            $pdo->prepare("UPDATE halimpay_news SET is_active = IF(is_active = 1, 0, 1) WHERE id = :id")->execute([':id' => $id]);
            hpJsonOut(['ok' => true, 'message' => 'Status berita diperbarui.']);
        }

        if ($action === 'delete') {
            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id <= 0) {
                hpJsonOut(['ok' => false, 'message' => 'ID berita tidak valid.'], 422);
            }
            $stmt = $pdo->prepare("DELETE FROM halimpay_news WHERE id = :id");
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                hpJsonOut(['ok' => false, 'message' => 'Data berita sudah tidak ditemukan.'], 404);
            }
            hpJsonOut(['ok' => true, 'message' => 'Berita berhasil dihapus.']);
        }

        hpJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    } catch (Throwable $e) {
        hpJsonOut(['ok' => false, 'message' => 'Gagal memproses: ' . $e->getMessage()], 500);
    }
}

$newsRows = [];
if ($dbError === '') {
    $newsRows = $pdo->query("SELECT id, badge, title, content, is_active, sort_order, updated_at FROM halimpay_news ORDER BY sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>HeroBerita — Kelola Berita HalimPay</title>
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
        <h1 class="text-sm sm:text-base font-extrabold truncate"><span class="text-emerald-800">Hero</span><span class="text-amber-500">Berita</span></h1>
      </div>
      <div class="flex items-center gap-2">
        <a href="heroiklan.php" class="text-xs font-bold px-3 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300">HeroIklan</a>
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
          <h2 id="formTitle" class="text-xs font-extrabold uppercase tracking-wider text-slate-900">Tambah Berita</h2>
          <button type="button" onclick="resetForm()" class="text-[11px] font-bold text-emerald-700 hover:underline">Reset</button>
        </div>
        <form id="newsForm" onsubmit="submitNewsForm(event)" class="space-y-3 text-xs">
          <input type="hidden" id="newsId" name="id" value="0" />
          <div class="grid grid-cols-2 gap-2.5">
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Badge</label>
              <input type="text" id="newsBadge" name="badge" value="24 JAM" maxlength="24" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600" />
            </div>
            <div>
              <label class="block text-[11px] font-bold text-slate-600 mb-1">Urutan</label>
              <input type="number" id="newsSort" name="sort_order" value="0" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-bold focus:bg-white focus:outline-none focus:border-emerald-600" />
            </div>
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Judul Berita</label>
            <input type="text" id="newsTitle" name="title" required maxlength="160" placeholder="Contoh: Token PLN 24 Jam Lancar" class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 font-semibold focus:bg-white focus:outline-none focus:border-emerald-600" />
          </div>
          <div>
            <label class="block text-[11px] font-bold text-slate-600 mb-1">Isi Ringkas</label>
            <textarea id="newsContent" name="content" rows="3" required placeholder="Tulis info promo, gangguan, atau panduan..." class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:border-emerald-600"></textarea>
          </div>
          <label class="flex items-center gap-2 pt-1 cursor-pointer select-none">
            <input type="checkbox" id="newsActive" name="is_active" value="1" checked class="w-4 h-4 rounded accent-emerald-700" />
            <span class="font-bold text-slate-700">Tampilkan di Beranda</span>
          </label>
          <button type="submit" id="saveNewsBtn" class="w-full py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-extrabold text-xs transition">
            Simpan Berita
          </button>
        </form>
      </section>

      <!-- Tabel Daftar Berita -->
      <section class="lg:col-span-8 bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-4 py-3.5 border-b border-slate-100 flex items-center justify-between gap-2">
          <div>
            <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-900">Daftar Berita</h2>
            <p class="text-[11px] text-slate-500">Kelola pengumuman yang tampil di Box Berita</p>
          </div>
          <span id="newsCountBadge" class="text-[11px] font-bold px-2.5 py-1 rounded-full bg-slate-100 text-slate-700"><?= count($newsRows) ?> Data</span>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                <th class="py-2.5 px-3">Urutan</th>
                <th class="py-2.5 px-3">Berita</th>
                <th class="py-2.5 px-3">Status</th>
                <th class="py-2.5 px-3 text-right">Aksi</th>
              </tr>
            </thead>
            <tbody id="newsTableBody" class="divide-y divide-slate-100"></tbody>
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
        <h3 class="text-sm font-extrabold text-slate-900">Hapus Berita Ini?</h3>
        <p id="deleteTargetLabel" class="text-xs text-slate-600 mt-1 break-words">-</p>
      </div>
      <div class="flex gap-2.5">
        <button type="button" onclick="closeDeleteModal()" class="w-1/2 py-2.5 rounded-xl border border-slate-300 text-slate-700 font-bold text-xs hover:bg-slate-50">Batal</button>
        <button type="button" id="confirmDeleteBtn" onclick="executeDeleteNews()" class="w-1/2 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-xs">Ya, Hapus</button>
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
    let newsData = <?= json_encode($newsRows, JSON_UNESCAPED_UNICODE) ?>;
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
      document.getElementById('newsId').value = '0';
      document.getElementById('newsBadge').value = '24 JAM';
      document.getElementById('newsSort').value = '0';
      document.getElementById('newsTitle').value = '';
      document.getElementById('newsContent').value = '';
      document.getElementById('newsActive').checked = true;
      document.getElementById('formTitle').textContent = 'Tambah Berita';
      document.getElementById('saveNewsBtn').textContent = 'Simpan Berita';
    }

    function startEdit(id) {
      const item = newsData.find(r => Number(r.id) === Number(id));
      if (!item) return;
      document.getElementById('newsId').value = String(item.id);
      document.getElementById('newsBadge').value = item.badge || 'INFO';
      document.getElementById('newsSort').value = String(item.sort_order ?? 0);
      document.getElementById('newsTitle').value = item.title || '';
      document.getElementById('newsContent').value = item.content || '';
      document.getElementById('newsActive').checked = Number(item.is_active) === 1;
      document.getElementById('formTitle').textContent = 'Edit Berita #' + item.id;
      document.getElementById('saveNewsBtn').textContent = 'Update Berita';
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function renderTable() {
      const tbody = document.getElementById('newsTableBody');
      document.getElementById('newsCountBadge').textContent = newsData.length + ' Data';

      if (!newsData.length) {
        tbody.innerHTML = '<tr><td colspan="4" class="py-8 px-4 text-center text-slate-400">Belum ada berita tersimpan.</td></tr>';
        return;
      }

      tbody.innerHTML = newsData.map(r => {
        const active = Number(r.is_active) === 1;
        return `
          <tr class="hover:bg-slate-50/80 transition">
            <td class="py-3 px-3 font-bold text-slate-600">#${esc(r.sort_order)}</td>
            <td class="py-3 px-3 max-w-md">
              <div class="flex items-center gap-2 mb-0.5">
                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">${esc(r.badge)}</span>
                <span class="font-extrabold text-slate-900 truncate">${esc(r.title)}</span>
              </div>
              <p class="text-[11px] text-slate-500 line-clamp-2">${esc(r.content)}</p>
            </td>
            <td class="py-3 px-3">
              <button type="button" onclick="toggleNews(${Number(r.id)})" class="text-[10px] font-bold px-2.5 py-1 rounded-full border transition ${active ? 'bg-emerald-50 text-emerald-800 border-emerald-300' : 'bg-slate-100 text-slate-500 border-slate-300'}">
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

    async function postAjax(params) {
      const body = new URLSearchParams({ csrf_token: CSRF_TOKEN, ...params });
      const res = await fetch('heroBerita.php', { method: 'POST', body });
      return res.json();
    }

    async function reloadList() {
      const data = await postAjax({ ajax_action: 'list' });
      if (data.ok) {
        newsData = Array.isArray(data.items) ? data.items : [];
        renderTable();
      }
    }

    async function submitNewsForm(e) {
      e.preventDefault();
      const btn = document.getElementById('saveNewsBtn');
      btn.disabled = true; btn.textContent = 'Menyimpan...';
      try {
        const data = await postAjax({
          ajax_action: 'save',
          id: document.getElementById('newsId').value,
          badge: document.getElementById('newsBadge').value,
          sort_order: document.getElementById('newsSort').value,
          title: document.getElementById('newsTitle').value,
          content: document.getElementById('newsContent').value,
          is_active: document.getElementById('newsActive').checked ? '1' : '0'
        });
        if (!data.ok) { showToast(data.message || 'Gagal menyimpan.', false); return; }
        resetForm();
        await reloadList();
        showToast(data.message || 'Tersimpan.');
      } catch (err) {
        showToast('Kesalahan jaringan.', false);
      } finally {
        btn.disabled = false;
        btn.textContent = Number(document.getElementById('newsId').value) > 0 ? 'Update Berita' : 'Simpan Berita';
      }
    }

    async function toggleNews(id) {
      const data = await postAjax({ ajax_action: 'toggle', id: String(id) });
      if (data.ok) { await reloadList(); showToast(data.message); }
      else showToast(data.message || 'Gagal mengubah status.', false);
    }

    async function executeDeleteNews() {
      if (!pendingDeleteId) return;
      const btn = document.getElementById('confirmDeleteBtn');
      btn.disabled = true; btn.textContent = 'Menghapus...';
      try {
        const data = await postAjax({ ajax_action: 'delete', id: String(pendingDeleteId) });
        closeDeleteModal();
        if (!data.ok) { showToast(data.message || 'Gagal menghapus.', false); return; }
        if (Number(document.getElementById('newsId').value) === pendingDeleteId) resetForm();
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
