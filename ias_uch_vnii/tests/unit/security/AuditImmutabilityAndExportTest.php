<?php

namespace tests\unit\security;

use app\controllers\AuditController;
use Codeception\Test\Unit;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Yii;
use yii\db\Exception as DbException;
use yii\web\Response;

/**
 * Тесты неизменяемости журнала аудита (триггеры PostgreSQL) и безопасности фильтрации / экспорта (CSV / XLSX).
 */
class AuditImmutabilityAndExportTest extends Unit
{
    protected function _after(): void
    {
        if (Yii::$app !== null) {
            Yii::$app->request->setQueryParams([]);
            Yii::$app->response->format = Response::FORMAT_HTML;
            Yii::$app->response->stream = null;
        }
    }

    /**
     * Вставляет синтетическое событие аудита внутри текущей откатываемой транзакции Codeception.
     */
    private function insertSyntheticAuditEvent(
        string $objectId,
        string $resultStatus,
        string $actionType = 'equipment.update',
        string $objectType = 'equipment',
        ?string $payloadJson = null,
        ?string $errorMessage = null
    ): int {
        $db = Yii::$app->db;
        $db->createCommand()->insert('audit_events', [
            'actor_id' => null,
            'action_type' => $actionType,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'result_status' => $resultStatus,
            'source_ip' => '127.0.0.1',
            'user_agent' => 'CodeceptionSecurityTest',
            'payload' => $payloadJson,
            'error_message' => $errorMessage,
        ])->execute();

        return (int) $db->getLastInsertID('tech_accounting.audit_events_id_seq');
    }

    public function testAuditEventsTruncateIsBlockedByTrigger(): void
    {
        $db = Yii::$app->db;
        $sp = $db->beginTransaction();
        $thrown = false;

        try {
            $db->createCommand('TRUNCATE TABLE tech_accounting.audit_events')->execute();
        } catch (DbException $e) {
            $thrown = true;
        } finally {
            if ($sp->isActive) {
                $sp->rollBack();
            }
        }

        $this->assertTrue(
            $thrown,
            'Триггер trg_audit_events_no_truncate должен блокировать TRUNCATE TABLE tech_accounting.audit_events.'
        );
        // Проверяем, что внешняя транзакция Codeception осталась в рабочем состоянии
        $this->assertSame(1, (int) $db->createCommand('SELECT 1')->queryScalar());
    }

    public function testAuditEventsUpdateAndDeleteAreBlockedByImmutabilityTrigger(): void
    {
        $db = Yii::$app->db;
        $eventId = $this->insertSyntheticAuditEvent('immut_' . uniqid(), 'success');
        $this->assertGreaterThan(0, $eventId);

        // Попытка UPDATE внутри savepoint
        $spUpdate = $db->beginTransaction();
        $updateBlocked = false;
        try {
            $db->createCommand()
                ->update('audit_events', ['result_status' => 'error'], ['id' => $eventId])
                ->execute();
        } catch (DbException $e) {
            $updateBlocked = true;
        } finally {
            if ($spUpdate->isActive) {
                $spUpdate->rollBack();
            }
        }
        $this->assertTrue($updateBlocked, 'Триггер trg_audit_events_immutable должен блокировать UPDATE.');

        // Попытка DELETE внутри savepoint
        $spDelete = $db->beginTransaction();
        $deleteBlocked = false;
        try {
            $db->createCommand()
                ->delete('audit_events', ['id' => $eventId])
                ->execute();
        } catch (DbException $e) {
            $deleteBlocked = true;
        } finally {
            if ($spDelete->isActive) {
                $spDelete->rollBack();
            }
        }
        $this->assertTrue($deleteBlocked, 'Триггер trg_audit_events_immutable должен блокировать DELETE.');

        $this->assertSame(1, (int) $db->createCommand('SELECT 1')->queryScalar());
    }

    public function testAuditControllerGridFilteringByStatusObjectIdAndInvalidDates(): void
    {
        $marker = 'sec_filter_' . bin2hex(random_bytes(4));
        $idSuccess = $this->insertSyntheticAuditEvent($marker . '_1', 'success');
        $idError = $this->insertSyntheticAuditEvent($marker . '_2', 'error', 'equipment.update', 'equipment', null, 'Test error');
        $idDenied = $this->insertSyntheticAuditEvent($marker . '_3', 'denied');

        $numericObjectId = (string) random_int(800000000, 899999999);
        $idNumeric = $this->insertSyntheticAuditEvent($numericObjectId, 'success');

        $controller = new AuditController('audit', Yii::$app);

        // Фильтр result_status = success (и алиас ok)
        foreach (['success', 'ok'] as $statusQuery) {
            Yii::$app->request->setQueryParams([
                'object_id' => $marker,
                'result_status' => $statusQuery,
            ]);
            $resSuccess = $controller->actionGetGridData();
            $this->assertTrue($resSuccess['success']);
            $returnedIds = array_column($resSuccess['data'], 'id');
            $this->assertContains($idSuccess, $returnedIds);
            $this->assertNotContains($idError, $returnedIds);
            $this->assertNotContains($idDenied, $returnedIds);
        }

        // Фильтр result_status = error (и алиас failed)
        foreach (['error', 'failed'] as $statusQuery) {
            Yii::$app->request->setQueryParams([
                'object_id' => $marker,
                'result_status' => $statusQuery,
            ]);
            $resError = $controller->actionGetGridData();
            $this->assertTrue($resError['success']);
            $returnedIds = array_column($resError['data'], 'id');
            $this->assertContains($idError, $returnedIds);
            $this->assertNotContains($idSuccess, $returnedIds);
            $this->assertNotContains($idDenied, $returnedIds);
        }

        // Фильтр result_status = denied (и алиас forbidden)
        foreach (['denied', 'forbidden'] as $statusQuery) {
            Yii::$app->request->setQueryParams([
                'object_id' => $marker,
                'result_status' => $statusQuery,
            ]);
            $resDenied = $controller->actionGetGridData();
            $this->assertTrue($resDenied['success']);
            $returnedIds = array_column($resDenied['data'], 'id');
            $this->assertContains($idDenied, $returnedIds);
            $this->assertNotContains($idSuccess, $returnedIds);
            $this->assertNotContains($idError, $returnedIds);
        }

        // Точный числовой фильтр object_id
        Yii::$app->request->setQueryParams([
            'object_id' => $numericObjectId,
        ]);
        $resNumeric = $controller->actionGetGridData();
        $this->assertTrue($resNumeric['success']);
        $this->assertContains($idNumeric, array_column($resNumeric['data'], 'id'));

        // Невалидные даты игнорируются чисто без ошибок SQL
        Yii::$app->request->setQueryParams([
            'object_id' => $marker,
            'from' => 'not-a-date',
            'to' => '2026-02-31',
        ]);
        $resInvalidDates = $controller->actionGetGridData();
        $this->assertTrue($resInvalidDates['success']);
        $this->assertSame(3, $resInvalidDates['total']);
    }

