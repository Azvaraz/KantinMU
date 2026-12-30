<?php
require 'config.php';
requirePenjual(); // Khusus akun penjual

$settings = getSettings($pdo);

// =========================================================================
// HANDLER POST: SELESAIKAN BATCH MASAK, TIKET SATUAN & KONTROL STOK CEPAT
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $action = $_POST['action'] ?? '';

    // 1. Selesaikan semua item yang sama (menu + catatan) sekaligus
    if ($action === 'complete_batch') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        $catatan = (string)($_POST['catatan_kustom'] ?? '');
        $u = $pdo->prepare("
            UPDATE order_item oi
            JOIN orders o ON oi.id_order = o.id_order
            JOIN payments p ON o.id_order = p.id_order
            SET oi.is_cooked = 1
            WHERE p.status_bayar = 'LUNAS' AND o.status_pesanan = 'DIPROSES'
              AND oi.id_menu = ? AND oi.catatan_kustom = ?
        ");
        $u->execute([$id_menu, $catatan]);

        // Otomatis naikkan status pesanan menjadi SIAP jika seluruh itemnya selesai dimasak
        $pdo->exec("
            UPDATE orders o
            SET o.status_pesanan = 'SIAP',
                o.delivery_status = IF(o.tipe_layanan = 'droppoint', 'SIAP_KLOTER', '-')
            WHERE o.status_pesanan = 'DIPROSES'
              AND NOT EXISTS (
                SELECT 1 FROM order_item oi WHERE oi.id_order = o.id_order AND oi.is_cooked = 0
              )
        ");
    }

    // 2. Selesaikan seluruh item untuk satu tiket antrean
    if ($action === 'complete_ticket') {
        $id_order = (int)($_POST['id_order'] ?? 0);
        $pdo->prepare("UPDATE order_item SET is_cooked = 1 WHERE id_order = ?")->execute([$id_order]);
        $pdo->prepare("
            UPDATE orders
            SET status_pesanan = 'SIAP',
                delivery_status = IF(tipe_layanan = 'droppoint', 'SIAP_KLOTER', '-')
            WHERE id_order = ? AND status_pesanan = 'DIPROSES'
        ")->execute([$id_order]);
    }

    // 3. Toggle stok cepat langsung dari layar dapur
    if ($action === 'toggle_stock') {
        $id_menu = (int)($_POST['id_menu'] ?? 0);
        $pdo->prepare("
            UPDATE menus
            SET stok_label = IF(is_available = 1, 'Habis', 'Tersedia'),
                is_available = IF(is_available = 1, 0, 1)
            WHERE id_menu = ? AND is_deleted = 0
        ")->execute([$id_menu]);
    }

    header('Location: dapur.php');
    exit;
}

// =========================================================================
// AMBIL ANTREAN MASAK (HANYA PESANAN LUNAS & DIPROSES) + BATCHING MENU
// =========================================================================
$cookingOrders = $pdo->query("
    SELECT o.*, p.metode_bayar, p.status_bayar
    FROM orders o
    JOIN payments p ON o.id_order = p.id_order
    WHERE p.status_bayar = 'LUNAS' AND o.status_pesanan = 'DIPROSES'
    ORDER BY o.id_order ASC
")->fetchAll();

$itemsByOrder = [];
$batches = [];
$totalPortions = 0;

if ($cookingOrders) {
    $ids = implode(',', array_map('intval', array_column($cookingOrders, 'id_order')));
    $rows = $pdo->query("
        SELECT oi.*, o.nomor_antrean
        FROM order_item oi
        JOIN orders o ON oi.id_order = o.id_order
        WHERE oi.id_order IN ($ids)
        ORDER BY oi.id_item ASC
    ")->fetchAll();

    // Kelompokkan item belum matang berdasarkan id_menu + catatan_kustom
    foreach ($rows as $r) {
        $itemsByOrder[$r['id_order']][] = $r;
        if (!$r['is_cooked']) {
            $totalPortions += (int)$r['qty'];
            $key = $r['id_menu'] . '|||' . $r['catatan_kustom'];
            if (!isset($batches[$key])) {
                $batches[$key] = [
                    'id_menu' => (int)$r['id_menu'],
                    'nama_menu' => $r['nama_menu_snapshot'],
                    'catatan_kustom' => $r['catatan_kustom'],
                    'qty' => 0,
                    'queues' => []
                ];
            }
            $batches[$key]['qty'] += (int)$r['qty'];
            if (!in_array($r['nomor_antrean'], $batches[$key]['queues'], true)) {
                $batches[$key]['queues'][] = $r['nomor_antrean'];
            }
        }
    }
}

$pendingPayCount = (int)$pdo->query("
    SELECT COUNT(*) FROM payments p
    JOIN orders o ON p.id_order = o.id_order
    WHERE p.status_bayar = 'MENUNGGU_ACC' AND o.status_pesanan != 'BATAL'
")->fetchColumn();

$menus = $pdo->query("SELECT * FROM menus WHERE is_deleted = 0 ORDER BY id_category ASC, id_menu ASC")->fetchAll();

renderHead('Layar Dapur — Penjual');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen pb-10">
<?php include 'navbar.php'; ?>

<header class="bg-white border-b border-sage-border px-4 sm:px-6 py-4 shadow-sm">
  <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-3">
    <div class="flex items-center gap-3">
      <div class="w-11 h-11 rounded-xl bg-brand text-white flex items-center justify-center shadow-sm">
        <span class="material-symbols-outlined text-[24px]">skillet</span>
      </div>
      <div>
        <h1 class="font-extrabold text-lg sm:text-xl text-sage-ink">Layar Dapur (KDS) — <?= e($settings['nama_penjual']) ?></h1>
        <p class="text-xs text-sage-muted">Hanya menampilkan tiket LUNAS · Pembaruan otomatis setiap 15 detik</p>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-2">
      <span id="porsi-badge" class="px-3.5 py-2 rounded-xl bg-brand-light text-brand-ink border border-sage-border font-mono text-xs sm:text-sm font-bold"><?= $totalPortions ?> Porsi Aktif</span>
      <?php if ($pendingPayCount > 0): ?>
        <a href="kasir.php" class="px-3.5 py-2 rounded-xl bg-amber-100 text-amber-800 border border-amber-200 text-xs font-bold hover:bg-amber-200/70 transition-colors">
          <?= $pendingPayCount ?> Menunggu ACC Kasir →
        </a>
      <?php endif; ?>
    </div>
  </div>
</header>

<main id="kds-main" class="max-w-7xl mx-auto px-4 sm:px-6 py-6 grid grid-cols-1 lg:grid-cols-12 gap-6">
  <!-- Kolom Kiri: Smart Kitchen Batching & Kontrol Stok -->
  <section class="lg:col-span-5 space-y-5">
    <div>
      <h2 class="font-extrabold text-base sm:text-lg text-sage-ink mb-3 flex items-center gap-2">
        <span class="material-symbols-outlined text-brand">layers</span>Smart Kitchen Batching
      </h2>
      <div class="space-y-3.5">
        <?php if (empty($batches)): ?>
          <div class="bg-white border border-sage-border rounded-2xl p-6 text-center text-sm text-sage-muted shadow-sm">
            Semua kelompok masak sudah selesai!
          </div>
        <?php else: $i = 0; foreach ($batches as $b): $i++; ?>
          <div class="bg-white border-2 <?= $i === 1 ? 'border-brand' : 'border-sage-border' ?> rounded-2xl p-5 space-y-3 shadow-sm">
            <div class="flex items-start justify-between gap-3">
              <div>
                <span class="text-[11px] font-mono uppercase text-brand font-bold">Kelompok Masak #<?= $i ?></span>
                <h3 class="font-extrabold text-lg text-sage-ink mt-0.5"><?= e($b['nama_menu']) ?></h3>
                <p class="text-xs text-amber-700 font-semibold mt-1">Catatan: <?= e($b['catatan_kustom']) ?></p>
              </div>
              <div class="px-3.5 py-2 rounded-xl bg-brand text-white font-mono font-extrabold text-2xl shrink-0"><?= $b['qty'] ?>x</div>
            </div>
            <div class="flex flex-wrap gap-1.5 pt-2 border-t border-sage-border">
              <?php foreach ($b['queues'] as $q): ?>
                <span class="px-2.5 py-1 rounded-lg bg-sage-bg border border-sage-border font-mono text-xs font-semibold text-sage-ink">#<?= e($q) ?></span>
              <?php endforeach; ?>
            </div>
            <form method="POST">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="complete_batch">
              <input type="hidden" name="id_menu" value="<?= (int)$b['id_menu'] ?>">
              <input type="hidden" name="catatan_kustom" value="<?= e($b['catatan_kustom']) ?>">
              <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl transition-colors">
                Selesaikan Kelompok (<?= $b['qty'] ?> Porsi)
              </button>
            </form>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>

    <!-- Kontrol Stok Cepat -->
    <div class="bg-white border border-sage-border rounded-2xl p-5 shadow-sm">
      <div class="flex items-center justify-between mb-3">
        <h3 class="font-bold text-sm text-sage-ink">Kontrol Stok Cepat</h3>
        <a href="kelola_menu.php" class="text-[11px] font-semibold text-brand hover:underline">Kelola CRUD Menu →</a>
      </div>
      <div class="space-y-2 text-xs">
        <?php foreach ($menus as $m): ?>
          <form method="POST" class="flex items-center justify-between p-2.5 rounded-xl bg-sage-bg border border-sage-border">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="toggle_stock">
            <input type="hidden" name="id_menu" value="<?= (int)$m['id_menu'] ?>">
            <span class="<?= $m['is_available'] ? 'text-sage-ink font-medium' : 'text-red-700 line-through' ?>"><?= e($m['nama_menu']) ?></span>
            <button type="submit" class="px-3 py-1 rounded-lg text-[11px] font-bold <?= $m['is_available'] ? 'bg-brand hover:bg-brand-hover text-white' : 'bg-red-50 hover:bg-red-100 text-red-700 border border-red-200' ?>">
              <?= $m['is_available'] ? 'Tersedia' : 'Habis' ?>
            </button>
          </form>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- Kolom Kanan: Tiket Pesanan Valid -->
  <section class="lg:col-span-7 space-y-4">
    <div class="flex items-center justify-between">
      <h2 class="font-extrabold text-base sm:text-lg text-sage-ink">Tiket Pesanan Valid</h2>
      <span class="text-xs text-sage-muted"><?= count($cookingOrders) ?> tiket sedang dimasak</span>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
      <?php if (empty($cookingOrders)): ?>
        <div class="sm:col-span-2 bg-white border border-sage-border rounded-2xl p-10 text-center text-sm text-sage-muted shadow-sm">
          Tidak ada antrean masak aktif saat ini.
        </div>
      <?php else: foreach ($cookingOrders as $o): ?>
        <div class="bg-white border border-sage-border rounded-2xl p-5 flex flex-col justify-between gap-4 shadow-sm">
          <div>
            <div class="flex justify-between items-center gap-2 mb-2">
              <span class="font-mono font-extrabold text-2xl text-brand">#<?= e($o['nomor_antrean']) ?></span>
              <span class="px-2.5 py-1 rounded-full text-[11px] font-bold <?= $o['tipe_layanan'] === 'droppoint' ? 'bg-sky-100 text-sky-800' : 'bg-emerald-100 text-emerald-800' ?>">
                <?= $o['tipe_layanan'] === 'droppoint' ? 'Drop-Point' : 'Self-Pickup' ?>
              </span>
            </div>
            <p class="text-xs text-sage-muted mb-3"><?= e($o['nama_pembeli']) ?> · <?= e($o['metode_bayar']) ?> LUNAS (<?= date('H:i', strtotime($o['created_at'])) ?>)</p>
            <ul class="text-sm space-y-1.5">
              <?php foreach ($itemsByOrder[$o['id_order']] ?? [] as $it): ?>
                <li class="<?= $it['is_cooked'] ? 'line-through text-sage-muted/60' : 'text-sage-ink font-medium' ?>">
                  • <?= (int)$it['qty'] ?>x <?= e($it['nama_menu_snapshot']) ?>
                  <span class="text-amber-700 text-xs font-medium">(<?= e($it['catatan_kustom']) ?>)</span>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
          <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="complete_ticket">
            <input type="hidden" name="id_order" value="<?= (int)$o['id_order'] ?>">
            <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-xs sm:text-sm rounded-xl transition-colors">
              <?= $o['tipe_layanan'] === 'droppoint' ? 'Siap Kloter Antar' : 'Siap Diambil Counter' ?>
            </button>
          </form>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </section>
</main>

<script>
// Auto-refresh KDS setiap 15 detik (aman bila ada dialog konfirmasi yang dibatalkan)
let isSubmitting = false;
document.addEventListener('submit', (e) => {
  if (!e.defaultPrevented) {
    isSubmitting = true;
  }
});

setInterval(async () => {
  if (document.hidden || isSubmitting) return;
  try {
    const res = await fetch('dapur.php', { cache: 'no-store' });
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    const nm = doc.querySelector('#kds-main');
    const cm = document.querySelector('#kds-main');
    if (nm && cm && nm.innerHTML !== cm.innerHTML) cm.innerHTML = nm.innerHTML;
    const nb = doc.querySelector('#porsi-badge');
    const cb = document.querySelector('#porsi-badge');
    if (nb && cb) cb.textContent = nb.textContent;
  } catch (e) {}
}, 15000);
</script>
</body>
</html>