<?php
require 'config.php';

// =========================================================================
// HANDLER POST: TAMBAH, KURANGI & UBAH QTY KERANJANG (MAKS. 50 PORSI/ITEM)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $action = $_POST['action'] ?? '';
    $catRedirect = urlencode($_POST['cat'] ?? 'semua');

    if ($action === 'add_cart') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        $qty = max(1, min(50, (int)($_POST['qty'] ?? 1)));
        $catatan = trim($_POST['catatan_kustom'] ?? '');
        if ($catatan === '') $catatan = 'Standar';
        if (strLength($catatan) > 120) $catatan = mb_substr($catatan, 0, 120, 'UTF-8');

        $stmt = $pdo->prepare("SELECT * FROM menus WHERE id_menu = ? AND is_available = 1 AND is_deleted = 0");
        $stmt->execute([$id_menu]);
        $menu = $stmt->fetch();

        if ($menu) {
            $found = false;
            foreach ($_SESSION['cart'] as &$item) {
                if ((int)$item['id_menu'] === $id_menu && $item['catatan_kustom'] === $catatan) {
                    $item['qty'] = min(50, (int)$item['qty'] + $qty); // Batasi maksimal 50 porsi
                    $found = true;
                    break;
                }
            }
            unset($item);
            if (!$found) {
                $_SESSION['cart'][] = [
                    'id_menu' => $id_menu,
                    'nama_menu' => $menu['nama_menu'],
                    'harga_satuan' => (float)$menu['harga'],
                    'catatan_kustom' => $catatan,
                    'qty' => $qty
                ];
            }
        }
        header('Location: index.php?cat=' . $catRedirect . '&added=1');
        exit;
    }

    if ($action === 'dec_cart') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        for ($i = count($_SESSION['cart']) - 1; $i >= 0; $i--) {
            if ((int)$_SESSION['cart'][$i]['id_menu'] === $id_menu) {
                $_SESSION['cart'][$i]['qty'] -= 1;
                if ($_SESSION['cart'][$i]['qty'] <= 0) {
                    array_splice($_SESSION['cart'], $i, 1);
                }
                break;
            }
        }
        header('Location: index.php?cat=' . $catRedirect);
        exit;
    }

    if ($action === 'update_qty') {
        $idx = (int)($_POST['idx'] ?? -1);
        $delta = (int)($_POST['delta'] ?? 0);
        if (isset($_SESSION['cart'][$idx])) {
            $newQty = (int)$_SESSION['cart'][$idx]['qty'] + $delta;
            if ($newQty <= 0) {
                array_splice($_SESSION['cart'], $idx, 1);
            } else {
                $_SESSION['cart'][$idx]['qty'] = min(50, $newQty); // Batasi maksimal 50 porsi
            }
        }
        header('Location: index.php?open_cart=1');
        exit;
    }
}

// =========================================================================
// QUERY KATALOG MENU, FILTER KATEGORI, PENCARIAN & ESTIMASI ANTREAN
// =========================================================================
$settings = getSettings($pdo);
$activeCat = $_GET['cat'] ?? 'semua';
$search = trim($_GET['q'] ?? '');

$categories = $pdo->query("SELECT * FROM categories ORDER BY urutan_tampil ASC")->fetchAll();
$sql = "SELECT m.*, c.slug AS cat_slug, c.nama_kategori
        FROM menus m
        JOIN categories c ON m.id_category = c.id_category
        WHERE m.is_deleted = 0";
