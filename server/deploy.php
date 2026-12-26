<?php
// SiAkun — ambil versi terbaru dari GitHub ke folder aplikasi. Dijalankan cron tiap 5 menit. Push ke GitHub → beberapa menit kemudian live.
// Repo PRIVATE: lewat SSH dengan deploy key read-only. Kunci dibuat di server ini, hanya ada di siakun_private/deploy_key (di luar public_html, tidak pernah di repo).
// Cadangan HTTPS hanya berhasil selama repo masih publik. Kalau dua-duanya gagal, tidak ada file aplikasi yang disentuh: situs tetap memakai versi terakhir.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
umask(077);
$cfg = require __DIR__ . '/config.php';
$app = $cfg['app_dir'];
$repo = 'andrikagroup-hue/SiAkun'; $branch = $cfg['deploy_branch'] ?? 'main';
$lock = fopen(__DIR__ . '/deploy.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
$key = __DIR__ . '/deploy_key'; $kh = __DIR__ . '/deploy_known_hosts'; $bare = __DIR__ . '/deploy_repo.git'; $state = __DIR__ . '/deploy.sha';
$files = ['index.html' => 'index.html', 'server/api.php' => 'api.php', 'server/backup-latest.php' => 'backup-latest.php', 'server/htaccess.txt' => '.htaccess',
          'favicon.ico' => 'favicon.ico', 'assets/ams-logo.png' => 'assets/ams-logo.png', 'assets/ams-footer.png' => 'assets/ams-footer.png',
          'assets/xl-logo.png' => 'assets/xl-logo.png', 'assets/xl-logo-do.png' => 'assets/xl-logo-do.png', 'assets/xl-footer.png' => 'assets/xl-footer.png'];

function note(string $m): void { // pesan yang sama tidak ditulis berulang setiap 5 menit
  $f = __DIR__ . '/deploy.log'; $l = is_file($f) ? array_slice(file($f, FILE_IGNORE_NEW_LINES), -1) : [];
  if ($l && str_ends_with($l[0], ' ' . $m)) return;
  file_put_contents($f, date('c') . ' ' . $m . "\n", FILE_APPEND);
}
function find_bin(string $n, array $more = []): string {
  foreach (array_merge(["/usr/bin/$n", "/usr/local/bin/$n", "/bin/$n"], $more) as $p) if (@is_executable($p)) return $p;
  return '';
}
function run(array $cmd, ?string &$err = null): ?string {
  if (!function_exists('proc_open')) { $err = 'proc_open is disabled'; return null; }
  $env = ['HOME' => __DIR__, 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_SSH_COMMAND' => $GLOBALS['ssh_cmd'] ?? ''];
  $ef = tempnam(__DIR__, 'dep'); $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $ef, 'w']], $io, null, $env);
  if (!is_resource($p)) { @unlink($ef); $err = 'cannot start ' . basename($cmd[0]); return null; }
  $o = stream_get_contents($io[1]); fclose($io[1]); $c = proc_close($p); $err = trim((string)file_get_contents($ef)); unlink($ef);
  return $c === 0 ? (string)$o : null;
}
function get(string $url): ?string {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'siakun-deploy']);
  $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ($c === 200 && $r !== false) ? $r : null;
}

