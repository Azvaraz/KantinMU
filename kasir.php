<?php
require 'config.php';
requirePenjual(); // Khusus akun penjual

$settings = getSettings($pdo);

// =========================================================================
// HANDLER POST: VERIFIKASI BAYAR, KLOTER DROP-POINT & SERAH TERIMA COUNTER
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $action = $_POST['action'] ?? '';

    // 1. ACC pembayaran (Tunai / QRIS) -> masuk antrean dapur
    if ($action === 'acc_payment') {
        $id_order = (int)($_POST['id_order'] ?? 0);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                UPDATE payments
                SET status_bayar = 'LUNAS',
                    keterangan_verifikasi = 'ACC Mbak Ayuk',
                    waktu_verifikasi = NOW()
                WHERE id_order = ? AND status_bayar IN ('MENUNGGU_ACC', 'BELUM_BAYAR')
            ")->execute([$id_order]);

            $updOrd = $pdo->prepare("
                UPDATE orders
                SET status_pesanan = 'DIPROSES'
                WHERE id_order = ? AND status_pesanan = 'MENUNGGU_BAYAR'
            ");
            $updOrd->execute([$id_order]);

            // Hitung estimasi setelah pesanan berstatus LUNAS & DIPROSES agar porsinya ikut terhitung
            if ($updOrd->rowCount() > 0) {
                $wait = getCurrentWaitEstimate($pdo);
                $pdo->prepare("UPDATE orders SET estimasi_selesai = ? WHERE id_order = ?")
                    ->execute(['~' . $wait['minutes'] . ' menit', $id_order]);
            }

            $pdo->commit();
        } catch (Exception $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // 2. Tolak pembayaran -> pesanan dibatalkan
    if ($action === 'reject_payment') {
        $id_order = (int)($_POST['id_order'] ?? 0);
        $pdo->beginTransaction();
        try {
            $updPay = $pdo->prepare("
                UPDATE payments
                SET status_bayar = 'DITOLAK', keterangan_verifikasi = 'Ditolak Mbak Ayuk'
                WHERE id_order = ? AND status_bayar IN ('BELUM_BAYAR', 'MENUNGGU_ACC')
            ");
            $updPay->execute([$id_order]);

            if ($updPay->rowCount() > 0) {
                $pdo->prepare("
                    UPDATE orders
                    SET status_pesanan = 'BATAL', delivery_status = '-', estimasi_selesai = '-'
                    WHERE id_order = ? AND status_pesanan = 'MENUNGGU_BAYAR'
                ")->execute([$id_order]);
            }
            $pdo->commit();
        } catch (Exception $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // 3. Berangkatkan kloter Drop-Point yang makanannya sudah SIAP
    if ($action === 'dispatch_dp') {
        $id_dp = (int)($_POST['id_droppoint'] ?? 0);
        $jam = trim((string)($_POST['jam_kloter'] ?? '-'));
        if ($jam === '') $jam = '-';
        $pdo->prepare("
            UPDATE orders o
            JOIN payments p ON o.id_order = p.id_order
            SET o.delivery_status = 'SEDANG_DIANTAR'
            WHERE o.tipe_layanan = 'droppoint'
              AND o.id_droppoint = ?
              AND COALESCE(NULLIF(o.jam_kloter, ''), '-') = ?
              AND p.status_bayar = 'LUNAS'
              AND o.status_pesanan = 'SIAP'
              AND o.delivery_status = 'SIAP_KLOTER'
        ")->execute([$id_dp, $jam]);
    }

    // 4. Tandai kloter Drop-Point sudah sampai di gedung tujuan
    if ($action === 'finish_dp') {
        $id_dp = (int)($_POST['id_droppoint'] ?? 0);
        $jam = trim((string)($_POST['jam_kloter'] ?? '-'));
        if ($jam === '') $jam = '-';
        $pdo->prepare("
            UPDATE orders
            SET status_pesanan = 'SELESAI', delivery_status = 'SELESAI'
            WHERE tipe_layanan = 'droppoint'
              AND id_droppoint = ?
              AND COALESCE(NULLIF(jam_kloter, ''), '-') = ?
              AND status_pesanan = 'SIAP'
              AND delivery_status = 'SEDANG_DIANTAR'
        ")->execute([$id_dp, $jam]);
    }

    // 5. Tandai pesanan Self-Pickup sudah diambil pembeli di counter
    if ($action === 'finish_pickup') {
        $id_order = (int)($_POST['id_order'] ?? 0);
        $pdo->prepare("UPDATE orders SET status_pesanan = 'SELESAI' WHERE id_order = ? AND tipe_layanan = 'pickup' AND status_pesanan = 'SIAP'")
            ->execute([$id_order]);
    }

    header('Location: kasir.php');
    exit;
}

// =========================================================================
// QUERY KPI HARI INI, ANTREAN VERIFIKASI, KLOTER & PICKUP SIAP
// =========================================================================
$today = date('Y-m-d');
$kpiStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN p.status_bayar = 'LUNAS' AND o.status_pesanan != 'BATAL' THEN p.jumlah_bayar ELSE 0 END), 0) AS omzet_hari_ini,
        SUM(CASE WHEN p.status_bayar = 'LUNAS' AND o.status_pesanan != 'BATAL' THEN 1 ELSE 0 END) AS trx_hari_ini,
        SUM(CASE WHEN p.status_bayar = 'LUNAS' AND o.status_pesanan != 'BATAL' AND p.metode_bayar = 'QRIS' THEN 1 ELSE 0 END) AS qris_hari_ini,
        SUM(CASE WHEN p.status_bayar = 'LUNAS' AND o.status_pesanan != 'BATAL' AND p.metode_bayar = 'TUNAI' THEN 1 ELSE 0 END) AS tunai_hari_ini
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE DATE(o.created_at) = ?
");
$kpiStmt->execute([$today]);
$kpi = $kpiStmt->fetch();

$pendingPayments = $pdo->query("
    SELECT o.*, p.metode_bayar, p.status_bayar, p.keterangan_verifikasi, dp.nama_titik_gedung
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    LEFT JOIN drop_point dp ON o.id_droppoint = dp.id_droppoint
    WHERE p.status_bayar IN ('MENUNGGU_ACC', 'BELUM_BAYAR') AND o.status_pesanan = 'MENUNGGU_BAYAR'
    ORDER BY (p.status_bayar = 'MENUNGGU_ACC') DESC, o.id_order ASC
")->fetchAll();

// Kelompokkan Drop-Point aktif berdasarkan gedung + jam kloter
$dpGroups = $pdo->query("
    SELECT dp.id_droppoint,
           dp.nama_titik_gedung,
           COALESCE(NULLIF(o.jam_kloter, ''), '-') AS jam_kloter_pilih,
           COUNT(o.id_order) AS jml_total,
           SUM(CASE WHEN o.status_pesanan = 'DIPROSES' THEN 1 ELSE 0 END) AS jml_masak,
           SUM(CASE WHEN o.status_pesanan = 'SIAP' AND o.delivery_status = 'SIAP_KLOTER' THEN 1 ELSE 0 END) AS jml_siap_antar,
           SUM(CASE WHEN o.status_pesanan = 'SIAP' AND o.delivery_status = 'SEDANG_DIANTAR' THEN 1 ELSE 0 END) AS jml_diantar,
           GROUP_CONCAT(CONCAT('#', o.nomor_antrean, ' (', o.nama_pembeli, ')') ORDER BY o.id_order ASC SEPARATOR ', ') AS daftar_antrean
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    JOIN drop_point dp ON o.id_droppoint = dp.id_droppoint
    WHERE o.tipe_layanan = 'droppoint'
      AND p.status_bayar = 'LUNAS'
      AND o.status_pesanan IN ('DIPROSES', 'SIAP')
    GROUP BY dp.id_droppoint, dp.nama_titik_gedung, COALESCE(NULLIF(o.jam_kloter, ''), '-')
    ORDER BY dp.id_droppoint ASC, jam_kloter_pilih ASC
")->fetchAll();

$readyPickups = $pdo->query("
    SELECT o.*, p.metode_bayar
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE o.tipe_layanan = 'pickup' AND o.status_pesanan = 'SIAP'
    ORDER BY o.id_order ASC
")->fetchAll();

renderHead('Kasir & Kloter — Penjual');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<main id="kasir-main" class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
  <div class="flex flex-wrap items-center justify-between gap-3">
    <div>
      <h1 class="font-extrabold text-xl">Kasir &amp; Distribusi Kloter — <?= e($settings['nama_penjual']) ?></h1>
      <p class="text-xs text-sage-muted">Verifikasi pembayaran 1-klik (Tunai &amp; QRIS), serah terima Self-Pickup, dan kloter Drop-Point per jam.</p>
    </div>
    <a href="laporan.php" class="px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Lihat Laporan Lengkap</a>
  </div>

  <!-- Ringkasan Hari Ini -->
  <section class="grid grid-cols-1 sm:grid-cols-3 gap-4">
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Omzet Lunas Hari Ini</span>
      <p class="font-mono font-extrabold text-2xl text-brand mt-1"><?= formatRp($kpi['omzet_hari_ini']) ?></p>
      <span class="text-[11px] text-sage-muted"><?= (int)$kpi['trx_hari_ini'] ?> transaksi (<?= (int)$kpi['qris_hari_ini'] ?> QRIS · <?= (int)$kpi['tunai_hari_ini'] ?> Tunai)</span>
    </div>
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Menunggu Verifikasi Bayar</span>
      <p class="font-mono font-extrabold text-2xl text-amber-700 mt-1"><?= count($pendingPayments) ?> Pesanan</p>
      <span class="text-[11px] text-sage-muted">Tunai Counter &amp; Konfirmasi QRIS</span>
    </div>
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Siap Diambil (Counter)</span>
      <p class="font-mono font-extrabold text-2xl text-sage-ink mt-1"><?= count($readyPickups) ?> Pesanan</p>
      <span class="text-[11px] text-sage-muted">Sudah selesai dimasak di dapur</span>
    </div>
  </section>

  <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
    <!-- Verifikasi Pembayaran 1-Klik -->
    <section class="lg:col-span-6 bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-base mb-4 flex items-center gap-2">
        <span class="material-symbols-outlined text-brand">verified</span>Verifikasi Pembayaran 1-Klik
      </h2>
      <div class="space-y-3">
        <?php if (empty($pendingPayments)): ?>
          <p class="text-sm text-sage-muted py-8 text-center">Semua pembayaran sudah diverifikasi.</p>
        <?php else: foreach ($pendingPayments as $o):
          $isQris = ($o['metode_bayar'] === 'QRIS');
          $waitingBuyer = ($o['status_bayar'] === 'BELUM_BAYAR');
          $layananInfo = ($o['tipe_layanan'] === 'droppoint')
              ? 'Drop-Point: ' . ($o['nama_titik_gedung'] ?: '-') . (!empty($o['jam_kloter']) ? ' · Kloter ' . $o['jam_kloter'] . ' WIB' : '')
              : 'Self-Pickup (Counter)';
        ?>
          <div class="p-4 rounded-xl bg-sage-bg border border-sage-border flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <a href="status.php?q=<?= urlencode($o['nomor_antrean']) ?>" class="font-mono font-extrabold text-sm text-brand hover:underline">#<?= e($o['nomor_antrean']) ?></a>
                <span class="font-bold text-sm"><?= e($o['nama_pembeli']) ?></span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $isQris ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800' ?>">
                  <?= e($o['metode_bayar']) ?>
                </span>
              </div>
              <p class="text-xs text-sage-muted mt-1">
                Total: <strong class="font-mono text-sage-ink"><?= formatRp($o['total_bayar']) ?></strong>
                · <?= $waitingBuyer ? 'Pembeli di halaman QRIS' : e($o['keterangan_verifikasi'] ?: 'Siap di-ACC') ?>
              </p>
              <p class="text-[11px] text-sage-muted mt-0.5"><?= e($layananInfo) ?></p>
            </div>
            <div class="flex gap-2 shrink-0">
              <form method="POST" onsubmit="return confirm('Tolak pesanan #<?= e($o['nomor_antrean']) ?>?')">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject_payment">
                <input type="hidden" name="id_order" value="<?= (int)$o['id_order'] ?>">
                <button type="submit" class="px-3 py-2 rounded-xl bg-white hover:bg-red-50 text-red-700 border border-red-200 text-xs font-semibold">Tolak</button>
              </form>
              <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="acc_payment">
                <input type="hidden" name="id_order" value="<?= (int)$o['id_order'] ?>">
                <button type="submit" class="px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">ACC Lunas</button>
              </form>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </section>

    <!-- Kanan: Kloter Drop-Point & Siap Diambil Counter -->
    <div class="lg:col-span-6 space-y-6">
      <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
        <h2 class="font-bold text-base mb-4 flex items-center gap-2">
          <span class="material-symbols-outlined text-brand">delivery_dining</span>Pengantaran Kloter Aktif (Drop-Point)
        </h2>
        <div class="space-y-3">
          <?php if (empty($dpGroups)): ?>
            <p class="text-sm text-sage-muted py-6 text-center">Belum ada pesanan Drop-Point aktif saat ini.</p>
          <?php else: foreach ($dpGroups as $g):
            $jamDisplay = ($g['jam_kloter_pilih'] !== '-') ? 'Kloter ' . $g['jam_kloter_pilih'] . ' WIB' : 'Kloter belum dipilih';
          ?>
            <div class="p-4 rounded-xl border border-sage-border bg-sage-bg/50 space-y-2.5">
              <div class="flex flex-wrap justify-between items-center gap-2">
                <div class="flex flex-wrap items-center gap-2">
                  <strong class="text-sm text-sage-ink"><?= e($g['nama_titik_gedung']) ?></strong>
                  <span class="px-2 py-0.5 rounded-full bg-white border border-sage-border text-[11px] font-mono font-bold text-brand"><?= e($jamDisplay) ?></span>
                </div>
                <span class="text-xs font-mono font-bold text-brand"><?= (int)$g['jml_total'] ?> Paket</span>
              </div>
              <p class="text-[11px] text-sage-muted">Antrean: <?= e($g['daftar_antrean']) ?></p>
              <div class="flex flex-wrap gap-1.5 text-[11px] font-semibold">
                <?php if ((int)$g['jml_masak'] > 0): ?>
                  <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800"><?= (int)$g['jml_masak'] ?> masih dimasak</span>
                <?php endif; ?>
                <?php if ((int)$g['jml_siap_antar'] > 0): ?>
                  <span class="px-2 py-0.5 rounded-full bg-brand-light text-brand-ink"><?= (int)$g['jml_siap_antar'] ?> siap berangkat</span>
                <?php endif; ?>
                <?php if ((int)$g['jml_diantar'] > 0): ?>
                  <span class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-800"><?= (int)$g['jml_diantar'] ?> sedang diantar</span>
                <?php endif; ?>
              </div>

              <div class="flex gap-2 pt-1">
                <?php if ((int)$g['jml_siap_antar'] > 0): ?>
                  <form method="POST" class="flex-1">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="dispatch_dp">
                    <input type="hidden" name="id_droppoint" value="<?= (int)$g['id_droppoint'] ?>">
                    <input type="hidden" name="jam_kloter" value="<?= e($g['jam_kloter_pilih']) ?>">
                    <button type="submit" class="w-full min-h-[38px] rounded-xl bg-sky-700 hover:bg-sky-800 text-white text-xs font-bold">Berangkatkan Kloter (<?= (int)$g['jml_siap_antar'] ?>)</button>
                  </form>
                <?php endif; ?>
                <?php if ((int)$g['jml_diantar'] > 0): ?>
                  <form method="POST" class="flex-1">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="finish_dp">
                    <input type="hidden" name="id_droppoint" value="<?= (int)$g['id_droppoint'] ?>">
                    <input type="hidden" name="jam_kloter" value="<?= e($g['jam_kloter_pilih']) ?>">
                    <button type="submit" class="w-full min-h-[38px] rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Tandai Sudah Sampai</button>
                  </form>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </section>

      <!-- Siap Diambil Counter -->
      <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
        <h2 class="font-bold text-base mb-3 flex items-center gap-2">
          <span class="material-symbols-outlined text-brand">storefront</span>Siap Diambil di Counter (Self-Pickup)
        </h2>
        <?php if (empty($readyPickups)): ?>
          <p class="text-xs text-sage-muted py-4 text-center">Belum ada pesanan counter yang menunggu diambil.</p>
        <?php else: ?>
          <div class="space-y-2.5">
            <?php foreach ($readyPickups as $rp): ?>
              <div class="p-3 rounded-xl bg-brand-light/50 border border-sage-border flex items-center justify-between gap-2">
                <div>
                  <a href="status.php?q=<?= urlencode($rp['nomor_antrean']) ?>" class="font-mono font-extrabold text-sm text-brand hover:underline">#<?= e($rp['nomor_antrean']) ?></a>
                  <span class="font-semibold text-sm ml-1"><?= e($rp['nama_pembeli']) ?></span>
                  <span class="text-xs text-sage-muted block"><?= e($rp['metode_bayar']) ?> LUNAS</span>
                </div>
                <form method="POST">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="finish_pickup">
                  <input type="hidden" name="id_order" value="<?= (int)$rp['id_order'] ?>">
                  <button type="submit" class="px-3.5 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Sudah Diambil</button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>
  </div>
</main>

<script>
// Auto-refresh tiap 15 detik (tetap jalan walau penjual menekan Cancel di dialog Tolak)
let isSubmitting = false;
document.addEventListener('submit', (e) => {
  if (!e.defaultPrevented) {
    isSubmitting = true;
  }
});

setInterval(async () => {
  if (document.hidden || isSubmitting) return;
  try {
    const res = await fetch('kasir.php', { cache: 'no-store' });
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    const nm = doc.querySelector('#kasir-main');
    const cm = document.querySelector('#kasir-main');
    if (nm && cm && nm.innerHTML !== cm.innerHTML) cm.innerHTML = nm.innerHTML;
  } catch (e) {}
}, 15000);
</script>
</body>
</html>