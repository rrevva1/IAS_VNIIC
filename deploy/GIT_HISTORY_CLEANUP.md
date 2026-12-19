# Очистка истории Git от конфиденциальных файлов (`git-filter-repo`)

> **Важно:** Перезапись истории Git изменяет хэши всех коммитов и требует принудительной отправки (`git push --force`) всех веток и тегов.
> Перед началом обязательно сделайте полную резервную копию репозитория и предупредите всех участников, работающих с `git@github.com:rrevva1/IAS_VNIIC.git`.

---

## 1. Результаты аудита полной истории Git (все ветки и теги)

Аудит выполнен по команде `git -c core.quotepath=false log --all --name-only --pretty=format:` по всем ссылкам репозитория:
- ветки: `main`, `mac_tz_done`, `origin/AI`;
- теги: `checkpoint/pre-phone-directory`.

### 1.1. Файлы, отслеживаемые в текущих ветках (11 файлов)

| № | Путь в репозитории | Категория | Где отслеживается сейчас |
|---|---|---|---|
| 1 | `Основной Учет.xlsx` | Рабочий Excel (ПДн, пароли принтеров, ключи Windows, IP) | `main`, `mac_tz_done`, `origin/AI`, `checkpoint/pre-phone-directory` |
| 2 | `ОУ_тест.xlsx` | Тестовый срез Excel с реальными данными | `main`, `mac_tz_done`, `origin/AI`, `checkpoint/pre-phone-directory` |
| 3 | `ou_import.xlsx` | Рабочий Excel-файл для импорта | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |
| 4 | `db/_dump_data.sql` | Дамп БД с реальными данными (`COPY tech_accounting.*`) | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |
| 5 | `db/dump-ias_vniic_17_07_26.sql` | Бинарный `PGDMP`-дамп БД с реальными данными | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |
| 6 | `db/ias_vniic_14_02_26.sql` | Дамп БД с реальными данными | `main`, `mac_tz_done`, `origin/AI`, `checkpoint/pre-phone-directory` |
| 7 | `db/ias_vniic_mac_15_02_26.sql` | Дамп БД с реальными данными | `main`, `mac_tz_done`, `origin/AI`, `checkpoint/pre-phone-directory` |
| 8 | `db/ias_vniic_mac_full_17_02_26.sql` | Полный дамп БД с реальными данными | `main`, `mac_tz_done`, `origin/AI`, `checkpoint/pre-phone-directory` |
| 9 | `db/tech.sql` | Полный дамп БД с реальными данными | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |
| 10 | `db/tech_acc.backup` | Резервная копия БД с реальными данными | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |
| 11 | `docker/init/dump.sql.skip` | Копия дампа БД для инициализации Docker | `main`, `mac_tz_done`, `checkpoint/pre-phone-directory` |

### 1.2. Исторические файлы (удалены из `HEAD`, но остаются в старых коммитах — 14 файлов + каталог `xlsx_extract/` из 47 файлов)

| № | Путь в репозитории | Категория / причина удаления из истории |
|---|---|---|
| 12 | `book.xlsx` | Ранняя копия `Основной Учет.xlsx` (~6,1 МБ) |
| 13 | `book.zip` | Архивная копия `book.xlsx` (~6,1 МБ) |
| 14 | `~$ОУ_тест.xlsx` | Временный lock-файл Excel (содержит имя пользователя ОС) |
| 15 | `xlsx_extract/` | Распакованный XML-архив Excel-книги (47 файлов, вкл. `sharedStrings.xml` и `sheet1.xml`–`sheet13.xml` с реальными данными в открытом виде) |
| 16 | `db/IAS_VNIIC_dump.sql` | Исторический дамп БД с реальными данными |
| 17 | `db/ias_uch_db_test.sql` | Исторический дамп БД с данными |
| 18 | `db/ias_uch_vnii_db.sql` | Исторический дамп БД с данными |
| 19 | `db/ias_vnii_db.sql` | Исторический дамп БД с данными |
| 20 | `ias_uch_vnii/ias_uch_vnii_public_dump.sql` | Исторический дамп схемы `public` с реальными записями |
| 21 | `ias_vniic_14_02_26.sql` | Историческая копия дампа в корне репозитория |
| 22 | `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/.env` | Файл переменных окружения с `DATABASE_URL=postgres://postgres:12345@...` |
| 23 | `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/db.sqlite3` | Бинарная локальная БД SQLite (~483 КБ) |
| 24 | `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/app.log` | Журнал приложения со стектрейсами и локальными путями (`/Users/rure/...`) |
| 25 | `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/audit.log` | Исторический файл журнала аудита |
| 26 | `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/security.log` | Исторический файл журнала безопасности |

