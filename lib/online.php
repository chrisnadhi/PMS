<?php
// PMS Lite (PHP) - booking online tahap 1: tamu mengisi form di /kalender, kamar DITAHAN sementara (hold),
// pesanan menjadi terkonfirmasi setelah DP tercatat (manual oleh admin; tahap 2 nanti otomatis lewat payment gateway).
// Tidak mengubah tabel lama: data tambahan ada di tabel online_bookings; pesanannya sendiri pesanan biasa berstatus "tentative".

function online_tables(Db $c): void {
    static $done = false;
    if ($done) return;
    $c->exec("CREATE TABLE IF NOT EXISTS online_bookings (
        booking_id      INTEGER PRIMARY KEY REFERENCES bookings(id) ON DELETE CASCADE,
        token           TEXT NOT NULL UNIQUE,
        dp_amount       INTEGER NOT NULL,
        hold_expires_at TEXT NOT NULL,                       -- UTC 'YYYY-MM-DD HH:MM:SS'
        state           TEXT NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','paid','expired','cancelled')),
        guests          INTEGER NOT NULL DEFAULT 1,
        ip_hash         TEXT,
        created_at      TEXT NOT NULL DEFAULT (datetime('now')))");
    $c->exec('CREATE INDEX IF NOT EXISTS idx_online_state ON online_bookings(state, hold_expires_at)');
    $done = true;
}
function online_ready(Db $c): bool {
    static $r = false;
    if (!$r) $r = (bool)$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='online_bookings'");
    return $r;
}

function ob_settings(Db $c): array {
    $o = [];
    foreach ($c->all("SELECT key, value FROM settings WHERE key LIKE 'ob\\_%' ESCAPE '\\'") as $r) $o[$r['key']] = $r['value'];
    $n = fn($k, $d, $lo, $hi) => (isset($o[$k]) && preg_match('/^\d{1,9}$/', $o[$k]) && (int)$o[$k] >= $lo && (int)$o[$k] <= $hi) ? (int)$o[$k] : $d;
    return ['enabled' => ($o['ob_enabled'] ?? '0') === '1', 'dp' => $n('ob_dp', 500000, 1000, 100000000), 'hold_min' => $n('ob_hold_min', 60, 5, 1440),
            'refund_days' => $n('ob_refund_days', 3, 0, 365), 'pay_info' => (string)($o['ob_pay_info'] ?? ''),
            'terms_text' => trim((string)($o['ob_terms_text'] ?? '')), 'terms_url' => preg_match('~^https?://~i', (string)($o['ob_terms_url'] ?? '')) ? (string)$o['ob_terms_url'] : ''];
}

// Lepas kamar yang masa tahannya habis. Dipanggil di awal setiap permintaan; murah (hanya membaca) bila tidak ada yang jatuh tempo.
// Pesanan yang SUDAH ada pembayarannya (mis. DP sebagian) tidak dilepas otomatis: admin yang memutuskan.
function online_expire_due(): void {
    $c = connect();
    if (!online_ready($c)) return;
    $due = "SELECT booking_id FROM online_bookings o WHERE state='pending' AND hold_expires_at <= ?
            AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id=o.booking_id AND p.amount>0)";
    if (!$c->val("SELECT 1 FROM ($due) LIMIT 1", [now_utc()])) return;
    run_write(function (Db $c) use ($due) {
        foreach ($c->all($due, [now_utc()]) as $r) {
            $c->run("UPDATE reservations SET status='cancelled' WHERE booking_id=? AND status='tentative'", [$r['booking_id']]);
            $c->run("UPDATE online_bookings SET state='expired' WHERE booking_id=?", [$r['booking_id']]);
        }
    });
}

