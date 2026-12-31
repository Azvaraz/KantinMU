KANTINMU — CATATAN PENGEMBANGAN PROYEK

Warung Payung Hijau (Kantin Teknik UMS)

INFORMASI PROYEK

Nama Sistem: KantinMU
Jenis Aplikasi: Web-Based Food Ordering & Queue Management System
Mata Kuliah: Transformasi Digital (Kelas A)
Program Studi: Sistem Informasi
Fakultas: Komunikasi dan Informatika
Universitas: Universitas Muhammadiyah Surakarta
Tahun Akademik: 2026/2027

TUJUAN PENGEMBANGAN

KantinMU merupakan aplikasi pemesanan makanan dan manajemen antrean berbasis web yang dikembangkan untuk membantu digitalisasi operasional Warung Payung Hijau

Sistem ini bertujuan untuk

- Mengurangi waktu tunggu mahasiswa
- Mempermudah proses pemesanan makanan
- Mengoptimalkan pengelolaan antrean
- Mempermudah verifikasi pembayaran
- Membantu penjual mengelola pesanan dan stok
- Meningkatkan efisiensi pelayanan kantin

FITUR PEMBELI

1. Katalog dan Pemesanan

- Katalog menu makanan, minuman, dan camilan
- Pencarian menu dan filter kategori
- Informasi harga dan ketersediaan stok
- Estimasi waktu tunggu dinamis
- Catatan khusus untuk setiap pesanan
- Keranjang belanja

2. Sistem Akun

- Pemesanan tanpa login atau Guest
- Registrasi akun pembeli
- Login dan logout
- Pengisian identitas checkout otomatis
- Riwayat pesanan akun pembeli

3. Metode Layanan

Self-Pickup Counter

- Pembeli mengambil pesanan langsung di kantin
- Mendukung pembayaran QRIS dan tunai
- Pengelolaan serah terima pesanan oleh kasir

Drop-Point Kampus

- Pengantaran pesanan secara kolektif
- Pengelompokan berdasarkan gedung dan jadwal kloter
- Pembayaran wajib menggunakan QRIS
- Pengelolaan distribusi oleh penjual

4. Pembayaran dan Pelacakan

- Konfirmasi pembayaran QRIS
- Pelacakan status pesanan otomatis setiap 15 detik
- Pelacakan manual untuk Guest
- Verifikasi menggunakan nomor antrean dan No. HP/NIM
- Pembuatan Invoice PNG langsung melalui browser

5. Promo

- Promo Jam Sepi otomatis
- Perhitungan diskon berdasarkan periode promo aktif
- Integrasi perhitungan promo pada katalog dan checkout

FITUR PENJUAL

1. Layar Dapur (Kitchen Display System)

- Menampilkan pesanan berstatus LUNAS
- Pengelompokan pesanan berdasarkan menu
- Smart Kitchen Batching berdasarkan menu dan catatan yang sama
- Pengelolaan status pesanan
- Kontrol stok secara cepat

2. Kasir

- Verifikasi pembayaran tunai dan QRIS
- Tombol ACC Lunas dan Tolak
- Pengelolaan pesanan Self-Pickup
- Pengelolaan distribusi Drop-Point
- Pengaturan keberangkatan kloter berdasarkan gedung dan jam

3. Manajemen Menu

- Tambah, edit, dan hapus menu
- Pengaturan harga dan stok
- Unggah foto menu JPG, PNG, dan WEBP
- Unggah gambar QRIS asli penjual
- Pengaturan Promo Jam Sepi
- Pengelolaan titik Drop-Point

4. Laporan Penjualan

- Ringkasan KPI penjualan
- Laporan omzet harian dan periode tertentu
- Grafik tren omzet menggunakan Chart.js
- Grafik komposisi metode pembayaran
- Daftar menu terlaris
- Riwayat transaksi

TEKNOLOGI YANG DIGUNAKAN

Backend

- PHP 8.0+
- PDO MySQL
- Prepared Statements
- PHP Session
- CSRF Protection

Database

- MySQL / MariaDB
- Format karakter utf8mb4

Frontend

- HTML5
- Tailwind CSS CDN
- JavaScript
- Google Fonts
- Material Symbols
- Chart.js
- HTML5 Canvas

STRUKTUR FILE UTAMA

- config.php — Koneksi database dan helper sistem
- db_env.example.php — Contoh konfigurasi database
- db_env.php — Konfigurasi kredensial database
- navbar.php — Navigasi berdasarkan peran pengguna
- index.php — Katalog dan pencarian menu
- checkout.php — Proses checkout dan pembuatan pesanan
- bayar_qris.php — Konfirmasi pembayaran QRIS
- status.php — Pelacakan antrean dan Invoice PNG
- riwayat.php — Riwayat pesanan pembeli
- login.php — Autentikasi pengguna
- register.php — Registrasi pembeli
- logout.php — Penghapusan sesi pengguna
- dapur.php — Layar dapur dan pengelolaan pesanan
- kasir.php — Verifikasi pembayaran dan distribusi kloter
- kelola_menu.php — Manajemen menu dan pengaturan
- laporan.php — Dashboard laporan penjualan
- database/kantinmu.sql — Skema database dan data awal

INSTALASI DAN DEPLOYMENT

Instalasi Lokal

- Menggunakan Laragon atau XAMPP
- Membuat database melalui phpMyAdmin atau HeidiSQL
- Mengimpor database/kantinmu.sql
- Menyalin db_env.example.php menjadi db_env.php
- Menyesuaikan konfigurasi database
- Menjalankan aplikasi melalui localhost

Deployment Hosting

- Mendukung hosting berbasis PHP dan MySQL
- Mengunggah file aplikasi ke direktori hosting
- Membuat database melalui panel hosting
- Mengimpor database SQL untuk instalasi awal
- Mengatur kredensial database hosting
- Mengunggah QRIS asli penjual melalui panel pengelolaan menu

KEAMANAN SISTEM

- PDO Prepared Statements untuk mengurangi risiko SQL Injection
- htmlspecialchars untuk escaping output HTML
- CSRF Token pada form POST
- hash_equals untuk verifikasi token
- Pengelolaan sesi pengguna
- Pemisahan kredensial database
- Validasi ekstensi dan ukuran file upload
- Pemeriksaan gambar menggunakan getimagesize()
- Proteksi direktori uploads

TIM PENGEMBANG

Proyek akhir mata kuliah Transformasi Digital Kelas A

1. Laizza Natta Fatdaja (L300240049)
   Project Manager & Business Analyst

2. Muhammad Prima Fajar Aryuando (L300240053)
   System Analyst & Database Designer

3. Rizky Surya Rumboko Mukti (L300240038)
   Lead Full-Stack Developer

4. Septiano Akbar Saputra (L300240020)
   UI/UX Designer & QA / Usability Tester

CATATAN PENGEMBANGAN

Dokumen ini digunakan sebagai catatan tambahan pengembangan KantinMU yang mencakup gambaran sistem, fitur, teknologi, struktur proyek, keamanan, instalasi, deployment, dan pembagian tanggung jawab tim

Dokumen dapat diperbarui seiring penambahan fitur, perbaikan bug, perubahan struktur database, dan pengembangan sistem berikutnya
