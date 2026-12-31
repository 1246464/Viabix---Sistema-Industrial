#!/usr/bin/env bash
# Exige instância de teste exclusiva, com binlog ROW e usuário local administrativo.
set -eu -o pipefail
umask 077
: "${VIABIX_TEST_SOCKET:?Indique o socket do MariaDB descartável para testes}"
: "${VIABIX_TEST_USER:?Indique o usuário do MariaDB de testes}"
test -S "$VIABIX_TEST_SOCKET"
temp=$(mktemp -d)
export GNUPGHOME="$temp/gnupg" VB_DB_CNF="$temp/client.cnf" VB_BACKUP_DIR="$temp/copies"
mkdir "$GNUPGHOME" "$VB_BACKUP_DIR"
printf '[client]\nprotocol=socket\nuser=%s\nsocket=%s\n' "$VIABIX_TEST_USER" "$VIABIX_TEST_SOCKET" > "$VB_DB_CNF"
db(){ mariadb --defaults-file="$VB_DB_CNF" "$@"; }
export VB_DATABASE="vb_teste_$(date +%s)_$$"
target="${VB_DATABASE}_restaurado"
gpg --batch --pinentry-mode loopback --passphrase '' --quick-generate-key test@example.test rsa2048 encr 1d
VB_RECIPIENT=$(gpg --list-keys --with-colons |awk -F: '/^fpr/{print $10;exit}')
export VB_RECIPIENT
db -e "CREATE DATABASE $VB_DATABASE; CREATE DATABASE $target;"
db "$VB_DATABASE" -e 'CREATE TABLE piloto(id INT PRIMARY KEY); INSERT INTO piloto VALUES (1);'
snapshot=$(python3 ops/backup.py full)
python3 ops/backup.py extract --snapshot "$snapshot" --dest "$temp/daily" --base-only
python3 ops/backup.py archive
db "$VB_DATABASE" -e 'INSERT INTO piloto VALUES (2); FLUSH BINARY LOGS; INSERT INTO piloto VALUES (3);'
python3 ops/backup.py archive
python3 ops/backup.py archive
out="$temp/restore"
coords=$(python3 ops/backup.py extract --snapshot "$snapshot" --dest "$out")
cmp "$temp/daily/base.sql" "$out/base.sql"
db "$target" < "$out/base.sql"
test "$(db "$target" -BN -e 'SELECT COUNT(*) FROM piloto')" = 1
prefix=${coords%.*}
mariadb-binlog --no-defaults --rewrite-db="$VB_DATABASE->$target" --database="$VB_DATABASE" \
    --start-position="${coords##* }" "$out"/"$prefix".* > "$out/changes.sql"
db "$target" < "$out/changes.sql"
test "$(db "$target" -BN -e 'SELECT GROUP_CONCAT(id ORDER BY id) FROM piloto')" = '1,2,3'
echo "OK cópia e restauração em $target. Arquivos de teste em $temp"
