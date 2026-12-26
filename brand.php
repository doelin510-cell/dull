<?php
require_once __DIR__ . '/produk_core.php';
if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        $catalogItems = loadCatalogData($pdo, $categoriesMeta, $operatorsMeta, $apiMargin, true, $globalMarginEnabled);
    } catch (Throwable $e) {
        $tableNotice = 'Gagal memuat brand.';
    }
}
renderAdminHeader('Brand', 'brand', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-sm space-y-4">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <div>
      <h2 class="text-base font-extrabold text-slate-900">Daftar Brand / Penyedia</h2>
      <p class="text-xs text-slate-500">Data diambil dari tabel halimpay_operator_icons.</p>
    </div>
    <a href="pengaturanproduk.php" class="px-3.5 py-2 rounded-lg bg-[#6f42c1] hover:bg-[#5d35a3] text-white text-xs font-bold">Kelola Brand &amp; Operator</a>
  </div>
  <div class="overflow-x-auto border border-slate-200 rounded-xl">
    <table class="w-full text-left border-collapse text-xs">
      <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-bold">
        <tr>
          <th class="px-3 py-3">Kategori</th>
          <th class="px-3 py-3">Kode</th>
          <th class="px-3 py-3">Nama Brand</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($operatorsMeta as $op): ?>
          <tr class="border-b border-slate-100 last:border-b-0 hover:bg-slate-50">
            <td class="px-3 py-3 uppercase text-slate-500 font-bold"><?= htmlspecialchars($op['cat_key'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="px-3 py-3 font-mono-num text-slate-600"><?= htmlspecialchars($op['code'] !== '' ? $op['code'] : '-', ENT_QUOTES, 'UTF-8') ?></td>
            <td class="px-3 py-3 font-bold text-slate-800"><?= htmlspecialchars($op['name'], ENT_QUOTES, 'UTF-8') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php renderAdminFooter(); ?>