// ---------- 1) SSH dengan deploy key ----------
$git = find_bin('git', ['/usr/local/cpanel/3rdparty/bin/git', '/usr/local/cpanel/3rdparty/lib/path-bin/git', '/opt/cpanel/ea-git/root/usr/bin/git']); $ssh = find_bin('ssh'); $gen = find_bin('ssh-keygen');
$why = $git === '' ? 'git not found' : ($ssh === '' ? 'ssh not found' : ''); $sha = ''; $via = ''; $url = '';
if (!is_file($key) && $gen !== '') { run([$gen, '-q', '-t', 'ed25519', '-N', '', '-C', 'siakun-deploy-read-only', '-f', $key], $e); if (!is_file($key)) $why = 'key not created: ' . $e; }
if (!is_file($key) && $why === '') $why = 'ssh-keygen not found';
if ($why === '') {
  @chmod($key, 0600);
  // Kunci host resmi GitHub (docs.github.com, SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU): server lain ditolak
  $hk = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
  file_put_contents($kh, "github.com $hk\n[ssh.github.com]:443 $hk\n");
  $ssh_cmd = escapeshellarg($ssh) . ' -F /dev/null -i ' . escapeshellarg($key) . ' -o IdentitiesOnly=yes -o BatchMode=yes -o CheckHostIP=no -o LogLevel=ERROR -o StrictHostKeyChecking=yes -o HostKeyAlgorithms=ssh-ed25519 -o ConnectTimeout=15 -o UserKnownHostsFile=' . escapeshellarg($kh);
  $errs = [];
  foreach (isset($cfg['deploy_url']) ? [$cfg['deploy_url']] : ["ssh://git@github.com/$repo.git", "ssh://git@ssh.github.com:443/$repo.git"] as $u) { // port 443 kalau port 22 ditutup hosting
    $r = run([$git, 'ls-remote', $u, "refs/heads/$branch"], $e);
    if ($r !== null && preg_match('/^([0-9a-f]{40})\s/', $r, $m)) { $sha = $m[1]; $url = $u; $via = 'ssh'; break; }
    $errs[] = parse_url($u, PHP_URL_HOST) . ': ' . trim(explode("\n", (string)$e)[0]); // mis. "Permission denied (publickey)" = kunci belum dipasang di GitHub
  }
  if ($via === '') $why = implode(' | ', $errs);
}
// ---------- 2) cadangan: HTTPS tanpa kunci (hanya selama repo publik) ----------
if ($via === '') {
  $refs = get("https://github.com/$repo.git/info/refs?service=git-upload-pack");
  if ($refs && preg_match('/([0-9a-f]{40}) refs\/heads\/' . preg_quote($branch, '/') . '\n/', $refs, $m)) { $sha = $m[1]; $via = 'https'; }
}
$old = is_file($state) ? trim((string)file_get_contents($state)) : '';
// Keterangan untuk Admin: hanya kunci PUBLIK, jalur, dan nomor commit. Disimpan di folder private.
$status = function (string $live) use ($key, $git, $ssh, $via, $why): void {
  $t = __DIR__ . '/deploy-status.txt'; $pub = is_file("$key.pub") ? trim((string)file_get_contents("$key.pub")) : '-';
  file_put_contents("$t.tmp", 'checked: ' . date('c') . "\nlive commit: $live\nvia: " . ($via ?: 'none') . "\nssh: " . ($why ?: 'OK') . "\ngit: " . ($git ?: '-') . "\nssh bin: " . ($ssh ?: '-') . "\npublic key: $pub\n"); rename("$t.tmp", $t);
};
if ($sha === '') { note('cannot read latest commit: ' . $why); $status($old); exit(1); }
if ($old === $sha && !in_array('--force', $argv ?? [], true)) { $status($old); exit(0); }

// ---------- ambil semua file dulu; baru dipasang kalau lengkap ----------
if ($via === 'ssh') {
  if (!is_dir($bare) && run([$git, 'init', '-q', '--bare', $bare], $e) === null) { note("git init: $e"); exit(1); }
  if (run([$git, "--git-dir=$bare", 'fetch', '-q', '--depth', '1', $url, "+refs/heads/$branch:refs/heads/$branch"], $e) === null) { note("git fetch: $e"); exit(1); }
  $sha = trim((string)run([$git, "--git-dir=$bare", 'rev-parse', "refs/heads/$branch"], $e)); if (!preg_match('/^[0-9a-f]{40}$/', $sha)) { note("git rev-parse: $e"); exit(1); }
}
$got = [];
foreach ($files as $src => $dst) {
  $c = $via === 'ssh' ? run([$git, "--git-dir=$bare", 'cat-file', 'blob', "$sha:$src"], $e) : get("https://raw.githubusercontent.com/$repo/$sha/$src");
  if ($c === null || $c === '') { note("cannot get $src"); exit(1); }
  if (str_ends_with($dst, '.php') && !str_starts_with($c, '<?php')) { note("$src is not valid"); exit(1); }
  $got[$dst] = $c;
}
// Versi baru skrip ini hanya ditaruh di samping (deploy.next.php); dipasang oleh Admin lewat Users > Update status, setelah isinya cocok dengan DEPLOY_SHA di api.php
$next = $via === 'ssh' ? run([$git, "--git-dir=$bare", 'cat-file', 'blob', "$sha:server/deploy.php"], $e) : get("https://raw.githubusercontent.com/$repo/$sha/server/deploy.php");
if ($next !== null && str_starts_with($next, '<?php')) file_put_contents(__DIR__ . '/deploy.next.php', $next);
if (!is_dir("$app/assets")) { mkdir("$app/assets", 0755, true); chmod("$app/assets", 0755); }
foreach ($got as $dst => $c) { $tmp = "$app/$dst.tmp"; if (file_put_contents($tmp, $c) !== strlen($c)) { note("cannot write $dst"); exit(1); } chmod($tmp, 0644); rename($tmp, "$app/$dst"); }
file_put_contents($state, $sha);
note("deployed $sha via $via"); $status($sha);
echo "deployed $sha via $via\n";
