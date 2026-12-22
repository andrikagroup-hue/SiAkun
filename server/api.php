<?php
// =====================================================================
//  SiAkun API — pengganti Supabase (MySQL/MariaDB + PHP 8.3)
//  Semua aturan server dipindah 1:1 dari fungsi Supabase siakun_*.
//  Rahasia (kunci database) TIDAK ada di file ini: dibaca dari
//  /home2/<user>/siakun_private/config.php (di luar public_html).
// =====================================================================
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

final class ApiError extends Exception { public int $http; public function __construct(string $m, int $http = 400) { parent::__construct($m); $this->http = $http; } }

function cfg(): array {
  static $c = null;
  if ($c === null) {
    $paths = [getenv('SIAKUN_CONFIG') ?: '', dirname(__DIR__) . '/siakun_private/config.php', dirname(__DIR__, 2) . '/siakun_private/config.php'];
    foreach ($paths as $p) { if ($p && is_file($p)) { $c = require $p; break; } }
    if (!is_array($c)) throw new ApiError('Server is not configured', 500);
  }
  return $c;
}
function db(): PDO {
  static $pdo = null;
  if ($pdo === null) {
    $c = cfg();
    $pdo = new PDO('mysql:host=' . ($c['db_host'] ?? 'localhost') . ';dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
      PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
    $pdo->exec("SET time_zone='+00:00'");
  }
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
function tx(callable $f) { $d = db(); if ($d->inTransaction()) return $f(); $d->beginTransaction(); try { $r = $f(); $d->commit(); return $r; } catch (Throwable $e) { if ($d->inTransaction()) $d->rollBack(); throw $e; } }

// ---------- helpers waktu (server Supabase memakai UTC) ----------
function now6(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'); }
function plus(string $iv): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($iv)->format('Y-m-d H:i:s.u'); }
function today_utc(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d'); }
function iso(?string $ts): ?string {
  if ($ts === null) return null;
  $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $ts, new DateTimeZone('UTC')) ?: new DateTimeImmutable($ts, new DateTimeZone('UTC'));
  return $d->format('Y-m-d\TH:i:s.uP');
}
function uuid4(): string { $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
function s($v): string { return $v === null ? '' : (is_string($v) ? $v : (is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)))); }
function jtext($v): ?string { return $v === null ? null : (is_string($v) ? $v : (is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))); } // = jsonb ->> operator
function jenc($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
function jdec(?string $s) { return $s === null ? null : json_decode($s, true, 512, JSON_BIGINT_AS_STRING); }
function nullif(string $a): ?string { return $a === '' ? null : $a; }
function numv($v) { if ($v === null || $v === '') return 0; if (is_int($v) || is_float($v)) return $v; if (!is_numeric($v)) throw new ApiError('invalid input syntax for type numeric: "' . $v . '"'); return $v + 0; }
function boolv($v, bool $def): bool { if ($v === null) return $def; if (is_bool($v)) return $v; $t = strtolower(trim((string)$v)); if (in_array($t, ['true', 't', 'yes', 'y', 'on', '1'], true)) return true; if (in_array($t, ['false', 'f', 'no', 'n', 'off', '0'], true)) return false; throw new ApiError('invalid input syntax for type boolean: "' . $v . '"'); }
function datev(?string $v): ?string { if ($v === null || $v === '') return null; $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10)); if (!$d) throw new ApiError('invalid input syntax for type date: "' . $v . '"'); return $d->format('Y-m-d'); }
function rand_hex(int $n): string { return bin2hex(random_bytes($n)); }
function ulen(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int)preg_match_all('/./us', $s); }
function ulower(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
// urutan nama seperti Postgres (en_US): huruf besar/kecil & tanda baca diabaikan dulu
function name_cmp(string $a, string $b): int {
  static $col = false;
  if ($col === false) { $col = null; if (class_exists('Collator')) { $col = new Collator('en_US'); $col->setAttribute(Collator::ALTERNATE_HANDLING, Collator::SHIFTED); } }
  if ($col) return $col->compare(ulower($a), ulower($b));
  $k = fn($x) => preg_replace('/[^a-z0-9]+/', '', ulower($x));
  return strcmp($k($a), $k($b)) ?: strcmp(ulower($a), ulower($b));
}

// ---------- bentuk baris (sama dengan keluaran Supabase/PostgREST) ----------
function row_q(array $r): array { return ['id' => $r['id'], 'year' => (int)$r['year'], 'base_no' => (int)$r['base_no'], 'rev' => (int)$r['rev'], 'sales_code' => $r['sales_code'], 'number' => $r['number'], 'doc_date' => $r['doc_date'], 'customer' => $r['customer'], 'subject' => $r['subject'], 'status' => $r['status'], 'grand_total' => numout($r['grand_total']), 'data' => jdec($r['data']), 'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])]; }
function numout($v) { $s = (string)$v; if (strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.'); return (strpos($s, '.') !== false) ? (float)$s : (int)$s; }
function row_c(array $r): array { return ['id' => $r['id'], 'name' => $r['name'], 'types' => jdec($r['types']), 'tax_status' => $r['tax_status'], 'npwp' => $r['npwp'], 'address' => $r['address'], 'pics' => jdec($r['pics']), 'bank_name' => $r['bank_name'], 'bank_account' => $r['bank_account'], 'bank_holder' => $r['bank_holder'], 'top' => $r['top'], 'notes' => $r['notes'], 'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])]; }
function row_a(array $r): array { return ['code' => $r['code'], 'name' => $r['name'], 'class' => (int)$r['class'], 'kind' => $r['kind'], 'parent_code' => $r['parent_code'], 'normal_balance' => $r['normal_balance'], 'is_cash_bank' => (bool)$r['is_cash_bank'], 'active' => (bool)$r['active'], 'sort' => (int)$r['sort'], 'notes' => $r['notes'], 'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])]; }
function row_s(array $r): array { return ['code' => $r['code'], 'name' => $r['name'], 'title' => $r['title'], 'phone' => $r['phone'], 'signature' => $r['signature'], 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])]; }

// ---------- sesi & peran (siakun_require_session) ----------
function require_session($token, ?array $roles = null): array {
  $token = $token === null ? null : (string)$token;
  if ($token === null || strlen($token) < 32) throw new ApiError('Invalid session', 401);
  q('DELETE FROM siakun_sessions WHERE expires_at<=?', [now6()]);
  $h = hash('sha256', $token);
  $u = one('SELECT au.* FROM siakun_sessions s JOIN siakun_app_users au ON au.username=s.username WHERE s.token_hash=? AND s.expires_at>? AND au.is_active=1', [$h, now6()]);
  if (!$u) throw new ApiError('Session expired', 401);
  if ($roles !== null && !in_array($u['role'], $roles, true)) throw new ApiError('Access denied', 403);
  q('UPDATE siakun_sessions SET last_seen_at=?, expires_at=GREATEST(expires_at, ?) WHERE token_hash=?', [now6(), plus('+12 hours'), $h]);
  return $u;
}
function audit(array $u, string $prefix, string $action, string $detail): void {
  q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', [$prefix . '_' . rand_hex(12), now6(), $u['username'], $u['name'], $u['role'], $action, $detail, now6()]);
}
function user_obj(array $u): array { return ['id' => $u['user_id'], 'username' => $u['username'], 'role' => $u['role'], 'name' => $u['name'], 'must_change_password' => (bool)$u['must_change_password']]; }

// ---------- nomor quotation ----------
function roman(int $m): ?string { return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$m - 1] ?? null; }
function q_number(int $base, int $rev, string $sales, string $date): string { $d = new DateTimeImmutable($date); return 'Q-' . $base . ($rev > 0 ? '/Rev.' . $rev : '') . '/AMS/' . strtoupper($sales) . '/' . roman((int)$d->format('n')) . '/' . (int)$d->format('Y'); }

// ---------- kontak dipakai di quotation mana ----------
function contact_usage(string $id, string $name): ?string {
  $rows = q("SELECT DISTINCT number FROM siakun_quotations WHERE JSON_UNQUOTE(JSON_EXTRACT(data,'$.contact_id'))=? OR LOWER(TRIM(customer))=LOWER(TRIM(?)) ORDER BY number", [$id, $name])->fetchAll(PDO::FETCH_COLUMN);
  return $rows ? implode(', ', $rows) : null;
}

// =====================================================================
//  FUNGSI (nama & argumen sama dengan Supabase)
// =====================================================================
$FN = [];

$FN['siakun_login'] = function (array $a) {
  $key = strtolower(trim(s($a['p_username'] ?? '')));
  $att = one('SELECT * FROM siakun_login_attempts WHERE username=?', [$key]);
  if ($att && $att['blocked_until'] !== null && $att['blocked_until'] > now6()) return ['ok' => false, 'error' => 'Invalid username/email or password. Try again later.'];
  $u = one('SELECT * FROM siakun_app_users WHERE is_active=1 AND (username=? OR email=? OR google_email=?) ORDER BY CASE WHEN username=? THEN 0 ELSE 1 END LIMIT 1', [$key, $key, $key, $key]);
  $pw = s($a['p_password'] ?? '');
  if (!$u || !password_verify($pw, $u['password_hash'])) {
    $now = now6(); $cut = plus('-30 minutes');
    if ($att) {
      $cnt = ($att['last_failed_at'] < $cut) ? 1 : ((int)$att['failed_count'] + 1);
      q('UPDATE siakun_login_attempts SET failed_count=?, blocked_until=?, last_failed_at=? WHERE username=?', [$cnt, $cnt >= 5 ? plus('+15 minutes') : null, $now, $key]);
    } else {
      q('INSERT INTO siakun_login_attempts(username,failed_count,blocked_until,last_failed_at) VALUES(?,1,NULL,?)', [$key, $now]);
    }
    return ['ok' => false, 'error' => 'Invalid username/email or password.'];
  }
  q('DELETE FROM siakun_login_attempts WHERE username=?', [$key]);
  $token = rand_hex(32);
  q('DELETE FROM siakun_sessions WHERE expires_at<=?', [now6()]);
  q('INSERT INTO siakun_sessions(token_hash,username,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?)', [hash('sha256', $token), $u['username'], now6(), plus('+12 hours'), now6()]);
  audit($u, 'login', 'Login', 'Secure password login completed');
  return ['ok' => true, 'token' => $token, 'user' => user_obj($u)];
};
$FN['siakun_logout'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  audit($u, 'logout', 'Logout', 'Secure logout completed');
  q('DELETE FROM siakun_sessions WHERE token_hash=?', [hash('sha256', s($a['p_session_token']))]);
  return true;
};
$FN['siakun_validate_session'] = function (array $a) { return user_obj(require_session($a['p_session_token'] ?? null)); };
$FN['siakun_google_login'] = function (array $a) { throw new ApiError('Google sign-in is not available yet. Please log in with your username and password.'); };

// ----- settings (cap perusahaan) -----
$FN['siakun_setting_get'] = function (array $a) { require_session($a['p_session_token'] ?? null); return val('SELECT value FROM siakun_settings WHERE `key`=?', [s($a['p_key'] ?? null)]); };
$FN['siakun_setting_set'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $k = $a['p_key'] ?? null; $v = $a['p_value'] ?? null;
  if (!in_array($k, ['company_stamp'], true)) throw new ApiError('Pengaturan tidak dikenal');
  if ($v !== null && ulen(s($v)) > 800000) throw new ApiError('Gambar terlalu besar');
  $v = $v === null ? null : nullif(s($v));
  q('INSERT INTO siakun_settings(`key`,value,updated_by,updated_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, $v, $u['username'], now6()]);
  return true;
};

// ----- signers (TTD per kode sales) -----
$FN['siakun_signer_list'] = function (array $a) { require_session($a['p_session_token'] ?? null); return array_map('row_s', q('SELECT * FROM siakun_signers ORDER BY code')->fetchAll()); };
$FN['siakun_signer_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $c = strtoupper(trim(s($a['p_code'] ?? null)));
  if ($c === '' || !preg_match('/^[A-Z]{1,5}$/', $c)) throw new ApiError('Kode sales harus huruf saja (1-5 huruf), mis. RS, FH, AA');
  $sig = array_key_exists('p_signature', $a) ? $a['p_signature'] : null;
  if ($sig !== null && ulen(s($sig)) > 600000) throw new ApiError('Gambar TTD terlalu besar');
  return tx(function () use ($a, $u, $c, $sig) {
    $ex = one('SELECT * FROM siakun_signers WHERE code=? FOR UPDATE', [$c]);
    $name = s($a['p_name'] ?? ''); $title = s($a['p_title'] ?? ''); $phone = s($a['p_phone'] ?? '');
    if ($ex) q('UPDATE siakun_signers SET name=?, title=?, phone=?, signature=?, updated_by=?, updated_at=? WHERE code=?', [$name, $title, $phone, $sig === null ? $ex['signature'] : nullif(s($sig)), $u['username'], now6(), $c]);
    else q('INSERT INTO siakun_signers(code,name,title,phone,signature,updated_by,updated_at) VALUES(?,?,?,?,?,?,?)', [$c, $name, $title, $phone, $sig === null ? null : nullif(s($sig)), $u['username'], now6()]);
    return row_s(one('SELECT * FROM siakun_signers WHERE code=?', [$c]));
  });
};

// ----- quotation -----
$FN['siakun_q_list'] = function (array $a) { require_session($a['p_session_token'] ?? null); return array_map('row_q', q('SELECT * FROM siakun_quotations ORDER BY year DESC, base_no DESC, rev DESC')->fetchAll()); };
$FN['siakun_q_next_number'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  $d = datev(s($a['p_date'] ?? null)); if ($d === null) throw new ApiError('Tanggal wajib diisi');
  $y = (int)substr($d, 0, 4);
  $last = val("SELECT last_no FROM siakun_doc_counters WHERE doc_type='Q' AND year=?", [$y]);
  $max = val('SELECT MAX(base_no) FROM siakun_quotations WHERE year=?', [$y]);
  $sales = s($a['p_sales'] ?? '') === '' ? 'RS' : s($a['p_sales']);
  return q_number(max($last === null ? 100 : (int)$last, $max === null ? 100 : (int)$max) + 1, 0, $sales, $d);
};
$FN['siakun_q_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $doc = $a['p_doc'] ?? []; if (!is_array($doc)) $doc = [];
  $d = datev(jtext($doc['date'] ?? null)) ?? today_utc();
  $sv = trim(s(jtext($doc['sales_code'] ?? null))); $sales = strtoupper($sv === '' ? 'RS' : $sv);
  $gt = numv(jtext($doc['grand_total'] ?? null) ?? 0);
  $to = jtext($doc['to'] ?? null) ?? ''; $subj = jtext($doc['subject'] ?? null) ?? '';
  $id = $a['p_id'] ?? null;
  return tx(function () use ($u, $doc, $d, $sales, $gt, $to, $subj, $id) {
    if ($id === null || $id === '') {
      $y = (int)substr($d, 0, 4);
      q("INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES('Q',?,100)", [$y]);
      $last = (int)val("SELECT last_no FROM siakun_doc_counters WHERE doc_type='Q' AND year=? FOR UPDATE", [$y]);
      $max = val('SELECT MAX(base_no) FROM siakun_quotations WHERE year=?', [$y]);
      $n = max($last, $max === null ? 100 : (int)$max) + 1;
      q("UPDATE siakun_doc_counters SET last_no=? WHERE doc_type='Q' AND year=?", [$n, $y]);
      $nid = uuid4();
      q('INSERT INTO siakun_quotations(id,year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,0,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$nid, $y, $n, $sales, q_number($n, 0, $sales, $d), $d, $to, $subj, 'Draft', $gt, jenc($doc), $u['username'], now6(), $u['username'], now6()]);
      return row_q(one('SELECT * FROM siakun_quotations WHERE id=?', [$nid]));
    }
    $r = one('SELECT * FROM siakun_quotations WHERE id=? FOR UPDATE', [$id]);
    if (!$r) throw new ApiError('Quotation tidak ditemukan');
    if ($r['status'] !== 'Draft') throw new ApiError('Quotation ' . $r['number'] . ' sudah ' . $r['status'] . ', tidak bisa diubah. Buat revisi.');
    q('UPDATE siakun_quotations SET sales_code=?, doc_date=?, number=?, customer=?, subject=?, grand_total=?, data=?, updated_by=?, updated_at=? WHERE id=?',
      [$sales, $d, q_number((int)$r['base_no'], (int)$r['rev'], $sales, $d), $to, $subj, $gt, jenc($doc), $u['username'], now6(), $id]);
    return row_q(one('SELECT * FROM siakun_quotations WHERE id=?', [$id]));
  });
};
$FN['siakun_q_set_status'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $st = $a['p_status'] ?? null;
  if (!in_array($st, ['Draft', 'Terkirim', 'Menang', 'Kalah', 'Batal'], true)) throw new ApiError('Status tidak valid');
  return tx(function () use ($a, $u, $st) {
    $r = one('SELECT * FROM siakun_quotations WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$r) throw new ApiError('Quotation tidak ditemukan');
    if ($r['status'] === 'Direvisi') throw new ApiError('Quotation ini sudah digantikan revisi berikutnya');
    if ($st === 'Draft' && !in_array($u['role'], ['Admin', 'Director'], true)) throw new ApiError('Hanya Admin yang bisa membuka kembali ke Draft');
    q('UPDATE siakun_quotations SET status=?, updated_by=?, updated_at=? WHERE id=?', [$st, $u['username'], now6(), $r['id']]);
    return row_q(one('SELECT * FROM siakun_quotations WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_q_revise'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $o = one('SELECT * FROM siakun_quotations WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$o) throw new ApiError('Quotation tidak ditemukan');
    if ($o['status'] === 'Draft') throw new ApiError('Masih Draft — langsung edit saja, tidak perlu revisi');
    $nr = (int)val('SELECT MAX(rev)+1 FROM siakun_quotations WHERE year=? AND base_no=?', [$o['year'], $o['base_no']]);
    $d = today_utc();
    $data = jdec($o['data']); if (!is_array($data)) $data = [];
    $data['date'] = $d; $data['_prev_status'] = $o['status'];
    $nid = uuid4();
    q('INSERT INTO siakun_quotations(id,year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [$nid, $o['year'], $o['base_no'], $nr, $o['sales_code'], q_number((int)$o['base_no'], $nr, $o['sales_code'], $d), $d, $o['customer'], $o['subject'], 'Draft', $o['grand_total'], jenc($data), $u['username'], now6(), $u['username'], now6()]);
    q("UPDATE siakun_quotations SET status='Direvisi', updated_by=?, updated_at=? WHERE id=?", [$u['username'], now6(), $o['id']]);
    return row_q(one('SELECT * FROM siakun_quotations WHERE id=?', [$nid]));
  });
};
$FN['siakun_q_delete'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a) {
    $r = one('SELECT * FROM siakun_quotations WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$r) return false;
    if ($r['status'] !== 'Draft') throw new ApiError('Hanya Draft yang boleh dihapus');
    q('DELETE FROM siakun_quotations WHERE id=?', [$r['id']]);
    if ((int)$r['rev'] > 0) {
      $data = jdec($r['data']); $prev = is_array($data) ? jtext($data['_prev_status'] ?? null) : null;
      q("UPDATE siakun_quotations SET status=? WHERE year=? AND base_no=? AND rev=? AND status='Direvisi'", [($prev === null || $prev === '') ? 'Terkirim' : $prev, $r['year'], $r['base_no'], (int)$r['rev'] - 1]);
    } else {
      q("UPDATE siakun_doc_counters SET last_no=? WHERE doc_type='Q' AND year=? AND last_no=?", [(int)$r['base_no'] - 1, $r['year'], $r['base_no']]);
    }
    return true;
  });
};
$FN['siakun_q_sign'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = one('SELECT * FROM siakun_quotations WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$r) throw new ApiError('Quotation tidak ditemukan');
    if (in_array($r['status'], ['Direvisi', 'Batal'], true)) throw new ApiError('Quotation ini sudah tidak aktif');
    $sig = val('SELECT signature FROM siakun_signers WHERE code=?', [$r['sales_code']]);
    $stamp = val("SELECT value FROM siakun_settings WHERE `key`='company_stamp'");
    if (s($sig) === '') throw new ApiError('TTD untuk kode ' . $r['sales_code'] . ' belum ada');
    if (s($stamp) === '') throw new ApiError('Cap perusahaan belum ada');
    $data = jdec($r['data']); if (!is_array($data)) $data = [];
    $signer = (isset($data['signer']) && is_array($data['signer'])) ? $data['signer'] : [];
    $at = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i');
    $data['signer'] = array_merge($signer, ['sig' => $sig, 'show_sig' => true, 'stamp' => $stamp, 'show_stamp' => true, 'signed_by' => $u['username'], 'signed_at' => $at]);
    q('UPDATE siakun_quotations SET data=? WHERE id=?', [jenc($data), $r['id']]);
    return ['id' => $r['id'], 'number' => $r['number'], 'data' => $data];
  });
};

// ----- kontak -----
$FN['siakun_contact_list'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  $rows = q('SELECT * FROM siakun_contacts ORDER BY LOWER(name)')->fetchAll();
  usort($rows, fn($x, $y) => name_cmp($x['name'], $y['name']));
  return array_map(fn($r) => row_c($r) + ['used_in' => contact_usage($r['id'], $r['name'])], $rows);
};
$FN['siakun_contact_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $d = $a['p_data'] ?? []; if (!is_array($d)) $d = [];
  $name = trim(s(jtext($d['name'] ?? null)));
  $tax = jtext($d['tax_status'] ?? null) ?? ''; $npwp = trim(s(jtext($d['npwp'] ?? null)));
  if ($name === '') throw new ApiError('Nama kontak wajib diisi');
  $types = [];
  if (isset($d['types']) && is_array($d['types'])) foreach ($d['types'] as $t) { $t = jtext($t); if (in_array($t, ['Customer', 'Supplier', 'Subcon'], true)) $types[] = $t; }
  if (!$types) throw new ApiError('Pilih minimal satu jenis kontak');
  if (!in_array($tax, ['', 'PKP', 'Non-PKP', 'Overseas'], true)) throw new ApiError('Status pajak tidak valid');
  if ($tax === 'PKP' && $npwp === '') throw new ApiError('NPWP wajib diisi untuk PKP');
  $id = $a['p_id'] ?? null; if ($id === '') $id = null;
  return tx(function () use ($u, $d, $name, $types, $tax, $npwp, $id) {
    $dup = $id === null ? one('SELECT id FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?)', [$name]) : one('SELECT id FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?) AND id<>?', [$name, $id]);
    if ($dup) throw new ApiError('Kontak dengan nama "' . $name . '" sudah ada');
    $f = fn($k) => jtext($d[$k] ?? null) ?? '';
    $pics = array_key_exists('pics', $d) && $d['pics'] !== null ? jenc($d['pics']) : '[]';
    if ($id === null) {
      $id = uuid4();
      q('INSERT INTO siakun_contacts(id,name,types,tax_status,npwp,address,pics,bank_name,bank_account,bank_holder,top,notes,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id, $name, jenc($types), $tax, $npwp, $f('address'), $pics, $f('bank_name'), $f('bank_account'), $f('bank_holder'), $f('top'), $f('notes'), $u['username'], now6(), $u['username'], now6()]);
    } else {
      $st = q('UPDATE siakun_contacts SET name=?,types=?,tax_status=?,npwp=?,address=?,pics=?,bank_name=?,bank_account=?,bank_holder=?,top=?,notes=?,updated_by=?,updated_at=? WHERE id=?',
        [$name, jenc($types), $tax, $npwp, $f('address'), $pics, $f('bank_name'), $f('bank_account'), $f('bank_holder'), $f('top'), $f('notes'), $u['username'], now6(), $id]);
      if (!one('SELECT id FROM siakun_contacts WHERE id=?', [$id])) throw new ApiError('Kontak tidak ditemukan');
    }
    $r = one('SELECT * FROM siakun_contacts WHERE id=?', [$id]);
    return row_c($r) + ['used_in' => contact_usage($r['id'], $r['name'])];
  });
};
$FN['siakun_contact_delete'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a) {
    $r = one('SELECT * FROM siakun_contacts WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$r) return false;
    $used = contact_usage($r['id'], $r['name']);
    if ($used !== null) throw new ApiError('Kontak ini tidak bisa dihapus karena dipakai di quotation: ' . $used);
    q('DELETE FROM siakun_contacts WHERE id=?', [$r['id']]);
    return true;
  });
};

// ----- Chart of Accounts -----
$FN['siakun_account_list'] = function (array $a) { require_session($a['p_session_token'] ?? null); return array_map('row_a', q('SELECT * FROM siakun_accounts ORDER BY code')->fetchAll()); };
$FN['siakun_account_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $d = $a['p_data'] ?? []; if (!is_array($d)) $d = [];
  $code = trim(s(jtext($d['code'] ?? null))); $name = trim(s(jtext($d['name'] ?? null)));
  $kind = jtext($d['kind'] ?? null) ?? 'Detail'; $parent = nullif(trim(s(jtext($d['parent_code'] ?? null))));
  $nb = jtext($d['normal_balance'] ?? null) ?? '';
  if (!preg_match('/^[1-9]-[0-9]{5}$/', $code)) throw new ApiError('Account code must use the format X-XXXXX (e.g. 1-11200)');
  if ($name === '') throw new ApiError('Account name is required');
  if (!in_array($kind, ['Header', 'Detail'], true)) throw new ApiError('Invalid account type');
  if (!in_array($nb, ['Debit', 'Credit'], true)) throw new ApiError('Invalid normal balance');
  $cls = (int)$code[0];
  $pcode = $a['p_code'] ?? null; if ($pcode === '') $pcode = null;
  $isCash = boolv(isset($d['is_cash_bank']) ? jtext($d['is_cash_bank']) : null, false);
  $active = boolv(isset($d['active']) ? jtext($d['active']) : null, true);
  $notes = jtext($d['notes'] ?? null) ?? '';
  return tx(function () use ($u, $code, $name, $kind, $parent, $nb, $cls, $pcode, $isCash, $active, $notes) {
    if ($parent !== null) {
      $p = one('SELECT * FROM siakun_accounts WHERE code=?', [$parent]);
      if (!$p || $p['kind'] !== 'Header') throw new ApiError('Parent must be an existing header account');
      if ((int)$p['class'] !== $cls) throw new ApiError('Parent must be in the same account class');
      if ($parent === $code) throw new ApiError('An account cannot be its own parent');
    }
    $dup = $pcode === null ? one('SELECT 1 FROM siakun_accounts WHERE code=?', [$code]) : one('SELECT 1 FROM siakun_accounts WHERE code=? AND code<>?', [$code, $pcode]);
    if ($dup) throw new ApiError('Account code ' . $code . ' already exists');
    $dupn = $pcode === null ? one('SELECT 1 FROM siakun_accounts WHERE LOWER(TRIM(name))=LOWER(?)', [$name]) : one('SELECT 1 FROM siakun_accounts WHERE LOWER(TRIM(name))=LOWER(?) AND code<>?', [$name, $pcode]);
    if ($dupn) throw new ApiError('Account name "' . $name . '" already exists');
    if ($pcode === null) {
      $sort = (int)(val('SELECT MAX(sort) FROM siakun_accounts') ?? 0) + 10;
      q('INSERT INTO siakun_accounts(code,name,class,kind,parent_code,normal_balance,is_cash_bank,active,sort,notes,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$code, $name, $cls, $kind, $parent, $nb, $isCash ? 1 : 0, $active ? 1 : 0, $sort, $notes, $u['username'], now6(), $u['username'], now6()]);
    } else {
      $r = one('SELECT * FROM siakun_accounts WHERE code=? FOR UPDATE', [$pcode]);
      if (!$r) throw new ApiError('Account not found');
      if ($cls !== (int)$r['class']) throw new ApiError('Account class (first digit) cannot be changed');
      if ($kind === 'Detail' && one('SELECT 1 FROM siakun_accounts WHERE parent_code=?', [$pcode])) throw new ApiError('This header still has sub-accounts, so it cannot become a detail account');
      q('UPDATE siakun_accounts SET code=?,name=?,kind=?,parent_code=?,normal_balance=?,is_cash_bank=?,active=?,notes=?,updated_by=?,updated_at=? WHERE code=?',
        [$code, $name, $kind, $parent, $nb, $isCash ? 1 : 0, $active ? 1 : 0, $notes, $u['username'], now6(), $pcode]);
    }
    return row_a(one('SELECT * FROM siakun_accounts WHERE code=?', [$code]));
  });
};
$FN['siakun_account_delete'] = function (array $a) {
  require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $code = s($a['p_code'] ?? null);
  if (one('SELECT 1 FROM siakun_accounts WHERE parent_code=?', [$code])) throw new ApiError('This header still has sub-accounts. Move or delete them first');
  return q('DELETE FROM siakun_accounts WHERE code=?', [$code])->rowCount() > 0;
};

// =====================================================================
//  PINTU MASUK: POST /api.php  {"fn":"siakun_q_list","args":{...}}
// =====================================================================
if (PHP_SAPI !== 'cli' || getenv('SIAKUN_API_RUN')) {
  try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new ApiError('Method not allowed', 405);
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) throw new ApiError('Request too large', 413);
    $in = json_decode($raw ?: '{}', true);
    if (!is_array($in)) throw new ApiError('Invalid request');
    $fn = (string)($in['fn'] ?? '');
    $args = $in['args'] ?? [];
    if (!is_array($args) || !isset($FN[$fn])) throw new ApiError('Unknown function', 404);
    $out = $FN[$fn]($args);
    echo jenc($out);
  } catch (ApiError $e) {
    http_response_code($e->http);
    echo jenc(['message' => $e->getMessage()]);
  } catch (Throwable $e) {
    error_log('siakun api: ' . $e->getMessage());
    http_response_code(500);
    echo jenc(['message' => 'Server error. Please try again.']);
  }
}
