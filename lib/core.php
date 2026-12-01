<?php
// PMS Lite (versi PHP) - inti: database, galat, pembantu, harga, kalender, kalender publik.
// Terjemahan setia dari app.py (Python). SQLite lewat PDO; skema sama persis (schema.sql).

const APP_VERSION = 13;
const ACCOUNTS = ['UDI', 'ADE', 'OTA'];
const METHODS = ['cash', 'transfer', 'card', 'ota', 'other'];
const OTA_SOURCES = ['booking', 'agoda', 'airbnb', 'traveloka'];
const WALLETS = ['UDI', 'ADE', 'OTA'];
const SPEND_WALLETS = ['UDI', 'ADE'];
const FIN_DEFAULT_CATS = [['Operasional', 'expense'], ['Tenaga kerja', 'expense'], ['Maintenance/renov', 'expense'], ['Belanja', 'expense'],
    ['Bulanan', 'expense'], ['Marketing', 'expense'], ['Keuangan', 'expense'],
    ['Pembagian ADE', 'distribution'], ['Pembagian UDI', 'distribution']];
const FO_EDIT_HOURS = 48;
const FO_BACKDATE_DAYS = 14;
const DEFAULT_SETTINGS = [['property_name', ''], ['address', ''], ['phone', ''], ['email', ''],
    ['invoice_note', 'Terima kasih telah menginap bersama kami.'], ['public_enabled', '1'], ['public_note', ''],
    ['los_step', '0'], ['los_cap', '0']];
const STATUSES = ['tentative', 'confirmed', 'checked_in', 'checked_out', 'cancelled'];
const LIVE_ORDER = ['checked_in', 'confirmed', 'tentative', 'checked_out'];
const SOURCES = ['direct', 'whatsapp', 'booking', 'agoda', 'airbnb', 'walkin', 'traveloka', 'calo', 'other'];
const PUBLIC_MAX_DAYS = 180;
const PUBLIC_MAX_NIGHTS = 30;

// ---------- galat ----------
class ApiError extends Exception {
    public int $status; public string $msg; public ?string $ecode;
    public function __construct(int $status, string $msg, ?string $code = null) {
        parent::__construct($msg);
        $this->status = $status; $this->msg = $msg; $this->ecode = $code;
    }
}
class IntegrityErr extends Exception {}
class PyValueError extends Exception {}

// ---------- pembantu gaya Python ----------
function truthy($v): bool {
    if ($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '' || $v === []) return false;
    return true;
}
function bget($b, string $k, $default = null) { return (is_array($b) && array_key_exists($k, $b)) ? $b[$k] : $default; }
function bhas($b, string $k): bool { return is_array($b) && array_key_exists($k, $b); }
function qget($q, string $k, string $default = ''): string {
    $v = $q[$k] ?? $default;
    return is_array($v) ? (string)($v[0] ?? $default) : (string)$v;
}
function pyint($v): int {
    if (is_int($v)) return $v;
    if (is_bool($v)) return (int)$v;
    if (is_float($v)) { if (is_nan($v) || is_infinite($v)) throw new PyValueError('x'); return (int)$v; }
    if (is_string($v) && preg_match('/^\s*[+-]?\d+\s*$/', $v)) return (int)trim($v);
    throw new PyValueError('x');
}
function pyfloat($v): float {
    if (is_int($v) || is_float($v)) return (float)$v;
    if (is_string($v) && is_numeric(trim($v))) return (float)$v;
    throw new PyValueError('x');
}
function pyround($x, int $nd = 0) { return round($x, $nd, PHP_ROUND_HALF_EVEN); }
function obj($a) { return (is_array($a) && !$a) ? new stdClass() : (object)$a; }
function rp_dot(int $n): string { return number_format($n, 0, ',', '.'); }
function _int($v, string $name, int $minimum = 0, bool $required = true): ?int {
    if ($v === null || $v === '') {
        if ($required) throw new ApiError(400, "$name wajib diisi");
        return null;
    }
    try { $n = pyint($v); } catch (PyValueError $e) { throw new ApiError(400, "$name harus angka"); }
    if ($n < $minimum) throw new ApiError(400, "$name minimal $minimum");
    return $n;
}
function str_or_empty($v): string { return $v === null ? '' : trim((string)$v); }

