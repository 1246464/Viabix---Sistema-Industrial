#!/usr/bin/env bash
# Chamado pelo workflow via SSH. Preserva os arquivos locais e não limpa o checkout.
set -Eeuo pipefail
APP_DIR=${APP_DIR:-/var/www/viabix}
cd "$APP_DIR"
export APP_DIR
exec 9>/tmp/viabix-deploy.lock
flock -n 9
prev=$(git rev-parse HEAD)
if [[ ${1:-} == --rollback ]]; then
  TARGET_REF=$(git rev-parse --verify "${2:?Informe a revisão}^{commit}")
fi
export TARGET_REF
[[ "$TARGET_REF" =~ ^[0-9a-f]{40}$ ]]
git cat-file -e "$TARGET_REF^{commit}"
# A revisão anterior à 2FA não pode substituir a proteção de contas já ativadas.
if ! git cat-file -e "$TARGET_REF:BD/seguranca_automacao.sql" 2>/dev/null; then
  echo 'Revisão anterior à migração de segurança. Use recuperação assistida.'
  exit 1
fi
git show "$TARGET_REF:deploy/backup-validado.sh" | bash
umask 077
private=$(mktemp -d /var/backups/viabix/releases/config.XXXXXXXX)
phase=preparacao
switched=0
exec 3>&1
exec >>"$private/release.log" 2>&1
on_error() {
  rc=$?
  trap - ERR
  set +e
  echo "VIABIX_RELEASE falha em $phase linha $1 rc=$rc" >&3
  if [[ "$switched" == 1 ]]; then
    umask 022
    git checkout --detach "$prev"
    umask 077
  fi
  for file in "$private"/*.conf; do
    if [[ -f "$file" ]]; then cp -p "$file" "/etc/apache2/sites-available/$(basename "$file")"; fi
  done
  if [[ -f "$private/added-guard" ]]; then unlink /etc/apache2/conf-enabled/viabix-guard.conf; fi
  systemctl reload "php$phpver-fpm"
  apache2ctl configtest && systemctl reload apache2
  echo "VIABIX_RELEASE revisão ativa $(git rev-parse --short HEAD)" >&3
  exit "$rc"
}
phpver=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
trap 'on_error "$LINENO"' ERR
db=$(php -r 'require "bootstrap_env.php"; echo viabix_env("DB_NAME");')
[[ "$db" =~ ^[a-zA-Z0-9_]+$ ]]
git diff --quiet -- . ':!viabix-android/gradlew' || git -c core.filemode=false diff --quiet
git diff --cached --quiet
phase=apache
# O bloqueio legado também atingia a página pública do módulo. Mantém restritos os utilitários PHP.
for file in /etc/apache2/sites-available/*viabix*.conf; do
  if [[ -f "$file" ]] && grep -Fq 'diagnostico[^/]*' "$file"; then
    cp -p "$file" "$private/"
    python3 - "$file" <<'PY'
import sys
from pathlib import Path
path=Path(sys.argv[1])
text=path.read_text()
path.write_text(text.replace('diagnostico[^/]*',r'diagnostico(?!\.html$)[^/]*'))
PY
  fi
done
guard=/etc/apache2/conf-enabled/viabix-guard.conf
if [[ ! -e "$guard" ]]; then
  touch "$private/added-guard"
  printf '<Directory "%s/ops">\n Require all denied\n</Directory>\n<Directory "%s/api">\n CGIPassAuth On\n</Directory>\n' "$APP_DIR" "$APP_DIR" > "$guard"
  chmod 644 "$guard"
fi
apache2ctl configtest
phase=cofre
cp -p .env "$private/env.before"
if php -r 'require "bootstrap_env.php"; exit(viabix_env("VIABIX_MFA_KEY","")==="" ? 0 : 1);'; then
  [[ $(mysql -NB "$db" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='seguranca_mfa'") == 0 ]] ||
    [[ $(mysql -NB "$db" -e 'SELECT COUNT(*) FROM seguranca_mfa WHERE segredo IS NOT NULL') == 0 ]]
  php -r 'if (!file_put_contents(".env", "\nVIABIX_MFA_KEY=".base64_encode(random_bytes(32))."\n",FILE_APPEND|LOCK_EX)) exit(1);'
fi
php -r 'require "bootstrap_env.php"; if(strlen(base64_decode(viabix_env("VIABIX_MFA_KEY",""),true))!==32) exit(1);'
cp -p .env "$private/env.after"
phase=migracao
for f in planos_integracoes seguranca_automacao master perfil avisos push; do
  git show "$TARGET_REF:BD/$f.sql" | mysql "$db"
done
echo "VIABIX_RELEASE banco atualizado" >&3
phase=checkout
umask 022
git checkout --detach "$TARGET_REF"
switched=1
umask 077
phase=servicos
systemctl reload "php$phpver-fpm"
systemctl reload apache2
phase=validacao
php -r '
require "api/config.php";
require "api/lib/integracoes.php";
mfaKey();
foreach (["seguranca_mfa","integracao_chaves","integracao_areas","integracao_rede","integracao_hooks","integracao_chamados","canais_nativos","suporte_mensagens","disponibilidade","armazenamento_conta"] as $table) {
    $pdo->query("SELECT 1 FROM $table LIMIT 0");
}
$pdo->query("SELECT u.id FROM usuarios u JOIN integracao_chaves k ON u.id=k.usuario_id AND u.tenant_id=k.tenant_id LIMIT 0");
echo "SCHEMA_VALIDADO\n";' > "$private/schema"
grep -Fxq SCHEMA_VALIDADO "$private/schema"
base=http://127.0.0.1
curl -fsS --max-time 15 "${HEALTHCHECK_URL:-$base/api/healthcheck.php?scope=ready}" > "$private/ready"
php -r '$r=json_decode(file_get_contents($argv[1]),true); exit(($r["checks"]["database"]["status"]??"")==="ok" ? 0 : 1);' "$private/ready"
curl -fsS --max-time 15 "$base/api/check_session.php" > "$private/session"
php -r '$r=json_decode(file_get_contents($argv[1]),true); exit(isset($r["csrf_token"]) && $r["logado"]===false ? 0 : 1);' "$private/session"
for file in comunicados.html perfil.html master.html admin_saas.html login.html dashboard.html diagnostico.html integracoes.html seguranca.html; do
  phase=$file
  curl -fsS --max-time 10 "$base/$file" > "$private/page"
  cmp "$file" "$private/page"
done
for path in "master.php?op=panel&action=overview" avisos.php perfil.php seguranca.php integracoes.php v1/index.php; do
  phase=$path
  [[ $(curl --max-time 10 -sS -o /dev/null -w '%{http_code}' "$base/api/$path") == 401 ]]
done
# A presença de um transporte não confirma a entrega em uma caixa postal.
if [[ $(mysql -NB "$db" -e 'SELECT COUNT(*) FROM perfil_remetente WHERE id=1') == 1 ]] || php -r '
require "bootstrap_env.php";
$provider=getenv("MAIL_PROVIDER") ?: "smtp";
$ready=match($provider) {
    "sendgrid" => (bool)getenv("MAIL_SENDGRID_API_KEY"),
    "mailgun" => getenv("MAIL_MAILGUN_API_KEY") && getenv("MAIL_MAILGUN_DOMAIN"),
    default => function_exists("mail") && is_executable(explode(" ",trim(ini_get("sendmail_path")))[0])
};
exit($ready ? 0 : 1);'; then
  echo "VIABIX_RELEASE transporte de email detectado" >&3
else
  echo "VIABIX_RELEASE verificar transporte de email" >&3
fi
phase=push
php ops/firebase.php activate >&3
if [[ -f ops/push.php ]]; then
  [[ "$APP_DIR" =~ ^/[a-zA-Z0-9_/-]+$ ]]
  printf "* * * * * www-data cd %s && /usr/bin/php ops/push.php\n" "$APP_DIR" > "$private/push-cron"
  install -m 644 "$private/push-cron" /etc/cron.d/viabix-push
fi
trap - ERR
echo "VIABIX_RELEASE OK $(git rev-parse --short HEAD) banco, sessão, páginas e permissões" >&3
if [[ -f /etc/cron.d/viabix-backup ]]; then echo 'VIABIX_RELEASE cron backup presente' >&3; fi
