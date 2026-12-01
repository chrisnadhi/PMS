<?php
// Cadangan database. Jalankan dari Cron Jobs hPanel (mis. setiap hari pukul 02.00):
//   php /home/USER/domains/NAMA-DOMAIN/public_html/tools/backup.php
// Hasil: folder "cadangan" di samping file database, menyimpan 14 cadangan terakhir.
// Cadangan dibuat dengan VACUUM INTO sehingga konsisten walau aplikasi sedang dipakai.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/boot.php';
ensure_db();
$dir = dirname(DB_PATH) . '/cadangan';
if (!is_dir($dir) && !@mkdir($dir, 0750, true)) { fwrite(STDERR, "Gagal membuat folder $dir\n"); exit(1); }
$dest = $dir . '/pms-' . date('Ymd-His') . '.db';
if (file_exists($dest)) $dest = substr($dest, 0, -3) . '-' . bin2hex(random_bytes(2)) . '.db';
try {
    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
    $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $dest) . "'");
} catch (Throwable $e) { fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n"); exit(1); }
$files = glob($dir . '/pms-*.db') ?: []; sort($files);
foreach (array_slice($files, 0, max(0, count($files) - 14)) as $old) @unlink($old);
echo "OK: $dest (" . round(filesize($dest) / 1024) . " KB), tersimpan " . min(14, count($files)) . " cadangan\n";
