<?php
require_once __DIR__ . '/produk_core.php';
if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        $catalogItems = loadCatalogData($pdo, $categoriesMeta, $operatorsMeta, $apiMargin, true, $globalMarginEnabled);
    } catch (Throwable $e) {
        $tableNotice = 'Gagal memuat kategori.';
    }
}
renderAdminHeader('Kategori', 'kategori', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-sm space-y-4">
  <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
    <div>
      <h2 class="text-base font-extrabold text-slate-900">Daftar Kategori</h2>
      <p class="text-xs text-slate-500">Data diambil dari tabel halimpay_category_icons.</p>
    </div>
    <a href="pengaturanproduk.php"
       class="inline-flex items-center justify-center w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl sm:rounded-lg bg-[#6f42c1] hover:bg-[#5d35a3] active:scale-[0.99] text-white text-xs font-bold transition shadow-sm whitespace-nowrap">
      Kelola Kategori &amp; Ikon
    </a>
  </div>

  <div class="overflow-x-auto border border-slate-200 rounded-xl">
    <table class="w-full min-w-[420px] text-left border-collapse text-xs">
      <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-bold">
        <tr>
          <th class="px-3 py-3 whitespace-nowrap">Key</th>
          <th class="px-3 py-3 whitespace-nowrap">Nama Kategori</th>
          <th class="px-3 py-3 whitespace-nowrap">Jumlah</th>
          <th class="px-3 py-3 text-right whitespace-nowrap">Aksi</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($categoriesMeta as $cat): if ($cat['id'] === 'all') continue;
          $cnt = count(array_filter($catalogItems, function($i) use ($cat) { return $i['cat_key'] === $cat['id']; }));
        ?>
          <tr class="hover:bg-slate-50/80 transition-colors">
            <td class="px-3 py-3 font-mono-num text-slate-600 whitespace-nowrap">
              <?= htmlspecialchars($cat['id'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="px-3 py-3 font-bold text-slate-800 whitespace-nowrap">
              <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="px-3 py-3 font-mono-num text-slate-700 whitespace-nowrap">
              <?= $cnt ?> item
            </td>
            <td class="px-3 py-3 text-right whitespace-nowrap">
              <a href="produk.php?cat=<?= urlencode($cat['id']) ?>"
                 class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 active:scale-[0.98] text-emerald-700 border border-emerald-200/80 text-[11px] font-bold transition whitespace-nowrap">
                <span>Lihat</span>
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                </svg>
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php renderAdminFooter(); ?>