> **Приватные ключи и сертификаты (`.key`, `.pem`, `.crt`, `.cer`, `.pfx`, `.p12`, `.jks`):** в истории Git не обнаружены (0 файлов). Превентивные правила добавлены в корневой `.gitignore`.

### 1.3. Безопасные файлы (НЕ удаляются, остаются в репозитории)

- Схема и патчи БД: `db/_dump_schema.sql`, `db/_local_schema.txt`, `db/_tables.txt`, `db/patch_work_task_attachments.sql`, `db/patches/drop_equipment_inventory_number_unique.sql`
- DDL-скрипты и вспомогательные SQL: `scripts/create_ias_vniic.sql`, `scripts/create_ias_uch_db_test.sql`, `scripts/create_target_db.sql`, `scripts/export_current_schema_for_compare.sql`, `docs/import_ou/SQL_ПРОСМОТР_СВЯЗКИ_КОМПЛЕКТА.sql`, `docs/vkr/export/chartdb/chapter2_er_chartdb.sql`
- Синтетические тестовые сиды: `tests/seed_test_data.sql`, `tests/seed_audit_only.sql`, `tests/seed_audit_all_cases.sql`, `tests/seed_audit_and_software_licenses.sql`, `tests/seed_software_licenses_only.sql`, `tests/remove_test_data.sql`
- Шаблоны окружения: `docker/.env.example`, `ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/.env.example`

---

## 2. Пошаговая инструкция по очистке истории

> **Рекомендация:** выполняйте очистку на отдельном **зеркальном клоне (`--mirror`)** во временном каталоге.
> Это:
> 1. автоматически охватывает **все ветки и теги** (`main`, `mac_tz_done`, `AI`, `checkpoint/pre-phone-directory`) за один проход;
> 2. не затрагивает ваши локальные рабочие файлы (Excel-таблицы и дампы останутся в текущей рабочей папке и после обновления `.gitignore` будут игнорироваться Git);
> 3. избавляет от конфликтов с локальными `git stash` и рабочими деревьями.

Перед шагом 1 убедитесь, что все свежие коммиты по безопасности (обновлённый `.gitignore`, очищенные конфиги и скрипты) уже слиты в `main` и отправлены в `origin`.

---

### Вариант A: Windows (PowerShell)

#### Шаг A.1. Создать полную резервную копию (mirror) и рабочий клон для очистки

```powershell
# Перейдите в безопасный временный каталог вне текущего репозитория
New-Item -ItemType Directory -Force -Path "$HOME\git-cleanup-ias" | Out-Null
Set-Location "$HOME\git-cleanup-ias"

# 1) Неприкосновенная резервная копия (полное зеркало всех веток и тегов)
git clone --mirror git@github.com:rrevva1/IAS_VNIIC.git IAS_VNIIC-backup.git

# 2) Рабочий зеркальный клон, в котором будет выполняться перезапись истории
git clone --mirror git@github.com:rrevva1/IAS_VNIIC.git IAS_VNIIC-clean.git
```

#### Шаг A.2. Установить `git-filter-repo`

```powershell
pip install --upgrade git-filter-repo
git filter-repo --version
```

*(Если `git filter-repo` не находится, убедитесь, что каталог `Scripts` вашего Python добавлен в `PATH`, либо запускайте через `python -m git_filter_repo`.)*

#### Шаг A.3. Выполнить `git filter-repo --invert-paths` по всем найденным путям

> **Важно для PowerShell:**
> - Обязательно задайте UTF-8 (`$env:PYTHONUTF8 = "1"`), чтобы кириллические пути (`Основной Учет.xlsx`, `ОУ_тест.xlsx`, `~$ОУ_тест.xlsx`) передались без искажения кодировки.
> - Используйте **одинарные кавычки `'...'`**, иначе PowerShell попытается раскрыть `$ОУ_тест` как переменную в `'~$ОУ_тест.xlsx'`.

