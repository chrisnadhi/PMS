<?php
// PMS Lite (PHP) - pintu masuk tunggal: halaman, API, kalender publik. Terjemahan dari kelas Handler di app.py.
require __DIR__ . '/lib/boot.php';

$S = ['public' => false, 'cookies' => [], 'location' => null, 'user' => null, 'r' => [], 'parsed' => null, 'bodyRead' => false];

function client_ip(): string {
    if (TRUST_PROXY) {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP'] as $h) { $v = trim($_SERVER[$h] ?? ''); if ($v !== '') return $v; }
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($xff !== '') { $p = explode(',', $xff); $v = trim(end($p)); if ($v !== '') return $v; }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}
function send_out(int $status, $body, string $ctype = 'application/json'): void {
    global $S;
    $data = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    http_response_code($status);
    header('Content-Type: ' . $ctype . '; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    if ($S['public']) {
        header($status === 200 && empty($S['nostore']) ? 'Cache-Control: public, max-age=30' : 'Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');
        header('Content-Security-Policy: frame-ancestors ' . (EMBED_FROM ?: '*'));
    } else {
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
    }
    foreach ($S['cookies'] as $ck) header('Set-Cookie: ' . $ck, false);
    if ($S['location']) header('Location: ' . $S['location']);
    echo $data;
}
function set_session_cookie(string $token): void {
    global $S;
    $S['cookies'][] = COOKIE_NAME . "=$token; Path=/; HttpOnly; SameSite=Lax; Max-Age=" . (SESSION_DAYS * 86400) . (is_https() ? '; Secure' : '');
}
function clear_session_cookie(): void { global $S; $S['cookies'][] = COOKIE_NAME . '=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0'; }
function read_body(): array {
    global $S;
    if (!$S['bodyRead']) {
        $S['bodyRead'] = true;
        $raw = file_get_contents('php://input', false, null, 0, 1000000);
        if ($raw === false || trim($raw) === '') $S['parsed'] = [];
        else {
            $j = json_decode($raw, true);
            if (!is_array($j)) throw new ApiError(400, 'JSON tidak valid');
            $S['parsed'] = $j;
        }
    }
    return $S['parsed'];
}
function login_ok(array $user): void {
    global $S;
    $S['user'] = $user;
    set_session_cookie(create_session($user['id'], $_SERVER['HTTP_USER_AGENT'] ?? ''));
    audit($user, 'Masuk');
}
function read_static(string $name): string {
    $s = @file_get_contents(APP_DIR . '/static/' . $name);
    if ($s === false) throw new ApiError(404, 'tidak ditemukan');
    return $s;
}

function public_route(array $parts, array $q, string $ip): array {
    global $S;
    $S['public'] = true;
    if (count($parts) === 4 && $parts[2] === 'booking-requests') { public_rate_check($ip); $S['nostore'] = true; return [200, online_status($parts[3])]; }
    if (!public_enabled()) throw new ApiError(404, 'Kalender publik sedang dimatikan.');
    public_rate_check($ip);
    if ($parts === ['kalender']) return [200, read_static('kalender.html'), 'text/html'];
    $r = array_slice($parts, 2);
    if ($r === ['calendar']) return [200, public_calendar($q)];
    if ($r === ['availability']) return [200, public_availability($q)];
    if ($r === ['room-types']) return [200, public_room_types()];
    throw new ApiError(404, 'endpoint tidak ditemukan');
}

function route(string $method, array $parts, array $q): array {
    global $S;
    $ip = client_ip();
    $token = $_COOKIE[COOKIE_NAME] ?? null;
    if ($method === 'GET' && count($parts) === 2 && $parts[0] === 'pesan') {   // halaman status pesanan tamu (tautan rahasia)
        $S['public'] = true; $S['nostore'] = true;
        if (!preg_match('/^[0-9a-f]{32}$/D', $parts[1])) throw new ApiError(404, 'tidak ditemukan');
        public_rate_check($ip);
        return [200, read_static('pesan.html'), 'text/html'];
    }
    if ($method === 'GET' && ($parts === ['kalender'] || array_slice($parts, 0, 2) === ['api', 'v1'])) return public_route($parts, $q, $ip);
    $user = session_user($token);
    $S['user'] = $user;
    if ($method !== 'GET') { // perlindungan CSRF: permintaan ubah-data harus berasal dari halaman ini sendiri
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && $origin !== 'null') {
            $pu = parse_url($origin);
            $netloc = ($pu['host'] ?? '') . (isset($pu['port']) ? ':' . $pu['port'] : '');
            if (strcasecmp($netloc, $_SERVER['HTTP_HOST'] ?? '') !== 0) throw new ApiError(403, 'asal permintaan tidak dikenali');
        } elseif ($origin === 'null') throw new ApiError(403, 'asal permintaan tidak dikenali');
    }
    if ($method === 'POST' && $parts === ['api', 'v1', 'booking-requests']) {   // pemesanan online oleh tamu, tanpa login
        $S['public'] = true; $S['nostore'] = true;
        public_rate_check($ip);
        return [200, online_create(read_body(), $ip)];
    }
    if ($method === 'GET' && !$parts) return [200, read_static($user ? 'index.html' : 'login.html'), 'text/html'];
    if (!$parts || !in_array($parts[0], ['api', 'invoice'], true)) throw new ApiError(404, 'tidak ditemukan');
    $need = function ($cap) use ($user) {
        if (!in_array($cap, ROLE_CAPS[$user['role']] ?? [], true)) throw new ApiError(403, 'Peran Anda tidak diizinkan melakukan ini.', 'forbidden');
    };
    if ($parts[0] === 'invoice') {
        if (!$user) { $S['location'] = '/'; return [302, '', 'text/plain']; }
        $need('view');
        if ($method === 'GET' && count($parts) === 2 && ctype_digit($parts[1])) return [200, render_invoice((int)$parts[1], $user), 'text/html'];
        throw new ApiError(404, 'tidak ditemukan');
    }
    $r = array_slice($parts, 1);
    $S['r'] = $r;
    // --- tanpa login ---
    if ($method === 'GET' && $r === ['version']) return [200, ['version' => APP_VERSION]];
    if ($method === 'GET' && $r === ['auth']) return [200, ['configured' => users_exist(), 'authed' => (bool)$user, 'can_setup' => false, 'user' => $user ? _public_user($user) : null]];
    if ($method === 'POST' && $r === ['login']) {
        $b = read_body();
        try { login_ok(check_login($ip, (string)($b['username'] ?? ''), (string)($b['password'] ?? ''))); }
        catch (ApiError $e) { if ($e->status === 401) audit(null, 'Gagal masuk (nama pengguna: ' . mb_substr((string)($b['username'] ?? ''), 0, 40) . ')'); throw $e; }
        return [200, ['ok' => true]];
    }
    if ($method === 'POST' && $r === ['setup']) throw new ApiError(403, 'Akun pertama dibuat lewat halaman /setup.php.');
    if ($method === 'POST' && $r === ['logout']) { drop_session($token); clear_session_cookie(); return [200, ['ok' => true]]; }
    if (!$user) throw new ApiError(401, 'Silakan masuk dulu.', 'auth');
    // --- wajib login ---
    $head = $r[0] ?? '';
    if ($head === 'finance') return finance_route($method, $r, $q, 'read_body', $user);
    if ($method === 'GET') $need(in_array($head, ['users', 'audit'], true) ? 'users' : ($head === 'report' ? 'reports' : 'view'));
    elseif ($r === ['password'] || $head === 'push') { $need('view'); }
    elseif (in_array($head, ['room-types', 'units', 'bulk', 'settings'], true)) $need('manage');
    elseif ($head === 'users') $need('users');
    else $need('book');
    $n = count($r);
    $isId = fn($i) => isset($r[$i]) && ctype_digit($r[$i]);
    if ($method === 'POST' && $r === ['password']) {
        $b = read_body();
        try { check_login($ip, $user['username'], (string)($b['current'] ?? '')); }
        catch (ApiError $e) { if ($e->status === 401) throw new ApiError(401, 'Kata sandi sekarang salah.'); throw $e; }
        set_user_password($user['id'], $b['new'] ?? null);
        set_session_cookie(create_session($user['id'], $_SERVER['HTTP_USER_AGENT'] ?? ''));
        return [200, ['ok' => true]];
    }
    if ($head === 'backups' && $method === 'GET') {   // cadangan database: khusus admin
        $need('manage');
        if ($r === ['backups']) return [200, backup_list()];
        if ($r === ['backups', 'download']) return backup_download($user, $q);
    }
    if ($head === 'push') {   // notifikasi perangkat: kunci publik, langganan, berhenti, tes
        if ($method === 'GET' && $r === ['push', 'key']) return [200, push_public_key($user, $token, $q)];
        if ($method === 'POST' && $r === ['push', 'subscribe']) return [200, push_subscribe($user, $token, read_body())];
        if ($method === 'POST' && $r === ['push', 'unsubscribe']) return [200, push_unsubscribe($user, read_body())];
        if ($method === 'POST' && $r === ['push', 'test']) return [200, push_test($user, $token)];
    }
    if ($method === 'GET' && $r === ['settings']) return [200, get_settings()];
    if ($method === 'PATCH' && $r === ['settings']) return [200, update_settings(read_body())];
    if ($method === 'GET' && $r === ['calendar']) return [200, calendar($q)];
    if ($method === 'GET' && $r === ['today']) return [200, today_view($q)];
    if ($method === 'GET' && $r === ['report']) return [200, report($q)];
    if ($method === 'GET' && $r === ['availability']) return [200, availability($q)];
    if ($method === 'GET' && $r === ['quote']) {
        $rt = qget($q, 'room_type_id', ''); $ci = qget($q, 'check_in', ''); $co = qget($q, 'check_out', '');
        if (!preg_match('/^\s*[+-]?\d+\s*$/', $rt) || $ci === '' || $co === '') throw new ApiError(400, 'parameter: room_type_id, check_in, check_out');
        return [200, quote(connect(), (int)$rt, $ci, $co, qget($q, 'los', '1') !== '0')];
    }
    if ($method === 'GET' && $r === ['guests']) return [200, search_guests($q)];
    if ($method === 'GET' && $r === ['bookings']) return [200, list_bookings($q)];
    if ($method === 'POST' && $r === ['bookings']) return [201, create_booking(read_body())];
    if ($method === 'GET' && $r === ['guest-list']) return [200, guest_list($q)];
    if ($method === 'GET' && $r === ['users']) return [200, list_users()];
    if ($method === 'POST' && $r === ['users']) return [201, create_user(read_body())];
    if ($method === 'PATCH' && $n === 2 && $r[0] === 'users' && $isId(1)) return [200, update_user((int)$r[1], read_body())];
    if ($method === 'GET' && $r === ['audit']) return [200, audit_list($q)];
    if ($n === 2 && $r[0] === 'payments' && $isId(1)) {
        if ($method === 'PATCH') return [200, update_payment((int)$r[1], read_body())];
        if ($method === 'DELETE') return [200, delete_payment((int)$r[1])];
    }
    if ($n >= 2 && $r[0] === 'bookings' && $isId(1)) {
        $bid = (int)$r[1];
        if ($method === 'GET' && $n === 2) return [200, get_booking($bid)];
        if ($method === 'PATCH' && $n === 2) return [200, update_booking($bid, read_body())];
        if ($method === 'DELETE' && $n === 2) return [200, cancel_booking($bid)];
        if ($method === 'POST' && array_slice($r, 2) === ['payments']) return [201, add_payment($bid, read_body())];
        if (array_slice($r, 2) === ['ota-payout']) {   // pencairan uang OTA ke rekening: khusus admin
            $need('manage');
            if ($method === 'POST') return [200, ota_payout($bid, read_body(), $user)];
            if ($method === 'DELETE') return [200, ota_payout_undo($bid)];
        }
        if ($method === 'POST' && array_slice($r, 2) === ['online-extend']) return [200, online_extend($bid, (read_body())['minutes'] ?? 60)];
    }
    if ($method === 'POST' && $r === ['bulk']) return [200, bulk_edit(read_body())];
    if ($method === 'POST' && $r === ['room-types']) return [201, create_room_type(read_body())];
    if ($method === 'POST' && $r === ['units']) return [201, create_units(read_body())];
    if ($n === 2 && in_array($r[0], ['room-types', 'units'], true) && $isId(1)) {
        $rid = (int)$r[1]; $tbl = $r[0];
        if ($method === 'PATCH') return [200, $tbl === 'room-types' ? update_room_type($rid, read_body()) : update_unit($rid, read_body())];
        if ($method === 'DELETE') return [200, $tbl === 'room-types' ? delete_room_type($rid) : delete_unit($rid)];
    }
    if ($method === 'POST' && $r === ['blocks']) return [201, create_block(read_body())];
    if ($method === 'DELETE' && $n === 2 && $r[0] === 'blocks' && $isId(1)) return [200, delete_block((int)$r[1])];
    throw new ApiError(404, "endpoint tidak ditemukan: $method /api/" . implode('/', $r));
}

