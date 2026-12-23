<?php
// Sekali pakai (CLI): buat tabel Item List dan isi awal dari item PR yang sudah ada (kode lama tetap dipakai).
// Kalau satu kode dipakai untuk barang berbeda di versi PR yang berbeda, yang dipakai adalah versi PR terakhir.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once getenv('SIAKUN_API_FILE') ?: dirname(__DIR__) . '/siakun_app/api.php';
db()->exec("CREATE TABLE IF NOT EXISTS siakun_item_categories(code VARCHAR(10) PRIMARY KEY, name TEXT NOT NULL, created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
db()->exec("CREATE TABLE IF NOT EXISTS siakun_items(id CHAR(36) PRIMARY KEY, code VARCHAR(30) NOT NULL UNIQUE, category VARCHAR(10) NOT NULL, seq INT NOT NULL, name TEXT NOT NULL, name_key VARCHAR(255) NOT NULL UNIQUE, unit VARCHAR(30) NOT NULL DEFAULT '', created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), updated_by VARCHAR(100) NULL, updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), KEY(category)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
// Nama lengkap kategori (bisa diubah Admin/Director di menu Item List)
$CAT = ['ACC' => 'Accessories', 'APD' => 'Personal Protective Equipment (APD)', 'BL' => 'Bell', 'BSL' => 'Box Sign Lamp', 'CDT' => 'Conduit, Cable Duct & Fittings',
  'CP' => 'Control Panel', 'FRC' => 'Fire Resistant Cable (FRC)', 'HD' => 'Heat Detector', 'HS' => 'Horn Strobe & Back Box', 'PIPE' => 'Pipe, Fittings & Steel',
  'PNT' => 'Paint & Thinner', 'RS' => 'Releasing Station', 'STK' => 'Sticker & Label', 'TRD' => 'Trading Goods', 'WM' => 'Watermist System'];
$u = ['username' => 'system', 'name' => 'System (Item List)', 'role' => 'Admin'];
$out = tx(function () use ($CAT, $u) {
  $byCode = [];
  foreach (q("SELECT number, data FROM siakun_docs WHERE doc_type='PR' ORDER BY year, base_no, rev")->fetchAll() as $r) {
    $d = jdec($r['data']);
    foreach (($d['items'] ?? []) as $it) {
      $c = strtoupper(trim((string)($it['code'] ?? '')));
      if (!preg_match('/^AMS-([A-Z]+)-(\d{3})$/', $c, $m)) continue;
      $lines = array_values(array_filter(array_map('trim', explode("\n", (string)($it['note'] ?? ''))), 'strlen'));
      $byCode[$c] = ['cat' => $m[1], 'seq' => (int)$m[2], 'name' => trim(preg_replace('/\s+/u', ' ', (string)$it['desc'])), 'spec' => $lines[1] ?? '', 'unit' => trim((string)($it['unit'] ?? '')), 'from' => $r['number']];
    }
  }
  // nama sama untuk kode berbeda -> pakai spesifikasi (baris ke-2 Remarks) supaya tiap kode punya nama sendiri
  $names = [];
  foreach ($byCode as $c => $x) $names[mb_strtolower($x['name'])][] = $c;
  foreach ($names as $list) if (count($list) > 1) foreach ($list as $c) if ($byCode[$c]['spec'] !== '') $byCode[$c]['name'] = $byCode[$c]['spec'];
  foreach (array_unique(array_column($byCode, 'cat')) as $cat)
    q('INSERT IGNORE INTO siakun_item_categories(code,name,created_by,created_at) VALUES(?,?,?,?)', [$cat, $CAT[$cat] ?? $cat, 'system', now6()]);
  $ins = 0; $skip = [];
  ksort($byCode);
  foreach ($byCode as $c => $x) {
    if (one('SELECT 1 FROM siakun_items WHERE code=?', [$c])) { $skip[] = "$c (already in list)"; continue; }
    if (one('SELECT 1 FROM siakun_items WHERE name_key=?', [item_key($x['name'])])) { $skip[] = "$c {$x['name']} (same name already has a code)"; continue; }
    q('INSERT INTO siakun_items(id,code,category,seq,name,name_key,unit,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
      [uuid4(), $c, $x['cat'], $x['seq'], $x['name'], item_key($x['name']), $x['unit'], 'system', now6(), 'system', now6()]);
    $ins++;
  }
  // Barang di PR yang belum punya kode tapi kategorinya jelas (fitting SS316 -> PIPE), diberi nomor berikutnya
  foreach ([['PIPE', 'Tee 1/2" NPT SS316', 'Pcs'], ['PIPE', 'Elbow 1/2" NPT SS316', 'Pcs']] as [$cat, $nm, $un]) {
    if (one('SELECT 1 FROM siakun_items WHERE name_key=?', [item_key($nm)])) continue;
    $seq = (int)val('SELECT COALESCE(MAX(seq),0)+1 FROM siakun_items WHERE category=?', [$cat]);
    q('INSERT INTO siakun_items(id,code,category,seq,name,name_key,unit,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
      [uuid4(), 'AMS-' . $cat . '-' . str_pad((string)$seq, 3, '0', STR_PAD_LEFT), $cat, $seq, $nm, item_key($nm), $un, 'system', now6(), 'system', now6()]);
    $ins++;
  }
  audit($u, 'item', 'Item List created', "$ins items from existing PRs");
  return ['inserted' => $ins, 'skipped' => $skip];
});
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
foreach (q('SELECT code, name, unit FROM siakun_items ORDER BY category, seq')->fetchAll() as $r) echo $r['code'], ' | ', $r['name'], ' | ', $r['unit'], "\n";
