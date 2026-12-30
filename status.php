<?php
require 'config.php';

$u = currentUser();
$isSeller = isPenjual();
$settings = getSettings($pdo);
$lookupError = '';

// =========================================================================
// HANDLER POST: LACAK MANUAL GUEST, KONFIRMASI SELESAI & BATALKAN PESANAN
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['action'] ?? '';

    // Pencarian manual pesanan untuk Guest (verifikasi Nomor Antrean + No. HP)
    if ($action === 'lookup_guest' && !$isSeller) {
        $qInput = strtoupper(ltrim(trim((string)($_POST['lookup_q'] ?? '')), '#'));
        $hpInput = normalizePhone((string)($_POST['lookup_hp'] ?? ''));

        if ($qInput === '' || strlen($hpInput) < 8) {
            $lookupError = 'Masukkan Nomor Antrean (contoh: A-1) dan No. HP pemesan dengan benar.';
        } else {
            $findG = $pdo->prepare("SELECT nomor_antrean, no_hp FROM orders WHERE UPPER(nomor_antrean) = ? LIMIT 1");
            $findG->execute([$qInput]);
            $rowG = $findG->fetch();

            if ($rowG && normalizePhone((string)$rowG['no_hp']) === $hpInput) {
                if (!in_array($rowG['nomor_antrean'], $_SESSION['guest_queues'], true)) {
                    $_SESSION['guest_queues'][] = $rowG['nomor_antrean'];
                }
                header('Location: status.php?q=' . urlencode($rowG['nomor_antrean']));
                exit;
            } else {
                $lookupError = 'Pesanan tidak ditemukan atau No. HP tidak cocok dengan nomor antrean tersebut.';
            }
        }
    } else {
        $q = trim($_POST['nomor_antrean'] ?? '');

        if ($q !== '') {
            $find = $pdo->prepare("
                SELECT o.*, p.status_bayar
                FROM orders o
                LEFT JOIN payments p ON o.id_order = p.id_order
                WHERE o.nomor_antrean = ?
            ");
            $find->execute([$q]);
            $target = $find->fetch();

            // Validasi kepemilikan pesanan sebelum mengubah status
            if ($target && canAccessOrder($target, $u)) {
                // Konfirmasi pesanan selesai:
                // - Self-Pickup boleh selesai saat SIAP
                // - Drop-Point HANYA boleh selesai setelah kloter diberangkatkan (SEDANG_DIANTAR)
                if ($action === 'complete') {
                    $canComplete = ($target['tipe_layanan'] === 'droppoint')
                        ? ($target['status_pesanan'] === 'SIAP' && $target['delivery_status'] === 'SEDANG_DIANTAR')
                        : ($target['status_pesanan'] === 'SIAP');

                    if ($canComplete) {
                        $pdo->prepare("
                            UPDATE orders
                            SET status_pesanan = 'SELESAI',
                                delivery_status = IF(tipe_layanan = 'droppoint', 'SELESAI', '-')
                            WHERE id_order = ?
                        ")->execute([$target['id_order']]);
                    }
                }

                // Pembatalan pesanan (Pembeli hanya sebelum LUNAS; Penjual selama belum SELESAI)
                if ($action === 'cancel') {
                    $canCancel = $isSeller
                        ? !in_array($target['status_pesanan'], ['SELESAI', 'BATAL'], true)
                        : ($target['status_pesanan'] === 'MENUNGGU_BAYAR' && $target['status_bayar'] !== 'LUNAS');

                    if ($canCancel) {
                        $cancelNote = ($isSeller && $target['status_bayar'] === 'LUNAS')
                            ? 'Dibatalkan penjual (cek refund)'
                            : 'Pesanan dibatalkan';

                        $pdo->beginTransaction();
                        try {
                            $pdo->prepare("UPDATE orders SET status_pesanan = 'BATAL', delivery_status = '-', estimasi_selesai = '-' WHERE id_order = ?")
                                ->execute([$target['id_order']]);
                            $pdo->prepare("UPDATE payments SET status_bayar = 'DITOLAK', keterangan_verifikasi = ? WHERE id_order = ?")
                                ->execute([$cancelNote, $target['id_order']]);
                            $pdo->commit();
                        } catch (Exception $ex) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                        }
                    }
                }
            }
        }

        header('Location: status.php?q=' . urlencode($q));
        exit;
    }
}

// =========================================================================
// DAFTAR ANTREAN YANG BOLEH DILIHAT OLEH SESI AKTIF
// =========================================================================
if ($isSeller) {
    $allOrders = $pdo->query("SELECT nomor_antrean, nama_pembeli, tipe_layanan, status_pesanan FROM orders ORDER BY id_order DESC LIMIT 60")->fetchAll();
} elseif (isPengguna()) {
    $aoStmt = $pdo->prepare("SELECT nomor_antrean, nama_pembeli, tipe_layanan, status_pesanan FROM orders WHERE id_user = ? ORDER BY id_order DESC LIMIT 30");
    $aoStmt->execute([$u['id_user']]);
    $allOrders = $aoStmt->fetchAll();
} elseif (!empty($_SESSION['guest_queues'])) {
    $in = implode(',', array_fill(0, count($_SESSION['guest_queues']), '?'));
    $aoStmt = $pdo->prepare("SELECT nomor_antrean, nama_pembeli, tipe_layanan, status_pesanan FROM orders WHERE nomor_antrean IN ($in) ORDER BY id_order DESC");
    $aoStmt->execute(array_values($_SESSION['guest_queues']));
    $allOrders = $aoStmt->fetchAll();
} else {
    $allOrders = [];
}

