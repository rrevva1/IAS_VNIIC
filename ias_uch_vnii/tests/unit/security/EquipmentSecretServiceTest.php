<?php

namespace tests\unit\security;

use app\components\EquipmentSecretService;
use app\models\entities\Equipment;
use app\models\entities\EquipmentSecret;
use Codeception\Test\Unit;

/**
 * Тесты безопасности зашифрованного хранилища секретов оборудования (EquipmentSecretService).
 */
class EquipmentSecretServiceTest extends Unit
{
    private const TEST_SECRET_KEY = 'test_security_secret';

    private EquipmentSecretService $service;

    protected function _before(): void
    {
        $this->service = new EquipmentSecretService();
    }

    /**
     * @return int[]
     */
    private function findExistingEquipmentIds(int $limit = 2): array
    {
        $ids = Equipment::find()
            ->select('id')
            ->where(['is_deleted' => false])
            ->orderBy(['id' => SORT_ASC])
            ->limit($limit)
            ->column();

        $ids = array_map('intval', $ids);
        $this->assertGreaterThanOrEqual(
            $limit,
            count($ids),
            'В тестовой БД должно быть не менее ' . $limit . ' активных записей equipment.'
        );

        return $ids;
    }

    public function testTableIsReady(): void
    {
        $this->assertTrue($this->service->isTableReady(), 'Таблица equipment_secrets должна существовать в БД.');
    }

    public function testSetHasGetRoundTripEncryptsPlaintextInDatabase(): void
    {
        [$equipmentId] = $this->findExistingEquipmentIds(1);
        $plaintext = 'S3cr3t!Пароль#2026_€£$%^&*()-=+';

        $this->assertTrue(
            $this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, $plaintext),
            'setSecret() должен успешно сохранить секрет.'
        );
        $this->assertTrue(
            $this->service->hasSecret($equipmentId, self::TEST_SECRET_KEY),
            'hasSecret() должен возвращать true после сохранения.'
        );

