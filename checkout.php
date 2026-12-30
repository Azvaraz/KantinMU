<?php
require 'config.php';

$user = currentUser();
$errorMsg = '';

// =========================================================================
// HANDLER POST: UBAH JUMLAH KERANJANG, HAPUS ITEM, & BUAT PESANAN BARU
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $isAjax = !empty($_POST['ajax']);
    requireValidCsrf($isAjax);

    // Ubah jumlah item keranjang (dibatasi maksimal 50 porsi per baris)
    if ($action === 'update_qty') {
        $idx = (int)($_POST['idx'] ?? -1);
        $delta = (int)($_POST['delta'] ?? 0);
        if (isset($_SESSION['cart'][$idx])) {
            $_SESSION['cart'][$idx]['qty'] = min(50, (int)$_SESSION['cart'][$idx]['qty'] + $delta);
            if ($_SESSION['cart'][$idx]['qty'] <= 0) {
                array_splice($_SESSION['cart'], $idx, 1);
            }
        }
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
            exit;
        }
        header('Location: checkout.php');
        exit;
    }

    // Hapus satu baris item langsung (berguna jika menu mendadak habis)
    if ($action === 'remove_item') {
        $idx = (int)($_POST['idx'] ?? -1);
        if (isset($_SESSION['cart'][$idx])) {
            array_splice($_SESSION['cart'], $idx, 1);
        }
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
            exit;
        }
        header('Location: checkout.php');
        exit;
    }

    // Proses pembuatan pesanan (validasi identitas, kloter, stok & simpan transaksi)
    if ($action === 'place_order') {
        if (empty($_SESSION['cart'])) {
            $errorMsg = 'Keranjang masih kosong. Silakan pilih menu terlebih dahulu.';
        } else {
            $nama = trim($_POST['nama_pembeli'] ?? '');
            $nim = trim($_POST['nim_nid'] ?? '');
            $hp = trim($_POST['no_hp'] ?? '');
            $hpDigits = normalizePhone($hp);

            if ($nama === '' || $nim === '' || $hp === '') {
                $errorMsg = 'Lengkapi Nama Lengkap, NIM/NID, dan No. HP terlebih dahulu.';
            } elseif (strLength($nama) > 100 || strLength($nim) > 40 || strLength($hp) > 25) {
                $errorMsg = 'Panjang Nama (maks 100), NIM/NID (maks 40), atau No. HP (maks 25) melebihi batas.';
            } elseif (!preg_match('/^[0-9+\-\s()]+$/', $hp) || strlen($hpDigits) < 8 || strlen($hpDigits) > 16) {
                $errorMsg = 'Format No. HP tidak valid. Gunakan angka 8–16 digit (contoh: 081234567890).';
            } else {
                $tipe = ($_POST['tipe_layanan'] ?? 'pickup') === 'droppoint' ? 'droppoint' : 'pickup';
                $metode = ($_POST['metode_bayar'] ?? 'QRIS') === 'TUNAI' ? 'TUNAI' : 'QRIS';
                if ($tipe === 'droppoint') {
                    // Drop-Point wajib QRIS untuk mencegah pesanan fiktif
                    $metode = 'QRIS';
                }

                $id_dp = null;
                $jam_kloter = null;
                $nowWib = date('H:i');

                // Validasi titik Drop-Point dan jadwal jam kloter
                if ($tipe === 'droppoint') {
                    $candidateDp = (int)($_POST['id_droppoint'] ?? 0);
                    $dpStmt = $pdo->prepare("SELECT id_droppoint, jadwal_kloter FROM drop_point WHERE id_droppoint = ? AND is_active = 1");
                    $dpStmt->execute([$candidateDp]);
                    $dpRow = $dpStmt->fetch();

                    if (!$dpRow) {
                        $errorMsg = 'Titik kumpul Drop-Point tidak ditemukan atau sedang nonaktif.';
                    } else {
                        $id_dp = (int)$dpRow['id_droppoint'];
                        $allowedSlots = parseDropPointSlots((string)$dpRow['jadwal_kloter']);
                        $upcomingSlots = array_values(array_filter($allowedSlots, function ($s) use ($nowWib) {
                            return normalizeSlotTime($s) >= $nowWib;
                        }));
                        $pickedSlot = normalizeSlotTime((string)($_POST['jam_kloter'] ?? ''));

                        if ($pickedSlot !== '' && in_array($pickedSlot, $allowedSlots, true)) {
                            $jam_kloter = $pickedSlot;
                        } elseif (!empty($upcomingSlots)) {
                            $jam_kloter = $upcomingSlots[0];
                        } elseif (!empty($allowedSlots)) {
                            $jam_kloter = $allowedSlots[0];
                        }

                        // Tolak jam kloter yang sudah lewat jika masih ada kloter berikutnya hari ini
                        if ($jam_kloter !== null && !empty($upcomingSlots) && normalizeSlotTime($jam_kloter) < $nowWib) {
                            $errorMsg = 'Jam kloter ' . $jam_kloter . ' WIB sudah lewat. Silakan pilih jam kloter berikutnya.';
                        }
                    }
                }

                // Validasi ulang harga dan stok menu langsung dari database
                $subtotal = 0;
                if ($errorMsg === '') {
                    $menuIds = array_values(array_unique(array_filter(array_map(function ($ci) {
                        return (int)($ci['id_menu'] ?? 0);
                    }, $_SESSION['cart']), function ($id) {
                        return $id > 0;
                    })));

                    if (empty($menuIds)) {
                        $errorMsg = 'Keranjang tidak berisi menu yang valid.';
                    } else {
                        $ph = implode(',', array_fill(0, count($menuIds), '?'));
                        $mStmt = $pdo->prepare("SELECT id_menu, nama_menu, harga, is_available, is_deleted FROM menus WHERE id_menu IN ($ph)");
                        $mStmt->execute($menuIds);
                        $menuMap = [];
                        foreach ($mStmt->fetchAll() as $mr) {
                            $menuMap[(int)$mr['id_menu']] = $mr;
                        }

                        foreach ($_SESSION['cart'] as &$ci) {
                            $mid = (int)($ci['id_menu'] ?? 0);
                            $qty = (int)($ci['qty'] ?? 0);
                            if (!isset($menuMap[$mid]) || (int)$menuMap[$mid]['is_deleted'] === 1 || (int)$menuMap[$mid]['is_available'] !== 1) {
                                $errorMsg = 'Menu "' . ($ci['nama_menu'] ?? 'pilihan') . '" sedang habis atau sudah tidak tersedia. Hapus dari keranjang terlebih dahulu.';
                                break;
                            }
                            if ($qty <= 0 || $qty > 50) {
                                $errorMsg = 'Jumlah item "' . $menuMap[$mid]['nama_menu'] . '" harus antara 1 sampai 50 porsi.';
                                break;
                            }
                            $ci['nama_menu'] = $menuMap[$mid]['nama_menu'];
                            $ci['harga_satuan'] = (float)$menuMap[$mid]['harga'];
                            $subtotal += $ci['harga_satuan'] * $qty;
                        }
                        unset($ci);
                    }
                }

                // Simpan pesanan, item pesanan, dan data pembayaran dalam 1 transaksi database
                if ($errorMsg === '') {
                    $promo = getActivePromo($pdo);
                    $diskon = $promo ? round($subtotal * ((int)$promo['potongan_persen'] / 100)) : 0;
                    $total = max(0, $subtotal - $diskon);
                    $id_user = ($user && $user['role'] === 'pengguna') ? (int)$user['id_user'] : null;

                    // Coba ulang maks. 3x bila nomor antrean bentrok saat checkout bersamaan
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        $pdo->beginTransaction();
                        try {
                            $queue = getNextQueueNumber($pdo);
                            $stmt = $pdo->prepare("
                                INSERT INTO orders (
                                    id_user, nomor_antrean, nama_pembeli, nim_nid, no_hp,
                                    tipe_layanan, id_droppoint, jam_kloter, id_promo, subtotal, diskon, total_bayar,
                                    status_pesanan, delivery_status, estimasi_selesai
                                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'MENUNGGU_BAYAR', ?, '-')
                            ");
                            $stmt->execute([
                                $id_user,
                                $queue,
                                $nama,
                                $nim,
                                $hp,
                                $tipe,
                                $id_dp,
                                $jam_kloter,
                                $promo ? (int)$promo['id_promo'] : null,
                                $subtotal,
                                $diskon,
                                $total,
                                $tipe === 'droppoint' ? 'MENUNGGU_MASAK' : '-'
                            ]);
                            $id_order = (int)$pdo->lastInsertId();

                            $itemStmt = $pdo->prepare("
                                INSERT INTO order_item (id_order, id_menu, nama_menu_snapshot, qty, harga_satuan, catatan_kustom, is_cooked)
                                VALUES (?, ?, ?, ?, ?, ?, 0)
                            ");
                            foreach ($_SESSION['cart'] as $ci) {
                                $itemStmt->execute([
                                    $id_order,
                                    (int)$ci['id_menu'],
                                    $ci['nama_menu'],
                                    (int)$ci['qty'],
                                    (float)$ci['harga_satuan'],
                                    $ci['catatan_kustom']
                                ]);
                            }

                            $payStatus = ($metode === 'QRIS') ? 'BELUM_BAYAR' : 'MENUNGGU_ACC';
                            $ket = ($metode === 'QRIS') ? 'Menunggu scan QRIS' : 'Menunggu bayar tunai di counter';
                            $payStmt = $pdo->prepare("
                                INSERT INTO payments (id_order, metode_bayar, status_bayar, jumlah_bayar, keterangan_verifikasi)
                                VALUES (?, ?, ?, ?, ?)
                            ");
                            $payStmt->execute([$id_order, $metode, $payStatus, $total, $ket]);

                            $pdo->commit();

                            // Simpan antrean Guest ke sesi agar langsung muncul di halaman Lacak Antrean
                            if (!$id_user && !in_array($queue, $_SESSION['guest_queues'], true)) {
                                $_SESSION['guest_queues'][] = $queue;
                            }

                            $_SESSION['cart'] = [];

                            if ($metode === 'QRIS') {
                                header('Location: bayar_qris.php?q=' . urlencode($queue));
                            } else {
                                header('Location: status.php?q=' . urlencode($queue));
                            }
                            exit;
                        } catch (Exception $ex) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $isDup = ($ex instanceof PDOException) && (($ex->errorInfo[1] ?? 0) === 1062);
                            if ($isDup && $attempt < 2) {
                                continue;
                            }
                            $rawErr = $ex->getMessage();
                            $errorMsg = !empty($isLocal)
                                ? 'Gagal membuat pesanan: ' . $rawErr
                                : 'Gagal membuat pesanan. Silakan coba lagi.';
                            break;
                        }
                    }
                }
            }
        }
    }
}

