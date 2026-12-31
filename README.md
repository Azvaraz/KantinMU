# KantinMU — Warung Payung Hijau Mbak Ayuk (Kantin Teknik UMS)

Aplikasi pemesanan makanan dan manajemen antrean berbasis web untuk **Warung Payung Hijau (Kantin Teknik UMS)**. Dirancang untuk memangkas waktu tunggu mahasiswa di sela jam kuliah melalui layanan **Self-Pickup Counter**, **Drop-Point Kloter Kampus**, verifikasi pembayaran 1-klik, dan **Layar Dapur (KDS)** dengan *Smart Kitchen Batching*.

## Fitur Utama

### Pembeli (Guest & Akun Terdaftar)
* **Katalog & Pencarian Menu:** Filter kategori (Makanan Berat, Minuman, Camilan), status stok real-time, estimasi waktu tunggu dinamis, dan catatan kustom per porsi.
* **Pesan Cepat Tanpa Login (Guest) atau Login Akun:** Pembeli login mendapat isi otomatis identitas checkout dan halaman riwayat pesanan.
* **Dua Mode Layanan:**
  * **Self-Pickup (Counter):** Ambil langsung di warung, mendukung pembayaran **QRIS** atau **Tunai**.
  * **Drop-Point Kampus:** Pengantaran kolektif ke titik gedung sesuai jam kloter (wajib **QRIS** untuk mencegah pesanan fiktif).
* **Promo Jam Sepi Otomatis:** Potongan diskon dihitung otomatis di halaman katalog dan checkout pada jam promo aktif (WIB).
* **Pelacakan Antrean & Invoice PNG:** Pembaruan status otomatis tiap 15 detik, form lacak manual untuk Guest (berbasis nomor antrean + verifikasi No. HP/NIM), serta unduh bukti bayar **Invoice PNG** langsung dari browser.

### Penjual (Panel Mbak Ayuk)
* **Layar Dapur (KDS) & Smart Kitchen Batching:** Hanya menampilkan pesanan berstatus **LUNAS**, mengelompokkan porsi dengan menu + catatan sama agar efisien dimasak sekaligus, serta tombol kontrol stok cepat.
* **Kasir & Distribusi Kloter:** Verifikasi pembayaran Tunai/QRIS 1-klik (`ACC Lunas` / `Tolak`), pengelolaan keberangkatan kloter Drop-Point per gedung & jam, serta serah terima Self-Pickup.
* **Kelola Menu, QRIS & Pengaturan:** CRUD menu lengkap dengan unggah foto (JPG/PNG/WEBP), unggah gambar QRIS asli penjual, pengaturan Promo Jam Sepi, dan kelola titik Drop-Point.
* **Laporan Penjualan:** Ringkasan KPI harian/periode, grafik tren omzet harian & komposisi metode bayar (Chart.js), daftar menu terlaris, dan tabel riwayat transaksi.

## Teknologi

* **Backend:** PHP 8.0+ (PDO MySQL, Prepared Statements, Session + Proteksi CSRF)
* **Database:** MySQL / MariaDB (`utf8mb4`)
* **Frontend:** Tailwind CSS (CDN), Google Fonts (`Plus Jakarta Sans` & `JetBrains Mono`), Material Symbols, Chart.js, HTML5 Canvas (Invoice PNG)

## Struktur Proyek

