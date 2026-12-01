<?php
// PMS Lite (PHP) - kalkulator pembagian bulanan.
// Pendapatan per kelompok kamar → dikurangi pengeluaran (hanya kelompok yang menanggung operasional) → laba dibagi
// menurut persentase (Tanah → UDI, Pengembalian → ADE/UDI sesuai porsi modal, Profit ADE, Profit UDI, Cadangan operasional).
// Semua disimpan di tabel tambahan (dibuat otomatis) sehingga skema bersama tidak berubah.

function dist_tables(Db $c): void {
    $c->exec("CREATE TABLE IF NOT EXISTS dist_groups (id INTEGER PRIMARY KEY, name TEXT NOT NULL, bears_ops INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0)");
    $c->exec("CREATE TABLE IF NOT EXISTS dist_group_types (room_type_id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL REFERENCES dist_groups(id) ON DELETE CASCADE)");
    $c->exec("CREATE TABLE IF NOT EXISTS dist_capital (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL REFERENCES dist_groups(id) ON DELETE CASCADE,
        person TEXT NOT NULL CHECK (person IN ('ADE','UDI')), amount INTEGER NOT NULL, entry_date TEXT NOT NULL, note TEXT, created_at TEXT)");
    $c->exec("CREATE TABLE IF NOT EXISTS dist_rules (group_id INTEGER NOT NULL REFERENCES dist_groups(id) ON DELETE CASCADE, from_month TEXT NOT NULL,
        tanah REAL NOT NULL, kembali REAL NOT NULL, profit_ade REAL NOT NULL, profit_udi REAL NOT NULL, ops REAL NOT NULL, PRIMARY KEY (group_id, from_month))");
    $c->exec("CREATE TABLE IF NOT EXISTS dist_booking_group (booking_id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL REFERENCES dist_groups(id) ON DELETE CASCADE)");
    $c->exec("CREATE TABLE IF NOT EXISTS dist_months (month TEXT PRIMARY KEY, carry TEXT, transferred INTEGER NOT NULL DEFAULT 0, note TEXT, snapshot TEXT, saved_at TEXT, saved_by TEXT)");
}
function dist_ready(Db $c): bool {
    return (bool)$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='dist_months'");
}
function _dist_pct($v, string $name): float {
    if (!is_numeric($v)) throw new ApiError(400, "$name harus angka persen");
    $f = round((float)$v, 3);
    if ($f < 0 || $f > 100) throw new ApiError(400, "$name harus antara 0 dan 100");
    return $f;
}

