<?php
require 'config.php';
requirePengguna(); // Hanya dapat diakses pembeli yang sudah login

// =========================================================================
// AMBIL DAFTAR RIWAYAT PESANAN MILIK PENGGUNA YANG SEDANG LOGIN
// =========================================================================
$user = currentUser();
$stmt =$pdo->prepare("
    SELECT o.*, p.metode_bayar, p.status_bayar
    FROM orders o
    LEFT JOIN payments p ON o.id_order = p.id_order
    WHERE o.id_user = ?
    ORDER BY o.id_order DESC
");
$stmt->execute([$user['id_user']]);
$orders =$stmt->fetchAll();

renderHead('Riwayat Pesanan');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<main class="max-w-3xl mx-auto px-4 py-6 space-y-4">
  <!-- Header & Tombol Pesan Baru -->
  <div class="flex items-center justify-between">
    <div>
      <h1 class="font-extrabold text-xl">Riwayat Pesanan Saya</h1>
      <p class="text-xs text-sage-muted">Halo <?= e($user['nama']) ?> (<?= e($user['nim_nid']) ?>) · Klik pesanan untuk melacak atau mengunduh Invoice PNG.</p>
    </div>
    <a href="index.php" class="px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">+ Pesan Baru</a>
  </div>

  <!-- Daftar Kartu Riwayat Pesanan -->
  <?php if (empty($orders)): ?>
    <div class="bg-white rounded-2xl border border-sage-border p-10 text-center text-sm text-sage-muted">
      Belum ada riwayat pesanan. <a href="index.php" class="text-brand font-bold underline">Mulai pesan sekarang</a>
    </div>
  <?php else: ?>
    <div class="space-y-3">
      <?php foreach ($orders as$o):
        // Tentukan warna badge sesuai status pesanan
        $badge = match($o['status_pesanan']) {
            'SELESAI' => 'bg-sage-soft text-sage-ink',
            'SIAP' => 'bg-brand text-white',
            'DIPROSES' => 'bg-emerald-100 text-emerald-800',
            'BATAL' => 'bg-red-100 text-red-700',
            default => 'bg-amber-100 text-amber-800'
        };
      ?>
        <a href="status.php?q=<?= urlencode($o['nomor_antrean']) ?>" class="block bg-white rounded-2xl border border-sage-border p-4 hover:border-brand transition-colors shadow-sm">
          <div class="flex items-center justify-between gap-3">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono font-extrabold text-base text-brand">#<?= e($o['nomor_antrean']) ?></span>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold <?= $badge ?>"><?= e($o['status_pesanan']) ?></span>
                <?php if ($o['status_bayar'] === 'LUNAS' &&$o['status_pesanan'] !== 'BATAL'): ?>
                  <span class="text-[11px] text-brand font-semibold inline-flex items-center gap-0.5"><span class="material-symbols-outlined text-[13px]">receipt_long</span>Invoice PNG</span>
                <?php endif; ?>
              </div>
              <p class="text-xs text-sage-muted mt-1">
                <?= date('d M Y, H:i', strtotime($o['created_at'])) ?> · <?=$o['tipe_layanan'] === 'droppoint' ? 'Drop-Point' : 'Self-Pickup' ?> · <?= e($o['metode_bayar']) ?> (<?= e($o['status_bayar']) ?>)
              </p>
            </div>
            <span class="font-mono font-extrabold text-sm text-sage-ink shrink-0"><?= formatRp($o['total_bayar']) ?></span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</main>
</body>
</html>