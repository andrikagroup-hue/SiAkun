<?php
// Sekali pakai (CLI): koreksi format PR lama hasil impor — satu format kolom untuk semua PR.
// Pemakaian: php fix_pr_format.php /path/payload.json
// payload = {"<nomor PR>": {"total_note": "...", "strike": [no,...], "set": {"<item no>": {"price": n, "total": n}}, "total": n}}
// Harga/total hanya diubah bila payload menyebutnya. Status, nomor, snapshot Excel tidak diubah. Tiap PR dicatat di log aktivitas.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once getenv('SIAKUN_API_FILE') ?: dirname(__DIR__) . '/siakun_app/api.php';
$P = json_decode((string)file_get_contents($argv[1] ?? ''), true);
if (!is_array($P)) { fwrite(STDERR, "payload tidak valid\n"); exit(1); }
$u = ['username' => 'system', 'name' => 'System (koreksi format PR)', 'role' => 'Admin'];
$done = tx(function () use ($P, $u) {
  $out = [];
  foreach (q("SELECT id, number, total, data FROM siakun_docs WHERE doc_type='PR' AND JSON_EXTRACT(data,'$.legacy')=true ORDER BY base_no, rev")->fetchAll() as $r) {
    $d = jdec($r['data']); if (!is_array($d)) continue;
    $fix = $P[$r['number']] ?? [];
    $chg = [];
    foreach ($d['items'] as &$it) {
      if (!array_key_exists('last_stock', $it)) { $it['last_stock'] = ''; $chg['last_stock'] = 1; }
      $no = (string)($it['no'] ?? '');
      if (isset($fix['set'][$no])) foreach ($fix['set'][$no] as $k => $v) { $it[$k] = $v; $chg[$k] = 1; }
      if (in_array((int)$no, $fix['strike'] ?? [], true)) { $it['strike'] = true; $chg['strike'] = 1; }
    }
    unset($it);
    if (isset($fix['total_note'])) { $d['total_note'] = $fix['total_note']; $chg['total_note'] = 1; }
    $total = $r['total'];
    if (isset($fix['total'])) { $d['total'] = $fix['total']; $total = $fix['total']; $chg['total'] = 1; }
    $d['format'] = 'PR-v2';
    q('UPDATE siakun_docs SET data=?, total=? WHERE id=?', [jenc($d), $total, $r['id']]);
    audit($u, 'doc', 'Koreksi format PR', $r['number'] . ' - kolom seragam (No, Code, Description, PR Qty, Last Stock, Price, Unit, Total Price, Project, Remarks)' . (isset($chg['total']) ? '; Price & Total Price diisi sesuai PO, total ' . number_format((float)$total, 0, ',', '.') . ' belum PPN' : ''));
    $out[] = $r['number'] . ' ' . implode(',', array_keys($chg)) . ' total=' . number_format((float)$total, 0, '.', ',');
  }
  return $out;
});
echo implode("\n", $done), "\n";
foreach (q("SELECT ym, COUNT(*) n, SUM(total) t FROM siakun_docs WHERE doc_type='PR' AND status='Signed' AND currency='IDR' GROUP BY ym")->fetchAll() as $r)
  echo 'PR ', $r['ym'], ' Signed IDR n=', $r['n'], ' total=', number_format((float)$r['t'], 0, '.', ','), "\n";