// ---------- pengaturan ----------
function dist_config(): array {
    $c = connect();
    if (!dist_ready($c)) return ['groups' => [], 'room_types' => $c->all('SELECT id, name FROM room_types ORDER BY id'), 'capital' => [], 'rules' => []];
    $groups = $c->all('SELECT id, name, bears_ops, sort_order FROM dist_groups ORDER BY sort_order, id');
    foreach ($groups as &$g) {
        $g['bears_ops'] = (bool)$g['bears_ops'];
        $g['room_type_ids'] = array_map('intval', array_column($c->all('SELECT room_type_id FROM dist_group_types WHERE group_id=? ORDER BY room_type_id', [$g['id']]), 'room_type_id'));
    }
    unset($g);
    return ['groups' => $groups, 'room_types' => $c->all('SELECT id, name FROM room_types ORDER BY id'),
        'capital' => $c->all('SELECT id, group_id, person, amount, entry_date, note FROM dist_capital ORDER BY entry_date, id'),
        'rules' => $c->all('SELECT group_id, from_month, tanah, kembali, profit_ade, profit_udi, ops FROM dist_rules ORDER BY group_id, from_month')];
}
function _dist_group_clean(Db $c, array $b, ?int $self): array {
    $name = str_or_empty($b['name'] ?? '');
    if ($name === '' || mb_strlen($name) > 30) throw new ApiError(400, 'nama kelompok wajib diisi (maks. 30 huruf)');
    if ($c->one('SELECT 1 FROM dist_groups WHERE lower(name)=lower(?) AND id<>?', [$name, $self ?? 0])) throw new ApiError(409, 'nama kelompok itu sudah ada');
    $ids = [];
    foreach (($b['room_type_ids'] ?? []) as $x) {
        $x = (int)$x;
        if (!$c->one('SELECT 1 FROM room_types WHERE id=?', [$x])) throw new ApiError(400, 'tipe kamar tidak ditemukan');
        $ids[$x] = $x;
    }
    return [$name, truthy($b['bears_ops'] ?? false) ? 1 : 0, array_values($ids)];
}
function _dist_set_types(Db $c, int $gid, array $ids): void {
    $c->run('DELETE FROM dist_group_types WHERE group_id=?', [$gid]);
    foreach ($ids as $t) {
        $c->run('DELETE FROM dist_group_types WHERE room_type_id=?', [$t]);   // satu tipe kamar hanya di satu kelompok
        $c->run('INSERT INTO dist_group_types(room_type_id, group_id) VALUES(?,?)', [$t, $gid]);
    }
}
function dist_group_create(array $b): array {
    return run_write(function (Db $c) use ($b) {
        dist_tables($c);
        [$name, $ops, $ids] = _dist_group_clean($c, $b, null);
        $n = (int)$c->val('SELECT COALESCE(MAX(sort_order),0)+1 FROM dist_groups');
        $gid = $c->run('INSERT INTO dist_groups(name,bears_ops,sort_order) VALUES(?,?,?)', [$name, $ops, $n]);
        _dist_set_types($c, $gid, $ids);
        return ['id' => $gid];
    });
}
function dist_group_update(int $gid, array $b): array {
    return run_write(function (Db $c) use ($gid, $b) {
        dist_tables($c);
        $cur = $c->one('SELECT * FROM dist_groups WHERE id=?', [$gid]);
        if (!$cur) throw new ApiError(404, 'kelompok tidak ditemukan');
        $b = array_merge(['name' => $cur['name'], 'bears_ops' => (bool)$cur['bears_ops'],
            'room_type_ids' => array_column($c->all('SELECT room_type_id FROM dist_group_types WHERE group_id=?', [$gid]), 'room_type_id')], $b);
        [$name, $ops, $ids] = _dist_group_clean($c, $b, $gid);
        $c->run('UPDATE dist_groups SET name=?, bears_ops=? WHERE id=?', [$name, $ops, $gid]);
        _dist_set_types($c, $gid, $ids);
        return ['id' => $gid];
    });
}
function dist_group_delete(int $gid): array {
    return run_write(function (Db $c) use ($gid) {
        dist_tables($c);
        if ($c->val('SELECT COUNT(*) FROM dist_capital WHERE group_id=?', [$gid]) || $c->val('SELECT COUNT(*) FROM dist_rules WHERE group_id=?', [$gid]))
            throw new ApiError(409, 'Kelompok ini masih punya modal atau aturan. Hapus dulu isinya.');
        $c->run('DELETE FROM dist_booking_group WHERE group_id=?', [$gid]);
        return ['deleted' => $c->n('DELETE FROM dist_groups WHERE id=?', [$gid])];
    });
}
function dist_capital_add(array $b, array $user): array {
    return run_write(function (Db $c) use ($b, $user) {
        dist_tables($c);
        $gid = (int)($b['group_id'] ?? 0);
        if (!$c->one('SELECT 1 FROM dist_groups WHERE id=?', [$gid])) throw new ApiError(400, 'kelompok tidak ditemukan');
        $person = strtoupper(str_or_empty($b['person'] ?? ''));
        if (!in_array($person, ['ADE', 'UDI'], true)) throw new ApiError(400, 'pemilik modal harus ADE atau UDI');
        $amt = _int($b['amount'] ?? null, 'jumlah modal', -10000000000000);
        if ($amt === 0) throw new ApiError(400, 'jumlah modal tidak boleh 0');
        $d = check_booked_on($b['entry_date'] ?? null) ?: today();
        return ['id' => $c->run('INSERT INTO dist_capital(group_id,person,amount,entry_date,note,created_at) VALUES(?,?,?,?,?,?)',
            [$gid, $person, $amt, $d, mb_substr(str_or_empty($b['note'] ?? ''), 0, 80), date('Y-m-d H:i:s')])];
    });
}
function dist_capital_delete(int $id): array {
    return run_write(function (Db $c) use ($id) { dist_tables($c); return ['deleted' => $c->n('DELETE FROM dist_capital WHERE id=?', [$id])]; });
}
function dist_rule_set(array $b): array {
    return run_write(function (Db $c) use ($b) {
        dist_tables($c);
        $gid = (int)($b['group_id'] ?? 0);
        if (!$c->one('SELECT 1 FROM dist_groups WHERE id=?', [$gid])) throw new ApiError(400, 'kelompok tidak ditemukan');
        $m = _month($b['from_month'] ?? null, 'bulan mulai berlaku');
        $v = [_dist_pct($b['tanah'] ?? 0, 'Tanah'), _dist_pct($b['kembali'] ?? 0, 'Pengembalian'), _dist_pct($b['profit_ade'] ?? 0, 'Profit ADE'),
              _dist_pct($b['profit_udi'] ?? 0, 'Profit UDI'), _dist_pct($b['ops'] ?? 0, 'Operasional')];
        if (abs(array_sum($v) - 100) > 0.001) throw new ApiError(400, 'Jumlah persentase harus 100% (sekarang ' . rtrim(rtrim(number_format(array_sum($v), 3, '.', ''), '0'), '.') . '%).');
        $c->run('INSERT INTO dist_rules(group_id,from_month,tanah,kembali,profit_ade,profit_udi,ops) VALUES(?,?,?,?,?,?,?)
                 ON CONFLICT(group_id,from_month) DO UPDATE SET tanah=excluded.tanah, kembali=excluded.kembali, profit_ade=excluded.profit_ade, profit_udi=excluded.profit_udi, ops=excluded.ops',
            array_merge([$gid, $m], $v));
        return ['group_id' => $gid, 'from_month' => $m];
    });
}
function dist_rule_delete(int $gid, string $m): array {
    return run_write(function (Db $c) use ($gid, $m) { dist_tables($c); return ['deleted' => $c->n('DELETE FROM dist_rules WHERE group_id=? AND from_month=?', [$gid, $m])]; });
}
function dist_override_set(array $b): array {
    return run_write(function (Db $c) use ($b) {
        dist_tables($c);
        $bid = (int)($b['booking_id'] ?? 0);
        if (!$c->one('SELECT 1 FROM bookings WHERE id=?', [$bid])) throw new ApiError(404, 'pesanan tidak ditemukan');
        if (!truthy($b['group_id'] ?? null)) { $c->run('DELETE FROM dist_booking_group WHERE booking_id=?', [$bid]); return ['booking_id' => $bid, 'group_id' => null]; }
        $gid = (int)$b['group_id'];
        if (!$c->one('SELECT 1 FROM dist_groups WHERE id=?', [$gid])) throw new ApiError(400, 'kelompok tidak ditemukan');
        $c->run('INSERT INTO dist_booking_group(booking_id, group_id) VALUES(?,?) ON CONFLICT(booking_id) DO UPDATE SET group_id=excluded.group_id', [$bid, $gid]);
        return ['booking_id' => $bid, 'group_id' => $gid];
    });
}

