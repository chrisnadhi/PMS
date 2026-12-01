<?php
// PMS Lite (PHP) - pengguna, peran, login, sesi, riwayat aktivitas.

const ROLES = ['admin' => 'Admin', 'fo' => 'FO', 'viewer' => 'View only'];
const ROLE_CAPS = [
    'admin' => ['view', 'reports', 'book', 'manage', 'users', 'finance', 'spend'],
    'fo' => ['view', 'book', 'spend', 'finance'],   // FO: melihat semua keuangan, mencatat pengeluaran baru, tidak bisa mengubah/menghapus
    'viewer' => ['view', 'reports', 'finance'],
];
const SESSION_DAYS = 30;
const PBKDF2_ITER = 200000;
const COOKIE_NAME = 'pms_session';
const FAIL_LIMIT = 5;
const FAIL_WINDOW = 600;

function hash_password(string $pw, ?string $salt = null): string {
    $salt = $salt ?? random_bytes(16);
    return 'pbkdf2_sha256$' . PBKDF2_ITER . '$' . bin2hex($salt) . '$' . hash_pbkdf2('sha256', $pw, $salt, PBKDF2_ITER, 0, false);
}
function verify_password($pw, string $stored): bool {
    $p = explode('$', $stored);
    if (count($p) !== 4 || !ctype_xdigit($p[2]) || strlen($p[2]) % 2 || !ctype_digit($p[1])) return false;
    $calc = hash_pbkdf2('sha256', (string)($pw ?? ''), hex2bin($p[2]), (int)$p[1], 0, false);
    return hash_equals($calc, $p[3]);
}
function _dummy_hash(): string { static $h = null; return $h ??= hash_password('tidak-dipakai'); }
function now_utc(int $delta = 0): string { return gmdate('Y-m-d H:i:s', time() + $delta); }
function _check_password_rule($pw): void { if (!is_string($pw) || mb_strlen($pw) < 8) throw new ApiError(400, 'kata sandi minimal 8 karakter'); }
function _check_username($u): string {
    $u = is_string($u) ? trim($u) : '';
    if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/D', $u)) throw new ApiError(400, 'nama pengguna 3-32 karakter: huruf, angka, titik, garis bawah, atau strip');
    return $u;
}
function users_exist(): bool { return connect()->one('SELECT 1 FROM users LIMIT 1') !== null; }
function _public_user(array $r): array {
    $caps = ROLE_CAPS[$r['role']]; sort($caps);
    return ['id' => $r['id'], 'username' => $r['username'], 'name' => $r['display_name'], 'role' => $r['role'], 'role_label' => ROLES[$r['role']], 'caps' => $caps];
}
function _ensure_admin_left(Db $c): void {
    if ((int)$c->val("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1") < 1) throw new ApiError(400, 'harus ada minimal satu admin yang aktif');
}
function create_user_tx(Db $c, array $b, ?string $role = null): int {
    $username = _check_username($b['username'] ?? null);
    $name = str_or_empty(truthy($b['name'] ?? null) ? $b['name'] : ($b['display_name'] ?? ''));
    $role = $role ?? ($b['role'] ?? null);
    if ($name === '') throw new ApiError(400, 'nama lengkap wajib diisi');
    if (!is_string($role) || !isset(ROLES[$role])) throw new ApiError(400, 'peran harus admin, fo, atau viewer');
    _check_password_rule($b['password'] ?? null);
    if ($c->one('SELECT 1 FROM users WHERE username=?', [$username])) throw new ApiError(409, 'nama pengguna sudah dipakai');
    return $c->run('INSERT INTO users(username,display_name,role,password_hash) VALUES(?,?,?,?)', [$username, mb_substr($name, 0, 80), $role, hash_password($b['password'])]);
}
function create_user(array $b): array {
    return run_write(function (Db $c) use ($b) {
        $id = create_user_tx($c, $b);
        if (array_key_exists('invoice_bank', $b)) userbank_set($c, $id, $b['invoice_bank']);
        return ['id' => $id];
    });
}
function list_users(): array {
    $c = connect();
    $caps = []; foreach (ROLE_CAPS as $k => $v) { sort($v); $caps[$k] = $v; }
    $bank = userbank_ready($c) ? array_column($c->all('SELECT user_id, invoice_bank FROM user_bank'), 'invoice_bank', 'user_id') : [];
    return ['users' => array_map(fn($r) => array_merge(_public_user($r), ['active' => (bool)$r['active'], 'created_at' => $r['created_at'], 'invoice_bank' => $bank[$r['id']] ?? '']),
        $c->all('SELECT * FROM users ORDER BY active DESC, role, username')), 'roles' => ROLES, 'role_caps' => $caps];
}
function update_user($uid, array $b): array {
    return run_write(function (Db $c) use ($uid, $b) {
        $cur = $c->one('SELECT * FROM users WHERE id=?', [$uid]);
        if (!$cur) throw new ApiError(404, 'pengguna tidak ditemukan');
        $name = str_or_empty(array_key_exists('name', $b) ? $b['name'] : $cur['display_name']);
        $role = array_key_exists('role', $b) ? $b['role'] : $cur['role'];
        $active = array_key_exists('active', $b) ? (truthy($b['active']) ? 1 : 0) : $cur['active'];
        if ($name === '') throw new ApiError(400, 'nama lengkap wajib diisi');
        if (!is_string($role) || !isset(ROLES[$role])) throw new ApiError(400, 'peran harus admin, fo, atau viewer');
        $h = $cur['password_hash'];
        if (truthy($b['password'] ?? null)) { _check_password_rule($b['password']); $h = hash_password($b['password']); }
        $c->run('UPDATE users SET display_name=?, role=?, active=?, password_hash=? WHERE id=?', [mb_substr($name, 0, 80), $role, $active, $h, $uid]);
        _ensure_admin_left($c);
        if (array_key_exists('invoice_bank', $b)) userbank_set($c, $uid, $b['invoice_bank']);
        if (truthy($b['password'] ?? null) || !$active) $c->run('DELETE FROM sessions WHERE user_id=?', [$uid]);
        return ['id' => (int)$uid];
    });
}
function set_user_password($uid, $pw): void {
    _check_password_rule($pw);
    $h = hash_password($pw);
    run_write(function (Db $c) use ($uid, $h) {
        $c->run('UPDATE users SET password_hash=? WHERE id=?', [$h, $uid]);
        $c->run('DELETE FROM sessions WHERE user_id=?', [$uid]);
    });
}
function reset_admin_password(string $username, string $pw): void {
    $username = _check_username($username);
    _check_password_rule($pw);
    run_write(function (Db $c) use ($username, $pw) {
        $row = $c->one('SELECT id FROM users WHERE username=?', [$username]);
        if ($row) {
            $c->run('UPDATE users SET password_hash=?, active=1 WHERE id=?', [hash_password($pw), $row['id']]);
            $c->run('DELETE FROM sessions WHERE user_id=?', [$row['id']]);
        } else create_user_tx($c, ['username' => $username, 'name' => $username, 'password' => $pw], 'admin');
    });
}

