<?php
// Memuat pengaturan, pustaka, dan menyiapkan database.
define('APP_DIR', dirname(__DIR__));
require APP_DIR . '/config.php';
date_default_timezone_set(getenv('PMS_TZ') ?: CFG_TIMEZONE);
mb_internal_encoding('UTF-8');

function cfg_env(string $env, $default) { $v = getenv($env); return $v === false || $v === '' ? $default : $v; }
define('TRUST_PROXY', cfg_env('PMS_TRUST_PROXY', CFG_TRUST_PROXY ? '1' : '0') === '1');
define('EMBED_FROM', cfg_env('PMS_EMBED_FROM', CFG_EMBED_FROM));
define('DEBUG', cfg_env('PMS_DEBUG', CFG_DEBUG ? '1' : '0') === '1');
define('SETUP_CODE', (string)cfg_env('PMS_SETUP_CODE', CFG_SETUP_CODE));
define('ENABLE_RESET', cfg_env('PMS_ENABLE_RESET', CFG_ENABLE_RESET ? '1' : '0') === '1');

function resolve_db_path(): string {
    $env = getenv('PMS_DB');
    if ($env) return $env;
    if (CFG_DB_FILE !== '') return CFG_DB_FILE;
    $outside = dirname(APP_DIR) . '/pms-data';
    if ((is_dir($outside) || @mkdir($outside, 0750)) && is_writable($outside)) return $outside . '/pms.db';
    return APP_DIR . '/data/pms.db';
}
define('DB_PATH', resolve_db_path());

require __DIR__ . '/core.php';
require __DIR__ . '/bookings.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/finance.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/push.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/online.php';
require __DIR__ . '/ota.php';
require __DIR__ . '/finsub.php';
require __DIR__ . '/dist.php';
require __DIR__ . '/userbank.php';

function ensure_db(): void {
    $dir = dirname(DB_PATH);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (!is_file($dir . '/.htaccess')) { @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"); @file_put_contents($dir . '/index.html', ''); }
    if (!is_writable($dir)) throw new RuntimeException("Folder database tidak bisa ditulis: $dir. Ubah izin foldernya (755/775) atau isi CFG_DB_FILE di config.php.");
    $marker = DB_PATH . '.siap-v' . APP_VERSION;
    if (!file_exists(DB_PATH) || !file_exists($marker)) {
        init_db(false);
        @touch($marker);
    }
}