```powershell
Set-Location "$HOME\git-cleanup-ias\IAS_VNIIC-clean.git"
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$env:PYTHONUTF8 = "1"

git filter-repo --invert-paths `
  --path 'Основной Учет.xlsx' `
  --path 'ОУ_тест.xlsx' `
  --path '~$ОУ_тест.xlsx' `
  --path 'ou_import.xlsx' `
  --path 'book.xlsx' `
  --path 'book.zip' `
  --path 'xlsx_extract/' `
  --path 'db/_dump_data.sql' `
  --path 'db/dump-ias_vniic_17_07_26.sql' `
  --path 'db/ias_vniic_14_02_26.sql' `
  --path 'db/ias_vniic_mac_15_02_26.sql' `
  --path 'db/ias_vniic_mac_full_17_02_26.sql' `
  --path 'db/tech.sql' `
  --path 'db/tech_acc.backup' `
  --path 'db/IAS_VNIIC_dump.sql' `
  --path 'db/ias_uch_db_test.sql' `
  --path 'db/ias_uch_vnii_db.sql' `
  --path 'db/ias_vnii_db.sql' `
  --path 'docker/init/dump.sql.skip' `
  --path 'ias_uch_vnii/ias_uch_vnii_public_dump.sql' `
  --path 'ias_vniic_14_02_26.sql' `
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/.env' `
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/db.sqlite3' `
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/app.log' `
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/audit.log' `
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/security.log'
```

*(Если на вашей версии Windows аргументы с кириллицей всё равно не распознаются в командной строке, используйте альтернативу через UTF-8 файл без BOM — см. раздел 3 ниже.)*

#### Шаг A.4. Проверить, что в очищенной истории не осталось ни одного следа

```powershell
# Должен вернуть ПУСТОЙ вывод (0 строк):
git -c core.quotepath=false log --all --name-only --pretty=format: |
  Where-Object { $_ -ne '' } |
  Sort-Object -Unique |
  Where-Object {
    $_ -match '\.(xlsx|xls|backup|dump|skip|sqlite3)$' -or
    $_ -match '^(book\.zip|xlsx_extract/|ias_vniic_14_02_26\.sql)' -or
    $_ -match '^db/(_dump_data|dump-ias_vniic|ias_vniic|IAS_VNIIC|ias_uch_|ias_vnii_|tech)' -or
    $_ -match 'ias_uch_vnii/ias_uch_vnii_public_dump\.sql' -or
    $_ -match 'helpdesk_ias/(\.env$|logs/.*\.log$)'
  }

# Проверить, что безопасные schema/seed-файлы на месте:
git ls-tree -r --name-only main | Where-Object { $_ -match '^(db/|tests/seed_|docker/\.env\.example)' }
```

#### Шаг A.5. Вернуть `origin` и выполнить принудительную отправку всех веток и тегов

`git filter-repo` в целях безопасности автоматически удаляет remote `origin`. Верните его и отправьте очищенную историю:

```powershell
# Сначала проверьте, что в GitHub временно отключена защита от force-push для main (если включена)
git remote add origin git@github.com:rrevva1/IAS_VNIIC.git
git remote -v

# Принудительная отправка всех веток и всех тегов
git push --force --all origin
git push --force --tags origin
```

---

### Вариант B: Linux / macOS (bash / zsh)

#### Шаг B.1. Создать полную резервную копию (mirror) и рабочий клон для очистки

```bash
mkdir -p ~/git-cleanup-ias
cd ~/git-cleanup-ias

# 1) Неприкосновенная резервная копия
git clone --mirror git@github.com:rrevva1/IAS_VNIIC.git IAS_VNIIC-backup.git

# 2) Рабочий зеркальный клон для очистки
git clone --mirror git@github.com:rrevva1/IAS_VNIIC.git IAS_VNIIC-clean.git
```

#### Шаг B.2. Установить `git-filter-repo`

```bash
# Через pip:
pip3 install --user --upgrade git-filter-repo
# Либо через системный пакетный менеджер:
# macOS:  brew install git-filter-repo
# Ubuntu: sudo apt-get update && sudo apt-get install -y git-filter-repo

