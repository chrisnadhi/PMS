<?php
// PMS Lite (PHP) - notifikasi Web Push ke perangkat yang sudah memasang aplikasi.
// Tanpa pustaka luar dan tanpa layanan berbayar: enkripsi aes128gcm (RFC 8291) + VAPID (RFC 8292) memakai ekstensi openssl.
// Kunci VAPID dibuat otomatis sekali dan disimpan di tabel push_config (di database, bukan di folder web).

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_d(string $s): string {
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $r === false ? '' : $r;
}

function push_tables(Db $c): void {
    static $done = false;
    if ($done) return;
    $c->exec('CREATE TABLE IF NOT EXISTS push_config (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    $c->exec("CREATE TABLE IF NOT EXISTS push_subs (
        id           INTEGER PRIMARY KEY,
        endpoint     TEXT NOT NULL UNIQUE,
        p256dh       TEXT NOT NULL,
        auth         TEXT NOT NULL,
        user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        session_hash TEXT NOT NULL,
        topics       TEXT NOT NULL DEFAULT 'booking,expense',
        created_at   TEXT NOT NULL DEFAULT (datetime('now')))");
    $c->exec('CREATE INDEX IF NOT EXISTS idx_push_session ON push_subs(session_hash)');
    $done = true;
}

// ---------- kurva P-256 lewat openssl ----------
const EC_SPKI_PREFIX = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00";
function _pem(string $label, string $der): string { return "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n"; }
function ec_pub_pem(string $point): string { return _pem('PUBLIC KEY', EC_SPKI_PREFIX . $point); }
function ec_priv_pem(string $d, string $point): string {
    return _pem('EC PRIVATE KEY', "\x30\x77\x02\x01\x01\x04\x20" . $d . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00" . $point);
}
function ec_new() {
    $k = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k) throw new RuntimeException('OpenSSL tidak bisa membuat kunci (ekstensi openssl/konfigurasi belum siap)');
    return $k;
}
function ec_point($key): string {
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}
function der_sig_to_raw(string $der): string {
    $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$o + 1]);
        $parts[] = str_pad(ltrim(substr($der, $o + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $o += 2 + $len;
    }
    return $parts[0] . $parts[1];
}

// ---------- enkripsi isi pesan (RFC 8291, aes128gcm) ----------
// $as_key dan $salt hanya diisi saat pengujian dengan vektor uji RFC; produksi memakai kunci sementara acak.
function push_encrypt(string $payload, string $ua_pub, string $auth, $as_key = null, ?string $salt = null): string {
    if (strlen($ua_pub) !== 65 || $ua_pub[0] !== "\x04" || strlen($auth) !== 16) throw new RuntimeException('kunci langganan tidak valid');
    if (strlen($payload) > 3000) throw new RuntimeException('isi notifikasi terlalu panjang');
    $as_key = $as_key ?? ec_new();
    $as_pub = ec_point($as_key);
    $peer = openssl_pkey_get_public(ec_pub_pem($ua_pub));
    if (!$peer) throw new RuntimeException('kunci publik langganan ditolak openssl');
    $secret = openssl_pkey_derive($peer, $as_key, 32);
    if ($secret === false) throw new RuntimeException('ECDH gagal');
    $salt = $salt ?? random_bytes(16);
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $ua_pub . $as_pub, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) throw new RuntimeException('enkripsi gagal');
    return $salt . pack('N', 4096) . chr(65) . $as_pub . $ct . $tag;
}

// ---------- VAPID (RFC 8292) ----------
function push_vapid(Db $c): array {   // [kunci privat PEM, kunci publik base64url]
    push_tables($c);
    $get = fn() => [$c->val("SELECT v FROM push_config WHERE k='vapid_private'"), $c->val("SELECT v FROM push_config WHERE k='vapid_public'")];
    [$priv, $pub] = $get();
    if (!$priv || !$pub) {
        $k = ec_new();
        if (!openssl_pkey_export($k, $pem)) throw new RuntimeException('OpenSSL gagal mengekspor kunci');
        $c->run("INSERT OR IGNORE INTO push_config(k,v) VALUES('vapid_private',?)", [$pem]);
        $c->run("INSERT OR IGNORE INTO push_config(k,v) VALUES('vapid_public',?)", [b64u(ec_point($k))]);
        [$priv, $pub] = $get();
    }
    return [$priv, $pub];
}
function push_jwt(string $aud, string $priv_pem, string $sub): string {
    $h = b64u('{"typ":"JWT","alg":"ES256"}');
    $p = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign("$h.$p", $der, $priv_pem, OPENSSL_ALGO_SHA256)) throw new RuntimeException('tanda tangan VAPID gagal');
    return "$h.$p." . b64u(der_sig_to_raw($der));
}