```text
kantinmu/
├── config.php              # Koneksi PDO, CSRF, helper bisnis, upload gambar & template head
├── db_env.example.php      # Contoh konfigurasi database (salin menjadi db_env.php)
├── navbar.php              # Navigasi adaptif berdasarkan peran (Penjual / Pembeli / Guest)
├── index.php               # Katalog menu, filter kategori, modal catatan & drawer keranjang
├── checkout.php            # Validasi stok/harga, pilihan layanan, jadwal kloter & pembuatan order
├── bayar_qris.php          # Tampilan QRIS asli penjual & konfirmasi transfer pembeli
├── status.php              # Lacak antrean real-time, form lacak Guest & generator Invoice PNG
├── riwayat.php             # Daftar riwayat pesanan akun pembeli
├── login.php               # Masuk akun pembeli & penjual
├── register.php            # Pendaftaran akun pembeli baru
├── logout.php              # Pembersihan sesi & cookie login
├── dapur.php               # Layar Dapur (KDS), Smart Kitchen Batching & toggle stok cepat
├── kasir.php               # Verifikasi pembayaran 1-klik, kloter Drop-Point & pickup counter
├── kelola_menu.php         # CRUD menu, upload QRIS, pengaturan promo & titik Drop-Point
├── laporan.php             # Dashboard omzet, grafik Chart.js & riwayat transaksi
├── database/
│   └── kantinmu.sql        # Skema tabel & data awal produksi
└── uploads/
    ├── menu/               # Folder foto makanan hasil unggahan
    └── qris/               # Folder gambar QRIS penjual (default: qris_placeholder.svg)

```

## Cara Instalasi

### 1. Menjalankan di Lokal (Laragon / XAMPP)
1. Clone atau ekstrak folder `kantinmu/` ke direktori web server (`C:\laragon\www\kantinmu` atau `htdocs/kantinmu`).
2. Buat database baru bernama `kantinmu` melalui phpMyAdmin / HeidiSQL, lalu import file `database/kantinmu.sql`.
3. Salin file `db_env.example.php` menjadi `db_env.php`, lalu sesuaikan bagian `'local'` bila perlu (default Laragon: host `127.0.0.1`, user `root`, password kosong).
4. Buka di browser: `http://localhost/kantinmu/`.

### 2. Deploy ke Hosting (InfinityFree / cPanel)
1. Unggah seluruh file ke folder `htdocs/` (pastikan file `db_env.php` berisi kredensial hosting asli diunggah manual dan **tidak** dipush ke repositori publik).
2. Buat database MySQL di panel hosting, lalu import `database/kantinmu.sql` melalui phpMyAdmin (hanya untuk instalasi awal; jangan di-import ulang setelah ada data transaksi).
3. Login ke akun penjual melalui `login.php`, buka menu **Menu & QRIS**, lalu unggah gambar QRIS asli warung.

## Keamanan

* **Pemisahan Kredensial:** File `db_env.php` diabaikan oleh `.gitignore` agar kredensial database tidak pernah terekspos di GitHub.
* **Proteksi SQL Injection & XSS:** Seluruh query memakai PDO Prepared Statements dan output HTML di-escape menggunakan `htmlspecialchars`.
* **Proteksi CSRF:** Seluruh form `POST` dilindungi token CSRF acak per sesi (`hash_equals`).
* **Keamanan Upload & Direktori:** Validasi ekstensi, ukuran maksimal 3 MB, verifikasi `getimagesize()`, serta proteksi `403 Forbidden` pada subfolder `uploads/`.

## Tim Pengembang

Proyek akhir mata kuliah **Transformasi Digital (Kelas A)** — Program Studi Sistem Informasi, Fakultas Komunikasi dan Informatika, Universitas Muhammadiyah Surakarta (2026/2027):

* **Laizza Natta Fatdaja** (L300240049) — *Project Manager & Business Analyst*
* **Muhammad Prima Fajar Aryuando** (L300240053) — *System Analyst & Database Designer*
* **Rizky Surya Rumboko Mukti** (L300240038) — *Lead Full-Stack Developer*
* **Septiano Akbar Saputra** (L300240020) — *UI/UX Designer & QA / Usability Tester*

## Lisensi & Catatan Akademik

Dikembangkan untuk studi kasus digitalisasi operasional **Warung Payung Hijau (Kantin Teknik UMS)**. Kode sumber bersifat terbuka untuk keperluan pembelajaran dan pengembangan sistem informasi UMKM.
