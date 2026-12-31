#!/usr/bin/env bash
# Etapa de preparação. Nenhum checkout, migração de produção ou reinício.
set -Eeuo pipefail
cd "$APP_DIR"
exec 9>/tmp/viabix-deploy.lock
flock -n 9
git show "$TARGET_REF:deploy/backup-validado.sh" | bash