// ---------- tanggal (string ISO YYYY-MM-DD, zona waktu dari config) ----------
function today(): string { return date('Y-m-d'); }
function now_hms(): string { return date('H:i:s'); }
function parse_date($s): string {
    if (is_string($s) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 1) return $s;
    throw new ApiError(400, 'tanggal tidak valid: ' . var_export($s, true) . ' (format YYYY-MM-DD)');
}
function d_add(string $iso, int $n): string { return gmdate('Y-m-d', strtotime($iso . ' 00:00:00 UTC') + $n * 86400); }
function d_diff(string $a, string $b): int { return intdiv(strtotime($a . ' 00:00:00 UTC') - strtotime($b . ' 00:00:00 UTC'), 86400); } // a - b
function d_wd(string $iso): int { return (int)gmdate('N', strtotime($iso . ' 00:00:00 UTC')) - 1; } // 0=Senin
function d_range(string $start, int $days): array { $o = []; for ($i = 0; $i < $days; $i++) $o[] = d_add($start, $i); return $o; }

// ---------- database ----------
class Db {
    public ?PDO $pdo; public bool $inTx = false;
    public function __construct(string $path) {
        $this->pdo = new PDO('sqlite:' . $path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_TIMEOUT, 10);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
    }
    public function q(string $sql, array $p = []): PDOStatement {
        try {
            $st = $this->pdo->prepare($sql);
            $i = 1;
            foreach ($p as $v) {
                if ($v === null) $st->bindValue($i, null, PDO::PARAM_NULL);
                elseif (is_bool($v)) $st->bindValue($i, $v ? 1 : 0, PDO::PARAM_INT);
                elseif (is_int($v)) $st->bindValue($i, $v, PDO::PARAM_INT);
                elseif (is_float($v)) $st->bindValue($i, $v);
                elseif (is_array($v)) $st->bindValue($i, json_encode($v), PDO::PARAM_STR);
                else $st->bindValue($i, (string)$v, PDO::PARAM_STR);
                $i++;
            }
            $st->execute();
            return $st;
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                $m = preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d+ /', '', $e->getMessage());
                throw new IntegrityErr($m);
            }
            throw $e;
        }
    }
    public function all(string $sql, array $p = []): array { return $this->q($sql, $p)->fetchAll(); }
    public function one(string $sql, array $p = []): ?array { $r = $this->q($sql, $p)->fetch(); return $r === false ? null : $r; }
    public function val(string $sql, array $p = []) { $r = $this->q($sql, $p)->fetch(PDO::FETCH_NUM); return $r === false ? null : $r[0]; }
    public function run(string $sql, array $p = []): int { $this->q($sql, $p); return (int)$this->pdo->lastInsertId(); }
    public function n(string $sql, array $p = []): int { return $this->q($sql, $p)->rowCount(); }
    public function exec(string $sql): void { $this->pdo->exec($sql); }
    public function begin(): void { $this->pdo->exec('BEGIN IMMEDIATE'); $this->inTx = true; }
    public function commit(): void { $this->pdo->exec('COMMIT'); $this->inTx = false; }
    public function rollback(): void { if ($this->inTx) { try { $this->pdo->exec('ROLLBACK'); } catch (Throwable $e) {} $this->inTx = false; } }
    public function close(): void { $this->pdo = null; }
}

function connect(): Db { return new Db(DB_PATH); }

function run_write(callable $fn) {
    $c = connect();
    try {
        $c->begin();
        $out = $fn($c);
        $c->commit();
        return $out;
    } catch (IntegrityErr $e) {
        $c->rollback();
        $msg = $e->getMessage();
        if (strpos($msg, 'UNIQUE') !== false) $msg = 'nama/kode sudah dipakai';
        throw new ApiError(strpos($msg, 'conflict') === 0 ? 409 : 400, $msg);
    } catch (Throwable $e) {
        $c->rollback();
        throw $e;
    }
}

