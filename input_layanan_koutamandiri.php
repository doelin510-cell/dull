<?php
// input_layanan_koutamandiri.php - Input & Kelola Produk (Tabel: layanan_koutamandiri)

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/db_config.php';

function km_csrf_token()
{
    if (empty($_SESSION['km_csrf_token']) || !is_string($_SESSION['km_csrf_token'])) {
        $_SESSION['km_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['km_csrf_token'];
}

function km_verify_csrf($token)
{
    $sessionToken = isset($_SESSION['km_csrf_token']) ? $_SESSION['km_csrf_token'] : '';
    return is_string($sessionToken)
        && $sessionToken !== ''
        && is_string($token)
        && hash_equals($sessionToken, $token);
}

function km_slug_code($name)
{
    $slug = strtolower(trim((string) $name));
    $slug = preg_replace('/[^a-z0-9]+/', '_', $slug);
    $slug = trim((string) $slug, '_');
    return ($slug !== '' ? $slug : 'produk') . '_' . substr(bin2hex(random_bytes(2)), 0, 4);
}

function km_parse_price($raw)
{
    if ($raw === null) {
        return 0;
    }
    $digits = preg_replace('/[^0-9]/', '', (string) $raw);
    return ($digits !== null && $digits !== '') ? (int) $digits : 0;
}

function km_format_rupiah($amount)
{
    return 'Rp ' . number_format((int) $amount, 0, ',', '.');
}

function km_has_column(PDO $pdo, $table, $column)
{
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $table);
    $safeCol = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $column);
    if (empty($safeTable) || empty($safeCol)) {
        return false;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeCol}'");
    return (bool) ($stmt && $stmt->fetch(PDO::FETCH_ASSOC));
}

function km_ensure_table(PDO $pdo)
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

    if (!km_has_column($pdo, 'layanan_koutamandiri', 'jenis')) {
        $pdo->exec("ALTER TABLE layanan_koutamandiri ADD COLUMN jenis VARCHAR(60) NOT NULL DEFAULT 'XL' AFTER kategori");
    }

    if (!km_has_column($pdo, 'layanan_koutamandiri', 'harga')) {
        $pdo->exec("ALTER TABLE layanan_koutamandiri ADD COLUMN harga INT UNSIGNED NOT NULL DEFAULT 0 AFTER jenis");
    }

    if (!km_has_column($pdo, 'layanan_koutamandiri', 'harga_modal')) {
        $pdo->exec("ALTER TABLE layanan_koutamandiri ADD COLUMN harga_modal INT UNSIGNED NOT NULL DEFAULT 0 AFTER harga");
    }
}

