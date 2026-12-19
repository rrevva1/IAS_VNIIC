<?php

namespace app\components;

use app\models\entities\EquipmentSecret;
use app\models\entities\PartCharValues;
use app\models\entities\SprChars;
use app\models\entities\SprParts;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Зашифрованное хранилище секретов оборудования (например, пароля веб-интерфейса принтера/МФУ).
 */
class EquipmentSecretService
{
    public const KEY_PRINTER_PASSWORD = 'printer_password';
    public const MASK_PLACEHOLDER = '••••••••';

    private const ENV_KEY_NAME = 'EQUIPMENT_SECRET_KEY';

    public function isTableReady(): bool
    {
        try {
            return Yii::$app->db->getTableSchema(EquipmentSecret::tableName(), false) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Сохраняет зашифрованный секрет для единицы техники.
     */
    public function setSecret(int $equipmentId, string $key, string $plain, ?int $userId = null): bool
    {
        $key = trim($key);
        if ($equipmentId <= 0 || $key === '') {
            return false;
        }

        if ($plain === '') {
            return $this->deleteSecret($equipmentId, $key);
        }

        if (!$this->isTableReady()) {
            throw new \RuntimeException('Таблица equipment_secrets не создана. Выполните миграции.');
        }

        $encryptionKey = $this->resolveEncryptionKey();
        $encryptedBinary = Yii::$app->security->encryptByKey($plain, $encryptionKey);
        $ciphertext = base64_encode($encryptedBinary);

        if ($userId === null && Yii::$app->has('user', true) && !Yii::$app->user->isGuest) {
            $userId = (int) Yii::$app->user->id;
        }

        $model = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => $key,
        ]);
        if ($model === null) {
            $model = new EquipmentSecret();
            $model->equipment_id = $equipmentId;
            $model->secret_key = $key;
        }

        $model->ciphertext = $ciphertext;
        $model->updated_by = ($userId !== null && $userId > 0) ? $userId : null;
        $model->updated_at = new Expression('NOW()');

        if (!$model->save(false)) {
            return false;
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            $this->deleteLegacyPlaintextPrinterPassword($equipmentId);
        }

        return true;
    }

