<?php
// Sekali pakai: salin SEMUA data Supabase ke MySQL. Dijalankan lewat CLI / cron sekali, lalu dihapus.
// Butuh di config.php: supabase_url, supabase_key, export_secret.
declare(strict_types=1);
putenv('SIAKUN_API_RUN=');
require_once getenv('SIAKUN_API_FILE') ?: (is_file(__DIR__ . '/api.php') ? __DIR__ . '/api.php' : dirname(__DIR__) . '/siakun_app/api.php');

$T = [ // tabel => [kolom => tipe]   t=timestamp, j=json, b=bool, x=apa adanya
  'siakun_app_users' => ['username' => 'x', 'user_id' => 'x', 'password_hash' => 'x', 'role' => 'x', 'name' => 'x', 'is_active' => 'b', 'must_change_password' => 'b', 'created_at' => 't', 'updated_at' => 't', 'google_email' => 'x', 'google_auth_user_id' => 'x', 'google_linked_at' => 't', 'email' => 'x', 'registration_method' => 'x', 'self_registered_at' => 't'],
  'siakun_sessions' => ['token_hash' => 'x', 'username' => 'x', 'created_at' => 't', 'expires_at' => 't', 'last_seen_at' => 't'],
  'siakun_login_attempts' => ['username' => 'x', 'failed_count' => 'x', 'blocked_until' => 't', 'last_failed_at' => 't'],
  'siakun_audit_logs' => ['log_id' => 'x', 'event_id' => 'x', 'event_time' => 't', 'username' => 'x', 'user_name' => 'x', 'role' => 'x', 'action' => 'x', 'detail' => 'x', 'created_at' => 't'],
  'siakun_settings' => ['key' => 'x', 'value' => 'x', 'updated_by' => 'x', 'updated_at' => 't'],
  'siakun_signers' => ['code' => 'x', 'name' => 'x', 'title' => 'x', 'phone' => 'x', 'signature' => 'x', 'updated_by' => 'x', 'updated_at' => 't'],
  'siakun_doc_counters' => ['doc_type' => 'x', 'year' => 'x', 'last_no' => 'x'],
  'siakun_quotations' => ['id' => 'x', 'year' => 'x', 'base_no' => 'x', 'rev' => 'x', 'sales_code' => 'x', 'number' => 'x', 'doc_date' => 'x', 'customer' => 'x', 'subject' => 'x', 'status' => 'x', 'grand_total' => 'n', 'data' => 'j', 'created_by' => 'x', 'created_at' => 't', 'updated_by' => 'x', 'updated_at' => 't'],
  'siakun_contacts' => ['id' => 'x', 'name' => 'x', 'types' => 'j', 'tax_status' => 'x', 'npwp' => 'x', 'address' => 'x', 'pics' => 'j', 'bank_name' => 'x', 'bank_account' => 'x', 'bank_holder' => 'x', 'top' => 'x', 'notes' => 'x', 'created_by' => 'x', 'created_at' => 't', 'updated_by' => 'x', 'updated_at' => 't'],
  'siakun_accounts' => ['code' => 'x', 'name' => 'x', 'class' => 'x', 'kind' => 'x', 'parent_code' => 'x', 'normal_balance' => 'x', 'is_cash_bank' => 'b', 'active' => 'b', 'sort' => 'x', 'notes' => 'x', 'created_by' => 'x', 'created_at' => 't', 'updated_by' => 'x', 'updated_at' => 't'],
  'siakun_data' => ['id' => 'x', 'data' => 'j', 'updated_at' => 't'],
  'siakun_data_backup_before_v24' => ['id' => 'x', 'data' => 'j', 'updated_at' => 't'],
  'siakun_migration_backups' => ['backup_id' => 'x', 'source_name' => 'x', 'payload' => 'j', 'created_at' => 't'],
  'siakun_modules' => ['scope' => 'x', 'payload' => 'j', 'revision' => 'x', 'updated_at' => 't', 'updated_by' => 'x'],
  'siakun_invoice_sequences' => ['invoice_year' => 'x', 'last_sequence' => 'x', 'updated_at' => 't'],
  'siakun_issued_invoices' => ['invoice_id' => 'x', 'invoice_no' => 'x', 'invoice_year' => 'x', 'invoice_month' => 'x', 'sequence_no' => 'x', 'issued_at' => 't', 'issued_by' => 'x'],
  'siakun_issued_sphs' => ['sph_id' => 'x', 'sph_no' => 'x', 'sph_year' => 'x', 'sph_month' => 'x', 'sequence_no' => 'x', 'sales_code' => 'x', 'issued_at' => 't', 'issued_by' => 'x'],
  'siakun_registration_events' => ['event_id' => 'x', 'created_at' => 't'],
  'siakun_sph_sequences' => ['sph_year' => 'x', 'last_sequence' => 'x', 'updated_at' => 't'],
];
function ts($v): ?string { if ($v === null || $v === '') return null; return (new DateTimeImmutable($v))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }

