<?php
// PMS Lite (PHP) - pengaturan properti, invoice, hari ini, laporan.

const SETTING_KEYS = ['property_name', 'address', 'phone', 'email', 'invoice_note', 'public_enabled', 'public_note', 'public_months', 'los_step', 'los_cap', 'ob_enabled', 'ob_dp', 'ob_hold_min', 'ob_refund_days', 'ob_pay_info', 'ob_terms_text', 'ob_terms_url', 'invoice_logo', 'invoice_bank', 'invoice_website'];
const BLN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const METODE = ['cash' => 'Tunai', 'transfer' => 'Transfer', 'card' => 'Kartu', 'ota' => 'Via OTA', 'other' => 'Lainnya'];
const SUMBER = ['direct' => 'Langsung', 'whatsapp' => 'WhatsApp', 'booking' => 'Booking.com', 'agoda' => 'Agoda',
    'airbnb' => 'Airbnb', 'walkin' => 'Walk-in/OTS', 'traveloka' => 'Traveloka', 'calo' => 'Calo/Perantara', 'other' => 'Lainnya'];

function get_settings(): array {
    $o = [];
    foreach (connect()->all('SELECT key, value FROM settings') as $r) $o[$r['key']] = $r['value'];
    return $o;
}
function update_settings(array $b): array {
    return run_write(function (Db $c) use ($b) {
        foreach (SETTING_KEYS as $k) {
            if (array_key_exists($k, $b)) {
                $v = truthy($b[$k]) ? (is_scalar($b[$k]) ? (string)$b[$k] : '') : '';
                if ($k === 'los_step' || $k === 'los_cap') {
                    $v = trim($v) === '' ? '0' : trim($v);
                    if (!preg_match('/^\d{1,9}$/', $v)) throw new ApiError(400, 'potongan menginap harus angka bulat Rupiah, 0 atau lebih');
                    $v = (string)(int)$v;
                }
                if ($k === 'invoice_logo') { $v = trim($v); if ($v !== '' && (!preg_match('~^(https?://|/)[^\s"\'<>]+$~i', $v) || strlen($v) > 300)) throw new ApiError(400, 'Alamat logo harus diawali https:// atau /'); }
                if ($k === 'invoice_bank' && mb_strlen($v) > 600) throw new ApiError(400, 'Rekening pembayaran maksimal 600 huruf');
                if ($k === 'invoice_website' && mb_strlen($v) > 100) throw new ApiError(400, 'Alamat website maksimal 100 huruf');
                if ($k === 'ob_terms_url') { $v = trim($v); if ($v !== '' && (!preg_match('~^https?://[^\s]+$~i', $v) || strlen($v) > 300)) throw new ApiError(400, 'Alamat syarat dan ketentuan harus diawali http:// atau https://'); }
                if ($k === 'ob_terms_text') { $v = trim($v); if (mb_strlen($v) > 200) throw new ApiError(400, 'Kalimat syarat dan ketentuan maksimal 200 huruf'); }
                if ($k === 'public_months') {
                    $v = trim($v);
                    if ($v === '') { $c->run('DELETE FROM settings WHERE key=?', [$k]); continue; }
                    if (!preg_match('/^\d{1,2}$/', $v) || (int)$v < 1 || (int)$v > 12) throw new ApiError(400, 'Batas kalender publik harus 1 sampai 12 bulan');
                    $v = (string)(int)$v;
                }
                if ($k === 'ob_enabled') $v = ($v === '1' || $v === 'true') ? '1' : '0';
                if (in_array($k, ['ob_dp', 'ob_hold_min', 'ob_refund_days'], true)) {
                    $v = trim($v);
                    if ($v === '') { $c->run('DELETE FROM settings WHERE key=?', [$k]); continue; }
                    if (!preg_match('/^\d{1,9}$/', $v)) throw new ApiError(400, 'DP, lama tahan, dan batas refund harus angka bulat');
                    $lim = ['ob_dp' => [1000, 100000000], 'ob_hold_min' => [5, 1440], 'ob_refund_days' => [0, 365]][$k];
                    if ((int)$v < $lim[0] || (int)$v > $lim[1]) throw new ApiError(400, "Nilai $k harus antara {$lim[0]} dan {$lim[1]}");
                    $v = (string)(int)$v;
                }
                $c->run('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$k, mb_substr(trim($v), 0, 1000)]);
            }
        }
        return ['ok' => true];
    });
}

function _rp($n): string { $n = (int)$n; return ($n < 0 ? '-' : '') . 'Rp ' . number_format(abs($n), 0, ',', '.'); }
function _tgl($iso): string {
    $iso = substr((string)$iso, 0, 10);
    [$y, $m, $d] = array_map('intval', explode('-', $iso));
    return "$d " . BLN[$m - 1] . " $y";
}
function e($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }

function render_invoice($bid, ?array $user = null): string {
    $c = connect();
    $rows = _booking_rows($c, [$bid]);
    if (!$rows) throw new ApiError(404, 'pesanan tidak ditemukan');
    $r = $rows[0];
    if (in_array($r['source'], OTA_SOURCES, true)) throw new ApiError(400, 'Invoice tidak dibuat untuk pesanan dari OTA (harga dan diskonnya diatur oleh OTA).');
    $pays = $c->all('SELECT amount, method FROM payments WHERE booking_id=? ORDER BY id', [$bid]);
    $st = array_merge(array_column(array_map(fn($x) => ['k' => $x[0], 'v' => $x[1]], DEFAULT_SETTINGS), 'v', 'k'), get_settings());
    $prop = truthy($st['property_name'] ?? '') ? $st['property_name'] : 'Nama Properti';
    $lines = array_values(array_filter($r['rooms'], fn($x) => $x['status'] !== 'cancelled')) ?: $r['rooms'];
    $paid = array_sum(array_column($pays, 'amount'));
    $balance = $r['total_price'] - $paid;
    $due = max(0, $balance);
    if ($r['status'] === 'cancelled') { $badge = 'DIBATALKAN'; $cls = 'bad'; }
    elseif ($balance <= 0) { $badge = 'LUNAS'; $cls = 'ok'; }
    else { $badge = 'BELUM LUNAS'; $cls = 'bad'; }
    $inv_no = 'INV-' . substr($r['created_at'], 0, 4) . substr($r['created_at'], 5, 2) . '-' . sprintf('%05d', $r['id']);
    $dmy = fn($iso) => substr($iso, 8, 2) . '-' . substr($iso, 5, 2) . '-' . substr($iso, 0, 4);
    $file = trim(preg_replace('~[\\\\/:*?"<>|]~', '', implode('-', array_filter(['Invoice', $prop, $r['guest_name'], $dmy($r['check_in']) . '_' . $dmy($r['check_out'])]))));
    // baris item: harga satuan x malam bila habis dibagi; jika tidak (harga per malam berbeda), 1 baris dengan total
    $trs = ''; $no = 0;
    foreach ($lines as $x) {
        $no++;
        $n = max(1, (int)$x['nights']);
        [$unit, $qty] = ($x['subtotal'] % $n === 0) ? [intdiv($x['subtotal'], $n), $n] : [$x['subtotal'], 1];
        $desc = '1 Unit ' . e($prop) . ' - ' . e($x['room_type']) . '<br>Check-in ' . e(_tgl($x['check_in'])) . '<br>Check-out ' . e(_tgl($x['check_out'])) . ($qty === 1 && $n > 1 ? '<br><span class="m">' . $n . ' malam</span>' : '');
        $trs .= "<tr><td>$no</td><td>$desc</td><td class=\"r\">" . _rp($unit) . "</td><td class=\"r\">$qty</td><td class=\"r\">" . _rp($x['subtotal']) . '</td></tr>';
    }
    foreach ($r['items'] as $i) {
        $no++;
        $trs .= "<tr><td>$no</td><td>" . e($i['description']) . '</td><td class="r">' . _rp($i['unit_price']) . '</td><td class="r">' . $i['quantity'] . '</td><td class="r">' . _rp($i['total']) . '</td></tr>';
    }
    $gross = $r['subtotal'] + ($r['items'] ? $r['extras_total'] : 0);
    $methods = array_values(array_unique(array_map(fn($p) => METODE[$p['method']] ?? $p['method'], array_filter($pays, fn($p) => $p['amount'] > 0))));
    $method_txt = $methods ? implode(', ', $methods) : 'Cash or Bank Transfer';
    $bank = $user ? userbank_get($c, $user['id']) : '';   // rekening milik pengguna yang mencetak
    if (trim($bank) === '') $bank = trim((string)($st['invoice_bank'] ?? '')) !== '' ? $st['invoice_bank'] : (string)($st['ob_pay_info'] ?? '');
    $bank_html = $bank !== '' ? nl2br(e($bank), false) : '<span class="m">-</span>';
    $logo = (string)($st['invoice_logo'] ?? '');
    $logo_html = preg_match('~^(https?://|/)~i', $logo) ? '<img src="' . e($logo) . '" alt="' . e($prop) . '" onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'block\'"><div class="logo-t" style="display:none">' . e($prop) . '</div>' : '<div class="logo-t">' . e($prop) . '</div>';
    $note = nl2br(e($st['invoice_note'] ?? ''), false);
    $addr = nl2br(e($st['address'] ?? ''), false);
    $foot = implode(' &nbsp;&middot;&nbsp; ', array_filter([$st['phone'] ? 'WA: ' . e($st['phone']) : '', ($st['invoice_website'] ?? '') !== '' ? 'WEBSITE: ' . e($st['invoice_website']) : '', $st['email'] ? e($st['email']) : '']));
    $sub = array_filter([$r['phone'], $r['email']]);
    $css = <<<'CSS'
  @page{size:A4 portrait;margin:14mm 16mm}
  *{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  body{margin:0;background:#eef0f4;color:#111;font:10pt/1.45 Arial,"Helvetica Neue",sans-serif}
  .bar{display:flex;gap:8px;justify-content:center;padding:12px}
  .bar button{font:14px system-ui,sans-serif;padding:8px 16px;border-radius:8px;border:1px solid #c9ced9;background:#fff;cursor:pointer;color:inherit}
  .bar .p{background:#3b5bdb;border-color:#3b5bdb;color:#fff}
  .inv-page{width:210mm;max-width:100%;margin:0 auto 24px;background:#fff;padding:14mm 16mm;min-height:297mm;display:flex;flex-direction:column;box-shadow:0 2px 12px rgba(0,0,0,.08)}
  .m{color:#666}
  .top{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:5mm}
  .top img{height:20mm;width:auto;display:block}.logo-t{font-size:13pt;font-weight:800;letter-spacing:.06em}
  .title{font-size:24pt;font-weight:600;letter-spacing:.1em;text-align:right;line-height:1;padding-top:5mm}
  hr{border:0;border-top:1pt solid #bbb;margin:0 0 5mm}
  .bill{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:5mm;gap:8mm}
  .bill .l{font-size:9pt;color:#555}.bill .n{font-size:12pt;font-weight:700;color:#111;margin-top:2pt}
  table{border-collapse:collapse}
  .meta{border:1pt solid #ccc;width:200pt;font-size:9.5pt}.meta td{padding:5pt 8pt;border-bottom:.5pt solid #e0e0e0}.meta tr:last-child td{border-bottom:0}
  .meta td:first-child{color:#555;width:75pt}.meta td:last-child{font-weight:500}.meta .due td{font-weight:700}
  .badge{font-weight:700}.badge.ok{color:#0b7a3b}.badge.bad{color:#c2255c}
  .items{width:100%;margin-bottom:5mm;font-size:9.5pt}
  .items th{padding:5pt 7pt;background:#f2f2f2;border:.5pt solid #ccc;font-size:9pt;text-align:left}
  .items td{padding:6pt 7pt;border:.5pt solid #ccc;vertical-align:top}.r{text-align:right}
  .items .r{white-space:nowrap}
  .bottom{display:flex;gap:5mm;margin-bottom:5mm}
  .pay{flex:1.2;border:1pt solid #ccc;display:flex;font-size:9pt}
  .pay .a{padding:7pt 8pt;border-right:.5pt solid #ccc;width:100pt}.pay .a b{display:block}
  .pay .b{padding:7pt 8pt;line-height:1.6}
  .tot{flex:1;border:1pt solid #ccc}.tot table{width:100%;font-size:9.5pt}.tot td{padding:5pt 8pt;border-bottom:.5pt solid #e0e0e0}.tot tr:last-child td{border-bottom:0}
  .tot td:last-child{text-align:right}.tot .d td{font-weight:700;font-size:10.5pt}
  .notes{font-size:8.5pt;color:#555;margin-bottom:4mm;padding:4pt 8pt;border-left:2pt solid #aaa}
  .sig{text-align:right;font-size:9pt;color:#333;margin-top:10mm}.sig .gap{display:block;height:18mm}.sig b{font-size:10pt;color:#111}
  .foot{margin-top:auto;border-top:1pt solid #bbb;padding-top:4mm;text-align:center;font-size:8.5pt;color:#555;line-height:1.6}.foot b{color:#111;font-size:9pt}
  @media print{body{background:#fff}.bar{display:none}.inv-page{box-shadow:none;margin:0;padding:0;width:auto;min-height:calc(297mm - 28mm)}}
CSS;
    return '<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . e($file) . '</title>
<style>
' . $css . '
</style></head><body>
<div class="bar"><button class="p" onclick="window.print()">Cetak / simpan PDF</button><button onclick="window.close()">Tutup</button></div>
<div class="inv-page">
  <div class="top"><div>' . $logo_html . '</div><div class="title">I N V O I C E</div></div>
  <hr>
  <div class="bill">
    <div><div class="l">Bill to:</div><div class="n">' . e($r['guest_name']) . '</div><div class="l" style="margin-top:1pt">' . e(implode(' · ', $sub)) . '</div></div>
    <table class="meta">
      <tr><td>Invoice #</td><td>' . e($inv_no) . '</td></tr>
      <tr><td>Date</td><td>' . e(_tgl(today())) . '</td></tr>
      <tr><td>Status</td><td><span class="badge ' . $cls . '">' . $badge . '</span></td></tr>
      <tr class="due"><td>Amount Due</td><td>' . _rp($due) . '</td></tr>
    </table>
  </div>
  <table class="items">
    <thead><tr><th style="width:18pt">No</th><th>Description</th><th class="r" style="width:80pt">Unit Price</th><th class="r" style="width:28pt">Qty</th><th class="r" style="width:78pt">Price</th></tr></thead>
    <tbody>' . $trs . '</tbody>
  </table>
  <div class="bottom">
    <div class="pay"><div class="a"><b>Payment Method:</b>' . e($method_txt) . '</div><div class="b">' . $bank_html . '</div></div>
    <div class="tot"><table>
      <tr><td>Gross Total</td><td>' . _rp($gross) . '</td></tr>
      <tr><td>Discount</td><td>' . ($r['discount_amount'] ? '-' . _rp($r['discount_amount']) : _rp(0)) . '</td></tr>
      <tr><td>Total</td><td>' . _rp($r['total_price']) . '</td></tr>
      <tr><td>Amount Paid</td><td>' . _rp($paid) . '</td></tr>
      <tr class="d"><td>' . ($balance < 0 ? 'Overpaid' : 'Amount Due') . '</td><td>' . _rp(abs($balance)) . '</td></tr>
    </table></div>
  </div>
  ' . (trim((string)($st['invoice_note'] ?? '')) !== '' ? '<div class="notes"><b>Catatan:</b> ' . $note . '</div>' : '') . '
  <div class="sig"><div>Hormat kami,</div><span class="gap"></span><b>' . e($prop) . '</b></div>
  <div class="foot"><b>' . e($prop) . '</b><br>' . ($addr !== '' ? $addr . '<br>' : '') . $foot . '</div>
</div></body></html>';
}

// ---------- hari ini ----------
function today_view(array $q): array {
    $d = qget($q, 'date', '') ?: today();
    parse_date($d);
    $c = connect();
    $bks = _booking_rows($c);
    $units = $c->all('SELECT u.id, u.code, t.name AS room_type FROM units u JOIN room_types t ON t.id=u.room_type_id WHERE u.active=1 AND t.active=1 ORDER BY t.sort_order, u.code');
    $blocked = [];
    foreach ($c->all('SELECT unit_id, reason FROM blocks WHERE start_date<=? AND end_date>?', [$d, $d]) as $r) $blocked[$r['unit_id']] = $r['reason'];
    $arrivals = []; $departures = []; $inhouse = []; $occupied = []; $departing = [];
    foreach ($bks as $b) {
        foreach ($b['rooms'] as $rm) {
            if ($rm['status'] === 'cancelled') continue;
            $row = ['room_id' => $rm['id'], 'booking_id' => $b['id'], 'guest_name' => $b['guest_name'], 'phone' => $b['phone'], 'source' => $b['source'],
                'unit_id' => $rm['unit_id'], 'unit_code' => $rm['unit_code'], 'room_type' => $rm['room_type'], 'check_in' => $rm['check_in'], 'check_out' => $rm['check_out'],
                'nights' => $rm['nights'], 'guests' => $rm['adults'] + ($rm['children'] ?: 0), 'status' => $rm['status'], 'room_count' => $b['room_count'],
                'total_price' => $b['total_price'], 'paid' => $b['paid'], 'balance' => $b['total_price'] - $b['paid'], 'pay_label' => $b['pay_label'],
                'pay_status' => $b['pay_status'], 'notes' => $b['notes']];
            if ($rm['check_in'] === $d) $arrivals[] = $row;
            if ($rm['check_out'] === $d) { $departures[] = $row; $departing[$rm['unit_id']] = $row; }
            if ($rm['check_in'] <= $d && $d < $rm['check_out']) { $inhouse[] = $row; $occupied[$rm['unit_id']] = $row; }
        }
    }
    $cmp = function ($a, $b) { $x = strcmp($a['unit_code'], $b['unit_code']); return $x ?: strcmp($a['guest_name'], $b['guest_name']); };
    usort($arrivals, $cmp); usort($departures, $cmp); usort($inhouse, $cmp);
    $states = [];
    foreach ($units as $u) {
        if (isset($occupied[$u['id']])) {
            $r = $occupied[$u['id']];
            $states[] = array_merge($u, ['state' => $r['check_in'] === $d ? 'tiba' : 'terisi', 'guest_name' => $r['guest_name'], 'booking_id' => $r['booking_id'], 'check_out' => $r['check_out']]);
        } elseif (isset($departing[$u['id']])) {
            $r = $departing[$u['id']];
            $states[] = array_merge($u, ['state' => 'pulang', 'guest_name' => $r['guest_name'], 'booking_id' => $r['booking_id'], 'check_out' => $r['check_out']]);
        } elseif (array_key_exists($u['id'], $blocked)) {
            $states[] = array_merge($u, ['state' => 'blok', 'guest_name' => $blocked[$u['id']] ?: 'Blokir', 'booking_id' => null, 'check_out' => null]);
        } else {
            $states[] = array_merge($u, ['state' => 'kosong', 'guest_name' => null, 'booking_id' => null, 'check_out' => null]);
        }
    }
    $due = [];
    foreach ($departures as $r) if ($r['balance'] > 0) $due[$r['booking_id']] = $r['balance'];
    return ['date' => $d, 'today' => today(), 'arrivals' => $arrivals, 'departures' => $departures, 'inhouse' => $inhouse, 'units' => $states,
        'totals' => ['arrivals' => count($arrivals), 'arrivals_done' => count(array_filter($arrivals, fn($r) => in_array($r['status'], ['checked_in', 'checked_out'], true))),
            'departures' => count($departures), 'departures_done' => count(array_filter($departures, fn($r) => $r['status'] === 'checked_out')),
            'inhouse' => count($inhouse), 'units' => count($units), 'occupancy' => $units ? (int)pyround(100 * count($inhouse) / count($units)) : 0,
            'free' => count(array_filter($states, fn($s) => in_array($s['state'], ['kosong', 'pulang'], true))), 'balance_due_departures' => array_sum($due)],
        'waiting' => online_waiting($c), 'ob' => ob_settings($c) + ['property_name' => (string)$c->val("SELECT value FROM settings WHERE key='property_name'")]];
}

// ---------- laporan ----------
function report(array $q): array {
    $g = fn($k) => trim(qget($q, $k, ''));
    $frm = $g('from') ?: substr(today(), 0, 8) . '01';
    $to = $g('to') ?: today();
    $d_from = parse_date($frm); $d_to = parse_date($to);
    if ($d_to < $d_from) throw new ApiError(400, 'tanggal akhir sebelum tanggal awal');
    if (d_diff($d_to, $d_from) > 3660) throw new ApiError(400, 'rentang laporan maksimal 10 tahun');
    $basis = $g('basis') ?: 'check_in';
    if (!in_array($basis, ['check_in', 'booked_on'], true)) throw new ApiError(400, 'basis tidak valid');
    $c = connect();
    $bks = _booking_rows($c);
    $pays = $c->all('SELECT amount, fee, method, account, substr(paid_at,1,10) AS day FROM payments WHERE substr(paid_at,1,10) BETWEEN ? AND ?', [$frm, $to]);
    $n_units = (int)$c->val('SELECT COUNT(*) FROM units u JOIN room_types t ON t.id=u.room_type_id WHERE u.active=1 AND t.active=1');
    $in_range = fn($b) => $frm <= ($b[$basis] ?? '') && ($b[$basis] ?? '') <= $to;
    $sel = array_values(array_filter($bks, fn($b) => $b['status'] !== 'cancelled' && $in_range($b)));
    $cancelled = count(array_filter($bks, fn($b) => $b['status'] === 'cancelled' && $in_range($b)));
    $blank = fn() => ['count' => 0, 'room_nights' => 0, 'accommodation' => 0, 'extras' => 0, 'total' => 0, 'paid' => 0, 'balance' => 0];
    $add = function (&$grp, $b) {
        $grp['count']++; $grp['room_nights'] += $b['nights']; $grp['accommodation'] += $b['subtotal'] - $b['discount_amount'];
        $grp['extras'] += $b['extras_total']; $grp['total'] += $b['total_price']; $grp['paid'] += $b['paid']; $grp['balance'] += $b['total_price'] - $b['paid'];
    };
    $grouped = function ($keyfn) use ($sel, $blank, $add) {
        $out = [];
        foreach ($sel as $b) { $k = (string)$keyfn($b); if (!isset($out[$k])) $out[$k] = $blank(); $add($out[$k], $b); }
        $list = [];
        foreach ($out as $k => $v) $list[] = array_merge(['key' => (string)$k], $v);
        usort($list, fn($a, $b) => $b['total'] <=> $a['total']);
        return $list;
    };
    $summary = $blank();
    foreach ($sel as $b) $add($summary, $b);
    $n_bookings = $summary['count']; unset($summary['count']);
    $types = []; $extras_sum = 0;
    foreach ($sel as $b) {
        $live = array_values(array_filter($b['rooms'], fn($r) => $r['status'] !== 'cancelled'));
        $sub = array_sum(array_column($live, 'subtotal')); $left = $b['discount_amount'];
        foreach ($live as $i => $r) {
            $share = $i === count($live) - 1 ? $left : ($sub ? intdiv($b['discount_amount'] * $r['subtotal'], $sub) : 0);
            $left -= $share;
            if (!isset($types[$r['room_type']])) $types[$r['room_type']] = ['key' => $r['room_type'], 'bookings' => [], 'rooms' => 0, 'room_nights' => 0, 'accommodation' => 0];
            $t = &$types[$r['room_type']];
            $t['bookings'][$b['id']] = true; $t['rooms']++; $t['room_nights'] += $r['nights']; $t['accommodation'] += $r['subtotal'] - $share;
            unset($t);
        }
        $extras_sum += $b['extras_total'];
    }
    $by_type = [];
    foreach ($types as $t) { $t['bookings'] = count($t['bookings']); $t['adr'] = $t['room_nights'] ? (int)pyround($t['accommodation'] / $t['room_nights']) : 0; $by_type[] = $t; }
    usort($by_type, fn($a, $b) => $b['accommodation'] <=> $a['accommodation']);
    $acc = [];
    foreach (ACCOUNTS as $a) $acc[$a] = ['account' => $a, 'count' => 0, 'amount' => 0, 'fee' => 0, 'methods' => []];
    foreach ($pays as $p) {
        $k = $p['account'] ?: '';
        if (!isset($acc[$k])) $acc[$k] = ['account' => $k, 'count' => 0, 'amount' => 0, 'fee' => 0, 'methods' => []];
        $acc[$k]['count']++; $acc[$k]['amount'] += $p['amount']; $acc[$k]['fee'] += $p['fee'];
        $acc[$k]['methods'][$p['method']] = ($acc[$k]['methods'][$p['method']] ?? 0) + $p['amount'];
    }
    $by_account = [];
    foreach (array_merge(ACCOUNTS, ['']) as $a) if (isset($acc[$a]) && (in_array($a, ACCOUNTS, true) || $acc[$a]['count'])) { $x = $acc[$a]; $x['methods'] = obj($x['methods']); $by_account[] = $x; }
    $days = d_diff($d_to, $d_from) + 1;
    $stay_nights = 0; $stay_rev = 0.0; $end_excl = d_add($d_to, 1);
    foreach ($bks as $b) foreach ($b['rooms'] as $r) {
        if ($r['status'] === 'cancelled') continue;
        $ov = d_diff(min($r['check_out'], $end_excl), max($r['check_in'], $d_from));
        if ($ov > 0) { $stay_nights += $ov; $stay_rev += $r['subtotal'] * $ov / $r['nights']; }
    }
    $sorted = $sel; usort($sorted, function ($a, $b) { $x = strcmp($a['check_in'], $b['check_in']); return $x ?: ($a['id'] <=> $b['id']); });
    $outstanding = [];
    foreach ($sorted as $b) if ($b['total_price'] - $b['paid'] > 0) $outstanding[] = ['id' => $b['id'], 'guest_name' => $b['guest_name'], 'units' => $b['units'], 'check_in' => $b['check_in'],
        'total_price' => $b['total_price'], 'paid' => $b['paid'], 'balance' => $b['total_price'] - $b['paid'], 'pay_label' => $b['pay_label']];
    $by_month = $grouped(fn($b) => substr($b[$basis] ?? '', 0, 7));
    usort($by_month, fn($a, $b) => strcmp($a['key'], $b['key']));
    return ['from' => $frm, 'to' => $to, 'basis' => $basis, 'days' => $days,
        'summary' => array_merge($summary, ['bookings' => $n_bookings, 'cancelled' => $cancelled, 'units' => $n_units, 'stay_nights' => $stay_nights,
            'occupancy' => $n_units ? pyround(100 * $stay_nights / ($n_units * $days), 1) : 0, 'adr' => $stay_nights ? (int)pyround($stay_rev / $stay_nights) : 0,
            'received' => array_sum(array_column($pays, 'amount'))]),
        'by_source' => $grouped(fn($b) => $b['source']), 'by_room_type' => $by_type, 'extras_total' => $extras_sum,
        'by_month' => $by_month, 'by_pay_status' => $grouped(fn($b) => $b['pay_status']), 'by_account' => $by_account, 'outstanding' => $outstanding];
}
