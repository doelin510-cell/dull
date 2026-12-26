<?php
require_once __DIR__ . '/produk_core.php';
renderAdminHeader('Voucher', 'voucher', $logoFile, $currentUser, $apiMode, $modeLabel);
?>
<section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-sm text-center space-y-2">
  <h2 class="text-base font-extrabold text-slate-900">Manajemen Voucher</h2>
  <p class="text-xs text-slate-500">Halaman khusus untuk kode voucher, potongan harga, dan kuota pemakaian. Siap dihubungkan ke tabel database voucher Anda.</p>
</section>
<?php renderAdminFooter(); ?>
