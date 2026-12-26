<?php
require_once __DIR__ . '/produk_core.php';
renderAdminHeader('Flashsale', 'flashsale', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-sm text-center space-y-2">
  <h2 class="text-base font-extrabold text-slate-900">Manajemen Flashsale</h2>
  <p class="text-xs text-slate-500">Halaman khusus untuk promo harga dan jadwal flashsale produk. Siap dihubungkan ke tabel database flashsale Anda.</p>
</section>
<?php renderAdminFooter(); ?>
