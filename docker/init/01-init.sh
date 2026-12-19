#!/bin/bash
set -e
# Убираем служебные psql-команды (PG 17+/18+) и параметры, несовместимые с PostgreSQL 15, и применяем дамп.
sed -e '/^\\restrict/d' -e '/^\\unrestrict/d' -e '/^SET transaction_timeout/d' /docker-entrypoint-initdb.d/dump.sql.skip \
  | psql -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d "${POSTGRES_DB:-ias_vniic}"