$params = [];
if ($activeCat !== 'semua') {
    $sql .= " AND c.slug = ?";
    $params[] = $activeCat;
}
if ($search !== '') {
    $sql .= " AND (m.nama_menu LIKE ? OR m.deskripsi LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$sql .= " ORDER BY m.is_available DESC, m.id_category ASC, m.id_menu ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$menus = $stmt->fetchAll();

$wait = getCurrentWaitEstimate($pdo);
$promo = getActivePromo($pdo);

// Hitung ringkasan keranjang untuk badge & bar bawah
$cartQty = 0;
$cartTotal = 0;
$qtyByMenu = [];
foreach ($_SESSION['cart'] as $ci) {
    $cartQty += (int)$ci['qty'];
    $cartTotal += (float)$ci['harga_satuan'] * (int)$ci['qty'];
    $mid = (int)$ci['id_menu'];
    $qtyByMenu[$mid] = ($qtyByMenu[$mid] ?? 0) + (int)$ci['qty'];
}

renderHead('Katalog Menu');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-28">
<?php include 'navbar.php'; ?>

<main class="max-w-6xl mx-auto px-4 sm:px-6 py-5 space-y-5">
  <?php if (isset($_GET['added'])): ?>
    <div class="px-4 py-2.5 rounded-xl bg-brand-light text-brand-ink border border-sage-border text-xs font-semibold flex items-center justify-between">
      <span class="inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-[16px]">check_circle</span>Menu berhasil ditambahkan ke keranjang.</span>
      <button type="button" onclick="document.getElementById('cart-drawer').classList.remove('hidden')" class="underline font-bold">Lihat Keranjang</button>
    </div>
  <?php endif; ?>

  <!-- Hero Banner -->
  <section class="rounded-2xl bg-gradient-to-br from-brand to-brand-hover text-white p-5 sm:p-7 shadow-sm relative overflow-hidden">
    <div class="relative z-10 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div class="space-y-2 max-w-2xl">
        <div class="flex flex-wrap items-center gap-2">
          <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white/15 text-emerald-50 text-xs font-semibold">
            <span class="material-symbols-outlined text-[14px]">location_on</span><?= e($settings['nama_warung']) ?> · <?= e($settings['lokasi_warung']) ?>
          </span>
          <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-white/15 text-emerald-50 text-xs font-semibold">
            <span class="material-symbols-outlined text-[14px]">schedule</span>Estimasi ~<?= $wait['minutes'] ?> mnt (<?= $wait['portions'] ?> porsi antre)
          </span>
        </div>
        <h1 class="font-extrabold text-xl sm:text-3xl tracking-tight leading-snug">
          Pesan Praktis di Sela Jam Kuliah, Tanpa Antre Lama
        </h1>
        <p class="text-xs sm:text-sm text-emerald-100/90">
          Ambil sendiri di counter <b><?= e($settings['nama_penjual']) ?></b> (Self-Pickup) atau antar bareng ke titik gedung kuliah (Drop-Point). Bisa pesan langsung tanpa login!
        </p>
      </div>

      <?php if ($promo): ?>
        <div class="bg-white/15 backdrop-blur-sm border border-white/25 rounded-xl p-3.5 shrink-0 max-w-xs">
          <div class="flex items-center gap-1.5 text-amber-200 text-xs font-bold mb-1">
            <span class="material-symbols-outlined text-[16px]">local_offer</span>PROMO AKTIF SEKARANG
          </div>
          <p class="font-bold text-sm"><?= e($promo['nama_promo']) ?></p>
          <p class="text-xs text-emerald-100">Diskon <b><?= (int)$promo['potongan_persen'] ?>%</b> · Jam <?= substr($promo['jam_mulai'], 0, 5) ?>–<?= substr($promo['jam_selesai'], 0, 5) ?></p>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Pencarian & Filter Kategori -->
  <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
    <div class="flex gap-2 overflow-x-auto pb-1 no-scrollbar">
      <a href="index.php?cat=semua<?= $search ? '&q=' . urlencode($search) : '' ?>" class="px-4 py-2 rounded-full text-xs sm:text-sm font-semibold whitespace-nowrap transition-colors <?= $activeCat === 'semua' ? 'bg-brand text-white shadow-sm' : 'bg-white text-sage-ink border border-sage-border hover:bg-sage-soft' ?>">Semua</a>
      <?php foreach ($categories as $c): ?>
        <a href="index.php?cat=<?= e($c['slug']) ?><?= $search ? '&q=' . urlencode($search) : '' ?>" class="px-4 py-2 rounded-full text-xs sm:text-sm font-semibold whitespace-nowrap transition-colors <?= $activeCat === $c['slug'] ? 'bg-brand text-white shadow-sm' : 'bg-white text-sage-ink border border-sage-border hover:bg-sage-soft' ?>"><?= e($c['nama_kategori']) ?></a>
      <?php endforeach; ?>
    </div>

    <form method="GET" class="relative w-full sm:w-64">
      <input type="hidden" name="cat" value="<?= e($activeCat) ?>">
      <input name="q" value="<?= e($search) ?>" type="text" placeholder="Cari menu favorit..." class="w-full pl-9 pr-3 py-2 rounded-full bg-white border border-sage-border text-xs sm:text-sm focus:border-brand focus:ring-brand">
      <span class="material-symbols-outlined text-[18px] text-sage-muted absolute left-3 top-2.5">search</span>
    </form>
  </div>

  <!-- Grid Menu -->
  <?php if (empty($menus)): ?>
    <div class="bg-white rounded-2xl border border-sage-border p-10 text-center text-sm text-sage-muted">
      Menu tidak ditemukan. <a href="index.php" class="text-brand font-bold underline">Tampilkan semua menu</a>
    </div>
  <?php else: ?>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-5">
      <?php foreach ($menus as $m):
        $avail = (bool)$m['is_available'];
        $imgSrc = resolveMenuImage($m['gambar']);
        $inCartQty = $qtyByMenu[(int)$m['id_menu']] ?? 0;
        $catIcon = $m['cat_slug'] === 'minuman' ? 'local_cafe' : ($m['cat_slug'] === 'camilan' ? 'bakery_dining' : 'ramen_dining');
      ?>
        <article class="bg-white rounded-2xl border border-sage-border overflow-hidden flex flex-col justify-between shadow-sm hover:shadow-md transition-shadow <?= $avail ? '' : 'opacity-70' ?>">
          <div>
            <div class="relative h-44 bg-sage-soft overflow-hidden">
              <?php if ($imgSrc): ?>
                <img src="<?= e($imgSrc) ?>" alt="<?= e($m['nama_menu']) ?>" class="w-full h-full object-cover <?= $avail ? '' : 'grayscale' ?>">
              <?php else: ?>
                <div class="w-full h-full flex flex-col items-center justify-center bg-gradient-to-br from-brand-light to-sage-soft text-brand">
                  <span class="material-symbols-outlined text-[48px] opacity-80"><?= $catIcon ?></span>
                  <span class="text-[11px] font-semibold text-brand-ink/70 mt-1"><?= e($m['nama_kategori']) ?></span>
                </div>
              <?php endif; ?>

              <span class="absolute top-3 left-3 px-2.5 py-1 rounded-full text-[11px] font-bold shadow-sm <?= $avail ? 'bg-white/95 text-brand-ink' : 'bg-red-100 text-red-800' ?>">
                <?= $avail ? e($m['stok_label'] ?: 'Tersedia') : 'Habis' ?>
              </span>
              <span class="absolute bottom-2.5 right-2.5 px-2 py-0.5 rounded-full bg-black/55 text-white text-[11px] font-medium inline-flex items-center gap-1">
                <span class="material-symbols-outlined text-[13px]">timer</span>~<?= (int)$m['estimasi_menit'] ?> mnt
              </span>
            </div>

            <div class="p-4">
              <div class="flex items-start justify-between gap-2 mb-1">
                <h3 class="font-bold text-base text-sage-ink leading-snug"><?= e($m['nama_menu']) ?></h3>
                <span class="font-mono font-extrabold text-sm text-brand shrink-0"><?= formatRp($m['harga']) ?></span>
              </div>
              <p class="text-xs text-sage-muted leading-relaxed"><?= e($m['deskripsi']) ?></p>
            </div>
          </div>

          <div class="px-4 pb-4 flex items-center gap-2">
            <?php if ($avail): ?>
              <div class="inline-flex items-center rounded-xl border border-sage-border overflow-hidden shrink-0 bg-sage-bg">
                <form method="POST">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="dec_cart">
                  <input type="hidden" name="id_menu" value="<?= (int)$m['id_menu'] ?>">
                  <input type="hidden" name="cat" value="<?= e($activeCat) ?>">
                  <button type="submit" <?= $inCartQty <= 0 ? 'disabled' : '' ?> class="min-h-[42px] w-9 hover:bg-red-50 hover:text-red-700 disabled:opacity-35 font-bold text-base flex items-center justify-center">−</button>
                </form>
                <span class="min-h-[42px] w-8 bg-white font-mono text-xs font-bold flex items-center justify-center"><?= $inCartQty ?></span>
                <form method="POST">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="add_cart">
                  <input type="hidden" name="id_menu" value="<?= (int)$m['id_menu'] ?>">
                  <input type="hidden" name="qty" value="1">
                  <input type="hidden" name="catatan_kustom" value="Standar">
                  <input type="hidden" name="cat" value="<?= e($activeCat) ?>">
                  <button type="submit" <?= $inCartQty >= 50 ? 'disabled' : '' ?> class="min-h-[42px] w-9 bg-brand-light hover:bg-brand text-brand-ink hover:text-white disabled:opacity-35 font-bold text-base flex items-center justify-center transition-colors">+</button>
                </form>
              </div>
              <button type="button" onclick="openCustomModal(<?= (int)$m['id_menu'] ?>, <?= e(json_encode($m['nama_menu'])) ?>, <?= e(json_encode(formatRp($m['harga']))) ?>)" class="flex-1 min-h-[42px] bg-brand hover:bg-brand-hover text-white font-semibold text-xs sm:text-sm rounded-xl transition-colors">
                + Catatan
              </button>
            <?php else: ?>
              <button type="button" disabled class="w-full min-h-[42px] bg-sage-soft text-sage-muted font-semibold text-xs rounded-xl cursor-not-allowed">Stok Sedang Habis</button>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</main>

<!-- Modal Catatan Kustom -->
<div id="custom-modal" class="hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-[2px] flex items-end sm:items-center justify-center p-4">
  <form method="POST" class="bg-white w-full max-w-md rounded-2xl p-5 border border-sage-border shadow-xl space-y-3.5">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="add_cart">
    <input type="hidden" name="cat" value="<?= e($activeCat) ?>">
    <input type="hidden" id="modal-menu-id" name="id_menu" value="">
    <div class="flex justify-between items-start">
      <div>
        <h3 id="modal-item-name" class="font-bold text-base text-sage-ink">Nama Menu</h3>
        <p id="modal-item-price" class="font-mono text-sm text-brand font-bold">Rp 0</p>
      </div>
      <button type="button" onclick="document.getElementById('custom-modal').classList.add('hidden')" class="p-1 text-sage-muted hover:text-sage-ink">
        <span class="material-symbols-outlined">close</span>
      </button>
    </div>

    <div>
      <label class="block text-xs font-semibold mb-1.5">Catatan untuk Dapur (Opsional)</label>
      <div class="flex flex-wrap gap-1.5 mb-2">
        <?php foreach (['Pedas Sedang', 'Pedas Level 3', 'Tanpa Sambal', 'Es Sedikit', 'Gula Sedikit'] as $chip): ?>
          <button type="button" onclick="document.getElementById('modal-note').value='<?= $chip ?>'" class="px-2.5 py-1 text-xs rounded-full bg-sage-bg hover:bg-brand-light border border-sage-border"><?= $chip ?></button>
        <?php endforeach; ?>
      </div>
      <input id="modal-note" name="catatan_kustom" type="text" maxlength="120" placeholder="Misal: sambal pisah, tanpa timun" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
    </div>

    <div class="flex items-center justify-between">
      <span class="text-xs font-semibold">Jumlah Porsi</span>
      <input type="number" name="qty" min="1" max="50" value="1" class="w-24 rounded-xl border-sage-border text-center font-mono text-sm focus:border-brand focus:ring-brand">
    </div>

    <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl">Tambahkan ke Keranjang</button>
  </form>
</div>

<!-- Drawer Keranjang -->
<div id="cart-drawer" class="<?= isset($_GET['open_cart']) ? '' : 'hidden' ?> fixed inset-0 z-50 bg-black/50 flex justify-end">
  <div class="bg-white w-full max-w-md h-full flex flex-col justify-between p-5 shadow-2xl">
    <div>
      <div class="flex items-center justify-between pb-3 border-b border-sage-border">
        <h3 class="font-bold text-lg">Keranjang Pesanan</h3>
        <button type="button" onclick="document.getElementById('cart-drawer').classList.add('hidden')" class="p-1.5 rounded-lg hover:bg-sage-soft">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>
      <div class="divide-y divide-sage-border max-h-[65vh] overflow-y-auto mt-2">
        <?php if (empty($_SESSION['cart'])): ?>
          <p class="py-10 text-center text-sm text-sage-muted">Keranjang masih kosong.</p>
        <?php else: foreach ($_SESSION['cart'] as $idx => $ci): ?>
          <div class="py-3 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <p class="font-semibold text-sm truncate"><?= e($ci['nama_menu']) ?></p>
              <p class="text-xs text-sage-muted">Catatan: <?= e($ci['catatan_kustom']) ?> · <?= formatRp($ci['harga_satuan']) ?></p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_qty">
                <input type="hidden" name="idx" value="<?= $idx ?>">
                <input type="hidden" name="delta" value="-1">
                <button type="submit" class="w-7 h-7 rounded-lg border border-sage-border font-bold text-xs hover:bg-sage-soft">−</button>
              </form>
              <span class="font-mono text-xs font-bold w-5 text-center"><?= (int)$ci['qty'] ?></span>
              <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_qty">
                <input type="hidden" name="idx" value="<?= $idx ?>">
                <input type="hidden" name="delta" value="1">
                <button type="submit" <?= (int)$ci['qty'] >= 50 ? 'disabled' : '' ?> class="w-7 h-7 rounded-lg border border-sage-border font-bold text-xs hover:bg-sage-soft disabled:opacity-35">+</button>
              </form>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>

    <div class="pt-4 border-t border-sage-border space-y-3">
      <div class="flex justify-between items-center">
        <span class="text-sm font-semibold">Subtotal</span>
        <span class="font-mono font-extrabold text-lg text-brand"><?= formatRp($cartTotal) ?></span>
      </div>
      <a href="checkout.php" class="w-full min-h-[46px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl flex items-center justify-center gap-2">
        <span>Lanjut ke Checkout</span>
        <span class="material-symbols-outlined text-[18px]">arrow_forward</span>
      </a>
    </div>
  </div>
</div>

<!-- Sticky Bottom Bar Mobile-Friendly -->
<div class="fixed bottom-0 inset-x-0 z-30 bg-white/95 backdrop-blur-md border-t border-sage-border p-3 sm:p-4 shadow-lg">
  <div class="max-w-6xl mx-auto flex items-center justify-between gap-4">
    <button type="button" onclick="document.getElementById('cart-drawer').classList.remove('hidden')" class="text-left flex items-center gap-3">
      <div class="w-10 h-10 rounded-xl bg-brand-light text-brand flex items-center justify-center relative">
        <span class="material-symbols-outlined text-[22px]">shopping_bag</span>
        <span class="absolute -top-1.5 -right-1.5 min-w-[20px] h-5 px-1 rounded-full bg-brand text-white text-[11px] font-bold flex items-center justify-center"><?= $cartQty ?></span>
      </div>
      <div>
        <p class="text-[11px] text-sage-muted underline"><?= $cartQty ?> item dipilih (Klik ubah)</p>
        <p class="font-mono font-extrabold text-base sm:text-lg text-sage-ink"><?= formatRp($cartTotal) ?></p>
      </div>
    </button>
    <a href="checkout.php" class="min-h-[44px] px-5 py-2.5 rounded-xl bg-brand hover:bg-brand-hover text-white font-bold text-sm inline-flex items-center gap-1.5 shadow-sm">
      <span>Checkout</span>
      <span class="material-symbols-outlined text-[18px]">arrow_forward</span>
    </a>
  </div>
</div>

<script>
// Buka modal catatan kustom untuk menu yang dipilih
function openCustomModal(id, name, price) {
  document.getElementById('modal-menu-id').value = id;
  document.getElementById('modal-item-name').textContent = name;
  document.getElementById('modal-item-price').textContent = price;
  document.getElementById('modal-note').value = '';
  document.getElementById('custom-modal').classList.remove('hidden');
}
</script>
</body>
</html>