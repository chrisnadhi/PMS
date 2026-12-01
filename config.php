<?php
// ============================================================
//  PMS Lite (PHP) - pengaturan. Ubah seperlunya, lalu simpan.
// ============================================================

// Zona waktu (menentukan "hari ini", jam pembayaran, dll).
define('CFG_TIMEZONE', 'Asia/Jakarta');

// Kode rahasia untuk membuat akun admin PERTAMA lewat halaman /setup.php (minimal 8 karakter).
// Isi sendiri, mis. 'kopi-sore-2026'. Boleh dikosongkan lagi setelah akun admin dibuat.
define('CFG_SETUP_CODE', '');

// Izinkan /setup.php untuk MERESET kata sandi (lupa sandi). Ubah ke true hanya saat dibutuhkan, lalu kembalikan ke false.
define('CFG_ENABLE_RESET', false);

// Lokasi file database. Kosong = otomatis: folder "pms-data" di SEBELAH folder aplikasi (di luar folder web, paling aman);
// bila tidak bisa ditulis, dipakai folder "data" di dalam aplikasi (sudah diproteksi .htaccess).
define('CFG_DB_FILE', '');

// Isi true bila situs berada di belakang Cloudflare / proxy lain supaya alamat pengunjung terbaca benar.
// Biarkan false bila tidak yakin (bila salah, semua pengunjung dianggap satu alamat oleh pembatas permintaan).
define('CFG_TRUST_PROXY', false);

// Situs yang boleh menyematkan /kalender di iframe. '*' = semua; atau mis. 'https://namavilla.com'.
define('CFG_EMBED_FROM', '*');

// true = tampilkan pesan galat rinci (hanya saat memeriksa masalah).
define('CFG_DEBUG', false);

// Mode jurnal SQLite: 'WAL' (bawaan, lebih cepat) atau 'DELETE' bila hosting bermasalah dengan file *.db-wal / *.db-shm.
define('CFG_JOURNAL', 'WAL');
