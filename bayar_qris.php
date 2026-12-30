<?php
require 'config.php';

$user = currentUser();
$settings = getSettings($pdo);
$q = trim($_GET['q'] ?? $_POST['nomor_antrean'] ?? '');

if ($q === '') {
    header('Location: index.php');
    exit;
}

// Ambil detail pesanan & validasi hak akses pemilik/guest
$stmt = $pdo->prepare("
    SELECT o.*, p.metode_bayar, p.status_bayar, p.id_payment, dp.nama_titik_gedung, dp.jadwal_kloter
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    LEFT JOIN drop_point dp ON o.id_droppoint = dp.id_droppoint
    WHERE o.nomor_antrean = ?
");
$stmt->execute([$q]);
$ord = $stmt->fetch();

if (!$ord || !canAccessOrder($ord, $user)) {
    header('Location: status.php');
    exit;
}

// Jika bukan QRIS, sudah lunas, atau batal -> langsung arahkan ke halaman status
if ($ord['metode_bayar'] !== 'QRIS' || $ord['status_bayar'] === 'LUNAS' || $ord['status_pesanan'] === 'BATAL') {
    header('Location: status.php?q=' . urlencode($q));
    exit;
}

// =========================================================================
// HANDLER POST: KONFIRMASI TRANSFER QRIS OLEH PEMBELI
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $action = $_POST['action'] ?? '';

    if ($action === 'confirm_transfer') {
        $pdo->prepare("
            UPDATE payments
            SET status_bayar = 'MENUNGGU_ACC', keterangan_verifikasi = 'Pembeli konfirmasi transfer QRIS'
            WHERE id_order = ? AND status_bayar = 'BELUM_BAYAR'
        ")->execute([$ord['id_order']]);
        header('Location: status.php?q=' . urlencode($q));
        exit;
    }
}

$qrisSrc = resolveQrisImage($pdo);
$iStmt = $pdo->prepare("SELECT * FROM order_item WHERE id_order = ?");
$iStmt->execute([$ord['id_order']]);
$items = $iStmt->fetchAll();

$layananLabel = 'Self-Pickup Counter';
if ($ord['tipe_layanan'] === 'droppoint') {
    $layananLabel = 'Drop-Point (' . ($ord['nama_titik_gedung'] ?: '-') . ')';
    if (!empty($ord['jam_kloter'])) {
        $layananLabel .= ' · Kloter ' . $ord['jam_kloter'] . ' WIB';
    }
}

renderHead('Pembayaran QRIS #' . $ord['nomor_antrean']);
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<main class="max-w-md mx-auto px-4 py-6">
  <div class="bg-white rounded-3xl border border-sage-border shadow-sm overflow-hidden">
    <!-- Header Hijau -->
    <div class="bg-brand text-white px-5 py-4 text-center">
      <p class="text-[11px] uppercase tracking-wider text-emerald-100 font-semibold">Pembayaran QRIS Resmi</p>
      <h1 class="font-extrabold text-lg mt-0.5"><?= e($settings['nama_warung']) ?></h1>
      <p class="text-xs text-emerald-100">Antrean <span class="font-mono font-bold">#<?= e($ord['nomor_antrean']) ?></span> · <?= e($ord['nama_pembeli']) ?></p>
    </div>

    <div class="p-5 space-y-4">
      <!-- Total Nominal + Tombol Salin -->
      <div class="bg-sage-bg border border-sage-border rounded-2xl p-3.5 text-center">
        <span class="text-[11px] font-semibold text-sage-muted uppercase">Total Yang Harus Dibayar</span>
        <div class="flex items-center justify-center gap-2 mt-1">
          <span class="font-mono font-extrabold text-2xl text-brand"><?= formatRp($ord['total_bayar']) ?></span>
          <button type="button" onclick="copyAmount('<?= (int)$ord['total_bayar'] ?>')" title="Salin nominal" class="p-1.5 rounded-lg bg-white border border-sage-border hover:bg-brand-light text-sage-muted hover:text-brand">
            <span class="material-symbols-outlined text-[16px]">content_copy</span>
          </button>
        </div>
        <span id="copy-toast" class="hidden text-[11px] text-brand font-semibold">Nominal disalin!</span>
      </div>

      <!-- Gambar QRIS Asli Penjual -->
      <div class="bg-white border-2 border-dashed border-sage-border rounded-2xl p-4 flex flex-col items-center">
        <img src="<?= e($qrisSrc) ?>?v=<?= @filemtime(__DIR__ . '/' . $qrisSrc) ?: time() ?>" alt="QRIS <?= e($settings['nama_warung']) ?>" class="w-full max-w-[260px] rounded-xl object-contain">
        <p class="text-[11px] text-sage-muted text-center mt-2.5">
          Scan QRIS di atas via GoPay, OVO, DANA, ShopeePay, atau m-Banking sesuai nominal tepat.
        </p>
      </div>

      <!-- Ringkasan Singkat -->
      <div class="text-xs bg-sage-bg/70 rounded-xl p-3 space-y-1 border border-sage-border/70">
        <div class="flex justify-between gap-2">
          <span class="text-sage-muted shrink-0">Layanan:</span>
          <span class="font-semibold text-right"><?= e($layananLabel) ?></span>
        </div>
        <div class="flex justify-between gap-2">
          <span class="text-sage-muted shrink-0">Jumlah Item:</span>
          <span class="font-semibold"><?= array_sum(array_column($items, 'qty')) ?> porsi</span>
        </div>
      </div>

      <!-- Tombol Konfirmasi Transfer -->
      <form id="qris-confirm-form" method="POST" class="space-y-2.5">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="confirm_transfer">
        <input type="hidden" name="nomor_antrean" value="<?= e($ord['nomor_antrean']) ?>">
        <button id="btn-confirm-qris" type="submit" class="w-full min-h-[46px] bg-brand hover:bg-brand-hover disabled:opacity-60 text-white font-bold text-sm rounded-xl flex items-center justify-center gap-2 shadow-sm transition-colors">
          <span class="material-symbols-outlined text-[18px]">check_circle</span>
          <span id="lbl-confirm-qris">Saya Sudah Bayar QRIS</span>
        </button>
      </form>

      <div class="text-center pt-1">
        <a href="status.php?q=<?= urlencode($ord['nomor_antrean']) ?>" class="text-xs text-sage-muted hover:text-sage-ink underline">Cek status antrean</a>
      </div>
    </div>
  </div>
</main>

<script>
// Salin nominal transfer ke clipboard
function copyAmount(val) {
  if (navigator.clipboard) {
    navigator.clipboard.writeText(val).then(() => {
      const t = document.getElementById('copy-toast');
      t.classList.remove('hidden');
      setTimeout(() => t.classList.add('hidden'), 1800);
    });
  }
}

// Cegah klik ganda saat konfirmasi transfer
document.getElementById('qris-confirm-form').addEventListener('submit', function() {
  const btn = document.getElementById('btn-confirm-qris');
  const lbl = document.getElementById('lbl-confirm-qris');
  if (btn) btn.disabled = true;
  if (lbl) lbl.textContent = 'Mengirim Konfirmasi...';
});
</script>
</body>
</html>