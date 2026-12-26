<?php
require_once __DIR__ . '/produk_core.php';
$tipeCounts = [];
if ($dbReadyFlag && ($pdo instanceof PDO)) {
    try {
        $catalogItems = loadCatalogData($pdo, $categoriesMeta, $operatorsMeta, $apiMargin, true, $globalMarginEnabled);
        foreach ($catalogItems as $it) {
            $t = trim((string)($it['type'] ?? 'Umum')) ?: 'Umum';
            $tipeCounts[$t] = ($tipeCounts[$t] ?? 0) + 1;
        }
        arsort($tipeCounts);
    } catch (Throwable $e) {
        $tableNotice = 'Gagal memuat tipe produk.';
    }
}
renderAdminHeader('Tipe', 'tipe', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-sm space-y-4">
  <div>
    <h2 class="text-base font-extrabold text-slate-900">Daftar Tipe / Kelompok Paket</h2>
    <p class="text-xs text-slate-500">Pengelompokan otomatis dari kolom type pada halimpay_products.</p>
  </div>
  <div class="overflow-x-auto border border-slate-200 rounded-xl">
    <table class="w-full text-left border-collapse text-xs">
      <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-bold">
        <tr>
          <th class="px-3 py-3">Nama Tipe</th>
          <th class="px-3 py-3">Jumlah Produk</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($tipeCounts as $tName => $tTotal): ?>
          <tr class="border-b border-slate-100 last:border-b-0 hover:bg-slate-50">
            <td class="px-3 py-3 font-bold text-slate-800"><?= htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') ?></td>
            <td class="px-3 py-3 font-mono-num"><?= $tTotal ?> item</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php renderAdminFooter(); ?>
