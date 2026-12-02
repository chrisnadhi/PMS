# PMS Lite — versi PHP (untuk hosting biasa)

Isi aplikasinya **sama persis** dengan versi Python (kalender, pesanan multi-kamar, invoice, pengguna & peran,
Hari ini, Laporan, Keuangan, kalender publik & API `/api/v1`). Yang berbeda hanya mesin di belakangnya:
PHP + SQLite, sehingga bisa dipasang di paket hosting murah (mis. Hostinger Premium) tanpa VPS.
Tampilan (file HTML) tidak diubah. Format database sama, jadi `pms.db` dari versi Python bisa dipindah ke sini dan sebaliknya.

**Syarat hosting:** PHP 8.1 atau lebih baru dengan ekstensi `pdo_sqlite` dan `mbstring` (hampir semua paket cPanel/hPanel punya),
dan kemampuan memakai `.htaccess` (Apache/LiteSpeed).

## Pemasangan (garis besar untuk hPanel Hostinger)

> Nama menu bisa sedikit berbeda antarversi panel. Aplikasi ini harus berada di **akar sebuah domain atau subdomain**
> (mis. `pms.namavilla.com`), bukan di subfolder, karena alamat API-nya mutlak (`/api/...`).

1. **Buat subdomain** (hPanel → Domains → Subdomains), mis. `pms.namavilla.com`. Catat folder akarnya (`public_html` milik subdomain itu).
2. **Atur PHP**: hPanel → Advanced → PHP Configuration → pilih **PHP 8.1+** (8.2/8.3 lebih baik). Pastikan ekstensi `pdo_sqlite` dan `mbstring` tercentang.
3. **Unggah**: File Manager → buka folder akar subdomain → Upload `pms-lite-php.zip` → klik kanan → Extract. Hasilnya `index.php`, `.htaccess`, `lib/`, `static/`, dst. langsung di folder akar itu
   (aktifkan "tampilkan file tersembunyi" untuk melihat `.htaccess`).
4. **Isi kode pemasangan**: buka `config.php`, ubah `CFG_SETUP_CODE` menjadi kata rahasia buatan Anda (minimal 8 karakter), simpan. Zona waktu bawaan `Asia/Jakarta`.
5. **HTTPS**: hPanel → Security → SSL → pasang SSL gratis untuk subdomain, lalu aktifkan "Force HTTPS".
6. **Buat admin pertama**: buka `https://pms.namavilla.com/setup.php`, isi kode pemasangan, nama, nama pengguna, kata sandi. Setelah itu halaman ini terkunci
   dan Anda masuk lewat `https://pms.namavilla.com`. Kosongkan lagi `CFG_SETUP_CODE` bila mau.
7. **Periksa keamanan** (wajib): buka alamat-alamat ini, semuanya harus **ditolak (403/404), bukan menampilkan isi file**:
   `/config.php`, `/lib/core.php`, `/schema.sql`, `/static/index.html`, `/data/` dan `/pms-data/pms.db`.
   Jika salah satunya terbuka, jangan pakai dulu (artinya `.htaccess` tidak dibaca hosting). Hubungi dukungan hosting.
8. **Cadangan harian**: hPanel → Advanced → Cron Jobs → tambah, tiap hari 02.00:
   `php /home/USER/domains/pms.namavilla.com/public_html/tools/backup.php`
   (ganti dengan jalur sebenarnya yang tampil di File Manager). Cadangan disimpan di folder `cadangan` di samping database, 14 terakhir.
   **Unduh juga cadangan itu secara berkala** ke komputer Anda; cadangan di server yang sama tidak menolong bila akun hosting hilang.

## Letak database

Otomatis di folder **`pms-data`** di sebelah folder aplikasi (di luar folder web bila aplikasi ada di akar subdomain), dan bila tidak bisa dibuat/ditulis,
di `data/` di dalam aplikasi (diproteksi `.htaccess`). Bisa diatur sendiri lewat `CFG_DB_FILE` di `config.php`.
Folder database mendapat `.htaccess` penolak akses otomatis.

## Memindahkan data dari versi Python

