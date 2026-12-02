<?php
// PMS Lite (PHP) - pesanan, pembayaran, kuota, kelola kamar. Terjemahan dari app.py.

function find_or_create_guest(Db $c, $name, $phone): int {
    $name = str_or_empty($name);
    if ($name === '') throw new ApiError(400, 'nama tamu wajib diisi');
    $phone = str_or_empty($phone) ?: null;
    if ($phone) {
        $row = $c->one('SELECT id FROM guests WHERE phone=?', [$phone]);
        if ($row) { $c->run('UPDATE guests SET name=? WHERE id=?', [$name, $row['id']]); return $row['id']; }
    }
    return $c->run('INSERT INTO guests(name,phone) VALUES(?,?)', [$name, $phone]);
}

function check_status($s) { if (!in_array($s, STATUSES, true)) throw new ApiError(400, 'status tidak valid'); return $s; }
function check_booked_on($v) { if ($v === null || $v === '') return null; parse_date($v); return $v; }
function check_account($v) {
    $v = is_string($v) ? strtoupper(trim($v)) : $v;
    if (!truthy($v)) return null;
    if (!in_array($v, ACCOUNTS, true)) throw new ApiError(400, 'rekening harus salah satu dari: ' . implode(', ', ACCOUNTS));
    return $v;
}
function check_method($v) { if (!in_array($v, METHODS, true)) throw new ApiError(400, 'metode pembayaran tidak valid'); return $v; }
function check_source($s) { if (!in_array($s, SOURCES, true)) throw new ApiError(400, 'sumber tidak valid: ' . var_export($s, true)); return $s; }