// Menyelaraskan status online dengan keadaan pesanan (dipanggil setelah pembayaran dicatat atau pesanan diubah admin).
function online_sync(Db $c, $bid): void {
    if (!online_ready($c)) return;
    $o = $c->one('SELECT state, dp_amount FROM online_bookings WHERE booking_id=?', [$bid]);
    if (!$o) return;
    $live = array_column($c->all("SELECT status FROM reservations WHERE booking_id=? AND status<>'cancelled'", [$bid]), 'status');
    if (!$live) {
        if ($o['state'] === 'pending' || $o['state'] === 'paid') $c->run("UPDATE online_bookings SET state='cancelled' WHERE booking_id=?", [$bid]);
        return;
    }
    if ($o['state'] === 'pending') {
        $paid = (int)$c->val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id=?', [$bid]);
        if (array_diff($live, ['tentative'])) {
            $c->run("UPDATE online_bookings SET state='paid' WHERE booking_id=?", [$bid]);          // admin mengonfirmasi manual
        } elseif ($paid >= $o['dp_amount']) {
            $c->run("UPDATE reservations SET status='confirmed' WHERE booking_id=? AND status='tentative'", [$bid]);   // DP lengkap: otomatis terkonfirmasi
            $c->run("UPDATE online_bookings SET state='paid' WHERE booking_id=?", [$bid]);
        }
    } elseif (in_array($o['state'], ['expired', 'cancelled'], true) && array_diff($live, ['tentative'])) {
        $c->run("UPDATE online_bookings SET state='paid' WHERE booking_id=?", [$bid]);               // admin menghidupkan kembali pesanan
    }
}

function online_info(Db $c, $bid): ?array {
    if (!online_ready($c)) return null;
    $o = $c->one('SELECT state, dp_amount, hold_expires_at, guests FROM online_bookings WHERE booking_id=?', [$bid]);
    return $o ? ['state' => $o['state'], 'dp_amount' => (int)$o['dp_amount'], 'hold_expires_at' => $o['hold_expires_at'], 'guests' => (int)$o['guests']] : null;
}

function _ob_phone($v): string {
    $d = preg_replace('/[^\d+]/', '', (string)$v);
    if (preg_match('/^\+?62(\d+)$/', $d, $m)) $d = '0' . $m[1];
    elseif ($d !== '' && $d[0] === '8') $d = '0' . $d;
    $digits = preg_replace('/\D/', '', $d);
    if (strlen($digits) < 9 || strlen($digits) > 15) throw new ApiError(400, 'Nomor HP/WhatsApp tidak valid.');
    return $d;
}