// ---------- jalankan ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$parts = array_values(array_filter(explode('/', rawurldecode($path)), 'strlen'));
if ($parts && $parts[0] === 'index.php') array_shift($parts);

// Berkas aplikasi-web (ikon, manifest, service worker): publik tanpa login, hanya dari daftar ini.
$PWA = ['manifest.webmanifest' => ['manifest.webmanifest', 'application/manifest+json', 3600], 'sw.js' => ['sw.js', 'application/javascript', 0],
    'icon.svg' => ['icon.svg', 'image/svg+xml', 86400], 'icon-192.png' => ['icon-192.png', 'image/png', 86400],
    'icon-512.png' => ['icon-512.png', 'image/png', 86400], 'icon-maskable-512.png' => ['icon-maskable-512.png', 'image/png', 86400],
    'apple-touch-icon.png' => ['apple-touch-icon.png', 'image/png', 86400], 'favicon.ico' => ['favicon.png', 'image/png', 86400]];
if ($method === 'GET' && count($parts) === 1 && isset($PWA[$parts[0]]) && is_file(APP_DIR . '/static/pwa/' . $PWA[$parts[0]][0])) {
    [$f, $ct, $age] = $PWA[$parts[0]];
    $path = APP_DIR . '/static/pwa/' . $f;
    // selalu divalidasi ulang (ETag dari ukuran+waktu ubah): mengganti ikon/manifest di server langsung terbaca, tanpa mengunduh ulang bila tidak berubah
    $etag = '"' . dechex(filemtime($path)) . '-' . dechex(filesize($path)) . '"';
    header('Content-Type: ' . $ct); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-cache'); header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    readfile($path); exit;
}