function discount_amount_for(int $sub, $dtype, $dvalue): int {
    $v = max(0, (int)(truthy($dvalue) ? $dvalue : 0));
    $amt = $dtype === 'percent' ? intdiv($sub * min($v, 100) + 50, 100) : $v;
    return min($amt, $sub);
}
function recalc_booking(Db $c, $bid): int {
    $rooms = $c->all('SELECT subtotal, status FROM reservations WHERE booking_id=?', [$bid]);
    $live = array_values(array_filter($rooms, fn($r) => $r['status'] !== 'cancelled'));
    $sub = array_sum(array_column($live ?: $rooms, 'subtotal'));
    $b = $c->one('SELECT discount_type, discount_value FROM bookings WHERE id=?', [$bid]);
    $c->run('UPDATE bookings SET discount_amount=? WHERE id=?', [discount_amount_for($sub, $b['discount_type'], $b['discount_value']), $bid]);
    return $sub;
}
function booking_total(Db $c, $bid): int {
    $sub = recalc_booking($c, $bid);
    $extras = (int)$c->val('SELECT COALESCE(SUM(quantity*unit_price),0) FROM booking_items WHERE booking_id=?', [$bid]);
    return $sub - (int)$c->val('SELECT discount_amount FROM bookings WHERE id=?', [$bid]) + $extras;
}
function _clean_items($items): array {
    if (!is_array($items) || ($items && array_keys($items) !== range(0, count($items) - 1))) throw new ApiError(400, 'biaya tambahan harus berupa daftar');
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) throw new ApiError(400, 'data biaya tambahan tidak valid');
        $desc = str_or_empty($it['description'] ?? '');
        $qty = _int(array_key_exists('quantity', $it) ? $it['quantity'] : 1, 'jumlah biaya tambahan', 1);
        $price = _int(array_key_exists('unit_price', $it) ? $it['unit_price'] : 0, 'harga biaya tambahan', 0);
        if ($desc === '') {
            if ($price) throw new ApiError(400, 'keterangan biaya tambahan wajib diisi');
            continue;
        }
        if (mb_strlen($desc) > 120 || $qty > 999 || $price > 1000000000) throw new ApiError(400, 'biaya tambahan: keterangan maksimal 120 huruf, jumlah maksimal 999');
        $out[] = [$it['id'] ?? null, $desc, $qty, $price];
    }
    return $out;
}
function sync_items(Db $c, $bid, $items): void {
    $keep = [];
    foreach (_clean_items($items) as [$iid, $desc, $qty, $price]) {
        if (truthy($iid) && $c->one('SELECT 1 FROM booking_items WHERE id=? AND booking_id=?', [$iid, $bid])) {
            $c->run('UPDATE booking_items SET description=?, quantity=?, unit_price=? WHERE id=?', [$desc, $qty, $price, $iid]);
            $keep[] = pyint($iid);
        } else {
            $keep[] = $c->run('INSERT INTO booking_items(booking_id,description,quantity,unit_price) VALUES(?,?,?,?)', [$bid, $desc, $qty, $price]);
        }
    }
    if ($keep) {
        $ph = implode(',', array_fill(0, count($keep), '?'));
        $c->run("DELETE FROM booking_items WHERE booking_id=? AND id NOT IN ($ph)", array_merge([$bid], $keep));
    } else {
        $c->run('DELETE FROM booking_items WHERE booking_id=?', [$bid]);
    }
}
function sync_rooms(Db $c, $bid): void {
    $c->run('UPDATE reservations SET guest_id=(SELECT guest_id FROM bookings WHERE id=?), source=(SELECT source FROM bookings WHERE id=?),
             booked_on=(SELECT booked_on FROM bookings WHERE id=?) WHERE booking_id=?', [$bid, $bid, $bid, $bid]);
}
function _room_conflict(IntegrityErr $e, $code): void {
    $msg = $e->getMessage();
    if (strpos($msg, 'conflict') === 0) { $p = explode(': ', $msg, 2); throw new ApiError(409, "Unit $code: " . ($p[1] ?? $msg)); }
    throw new ApiError(400, $msg);
}
function _add_room(Db $c, $bid, $gid, $source, $booked_on, $ro, $status, $force): int {
    if (!is_array($ro)) throw new ApiError(400, 'data kamar tidak valid');
    $unit = $c->one('SELECT id, code, room_type_id FROM units WHERE id=?', [$ro['unit_id'] ?? null]);
    if (!$unit) throw new ApiError(404, 'unit tidak ditemukan');
    $ci = $ro['check_in'] ?? null; $co = $ro['check_out'] ?? null;
    parse_date($ci); parse_date($co);
    $st = check_status(truthy($ro['status'] ?? null) ? $ro['status'] : $status);
    if ($st !== 'cancelled' && !truthy($force)) check_inventory($c, $unit['room_type_id'], $ci, $co);
    $sub = $ro['subtotal'] ?? null;
    if ($sub === null) $sub = quote($c, $unit['room_type_id'], $ci, $co, !in_array($source, OTA_SOURCES, true))['total'];
    $sub = _int($sub, 'subtotal', 0);
    try {
        return $c->run('INSERT INTO reservations(guest_id,unit_id,check_in,check_out,status,adults,children,source,subtotal,total_price,booked_on,booking_id)
                        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            [$gid, $unit['id'], $ci, $co, $st, _int(array_key_exists('adults', $ro) ? $ro['adults'] : 1, 'jumlah tamu', 1),
             _int(array_key_exists('children', $ro) ? $ro['children'] : 0, 'jumlah anak', 0), $source, $sub, $sub, $booked_on, $bid]);
    } catch (IntegrityErr $e) { _room_conflict($e, $unit['code']); }
}
function _update_room(Db $c, $bid, $rid, $ro, $force): void {
    $cur = $c->one('SELECT * FROM reservations WHERE id=? AND booking_id=?', [$rid, $bid]);
    if (!$cur) throw new ApiError(404, 'kamar tidak ditemukan pada pesanan ini');
    $new = [];
    foreach (['unit_id', 'check_in', 'check_out', 'adults', 'children', 'status'] as $k) $new[$k] = array_key_exists($k, $ro) ? $ro[$k] : $cur[$k];
    check_status($new['status']);
    parse_date($new['check_in']); parse_date($new['check_out']);
    $unit = $c->one('SELECT id, code, room_type_id FROM units WHERE id=?', [$new['unit_id']]);
    if (!$unit) throw new ApiError(404, 'unit tidak ditemukan');
    $changed = false;
    foreach (['unit_id', 'check_in', 'check_out'] as $k) if ($new[$k] != $cur[$k]) $changed = true;
    if (($changed || ($cur['status'] === 'cancelled' && $new['status'] !== 'cancelled')) && $new['status'] !== 'cancelled' && !truthy($force))
        check_inventory($c, $unit['room_type_id'], $new['check_in'], $new['check_out'], $rid);
    if (array_key_exists('subtotal', $ro)) $sub = _int($ro['subtotal'], 'subtotal', 0);
    elseif ($changed) {
        $src = $c->val('SELECT source FROM bookings WHERE id=?', [$bid]);
        $sub = quote($c, $unit['room_type_id'], $new['check_in'], $new['check_out'], !in_array($src, OTA_SOURCES, true))['total'];
    }
    else $sub = $cur['subtotal'];
    try {
        $c->run('UPDATE reservations SET unit_id=?, check_in=?, check_out=?, adults=?, children=?, status=?, subtotal=?, total_price=? WHERE id=?',
            [$new['unit_id'], $new['check_in'], $new['check_out'], _int($new['adults'], 'jumlah tamu', 1), _int($new['children'], 'jumlah anak', 0), $new['status'], $sub, $sub, $rid]);
    } catch (IntegrityErr $e) { _room_conflict($e, $unit['code']); }
}
function create_booking_tx(Db $c, array $b): array {
    $rooms = $b['rooms'] ?? null;
    if (!is_array($rooms) || !$rooms) throw new ApiError(400, 'pesanan harus berisi minimal satu kamar');
    $source = check_source(array_key_exists('source', $b) ? $b['source'] : 'direct');
    $status = check_status(array_key_exists('status', $b) ? $b['status'] : 'confirmed');
    $booked_on = check_booked_on($b['booked_on'] ?? null) ?: today();
    $gid = find_or_create_guest($c, $b['guest_name'] ?? null, $b['phone'] ?? null);
    $bid = $c->run('INSERT INTO bookings(guest_id,source,booked_on,notes) VALUES(?,?,?,?)', [$gid, $source, $booked_on, $b['notes'] ?? null]);
    foreach ($rooms as $ro) _add_room($c, $bid, $gid, $source, $booked_on, $ro, $status, $b['force'] ?? null);
    $sub = recalc_booking($c, $bid);
    [$dtype, $dval, $damt, $total] = apply_discount($sub, array_key_exists('discount_type', $b) ? $b['discount_type'] : 'amount', array_key_exists('discount_value', $b) ? $b['discount_value'] : 0);
    $c->run('UPDATE bookings SET discount_type=?, discount_value=?, discount_amount=? WHERE id=?', [$dtype, $dval, $damt, $bid]);
    if (array_key_exists('items', $b)) sync_items($c, $bid, $b['items']);
    $total = booking_total($c, $bid);
    if (truthy($b['deposit'] ?? null)) {
        insert_payment($c, $bid, ['amount' => $b['deposit'], 'method' => array_key_exists('method', $b) ? $b['method'] : 'transfer',
            'account' => $b['account'] ?? null, 'note' => 'deposit', 'paid_on' => $b['paid_on'] ?? null, 'fee' => $b['fee'] ?? null]);
    }
    return ['id' => $bid, 'subtotal' => $sub, 'discount_amount' => $damt, 'total_price' => $total];
}
function create_booking(array $b): array { return run_write(fn($c) => create_booking_tx($c, $b)); }

function update_booking($bid, array $b): array {
    return run_write(function (Db $c) use ($bid, $b) {
        $cur = $c->one('SELECT * FROM bookings WHERE id=?', [$bid]);
        if (!$cur) throw new ApiError(404, 'pesanan tidak ditemukan');
        $before = _booking_rows($c, [(int)$bid])[0] ?? null;   // untuk notifikasi perubahan pesanan
        $force = $b['force'] ?? null;
        $source = array_key_exists('source', $b) ? check_source($b['source']) : $cur['source'];
        $booked_on = array_key_exists('booked_on', $b) ? (check_booked_on($b['booked_on']) ?: $cur['booked_on']) : $cur['booked_on'];
        $gid = $cur['guest_id'];
        if (array_key_exists('guest_name', $b) || array_key_exists('phone', $b)) {
            $g = $c->one('SELECT name, phone FROM guests WHERE id=?', [$gid]);
            $name = str_or_empty(array_key_exists('guest_name', $b) ? $b['guest_name'] : $g['name']);
            $phone = str_or_empty(array_key_exists('phone', $b) ? $b['phone'] : $g['phone']) ?: null;
            if ($name === '') throw new ApiError(400, 'nama tamu wajib diisi');
            if ($name !== $g['name'] || $phone !== $g['phone']) {
                if ((int)$c->val('SELECT COUNT(*) FROM bookings WHERE guest_id=?', [$gid]) === 1) $c->run('UPDATE guests SET name=?, phone=? WHERE id=?', [$name, $phone, $gid]);
                else $gid = find_or_create_guest($c, $name, $phone);
            }
        }
        $c->run('UPDATE bookings SET guest_id=?, source=?, booked_on=?, notes=? WHERE id=?', [$gid, $source, $booked_on, array_key_exists('notes', $b) ? $b['notes'] : $cur['notes'], $bid]);
        $rooms = $c->all('SELECT id, status FROM reservations WHERE booking_id=? ORDER BY id', [$bid]);
        sync_rooms($c, $bid);
        if (array_key_exists('status', $b)) {
            $st = check_status($b['status']);
            $all_cancelled = true;
            foreach ($rooms as $r) if ($r['status'] !== 'cancelled') $all_cancelled = false;
            foreach ($rooms as $r) {
                if ($r['status'] === 'cancelled' && $all_cancelled && $st !== 'cancelled') {
                    if ($c->one("SELECT 1 FROM reservations a JOIN reservations o ON o.booking_id=a.booking_id AND o.id<>a.id
                                 AND o.unit_id=a.unit_id AND o.check_in<a.check_out AND o.check_out>a.check_in
                                 AND (o.status<>'cancelled' OR o.id>a.id) WHERE a.id=?", [$r['id']])) continue;
                }
                if ($r['status'] !== 'cancelled' || ($all_cancelled && $st !== 'cancelled')) _update_room($c, $bid, $r['id'], ['status' => $st], $force);
            }
        }
        $base_status = $b['status'] ?? null;
        if (!truthy($base_status)) {
            $live = [];
            foreach ($c->all('SELECT status FROM reservations WHERE booking_id=?', [$bid]) as $r) if ($r['status'] !== 'cancelled') $live[] = $r['status'];
            $base_status = 'confirmed';
            foreach (LIVE_ORDER as $s) if (in_array($s, $live, true)) { $base_status = $s; break; }
        }
        foreach (($b['rooms'] ?? null) ?: [] as $ro) {
            if (!is_array($ro)) throw new ApiError(400, 'data kamar tidak valid');
            if (truthy($ro['id'] ?? null)) _update_room($c, $bid, pyint($ro['id']), $ro, $force);
            else _add_room($c, $bid, $gid, $source, $booked_on, $ro, $base_status, $force);
        }
        sync_rooms($c, $bid);
        $sub = recalc_booking($c, $bid);
        if (array_key_exists('discount_type', $b) || array_key_exists('discount_value', $b)) {
            [$dtype, $dval, $damt] = apply_discount($sub, array_key_exists('discount_type', $b) ? $b['discount_type'] : $cur['discount_type'],
                array_key_exists('discount_value', $b) ? $b['discount_value'] : $cur['discount_value']);
            $c->run('UPDATE bookings SET discount_type=?, discount_value=?, discount_amount=? WHERE id=?', [$dtype, $dval, $damt, $bid]);
        }
        if (array_key_exists('items', $b)) sync_items($c, $bid, $b['items']);
        online_sync($c, $bid);
        $after = _booking_rows($c, [(int)$bid])[0] ?? null;
        $GLOBALS['PMS_CHANGE_NOTE'] = ($before && $after) ? booking_change_summary($before, $after) : null;
        return ['id' => (int)$bid, 'total_price' => booking_total($c, $bid)];
    });
}
// Ringkasan perubahan jadwal/kamar untuk notifikasi. null bila tidak ada yang perlu diberi tahu (mis. hanya status check-in/out atau catatan).
function booking_change_summary(array $before, array $after): ?array {
    $name = $after['guest_name'];
    if ($before['status'] !== 'cancelled' && $after['status'] === 'cancelled')
        return ['title' => 'Pesanan dibatalkan: ' . $name, 'body' => implode(' · ', array_filter([$before['units'], _tgl_short($before['check_in']) . ' - ' . _tgl_short($before['check_out'])], 'strlen'))];
    if ($before['status'] === 'cancelled' && $after['status'] !== 'cancelled')
        return ['title' => 'Pesanan aktif kembali: ' . $name, 'body' => implode(' · ', array_filter([$after['units'], _tgl_short($after['check_in']) . ' - ' . _tgl_short($after['check_out'])], 'strlen'))];
    $live = fn(array $b) => array_column(array_filter($b['rooms'], fn($r) => $r['status'] !== 'cancelled'), null, 'id');
    $bl = $live($before); $al = $live($after);
    $span = fn(array $r) => _tgl_short($r['check_in']) . ' - ' . _tgl_short($r['check_out']);
    $lines = [];
    foreach ($al as $id => $r) {
        if (!isset($bl[$id])) { $lines[] = "tambah kamar {$r['unit_code']} (" . $span($r) . ')'; continue; }
        $o = $bl[$id];
        if ($o['unit_code'] !== $r['unit_code'] || $o['check_in'] !== $r['check_in'] || $o['check_out'] !== $r['check_out']) {
            $lines[] = ($o['unit_code'] === $r['unit_code'] ? $r['unit_code'] : "{$o['unit_code']} → {$r['unit_code']}") . ': ' . $span($o) . ' → ' . $span($r);
        }
    }
    foreach ($bl as $id => $r) if (!isset($al[$id])) $lines[] = "kamar {$r['unit_code']} dikurangi";
    if (!$lines) return null;
    return ['title' => 'Pesanan diubah: ' . $name, 'body' => implode(' · ', $lines) . ' · total ' . _rp($after['total_price'])];
}
function cancel_booking($bid): array { return update_booking($bid, ['status' => 'cancelled']); }

// ---------- pembayaran ----------
function _check_fee($v, int $amount, $account): int {
    $fee = _int($v, 'potongan OTA', 0, false) ?: 0;
    if ($fee && $account !== 'OTA') throw new ApiError(400, 'potongan hanya untuk pembayaran ke rekening OTA');
    if ($fee && ($amount <= 0 || $fee > $amount)) throw new ApiError(400, 'potongan OTA tidak boleh lebih besar dari jumlah pembayaran');
    return $fee;
}
function insert_payment(Db $c, $bid, array $b): int {
    try { $amount = pyint(array_key_exists('amount', $b) ? $b['amount'] : 0); } catch (PyValueError $e) { throw new ApiError(400, 'jumlah pembayaran harus angka'); }
    if ($amount === 0) throw new ApiError(400, 'jumlah pembayaran tidak boleh 0');
    $paid_on = check_booked_on($b['paid_on'] ?? null) ?: today();
    $account = check_account($b['account'] ?? null);
    $fee = _check_fee($b['fee'] ?? null, $amount, $account);
    return $c->run('INSERT INTO payments(booking_id,amount,method,account,note,paid_at,fee) VALUES(?,?,?,?,?,?,?)',
        [$bid, $amount, check_method(array_key_exists('method', $b) ? $b['method'] : 'transfer'), $account, $b['note'] ?? null, "$paid_on " . now_hms(), $fee]);
}
// Pesanan tentatif otomatis menjadi terkonfirmasi begitu pembayaran (DP) pertama dicatat.
// Pesanan online yang masih menunggu DP memakai aturan DP-nya sendiri (online_sync), jadi dilewati di sini.
function confirm_on_payment(Db $c, $bid): void {
    if (function_exists('online_ready') && online_ready($c) && $c->val("SELECT 1 FROM online_bookings WHERE booking_id=? AND state='pending'", [$bid])) return;
    if ((int)$c->val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id=?', [$bid]) <= 0) return;
    $c->run("UPDATE reservations SET status='confirmed' WHERE booking_id=? AND status='tentative'", [$bid]);
}
function add_payment($bid, array $b): array {
    return run_write(function (Db $c) use ($bid, $b) {
        if (!$c->one('SELECT 1 FROM bookings WHERE id=?', [$bid])) throw new ApiError(404, 'pesanan tidak ditemukan');
        $id = insert_payment($c, $bid, $b);
        online_sync($c, $bid);
        confirm_on_payment($c, $bid);
        return ['id' => $id];
    });
}
function update_payment($pid, array $b): array {
    return run_write(function (Db $c) use ($pid, $b) {
        $cur = $c->one('SELECT * FROM payments WHERE id=?', [$pid]);
        if (!$cur) throw new ApiError(404, 'pembayaran tidak ditemukan');
        $method = check_method(array_key_exists('method', $b) ? $b['method'] : $cur['method']);
        $account = array_key_exists('account', $b) ? check_account($b['account']) : $cur['account'];
        $amount = $cur['amount'];
        if (array_key_exists('amount', $b)) {
            try { $amount = pyint($b['amount']); } catch (PyValueError $e) { throw new ApiError(400, 'jumlah pembayaran harus angka'); }
            if ($amount === 0) throw new ApiError(400, 'jumlah pembayaran tidak boleh 0');
        }
        $paid_at = $cur['paid_at'];
        if (array_key_exists('paid_on', $b) && check_booked_on($b['paid_on'])) $paid_at = $b['paid_on'] . ' ' . (substr($paid_at, 11, 8) ?: '12:00:00');
        $fee = array_key_exists('fee', $b) ? _check_fee($b['fee'], $amount, $account)
            : (($account === 'OTA' && $cur['fee'] >= 0 && $cur['fee'] <= max($amount, 0)) ? $cur['fee'] : 0);
        $c->run('UPDATE payments SET amount=?, method=?, account=?, note=?, paid_at=?, fee=? WHERE id=?',
            [$amount, $method, $account, array_key_exists('note', $b) ? $b['note'] : $cur['note'], $paid_at, $fee, $pid]);
        online_sync($c, $cur['booking_id']);
        return ['id' => (int)$pid];
    });
}
function delete_payment($pid): array {
    return run_write(function (Db $c) use ($pid) {
        $bid = $c->val('SELECT booking_id FROM payments WHERE id=?', [$pid]);
        $n = $c->n('DELETE FROM payments WHERE id=?', [$pid]);
        if ($bid) online_sync($c, $bid);
        return ['deleted' => $n];
    });
}

// ---------- daftar pesanan ----------
function pay_status($total, $paid, $ota_paid): array {
    if ($paid >= $total && $paid > 0) return $ota_paid >= $total ? ['ota', 'OTA'] : ['lunas', 'LUNAS'];
    if ($paid > 0) return ['dp', 'DP ' . _rp($paid)];
    if ($total == 0) return ['lunas', 'LUNAS'];
    return ['belum', 'Belum bayar'];
}
function _nights($ci, $co): int { return d_diff(parse_date($co), parse_date($ci)); }

function _booking_rows(Db $c, ?array $ids = null): array {
    if ($ids !== null && !$ids) return [];
    $ph = $ids !== null ? implode(',', array_fill(0, count($ids), '?')) : '';
    $where_b = $ids !== null ? "WHERE b.id IN ($ph)" : '';
    $where_r = $ids !== null ? "WHERE r.booking_id IN ($ph)" : '';
    $where_p = $ids !== null ? "WHERE booking_id IN ($ph)" : '';
    $args = $ids !== null ? array_values($ids) : [];
    $bks = $c->all("SELECT b.id, b.guest_id, b.source, b.booked_on, b.notes, b.discount_type, b.discount_value,
            b.discount_amount, b.created_at, g.name AS guest_name, g.phone, g.email
            FROM bookings b JOIN guests g ON g.id=b.guest_id $where_b ORDER BY b.id", $args);
    $rooms = [];
    foreach ($c->all("SELECT r.id, r.booking_id, r.unit_id, r.check_in, r.check_out, r.status, r.adults, r.children, r.subtotal,
            u.code AS unit_code, t.id AS room_type_id, t.name AS room_type
            FROM reservations r JOIN units u ON u.id=r.unit_id JOIN room_types t ON t.id=u.room_type_id $where_r
            ORDER BY r.check_in, u.code, r.id", $args) as $d) {
        $d['nights'] = _nights($d['check_in'], $d['check_out']);
        $rooms[$d['booking_id']][] = $d;
    }
    $items = [];
    foreach ($c->all("SELECT id, booking_id, description, quantity, unit_price FROM booking_items $where_p ORDER BY id", $args) as $d) {
        $d['total'] = $d['quantity'] * $d['unit_price'];
        $items[$d['booking_id']][] = $d;
    }
    $paid = [];
    foreach ($c->all("SELECT booking_id, SUM(amount) AS paid, SUM(CASE WHEN method='ota' OR account='OTA' THEN amount ELSE 0 END) AS ota
            FROM payments $where_p GROUP BY booking_id", $args) as $r) $paid[$r['booking_id']] = [(int)$r['paid'], (int)$r['ota']];
    $accs = [];
    $acc_where = $ids !== null ? "WHERE account IS NOT NULL AND booking_id IN ($ph)" : 'WHERE account IS NOT NULL';
    foreach ($c->all("SELECT DISTINCT booking_id, account FROM payments $acc_where ORDER BY account", $args) as $r) $accs[$r['booking_id']][] = $r['account'];
    $otm = ota_map($c, $ids);
    $onl = [];
    if (online_ready($c)) foreach ($c->all("SELECT booking_id, state, dp_amount, hold_expires_at, guests FROM online_bookings" . ($ids !== null ? " WHERE booking_id IN ($ph)" : ''), $args) as $r)
        $onl[$r['booking_id']] = ['state' => $r['state'], 'dp_amount' => (int)$r['dp_amount'], 'hold_expires_at' => gmdate('c', strtotime($r['hold_expires_at'] . ' UTC')), 'guests' => (int)$r['guests']];
    foreach ($bks as &$b) {
        $rs = $rooms[$b['id']] ?? [];
        $live = array_values(array_filter($rs, fn($r) => $r['status'] !== 'cancelled'));
        $basis = $live ?: $rs;
        $sub = array_sum(array_column($basis, 'subtotal'));
        $amt = min($b['discount_amount'], $sub);
        $sts = array_column($live, 'status');
        $b['status'] = 'cancelled';
        if ($live) { $b['status'] = 'confirmed'; foreach (LIVE_ORDER as $s) if (in_array($s, $sts, true)) { $b['status'] = $s; break; } }
        $b['rooms'] = $rs;
        $b['room_count'] = count($live);
        $b['units'] = implode(', ', array_values(array_unique(array_column($basis, 'unit_code'))));
        $b['room_types'] = implode(', ', array_values(array_unique(array_column($basis, 'room_type'))));
        $b['check_in'] = $basis ? min(array_column($basis, 'check_in')) : null;
        $b['check_out'] = $basis ? max(array_column($basis, 'check_out')) : null;
        $b['nights'] = array_sum(array_column($basis, 'nights'));
        $b['adults'] = array_sum(array_column($basis, 'adults'));
        $b['items'] = $items[$b['id']] ?? [];
        $b['extras_total'] = array_sum(array_column($b['items'], 'total'));
        $b['subtotal'] = $sub; $b['discount_amount'] = $amt;
        $b['total_price'] = $sub - $amt + $b['extras_total'];
        [$b['paid'], $ota] = $paid[$b['id']] ?? [0, 0];
        [$b['pay_status'], $b['pay_label']] = pay_status($b['total_price'], $b['paid'], $ota);
        $b['accounts'] = $accs[$b['id']] ?? [];
        $b['online'] = $onl[$b['id']] ?? null;
        $b['ota'] = $otm[$b['id']] ?? null;
    }
    unset($b);
    return $bks;
}

function list_bookings(array $q): array {
    $g = fn($k) => trim(qget($q, $k, ''));
    $dtype = $g('date_type') ?: 'check_in';
    if (!in_array($dtype, ['check_in', 'check_out', 'booked_on'], true)) throw new ApiError(400, 'date_type tidak valid');
    $frm = $g('from'); $to = $g('to');
    foreach ([$frm, $to] as $x) if ($x !== '') parse_date($x);
    if ($g('status') !== '' && !in_array($g('status'), STATUSES, true)) throw new ApiError(400, 'status tidak valid');
    if ($g('source') !== '') check_source($g('source'));
    $acc = $g('account') !== '' ? check_account($g('account')) : null;
    if ($g('pay') !== '' && !in_array($g('pay'), ['ota', 'dp', 'lunas', 'belum'], true)) throw new ApiError(400, 'pay tidak valid');
    $date_ok = function ($b) use ($frm, $to, $dtype) {
        if ($frm === '' && $to === '') return true;
        if ($dtype === 'booked_on') $vals = [$b['booked_on']];
        else {
            $rs = $b['status'] === 'cancelled' ? $b['rooms'] : array_filter($b['rooms'], fn($r) => $r['status'] !== 'cancelled');
            $vals = array_map(fn($r) => $r[$dtype], $rs);
        }
        foreach ($vals as $v) if (($frm === '' || $v >= $frm) && ($to === '' || $v <= $to)) return true;
        return false;
    };
    $c = connect();
    $rows = _booking_rows($c);
    $term = mb_strtolower($g('search'));
    $out = [];
    foreach ($rows as $b) {
        if ($g('guest_id') !== '' && (string)$b['guest_id'] !== $g('guest_id')) continue;
        if ($g('status') !== '' && $b['status'] !== $g('status')) continue;
        if ($g('source') !== '' && $b['source'] !== $g('source')) continue;
        if ($acc && !in_array($acc, $b['accounts'], true)) continue;
        if ($g('pay') !== '' && $b['pay_status'] !== $g('pay')) continue;
        if (!$date_ok($b)) continue;
        if ($term !== '' && strpos(mb_strtolower(implode(' ', [$b['guest_name'], $b['phone'] ?? '', $b['units'], $b['room_types']])), $term) === false) continue;
        $out[] = $b;
    }
    usort($out, function ($a, $b) { $x = ($b['check_in'] ?? '') <=> ($a['check_in'] ?? ''); return $x ?: ($b['id'] <=> $a['id']); });
    $live = array_filter($out, fn($b) => $b['status'] !== 'cancelled');
    return ['bookings' => $out, 'accounts' => ACCOUNTS,
        'summary' => ['count' => count($out), 'nights' => array_sum(array_column($live, 'nights')),
            'total' => array_sum(array_column($live, 'total_price')), 'paid' => array_sum(array_column($live, 'paid'))]];
}
function get_booking($bid): array {
    $c = connect();
    $rows = _booking_rows($c, [$bid]);
    if (!$rows) throw new ApiError(404, 'pesanan tidak ditemukan');
    $rows[0]['payments'] = $c->all('SELECT id, amount, method, account, note, paid_at, fee FROM payments WHERE booking_id=? ORDER BY id', [$bid]);
    return $rows[0];
}
function guest_list(array $q): array {
    $term = mb_strtolower(trim(qget($q, 'search', '')));
    $c = connect();
    $bks = _booking_rows($c);
    $guests = [];
    foreach ($c->all('SELECT id, name, phone, email FROM guests') as $r) $guests[$r['id']] = $r;
    $stats = [];
    foreach ($bks as $b) {
        if (!isset($stats[$b['guest_id']])) $stats[$b['guest_id']] = array_merge($guests[$b['guest_id']], ['bookings' => 0, 'nights' => 0, 'total' => 0, 'paid' => 0, 'last_stay' => null, 'last_booking_id' => 0]);
        $s = &$stats[$b['guest_id']];
        $s['last_booking_id'] = max($s['last_booking_id'], $b['id']);
        if ($b['status'] === 'cancelled') { unset($s); continue; }
        $s['bookings']++; $s['nights'] += $b['nights']; $s['total'] += $b['total_price']; $s['paid'] += $b['paid'];
        $ls = max($s['last_stay'] ?? '', $b['check_out'] ?? '');
        $s['last_stay'] = $ls !== '' ? $ls : null;
        unset($s);
    }
    $out = array_values(array_filter($stats, fn($s) => $term === '' || strpos(mb_strtolower($s['name'] . ' ' . ($s['phone'] ?? '') . ' ' . ($s['email'] ?? '')), $term) !== false));
    usort($out, function ($a, $b) { $x = ($b['last_stay'] ?? '') <=> ($a['last_stay'] ?? ''); return $x ?: ($b['id'] <=> $a['id']); });
    return ['guests' => $out];
}
function create_block(array $b): array {
    parse_date($b['start_date'] ?? null); parse_date($b['end_date'] ?? null);
    return run_write(fn($c) => ['id' => $c->run('INSERT INTO blocks(unit_id,start_date,end_date,reason) VALUES(?,?,?,?)', [$b['unit_id'] ?? null, $b['start_date'], $b['end_date'], $b['reason'] ?? null])]);
}
function delete_block($bid): array { return run_write(fn($c) => ['deleted' => $c->n('DELETE FROM blocks WHERE id=?', [$bid])]); }
function search_guests(array $q): array {
    $term = '%' . qget($q, 'q', '') . '%';
    return connect()->all('SELECT id,name,phone FROM guests WHERE name LIKE ? OR phone LIKE ? ORDER BY name LIMIT 8', [$term, $term]);
}

// ---------- kuota / tutup jual ----------
function active_units(Db $c, $type_id): int { return (int)$c->val('SELECT COUNT(*) FROM units WHERE room_type_id=? AND active=1', [$type_id]); }
function used_on(Db $c, $type_id, string $iso, $exclude_id = 0): int {
    return (int)$c->val("SELECT (SELECT COUNT(*) FROM reservations r JOIN units u ON u.id=r.unit_id
                WHERE u.room_type_id=? AND r.status<>'cancelled' AND r.id<>? AND r.check_in<=? AND r.check_out>?)
             + (SELECT COUNT(*) FROM blocks b JOIN units u ON u.id=b.unit_id
                WHERE u.room_type_id=? AND b.start_date<=? AND b.end_date>?)", [$type_id, $exclude_id, $iso, $iso, $type_id, $iso, $iso]);
}
function check_inventory(Db $c, $type_id, $check_in, $check_out, $exclude_id = 0): void {
    $n_units = active_units($c, $type_id);
    $inv = [];
    foreach ($c->all('SELECT date, rooms_to_sell, closed FROM inventory_overrides WHERE room_type_id=? AND date>=? AND date<?', [$type_id, $check_in, $check_out]) as $r) $inv[$r['date']] = $r;
    $cur = parse_date($check_in); $end = parse_date($check_out);
    while ($cur < $end) {
        $o = $inv[$cur] ?? null;
        if ($o && $o['closed']) throw new ApiError(409, "tutup: tipe kamar ini ditutup untuk dijual pada $cur", 'quota');
        $cap = (!$o || $o['rooms_to_sell'] === null) ? $n_units : min($o['rooms_to_sell'], $n_units);
        $used = used_on($c, $type_id, $cur, $exclude_id);
        if ($used + 1 > $cap) throw new ApiError(409, "kuota: kamar yang dijual pada $cur sudah penuh ($used/$cap)", 'quota');
        $cur = d_add($cur, 1);
    }
}

// ---------- bulk edit ----------
function bulk_edit(array $b): array {
    try { $ids = array_map('pyint', ($b['room_type_ids'] ?? null) ?: []); } catch (PyValueError $e) { throw new ApiError(400, 'tipe kamar tidak valid'); }
    if (!$ids) throw new ApiError(400, 'pilih minimal satu tipe kamar');
    $f = parse_date($b['from'] ?? null); $t = parse_date($b['to'] ?? null);
    if ($t < $f) throw new ApiError(400, 'tanggal akhir harus sama atau setelah tanggal awal');
    if (d_diff($t, $f) > 730) throw new ApiError(400, 'rentang maksimal 2 tahun');
    try { $wd = array_values(array_unique(array_map('pyint', array_key_exists('weekdays', $b) ? (array)$b['weekdays'] : range(0, 6)))); }
    catch (PyValueError $e) { throw new ApiError(400, 'pilih minimal satu hari dalam seminggu'); }
    if (!$wd || array_diff($wd, range(0, 6))) throw new ApiError(400, 'pilih minimal satu hari dalam seminggu');
    $rts = $b['rooms_to_sell'] ?? null; $closed = $b['closed'] ?? null; $price = $b['price'] ?? null;
    if ($rts === null && $closed === null && $price === null) throw new ApiError(400, 'tidak ada perubahan yang dikirim');
    if ($rts !== null && (!is_int($rts) || $rts < 0)) throw new ApiError(400, 'rooms_to_sell harus bilangan bulat >= 0');
    if ($price !== null) {
        if (!is_array($price)) throw new ApiError(400, 'mode harga: set | percent | reset');
        $mode = $price['mode'] ?? null;
        if (!in_array($mode, ['set', 'percent', 'reset'], true)) throw new ApiError(400, 'mode harga: set | percent | reset');
        if ($mode !== 'reset') {
            try { $val = pyfloat($price['value'] ?? null); } catch (PyValueError $e) { throw new ApiError(400, 'nilai harga tidak valid'); }
            if ($mode === 'set' && $val < 0) throw new ApiError(400, 'harga tidak boleh negatif');
            if ($mode === 'percent' && !($val >= -90 && $val <= 500)) throw new ApiError(400, 'persentase harus antara -90 dan 500');
        }
    }
    $dates = [];
    for ($i = 0, $n = d_diff($t, $f); $i <= $n; $i++) { $d = d_add($f, $i); if (in_array(d_wd($d), $wd, true)) $dates[] = $d; }
    if (!$dates) throw new ApiError(400, 'tidak ada tanggal yang cocok dengan hari yang dipilih');
    return run_write(function (Db $c) use ($ids, $dates, $rts, $closed, $price) {
        $warnings = [];
        foreach ($ids as $tid) {
            $tr = $c->one('SELECT * FROM room_types WHERE id=? AND active=1', [$tid]);
            if (!$tr) throw new ApiError(404, "tipe kamar $tid tidak ditemukan");
            $n_units = active_units($c, $tid);
            if ($rts !== null && $rts > $n_units) throw new ApiError(400, "{$tr['name']}: hanya punya $n_units unit aktif, tidak bisa menjual $rts. Tambah unit dulu di Kelola kamar.");
            $over = [];
            foreach ($c->all('SELECT date, price FROM rate_overrides WHERE room_type_id=? AND date>=? AND date<=?', [$tid, $dates[0], end($dates)]) as $r) $over[$r['date']] = $r['price'];
            foreach ($dates as $iso) {
                if ($rts !== null) {
                    $c->run('INSERT INTO inventory_overrides(room_type_id,date,rooms_to_sell) VALUES(?,?,?)
                             ON CONFLICT(room_type_id,date) DO UPDATE SET rooms_to_sell=excluded.rooms_to_sell', [$tid, $iso, $rts == $n_units ? null : $rts]);
                    $booked = used_on($c, $tid, $iso);
                    if ($booked > $rts && count($warnings) < 6) $warnings[] = "{$tr['name']} $iso: sudah ada $booked pesanan/blokir, melebihi kuota $rts";
                }
                if ($closed !== null) {
                    $c->run('INSERT INTO inventory_overrides(room_type_id,date,closed) VALUES(?,?,?)
                             ON CONFLICT(room_type_id,date) DO UPDATE SET closed=excluded.closed', [$tid, $iso, truthy($closed) ? 1 : 0]);
                }
                if ($price !== null) {
                    if ($price['mode'] === 'reset') { $c->run('DELETE FROM rate_overrides WHERE room_type_id=? AND date=?', [$tid, $iso]); continue; }
                    if ($price['mode'] === 'set') $new = (int)pyfloat($price['value']);
                    else $new = (int)pyround(rate_for_day($tr, $over, $iso) * (1 + pyfloat($price['value']) / 100), -3);
                    $c->run('INSERT INTO rate_overrides(room_type_id,date,price) VALUES(?,?,?)
                             ON CONFLICT(room_type_id,date) DO UPDATE SET price=excluded.price', [$tid, $iso, max(0, $new)]);
                }
            }
            $c->run('DELETE FROM inventory_overrides WHERE room_type_id=? AND rooms_to_sell IS NULL AND closed=0', [$tid]);
        }
        return ['dates' => count($dates), 'room_types' => count($ids), 'warnings' => $warnings];
    });
}

// ---------- kelola tipe kamar & unit ----------
function _auto_units(Db $c, array $t, int $count): array {
    $last = $c->one("SELECT code FROM units WHERE room_type_id=? AND code LIKE '%-%' ORDER BY id DESC LIMIT 1", [$t['id']]);
    if ($last) {
        $pre = substr($last['code'], 0, strrpos($last['code'], '-'));
        $prefix = explode('~', $pre)[0];
    } else {
        $prefix = '';
        foreach (preg_split('/\s+/u', trim($t['name'])) as $w) { $ch = mb_substr($w, 0, 1); if ($ch !== '' && preg_match('/^[\p{L}\p{N}]$/u', $ch)) $prefix .= $ch; }
        $prefix = mb_substr(mb_strtoupper($prefix), 0, 3) ?: 'U';
    }
    $taken = array_flip(array_column($c->all('SELECT code FROM units'), 'code'));
    $ids = []; $n = 1;
    while (count($ids) < $count) {
        $code = sprintf('%s-%02d', $prefix, $n); $n++;
        if (!isset($taken[$code])) $ids[] = $c->run('INSERT INTO units(room_type_id,code) VALUES(?,?)', [$t['id'], $code]);
    }
    return $ids;
}
function create_room_type(array $b): array {
    $name = str_or_empty($b['name'] ?? '');
    if ($name === '') throw new ApiError(400, 'nama tipe wajib diisi');
    $vals = [$name, _int(array_key_exists('capacity', $b) ? $b['capacity'] : 2, 'kapasitas', 1), _int($b['base_price'] ?? null, 'tarif dasar'), _int($b['weekend_price'] ?? null, 'tarif akhir pekan', 0, false)];
    $n_units = _int(truthy($b['units'] ?? null) ? $b['units'] : 0, 'jumlah unit', 0);
    if ($n_units > 50) throw new ApiError(400, 'maksimal 50 unit sekali tambah');
    return run_write(function (Db $c) use ($vals, $n_units) {
        $tid = $c->run('INSERT INTO room_types(name,capacity,base_price,weekend_price,sort_order) VALUES(?,?,?,?,(SELECT COALESCE(MAX(sort_order),0)+1 FROM room_types))', $vals);
        if ($n_units) _auto_units($c, $c->one('SELECT * FROM room_types WHERE id=?', [$tid]), $n_units);
        return ['id' => $tid, 'units' => $n_units];
    });
}
function update_room_type($tid, array $b): array {
    return run_write(function (Db $c) use ($tid, $b) {
        $cur = $c->one('SELECT * FROM room_types WHERE id=? AND active=1', [$tid]);
        if (!$cur) throw new ApiError(404, 'tipe kamar tidak ditemukan');
        $name = str_or_empty(array_key_exists('name', $b) ? $b['name'] : $cur['name']);
        if ($name === '') throw new ApiError(400, 'nama tipe wajib diisi');
        $wk = array_key_exists('weekend_price', $b) ? $b['weekend_price'] : $cur['weekend_price'];
        $c->run('UPDATE room_types SET name=?, capacity=?, base_price=?, weekend_price=? WHERE id=?',
            [$name, _int(array_key_exists('capacity', $b) ? $b['capacity'] : $cur['capacity'], 'kapasitas', 1),
             _int(array_key_exists('base_price', $b) ? $b['base_price'] : $cur['base_price'], 'tarif dasar'), _int($wk, 'tarif akhir pekan', 0, false), $tid]);
        return ['id' => (int)$tid];
    });
}
function delete_room_type($tid): array {
    return run_write(function (Db $c) use ($tid) {
        $t = $c->one('SELECT * FROM room_types WHERE id=? AND active=1', [$tid]);
        if (!$t) throw new ApiError(404, 'tipe kamar tidak ditemukan');
        $n = active_units($c, $tid);
        if ($n) throw new ApiError(409, "tipe ini masih punya $n unit aktif; hapus unitnya dulu");
        if ($c->one('SELECT 1 FROM units WHERE room_type_id=?', [$tid])) {
            $c->run('UPDATE room_types SET active=0, name=? WHERE id=?', ["{$t['name']} ~$tid", $tid]);
            $c->run('DELETE FROM rate_overrides WHERE room_type_id=?', [$tid]);
            $c->run('DELETE FROM inventory_overrides WHERE room_type_id=?', [$tid]);
            return ['result' => 'archived'];
        }
        $c->run('DELETE FROM room_types WHERE id=?', [$tid]);
        return ['result' => 'deleted'];
    });
}
function create_units(array $b): array {
    $count = _int(array_key_exists('count', $b) ? $b['count'] : 1, 'jumlah', 1);
    if ($count > 50) throw new ApiError(400, 'maksimal 50 unit sekali tambah');
    return run_write(function (Db $c) use ($b, $count) {
        $t = $c->one('SELECT * FROM room_types WHERE id=? AND active=1', [$b['room_type_id'] ?? null]);
        if (!$t) throw new ApiError(404, 'tipe kamar tidak ditemukan');
        $manual = str_or_empty($b['code'] ?? '');
        if ($manual !== '' && $count === 1) return ['ids' => [$c->run('INSERT INTO units(room_type_id,code) VALUES(?,?)', [$t['id'], mb_substr($manual, 0, 20)])]];
        return ['ids' => _auto_units($c, $t, $count)];
    });
}
function update_unit($uid, array $b): array {
    $code = str_or_empty($b['code'] ?? '');
    if ($code === '') throw new ApiError(400, 'kode unit wajib diisi');
    return run_write(function (Db $c) use ($uid, $code) {
        if (!$c->n('UPDATE units SET code=? WHERE id=?', [mb_substr($code, 0, 20), $uid])) throw new ApiError(404, 'unit tidak ditemukan');
        return ['id' => (int)$uid];
    });
}
function delete_unit($uid): array {
    return run_write(function (Db $c) use ($uid) {
        $u = $c->one('SELECT * FROM units WHERE id=?', [$uid]);
        if (!$u) throw new ApiError(404, 'unit tidak ditemukan');
        $n = (int)$c->val("SELECT COUNT(*) FROM reservations WHERE unit_id=? AND status<>'cancelled' AND check_out>?", [$uid, today()]);
        if ($n) throw new ApiError(409, "{$u['code']} masih punya $n reservasi yang belum selesai; pindahkan atau batalkan dulu");
        $c->run('DELETE FROM blocks WHERE unit_id=?', [$uid]);
        if ($c->one('SELECT 1 FROM reservations WHERE unit_id=?', [$uid])) {
            $c->run('UPDATE units SET active=0, code=? WHERE id=?', ["{$u['code']}~$uid", $uid]);
            return ['result' => 'deactivated'];
        }
        $c->run('DELETE FROM units WHERE id=?', [$uid]);
        return ['result' => 'deleted'];
    });
}