// pembatasan percobaan masuk (disimpan di database karena PHP tidak punya memori bersama)
function check_login(string $ip, $username, $pw): array {
    $now = time(); $k = 'fail:' . $ip;
    $c = connect();
    $c->run("DELETE FROM rate_hits WHERE k LIKE 'fail:%' AND ts < ?", [$now - FAIL_WINDOW]);
    $recent = array_column($c->all('SELECT ts FROM rate_hits WHERE k=? ORDER BY ts', [$k]), 'ts');
    if (count($recent) >= FAIL_LIMIT) {
        $wait = intdiv($recent[0] + FAIL_WINDOW - $now, 60) + 1;
        throw new ApiError(429, "Terlalu banyak percobaan yang salah. Coba lagi dalam $wait menit.");
    }
    $u = $c->one('SELECT * FROM users WHERE username=? AND active=1', [trim((string)($username ?? ''))]);
    $ok = verify_password($pw, $u ? $u['password_hash'] : _dummy_hash());
    if (!($u && $ok)) {
        $c->run('INSERT INTO rate_hits(k, ts) VALUES(?,?)', [$k, $now]);
        usleep(400000);
        throw new ApiError(401, 'Nama pengguna atau kata sandi salah');
    }
    $c->run('DELETE FROM rate_hits WHERE k=?', [$k]);
    return $u;
}
function create_session($user_id, string $ua = ''): string {
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    run_write(function (Db $c) use ($token, $user_id, $ua) {
        $c->run('DELETE FROM sessions WHERE expires_at < ?', [now_utc()]);
        $c->run('INSERT INTO sessions(token_hash,user_id,expires_at,user_agent) VALUES(?,?,?,?)', [hash('sha256', $token), $user_id, now_utc(SESSION_DAYS * 86400), mb_substr($ua, 0, 200)]);
    });
    return $token;
}
function session_user($token): ?array {
    if (!$token || !is_string($token)) return null;
    return connect()->one('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.expires_at > ? AND u.active=1', [hash('sha256', $token), now_utc()]);
}
function session_user_by_id($uid): ?array { return connect()->one('SELECT * FROM users WHERE id=?', [$uid]); }
function drop_session($token): void {
    if (!$token) return;
    $h = hash('sha256', (string)$token);
    run_write(fn($c) => $c->run('DELETE FROM sessions WHERE token_hash=?', [$h]));
    push_forget_session($h);
}