    /**
     * Возвращает расшифрованный секрет или null, если он не задан.
     */
    public function getSecret(int $equipmentId, string $key): ?string
    {
        $key = trim($key);
        if ($equipmentId <= 0 || $key === '') {
            return null;
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            $this->migratePlaintextCharIfPresent($equipmentId);
        }

        if (!$this->isTableReady()) {
            return $key === self::KEY_PRINTER_PASSWORD
                ? $this->readLegacyPlaintextPrinterPassword($equipmentId)
                : null;
        }

        $model = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => $key,
        ]);
        if ($model === null || (string) $model->ciphertext === '') {
            return null;
        }

        $raw = base64_decode((string) $model->ciphertext, true);
        if ($raw === false) {
            Yii::warning('EquipmentSecretService: invalid base64 ciphertext for equipment #' . $equipmentId, __METHOD__);

            return null;
        }

        $encryptionKey = $this->resolveEncryptionKey();
        $decrypted = Yii::$app->security->decryptByKey($raw, $encryptionKey);
        if ($decrypted === false) {
            Yii::warning('EquipmentSecretService: failed to decrypt secret for equipment #' . $equipmentId, __METHOD__);

            return null;
        }

        return $decrypted;
    }

    /**
     * Проверяет наличие секрета (без возврата открытого текста).
     */
    public function hasSecret(int $equipmentId, string $key): bool
    {
        $key = trim($key);
        if ($equipmentId <= 0 || $key === '') {
            return false;
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            $this->migratePlaintextCharIfPresent($equipmentId);
        }

        if ($this->isTableReady()) {
            $exists = EquipmentSecret::find()
                ->where(['equipment_id' => $equipmentId, 'secret_key' => $key])
                ->exists();
            if ($exists) {
                return true;
            }
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            return $this->readLegacyPlaintextPrinterPassword($equipmentId) !== null;
        }

        return false;
    }

    /**
     * Пакетная проверка наличия секрета для списка equipment_id (для грида/экспорта без N+1).
     *
     * @param int[] $equipmentIds
     * @return array<int, bool>
     */
    public function hasSecretsBatch(array $equipmentIds, string $key = self::KEY_PRINTER_PASSWORD): array
    {
        $equipmentIds = array_values(array_unique(array_filter(
            array_map('intval', $equipmentIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($equipmentIds === []) {
            return [];
        }

        $result = array_fill_keys($equipmentIds, false);

        if ($this->isTableReady()) {
            try {
                $ids = (new Query())
                    ->select('equipment_id')
                    ->from(EquipmentSecret::tableName())
                    ->where(['equipment_id' => $equipmentIds, 'secret_key' => $key])
                    ->column();
                foreach ($ids as $id) {
                    $result[(int) $id] = true;
                }
            } catch (\Throwable $e) {
                Yii::warning('EquipmentSecretService::hasSecretsBatch failed: ' . $e->getMessage(), __METHOD__);
            }
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            $missingIds = array_keys(array_filter($result, static fn(bool $has): bool => !$has));
            if ($missingIds !== []) {
                foreach ($this->findLegacyPrinterPasswordEquipmentIds($missingIds) as $legacyId) {
                    $result[(int) $legacyId] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Удаляет секрет из хранилища (и очищает legacy-значение в part_char_values).
     */
    public function deleteSecret(int $equipmentId, string $key): bool
    {
        $key = trim($key);
        if ($equipmentId <= 0 || $key === '') {
            return false;
        }

        if ($this->isTableReady()) {
            EquipmentSecret::deleteAll([
                'equipment_id' => $equipmentId,
                'secret_key' => $key,
            ]);
        }

        if ($key === self::KEY_PRINTER_PASSWORD) {
            $this->deleteLegacyPlaintextPrinterPassword($equipmentId);
        }

        return true;
    }

    /**
     * Мягкая ленивая миграция: если старый printer_password остался в part_char_values,
     * переносит его в зашифрованную таблицу equipment_secrets и удаляет открытый текст.
     */
    public function migratePlaintextCharIfPresent(int $equipmentId): bool
    {
        if ($equipmentId <= 0 || !$this->isTableReady()) {
            return false;
        }

        $legacyPlain = $this->readLegacyPlaintextPrinterPassword($equipmentId);
        if ($legacyPlain === null) {
            return false;
        }

        $alreadyExists = EquipmentSecret::find()
            ->where([
                'equipment_id' => $equipmentId,
                'secret_key' => self::KEY_PRINTER_PASSWORD,
            ])
            ->exists();

        if ($alreadyExists) {
            $this->deleteLegacyPlaintextPrinterPassword($equipmentId);

            return true;
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $saved = $this->setSecret($equipmentId, self::KEY_PRINTER_PASSWORD, $legacyPlain, null);
            if ($saved) {
                $this->deleteLegacyPlaintextPrinterPassword($equipmentId);
            }
            $transaction->commit();

            return $saved;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('EquipmentSecretService::migratePlaintextCharIfPresent failed: ' . $e->getMessage(), __METHOD__);

            return false;
        }
    }

    /**
     * Возвращает ключ шифрования: из ENV (EQUIPMENT_SECRET_KEY),
     * в dev/test — fallback на runtime/.local_keys.php, в prod — fail-closed RuntimeException.
     */
    private function resolveEncryptionKey(): string
    {
        $envVal = getenv(self::ENV_KEY_NAME);
        if ($envVal !== false && trim((string) $envVal) !== '') {
            return (string) $envVal;
        }
        if (isset($_ENV[self::ENV_KEY_NAME]) && trim((string) $_ENV[self::ENV_KEY_NAME]) !== '') {
            return (string) $_ENV[self::ENV_KEY_NAME];
        }

        $isDevOrTest = (defined('YII_ENV_DEV') && YII_ENV_DEV)
            || (defined('YII_ENV_TEST') && YII_ENV_TEST);

        if (!$isDevOrTest) {
            throw new \RuntimeException(
                'Не задан ключ шифрования секретов оборудования (' . self::ENV_KEY_NAME . ').'
            );
        }

        if (function_exists('ias_get_secret')) {
            return (string) \ias_get_secret(self::ENV_KEY_NAME, false);
        }

        return $this->resolveDevLocalKeyFile(self::ENV_KEY_NAME);
    }

    private function resolveDevLocalKeyFile(string $keyName): string
    {
        $runtimeDir = Yii::getAlias('@runtime');
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0700, true);
        }
        $keysFile = $runtimeDir . DIRECTORY_SEPARATOR . '.local_keys.php';

        $keys = [];
        if (is_file($keysFile)) {
            $loaded = require $keysFile;
            if (is_array($loaded)) {
                $keys = $loaded;
            }
        }

        if (!empty($keys[$keyName]) && is_string($keys[$keyName])) {
            return $keys[$keyName];
        }

        $generated = bin2hex(random_bytes(32));
        $keys[$keyName] = $generated;

        $content = "<?php\n// Auto-generated local development keys. Do not commit to VCS.\nreturn "
            . var_export($keys, true) . ";\n";
        if (@file_put_contents($keysFile, $content, LOCK_EX) === false) {
            throw new \RuntimeException('Не удалось сохранить локальный файл ключей: ' . $keysFile);
        }
        @chmod($keysFile, 0600);

        return $generated;
    }

    private function readLegacyPlaintextPrinterPassword(int $equipmentId): ?string
    {
        $meta = $this->resolveLegacyPrinterPasswordMeta();
        if ($meta === null) {
            return null;
        }

        try {
            $value = (new Query())
                ->select(new Expression('COALESCE(value_text, value_num::text)'))
                ->from('part_char_values')
                ->where([
                    $meta['eq_col'] => $equipmentId,
                    'part_id' => $meta['part_id'],
                    'char_id' => $meta['char_id'],
                ])
                ->scalar();
        } catch (\Throwable $e) {
            return null;
        }

        if ($value === false || $value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param int[] $equipmentIds
     * @return int[]
     */
    private function findLegacyPrinterPasswordEquipmentIds(array $equipmentIds): array
    {
        $meta = $this->resolveLegacyPrinterPasswordMeta();
        if ($meta === null || $equipmentIds === []) {
            return [];
        }

        try {
            $rows = (new Query())
                ->select($meta['eq_col'])
                ->from('part_char_values')
                ->where([
                    $meta['eq_col'] => $equipmentIds,
                    'part_id' => $meta['part_id'],
                    'char_id' => $meta['char_id'],
                ])
                ->andWhere(new Expression("TRIM(COALESCE(value_text, value_num::text, '')) <> ''"))
                ->column();

            return array_map('intval', $rows);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function deleteLegacyPlaintextPrinterPassword(int $equipmentId): void
    {
        $meta = $this->resolveLegacyPrinterPasswordMeta();
        if ($meta === null) {
            return;
        }

        try {
            PartCharValues::deleteAll([
                $meta['eq_col'] => $equipmentId,
                'part_id' => $meta['part_id'],
                'char_id' => $meta['char_id'],
            ]);
        } catch (\Throwable $e) {
            Yii::warning('EquipmentSecretService: failed to clear legacy printer_password: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * @return array{eq_col: string, part_id: int, char_id: int}|null
     */
    private function resolveLegacyPrinterPasswordMeta(): ?array
    {
        try {
            $schema = Yii::$app->db->getTableSchema('part_char_values', false);
            if ($schema === null) {
                return null;
            }
            $eqCol = isset($schema->columns['equipment_id']) ? 'equipment_id' : 'id_arm';

            $part = SprParts::find()->where(['name' => 'Принтер'])->one();
            $char = SprChars::find()->where(['name' => 'Пароль'])->one();
            if ($part === null || $char === null) {
                return null;
            }

            return [
                'eq_col' => $eqCol,
                'part_id' => (int) $part->id,
                'char_id' => (int) $char->id,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