1. Hentikan aplikasi Python (Ctrl+C) agar semua data tertulis. Salin `pms.db` (dan `pms.db-wal` bila ada di sebelahnya, atau pakai file cadangan hasil `*.cadangan-*`).
2. Unggah ke folder `pms-data/` dengan nama **`pms.db`** (kosongkan dulu folder itu dari database baru yang mungkin sudah terbuat).
3. Buka aplikasi. Pengguna dan kata sandi lama tetap berlaku (format hash sama). Jika admin belum ada, pakai `/setup.php`.
- Database dari aplikasi **sebelum v12** harus dibuka sekali dengan versi Python terbaru agar diperbarui strukturnya.
- Kembali ke Python juga bisa: salin `pms.db` ke folder aplikasi Python.

## Lupa kata sandi

`config.php` → ubah `CFG_ENABLE_RESET` menjadi `true`, buka `/setup.php`, isi kode pemasangan + nama pengguna + sandi baru, lalu kembalikan ke `false`.

## Perbedaan dengan versi Python

- Akun pertama dibuat lewat `/setup.php` (butuh kode di `config.php`), bukan "dari komputer server".
- Tidak ada pemuatan ulang otomatis dan mode `--demo`; pembatas percobaan masuk dan pembatas API publik disimpan di database (bukan memori).
- Pengaturan lewat `config.php` (atau variabel lingkungan `PMS_...`): zona waktu, proxy tepercaya (`CFG_TRUST_PROXY`, aktifkan **hanya** bila situs di belakang Cloudflare/proxy),
  situs yang boleh menyematkan kalender (`CFG_EMBED_FROM`), mode jurnal SQLite (`CFG_JOURNAL`; ganti ke `DELETE` bila hosting bermasalah dengan file `-wal`/`-shm`).
- Jangan menjalankan versi Python dan PHP sekaligus pada file database yang sama.

## Kalender publik dan API

Sama dengan versi Python, tanpa kunci, hanya status Tersedia/Penuh dan harga:
`/kalender`, `/api/v1/calendar?from=&days=`, `/api/v1/availability?check_in=&check_out=&guests=`, `/api/v1/room-types`.
Batas 120 permintaan per menit per alamat. Bisa dimatikan di **Properti → Kalender publik**.

## Pasang di layar utama HP (aplikasi-web)

Di Android (Chrome): buka alamat aplikasi, ketuk menu ⋮ → **Pasang aplikasi** (atau **Tambahkan ke layar utama**). Ikonnya muncul di layar utama dan terbuka
tanpa bilah alamat browser (mode standalone). Syaratnya alamat memakai **HTTPS**. Di iPhone (Safari): tombol Bagikan → **Tambahkan ke Layar Utama**.
Aplikasi tidak menyimpan data apa pun di HP (tanpa cache offline); tanpa internet akan muncul pesan "Tidak ada koneksi".
Untuk mengganti ikon, ganti file di `static/pwa/` (`icon.svg`, `icon-192.png`, `icon-512.png`, `icon-maskable-512.png`, `apple-touch-icon.png`, `favicon.png`).

## Keuangan: rincian bulan

Kartu **Keuntungan** per bulan = pendapatan bersih (setelah komisi OTA) − pengeluaran operasional (komisi OTA tidak dihitung dua kali).
Kartu Pengeluaran hanya memuat yang Anda catat; **komisi OTA tampil terpisah** dengan persentasenya terhadap pembayaran OTA, lalu "Total termasuk komisi OTA".
Tabel ringkasan bulanan punya kolom **Keuntungan** (sama dengan pendapatan − total pengeluaran termasuk komisi).

## Tombol WhatsApp

Bila nomor HP tamu terisi, tombol **WhatsApp** (membuka chat `wa.me`) muncul di halaman Hari ini, daftar Tamu, dan pop up pesanan.
Nomor `08xx` otomatis menjadi `628xx`; nomor berawalan `+` atau `00` dipakai apa adanya.

## Diskon lama menginap

**Properti → Diskon lama menginap**: isi potongan per malam tambahan (mis. 100.000). Setiap malam tambahan memotong harga **semua malam**:
harga 1.200.000 → 1 malam 1.200.000, 2 malam 2.200.000, 3 malam 3.000.000. "Batas potongan per malam" (opsional) mencegah harga terlalu murah untuk menginap panjang; 0 = tanpa batas.
Berlaku untuk pesanan langsung, WhatsApp, walk-in, dan kalender/API publik; **tidak** untuk pesanan dari OTA. Dihitung per baris kamar.
Pesanan yang sudah tersimpan tidak berubah saat pengaturan diganti (harga baru hanya dipakai saat tanggal diubah atau pesanan baru dibuat). Diskon manual di pesanan tetap bisa ditambahkan.

