<?php
require 'config.php';
requirePenjual(); // Khusus akun penjual (Mbak Ayuk)

$flashOk = '';
$flashErr = '';

// =========================================================================
// HANDLER POST: CRUD MENU, UPLOAD QRIS, PROMO JAM SEPI & DROP-POINT
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token keamanan CSRF
    $action = $_POST['action'] ?? '';

    // 1. Tambah menu baru
    if ($action === 'create_menu') {
        $nama = trim($_POST['nama_menu'] ?? '');
        $id_cat = (int)($_POST['id_category'] ?? 1);
        $harga = max(0, (float)($_POST['harga'] ?? 0));
        $estimasi = max(1, min(60, (int)($_POST['estimasi_menit'] ?? 5)));
        $desk = trim($_POST['deskripsi'] ?? '');
        $stok_label = trim($_POST['stok_label'] ?? '') ?: 'Tersedia';
        $avail = isset($_POST['is_available']) ? 1 : 0;

        if ($nama === '' || strLength($nama) > 100 || $harga <= 0) {
            $flashErr = 'Nama menu (maks. 100 karakter) dan harga wajib diisi dengan benar.';
        } else {
            $up = handleImageUpload('gambar', 'uploads/menu', 'menu');
            if (!$up['ok']) {
                $flashErr = $up['error'];
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO menus (id_category, nama_menu, deskripsi, harga, estimasi_menit, gambar, stok_label, is_available, is_deleted)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
                ");
                $stmt->execute([$id_cat, $nama, $desk, $harga, $estimasi, $up['path'], $avail ? $stok_label : 'Habis', $avail]);
                $flashOk = 'Menu "' . $nama . '" berhasil ditambahkan.';
            }
        }
    }

    // 2. Edit menu yang sudah ada
    if ($action === 'update_menu') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        $nama = trim($_POST['nama_menu'] ?? '');
        $id_cat = (int)($_POST['id_category'] ?? 1);
        $harga = max(0, (float)($_POST['harga'] ?? 0));
        $estimasi = max(1, min(60, (int)($_POST['estimasi_menit'] ?? 5)));
        $desk = trim($_POST['deskripsi'] ?? '');
        $stok_label = trim($_POST['stok_label'] ?? '') ?: 'Tersedia';
        $avail = isset($_POST['is_available']) ? 1 : 0;

        $oldStmt = $pdo->prepare("SELECT gambar FROM menus WHERE id_menu = ?");
        $oldStmt->execute([$id_menu]);
        $oldImg = $oldStmt->fetchColumn();

        if ($nama === '' || strLength($nama) > 100 || $harga <= 0) {
            $flashErr = 'Nama menu (maks. 100 karakter) dan harga wajib valid.';
        } else {
            $up = handleImageUpload('gambar', 'uploads/menu', 'menu');
            if (!$up['ok']) {
                $flashErr = $up['error'];
            } else {
                $newImg = $up['path'] ?: $oldImg; // Pertahankan foto lama jika tidak ganti gambar
                $stmt = $pdo->prepare("
                    UPDATE menus
                    SET id_category = ?, nama_menu = ?, deskripsi = ?, harga = ?, estimasi_menit = ?,
                        gambar = ?, stok_label = ?, is_available = ?
                    WHERE id_menu = ? AND is_deleted = 0
                ");
                $stmt->execute([$id_cat, $nama, $desk, $harga, $estimasi, $newImg, $avail ? $stok_label : 'Habis', $avail, $id_menu]);
                $flashOk = 'Perubahan menu "' . $nama . '" berhasil disimpan.';
            }
        }
    }

    // 3. Soft-delete menu (riwayat transaksi lama tetap aman)
    if ($action === 'delete_menu') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        $pdo->prepare("UPDATE menus SET is_deleted = 1, is_available = 0 WHERE id_menu = ?")->execute([$id_menu]);
        $flashOk = 'Menu berhasil dihapus dari katalog.';
    }

    // 4. Ubah status stok cepat (Tersedia <-> Habis)
    if ($action === 'toggle_stock') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        // Evaluasi stok_label lebih dulu sebelum is_available dibalik
        $pdo->prepare("
            UPDATE menus
            SET stok_label = IF(is_available = 1, 'Habis', 'Tersedia'),
                is_available = IF(is_available = 1, 0, 1)
            WHERE id_menu = ? AND is_deleted = 0
        ")->execute([$id_menu]);
        $flashOk = 'Status stok menu diperbarui.';
    }

    // 5. Unggah / ganti gambar QRIS asli penjual
    if ($action === 'upload_qris') {
        $up = handleImageUpload('qris_file', 'uploads/qris', 'qris_penjual');
        if (!$up['ok']) {
            $flashErr = $up['error'];
        } elseif (!$up['path']) {
            $flashErr = 'Pilih file gambar QRIS terlebih dahulu.';
        } else {
            saveSetting($pdo, 'qris_image', $up['path']);
            $flashOk = 'Gambar QRIS asli penjual berhasil diperbarui!';
        }
    }

    // 6. Simpan pengaturan Promo Jam Sepi
    if ($action === 'save_promo') {
        $namaPromo = trim($_POST['nama_promo'] ?? 'Promo Jam Sepi KantinMU');
        $persen = max(1, min(90, (int)($_POST['potongan_persen'] ?? 10)));
        $mulai = trim($_POST['jam_mulai'] ?? '13:30');
        $selesai = trim($_POST['jam_selesai'] ?? '16:00');
        $active = isset($_POST['is_active']) ? 1 : 0;

        if (!preg_match('/^\d{2}:\d{2}$/', $mulai) || !preg_match('/^\d{2}:\d{2}$/', $selesai)) {
            $flashErr = 'Format jam promo tidak valid.';
        } else {
            $pdo->prepare("UPDATE promos SET nama_promo = ?, potongan_persen = ?, jam_mulai = ?, jam_selesai = ?, is_active = ? WHERE id_promo = 1")
                ->execute([$namaPromo, $persen, $mulai . ':00', $selesai . ':00', $active]);
            $flashOk = 'Pengaturan Promo Jam Sepi berhasil disimpan.';
        }
    }

    // 7. Tambah titik Drop-Point baru (pastikan jadwal kloter berisi jam valid)
    if ($action === 'add_droppoint') {
        $gedung = trim($_POST['nama_titik_gedung'] ?? '');
        $kloter = trim($_POST['jadwal_kloter'] ?? '');
        $slots = parseDropPointSlots($kloter);
        if ($gedung === '' || strLength($gedung) > 100 || empty($slots)) {
            $flashErr = 'Isi nama gedung dan minimal 1 jam kloter valid (contoh: 11:00, 13:00).';
        } else {
            $kloterFormatted = implode(', ', $slots) . ' WIB';
            $pdo->prepare("INSERT INTO drop_point (nama_titik_gedung, jadwal_kloter, is_active) VALUES (?, ?, 1)")
                ->execute([$gedung, $kloterFormatted]);
            $flashOk = 'Titik Drop-Point baru ditambahkan.';
        }
    }

    // 8. Aktif / nonaktifkan titik Drop-Point
    if ($action === 'toggle_droppoint') {
        $id_dp = (int)($_POST['id_droppoint'] ?? 0);
        $pdo->prepare("UPDATE drop_point SET is_active = IF(is_active = 1, 0, 1) WHERE id_droppoint = ?")->execute([$id_dp]);
        $flashOk = 'Status Drop-Point diperbarui.';
    }
}

