<?php
// Cegah file navbar diakses langsung lewat URL tanpa memuat config.php
if (!function_exists('currentUser')) { header('Location: index.php'); exit; }

// =========================================================================
// PENENTUAN MENU NAVIGASI BERDASARKAN PERAN (PENJUAL / PEMBELI / GUEST)
// =========================================================================
$currentPage = basename($_SERVER['PHP_SELF']);
$user = currentUser();$isSeller = isPenjual();

if ($isSeller) {
    // Menu khusus panel pengelola warung (Mbak Ayuk)
    $navItems = [
        ['dapur.php', 'Layar Dapur', 'skillet'],
        ['kasir.php', 'Kasir & Kloter', 'point_of_sale'],
        ['kelola_menu.php', 'Menu & QRIS', 'restaurant_menu'],
        ['laporan.php', 'Laporan', 'bar_chart'],
        ['status.php', 'Antrean', 'receipt_long']
    ];
} elseif ($user) {
    // Menu untuk pembeli yang sudah masuk akun
    $navItems = [
        ['index.php', 'Menu', 'restaurant'],
        ['checkout.php', 'Checkout', 'shopping_bag'],
        ['status.php', 'Lacak Antrean', 'schedule'],
        ['riwayat.php', 'Riwayat', 'history']
    ];
} else {
    // Menu untuk pengunjung mode Guest (tanpa login)
    $navItems = [
        ['index.php', 'Menu', 'restaurant'],
        ['checkout.php', 'Checkout', 'shopping_bag'],
        ['status.php', 'Lacak Antrean', 'schedule']
    ];
}
?>
<!-- Bar Navigasi Utama (Sticky Top) -->
<nav class="bg-white/95 backdrop-blur-md border-sage-border text-sage-ink border-b sticky top-0 z-40">
  <div class="max-w-7xl mx-auto px-3 sm:px-6 h-14 flex items-center justify-between gap-2">
    <!-- Logo Brand & Daftar Tautan Halaman -->
    <div class="flex items-center gap-2 min-w-0 overflow-x-auto no-scrollbar">
      <a href="<?= $isSeller ? 'dapur.php' : 'index.php' ?>" class="flex items-center gap-2 shrink-0 pr-2">
        <span class="w-8 h-8 rounded-xl bg-brand text-white flex items-center justify-center shadow-sm">
          <span class="material-symbols-outlined text-[18px]">eco</span>
        </span>
        <div class="leading-tight hidden sm:block">
          <span class="font-extrabold text-sm tracking-tight block">KantinMU</span>
          <span class="text-[10px] text-sage-muted block">Warung Payung Hijau</span>
        </div>
      </a>

      <div class="flex items-center gap-1.5">
        <?php foreach ($navItems as [$href,$label, $icon]):$active = ($currentPage ===$href);
          $cls =$active
            ? 'bg-brand text-white font-bold shadow-sm'
            : 'bg-sage-bg text-sage-ink hover:bg-sage-soft border border-sage-border';
        ?>
          <a href="<?= $href ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs whitespace-nowrap transition-colors <?= $cls ?>">
            <span class="material-symbols-outlined text-[15px]"><?= $icon ?></span>
            <span><?= e($label) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- Tombol Masuk/Daftar atau Info Akun Aktif & Keluar -->
    <div class="flex items-center gap-2 shrink-0">
      <?php if (!$user): ?>
        <a href="login.php" class="px-3 py-1.5 rounded-full text-xs font-semibold bg-white text-sage-ink hover:bg-sage-soft border border-sage-border">Masuk</a>
        <a href="register.php" class="px-3 py-1.5 rounded-full text-xs font-bold bg-brand text-white hover:bg-brand-hover">Daftar</a>
      <?php else: ?>
        <span class="hidden md:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold bg-brand-light text-brand-ink">
          <span class="material-symbols-outlined text-[14px]"><?= $isSeller ? 'storefront' : 'person' ?></span>
          <?= e($user['nama']) ?>
          <span class="opacity-75 text-[10px] uppercase">(<?= $isSeller ? 'Penjual' : 'Pembeli' ?>)</span>
        </span>
        <a href="logout.php" class="px-3 py-1.5 rounded-full text-xs font-semibold bg-white text-red-700 hover:bg-red-50 border border-red-200">Keluar</a>
      <?php endif; ?>
    </div>
  </div>
</nav>