// Hanya layanan push resmi peramban yang boleh dihubungi (mencegah server dipakai untuk menghubungi alamat lain).
function push_endpoint_ok(string $ep): bool {
    if (getenv('PMS_PUSH_ALLOW_ANY') === '1') return preg_match('#^https?://#', $ep) === 1;
    $u = parse_url($ep);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || (isset($u['port']) && (int)$u['port'] !== 443)) return false;
    $h = strtolower($u['host'] ?? '');
    if (in_array($h, ['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com'], true)) return true;
    foreach (['.push.services.mozilla.com', '.notify.windows.com', '.push.apple.com'] as $suf)
        if (strlen($h) > strlen($suf) && substr($h, -strlen($suf)) === $suf) return true;
    return false;
}

function push_post(string $endpoint, string $body, string $authz): int {   // kode HTTP; 0 = gagal terhubung
    $headers = ['Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 86400', 'Urgency: normal', 'Authorization: ' . $authz];
    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 8, 'ignore_errors' => true]]);
    @file_get_contents($endpoint, false, $ctx);
    return isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int)$m[1] : 0;
}

function push_deliver(Db $c, array $sub, array $msg, string $priv_pem): int {
    try {
        $u = parse_url($sub['endpoint']);
        $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        [, $pub] = push_vapid($c);
        $site = 'https://' . preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $jwt = push_jwt($aud, $priv_pem, $site);
        $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), b64u_d($sub['p256dh']), b64u_d($sub['auth']));
        $code = push_post($sub['endpoint'], $body, "vapid t=$jwt, k=$pub");
    } catch (Throwable $e) {
        error_log('PMS push: ' . $e->getMessage());
        return 0;
    }
    if ($code === 404 || $code === 410) $c->run('DELETE FROM push_subs WHERE id=?', [$sub['id']]);   // langganan sudah tidak berlaku
    elseif ($code >= 400 || $code === 0) error_log("PMS push: layanan push menjawab $code");
    return $code;
}

// ---------- isi pesan ----------
function _tgl_short(string $iso): string { [$y, $m, $d] = array_map('intval', explode('-', substr($iso, 0, 10))); return "$d " . BLN[$m - 1]; }
function push_msg_booking(Db $c, int $bid): ?array {
    $rows = _booking_rows($c, [$bid]);
    if (!$rows) return null;
    $b = $rows[0];
    $line = [$b['units'], _tgl_short($b['check_in']) . ' - ' . _tgl_short($b['check_out']) . " ({$b['nights']} malam)", SUMBER[$b['source']] ?? $b['source'], _rp($b['total_price'])];
    $on = online_info($c, $bid);
    if ($on) return ['title' => 'Booking online: ' . $b['guest_name'], 'body' => implode(' · ', array_filter($line, 'strlen')) . ' · menunggu DP ' . _rp($on['dp_amount']), 'url' => '/', 'tag' => 'booking-' . $bid];
    return ['title' => 'Pesanan baru: ' . $b['guest_name'], 'body' => implode(' · ', array_filter($line, 'strlen')), 'url' => '/', 'tag' => 'booking-' . $bid];
}
function push_msg_expense(Db $c, int $eid): ?array {
    $e = $c->one('SELECT e.*, k.name AS category FROM fin_entries e LEFT JOIN fin_categories k ON k.id=e.category_id WHERE e.id=?', [$eid]);
    if (!$e || $e['kind'] !== 'expense') return null;
    $line = [$e['description'], $e['category'] ?? '', 'dompet ' . $e['wallet'], $e['created_by_name'] ? 'oleh ' . $e['created_by_name'] : ''];
    return ['title' => 'Pengeluaran baru: ' . _rp($e['amount']), 'body' => implode(' · ', array_filter($line, 'strlen')), 'url' => '/', 'tag' => 'expense-' . $eid];
}

