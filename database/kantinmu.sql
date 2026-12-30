-- =========================================================================
-- DATABASE PRODUKSI KANTINMU (WARUNG PAYUNG HIJAU — KANTIN TEKNIK UMS)
-- Aman di-import ulang ke phpMyAdmin / HeidiSQL (Laragon & InfinityFree)
-- =========================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET FOREIGN_KEY_CHECKS = 0;
START TRANSACTION;
SET time_zone = "+07:00";

-- Hapus tabel lama (urutan dari anak ke induk agar aman terhadap Foreign Key)
DROP TABLE IF EXISTS `payments`;
DROP TABLE IF EXISTS `order_item`;
DROP TABLE IF EXISTS `orders`;
DROP TABLE IF EXISTS `menus`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `drop_point`;
DROP TABLE IF EXISTS `promos`;
DROP TABLE IF EXISTS `settings`;
DROP TABLE IF EXISTS `users`;

-- -------------------------------------------------------------------------
-- 1. Tabel Kategori Menu
-- -------------------------------------------------------------------------
CREATE TABLE `categories` (
  `id_category` int NOT NULL AUTO_INCREMENT,
  `nama_kategori` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `urutan_tampil` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id_category`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `categories` (`id_category`, `nama_kategori`, `slug`, `urutan_tampil`) VALUES
(1, 'Makanan Berat', 'makanan', 1),
(2, 'Minuman', 'minuman', 2),
(3, 'Camilan', 'camilan', 3);

-- -------------------------------------------------------------------------
-- 2. Tabel Titik Kumpul Drop-Point Kampus
-- -------------------------------------------------------------------------
CREATE TABLE `drop_point` (
  `id_droppoint` int NOT NULL AUTO_INCREMENT,
  `nama_titik_gedung` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `jadwal_kloter` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id_droppoint`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `drop_point` (`id_droppoint`, `nama_titik_gedung`, `jadwal_kloter`, `is_active`) VALUES
(1, 'Lobi Gedung J (Fakultas Teknik)', 'Kloter 10:00, 12:00, 14:30 WIB', 1),
(2, 'Depan Lab Komputer / Gedung F', 'Kloter 10:15, 12:15, 14:45 WIB', 1),
(3, 'Selasar Gedung Siti Walidah', 'Kloter 10:30, 12:30, 15:00 WIB', 1);

-- -------------------------------------------------------------------------
-- 3. Tabel Daftar Menu Warung (6 Menu Aktif Warung Payung Hijau)
-- -------------------------------------------------------------------------
CREATE TABLE `menus` (
  `id_menu` int NOT NULL AUTO_INCREMENT,
  `id_category` int NOT NULL,
  `nama_menu` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `deskripsi` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `harga` decimal(10,0) NOT NULL,
  `gambar` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estimasi_menit` int NOT NULL DEFAULT '5',
  `stok_label` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT 'Tersedia',
  `is_available` tinyint(1) NOT NULL DEFAULT '1',
  `is_deleted` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_menu`),
  KEY `fk_menus_category` (`id_category`),
  CONSTRAINT `fk_menus_category` FOREIGN KEY (`id_category`) REFERENCES `categories` (`id_category`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `menus` (`id_menu`, `id_category`, `nama_menu`, `deskripsi`, `harga`, `gambar`, `estimasi_menit`, `stok_label`, `is_available`, `is_deleted`) VALUES
(1, 1, 'Nasi Ayam Geprek', 'Ayam geprek renyah dengan nasi hangat dan sambal bawang segar.', 12000, NULL, 7, 'Tersedia', 1, 0),
(2, 2, 'Es Teh', 'Es teh manis segar khas kantin kampus.', 3000, NULL, 2, 'Tersedia', 1, 0),
(3, 3, 'Risol Mayo', 'Risol goreng renyah isi mayo, telur, dan sosis.', 3000, NULL, 3, 'Tersedia', 1, 0),
(4, 2, 'Air Es', 'Air mineral dingin dengan es batu segar.', 1000, NULL, 2, 'Tersedia', 1, 0),
(5, 3, 'Martabak Mini', 'Martabak mini hangat cocok untuk camilan sela kuliah.', 3000, NULL, 3, 'Tersedia', 1, 0),
(6, 1, 'Nasi Goreng Telur', 'Nasi goreng gurih dengan telur dan taburan bawang goreng.', 10000, NULL, 6, 'Tersedia', 1, 0);

-- -------------------------------------------------------------------------
-- 4. Tabel Promo Jam Sepi
-- -------------------------------------------------------------------------
CREATE TABLE `promos` (
  `id_promo` int NOT NULL AUTO_INCREMENT,
  `nama_promo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `jam_mulai` time NOT NULL,
  `jam_selesai` time NOT NULL,
  `potongan_persen` int NOT NULL DEFAULT '10',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id_promo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `promos` (`id_promo`, `nama_promo`, `jam_mulai`, `jam_selesai`, `potongan_persen`, `is_active`) VALUES
(1, 'Promo Jam Sepi KantinMU', '08:00:00', '10:30:00', 10, 1);

-- -------------------------------------------------------------------------
-- 5. Tabel Pengaturan Aplikasi & Path QRIS Penjual
-- -------------------------------------------------------------------------
CREATE TABLE `settings` (
  `setting_key` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('lokasi_warung', 'Kantin Teknik UMS'),
('nama_aplikasi', 'KantinMU'),
('nama_penjual', 'Mbak Ayuk'),
('nama_warung', 'Warung Payung Hijau'),
('qris_image', 'uploads/qris/qris_placeholder.svg');

-- -------------------------------------------------------------------------
-- 6. Tabel Akun Pengguna & Penjual
-- -------------------------------------------------------------------------
CREATE TABLE `users` (
  `id_user` int NOT NULL AUTO_INCREMENT,
  `nama` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nim_nid` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `no_hp` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `role` enum('pengguna','penjual') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pengguna',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_user`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `users` (`id_user`, `nama`, `nim_nid`, `no_hp`, `username`, `password`, `role`) VALUES
(1, 'Mbak Ayuk', 'OWNER-WPH', '081200000001', 'mbakayuk', '$2y$10$EdS2LblC/qnxtEMhNfmxgO4iDXVjQE8ojlJgTqSg9C5.as1YP4MKa', 'penjual');

-- -------------------------------------------------------------------------
-- 7. Tabel Pesanan Utama (Kosong / Siap Produksi)
-- -------------------------------------------------------------------------
CREATE TABLE `orders` (
  `id_order` int NOT NULL AUTO_INCREMENT,
  `id_user` int DEFAULT NULL,
  `nomor_antrean` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nama_pembeli` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nim_nid` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `no_hp` varchar(25) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipe_layanan` enum('pickup','droppoint') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pickup',
  `id_droppoint` int DEFAULT NULL,
  `jam_kloter` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `id_promo` int DEFAULT NULL,
  `subtotal` decimal(10,0) NOT NULL DEFAULT '0',
  `diskon` decimal(10,0) NOT NULL DEFAULT '0',
  `total_bayar` decimal(10,0) NOT NULL DEFAULT '0',
  `status_pesanan` enum('MENUNGGU_BAYAR','DIPROSES','SIAP','SELESAI','BATAL') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'MENUNGGU_BAYAR',
  `delivery_status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '-',
  `estimasi_selesai` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT '-',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_order`),
  UNIQUE KEY `uq_orders_antrean` (`nomor_antrean`),
  KEY `fk_orders_user` (`id_user`),
  KEY `fk_orders_dp` (`id_droppoint`),
  KEY `fk_orders_promo` (`id_promo`),
  CONSTRAINT `fk_orders_dp` FOREIGN KEY (`id_droppoint`) REFERENCES `drop_point` (`id_droppoint`) ON DELETE SET NULL,
  CONSTRAINT `fk_orders_promo` FOREIGN KEY (`id_promo`) REFERENCES `promos` (`id_promo`) ON DELETE SET NULL,
  CONSTRAINT `fk_orders_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------------------
-- 8. Tabel Rincian Item Pesanan
-- -------------------------------------------------------------------------
CREATE TABLE `order_item` (
  `id_item` int NOT NULL AUTO_INCREMENT,
  `id_order` int NOT NULL,
  `id_menu` int DEFAULT NULL,
  `nama_menu_snapshot` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `qty` int NOT NULL DEFAULT '1',
  `harga_satuan` decimal(10,0) NOT NULL DEFAULT '0',
  `catatan_kustom` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT 'Standar',
  `is_cooked` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id_item`),
  KEY `fk_item_order` (`id_order`),
  KEY `fk_item_menu` (`id_menu`),
  CONSTRAINT `fk_item_menu` FOREIGN KEY (`id_menu`) REFERENCES `menus` (`id_menu`) ON DELETE SET NULL,
  CONSTRAINT `fk_item_order` FOREIGN KEY (`id_order`) REFERENCES `orders` (`id_order`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------------------
-- 9. Tabel Pembayaran & Verifikasi Kasir
-- -------------------------------------------------------------------------
CREATE TABLE `payments` (
  `id_payment` int NOT NULL AUTO_INCREMENT,
  `id_order` int NOT NULL,
  `metode_bayar` enum('QRIS','TUNAI') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'QRIS',
  `status_bayar` enum('BELUM_BAYAR','MENUNGGU_ACC','LUNAS','DITOLAK') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'BELUM_BAYAR',
  `jumlah_bayar` decimal(10,0) NOT NULL DEFAULT '0',
  `keterangan_verifikasi` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `waktu_verifikasi` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id_payment`),
  UNIQUE KEY `uq_payments_order` (`id_order`),
  CONSTRAINT `fk_pay_order` FOREIGN KEY (`id_order`) REFERENCES `orders` (`id_order`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
COMMIT;