try {
    if ($parts === ['setup.php']) { require APP_DIR . '/setup.php'; exit; }
    ensure_db();
    if (!online_ready(connect())) online_tables(connect());
    if (!ota_ready(connect())) ota_tables(connect());
    if (!userbank_ready(connect())) userbank_tables(connect());
    push_migrate_fo_expense();
    finsub_boot();
    online_expire_due();
    if ($method === 'OPTIONS') {
        if ($parts && array_slice($parts, 0, 2) === ['api', 'v1']) {
            http_response_code(204);
            header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: GET, OPTIONS'); header('Access-Control-Max-Age: 86400');
            exit;
        }
        send_out(404, ['error' => 'tidak ditemukan']); exit;
    }
    if (!in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true)) { send_out(405, ['error' => 'metode tidak didukung']); exit; }
    $res = route($method, $parts, $_GET);
    if ($method !== 'GET' && $S['user'] && $res[0] < 400 && $S['r'] && !in_array($S['r'][0], ['login', 'setup', 'logout', 'push'], true)) {
        audit($S['user'], describe($method, $S['r'], $S['parsed'], $res[1]));
    }
    send_out($res[0], $res[1], $res[2] ?? 'application/json');
    if ($method !== 'GET' && $S['user'] && $S['r']) push_dispatch($method, $S['r'], $res, $S['user'], $_COOKIE[COOKIE_NAME] ?? null);
} catch (ApiError $e) {
    send_out($e->status, ['error' => $e->msg, 'code' => $e->ecode]);
} catch (Throwable $e) {
    error_log('PMS: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    send_out(500, ['error' => DEBUG ? 'server error: ' . $e->getMessage() : 'Terjadi kesalahan di server.']);
}