        $row = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => self::TEST_SECRET_KEY,
        ]);
        $this->assertNotNull($row, 'В таблице equipment_secrets должна быть создана запись.');
        $this->assertNotEmpty($row->ciphertext);
        $this->assertStringNotContainsString(
            $plaintext,
            $row->ciphertext,
            'Шифротекст в БД не должен содержать открытый пароль.'
        );
        $this->assertStringNotContainsString(
            'Пароль',
            $row->ciphertext,
            'Шифротекст в БД не должен содержать фрагменты открытого пароля.'
        );

        $decoded = base64_decode($row->ciphertext, true);
        $this->assertNotFalse($decoded, 'ciphertext должен быть валидной строкой base64.');
        $this->assertNotSame($plaintext, $decoded, 'Декодированный base64 не должен совпадать с открытым текстом.');

        $decrypted = $this->service->getSecret($equipmentId, self::TEST_SECRET_KEY);
        $this->assertSame(
            $plaintext,
            $decrypted,
            'getSecret() должен расшифровывать точное исходное значение, включая UTF-8 и спецсимволы.'
        );
    }

    public function testUpdateSecretOverwritesCiphertextAndDecryptsToNewValue(): void
    {
        [$equipmentId] = $this->findExistingEquipmentIds(1);
        $firstPlain = 'OldPrinterPass_123!';
        $secondPlain = 'NewPr1nt3rП@роль_456#';

        $this->assertTrue($this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, $firstPlain));
        $firstRow = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => self::TEST_SECRET_KEY,
        ]);
        $this->assertNotNull($firstRow);
        $firstCiphertext = $firstRow->ciphertext;
        $this->assertSame($firstPlain, $this->service->getSecret($equipmentId, self::TEST_SECRET_KEY));

        $this->assertTrue($this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, $secondPlain));
        $secondRow = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => self::TEST_SECRET_KEY,
        ]);
        $this->assertNotNull($secondRow);
        $this->assertSame($firstRow->id, $secondRow->id, 'Обновление секрета должно перезаписывать существующую строку.');
        $this->assertNotSame($firstCiphertext, $secondRow->ciphertext, 'Шифротекст должен измениться при обновлении секрета.');
        $this->assertStringNotContainsString($secondPlain, $secondRow->ciphertext);
        $this->assertSame($secondPlain, $this->service->getSecret($equipmentId, self::TEST_SECRET_KEY));
    }

    public function testHasSecretsBatchReturnsAccurateMap(): void
    {
        [$eqWithSecret, $eqWithoutSecret] = $this->findExistingEquipmentIds(2);

        $this->service->deleteSecret($eqWithoutSecret, self::TEST_SECRET_KEY);
        $this->assertTrue($this->service->setSecret($eqWithSecret, self::TEST_SECRET_KEY, 'BatchSecret!99'));

        $map = $this->service->hasSecretsBatch(
            [$eqWithSecret, $eqWithoutSecret, $eqWithSecret, 0, -10],
            self::TEST_SECRET_KEY
        );

        $this->assertSame([
            $eqWithSecret => true,
            $eqWithoutSecret => false,
        ], $map);

        $this->assertSame([], $this->service->hasSecretsBatch([], self::TEST_SECRET_KEY));
        $this->assertSame([], $this->service->hasSecretsBatch([0, -1], self::TEST_SECRET_KEY));
    }

    public function testEmptyStringAndDeleteSecretRemoveSecret(): void
    {
        [$equipmentId] = $this->findExistingEquipmentIds(1);

        // Удаление через setSecret(..., '')
        $this->assertTrue($this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, 'TempSecret_1'));
        $this->assertTrue($this->service->hasSecret($equipmentId, self::TEST_SECRET_KEY));

        $this->assertTrue($this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, ''));
        $this->assertFalse($this->service->hasSecret($equipmentId, self::TEST_SECRET_KEY));
        $this->assertNull($this->service->getSecret($equipmentId, self::TEST_SECRET_KEY));
        $this->assertNull(EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => self::TEST_SECRET_KEY,
        ]));

        // Удаление через deleteSecret()
        $this->assertTrue($this->service->setSecret($equipmentId, self::TEST_SECRET_KEY, 'TempSecret_2'));
        $this->assertTrue($this->service->hasSecret($equipmentId, self::TEST_SECRET_KEY));

        $this->assertTrue($this->service->deleteSecret($equipmentId, self::TEST_SECRET_KEY));
        $this->assertFalse($this->service->hasSecret($equipmentId, self::TEST_SECRET_KEY));
        $this->assertNull($this->service->getSecret($equipmentId, self::TEST_SECRET_KEY));

        // Защита от некорректных аргументов
        $this->assertFalse($this->service->setSecret(0, self::TEST_SECRET_KEY, 'abc'));
        $this->assertFalse($this->service->setSecret($equipmentId, '   ', 'abc'));
        $this->assertFalse($this->service->hasSecret(0, self::TEST_SECRET_KEY));
        $this->assertNull($this->service->getSecret(0, self::TEST_SECRET_KEY));
        $this->assertFalse($this->service->deleteSecret(0, self::TEST_SECRET_KEY));
    }

    public function testMaskPlaceholderIsDistinctAndPrinterPasswordKeyWorks(): void
    {
        [$equipmentId] = $this->findExistingEquipmentIds(1);
        $secret = 'AdminPrinter#2026';

        $this->assertNotEmpty(EquipmentSecretService::MASK_PLACEHOLDER);
        $this->assertSame('••••••••', EquipmentSecretService::MASK_PLACEHOLDER);
        $this->assertNotSame(EquipmentSecretService::MASK_PLACEHOLDER, $secret);

        $this->assertTrue(
            $this->service->setSecret($equipmentId, EquipmentSecretService::KEY_PRINTER_PASSWORD, $secret)
        );
        $this->assertTrue(
            $this->service->hasSecret($equipmentId, EquipmentSecretService::KEY_PRINTER_PASSWORD)
        );

        $decrypted = $this->service->getSecret($equipmentId, EquipmentSecretService::KEY_PRINTER_PASSWORD);
        $this->assertSame($secret, $decrypted);
        $this->assertNotSame(EquipmentSecretService::MASK_PLACEHOLDER, $decrypted);

        $row = EquipmentSecret::findOne([
            'equipment_id' => $equipmentId,
            'secret_key' => EquipmentSecretService::KEY_PRINTER_PASSWORD,
        ]);
        $this->assertNotNull($row);
        $this->assertNotSame(EquipmentSecretService::MASK_PLACEHOLDER, $row->ciphertext);
        $this->assertStringNotContainsString($secret, $row->ciphertext);
    }
}