// Menambah nilai sumber 'calo' pada batasan CHECK di tabel bookings dan reservations database lama.
// Memakai prosedur resmi SQLite untuk melonggarkan CHECK (ubah teks skema + naikkan schema_version); tidak ada data yang diubah.
function migrate_source_calo(Db $c, bool $fresh): void {
    $todo = [];
    foreach ($c->all("SELECT name, sql FROM sqlite_master WHERE type='table' AND name IN ('bookings','reservations')") as $t)
        if ($t['sql'] && strpos($t['sql'], "'calo'") === false && preg_match("/'traveloka'\s*,\s*'other'/", $t['sql']))
            $todo[$t['name']] = preg_replace("/'traveloka'\s*,\s*'other'/", "'traveloka','calo','other'", $t['sql']);
    if (!$todo) return;
    if (!$fresh) @copy(DB_PATH, DB_PATH . '.cadangan-' . date('Ymd-His'));
    $c->exec('BEGIN');
    try {
        $v = (int)$c->val('PRAGMA schema_version');
        $c->exec('PRAGMA writable_schema = ON');
        foreach ($todo as $name => $sql) $c->run("UPDATE sqlite_master SET sql=? WHERE type='table' AND name=?", [$sql, $name]);
        $c->exec('PRAGMA schema_version = ' . ($v + 1));
        $c->exec('PRAGMA writable_schema = OFF');
        $c->exec('COMMIT');
    } catch (Throwable $e) {
        try { $c->exec('ROLLBACK'); } catch (Throwable $e2) {}
        try { $c->exec('PRAGMA writable_schema = OFF'); } catch (Throwable $e2) {}
        error_log('PMS migrasi sumber calo gagal: ' . $e->getMessage());
    }
}

function init_db(bool $demo = false): void {
    $fresh = !file_exists(DB_PATH);
    if (!$fresh) {
        $c = connect();
        $resCols = array_column($c->all('PRAGMA table_info(reservations)'), 'name');
        $typeCols = array_column($c->all('PRAGMA table_info(room_types)'), 'name');
        $payCols = array_column($c->all('PRAGMA table_info(payments)'), 'name');
        $old = ($resCols && !in_array('subtotal', $resCols)) || ($typeCols && !in_array('active', $typeCols)) ||
               ($resCols && !in_array('booking_id', $resCols)) || ($payCols && !in_array('booking_id', $payCols));
        $c->close();
        if ($old) throw new RuntimeException('File database berasal dari versi lama (sebelum v10). Buka dulu dengan versi Python terbaru, atau pakai database baru.');
    }
    $c = connect();
    try { $c->exec('PRAGMA journal_mode = ' . (strtoupper((string)cfg_env('PMS_JOURNAL', defined('CFG_JOURNAL') ? CFG_JOURNAL : 'WAL')) === 'DELETE' ? 'DELETE' : 'WAL')); } catch (Throwable $e) {}
    $c->exec(file_get_contents(APP_DIR . '/schema.sql'));
    foreach (DEFAULT_SETTINGS as [$k, $v]) $c->run('INSERT OR IGNORE INTO settings(key,value) VALUES(?,?)', [$k, $v]);
    $c->run("UPDATE payments SET account='OTA' WHERE method='ota' AND account IS NULL");
    $payCols = array_column($c->all('PRAGMA table_info(payments)'), 'name');
    if (!in_array('fee', $payCols)) {
        if (!$fresh) @copy(DB_PATH, DB_PATH . '.cadangan-' . date('Ymd-His'));
        $c->exec('ALTER TABLE payments ADD COLUMN fee INTEGER NOT NULL DEFAULT 0 CHECK (fee >= 0)');
    }
    migrate_source_calo($c, $fresh);
    if (!$c->one('SELECT 1 FROM fin_categories LIMIT 1')) {
        foreach (FIN_DEFAULT_CATS as $i => [$n, $k]) $c->run('INSERT INTO fin_categories(name,kind,sort_order) VALUES(?,?,?)', [$n, $k, $i]);
    }
    foreach (WALLETS as $w) $c->run('INSERT OR IGNORE INTO fin_wallets(wallet) VALUES(?)', [$w]);
    $c->exec('CREATE TABLE IF NOT EXISTS rate_hits(k TEXT NOT NULL, ts INTEGER NOT NULL)');
    $c->exec('CREATE INDEX IF NOT EXISTS idx_rate_hits ON rate_hits(k, ts)');
    $c->close();
}

