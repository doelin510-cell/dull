<?php
require_once __DIR__ . '/produk_core.php';
renderAdminHeader('Paket', 'paket', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-sm text-center space-y-2">
  <h2 class="text-base font-extrabold text-slate-900">Manajemen Paket</h2>
  <p class="text-xs text-slate-500">Halaman khusus untuk bundling / paket produk. Siap dihubungkan ke tabel database paket Anda.</p>
</section>
<?php renderAdminFooter(); ?>
