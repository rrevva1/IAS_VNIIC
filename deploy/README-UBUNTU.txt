Развёртывание на Ubuntu
=======================

Один шаг (из корня репозитория IAS_VNIIC):

  DB_PASSWORD='<надёжный_пароль>' sudo -E bash deploy/ubuntu-setup.sh

Если DB_PASSWORD не задан, скрипт сгенерирует случайный 24-символьный пароль
и сохранит его в конфигурации PHP-FPM pool (права 0600, владелец root:root).

Переменные окружения (передаются перед sudo -E):

  DB_PASSWORD            — пароль пользователя БД (рекомендуется задать явно; если не задан — генерируется автоматически)
  COOKIE_VALIDATION_KEY  — секретный ключ подписи cookie Yii2 (опционально; если не задан — генерируется через openssl rand -hex 32)
  IAS_SQL_DUMP           — путь к .sql дампу (по умолчанию: db/_dump_schema.sql — только схема без рабочих данных)
  IAS_REPO_ROOT          — корень репозитория (по умолчанию: родитель deploy/)
  DB_NAME                — имя БД (по умолчанию: ias_vniic)
  DB_USER                — пользователь PostgreSQL (по умолчанию: ias_vniic)

Пример запуска с пользовательским дампом данных:

  DB_PASSWORD='<надёжный_пароль>' IAS_SQL_DUMP=/path/to/your_dump.sql sudo -E bash deploy/ubuntu-setup.sh

После развёртывания пустой схемы восстановите рабочий дамп или создайте учётные записи приложения с надёжными паролями (см. docs/guides/РАЗВЕРТЫВАНИЕ_WINDOWS.md).

Скрипт при отсутствии каталога web/ag-grid-community ставит пакет ag-grid-community@32.3.3 через npm (нужен для таблиц/статистики).

---

Apache + PostgreSQL (сервер с уже установленным apache2, кластер PG на порту 5433):

  cd /path/to/IAS_VNIIC   # ваш путь к репозиторию
  DB_PASSWORD='<надёжный_пароль>' sudo -E bash deploy/setup-ias-vniic-db-and-apache.sh

Скрипт требует переменную окружения DB_PASSWORD: выставляет пароль пользователя postgres, пересоздаёт БД ias_vniic и заливает дамп (по умолчанию db/_dump_schema.sql).
В виртуальном хосте задаётся SetEnv (DB_PORT, DB_PASSWORD, COOKIE_VALIDATION_KEY), а на файл конфигурации /etc/apache2/sites-available/ias_vniic.conf устанавливаются права 0640 (root:www-data).

Переменные окружения:
  DB_PASSWORD            — пароль пользователя postgres (обязательно)
  COOKIE_VALIDATION_KEY  — секретный ключ cookie Yii2 (опционально; если не задан — генерируется через openssl rand -hex 32)
  IAS_SQL_DUMP           — путь к .sql дампу (по умолчанию: db/_dump_schema.sql)
  IAS_REPO_ROOT          — корень репозитория (по умолчанию: родитель deploy/)
  APP_ROOT               — путь к приложению (по умолчанию: /var/www/html/ias_uch_vnii)
  PGPORT                 — порт кластера PostgreSQL (по умолчанию: 5433)

Если по http://IP/ видна «Apache2 Ubuntu Default Page» — включён sites-enabled/000-default; скрипт его отключает. Вручную: sudo a2dissite 000-default.conf && sudo systemctl reload apache2

Ошибка Yii «could not find driver» при входе — нет расширения pdo_pgsql: sudo apt install -y php-pgsql && sudo systemctl restart apache2
