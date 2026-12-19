#!/usr/bin/env bash
# Выполнить на сервере с Apache и PostgreSQL (кластер на порту 5433):
#   DB_PASSWORD='<надёжный_пароль>' sudo -E bash deploy/setup-ias-vniic-db-and-apache.sh
#
# Делает: задаёт пароль postgres из DB_PASSWORD, пересоздаёт БД ias_vniic из дампа,
# настраивает виртуальный хост Apache с SetEnv (порт БД 5433) и ключом COOKIE_VALIDATION_KEY.

set -euo pipefail

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Запустите: DB_PASSWORD='<пароль>' sudo -E bash $0" >&2
  exit 1
fi

: "${DB_PASSWORD:?Задайте переменную окружения DB_PASSWORD}"
: "${IAS_REPO_ROOT:=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
# По умолчанию используется дамп схемы без рабочих данных;
# для загрузки дампа с данными передайте путь: IAS_SQL_DUMP=/path/to/dump.sql
: "${IAS_SQL_DUMP:=${IAS_REPO_ROOT}/db/_dump_schema.sql}"
PGPORT="${PGPORT:-5433}"
APP_ROOT="${APP_ROOT:-/var/www/html/ias_uch_vnii}"
WEB="${APP_ROOT}/web"

if [[ ! -f "$IAS_SQL_DUMP" ]]; then
  echo "Нет файла дампа: $IAS_SQL_DUMP" >&2
  exit 1
fi

export PGPORT

echo "==> Расширение PHP pdo_pgsql (иначе Yii: «could not find driver») и openssl"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq php-pgsql openssl

if [[ -z "${COOKIE_VALIDATION_KEY:-}" ]]; then
  COOKIE_VALIDATION_KEY="$(openssl rand -hex 32)"
  echo "==> COOKIE_VALIDATION_KEY не задан — сгенерирован автоматически."
fi

echo "==> Обновление пароля пользователя postgres (порт кластера ${PGPORT})"
DB_PASSWORD_SQL="${DB_PASSWORD//\'/\'\'}"
sudo -u postgres psql -p "$PGPORT" -d postgres -v ON_ERROR_STOP=1 <<EOSQL
ALTER USER postgres WITH PASSWORD '${DB_PASSWORD_SQL}';
EOSQL

echo "==> Пересоздание БД ias_vniic"
sudo -u postgres psql -p "$PGPORT" -d postgres -v ON_ERROR_STOP=1 <<'EOSQL'
SELECT pg_terminate_backend(pid)
FROM pg_stat_activity
WHERE datname = 'ias_vniic' AND pid <> pg_backend_pid();
DROP DATABASE IF EXISTS ias_vniic WITH (FORCE);
CREATE DATABASE ias_vniic WITH ENCODING 'UTF8' TEMPLATE template0 OWNER postgres;
EOSQL

echo "==> Восстановление из дампа (долго при большом файле)..."
# Не использовать -f: пользователь postgres не имеет доступа к чужому $HOME.
# Поток с stdin открывается текущим процессом (root при sudo bash) до смены UID;
# дополнительно удаляются служебные директивы PG 17+/18+, несовместимые со старыми версиями PostgreSQL.
sed -e '/^\\restrict/d' -e '/^\\unrestrict/d' -e '/^SET transaction_timeout/d' "$IAS_SQL_DUMP" \
  | sudo -u postgres psql -p "$PGPORT" -d ias_vniic -v ON_ERROR_STOP=1

echo "==> Права на runtime / uploads / assets"
install -d -m 0775 -o www-data -g www-data "${APP_ROOT}/runtime" "${APP_ROOT}/runtime/logs" "${WEB}/assets" "${WEB}/uploads"

echo "==> Apache: mod_rewrite и виртуальный хост"
a2enmod rewrite >/dev/null 2>&1 || true

DB_PASSWORD_APACHE="${DB_PASSWORD//\\/\\\\}"
DB_PASSWORD_APACHE="${DB_PASSWORD_APACHE//\"/\\\"}"
COOKIE_KEY_APACHE="${COOKIE_VALIDATION_KEY//\\/\\\\}"
COOKIE_KEY_APACHE="${COOKIE_KEY_APACHE//\"/\\\"}"

VHOST_CONF="/etc/apache2/sites-available/ias_vniic.conf"
install -m 0640 -o root -g www-data /dev/null "$VHOST_CONF"
cat >"$VHOST_CONF" <<EOF
<VirtualHost *:80>
    ServerName ias_vniic.local
    ServerAdmin webmaster@localhost
    DocumentRoot ${WEB}

    SetEnv DB_HOST 127.0.0.1
    SetEnv DB_PORT ${PGPORT}
    SetEnv DB_NAME ias_vniic
    SetEnv DB_USER postgres
    SetEnv DB_PASSWORD "${DB_PASSWORD_APACHE}"
    SetEnv COOKIE_VALIDATION_KEY "${COOKIE_KEY_APACHE}"
    SetEnv YII_ENV prod
    SetEnv YII_DEBUG 0

    <Directory ${WEB}>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/ias_vniic_error.log
    CustomLog \${APACHE_LOG_DIR}/ias_vniic_access.log combined
</VirtualHost>
EOF
chown root:www-data "$VHOST_CONF"
chmod 640 "$VHOST_CONF"

a2ensite ias_vniic.conf >/dev/null 2>&1 || true
# Иначе первым остаётся 000-default — по IP открывается «Apache2 Default Page», а не ИАС.
a2dissite 000-default.conf >/dev/null 2>&1 || a2dissite 000-default >/dev/null 2>&1 || true

apache2ctl configtest
systemctl reload apache2

echo ""
echo "Готово: БД ias_vniic (пользователь postgres, порт ${PGPORT}), Apache DocumentRoot ${WEB}"
echo "Конфигурация vhost (с секретами SetEnv): ${VHOST_CONF} (права 0640, root:www-data)"
echo "Откройте http://$(hostname -I | awk '{print $1}')/ (или ServerName в /etc/hosts)."
