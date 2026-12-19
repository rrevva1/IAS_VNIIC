# IAS UCH VNII - Система Help Desk

[![Yii2](https://img.shields.io/badge/Powered_by-Yii_2-green.svg?style=flat)](https://www.yiiframework.com/)
[![AG Grid](https://img.shields.io/badge/AG_Grid-v34.3.1-blue.svg?style=flat)](https://www.ag-grid.com/)
[![Bootstrap](https://img.shields.io/badge/Bootstrap-5-purple.svg?style=flat)](https://getbootstrap.com/)

Информационно-аналитическая система управления заявками Help Desk, разработанная на базе Yii2 Framework.

## 🎯 О проекте

Система предназначена для организации процесса обработки заявок пользователей с возможностью отслеживания статусов, назначения исполнителей и ведения статистики.

### Основные возможности:
- 📝 Создание и управление заявками
- 📎 Множественная загрузка файлов
- 👥 Управление пользователями и ролями
- 📊 Продвинутые таблицы с AG Grid
- 📈 Статистика и аналитика с Highcharts
- 🔍 Фильтрация и поиск
- 📥 Экспорт в Excel

## 🚀 Быстрый старт

### Требования
- PHP 7.4+
- PostgreSQL 12+
- Composer
- Node.js и npm

### Установка

```bash
# 1. Клонирование репозитория
git clone https://github.com/rrevva1/ias_uch_vnii.git
cd ias_uch_vnii

# 2. Установка зависимостей
composer install
npm install
cp -r node_modules/ag-grid-community web/ag-grid-community

# 3. Настройка базы данных
# Вариант 1 (рекомендуется): из корня TZ восстановить БД из дампа (имя БД ias_vniic — один конфиг на всех ОС):
#   macOS/Linux: PGPASSWORD=<ваш_пароль> ./scripts/create_and_restore_ias_vniic.sh
#   Windows: создать БД ias_vniic, затем psql -d ias_vniic -f db\IAS_VNIIC_dump.sql
# Вариант 2 вручную — пустая схема из DDL:
#   psql -U postgres -d postgres -c "CREATE DATABASE ias_vniic WITH ENCODING 'UTF8' TEMPLATE template0;"
#   psql -U postgres -d ias_vniic -f ../scripts/create_ias_vniic.sql
# Приложение настроено на dbname=ias_vniic и search_path=tech_accounting (config/db.php).

# 3.1. Если БД уже развёрнута (ias_vniic создана, схема tech_accounting применена)
#      — шаг 3 можно не повторять. Дальше нужен только первый пользователь (см. ниже).

# 3.2. Первый пользователь (в схеме нет пользователей по умолчанию)
#      Вариант А — миграция (создаётся admin / admin123):
#        php yii migrate --migrationPath=@app/migrations
#      Вариант Б — вручную в БД: INSERT в tech_accounting.users и tech_accounting.user_roles (роль admin).

# 4. Настройка конфигурации
# При необходимости отредактируйте config/db.php (хост, пользователь, пароль)

# 5. Установка прав
chmod -R 775 web/assets web/uploads runtime

# 6. Запуск
php yii serve --port=8080

# Две учётные записи одновременно (два порта — две сессии):
./scripts/serve-two-ports.sh
# Откройте http://localhost:8080 и http://localhost:8081, войдите под разными пользователями.
```

Подробнее: **[docs/guides/QUICKSTART.md](docs/guides/QUICKSTART.md)**

### Запуск в Docker (приложение + БД)

Вся конфигурация Docker вынесена в папку **`docker`** в корне проекта (на уровень выше `ias_uch_vnii`). Инструкции и первый запуск на любой машине — в **[../docker/README.md](../docker/README.md)**.

## 📚 Документация

Вся документация проекта организована по категориям:

### 📘 Руководства
- **[УЧЕБНЫЙ_README.md](docs/guides/УЧЕБНЫЙ_README.md)** - Полное учебное руководство (3700+ строк)
- **[QUICKSTART.md](docs/guides/QUICKSTART.md)** - Быстрый старт для начинающих
- **[STRUCTURE.md](docs/guides/STRUCTURE.md)** - Структура проекта
- **[ШПАРГАЛКА.md](docs/guides/ШПАРГАЛКА.md)** - Шпаргалка для разработчиков

### 🔧 Техническая документация
- **[AGGRID_DATE_FILTER_REPORT.md](docs/technical/AGGRID_DATE_FILTER_REPORT.md)** - Фильтр дат в AG Grid
- **[ASSETS_ARCHITECTURE.md](docs/technical/ASSETS_ARCHITECTURE.md)** - Архитектура Asset Bundles
- **[ФУНКЦИОНАЛЬНОСТЬ_ЗАГРУЗКИ_ФАЙЛОВ.md](docs/technical/ФУНКЦИОНАЛЬНОСТЬ_ЗАГРУЗКИ_ФАЙЛОВ.md)** - Загрузка файлов
- [И другие...](docs/technical/)

### 📊 Отчеты
- **[ОТЧЕТ_ОБНОВЛЕНИЕ_README.md](docs/reports/ОТЧЕТ_ОБНОВЛЕНИЕ_README.md)** - Обновление документации
- **[ОТЧЕТ_РЕОРГАНИЗАЦИЯ_ASSETS.md](docs/reports/ОТЧЕТ_РЕОРГАНИЗАЦИЯ_ASSETS.md)** - Реорганизация Assets
- [И другие...](docs/reports/)

**Полный индекс документации**: **[docs/README.md](docs/README.md)**

## 🛠️ Технологии

- **Backend**: Yii2 Framework 2.0
- **Frontend**: Bootstrap 5, jQuery, AG Grid Community v34.3.1, Highcharts
- **Database**: PostgreSQL 12+
- **PHP**: 7.4+

## 🔐 Учетные записи по умолчанию

После импорта базы данных:

- **Администратор**: `admin` / `admin123`
- **Пользователь**: `user` / `user123`

⚠️ **Важно**: Смените пароли после первого входа!

## 📁 Структура проекта

```
ias_uch_vnii/
├── assets/              # Asset Bundles (CSS/JS)
├── config/              # Конфигурация
├── controllers/         # Контроллеры
├── models/              # Модели (entities, forms, search)
├── views/               # Представления
├── web/                 # Публичная директория
│   ├── css/             # Стили (common, site, tasks, users)
│   ├── js/              # Скрипты (site, tasks, users)
│   ├── uploads/         # Загруженные файлы
│   └── ag-grid-community/ # Библиотека AG Grid
├── docs/                # Документация
│   ├── guides/          # Руководства
│   ├── technical/       # Техническая документация
│   └── reports/         # Отчеты
└── ...
```

Подробнее: **[docs/guides/STRUCTURE.md](docs/guides/STRUCTURE.md)**

## 🤝 Разработка

### Полезные команды

```bash
# Очистка кэша
php yii cache/flush-all

# Миграции
php yii migrate

# Проверка кода
./vendor/bin/codecept run

# NPM команды
npm list ag-grid-community
npm audit
```

Больше команд: **[docs/guides/ШПАРГАЛКА.md](docs/guides/ШПАРГАЛКА.md)**

## 📝 История версий

### Версия 1.2.1 (03.11.2025)
- 🐛 Исправлена работа фильтра дат в AG Grid
- 📚 Реорганизована документация

### Версия 1.2.0 (03.11.2025)
- ✨ Добавлена поддержка AG Grid с темой Quartz
- ✨ Inline редактирование для администраторов
- ✨ Модальная форма создания заявок
- ✨ Страница статистики с Highcharts
- 📦 Реорганизация Asset Bundles

[Полная история...](docs/guides/УЧЕБНЫЙ_README.md#-история-изменений)

## 🐛 Troubleshooting

Смотрите раздел "Troubleshooting" в **[docs/guides/УЧЕБНЫЙ_README.md](docs/guides/УЧЕБНЫЙ_README.md#-troubleshooting---решение-проблем)**

## 📞 Поддержка

При возникновении вопросов:
1. Проверьте логи в `runtime/logs/`
2. Изучите документацию в `docs/`
3. Проверьте GitHub Issues

## 📄 Лицензия

Проект разработан для внутреннего использования. См. [LICENSE.md](LICENSE.md)

---

**Репозиторий**: [https://github.com/rrevva1/ias_uch_vnii](https://github.com/rrevva1/ias_uch_vnii)  
**Документация**: [docs/README.md](docs/README.md)  
**Версия**: 1.2.1
