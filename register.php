<?php
require 'config.php';

// Jika sudah login, langsung arahkan ke beranda
if (currentUser()) {
    header('Location: ' . (isPenjual() ? 'dapur.php' : 'index.php'));
    exit;
}

$error = '';

// =========================================================================
// HANDLER POST: PENDAFTARAN AKUN PEMBELI BARU
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $nama = trim($_POST['nama'] ?? '');
    $nim = trim($_POST['nim_nid'] ?? '');
    $hp = normalizePhone((string)($_POST['no_hp'] ?? '')); // Bersihkan spasi/tanda hubung
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($nama === '' || $nim === '' || $hp === '' || $username === '' || strlen($password) < 4) {
        $error = 'Lengkapi seluruh data diri dan gunakan password minimal 4 karakter.';
    } elseif (strLength($nama) > 100 || strLength($nim) > 30) {
        $error = 'Nama (maks. 100 karakter) atau NIM/NID (maks. 30 karakter) terlalu panjang.';
    } elseif (!preg_match('/^\d{8,15}$/', $hp)) {
        $error = 'Nomor HP/WA tidak valid. Gunakan 8–15 digit angka (contoh: 081234567890).';
    } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,40}$/', $username)) {
        $error = 'Username hanya boleh berisi huruf, angka, titik, atau garis bawah (3–40 karakter).';
    } else {
        $cek = $pdo->prepare("SELECT id_user FROM users WHERE username = ?");
        $cek->execute([$username]);
        if ($cek->fetch()) {
            $error = 'Username sudah digunakan. Coba username lain.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (nama, nim_nid, no_hp, username, password, role) VALUES (?, ?, ?, ?, ?, 'pengguna')");
            $stmt->execute([$nama, $nim, $hp, $username, $hash]);
            $newUserId = (int)$pdo->lastInsertId();

            session_regenerate_id(true); // Login otomatis setelah berhasil mendaftar
            $_SESSION['user'] = [
                'id_user' => $newUserId,
                'nama' => $nama,
                'nim_nid' => $nim,
                'no_hp' => $hp,
                'username' => $username,
                'role' => 'pengguna'
            ];
            header('Location: index.php');
            exit;
        }
    }
}

renderHead('Daftar Akun Pembeli');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen flex flex-col">
<?php include 'navbar.php'; ?>

<main class="flex-1 flex items-center justify-center p-4">
  <div class="w-full max-w-sm bg-white rounded-2xl border border-sage-border p-6 shadow-sm space-y-4">
    <div class="text-center">
      <h1 class="font-extrabold text-xl">Daftar Akun Pembeli</h1>
      <p class="text-xs text-sage-muted mt-1">Opsional — data checkout otomatis terisi &amp; riwayat pesanan tersimpan.</p>
    </div>

    <?php if ($error): ?>
      <div class="p-3 rounded-xl bg-red-50 text-red-700 border border-red-200 text-xs font-semibold"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST" class="space-y-3">
      <?= csrfField() ?>
      <div>
        <label class="block text-xs font-semibold mb-1">Nama Lengkap</label>
        <input name="nama" type="text" required maxlength="100" value="<?= e($_POST['nama'] ?? '') ?>" placeholder="Contoh: Ahmad Fauzi" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
      </div>
      <div class="grid grid-cols-2 gap-2.5">
        <div>
          <label class="block text-xs font-semibold mb-1">NIM / NID</label>
          <input name="nim_nid" type="text" required maxlength="30" value="<?= e($_POST['nim_nid'] ?? '') ?>" placeholder="D100240001" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
        </div>
        <div>
          <label class="block text-xs font-semibold mb-1">No. HP / WA</label>
          <input name="no_hp" type="tel" required maxlength="20" value="<?= e($_POST['no_hp'] ?? '') ?>" placeholder="0812xxxx" class="w-full rounded-xl border-sage-border text-sm font-mono focus:border-brand focus:ring-brand">
        </div>
      </div>
      <div>
        <label class="block text-xs font-semibold mb-1">Username</label>
        <input name="username" type="text" required maxlength="40" value="<?= e($_POST['username'] ?? '') ?>" placeholder="contoh: ahmadfauzi" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
      </div>
      <div>
        <label class="block text-xs font-semibold mb-1">Password (min. 4 karakter)</label>
        <input name="password" type="password" required minlength="4" placeholder="Buat password" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
      </div>
      <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl transition-colors">Buat Akun Sekarang</button>
    </form>

    <p class="text-center text-xs text-sage-muted pt-2 border-t border-sage-border">
      Sudah punya akun? <a href="login.php" class="text-brand font-bold hover:underline">Masuk</a>
    </p>
  </div>
</main>
</body>
</html>