$statusLabelMap = [
    'MENUNGGU_BAYAR' => 'Menunggu Bayar',
    'DIPROSES'       => 'Dimasak',
    'SIAP'           => 'Siap',
    'SELESAI'        => 'Selesai',
    'BATAL'          => 'Batal',
];

$deliveryLabelMap = [
    'MENUNGGU_MASAK' => 'Menunggu Dimasak',
    'SIAP_KLOTER'    => 'Menunggu Keberangkatan Kloter',
    'SEDANG_DIANTAR' => 'Sedang Diantar',
    'SELESAI'        => 'Sudah Sampai',
];

$requestedQ = trim($_GET['q'] ?? '');
$selectedQ = $requestedQ !== '' ? $requestedQ : ($allOrders[0]['nomor_antrean'] ?? '');
$ord = null;

// Ambil detail lengkap pesanan yang dipilih
if ($selectedQ !== '') {
    $stmt = $pdo->prepare("
        SELECT o.*, p.metode_bayar, p.status_bayar, p.keterangan_verifikasi, p.waktu_verifikasi,
               dp.nama_titik_gedung, dp.jadwal_kloter, pr.nama_promo, pr.potongan_persen
        FROM orders o
        LEFT JOIN payments p ON o.id_order = p.id_order
        LEFT JOIN drop_point dp ON o.id_droppoint = dp.id_droppoint
        LEFT JOIN promos pr ON o.id_promo = pr.id_promo
        WHERE o.nomor_antrean = ?
    ");
    $stmt->execute([$selectedQ]);
    $cand = $stmt->fetch();
    if ($cand && canAccessOrder($cand, $u)) {
        $ord = $cand;
    }
}

$items = [];
$slotLabel = '-';
$layananText = 'Self-Pickup (Ambil di Counter)';
$promoLabel = 'Diskon Promo';

if ($ord) {
    $iStmt = $pdo->prepare("SELECT * FROM order_item WHERE id_order = ? ORDER BY id_item ASC");
    $iStmt->execute([$ord['id_order']]);
    $items = $iStmt->fetchAll();

    if ($ord['tipe_layanan'] === 'droppoint') {
        $slotLabel = !empty($ord['jam_kloter'])
            ? 'Kloter ' . $ord['jam_kloter'] . ' WIB'
            : ($ord['jadwal_kloter'] ?: '-');
        $layananText = 'Drop-Point: ' . ($ord['nama_titik_gedung'] ?: '-') . ' (' . $slotLabel . ')';
    }

    // Tampilkan nama dan persentase promo asli dari database jika tersedia
    if (!empty($ord['nama_promo'])) {
        $promoLabel = $ord['nama_promo'] . (!empty($ord['potongan_persen']) ? ' (-' . (int)$ord['potongan_persen'] . '%)' : '');
    }
}

renderHead($isSeller ? 'Monitor Antrean — Penjual' : 'Lacak Antrean');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<main class="max-w-xl mx-auto px-4 py-6 space-y-4">
  <!-- Selector Antrean & Tombol Batalkan -->
  <div class="bg-white rounded-2xl border border-sage-border p-3.5 shadow-sm flex flex-wrap items-center justify-between gap-2.5">
    <form method="GET" class="flex items-center gap-2 flex-1 min-w-0">
      <label class="text-xs font-semibold text-sage-muted shrink-0">Antrean:</label>
      <select name="q" onchange="this.form.submit()" class="flex-1 min-w-0 rounded-xl border-sage-border text-xs font-mono font-bold focus:border-brand focus:ring-brand" <?= empty($allOrders) ? 'disabled' : '' ?>>
        <?php if (empty($allOrders)): ?>
          <option value="">Belum ada pesanan</option>
        <?php else: foreach ($allOrders as $ao):
          $shortStatus = $statusLabelMap[$ao['status_pesanan']] ?? $ao['status_pesanan'];
        ?>
          <option value="<?= e($ao['nomor_antrean']) ?>" <?= $ao['nomor_antrean'] === $selectedQ ? 'selected' : '' ?>>
            #<?= e($ao['nomor_antrean']) ?> — <?= e($ao['nama_pembeli']) ?> (<?= $ao['tipe_layanan'] === 'droppoint' ? 'Drop-Point' : 'Pickup' ?>) [<?= e($shortStatus) ?>]
          </option>
        <?php endforeach; endif; ?>
      </select>
    </form>

    <?php
      $canShowCancel = false;
      $cancelConfirm = '';
      if ($ord) {
          $canShowCancel = $isSeller
              ? !in_array($ord['status_pesanan'], ['SELESAI', 'BATAL'], true)
              : ($ord['status_pesanan'] === 'MENUNGGU_BAYAR' && $ord['status_bayar'] !== 'LUNAS');

          if ($isSeller && $ord['status_bayar'] === 'LUNAS') {
              $cancelConfirm = 'Batalkan pesanan #' . $ord['nomor_antrean'] . '? Pesanan ini sudah LUNAS — pastikan pengembalian dana (refund) dilakukan ke pembeli.';
          } else {
              $cancelConfirm = 'Batalkan pesanan #' . $ord['nomor_antrean'] . '?';
          }
      }
    ?>
    <?php if ($canShowCancel): ?>
      <form method="POST" onsubmit="return confirm(<?= e(json_encode($cancelConfirm)) ?>)">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="cancel">
        <input type="hidden" name="nomor_antrean" value="<?= e($ord['nomor_antrean']) ?>">
        <button type="submit" class="px-3 py-2 rounded-xl bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 text-xs font-bold whitespace-nowrap">Batalkan</button>
      </form>
    <?php endif; ?>
  </div>

  <!-- Kartu Detail Status Pesanan -->
  <?php if ($ord):
    $isCancelled  = ($ord['status_pesanan'] === 'BATAL');
    $isPaid       = ($ord['status_bayar'] === 'LUNAS' && !$isCancelled);
    $isUnpaidQris = ($ord['metode_bayar'] === 'QRIS' && $ord['status_bayar'] === 'BELUM_BAYAR' && !$isCancelled);
    $isCooking    = ($ord['status_pesanan'] === 'DIPROSES');
    $isReady      = in_array($ord['status_pesanan'], ['SIAP', 'SELESAI'], true);
    $isDone       = ($ord['status_pesanan'] === 'SELESAI');
    $deliveryLabel = $deliveryLabelMap[$ord['delivery_status']] ?? $ord['delivery_status'];

    // Tombol selesai hanya muncul saat Pickup SIAP, atau Drop-Point SEDANG_DIANTAR
    $canConfirmComplete = !$isDone && !$isCancelled && (
        $ord['tipe_layanan'] === 'droppoint'
            ? ($ord['status_pesanan'] === 'SIAP' && $ord['delivery_status'] === 'SEDANG_DIANTAR')
            : ($ord['status_pesanan'] === 'SIAP')
    );
  ?>
    <div id="status-card" class="bg-white rounded-3xl border border-sage-border p-5 sm:p-6 shadow-sm space-y-5">
      <!-- Header Nomor Antrean & Badge Status -->
      <div class="flex items-start justify-between gap-3 pb-4 border-b border-sage-border">
        <div>
          <span class="text-[11px] font-bold uppercase tracking-wider text-sage-muted">Nomor Antrean</span>
          <h1 class="font-mono font-extrabold text-4xl mt-0.5 <?= $isCancelled ? 'text-red-700 line-through' : 'text-brand' ?>">#<?= e($ord['nomor_antrean']) ?></h1>
          <p class="text-[11px] text-sage-muted mt-1"><?= date('d M Y, H:i', strtotime($ord['created_at'])) ?> WIB</p>
        </div>

        <div class="text-right space-y-1.5">
          <?php if ($isCancelled): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-red-100 text-red-800 text-xs font-bold">Dibatalkan</span>
          <?php elseif ($isUnpaidQris): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-amber-100 text-amber-800 text-xs font-bold">Belum Bayar QRIS</span>
          <?php elseif (!$isPaid): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-amber-100 text-amber-800 text-xs font-bold">
              <?= $isSeller ? 'Menunggu Verifikasi Kasir' : 'Menunggu ACC Mbak Ayuk' ?>
            </span>
          <?php elseif ($isCooking): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-emerald-100 text-emerald-800 text-xs font-bold">Sedang Dimasak</span>
          <?php elseif (!$isDone): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-brand text-white text-xs font-bold">
              <?php if ($ord['delivery_status'] === 'SEDANG_DIANTAR'): ?>
                Kloter Sedang Diantar
              <?php elseif ($ord['tipe_layanan'] === 'droppoint'): ?>
                Siap Kloter Antar
              <?php else: ?>
                Siap Diambil
              <?php endif; ?>
            </span>
          <?php else: ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full bg-sage-soft text-sage-ink text-xs font-bold">Pesanan Selesai</span>
          <?php endif; ?>
          <p class="text-xs text-sage-muted">Estimasi: <b class="text-sage-ink"><?= e($ord['estimasi_selesai']) ?></b></p>
        </div>
      </div>

      <!-- Banner Pengingat Pembayaran QRIS -->
      <?php if ($isUnpaidQris): ?>
        <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <?php if ($isSeller): ?>
            <div class="text-xs text-amber-900">
              <p class="font-bold">Menunggu pembayaran QRIS dari pembeli</p>
              <p class="opacity-85 mt-0.5">Pembeli belum menyelesaikan scan QRIS. Cek atau verifikasi manual di halaman Kasir bila dana sudah masuk.</p>
            </div>
            <a href="kasir.php" class="px-4 py-2.5 rounded-xl bg-amber-700 hover:bg-amber-800 text-white text-xs font-bold text-center whitespace-nowrap">Cek di Kasir</a>
          <?php else: ?>
            <div class="text-xs text-amber-900">
              <p class="font-bold">Pembayaran QRIS belum diselesaikan</p>
              <p class="opacity-85 mt-0.5">Buka halaman QRIS untuk scan pembayaran atau lanjutkan prosesnya.</p>
            </div>
            <a href="bayar_qris.php?q=<?= urlencode($ord['nomor_antrean']) ?>" class="px-4 py-2.5 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold text-center whitespace-nowrap">Buka QRIS</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <!-- Banner Unduh Invoice PNG (Hanya saat LUNAS) -->
      <?php if ($isPaid): ?>
        <div class="p-4 rounded-2xl bg-brand-light border border-sage-border flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div class="flex items-start gap-2.5">
            <span class="material-symbols-outlined text-brand text-[22px] mt-0.5">receipt_long</span>
            <div class="text-xs text-brand-ink">
              <?php if ($isSeller): ?>
                <p class="font-bold">Salinan Struk Pesanan (Lunas)</p>
                <p class="opacity-85 mt-0.5">Unduh salinan invoice PNG pesanan pelanggan untuk arsip atau bukti serah terima.</p>
              <?php else: ?>
                <p class="font-bold">Pembayaran Lunas Terverifikasi</p>
                <p class="opacity-85 mt-0.5">Simpan bukti struk PNG ini ke galeri untuk pengambilan pesanan.</p>
              <?php endif; ?>
            </div>
          </div>
          <button type="button" onclick="downloadInvoicePNG()" class="px-4 py-2.5 rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold inline-flex items-center justify-center gap-1.5 shadow-sm shrink-0">
            <span class="material-symbols-outlined text-[16px]">download</span>
            <span><?= $isSeller ? 'Unduh Struk (PNG)' : 'Unduh Invoice (PNG)' ?></span>
          </button>
        </div>
      <?php endif; ?>

      <!-- Timeline 3 Tahap Proses Pesanan -->
      <ol class="relative border-l-2 <?= $isCancelled ? 'border-red-300' : ($isPaid ? 'border-brand' : 'border-sage-border') ?> ml-3 space-y-5">
        <li class="ml-5">
          <span class="absolute -left-[9px] w-4 h-4 rounded-full border-2 border-white <?= $isCancelled ? 'bg-red-500' : ($isPaid ? 'bg-brand' : 'bg-amber-500') ?>"></span>
          <h3 class="font-bold text-sm">1. Pembayaran (<?= e($ord['metode_bayar']) ?> · <?= e($ord['status_bayar']) ?>)</h3>
          <p class="text-xs text-sage-muted mt-0.5">
            <?php if ($isCancelled): ?>
              <?= !empty($ord['keterangan_verifikasi']) ? e($ord['keterangan_verifikasi']) : 'Pesanan dibatalkan.' ?>
            <?php elseif ($isPaid): ?>
              <?= $isSeller ? 'Pembayaran terverifikasi' : 'Terverifikasi' ?><?= !empty($ord['keterangan_verifikasi']) ? ' (' . e($ord['keterangan_verifikasi']) . ')' : '' ?> <?= $isSeller ? 'dan tiket sudah diteruskan ke Layar Dapur.' : 'dan diteruskan ke dapur.' ?>
            <?php elseif ($isUnpaidQris): ?>
              <?= $isSeller ? 'Menunggu pembeli melakukan scan QRIS Warung Payung Hijau.' : 'Silakan scan QRIS Warung Payung Hijau terlebih dahulu.' ?>
            <?php else: ?>
              <?= $isSeller ? 'Verifikasi pembayaran ini melalui menu Kasir &amp; Kloter.' : 'Menunggu verifikasi 1-klik dari Mbak Ayuk di Panel Kasir.' ?>
            <?php endif; ?>
          </p>
        </li>
        <li class="ml-5 <?= $isPaid ? '' : 'opacity-45' ?>">
          <span class="absolute -left-[9px] w-4 h-4 rounded-full border-2 border-white <?= ($isPaid && ($isCooking || $isReady)) ? 'bg-brand' : 'bg-sage-border' ?>"></span>
          <h3 class="font-bold text-sm">2. Dimasak di Dapur (Smart Kitchen Batching)</h3>
          <p class="text-xs text-sage-muted mt-0.5">
            <?= $isSeller ? 'Pantau dan selesaikan kelompok masak melalui Layar Dapur (KDS).' : 'Pesanan dikelompokkan otomatis agar masakan lebih cepat matang.' ?>
          </p>
        </li>
        <li class="ml-5 <?= $isReady ? '' : 'opacity-45' ?>">
          <span class="absolute -left-[9px] w-4 h-4 rounded-full border-2 border-white <?= $isReady ? 'bg-brand' : 'bg-sage-border' ?>"></span>
          <h3 class="font-bold text-sm">3. <?= $ord['tipe_layanan'] === 'droppoint' ? 'Pengantaran Kloter Drop-Point' : 'Siap Diambil di Counter' ?></h3>
          <p class="text-xs text-sage-muted mt-0.5">
            <?php if ($ord['tipe_layanan'] === 'droppoint'): ?>
              <?= e(($ord['nama_titik_gedung'] ?: '-') . ' (' . $slotLabel . ') · Status: ' . $deliveryLabel) ?>
            <?php else: ?>
              <?= $isSeller ? 'Serahkan pesanan ke pelanggan di counter lalu tandai selesai.' : 'Silakan ambil di counter Warung Payung Hijau.' ?>
            <?php endif; ?>
          </p>
        </li>
      </ol>

      <!-- Rincian Data Pemesan, Item & Total Bayar -->
      <div class="bg-sage-bg rounded-2xl border border-sage-border/80 p-4 text-xs space-y-2">
        <div class="flex justify-between gap-2"><span class="text-sage-muted">Pemesan</span><strong class="text-right"><?= e($ord['nama_pembeli']) ?> (<?= e($ord['nim_nid']) ?>)</strong></div>
        <div class="flex justify-between gap-2"><span class="text-sage-muted">No. HP</span><strong class="font-mono"><?= e($ord['no_hp']) ?></strong></div>
        <div class="flex justify-between gap-2"><span class="text-sage-muted shrink-0">Layanan</span><strong class="text-right"><?= e($layananText) ?></strong></div>
        <div class="pt-2 border-t border-sage-border space-y-1.5">
          <span class="text-sage-muted font-semibold block">Rincian Item:</span>
          <?php foreach ($items as $it): ?>
            <div class="flex justify-between gap-2">
              <span>• <b><?= (int)$it['qty'] ?>x</b> <?= e($it['nama_menu_snapshot']) ?> <span class="text-sage-muted">(<?= e($it['catatan_kustom']) ?>)</span></span>
              <span class="font-mono shrink-0"><?= formatRp($it['harga_satuan'] * $it['qty']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="pt-2 border-t border-sage-border space-y-1">
          <?php if ((float)$ord['diskon'] > 0): ?>
            <div class="flex justify-between text-sage-muted"><span>Subtotal</span><span class="font-mono"><?= formatRp($ord['subtotal']) ?></span></div>
            <div class="flex justify-between text-brand font-semibold"><span><?= e($promoLabel) ?></span><span class="font-mono">- <?= formatRp($ord['diskon']) ?></span></div>
          <?php endif; ?>
          <div class="flex justify-between text-sm font-extrabold text-sage-ink pt-1">
            <span>Total Bayar</span>
            <span class="font-mono text-brand"><?= formatRp($ord['total_bayar']) ?></span>
          </div>
        </div>
      </div>

      <!-- Tombol Navigasi & Konfirmasi Diterima -->
      <div class="flex flex-col sm:flex-row gap-2.5">
        <?php if ($isSeller): ?>
          <a href="dapur.php" class="flex-1 min-h-[44px] bg-sage-bg hover:bg-sage-soft border border-sage-border rounded-xl text-xs font-bold flex items-center justify-center">Layar Dapur</a>
          <a href="kasir.php" class="flex-1 min-h-[44px] bg-sage-bg hover:bg-sage-soft border border-sage-border rounded-xl text-xs font-bold flex items-center justify-center">Kasir &amp; Kloter</a>
        <?php else: ?>
          <a href="index.php" class="flex-1 min-h-[44px] bg-sage-bg hover:bg-sage-soft border border-sage-border rounded-xl text-xs font-bold flex items-center justify-center">Pesan Lagi</a>
        <?php endif; ?>

        <?php if ($canConfirmComplete): ?>
          <form method="POST" class="flex-1">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="complete">
            <input type="hidden" name="nomor_antrean" value="<?= e($ord['nomor_antrean']) ?>">
            <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white rounded-xl text-xs font-bold">
              <?= $isSeller ? 'Tandai Selesai' : 'Konfirmasi Pesanan Diterima' ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <!-- Data JSON Tersembunyi untuk Generator Struk Invoice PNG -->
    <?php if ($isPaid): ?>
      <?php
        $invoicePayload = [
          'app'          => $settings['nama_aplikasi'] ?? 'KantinMU',
          'warung'       => $settings['nama_warung'] ?? 'Warung Payung Hijau',
          'lokasi'       => $settings['lokasi_warung'] ?? 'Kantin Teknik UMS',
          'penjual'      => $settings['nama_penjual'] ?? 'Mbak Ayuk',
          'antrean'      => '#' . $ord['nomor_antrean'],
          'antrean_raw'  => $ord['nomor_antrean'],
          'tanggal'      => date('d/m/Y H:i', strtotime($ord['created_at'])) . ' WIB',
          'nama'         => $ord['nama_pembeli'],
          'nim'          => $ord['nim_nid'],
          'hp'           => $ord['no_hp'],
          'layanan'      => $layananText,
          'metode'       => $ord['metode_bayar'],
          'status_bayar' => 'LUNAS',
          'promo_label'  => $promoLabel,
          'subtotal'     => (float)$ord['subtotal'],
          'diskon'       => (float)$ord['diskon'],
          'total'        => (float)$ord['total_bayar'],
          'items'        => array_map(function($it) {
              return [
                  'nama'    => $it['nama_menu_snapshot'],
                  'qty'     => (int)$it['qty'],
                  'catatan' => $it['catatan_kustom'],
                  'total'   => (float)$it['harga_satuan'] * (int)$it['qty']
              ];
          }, $items)
        ];
      ?>
      <script id="invoice-data-json" type="application/json"><?= json_encode($invoicePayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php endif; ?>

  <?php else: ?>
    <!-- Tampilan Saat Nomor Antrean Tidak Ditemukan atau Sesi Kosong -->
    <div class="bg-white rounded-2xl border border-sage-border p-8 text-center text-sm text-sage-muted shadow-sm space-y-2">
      <?php if ($requestedQ !== ''): ?>
        <p class="font-semibold text-sage-ink">Pesanan #<?= e($requestedQ) ?> tidak ditemukan atau tidak terdaftar pada sesi ini.</p>
        <?php if (!empty($allOrders)): ?>
          <p class="text-xs">Pilih pesanan Anda pada dropdown di atas, atau <a href="status.php" class="text-brand font-bold underline">buka pesanan terbaru Anda</a>.</p>
        <?php else: ?>
          <p class="text-xs">Jika Anda memesan sebagai Guest di perangkat lain, gunakan form pencarian di bawah.</p>
        <?php endif; ?>
      <?php elseif ($isSeller): ?>
        <p>Belum ada pesanan masuk saat ini. Pantau pesanan baru melalui <a href="dapur.php" class="text-brand font-bold underline">Layar Dapur</a> atau <a href="kasir.php" class="text-brand font-bold underline">Kasir &amp; Kloter</a>.</p>
      <?php else: ?>
        <p>Belum ada pesanan yang bisa dilacak pada sesi ini. <a href="index.php" class="text-brand font-bold underline">Pesan sekarang</a></p>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- Form Lacak Manual untuk Guest / Pindah Perangkat -->
  <?php if (!$isSeller): ?>
    <section class="bg-white rounded-2xl border border-sage-border p-4 shadow-sm space-y-3">
      <div>
        <h2 class="font-bold text-xs text-sage-ink flex items-center gap-1.5">
          <span class="material-symbols-outlined text-[16px] text-brand">search</span>Lacak Pesanan dari Browser/HP Lain (Mode Guest)
        </h2>
        <p class="text-[11px] text-sage-muted mt-0.5">Masukkan Nomor Antrean dan No. HP yang dipakai saat checkout.</p>
      </div>
      <?php if ($lookupError): ?>
        <div class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-semibold"><?= e($lookupError) ?></div>
      <?php endif; ?>
      <form method="POST" class="grid grid-cols-1 sm:grid-cols-12 gap-2">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="lookup_guest">
        <input name="lookup_q" type="text" required maxlength="20" placeholder="No. Antrean (A-1)" value="<?= e($_POST['lookup_q'] ?? '') ?>" class="sm:col-span-4 rounded-xl border-sage-border text-xs font-mono focus:border-brand focus:ring-brand">
        <input name="lookup_hp" type="tel" required maxlength="25" placeholder="No. HP pemesan" value="<?= e($_POST['lookup_hp'] ?? '') ?>" class="sm:col-span-5 rounded-xl border-sage-border text-xs font-mono focus:border-brand focus:ring-brand">
        <button type="submit" class="sm:col-span-3 min-h-[38px] rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Lacak</button>
      </form>
    </section>
  <?php endif; ?>
</main>

<script>
// Format angka ke format Rupiah
function rpFormat(num) {
  return 'Rp ' + Math.round(Number(num) || 0).toLocaleString('id-ID');
}

// Pecah teks panjang menjadi beberapa baris agar tidak melebihi lebar kotak canvas
function wrapText(ctx, text, maxWidth) {
  const words = String(text || '').split(/\s+/);
  const lines = [];
  let line = '';
  for (let i = 0; i < words.length; i++) {
    const word = words[i];
    const test = line ? line + ' ' + word : word;
    if (ctx.measureText(test).width > maxWidth && line) {
      lines.push(line);
      line = word;
    } else {
      line = test;
    }
  }
  if (line) lines.push(line);
  return lines.length ? lines : ['-'];
}

// Buat dan unduh gambar struk Invoice PNG secara dinamis dengan tinggi otomatis anti-terpotong
function downloadInvoicePNG() {
  const el = document.getElementById('invoice-data-json');
  if (!el) return;
  const d = JSON.parse(el.textContent);

  const W = 760;
  const pad = 44;
  const contentW = W - pad * 2;
  const cardX = 24, cardY = 24, cardW = W - 48;

  // Tahap 1: Ukur jumlah baris semua teks dinamis sebelum menentukan tinggi canvas
  const measureCanvas = document.createElement('canvas');
  const mctx = measureCanvas.getContext('2d');

  const infoRows = [
    ['Nama Pemesan', d.nama],
    ['NIM / NID', d.nim],
    ['No. HP / WA', d.hp],
    ['Layanan', d.layanan]
  ].map(([label, val]) => {
    mctx.font = '700 15px "Plus Jakarta Sans", sans-serif';
    const lines = wrapText(mctx, val, contentW - 155);
    return { label, lines, h: Math.max(28, lines.length * 22 + 8) };
  });

  const measuredItems = d.items.map((it) => {
    mctx.font = '700 16px "Plus Jakarta Sans", sans-serif';
    const titleLines = wrapText(mctx, it.qty + 'x  ' + it.nama, contentW - 145);
    mctx.font = '500 13px "Plus Jakarta Sans", sans-serif';
    const noteLines = wrapText(mctx, 'Catatan: ' + it.catatan, contentW - 26);
    const h = titleLines.length * 22 + noteLines.length * 18 + 16;
    return { ...it, titleLines, noteLines, h };
  });

  let promoLines = [];
  if (d.diskon > 0) {
    mctx.font = '600 15px "Plus Jakarta Sans", sans-serif';
    promoLines = wrapText(mctx, d.promo_label || 'Diskon Promo', contentW - 150);
  }

  // Hitung tinggi pasti kanvas dari atas hingga footer
  let calcY = cardY + 178 + 74 + 30;
  infoRows.forEach(r => { calcY += r.h; });
  calcY += 6 + 32 + 26;
  measuredItems.forEach(it => { calcY += it.h; });
  calcY += 30;
  if (d.diskon > 0) {
    calcY += 28 + Math.max(30, promoLines.length * 20 + 10);
  }
  const totalBoxY = calcY;
  const H = totalBoxY + 56 + 96;

  // Tahap 2: Render struk ke canvas dengan ukuran final
  const canvas = document.createElement('canvas');
  canvas.width = W;
  canvas.height = H;
  const ctx = canvas.getContext('2d');

  // Latar belakang lembut
  ctx.fillStyle = '#F4F8F5';
  ctx.fillRect(0, 0, W, H);

  // Kartu struk putih utama
  const cardH = H - 48;
  ctx.fillStyle = '#FFFFFF';
  ctx.beginPath();
  ctx.roundRect(cardX, cardY, cardW, cardH, 24);
  ctx.fill();
  ctx.strokeStyle = '#D4E3D8';
  ctx.lineWidth = 2;
  ctx.stroke();

  // Header hijau warung
  ctx.fillStyle = '#1F6F4A';
  ctx.beginPath();
  ctx.roundRect(cardX, cardY, cardW, 136, [24, 24, 0, 0]);
  ctx.fill();

  ctx.fillStyle = '#FFFFFF';
  ctx.font = '800 30px "Plus Jakarta Sans", sans-serif';
  ctx.fillText(d.app + ' — ' + d.warung, pad, cardY + 56);

  ctx.fillStyle = '#D1FAE5';
  ctx.font = '500 17px "Plus Jakarta Sans", sans-serif';
  ctx.fillText(d.lokasi + ' · Pengelola: ' + d.penjual, pad, cardY + 86);

  ctx.fillStyle = 'rgba(255,255,255,0.18)';
  ctx.beginPath();
  ctx.roundRect(pad, cardY + 100, 145, 24, 12);
  ctx.fill();
  ctx.fillStyle = '#FFFFFF';
  ctx.font = '700 13px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('BUKTI PEMBAYARAN', pad + 12, cardY + 117);

  // Badge LUNAS kanan atas
  ctx.fillStyle = '#DCFCE7';
  ctx.beginPath();
  ctx.roundRect(W - pad - 122, cardY + 42, 122, 40, 20);
  ctx.fill();
  ctx.fillStyle = '#11422B';
  ctx.font = '800 17px "Plus Jakarta Sans", sans-serif';
  ctx.textAlign = 'center';
  ctx.fillText('✓ LUNAS', W - pad - 61, cardY + 68);
  ctx.textAlign = 'left';

  let y = cardY + 178;

  // Nomor antrean besar & waktu transaksi
  ctx.fillStyle = '#556B5E';
  ctx.font = '700 13px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('NOMOR ANTREAN', pad, y);
  ctx.fillStyle = '#1F6F4A';
  ctx.font = '800 44px "JetBrains Mono", monospace';
  ctx.fillText(d.antrean, pad, y + 46);

  ctx.textAlign = 'right';
  ctx.fillStyle = '#556B5E';
  ctx.font = '600 14px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('WAKTU TRANSAKSI', W - pad, y);
  ctx.fillStyle = '#182820';
  ctx.font = '700 16px "JetBrains Mono", monospace';
  ctx.fillText(d.tanggal, W - pad, y + 26);
  ctx.fillStyle = '#1F6F4A';
  ctx.font = '700 15px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('Metode: ' + d.metode, W - pad, y + 50);
  ctx.textAlign = 'left';

  y += 74;

  const drawDash = (yy) => {
    ctx.save();
    ctx.strokeStyle = '#D4E3D8';
    ctx.lineWidth = 2;
    ctx.setLineDash([7, 6]);
    ctx.beginPath();
    ctx.moveTo(pad, yy);
    ctx.lineTo(W - pad, yy);
    ctx.stroke();
    ctx.restore();
  };

  drawDash(y);
  y += 30;

  // Cetak baris informasi pemesan
  infoRows.forEach((row) => {
    ctx.fillStyle = '#556B5E';
    ctx.font = '500 15px "Plus Jakarta Sans", sans-serif';
    ctx.fillText(row.label, pad, y);
    ctx.fillStyle = '#182820';
    ctx.font = '700 15px "Plus Jakarta Sans", sans-serif';
    ctx.textAlign = 'right';
    row.lines.forEach((ln, idx) => {
      ctx.fillText(ln, W - pad, y + idx * 22);
    });
    ctx.textAlign = 'left';
    y += row.h;
  });

  y += 6;
  drawDash(y);
  y += 32;

  // Cetak daftar item pesanan beserta catatan (dengan word-wrap)
  ctx.fillStyle = '#556B5E';
  ctx.font = '700 13px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('RINCIAN PESANAN', pad, y);
  y += 26;

  measuredItems.forEach((it) => {
    ctx.fillStyle = '#182820';
    ctx.font = '700 16px "Plus Jakarta Sans", sans-serif';
    it.titleLines.forEach((ln, idx) => {
      ctx.fillText(ln, pad, y + idx * 22);
    });

    ctx.textAlign = 'right';
    ctx.font = '700 16px "JetBrains Mono", monospace';
    ctx.fillText(rpFormat(it.total), W - pad, y);
    ctx.textAlign = 'left';

    const noteStartY = y + it.titleLines.length * 22;
    ctx.fillStyle = '#556B5E';
    ctx.font = '500 13px "Plus Jakarta Sans", sans-serif';
    it.noteLines.forEach((ln, idx) => {
      ctx.fillText(ln, pad + 26, noteStartY + idx * 18);
    });

    y += it.h;
  });

  drawDash(y);
  y += 30;

  // Cetak subtotal & diskon promo (jika ada)
  if (d.diskon > 0) {
    ctx.fillStyle = '#556B5E';
    ctx.font = '500 15px "Plus Jakarta Sans", sans-serif';
    ctx.fillText('Subtotal', pad, y);
    ctx.textAlign = 'right';
    ctx.font = '600 15px "JetBrains Mono", monospace';
    ctx.fillText(rpFormat(d.subtotal), W - pad, y);
    ctx.textAlign = 'left';
    y += 28;

    ctx.fillStyle = '#1F6F4A';
    ctx.font = '600 15px "Plus Jakarta Sans", sans-serif';
    promoLines.forEach((ln, idx) => {
      ctx.fillText(ln, pad, y + idx * 20);
    });
    ctx.textAlign = 'right';
    ctx.font = '700 15px "JetBrains Mono", monospace';
    ctx.fillText('- ' + rpFormat(d.diskon), W - pad, y);
    ctx.textAlign = 'left';
    y += Math.max(30, promoLines.length * 20 + 10);
  }

  // Kotak Total Dibayar
  ctx.fillStyle = '#E1F3E9';
  ctx.beginPath();
  ctx.roundRect(pad, y - 8, contentW, 56, 14);
  ctx.fill();

  ctx.fillStyle = '#11422B';
  ctx.font = '800 18px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('TOTAL DIBAYAR', pad + 18, y + 27);

  ctx.textAlign = 'right';
  ctx.font = '800 24px "JetBrains Mono", monospace';
  ctx.fillText(rpFormat(d.total), W - pad - 18, y + 28);
  ctx.textAlign = 'left';

  // Footer ucapan terima kasih
  ctx.textAlign = 'center';
  ctx.fillStyle = '#556B5E';
  ctx.font = '500 13px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('Tunjukkan bukti invoice ini saat pengambilan pesanan di ' + d.warung + '.', W / 2, H - 56);
  ctx.fillStyle = '#1F6F4A';
  ctx.font = '700 13px "Plus Jakarta Sans", sans-serif';
  ctx.fillText('Terima kasih telah memesan melalui ' + d.app + '!', W / 2, H - 36);

  // Simpan gambar sebagai file PNG
  const filename = 'Invoice_KantinMU_' + d.antrean_raw + '.png';
  if (canvas.toBlob) {
    canvas.toBlob((blob) => {
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1500);
    }, 'image/png');
  } else {
    const a = document.createElement('a');
    a.href = canvas.toDataURL('image/png');
    a.download = filename;
    a.click();
  }
}

// Auto-refresh status tiap 15 detik (aman walau user klik Cancel pada dialog konfirmasi)
let isSubmitting = false;
document.addEventListener('submit', (e) => {
  if (!e.defaultPrevented) {
    isSubmitting = true;
  }
});

setInterval(async () => {
  if (document.hidden || isSubmitting) return;
  const activeTag = document.activeElement ? document.activeElement.tagName : '';
  if (activeTag === 'SELECT' || activeTag === 'INPUT') return;
  try {
    const res = await fetch(window.location.href, { cache: 'no-store' });
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    const newMain = doc.querySelector('main');
    const curMain = document.querySelector('main');
    if (newMain && curMain && newMain.innerHTML !== curMain.innerHTML) {
      curMain.innerHTML = newMain.innerHTML;
    }
  } catch (e) {}
}, 15000);
</script>
</body>
</html>