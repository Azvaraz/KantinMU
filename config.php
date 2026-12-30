<?php
// =========================================================================
// INISIALISASI SESI & ZONA WAKTU APLIKASI
// =========================================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Gunakan zona waktu WIB (Asia/Jakarta) agar jam promo dan kloter akurat
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// KONFIGURASI DATABASE OTOMATIS (MEMBACA DARI db_env.php / ENV VARIABLE)
// =========================================================================
$httpHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
$isLocal = (
    stripos($httpHost, 'localhost') !== false ||
    stripos($httpHost, '127.0.0.1') !== false ||
    stripos($httpHost, '.test') !== false ||
    stripos($httpHost, '.local') !== false
);

// Muat file kredensial terpisah (db_env.php tidak ikut ter-commit ke GitHub)
$dbEnvFile = __DIR__ . '/db_env.php';
$dbProfiles = is_file($dbEnvFile) ? require $dbEnvFile : [];
$envKey = $isLocal ? 'local' : 'production';
$dbCfg = is_array($dbProfiles[$envKey] ?? null) ? $dbProfiles[$envKey] : [];

// Prioritas baca kredensial: environment variable -> db_env.php -> default lokal
$db_host = getenv('KANTINMU_DB_HOST') ?: ($dbCfg['host'] ?? ($isLocal ? '127.0.0.1' : ''));
$db_port = getenv('KANTINMU_DB_PORT') ?: ($dbCfg['port'] ?? '3306');
$db_name = getenv('KANTINMU_DB_NAME') ?: ($dbCfg['name'] ?? ($isLocal ? 'kantinmu' : ''));
$db_user = getenv('KANTINMU_DB_USER') ?: ($dbCfg['user'] ?? ($isLocal ? 'root' : ''));
$db_pass = getenv('KANTINMU_DB_PASS') !== false
    ? getenv('KANTINMU_DB_PASS')
    : ($dbCfg['pass'] ?? '');

// Tampilkan pesan ramah jika db_env.php belum diunggah ke server hosting
if (!$isLocal && ($db_host === '' || $db_name === '' || $db_user === '')) {
    http_response_code(500);
    die(
        '<div style="font-family:sans-serif;max-width:520px;margin:40px auto;padding:24px;border:1px solid #d7e4dc;border-radius:16px;background:#f5f8f5;color:#1a2721">' .
        '<h2 style="margin-top:0;color:#1f6e4a">Konfigurasi Database Belum Siap</h2>' .
        '<p style="font-size:14px">File <code>db_env.php</code> belum ditemukan di server. Salin <code>db_env.example.php</code> menjadi <code>db_env.php</code> dan lengkapi kredensial database.</p>' .
        '</div>'
    );
}

