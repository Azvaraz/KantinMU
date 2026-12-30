<?php
require 'config.php';
requirePenjual(); // Khusus akun penjual (Mbak Ayuk)

$settings = getSettings($pdo);

// =========================================================================
// FILTER PERIODE TANGGAL & METODE BAYAR (DENGAN VALIDASI FORMAT TANGGAL)
// =========================================================================
$defaultStart = date('Y-m-d', strtotime('-7 days'));
$defaultEnd = date('Y-m-d');
$start = (isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start'])) ? $_GET['start'] : $defaultStart;
$end   = (isset($_GET['end'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end']))   ? $_GET['end']   : $defaultEnd;
if ($start > $end) {
    [$start, $end] = [$end, $start]; // Tukar otomatis jika tanggal mulai lebih besar dari tanggal akhir
}
$metodeFilter = $_GET['metode'] ?? 'SEMUA';

$where = "DATE(o.created_at) BETWEEN ? AND ?";
$params = [$start, $end];
if ($metodeFilter === 'QRIS' || $metodeFilter === 'TUNAI') {
    $where .= " AND p.metode_bayar = ?";
    $params[] = $metodeFilter;
}

// Kondisi transaksi valid: sudah LUNAS dan bukan pesanan BATAL
$validPaid = "p.status_bayar = 'LUNAS' AND o.status_pesanan != 'BATAL'";

// =========================================================================
// QUERY KPI OMZET, TOTAL PORSI, MENU TERLARIS, TREN HARIAN & RIWAYAT
// =========================================================================
$kpiStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN $validPaid THEN p.jumlah_bayar ELSE 0 END), 0) AS total_omzet,
        SUM(CASE WHEN $validPaid THEN 1 ELSE 0 END) AS total_lunas,
        SUM(CASE WHEN p.status_bayar IN ('MENUNGGU_ACC','BELUM_BAYAR') AND o.status_pesanan = 'MENUNGGU_BAYAR' THEN 1 ELSE 0 END) AS total_pending,
        COALESCE(SUM(CASE WHEN $validPaid AND p.metode_bayar = 'QRIS' THEN p.jumlah_bayar ELSE 0 END), 0) AS omzet_qris,
        SUM(CASE WHEN $validPaid AND p.metode_bayar = 'QRIS' THEN 1 ELSE 0 END) AS trx_qris,
        COALESCE(SUM(CASE WHEN $validPaid AND p.metode_bayar = 'TUNAI' THEN p.jumlah_bayar ELSE 0 END), 0) AS omzet_tunai,
        SUM(CASE WHEN $validPaid AND p.metode_bayar = 'TUNAI' THEN 1 ELSE 0 END) AS trx_tunai
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE $where
");
$kpiStmt->execute($params);
$kpi = $kpiStmt->fetch();

// Total porsi terjual pada rentang tanggal terpilih
$itemStmt = $pdo->prepare("
    SELECT COALESCE(SUM(oi.qty), 0)
    FROM order_item oi
    JOIN orders o ON oi.id_order = o.id_order
    JOIN payments p ON o.id_order = p.id_order
    WHERE $where AND $validPaid
");
$itemStmt->execute($params);
$totalItemTerjual = (int)$itemStmt->fetchColumn();

// 6 menu terlaris berdasarkan jumlah porsi
$topStmt = $pdo->prepare("
    SELECT oi.nama_menu_snapshot AS nama_menu, SUM(oi.qty) AS qty_terjual, SUM(oi.qty * oi.harga_satuan) AS subtotal
    FROM order_item oi
    JOIN orders o ON oi.id_order = o.id_order
    JOIN payments p ON o.id_order = p.id_order
    WHERE $where AND $validPaid
    GROUP BY oi.id_menu, oi.nama_menu_snapshot
    ORDER BY qty_terjual DESC
    LIMIT 6
");
$topStmt->execute($params);
$topMenus = $topStmt->fetchAll();

// Data tren omzet harian untuk grafik batang Chart.js
$trendStmt = $pdo->prepare("
    SELECT DATE(o.created_at) AS tgl, SUM(p.jumlah_bayar) AS omzet
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE $where AND $validPaid
    GROUP BY DATE(o.created_at)
    ORDER BY tgl ASC
");
$trendStmt->execute($params);
$trends = $trendStmt->fetchAll();

// Tabel riwayat transaksi (dibatasi 100 transaksi terbaru agar halaman tetap ringan)
$historyStmt = $pdo->prepare("
    SELECT o.*, p.metode_bayar, p.status_bayar
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE $where
    ORDER BY o.id_order DESC
    LIMIT 100
");
$historyStmt->execute($params);
$history =$historyStmt->fetchAll();

renderHead('Laporan Penjualan — Penjual');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<main class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
  <!-- Header & Form Filter Periode -->
  <div class="flex flex-wrap items-center justify-between gap-4">
    <div>
      <h1 class="font-extrabold text-xl">Laporan Penjualan — <?= e($settings['nama_penjual']) ?></h1>
      <p class="text-xs text-sage-muted">Rekap omzet lunas, perbandingan QRIS vs Tunai, menu terlaris, dan riwayat transaksi.</p>
    </div>

    <form method="GET" class="flex flex-wrap items-center gap-2 text-xs">
      <input type="date" name="start" value="<?= e($start) ?>" class="rounded-xl border-sage-border text-xs">
      <span class="text-sage-muted">s/d</span>
      <input type="date" name="end" value="<?= e($end) ?>" class="rounded-xl border-sage-border text-xs">
      <select name="metode" class="rounded-xl border-sage-border text-xs">
        <option value="SEMUA" <?= $metodeFilter === 'SEMUA' ? 'selected' : '' ?>>Semua Metode</option>
        <option value="QRIS" <?= $metodeFilter === 'QRIS' ? 'selected' : '' ?>>QRIS</option>
        <option value="TUNAI" <?= $metodeFilter === 'TUNAI' ? 'selected' : '' ?>>Tunai</option>
      </select>
      <button type="submit" class="px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white font-bold">Filter</button>
      <a href="laporan.php?start=<?= date('Y-m-d') ?>&end=<?= date('Y-m-d') ?>" class="px-3 py-2 rounded-xl bg-white border border-sage-border font-semibold hover:bg-sage-soft">Hari Ini</a>
      <a href="laporan.php?start=<?= date('Y-m-d', strtotime('-30 days')) ?>&end=<?= date('Y-m-d') ?>" class="px-3 py-2 rounded-xl bg-white border border-sage-border font-semibold hover:bg-sage-soft">30 Hari</a>
    </form>
  </div>

  <!-- Kartu Ringkasan KPI -->
  <section class="grid grid-cols-2 lg:grid-cols-4 gap-4">
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Total Omzet Lunas</span>
      <p class="font-mono font-extrabold text-xl sm:text-2xl text-brand mt-1"><?= formatRp($kpi['total_omzet']) ?></p>
      <span class="text-[11px] text-sage-muted"><?= (int)$kpi['total_lunas'] ?> lunas · <?= (int)$kpi['total_pending'] ?> pending</span>
    </div>
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Pendapatan QRIS</span>
      <p class="font-mono font-extrabold text-xl sm:text-2xl text-sky-700 mt-1"><?= formatRp($kpi['omzet_qris']) ?></p>
      <span class="text-[11px] text-sage-muted"><?= (int)$kpi['trx_qris'] ?> transaksi</span>
    </div>
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Pendapatan Tunai</span>
      <p class="font-mono font-extrabold text-xl sm:text-2xl text-amber-700 mt-1"><?= formatRp($kpi['omzet_tunai']) ?></p>
      <span class="text-[11px] text-sage-muted"><?= (int)$kpi['trx_tunai'] ?> transaksi</span>
    </div>
    <div class="bg-white p-4 rounded-2xl border border-sage-border shadow-sm">
      <span class="text-xs text-sage-muted">Total Porsi Terjual</span>
      <p class="font-mono font-extrabold text-xl sm:text-2xl text-sage-ink mt-1"><?= $totalItemTerjual ?> Porsi</p>
      <span class="text-[11px] text-sage-muted">Rentang tanggal terpilih</span>
    </div>
  </section>

  <!-- Grafik Tren Harian & Proporsi Pembayaran -->
  <section class="grid grid-cols-1 lg:grid-cols-12 gap-6">
    <div class="lg:col-span-7 bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-base mb-4">Tren Omzet Harian</h2>
      <canvas id="trendChart" height="120"></canvas>
    </div>
    <div class="lg:col-span-5 bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-base mb-4">Komposisi Metode Pembayaran</h2>
      <canvas id="payChart" height="160"></canvas>
    </div>
  </section>

  <!-- Menu Terlaris & Tabel Riwayat Transaksi -->
  <section class="grid grid-cols-1 lg:grid-cols-12 gap-6">
    <div class="lg:col-span-4 bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-base mb-3">Menu Paling Laris</h2>
      <div class="divide-y divide-sage-border text-sm">
        <?php if (empty($topMenus)): ?>
          <p class="py-6 text-center text-xs text-sage-muted">Belum ada data penjualan lunas.</p>
        <?php else: foreach ($topMenus as$tm): ?>
          <div class="py-2.5 flex items-center justify-between gap-2">
            <div>
              <p class="font-semibold text-sage-ink"><?= e($tm['nama_menu']) ?></p>
              <span class="text-xs text-sage-muted"><?= (int)$tm['qty_terjual'] ?> porsi terjual</span>
            </div>
            <span class="font-mono text-xs font-bold text-brand"><?= formatRp($tm['subtotal']) ?></span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>

    <div class="lg:col-span-8 bg-white rounded-2xl border border-sage-border p-5 shadow-sm overflow-x-auto">
      <div class="flex items-center justify-between gap-2 mb-3">
        <h2 class="font-bold text-base">Riwayat Transaksi</h2>
        <span class="text-[11px] text-sage-muted">Menampilkan maks. 100 transaksi terbaru</span>
      </div>
      <table class="w-full text-left text-xs border-collapse">
        <thead>
          <tr class="border-b border-sage-border text-sage-muted">
            <th class="py-2 pr-3">Antrean</th>
            <th class="py-2 pr-3">Waktu</th>
            <th class="py-2 pr-3">Pembeli</th>
            <th class="py-2 pr-3">Layanan</th>
            <th class="py-2 pr-3">Metode</th>
            <th class="py-2 pr-3">Bayar</th>
            <th class="py-2 pr-3">Order</th>
            <th class="py-2 text-right">Total</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-sage-border">
          <?php if (empty($history)): ?>
            <tr><td colspan="8" class="py-8 text-center text-sage-muted">Belum ada transaksi pada periode ini.</td></tr>
          <?php else: foreach ($history as$h): ?>
            <tr class="hover:bg-sage-bg/60">
              <td class="py-2.5 pr-3 font-mono font-bold"><a href="status.php?q=<?= urlencode($h['nomor_antrean']) ?>" class="text-brand hover:underline">#<?= e($h['nomor_antrean']) ?></a></td>
              <td class="py-2.5 pr-3 font-mono whitespace-nowrap"><?= date('d/m H:i', strtotime($h['created_at'])) ?></td>
              <td class="py-2.5 pr-3 font-semibold"><?= e($h['nama_pembeli']) ?></td>
              <td class="py-2.5 pr-3"><?= $h['tipe_layanan'] === 'droppoint' ? 'Drop-Point' : 'Pickup' ?></td>
              <td class="py-2.5 pr-3">
                <span class="px-2 py-0.5 rounded-full font-bold <?= $h['metode_bayar'] === 'QRIS' ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800' ?>"><?= e($h['metode_bayar']) ?></span>
              </td>
              <td class="py-2.5 pr-3"><?= e($h['status_bayar']) ?></td>
              <td class="py-2.5 pr-3"><?= e($h['status_pesanan']) ?></td>
              <td class="py-2.5 text-right font-mono font-bold"><?= formatRp($h['total_bayar']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>

<script>
// Inisialisasi grafik batang tren omzet harian
new Chart(document.getElementById('trendChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($trends, 'tgl')) ?>,
    datasets: [{
      label: 'Omzet (Rp)',
      data: <?= json_encode(array_map('floatval', array_column($trends, 'omzet'))) ?>,
      backgroundColor: '#1F6F4A',
      borderRadius: 8
    }]
  },
  options: { responsive: true, plugins: { legend: { display: false } } }
});

// Inisialisasi grafik donat perbandingan omzet QRIS vs Tunai
new Chart(document.getElementById('payChart'), {
  type: 'doughnut',
  data: {
    labels: ['QRIS', 'Tunai'],
    datasets: [{
      data: [<?= (float)$kpi['omzet_qris'] ?>, <?= (float)$kpi['omzet_tunai'] ?>],
      backgroundColor: ['#0369A1', '#B45309']
    }]
  },
  options: { responsive: true }
});
</script>
</body>
</html>