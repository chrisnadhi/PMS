-- PMS Lite: skema database untuk 1 properti (SQLite)
-- Tanggal disimpan sebagai teks 'YYYY-MM-DD'.
-- check_out / end_date bersifat EKSKLUSIF: rentang [check_in, check_out).
-- Tamu check-out tgl 15 tidak bentrok dengan tamu check-in tgl 15.

PRAGMA foreign_keys = ON;

-- Tipe kamar/villa (kategori yang dijual + tarif)
CREATE TABLE IF NOT EXISTS room_types (
  id            INTEGER PRIMARY KEY,
  name          TEXT    NOT NULL UNIQUE,
  capacity      INTEGER NOT NULL DEFAULT 2 CHECK (capacity > 0),
  base_price    INTEGER NOT NULL CHECK (base_price >= 0),   -- per malam, Rupiah
  weekend_price INTEGER CHECK (weekend_price >= 0),         -- malam Sabtu saja; NULL = pakai base_price
  sort_order    INTEGER NOT NULL DEFAULT 0,
  active        INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1))   -- 0 = diarsipkan (disembunyikan, riwayat tetap)
);

-- Unit fisik (V-01, V-02, ...)
CREATE TABLE IF NOT EXISTS units (
  id           INTEGER PRIMARY KEY,
  room_type_id INTEGER NOT NULL REFERENCES room_types(id),
  code         TEXT    NOT NULL UNIQUE,
  active       INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  housekeeping TEXT    NOT NULL DEFAULT 'clean' CHECK (housekeeping IN ('clean','dirty','inspect'))
);
CREATE INDEX IF NOT EXISTS idx_units_type ON units(room_type_id);

-- Tarif khusus per tanggal (musim ramai, libur, promo). Menimpa base/weekend.
CREATE TABLE IF NOT EXISTS rate_overrides (
  room_type_id INTEGER NOT NULL REFERENCES room_types(id) ON DELETE CASCADE,
  date         TEXT    NOT NULL,
  price        INTEGER NOT NULL CHECK (price >= 0),
  PRIMARY KEY (room_type_id, date)
);

-- Pengaturan properti untuk kop & catatan invoice (diisi lewat tombol "Properti")
CREATE TABLE IF NOT EXISTS settings (
  key   TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT ''
);

-- Kuota & status jual per tipe per tanggal (diatur lewat Bulk edit).
-- rooms_to_sell NULL = jual semua unit aktif. closed = 1 -> tidak bisa dipesan.
-- Tidak ada baris = default (semua unit dijual, buka).
CREATE TABLE IF NOT EXISTS inventory_overrides (
  room_type_id  INTEGER NOT NULL REFERENCES room_types(id) ON DELETE CASCADE,
  date          TEXT    NOT NULL,
  rooms_to_sell INTEGER CHECK (rooms_to_sell >= 0),
  closed        INTEGER NOT NULL DEFAULT 0 CHECK (closed IN (0,1)),
  PRIMARY KEY (room_type_id, date)
);

