<?php
// Sekali pakai: impor PR / PO / DO lama (dari workbook Excel) ke tabel siakun_docs.
// Pemakaian (CLI): php import_purchase.php /path/import.json.gz [--fresh]
//  --fresh : hapus dulu dokumen hasil impor sebelumnya (data.legacy=true), lalu impor ulang.
// Dokumen yang dibuat di SiAkun tidak pernah disentuh.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
putenv('SIAKUN_API_RUN=');
require_once getenv('SIAKUN_API_FILE') ?: (is_file(__DIR__ . '/api.php') ? __DIR__ . '/api.php' : dirname(__DIR__) . '/siakun_app/api.php');

$file = $argv[1] ?? ''; $fresh = in_array('--fresh', $argv, true);
if (!is_file($file)) { fwrite(STDERR, "file tidak ada\n"); exit(1); }
$raw = file_get_contents($file);
if (substr($raw, 0, 2) === "\x1f\x8b") $raw = gzdecode($raw);
$P = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
if (!is_array($P) || !isset($P['docs'])) { fwrite(STDERR, "isi file tidak valid\n"); exit(1); }

// tabel
db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS siakun_docs(
  id CHAR(36) PRIMARY KEY, doc_type VARCHAR(4) NOT NULL, year INT NOT NULL, base_no INT NOT NULL, rev INT NOT NULL DEFAULT 0,
  ym CHAR(6) NOT NULL, number VARCHAR(100) NOT NULL, doc_date DATE NULL, party TEXT NOT NULL, contact_id CHAR(36) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Draft', currency VARCHAR(8) NOT NULL DEFAULT 'IDR', total DECIMAL(24,6) NOT NULL DEFAULT 0,
  signed_date DATE NULL, data LONGTEXT NOT NULL, snapshot LONGTEXT NULL,
  created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_by VARCHAR(100) NULL, updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY d_uq(doc_type,year,base_no,rev), KEY(contact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
SQL);

function norm(string $s): string {
  $s = strtolower($s); $s = preg_replace('/\(.*?\)/', ' ', $s);
  $s = preg_replace('/\b(pt|cv|tbk|pte|ltd|bapak|ibu)\b\.?/', ' ', $s);
  return preg_replace('/[^a-z0-9]+/', '', $s);
}
$who = 'import';
$out = tx(function () use ($P, $fresh, $who) {
  if ($fresh) q("DELETE FROM siakun_docs WHERE JSON_EXTRACT(data,'$.legacy')=true");
  // kontak supplier baru
  $made = [];
  foreach ($P['new_contacts'] as $c) {
    $names = array_merge([$c['name']], $c['aliases'] ?? []);
    $exists = false;
    foreach (q('SELECT id,name FROM siakun_contacts')->fetchAll() as $r) foreach ($names as $n) if (norm($r['name']) === norm($n)) $exists = true;
    if ($exists) continue;
    q('INSERT INTO siakun_contacts(id,name,types,tax_status,npwp,address,pics,bank_name,bank_account,bank_holder,top,notes,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [uuid4(), $c['name'], jenc(['Supplier']), '', '', '', '[]', '', '', '', '', '', $who, now6(), $who, now6()]);
    $made[] = $c['name'];
  }
  $contacts = q('SELECT id,name FROM siakun_contacts')->fetchAll();
  $alias = [];
  foreach ($P['new_contacts'] as $c) foreach ($c['aliases'] ?? [] as $al) $alias[norm($al)] = norm($c['name']);
  $find = function (string $name) use ($contacts, $alias): ?string {
    $k = norm($name); $k = $alias[$k] ?? $k;
    foreach ($contacts as $r) if (norm($r['name']) === $k) return $r['id'];
    return null;
  };
  $ins = 0; $skip = 0; $nocontact = [];
  foreach ($P['docs'] as $d) {
    if (one('SELECT 1 FROM siakun_docs WHERE doc_type=? AND year=? AND base_no=? AND rev=?', [$d['type'], $d['year'], $d['base_no'], $d['rev']])) { $skip++; continue; }
    $cid = null;
    if ($d['type'] === 'PO') { $cid = $find($d['party']); if ($cid === null) $nocontact[$d['party']] = 1; }
    q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [uuid4(), $d['type'], $d['year'], $d['base_no'], $d['rev'], $d['ym'], $d['number'], $d['doc_date'], $d['party'], $cid, $d['status'], $d['currency'] ?: 'IDR', $d['total'] ?: 0, $d['signed_date'], jenc($d['data']), $d['snapshot'], $who, now6(), $who, now6()]);
    $ins++;
  }
  // tautan PO -> PR (rantai nomor PR) dan DO -> PO
  $latest = function (string $t, int $base): ?array { return one("SELECT id,number FROM siakun_docs WHERE doc_type=? AND base_no=? ORDER BY rev DESC LIMIT 1", [$t, $base]); };
  foreach (q("SELECT id,data FROM siakun_docs WHERE doc_type='PO' AND JSON_EXTRACT(data,'$.legacy')=true")->fetchAll() as $r) {
    $data = jdec($r['data']);
    if (!empty($data['pr_base']) && ($pr = $latest('PR', (int)$data['pr_base']))) { $data['pr_id'] = $pr['id']; $data['pr_number'] = $pr['number']; q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($data), $r['id']]); }
  }
  $unlinked = [];
  foreach (q("SELECT id,number,data FROM siakun_docs WHERE doc_type='DO' AND JSON_EXTRACT(data,'$.legacy')=true")->fetchAll() as $r) {
    $data = jdec($r['data']);
    foreach ($data['sections'] as &$sec) foreach ($sec['items'] as &$it) {
      if (!empty($it['po_base'])) {
        $po = one("SELECT id,number FROM siakun_docs WHERE doc_type='PO' AND base_no=? AND status<>'Revised' ORDER BY rev DESC LIMIT 1", [(int)$it['po_base']]);
        if ($po) { $it['po_id'] = $po['id']; $it['po_number'] = $po['number']; }
      } else $unlinked[] = $r['number'] . ' item ' . $it['no'] . ': ' . $it['desc'];
    }
    unset($sec, $it);
    q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($data), $r['id']]);
  }
  foreach ($P['counters'] as $t => $n) {
    q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,2026,?) ON DUPLICATE KEY UPDATE last_no=GREATEST(last_no,VALUES(last_no))', [$t, (int)$n]);
  }
  return ['inserted' => $ins, 'skipped' => $skip, 'contacts_created' => $made, 'po_without_contact' => array_keys($nocontact), 'do_items_unlinked' => $unlinked];
});
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
foreach (q("SELECT doc_type, ym, status, currency, COUNT(*) n, SUM(total) t FROM siakun_docs GROUP BY doc_type, ym, status, currency ORDER BY doc_type, ym, status")->fetchAll() as $r)
  echo $r['doc_type'], ' ', $r['ym'], ' ', $r['status'], ' ', $r['currency'], ' n=', $r['n'], ' total=', number_format((float)$r['t'], 0, '.', ','), "\n";
foreach (q("SELECT doc_type,year,last_no FROM siakun_doc_counters ORDER BY doc_type")->fetchAll() as $r) echo 'counter ', $r['doc_type'], ' ', $r['year'], ' = ', $r['last_no'], "\n";
