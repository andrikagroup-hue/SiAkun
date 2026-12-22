<?php
// SiAkun — uji pindahan (dijalankan sekali di server): data sama persis dengan Supabase, fitur & hak akses jalan.
// Uji fitur dijalankan di dalam transaksi lalu di-ROLLBACK, jadi data asli tidak berubah.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
putenv('SIAKUN_API_RUN=');
require_once getenv('SIAKUN_API_FILE') ?: dirname(__DIR__) . '/siakun_app/api.php';
require_once __DIR__ . '/import_from_supabase.php';
global $FN, $T;
function norm($v) { // samakan bentuk JSON (urutan kunci objek tidak penting)
  if (is_array($v)) { if (array_is_list($v)) return array_map('norm', $v); ksort($v); return array_map('norm', $v); }
  if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (int)$v;
  return $v;
}
$ok = true; $line = function (string $s) { echo $s, "\n"; };
// 1) data per tabel sama persis
$src = fetch_export();
foreach ($T as $t => $cols) {
  $a = $src[$t]; $b = q("SELECT * FROM `$t`")->fetchAll();
  $key = array_keys($cols)[0];
  $ma = []; foreach ($a as $r) { $row = []; foreach ($cols as $c => $ty) { $v = $r[$c] ?? null; if ($ty === 't') $v = ts($v); elseif ($ty === 'b' && $v !== null) $v = $v ? 1 : 0; elseif ($ty === 'n' && $v !== null) $v = rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.'); $row[$c] = norm($v); } $ma[(string)$r[$key] . '|' . md5(json_encode($row))] = $row; }
  $mb = []; foreach ($b as $r) { $row = []; foreach ($cols as $c => $ty) { $v = $r[$c] ?? null; if ($ty === 'j' && $v !== null) $v = json_decode($v, true); elseif ($ty === 'b' && $v !== null) $v = (int)$v; elseif ($ty === 'n' && $v !== null) $v = rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.'); elseif ($ty === 'x' && is_int($v)) $v = $v; $row[$c] = norm(is_numeric($v) && $ty === 'x' && !is_string($r[$c]) ? $v : $v); } $mb[(string)$r[$key] . '|' . md5(json_encode($row))] = $row; }
  $miss = array_diff_key($ma, $mb);
  $same = count($a) === count($b) && !$miss;
  if (!$same) $ok = false;
  $line(sprintf('%-32s supabase=%-4d mysql=%-4d isi %s', $t, count($a), count($b), $same ? 'SAMA' : 'BEDA (' . count($miss) . ' baris)'));
  if ($miss) foreach (array_slice($miss, 0, 1) as $k => $r) { $id = explode('|', $k)[0]; foreach ($b as $rb) if ((string)$rb[$key] === $id) { foreach ($cols as $c => $ty) { $x = $r[$c]; $y = $rb[$c]; if ($ty === 'j') $y = norm(json_decode((string)$y, true)); if (json_encode($x) !== json_encode($y)) $line("   beda kolom $c: " . substr(json_encode($x), 0, 120) . ' vs ' . substr(json_encode($y), 0, 120)); } } }
}
// 2) uji fitur & hak akses (dalam transaksi, di-rollback)
$pdo = db(); $pdo->beginTransaction();
$mk = function (string $user, string $role) { q('INSERT INTO siakun_app_users(username,user_id,password_hash,role,name,is_active,must_change_password) VALUES(?,?,?,?,?,1,0)', [$user, 'test-' . $user, password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), $role, 'Test ' . $role]); $t = bin2hex(random_bytes(32)); q('INSERT INTO siakun_sessions(token_hash,username,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?)', [hash('sha256', $t), $user, now6(), plus('+1 hour'), now6()]); return $t; };
$try = function (string $fn, array $a) use ($FN) { try { return ['ok', $FN[$fn]($a)]; } catch (Throwable $e) { return ['err', $e->getMessage()]; } };
$check = function (string $name, bool $cond) use (&$ok, $line) { if (!$cond) $ok = false; $line(($cond ? 'LULUS ' : 'GAGAL ') . $name); };
$S = $mk('zz_test_staff', 'Staff'); $A = $mk('zz_test_admin', 'Director');
$r = $try('siakun_account_save', ['p_session_token' => $S, 'p_code' => null, 'p_data' => ['code' => '1-19999', 'name' => 'Test', 'normal_balance' => 'Debit']]);
$check('Staff tidak bisa tambah akun CoA', $r[0] === 'err' && $r[1] === 'Access denied');
$r = $try('siakun_account_delete', ['p_session_token' => $S, 'p_code' => '1-11100']);
$check('Staff tidak bisa hapus akun CoA', $r[0] === 'err' && $r[1] === 'Access denied');
$r = $try('siakun_account_list', ['p_session_token' => $S]); $check('Staff bisa lihat CoA (95 akun)', $r[0] === 'ok' && count($r[1]) === count($src['siakun_accounts']));
$r = $try('siakun_q_list', []); $check('Tanpa login ditolak', $r[0] === 'err');
$r = $try('siakun_q_list', ['p_session_token' => $A]); $check('Daftar quotation lengkap', $r[0] === 'ok' && count($r[1]) === count($src['siakun_quotations']));
$byId = []; foreach ($src['siakun_quotations'] as $x) $byId[$x['id']] = $x;
$same = true; foreach ($r[1] as $x) { $o = $byId[$x['id']] ?? null; if (!$o || json_encode(norm($o['data'])) !== json_encode(norm($x['data'])) || $o['number'] !== $x['number'] || $o['status'] !== $x['status']) $same = false; }
$check('Isi quotation (data cetak) sama dengan Supabase', $same);
$r = $try('siakun_contact_list', ['p_session_token' => $A]);
$check('Urutan kontak sama dengan Supabase', $r[0] === 'ok' && implode('|', array_column($r[1], 'name')) === implode('|', array_column(sort_like_pg($src['siakun_contacts']), 'name')));
$doc = ['date' => date('Y-m-d'), 'sales_code' => 'RS', 'to' => 'ZZ Test', 'subject' => 'Test', 'grand_total' => 1000, 'sections' => [], 'signer' => []];
$n0 = $FN['siakun_q_next_number'](['p_session_token' => $A, 'p_sales' => 'RS', 'p_date' => date('Y-m-d')]);
$q1 = $FN['siakun_q_save'](['p_session_token' => $A, 'p_id' => null, 'p_doc' => $doc]);
$check("Quotation baru nomor otomatis ($n0)", $q1['number'] === $n0 && $q1['status'] === 'Draft');
$q1 = $FN['siakun_q_save'](['p_session_token' => $S, 'p_id' => $q1['id'], 'p_doc' => ['subject' => 'Ubah'] + $doc]); $check('Draft bisa diubah', $q1['subject'] === 'Ubah');
$FN['siakun_q_set_status'](['p_session_token' => $A, 'p_id' => $q1['id'], 'p_status' => 'Terkirim']);
$r = $try('siakun_q_save', ['p_session_token' => $A, 'p_id' => $q1['id'], 'p_doc' => $doc]); $check('Setelah terkirim terkunci', $r[0] === 'err' && str_contains($r[1], 'tidak bisa diubah'));
$r = $try('siakun_q_set_status', ['p_session_token' => $S, 'p_id' => $q1['id'], 'p_status' => 'Draft']); $check('Staff tidak bisa buka kembali ke Draft', $r[0] === 'err');
$r = $try('siakun_q_sign', ['p_session_token' => $S, 'p_id' => $q1['id']]); $check('Staff tidak bisa TTD & cap', $r[0] === 'err' && $r[1] === 'Access denied');
$r = $try('siakun_q_sign', ['p_session_token' => $A, 'p_id' => $q1['id']]); $check('Director bisa TTD & cap', $r[0] === 'ok' && !empty($r[1]['data']['signer']['stamp']) && !empty($r[1]['data']['signer']['sig']));
$rv = $FN['siakun_q_revise'](['p_session_token' => $A, 'p_id' => $q1['id']]);
$check('Revisi jadi Rev.1 (' . $rv['number'] . ')', str_contains($rv['number'], '/Rev.1/') && $rv['status'] === 'Draft');
$st = val('SELECT status FROM siakun_quotations WHERE id=?', [$q1['id']]); $check('Versi asli ditandai Direvisi', $st === 'Direvisi');
$r = $try('siakun_q_delete', ['p_session_token' => $A, 'p_id' => $q1['id']]); $check('Dokumen bukan Draft tidak bisa dihapus', $r[0] === 'err');
$c = $FN['siakun_contact_save'](['p_session_token' => $S, 'p_id' => null, 'p_data' => ['name' => 'ZZ Test Supplier', 'types' => ['Supplier']]]); $check('Kontak bisa ditambah', $c['name'] === 'ZZ Test Supplier');
$r = $try('siakun_contact_save', ['p_session_token' => $S, 'p_id' => null, 'p_data' => ['name' => 'zz test supplier', 'types' => ['Supplier']]]); $check('Nama kontak dobel ditolak', $r[0] === 'err');
$r = $try('siakun_setting_set', ['p_session_token' => $S, 'p_key' => 'company_stamp', 'p_value' => 'x']); $check('Staff tidak bisa ganti cap', $r[0] === 'err' && $r[1] === 'Access denied');
$pdo->rollBack();
$check('Setelah uji, data kembali seperti semula', (int)val('SELECT COUNT(*) FROM siakun_quotations') === count($src['siakun_quotations']) && (int)val("SELECT COUNT(*) FROM siakun_app_users WHERE username LIKE 'zz_test_%'") === 0);
function sort_like_pg(array $rows): array { usort($rows, fn($x, $y) => name_cmp($x['name'], $y['name'])); return $rows; }
// 3) uji lewat internet (HTTP) dengan user Staff sementara, lalu dihapus
$S2 = $mk('zz_test_staff2', 'Staff');
$http = function (array $body) { $ch = curl_init(cfg()['test_url'] ?? 'https://siakun-new.ptams.id/api.php'); curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 30]); $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, $r]; };
[$c1, $b1] = $http(['fn' => 'siakun_account_save', 'args' => ['p_session_token' => $S2, 'p_code' => null, 'p_data' => ['code' => '1-19999', 'name' => 'Test', 'normal_balance' => 'Debit']]]);
$check("HTTP: Staff ubah CoA ditolak ($c1 $b1)", $c1 === 403 && str_contains((string)$b1, 'Access denied'));
[$c2, $b2] = $http(['fn' => 'siakun_contact_list', 'args' => []]);
$check("HTTP: buka data tanpa login ditolak ($c2 $b2)", $c2 === 401);
q("DELETE FROM siakun_sessions WHERE username LIKE 'zz_test_%'"); q("DELETE FROM siakun_app_users WHERE username LIKE 'zz_test_%'");
$check('User uji sudah dihapus', (int)val("SELECT COUNT(*) FROM siakun_app_users WHERE username LIKE 'zz_test_%'") === 0 && (int)val('SELECT COUNT(*) FROM siakun_accounts') === count($src['siakun_accounts']));
echo $ok ? "== SEMUA LULUS\n" : "== ADA YANG GAGAL\n";