function audit(?array $user, string $summary): void {
    try {
        run_write(function (Db $c) use ($user, $summary) {
            $c->run('INSERT INTO audit_log(user_id,username,summary,at) VALUES(?,?,?,?)', [$user['id'] ?? null, $user['username'] ?? null, mb_substr($summary, 0, 300), date('Y-m-d H:i:s')]);
            $c->run('DELETE FROM audit_log WHERE id < (SELECT MAX(id) FROM audit_log) - 5000');
        });
    } catch (Throwable $e) {}
}
function audit_list(array $q): array {
    $n = qget($q, 'limit', '100');
    try { $n = $n === '' ? 100 : pyint($n); } catch (PyValueError $e) { $n = 100; }
    $n = min(max($n, 1), 500);
    return ['log' => connect()->all('SELECT id, at, username, summary FROM audit_log ORDER BY id DESC LIMIT ?', [$n])];
}
function describe(string $method, array $r, $body, $res): string {
    $body = is_array($body) ? $body : []; $res = is_array($res) ? $res : [];
    $n = $r[1] ?? ''; $h = $r[0] ?? '';
    $nr = count($r);
    if ($h === 'bookings') {
        if ($nr === 1) return 'Pesanan baru #' . ($res['id'] ?? '') . ' - ' . ($body['guest_name'] ?? '');
        if ($nr === 3) return 'Pembayaran ' . _rp($body['amount'] ?? 0) . ' (' . (truthy($body['account'] ?? null) ? $body['account'] : 'tanpa rekening') . ") pada pesanan #$n";
        return ($method === 'DELETE' ? 'Batalkan' : 'Ubah') . " pesanan #$n";
    }
    if ($h === 'payments') return ($method === 'PATCH' ? 'Ubah' : 'Hapus') . " pembayaran #$n";
    if ($h === 'blocks') return $method === 'POST' ? 'Blokir kamar' : "Hapus blokir #$n";
    if ($h === 'bulk') return 'Bulk edit tarif/ketersediaan';
    if ($h === 'room-types') return ['POST' => 'Tambah tipe kamar', 'PATCH' => "Ubah tipe kamar #$n", 'DELETE' => "Hapus tipe kamar #$n"][$method] ?? "$method /" . implode('/', $r);
    if ($h === 'units') return ['POST' => 'Tambah unit kamar', 'PATCH' => "Ubah unit #$n", 'DELETE' => "Hapus unit #$n"][$method] ?? "$method /" . implode('/', $r);
    if ($h === 'settings') return 'Ubah data properti';
    if ($h === 'users') return $method === 'POST' ? 'Tambah pengguna ' . ($body['username'] ?? '') : "Ubah pengguna #$n";
    if ($h === 'password') return 'Ganti kata sandi sendiri';
    if ($h === 'finance') {
        $sub = $r[1] ?? '';
        if ($sub === 'entries') {
            if ($method === 'DELETE') return 'Hapus catatan keuangan #' . ($r[2] ?? '');
            $what = ['in' => 'pemasukan lain', 'transfer' => 'transfer antar dompet'][$body['type'] ?? ''] ?? 'pengeluaran/pembagian';
            $d = truthy($body['description'] ?? null) ? ' - ' . mb_substr((string)$body['description'], 0, 50) : '';
            return ($method === 'POST' ? 'Catat' : 'Ubah') . " $what " . _rp($body['amount'] ?? 0) . ' (' . ($body['wallet'] ?? '') . ")$d";
        }
        if ($sub === 'categories') return $method === 'POST' ? 'Tambah kategori keuangan' : 'Ubah kategori keuangan #' . ($r[2] ?? '');
        if ($sub === 'wallets') return 'Atur saldo awal dompet ' . ($r[2] ?? '');
    }
    return "$method /" . implode('/', $r);
}
