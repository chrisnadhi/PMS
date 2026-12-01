<?php
// PMS Lite (PHP) - subkategori pengeluaran (mis. Operasional → Laundry, Konsumsi, Gas & galon).
// Disimpan di tabel tambahan supaya skema bersama tidak berubah: fin_subcats (daftar) dan fin_entry_sub (catatan → subkategori).

const FINSUB_DEFAULTS = ['Operasional' => ['Laundry', 'Konsumsi', 'Gas & galon', 'Listrik', 'Perlengkapan', 'Lainnya']];
// kata kunci untuk "tebak otomatis" catatan lama (dicocokkan ke keterangan, huruf kecil)
const FINSUB_WORDS = [
    'laundry' => ['laundry', 'londri'],
    'konsumsi' => ['roti', 'indomie', 'mie ', 'telur', 'kopi', 'teh', 'gula', 'beras', 'susu', 'snack', 'minum', 'makan', 'sarapan'],
    'gas & galon' => ['gas', 'galon'],
    'listrik' => ['listrik', 'token', 'pln'],
    'perlengkapan' => ['trashbag', 'baygon', 'sunlight', 'sabun', 'tisu', 'tissue', 'kanebo', 'plastik', 'sapu', 'pel ', 'logistik'],
];

function finsub_tables(Db $c): void {
    $c->exec("CREATE TABLE IF NOT EXISTS fin_subcats (
        id INTEGER PRIMARY KEY, category_id INTEGER NOT NULL REFERENCES fin_categories(id) ON DELETE CASCADE,
        name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0)");
    $c->exec("CREATE TABLE IF NOT EXISTS fin_entry_sub (
        entry_id INTEGER PRIMARY KEY REFERENCES fin_entries(id) ON DELETE CASCADE,
        sub_id INTEGER NOT NULL REFERENCES fin_subcats(id) ON DELETE CASCADE)");
    $c->exec('CREATE INDEX IF NOT EXISTS idx_fes_sub ON fin_entry_sub(sub_id)');
}
function finsub_ready(Db $c): bool {
    static $r = false;
    if (!$r) $r = (bool)$c->val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='fin_entry_sub'");
    return $r;
}
// dipanggil sekali saat start: membuat tabel dan mengisi subkategori bawaan satu kali saja
function finsub_boot(): void {
    $c = connect();
    if (finsub_ready($c) && $c->val("SELECT 1 FROM settings WHERE key='finsub_seed_v1'")) return;
    run_write(function (Db $c) {
        finsub_tables($c);
        if ($c->val("SELECT 1 FROM settings WHERE key='finsub_seed_v1'")) return;
        foreach (FINSUB_DEFAULTS as $cat => $subs) {
            $cid = $c->val("SELECT id FROM fin_categories WHERE name=? AND kind='expense'", [$cat]);
            if (!$cid) continue;
            foreach ($subs as $i => $n) $c->run('INSERT INTO fin_subcats(category_id,name,sort_order) VALUES(?,?,?)', [$cid, $n, $i]);
        }
        $c->run("INSERT INTO settings(key,value) VALUES('finsub_seed_v1','1')");
    });
}
function finsub_list(Db $c): array {
    if (!finsub_ready($c)) return [];
    $used = array_flip(array_column($c->all('SELECT DISTINCT sub_id FROM fin_entry_sub'), 'sub_id'));
    return array_map(fn($r) => ['id' => (int)$r['id'], 'category_id' => (int)$r['category_id'], 'name' => $r['name'], 'active' => (bool)$r['active'], 'used' => isset($used[$r['id']])],
        $c->all('SELECT id, category_id, name, active FROM fin_subcats ORDER BY category_id, sort_order, id'));
}
function finsub_create(array $b): array {
    $name = str_or_empty($b['name'] ?? ''); $cid = (int)($b['category_id'] ?? 0);
    if ($name === '' || mb_strlen($name) > 30) throw new ApiError(400, 'nama subkategori wajib diisi (maks. 30 huruf)');
    return run_write(function (Db $c) use ($name, $cid) {
        finsub_tables($c);
        if (!$c->one("SELECT 1 FROM fin_categories WHERE id=? AND kind='expense'", [$cid])) throw new ApiError(400, 'kategori biaya tidak ditemukan');
        if ($c->one('SELECT 1 FROM fin_subcats WHERE category_id=? AND lower(name)=lower(?)', [$cid, $name])) throw new ApiError(409, 'subkategori itu sudah ada');
        $n = (int)$c->val('SELECT COALESCE(MAX(sort_order),0)+1 FROM fin_subcats WHERE category_id=?', [$cid]);
        return ['id' => $c->run('INSERT INTO fin_subcats(category_id,name,sort_order) VALUES(?,?,?)', [$cid, $name, $n])];
    });
}
function finsub_update($sid, array $b): array {
    return run_write(function (Db $c) use ($sid, $b) {
        finsub_tables($c);
        $cur = $c->one('SELECT * FROM fin_subcats WHERE id=?', [$sid]);
        if (!$cur) throw new ApiError(404, 'subkategori tidak ditemukan');
        $name = str_or_empty(array_key_exists('name', $b) ? $b['name'] : $cur['name']);
        if ($name === '' || mb_strlen($name) > 30) throw new ApiError(400, 'nama subkategori wajib diisi (maks. 30 huruf)');
        $active = truthy(array_key_exists('active', $b) ? $b['active'] : (bool)$cur['active']) ? 1 : 0;
        if ($c->one('SELECT 1 FROM fin_subcats WHERE category_id=? AND lower(name)=lower(?) AND id<>?', [$cur['category_id'], $name, $sid])) throw new ApiError(409, 'subkategori itu sudah ada');
        $c->run('UPDATE fin_subcats SET name=?, active=? WHERE id=?', [$name, $active, $sid]);
        return ['id' => (int)$sid];
    });
}
// menyimpan pilihan subkategori sebuah catatan (dipanggil setelah catatan dibuat/diubah)
function finsub_set(Db $c, int $eid, ?int $cat_id, $sub): void {
    if (!finsub_ready($c)) { if (!truthy($sub)) return; finsub_tables($c); }
    $c->run('DELETE FROM fin_entry_sub WHERE entry_id=?', [$eid]);
    if (!truthy($sub) || !$cat_id) return;
    $sid = (int)$sub;
    if (!$c->one('SELECT 1 FROM fin_subcats WHERE id=? AND category_id=?', [$sid, $cat_id])) throw new ApiError(400, 'subkategori tidak cocok dengan kategorinya');
    $c->run('INSERT INTO fin_entry_sub(entry_id, sub_id) VALUES(?,?)', [$eid, $sid]);
}
// isi subkategori catatan lama yang masih kosong, berdasarkan kata di keterangan
function finsub_autoassign(): array {
    return run_write(function (Db $c) {
        finsub_tables($c);
        $subs = $c->all('SELECT id, category_id, name FROM fin_subcats WHERE active=1');
        $by = []; foreach ($subs as $s) $by[$s['category_id']][] = $s;
        $done = 0; $skip = 0;
        foreach ($c->all("SELECT e.id, e.category_id, e.description FROM fin_entries e WHERE e.kind='expense' AND e.category_id IS NOT NULL
                          AND NOT EXISTS (SELECT 1 FROM fin_entry_sub s WHERE s.entry_id=e.id)") as $e) {
            if (empty($by[$e['category_id']])) continue;
            $d = mb_strtolower($e['description']) . ' ';
            $pick = null;
            foreach ($by[$e['category_id']] as $s) {
                $key = mb_strtolower($s['name']);
                $words = FINSUB_WORDS[$key] ?? [$key];
                foreach ($words as $w) if (mb_strpos($d, $w) !== false) { $pick = $s['id']; break 2; }
            }
            if ($pick) { $c->run('INSERT INTO fin_entry_sub(entry_id, sub_id) VALUES(?,?)', [$e['id'], $pick]); $done++; } else $skip++;
        }
        return ['assigned' => $done, 'unmatched' => $skip];
    });
}