## Catat cepat OTA

Untuk pesanan dengan sumber Booking.com/Agoda/Airbnb/Traveloka, di bagian Pembayaran muncul **Catat cepat OTA**: isi **Tamu membayar** dan **Saya terima**, lalu
diskon (harga kamar − yang dibayar tamu), jumlah pembayaran, rekening OTA, dan potongan OTA (dibayar − diterima) terisi otomatis dan bisa dilihat/diubah sebelum Simpan.
Panel ini hanya muncul untuk pesanan baru atau pesanan yang belum punya pembayaran.

## Notifikasi di perangkat lain (Web Push)

Menu ☰ → **Notifikasi** → **Aktifkan di perangkat ini** (izinkan notifikasi saat browser bertanya). Setelah itu perangkat tersebut diberi tahu, walau aplikasi tertutup, saat ada
**pesanan baru**, **perubahan pesanan** (reschedule, tambah/kurangi kamar, ganti kamar, pembatalan) atau **pengeluaran baru** yang dicatat dari perangkat lain. Perangkat yang baru saja mencatat tidak diberi tahu. Tiap perangkat bisa memilih topiknya,
tombol **Kirim tes** memastikan notifikasi sampai. Pengeluaran hanya dikirim ke pengguna yang boleh melihat keuangan (admin dan view only).
Tanpa layanan berbayar dan tanpa pustaka tambahan; kunci VAPID dibuat otomatis dan disimpan di database. Butuh HTTPS, ekstensi `openssl` dan `curl` (umumnya sudah aktif).
Android/Chrome: langsung bisa. iPhone/iPad: iOS 16.4+, aplikasi harus dipasang dulu lewat Bagikan → Tambahkan ke Layar Utama, lalu dibuka dari ikon itu.
Notifikasi berhenti otomatis bila pengguna keluar (logout), sandinya diganti, atau akunnya dinonaktifkan. Setelah memperbarui file, buka aplikasi sekali di tiap perangkat
(layanan pekerja `sw.js` diperbarui otomatis).

## Mengunduh cadangan dari aplikasi

**Properti → Cadangan database** (khusus admin): tombol **Unduh cadangan sekarang** membuat salinan terbaru dan mengunduhnya langsung ke perangkat Anda, dan daftar di bawahnya memuat
cadangan harian yang tersimpan di server (14 terakhir). Tidak perlu File Manager, jadi folder `pms-data` boleh tetap di luar folder web. Setiap unduhan tercatat di riwayat aktivitas.

## Booking online (tahap 1)

**Properti → Booking online**: aktifkan, isi DP (mis. 500.000), lama tahan (mis. 60 menit), batas refund (H-3), dan petunjuk pembayaran (rekening) yang dilihat tamu.
Di **/kalender** tamu memilih tanggal lalu menekan **Pesan sekarang**, mengisi nama dan WhatsApp, dan diarahkan ke halaman status `/pesan/<kode-rahasia>` (hitung mundur, nominal DP, rekening).