    public function testActionExportCsvGeneratesUtf8BomSemicolonDelimitedNeutralizedFile(): void
    {
        $marker = 'sec_csv_' . bin2hex(random_bytes(4));
        $formulaError = "=CMD|' /C calc'!A0";
        $this->insertSyntheticAuditEvent(
            $marker,
            'error',
            'equipment.update',
            'equipment',
            json_encode(['note' => 'test_csv'], JSON_UNESCAPED_UNICODE),
            $formulaError
        );

        Yii::$app->request->setQueryParams(['object_id' => $marker]);
        $controller = new AuditController('audit', Yii::$app);

        $file = null;
        $handle = null;
        try {
            $response = $controller->actionExportCsv();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertIsArray($response->stream);
            $handle = $response->stream[0] ?? null;
            $this->assertTrue(is_resource($handle), 'Response::sendFile должен открыть поток временного CSV-файла.');

            $meta = stream_get_meta_data($handle);
            $file = $meta['uri'] ?? null;
            $this->assertNotEmpty($file);
            $this->assertFileExists($file);

            $raw = file_get_contents($file);
            $this->assertIsString($raw);
            $this->assertStringStartsWith("\xEF\xBB\xBF", $raw, 'CSV-файл должен начинаться с UTF-8 BOM.');

            $withoutBom = substr($raw, 3);
            $lines = preg_split("/\r\n|\n|\r/", trim($withoutBom));
            $this->assertGreaterThanOrEqual(2, count($lines), 'CSV должен содержать заголовок и минимум 1 строку данных.');

            $headerCols = str_getcsv($lines[0], ';', '"', '');
            $this->assertSame('ID', $headerCols[0]);
            $this->assertContains('Операция', $headerCols);
            $this->assertContains('Ошибка', $headerCols);

            $dataCols = str_getcsv($lines[1], ';', '"', '');
            $this->assertContains($marker, $dataCols);
            $this->assertContains("'" . $formulaError, $dataCols, 'Опасная формула в CSV должна быть нейтрализована апострофом.');
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            Yii::$app->response->stream = null;
            Yii::$app->response->off(Response::EVENT_AFTER_SEND);
            if (is_string($file) && is_file($file)) {
                @unlink($file);
            }
        }
    }

    public function testActionExportXlsxGeneratesValidReadableSpreadsheet(): void
    {
        $marker = 'sec_xlsx_' . bin2hex(random_bytes(4));
        $formulaError = '+2+3';
        $this->insertSyntheticAuditEvent(
            $marker,
            'denied',
            'equipment.secret_reveal',
            'equipment',
            json_encode(['target' => $marker], JSON_UNESCAPED_UNICODE),
            $formulaError
        );

        Yii::$app->request->setQueryParams(['object_id' => $marker]);
        $controller = new AuditController('audit', Yii::$app);

        $file = null;
        $handle = null;
        try {
            $response = $controller->actionExportXlsx();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertIsArray($response->stream);
            $handle = $response->stream[0] ?? null;
            $this->assertTrue(is_resource($handle), 'Response::sendFile должен открыть поток временного XLSX-файла.');

            $meta = stream_get_meta_data($handle);
            $file = $meta['uri'] ?? null;
            $this->assertNotEmpty($file);
            $this->assertFileExists($file);

            $spreadsheet = IOFactory::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            $this->assertSame('Журнал аудита', $sheet->getTitle());
            $this->assertSame('ID', (string) $sheet->getCell('A1')->getValue());
            $this->assertSame('Ошибка', (string) $sheet->getCell('J1')->getValue());

            // Строка 2 — наша вставленная запись
            $this->assertSame($marker, (string) $sheet->getCell('G2')->getValue());
            $this->assertSame('Отказано', (string) $sheet->getCell('H2')->getValue());
            $this->assertSame("'" . $formulaError, (string) $sheet->getCell('J2')->getValue());

            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            Yii::$app->response->stream = null;
            Yii::$app->response->off(Response::EVENT_AFTER_SEND);
            if (is_string($file) && is_file($file)) {
                @unlink($file);
            }
        }
    }
}
