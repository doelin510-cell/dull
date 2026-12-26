<?php
// orderan88.php - Form & Riwayat Order Produk (Sumber: layanan_koutamandiri)

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/db_config.php';

function o88_csrf_token()
{
    if (empty($_SESSION['o88_csrf_token']) || !is_string($_SESSION['o88_csrf_token'])) {
        $_SESSION['o88_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['o88_csrf_token'];
}

function o88_verify_csrf($token)
{
    $sessionToken = isset($_SESSION['o88_csrf_token']) ? $_SESSION['o88_csrf_token'] : '';
    return is_string($sessionToken)
        && $sessionToken !== ''
        && is_string($token)
        && hash_equals($sessionToken, $token);
}

function o88_format_rupiah($amount)
{
    return 'Rp ' . number_format((int) $amount, 0, ',', '.');
}

function o88_has_column(PDO $pdo, $table, $column)
{
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $table);
    $safeCol = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $column);
    if (empty($safeTable) || empty($safeCol)) {
        return false;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeCol}'");
    return (bool) ($stmt && $stmt->fetch(PDO::FETCH_ASSOC));
}

function o88_ensure_tables(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS layanan_koutamandiri (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            kode_layanan VARCHAR(60) NOT NULL UNIQUE,
            nama_layanan VARCHAR(120) NOT NULL,
            kategori VARCHAR(60) NOT NULL DEFAULT 'Paket Data',
            jenis VARCHAR(60) NOT NULL DEFAULT 'XL',
            harga INT UNSIGNED NOT NULL DEFAULT 0,
            harga_modal INT UNSIGNED NOT NULL DEFAULT 0,
            icon_path VARCHAR(255) NOT NULL DEFAULT '',
            urutan INT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'aktif',
            keterangan TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_kategori_jenis (kategori, jenis)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (!o88_has_column($pdo, 'layanan_koutamandiri', 'harga_modal')) {
        $pdo->exec("ALTER TABLE layanan_koutamandiri ADD COLUMN harga_modal INT UNSIGNED NOT NULL DEFAULT 0 AFTER harga");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS orderan_koutamandiri (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            no_invoice VARCHAR(40) NOT NULL UNIQUE,
            produk_id INT UNSIGNED NOT NULL DEFAULT 0,
            kode_layanan VARCHAR(60) NOT NULL,
            kode_wilayah VARCHAR(120) NOT NULL DEFAULT '',
            nama_layanan VARCHAR(120) NOT NULL,
            kategori VARCHAR(60) NOT NULL DEFAULT 'Paket Data',
            jenis VARCHAR(60) NOT NULL DEFAULT 'XL',
            no_tujuan VARCHAR(60) NOT NULL,
            token_pln VARCHAR(120) NOT NULL DEFAULT '',
            qty INT UNSIGNED NOT NULL DEFAULT 1,
            harga_modal INT UNSIGNED NOT NULL DEFAULT 0,
            harga_jual INT UNSIGNED NOT NULL DEFAULT 0,
            total_modal INT UNSIGNED NOT NULL DEFAULT 0,
            total_bayar INT UNSIGNED NOT NULL DEFAULT 0,
            laba INT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            catatan VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_status_created (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (!o88_has_column($pdo, 'orderan_koutamandiri', 'kode_wilayah')) {
        $pdo->exec("ALTER TABLE orderan_koutamandiri ADD COLUMN kode_wilayah VARCHAR(120) NOT NULL DEFAULT '' AFTER kode_layanan");
    }

    if (!o88_has_column($pdo, 'orderan_koutamandiri', 'token_pln')) {
        $pdo->exec("ALTER TABLE orderan_koutamandiri ADD COLUMN token_pln VARCHAR(120) NOT NULL DEFAULT '' AFTER no_tujuan");
    }
}

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function o88_make_invoice(PDO $pdo)
{
    $check = $pdo->prepare("SELECT 1 FROM orderan_koutamandiri WHERE no_invoice = :kode LIMIT 1");
    for ($i = 0; $i < 10; $i++) {
        $digits = str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
        $code = 'TRX' . $digits;
        $check->execute([':kode' => $code]);
        if (!$check->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Gagal membuat kode TRX unik. Silakan coba lagi.');
}

function o88_derive_kode_wilayah(array $prod)
{
    if (isset($prod['kode_wilayah'])) {
        $kw = trim((string) $prod['kode_wilayah']);
        if ($kw !== '') {
            return $kw;
        }
    }
    $ket = isset($prod['keterangan']) ? trim((string) $prod['keterangan']) : '';
    return $ket !== '' ? $ket : 'Nasional';
}

function o88_normalize_token_pln($raw)
{
    $val = trim((string) $raw);
    if ($val === '') {
        return '';
    }
    $digits = preg_replace('/\D+/', '', $val);
    if (strlen($digits) === 20) {
        return implode('-', str_split($digits, 4));
    }
    return $val;
}

function o88_extract_token_from_text($text)
{
    $str = (string) $text;
    if ($str === '') {
        return '';
    }
    if (preg_match('/\b\d{4}(?:[-\s]?\d{4}){4}\b/', $str, $m)) {
        return o88_normalize_token_pln($m[0]);
    }
    return '';
}

$flashMsg = '';
$flashType = 'ok';
$products = [];
$orders = [];
$selectedProduct = null;

$requestedId = isset($_GET['produk_id']) ? (int) $_GET['produk_id'] : 0;
$requestedKode = isset($_GET['kode']) ? trim((string) $_GET['kode']) : '';
$requestedToken = isset($_GET['token']) ? o88_normalize_token_pln($_GET['token']) : '';
$prefillTujuan = isset($_POST['no_tujuan']) ? trim((string) $_POST['no_tujuan']) : '';
$prefillToken = isset($_POST['token_pln']) ? o88_normalize_token_pln($_POST['token_pln']) : $requestedToken;
$prefillQty = isset($_POST['qty']) ? max(1, (int) $_POST['qty']) : 1;
$prefillCatatan = isset($_POST['catatan']) ? trim((string) $_POST['catatan']) : '';

if (empty($dbReady) || !($pdo instanceof PDO)) {
    $flashType = 'err';
    $flashMsg = 'Koneksi database tidak tersedia.';
} else {
    try {
        o88_ensure_tables($pdo);

        $pStmt = $pdo->query("SELECT * FROM layanan_koutamandiri ORDER BY id DESC");
        $fetchedProducts = $pStmt ? $pStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $products = is_array($fetchedProducts) ? $fetchedProducts : [];

        $byId = [];
        $byKode = [];
        foreach ($products as $prod) {
            $pid = (int) $prod['id'];
            $pkode = strtolower((string) $prod['kode_layanan']);
            $byId[$pid] = $prod;
            if ($pkode !== '') {
                $byKode[$pkode] = $prod;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postedToken = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
            if (!o88_verify_csrf($postedToken)) {
                throw new RuntimeException('Token keamanan tidak valid. Silakan muat ulang halaman.');
            }

            $act = isset($_POST['action']) ? (string) $_POST['action'] : '';

            if ($act === 'create_order') {
                $postProdId = isset($_POST['produk_id']) ? (int) $_POST['produk_id'] : 0;
                $noTujuan = isset($_POST['no_tujuan']) ? trim((string) $_POST['no_tujuan']) : '';
                $tokenPln = isset($_POST['token_pln']) ? o88_normalize_token_pln($_POST['token_pln']) : '';
                $qty = isset($_POST['qty']) ? (int) $_POST['qty'] : 1;
                $catatan = isset($_POST['catatan']) ? trim((string) $_POST['catatan']) : '';
                $status = isset($_POST['status']) ? strtolower(trim((string) $_POST['status'])) : 'pending';

                if ($tokenPln === '' && $catatan !== '') {
                    $tokenPln = o88_extract_token_from_text($catatan);
                }

                if (!in_array($status, ['pending', 'sukses', 'batal'], true)) {
                    $status = 'pending';
                }

                if (!isset($byId[$postProdId])) {
                    throw new RuntimeException('Produk yang dipilih tidak ditemukan.');
                }
                if ($noTujuan === '') {
                    throw new RuntimeException('Nomor tujuan / ID pelanggan wajib diisi.');
                }
                if ($qty < 1) {
                    $qty = 1;
                }

                $prod = $byId[$postProdId];
                $hargaModal = isset($prod['harga_modal']) ? (int) $prod['harga_modal'] : 0;
                $hargaJual = isset($prod['harga']) ? (int) $prod['harga'] : 0;
                $totalModal = $hargaModal * $qty;
                $totalBayar = $hargaJual * $qty;
                $laba = $totalBayar - $totalModal;
                $trxCode = o88_make_invoice($pdo);
                $kodeWilayah = o88_derive_kode_wilayah($prod);

                $ins = $pdo->prepare("
                    INSERT INTO orderan_koutamandiri
                        (no_invoice, produk_id, kode_layanan, kode_wilayah, nama_layanan, kategori, jenis, no_tujuan, token_pln, qty, harga_modal, harga_jual, total_modal, total_bayar, laba, status, catatan)
                    VALUES
                        (:no_invoice, :produk_id, :kode_layanan, :kode_wilayah, :nama_layanan, :kategori, :jenis, :no_tujuan, :token_pln, :qty, :harga_modal, :harga_jual, :total_modal, :total_bayar, :laba, :status, :catatan)
                ");
                $ins->execute([
                    ':no_invoice' => $trxCode,
                    ':produk_id' => $postProdId,
                    ':kode_layanan' => (string) $prod['kode_layanan'],
                    ':kode_wilayah' => $kodeWilayah,
                    ':nama_layanan' => (string) $prod['nama_layanan'],
                    ':kategori' => (string) $prod['kategori'],
                    ':jenis' => (string) $prod['jenis'],
                    ':no_tujuan' => $noTujuan,
                    ':token_pln' => $tokenPln,
                    ':qty' => $qty,
                    ':harga_modal' => $hargaModal,
                    ':harga_jual' => $hargaJual,
                    ':total_modal' => $totalModal,
                    ':total_bayar' => $totalBayar,
                    ':laba' => $laba,
                    ':status' => $status,
                    ':catatan' => $catatan,
                ]);

                $requestedId = $postProdId;
                $prefillTujuan = '';
                $prefillToken = '';
                $prefillQty = 1;
                $prefillCatatan = '';
                $flashType = 'ok';
                $flashMsg = "Order {$trxCode} untuk {$prod['nama_layanan']} berhasil disimpan.";
            } elseif ($act === 'update_status') {
                $orderId = isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
                $newStatus = isset($_POST['new_status']) ? strtolower(trim((string) $_POST['new_status'])) : '';
                if ($orderId > 0 && in_array($newStatus, ['pending', 'sukses', 'batal'], true)) {
                    $upd = $pdo->prepare("UPDATE orderan_koutamandiri SET status = :status WHERE id = :id");
                    $upd->execute([':status' => $newStatus, ':id' => $orderId]);
                    $flashType = 'ok';
                    $flashMsg = 'Status order berhasil diperbarui.';
                }
            } elseif ($act === 'delete_order') {
                $orderId = isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
                if ($orderId > 0) {
                    $del = $pdo->prepare("DELETE FROM orderan_koutamandiri WHERE id = :id");
                    $del->execute([':id' => $orderId]);
                    $flashType = 'ok';
                    $flashMsg = 'Riwayat order berhasil dihapus.';
                }
            }
        }

        if ($requestedId > 0 && isset($byId[$requestedId])) {
            $selectedProduct = $byId[$requestedId];
        } elseif ($requestedKode !== '' && isset($byKode[strtolower($requestedKode)])) {
            $selectedProduct = $byKode[strtolower($requestedKode)];
        } elseif (!empty($products)) {
            $selectedProduct = $products[0];
        }

        $oStmt = $pdo->query("
            SELECT o.*, p.keterangan AS produk_keterangan
            FROM orderan_koutamandiri o
            LEFT JOIN layanan_koutamandiri p ON p.id = o.produk_id
            ORDER BY o.id DESC
            LIMIT 50
        ");
        $fetchedOrders = $oStmt ? $oStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $orders = is_array($fetchedOrders) ? $fetchedOrders : [];
    } catch (Throwable $e) {
        $flashType = 'err';
        $flashMsg = $e->getMessage();
    }
}

$csrfToken = o88_csrf_token();
$selectedId = isset($selectedProduct['id']) ? (int) $selectedProduct['id'] : 0;
$selectedHarga = isset($selectedProduct['harga']) ? (int) $selectedProduct['harga'] : 0;
$selectedKodeWilayah = is_array($selectedProduct) ? o88_derive_kode_wilayah($selectedProduct) : '-';
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      background-color: #040404;
      color: #f3f4f6;
    }
    .font-mono-code {
      font-family: 'JetBrains Mono', monospace;
    }
    #receiptCapture {
      width: 348px;
      max-width: 100%;
      box-sizing: border-box;
      overflow: visible;
    }
  </style>
</head>
<body class="antialiased min-h-screen bg-[#040404] text-neutral-100 py-5 px-3.5 sm:py-6 sm:px-6 md:px-8">
  <div class="max-w-5xl mx-auto space-y-5 sm:space-y-6">

    <!-- Header -->
    <header class="bg-[#0b0e0c] border border-[#1b7340]/40 rounded-2xl p-4 sm:p-5 md:px-6 flex items-center justify-between gap-3">
      <div class="flex-1 flex items-center justify-center gap-2.5 min-w-0">
        <img
          id="headerLogoImg"
          src="a88.png"
          alt="Logo HalimPay"
          crossorigin="anonymous"
          class="w-12 h-12 sm:w-14 sm:h-14 object-contain shrink-0"
          onload="handleHeaderLogoLoad()"
          onerror="handleHeaderLogoError()"
        >
        <svg
          id="headerFallbackLogo"
          viewBox="0 0 56 56"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
          class="hidden w-12 h-12 sm:w-14 sm:h-14 shrink-0"
          aria-hidden="true"
        >
          <rect x="6" y="12" width="44" height="32" rx="7" stroke="#38b76d" stroke-width="3"/>
          <path d="M6 22H50" stroke="#38b76d" stroke-width="2.8"/>
          <circle cx="39" cy="33" r="3.6" fill="#e7a725"/>
        </svg>
        <h1 class="font-mono-code text-lg sm:text-xl font-extrabold tracking-wide text-white truncate">
          HalimPay
        </h1>
      </div>

      <a
        href="input_layanan_koutamandiri.php"
        aria-label="Kembali ke Produk"
        title="Kembali ke Produk"
        class="inline-flex items-center justify-center w-10 h-10 bg-white/10 hover:bg-white/15 hover:border-[#38b76d]/40 border border-white/10 text-neutral-100 hover:text-[#6ee7a0] rounded-xl transition shrink-0"
      >
        <svg
          viewBox="0 0 20 20"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
          class="w-4 h-4 stroke-current"
          aria-hidden="true"
        >
          <path d="M15.5 10H4.5M4.5 10L9.5 5M4.5 10L9.5 15" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </a>
    </header>

    <!-- Flash Message -->
    <?php if ($flashMsg !== ''): ?>
      <?php
        $flashClasses = $flashType === 'err'
            ? 'bg-rose-950/70 border-rose-500/40 text-rose-200'
            : 'bg-[#1b7340]/20 border-[#1b7340]/50 text-[#6ee7a0]';
      ?>
      <div role="alert" class="p-4 rounded-2xl text-xs sm:text-sm font-medium border <?= $flashClasses ?>">
        <?= e($flashMsg) ?>
      </div>
    <?php endif; ?>

    <!-- Form Order -->
    <section class="bg-[#0b0e0c] border border-white/10 rounded-2xl p-4 sm:p-6 space-y-5">
      <h2 class="text-sm font-bold text-[#e7a725] uppercase tracking-wider">
        Buat Order Baru
      </h2>

      <?php if (empty($products)): ?>
        <div class="bg-[#040404] border border-white/10 rounded-2xl p-6 text-center text-xs text-neutral-400">
          Belum ada produk di tabel <b>layanan_koutamandiri</b>. Silakan tambah produk terlebih dahulu di <a href="input_layanan_koutamandiri.php" class="text-[#e7a725] underline">input_layanan_koutamandiri.php</a>.
        </div>
      <?php else: ?>
        <form method="POST" class="space-y-4">
          <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
          <input type="hidden" name="action" value="create_order">

          <div class="grid grid-cols-1 md:grid-cols-12 gap-4">
            <div class="md:col-span-6">
              <label for="produk_id" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Pilih Produk *
              </label>
              <select
                id="produk_id"
                name="produk_id"
                onchange="syncSelectedProduct()"
                class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
                <?php foreach ($products as $prod): ?>
                  <?php
                    $pid = (int) $prod['id'];
                    $pHarga = isset($prod['harga']) ? (int) $prod['harga'] : 0;
                    $pKode = isset($prod['kode_layanan']) ? (string) $prod['kode_layanan'] : '';
                    $pWilayah = o88_derive_kode_wilayah($prod);
                  ?>
                  <option
                    value="<?= $pid ?>"
                    data-kode="<?= e($pKode) ?>"
                    data-wilayah="<?= e($pWilayah) ?>"
                    data-kategori="<?= e((string) $prod['kategori']) ?>"
                    data-jenis="<?= e((string) $prod['jenis']) ?>"
                    data-harga="<?= $pHarga ?>"
                    <?= $pid === $selectedId ? 'selected' : '' ?>
                  >
                    <?= e((string) $prod['nama_layanan']) ?> (<?= e((string) $prod['jenis']) ?>) — <?= e(o88_format_rupiah($pHarga)) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="md:col-span-4">
              <label for="no_tujuan" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Nomor Tujuan / ID Pelanggan *
              </label>
              <input
                id="no_tujuan"
                type="text"
                name="no_tujuan"
                required
                placeholder="Contoh: 081234567890"
                value="<?= e($prefillTujuan) ?>"
                class="w-full font-mono-code text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
            </div>

            <div class="md:col-span-2">
              <label for="qty" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Jumlah
              </label>
              <input
                id="qty"
                type="number"
                name="qty"
                min="1"
                step="1"
                value="<?= (int) $prefillQty ?>"
                oninput="recalcOrder()"
                class="w-full font-mono-code text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
            </div>

            <div class="md:col-span-5">
              <label for="token_pln" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Token PLN (Opsional)
              </label>
              <input
                id="token_pln"
                type="text"
                name="token_pln"
                placeholder="Contoh: 1234-5678-9012-3456-7890"
                value="<?= e($prefillToken) ?>"
                class="w-full font-mono-code text-sm text-[#e7a725] bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
            </div>

            <div class="md:col-span-4">
              <label for="catatan" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Catatan Order
              </label>
              <input
                id="catatan"
                type="text"
                name="catatan"
                placeholder="Opsional: nama pembeli, serial, dll."
                value="<?= e($prefillCatatan) ?>"
                class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
            </div>

            <div class="md:col-span-3">
              <label for="status" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
                Status Awal
              </label>
              <select
                id="status"
                name="status"
                class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
              >
                <option value="pending" selected>Pending</option>
                <option value="sukses">Sukses</option>
                <option value="batal">Batal</option>
              </select>
            </div>
          </div>

          <!-- Ringkasan Kode Layanan, Kode Wilayah & Total Tagihan -->
          <div class="bg-[#040404] border border-white/10 rounded-2xl p-4 grid grid-cols-1 sm:grid-cols-3 gap-3.5">
            <div class="min-w-0">
              <span class="block text-[10px] uppercase tracking-wider text-neutral-400">Kode Layanan</span>
              <span id="infoKode" class="font-mono-code text-xs font-bold text-neutral-200 block mt-0.5 break-all">
                <?= e((string) ($selectedProduct['kode_layanan'] ?? '-')) ?>
              </span>
            </div>

            <div class="min-w-0">
              <span class="block text-[10px] uppercase tracking-wider text-neutral-400">Kode Wilayah</span>
              <span id="infoWilayah" class="font-mono-code text-xs font-bold text-[#38b76d] block mt-0.5 break-words">
                <?= e($selectedKodeWilayah) ?>
              </span>
            </div>

            <div class="min-w-0">
              <span class="block text-[10px] uppercase tracking-wider text-neutral-400">Total Tagihan</span>
              <span id="calcTotal" class="font-mono-code text-sm font-bold text-[#e7a725] block mt-0.5">
                <?= e(o88_format_rupiah($selectedHarga * $prefillQty)) ?>
              </span>
            </div>
          </div>

          <div class="flex items-center gap-2.5 pt-1">
            <button
              type="submit"
              class="bg-[#1b7340] hover:bg-[#228c4e] active:scale-95 transition text-white text-xs font-bold px-5 py-2.5 rounded-xl"
            >
              Simpan Orderan88
            </button>
          </div>
        </form>
      <?php endif; ?>
    </section>

    <!-- Riwayat Orderan -->
    <section class="bg-[#0b0e0c] border border-white/10 rounded-2xl p-4 sm:p-6 space-y-4">
      <h2 class="text-sm font-bold text-white uppercase tracking-wider">
        Riwayat Order <span class="font-mono-code text-[#e7a725]">(<?= count($orders) ?>)</span>
      </h2>

      <?php if (empty($orders)): ?>
        <div class="bg-[#040404] border border-white/10 rounded-2xl p-6 text-center text-xs text-neutral-400">
          Belum ada orderan tersimpan di tabel <b>orderan_koutamandiri</b>.
        </div>
      <?php else: ?>
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse text-xs">
            <thead>
              <tr class="border-b border-white/10 text-[10px] uppercase tracking-wider text-neutral-400">
                <th class="py-2.5 pr-3">Kode TRX / Produk</th>
                <th class="py-2.5 px-3">Kode Wilayah</th>
                <th class="py-2.5 px-3">Tujuan &amp; Token PLN</th>
                <th class="py-2.5 px-3">Total</th>
                <th class="py-2.5 px-3">Status</th>
                <th class="py-2.5 pl-3 text-right">Aksi</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-white/10">
              <?php foreach ($orders as $ord): ?>
                <?php
                  $st = isset($ord['status']) ? (string) $ord['status'] : 'pending';
                  $badgeClass = 'bg-amber-500/15 text-amber-300 border-amber-500/30';
                  if ($st === 'sukses') {
                      $badgeClass = 'bg-[#1b7340]/20 text-[#6ee7a0] border-[#1b7340]/40';
                  } elseif ($st === 'batal') {
                      $badgeClass = 'bg-rose-950/70 text-rose-200 border-rose-500/30';
                  }
                  $rawWilayah = isset($ord['kode_wilayah']) ? trim((string) $ord['kode_wilayah']) : '';
                  $fallbackKet = isset($ord['produk_keterangan']) ? trim((string) $ord['produk_keterangan']) : '';
                  if (($rawWilayah === '' || strcasecmp($rawWilayah, 'Nasional') === 0) && $fallbackKet !== '') {
                      $ordWilayah = $fallbackKet;
                  } else {
                      $ordWilayah = $rawWilayah !== '' ? $rawWilayah : 'Nasional';
                  }
                  $ordToken = isset($ord['token_pln']) ? o88_normalize_token_pln($ord['token_pln']) : '';
                  if ($ordToken === '' && !empty($ord['catatan'])) {
                      $ordToken = o88_extract_token_from_text($ord['catatan']);
                  }
                ?>
                <tr class="hover:bg-white/[0.02]">
                  <td class="py-3 pr-3 align-top">
                    <div class="font-mono-code text-[11px] text-[#38b76d] font-bold break-all"><?= e((string) $ord['no_invoice']) ?></div>
                    <div class="font-bold text-white text-xs mt-0.5 break-words">
                      <?= e((string) $ord['nama_layanan']) ?>
                      <span class="font-mono-code text-neutral-400">x<?= (int) $ord['qty'] ?></span>
                    </div>
                  </td>
                  <td class="py-3 px-3 font-mono-code text-[#38b76d] font-bold align-top break-words">
                    <?= e($ordWilayah) ?>
                  </td>
                  <td class="py-3 px-3 font-mono-code text-neutral-200 align-top">
                    <div class="break-all"><?= e((string) $ord['no_tujuan']) ?></div>
                    <?php if ($ordToken !== ''): ?>
                      <div class="text-[11px] text-[#e7a725] font-bold mt-0.5 break-all">Token: <?= e($ordToken) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($ord['catatan'])): ?>
                      <div class="font-sans text-[11px] text-neutral-400 mt-0.5 max-w-[240px] break-words"><?= e((string) $ord['catatan']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td class="py-3 px-3 font-mono-code font-bold text-[#e7a725] align-top whitespace-nowrap"><?= e(o88_format_rupiah((int) $ord['total_bayar'])) ?></td>
                  <td class="py-3 px-3 align-top">
                    <form method="POST" class="inline-flex items-center gap-1">
                      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                      <input type="hidden" name="action" value="update_status">
                      <input type="hidden" name="order_id" value="<?= (int) $ord['id'] ?>">
                      <select
                        name="new_status"
                        onchange="this.form.submit()"
                        class="text-[11px] font-bold uppercase rounded-lg px-2 py-1 border bg-[#040404] <?= $badgeClass ?>"
                      >
                        <option value="pending" <?= $st === 'pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="sukses" <?= $st === 'sukses' ? 'selected' : '' ?>>Sukses</option>
                        <option value="batal" <?= $st === 'batal' ? 'selected' : '' ?>>Batal</option>
                      </select>
                    </form>
                  </td>
                  <td class="py-3 pl-3 text-right align-top whitespace-nowrap">
                    <div class="inline-flex items-center justify-end gap-1.5">
                      <button
                        type="button"
                        data-trx="<?= e((string) $ord['no_invoice']) ?>"
                        data-produk="<?= e((string) $ord['nama_layanan']) ?>"
                        data-jenis="<?= e((string) $ord['jenis']) ?>"
                        data-wilayah="<?= e($ordWilayah) ?>"
                        data-tujuan="<?= e((string) $ord['no_tujuan']) ?>"
                        data-token="<?= e($ordToken) ?>"
                        data-qty="<?= (int) $ord['qty'] ?>"
                        data-total="<?= e(o88_format_rupiah((int) $ord['total_bayar'])) ?>"
                        data-status="<?= e(strtoupper($st)) ?>"
                        data-waktu="<?= e((string) ($ord['created_at'] ?? date('Y-m-d H:i:s'))) ?>"
                        onclick="openReceiptModal(this.dataset)"
                        class="bg-[#e7a725]/15 hover:bg-[#e7a725]/25 text-[#e7a725] border border-[#e7a725]/35 text-[11px] font-bold px-2.5 py-1 rounded-lg transition"
                      >
                        Struk
                      </button>

                      <form method="POST" class="inline" onsubmit="return confirm('Hapus riwayat order ini?');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="delete_order">
                        <input type="hidden" name="order_id" value="<?= (int) $ord['id'] ?>">
                        <button
                          type="submit"
                          class="bg-rose-950/70 hover:bg-rose-900/80 text-rose-200 border border-rose-500/30 text-[11px] font-semibold px-2.5 py-1 rounded-lg transition"
                        >
                          Hapus
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

  </div>

  <!-- Modal Struk & Share PNG -->
  <div id="receiptModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/80 p-3 sm:p-4 overflow-y-auto">
    <div class="w-full max-w-md bg-[#0b0e0c] border border-white/15 rounded-2xl p-4 sm:p-5 space-y-4 my-auto">
      <div class="flex items-center justify-between gap-2 border-b border-white/10 pb-3">
        <span class="text-xs font-bold uppercase tracking-wider text-[#e7a725]">Struk (PNG)</span>
        <button type="button" onclick="closeReceiptModal()" class="text-xs text-neutral-400 hover:text-white px-2.5 py-1 rounded-lg bg-white/5 shrink-0">
          Tutup
        </button>
      </div>

      <!-- Area Struk yang Dikonversi ke PNG -->
      <div class="flex justify-center">
        <div id="receiptCapture" class="bg-[#040404] border border-[#1b7340]/50 rounded-2xl p-4 space-y-3 text-xs">
          <div class="flex flex-col items-center justify-center gap-1.5 border-b border-dashed border-white/15 pb-3">
            <img
              id="rcLogoImg"
              src="a88.png"
              alt="Logo HalimPay"
              crossorigin="anonymous"
              class="w-20 h-20 object-contain shrink-0"
              onload="handleReceiptLogoLoad()"
              onerror="handleReceiptLogoError()"
            >
            <svg
              id="rcFallbackLogo"
              viewBox="0 0 80 80"
              fill="none"
              xmlns="http://www.w3.org/2000/svg"
              class="hidden w-20 h-20 shrink-0"
              aria-hidden="true"
            >
              <rect x="10" y="18" width="60" height="44" rx="9" stroke="#38b76d" stroke-width="3.6"/>
              <path d="M10 32H70" stroke="#38b76d" stroke-width="3.4"/>
              <circle cx="55" cy="47" r="4.8" fill="#e7a725"/>
            </svg>
            <span class="font-mono-code text-base font-extrabold tracking-wide text-white text-center">
              HalimPay
            </span>
          </div>

          <div class="text-center border-b border-dashed border-white/15 pb-2.5 space-y-0.5">
            <div class="font-mono-code text-[10px] uppercase tracking-wider text-[#38b76d]">BUKTI TRANSAKSI</div>
            <div id="rcTrx" class="font-mono-code text-sm font-bold text-white break-all">TRX000000000000</div>
            <div id="rcWaktu" class="text-[11px] text-neutral-400 break-words">-</div>
          </div>

          <div class="space-y-2 font-mono-code text-[11px]">
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">Produk</span>
              <span id="rcProduk" class="text-white font-bold text-right min-w-0 break-words">-</span>
            </div>
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">Operator</span>
              <span id="rcJenis" class="text-neutral-200 text-right min-w-0 break-words">-</span>
            </div>
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">Kode Wilayah</span>
              <span id="rcWilayah" class="text-[#38b76d] font-bold text-right min-w-0 break-words">-</span>
            </div>
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">No. Tujuan</span>
              <span id="rcTujuan" class="text-white font-bold text-right min-w-0 break-all">-</span>
            </div>
            <div id="rcTokenRow" class="hidden flex-col gap-1 bg-[#e7a725]/10 border border-[#e7a725]/30 rounded-xl p-2">
              <span class="text-[10px] uppercase tracking-wider text-[#e7a725]">Token PLN</span>
              <span id="rcToken" class="text-xs font-extrabold text-[#e7a725] break-all">-</span>
            </div>
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">Jumlah</span>
              <span id="rcQty" class="text-neutral-200 text-right shrink-0">1</span>
            </div>
            <div class="flex items-start justify-between gap-3">
              <span class="text-neutral-400 shrink-0">Status</span>
              <span id="rcStatus" class="text-[#e7a725] font-bold text-right shrink-0">PENDING</span>
            </div>
          </div>

          <div class="border-t border-dashed border-white/15 pt-2.5 flex items-center justify-between gap-2">
            <span class="text-[11px] font-bold uppercase text-neutral-300 shrink-0">Total Bayar</span>
            <span id="rcTotal" class="font-mono-code text-base font-extrabold text-[#e7a725] text-right break-all">Rp 0</span>
          </div>
        </div>
      </div>

      <p id="shareStatusText" class="text-[11px] text-neutral-400 min-h-[16px] break-words"></p>

      <div class="flex flex-wrap items-center justify-end gap-2">
        <a
          href="https://www.google.com"
          target="_blank"
          rel="noopener noreferrer"
          class="bg-white/10 hover:bg-white/15 text-xs font-semibold px-3.5 py-2 rounded-xl transition"
        >
          Buka Google
        </a>
        <button
          type="button"
          id="btnSharePng"
          onclick="shareReceiptPng()"
          class="bg-[#1b7340] hover:bg-[#228c4e] active:scale-95 text-white text-xs font-bold px-4 py-2 rounded-xl transition"
        >
          Share / Unduh PNG
        </button>
      </div>
    </div>
  </div>

  <script>
    let currentReceiptData = null;

    function formatRp(num) {
      const n = Number.isFinite(num) ? Math.trunc(num) : 0;
      return 'Rp ' + n.toLocaleString('id-ID');
    }

    function applyLogoState(imgId, fallbackId, loaded) {
      const img = document.getElementById(imgId);
      const fallback = document.getElementById(fallbackId);
      if (loaded && img && img.naturalWidth > 0) {
        img.classList.remove('hidden');
        if (fallback) fallback.classList.add('hidden');
      } else {
        if (img) img.classList.add('hidden');
        if (fallback) fallback.classList.remove('hidden');
      }
    }

    function handleHeaderLogoLoad() {
      applyLogoState('headerLogoImg', 'headerFallbackLogo', true);
    }

    function handleHeaderLogoError() {
      applyLogoState('headerLogoImg', 'headerFallbackLogo', false);
    }

    function handleReceiptLogoLoad() {
      applyLogoState('rcLogoImg', 'rcFallbackLogo', true);
    }

    function handleReceiptLogoError() {
      applyLogoState('rcLogoImg', 'rcFallbackLogo', false);
    }

    function syncSelectedProduct() {
      const sel = document.getElementById('produk_id');
      const kodeEl = document.getElementById('infoKode');
      const wilEl = document.getElementById('infoWilayah');
      if (!sel || !sel.selectedOptions.length) return;

      const opt = sel.selectedOptions[0];
      if (kodeEl) kodeEl.textContent = opt.dataset.kode || '-';
      if (wilEl) wilEl.textContent = opt.dataset.wilayah || 'Nasional';
      recalcOrder();
    }

    function recalcOrder() {
      const sel = document.getElementById('produk_id');
      const qtyEl = document.getElementById('qty');
      if (!sel || !sel.selectedOptions.length || !qtyEl) return;

      const opt = sel.selectedOptions[0];
      const harga = parseInt(opt.dataset.harga || '0', 10) || 0;
      const qty = Math.max(1, parseInt(qtyEl.value || '1', 10) || 1);
      const totalBayar = harga * qty;

      const elTotal = document.getElementById('calcTotal');
      if (elTotal) elTotal.textContent = formatRp(totalBayar);
    }

    function buildPoliteMessage(d) {
      const tokenPart = d && d.token ? ` Token PLN: ${d.token}.` : '';
      return `Halo Kak, terima kasih sudah order di HalimPay. Transaksi ${d.trx} sedang kami proses ya.${tokenPart}`;
    }

    function openReceiptModal(data) {
      currentReceiptData = {
        trx: data.trx || 'TRX000000000000',
        produk: data.produk || '-',
        jenis: data.jenis || '-',
        wilayah: data.wilayah || 'Nasional',
        tujuan: data.tujuan || '-',
        token: data.token || '',
        qty: data.qty || '1',
        total: data.total || 'Rp 0',
        status: data.status || 'PENDING',
        waktu: data.waktu || '-'
      };

      document.getElementById('rcTrx').textContent = currentReceiptData.trx;
      document.getElementById('rcWaktu').textContent = currentReceiptData.waktu;
      document.getElementById('rcProduk').textContent = currentReceiptData.produk;
      document.getElementById('rcJenis').textContent = currentReceiptData.jenis;
      document.getElementById('rcWilayah').textContent = currentReceiptData.wilayah;
      document.getElementById('rcTujuan').textContent = currentReceiptData.tujuan;
      document.getElementById('rcQty').textContent = currentReceiptData.qty;
      document.getElementById('rcStatus').textContent = currentReceiptData.status;
      document.getElementById('rcTotal').textContent = currentReceiptData.total;
      document.getElementById('shareStatusText').textContent = '';

      const tokenRow = document.getElementById('rcTokenRow');
      const tokenVal = document.getElementById('rcToken');
      if (tokenRow && tokenVal) {
        if (currentReceiptData.token) {
          tokenVal.textContent = currentReceiptData.token;
          tokenRow.classList.remove('hidden');
          tokenRow.classList.add('flex');
        } else {
          tokenVal.textContent = '-';
          tokenRow.classList.add('hidden');
          tokenRow.classList.remove('flex');
        }
      }

      const img = document.getElementById('rcLogoImg');
      if (img) {
        if (img.complete && img.naturalWidth > 0) {
          handleReceiptLogoLoad();
        } else {
          img.classList.remove('hidden');
          img.src = 'a88.png?v=' + Date.now();
        }
      }

      const modal = document.getElementById('receiptModal');
      modal.classList.remove('hidden');
      modal.classList.add('flex');
    }

    function closeReceiptModal() {
      const modal = document.getElementById('receiptModal');
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }

    async function renderReceiptToBlob() {
      const captureEl = document.getElementById('receiptCapture');
      if (typeof window.html2canvas === 'function' && captureEl) {
        const rect = captureEl.getBoundingClientRect();
        const canvas = await window.html2canvas(captureEl, {
          backgroundColor: '#040404',
          scale: 2,
          width: Math.ceil(rect.width),
          height: Math.ceil(rect.height),
          windowWidth: Math.max(document.documentElement.clientWidth, Math.ceil(rect.width)),
          windowHeight: Math.max(document.documentElement.clientHeight, Math.ceil(rect.height)),
          useCORS: true,
          allowTaint: false
        });
        return await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
      }

      const d = currentReceiptData || {};
      const hasToken = Boolean(d.token);
      const canvas = document.createElement('canvas');
      canvas.width = 680;
      canvas.height = hasToken ? 685 : 630;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#040404';
      ctx.fillRect(0, 0, canvas.width, canvas.height);

      ctx.strokeStyle = '#1b7340';
      ctx.lineWidth = 3;
      ctx.strokeRect(16, 16, canvas.width - 32, canvas.height - 32);

      const logoImg = new Image();
      logoImg.crossOrigin = 'anonymous';
      await new Promise((resolve) => {
        logoImg.onload = resolve;
        logoImg.onerror = resolve;
        logoImg.src = 'a88.png';
      });
      if (logoImg.complete && logoImg.naturalWidth > 0) {
        ctx.drawImage(logoImg, (canvas.width - 80) / 2, 28, 80, 80);
      }

      ctx.fillStyle = '#ffffff';
      ctx.font = 'bold 22px monospace';
      ctx.textAlign = 'center';
      ctx.fillText('HalimPay', canvas.width / 2, 136);
      ctx.textAlign = 'left';

      ctx.fillStyle = '#38b76d';
      ctx.font = 'bold 16px monospace';
      ctx.fillText('BUKTI TRANSAKSI', 40, 174);

      ctx.fillStyle = '#ffffff';
      ctx.font = 'bold 22px monospace';
      ctx.fillText(String(d.trx || ''), 40, 202);

      ctx.fillStyle = '#9ca3af';
      ctx.font = '14px monospace';
      ctx.fillText(String(d.waktu || ''), 40, 226);

      ctx.fillStyle = '#e5e7eb';
      ctx.font = '17px monospace';
      const lines = [
        `Produk       : ${d.produk || '-'}`,
        `Operator     : ${d.jenis || '-'}`,
        `Kode Wilayah : ${d.wilayah || '-'}`,
        `No. Tujuan   : ${d.tujuan || '-'}`
      ];
      if (hasToken) {
        lines.push(`Token PLN    : ${d.token}`);
      }
      lines.push(
        `Jumlah       : ${d.qty || '1'}`,
        `Status       : ${d.status || 'PENDING'}`,
        `Total Bayar  : ${d.total || 'Rp 0'}`
      );
      lines.forEach((line, idx) => {
        ctx.fillStyle = line.startsWith('Token PLN') ? '#e7a725' : '#e5e7eb';
        ctx.fillText(line, 40, 268 + idx * 42);
      });

      return await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
    }

    async function shareReceiptPng() {
      const statusEl = document.getElementById('shareStatusText');
      const btn = document.getElementById('btnSharePng');
      if (!currentReceiptData) return;

      try {
        if (btn) btn.disabled = true;
        if (statusEl) statusEl.textContent = 'Menyiapkan gambar PNG struk...';

        const blob = await renderReceiptToBlob();
        if (!blob) throw new Error('Gagal membuat file PNG.');

        const fileName = `${currentReceiptData.trx}.png`;
        const file = new File([blob], fileName, { type: 'image/png' });
        const politeText = buildPoliteMessage(currentReceiptData);

        if (navigator.canShare && navigator.canShare({ files: [file] })) {
          await navigator.share({
            title: `Struk ${currentReceiptData.trx}`,
            text: politeText,
            files: [file]
          });
          if (statusEl) statusEl.textContent = 'Struk PNG berhasil dibagikan.';
          return;
        }

        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 4000);

        if (statusEl) statusEl.textContent = `File ${fileName} berhasil diunduh.`;
      } catch (err) {
        if (statusEl) statusEl.textContent = err && err.message ? err.message : 'Gagal membagikan PNG.';
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    document.addEventListener('DOMContentLoaded', () => {
      syncSelectedProduct();

      const headerImg = document.getElementById('headerLogoImg');
      if (headerImg && headerImg.complete) {
        applyLogoState('headerLogoImg', 'headerFallbackLogo', headerImg.naturalWidth > 0);
      }

      const rcImg = document.getElementById('rcLogoImg');
      if (rcImg && rcImg.complete) {
        applyLogoState('rcLogoImg', 'rcFallbackLogo', rcImg.naturalWidth > 0);
      }
    });
  </script>
</body>
</html>
