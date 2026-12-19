<?php

/**
 * Загрузка локального файла .env (без перезаписи системных переменных окружения)
 * и получение секретов fail-closed для prod с автогенерацией ключей в dev/test.
 */

if (!function_exists('ias_load_local_env')) {
    /**
     * Парсит простой KEY=VALUE файл .env и добавляет отсутствующие переменные окружения.
     */
    function ias_load_local_env(?string $envPath = null): void
    {
        static $loadedPaths = [];

        $path = $envPath ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
        if (isset($loadedPaths[$path])) {
            return;
        }
        $loadedPaths[$path] = true;

        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false || $eqPos === 0) {
                continue;
            }

            $key = trim(substr($line, 0, $eqPos));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            // Не перезаписываем уже заданные переменные окружения.
            if (getenv($key) !== false) {
                continue;
            }

            $value = trim(substr($line, $eqPos + 1));
            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            if (!array_key_exists($key, $_SERVER)) {
                $_SERVER[$key] = $value;
            }
        }
    }
}

if (!function_exists('ias_get_secret')) {
    /**
     * Возвращает значение секрета из переменной окружения $envName.
     * В prod при отсутствии значения бросает RuntimeException (fail-closed).
     * В dev/test генерирует и кэширует криптостойкий 32-байтный hex-ключ в runtime/.local_keys.php.
     *
     * @throws \RuntimeException
     */
    function ias_get_secret(string $envName, bool $isProd): string
    {
        ias_load_local_env();

        $val = getenv($envName);
        if ($val !== false && trim((string) $val) !== '') {
            return (string) $val;
        }

        if ($isProd) {
            throw new \RuntimeException(
                sprintf('Не задана обязательная секретная переменная окружения %s для режима prod.', $envName)
            );
        }

        $runtimeDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'runtime';
        $keysFile = $runtimeDir . DIRECTORY_SEPARATOR . '.local_keys.php';

        $keys = [];
        if (is_file($keysFile) && is_readable($keysFile)) {
            $loaded = @include $keysFile;
            if (is_array($loaded)) {
                $keys = $loaded;
            }
        }

        if (isset($keys[$envName]) && is_string($keys[$envName]) && $keys[$envName] !== '') {
            return $keys[$envName];
        }

        $generated = bin2hex(random_bytes(32));
        $keys[$envName] = $generated;

        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0700, true);
        }

        $export = "<?php\n\n// Автоматически сгенерированные локальные ключи для dev/test (не коммитить).\nreturn "
            . var_export($keys, true) . ";\n";
        $tmpFile = $keysFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmpFile, $export, LOCK_EX) !== false) {
            @chmod($tmpFile, 0600);
            if (!@rename($tmpFile, $keysFile)) {
                @unlink($tmpFile);
                @file_put_contents($keysFile, $export, LOCK_EX);
                @chmod($keysFile, 0600);
            }
        }

        return $generated;
    }
}

ias_load_local_env();