// =========================================================================
// SINKRONISASI HARGA & STOK KERANJANG DENGAN DATABASE SEBELUM RENDER HALAMAN
// =========================================================================
$dropPoints = $pdo->query("SELECT * FROM drop_point WHERE is_active = 1 ORDER BY id_droppoint ASC")->fetchAll();
$cartMeta = [];
$hasUnavailableItem = false;
$priceAdjusted = false;

if (!empty($_SESSION['cart'])) {
    $cartMenuIds = array_values(array_unique(array_filter(array_map(function ($ci) {
        return (int)($ci['id_menu'] ?? 0);
    }, $_SESSION['cart']), function ($id) {
        return $id > 0;
    })));

    $dbMenus = [];
    if (!empty($cartMenuIds)) {
        $ph = implode(',', array_fill(0, count($cartMenuIds), '?'));
        $s = $pdo->prepare("SELECT id_menu, nama_menu, harga, is_available, is_deleted FROM menus WHERE id_menu IN ($ph)");
        $s->execute($cartMenuIds);
        foreach ($s->fetchAll() as $row) {
            $dbMenus[(int)$row['id_menu']] = $row;
        }
    }

    foreach ($_SESSION['cart'] as $idx => &$ci) {
        $mid = (int)($ci['id_menu'] ?? 0);
        if (!isset($dbMenus[$mid]) || (int)$dbMenus[$mid]['is_deleted'] === 1 || (int)$dbMenus[$mid]['is_available'] !== 1) {
            $cartMeta[$idx] = ['available' => false];
            $hasUnavailableItem = true;
        } else {
            $cartMeta[$idx] = ['available' => true];
            if ((float)$ci['harga_satuan'] !== (float)$dbMenus[$mid]['harga']) {
                $priceAdjusted = true;
            }
            $ci['nama_menu'] = $dbMenus[$mid]['nama_menu'];
            $ci['harga_satuan'] = (float)$dbMenus[$mid]['harga'];
        }
    }
    unset($ci);
}

