<?php
// SiAkun — ambil versi terbaru dari GitHub (repo publik andrikagroup-hue/SiAkun) ke folder aplikasi.
// Dijalankan cron tiap 5 menit. Cara kerja push tetap sama: push ke GitHub → beberapa menit kemudian live.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
$app = $cfg['app_dir'];
$repo = 'andrikagroup-hue/SiAkun'; $branch = $cfg['deploy_branch'] ?? 'main';
function get(string $url): ?string {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'siakun-deploy']);
  $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ($c === 200 && $r !== false) ? $r : null;
}
// Commit terbaru: lewat git smart-HTTP (tidak kena batas API GitHub yang dibagi dengan pengguna lain di IP hosting).
// Cadangan: API GitHub.
$sha = '';
$refs = get("https://github.com/$repo.git/info/refs?service=git-upload-pack");
if ($refs && preg_match('/([0-9a-f]{40}) refs\/heads\/' . preg_quote($branch, '/') . '\n/', $refs, $m)) $sha = $m[1];
if ($sha === '') { $info = get("https://api.github.com/repos/$repo/commits/$branch"); if ($info) $sha = json_decode($info, true)['sha'] ?? ''; }
if (!preg_match('/^[0-9a-f]{40}$/', $sha)) { file_put_contents(__DIR__ . '/deploy.log', date('c') . " cannot read latest commit\n", FILE_APPEND); exit(1); }
$state = __DIR__ . '/deploy.sha';
if (is_file($state) && trim(file_get_contents($state)) === $sha && !in_array('--force', $argv ?? [], true)) exit(0);
$files = ['index.html' => 'index.html', 'server/api.php' => 'api.php', 'server/backup-latest.php' => 'backup-latest.php', 'server/htaccess.txt' => '.htaccess',
          'favicon.ico' => 'favicon.ico', 'assets/ams-logo.png' => 'assets/ams-logo.png', 'assets/ams-footer.png' => 'assets/ams-footer.png',
          'assets/xl-logo.png' => 'assets/xl-logo.png', 'assets/xl-logo-do.png' => 'assets/xl-logo-do.png', 'assets/xl-footer.png' => 'assets/xl-footer.png'];
$got = [];
foreach ($files as $src => $dst) {
  $c = get("https://raw.githubusercontent.com/$repo/$sha/$src");
  if ($c === null || $c === '') { echo "gagal ambil $src\n"; exit(1); }
  if (str_ends_with($dst, '.php') && !str_starts_with($c, '<?php')) { echo "isi $src tidak valid\n"; exit(1); }
  $got[$dst] = $c;
}
if (!is_dir("$app/assets")) mkdir("$app/assets", 0755, true);
foreach ($got as $dst => $c) { $tmp = "$app/$dst.tmp"; file_put_contents($tmp, $c); chmod($tmp, 0644); rename($tmp, "$app/$dst"); }
file_put_contents($state, $sha);
file_put_contents(__DIR__ . '/deploy.log', date('c') . " deployed $sha\n", FILE_APPEND);
echo "deployed $sha\n";