- Kamar **langsung ditahan** (pesanan berstatus *Tentatif*, sumber Langsung), sehingga tidak bisa dipesan orang lain. Dua pemesan serentak: hanya satu yang berhasil.
- Admin menerima **notifikasi** "Booking online: …" dan melihat lencana **Online · menunggu DP** di daftar Pesanan.
- Saat pembayaran DP tercatat penuh (Pembayaran di pesanan), pesanan **otomatis Terkonfirmasi** dan halaman tamu berubah sendiri. Konfirmasi manual juga diterima.
- DP tidak masuk dalam batas waktu: kamar **dilepas otomatis** (status Kedaluwarsa). Pesanan yang sudah ada pembayaran sebagian tidak dilepas otomatis; admin yang memutuskan.
- Membatalkan pesanan online yang sudah dibayar menampilkan petunjuk: DP **dapat dikembalikan** (batal sampai H-3) atau **hangus**. Pengembalian dicatat manual di Pembayaran dengan jumlah minus.
- Pembatas penyalahgunaan: kolom jebakan untuk bot, maks 4 permintaan/jam per perangkat, 2 permintaan tertunda per nomor HP, 12 permintaan tertunda sekaligus. Halaman status tidak menampilkan nomor HP/email tamu.
- **Menunggu DP** (halaman Hari ini): daftar pesanan online yang belum bayar, urut dari batas waktu terdekat, dengan sisa waktu. Tombol **Kirim instruksi DP** membuka WhatsApp tamu berisi pesan siap kirim (nominal DP, batas jam, rekening dari pengaturan, dan tautan status); **Catat DP** membuka pesanan dengan form pembayaran terisi; **+30 menit** memperpanjang masa tahan; **Lepas** membatalkan dan membuka kembali tanggalnya.
- **Catat refund DP**: pada pesanan online yang dibatalkan dan sudah ada pembayaran, tombol ini mengisi pembayaran minus sebesar DP (catatan "Refund DP"); pilih rekening asal refund lalu Catat pembayaran. Bila lewat batas H-3, aplikasi mengingatkan bahwa menurut kebijakan DP hangus dan meminta konfirmasi.
- **Syarat dan ketentuan**: isi **Kalimat persetujuan** (dan, bila perlu, **alamat halaman** https://... milik Anda) di Properti → Booking online. Form tamu menampilkan kotak centang wajib dengan tautan "Baca". Kosongkan keduanya bila tidak diperlukan. Persetujuan dicatat di catatan pesanan.
- Tahap 2 (pembayaran otomatis lewat payment gateway) belum ada: sekarang tamu transfer lalu kirim bukti, dan Anda mencatat DP.

## Pencairan uang OTA (1 klik)

Pembayaran ke rekening **OTA** tercatat di dompet OTA (setelah potongan). Pada pesanan OTA yang uangnya sudah masuk rekening, daftar **Pesanan** menampilkan lencana **OTA belum cair**
(ketuk, konfirmasi, selesai), dan di dalam pesanan ada kotak **Uang OTA belum dicairkan**: pilih UDI/ADE lalu **Sudah cair ke rekening**. Aplikasi mencatat transfer OTA → rekening sebesar sisa
yang belum dicairkan untuk pesanan itu (tanpa menyentuh menu Keuangan). **Sudah dicatat manual** menandai pesanan yang transfernya sudah Anda catat sendiri di Keuangan, tanpa membuat transfer baru.
**Batalkan pencairan** (atau menghapus transfernya di Keuangan) mengembalikan pesanan ke "belum cair". Khusus admin (izin keuangan).

## Invoice

Tampilan invoice mengikuti format Awana: logo atau nama properti, judul **I N V O I C E**, Bill to, kotak nomor/tanggal/status/Amount Due, tabel Description-Unit Price-Qty-Price (satu baris per kamar dengan check-in/out, lalu item tambahan),
kotak metode dan rekening pembayaran, Gross Total / Discount / Total / Amount Paid / Amount Due, catatan, tanda tangan, dan kaki berisi alamat, WA, dan website. Muat satu halaman A4; judul berkas PDF otomatis
`Invoice-<Properti>-<Tamu>-<check-in>_<check-out>`. Atur di **Properti → Invoice**: alamat gambar logo (https://...), rekening pembayaran (satu baris per rekening), website; alamat, telepon, dan catatan diambil dari isian Properti.
**Rekening per pengguna:** di menu **Pengguna**, tiap pengguna punya kolom *Rekening di invoice*. Invoice memakai rekening milik pengguna yang membuka/mencetaknya (mis. dicetak ADE → rekening ADE, dicetak UDI → rekening UDI). Bila kosong, dipakai rekening umum di Properti → Invoice, lalu petunjuk pembayaran booking online.

## Pembaruan versi

Unggah file baru menimpa yang lama, **kecuali** `config.php`, `data/` dan `pms-data/` (jangan ditimpa). Cadangkan database dulu.

## Status pengujian

Diuji lokal dengan PHP 8.3: 131 langkah API dijalankan identik pada versi Python dan PHP (data & kode status sama, kecuali hal yang memang disengaja di atas),
pemeriksaan header/CSRF/pembatas, serta tes tampilan di browser (kalender, pesanan, Keuangan, Laporan, kalender publik, mobile).
**Belum diuji di server Hostinger sungguhan**: lakukan uji coba (buat pesanan, pembayaran, cetak invoice, cadangan) sebelum dipakai harian.
