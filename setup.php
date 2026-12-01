<?php
if (!defined('APP_DIR')) { http_response_code(404); exit; }   // hanya boleh dimuat lewat index.php
// Halaman pemasangan: membuat akun admin PERTAMA (atau mereset kata sandi bila CFG_ENABLE_RESET = true).
// Dilindungi kode rahasia CFG_SETUP_CODE dari config.php. Dimuat oleh index.php.
$msg = ''; $ok = false;
$exists = false;
$codeOk = strlen(SETUP_CODE) >= 8;
try {
    ensure_db();
    $exists = users_exist();
    $mode = $exists ? (ENABLE_RESET ? 'reset' : 'closed') : 'first';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $codeOk && $mode !== 'closed') {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') { $pu = parse_url($origin); $nl = ($pu['host'] ?? '') . (isset($pu['port']) ? ':' . $pu['port'] : ''); if (strcasecmp($nl, $_SERVER['HTTP_HOST'] ?? '') !== 0) throw new ApiError(403, 'Asal permintaan tidak dikenali.'); }
        $ip = client_ip(); $k = 'fail:setup:' . $ip; $now = time();
        $c = connect();
        $c->run("DELETE FROM rate_hits WHERE k LIKE 'fail:%' AND ts < ?", [$now - FAIL_WINDOW]);
        if ((int)$c->val('SELECT COUNT(*) FROM rate_hits WHERE k=?', [$k]) >= FAIL_LIMIT) throw new ApiError(429, 'Terlalu banyak percobaan yang salah. Coba lagi beberapa menit lagi.');
        if (!hash_equals(SETUP_CODE, (string)($_POST['code'] ?? ''))) {
            $c->run('INSERT INTO rate_hits(k, ts) VALUES(?,?)', [$k, $now]); usleep(400000);
            throw new ApiError(403, 'Kode pemasangan salah.');
        }
        $u = trim((string)($_POST['username'] ?? '')); $p = (string)($_POST['password'] ?? '');
        if ($p !== (string)($_POST['confirm'] ?? '')) throw new ApiError(400, 'Konfirmasi kata sandi tidak sama.');
        if ($mode === 'first') {
            $name = trim((string)($_POST['name'] ?? ''));
            run_write(fn($c) => create_user_tx($c, ['username' => $u, 'name' => $name, 'password' => $p], 'admin'));
            $msg = "Akun admin '$u' dibuat."; $ok = true;
        } else {
            reset_admin_password($u, $p);
            $msg = "Kata sandi '$u' diubah. Pengguna itu harus masuk lagi."; $ok = true;
        }
        $exists = true; $mode = ENABLE_RESET ? 'reset' : 'closed';
    }
} catch (ApiError $e) { $msg = $e->msg; $mode = $mode ?? 'closed'; }
catch (Throwable $e) { $msg = DEBUG ? $e->getMessage() : 'Terjadi kesalahan. Periksa izin folder database.'; $mode = $mode ?? 'closed'; }
$mode = $mode ?? 'closed';
header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY');
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Pemasangan · PMS Lite</title>
<style>
:root{--bg:#f6f7fb;--panel:#fff;--line:#e4e7ee;--text:#14192b;--muted:#6b7285;--accent:#3b5bdb;--danger:#d6336c;--okc:#0b7a3b}
@media (prefers-color-scheme: dark){:root{--bg:#10131c;--panel:#171b27;--line:#2a3040;--text:#e8ebf4;--muted:#8c93a8;--accent:#7c93ff;--okc:#4cd08a}}
*{box-sizing:border-box}body{margin:0;min-height:100dvh;display:grid;place-items:center;padding:16px;background:var(--bg);color:var(--text);font:16px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}
main{width:min(420px,100%);background:var(--panel);border:1px solid var(--line);border-radius:16px;padding:28px 24px;display:grid;gap:14px}
h1{margin:0;font-size:20px}p{margin:0;color:var(--muted);font-size:14px}form{display:grid;gap:12px}label{display:grid;gap:6px;font-size:13px;color:var(--muted)}
input{width:100%;font:inherit;font-size:16px;color:inherit;background:var(--bg);border:1px solid var(--line);border-radius:10px;padding:11px 13px}
button,.btn{font:inherit;font-weight:600;color:#fff;background:var(--accent);border:0;border-radius:10px;padding:12px;cursor:pointer;text-align:center;text-decoration:none}
.m{padding:9px 12px;border-radius:8px;font-size:14px}.m.e{color:var(--danger);background:color-mix(in srgb,var(--danger) 12%,var(--panel))}.m.o{color:var(--okc);background:color-mix(in srgb,var(--okc) 12%,var(--panel))}
code{background:var(--bg);padding:1px 5px;border-radius:4px}
</style></head><body><main>
<h1>Pemasangan PMS Lite</h1>
<?php if ($msg): ?><div class="m <?= $ok ? 'o' : 'e' ?>" role="alert"><?= h($msg) ?></div><?php endif; ?>
<?php if (!$codeOk): ?>
  <p>Sebelum membuat akun admin, isi kode pemasangan di file <code>config.php</code>:</p>
  <p><code>define('CFG_SETUP_CODE', 'kode-rahasia-anda');</code> (minimal 8 karakter). Simpan, lalu muat ulang halaman ini.</p>
<?php elseif ($mode === 'closed'): ?>
  <p>Akun sudah dibuat. Halaman ini dikunci.</p>
  <p>Lupa kata sandi? Ubah <code>CFG_ENABLE_RESET</code> menjadi <code>true</code> di <code>config.php</code>, muat ulang halaman ini, reset sandinya, lalu kembalikan ke <code>false</code>.</p>
  <a class="btn" href="/">Ke halaman masuk</a>
<?php else: ?>
  <p><?= $mode === 'first' ? 'Buat akun admin pertama. Pengguna lain bisa ditambahkan nanti dari menu Pengguna.' : 'Mode reset: masukkan nama pengguna yang ada dan kata sandi baru (admin baru dibuat bila namanya belum ada).' ?></p>
  <form method="post" autocomplete="off">
    <label>Kode pemasangan (dari config.php)<input name="code" type="password" required></label>
    <?php if ($mode === 'first'): ?><label>Nama lengkap<input name="name" type="text" placeholder="mis. Pemilik" required></label><?php endif; ?>
    <label>Nama pengguna<input name="username" type="text" value="<?= h($_POST['username'] ?? 'admin') ?>" autocapitalize="none" required></label>
    <label>Kata sandi (minimal 8 karakter)<input name="password" type="password" minlength="8" required></label>
    <label>Ulangi kata sandi<input name="confirm" type="password" minlength="8" required></label>
    <button>Simpan</button>
  </form>
<?php endif; ?>
<?php if ($ok): ?><a class="btn" href="/">Lanjut masuk</a><?php endif; ?>
</main></body></html>
