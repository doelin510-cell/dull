<?php
// produk.php - Halaman Produk / Service HalimPay (Terhubung ke produk_core.php)
require_once __DIR__ . '/produk_core.php';

// Helper khusus mutasi produk (Update / Toggle Status / Hapus)
function updateProductInDb(PDO $pdo, $sku, array $input, $effectiveGlobalMargin = 0, $globalMarginEnabled = true)
{
    $sku = trim((string)$sku);
    if ($sku === '') return ['ok' => false, 'message' => 'SKU produk tidak valid.'];

    $name       = trim((string)($input['name'] ?? ''));
    $catKey     = strtolower(trim((string)($input['cat_key'] ?? 'pulsa')));
    $brand      = trim((string)($input['brand'] ?? ''));
    $sellerName = trim((string)($input['seller_name'] ?? ''));
    $typeVal    = trim((string)($input['type'] ?? 'Umum')) ?: 'Umum';
    $desc       = trim((string)($input['desc'] ?? ''));
    $basePrice  = max(0, (int)preg_replace('/\D/', '', (string)($input['base_price'] ?? 0)));
    $statusVal  = strtolower(trim((string)($input['status'] ?? 'active')));

    $rawAdminMargin = isset($input['admin_margin']) ? trim((string)$input['admin_margin']) : '';
    $customMargin   = ($rawAdminMargin !== '') ? (int)preg_replace('/[^-\d]/', '', $rawAdminMargin) : null;

    if ($name === '') return ['ok' => false, 'message' => 'Nama produk wajib diisi.'];
    if (!in_array($statusVal, ['active', 'inactive'], true)) $statusVal = 'active';

    $catRules  = loadCategoryMarginRules($pdo);
    $pricing   = computeProductPricing($basePrice, $effectiveGlobalMargin, $customMargin, $globalMarginEnabled, $catKey, $catRules);
    $sellPrice = $pricing['customer_after_admin'];
    $cols      = getTableColumnsMap($pdo, 'halimpay_products');

    $sets   = ['name = :name'];
    $params = [':name' => $name, ':sku' => $sku];

    if (isset($cols['cat_key']))      { $sets[] = 'cat_key = :cat_key';           $params[':cat_key'] = $catKey; }
    if (isset($cols['category_raw'])) { $sets[] = 'category_raw = :category_raw'; $params[':category_raw'] = $catKey; }
    if (isset($cols['brand']))        { $sets[] = 'brand = :brand';               $params[':brand'] = $brand; }
    if (isset($cols['seller_name']))  { $sets[] = 'seller_name = :seller_name';   $params[':seller_name'] = $sellerName; }
    if (isset($cols['type']))         { $sets[] = 'type = :type';                 $params[':type'] = $typeVal; }
    if (isset($cols['description']))  { $sets[] = 'description = :description';   $params[':description'] = $desc; }
    if (isset($cols['base_price']))   { $sets[] = 'base_price = :base_price';     $params[':base_price'] = $basePrice; }
    if (isset($cols['admin_margin'])) { $sets[] = 'admin_margin = :admin_margin'; $params[':admin_margin'] = $customMargin; }
    if (isset($cols['sell_price']))   { $sets[] = 'sell_price = :sell_price';     $params[':sell_price'] = $sellPrice; }
    if (isset($cols['price']))        { $sets[] = 'price = :price';               $params[':price'] = $sellPrice; }
    if (isset($cols['status']))       { $sets[] = 'status = :status';             $params[':status'] = $statusVal; }

    $stmt = $pdo->prepare("UPDATE halimpay_products SET " . implode(', ', $sets) . " WHERE sku = :sku LIMIT 1");
    $stmt->execute($params);

    return ['ok' => true, 'message' => "Produk {$sku} diperbarui (Harga Customer: Rp " . number_format($sellPrice, 0, ',', '.') . ")."];
}

function toggleProductStatusInDb(PDO $pdo, $sku, $newStatus)
{
    $sku       = trim((string)$sku);
    $statusVal = strtolower(trim((string)$newStatus)) === 'inactive' ? 'inactive' : 'active';
    if ($sku === '') return ['ok' => false, 'message' => 'SKU produk tidak valid.'];

    $cols = getTableColumnsMap($pdo, 'halimpay_products');
    if (!isset($cols['status'])) return ['ok' => false, 'message' => 'Kolom status tidak tersedia.'];

    $pdo->prepare("UPDATE halimpay_products SET status = :status WHERE sku = :sku LIMIT 1")
        ->execute([':status' => $statusVal, ':sku' => $sku]);

    return ['ok' => true, 'message' => "Status produk {$sku} diubah menjadi " . ($statusVal === 'active' ? 'AKTIF' : 'NONAKTIF') . "."];
}

function deleteProductFromDb(PDO $pdo, $sku)
{
    $sku = trim((string)$sku);
    if ($sku === '') return ['ok' => false, 'message' => 'SKU produk tidak valid.'];

    $stmt = $pdo->prepare("DELETE FROM halimpay_products WHERE sku = :sku LIMIT 1");
    $stmt->execute([':sku' => $sku]);

    if ($stmt->rowCount() < 1) {
        return ['ok' => false, 'message' => "Produk dengan SKU {$sku} tidak ditemukan."];
    }
    return ['ok' => true, 'message' => "Produk {$sku} berhasil dihapus."];
}

// Ambil parameter filter awal jika dibuka dari kategori.php?cat=pulsa
$initialCat  = isset($_GET['cat']) ? strtolower(trim((string)$_GET['cat'])) : 'all';
$actionAlert = null;