function km_save_produk(PDO $pdo, array $post)
{
    $id = isset($post['id']) ? (int) $post['id'] : 0;
    $nama = isset($post['nama_produk']) ? trim((string) $post['nama_produk']) : '';
    $wilayah = isset($post['keterangan_wilayah']) ? trim((string) $post['keterangan_wilayah']) : '';
    $harga = km_parse_price(isset($post['harga']) ? $post['harga'] : 0);
    $hargaModal = km_parse_price(isset($post['harga_modal']) ? $post['harga_modal'] : 0);

    $kategori = isset($post['kategori']) ? trim((string) $post['kategori']) : 'Paket Data';
    if ($kategori === '') {
        $kategori = 'Paket Data';
    }

    $jenis = isset($post['jenis']) ? trim((string) $post['jenis']) : 'XL';
    if ($jenis === '') {
        $jenis = 'XL';
    }

    if ($nama === '') {
        throw new RuntimeException('Nama produk wajib diisi.');
    }

    if ($id > 0) {
        $stmt = $pdo->prepare("
            UPDATE layanan_koutamandiri
            SET nama_layanan = :nama,
                kategori = :kategori,
                jenis = :jenis,
                harga = :harga,
                harga_modal = :harga_modal,
                keterangan = :keterangan
            WHERE id = :id
        ");
        $stmt->execute([
            ':nama' => $nama,
            ':kategori' => $kategori,
            ':jenis' => $jenis,
            ':harga' => $harga,
            ':harga_modal' => $hargaModal,
            ':keterangan' => $wilayah,
            ':id' => $id,
        ]);
        return 'Produk berhasil diperbarui.';
    }

    $kode = km_slug_code($nama);
    $stmt = $pdo->prepare("
        INSERT INTO layanan_koutamandiri
            (kode_layanan, nama_layanan, kategori, jenis, harga, harga_modal, status, keterangan)
        VALUES
            (:kode, :nama, :kategori, :jenis, :harga, :harga_modal, 'aktif', :keterangan)
    ");
    $stmt->execute([
        ':kode' => $kode,
        ':nama' => $nama,
        ':kategori' => $kategori,
        ':jenis' => $jenis,
        ':harga' => $harga,
        ':harga_modal' => $hargaModal,
        ':keterangan' => $wilayah,
    ]);

    return 'Produk baru berhasil ditambahkan.';
}

function km_delete_produk(PDO $pdo, $id)
{
    $cleanId = (int) $id;
    if ($cleanId <= 0) {
        return 'ID produk tidak valid.';
    }
    $stmt = $pdo->prepare("DELETE FROM layanan_koutamandiri WHERE id = :id");
    $stmt->execute([':id' => $cleanId]);
    return 'Produk berhasil dihapus.';
}

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function km_merge_options(array $defaults, array $rows, $column)
{
    $map = [];
    foreach ($defaults as $item) {
        $map[strtolower($item)] = $item;
    }
    foreach ($rows as $row) {
        $val = isset($row[$column]) ? trim((string) $row[$column]) : '';
        if ($val !== '') {
            $key = strtolower($val);
            if (!isset($map[$key])) {
                $map[$key] = $val;
            }
        }
    }
    return array_values($map);
}

function km_order_url(array $row)
{
    $query = http_build_query([
        'produk_id' => isset($row['id']) ? (int) $row['id'] : 0,
        'kode' => isset($row['kode_layanan']) ? (string) $row['kode_layanan'] : '',
    ]);
    return 'orderan88.php?' . $query;
}

$flashMsg = '';
$flashType = 'ok';
$rows = [];
$editRow = null;

if (empty($dbReady) || !($pdo instanceof PDO)) {
    $flashType = 'err';
    $flashMsg = 'Koneksi database tidak tersedia.';
} else {
    try {
        km_ensure_table($pdo);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postedToken = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
            if (!km_verify_csrf($postedToken)) {
                throw new RuntimeException('Token keamanan tidak valid. Silakan muat ulang halaman.');
            }

            $act = isset($_POST['action']) ? (string) $_POST['action'] : '';
            if ($act === 'save_produk') {
                $flashMsg = km_save_produk($pdo, $_POST);
                $flashType = 'ok';
            } elseif ($act === 'delete_produk') {
                $deleteId = isset($_POST['id']) ? (int) $_POST['id'] : 0;
                $flashMsg = km_delete_produk($pdo, $deleteId);
                $flashType = 'ok';
            }
        }

        $editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        if ($editId > 0) {
            $eStmt = $pdo->prepare("SELECT * FROM layanan_koutamandiri WHERE id = :id LIMIT 1");
            $eStmt->execute([':id' => $editId]);
            $found = $eStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($found)) {
                $editRow = $found;
            }
        }

        $fetched = $pdo
            ->query("SELECT * FROM layanan_koutamandiri ORDER BY id DESC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $rows = is_array($fetched) ? $fetched : [];
    } catch (Throwable $e) {
        $flashType = 'err';
        $flashMsg = $e->getMessage();
    }
}

$csrfToken = km_csrf_token();
$isEditing = is_array($editRow);

$categories = km_merge_options(
    ['Pulsa', 'Paket Data', 'Agen Kuota', 'Voucher', 'E-Wallet'],
    $rows,
    'kategori'
);

$jenisList = km_merge_options(
    ['XL', 'Tri', 'Telkomsel', 'Indosat', 'Smartfren'],
    $rows,
    'jenis'
);

$selectedCategory = isset($editRow['kategori']) ? (string) $editRow['kategori'] : 'Paket Data';
$selectedJenis = isset($editRow['jenis']) ? (string) $editRow['jenis'] : 'XL';
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Kelola Produk — HalimPay</title>
  <script src="https://cdn.tailwindcss.com"></script>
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
  </style>
</head>
<body class="antialiased min-h-screen bg-[#040404] text-neutral-100 py-5 px-3.5 sm:py-6 sm:px-6 md:px-8">
  <div class="max-w-5xl mx-auto space-y-5 sm:space-y-6">

    <!-- Header -->
    <header class="bg-[#0b0e0c] border border-[#1b7340]/40 rounded-2xl p-4 sm:p-5 md:px-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
      <div class="flex items-center gap-3 min-w-0">
        <img
          id="headerLogoImg"
          src="a88.png"
          alt="Logo HalimPay"
          class="w-11 h-11 sm:w-12 sm:h-12 object-contain shrink-0"
          onload="handleHeaderLogoLoad()"
          onerror="handleHeaderLogoError()"
        >
        <svg
          id="headerFallbackLogo"
          viewBox="0 0 56 56"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
          class="hidden w-11 h-11 sm:w-12 sm:h-12 shrink-0"
          aria-hidden="true"
        >
          <rect x="6" y="12" width="44" height="32" rx="7" stroke="#38b76d" stroke-width="3"/>
          <path d="M6 22H50" stroke="#38b76d" stroke-width="2.8"/>
          <circle cx="39" cy="33" r="3.6" fill="#e7a725"/>
        </svg>

        <div class="min-w-0">
          <div class="flex items-center gap-2 flex-wrap">
            <span class="font-mono-code text-base sm:text-lg font-extrabold tracking-wide text-white">
              HalimPay
            </span>
            <span class="text-[10px] font-mono-code uppercase px-2 py-0.5 rounded-md bg-[#1b7340]/20 text-[#38b76d] border border-[#1b7340]/40">
              layanan_koutamandiri
            </span>
          </div>
          <h1 class="text-sm sm:text-base font-bold text-neutral-200 mt-0.5 truncate">
            Kelola Produk, Wilayah &amp; <span class="text-[#e7a725]">Harga</span>
          </h1>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <a
          href="orderan88.php"
          class="inline-flex items-center justify-center bg-[#e7a725]/15 hover:bg-[#e7a725]/25 text-[#e7a725] border border-[#e7a725]/35 text-xs font-bold px-3.5 py-2 rounded-xl transition"
        >
          Buka Orderan88
        </a>

        <?php if ($isEditing): ?>
          <a
            href="input_layanan_koutamandiri.php"
            class="inline-flex items-center justify-center bg-white/10 hover:bg-white/15 border border-white/10 text-neutral-100 text-xs font-semibold px-3.5 py-2 rounded-xl transition"
          >
            + Input Baru
          </a>
        <?php endif; ?>
      </div>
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

    <!-- Form Input -->
    <section class="bg-[#0b0e0c] border border-white/10 rounded-2xl p-4 sm:p-6">
      <h2 class="text-sm font-bold text-[#e7a725] uppercase tracking-wider mb-4">
        <?= $isEditing ? 'Edit Produk #' . (int) $editRow['id'] : 'Tambah Produk' ?>
      </h2>

      <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-4 items-end">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="save_produk">
        <input type="hidden" name="id" value="<?= isset($editRow['id']) ? (int) $editRow['id'] : 0 ?>">

        <div class="lg:col-span-3">
          <label for="nama_produk" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Nama Produk *
          </label>
          <input
            id="nama_produk"
            type="text"
            name="nama_produk"
            required
            placeholder="Contoh: Freedom Lokal Mini 2,5 GB"
            value="<?= e(isset($editRow['nama_layanan']) ? $editRow['nama_layanan'] : '') ?>"
            class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
        </div>

        <div class="lg:col-span-3">
          <label for="keterangan_wilayah" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Keterangan Wilayah
          </label>
          <input
            id="keterangan_wilayah"
            type="text"
            name="keterangan_wilayah"
            placeholder="5 Hari • Jabodetabek"
            value="<?= e(isset($editRow['keterangan']) ? $editRow['keterangan'] : '') ?>"
            class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
        </div>

        <div class="lg:col-span-2">
          <label for="harga_modal" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Harga Modal
          </label>
          <input
            id="harga_modal"
            type="number"
            name="harga_modal"
            min="0"
            step="1"
            placeholder="14000"
            value="<?= isset($editRow['harga_modal']) ? (int) $editRow['harga_modal'] : 0 ?>"
            class="w-full font-mono-code text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
        </div>

        <div class="lg:col-span-2">
          <label for="harga" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Harga Jual *
          </label>
          <input
            id="harga"
            type="number"
            name="harga"
            min="0"
            step="1"
            required
            placeholder="15399"
            value="<?= isset($editRow['harga']) ? (int) $editRow['harga'] : 0 ?>"
            class="w-full font-mono-code text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
        </div>

        <div class="lg:col-span-1">
          <label for="kategori" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Kategori
          </label>
          <select
            id="kategori"
            name="kategori"
            class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-2.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
            <?php foreach ($categories as $cat): ?>
              <option value="<?= e($cat) ?>" <?= strcasecmp($selectedCategory, $cat) === 0 ? 'selected' : '' ?>>
                <?= e($cat) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="lg:col-span-1">
          <label for="jenis" class="block text-[11px] font-semibold text-neutral-400 uppercase tracking-wider mb-1.5">
            Jenis
          </label>
          <select
            id="jenis"
            name="jenis"
            class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-2.5 py-2.5 focus:outline-none focus:border-[#1f8349]"
          >
            <?php foreach ($jenisList as $jns): ?>
              <option value="<?= e($jns) ?>" <?= strcasecmp($selectedJenis, $jns) === 0 ? 'selected' : '' ?>>
                <?= e($jns) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="sm:col-span-2 lg:col-span-12 flex items-center gap-2.5 pt-1">
          <button
            type="submit"
            class="bg-[#1b7340] hover:bg-[#228c4e] active:scale-95 transition text-white text-xs font-bold px-5 py-2.5 rounded-xl"
          >
            <?= $isEditing ? 'Update Produk' : 'Simpan Produk' ?>
          </button>

          <?php if ($isEditing): ?>
            <a href="input_layanan_koutamandiri.php" class="bg-white/10 hover:bg-white/15 text-xs font-semibold px-4 py-2.5 rounded-xl transition">
              Batal
            </a>
          <?php endif; ?>
        </div>
      </form>
    </section>

    <!-- Pencarian, Filter Kategori & Jenis + Box Produk -->
    <section class="bg-[#0b0e0c] border border-white/10 rounded-2xl p-4 sm:p-6 space-y-5">
      <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
        <h2 class="text-sm font-bold text-white uppercase tracking-wider">
          Daftar Produk <span id="visibleCount" class="font-mono-code text-[#e7a725]">(<?= count($rows) ?>)</span>
        </h2>

        <div class="w-full md:w-72">
          <input
            id="searchInput"
            type="search"
            placeholder="Cari nama produk, wilayah, atau harga..."
            oninput="filterBoxes()"
            class="w-full text-sm text-white bg-[#040404] border border-white/15 rounded-xl px-3.5 py-2 focus:outline-none focus:border-[#1f8349]"
          >
        </div>
      </div>

      <!-- Filter Kategori -->
      <div class="space-y-2">
        <span class="block text-[10px] font-semibold uppercase tracking-wider text-neutral-400">
          Filter Kategori
        </span>
        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            data-cat="ALL"
            onclick="setCategoryFilter('ALL')"
            class="cat-btn px-3 py-1.5 rounded-xl text-xs font-bold border transition bg-[#1b7340] text-white border-[#1b7340]"
          >
            Semua
          </button>
          <?php foreach ($categories as $cat): ?>
            <button
              type="button"
              data-cat="<?= e(strtolower($cat)) ?>"
              onclick="setCategoryFilter(this.dataset.cat)"
              class="cat-btn px-3 py-1.5 rounded-xl text-xs font-semibold border transition bg-[#040404] text-neutral-300 border-white/15 hover:border-white/30"
            >
              <?= e($cat) ?>
            </button>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Filter Jenis / Operator -->
      <div class="space-y-2">
        <span class="block text-[10px] font-semibold uppercase tracking-wider text-neutral-400">
          Filter Jenis / Operator
        </span>
        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            data-jenis="ALL"
            onclick="setJenisFilter('ALL')"
            class="jenis-btn px-3 py-1.5 rounded-xl text-xs font-bold border transition bg-[#e7a725] text-black border-[#e7a725]"
          >
            Semua Jenis
          </button>
          <?php foreach ($jenisList as $jns): ?>
            <button
              type="button"
              data-jenis="<?= e(strtolower($jns)) ?>"
              onclick="setJenisFilter(this.dataset.jenis)"
              class="jenis-btn px-3 py-1.5 rounded-xl text-xs font-semibold border transition bg-[#040404] text-neutral-300 border-white/15 hover:border-white/30"
            >
              <?= e($jns) ?>
            </button>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Box-Box Produk -->
      <?php if (empty($rows)): ?>
        <div class="bg-[#040404] border border-white/10 rounded-2xl p-6 text-center text-xs text-neutral-400">
          Belum ada data produk di tabel <b>layanan_koutamandiri</b>.
        </div>
      <?php else: ?>
        <div id="productGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          <?php foreach ($rows as $r): ?>
            <?php
              $prodName = isset($r['nama_layanan']) ? (string) $r['nama_layanan'] : '';
              $prodDesc = isset($r['keterangan']) ? (string) $r['keterangan'] : '';
              $prodCat = isset($r['kategori']) ? (string) $r['kategori'] : 'Paket Data';
              $prodJenis = isset($r['jenis']) ? (string) $r['jenis'] : 'XL';
              $prodPrice = isset($r['harga']) ? (int) $r['harga'] : 0;
              $prodModal = isset($r['harga_modal']) ? (int) $r['harga_modal'] : 0;
              $searchBlob = strtolower($prodName . ' ' . $prodDesc . ' ' . $prodCat . ' ' . $prodJenis . ' ' . $prodPrice . ' ' . $prodModal);
              $orderHref = km_order_url($r);
            ?>
            <article
              class="product-box bg-[#040404] border border-white/10 hover:border-[#1b7340]/60 rounded-2xl p-4 flex flex-col justify-between gap-4 transition"
              data-cat="<?= e(strtolower($prodCat)) ?>"
              data-jenis="<?= e(strtolower($prodJenis)) ?>"
              data-search="<?= e($searchBlob) ?>"
            >
              <div class="space-y-2.5">
                <div class="flex items-center justify-between gap-2">
                  <div class="flex items-center gap-1.5 flex-wrap">
                    <span class="text-[10px] font-mono-code uppercase px-2 py-0.5 rounded bg-[#1b7340]/20 text-[#38b76d] border border-[#1b7340]/30">
                      <?= e($prodCat) ?>
                    </span>
                    <span class="text-[10px] font-mono-code uppercase px-2 py-0.5 rounded bg-white/10 text-neutral-200">
                      <?= e($prodJenis) ?>
                    </span>
                  </div>
                </div>

                <h3 class="text-sm font-bold text-white leading-snug">
                  <?= e($prodName) ?>
                </h3>

                <p class="text-xs text-neutral-400 leading-relaxed">
                  <?= $prodDesc !== '' ? e($prodDesc) : 'Wilayah / keterangan belum diisi' ?>
                </p>

                <div class="grid grid-cols-2 gap-2 pt-1">
                  <div class="bg-[#0b0e0c] border border-white/10 rounded-xl px-2.5 py-2">
                    <span class="block text-[10px] uppercase tracking-wider text-neutral-400">Modal</span>
                    <span class="font-mono-code text-xs font-bold text-neutral-200">
                      <?= e(km_format_rupiah($prodModal)) ?>
                    </span>
                  </div>

                  <div class="bg-[#0b0e0c] border border-[#e7a725]/25 rounded-xl px-2.5 py-2">
                    <span class="block text-[10px] uppercase tracking-wider text-neutral-400">Harga Jual</span>
                    <span class="font-mono-code text-xs font-bold text-[#e7a725]">
                      <?= e(km_format_rupiah($prodPrice)) ?>
                    </span>
                  </div>
                </div>
              </div>

              <div class="flex items-center justify-between gap-1.5 pt-2.5 border-t border-white/10">
                <a
                  href="<?= e($orderHref) ?>"
                  class="bg-[#e7a725] hover:bg-[#f2b535] active:scale-95 text-black text-xs font-bold px-3 py-1.5 rounded-lg transition"
                >
                  Pesan
                </a>

                <div class="flex items-center gap-1.5">
                  <a
                    href="input_layanan_koutamandiri.php?edit=<?= (int) $r['id'] ?>"
                    class="bg-white/10 hover:bg-white/15 text-xs font-semibold px-3 py-1.5 rounded-lg transition"
                  >
                    Edit
                  </a>

                  <form method="POST" onsubmit="return confirm('Hapus produk ini?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="delete_produk">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <button
                      type="submit"
                      class="bg-rose-950/70 hover:bg-rose-900/80 text-rose-200 border border-rose-500/30 text-xs font-semibold px-3 py-1.5 rounded-lg transition"
                    >
                      Hapus
                    </button>
                  </form>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>

        <div id="emptyFilterState" class="hidden bg-[#040404] border border-white/10 rounded-2xl p-6 text-center text-xs text-neutral-400">
          Tidak ada produk yang cocok dengan pencarian atau filter kategori/jenis.
        </div>
      <?php endif; ?>
    </section>

  </div>

  <script>
    let activeCat = 'ALL';
    let activeJenis = 'ALL';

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

    function setCategoryFilter(cat) {
      activeCat = cat || 'ALL';
      document.querySelectorAll('.cat-btn').forEach((btn) => {
        const selected = btn.dataset.cat === activeCat;
        btn.classList.toggle('bg-[#1b7340]', selected);
        btn.classList.toggle('text-white', selected);
        btn.classList.toggle('border-[#1b7340]', selected);
        btn.classList.toggle('font-bold', selected);

        btn.classList.toggle('bg-[#040404]', !selected);
        btn.classList.toggle('text-neutral-300', !selected);
        btn.classList.toggle('border-white/15', !selected);
        btn.classList.toggle('font-semibold', !selected);
      });
      filterBoxes();
    }

    function setJenisFilter(jenis) {
      activeJenis = jenis || 'ALL';
      document.querySelectorAll('.jenis-btn').forEach((btn) => {
        const selected = btn.dataset.jenis === activeJenis;
        btn.classList.toggle('bg-[#e7a725]', selected);
        btn.classList.toggle('text-black', selected);
        btn.classList.toggle('border-[#e7a725]', selected);
        btn.classList.toggle('font-bold', selected);

        btn.classList.toggle('bg-[#040404]', !selected);
        btn.classList.toggle('text-neutral-300', !selected);
        btn.classList.toggle('border-white/15', !selected);
        btn.classList.toggle('font-semibold', !selected);
      });
      filterBoxes();
    }

    function filterBoxes() {
      const searchEl = document.getElementById('searchInput');
      const query = (searchEl ? searchEl.value : '').trim().toLowerCase();
      const boxes = document.querySelectorAll('.product-box');
      const emptyState = document.getElementById('emptyFilterState');
      const countEl = document.getElementById('visibleCount');

      let visible = 0;
      boxes.forEach((box) => {
        const boxCat = (box.dataset.cat || '').toLowerCase();
        const boxJenis = (box.dataset.jenis || '').toLowerCase();
        const boxSearch = (box.dataset.search || '').toLowerCase();

        const matchCat = activeCat === 'ALL' || boxCat === activeCat;
        const matchJenis = activeJenis === 'ALL' || boxJenis === activeJenis;
        const matchText = query === '' || boxSearch.includes(query);
        const show = matchCat && matchJenis && matchText;

        box.classList.toggle('hidden', !show);
        if (show) visible++;
      });

      if (countEl) countEl.textContent = '(' + visible + ')';
      if (emptyState) emptyState.classList.toggle('hidden', visible > 0 || boxes.length === 0);
    }

    document.addEventListener('DOMContentLoaded', () => {
      const headerImg = document.getElementById('headerLogoImg');
      if (headerImg && headerImg.complete) {
        applyLogoState('headerLogoImg', 'headerFallbackLogo', headerImg.naturalWidth > 0);
      }
    });
  </script>
</body>
</html>
