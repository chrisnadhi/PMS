<?php
// PMS Lite (PHP) - keuangan. Terjemahan dari app.py.

function _month($v, string $name = 'bulan'): string {
    if (!is_string($v) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) throw new ApiError(400, "$name tidak valid (format YYYY-MM)");
    return $v;
}
function _prev_month(string $iso): string { return substr(d_add(substr($iso, 0, 8) . '01', -1), 0, 7); }
function _months_between(string $a, string $b): array {
    $y = (int)substr($a, 0, 4); $m = (int)substr($a, 5);
    $out = [];
    while (sprintf('%04d-%02d', $y, $m) <= $b) { $out[] = sprintf('%04d-%02d', $y, $m); $m++; if ($m > 12) { $y++; $m = 1; } }
    return $out;
}

function fin_meta(): array {
    $c = connect();
    $used = array_flip(array_column($c->all('SELECT DISTINCT category_id FROM fin_entries WHERE category_id IS NOT NULL'), 'category_id'));
    $cats = array_map(fn($r) => array_merge($r, ['active' => (bool)$r['active'], 'used' => isset($used[$r['id']])]),
        $c->all('SELECT id, name, kind, active FROM fin_categories ORDER BY sort_order, id'));
    $wallets = $c->all('SELECT wallet, opening, opening_date FROM fin_wallets ORDER BY wallet');
    return ['categories' => $cats, 'subcategories' => finsub_list($c), 'wallets' => $wallets, 'all_wallets' => WALLETS, 'spend_wallets' => SPEND_WALLETS,
        'today' => today(), 'fo_backdate_days' => FO_BACKDATE_DAYS, 'fo_edit_hours' => FO_EDIT_HOURS];
}
function fin_category_create(array $b): array {
    $name = str_or_empty($b['name'] ?? '');
    $kind = array_key_exists('kind', $b) ? $b['kind'] : 'expense';
    if ($name === '' || mb_strlen($name) > 40) throw new ApiError(400, 'nama kategori wajib diisi (maks. 40 huruf)');
    if (!in_array($kind, ['expense', 'distribution'], true)) throw new ApiError(400, 'jenis kategori tidak valid');
    return run_write(function (Db $c) use ($name, $kind) {
        $n = (int)$c->val('SELECT COALESCE(MAX(sort_order),0)+1 FROM fin_categories');
        return ['id' => $c->run('INSERT INTO fin_categories(name,kind,sort_order) VALUES(?,?,?)', [$name, $kind, $n])];
    });
}
function fin_category_update($cid, array $b): array {
    return run_write(function (Db $c) use ($cid, $b) {
        $cur = $c->one('SELECT * FROM fin_categories WHERE id=?', [$cid]);
        if (!$cur) throw new ApiError(404, 'kategori tidak ditemukan');
        $name = str_or_empty(array_key_exists('name', $b) ? $b['name'] : $cur['name']);
        if ($name === '' || mb_strlen($name) > 40) throw new ApiError(400, 'nama kategori wajib diisi (maks. 40 huruf)');
        $active = truthy(array_key_exists('active', $b) ? $b['active'] : (bool)$cur['active']) ? 1 : 0;
        $c->run('UPDATE fin_categories SET name=?, active=? WHERE id=?', [$name, $active, $cid]);
        return ['id' => (int)$cid];
    });
}
function fin_wallet_update(string $wallet, array $b): array {
    $wallet = strtoupper($wallet);
    if (!in_array($wallet, WALLETS, true)) throw new ApiError(404, 'dompet tidak ditemukan');
    $opening = _int(array_key_exists('opening', $b) ? $b['opening'] : 0, 'saldo awal', -10000000000000);
    $od = check_booked_on($b['opening_date'] ?? null);
    return run_write(function (Db $c) use ($wallet, $opening, $od) {
        $c->run('INSERT INTO fin_wallets(wallet,opening,opening_date) VALUES(?,?,?) ON CONFLICT(wallet) DO UPDATE SET opening=excluded.opening, opening_date=excluded.opening_date', [$wallet, $opening, $od]);
        return ['wallet' => $wallet];
    });
}
function _fin_clean(Db $c, array $b, array $user): array {
    $typ = $b['type'] ?? null;
    if (!in_array($typ, ['out', 'in', 'transfer'], true)) throw new ApiError(400, 'jenis catatan harus out, in, atau transfer');
    $edate = check_booked_on($b['entry_date'] ?? null) ?: today();
    $amount = _int($b['amount'] ?? null, 'jumlah', 1);
    if ($amount > 1000000000000) throw new ApiError(400, 'jumlah terlalu besar');
    $desc = mb_substr(str_or_empty($b['description'] ?? ''), 0, 120);
    $wallet = strtoupper(str_or_empty($b['wallet'] ?? ''));
    $out = ['entry_date' => $edate, 'amount' => $amount, 'category_id' => null, 'to_wallet' => null, 'period' => null];
    if ($typ === 'transfer') {
        $to = strtoupper(str_or_empty($b['to_wallet'] ?? ''));
        if (!in_array($wallet, WALLETS, true) || !in_array($to, WALLETS, true)) throw new ApiError(400, 'dompet asal dan tujuan harus UDI, ADE, atau OTA');
        if ($wallet === $to) throw new ApiError(400, 'dompet asal dan tujuan tidak boleh sama');
        return array_merge($out, ['kind' => 'transfer', 'wallet' => $wallet, 'to_wallet' => $to, 'description' => $desc !== '' ? $desc : "Transfer $wallet → $to"]);
    }
    if (!in_array($wallet, SPEND_WALLETS, true)) throw new ApiError(400, 'dompet harus UDI atau ADE');
    if ($typ === 'in') {
        if ($desc === '') throw new ApiError(400, 'keterangan wajib diisi');
        return array_merge($out, ['kind' => 'income', 'wallet' => $wallet, 'description' => $desc]);
    }
    $cid = _int($b['category_id'] ?? null, 'kategori', 1);
    $cat = $c->one('SELECT id, name, kind, active FROM fin_categories WHERE id=?', [$cid]);
    if (!$cat) throw new ApiError(400, 'kategori tidak ditemukan');
    if ($desc === '') {
        if ($cat['kind'] === 'distribution') $desc = $cat['name'];
        else throw new ApiError(400, 'keterangan wajib diisi');
    }
    $out = array_merge($out, ['kind' => $cat['kind'], 'wallet' => $wallet, 'description' => $desc, 'category_id' => $cid]);
    if ($cat['kind'] === 'distribution') $out['period'] = _month(truthy($b['period'] ?? null) ? $b['period'] : _prev_month(parse_date($edate)), 'bulan pembagian');
    return $out;
}
function _fo_window(string $edate): void {
    $d = parse_date($edate); $t = today();
    if ($d < d_add($t, -FO_BACKDATE_DAYS) || $d > d_add($t, 1))
        throw new ApiError(403, 'FO hanya bisa mencatat tanggal ' . FO_BACKDATE_DAYS . ' hari ke belakang sampai besok. Minta admin untuk tanggal lain.', 'forbidden');
}
function _fo_only_expense(array $e): void {
    if ($e['kind'] !== 'expense') throw new ApiError(403, 'FO hanya bisa mencatat pengeluaran. Pemasukan lain, transfer, dan pembagian dicatat admin.', 'forbidden');
}
function _can_edit_entry(array $user, array $row): bool {
    return $user['role'] === 'admin';   // FO hanya melihat dan mencatat baru; mengubah/menghapus khusus admin
}
function fin_entry_create(array $b, array $user): array {
    return run_write(function (Db $c) use ($b, $user) {
        $e = _fin_clean($c, $b, $user);
        if ($user['role'] === 'fo') { _fo_only_expense($e); _fo_window($e['entry_date']); }
        $e['created_by'] = $user['id']; $e['created_by_name'] = $user['display_name'];
        $e['created_at'] = date('Y-m-d H:i:s');
        $cols = implode(',', array_keys($e));
        $id = $c->run("INSERT INTO fin_entries($cols) VALUES(" . implode(',', array_fill(0, count($e), '?')) . ')', array_values($e));
        finsub_set($c, $id, $e['kind'] === 'expense' ? (int)$e['category_id'] : null, $b['subcategory_id'] ?? null);
        return ['id' => $id];
    });
}
function fin_entry_update($eid, array $b, array $user): array {
    return run_write(function (Db $c) use ($eid, $b, $user) {
        $cur = $c->one('SELECT * FROM fin_entries WHERE id=?', [$eid]);
        if (!$cur) throw new ApiError(404, 'catatan tidak ditemukan');
        if (!_can_edit_entry($user, $cur)) throw new ApiError(403, 'Hanya admin yang bisa mengubah catatan keuangan.', 'forbidden');
        $e = _fin_clean($c, $b, $user);
        if ($user['role'] === 'fo') { _fo_only_expense($e); _fo_window($e['entry_date']); }
        $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($e)));
        $c->run("UPDATE fin_entries SET $sets WHERE id=?", array_merge(array_values($e), [$eid]));
        finsub_set($c, (int)$eid, $e['kind'] === 'expense' ? (int)$e['category_id'] : null, $b['subcategory_id'] ?? null);
        return ['id' => (int)$eid];
    });
}
function fin_entry_delete($eid, array $user): array {
    return run_write(function (Db $c) use ($eid, $user) {
        $cur = $c->one('SELECT * FROM fin_entries WHERE id=?', [$eid]);
        if (!$cur) throw new ApiError(404, 'catatan tidak ditemukan');
        if (!_can_edit_entry($user, $cur)) throw new ApiError(403, 'Hanya admin yang bisa menghapus catatan keuangan.', 'forbidden');
        if (finsub_ready($c)) $c->run('DELETE FROM fin_entry_sub WHERE entry_id=?', [$eid]);
        $c->run('DELETE FROM fin_entries WHERE id=?', [$eid]);
        if (ota_ready($c)) $c->run('DELETE FROM ota_payouts WHERE entry_id=?', [$eid]);   // transfer pencairan OTA dihapus: pesanan kembali "belum cair"
        return ['deleted' => 1];
    });
}
function fin_entry_list(array $q, array $user, bool $full): array {
    $g = fn($k) => trim(qget($q, $k, ''));
    $where = []; $args = [];
    if (!$full) {
        $since = date('Y-m-d H:i:s', time() - FO_EDIT_HOURS * 3600);
        $where = ['e.created_by=?', 'e.created_at>=?']; $args = [$user['id'], $since];
    } else {
        if ($g('from') !== '') { parse_date($g('from')); $where[] = 'e.entry_date>=?'; $args[] = $g('from'); }
        if ($g('to') !== '') { parse_date($g('to')); $where[] = 'e.entry_date<=?'; $args[] = $g('to'); }
        if (in_array($g('kind'), ['expense', 'income', 'transfer', 'distribution'], true)) { $where[] = 'e.kind=?'; $args[] = $g('kind'); }
        if (ctype_digit($g('category_id'))) { $where[] = 'e.category_id=?'; $args[] = (int)$g('category_id'); }
        if (in_array(strtoupper($g('wallet')), WALLETS, true)) { $where[] = '(e.wallet=? OR e.to_wallet=?)'; $args[] = strtoupper($g('wallet')); $args[] = strtoupper($g('wallet')); }
        if ($g('search') !== '') { $where[] = 'e.description LIKE ?'; $args[] = '%' . $g('search') . '%'; }
    }
    $c = connect();
    $sj = finsub_ready($c) ? ' LEFT JOIN fin_entry_sub fs ON fs.entry_id=e.id LEFT JOIN fin_subcats sc ON sc.id=fs.sub_id' : '';
    $sc = $sj ? ', sc.id AS subcategory_id, sc.name AS subcategory' : ', NULL AS subcategory_id, NULL AS subcategory';
    if ($full && $sj && ctype_digit($g('subcategory_id'))) { $where[] = 'fs.sub_id=?'; $args[] = (int)$g('subcategory_id'); }
    $rows = $c->all("SELECT e.*, k.name AS category$sc FROM fin_entries e LEFT JOIN fin_categories k ON k.id=e.category_id$sj " .
        ($where ? 'WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.entry_date DESC, e.id DESC LIMIT 1000', $args);
    $totals = ['expense' => 0, 'income' => 0, 'transfer' => 0, 'distribution' => 0];
    foreach ($rows as &$r) { $totals[$r['kind']] += $r['amount']; $r['editable'] = _can_edit_entry($user, $r); }
    unset($r);
    return ['entries' => $rows, 'totals' => $totals, 'full' => $full];
}
function _wallet_balances(Db $c): array {
    $info = [];
    foreach ($c->all('SELECT wallet, opening, opening_date FROM fin_wallets') as $r) $info[$r['wallet']] = $r;
    $out = [];
    foreach (WALLETS as $w) {
        $o = $info[$w] ?? ['opening' => 0, 'opening_date' => null];
        $since = $o['opening_date'] ?: '0000-00-00';
        $pay = $c->one('SELECT COALESCE(SUM(amount),0) a, COALESCE(SUM(fee),0) f FROM payments WHERE account=? AND substr(paid_at,1,10)>=?', [$w, $since]);
        $ent = [];
        foreach ($c->all('SELECT kind, SUM(amount) s FROM fin_entries WHERE wallet=? AND entry_date>=? GROUP BY kind', [$w, $since]) as $r) $ent[$r['kind']] = $r['s'];
        $t_in = (int)$c->val("SELECT COALESCE(SUM(amount),0) FROM fin_entries WHERE kind='transfer' AND to_wallet=? AND entry_date>=?", [$w, $since]);
        $masuk = $pay['a'] - $pay['f'] + ($ent['income'] ?? 0) + $t_in;
        $keluar = ($ent['expense'] ?? 0) + ($ent['distribution'] ?? 0) + ($ent['transfer'] ?? 0);
        $out[$w] = ['wallet' => $w, 'opening' => $o['opening'], 'opening_date' => $o['opening_date'], 'payments' => $pay['a'], 'fee' => $pay['f'],
            'income' => $ent['income'] ?? 0, 'transfer_in' => $t_in, 'expense' => $ent['expense'] ?? 0, 'distribution' => $ent['distribution'] ?? 0,
            'transfer_out' => $ent['transfer'] ?? 0, 'saldo' => $o['opening'] + $masuk - $keluar];
        // pisahkan: yang bergerak pada bulan berjalan vs saldo bawaan dari bulan-bulan sebelumnya
        $ms = max(substr(today(), 0, 7) . '-01', $since);
        $mp = $c->one('SELECT COALESCE(SUM(amount),0) a, COALESCE(SUM(fee),0) f FROM payments WHERE account=? AND substr(paid_at,1,10)>=?', [$w, $ms]);
        $me = [];
        foreach ($c->all('SELECT kind, SUM(amount) s FROM fin_entries WHERE wallet=? AND entry_date>=? GROUP BY kind', [$w, $ms]) as $r) $me[$r['kind']] = $r['s'];
        $mt = (int)$c->val("SELECT COALESCE(SUM(amount),0) FROM fin_entries WHERE kind='transfer' AND to_wallet=? AND entry_date>=?", [$w, $ms]);
        $m_in = $mp['a'] - $mp['f'] + ($me['income'] ?? 0) + $mt;
        $m_out = ($me['expense'] ?? 0) + ($me['distribution'] ?? 0) + ($me['transfer'] ?? 0);
        $out[$w]['month_in'] = $m_in; $out[$w]['month_out'] = $m_out; $out[$w]['month_net'] = $m_in - $m_out;
        $out[$w]['carry'] = $out[$w]['saldo'] - ($m_in - $m_out);
        if ($w === 'OTA') {
            // uang OTA yang belum cair dikelompokkan menurut bulan check-in pesanannya
            $cm = substr(today(), 0, 7); $sp = ['past' => 0, 'now' => 0, 'next' => 0]; $rows = [];
            $map = ota_map($c);
            if ($map) {
                $ci = [];
                foreach ($c->all('SELECT booking_id, MIN(check_in) d FROM reservations WHERE booking_id IN (' . implode(',', array_map('intval', array_keys($map))) . ') GROUP BY booking_id') as $r) $ci[$r['booking_id']] = substr((string)$r['d'], 0, 10);
                foreach ($map as $bid => $m) if ($m['pending'] > 0) $rows[] = [$ci[$bid] ?? today(), $m['pending']];
                usort($rows, fn($x, $y) => strcmp($x[0], $y[0]));
            }
            // saldo OTA yang sebenarnya adalah patokan. Bila ada transfer manual OTA→rekening yang belum ditandai per pesanan,
            // selisihnya dianggap sudah menutup pesanan dengan check-in paling awal (uang OTA cair setelah check-in).
            $deficit = array_sum(array_column($rows, 1)) - $out[$w]['saldo'];
            $sp['reconciled'] = $deficit > 0 ? $deficit : 0;
            foreach ($rows as [$d, $amt]) {
                if ($deficit > 0) { $cut = min($deficit, $amt); $amt -= $cut; $deficit -= $cut; }
                if ($amt <= 0) continue;
                $mm = substr($d, 0, 7);
                $sp[$mm < $cm ? 'past' : ($mm > $cm ? 'next' : 'now')] += $amt;
            }
            $sp['other'] = $out[$w]['saldo'] - $sp['past'] - $sp['now'] - $sp['next'];
            $out[$w]['ota_split'] = $sp;
        }
    }
    return array_values($out);
}
/** Uang OTA menurut tanggal DICAIRKAN (transfer keluar dari dompet OTA), bukan tanggal pesanan dicatat.
 *  Hasil: [bulan => ['gross'=>, 'fee'=>, 'count'=>]]. Kotor = bersih yang cair + komisi pesanan itu (sebanding bila cair sebagian). */
function _ota_cash_by_month(Db $c): array {
    $out = [];
    $po = (function_exists('ota_ready') && ota_ready($c)) ? array_column($c->all('SELECT entry_id, booking_id FROM ota_payouts'), 'booking_id', 'entry_id') : [];
    foreach ($c->all("SELECT id, amount, substr(entry_date,1,7) m FROM fin_entries WHERE kind='transfer' AND wallet='OTA' ORDER BY entry_date, id") as $e) {
        $bid = $po[$e['id']] ?? null;
        if (!$bid) {   // transfer manual: cocokkan dengan pembayaran OTA yang nilai bersihnya sama
            $row = $c->one("SELECT booking_id FROM payments WHERE account='OTA' AND amount-fee=? ORDER BY paid_at LIMIT 1", [$e['amount']]);
            $bid = $row ? (int)$row['booking_id'] : null;
        }
        $fee = 0;
        if ($bid) {
            $t = $c->one("SELECT COALESCE(SUM(amount),0) a, COALESCE(SUM(fee),0) f FROM payments WHERE booking_id=? AND account='OTA'", [$bid]);
            if ($t && $t['a'] - $t['f'] > 0 && $t['f'] > 0) $fee = (int)round($e['amount'] * $t['f'] / ($t['a'] - $t['f']));
        }
        $o = &$out[$e['m']];
        $o = $o ?? ['gross' => 0, 'fee' => 0, 'count' => 0];
        $o['gross'] += (int)$e['amount'] + $fee; $o['fee'] += $fee; $o['count']++;
        unset($o);
    }
    return $out;
}
function fin_summary(array $q): array {
    $today = today();
    $to_m = _month(qget($q, 'to', '') ?: substr($today, 0, 7));
    if (qget($q, 'from', '') !== '') $from_m = _month(qget($q, 'from', ''));
    else { $all = _months_between('2000-01', $to_m); $from_m = _month($all[count($all) - 12] ?? $all[0]); }
    if ($from_m > $to_m) throw new ApiError(400, 'bulan awal setelah bulan akhir');
    $c = connect();
    $pay = [];
    // pembayaran tamu selain OTA menurut tanggal bayar; uang OTA menurut tanggal cair (sama dengan kalkulator pembagian)
    foreach ($c->all("SELECT substr(paid_at,1,7) m, COALESCE(SUM(amount),0) a FROM payments WHERE account IS NULL OR account<>'OTA' GROUP BY m") as $r) $pay[$r['m']] = [(int)$r['a'], 0];
    foreach (_ota_cash_by_month($c) as $mm => $o) { $pay[$mm] = [($pay[$mm][0] ?? 0) + $o['gross'], ($pay[$mm][1] ?? 0) + $o['fee']]; }
    $ent = [];
    foreach ($c->all("SELECT substr(entry_date,1,7) m, kind, SUM(amount) a FROM fin_entries WHERE kind IN ('income','expense') GROUP BY m, kind") as $r) $ent[$r['m'] . '|' . $r['kind']] = $r['a'];
    $dist = [];
    foreach ($c->all("SELECT COALESCE(e.period, substr(e.entry_date,1,7)) m, k.name n, SUM(e.amount) a FROM fin_entries e
                      JOIN fin_categories k ON k.id=e.category_id WHERE e.kind='distribution' GROUP BY m, n") as $r) $dist[$r['m']][$r['n']] = $r['a'];
    $cats = $c->all("SELECT name, active FROM fin_categories WHERE kind='distribution' ORDER BY sort_order, id");
    $balances = _wallet_balances($c);
    $bks = _booking_rows($c);
    $seen = array_keys($pay);
    foreach (array_keys($ent) as $k) $seen[] = explode('|', $k)[0];
    foreach (array_keys($dist) as $k) $seen[] = (string)$k;
    $seen[] = $to_m;
    $first = min($seen);
    $months = _months_between(max($from_m, $first), $to_m);
    $dist_names = [];
    foreach ($cats as $x) {
        $used = false; foreach ($dist as $d) if (array_key_exists($x['name'], $d)) { $used = true; break; }
        if ($x['active'] || $used) $dist_names[] = $x['name'];
    }
    $rows = [];
    foreach (array_reverse($months) as $m) {
        [$pa, $fee] = $pay[$m] ?? [0, 0];
        $other_in = $ent["$m|income"] ?? 0; $exp = $ent["$m|expense"] ?? 0;
        $d = []; foreach ($dist_names as $n) $d[$n] = $dist[$m][$n] ?? 0;
        $income = $pa + $other_in; $expense = $exp + $fee; $dsum = array_sum($d);
        $carry = dist_carry_in($c, $m);   // cadangan operasional bulan lalu (dari kalkulator pembagian)
        $rows[] = ['month' => $m, 'income' => $income, 'income_bookings' => $pa, 'income_other' => $other_in, 'expense' => $expense, 'expense_manual' => $exp,
            'fee' => $fee, 'profit' => $income - $expense, 'distribution' => obj($d), 'distribution_total' => $dsum, 'carry_in' => $carry, 'left' => $income - $expense - $dsum + $carry];
    }
    $tot = fn($k) => array_sum(array_column($rows, $k));
    $tdist = [];
    foreach ($dist_names as $n) { $s = 0; foreach ($rows as $r) $s += ((array)$r['distribution'])[$n] ?? 0; $tdist[$n] = $s; }
    $upcoming = array_filter($bks, fn($b) => $b['status'] !== 'cancelled' && $b['total_price'] - $b['paid'] > 0 && ($b['check_out'] ?? '') >= $today);
    return ['from' => $months ? $months[0] : $from_m, 'to' => $to_m, 'months' => $rows, 'distribution_names' => $dist_names,
        'totals' => ['income' => $tot('income'), 'expense' => $tot('expense'), 'fee' => $tot('fee'), 'profit' => $tot('profit'),
            'distribution_total' => $tot('distribution_total'), 'left' => $tot('profit') - $tot('distribution_total') + ($rows ? end($rows)['carry_in'] : 0), 'distribution' => obj($tdist)],
        'wallets' => $balances,
        'upcoming' => ['count' => count($upcoming), 'balance' => array_sum(array_map(fn($b) => $b['total_price'] - $b['paid'], $upcoming))]];
}
function fin_month(array $q): array {
    $m = _month(qget($q, 'm', ''), 'bulan');
    $c = connect();
    $acc = $c->all("SELECT COALESCE(account,'') account, COUNT(*) count, SUM(amount) amount, 0 fee FROM payments WHERE substr(paid_at,1,7)=? AND (account IS NULL OR account<>'OTA') GROUP BY account ORDER BY account", [$m]);
    $oc = _ota_cash_by_month($c)[$m] ?? null;      // uang OTA dihitung saat cair
    if ($oc) { $acc[] = ['account' => 'OTA', 'count' => $oc['count'], 'amount' => $oc['gross'], 'fee' => $oc['fee']]; usort($acc, fn($a, $b) => strcmp($a['account'], $b['account'])); }
    $other_in = (int)$c->val("SELECT COALESCE(SUM(amount),0) FROM fin_entries WHERE kind='income' AND substr(entry_date,1,7)=?", [$m]);
    $cats = $c->all("SELECT k.name, SUM(e.amount) amount, COUNT(*) count FROM fin_entries e JOIN fin_categories k ON k.id=e.category_id
                     WHERE e.kind='expense' AND substr(e.entry_date,1,7)=? GROUP BY k.id ORDER BY amount DESC", [$m]);
    $subs = finsub_ready($c) ? $c->all("SELECT k.name AS category, COALESCE(sc.name,'(belum dipilih)') AS name, SUM(e.amount) amount, COUNT(*) count
                     FROM fin_entries e JOIN fin_categories k ON k.id=e.category_id
                     LEFT JOIN fin_entry_sub fs ON fs.entry_id=e.id LEFT JOIN fin_subcats sc ON sc.id=fs.sub_id
                     WHERE e.kind='expense' AND substr(e.entry_date,1,7)=? AND EXISTS (SELECT 1 FROM fin_subcats z WHERE z.category_id=e.category_id)
                     GROUP BY k.id, sc.id ORDER BY k.sort_order, amount DESC", [$m]) : [];
    $wal = $c->all("SELECT wallet, SUM(amount) amount, COUNT(*) count FROM fin_entries WHERE kind='expense' AND substr(entry_date,1,7)=? GROUP BY wallet ORDER BY wallet", [$m]);
    $dist = $c->all("SELECT k.name, SUM(e.amount) amount FROM fin_entries e JOIN fin_categories k ON k.id=e.category_id
                     WHERE e.kind='distribution' AND COALESCE(e.period, substr(e.entry_date,1,7))=? GROUP BY k.id ORDER BY k.sort_order", [$m]);
    $fee = array_sum(array_column($acc, 'fee'));
    $manual = array_sum(array_column($cats, 'amount'));
    $total_exp = $manual + $fee;
    $ota_gross = 0;
    foreach ($acc as $a) if ($a['account'] === 'OTA') $ota_gross += (int)$a['amount'];
    $gross = array_sum(array_column($acc, 'amount')) + $other_in;     // pendapatan kotor (pembayaran tamu + pemasukan lain)
    $net = $gross - $fee;                                              // setelah komisi OTA
    // % kategori dihitung dari pengeluaran operasional saja (komisi OTA dipisah, bukan pengeluaran dompet)
    foreach ($cats as &$x) $x['pct'] = $manual ? pyround(100 * $x['amount'] / $manual, 1) : 0;
    unset($x);
    $wtot = array_sum(array_column($wal, 'amount'));
    foreach ($wal as &$x) $x['pct'] = $wtot ? pyround(100 * $x['amount'] / $wtot, 1) : 0;
    unset($x);
    return ['month' => $m, 'income_by_account' => $acc, 'income_other' => $other_in, 'expense_by_category' => $cats, 'expense_by_sub' => $subs, 'fee' => $fee,
        'fee_pct' => $total_exp ? pyround(100 * $fee / $total_exp, 1) : 0, 'expense_total' => $total_exp, 'expense_manual' => $manual,
        'ota_gross' => $ota_gross, 'fee_pct_ota' => $ota_gross ? pyround(100 * $fee / $ota_gross, 1) : 0,
        'income_gross' => $gross, 'income_net' => $net, 'profit' => $net - $manual,
        'expense_by_wallet' => $wal, 'distribution' => $dist];
}

function finance_route(string $method, array $r, array $q, callable $body, array $user): array {
    $caps = ROLE_CAPS[$user['role']] ?? [];
    $need = function ($cap) use ($caps) { if (!in_array($cap, $caps, true)) throw new ApiError(403, 'Peran Anda tidak diizinkan melakukan ini.', 'forbidden'); };
    $sub = $r[1] ?? '';
    $n = count($r);
    $hasFin = in_array('finance', $caps, true); $hasSpend = in_array('spend', $caps, true);
    if ($method === 'GET') {
        if ($sub === 'meta' && $n === 2) { if (!$hasFin && !$hasSpend) $need('finance'); return [200, fin_meta()]; }
        if ($sub === 'entries' && $n === 2) { if (!$hasFin && !$hasSpend) $need('finance'); return [200, fin_entry_list($q, $user, $hasFin)]; }
        if ($sub === 'summary' && $n === 2) { $need('finance'); return [200, fin_summary($q)]; }
        if ($sub === 'month' && $n === 2) { $need('finance'); return [200, fin_month($q)]; }
        if ($sub === 'dist' && $n === 3 && $r[2] === 'config') { $need('finance'); return [200, dist_config()]; }
        if ($sub === 'dist' && $n === 3 && $r[2] === 'month') { $need('finance'); return [200, dist_calc($q)]; }
    }
    if ($sub === 'dist') {   // pengaturan dan penyimpanan kalkulator pembagian: khusus admin
        $need('manage');
        $a = $r[2] ?? '';
        if ($method === 'POST' && $n === 3 && $a === 'groups') return [201, dist_group_create($body())];
        if ($method === 'PATCH' && $n === 4 && $a === 'groups' && ctype_digit($r[3])) return [200, dist_group_update((int)$r[3], $body())];
        if ($method === 'DELETE' && $n === 4 && $a === 'groups' && ctype_digit($r[3])) return [200, dist_group_delete((int)$r[3])];
        if ($method === 'POST' && $n === 3 && $a === 'capital') return [201, dist_capital_add($body(), $user)];
        if ($method === 'DELETE' && $n === 4 && $a === 'capital' && ctype_digit($r[3])) return [200, dist_capital_delete((int)$r[3])];
        if ($method === 'POST' && $n === 3 && $a === 'rules') return [200, dist_rule_set($body())];
        if ($method === 'DELETE' && $n === 5 && $a === 'rules' && ctype_digit($r[3])) return [200, dist_rule_delete((int)$r[3], _month($r[4]))];
        if ($method === 'POST' && $n === 3 && $a === 'override') return [200, dist_override_set($body())];
        if ($method === 'POST' && $n === 3 && $a === 'month') return [200, dist_month_save($body(), $user)];
    }
    if ($sub === 'entries') {
        $need('spend');
        if ($method === 'POST' && $n === 2) return [201, fin_entry_create($body(), $user)];
        if ($n === 3 && ctype_digit($r[2])) {
            if ($method === 'PATCH') return [200, fin_entry_update((int)$r[2], $body(), $user)];
            if ($method === 'DELETE') return [200, fin_entry_delete((int)$r[2], $user)];
        }
    }
    if ($sub === 'categories') {
        $need('manage');
        if ($method === 'POST' && $n === 2) return [201, fin_category_create($body())];
        if ($method === 'PATCH' && $n === 3 && ctype_digit($r[2])) return [200, fin_category_update((int)$r[2], $body())];
    }
    if ($sub === 'subcategories') {
        $need('manage');
        if ($method === 'POST' && $n === 2) return [201, finsub_create($body())];
        if ($method === 'POST' && $n === 3 && $r[2] === 'autoassign') return [200, finsub_autoassign()];
        if ($method === 'PATCH' && $n === 3 && ctype_digit($r[2])) return [200, finsub_update((int)$r[2], $body())];
    }
    if ($sub === 'wallets' && $method === 'PATCH' && $n === 3) { $need('manage'); return [200, fin_wallet_update($r[2], $body())]; }
    throw new ApiError(404, "endpoint tidak ditemukan: $method /api/" . implode('/', $r));
}
