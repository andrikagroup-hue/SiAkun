<?php
// Hanya untuk Apps Script (salinan backup ke Google Drive): ambil file backup TERBARU saja.
// Wajib token rahasia panjang (?t=...). Token & lokasi file ada di siakun_private (di luar public_html).
declare(strict_types=1);
header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
$cfgFile = dirname(__DIR__) . '/siakun_private/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : null;
$t = (string)($_GET['t'] ?? '');
if (!$cfg || empty($cfg['backup_token']) || strlen($t) < 64 || !hash_equals($cfg['backup_token'], $t)) { http_response_code(403); echo 'Forbidden'; exit; }
$files = glob(dirname(__DIR__) . '/siakun_private/backups/siakun-*.zip') ?: [];
if (!$files) { http_response_code(404); echo 'No backup'; exit; }
usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
$f = $files[0];
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . basename($f) . '"');
header('Content-Length: ' . filesize($f));
readfile($f);