function online_create(array $b, string $ip): array {
    $c = connect();
    $cfg = ob_settings($c);
    if (!$cfg['enabled']) throw new ApiError(403, 'Pemesanan online belum dibuka. Silakan hubungi kami lewat WhatsApp.');
    if (trim((string)($b['website'] ?? '')) !== '') return ['ok' => true, 'token' => bin2hex(random_bytes(16)), 'honeypot' => true];   // isian jebakan untuk bot: pura-pura berhasil
    $terms_on = $cfg['terms_text'] !== '' || $cfg['terms_url'] !== '';
    if ($terms_on && ($b['terms'] ?? false) !== true) throw new ApiError(400, 'Centang persetujuan syarat dan ketentuan terlebih dulu.');
    $name = trim(preg_replace('/\s+/u', ' ', (string)($b['name'] ?? '')));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) throw new ApiError(400, 'Nama wajib diisi (2-80 huruf).');
    $phone = _ob_phone($b['phone'] ?? '');
    $email = trim((string)($b['email'] ?? ''));
    if ($email !== '' && (strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new ApiError(400, 'Alamat email tidak valid.');
    $note = trim((string)($b['note'] ?? ''));
    if (mb_strlen($note) > 300) throw new ApiError(400, 'Catatan maksimal 300 huruf.');
    $ci = (string)($b['check_in'] ?? ''); $co = (string)($b['check_out'] ?? '');
    parse_date($ci); parse_date($co);
    $nights = d_diff(parse_date($co), parse_date($ci));
    if ($ci < today()) throw new ApiError(400, 'Tanggal check-in sudah lewat.');
    if ($nights < 1 || $nights > 30) throw new ApiError(400, 'Lama menginap 1 sampai 30 malam. Untuk lebih lama, hubungi kami lewat WhatsApp.');
    $hz = public_horizon(connect());
    if ($co > $hz) throw new ApiError(400, 'Pemesanan baru dibuka sampai ' . $hz . '. Untuk tanggal lebih jauh, hubungi kami lewat WhatsApp.');
    $guests = (int)($b['guests'] ?? 1);
    if ($guests < 1 || $guests > 100) throw new ApiError(400, 'Jumlah tamu tidak valid.');
    $type_id = (int)($b['room_type_id'] ?? 0);
    $iph = hash('sha256', 'ob|' . $ip);

    $res = run_write(function (Db $c) use ($cfg, $terms_on, $name, $phone, $email, $note, $ci, $co, $nights, $guests, $type_id, $iph) {
        online_tables($c);
        $t = $c->one('SELECT id, name, capacity FROM room_types WHERE id=? AND active=1', [$type_id]);
        if (!$t) throw new ApiError(404, 'Tipe kamar tidak ditemukan.');
        if ($guests > $t['capacity']) throw new ApiError(400, "Kamar ini maksimal {$t['capacity']} tamu.");
        // pembatas penyalahgunaan: permintaan belum dibayar yang menahan kamar harus dibatasi
        if ((int)$c->val("SELECT COUNT(*) FROM online_bookings WHERE ip_hash=? AND created_at > datetime('now','-1 hour')", [$iph]) >= 4)
            throw new ApiError(429, 'Terlalu banyak permintaan dari perangkat ini. Coba lagi nanti atau hubungi kami lewat WhatsApp.', 'rate');
        if ((int)$c->val("SELECT COUNT(*) FROM online_bookings o JOIN bookings b ON b.id=o.booking_id JOIN guests g ON g.id=b.guest_id WHERE o.state='pending' AND g.phone=?", [$phone]) >= 2)
            throw new ApiError(429, 'Anda masih punya 2 permintaan yang menunggu pembayaran DP. Selesaikan atau tunggu masa tahannya habis.', 'rate');
        if ((int)$c->val("SELECT COUNT(*) FROM online_bookings WHERE state='pending'") >= 12)
            throw new ApiError(429, 'Permintaan sedang ramai. Coba beberapa saat lagi atau hubungi kami lewat WhatsApp.', 'rate');
        try { check_inventory($c, $t['id'], $ci, $co); }
        catch (ApiError $e) { throw new ApiError(409, 'Maaf, tanggal tersebut sudah penuh atau ditutup. Silakan pilih tanggal lain.', 'quota'); }
        $unit = $c->one("SELECT u.id FROM units u WHERE u.room_type_id=? AND u.active=1
              AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.unit_id=u.id AND r.status<>'cancelled' AND r.check_in<? AND r.check_out>?)
              AND NOT EXISTS (SELECT 1 FROM blocks k WHERE k.unit_id=u.id AND k.start_date<? AND k.end_date>?)
              ORDER BY u.code LIMIT 1", [$t['id'], $co, $ci, $co, $ci]);
        if (!$unit) throw new ApiError(409, 'Maaf, tanggal tersebut sudah penuh. Silakan pilih tanggal lain.', 'quota');
        $notes = 'Booking online' . ($terms_on ? ' · S&K disetujui' : '') . ($email !== '' ? " · $email" : '') . ($note !== '' ? " · Catatan tamu: $note" : '');
        $bk = create_booking_tx($c, ['guest_name' => $name, 'phone' => $phone, 'source' => 'direct', 'status' => 'tentative', 'notes' => $notes,
            'rooms' => [['unit_id' => $unit['id'], 'check_in' => $ci, 'check_out' => $co, 'adults' => $guests]]]);
        if ($email !== '') $c->run("UPDATE guests SET email=? WHERE id=(SELECT guest_id FROM bookings WHERE id=?) AND (email IS NULL OR email='')", [$email, $bk['id']]);
        $total = (int)$bk['total_price'];
        $token = bin2hex(random_bytes(16));
        $c->run('INSERT INTO online_bookings(booking_id, token, dp_amount, hold_expires_at, guests, ip_hash) VALUES(?,?,?,?,?,?)',
            [$bk['id'], $token, min($cfg['dp'], max($total, 1)), now_utc($cfg['hold_min'] * 60), $guests, $iph]);
        return ['token' => $token, 'booking_id' => $bk['id']];
    });
    push_queue(['booking', (int)$res['booking_id'], 'view'], null);   // admin langsung diberi tahu
    return ['ok' => true, 'token' => $res['token'], 'url' => '/pesan/' . $res['token']];
}

function online_status(string $token): array {
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) throw new ApiError(404, 'Pesanan tidak ditemukan.');
    $c = connect();
    if (!online_ready($c)) throw new ApiError(404, 'Pesanan tidak ditemukan.');
    $o = $c->one('SELECT * FROM online_bookings WHERE token=?', [$token]);
    if (!$o) throw new ApiError(404, 'Pesanan tidak ditemukan.');
    $rows = _booking_rows($c, [(int)$o['booking_id']]);
    if (!$rows) throw new ApiError(404, 'Pesanan tidak ditemukan.');
    $b = $rows[0];
    $cfg = ob_settings($c);
    $exp = strtotime($o['hold_expires_at'] . ' UTC');
    $room = $b['rooms'][0] ?? [];
    return ['state' => $o['state'], 'ref' => '#' . $b['id'], 'guest_name' => $b['guest_name'], 'room_type' => $b['room_types'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'],
        'nights' => $b['nights'], 'guests' => (int)$o['guests'], 'total' => $b['total_price'], 'paid' => $b['paid'], 'dp_amount' => (int)$o['dp_amount'],
        'dp_due' => max(0, (int)$o['dp_amount'] - $b['paid']), 'hold_expires_at' => gmdate('c', $exp), 'seconds_left' => max(0, $exp - time()),
        'pay_info' => $cfg['pay_info'], 'refund_days' => $cfg['refund_days'], 'property' => _public_info($c)];
}

// Perpanjang masa tahan pesanan online yang masih menunggu DP (admin).
function online_extend($bid, $minutes): array {
    $m = pyint($minutes ?: 0);
    if ($m < 5 || $m > 1440) throw new ApiError(400, 'perpanjangan 5 sampai 1440 menit');
    return run_write(function (Db $c) use ($bid, $m) {
        online_tables($c);
        $o = $c->one('SELECT state, hold_expires_at FROM online_bookings WHERE booking_id=?', [$bid]);
        if (!$o) throw new ApiError(404, 'bukan pesanan online');
        if ($o['state'] !== 'pending') throw new ApiError(409, 'masa tahan hanya bisa diperpanjang selagi menunggu DP');
        $base = max(strtotime($o['hold_expires_at'] . ' UTC'), time());
        $new = gmdate('Y-m-d H:i:s', $base + $m * 60);
        $c->run('UPDATE online_bookings SET hold_expires_at=? WHERE booking_id=?', [$new, $bid]);
        return ['hold_expires_at' => gmdate('c', strtotime($new . ' UTC'))];
    });
}

// Daftar pesanan online yang menunggu DP, untuk halaman Hari ini.
function online_waiting(Db $c): array {
    if (!online_ready($c)) return [];
    $ids = array_column($c->all("SELECT booking_id FROM online_bookings WHERE state='pending' ORDER BY hold_expires_at"), 'booking_id');
    if (!$ids) return [];
    $tok = [];
    foreach ($c->all('SELECT booking_id, token FROM online_bookings WHERE booking_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $r) $tok[$r['booking_id']] = $r['token'];
    $out = [];
    foreach (_booking_rows($c, array_map('intval', $ids)) as $b) {
        if (!$b['online']) continue;
        $out[] = ['booking_id' => $b['id'], 'guest_name' => $b['guest_name'], 'phone' => $b['phone'], 'room_types' => $b['room_types'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'],
            'nights' => $b['nights'], 'total_price' => $b['total_price'], 'paid' => $b['paid'], 'dp_amount' => $b['online']['dp_amount'], 'dp_due' => max(0, $b['online']['dp_amount'] - $b['paid']),
            'hold_expires_at' => $b['online']['hold_expires_at'], 'token' => $tok[$b['id']] ?? ''];
    }
    usort($out, fn($a, $b) => strcmp($a['hold_expires_at'], $b['hold_expires_at']));
    return $out;
}
