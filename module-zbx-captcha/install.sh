#!/usr/bin/env bash
set -euo pipefail

ZBX_ROOT="${ZBX_ROOT:-/usr/share/zabbix}"
MODULE_DIR="$ZBX_ROOT/modules/module-zbx-captcha"
WEB_USER="${WEB_USER:-apache}"
SRC="$(cd "$(dirname "$0")" && pwd)"

# 1. modulo
if [ "$SRC" != "$MODULE_DIR" ]; then
    mkdir -p "$MODULE_DIR"
    cp -a "$SRC/." "$MODULE_DIR/"
fi
chown -R "$WEB_USER:$WEB_USER" "$MODULE_DIR"

# 2. view sobrescrita
mkdir -p "$ZBX_ROOT/local/app/views"
cp -a "$SRC/deploy/local/general.login.php" "$ZBX_ROOT/local/app/views/general.login.php"
chown "$WEB_USER:$WEB_USER" "$ZBX_ROOT/local/app/views/general.login.php"

# 3. diretorio de configuracao
mkdir -p /etc/zabbix/web
if [ -f /etc/zabbix/web/captcha-secret.php ]; then
    chown "root:$WEB_USER" /etc/zabbix/web/captcha-secret.php
    chmod 0640 /etc/zabbix/web/captcha-secret.php
fi

# 4. patch do core
python3 "$SRC/deploy/patch-index.py" --apply --path "$ZBX_ROOT/index.php"

# 5. registrar hash da view nativa, se ainda nao registrado (deploy inicial)
if [ ! -f "$SRC/deploy/native-login.sha256" ]; then
    python3 "$SRC/deploy/verify.py" --root "$ZBX_ROOT" --record-native-hash --quiet
fi

# 6. recarregar OPcache
systemctl restart php-fpm

# 7. conferir
python3 "$SRC/deploy/verify.py" --root "$ZBX_ROOT"