git filter-repo --version
```

#### Шаг B.3. Выполнить `git filter-repo --invert-paths` по всем найденным путям

*(Одинарные кавычки `'...'` обязательны, чтобы bash/zsh не раскрыл `$ОУ_тест` в `'~$ОУ_тест.xlsx'`.)*

```bash
cd ~/git-cleanup-ias/IAS_VNIIC-clean.git

git filter-repo --invert-paths \
  --path 'Основной Учет.xlsx' \
  --path 'ОУ_тест.xlsx' \
  --path '~$ОУ_тест.xlsx' \
  --path 'ou_import.xlsx' \
  --path 'book.xlsx' \
  --path 'book.zip' \
  --path 'xlsx_extract/' \
  --path 'db/_dump_data.sql' \
  --path 'db/dump-ias_vniic_17_07_26.sql' \
  --path 'db/ias_vniic_14_02_26.sql' \
  --path 'db/ias_vniic_mac_15_02_26.sql' \
  --path 'db/ias_vniic_mac_full_17_02_26.sql' \
  --path 'db/tech.sql' \
  --path 'db/tech_acc.backup' \
  --path 'db/IAS_VNIIC_dump.sql' \
  --path 'db/ias_uch_db_test.sql' \
  --path 'db/ias_uch_vnii_db.sql' \
  --path 'db/ias_vnii_db.sql' \
  --path 'docker/init/dump.sql.skip' \
  --path 'ias_uch_vnii/ias_uch_vnii_public_dump.sql' \
  --path 'ias_vniic_14_02_26.sql' \
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/.env' \
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/db.sqlite3' \
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/app.log' \
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/audit.log' \
  --path 'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/security.log'
```

#### Шаг B.4. Проверить, что в очищенной истории не осталось ни одного следа

```bash
# Должен вернуть ПУСТОЙ вывод (0 строк):
git -c core.quotepath=false log --all --name-only --pretty=format: \
  | sort -u \
  | grep -E '(\.(xlsx|xls|backup|dump|skip|sqlite3)$|^book\.zip$|^xlsx_extract/|^ias_vniic_14_02_26\.sql$|^db/(_dump_data|dump-ias_vniic|ias_vniic|IAS_VNIIC|ias_uch_|ias_vnii_|tech)|ias_uch_vnii/ias_uch_vnii_public_dump\.sql$|helpdesk_ias/(\.env$|logs/.*\.log$))' \
  || echo "OK: 0 sensitive files found in full Git history"

# Проверить, что безопасные schema/seed-файлы на месте:
git ls-tree -r --name-only main | grep -E '^(db/|tests/seed_|docker/\.env\.example)'
```

#### Шаг B.5. Вернуть `origin` и выполнить принудительную отправку всех веток и тегов

```bash
git remote add origin git@github.com:rrevva1/IAS_VNIIC.git
git remote -v

git push --force --all origin
git push --force --tags origin
```

---

## 3. Запасной вариант для Windows: передача путей через UTF-8 файл (`--paths-from-file`)

Если в вашей консоли Windows кириллические пути в аргументах CLI не совпали (проверка на шаге A.4 показала оставшиеся `Основной Учет.xlsx` / `ОУ_тест.xlsx` / `~$ОУ_тест.xlsx`), выполните очистку на свежей копии из `IAS_VNIIC-backup.git` с передачей списка через файл UTF-8 без BOM:

```powershell
Set-Location "$HOME\git-cleanup-ias"
Remove-Item -Recurse -Force IAS_VNIIC-clean.git -ErrorAction SilentlyContinue
git clone --mirror IAS_VNIIC-backup.git IAS_VNIIC-clean.git

