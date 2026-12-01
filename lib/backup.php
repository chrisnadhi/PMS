<?php
// PMS Lite (PHP) - daftar dan unduh cadangan database lewat aplikasi (khusus admin).
// Cadangan terjadwal dibuat tools/backup.php di folder "cadangan" di samping database (di luar folder web).

function backup_dir(): string { return dirname(DB_PATH) . '/cadangan'; }
function backup_name_ok(string $n): bool { return preg_match('/^pms-\d{8}-\d{6}(-[0-9a-f]{4})?\.db$/D', $n) === 1; }

function backup_list(): array {
    $out = [];
    foreach (glob(backup_dir() . '/pms-*.db') ?: [] as $f) {
        $n = basename($f);
        if (!backup_name_ok($n)) continue;
        $out[] = ['name' => $n, 'size' => (int)@filesize($f), 'at' => date('Y-m-d H:i:s', (int)@filemtime($f))];
    }
    usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
    return ['backups' => $out];
}

// Salinan baru dari database yang sedang berjalan (VACUUM INTO: konsisten walau aplikasi sedang dipakai).
function backup_fresh(): string {
    $dir = backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) throw new ApiError(500, 'Folder cadangan tidak bisa dibuat.');
    $tmp = $dir . '/unduh-' . bin2hex(random_bytes(6)) . '.tmp';
    try {
        $pdo = new PDO('sqlite:' . DB_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
        $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $tmp) . "'");
        $data = file_get_contents($tmp);
    } finally { @unlink($tmp); }
    if ($data === false || $data === '') throw new ApiError(500, 'Cadangan gagal dibuat.');
    return $data;
}

function backup_download(array $user, array $q): array {
    $name = qget($q, 'name', '');
    if ($name === '') {
        $data = backup_fresh();
        $fname = 'pms-' . date('Ymd-His') . '.db';
    } else {
        if (!backup_name_ok($name)) throw new ApiError(400, 'nama cadangan tidak valid');
        $path = backup_dir() . '/' . $name;
        $data = is_file($path) ? file_get_contents($path) : false;
        if ($data === false) throw new ApiError(404, 'cadangan tidak ditemukan');
        $fname = $name;
    }
    audit($user, 'Unduh cadangan database (' . $fname . ')');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    return [200, $data, 'application/octet-stream'];
}
