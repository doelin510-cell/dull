<?php
// settingqrs.php - Pengaturan Poster QRIS, Ekstrak String & Koordinat Barcode, dan Token Webhook
ini_set('display_errors', '0');
error_reporting(E_ALL);

date_default_timezone_set('Asia/Jakarta');
session_start();
require_once __DIR__ . '/db_config.php';

function ensureQrisSettingTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS qrssetting (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            shopee_qris_string TEXT NULL,
            qris_template_image VARCHAR(255) NULL,
            qris_overlay_box VARCHAR(255) NULL,
            webhook_token VARCHAR(120) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("INSERT IGNORE INTO qrssetting (id, qris_overlay_box) VALUES (1, '{\"top\":31.5,\"left\":21.5,\"width\":57,\"height\":42.5}')");
}

$message = '';
$msgType = 'info';
$cfg = [
    'shopee_qris_string'  => '',
    'qris_template_image' => '',
    'qris_overlay_box'    => '{"top":31.5,"left":21.5,"width":57,"height":42.5}',
    'webhook_token'       => '',
];

if (!empty($dbReady) && ($pdo instanceof PDO)) {
    try {
        ensureQrisSettingTable($pdo);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = $_POST['action'] ?? 'save';

            if ($action === 'generate_token') {
                $newToken = 'HLM_' . bin2hex(random_bytes(16));
                $upd = $pdo->prepare("UPDATE qrssetting SET webhook_token = :tok WHERE id = 1");
                $upd->execute([':tok' => $newToken]);
                $message = 'Token webhook baru berhasil dibuat.';
                $msgType = 'success';
            } else {
                $qrisString = trim((string)($_POST['shopee_qris_string'] ?? ''));
                $overlayBox = trim((string)($_POST['qris_overlay_box'] ?? ''));
                $webhookTok = trim((string)($_POST['webhook_token'] ?? ''));

                // Validasi JSON overlay box
                $boxDecoded = json_decode($overlayBox, true);
                if (!is_array($boxDecoded)) {
                    $overlayBox = '{"top":31.5,"left":21.5,"width":57,"height":42.5}';
                }

                // Ambil gambar lama dulu
                $curStmt = $pdo->query("SELECT qris_template_image FROM qrssetting WHERE id = 1 LIMIT 1");
                $curRow  = $curStmt ? $curStmt->fetch(PDO::FETCH_ASSOC) : [];
                $imgPath = (string)($curRow['qris_template_image'] ?? '');

                // Proses upload gambar jika ada
                if (!empty($_FILES['qris_image']['name']) && $_FILES['qris_image']['error'] === UPLOAD_ERR_OK) {
                    $tmpName = $_FILES['qris_image']['tmp_name'];
                    $ext     = strtolower(pathinfo($_FILES['qris_image']['name'], PATHINFO_EXTENSION));
                    $allowed = ['jpg', 'jpeg', 'png', 'webp'];

                    if (!in_array($ext, $allowed, true)) {
                        throw new RuntimeException('Format gambar harus JPG, PNG, atau WEBP.');
                    }

                    $uploadDir = __DIR__ . '/uploads';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $fileName = 'qris_poster_' . time() . '.' . $ext;
                    $destAbs  = $uploadDir . '/' . $fileName;

                    if (move_uploaded_file($tmpName, $destAbs)) {
                        $imgPath = 'uploads/' . $fileName;
                    } else {
                        throw new RuntimeException('Gagal menyimpan file gambar yang diunggah.');
                    }
                }

                $stmt = $pdo->prepare("
                    UPDATE qrssetting
                    SET shopee_qris_string  = :qris,
                        qris_template_image = :img,
                        qris_overlay_box    = :box,
                        webhook_token       = :tok
                    WHERE id = 1
                ");
                $stmt->execute([
                    ':qris' => $qrisString,
                    ':img'  => $imgPath,
                    ':box'  => $overlayBox,
                    ':tok'  => $webhookTok,
                ]);

                $message = 'Pengaturan QRIS & Webhook berhasil disimpan.';
                $msgType = 'success';
            }
        }

        $row = $pdo->query("SELECT shopee_qris_string, qris_template_image, qris_overlay_box, webhook_token FROM qrssetting WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $cfg = array_merge($cfg, $row);
        }
    } catch (Throwable $e) {
        $message = 'Terjadi kesalahan: ' . $e->getMessage();
        $msgType = 'error';
    }
} else {
    $message = 'Koneksi database belum siap.';
    $msgType = 'error';
}

