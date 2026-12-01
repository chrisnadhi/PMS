<?php
// PMS Lite (PHP) - rekening pembayaran per pengguna untuk invoice.
// Invoice memakai rekening milik pengguna yang mencetaknya; bila kosong, memakai rekening umum di Properti → Invoice.
// Disimpan di tabel terpisah agar struktur tabel users (dipakai juga versi Python) tidak berubah.

function userbank_tables(Db $c): void {
    $c->exec('CREATE TABLE IF NOT EXISTS user_bank (user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, invoice_bank TEXT NOT NULL DEFAULT \'\')');
}
function userbank_ready(Db $c): bool {
    static $r = false;
    if (!$r) $r = (bool)$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='user_bank'");
    return $r;
}
function userbank_clean($v): string {
    $v = trim(str_replace("\r", '', (string)$v));
    if (mb_strlen($v) > 600) throw new ApiError(400, 'Rekening invoice maksimal 600 huruf');
    return $v;
}
function userbank_get(Db $c, $uid): string {
    return userbank_ready($c) ? (string)$c->val('SELECT invoice_bank FROM user_bank WHERE user_id=?', [$uid]) : '';
}
function userbank_set(Db $c, $uid, $v): void {
    userbank_tables($c);
    $v = userbank_clean($v);
    if ($v === '') $c->run('DELETE FROM user_bank WHERE user_id=?', [$uid]);
    else $c->run('INSERT INTO user_bank(user_id, invoice_bank) VALUES(?,?) ON CONFLICT(user_id) DO UPDATE SET invoice_bank=excluded.invoice_bank', [$uid, $v]);
}