// Hitung ulang subtotal, diskon promo aktif, dan total pembayaran
$subtotal = 0;
foreach ($_SESSION['cart'] as $ci) {
    $subtotal += (float)$ci['harga_satuan'] * (int)$ci['qty'];
}
$promo = getActivePromo($pdo);
$diskon = $promo ? round($subtotal * ((int)$promo['potongan_persen'] / 100)) : 0;
$total = max(0, $subtotal - $diskon);

// Isi otomatis identitas bila pembeli sudah login; kosongkan untuk mode Guest
$prefillNama = $_POST['nama_pembeli'] ?? (($user && $user['role'] === 'pengguna') ? $user['nama'] : '');
$prefillNim  = $_POST['nim_nid']      ?? (($user && $user['role'] === 'pengguna') ? $user['nim_nid'] : '');
$prefillHp   = $_POST['no_hp']        ?? (($user && $user['role'] === 'pengguna') ? $user['no_hp'] : '');

$selectedMode = (($_POST['tipe_layanan'] ?? 'pickup') === 'droppoint') ? 'droppoint' : 'pickup';
$selectedDpId = (int)($_POST['id_droppoint'] ?? ($dropPoints[0]['id_droppoint'] ?? 0));
$selectedSlot = normalizeSlotTime((string)($_POST['jam_kloter'] ?? ''));
$selectedPay  = ($selectedMode === 'droppoint')
    ? 'QRIS'
    : ((($_POST['metode_bayar'] ?? 'QRIS') === 'TUNAI') ? 'TUNAI' : 'QRIS');

