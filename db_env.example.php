<?php
// Blokir akses langsung lewat URL browser
if (basename($_SERVER['PHP_SELF'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit;
}

// =========================================================================
// CONTOH KONFIGURASI DATABASE (AMAN UNTUK GITHUB)
// Salin file ini menjadi "db_env.php", lalu isi kredensial database Anda.
// =========================================================================
return [
    // Pengaturan lokal (Laragon / XAMPP)
    'local' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'kantinmu',
        'user' => 'root',
        'pass' => '',
    ],

    // Pengaturan hosting produksi (InfinityFree / cPanel)
    'production' => [
        'host' => 'sqlXXX.infinityfree.com',
        'port' => '3306',
        'name' => 'if0_XXXXXXXX_kantinmu',
        'user' => 'if0_XXXXXXXX',
        'pass' => 'ISI_PASSWORD_DATABASE_DISINI',
    ],
];