// =========================================================================
// KONEKSI PDO KE DATABASE MYSQL
// =========================================================================
try {
    $pdo = new PDO(
        "mysql:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4",
        $db_user,
        $db_pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    // Samakan zona waktu koneksi MySQL dengan PHP (WIB / UTC+7)
    $pdo->exec("SET time_zone = '+07:00'");
} catch (PDOException $e) {
    http_response_code(500);
    $detail = $isLocal
        ? '<pre style="font-size:12px;background:#fff;padding:10px;border-radius:8px;overflow:auto">' . htmlspecialchars($e->getMessage()) . '</pre>'
        : '<p style="font-size:12px;color:#556B5E">Silakan coba beberapa saat lagi atau hubungi pengelola warung.</p>';
    die(
        '<div style="font-family:sans-serif;max-width:520px;margin:40px auto;padding:24px;border:1px solid #d7e4dc;border-radius:16px;background:#f5f8f5;color:#1a2721">' .
        '<h2 style="margin-top:0;color:#1f6e4a">Koneksi Database KantinMU Gagal</h2>' .
        '<p style="font-size:14px">Pastikan database dan kredensial koneksi sudah sesuai.</p>' .
        $detail .
        '</div>'
    );
}

// =========================================================================
// INISIALISASI KERANJANG, RIWAYAT ANTREAN GUEST & TOKEN CSRF
// =========================================================================
if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
if (!isset($_SESSION['guest_queues']) || !is_array($_SESSION['guest_queues'])) {
    $_SESSION['guest_queues'] = [];
}
if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// =========================================================================
// HELPER KEAMANAN CSRF (MELINDUNGI SEMUA FORM POST DARI REQUEST PALSU)
// =========================================================================
function csrfToken(): string {
    return (string)($_SESSION['csrf_token'] ?? '');
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function verifyCsrf(): bool {
    $posted = (string)($_POST['csrf_token'] ?? '');
    $sessionToken = csrfToken();
    return $posted !== '' && $sessionToken !== '' && hash_equals($sessionToken, $posted);
}

function requireValidCsrf(bool $isAjax = false): void {
    if (!verifyCsrf()) {
        http_response_code(403);
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Sesi keamanan kadaluarsa. Muat ulang halaman.']);
            exit;
        }
        die(
            '<div style="font-family:sans-serif;max-width:460px;margin:50px auto;padding:24px;border:1px solid #fecaca;border-radius:16px;background:#fef2f2;color:#991b1b;text-align:center">' .
            '<h3 style="margin-top:0">Permintaan Tidak Valid (CSRF)</h3>' .
            '<p style="font-size:13px">Sesi halaman sudah kadaluarsa. Silakan kembali dan muat ulang halaman.</p>' .
            '<a href="javascript:history.back()" style="display:inline-block;margin-top:8px;padding:8px 16px;border-radius:10px;background:#1F6F4A;color:#fff;text-decoration:none;font-size:13px;font-weight:bold">Kembali</a>' .
            '</div>'
        );
    }
}

// =========================================================================
// HELPER FORMAT TAMPILAN, VALIDASI & AUTENTIKASI PENGGUNA
// =========================================================================
function e($str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function formatRp($amount): string {
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function strLength(string $text): int {
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

// Ambil digit saja dari nomor HP agar pencocokan tetap akurat walau pakai spasi/strip
function normalizePhone(string $hp): string {
    return preg_replace('/\D+/', '', $hp);
}

// Normalisasi jam kloter: ubah "10.00" atau "9:30" menjadi "10:00" / "09:30"
function normalizeSlotTime(string $timeStr): string {
    $t = str_replace('.', ':', trim($timeStr));
    if (preg_match('/^(\d):(\d{2})$/', $t, $m)) {
        return '0' . $m[1] . ':' . $m[2];
    }
    return $t;
}

// Pecah string jadwal kloter (contoh: "Kloter 10:00, 12.00, 14:30 WIB") menjadi daftar jam standar
function parseDropPointSlots(string $raw): array {
    $cleaned = preg_replace('/\b(?:kloter|wib)\b/i', '', $raw);
    $parts = array_filter(array_map('trim', explode(',', (string)$cleaned)), function ($v) {
        return $v !== '';
    });
    $slots = [];
    foreach ($parts as $p) {
        $norm = normalizeSlotTime($p);
        if ($norm !== '' && !in_array($norm, $slots, true)) {
            $slots[] = $norm;
        }
    }
    return $slots;
}

function currentUser(): ?array {
    return $_SESSION['user'] ?? null;
}

function isPenjual(): bool {
    $u = currentUser();
    return $u !== null && ($u['role'] ?? '') === 'penjual';
}

function isPengguna(): bool {
    $u = currentUser();
    return $u !== null && ($u['role'] ?? '') === 'pengguna';
}

function requireLogin(): void {
    if (!currentUser()) {
        header('Location: login.php');
        exit;
    }
}

function requirePenjual(): void {
    if (!isPenjual()) {
        header('Location: login.php?need=penjual');
        exit;
    }
}

function requirePengguna(): void {
    if (!isPengguna()) {
        header('Location: login.php');
        exit;
    }
}

// =========================================================================
// PENGATURAN APLIKASI DARI TABEL SETTINGS
// =========================================================================
function getSettings(PDO $pdo, bool $forceRefresh = false): array {
    static $cache = null;
    if ($cache !== null && !$forceRefresh) return $cache;
    $cache = [
        'nama_aplikasi' => 'KantinMU',
        'nama_warung'   => 'Warung Payung Hijau',
        'lokasi_warung' => 'Kantin Teknik UMS',
        'nama_penjual'  => 'Mbak Ayuk',
        'qris_image'    => 'uploads/qris/qris_placeholder.svg',
    ];
    try {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll();
        foreach ($rows as $r) {
            $cache[$r['setting_key']] = $r['setting_value'];
        }
    } catch (Exception $ex) {
        // Fallback ke nilai default jika tabel settings belum tersedia
    }
    return $cache;
}

function saveSetting(PDO $pdo, string $key, string $val): void {
    $stmt = $pdo->prepare("
        INSERT INTO settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute([$key, $val]);
}

// =========================================================================
// HELPER GAMBAR MENU, QRIS PENJUAL & UPLOAD AMAN
// =========================================================================
function resolveMenuImage(?string $dbPath): ?string {
    if (!$dbPath) return null;
    $clean = ltrim(str_replace('\\', '/', $dbPath), '/');
    if (is_file(__DIR__ . '/' . $clean)) {
        return $clean;
    }
    $info = pathinfo($clean);
    if (!empty($info['dirname']) && !empty($info['filename'])) {
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $candidate = $info['dirname'] . '/' . $info['filename'] . '.' . $ext;
            if (is_file(__DIR__ . '/' . $candidate)) {
                return $candidate;
            }
        }
    }
    return null;
}

// Deteksi otomatis file QRIS asli (dari upload panel penjual ATAU file manual di uploads/qris/)
function resolveQrisImage(PDO $pdo): string {
    $settings = getSettings($pdo);
    $dbPath = ltrim(str_replace('\\', '/', (string)($settings['qris_image'] ?? '')), '/');
    if ($dbPath !== '' && $dbPath !== 'uploads/qris/qris_placeholder.svg' && is_file(__DIR__ . '/' . $dbPath)) {
        return $dbPath;
    }
    foreach (['qris_penjual.png', 'qris_penjual.jpg', 'qris_penjual.jpeg', 'qris_penjual.webp', 'qris.png', 'qris.jpg', 'qris.jpeg'] as $file) {
        $cand = 'uploads/qris/' . $file;
        if (is_file(__DIR__ . '/' . $cand)) {
            return $cand;
        }
    }
    return 'uploads/qris/qris_placeholder.svg';
}

// Validasi dan simpan file upload gambar (maks 3 MB, hanya JPG/PNG/WEBP valid)
function handleImageUpload(string $fieldName, string $targetDir, string $prefix): array {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null];
    }
    $file = $_FILES[$fieldName];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Gagal mengunggah gambar (kode error: ' . $file['error'] . ').'];
    }
    if ($file['size'] > 3 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Ukuran gambar maksimal 3 MB.'];
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowed, true)) {
        return ['ok' => false, 'error' => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.'];
    }
    $imgInfo = @getimagesize($file['tmp_name']);
    if ($imgInfo === false) {
        return ['ok' => false, 'error' => 'File yang diunggah bukan gambar valid.'];
    }
    $absDir = __DIR__ . '/' . trim($targetDir, '/');
    if (!is_dir($absDir)) {
        @mkdir($absDir, 0755, true);
    }
    $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    $destRel = trim($targetDir, '/') . '/' . $filename;
    $destAbs = __DIR__ . '/' . $destRel;
    if (!move_uploaded_file($file['tmp_name'], $destAbs)) {
        return ['ok' => false, 'error' => 'Tidak dapat menyimpan gambar ke folder tujuan.'];
    }
    return ['ok' => true, 'path' => $destRel];
}

// =========================================================================
// LOGIKA BISNIS: PROMO AKTIF, NOMOR ANTREAN, ESTIMASI & HAK AKSES ORDER
// =========================================================================
function getActivePromo(PDO $pdo): ?array {
    $now = date('H:i:s');
    $stmt = $pdo->query("SELECT * FROM promos WHERE is_active = 1 ORDER BY id_promo ASC LIMIT 1");
    $promo = $stmt->fetch();
    if (!$promo) return null;
    if ($now >= $promo['jam_mulai'] && $now < $promo['jam_selesai']) {
        return $promo;
    }
    return null;
}

// Hasilkan nomor antrean berikutnya berdasarkan angka terbesar yang sudah ada
function getNextQueueNumber(PDO $pdo): string {
    $maxNum = (int)$pdo->query("
        SELECT COALESCE(MAX(CAST(SUBSTRING(nomor_antrean, 3) AS UNSIGNED)), 0)
        FROM orders
        WHERE nomor_antrean REGEXP '^A-[0-9]+$'
    ")->fetchColumn();
    return 'A-' . ($maxNum + 1);
}

// Hitung estimasi waktu tunggu berdasarkan jumlah porsi LUNAS yang masih dimasak
function getCurrentWaitEstimate(PDO $pdo): array {
    $portions = (int)$pdo->query("
        SELECT COALESCE(SUM(oi.qty), 0)
        FROM order_item oi
        JOIN orders o ON oi.id_order = o.id_order
        JOIN payments p ON o.id_order = p.id_order
        WHERE p.status_bayar = 'LUNAS' AND o.status_pesanan = 'DIPROSES' AND oi.is_cooked = 0
    ")->fetchColumn();
    $minutes = max(4, min(35, $portions * 2 + 2));
    return ['portions' => $portions, 'minutes' => $minutes];
}

// Cek apakah sesi saat ini berhak melihat atau memproses pesanan tertentu
function canAccessOrder(array $ord, ?array $user): bool {
    if ($user && ($user['role'] ?? '') === 'penjual') {
        return true;
    }
    if ($user && ($user['role'] ?? '') === 'pengguna' && (int)$ord['id_user'] === (int)$user['id_user']) {
        return true;
    }
    if (in_array($ord['nomor_antrean'], $_SESSION['guest_queues'] ?? [], true)) {
        return true;
    }
    return false;
}

// =========================================================================
// TEMPLATE <HEAD> GLOBAL (FONT, MATERIAL ICONS & TEMA WARNA TAILWIND)
// =========================================================================
function renderHead(string $title, bool $darkMode = false): void {
    echo '<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>' . e($title) . ' — KantinMU (Warung Payung Hijau)</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@200..700,0..1&display=block" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com?plugins=forms"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            "sage-bg": "#F4F8F5",
            "sage-soft": "#EAF2EC",
            "sage-border": "#D4E3D8",
            "sage-ink": "#182820",
            "sage-muted": "#556B5E",
            "brand": "#1F6F4A",
            "brand-hover": "#175739",
            "brand-light": "#E1F3E9",
            "brand-ink": "#11422B",
            "kitchen-bg": "#101A15",
            "kitchen-card": "#17251E",
            "kitchen-border": "#263B30"
          },
          fontFamily: {
            "sans": ["Plus Jakarta Sans", "system-ui", "sans-serif"],
            "mono": ["JetBrains Mono", "monospace"]
          }
        }
      }
    }
  </script>
  <style>
    body { font-family: "Plus Jakarta Sans", system-ui, sans-serif; }
    .material-symbols-outlined { display:inline-block; width:1em; height:1em; line-height:1 !important; vertical-align:middle; }
    .no-scrollbar::-webkit-scrollbar { display:none; }
    .no-scrollbar { -ms-overflow-style:none; scrollbar-width:none; }
  </style>
</head>';
}