// ---------- perhitungan ----------
// saldo dompet pada akhir tanggal tertentu (sama rumusnya dengan saldo dompet di Keuangan, dibatasi sampai $end)
function _dist_wallet_asof(Db $c, string $w, string $end): int {
    $o = $c->one('SELECT opening, opening_date FROM fin_wallets WHERE wallet=?', [$w]) ?: ['opening' => 0, 'opening_date' => null];
    if ($o['opening_date'] && $o['opening_date'] > $end) return 0;
    $since = $o['opening_date'] ?: '0000-00-00';
    $pay = $c->one('SELECT COALESCE(SUM(amount),0) a, COALESCE(SUM(fee),0) f FROM payments WHERE account=? AND substr(paid_at,1,10)>=? AND substr(paid_at,1,10)<=?', [$w, $since, $end]);
    $ent = [];
    foreach ($c->all('SELECT kind, SUM(amount) s FROM fin_entries WHERE wallet=? AND entry_date>=? AND entry_date<=? GROUP BY kind', [$w, $since, $end]) as $r) $ent[$r['kind']] = $r['s'];
    $t_in = (int)$c->val("SELECT COALESCE(SUM(amount),0) FROM fin_entries WHERE kind='transfer' AND to_wallet=? AND entry_date>=? AND entry_date<=?", [$w, $since, $end]);
    return (int)($o['opening'] + $pay['a'] - $pay['f'] + ($ent['income'] ?? 0) + $t_in - (($ent['expense'] ?? 0) + ($ent['distribution'] ?? 0) + ($ent['transfer'] ?? 0)));
}