// ---------- logika harga ----------
// Diskon lama menginap: tiap malam tambahan memotong harga SEMUA malam sebesar `los_step` Rp per malam
// (maksimal `los_cap` Rp per malam bila diisi). Contoh step 100.000, harga 1.200.000/malam:
// 1 malam 1,2 jt; 2 malam 2 x 1,1 = 2,2 jt; 3 malam 3 x 1,0 = 3,0 jt.
function los_settings(Db $c): array {
    $o = [];
    foreach ($c->all("SELECT key, value FROM settings WHERE key IN ('los_step','los_cap')") as $r) $o[$r['key']] = $r['value'];
    $n = fn($k) => (isset($o[$k]) && preg_match('/^\d{1,9}$/', $o[$k])) ? (int)$o[$k] : 0;
    return [$n('los_step'), $n('los_cap')];
}
function los_per_night(int $nights, int $step, int $cap): int {
    if ($step <= 0 || $nights <= 1) return 0;
    $d = $step * ($nights - 1);
    return $cap > 0 ? min($d, $cap) : $d;
}

function quote(Db $c, $type_id, $check_in, $check_out, bool $los = true): array {
    $t = $c->one('SELECT base_price, weekend_price FROM room_types WHERE id=?', [$type_id]);
    if (!$t) throw new ApiError(404, 'tipe kamar tidak ditemukan');
    $ci = parse_date($check_in); $co = parse_date($check_out);
    if ($co <= $ci) throw new ApiError(400, 'check_out harus setelah check_in');
    $over = [];
    foreach ($c->all('SELECT date, price FROM rate_overrides WHERE room_type_id=? AND date>=? AND date<?', [$type_id, $check_in, $check_out]) as $r) $over[$r['date']] = $r['price'];
    $days = []; $cur = $ci;
    while ($cur < $co) {
        if (array_key_exists($cur, $over)) $p = $over[$cur];
        elseif (d_wd($cur) === 5 && $t['weekend_price'] !== null) $p = $t['weekend_price'];
        else $p = $t['base_price'];
        $days[] = [$cur, $p];
        $cur = d_add($cur, 1);
    }
    [$step, $cap] = $los ? los_settings($c) : [0, 0];
    $per = los_per_night(count($days), $step, $cap);
    $nights = []; $total = 0; $gross = 0;
    foreach ($days as [$d, $p]) {
        $net = max(0, $p - $per);
        $nights[] = ['date' => $d, 'price' => $net, 'base' => $p];
        $total += $net; $gross += $p;
    }
    return ['nights' => $nights, 'total' => $total, 'gross' => $gross, 'los_discount' => $gross - $total, 'los_per_night' => $per];
}

function apply_discount(int $subtotal, $dtype, $dvalue): array {
    if (!in_array($dtype, ['amount', 'percent'], true)) throw new ApiError(400, 'jenis diskon harus amount atau percent');
    $v = _int(truthy($dvalue) ? $dvalue : 0, 'nilai diskon', 0);
    if ($dtype === 'percent') {
        if ($v > 100) throw new ApiError(400, 'diskon maksimal 100%');
        $amt = intdiv($subtotal * $v + 50, 100);
    } else {
        if ($v > $subtotal) throw new ApiError(400, 'diskon (Rp' . rp_dot($v) . ') melebihi subtotal (Rp' . rp_dot($subtotal) . ')');
        $amt = $v;
    }
    return [$dtype, $v, $amt, $subtotal - $amt];
}

