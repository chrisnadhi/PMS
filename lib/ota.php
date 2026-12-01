<?php
// PMS Lite (PHP) - pencairan uang OTA ke rekening dengan satu klik per pesanan.
// Uang pembayaran OTA tercatat di dompet "OTA" (setelah potongan). Saat OTA mentransfer ke rekening,
// satu klik membuat catatan transfer OTA → UDI/ADE sebesar sisa yang belum dicairkan untuk pesanan itu,
// dan mengingat pesanan mana yang sudah dicairkan (tabel ota_payouts).

function ota_tables(Db $c): void {
    $c->exec("CREATE TABLE IF NOT EXISTS ota_payouts (
        id         INTEGER PRIMARY KEY,
        booking_id INTEGER NOT NULL REFERENCES bookings(id) ON DELETE CASCADE,
        amount     INTEGER NOT NULL CHECK (amount > 0),
        wallet     TEXT,
        paid_on    TEXT NOT NULL,
        entry_id   INTEGER,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $c->exec('CREATE INDEX IF NOT EXISTS idx_ota_payouts_b ON ota_payouts(booking_id)');
}
function ota_ready(Db $c): bool {
    static $r = false;
    if (!$r) $r = (bool)$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='ota_payouts'");
    return $r;
}

// Peta [booking_id => ['net' =>, 'settled' =>, 'pending' =>]] untuk pesanan yang punya pembayaran ke rekening OTA.
function ota_map(Db $c, ?array $ids = null): array {
    $in = ''; $args = [];
    if ($ids !== null) { if (!$ids) return []; $in = ' AND booking_id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
    $out = [];
    foreach ($c->all("SELECT booking_id, SUM(amount - fee) AS net FROM payments WHERE account='OTA'$in GROUP BY booking_id") as $r)
        if ((int)$r['net'] > 0) $out[$r['booking_id']] = ['net' => (int)$r['net'], 'settled' => 0, 'pending' => (int)$r['net']];
    if ($out && ota_ready($c))
        foreach ($c->all("SELECT booking_id, SUM(amount) AS s, MAX(paid_on) AS d FROM ota_payouts WHERE 1=1$in GROUP BY booking_id") as $r)
            if (isset($out[$r['booking_id']])) {
                $o = &$out[$r['booking_id']];
                $o['settled'] = (int)$r['s']; $o['pending'] = max(0, $o['net'] - $o['settled']); $o['paid_on'] = $r['d'];
                unset($o);
            }
    return $out;
}

// mode 'record': buat catatan transfer OTA → dompet tujuan. mode 'mark': hanya menandai (transfer sudah dicatat manual di Keuangan).
function ota_payout($bid, array $b, array $user): array {
    $mode = ($b['mode'] ?? 'record') === 'mark' ? 'mark' : 'record';
    $wallet = strtoupper(str_or_empty($b['wallet'] ?? 'UDI'));
    if ($mode === 'record' && !in_array($wallet, SPEND_WALLETS, true)) throw new ApiError(400, 'rekening tujuan harus UDI atau ADE');
    return run_write(function (Db $c) use ($bid, $mode, $wallet, $user) {
        ota_tables($c);
        $bk = $c->one('SELECT b.id, g.name FROM bookings b JOIN guests g ON g.id=b.guest_id WHERE b.id=?', [$bid]);
        if (!$bk) throw new ApiError(404, 'pesanan tidak ditemukan');
        $m = ota_map($c, [(int)$bid])[(int)$bid] ?? null;
        if (!$m) throw new ApiError(409, 'pesanan ini tidak punya pembayaran ke rekening OTA');
        if ($m['pending'] <= 0) throw new ApiError(409, 'uang OTA pesanan ini sudah dicairkan');
        $d = today(); $entry = null;
        if ($mode === 'record') {
            $entry = $c->run('INSERT INTO fin_entries(entry_date, kind, description, amount, wallet, to_wallet, created_by, created_by_name, created_at) VALUES(?,?,?,?,?,?,?,?,?)',
                [$d, 'transfer', mb_substr("Pencairan OTA #$bid {$bk['name']}", 0, 120), $m['pending'], 'OTA', $wallet, $user['id'], $user['display_name'], date('Y-m-d H:i:s')]);
        }
        $c->run('INSERT INTO ota_payouts(booking_id, amount, wallet, paid_on, entry_id) VALUES(?,?,?,?,?)', [$bid, $m['pending'], $mode === 'record' ? $wallet : null, $d, $entry]);
        return ['amount' => $m['pending'], 'wallet' => $mode === 'record' ? $wallet : null, 'mode' => $mode];
    });
}

// Batalkan pencairan: hapus tanda dan catatan transfer yang dibuatnya.
function ota_payout_undo($bid): array {
    return run_write(function (Db $c) use ($bid) {
        ota_tables($c);
        $n = 0;
        foreach ($c->all('SELECT id, entry_id FROM ota_payouts WHERE booking_id=?', [$bid]) as $r) {
            if ($r['entry_id']) $c->run('DELETE FROM fin_entries WHERE id=?', [$r['entry_id']]);
            $c->run('DELETE FROM ota_payouts WHERE id=?', [$r['id']]); $n++;
        }
        if (!$n) throw new ApiError(404, 'tidak ada pencairan untuk dibatalkan');
        return ['undone' => $n];
    });
}