$protocol   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$webhookUrl = $protocol . '://' . ($_SERVER['HTTP_HOST'] ?? 'domainanda.my.id') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\') . '/shopee_webhook.php';
$alertClass = $msgType === 'success' ? 'bg-emerald-50 border-emerald-300 text-emerald-800' : ($msgType === 'error' ? 'bg-rose-50 border-rose-300 text-rose-800' : 'bg-amber-50 border-amber-300 text-amber-900');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Setting QRIS &amp; Webhook — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js"></script>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --hp-mono: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace; }
    html, body, button, input, textarea, select, a, div, span, p, h1, h2, label { font-family: var(--hp-mono) !important; }
    body { background: #f1f5f9; color: #0f172a; }
  </style>
</head>
<body class="min-h-screen py-6 px-4">
  <div class="w-full max-w-lg mx-auto bg-white rounded-2xl border border-slate-200 shadow-lg overflow-hidden">
    <div class="p-5 border-b border-slate-100 flex items-center justify-between">
      <div>
        <h1 class="text-lg font-extrabold leading-none">
          <span class="text-[#166534]">Setting</span> <span class="text-[#e7a725]">QRIS</span>
        </h1>
        <p class="text-[11px] text-slate-500 mt-1">Ekstrak string barcode &amp; webhook</p>
      </div>
      <a href="depositsaldo.php" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-xs font-bold text-slate-700">
        Ke Top-Up
      </a>
    </div>

    <div class="p-5 space-y-4">
      <?php if ($message !== ''): ?>
        <div class="border rounded-xl px-4 py-3 text-xs font-medium <?= $alertClass ?>">
          <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <form method="POST" enctype="multipart/form-data" class="space-y-4">
        <input type="hidden" name="action" value="save">

        <div>
          <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Upload Gambar Poster QRIS (Otomatis Ekstrak)</label>
          <input type="file" name="qris_image" id="qrisImageInput" accept="image/*"
            class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl p-2 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-emerald-700 file:text-white file:font-bold file:text-xs hover:file:bg-emerald-800">
          <p id="scanStatus" class="text-[11px] text-slate-500 mt-1.5">Pilih gambar poster QRIS untuk membaca string &amp; posisi kotak barcode otomatis.</p>
        </div>

        <div id="previewWrapper" class="<?= empty($cfg['qris_template_image']) ? 'hidden' : '' ?> flex flex-col items-center">
          <div class="relative w-full max-w-[240px] rounded-xl overflow-hidden border border-slate-200 bg-white">
            <img id="previewImg" src="<?= !empty($cfg['qris_template_image']) ? htmlspecialchars($cfg['qris_template_image'] . '?v=' . time(), ENT_QUOTES, 'UTF-8') : '' ?>" class="w-full h-auto block">
            <div id="overlayPreviewBox" class="absolute border-2 border-emerald-500 bg-emerald-500/20 pointer-events-none"></div>
          </div>
          <p class="text-[10px] text-slate-400 mt-1">Kotak hijau = area barcode dinamis akan ditempel</p>
        </div>

        <div>
          <label for="qrisString" class="block text-[11px] font-bold uppercase text-slate-500 mb-1">String QRIS (Hasil Ekstrak)</label>
          <textarea id="qrisString" name="shopee_qris_string" rows="3" required
            class="w-full text-[11px] bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30"><?= htmlspecialchars((string)$cfg['shopee_qris_string'], ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <div>
          <label for="overlayBox" class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Koordinat Overlay Box (JSON %)</label>
          <input type="text" id="overlayBox" name="qris_overlay_box"
            value="<?= htmlspecialchars((string)$cfg['qris_overlay_box'], ENT_QUOTES, 'UTF-8') ?>"
            class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2">
        </div>

        <div class="pt-3 border-t border-slate-100 space-y-2">
          <label class="block text-[11px] font-bold uppercase text-slate-500">URL &amp; Token Webhook (MacroDroid / Automate)</label>
          <input type="text" readonly value="<?= htmlspecialchars($webhookUrl, ENT_QUOTES, 'UTF-8') ?>"
            class="w-full text-[11px] bg-slate-100 border border-slate-200 rounded-xl px-3 py-2 text-slate-600">
          <div class="flex gap-2">
            <input type="text" name="webhook_token" value="<?= htmlspecialchars((string)$cfg['webhook_token'], ENT_QUOTES, 'UTF-8') ?>"
              placeholder="Belum ada token"
              class="flex-1 text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2">
            <button type="submit" name="action" value="generate_token"
              class="px-3 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold shrink-0">
              Acak Token
            </button>
          </div>
          <p class="text-[10px] text-slate-500">Kirim POST form-urlencoded dengan field: <strong>token</strong> &amp; <strong>text</strong> (isi notifikasi ShopeePay).</p>
        </div>

        <button type="submit" class="w-full py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm transition">
          Simpan Pengaturan QRIS
        </button>
      </form>
    </div>
  </div>

  <canvas id="scanCanvas" class="hidden"></canvas>
  <script>
    function applyOverlayPreview() {
      const boxEl = document.getElementById('overlayPreviewBox');
      const valEl = document.getElementById('overlayBox');
      if (!boxEl || !valEl) return;
      try {
        const b = JSON.parse(valEl.value);
        boxEl.style.top    = (b.top ?? 31.5) + '%';
        boxEl.style.left   = (b.left ?? 21.5) + '%';
        boxEl.style.width  = (b.width ?? 57) + '%';
        boxEl.style.height = (b.height ?? 42.5) + '%';
      } catch (e) {}
    }

    document.getElementById('overlayBox').addEventListener('input', applyOverlayPreview);
    applyOverlayPreview();

    document.getElementById('qrisImageInput').addEventListener('change', function(e) {
      const file = e.target.files?.[0];
      const statusEl = document.getElementById('scanStatus');
      if (!file) return;

      statusEl.textContent = 'Memindai barcode QRIS dari gambar...';
      statusEl.className = 'text-[11px] text-amber-700 mt-1.5 font-bold';

      const reader = new FileReader();
      reader.onload = function(ev) {
        const img = new Image();
        img.onload = function() {
          const canvas = document.getElementById('scanCanvas');
          const ctx = canvas.getContext('2d');
          canvas.width  = img.naturalWidth;
          canvas.height = img.naturalHeight;
          ctx.drawImage(img, 0, 0);

          const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
          const code = jsQR(imgData.data, imgData.width, imgData.height);

          document.getElementById('previewImg').src = ev.target.result;
          document.getElementById('previewWrapper').classList.remove('hidden');

          if (code && code.data) {
            document.getElementById('qrisString').value = code.data;

            const loc = code.location;
            const minX = Math.min(loc.topLeftCorner.x, loc.bottomLeftCorner.x);
            const maxX = Math.max(loc.topRightCorner.x, loc.bottomRightCorner.x);
            const minY = Math.min(loc.topLeftCorner.y, loc.topRightCorner.y);
            const maxY = Math.max(loc.bottomLeftCorner.y, loc.bottomRightCorner.y);

            const padX = (maxX - minX) * 0.04;
            const padY = (maxY - minY) * 0.04;

            const box = {
              top:    Number((((minY - padY) / img.naturalHeight) * 100).toFixed(2)),
              left:   Number((((minX - padX) / img.naturalWidth) * 100).toFixed(2)),
              width:  Number((((maxX - minX + padX * 2) / img.naturalWidth) * 100).toFixed(2)),
              height: Number((((maxY - minY + padY * 2) / img.naturalHeight) * 100).toFixed(2))
            };
            document.getElementById('overlayBox').value = JSON.stringify(box);
            applyOverlayPreview();

            statusEl.textContent = 'Berhasil! String QRIS & posisi kotak barcode terdeteksi otomatis.';
            statusEl.className = 'text-[11px] text-emerald-700 mt-1.5 font-bold';
          } else {
            statusEl.textContent = 'Barcode tidak terbaca otomatis. Pastikan gambar jelas atau tempel string manual.';
            statusEl.className = 'text-[11px] text-rose-700 mt-1.5 font-bold';
          }
        };
        img.src = ev.target.result;
      };
      reader.readAsDataURL(file);
    });
  </script>
</body>
</html>