CREATE TABLE IF NOT EXISTS guests (
  id         INTEGER PRIMARY KEY,
  name       TEXT NOT NULL,
  phone      TEXT,
  email      TEXT,
  notes      TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_guests_phone ON guests(phone);
CREATE INDEX IF NOT EXISTS idx_guests_name  ON guests(name);

-- Pesanan (booking): 1 tamu, 1 sumber, 1 invoice, 1 set pembayaran, 1 diskon. Berisi 1 atau lebih baris kamar (reservations).
CREATE TABLE IF NOT EXISTS bookings (
  id              INTEGER PRIMARY KEY,
  guest_id        INTEGER NOT NULL REFERENCES guests(id),
  source          TEXT    NOT NULL DEFAULT 'direct'
                  CHECK (source IN ('direct','whatsapp','booking','agoda','airbnb','walkin','traveloka','calo','other')),
  booked_on       TEXT    NOT NULL,                       -- tanggal pesanan diterima (YYYY-MM-DD), bisa diedit
  notes           TEXT,
  discount_type   TEXT    NOT NULL DEFAULT 'amount' CHECK (discount_type IN ('amount','percent')),
  discount_value  INTEGER NOT NULL DEFAULT 0 CHECK (discount_value >= 0),
  discount_amount INTEGER NOT NULL DEFAULT 0 CHECK (discount_amount >= 0),  -- hasil hitung (Rp) atas jumlah semua kamar aktif
  created_at      TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_bookings_guest ON bookings(guest_id);

-- Baris kamar: satu unit untuk satu rentang tanggal, milik satu pesanan.
-- Kolom guest_id/source/notes/booked_on/discount_*/total_price di sini adalah sisa struktur lama:
-- sumber kebenarannya ada di tabel bookings (aplikasi menyamakan guest_id & source). total_price = subtotal.
CREATE TABLE IF NOT EXISTS reservations (
  id          INTEGER PRIMARY KEY,
  guest_id    INTEGER NOT NULL REFERENCES guests(id),
  unit_id     INTEGER NOT NULL REFERENCES units(id),
  check_in    TEXT    NOT NULL,
  check_out   TEXT    NOT NULL,
  status      TEXT    NOT NULL DEFAULT 'confirmed'
              CHECK (status IN ('tentative','confirmed','checked_in','checked_out','cancelled')),
  adults      INTEGER NOT NULL DEFAULT 1 CHECK (adults > 0),
  children    INTEGER NOT NULL DEFAULT 0 CHECK (children >= 0),
  source      TEXT    NOT NULL DEFAULT 'direct'
              CHECK (source IN ('direct','whatsapp','booking','agoda','airbnb','walkin','traveloka','calo','other')),
  -- Harga: subtotal (akomodasi) - discount_amount = total_price.
  -- discount_type/value = input staf (Rp atau %); discount_amount = hasil hitung dalam Rupiah.
  subtotal        INTEGER NOT NULL DEFAULT 0 CHECK (subtotal >= 0),
  discount_type   TEXT    NOT NULL DEFAULT 'amount' CHECK (discount_type IN ('amount','percent')),
  discount_value  INTEGER NOT NULL DEFAULT 0 CHECK (discount_value >= 0),
  discount_amount INTEGER NOT NULL DEFAULT 0 CHECK (discount_amount >= 0),
  total_price INTEGER NOT NULL DEFAULT 0 CHECK (total_price >= 0),
  notes       TEXT,
  booked_on   TEXT,           -- (lama) kini dipakai bookings.booked_on
  booking_id  INTEGER REFERENCES bookings(id),
  created_at  TEXT NOT NULL DEFAULT (datetime('now')),
  CHECK (check_out > check_in),
  CHECK (discount_amount <= subtotal)
);
CREATE INDEX IF NOT EXISTS idx_res_unit_dates ON reservations(unit_id, check_in, check_out);
CREATE INDEX IF NOT EXISTS idx_res_guest      ON reservations(guest_id);
CREATE INDEX IF NOT EXISTS idx_res_checkin    ON reservations(check_in);
CREATE INDEX IF NOT EXISTS idx_res_booking    ON reservations(booking_id);

-- Kamar ditutup (perbaikan, pemakaian pribadi, dll.)
CREATE TABLE IF NOT EXISTS blocks (
  id         INTEGER PRIMARY KEY,
  unit_id    INTEGER NOT NULL REFERENCES units(id),
  start_date TEXT NOT NULL,
  end_date   TEXT NOT NULL,   -- eksklusif
  reason     TEXT,
  CHECK (end_date > start_date)
);
CREATE INDEX IF NOT EXISTS idx_blocks_unit_dates ON blocks(unit_id, start_date, end_date);

CREATE TABLE IF NOT EXISTS payments (
  id             INTEGER PRIMARY KEY,
  booking_id     INTEGER NOT NULL REFERENCES bookings(id) ON DELETE CASCADE,
  amount         INTEGER NOT NULL CHECK (amount <> 0),  -- negatif = refund
  method         TEXT NOT NULL DEFAULT 'transfer' CHECK (method IN ('cash','transfer','card','ota','other')),
  account        TEXT,          -- rekening penerima: UDI / ADE / OTA (OTA = dibayar lewat OTA; kosong = tidak dicatat)
  note           TEXT,
  paid_at        TEXT NOT NULL DEFAULT (datetime('now')),
  fee            INTEGER NOT NULL DEFAULT 0 CHECK (fee >= 0)  -- potongan OTA (komisi dll.); uang yang benar-benar diterima = amount - fee
);
CREATE INDEX IF NOT EXISTS idx_pay_booking ON payments(booking_id);

-- Biaya tambahan per pesanan (extra bed, paket trip, BBQ, dll.): isian bebas, tidak kena diskon.
CREATE TABLE IF NOT EXISTS booking_items (
  id          INTEGER PRIMARY KEY,
  booking_id  INTEGER NOT NULL REFERENCES bookings(id) ON DELETE CASCADE,
  description TEXT    NOT NULL,
  quantity    INTEGER NOT NULL DEFAULT 1 CHECK (quantity > 0),
  unit_price  INTEGER NOT NULL DEFAULT 0 CHECK (unit_price >= 0),
  created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_items_booking ON booking_items(booking_id);

-- ---------------------------------------------------------------
-- Pencegah double booking di level database.
-- Sekalipun ada bug di aplikasi, data bentrok tetap ditolak.
-- ---------------------------------------------------------------
CREATE TRIGGER IF NOT EXISTS trg_res_no_overlap_ins
BEFORE INSERT ON reservations
WHEN NEW.status <> 'cancelled'
BEGIN
  SELECT RAISE(ABORT, 'conflict: unit sudah dipesan pada tanggal tersebut')
  WHERE EXISTS (SELECT 1 FROM reservations r
                WHERE r.unit_id = NEW.unit_id AND r.status <> 'cancelled'
                  AND r.check_in < NEW.check_out AND r.check_out > NEW.check_in);
  SELECT RAISE(ABORT, 'conflict: unit sedang diblokir pada tanggal tersebut')
  WHERE EXISTS (SELECT 1 FROM blocks b
                WHERE b.unit_id = NEW.unit_id
                  AND b.start_date < NEW.check_out AND b.end_date > NEW.check_in);
END;

CREATE TRIGGER IF NOT EXISTS trg_res_no_overlap_upd
BEFORE UPDATE OF unit_id, check_in, check_out, status ON reservations
WHEN NEW.status <> 'cancelled'
BEGIN
  SELECT RAISE(ABORT, 'conflict: unit sudah dipesan pada tanggal tersebut')
  WHERE EXISTS (SELECT 1 FROM reservations r
                WHERE r.id <> NEW.id AND r.unit_id = NEW.unit_id AND r.status <> 'cancelled'
                  AND r.check_in < NEW.check_out AND r.check_out > NEW.check_in);
  SELECT RAISE(ABORT, 'conflict: unit sedang diblokir pada tanggal tersebut')
  WHERE EXISTS (SELECT 1 FROM blocks b
                WHERE b.unit_id = NEW.unit_id
                  AND b.start_date < NEW.check_out AND b.end_date > NEW.check_in);
END;

CREATE TRIGGER IF NOT EXISTS trg_block_no_overlap_ins
BEFORE INSERT ON blocks
BEGIN
  SELECT RAISE(ABORT, 'conflict: ada reservasi aktif pada tanggal tersebut')
  WHERE EXISTS (SELECT 1 FROM reservations r
                WHERE r.unit_id = NEW.unit_id AND r.status <> 'cancelled'
                  AND r.check_in < NEW.end_date AND r.check_out > NEW.start_date);
  SELECT RAISE(ABORT, 'conflict: tumpang tindih dengan blokir lain')
  WHERE EXISTS (SELECT 1 FROM blocks b
                WHERE b.unit_id = NEW.unit_id
                  AND b.start_date < NEW.end_date AND b.end_date > NEW.start_date);
END;

-- ---------------------------------------------------------------
-- Pengguna, peran, sesi masuk, dan riwayat aktivitas.
-- Peran: admin (semua), fo (front office: pesanan & pembayaran), viewer (hanya lihat, termasuk laporan).
-- Kata sandi disimpan sebagai hash PBKDF2; sesi hanya menyimpan hash token (token asli ada di cookie browser).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id            INTEGER PRIMARY KEY,
  username      TEXT    NOT NULL UNIQUE COLLATE NOCASE,
  display_name  TEXT    NOT NULL,
  role          TEXT    NOT NULL CHECK (role IN ('admin','fo','viewer')),
  password_hash TEXT    NOT NULL,
  active        INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS sessions (
  token_hash TEXT PRIMARY KEY,
  user_id    INTEGER REFERENCES users(id) ON DELETE CASCADE,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  expires_at TEXT NOT NULL,    -- UTC 'YYYY-MM-DD HH:MM:SS'
  user_agent TEXT
);
CREATE TABLE IF NOT EXISTS audit_log (
  id       INTEGER PRIMARY KEY,
  at       TEXT NOT NULL DEFAULT (datetime('now','localtime')),
  user_id  INTEGER,
  username TEXT,
  summary  TEXT NOT NULL
);

-- ---------------------------------------------------------------
-- Keuangan: pengeluaran, pemasukan lain, transfer antar dompet, pembagian laba.
-- Pendapatan kamar TIDAK diketik ulang: dibaca dari tabel payments (tanggal bayar).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fin_categories (
  id         INTEGER PRIMARY KEY,
  name       TEXT    NOT NULL UNIQUE COLLATE NOCASE,
  kind       TEXT    NOT NULL CHECK (kind IN ('expense','distribution')),  -- distribution = "bukan biaya" (pembagian laba)
  active     INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  sort_order INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS fin_entries (
  id              INTEGER PRIMARY KEY,
  entry_date      TEXT    NOT NULL,                       -- tanggal uang keluar/masuk
  kind            TEXT    NOT NULL CHECK (kind IN ('expense','income','transfer','distribution')),
  description     TEXT    NOT NULL,
  amount          INTEGER NOT NULL CHECK (amount > 0),
  category_id     INTEGER REFERENCES fin_categories(id),
  wallet          TEXT    NOT NULL CHECK (wallet IN ('UDI','ADE','OTA')),  -- dompet asal (transfer) / dompet yang dipakai
  to_wallet       TEXT    CHECK (to_wallet IN ('UDI','ADE','OTA')),
  period          TEXT,                                   -- pembagian: untuk bulan (YYYY-MM)
  created_by      INTEGER,
  created_by_name TEXT,
  created_at      TEXT    NOT NULL DEFAULT (datetime('now','localtime')),
  CHECK (kind <> 'transfer' OR (to_wallet IS NOT NULL AND to_wallet <> wallet))
);
CREATE INDEX IF NOT EXISTS idx_fin_date ON fin_entries(entry_date);
CREATE TABLE IF NOT EXISTS fin_wallets (
  wallet       TEXT PRIMARY KEY CHECK (wallet IN ('UDI','ADE','OTA')),
  opening      INTEGER NOT NULL DEFAULT 0,               -- saldo awal (boleh minus)
  opening_date TEXT                                      -- saldo awal berlaku untuk transaksi pada tanggal ini dan sesudahnya
);