// =========================================================================
// AMBIL DATA TERBARU UNTUK TAMPILAN HALAMAN
// =========================================================================
$settings = getSettings($pdo, true);
$qrisSrc = resolveQrisImage($pdo);
$categories = $pdo->query("SELECT * FROM categories ORDER BY urutan_tampil ASC")->fetchAll();
$menus = $pdo->query("
    SELECT m.*, c.nama_kategori
    FROM menus m
    JOIN categories c ON m.id_category = c.id_category
    WHERE m.is_deleted = 0
    ORDER BY m.id_category ASC, m.id_menu DESC
")->fetchAll();
$promo = $pdo->query("SELECT * FROM promos WHERE id_promo = 1")->fetch();
$dropPoints = $pdo->query("SELECT * FROM drop_point ORDER BY id_droppoint ASC")->fetchAll();

// Jika ada ?edit=ID, muat data menu tersebut ke form edit
$editMenu = null;
if (isset($_GET['edit'])) {
    $eStmt = $pdo->prepare("SELECT * FROM menus WHERE id_menu = ? AND is_deleted = 0");
    $eStmt->execute([(int)$_GET['edit']]);
    $editMenu = $eStmt->fetch() ?: null;
}

renderHead('Kelola Menu, QRIS & Pengaturan');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-12">
<?php include 'navbar.php'; ?>

<main class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
  <div>
    <h1 class="font-extrabold text-xl">Kelola Menu, QRIS &amp; Pengaturan — <?= e($settings['nama_penjual']) ?></h1>
    <p class="text-xs text-sage-muted">Tambah, ubah, atau hapus menu langsung dari web tanpa perlu membuka database.</p>
  </div>

  <?php if ($flashOk): ?>
    <div class="p-3.5 rounded-xl bg-brand-light text-brand-ink border border-sage-border text-xs font-semibold"><?= e($flashOk) ?></div>
  <?php endif; ?>
  <?php if ($flashErr): ?>
    <div class="p-3.5 rounded-xl bg-red-50 text-red-700 border border-red-200 text-xs font-semibold"><?= e($flashErr) ?></div>
  <?php endif; ?>

  <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
    <!-- Form Tambah / Edit Menu -->
    <section class="lg:col-span-5 bg-white rounded-2xl border border-sage-border p-5 shadow-sm h-fit">
      <div class="flex items-center justify-between mb-4">
        <h2 class="font-bold text-base"><?= $editMenu ? 'Edit Menu #' . (int)$editMenu['id_menu'] : '+ Tambah Menu Baru' ?></h2>
        <?php if ($editMenu): ?>
          <a href="kelola_menu.php" class="text-xs text-sage-muted underline">Batal Edit</a>
        <?php endif; ?>
      </div>

      <form method="POST" enctype="multipart/form-data" class="space-y-3.5">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="<?= $editMenu ? 'update_menu' : 'create_menu' ?>">
        <?php if ($editMenu): ?>
          <input type="hidden" name="id_menu" value="<?= (int)$editMenu['id_menu'] ?>">
        <?php endif; ?>

        <div>
          <label class="block text-xs font-semibold mb-1">Nama Menu</label>
          <input name="nama_menu" type="text" required maxlength="100" value="<?= e($editMenu['nama_menu'] ?? '') ?>" placeholder="Misal: Nasi Telur Barendo" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold mb-1">Kategori</label>
            <select name="id_category" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
              <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id_category'] ?>" <?= ((int)($editMenu['id_category'] ?? 1) === (int)$c['id_category']) ? 'selected' : '' ?>>
                  <?= e($c['nama_kategori']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold mb-1">Harga (Rp)</label>
            <input name="harga" type="number" min="500" step="500" required value="<?= e($editMenu['harga'] ?? '') ?>" placeholder="12000" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold mb-1">Estimasi Masak (Menit)</label>
            <input name="estimasi_menit" type="number" min="1" max="60" value="<?= e($editMenu['estimasi_menit'] ?? 5) ?>" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
          </div>
          <div>
            <label class="block text-xs font-semibold mb-1">Label Stok</label>
            <input name="stok_label" type="text" maxlength="40" value="<?= e($editMenu['stok_label'] ?? 'Tersedia') ?>" placeholder="Tersedia / Sisa 5" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold mb-1">Deskripsi Singkat</label>
          <textarea name="deskripsi" rows="2" maxlength="300" placeholder="Penjelasan singkat menu..." class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand"><?= e($editMenu['deskripsi'] ?? '') ?></textarea>
        </div>

        <div>
          <label class="block text-xs font-semibold mb-1">Foto Makanan (JPG/PNG/WEBP, maks 3 MB)</label>
          <input name="gambar" type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-xs text-sage-muted file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:bg-brand-light file:text-brand-ink file:font-semibold">
          <p class="text-[11px] text-sage-muted mt-1">Disimpan otomatis ke folder <code>uploads/menu/</code>.</p>
        </div>

        <label class="flex items-center gap-2 text-xs font-semibold pt-1">
          <input type="checkbox" name="is_available" <?= (!$editMenu || $editMenu['is_available']) ? 'checked' : '' ?> class="w-4 h-4 rounded text-brand focus:ring-brand">
          Tersedia untuk dipesan hari ini
        </label>

        <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl transition-colors">
          <?= $editMenu ? 'Simpan Perubahan Menu' : 'Tambahkan Menu' ?>
        </button>
      </form>
    </section>

    <!-- Daftar Menu Aktif -->
    <section class="lg:col-span-7 bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <div class="flex items-center justify-between mb-4">
        <h2 class="font-bold text-base">Daftar Menu Aktif (<?= count($menus) ?>)</h2>
        <a href="index.php" class="text-xs font-semibold text-brand hover:underline">Lihat Tampilan Pembeli →</a>
      </div>

      <div class="space-y-3">
        <?php foreach ($menus as $m):
          $imgSrc = resolveMenuImage($m['gambar']);
        ?>
          <div class="p-3.5 rounded-xl border border-sage-border bg-sage-bg/40 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
              <div class="w-14 h-14 rounded-xl bg-brand-light border border-sage-border overflow-hidden shrink-0 flex items-center justify-center">
                <?php if ($imgSrc): ?>
                  <img src="<?= e($imgSrc) ?>" alt="<?= e($m['nama_menu']) ?>" class="w-full h-full object-cover">
                <?php else: ?>
                  <span class="material-symbols-outlined text-brand">restaurant</span>
                <?php endif; ?>
              </div>
              <div class="min-w-0">
                <p class="font-bold text-sm text-sage-ink truncate"><?= e($m['nama_menu']) ?></p>
                <p class="text-xs text-sage-muted"><?= e($m['nama_kategori']) ?> · <span class="font-mono font-bold text-brand"><?= formatRp($m['harga']) ?></span> · ~<?= (int)$m['estimasi_menit'] ?> mnt</p>
              </div>
            </div>

            <div class="flex items-center gap-1.5 shrink-0">
              <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="toggle_stock">
                <input type="hidden" name="id_menu" value="<?= (int)$m['id_menu'] ?>">
                <button type="submit" class="px-2.5 py-1.5 rounded-lg text-[11px] font-bold <?= $m['is_available'] ? 'bg-brand-light text-brand-ink' : 'bg-red-100 text-red-700' ?>">
                  <?= $m['is_available'] ? 'Tersedia' : 'Habis' ?>
                </button>
              </form>
              <a href="kelola_menu.php?edit=<?= (int)$m['id_menu'] ?>" class="px-2.5 py-1.5 rounded-lg bg-white border border-sage-border hover:bg-sage-soft text-xs font-semibold">Edit</a>
              <form method="POST" onsubmit="return confirm('Hapus menu <?= e(addslashes($m['nama_menu'])) ?> dari katalog?')">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_menu">
                <input type="hidden" name="id_menu" value="<?= (int)$m['id_menu'] ?>">
                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-white border border-red-200 hover:bg-red-50 text-red-700 text-xs font-semibold">Hapus</button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  </div>

  <!-- Baris Bawah: QRIS Asli + Promo Jam Sepi + Drop-Point -->
  <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Upload QRIS Asli Penjual -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm space-y-3.5">
      <h2 class="font-bold text-base flex items-center gap-2">
        <span class="material-symbols-outlined text-brand">qr_code_2</span>QRIS Asli Penjual
      </h2>
      <div class="bg-sage-bg border border-sage-border rounded-xl p-3 flex justify-center">
        <img src="<?= e($qrisSrc) ?>?v=<?= @filemtime(__DIR__ . '/' . $qrisSrc) ?: time() ?>" alt="QRIS Penjual" class="max-h-44 rounded-lg object-contain">
      </div>
      <form method="POST" enctype="multipart/form-data" class="space-y-2.5">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="upload_qris">
        <input name="qris_file" type="file" accept="image/jpeg,image/png,image/webp" required class="w-full text-xs text-sage-muted file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-brand-light file:text-brand-ink file:font-semibold">
        <button type="submit" class="w-full min-h-[40px] rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Unggah / Ganti QRIS Asli</button>
      </form>
      <p class="text-[11px] text-sage-muted">Atau taruh file <code>qris_penjual.png</code> / <code>.jpg</code> langsung ke folder <code>uploads/qris/</code>.</p>
    </section>

    <!-- Pengaturan Promo Jam Sepi -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm">
      <?php if ($promo): ?>
        <form method="POST" class="space-y-3">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save_promo">
          <h2 class="font-bold text-base flex items-center gap-2">
            <span class="material-symbols-outlined text-brand">local_offer</span>Promo Jam Sepi
          </h2>
          <p class="text-[11px] text-sage-muted">Diskon otomatis aktif di halaman katalog &amp; checkout pada jam yang ditentukan (WIB).</p>
          <div>
            <label class="block text-xs font-semibold mb-1">Nama Promo</label>
            <input name="nama_promo" type="text" maxlength="100" value="<?= e($promo['nama_promo']) ?>" class="w-full rounded-xl border-sage-border text-xs">
          </div>
          <div class="grid grid-cols-3 gap-2">
            <div>
              <label class="block text-[11px] font-semibold mb-1">Diskon (%)</label>
              <input name="potongan_persen" type="number" min="1" max="90" value="<?= (int)$promo['potongan_persen'] ?>" class="w-full rounded-xl border-sage-border text-xs font-mono">
            </div>
            <div>
              <label class="block text-[11px] font-semibold mb-1">Mulai</label>
              <input name="jam_mulai" type="time" value="<?= substr($promo['jam_mulai'], 0, 5) ?>" class="w-full rounded-xl border-sage-border text-xs font-mono">
            </div>
            <div>
              <label class="block text-[11px] font-semibold mb-1">Selesai</label>
              <input name="jam_selesai" type="time" value="<?= substr($promo['jam_selesai'], 0, 5) ?>" class="w-full rounded-xl border-sage-border text-xs font-mono">
            </div>
          </div>
          <label class="flex items-center gap-2 text-xs font-semibold pt-1">
            <input type="checkbox" name="is_active" <?= $promo['is_active'] ? 'checked' : '' ?> class="w-4 h-4 rounded text-brand">
            Aktifkan Promo pada Jam Tersebut
          </label>
          <button type="submit" class="w-full min-h-[40px] rounded-xl bg-brand hover:bg-brand-hover text-white text-xs font-bold">Simpan Promo</button>
        </form>
      <?php endif; ?>
    </section>

    <!-- Kelola Drop-Point Kampus -->
    <section class="bg-white rounded-2xl border border-sage-border p-5 shadow-sm space-y-3.5">
      <h2 class="font-bold text-base flex items-center gap-2">
        <span class="material-symbols-outlined text-brand">location_on</span>Titik Drop-Point Kampus
      </h2>
      <div class="space-y-2 max-h-48 overflow-y-auto">
        <?php foreach ($dropPoints as $dp): ?>
          <form method="POST" class="p-2.5 rounded-xl bg-sage-bg border border-sage-border flex items-center justify-between gap-2 text-xs">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="toggle_droppoint">
            <input type="hidden" name="id_droppoint" value="<?= (int)$dp['id_droppoint'] ?>">
            <div class="min-w-0">
              <p class="font-bold truncate"><?= e($dp['nama_titik_gedung']) ?></p>
              <p class="text-[11px] text-sage-muted truncate"><?= e($dp['jadwal_kloter']) ?></p>
            </div>
            <button type="submit" class="px-2.5 py-1 rounded-lg text-[10px] font-bold shrink-0 <?= $dp['is_active'] ? 'bg-brand-light text-brand-ink' : 'bg-stone-200 text-stone-600' ?>">
              <?= $dp['is_active'] ? 'Aktif' : 'Nonaktif' ?>
            </button>
          </form>
        <?php endforeach; ?>
      </div>

      <form method="POST" class="pt-3 border-t border-sage-border space-y-2">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_droppoint">
        <input name="nama_titik_gedung" type="text" required maxlength="100" placeholder="Nama gedung baru..." class="w-full rounded-xl border-sage-border text-xs">
        <input name="jadwal_kloter" type="text" required maxlength="100" placeholder="Jadwal kloter (misal: 11:00, 13:00)" class="w-full rounded-xl border-sage-border text-xs">
        <button type="submit" class="w-full min-h-[38px] rounded-xl bg-brand-light hover:bg-brand text-brand-ink hover:text-white text-xs font-bold transition-colors">+ Tambah Drop-Point</button>
      </form>
    </section>
  </div>
</main>
</body>
</html>