if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postedToken = (string)($_POST['csrf_token'] ?? '');
            $postAction  = trim((string)($_POST['product_action'] ?? ''));
            $targetSku   = trim((string)($_POST['sku'] ?? ''));
            $isAjaxPost  = (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1')
                || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

            if (!hash_equals($csrfToken, $postedToken)) {
                $actionAlert = ['type' => 'error', 'message' => 'Token keamanan sudah kedaluwarsa. Muat ulang halaman.'];
            } elseif ($postAction === 'update_product') {
                $res         = updateProductInDb($pdo, $targetSku, $_POST, $apiMargin, $globalMarginEnabled);
                $actionAlert = ['type' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']];
            } elseif ($postAction === 'toggle_status') {
                $res         = toggleProductStatusInDb($pdo, $targetSku, (string)($_POST['next_status'] ?? 'active'));
                $actionAlert = ['type' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']];
            } elseif ($postAction === 'delete_product') {
                $res         = deleteProductFromDb($pdo, $targetSku);
                $actionAlert = ['type' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']];
            }

            if ($isAjaxPost && is_array($actionAlert)) {
                $freshCatalog = loadCatalogData($pdo, $categoriesMeta, $operatorsMeta, $apiMargin, true, $globalMarginEnabled);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                echo json_encode([
                    'ok'                    => ($actionAlert['type'] === 'success'),
                    'message'               => $actionAlert['message'],
                    'items'                 => $freshCatalog,
                    'categories'            => $categoriesMeta,
                    'operators'             => $operatorsMeta,
                    'margin'                => (int)$apiMargin,
                    'global_margin_raw'     => (int)$globalMarginRaw,
                    'global_margin_enabled' => (bool)$globalMarginEnabled,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $catalogItems = loadCatalogData($pdo, $categoriesMeta, $operatorsMeta, $apiMargin, true, $globalMarginEnabled);
    } catch (Throwable $e) {
        $tableNotice = 'Database server sedang mengalami kendala saat memuat katalog.';
    }
}

if (isset($_GET['ajax_catalog']) && (string)$_GET['ajax_catalog'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode([
        'ok'                    => $dbReadyFlag && $tableNotice === '',
        'message'               => $tableNotice !== '' ? $tableNotice : 'Katalog diperbarui.',
        'margin'                => (int)$apiMargin,
        'global_margin_raw'     => (int)$globalMarginRaw,
        'global_margin_enabled' => (bool)$globalMarginEnabled,
        'total'                 => count($catalogItems),
        'items'                 => $catalogItems,
        'categories'            => $categoriesMeta,
        'operators'             => $operatorsMeta,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$initialOutageReason = !$dbReadyFlag
    ? 'Koneksi database/server sedang tidak tersedia.'
    : ($tableNotice !== '' ? $tableNotice : (empty($catalogItems) ? 'Katalog produk di server sedang kosong.' : ''));

renderAdminHeader('Produk / Service', 'produk', $logoFile, $currentUser, $apiMode, $modeLabel);
?>

<div id="syncAlertBox" class="hidden rounded-2xl px-4 py-3 text-xs font-bold border"></div>

<?php if (is_array($actionAlert)): ?>
  <div role="alert" class="rounded-2xl px-4 py-3 text-xs font-semibold border <?= $actionAlert['type'] === 'success' ? 'bg-emerald-50 border-emerald-300 text-emerald-900' : 'bg-rose-50 border-rose-300 text-rose-900' ?>">
    <?= htmlspecialchars((string)$actionAlert['message'], ENT_QUOTES, 'UTF-8') ?>
  </div>
<?php endif; ?>

<section class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 sm:gap-3">
  <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-emerald-500 p-3.5 sm:p-4 shadow-sm">
    <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Saldo Dompet</p>
    <p class="font-mono-num text-lg font-extrabold text-emerald-600 mt-0.5">Rp <?= number_format($walletBalance, 0, ',', '.') ?></p>
  </div>
  <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 <?= $globalMarginEnabled ? 'border-l-amber-500' : 'border-l-indigo-500' ?> p-3.5 sm:p-4 shadow-sm flex items-center justify-between gap-2">
    <div class="min-w-0">
      <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 truncate">Mode Margin Aktif</p>
      <p class="font-mono-num text-base font-extrabold <?= $globalMarginEnabled ? 'text-amber-600' : 'text-indigo-700' ?> mt-0.5 truncate">
        <?= $globalMarginEnabled ? 'GLOBAL (Rp ' . number_format($globalMarginRaw, 0, ',', '.') . ')' : 'KATEGORI BERTINGKAT' ?>
      </p>
    </div>
    <a href="margin_individu.php" class="px-2.5 py-1.5 rounded-lg text-[11px] font-bold border bg-slate-50 hover:bg-indigo-50 text-indigo-700 border-indigo-200 transition shrink-0">Ubah</a>
  </div>
  <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-sky-500 p-3.5 sm:p-4 shadow-sm flex items-center justify-between gap-2">
    <div class="min-w-0">
      <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 truncate">Produk Ditampilkan</p>
      <p id="catalogCountText" class="font-mono-num text-lg font-extrabold text-sky-600 mt-0.5"><?= count($catalogItems) ?> item</p>
    </div>
    <span class="font-mono-num text-[11px] font-bold px-2.5 py-1 rounded-lg shrink-0 <?= $dbReadyFlag ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200' ?>"><?= $dbReadyFlag ? 'DB OK' : 'DB ERR' ?></span>
  </div>
</section>

<section class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-5 shadow-sm space-y-4">
  <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
    <div class="min-w-0">
      <h2 class="text-base sm:text-lg font-extrabold text-slate-900 truncate">Filter Kategori &amp; Penyedia</h2>
      <p class="text-xs text-slate-500">Daftar diambil dari Pengaturan Produk (database).</p>
    </div>
    <input type="search" id="searchInput" oninput="onSearchOrFilterChange()" placeholder="Cari SKU, produk, deskripsi, seller, brand, atau tipe..." class="w-full sm:w-80 text-xs sm:text-sm font-medium bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5" />
  </div>

  <div id="catTabs" class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-2"></div>

  <div id="opFilterWrap" class="hidden pt-3 border-t border-slate-100">
    <div class="flex items-center justify-between mb-2">
      <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Filter Penyedia</span>
      <button type="button" id="resetOpBtn" onclick="setOperator('')" class="hidden text-xs font-bold text-emerald-700 hover:text-emerald-800">Semua Penyedia</button>
    </div>
    <div id="opPills" class="flex flex-wrap gap-2"></div>
  </div>

  <div id="typeFilterWrap" class="hidden pt-3 border-t border-slate-100">
    <div class="flex items-center justify-between mb-2">
      <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Filter Tipe / Kelompok Paket</span>
      <button type="button" id="resetTypeBtn" onclick="setTypeFilter('')" class="hidden text-xs font-bold text-emerald-700 hover:text-emerald-800">Semua Tipe</button>
    </div>
    <div id="typePills" class="flex flex-wrap gap-1.5"></div>
  </div>
</section>

<section class="bg-white rounded-2xl border border-slate-200/90 p-3.5 sm:p-5 shadow-sm space-y-4 w-full min-w-0">
  <div id="catalogOutageBanner" role="alert" class="<?= $initialOutageReason !== '' ? '' : 'hidden' ?> rounded-xl bg-amber-50 border border-amber-300 text-amber-950 px-3.5 py-3 text-xs leading-relaxed">
    <p class="font-extrabold">Gangguan / Katalog Server Tidak Tersedia</p>
    <p id="catalogOutageDesc" class="mt-0.5"><?= htmlspecialchars($initialOutageReason, ENT_QUOTES, 'UTF-8') ?></p>
  </div>

  <div class="flex flex-wrap items-center gap-2">
    <a href="pengaturanproduk.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-md text-xs font-bold bg-[#6f42c1] hover:bg-[#5d35a3] text-white transition">Kelola Kategori &amp; Operator</a>
    <a href="margin_individu.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-md text-xs font-bold bg-indigo-600 hover:bg-indigo-700 text-white transition">Atur Margin (Global / Kategori)</a>
    <button type="button" id="btnGetProduk" onclick="syncProductsByActiveCategory()" <?= $hasApiCreds ? '' : 'disabled' ?> class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-md text-xs font-bold transition <?= $hasApiCreds ? 'bg-[#198754] hover:bg-[#157347] text-white' : 'bg-slate-200 text-slate-400 cursor-not-allowed' ?>">Get Produk Semua (Prabayar)</button>
    <button type="button" id="toggleInactiveFilterBtn" onclick="toggleShowOnlyInactive()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-bold bg-[#dc3545] hover:bg-[#c82333] text-white transition"><span>●</span><span id="inactiveBtnLabel">Tampilkan Produk Nonaktif</span></button>
  </div>

  <div id="catalogGroupedContainer" class="space-y-6 w-full min-w-0"></div>

  <div id="paginationBar" class="pt-3 border-t border-slate-200 flex flex-col sm:flex-row sm:items-center sm:justify-end gap-3 text-xs text-slate-600">
    <span id="totalRowsLabel" class="font-semibold text-slate-700">Total 0</span>
    <select id="pageSizeSelect" onchange="onPageSizeChange()" class="border border-slate-300 rounded px-2 py-1 text-xs font-semibold bg-white text-slate-800 w-fit">
      <option value="10">10/page</option>
      <option value="20" selected>20/page</option>
      <option value="50">50/page</option>
      <option value="100">100/page</option>
    </select>
    <div id="pageButtonsWrap" class="flex flex-wrap items-center gap-1"></div>
  </div>
</section>

<!-- Modal Ubah Produk Satuan -->
<div id="editProductModal" class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-3 sm:p-4 overflow-hidden">
  <div class="bg-white border border-slate-200 w-full max-w-lg max-h-[88dvh] rounded-2xl shadow-2xl modal-appear flex flex-col overflow-hidden">
    <div class="flex items-center justify-between border-b border-slate-100 px-4 sm:px-5 py-3.5 shrink-0 bg-white">
      <div class="min-w-0">
        <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Ubah Produk Satuan</h3>
        <p id="editSkuLabel" class="font-mono-num text-xs text-slate-500 mt-0.5 truncate">-</p>
      </div>
      <button type="button" onclick="closeEditModal()" class="text-slate-400 hover:text-slate-700 text-2xl leading-none px-1">&times;</button>
    </div>

    <form id="editProductForm" method="POST" action="produk.php" class="flex flex-col flex-1 min-h-0 overflow-hidden text-xs">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
      <input type="hidden" name="product_action" value="update_product" />
      <input type="hidden" name="sku" id="editSkuInput" value="" />

      <div class="flex-1 overflow-y-auto px-4 sm:px-5 py-3.5 space-y-3">
        <div>
          <label for="editNameInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Nama Produk</label>
          <input type="text" name="name" id="editNameInput" required class="w-full text-sm font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5" />
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="editCatSelect" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Kategori</label>
            <select name="cat_key" id="editCatSelect" class="w-full text-xs font-bold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5"></select>
          </div>
          <div>
            <label for="editBrandInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Brand / Penyedia</label>
            <input type="text" name="brand" id="editBrandInput" class="w-full text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="editSellerInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Nama Seller</label>
            <input type="text" name="seller_name" id="editSellerInput" placeholder="Opsional" class="w-full text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
          </div>
          <div>
            <label for="editTypeInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Tipe / Kelompok Paket</label>
            <input type="text" name="type" id="editTypeInput" class="w-full text-xs font-semibold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="editBasePriceInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Harga Server (Rp)</label>
            <input type="number" name="base_price" id="editBasePriceInput" min="0" step="1" oninput="recalcModalPreview()" class="w-full font-mono-num text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
          </div>
          <div>
            <label for="editAdminMarginInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Margin Admin (Rp)</label>
            <input type="number" name="admin_margin" id="editAdminMarginInput" step="1" oninput="recalcModalPreview()" class="w-full font-mono-num text-sm font-bold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5" />
          </div>
        </div>
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3 grid grid-cols-2 gap-2 text-[11px]">
          <div>
            <span class="text-slate-500 block">Sebelum Admin</span>
            <span id="previewBeforeAdmin" class="font-mono-num font-bold text-slate-800">Rp 0</span>
          </div>
          <div>
            <span class="text-slate-500 block">Sesudah Admin</span>
            <span id="previewAfterAdmin" class="font-mono-num font-bold text-emerald-700">Rp 0</span>
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="editStatusSelect" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Status</label>
            <select name="status" id="editStatusSelect" class="w-full text-xs font-bold bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5">
              <option value="active">Aktif</option>
              <option value="inactive">Nonaktif</option>
            </select>
          </div>
          <div>
            <label for="editDescInput" class="block font-bold uppercase tracking-wider text-slate-600 mb-1">Deskripsi</label>
            <input type="text" name="desc" id="editDescInput" class="w-full text-xs font-medium bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5" />
          </div>
        </div>
      </div>

      <div class="border-t border-slate-100 px-4 sm:px-5 py-3 bg-slate-50/90 flex items-center justify-end gap-2 shrink-0">
        <button type="button" onclick="closeEditModal()" class="px-4 py-2.5 rounded-xl border border-slate-300 bg-white text-slate-700 font-bold hover:bg-slate-50">Batal</button>
        <button type="submit" id="btnSubmitEdit" class="px-5 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Konfirmasi Hapus Kustom -->
<div id="deleteConfirmModal" class="fixed inset-0 z-[60] bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-4">
  <div class="bg-white border border-slate-200 w-full max-w-sm rounded-2xl p-5 shadow-2xl modal-appear text-center">
    <div class="mx-auto w-12 h-12 rounded-full bg-rose-100 text-rose-600 flex items-center justify-center mb-3.5 text-xl">🗑️</div>
    <h3 class="text-base font-extrabold text-slate-900">Hapus Produk Permanen?</h3>
    <p id="deleteModalName" class="text-xs font-extrabold text-slate-800 mt-2 truncate">-</p>
    <p id="deleteModalSku" class="font-mono-num text-[11px] text-slate-500">-</p>
    <div class="mt-5 flex gap-2.5">
      <button type="button" onclick="closeDeleteModal()" class="flex-1 px-4 py-2.5 rounded-xl border border-slate-300 text-slate-700 text-xs font-bold">Batal</button>
      <button type="button" id="btnConfirmDelete" onclick="executeDeleteProduct()" class="flex-1 px-4 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold">Ya, Hapus</button>
    </div>
  </div>
</div>

<!-- Modal Pop-up Proses & Selesai Get Produk -->
<div id="syncStatusModal" class="fixed inset-0 z-[70] bg-slate-950/60 backdrop-blur-[2px] hidden items-center justify-center p-4">
  <div class="bg-white border border-slate-200 w-full max-w-xs sm:max-w-sm rounded-2xl p-6 shadow-2xl modal-appear text-center space-y-3.5">
    <div id="syncModalIconWrap" class="mx-auto w-14 h-14 rounded-full bg-emerald-50 border border-emerald-200 flex items-center justify-center">
      <span id="syncModalSpinner" class="w-7 h-7 rounded-full border-[3px] border-emerald-600 border-t-transparent animate-spin"></span>
      <span id="syncModalCheck" class="hidden text-3xl font-extrabold text-emerald-600 leading-none">✓</span>
      <span id="syncModalError" class="hidden text-2xl font-extrabold text-rose-600 leading-none">✕</span>
    </div>
    <div class="space-y-1">
      <h3 id="syncModalTitle" class="text-sm sm:text-base font-extrabold text-slate-900">Mengambil Produk...</h3>
      <p id="syncModalDesc" class="text-xs text-slate-500">Sedang sinkronisasi data dari server pusat.</p>
    </div>
    <div id="syncModalTimerWrap" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-100 border border-slate-200 text-xs font-mono-num font-bold text-slate-700">
      <span>Waktu:</span>
      <span id="syncModalTimer">0 detik</span>
    </div>
    <div id="syncModalCloseWrap" class="hidden pt-1">
      <button type="button" onclick="closeSyncStatusModal()" class="w-full py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition">Tutup</button>
    </div>
  </div>
</div>

<script>
  let CATALOG_ITEMS = <?= safeJsonForScript($catalogItems) ?>;
  let CATEGORIES    = <?= safeJsonForScript($categoriesMeta) ?>;
  let OPERATORS     = <?= safeJsonForScript($operatorsMeta) ?>;
  const CSRF_TOKEN  = <?= safeJsonForScript($csrfToken) ?>;
  let API_MARGIN    = Number(<?= (int)$apiMargin ?>);

  let syncModalTimerInterval = null;
  let syncModalAutoClose     = null;
  let activeCat              = <?= safeJsonForScript($initialCat) ?> || 'all';
  let activeOp               = '';
  let activeType             = '';
  let onlyInactive           = false;
  let currentPage            = 1;
  let pageSize               = 20;
  let pendingDeleteSku       = '';

  const formatRupiah = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID');
  const escapeHtml   = (str) => String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');

  function formatCutOffTime(t) {
    const m = String(t || '').trim().match(/^(\d{1,2}):(\d{1,2})/);
    return m ? `${String(m[1]).padStart(2, '0')}:${String(m[2]).padStart(2, '0')}` : String(t || '').trim();
  }

  function setSyncBox(type, message) {
    const box = document.getElementById('syncAlertBox');
    if (!box) return;
    box.className = 'rounded-2xl px-4 py-3 text-xs font-bold border ' + (type === 'error'
      ? 'bg-rose-50 border-rose-300 text-rose-900'
      : 'bg-emerald-50 border-emerald-300 text-emerald-900');
    box.textContent = message;
    box.classList.remove('hidden');
    setTimeout(() => box.classList.add('hidden'), 5000);
  }

  function renderIcon(iconVal, altText) {
    const val = String(iconVal || '').trim();
    if (!val) return '<span>•</span>';
    if (val.includes('/') || /\.(png|jpe?g|webp|svg|gif)(\?.*)?$/i.test(val)) {
      return `<img src="${escapeHtml(val)}" alt="${escapeHtml(altText)}" class="w-4 h-4 object-contain rounded" onerror="this.style.display='none'">`;
    }
    return `<span class="text-sm leading-none">${escapeHtml(val)}</span>`;
  }

  function syncEditCatOptions() {
    const sel = document.getElementById('editCatSelect');
    if (!sel) return;
    sel.innerHTML = CATEGORIES.filter(c => c.id !== 'all').map(c => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.name)}</option>`).join('');
  }

  function matchesOperator(prod, opName, opCode) {
    if (!opName && !opCode) return true;
    const hay    = `${prod.brand || ''} ${prod.name || ''} ${prod.sku || ''}`.toLowerCase();
    const target = String(opName || '').toLowerCase().trim();
    if (target.includes('xl')) return hay.includes('xl');
    if (target.includes('tri') || target.includes('there')) return hay.includes('tri') || hay.includes('three');
    if (target.includes('by.u') || target.includes('byu')) return hay.includes('by.u') || hay.includes('byu');
    if (target.includes('indosat') || target.includes('im3')) return hay.includes('indosat') || hay.includes('im3') || hay.includes('isat');
    if (target.includes('telkomsel') || target.includes('tsel')) return hay.includes('telkomsel') || hay.includes('tsel') || hay.includes('simpati');
    if (target.includes('smartfren')) return hay.includes('smartfren');
    if (target.includes('axis')) return hay.includes('axis');
    if (target.includes('shopee') || target.includes('spay')) return hay.includes('shopee') || hay.includes('spay');
    if (target.includes('gopay') || target.includes('go pay')) return hay.includes('gopay') || hay.includes('go pay') || hay.includes('go-pay');
    if (target.includes('linkaja') || target.includes('link aja')) return hay.includes('linkaja') || hay.includes('link aja');
    if (target.includes('pln') || target.includes('token')) return hay.includes('pln') || hay.includes('token') || hay.includes('listrik');
    return target !== '' && hay.includes(target);
  }

  function detectOperatorLabel(prod) {
    const ops = OPERATORS.filter(o => o.cat_key === prod.cat_key);
    for (const op of ops) { if (matchesOperator(prod, op.name, op.code)) return op.name; }
    return prod.brand ? String(prod.brand).trim() : prod.cat_key;
  }

  function renderCatTabs() {
    document.getElementById('catTabs').innerHTML = CATEGORIES.map(c => (
      `<button type="button" onclick="setCategory('${escapeHtml(c.id)}')" class="flex items-center justify-center gap-2 px-3 py-2.5 rounded-xl border text-xs font-bold transition min-w-0 ${
        c.id === activeCat ? 'bg-emerald-700 text-white border-emerald-700 shadow-xs' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
      }">${renderIcon(c.icon, c.name)}<span class="truncate">${escapeHtml(c.name)}</span></button>`
    )).join('');
  }

  function renderOpPills() {
    const wrap = document.getElementById('opFilterWrap');
    const listEl = document.getElementById('opPills');
    const resetBtn = document.getElementById('resetOpBtn');
    const ops = activeCat === 'all' ? [] : OPERATORS.filter(o => o.cat_key === activeCat);
    if (!ops.length) { wrap.classList.add('hidden'); return; }
    wrap.classList.remove('hidden');
    resetBtn.classList.toggle('hidden', !activeOp);
    listEl.innerHTML = ops.map(o => {
      const isSel = activeOp && activeOp.toLowerCase() === o.name.toLowerCase();
      return `<button type="button" onclick="setOperator('${escapeHtml(o.name)}')" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border text-xs font-bold transition ${
        isSel ? 'bg-emerald-50 text-emerald-800 border-emerald-600' : 'bg-white text-slate-700 border-slate-200 hover:border-emerald-300'
      }">${renderIcon(o.icon, o.name)}<span>${escapeHtml(o.name)}</span></button>`;
    }).join('');
  }

  function renderTypePills() {
    const wrap = document.getElementById('typeFilterWrap');
    const listEl = document.getElementById('typePills');
    const base = CATALOG_ITEMS.filter(it => (activeCat === 'all' || it.cat_key === activeCat) && (!activeOp || matchesOperator(it, activeOp, '')));
    const counts = new Map();
    base.forEach(it => { const t = String(it.type || 'Umum').trim() || 'Umum'; counts.set(t, (counts.get(t) || 0) + 1); });
    const types = Array.from(counts.keys());
    if (types.length <= 1) { wrap.classList.add('hidden'); return; }
    wrap.classList.remove('hidden');
    listEl.innerHTML = [''].concat(types).map(t => (
      `<button type="button" onclick="setTypeFilter('${escapeHtml(t)}')" class="px-2.5 py-1 rounded-lg border text-[11px] font-bold ${
        activeType === t ? 'bg-slate-700 text-white border-slate-700' : 'bg-slate-50 text-slate-600 border-slate-200'
      }">${escapeHtml(t === '' ? 'Semua' : t)}</button>`
    )).join('');
  }

  function setCategory(catId) { activeCat = catId; activeOp = ''; activeType = ''; currentPage = 1; updateGetButtonLabel(); renderCatTabs(); renderOpPills(); renderTypePills(); renderCatalog(); }
  function setOperator(opName) { activeOp = (!opName || activeOp === opName) ? '' : opName; activeType = ''; currentPage = 1; updateGetButtonLabel(); renderOpPills(); renderTypePills(); renderCatalog(); }
  function setTypeFilter(t) { activeType = t; currentPage = 1; renderTypePills(); renderCatalog(); }
  function onSearchOrFilterChange() { currentPage = 1; renderCatalog(); }
  function toggleShowOnlyInactive() {
    onlyInactive = !onlyInactive; currentPage = 1;
    document.getElementById('inactiveBtnLabel').textContent = onlyInactive ? 'Semua Status Produk' : 'Tampilkan Produk Nonaktif';
    renderCatalog();
  }
  function onPageSizeChange() { pageSize = Number(document.getElementById('pageSizeSelect').value || 20); currentPage = 1; renderCatalog(); }
  function goToPage(p) { currentPage = p; renderCatalog(); }

  function updateGetButtonLabel() {
    const btn = document.getElementById('btnGetProduk');
    if (!btn) return;
    const syncType = activeCat === 'pasca' ? 'Pascabayar' : 'Prabayar';
    const catObj = CATEGORIES.find(c => c.id === activeCat);
    const catName = (catObj && catObj.id !== 'all') ? ` ${catObj.name}` : ' Semua';
    btn.textContent = `Get Produk${catName}${activeOp ? ' - ' + activeOp : ''} (${syncType})`;
  }

  function openSyncStatusModal() {
    const modal = document.getElementById('syncStatusModal');
    clearInterval(syncModalTimerInterval); clearTimeout(syncModalAutoClose);
    document.getElementById('syncModalIconWrap').className = 'mx-auto w-14 h-14 rounded-full bg-emerald-50 border border-emerald-200 flex items-center justify-center';
    document.getElementById('syncModalSpinner').classList.remove('hidden');
    document.getElementById('syncModalCheck').classList.add('hidden');
    document.getElementById('syncModalError').classList.add('hidden');
    document.getElementById('syncModalTitle').textContent = 'Mengambil Produk...';
    document.getElementById('syncModalDesc').textContent = 'Sedang sinkronisasi data dari server pusat.';
    document.getElementById('syncModalTimerWrap').classList.remove('hidden');
    document.getElementById('syncModalTimer').textContent = '0 detik';
    document.getElementById('syncModalCloseWrap').classList.add('hidden');
    modal.classList.remove('hidden'); modal.classList.add('flex');
    let elapsedSec = 0;
    syncModalTimerInterval = setInterval(() => { elapsedSec++; document.getElementById('syncModalTimer').textContent = `${elapsedSec} detik`; }, 1000);
  }

  function finishSyncStatusModal(isSuccess, messageText) {
    clearInterval(syncModalTimerInterval);
    document.getElementById('syncModalSpinner').classList.add('hidden');
    document.getElementById('syncModalTimerWrap').classList.add('hidden');
    if (isSuccess) {
      document.getElementById('syncModalIconWrap').className = 'mx-auto w-14 h-14 rounded-full bg-emerald-100 border border-emerald-300 flex items-center justify-center';
      document.getElementById('syncModalCheck').classList.remove('hidden');
      document.getElementById('syncModalError').classList.add('hidden');
      document.getElementById('syncModalTitle').textContent = 'Update Produk Selesai';
      document.getElementById('syncModalDesc').textContent = messageText || 'Data produk berhasil diperbarui.';
      document.getElementById('syncModalCloseWrap').classList.add('hidden');
      syncModalAutoClose = setTimeout(closeSyncStatusModal, 1800);
    } else {
      document.getElementById('syncModalIconWrap').className = 'mx-auto w-14 h-14 rounded-full bg-rose-100 border border-rose-300 flex items-center justify-center';
      document.getElementById('syncModalCheck').classList.add('hidden');
      document.getElementById('syncModalError').classList.remove('hidden');
      document.getElementById('syncModalTitle').textContent = 'Gagal Update Produk';
      document.getElementById('syncModalDesc').textContent = messageText || 'Terjadi kendala saat mengambil data.';
      document.getElementById('syncModalCloseWrap').classList.remove('hidden');
    }
  }

  function closeSyncStatusModal() {
    clearInterval(syncModalTimerInterval); clearTimeout(syncModalAutoClose);
    const modal = document.getElementById('syncStatusModal');
    if (modal) { modal.classList.add('hidden'); modal.classList.remove('flex'); }
  }

  async function syncProductsByActiveCategory() {
    const btn = document.getElementById('btnGetProduk');
    if (!btn || btn.disabled) return;
    btn.disabled = true; btn.textContent = 'Mengambil...';
    openSyncStatusModal();
    try {
      const type = activeCat === 'pasca' ? 'postpaid' : 'prepaid';
      const res  = await fetch(`api.php?action=pricelist&type=${encodeURIComponent(type)}&cat=${encodeURIComponent(activeCat)}&brand=${encodeURIComponent(activeOp)}&_t=${Date.now()}`, { cache: 'no-store' });
      const d    = await res.json();
      if (!res.ok || !d.status) { finishSyncStatusModal(false, d.message || 'Gagal sinkronisasi.'); return; }
      const cRes = await fetch(`produk.php?ajax_catalog=1&_t=${Date.now()}`, { cache: 'no-store' });
      const cd   = await cRes.json();
      if (Array.isArray(cd.items)) {
        CATALOG_ITEMS = cd.items; CATEGORIES = cd.categories || CATEGORIES; OPERATORS = cd.operators || OPERATORS;
        syncEditCatOptions(); renderCatTabs(); renderOpPills(); renderTypePills(); renderCatalog();
      }
      finishSyncStatusModal(true, d.message || 'Update produk selesai.');
    } catch (e) {
      finishSyncStatusModal(false, 'Koneksi gagal saat sinkronisasi.');
    } finally {
      btn.disabled = <?= $hasApiCreds ? 'false' : 'true' ?>;
      updateGetButtonLabel();
    }
  }

  function recalcModalPreview() {
    const s  = Number(document.getElementById('editBasePriceInput').value || 0);
    const rm = document.getElementById('editAdminMarginInput').value.trim();
    const m  = rm !== '' ? Number(rm) : API_MARGIN;
    document.getElementById('previewBeforeAdmin').textContent = s > 0 ? formatRupiah(s) : 'Cek Tagihan';
    document.getElementById('previewAfterAdmin').textContent  = s > 0 ? formatRupiah(Math.max(0, s + m)) : 'Cek Tagihan';
  }

  function openEditModal(sku) {
    const item = CATALOG_ITEMS.find(p => String(p.sku) === String(sku));
    if (!item) return;
    syncEditCatOptions();
    document.getElementById('editSkuLabel').textContent   = `SKU: ${item.sku}`;
    document.getElementById('editSkuInput').value         = item.sku;
    document.getElementById('editNameInput').value        = item.name || '';
    document.getElementById('editCatSelect').value        = item.cat_key || '';
    document.getElementById('editBrandInput').value       = item.brand || '';
    document.getElementById('editSellerInput').value      = item.seller_name || '';
    document.getElementById('editTypeInput').value        = item.type || 'Umum';
    document.getElementById('editBasePriceInput').value   = Number(item.server_price ?? 0);
    document.getElementById('editAdminMarginInput').value = (item.custom_margin_raw !== null && item.custom_margin_raw !== undefined) ? Number(item.custom_margin_raw) : '';
    document.getElementById('editStatusSelect').value     = item.status === 'inactive' ? 'inactive' : 'active';
    document.getElementById('editDescInput').value        = item.desc || '';
    recalcModalPreview();
    const m = document.getElementById('editProductModal');
    m.classList.remove('hidden'); m.classList.add('flex');
  }

  function closeEditModal() { const m = document.getElementById('editProductModal'); m.classList.add('hidden'); m.classList.remove('flex'); }

  document.getElementById('editProductForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target); fd.append('ajax', '1');
    const res = await fetch('produk.php', { method: 'POST', body: fd });
    const d   = await res.json();
    if (!d.ok) return setSyncBox('error', d.message || 'Gagal update produk.');
    CATALOG_ITEMS = d.items || CATALOG_ITEMS; closeEditModal(); renderCatalog(); setSyncBox('success', d.message || 'Produk diperbarui.');
  });

  async function toggleProductStatus(sku, cur) {
    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN); fd.append('ajax', '1');
    fd.append('product_action', 'toggle_status'); fd.append('sku', sku);
    fd.append('next_status', cur === 'active' ? 'inactive' : 'active');
    const res = await fetch('produk.php', { method: 'POST', body: fd });
    const d   = await res.json();
    if (!d.ok) return setSyncBox('error', d.message || 'Gagal ubah status.');
    CATALOG_ITEMS = d.items || CATALOG_ITEMS; renderCatalog(); setSyncBox('success', d.message || 'Status diperbarui.');
  }

  function confirmDeleteProduct(sku, name) {
    pendingDeleteSku = sku;
    document.getElementById('deleteModalName').textContent = name || sku;
    document.getElementById('deleteModalSku').textContent  = `SKU: ${sku}`;
    const m = document.getElementById('deleteConfirmModal');
    m.classList.remove('hidden'); m.classList.add('flex');
  }
  function closeDeleteModal() { const m = document.getElementById('deleteConfirmModal'); m.classList.add('hidden'); m.classList.remove('flex'); pendingDeleteSku = ''; }

  async function executeDeleteProduct() {
    if (!pendingDeleteSku) return;
    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN); fd.append('ajax', '1');
    fd.append('product_action', 'delete_product'); fd.append('sku', pendingDeleteSku);
    const res = await fetch('produk.php', { method: 'POST', body: fd });
    const d   = await res.json();
    closeDeleteModal();
    if (!d.ok) return setSyncBox('error', d.message || 'Gagal menghapus.');
    CATALOG_ITEMS = d.items || CATALOG_ITEMS; renderCatalog(); setSyncBox('success', d.message || 'Produk dihapus.');
  }

  function renderCatalog() {
    const q = String(document.getElementById('searchInput').value || '').trim().toLowerCase();
    const filtered = CATALOG_ITEMS.filter(it => {
      if (activeCat !== 'all' && it.cat_key !== activeCat) return false;
      if (activeOp && !matchesOperator(it, activeOp, '')) return false;
      if (activeType && String(it.type || 'Umum').trim() !== activeType) return false;
      if (onlyInactive && it.status !== 'inactive') return false;
      if (q && !`${it.sku} ${it.name} ${it.desc || ''} ${it.seller_name || ''} ${it.brand} ${it.type}`.toLowerCase().includes(q)) return false;
      return true;
    });

    const total      = filtered.length;
    const totalPages = Math.max(1, Math.ceil(total / pageSize));
    if (currentPage > totalPages) currentPage = totalPages;
    const pageItems  = filtered.slice((currentPage - 1) * pageSize, currentPage * pageSize);

    document.getElementById('catalogCountText').textContent = `${total} item`;
    document.getElementById('totalRowsLabel').textContent   = `Total ${total}`;

    let pHtml = '';
    for (let p = 1; p <= totalPages; p++) {
      pHtml += `<button type="button" onclick="goToPage(${p})" class="min-w-[26px] px-2 py-1 rounded text-xs font-bold ${p === currentPage ? 'border border-[#1d70b8] text-[#1d70b8] bg-blue-50/40' : 'text-slate-600 hover:bg-slate-100'}">${p}</button>`;
    }
    document.getElementById('pageButtonsWrap').innerHTML = pHtml;

    const cont = document.getElementById('catalogGroupedContainer');
    if (!total) { cont.innerHTML = '<div class="p-8 rounded-xl border border-slate-200 bg-slate-50 text-center text-xs text-slate-500">Produk tidak ditemukan.</div>'; return; }

    const rowsHtml = pageItems.map(item => {
      const isActive = item.status !== 'inactive';
      const sp    = Number(item.server_price ?? 0);
      const mg    = Number(item.admin_margin ?? API_MARGIN);
      const after = Number(item.customer_after_admin ?? (sp > 0 ? Math.max(0, sp + mg) : 0));
      const srcLabel = String(item.margin_source || '').toUpperCase();
      const badge = srcLabel === 'KATEGORI'
        ? '<span class="ml-1 px-1.5 py-0.5 rounded text-[9px] font-extrabold bg-indigo-50 text-indigo-700 border border-indigo-200">KATEGORI</span>'
        : (srcLabel === 'INDIVIDU'
            ? '<span class="ml-1 px-1.5 py-0.5 rounded text-[9px] font-extrabold bg-sky-50 text-sky-700 border border-sky-200">INDIVIDU</span>'
            : '<span class="ml-1 px-1.5 py-0.5 rounded text-[9px] font-extrabold bg-slate-100 text-slate-600 border border-slate-200">GLOBAL</span>');
      const startCut = formatCutOffTime(item.start_cut_off);
      const endCut   = formatCutOffTime(item.end_cut_off);
      const cutOffCell = (startCut !== '' && endCut !== '' && startCut !== endCut)
        ? `<span class="inline-block px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold">${escapeHtml(startCut)}–${escapeHtml(endCut)} WIB</span>`
        : '<span class="text-slate-300">-</span>';
      const descText = String(item.desc || '').trim();
      const descCell = descText !== '' ? escapeHtml(descText) : '<span class="text-slate-300">-</span>';
      const sellerText = String(item.seller_name || '').trim();
      const sellerCell = sellerText !== '' ? escapeHtml(sellerText) : '<span class="text-slate-300">-</span>';

      return `
        <tr class="border-b border-slate-100 last:border-b-0 hover:bg-slate-50/90 transition">
          <td class="px-3 py-3 whitespace-nowrap font-mono-num text-[11px] font-bold text-slate-600">${escapeHtml(item.sku)}</td>
          <td class="px-3 py-3 whitespace-nowrap text-xs font-semibold text-slate-800">${escapeHtml(item.name)}</td>
          <td class="px-3 py-3 whitespace-nowrap text-xs text-slate-500">${descCell}</td>
          <td class="px-3 py-3 whitespace-nowrap text-xs text-slate-600">${escapeHtml(detectOperatorLabel(item))}</td>
          <td class="px-3 py-3 whitespace-nowrap text-xs text-slate-700 font-medium">${sellerCell}</td>
          <td class="px-3 py-3 whitespace-nowrap text-xs"><span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 text-[10px] font-bold">${escapeHtml(item.type || 'Umum')}</span></td>
          <td class="px-3 py-3 whitespace-nowrap font-mono-num text-xs">${cutOffCell}</td>
          <td class="px-3 py-3 whitespace-nowrap font-mono-num text-xs">${sp > 0 ? formatRupiah(sp) : 'Cek Tagihan'}</td>
          <td class="px-3 py-3 whitespace-nowrap font-mono-num text-xs font-semibold text-amber-700">${mg >= 0 ? '+' : ''}${formatRupiah(mg)}${badge}</td>
          <td class="px-3 py-3 whitespace-nowrap font-mono-num text-xs font-bold text-emerald-700">${after > 0 ? formatRupiah(after) : 'Cek Tagihan'}</td>
          <td class="px-3 py-3 whitespace-nowrap"><button type="button" onclick="toggleProductStatus('${escapeHtml(item.sku)}', '${isActive ? 'active' : 'inactive'}')" class="px-2.5 py-1 rounded-full text-[10px] font-bold ${isActive ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'}">${isActive ? 'ON' : 'OFF'}</button></td>
          <td class="px-3 py-3 whitespace-nowrap text-right">
            <button type="button" onclick="openEditModal('${escapeHtml(item.sku)}')" class="px-2 py-1 rounded text-[11px] font-bold bg-amber-50 text-amber-900 border border-amber-300">Ubah</button>
            <button type="button" onclick="confirmDeleteProduct('${escapeHtml(item.sku)}', '${escapeHtml(item.name)}')" class="px-2 py-1 rounded text-[11px] font-bold bg-rose-50 text-rose-800 border border-rose-200">Hapus</button>
          </td>
        </tr>`;
    }).join('');

    cont.innerHTML = `
      <div class="w-full max-w-full overflow-x-auto border border-slate-200 rounded-xl">
        <table class="w-full text-left border-collapse min-w-[1320px]">
          <thead>
            <tr class="bg-slate-50/90 border-b border-slate-200 text-xs font-bold text-slate-600 whitespace-nowrap">
              <th class="px-3 py-3">SKU</th>
              <th class="px-3 py-3">Produk</th>
              <th class="px-3 py-3">Deskripsi</th>
              <th class="px-3 py-3">Brand</th>
              <th class="px-3 py-3">Seller</th>
              <th class="px-3 py-3">Tipe</th>
              <th class="px-3 py-3">Cut Off</th>
              <th class="px-3 py-3">Harga Server</th>
              <th class="px-3 py-3">Margin Admin</th>
              <th class="px-3 py-3">Harga Jual</th>
              <th class="px-3 py-3">Status</th>
              <th class="px-3 py-3 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>${rowsHtml}</tbody>
        </table>
      </div>`;
  }

  syncEditCatOptions();
  updateGetButtonLabel();
  renderCatTabs();
  renderOpPills();
  renderTypePills();
  renderCatalog();
</script>

<?php renderAdminFooter(); ?>