$paths = @(
  'Основной Учет.xlsx',
  'ОУ_тест.xlsx',
  '~$ОУ_тест.xlsx',
  'ou_import.xlsx',
  'book.xlsx',
  'book.zip',
  'xlsx_extract/',
  'db/_dump_data.sql',
  'db/dump-ias_vniic_17_07_26.sql',
  'db/ias_vniic_14_02_26.sql',
  'db/ias_vniic_mac_15_02_26.sql',
  'db/ias_vniic_mac_full_17_02_26.sql',
  'db/tech.sql',
  'db/tech_acc.backup',
  'db/IAS_VNIIC_dump.sql',
  'db/ias_uch_db_test.sql',
  'db/ias_uch_vnii_db.sql',
  'db/ias_vnii_db.sql',
  'docker/init/dump.sql.skip',
  'ias_uch_vnii/ias_uch_vnii_public_dump.sql',
  'ias_vniic_14_02_26.sql',
  'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/.env',
  'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/db.sqlite3',
  'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/app.log',
  'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/audit.log',
  'ias_uch_vnii/helpdesk_ias_py/helpdesk_ias/logs/security.log'
)

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllLines("$HOME\git-cleanup-ias\sensitive-paths.txt", $paths, $utf8NoBom)

Set-Location "$HOME\git-cleanup-ias\IAS_VNIIC-clean.git"
git filter-repo --invert-paths --paths-from-file "$HOME\git-cleanup-ias\sensitive-paths.txt"
```

После этого повторите шаги A.4 (проверка) и A.5 (возврат `origin` и `git push --force --all` + `git push --force --tags`).

---

## 4. Чеклист действий ПОСЛЕ очистки истории

Очистка Git-истории **не отменяет факт компрометации** данных, которые уже побывали на удалённом сервере (GitHub также может кэшировать старые SHA коммитов и объекты в PR до сборки мусора). Обязательно выполните все пункты ниже:

- [ ] **Ротация паролей принтеров и сетевых устройств:** сменить все веб-админские, SNMP и сервисные пароли принтеров/МФУ, которые присутствовали в `Основной Учет.xlsx`, `book.xlsx`, `xlsx_extract/` и дампах БД.
- [ ] **Оценка рисков по лицензионным ключам Windows / ПО:** проинвентаризировать ключи активации Windows и ПО, находившиеся в таблицах учёта и дампах; при наличии MAK/розничных ключей уведомить ИБ-специалиста / перевыпустить при необходимости и не хранить ключи в репозитории.
- [ ] **Перегенерация `cookieValidationKey` (Yii2):** сгенерировать новый случайный 64-символьный ключ на каждом сервере/окружении (Windows, Ubuntu, Docker):
  ```bash
  openssl rand -hex 32
  # или:
  php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
  ```
  Задать новое значение через переменную окружения `COOKIE_VALIDATION_KEY` или `ias_uch_vnii/config/secrets-local.php` (не коммитится). После смены все старые cookie-сессии автоматически станут недействительными.
- [ ] **Ротация паролей PostgreSQL и учётных записей приложения:**
  - сменить пароль роли `postgres` (и прикладного пользователя БД, если используется) во всех окружениях (убрать `12345` и `ias_vniic_local`);
  - обновить `docker/.env`, `ias_uch_vnii/config/secrets-local.php` и переменные окружения Apache/PHP-FPM на сервере;
  - сменить дефолтные пароли учётных записей приложения (`admin` / `admin123`, `user` / `user123`).
- [ ] **Уведомление всех участников и переклонирование репозитория:**
  - **Не выполнять `git pull` или `git merge` в старых клонах** — это вернёт удалённые коммиты обратно в историю!
  - Каждый участник (и каждая рабочая машина: Windows, macOS, Ubuntu-сервер) должен сделать **свежий `git clone git@github.com:rrevva1/IAS_VNIIC.git`** (предварительно скопировав нужные локальные `.env`, `secrets-local.php`, рабочие `.xlsx` и локальные дампы в новое дерево — они защищены `.gitignore`).
  - Удалить старые локальные `git stash` и устаревшие локальные ветки.
- [ ] **Очистка кэша GitHub (если репозиторий был публичным или открывался по прямым SHA):** при необходимости обратиться в GitHub Support с просьбой принудительно очистить кэшированные недостижимые коммиты (`dangling commits` / старые PR).
- [ ] **Удаление временного зеркала-бэкапа:** после того как вы убедились, что обновлённый репозиторий на GitHub работает корректно и все участники переклонировались, удалите временные каталоги `IAS_VNIIC-backup.git` и `IAS_VNIIC-clean.git` (или переместите бэкап на защищённый оффлайн-носитель).
