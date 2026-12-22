<?php
// SiAkun — backup database harian (dijalankan cron 23.00 WIB). Simpan di siakun_private/backups, 30 hari terakhir.
// File: zip ber-password (AES-256) berisi dump SQL lengkap (struktur + data).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$cfg = require __DIR__ . '/config.php';
$dir = __DIR__ . '/backups'; if (!is_dir($dir)) mkdir($dir, 0700, true);
$pdo = new PDO('mysql:host=' . ($cfg['db_host'] ?? 'localhost') . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET time_zone='+00:00'");
$stamp = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Ymd-His');
$sqlFile = "$dir/siakun-$stamp.sql";
$f = fopen($sqlFile, 'w');
fwrite($f, "-- SiAkun backup " . $stamp . " WIB\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET time_zone='+00:00';\n\n");
$counts = [];
foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as [$t]) {
  $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
  fwrite($f, "DROP TABLE IF EXISTS `$t`;\n$create;\n");
  $st = $pdo->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC); $n = 0;
  foreach ($st as $row) {
    $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
    fwrite($f, "INSERT INTO `$t` VALUES(" . implode(',', $vals) . ");\n"); $n++;
  }
  fwrite($f, "\n"); $counts[$t] = $n;
}
fwrite($f, "SET FOREIGN_KEY_CHECKS=1;\n-- rows: " . json_encode($counts) . "\n");
fclose($f);
$zipFile = "$dir/siakun-$stamp.zip";
$z = new ZipArchive();
if ($z->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('zip gagal');
$z->setPassword($cfg['zip_password']);
$z->addFile($sqlFile, basename($sqlFile));
$z->setEncryptionName(basename($sqlFile), ZipArchive::EM_AES_256);
$z->close();
unlink($sqlFile);
chmod($zipFile, 0600);
// simpan 30 hari terakhir
foreach (glob("$dir/siakun-*.zip") as $old) { if (filemtime($old) < time() - 30 * 86400) unlink($old); }
file_put_contents("$dir/backup.log", date('c') . " OK " . basename($zipFile) . ' ' . filesize($zipFile) . " bytes " . json_encode($counts) . "\n", FILE_APPEND);
echo "OK $zipFile\n";