/** Cadangan operasional bawaan bulan lalu yang dipakai kalkulator untuk bulan $m (jumlah kelompok penanggung operasional). */
function dist_carry_in(Db $c, string $m): int {
    if (!dist_ready($c)) return 0;
    $ids = array_map('strval', array_column($c->all('SELECT id FROM dist_groups WHERE bears_ops=1'), 'id'));
    if (!$ids) return 0;
    $saved = $c->one('SELECT carry FROM dist_months WHERE month=?', [$m]);
    $carry = $saved && $saved['carry'] ? (json_decode($saved['carry'], true) ?: []) : [];
    $prev = $c->one('SELECT snapshot FROM dist_months WHERE month=?', [substr(d_add($m . '-01', -1), 0, 7)]);
    $po = []; if ($prev && $prev['snapshot']) foreach ((json_decode($prev['snapshot'], true)['groups'] ?? []) as $sg) $po[(string)$sg['id']] = (int)$sg['ops'];
    $t = 0; foreach ($ids as $id) $t += array_key_exists($id, $carry) ? (int)$carry[$id] : ($po[$id] ?? 0);
    return $t;
}

function dist_calc(array $q): array {
    $m = _month(qget($q, 'm', ''), 'bulan');
    $c = connect();
    if (!dist_ready($c)) return ['month' => $m, 'configured' => false, 'groups' => [], 'warnings' => ['Kalkulator belum disiapkan. Buat kelompok kamar dulu.'], 'totals' => null, 'saved' => null];
    $end = date('Y-m-t', strtotime($m . '-01'));
    $groups = $c->all('SELECT id, name, bears_ops FROM dist_groups ORDER BY sort_order, id');
    $warn = [];
    if (!$groups) return ['month' => $m, 'configured' => false, 'groups' => [], 'warnings' => ['Belum ada kelompok kamar.'], 'totals' => null, 'saved' => null];
    $typeGroup = []; foreach ($c->all('SELECT room_type_id, group_id FROM dist_group_types') as $r) $typeGroup[$r['room_type_id']] = (int)$r['group_id'];
    $override = []; foreach ($c->all('SELECT booking_id, group_id FROM dist_booking_group') as $r) $override[$r['booking_id']] = (int)$r['group_id'];
    // porsi tiap pesanan per kelompok (menurut nilai kamarnya); pesanan lintas kelompok dibagi sebanding
    $share = [];
    foreach ($c->all("SELECT r.booking_id b, u.room_type_id t, SUM(r.total_price) p FROM reservations r JOIN units u ON u.id=r.unit_id WHERE r.status<>'cancelled' GROUP BY r.booking_id, u.room_type_id") as $r) {
        $g = $typeGroup[$r['t']] ?? 0; $share[$r['b']][$g] = ($share[$r['b']][$g] ?? 0) + (int)$r['p'];
    }
    $firstGroup = (int)$groups[0]['id'];
    $opsGroups = array_values(array_filter($groups, fn($g) => $g['bears_ops']));
    $split = function (?int $bid) use ($share, $override, $firstGroup, &$warn): array {
        if ($bid && isset($override[$bid])) return [$override[$bid] => 1.0];
        $s = $bid ? ($share[$bid] ?? []) : [];
        $tot = array_sum($s);
        if (!$s || $tot <= 0) return [$firstGroup => 1.0];
        $out = []; foreach ($s as $g => $p) $out[$g ?: $firstGroup] = ($out[$g ?: $firstGroup] ?? 0) + $p / $tot;
        return $out;
    };
    $names = []; foreach ($c->all('SELECT b.id, g.name FROM bookings b JOIN guests g ON g.id=b.guest_id') as $r) $names[$r['id']] = $r['name'];
    $items = []; foreach ($groups as $g) $items[$g['id']] = [];
    $add = function (?int $bid, int $amount, string $date, string $what) use ($split, &$items, $names, $override) {
        foreach ($split($bid) as $gid => $f) $items[$gid][] = ['booking_id' => $bid, 'guest' => $bid ? ($names[$bid] ?? '#' . $bid) : '', 'what' => $what, 'date' => $date,
            'amount' => $amount * $f, 'full' => $amount, 'moved' => (bool)($bid && isset($override[$bid]))];
    };
    // 1) pembayaran tamu selain OTA (uang diterima di rekening) menurut tanggal bayar
    foreach ($c->all("SELECT booking_id, amount, substr(paid_at,1,10) d, account FROM payments WHERE substr(paid_at,1,7)=? AND (account IS NULL OR account<>'OTA') ORDER BY paid_at", [$m]) as $p)
        $add((int)$p['booking_id'], (int)$p['amount'], $p['d'], 'Bayar ' . ($p['account'] ?: ''));
    // 2) uang OTA dihitung saat dicairkan (transfer keluar dari dompet OTA), bersih setelah komisi
    $po = ota_ready($c) ? array_column($c->all('SELECT entry_id, booking_id FROM ota_payouts'), 'booking_id', 'entry_id') : [];
    foreach ($c->all("SELECT id, amount, entry_date FROM fin_entries WHERE kind='transfer' AND wallet='OTA' AND substr(entry_date,1,7)=? ORDER BY entry_date, id", [$m]) as $e) {
        $bid = $po[$e['id']] ?? null;
        if (!$bid) {   // transfer manual: cocokkan dengan pembayaran OTA yang nilai bersihnya sama
            $row = $c->one("SELECT booking_id FROM payments WHERE account='OTA' AND amount-fee=? ORDER BY paid_at LIMIT 1", [$e['amount']]);
            $bid = $row ? (int)$row['booking_id'] : null;
            if (!$bid) $warn[] = 'Transfer OTA tanggal ' . $e['entry_date'] . ' (Rp' . number_format($e['amount'], 0, ',', '.') . ') tidak terkait pesanan; dimasukkan ke kelompok ' . $groups[0]['name'] . '.';
        }
        $add($bid ? (int)$bid : null, (int)$e['amount'], $e['entry_date'], 'Cair OTA');
    }
    // 3) pemasukan lain → kelompok yang menanggung operasional (atau kelompok pertama)
    $otherGid = $opsGroups ? (int)$opsGroups[0]['id'] : $firstGroup;
    foreach ($c->all("SELECT description, amount, entry_date FROM fin_entries WHERE kind='income' AND substr(entry_date,1,7)=? ORDER BY entry_date, id", [$m]) as $e)
        $items[$otherGid][] = ['booking_id' => null, 'guest' => $e['description'], 'what' => 'Pemasukan lain', 'date' => $e['entry_date'], 'amount' => (int)$e['amount'], 'full' => (int)$e['amount'], 'moved' => false];
    // pengeluaran bulan ini → kelompok yang menanggung operasional
    $expense = (int)$c->val("SELECT COALESCE(SUM(amount),0) FROM fin_entries WHERE kind='expense' AND substr(entry_date,1,7)=?", [$m]);
    $rev = []; foreach ($groups as $g) $rev[$g['id']] = array_sum(array_column($items[$g['id']], 'amount'));
    $opsRev = 0; foreach ($opsGroups as $g) $opsRev += $rev[$g['id']];
    if ($expense && !$opsGroups) $warn[] = 'Belum ada kelompok yang menanggung operasional, jadi pengeluaran bulan ini tidak dikurangkan.';
    // data bulan tersimpan (cadangan dari bulan lalu, sudah ditransfer)
    $saved = $c->one('SELECT * FROM dist_months WHERE month=?', [$m]);
    $carry = $saved && $saved['carry'] ? (json_decode($saved['carry'], true) ?: []) : [];
    $prevSaved = $c->one('SELECT snapshot FROM dist_months WHERE month=?', [substr(d_add($m . '-01', -1), 0, 7)]);
    $prevOps = []; if ($prevSaved && $prevSaved['snapshot']) foreach ((json_decode($prevSaved['snapshot'], true)['groups'] ?? []) as $sg) $prevOps[$sg['id']] = (int)$sg['ops'];
    $out = []; $sumAde = 0; $sumUde = 0; $sumOps = 0;
    foreach ($groups as $g) {
        $gid = (int)$g['id'];
        $carryIn = array_key_exists((string)$gid, $carry) ? (int)$carry[(string)$gid] : ($prevOps[$gid] ?? 0);
        $carryAuto = !array_key_exists((string)$gid, $carry) && isset($prevOps[$gid]);
        $pend = $rev[$gid] + ($g['bears_ops'] ? $carryIn : 0);
        $peng = 0;
        if ($g['bears_ops'] && $expense) $peng = $opsRev > 0 ? $expense * ($rev[$gid] / $opsRev) : $expense / count($opsGroups);
        $laba = $pend - $peng;
        $rule = $c->one('SELECT * FROM dist_rules WHERE group_id=? AND from_month<=? ORDER BY from_month DESC LIMIT 1', [$gid, $m]);
        $cap = ['ADE' => 0, 'UDI' => 0];
        foreach ($c->all('SELECT person, SUM(amount) s FROM dist_capital WHERE group_id=? AND entry_date<=? GROUP BY person', [$gid, $end]) as $r) $cap[$r['person']] = (int)$r['s'];
        $capT = $cap['ADE'] + $cap['UDI'];
        $ra = $capT > 0 ? $cap['ADE'] / $capT : 0.5;
        $row = ['id' => $gid, 'name' => $g['name'], 'bears_ops' => (bool)$g['bears_ops'], 'revenue' => (int)round($rev[$gid]), 'carry_in' => $g['bears_ops'] ? $carryIn : 0, 'carry_auto' => $g['bears_ops'] && $carryAuto,
            'pendapatan' => (int)round($pend), 'pengeluaran' => (int)round($peng), 'laba' => (int)round($laba),
            'modal' => ['ADE' => $cap['ADE'], 'UDI' => $cap['UDI'], 'pct_ade' => $capT > 0 ? round(100 * $ra, 2) : null, 'pct_udi' => $capT > 0 ? round(100 * (1 - $ra), 2) : null],
            'rule' => $rule ? ['from_month' => $rule['from_month'], 'tanah' => (float)$rule['tanah'], 'kembali' => (float)$rule['kembali'], 'profit_ade' => (float)$rule['profit_ade'], 'profit_udi' => (float)$rule['profit_udi'], 'ops' => (float)$rule['ops']] : null,
            'parts' => null, 'ade' => 0, 'udi' => 0, 'ops' => 0, 'items' => array_map(fn($i) => array_merge($i, ['amount' => (int)round($i['amount'])]), $items[$gid])];
        if (!$rule) $warn[] = 'Kelompok ' . $g['name'] . ' belum punya aturan persentase untuk ' . $m . '.';
        elseif ($capT <= 0 && $rule['kembali'] > 0) $warn[] = 'Kelompok ' . $g['name'] . ' belum punya modal, pengembalian dibagi rata ADE:UDI.';
        if ($rule) {
            $tanah = $laba * $rule['tanah'] / 100; $kem = $laba * $rule['kembali'] / 100;
            $p = ['tanah' => $tanah, 'kembali_ade' => $kem * $ra, 'kembali_udi' => $kem * (1 - $ra), 'profit_ade' => $laba * $rule['profit_ade'] / 100, 'profit_udi' => $laba * $rule['profit_udi'] / 100, 'ops' => $laba * $rule['ops'] / 100];
            $row['parts'] = array_map(fn($x) => (int)round($x), $p);
            $row['ade'] = (int)round($p['kembali_ade'] + $p['profit_ade']);
            $row['udi'] = (int)round($p['tanah'] + $p['kembali_udi'] + $p['profit_udi']);
            $row['ops'] = (int)round($p['ops']);
            if ($laba < 0) $warn[] = 'Laba kelompok ' . $g['name'] . ' negatif; pembagian ikut negatif.';
        }
        $sumAde += $row['ade']; $sumUde += $row['udi']; $sumOps += $row['ops'];
        $out[] = $row;
    }
    $udiCash = _dist_wallet_asof($c, 'UDI', $end);
    $udiTotal = $sumUde + $sumOps;      // bagian UDI + cadangan operasional yang dipegang UDI
    $transfer = $udiTotal - $udiCash;
    $sudah = $saved ? (int)$saved['transferred'] : 0;
    // peringatan: pendapatan di kelompok yang tidak terpetakan
    foreach ($c->all("SELECT DISTINCT t.name FROM reservations r JOIN units u ON u.id=r.unit_id JOIN room_types t ON t.id=u.room_type_id WHERE r.status<>'cancelled'") as $t) {
        $tid = (int)$c->val('SELECT id FROM room_types WHERE name=?', [$t['name']]);
        if (!isset($typeGroup[$tid])) { $warn[] = 'Tipe kamar ' . $t['name'] . ' belum masuk kelompok mana pun (dihitung ke ' . $groups[0]['name'] . ').'; }
    }
    return ['month' => $m, 'configured' => true, 'groups' => $out, 'warnings' => array_values(array_unique($warn)),
        'expense_total' => $expense,
        'totals' => ['ade' => $sumAde, 'udi' => $sumUde, 'ops_reserve' => $sumOps, 'udi_with_ops' => $udiTotal, 'udi_cash' => $udiCash,
            'transfer_udi' => $transfer, 'transferred' => $sudah, 'short' => $transfer - $sudah],
        'saved' => $saved ? ['saved_at' => $saved['saved_at'], 'saved_by' => $saved['saved_by'], 'note' => $saved['note'], 'transferred' => (int)$saved['transferred'],
            'changed' => $saved['snapshot'] ? (json_decode($saved['snapshot'], true)['sig'] ?? null) !== _dist_sig($sumAde, $sumUde, $sumOps) : false] : null];
}
function _dist_sig(int $a, int $u, int $o): string { return "$a|$u|$o"; }

