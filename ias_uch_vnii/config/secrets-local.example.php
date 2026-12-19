<?php

/**
 * Шаблон локальных секретов для запуска без переменных окружения / Docker.
 *
 * Использование:
 *   1. Скопируйте этот файл в config/secrets-local.php (файл исключён в .gitignore).
 *   2. Задайте cookieValidationKey и параметры подключения к БД.
 *
 * Генерация cookieValidationKey (64 hex-символа):
 *   php -r "echo bin2hex(random_bytes(32));"
 *
 * Переменные окружения (COOKIE_VALIDATION_KEY, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD)
 * имеют приоритет над значениями из этого файла.
 */
return [
    // Секретный ключ для подписи cookie.
    // Сгенерируйте: php -r "echo bin2hex(random_bytes(32));"
    'cookieValidationKey' => '',

    'db' => [
        'host' => 'localhost',
        'port' => '5432',
        'dbname' => 'ias_vniic',
        'username' => 'postgres',
        // Укажите пароль пользователя PostgreSQL
        'password' => '',
    ],
];
