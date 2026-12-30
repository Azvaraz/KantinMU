<?php
require 'config.php';

// Jika sudah login, langsung arahkan sesuai peran
if (currentUser()) {
    header('Location: ' . (isPenjual() ? 'dapur.php' : 'index.php'));
    exit;
}

$error = '';
$notice = '';
if (($_GET['need'] ?? '') === 'penjual') {
    $notice = 'Silakan masuk menggunakan akun Penjual (Mbak Ayuk) untuk mengakses panel kelola warung.';
}

// =========================================================================
// HANDLER POST: AUTENTIKASI USERNAME & PASSWORD (BCRYPT + MIGRASI SHA256)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf(); // Cek token CSRF
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Masukkan username dan password terlebih dahulu.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        $valid = false;
        if ($user) {
            if (password_verify($password, $user['password'])) {
                $valid = true;
            } elseif (strlen($user['password']) === 64 && ctype_xdigit($user['password']) && hash_equals($user['password'], hash('sha256', $password))) {
                // Migrasi otomatis hash SHA-256 lama ke bcrypt PHP
                $valid = true;
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id_user = ?")->execute([$newHash, $user['id_user']]);
            }
        }

        if ($valid) {
            session_regenerate_id(true); // Cegah session fixation
            $_SESSION['user'] = [
                'id_user' => (int)$user['id_user'],
                'nama' => $user['nama'],
                'nim_nid' => $user['nim_nid'],
                'no_hp' => $user['no_hp'],
                'username' => $user['username'],
                'role' => $user['role']
            ];
            header('Location: ' . ($user['role'] === 'penjual' ? 'dapur.php' : 'index.php'));
            exit;
        } else {
            $error = 'Username atau password tidak cocok.';
        }
    }
}

renderHead('Masuk Akun');
?>
<body class="bg-sage-bg text-sage-ink min-h-screen flex flex-col">
<?php include 'navbar.php'; ?>

<main class="flex-1 flex items-center justify-center p-4">
  <div class="w-full max-w-sm bg-white rounded-2xl border border-sage-border p-6 shadow-sm space-y-5">
    <div class="text-center">
      <div class="w-12 h-12 rounded-2xl bg-brand text-white flex items-center justify-center mx-auto mb-3 shadow-sm">
        <span class="material-symbols-outlined text-[26px]">eco</span>
      </div>
      <h1 class="font-extrabold text-xl text-sage-ink">Masuk ke KantinMU</h1>
      <p class="text-xs text-sage-muted mt-1">Warung Payung Hijau · Pembeli &amp; Penjual</p>
    </div>

    <?php if ($notice): ?>
      <div class="p-3 rounded-xl bg-brand-light text-brand-ink text-xs font-medium border border-sage-border"><?= e($notice) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="p-3 rounded-xl bg-red-50 text-red-700 border border-red-200 text-xs font-semibold"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST" class="space-y-3.5">
      <?= csrfField() ?>
      <div>
        <label class="block text-xs font-semibold text-sage-ink mb-1">Username</label>
        <input name="username" type="text" required maxlength="40" autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>" placeholder="Masukkan username" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
      </div>
      <div>
        <label class="block text-xs font-semibold text-sage-ink mb-1">Password</label>
        <input name="password" type="password" required autocomplete="current-password" placeholder="Masukkan password" class="w-full rounded-xl border-sage-border text-sm focus:border-brand focus:ring-brand">
      </div>
      <button type="submit" class="w-full min-h-[44px] bg-brand hover:bg-brand-hover text-white font-bold text-sm rounded-xl transition-colors">Masuk</button>
    </form>

    <div class="pt-3 border-t border-sage-border text-center space-y-2 text-xs text-sage-muted">
      <p>Belum punya akun pembeli? <a href="register.php" class="text-brand font-bold hover:underline">Daftar di sini</a></p>
      <p>Mau pesan cepat tanpa akun? <a href="index.php" class="text-sage-ink font-semibold underline">Lanjut sebagai Guest</a></p>
    </div>
  </div>
</main>
</body>
</html>