renderHead('Checkout Pesanan');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<main class="max-w-3xl mx-auto px-4 py-6 space-y-5">
  <!-- Header Halaman Checkout -->
  <div class="flex items-center gap-3">
    <a href="index.php" class="w-9 h-9 rounded-xl bg-white border border-sage-border flex items-center justify-center hover:bg-sage-soft">
      <span class="material-symbols-outlined text-[20px]">arrow_back</span>
    </a>
    <div>
      <h1 class="font-extrabold text-lg sm:text-xl">Checkout &amp; Pembayaran</h1>
      <p class="text-xs text-sage-muted">Periksa pesanan, pilih layanan ambil/antar, dan selesaikan pembayaran.</p>
    </div>
  </div>

  <?php if ($errorMsg): ?>
    <div class="p-3.5 rounded-xl bg-red-50 text-red-700 border border-red-200 text-xs font-semibold"><?= e($errorMsg) ?></div>
  <?php endif; ?>

  <?php if ($priceAdjusted): ?>
    <div class="p-3.5 rounded-xl bg-amber-50 text-amber-800 border border-amber-200 text-xs font-semibold">
      Harga beberapa menu telah disesuaikan otomatis mengikuti harga terbaru dari warung.
    </div>
  <?php endif; ?>

  <form id="checkout-form" method="POST" class="space-y-5">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="place_order">
    <input type="hidden" id="tipe_layanan" name="tipe_layanan" value="<?= e($selectedMode) ?>">

    <!-- 1. Identitas Pemesan -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 class="font-bold text-sm sm:text-base">1. Identitas Pemesan</h2>
        <?php if ($user && $user['role'] === 'pengguna'): ?>
          <span class="px-2.5 py-0.5 rounded-full bg-brand-light text-brand-ink text-[11px] font-bold">Terisi Otomatis dari Akun</span>
        <?php else: ?>
          <span class="px-2.5 py-0.5 rounded-full bg-sage-soft text-sage-muted text-[11px] font-semibold">Mode Guest · <a href="login.php" class="text-brand underline">Masuk biar otomatis</a></span>
        <?php endif; ?>
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label class="block text-xs font-semibold mb-1">Nama Lengkap</label>
          <input name="nama_pembeli" value="<?= e($prefillNama) ?>" type="text" required maxlength="100" placeholder="Nama Anda" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
        </div>
        <div>
          <label class="block text-xs font-semibold mb-1">NIM / NID</label>
          <input name="nim_nid" value="<?= e($prefillNim) ?>" type="text" required maxlength="40" placeholder="Contoh: L200240001" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
        </div>
        <div>
          <label class="block text-xs font-semibold mb-1">No. HP / WhatsApp</label>
          <input name="no_hp" value="<?= e($prefillHp) ?>" type="tel" required maxlength="25" placeholder="08xxxxxxxxxx" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
        </div>
      </div>
    </section>

    <!-- 2. Pilihan Tipe Layanan (Self-Pickup / Drop-Point) -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-sm sm:text-base mb-3">2. Tipe Layanan</h2>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-3">
        <button type="button" id="btn-pickup" onclick="setMode('pickup')" class="p-4 rounded-xl border-2 border-brand bg-brand-light/60 text-left transition-all">
          <div class="flex items-center gap-2 font-bold text-sm text-brand-ink mb-1">
            <span class="material-symbols-outlined text-[20px]">storefront</span>Self-Pickup (Counter)
          </div>
          <p class="text-xs text-sage-muted">Ambil langsung di Warung Payung Hijau. Bisa QRIS atau Tunai.</p>
        </button>
        <button type="button" id="btn-droppoint" onclick="setMode('droppoint')" class="p-4 rounded-xl border border-sage-border bg-white text-left transition-all">
          <div class="flex items-center gap-2 font-bold text-sm text-sage-ink mb-1">
            <span class="material-symbols-outlined text-[20px]">delivery_dining</span>Drop-Point Kampus
          </div>
          <p class="text-xs text-sage-muted">Antar kolektif sesuai jadwal kloter gedung. <b>Wajib QRIS.</b></p>
        </button>
      </div>

      <!-- Pilihan Gedung & Jam Kloter saat Drop-Point dipilih -->
      <div id="dp-wrap" class="hidden p-4 rounded-xl bg-sage-bg border border-sage-border grid grid-cols-1 sm:grid-cols-2 gap-3">
        <?php if (empty($dropPoints)): ?>
          <div class="sm:col-span-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl p-3 font-medium">
            Belum ada titik Drop-Point aktif saat ini. Silakan pilih <b>Self-Pickup (Counter)</b> atau hubungi Mbak Ayuk.
          </div>
        <?php else: ?>
          <div>
            <label class="block text-xs font-semibold mb-1">Pilih Titik Kumpul Gedung</label>
            <select id="dp-select" name="id_droppoint" onchange="syncSlot()" class="w-full rounded-xl border-sage-border bg-white text-sm focus:border-brand focus:ring-brand">
              <?php foreach ($dropPoints as $dp): ?>
                <option value="<?= (int)$dp['id_droppoint'] ?>" data-slot="<?= e($dp['jadwal_kloter']) ?>" <?= (int)$dp['id_droppoint'] === $selectedDpId ? 'selected' : '' ?>>
                  <?= e($dp['nama_titik_gedung']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold mb-1">Pilih Jam Kloter</label>
            <select id="dp-slot" name="jam_kloter" class="w-full rounded-xl border-sage-border bg-white text-sm font-mono focus:border-brand focus:ring-brand"></select>
            <p id="dp-slot-note" class="hidden text-[11px] text-amber-700 mt-1"></p>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <!-- 3. Pilihan Metode Pembayaran -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <h2 class="font-bold text-sm sm:text-base mb-3">3. Metode Pembayaran</h2>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <label id="qris-card" class="flex items-start gap-3 p-4 rounded-xl border-2 border-brand bg-brand-light/40 cursor-pointer">
          <input id="radio-qris" type="radio" name="metode_bayar" value="QRIS" <?= $selectedPay === 'QRIS' ? 'checked' : '' ?> onchange="syncPayStyle()" class="mt-1 text-brand focus:ring-brand">
          <div>
            <span class="font-bold text-sm block text-sage-ink">QRIS Warung Payung Hijau</span>
            <span class="text-xs text-sage-muted">Tampilkan QRIS Mbak Ayuk di langkah berikutnya.</span>
          </div>
        </label>
        <label id="cash-card" class="flex items-start gap-3 p-4 rounded-xl border border-sage-border bg-white cursor-pointer">
          <input id="radio-cash" type="radio" name="metode_bayar" value="TUNAI" <?= $selectedPay === 'TUNAI' ? 'checked' : '' ?> onchange="syncPayStyle()" class="mt-1 text-brand focus:ring-brand">
          <div>
            <span class="font-bold text-sm block text-sage-ink">Tunai di Counter</span>
            <span class="text-xs text-sage-muted">Khusus Self-Pickup. Diverifikasi Mbak Ayuk saat bayar.</span>
          </div>
        </label>
      </div>
    </section>

    <!-- 4. Ringkasan Keranjang & Tombol Submit -->
    <section id="cart-section" data-cart-empty="<?= empty($_SESSION['cart']) ? '1' : '0' ?>" data-has-unavailable="<?= $hasUnavailableItem ? '1' : '0' ?>" class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <div class="flex items-center justify-between mb-3">
        <h2 class="font-bold text-sm sm:text-base">4. Rincian Pesanan</h2>
        <a href="index.php" class="text-xs font-semibold text-brand hover:underline">+ Tambah Menu Lain</a>
      </div>

      <?php if ($hasUnavailableItem): ?>
        <div class="mb-3 p-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-semibold">
          Ada menu di keranjang yang stoknya baru saja habis. Hapus menu bertanda merah terlebih dahulu agar bisa melanjutkan checkout.
        </div>
      <?php endif; ?>

      <div class="divide-y divide-sage-border mb-4">
        <?php if (empty($_SESSION['cart'])): ?>
          <p class="py-6 text-center text-sm text-sage-muted">Keranjang masih kosong. <a href="index.php" class="text-brand font-bold underline">Pilih menu sekarang</a>.</p>
        <?php else: foreach ($_SESSION['cart'] as $idx => $ci):
          $itemAvail = $cartMeta[$idx]['available'] ?? true;
        ?>
          <div class="py-3 flex items-center justify-between gap-3 <?= $itemAvail ? '' : 'bg-red-50/70 -mx-2 px-2 rounded-xl' ?>">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-1.5">
                <p class="font-semibold text-sm <?= $itemAvail ? 'text-sage-ink' : 'text-red-700 line-through' ?>"><?= e($ci['nama_menu']) ?></p>
                <?php if (!$itemAvail): ?>
                  <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-[10px] font-bold">Stok Habis</span>
                <?php endif; ?>
              </div>
              <p class="text-xs text-sage-muted">Catatan: <?= e($ci['catatan_kustom']) ?> · <?= formatRp($ci['harga_satuan']) ?></p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <?php if ($itemAvail): ?>
                <button type="button" onclick="updateCartQty(<?= $idx ?>, -1)" class="cart-qty-btn w-7 h-7 rounded-lg border border-sage-border font-bold text-xs hover:bg-sage-soft disabled:opacity-40">−</button>
                <span class="font-mono text-xs font-bold w-5 text-center"><?= (int)$ci['qty'] ?></span>
                <button type="button" onclick="updateCartQty(<?= $idx ?>, 1)" class="cart-qty-btn w-7 h-7 rounded-lg border border-sage-border font-bold text-xs hover:bg-sage-soft disabled:opacity-40">+</button>
                <span class="font-mono text-sm font-bold w-24 text-right"><?= formatRp($ci['harga_satuan'] * $ci['qty']) ?></span>
              <?php else: ?>
                <button type="button" onclick="removeCartItem(<?= $idx ?>)" class="cart-qty-btn px-3 py-1.5 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-bold disabled:opacity-40">Hapus</button>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>

      <!-- Kalkulasi Subtotal, Diskon Promo & Total -->
      <div class="space-y-1.5 pt-3 border-t border-sage-border text-sm">
        <div class="flex justify-between text-sage-muted">
          <span>Subtotal Menu</span>
          <span class="font-mono"><?= formatRp($subtotal) ?></span>
        </div>
        <?php if ($promo && $diskon > 0): ?>
          <div class="flex justify-between text-brand font-semibold">
            <span><?= e($promo['nama_promo']) ?> (-<?= (int)$promo['potongan_persen'] ?>%)</span>
            <span class="font-mono">- <?= formatRp($diskon) ?></span>
          </div>
        <?php endif; ?>
        <div class="flex justify-between items-center pt-2 text-base font-extrabold text-sage-ink">
          <span>Total Pembayaran</span>
          <span class="font-mono text-xl text-brand"><?= formatRp($total) ?></span>
        </div>
      </div>

      <button id="btn-submit-order" type="submit" <?= (empty($_SESSION['cart']) || $hasUnavailableItem) ? 'disabled' : '' ?> class="mt-5 w-full min-h-[48px] bg-brand hover:bg-brand-hover disabled:opacity-40 disabled:cursor-not-allowed text-white font-bold text-sm rounded-xl flex items-center justify-center gap-2 shadow-sm transition-colors">
        <span id="submit-label">Lanjut ke Pembayaran QRIS</span>
        <span class="material-symbols-outlined text-[18px]">arrow_forward</span>
      </button>
    </section>
  </form>
</main>

<script>
// Konstanta konfigurasi dari server (waktu WIB, token CSRF, dan ketersediaan Drop-Point)
const SERVER_NOW_WIB = <?= json_encode(date('H:i')) ?>;
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
const HAS_DROPPOINTS = <?= !empty($dropPoints) ? 'true' : 'false' ?>;
let isCartUpdating = false;
let isOrderSubmitting = false;

// Normalisasi jam kloter agar "10.00" atau "9:30" tetap bisa dibandingkan dengan format HH:MM
function normalizeHm(jam) {
  const s = String(jam || '').trim().replace(/\./g, ':');
  return /^\d:\d{2}$/.test(s) ? '0' + s : s;
}

// Sinkronkan opsi jam kloter sesuai gedung Drop-Point yang dipilih
function syncSlot(preferredValue = '') {
  const sel = document.getElementById('dp-select');
  const slotSel = document.getElementById('dp-slot');
  const noteEl = document.getElementById('dp-slot-note');
  if (!sel || !slotSel) return;

  const opt = sel.options[sel.selectedIndex];
  const raw = opt ? (opt.dataset.slot || '') : '';
  const slots = [];
  raw.replace(/\b(?:kloter|wib)\b/gi, '').split(',').forEach(s => {
    const norm = normalizeHm(s);
    if (norm && !slots.includes(norm)) slots.push(norm);
  });

  slotSel.innerHTML = '';
  if (noteEl) {
    noteEl.classList.add('hidden');
    noteEl.textContent = '';
  }

  if (slots.length === 0) {
    const o = document.createElement('option');
    o.value = '';
    o.textContent = '-';
    slotSel.appendChild(o);
    return;
  }

  const hasUpcoming = slots.some(jam => jam >= SERVER_NOW_WIB);
  let selectedFound = false;

  slots.forEach(jam => {
    const isPast = hasUpcoming && jam < SERVER_NOW_WIB;
    const o = document.createElement('option');
    o.value = jam;
    if (isPast) {
      o.textContent = 'Kloter ' + jam + ' WIB (Sudah lewat)';
      o.disabled = true;
    } else if (!hasUpcoming) {
      o.textContent = 'Kloter ' + jam + ' WIB (Besok / Simulasi)';
    } else {
      o.textContent = 'Kloter ' + jam + ' WIB';
    }
    if (!isPast && preferredValue && normalizeHm(preferredValue) === jam) {
      o.selected = true;
      selectedFound = true;
    }
    slotSel.appendChild(o);
  });

  if (!selectedFound) {
    const firstEnabled = Array.from(slotSel.options).find(o => !o.disabled);
    if (firstEnabled) firstEnabled.selected = true;
  }

  if (!hasUpcoming && noteEl) {
    noteEl.textContent = 'Semua kloter hari ini sudah lewat — pilihan di atas berlaku untuk kloter berikutnya / simulasi.';
    noteEl.classList.remove('hidden');
  }
}

// Perbarui status aktif/nonaktif tombol submit berdasarkan keranjang & ketersediaan Drop-Point
function syncSubmitState() {
  const cartSec = document.getElementById('cart-section');
  const btn = document.getElementById('btn-submit-order');
  if (!cartSec || !btn || isOrderSubmitting) return;

  const isEmpty = cartSec.dataset.cartEmpty === '1';
  const hasUnavailable = cartSec.dataset.hasUnavailable === '1';
  const isDP = document.getElementById('tipe_layanan').value === 'droppoint';
  btn.disabled = isEmpty || hasUnavailable || (isDP && !HAS_DROPPOINTS);
}

// Perbarui gaya kartu pilihan pembayaran & teks tombol submit
function syncPayStyle() {
  const isQris = document.getElementById('radio-qris').checked;
  document.getElementById('qris-card').className = isQris
    ? 'flex items-start gap-3 p-4 rounded-xl border-2 border-brand bg-brand-light/40 cursor-pointer'
    : 'flex items-start gap-3 p-4 rounded-xl border border-sage-border bg-white cursor-pointer';
  const cashCard = document.getElementById('cash-card');
  const cashDisabled = document.getElementById('radio-cash').disabled;
  cashCard.className = (!isQris && !cashDisabled)
    ? 'flex items-start gap-3 p-4 rounded-xl border-2 border-brand bg-brand-light/40 cursor-pointer'
    : 'flex items-start gap-3 p-4 rounded-xl border border-sage-border bg-white cursor-pointer' + (cashDisabled ? ' opacity-45 cursor-not-allowed' : '');
  const lbl = document.getElementById('submit-label');
  if (lbl && !isOrderSubmitting) {
    lbl.textContent = isQris ? 'Lanjut ke Pembayaran QRIS' : 'Buat Pesanan (Bayar Tunai)';
  }
  syncSubmitState();
}

// Ganti mode layanan (Self-Pickup vs Drop-Point) — Drop-Point otomatis wajib QRIS
function setMode(mode) {
  const isDP = (mode === 'droppoint');
  document.getElementById('tipe_layanan').value = mode;
  document.getElementById('dp-wrap').classList.toggle('hidden', !isDP);
  document.getElementById('btn-pickup').className = !isDP
    ? 'p-4 rounded-xl border-2 border-brand bg-brand-light/60 text-left transition-all'
    : 'p-4 rounded-xl border border-sage-border bg-white text-left transition-all';
  document.getElementById('btn-droppoint').className = isDP
    ? 'p-4 rounded-xl border-2 border-brand bg-brand-light/60 text-left transition-all'
    : 'p-4 rounded-xl border border-sage-border bg-white text-left transition-all';

  const radioCash = document.getElementById('radio-cash');
  if (isDP) {
    document.getElementById('radio-qris').checked = true;
    radioCash.disabled = true;
  } else {
    radioCash.disabled = false;
  }
  syncPayStyle();
}

// Kunci tombol keranjang saat AJAX berjalan agar klik cepat tidak menggeser indeks item
async function postCartAction(fd) {
  if (isCartUpdating) return;
  isCartUpdating = true;
  document.querySelectorAll('.cart-qty-btn').forEach(b => { b.disabled = true; });
  try {
    fd.append('ajax', '1');
    fd.append('csrf_token', CSRF_TOKEN);
    const postRes = await fetch('checkout.php', { method: 'POST', body: fd });
    if (postRes.ok) {
      const res = await fetch('checkout.php', { cache: 'no-store' });
      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      const next = doc.querySelector('#cart-section');
      const cur = document.querySelector('#cart-section');
      if (next && cur) {
        cur.dataset.cartEmpty = next.dataset.cartEmpty;
        cur.dataset.hasUnavailable = next.dataset.hasUnavailable;
        cur.innerHTML = next.innerHTML;
      }
    }
  } finally {
    isCartUpdating = false;
    syncPayStyle();
  }
}

function updateCartQty(idx, delta) {
  const fd = new FormData();
  fd.append('action', 'update_qty');
  fd.append('idx', idx);
  fd.append('delta', delta);
  postCartAction(fd);
}

function removeCartItem(idx) {
  const fd = new FormData();
  fd.append('action', 'remove_item');
  fd.append('idx', idx);
  postCartAction(fd);
}

// Proteksi klik ganda (double-submit) saat mengirim form pesanan
document.getElementById('checkout-form').addEventListener('submit', function(e) {
  if (isOrderSubmitting) {
    e.preventDefault();
    return;
  }
  isOrderSubmitting = true;
  const btn = document.getElementById('btn-submit-order');
  const lbl = document.getElementById('submit-label');
  if (btn) btn.disabled = true;
  if (lbl) lbl.textContent = 'Memproses Pesanan...';
});

setMode(<?= json_encode($selectedMode) ?>);
syncSlot(<?= json_encode($selectedSlot) ?>);
</script>
</body>
</html>