function dist_month_save(array $b, array $user): array {
    $m = _month($b['month'] ?? null, 'bulan');
    $carry = [];
    foreach (($b['carry'] ?? []) as $gid => $v) { if ($v === '' || $v === null) continue; $carry[(string)(int)$gid] = _int($v, 'cadangan bulan lalu', -10000000000000); }
    $transferred = _int($b['transferred'] ?? 0, 'sudah ditransfer', 0);
    $note = mb_substr(str_or_empty($b['note'] ?? ''), 0, 200);
    run_write(function (Db $c) use ($m, $carry, $transferred, $note, $user) {
        dist_tables($c);
        $c->run('INSERT INTO dist_months(month,carry,transferred,note,saved_at,saved_by) VALUES(?,?,?,?,?,?)
                 ON CONFLICT(month) DO UPDATE SET carry=excluded.carry, transferred=excluded.transferred, note=excluded.note, saved_at=excluded.saved_at, saved_by=excluded.saved_by',
            [$m, json_encode($carry, JSON_FORCE_OBJECT), $transferred, $note, date('Y-m-d H:i:s'), $user['display_name'] ?? $user['username'] ?? '']);
    });
    // hitung ulang dengan data tersimpan, lalu bekukan angka (dipakai untuk cadangan bulan berikutnya)
    $r = dist_calc(['m' => $m]);
    run_write(function (Db $c) use ($m, $r) {
        $snap = ['sig' => _dist_sig($r['totals']['ade'], $r['totals']['udi'], $r['totals']['ops_reserve']),
            'groups' => array_map(fn($g) => ['id' => $g['id'], 'ops' => $g['ops'], 'ade' => $g['ade'], 'udi' => $g['udi'], 'laba' => $g['laba']], $r['groups']), 'totals' => $r['totals']];
        $c->run('UPDATE dist_months SET snapshot=? WHERE month=?', [json_encode($snap), $m]);
    });
    return dist_calc(['m' => $m]);
}