// ---------- penerima ----------
function push_recipients(Db $c, string $topic, string $cap, ?string $exclude_session): array {
    push_tables($c);
    $out = [];
    foreach ($c->all('SELECT p.*, u.role FROM push_subs p JOIN users u ON u.id=p.user_id AND u.active=1
                      JOIN sessions s ON s.token_hash=p.session_hash AND s.expires_at > ?', [now_utc()]) as $p) {
        if ($exclude_session !== null && hash_equals($p['session_hash'], $exclude_session)) continue;   // perangkat yang baru saja mencatat tidak perlu diberi tahu
        if (!in_array($topic, explode(',', $p['topics']), true)) continue;
        $caps = ROLE_CAPS[$p['role']] ?? [];
        if (!in_array($cap, $caps, true) && !($topic === 'expense' && in_array('spend', $caps, true))) continue;   // FO (izin 'spend') ikut diberi tahu soal pengeluaran
        $out[] = $p;
    }
    return $out;
}

function push_run(array $ev, ?string $exclude_session): void {
    [$topic, $id, $cap] = $ev;
    $c = connect();
    push_tables($c);
    if (isset($ev[3]) && is_array($ev[3])) $msg = $ev[3] + ['url' => '/', 'tag' => 'booking-change-' . $id . '-' . time()];   // perubahan pesanan
    else $msg = $topic === 'booking' ? push_msg_booking($c, $id) : push_msg_expense($c, $id);
    if (!$msg) return;
    $subs = push_recipients($c, $topic, $cap, $exclude_session);
    if (!$subs) return;
    [$priv] = push_vapid($c);
    foreach (array_slice($subs, 0, 20) as $s) push_deliver($c, $s, $msg, $priv);
}

// Dipanggil setelah permintaan berhasil. Pengiriman berjalan SETELAH jawaban dikirim ke pengguna, jadi tidak memperlambat penyimpanan.
function push_dispatch(string $method, array $r, array $res, ?array $user, ?string $token): void {
    if ($user && in_array($method, ['PATCH', 'DELETE'], true) && ($r[0] ?? '') === 'bookings' && count($r) === 2 && $res[0] < 400) {
        $note = $GLOBALS['PMS_CHANGE_NOTE'] ?? null;   // diisi update_booking(); null bila tidak ada perubahan jadwal/kamar
        if ($note) push_queue(['booking', (int)$r[1], 'view', $note], $token ? hash('sha256', $token) : null);
        return;
    }
    if (!$user || $method !== 'POST' || $res[0] >= 400 || !is_array($res[1] ?? null) || !isset($res[1]['id'])) return;
    $ev = null;
    if ($r === ['bookings']) $ev = ['booking', (int)$res[1]['id'], 'view'];
    elseif ($r === ['finance', 'entries']) $ev = ['expense', (int)$res[1]['id'], 'finance'];
    if (!$ev) return;
    push_queue($ev, $token ? hash('sha256', $token) : null);
}
function push_queue(array $ev, ?string $exclude): void {
    register_shutdown_function(function () use ($ev, $exclude) {
        ignore_user_abort(true);
        @set_time_limit(40);
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
        try { push_run($ev, $exclude); } catch (Throwable $e) { error_log('PMS push: ' . $e->getMessage()); }
    });
}

// ---------- API ----------
const PUSH_TOPICS = ['booking', 'expense'];
function _push_topics($v, array $user): string {
    $t = is_array($v) ? array_values(array_intersect(PUSH_TOPICS, $v)) : PUSH_TOPICS;
    $caps = ROLE_CAPS[$user['role']] ?? [];
    if (!in_array('finance', $caps, true) && !in_array('spend', $caps, true)) $t = array_values(array_diff($t, ['expense']));
    return implode(',', $t);
}
function push_public_key(array $user, ?string $token, array $q): array {
    return run_write(function (Db $c) use ($user, $q) {
        [, $pub] = push_vapid($c);
        $topics = null;
        $ep = qget($q, 'endpoint', '');
        if ($ep !== '') {
            $t = $c->val('SELECT topics FROM push_subs WHERE endpoint=? AND user_id=?', [$ep, $user['id']]);
            if ($t !== null) $topics = $t === '' ? [] : explode(',', $t);
        }
        return ['key' => $pub, 'topics' => $topics];
    });
}
function push_subscribe(array $user, ?string $token, array $b): array {
    $ep = (string)($b['endpoint'] ?? '');
    $p256 = (string)($b['keys']['p256dh'] ?? ''); $auth = (string)($b['keys']['auth'] ?? '');
    if (strlen($ep) < 20 || strlen($ep) > 600 || !push_endpoint_ok($ep)) throw new ApiError(400, 'alamat layanan notifikasi tidak dikenali');
    if (strlen(b64u_d($p256)) !== 65 || strlen(b64u_d($auth)) !== 16) throw new ApiError(400, 'kunci notifikasi tidak valid');
    if (!$token) throw new ApiError(401, 'Silakan masuk dulu.', 'auth');
    $sh = hash('sha256', $token);
    return run_write(function (Db $c) use ($user, $ep, $p256, $auth, $sh, $b) {
        push_tables($c);
        $cur = $c->one('SELECT topics, user_id FROM push_subs WHERE endpoint=?', [$ep]);
        $topics = array_key_exists('topics', $b) ? _push_topics($b['topics'], $user)
            : (($cur && (int)$cur['user_id'] === (int)$user['id']) ? _push_topics($cur['topics'] === '' ? [] : explode(',', $cur['topics']), $user) : _push_topics(null, $user));
        $c->run('INSERT INTO push_subs(endpoint,p256dh,auth,user_id,session_hash,topics) VALUES(?,?,?,?,?,?)
                 ON CONFLICT(endpoint) DO UPDATE SET p256dh=excluded.p256dh, auth=excluded.auth, user_id=excluded.user_id, session_hash=excluded.session_hash, topics=excluded.topics',
            [$ep, $p256, $auth, $user['id'], $sh, $topics]);
        // batas wajar per pengguna: simpan 10 perangkat terbaru
        $c->run('DELETE FROM push_subs WHERE user_id=? AND id NOT IN (SELECT id FROM push_subs WHERE user_id=? ORDER BY id DESC LIMIT 10)', [$user['id'], $user['id']]);
        return ['ok' => true, 'topics' => $topics === '' ? [] : explode(',', $topics)];
    });
}
function push_unsubscribe(array $user, array $b): array {
    $ep = (string)($b['endpoint'] ?? '');
    return run_write(function (Db $c) use ($user, $ep) { push_tables($c); return ['deleted' => $c->n('DELETE FROM push_subs WHERE endpoint=? AND user_id=?', [$ep, $user['id']])]; });
}
function push_test(array $user, ?string $token): array {
    if (!$token) throw new ApiError(401, 'Silakan masuk dulu.', 'auth');
    $c = connect(); push_tables($c);
    $subs = $c->all('SELECT * FROM push_subs WHERE session_hash=? AND user_id=?', [hash('sha256', $token), $user['id']]);
    if (!$subs) throw new ApiError(404, 'Perangkat ini belum mengaktifkan notifikasi.');
    [$priv] = push_vapid($c);
    $ok = 0; $fail = 0;
    foreach ($subs as $s) { $code = push_deliver($c, $s, ['title' => 'Tes notifikasi', 'body' => 'Notifikasi PMS Lite berfungsi di perangkat ini.', 'url' => '/', 'tag' => 'test'], $priv); ($code >= 200 && $code < 300) ? $ok++ : $fail++; }
    if (!$ok) throw new ApiError(502, 'Layanan notifikasi peramban tidak menerima pesan tes. Coba matikan lalu aktifkan lagi.');
    return ['sent' => $ok, 'failed' => $fail];
}
function push_forget_session(string $token_hash): void {
    try { $c = connect(); push_tables($c); $c->run('DELETE FROM push_subs WHERE session_hash=?', [$token_hash]); } catch (Throwable $e) {}
}

// Sekali jalan: perangkat FO yang sudah berlangganan sebelum FO boleh menerima notifikasi keuangan ikut diaktifkan topik pengeluarannya.
function push_migrate_fo_expense(): void {
    $c = connect();
    if ($c->val("SELECT 1 FROM settings WHERE key='push_fo_expense_v1'")) return;
    if (!$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='push_subs'")) return;   // belum ada yang berlangganan; topik penuh bila nanti memilih
    run_write(function (Db $c) {
        $c->run("UPDATE push_subs SET topics = topics || ',expense' WHERE (',' || topics || ',') NOT LIKE '%,expense,%' AND user_id IN (SELECT id FROM users WHERE role='fo')");
        $c->run("INSERT OR REPLACE INTO settings(key,value) VALUES('push_fo_expense_v1','1')");
    });
}