function rate_for_day(array $t, array $over, string $iso) {
    if (array_key_exists($iso, $over)) return $over[$iso];
    if (d_wd($iso) === 5 && $t['weekend_price'] !== null) return $t['weekend_price'];
    return $t['base_price'];
}

function uid_type(Db $c, $unit_id) {
    $row = $c->one('SELECT room_type_id FROM units WHERE id=?', [$unit_id]);
    if (!$row) throw new ApiError(404, 'unit tidak ditemukan');
    return $row['room_type_id'];
}

// ---------- kalender (dalam) ----------
function calendar(array $q): array {
    $start = qget($q, 'start', today());
    $days = min(max(_pyint_q($q, 'days', 14), 1), 62);
    $s = parse_date($start);
    $end = d_add($s, $days);
    $c = connect();
    $types = $c->all('SELECT * FROM room_types WHERE active=1 ORDER BY sort_order, id');
    $units = $c->all('SELECT * FROM units WHERE active=1 ORDER BY code');
    foreach ($types as &$t) { $t['units'] = array_values(array_filter($units, fn($u) => $u['room_type_id'] == $t['id'])); }
    unset($t);
    $res = $c->all("SELECT r.id, r.booking_id, r.unit_id, r.check_in, r.check_out, r.status, r.adults, r.children, r.subtotal
        FROM reservations r WHERE r.status<>'cancelled' AND r.check_in<? AND r.check_out>?", [$end, $start]);
    $ids = array_values(array_unique(array_column($res, 'booking_id'))); sort($ids);
    $bk = [];
    foreach (_booking_rows($c, $ids) as $b) $bk[$b['id']] = $b;
    foreach ($res as &$x) {
        $b = $bk[$x['booking_id']];
        $x = array_merge($x, ['source' => $b['source'], 'guest_id' => $b['guest_id'], 'guest_name' => $b['guest_name'], 'phone' => $b['phone'],
            'notes' => $b['notes'], 'booked_on' => $b['booked_on'], 'total_price' => $b['total_price'], 'paid' => $b['paid'],
            'discount_amount' => $b['discount_amount'], 'room_count' => $b['room_count'], 'pay_label' => $b['pay_label']]);
    }
    unset($x);
    $blocks = $c->all('SELECT * FROM blocks WHERE start_date<? AND end_date>?', [$end, $start]);
    $over = [];
    foreach ($c->all('SELECT * FROM rate_overrides WHERE date>=? AND date<?', [$start, $end]) as $r) $over[$r['room_type_id']][$r['date']] = $r['price'];
    $inv = [];
    foreach ($c->all('SELECT * FROM inventory_overrides WHERE date>=? AND date<?', [$start, $end]) as $r) $inv[$r['room_type_id'] . '|' . $r['date']] = $r;
    $unit_type = [];
    foreach ($units as $u) $unit_type[$u['id']] = $u['room_type_id'];
    $summary = []; $occ = []; $total_units = count($units);
    for ($i = 0; $i < $days; $i++) {
        $iso = d_add($s, $i);
        $used_res = array_filter($res, fn($x) => $x['check_in'] <= $iso && $iso < $x['check_out']);
        $used_blk = array_filter($blocks, fn($x) => $x['start_date'] <= $iso && $iso < $x['end_date']);
        $occ[$iso] = $total_units ? (int)pyround(100 * count($used_res) / $total_units) : 0;
        foreach ($types as $t) {
            $n_res = count(array_filter($used_res, fn($x) => ($unit_type[$x['unit_id']] ?? null) == $t['id']));
            $n_blk = count(array_filter($used_blk, fn($x) => ($unit_type[$x['unit_id']] ?? null) == $t['id']));
            $o = $over[$t['id']] ?? [];
            $iv = $inv[$t['id'] . '|' . $iso] ?? null;
            $n_units = count($t['units']);
            $cap = (!$iv || $iv['rooms_to_sell'] === null) ? $n_units : min($iv['rooms_to_sell'], $n_units);
            $closed = (bool)($iv && $iv['closed']);
            $summary[(string)$t['id']][$iso] = ['available' => $closed ? 0 : max(0, $cap - $n_res - $n_blk),
                'rate' => rate_for_day($t, $o, $iso), 'override' => array_key_exists($iso, $o), 'rooms_to_sell' => $cap, 'closed' => $closed, 'booked' => $n_res];
        }
    }
    $sumObj = new stdClass();
    foreach ($summary as $k => $v) $sumObj->{(string)$k} = $v;
    return ['start' => $start, 'days' => $days, 'today' => today(), 'room_types' => $types, 'reservations' => $res, 'blocks' => $blocks,
        'summary' => $sumObj, 'occupancy' => obj($occ), 'accounts' => ACCOUNTS];
}
function _pyint_q(array $q, string $k, int $def): int {
    $v = qget($q, $k, (string)$def);
    try { return pyint($v); } catch (PyValueError $e) { throw new ApiError(400, "$k harus angka"); }
}

function availability(array $q): array {
    $ci = qget($q, 'check_in', ''); $co = qget($q, 'check_out', '');
    parse_date($ci); parse_date($co);
    $c = connect();
    $out = [];
    foreach ($c->all('SELECT * FROM room_types WHERE active=1 ORDER BY sort_order') as $t) {
        $free = array_column($c->all("SELECT u.code FROM units u WHERE u.room_type_id=? AND u.active=1
              AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.unit_id=u.id AND r.status<>'cancelled' AND r.check_in<? AND r.check_out>?)
              AND NOT EXISTS (SELECT 1 FROM blocks b WHERE b.unit_id=u.id AND b.start_date<? AND b.end_date>?)
            ORDER BY u.code", [$t['id'], $co, $ci, $co, $ci]), 'code');
        try {
            check_inventory($c, $t['id'], $ci, $co);
            $sellable = (bool)$free; $reason = $free ? null : 'semua unit terisi';
        } catch (ApiError $e) { $sellable = false; $reason = $e->msg; }
        $out[] = ['room_type' => $t['name'], 'room_type_id' => $t['id'], 'free_units' => $free, 'sellable' => $sellable,
            'reason' => $reason, 'total' => quote($c, $t['id'], $ci, $co)['total']];
    }
    return $out;
}

// ---------- kalender publik & API publik ----------
function public_enabled(): bool {
    $c = connect();
    $v = $c->val("SELECT value FROM settings WHERE key='public_enabled'");
    return $v === null || $v !== '0';
}
// batas kalender publik: berapa bulan ke depan yang boleh dilihat/dipesan tamu (pengaturan public_months, bawaan 3)
function public_months(Db $c): int {
    $v = $c->val("SELECT value FROM settings WHERE key='public_months'");
    return ($v !== null && ctype_digit((string)$v) && (int)$v >= 1 && (int)$v <= 12) ? (int)$v : 3;
}
function public_horizon(Db $c): string {
    return (new DateTimeImmutable(today()))->modify('+' . public_months($c) . ' months')->format('Y-m-d');
}
function public_rate_check(string $ip): void {
    $limit = 120; $window = 60; $now = time();
    $c = connect();
    $c->begin();
    try {
        $c->run("DELETE FROM rate_hits WHERE k NOT LIKE 'fail:%' AND ts < ?", [$now - $window]);
        $n = (int)$c->val('SELECT COUNT(*) FROM rate_hits WHERE k=?', [$ip]);
        if ($n >= $limit) { $c->commit(); throw new ApiError(429, 'Terlalu banyak permintaan. Coba lagi sebentar.', 'rate'); }
        $c->run('INSERT INTO rate_hits(k, ts) VALUES(?,?)', [$ip, $now]);
        $c->commit();
    } catch (ApiError $e) { throw $e; } catch (Throwable $e) { $c->rollback(); throw $e; }
}
function _public_grid(Db $c, string $start, int $days): array {
    $s = parse_date($start);
    $end = d_add($s, $days);
    $types = $c->all('SELECT * FROM room_types WHERE active=1 ORDER BY sort_order, id');
    $unit_type = [];
    foreach ($c->all('SELECT u.id, u.room_type_id FROM units u JOIN room_types t ON t.id=u.room_type_id WHERE u.active=1 AND t.active=1') as $r) $unit_type[$r['id']] = $r['room_type_id'];
    $n_units = [];
    foreach ($unit_type as $tid) $n_units[$tid] = ($n_units[$tid] ?? 0) + 1;
    $used = [];
    $mark = function ($unit_id, $a, $b) use (&$used, $unit_type, $s, $end) {
        $tid = $unit_type[$unit_id] ?? null;
        if ($tid === null) return;
        $cur = max(parse_date($a), $s); $stop = min(parse_date($b), $end);
        while ($cur < $stop) { $k = $tid . '|' . $cur; $used[$k] = ($used[$k] ?? 0) + 1; $cur = d_add($cur, 1); }
    };
    foreach ($c->all("SELECT unit_id, check_in, check_out FROM reservations WHERE status<>'cancelled' AND check_in<? AND check_out>?", [$end, $start]) as $r) $mark($r['unit_id'], $r['check_in'], $r['check_out']);
    foreach ($c->all('SELECT unit_id, start_date, end_date FROM blocks WHERE start_date<? AND end_date>?', [$end, $start]) as $r) $mark($r['unit_id'], $r['start_date'], $r['end_date']);
    $inv = [];
    foreach ($c->all('SELECT * FROM inventory_overrides WHERE date>=? AND date<?', [$start, $end]) as $r) $inv[$r['room_type_id'] . '|' . $r['date']] = $r;
    $over = [];
    foreach ($c->all('SELECT room_type_id, date, price FROM rate_overrides WHERE date>=? AND date<?', [$start, $end]) as $r) $over[$r['room_type_id']][$r['date']] = $r['price'];
    $out = [];
    foreach ($types as $t) {
        $nu = $n_units[$t['id']] ?? 0; $rows = [];
        for ($i = 0; $i < $days; $i++) {
            $iso = d_add($s, $i);
            $iv = $inv[$t['id'] . '|' . $iso] ?? null;
            $cap = (!$iv || $iv['rooms_to_sell'] === null) ? $nu : min($iv['rooms_to_sell'], $nu);
            $left = ($iv && $iv['closed']) ? 0 : max(0, $cap - ($used[$t['id'] . '|' . $iso] ?? 0));
            $rows[] = ['date' => $iso, 'left' => $left, 'price' => rate_for_day($t, $over[$t['id']] ?? [], $iso)];
        }
        $out[] = ['id' => $t['id'], 'name' => $t['name'], 'capacity' => $t['capacity'], 'days' => $rows];
    }
    return $out;
}
function _public_info(Db $c): array {
    $st = [];
    foreach ($c->all('SELECT key, value FROM settings') as $r) $st[$r['key']] = $r['value'];
    $digits = preg_replace('/\D/', '', $st['phone'] ?? '');
    if (strpos($digits, '0') === 0) $digits = '62' . substr($digits, 1);
    $ob = function_exists('ob_settings') && online_ready($c) ? ob_settings($c) : null;
    return ['name' => $st['property_name'] ?? '', 'whatsapp' => strlen($digits) >= 9 ? $digits : '', 'note' => $st['public_note'] ?? '',
        'online' => ($ob && $ob['enabled']) ? ['dp' => $ob['dp'], 'hold_min' => $ob['hold_min'], 'refund_days' => $ob['refund_days'],
            'terms' => ($ob['terms_text'] !== '' || $ob['terms_url'] !== '') ? ['text' => $ob['terms_text'] !== '' ? $ob['terms_text'] : 'Saya menyetujui syarat dan ketentuan', 'url' => $ob['terms_url']] : null] : null];
}
function public_calendar(array $q): array {
    $today = today();
    $start = qget($q, 'from', '') ?: $today;
    $s = max(parse_date($start), $today);
    $ds = qget($q, 'days', '60');
    try { $days = $ds === '' ? 60 : pyint($ds); } catch (PyValueError $e) { throw new ApiError(400, 'days harus angka'); }
    $days = min(max($days, 1), PUBLIC_MAX_DAYS);
    $c = connect();
    $hz = public_horizon($c);
    $days = max(1, min($days, d_diff(parse_date($hz), $s) + 1));
    $grid = _public_grid($c, $s, $days);
    [$los_step, $los_cap] = los_settings($c);
    return ['property' => _public_info($c), 'from' => $s, 'days' => $days, 'today' => $today, 'max_date' => $hz,
        'los' => ['step' => $los_step, 'cap' => $los_cap],
        'room_types' => array_map(fn($t) => ['id' => $t['id'], 'name' => $t['name'], 'capacity' => $t['capacity'],
            'days' => array_map(fn($d) => ['date' => $d['date'], 'available' => $d['left'] > 0, 'price' => $d['price']], $t['days'])], $grid)];
}
function public_availability(array $q): array {
    $ci = qget($q, 'check_in', ''); $co = qget($q, 'check_out', '');
    $d_ci = parse_date($ci); $d_co = parse_date($co);
    if ($d_co <= $d_ci) throw new ApiError(400, 'check_out harus setelah check_in');
    if ($d_ci < today()) throw new ApiError(400, 'check_in tidak boleh di masa lalu');
    $nights = d_diff($d_co, $d_ci);
    if ($nights > PUBLIC_MAX_NIGHTS) throw new ApiError(400, 'maksimal ' . PUBLIC_MAX_NIGHTS . ' malam per pencarian');
    $hz = public_horizon(connect());
    if ($co > $hz) throw new ApiError(400, 'Pemesanan baru dibuka sampai ' . $hz . '. Untuk tanggal lebih jauh, hubungi kami lewat WhatsApp.');
    $guests = qget($q, 'guests', '');
    if ($guests !== '') {
        if (!ctype_digit($guests) || (int)$guests < 1 || (int)$guests > 100) throw new ApiError(400, 'guests harus angka 1-100');
        $guests = (int)$guests;
    }
    $c = connect();
    $grid = _public_grid($c, $ci, $nights);
    [$los_step, $los_cap] = los_settings($c);
    $per = los_per_night($nights, $los_step, $los_cap);
    $out = [];
    foreach ($grid as $t) {
        $ok = true;
        foreach ($t['days'] as $d) if (!($d['left'] > 0)) { $ok = false; break; }
        $reason = $ok ? 'tersedia' : 'penuh';
        if ($ok && $guests !== '' && $guests > $t['capacity']) { $ok = false; $reason = 'melebihi kapasitas'; }
        $net = array_map(fn($d) => ['date' => $d['date'], 'price' => max(0, $d['price'] - $per)], $t['days']);
        $out[] = ['id' => $t['id'], 'name' => $t['name'], 'capacity' => $t['capacity'], 'available' => $ok, 'reason' => $reason,
            'total' => array_sum(array_column($net, 'price')), 'nights' => $net];
    }
    return ['property' => _public_info($c), 'check_in' => $ci, 'check_out' => $co, 'nights' => $nights, 'los_per_night' => $per, 'room_types' => $out];
}
function public_room_types(): array {
    $c = connect();
    return ['property' => _public_info($c), 'room_types' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'capacity' => $r['capacity'],
        'base_price' => $r['base_price'], 'weekend_price' => $r['weekend_price']], $c->all('SELECT * FROM room_types WHERE active=1 ORDER BY sort_order, id'))];
}
