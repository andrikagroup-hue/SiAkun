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

// Pemeriksaan struktur tabel & migrasi umum cukup sekali per versi. Kalau menambah tabel/kolom/migrasi di sini, naikkan SCHEMA_V.
const SCHEMA_V = '20261226a';
function schema_ready(): bool { static $ok = null; if ($ok !== true) $ok = setting_get('schema_ready') === SCHEMA_V; return $ok; }
function ensure_indexes(): void {
  try {
  if (!one("SHOW INDEX FROM siakun_docs WHERE Key_name='d_type_date'")) q('ALTER TABLE siakun_docs ADD KEY d_type_date(doc_type,doc_date)');
  if (!one("SHOW INDEX FROM siakun_docs WHERE Key_name='d_number'")) q('ALTER TABLE siakun_docs ADD KEY d_number(number)');
  } catch (Throwable $e) {} // dua permintaan bersamaan: yang kedua cukup lewat
}
// ---------- sesi & peran (siakun_require_session) ----------
function require_session($token, ?array $roles = null): array {
  $token = $token === null ? null : (string)$token;
  if ($token === null || strlen($token) < 32) throw new ApiError('Invalid session', 401);
  $h = hash('sha256', $token);
  $ready = schema_ready();
  if (!$ready) ensure_user_schema();
  $u = one('SELECT au.*, s.last_seen_at AS _seen FROM siakun_sessions s JOIN siakun_app_users au ON au.username=s.username WHERE s.token_hash=? AND s.expires_at>? AND au.is_active=1', [$h, now6()]);
  if (!$u) throw new ApiError('Session expired', 401);
  $seen = $u['_seen']; unset($u['_seen']);
  if (!$ready && !db()->inTransaction()) { ensure_cb_schema(); ensure_reg_schema(); coa_migrate(); coa_migrate_cash(); ensure_indexes(); setting_put('schema_ready', SCHEMA_V); }
  if ($roles !== null && !in_array($u['role'], $roles, true)) throw new ApiError('Access denied', 403);
  // perpanjang sesi paling sering 1x per menit (dulu 2 penulisan database di setiap permintaan, saling menunggu)
  if ($seen === null || $seen < plus('-60 seconds')) {
    q('UPDATE siakun_sessions SET last_seen_at=?, expires_at=GREATEST(expires_at, ?) WHERE token_hash=?', [now6(), plus('+12 hours'), $h]);
    q('DELETE FROM siakun_sessions WHERE expires_at<=?', [now6()]);
  }
  return $u;
}
function audit(array $u, string $prefix, string $action, string $detail): void {
  q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', [$prefix . '_' . rand_hex(12), now6(), $u['username'], $u['name'], $u['role'], $action, $detail, now6()]);
}
function user_obj(array $u): array { return ['id' => $u['user_id'], 'username' => $u['username'], 'role' => $u['role'], 'name' => $u['name'], 'job_title' => $u['job_title'] ?? '', 'email' => $u['email'] ?? null, 'menu_access' => user_menus($u), 'must_change_password' => (bool)$u['must_change_password'], 'is_finance' => is_finance($u)]; }
// ---------- hak akses per menu (seperti FINA: user dibuat Admin/Director, akses dipilih per menu) ----------
const MENU_IDS = ['quotation', 'pr', 'po', 'do', 'letters', 'kas', 'coa', 'kontak', 'items'];
const ROLES = ['Admin', 'Director', 'Finance', 'Staff'];
function ensure_user_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (!one("SHOW COLUMNS FROM siakun_app_users LIKE 'menu_access'")) q('ALTER TABLE siakun_app_users ADD COLUMN menu_access TEXT NULL');
  if (!one("SHOW COLUMNS FROM siakun_app_users LIKE 'job_title'")) q("ALTER TABLE siakun_app_users ADD COLUMN job_title VARCHAR(150) NOT NULL DEFAULT ''");
  if (!one("SHOW COLUMNS FROM siakun_app_users LIKE 'finance_role'")) { q('ALTER TABLE siakun_app_users ADD COLUMN finance_role TINYINT(1) NOT NULL DEFAULT 0'); q("UPDATE siakun_app_users SET finance_role=1 WHERE username='ratu'"); } // sekali, saat kolom dibuat (permintaan Ratu 25 Des 2026)
}
// Role Finance: role utama user, atau tambahan pada role lain (mis. Admin + Finance). Admin/Director saja TIDAK otomatis Finance.
function is_finance(array $u): bool { return $u['role'] === 'Finance' || !empty($u['finance_role']); }
function need_finance(array $u): void { if (!is_finance($u)) throw new ApiError('Only a user with the Finance role can do this', 403); }
function is_admin_role(array $u): bool { return in_array($u['role'], ['Admin', 'Director'], true); }
// null = semua menu (user lama & Admin/Director)
function user_menus(array $u): ?array {
  if (is_admin_role($u)) return null;
  $m = $u['menu_access'] ?? null; if ($m === null || $m === '') return null;
  $j = json_decode((string)$m, true); return is_array($j) ? array_values(array_intersect(MENU_IDS, $j)) : null;
}
function can_menu(array $u, string $menu): bool { $m = user_menus($u); return $m === null || in_array($menu, $m, true); }
function need_menu(array $u, string $menu): void { if (!can_menu($u, $menu)) throw new ApiError('You do not have access to this menu', 403); }
function doc_menu(string $t): string { return $t === 'CI' ? 'do' : (in_array($t, ['PRF', 'BPV', 'PCV', 'BKV'], true) ? 'kas' : strtolower($t)); }

// ---------- nomor quotation ----------
function roman(int $m): ?string { return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$m - 1] ?? null; }
function q_number(int $base, int $rev, string $sales, string $date): string { $d = new DateTimeImmutable($date); return 'Q-' . $base . ($rev > 0 ? '/Rev.' . $rev : '') . '/AMS/' . strtoupper($sales) . '/' . roman((int)$d->format('n')) . '/' . (int)$d->format('Y'); }

// ---------- kontak dipakai di quotation mana ----------
function contact_usage(string $id, string $name): ?string {
  $rows = q("SELECT DISTINCT number FROM siakun_quotations WHERE JSON_UNQUOTE(JSON_EXTRACT(data,'$.contact_id'))=? OR LOWER(TRIM(customer))=LOWER(TRIM(?)) ORDER BY number", [$id, $name])->fetchAll(PDO::FETCH_COLUMN);
  try { $rows = array_merge($rows, q("SELECT DISTINCT number FROM siakun_docs WHERE contact_id=? ORDER BY number", [$id])->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
  return $rows ? implode(', ', $rows) : null;
}

// Sama dengan contact_usage(), tetapi untuk semua kontak sekaligus (dulu 2 query per kontak yang membaca seluruh isi quotation)
function contact_usage_all(): array {
  $o = ['q_id' => [], 'q_name' => [], 'doc' => []];
  foreach (q("SELECT number, customer, JSON_UNQUOTE(JSON_EXTRACT(data,'$.contact_id')) cid FROM siakun_quotations")->fetchAll() as $r) { if ($r['cid'] !== null) $o['q_id'][$r['cid']][$r['number']] = 1; $o['q_name'][ulower(trim((string)$r['customer'], ' '))][$r['number']] = 1; }
  try { foreach (q('SELECT DISTINCT contact_id, number FROM siakun_docs WHERE contact_id IS NOT NULL ORDER BY number')->fetchAll() as $r) $o['doc'][$r['contact_id']][$r['number']] = 1; } catch (Throwable $e) {}
  return $o;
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
// ----- Login dengan Google (Google Identity Services: ID token diverifikasi ke Google) -----
// Client ID bukan rahasia (tampil di halaman login); boleh juga diisi lewat config: 'google_client_id'.
const GOOGLE_CLIENT_ID = '619380643561-ib1q54gp4pshhr80beao9hdj2j3dg2if.apps.googleusercontent.com';
function google_client_id(): string { $c = cfg()['google_client_id'] ?? ''; return (string)($c ?: GOOGLE_CLIENT_ID); }
function http_get_json(string $url): ?array {
  if (function_exists('curl_init')) { $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true]); $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($b === false || $code !== 200) return null; }
  else { $b = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 10]])); if ($b === false) return null; }
  $j = json_decode($b, true); return is_array($j) ? $j : null;
}
$FN['siakun_google_config'] = function (array $a) { return ['client_id' => google_client_id()]; };
$FN['siakun_google_login'] = function (array $a) {
  $cid = google_client_id();
  if ($cid === '') return ['ok' => false, 'error' => 'Google sign-in is not set up yet. Please log in with your username and password.'];
  $cred = s($a['p_credential'] ?? '');
  if ($cred === '' || strlen($cred) > 4096) return ['ok' => false, 'error' => 'Google login could not be verified. Please try again.'];
  $t = http_get_json('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($cred));
  if (!$t || ($t['aud'] ?? '') !== $cid || !in_array($t['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      || (int)($t['exp'] ?? 0) < time() || !in_array((string)($t['email_verified'] ?? ''), ['true', '1'], true) || empty($t['email']))
    return ['ok' => false, 'error' => 'Google login could not be verified. Please try again.'];
  $em = strtolower(trim((string)$t['email']));
  $u = one('SELECT * FROM siakun_app_users WHERE is_active=1 AND (LOWER(google_email)=? OR LOWER(email)=?) ORDER BY CASE WHEN LOWER(google_email)=? THEN 0 ELSE 1 END LIMIT 1', [$em, $em, $em]);
  if (!$u) return ['ok' => false, 'error' => 'This Google account (' . $em . ') is not registered in SiAkun. Ask the admin to link it.'];
  $token = rand_hex(32);
  q('DELETE FROM siakun_sessions WHERE expires_at<=?', [now6()]);
  q('INSERT INTO siakun_sessions(token_hash,username,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?)', [hash('sha256', $token), $u['username'], now6(), plus('+12 hours'), now6()]);
  if (empty($u['google_linked_at'])) q('UPDATE siakun_app_users SET google_email=COALESCE(google_email,?), google_linked_at=? WHERE username=?', [$em, now6(), $u['username']]);
  audit($u, 'login', 'Login', 'Google login completed (' . $em . ')');
  return ['ok' => true, 'token' => $token, 'user' => user_obj($u)];
};

// Pengguna yang sudah login menautkan akun Google-nya sendiri (ID token diverifikasi ke Google).
function google_verify(string $cred): ?string {
  $cid = google_client_id(); if ($cid === '' || $cred === '' || strlen($cred) > 4096) return null;
  $t = http_get_json('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($cred));
  if (!$t || ($t['aud'] ?? '') !== $cid || !in_array($t['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      || (int)($t['exp'] ?? 0) < time() || !in_array((string)($t['email_verified'] ?? ''), ['true', '1'], true) || empty($t['email'])) return null;
  return strtolower(trim((string)$t['email']));
}
$FN['siakun_google_link'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $em = google_verify(s($a['p_credential'] ?? ''));
  if ($em === null) return ['ok' => false, 'error' => 'Google account could not be verified. Please try again.'];
  $o = one('SELECT username FROM siakun_app_users WHERE (LOWER(google_email)=? OR LOWER(email)=?) AND username<>? LIMIT 1', [$em, $em, $u['username']]);
  if ($o) return ['ok' => false, 'error' => $em . ' is already used by another SiAkun user.'];
  q('UPDATE siakun_app_users SET google_email=?, google_linked_at=? WHERE username=?', [$em, now6(), $u['username']]);
  audit($u, 'update', 'User', 'Linked Google account ' . $em);
  return ['ok' => true, 'email' => $em];
};

// =====================================================================
//  CASH & BANK (gaya FINA): PRF = tanda terima berkas tagihan supplier, BPV = bukti uang keluar dari bank.
//  Kurs harian Bank Indonesia (kurs transaksi, tengah = (jual+beli)/2) untuk PR/PO bukan IDR berstatus Estimate.
// =====================================================================
const ACC_AP = '2-11100';   // Accounts Payable – Trade (Hutang Usaha)
const ACC_ADV = '1-14100';  // Advances to Suppliers (Uang Muka Pembelian)
const CB_TYPES = ['PRF', 'BPV', 'PCV', 'BKV'];
const FX_CURS = ['EUR', 'USD', 'SGD'];
function ensure_cb_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (one("SHOW TABLES LIKE 'siakun_files'") && !one("SHOW COLUMNS FROM siakun_files LIKE 'kind'")) q("ALTER TABLE siakun_files ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT ''"); // nonpkp = bukti non-PKP (doc_id = PRF atau kontak)
  if (one("SHOW TABLES LIKE 'siakun_files'") && one("SHOW TABLES LIKE 'siakun_fx_daily'")) return;
  q('CREATE TABLE IF NOT EXISTS siakun_fx_daily(rate_date DATE NOT NULL, currency VARCHAR(8) NOT NULL, buy DECIMAL(18,4) NOT NULL, sell DECIMAL(18,4) NOT NULL, mid DECIMAL(18,4) NOT NULL, source VARCHAR(200) NOT NULL, fetched_at DATETIME(6) NOT NULL, PRIMARY KEY(rate_date,currency)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  q('CREATE TABLE IF NOT EXISTS siakun_files(id CHAR(36) PRIMARY KEY, doc_id CHAR(36) NOT NULL, name VARCHAR(255) NOT NULL, mime VARCHAR(100) NOT NULL, size INT NOT NULL, data LONGBLOB NOT NULL, created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT \'\', KEY(doc_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
}
function setting_get(string $k): ?string { $v = val('SELECT value FROM siakun_settings WHERE `key`=?', [$k]); return $v === null ? null : (string)$v; }
function setting_put(string $k, string $v): void { q('INSERT INTO siakun_settings(`key`,value,updated_by,updated_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, $v, 'system', now6()]); }
function wib_now(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')); }
function http_get_text(string $url): ?string {
  $ua = 'Mozilla/5.0 (compatible; SiAkun/1.0; +https://siakun.ptams.id)';
  if (function_exists('curl_init')) { $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => $ua, CURLOPT_SSL_VERIFYPEER => true]); $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return ($b === false || $code !== 200) ? null : (string)$b; }
  $b = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20, 'header' => "User-Agent: $ua\r\n"]])); return $b === false ? null : $b;
}
function idnum(string $s): float { return (float)str_replace(',', '.', str_replace('.', '', $s)); }
// Ambil kurs transaksi BI (halaman resmi). Hari libur/akhir pekan: BI menampilkan kurs hari kerja terakhir.
function fx_fetch(): array {
  ensure_cb_schema();
  setting_put('fx_last_attempt', now6());
  $src = 'https://www.bi.go.id/id/statistik/informasi-kurs/transaksi-bi/default.aspx';
  $html = http_get_text($src);
  if ($html === null) { setting_put('fx_last_error', 'Bank Indonesia page could not be reached'); return ['ok' => false, 'error' => 'Bank Indonesia page could not be reached']; }
  $txt = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<\/t[dh]>/i', ' </td>', $html)), ENT_QUOTES, 'UTF-8'));
  $mon = ['januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4, 'mei' => 5, 'juni' => 6, 'juli' => 7, 'agustus' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12];
  if (!preg_match('/Update Terakhir\s+(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/u', $txt, $m) || !isset($mon[strtolower($m[2])])) { setting_put('fx_last_error', 'Rate date not found on the Bank Indonesia page'); return ['ok' => false, 'error' => 'Rate date not found']; }
  $date = sprintf('%04d-%02d-%02d', (int)$m[3], $mon[strtolower($m[2])], (int)$m[1]);
  $got = [];
  foreach (FX_CURS as $c) {
    if (!preg_match('/\b' . $c . '\s+([\d.]+,\d+)\s+([\d.]+,\d+)\s+([\d.]+,\d+)/', $txt, $r)) continue;
    $unit = idnum($r[1]) ?: 1; $sell = idnum($r[2]) / $unit; $buy = idnum($r[3]) / $unit;
    if ($sell <= 0 || $buy <= 0) continue;
    $mid = round(($sell + $buy) / 2, 4);
    q('INSERT INTO siakun_fx_daily(rate_date,currency,buy,sell,mid,source,fetched_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE buy=VALUES(buy), sell=VALUES(sell), mid=VALUES(mid), source=VALUES(source), fetched_at=VALUES(fetched_at)',
      [$date, $c, $buy, $sell, $mid, 'BI transaction rate (mid)', now6()]);
    $got[$c] = $mid;
  }
  if (!$got) { setting_put('fx_last_error', 'No EUR/USD/SGD rows found on the Bank Indonesia page'); return ['ok' => false, 'error' => 'No rates found']; }
  setting_put('fx_last_error', '');
  return ['ok' => true, 'date' => $date, 'rates' => $got];
}
function fx_latest(?string $cur = null): array {
  $out = []; $today = wib_now()->format('Y-m-d');
  foreach ($cur ? [$cur] : FX_CURS as $c) {
    $r = one('SELECT * FROM siakun_fx_daily WHERE currency=? AND rate_date<=? ORDER BY rate_date DESC LIMIT 1', [$c, $today]);
    if ($r) $out[$c] = ['mid' => (float)$r['mid'], 'buy' => (float)$r['buy'], 'sell' => (float)$r['sell'], 'date' => $r['rate_date']];
  }
  return $out;
}
// Dipanggil tiap kali aplikasi meminta kurs: kalau sudah lewat 10:00 WIB dan kurs hari ini belum ada, ambil (maks. 1x per 30 menit).
// Cron server (php api.php fx_fetch) juga bisa memanggil fx_fetch langsung.
function fx_due(): bool {
  $now = wib_now(); $today = $now->format('Y-m-d');
  if ((int)$now->format('G') < 10) return false;
  $last = val('SELECT MAX(rate_date) FROM siakun_fx_daily WHERE currency=?', ['EUR']);
  if ($last !== null && $last >= $today) return false;
  $att = setting_get('fx_last_attempt');
  return !($att !== null && $att !== '' && strtotime($att) > time() - 1800);
}
function fx_maybe_fetch(): void {
  if (!fx_due()) return;
  try { fx_fetch(); } catch (Throwable $e) { setting_put('fx_last_error', 'Rate fetch failed'); }
}
// Kurs yang tersimpan langsung dikirim; kalau perlu ambil baru dari BI ('due'), browser memanggil siakun_fx_refresh di belakang layar.
$FN['siakun_fx_today'] = function (array $a) { require_session($a['p_session_token'] ?? null); return fx_today_out(); };
$FN['siakun_fx_refresh'] = function (array $a) { require_session($a['p_session_token'] ?? null); ensure_cb_schema(); fx_maybe_fetch(); return fx_today_out(); };
function fx_today_out(): array {
  $rates = fx_latest(); $err = setting_get('fx_last_error') ?? '';
  $now = wib_now(); $today = $now->format('Y-m-d'); $wd = (int)$now->format('N') <= 5;
  $warn = '';
  if (!$rates) $warn = 'No Bank Indonesia rate yet' . ($err !== '' ? ' (' . $err . ')' : '');
  elseif ($err !== '' && $wd && (int)$now->format('G') >= 10 && ($rates['EUR']['date'] ?? '') < $today) $warn = 'Today\'s BI rate could not be fetched — using the last rate (' . ($rates['EUR']['date'] ?? '') . ')';
  return ['today' => $today, 'rates' => $rates, 'warning' => $warn, 'due' => fx_due()];
}

// ---------- helper dokumen Cash & Bank ----------
function doc_alloc(string $t, string $d): array {
  $y = (int)substr($d, 0, 4); $ym = substr($d, 0, 4) . substr($d, 5, 2);
  q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?)', [$t, $y, DOC_START[$t]]);
  $last = (int)val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$t, $y]);
  $max = val('SELECT MAX(base_no) FROM siakun_docs WHERE doc_type=? AND year=?', [$t, $y]);
  ensure_reg_schema();
  $n = max($last, $max === null ? DOC_START[$t] : (int)$max, reg_max($t, $y) ?? 0) + 1;
  q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, $t, $y]);
  return [$y, $ym, $n];
}
function cb_insert(array $u, string $t, string $d, string $party, ?string $contact, string $status, string $cur, float $total, array $doc): string {
  if (!isset($doc['sign'])) $doc['sign'] = sgn_default($u['username']);
  [$y, $ym, $n] = doc_alloc($t, $d); $id = uuid4(); $num = doc_number($t, $ym, $n, 0);
  q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,0,?,?,?,?,?,?,?,?,NULL,?,NULL,?,?,?,?)',
    [$id, $t, $y, $n, $ym, $num, $d, $party, $contact, $status, $cur, $total, jenc($doc), $u['username'], now6(), $u['username'], now6()]);
  reg_issue($t, $y, $n, $num, $d, $party, cb_subject($t, $doc), 'docs', $id, $u['username']);
  audit($u, 'doc', $t . ' created', $num);
  return $id;
}
// Isi kolom Subject di Document Register
function cb_subject(string $t, array $d): string {
  if ($t === 'PRF') return implode(' · ', array_filter([s($d['stage'] ?? ''), s($d['po_number'] ?? ''), s($d['invoice_no'] ?? '') !== '' ? 'Inv ' . $d['invoice_no'] : '']));
  return implode(' · ', array_filter([s($d['note'] ?? ''), implode(', ', array_filter(array_column($d['lines'] ?? [], 'prf_number')))]));
}
// Sekali jalan: nomor PRF/BPV lama (PRF-AMS-YYYYMM-1001, BPV-AMS-…) diganti ke pola FINA mulai 0001, urutan tetap; nomor lama disimpan (old_number / legacy_no)
function num_fina_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('num_fina_v1') !== null || db()->inTransaction()) return;
  ensure_reg_schema();
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='num_fina_v1' FOR UPDATE")) return;
    $map = [];
    foreach (['PRF', 'BPV'] as $t) {
      $n = [];
      foreach (q('SELECT * FROM siakun_docs WHERE doc_type=? ORDER BY year, base_no FOR UPDATE', [$t])->fetchAll() as $r) {
        $y = (int)$r['year']; $i = $n[$y] = ($n[$y] ?? 0) + 1; $no = doc_number($t, $r['ym'], $i, 0); $map[$r['number']] = $no; $d = dget($r); $d['old_number'] = $r['number'];
        q('UPDATE siakun_docs SET base_no=?, number=?, data=? WHERE id=?', [$i, $no, jenc($d), $r['id']]);
        q('UPDATE siakun_doc_register SET seq=?, doc_no=?, file_name=?, legacy_no=?, uniq_key=? WHERE ref_id=?', [$i, $no, reg_file($no, (string)$r['party'], ''), $r['number'], reg_key($t, $y, $i), $r['id']]);
      }
      q('DELETE FROM siakun_doc_counters WHERE doc_type=?', [$t]); foreach ($n as $y => $i) q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?)', [$t, $y, $i]);
    }
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type IN ('PRF','BPV')")->fetchAll() as $r) {
      $d = dget($r); foreach ($d['lines'] ?? [] as $i => $l) if (isset($l['prf_number'], $map[$l['prf_number']])) $d['lines'][$i]['prf_number'] = $map[$l['prf_number']];
      if (isset($d['paid_by']['number'], $map[$d['paid_by']['number']])) $d['paid_by']['number'] = $map[$d['paid_by']['number']];
      q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); q('UPDATE siakun_doc_register SET subject=? WHERE ref_id=?', [cb_subject($r['doc_type'], $d), $r['id']]);
    }
    foreach (REG_KINDS as $k) if (in_array($k[0], ['PRF', 'BPV'], true)) q('UPDATE siakun_reg_kinds SET pattern=?, start_no=? WHERE code=?', [$k[2], $k[3], $k[0]]);
    setting_put('num_fina_v1', now6()); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'register', 'PRF and BPV renumbered to the FINA pattern', count($map) . ' documents');
  });
}
// Sekali jalan: kode pos kantor AMS 15220 -> 15324 di dokumen Draft, Contacts, dan Settings. Dokumen yang sudah ditandatangani/terkirim tidak disentuh.
function zip_fix(string $x): string { return preg_replace('/(Graha Raya(?:(?!Graha Raya).){0,160}?)\b15220\b/su', '${1}15324', $x) ?? $x; }
function zip_ams_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('zip_ams_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='zip_ams_v1' FOR UPDATE")) return;
    $n = [];
    foreach ([['siakun_docs', 'id', 'data', " AND status='Draft'"], ['siakun_quotations', 'id', 'data', " AND status='Draft'"], ['siakun_contacts', 'id', 'address', ''], ['siakun_settings', 'key', 'value', '']] as [$t, $k, $c, $w]) {
      $n[$t] = 0;
      foreach (q("SELECT `$k` k, `$c` c FROM $t WHERE `$c` LIKE '%15220%'$w FOR UPDATE")->fetchAll() as $r) { $x = zip_fix((string)$r['c']); if ($x !== $r['c']) { q("UPDATE $t SET `$c`=? WHERE `$k`=?", [$x, $r['k']]); $n[$t]++; } }
    }
    setting_put('zip_ams_v1', now6()); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'settings', 'AMS postal code 15220 changed to 15324', jenc($n));
  });
}
function cb_undo_counter(array $r): void { q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=? AND last_no=?', [(int)$r['base_no'] - 1, $r['doc_type'], $r['year'], $r['base_no']]); }
function dget(array $r): array { $d = jdec($r['data']); return is_array($d) ? $d : []; }
function cur_norm(string $c): string { $c = strtoupper(trim($c)); return $c === 'EURO' ? 'EUR' : ($c === '' ? 'IDR' : $c); }
// ---------- Jatuh tempo pembayaran supplier (arahan konsultan pajak AMS, 25 Des 2026) ----------
// Due Date = tanggal berkas tagihan diterima AMS + ToP PO (hari kalender), BUKAN dari tanggal invoice supplier.
// ToP PO: ada jumlah hari = dipakai; bayar sebelum/saat barang dikirim (CBD, COD, Cash) = 0 hari; lainnya atau kosong = 14 hari (syarat invoice di PO AMS).
// Back to Back (b2b) = dibayar setelah customer membayar AMS: tidak ada hitungan otomatis, Due Date diisi manual oleh Finance.
const TOP_DEFAULT = 14;
function po_top_text(array $po): string {
  $t = trim(s(dget($po)['top'] ?? '')); if ($t !== '') return preg_replace('/\s+/u', ' ', $t);
  $h = array_key_exists('snapshot', $po) ? s($po['snapshot']) : s(val('SELECT snapshot FROM siakun_docs WHERE id=?', [$po['id']]) ?? ''); // PO dari Excel: baca salinan tab-nya
  if ($h === '' || !preg_match('/Term of Payment(.*?)<\/tr>/isu', $h, $m)) return '';
  foreach (preg_split('/<\/td>/i', $m[1]) as $c) { $c = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', ' ', $c)), ENT_QUOTES, 'UTF-8'); $c = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $c), " :"); if ($c !== '') return $c; }
  return '';
}
function po_top(array $po): array {
  $t = po_top_text($po);
  if ($t === '') return ['text' => '', 'days' => TOP_DEFAULT, 'src' => 'none'];
  if (preg_match('/\bback\s*[- ]?\s*to\s*[- ]?\s*back\b/i', $t)) return ['text' => $t, 'days' => null, 'src' => 'b2b'];
  if (preg_match('/^\d{1,3}$/', $t)) return ['text' => $t, 'days' => (int)$t, 'src' => 'days'];
  if (preg_match('/(?<![\d.,])(\d{1,3})\s*(?:\([^)]*\)\s*)?(?:calendar\s+|kalender\s+|working\s+|business\s+)?(?:days?|hari)\b/iu', $t, $m) || preg_match('/\bnet\s*(\d{1,3})\b/i', $t, $m)) return ['text' => $t, 'days' => (int)$m[1], 'src' => 'days'];
  if (preg_match('/\b(?:cbd|cod)\b|cash\s+(?:before|on)\s+delivery|before\s+delivery|sebelum\s+(?:barang\s+)?(?:di)?kirim|^cash$/iu', $t)) return ['text' => $t, 'days' => 0, 'src' => 'cash'];
  return ['text' => $t, 'days' => TOP_DEFAULT, 'src' => 'nodays'];
}
function due_auto(?string $received, ?int $days): ?string { return $received === null || $days === null ? null : (new DateTimeImmutable($received))->modify('+' . $days . ' days')->format('Y-m-d'); }
// Sekali jalan: ToP semua PRF lama diambil dari PO-nya, Due Date dihitung ulang. PRF tanpa tanggal terima berkas: Due Date tetap kosong (tidak dikarang).
function prf_due_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_due_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_due_v1' FOR UPDATE")) return; $log = [];
    foreach (q("SELECT id,number,status,data FROM siakun_docs WHERE doc_type='PRF' FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); $t = $po ? po_top($po) : ['text' => s($d['po_top'] ?? ''), 'days' => TOP_DEFAULT, 'src' => 'none'];
      $old = $d['due_date'] ?? null; $rd = datev(s($d['received_date'] ?? '')); $new = $rd && $t['days'] !== null && $r['status'] !== 'Returned' ? due_auto($rd, $t['days']) : null;
      $d['po_top'] = $t['text']; $d['top_days'] = $t['days']; $d['top_src'] = $t['src']; $d['due_date'] = $new; $d['due_manual'] = false;
      q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $log[] = ['prf' => $r['number'], 'days' => $t['days'], 'src' => $t['src'], 'old' => $old, 'new' => $new];
    }
    setting_put('prf_due_v1', jenc(['at' => now6(), 'rows' => $log])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'PRF due dates recalculated: date received + PO term of payment', count($log) . ' PRF');
  });
}
// Riwayat tanggal terima & Due Date di PRF (tampil di Revision History): siapa, kapan, lama → baru, alasan
function prf_log(array &$d, array $u, ?string $rd0, ?string $due0, string $reason, ?string $at = null): void {
  $rd1 = $d['received_date'] ?? null; $due1 = $d['due_date'] ?? null; if ($rd0 === $rd1 && $due0 === $due1) return;
  $d['date_log'][] = ['at' => $at ?? now6(), 'by' => $u['username'], 'name' => $u['name'], 'received' => [$rd0, $rd1], 'due' => [$due0, $due1], 'manual' => !empty($d['due_manual']), 'reason' => $reason];
}
// Sekali jalan: (1) isian tanggal terima sebelum ada Revision History disalin dari audit log, (2) PRF ber-PO Back to Back: Due Date otomatis 14 hari dikosongkan
function prf_due_v2(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_due_v2') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_due_v2' FOR UPDATE")) return; $log = []; $h = [];
    foreach (q("SELECT event_time,username,user_name,detail FROM siakun_audit_logs WHERE action='PRF date received and due date' ORDER BY event_time")->fetchAll() as $x)
      if (preg_match('/^(\S+) · received (\d{4}-\d\d-\d\d) · due (\S+) > (\d{4}-\d\d-\d\d)( \(manual\))?$/u', (string)$x['detail'], $m)) $h[$m[1]][] = [$x, $m];
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PRF' FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); $was = $d; $prev = null; $e = [];
      foreach ($h[$r['number']] ?? [] as [$x, $m]) { $e[] = ['at' => (string)$x['event_time'], 'by' => $x['username'], 'name' => $x['user_name'], 'received' => [$prev, $m[2]], 'due' => [$m[3] === '-' ? null : $m[3], $m[4]], 'manual' => !empty($m[5]), 'reason' => 'No reason recorded (entered before reasons were required)']; $prev = $m[2]; }
      if ($e) $d['date_log'] = $e;
      $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); $t = $po ? po_top($po) : null;
      if ($t && $t['src'] === 'b2b') { $due0 = $d['due_date'] ?? null; $d['top_days'] = null; $d['top_src'] = 'b2b'; $d['po_top'] = $t['text'];
        if (empty($d['due_manual'])) { $d['due_date'] = null; prf_log($d, ['username' => 'system', 'name' => 'System'], $d['received_date'] ?? null, $due0, 'Back to Back: no automatic Due Date, Finance enters it'); } }
      if ($d != $was) { q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $log[] = $r['number']; }
    }
    setting_put('prf_due_v2', jenc(['at' => now6(), 'prf' => $log])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'PRF: Back to Back due dates cleared, date history added', implode(', ', $log));
  });
}
$FN['siakun_po_top'] = function (array $a) { require_session($a['p_session_token'] ?? null); $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($a['p_id'] ?? '')]); if (!$po) throw new ApiError('Choose a Purchase Order'); return po_top($po); };
function money(float $v): float { return round($v, 2); }
function acct(string $code): array { $a = one('SELECT * FROM siakun_accounts WHERE code=?', [$code]); if (!$a) throw new ApiError('Account ' . $code . ' not found in the Chart of Accounts'); return $a; }

// ---------- Dokumen wajib PRF: ditentukan SiAkun (aturan Ratu 26 Des 2026) ----------
// prf_plan() membaca PO + Contacts + tagihan sebelumnya, lalu menentukan: PKP/non-PKP, barang/jasa, DP/termin/pelunasan, dan dokumen yang wajib.
// User hanya mengisi nomor + tanggal dokumen wajib. Finance bisa mengoreksi jenisnya (data.ov); koreksi tercatat di Revision History.
const PRF_FLD = ['invoice' => ['Invoice', 'invoice_no', 'invoice_date'], 'tax2' => ['Tax Invoice', 'tax_invoice_no', 'tax_invoice_date'], 'ftz' => ['PPFTZ-01', 'ftz_no', 'ftz_date'], 'do' => ['Delivery Order', 'do_no', 'do_date'], 'bast' => ['BAST', 'bast_no', 'bast_date'], 'btb' => ['Goods Receipt', 'btb_no', 'btb_date']];
const PRF_KIND = ['goods' => 'Goods', 'service' => 'Service', 'undername' => 'Undername service'];
const PRF_STAGE = ['dp' => 'Advance payment', 'term' => 'Progress payment', 'final' => 'Final payment', 'before' => 'Paid before delivery'];
function prf_contact(array $d): ?array { $c = s($d['contact_id'] ?? '') !== '' ? one('SELECT * FROM siakun_contacts WHERE id=?', [$d['contact_id']]) : null; return $c ?: one('SELECT * FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?) LIMIT 1', [trim(s($d['supplier'] ?? ''))]); }
function contact_proofs(string $cid): array { return q("SELECT id,name,created_by,created_at FROM siakun_files WHERE doc_id=? AND kind='nonpkp' ORDER BY created_at", [$cid])->fetchAll(); }
// Jasa: kontak Subcon, atau lebih dari separuh nilai item PO berupa instalasi / logistik / jasa
function po_is_service(array $po, ?array $c): bool {
  if ($c && in_array('Subcon', jdec($c['types']) ?: [], true)) return true;
  $svc = 0.0; $all = 0.0; $n = 0; $m = 0;
  foreach (dget($po)['items'] ?? [] as $it) { if (!is_array($it)) continue; $v = isset($it['total']) && is_numeric($it['total']) ? (float)$it['total'] : (float)numv(jtext($it['qty'] ?? 0) ?? 0) * (float)numv(jtext($it['price'] ?? 0) ?? 0); $all += $v; $n++;
    if (preg_match('/\b(jasa|instalasi|pemasangan|installation|services?|logisti[ck]s?|ekspedisi|expedition|freight|trucking|pengiriman|subkon|subcon\w*|upah|man\s?power|labou?r|sewa|rental)\b/iu', s(jtext($it['desc'] ?? '') ?? ''))) { $svc += $v; $m++; } }
  return $all > 0 ? $svc > $all / 2 : $n > 0 && $m > $n / 2;
}
// Jasa importir undername: ada item PO bertulisan undername (dan supplier-nya bukan luar negeri)
function po_is_undername(array $po, ?array $c): bool { if (($c['tax_status'] ?? '') === 'Overseas') return false; foreach (dget($po)['items'] ?? [] as $it) if (is_array($it) && preg_match('/under\s*-?\s*name/i', s(jtext($it['desc'] ?? '') ?? ''))) return true; return false; }
// Barang dikirim ke Batam (FTZ): dibaca dari PO, termasuk PO lama dari Excel (salinan tab-nya)
function po_to_batam(array $po): bool { $h = array_key_exists('snapshot', $po) ? s($po['snapshot']) : s(val('SELECT snapshot FROM siakun_docs WHERE id=?', [$po['id']]) ?? ''); return stripos(s(jtext(dget($po)['deliver_to'] ?? '') ?? '') . ' ' . strip_tags($h), 'batam') !== false; }
function po_deliver_to(array $po): string {
  $t = trim(s(jtext(dget($po)['deliver_to'] ?? '') ?? '')); if ($t !== '') return $t;
  $h = array_key_exists('snapshot', $po) ? s($po['snapshot']) : s(val('SELECT snapshot FROM siakun_docs WHERE id=?', [$po['id']]) ?? ''); $h = html_entity_decode(strip_tags(preg_replace('/<(?:td|tr|br|div|p)\b[^>]*>/i', ' ', $h)), ENT_QUOTES, 'UTF-8');
  return preg_match('/Deliver\s*to\s*:?(.*?)(?:Amount\s+in|Term\s+of\s+Payment|$)/isu', $h, $m) ? trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $m[1]), ' :') : '';
}
// Drop ship: PO tidak dikirim ke AMS, dan barangnya sampai ke customer (dari DO yang memuat item PO ini, atau nama customer di "Deliver to" PO)
function po_is_drop(array $po): bool {
  $to = po_deliver_to($po); if ($to === '' || preg_match('/andrika|venice\s+arcade|\bAMS\b/iu', $to)) return false; $hit = false;
  foreach (q("SELECT year,party,data FROM siakun_docs WHERE doc_type='DO' AND status NOT IN ('Revised','Cancelled')")->fetchAll() as $r) foreach (jdec($r['data'])['sections'] ?? [] as $sec) foreach ($sec['items'] ?? [] as $it)
    if (($it['po_id'] ?? '') === $po['id'] || ((int)($it['po_base'] ?? 0) === (int)$po['base_no'] && (int)$r['year'] === (int)$po['year']) || (string)($it['po_number'] ?? '') === (string)$po['number'] || preg_match('/^PO-AMS-' . (int)$po['year'] . '\d{2}-' . (int)$po['base_no'] . '\b/', s($it['po_number'] ?? ''))) { if (preg_match('/andrika/i', (string)$r['party'])) return false; $hit = true; }
  if ($hit) return true;
  foreach (q("SELECT name,types FROM siakun_contacts")->fetchAll() as $c) if (in_array('Customer', jdec($c['types']) ?: [], true) && ulen(trim((string)$c['name'])) > 5 && mb_stripos($to, trim((string)$c['name'])) !== false) return true;
  return false;
}
// Barang proyek (5-12100) atau stok (1-13100): kolom Project di PR, atau kirim ke Batam = proyek; drop ship dan lainnya = stok
function po_goods(array $po, bool $drop): string {
  if ($drop) return 'stock'; $d = dget($po); $pr = one("SELECT data FROM siakun_docs WHERE doc_type='PR' AND (id=? OR (year=? AND base_no=?)) ORDER BY rev DESC LIMIT 1", [s($d['pr_id'] ?? ''), (int)$po['year'], (int)($d['pr_base'] ?? 0)]);
  if ($pr) foreach (jdec($pr['data'])['items'] ?? [] as $it) if (is_array($it) && trim(s(jtext($it['project'] ?? '') ?? ''), " -\t") !== '') return 'project';
  return po_to_batam($po) ? 'project' : 'stock';
}
const PRF_DROP = ['ams' => 'Delivered to AMS', 'customer' => 'Direct to customer'];
const PRF_GOODS = ['project' => 'Project goods', 'stock' => 'Stock'];
const ADV_TO = ['project' => '5-12100', 'stock' => '1-13100']; // Project Materials / Inventory – Trading Goods
const DROP_WHY = 'direct delivery to customer';
// $selfId = PRF yang sedang diedit; hanya tagihan yang dibuat lebih dulu yang dihitung
function prf_plan(array $po, ?array $c, ?float $amount, array $ov, ?string $selfId): array {
  $mine = $selfId ? s(val('SELECT created_at FROM siakun_docs WHERE id=?', [$selfId]) ?? '') : ''; $T = (float)$po['total']; $top = po_top($po); $billed = 0.0; $n = 1;
  foreach (q("SELECT id,number,total,created_at FROM siakun_docs WHERE doc_type='PRF' AND id<>? AND JSON_EXTRACT(data,'$.po_year')=? AND JSON_EXTRACT(data,'$.po_base')=?", [$selfId ?? '', (int)$po['year'], (int)$po['base_no']])->fetchAll() as $x) if ($mine === '' || (string)$x['created_at'] < $mine) { $billed += (float)$x['total']; $n++; }
  $t = $top['text']; $terms = [];
  if (preg_match_all('/\bIDR\s*([\d.,]*\d)/i', $t, $m) && count($m[1]) > 1) { $terms = array_map(fn($x) => (float)preg_replace('/[.,]/', '', $x), $m[1]); if (abs(array_sum($terms) - $T) > 2) $terms = []; }
  if (!$terms && preg_match_all('/(\d{1,3}(?:[.,]\d+)?)\s*%/', $t, $m) && count($m[1]) > 1) { $pc = array_map(fn($x) => (float)str_replace(',', '.', $x), $m[1]); if (abs(array_sum($pc) - 100) < 0.01) $terms = array_map(fn($x) => round($T * $x / 100, cur_norm($po['currency']) === 'IDR' ? 0 : 2), $pc); }
  $left = max(0.0, round($T - $billed, 2)); $sug = $n < count($terms) && abs(array_sum(array_slice($terms, 0, $n - 1)) - $billed) < 2 ? $terms[$n - 1] : $left; if ($sug > $left) $sug = $left;
  $A = $amount !== null && $amount > 0 ? $amount : $sug; $dp = (bool)preg_match('/\bdp\b|down\s*payment|uang\s*muka|\badvance\b/i', $t);
  $kind0 = po_is_undername($po, $c) ? 'undername' : (po_is_service($po, $c) ? 'service' : 'goods'); $part = $billed + $A < $T - 1;
  $st0 = $part ? ($n === 1 && $dp ? 'dp' : 'term') : 'final'; if ($kind0 === 'goods' && $st0 !== 'dp' && $top['src'] === 'cash') $st0 = 'before'; // ToP: lunas sebelum barang dikirim
  $kind = isset(PRF_KIND[$ov['kind'] ?? '']) ? $ov['kind'] : $kind0; $svc = $kind !== 'goods'; $st = isset(PRF_STAGE[$ov['stage'] ?? '']) ? $ov['stage'] : $st0; if ($svc && $st === 'before') $st = $part ? 'term' : 'final';
  $tax = $c['tax_status'] ?? ''; $under = $kind === 'undername'; $np = $tax === 'Non-PKP' && !$under; $imp = $tax === 'Overseas' && !$svc; $route0 = $imp ? (po_to_batam($po) ? 'batam' : 'other') : ''; $route = $imp && in_array($ov['route'] ?? '', ['batam', 'other'], true) ? $ov['route'] : $route0;
  $drop0 = $svc ? '' : (po_is_drop($po) ? 'customer' : 'ams'); $drop = !$svc && isset(PRF_DROP[$ov['drop'] ?? '']) ? $ov['drop'] : $drop0; $dc = $drop === 'customer'; $why = []; $later = []; $note = '';
  if ($np) $why['tax2'] = 'non-PKP'; if ($tax === 'Overseas') $why['tax2'] = 'overseas supplier';
  if ($under) { $why['tax2'] = 'tax treatment pending'; $note = 'Tax treatment pending confirmation'; } // PPN & PPh 23 jasa undername belum ditentukan: tidak ada aturan pajak otomatis
  if ($svc) { $why['ftz'] = $why['do'] = $why['btb'] = 'service'; if ($st === 'dp') $why['bast'] = 'advance payment'; }
  else {
    $why['bast'] = 'goods'; $ftz = $route === 'batam'; if (!$ftz) $why['ftz'] = 'not an import to Batam'; else $why['do'] = $why['btb'] = 'direct import to Batam';
    if ($st === 'dp') { $why['do'] = $why['btb'] = 'advance payment'; if ($ftz) $why['ftz'] = 'advance payment'; }
    elseif ($dc && !$ftz) $why['btb'] = DROP_WHY; // drop ship: diganti Delivery Order yang ditandatangani customer
    if ($st === 'before') { $later = prf_later($ftz, $dc); unset($why['do'], $why['btb']); if ($dc) $why['btb'] = DROP_WHY; elseif ($ftz) $why['do'] = 'direct import to Batam'; } // CBD: dokumen kirim dilengkapi setelah barang datang
    if ($route === 'other') $note = 'Overseas goods not delivered to Batam: no customs document rule yet';
  }
  $adv = $st === 'before'; $vat = null; if ($adv && !isset($why['tax2'])) { $tt = dget($po)['totals'] ?? null; $vat = is_array($tt) && (float)($tt['total'] ?? 0) > 0 ? round($A * (float)$tt['vat'] / (float)$tt['total'], cur_norm($po['currency']) === 'IDR' ? 0 : 2) : round($A * 11 / 111, cur_norm($po['currency']) === 'IDR' ? 0 : 2); }
  $goods0 = $adv ? po_goods($po, $dc) : ''; $goods = $adv && isset(PRF_GOODS[$ov['goods'] ?? '']) ? $ov['goods'] : $goods0;
  $multi = $n > 1 || $part; $lab = (!$multi && $st === 'final' ? 'Full payment' : PRF_STAGE[$st]) . ($multi ? ' (Term ' . (roman($n) ?? $n) . ')' : '');
  return ['tax' => $tax, 'kind' => $kind, 'stage' => $st, 'route' => $route, 'drop' => $drop, 'goods' => $goods, 'adv' => $adv, 'vat' => $vat, 'auto' => ['kind' => $kind0, 'stage' => $st0, 'route' => $route0, 'drop' => $drop0, 'goods' => $goods0], 'term' => $n, 'text' => ($tax !== '' ? $tax : 'Tax status not set') . ' · ' . PRF_KIND[$kind] . ($route === 'batam' ? ' · Direct to Batam' : '') . ($dc ? ' · Direct to customer' : '') . ' · ' . $lab,
    'req' => array_values(array_filter(array_keys(PRF_FLD), fn($k) => !isset($why[$k]) && !in_array($k, $later, true))), 'later' => $later, 'note' => $note, 'why' => $why, 'proof' => $np, 'need_tax' => !$under, 'amount' => $sug, 'left' => $left, 'billed' => round($billed, 2), 'total' => $T, 'top' => $top, 'contact' => $c ? ['id' => $c['id'], 'name' => $c['name']] : null, 'proofs' => $np ? array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name']], contact_proofs($c['id'])) : []];
}
function prf_later(bool $ftz, bool $dc): array { return array_merge($ftz ? ['ftz'] : [], $dc ? ['do'] : ($ftz ? ['btb'] : ['do', 'btb'])); }
// Uang muka ke supplier (PRF CBD baru, bukan yang tertaut Bank Transactions): saat dibayar masuk 1-14100; setelah Goods Receipt terisi
// (drop ship: Delivery Order yang ditandatangani customer) dipindah ke 5-12100 / 1-13100. Baris jurnal hanya ditambah, koreksi = baris balik + baris baru.
function adv_sync(array &$d, string $num, ?string $revDate = null): void {
  if (empty($d['adv']) || !empty($d['no_journal'])) return; $k = ($d['drop'] ?? '') === 'customer' ? 'do' : 'btb'; $amt = (float)($d['paid_by']['adv'] ?? 0); $want = null;
  if ($amt > 0 && ($d['docst'][$k] ?? '') === 'received') $want = ['date' => max((string)$d[PRF_FLD[$k][2]], (string)$d['paid_by']['date']), 'account' => ADV_TO[$d['goods'] ?? ''] ?? ADV_TO['stock'], 'amount' => $amt];
  $have = $d['adv_move'] ?? null; if ($have == $want) return;
  $put = function (array $m, bool $rev, string $date) use (&$d, $num, $k): void { $t = ($rev ? 'Reversal: ' : '') . $date . ' · goods received · ' . $num . ' · ' . ($d['po_number'] ?? '') . ($rev ? '' : ' · ' . PRF_FLD[$k][0] . ' ' . ($d[PRF_FLD[$k][1]] ?? ''));
    foreach ([[$m['account'], !$rev], [ACC_ADV, $rev]] as [$c, $dr]) { $ac = acct($c); $d['journal'][] = ['date' => $date, 'account' => $c, 'account_name' => $ac['name'], 'memo' => $t, 'debit' => $dr ? $m['amount'] : 0, 'credit' => $dr ? 0 : $m['amount']]; } };
  if ($have) $put($have, true, $revDate ?? $have['date']); if ($want) $put($want, false, $want['date']); $d['adv_move'] = $want;
}
// Dokumen kirim PRF CBD (data.later): received / later. data.await = yang belum terisi → status kecil "Awaiting delivery documents"
function prf_await(array &$d): void { $d['await'] = []; foreach ($d['later'] ?? [] as $k) { [$l, $no, $dt] = PRF_FLD[$k]; $ok = s($d[$no] ?? '') !== '' && !empty($d[$dt]); $d['docst'][$k] = $ok ? 'received' : 'later'; if (!$ok) $d['await'][] = $l; } }
// Keadaan tiap dokumen (docst: received / missing / nr) + yang kurang. true = lengkap
function prf_eval(array &$d, array $pl): bool {
  $st = []; $miss = []; foreach (PRF_FLD as $k => [$l, $no, $dt]) { if (isset($pl['why'][$k])) { $st[$k] = 'nr'; continue; } if (in_array($k, $pl['later'], true)) continue; $a = s($d[$no] ?? '') !== ''; $b = !empty($d[$dt]); $st[$k] = $a && $b ? 'received' : 'missing'; if (!$a || !$b) $miss[] = $l . ($a ? ' date' : ($b ? ' number' : '')); }
  if ($pl['proof'] && !$pl['proofs']) $miss[] = 'Non-PKP proof'; if ($pl['tax'] === '' && $pl['need_tax']) $miss[] = 'tax status of the supplier in Contacts';
  $d['docst'] = $st; $d['why'] = $pl['why']; $d['missing'] = $miss; $d['kind'] = $pl['kind']; $d['stage_auto'] = $pl['stage']; $d['plan_text'] = $pl['text']; $d['later'] = $pl['later']; $d['tax_note'] = $pl['note']; $d['drop'] = $pl['drop']; $d['goods'] = $pl['goods']; prf_await($d);
  if (empty($d['no_journal'])) { $d['adv'] = $pl['adv']; if ($pl['vat'] === null) unset($d['vat']); elseif (!isset($d['vat'])) $d['vat'] = $pl['vat']; }
  unset($d['na'], $d['checklist'], $d['bill'], $d['proof_files']); return !$miss;
}
function prf_mark_log(array &$d, array $u, string $what, string $from, string $to, string $why = ''): void { if ($from !== $to) $d['date_log'][] = ['at' => now6(), 'by' => $u['username'], 'name' => $u['name'], 'doc' => $what, 'mark' => [$from !== '' ? $from : '-', $to !== '' ? $to : '-'], 'reason' => $why]; }
// Nomor + tanggal dokumen dan koreksi jenis dari form ke $d; perubahan dicatat otomatis (lama → baru)
function prf_docs_in(array &$d, array $p, array $u, array $od, bool $log): void {
  $show = fn($x, $no, $dt) => trim(s($x[$no] ?? '') . (!empty($x[$dt]) ? ' · ' . (new DateTimeImmutable($x[$dt]))->format('j M Y') : ''), ' ·');
  foreach (PRF_FLD as $k => [$l, $no, $dt]) {
    $d[$no] = array_key_exists($no, $p) ? preg_replace('/\s+/u', ' ', trim(s($p[$no]))) : s($od[$no] ?? ''); if (ulen($d[$no]) > 100) throw new ApiError($l . ': the number is too long');
    $d[$dt] = array_key_exists($dt, $p) ? datev(s($p[$dt])) : ($od[$dt] ?? null); if ($d[$dt] && $d[$dt] > wib_today()) throw new ApiError($l . ': the date cannot be in the future');
    if ($log) prf_mark_log($d, $u, $l, $show($od, $no, $dt), $show($d, $no, $dt));
  }
  $ov = is_array($p['ov'] ?? null) ? $p['ov'] : ($od['ov'] ?? []); $d['ov'] = array_filter(['kind' => isset(PRF_KIND[$ov['kind'] ?? '']) ? $ov['kind'] : '', 'route' => in_array($ov['route'] ?? '', ['batam', 'other'], true) ? $ov['route'] : '', 'drop' => isset(PRF_DROP[$ov['drop'] ?? '']) ? $ov['drop'] : '', 'goods' => isset(PRF_GOODS[$ov['goods'] ?? '']) ? $ov['goods'] : '', 'stage' => isset(PRF_STAGE[$ov['stage'] ?? '']) ? $ov['stage'] : '']);
}
function prf_ov_log(array &$d, array $u, array $od, array $pl): void { // koreksi jenis terhadap hasil otomatis / nilai sebelumnya
  $was = ['kind' => s($od['ov']['kind'] ?? '') ?: $pl['auto']['kind'], 'stage' => s($od['ov']['stage'] ?? '') ?: $pl['auto']['stage']];
  if (($od['ov'] ?? []) == $d['ov']) return;
  prf_mark_log($d, $u, 'Purchase type', PRF_KIND[$was['kind']] ?? '', PRF_KIND[$pl['kind']], 'Corrected by Finance'); $rt = ['batam' => 'Direct to Batam', 'other' => 'Other route']; if ($pl['route'] !== '') prf_mark_log($d, $u, 'Import route', $rt[s($od['ov']['route'] ?? '') ?: $pl['auto']['route']] ?? '', $rt[$pl['route']], 'Corrected by Finance');
  if ($pl['drop'] !== '') prf_mark_log($d, $u, 'Delivery', PRF_DROP[s($od['ov']['drop'] ?? '') ?: $pl['auto']['drop']] ?? '', PRF_DROP[$pl['drop']], 'Corrected by Finance'); prf_mark_log($d, $u, 'Billing type', PRF_STAGE[$was['stage']] ?? '', PRF_STAGE[$pl['stage']], 'Corrected by Finance');
}
$FN['siakun_prf_plan'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_menu($u, 'kas'); ensure_cb_schema();
  $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($a['p_po_id'] ?? '')]); if (!$po) throw new ApiError('Choose a Purchase Order'); $amt = (float)numv(s($a['p_amount'] ?? '0'));
  return prf_plan($po, prf_contact(['contact_id' => s($a['p_contact_id'] ?? '') ?: $po['contact_id'], 'supplier' => $po['party']]), $amt > 0 ? $amt : null, is_array($a['p_ov'] ?? null) ? $a['p_ov'] : [], s($a['p_id'] ?? '') ?: null);
};
function proof_bin(array $f): array {
  $name = trim(basename(s($f['name'] ?? 'file'))) ?: 'file'; $mime = s($f['mime'] ?? '');
  if (!preg_match('#^(image/(png|jpeg|webp)|application/pdf)$#', $mime)) throw new ApiError('Only PDF, JPG, PNG or WEBP files');
  $bin = base64_decode(s($f['data'] ?? ''), true); if ($bin === false || $bin === '') throw new ApiError('Empty file'); if (strlen($bin) > 5 * 1024 * 1024) throw new ApiError('File is larger than 5 MB');
  return [$name, $mime, $bin];
}
function proof_store(string $ref, array $f, array $u, string $kind = 'nonpkp'): array { [$name, $mime, $bin] = proof_bin($f); $fid = uuid4(); q('INSERT INTO siakun_files(id,doc_id,name,mime,size,data,created_by,created_at,kind) VALUES(?,?,?,?,?,?,?,?,?)', [$fid, $ref, $name, $mime, strlen($bin), $bin, $u['username'], now6(), $kind]); return ['id' => $fid, 'name' => $name, 'by' => $u['username'], 'at' => now6()]; }
// Hitung ulang satu PRF yang belum dibayar. PRF tertaut bank (no_journal): status bayar tidak pernah diubah, hanya keterangan dokumennya.
function prf_reeval(array $r, array $d, array $u): void {
  $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); if (!$po) return;
  $ok = prf_eval($d, prf_plan($po, prf_contact($d), (float)$r['total'], $d['ov'] ?? [], $r['id'])); $st = $r['status'];
  if (empty($d['no_journal'])) { $d['complete'] = $ok; $st = $ok ? 'Received' : 'Returned';
    if ($st !== $r['status']) { $due0 = $d['due_date'] ?? null; if (!$ok) $d['due_date'] = null; elseif (empty($d['due_manual']) || empty($due0)) { $d['due_date'] = due_auto($d['received_date'] ?? null, $d['top_days'] ?? null); $d['due_manual'] = false; } prf_log($d, $u, $d['received_date'] ?? null, $due0, $ok ? 'Required documents complete' : 'Missing: ' . implode(', ', $d['missing'])); } }
  if ($d != dget($r) || $st !== $r['status']) q('UPDATE siakun_docs SET status=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$st, jenc($d), $u['username'], now6(), $r['id']]);
}
function prf_refresh(array $u, array $c): void { foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PRF' AND status IN ('Received','Returned') AND (contact_id=? OR LOWER(TRIM(party))=LOWER(?)) FOR UPDATE", [$c['id'], trim((string)$c['name'])])->fetchAll() as $r) prf_reeval($r, dget($r), $u); }
// Sekali jalan: PRF yang belum dibayar ikut aturan dokumen wajib yang baru (nominal, status bayar, jurnal tidak berubah)
function prf_docs_v2(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_docs_v2') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_docs_v2' FOR UPDATE")) return; $n = [];
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PRF' AND status IN ('Received','Returned') FOR UPDATE")->fetchAll() as $r) { $d = dget($r); if (empty($d['tax_invoice_date']) && s($d['tax_invoice_no'] ?? '') !== '' && preg_match('/tax invoice(?: No\. \d+,| dated)? (\d{1,2} [A-Z][a-z]{2} \d{4})/i', s($d['note'] ?? ''), $m)) $d['tax_invoice_date'] = date('Y-m-d', strtotime($m[1])); prf_reeval($r, $d, ['username' => s($r['updated_by']) ?: 'system', 'name' => 'System']); $n[] = $r['number']; }
    setting_put('prf_docs_v2', jenc(['at' => now6(), 'prf' => $n])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'Unpaid PRFs follow the automatic document rules', implode(', ', $n));
  });
}
// Sekali jalan (keputusan Ratu 26 Des 2026): PRF CBD lama yang sudah Paid diberi tanda "Awaiting delivery documents" supaya DO + Goods Receipt bisa dilengkapi.
// Hanya data.later/await/docst/why/drop yang ditambah; nominal, status bayar, jurnal, saldo bank tidak disentuh.
function prf_cbd_old_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_cbd_old_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_cbd_old_v1' FOR UPDATE")) return; $n = [];
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PRF' AND status='Paid' FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); if (empty($d['no_journal']) || !empty($d['later'])) continue; $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); if (!$po) continue;
      $pl = prf_plan($po, prf_contact($d), (float)$r['total'], [], $r['id']); if ($pl['stage'] !== 'before') continue;
      $d['later'] = $pl['later']; $d['drop'] = $pl['drop']; $d['why'] = array_intersect_key($pl['why'], ['do' => 1, 'btb' => 1]); $d['docst'] = array_map(fn() => 'nr', $d['why']); prf_await($d);
      q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n[] = $r['number'] . ($pl['drop'] === 'customer' ? ' (direct to customer)' : '');
    }
    setting_put('prf_cbd_old_v1', jenc(['at' => now6(), 'prf' => $n])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'Paid CBD PRFs marked: awaiting delivery documents', implode(', ', $n));
  });
}
// Bukti non-PKP: cukup sekali di Contacts, dipakai otomatis oleh semua PRF supplier itu
$FN['siakun_nonpkp_put'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    if (!can_menu($u, 'kontak') && !can_menu($u, 'kas')) need_menu($u, 'kontak');
    $c = one('SELECT * FROM siakun_contacts WHERE id=? FOR UPDATE', [s($a['p_contact_id'] ?? '')]); if (!$c) throw new ApiError('Contact not found'); if ($c['tax_status'] !== 'Non-PKP') throw new ApiError('Set the tax status to Non-PKP first');
    $x = proof_store($c['id'], ['name' => $a['p_name'] ?? '', 'mime' => $a['p_mime'] ?? '', 'data' => $a['p_data'] ?? ''], $u); audit($u, 'contact', 'Non-PKP proof attached', $c['name'] . ' · ' . $x['name']); prf_refresh($u, $c); return true;
  });
};
// Bukti yang salah: ditarik oleh Finance dengan alasan (file tetap tersimpan sebagai jejak)
$FN['siakun_nonpkp_remove'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_finance($u); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    $f = one("SELECT id,doc_id,name FROM siakun_files WHERE id=? AND kind='nonpkp' FOR UPDATE", [s($a['p_id'] ?? '')]); if (!$f) throw new ApiError('File not found');
    $why = preg_replace('/\s+/u', ' ', trim(s($a['p_reason'] ?? ''))); if (ulen($why) < 3) throw new ApiError('Reason is required');
    $c = one('SELECT * FROM siakun_contacts WHERE id=?', [$f['doc_id']]); if (!$c) throw new ApiError('Contact not found');
    q("UPDATE siakun_files SET kind='nonpkp_removed' WHERE id=?", [$f['id']]); audit($u, 'contact', 'Non-PKP proof removed', $c['name'] . ' · ' . $f['name'] . ' · ' . $why); prf_refresh($u, $c); return true;
  });
};
// Scan dokumen (opsional) di PRF yang belum dibayar; satu panggilan per file
$FN['siakun_prf_scan'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_menu($u, 'kas'); need_finance($u); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? '')); $d = dget($r); $k = s($a['p_doc'] ?? ''); if ($r['doc_type'] !== 'PRF' || !isset(PRF_FLD[$k])) throw new ApiError('Invalid document');
    if (!in_array($r['status'], ['Received', 'Returned'], true) && !($r['status'] === 'Paid' && in_array($k, $d['later'] ?? [], true))) throw new ApiError('Scans can only be changed while the PRF is Unpaid'); $l = 'Scan ' . PRF_FLD[$k][0];
    if (s($a['p_remove'] ?? '') !== '') { $x = array_values(array_filter($d['scans'][$k] ?? [], fn($f) => $f['id'] === $a['p_remove']))[0] ?? null; if (!$x) throw new ApiError('File not found'); q("UPDATE siakun_files SET kind='scan_removed' WHERE id=? AND doc_id=?", [$x['id'], $r['id']]); $d['scans'][$k] = array_values(array_filter($d['scans'][$k], fn($f) => $f['id'] !== $x['id'])); prf_mark_log($d, $u, $l, $x['name'], 'removed'); }
    else { $x = proof_store($r['id'], ['name' => $a['p_name'] ?? '', 'mime' => $a['p_mime'] ?? '', 'data' => $a['p_data'] ?? ''], $u, 'scan'); $d['scans'][$k][] = $x; prf_mark_log($d, $u, $l, '', $x['name']); }
    q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]); audit($u, 'doc', 'PRF scan', $r['number'] . ' · ' . $l . ' · ' . $x['name']); return true;
  });
};
// PRF lunas sebelum barang dikirim (CBD): Delivery Order + Goods Receipt diisi setelah barang datang, juga kalau PRF sudah Paid.
// Nominal, status bayar, Due Date tidak disentuh. Jurnal: hanya PRF CBD baru, uang muka dipindah (adv_sync); PRF tertaut Bank Transactions tidak pernah.
$FN['siakun_prf_delivery'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_menu($u, 'kas'); need_finance($u); $p = $a['p_docs'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($a, $p, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? '')); $od = $r['doc_type'] === 'PRF' ? dget($r) : []; if (empty($od['later']) || !in_array($r['status'], ['Received', 'Paid'], true)) throw new ApiError('This PRF has no delivery documents to enter');
    $d = $od; $d['date_log'] = $od['date_log'] ?? []; $n0 = count($d['date_log']); $ov = $od['ov'] ?? [];
    foreach (['drop' => ['Delivery', PRF_DROP], 'goods' => ['Goods for', PRF_GOODS]] as $f => [$l, $opt]) { $v = s($a['p_' . $f] ?? ''); if (isset($opt[$v]) && $v !== s($od[$f] ?? '')) { $d[$f] = $v; $ov[$f] = $v; prf_mark_log($d, $u, $l, $opt[s($od[$f] ?? '')] ?? '', $opt[$v], 'Corrected by Finance'); } }
    $dc = ($d['drop'] ?? '') === 'customer'; $ftz = in_array('ftz', $od['later'], true); $d['later'] = prf_later($ftz, $dc); // drop ship: Goods Receipt AMS tidak wajib
    foreach (['do', 'btb'] as $k) unset($d['why'][$k]); if ($dc) $d['why']['btb'] = DROP_WHY; elseif ($ftz) $d['why']['do'] = 'direct import to Batam'; foreach (['do', 'btb'] as $k) if (isset($d['why'][$k])) $d['docst'][$k] = 'nr';
    $in = []; foreach ($d['later'] as $k) foreach ([1, 2] as $i) if (array_key_exists(PRF_FLD[$k][$i], $p)) $in[PRF_FLD[$k][$i]] = $p[PRF_FLD[$k][$i]];
    prf_docs_in($d, $in, $u, $od, true); $d['ov'] = $ov; if (count($d['date_log']) === $n0) throw new ApiError('Nothing has changed'); prf_await($d); adv_sync($d, $r['number']);
    q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]); audit($u, 'doc', 'PRF delivery documents', $r['number'] . ($d['await'] ? ' · still waiting: ' . implode(', ', $d['await']) : ' · complete')); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// PRF lama yang tertaut Bank Transactions (Unpaid): nomor, tanggal, koreksi jenis. Nominal, status bayar, jurnal, Due Date tidak disentuh.
$FN['siakun_prf_docs'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_menu($u, 'kas'); need_finance($u); ensure_cb_schema(); $p = $a['p_docs'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($a, $p, $u) {
    $r = lk_prf(s($a['p_id'] ?? '')); if ($r['status'] !== 'Received') throw new ApiError('Documents can only be changed while the PRF is Unpaid');
    $od = dget($r); $d = $od; $d['date_log'] = $od['date_log'] ?? []; prf_docs_in($d, $p, $u, $od, true); if ($d['invoice_no'] === '') throw new ApiError('Supplier invoice number is required');
    if ($d['invoice_no'] !== s($od['invoice_no'] ?? '') && ($x = one("SELECT number FROM siakun_docs WHERE doc_type='PRF' AND id<>? AND LOWER(party)=LOWER(?) AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.invoice_no'))=?", [$r['id'], $r['party'], $d['invoice_no']]))) throw new ApiError('Invoice ' . $d['invoice_no'] . ' is already recorded in ' . $x['number']);
    $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); if (!$po) throw new ApiError('Purchase Order not found');
    prf_ov_log($d, $u, $od, prf_plan($po, prf_contact($d), (float)$r['total'], $d['ov'], $r['id'])); prf_reeval($r, $d, $u); audit($u, 'doc', 'PRF supporting documents updated', $r['number']); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};

// ---------- PRF ----------
$FN['siakun_prf_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_finance($u); ensure_cb_schema(); // PRF hanya diisi dan dikoreksi role Finance
  $p = $a['p_prf'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $id = s($p['id'] ?? '');
    $old = $id !== '' ? doc_get_lock($id) : null;
    if ($old && $old['doc_type'] !== 'PRF') throw new ApiError('Not a PRF');
    if ($old && $old['status'] === 'Paid') throw new ApiError('This PRF is already paid and cannot be edited');
    if ($old && !empty(dget($old)['no_journal'])) throw new ApiError('This PRF is linked to Bank Transactions and cannot be edited here');
    $po = doc_get_lock(s($p['po_id'] ?? ($old ? dget($old)['po_id'] ?? '' : '')));
    if ($po['doc_type'] !== 'PO') throw new ApiError('Choose a Purchase Order');
    if (in_array($po['status'], ['Cancelled', 'Revised'], true)) throw new ApiError($po['number'] . ' is ' . $po['status']);
    $od = $old ? dget($old) : []; $rd = datev(s($p['received_date'] ?? ''));
    if ($old) { $r0 = $od['received_date'] ?? null; if ($rd && $rd !== $r0) throw new ApiError('Change the date received with "Edit dates" (Finance only, with a reason)'); $rd = $r0; }
    elseif (!$rd) throw new ApiError('Date received is required'); elseif ($rd > wib_today()) throw new ApiError('Date received cannot be in the future');
    $sup = trim(s($p['supplier'] ?? '')); if ($sup === '') throw new ApiError('Supplier is required');
    $cid = s($p['contact_id'] ?? ''); $c = $cid !== '' ? one('SELECT * FROM siakun_contacts WHERE id=?', [$cid]) : null;
    $inv = trim(s($p['invoice_no'] ?? '')); if ($inv === '') throw new ApiError('Supplier invoice number is required');
    $amt = money((float)numv(s($p['amount'] ?? '0'))); if ($amt <= 0) throw new ApiError('Invoice amount must be more than 0');
    $dup = one("SELECT number FROM siakun_docs WHERE doc_type='PRF' AND id<>? AND status<>'Returned' AND LOWER(party)=LOWER(?) AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.invoice_no'))=?", [$id, $sup, $inv]);
    if ($dup) throw new ApiError('Invoice ' . $inv . ' from this supplier is already recorded in ' . $dup['number']);
    $docs = ['contact_id' => $c ? $c['id'] : ($po['contact_id'] ?? null), 'supplier' => $sup, 'date_log' => $od['date_log'] ?? [], 'scans' => $od['scans'] ?? []];
    if (s($p['vat'] ?? '') !== '') { $docs['vat'] = money((float)numv(s($p['vat']))); if ($docs['vat'] < 0 || $docs['vat'] >= $amt) throw new ApiError('VAT must be 0 or more, and less than the invoice amount'); } elseif (isset($od['vat']) && (float)$old['total'] === $amt) $docs['vat'] = $od['vat'];
    prf_docs_in($docs, $p, $u, $od, (bool)$old); $pl = prf_plan($po, prf_contact($docs), $amt, $docs['ov'], $id !== '' ? $id : null); prf_ov_log($docs, $u, $od, $pl); $complete = prf_eval($docs, $pl);
    if ($old) { prf_mark_log($docs, $u, 'Amount', number_format((float)$old['total'], 2), number_format($amt, 2)); prf_mark_log($docs, $u, 'Supplier', (string)$old['party'], $sup); if (isset($docs['vat'], $od['vat'])) prf_mark_log($docs, $u, 'VAT', number_format((float)$od['vat'], 2), number_format((float)$docs['vat'], 2)); }
    $tp = po_top($po); $due = null; $man = false;
    if ($complete) { // otomatis; penggantian manual hanya Finance (setelah tersimpan: lewat siakun_prf_due dengan alasan)
      $auto = due_auto($rd, $tp['days']); $due = $auto; $in = datev(s($p['due_date'] ?? ''));
      if (!$old && !empty($p['due_manual']) && $in && $in !== $auto) { $due = $in; $man = true; }
      elseif ($old && !empty($od['due_manual']) && !empty($od['due_date'])) { $due = $od['due_date']; $man = true; }
    }
    $doc = ['po_id' => $po['id'], 'po_number' => $po['number'], 'po_year' => (int)$po['year'], 'po_base' => (int)$po['base_no'], 'contact_id' => $c ? $c['id'] : ($po['contact_id'] ?? null),
      'supplier' => $sup, 'received_date' => $rd,
      'complete' => $complete, 'top_days' => $tp['days'], 'top_src' => $tp['src'], 'due_date' => $due, 'due_manual' => $man, 'note' => trim(s($p['note'] ?? '')), 'po_top' => $tp['text'], 'sign' => sgn_of($p, $old ? dget($old) : [], $old ? (string)$old['created_by'] : $u['username'])];
    $doc = $docs + $doc; prf_log($doc, $u, $od['received_date'] ?? null, $od['due_date'] ?? null, $old ? ($complete ? 'Required documents complete' : 'Missing: ' . implode(', ', $docs['missing'])) : 'Entered when the PRF was made');
    foreach (['attn', 'attn_from'] as $k) { $doc[$k] = preg_replace('/\s+/u', ' ', trim(s($p[$k] ?? ($old ? dget($old)[$k] ?? '' : '')))); if (ulen($doc[$k]) > 100) throw new ApiError('Attn. is too long'); }
    $cur = cur_norm($po['currency']); $st = $complete ? 'Received' : 'Returned';
    if (!$old) { $nid = cb_insert($u, 'PRF', $rd, $sup, $doc['contact_id'], $st, $cur, $amt, $doc); }
    else {
      $nid = $old['id'];
      q('UPDATE siakun_docs SET doc_date=?, party=?, contact_id=?, status=?, currency=?, total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$old['doc_date'], $sup, $doc['contact_id'], $st, $cur, $amt, jenc($doc), $u['username'], now6(), $nid]);
      audit($u, 'doc', 'PRF updated', $old['number']);
    }
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$nid]));
  });
};
$FN['siakun_prf_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'PRF') throw new ApiError('Not a PRF');
    if ($r['status'] === 'Paid') throw new ApiError('A paid PRF cannot be deleted');
    $b = one("SELECT number FROM siakun_docs WHERE doc_type='BPV' AND status IN ('Draft','Posted') AND data LIKE ?", ['%"prf_id":"' . $r['id'] . '"%']);
    if ($b) throw new ApiError('This PRF is used in ' . $b['number'] . '. Remove it from that payment first.');
    q('DELETE FROM siakun_files WHERE doc_id=?', [$r['id']]); q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]); cb_undo_counter($r); reg_void($r['id'], $r['number'], $u['username']);
    audit($u, 'doc', 'PRF deleted', $r['number']);
    return true;
  });
};

// ---------- BPV ----------
function bpv_lines(array $lines, ?string $selfId): array {
  $out = [];
  foreach ($lines as $k => $l) {
    $kind = s($l['kind'] ?? '');
    if ($kind === 'PRF') {
      $p = doc_get_lock(s($l['prf_id'] ?? ''));
      if ($p['doc_type'] !== 'PRF') throw new ApiError('Line ' . ($k + 1) . ': not a PRF');
      if (!empty(dget($p)['no_journal'])) throw new ApiError($p['number'] . ' is paid through Bank Transactions. Use "Link bank payment" on the PRF.');
      if ($p['status'] !== 'Received') throw new ApiError($p['number'] . ' is ' . ($p['status'] === 'Returned' ? 'Returned – Incomplete' : $p['status']) . ' and cannot be paid');
      $other = one("SELECT number FROM siakun_docs WHERE doc_type='BPV' AND status IN ('Draft','Posted') AND id<>? AND data LIKE ?", [$selfId ?? '', '%"prf_id":"' . $p['id'] . '"%']);
      if ($other) throw new ApiError($p['number'] . ' is already in ' . $other['number']);
      $pd = dget($p); $cur = cur_norm($p['currency']); $fc = (float)$p['total'];
      $rate = $cur === 'IDR' ? 1.0 : (float)numv(s($l['rate'] ?? '0'));
      if ($rate <= 0) throw new ApiError($p['number'] . ': enter the actual payment rate (1 ' . $cur . ' = IDR …)');
      $out[] = ['kind' => 'PRF', 'prf_id' => $p['id'], 'prf_number' => $p['number'], 'po_id' => $pd['po_id'] ?? '', 'po_number' => $pd['po_number'] ?? '', 'po_year' => $pd['po_year'] ?? null, 'po_base' => $pd['po_base'] ?? null,
        'invoice_no' => $pd['invoice_no'] ?? '', 'supplier' => $p['party'], 'currency' => $cur, 'amount_fc' => $fc, 'rate' => $rate, 'amount' => round($fc * $rate)] + (!empty($pd['adv']) ? ['account' => ACC_ADV, 'vat' => round((float)($pd['vat'] ?? 0) * $rate)] : ['account' => ACC_AP]); // CBD: uang muka ke supplier + PPN Masukan
    } elseif ($kind === 'DP') {
      $po = doc_get_lock(s($l['po_id'] ?? ''));
      if ($po['doc_type'] !== 'PO' || in_array($po['status'], ['Cancelled', 'Revised'], true)) throw new ApiError('Line ' . ($k + 1) . ': choose an active PO');
      $cur = cur_norm($po['currency']); $fc = money((float)numv(s($l['amount_fc'] ?? '0')));
      if ($fc <= 0) throw new ApiError('Line ' . ($k + 1) . ': down payment amount must be more than 0');
      $rate = $cur === 'IDR' ? 1.0 : (float)numv(s($l['rate'] ?? '0'));
      if ($rate <= 0) throw new ApiError($po['number'] . ': enter the actual payment rate');
      $out[] = ['kind' => 'DP', 'po_id' => $po['id'], 'po_number' => $po['number'], 'po_year' => (int)$po['year'], 'po_base' => (int)$po['base_no'], 'supplier' => $po['party'], 'currency' => $cur,
        'amount_fc' => $fc, 'rate' => $rate, 'amount' => round($fc * $rate), 'account' => ACC_ADV, 'desc' => trim(s($l['desc'] ?? ''))];
    } elseif ($kind === 'EXP') {
      $ac = acct(s($l['account'] ?? ''));
      if ($ac['kind'] !== 'Detail' || !(int)$ac['active'] || (int)$ac['is_cash_bank']) throw new ApiError('Line ' . ($k + 1) . ': choose an active detail account (not cash/bank)');
      $amt = round((float)numv(s($l['amount'] ?? '0')));
      if ($amt <= 0) throw new ApiError('Line ' . ($k + 1) . ': amount must be more than 0');
      $out[] = ['kind' => 'EXP', 'account' => $ac['code'], 'desc' => trim(s($l['desc'] ?? '')), 'currency' => 'IDR', 'amount_fc' => $amt, 'rate' => 1, 'amount' => $amt];
    } else throw new ApiError('Line ' . ($k + 1) . ': unknown line type');
  }
  if (!$out) throw new ApiError('Add at least one line (PRF, down payment or other expense)');
  return $out;
}
function bpv_journal(array $d, string $date, string $memo): array {
  $j = [];
  foreach ($d['lines'] as $l) {
    $ac = acct($l['account']);
    $txt = $l['kind'] === 'PRF' ? $l['prf_number'] . ' · ' . $l['po_number'] . ' · Inv ' . $l['invoice_no'] : ($l['kind'] === 'DP' ? 'Down payment ' . $l['po_number'] : ($l['desc'] ?: $ac['name']));
    if ($l['currency'] !== 'IDR') $txt .= ' (' . $l['currency'] . ' ' . number_format($l['amount_fc'], 2, '.', ',') . ' @ ' . number_format($l['rate'], 2, '.', ',') . ')';
    $v = (float)($l['vat'] ?? 0); $j[] = ['date' => $date, 'account' => $ac['code'], 'account_name' => $ac['name'], 'memo' => ($l['kind'] === 'PRF' && $l['account'] === ACC_ADV ? 'Advance: ' : '') . $txt, 'debit' => $l['amount'] - $v, 'credit' => 0];
    if ($v > 0) { $va = acct(BK_VAT_IN); $j[] = ['date' => $date, 'account' => $va['code'], 'account_name' => $va['name'], 'memo' => 'Input VAT · ' . $txt, 'debit' => $v, 'credit' => 0]; }
  }
  $bk = acct($d['pay_from']);
  $j[] = ['date' => $date, 'account' => $bk['code'], 'account_name' => $bk['name'], 'memo' => $memo, 'debit' => 0, 'credit' => array_sum(array_column($d['lines'], 'amount'))];
  return $j;
}
// ---------- Pembayaran bank dobel: New Payment (BPV) vs Bank Transactions (aturan Ratu 26 Des 2026) ----------
// Kemungkinan sama = bank sama, nominal sama, selisih tanggal maks 3 hari, dan (nama penerima mirip ATAU nomor referensi BSI CMS sama).
// Pilihan user: Link to it (data.dup_link: dokumen ini tanpa jurnal) atau Save anyway + alasan (data.dup_ok). Tercatat di data.date_log.
function dup_words(string $x): array { return array_values(array_diff(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($x), -1, PREG_SPLIT_NO_EMPTY), ['pt', 'cv', 'ud', 'tbk', 'persero', 'pte', 'ltd', 'bapak', 'bpk', 'pak', 'ibu', 'bu', 'toko'])); }
function dup_name(string $a, string $b): bool {
  $x = dup_words($a); $y = dup_words($b); if (!$x || !$y) return false; $p = implode('', $x); $q = implode('', $y); if ($p === $q) return true;
  if (min(strlen($p), strlen($q)) >= 5 && (str_contains($p, $q) || str_contains($q, $p))) return true;
  similar_text($p, $q, $pc); if ($pc >= 80) return true; $n = min(count($x), count($y)); return $n >= 2 && count(array_intersect($x, $y)) * 2 > $n;
}
function dup_ref(string $x): string { return preg_replace('/[^a-z0-9]/', '', strtolower($x)); }
// Yang sudah saling tertaut: [id dokumen bank => nomor BPV], [id BPV => nomor dokumen bank]
function dup_links(): array {
  $num = []; $next = []; $byBank = []; $byBpv = [];
  foreach (q("SELECT id,number,status,data FROM siakun_docs WHERE doc_type='BKV'")->fetchAll() as $r) { $d = jdec($r['data']); $num[$r['number']] = $r; if (!empty($d['replaces'])) $next[$d['replaces']] = $r['number']; if ($r['status'] !== 'Void' && !empty($d['dup_link'])) { $byBpv[$d['dup_link']['id']] = $r['number']; $byBank[$r['id']] = $d['dup_link']['number']; } }
  foreach (q("SELECT id,number,data FROM siakun_docs WHERE doc_type='BPV' AND status IN ('Draft','Posted')")->fetchAll() as $r) { $n = s(jdec($r['data'])['bank_doc'] ?? ''); if ($n === '') continue; while (isset($num[$n]) && $num[$n]['status'] === 'Void' && isset($next[$n])) $n = $next[$n]; if (isset($num[$n])) { $byBank[$num[$n]['id']] = $r['number']; $byBpv[$r['id']] = $n; } }
  return [$byBank, $byBpv];
}
// $x = [id, bank, date, amount, party, contact, ref, stmt]; $type = jenis dokumen yang dicari (BKV atau BPV)
function dup_find(string $type, array $x, array $ok = []): array {
  $out = []; $links = null; $from = (new DateTimeImmutable($x['date']))->modify('-3 days')->format('Y-m-d'); $to = (new DateTimeImmutable($x['date']))->modify('+3 days')->format('Y-m-d');
  foreach (q("SELECT id,number,doc_date,party,contact_id,total,data FROM siakun_docs WHERE doc_type=? AND status='Posted' AND id<>? AND doc_date BETWEEN ? AND ? AND ABS(total-?)<1 ORDER BY doc_date,number", [$type, $x['id'], $from, $to, $x['amount']])->fetchAll() as $r) {
    $d = jdec($r['data']); if (($type === 'BKV' ? ($d['dir'] ?? '') . $d['bank'] : 'out' . ($d['pay_from'] ?? '')) !== 'out' . $x['bank']) continue;
    $ref = dup_ref(s($d[$type === 'BKV' ? 'ref' : 'bsi_ref'] ?? '')); $sameRef = strlen($ref) >= 4 && $ref === dup_ref($x['ref']);
    $core = implode('', dup_words($type === 'BKV' ? $x['party'] : (string)$r['party'])); $stmt = implode('', dup_words($type === 'BKV' ? s($d['stmt'] ?? '') : $x['stmt'])); // nama di teks rekening koran
    $sameName = dup_name($x['party'], (string)$r['party']) || ($x['contact'] !== '' && $x['contact'] === (string)$r['contact_id']) || (strlen($core) >= 5 && str_contains($stmt, $core)); if (!$sameRef && !$sameName) continue;
    $links ??= dup_links(); $ln = $links[$type === 'BKV' ? 0 : 1][$r['id']] ?? ''; if ($type === 'BPV' && !empty($d['no_journal']) && $ln !== '' && $x['id'] !== '' && ($links[0][$x['id']] ?? '') === $r['number']) continue; // pasangannya sendiri
    $out[] = ['id' => $r['id'], 'number' => $r['number'], 'date' => $r['doc_date'], 'amount' => (float)$r['total'], 'party' => (string)$r['party'], 'ref' => s($d[$type === 'BKV' ? 'ref' : 'bsi_ref'] ?? ''), 'why' => $sameRef ? 'same bank reference' : 'similar name', 'linked' => $ln,
      'accounts' => array_values(array_map(fn($j) => $j['account'] . ' ' . $j['account_name'], array_filter($d['journal'] ?? [], fn($j) => (float)$j['debit'] > 0))), 'ok' => in_array($r['id'], array_column($ok, 'id'), true) || ($x['id'] !== '' && in_array($x['id'], array_column($d['dup_ok'] ?? [], 'id'), true))];
  }
  return $out;
}
// Mengembalikan kecocokan yang masih perlu dijawab user ([] = boleh lanjut). $ch = [link => id] atau [reason => alasan]
function dup_gate(array &$d, array $u, string $type, array $x, array $ch): array {
  $m = dup_find($type, $x, $d['dup_ok'] ?? []); $old = $d['dup_link'] ?? null; $pick = s($ch['link'] ?? ''); $want = $pick !== '' ? $pick : ($old['id'] ?? ''); $desc = fn($h) => $h['number'] . ' · ' . $h['date'] . ' · IDR ' . number_format($h['amount'], 2, '.', ','); $self = $type === 'BKV' ? 'Bank Transactions' : 'New Payment';
  if ($old) unset($d['dup_link'], $d['no_journal'], $d['bank_doc'], $d['bank_id']);
  foreach ($m as $h) if ($h['id'] === $want && ($h['linked'] === '' || ($old && $old['id'] === $h['id']))) {
    $d['dup_link'] = ['id' => $h['id'], 'number' => $h['number']]; $d['no_journal'] = true; if ($type === 'BKV') { $d['bank_doc'] = $h['number']; $d['bank_id'] = $h['id']; }
    if (!$old || $old['id'] !== $h['id']) { prf_mark_log($d, $u, 'Already in ' . $self, $desc($h), 'Linked, no second journal'); }
    return [];
  }
  if ($pick !== '') throw new ApiError('That payment can no longer be linked. Close this and try again.');
  if ($old) prf_mark_log($d, $u, 'Link', $old['number'], 'Removed: no longer the same bank, amount or date');
  $open = array_values(array_filter($m, fn($h) => !$h['ok'])); if (!$open) return [];
  $why = preg_replace('/\s+/u', ' ', trim(s($ch['reason'] ?? ''))); if ($why === '') return $open; if (ulen($why) < 3) throw new ApiError('Reason is required'); if (ulen($why) > 300) throw new ApiError('Reason is too long');
  foreach ($open as $h) { $d['dup_ok'][] = ['id' => $h['id'], 'number' => $h['number']]; prf_mark_log($d, $u, 'Possible duplicate', $desc($h), 'Saved anyway', $why); }
  return [];
}
function dup_choice(array $a): array { return is_array($a['p_dup'] ?? null) ? $a['p_dup'] : []; }
function dup_audit(array $u, array $r, array $d, int $n0): void { foreach (array_slice($d['date_log'] ?? [], $n0) as $e) audit($u, 'doc', 'Duplicate payment check', $r['number'] . ' · ' . $e['mark'][0] . ' · ' . $e['mark'][1] . ($e['reason'] !== '' ? ' · ' . $e['reason'] : '')); }
function bpv_dup(array $d, string $id): array { return ['id' => $id, 'bank' => $d['pay_from'], 'date' => $d['pay_date'], 'amount' => (float)array_sum(array_column($d['lines'], 'amount')), 'party' => $d['paid_to'], 'contact' => s($d['contact_id'] ?? ''), 'ref' => s($d['bsi_ref'] ?? ''), 'stmt' => '']; }
function bk_dup(array $d, string $id): array { return ['id' => $id, 'bank' => $d['bank'], 'date' => $d['date'], 'amount' => bk_total($d['lines']), 'party' => $d['party'], 'contact' => s($d['contact_id'] ?? ''), 'ref' => s($d['ref'] ?? ''), 'stmt' => s($d['stmt'] ?? '')]; }
$FN['siakun_bpv_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_cb_schema();
  $p = $a['p_bpv'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($a, $p, $u) {
    $id = s($p['id'] ?? '');
    $old = $id !== '' ? doc_get_lock($id) : null;
    if ($old && ($old['doc_type'] !== 'BPV' || $old['status'] !== 'Draft')) throw new ApiError('Only a Draft payment can be edited');
    $pd = datev(s($p['pay_date'] ?? '')); if (!$pd) throw new ApiError('Payment date is required');
    $to = trim(s($p['paid_to'] ?? '')); if ($to === '') throw new ApiError('Paid To is required');
    $bk = acct(s($p['pay_from'] ?? '')); if (!(int)$bk['is_cash_bank'] || $bk['kind'] !== 'Detail') throw new ApiError('Pay From must be a bank account');
    $lines = bpv_lines(is_array($p['lines'] ?? null) ? $p['lines'] : [], $old['id'] ?? null);
    $od = $old ? dget($old) : [];
    $doc = ['pay_date' => $pd, 'paid_to' => $to, 'contact_id' => s($p['contact_id'] ?? '') ?: null, 'pay_from' => $bk['code'], 'pay_from_name' => $bk['name'],
      'bsi_ref' => trim(s($p['bsi_ref'] ?? '')), 'note' => trim(s($p['note'] ?? '')), 'lines' => $lines, 'files' => $od['files'] ?? [],
      'sign' => sgn_of($p, $od, $old ? (string)$old['created_by'] : $u['username'])];
    $doc += array_intersect_key($od, ['dup_link' => 1, 'dup_ok' => 1, 'no_journal' => 1, 'bank_doc' => 1, 'bank_id' => 1, 'date_log' => 1]); $n0 = count($doc['date_log'] ?? []);
    if ($dup = dup_gate($doc, $u, 'BKV', bpv_dup($doc, $old['id'] ?? ''), dup_choice($a))) return ['dup' => $dup]; // belum disimpan, tunggu pilihan user
    $doc['journal'] = !empty($doc['no_journal']) ? [] : bpv_journal($doc, $pd, 'Payment to ' . $to . ($doc['bsi_ref'] !== '' ? ' · BSI CMS ' . $doc['bsi_ref'] : ''));
    $tot = (float)array_sum(array_column($lines, 'amount'));
    if (!$old) $nid = cb_insert($u, 'BPV', $pd, $to, $doc['contact_id'], 'Draft', 'IDR', $tot, $doc);
    else { $nid = $old['id']; q('UPDATE siakun_docs SET doc_date=?, party=?, contact_id=?, total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$pd, $to, $doc['contact_id'], $tot, jenc($doc), $u['username'], now6(), $nid]); audit($u, 'doc', 'BPV updated', $old['number']); }
    $r = one('SELECT * FROM siakun_docs WHERE id=?', [$nid]); dup_audit($u, $r, $doc, $n0); return row_d($r);
  });
};
$FN['siakun_bpv_post'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'BPV' || $r['status'] !== 'Draft') throw new ApiError('Only a Draft payment can be posted');
    $d = dget($r);
    $d['lines'] = bpv_lines($d['lines'] ?? [], $r['id']); // cek ulang PRF masih belum dibayar
    $n0 = count($d['date_log'] ?? []); if ($dup = dup_gate($d, $u, 'BKV', bpv_dup($d, $r['id']), dup_choice($a))) return ['dup' => $dup]; dup_audit($u, $r, $d, $n0);
    $lk = !empty($d['no_journal']) ? doc_get_lock($d['dup_link']['id']) : null; $adv = 0.0; if ($lk) { if ($lk['status'] !== 'Posted') throw new ApiError($lk['number'] . ' is no longer Posted'); foreach (dget($lk)['lines'] as $x) if ($x['account'] === ACC_ADV) $adv += (float)$x['amount']; } // tertaut: jurnal hanya di dokumen bank
    $d['journal'] = $lk ? [] : bpv_journal($d, $d['pay_date'], 'Payment to ' . $d['paid_to'] . (($d['bsi_ref'] ?? '') !== '' ? ' · BSI CMS ' . $d['bsi_ref'] : ''));
    foreach ($d['lines'] as &$l) {
      if ($l['kind'] === 'PRF') {
        $p = doc_get_lock($l['prf_id']); $pd = dget($p); $pd['paid_by'] = ['id' => $r['id'], 'number' => $r['number'], 'date' => $d['pay_date']]; if ($l['account'] === ACC_ADV) { $net = $l['amount'] - (float)($l['vat'] ?? 0); if ($lk) { $net = min($net, $adv); $adv -= $net; } $pd['paid_by']['adv'] = $net; adv_sync($pd, $p['number']); }
        q("UPDATE siakun_docs SET status='Paid', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($pd), $u['username'], now6(), $p['id']]);
      }
      // PO bukan IDR: kurs bayar sebenarnya jadi kurs Actual PO (tidak ikut kurs harian lagi)
      if ($l['currency'] !== 'IDR' && !empty($l['po_id'])) {
        $po = one('SELECT * FROM siakun_docs WHERE id=? FOR UPDATE', [$l['po_id']]);
        if ($po) { $od = dget($po); $l['prev_fx'] = ['rate' => $od['fx_rate'] ?? null, 'status' => $od['fx_status'] ?? null, 'source' => $od['fx_source'] ?? null];
          $od['fx_rate'] = $l['rate']; $od['fx_status'] = 'Actual'; $od['fx_source'] = 'Actual payment rate ' . $r['number'] . ' (' . $d['pay_date'] . ')';
          q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($od), $u['username'], now6(), $po['id']]); }
      }
    }
    unset($l);
    $d['posted_at'] = now6(); $d['posted_by'] = $u['username'];
    q("UPDATE siakun_docs SET status='Posted', total=?, data=?, updated_by=?, updated_at=? WHERE id=?", [(float)array_sum(array_column($d['lines'], 'amount')), jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'BPV posted', $r['number'] . ' IDR ' . number_format((float)array_sum(array_column($d['lines'], 'amount')), 0, '.', ','));
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_bpv_reverse'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'BPV' || $r['status'] !== 'Posted') throw new ApiError('Only a Posted payment can be reversed');
    if ($x = one("SELECT number FROM siakun_docs WHERE doc_type='BKV' AND status IN ('Draft','Posted') AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.dup_link.id'))=?", [$r['id']])) throw new ApiError($x['number'] . ' in Bank Transactions is linked to this payment. Void or delete it first.');
    $reason = trim(s($a['p_reason'] ?? '')); if ($reason === '') throw new ApiError('Reason is required');
    $rd = datev(s($a['p_date'] ?? '')) ?? wib_today();
    $d = dget($r);
    foreach ($d['lines'] as $l) {
      if ($l['kind'] === 'PRF') { $p = one('SELECT * FROM siakun_docs WHERE id=? FOR UPDATE', [$l['prf_id']]);
        if ($p) { $pd = dget($p); unset($pd['paid_by']); adv_sync($pd, $p['number'], $rd); q("UPDATE siakun_docs SET status='Received', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($pd), $u['username'], now6(), $p['id']]); } }
      if (isset($l['prev_fx']) && !empty($l['po_id'])) { $po = one('SELECT * FROM siakun_docs WHERE id=? FOR UPDATE', [$l['po_id']]);
        if ($po) { $od = dget($po); if (strpos((string)($od['fx_source'] ?? ''), $r['number']) !== false) {
          foreach (['rate' => 'fx_rate', 'status' => 'fx_status', 'source' => 'fx_source'] as $k => $f) { if ($l['prev_fx'][$k] === null) unset($od[$f]); else $od[$f] = $l['prev_fx'][$k]; }
          q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($od), $u['username'], now6(), $po['id']]); } } }
    }
    $d['reversal'] = ['date' => $rd, 'by' => $u['username'], 'at' => now6(), 'reason' => $reason,
      'journal' => array_map(fn($j) => ['date' => $rd, 'account' => $j['account'], 'account_name' => $j['account_name'], 'memo' => 'Reversal of ' . $r['number'] . ' — ' . $reason, 'debit' => $j['credit'], 'credit' => $j['debit']], $d['journal'] ?? [])];
    q("UPDATE siakun_docs SET status='Reversed', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'BPV reversed', $r['number'] . ' — ' . $reason);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_bpv_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'BPV' || $r['status'] !== 'Draft') throw new ApiError('Only a Draft payment can be deleted. Posted payments are reversed, not deleted.');
    q('DELETE FROM siakun_files WHERE doc_id=?', [$r['id']]);
    q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]); cb_undo_counter($r); reg_void($r['id'], $r['number'], $u['username']);
    audit($u, 'doc', 'BPV draft deleted', $r['number']);
    return true;
  });
};
// ---------- bukti transfer (upload) ----------
$FN['siakun_file_put'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_cb_schema();
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_doc_id'] ?? ''));
    if (!in_array($r['doc_type'], ['BPV', 'PCV', 'BKV'], true) || in_array($r['status'], ['Reversed', 'Void'], true)) throw new ApiError('Upload is only for an active payment voucher');
    $name = trim(basename(s($a['p_name'] ?? 'file'))) ?: 'file'; $mime = s($a['p_mime'] ?? '');
    if (!preg_match('#^(image/(png|jpeg|webp)|application/pdf)$#', $mime)) throw new ApiError('Only PDF, JPG, PNG or WEBP files');
    $bin = base64_decode(s($a['p_data'] ?? ''), true); if ($bin === false || $bin === '') throw new ApiError('Empty file');
    if (strlen($bin) > 5 * 1024 * 1024) throw new ApiError('File is larger than 5 MB');
    $fid = uuid4();
    q('INSERT INTO siakun_files(id,doc_id,name,mime,size,data,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)', [$fid, $r['id'], $name, $mime, strlen($bin), $bin, $u['username'], now6()]);
    $d = dget($r); $d['files'][] = ['id' => $fid, 'name' => $name, 'mime' => $mime, 'size' => strlen($bin), 'by' => $u['username'], 'at' => now6()];
    q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Proof uploaded', $r['number'] . ' · ' . $name);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_file_get'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_cb_schema();
  $f = one('SELECT f.*, d.doc_type FROM siakun_files f LEFT JOIN siakun_docs d ON d.id=f.doc_id WHERE f.id=?', [s($a['p_id'] ?? '')]);
  if (!$f) throw new ApiError('File not found');
  if ($f['doc_type'] === null) { if (!str_starts_with($f['kind'], 'nonpkp')) throw new ApiError('File not found'); if (!can_menu($u, 'kas')) need_menu($u, 'kontak'); } else need_menu($u, doc_menu($f['doc_type']));
  return ['name' => $f['name'], 'mime' => $f['mime'], 'data' => base64_encode($f['data'])];
};

// =====================================================================
//  PETTY CASH (Kas Kecil 1-11100) — voucher CASH IN/OUT pengganti form tulis tangan.
//  Nomor: Cash Out = CR.MM.NNNN, Cash In = DB.MM.NNNN, urut ulang tiap bulan; tahun disimpan (year) supaya tidak bentrok.
//  Disimpan di siakun_docs doc_type 'PCV'. base_no = arah(0=out,1=in)*1000000 + bulan*10000 + urut  → unik per tahun.
// =====================================================================
const ACC_PETTY = '1-11100';
const ACC_BSI = '1-11200';
const ACC_FLAZZ = '1-11400';
const ACC_DUE_EMP = '2-13600';
// Akun kas yang dikelola modul Petty Cash. Voucher lama tanpa cash_account = Petty Cash.
const PC_CASH = [ACC_PETTY => 'Petty Cash', ACC_FLAZZ => 'Flazz'];
function pc_cash(array $d): string { $c = s($d['cash_account'] ?? ''); return isset(PC_CASH[$c]) ? $c : ACC_PETTY; }
// ---------- Tanda tangan dokumen ----------
// signatories(): sisa menu lama, hanya dibaca oleh migrasi sign_docs_v1/v2
function signatories(): array {
  $x = jdec(setting_get('signatories') ?? 'null'); $x = is_array($x) ? $x : [];
  $f = fn($k, $n, $t) => ['name' => s($x[$k]['name'] ?? $n), 'title' => s($x[$k]['title'] ?? $t)];
  return ['reviewed' => $f('reviewed', 'Dedi', ''), 'approved' => $f('approved', 'Andri', 'Director')];
}
// Tanda tangan per dokumen (PRF, BPV, Bank Transactions, Petty Cash) disimpan di data.sign. Prepared By = user pembuat (menu Users), dikunci; kolom lain mulai kosong
const SGN_KEYS = ['prepared', 'checked', 'approved', 'received'];
function sgn_default(string $username): array { $z = ['name' => '', 'title' => '']; return ['prepared' => sign_user($username), 'checked' => $z, 'approved' => $z, 'received' => $z]; }
function sgn_clean(array $p, array $old): array {
  $o = [];
  foreach (SGN_KEYS as $k) foreach (['name', 'title'] as $f) {
    $v = preg_replace('/\s+/u', ' ', trim(s($p[$k][$f] ?? ($old[$k][$f] ?? '')))); if (ulen($v) > 150) throw new ApiError('Signatures: name or title is too long'); $o[$k][$f] = $v;
  }
  return $o;
}
function sgn_of(array $p, array $od, string $username): array { $old = is_array($od['sign'] ?? null) ? $od['sign'] : sgn_default($username); if (s($old['prepared']['name'] ?? '') === '') $old['prepared'] = sign_user($username); $n = is_array($p['sign'] ?? null) ? $p['sign'] : []; unset($n['prepared']); return sgn_clean($n, $old); }
// Ubah hanya blok tanda tangan; jurnal, jumlah, tanggal, nomor tidak tersentuh
$FN['siakun_doc_sign'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? '')); if (!in_array($r['doc_type'], ['PRF', 'BPV', 'BKV', 'PCV'], true)) throw new ApiError('This document has no signature form');
    if (in_array($r['status'], ['Void', 'Reversed'], true)) throw new ApiError('A ' . $r['status'] . ' document cannot be changed');
    $d = dget($r); $old = $d['sign'] ?? []; $n = is_array($a['p_sign'] ?? null) ? $a['p_sign'] : []; unset($n['prepared']); $d['sign'] = sgn_clean($n, is_array($old) ? $old : []);
    q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Signatures updated', $r['number'] . ' · before ' . jenc($old) . ' · after ' . jenc($d['sign'])); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Sekali jalan: dokumen yang sudah ada dikunci ke nama yang tercetak sekarang (tanpa jabatan, seperti cetakannya)
function sign_docs_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('sign_docs_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='sign_docs_v1' FOR UPDATE")) return;
    $chk = signatories()['reviewed']['name']; $n = 0; $f = fn($x) => ['name' => s($x), 'title' => ''];
    foreach (q("SELECT id,doc_type,data FROM siakun_docs WHERE doc_type IN ('PRF','BPV','BKV') FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); $g = $d['sign'] ?? []; $bk = $r['doc_type'] === 'BKV';
      $d['sign'] = ['prepared' => $f($bk ? ($g['prepared']['name'] ?? '') : ($d['prepared_by'] ?? 'Ratu')), 'checked' => $f($chk), 'approved' => $f($bk ? ($g['approved']['name'] ?? '') : ($d['approved_by'] ?? 'Andri')), 'received' => $f('')];
      q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n++;
    }
    setting_put('sign_docs_v1', now6()); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'Signature names stored in existing PRF, BPV and bank documents', $n . ' documents');
  });
}
function sign_user(string $username): array { $u = one('SELECT name,job_title FROM siakun_app_users WHERE username=?', [$username]); return ['name' => $u['name'] ?? $username, 'title' => $u['job_title'] ?? '']; }
// Sekali jalan: menu Signatories dihapus. Nama yang selama ini tercetak otomatis dipindah ke isian dokumennya masing-masing, jadi cetakan lama tidak berubah.
// "Ratu Azzahra" di Prepared By jadi "Ratu"; ejaan alamat "Vanice" jadi "Venice" (PO yang sudah tidak Draft tidak disentuh).
function sign_docs_v2(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('sign_docs_v2') !== null || db()->inTransaction()) return;
  ensure_reg_schema();
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='sign_docs_v2' FOR UPDATE")) return;
    $n = ['sign' => 0, 'prepared' => 0, 'address' => 0]; $or = fn($x, $y) => s($x ?? '') !== '' ? s($x) : $y; $nm = fn($x) => $x === 'Ratu Azzahra' ? 'Ratu' : $x; $z = ['name' => '', 'title' => ''];
    foreach (q("SELECT id,doc_type,status,data FROM siakun_docs WHERE doc_type IN ('PRF','BPV','BKV','PCV','PR','PO') FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); $b = $d; $t = $r['doc_type']; $g = is_array($d['sign'] ?? null) ? $d['sign'] : null;
      if ($t === 'PCV') $d['sign'] = ['prepared' => $z, 'checked' => $z, 'approved' => $z, 'received' => $z]; // voucher lama tercetak dengan kotak kosong
      elseif ($t === 'PO') $d['sign'] = ['approved' => 'Andri', 'ack' => $or($g['ack'] ?? '', 'Ratu'), 'applied' => s($g['applied'] ?? '')] + ($g ?? []);
      elseif ($t === 'PR') { $l = is_array($d['signers'] ?? null) ? array_values($d['signers']) : []; $g ??= ['user' => $l[0] ?? '', 'received' => $l[1] ?? '', 'checked' => $l[2] ?? '', 'approved' => $l[3] ?? ''];
        $d['sign'] = ['user' => $or($g['user'] ?? '', s($d['user'] ?? '')), 'received' => $or($g['received'] ?? '', 'Ratu'), 'checked' => $or($g['checked'] ?? '', 'Dedi'), 'approved' => $or($g['approved'] ?? '', 'Andri')] + $g; }
      else { $p = s($g['prepared']['name'] ?? ''); if ($nm($p) !== $p) { $d['sign']['prepared']['name'] = $nm($p); $n['prepared']++; } }
      if ($d != $b) { q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n['sign']++; }
    }
    // Petty Cash Report: bulan yang belum dicetak menyimpan Reviewed/Approved yang selama ini tampil; Prepared By diisi saat pertama dicetak
    $sg = signatories();
    foreach (q("SELECT DISTINCT LEFT(doc_date,7) m FROM siakun_docs WHERE doc_type='PCV' AND doc_date IS NOT NULL")->fetchAll() as $r) if (setting_get('pc_sign_' . $r['m']) === null) setting_put('pc_sign_' . $r['m'], jenc($sg));
    foreach (q("SELECT `key`,value FROM siakun_settings WHERE `key` LIKE 'pc\\_sign\\_%'")->fetchAll() as $r) { $x = jdec($r['value']); $p = s($x['prepared']['name'] ?? ''); if ($nm($p) !== $p) { $x['prepared']['name'] = $nm($p); setting_put($r['key'], jenc($x)); $n['prepared']++; } }
    foreach ([['siakun_docs', 'id', 'data', " AND NOT (doc_type='PO' AND status<>'Draft')"], ['siakun_quotations', 'id', 'data', ''], ['siakun_contacts', 'id', 'address', ''], ['siakun_contacts', 'id', 'notes', ''], ['siakun_doc_register', 'id', 'note', ''], ['siakun_settings', 'key', 'value', '']] as [$t, $k, $c, $w])
      foreach (q("SELECT `$k` k, `$c` c FROM $t WHERE LOWER(`$c`) LIKE '%vanice%'$w")->fetchAll() as $r) { $x = str_replace(['Vanice', 'VANICE', 'vanice'], ['Venice', 'VENICE', 'venice'], (string)$r['c']); if ($x !== $r['c']) { q("UPDATE $t SET `$c`=? WHERE `$k`=?", [$x, $r['k']]); $n['address']++; } }
    q("DELETE FROM siakun_settings WHERE `key`='signatories'");
    setting_put('sign_docs_v2', jenc($n + ['at' => now6()])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'Signatories menu removed; printed names stored in each document', jenc($n));
  });
}
// Sekali jalan: "Attn." di kotak Receipt By cetakan PRF kini dari Received By; PRF yang sudah ada menyimpan nama yang selama ini tercetak
function prf_attn_v1(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_attn_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_attn_v1' FOR UPDATE")) return; $n = 0;
    foreach (q("SELECT id,data FROM siakun_docs WHERE doc_type='PRF' FOR UPDATE")->fetchAll() as $r) { $d = dget($r); $d['attn'] = 'Ratu'; q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n++; }
    setting_put('prf_attn_v1', now6()); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'PRF: printed Attn. name stored in existing documents', $n . ' documents');
  });
}
// Sekali jalan: Attn. di kotak Receipt From & Receipt By jadi isian form. PRF yang sudah ada menyimpan nama yang sekarang tercetak (kontak supplier dari Contacts).
function prf_attn_v2(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('prf_attn_v2') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='prf_attn_v2' FOR UPDATE")) return; $n = 0;
    foreach (q("SELECT id,party,contact_id,data FROM siakun_docs WHERE doc_type='PRF' FOR UPDATE")->fetchAll() as $r) {
      $d = dget($r); if (isset($d['attn_from'])) continue; $cid = s($r['contact_id'] ?? '') ?: s($d['contact_id'] ?? '');
      $c = $cid !== '' ? one('SELECT pics FROM siakun_contacts WHERE id=?', [$cid]) : null; $c = $c ?: one('SELECT pics FROM siakun_contacts WHERE LOWER(name)=LOWER(?) LIMIT 1', [(string)$r['party']]);
      $nm = ''; foreach (jdec($c['pics'] ?? '[]') ?: [] as $p) if (s($p['name'] ?? '') !== '' || s($p['phone'] ?? '') !== '') { $nm = s($p['name'] ?? ''); break; }
      $d['attn_from'] = $nm; $d['attn'] = s($d['attn'] ?? '') !== '' ? $d['attn'] : s($d['sign']['received']['name'] ?? '');
      q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n++;
    }
    setting_put('prf_attn_v2', now6()); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'PRF: printed Attn. names stored in existing documents (both boxes)', $n . ' documents');
  });
}
// Sekali jalan: hapus jejak nama penanda tangan lama (sign_before / before). Nama yang sekarang tidak berubah; dokumen baru: nama diisi bebas.
function sign_trace_off(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('sign_trace_off') !== null || db()->inTransaction()) return;
  tx(function () {
    if (one("SELECT value FROM siakun_settings WHERE `key`='sign_trace_off' FOR UPDATE")) return; $n = ['docs' => 0, 'report' => 0];
    foreach (q("SELECT id,data FROM siakun_docs WHERE data LIKE '%\"sign_before\"%' FOR UPDATE")->fetchAll() as $r) { $d = dget($r); if (!array_key_exists('sign_before', $d)) continue; unset($d['sign_before']); q('UPDATE siakun_docs SET data=? WHERE id=?', [jenc($d), $r['id']]); $n['docs']++; }
    foreach (q("SELECT `key`,value FROM siakun_settings WHERE `key` LIKE 'pc\\_sign\\_%'")->fetchAll() as $r) { $x = jdec($r['value']); if (!is_array($x) || !array_key_exists('before', $x)) continue; unset($x['before']); setting_put($r['key'], jenc($x)); $n['report']++; }
    setting_put('sign_trace_off', jenc($n + ['at' => now6()])); audit(['username' => 'system', 'name' => 'System', 'role' => 'System'], 'doc', 'Previous signer names removed', jenc($n));
  });
}
// PR & PO: kolom pembuat dikunci. PO "Applied By" = user pembuat; PR "User" = isian User di PR. Kolom lain diisi manual.
function doc_sgn(string $t, array $doc, ?array $old, string $by): array {
  $g = []; foreach (is_array($doc['sign'] ?? null) ? $doc['sign'] : [] as $k => $v) { $v = is_scalar($v) ? preg_replace('/\s+/u', ' ', trim((string)$v)) : ''; if (ulen($v) > 150) throw new ApiError('Signatures: name or title is too long'); $g[$k] = $v; }
  $od = $old ? dget($old) : []; $os = is_array($od['sign'] ?? null) ? $od['sign'] : [];
  if ($t === 'PO') {
    if (s($os['applied'] ?? '') !== '') { $g['applied'] = $os['applied']; $g['applied_title'] = s($os['applied_title'] ?? ''); }
    else { $m = sign_user($old ? (string)$old['created_by'] : $by); $g['applied'] = $m['name']; $g['applied_title'] = $m['title']; }
  } elseif ($t === 'PR') $g['user'] = $old && s($od['user'] ?? '') === s($doc['user'] ?? '') && s($os['user'] ?? '') !== '' ? $os['user'] : trim(s($doc['user'] ?? ''));
  return $g;
}
// Petty Cash TIDAK masuk Document Register (24 Des 2026). Sekali jalan: entri & jenis CR/DB dikeluarkan dari register.
// Voucher, jurnal dan saldo tidak disentuh. Nomor voucher dikunci di siakun_docs: UNIQUE(doc_type, year, base_no, rev),
// base_no = arah (Cash In 1.000.000) + bulan*10.000 + urut → unik per jenis + tahun + bulan + nomor.
function pc_ensure(): void {
  static $done = false; if ($done) return; $done = true;
  pc_fix_v2();
  pc_fix_v3();
  pc_fix_v4();
  pc_fix_v5();
  pc_post_tr1();
  pc_fix_v6();
  pc_fix_v7();
  if (setting_get('pc_unreg_v1') !== null || !one("SHOW TABLES LIKE 'siakun_doc_register'")) return;
  $n = (int)val("SELECT COUNT(*) FROM siakun_doc_register WHERE kind IN ('CR','DB')");
  q("DELETE FROM siakun_doc_register WHERE kind IN ('CR','DB')"); q("DELETE FROM siakun_reg_kinds WHERE code IN ('CR','DB')");
  setting_put('pc_unreg_v1', jenc(['removed' => $n, 'at' => now6()]));
}
// Perbaikan data sekali jalan (24 Des 2026, permintaan Ratu):
// (1) Des 2025 dinomori ulang mulai 0001 per arah (urut tanggal, lalu nomor lama); nomor lama disimpan di data.legacy_ref.
//     Isi, jumlah, tanggal, jurnal tidak berubah. (2) Voucher Des 2026 hasil import dihapus (akan diinput ulang manual);
//     penghitung nomor Des 2026 di-reset supaya voucher pertama jadi CR.12.0001 / DB.12.0001.
function pc_fix_v2(): void {
  static $done = false; if ($done) return; $done = true;
  if (setting_get('pc_fix_v2') !== null || db()->inTransaction()) return;
  tx(function () {
    $log = ['renumber' => [], 'deleted' => []];
    foreach (['out', 'in'] as $dir) {
      $rows = q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND year=2025 AND ym='202512' ORDER BY doc_date")->fetchAll();
      $rows = array_values(array_filter($rows, fn($r) => (jdec($r['data'])['dir'] ?? '') === $dir));
      $old = fn($r) => preg_match('/(\d{1,4})$/', (string)(jdec($r['data'])['legacy_ref'] ?? $r['number']), $m) ? (int)$m[1] : 0;
      usort($rows, fn($x, $y) => strcmp($x['doc_date'], $y['doc_date']) ?: ($old($x) <=> $old($y)) ?: ((int)$x['base_no'] <=> (int)$y['base_no']));
      foreach ($rows as $r) q('UPDATE siakun_docs SET base_no=base_no+9000000 WHERE id=?', [$r['id']]);
      $n = 0;
      foreach ($rows as $r) {
        $n++; $d = jdec($r['data']); $new = pc_number($dir, 12, $n);
        if (!isset($d['legacy_ref'])) $d['legacy_ref'] = $r['number'];
        q('UPDATE siakun_docs SET number=?, base_no=?, data=? WHERE id=?', [$new, pc_base($dir, 12, $n), jenc($d), $r['id']]);
        $log['renumber'][] = $d['legacy_ref'] . ' -> ' . $new . ' (' . $r['doc_date'] . ')';
      }
      q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,2025,?) ON DUPLICATE KEY UPDATE last_no=VALUES(last_no)', ['PC' . pc_code($dir) . '12', $n]);
    }
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND ym='202612' AND data LIKE '%\"imported\":true%'")->fetchAll() as $r) {
      q('DELETE FROM siakun_files WHERE doc_id=?', [$r['id']]); q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]); $log['deleted'][] = $r['number'];
    }
    foreach (['out', 'in'] as $dir) {
      $lo = pc_base($dir, 12, 0); $mx = (int)(val("SELECT MAX(base_no) FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND base_no BETWEEN ? AND ?", [$lo, $lo + 9999]) ?? $lo) - $lo;
      q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,2026,?) ON DUPLICATE KEY UPDATE last_no=VALUES(last_no)', ['PC' . pc_code($dir) . '12', max(0, $mx)]);
    }
    setting_put('pc_fix_v2', jenc($log + ['at' => now6()]));
  });
}
// Talangan karyawan ke AMS (24 Des 2026, permintaan Ratu). Sekali jalan: baris 2-13100 pada voucher 18 Agu 2026 (masuk) dan
// 31 Okt 2026 (kembali) dipindah ke 2-13600 Due to Employees. Hanya akun yang berubah; tanggal, nomor, jumlah, saldo kas tetap.
function pc_fix_v5(): void {
  if (setting_get('pc_fix_v5') !== null || db()->inTransaction()) return;
  coa_migrate_cash(); $ac = one('SELECT * FROM siakun_accounts WHERE code=?', [ACC_DUE_EMP]);
  if (!$ac || $ac['name'] !== 'Due to Employees') return;
  tx(function () use ($ac) {
    $res = [];
    foreach (['2026-08-18' => 'in', '2026-10-31' => 'out'] as $date => $dir) {
      $hit = array_values(array_filter(q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND status='Posted' AND doc_date=?", [$date])->fetchAll(),
        fn($r) => (jdec($r['data'])['dir'] ?? '') === $dir && in_array('2-13100', array_column(jdec($r['data'])['lines'] ?? [], 'account'), true)));
      if (count($hit) !== 1) { $res[] = $date . ': voucher not found uniquely (' . count($hit) . '), not changed'; continue; }
      $r = $hit[0]; $d = jdec($r['data']);
      foreach ($d['lines'] as &$l) if ($l['account'] === '2-13100') { $l['moved_from'] = '2-13100'; $l['account'] = $ac['code']; $l['account_name'] = $ac['name']; } unset($l);
      $d['journal'] = pc_journal($d);
      q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), 'system', now6(), $r['id']]);
      $res[] = $date . ' ' . $r['number'] . ': 2-13100 -> ' . ACC_DUE_EMP;
    }
    setting_put('pc_fix_v5', jenc(['result' => $res, 'at' => now6()]));
    q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['pc_' . rand_hex(12), now6(), 'system', 'System', 'System', 'Petty cash account corrected', implode('; ', $res), now6()]);
  });
}
// Sekali jalan (24 Des 2026, permintaan Ratu): Post transfer pembukaan TR.12.0001 yang sudah disimpan sebagai Draft lewat form.
function pc_post_tr1(): void {
  if (setting_get('pc_post_tr1') !== null || db()->inTransaction()) return;
  tx(function () {
    $r = one("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND base_no=? FOR UPDATE", [pc_base('tr', 12, 1)]);
    if (!$r) return;
    if ($r['status'] === 'Draft' && $r['number'] === 'TR.12.0001' && $r['doc_date'] === '2026-12-01') {
      $d = dget($r); $d['journal'] = pc_journal($d); $d['posted_at'] = now6(); $d['posted_by'] = $r['created_by'];
      q("UPDATE siakun_docs SET status='Posted', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), 'system', now6(), $r['id']]);
      q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['doc_' . rand_hex(12), now6(), 'system', 'System', 'System', 'Petty cash voucher posted', $r['number'] . ' (one-time, requested by Ratu)', now6()]);
    }
    setting_put('pc_post_tr1', jenc(['status_before' => $r['status'], 'at' => now6()]));
  });
}
// Sekali jalan (24 Des 2026, permintaan Ratu): kartu Flazz dipisah sejak 31 Okt 2026 sesuai CR PT. AMS.
// Voucher/baris Flazz pindah ke Cash Account 1-11400; baris yang tergabung dengan kas tunai dipisah jadi voucher sendiri (nomor berikutnya di bulan itu).
// Transfer pembukaan TR.12.0001 dihapus supaya tidak dobel (salinan lengkapnya disimpan di setting) dan nomornya boleh dipakai lagi.
// Semua atau tidak sama sekali: total kas per bulan dicek sama sebelum dan sesudah.
const PC_FLAZZ_V6 = [['2026-10-31', 'in', 'DB.100005', '2-21100'], ['2026-11-04', 'out', 'CR.10003', '6-12400'], ['2026-11-29', 'out', 'CR.10016', '6-12400']];
function pc_month_totals(): array {
  $t = [];
  foreach (q("SELECT ym,total,data FROM siakun_docs WHERE doc_type='PCV' AND status='Posted'")->fetchAll() as $r) { $dir = jdec($r['data'])['dir']; $t[$r['ym']] = round(($t[$r['ym']] ?? 0) + ($dir === 'in' ? 1 : ($dir === 'out' ? -1 : 0)) * (float)$r['total'], 2); }
  ksort($t); return array_filter($t, fn($v) => $v != 0);
}
function pc_fix_v6(): void {
  if (setting_get('pc_fix_v6') !== null || db()->inTransaction()) return;
  try {
    tx(function () {
      $before = pc_month_totals(); $res = [];
      foreach (PC_FLAZZ_V6 as [$date, $dir, $ref, $acc]) {
        $hit = array_values(array_filter(q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND status='Posted' AND doc_date=? FOR UPDATE", [$date])->fetchAll(), function ($r) use ($dir, $ref, $acc) {
          $d = jdec($r['data']); return $d['dir'] === $dir && ($d['legacy_ref'] ?? '') === $ref && count(array_filter($d['lines'], fn($l) => $l['account'] === $acc)) === 1; }));
        if (count($hit) !== 1) throw new Exception("$date $ref: voucher not found uniquely (" . count($hit) . ')');
        $r = $hit[0]; $d = jdec($r['data']);
        $mv = array_values(array_filter($d['lines'], fn($l) => $l['account'] === $acc)); $rest = array_values(array_filter($d['lines'], fn($l) => $l['account'] !== $acc));
        if (!$rest) {
          $d['cash_account'] = ACC_FLAZZ; $d['journal'] = pc_journal($d);
          q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), 'system', now6(), $r['id']]);
          $res[] = $r['number'] . ': cash account Flazz'; continue;
        }
        $y = (int)$r['year']; $m = (int)substr($date, 5, 2); $n = pc_next($dir, $y, $m, true); $num = pc_number($dir, $m, $n);
        q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, 'PC' . pc_code($dir) . sprintf('%02d', $m), $y]);
        $nd = $d; $nd['lines'] = $mv; $nd['cash_account'] = ACC_FLAZZ; $nd['bsi_withdrawal'] = false; $nd['bsi_ref'] = ''; $nd['files'] = []; unset($nd['split_from']); $nd['split_voucher'] = $r['number']; $nd['journal'] = pc_journal($nd);
        $d['lines'] = $rest; $d['split_voucher'] = $num; $d['journal'] = pc_journal($d);
        q('UPDATE siakun_docs SET total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [(float)array_sum(array_column($rest, 'amount')), jenc($d), 'system', now6(), $r['id']]);
        q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,\'PCV\',?,?,0,?,?,?,?,?,\'Posted\',\'IDR\',?,NULL,?,NULL,?,?,?,?)',
          [uuid4(), $y, pc_base($dir, $m, $n), $r['ym'], $num, $date, $r['party'], $r['contact_id'], (float)array_sum(array_column($mv, 'amount')), jenc($nd), $r['created_by'], now6(), 'system', now6()]);
        $res[] = $r['number'] . ' split: Flazz line now ' . $num;
      }
      $tr = one("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND base_no=? FOR UPDATE", [pc_base('tr', 12, 1)]);
      if ($tr && $tr['doc_date'] === '2026-12-01' && (jdec($tr['data'])['to_account'] ?? '') === ACC_FLAZZ) {
        setting_put('pc_deleted_' . $tr['number'], jenc($tr));
        q('DELETE FROM siakun_files WHERE doc_id=?', [$tr['id']]); q('DELETE FROM siakun_docs WHERE id=?', [$tr['id']]);
        $lo = pc_base('tr', 12, 0); $mx = (int)(val("SELECT MAX(base_no) FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND base_no BETWEEN ? AND ?", [$lo, $lo + 9999]) ?? $lo) - $lo;
        q("UPDATE siakun_doc_counters SET last_no=? WHERE doc_type='PCTR12' AND year=2026", [$mx]);
        $res[] = $tr['number'] . ' deleted';
      } else $res[] = 'TR.12.0001 not found';
      if (pc_month_totals() != $before) throw new Exception('monthly totals would change');
      setting_put('pc_fix_v6', jenc(['result' => $res, 'at' => now6()]));
      q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['pc_' . rand_hex(12), now6(), 'system', 'System', 'System', 'Flazz separated from 31 Oct 2026', implode('; ', $res), now6()]);
    });
  } catch (Throwable $e) { error_log('siakun pc_fix_v6: ' . $e->getMessage()); setting_put('pc_fix_v6', jenc(['error' => $e->getMessage(), 'at' => now6()])); }
}
// Sekali jalan (24 Des 2026, permintaan Ratu). Semua atau tidak sama sekali; total kas per bulan dicek tetap sama.
// (1) batas aset Rp1.000.000/unit: nama Standard Transactions + 4 baris lama pindah ke 6-12500; (2) tiga pengeluaran Nov 2026 dibayar Flazz;
// (3) Standard Transaction "Project Materials" + baris U-Bolt di CR.12.0007 pindah ke 5-12100.
function pc_fix_v7(): void {
  if (setting_get('pc_fix_v7') !== null || db()->inTransaction()) return;
  pc_std_schema();
  try {
    tx(function () {
      $before = pc_month_totals(); $res = [];
      $save = function (array $r, array $d): void { $d['journal'] = pc_journal($d); q('UPDATE siakun_docs SET total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [(float)array_sum(array_column($d['lines'], 'amount')), jenc($d), 'system', now6(), $r['id']]); };
      foreach ([['Small Office Equipment (below Rp300,000/unit)', 'Small Office Equipment (below Rp1,000,000/unit)'], ['Office Equipment (Asset)', 'Office Equipment (Asset, Rp1,000,000/unit and above)'], ['Furniture & Fixtures (Asset)', 'Furniture & Fixtures (Asset, Rp1,000,000/unit and above)']] as [$old, $new])
        $res[] = $new . ': ' . (q('UPDATE siakun_pc_std SET name=?, updated_by=?, updated_at=? WHERE name=?', [$new, 'system', now6(), $old])->rowCount() ? 'renamed' : 'not found');
      $so = acct('6-12500');
      foreach ([['CR.20010', '1-21400'], ['CR.20015', '1-21100'], ['CR.40002', '1-21400'], ['CR.70012', '1-21400']] as [$ref, $acc]) {
        $hit = []; foreach (q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND status='Posted' FOR UPDATE")->fetchAll() as $r) { $d = jdec($r['data']); if (($d['legacy_ref'] ?? '') !== $ref) continue; foreach ($d['lines'] as $i => $l) if ($l['account'] === $acc && $l['amount'] < 1000000) $hit[] = [$r, $d, $i]; }
        if (count($hit) !== 1) throw new Exception($ref . ': asset line not found uniquely (' . count($hit) . ')');
        [$r, $d, $i] = $hit[0]; $l = $d['lines'][$i];
        $l['moved_from'] = $acc; $l['account'] = $so['code']; $l['account_name'] = $so['name']; $l['note'] = trim(($l['note'] ?? '') . ' · Moved from ' . $acc . ': asset threshold is now IDR 1,000,000 (24 Dec 2026)', ' ·');
        $d['lines'][$i] = $l; $save($r, $d); $res[] = $r['number'] . ': ' . $acc . ' -> 6-12500';
      }
      foreach ([['2026-11-03', 'CR.10002', 'Duplikat Kunci'], ['2026-11-05', 'CR.10004', 'Isi pulsa'], ['2026-11-09', 'CR.10006', 'Air Mineral']] as [$date, $ref, $desc]) {
        $is = fn($l) => stripos($l['desc'], $desc) === 0;
        $hit = array_values(array_filter(q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND status='Posted' AND doc_date=? FOR UPDATE", [$date])->fetchAll(), function ($r) use ($ref, $is) { $d = jdec($r['data']); return $d['dir'] === 'out' && ($d['legacy_ref'] ?? '') === $ref && pc_cash($d) === ACC_PETTY && count(array_filter($d['lines'], $is)) === 1; }));
        if (count($hit) !== 1) throw new Exception("$date $ref: voucher not found uniquely (" . count($hit) . ')');
        $r = $hit[0]; $d = jdec($r['data']); $mv = array_values(array_filter($d['lines'], $is)); $rest = array_values(array_filter($d['lines'], fn($l) => !$is($l)));
        if (!$rest) { $d['cash_account'] = ACC_FLAZZ; $save($r, $d); $res[] = $r['number'] . ': cash account Flazz'; continue; }
        $n = pc_next('out', 2026, 11, true); $num = pc_number('out', 11, $n); q("UPDATE siakun_doc_counters SET last_no=? WHERE doc_type='PCCR11' AND year=2026", [$n]);
        $nd = $d; $nd['lines'] = $mv; $nd['cash_account'] = ACC_FLAZZ; $nd['files'] = []; unset($nd['split_from']); $nd['split_voucher'] = $r['number']; $nd['journal'] = pc_journal($nd);
        $d['lines'] = $rest; $d['split_voucher'] = $num; $save($r, $d);
        q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,\'PCV\',2026,?,0,?,?,?,?,?,\'Posted\',\'IDR\',?,NULL,?,NULL,?,?,?,?)',
          [uuid4(), pc_base('out', 11, $n), $r['ym'], $num, $date, $r['party'], $r['contact_id'], (float)array_sum(array_column($mv, 'amount')), jenc($nd), $r['created_by'], now6(), 'system', now6()]);
        $res[] = $r['number'] . ' split: Flazz line now ' . $num;
      }
      $pm = acct('5-12100'); $std = one("SELECT * FROM siakun_pc_std WHERE name='Project Materials'");
      if (!$std) { q('INSERT INTO siakun_pc_std VALUES(?,?,?,?,1,?,?,?,?)', [uuid4(), 'Project Materials', $pm['code'], 'out', 'system', now6(), 'system', now6()]); $std = one("SELECT * FROM siakun_pc_std WHERE name='Project Materials'"); $res[] = 'Project Materials added'; }
      $r = one("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND year=2026 AND number='CR.12.0007' AND status IN ('Draft','Posted') FOR UPDATE"); $d = $r ? jdec($r['data']) : ['lines' => []];
      $ix = array_keys(array_filter($d['lines'], fn($l) => $l['account'] === '5-12500' && preg_match('/u[\s-]*bolt/i', ($l['note'] ?? '') . ' ' . $l['desc'])));
      if (count($ix) === 1) { $l = $d['lines'][$ix[0]]; $l['std_id'] = $std['id']; $l['desc'] = $std['name']; $l['account'] = $pm['code']; $l['account_name'] = $pm['name']; $d['lines'][$ix[0]] = $l; $save($r, $d); $res[] = 'CR.12.0007 U-Bolt: 5-12500 -> 5-12100'; }
      else $res[] = 'CR.12.0007 U-Bolt line not found (' . count($ix) . ')';
      if (pc_month_totals() != $before) throw new Exception('monthly totals would change');
      setting_put('coa_asset_policy', COA_ASSET_POLICY);
      setting_put('pc_fix_v7', jenc(['result' => $res, 'at' => now6()]));
      q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['pc_' . rand_hex(12), now6(), 'system', 'System', 'System', 'Asset threshold, Flazz Nov 2026, Project Materials', implode('; ', $res), now6()]);
    });
  } catch (Throwable $e) { error_log('siakun pc_fix_v7: ' . $e->getMessage()); setting_put('pc_fix_v7', jenc(['error' => $e->getMessage(), 'at' => now6()])); }
}
// arah: out = Cash Out (CR), in = Cash In (DB), tr = Cash Transfer antar akun kas (TR)
function pc_code(string $dir): string { return ['in' => 'DB', 'tr' => 'TR'][$dir] ?? 'CR'; }
function pc_number(string $dir, int $m, int $n): string { return pc_code($dir) . '.' . sprintf('%02d', $m) . '.' . sprintf('%04d', $n); }
function pc_base(string $dir, int $m, int $n): int { return (['in' => 1000000, 'tr' => 5000000][$dir] ?? 0) + $m * 10000 + $n; }
// nomor berikutnya untuk arah+tahun+bulan (aman: kunci baris counter + UNIQUE di register)
function pc_next(string $dir, int $y, int $m, bool $lock = false): int {
  $cn = 'PC' . pc_code($dir) . sprintf('%02d', $m);
  if ($lock) { q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,0)', [$cn, $y]); }
  $last = (int)(val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=?' . ($lock ? ' FOR UPDATE' : ''), [$cn, $y]) ?? 0);
  $lo = pc_base($dir, $m, 0); $rmax = (int)(val("SELECT MAX(base_no) FROM siakun_docs WHERE doc_type='PCV' AND year=? AND base_no BETWEEN ? AND ?", [$y, $lo, $lo + 9999]) ?? $lo) - $lo;
  return max($last, $rmax, 0) + 1;
}
function pc_tr_lines(string $from, string $to, $amount, string $note, bool $activeOnly = true): array {
  if (!isset(PC_CASH[$from]) || !isset(PC_CASH[$to])) throw new ApiError('Choose the From and To cash accounts');
  if ($from === $to) throw new ApiError('From and To must be different cash accounts');
  foreach ([$from, $to] as $c) { $x = acct($c); if ($activeOnly && !(int)$x['active']) throw new ApiError($c . ' ' . $x['name'] . ' is inactive'); }
  $amt = round((float)numv(s($amount))); if ($amt <= 0) throw new ApiError('Amount must be more than 0');
  $std = one("SELECT * FROM siakun_pc_std WHERE dir='tr' AND account=?", [$to]);
  $l = ['desc' => PC_TR_NAME[$to], 'account' => $to, 'account_name' => acct($to)['name'], 'amount' => $amt]; if ($std) { $l['std_id'] = $std['id']; $l['desc'] = $std['name']; } if ($note !== '') $l['note'] = $note;
  return [$l];
}
// Baris voucher baru wajib memakai Standard Transaction (nama baku); Description = nama baku, Notes = keterangan bebas.
// $requireStd=false hanya untuk data lama (hasil import) yang tidak punya std_id.
function pc_lines(array $lines, string $dir, bool $requireStd = true, bool $activeOnly = true): array {
  $out = [];
  foreach ($lines as $i => $l) {
    $sid = s($l['std_id'] ?? ''); $code = s($l['account'] ?? ''); $amt = round((float)numv(s($l['amount'] ?? '0'))); $note = trim(s($l['note'] ?? ''));
    $desc = trim(s($l['desc'] ?? ''));
    if ($sid === '' && $desc === '' && $code === '' && $amt == 0 && $note === '') continue;
    $std = null;
    if ($sid !== '') {
      $std = one('SELECT * FROM siakun_pc_std WHERE id=?', [$sid]);
      if (!$std) throw new ApiError('Line ' . ($i + 1) . ': standard transaction not found');
      if ($activeOnly && !(int)$std['active']) throw new ApiError('Line ' . ($i + 1) . ': "' . $std['name'] . '" is inactive');
      if ($std['dir'] !== 'both' && $std['dir'] !== $dir) throw new ApiError('Line ' . ($i + 1) . ': "' . $std['name'] . '" is for ' . ($std['dir'] === 'in' ? 'Cash In' : 'Cash Out') . ' only');
      $desc = $std['name'];
    } elseif ($requireStd) throw new ApiError('Line ' . ($i + 1) . ': choose a Transaction from the Standard Transactions list');
    if ($desc === '') throw new ApiError('Line ' . ($i + 1) . ': description is required');
    $ac = one('SELECT * FROM siakun_accounts WHERE code=?', [$code]);
    if (!$ac || $ac['kind'] !== 'Detail' || !(int)$ac['active']) throw new ApiError('Line ' . ($i + 1) . ': choose an active detail account');
    if (isset(PC_CASH[$ac['code']])) throw new ApiError('Line ' . ($i + 1) . ': ' . $ac['name'] . ' is a cash account. Use Cash Transfer to move money between cash accounts.');
    if ($amt <= 0) throw new ApiError('Line ' . ($i + 1) . ': amount must be more than 0');
    $o = ['desc' => $desc, 'account' => $ac['code'], 'account_name' => $ac['name'], 'amount' => $amt];
    if ($std) $o['std_id'] = $std['id']; if ($note !== '') $o['note'] = $note;
    $out[] = $o;
  }
  if (!$out) throw new ApiError('Add at least one line');
  return $out;
}
// Master Standard Transactions (tabel dibuat di luar transaksi: DDL = commit otomatis)
function pc_std_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (one("SHOW TABLES LIKE 'siakun_pc_std'")) { pc_std_seed(); pc_std_v2(); return; }
  q("CREATE TABLE IF NOT EXISTS siakun_pc_std(id CHAR(36) PRIMARY KEY, name VARCHAR(150) COLLATE utf8mb4_general_ci NOT NULL, account VARCHAR(20) NOT NULL, dir VARCHAR(4) NOT NULL DEFAULT 'out', active TINYINT(1) NOT NULL DEFAULT 1,
    created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL, updated_by VARCHAR(100) NULL, updated_at DATETIME(6) NOT NULL, UNIQUE KEY pcs_name(name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
  pc_std_seed(); pc_std_v2();
}
// 24 Des 2026 (sekali jalan): talangan karyawan → Due to Employees, kasbon → Employee Advances, dan dua transaksi Cash Transfer (dir 'tr')
function pc_std_v2(): void {
  if (setting_get('pc_std_v2') !== null || db()->inTransaction()) return;
  coa_migrate_cash();
  tx(function () {
    $res = [];
    foreach ([['Employee Cash Advance Received', 'Employee Advance to AMS – Received', ACC_DUE_EMP, 'in'], ['Employee Cash Advance Repayment', 'Employee Advance to AMS – Repaid', ACC_DUE_EMP, 'out'],
              ['', 'Employee Cash Advance (Kasbon) – Given', '1-12400', 'out'], ['', 'Employee Cash Advance (Kasbon) – Settled', '1-12400', 'in'],
              ['', PC_TR_NAME[ACC_FLAZZ], ACC_FLAZZ, 'tr'], ['', PC_TR_NAME[ACC_PETTY], ACC_PETTY, 'tr']] as [$old, $name, $acc, $dir]) {
      if (!one("SELECT code FROM siakun_accounts WHERE code=? AND kind='Detail'", [$acc])) { $res[] = $name . ': account ' . $acc . ' missing'; continue; }
      if (one('SELECT id FROM siakun_pc_std WHERE name=?', [$name])) { $res[] = $name . ': already there'; continue; }
      $o = $old !== '' ? one('SELECT id FROM siakun_pc_std WHERE name=?', [$old]) : null;
      if ($o) q('UPDATE siakun_pc_std SET name=?, account=?, dir=?, updated_by=?, updated_at=? WHERE id=?', [$name, $acc, $dir, 'system', now6(), $o['id']]);
      else q('INSERT INTO siakun_pc_std VALUES(?,?,?,?,1,?,?,?,?)', [uuid4(), $name, $acc, $dir, 'system', now6(), 'system', now6()]);
      $res[] = $name . ' → ' . $acc . ($o ? ' (renamed)' : ' (new)');
    }
    setting_put('pc_std_v2', jenc(['result' => $res, 'at' => now6()]));
  });
}
const PC_TR_NAME = [ACC_FLAZZ => 'Cash Transfer – Petty Cash to Flazz', ACC_PETTY => 'Cash Transfer – Flazz to Petty Cash']; // kunci = akun tujuan
const PC_STD_SEED = [
  ['in', 'Cash Withdrawal – Bank BSI', '1-11200'],
  ['in', 'Cash Withdrawal – Bank Mandiri', '1-11300'],
  ['in', 'Loan from Director', '2-21100'],
  ['in', 'Employee Cash Advance Received', '2-13100'],
  ['out', 'Loan Repayment to Director', '2-21100'],
  ['out', 'Employee Cash Advance Repayment', '2-13100'],
  ['out', 'Cash Deposit to Bank BSI', '1-11200'],
  ['out', 'Cash Deposit to Bank Mandiri', '1-11300'],
  ['out', 'Salaries & Wages', '6-11000'],
  ['out', 'Electricity', '6-12100'],
  ['out', 'Internet', '6-12100'],
  ['out', 'Mobile Credit & Data', '6-12100'],
  ['out', 'Office Supplies', '6-12200'],
  ['out', 'Stamp Duty (Meterai)', '6-12200'],
  ['out', 'Printing & Photocopy', '6-12200'],
  ['out', 'Pantry Supplies (Water, Coffee, Tea, Snacks)', '6-12300'],
  ['out', 'Staff Meals', '6-12300'],
  ['out', 'Meeting & Guest Refreshments', '6-13200'],
  ['out', 'Cleaning & Household Supplies', '6-12400'],
  ['out', 'Small Office Equipment (below Rp1,000,000/unit)', '6-12500'],
  ['out', 'Building Service Charge (IPL)', '6-12600'],
  ['out', 'Security Fee', '6-12600'],
  ['out', 'Community Dues & Donations', '6-19100'],
  ['out', 'Repairs & Maintenance', '6-16000'],
  ['out', 'Fuel', '6-14000'],
  ['out', 'Parking', '6-14000'],
  ['out', 'Toll', '6-14000'],
  ['out', 'Transportation (Public / Online)', '6-14000'],
  ['out', 'Courier & Postage', '6-14000'],
  ['out', 'Project Freight', '5-12400'],
  ['out', 'Project Site Expenses', '5-12500'],
  ['out', 'Bank Charges', '8-11000'],
  ['out', 'Software Subscriptions', '6-18100'],
  ['out', 'Marketing & Promotion', '6-13000'],
  ['out', 'Professional Fees (Notary, Consultant)', '6-15000'],
  ['out', 'Licenses & Permits', '6-15100'],
  ['out', 'Miscellaneous Expenses', '6-19900'],
  ['out', 'Office Equipment (Asset, Rp1,000,000/unit and above)', '1-21100'],
  ['out', 'Furniture & Fixtures (Asset, Rp1,000,000/unit and above)', '1-21400'],
  ['out', 'Office Renovation', '1-21500']];
// Perbaikan rincian baris voucher hasil import (24 Des 2026, permintaan Ratu). Sekali jalan.
// Cari voucher per tanggal + Ref lama; baris lama (jumlah = total rincian) diganti baris rincian. Total voucher tidak berubah.
const PC_SPLIT_V3 = [
  ['2026-03-01', 'CR.30001', 69000, [['Kalender', '6-12200', 50000], ['Ongkir kalender', '6-12200', 19000]]],
  ['2026-04-03', 'CR.40002', 47000, [['Tempat Tissue Direktur', '6-12400', 32000], ['Botol Pump Sabun', '6-12400', 15000]]],
  ['2026-04-20', 'CR.40011', 52800, [['Permen', '6-12300', 21100], ['Kopi', '6-12300', 31700]]],
  ['2026-04-27', 'CR.40013', 80200, [['Kipas', '6-12500', 40000], ['Lampu', '6-12500', 40200]]],
  ['2026-06-14', 'CR.60005', 68000, [['ATK', '6-12200', 20000], ['Konsumsi', '6-12300', 48000]]],
  ['2026-07-20', 'CR.70009', 40000, [['Tissue', '6-12400', 25000], ['Sabun Cuci Piring', '6-12400', 15000]]],
  ['2026-09-01', 'CR.90001', 660000, [['Selang Toilet', '6-16000', 60000], ['Sunblast Kaca', '6-16000', 600000]]],
  ['2026-11-28', 'CR.10016', 14160000, [['Gaji Elsanty Mulyasmi (PKWT, 26 Okt-25 Nov, potong izin 6 hari)', '6-11000', 2660000], ['Gaji Faldi Haris (PKWT, 26 Okt-25 Nov)', '6-11000', 5500000], ['Gaji Ratu', '6-11000', 6000000]]],
];
function pc_fix_v3(): void {
  if (setting_get('pc_fix_v3') !== null || db()->inTransaction()) return;
  tx(function () {
    $res = [];
    foreach (PC_SPLIT_V3 as [$date, $ref, $sum, $parts]) {
      $cand = array_values(array_filter(q("SELECT * FROM siakun_docs WHERE doc_type='PCV' AND doc_date=?", [$date])->fetchAll(),
        fn($r) => $r['number'] === $ref || (jdec($r['data'])['legacy_ref'] ?? '') === $ref));
      if (count($cand) !== 1) { $res[] = "$date $ref: voucher not found (" . count($cand) . ')'; continue; }
      $r = $cand[0]; $d = jdec($r['data']);
      if ($r['status'] !== 'Posted') { $res[] = "$date $ref: status {$r['status']}, not changed"; continue; }
      $tot = array_sum(array_column($parts, 2)); if (abs($tot - $sum) > 0.001) { $res[] = "$date $ref: parts total $tot != $sum"; continue; }
      $idx = []; foreach ($d['lines'] as $i => $l) if (abs((float)$l['amount'] - $sum) < 0.001) $idx[] = $i;
      if (count($idx) !== 1) { $res[] = "$date $ref: line of $sum not found uniquely (" . count($idx) . ')'; continue; }
      $old = $d['lines'][$idx[0]]; $new = [];
      foreach ($parts as [$desc, $acc, $amt]) { $ac = acct($acc); $nl = ['desc' => $desc, 'account' => $ac['code'], 'account_name' => $ac['name'], 'amount' => (float)$amt]; if (!empty($old['note'])) $nl['note'] = $old['note']; $new[] = $nl; }
      $before = (float)array_sum(array_column($d['lines'], 'amount'));
      array_splice($d['lines'], $idx[0], 1, $new);
      $after = (float)array_sum(array_column($d['lines'], 'amount'));
      if (abs($before - $after) > 0.001 || abs($after - (float)$r['total']) > 0.001) { $res[] = "$date $ref: total would change, not changed"; continue; }
      $d['split_from'] = array_merge($d['split_from'] ?? [], [['desc' => $old['desc'], 'account' => $old['account'], 'amount' => $old['amount'], 'at' => now6()]]);
      $d['journal'] = pc_journal($d);
      q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), 'system', now6(), $r['id']]);
      $res[] = "$date $ref: OK ({$r['number']}, " . count($new) . ' lines)';
    }
    setting_put('pc_fix_v3', jenc(['result' => $res, 'at' => now6()]));
  });
}
// Rapikan SEMUA nomor voucher hasil import (24 Des 2026, permintaan Ratu). Sekali jalan.
// Per tahun+bulan+arah: urut tanggal, lalu nomor lama; nomor baru CR/DB.MM.0001…; nomor lama → data.legacy_ref; tanda Duplicate (legacy) dihapus.
// Isi, tanggal, jumlah, akun, jurnal tidak berubah. Bulan yang berisi voucher non-import dilewati (dilaporkan).
function pc_fix_v4(): void {
  if (setting_get('pc_fix_v4') !== null || db()->inTransaction()) return;
  tx(function () {
    $all = q("SELECT * FROM siakun_docs WHERE doc_type='PCV'")->fetchAll();
    $grp = []; $mixed = [];
    foreach ($all as $r) { $d = jdec($r['data']); $k = $r['year'] . '|' . substr($r['doc_date'], 5, 2) . '|' . $d['dir'];
      if (empty($d['imported'])) { $mixed[$k] = true; continue; } $grp[$k][] = $r; }
    $res = ['changed' => [], 'skipped' => []];
    $seqOf = fn($r) => preg_match('/(\d{1,4})$/', (string)(jdec($r['data'])['legacy_ref'] ?? $r['number']), $m) ? (int)$m[1] : 0;
    foreach ($grp as $k => $rows) if (isset($mixed[$k])) { $res['skipped'][] = $k; unset($grp[$k]); }
    foreach ($grp as $rows) foreach ($rows as $r) q('UPDATE siakun_docs SET base_no=base_no+9000000 WHERE id=?', [$r['id']]);
    foreach ($grp as $k => $rows) {
      [$y, $mm, $dir] = explode('|', $k); $m = (int)$mm;
      usort($rows, fn($a, $b) => strcmp($a['doc_date'], $b['doc_date']) ?: ($seqOf($a) <=> $seqOf($b)) ?: ((int)$a['base_no'] <=> (int)$b['base_no']));
      $n = 0; $ch = 0;
      foreach ($rows as $r) {
        $n++; $d = jdec($r['data']); $new = pc_number($dir, $m, $n);
        if (!isset($d['legacy_ref'])) $d['legacy_ref'] = $r['number'];
        unset($d['dup_legacy']);
        if ($new !== $r['number']) $ch++;
        q('UPDATE siakun_docs SET number=?, base_no=?, data=? WHERE id=?', [$new, pc_base($dir, $m, $n), jenc($d), $r['id']]);
      }
      q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_no=VALUES(last_no)', ['PC' . pc_code($dir) . sprintf('%02d', $m), (int)$y, $n]);
      $res['changed'][$y . '-' . $mm . ' ' . pc_code($dir)] = [$ch, $n];
    }
    ksort($res['changed']);
    setting_put('pc_fix_v4', jenc($res + ['at' => now6()]));
  });
}
// Isi awal Standard Transactions (daftar baku dari Ratu, 24 Des 2026). Sekali jalan; daftar lama (kalau ada) diganti.
function pc_std_seed(): void {
  if (setting_get('pc_std_seed_v1') !== null || db()->inTransaction()) return;
  tx(function () {
    $used = pc_std_usage(); $res = ['saved' => 0, 'missing' => [], 'kept_used' => []];
    foreach (q('SELECT * FROM siakun_pc_std')->fetchAll() as $r) { if (($used[$r['id']] ?? 0) > 0) { q('UPDATE siakun_pc_std SET active=0 WHERE id=?', [$r['id']]); $res['kept_used'][] = $r['name']; } else q('DELETE FROM siakun_pc_std WHERE id=?', [$r['id']]); }
    foreach (PC_STD_SEED as $x) {
      $ac = one('SELECT kind,active FROM siakun_accounts WHERE code=?', [$x[2]]);
      if (!$ac || $ac['kind'] !== 'Detail' || !(int)$ac['active']) { $res['missing'][] = $x[1] . ' → ' . $x[2]; continue; }
      if (one('SELECT id FROM siakun_pc_std WHERE name=?', [$x[1]])) continue;
      q('INSERT INTO siakun_pc_std VALUES(?,?,?,?,1,?,?,?,?)', [uuid4(), $x[1], $x[2], $x[0], 'system', now6(), 'system', now6()]); $res['saved']++;
    }
    setting_put('pc_std_seed_v1', jenc($res + ['at' => now6()]));
  });
}
function pc_std_usage(): array {
  $c = []; foreach (q("SELECT data FROM siakun_docs WHERE doc_type='PCV' AND data LIKE '%std_id%'")->fetchAll() as $r) foreach ((jdec($r['data'])['lines'] ?? []) as $l) if (!empty($l['std_id'])) $c[$l['std_id']] = ($c[$l['std_id']] ?? 0) + 1;
  return $c;
}
function pc_std_out(array $r, array $use): array { return ['id' => $r['id'], 'name' => $r['name'], 'account' => $r['account'], 'dir' => $r['dir'], 'active' => (bool)$r['active'], 'used' => $use[$r['id']] ?? 0]; }
$FN['siakun_pc_std_list'] = function (array $a) {
  require_session($a['p_session_token'] ?? null); pc_std_schema(); $use = pc_std_usage();
  return array_map(fn($r) => pc_std_out($r, $use), q('SELECT * FROM siakun_pc_std ORDER BY name')->fetchAll());
};
// Tambah: semua pengguna menu Cash & Bank. Ubah / nonaktifkan / hapus: Admin & Director. Hapus hanya kalau belum pernah dipakai.
$FN['siakun_pc_std_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); pc_std_schema();
  $p = $a['p_std'] ?? []; $id = s($p['id'] ?? '');
  $name = preg_replace('/\s+/', ' ', trim(s($p['name'] ?? ''))); if ($name === '') throw new ApiError('Name is required');
  if ($id !== '' && (one('SELECT dir FROM siakun_pc_std WHERE id=?', [$id])['dir'] ?? '') === 'tr') throw new ApiError('This one is used by Cash Transfer and cannot be changed');
  $ac = one('SELECT * FROM siakun_accounts WHERE code=?', [s($p['account'] ?? '')]);
  if (!$ac || $ac['kind'] !== 'Detail' || !(int)$ac['active'] || isset(PC_CASH[$ac['code']])) throw new ApiError('Choose an active detail account (not a cash account of this module)');
  $dir = in_array(s($p['dir'] ?? ''), ['in', 'out', 'both'], true) ? s($p['dir']) : 'out';
  $dupe = one('SELECT id,name FROM siakun_pc_std WHERE name=? AND id<>?', [$name, $id]);
  if ($dupe) throw new ApiError('"' . $dupe['name'] . '" already exists. Use that one instead of making a variation.');
  if ($id === '') {
    $id = uuid4(); q('INSERT INTO siakun_pc_std VALUES(?,?,?,?,1,?,?,?,?)', [$id, $name, $ac['code'], $dir, $u['username'], now6(), $u['username'], now6()]);
    audit($u, 'settings', 'Standard transaction added', $name . ' → ' . $ac['code']);
  } else {
    if (!in_array($u['role'], ['Admin', 'Director'], true)) throw new ApiError('Only Admin or Director can change a standard transaction', 403);
    if (!one('SELECT id FROM siakun_pc_std WHERE id=?', [$id])) throw new ApiError('Not found');
    q('UPDATE siakun_pc_std SET name=?, account=?, dir=?, active=?, updated_by=?, updated_at=? WHERE id=?', [$name, $ac['code'], $dir, !empty($p['active']) ? 1 : 0, $u['username'], now6(), $id]);
    audit($u, 'settings', 'Standard transaction updated', $name);
  }
  return pc_std_out(one('SELECT * FROM siakun_pc_std WHERE id=?', [$id]), pc_std_usage());
};
$FN['siakun_pc_std_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); pc_std_schema();
  $id = s($a['p_id'] ?? ''); $r = one('SELECT * FROM siakun_pc_std WHERE id=?', [$id]); if (!$r) throw new ApiError('Not found');
  if ($r['dir'] === 'tr') throw new ApiError('This one is used by Cash Transfer and cannot be deleted');
  if ((pc_std_usage()[$id] ?? 0) > 0) throw new ApiError('"' . $r['name'] . '" has been used, so it cannot be deleted. Deactivate it instead.');
  q('DELETE FROM siakun_pc_std WHERE id=?', [$id]); audit($u, 'settings', 'Standard transaction deleted', $r['name']);
  return true;
};
function pc_journal(array $d): array {
  if ($d['dir'] === 'tr') { // transfer: bukan biaya → debit akun tujuan, kredit akun asal
    $to = acct($d['to_account']); $fr = acct($d['from_account']); $t = array_sum(array_column($d['lines'], 'amount')); $mm = $d['lines'][0]['desc'];
    return [['date' => $d['date'], 'account' => $to['code'], 'account_name' => $to['name'], 'memo' => $mm, 'debit' => $t, 'credit' => 0], ['date' => $d['date'], 'account' => $fr['code'], 'account_name' => $fr['name'], 'memo' => $mm, 'debit' => 0, 'credit' => $t]];
  }
  $pc = acct(pc_cash($d)); $j = []; $tot = array_sum(array_column($d['lines'], 'amount'));
  if ($d['dir'] === 'in') $j[] = ['date' => $d['date'], 'account' => $pc['code'], 'account_name' => $pc['name'], 'memo' => $d['party'] !== '' ? 'Cash in from ' . $d['party'] : 'Petty cash in', 'debit' => $tot, 'credit' => 0];
  foreach ($d['lines'] as $l) $j[] = ['date' => $d['date'], 'account' => $l['account'], 'account_name' => $l['account_name'], 'memo' => $l['desc'], 'debit' => $d['dir'] === 'out' ? $l['amount'] : 0, 'credit' => $d['dir'] === 'in' ? $l['amount'] : 0];
  if ($d['dir'] === 'out') $j[] = ['date' => $d['date'], 'account' => $pc['code'], 'account_name' => $pc['name'], 'memo' => $d['party'] !== '' ? 'Paid to ' . $d['party'] : 'Petty cash out', 'debit' => 0, 'credit' => $tot];
  return $j;
}
$FN['siakun_pc_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); pc_ensure(); pc_std_schema();
  $p = $a['p_pc'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $id = s($p['id'] ?? ''); $old = $id !== '' ? doc_get_lock($id) : null;
    if ($old && ($old['doc_type'] !== 'PCV' || $old['status'] !== 'Draft')) throw new ApiError('Only a Draft voucher can be edited');
    $od = $old ? dget($old) : [];
    $dir = $old ? $od['dir'] : (in_array(s($p['dir'] ?? ''), ['in', 'tr'], true) ? s($p['dir']) : 'out');
    $d = datev(s($p['date'] ?? '')); if (!$d) throw new ApiError('Date is required');
    if ($old && substr($d, 0, 7) !== substr($old['doc_date'], 0, 7)) throw new ApiError('The month cannot be changed after the number is issued (' . $old['number'] . '). Void this voucher and make a new one.');
    $note = trim(s($p['note'] ?? '')); $from = $to = '';
    if ($dir === 'tr') {
      $from = s($p['from_account'] ?? ''); $to = s($p['to_account'] ?? ''); $lines = pc_tr_lines($from, $to, $p['amount'] ?? 0, $note); $party = PC_CASH[$from] . ' → ' . PC_CASH[$to];
    } else {
      $party = trim(s($p['party'] ?? '')); if ($party === '') throw new ApiError(($dir === 'in' ? 'Received From' : 'Paid To') . ' is required');
      $cash = s($p['cash_account'] ?? '') ?: pc_cash($od); if (!isset(PC_CASH[$cash])) throw new ApiError('Choose the Cash Account');
      if (!(int)acct($cash)['active']) throw new ApiError(PC_CASH[$cash] . ' is inactive');
      $lines = pc_lines(is_array($p['lines'] ?? null) ? $p['lines'] : [], $dir);
    }
    $bsi = $dir === 'in' && in_array(ACC_BSI, array_column($lines, 'account'), true);
    $doc = ['dir' => $dir, 'date' => $d, 'party' => $party, 'contact_id' => s($p['contact_id'] ?? '') ?: null, 'lines' => $lines, 'note' => $note,
      'bsi_withdrawal' => $bsi, 'bsi_ref' => $bsi ? trim(s($p['bsi_ref'] ?? '')) : '', 'files' => $od['files'] ?? []];
    if ($dir === 'tr') $doc += ['from_account' => $from, 'to_account' => $to]; else $doc['cash_account'] = $cash;
    $doc['sign'] = sgn_of($p, $od, $old ? (string)$old['created_by'] : $u['username']);
    $doc['journal'] = pc_journal($doc);
    $tot = (float)array_sum(array_column($lines, 'amount'));
    if (!$old) {
      $y = (int)substr($d, 0, 4); $m = (int)substr($d, 5, 2);
      $n = pc_next($dir, $y, $m, true);
      q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, 'PC' . pc_code($dir) . sprintf('%02d', $m), $y]);
      $num = pc_number($dir, $m, $n); $nid = uuid4();
      q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,\'PCV\',?,?,0,?,?,?,?,?,\'Draft\',\'IDR\',?,NULL,?,NULL,?,?,?,?)',
        [$nid, $y, pc_base($dir, $m, $n), $y . sprintf('%02d', $m), $num, $d, $party, $doc['contact_id'], $tot, jenc($doc), $u['username'], now6(), $u['username'], now6()]);
      audit($u, 'doc', 'Petty cash voucher created', $num);
    } else {
      $nid = $old['id'];
      q('UPDATE siakun_docs SET doc_date=?, party=?, contact_id=?, total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$d, $party, $doc['contact_id'], $tot, jenc($doc), $u['username'], now6(), $nid]);
      audit($u, 'doc', 'Petty cash voucher updated', $old['number']);
    }
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$nid]));
  });
};
//PERF-START (alat ukur sementara, ?perf)
$FN['siakun_perf_save'] = function (array $a) { require_session($a['p_session_token'] ?? null, ['Admin']); pc_ensure(); pc_std_schema(); db()->beginTransaction(); try { return $GLOBALS['FN']['siakun_pc_save']($a); } finally { if (db()->inTransaction()) db()->rollBack(); } };
$FN['siakun_perf_db'] = function (array $a) { require_session($a['p_session_token'] ?? null, ['Admin']); $o = ['db' => (string)val('SELECT VERSION()'), 'php' => PHP_VERSION, 'opcache' => function_exists('opcache_get_status') ? (bool)@opcache_get_status(false) : null, 'zlib' => ini_get('zlib.output_compression')];
  foreach (q("SELECT doc_type t, COUNT(*) n, ROUND(SUM(LENGTH(data))/1024) kb, ROUND(SUM(LENGTH(snapshot))/1024) snap FROM siakun_docs GROUP BY doc_type")->fetchAll() as $r) $o['docs'][] = implode(' ', $r);
  $o['quot'] = implode(' ', one("SELECT COUNT(*) n, ROUND(SUM(LENGTH(data))/1024) kb FROM siakun_quotations")); foreach (['siakun_doc_register', 'siakun_contacts', 'siakun_accounts', 'siakun_items', 'siakun_audit_logs', 'siakun_sessions'] as $t) $o[$t] = (int)val("SELECT COUNT(*) FROM $t"); $t0 = microtime(true); for ($i = 0; $i < 20; $i++) val('SELECT 1'); $o['db_roundtrip_ms'] = round((microtime(true) - $t0) * 50, 2); return $o; };
$FN['siakun_perf_sleep'] = function (array $a) { require_session($a['p_session_token'] ?? null); sleep(2); return 1; };
//PERF-END
$FN['siakun_pc_post'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'PCV' || $r['status'] !== 'Draft') throw new ApiError('Only a Draft voucher can be posted');
    $d = dget($r); $d['lines'] = $d['dir'] === 'tr' ? pc_tr_lines($d['from_account'], $d['to_account'], $d['lines'][0]['amount'], s($d['lines'][0]['note'] ?? ''), false) : pc_lines($d['lines'], $d['dir'], empty($d['imported']), false); $d['journal'] = pc_journal($d); $d['posted_at'] = now6(); $d['posted_by'] = $u['username'];
    q("UPDATE siakun_docs SET status='Posted', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Petty cash voucher posted', $r['number'] . ' IDR ' . number_format((float)$r['total'], 0, '.', ','));
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Batal: Draft → Void (tetap tercatat, tidak dihitung). Posted → Reversal (jurnal balik), juga tidak dihitung.
$FN['siakun_pc_void'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'PCV' || $r['status'] !== 'Posted') throw new ApiError('Only a Posted voucher can be voided. A Draft can be deleted.');
    $reason = trim(s($a['p_reason'] ?? '')); if ($reason === '') throw new ApiError('Reason is required');
    $d = dget($r); $rd = datev(s($a['p_date'] ?? '')) ?? wib_today();
    // jurnal asli tetap; jurnal balik dibuat di tanggal void
    $d['void'] = ['date' => $rd, 'by' => $u['username'], 'at' => now6(), 'reason' => $reason];
    $d['reversal'] = ['date' => $rd, 'by' => $u['username'], 'at' => now6(), 'reason' => $reason,
      'journal' => array_map(fn($j) => ['date' => $rd, 'account' => $j['account'], 'account_name' => $j['account_name'], 'memo' => 'Void of ' . $r['number'] . ' — ' . $reason, 'debit' => $j['credit'], 'credit' => $j['debit']], $d['journal'] ?? [])];
    q("UPDATE siakun_docs SET status='Void', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Petty cash voucher void', $r['number'] . ' — ' . $reason);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Hapus beneran hanya Draft. Nomornya tetap terpakai (penghitung tidak mundur), tidak dipakai ulang.
$FN['siakun_pc_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? ''));
    if ($r['doc_type'] !== 'PCV' || $r['status'] !== 'Draft') throw new ApiError('Only a Draft voucher can be deleted. A Posted voucher can only be voided.');
    if (!in_array($u['role'], ['Admin', 'Director'], true) && $r['created_by'] !== $u['username']) throw new ApiError('Only the person who made this draft, Admin or Director can delete it', 403);
    $y = (int)$r['year']; $base = (int)$r['base_no']; $dir = dget($r)['dir']; $m = intdiv($base % 1000000, 10000); $n = $base % 10000;
    q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_no=GREATEST(last_no,VALUES(last_no))', ['PC' . pc_code($dir) . sprintf('%02d', $m), $y, $n]);
    q('DELETE FROM siakun_files WHERE doc_id=?', [$r['id']]); q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]);
    audit($u, 'doc', 'Petty cash draft deleted (number not reused)', $r['number']);
    return true;
  });
};
// Saldo awal kas kecil (diisi Admin) + catatan per bulan
$FN['siakun_pc_settings'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); pc_ensure();
  if (isset($a['p_opening']) || isset($a['p_notes'])) {
    if (!in_array($u['role'], ['Admin', 'Director'], true)) throw new ApiError('Only Admin or Director can change this', 403);
    if (isset($a['p_opening'])) { $o = $a['p_opening']; $d = datev(s($o['date'] ?? '')); if (!$d) throw new ApiError('Opening date is required');
      setting_put('pc_opening', jenc(['date' => $d, 'amount' => round((float)numv(s($o['amount'] ?? '0')), 2), 'by' => $u['username'], 'at' => now6()])); audit($u, 'settings', 'Petty cash opening balance', $d . ' IDR ' . s($o['amount'] ?? '')); }
    if (isset($a['p_notes'])) { $ym = s($a['p_ym'] ?? ''); if (!preg_match('/^\d{4}-\d{2}$/', $ym)) throw new ApiError('Invalid month'); setting_put('pc_notes_' . $ym, trim(s($a['p_notes']))); }
  }
  $notes = []; foreach (q("SELECT `key`,value FROM siakun_settings WHERE `key` LIKE 'pc\\_notes\\_%'")->fetchAll() as $r) $notes[substr($r['key'], 9)] = $r['value'];
  $rs = []; foreach (q("SELECT `key`,value FROM siakun_settings WHERE `key` LIKE 'pc\\_sign\\_%'")->fetchAll() as $r) $rs[substr($r['key'], 8)] = jdec($r['value']);
  return ['opening' => jdec(setting_get('pc_opening') ?? 'null'), 'notes' => $notes, 'report_sign' => $rs];
};
// Petty Cash Report: nama + jabatan dibekukan per bulan saat laporan pertama kali dicetak / diunduh.
// p_refresh (Admin/Director): lepas lagi supaya laporan bulan itu memakai data terbaru.
$FN['siakun_pc_report_sign'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); $ym = s($a['p_ym'] ?? ''); if (!preg_match('/^\d{4}-\d{2}$/', $ym)) throw new ApiError('Invalid month');
  // Reviewed/Approved diisi di laporannya; Prepared By = user yang pertama mencetak/mengunduh ('at' = sudah terbit). Setelah terbit hanya Admin/Director.
  return tx(function () use ($a, $u, $ym) {
    $x = jdec(one('SELECT value FROM siakun_settings WHERE `key`=? FOR UPDATE', ['pc_sign_' . $ym])['value'] ?? 'null'); $x = is_array($x) ? $x : []; $was = $x;
    if (is_array($a['p_sign'] ?? null)) {
      if (!empty($x['at']) && !is_admin_role($u)) throw new ApiError('This report was already issued. Only Admin or Director can change the signatures', 403);
      foreach (['reviewed', 'approved'] as $k) foreach (['name', 'title'] as $f) { $v = preg_replace('/\s+/u', ' ', trim(s($a['p_sign'][$k][$f] ?? ''))); if (ulen($v) > 150) throw new ApiError('Signatures: name or title is too long'); $x[$k][$f] = $v; }
      audit($u, 'doc', 'Petty Cash Report signatures updated', $ym . ' · before ' . jenc($was) . ' · after ' . jenc($x));
    } elseif (empty($x['at'])) { $x['prepared'] = sign_user($u['username']); $x['at'] = now6(); audit($u, 'doc', 'Petty Cash Report issued', $ym); }
    if ($x != $was) setting_put('pc_sign_' . $ym, jenc($x));
    return $x;
  });
};

// =====================================================================
//  BANK TRANSACTIONS (25 Des 2026) — satu baris rekening koran = satu dokumen.
//  Uang masuk = Payment Receipt Form (PRF-BSI-YYYYMM-NNNN), uang keluar = Bank Payment Voucher (BPV-BSI-YYYYMM-NNNN).
//  Nomor urut ulang tiap bulan per bank per arah, dikunci UNIQUE(doc_type,year,base_no,rev), tidak dipakai ulang, tidak masuk Document Register.
//  Disimpan di siakun_docs doc_type 'BKV'. base_no = bank*10.000.000 + (masuk 1.000.000) + bulan*10.000 + urut.
//  PRF tagihan supplier dan BPV pembayaran supplier (doc_type PRF/BPV) tidak disentuh.
// =====================================================================
const BK_BANKS = ['1-11200' => ['BSI', 1], '1-11300' => ['MDR', 2]];
function bk_base(string $bank, string $dir, int $m, int $n): int { return BK_BANKS[$bank][1] * 10000000 + ($dir === 'in' ? 1000000 : 0) + $m * 10000 + $n; }
function bk_number(string $bank, string $dir, int $y, int $m, int $n): string { return ($dir === 'in' ? 'PRF' : 'BPV') . '-' . BK_BANKS[$bank][0] . '-' . $y . sprintf('%02d', $m) . '-' . sprintf('%04d', $n); }
function bk_counter(string $bank, string $dir, int $m): string { return 'B' . BK_BANKS[$bank][1] . ($dir === 'in' ? 'I' : 'O') . sprintf('%02d', $m); }
function bk_take(string $bank, string $dir, int $y, int $m): int {
  $cn = bk_counter($bank, $dir, $m); q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,0)', [$cn, $y]);
  $last = (int)val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$cn, $y]);
  $lo = bk_base($bank, $dir, $m, 0); $mx = (int)(val("SELECT MAX(base_no) FROM siakun_docs WHERE doc_type='BKV' AND year=? AND base_no BETWEEN ? AND ?", [$y, $lo, $lo + 9999]) ?? $lo) - $lo;
  $n = max($last, $mx) + 1; if ($n > 9999) throw new ApiError('Number limit for this month reached');
  q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, $cn, $y]); return $n;
}
function bk_lines(array $lines, string $bank): array {
  $out = [];
  foreach ($lines as $i => $l) {
    $code = s($l['account'] ?? ''); $amt = round((float)numv(s($l['amount'] ?? '0')), 2); $desc = trim(s($l['desc'] ?? '')); $note = trim(s($l['note'] ?? ''));
    if ($code === '' && $amt == 0 && $desc === '' && $note === '') continue;
    $k = 'Line ' . ($i + 1) . ': '; $ac = one('SELECT * FROM siakun_accounts WHERE code=?', [$code]);
    if (!$ac || $ac['kind'] !== 'Detail' || !(int)$ac['active']) throw new ApiError($k . 'choose an active detail account' . ($code !== '' ? ' (' . $code . ')' : ''));
    if ($code === $bank) throw new ApiError($k . 'the account cannot be the same bank');
    if (isset(PC_CASH[$code])) throw new ApiError($k . 'money between the bank and ' . PC_CASH[$code] . ' is recorded in Petty Cash (Cash In / Cash Out), not here');
    if ($desc === '') throw new ApiError($k . 'description is required');
    if ($amt <= 0) throw new ApiError($k . 'amount must be more than 0');
    $o = ['account' => $code, 'account_name' => $ac['name'], 'desc' => $desc, 'amount' => $amt]; if ($note !== '') $o['note'] = $note; $out[] = $o;
  }
  if (!$out) throw new ApiError('Add at least one line');
  return $out;
}
function bk_total(array $lines): float { return round((float)array_sum(array_column($lines, 'amount')), 2); }
function bk_journal(array $d): array {
  $b = acct($d['bank']); $in = $d['dir'] === 'in'; $t = bk_total($d['lines']);
  $bk = ['date' => $d['date'], 'account' => $b['code'], 'account_name' => $b['name'], 'memo' => $d['party'] !== '' ? ($in ? 'Received from ' : 'Paid to ') . $d['party'] : ($in ? 'Bank receipt' : 'Bank payment'), 'debit' => $in ? $t : 0, 'credit' => $in ? 0 : $t];
  $ls = array_map(fn($l) => ['date' => $d['date'], 'account' => $l['account'], 'account_name' => $l['account_name'], 'memo' => $l['desc'], 'debit' => $in ? 0 : $l['amount'], 'credit' => $in ? $l['amount'] : 0], $d['lines']);
  return $in ? array_merge([$bk], $ls) : array_merge($ls, [$bk]);
}
function bk_insert(array $u, array $doc, string $status): string {
  $y = (int)substr($doc['date'], 0, 4); $m = (int)substr($doc['date'], 5, 2); $n = bk_take($doc['bank'], $doc['dir'], $y, $m); $id = uuid4(); $num = bk_number($doc['bank'], $doc['dir'], $y, $m, $n);
  q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,\'BKV\',?,?,0,?,?,?,?,?,?,\'IDR\',?,NULL,?,NULL,?,?,?,?)',
    [$id, $y, bk_base($doc['bank'], $doc['dir'], $m, $n), $y . sprintf('%02d', $m), $num, $doc['date'], $doc['party'], $doc['contact_id'] ?? null, $status, bk_total($doc['lines']), jenc($doc), $u['username'], now6(), $u['username'], now6()]);
  return $id;
}
function bk_sign(string $username): array { return sgn_default($username); }
function bk_row(string $id): array { return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$id])); }
function bk_lock(array $a): array { $r = doc_get_lock(s($a['p_id'] ?? '')); if ($r['doc_type'] !== 'BKV') throw new ApiError('Not a bank transaction'); return $r; }
$FN['siakun_bk_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); $p = $a['p_bk'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($a, $p, $u) {
    $id = s($p['id'] ?? ''); $old = $id !== '' ? bk_lock(['p_id' => $id]) : null; $od = $old ? dget($old) : [];
    if ($old && $old['status'] !== 'Draft') throw new ApiError('Only a Draft can be edited');
    $dir = $old ? $od['dir'] : (s($p['dir'] ?? '') === 'in' ? 'in' : 'out'); $bank = $old ? $od['bank'] : s($p['bank'] ?? '');
    if (!isset(BK_BANKS[$bank])) throw new ApiError('Choose the bank account');
    $d = datev(s($p['date'] ?? '')); if (!$d) throw new ApiError('Date is required');
    if ($old && substr($d, 0, 7) !== substr((string)$old['doc_date'], 0, 7)) throw new ApiError('The month cannot be changed after the number is issued (' . $old['number'] . ')');
    $party = trim(s($p['party'] ?? '')); if ($party === '') throw new ApiError(($dir === 'in' ? 'Received From' : 'Paid To') . ' is required');
    $doc = array_merge($od, ['dir' => $dir, 'bank' => $bank, 'date' => $d, 'party' => $party, 'contact_id' => s($p['contact_id'] ?? '') ?: null, 'ref' => trim(s($p['ref'] ?? '')), 'note' => trim(s($p['note'] ?? '')),
      'lines' => bk_lines(is_array($p['lines'] ?? null) ? $p['lines'] : [], $bank), 'files' => $od['files'] ?? []]);
    unset($doc['review']); $doc['sign'] = sgn_of($p, $od, $old ? (string)$old['created_by'] : $u['username']); $n0 = count($doc['date_log'] ?? []);
    if ($dir === 'out' && ($dup = dup_gate($doc, $u, 'BPV', bk_dup($doc, $old['id'] ?? ''), dup_choice($a)))) return ['dup' => $dup]; // belum disimpan, tunggu pilihan user
    $doc['journal'] = !empty($doc['no_journal']) ? [] : bk_journal($doc);
    if ($old) { $nid = $old['id']; q('UPDATE siakun_docs SET doc_date=?, party=?, contact_id=?, total=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$d, $party, $doc['contact_id'], bk_total($doc['lines']), jenc($doc), $u['username'], now6(), $nid]); }
    else $nid = bk_insert($u, $doc, 'Draft');
    $r = bk_row($nid); audit($u, 'doc', 'Bank transaction ' . ($old ? 'updated' : 'created'), $r['number']); dup_audit($u, $r, $doc, $n0); return $r;
  });
};
$FN['siakun_bk_post'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = bk_lock($a); if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be posted');
    $d = dget($r); if (!empty($d['review'])) throw new ApiError('This draft is marked for review. Edit and save it first.');
    $d['lines'] = bk_lines($d['lines'], $d['bank']); $n0 = count($d['date_log'] ?? []); if ($d['dir'] === 'out' && ($dup = dup_gate($d, $u, 'BPV', bk_dup($d, $r['id']), dup_choice($a)))) return ['dup' => $dup]; dup_audit($u, $r, $d, $n0);
    if (!empty($d['no_journal']) && doc_get_lock($d['dup_link']['id'])['status'] !== 'Posted') throw new ApiError($d['dup_link']['number'] . ' is no longer Posted');
    $d['journal'] = !empty($d['no_journal']) ? [] : bk_journal($d); $d['posted_at'] = now6(); $d['posted_by'] = $u['username'];
    q("UPDATE siakun_docs SET status='Posted', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Bank transaction posted', $r['number'] . ' IDR ' . number_format((float)$r['total'], 2, '.', ',')); return bk_row($r['id']);
  });
};
$FN['siakun_bk_void'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = bk_lock($a); if ($r['status'] !== 'Posted') throw new ApiError('Only a Posted document can be voided. A Draft can be deleted.');
    if ($x = one("SELECT number FROM siakun_docs WHERE doc_type='BPV' AND status IN ('Draft','Posted') AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.dup_link.id'))=?", [$r['id']])) throw new ApiError($x['number'] . ' is linked to this document and has no journal of its own. Reverse or delete it first.');
    $why = trim(s($a['p_reason'] ?? '')); if ($why === '') throw new ApiError('Reason is required');
    $d = dget($r); $rd = wib_today(); $d['void'] = ['date' => $rd, 'by' => $u['username'], 'at' => now6(), 'reason' => $why];
    $d['reversal'] = $d['void'] + ['journal' => array_map(fn($j) => ['date' => $rd, 'account' => $j['account'], 'account_name' => $j['account_name'], 'memo' => 'Void of ' . $r['number'] . ' — ' . $why, 'debit' => $j['credit'], 'credit' => $j['debit']], $d['journal'] ?? [])];
    q("UPDATE siakun_docs SET status='Void', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Bank transaction void', $r['number'] . ' — ' . $why); return bk_row($r['id']);
  });
};
// Isi nama pihak yang masih KOSONG di dokumen Posted. Hanya nama (dan memo baris bank); akun, jumlah, tanggal, nomor tidak tersentuh
$FN['siakun_bk_party'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = bk_lock($a); if ($r['status'] !== 'Posted') throw new ApiError('Only for a Posted document. A Draft can be edited.');
    $d = dget($r); if (trim((string)$r['party']) !== '' || trim(s($d['party'] ?? '')) !== '') throw new ApiError('The name is already filled in and cannot be changed');
    $name = trim(s($a['p_party'] ?? '')); if ($name === '') throw new ApiError('Name is required');
    $c = one('SELECT id,name FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?)', [$name]); if ($c) $name = trim((string)$c['name']);
    $d['party'] = $name; $d['contact_id'] = $c['id'] ?? null; $d['party_filled'] = ['by' => $u['username'], 'at' => now6()];
    foreach ($d['journal'] ?? [] as $i => $j) if ($j['account'] === $d['bank']) $d['journal'][$i]['memo'] = ($d['dir'] === 'in' ? 'Received from ' : 'Paid to ') . $name;
    q('UPDATE siakun_docs SET party=?, contact_id=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$name, $d['contact_id'], jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Bank transaction name filled in', $r['number'] . ' — ' . $name); return bk_row($r['id']);
  });
};
// Samakan nama pihak dengan Contacts: semua dokumen Posted bernama sama yang belum terhubung ke kontak.
// Hanya nama (dan memo baris bank); nama lama disimpan di party_old. Akun, jumlah, tanggal, nomor tidak tersentuh
$FN['siakun_bk_match'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $from = trim(s($a['p_from'] ?? '')); if ($from === '') throw new ApiError('Name is required');
    $c = one('SELECT id,name FROM siakun_contacts WHERE id=?', [s($a['p_contact_id'] ?? '')]); if (!$c) throw new ApiError('Choose a name from Contacts');
    $name = trim((string)$c['name']); $nums = [];
    foreach (q("SELECT * FROM siakun_docs WHERE doc_type='BKV' AND status='Posted' AND party=? AND contact_id IS NULL ORDER BY number FOR UPDATE", [$from])->fetchAll() as $r) {
      $d = dget($r); if ($name !== $from) $d['party_old'] = $from; $d['party'] = $name; $d['contact_id'] = $c['id'];
      foreach ($d['journal'] ?? [] as $i => $j) if ($j['account'] === $d['bank']) $d['journal'][$i]['memo'] = ($d['dir'] === 'in' ? 'Received from ' : 'Paid to ') . $name;
      q('UPDATE siakun_docs SET party=?, contact_id=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$name, $c['id'], jenc($d), $u['username'], now6(), $r['id']]);
      audit($u, 'doc', 'Bank transaction name matched to Contacts', $r['number'] . ' — ' . $from . ' → ' . $name); $nums[] = $r['number'];
    }
    if (!$nums) throw new ApiError('No unlinked Posted document with this name');
    return ['numbers' => $nums, 'name' => $name];
  });
};
// Pisahkan PPN Masukan dari pembayaran supplier yang sudah Posted: dokumen lama di-Void, dibuat ulang (Posted) dengan tanggal dan total sama.
// Baris: [nomor BPV, total, PPN, nomor faktur pajak, tanggal faktur, invoice supplier]
const BK_VAT_IN = '1-15100';
$FN['siakun_bk_vat'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); $rows = $a['p_rows'] ?? null; if (!is_array($rows) || !$rows) throw new ApiError('No data');
  $run = function () use ($rows, $u, $a) {
    $b0 = bk_balances(); $out = []; $sum = 0.0;
    foreach ($rows as $i => $x) {
      $x = array_map(fn($v) => trim(s($v)), array_pad(array_values((array)$x), 6, '')); [$num, $tot, $vat, $fp, $fd, $inv] = $x; $k = 'Line ' . ($i + 1) . ' (' . $num . '): ';
      $r = one("SELECT * FROM siakun_docs WHERE doc_type='BKV' AND number=? FOR UPDATE", [$num]); if (!$r) throw new ApiError($k . 'document not found');
      $d = dget($r); if ($r['status'] !== 'Posted' || $d['dir'] !== 'out') throw new ApiError($k . 'only a Posted BPV');
      if (!preg_match('/^\d{17}$/', $fp)) throw new ApiError($k . 'the tax invoice number must be 17 digits');
      if (!($fdate = datev($fd))) throw new ApiError($k . 'tax invoice date is required'); if ($inv === '') throw new ApiError($k . 'supplier invoice is required');
      $dup = one("SELECT number FROM siakun_docs WHERE status IN ('Posted','Draft') AND doc_type IN ('BKV','PCV','BPV') AND data LIKE ?", ['%' . $fp . '%']); if ($dup) throw new ApiError($k . 'this tax invoice is already used in ' . $dup['number']);
      $vat = round((float)numv($vat), 2); $t = bk_total($d['lines']);
      if (abs($t - (float)numv($tot)) > 0.004) throw new ApiError($k . 'the total is ' . number_format($t, 2, '.', ',') . ', not as given');
      if (!empty($d['no_journal'])) throw new ApiError($k . 'has no journal of its own (linked to ' . $d['dup_link']['number'] . ')');
      if (count($d['lines']) !== 1 || $d['lines'][0]['account'] === BK_VAT_IN) throw new ApiError($k . 'only for a document with one line and no input VAT yet');
      if (!empty($d['files'])) throw new ApiError($k . 'has an uploaded proof; correct it by hand');
      $net = round($t - $vat, 2); if ($vat <= 0 || abs($net * 0.11 - $vat) > 1) throw new ApiError($k . 'the VAT is not 11% of the amount before VAT');
      $fpt = 'Tax Invoice No. ' . $fp . ', ' . date('j M Y', strtotime($fdate));
      $n = $d; foreach (['party_filled', 'void', 'reversal'] as $z) unset($n[$z]);
      $l = $d['lines'][0]; $l['amount'] = $net; if (!empty($d['party_old'])) $l['desc'] = str_replace($d['party_old'], $d['party'], $l['desc']); $l['note'] = 'Supplier invoice ' . $inv;
      $n['lines'] = bk_lines([$l, ['account' => BK_VAT_IN, 'desc' => 'Input VAT - ' . $inv, 'amount' => $vat, 'note' => $fpt]], $d['bank']);
      if (empty($n['contact_id'])) { $c = one('SELECT id FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?)', [$n['party']]); $n['contact_id'] = $c['id'] ?? null; }
      $n['note'] = $fpt . ' (' . $inv . ')'; $n['replaces'] = $num; $n['posted_at'] = now6(); $n['posted_by'] = $u['username']; $n['journal'] = bk_journal($n);
      if (abs(bk_total($n['lines']) - $t) > 0.004) throw new ApiError($k . 'total changed');
      $new = bk_row(bk_insert($u, $n, 'Posted'));
      $GLOBALS['FN']['siakun_bk_void'](['p_session_token' => $a['p_session_token'] ?? null, 'p_id' => $r['id'], 'p_reason' => 'Input VAT split, replaced by ' . $new['number']]);
      audit($u, 'doc', 'Bank transaction replaced (input VAT split)', $num . ' → ' . $new['number']);
      $sum += $vat; $out[] = ['old' => $num, 'new' => $new['number'], 'party' => $n['party'], 'date' => $d['date'], 'total' => $t, 'net' => $net, 'vat' => $vat];
    }
    $b1 = bk_balances(); if ($b1 != $b0) throw new ApiError('Stopped: the bank balance would change');
    $v = 0.0; $by = [];
    foreach (q("SELECT number,data FROM siakun_docs WHERE status='Posted' AND doc_type IN ('BKV','PCV','BPV') ORDER BY doc_date,number")->fetchAll() as $r) { $s = 0.0; foreach (jdec($r['data'])['journal'] ?? [] as $j) if ($j['account'] === BK_VAT_IN) $s += (float)$j['debit'] - (float)$j['credit']; if ($s) { $by[] = [$r['number'], round($s, 2)]; $v += $s; } }
    return ['rows' => $out, 'vat' => round($sum, 2), 'balances' => $b1, 'vat_balance' => round($v, 2), 'vat_docs' => $by];
  };
  if (!empty($a['p_dry'])) { db()->beginTransaction(); try { return $run(); } finally { db()->rollBack(); } } // cek saja: tidak ada yang tersimpan
  return tx($run);
};
// Hapus hanya Draft; nomornya tidak dipakai ulang (penghitung tidak mundur)
$FN['siakun_bk_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $r = bk_lock($a); if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be deleted. A Posted document can only be voided.');
    if (!is_admin_role($u) && $r['created_by'] !== $u['username']) throw new ApiError('Only the person who made this draft, Admin or Director can delete it', 403);
    q('DELETE FROM siakun_files WHERE doc_id=?', [$r['id']]); q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]);
    audit($u, 'doc', 'Bank transaction draft deleted (number not reused)', $r['number']); return true;
  });
};
// Saldo buku per bank = semua jurnal dokumen Posted yang menyentuh akun bank (bank, petty cash, pembayaran supplier)
function bk_balances(): array {
  $b = array_map(fn() => 0.0, BK_BANKS);
  foreach (q("SELECT data FROM siakun_docs WHERE status='Posted' AND doc_type IN ('BKV','PCV','BPV')")->fetchAll() as $r) foreach (jdec($r['data'])['journal'] ?? [] as $j) if (isset($b[$j['account']])) $b[$j['account']] += (float)$j['debit'] - (float)$j['credit'];
  return array_map(fn($x) => round($x, 2), $b);
}
// Import riwayat rekening koran (sekali, Admin). Data dikirim dari luar repo (tidak ada data bisnis di GitHub).
// Baris: [no,tanggal,bank,arah,pihak,ref,teks rekening koran,[[akun,jumlah,keterangan,catatan],…],alasan-ditinjau ('' = Posted)]
$FN['siakun_bk_import'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin']); $rows = $a['p_rows'] ?? null; if (!is_array($rows) || !$rows) throw new ApiError('No data');
  if ((int)val("SELECT COUNT(*) FROM siakun_docs WHERE doc_type='BKV' AND data LIKE '%\"imported\":true%'") > 0) throw new ApiError('Bank history has already been imported');
  $any = is_array($a['p_anyway'] ?? null) ? $a['p_anyway'] : []; // baris yang tetap dibuat jurnalnya: [no baris => alasan]
  $run = function () use ($rows, $u, $any) {
    $sum = []; $dups = []; $used = []; $sign = bk_sign($u['username']);
    foreach ($rows as $x) {
      [$no, $d, $bank, $dir, $party, $ref, $stmt, $ls, $rev] = $x; $k = 'Row ' . $no . ': ';
      if (!isset(BK_BANKS[$bank]) || !in_array($dir, ['in', 'out'], true) || !($d = datev(s($d)))) throw new ApiError($k . 'invalid bank, direction or date');
      try { $lines = bk_lines(array_map(fn($l) => ['account' => $l[0], 'amount' => $l[1], 'desc' => $l[2], 'note' => $l[3] ?? ''], $ls), $bank); } catch (ApiError $e) { throw new ApiError($k . $e->getMessage()); }
      $doc = ['dir' => $dir, 'bank' => $bank, 'date' => $d, 'party' => trim(s($party)), 'contact_id' => null, 'ref' => trim(s($ref)), 'stmt' => trim(s($stmt)), 'note' => '', 'lines' => $lines, 'files' => [], 'imported' => true, 'src_row' => (int)$no, 'sign' => $sign];
      if ($rev) $doc['review'] = s($rev); else { $doc['posted_at'] = now6(); $doc['posted_by'] = $u['username']; }
      // BPV Posted yang cocok: baris ini tidak dibuat jurnalnya (ditautkan), kecuali user memilih "Create journal anyway" dengan alasan
      if ($dir === 'out' && ($m = array_values(array_filter(dup_find('BPV', bk_dup($doc, '')), fn($h) => !isset($used[$h['id']]))))) {
        usort($m, fn($x, $y) => ($x['linked'] !== '') <=> ($y['linked'] !== '')); $h = $m[0]; $why = trim(s($any[$no] ?? '')); $go = isset($any[$no]); if ($go && ulen($why) < 3) throw new ApiError($k . 'reason is required');
        if ($go) dup_gate($doc, $u, 'BPV', bk_dup($doc, ''), ['reason' => $why]); else { $used[$h['id']] = 1; $doc['dup_link'] = ['id' => $h['id'], 'number' => $h['number']]; $doc['no_journal'] = true; prf_mark_log($doc, $u, 'Already in New Payment', $h['number'] . ' · ' . $h['date'] . ' · IDR ' . number_format($h['amount'], 2, '.', ','), 'Linked, no second journal'); }
        $dups[] = ['no' => $no, 'date' => $d, 'party' => $doc['party'], 'amount' => bk_total($lines), 'match' => $h, 'anyway' => $go];
      }
      $doc['journal'] = !empty($doc['no_journal']) ? [] : bk_journal($doc); bk_insert($u, $doc, $rev ? 'Draft' : 'Posted');
      $g = ($dir === 'in' ? 'PRF' : 'BPV') . ' ' . BK_BANKS[$bank][0] . ' ' . ($rev ? 'Draft' : 'Posted') . (!empty($doc['no_journal']) ? ', no journal' : ''); $sum[$g]['n'] = ($sum[$g]['n'] ?? 0) + 1; $sum[$g]['t'] = round(($sum[$g]['t'] ?? 0) + bk_total($lines), 2);
    }
    ksort($sum); return ['groups' => $sum, 'balances' => bk_balances(), 'dups' => $dups];
  };
  if (!empty($a['p_dry'])) { db()->beginTransaction(); try { return $run(); } finally { db()->rollBack(); } } // uji coba: tidak ada yang tersimpan
  return tx(function () use ($run, $u, $rows) { $r = $run(); audit($u, 'doc', 'Bank history imported', count($rows) . ' documents'); return $r; });
};

// ---------- Import rekening koran BSI / Mandiri (bulanan, bisa diulang; aturan Ratu 26 Des 2026) ----------
// File dibaca di browser. Server mencocokkan tiap baris dengan dokumen yang sudah ada (Bank Transactions, New Payment, Petty Cash),
// jadi mengunggah file yang sama dua kali tidak membuat dokumen dobel. Yang tersimpan hanya baris yang dipilih user (p_pick).
function st_ref(string $x): string { return dup_ref(explode('\\', $x)[0]); }
function st_kind(string $t): string {
  $t = trim($t); if (preg_match('/tarik tunai|cash withdrawal/i', $t)) return 'cash';
  if (preg_match('/^(biaya|bea |adm |monthly card charge)/i', $t)) return 'fee'; if (preg_match('/^pajak\b(?!.*trf)/i', $t)) return 'tax';
  return preg_match('/^(bagi hasil|bunga|jasa giro|interest)/i', $t) ? 'interest' : '';
}
// Kunci teks tanpa angka dan nama bulan: "BIAYA ADM CMS APR 26" = "biaya adm cms"
function st_key(string $t): string { return implode(' ', array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t), -1, PREG_SPLIT_NO_EMPTY), fn($w) => !preg_match('/\d/', $w) && !preg_match('/^(jan|feb|mar|apr|mei|may|jun|jul|agu|aug|ags|sep|okt|oct|nov|des|dec)(uari|ruari|et|il|i|ustus|ust|tember|ober|ember|uary|ruary|ch|e|y)?$/', $w))); }
// Nama lawan transaksi di teks bank, sebagai daftar kata
function st_target(string $t): array {
  if (!preg_match('/(?:trf ke|transfer ke)\s*-?\s*(.+)$/iu', $t, $m) && !preg_match('/(?:trf dari|transfer dari)\s*-?\s*(.+)$/iu', $t, $m)) return [];
  return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(preg_replace('/^(bank\s+\S+|\d{3}\s*-)\s*/iu', '', trim($m[1]))), -1, PREG_SPLIT_NO_EMPTY);
}
function st_check(array $st): array {
  $bank = s($st['bank'] ?? ''); if (!isset(BK_BANKS[$bank])) throw new ApiError('Bank not recognised'); $n = fn($k) => round((float)numv($st[$k] ?? null), 2);
  $from = datev(s($st['from'] ?? '')); $to = datev(s($st['to'] ?? '')); $acct = preg_replace('/\D/', '', s($st['acct'] ?? '')); $in = $st['lines'] ?? null;
  if (!$from || !$to || $from > $to || $acct === '' || !is_array($in)) throw new ApiError('The statement is incomplete: account or period not found'); if (count($in) > 3000) throw new ApiError('Too many lines in one file');
  $ls = []; $bal = $n('opening'); $sum = ['in' => 0.0, 'out' => 0.0]; $cnt = ['in' => 0, 'out' => 0];
  foreach (array_values($in) as $i => $l) {
    $k = 'Statement line ' . ($i + 1) . ': '; $d = datev(s($l['date'] ?? '')); $dir = s($l['dir'] ?? ''); $a = round((float)numv($l['amount'] ?? null), 2); $t = trim(preg_replace('/\s+/u', ' ', s($l['text'] ?? '')));
    if (!$d || $d < $from || $d > $to) throw new ApiError($k . 'the date is outside the statement period'); if (!in_array($dir, ['in', 'out'], true) || $a <= 0) throw new ApiError($k . 'invalid amount');
    $bal = round($bal + ($dir === 'in' ? $a : -$a), 2); if (abs($bal - (float)numv($l['bal'] ?? null)) > 0.004) throw new ApiError($k . 'the running balance does not add up. The file may be incomplete or edited.');
    $sum[$dir] += $a; $cnt[$dir]++; $ref = trim(s($l['ref'] ?? '')); $ls[] = ['i' => $i, 'date' => $d, 'time' => mb_substr(s($l['time'] ?? ''), 0, 8), 'dir' => $dir, 'amount' => $a, 'text' => mb_substr($t, 0, 500), 'ref' => $ref === '-' ? '' : mb_substr($ref, 0, 80), 'kind' => st_kind($t)];
  }
  if (abs($bal - $n('closing')) > 0.004 || abs($sum['in'] - $n('total_in')) > 0.004 || abs($sum['out'] - $n('total_out')) > 0.004 || $cnt['in'] !== (int)($st['count_in'] ?? -1) || $cnt['out'] !== (int)($st['count_out'] ?? -1)) throw new ApiError('The lines do not add up to the totals on the statement. The file may be incomplete or edited.');
  $known = setting_get('bk_acct_' . $bank); if ($known !== null && $known !== $acct) throw new ApiError('This statement is for account ' . $acct . ', but ' . BK_BANKS[$bank][0] . ' in SiAkun uses account ' . $known);
  return ['bank' => $bank, 'acct' => $acct, 'from' => $from, 'to' => $to, 'opening' => $n('opening'), 'closing' => $n('closing'), 'lines' => $ls];
}
// Usulan nama dan akun dari transaksi yang sudah Posted. Akun hanya diusulkan kalau riwayat pihak itu selalu memakai akun yang sama
function st_suggest(array $l, array $S, array $hist, array $cts, array $fees): array {
  $bn = $S['bank'] === '1-11200' ? 'Bank BSI' : 'Bank Mandiri'; $o = ['party' => '', 'contact_id' => null, 'account' => '', 'auto' => false]; $ok = fn($c) => ($x = one('SELECT kind,active FROM siakun_accounts WHERE code=?', [$c])) && $x['kind'] === 'Detail' && (int)$x['active'] ? $c : '';
  if ($l['dir'] === 'in' && $l['ref'] !== '' && isset($fees[st_ref($l['ref']) . '|' . $l['amount']])) return ['party' => $bn, 'contact_id' => null, 'account' => $ok('8-11000'), 'auto' => true, 'refund' => true];
  if ($l['kind'] === 'cash') return $o;
  if ($l['kind'] !== '') {
    $acs = []; $key = st_key($l['text']); foreach ($hist as $h) if ($h['dir'] === $l['dir'] && $h['key'] === $key && count($h['accounts']) === 1) $acs[$h['accounts'][0]] = 1;
    return ['party' => $bn, 'contact_id' => null, 'account' => count($acs) === 1 ? (string)array_key_first($acs) : (!$acs ? $ok(['fee' => '8-11000', 'tax' => '9-12000', 'interest' => '7-11000'][$l['kind']]) : ''), 'auto' => true];
  }
  $t = st_target($l['text']); $best = null; $bl = 0;
  foreach ($hist as $h) { // nama di bank sama dengan transaksi dulu (mis. nama pemilik rekening beda dari nama supplier)
    if ($h['dir'] !== $l['dir'] || $h['party'] === '') continue; $c = 0; $ln = 0; foreach ($t as $j => $w) { if (($h['target'][$j] ?? null) !== $w) break; $c++; $ln += strlen($w); }
    if (($c >= 2 && $ln >= 8 || $c > 0 && $c === count($t)) && $ln > $bl) { $best = $h; $bl = $ln; }
  }
  if ($best) { $o['party'] = $best['party']; $o['contact_id'] = $best['contact_id']; }
  else { $txt = implode('', dup_words($l['text'])); foreach ($cts as $c) { $k = implode('', dup_words((string)$c['name'])); if (strlen($k) >= 5 && strlen($k) > $bl && str_contains($txt, $k)) { $o['party'] = trim((string)$c['name']); $o['contact_id'] = $c['id']; $bl = strlen($k); } } }
  if ($o['party'] !== '') { $acs = []; foreach ($hist as $h) if ($h['dir'] === $l['dir'] && $h['party'] === $o['party']) foreach ($h['accounts'] as $c) $acs[$c] = 1; if (count($acs) === 1) $o['account'] = $ok((string)array_key_first($acs)); }
  return $o;
}
function st_match(array $S): array {
  $bank = $S['bank']; $cand = []; $hist = []; $linked = []; $prfs = []; $open = 0.0; $close = 0.0; $lo = (new DateTimeImmutable($S['from']))->modify('-5 days')->format('Y-m-d'); $hi = (new DateTimeImmutable($S['to']))->modify('+5 days')->format('Y-m-d');
  $rows = q("SELECT id,number,doc_type,doc_date,status,party,contact_id,total,data FROM siakun_docs WHERE doc_type IN ('BKV','PCV','BPV','PRF') AND status NOT IN ('Void','Reversed') ORDER BY doc_date,base_no")->fetchAll();
  foreach ($rows as &$r) { $r['d'] = jdec($r['data']); unset($r['data']); if ($r['doc_type'] === 'BKV' && !empty($r['d']['no_journal'])) $linked[$r['d']['dup_link']['id']] = 1; } unset($r);
  foreach ($rows as $r) {
    $d = $r['d']; $ty = $r['doc_type']; $post = $r['status'] === 'Posted';
    if ($ty === 'PRF') { $prfs[] = ['id' => $r['id'], 'number' => $r['number'], 'party' => (string)$r['party'], 'paid' => $r['status'] === 'Paid', 'amount' => round((float)$r['total'] - (float)($d['withheld'] ?? 0), 2)]; continue; }
    $net = 0.0; foreach ($d['journal'] ?? [] as $j) if ($j['account'] === $bank) $net += (float)$j['debit'] - (float)$j['credit']; $net = round($net, 2);
    if ($post && $net) { if ($r['doc_date'] < $S['from']) $open += $net; if ($r['doc_date'] <= $S['to']) $close += $net; }
    if ($ty === 'BKV' && $post) { $acs = array_values(array_unique(array_diff(array_column($d['lines'] ?? [], 'account'), [BK_VAT_IN]))); $hist[] = ['dir' => $d['dir'], 'party' => (string)$r['party'], 'contact_id' => $r['contact_id'], 'accounts' => $acs, 'key' => st_key(s($d['stmt'] ?? '')), 'target' => st_target(s($d['stmt'] ?? ''))]; }
    if ($r['doc_date'] < $lo || $r['doc_date'] > $hi) continue;
    if ($ty === 'BPV' && isset($linked[$r['id']])) continue; // pasangannya di Bank Transactions yang dicocokkan
    if ($ty === 'BKV' && !empty($d['no_journal'])) $net = $d['bank'] === $bank ? -(float)$r['total'] : 0.0;
    elseif (!$post) $net = $ty === 'BKV' && $d['bank'] === $bank ? ($d['dir'] === 'in' ? 1 : -1) * (float)$r['total'] : ($ty === 'BPV' && ($d['pay_from'] ?? '') === $bank && empty($d['no_journal']) ? -(float)$r['total'] : 0.0);
    if (!$net) continue;
    $cand[] = ['id' => $r['id'], 'number' => $r['number'], 'type' => $ty, 'date' => $r['doc_date'], 'status' => $r['status'], 'party' => (string)$r['party'], 'dir' => $net > 0 ? 'in' : 'out', 'amount' => abs($net), 'ref' => st_ref(s($d[$ty === 'BKV' ? 'ref' : 'bsi_ref'] ?? '')), 'stmt' => s($d['stmt'] ?? '')];
  }
  $hist = array_reverse($hist); $cts = q('SELECT id,name FROM siakun_contacts')->fetchAll(); $fees = []; foreach ($S['lines'] as $l) if ($l['dir'] === 'out' && $l['kind'] === 'fee' && $l['ref'] !== '') $fees[st_ref($l['ref']) . '|' . $l['amount']] = 1;
  $L = array_map(fn($l) => $l + ['sug' => st_suggest($l, $S, $hist, $cts, $fees), 'st' => 'new'], $S['lines']); $used = [];
  $days = fn($a, $b) => abs((int)round((strtotime($a) - strtotime($b)) / 86400)); $sure = function ($i, $c) use (&$L, &$used) { $L[$i]['st'] = 'done'; $L[$i]['match'] = array_intersect_key($c, array_flip(['id', 'number', 'type', 'date', 'status', 'party'])); $used[$c['id']] = 1; };
  $named = function ($l, $c) { // pihak sama?
    if ($c['stmt'] !== '' && st_key($c['stmt']) === st_key($l['text'])) return true; if ($l['sug']['auto']) return (bool)preg_match('/^bank /i', $c['party']); $k = implode('', dup_words($c['party']));
    return ($l['sug']['party'] !== '' && dup_name($l['sug']['party'], $c['party'])) || (strlen($k) >= 5 && str_contains(implode('', dup_words($l['text'])), $k));
  };
  foreach ([1, 2, 3] as $pass) for ($n = 0; $n <= ($pass === 1 ? 5 : 3); $n++) foreach ($L as $i => $l) { // 1 = nomor referensi sama, 2 = kas kecil dari tarik tunai / nama sama, 3 = kas kecil dari transfer
    if ($l['st'] !== 'new') continue; $ref = st_ref($l['ref']);
    foreach ($cand as $c) {
      if (isset($used[$c['id']]) || $c['dir'] !== $l['dir'] || abs($c['amount'] - $l['amount']) > 0.004 || $days($c['date'], $l['date']) !== $n) continue; $same = strlen($ref) >= 4 && $c['ref'] === $ref; $diff = $c['ref'] !== '' && $ref !== '' && !$same;
      if ($pass === 1 ? $same : (!$diff && ($c['type'] === 'PCV' ? ($pass === 2 ? $l['kind'] === 'cash' : !$l['sug']['auto'] && $l['sug']['party'] === '') : $pass === 2 && $named($l, $c)))) { $sure($i, $c); break; }
    }
  }
  $day = []; foreach ($L as $i => $l) if ($l['st'] === 'new' && $l['kind'] === 'cash') $day[$l['date']][] = $i; // beberapa tarik tunai sehari dicatat sebagai satu Cash In
  foreach ($day as $dt => $ix) { $t = array_sum(array_map(fn($i) => $L[$i]['amount'], $ix)); foreach ($cand as $c) if (count($ix) > 1 && !isset($used[$c['id']]) && $c['type'] === 'PCV' && $c['dir'] === 'out' && abs($c['amount'] - $t) < 0.005 && $days($c['date'], $dt) <= 3) { foreach ($ix as $i) $sure($i, $c); break; } }
  foreach ($L as $i => $l) if ($l['st'] === 'new' && !$l['sug']['auto']) foreach ($cand as $c) if (!isset($used[$c['id']]) && $c['dir'] === $l['dir'] && abs($c['amount'] - $l['amount']) < 0.005 && $days($c['date'], $l['date']) <= 3) { $sure($i, $c); $L[$i]['st'] = 'maybe'; break; }
  foreach ($L as $i => $l) {
    if ($l['st'] === 'new' && $l['kind'] === 'cash') $L[$i]['st'] = 'cash';
    if ($l['st'] === 'new' && $l['dir'] === 'out' && !$l['sug']['auto']) foreach ($prfs as $p) if ($named($l, ['party' => $p['party'], 'stmt' => ''])) { // supplier yang memakai PRF: lewat New Payment, akun tidak diusulkan
      $L[$i]['supplier'] = true; $L[$i]['sug']['account'] = ''; if (!$p['paid'] && abs($p['amount'] - $l['amount']) < 1) { $L[$i]['prf'] = ['id' => $p['id'], 'number' => $p['number']]; break; }
    }
  }
  $extra = array_values(array_map(fn($c) => array_diff_key($c, ['ref' => 1, 'stmt' => 1]), array_filter($cand, fn($c) => !isset($used[$c['id']]) && $c['date'] >= $S['from'] && $c['date'] <= $S['to'])));
  return ['bank' => $bank, 'from' => $S['from'], 'to' => $S['to'], 'opening' => $S['opening'], 'closing' => $S['closing'], 'book_open' => round($open, 2), 'book_close' => round($close, 2), 'lines' => $L, 'extra' => $extra];
}
$FN['siakun_bk_stmt'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); $st = $a['p_stmt'] ?? null; if (!is_array($st)) throw new ApiError('No data'); $S = st_check($st); $pick = $a['p_pick'] ?? null;
  if (!is_array($pick) || !$pick) return st_match($S); // cek saja, tidak menyimpan apa pun
  return tx(function () use ($S, $pick, $u) {
    q("INSERT IGNORE INTO siakun_settings(`key`,value,updated_by,updated_at) VALUES('bk_stmt_lock','1','system',?)", [now6()]); q("SELECT value FROM siakun_settings WHERE `key`='bk_stmt_lock' FOR UPDATE"); // dua user tidak bisa import bersamaan
    $M = st_match($S); $post = is_admin_role($u); $sign = bk_sign($u['username']); $made = [];
    foreach ($M['lines'] as $i => $l) {
      $p = $pick[$i] ?? null; if (!is_array($p)) continue; $k = 'Statement line ' . ($i + 1) . ' (' . $l['date'] . ', ' . number_format($l['amount'], 2, '.', ',') . '): ';
      if ($l['st'] === 'done') throw new ApiError($k . 'already recorded as ' . $l['match']['number'] . '. Check the file again.'); if ($l['st'] === 'cash') throw new ApiError($k . 'a cash withdrawal is recorded in Petty Cash');
      $party = trim(s($p['party'] ?? '')); if ($party === '') throw new ApiError($k . ($l['dir'] === 'in' ? 'Received From' : 'Paid To') . ' is required'); if (ulen($party) > 200) throw new ApiError($k . 'the name is too long');
      try { $lines = bk_lines([['account' => s($p['account'] ?? ''), 'amount' => (string)$l['amount'], 'desc' => s($p['desc'] ?? '')]], $S['bank']); } catch (ApiError $e) { throw new ApiError($k . preg_replace('/^Line 1: /', '', $e->getMessage())); }
      $c = one('SELECT id,name FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?)', [$party]); if ($c) $party = trim((string)$c['name']);
      $doc = ['dir' => $l['dir'], 'bank' => $S['bank'], 'date' => $l['date'], 'party' => $party, 'contact_id' => $c['id'] ?? null, 'ref' => $l['ref'], 'stmt' => $l['text'], 'note' => '', 'lines' => $lines, 'files' => [], 'statement' => ['from' => $S['from'], 'to' => $S['to'], 'line' => $i + 1, 'time' => $l['time'], 'by' => $u['username'], 'at' => now6()], 'sign' => $sign];
      if ($l['st'] === 'maybe') {
        $why = preg_replace('/\s+/u', ' ', trim(s($p['reason'] ?? ''))); if (ulen($why) < 3) throw new ApiError($k . 'the reason is required because ' . $l['match']['number'] . ' has the same amount'); if (ulen($why) > 300) throw new ApiError($k . 'the reason is too long');
        $doc['dup_ok'][] = ['id' => $l['match']['id'], 'number' => $l['match']['number']]; prf_mark_log($doc, $u, 'Possible duplicate', $l['match']['number'] . ' · ' . $l['match']['date'] . ' · IDR ' . number_format($l['amount'], 2, '.', ','), 'Imported anyway', $why);
      }
      if ($post) { $doc['posted_at'] = now6(); $doc['posted_by'] = $u['username']; } $doc['journal'] = bk_journal($doc);
      $r = bk_row(bk_insert($u, $doc, $post ? 'Posted' : 'Draft')); $made[] = ['i' => $i, 'id' => $r['id'], 'number' => $r['number']]; if (!empty($doc['date_log'])) dup_audit($u, $r, $doc, 0);
    }
    if (!$made) throw new ApiError('Nothing to import'); if (setting_get('bk_acct_' . $S['bank']) === null) setting_put('bk_acct_' . $S['bank'], $S['acct']);
    audit($u, 'doc', 'Bank statement imported', BK_BANKS[$S['bank']][0] . ' ' . $S['from'] . ' to ' . $S['to'] . ' · ' . count($made) . ' documents: ' . implode(', ', array_column($made, 'number')));
    return st_match($S) + ['made' => $made, 'posted' => $post];
  });
};

// ---------- PRF/BPV tertaut Bank Transactions: TANPA jurnal (jurnalnya tetap di dokumen bank) ----------
function lk_bank(string $num): array {
  $b = one("SELECT * FROM siakun_docs WHERE doc_type='BKV' AND number=? FOR UPDATE", [$num]);
  if (!$b || $b['status'] !== 'Posted' || dget($b)['dir'] !== 'out') throw new ApiError($num . ' is not a Posted Money Out (BPV) in Bank Transactions'); if (!empty(dget($b)['no_journal'])) throw new ApiError($num . ' is linked to ' . dget($b)['dup_link']['number'] . ' and has no journal of its own');
  $o = one("SELECT number FROM siakun_docs WHERE doc_type='BPV' AND status IN ('Draft','Posted') AND data LIKE ?", ['%"bank_doc":"' . $num . '"%']); if ($o) throw new ApiError($num . ' is already linked to ' . $o['number']);
  return $b;
}
// BPV untuk satu PRF + satu dokumen bank. Nama, jumlah dan PPN harus cocok dengan dokumen bank
function lk_bpv(array $u, array $prf, array $b, string $status): array {
  $p = dget($prf); $d = dget($b); $pay = round((float)$prf['total'] - (float)($p['withheld'] ?? 0), 2);
  $n = fn($x) => preg_replace('/[^a-z0-9]/', '', strtolower($x));
  if (abs($pay - (float)$b['total']) > 0.004) throw new ApiError($prf['number'] . ': to be paid ' . number_format($pay, 2, '.', ',') . ', but ' . $b['number'] . ' is ' . number_format((float)$b['total'], 2, '.', ','));
  if ($n((string)$b['party']) !== $n((string)$prf['party'])) throw new ApiError($b['number'] . ' was paid to ' . $b['party'] . ', not ' . $prf['party']);
  $vat = 0.0; foreach ($d['lines'] as $l) if ($l['account'] === BK_VAT_IN) $vat += (float)$l['amount'];
  if (abs($vat - (float)($p['vat'] ?? 0)) > 0.004) throw new ApiError($prf['number'] . ': VAT ' . number_format((float)($p['vat'] ?? 0), 0, '.', ',') . ', but ' . $b['number'] . ' has ' . number_format($vat, 0, '.', ',') . ' in ' . BK_VAT_IN);
  $bk = acct($d['bank']);
  $doc = ['pay_date' => $d['date'], 'paid_to' => $prf['party'], 'contact_id' => $prf['contact_id'], 'pay_from' => $bk['code'], 'pay_from_name' => $bk['name'], 'bsi_ref' => $d['ref'] ?? '', 'note' => trim(($p['stage'] ?? '') . ' ' . $p['po_number']),
    'lines' => [['kind' => 'PRF', 'prf_id' => $prf['id'], 'prf_number' => $prf['number'], 'po_id' => $p['po_id'], 'po_number' => $p['po_number'], 'po_year' => $p['po_year'], 'po_base' => $p['po_base'], 'invoice_no' => $p['invoice_no'], 'supplier' => $prf['party'], 'currency' => 'IDR', 'amount_fc' => (float)$prf['total'], 'withheld' => (float)($p['withheld'] ?? 0), 'rate' => 1, 'amount' => $pay]],
    'files' => [], 'no_journal' => true, 'bank_doc' => $b['number'], 'bank_id' => $b['id'], 'journal' => []];
  if ($status === 'Posted') { $doc['posted_at'] = now6(); $doc['posted_by'] = $u['username']; }
  $id = cb_insert($u, 'BPV', $d['date'], (string)$prf['party'], $prf['contact_id'], $status, 'IDR', $pay, $doc); $r = one('SELECT * FROM siakun_docs WHERE id=?', [$id]);
  $p['paid_by'] = ['id' => $id, 'number' => $r['number'], 'date' => $d['date']]; lk_put($u, $prf['id'], $p, $status === 'Posted' ? 'Paid' : 'Draft');
  return $r;
}
function lk_put(array $u, string $id, array $d, string $st): void { q('UPDATE siakun_docs SET status=?, data=?, updated_by=?, updated_at=? WHERE id=?', [$st, jenc($d), $u['username'], now6(), $id]); }
function lk_po(string $num): array {
  if (!preg_match('/^PO-AMS-(\d{4})\d{2}-(\d+)/', $num, $m)) throw new ApiError('PO number not valid: ' . $num);
  $po = one("SELECT * FROM siakun_docs WHERE doc_type='PO' AND year=? AND base_no=? AND status='Signed' ORDER BY rev DESC LIMIT 1", [(int)$m[1], (int)$m[2]]); if (!$po) throw new ApiError('No signed PO ' . $num); return $po;
}
function lk_prf(string $id): array { $r = doc_get_lock($id); if ($r['doc_type'] !== 'PRF' || empty(dget($r)['no_journal'])) throw new ApiError('Not a PRF linked to Bank Transactions'); return $r; }
// Isi PRF + BPV dari pembayaran yang sudah ada (Admin, sekali). Data dikirim dari luar repo.
// Baris: [PO, nama kontak, no invoice, tgl invoice, no faktur pajak, DPP faktur, PPN, total, PPh dipotong, tahap, nomor dokumen bank ('' = belum dibayar), catatan]
$FN['siakun_prf_hist'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin']); ensure_cb_schema(); ensure_reg_schema(); $rows = $a['p_rows'] ?? null; if (!is_array($rows) || !$rows) throw new ApiError('No data');
  $bal = function (): array { $b = []; foreach (q("SELECT data FROM siakun_docs WHERE status='Posted' AND doc_type IN ('BKV','PCV','BPV')")->fetchAll() as $r) foreach (jdec($r['data'])['journal'] ?? [] as $j) $b[$j['account']] = round(($b[$j['account']] ?? 0) + (float)$j['debit'] - (float)$j['credit'], 2); ksort($b); return $b; };
  $run = function () use ($rows, $u, $bal) {
    if ((int)val("SELECT COUNT(*) FROM siakun_docs WHERE doc_type='PRF' AND data LIKE '%\"history\":true%'") > 0) throw new ApiError('Already filled from bank payments');
    $b0 = $bal(); $made = []; $pos = []; $pay = [];
    foreach ($rows as $i => $x) {
      [$pn, $cn, $inv, $idt, $fp, $dpp, $vat, $tot, $wh, $stage, $bank, $note] = $x; $k = 'Row ' . ($i + 1) . ' (' . $pn . '): ';
      try {
        $po = lk_po($pn); $pd = dget($po); $c = one('SELECT id,name FROM siakun_contacts WHERE LOWER(TRIM(name))=LOWER(?)', [trim($cn)]); if (!$c) throw new ApiError($cn . ' is not in Contacts');
        $inv = trim(s($inv)); $idt = datev(s($idt)); $tot = (float)$tot; $vat = (float)$vat; if ($tot <= 0) throw new ApiError('total is empty');
        if ($vat > 0 && (!preg_match('/^\d{17}$/', s($fp)) || abs((float)$dpp * 0.12 - $vat) > 1 || abs(($tot - $vat) * 0.11 - $vat) > 1)) throw new ApiError('tax invoice number, DPP and VAT do not agree');
        if ($inv !== '' && one("SELECT id FROM siakun_docs WHERE doc_type='PRF' AND party=? AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.invoice_no'))=? AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.stage'))=?", [$c['name'], $inv, $stage])) throw new ApiError('invoice ' . $inv . ' is entered twice');
        $b = $bank !== '' ? lk_bank($bank) : null; if (!$idt && !$b) throw new ApiError('invoice date is required for an unpaid invoice'); $ok = $inv !== '' && $idt;
        if ($b && $vat > 0 && strpos((string)$b['data'], s($fp)) === false && s($note) === '') throw new ApiError($bank . ' does not mention tax invoice ' . $fp);
        $doc = ['po_id' => $po['id'], 'po_number' => $po['number'], 'po_year' => (int)$po['year'], 'po_base' => (int)$po['base_no'], 'contact_id' => $c['id'], 'supplier' => $c['name'], 'received_date' => null, 'invoice_no' => $inv, 'invoice_date' => $idt, 'tax_invoice_no' => s($fp),
          'dpp' => $dpp ? (float)$dpp : null, 'vat' => $vat, 'net' => round($tot - $vat, 2), 'withheld' => (float)$wh, 'stage' => s($stage), 'checklist' => [], 'complete' => true, 'top_days' => po_top($po)['days'], 'top_src' => po_top($po)['src'], 'due_date' => null, 'due_manual' => false, 'note' => s($note), 'po_top' => po_top($po)['text'], 'no_journal' => true, 'history' => true];
        $id = cb_insert($u, 'PRF', $idt ?: dget($b)['date'], $c['name'], $c['id'], $ok ? 'Received' : 'Draft', 'IDR', $tot, $doc); $prf = one('SELECT * FROM siakun_docs WHERE id=?', [$id]);
        $key = $po['id']; $pos[$key]['no'] = $po['number']; $pos[$key]['po'] = (float)$po['total']; $pos[$key]['inv'] = round(($pos[$key]['inv'] ?? 0) + $tot, 2);
        if ($pos[$key]['inv'] - $pos[$key]['po'] > 1) throw new ApiError('invoices are more than the PO total');
      } catch (ApiError $e) { throw new ApiError($k . $e->getMessage()); }
      $made[] = ['prf' => $prf['number'], 'party' => $c['name'], 'po' => $po['number'], 'inv' => $inv, 'stage' => $stage, 'total' => $tot, 'status' => $ok ? ($b ? 'Paid' : 'Unpaid') : 'Draft', 'bpv' => '', 'bank' => $bank]; if ($b) $pay[] = [dget($b)['date'], count($made) - 1, $prf, $b, $ok];
    }
    usort($pay, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]); // nomor BPV urut tanggal bayar
    foreach ($pay as [$dt, $ix, $prf, $b, $ok]) $made[$ix]['bpv'] = lk_bpv($u, $prf, $b, $ok ? 'Posted' : 'Draft')['number'];
    $b1 = $bal(); if ($b1 != $b0) throw new ApiError('Stopped: an account balance would change');
    return ['made' => $made, 'pos' => array_values($pos), 'accounts' => count($b1), 'balances' => ['1-11200' => $b1['1-11200'] ?? 0, '1-11300' => $b1['1-11300'] ?? 0, BK_VAT_IN => $b1[BK_VAT_IN] ?? 0]];
  };
  if (!empty($a['p_dry'])) { db()->beginTransaction(); try { return $run(); } finally { db()->rollBack(); } } // cek saja: tidak ada yang tersimpan
  return tx($run);
};
// Lengkapi PRF Draft (nomor + tanggal invoice supplier); BPV tertautnya ikut Posted, tetap tanpa jurnal
$FN['siakun_prf_complete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = lk_prf(s($a['p_id'] ?? '')); if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be completed'); $d = dget($r);
    $inv = trim(s($a['p_invoice_no'] ?? '')); $dt = datev(s($a['p_invoice_date'] ?? '')); if ($inv === '' || !$dt) throw new ApiError('Supplier invoice number and date are required');
    $dup = one("SELECT number FROM siakun_docs WHERE doc_type='PRF' AND id<>? AND party=? AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.invoice_no'))=?", [$r['id'], $r['party'], $inv]); if ($dup) throw new ApiError('Invoice ' . $inv . ' is already recorded in ' . $dup['number']);
    $d['invoice_no'] = $inv; $d['invoice_date'] = $dt; $v = !empty($d['paid_by']) ? one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='BPV' AND status='Draft' FOR UPDATE", [$d['paid_by']['id']]) : null;
    if ($v) { $vd = dget($v); $vd['lines'][0]['invoice_no'] = $inv; $vd['posted_at'] = now6(); $vd['posted_by'] = $u['username']; lk_put($u, $v['id'], $vd, 'Posted'); audit($u, 'doc', 'BPV posted (linked, no journal)', $v['number']); } else unset($d['paid_by']);
    lk_put($u, $r['id'], $d, $v ? 'Paid' : 'Received'); audit($u, 'doc', 'PRF completed', $r['number'] . ' · ' . $inv); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Isi tanggal faktur pajak yang masih kosong (hanya tanggal itu)
$FN['siakun_prf_taxdate'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = lk_prf(s($a['p_id'] ?? '')); $d = dget($r); if (s($d['tax_invoice_no'] ?? '') === '') throw new ApiError('This PRF has no tax invoice'); if (!empty($d['tax_invoice_date'])) throw new ApiError('The tax invoice date is already filled in');
    $dt = datev(s($a['p_date'] ?? '')); if (!$dt) throw new ApiError('Date is required');
    $d['tax_invoice_date'] = $dt; lk_put($u, $r['id'], $d, $r['status']); audit($u, 'doc', 'PRF tax invoice date filled in', $r['number'] . ' · ' . $dt); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Tanggal berkas diterima + Due Date (semua PRF): khusus role Finance, selama belum dibayar, wajib alasan, tercatat di Revision History. Nominal, status, jurnal tidak disentuh.
$FN['siakun_prf_due'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); need_menu($u, 'kas'); need_finance($u);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? '')); if ($r['doc_type'] !== 'PRF') throw new ApiError('Not a PRF');
    if (!in_array($r['status'], ['Received', 'Returned'], true)) throw new ApiError($r['number'] . ' is ' . $r['status'] . '. The dates can only be changed while the PRF is Unpaid');
    $d = dget($r); $po = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PO'", [s($d['po_id'] ?? '')]); if (!$po) throw new ApiError('Purchase Order not found');
    $rd = datev(s($a['p_received'] ?? '')); if ($rd && $rd > wib_today()) throw new ApiError('Date documents received cannot be in the future');
    $why = preg_replace('/\s+/u', ' ', trim(s($a['p_reason'] ?? ''))); if (ulen($why) < 3) throw new ApiError('Reason is required'); if (ulen($why) > 300) throw new ApiError('Reason is too long');
    $t = po_top($po); $auto = due_auto($rd, $t['days']); $in = datev(s($a['p_due'] ?? '')); $rd0 = $d['received_date'] ?? null; $due0 = $d['due_date'] ?? null;
    $due = $r['status'] === 'Returned' || (!$rd && $t['src'] !== 'b2b') ? null : ($in ?: $auto);
    if ($rd === $rd0 && $due === $due0) throw new ApiError('Nothing has changed');
    $d['received_date'] = $rd; $d['po_top'] = $t['text']; $d['top_days'] = $t['days']; $d['top_src'] = $t['src']; $d['due_date'] = $due; $d['due_manual'] = $due !== null && $due !== $auto; $d['date_log'] = $d['date_log'] ?? [];
    prf_log($d, $u, $rd0, $due0, $why);
    q('UPDATE siakun_docs SET doc_date=?, data=?, updated_by=?, updated_at=? WHERE id=?', [empty($d['no_journal']) && $rd ? $rd : $r['doc_date'], jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'PRF dates changed (Finance)', $r['number'] . ' · received ' . ($rd0 ?? '-') . ' > ' . ($rd ?? '-') . ' · due ' . ($due0 ?? '-') . ' > ' . ($due ?? '-') . ($d['due_manual'] ? ' (manual)' : '') . ' · ' . $why); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// Tautkan PRF yang belum dibayar ke pembayaran di Bank Transactions: membuat BPV tanpa jurnal
$FN['siakun_prf_link'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); ensure_cb_schema(); ensure_reg_schema();
  return tx(function () use ($a, $u) {
    $r = lk_prf(s($a['p_id'] ?? '')); if ($r['status'] !== 'Received') throw new ApiError('Only an unpaid PRF can be linked');
    lk_bpv($u, $r, lk_bank(s($a['p_bank'] ?? '')), 'Posted'); return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};

// Import riwayat kas kecil (sekali, Admin). Data dikirim dari luar repo (tidak ada data bisnis di GitHub).
// Ref asli disimpan apa adanya; Ref sama di tanggal berbeda = voucher terpisah bertanda "Duplicate (legacy)".
// Ref kosong ('-') diberi nomor standar CR/DB.MM.NNNN dari Document Register (lanjut setelah urut tertinggi bulan itu).
// Saldo awal dinolkan (riwayat mulai dari 0). Kode akun yang tidak ada di CoA = import dibatalkan + daftar kodenya.
// CATATAN untuk import Jurnal Bank nanti: baris Jurnal Bank yang DEBIT 1-11100 dan sudah ada sebagai Cash In bertanda
// bsi_withdrawal di Petty Cash harus DILEWATI (jangan dicatat dua kali).
$FN['siakun_pc_import'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin']); pc_ensure();
  $vs = $a['p_vouchers'] ?? null; if (!is_array($vs) || !$vs) throw new ApiError('No data');
  $dry = !empty($a['p_dry']);
  if ((int)val("SELECT COUNT(*) FROM siakun_docs WHERE doc_type='PCV' AND data LIKE '%\"imported\":true%'") > 0) throw new ApiError('Petty cash history has already been imported');
  // 1) cek kode akun
  $missing = [];
  foreach ($vs as $v) foreach (($v['lines'] ?? []) as $l) { $c = s($l['account'] ?? ''); $ac = one('SELECT kind,active FROM siakun_accounts WHERE code=?', [$c]);
    if (!$ac || $ac['kind'] !== 'Detail' || !(int)$ac['active']) $missing[$c] = true; }
  if ($missing) throw new ApiError('Account codes not found in the SiAkun CoA (nothing imported): ' . implode(', ', array_keys($missing)));
  usort($vs, fn($x, $y) => strcmp(s($x['date'] ?? ''), s($y['date'] ?? '')) ?: ((int)($x['row'] ?? 0) <=> (int)($y['row'] ?? 0)));
  return tx(function () use ($vs, $u, $dry) {
    $sum = ['vouchers' => 0, 'lines' => 0, 'debit' => 0.0, 'credit' => 0.0, 'duplicates' => [], 'new_numbers' => [], 'shared_seq' => [], 'months' => []];
    $pend = [];
    foreach ($vs as $v) {
      $dir = s($v['dir'] ?? '') === 'in' ? 'in' : 'out'; $d = datev(s($v['date'] ?? '')); if (!$d) throw new ApiError('Invalid date (row ' . ($v['row'] ?? '?') . ')');
      $ref = trim(s($v['ref'] ?? '')); if ($ref === '-') $ref = '';
      $lines = []; foreach ($v['lines'] as $l) { $ac = acct(s($l['account'])); $amt = round((float)$l['amount'], 2);
        if ($ac['code'] === ACC_PETTY || $amt <= 0) throw new ApiError('Invalid line (row ' . ($l['row'] ?? '?') . ')');
        $lines[] = ['desc' => trim(s($l['desc'] ?? '')), 'account' => $ac['code'], 'account_name' => $ac['name'], 'amount' => $amt, 'note' => trim(s($l['note'] ?? '')), 'src_row' => (int)($l['row'] ?? 0)]; }
      $v2 = ['dir' => $dir, 'date' => $d, 'ref' => $ref, 'lines' => $lines, 'dup' => !empty($v['dup'])];
      if ($ref === '') { $pend[] = $v2; continue; }
      if (!preg_match('/(\d{1,4})$/', $ref, $mm)) throw new ApiError('Cannot read the sequence of ' . $ref);
      $v2['n'] = (int)$mm[1]; $sum = pc_imp_one($v2, $u, $sum);
    }
    foreach ($pend as $v2) { $y = (int)substr($v2['date'], 0, 4); $m = (int)substr($v2['date'], 5, 2); $v2['n'] = pc_next($v2['dir'], $y, $m, true); $v2['ref'] = pc_number($v2['dir'], $m, $v2['n']); $sum['new_numbers'][] = $v2['ref'] . ' (' . $v2['date'] . ')'; $sum = pc_imp_one($v2, $u, $sum); }
    $o = jdec(setting_get('pc_opening') ?? 'null');
    $sum['opening_before'] = $o; setting_put('pc_opening', jenc(['date' => '2025-10-23', 'amount' => 0, 'by' => $u['username'], 'at' => now6(), 'note' => 'History imported from 0']));
    audit($u, 'doc', 'Petty cash history imported', $sum['vouchers'] . ' vouchers, ' . $sum['lines'] . ' lines');
    if ($dry) { db()->rollBack(); db()->beginTransaction(); }
    $sum['dry_run'] = $dry; return $sum;
  });
};
function pc_imp_one(array $v, array $u, array $sum): array {
  $dir = $v['dir']; $d = $v['date']; $y = (int)substr($d, 0, 4); $m = (int)substr($d, 5, 2); $n = $v['n']; $code = pc_code($dir);
  $tot = (float)array_sum(array_column($v['lines'], 'amount'));
  $doc = ['dir' => $dir, 'date' => $d, 'party' => '', 'contact_id' => null, 'lines' => $v['lines'], 'note' => '', 'bsi_withdrawal' => $dir === 'in' && in_array(ACC_BSI, array_column($v['lines'], 'account'), true), 'bsi_ref' => '',
    'files' => [], 'prepared_by' => 'Ratu', 'approved_by' => 'Andri', 'imported' => true, 'dup_legacy' => $v['dup'], 'posted_at' => now6(), 'posted_by' => 'import'];
  $doc['journal'] = pc_journal($doc);
  $base = pc_base($dir, $m, $n); while (one("SELECT id FROM siakun_docs WHERE doc_type='PCV' AND year=? AND base_no=?", [$y, $base])) $base += 2000000;
  $id = uuid4();
  q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,\'PCV\',?,?,0,?,?,?,\'\',NULL,\'Posted\',\'IDR\',?,NULL,?,NULL,?,?,?,?)',
    [$id, $y, $base, $y . sprintf('%02d', $m), $v['ref'], $d, $tot, jenc($doc), 'import', now6(), 'import', now6()]);
  $cn = 'PC' . $code . sprintf('%02d', $m);
  q('INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_no=GREATEST(last_no,VALUES(last_no))', [$cn, $y, $n]);
  $sum['vouchers']++; $sum['lines'] += count($v['lines']);
  foreach ($doc['journal'] as $j) { $sum['debit'] += $j['debit']; $sum['credit'] += $j['credit']; }
  if ($v['dup']) $sum['duplicates'][] = $v['ref'] . ' (' . $d . ')';
  $ym = substr($d, 0, 7); $sum['months'][$ym] = ($sum['months'][$ym] ?? 0) + ($dir === 'in' ? $tot : -$tot);
  return $sum;
}

// =====================================================================
//  DOCUMENT REGISTER — menggantikan Excel "Registrasi & Database Standar Penomoran Standar Dokumen AMS 2026".
//  Aturan nomor dari sheet MASTER. Satu nomor = satu kali (UNIQUE kind|tahun|urut). Nomor terbit tidak dipakai ulang.
// =====================================================================
const REG_STATUS = ['Draft', 'Terkirim', 'Disetujui', 'Selesai', 'Batal'];
// code, nama (persis MASTER), pola, nomor awal, reset, catatan, perlu kode surat, perlu bulan PO, dibuat di SiAkun
const REG_KINDS = [
  ['Q', 'Penawaran (SPH)', 'Q-{N}/AMS/{S}/{R}/{Y}', 101, 'Per tahun', 'Kode = inisial sales (mis. FH, RS) atau EM', 1, 0, 1],
  ['SO', 'Sales Order', 'SO-AMS-{YM}-{N}', 1000, 'Per tahun', '', 0, 0, 0],
  ['PO', 'Purchase Order', 'PO-AMS-{YM}-{N}', 1000, 'Per tahun', '', 0, 0, 1],
  ['PR', 'Purchase Requisition', 'PR-AMS-{YM}-{N}', 10000, 'Per tahun', '', 0, 0, 1],
  ['DO', 'Delivery Order', 'DO-AMS-{YM}-{N}', 1000, 'Per tahun', '', 0, 0, 1],
  ['SJ', 'Surat Jalan', '{N}.{MPO}/AMS/SJ/{R}/{Y}', 101, 'Per tahun', 'Wajib isi kolom Bulan Terima PO', 0, 1, 0],
  ['BAST', 'BAST', '{N}.{MPO}/AMS/BAST/{R}/{Y}', 101, 'Per tahun', 'Wajib isi kolom Bulan Terima PO', 0, 1, 0],
  ['INV', 'Invoice', 'AMS{YYMM}-INV{N}', 101, 'Per tahun', 'Ditulis tanpa spasi', 0, 0, 0],
  ['CUST', 'Customer No', 'CUST-{N}', 10000, 'Per tahun', '', 0, 0, 0],
  ['SU', 'Surat Umum', '{N3}/{S}/AMS/{R}/{Y}', 1, 'Per tahun (cek)', 'Surat kuasa, pernyataan, perjanjian EM, surat ke bank, dll. SATU counter untuk semua surat; Kode = jenis surat (tabel Kode Surat)', 1, 0, 0],
  ['PKWT', 'PKWT', '{N3}/PKWT/AMS/{R}/{Y}', 1, 'Per tahun (cek)', 'Kontrak karyawan, counter sendiri', 0, 0, 0],
  ['CI', 'Commercial Invoice', 'CI-AMS-{YM}-{N}', 1000, 'Per tahun', 'Dibuat dari Delivery Order di SiAkun (nomor ikut DO)', 0, 0, 1],
  ['PRF', 'Payment Receipt Form', '{YM}-AMS{N4}', 1, 'Per tahun', 'Cash & Bank SiAkun', 0, 0, 1],
  ['BPV', 'Bank Payment Voucher', 'BKAMS{YY}/{MM}/{N4}', 1, 'Per tahun', 'Cash & Bank SiAkun', 0, 0, 1],
];
const REG_CODES = [['SK', 'Surat Kuasa'], ['ADM', 'Surat administrasi (referensi, pernyataan)'], ['SPPKP', 'Surat Pernyataan Pengukuhan PKP'], ['SPP', 'Surat Pernyataan Belum Ada Pemasukan'],
  ['LKN', 'Laporan Keuangan Nihil'], ['SPUP', 'Surat Pernyataan Tidak Ada Utang Pajak'], ['BD', 'Surat dari Business Development'], ['DIR', 'Surat dari Direktur'],
  ['EM', 'Perjanjian Kerja Sama EM Partner'], ['SKB', 'Surat Kesepakatan Bersama'], ['REF', 'Surat Permohonan Referensi Bank'], ['SPNG', 'Surat Pengantar (proposal/penawaran)'], ['KLP', 'Klarifikasi Lingkup Pekerjaan']];
function ensure_reg_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (one("SHOW TABLES LIKE 'siakun_doc_register'") && setting_get('reg_backfill_v1') !== null) return; // tanpa DDL (DDL = commit otomatis)
  q('CREATE TABLE IF NOT EXISTS siakun_reg_kinds(code VARCHAR(12) PRIMARY KEY, name VARCHAR(100) NOT NULL, pattern VARCHAR(100) NOT NULL, start_no INT NOT NULL, reset_rule VARCHAR(40) NOT NULL, note TEXT NOT NULL, uses_code TINYINT(1) NOT NULL DEFAULT 0, needs_mpo TINYINT(1) NOT NULL DEFAULT 0, native TINYINT(1) NOT NULL DEFAULT 0, sort INT NOT NULL DEFAULT 0, UNIQUE KEY(name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  q('CREATE TABLE IF NOT EXISTS siakun_reg_codes(code VARCHAR(12) PRIMARY KEY, meaning VARCHAR(200) NOT NULL, sort INT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  q('CREATE TABLE IF NOT EXISTS siakun_doc_register(id CHAR(36) PRIMARY KEY, kind VARCHAR(12) NOT NULL, year INT NOT NULL, seq INT NOT NULL, month TINYINT NULL, doc_date DATE NULL, code VARCHAR(12) NOT NULL DEFAULT \'\', mpo TINYINT NULL,
    doc_no VARCHAR(150) NOT NULL, file_name VARCHAR(500) NOT NULL DEFAULT \'\', subject TEXT NOT NULL, party TEXT NOT NULL, pic VARCHAR(200) NOT NULL DEFAULT \'\', status VARCHAR(20) NOT NULL DEFAULT \'\',
    drive_link TEXT NOT NULL, note TEXT NOT NULL, source VARCHAR(10) NOT NULL, ref_table VARCHAR(12) NULL, ref_id CHAR(36) NULL, legacy_no VARCHAR(150) NULL, legacy_row INT NULL, dup_legacy TINYINT(1) NOT NULL DEFAULT 0,
    uniq_key VARCHAR(60) NULL, created_by VARCHAR(100) NULL, created_at DATETIME(6) NOT NULL, updated_by VARCHAR(100) NULL, updated_at DATETIME(6) NOT NULL,
    UNIQUE KEY reg_uq(uniq_key), KEY(kind,year,seq), KEY(ref_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  if ((int)val('SELECT COUNT(*) FROM siakun_reg_kinds') === 0) foreach (REG_KINDS as $i => $k) q('INSERT IGNORE INTO siakun_reg_kinds VALUES(?,?,?,?,?,?,?,?,?,?)', [$k[0], $k[1], $k[2], $k[3], $k[4], $k[5], $k[6], $k[7], $k[8], ($i + 1) * 10]);
  if ((int)val('SELECT COUNT(*) FROM siakun_reg_codes') === 0) foreach (REG_CODES as $i => $c) q('INSERT IGNORE INTO siakun_reg_codes(code,meaning,sort) VALUES(?,?,?)', [$c[0], $c[1], ($i + 1) * 10]);
  if (setting_get('reg_backfill_v1') === null) { reg_backfill(); setting_put('reg_backfill_v1', now6()); }
}
function reg_key(string $k, int $y, int $n): string { return $k . '|' . $y . '|' . $n; }
function reg_max(string $kind, int $y): ?int { $v = val('SELECT MAX(seq) FROM siakun_doc_register WHERE kind=? AND year=?', [$kind, $y]); return $v === null ? null : (int)$v; }
function roman_m(int $m): string { return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$m - 1] ?? ''; }
// Sama dengan rumus Excel kolom NOMOR DOKUMEN
function reg_format(string $pat, int $n, string $code, string $date, ?int $mpo): string {
  $y = (int)substr($date, 0, 4); $m = (int)substr($date, 5, 2);
  return strtr($pat, ['{N3}' => str_pad((string)$n, 3, '0', STR_PAD_LEFT), '{N}' => (string)$n, '{S}' => $code, '{R}' => roman_m($m), '{YM}' => $y . sprintf('%02d', $m), '{YYMM}' => substr((string)$y, 2) . sprintf('%02d', $m), '{Y}' => (string)$y, '{YY}' => substr((string)$y, 2), '{MM}' => sprintf('%02d', $m), '{N4}' => str_pad((string)$n, 4, '0', STR_PAD_LEFT), '{MPO}' => $mpo === null ? '{MPO}' : sprintf('%02d', (int)$mpo)]);
}
// Sama dengan rumus Excel kolom NAMA FILE
function reg_file(string $no, string $party, string $pic): string { return str_replace('/', '-', $no) . ($party !== '' ? '_' . $party : '') . ($pic !== '' ? ' (' . $pic . ')' : ''); }
function reg_issue(string $kind, int $y, int $seq, string $no, ?string $date, string $party, string $subject, string $refTable, string $refId, string $by, string $code = ''): void {
  ensure_reg_schema();
  $k = reg_key($kind, $y, $seq);
  if (one('SELECT id FROM siakun_doc_register WHERE uniq_key=?', [$k])) throw new ApiError('Number ' . $no . ' is already registered. Please try again.');
  q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,ref_table,ref_id,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,NULL,?,?,?,?,\'\',\'Draft\',\'\',\'\',\'siakun\',?,?,?,?,?,?,?)',
    [uuid4(), $kind, $y, $seq, $date ? (int)substr($date, 5, 2) : null, $date, $code, $no, reg_file($no, $party, ''), $subject, $party, $refTable, $refId, $k, $by, now6(), $by, now6()]);
}
function reg_backfill(): void {
  foreach (q('SELECT d.* FROM siakun_docs d WHERE d.doc_type<>\'PCV\' AND d.rev=(SELECT MIN(x.rev) FROM siakun_docs x WHERE x.doc_type=d.doc_type AND x.year=d.year AND x.base_no=d.base_no)')->fetchAll() as $r) {
    $k = reg_key($r['doc_type'], (int)$r['year'], (int)$r['base_no']); if (one('SELECT id FROM siakun_doc_register WHERE uniq_key=?', [$k])) continue;
    $dd = $r['doc_date'] ?: substr($r['created_at'], 0, 10);
    q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,ref_table,ref_id,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,\'\',NULL,?,?,\'\',?,\'\',\'\',\'\',\'\',\'siakun\',\'docs\',?,?,?,?,?,?)',
      [uuid4(), $r['doc_type'], (int)$r['year'], (int)$r['base_no'], (int)substr($dd, 5, 2), $dd, $r['number'], reg_file($r['number'], (string)$r['party'], ''), (string)$r['party'], $r['id'], $k, 'system', now6(), 'system', now6()]);
  }
  foreach (q('SELECT d.* FROM siakun_quotations d WHERE d.rev=(SELECT MIN(x.rev) FROM siakun_quotations x WHERE x.year=d.year AND x.base_no=d.base_no)')->fetchAll() as $r) {
    $k = reg_key('Q', (int)$r['year'], (int)$r['base_no']); if (one('SELECT id FROM siakun_doc_register WHERE uniq_key=?', [$k])) continue;
    q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,ref_table,ref_id,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,NULL,?,?,?,?,\'\',\'\',\'\',\'\',\'siakun\',\'quote\',?,?,?,?,?,?)',
      [uuid4(), 'Q', (int)$r['year'], (int)$r['base_no'], (int)substr($r['doc_date'], 5, 2), $r['doc_date'], $r['sales_code'], $r['number'], reg_file($r['number'], (string)$r['customer'], ''), (string)$r['subject'], (string)$r['customer'], $r['id'], $k, 'system', now6(), 'system', now6()]);
  }
}
// Draft dokumen SiAkun dihapus: nomornya tetap tercatat (Batal), tidak dipakai ulang
function reg_void(string $refId, string $num, string $by): void {
  ensure_reg_schema();
  q("UPDATE siakun_doc_register SET status='Batal', note=TRIM(CONCAT(note, IF(note='', '', ' | '), ?)), ref_id=NULL, updated_by=?, updated_at=? WHERE ref_id=?", ['Draft ' . $num . ' deleted in SiAkun; number not reused', $by, now6(), $refId]);
}
// status register untuk dokumen SiAkun mengikuti dokumennya (revisi terakhir)
function reg_live(array $r): array {
  if ($r['source'] !== 'siakun' || !$r['ref_id']) return $r;
  if ($r['ref_table'] === 'quote') {
    $base = one('SELECT year,base_no FROM siakun_quotations WHERE id=?', [$r['ref_id']]); if (!$base) return $r;
    $d = one('SELECT number,status,customer FROM siakun_quotations WHERE year=? AND base_no=? ORDER BY rev DESC LIMIT 1', [$base['year'], $base['base_no']]);
    $st = $d['status']; $r['status'] = in_array($st, ['Draft'], true) ? 'Draft' : (in_array($st, ['Menang', 'Won'], true) ? 'Disetujui' : (in_array($st, ['Batal', 'Cancelled'], true) ? 'Batal' : (in_array($st, ['Kalah', 'Lost'], true) ? 'Selesai' : 'Terkirim')));
    $r['live_no'] = $d['number']; $r['live_status'] = $st; if ($r['party'] === '') $r['party'] = $d['customer'];
  } elseif ($r['ref_table'] === 'letter') {
    $d = one("SELECT number,status FROM siakun_letters WHERE root_id=? AND number<>'' ORDER BY rev DESC LIMIT 1", [$r['ref_id']]); if (!$d) return $r;
    $r['status'] = $d['status'] === 'Cancelled' ? 'Batal' : ($d['status'] === 'Draft' ? 'Draft' : 'Selesai'); $r['live_no'] = $d['number']; $r['live_status'] = $d['status'];
  } else {
    $base = one('SELECT doc_type,year,base_no FROM siakun_docs WHERE id=?', [$r['ref_id']]); if (!$base) return $r;
    $d = one('SELECT number,status FROM siakun_docs WHERE doc_type=? AND year=? AND base_no=? ORDER BY rev DESC LIMIT 1', [$base['doc_type'], $base['year'], $base['base_no']]);
    $st = $d['status']; $r['status'] = $st === 'Draft' ? 'Draft' : (in_array($st, ['Cancelled', 'Reversed', 'Void'], true) ? 'Batal' : (in_array($st, ['Returned'], true) ? 'Terkirim' : 'Selesai'));
    $r['live_no'] = $d['number']; $r['live_status'] = $st;
  }
  return $r;
}
function reg_next(array $k, int $y): int {
  $c = $k['code']; $cands = [(int)$k['start_no'] - 1, reg_max($c, $y) ?? 0];
  if ($c === 'Q') { $cands[] = (int)(val("SELECT last_no FROM siakun_doc_counters WHERE doc_type='Q' AND year=?", [$y]) ?? 100); $cands[] = (int)(val('SELECT MAX(base_no) FROM siakun_quotations WHERE year=?', [$y]) ?? 0); }
  elseif (in_array($c, DOC_TYPES, true)) { $cands[] = (int)(val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=?', [$c, $y]) ?? DOC_START[$c]); $cands[] = (int)(val('SELECT MAX(base_no) FROM siakun_docs WHERE doc_type=? AND year=?', [$c, $y]) ?? 0); }
  else $cands[] = (int)(val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=?', ['R_' . $c, $y]) ?? 0);
  return max($cands) + 1;
}
function reg_row_out(array $r): array {
  $r = reg_live($r);
  return ['id' => $r['id'], 'kind' => $r['kind'], 'year' => (int)$r['year'], 'seq' => (int)$r['seq'], 'month' => $r['month'] === null ? null : (int)$r['month'], 'doc_date' => $r['doc_date'], 'code' => $r['code'], 'mpo' => $r['mpo'] === null ? null : (int)$r['mpo'],
    'doc_no' => $r['doc_no'], 'live_no' => $r['live_no'] ?? null, 'file_name' => $r['file_name'], 'subject' => $r['subject'], 'party' => $r['party'], 'pic' => $r['pic'], 'status' => $r['status'], 'live_status' => $r['live_status'] ?? null,
    'drive_link' => $r['drive_link'], 'note' => $r['note'], 'source' => $r['source'], 'ref_table' => $r['ref_table'], 'ref_id' => $r['ref_id'], 'legacy_no' => $r['legacy_no'], 'legacy_row' => $r['legacy_row'] === null ? null : (int)$r['legacy_row'],
    'dup_legacy' => (bool)$r['dup_legacy'], 'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])];
}
$FN['siakun_reg_list'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null); ensure_letter_schema(); ensure_reg_schema(); pc_ensure(); num_fina_v1(); $adm = is_admin_role($u); // HR dan kontrak: hanya Admin/Director
  $rows = array_values(array_filter(q('SELECT * FROM siakun_doc_register ORDER BY COALESCE(doc_date, CONCAT(year,\'-\',LPAD(COALESCE(month,1),2,\'0\'),\'-01\')) DESC, kind, seq DESC')->fetchAll(), fn($r) => lt_sees($u, $r)));
  $kinds = q('SELECT * FROM siakun_reg_kinds ORDER BY sort, name')->fetchAll(); $y = (int)substr(wib_today(), 0, 4);
  $sum = [];
  foreach ($kinds as $k) {
    if (!$adm && lt_private($k['code'], '')) continue; $k = reg_kind_y($k, $y); $mine = array_filter($rows, fn($r) => $r['kind'] === $k['code'] && (int)$r['year'] === $y);
    $last = $adm ? one('SELECT doc_no FROM siakun_doc_register WHERE kind=? AND year=? ORDER BY seq DESC, legacy_row DESC LIMIT 1', [$k['code'], $y]) : array_reduce($mine, fn($c, $r) => !$c || (int)$r['seq'] > (int)$c['seq'] ? $r : $c);
    $n = reg_next($k, $y);
    $sum[] = ['code' => $k['code'], 'name' => $k['name'], 'pattern' => $k['pattern'], 'start_no' => (int)$k['start_no'], 'reset' => $k['reset_rule'], 'note' => $k['note'], 'uses_code' => (bool)$k['uses_code'], 'needs_mpo' => (bool)$k['needs_mpo'], 'native' => (bool)$k['native'],
      'count' => count($mine), 'last_no' => $last['doc_no'] ?? null, 'next_seq' => $n,
      'next_no' => reg_format($k['pattern'], $n, $k['uses_code'] ? '{S}' : '', wib_today(), $k['needs_mpo'] ? null : 0)];
  }
  return ['year' => $y, 'kinds' => $sum, 'codes' => lt_codes_out($u), 'statuses' => REG_STATUS,
    'has_legacy' => (int)val("SELECT COUNT(*) FROM siakun_doc_register WHERE source='legacy' OR legacy_row IS NOT NULL") > 0,
    'rows' => array_map('reg_row_out', $rows)];
};
// Reserve Number: untuk dokumen di luar SiAkun. Aman walau 2 orang klik bersamaan (kunci baris counter + UNIQUE).
$FN['siakun_reg_reserve'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin']); ensure_letter_schema(); ensure_reg_schema(); // cadangan saja; dokumen biasa dibuat di Letters
  $p = $a['p_row'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $k = one('SELECT * FROM siakun_reg_kinds WHERE code=?', [s($p['kind'] ?? '')]); if (!$k) throw new ApiError('Choose a document type');
    if ((int)$k['native']) throw new ApiError($k['name'] . ' numbers are issued automatically when the document is created in SiAkun');
    $d = datev(s($p['doc_date'] ?? '')); if (!$d) throw new ApiError('Date is required'); $k = reg_kind_y($k, (int)substr($d, 0, 4));
    $code = strtoupper(trim(s($p['code'] ?? '')));
    if ((int)$k['uses_code']) { if ($code === '' || !one('SELECT code FROM siakun_reg_codes WHERE code=?', [$code])) throw new ApiError('Choose a letter code (Kode Surat)'); lt_code_ok($code, (int)substr($d, 0, 4)); } else $code = '';
    $mpo = null; if ((int)$k['needs_mpo']) { $mpo = (int)($p['mpo'] ?? 0); if ($mpo < 1 || $mpo > 12) throw new ApiError('Enter the PO receipt month (1–12)'); }
    $subj = trim(s($p['subject'] ?? '')); if ($subj === '') throw new ApiError('Subject is required');
    $party = trim(s($p['party'] ?? '')); $pic = trim(s($p['pic'] ?? ''));
    $st = s($p['status'] ?? 'Draft'); if (!in_array($st, REG_STATUS, true)) $st = 'Draft';
    $y = (int)substr($d, 0, 4); $cn = 'R_' . $k['code'];
    q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?)', [$cn, $y, 0]);
    val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$cn, $y]);
    $n = reg_next($k, $y);
    q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, $cn, $y]);
    $no = reg_format($k['pattern'], $n, $code, $d, $mpo); $file = reg_file($no, $party, $pic); $id = uuid4();
    q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'reserve\',?,?,?,?,?)',
      [$id, $k['code'], $y, $n, (int)substr($d, 5, 2), $d, $code, $mpo, $no, $file, $subj, $party, $pic, $st, trim(s($p['drive_link'] ?? '')), trim(s($p['note'] ?? '')), reg_key($k['code'], $y, $n), $u['username'], now6(), $u['username'], now6()]);
    audit($u, 'register', 'Number reserved', $no);
    return reg_row_out(one('SELECT * FROM siakun_doc_register WHERE id=?', [$id]));
  });
};
// Dokumen lama yang terbit di luar SiAkun: nomor aslinya dicatat, counter tidak berubah. Nomor dobel hanya masuk setelah dikonfirmasi dan ditandai.
$FN['siakun_reg_add'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin']); ensure_letter_schema(); ensure_reg_schema(); $p = $a['p_row'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $k = one('SELECT * FROM siakun_reg_kinds WHERE code=? AND native=0', [s($p['kind'] ?? '')]); if (!$k) throw new ApiError('Choose a document type'); $no = strtoupper(trim(s($p['doc_no'] ?? ''))); $subj = trim(s($p['subject'] ?? '')); if ($subj === '') throw new ApiError('Subject is required'); if (preg_match('~/(\d{4})$~', $no, $yy)) $k = reg_kind_y($k, (int)$yy[1]);
    $rx = '~^' . strtr(preg_quote($k['pattern'], '~'), ['\\{N3\\}' => '(?<n>\\d{3,})', '\\{N\\}' => '(?<n>\\d+)', '\\{S\\}' => '(?<s>[A-Z0-9]+)', '\\{R\\}' => '(?<r>[IVX]+)', '\\{YM\\}' => '(?<y>\\d{4})(?<m>\\d{2})', '\\{YYMM\\}' => '(?<yy>\\d{2})(?<m>\\d{2})', '\\{Y\\}' => '(?<y>\\d{4})', '\\{MPO\\}' => '(?<o>\\d{2})']) . '$~';
    if (!preg_match($rx, $no, $m)) throw new ApiError('The number does not follow the pattern ' . $k['pattern']); $n = (int)$m['n']; $d = datev(s($p['doc_date'] ?? '')); $y = (int)($m['y'] ?? 0) ?: (isset($m['yy']) ? 2000 + (int)$m['yy'] : (int)substr((string)$d, 0, 4)); if ($y < 2000) throw new ApiError('Date is required'); if ($d && (int)substr($d, 0, 4) !== $y) throw new ApiError('The date and the year in the number are different');
    $mo = isset($m['m']) ? (int)$m['m'] : 0; if (isset($m['r'])) for ($i = 1; $i <= 12; $i++) if (roman_m($i) === $m['r']) $mo = $i; if (!$mo && $d) $mo = (int)substr($d, 5, 2);
    $code = $m['s'] ?? ''; if ((int)$k['uses_code'] && !one('SELECT code FROM siakun_reg_codes WHERE code=?', [$code])) throw new ApiError('Letter code ' . $code . ' is not in the list'); $st = s($p['status'] ?? ''); if (!in_array($st, REG_STATUS, true)) throw new ApiError('Invalid status');
    val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', ['R_' . $k['code'], $y]); if ($n < 1 || $n >= ($nx = reg_next($k, $y))) throw new ApiError('Only numbers that were already issued can be added (below ' . ($nx ?? 1) . ')');
    $same = q('SELECT id,doc_no FROM siakun_doc_register WHERE kind=? AND year=? AND seq=? FOR UPDATE', [$k['code'], $y, $n])->fetchAll(); foreach ($same as $x) if (strcasecmp($x['doc_no'], $no) === 0) throw new ApiError($no . ' is already in the list'); if ($same && empty($p['dup_ok'])) return ['dup' => array_column($same, 'doc_no')];
    if ($same) q('UPDATE siakun_doc_register SET dup_legacy=1, uniq_key=NULL WHERE kind=? AND year=? AND seq=?', [$k['code'], $y, $n]); $party = trim(s($p['party'] ?? '')); $id = uuid4();
    q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,dup_legacy,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,\'\',?,\'\',?,\'manual\',?,?,?,?,?,?)',
      [$id, $k['code'], $y, $n, $mo ?: null, $d, $code, isset($m['o']) ? (int)$m['o'] : null, $no, reg_file($no, $party, ''), $subj, $party, $st, trim(s($p['note'] ?? '')), $same ? 1 : 0, $same ? null : reg_key($k['code'], $y, $n), $u['username'], now6(), $u['username'], now6()]);
    audit($u, 'register', 'Existing document added', $no . ($same ? ' (duplicate number)' : '')); return reg_row_out(one('SELECT * FROM siakun_doc_register WHERE id=?', [$id]));
  });
};
// Edit / Batal (Admin/Director). Nomor tidak bisa diubah; nomor Batal tetap tercatat.
$FN['siakun_reg_update'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); ensure_reg_schema();
  $p = $a['p_row'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $r = one('SELECT * FROM siakun_doc_register WHERE id=? FOR UPDATE', [s($p['id'] ?? '')]); if (!$r) throw new ApiError('Register row not found');
    $link = trim(s($p['drive_link'] ?? $r['drive_link'])); $note = trim(s($p['note'] ?? $r['note']));
    if ($r['source'] === 'siakun') {
      q('UPDATE siakun_doc_register SET drive_link=?, note=?, pic=?, updated_by=?, updated_at=? WHERE id=?', [$link, $note, trim(s($p['pic'] ?? $r['pic'])), $u['username'], now6(), $r['id']]);
    } else {
      $st = s($p['status'] ?? $r['status']); if ($st !== '' && !in_array($st, REG_STATUS, true)) throw new ApiError('Invalid status');
      $party = trim(s($p['party'] ?? $r['party'])); $pic = trim(s($p['pic'] ?? $r['pic']));
      $file = in_array($r['source'], ['reserve', 'manual'], true) ? reg_file($r['doc_no'], $party, $pic) : $r['file_name'];
      q('UPDATE siakun_doc_register SET subject=?, party=?, pic=?, status=?, drive_link=?, note=?, file_name=?, updated_by=?, updated_at=? WHERE id=?',
        [trim(s($p['subject'] ?? $r['subject'])), $party, $pic, $st, $link, $note, $file, $u['username'], now6(), $r['id']]);
    }
    audit($u, 'register', 'Register updated', $r['doc_no']);
    return reg_row_out(one('SELECT * FROM siakun_doc_register WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_reg_kind_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); ensure_reg_schema();
  $p = $a['p_kind'] ?? [];
  $code = strtoupper(trim(s($p['code'] ?? ''))); $name = trim(s($p['name'] ?? '')); $pat = trim(s($p['pattern'] ?? ''));
  if (!preg_match('/^[A-Z0-9]{2,10}$/', $code)) throw new ApiError('Code: 2–10 letters/numbers');
  if ($name === '' || $pat === '' || strpos($pat, '{N') === false) throw new ApiError('Name and number pattern (with {N} or {N3}) are required');
  if (one('SELECT code FROM siakun_reg_kinds WHERE code=? OR name=?', [$code, $name])) throw new ApiError('This document type already exists');
  q('INSERT INTO siakun_reg_kinds VALUES(?,?,?,?,?,?,?,?,0,?)', [$code, $name, $pat, max(0, (int)($p['start_no'] ?? 1)), trim(s($p['reset'] ?? 'Per tahun')) ?: 'Per tahun', trim(s($p['note'] ?? '')),
    strpos($pat, '{S}') !== false ? 1 : 0, strpos($pat, '{MPO}') !== false ? 1 : 0, (int)val('SELECT COALESCE(MAX(sort),0)+10 FROM siakun_reg_kinds')]);
  audit($u, 'register', 'Document type added', $code . ' ' . $name . ' ' . $pat);
  return true;
};
// Import sheet REGISTER (sekali). Baris apa adanya; nomor dobel ditandai "Duplicate (legacy)", tidak diubah.
$FN['siakun_reg_import'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']); ensure_reg_schema();
  $rows = $a['p_rows'] ?? []; if (!is_array($rows) || !$rows) throw new ApiError('No rows');
  return tx(function () use ($rows, $u) {
    if ((int)val("SELECT COUNT(*) FROM siakun_doc_register WHERE legacy_row IS NOT NULL") > 0) throw new ApiError('The Excel register has already been imported');
    $kinds = []; foreach (q('SELECT code,name FROM siakun_reg_kinds')->fetchAll() as $k) $kinds[$k['name']] = $k['code'];
    $res = ['inserted' => 0, 'merged' => 0, 'duplicates' => [], 'errors' => []];
    foreach ($rows as $i => $x) {
      $kn = trim(s($x['kind'] ?? '')); $kind = $kinds[$kn] ?? null;
      if (!$kind) { $res['errors'][] = 'Row ' . ($x['row'] ?? $i) . ': unknown type "' . $kn . '"'; continue; }
      $seq = (int)($x['seq'] ?? 0); $y = (int)($x['year'] ?? 0); $no = trim(s($x['doc_no'] ?? ''));
      if ($seq <= 0 || $y <= 0 || $no === '') { $res['errors'][] = 'Row ' . ($x['row'] ?? $i) . ': missing number'; continue; }
      $d = datev(s($x['doc_date'] ?? '')); $m = (int)($x['month'] ?? 0) ?: ($d ? (int)substr($d, 5, 2) : null);
      $f = ['doc_date' => $d, 'month' => $m, 'code' => trim(s($x['code'] ?? '')), 'subject' => trim(s($x['subject'] ?? '')), 'party' => trim(s($x['party'] ?? '')), 'pic' => trim(s($x['pic'] ?? '')),
        'file' => trim(s($x['file_name'] ?? '')), 'status' => trim(s($x['status'] ?? '')), 'link' => trim(s($x['drive_link'] ?? '')), 'note' => trim(s($x['note'] ?? '')), 'row' => (int)($x['row'] ?? 0)];
      $mpo = in_array($kind, ['SJ', 'BAST'], true) && preg_match('/^\d+\.(\d{2})\//', $no, $mm) ? (int)$mm[1] : null;
      $same = q('SELECT * FROM siakun_doc_register WHERE kind=? AND year=? AND seq=? FOR UPDATE', [$kind, $y, $seq])->fetchAll();
      $tp = $kind === 'Q' ? 'Q' : $kind;
      $match = null; foreach ($same as $s0) if ($s0['source'] === 'siakun' && $s0['legacy_row'] === null && (strcasecmp($s0['doc_no'], $no) === 0 || strcasecmp($tp . '-' . $seq, $no) === 0)) $match = $s0;
      if ($match) {
        q('UPDATE siakun_doc_register SET legacy_no=?, legacy_row=?, subject=IF(subject=\'\', ?, subject), party=IF(party=\'\', ?, party), pic=?, drive_link=?, note=?, file_name=IF(?<>\'\', ?, file_name), updated_by=?, updated_at=? WHERE id=?',
          [$no, $f['row'], $f['subject'], $f['party'], $f['pic'], $f['link'], $f['note'], $f['file'], $f['file'], $u['username'], now6(), $match['id']]);
        $res['merged']++; continue;
      }
      $dup = count($same) > 0 || ($kind === 'SU' && $y === 2026 && $seq === 13); // 013: PKS Wiejan juga bernomor 013 (arahan Ratu)
      if ($dup) { q('UPDATE siakun_doc_register SET dup_legacy=1, uniq_key=NULL WHERE kind=? AND year=? AND seq=?', [$kind, $y, $seq]); $res['duplicates'][] = $no; }
      q('INSERT INTO siakun_doc_register(id,kind,year,seq,month,doc_date,code,mpo,doc_no,file_name,subject,party,pic,status,drive_link,note,source,legacy_no,legacy_row,dup_legacy,uniq_key,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'legacy\',?,?,?,?,?,?,?,?)',
        [uuid4(), $kind, $y, $seq, $m, $d, $f['code'], $mpo, $no, $f['file'], $f['subject'], $f['party'], $f['pic'], $f['status'], $f['link'], $f['note'], $no, $f['row'], $dup ? 1 : 0, $dup ? null : reg_key($kind, $y, $seq), $u['username'], now6(), $u['username'], now6()]);
      $res['inserted']++;
    }
    if ($res['errors']) throw new ApiError('Import stopped, nothing saved: ' . implode('; ', array_slice($res['errors'], 0, 5)));
    audit($u, 'register', 'Excel register imported', $res['inserted'] . ' rows, ' . $res['merged'] . ' merged, duplicates: ' . implode(', ', $res['duplicates']));
    return $res;
  });
};

// =====================================================================
//  DOCUMENTS (kode lama: letters) — dokumen bernomor AMS selain Quotation/PR/PO/DO/CI/PRF/BPV (aturan Ratu 26 Des 2026)
//  Draft tanpa nomor, cetakan bertanda DRAFT. Finalize = nomor dari counter Document Register (sama dengan Reserve Number), tanda DRAFT hilang, dokumen terkunci.
//  Sesudah Finalize hanya lewat Rev (versi asli tetap ada). Batal = CANCELLED, tidak pernah dihapus.
//  Template disimpan di database (tidak di repo); hanya Admin/Director yang mengubah.
// =====================================================================
const LT_PRIVATE = ['PKWT', 'SU:SKB', 'SU:EM', 'SU:PKS', 'SU:MOU', 'SU:NDA', 'SU:ADD']; // kontrak: hanya Admin/Director yang membuat dan melihat
const LT_HR = 'HR'; // semua kode di bagian ini juga hanya untuk Admin/Director
const LT_SEC = ['General', 'Legal', 'Bank & Tax', 'HR', 'Sales & Project'];
const LT_27 = [ // daftar kode mulai 1 Januari 2027: kode => [English, Indonesia, bagian, penjelasan]
  'SK' => ['Decree Letter', 'Surat Keputusan', 'General', 'Official decision by the Director'], 'PER' => ['Company Regulation', 'Surat Peraturan', 'General', 'Company rules that apply to employees'], 'SE' => ['Circular Letter', 'Surat Edaran', 'General', 'Information or instructions for many people'], 'ST' => ['Letter of Assignment', 'Surat Tugas', 'General', 'Assigns a person to do a task'], 'SPPD' => ['Business Travel Order', 'Surat Perintah Perjalanan Dinas', 'General', 'Sends an employee on a business trip'], 'MEMO' => ['Internal Memo', 'Memo Internal', 'General', 'Short message inside the company'], 'PENG' => ['Announcement', 'Surat Pengumuman', 'General', 'Tells everyone about an event or a change'], 'SPNG' => ['Cover Letter', 'Surat Pengantar', 'General', 'Goes with a proposal, offer or documents'], 'SPM' => ['Request Letter', 'Surat Permohonan', 'General', 'Asks another party for something'], 'SPB' => ['Notice Letter', 'Surat Pemberitahuan', 'General', 'Informs another party about something'], 'SPN' => ['Statement Letter', 'Surat Pernyataan', 'General', 'States that something is true'], 'UND' => ['Invitation Letter', 'Surat Undangan', 'General', 'Invites someone to a meeting or event'], 'SBL' => ['Reply Letter', 'Surat Balasan', 'General', 'Answers a letter that AMS received'], 'SKET' => ['Certificate Letter', 'Surat Keterangan', 'General', 'Certifies facts about a person or company'], 'SREK' => ['Recommendation Letter', 'Surat Rekomendasi', 'General', 'Recommends a person or company'], 'KLR' => ['Clarification Letter', 'Surat Klarifikasi', 'General', 'Explains or corrects a point'], 'DIR' => ['Letter from the Director', 'Surat dari Direktur', 'General', 'General letter sent by the Director'], 'BD' => ['Business Development Letter', 'Surat Business Development', 'General', 'Partnership and business introductions'],
  'SKU' => ['Power of Attorney', 'Surat Kuasa', 'Legal', 'Lets a person act for AMS'], 'PKS' => ['Cooperation Agreement', 'Perjanjian Kerja Sama', 'Legal', 'Agreement with a partner or subcontractor'], 'MOU' => ['Memorandum of Understanding', 'Nota Kesepahaman', 'Legal', 'First understanding before an agreement'], 'NDA' => ['Non-Disclosure Agreement', 'Perjanjian Kerahasiaan', 'Legal', 'Keeps shared information confidential'], 'ADD' => ['Addendum', 'Addendum / Perubahan Perjanjian', 'Legal', 'Changes an existing agreement'], 'SKB' => ['Mutual Agreement', 'Surat Kesepakatan Bersama', 'Legal', 'Both parties agree on one matter'], 'SOM' => ['Legal Warning', 'Somasi', 'Legal', 'Formal demand to fulfil an obligation'], 'BA' => ['Official Report', 'Berita Acara', 'Legal', 'Records an event or result, signed by both parties'],
  'REF' => ['Bank Reference Request', 'Surat Permohonan Referensi Bank', 'Bank & Tax', 'Asks the bank for a reference letter'], 'SPPKP' => ['Statement for VAT Registration (PKP)', 'Surat Pernyataan Pengukuhan PKP', 'Bank & Tax', 'For the tax office, VAT registration'], 'SPP' => ['Statement of No Income Yet', 'Surat Pernyataan Belum Ada Pemasukan', 'Bank & Tax', 'For the tax office, no income so far'], 'LKN' => ['Nil Financial Report', 'Laporan Keuangan Nihil', 'Bank & Tax', 'For the tax office, simple nil report'], 'SPUP' => ['Statement of No Tax Debt', 'Surat Pernyataan Tidak Ada Utang Pajak', 'Bank & Tax', 'For the tax office, no unpaid tax'],
  'OL' => ['Offering Letter', 'Surat Penawaran Kerja', 'HR', 'Offers a job to a candidate'], 'PKWTT' => ['Permanent Employment Contract', 'Perjanjian Kerja Waktu Tidak Tertentu', 'HR', 'Contract for a permanent employee'], 'SKKR' => ['Certificate of Employment', 'Surat Keterangan Kerja / Paklaring', 'HR', 'For an employee who has left AMS'], 'SPR' => ['Warning Letter', 'Surat Peringatan', 'HR', 'Write level 1, 2 or 3 in the title'], 'MUT' => ['Transfer Letter', 'Surat Mutasi', 'HR', 'Moves an employee to another position'], 'PROM' => ['Promotion Letter', 'Surat Promosi', 'HR', 'Gives an employee a higher position'], 'PHK' => ['Termination Letter', 'Surat Pemutusan Hubungan Kerja', 'HR', 'Ends an employment relationship'], 'SC' => ['Leave Letter', 'Surat Cuti', 'HR', 'Approves leave for an employee'], 'SPL' => ['Overtime Order', 'Surat Perintah Lembur', 'HR', 'Assigns employees to work overtime'], 'EM' => ['EM Partner Agreement', 'Perjanjian Kerja Sama EM Partner', 'HR', 'Agreement with an Exclusive Marketing partner'],
  'SPK' => ['Work Order', 'Surat Perintah Kerja', 'Sales & Project', 'Orders work from a subcontractor'], 'SPMK' => ['Notice to Proceed', 'Surat Perintah Mulai Kerja', 'Sales & Project', 'Confirms that work may start'], 'LOI' => ['Letter of Intent', 'Letter of Intent', 'Sales & Project', 'States the intention to work together'], 'LOA' => ['Letter of Award', 'Surat Penunjukan', 'Sales & Project', 'Appoints the chosen vendor or contractor'], 'BAPP' => ['Work Progress Report', 'Berita Acara Progres Pekerjaan', 'Sales & Project', 'Progress checked and signed by both parties'], 'TGR' => ['Warning to Subcontractor', 'Surat Teguran', 'Sales & Project', 'Asks a subcontractor to correct the work'], 'SIK' => ['Site Work Permit', 'Surat Izin Kerja', 'Sales & Project', 'Permission to work at the site'], 'SDK' => ['Letter of Support', 'Surat Dukungan', 'Sales & Project', 'Supports a partner in a tender'],
];
const LT_CODES = ['SK' => ['Power of Attorney', 'General'], 'ADM' => ['Administrative Letter', 'General'], 'DIR' => ['Letter from the Director', 'General'], 'BD' => ['Business Development Letter', 'General'], 'SPNG' => ['Cover Letter (Proposal)', 'General'], 'KLP' => ['Scope of Work Clarification', 'General'], 'REF' => ['Bank Reference Request', 'Bank'],
  'SPPKP' => ['Statement for VAT Registration (PKP)', 'Tax'], 'SPP' => ['Statement of No Income Yet', 'Tax'], 'LKN' => ['Nil Financial Report', 'Tax'], 'SPUP' => ['Statement of No Tax Debt', 'Tax'], 'EM' => ['EM Partner Agreement', LT_HR], 'SKB' => ['Mutual Agreement', LT_HR], 'PKS' => ['Subcontract Agreement', LT_HR]];
function ensure_letter_schema(): void {
  static $done = false; if ($done) return; $done = true; if (setting_get('letters_v6') !== null) return; ensure_reg_schema();
  val("SELECT GET_LOCK('siakun_letters',60)"); // dua permintaan bersamaan: cukup satu yang menjalankan
  try { if (setting_get('letters_v1') === null) letter_schema_v1(); if (setting_get('letters_v2') === null) letter_schema_v2(); if (setting_get('letters_v3') === null) letter_schema_v3(); if (setting_get('letters_v4') === null) letter_schema_v4(); if (setting_get('letters_v5') === null) letter_schema_v5(); letter_schema_v6(); } finally { val("SELECT RELEASE_LOCK('siakun_letters')"); }
}
function letter_schema_v2(): void {
  // kode surat: nama Inggris, grup, aktif/nonaktif
  q("ALTER TABLE siakun_reg_codes ADD COLUMN IF NOT EXISTS name_en VARCHAR(150) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS grp VARCHAR(40) NOT NULL DEFAULT 'Other', ADD COLUMN IF NOT EXISTS active TINYINT(1) NOT NULL DEFAULT 1");
  foreach (LT_CODES as $c => [$n, $g]) q('UPDATE siakun_reg_codes SET name_en=?, grp=? WHERE code=?', [$n, $g, $c]); q("UPDATE siakun_reg_codes SET name_en=meaning WHERE name_en=''");
  q("UPDATE siakun_letter_tpl SET data=JSON_SET(data,'\$.grp','Bank') WHERE kind='SU' AND code='ADM' AND name='Bank Account Opening Letter'");
  setting_put('letters_v2', now6());
}
// Daftar kode mulai 2027. Kode lama tidak dihapus: berlaku sampai 2026, nama dan bagian lamanya disimpan (old_name, old_grp).
function letter_schema_v3(): void {
  q("ALTER TABLE siakun_reg_codes ADD COLUMN IF NOT EXISTS descr VARCHAR(200) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS y_from INT NULL, ADD COLUMN IF NOT EXISTS y_to INT NULL, ADD COLUMN IF NOT EXISTS old_name VARCHAR(150) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS old_grp VARCHAR(40) NOT NULL DEFAULT ''");
  q('ALTER TABLE siakun_letter_tpl ADD COLUMN IF NOT EXISTS y_from INT NULL, ADD COLUMN IF NOT EXISTS y_to INT NULL');
  tx(function () {
    foreach (['Bank' => 'Bank & Tax', 'Tax' => 'Bank & Tax', 'Contract & HR' => 'HR', 'Other' => 'General'] as $o => $n) { q('UPDATE siakun_reg_codes SET grp=? WHERE grp=?', [$n, $o]); q("UPDATE siakun_letter_tpl SET data=JSON_SET(data,'\$.grp',?) WHERE JSON_VALUE(data,'\$.grp')=?", [$n, $o]); }
    q("UPDATE siakun_letter_tpl SET y_to=2026 WHERE kind='SU' AND code='SK'"); $i = 0;
    foreach (LT_27 as $c => [$n, $m, $g, $d]) { $i += 10; $o = one('SELECT * FROM siakun_reg_codes WHERE code=?', [$c]);
      if (!$o) { q('INSERT INTO siakun_reg_codes(code,meaning,sort,name_en,grp,active,descr,y_from) VALUES(?,?,?,?,?,1,?,2027)', [$c, $m, $i, $n, $g, $d]); continue; }
      $on = $c === 'SK' ? 'Power of Attorney (2026)' : ($o['name_en'] !== $n ? $o['name_en'] : ''); $og = $c === 'SK' ? 'Legal' : '';
      q('UPDATE siakun_reg_codes SET meaning=?, sort=?, name_en=?, grp=?, descr=?, old_name=?, old_grp=? WHERE code=?', [$m, $i, $n, $g, $d, $on, $og, $c]); }
    q("UPDATE siakun_reg_codes SET y_to=2026, sort=9000 WHERE code IN ('ADM','KLP','SP1')"); q("UPDATE siakun_reg_codes SET grp='HR' WHERE code='SP1'"); // SP1 = surat peringatan karyawan
    foreach (q('SELECT * FROM siakun_letter_tpl WHERE kind=\'SU\' AND code IN (\'SK\',\'ADM\',\'KLP\') ORDER BY sort')->fetchAll() as $t) { // template lama yang tetap dipakai, dengan kode baru
      $to = ['SK' => 'SKU', 'KLP' => 'KLR'][$t['code']] ?? ($t['name'] === 'Bank Account Opening Letter' ? 'SPM' : 'SPN');
      q('INSERT INTO siakun_letter_tpl(id,kind,code,lang,name,active,sort,data,updated_by,updated_at,y_from) VALUES(?,?,?,?,?,?,?,?,?,?,2027)', [uuid4(), 'SU', $to, $t['lang'], $t['name'], $t['active'], $t['sort'], $t['data'], 'system', now6()]); }
    $k = (int)val('SELECT COALESCE(MAX(sort),0) FROM siakun_letter_tpl'); $sg = []; foreach (['en', 'id'] as $g) $sg[$g] = jdec((string)(val("SELECT data FROM siakun_letter_tpl WHERE kind='SU' AND lang=? AND code IN ('SPNG','DIR','REF') ORDER BY sort LIMIT 1", [$g]) ?? '{}'))['signs'][0] ?? [];
    foreach (json_decode(lt_tpl_27(), true, 512, JSON_THROW_ON_ERROR) as [$c, $lang, $lay, $subj, $title, $lb, $person, $body]) {
      $x = [['label' => $lb[0], 'name' => $sg[$lang]['name'] ?? '', 'title' => $sg[$lang]['title'] ?? '', 'org' => 'PT Andrika Mitra Solusi']]; if (isset($lb[1])) $x[] = ['label' => $lb[1], 'auto' => 1];
      $dt = lt_data(['layout' => $lay, 'title' => $title, 'person' => $person, 'body' => $body, 'signs' => $x]) + ['subject' => $subj, 'grp' => ''];
      q('INSERT INTO siakun_letter_tpl(id,kind,code,lang,name,active,sort,data,updated_by,updated_at,y_from) VALUES(?,?,?,?,?,1,?,?,?,?,2027)', [uuid4(), 'SU', $c, $lang, LT_27[$c][0], $k += 10, jenc($dt), 'system', now6()]); }
    setting_put('letters_v3', now6());
  });
}
// Sekali jalan (permintaan Ratu 26 Des 2026): hapus surat uji 023/SP1 yang tidak pernah dikirim beserta kode SP1. Hanya untuk data uji ini; salinannya disimpan di audit log.
function letter_schema_v4(): void {
  tx(function () {
    if (setting_get('letters_v4') !== null) return; $no = '023/SP1/AMS/XII/2026'; $l = one("SELECT * FROM siakun_letters WHERE number=? AND code='SP1' AND status='Cancelled' AND rev=0 FOR UPDATE", [$no]);
    if ($l && !one('SELECT id FROM siakun_letters WHERE root_id=? AND id<>?', [$l['id'], $l['id']])) {
      $g = q("SELECT * FROM siakun_doc_register WHERE ref_table='letter' AND ref_id=? AND doc_no=?", [$l['id'], $no])->fetchAll(); $c = one("SELECT * FROM siakun_reg_codes WHERE code='SP1'"); $u = ['username' => 'system', 'name' => 'System (requested by Ratu)', 'role' => 'Admin'];
      audit($u, 'letter', 'Test letter archive', jenc(['letter' => $l, 'register' => $g, 'code' => $c])); q('DELETE FROM siakun_letters WHERE id=?', [$l['id']]); foreach ($g as $x) q('DELETE FROM siakun_doc_register WHERE id=?', [$x['id']]);
      audit($u, 'letter', 'Test letter deleted', $no . ' · ' . $l['subject'] . ' · numbering test, never sent, requested by Ratu 26 Dec 2026');
      $m = reg_max('SU', 2026) ?? 0; if ($m === 22) { q("UPDATE siakun_doc_counters SET last_no=22 WHERE doc_type='R_SU' AND year=2026 AND last_no=23"); audit($u, 'register', 'Counter restored', 'General letters 2026: next number 023 again'); }
      if (!lt_code_used('SP1')) { q("DELETE FROM siakun_reg_codes WHERE code='SP1'"); audit($u, 'register', 'Letter code deleted', 'SP1 · only used by the test letter ' . $no); }
    }
    setting_put('letters_v4', now6());
  });
}
// Keputusan Ratu 26 Des 2026: surat klarifikasi cukup satu, KLR yang umum, berlaku mulai sekarang. KLP dinonaktifkan (tidak dihapus).
function letter_schema_v5(): void {
  tx(function () {
    if (setting_get('letters_v5') !== null) return; q("UPDATE siakun_reg_codes SET y_from=NULL WHERE code='KLR'"); q("UPDATE siakun_letter_tpl SET y_from=NULL WHERE code='KLR'"); q("UPDATE siakun_letter_tpl SET active=0 WHERE code='KLR' AND name='Scope of Work Clarification'"); q("UPDATE siakun_reg_codes SET active=0 WHERE code='KLP'");
    audit(['username' => 'system', 'name' => 'System (requested by Ratu)', 'role' => 'Admin'], 'register', 'Letter code changed', 'KLR active now, KLP inactive'); setting_put('letters_v5', now6());
  });
}
// Sekali jalan (permintaan Ratu 26 Des 2026): hapus draft uji 023/KLR yang dibatalkan dan tidak pernah Final. Nomor kembali hanya kalau belum ada nomor sesudahnya.
function letter_schema_v6(): void {
  tx(function () {
    if (setting_get('letters_v6') !== null) return; $no = '023/KLR/AMS/XII/2026'; $u = ['username' => 'system', 'name' => 'System (requested by Ratu)', 'role' => 'Admin']; $l = one("SELECT * FROM siakun_letters WHERE number=? AND status='Cancelled' AND rev=0 FOR UPDATE", [$no]);
    if ($l && empty(jdec($l['data'])['final']) && !one('SELECT id FROM siakun_letters WHERE root_id=? AND id<>?', [$l['id'], $l['id']])) {
      $g = q("SELECT * FROM siakun_doc_register WHERE ref_table='letter' AND ref_id=? AND doc_no=?", [$l['id'], $no])->fetchAll(); audit($u, 'letter', 'Test letter archive', jenc(['letter' => $l, 'register' => $g]));
      q('DELETE FROM siakun_letters WHERE id=?', [$l['id']]); foreach ($g as $x) q('DELETE FROM siakun_doc_register WHERE id=?', [$x['id']]); audit($u, 'letter', 'Test letter deleted', $no . ' · cancelled draft, never finalized, requested by Ratu 26 Dec 2026');
      if ((reg_max('SU', 2026) ?? 0) === 22) { q("UPDATE siakun_doc_counters SET last_no=22 WHERE doc_type='R_SU' AND year=2026 AND last_no=23"); audit($u, 'register', 'Counter restored', 'General letters 2026: next number 023 again'); }
    }
    setting_put('letters_v6', now6());
  });
}
// Template sederhana untuk kode baru 2027 (teks umum; sesudah masuk database diubah lewat Templates)
function lt_tpl_27(): string { return <<<'TPL'
[
["SK","en","title","Decree Letter","DECREE OF THE DIRECTOR\nPT Andrika Mitra Solusi",["Issued by,"],0,"<p>Concerning: <span class=\"tk\" data-k=\"Matter decided\" data-t=\"text\"></span></p><p>The Director of PT Andrika Mitra Solusi,</p><p><b>Considering</b> that <span class=\"tk\" data-k=\"Reason for the decision\" data-t=\"long\"></span>;</p><p><b>HAS DECIDED</b></p><ol><li><span class=\"tk\" data-k=\"First decision\" data-t=\"long\"></span>.</li><li>This Decree takes effect on <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>.</li><li>If an error is found in this Decree, it will be corrected as necessary.</li></ol>"],
["SK","id","title","Surat Keputusan","SURAT KEPUTUSAN DIREKTUR\nPT Andrika Mitra Solusi",["Ditetapkan oleh,"],0,"<p>Tentang: <span class=\"tk\" data-k=\"Matter decided\" data-t=\"text\"></span></p><p>Direktur PT Andrika Mitra Solusi,</p><p><b>Menimbang</b> bahwa <span class=\"tk\" data-k=\"Reason for the decision\" data-t=\"long\"></span>;</p><p><b>MEMUTUSKAN</b></p><ol><li><span class=\"tk\" data-k=\"First decision\" data-t=\"long\"></span>.</li><li>Surat Keputusan ini berlaku sejak <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>.</li><li>Apabila terdapat kekeliruan dalam Surat Keputusan ini, akan dilakukan perbaikan sebagaimana mestinya.</li></ol>"],
["PER","en","title","Company Regulation","COMPANY REGULATION\nPT Andrika Mitra Solusi",["Issued by,"],0,"<p>Concerning: <span class=\"tk\" data-k=\"Matter regulated\" data-t=\"text\"></span></p><h3>Purpose</h3><p>This regulation is made to <span class=\"tk\" data-k=\"Purpose\" data-t=\"long\"></span>.</p><h3>Scope</h3><p>This regulation applies to <span class=\"tk\" data-k=\"Who it applies to\" data-t=\"text\"></span>.</p><h3>Rules</h3><ol><li><span class=\"tk\" data-k=\"First rule\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second rule\" data-t=\"long\"></span>.</li></ol><h3>Effective Date</h3><p>This regulation takes effect on <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span> and remains in force until it is replaced or withdrawn.</p>"],
["PER","id","title","Peraturan Perusahaan","PERATURAN PERUSAHAAN\nPT Andrika Mitra Solusi",["Ditetapkan oleh,"],0,"<p>Tentang: <span class=\"tk\" data-k=\"Matter regulated\" data-t=\"text\"></span></p><h3>Tujuan</h3><p>Peraturan ini dibuat untuk <span class=\"tk\" data-k=\"Purpose\" data-t=\"long\"></span>.</p><h3>Ruang Lingkup</h3><p>Peraturan ini berlaku bagi <span class=\"tk\" data-k=\"Who it applies to\" data-t=\"text\"></span>.</p><h3>Ketentuan</h3><ol><li><span class=\"tk\" data-k=\"First rule\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second rule\" data-t=\"long\"></span>.</li></ol><h3>Masa Berlaku</h3><p>Peraturan ini berlaku sejak <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span> sampai dengan diganti atau dicabut.</p>"],
["SE","en","title","Circular Letter","CIRCULAR LETTER",["Issued by,"],0,"<p>To: <span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></p><p>Concerning: <span class=\"tk\" data-k=\"Matter\" data-t=\"text\"></span></p><p>In connection with <span class=\"tk\" data-k=\"Background\" data-t=\"long\"></span>, we hereby inform the following:</p><ol><li><span class=\"tk\" data-k=\"First point\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second point\" data-t=\"long\"></span>.</li></ol><p>This circular takes effect on <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>. Please carry it out accordingly.</p>"],
["SE","id","title","Surat Edaran","SURAT EDARAN",["Dikeluarkan oleh,"],0,"<p>Kepada: <span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></p><p>Perihal: <span class=\"tk\" data-k=\"Matter\" data-t=\"text\"></span></p><p>Sehubungan dengan <span class=\"tk\" data-k=\"Background\" data-t=\"long\"></span>, bersama ini kami sampaikan hal-hal berikut:</p><ol><li><span class=\"tk\" data-k=\"First point\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second point\" data-t=\"long\"></span>.</li></ol><p>Surat edaran ini berlaku sejak <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>. Mohon untuk dilaksanakan sebagaimana mestinya.</p>"],
["ST","en","title","Letter of Assignment","LETTER OF ASSIGNMENT",["Assigned by,"],1,"<p>The undersigned, on behalf of PT Andrika Mitra Solusi, hereby assigns:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>to carry out the following assignment:</p><table class=\"kv\"><tr><td>Task</td><td><span class=\"tk\" data-k=\"Task\" data-t=\"long\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Start date</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>End date</td><td><span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr></table><p>The assigned person shall carry out this task responsibly and report the result when it is completed.</p>"],
["ST","id","title","Surat Tugas","SURAT TUGAS",["Pemberi tugas,"],1,"<p>Yang bertanda tangan di bawah ini, atas nama PT Andrika Mitra Solusi, menugaskan:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>untuk melaksanakan tugas berikut:</p><table class=\"kv\"><tr><td>Tugas</td><td><span class=\"tk\" data-k=\"Task\" data-t=\"long\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Tanggal mulai</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Tanggal selesai</td><td><span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr></table><p>Penerima tugas agar melaksanakan tugas ini dengan penuh tanggung jawab dan melaporkan hasilnya setelah selesai.</p>"],
["SPPD","en","title","Business Travel Order","BUSINESS TRAVEL ORDER",["Approved by,","Traveler,"],1,"<p>The following person is assigned to travel on company business:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr><tr><td>Purpose</td><td><span class=\"tk\" data-k=\"Purpose of travel\" data-t=\"long\"></span></td></tr><tr><td>Destination</td><td><span class=\"tk\" data-k=\"Destination\" data-t=\"text\"></span></td></tr><tr><td>Departure date</td><td><span class=\"tk\" data-k=\"Departure date\" data-t=\"date\"></span></td></tr><tr><td>Return date</td><td><span class=\"tk\" data-k=\"Return date\" data-t=\"date\"></span></td></tr><tr><td>Transport</td><td><span class=\"tk\" data-k=\"Transport\" data-t=\"text\"></span></td></tr><tr><td>Cash advance</td><td><span class=\"tk\" data-k=\"Cash advance\" data-t=\"money\"></span></td></tr></table><p>Travel expenses are reported with complete receipts after the traveler returns.</p>"],
["SPPD","id","title","Surat Perintah Perjalanan Dinas","SURAT PERINTAH PERJALANAN DINAS",["Disetujui oleh,","Yang bertugas,"],1,"<p>Dengan ini ditugaskan untuk melaksanakan perjalanan dinas:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr><tr><td>Keperluan</td><td><span class=\"tk\" data-k=\"Purpose of travel\" data-t=\"long\"></span></td></tr><tr><td>Tujuan</td><td><span class=\"tk\" data-k=\"Destination\" data-t=\"text\"></span></td></tr><tr><td>Tanggal berangkat</td><td><span class=\"tk\" data-k=\"Departure date\" data-t=\"date\"></span></td></tr><tr><td>Tanggal kembali</td><td><span class=\"tk\" data-k=\"Return date\" data-t=\"date\"></span></td></tr><tr><td>Transportasi</td><td><span class=\"tk\" data-k=\"Transport\" data-t=\"text\"></span></td></tr><tr><td>Uang muka</td><td><span class=\"tk\" data-k=\"Cash advance\" data-t=\"money\"></span></td></tr></table><p>Biaya perjalanan dipertanggungjawabkan dengan bukti lengkap setelah kembali dari perjalanan dinas.</p>"],
["MEMO","en","title","Internal Memo","INTERNAL MEMO",["From,"],0,"<table class=\"kv\"><tr><td>To</td><td><span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></td></tr><tr><td>From</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Date</td><td><span class=\"tk\" data-k=\"@date\"></span></td></tr><tr><td>Subject</td><td><span class=\"tk\" data-k=\"@subject\"></span></td></tr></table><p><span class=\"tk\" data-k=\"Message\" data-t=\"long\"></span></p><p>Please follow this up by <span class=\"tk\" data-k=\"Follow up by\" data-t=\"date\"></span>. Thank you.</p>"],
["MEMO","id","title","Memo Internal","MEMO INTERNAL",["Dari,"],0,"<table class=\"kv\"><tr><td>Kepada</td><td><span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></td></tr><tr><td>Dari</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Tanggal</td><td><span class=\"tk\" data-k=\"@date\"></span></td></tr><tr><td>Perihal</td><td><span class=\"tk\" data-k=\"@subject\"></span></td></tr></table><p><span class=\"tk\" data-k=\"Message\" data-t=\"long\"></span></p><p>Mohon ditindaklanjuti paling lambat <span class=\"tk\" data-k=\"Follow up by\" data-t=\"date\"></span>. Terima kasih.</p>"],
["PENG","en","title","Announcement","ANNOUNCEMENT",["Issued by,"],0,"<p>To: <span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></p><p>We hereby announce that <span class=\"tk\" data-k=\"Announcement\" data-t=\"long\"></span>.</p><table class=\"kv\"><tr><td>Date</td><td><span class=\"tk\" data-k=\"Event or effective date\" data-t=\"date\"></span></td></tr><tr><td>Place</td><td><span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span></td></tr></table><p>For further information, please contact <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p>"],
["PENG","id","title","Pengumuman","PENGUMUMAN",["Dikeluarkan oleh,"],0,"<p>Kepada: <span class=\"tk\" data-k=\"Addressed to\" data-t=\"text\"></span></p><p>Dengan ini diumumkan bahwa <span class=\"tk\" data-k=\"Announcement\" data-t=\"long\"></span>.</p><table class=\"kv\"><tr><td>Tanggal</td><td><span class=\"tk\" data-k=\"Event or effective date\" data-t=\"date\"></span></td></tr><tr><td>Tempat</td><td><span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span></td></tr></table><p>Untuk informasi lebih lanjut, silakan menghubungi <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p>"],
["SPM","en","letter","Request Letter","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>In connection with <span class=\"tk\" data-k=\"Background\" data-t=\"text\"></span>, we would like to request <span class=\"tk\" data-k=\"What is requested\" data-t=\"long\"></span>.</p><p>We would be grateful if this request could be fulfilled by <span class=\"tk\" data-k=\"Needed by\" data-t=\"date\"></span>. For further information, please contact <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Thank you for your attention and cooperation.</p>"],
["SPM","id","letter","Surat Permohonan","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Sehubungan dengan <span class=\"tk\" data-k=\"Background\" data-t=\"text\"></span>, bersama ini kami mengajukan permohonan <span class=\"tk\" data-k=\"What is requested\" data-t=\"long\"></span>.</p><p>Kami berharap permohonan ini dapat dipenuhi paling lambat <span class=\"tk\" data-k=\"Needed by\" data-t=\"date\"></span>. Untuk informasi lebih lanjut, silakan menghubungi <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["SPB","en","letter","Notice Letter","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>We would like to inform you that <span class=\"tk\" data-k=\"Information\" data-t=\"long\"></span>.</p><p>This takes effect on <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>. If you have any questions, please contact <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Thank you for your attention and cooperation.</p>"],
["SPB","id","letter","Surat Pemberitahuan","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Bersama ini kami memberitahukan bahwa <span class=\"tk\" data-k=\"Information\" data-t=\"long\"></span>.</p><p>Hal tersebut berlaku mulai <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>. Apabila ada pertanyaan, silakan menghubungi <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["UND","en","letter","Invitation","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>We would like to invite you to attend <span class=\"tk\" data-k=\"Event\" data-t=\"text\"></span>, which will be held on:</p><table class=\"kv\"><tr><td>Date</td><td><span class=\"tk\" data-k=\"Event date\" data-t=\"date\"></span></td></tr><tr><td>Time</td><td><span class=\"tk\" data-k=\"Time\" data-t=\"text\"></span></td></tr><tr><td>Place</td><td><span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span></td></tr><tr><td>Agenda</td><td><span class=\"tk\" data-k=\"Agenda\" data-t=\"long\"></span></td></tr></table><p>Please confirm your attendance to <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Thank you for your attention and cooperation.</p>"],
["UND","id","letter","Undangan","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Bersama ini kami mengundang Bapak/Ibu untuk menghadiri <span class=\"tk\" data-k=\"Event\" data-t=\"text\"></span> yang akan dilaksanakan pada:</p><table class=\"kv\"><tr><td>Tanggal</td><td><span class=\"tk\" data-k=\"Event date\" data-t=\"date\"></span></td></tr><tr><td>Waktu</td><td><span class=\"tk\" data-k=\"Time\" data-t=\"text\"></span></td></tr><tr><td>Tempat</td><td><span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span></td></tr><tr><td>Agenda</td><td><span class=\"tk\" data-k=\"Agenda\" data-t=\"long\"></span></td></tr></table><p>Mohon konfirmasi kehadiran kepada <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["SBL","en","letter","Reply to Your Letter","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to your letter No. <span class=\"tk\" data-k=\"Their letter No.\" data-t=\"text\"></span> dated <span class=\"tk\" data-k=\"Their letter date\" data-t=\"date\"></span> regarding <span class=\"tk\" data-k=\"Their letter subject\" data-t=\"text\"></span>, we would like to convey the following:</p><p><span class=\"tk\" data-k=\"Reply\" data-t=\"long\"></span></p><p>Thank you for your attention and cooperation.</p>"],
["SBL","id","letter","Balasan Surat","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Menanggapi surat Bapak/Ibu No. <span class=\"tk\" data-k=\"Their letter No.\" data-t=\"text\"></span> tanggal <span class=\"tk\" data-k=\"Their letter date\" data-t=\"date\"></span> perihal <span class=\"tk\" data-k=\"Their letter subject\" data-t=\"text\"></span>, bersama ini kami sampaikan hal berikut:</p><p><span class=\"tk\" data-k=\"Reply\" data-t=\"long\"></span></p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["SKET","en","title","Certificate Letter","CERTIFICATE LETTER",["Issued by,"],1,"<p>The undersigned:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr></table><p>hereby certifies that:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p><span class=\"tk\" data-k=\"Information certified\" data-t=\"long\"></span>.</p><p>This letter is made truthfully, to be used for <span class=\"tk\" data-k=\"Purpose\" data-t=\"text\"></span>.</p>"],
["SKET","id","title","Surat Keterangan","SURAT KETERANGAN",["Dikeluarkan oleh,"],1,"<p>Yang bertanda tangan di bawah ini:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr></table><p>dengan ini menerangkan bahwa:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p><span class=\"tk\" data-k=\"Information certified\" data-t=\"long\"></span>.</p><p>Demikian surat keterangan ini dibuat dengan sebenarnya untuk keperluan <span class=\"tk\" data-k=\"Purpose\" data-t=\"text\"></span>.</p>"],
["SREK","en","title","Recommendation Letter","RECOMMENDATION LETTER",["Issued by,"],1,"<p>The undersigned:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr></table><p>hereby recommends:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position / relation to AMS</td><td><span class=\"tk\" data-k=\"Position or relation to AMS\" data-t=\"text\"></span></td></tr></table><p>for <span class=\"tk\" data-k=\"Recommended for\" data-t=\"text\"></span>. This recommendation is based on <span class=\"tk\" data-k=\"Reason for the recommendation\" data-t=\"long\"></span>.</p><p>This letter is made truthfully, to be used as necessary.</p>"],
["SREK","id","title","Surat Rekomendasi","SURAT REKOMENDASI",["Dikeluarkan oleh,"],1,"<p>Yang bertanda tangan di bawah ini:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr></table><p>dengan ini memberikan rekomendasi kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan / hubungan dengan AMS</td><td><span class=\"tk\" data-k=\"Position or relation to AMS\" data-t=\"text\"></span></td></tr></table><p>untuk <span class=\"tk\" data-k=\"Recommended for\" data-t=\"text\"></span>. Rekomendasi ini diberikan atas dasar <span class=\"tk\" data-k=\"Reason for the recommendation\" data-t=\"long\"></span>.</p><p>Demikian surat rekomendasi ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya.</p>"],
["KLR","en","letter","Clarification","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to <span class=\"tk\" data-k=\"Reference document\" data-t=\"text\"></span> regarding <span class=\"tk\" data-k=\"Matter to clarify\" data-t=\"text\"></span>, we would like to clarify the following:</p><ol><li><span class=\"tk\" data-k=\"First clarification\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second clarification\" data-t=\"long\"></span>.</li></ol><p>We kindly ask for your confirmation, so that both parties have the same understanding.</p><p>Thank you for your attention and cooperation.</p>"],
["KLR","id","letter","Klarifikasi","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada <span class=\"tk\" data-k=\"Reference document\" data-t=\"text\"></span> mengenai <span class=\"tk\" data-k=\"Matter to clarify\" data-t=\"text\"></span>, bersama ini kami menyampaikan klarifikasi sebagai berikut:</p><ol><li><span class=\"tk\" data-k=\"First clarification\" data-t=\"long\"></span>.</li><li><span class=\"tk\" data-k=\"Second clarification\" data-t=\"long\"></span>.</li></ol><p>Kami mohon konfirmasi Bapak/Ibu, agar kedua pihak memiliki pemahaman yang sama.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["MOU","en","title","Memorandum of Understanding","MEMORANDUM OF UNDERSTANDING",["FIRST PARTY,","SECOND PARTY,"],0,"<p>This document is made between:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>hereinafter referred to as the <b>FIRST PARTY</b>; and</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>hereinafter referred to as the <b>SECOND PARTY</b>.</p><p>Both parties agree to the following understanding:</p><h3>Purpose</h3><p>Both parties intend to cooperate in <span class=\"tk\" data-k=\"Field of cooperation\" data-t=\"long\"></span>.</p><h3>Scope</h3><p>The scope of this cooperation covers <span class=\"tk\" data-k=\"Scope\" data-t=\"long\"></span>.</p><h3>Period</h3><p>This Memorandum is valid from <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> to <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span> and may be extended in writing.</p><h3>Follow-up</h3><p>The details of each work are set out in a separate agreement. Each party bears its own costs until that agreement is signed.</p><h3>Confidentiality</h3><p>Each party keeps the information received from the other party confidential.</p><p>Made in 2 (two) copies with equal legal force, one for each party.</p>"],
["MOU","id","title","Nota Kesepahaman","NOTA KESEPAHAMAN",["PIHAK PERTAMA,","PIHAK KEDUA,"],0,"<p>Dokumen ini dibuat antara:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK PERTAMA</b>; dan</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK KEDUA</b>.</p><p>Kedua pihak menyepakati hal-hal berikut:</p><h3>Maksud dan Tujuan</h3><p>Kedua pihak bermaksud bekerja sama dalam bidang <span class=\"tk\" data-k=\"Field of cooperation\" data-t=\"long\"></span>.</p><h3>Ruang Lingkup</h3><p>Ruang lingkup kerja sama ini meliputi <span class=\"tk\" data-k=\"Scope\" data-t=\"long\"></span>.</p><h3>Jangka Waktu</h3><p>Nota Kesepahaman ini berlaku sejak <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> sampai dengan <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span> dan dapat diperpanjang secara tertulis.</p><h3>Tindak Lanjut</h3><p>Rincian setiap pekerjaan diatur dalam perjanjian tersendiri. Masing-masing pihak menanggung biayanya sendiri sampai perjanjian tersebut ditandatangani.</p><h3>Kerahasiaan</h3><p>Masing-masing pihak menjaga kerahasiaan informasi yang diterima dari pihak lainnya.</p><p>Dibuat dalam 2 (dua) rangkap yang mempunyai kekuatan hukum yang sama, masing-masing pihak menerima satu rangkap.</p>"],
["NDA","en","title","Non-Disclosure Agreement","NON-DISCLOSURE AGREEMENT",["FIRST PARTY,","SECOND PARTY,"],0,"<p>This document is made between:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>hereinafter referred to as the <b>FIRST PARTY</b>; and</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>hereinafter referred to as the <b>SECOND PARTY</b>.</p><p>Both parties agree to the following terms:</p><h3>Confidential Information</h3><p>Confidential information means all data, documents, prices, drawings and other information given by one party to the other for <span class=\"tk\" data-k=\"Purpose\" data-t=\"long\"></span>.</p><h3>Obligations</h3><ol><li>The receiving party uses the confidential information only for the purpose above.</li><li>The receiving party does not share it with any other party without written consent.</li><li>The receiving party returns or destroys it when requested in writing.</li></ol><h3>Exceptions</h3><p>These obligations do not apply to information that is already public or that must be disclosed by law.</p><h3>Period</h3><p>This Agreement is valid from <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> to <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span>. The duty of confidentiality continues for <span class=\"tk\" data-k=\"Years of confidentiality after the end\" data-t=\"int\"></span> years after it ends.</p><h3>Disputes</h3><p>Disputes are settled amicably first. If no agreement is reached, they are settled at <span class=\"tk\" data-k=\"Court or arbitration\" data-t=\"text\"></span>.</p><p>Made in 2 (two) copies with equal legal force, one for each party.</p>"],
["NDA","id","title","Perjanjian Kerahasiaan","PERJANJIAN KERAHASIAAN",["PIHAK PERTAMA,","PIHAK KEDUA,"],0,"<p>Dokumen ini dibuat antara:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK PERTAMA</b>; dan</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK KEDUA</b>.</p><p>Kedua pihak menyepakati ketentuan berikut:</p><h3>Informasi Rahasia</h3><p>Informasi rahasia adalah seluruh data, dokumen, harga, gambar, dan informasi lain yang diberikan oleh satu pihak kepada pihak lainnya untuk keperluan <span class=\"tk\" data-k=\"Purpose\" data-t=\"long\"></span>.</p><h3>Kewajiban</h3><ol><li>Pihak penerima menggunakan informasi rahasia hanya untuk keperluan tersebut.</li><li>Pihak penerima tidak memberikannya kepada pihak lain tanpa persetujuan tertulis.</li><li>Pihak penerima mengembalikan atau memusnahkannya apabila diminta secara tertulis.</li></ol><h3>Pengecualian</h3><p>Kewajiban ini tidak berlaku untuk informasi yang sudah menjadi milik umum atau yang wajib dibuka menurut hukum.</p><h3>Jangka Waktu</h3><p>Perjanjian ini berlaku sejak <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> sampai dengan <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span>. Kewajiban menjaga kerahasiaan tetap berlaku selama <span class=\"tk\" data-k=\"Years of confidentiality after the end\" data-t=\"int\"></span> tahun setelah perjanjian berakhir.</p><h3>Perselisihan</h3><p>Perselisihan diselesaikan terlebih dahulu secara musyawarah. Apabila tidak tercapai kesepakatan, diselesaikan melalui <span class=\"tk\" data-k=\"Court or arbitration\" data-t=\"text\"></span>.</p><p>Dibuat dalam 2 (dua) rangkap yang mempunyai kekuatan hukum yang sama, masing-masing pihak menerima satu rangkap.</p>"],
["ADD","en","title","Addendum","ADDENDUM",["FIRST PARTY,","SECOND PARTY,"],0,"<p>This document is made between:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>hereinafter referred to as the <b>FIRST PARTY</b>; and</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>hereinafter referred to as the <b>SECOND PARTY</b>.</p><p>Both parties agree to amend Agreement No. <span class=\"tk\" data-k=\"Original agreement No.\" data-t=\"text\"></span> dated <span class=\"tk\" data-k=\"Original agreement date\" data-t=\"date\"></span> as follows:</p><h3>Changes</h3><table class=\"kv\"><tr><td>Clause</td><td><span class=\"tk\" data-k=\"Clause changed\" data-t=\"text\"></span></td></tr><tr><td>Original</td><td><span class=\"tk\" data-k=\"Original wording\" data-t=\"long\"></span></td></tr><tr><td>Changed to</td><td><span class=\"tk\" data-k=\"New wording\" data-t=\"long\"></span></td></tr></table><h3>Other Terms</h3><p>All other terms of the original agreement remain valid. This Addendum is an inseparable part of it and takes effect on <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>.</p><p>Made in 2 (two) copies with equal legal force, one for each party.</p>"],
["ADD","id","title","Addendum","ADDENDUM",["PIHAK PERTAMA,","PIHAK KEDUA,"],0,"<p>Dokumen ini dibuat antara:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK PERTAMA</b>; dan</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK KEDUA</b>.</p><p>Kedua pihak sepakat mengubah Perjanjian No. <span class=\"tk\" data-k=\"Original agreement No.\" data-t=\"text\"></span> tanggal <span class=\"tk\" data-k=\"Original agreement date\" data-t=\"date\"></span> sebagai berikut:</p><h3>Perubahan</h3><table class=\"kv\"><tr><td>Pasal</td><td><span class=\"tk\" data-k=\"Clause changed\" data-t=\"text\"></span></td></tr><tr><td>Semula</td><td><span class=\"tk\" data-k=\"Original wording\" data-t=\"long\"></span></td></tr><tr><td>Menjadi</td><td><span class=\"tk\" data-k=\"New wording\" data-t=\"long\"></span></td></tr></table><h3>Ketentuan Lain</h3><p>Ketentuan lain dalam perjanjian awal tetap berlaku. Addendum ini merupakan bagian yang tidak terpisahkan dari perjanjian tersebut dan berlaku sejak <span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span>.</p><p>Dibuat dalam 2 (dua) rangkap yang mempunyai kekuatan hukum yang sama, masing-masing pihak menerima satu rangkap.</p>"],
["SOM","en","letter","Legal Warning","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to <span class=\"tk\" data-k=\"Agreement or PO No.\" data-t=\"text\"></span> dated <span class=\"tk\" data-k=\"Agreement date\" data-t=\"date\"></span>, we note that until the date of this letter you have not fulfilled the following obligation:</p><p><span class=\"tk\" data-k=\"Obligation not fulfilled\" data-t=\"long\"></span></p><p>We hereby request that you fulfil this obligation by <span class=\"tk\" data-k=\"Deadline\" data-t=\"date\"></span>.</p><p>If it is not fulfilled by that date, we will take further steps in accordance with the agreement and the applicable law.</p><p>We remain open to settling this matter amicably. Please contact <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p>"],
["SOM","id","letter","Somasi","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada <span class=\"tk\" data-k=\"Agreement or PO No.\" data-t=\"text\"></span> tanggal <span class=\"tk\" data-k=\"Agreement date\" data-t=\"date\"></span>, sampai dengan tanggal surat ini Bapak/Ibu belum memenuhi kewajiban berikut:</p><p><span class=\"tk\" data-k=\"Obligation not fulfilled\" data-t=\"long\"></span></p><p>Dengan ini kami meminta agar kewajiban tersebut dipenuhi paling lambat <span class=\"tk\" data-k=\"Deadline\" data-t=\"date\"></span>.</p><p>Apabila sampai tanggal tersebut kewajiban belum dipenuhi, kami akan menempuh langkah selanjutnya sesuai perjanjian dan ketentuan hukum yang berlaku.</p><p>Kami tetap terbuka untuk penyelesaian secara musyawarah. Silakan menghubungi <span class=\"tk\" data-k=\"Contact person\" data-t=\"text\"></span>.</p>"],
["BA","en","title","Official Report","OFFICIAL REPORT",["FIRST PARTY,","SECOND PARTY,"],0,"<p>On <span class=\"tk\" data-k=\"@day\"></span>, <span class=\"tk\" data-k=\"@date\"></span>, at <span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span>, the undersigned:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr></table><p>hereinafter referred to as the <b>FIRST PARTY</b>; and</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr></table><p>hereinafter referred to as the <b>SECOND PARTY</b>, state the following:</p><p><span class=\"tk\" data-k=\"Event or result\" data-t=\"long\"></span></p><p>This Official Report is made truthfully in 2 (two) copies, one for each party.</p>"],
["BA","id","title","Berita Acara","BERITA ACARA",["PIHAK PERTAMA,","PIHAK KEDUA,"],0,"<p>Pada hari <span class=\"tk\" data-k=\"@day\"></span>, tanggal <span class=\"tk\" data-k=\"@date\"></span>, bertempat di <span class=\"tk\" data-k=\"Place\" data-t=\"text\"></span>, yang bertanda tangan di bawah ini:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr></table><p>selanjutnya disebut <b>PIHAK PERTAMA</b>; dan</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK KEDUA</b>, menyatakan hal berikut:</p><p><span class=\"tk\" data-k=\"Event or result\" data-t=\"long\"></span></p><p>Demikian Berita Acara ini dibuat dengan sebenarnya dalam 2 (dua) rangkap, masing-masing pihak menerima satu rangkap.</p>"],
["OL","en","title","Offering Letter","OFFERING LETTER",["Yours sincerely,","Accepted by,"],1,"<p>Dear <span class=\"tk\" data-k=\"@name\"></span>,</p><p>We are pleased to offer you a position at PT Andrika Mitra Solusi with the following terms:</p><table class=\"kv\"><tr><td>Position</td><td><span class=\"tk\" data-k=\"Position offered\" data-t=\"text\"></span></td></tr><tr><td>Employment status</td><td><span class=\"tk\" data-k=\"Employment status\" data-t=\"text\"></span></td></tr><tr><td>Start date</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Work location</td><td><span class=\"tk\" data-k=\"Work location\" data-t=\"text\"></span></td></tr><tr><td>Monthly salary</td><td><span class=\"tk\" data-k=\"Monthly salary\" data-t=\"money\"></span></td></tr><tr><td>Allowances and benefits</td><td><span class=\"tk\" data-k=\"Allowances and benefits\" data-t=\"long\"></span></td></tr></table><p>Please sign and return this letter by <span class=\"tk\" data-k=\"Reply by\" data-t=\"date\"></span> if you accept this offer. The complete terms will be set out in the employment contract.</p>"],
["OL","id","title","Surat Penawaran Kerja","SURAT PENAWARAN KERJA",["Hormat kami,","Diterima oleh,"],1,"<p>Yth. <span class=\"tk\" data-k=\"@name\"></span>,</p><p>Dengan senang hati kami menawarkan posisi di PT Andrika Mitra Solusi dengan ketentuan berikut:</p><table class=\"kv\"><tr><td>Posisi</td><td><span class=\"tk\" data-k=\"Position offered\" data-t=\"text\"></span></td></tr><tr><td>Status kerja</td><td><span class=\"tk\" data-k=\"Employment status\" data-t=\"text\"></span></td></tr><tr><td>Tanggal mulai</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Lokasi kerja</td><td><span class=\"tk\" data-k=\"Work location\" data-t=\"text\"></span></td></tr><tr><td>Gaji per bulan</td><td><span class=\"tk\" data-k=\"Monthly salary\" data-t=\"money\"></span></td></tr><tr><td>Tunjangan dan fasilitas</td><td><span class=\"tk\" data-k=\"Allowances and benefits\" data-t=\"long\"></span></td></tr></table><p>Apabila menerima penawaran ini, mohon menandatangani dan mengembalikan surat ini paling lambat <span class=\"tk\" data-k=\"Reply by\" data-t=\"date\"></span>. Ketentuan lengkap akan diatur dalam perjanjian kerja.</p>"],
["PKWTT","en","title","Permanent Employment Contract","PERMANENT EMPLOYMENT CONTRACT\n(PKWTT)",["FIRST PARTY,","SECOND PARTY,"],1,"<p>This contract is made between:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>hereinafter referred to as the <b>FIRST PARTY</b>; and</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>hereinafter referred to as the <b>SECOND PARTY</b>.</p><h3>Position and Duties</h3><p>The SECOND PARTY is employed as a permanent employee in the position of <span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span>, starting on <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span>, with the duties given by the FIRST PARTY for that position.</p><h3>Probation</h3><p><span class=\"tk\" data-k=\"Probation terms (or none)\" data-t=\"long\"></span>.</p><h3>Working Hours and Location</h3><p>Working hours are <span class=\"tk\" data-k=\"Working days and hours\" data-t=\"text\"></span>, at <span class=\"tk\" data-k=\"Work location\" data-t=\"text\"></span>.</p><h3>Salary and Benefits</h3><p>The monthly salary is <span class=\"tk\" data-k=\"Monthly salary\" data-t=\"money\"></span>, paid on date <span class=\"tk\" data-k=\"Payment date each month\" data-t=\"int\"></span> of each month. Other benefits: <span class=\"tk\" data-k=\"Allowances and benefits\" data-t=\"long\"></span>. Taxes and social security follow the applicable regulations.</p><h3>Obligations</h3><ol><li>Both parties comply with the company regulations and the applicable manpower law.</li><li>The SECOND PARTY keeps the company's information confidential, during and after employment.</li></ol><h3>Termination</h3><p>Termination of employment follows the applicable manpower law.</p><h3>Disputes</h3><p>Disputes are settled amicably first, then through the procedure in the applicable manpower law.</p><p>Made in 2 (two) copies with equal legal force, one for each party.</p>"],
["PKWTT","id","title","Perjanjian Kerja Waktu Tidak Tertentu","PERJANJIAN KERJA WAKTU TIDAK TERTENTU\n(PKWTT)",["PIHAK PERTAMA,","PIHAK KEDUA,"],1,"<p>Perjanjian ini dibuat antara:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@ams_address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK PERTAMA</b>; dan</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>selanjutnya disebut <b>PIHAK KEDUA</b>.</p><h3>Jabatan dan Tugas</h3><p>PIHAK KEDUA dipekerjakan sebagai karyawan tetap dengan jabatan <span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span>, terhitung sejak <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span>, dengan tugas yang diberikan oleh PIHAK PERTAMA untuk jabatan tersebut.</p><h3>Masa Percobaan</h3><p><span class=\"tk\" data-k=\"Probation terms (or none)\" data-t=\"long\"></span>.</p><h3>Waktu dan Tempat Kerja</h3><p>Waktu kerja adalah <span class=\"tk\" data-k=\"Working days and hours\" data-t=\"text\"></span>, bertempat di <span class=\"tk\" data-k=\"Work location\" data-t=\"text\"></span>.</p><h3>Gaji dan Fasilitas</h3><p>Gaji per bulan sebesar <span class=\"tk\" data-k=\"Monthly salary\" data-t=\"money\"></span>, dibayarkan setiap tanggal <span class=\"tk\" data-k=\"Payment date each month\" data-t=\"int\"></span>. Fasilitas lain: <span class=\"tk\" data-k=\"Allowances and benefits\" data-t=\"long\"></span>. Pajak dan jaminan sosial mengikuti peraturan yang berlaku.</p><h3>Kewajiban</h3><ol><li>Kedua pihak mematuhi peraturan perusahaan dan ketentuan ketenagakerjaan yang berlaku.</li><li>PIHAK KEDUA menjaga kerahasiaan informasi perusahaan, selama maupun setelah hubungan kerja berakhir.</li></ol><h3>Pengakhiran</h3><p>Pengakhiran hubungan kerja mengikuti ketentuan ketenagakerjaan yang berlaku.</p><h3>Perselisihan</h3><p>Perselisihan diselesaikan terlebih dahulu secara musyawarah, kemudian melalui prosedur sesuai ketentuan ketenagakerjaan yang berlaku.</p><p>Dibuat dalam 2 (dua) rangkap yang mempunyai kekuatan hukum yang sama, masing-masing pihak menerima satu rangkap.</p>"],
["SKKR","en","title","Certificate of Employment","CERTIFICATE OF EMPLOYMENT",["Issued by,"],1,"<p>The undersigned:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr></table><p>hereby certifies that:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>was employed at PT Andrika Mitra Solusi from <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> to <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span>.</p><p>During that time, the person above carried out the assigned duties well. We thank them for their contribution and wish them success.</p><p>This certificate is made truthfully, to be used as necessary.</p>"],
["SKKR","id","title","Surat Keterangan Kerja","SURAT KETERANGAN KERJA",["Dikeluarkan oleh,"],1,"<p>Yang bertanda tangan di bawah ini:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr></table><p>dengan ini menerangkan bahwa:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>pernah bekerja di PT Andrika Mitra Solusi sejak <span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> sampai dengan <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span>.</p><p>Selama bekerja, yang bersangkutan telah melaksanakan tugasnya dengan baik. Kami mengucapkan terima kasih atas kontribusinya dan mendoakan kesuksesan untuk selanjutnya.</p><p>Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya.</p>"],
["SPR","en","title","Warning Letter","WARNING LETTER\nLevel 1",["Issued by,","Received by,"],1,"<p>This warning letter is given to:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>for the following violation:</p><table class=\"kv\"><tr><td>Violation</td><td><span class=\"tk\" data-k=\"Violation\" data-t=\"long\"></span></td></tr><tr><td>Date of violation</td><td><span class=\"tk\" data-k=\"Date of violation\" data-t=\"date\"></span></td></tr><tr><td>Rule violated</td><td><span class=\"tk\" data-k=\"Rule or contract clause violated\" data-t=\"text\"></span></td></tr></table><p>The employee is asked to make the following improvement: <span class=\"tk\" data-k=\"Improvement expected\" data-t=\"long\"></span>.</p><p>This warning is valid from <span class=\"tk\" data-k=\"Valid from\" data-t=\"date\"></span> to <span class=\"tk\" data-k=\"Valid until\" data-t=\"date\"></span>. If a violation happens again within this period, further action will be taken in accordance with the company regulations and the applicable law.</p>"],
["SPR","id","title","Surat Peringatan","SURAT PERINGATAN\nTingkat 1",["Dikeluarkan oleh,","Diterima oleh,"],1,"<p>Surat peringatan ini diberikan kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>atas pelanggaran berikut:</p><table class=\"kv\"><tr><td>Pelanggaran</td><td><span class=\"tk\" data-k=\"Violation\" data-t=\"long\"></span></td></tr><tr><td>Tanggal pelanggaran</td><td><span class=\"tk\" data-k=\"Date of violation\" data-t=\"date\"></span></td></tr><tr><td>Ketentuan yang dilanggar</td><td><span class=\"tk\" data-k=\"Rule or contract clause violated\" data-t=\"text\"></span></td></tr></table><p>Karyawan diminta melakukan perbaikan berikut: <span class=\"tk\" data-k=\"Improvement expected\" data-t=\"long\"></span>.</p><p>Surat peringatan ini berlaku sejak <span class=\"tk\" data-k=\"Valid from\" data-t=\"date\"></span> sampai dengan <span class=\"tk\" data-k=\"Valid until\" data-t=\"date\"></span>. Apabila pelanggaran terulang dalam masa tersebut, akan diambil tindakan lebih lanjut sesuai peraturan perusahaan dan ketentuan yang berlaku.</p>"],
["MUT","en","title","Transfer Letter","TRANSFER LETTER",["Issued by,","Received by,"],1,"<p>PT Andrika Mitra Solusi hereby transfers:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>with the following details:</p><table class=\"kv\"><tr><td>From</td><td><span class=\"tk\" data-k=\"Current position and location\" data-t=\"text\"></span></td></tr><tr><td>To</td><td><span class=\"tk\" data-k=\"New position and location\" data-t=\"text\"></span></td></tr><tr><td>Effective date</td><td><span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span></td></tr><tr><td>Reason</td><td><span class=\"tk\" data-k=\"Reason\" data-t=\"long\"></span></td></tr></table><p>Please complete the handover of duties before the effective date.</p>"],
["MUT","id","title","Surat Mutasi","SURAT MUTASI",["Ditetapkan oleh,","Diterima oleh,"],1,"<p>PT Andrika Mitra Solusi dengan ini memutasikan:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>dengan rincian berikut:</p><table class=\"kv\"><tr><td>Dari</td><td><span class=\"tk\" data-k=\"Current position and location\" data-t=\"text\"></span></td></tr><tr><td>Ke</td><td><span class=\"tk\" data-k=\"New position and location\" data-t=\"text\"></span></td></tr><tr><td>Berlaku sejak</td><td><span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span></td></tr><tr><td>Alasan</td><td><span class=\"tk\" data-k=\"Reason\" data-t=\"long\"></span></td></tr></table><p>Mohon menyelesaikan serah terima tugas sebelum tanggal berlaku.</p>"],
["PROM","en","title","Promotion Letter","PROMOTION LETTER",["Issued by,","Received by,"],1,"<p>PT Andrika Mitra Solusi is pleased to promote:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>with the following details:</p><table class=\"kv\"><tr><td>New position</td><td><span class=\"tk\" data-k=\"New position\" data-t=\"text\"></span></td></tr><tr><td>Effective date</td><td><span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span></td></tr><tr><td>New monthly salary</td><td><span class=\"tk\" data-k=\"New monthly salary\" data-t=\"money\"></span></td></tr></table><p>Thank you for your good work. We trust that you will carry out your new responsibilities well.</p>"],
["PROM","id","title","Surat Promosi","SURAT PROMOSI JABATAN",["Ditetapkan oleh,","Diterima oleh,"],1,"<p>PT Andrika Mitra Solusi dengan ini memberikan promosi jabatan kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>dengan rincian berikut:</p><table class=\"kv\"><tr><td>Jabatan baru</td><td><span class=\"tk\" data-k=\"New position\" data-t=\"text\"></span></td></tr><tr><td>Berlaku sejak</td><td><span class=\"tk\" data-k=\"Effective date\" data-t=\"date\"></span></td></tr><tr><td>Gaji baru per bulan</td><td><span class=\"tk\" data-k=\"New monthly salary\" data-t=\"money\"></span></td></tr></table><p>Terima kasih atas kinerja yang baik. Kami percaya Saudara/i dapat menjalankan tanggung jawab yang baru dengan baik.</p>"],
["PHK","en","title","Termination Letter","TERMINATION OF EMPLOYMENT",["Issued by,","Received by,"],1,"<p>PT Andrika Mitra Solusi hereby notifies:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>that the employment relationship ends on <span class=\"tk\" data-k=\"Last working date\" data-t=\"date\"></span>, for the following reason: <span class=\"tk\" data-k=\"Reason\" data-t=\"long\"></span>.</p><ol><li>The employee's rights are paid in accordance with the employment contract and the applicable manpower law.</li><li>The employee returns all company property and completes the handover of duties by <span class=\"tk\" data-k=\"Handover deadline\" data-t=\"date\"></span>.</li><li>The employee continues to keep the company's information confidential.</li></ol><p>We thank you for your contribution to the company.</p>"],
["PHK","id","title","Surat Pemutusan Hubungan Kerja","SURAT PEMUTUSAN HUBUNGAN KERJA",["Dikeluarkan oleh,","Diterima oleh,"],1,"<p>PT Andrika Mitra Solusi dengan ini memberitahukan kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>bahwa hubungan kerja berakhir pada <span class=\"tk\" data-k=\"Last working date\" data-t=\"date\"></span>, dengan alasan: <span class=\"tk\" data-k=\"Reason\" data-t=\"long\"></span>.</p><ol><li>Hak karyawan dibayarkan sesuai perjanjian kerja dan ketentuan ketenagakerjaan yang berlaku.</li><li>Karyawan mengembalikan seluruh barang milik perusahaan dan menyelesaikan serah terima tugas paling lambat <span class=\"tk\" data-k=\"Handover deadline\" data-t=\"date\"></span>.</li><li>Karyawan tetap menjaga kerahasiaan informasi perusahaan.</li></ol><p>Kami mengucapkan terima kasih atas kontribusi Saudara/i kepada perusahaan.</p>"],
["SC","en","title","Leave Letter","LEAVE LETTER",["Approved by,","Employee,"],1,"<p>Leave is granted to:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>ID No. (NIK)</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>with the following details:</p><table class=\"kv\"><tr><td>Type of leave</td><td><span class=\"tk\" data-k=\"Type of leave\" data-t=\"text\"></span></td></tr><tr><td>Start date</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>End date</td><td><span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Number of working days</td><td><span class=\"tk\" data-k=\"Number of working days\" data-t=\"int\"></span></td></tr><tr><td>Back to work on</td><td><span class=\"tk\" data-k=\"Back to work on\" data-t=\"date\"></span></td></tr><tr><td>Work handed over to</td><td><span class=\"tk\" data-k=\"Work handed over to\" data-t=\"text\"></span></td></tr></table>"],
["SC","id","title","Surat Cuti","SURAT CUTI",["Disetujui oleh,","Karyawan,"],1,"<p>Diberikan cuti kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>NIK</td><td><span class=\"tk\" data-k=\"Employee ID No. (NIK)\" data-t=\"text\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"Employee position\" data-t=\"text\"></span></td></tr></table><p>dengan rincian berikut:</p><table class=\"kv\"><tr><td>Jenis cuti</td><td><span class=\"tk\" data-k=\"Type of leave\" data-t=\"text\"></span></td></tr><tr><td>Tanggal mulai</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Tanggal selesai</td><td><span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Jumlah hari kerja</td><td><span class=\"tk\" data-k=\"Number of working days\" data-t=\"int\"></span></td></tr><tr><td>Masuk kembali</td><td><span class=\"tk\" data-k=\"Back to work on\" data-t=\"date\"></span></td></tr><tr><td>Tugas diserahkan kepada</td><td><span class=\"tk\" data-k=\"Work handed over to\" data-t=\"text\"></span></td></tr></table>"],
["SPL","en","title","Overtime Order","OVERTIME ORDER",["Ordered by,"],0,"<p>The following employees are assigned to work overtime on <span class=\"tk\" data-k=\"Overtime date\" data-t=\"date\"></span>:</p><table class=\"tb\"><tr><th>No.</th><th>Name</th><th>Position</th><th>Start</th><th>End</th><th>Agreed (signature)</th></tr><tr><td class=\"c\">1</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">2</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">3</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr></table><table class=\"kv\"><tr><td>Work</td><td><span class=\"tk\" data-k=\"Work to be done\" data-t=\"long\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr></table><p>Overtime pay follows the applicable regulations.</p>"],
["SPL","id","title","Surat Perintah Lembur","SURAT PERINTAH LEMBUR",["Pemberi perintah,"],0,"<p>Karyawan berikut ditugaskan untuk bekerja lembur pada <span class=\"tk\" data-k=\"Overtime date\" data-t=\"date\"></span>:</p><table class=\"tb\"><tr><th>No.</th><th>Nama</th><th>Jabatan</th><th>Mulai</th><th>Selesai</th><th>Setuju (tanda tangan)</th></tr><tr><td class=\"c\">1</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">2</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">3</td><td><br></td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr></table><table class=\"kv\"><tr><td>Pekerjaan</td><td><span class=\"tk\" data-k=\"Work to be done\" data-t=\"long\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr></table><p>Upah lembur mengikuti ketentuan yang berlaku.</p>"],
["SPK","en","title","Work Order","WORK ORDER",["Given by,","Accepted by,"],0,"<p>PT Andrika Mitra Solusi hereby orders:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>to carry out the following work:</p><table class=\"kv\"><tr><td>Project</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>Scope of work</td><td><span class=\"tk\" data-k=\"Scope of work\" data-t=\"long\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Period</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> – <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Work value</td><td><span class=\"tk\" data-k=\"Work value\" data-t=\"money\"></span></td></tr><tr><td>Payment terms</td><td><span class=\"tk\" data-k=\"Payment terms\" data-t=\"long\"></span></td></tr></table><ol><li>The work follows the agreed drawings, specifications and safety rules.</li><li>Any change to the scope or value must be agreed in writing before it is carried out.</li></ol>"],
["SPK","id","title","Surat Perintah Kerja","SURAT PERINTAH KERJA",["Pemberi pekerjaan,","Diterima oleh,"],0,"<p>PT Andrika Mitra Solusi dengan ini memerintahkan kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>untuk melaksanakan pekerjaan berikut:</p><table class=\"kv\"><tr><td>Proyek</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>Lingkup pekerjaan</td><td><span class=\"tk\" data-k=\"Scope of work\" data-t=\"long\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Jangka waktu</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> – <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Nilai pekerjaan</td><td><span class=\"tk\" data-k=\"Work value\" data-t=\"money\"></span></td></tr><tr><td>Cara pembayaran</td><td><span class=\"tk\" data-k=\"Payment terms\" data-t=\"long\"></span></td></tr></table><ol><li>Pekerjaan mengikuti gambar, spesifikasi, dan aturan keselamatan yang disepakati.</li><li>Setiap perubahan lingkup atau nilai harus disepakati secara tertulis sebelum dilaksanakan.</li></ol>"],
["SPMK","en","letter","Notice to Proceed","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to <span class=\"tk\" data-k=\"Contract or work order No.\" data-t=\"text\"></span> dated <span class=\"tk\" data-k=\"Contract date\" data-t=\"date\"></span> for <span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span>, you may start the work as follows:</p><table class=\"kv\"><tr><td>Start date</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Completion date</td><td><span class=\"tk\" data-k=\"Completion date\" data-t=\"date\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>AMS contact on site</td><td><span class=\"tk\" data-k=\"AMS contact on site\" data-t=\"text\"></span></td></tr></table><p>Please submit the work schedule and the personnel list before the work starts.</p><p>Thank you for your attention and cooperation.</p>"],
["SPMK","id","letter","Surat Perintah Mulai Kerja","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada <span class=\"tk\" data-k=\"Contract or work order No.\" data-t=\"text\"></span> tanggal <span class=\"tk\" data-k=\"Contract date\" data-t=\"date\"></span> untuk <span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span>, pekerjaan dapat dimulai dengan ketentuan berikut:</p><table class=\"kv\"><tr><td>Tanggal mulai</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span></td></tr><tr><td>Tanggal selesai</td><td><span class=\"tk\" data-k=\"Completion date\" data-t=\"date\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Kontak AMS di lapangan</td><td><span class=\"tk\" data-k=\"AMS contact on site\" data-t=\"text\"></span></td></tr></table><p>Mohon menyampaikan jadwal kerja dan daftar personel sebelum pekerjaan dimulai.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["LOI","en","letter","Letter of Intent","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to <span class=\"tk\" data-k=\"Reference document\" data-t=\"text\"></span>, PT Andrika Mitra Solusi intends to work with you on <span class=\"tk\" data-k=\"Project or goods\" data-t=\"long\"></span>.</p><p>The details, price and terms will be set out in a purchase order or an agreement. This letter states our intention only and does not create an obligation to buy or to pay.</p><p>We hope to complete the next step by <span class=\"tk\" data-k=\"Target date\" data-t=\"date\"></span>.</p><p>Thank you for your attention and cooperation.</p>"],
["LOI","id","letter","Letter of Intent","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada <span class=\"tk\" data-k=\"Reference document\" data-t=\"text\"></span>, PT Andrika Mitra Solusi bermaksud bekerja sama dengan Bapak/Ibu untuk <span class=\"tk\" data-k=\"Project or goods\" data-t=\"long\"></span>.</p><p>Rincian, harga, dan ketentuan akan diatur dalam purchase order atau perjanjian. Surat ini hanya menyatakan maksud kami dan tidak menimbulkan kewajiban untuk membeli atau membayar.</p><p>Kami berharap tahap berikutnya dapat diselesaikan paling lambat <span class=\"tk\" data-k=\"Target date\" data-t=\"date\"></span>.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["LOA","en","letter","Letter of Award","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to your offer No. <span class=\"tk\" data-k=\"Offer No.\" data-t=\"text\"></span> dated <span class=\"tk\" data-k=\"Offer date\" data-t=\"date\"></span>, we are pleased to inform you that you have been appointed for the following work:</p><table class=\"kv\"><tr><td>Project</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>Work</td><td><span class=\"tk\" data-k=\"Work\" data-t=\"long\"></span></td></tr><tr><td>Value</td><td><span class=\"tk\" data-k=\"Value\" data-t=\"money\"></span></td></tr><tr><td>Period</td><td><span class=\"tk\" data-k=\"Period\" data-t=\"text\"></span></td></tr></table><p>The complete terms will be set out in a purchase order or an agreement. Please confirm your acceptance in writing by <span class=\"tk\" data-k=\"Reply by\" data-t=\"date\"></span>.</p><p>Thank you for your attention and cooperation.</p>"],
["LOA","id","letter","Surat Penunjukan","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada penawaran Bapak/Ibu No. <span class=\"tk\" data-k=\"Offer No.\" data-t=\"text\"></span> tanggal <span class=\"tk\" data-k=\"Offer date\" data-t=\"date\"></span>, dengan ini kami menunjuk Bapak/Ibu untuk melaksanakan pekerjaan berikut:</p><table class=\"kv\"><tr><td>Proyek</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>Pekerjaan</td><td><span class=\"tk\" data-k=\"Work\" data-t=\"long\"></span></td></tr><tr><td>Nilai</td><td><span class=\"tk\" data-k=\"Value\" data-t=\"money\"></span></td></tr><tr><td>Jangka waktu</td><td><span class=\"tk\" data-k=\"Period\" data-t=\"text\"></span></td></tr></table><p>Ketentuan lengkap akan diatur dalam purchase order atau perjanjian. Mohon konfirmasi penerimaan secara tertulis paling lambat <span class=\"tk\" data-k=\"Reply by\" data-t=\"date\"></span>.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["BAPP","en","title","Work Progress Report","WORK PROGRESS REPORT\n(BAPP)",["FIRST PARTY,","SECOND PARTY,"],0,"<p>On <span class=\"tk\" data-k=\"@day\"></span>, <span class=\"tk\" data-k=\"@date\"></span>, both parties checked the progress of the following work together:</p><table class=\"kv\"><tr><td>Project</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>Contract / PO No.</td><td><span class=\"tk\" data-k=\"Contract or PO No.\" data-t=\"text\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Checked by</td><td><span class=\"tk\" data-k=\"@signer\"></span> (PT Andrika Mitra Solusi) and <span class=\"tk\" data-k=\"@name\"></span> (<span class=\"tk\" data-k=\"@company\"></span>)</td></tr></table><table class=\"tb\"><tr><th>No.</th><th>Work Item</th><th>Weight (%)</th><th>Progress (%)</th><th>Remarks</th></tr><tr><td class=\"c\">1</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">2</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">3</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr></table><p>Total progress up to this date: <span class=\"tk\" data-k=\"Total progress (%)\" data-t=\"text\"></span>%.</p><p>This report is made truthfully in 2 (two) copies and may be used as an attachment to the invoice.</p>"],
["BAPP","id","title","Berita Acara Progres Pekerjaan","BERITA ACARA PROGRES PEKERJAAN\n(BAPP)",["PIHAK PERTAMA,","PIHAK KEDUA,"],0,"<p>Pada hari <span class=\"tk\" data-k=\"@day\"></span>, tanggal <span class=\"tk\" data-k=\"@date\"></span>, kedua pihak telah memeriksa bersama progres pekerjaan berikut:</p><table class=\"kv\"><tr><td>Proyek</td><td><span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span></td></tr><tr><td>No. Kontrak / PO</td><td><span class=\"tk\" data-k=\"Contract or PO No.\" data-t=\"text\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Diperiksa oleh</td><td><span class=\"tk\" data-k=\"@signer\"></span> (PT Andrika Mitra Solusi) dan <span class=\"tk\" data-k=\"@name\"></span> (<span class=\"tk\" data-k=\"@company\"></span>)</td></tr></table><table class=\"tb\"><tr><th>No.</th><th>Uraian Pekerjaan</th><th>Bobot (%)</th><th>Progres (%)</th><th>Keterangan</th></tr><tr><td class=\"c\">1</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">2</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr><tr><td class=\"c\">3</td><td><br></td><td class=\"c\"></td><td class=\"c\"></td><td><br></td></tr></table><p>Total progres sampai dengan tanggal ini: <span class=\"tk\" data-k=\"Total progress (%)\" data-t=\"text\"></span>%.</p><p>Demikian Berita Acara ini dibuat dengan sebenarnya dalam 2 (dua) rangkap dan dapat digunakan sebagai lampiran penagihan.</p>"],
["TGR","en","letter","Warning Regarding Work","",["Yours sincerely,"],0,"<p>Dear Sir/Madam,</p><p>With reference to <span class=\"tk\" data-k=\"Contract or PO No.\" data-t=\"text\"></span> for <span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span>, our check on <span class=\"tk\" data-k=\"Check date\" data-t=\"date\"></span> found the following:</p><p><span class=\"tk\" data-k=\"Finding\" data-t=\"long\"></span></p><p>Please correct this by <span class=\"tk\" data-k=\"Deadline\" data-t=\"date\"></span> and send us your written plan of action.</p><p>If it is not corrected by that date, we will take further steps in accordance with the contract.</p><p>Thank you for your attention and cooperation.</p>"],
["TGR","id","letter","Teguran Pekerjaan","",["Hormat kami,"],0,"<p>Dengan hormat,</p><p>Merujuk pada <span class=\"tk\" data-k=\"Contract or PO No.\" data-t=\"text\"></span> untuk <span class=\"tk\" data-k=\"Project\" data-t=\"text\"></span>, hasil pemeriksaan kami pada <span class=\"tk\" data-k=\"Check date\" data-t=\"date\"></span> menemukan hal berikut:</p><p><span class=\"tk\" data-k=\"Finding\" data-t=\"long\"></span></p><p>Mohon diperbaiki paling lambat <span class=\"tk\" data-k=\"Deadline\" data-t=\"date\"></span> dan menyampaikan rencana perbaikan secara tertulis.</p><p>Apabila sampai tanggal tersebut belum diperbaiki, kami akan mengambil langkah selanjutnya sesuai kontrak.</p><p>Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>"],
["SIK","en","title","Site Work Permit","SITE WORK PERMIT",["Approved by,","Person in charge,"],0,"<p>Permission is given to carry out the following work:</p><table class=\"kv\"><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Person in charge</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Work</td><td><span class=\"tk\" data-k=\"Work\" data-t=\"long\"></span></td></tr><tr><td>Location</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Period</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> – <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Working hours</td><td><span class=\"tk\" data-k=\"Working hours\" data-t=\"text\"></span></td></tr><tr><td>Number of workers</td><td><span class=\"tk\" data-k=\"Number of workers\" data-t=\"int\"></span></td></tr><tr><td>Main risks</td><td><span class=\"tk\" data-k=\"Main risks\" data-t=\"long\"></span></td></tr><tr><td>Protective equipment</td><td><span class=\"tk\" data-k=\"Protective equipment (PPE)\" data-t=\"long\"></span></td></tr></table><ol><li>All workers wear the required protective equipment and follow the site safety rules.</li><li>Work stops immediately if conditions are not safe.</li><li>The work area is cleaned after the work is finished.</li></ol>"],
["SIK","id","title","Surat Izin Kerja","SURAT IZIN KERJA",["Disetujui oleh,","Penanggung jawab,"],0,"<p>Diberikan izin untuk melaksanakan pekerjaan berikut:</p><table class=\"kv\"><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Penanggung jawab</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Pekerjaan</td><td><span class=\"tk\" data-k=\"Work\" data-t=\"long\"></span></td></tr><tr><td>Lokasi</td><td><span class=\"tk\" data-k=\"Location\" data-t=\"text\"></span></td></tr><tr><td>Jangka waktu</td><td><span class=\"tk\" data-k=\"Start date\" data-t=\"date\"></span> – <span class=\"tk\" data-k=\"End date\" data-t=\"date\"></span></td></tr><tr><td>Jam kerja</td><td><span class=\"tk\" data-k=\"Working hours\" data-t=\"text\"></span></td></tr><tr><td>Jumlah pekerja</td><td><span class=\"tk\" data-k=\"Number of workers\" data-t=\"int\"></span></td></tr><tr><td>Risiko utama</td><td><span class=\"tk\" data-k=\"Main risks\" data-t=\"long\"></span></td></tr><tr><td>Alat pelindung diri</td><td><span class=\"tk\" data-k=\"Protective equipment (PPE)\" data-t=\"long\"></span></td></tr></table><ol><li>Seluruh pekerja memakai alat pelindung diri dan mematuhi aturan keselamatan di lokasi.</li><li>Pekerjaan segera dihentikan apabila kondisi tidak aman.</li><li>Area kerja dibersihkan setelah pekerjaan selesai.</li></ol>"],
["SDK","en","title","Letter of Support","LETTER OF SUPPORT",["Issued by,"],0,"<p>The undersigned:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Company</td><td>PT Andrika Mitra Solusi</td></tr></table><p>hereby gives full support to:</p><table class=\"kv\"><tr><td>Name</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Position</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Company</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Address</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>to take part in the following tender:</p><table class=\"kv\"><tr><td>Tender</td><td><span class=\"tk\" data-k=\"Tender name\" data-t=\"text\"></span></td></tr><tr><td>Tender owner</td><td><span class=\"tk\" data-k=\"Tender owner\" data-t=\"text\"></span></td></tr><tr><td>Goods or services supported</td><td><span class=\"tk\" data-k=\"Goods or services supported\" data-t=\"long\"></span></td></tr></table><p>If <span class=\"tk\" data-k=\"@company\"></span> is awarded the tender, PT Andrika Mitra Solusi is ready to supply the goods or services above on terms agreed by both parties.</p><p>This letter is valid until <span class=\"tk\" data-k=\"Valid until\" data-t=\"date\"></span> and only for the tender above.</p>"],
["SDK","id","title","Surat Dukungan","SURAT DUKUNGAN",["Dikeluarkan oleh,"],0,"<p>Yang bertanda tangan di bawah ini:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@signer\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@signer_title\"></span></td></tr><tr><td>Perusahaan</td><td>PT Andrika Mitra Solusi</td></tr></table><p>dengan ini memberikan dukungan penuh kepada:</p><table class=\"kv\"><tr><td>Nama</td><td><span class=\"tk\" data-k=\"@name\"></span></td></tr><tr><td>Jabatan</td><td><span class=\"tk\" data-k=\"@position\"></span></td></tr><tr><td>Perusahaan</td><td><span class=\"tk\" data-k=\"@company\"></span></td></tr><tr><td>Alamat</td><td><span class=\"tk\" data-k=\"@address\"></span></td></tr></table><p>untuk mengikuti tender berikut:</p><table class=\"kv\"><tr><td>Tender</td><td><span class=\"tk\" data-k=\"Tender name\" data-t=\"text\"></span></td></tr><tr><td>Pemilik tender</td><td><span class=\"tk\" data-k=\"Tender owner\" data-t=\"text\"></span></td></tr><tr><td>Barang atau jasa yang didukung</td><td><span class=\"tk\" data-k=\"Goods or services supported\" data-t=\"long\"></span></td></tr></table><p>Apabila <span class=\"tk\" data-k=\"@company\"></span> ditunjuk sebagai pemenang, PT Andrika Mitra Solusi siap menyediakan barang atau jasa tersebut dengan ketentuan yang disepakati kedua pihak.</p><p>Surat dukungan ini berlaku sampai dengan <span class=\"tk\" data-k=\"Valid until\" data-t=\"date\"></span> dan hanya untuk tender tersebut.</p>"]
]
TPL; }
function letter_schema_v1(): void {
  q('CREATE TABLE IF NOT EXISTS siakun_letters(id CHAR(36) PRIMARY KEY, root_id CHAR(36) NOT NULL, rev INT NOT NULL DEFAULT 0, kind VARCHAR(12) NOT NULL, code VARCHAR(12) NOT NULL DEFAULT \'\', lang CHAR(2) NOT NULL, status VARCHAR(12) NOT NULL, year INT NULL, seq INT NULL, number VARCHAR(150) NOT NULL DEFAULT \'\', doc_date DATE NOT NULL, subject TEXT NOT NULL, party TEXT NOT NULL,
    data LONGTEXT NOT NULL, created_by VARCHAR(100) NOT NULL, created_at DATETIME(6) NOT NULL, updated_by VARCHAR(100) NOT NULL, updated_at DATETIME(6) NOT NULL, KEY(root_id), KEY(status), KEY(doc_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  q('CREATE TABLE IF NOT EXISTS siakun_letter_tpl(id CHAR(36) PRIMARY KEY, kind VARCHAR(12) NOT NULL, code VARCHAR(12) NOT NULL DEFAULT \'\', lang CHAR(2) NOT NULL, name VARCHAR(150) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, sort INT NOT NULL DEFAULT 0, data LONGTEXT NOT NULL, updated_by VARCHAR(100) NOT NULL, updated_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
  q("INSERT IGNORE INTO siakun_reg_codes(code,meaning,sort) VALUES('PKS','Perjanjian Kerja Sama / Subkontrak',140)");
  q("INSERT INTO siakun_doc_counters(doc_type,year,last_no) VALUES('R_BAST',2026,101) ON DUPLICATE KEY UPDATE last_no=GREATEST(last_no,101)"); // BAST 101 sudah terbit di luar SiAkun
  setting_put('letters_v1', now6());
}
function lt_key(string $k, string $c): string { return $k . ($c !== '' ? ':' . $c : ''); }
function lt_private(string $k, string $c): bool { static $g = null; if (in_array(lt_key($k, $c), LT_PRIVATE, true)) return true; if ($c === '' || $k !== 'SU') return false; if ($g === null) $g = q('SELECT code,grp FROM siakun_reg_codes')->fetchAll(PDO::FETCH_KEY_PAIR); return ($g[$c] ?? '') === LT_HR; }
// Kode berlaku menurut tahun tanggal dokumen (SK: 2026 surat kuasa, mulai 2027 surat keputusan)
function lt_code_ok(string $c, int $y): void {
  $r = one('SELECT * FROM siakun_reg_codes WHERE code=?', [$c]); if (!$r) throw new ApiError('Choose a letter code'); if (!(int)$r['active']) throw new ApiError('This letter code is no longer active');
  if ($r['y_to'] !== null && $y > (int)$r['y_to']) throw new ApiError('Code ' . $c . ' is only for documents dated up to ' . $r['y_to'] . '. Start again from New Document to use the ' . $y . ' code.'); if ($r['y_from'] !== null && $y < (int)$r['y_from']) throw new ApiError('Code ' . $c . ' starts on 1 January ' . $r['y_from'] . '. Change the document date.');
}
// Mulai 2027 BAST memakai pola yang sama dengan surat lain: 001/BAST/AMS/I/2027
function reg_kind_y(array $k, int $y): array { return $k['code'] === 'BAST' && $y >= 2027 ? array_merge($k, ['pattern' => '{N3}/BAST/AMS/{R}/{Y}', 'start_no' => 1, 'needs_mpo' => 0, 'note' => '']) : $k; }
function lt_sees(array $u, array $r): bool { return is_admin_role($u) || $r['created_by'] === $u['username'] || !lt_private($r['kind'], $r['code']); }
function lt_user(array $a, ?array $roles = null): array { $u = require_session($a['p_session_token'] ?? null, $roles); need_menu($u, 'letters'); ensure_letter_schema(); return $u; }
// Isi dokumen: hanya tag dan atribut di daftar ini yang disimpan
function lt_html(string $h): string {
  $ok = ['p', 'h3', 'b', 'i', 'u', 'ol', 'ul', 'li', 'table', 'tr', 'td', 'th', 'br', 'span']; $as = ['strong' => 'b', 'em' => 'i', 'div' => 'p']; $o = '';
  foreach (preg_split('/(<[^>]*>)/', $h, -1, PREG_SPLIT_DELIM_CAPTURE) as $x) {
    if ($x === '') continue; if ($x[0] !== '<') { $o .= str_replace(['<', '>'], ['&lt;', '&gt;'], $x); continue; }
    if (!preg_match('/^<(\/?)([a-z0-9]+)((?:\s[^>]*)?)\/?>$/i', $x, $m)) continue; $t = strtolower($m[2]); $t = $as[$t] ?? $t; if (!in_array($t, $ok, true)) continue; if ($m[1] === '/') { if ($t !== 'br') $o .= "</$t>"; continue; }
    $at = ''; preg_match_all('/([a-z-]+)="([^"]*)"/i', $m[3], $z, PREG_SET_ORDER);
    foreach ($z as [, $n, $v]) { $n = strtolower($n); $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($n === 'class' && preg_match('/^(c|r|kv|tb|tk|items)( (c|r|kv|tb|tk|items))*$/', $v)) $at .= " class=\"$v\""; elseif ($n === 'start' && $t === 'ol' && ctype_digit($v)) $at .= " start=\"$v\"";
      elseif ($t === 'span' && in_array($n, ['data-k', 'data-t', 'data-a'], true) && ulen($v) <= 300) $at .= " $n=\"" . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '"'; }
    $o .= "<$t$at>";
  }
  return $o;
}
function lt_out(array $r): array { return ['id' => $r['id'], 'root_id' => $r['root_id'], 'rev' => (int)$r['rev'], 'kind' => $r['kind'], 'code' => $r['code'], 'lang' => $r['lang'], 'status' => $r['status'], 'number' => $r['number'], 'seq' => (int)$r['seq'], 'year' => (int)$r['year'], 'doc_date' => $r['doc_date'], 'subject' => $r['subject'], 'party' => $r['party'], 'data' => jdec($r['data']), 'created_by' => $r['created_by'], 'updated_by' => $r['updated_by'], 'updated_at' => $r['updated_at']]; }
function lt_tpl_out(array $r): array { return ['id' => $r['id'], 'kind' => $r['kind'], 'code' => $r['code'], 'lang' => $r['lang'], 'name' => $r['name'], 'active' => (bool)$r['active'], 'y_from' => $r['y_from'] === null ? null : (int)$r['y_from'], 'y_to' => $r['y_to'] === null ? null : (int)$r['y_to'], 'data' => jdec($r['data'])]; }
function lt_get(array $u, string $id): array { $r = one('SELECT * FROM siakun_letters WHERE id=? FOR UPDATE', [$id]); if (!$r || !lt_sees($u, $r)) throw new ApiError('Document not found'); return $r; }
function lt_own(array $u, array $r): void { if (!is_admin_role($u) && $r['created_by'] !== $u['username']) throw new ApiError('Only the person who made this document, Admin or Director can do this', 403); }
function lt_str($v, int $max, string $what): string { $v = trim(s($v ?? '')); if (ulen($v) > $max) throw new ApiError($what . ' is too long'); return $v; }
// Bagian data yang sama untuk dokumen dan template
function lt_data(array $p): array {
  $f = []; foreach (is_array($p['f'] ?? null) ? $p['f'] : [] as $k => $v) { $k = lt_str((string)$k, 100, 'Field name'); if ($k !== '') $f[$k] = lt_str($v, 2000, $k); }
  $sg = []; foreach (array_slice(is_array($p['signs'] ?? null) ? array_values($p['signs']) : [], 0, 2) as $x) $sg[] = ['label' => lt_str($x['label'] ?? '', 200, 'Signature label'), 'name' => lt_str($x['name'] ?? '', 150, 'Signatory name'), 'title' => lt_str($x['title'] ?? '', 150, 'Job title'), 'org' => lt_str($x['org'] ?? '', 200, 'Company'), 'auto' => !empty($x['auto'])];
  $to = []; foreach (['name', 'position', 'company', 'address'] as $k) $to[$k] = lt_str($p['to'][$k] ?? '', 500, 'Recipient ' . $k); $to['contact_id'] = s($p['to']['contact_id'] ?? '') ?: null;
  $body = lt_html(s($p['body'] ?? '')); if (strlen($body) > 400000) throw new ApiError('The document is too long');
  return ['layout' => ($p['layout'] ?? '') === 'title' ? 'title' : 'letter', 'title' => lt_str($p['title'] ?? '', 300, 'Title'), 'to' => $to, 'person' => !empty($p['person']), 'enclosure' => lt_str($p['enclosure'] ?? '', 300, 'Enclosure'), 'f' => $f ?: new stdClass, 'body' => $body, 'signs' => $sg, 'mt' => lt_str($p['mt'] ?? '', 60, 'Stamp duty note')];
}
// nama penanda tangan: semua satu kata atau semua nama lengkap
function lt_mixed(array $d): bool { $n = array_values(array_filter(array_map(fn($x) => trim($x['name']), $d['signs'] ?? []), fn($x) => $x !== '')); $o = count(array_filter($n, fn($x) => !preg_match('/\s/', $x))); return $o > 0 && $o < count($n); }
function lt_images(array &$d, array $u): void { // TTD dan cap: hanya Admin/Director yang bisa memasang
  $s = $d['use_sig'] ?? ''; unset($d['img']); if (!is_admin_role($u)) { $d['use_sig'] = ''; $d['use_stamp'] = false; return; }
  $img = []; if ($s !== '' && ($v = val('SELECT signature FROM siakun_signers WHERE code=?', [$s]))) $img['sig'] = $v; if (!empty($d['use_stamp']) && ($v = setting_get('company_stamp'))) $img['stamp'] = $v; if ($img) $d['img'] = $img;
}
function lt_code_used(string $c): bool { static $u = null; if ($u === null) $u = array_flip(array_merge(q("SELECT DISTINCT code FROM siakun_doc_register WHERE code<>''")->fetchAll(PDO::FETCH_COLUMN), q('SELECT DISTINCT code FROM siakun_letters')->fetchAll(PDO::FETCH_COLUMN), q('SELECT DISTINCT code FROM siakun_letter_tpl')->fetchAll(PDO::FETCH_COLUMN))); return isset($u[$c]); }
// Kode surat: tambah, ubah, aktif/nonaktif. Tidak ada hapus. Kode yang sudah dipakai tidak bisa diganti hurufnya.
$FN['siakun_letter_code_save'] = function (array $a) {
  $u = lt_user($a, ['Admin', 'Director']); $p = $a['p_code'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data'); $old = s($p['old'] ?? ''); $code = strtoupper(trim(s($p['code'] ?? ''))); $n = lt_str($p['name'] ?? '', 150, 'Name'); $g = lt_str($p['grp'] ?? '', 40, 'Group') ?: 'Other';
  $id = lt_str($p['name_id'] ?? '', 150, 'Indonesian name'); if ($id === '') throw new ApiError('Indonesian name is required'); $n = $n !== '' ? $n : $id; if (!in_array($g, LT_SEC, true)) throw new ApiError('Choose a section');
  if ($code !== $old && !preg_match('/^[A-Z]{2,6}$/', $code)) throw new ApiError('The code must be 2 to 6 letters');
  return tx(function () use ($u, $p, $old, $code, $n, $id, $g) {
    $o = $old !== '' ? one('SELECT * FROM siakun_reg_codes WHERE code=? FOR UPDATE', [$old]) : null; if ($old !== '' && !$o) throw new ApiError('Code not found');
    if ($code !== $old && (one('SELECT code FROM siakun_reg_codes WHERE code=?', [$code]) || one('SELECT code FROM siakun_reg_kinds WHERE code=?', [$code]))) throw new ApiError('Code ' . $code . ' already exists');
    if ($o && $code !== $old && lt_code_used($old)) throw new ApiError('Code ' . $old . ' is already used in documents, so it cannot be renamed');
    $act = array_key_exists('active', $p) ? (empty($p['active']) ? 0 : 1) : 1;
    if ($o) q('UPDATE siakun_reg_codes SET code=?, name_en=?, meaning=?, grp=?, active=? WHERE code=?', [$code, $n, $id, $g, $act, $old]); else q('INSERT INTO siakun_reg_codes(code,meaning,sort,name_en,grp,active) VALUES(?,?,?,?,?,1)', [$code, $id, (int)val('SELECT COALESCE(MAX(sort),0)+10 FROM siakun_reg_codes WHERE sort<9000'), $n, $g]);
    audit($u, 'register', $o ? 'Letter code changed' : 'Letter code added', $code . ' ' . $n . ' · ' . $g . ($o && !$act ? ' · inactive' : '')); return ['code' => $code];
  });
};
function lt_codes_out(array $u): array { $adm = is_admin_role($u); return array_values(array_filter(array_map(fn($c) => ['code' => $c['code'], 'name' => $c['name_en'] !== '' ? $c['name_en'] : $c['meaning'], 'meaning' => $c['meaning'], 'grp' => $c['grp'], 'descr' => $c['descr'], 'active' => (bool)$c['active'], 'y_from' => $c['y_from'] === null ? null : (int)$c['y_from'], 'y_to' => $c['y_to'] === null ? null : (int)$c['y_to'], 'old_name' => $c['old_name'], 'old_grp' => $c['old_grp']] + ($adm ? ['used' => lt_code_used($c['code'])] : []), q('SELECT * FROM siakun_reg_codes ORDER BY sort,code')->fetchAll()), fn($c) => $adm || !lt_private('SU', $c['code']))); }
$FN['siakun_letter_list'] = function (array $a) {
  $u = lt_user($a); $y = (int)substr(wib_today(), 0, 4); $ks = q('SELECT * FROM siakun_reg_kinds WHERE native=0 ORDER BY sort')->fetchAll(); $adm = is_admin_role($u);
  $tp = array_map('lt_tpl_out', q('SELECT * FROM siakun_letter_tpl ORDER BY sort,name,lang')->fetchAll()); if (!$adm) $tp = array_values(array_filter($tp, fn($t) => $t['active'] && !lt_private($t['kind'], $t['code'])));
  $rows = array_map('lt_out', array_values(array_filter(q('SELECT * FROM siakun_letters ORDER BY doc_date DESC, created_at DESC')->fetchAll(), fn($r) => lt_sees($u, $r))));
  return ['rows' => $rows, 'tpls' => $tp, 'year' => $y, 'kinds' => array_map(function ($k) use ($y) { $o = []; foreach (array_unique([$y, 2026, 2027]) as $yy) { $z = reg_kind_y($k, $yy); $o[$yy] = ['pattern' => $z['pattern'], 'needs_mpo' => (bool)$z['needs_mpo'], 'next' => reg_next($z, $yy)]; } return ['code' => $k['code'], 'name' => $k['name'], 'uses_code' => (bool)$k['uses_code'], 'years' => $o] + $o[$y]; }, $ks), 'codes' => lt_codes_out($u),
    'signers' => array_map(fn($r) => ['code' => $r['code'], 'name' => $r['name'], 'title' => $r['title'], 'has' => (string)$r['signature'] !== '', 'sig' => $adm ? $r['signature'] : null], q('SELECT * FROM siakun_signers ORDER BY code')->fetchAll())];
};
$FN['siakun_letter_save'] = function (array $a) {
  $u = lt_user($a); $p = $a['p_letter'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) {
    $id = s($p['id'] ?? ''); $old = $id !== '' ? lt_get($u, $id) : null; if ($old) { lt_own($u, $old); if ($old['status'] !== 'Draft') throw new ApiError('Only a Draft can be edited. Make a revision instead.'); if (s($p['updated_at'] ?? '') !== $old['updated_at']) throw new ApiError('This draft was changed by ' . $old['updated_by'] . ' in the meantime. Close it and open it again.'); }
    $k = one('SELECT * FROM siakun_reg_kinds WHERE code=? AND native=0', [$old['kind'] ?? s($p['kind'] ?? '')]); if (!$k) throw new ApiError('Choose a document type');
    $code = $old['code'] ?? ((int)$k['uses_code'] ? s($p['code'] ?? '') : ''); if ((int)$k['uses_code'] && !one('SELECT code FROM siakun_reg_codes WHERE code=?', [$code])) throw new ApiError('Choose a letter code');
    if (!is_admin_role($u) && lt_private($k['code'], $code)) throw new ApiError('Contracts are made by Admin or Director', 403);
    $lang = $old['lang'] ?? (s($p['lang'] ?? '') === 'id' ? 'id' : 'en'); $d = datev(s($p['doc_date'] ?? '')); if (!$d) throw new ApiError('Date is required'); if ($old && (int)$old['rev'] > 0 && substr($d, 0, 4) !== (string)$old['year']) throw new ApiError('A revision stays in the same year as the original');
    if ($old && (int)$old['rev'] === 0 && $old['number'] !== '' && substr($d, 0, 4) !== (string)$old['year']) throw new ApiError('This draft already has number ' . $old['number'] . '. For a date in another year, cancel this draft and make a new document.');
    $yr = (int)substr($d, 0, 4); $k = reg_kind_y($k, $yr); if ($code !== '' && (!$old || (int)$old['rev'] === 0)) { if (!$old || (int)substr($old['doc_date'], 0, 4) !== $yr) lt_code_ok($code, $yr); $tq = one('SELECT y_from,y_to FROM siakun_letter_tpl WHERE id=?', [s($p['tpl'] ?? '')]);
      if ($code === 'SK' && ($old && ((int)substr($old['doc_date'], 0, 4) >= 2027) !== ($yr >= 2027) || $tq && ($tq['y_to'] !== null && $yr > (int)$tq['y_to'] || $tq['y_from'] !== null && $yr < (int)$tq['y_from']))) throw new ApiError('Code SK means Power of Attorney in 2026 and Decree Letter from 2027. Start again from New Document for the other year.'); }
    $x = lt_data($p) + ['tpl' => s($p['tpl'] ?? ''), 'mpo' => null, 'do_id' => s($p['do_id'] ?? '')]; if ((int)$k['needs_mpo'] && s($p['mpo'] ?? '') !== '') { $x['mpo'] = (int)$p['mpo']; if ($x['mpo'] < 1 || $x['mpo'] > 12) throw new ApiError('Invalid PO month'); } elseif ($old && $old['number'] !== '') $x['mpo'] = jdec($old['data'])['mpo'] ?? null; // nomor BAST memuat bulan PO
    $x['use_sig'] = is_admin_role($u) ? lt_str($p['use_sig'] ?? '', 20, 'Signature') : ''; $x['use_stamp'] = is_admin_role($u) && !empty($p['use_stamp']); if ($old) foreach (['rev_of', 'rev_note', 'mpo'] as $z) if (isset(jdec($old['data'])[$z]) && (int)$old['rev'] > 0) $x[$z] = jdec($old['data'])[$z];
    $subj = lt_str($p['subject'] ?? '', 500, 'Subject'); $party = $x['to']['company'] !== '' && !$x['person'] ? $x['to']['company'] : ($x['to']['name'] !== '' ? $x['to']['name'] : $x['to']['company']);
    if ($old) q('UPDATE siakun_letters SET doc_date=?,subject=?,party=?,data=?,updated_by=?,updated_at=? WHERE id=?', [$d, $subj, $party, jenc($x), $u['username'], now6(), $id]);
    else { $id = uuid4(); q("INSERT INTO siakun_letters(id,root_id,rev,kind,code,lang,status,doc_date,subject,party,data,created_by,created_at,updated_by,updated_at) VALUES(?,?,0,?,?,?,'Draft',?,?,?,?,?,?,?,?)", [$id, $id, $k['code'], $code, $lang, $d, $subj, $party, jenc($x), $u['username'], now6(), $u['username'], now6()]); audit($u, 'letter', 'Letter draft created', lt_key($k['code'], $code) . ' · ' . $subj); }
    if ($old && $old['number'] !== '') lt_number($id, $u); // draft baru tanpa nomor; draft lama yang sudah bernomor tetap mengikuti tanggalnya
    return lt_out(one('SELECT * FROM siakun_letters WHERE id=?', [$id]));
  });
};
// Nomor baru diambil saat Finalize (keputusan Ratu 26 Des 2026 malam). Draft yang terlanjur bernomor memakai nomornya, bulannya mengikuti tanggal surat.
function lt_number(string $id, array $u): void {
  $r = one('SELECT * FROM siakun_letters WHERE id=? FOR UPDATE', [$id]); if ((int)$r['rev'] > 0 || $r['status'] !== 'Draft') return; $dt = $r['doc_date']; $y = (int)substr($dt, 0, 4); $mpo = jdec($r['data'])['mpo'] ?? null;
  $k = reg_kind_y(one('SELECT * FROM siakun_reg_kinds WHERE code=?', [$r['kind']]), $y); $new = $r['number'] === ''; if ($new && (int)$k['needs_mpo'] && !$mpo) return;
  if ($new) {
    $cn = 'R_' . $k['code']; $lk = fn() => val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$cn, $y]); if (($c = $lk()) === null) { q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,0)', [$cn, $y]); $c = $lk(); }
    $n = max(reg_next($k, $y), (int)$c + 1); // nilai terkunci = paling baru, walau dua orang menyimpan bersamaan
    q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, $cn, $y]); $no = reg_format($k['pattern'], $n, $r['code'], $dt, $mpo); reg_issue($k['code'], $y, $n, $no, $dt, $r['party'], $r['subject'], 'letter', $id, $u['username'], $r['code']); audit($u, 'letter', 'Letter number issued', $no . ' · draft');
  } else { $n = (int)$r['seq']; $no = reg_format($k['pattern'], $n, $r['code'], $dt, $mpo); if ($no !== $r['number']) audit($u, 'letter', 'Draft number date changed', $r['number'] . ' → ' . $no); }
  q('UPDATE siakun_letters SET number=?, year=?, seq=? WHERE id=?', [$no, $y, $n, $id]); $g = one('SELECT pic FROM siakun_doc_register WHERE uniq_key=?', [reg_key($k['code'], $y, $n)]);
  q('UPDATE siakun_doc_register SET doc_no=?, file_name=?, doc_date=?, month=?, party=?, subject=?, mpo=?, updated_by=?, updated_at=? WHERE uniq_key=?', [$no, reg_file($no, $r['party'], (string)($g['pic'] ?? '')), $dt, (int)substr($dt, 5, 2), $r['party'], $r['subject'], $mpo, $u['username'], now6(), reg_key($k['code'], $y, $n)]);
}
// Isian yang masih kosong di isi dokumen ([Label] di layar)
function lt_blank(array $r, array $d): array {
  $o = []; $f = (array)$d['f']; $to = $d['to']; preg_match_all('/<span[^>]*data-k="([^"]*)"[^>]*>/', $d['body'], $m, PREG_SET_ORDER);
  foreach ($m as $x) { $k = html_entity_decode($x[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'); if (preg_match('/data-t="(words|end|sum|mul)"/', $x[0])) continue; if ($k !== '' && $k[0] === '@') { $t = substr($k, 1); if (in_array($t, ['name', 'position', 'company', 'address'], true) && trim($to[$t]) === '') $o['Recipient ' . $t] = 1; continue; } if (trim((string)($f[$k] ?? '')) === '') $o[$k] = 1; }
  if (trim($r['subject']) === '') $o['Subject'] = 1; if (trim($r['party']) === '' && $d['layout'] === 'letter') $o['To'] = 1; foreach ($d['signs'] as $i => $s) if ($s['name'] === '') $o['Signatory ' . ($i + 1)] = 1; return array_keys($o);
}
$FN['siakun_letter_finalize'] = function (array $a) {
  $u = lt_user($a);
  return tx(function () use ($a, $u) {
    $r = lt_get($u, s($a['p_id'] ?? '')); lt_own($u, $r); if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be finalized'); $d = jdec($r['data']); $k = reg_kind_y(one('SELECT * FROM siakun_reg_kinds WHERE code=?', [$r['kind']]), (int)substr($r['doc_date'], 0, 4)); if ($r['code'] !== '' && (int)$r['rev'] === 0) lt_code_ok($r['code'], (int)substr($r['doc_date'], 0, 4));
    if ($b = lt_blank($r, $d)) throw new ApiError('Still empty: ' . implode(', ', $b)); if (trim(strip_tags($d['body'])) === '') throw new ApiError('The document has no content');
    if (lt_mixed($d) && empty($a['p_name_ok'])) throw new ApiError('Signatory names must use the same format: all one word or all full names'); if ((int)$k['needs_mpo'] && empty($d['mpo'])) throw new ApiError('Choose the month AMS received the customer PO');
    $dt = $r['doc_date']; if (!$d['f']) $d['f'] = new stdClass; lt_images($d, $u); $d['final'] = ['by' => $u['username'], 'at' => now6()]; if (lt_mixed($d)) $d['name_ok'] = true;
    if ((int)$r['rev'] > 0) { // revisi: nomor sama + Rev.n, versi sebelumnya tetap tersimpan
      $o = one('SELECT * FROM siakun_letters WHERE id=? FOR UPDATE', [$d['rev_of']]); if (!$o || $o['status'] !== 'Final') throw new ApiError('The version this revision is based on is no longer Final');
      $no = one('SELECT number FROM siakun_letters WHERE id=?', [$r['root_id']])['number'] . ' Rev.' . $r['rev']; $y = (int)$o['year']; $n = (int)$o['seq'];
      q("UPDATE siakun_letters SET status='Revised', updated_by=?, updated_at=? WHERE id=?", [$u['username'], now6(), $o['id']]);
    } else {
      lt_number($r['id'], $u); $z = one('SELECT number,year,seq FROM siakun_letters WHERE id=?', [$r['id']]); $no = $z['number']; $y = (int)$z['year']; $n = (int)$z['seq']; if ($no === '') throw new ApiError('The number could not be issued. Please try again.');
    }
    q("UPDATE siakun_letters SET status='Final', number=?, year=?, seq=?, data=?, updated_by=?, updated_at=? WHERE id=?", [$no, $y, $n, jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'letter', 'Letter finalized', $no . ' · ' . $r['subject']); return lt_out(one('SELECT * FROM siakun_letters WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_letter_revise'] = function (array $a) {
  $u = lt_user($a);
  return tx(function () use ($a, $u) {
    $r = lt_get($u, s($a['p_id'] ?? '')); lt_own($u, $r); if ($r['status'] !== 'Final') throw new ApiError('Only a Final document can be revised'); if (one("SELECT id FROM siakun_letters WHERE root_id=? AND status='Draft'", [$r['root_id']])) throw new ApiError('There is already a draft revision of this document');
    $rev = (int)$r['rev'] + 1; $d = jdec($r['data']); unset($d['img'], $d['final'], $d['name_ok']); $d['rev_of'] = $r['id']; if (!$d['f']) $d['f'] = new stdClass; $id = uuid4();
    q("INSERT INTO siakun_letters(id,root_id,rev,kind,code,lang,status,year,seq,doc_date,subject,party,data,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,'Draft',?,?,?,?,?,?,?,?,?,?)", [$id, $r['root_id'], $rev, $r['kind'], $r['code'], $r['lang'], $r['year'], $r['seq'], $r['doc_date'], $r['subject'], $r['party'], jenc($d), $u['username'], now6(), $u['username'], now6()]);
    audit($u, 'letter', 'Letter revision started', $r['number'] . ' → Rev.' . $rev); return lt_out(one('SELECT * FROM siakun_letters WHERE id=?', [$id]));
  });
};
// Batal: Draft oleh pembuatnya (nomornya tetap tercatat); Final hanya Admin/Director dengan alasan (nomor tetap tercatat, tidak dipakai ulang)
$FN['siakun_letter_cancel'] = function (array $a) {
  $u = lt_user($a);
  return tx(function () use ($a, $u) {
    $r = lt_get($u, s($a['p_id'] ?? '')); $why = lt_str($a['p_reason'] ?? '', 300, 'Reason'); if (!in_array($r['status'], ['Draft', 'Final'], true)) throw new ApiError('This document cannot be cancelled');
    if ($r['status'] === 'Draft') lt_own($u, $r); else { if (!is_admin_role($u)) throw new ApiError('Only Admin or Director can cancel a Final document', 403); if ($why === '') throw new ApiError('Reason is required'); }
    $d = jdec($r['data']); if (!$d['f']) $d['f'] = new stdClass; $d['cancel'] = ['by' => $u['username'], 'at' => now6(), 'reason' => $why]; q("UPDATE siakun_letters SET status='Cancelled', data=?, updated_by=?, updated_at=? WHERE id=?", [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'letter', 'Letter cancelled', ($r['number'] ?: 'Draft') . ' · ' . $r['subject'] . ($why !== '' ? ' · ' . $why : '')); return lt_out(one('SELECT * FROM siakun_letters WHERE id=?', [$r['id']]));
  });
};
// Hapus Draft (permintaan Ratu 26 Des 2026): hanya kalau nomornya masih yang terakhir, supaya urutan tidak bolong; nomor lalu dipakai lagi. Isi terakhir disimpan di audit log. Final tidak pernah bisa dihapus.
$FN['siakun_letter_delete'] = function (array $a) {
  $u = lt_user($a);
  return tx(function () use ($a, $u) {
    $r = lt_get($u, s($a['p_id'] ?? '')); lt_own($u, $r); if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be deleted'); $g = [];
    if ((int)$r['rev'] === 0 && $r['number'] !== '') {
      $y = (int)$r['year']; $n = (int)$r['seq']; $cn = 'R_' . $r['kind']; $c = (int)val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$cn, $y]);
      if ($c !== $n || (int)reg_max($r['kind'], $y) > $n) throw new ApiError('A later number has already been issued, so ' . $r['number'] . ' can only be cancelled. Use Cancel draft.');
      $g = q("SELECT * FROM siakun_doc_register WHERE ref_table='letter' AND ref_id=?", [$r['id']])->fetchAll(); q("DELETE FROM siakun_doc_register WHERE ref_table='letter' AND ref_id=?", [$r['id']]); q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n - 1, $cn, $y]);
    }
    q('DELETE FROM siakun_letters WHERE id=?', [$r['id']]); audit($u, 'letter', 'Draft deleted', ($r['number'] ?: 'Draft') . ' · ' . $r['subject']); audit($u, 'letter', 'Draft archive', jenc(['letter' => $r, 'register' => $g])); return true;
  });
};
// Pasang atau lepas TTD dan cap di dokumen Final. Isi dokumen tidak berubah.
$FN['siakun_letter_sign'] = function (array $a) {
  $u = lt_user($a, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = lt_get($u, s($a['p_id'] ?? '')); if ($r['status'] !== 'Final') throw new ApiError('Only for a Final document'); $d = jdec($r['data']); if (!$d['f']) $d['f'] = new stdClass; $d['use_sig'] = s($a['p_sig'] ?? ''); $d['use_stamp'] = !empty($a['p_stamp']); lt_images($d, $u);
    q('UPDATE siakun_letters SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]); audit($u, 'letter', 'Signature / stamp changed', $r['number'] . ' · ' . ($d['use_sig'] !== '' ? 'signature ' . $d['use_sig'] : 'no signature') . ', ' . ($d['use_stamp'] ? 'stamp' : 'no stamp')); return lt_out(one('SELECT * FROM siakun_letters WHERE id=?', [$r['id']]));
  });
};
function lt_tpl_put(array $p, array $u, int $sort): string {
  $k = one('SELECT * FROM siakun_reg_kinds WHERE code=? AND native=0', [s($p['kind'] ?? '')]); if (!$k) throw new ApiError('Choose a document type'); $code = (int)$k['uses_code'] ? s($p['code'] ?? '') : ''; if ((int)$k['uses_code'] && !one('SELECT code FROM siakun_reg_codes WHERE code=?', [$code])) throw new ApiError('Choose a letter code (' . $code . ')');
  $name = lt_str($p['name'] ?? '', 150, 'Name'); if ($name === '') throw new ApiError('Name is required'); $lang = s($p['lang'] ?? '') === 'id' ? 'id' : 'en'; $d = lt_data($p['data'] ?? []) + ['subject' => lt_str($p['data']['subject'] ?? '', 500, 'Subject'), 'grp' => lt_str($p['data']['grp'] ?? '', 40, 'Group')]; if (trim(strip_tags($d['body'])) === '') throw new ApiError('The template has no content'); $id = s($p['id'] ?? '');
  $dup = one('SELECT id FROM siakun_letter_tpl WHERE kind=? AND code=? AND lang=? AND name=? AND id<>? AND y_to IS NULL', [$k['code'], $code, $lang, $name, $id]); if ($dup) throw new ApiError('A template with this name, type and language already exists');
  if ($id !== '') { if (!one('SELECT id FROM siakun_letter_tpl WHERE id=?', [$id])) throw new ApiError('Template not found'); q('UPDATE siakun_letter_tpl SET kind=?,code=?,lang=?,name=?,active=?,data=?,updated_by=?,updated_at=? WHERE id=?', [$k['code'], $code, $lang, $name, empty($p['active']) ? 0 : 1, jenc($d), $u['username'], now6(), $id]); }
  else { $id = uuid4(); q('INSERT INTO siakun_letter_tpl(id,kind,code,lang,name,active,sort,data,updated_by,updated_at,y_from) VALUES(?,?,?,?,?,1,?,?,?,?,?)', [$id, $k['code'], $code, $lang, $name, $sort, jenc($d), $u['username'], now6(), $code === 'SK' ? 2027 : null]); }
  return $id;
}
$FN['siakun_letter_tpl_save'] = function (array $a) {
  $u = lt_user($a, ['Admin', 'Director']); $p = $a['p_tpl'] ?? []; if (!is_array($p)) throw new ApiError('Invalid data');
  return tx(function () use ($p, $u) { $id = lt_tpl_put($p, $u, (int)(val('SELECT MAX(sort) FROM siakun_letter_tpl') ?? 0) + 10); $r = one('SELECT * FROM siakun_letter_tpl WHERE id=?', [$id]); audit($u, 'letter', 'Letter template saved', $r['name'] . ' (' . $r['lang'] . ')'); return lt_tpl_out($r); });
};
// Isi template awal (sekali, Admin). Data dikirim dari luar repo.
$FN['siakun_letter_tpl_import'] = function (array $a) {
  $u = lt_user($a, ['Admin']); $rows = $a['p_rows'] ?? null; if (!is_array($rows) || !$rows) throw new ApiError('No data');
  return tx(function () use ($rows, $u) { if ((int)val('SELECT COUNT(*) FROM siakun_letter_tpl') > 0) throw new ApiError('Templates already exist'); foreach (array_values($rows) as $i => $p) { try { lt_tpl_put($p, $u, ($i + 1) * 10); } catch (ApiError $e) { throw new ApiError('Template ' . ($i + 1) . ': ' . $e->getMessage()); } } audit($u, 'letter', 'Letter templates imported', count($rows) . ' templates'); return ['count' => count($rows)]; });
};

// =====================================================================
//  CoA — samakan dengan Jurnal Kas Kecil AMS 2026 (sekali jalan; kode akun lama tidak diubah)
// =====================================================================
const COA_ADD_20261224 = [
  ['1-24100', 'Intangible Assets – Website', 1, '1-20000', 'Debit', 'website'],
  ['1-24900', 'Accum. Amortization – Website', 1, '1-20000', 'Credit', 'amortization'],
  ['1-21500', 'Leasehold Improvements', 1, '1-20000', 'Debit', 'leasehold'],
  ['1-22500', 'Accum. Depreciation – Leasehold Improvements', 1, '1-20000', 'Credit', 'depreciation – leasehold'],
  ['6-12300', 'Office Pantry & Meals', 6, null, 'Debit', 'pantry'],
  ['6-12400', 'Cleaning & Household Supplies', 6, null, 'Debit', 'cleaning'],
  ['6-12500', 'Small Office Equipment', 6, null, 'Debit', 'small office equipment'],
  ['6-12600', 'Building Service Charge & Security', 6, null, 'Debit', 'service charge'],
  ['6-19100', 'Donations & Community Dues', 6, null, 'Debit', 'donation'],
];
const COA_NOTES_20261224 = ['1-21500' => 'Renovation & installation of the rented shophouse: interior, kitchen set, curtains, PABX, electrical installation, PLN power upgrade, glass, WPC.',
  '6-12300' => 'Coffee, gallon water, staff meals.', '6-12500' => 'Small items below the asset threshold: cables, sockets, padlocks, kettle.', '6-12600' => 'Shophouse service charge (IPL), security dues.', '6-19100' => 'Neighbourhood (RT/RW) social dues.'];
const COA_ASSET_POLICY = 'Fixed asset policy: an item used for more than 1 year with a price of at least IDR 1,000,000 per unit is recorded as a fixed asset (items bought as one system, e.g. CCTV, count as one unit); below that it is expensed to 6-12500 and kept on the physical inventory list.';
const COA_JOURNAL_MAP = [['1-10001', '1-11100', ''], ['1-10002', '1-11200', ''], ['1-16001', '1-24100', ''], ['1-17001', '1-21100', 'printer, phone, CCTV, laptop, electronics'], ['1-17001', '1-21400', 'desk, chair, cabinet, whiteboard'],
  ['1-17002', '1-21500', ''], ['1-17091', '1-22100', 'per asset (office equipment)'], ['1-17091', '1-22400', 'per asset (furniture)'], ['2-20001', '2-21100', ''], ['6-60001', '6-11000', ''], ['6-60002', '6-12100', ''], ['6-60003', '6-12100', ''],
  ['6-60004', '6-18100', ''], ['6-60005', '6-12300', ''], ['6-60006', '6-12200', ''], ['6-60007', '6-12400', ''], ['6-60008', '6-12500', ''], ['6-60009', '6-14000', ''], ['6-60010', '6-12600', ''], ['6-60011', '6-16000', ''],
  ['6-60012', '6-15000', 'notary'], ['6-60012', '6-15100', 'PKP, KADIN, permits'], ['6-60013', '6-13000', ''], ['6-60014', '6-13200', ''], ['6-60015', '6-19100', ''], ['6-60016', '8-11000', ''], ['6-60017', '6-17000', '']];
function coa_migrate(): void {
  static $done = false; if ($done) return; $done = true;
  if (setting_get('coa_mig_20261224') !== null) return;
  $out = ['added' => [], 'existing' => []];
  tx(function () use (&$out) {
    $sort = (int)(val('SELECT MAX(sort) FROM siakun_accounts') ?? 0);
    foreach (COA_ADD_20261224 as [$code, $name, $cls, $parent, $nb, $kw]) {
      $ex = one('SELECT code,name FROM siakun_accounts WHERE code=?', [$code]);
      if (!$ex) { $sim = one('SELECT code,name FROM siakun_accounts WHERE LOWER(name)=LOWER(?) OR (LOWER(name) LIKE ? AND class=?) LIMIT 1', [$name, '%' . strtolower($kw) . '%' . ($code === '1-24900' ? 'website%' : ''), $cls]); if ($sim) $ex = $sim; }
      if ($ex) { $out['existing'][] = $code . ' → uses ' . $ex['code'] . ' ' . $ex['name']; continue; }
      if ($parent && !one('SELECT code FROM siakun_accounts WHERE code=?', [$parent])) $parent = null;
      $sort += 10;
      q('INSERT INTO siakun_accounts(code,name,class,kind,parent_code,normal_balance,is_cash_bank,active,sort,notes,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,\'Detail\',?,?,0,1,?,?,\'system\',?,\'system\',?)',
        [$code, $name, $cls, $parent, $nb, $sort, COA_NOTES_20261224[$code] ?? '', now6(), now6()]);
      $out['added'][] = $code . ' ' . $name;
    }
    $out['total'] = (int)val('SELECT COUNT(*) FROM siakun_accounts');
    setting_put('coa_mig_20261224', jenc($out + ['at' => now6()]));
    setting_put('coa_journal_map', jenc(COA_JOURNAL_MAP));
    setting_put('coa_asset_policy', COA_ASSET_POLICY);
    q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['coa_' . rand_hex(12), now6(), 'system', 'System', 'System', 'CoA aligned with petty cash journal', 'Added: ' . implode('; ', $out['added']) . ($out['existing'] ? ' | Existing: ' . implode('; ', $out['existing']) : ''), now6()]);
  });
}
// Akun baru 24 Des 2026 (sekali jalan): E-Money (Flazz) dan Due to Employees. Kode yang sudah dipakai akun lain tidak pernah diubah (dicatat di 'conflict').
// Kasbon karyawan memakai 1-12400 Employee Advances yang sudah ada (tidak dibuat akun kembar).
function coa_migrate_cash(): void {
  static $done = false; if ($done) return; $done = true;
  if (setting_get('coa_mig_cash_v1') !== null) return;
  tx(function () {
    $out = ['added' => [], 'conflict' => []];
    foreach ([['1-11400', 'E-Money (Flazz)', 1, '1-11300', 'Debit', 1, 'Company e-money card (Flazz). Top-ups from petty cash are recorded with Cash Transfer.'],
              ['2-13600', 'Due to Employees', 2, '2-13500', 'Credit', 0, 'Money advanced to AMS by employees from their own pocket, to be repaid.']] as [$code, $name, $cls, $sib, $nb, $cash, $note]) {
      $ex = one('SELECT code,name FROM siakun_accounts WHERE code=? OR LOWER(TRIM(name))=LOWER(?)', [$code, $name]);
      if ($ex) { $out['conflict'][] = $ex['code'] . ' ' . $ex['name']; continue; }
      $sb = one('SELECT parent_code,sort FROM siakun_accounts WHERE code=?', [$sib]); // kelompok = sama dengan akun di atasnya
      q('INSERT INTO siakun_accounts(code,name,class,kind,parent_code,normal_balance,is_cash_bank,active,sort,notes,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,\'Detail\',?,?,?,1,?,?,\'system\',?,\'system\',?)',
        [$code, $name, $cls, $sb['parent_code'] ?? null, $nb, $cash, (int)($sb['sort'] ?? 0) + 5, $note, now6(), now6()]);
      $out['added'][] = $code . ' ' . $name;
    }
    setting_put('coa_mig_cash_v1', jenc($out + ['at' => now6()]));
    q('INSERT INTO siakun_audit_logs(event_id,event_time,username,user_name,role,action,detail,created_at) VALUES(?,?,?,?,?,?,?,?)', ['coa_' . rand_hex(12), now6(), 'system', 'System', 'System', 'CoA accounts added', 'Added: ' . implode('; ', $out['added']) . ($out['conflict'] ? ' | Not added, already in use: ' . implode('; ', $out['conflict']) : ''), now6()]);
  });
}
$FN['siakun_coa_info'] = function (array $a) {
  require_session($a['p_session_token'] ?? null); coa_migrate();
  return ['policy' => COA_ASSET_POLICY, 'map' => jdec(setting_get('coa_journal_map') ?? 'null') ?? COA_JOURNAL_MAP, 'migration' => jdec(setting_get('coa_mig_20261224') ?? 'null')];
};

// ----- menu User (Admin/Director): buat & atur user, tanpa self-register -----
function user_row_out(array $u): array {
  return ['username' => $u['username'], 'name' => $u['name'], 'job_title' => $u['job_title'] ?? '', 'email' => $u['email'], 'role' => $u['role'], 'is_finance' => is_finance($u), 'is_active' => (bool)$u['is_active'],
    'menu_access' => user_menus($u), 'google_email' => $u['google_email'], 'google_linked_at' => $u['google_linked_at'],
    'has_password' => !str_starts_with((string)$u['password_hash'], 'google-only:'), 'created_at' => $u['created_at']];
}
$FN['siakun_user_list'] = function (array $a) {
  require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return array_map('user_row_out', q('SELECT * FROM siakun_app_users ORDER BY is_active DESC, name')->fetchAll());
};
$FN['siakun_user_save'] = function (array $a) {
  $me = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $d = $a['p_user'] ?? []; if (!is_array($d)) throw new ApiError('Invalid data');
  return tx(function () use ($d, $me) {
    $isNew = empty($d['existing']);
    $un = strtolower(trim(s($d['username'] ?? '')));
    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $un)) throw new ApiError('Username must be 3–40 characters: letters, numbers, dot, dash or underscore');
    $old = one('SELECT * FROM siakun_app_users WHERE username=? FOR UPDATE', [$un]);
    if ($isNew && $old) throw new ApiError('Username ' . $un . ' is already used');
    if (!$isNew && !$old) throw new ApiError('User not found');
    $name = trim(s($d['name'] ?? '')); if ($name === '') throw new ApiError('Name is required');
    $jt = array_key_exists('job_title', $d) ? preg_replace('/\s+/u', ' ', trim(s($d['job_title']))) : (string)($old['job_title'] ?? '');
    if (ulen($jt) > 150) throw new ApiError('Job Title is too long');
    $em = strtolower(trim(s($d['email'] ?? '')));
    if ($em === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) throw new ApiError('A valid email is required (used for Google login)');
    if (one('SELECT username FROM siakun_app_users WHERE (LOWER(email)=? OR LOWER(google_email)=?) AND username<>? LIMIT 1', [$em, $em, $un])) throw new ApiError($em . ' is already used by another user');
    $role = s($d['role'] ?? 'Staff'); if (!in_array($role, ROLES, true)) throw new ApiError('Invalid role');
    if ($me['role'] !== 'Admin' && ($role === 'Admin' || ($old && $old['role'] === 'Admin'))) throw new ApiError('Only an Admin can create or change Admin users');
    $active = !isset($d['is_active']) || !empty($d['is_active']);
    if ($old && $un === $me['username'] && (!$active || $role !== $me['role'])) throw new ApiError('You cannot deactivate yourself or change your own role');
    $fin = $role !== 'Finance' && (array_key_exists('finance_role', $d) ? !empty($d['finance_role']) : !empty($old['finance_role'])) ? 1 : 0;
    if ($old && $un === $me['username'] && ($fin === 1) !== !empty($old['finance_role'])) throw new ApiError('You cannot change your own Finance role');
    $menus = null;
    if (in_array($role, ['Staff', 'Finance'], true)) { $m = $d['menu_access'] ?? []; $menus = json_encode(array_values(array_intersect(MENU_IDS, is_array($m) ? $m : []))); }
    $pw = (string)($d['password'] ?? '');
    if ($pw !== '' && strlen($pw) < 8) throw new ApiError('Password must be at least 8 characters');
    $hash = $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : null;
    if ($isNew) {
      q('INSERT INTO siakun_app_users(username,user_id,password_hash,role,name,is_active,must_change_password,email,menu_access,registration_method,created_at,updated_at,job_title,finance_role) VALUES(?,?,?,?,?,?,0,?,?,?,?,?,?,?)',
        [$un, 'u_' . rand_hex(8), $hash ?? ('google-only:' . password_hash(rand_hex(32), PASSWORD_DEFAULT)), $role, $name, $active ? 1 : 0, $em, $menus, 'admin', now6(), now6(), $jt, $fin]);
      audit($me, 'user', 'Create user', $un . ' (' . $role . ($fin ? ' + Finance' : '') . ', ' . $em . ')');
    } else {
      $emChanged = strtolower((string)$old['email']) !== $em;
      q('UPDATE siakun_app_users SET name=?, job_title=?, email=?, role=?, is_active=?, menu_access=?, finance_role=?, updated_at=?' . ($emChanged ? ', google_email=NULL, google_linked_at=NULL' : '') . ($hash ? ', password_hash=?' : '') . ' WHERE username=?',
        array_merge([$name, $jt, $em, $role, $active ? 1 : 0, $menus, $fin, now6()], $hash ? [$hash] : [], [$un]));
      if (!$active) q('DELETE FROM siakun_sessions WHERE username=?', [$un]);
      audit($me, 'user', 'Update user', $un . ' (' . $role . ($fin ? ' + Finance' : '') . ', ' . ($active ? 'active' : 'inactive') . ($hash ? ', password reset' : '') . ')');
    }
    return user_row_out(one('SELECT * FROM siakun_app_users WHERE username=?', [$un]));
  });
};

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
  $rmax = reg_max('Q', $y); if ($rmax !== null && ($max === null || $rmax > (int)$max)) $max = $rmax;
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
      $rmax = reg_max('Q', $y); if ($rmax !== null && ($max === null || $rmax > (int)$max)) $max = $rmax;
      $n = max($last, $max === null ? 100 : (int)$max) + 1;
      q("UPDATE siakun_doc_counters SET last_no=? WHERE doc_type='Q' AND year=?", [$n, $y]);
      $nid = uuid4();
      q('INSERT INTO siakun_quotations(id,year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,0,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$nid, $y, $n, $sales, q_number($n, 0, $sales, $d), $d, $to, $subj, 'Draft', $gt, jenc($doc), $u['username'], now6(), $u['username'], now6()]);
      reg_issue('Q', $y, $n, q_number($n, 0, $sales, $d), $d, (string)$to, (string)$subj, 'quote', $nid, $u['username'], $sales);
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
      reg_void($r['id'], $r['number'], 'system');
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
  $pf = []; if (one("SHOW COLUMNS FROM siakun_files LIKE 'kind'")) foreach (q("SELECT id,doc_id,name,created_by,created_at FROM siakun_files WHERE kind='nonpkp' ORDER BY created_at")->fetchAll() as $x) $pf[$x['doc_id']][] = ['id' => $x['id'], 'name' => $x['name'], 'by' => $x['created_by'], 'at' => $x['created_at']];
  $use = contact_usage_all(); $low = fn($x) => ulower(trim((string)$x, ' '));
  return array_map(function ($r) use ($use, $low, $pf) {
    $q = array_keys(($use['q_id'][$r['id']] ?? []) + ($use['q_name'][$low($r['name'])] ?? [])); sort($q, SORT_STRING);
    $n = array_merge($q, array_keys($use['doc'][$r['id']] ?? []));
    return row_c($r) + ['proofs' => $pf[$r['id']] ?? [], 'used_in' => $n ? implode(', ', $n) : null];
  }, $rows);
};
// Dokumen yang memakai satu kontak (untuk "Used in documents"), terbaru dulu. Aturan cocoknya sama dengan contact_usage().
$FN['siakun_contact_docs'] = function (array $a) {
  require_session($a['p_session_token'] ?? null); $c = one('SELECT id,name FROM siakun_contacts WHERE id=?', [s($a['p_id'] ?? '')]); if (!$c) throw new ApiError('Contact not found');
  $o = array_map(fn($r) => ['id' => $r['id'], 'type' => 'QUO', 'number' => $r['number'], 'date' => $r['doc_date'], 'status' => $r['status']], q("SELECT id,number,doc_date,status FROM siakun_quotations WHERE JSON_UNQUOTE(JSON_EXTRACT(data,'$.contact_id'))=? OR LOWER(TRIM(customer))=LOWER(TRIM(?))", [$c['id'], $c['name']])->fetchAll());
  foreach (q('SELECT id,doc_type,number,doc_date,ym,status FROM siakun_docs WHERE contact_id=?', [$c['id']])->fetchAll() as $r) $o[] = ['id' => $r['id'], 'type' => $r['doc_type'], 'number' => $r['number'], 'date' => $r['doc_date'], 'ym' => $r['ym'], 'status' => $r['status']];
  usort($o, fn($x, $y) => [(string)$y['date'], $y['number']] <=> [(string)$x['date'], $x['number']]); return $o;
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
    prf_refresh($u, $r); // status pajak berubah: dokumen PRF yang belum dibayar dihitung ulang
    return row_c($r) + ['proofs' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'by' => $x['created_by'], 'at' => $x['created_at']], contact_proofs($r['id'])), 'used_in' => contact_usage($r['id'], $r['name'])];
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

// ----- PR / PO / DO (Data Entry) -----
const DOC_TYPES = ['PR', 'PO', 'DO', 'CI', 'PRF', 'BPV', 'PCV'];
const DOC_START = ['PR' => 10000, 'PO' => 1000, 'DO' => 1000, 'CI' => 1000, 'PRF' => 0, 'BPV' => 0, 'PCV' => 0];
// PRF & BPV memakai pola FINA: 202612-AMS0001 dan BKAMS26/12/0001 (urut per tahun)
function doc_number(string $t, string $ym, int $base, int $rev): string {
  if ($t === 'PRF') return $ym . '-AMS' . sprintf('%04d', $base);
  if ($t === 'BPV') return 'BKAMS' . substr($ym, 2, 2) . '/' . substr($ym, 4, 2) . '/' . sprintf('%04d', $base);
  return $t . '-AMS-' . $ym . '-' . $base . ($rev > 0 ? ' Rev.' . $rev : '');
}
function row_d(array $r, bool $withSnap = false): array {
  $o = ['id' => $r['id'], 'doc_type' => $r['doc_type'], 'year' => (int)$r['year'], 'base_no' => (int)$r['base_no'], 'rev' => (int)$r['rev'], 'ym' => $r['ym'],
    'number' => $r['number'], 'doc_date' => $r['doc_date'], 'party' => $r['party'], 'contact_id' => $r['contact_id'], 'status' => $r['status'],
    'currency' => $r['currency'], 'total' => numout($r['total']), 'signed_date' => $r['signed_date'], 'data' => jdec($r['data']),
    'has_snapshot' => isset($r['has_snap']) ? (bool)$r['has_snap'] : ($r['snapshot'] ?? null) !== null,
    'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])];
  if ($withSnap) $o['snapshot'] = $r['snapshot'] ?? null;
  return $o;
}
function doc_type_arg($v): string { $t = strtoupper(s($v)); if (!in_array($t, DOC_TYPES, true)) throw new ApiError('Unknown document type'); return $t; }
function wib_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'); }
function rnd($v): float { return round((float)$v, 0, PHP_ROUND_HALF_UP); }
// Totals PO baru: (qty x price - disc) per item, diskon dokumen, PPN cara baru DPP Nilai Lain 11/12 x 12%
function po_totals(array $d): array {
  $sub = 0.0;
  foreach (($d['items'] ?? []) as $it) { if (!is_array($it)) continue; $sub += (float)numv(jtext($it['qty'] ?? 0) ?? 0) * (float)numv(jtext($it['price'] ?? 0) ?? 0) - (float)numv(jtext($it['disc'] ?? 0) ?? 0); }
  $sub = rnd($sub); $disc = rnd(numv(jtext($d['discount'] ?? 0) ?? 0)); $net = $sub - $disc;
  $mode = jtext($d['vat_mode'] ?? null) ?? 'dpp12';
  $dpp = 0.0; $vat = 0.0;
  if ($mode === 'dpp12') { $dpp = rnd($net * 11 / 12); $vat = rnd($dpp * 0.12); }
  elseif ($mode === 'vat11') { $vat = rnd($net * 0.11); }
  return ['subtotal' => $sub, 'discount' => $disc, 'net' => $net, 'dpp' => $dpp, 'vat' => $vat, 'total' => $net + $vat];
}
// PR: Purpose wajib; For Sale / Project wajib Selling Value (> 0) dan Sales Reference
function pr_purpose_error(array $d): ?string {
  $p = jtext($d['purpose'] ?? null) ?? '';
  if ($p !== 'sale' && $p !== 'internal') return 'Purpose is required';
  if ($p === 'sale') {
    if (!((float)numv(jtext($d['selling_value'] ?? 0) ?? 0) > 0)) return 'Selling Value is required';
    if (trim(s(jtext($d['sales_ref'] ?? null) ?? '')) === '') return 'Sales Reference is required';
  }
  return null;
}
function pr_total(array $d): float { $t = 0.0; foreach (($d['items'] ?? []) as $it) { if (!is_array($it)) continue; $t += (float)numv(jtext($it['qty'] ?? 0) ?? 0) * (float)numv(jtext($it['price'] ?? 0) ?? 0); } return rnd($t); }
function doc_get_lock(string $id): array { $r = one('SELECT * FROM siakun_docs WHERE id=? FOR UPDATE', [$id]); if (!$r) throw new ApiError('Document not found'); return $r; }

$FN['siakun_doc_list'] = function (array $a) {
  $GLOBALS['__u'] = require_session($a['p_session_token'] ?? null); num_fina_v1(); zip_ams_v1(); sign_docs_v1(); sign_docs_v2(); prf_attn_v1(); prf_attn_v2(); sign_trace_off(); prf_due_v1(); prf_due_v2(); prf_docs_v2(); prf_cbd_old_v1();
  $t = ($a['p_type'] ?? null) === null || $a['p_type'] === '' ? null : doc_type_arg($a['p_type']);
  $cols = 'id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,created_by,created_at,updated_by,updated_at,(snapshot IS NOT NULL) AS has_snap';
  $rows = $t === null ? q("SELECT $cols FROM siakun_docs ORDER BY doc_type, year DESC, base_no DESC, rev DESC")->fetchAll()
                      : q("SELECT $cols FROM siakun_docs WHERE doc_type=? ORDER BY year DESC, base_no DESC, rev DESC", [$t])->fetchAll();
  $rows = array_values(array_filter($rows, fn($r) => can_menu($GLOBALS['__u'], doc_menu($r['doc_type']))));
  return array_map('row_d', $rows);
};
$FN['siakun_doc_get'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $r = one('SELECT * FROM siakun_docs WHERE id=?', [s($a['p_id'] ?? null)]);
  if (!$r) throw new ApiError('Document not found');
  need_menu($u, doc_menu($r['doc_type']));
  return row_d($r, true);
};
$FN['siakun_doc_next_number'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  $t = doc_type_arg($a['p_type'] ?? null);
  $d = datev(s($a['p_date'] ?? null)) ?? wib_today();
  $y = (int)substr($d, 0, 4);
  $last = val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=?', [$t, $y]);
  $max = val('SELECT MAX(base_no) FROM siakun_docs WHERE doc_type=? AND year=?', [$t, $y]);
  $n = max($last === null ? DOC_START[$t] : (int)$last, $max === null ? DOC_START[$t] : (int)$max, reg_max($t, $y) ?? 0) + 1;
  return doc_number($t, substr($d, 0, 4) . substr($d, 5, 2), $n, 0);
};
$FN['siakun_doc_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $t = doc_type_arg($a['p_type'] ?? null);
  $doc = $a['p_doc'] ?? []; if (!is_array($doc)) $doc = [];
  unset($doc['legacy'], $doc['source_tab']);
  $d = datev(jtext($doc['date'] ?? null));
  if ($t !== 'DO' && $t !== 'CI' && $d === null) throw new ApiError('Date is required');
  $cur = strtoupper(trim(s(jtext($doc['currency'] ?? null) ?? ''))) ?: 'IDR';
  $contact = null; $total = 0.0;
  if ($t === 'PR') {
    $party = trim(s(jtext($doc['user'] ?? null) ?? ''));
    if (!is_array($doc['items'] ?? null) || !$doc['items']) throw new ApiError('Add at least one item');
    if ($e = pr_purpose_error($doc)) throw new ApiError($e);
    if (($doc['purpose'] ?? '') !== 'sale') unset($doc['selling_value'], $doc['sales_ref'], $doc['sales_ref_qid']);
    $total = pr_total($doc);
  } elseif ($t === 'PO') {
    $sup = is_array($doc['supplier'] ?? null) ? $doc['supplier'] : [];
    $party = trim(s(jtext($sup['name'] ?? null) ?? ''));
    if ($party === '') throw new ApiError('Supplier is required');
    $contact = nullif(trim(s(jtext($sup['contact_id'] ?? null) ?? '')));
    if ($contact !== null && !one('SELECT 1 FROM siakun_contacts WHERE id=?', [$contact])) throw new ApiError('Supplier contact not found');
    $prId = trim(s(jtext($doc['pr_id'] ?? null) ?? ''));
    if ($prId === '') throw new ApiError('A PO must be created from a PR. Choose the PR first.');
    $pr = one("SELECT * FROM siakun_docs WHERE id=? AND doc_type='PR'", [$prId]);
    if (!$pr) throw new ApiError('PR not found');
    if ($pr['status'] === 'Cancelled') throw new ApiError('This PR is cancelled. A PO cannot be made from it');
    $doc['pr_number'] = $pr['number']; $doc['pr_base'] = (int)$pr['base_no'];
    if (!is_array($doc['items'] ?? null) || !$doc['items']) throw new ApiError('Add at least one item');
    $tt = po_totals($doc); $total = $tt['total']; $doc['totals'] = $tt;
  } elseif ($t === 'CI') {
    // Commercial Invoice (lampiran DO, untuk bea cukai): bukan tagihan, tidak masuk piutang/jurnal/pajak
    $cn = is_array($doc['consignee'] ?? null) ? $doc['consignee'] : [];
    $party = trim(s(jtext($cn['company'] ?? null) ?? ''));
    if ($party === '') throw new ApiError('Consignee company is required');
    if (!is_array($doc['sections'] ?? null)) $doc['sections'] = [];
    $total = ci_total($doc); $cur = 'IDR';
  } else {
    $dt = is_array($doc['deliver_to'] ?? null) ? $doc['deliver_to'] : [];
    $party = trim(s(jtext($dt['name'] ?? null) ?? ''));
    if ($party === '') throw new ApiError('"Deliver to" name is required');
    if (!is_array($doc['sections'] ?? null)) $doc['sections'] = [];
  }
  $id = $a['p_id'] ?? null; if ($id === '') $id = null;
  return tx(function () use ($u, $t, $doc, $d, $cur, $contact, $total, $party, $id) {
    if ($id === null && $t === 'CI') throw new ApiError('Create the CI from its Delivery Order (Create CI)');
    if ($id === null) $doc['sign'] = doc_sgn($t, $doc, null, $u['username']);
    if ($id === null) {
      $dd = $d ?? wib_today(); $y = (int)substr($dd, 0, 4); $ym = substr($dd, 0, 4) . substr($dd, 5, 2);
      q('INSERT IGNORE INTO siakun_doc_counters(doc_type,year,last_no) VALUES(?,?,?)', [$t, $y, DOC_START[$t]]);
      $last = (int)val('SELECT last_no FROM siakun_doc_counters WHERE doc_type=? AND year=? FOR UPDATE', [$t, $y]);
      $max = val('SELECT MAX(base_no) FROM siakun_docs WHERE doc_type=? AND year=?', [$t, $y]);
      ensure_reg_schema();
      $n = max($last, $max === null ? DOC_START[$t] : (int)$max, reg_max($t, $y) ?? 0) + 1;
      q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=?', [$n, $t, $y]);
      $nid = uuid4();
      q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,0,?,?,?,?,?,?,?,?,NULL,?,NULL,?,?,?,?)',
        [$nid, $t, $y, $n, $ym, doc_number($t, $ym, $n, 0), $d, $party, $contact, 'Draft', $cur, $total, jenc($doc), $u['username'], now6(), $u['username'], now6()]);
      reg_issue($t, $y, $n, doc_number($t, $ym, $n, 0), $d, $party, '', 'docs', $nid, $u['username']);
      audit($u, 'doc', $t . ' created', doc_number($t, $ym, $n, 0));
      return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$nid]));
    }
    $r = doc_get_lock($id);
    if ($r['doc_type'] !== $t) throw new ApiError('Wrong document type');
    if ($r['status'] !== 'Draft') throw new ApiError($r['number'] . ' is ' . $r['status'] . ' and locked. Create a revision to change it.');
    $doc['sign'] = doc_sgn($t, $doc, $r, $u['username']); if ($t === 'CI') unset($doc['sign']);
    $ym = $r['ym'];
    if ($t !== 'CI' && (int)$r['rev'] === 0 && $d !== null && substr($d, 0, 4) === (string)$r['year']) $ym = substr($d, 0, 4) . substr($d, 5, 2);
    if ($t === 'CI') { $old = jdec($r['data']); foreach (['do_id', 'do_number'] as $k) $doc[$k] = $old[$k] ?? null; }
    q('UPDATE siakun_docs SET ym=?, number=?, doc_date=?, party=?, contact_id=?, currency=?, total=?, data=?, updated_by=?, updated_at=? WHERE id=?',
      [$ym, doc_number($t, $ym, (int)$r['base_no'], (int)$r['rev']), $d, $party, $contact, $cur, $total, jenc($doc), $u['username'], now6(), $id]);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$id]));
  });
};
$FN['siakun_doc_set_status'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $st = s($a['p_status'] ?? null);
  if (!in_array($st, ['Signed', 'Cancelled'], true)) throw new ApiError('Invalid status');
  $sd = datev(s($a['p_signed_date'] ?? null));
  return tx(function () use ($a, $u, $st, $sd) {
    $r = doc_get_lock(s($a['p_id'] ?? null));
    if ($st === 'Signed') {
      if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be marked as Signed');
      if ($sd === null && in_array($r['doc_type'], ['PR', 'PO'], true)) throw new ApiError($r['doc_type'] === 'PR' ? 'Approved Date is required' : 'Signed date is required');
      if ($r['doc_type'] === 'PR') { $dd = jdec($r['data']); if (is_array($dd) && ($e = pr_purpose_error($dd))) throw new ApiError($e); }
      q('UPDATE siakun_docs SET status=?, signed_date=?, updated_by=?, updated_at=? WHERE id=?', ['Signed', $sd, $u['username'], now6(), $r['id']]);
    } else {
      if (!in_array($r['status'], ['Draft', 'Signed'], true)) throw new ApiError('This document can no longer be cancelled');
      q('UPDATE siakun_docs SET status=?, updated_by=?, updated_at=? WHERE id=?', ['Cancelled', $u['username'], now6(), $r['id']]);
    }
    audit($u, 'doc', $r['doc_type'] . ' ' . $st, $r['number']);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_doc_set_signed_date'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  $sd = datev(s($a['p_signed_date'] ?? null));
  return tx(function () use ($a, $u, $sd) {
    $r = doc_get_lock(s($a['p_id'] ?? null));
    if ($r['status'] === 'Draft') throw new ApiError('Mark the document as Signed first');
    q('UPDATE siakun_docs SET signed_date=?, updated_by=?, updated_at=? WHERE id=?', [$sd, $u['username'], now6(), $r['id']]);
    audit($u, 'doc', $r['doc_type'] . ' signed date', $r['number'] . ' = ' . ($sd ?? '(empty)'));
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
$FN['siakun_doc_revise'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $o = doc_get_lock(s($a['p_id'] ?? null));
    if ($o['status'] === 'Draft') throw new ApiError('Still a Draft — edit it directly, no revision needed');
    if ($o['status'] !== 'Signed') throw new ApiError('Only a Signed document can be revised');
    $nr = (int)val('SELECT MAX(rev)+1 FROM siakun_docs WHERE doc_type=? AND year=? AND base_no=?', [$o['doc_type'], $o['year'], $o['base_no']]);
    $data = jdec(zip_fix((string)$o['data'])); if (!is_array($data)) $data = [];
    $wasLegacy = !empty($data['legacy']);
    unset($data['legacy'], $data['source_tab'], $data['reg']);
    if ($o['doc_type'] === 'PO') { $m = sign_user($u['username']); $data['sign'] = ['applied' => $m['name'], 'applied_title' => $m['title']] + (is_array($data['sign'] ?? null) ? $data['sign'] : []); }
    $data['revised_from'] = $o['number']; $data['_prev_status'] = $o['status'];
    if ($wasLegacy) $data['from_excel'] = true;
    $d = wib_today(); $data['date'] = $d;
    $nid = uuid4();
    q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,?,NULL,?,?,?,?)',
      [$nid, $o['doc_type'], $o['year'], $o['base_no'], $nr, $o['ym'], doc_number($o['doc_type'], $o['ym'], (int)$o['base_no'], $nr), $d, $o['party'], $o['contact_id'], 'Draft', $o['currency'], $o['total'], jenc($data), $u['username'], now6(), $u['username'], now6()]);
    q("UPDATE siakun_docs SET status='Revised', updated_by=?, updated_at=? WHERE id=?", [$u['username'], now6(), $o['id']]);
    audit($u, 'doc', $o['doc_type'] . ' revised', $o['number'] . ' -> Rev.' . $nr);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$nid]));
  });
};
// ----- Kurs untuk PR/PO bukan IDR (hanya untuk total IDR di daftar; dokumen tetap mata uang aslinya) -----
$FN['siakun_doc_set_fx'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null, ['Admin', 'Director']);
  return tx(function () use ($a, $u) {
    $r = doc_get_lock(s($a['p_id'] ?? null));
    if (!in_array($r['doc_type'], ['PR', 'PO'], true)) throw new ApiError('Exchange rate is only for PR/PO');
    if (strtoupper((string)$r['currency']) === 'IDR') throw new ApiError('This document is in IDR');
    $rate = (float)numv(jtext($a['p_rate'] ?? null) ?? 0);
    if ($rate <= 0) throw new ApiError('Exchange Rate is required');
    $st = s($a['p_status'] ?? 'Estimate'); if (!in_array($st, ['Estimate', 'Actual'], true)) throw new ApiError('Rate Status must be Estimate or Actual');
    $d = jdec($r['data']); if (!is_array($d)) $d = [];
    $old = ($d['fx_rate'] ?? '') . ' ' . ($d['fx_status'] ?? '');
    $d['fx_rate'] = $rate; $d['fx_status'] = $st; $d['fx_source'] = trim(s(jtext($a['p_source'] ?? null) ?? '')); $d['fx_set_by'] = $u['username']; $d['fx_set_at'] = now6();
    q('UPDATE siakun_docs SET data=?, updated_by=?, updated_at=? WHERE id=?', [jenc($d), $u['username'], now6(), $r['id']]);
    audit($u, 'doc', 'Exchange rate', $r['number'] . ': ' . trim($old) . ' → ' . $rate . ' ' . $st . ($d['fx_source'] ? ' (' . $d['fx_source'] . ')' : ''));
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$r['id']]));
  });
};
// ----- Commercial Invoice (CI) dari DO -----
function ci_amount($it): ?float { if (!is_array($it)) return null; $v = jtext($it['unit_value'] ?? null); if ($v === null || trim((string)$v) === '') return null; return rnd((float)numv(jtext($it['qty'] ?? 0) ?? 0) * (float)numv($v)); }
function ci_total(array $d): float { $t = 0.0; foreach (($d['sections'] ?? []) as $sec) foreach ((is_array($sec['items'] ?? null) ? $sec['items'] : []) as $it) { $a = ci_amount($it); if ($a !== null) $t += $a; } return rnd($t); }
// Harga satuan (belum PPN) dari PO asal item: versi terakhir yang Signed
function ci_po_price(array $it, array &$cache): array {
  $pid = trim(s(jtext($it['po_id'] ?? null) ?? '')); $pi = (int)($it['po_item'] ?? 0);
  if ($pid === '' && empty($it['po_base'])) return [null, 'No PO linked'];
  $p = $pid !== '' ? one('SELECT year, base_no FROM siakun_docs WHERE id=? AND doc_type=\'PO\'', [$pid]) : null;
  if (!$p) return [null, 'No PO linked'];
  $k = $p['year'] . '-' . $p['base_no'];
  if (!array_key_exists($k, $cache)) $cache[$k] = one("SELECT number, currency, data FROM siakun_docs WHERE doc_type='PO' AND year=? AND base_no=? AND status='Signed' ORDER BY rev DESC LIMIT 1", [$p['year'], $p['base_no']]);
  $po = $cache[$k];
  if (!$po) return [null, 'PO not signed yet'];
  if (strtoupper((string)$po['currency']) !== 'IDR') return [null, 'PO in ' . $po['currency']];
  $pd = jdec($po['data']); $items = $pd['items'] ?? [];
  // Nilai = harga PO setelah diskon, belum PPN: diskon per item dikurangi di barisnya, diskon dokumen dibagi rata (proporsional) ke semua baris PO
  $num = function ($v) { return (float)numv(jtext($v ?? 0) ?? 0); };
  $lineNet = function ($x) use ($num) { return $num($x['qty'] ?? 0) * $num($x['price'] ?? 0) - $num($x['disc'] ?? 0); };
  $sub = 0.0; foreach ($items as $x) if (is_array($x)) $sub += $lineNet($x);
  $ddisc = $num($pd['discount'] ?? 0);
  $f = ($sub > 0 && $ddisc > 0) ? ($sub - $ddisc) / $sub : 1.0;
  $dn = ($ddisc > 0 && $sub > 0) ? ' · after PO discount ' . rtrim(rtrim(number_format($ddisc / $sub * 100, 2, '.', ''), '0'), '.') . '%' : '';
  // satu item DO dari beberapa baris PO (po_items, mis. Ferrule 2 baris pack): nilai = jumlah total baris PO
  if (is_array($it['po_items'] ?? null) && $it['po_items']) {
    $line = 0.0; foreach ($it['po_items'] as $n) { $n = (int)$n; if (!isset($items[$n - 1])) return [null, 'PO item not matched (' . $po['number'] . ')']; $line += $lineNet($items[$n - 1]) * $f; }
    $line = rnd($line); $dq = $num($it['qty'] ?? 0); if ($dq <= 0) return [null, 'Qty is empty'];
    return [round($line / $dq, 6), null, $po['number'], 'line', $po['number'] . '#' . implode('+', $it['po_items']), $line, $dn];
  }
  if ($pi < 1 || !isset($items[$pi - 1])) return [null, 'PO item not matched (' . $po['number'] . ')'];
  $pit = $items[$pi - 1];
  // satuan harus sama (atau setara, mis. Length = Btg, Ea = Pcs) atau jumlahnya sama
  $grp = function ($u) { $u = strtolower(trim((string)$u)); foreach ([['length', 'btg', 'batang', 'lonjor'], ['ea', 'pcs', 'pc', 'unit', 'units', 'buah', 'bh'], ['m', 'meter', 'mtr']] as $g) if (in_array($u, $g, true)) return $g[0]; return $u; };
  $dq = $num($it['qty'] ?? 0); $pq = $num($pit['qty'] ?? 0);
  // satuan DO beda dengan PO (mis. Can vs Ltr, Pcs vs Lot): ikut nilai baris PO — total baris PO (setelah diskon) dibagi qty DO
  if ($grp($it['unit'] ?? '') !== $grp($pit['unit'] ?? '') && abs($dq - $pq) > 0.0001) {
    if ($dq <= 0) return [null, 'Qty is empty'];
    $line = rnd($lineNet($pit) * $f);
    return [round($line / $dq, 6), null, $po['number'], 'line', $po['number'] . '#' . $pi, $line, $dn];
  }
  $unit = $pq > 0 ? $lineNet($pit) / $pq : $num($pit['price'] ?? 0);
  return [round($unit * $f, 6), null, $po['number'], 'unit', $po['number'] . '#' . $pi, null, $dn];
}
$FN['siakun_ci_create'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $do = doc_get_lock(s($a['p_do_id'] ?? null));
    if ($do['doc_type'] !== 'DO') throw new ApiError('Not a Delivery Order');
    if (in_array($do['status'], ['Cancelled', 'Revised'], true)) throw new ApiError($do['number'] . ' is ' . $do['status']);
    $ex = one("SELECT number FROM siakun_docs WHERE doc_type='CI' AND year=? AND base_no=? ORDER BY rev DESC LIMIT 1", [$do['year'], $do['base_no']]);
    if ($ex) throw new ApiError('This DO already has a CI: ' . $ex['number']);
    $dd = jdec($do['data']); if (!is_array($dd)) $dd = [];
    $dt = is_array($dd['deliver_to'] ?? null) ? $dd['deliver_to'] : []; $sh = is_array($dd['ship'] ?? null) ? $dd['ship'] : [];
    $cache = []; $secs = []; $lineUsed = [];
    foreach (($dd['sections'] ?? []) as $sec) {
      $items = [];
      foreach ((is_array($sec['items'] ?? null) ? $sec['items'] : []) as $it) {
        $row = ['no' => $it['no'] ?? '', 'desc' => $it['desc'] ?? '', 'qty' => $it['qty'] ?? '', 'unit' => $it['unit'] ?? '', 'remarks' => $it['remarks'] ?? '',
          'po_id' => $it['po_id'] ?? '', 'po_number' => $it['po_number'] ?? '', 'po_item' => $it['po_item'] ?? null];
        if (array_key_exists('ci_value', $it)) { $row['unit_value'] = (float)numv(jtext($it['ci_value']) ?? 0); $row['value_src'] = 'rule'; if (!empty($it['ci_remarks'])) $row['remarks'] = $it['ci_remarks']; }
        else {
          $pr = ci_po_price($it, $cache); $row['unit_value'] = $pr[0];
          if ($pr[0] === null) $row['flag'] = $pr[1];
          else {
            $row['value_src'] = $pr[2];
            // satu baris PO yang dipecah ke beberapa item DO (beda satuan): nilai baris di item pertama, item lain 0
            if (($pr[3] ?? '') === 'line') {
              $key = $pr[4];
              if (isset($lineUsed[$key])) { $row['unit_value'] = 0.0; $row['remarks'] = trim(($row['remarks'] !== '' ? $row['remarks'] . ' · ' : '') . 'Included in item ' . $lineUsed[$key]); }
              else { $lineUsed[$key] = $row['no']; $row['value_note'] = 'PO line total ' . number_format($pr[5], 0, '.', ',') . ($pr[6] ?? ''); }
            } elseif (!empty($pr[6])) $row['value_note'] = ltrim($pr[6], ' ·');
          }
        }
        $items[] = $row;
      }
      $secs[] = ['title' => $sec['title'] ?? '', 'items' => $items];
    }
    $dest = trim(s(jtext($dd['dest_label'] ?? null) ?? '')); $proj = trim(s(jtext($dt['project'] ?? null) ?? ''));
    $isBatam = stripos($dest . ' ' . ($dt['address'] ?? ''), 'batam') !== false;
    $plNo = 'PL-AMS-' . $do['ym'] . '-' . $do['base_no'];
    $doc = ['do_id' => $do['id'], 'do_number' => $do['number'], 'date' => '', 'print_mode' => 'lumpsum',
      'shipper' => ['company' => 'PT ANDRIKA MITRA SOLUSI', 'address' => "Ruko Venice Arcade, Jl. Boulevard Graha Raya Blok JD No. 15, Pakujaya, Serpong Utara, Kota Tangerang Selatan, Banten 15324", 'npwp' => '1000 0000 0866 0147'],
      'consignee' => ['company' => $dt['name'] ?? '', 'address' => str_replace("\n", ' ', (string)($dt['address'] ?? '')), 'npwp' => stripos((string)($dt['name'] ?? ''), 'ANDRIKA MITRA SOLUSI') !== false ? '1000 0000 0866 0147' : ''],
      'details' => ['project' => $proj, 'terms' => 'No commercial value (no sale)'],
      'shipment' => ['port_loading' => $isBatam ? 'Tanjung Priok, Jakarta' : '', 'destination' => $isBatam ? 'Batam (Free Trade Zone)' : $dest, 'vessel' => '', 'bl_no' => '', 'container_no' => $sh['container_no'] ?? ''],
      'sections' => $secs,
      'notes' => [
        'Value for customs purposes only. No sale: transfer of the company\'s own goods from the PT Andrika Mitra Solusi office to its ' . ($dest !== '' ? $dest . ' ' : '') . 'warehouse' . ($proj !== '' ? ' for the ' . $proj : '') . '.',
        'Values are PT Andrika Mitra Solusi purchase prices after supplier discounts, excluding VAT. Currency: IDR.',
        'Goods as per Delivery Order No. ' . $do['number'] . '. Weights and packages as per Packing List No. ' . $plNo . '.'],
      'authorized_by' => ''];
    $nid = uuid4(); $num = doc_number('CI', $do['ym'], (int)$do['base_no'], 0);
    q('INSERT INTO siakun_docs(id,doc_type,year,base_no,rev,ym,number,doc_date,party,contact_id,status,currency,total,signed_date,data,snapshot,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,0,?,?,NULL,?,NULL,?,?,?,NULL,?,NULL,?,?,?,?)',
      [$nid, 'CI', $do['year'], $do['base_no'], $do['ym'], $num, $doc['consignee']['company'], 'Draft', 'IDR', ci_total($doc), jenc($doc), $u['username'], now6(), $u['username'], now6()]);
    if (!one("SELECT id FROM siakun_doc_register WHERE uniq_key=?", [reg_key('CI', (int)$do['year'], (int)$do['base_no'])])) reg_issue('CI', (int)$do['year'], (int)$do['base_no'], $num, null, $doc['consignee']['company'], 'Commercial Invoice for ' . $do['number'], 'docs', $nid, $u['username']);
    audit($u, 'doc', 'CI created', $num . ' from ' . $do['number']);
    return row_d(one('SELECT * FROM siakun_docs WHERE id=?', [$nid]));
  });
};
$FN['siakun_doc_delete'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  return tx(function () use ($a, $u) {
    $r = one('SELECT * FROM siakun_docs WHERE id=? FOR UPDATE', [s($a['p_id'] ?? null)]);
    if (!$r) return false;
    if ($r['status'] !== 'Draft') throw new ApiError('Only a Draft can be deleted');
    q('DELETE FROM siakun_docs WHERE id=?', [$r['id']]);
    if ((int)$r['rev'] > 0) {
      q("UPDATE siakun_docs SET status='Signed' WHERE doc_type=? AND year=? AND base_no=? AND rev=? AND status='Revised'", [$r['doc_type'], $r['year'], $r['base_no'], (int)$r['rev'] - 1]);
    } else {
      q('UPDATE siakun_doc_counters SET last_no=? WHERE doc_type=? AND year=? AND last_no=?', [(int)$r['base_no'] - 1, $r['doc_type'], $r['year'], $r['base_no']]);
      reg_void($r['id'], $r['number'], $u['username']);
    }
    audit($u, 'doc', $r['doc_type'] . ' draft deleted', $r['number']);
    return true;
  });
};

// ----- Item List (Daftar Barang) -----
function item_key(string $n): string { $n = ulower(trim(preg_replace('/\s+/u', ' ', $n))); return substr(hash('sha256', $n), 0, 64); }
function item_row(array $r): array { return ['id' => $r['id'], 'code' => $r['code'], 'category' => $r['category'], 'seq' => (int)$r['seq'], 'name' => $r['name'], 'unit' => $r['unit'],
  'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'updated_by' => $r['updated_by'], 'updated_at' => iso($r['updated_at'])]; }
$FN['siakun_item_list'] = function (array $a) {
  require_session($a['p_session_token'] ?? null);
  return ['categories' => array_map(fn($r) => ['code' => $r['code'], 'name' => $r['name']], q('SELECT code,name FROM siakun_item_categories ORDER BY code')->fetchAll()),
          'items' => array_map('item_row', q('SELECT * FROM siakun_items ORDER BY category, seq')->fetchAll())];
};
$FN['siakun_item_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $it = $a['p_item'] ?? []; if (!is_array($it)) $it = [];
  $name = trim(preg_replace('/\s+/u', ' ', s(jtext($it['name'] ?? null) ?? '')));
  $unit = trim(s(jtext($it['unit'] ?? null) ?? ''));
  if ($name === '') throw new ApiError('Item name is required');
  $id = nullif(trim(s(jtext($it['id'] ?? null) ?? '')));
  return tx(function () use ($u, $it, $name, $unit, $id) {
    $dup = one('SELECT id, code FROM siakun_items WHERE name_key=?', [item_key($name)]);
    if ($dup && $dup['id'] !== $id) throw new ApiError('This item already exists: ' . $dup['code']);
    if ($id !== null) {
      if (!in_array($u['role'], ['Admin', 'Director'], true)) throw new ApiError('Access denied', 403);
      $r = one('SELECT * FROM siakun_items WHERE id=? FOR UPDATE', [$id]); if (!$r) throw new ApiError('Item not found');
      q('UPDATE siakun_items SET name=?, name_key=?, unit=?, updated_by=?, updated_at=? WHERE id=?', [$name, item_key($name), $unit, $u['username'], now6(), $id]);
      audit($u, 'item', 'Item updated', $r['code'] . ' ' . $name);
      return item_row(one('SELECT * FROM siakun_items WHERE id=?', [$id]));
    }
    $cat = strtoupper(trim(s(jtext($it['category'] ?? null) ?? '')));
    if (!one('SELECT 1 FROM siakun_item_categories WHERE code=?', [$cat])) throw new ApiError('Choose a category');
    $seq = (int)val('SELECT COALESCE(MAX(seq),0)+1 FROM siakun_items WHERE category=? FOR UPDATE', [$cat]);
    $code = 'AMS-' . $cat . '-' . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
    $nid = uuid4();
    q('INSERT INTO siakun_items(id,code,category,seq,name,name_key,unit,created_by,created_at,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
      [$nid, $code, $cat, $seq, $name, item_key($name), $unit, $u['username'], now6(), $u['username'], now6()]);
    audit($u, 'item', 'Item created', $code . ' ' . $name);
    return item_row(one('SELECT * FROM siakun_items WHERE id=?', [$nid]));
  });
};
$FN['siakun_item_category_save'] = function (array $a) {
  $u = require_session($a['p_session_token'] ?? null);
  $code = strtoupper(trim(s($a['p_code'] ?? null))); $name = trim(s($a['p_name'] ?? null));
  if (!preg_match('/^[A-Z]{2,6}$/', $code)) throw new ApiError('Category code must be 2–6 letters (e.g. VLV)');
  if ($name === '') throw new ApiError('Category full name is required');
  return tx(function () use ($u, $code, $name) {
    $ex = one('SELECT code FROM siakun_item_categories WHERE code=?', [$code]);
    if ($ex) {
      if (!in_array($u['role'], ['Admin', 'Director'], true)) throw new ApiError('Category ' . $code . ' already exists');
      q('UPDATE siakun_item_categories SET name=? WHERE code=?', [$name, $code]);
      audit($u, 'item', 'Item category renamed', $code . ' = ' . $name);
    } else {
      q('INSERT INTO siakun_item_categories(code,name,created_by,created_at) VALUES(?,?,?,?)', [$code, $name, $u['username'], now6()]);
      audit($u, 'item', 'Item category created', $code . ' = ' . $name);
    }
    return ['code' => $code, 'name' => $name];
  });
};

// =====================================================================
//  PINTU MASUK: POST /api.php  {"fn":"siakun_q_list","args":{...}}
// =====================================================================
// Cek hak akses menu sebelum fungsi dijalankan (Admin/Director selalu boleh).
// Daftar kontak/item/akun tetap bisa dibaca karena dipakai sebagai pilihan di form lain.
function menu_gate(string $fn, array $a): void {
  static $fixed = ['siakun_contact_save' => 'kontak', 'siakun_contact_delete' => 'kontak', 'siakun_account_save' => 'coa', 'siakun_account_delete' => 'coa',
    'siakun_item_save' => 'items', 'siakun_item_category_save' => 'items'];
  $menu = $fixed[$fn] ?? (str_starts_with($fn, 'siakun_q_') ? 'quotation' : (preg_match('/^siakun_(prf|bpv|pc|bk|file)_/', $fn) ? 'kas' : null));
  $isDoc = in_array($fn, ['siakun_doc_save', 'siakun_doc_next_number', 'siakun_doc_revise', 'siakun_doc_delete', 'siakun_doc_set_status', 'siakun_doc_set_signed_date', 'siakun_doc_set_fx', 'siakun_ci_create'], true);
  if ($menu === null && !$isDoc) return;
  $tok = $a['p_session_token'] ?? null; if ($tok === null) return; // fungsi sendiri yang menolak
  $u = require_session($tok);
  if ($menu !== null) { need_menu($u, $menu); return; }
  $cbBlock = fn($t) => in_array($t, CB_TYPES, true) ? throw new ApiError('Use the Cash & Bank menu for this document') : null;
  if (isset($a['p_type']) && $a['p_type'] !== '') { $t = doc_type_arg($a['p_type']); $cbBlock($t); need_menu($u, doc_menu($t)); return; }
  $id = s($a['p_id'] ?? ($a['p_do_id'] ?? null));
  if ($id !== null && $id !== '') { $t = val('SELECT doc_type FROM siakun_docs WHERE id=?', [$id]); if ($t) { $cbBlock((string)$t); need_menu($u, doc_menu((string)$t)); } }
}

// Banyak pembacaan dalam SATU permintaan: hosting memproses permintaan satu per satu, jadi 7 permintaan = 7x antre.
// Tiap panggilan tetap lewat pemeriksaan sesi & menu yang sama. etag sama dengan yang dipegang browser → {"s":1} tanpa isi.
const BATCH_FN = ['validate_session','doc_list','contact_list','account_list','coa_info','reg_list','item_list','q_list','pc_std_list','signer_list','setting_get','fx_today','pc_settings'];
$FN['siakun_batch'] = function (array $a) use (&$FN) {
  $calls = $a['calls'] ?? null; if (!is_array($calls) || count($calls) > 20) throw new ApiError('Invalid request');
  $out = [];
  foreach ($calls as $c) {
    try {
      $fn = (string)($c['fn'] ?? ''); $args = $c['args'] ?? [];
      if (!is_array($args) || !str_starts_with($fn, 'siakun_') || !in_array(substr($fn, 7), BATCH_FN, true)) throw new ApiError('Unknown function', 404);
      menu_gate($fn, $args);
      $j = jenc($FN[$fn]($args)); $e = md5($j);
      $out[] = $e === (string)($c['etag'] ?? '') ? '{"s":1}' : '{"e":"' . $e . '","b":' . $j . '}';
    } catch (ApiError $e) { $out[] = jenc(['err' => $e->getMessage()]);
    } catch (Throwable $e) { error_log('siakun api: ' . $e->getMessage()); $out[] = jenc(['err' => 'Server error. Please try again.']); }
  }
  return new RawJson(pack_images('[' . implode(',', $out) . ']'));
};
final class RawJson { public function __construct(public string $j) {} }
// Gambar yang sama persis (TTD/stempel di tiap quotation) dikirim sekali saja; browser menyusunnya kembali.
function pack_images(string $j): string {
  $img = []; $key = '@@' . rand_hex(8) . ':';
  $p = preg_replace_callback('~"(data:image/[a-z+.-]++;base64,[A-Za-z0-9+/=]{1500,}+)"~', function ($m) use (&$img, $key) { $img[$m[1]] ??= count($img); return '"' . $key . $img[$m[1]] . '"'; }, $j);
  return $p !== null && $img ? '{"__pack":' . jenc(array_keys($img)) . ',"k":' . jenc($key) . ',"d":' . $p . '}' : $j;
}
function send_json(string $j): void {
  if (strlen($j) > 1000 && function_exists('gzencode') && !ini_get('zlib.output_compression') && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
    $z = gzencode($j, 5); if ($z !== false) { header('Content-Encoding: gzip'); header('Vary: Accept-Encoding'); header('Content-Length: ' . strlen($z)); $j = $z; }
  }
  echo $j;
}

// Cron server: php api.php fx_fetch  (ambil kurs BI harian)
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'fx_fetch') { echo jenc(fx_fetch()), "\n"; exit(0); }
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
    menu_gate($fn, $args);
    $out = $FN[$fn]($args);
    header('X-App-Ms: ' . round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000)); //PERF
    send_json($out instanceof RawJson ? $out->j : jenc($out));
  } catch (ApiError $e) {
    http_response_code($e->http);
    echo jenc(['message' => $e->getMessage()]);
  } catch (Throwable $e) {
    error_log('siakun api: ' . $e->getMessage());
    http_response_code(500);
    echo jenc(['message' => 'Server error. Please try again.']);
  }
}
