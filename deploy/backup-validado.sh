#!/usr/bin/env bash
# Executado no servidor, com o checkout atual ainda intacto e o lock de publicação.
set -Eeuo pipefail
umask 077
cd "$APP_DIR"
[[ -f .env && -d .git && "$TARGET_REF" =~ ^[a-f0-9]{40}$ ]]
stamp=$(date -u +%Y%m%dT%H%M%SZ)
prev=$(git rev-parse --short HEAD)
dest="/var/backups/viabix/releases/$stamp-$prev"
install -d -m 700 "$dest"
echo "VIABIX_BACKUP start $stamp $prev"
exec 3>&1
exec >"$dest/validation.log" 2>&1
phase=environment
trap 'echo "VIABIX_BACKUP stopped at $phase line $LINENO" >&3' ERR
db=$(php -r 'require "bootstrap_env.php"; echo viabix_env("DB_NAME");')
host=$(php -r 'require "bootstrap_env.php"; echo viabix_env("DB_HOST");')
[[ "$db" =~ ^[A-Za-z0-9_]+$ && ( "$host" == 127.0.0.1 || "$host" == localhost ) ]]
mysql -NBe 'SELECT VERSION(),@@log_bin,@@binlog_format' |cut -c1-65 >&3
[[ $(mysql -NB "$db" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('tenants','usuarios','projetos','anvis')") == 4 ]]
phase=files
git rev-parse HEAD > "$dest/commit"
tar --exclude='./.git' --exclude='./logs' -czf "$dest/site.tar.gz" -C "$APP_DIR" .
tar -tzf "$dest/site.tar.gz" > "$dest/list"
grep -Fxq './.env' "$dest/list"
grep -Fxq './index.html' "$dest/list"
phase=database
mysqldump --no-tablespaces --single-transaction --quick --routines --triggers --hex-blob "$db" | gzip -1 > "$dest/database.sql.gz"
gzip -t "$dest/database.sql.gz"
(cd "$dest" && sha256sum site.tar.gz database.sql.gz commit > SHA256SUMS && sha256sum -c SHA256SUMS)
echo "VIABIX_BACKUP archives verified $stamp $prev" >&3
phase=restore
tmp="vb_verify_$(openssl rand -hex 8)"
mysql -e "CREATE DATABASE \`$tmp\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
trap 'mysql -e "DROP DATABASE \`$tmp\`"' EXIT
gzip -dc "$dest/database.sql.gz" |mysql "$tmp"
for t in tenants usuarios projetos anvis; do
  mysql -NB "$tmp" -e "SELECT COUNT(*) FROM $t"
done
echo "VIABIX_BACKUP restored" >&3
phase=migrations
for f in planos_integracoes seguranca_automacao master perfil avisos push; do
  git show "$TARGET_REF:BD/$f.sql" | mysql "$tmp"
done
phase=schema
mysql "$tmp" -e 'SELECT u.id,u.email,u.tenant_id,k.versao FROM usuarios u LEFT JOIN seguranca_mfa k ON k.usuario_id=u.id LIMIT 0;
SELECT p.id,p.anvi_id,p.dados_financeiros_reais FROM projetos p LEFT JOIN integracao_areas a ON a.tenant_id=p.tenant_id LIMIT 0;
SELECT a.projeto_id,a.dados_financeiros FROM anvis a LIMIT 0;
SELECT s.trial_ate,s.fim_vigencia,p.permite_api,p.permite_sso FROM subscriptions s JOIN plans p ON p.id=s.plan_id LIMIT 0;'
if [[ $(mysql -NB "$tmp" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='usuarios_2fa'") == 1 ]]; then
  [[ $(mysql -NB "$tmp" -e 'SELECT COUNT(*) FROM usuarios_2fa') == 0 ]]
fi
php -r 'foreach(["sodium","pdo_mysql","mbstring"] as $ext) if(!extension_loaded($ext)) exit(1);'
echo "VIABIX_BACKUP migration rehearsal OK" >&3
touch "$dest/verified"
