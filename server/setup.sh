#!/bin/bash
# SiAkun — persiapan sekali jalan di hosting (dijalankan cron sekali, lalu cron-nya dihapus).
# Semua rahasia dibuat DI SERVER ini dan hanya disimpan di siakun_private/config.php (di luar public_html).
set -u
H="$HOME"; P="$H/siakun_private"; APP="$H/siakun_app"
[ -f "$P/setup.done" ] && exit 0
exec 9>"$P/setup.lock"; flock -n 9 || exit 0
umask 077
echo "== $(date) user=$(whoami) home=$H tz=$(date +%Z) offset=$(date +%z)"
PHP=""
for b in /opt/alt/php85/usr/bin/php /opt/alt/php84/usr/bin/php /opt/alt/php83/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php; do
  if [ -x "$b" ] && [ -z "$PHP" ]; then PHP="$b"; fi
  [ -x "$b" ] && echo "found $b"
done
[ -z "$PHP" ] && { echo "PHP 8.3+ tidak ditemukan"; exit 1; }
echo "PHPBIN=$PHP"; "$PHP" -v | head -1
echo "ext: $("$PHP" -m | grep -i -E '^(pdo_mysql|intl|zip|curl|mbstring|openssl)$' | tr '\n' ' ')"
gen(){ "$PHP" -r '$a="ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789";$s="";for($i=0;$i<'"$1"';$i++)$s.=$a[random_int(0,strlen($a)-1)];echo $s;'; }
DBN="pta45603_siakun"; DBU="pta45603_siakun"; DBP="$(gen 32)"
BT="$("$PHP" -r 'echo bin2hex(random_bytes(32));')"; ZP="$(gen 28)"; ES="$("$PHP" -r 'echo bin2hex(random_bytes(32));')"
uapi --output=json Mysql create_database name="$DBN" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "create_database: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
uapi --output=json Mysql create_user name="$DBU" password="$DBP" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "create_user: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
uapi --output=json Mysql set_privileges_on_database user="$DBU" database="$DBN" privileges="ALL PRIVILEGES" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo "privileges: ",json_encode($j["result"]["status"]??null)," ",json_encode($j["result"]["errors"]??null),"\n";'
cat > "$P/config.php" <<CFG
<?php
// RAHASIA SiAkun — jangan dibagikan, jangan dimasukkan ke GitHub.
return [
  'db_host' => 'localhost', 'db_name' => '$DBN', 'db_user' => '$DBU', 'db_pass' => '$DBP',
  'backup_token' => '$BT', 'zip_password' => '$ZP',
  'supabase_url' => 'https://bmrgfnbzlifhehjmqhlk.supabase.co', 'supabase_key' => 'sb_publishable_CAO0hk86JEqqUEvn-M7Ghw_EnTQHftc', 'export_secret' => '$ES',
  'app_dir' => '$APP', 'php_bin' => '$PHP', 'deploy_branch' => 'hosting',
];
CFG
chmod 600 "$P/config.php"
printf '%s' "$ES" | sha256sum | cut -d' ' -f1 > "$P/export_secret.sha256"; chmod 644 "$P/export_secret.sha256"
"$PHP" -r '$c=require "'"$P"'/config.php"; $p=new PDO("mysql:host=localhost;dbname=".$c["db_name"].";charset=utf8mb4",$c["db_user"],$c["db_pass"]); $p->exec(file_get_contents("'"$P"'/schema.sql")); echo "schema tables: ",count($p->query("SHOW TABLES")->fetchAll()),"\n";'
"$PHP" -r '
$c=require "'"$P"'/config.php";
$body="Ini pesan otomatis dari server SiAkun (hosting AMS).\n\n".
"1) Token backup (dipakai otomatis oleh Apps Script, JANGAN dibagikan):\nSIAKUN_BACKUP_TOKEN=".$c["backup_token"]."\n\n".
"2) Password ZIP backup (simpan baik-baik, dipakai kalau harus restore):\n".$c["zip_password"]."\n";
$ok=mail("adminandrikagroup@gmail.com","SiAkun backup token",$body,"From: SiAkun <no-reply@ptams.id>\r\nContent-Type: text/plain; charset=UTF-8");
echo "mail: ",$ok?"sent":"failed","\n";'
mkdir -p "$P/backups" "$APP"; chmod 700 "$P/backups"
touch "$P/setup.done"; echo "== selesai $(date)"