function fetch_export(): array {
  if (getenv('SIAKUN_EXPORT_FILE')) return json_decode(file_get_contents(getenv('SIAKUN_EXPORT_FILE')), true);
  $c = cfg();
  $ch = curl_init(rtrim($c['supabase_url'], '/') . '/rest/v1/rpc/siakun_export_all');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'apikey: ' . $c['supabase_key'], 'Authorization: Bearer ' . $c['supabase_key']],
    CURLOPT_POSTFIELDS => json_encode(['p_secret' => $c['export_secret']])]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($code !== 200) throw new RuntimeException("Export gagal HTTP $code: " . substr((string)$raw, 0, 300));
  $d = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
  if (!is_array($d)) throw new RuntimeException('Export bukan JSON');
  return $d;
}

function do_import(array $src, array $T): array {
  $pdo = db(); $out = [];
  $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
  foreach ($T as $t => $cols) {
    $rows = $src[$t] ?? null;
    if (!is_array($rows)) throw new RuntimeException("Tabel $t tidak ada di export");
    if ((int)val("SELECT COUNT(*) FROM `$t`") > 0) throw new RuntimeException("Tabel $t di MySQL sudah berisi — import dibatalkan supaya tidak dobel");
    $names = array_keys($cols);
    $sql = "INSERT INTO `$t`(" . implode(',', array_map(fn($c) => "`$c`", $names)) . ') VALUES(' . implode(',', array_fill(0, count($names), '?')) . ')';
    $st = $pdo->prepare($sql);
    foreach ($rows as $r) {
      $vals = [];
      foreach ($cols as $c => $ty) {
        $v = $r[$c] ?? null;
        if ($ty === 't') $v = ts($v);
        elseif ($ty === 'j') $v = $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        elseif ($ty === 'b') $v = $v === null ? null : ($v ? 1 : 0);
        elseif ($ty === 'n') $v = $v === null ? null : (string)$v;
        elseif (is_bool($v)) $v = $v ? 1 : 0;
        $vals[] = $v;
      }
      $st->execute($vals);
    }
    $out[$t] = ['supabase' => count($rows), 'mysql' => (int)val("SELECT COUNT(*) FROM `$t`")];
  }
  $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
  return $out;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
  $fresh = in_array('--fresh', $argv, true); $file = null; foreach (array_slice($argv, 1) as $x) if ($x !== '--fresh') $file = $x;
  $src = $file ? json_decode(file_get_contents($file), true) : fetch_export();
  if ($fresh) { db()->exec('SET FOREIGN_KEY_CHECKS=0'); foreach (array_keys($T) as $t) db()->exec("DELETE FROM `$t`"); db()->exec('SET FOREIGN_KEY_CHECKS=1'); echo "data lama di MySQL dikosongkan, import ulang dari Supabase\n"; }
  $res = tx(fn() => do_import($src, $T));
  foreach (['siakun_audit_logs' => 'log_id', 'siakun_migration_backups' => 'backup_id'] as $t => $k) { $m = (int)val("SELECT COALESCE(MAX(`$k`),0)+1 FROM `$t`"); db()->exec("ALTER TABLE `$t` AUTO_INCREMENT=$m"); }
  $ok = true; foreach ($res as $t => $c) { if ($c['supabase'] !== $c['mysql']) $ok = false; printf("%-34s supabase=%-5d mysql=%-5d %s\n", $t, $c['supabase'], $c['mysql'], $c['supabase'] === $c['mysql'] ? 'OK' : 'BEDA'); }
  echo $ok ? "SEMUA SAMA\n" : "ADA YANG BEDA\n";
}
